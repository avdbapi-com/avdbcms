// The name marker (CONTRACT_130 §1). Every file uploaded through the site carries a marker so the server
// can always find it on Upload18 later, even when the storage node answers "assembling" without a did.
// The marker is minted by the server and handed to the browser in the upload config; the browser uses it
// as the Dropzone `dzuuid`, bakes it into the file name sent to the node, and quotes it back when it
// announces the upload. These helpers only build the file name and defend the marker's shape — they never
// invent a marker the server does not know about unless the config omitted one entirely (a last resort so
// the "never lose a video" path still works).

const MARKER_PATTERN = /^avd[a-f0-9]{16}$/;

/** True when `value` is a well-formed marker (`avd` + 16 lowercase hex characters). */
export function isValidMarker(value: unknown): value is string {
    return typeof value === 'string' && MARKER_PATTERN.test(value);
}

/** Mint a fresh, well-formed marker. Used only as a fallback when the server config carried none. */
export function generateMarker(): string {
    const hex = '0123456789abcdef';
    let body = '';

    const cryptoObj: Crypto | undefined = typeof crypto !== 'undefined' ? crypto : undefined;
    if (cryptoObj && typeof cryptoObj.getRandomValues === 'function') {
        const bytes = new Uint8Array(8);
        cryptoObj.getRandomValues(bytes);
        for (const byte of bytes) {
            body += hex[(byte >> 4) & 0x0f] + hex[byte & 0x0f];
        }
    } else {
        for (let i = 0; i < 16; i++) {
            body += hex[Math.floor(Math.random() * 16)];
        }
    }

    return 'avd' + body;
}

/** The marker to use for this file: the server's one when valid, otherwise a freshly minted fallback. */
export function resolveMarker(configMarker: unknown): string {
    return isValidMarker(configMarker) ? configMarker : generateMarker();
}

/** The lower-cased extension of the original name (without the dot), or '' when there is none. */
export function fileExtension(originalName: string): string {
    const match = String(originalName ?? '').match(/\.([^.]+)$/);
    return match ? match[1].toLowerCase() : '';
}

/**
 * The extension to put on the Upload18 file name (ADDENDUM A1): the original extension, lower-cased, when it
 * matches `^[a-z0-9]{1,8}$`; otherwise `mp4`. This rejects junk "extensions" like `mp4 (1)` and supplies a
 * default when the original name had none (e.g. `clip`).
 */
export function uploadExtension(originalName: string): string {
    const ext = fileExtension(originalName);
    return /^[a-z0-9]{1,8}$/.test(ext) ? ext : 'mp4';
}

/**
 * The file name sent to Upload18 (ADDENDUM A1): `<marker>.<ext>` ONLY. The member's original file name is
 * NEVER sent to Upload18, because Upload18's public feed lists account videos and is searchable by name
 * without a key (verified: GET https://upload18.to/api/index?wd=<name>). The site's own title still comes
 * from the original name, which the browser sends only to the SITE (the /pending announce and /complete
 * calls) — never to Upload18.
 */
export function buildUploadFileName(originalName: string, marker: string): string {
    return `${marker}.${uploadExtension(originalName)}`;
}
