// Server-side fallback upload (CONTRACT_130 §7, brief item 2): the member's browser streams resumable chunks
// to the SITE (same-origin, with CSRF), and a queued job on the server does the actual Upload18 transfer.
// This is the unchanged 1.2.3 path, kept exactly as it was so the fallback keeps working byte-for-byte; the
// only addition is honouring an AbortSignal so Cancel stops it just like the direct path.

import { Upload18UploadConfig } from '@/types';

const DEFAULT_SERVER_CHUNK_SIZE = 5_000_000;
const SERVER_CHUNK_TIMEOUT_MS = 600_000;

// A machine-readable reason for a server-path failure so VideoUpload can show a localised message instead of a
// raw English string (FRONTEND_I18N-10). `status` is the site HTTP status when the reason is an HTTP error; the
// site's own JSON error messages are already localised, so VideoUpload may show `message` for an 'http' failure.
export type ServerUploadErrorCode =
    | 'not_configured'
    | 'incomplete'
    | 'invalid_response'
    | 'http'
    | 'network'
    | 'timeout'
    | 'cancelled';

export class ServerUploadError extends Error {
    readonly code: ServerUploadErrorCode;
    readonly status?: number;

    constructor(code: ServerUploadErrorCode, message: string, status?: number) {
        super(message);
        this.name = 'ServerUploadError';
        this.code = code;
        this.status = status;
    }
}

export type ServerUploadResult = {
    complete?: boolean;
    route?: string;
    video_id?: number | string;
    message?: string;
    [key: string]: unknown;
};

export interface ServerUploadCallbacks {
    /** Fraction of the whole file sent so far, 0..1. */
    onProgress: (fraction: number) => void;
    /** Which chunk is going out (for status text). */
    onPhase: (phase: { current: number; total: number }) => void;
    signal: AbortSignal;
}

/** A per-upload identifier for the site's resumable chunk store (unchanged 1.2.3 shape). */
function generateUploadId(): string {
    return 'u18_' + Date.now() + '_' + Math.random().toString(36).substring(2, 10);
}

function resolveServerChunkSize(config: Upload18UploadConfig): number {
    const value = Number.parseInt(String(config.server_chunk_size ?? config.chunk_size ?? ''), 10);
    return Number.isFinite(value) && value > 0 ? value : DEFAULT_SERVER_CHUNK_SIZE;
}

/**
 * Upload `file` to the site's resumable chunk endpoint. Resolves with the finish payload (`complete` + `route`)
 * or rejects with an Error. Mirrors the 1.2.3 behaviour: chunks go out back-to-back and any non-2xx rejects
 * the whole upload.
 */
export async function uploadToServer(
    file: File,
    config: Upload18UploadConfig,
    csrfToken: string,
    cbs: ServerUploadCallbacks,
): Promise<ServerUploadResult> {
    const serverChunkUrl = typeof config.server_chunk_url === 'string' ? config.server_chunk_url : '';
    if (!serverChunkUrl) {
        throw new ServerUploadError('not_configured', 'Server upload endpoint is not configured');
    }

    const chunkSize = resolveServerChunkSize(config);
    const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
    const identifier = generateUploadId();
    let lastResult: ServerUploadResult | null = null;

    for (let i = 0; i < totalChunks; i++) {
        if (cbs.signal.aborted) {
            throw new ServerUploadError('cancelled', 'Upload cancelled');
        }

        const start = i * chunkSize;
        const end = Math.min(start + chunkSize, file.size);
        const chunk = file.slice(start, end);
        const formData = new FormData();

        formData.append('resumableFilename', file.name);
        formData.append('resumableTotalSize', file.size.toString());
        formData.append('resumableIdentifier', identifier);
        formData.append('resumableChunkNumber', (i + 1).toString());
        formData.append('resumableTotalChunks', totalChunks.toString());
        formData.append('file', chunk, file.name);

        cbs.onPhase({ current: i + 1, total: totalChunks });

        lastResult = await uploadWithProgress(
            serverChunkUrl,
            formData,
            (pct) => {
                const chunkProgress = (i + pct) / totalChunks;
                cbs.onProgress(Math.min(1, chunkProgress));
            },
            {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken,
            },
            cbs.signal,
        );
    }

    if (!lastResult?.complete || !lastResult?.route) {
        throw new ServerUploadError('incomplete', (lastResult?.message as string) || 'Server upload did not complete');
    }

    return lastResult;
}

// Same-origin POST with CSRF; parses a JSON answer and rejects on a non-2xx (unchanged 1.2.3 contract).
function uploadWithProgress(
    url: string,
    formData: FormData,
    onProgress: (pct: number) => void,
    headers: Record<string, string>,
    signal: AbortSignal,
): Promise<ServerUploadResult> {
    return new Promise((resolve, reject) => {
        if (signal.aborted) {
            reject(new ServerUploadError('cancelled', 'Upload cancelled'));
            return;
        }

        const xhr = new XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.withCredentials = true;

        for (const [key, value] of Object.entries(headers)) {
            xhr.setRequestHeader(key, value);
        }

        const onAbort = () => {
            try {
                xhr.abort();
            } catch {}
        };
        signal.addEventListener('abort', onAbort, { once: true });
        const cleanup = () => signal.removeEventListener('abort', onAbort);

        xhr.upload.onprogress = (event) => {
            if (event.lengthComputable) {
                onProgress(event.loaded / event.total);
            }
        };

        xhr.onload = () => {
            cleanup();
            let data: ServerUploadResult | null = null;

            try {
                data = JSON.parse(xhr.responseText);
            } catch {
                reject(new ServerUploadError('invalid_response', 'Invalid server response', xhr.status));
                return;
            }

            if (xhr.status < 200 || xhr.status >= 300) {
                // Keep the site's own (already localised) message when it sent one; otherwise map by code.
                reject(new ServerUploadError('http', (data?.message as string) || (data as any)?.error || '', xhr.status));
                return;
            }

            resolve(data as ServerUploadResult);
        };

        xhr.onerror = () => {
            cleanup();
            reject(new ServerUploadError('network', 'Network error'));
        };
        xhr.ontimeout = () => {
            cleanup();
            reject(new ServerUploadError('timeout', 'Upload timed out'));
        };
        xhr.onabort = () => {
            cleanup();
            reject(new ServerUploadError('cancelled', 'Upload cancelled'));
        };
        xhr.timeout = SERVER_CHUNK_TIMEOUT_MS;

        xhr.send(formData);
    });
}
