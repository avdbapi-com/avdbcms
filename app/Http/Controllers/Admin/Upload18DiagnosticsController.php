<?php

namespace App\Http\Controllers\Admin;

use App\Models\Setting;
use App\Providers\RouteServiceProvider;
use App\Services\Upload18Service;
use App\Support\AdminText;
use App\Support\AppVersion;
use App\Support\Upload18\KeyInfo;
use App\Support\Upload18\Upload18Error;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Settings > Videos & uploads > Upload18 connection: the owner's tools for the site's own Upload18 key (AVDBCMS 1.3.0).
 *
 * Since December 2026 Upload18 (upload18.to) binds every API key to a whitelist of 1 to 5 exact public IP addresses and
 * no longer accepts master keys or the old shared AVDBCMS key for API calls. So each site needs its own restricted key
 * with the Upload and Read permissions and this server's public IP on the key's whitelist. This controller asks Upload18
 * what the saved key may do (GET /keyinfo, at most four seconds) and turns the answer into plain words:
 *
 *  - connection() / cardConnection(): the facts the settings card, the status probe and the Health check read - what the
 *    key is (its type, its permissions, the name the owner gave it on upload18.to) and the problem Upload18 reported (an
 *    IP that is not whitelisted and the caller IP Upload18 saw, a master key, a missing permission, an unverified
 *    account...). This is the site's one store of the /keyinfo answer: KeyInfo reads the answer, this class keeps it
 *    together with what only the card needs (the error of an answer that gave no verdict, the wait Upload18 asked for,
 *    the key's name). A real answer is asked again after a day; after ten minutes when Upload18 could not be asked, when
 *    its answer could not be read, or when the fix is made on upload18.to rather than in these settings (the key's IP
 *    whitelist or permissions, the account), so the card, Home and the Health check notice the fix soon. The answer
 *    stays in the store for a week, so no page ever waits for Upload18 once a key was checked.
 *  - check(): the "Check connection" button - one fresh /keyinfo call, then the key's type and permissions, or the
 *    problem with the caller IP Upload18 saw and the IPv6 hint.
 *  - detectIp(): the "Show this server's public IP" button - one request each to api.ipify.org and api64.ipify.org, only
 *    when the owner asks, so the owner learns which addresses to add to the key's whitelist.
 *
 * The key itself is never read back, logged or returned to the browser. The store's key is the SHA-256 of the API address,
 * the key and the "Connect to Upload18 over IPv4 only" switch (it changes the address Upload18 sees), so a change of any
 * of them is checked again at once. Each button takes six presses a minute per administrator, with its own counter and
 * the site's "Too many tries" answer in the admin's language (no inline route throttle: those shared one counter per
 * administrator across routes and answered in English, round 2a R2A-030).
 */
class Upload18DiagnosticsController
{
    /** How long a connection answer stays in the store at all (a week). */
    public const KEEP_SECONDS = 604800;

    /** A real answer (a working key, or a key problem fixed in these settings) is asked again after a day. */
    public const FRESH_SECONDS = 86400;

    /**
     * Asked again after ten minutes: "Upload18 could not be asked", an answer this version cannot read, and a key problem
     * the owner fixes on upload18.to (the key's IP whitelist or permissions, the account) rather than in these settings.
     */
    public const RETRY_SECONDS = 600;

    /** Presses of each button ("Check connection", "Show this server's public IP") per administrator and minute. */
    public const PRESSES_PER_MINUTE = 6;

    /** The detected public IP is kept ten minutes; each ipify request waits five seconds at most. */
    private const IP_KEEP_SECONDS = 600;

    private const IP_TIMEOUT = 5;

    private const IP_CACHE_KEY = 'upload18:public-ip:v1';

    /** v2: the answer's shape grew ("answered", "name") and the key holds the IPv4-only switch. */
    private const CACHE_PREFIX = 'upload18:conn:v2:';

    /** Upload18's refusals whose fix is made on upload18.to: the key's IP whitelist or permissions, a paused key, the account. */
    private const FIXED_ON_UPLOAD18 = [
        'ip_whitelist_required', 'ip_not_allowed', 'insufficient_scope', 'key_paused',
        'account_unverified', 'api_access_required', 'account_restricted', 'quota_exceeded',
    ];

    /** KeyInfo::problems() of an accepted key whose fix is made on upload18.to: the key's permissions. */
    private const SCOPE_PROBLEMS = ['edit_delete', 'no_upload', 'no_read'];

    /** Upload18's permission names as its key page shows them, in its order (kept in English, like "Upload + Read"). */
    private const SCOPE_NAMES = ['upload' => 'Upload', 'read' => 'Read', 'edit' => 'Edit', 'delete' => 'Delete'];

    /**
     * "Check connection": ask Upload18 now what the saved key may do and report it, or the problem with the caller IP
     * Upload18 saw. Admin only, CSRF-protected, six presses a minute (tooManyPresses()). Reads the latest saved settings
     * (a key the owner just pasted), refreshes the card's, Home's and the Health check's Upload18 answer, and never
     * returns the key.
     */
    public function check(): JsonResponse
    {
        if (($refused = self::tooManyPresses('check')) !== null) {
            return $refused;
        }

        $service = new Upload18Service();

        if (! $service->hasKey()) {
            return response()->json([
                'ok' => false,
                'message' => AdminText::isolate(__('No Upload18 key is saved yet. On upload18.to, create a restricted key with the Upload and Read permissions, add this server\'s public IP to its whitelist, then paste the key in the "Upload18 key" field below and save.')),
                'details' => null,
                'type' => '',
                'scopes' => [],
                'name' => null,
                'client_ip' => null,
                'offer_detect_ip' => true,
            ]);
        }

        $facts = self::connection($service, true);

        // The status probe and the Health check read the same answer: let them pick up this fresh one.
        try {
            StatusProbeController::forget('upload18');
        } catch (Throwable) {
            // The probe simply asks again on its own schedule.
        }

        return response()->json(self::checkResult($facts));
    }

    /**
     * "Show this server's public IP": ask ipify.org which public addresses this server reaches the internet from, so the
     * owner knows which IPs to add to the Upload18 key's whitelist. Only runs when the owner presses the button (the card
     * says so). The answer is kept ten minutes. Admin only, CSRF-protected, six presses a minute (tooManyPresses()).
     */
    public function detectIp(): JsonResponse
    {
        if (($refused = self::tooManyPresses('ip')) !== null) {
            return $refused;
        }

        return response()->json(self::publicIp());
    }

    /**
     * The saved key's connection facts, from the store unless $refresh: what the key is, its permissions and the problem
     * Upload18 reported, read once from GET /keyinfo (four seconds at most). Never the key itself.
     *
     * @return array<string, mixed>
     */
    public static function connection(Upload18Service $service, bool $refresh = false): array
    {
        if (! $service->hasKey()) {
            return self::noKey();
        }

        $cacheKey = self::cacheKey($service);
        $cached = $refresh ? null : self::cached($cacheKey);

        if ($cached !== null && ! self::stale($cached)) {
            return $cached;
        }

        return self::ask($service, $cacheKey);
    }

    /**
     * The connection facts for the settings card: the last answer at once, asked again after the page was sent when it
     * is due (stale()); a key never checked before (or a key, address or IPv4 switch that just changed) is asked while
     * the page is made (four seconds at most), so a newly saved setting shows its check straight away. The owner never
     * waits for Upload18 once a key was checked.
     *
     * @return array<string, mixed>
     */
    public static function cardConnection(Upload18Service $service): array
    {
        if (! $service->hasKey()) {
            return self::noKey();
        }

        $cacheKey = self::cacheKey($service);
        $cached = self::cached($cacheKey);

        if ($cached === null) {
            return self::ask($service, $cacheKey);
        }

        if (self::stale($cached)) {
            // After the response went out (Laravel's terminating callbacks): the owner never waits for Upload18 here.
            app()->terminating(static function () use ($service, $cacheKey): void {
                $again = self::cached($cacheKey);

                if ($again === null || self::stale($again)) {
                    self::ask($service, $cacheKey);
                }
            });
        }

        return $cached;
    }

    /**
     * What the Upload18 card shows for the connection, in the admin's language (decided while the page is made, so the
     * texts are translated now and never stored):
     *  - ['tone' => 'warn', 'message' => <what to do>] for a key problem Upload18 named (no key yet, a key it refuses, a
     *    master key, a missing permission, an IP that is not whitelisted - with the caller IP and the IPv6 hint), and for
     *    an answer that gave no verdict on the key although Upload18 answered (a 2xx answer this version cannot read, an
     *    error that is neither about the key nor worth waiting for): the owner checks the Upload18 address;
     *  - ['tone' => 'warn', 'problems' => [...]] for what GET /keyinfo itself reveals (a master key, an upload token, a
     *    key that can also edit or delete, or that cannot upload or read) - the card writes each with keyProblemTexts();
     *  - ['tone' => 'ok'] for a restricted Upload + Read key;
     *  - ['tone' => 'none'] when Upload18 could not be asked, or asked the site to wait (as 1.2.3 showed nothing then).
     *
     * @param  array<string, mixed>  $facts  from connection() / cardConnection()
     * @return array{tone: string, message: ?string, problems: list<string>, client_ip: ?string, offer_detect_ip: bool, has_key: bool}
     */
    public static function cardMessage(array $facts): array
    {
        $none = [
            'tone' => 'none',
            'message' => null,
            'problems' => [],
            'client_ip' => null,
            'offer_detect_ip' => false,
            'has_key' => (bool) ($facts['has_key'] ?? false),
        ];

        if (! $none['has_key']) {
            // 1.3.0 ships no shared key: a site without its own key cannot upload, so the card says what to do (the key
            // field is below the card's tools) and offers the IP the owner will need for the key's whitelist.
            return [
                'tone' => 'warn',
                'message' => __('No Upload18 key is saved yet. On upload18.to, create a restricted key with the Upload and Read permissions, add this server\'s public IP to its whitelist, then paste the key in the "Upload18 key" field below.'),
                'offer_detect_ip' => true,
            ] + $none;
        }

        $error = self::errorFromFacts($facts);

        // A problem Upload18 named with a code (a key it refuses, a master key, a missing permission, an IP that is not
        // whitelisted): its own plain-words answer, which already carries the caller IP and the IPv6 hint.
        if ($error !== null && $error->code !== '' && $error->isKeyProblem()) {
            return [
                'tone' => 'warn',
                'message' => $error->adminMessage(),
                'client_ip' => $error->clientIp,
                'offer_detect_ip' => $error->isIpProblem(),
            ] + $none;
        }

        // What GET /keyinfo answered about the key itself (KeyInfo::problems(): a master key, a token, edit/delete, no
        // upload or no read), and a bare refusal (401 with no code) as "invalid".
        $problems = array_values(array_filter((array) ($facts['problems'] ?? []), 'is_string'));

        if ($problems !== []) {
            return ['tone' => 'warn', 'problems' => $problems] + $none;
        }

        if ($facts['recommended'] ?? false) {
            return ['tone' => 'ok'] + $none;
        }

        // Upload18 answered without a verdict on the key: a 2xx answer this version cannot read (an address that is not
        // Upload18's API, such as a proxy's page, or the answer of a newer API), or an error that is neither about the
        // key nor worth waiting for (the 404 of a wrong address, a code this version does not know). It was reported as
        // "Upload18 answered with an error (-, HTTP 200)" or not at all; now the owner is told to check the address.
        if (($facts['answered'] ?? false) && ($error === null || ! $error->isRetryable())) {
            return [
                'tone' => 'warn',
                'message' => ($error === null ? __('Upload18 answered in a way this version of AVDBCMS does not understand.') : $error->adminMessage())
                    .' '.__('Check the Upload18 address in Settings > Videos & uploads, or update AVDBCMS if it is right.'),
            ] + $none;
        }

        return $none;
    }

    /**
     * The Upload18 row of the status probes, from connection facts.
     *
     * @param  array<string, mixed>  $facts
     * @return array{status: string, label: string, detail?: string}
     */
    public static function probeResult(array $facts): array
    {
        $card = self::cardMessage($facts);

        return match ($card['tone']) {
            'ok' => ['status' => 'ok', 'label' => __('Upload18 key works')],
            'warn' => ['status' => 'warn', 'label' => __('Upload18 needs attention'), 'detail' => $card['message'] ?? self::problemsText($card['problems'])],
            default => ['status' => 'off', 'label' => __('Upload18 was not checked'), 'detail' => __('Upload18 did not answer the last check. Open Settings > Videos & uploads and press "Check connection".')],
        };
    }

    /** The warning for each KeyInfo problem code, in the admin's language (one source for the card and the reports). */
    public static function keyProblemTexts(): array
    {
        return [
            'invalid' => __('Upload18 does not accept this key. Member uploads stop until you paste a working key.'),
            'master' => __('This is your Upload18 master key, which Upload18 no longer accepts for API calls. Create a restricted key with Upload + Read for this site and paste it here instead.'),
            'token' => __('This is a short-lived upload token, not a key. Paste a restricted key with Upload + Read.'),
            'edit_delete' => __('This key can also edit or delete your Upload18 videos. Use a restricted key with only Upload + Read for this site.'),
            'no_upload' => __('This key cannot upload videos. Turn on Upload for it on upload18.to > API > Keys & security.'),
            'no_read' => __('This key cannot read your video list, so the site cannot see when an upload is ready. Turn on Read for it on upload18.to > API > Keys & security.'),
        ];
    }

    /**
     * The KeyInfo problems as one line, in the admin's language.
     *
     * @param  list<string>  $problems
     */
    public static function problemsText(array $problems): string
    {
        $texts = self::keyProblemTexts();

        return implode(' ', array_values(array_filter(array_map(static fn (string $problem): string => $texts[$problem] ?? '', $problems))));
    }

    /**
     * Rebuild the Upload18 error from stored facts so its plain-words message is translated in the admin's language now
     * (the store keeps only the facts: HTTP status, error code, caller IP, wait). Null when the last check had no error:
     * the HTTP status is only kept for an error answer, so a 2xx answer this version could not read is no error.
     */
    public static function errorFromFacts(array $facts): ?Upload18Error
    {
        $http = $facts['http_status'] ?? null;
        $code = $facts['error_code'] ?? null;

        if (! is_int($http) && ! is_string($code)) {
            return null;
        }

        return new Upload18Error(
            is_int($http) ? $http : 0,
            is_string($code) ? $code : '',
            '',
            is_string($facts['client_ip'] ?? null) ? $facts['client_ip'] : null,
            null,
            is_int($facts['retry_after'] ?? null) ? $facts['retry_after'] : null,
        );
    }

    /**
     * The result of the "Check connection" button, in the admin's language: the main line, a second line ("details"),
     * and the facts a script may read (the key's type, permissions and name; the caller IP of an IP refusal), never the
     * key. Brief item 4: a working key comes with its type and permissions (always a restricted Upload + Read key then)
     * and the word on change protection; a key with the wrong permissions with what Upload18 reports about it.
     *
     * @param  array<string, mixed>  $facts
     * @return array{ok: bool, message: string, details: ?string, type: string, scopes: list<string>, name: ?string, client_ip: ?string, offer_detect_ip: bool}
     */
    private static function checkResult(array $facts): array
    {
        $card = self::cardMessage($facts);
        $name = is_string($facts['name'] ?? null) && $facts['name'] !== '' ? $facts['name'] : null;
        $result = [
            'ok' => $card['tone'] === 'ok',
            'details' => null,
            'type' => is_string($facts['type'] ?? null) ? $facts['type'] : '',
            'scopes' => array_values(array_filter((array) ($facts['scopes'] ?? []), 'is_string')),
            'name' => $name,
            'client_ip' => $card['client_ip'],
            'offer_detect_ip' => $card['offer_detect_ip'],
        ];

        if ($card['tone'] === 'ok') {
            return [
                'message' => AdminText::isolate($name !== null
                    ? __('Connected. Upload18 accepts the restricted key ":name" (Upload + Read) from this server, so member uploads can run.', ['name' => $name])
                    : __('Connected. Upload18 accepts this restricted key (Upload + Read), so member uploads can run.')),
                // Change protection (upload18.to) covers edits and deletions only: an Upload + Read key never makes one.
                'details' => AdminText::isolate(__('Change protection on upload18.to never holds up uploads: this key cannot edit or delete videos, so Upload18 never asks it for an e-mailed code.')),
            ] + $result;
        }

        if ($card['tone'] === 'warn') {
            $details = self::keyFactsText($facts);

            return [
                'message' => AdminText::isolate($card['message'] ?? self::problemsText($card['problems'])),
                'details' => $details !== null ? AdminText::isolate($details) : null,
            ] + $result;
        }

        // Upload18 could not be asked: a transient error (rate limit, 5xx) carries its own message; a dead connection a
        // generic one.
        $error = self::errorFromFacts($facts);

        return [
            'message' => AdminText::isolate($error !== null
                ? $error->adminMessage()
                : __('Upload18 did not answer. Check this server\'s internet connection and the Upload18 address, then try again.')),
        ] + $result;
    }

    /**
     * What Upload18 reported about an accepted restricted key that is not right (its permissions), in the admin's
     * language, or null (no such key, or nothing to add to the problem's own words: a master key, a token).
     *
     * @param  array<string, mixed>  $facts
     */
    private static function keyFactsText(array $facts): ?string
    {
        if (($facts['key_status'] ?? '') !== KeyInfo::OK || ($facts['type'] ?? '') !== 'restricted') {
            return null;
        }

        $scopes = self::scopeList((array) ($facts['scopes'] ?? []));

        if ($scopes === '') {
            return null;
        }

        $name = is_string($facts['name'] ?? null) && $facts['name'] !== '' ? $facts['name'] : null;

        return $name !== null
            ? __('Upload18 reports the restricted key ":name" with these permissions: :scopes.', ['name' => $name, 'scopes' => $scopes])
            : __('Upload18 reports a restricted key with these permissions: :scopes.', ['scopes' => $scopes]);
    }

    /**
     * The key's permissions in Upload18's own words and order ("Upload + Read + Delete"); a permission this version does
     * not know is shown as Upload18 named it (only letters, digits, "_" and "-").
     *
     * @param  array<mixed>  $scopes
     */
    private static function scopeList(array $scopes): string
    {
        $known = [];
        $other = [];

        foreach ($scopes as $scope) {
            if (! is_string($scope) || preg_match('/^[a-z0-9_-]{1,32}$/', $scope) !== 1) {
                continue;
            }

            if (isset(self::SCOPE_NAMES[$scope])) {
                $known[$scope] = self::SCOPE_NAMES[$scope];
            } else {
                $other[$scope] = $scope;
            }
        }

        $ordered = array_values(array_intersect_key(self::SCOPE_NAMES, $known));

        return implode(' + ', [...$ordered, ...array_values($other)]);
    }

    /**
     * Six presses a minute per administrator for each button, counted on its own (never shared with another route), with
     * the site's "Too many tries. Wait 42 seconds, then try again." in the admin's language and the Retry-After header,
     * in the shape the card reads (ok, message). Null when the press may go on.
     */
    private static function tooManyPresses(string $button): ?JsonResponse
    {
        $request = request();
        $key = 'admin-upload18-'.$button.':'.(string) ($request->user()?->getAuthIdentifier() ?: $request->ip());

        try {
            if (RateLimiter::tooManyAttempts($key, self::PRESSES_PER_MINUTE)) {
                $seconds = max(1, RateLimiter::availableIn($key));

                return response()->json([
                    'ok' => false,
                    'message' => RouteServiceProvider::waitMessage($seconds),
                    'retry_after' => $seconds,
                ], 429, ['Retry-After' => (string) $seconds]);
            }

            RateLimiter::hit($key, 60);
        } catch (Throwable) {
            // No limiter store (the cache is down): the press goes on; it waits four or five seconds at most anyway.
        }

        return null;
    }

    /**
     * This server's public IP address(es) as ipify.org reports them, kept ten minutes. api.ipify.org answers the IPv4
     * address; api64.ipify.org answers whichever address the server reaches the internet from (often IPv6 on a dual-stack
     * host), so the owner can whitelist both. Each request waits five seconds at most; a failure is not kept long.
     *
     * @return array{ok: bool, message: string, addresses: list<string>, cached?: bool}
     */
    private static function publicIp(): array
    {
        try {
            $cached = Cache::get(self::IP_CACHE_KEY);

            if (is_array($cached) && isset($cached['ok'])) {
                return $cached + ['cached' => true];
            }
        } catch (Throwable) {
            // No cache: ask now.
        }

        $endpoints = ['ipv4' => 'https://api.ipify.org', 'any' => 'https://api64.ipify.org'];
        $responses = [];

        try {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                static fn (string $name): mixed => $pool->as($name)
                    ->timeout(self::IP_TIMEOUT)
                    ->connectTimeout(self::IP_TIMEOUT)
                    ->withHeaders(['User-Agent' => 'AVDBCMS/'.AppVersion::CURRENT.' (public IP check)'])
                    ->get($endpoints[$name], ['format' => 'text']),
                array_keys($endpoints)
            ));
        } catch (Throwable) {
            $responses = [];
        }

        $addresses = [];

        foreach (array_keys($endpoints) as $name) {
            $response = $responses[$name] ?? null;
            $body = $response instanceof Response && $response->successful() ? trim($response->body()) : '';

            if ($body !== '' && strlen($body) <= 45 && filter_var($body, FILTER_VALIDATE_IP) !== false && ! in_array($body, $addresses, true)) {
                $addresses[] = $body;
            }
        }

        $result = $addresses === []
            ? [
                'ok' => false,
                'addresses' => [],
                'message' => __('Could not detect this server\'s public IP: ipify.org did not answer. Ask your host for the server\'s public IPv4 and IPv6 addresses, and add them to the Upload18 key.'),
            ]
            : [
                'ok' => true,
                'addresses' => $addresses,
                'message' => self::ipv6($addresses)
                    ? __('This server also reaches the internet over IPv6. Add every address below to your Upload18 key\'s whitelist, or turn on "Connect to Upload18 over IPv4 only" and whitelist the IPv4 address.')
                    : __('Add this address to your Upload18 key\'s whitelist on upload18.to (the key allows 1 to 5 addresses).'),
            ];

        try {
            Cache::put(self::IP_CACHE_KEY, $result, $result['ok'] ? self::IP_KEEP_SECONDS : 60);
        } catch (Throwable) {
            // Without a cache the next press asks again.
        }

        return $result + ['cached' => false];
    }

    /** @param  list<string>  $addresses */
    private static function ipv6(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return true;
            }
        }

        return false;
    }

    /** The facts of a site with no key saved. */
    private static function noKey(): array
    {
        return [
            'has_key' => false,
            'answered' => false,
            'key_status' => KeyInfo::UNKNOWN,
            'type' => '',
            'scopes' => [],
            'name' => null,
            'problems' => [],
            'recommended' => false,
            'http_status' => null,
            'error_code' => null,
            'category' => null,
            'is_key_problem' => false,
            'is_ip_problem' => false,
            'client_ip' => null,
            'client_ip_ipv6' => false,
            'retry_after' => null,
            'checked_at' => now()->getTimestamp(),
        ];
    }

    /**
     * Ask Upload18 once (GET /keyinfo) and keep what it said: whether an answer came at all, the key's type, permissions
     * and name, and any error (its HTTP status only then), never the key.
     */
    private static function ask(Upload18Service $service, string $cacheKey): array
    {
        $http = null;
        $json = null;

        try {
            ['status' => $http, 'json' => $json] = $service->keyInfo();
            $status = is_int($http) ? $http : 0;
            $key = KeyInfo::fromAnswer($json, $status);
            $error = Upload18Error::fromParts($status, $json);
        } catch (Throwable) {
            $http = null;
            $json = null;
            $key = KeyInfo::unknown();
            $error = null;
        }

        $facts = [
            'has_key' => true,
            'answered' => is_int($http),
            'key_status' => $key->status,
            'type' => $key->type,
            'scopes' => $key->scopes,
            'name' => $key->status === KeyInfo::OK ? self::keyName($json) : null,
            'problems' => $key->problems(),
            'recommended' => $key->isRecommended(),
            'http_status' => $error?->httpStatus,
            'error_code' => $error !== null && $error->code !== '' ? $error->code : null,
            'category' => $error?->category(),
            'is_key_problem' => $error?->isKeyProblem() ?? false,
            'is_ip_problem' => $error?->isIpProblem() ?? false,
            'client_ip' => $error?->clientIp,
            'client_ip_ipv6' => $error?->clientIpIsIpv6() ?? false,
            'retry_after' => $error?->retryAfter,
            'checked_at' => now()->getTimestamp(),
        ];

        try {
            Cache::put($cacheKey, $facts, self::KEEP_SECONDS);
        } catch (Throwable) {
            // Without a cache the next page asks again; nothing else depends on it.
        }

        return $facts;
    }

    /**
     * The name the owner gave the key on upload18.to (/keyinfo data.name; data.label for a token), so the card can say
     * which of the account's keys the site uses. Control and formatting characters and runs of white space become one
     * space; at most 80 characters; null when there is none.
     */
    private static function keyName(mixed $answer): ?string
    {
        $data = is_array($answer) && is_array($answer['data'] ?? null) ? $answer['data'] : (is_array($answer) ? $answer : []);
        $name = $data['name'] ?? $data['label'] ?? null;

        if (! is_string($name)) {
            return null;
        }

        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));

        return $name === '' ? null : mb_substr($name, 0, 80);
    }

    private static function cacheKey(Upload18Service $service): string
    {
        return self::CACHE_PREFIX.hash('sha256', $service->apiUrl()."\n".$service->apiKey()."\n".(self::forcesIpv4() ? 'ipv4' : 'any'));
    }

    /**
     * Whether the site reaches Upload18 over IPv4 only ("Connect to Upload18 over IPv4 only"), read as Upload18Service
     * reads it: the saved setting, else config services.upload18.force_ipv4. It decides which of the server's addresses
     * Upload18 sees, so an answer about the key's IP whitelist holds for one value of it only.
     */
    private static function forcesIpv4(): bool
    {
        try {
            $value = Setting::getGroup('uploads')['upload18_force_ipv4'] ?? config('services.upload18.force_ipv4', false);
        } catch (Throwable) {
            $value = config('services.upload18.force_ipv4', false);
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** @return array<string, mixed>|null */
    private static function cached(string $cacheKey): ?array
    {
        try {
            $cached = Cache::get($cacheKey);
        } catch (Throwable) {
            return null;
        }

        return is_array($cached) && array_key_exists('has_key', $cached) && isset($cached['checked_at']) ? $cached : null;
    }

    /**
     * When an answer is asked again: after ten minutes for "Upload18 could not be asked" (a dead connection, a rate limit,
     * a 5xx), for an answer that gave no verdict, and for a key problem the owner fixes on upload18.to (the key's IP
     * whitelist or permissions, the account), so the card, Home and the Health check notice the fix without "Check
     * connection"; after a day for a working key and for a problem fixed in these settings (a key Upload18 refuses, a
     * master key, a token: the owner pastes another key, which is checked at once).
     *
     * @param  array<string, mixed>  $facts
     */
    private static function stale(array $facts): bool
    {
        $age = now()->getTimestamp() - (int) ($facts['checked_at'] ?? 0);

        if ($age < 0) {
            return true;
        }

        if (self::fixedOnUpload18($facts)) {
            return $age >= self::RETRY_SECONDS;
        }

        $stableAnswer = ($facts['recommended'] ?? false)
            || ($facts['key_status'] ?? '') === KeyInfo::INVALID
            || ($facts['problems'] ?? []) !== []
            || ($facts['is_key_problem'] ?? false);

        return $age >= ($stableAnswer ? self::FRESH_SECONDS : self::RETRY_SECONDS);
    }

    /** @param  array<string, mixed>  $facts */
    private static function fixedOnUpload18(array $facts): bool
    {
        return in_array($facts['error_code'] ?? null, self::FIXED_ON_UPLOAD18, true)
            || array_intersect(array_filter((array) ($facts['problems'] ?? []), 'is_string'), self::SCOPE_PROBLEMS) !== [];
    }
}
