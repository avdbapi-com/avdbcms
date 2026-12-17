<?php

namespace App\Support\Upload18;

/**
 * Where Upload18 lives since December 2026 (AVDBCMS 1.3.0) and the addresses it used before. One source of truth for
 * every Upload18 address the site knows, so no other class writes a domain of its own.
 *
 *  - The website and the API are on upload18.to (API v2.2 at https://upload18.to/api); upload18.org answers 301 there.
 *  - Videos play on Upload18's anonymous playback domain, which Upload18 changes from time to time (playrandom.click in
 *    December 2026). Only that domain may be shown in an iframe: upload18.to refuses to be framed. The current one is
 *    kept by App\Support\Upload18\Upload18Playback.
 *  - Files go to a storage node whose address Upload18 hands out per upload (POST /directupload); the site never writes
 *    a node address of its own.
 *  - The old domains upload18.org, .net, .com and .cc are only recognised in data saved before 1.3.0 (embed codes,
 *    settings) so it can be rewritten; the site never sends anything to them.
 */
final class Upload18Hosts
{
    public const API_HOST = 'upload18.to';

    public const API_URL = 'https://upload18.to/api';

    public const SITE_URL = 'https://upload18.to';

    /** Upload18's page where an account makes and manages its API keys (restricted keys, IP whitelist). */
    public const KEYS_PAGE = 'https://upload18.to/info/api';

    /** Upload18's public video feed: needs no key and shows the current playback domain in every play address. */
    public const PUBLIC_FEED = 'https://upload18.to/api/index';

    /** The playback domain Upload18 used when 1.3.0 was released, until a newer one is seen. */
    public const DEFAULT_PLAY_HOST = 'playrandom.click';

    /** Upload18's earlier domains: recognised in saved data, never contacted. */
    public const LEGACY_HOSTS = ['upload18.org', 'upload18.net', 'upload18.com', 'upload18.cc'];

    /** Playback domains Upload18 is known to have used (API play_url answers, the AVDB and XVID import feeds). */
    public const KNOWN_PLAY_HOSTS = ['playrandom.click'];

    /**
     * Players of other providers that the site shows as they are (full addresses, not Upload18 play links), unchanged
     * from 1.2.3.
     */
    public const PASSTHROUGH_HOSTS = ['helvid.com', '321watch.workers.dev'];

    /** An Upload18 video id: the vid of an upload, or the slug of an imported video ("hoks-243", "xvidapi-12345"). */
    public const ID_PATTERN = '/^[A-Za-z0-9_-]{1,160}$/D';

    /**
     * The API base to use for a saved value: empty, or an address on one of Upload18's own domains (upload18.to or an
     * old one, any path), becomes https://upload18.to/api. Anything else is an owner's own choice (a proxy, a local test
     * server) and is kept, without a trailing slash.
     */
    public static function normalizeApiUrl(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '') {
            return self::API_URL;
        }

        $host = self::hostOf($value);

        if ($host === '' || self::isUpload18Host($host)) {
            return self::API_URL;
        }

        return rtrim($value, '/');
    }

    /** True for upload18.to and the old Upload18 domains, with any subdomain (www.upload18.org, sv.upload18.net). */
    public static function isUpload18Host(string $host): bool
    {
        return self::matchesAny($host, [self::API_HOST, ...self::LEGACY_HOSTS]);
    }

    /** True for upload18.org, .net, .com and .cc, with any subdomain. */
    public static function isLegacyHost(string $host): bool
    {
        return self::matchesAny($host, self::LEGACY_HOSTS);
    }

    /** True when an address is on one of Upload18's old domains. */
    public static function isLegacyUrl(?string $url): bool
    {
        $host = self::hostOf($url);

        return $host !== '' && self::isLegacyHost($host);
    }

    /**
     * The host of an address, lower case and without a trailing dot; empty for anything that is not an http(s) address.
     */
    public static function hostOf(?string $url): string
    {
        if (! is_string($url) || $url === '') {
            return '';
        }

        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }

        return strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
    }

    /** $host is $domain itself or one of its subdomains. */
    public static function matchesHost(string $host, string $domain): bool
    {
        $host = strtolower(rtrim($host, '.'));
        $domain = strtolower(rtrim($domain, '.'));

        return $host !== '' && $domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain));
    }

    /** @param  iterable<string>  $domains */
    public static function matchesAny(string $host, iterable $domains): bool
    {
        foreach ($domains as $domain) {
            if (is_string($domain) && self::matchesHost($host, $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The video id of an Upload18 play address (https://<host>/play/index/<id>, with or without a query, fragment or
     * trailing slash), or null. The host must be one Upload18 used for playing: upload18.to, an old domain, a known
     * playback domain or one in $playHosts (the playback domains this site has seen, Upload18Playback::seenHosts()).
     *
     * @param  iterable<string>  $playHosts
     */
    public static function playIdFromUrl(?string $url, iterable $playHosts = []): ?string
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2048) {
            return null;
        }

        $host = self::hostOf($url);

        if ($host === '') {
            return null;
        }

        $hosts = [self::API_HOST, ...self::LEGACY_HOSTS, ...self::KNOWN_PLAY_HOSTS];

        foreach ($playHosts as $playHost) {
            if (is_string($playHost) && $playHost !== '') {
                $hosts[] = $playHost;
            }
        }

        if (! self::matchesAny($host, $hosts)) {
            return null;
        }

        $path = (string) (parse_url(trim($url), PHP_URL_PATH) ?? '');

        if (preg_match('#^/play/index/([^/?\#]+)/?$#', $path, $match) !== 1) {
            return null;
        }

        $id = rawurldecode($match[1]);

        return self::isValidId($id) ? $id : null;
    }

    public static function isValidId(mixed $id): bool
    {
        return is_string($id) && preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * A host name a site may use as Upload18's playback domain: lower-case letters, digits, hyphens and dots, at least
     * one dot, no IP address, at most 253 characters, and not upload18.to or an old domain (Upload18 refuses to play
     * inside an iframe there).
     */
    public static function isValidPlayHost(mixed $host): bool
    {
        if (! is_string($host)) {
            return false;
        }

        $host = strtolower(rtrim(trim($host), '.'));

        if ($host === '' || strlen($host) > 253 || ! str_contains($host, '.')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $host) !== 1) {
            return false;
        }

        return ! self::isUpload18Host($host);
    }

    /**
     * A host name typed by an owner (an address, "host/path" or the bare host), reduced to the bare host when it is a
     * valid playback domain; null otherwise.
     */
    public static function cleanPlayHost(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $host = str_contains($value, '://') ? self::hostOf($value) : strtolower(rtrim((string) preg_replace('#[/?\#].*$#', '', $value), '.'));

        return self::isValidPlayHost($host) ? $host : null;
    }
}
