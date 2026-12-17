<?php

use App\Support\TimeBudget;
use App\Support\Upload18\HostRewrite;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * AVDBCMS 1.3.0: a video's player address is built when the page is made, from the current Upload18 playback domain, so
 * a video only needs to keep its Upload18 id. Sites from before 1.3.0 stored the full play URL in videos.embed_code
 * (https://upload18.org/play/index/<id>, an import's https://playrandom.click/play/index/<id> ...). Upload18 rotates its
 * playback domain, so a stored full URL goes stale; this reduces every embed_code that is a full Upload18 play address
 * (any old domain, upload18.to or a known/seen playback domain) to its bare id, which Upload18Playback::embedUrl() then
 * plays on whatever domain is current (App\Support\Upload18\HostRewrite).
 *
 * Bounded (ADDENDUM A5): this step converts at most HostRewrite::MIGRATION_ROWS rows or HostRewrite::MIGRATION_SECONDS
 * seconds, whichever comes first, and within a request of Finish never past its share of the deadline
 * (App\Support\TimeBudget), so a site with a few hundred thousand imported videos never holds "Finish update" for
 * minutes. The scheduled command upload18:normalize-embed-codes goes on with the rest from where this stopped, 50 seconds
 * every 10 minutes; a row not converted yet still plays meanwhile (embedUrl() reads the old addresses). Key-set pages of
 * 1000 by id, one guarded update per row (so a value changed meanwhile is never overwritten): a run the host cut off is
 * simply resumed, because a reduced row no longer holds "/play/index/". Other embed codes (a bare id already, another
 * provider's player, anything that is not an Upload18 play address) are left untouched. When the pass ends, by this
 * step or by the scheduler's last slice, Tools > Logs > Admin actions gets one row with the total on a site that has
 * accounts. Safe to run again (a pass under way keeps its place) and on 1.2.0-1.2.3 databases; down() changes nothing.
 */
return new class extends Migration
{
    public const AUDIT_ACTION = HostRewrite::EMBED_AUDIT_ACTION;

    public function up(): void
    {
        HostRewrite::startEmbedCodesPass(true);

        // A request of Finish: at most MIGRATION_SECONDS of its share of the deadline. The console (php artisan migrate):
        // MIGRATION_SECONDS too; the scheduler does the rest either way.
        $seconds = TimeBudget::active() ? TimeBudget::cap(HostRewrite::MIGRATION_SECONDS) : HostRewrite::MIGRATION_SECONDS;
        $result = HostRewrite::runEmbedCodesPass($seconds, HostRewrite::MIGRATION_ROWS);

        if ($result['scanned'] < 1) {
            return;
        }

        try {
            Log::info('AVDBCMS 1.3.0: reduced stored Upload18 play links in videos.embed_code to their id.', [
                'checked' => $result['scanned'],
                'changed' => $result['changed'],
                'rest' => $result['done'] ? 'none' : 'the scheduler (upload18:normalize-embed-codes) goes on',
            ]);
        } catch (Throwable) {
            // The log entry is a courtesy; the embed codes are changed.
        }
    }

    public function down(): void
    {
        // Nothing to undo: the id is what Upload18Playback needs, and the old full URLs named domains that are gone.
    }
};
