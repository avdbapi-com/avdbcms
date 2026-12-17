// Browser-side media helpers for the member upload flow. Upload18 never produces a thumbnail
// (thumbnail_url is always null on upload18.to), so the page captures its own frames from the file and
// reads the file's own duration locally. Both run entirely in the browser: no frame or byte is ever sent
// to Upload18 for this, and both resolve to a safe empty value instead of throwing, so a decode failure
// never breaks an upload.

/**
 * Read the local file's duration (metadata only, no frames decoded). The site compares it with the
 * length Upload18 reports once the video is ready. Resolves to null when the browser cannot read it
 * (unsupported codec, broken container, or the timeout fires first).
 */
export function readLocalDuration(file: File, timeoutMs = 8000): Promise<number | null> {
    return new Promise((resolve) => {
        let objectUrl: string | null = null;
        try {
            objectUrl = URL.createObjectURL(file);
        } catch {
            resolve(null);
            return;
        }

        const video = document.createElement('video');
        video.preload = 'metadata';
        video.muted = true;
        let settled = false;

        const done = (value: number | null) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            video.removeAttribute('src');
            try {
                video.load();
            } catch {}
            try {
                URL.revokeObjectURL(objectUrl as string);
            } catch {}
            resolve(value);
        };

        const timer = setTimeout(() => done(null), timeoutMs);
        video.onloadedmetadata = () => done(Number.isFinite(video.duration) && video.duration > 0 ? video.duration : null);
        video.onerror = () => done(null);
        video.src = objectUrl;
    });
}

/**
 * Capture up to `count` JPEG thumbnails (data URLs) from the file by seeking to evenly spread
 * positions and drawing each frame onto a canvas. Resolves to an empty array when the browser cannot
 * decode the file; the caller then simply uploads without browser frames (the member can add one later).
 */
export async function captureThumbnailsFromFile(file: File, count = 3): Promise<string[]> {
    return new Promise((resolve) => {
        let objectUrl: string | null = null;
        try {
            objectUrl = URL.createObjectURL(file);
        } catch {
            resolve([]);
            return;
        }

        const video = document.createElement('video');
        video.preload = 'metadata';
        video.muted = true;
        video.playsInline = true;

        let isCleanedUp = false;
        const cleanup = () => {
            if (isCleanedUp) return;
            isCleanedUp = true;
            if (objectUrl) {
                try {
                    URL.revokeObjectURL(objectUrl);
                } catch {}
            }
            video.removeAttribute('src');
            video.load();
        };

        const timeoutTimer = setTimeout(() => {
            cleanup();
            resolve([]);
        }, 15000);

        video.onloadedmetadata = async () => {
            try {
                const duration = Number.isFinite(video.duration) && video.duration > 0 ? video.duration : 10;
                const positions: number[] = [];

                if (duration <= 3) {
                    positions.push(Math.max(0.1, duration * 0.2));
                    if (count > 1) positions.push(Math.max(0.2, duration * 0.5));
                    if (count > 2) positions.push(Math.max(0.3, duration * 0.8));
                } else {
                    for (let i = 1; i <= count; i++) {
                        positions.push(Math.max(0.5, Math.min(duration - 0.5, duration * (i / (count + 1)))));
                    }
                }

                const canvas = document.createElement('canvas');
                canvas.width = 640;
                canvas.height = 360;
                const ctx = canvas.getContext('2d');

                if (!ctx) {
                    clearTimeout(timeoutTimer);
                    cleanup();
                    resolve([]);
                    return;
                }

                const frames: string[] = [];

                for (const pos of positions) {
                    video.currentTime = pos;
                    await new Promise<void>((resSeek) => {
                        const onSeeked = () => {
                            video.removeEventListener('seeked', onSeeked);
                            clearTimeout(seekTimeout);
                            resSeek();
                        };
                        const seekTimeout = setTimeout(() => {
                            video.removeEventListener('seeked', onSeeked);
                            resSeek();
                        }, 2500);
                        video.addEventListener('seeked', onSeeked);
                    });

                    ctx.fillStyle = '#000000';
                    ctx.fillRect(0, 0, canvas.width, canvas.height);

                    const vw = video.videoWidth || canvas.width;
                    const vh = video.videoHeight || canvas.height;
                    const scale = Math.min(canvas.width / vw, canvas.height / vh);
                    const dw = vw * scale;
                    const dh = vh * scale;
                    const dx = (canvas.width - dw) / 2;
                    const dy = (canvas.height - dh) / 2;

                    ctx.drawImage(video, dx, dy, dw, dh);
                    const dataUrl = canvas.toDataURL('image/jpeg', 0.85);
                    if (dataUrl && dataUrl.startsWith('data:image/jpeg;base64,')) {
                        frames.push(dataUrl);
                    }
                }

                clearTimeout(timeoutTimer);
                cleanup();
                resolve(frames);
            } catch {
                clearTimeout(timeoutTimer);
                cleanup();
                resolve([]);
            }
        };

        video.onerror = () => {
            clearTimeout(timeoutTimer);
            cleanup();
            resolve([]);
        };

        video.src = objectUrl;
    });
}
