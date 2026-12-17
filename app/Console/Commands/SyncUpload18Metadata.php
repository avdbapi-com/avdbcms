<?php

namespace App\Console\Commands;

use App\Models\Video;
use App\Services\Upload18Service;
use App\Support\Upload18\Upload18Hosts;
use App\Support\Upload18\Upload18Item;
use App\Support\Upload18\Upload18Playback;
use App\Support\Upload18\Upload18Unavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Fills in the length of the site's own Upload18 videos that have none, from the account's video list (GET /myvideo,
 * API v2.2). Manual only: not scheduled, no page runs it.
 *
 * Only videos that can be in that list are looked for: member uploads and videos an admin added by their Upload18 id
 * (no AVDB / XVID import), whose embed code is a bare Upload18 id or that know their Upload18 did. Imported rows come from
 * other Upload18 accounts and are never in the site's list, so leaving them in made the command page the whole account
 * for matches that cannot exist (IMPORTERS-18); a row is matched only by a real did or vid, never by an empty one
 * (MEDIA-16). The walk follows Upload18's next_page and stops once every row was matched, or after MAX_PAGES pages.
 */
class SyncUpload18Metadata extends Command
{
    protected $signature = 'videos:sync-upload18-metadata {--limit=500} {--dry-run}';

    protected $description = 'Sync missing Upload18 metadata (duration) onto local video rows';

    /** Never walk the whole account: a busy account can be thousands of pages. */
    private const MAX_PAGES = 20;

    /** Videos per page asked of Upload18 (it allows up to 1000; 100 keeps every answer small). */
    private const PER_PAGE = 100;

    /** The most rows one run looks for. */
    private const MAX_LIMIT = 5000;

    public function handle(Upload18Service $upload18): int
    {
        if (! $upload18->hasKey()) {
            $this->warn('No Upload18 key is configured.');

            return self::SUCCESS;
        }

        $limit = max(1, min(self::MAX_LIMIT, (int) $this->option('limit')));

        $videos = Video::query()
            ->withoutGlobalScope('currentTranslation')
            ->whereNull('avdb_id')
            ->whereNull('xvid_id')
            ->whereNotNull('embed_code')
            // A full player address (another provider) can never be an id in the account's list.
            ->where('embed_code', 'not like', '%/%')
            ->missingDuration()
            // Load the FULL model (no ->select): a partial model has is_active unset, so Video::shouldBeSearchable()
            // reads false and save() would DELETE the row from the Scout index instead of updating its duration.
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->filter(fn (Video $video): bool => Upload18Hosts::isValidId((string) $video->upload18_vid)
                || Upload18Hosts::isValidId((string) $video->embed_code))
            ->values();

        if ($videos->isEmpty()) {
            $this->info('No Upload18 videos need metadata sync.');

            return self::SUCCESS;
        }

        // Match only by real ids: an empty did/vid must never match a row whose embed_code happens to be empty (MEDIA-16).
        $byDid = $videos->filter(fn (Video $video): bool => Upload18Hosts::isValidId((string) $video->upload18_vid))
            ->keyBy(fn (Video $video): string => (string) $video->upload18_vid);
        $byVid = $videos->filter(fn (Video $video): bool => Upload18Hosts::isValidId((string) $video->embed_code))
            ->keyBy(fn (Video $video): string => (string) $video->embed_code);

        $matched = [];
        $updated = 0;
        $pagesRead = 0;
        $page = 1;

        // API v2.2: follow next_page while Upload18 says there is more (Upload18Service::listVideosStrict()), at most
        // MAX_PAGES pages, and stop as soon as every local row was matched.
        while ($page !== null && $pagesRead < self::MAX_PAGES && count($matched) < $videos->count()) {
            try {
                $response = $upload18->listVideos($page, self::PER_PAGE);
            } catch (Upload18Unavailable $e) {
                $this->error('Upload18 did not answer the video list: '.$e->getMessage());

                break;
            }

            $pagesRead++;

            foreach ($response['data'] as $remoteVideo) {
                $item = Upload18Item::fromArray($remoteVideo);

                if ($item === null) {
                    continue;
                }

                // An answer of the site's own key: its playback domain may be remembered (ADDENDUM A3).
                Upload18Playback::remember($item->playUrl);

                $video = ($item->did !== '' ? $byDid->get($item->did) : null)
                    ?: ($item->vid !== '' ? $byVid->get($item->vid) : null);

                if (! $video || isset($matched[$video->id])) {
                    continue;
                }

                $matched[$video->id] = true;
                $seconds = $item->durationForVideo();

                if (! $seconds) {
                    continue;
                }

                if (! $this->option('dry-run')) {
                    $video->forceFill(['duration' => $seconds])->save();
                }

                $updated++;
                $this->line("{$video->id}: {$video->title} => {$seconds}s");
            }

            $page = $response['next_page'];
        }

        if ($pagesRead === 0) {
            return self::FAILURE;
        }

        $this->info(($this->option('dry-run') ? 'Would update ' : 'Updated ').$updated.' '.Str::plural('video', $updated).'.');

        return self::SUCCESS;
    }
}
