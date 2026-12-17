<?php

namespace App\Support\Upload18;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The Upload18 key situation for new installs and updates (the upload18_api_key row of database/install/example.sql).
 *
 * AVDBCMS 1.2.0 to 1.2.2 shipped the account's master key there; 1.2.3 shipped a shared restricted key
 * ("AVDBCMS public download"). Upload18 retired both: the master key was regenerated on 25 October 2026, and from
 * December 2026 every key must whitelist 1-5 server IPs, so a key shared by many sites answers 403 and can never work
 * again. From AVDBCMS 1.3.0 the package therefore ships NO key: example.sql's row is blank and shippedKey() is null, so
 * a new site starts without a key and the owner creates their own restricted key on upload18.to (Settings > Videos &
 * uploads). The installer still asks shippedKey() (Installer::applyShippedUpload18Key()), so there is one place to ask.
 *
 * replaceRetired() runs on update (the two Upload18 key migrations) and CLEARS a site whose stored upload18_api_key is
 * still one of the retired/shared keys (its SHA-256 is in RETIRED_SHA256), so an upload fails with a clear "add your own
 * key" notice instead of a dead key; any other value (the owner's own key, an empty field) is never touched. Only the
 * SHA-256 of a retired key is ever written in code.
 *
 * keyFromSqlStream() reads the upload18_api_key row of an example.sql stream line by line, so a check can confirm that
 * the install data a release ships holds no key, or none but a retired one.
 */
final class BundledKey
{
    /**
     * SHA-256 of every Upload18 key a past AVDBCMS release shipped in database/install/example.sql and that no longer
     * works, so replaceRetired() clears it on update:
     *  - the account master key of 1.2.0 to 1.2.2 (Upload18 regenerated it on 25 October 2026);
     *  - the shared restricted key "AVDBCMS public download" of 1.2.3 (Upload18's December 2026 policy binds every key to
     *    an IP whitelist, so a key shared by many sites answers 403 ip_whitelist_required and can never work again).
     * Only the hashes are kept here; the keys themselves are never written in code.
     */
    public const RETIRED_SHA256 = [
        'aaa1a909e704524f86bb032188a998c37e0a320e7bb55d1bf54f2aa4b41a0864', // master key, AVDBCMS 1.2.0 to 1.2.2
        '8f26ce5c5564955b55d98360d24b623bc03e33cd1e1cae5b2c390c337105dc31', // shared restricted key, AVDBCMS 1.2.3
    ];

    public const SETTING = 'upload18_api_key';

    public const GROUP = 'uploads';

    public const AUDIT_ACTION = 'update.upload18_key';

    /** Tests point this elsewhere; null = RETIRED_SHA256. */
    public static ?array $retiredHashes = null;

    public static function isRetired(?string $key): bool
    {
        $key = trim((string) $key);

        if ($key === '') {
            return false;
        }

        $hash = hash('sha256', $key);

        foreach (self::$retiredHashes ?? self::RETIRED_SHA256 as $retired) {
            if (is_string($retired) && hash_equals(strtolower($retired), $hash)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clear a site's upload18_api_key when it is still one of the retired/shared keys AVDBCMS shipped (RETIRED_SHA256):
     * none can work under Upload18's IP-whitelist policy, so the field is emptied and the owner is told to paste their
     * own restricted key. Returns what happened: cleared, kept (an owner's own key, left as it is), empty (no key saved).
     * Safe to run again (an emptied key reads 'empty' then) and on 1.2.0-1.2.3 databases.
     */
    public static function replaceRetired(): string
    {
        if (! Schema::hasTable('settings')) {
            return 'kept';
        }

        $row = DB::table('settings')->where('key', self::SETTING)->first(['id', 'value', 'group']);
        $stored = $row !== null ? (string) ($row->value ?? '') : null;

        if ($row !== null && trim($stored) === '') {
            return 'empty';
        }

        // No row at all: the site runs on UPLOAD18_API_KEY of .env (a database row, when there is one, wins).
        $current = $row !== null ? $stored : (string) config('services.upload18.api_key', '');

        if (! self::isRetired($current)) {
            return $current === '' ? 'empty' : 'kept';
        }

        if ($row !== null) {
            // Only the value read here: a key the owner saved meanwhile is never overwritten.
            $updated = DB::table('settings')
                ->where('id', $row->id)
                ->where('value', $stored)
                ->update(['value' => '', 'updated_at' => now()]);

            if ($updated < 1) {
                return 'kept';
            }
        } else {
            // No row, but the effective key (from .env) is retired: a blank row hides it (the database row wins), so the
            // site stops sending the dead key and shows the owner an empty field to fill in.
            DB::table('settings')->insertOrIgnore([
                'key' => self::SETTING,
                'value' => '',
                'group' => self::GROUP,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The site reads the settings from the cache on every request.
        Setting::clearCache([self::SETTING], [self::GROUP, (string) ($row->group ?? self::GROUP)]);

        try {
            if (Schema::hasTable('admin_audit_logs')) {
                DB::table('admin_audit_logs')->insert([
                    'user_id' => null,
                    'action' => self::AUDIT_ACTION,
                    'details' => 'The shared Upload18 key that came with AVDBCMS 1.2.x no longer works (Upload18 now requires each site\'s own key with an IP whitelist). Create your own restricted key on upload18.to and paste it in Settings > Videos & uploads.',
                    'ip_address' => null,
                    'user_agent' => null,
                    'created_at' => now(),
                ]);
            }

            Log::info('AVDBCMS 1.3.0: the shared/retired Upload18 key was cleared; the site needs its own IP-whitelisted key.');
        } catch (Throwable) {
            // The record is a courtesy; the key is cleared.
        }

        return 'cleared';
    }

    /**
     * AVDBCMS 1.3.0 ships no bundled Upload18 key (see the class note): Upload18 binds every key to an IP whitelist, so a
     * shared key can never work on a visitor's site. A new install starts without one and the owner adds their own. This
     * stays a method (not a constant) so the installer (Installer::applyShippedUpload18Key()) keeps one place to ask; it
     * simply always answers null now.
     */
    public static function shippedKey(): ?string
    {
        return null;
    }

    /** The value of the upload18_api_key row in an example.sql stream, or null. Reads line by line (the file is large). */
    public static function keyFromSqlStream($stream): ?string
    {
        if (! is_resource($stream)) {
            return null;
        }

        while (($line = fgets($stream, 1024 * 1024)) !== false) {
            if (! str_contains($line, "'".self::SETTING."'")) {
                continue;
            }

            if (preg_match("/\(\s*\d+\s*,\s*'".self::SETTING."'\s*,\s*'((?:[^'\\\\]|\\\\.|'')*)'/", $line, $match) === 1) {
                return stripcslashes(str_replace("''", "'", $match[1]));
            }
        }

        return null;
    }
}
