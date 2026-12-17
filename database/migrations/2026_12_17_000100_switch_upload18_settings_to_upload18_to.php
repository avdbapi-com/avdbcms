<?php

use App\Support\Upload18\HostRewrite;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * AVDBCMS 1.3.0: Upload18 moved to upload18.to and dropped its old domains. An existing site keeps its saved settings,
 * and at runtime the stored row wins over the code default, so without this Settings > Videos & uploads would keep
 * showing the dead host upload18.org after the update (INSTALLER_UPDATER-1; the service itself already normalises the
 * address when it reads it). App\Support\Upload18\HostRewrite::rewriteSettings() brings the stored address across:
 * upload18_api_url that is empty or Upload18's own (upload18.org/.net/.com/.cc or upload18.to, with or without a scheme,
 * any path) becomes https://upload18.to/api; an owner's own address (a proxy, a local test server) stays exactly as
 * typed. Only that named setting is touched (ADDENDUM A6): it is the one setting the code ever writes an Upload18
 * address into, and text an owner wrote elsewhere (ad codes, footer and menu links, the CSP field) is left as typed,
 * since upload18.org redirects to upload18.to and upload18.cc/.net still serve Upload18's files.
 *
 * The change is a guarded one-value update, so a value an admin saved meanwhile is never overwritten, and the settings
 * cache forgets it. Tools > Logs > Admin actions records it; a site with no account yet is being built right now (the
 * installer, a test database) and its defaults are no news, so nothing is logged there. Safe to run again (nothing
 * matches then) and on 1.2.0-1.2.3 databases; down() changes nothing.
 */
return new class extends Migration
{
    public const AUDIT_ACTION = 'update.upload18_links';

    public function up(): void
    {
        $changed = HostRewrite::rewriteSettings();

        if (! $changed['api_url'] || ! $this->siteHasAccounts()) {
            return;
        }

        try {
            $details = self::auditDetails();

            if (Schema::hasTable('admin_audit_logs')
                && ! DB::table('admin_audit_logs')->where('action', self::AUDIT_ACTION)->where('details', $details)->exists()) {
                DB::table('admin_audit_logs')->insert([
                    'user_id' => null,
                    'action' => self::AUDIT_ACTION,
                    'details' => $details,
                    'ip_address' => null,
                    'user_agent' => null,
                    'created_at' => now(),
                ]);
            }

            Log::info('AVDBCMS 1.3.0: the stored Upload18 API address now points to upload18.to.');
        } catch (Throwable) {
            // The log entries are a courtesy; the setting is changed.
        }
    }

    public function down(): void
    {
        // Nothing to undo: Upload18's old domains redirect to upload18.to or are gone, so putting them back would only
        // send the site's Upload18 calls through a redirect or to a dead host again.
    }

    /** The Admin actions text: the stored API address was moved to upload18.to. */
    public static function auditDetails(): string
    {
        return '1.3.0: Upload18 moved to upload18.to; the API address now points there.';
    }

    /** Whether the site has an account: a site without one is being built right now, and its defaults are no news. */
    private function siteHasAccounts(): bool
    {
        try {
            return Schema::hasTable('users') && DB::table('users')->exists();
        } catch (Throwable) {
            return true;
        }
    }
};
