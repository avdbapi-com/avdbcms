<?php

namespace App\Support\Upload18;

/**
 * The name marker every file uploaded through the site carries (AVDBCMS 1.3.0).
 *
 * Browsers now upload straight to an Upload18 storage node, and the node may answer "assembling" (HTTP 202) without a did.
 * So the file name itself carries a marker the server can always search for on Upload18 (GET /myvideo?search=<marker>),
 * which ties the finished video back to the member who uploaded it even when no did came back. The marker is a per-file
 * random secret ("avd" + 16 hex): only the browser that made it knows it, so a video on Upload18 whose name starts with
 * the marker is proof the upload is that member's.
 *
 *  - marker:    "avd" + 16 lowercase hex characters, regex ^avd[a-f0-9]{16}$;
 *  - file name: "<marker>.<ext>" and nothing else (ADDENDUM A1). Upload18 lists an account's videos in its public feed
 *    and lets anyone search them by name without a key, so a member's own file name must never reach Upload18. Upload18
 *    strips the extension, so the stored name is the marker itself. The site's own title still comes from the original
 *    file name the browser sends to the site, as in 1.2.3;
 *  - a claim whose real did is not known yet keeps the placeholder did "pending:<marker>" until the server finds the
 *    real one by the marker (App\Support\Upload18\UploadClaims).
 */
final class UploadMarker
{
    public const PREFIX = 'avd';

    public const PATTERN = '/^avd[a-f0-9]{16}$/';

    /** The longest the full marker can be ("avd" + 16 hex = 19). */
    public const LENGTH = 19;

    /** The did of a claim whose real did is still unknown (the node answered "assembling"): "pending:<marker>". */
    public const PENDING_PREFIX = 'pending:';

    /** The extension of the Upload18 file name when the original name has no usable one. */
    public const DEFAULT_EXTENSION = 'mp4';

    /** A usable extension: 1 to 8 lowercase letters or digits (ADDENDUM A1). */
    private const EXTENSION_PATTERN = '/^[a-z0-9]{1,8}$/';

    /** A fresh marker: "avd" + 16 random lowercase hex characters. */
    public static function generate(): string
    {
        return self::PREFIX.bin2hex(random_bytes(8));
    }

    public static function isValid(mixed $marker): bool
    {
        return is_string($marker) && preg_match(self::PATTERN, $marker) === 1;
    }

    /** The placeholder did for a marker claim: "pending:<marker>". */
    public static function pendingDid(string $marker): string
    {
        return self::PENDING_PREFIX.$marker;
    }

    /** The marker of a placeholder did ("pending:<marker>"), or null when $did is a real Upload18 did. */
    public static function fromPendingDid(?string $did): ?string
    {
        if (! is_string($did) || ! str_starts_with($did, self::PENDING_PREFIX)) {
            return null;
        }

        $marker = substr($did, strlen(self::PENDING_PREFIX));

        return self::isValid($marker) ? $marker : null;
    }

    public static function isPendingDid(?string $did): bool
    {
        return self::fromPendingDid($did) !== null;
    }

    /**
     * The file name to send to Upload18: "<marker>.<ext>", never any part of the member's own file name (ADDENDUM A1:
     * Upload18's public feed lists the account's videos and is searchable by name without a key). $sourceName is read
     * only for its extension (extension()).
     */
    public static function fileName(string $marker, string $sourceName): string
    {
        $marker = self::isValid($marker) ? $marker : self::generate();

        return $marker.'.'.self::extension($sourceName);
    }

    /**
     * The extension of $sourceName in lower case when it is 1 to 8 letters or digits ("MOV" becomes "mov"), otherwise
     * "mp4" (no extension, an empty one after a trailing dot, punctuation, non-ASCII letters, longer than 8 characters).
     */
    public static function extension(string $sourceName): string
    {
        $extension = strtolower(trim((string) pathinfo($sourceName, PATHINFO_EXTENSION)));

        return preg_match(self::EXTENSION_PATTERN, $extension) === 1 ? $extension : self::DEFAULT_EXTENSION;
    }
}
