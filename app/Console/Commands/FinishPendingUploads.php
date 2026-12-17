<?php

namespace App\Console\Commands;

use App\Support\Upload18\PendingUploadFinisher;
use Illuminate\Console\Command;

/**
 * "Never lose a video": finishes the uploads whose page was closed while Upload18 processed them (the members' pending
 * drafts). The scheduler runs the minute task only while it has work: one short pass for all due drafts (no sleeping, one
 * or two Upload18 calls per draft). The --thumbnails task is retired in 1.3.0 (server thumbnails from the Upload18 stream
 * are no longer possible); it is kept as a no-op so an existing crontab entry still exits cleanly.
 */
class FinishPendingUploads extends Command
{
    protected $signature = 'upload18:finish-pending
        {--seconds=50 : Start no new check after this many seconds}
        {--thumbnails : Retired in 1.3.0 (no-op): server thumbnails from the Upload18 stream are no longer possible}';

    protected $description = 'Finish member uploads that Upload18 completed after the upload page was closed';

    public function handle(PendingUploadFinisher $finisher): int
    {
        if ($this->option('thumbnails')) {
            $this->line(sprintf(
                '[%s] upload18:finish-pending --thumbnails: retired in 1.3.0 (server stream thumbnails are no longer possible); nothing to do',
                now()->toDateTimeString()
            ));

            return self::SUCCESS;
        }

        $stats = $finisher->run(max(5, min(300, (int) $this->option('seconds'))));

        $this->line(sprintf(
            '[%s] upload18:finish-pending: %d due, %d finished, %d waiting, %d failed%s',
            now()->toDateTimeString(),
            $stats['due'],
            $stats['finished'],
            $stats['waiting'],
            $stats['failed'],
            $stats['unavailable'] ? ' (Upload18 did not answer: checking again in 2 minutes)' : ''
        ));

        return self::SUCCESS;
    }

    /** The minute task's "when": only while a pending draft is due. */
    public static function due(): bool
    {
        return PendingUploadFinisher::due();
    }

    /** The thumbnail task's "when": only while a finished draft waits for server thumbnails. */
    public static function thumbnailsDue(): bool
    {
        return PendingUploadFinisher::thumbnailsDue();
    }
}
