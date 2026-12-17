<?php

namespace App\Console\Commands;

use App\Support\Upload18\Upload18Playback;
use Illuminate\Console\Command;

/**
 * Learn Upload18's current playback domain from its public video feed (AVDBCMS 1.3.0).
 *
 * Upload18 plays videos on an anonymous playback domain that it changes from time to time (its own domain
 * upload18.to refuses to be shown in an iframe). The current one is visible in every play address of the
 * public feed (https://upload18.to/api/index), which needs no API key. The scheduler runs this command every
 * 6 hours (registered in App\Console\Kernel by lane L5) so saved videos keep playing after Upload18 rotates
 * the domain. It is a best-effort check: it never fails the schedule when the feed does not answer, and it
 * does nothing extra when the owner has pinned the playback domain by hand in Settings > Videos & uploads.
 */
class RefreshUpload18PlayHost extends Command
{
    protected $signature = 'upload18:refresh-play-host
        {--force : Check the feed even if it was checked within the last few minutes}';

    protected $description = "Learn Upload18's current playback domain from its public feed (no API key needed)";

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        $found = Upload18Playback::refreshFromPublicFeed(10, $force);

        $host = Upload18Playback::host();
        $overridden = Upload18Playback::isOverridden();

        $this->info($overridden
            ? "Upload18 playback domain in use: {$host} (set by the owner in Settings > Videos & uploads)."
            : "Upload18 playback domain in use: {$host} (discovered automatically from Upload18).");

        if ($found === null) {
            $this->line('The public feed did not report a playback domain this time; keeping the domain already in use.');
        } elseif ($overridden && $found !== $host) {
            $this->line("The public feed reported {$found}; the owner's chosen domain {$host} stays in use.");
        } else {
            $this->line("The public feed reported the playback domain: {$found}.");
        }

        // Best-effort check: never fail the scheduled tick when Upload18 or the feed is unavailable.
        return self::SUCCESS;
    }
}
