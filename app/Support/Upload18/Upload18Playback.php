<?php

namespace App\Support\Upload18;

use App\Models\Setting;
use App\Support\AppVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which address plays an Upload18 video on this site (AVDBCMS 1.3.0).
 *
 * Upload18 plays videos on an "anonymous playback domain" that it changes from time to time (playrandom.click in
 * December 2026); its own domain upload18.to refuses to be shown in an iframe. So a video keeps only its Upload18 id
 * (the vid of an upload, the slug of an imported video) and the player address is made when the page is made:
 * https://<playback domain>/play/index/<id>. When Upload18 moves to another playback domain, every video follows at once.
 *
 * The playback domain, in this order:
 *  1. the owner's choice (Settings > Videos & uploads, "Upload18 player domain"), when one is set;
 *  2. the domain this site last saw in Upload18's answers: every play_url of the API (upload status, video details,
 *     video lists) and Upload18's public video feed, checked by the scheduler every 6 hours (upload18:refresh-play-host,
 *     no key needed);
 *  3. playrandom.click, the domain of December 2026.
 *
 * Addresses saved before 1.3.0 (https://upload18.org/play/index/..., an import's https://playrandom.click/play/index/...)
 * are recognised and played on the current domain too. Players of other providers (helvid.com, 321watch.workers.dev)
 * play as they are. Anything else plays nothing, as in 1.2.3: an embed code can never put an arbitrary page in the frame.
 */
final class Upload18Playback
{
    public const GROUP = 'uploads';

    /** The playback domain the site saw last (written by remember()). */
    public const SETTING_HOST = 'upload18_play_host';

    /** The owner's choice; empty = follow Upload18 automatically. */
    public const SETTING_OVERRIDE = 'upload18_play_host_override';

    /** The playback domains the site has seen, newest first (JSON list), so saved addresses on them are recognised. */
    public const SETTING_SEEN = 'upload18_play_hosts_seen';

    public const MAX_SEEN = 12;

    /** At most one check of the public feed per this many seconds, however often it is asked for. */
    public const FEED_CHECK_SECONDS = 600;

    private const FEED_LOCK = 'upload18:play-host:feed-check';

    /** The playback domain to use now. */
    public static function host(): string
    {
        $uploads = self::settings();

        $override = Upload18Hosts::cleanPlayHost($uploads[self::SETTING_OVERRIDE] ?? null);

        if ($override !== null) {
            return $override;
        }

        $seen = Upload18Hosts::cleanPlayHost($uploads[self::SETTING_HOST] ?? null);

        return $seen ?? Upload18Hosts::DEFAULT_PLAY_HOST;
    }

    /** True when the owner chose the playback domain by hand. */
    public static function isOverridden(): bool
    {
        return Upload18Hosts::cleanPlayHost(self::settings()[self::SETTING_OVERRIDE] ?? null) !== null;
    }

    /** The player address of one Upload18 video id (no check of the id: callers pass a valid one). */
    public static function embedUrlForId(string $id): string
    {
        return 'https://'.self::host().'/play/index/'.rawurlencode($id);
    }

    /**
     * The player address of a saved embed code, or null when it must not be played:
     *  - an Upload18 id → the current playback domain;
     *  - an Upload18 play address on any domain Upload18 used for playing → the same id on the current domain;
     *  - an address on another provider's player (helvid.com, 321watch.workers.dev) → as it is;
     *  - an address on an old Upload18 domain that is not a play address (an imported stream link) → as it is, as
     *    1.2.3 did (read only: the site never writes such addresses any more);
     *  - anything else → null.
     */
    public static function embedUrl(?string $embedCode): ?string
    {
        $embedCode = is_string($embedCode) ? trim($embedCode) : '';

        if ($embedCode === '') {
            return null;
        }

        if (Upload18Hosts::isValidId($embedCode)) {
            return self::embedUrlForId($embedCode);
        }

        if (preg_match('#^https?://#i', $embedCode) !== 1) {
            return null;
        }

        $id = Upload18Hosts::playIdFromUrl($embedCode, self::seenHosts());

        if ($id !== null) {
            return self::embedUrlForId($id);
        }

        $host = Upload18Hosts::hostOf($embedCode);

        if ($host !== '' && (Upload18Hosts::matchesAny($host, Upload18Hosts::PASSTHROUGH_HOSTS) || Upload18Hosts::isLegacyHost($host))) {
            return $embedCode;
        }

        return null;
    }

    /**
     * The Upload18 id to save for an embed code coming from an import feed or an upload answer: the id itself, or the id
     * of an Upload18 play address. Null when it is not an Upload18 video (the caller keeps its own value then).
     */
    public static function idFromEmbedCode(?string $embedCode): ?string
    {
        $embedCode = is_string($embedCode) ? trim($embedCode) : '';

        if ($embedCode === '') {
            return null;
        }

        if (Upload18Hosts::isValidId($embedCode)) {
            return $embedCode;
        }

        return Upload18Hosts::playIdFromUrl($embedCode, self::seenHosts());
    }

    /**
     * The playback domains the site recognises in saved addresses and allows in a frame: the current one, the ones it
     * has seen and the known ones (no duplicates, current first).
     *
     * @return list<string>
     */
    public static function frameHosts(): array
    {
        return array_values(array_unique([self::host(), ...self::seenHosts(), ...Upload18Hosts::KNOWN_PLAY_HOSTS]));
    }

    /** @return list<string> the playback domains this site has seen, newest first */
    public static function seenHosts(): array
    {
        $raw = self::settings()[self::SETTING_SEEN] ?? null;

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        try {
            $list = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        if (! is_array($list)) {
            return [];
        }

        $hosts = [];

        foreach ($list as $host) {
            $clean = Upload18Hosts::cleanPlayHost($host);

            if ($clean !== null && ! in_array($clean, $hosts, true)) {
                $hosts[] = $clean;
            }
        }

        return array_slice($hosts, 0, self::MAX_SEEN);
    }

    /**
     * Note the playback domain of a play address Upload18 answered (play_url of /uploadstatus, /getvideodetail,
     * /myvideo, v3 videos, the public feed). Writes only when the domain changed, so it may be called on every answer.
     * Returns true when the site's playback domain changed.
     */
    public static function remember(?string $playUrl): bool
    {
        if (! is_string($playUrl) || $playUrl === '' || ! str_contains($playUrl, '/play/index/')) {
            return false;
        }

        $host = Upload18Hosts::hostOf($playUrl);

        if (! Upload18Hosts::isValidPlayHost($host)) {
            return false;
        }

        $uploads = self::settings();
        $current = Upload18Hosts::cleanPlayHost($uploads[self::SETTING_HOST] ?? null);
        $seen = self::seenHosts();

        if ($current === $host && ($seen[0] ?? null) === $host) {
            return false;
        }

        try {
            if ($current !== $host) {
                Setting::set(self::SETTING_HOST, $host, self::GROUP);
            }

            $seen = array_slice(array_values(array_unique([$host, ...$seen])), 0, self::MAX_SEEN);
            Setting::set(self::SETTING_SEEN, json_encode($seen, JSON_UNESCAPED_SLASHES), self::GROUP);
        } catch (Throwable $e) {
            Log::warning('Upload18 playback domain could not be saved ('.class_basename($e).').');

            return false;
        }

        if ($current !== null && $current !== $host) {
            Log::info("Upload18 playback domain changed from {$current} to {$host}.");
        }

        return $current !== $host;
    }

    /**
     * Ask Upload18's public video feed (no key) which playback domain it uses now, and remember it. At most one real
     * check per FEED_CHECK_SECONDS unless $force. Returns the domain found, or null when the feed gave none (the site
     * keeps the domain it has).
     */
    public static function refreshFromPublicFeed(int $timeout = 10, bool $force = false): ?string
    {
        if (! $force) {
            try {
                if (! Cache::add(self::FEED_LOCK, now()->getTimestamp(), self::FEED_CHECK_SECONDS)) {
                    return null;
                }
            } catch (Throwable) {
                // Without a cache every call checks; the scheduler calls only every 6 hours.
            }
        }

        try {
            $response = Http::timeout(max(3, min(30, $timeout)))
                ->connectTimeout(min(8, max(3, $timeout)))
                ->withHeaders([
                    'Accept' => 'application/xml, application/json;q=0.9, */*;q=0.5',
                    'User-Agent' => 'AVDBCMS/'.AppVersion::CURRENT.' (playback domain check)',
                ])
                ->get(Upload18Hosts::PUBLIC_FEED, ['per_page' => 5]);
        } catch (Throwable $e) {
            Log::info('Upload18 public feed did not answer the playback domain check ('.class_basename($e).').');

            return null;
        }

        if (! $response->successful()) {
            Log::info('Upload18 public feed answered the playback domain check with HTTP '.$response->status().'.');

            return null;
        }

        $host = self::playHostFromFeed($response->body());

        if ($host === null) {
            return null;
        }

        self::remember('https://'.$host.'/play/index/feed');

        return $host;
    }

    /**
     * The playback domain of a feed or API answer (XML or JSON text): the domain of most play addresses in it that is a
     * valid playback domain; null when it has none.
     */
    public static function playHostFromFeed(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        $body = str_replace('\\/', '/', substr($body, 0, 2_000_000));

        if (preg_match_all('#https?://([A-Za-z0-9.-]{1,253})/play/index/[A-Za-z0-9_%-]{1,200}#', $body, $matches) < 1) {
            return null;
        }

        $counts = [];

        foreach ($matches[1] as $host) {
            $host = strtolower(rtrim($host, '.'));

            if (Upload18Hosts::isValidPlayHost($host)) {
                $counts[$host] = ($counts[$host] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        arsort($counts);

        return (string) array_key_first($counts);
    }

    /** @return array<string, mixed> */
    private static function settings(): array
    {
        try {
            return Setting::getGroup(self::GROUP);
        } catch (Throwable) {
            return [];
        }
    }
}
