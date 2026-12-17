<?php

namespace App\Support\Updater;

use Throwable;

/**
 * A tiny file that says a one-click update is moving the site's files or running its database step right now, so the
 * scheduler skips its whole tick while it is in force: a scheduled command must never boot against half-swapped code or
 * a half-migrated database (carry-over C1). App\Console\Kernel::handle() ends a run of schedule:run before the
 * application boots, and Kernel::schedule() defines no task for a run that booted anyway.
 *
 * The Updater writes it in goDown(), just before the maintenance hook that swaps the files (or puts them back for an
 * undo) is installed, refreshes it after every step while the plan is swapping, rolling back, swapped or migrating, and
 * once more right before Finish runs the migrations; it removes it as soon as the plan is anywhere else (installed,
 * undone, failed, cancelled). See Updater::trackSwapLock(). The Updater names the storage folder of the site it works on
 * (UpdatePaths::$storage, which is storage_path() on a real site), and the scheduler reads the running site's own, so
 * on a site both are the same file and a test site's update never stops the scheduler of the process that runs it.
 *
 * It holds only a unix time stamp under storage/framework (no database, no open lock handle to leak). A lock older than
 * TTL is treated as gone, so a crash during the swap cannot keep the scheduler off for good: the next request of the
 * update refreshes it, a finished update removes it, and an abandoned one simply ages out. active() never throws and
 * fails open (a lock it cannot read is "not in force"): keeping the scheduler running is safer than stopping it forever,
 * and the age bound limits any real update window anyway.
 */
final class UpdateLock
{
    /** Seconds a lock stays in force; after this an update is taken to have crashed and the scheduler runs again. */
    public const TTL = 15 * 60;

    /** The lock file inside a storage folder. */
    private const FILE = 'framework/avdbcms-update.lock';

    /** Tests point the lock elsewhere (for every storage folder); null = <storage>/framework/avdbcms-update.lock. */
    public static ?string $path = null;

    /**
     * True while a swap or database step is in force: the lock exists and is younger than TTL. $storage: the storage
     * folder of the site (null = the running site's, storage_path()).
     */
    public static function active(?string $storage = null): bool
    {
        try {
            $path = self::path($storage);

            if (! is_file($path)) {
                return false;
            }

            $at = (int) @file_get_contents($path);

            return $at > 0 && (time() - $at) < self::TTL;
        } catch (Throwable) {
            return false;
        }
    }

    /** Write (or refresh) the lock with the current time. Returns whether it was written. */
    public static function write(?string $storage = null): bool
    {
        try {
            $path = self::path($storage);
            $dir = \dirname($path);

            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

            return @file_put_contents($path, (string) time(), LOCK_EX) !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /** Remove the lock (the update is installed, undone or stopped). */
    public static function release(?string $storage = null): void
    {
        try {
            $path = self::path($storage);

            if (is_file($path)) {
                @unlink($path);
            }
        } catch (Throwable) {
            // A lock that cannot be removed ages out after TTL; nothing else to do.
        }
    }

    /** The lock file path: the test override, else <storage>/framework/avdbcms-update.lock ($storage null = storage_path()). */
    public static function path(?string $storage = null): string
    {
        if (self::$path !== null) {
            return self::$path;
        }

        $storage = $storage !== null && trim($storage) !== '' ? $storage : storage_path();

        return rtrim(str_replace('\\', '/', $storage), '/').'/'.self::FILE;
    }
}
