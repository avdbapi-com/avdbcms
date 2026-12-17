<?php

namespace App\Support\Upload18;

use App\Services\Upload18Service;

/**
 * One direct-to-node upload session for a member's browser (AVDBCMS 1.3.0).
 *
 * The browser no longer gets the site's key or an upload token (a visitor's IP is never on the key's whitelist, so a
 * token is unusable in a browser). Instead the server asks Upload18 for a signed storage-node upload URL
 * (Upload18Service::directUpload()), which is NOT bound to an IP and whose node answers CORS *, and hands only that URL
 * and the chunk sizes to the browser. The browser then POSTs the file to the node directly, with no credentials.
 *
 * issue() returns exactly what the upload config endpoint sends to the browser for the "node" mode; it throws
 * App\Support\Upload18\Upload18Unavailable (carrying Upload18Error) when Upload18 would not mint a URL, so the controller
 * can tell the member and the owner apart.
 */
final class NodeUploadSession
{
    public function __construct(
        public readonly string $uploadUrl,
        public readonly ?int $expiresAt,
        public readonly int $chunkSize,
        public readonly int $maxChunkSize,
        public readonly string $nodeHost,
    ) {}

    /**
     * Mint a session. $adminChunkBytes is the owner's chunk size (Settings) in bytes; the piece size sent to the browser
     * is the smallest of that, Upload18's recommended size and 50 000 000 bytes. The URL lives 3600 seconds, Upload18's
     * minimum (Upload18Service::UPLOAD_EXPIRES_IN, ADDENDUM A2): enough to start the file, and an upload that started in
     * time is finished by the node even after the expiry. The browser asks for a fresh config for every file.
     *
     * @throws Upload18Unavailable
     */
    public static function issue(Upload18Service $upload18, int $adminChunkBytes = 0): self
    {
        $direct = $upload18->directUpload(['expires_in' => Upload18Service::UPLOAD_EXPIRES_IN]);

        $max = $direct['max_chunk_bytes'] > 0 ? $direct['max_chunk_bytes'] : Upload18Service::HARD_CHUNK;
        $candidates = array_filter([
            $adminChunkBytes,
            $direct['recommended_chunk_bytes'],
            Upload18Service::NODE_CHUNK,
        ], static fn (int $value): bool => $value > 0);

        $chunk = $candidates === [] ? Upload18Service::NODE_CHUNK : (int) min($candidates);
        $chunk = max(1, min($chunk, Upload18Service::NODE_CHUNK, $max));

        return new self(
            uploadUrl: $direct['upload_url'],
            expiresAt: $direct['expires_at'],
            chunkSize: $chunk,
            maxChunkSize: $max,
            nodeHost: $direct['node_host'],
        );
    }
}
