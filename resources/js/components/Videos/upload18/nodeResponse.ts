// Defensive parsing of a storage-node answer (CONTRACT_130 §3, LIVE_FINDINGS "Direct-to-node"). The node
// (its host always comes from the API, never hardcoded) is quirky: non-final pieces answer 200 with an EMPTY body; the final
// piece answers 200 whose body is JSON *text* with `Content-Type: text/html` (`{"msg":"…","did":"…","code":1}`,
// did a string here); a failed assembly answers `{"code":0,"msg":…}`; a complete-but-still-assembling file
// answers `202 {"code":3,…}`; an expired signed URL answers `401 upload_key_expired` on piece 0; a piece over
// the node limit answers `413`; and 429 / 5xx / network blips must be retried. Numbers can arrive as strings
// and fields can be missing, so every read here is forgiving and an empty body is NEVER parsed as JSON.

export type NodeResponseKind =
    | 'empty-success' // a non-final piece the node accepted (200, empty or non-JSON body)
    | 'final'         // the whole file is registered: a real did is available (code 1 / a did field)
    | 'assembling'    // the whole file is complete but still assembling/registering (202 code 3) — resolve by marker
    | 'failed'        // the node refused the upload (code 0, or a non-retryable 4xx) — show the message, offer retry
    | 'key-expired'   // 401: the signed node URL expired — ask the site for a fresh config (piece 0 only)
    | 'too-large'     // 413: the piece is larger than the node accepts — stop with a clear message
    | 'retry';        // 429 / 5xx — retry the same piece with backoff (honour Retry-After)

export type NodeResponse = {
    kind: NodeResponseKind;
    did?: string | null;
    duplicate?: boolean;
    message?: string;
    // Seconds to wait before retrying, read from the JSON body (`retry_after`). The node's Retry-After *header*
    // is not CORS-exposed, so the body value is the one the browser can actually honour.
    retryAfter?: string | null;
};

/** Map a raw node answer (HTTP status + body text, which may legitimately be empty) to a decision. */
export function parseNodeResponse(status: number, rawText: string): NodeResponse {
    const text = (rawText ?? '').trim();

    if (status === 401) {
        return { kind: 'key-expired', message: extractMessage(text) };
    }

    if (status === 413) {
        return { kind: 'too-large', message: extractMessage(text) };
    }

    const json = text ? tryParseJson(text) : null;

    if (status === 202) {
        const did = json ? extractUpload18Id(json, ['did', 'id']) : null;
        if (did) {
            return { kind: 'final', did, duplicate: json ? hasUpload18Flag(json, 'duplicate') : false };
        }
        return { kind: 'assembling', message: jsonMessage(json) };
    }

    if (status >= 200 && status < 300) {
        // A non-final piece is a 200 with an empty body; any 200 with a body the node did not make JSON is
        // still a success per §3 ("Treat a 200 non-final answer with any body as success").
        if (text === '' || !json) {
            return { kind: 'empty-success' };
        }

        const code = readNumber(json, 'code');
        const did = extractUpload18Id(json, ['did', 'id']);

        if (code === 0) {
            return { kind: 'failed', message: jsonMessage(json) };
        }
        if (did) {
            return { kind: 'final', did, duplicate: hasUpload18Flag(json, 'duplicate') };
        }
        if (code === 1 || code === 3) {
            // Signalled complete but handed back no did yet: let the server resolve it by marker.
            return { kind: 'assembling', message: jsonMessage(json) };
        }

        const error = findUpload18Error(json);
        if (error) {
            return { kind: 'failed', message: jsonMessage(error) };
        }

        return { kind: 'empty-success' };
    }

    if (status === 429 || status >= 500) {
        return { kind: 'retry', message: extractMessage(text), retryAfter: readRetryAfter(json) };
    }

    // Any other 4xx is a definitive refusal we cannot retry our way out of. No synthesized "HTTP n" text: the
    // member gets a clean localised message (VideoUpload maps by code), or the node's own `msg` when it gave one.
    return { kind: 'failed', message: extractMessage(text) };
}

function tryParseJson(text: string): Record<string, unknown> | null {
    try {
        const value = JSON.parse(text);
        return value && typeof value === 'object' ? (value as Record<string, unknown>) : null;
    } catch {
        return null;
    }
}

function extractMessage(text: string): string {
    const json = text ? tryParseJson(text) : null;
    return jsonMessage(json);
}

function jsonMessage(value: Record<string, unknown> | null): string {
    if (!value) return '';
    for (const key of ['msg', 'message', 'error']) {
        const candidate = value[key];
        if (typeof candidate === 'string' && candidate.trim() !== '') {
            return candidate.trim();
        }
    }
    return '';
}

// Upload18's JSON answers can carry a `retry_after` (seconds, number or string) on 202 / 429 / 503. The node's
// `Retry-After` response header is not CORS-safelisted and the storage node sends no Access-Control-Expose-Headers,
// so a cross-origin XHR cannot read it — the body field is what we can actually honour. Returns it as a string for
// parseRetryAfter(), or null when absent.
function readRetryAfter(json: Record<string, unknown> | null): string | null {
    if (!json) return null;
    for (const key of ['retry_after', 'retryAfter']) {
        if (Object.prototype.hasOwnProperty.call(json, key)) {
            const value = json[key];
            if (typeof value === 'number' && Number.isFinite(value)) return String(value);
            if (typeof value === 'string' && value.trim() !== '') return value.trim();
        }
    }
    return null;
}

function readNumber(value: Record<string, unknown>, key: string): number | null {
    if (!Object.prototype.hasOwnProperty.call(value, key)) return null;
    const raw = value[key];
    if (typeof raw === 'number') return Number.isFinite(raw) ? raw : null;
    if (typeof raw === 'string' && raw.trim() !== '') {
        const parsed = Number(raw.trim());
        return Number.isFinite(parsed) ? parsed : null;
    }
    return null;
}

// Upload18 may put identifiers at the top level or under data/result/video/file/response, as a string or a
// non-negative integer. Pull the first valid one for any of `keys`.
export function extractUpload18Id(value: unknown, keys: string[], depth = 0): string | null {
    if (depth > 6 || value === null || value === undefined) return null;

    const scalar = normalizeUpload18Id(value);
    if (scalar) return scalar;
    if (typeof value !== 'object') return null;

    const record = value as Record<string, unknown>;

    for (const key of keys) {
        if (Object.prototype.hasOwnProperty.call(record, key)) {
            const found = extractUpload18Id(record[key], keys, depth + 1);
            if (found) return found;
        }
    }

    for (const key of ['data', 'result', 'video', 'file', 'response']) {
        if (Object.prototype.hasOwnProperty.call(record, key)) {
            const found = extractUpload18Id(record[key], keys, depth + 1);
            if (found) return found;
        }
    }

    if (Array.isArray(value)) {
        for (const item of value) {
            const found = extractUpload18Id(item, keys, depth + 1);
            if (found) return found;
        }
    }

    return null;
}

// Upload18 answers yes as 1, "1", true or "true" (its "duplicate" field), at the top level or nested.
export function hasUpload18Flag(value: unknown, key: string, depth = 0): boolean {
    if (depth > 6 || value === null || typeof value !== 'object') return false;

    const record = value as Record<string, unknown>;

    if (Object.prototype.hasOwnProperty.call(record, key)) {
        const flag = record[key];
        const normalized = String(flag).trim().toLowerCase();
        if (flag === true || flag === 1 || normalized === '1' || normalized === 'true') {
            return true;
        }
    }

    for (const nested of ['data', 'result', 'video', 'file', 'response']) {
        if (Object.prototype.hasOwnProperty.call(record, nested) && hasUpload18Flag(record[nested], key, depth + 1)) {
            return true;
        }
    }

    return false;
}

function findUpload18Error(value: unknown, depth = 0): Record<string, unknown> | null {
    if (depth > 6 || !value || typeof value !== 'object') return null;
    const record = value as Record<string, unknown>;

    if (String(record.status ?? '').toLowerCase() === 'error') {
        return record;
    }

    for (const key of ['data', 'result', 'response']) {
        const found = findUpload18Error(record[key], depth + 1);
        if (found) return found;
    }

    return null;
}

function normalizeUpload18Id(value: unknown): string | null {
    if (typeof value === 'number') {
        return Number.isSafeInteger(value) && value >= 0 ? value.toString() : null;
    }

    if (typeof value !== 'string') return null;

    const normalized = value.trim();
    return normalized && /^[A-Za-z0-9_-]+$/.test(normalized) ? normalized : null;
}
