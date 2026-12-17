import { useState, useRef } from 'preact/hooks';
import {formatSizeUnits} from "@/functions/size";
import {requestBase} from "@/functions/sitePath";
import { useTranslation } from "react-i18next";
import {ChangeEvent} from "react";
import {
    captureThumbnailsFromFile,
    readLocalDuration,
    uploadToNode,
    uploadToServer,
    NodeUploadError,
    ServerUploadError,
} from "./upload18";
import type { NodeUploadPhase, NodeUploadResult, ServerUploadResult } from "./upload18";
import type {
    Upload18AnnounceResult,
    Upload18Identifiers,
    Upload18StatusResult,
    Upload18UploadConfig,
} from "@/types";

type Props = {
    configendpoint: string,
    completeendpoint: string,
    maxsize: number,
    maxfilename?: number,
    allowedformats?: string
}

// After the 10-minute wait or a finish that did not get through: the video is safe, the member chooses what next.
// `heading` / `body` override the default copy for the "could not register" case (R3).
type Recovery = {
    saved: boolean;
    busy: boolean;
    note: string;
    heading?: string;
    body?: string;
};

// What a node upload left us with, plus everything the finish step needs so "Keep waiting" / "Retry finishing"
// can resume without re-uploading. `signal` is THIS upload's own Cancel signal (per run): the poll, finish and
// status fetches test it, so a cancelled or superseded run can never drive a newer one (R2). The announce, by
// contrast, is deliberately NOT tied to it (R5). `announceResult` is the announce's settled outcome, which the
// poll reads to stop early on a refusal or a "could not register" (R3).
type ResumeState = {
    ids: Upload18Identifiers;
    config: Upload18UploadConfig;
    file: File;
    csrfToken: string;
    signal: AbortSignal;
    capturedThumbsPromise: Promise<string[]>;
    localDurationPromise: Promise<number | null>;
    announce: Promise<Upload18AnnounceResult>;
    announceResult: Upload18AnnounceResult | null;
    uploadStatus: Upload18StatusResult | null;
};

function settleWithin<T>(promise: Promise<T>, ms: number, fallback: T): Promise<T> {
    return new Promise((resolve) => {
        const timer = setTimeout(() => resolve(fallback), ms);
        promise.then(
            (value) => { clearTimeout(timer); resolve(value); },
            () => { clearTimeout(timer); resolve(fallback); },
        );
    });
}

export function VideoUpload ({configendpoint, completeendpoint, maxsize, maxfilename = 100, allowedformats = ''} : Props) {

    const { t } = useTranslation();
    const allowedExtensions = String(allowedformats)
        .split(',')
        .map((item) => item.trim().toLowerCase().replace(/^\./, ''))
        .filter(Boolean);
    const accept = allowedExtensions.length
        ? allowedExtensions.map((extension) => `.${extension}`).join(',')
        : 'video/*';

    const [loading, setLoading] = useState<boolean>(false);
    const [error, setError] = useState<string>('');
    const [progress, setProgress] = useState<number>(0);
    const [statusText, setStatusText] = useState<string>('');
    const [isDrag, setDrag] = useState<boolean>(false);
    const [recovery, setRecovery] = useState<Recovery | null>(null);

    // One AbortController per upload: Cancel aborts it, which stops in-flight pieces and the backoff/poll waits
    // of THIS run only. The run captures its own signal in ResumeState, so a cancelled run never touches a newer.
    const abortRef = useRef<AbortController | null>(null);
    const input = useRef<HTMLInputElement>(null);
    // The upload Upload18 already has (for "Keep waiting" / "Retry finishing").
    const resumeRef = useRef<ResumeState | null>(null);

    const change = async (event: ChangeEvent<HTMLInputElement>) => {

        setError('');

        const file = event.currentTarget.files?.[0];
        event.currentTarget.value = '';

        if (!file) return;

        const extension = file.name.split('.').pop()?.toLowerCase() || '';
        if (allowedExtensions.length && !allowedExtensions.includes(extension)) {
            setError(
                t('The video format is not allowed.')
            )
            return;
        }

        if (file.size > maxsize) {
            setError(
                t('Your file is too large ({size} MB) The uploading file should not exceed {maxSize} MB', {
                    size: formatSizeUnits(file.size),
                    maxSize: formatSizeUnits(maxsize)
                })
            )
            return;
        }

        const fileBaseName = file.name.replace(/\.[^.]+$/, '');
        const maxNameLen = parseInt(String(maxfilename), 10) || 100;
        if (fileBaseName.length > maxNameLen) {
            setError(
                t('Your file name does not exceed {max} characters', {
                    max: maxNameLen.toString()
                })
            )
            return;
        }

        setLoading(true);
        setProgress(0);
        setRecovery(null);
        resumeRef.current = null;

        const controller = new AbortController();
        abortRef.current = controller;
        const signal = controller.signal;

        // Started before the config call so it overlaps the whole upload; the thumbnail capture needs the
        // configured count, so it starts right after the config arrives.
        const localDurationPromise = readLocalDuration(file);

        try {
            setStatusText(t('Preparing upload...'));

            const token = document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement;
            const csrfToken = token?.getAttribute('content') || '';

            const config = await fetchConfig(csrfToken, signal);

            const capturedThumbsPromise = captureThumbnailsFromFile(file, thumbnailCount(config));

            // Server-side fallback chosen by the site (no direct upload possible / not allowed for this member).
            if (config.upload_mode === 'server' || !config.upload_url) {
                if (!config.server_chunk_url) {
                    throw new Error(t('Could not start the upload. Please try again.'));
                }
                await runServerFallback(file, config, csrfToken, capturedThumbsPromise, signal);
                return;
            }

            setStatusText(t('Uploading directly to Upload18...'));

            let nodeResult: NodeUploadResult;
            try {
                nodeResult = await uploadToNode(file, config, {
                    onProgress: (fraction) => setProgress(Math.round(fraction * 90)),
                    onPhase: handleNodePhase,
                    refreshConfig: () => fetchConfig(csrfToken, signal),
                    signal,
                });
            } catch (uploadError: any) {
                if (signal.aborted || (uploadError instanceof NodeUploadError && uploadError.kind === 'cancelled')) {
                    return;
                }

                if (uploadError instanceof NodeUploadError) {
                    // Fall back to the server path for ANY node failure before a piece succeeded, when the owner
                    // allowed it (brief item 2: "after a node failure before any piece succeeded"). The uploader
                    // sets canFallback false once a piece has succeeded or the key expired mid-upload (R6).
                    const fallbackConfig = uploadError.fallbackConfig || config;
                    if (uploadError.canFallback && serverFallbackAllowed(fallbackConfig)) {
                        await runServerFallback(file, fallbackConfig, csrfToken, capturedThumbsPromise, signal);
                        return;
                    }

                    if (uploadError.kind === 'chunk_too_large') {
                        throw new Error(
                            t('The upload could not be completed because a video piece is too large for the storage server. Please tell the site administrator.')
                        );
                    }

                    if (uploadError.kind === 'failed') {
                        throw new Error(
                            uploadError.message
                                ? t('Upload18 could not accept this video: {message}', { message: uploadError.message })
                                : t('Upload18 could not accept this video.')
                        );
                    }

                    // Transport failure (no fallback available): a localised message mapped from the code, never
                    // the raw internal English string (R10).
                    throw new Error(nodeUploadErrorText(uploadError));
                }

                throw new Error(t('The upload could not be completed. Please try again.'));
            }

            if (signal.aborted) return;

            // Never lose a video: Upload18 has the whole file now (as a did, or a marker it is still assembling).
            // Build the resume state, then start the announce. The announce keeps a private draft on the site and
            // is deliberately NOT tied to Cancel (R5): once the file is on Upload18 the site must keep (or
            // deliberately clean up) the draft, so Cancel means "stop waiting", not "abandon the uploaded file".
            const resume: ResumeState = {
                ids: {
                    did: nodeResult.did || '',
                    vid: '',
                    marker: nodeResult.marker,
                    duplicate: nodeResult.duplicate,
                },
                config,
                file,
                csrfToken,
                signal,
                capturedThumbsPromise,
                localDurationPromise,
                announce: Promise.resolve({ saved: false, refused: null }),
                announceResult: null,
                uploadStatus: null,
            };
            resume.announce = announceUpload(resume, nodeResult);
            resumeRef.current = resume;

            setStatusText(t('Processing video on Upload18...'));
            setProgress(92);

            await waitThenFinish(resume);

        } catch (err: any) {
            if (!signal.aborted) {
                setLoading(false);
                setError(err?.message || t('Upload failed. Please try again.'));
            }
        }
    }

    // The upload config (a fresh node URL + marker, or a server-fallback instruction). Also used as the one-time
    // refresh when the node reports the signed URL expired on piece 0.
    async function fetchConfig(csrfToken: string, signal: AbortSignal): Promise<Upload18UploadConfig> {
        const res = await fetch(configendpoint, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken,
            },
            credentials: 'same-origin',
            signal,
        });

        if (!res.ok) {
            const data = await res.json().catch(() => ({}));
            throw new Error(data?.error || data?.message || t('Could not start the upload. Please try again.'));
        }

        // A 200 whose body is not valid JSON must not surface the browser's raw SyntaxError text to the member (R10).
        try {
            return await res.json() as Upload18UploadConfig;
        } catch {
            throw new Error(t('Could not start the upload. Please try again.'));
        }
    }

    function thumbnailCount(config: Upload18UploadConfig): number {
        const raw = Number.parseInt(String(config.thumbnail_count ?? ''), 10);
        if (!Number.isFinite(raw)) return 3;
        return Math.max(1, Math.min(5, raw));
    }

    function serverFallbackAllowed(config: Upload18UploadConfig): boolean {
        return Boolean(config.allow_server_fallback) && typeof config.server_chunk_url === 'string' && config.server_chunk_url !== '';
    }

    function handleNodePhase(phase: NodeUploadPhase) {
        if (phase.kind === 'uploading') {
            setStatusText(t('Uploading chunk {current} of {total}...', {
                current: phase.current.toString(),
                total: phase.total.toString(),
            }));
            return;
        }

        setStatusText(t('Upload interrupted, retrying in {seconds}s... (attempt {attempt})', {
            seconds: phase.seconds.toString(),
            attempt: phase.attempt.toString(),
        }));
    }

    // The 1.2.3 resumable server path, unchanged in behaviour: the browser streams chunks to the site, the site
    // uploads them. Server-path errors are mapped to localised messages (R10).
    async function runServerFallback(
        file: File,
        config: Upload18UploadConfig,
        csrfToken: string,
        capturedThumbsPromise: Promise<string[]>,
        signal: AbortSignal,
    ): Promise<void> {
        setStatusText(t('Direct upload unavailable, uploading through server...'));

        let fallback: ServerUploadResult | null = null;
        try {
            fallback = await uploadToServer(file, config, csrfToken, {
                onProgress: (fraction) => setProgress(Math.round(fraction * 95)),
                onPhase: ({ current, total }) => setStatusText(t('Uploading chunk {current} of {total}...', {
                    current: current.toString(),
                    total: total.toString(),
                })),
                signal,
            });
        } catch (serverError: any) {
            if (signal.aborted) return;
            throw new Error(serverUploadErrorText(serverError));
        }

        if (signal.aborted || !fallback) return;

        const capturedThumbnails = await capturedThumbsPromise.catch(() => []);
        if (capturedThumbnails.length > 0 && fallback.video_id) {
            try {
                await fetch(`${requestBase()}/api/videos/${fallback.video_id}/generate-thumbnails`, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ thumbnails: capturedThumbnails }),
                    signal,
                });
            } catch {}
        }

        setProgress(100);
        if (fallback.route) {
            window.location.replace(fallback.route);
        }
    }

    // The 92 % checks, then the finish. After the 10-minute wait the panel offers "Keep waiting" and
    // "Retry finishing" instead of an error: the video is already on Upload18.
    async function waitThenFinish(resume: ResumeState): Promise<void> {
        let uploadStatus: Upload18StatusResult;

        try {
            uploadStatus = await pollForStatus(resume);
        } catch (err: any) {
            if (resume.signal.aborted) return;

            if (err?.code === 'processing-timeout') {
                const announced = await settleWithin(resume.announce, 20000, { saved: false, refused: null });
                if (announced.refused) throw new Error(announced.refused);
                setRecovery(announced.unregistered ? unregisteredRecovery() : { saved: announced.saved, busy: false, note: '' });
                return;
            }

            if (err?.code === 'announce-unregistered') {
                // The file is on Upload18 but the site could not register it (pending cap / expired session /
                // exhausted retries) and there is no did to finish it. Don't leave the member on an endless
                // "still processing" panel: say so, and let "Retry finishing" re-announce (R3).
                setRecovery(unregisteredRecovery());
                return;
            }

            throw err;
        }

        if (resume.signal.aborted) return;

        resume.uploadStatus = uploadStatus;
        const announced = await settleWithin(resume.announce, 20000, { saved: false, refused: null });
        if (announced.refused) throw new Error(announced.refused);

        setStatusText(t('Finalizing metadata...'));
        setProgress(98);

        await finishUpload(resume, announced.saved);
    }

    // POST /complete with the frames the browser captured. A finish that did not get through for a passing reason
    // (network, server error, too many requests, "not finished yet") shows the recovery choices instead of an error.
    async function finishUpload(resume: ResumeState, saved: boolean): Promise<void> {
        const capturedThumbnails = await resume.capturedThumbsPromise.catch(() => []);
        const localDuration = await settleWithin(resume.localDurationPromise, 1000, null);
        const uploadStatus = resume.uploadStatus || {};
        const did = uploadStatus.did || resume.ids.did;

        // Still assembling and no real did resolved yet: the video is already announced and safe, so let the
        // server finish the draft rather than send an empty did.
        if (!did) {
            setRecovery({ saved, busy: false, note: '' });
            return;
        }

        let completeRes: Response;

        try {
            completeRes = await fetch(completeendpoint, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': resume.csrfToken,
                },
                credentials: 'same-origin',
                signal: resume.signal,
                body: JSON.stringify({
                    did,
                    vid: uploadStatus.vid || resume.ids.vid,
                    filename: resume.file.name,
                    size: resume.file.size,
                    duration: uploadStatus.duration,
                    duration_seconds: uploadStatus.duration_seconds,
                    file_duration: localDuration !== null ? Math.round(localDuration * 1000) / 1000 : undefined,
                    thumbnails: capturedThumbnails.length > 0 ? capturedThumbnails : undefined,
                }),
            });
        } catch {
            if (resume.signal.aborted) return;
            setRecovery({ saved, busy: false, note: '' });
            return;
        }

        if (!completeRes.ok) {
            const data = await completeRes.json().catch(() => ({}));

            if (isPassingFinishProblem(completeRes.status, data, saved)) {
                if (resume.signal.aborted) return;
                setRecovery({ saved, busy: false, note: typeof data?.message === 'string' ? data.message : '' });
                return;
            }

            throw new Error(data?.message || t('Could not finish the upload. Please try again.'));
        }

        const data = await completeRes.json();
        if (resume.signal.aborted) return;
        setProgress(100);

        if (data.route) {
            window.location.replace(data.route);
        }
    }

    function isPassingFinishProblem(status: number, data: any, saved: boolean): boolean {
        const code = String(data?.code || '');

        if (status === 429 || status >= 500) return true;
        if (status === 409) return code === '' || code === 'not_ready' || code === 'status_required' || code === 'unavailable';
        // A sign-in that ran out during a long upload: the site still finishes the draft it kept.
        if ((status === 401 || status === 419) && saved) return true;

        return false;
    }

    // Tells the site that Upload18 has the whole file (by did, or by marker when the node is still assembling).
    // Never throws, and is NOT tied to Cancel (R5): once the file is on Upload18 the draft must be kept. For a
    // marker-only upload there is no /complete fallback, so this retries transient failures with backoff until
    // the site keeps the draft or definitively cannot (R3); the settled outcome is stored on `resume` for the
    // poll to read.
    function announceUpload(resume: ResumeState, nodeResult: NodeUploadResult): Promise<Upload18AnnounceResult> {
        const url = resume.config?.pending_url;
        const settle = (result: Upload18AnnounceResult): Upload18AnnounceResult => {
            resume.announceResult = result;
            return result;
        };

        if (!url) return Promise.resolve(settle({ saved: false, refused: null }));

        const hasDid = Boolean(nodeResult.did);
        // The did path can still be finished by /complete, so one attempt is enough; the marker path has no such
        // fallback, so it retries transient failures with backoff.
        const maxAttempts = hasDid ? 1 : 6;
        const backoff = [2000, 5000, 10000, 20000, 30000];
        const unsaved = (): Upload18AnnounceResult =>
            hasDid ? { saved: false, refused: null } : { saved: false, refused: null, unregistered: true };

        return (async (): Promise<Upload18AnnounceResult> => {
            const localDuration = await settleWithin(resume.localDurationPromise, 3000, null);

            const body: Record<string, unknown> = {
                filename: resume.file.name,
                size: resume.file.size,
                file_duration: localDuration !== null ? Math.round(localDuration * 1000) / 1000 : undefined,
            };

            if (nodeResult.did) {
                body.did = nodeResult.did;
                if (nodeResult.duplicate) body.duplicate = 1;
            } else {
                body.marker = nodeResult.marker;
            }

            for (let attempt = 0; attempt < maxAttempts; attempt++) {
                let res: Response;
                let data: any = {};

                try {
                    res = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': resume.csrfToken,
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify(body),
                    });
                    data = await res.json().catch(() => ({}));
                } catch {
                    // Network error (not a Cancel — the announce ignores Cancel by design, R5). Retry the marker
                    // path; give up for the did path (the /complete fallback covers it).
                    if (!hasDid && attempt < maxAttempts - 1) {
                        await sleep(backoff[Math.min(attempt, backoff.length - 1)]);
                        continue;
                    }
                    return settle(unsaved());
                }

                if (res.ok) {
                    if (data?.saved === true) return settle({ saved: true, refused: null });
                    // 202 {saved:false}: the per-member pending cap. Terminal — retrying now will not help.
                    if (res.status === 202) {
                        return settle(unsaved());
                    }
                    // ok but not saved for another reason: retry the marker path, give up for the did path.
                    if (!hasDid && attempt < maxAttempts - 1) {
                        await sleep(backoff[Math.min(attempt, backoff.length - 1)]);
                        continue;
                    }
                    return settle(unsaved());
                }

                if (res.status === 403 || res.status === 409 || res.status === 422) {
                    const firstError = data?.errors ? Object.values(data.errors).flat()[0] : null;
                    const message = String(data?.message || firstError || t('Upload18 could not accept this video.'));
                    return settle({ saved: false, refused: message });
                }

                // 401 / 419: the session ran out during a long upload. The did path is still finished by /complete
                // (the server kept the draft); the marker path cannot be registered.
                if (res.status === 401 || res.status === 419) {
                    return settle(unsaved());
                }

                // 429 / 5xx: retryable, honouring the body's retry_after when present.
                if (attempt < maxAttempts - 1) {
                    const retryAfter = numericRetryAfter(data?.retry_after);
                    await sleep(retryAfter ?? backoff[Math.min(attempt, backoff.length - 1)]);
                    continue;
                }
                return settle(unsaved());
            }

            return settle(unsaved());
        })();
    }

    // Re-send the announce from "Keep waiting" / "Retry finishing" when the last attempt did not keep a draft and
    // was not an outright refusal (R3): the pending cap may have cleared, or a transient failure may be over.
    const reannounceIfNeeded = (resume: ResumeState) => {
        const last = resume.announceResult;
        if (last && !last.saved && !last.refused) {
            const nodeResult: NodeUploadResult = {
                did: resume.ids.did || null,
                marker: resume.ids.marker,
                assembling: !resume.ids.did,
                duplicate: Boolean(resume.ids.duplicate),
            };
            resume.announceResult = null;
            resume.announce = announceUpload(resume, nodeResult);
        }
    };

    const keepWaiting = async () => {
        const resume = resumeRef.current;
        if (!resume || recovery?.busy) return;

        setRecovery(null);
        setError('');
        setStatusText(t('Processing video on Upload18...'));
        setProgress(92);

        reannounceIfNeeded(resume);

        try {
            await waitThenFinish(resume);
        } catch (err: any) {
            if (!resume.signal.aborted) {
                setLoading(false);
                setError(err?.message || t('Upload failed. Please try again.'));
            }
        }
    }

    const retryFinishing = async () => {
        const resume = resumeRef.current;
        if (!resume || !recovery || recovery.busy) return;

        setRecovery({ ...recovery, busy: true, note: '' });
        reannounceIfNeeded(resume);

        try {
            const announced = await settleWithin(resume.announce, 20000, { saved: false, refused: null });
            if (announced.refused) throw new Error(announced.refused);

            await finishUpload(resume, announced.saved);
        } catch (err: any) {
            if (!resume.signal.aborted) {
                setRecovery(null);
                setLoading(false);
                setError(err?.message || t('Upload failed. Please try again.'));
            }
        }
    }

    // Poll the site's status endpoint (CONTRACT_130 §5) by did, or by marker while the node is still assembling.
    // Returns the status once the video is ready; throws on a reported failure, a refusal, the "could not
    // register" case, or the 10-minute cap. Every wait and fetch is tied to this run's own signal (R2).
    async function pollForStatus(resume: ResumeState): Promise<Upload18StatusResult> {
        const maxWait = 600000;
        const pollInterval = 10000;
        let elapsed = 0;
        const statusUrl = resume.config.status_url || (configendpoint ? configendpoint.replace(/\/config\/?$/, '/status') : '/api/videos/upload18/status');

        while (elapsed < maxWait) {
            if (resume.signal.aborted) throw new Error('Upload cancelled');

            // The announce ("never lose a video") settled with a terminal outcome.
            const announced = resume.announceResult;
            if (announced) {
                if (announced.refused) throw new Error(announced.refused);
                // No real did will ever arrive while the site holds no marker claim (the server answers
                // "assembling" forever), so stop instead of spinning to the 10-minute cap (R3).
                if (!resume.ids.did && announced.unregistered) {
                    const stuck: any = new Error('announce-unregistered');
                    stuck.code = 'announce-unregistered';
                    throw stuck;
                }
            }

            let data: Upload18StatusResult | null = null;

            try {
                const url = new URL(statusUrl, window.location.origin);
                if (resume.ids.did) {
                    url.searchParams.set('did', resume.ids.did);
                    if (resume.ids.vid) url.searchParams.set('vid', resume.ids.vid);
                } else {
                    url.searchParams.set('marker', resume.ids.marker);
                }

                const res = await fetch(url.toString(), {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    signal: resume.signal,
                });

                if (res.ok) {
                    data = await res.json();
                }
            } catch {
                // A network blip (or this run's Cancel): ignore and let the loop re-check the signal.
                data = null;
            }

            if (data) {
                if (data.failed) {
                    throw new Error(
                        typeof data.message === 'string' && data.message !== ''
                            ? data.message
                            : t('The processing of your video failed.')
                    );
                }

                // The server swaps the marker placeholder for the real did/vid once it finds the file.
                if (data.did && !resume.ids.did) resume.ids.did = data.did;
                if (data.vid && !resume.ids.vid) resume.ids.vid = data.vid;

                if (data.ready && data.vid) {
                    return data;
                }
            }

            if (resume.signal.aborted) throw new Error('Upload cancelled');

            updateProcessingText(data, elapsed);

            await sleep(pollInterval, resume.signal);
            elapsed += pollInterval;
        }

        // Not an error for the member: the caller offers "Keep waiting" and "Retry finishing".
        const timeout: any = new Error(t('Video processing timed out. Please try again.'));
        timeout.code = 'processing-timeout';
        throw timeout;
    }

    function updateProcessingText(data: Upload18StatusResult | null, elapsed: number) {
        const pct = data && typeof data.pct === 'number' && Number.isFinite(data.pct)
            ? Math.max(0, Math.min(100, Math.round(data.pct)))
            : null;
        const eta = data && typeof data.eta_s === 'number' && Number.isFinite(data.eta_s) && data.eta_s > 0
            ? Math.round(data.eta_s)
            : null;

        // Show the state Upload18 reports (CONTRACT_130 §5) when given (brief item 1), combined with the percent
        // and ETA when present; otherwise the elapsed wait. Falls back to the generic "processing" label.
        const label = describeUpload18State(data?.state) || t('Processing video on Upload18...');

        let detail: string;
        if (pct !== null && eta !== null) {
            detail = t('{percent}%, about {eta}s left', { percent: pct.toString(), eta: eta.toString() });
        } else if (pct !== null) {
            detail = t('{percent}%', { percent: pct.toString() });
        } else {
            detail = t('{seconds}s', { seconds: Math.round(elapsed / 1000).toString() });
        }

        setStatusText(`${label} (${detail})`);
    }

    // The known Upload18 processing states (CONTRACT_130 §5) → short localised labels; '' for unknown states.
    function describeUpload18State(state: unknown): string {
        switch (String(state ?? '').toLowerCase()) {
            case 'assembling': return t('Assembling your video...');
            case 'queued': return t('Waiting in the processing queue...');
            case 'reencoding': return t('Re-encoding your video...');
            case 'processing': return t('Processing video on Upload18...');
            default: return '';
        }
    }

    // The recovery panel shown when the site could not register a marker-only upload (R3): honest copy instead of
    // the "still processing" wording, with the retry buttons still available.
    function unregisteredRecovery(): Recovery {
        return {
            saved: false,
            busy: false,
            note: '',
            heading: t('We could not register your upload yet.'),
            body: t('Your video is on Upload18, but the site has not saved it yet. Use "Retry finishing" to try again, or keep waiting.'),
        };
    }

    // A localised message for an internal node-upload failure, mapped from its code so the member never sees a raw
    // English string (R10).
    function nodeUploadErrorText(err: NodeUploadError): string {
        switch (err.code) {
            case 'timeout':
                return t('The upload timed out. Please check your connection and try again.');
            case 'network':
                return t('A network error interrupted the upload. Please try again.');
            case 'session_expired':
                return t('The upload session expired. Please try again.');
            case 'no_upload_url':
                return t('Could not start the upload. Please try again.');
            case 'http':
            case 'exhausted':
            default:
                return t('The upload could not be completed. Please try again.');
        }
    }

    // A localised message for a server-path failure. The site's own JSON error messages are already localised, so
    // an 'http' failure keeps the server's message when it sent one (R10).
    function serverUploadErrorText(error: unknown): string {
        if (error instanceof ServerUploadError) {
            switch (error.code) {
                case 'timeout':
                    return t('The upload timed out. Please check your connection and try again.');
                case 'network':
                    return t('A network error interrupted the upload. Please try again.');
                case 'not_configured':
                    return t('Could not start the upload. Please try again.');
                case 'http':
                    return error.message || t('The upload could not be completed. Please try again.');
                default:
                    return t('The upload could not be completed. Please try again.');
            }
        }
        return t('The upload could not be completed. Please try again.');
    }

    function numericRetryAfter(value: unknown): number | null {
        const seconds = typeof value === 'number' ? value : typeof value === 'string' ? Number(value) : NaN;
        if (!Number.isFinite(seconds) || seconds < 0) return null;
        return Math.min(120000, Math.round(seconds * 1000));
    }

    // Abortable sleep: resolves after `ms`, or at once when `signal` aborts (so Cancel interrupts a poll wait, R2).
    function sleep(ms: number, signal?: AbortSignal): Promise<void> {
        return new Promise(resolve => {
            if (signal?.aborted) { resolve(); return; }

            let done = false;
            const finish = () => {
                if (done) return;
                done = true;
                clearTimeout(timer);
                signal?.removeEventListener('abort', finish);
                resolve();
            };

            const timer = setTimeout(finish, ms);
            signal?.addEventListener('abort', finish, { once: true });
        });
    }

    const cancel = () => {
        abortRef.current?.abort();
        setLoading(false);
        setProgress(0);
        setStatusText('');
    }

    const browse = () => {
        setError('');
        input.current?.click();
    }

    const acceptDroppedFile = (file: File) => {
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(file);

        if (input.current) {
            input.current.files = dataTransfer.files;
            change({ currentTarget: input.current } as ChangeEvent<HTMLInputElement>);
        }
    }

    return (
        <div className={"video-upload-state" + (loading && !error ? ' is-uploading' : '')}>
            {
                (!loading || error) &&
                <div
                    className={"video-upload-dropzone" + (isDrag ? ' is-drag' : '')}
                    onClick={browse}
                    onKeyDown={(event: any) => {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            browse();
                        }
                    }}
                    role="button"
                    tabIndex={0}
                >
                    <input
                        id="video-upload-file"
                        type="file"
                        name="file"
                        accept={accept}
                        className="video-upload-dropzone__input"
                        ref={input}
                        onChange={change}
                    />
                    <div
                        className="video-upload-dropzone__frame"
                        onDragEnter={() => setDrag(true)}
                        onDragLeave={() => setDrag(false)}
                        onDragOver={(e: any) => { e.preventDefault(); setDrag(true); }}
                        onDrop={(e: any) => {
                            e.preventDefault();
                            setDrag(false);
                            const file = e.dataTransfer?.files?.[0];
                            if (file) {
                                acceptDroppedFile(file);
                            }
                        }}
                    >
                        <div className="video-upload-orbit" aria-hidden="true">
                            <span className="video-upload-orbit__trail"></span>
                            <span className="video-upload-orbit__core">
                                <i className="fa-solid fa-cloud-arrow-up"></i>
                            </span>
                            <span className="video-upload-orbit__spark is-one"></span>
                            <span className="video-upload-orbit__spark is-two"></span>
                        </div>
                        <div className="video-upload-dropzone__copy">
                            <strong>{t('Drag and drop video file to upload')}</strong>
                            <span>{t('Your video will be private until you publish them')}</span>
                        </div>
                        <button
                            type="button"
                            className="btn btn-primary text-uppercase video-upload-dropzone__button"
                            onClick={(e) => { e.stopPropagation(); browse(); }}
                        >
                            <i className="fa-solid fa-plus"></i>
                            {t('Select file')}
                        </button>
                    </div>
                </div>

            }
            {
                error &&
                <div className="alert alert-danger video-upload-error" role="alert">
                    <i className="fa-solid fa-triangle-exclamation"></i>
                    <strong>{error}</strong>
                </div>
            }
            {
                (loading && !error) &&
                <div className="video-upload-progress-panel">
                    <div
                        className="video-upload-progress-ring"
                        role="progressbar"
                        aria-valuenow={progress}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        style={{'--avd-upload-progress': `${progress * 3.6}deg`} as any}
                    >
                        <span>{progress}%</span>
                    </div>
                    {
                        recovery
                            ? <div className="video-upload-progress-copy" data-upload-recovery={recovery.saved ? 'saved' : 'waiting'}>
                                <h2>{recovery.heading ?? (recovery.saved ? t('Your video is safe.') : t('Upload18 is still processing your video.'))}</h2>
                                <span role="status" aria-live="polite">
                                    {recovery.body ?? (recovery.saved
                                        ? t('Upload18 is still processing it. It will appear in your studio when it is ready, so you can close this page.')
                                        : t('Keep this page open and try again in a minute.'))}
                                </span>
                                {recovery.note && <small className="d-block text-muted mt-1">{recovery.note}</small>}
                                <div className="d-flex flex-wrap justify-content-center gap-2 mt-3">
                                    <button type="button" className="btn btn-primary" onClick={keepWaiting} disabled={recovery.busy}>
                                        {t('Keep waiting')}
                                    </button>
                                    <button type="button" className="btn btn-outline-primary" onClick={retryFinishing} disabled={recovery.busy}>
                                        {recovery.busy && <span className="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>}
                                        {t('Retry finishing')}
                                    </button>
                                </div>
                            </div>
                            : <div className="video-upload-progress-copy">
                                <h2>{t('Your video is uploading ...')}</h2>
                                {statusText && <span role="status" aria-live="polite">{statusText}</span>}
                            </div>
                    }
                    {
                        !(recovery && recovery.saved) &&
                        <div className="alert alert-danger video-upload-warn">
                            <i className="fa-solid fa-circle-exclamation"></i>
                            {t('Dont quit or reload page please')}
                        </div>
                    }
                    <div className="progress video-upload-progress-bar">
                        <div
                            className="progress-bar progress-bar-striped progress-bar-animated"
                            style={{width: progress + '%'}}
                        />
                    </div>
                    <button className="btn btn-secondary text-uppercase" onClick={cancel}>
                        {t('Cancel Upload')}
                    </button>
                </div>
            }
        </div>
    )
}
