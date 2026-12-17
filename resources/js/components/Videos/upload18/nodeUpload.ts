// Direct browser -> storage-node upload (CONTRACT_130 §3). The site hands the browser a signed node URL
// (from Upload18 `POST /directupload`); the browser posts Dropzone-style pieces straight to it with NO
// credentials and NO custom headers (the node answers CORS with `Access-Control-Allow-Origin: *`).
// The signed URL is not IP-bound, so this works from any visitor. Rules enforced here:
//   - piece 0 goes first and alone; pieces 1..n-1 then run up to 3 at a time, dropping to one after any
//     stall or retry so the retries stop fighting each other for a thin uplink;
//   - a file is never restarted once any piece has succeeded, except a 401 upload_key_expired on piece 0
//     (one fresh config, before any piece succeeded, a new marker is allowed);
//   - each piece is retried on 429 / 5xx / network / stall up to 8 attempts with backoff 2/5/10/20/30s,
//     honouring the node's `retry_after` (from the JSON body — the Retry-After header is not readable
//     cross-origin); 413 stops with a clear message; code 0 fails with the node's message;
//   - a piece is aborted only when it makes no progress for an inactivity window (short while sending, generous
//     while awaiting the node's reply), never on a fixed total deadline, so a slow-but-progressing upload lives;
//   - the whole parallel phase shares one AbortController: the member's Cancel and the first fatal error both
//     abort it, so sibling pieces and their backoff waits stop at once;
//   - progress is reported per byte across all in-flight pieces.

import { Upload18UploadConfig } from '@/types';
import { buildUploadFileName, resolveMarker } from './marker';
import { parseNodeResponse } from './nodeResponse';

const MAX_ATTEMPTS_PER_PIECE = 8;
const BACKOFF_SECONDS = [2, 5, 10, 20, 30];
const MAX_RETRY_AFTER_MS = 120_000;
const DEFAULT_NODE_CHUNK_BYTES = 50_000_000; // Upload18 recommended_chunk_bytes
const HARD_MAX_CHUNK_BYTES = 52_428_800; // Upload18 max_chunk_bytes
const MAX_PARALLEL_PIECES = 3;
// Abort a piece only after this long with NO upload progress (an inactivity timer, not a total deadline): a
// 50 MB piece on a thin uplink keeps making progress, so it is never falsely timed out.
const UPLOAD_STALL_MS = 90_000;
// Once the bytes are all sent, give the node this long to answer: the final chunk may assemble before it
// replies, so this window is generous (it matches the 1.2.3 total timeout) and resets on any download progress.
const RESPONSE_TIMEOUT_MS = 600_000;
const TIMEOUT_MESSAGE = 'Upload timed out';

export type NodeUploadResult = {
    // The real did when the node registered the file immediately; null when the file is still assembling and
    // the server must resolve the did from the marker.
    did: string | null;
    marker: string;
    assembling: boolean;
    duplicate: boolean;
};

export type NodeUploadPhase =
    | { kind: 'uploading'; current: number; total: number }
    | { kind: 'retry'; attempt: number; seconds: number };

export interface NodeUploadCallbacks {
    /** Fraction of the whole file sent so far, 0..1 (summed across all pieces, per byte). */
    onProgress: (fraction: number) => void;
    /** A human-visible phase change the component turns into localised status text. */
    onPhase: (phase: NodeUploadPhase) => void;
    /** Ask the site for a fresh upload config (used once on a piece-0 401 before any piece succeeded). */
    refreshConfig: () => Promise<Upload18UploadConfig>;
    /** Cancels in-flight pieces and interrupts backoff waits. */
    signal: AbortSignal;
}

export type NodeUploadErrorKind =
    | 'cancelled' // the member cancelled
    | 'chunk_too_large' // 413: the node rejected the piece size (admin must lower the chunk size)
    | 'failed' // the node refused the upload (code 0 / non-retryable 4xx)
    | 'transport'; // network / timeout / exhausted 429-5xx retries

// A machine-readable reason so VideoUpload can show a localised message instead of a raw English string
// (FRONTEND_I18N-10). `status` carries the node HTTP status when the reason is an HTTP error.
export type NodeUploadErrorCode =
    | 'cancelled'
    | 'network'
    | 'timeout'
    | 'http'
    | 'exhausted'
    | 'session_expired'
    | 'no_upload_url'
    | 'node_refused'
    | 'chunk_too_large'
    | 'aborted';

export class NodeUploadError extends Error {
    readonly kind: NodeUploadErrorKind;
    readonly code: NodeUploadErrorCode;
    readonly status?: number;
    /** Only a failure before any piece succeeded may fall back to the server path. */
    readonly canFallback: boolean;
    /** A fresh config to fall back with, when a piece-0 refresh returned a server-mode config. */
    readonly fallbackConfig?: Upload18UploadConfig;

    constructor(
        kind: NodeUploadErrorKind,
        message: string,
        options: {
            code?: NodeUploadErrorCode;
            status?: number;
            canFallback?: boolean;
            fallbackConfig?: Upload18UploadConfig;
        } = {},
    ) {
        super(message);
        this.name = 'NodeUploadError';
        this.kind = kind;
        this.code = options.code ?? defaultCodeForKind(kind);
        this.status = options.status;
        this.canFallback = options.canFallback ?? false;
        this.fallbackConfig = options.fallbackConfig;
    }
}

function defaultCodeForKind(kind: NodeUploadErrorKind): NodeUploadErrorCode {
    switch (kind) {
        case 'cancelled':
            return 'cancelled';
        case 'chunk_too_large':
            return 'chunk_too_large';
        case 'failed':
            return 'node_refused';
        case 'transport':
            return 'network';
    }
}

type PieceOutcome = { did: string | null; assembling: boolean; duplicate: boolean };

/** The byte size each piece is cut to, clamped to what the node accepts. */
export function resolveNodeChunkBytes(config: Upload18UploadConfig): number {
    const requested = Number.parseInt(String(config.chunk_size ?? ''), 10);
    const maxRaw = Number.parseInt(String(config.max_chunk_size ?? ''), 10);
    const max = Number.isFinite(maxRaw) && maxRaw > 0 ? Math.min(maxRaw, HARD_MAX_CHUNK_BYTES) : HARD_MAX_CHUNK_BYTES;
    const base = Number.isFinite(requested) && requested > 0 ? requested : DEFAULT_NODE_CHUNK_BYTES;
    return Math.max(1, Math.min(base, max));
}

/**
 * Upload `file` to the signed node URL in `config`. Resolves with the did (or an assembling marker) once the
 * whole file is on the node; rejects with a {@link NodeUploadError} otherwise.
 */
export async function uploadToNode(
    file: File,
    config: Upload18UploadConfig,
    cbs: NodeUploadCallbacks,
): Promise<NodeUploadResult> {
    const chunkBytes = resolveNodeChunkBytes(config);
    const total = file.size;
    const pieceCount = Math.max(1, Math.ceil(total / chunkBytes));
    const fileField = typeof config.file_field === 'string' && config.file_field.trim() !== '' ? config.file_field.trim() : 'video';

    const loadedPerPiece = new Array<number>(pieceCount).fill(0);
    const outcomes = new Array<PieceOutcome | null>(pieceCount).fill(null);

    const initialMarker = resolveMarker(config.marker);
    const session = {
        marker: initialMarker,
        uploadUrl: String(config.upload_url ?? ''),
        fileName: buildUploadFileName(file.name, initialMarker),
        anyPieceSucceeded: false,
        configRefreshed: false,
    };

    // Once any piece stalls or retries we stop sending pieces in parallel (they would only fight each other for
    // the uplink). The parallel dispatcher reads this to drop its concurrency limit to one (R4).
    let serialized = false;
    // The first fatal error of the parallel phase; set it aborts the sibling pieces (R8).
    let fatal: NodeUploadError | null = null;

    const reportProgress = () => {
        const sent = loadedPerPiece.reduce((sum, value) => sum + value, 0);
        cbs.onProgress(total > 0 ? Math.min(1, sent / total) : 1);
    };

    const throwIfCancelled = () => {
        if (cbs.signal.aborted) {
            throw new NodeUploadError('cancelled', 'Upload cancelled');
        }
    };

    if (!session.uploadUrl) {
        throw new NodeUploadError('transport', 'No upload URL in the upload configuration', {
            code: 'no_upload_url',
            canFallback: true,
        });
    }

    // ---- Piece 0: first and alone (the node requires chunk 0 to finish before 1..n-1). ----
    while (true) {
        throwIfCancelled();
        try {
            outcomes[0] = await sendPieceWithRetry(0, cbs.signal);
            session.anyPieceSucceeded = true;
            break;
        } catch (error) {
            if (error instanceof NodeUploadError && error.kind === 'cancelled') {
                throw error;
            }

            // A 401 on piece 0, before anything succeeded: one fresh config, then retry piece 0 once.
            if (isKeyExpired(error) && !session.anyPieceSucceeded && !session.configRefreshed) {
                session.configRefreshed = true;
                const fresh = await safeRefreshConfig(cbs.refreshConfig);

                if (fresh && isNodeMode(fresh) && typeof fresh.upload_url === 'string' && fresh.upload_url !== '') {
                    session.marker = resolveMarker(fresh.marker ?? session.marker);
                    session.uploadUrl = fresh.upload_url;
                    session.fileName = buildUploadFileName(file.name, session.marker);
                    loadedPerPiece[0] = 0;
                    reportProgress();
                    continue;
                }

                // The refresh could not give us a node URL: fall back to the server path if one is offered.
                throw new NodeUploadError('transport', 'The upload session expired', {
                    code: 'session_expired',
                    canFallback: true,
                    fallbackConfig: fresh && canServerFallback(fresh) ? fresh : undefined,
                });
            }

            if (isKeyExpired(error)) {
                // 401 after a piece already succeeded, or after the single allowed refresh: the node upload
                // cannot restart. Fall back to the server path only when nothing has been sent yet.
                throw new NodeUploadError('transport', 'The upload session expired', {
                    code: 'session_expired',
                    canFallback: !session.anyPieceSucceeded,
                });
            }

            throw error;
        }
    }

    // ---- Pieces 1..n-1: up to MAX_PARALLEL_PIECES at a time, one at a time after any stall/retry. ----
    if (pieceCount > 1) {
        const indices: number[] = [];
        for (let i = 1; i < pieceCount; i++) {
            indices.push(i);
        }

        // One controller for the whole parallel phase: it fires on the member's Cancel OR as soon as any piece
        // fails fatally, so the other in-flight XHRs and their backoff waits stop at once (R8) instead of
        // uploading 50 MB more for an upload that has already failed.
        const parallelAbort = new AbortController();
        const linkCancel = () => parallelAbort.abort();
        if (cbs.signal.aborted) {
            parallelAbort.abort();
        } else {
            cbs.signal.addEventListener('abort', linkCancel, { once: true });
        }

        const failFatal = (error: NodeUploadError) => {
            if (!fatal) {
                fatal = error;
                parallelAbort.abort();
            }
        };

        let next = 0;
        const inFlight = new Set<Promise<void>>();

        const startPiece = () => {
            const index = indices[next++];
            const task = (async () => {
                try {
                    outcomes[index] = await sendPieceWithRetry(index, parallelAbort.signal);
                } catch (error) {
                    if (cbs.signal.aborted) {
                        failFatal(new NodeUploadError('cancelled', 'Upload cancelled'));
                    } else {
                        // The first real fatal error wins; aborted siblings call this too but it is a no-op.
                        failFatal(toFatalError(error, session.anyPieceSucceeded));
                    }
                }
            })();
            const tracked = task.finally(() => {
                inFlight.delete(tracked);
            });
            inFlight.add(tracked);
        };

        while (next < indices.length && !fatal && !cbs.signal.aborted) {
            const limit = serialized ? 1 : MAX_PARALLEL_PIECES;
            if (inFlight.size < limit) {
                startPiece();
            } else {
                await Promise.race(inFlight);
            }
        }
        await Promise.all(inFlight);

        cbs.signal.removeEventListener('abort', linkCancel);

        if (fatal) {
            throw fatal;
        }
        throwIfCancelled();
    }

    // ---- Decide the result from whichever piece carried the completion signal. ----
    for (const outcome of outcomes) {
        if (outcome && outcome.did) {
            return { did: outcome.did, marker: session.marker, assembling: false, duplicate: outcome.duplicate };
        }
    }
    for (const outcome of outcomes) {
        if (outcome && outcome.assembling) {
            return { did: null, marker: session.marker, assembling: true, duplicate: false };
        }
    }

    // Every piece was accepted but the node never signalled completion: the whole file is there, so let the
    // server resolve it by marker rather than lose it.
    return { did: null, marker: session.marker, assembling: true, duplicate: false };

    // ---------------------------------------------------------------------------------------------

    async function sendPieceWithRetry(index: number, xhrSignal: AbortSignal): Promise<PieceOutcome> {
        const start = index * chunkBytes;
        const end = Math.min(start + chunkBytes, total);
        const pieceSize = end - start;

        for (let attempt = 0; attempt < MAX_ATTEMPTS_PER_PIECE; attempt++) {
            if (cbs.signal.aborted) {
                throw new NodeUploadError('cancelled', 'Upload cancelled');
            }
            // A sibling piece already failed fatally: stop at once (R8). This secondary error is ignored because
            // the first fatal error is the one thrown by the parallel phase.
            if (fatal) {
                throw new NodeUploadError('transport', 'Upload aborted', { code: 'aborted', canFallback: false });
            }

            if (attempt === 0) {
                cbs.onPhase({ kind: 'uploading', current: index + 1, total: pieceCount });
            }

            const formData = new FormData();
            formData.append('dzuuid', session.marker);
            formData.append('dzchunkindex', String(index));
            formData.append('dztotalchunkcount', String(pieceCount));
            formData.append('dztotalfilesize', String(total));
            formData.append('dzchunksize', String(chunkBytes));
            formData.append('dzchunkbyteoffset', String(start));
            formData.append(fileField, file.slice(start, end), session.fileName);

            loadedPerPiece[index] = 0;
            reportProgress();

            let raw: { status: number; text: string; retryAfter: string | null };
            try {
                raw = await postNodeChunk(session.uploadUrl, formData, {
                    signal: xhrSignal,
                    onProgress: (loaded) => {
                        loadedPerPiece[index] = Math.min(loaded, pieceSize);
                        reportProgress();
                    },
                });
            } catch (error) {
                if (cbs.signal.aborted) {
                    throw new NodeUploadError('cancelled', 'Upload cancelled');
                }
                if (fatal) {
                    throw new NodeUploadError('transport', 'Upload aborted', { code: 'aborted', canFallback: false });
                }
                // Network error or stall timeout: a retryable transport failure. Drop to one piece at a time so
                // the retries stop sharing the uplink (R4).
                const timedOut = messageOf(error) === TIMEOUT_MESSAGE;
                if (attempt >= MAX_ATTEMPTS_PER_PIECE - 1) {
                    throw new NodeUploadError('transport', messageOf(error) || 'Network error', {
                        code: timedOut ? 'timeout' : 'network',
                        canFallback: !session.anyPieceSucceeded,
                    });
                }
                serialized = true;
                await waitBeforeRetry(attempt, null, xhrSignal);
                continue;
            }

            loadedPerPiece[index] = pieceSize;
            reportProgress();

            const parsed = parseNodeResponse(raw.status, raw.text);

            switch (parsed.kind) {
                case 'empty-success':
                    return { did: null, assembling: false, duplicate: false };
                case 'final':
                    return { did: parsed.did ?? null, assembling: false, duplicate: parsed.duplicate ?? false };
                case 'assembling':
                    return { did: null, assembling: true, duplicate: false };
                case 'failed':
                    // A node refusal (code 0 / non-retryable 4xx): the owner's server fallback may still rescue
                    // it when nothing has been sent yet (R6). The message is the node's own `msg` when it gave
                    // one, else empty so VideoUpload shows a clean localised line.
                    throw new NodeUploadError('failed', parsed.message || '', {
                        code: 'node_refused',
                        canFallback: !session.anyPieceSucceeded,
                    });
                case 'too-large':
                    throw new NodeUploadError('chunk_too_large', parsed.message || '', {
                        code: 'chunk_too_large',
                        canFallback: !session.anyPieceSucceeded,
                    });
                case 'key-expired':
                    // Surfaced to uploadToNode, which decides whether a fresh config is still allowed. The
                    // message is a sentinel matched by isKeyExpired(); do not change it.
                    throw new NodeUploadError('transport', 'upload_key_expired', { code: 'session_expired', canFallback: false });
                case 'retry':
                    if (attempt >= MAX_ATTEMPTS_PER_PIECE - 1) {
                        throw new NodeUploadError('transport', parsed.message || `HTTP ${raw.status}`, {
                            code: 'http',
                            status: raw.status,
                            canFallback: !session.anyPieceSucceeded,
                        });
                    }
                    serialized = true;
                    // Prefer the body's retry_after (readable) over the Retry-After header (usually not).
                    await waitBeforeRetry(attempt, parsed.retryAfter ?? raw.retryAfter, xhrSignal);
                    continue;
            }
        }

        throw new NodeUploadError('transport', 'Upload retries exhausted', {
            code: 'exhausted',
            canFallback: !session.anyPieceSucceeded,
        });
    }

    async function waitBeforeRetry(attempt: number, retryAfterValue: string | null, signal: AbortSignal): Promise<void> {
        const backoff = BACKOFF_SECONDS[Math.min(attempt, BACKOFF_SECONDS.length - 1)] * 1000;
        const retryAfter = parseRetryAfter(retryAfterValue);
        const waitMs = retryAfter !== null ? Math.max(backoff, retryAfter) : backoff;
        cbs.onPhase({ kind: 'retry', attempt: attempt + 2, seconds: Math.round(waitMs / 1000) });
        await interruptibleSleep(waitMs, () => signal.aborted || cbs.signal.aborted);
    }
}

// A key-expired piece was surfaced as a transport error whose message is the sentinel 'upload_key_expired'.
function isKeyExpired(error: unknown): boolean {
    return error instanceof NodeUploadError && error.kind === 'transport' && error.message === 'upload_key_expired';
}

function toFatalError(error: unknown, anyPieceSucceeded: boolean): NodeUploadError {
    if (error instanceof NodeUploadError) {
        if (isKeyExpired(error)) {
            // The signed URL expired mid-upload after piece 0: nothing to restart, no fallback.
            return new NodeUploadError('transport', 'The upload session expired', { code: 'session_expired', canFallback: false });
        }
        return error;
    }
    const timedOut = messageOf(error) === TIMEOUT_MESSAGE;
    return new NodeUploadError('transport', messageOf(error) || 'Upload failed', {
        code: timedOut ? 'timeout' : 'network',
        canFallback: !anyPieceSucceeded,
    });
}

function isNodeMode(config: Upload18UploadConfig): boolean {
    return config.upload_mode !== 'server';
}

function canServerFallback(config: Upload18UploadConfig): boolean {
    return Boolean(config.allow_server_fallback) && typeof config.server_chunk_url === 'string' && config.server_chunk_url !== '';
}

async function safeRefreshConfig(refresh: () => Promise<Upload18UploadConfig>): Promise<Upload18UploadConfig | null> {
    try {
        return await refresh();
    } catch {
        return null;
    }
}

function parseRetryAfter(value: string | null): number | null {
    if (!value) return null;

    const seconds = Number(value);
    if (Number.isFinite(seconds)) {
        return Math.min(MAX_RETRY_AFTER_MS, Math.max(0, seconds * 1000));
    }

    const date = Date.parse(value);
    if (!Number.isNaN(date)) {
        return Math.min(MAX_RETRY_AFTER_MS, Math.max(0, date - Date.now()));
    }

    return null;
}

function messageOf(error: unknown): string {
    if (error instanceof Error) return error.message;
    return typeof error === 'string' ? error : '';
}

function interruptibleSleep(ms: number, shouldStop: () => boolean): Promise<void> {
    return new Promise((resolve) => {
        if (ms <= 0 || shouldStop()) {
            resolve();
            return;
        }

        const step = 200;
        let elapsed = 0;

        const tick = () => {
            if (shouldStop() || elapsed >= ms) {
                resolve();
                return;
            }
            const wait = Math.min(step, ms - elapsed);
            elapsed += wait;
            setTimeout(tick, wait);
        };

        tick();
    });
}

// Low-level POST of one piece. XHR (not fetch) so we get real per-byte upload progress. No credentials and no
// custom request headers are sent, but registering an upload progress listener (xhr.upload.onprogress, which we
// need for the progress bar) makes this a NON-simple request, so the browser DOES send a CORS preflight; the
// storage node answers OPTIONS with Access-Control-Allow-Origin/Headers/Methods `*` (Max-Age 1000), so the
// preflight passes and is then cached. There is no fixed total timeout (which killed slow-but-progressing
// uploads on thin uplinks when several 50 MB pieces shared the link); instead a stall timer aborts a piece only
// after an inactivity window with no progress — UPLOAD_STALL_MS while the bytes go up, the generous
// RESPONSE_TIMEOUT_MS once they are all sent (the final chunk may assemble before the node replies). The raw
// status, body text and Retry-After header are returned for the parser (the header is usually unreadable
// cross-origin, so the parser also reads retry_after from the JSON body); an empty body is left as the node sent it.
function postNodeChunk(
    url: string,
    formData: FormData,
    options: { signal: AbortSignal; onProgress: (loaded: number) => void },
): Promise<{ status: number; text: string; retryAfter: string | null }> {
    return new Promise((resolve, reject) => {
        if (options.signal.aborted) {
            reject(abortError());
            return;
        }

        const xhr = new XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.withCredentials = false;

        // Inactivity (stall) timer: reset on every progress event, fire only after a quiet window. The window is
        // short while the bytes go up (a stalled uplink) and generous once they are all sent (the node assembling
        // before it replies).
        let stalled = false;
        let stallTimer: ReturnType<typeof setTimeout> | null = null;
        const clearStall = () => {
            if (stallTimer !== null) {
                clearTimeout(stallTimer);
                stallTimer = null;
            }
        };
        const armStall = (ms: number) => {
            clearStall();
            stallTimer = setTimeout(() => {
                stalled = true;
                try {
                    xhr.abort();
                } catch {}
            }, ms);
        };

        const onAbort = () => {
            try {
                xhr.abort();
            } catch {}
        };
        options.signal.addEventListener('abort', onAbort, { once: true });
        const cleanup = () => {
            clearStall();
            options.signal.removeEventListener('abort', onAbort);
        };

        xhr.upload.onprogress = (event) => {
            armStall(UPLOAD_STALL_MS);
            if (event.lengthComputable) {
                options.onProgress(event.loaded);
            }
        };
        // All bytes sent: now wait (generously) for the node to answer.
        xhr.upload.onload = () => {
            armStall(RESPONSE_TIMEOUT_MS);
        };
        // Any download progress on the reply also means "not stalled".
        xhr.onprogress = () => {
            armStall(RESPONSE_TIMEOUT_MS);
        };

        xhr.onload = () => {
            cleanup();
            resolve({
                status: xhr.status,
                text: xhr.responseText || '',
                retryAfter: xhr.getResponseHeader('Retry-After'),
            });
        };
        xhr.onerror = () => {
            cleanup();
            reject(new Error('Network error'));
        };
        xhr.onabort = () => {
            cleanup();
            // A stall-driven abort is a retryable timeout; a signal-driven abort is the member's Cancel.
            reject(stalled && !options.signal.aborted ? new Error(TIMEOUT_MESSAGE) : abortError());
        };

        xhr.send(formData);
        armStall(UPLOAD_STALL_MS);
    });
}

function abortError(): Error {
    const error = new Error('Upload cancelled');
    error.name = 'AbortError';
    return error;
}
