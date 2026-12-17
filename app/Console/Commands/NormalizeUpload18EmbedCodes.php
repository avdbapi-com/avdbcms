<?php

namespace App\Console\Commands;

use App\Support\Upload18\HostRewrite;
use Illuminate\Console\Command;

/**
 * Goes on with the 1.3.0 conversion of stored Upload18 player addresses (App\Support\Upload18\HostRewrite): videos saved
 * before 1.3.0 keep the full play URL in embed_code (https://upload18.org/play/index/<id>, an import's
 * https://playrandom.click/play/index/<id>), and the update's own step reduces at most 20,000 of them to the bare id
 * (ADDENDUM A5). The scheduler starts this every 10 minutes while the pass is under way, and each run goes on where the
 * last one stopped, in key-set pages of 1000 for at most --seconds; a row is never changed twice, and one not converted
 * yet still plays meanwhile. --fresh starts a new pass from the first video (for example after restoring an old
 * database backup). Quiet when it had nothing to do.
 */
class NormalizeUpload18EmbedCodes extends Command
{
    protected $signature = 'upload18:normalize-embed-codes
        {--seconds=50 : The longest this run may work}
        {--fresh : Start a new pass from the first video}';

    protected $description = 'Store only the Upload18 id instead of the full player address of videos saved before 1.3.0, a little at a time';

    public function handle(): int
    {
        if ($this->option('fresh')) {
            HostRewrite::startEmbedCodesPass(false, true);
        } elseif (! HostRewrite::embedCodesDue()) {
            return self::SUCCESS;
        }

        $result = HostRewrite::runEmbedCodesPass((float) max(1, min(600, (int) $this->option('seconds'))));

        if ($result['scanned'] > 0 || $this->option('fresh')) {
            $this->info(sprintf('%s - Upload18 player addresses: %s checked, %s reduced to the video id, %s',
                now()->format('Y-m-d H:i:s'), number_format($result['scanned']), number_format($result['changed']),
                $result['done'] ? 'every video is done' : 'the next run goes on'));
        }

        return self::SUCCESS;
    }

    /** Whether the scheduler should start this command (cheap: the pass's note in the cache). */
    public static function due(): bool
    {
        return HostRewrite::embedCodesDue();
    }
}
