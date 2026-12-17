<?php

namespace App\Support;

/**
 * Durations for imported AVDB/XVID videos, read from the import feed's own fields (App\Support\DurationParser).
 *
 * Up to 1.2.3 this class also fetched the Upload18 player page and its HLS playlists to add up the segment
 * (#EXTINF) times when the feed gave no duration. AVDBCMS 1.3.0 retires that lookup: Upload18 now plays on
 * upload18.to, whose player pages answer non-browser clients with a Cloudflare challenge and whose HLS is
 * signed and bound to the viewer's IP, so a server-side request can never succeed and only wastes the
 * duration queue (it timed out on every item). The methods other code calls are kept with their old
 * signatures, but they return feed-based values only and never make a network request. A video whose feed
 * item carries no running time keeps an empty duration until the feed carries one (the scheduler re-checks
 * the feed, not the player).
 */
final class RemoteVideoDuration
{
    private const DURATION_FIELDS = ['time', 'duration', 'vod_duration', 'runtime', 'length'];

    /**
     * The running time of an AVDB feed item in seconds, from its own duration fields; null when the feed
     * gives none. $allowRemote is kept for callers only — 1.3.0 never looks a duration up remotely.
     */
    public static function fromAvdbItem(array $item, bool $allowRemote = true): ?int
    {
        return self::fromDurationFields($item);
    }

    /**
     * The running time from the feed item's own fields (time / duration / vod_duration / runtime / length),
     * parsed by DurationParser ("HH:MM:SS", "MM:SS", whole seconds, "1h2m"); null when none is usable.
     */
    public static function fromDurationFields(array $item): ?int
    {
        foreach (self::DURATION_FIELDS as $field) {
            $seconds = DurationParser::toSeconds($item[$field] ?? null);
            if ($seconds !== null) {
                return $seconds;
            }
        }

        return null;
    }

    /**
     * The play link of an AVDB feed item (episodes.server_data link_embed, else link_m3u8), unwrapped from an
     * iframe tag when the feed stored one. The importers turn this into the stored embed code (the Upload18 id
     * when App\Support\Upload18\Upload18Playback::idFromEmbedCode recognises it); a feed link never teaches the
     * site Upload18's playback domain. A pure read of the feed item: it makes no request.
     */
    public static function playableLinkFromAvdbItem(array $item): ?string
    {
        $episodes = $item['episodes'] ?? null;
        if (! is_array($episodes)) {
            return null;
        }

        $serverData = $episodes['server_data'] ?? null;
        if (is_string($serverData) && $serverData !== '') {
            return self::normalizePlayableLink($serverData);
        }

        if (! is_array($serverData)) {
            return null;
        }

        foreach ($serverData as $data) {
            if (! is_array($data)) {
                continue;
            }

            if (! empty($data['link_embed'])) {
                return self::normalizePlayableLink($data['link_embed']);
            }

            if (! empty($data['link_m3u8'])) {
                return self::normalizePlayableLink($data['link_m3u8']);
            }
        }

        return null;
    }

    /**
     * A play link on its own no longer yields a duration: server-side Upload18 playback scraping is retired
     * in 1.3.0 (see the class note). Kept for callers; always null now, with no network request.
     */
    public static function fromPlayableLink(string $playableLink): ?int
    {
        return null;
    }

    /**
     * Durations for a batch of AVDB feed items, keyed by AVDB id: each item's own feed duration, or null.
     * $allowRemote, $concurrency and $timeout are kept for callers only — 1.3.0 makes no remote lookup.
     *
     * @param  array<int|string, mixed>  $items
     * @return array<int, int|null>
     */
    public static function fromAvdbItems(array $items, bool $allowRemote = true, int $concurrency = 25, int $timeout = 8): array
    {
        $results = [];

        foreach ($items as $key => $item) {
            $avdbId = (int) (is_array($item) ? ($item['id'] ?? $key) : $key);
            if ($avdbId <= 0) {
                continue;
            }

            $results[$avdbId] = is_array($item) ? self::fromDurationFields($item) : null;
        }

        return $results;
    }

    /**
     * Retired: a play link no longer resolves to a duration (see the class note). Kept for callers; every id
     * maps to null and no request is made.
     *
     * @param  array<int, string>  $linksByAvdbId
     * @return array<int, int|null>
     */
    public static function fromPlayableLinks(array $linksByAvdbId, int $concurrency = 25, int $timeout = 8): array
    {
        $results = [];

        foreach ($linksByAvdbId as $avdbId => $playableLink) {
            $results[(int) $avdbId] = null;
        }

        return $results;
    }

    /**
     * Clean a feed play value into a bare URL: unwrap an <iframe src="…"> the feed may have stored, trim; null
     * when empty.
     */
    private static function normalizePlayableLink(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/<iframe[^>]+src=["\']([^"\']+)["\']/i', $value, $match)) {
            $value = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
        }

        return trim($value) !== '' ? trim($value) : null;
    }
}
