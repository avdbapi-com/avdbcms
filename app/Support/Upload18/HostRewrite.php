<?php

namespace App\Support\Upload18;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * AVDBCMS 1.3.0: Upload18 moved to upload18.to and dropped its old domains (upload18.org/.net/.com/.cc). This rewrites
 * the data a site saved before 1.3.0 so nothing keeps calling a dead host; every address comes from
 * App\Support\Upload18\Upload18Hosts (normalizeApiUrl(), isUpload18Host(), playIdFromUrl()), so no host is written here.
 *
 * Two jobs, both idempotent, each change a guarded one-value update (the row is changed only while it still holds the
 * exact value read, so a change an admin made meanwhile is never overwritten), and neither reads, logs or writes a key:
 *
 *  - Settings (migration 2026_12_17_000100): only NAMED settings are touched, never a search through every setting
 *    (ADDENDUM A6). The one setting the code ever writes an Upload18 address into is upload18_api_url (the installer,
 *    the seed, the Upload18 card; the 1.3.0 playback and node settings hold current hosts only). It becomes
 *    https://upload18.to/api when it is empty or Upload18's own (any of its domains, with or without a scheme); an
 *    owner's own address (a proxy, a local test server) stays exactly as typed. Text an owner wrote elsewhere (ad codes,
 *    footer and menu links, custom HTML, the CSP field) is left alone: upload18.org still answers with a redirect to
 *    upload18.to, and Upload18 still serves import posters from upload18.cc and its storage nodes on upload18.net
 *    (ADDENDUM A11), so rewriting such text could only break links and policies that work.
 *
 *  - videos.embed_code that is a full Upload18 play address (any old domain, upload18.to or a known/seen playback
 *    domain) is reduced to the bare id, so Upload18Playback::embedUrl() plays it on the current playback domain
 *    (ADDENDUM A5). Key-set pages of VIDEOS_CHUNK by id, only id and embed_code read, one guarded update per row (a
 *    page's updates share one transaction, so a big table is not written one commit at a time). The update's own slice
 *    (migration 2026_12_17_000300) converts at most MIGRATION_ROWS rows or MIGRATION_SECONDS seconds; the scheduled
 *    command upload18:normalize-embed-codes goes on with the rest, 50 seconds every 10 minutes, from the place the
 *    pass reached (kept in the cache, see passState()). A row not converted yet still plays: embedUrl() reads the old
 *    addresses. The importers' content hashes need nothing from here: the AVDB importer brings a row's stored hash to
 *    the 1.3.0 form itself the first time it meets the item again (ImportAvdbVideos::realignPreUpgradeContentHash(); the
 *    hash covers feed fields a row does not keep), and the XVID hash does not cover the play link at all.
 *
 * Setting::clearCache() is called for the settings that changed, because the site reads its settings from the cache on
 * every request.
 */
final class HostRewrite
{
    public const GROUP = 'uploads';

    /** The API base setting: the only setting that holds an Upload18 address (see the class note). */
    public const API_URL_SETTING = 'upload18_api_url';

    /** The Admin actions row of the embed-code conversion (its label: App\Support\AuditActions). */
    public const EMBED_AUDIT_ACTION = 'update.upload18_embed_codes';

    /** Rows the update's own slice reads at most (ADDENDUM A5); the scheduler goes on with the rest. */
    public const MIGRATION_ROWS = 20000;

    /** Seconds the update's own slice works at most (ADDENDUM A5). */
    public const MIGRATION_SECONDS = 20.0;

    /** Video rows read at a time (id key-set): bounded memory on a large table. */
    public const VIDEOS_CHUNK = 1000;

    /** The conversion's progress in the cache: where the pass stands and what it changed so far. */
    private const PASS_KEY = 'upload18.embed_codes_pass';

    /** What an embed code that is an Upload18 play address always contains (the cheap pre-filter of the SQL). */
    private const PLAY_PATH = '/play/index/';

    /**
     * Give the stored API address the new host. Returns what changed, for the migration to record. Safe to run again
     * (nothing matches then) and on 1.2.0-1.2.3 databases.
     *
     * @return array{api_url: bool}
     */
    public static function rewriteSettings(): array
    {
        if (! Schema::hasTable('settings')) {
            return ['api_url' => false];
        }

        return ['api_url' => self::fixApiUrl()];
    }

    /**
     * Whether a stored API address is Upload18's own, so it becomes https://upload18.to/api: empty, an http(s) address
     * on upload18.to or one of its old domains (any subdomain, path or trailing slash), or the same written without a
     * scheme ("upload18.org/api", "//www.upload18.org/api"). Anything else is the owner's own address and stays exactly
     * as typed, also with a trailing slash or spaces.
     */
    public static function isUpload18ApiValue(?string $value): bool
    {
        $value = trim((string) $value);

        if ($value === '') {
            return true;
        }

        $host = Upload18Hosts::hostOf($value);

        if ($host === '') {
            // Not an http(s) address: the host is the text before the first "/", "?", "#", ":" or space, once a leading
            // "scheme://" or "//" is taken off.
            $rest = (string) (preg_replace('~^(?:[a-z][a-z0-9+.\-]*:)?//~i', '', $value) ?? $value);
            $host = preg_match('~^([^/?#:\s\\\\]+)~', $rest, $match) === 1 ? strtolower(rtrim($match[1], '.')) : '';
        }

        return $host !== '' && Upload18Hosts::isUpload18Host($host);
    }

    /**
     * The upload18_api_url row: Upload18's own value (isUpload18ApiValue()) becomes https://upload18.to/api; any other
     * value is kept exactly. True when the row was changed. A site without the row runs on config/.env, which the
     * service normalises at read time, so nothing is inserted here.
     */
    private static function fixApiUrl(): bool
    {
        $row = DB::table('settings')->where('key', self::API_URL_SETTING)->first(['id', 'value', 'group']);

        if ($row === null) {
            return false;
        }

        $stored = $row->value === null ? null : (string) $row->value;

        if ($stored === Upload18Hosts::API_URL || ! self::isUpload18ApiValue($stored)) {
            return false;
        }

        // Only the value read here: a URL the owner saved meanwhile is never overwritten.
        $query = DB::table('settings')->where('id', $row->id);
        $stored === null ? $query->whereNull('value') : $query->where('value', $stored);

        if ($query->update(['value' => Upload18Hosts::API_URL, 'updated_at' => now()]) < 1) {
            return false;
        }

        Setting::clearCache([self::API_URL_SETTING], array_values(array_unique([self::GROUP, (string) ($row->group ?? self::GROUP)])));

        return true;
    }

    /**
     * One bounded slice of the embed-code conversion: the videos after id $afterId whose embed_code holds
     * "/play/index/", in id order, key-set pages of VIDEOS_CHUNK, only id and embed_code read. Each one that is a full
     * Upload18 play address (Upload18Hosts::playIdFromUrl(), with the playback domains this site has seen) becomes its
     * id in one update guarded by the value read; anything else (another provider's player, an address on a host
     * Upload18 is not known to use, a whole iframe snippet) is left untouched. Stops once $maxRows rows were read or
     * $maxSeconds passed (checked after every row, so at least one row is read), whichever comes first; null = no such
     * limit. Safe to run again: a reduced row no longer holds "/play/index/".
     *
     * @return array{changed: int, scanned: int, last_id: int, done: bool} rows changed and read, the last id read (the
     *                                                                      place to go on after), and whether the end
     *                                                                      of the table was reached
     */
    public static function rewriteEmbedCodes(int $afterId = 0, ?int $maxRows = null, ?float $maxSeconds = null): array
    {
        $result = ['changed' => 0, 'scanned' => 0, 'last_id' => max(0, $afterId), 'done' => true];

        if (! self::videosHaveEmbedCodes()) {
            return $result;
        }

        $deadline = $maxSeconds === null ? null : microtime(true) + max(0.0, $maxSeconds);
        $seen = Upload18Playback::seenHosts();

        while (true) {
            $limit = self::VIDEOS_CHUNK;

            if ($maxRows !== null) {
                $limit = min($limit, max(0, $maxRows - $result['scanned']));

                if ($limit < 1) {
                    $result['done'] = false;

                    return $result;
                }
            }

            $rows = DB::table('videos')
                ->select(['id', 'embed_code'])
                ->where('id', '>', $result['last_id'])
                ->where('embed_code', 'like', '%'.self::PLAY_PATH.'%')
                ->orderBy('id')
                ->limit($limit)
                ->get();

            if ($rows->isEmpty()) {
                return $result;
            }

            // Every try of the page (the database may pick it as a deadlock victim and roll it back) counts from the
            // figures before it, so a rolled-back try is never counted twice.
            $before = $result;
            [$stopped, $result] = DB::transaction(static function () use ($rows, $seen, $deadline, $before): array {
                $page = $before;

                foreach ($rows as $row) {
                    $page['last_id'] = (int) $row->id;
                    $page['scanned']++;
                    $page['changed'] += self::reduceEmbedCode($row, $seen);

                    if ($deadline !== null && microtime(true) >= $deadline) {
                        return [true, $page];
                    }
                }

                return [false, $page];
            }, 3);

            if ($stopped) {
                // The deadline came: what follows (if anything) waits for the next slice.
                $result['done'] = false;

                return $result;
            }

            if ($rows->count() < $limit) {
                return $result;
            }
        }
    }

    /**
     * Note a conversion pass from the first video; $report: its total goes to Tools > Logs > Admin actions when it ends,
     * by whichever slice ends it (the update's own or the scheduler's last one). A pass under way keeps its place and its
     * total (a Finish the host cut off and ran again; a pass the scheduler started first, which then reports too),
     * unless $restart asks for a new pass from the first video (the command's --fresh), which still keeps the total and
     * the report of the pass it replaces.
     */
    public static function startEmbedCodesPass(bool $report, bool $restart = false): void
    {
        $state = self::passState();

        if ($state !== null && $state['next'] !== null) {
            if ($restart || ($report && ! $state['report'])) {
                self::savePass([
                    'next' => $restart ? 0 : $state['next'],
                    'changed' => $state['changed'],
                    'report' => $state['report'] || $report,
                    'finished_at' => null,
                ]);
            }

            return;
        }

        self::savePass(['next' => 0, 'changed' => 0, 'report' => $report, 'finished_at' => null]);
    }

    /**
     * Whether the scheduler should go on with the conversion: a pass is under way. Cheap: one cache read. Without any
     * note (a site whose cache was emptied, or that never ran the update's slice) the table is looked at once and the
     * answer noted, so a lost note never leaves rows behind and a finished site asks the table again only after the
     * next loss.
     */
    public static function embedCodesDue(): bool
    {
        $state = self::passState();

        if ($state !== null) {
            return $state['next'] !== null;
        }

        $pending = self::videosHaveEmbedCodes()
            && DB::table('videos')->where('embed_code', 'like', '%'.self::PLAY_PATH.'%')->exists();

        self::savePass($pending
            ? ['next' => 0, 'changed' => 0, 'report' => false, 'finished_at' => null]
            : ['next' => null, 'changed' => 0, 'report' => false, 'finished_at' => time()]);

        return $pending;
    }

    /**
     * Go on with the pass under way for about $seconds (and at most $maxRows rows read, when given) and remember where
     * it stopped. When the pass ends and it is the update's (startEmbedCodesPass(true)), its total goes to Tools > Logs
     * > Admin actions once. A finished pass does nothing. With no note at all (a cache that lost it, or cannot keep it)
     * the slice starts at the first video: rows already reduced no longer match, so work still moves forward.
     *
     * @return array{changed: int, scanned: int, done: bool, total: int} this call's rows changed and read, whether the
     *                                                                     pass has ended, and what the pass changed
     *                                                                     in all so far
     */
    public static function runEmbedCodesPass(float $seconds, ?int $maxRows = null): array
    {
        $state = self::passState() ?? ['next' => 0, 'changed' => 0, 'report' => false, 'finished_at' => null];

        if ($state['next'] === null) {
            return ['changed' => 0, 'scanned' => 0, 'done' => true, 'total' => $state['changed']];
        }

        $slice = self::rewriteEmbedCodes($state['next'], $maxRows, max(0.0, $seconds));
        $total = $state['changed'] + $slice['changed'];

        if ($slice['done']) {
            self::savePass(['next' => null, 'changed' => $total, 'report' => false, 'finished_at' => time()]);

            if ($state['report'] && $total > 0) {
                self::auditEmbedCodes($total);
            }
        } else {
            self::savePass(['next' => $slice['last_id'], 'changed' => $total, 'report' => $state['report'], 'finished_at' => null]);
        }

        return ['changed' => $slice['changed'], 'scanned' => $slice['scanned'], 'done' => $slice['done'], 'total' => $total];
    }

    /** The Admin actions text of a finished conversion that changed $count rows. */
    public static function embedCodesAuditDetails(int $count): string
    {
        return $count === 1
            ? '1.3.0: 1 stored Upload18 player address now keeps only the video id, so it plays on Upload18\'s current playback domain.'
            : '1.3.0: '.number_format($count).' stored Upload18 player addresses now keep only the video id, so they play on Upload18\'s current playback domain.';
    }

    /** One row: its Upload18 play address becomes the id (guarded by the value read). Returns 1 when it changed. */
    private static function reduceEmbedCode(object $row, array $seen): int
    {
        $embed = $row->embed_code ?? null;

        if (! is_string($embed) || $embed === '') {
            return 0;
        }

        $id = Upload18Hosts::playIdFromUrl($embed, $seen);

        if ($id === null || $id === $embed) {
            return 0;
        }

        // updated_at is left as it is, so the video's "last changed" time (feeds, sitemaps, "recently updated" lists) is
        // not moved by a behind-the-scenes clean-up.
        return DB::table('videos')
            ->where('id', $row->id)
            ->where('embed_code', $embed)
            ->update(['embed_code' => $id]) > 0 ? 1 : 0;
    }

    private static function videosHaveEmbedCodes(): bool
    {
        return Schema::hasTable('videos') && Schema::hasColumn('videos', 'embed_code');
    }

    /** The finished pass's row in Tools > Logs > Admin actions, once (a site without accounts is being built: no news). */
    private static function auditEmbedCodes(int $total): void
    {
        try {
            if (! Schema::hasTable('admin_audit_logs') || ! Schema::hasTable('users') || ! DB::table('users')->exists()) {
                return;
            }

            $details = self::embedCodesAuditDetails($total);

            if (DB::table('admin_audit_logs')->where('action', self::EMBED_AUDIT_ACTION)->where('details', $details)->exists()) {
                return;
            }

            DB::table('admin_audit_logs')->insert([
                'user_id' => null,
                'action' => self::EMBED_AUDIT_ACTION,
                'details' => $details,
                'ip_address' => null,
                'user_agent' => null,
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // The record is a courtesy; the embed codes are changed.
        }
    }

    /**
     * The pass as noted in the cache, or null when nothing is noted (or the cache cannot be read):
     * next = the id after which the pass goes on (null: no pass under way), changed = rows it changed so far, report =
     * whether its total goes to Admin actions when it ends.
     *
     * @return array{next: ?int, changed: int, report: bool, finished_at: ?int}|null
     */
    private static function passState(): ?array
    {
        try {
            $state = Cache::get(self::PASS_KEY);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($state)) {
            return null;
        }

        return [
            'next' => isset($state['next']) && is_numeric($state['next']) ? max(0, (int) $state['next']) : null,
            'changed' => max(0, (int) ($state['changed'] ?? 0)),
            'report' => ($state['report'] ?? false) === true,
            'finished_at' => isset($state['finished_at']) && is_numeric($state['finished_at']) ? (int) $state['finished_at'] : null,
        ];
    }

    /** @param  array{next: ?int, changed: int, report: bool, finished_at: ?int}  $state */
    private static function savePass(array $state): void
    {
        rescue(static fn () => Cache::forever(self::PASS_KEY, $state), null, false);
    }
}
