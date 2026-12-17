<?php

namespace App\Support;

use App\Models\Video;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Remembers which imported videos an admin deleted for good, so no importer recreates them (IMPORTERS-4).
 *
 * The AVDB and XVID importers find a video by its provider id (avdb_id / xvid_id) and recreate it when no live row
 * exists. A video an admin force-deletes (a DMCA takedown, say) leaves no row, so without this note the next import that
 * met the item would bring it back as a new public video with a new URL. App\Observers\VideoObserver records a tombstone
 * (source + remote id) when an imported video is force-deleted, and both importers call isBlocked() before creating an
 * item and skip a tombstoned one.
 *
 * Clearing a tombstone lets the item be imported again: "Clean All" in each importer's admin clears that source's
 * tombstones (clearSource()), and `php artisan imports:tombstones forget --source=… --id=…` clears one
 * (App\Console\Commands\ManageImportTombstones).
 *
 * All writes and reads are wrapped so a missing table (a database from before this release's migration) or a transient
 * database error never breaks a delete or an import: recording silently does nothing and isBlocked() returns false (the
 * item is allowed), which is the pre-1.3.0 behaviour.
 */
final class ImportTombstones
{
    public const TABLE = 'import_tombstones';

    public const SOURCE_AVDB = 'avdb';

    public const SOURCE_XVID = 'xvid';

    /** While true, recordForVideo() does nothing: set around an importer's own cleanup of a trashed row before it
     *  reimports the same item, so the importer does not tombstone a video it is deliberately refreshing. */
    private static bool $suppressed = false;

    /** Cached table-exists check, so a run that checks many items does not ask the schema each time. */
    private static ?bool $tableExists = null;

    /**
     * Run $callback without recording any tombstone (an importer cleaning up a trashed row before it recreates the
     * same item). Restores the previous state afterwards, even on an exception.
     *
     * @template T
     * @param  callable():T  $callback
     * @return T
     */
    public static function withoutRecording(callable $callback): mixed
    {
        $previous = self::$suppressed;
        self::$suppressed = true;

        try {
            return $callback();
        } finally {
            self::$suppressed = $previous;
        }
    }

    /** Record tombstones for a force-deleted imported video (called from the Video "deleting" observer). */
    public static function recordForVideo(Video $video): void
    {
        if (self::$suppressed || ! self::tableReady()) {
            return;
        }

        $title = Str::limit((string) ($video->getAttribute('title') ?? ''), 191, '');

        $avdbId = $video->getAttribute('avdb_id');
        if ($avdbId !== null && (int) $avdbId > 0) {
            self::record(self::SOURCE_AVDB, (int) $avdbId, $title);
        }

        $xvidId = $video->getAttribute('xvid_id');
        if ($xvidId !== null && (int) $xvidId > 0) {
            self::record(self::SOURCE_XVID, (int) $xvidId, $title);
        }
    }

    /** Record one tombstone (insert-or-ignore: a re-delete of the same id leaves the first row and its title). */
    public static function record(string $source, int|string $remoteId, ?string $title = null): void
    {
        $source = self::normalizeSource($source);
        $remoteId = self::normalizeRemoteId($remoteId);

        if ($source === '' || $remoteId === '' || ! self::tableReady()) {
            return;
        }

        $now = now();

        try {
            DB::table(self::TABLE)->insertOrIgnore([
                'source' => $source,
                'remote_id' => $remoteId,
                'title' => $title !== null && $title !== '' ? $title : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable) {
            // A tombstone is a safeguard, never a reason to fail a delete; the next delete of the same id tries again.
        }
    }

    /** Whether this source + id was deleted by an admin and must not be recreated. */
    public static function isBlocked(string $source, int|string $remoteId): bool
    {
        $source = self::normalizeSource($source);
        $remoteId = self::normalizeRemoteId($remoteId);

        if ($source === '' || $remoteId === '' || ! self::tableReady()) {
            return false;
        }

        try {
            return DB::table(self::TABLE)
                ->where('source', $source)
                ->where('remote_id', $remoteId)
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** Remove one tombstone (an admin "allow again"); returns the number of rows removed (0 or 1). */
    public static function forget(string $source, int|string $remoteId): int
    {
        $source = self::normalizeSource($source);
        $remoteId = self::normalizeRemoteId($remoteId);

        if ($source === '' || $remoteId === '' || ! self::tableReady()) {
            return 0;
        }

        try {
            return (int) DB::table(self::TABLE)
                ->where('source', $source)
                ->where('remote_id', $remoteId)
                ->delete();
        } catch (Throwable) {
            return 0;
        }
    }

    /** Clear every tombstone of one source (called by that importer's "Clean All"); returns the number removed. */
    public static function clearSource(string $source): int
    {
        $source = self::normalizeSource($source);

        if ($source === '' || ! self::tableReady()) {
            return 0;
        }

        try {
            return (int) DB::table(self::TABLE)->where('source', $source)->delete();
        } catch (Throwable) {
            return 0;
        }
    }

    /** How many tombstones a source has (for the admin "allow again" listing). */
    public static function countForSource(string $source): int
    {
        $source = self::normalizeSource($source);

        if ($source === '' || ! self::tableReady()) {
            return 0;
        }

        try {
            return (int) DB::table(self::TABLE)->where('source', $source)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** True once the table exists (cached for the life of the process). */
    public static function tableReady(): bool
    {
        if (self::$tableExists !== null) {
            return self::$tableExists;
        }

        try {
            return self::$tableExists = Schema::hasTable(self::TABLE);
        } catch (Throwable) {
            // A transient DB error must not latch tombstone checks off for the rest of the process (that would let a
            // taken-down item be re-imported): report not-ready for this call only and re-check next time.
            return false;
        }
    }

    private static function normalizeSource(string $source): string
    {
        return strtolower(trim($source));
    }

    private static function normalizeRemoteId(int|string $remoteId): string
    {
        return trim((string) $remoteId);
    }
}
