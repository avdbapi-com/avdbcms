<?php

use App\Models\Setting;
use App\Support\Upload18\EnvOptions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * AVDBCMS 1.3.0 adds a few Upload18 settings (group "uploads"). A fresh install gets them from
 * database/install/example.sql (the installer then stores the two .env choices, see Installer::writeCoreSettings()); an
 * existing site gets them here, each inserted only when it is missing:
 *  - upload18_force_ipv4                reach Upload18 over IPv4 only: UPLOAD18_FORCE_IPV4 of .env ("1"/"0", off when unset),
 *                                       so an owner who followed .env.example before updating keeps that choice (the
 *                                       stored row wins over .env afterwards, as for every Upload18 setting);
 *  - upload18_play_host ("")            the playback domain last seen in Upload18's answers (auto-discovered);
 *  - upload18_play_host_override ("")   the owner's chosen playback domain (empty = follow Upload18);
 *  - upload18_play_hosts_seen ("[]")    the playback domains the site has seen, for the stored-address allow-list;
 *  - upload18_node_host ("")            the last storage-node host /directupload returned, for an enabled CSP;
 *  - upload18_folder_id                 the Upload18 folder new uploads go to: UPLOAD18_FOLDER_ID of .env (digits, at most
 *                                       999999 like the admin card), else "0" = the account default.
 * The two .env options are read through App\Support\Upload18\EnvOptions, as the installer reads them.
 * The names match App\Support\Upload18\Upload18Playback (SETTING_HOST / SETTING_OVERRIDE / SETTING_SEEN) and the service.
 *
 * It also lowers a saved upload piece size (upload18_chunk_size_mb) above MAX_CHUNK_SIZE_MB to it (ADDENDUM A8): Upload18
 * accepts pieces of at most 52,428,800 bytes, so the 90 MB that sites from before 1.3.0 were seeded with can never work
 * with the new direct upload. A guarded one-value update: a value an admin saves meanwhile is never overwritten.
 *
 * The settings cache forgets what changed so the rows are read at once. Tools > Logs > Admin actions records what was
 * done on a site that has accounts. Safe to run again (the rows exist and the size is within range then) and on
 * 1.2.0-1.2.3 databases; down() changes nothing.
 */
return new class extends Migration
{
    public const AUDIT_ACTION = 'update.upload18_settings';

    public const GROUP = 'uploads';

    public const CHUNK_SETTING = 'upload18_chunk_size_mb';

    /** The largest upload piece Upload18 accepts, in MB (ADDENDUM A8; /directupload's max_chunk_bytes is 52,428,800). */
    public const MAX_CHUNK_SIZE_MB = 50;

    /**
     * Setting key => the value a missing row gets: the two .env options in the form the admin card stores them
     * (App\Support\Upload18\EnvOptions; config() holds .env's value here, the row does not exist yet), the others empty.
     *
     * @return array<string, string>
     */
    public static function defaults(): array
    {
        return [
            'upload18_force_ipv4' => EnvOptions::forceIpv4(config('services.upload18.force_ipv4', false)),
            'upload18_play_host' => '',
            'upload18_play_host_override' => '',
            'upload18_play_hosts_seen' => '[]',
            'upload18_node_host' => '',
            'upload18_folder_id' => EnvOptions::folderId(config('services.upload18.folder_id', '0')),
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $defaults = self::defaults();
        $added = $this->addMissing($defaults);
        $loweredFrom = $this->capChunkSize();

        if (($added === [] && $loweredFrom === null) || ! $this->siteHasAccounts()) {
            return;
        }

        try {
            if ($added !== []) {
                $this->audit('1.3.0: added the new Upload18 playback and upload settings ('.count($added).' of '.count($defaults).').');
            }

            if ($loweredFrom !== null) {
                $this->audit('1.3.0: the upload piece size was lowered from '.$loweredFrom.' MB to '.self::MAX_CHUNK_SIZE_MB.' MB, the largest piece Upload18 accepts.');
            }

            Log::info('AVDBCMS 1.3.0: Upload18 settings brought up to date.', ['added' => $added, 'chunk_size_lowered_from' => $loweredFrom]);
        } catch (Throwable) {
            // The log entries are a courtesy; the settings are changed.
        }
    }

    public function down(): void
    {
        // Nothing to undo: the new rows only hold Upload18's playback domain and upload options (removing them would make
        // the code fall back to the same values), and a piece size above 50 MB cannot work with Upload18 any more.
    }

    /**
     * Insert the rows that are missing. Returns their keys.
     *
     * @param  array<string, string>  $defaults
     * @return list<string>
     */
    private function addMissing(array $defaults): array
    {
        $existing = DB::table('settings')->whereIn('key', array_keys($defaults))->pluck('key')->all();
        $missing = array_values(array_diff(array_keys($defaults), array_map('strval', $existing)));

        if ($missing === []) {
            return [];
        }

        $rows = [];

        foreach ($missing as $key) {
            $rows[] = [
                'key' => $key,
                'value' => $defaults[$key],
                'group' => self::GROUP,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // insertOrIgnore: the unique key on `key` turns a race (two finishers at once) into a no-op instead of an error.
        DB::table('settings')->insertOrIgnore($rows);

        // The site reads its settings from the cache on every request.
        Setting::clearCache($missing, [self::GROUP]);

        return $missing;
    }

    /**
     * A saved upload piece size above MAX_CHUNK_SIZE_MB becomes MAX_CHUNK_SIZE_MB, read the way the site reads it
     * (App\Data\UploadSettings: the whole number of the value). Returns the size it had, or null when nothing changed
     * (no row, a size within range, a value that is not a number: the site's own bounds handle that one).
     */
    private function capChunkSize(): ?int
    {
        $row = DB::table('settings')->where('key', self::CHUNK_SETTING)->first(['id', 'value', 'group']);

        if ($row === null || $row->value === null) {
            return null;
        }

        $value = trim((string) $row->value);

        if (! is_numeric($value) || (int) $value <= self::MAX_CHUNK_SIZE_MB) {
            return null;
        }

        // Only the value read here: a size an admin saved meanwhile is never overwritten.
        $updated = DB::table('settings')
            ->where('id', $row->id)
            ->where('value', $row->value)
            ->update(['value' => (string) self::MAX_CHUNK_SIZE_MB, 'updated_at' => now()]);

        if ($updated < 1) {
            return null;
        }

        Setting::clearCache([self::CHUNK_SETTING], array_values(array_unique([self::GROUP, (string) ($row->group ?? self::GROUP)])));

        return (int) $value;
    }

    /** One Admin actions row with these details, once. */
    private function audit(string $details): void
    {
        if (! Schema::hasTable('admin_audit_logs')
            || DB::table('admin_audit_logs')->where('action', self::AUDIT_ACTION)->where('details', $details)->exists()) {
            return;
        }

        DB::table('admin_audit_logs')->insert([
            'user_id' => null,
            'action' => self::AUDIT_ACTION,
            'details' => $details,
            'ip_address' => null,
            'user_agent' => null,
            'created_at' => now(),
        ]);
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
