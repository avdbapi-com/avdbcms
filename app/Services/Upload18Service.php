<?php

namespace App\Services;

use App\Models\Setting;
use App\Support\AppVersion;
use App\Support\DurationParser;
use App\Support\Upload18\Upload18Error;
use App\Support\Upload18\Upload18Hosts;
use App\Support\Upload18\Upload18Item;
use App\Support\Upload18\Upload18Playback;
use App\Support\Upload18\Upload18Unavailable;
use App\Support\Upload18\UploadMarker;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The site's calls to the Upload18 API (v2.2 on upload18.to). The key goes in the Authorization: Bearer header of every
 * call, never in an address or a form field, so it cannot end up in an access log, a proxy log or a browser.
 *
 * Browsers never get the key or a token any more (1.3.0): a visitor's IP is never on the key's whitelist, so an upload
 * token cannot be used from a browser. Instead the server mints a signed storage-node upload URL per upload session
 * (directUpload()) that is NOT IP-bound and that the browser POSTs the file to directly. The server follows the upload
 * with uploadStatus() (by did) or findByMarker() (by the file-name marker when the node answered "assembling").
 */
class Upload18Service
{
    /** The largest piece the storage node and /upload accept: 50 MB recommended, 52 428 800 bytes hard. */
    public const NODE_CHUNK = 50_000_000;

    public const HARD_CHUNK = 52_428_800;

    /**
     * The lifetime asked for a signed storage-node upload URL: 3600 seconds, Upload18's minimum (ADDENDUM A2), so a URL
     * handed to a browser stops starting new files as soon as Upload18 allows. It only limits starting a file: Upload18
     * lets an upload that began before the expiry finish.
     */
    public const UPLOAD_EXPIRES_IN = 3600;

    private string $apiKey;

    private string $apiUrl;

    private string $defaultCid;

    private string $defaultMycid;

    private string $defaultFid;

    private string $defaultFolderId;

    private bool $forceIpv4;

    public function __construct()
    {
        $uploads = Setting::getGroup('uploads');

        $this->apiKey = trim((string) ($uploads['upload18_api_key'] ?? config('services.upload18.api_key', '')));
        $this->apiUrl = Upload18Hosts::normalizeApiUrl($uploads['upload18_api_url'] ?? config('services.upload18.api_url', Upload18Hosts::API_URL));
        $this->defaultCid = (string) ($uploads['upload18_default_cid'] ?? config('services.upload18.default_cid', '15'));
        $this->defaultMycid = (string) ($uploads['upload18_default_mycid'] ?? config('services.upload18.default_mycid', '0'));
        $this->defaultFid = (string) ($uploads['upload18_default_fid'] ?? config('services.upload18.default_fid', '18'));
        $this->defaultFolderId = (string) ($uploads['upload18_folder_id'] ?? config('services.upload18.folder_id', '0'));
        $this->forceIpv4 = self::truthy($uploads['upload18_force_ipv4'] ?? config('services.upload18.force_ipv4', false));
    }

    public function hasKey(): bool
    {
        return $this->apiKey !== '';
    }

    /** The saved key (server side only: it never reaches a browser). */
    public function apiKey(): string
    {
        return $this->apiKey;
    }

    public function apiUrl(): string
    {
        return $this->apiUrl;
    }

    /**
     * POST /directupload: a signed, time-limited storage-node upload URL. The browser (or this server) POSTs <= 50 MB
     * Dropzone pieces straight to it with no credentials; the node answers CORS *. The URL carries the account and the
     * server in a signed "key" query, so the body only needs the category, folder and server ids. expires_in defaults to
     * UPLOAD_EXPIRES_IN (3600) and is kept within Upload18's 3600-86400 seconds.
     *
     * @param  array{cid?: mixed, mycid?: mixed, folder_id?: mixed, fid?: mixed, expires_in?: int}  $opts
     * @return array{upload_url: string, endpoint: string, node_host: string, expires_at: ?int, max_chunk_bytes: int, recommended_chunk_bytes: int, fid: ?string, cid: ?string, folder_id: ?string}
     *
     * @throws Upload18Unavailable
     */
    public function directUpload(array $opts = []): array
    {
        if (! $this->hasKey()) {
            throw Upload18Unavailable::withError('No Upload18 key is saved.', new Upload18Error(401, 'missing_api_key'));
        }

        $body = ['cid' => self::digits($opts['cid'] ?? $this->defaultCid) ?? self::digits($this->defaultCid) ?? 0];

        foreach (['mycid' => $opts['mycid'] ?? $this->defaultMycid, 'folder_id' => $opts['folder_id'] ?? $this->defaultFolderId, 'fid' => $opts['fid'] ?? $this->defaultFid] as $field => $value) {
            $digits = self::digits($value);

            // 0 means "none" for these ids (my category, folder, server): only a real id is sent.
            if ($digits !== null && $digits > 0) {
                $body[$field] = $digits;
            }
        }

        $body['expires_in'] = max(3600, min(86400, (int) ($opts['expires_in'] ?? self::UPLOAD_EXPIRES_IN)));

        try {
            $response = $this->client(15)->asJson()->post("{$this->apiUrl}/directupload", $body);
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the direct upload request ('.class_basename($e).').', null, $e);
        }

        $this->throwIfError($response, 'Upload18 refused the direct upload request.');

        $json = $this->decode($response);
        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);

        $uploadUrl = $this->safeUploadUrl($data['upload_url'] ?? $data['url'] ?? null);

        if ($uploadUrl === null) {
            throw Upload18Unavailable::withError('Upload18 answered the direct upload request without a usable upload URL.', null);
        }

        $nodeHost = Upload18Hosts::hostOf($uploadUrl);
        $this->rememberNodeHost($nodeHost);

        $max = self::positiveInt($data['max_chunk_bytes'] ?? null) ?? self::HARD_CHUNK;
        $recommended = self::positiveInt($data['recommended_chunk_bytes'] ?? null) ?? self::NODE_CHUNK;

        return [
            'upload_url' => $uploadUrl,
            'endpoint' => $uploadUrl,
            'node_host' => $nodeHost,
            'expires_at' => self::positiveInt($data['expires_at'] ?? null),
            'max_chunk_bytes' => min($max, self::HARD_CHUNK),
            'recommended_chunk_bytes' => min($recommended, self::NODE_CHUNK),
            'fid' => isset($data['fid']) ? self::str($data['fid']) : (isset($body['fid']) ? (string) $body['fid'] : null),
            'cid' => isset($data['cid']) ? self::str($data['cid']) : (string) $body['cid'],
            'folder_id' => isset($data['folder_id']) ? self::str($data['folder_id']) : (isset($body['folder_id']) ? (string) $body['folder_id'] : null),
        ];
    }

    /**
     * GET /uploadstatus?did= — the processing status of one upload, normalized. 404 / video_not_found means Upload18
     * does not have this did (found = false). Remembers the playback domain of the answer's play_url. A 2xx answer that
     * carries no status (an empty body, an HTML page, JSON without did / vid / state / zt) is no answer at all: it throws
     * like an outage instead of passing for "found, still processing", so it never counts as a check Upload18 answered
     * (ADDENDUM A9: the 24-hour give-up window of a pending draft only counts Upload18's real answers).
     *
     * @return array{found: bool, ready: bool, failed: bool, did: string, vid: string, play_url: ?string, state: string, pct: ?int, eta_s: ?int, zt: string, duration_seconds: ?int, message: ?string}
     *
     * @throws Upload18Unavailable when Upload18 did not answer, or answered without a status (so callers can wait and retry)
     */
    public function uploadStatus(string $did): array
    {
        if ($did === '' || preg_match('/^[A-Za-z0-9_-]{1,120}$/', $did) !== 1) {
            return self::emptyStatus($did);
        }

        try {
            $response = $this->client(12)->get("{$this->apiUrl}/uploadstatus", ['did' => $did]);
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the upload status ('.class_basename($e).').', null, $e);
        }

        if ($response->status() === 404) {
            return self::emptyStatus($did);
        }

        $error = Upload18Error::fromResponse($response);

        if ($error !== null) {
            if ($error->category() === Upload18Error::NOT_FOUND) {
                return self::emptyStatus($did);
            }

            throw Upload18Unavailable::withError('Upload18 answered the upload status with an error.', $error);
        }

        $json = $this->decode($response);
        $data = is_array($json) && is_array($json['data'] ?? null) && self::carriesStatus($json['data'])
            ? $json['data']
            : (is_array($json) ? $json : []);

        if (! self::carriesStatus($data)) {
            throw Upload18Unavailable::withError('Upload18 answered the upload status without a status (HTTP '.$response->status().').', null);
        }

        return self::normalizeStatus($data, $did);
    }

    /**
     * GET /myvideo?search=<marker>&per_page=5 — the account's video whose name starts with the marker. The site sends
     * every file as "<marker>.<ext>" (UploadMarker::fileName()) and Upload18 strips the extension, so the stored name is
     * the marker itself; the comparison is case-insensitive and a match is accepted only when the name begins with the
     * marker (a marker that only appears somewhere inside a name is ignored). Remembers the playback domain of the
     * matched item. Null means Upload18 answered with its list and the marker is not in it; an answer without a list (an
     * empty body, an HTML page) throws like an outage, so it never passes for "not listed" (ADDENDUM A9).
     *
     * @throws Upload18Unavailable when Upload18 did not answer, or answered without a list
     */
    public function findByMarker(string $marker): ?Upload18Item
    {
        if (! UploadMarker::isValid($marker)) {
            return null;
        }

        try {
            $response = $this->client(15)->get("{$this->apiUrl}/myvideo", ['search' => $marker, 'per_page' => 5]);
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the video search ('.class_basename($e).').', null, $e);
        }

        $this->throwIfError($response, 'Upload18 answered the video search with an error.');

        $json = $this->decode($response);

        if (! is_array($json) || ! array_key_exists('data', $json) || ! is_array($json['data'])) {
            throw Upload18Unavailable::withError('Upload18 answered the video search without a list (HTTP '.$response->status().').', null);
        }

        foreach ($json['data'] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = self::str($row['name'] ?? $row['title'] ?? $row['file_name'] ?? $row['filename'] ?? $row['orig_name'] ?? '');

            if ($name === '' || stripos($name, $marker) !== 0) {
                continue;
            }

            $item = Upload18Item::fromArray($row);

            if ($item !== null && Upload18Hosts::isValidId($item->did)) {
                Upload18Playback::remember($item->playUrl);

                return $item;
            }
        }

        return null;
    }

    /**
     * Upload a local file to Upload18 from this server (the server-side fallback and imports). It tries the storage node
     * first (directUpload() then <= 50 000 000-byte Dropzone pieces, streamed from disk, with backoff on transient
     * errors), and falls back to POST /upload with Dropzone pieces and an Idempotency-Key when directupload is refused for
     * a reason other than the key or the category/folder (those are not retried: the owner must fix them).
     *
     * Upload18 gets the file as "<marker>.<ext>" only (UploadMarker::fileName(), ADDENDUM A1): $sourceName is read for
     * its extension alone, so no member's file name ever reaches Upload18's public, name-searchable feed.
     *
     * @param  array{marker?: string, cid?: mixed, mycid?: mixed, folder_id?: mixed, fid?: mixed}  $opts
     * @return array{did: ?string, vid: ?string, marker: string, assembling: bool}
     *
     * @throws Upload18Unavailable
     */
    public function uploadFile(string $path, string $sourceName, array $opts = []): array
    {
        if (! is_file($path)) {
            throw Upload18Unavailable::withError('The file to upload to Upload18 was not found.', null);
        }

        $marker = UploadMarker::isValid($opts['marker'] ?? null) ? (string) $opts['marker'] : UploadMarker::generate();
        $fileName = UploadMarker::fileName($marker, $sourceName);
        $size = (int) filesize($path);

        try {
            return $this->uploadViaNode($path, $fileName, $marker, $size, $opts);
        } catch (Upload18Unavailable $e) {
            $error = $e->error();

            // A wrong key, a blocked account or a bad category/folder will not get better on the relay either.
            if ($error !== null && ($error->isKeyProblem() || $error->category() === Upload18Error::CONFIG)) {
                throw $e;
            }

            Log::warning('Upload18 direct-to-node upload failed; falling back to the origin relay: '.$e->getMessage(), $error?->logContext() ?? []);
        }

        return $this->uploadViaRelay($path, $fileName, $marker, $size, $opts);
    }

    /**
     * Upload a video file to Upload18 (kept for callers outside the upload flow): a thin wrapper over uploadFile() that
     * answers the old shape, so a did is always present (it polls for one when the node is still assembling). Neither
     * $title nor the file's name reaches Upload18 (as in 1.2.3 the title was never sent; ADDENDUM A1): only the
     * extension of the file, or of $title when the file has none, goes into "<marker>.<ext>".
     *
     * @return array{status: string, did: string, vid: string, marker: string}
     *
     * @throws Upload18Unavailable
     */
    public function upload(string $filePath, string $title = '', array $options = []): array
    {
        $sourceName = pathinfo($filePath, PATHINFO_EXTENSION) !== '' ? basename($filePath) : $title;
        $result = $this->uploadFile($filePath, $sourceName, $options);
        $did = $result['did'];

        if ($did === null && $result['assembling']) {
            $item = $this->findByMarker($result['marker']);
            $did = $item?->did;
        }

        if ($did === null || $did === '') {
            throw Upload18Unavailable::withError('Upload18 accepted the file but returned no video id yet.', null);
        }

        return ['status' => 'success', 'did' => $did, 'vid' => (string) ($result['vid'] ?? ''), 'marker' => $result['marker']];
    }

    /**
     * What the saved key may do (GET /keyinfo): the HTTP status and the decoded answer, read by
     * App\Support\Upload18\KeyInfo. At most 4 seconds: a page or an upload start never waits longer.
     *
     * @return array{status: int, json: mixed}
     */
    public function keyInfo(): array
    {
        if (! $this->hasKey()) {
            return ['status' => 401, 'json' => null];
        }

        $response = $this->client(4)->get("{$this->apiUrl}/keyinfo");

        return ['status' => $response->status(), 'json' => $this->decode($response)];
    }

    /**
     * The processing status of a did, as the upload page reads it (uploadStatus()); a safe empty answer when Upload18
     * does not answer, so a caller that only wants "ready yet?" need not handle the exception.
     *
     * @return array{found: bool, ready: bool, failed: bool, did: string, vid: string, play_url: ?string, state: string, pct: ?int, eta_s: ?int, zt: string, duration_seconds: ?int, message: ?string}
     */
    public function statusForDid(string $did): array
    {
        try {
            return $this->uploadStatus($did);
        } catch (Upload18Unavailable) {
            return self::emptyStatus($did);
        }
    }

    /**
     * Poll /uploadstatus until the upload is ready (its vid is known) or failed, for the server-side queue path (it may
     * sleep). Returns the ready status answer, or null on failure or timeout.
     *
     * @return array{found: bool, ready: bool, failed: bool, did: string, vid: string, play_url: ?string, state: string, pct: ?int, eta_s: ?int, zt: string, duration_seconds: ?int, message: ?string}|null
     */
    public function pollForEmbedCode(string $did, int $maxWaitSeconds = 600): ?array
    {
        $pollInterval = 15;
        $elapsed = 0;

        while (true) {
            try {
                $status = $this->uploadStatus($did);

                if ($status['failed']) {
                    Log::warning("Upload18: did {$did} failed while polling for its embed code.");

                    return null;
                }

                if ($status['ready'] && $status['vid'] !== '') {
                    return $status;
                }
            } catch (Upload18Unavailable $e) {
                Log::info('Upload18: upload status not available while polling: '.$e->getMessage());
            }

            $elapsed += $pollInterval;

            if ($elapsed >= $maxWaitSeconds) {
                Log::warning("Upload18: timed out polling for the embed code of did {$did} after {$maxWaitSeconds}s.");

                return null;
            }

            sleep($pollInterval);
        }
    }

    /**
     * One page of the account's videos, for work that must tell "Upload18 is down" from "not in the list": an answer that
     * is not a JSON list throws Upload18Unavailable instead of counting as an empty list.
     *
     * next_page is the page to read after this one, or null when this is the last page (nextListPage(): API v2.2's
     * has_more / next_page cursor first, then total_page); callers walk the list by it, within their own page limit.
     * total_page stays for older callers: Upload18's count when it sends one, else the pages known so far.
     *
     * @return array{data: list<array>, has_more: bool, next_page: ?int, total_page: int}
     *
     * @throws Upload18Unavailable
     */
    public function listVideosStrict(int $page = 1, int $perPage = 50, int $timeout = 20): array
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        try {
            $response = $this->client($timeout)->get("{$this->apiUrl}/myvideo", ['per_page' => $perPage, 'page' => $page]);
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the video list ('.class_basename($e).').', null, $e);
        }

        $this->throwIfError($response, 'Upload18 answered the video list with an error.');

        $json = $this->decode($response);

        if (! is_array($json) || ! array_key_exists('data', $json) || ! is_array($json['data'])) {
            throw Upload18Unavailable::withError('Upload18 answered the video list without a list.', null);
        }

        $data = array_values(array_filter($json['data'], 'is_array'));
        $nextPage = self::nextListPage($json, $page, $perPage, count($json['data']));
        $pagination = is_array($json['pagination'] ?? null) ? $json['pagination'] : [];
        $totalPages = self::positiveInt($json['total_page'] ?? $pagination['total_pages'] ?? null);

        return [
            'data' => $data,
            'has_more' => $nextPage !== null,
            'next_page' => $nextPage,
            'total_page' => max(1, $totalPages ?? $nextPage ?? $page),
        ];
    }

    /**
     * A bounded list read, kept for metadata sync: one page of the account's videos. Throws Upload18Unavailable on a bad
     * answer so a caller never treats an outage as an empty account.
     *
     * @return array{data: list<array>, has_more: bool, next_page: ?int, total_page: int}
     *
     * @throws Upload18Unavailable
     */
    public function listVideos(int $page = 1, int $perPage = 100): array
    {
        return $this->listVideosStrict($page, $perPage, 30);
    }

    /**
     * The items of these dids among the account's newest videos (a bounded fallback when a did is no longer reachable by
     * uploadstatus): one list call per page, following Upload18's next_page while it says there is more, stopping once
     * every did was seen or after $maxPages pages. Strict.
     *
     * @param  list<string>  $dids
     * @return array<string, Upload18Item> did => item, only the dids found
     *
     * @throws Upload18Unavailable
     */
    public function findItems(array $dids, int $perPage = 50, int $maxPages = 3): array
    {
        $wanted = array_fill_keys(array_values(array_filter(array_map('strval', $dids), fn (string $did): bool => $did !== '')), true);
        $found = [];

        if ($wanted === []) {
            return [];
        }

        $perPage = max(1, min(100, $perPage));
        $maxPages = max(1, min(10, $maxPages));
        $page = 1;

        for ($read = 0; $read < $maxPages && $page !== null; $read++) {
            $answer = $this->listVideosStrict($page, $perPage);

            foreach ($answer['data'] as $video) {
                $item = Upload18Item::fromArray($video);

                if ($item !== null && isset($wanted[$item->did]) && ! isset($found[$item->did])) {
                    Upload18Playback::remember($item->playUrl);
                    $found[$item->did] = $item;
                }
            }

            if (count($found) >= count($wanted)) {
                break;
            }

            $page = $answer['next_page'];
        }

        return $found;
    }

    /**
     * One video by its vid (GET /getvideodetail/{vid}), for an upload no longer among the newest listed ones. Null when
     * Upload18 does not know it or answers something that is not that video: the answer must name this did (its "id").
     *
     * @throws Upload18Unavailable
     */
    public function itemByVid(string $vid, string $did): ?Upload18Item
    {
        if ($vid === '' || preg_match('/^[A-Za-z0-9_-]{1,160}$/', $vid) !== 1) {
            return null;
        }

        try {
            $response = $this->client(15)->get("{$this->apiUrl}/getvideodetail/".rawurlencode($vid));
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the video detail ('.class_basename($e).').', null, $e);
        }

        if ($response->status() === 404) {
            return null;
        }

        $error = Upload18Error::fromResponse($response);

        if ($error !== null) {
            if ($error->category() === Upload18Error::NOT_FOUND) {
                return null;
            }

            throw Upload18Unavailable::withError('Upload18 answered the video detail with an error.', $error);
        }

        $json = $this->decode($response);
        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : $json;

        if (! is_array($data) || ($data['id'] ?? $data['did'] ?? null) === null) {
            return null;
        }

        $data['vid'] = isset($data['vid']) && $data['vid'] !== '' ? $data['vid'] : $vid;
        $item = Upload18Item::fromArray($data);

        if ($item === null || $item->did !== $did || $item->vid !== $vid) {
            return null;
        }

        Upload18Playback::remember($item->playUrl);

        return $item;
    }

    /**
     * Find one Upload18 video by its did among the account's newest videos. Kept as a bounded fallback; prefer
     * uploadStatus() which looks a did up directly.
     */
    public function findVideoByDid(string $did, int $perPage = 50, int $maxPages = 3): ?array
    {
        $item = $this->findItems([$did], $perPage, $maxPages)[$did] ?? null;

        if ($item === null) {
            return null;
        }

        return [
            'id' => $item->did,
            'vid' => $item->vid,
            'zt' => $item->zt,
            'duration' => $item->duration,
            'duration_seconds' => $item->durationSeconds,
            'play_url' => $item->playUrl,
        ];
    }

    /**
     * GET /getvideodetail/{vid}: Upload18's record of one video (own or public). Remembers its playback domain.
     *
     * @return array<string, mixed>
     *
     * @throws Upload18Unavailable
     */
    public function getVideoDetail(string $vid): array
    {
        try {
            $response = $this->client(30)->get("{$this->apiUrl}/getvideodetail/".rawurlencode($vid));
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the video detail ('.class_basename($e).').', null, $e);
        }

        $this->throwIfError($response, 'Upload18 answered the video detail with an error.');

        $json = $this->decode($response);
        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : $json;

        if (is_array($data) && is_string($data['play_url'] ?? null)) {
            Upload18Playback::remember($data['play_url']);
        }

        return is_array($json) ? $json : [];
    }

    /**
     * POST /updatevideo/{vid}: rename or recategorize a video (API v2.2). 1.3.0 keeps the method for completeness but the
     * site does not propagate edits to Upload18 (DESIGN_130 §11, change protection may need e-mailed codes). The key goes
     * in the Authorization header only; any apikey field is stripped.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws Upload18Unavailable
     */
    public function updateVideo(string $vid, array $data = []): array
    {
        unset($data['apikey']);

        try {
            $response = $this->client(30)->post("{$this->apiUrl}/updatevideo/".rawurlencode($vid), $data);
        } catch (Throwable $e) {
            throw Upload18Unavailable::withError('Upload18 did not answer the video update ('.class_basename($e).').', null, $e);
        }

        $this->throwIfError($response, 'Upload18 answered the video update with an error.');

        return $this->decode($response) ?? [];
    }

    /**
     * DELETE /deletevideo/{vid} (POST is also accepted): remove a video from Upload18. 1.3.0 does not call it from the
     * site (no remote delete propagation); kept for completeness.
     */
    public function deleteVideo(string $vid): bool
    {
        try {
            $response = $this->client(30)->post("{$this->apiUrl}/deletevideo/".rawurlencode($vid));
        } catch (Throwable) {
            return false;
        }

        return $response->successful();
    }

    /**
     * The status answer of one listed video (null = not listed), as the upload page reads it. Kept for callers that still
     * hold a raw /myvideo row.
     *
     * @return array{found: bool, ready: bool, failed: bool, vid: string, zt: string, state: string, duration: mixed, duration_seconds: int|null, play_url: ?string}
     */
    public static function statusFromVideo(?array $video): array
    {
        $item = $video !== null ? Upload18Item::fromArray($video) : null;

        if ($item === null) {
            return [
                'found' => false,
                'ready' => false,
                'failed' => false,
                'vid' => '',
                'zt' => '0',
                'state' => 'unknown',
                'duration' => null,
                'duration_seconds' => null,
                'play_url' => null,
            ];
        }

        return $item->status();
    }

    /** The player address of an embed code, via the one builder (App\Support\Upload18\Upload18Playback). */
    public static function embedUrl(string $embedCode): ?string
    {
        return Upload18Playback::embedUrl($embedCode);
    }

    public static function durationToSeconds(mixed $duration): ?int
    {
        return DurationParser::toSeconds($duration);
    }

    // ---- Server-side upload internals -------------------------------------------------------------------------------

    /**
     * directUpload() then the storage-node pieces, with one re-mint when the node says the session expired on piece 0.
     *
     * @return array{did: ?string, vid: ?string, marker: string, assembling: bool}
     *
     * @throws Upload18Unavailable
     */
    private function uploadViaNode(string $path, string $fileName, string $marker, int $size, array $opts): array
    {
        for ($session = 0; $session <= 1; $session++) {
            $direct = $this->directUpload([
                'cid' => $opts['cid'] ?? null,
                'mycid' => $opts['mycid'] ?? null,
                'folder_id' => $opts['folder_id'] ?? null,
                'fid' => $opts['fid'] ?? null,
            ]);

            $result = $this->pushNodePieces($direct['upload_url'], $path, $fileName, $marker, $size, $direct['recommended_chunk_bytes'], $session === 0);

            if ($result === 'remint') {
                continue;
            }

            return $result;
        }

        throw Upload18Unavailable::withError('Upload18 kept expiring the storage-node upload session.', new Upload18Error(401, 'upload_key_expired'));
    }

    /**
     * POST the file to a storage-node upload URL in <= 50 MB Dropzone pieces. Returns the result array, or the string
     * "remint" when the node says the session expired on piece 0 (so the caller mints a new URL once).
     *
     * @return array{did: ?string, vid: ?string, marker: string, assembling: bool}|string
     *
     * @throws Upload18Unavailable
     */
    private function pushNodePieces(string $uploadUrl, string $path, string $fileName, string $marker, int $size, int $recommended, bool $allowRemint): array|string
    {
        $chunk = max(1, min(self::NODE_CHUNK, $recommended > 0 ? $recommended : self::NODE_CHUNK));
        $pieces = max(1, (int) ceil(max(1, $size) / $chunk));

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw Upload18Unavailable::withError('Could not open the file to upload to Upload18.', null);
        }

        try {
            for ($index = 0; $index < $pieces; $index++) {
                $offset = $index * $chunk;
                $length = (int) min($chunk, $size - $offset);
                $isFinal = $index === $pieces - 1;

                for ($attempt = 1; ; $attempt++) {
                    $stream = $this->chunkStream($handle, $offset, max(0, $length));

                    try {
                        $response = $this->postNodePiece($uploadUrl, [
                            'dzuuid' => $marker,
                            'dzchunkindex' => $index,
                            'dztotalchunkcount' => $pieces,
                            'dztotalfilesize' => $size,
                            'dzchunksize' => $chunk,
                            'dzchunkbyteoffset' => $offset,
                        ], $stream, $fileName, $isFinal ? 150 : 90);
                    } catch (Throwable $e) {
                        if ($attempt >= 8) {
                            throw Upload18Unavailable::withError('Upload18 storage node did not answer a piece ('.class_basename($e).').', null, $e);
                        }

                        $this->backoff($attempt, null);

                        continue;
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }

                    $node = $this->parseNodeAnswer($response);
                    $status = $node['status'];

                    if ($status === 401 || $node['code'] === 2) {
                        if ($index === 0 && $allowRemint) {
                            return 'remint';
                        }

                        throw Upload18Unavailable::withError('The Upload18 storage-node upload session expired.', new Upload18Error($status, 'upload_key_expired'));
                    }

                    if ($status === 413) {
                        throw Upload18Unavailable::withError('An upload piece was larger than Upload18 accepts.', new Upload18Error(413, 'storage_chunk_too_large'));
                    }

                    if ($status === 429 || $status >= 500) {
                        if ($attempt >= 8) {
                            throw Upload18Unavailable::withError('Upload18 storage node answered a piece with HTTP '.$status.'.', Upload18Error::fromResponse($response));
                        }

                        $this->backoff($attempt, $response->header('Retry-After'));

                        continue;
                    }

                    if ($status >= 400) {
                        throw Upload18Unavailable::withError('Upload18 storage node refused a piece.', Upload18Error::fromResponse($response));
                    }

                    // 2xx. The whole file is assembling (no did yet): find it later by the marker.
                    if ($status === 202 || $node['code'] === 3) {
                        return ['did' => null, 'vid' => null, 'marker' => $marker, 'assembling' => true];
                    }

                    if ($isFinal) {
                        if ($node['code'] === 0) {
                            throw Upload18Unavailable::withError('Upload18 storage node reported a failed upload'.($node['msg'] !== '' ? ': '.$node['msg'] : '').'.', null);
                        }

                        if ($node['did'] !== null) {
                            return ['did' => $node['did'], 'vid' => $node['vid'], 'marker' => $marker, 'assembling' => false];
                        }

                        // A final 200 with no did and no explicit code: treat as assembling and resolve by the marker.
                        return ['did' => null, 'vid' => null, 'marker' => $marker, 'assembling' => true];
                    }

                    // A non-final piece succeeded (empty 200): move on to the next piece.
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        // Every piece was sent but no final answer carried a did: the file is on the node, assembling.
        return ['did' => null, 'vid' => null, 'marker' => $marker, 'assembling' => true];
    }

    /**
     * POST /upload (origin relay) with Dropzone pieces and an Idempotency-Key, when directupload is refused.
     *
     * @return array{did: ?string, vid: ?string, marker: string, assembling: bool}
     *
     * @throws Upload18Unavailable
     */
    private function uploadViaRelay(string $path, string $fileName, string $marker, int $size, array $opts): array
    {
        $chunk = self::NODE_CHUNK;
        $pieces = max(1, (int) ceil(max(1, $size) / $chunk));

        $cid = self::digits($opts['cid'] ?? $this->defaultCid) ?? self::digits($this->defaultCid) ?? 0;
        $fid = self::digits($opts['fid'] ?? $this->defaultFid);
        $mycid = self::digits($opts['mycid'] ?? $this->defaultMycid);
        $folderId = self::digits($opts['folder_id'] ?? $this->defaultFolderId);

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw Upload18Unavailable::withError('Could not open the file to upload to Upload18.', null);
        }

        try {
            for ($index = 0; $index < $pieces; $index++) {
                $offset = $index * $chunk;
                $length = (int) min($chunk, $size - $offset);
                $isFinal = $index === $pieces - 1;

                $fields = [
                    'cid' => (string) $cid,
                    'dzuuid' => $marker,
                    'dzchunkindex' => $index,
                    'dztotalchunkcount' => $pieces,
                    'dzchunksize' => $chunk,
                    'dztotalfilesize' => $size,
                    'dzchunkbyteoffset' => $offset,
                ];

                if ($fid !== null && $fid > 0) {
                    $fields['fid'] = (string) $fid;
                }
                if ($mycid !== null && $mycid > 0) {
                    $fields['mycid'] = (string) $mycid;
                }
                if ($folderId !== null && $folderId > 0) {
                    $fields['folder_id'] = (string) $folderId;
                }

                for ($attempt = 1; ; $attempt++) {
                    $stream = $this->chunkStream($handle, $offset, max(0, $length));

                    try {
                        $response = $this->client($isFinal ? 150 : 90)
                            ->withHeaders(['Idempotency-Key' => $marker.'-'.$index])
                            ->attach('video', $stream, $fileName)
                            ->post("{$this->apiUrl}/upload", $fields);
                    } catch (Throwable $e) {
                        if ($attempt >= 8) {
                            throw Upload18Unavailable::withError('Upload18 did not answer an upload piece ('.class_basename($e).').', null, $e);
                        }

                        $this->backoff($attempt, null);

                        continue;
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }

                    $error = Upload18Error::fromResponse($response);

                    if ($error !== null) {
                        if (($error->isRetryable() || $response->status() >= 500) && $attempt < 8) {
                            $this->backoff($attempt, $error->retryAfter !== null ? (string) $error->retryAfter : null);

                            continue;
                        }

                        throw Upload18Unavailable::withError('Upload18 refused an upload piece.', $error);
                    }

                    $node = $this->parseNodeAnswer($response);

                    if ($node['status'] === 202 || $node['code'] === 3 || strtolower($node['statusText']) === 'queued') {
                        return ['did' => null, 'vid' => null, 'marker' => $marker, 'assembling' => true];
                    }

                    if ($isFinal) {
                        if ($node['did'] !== null) {
                            return ['did' => $node['did'], 'vid' => $node['vid'], 'marker' => $marker, 'assembling' => false];
                        }

                        return ['did' => null, 'vid' => null, 'marker' => $marker, 'assembling' => true];
                    }

                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        return ['did' => null, 'vid' => null, 'marker' => $marker, 'assembling' => true];
    }

    private function postNodePiece(string $uploadUrl, array $fields, $stream, string $fileName, int $timeout): Response
    {
        // No credentials: the node URL is pre-signed and answers CORS *.
        return Http::timeout($timeout)
            ->connectTimeout(min(15, $timeout))
            ->withHeaders(['User-Agent' => $this->userAgent()])
            ->attach('video', $stream, $fileName)
            ->post($uploadUrl, $fields);
    }

    /**
     * Read a piece of a file into a bounded temporary stream (memory up to 2 MB, then a temp file), so a 50 MB piece is
     * never held whole in memory.
     *
     * @return resource
     */
    private function chunkStream($handle, int $offset, int $length)
    {
        $stream = fopen('php://temp/maxmemory:'.(2 * 1024 * 1024), 'r+b');

        if ($stream === false) {
            throw Upload18Unavailable::withError('Could not buffer an upload piece.', null);
        }

        if (fseek($handle, $offset) !== 0) {
            fclose($stream);

            throw Upload18Unavailable::withError('Could not read the file to upload to Upload18.', null);
        }

        $remaining = $length;

        while ($remaining > 0) {
            $read = fread($handle, (int) min(1048576, $remaining));

            if ($read === false || $read === '') {
                break;
            }

            fwrite($stream, $read);
            $remaining -= strlen($read);
        }

        rewind($stream);

        return $stream;
    }

    /**
     * Read a node (or relay) upload answer: a non-final piece is an empty 200, the final piece is a 200 with JSON text
     * (the Content-Type may be text/html), 202 means assembling.
     *
     * @return array{status: int, code: ?int, did: ?string, vid: ?string, msg: string, statusText: string}
     */
    private function parseNodeAnswer(Response $response): array
    {
        $body = ltrim($response->body(), "\xEF\xBB\xBF \t\r\n");
        $json = null;

        if ($body !== '' && strlen($body) <= 100000) {
            try {
                $json = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $json = null;
            }
        }

        $did = is_array($json) ? self::str($json['did'] ?? $json['id'] ?? '') : '';
        $vid = is_array($json) ? self::str($json['vid'] ?? '') : '';

        return [
            'status' => $response->status(),
            'code' => is_array($json) && isset($json['code']) && is_numeric($json['code']) ? (int) $json['code'] : null,
            'did' => $did !== '' ? $did : null,
            'vid' => $vid !== '' ? $vid : null,
            'msg' => is_array($json) ? self::str($json['msg'] ?? $json['message'] ?? '') : '',
            'statusText' => is_array($json) ? self::str($json['status'] ?? '') : '',
        ];
    }

    private function backoff(int $attempt, ?string $retryAfter): void
    {
        $seconds = [2, 5, 10, 20, 30][min($attempt - 1, 4)];

        if ($retryAfter !== null && preg_match('/^\s*\d{1,4}\s*$/', $retryAfter) === 1) {
            $seconds = max($seconds, min(60, (int) trim($retryAfter)));
        }

        sleep($seconds);
    }

    // ---- Shared helpers ---------------------------------------------------------------------------------------------

    /** Every call: the key in the Authorization: Bearer header, a stable User-Agent, JSON answers, optional IPv4-only. */
    private function client(int $timeout): PendingRequest
    {
        $request = Http::timeout(max(1, $timeout))
            ->connectTimeout(min(10, max(1, $timeout)))
            ->acceptJson()
            ->withToken($this->apiKey)
            ->withHeaders(['User-Agent' => $this->userAgent()]);

        if ($this->forceIpv4 && defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4')) {
            $request->withOptions(['curl' => [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4]]);
        }

        return $request;
    }

    private function userAgent(): string
    {
        return 'AVDBCMS/'.AppVersion::CURRENT;
    }

    /** Turn an error answer into Upload18Unavailable (with Upload18Error) and throw it; do nothing for a 2xx answer. */
    private function throwIfError(Response $response, string $message): void
    {
        $error = Upload18Error::fromResponse($response);

        if ($error !== null) {
            throw Upload18Unavailable::withError($message, $error);
        }
    }

    private function decode(Response $response): mixed
    {
        $body = ltrim($response->body(), "\xEF\xBB\xBF \t\r\n");

        if ($body === '' || strlen($body) > 2_000_000) {
            return null;
        }

        try {
            return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The upload address of a direct-upload answer: an https address, or an http one only when the site itself talks to
     * Upload18 over http (a local test server). Anything else is null.
     */
    private function safeUploadUrl(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '' || strlen($value) > 2048) {
            return null;
        }

        $value = trim($value);
        $parts = parse_url($value);
        $schemes = str_starts_with(strtolower($this->apiUrl), 'http://') ? ['https', 'http'] : ['https'];

        return is_array($parts) && in_array(strtolower((string) ($parts['scheme'] ?? '')), $schemes, true) && ($parts['host'] ?? '') !== ''
            ? $value
            : null;
    }

    /** Remember the storage-node host for the CSP connect-src (setting uploads.upload18_node_host); never the URL query. */
    private function rememberNodeHost(string $host): void
    {
        if ($host === '' || ! str_contains($host, '.')) {
            return;
        }

        try {
            $current = Upload18Hosts::hostOf('https://'.(string) (Setting::getGroup('uploads')['upload18_node_host'] ?? ''));

            if ($current === $host) {
                return;
            }

            Setting::set('upload18_node_host', $host, 'uploads');
        } catch (Throwable $e) {
            Log::info('Upload18 storage-node host could not be saved ('.class_basename($e).').');
        }
    }

    /**
     * @return array{found: bool, ready: bool, failed: bool, did: string, vid: string, play_url: ?string, state: string, pct: ?int, eta_s: ?int, zt: string, duration_seconds: ?int, message: ?string}
     */
    private static function emptyStatus(string $did): array
    {
        return [
            'found' => false,
            'ready' => false,
            'failed' => false,
            'did' => $did,
            'vid' => '',
            'play_url' => null,
            'state' => 'unknown',
            'pct' => null,
            'eta_s' => null,
            'zt' => '0',
            'duration_seconds' => null,
            'message' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{found: bool, ready: bool, failed: bool, did: string, vid: string, play_url: ?string, state: string, pct: ?int, eta_s: ?int, zt: string, duration_seconds: ?int, message: ?string}
     */
    private static function normalizeStatus(array $data, string $fallbackDid): array
    {
        $did = self::str($data['did'] ?? $data['id'] ?? '');
        $did = $did !== '' ? $did : $fallbackDid;
        $vid = self::str($data['vid'] ?? '');
        $state = strtolower(self::str($data['state'] ?? $data['processing_status'] ?? ''));
        $zt = self::str($data['zt'] ?? '');

        if ($zt === '' && $state !== '') {
            $zt = Upload18Item::ztFromState($state);
        }

        $zt = $zt !== '' ? $zt : '0';
        $playUrl = is_string($data['play_url'] ?? null) && trim($data['play_url']) !== '' ? trim($data['play_url']) : null;

        if ($playUrl !== null) {
            Upload18Playback::remember($playUrl);
        }

        $failed = $state === 'failed' || $state === 'error' || $zt === '3';
        $ready = ! $failed && $vid !== '' && ($state === 'ready' || $zt === '2');

        return [
            'found' => true,
            'ready' => $ready,
            'failed' => $failed,
            'did' => $did,
            'vid' => $vid,
            'play_url' => $playUrl,
            'state' => $state !== '' ? $state : ($ready ? 'ready' : ($failed ? 'failed' : 'processing')),
            'pct' => self::clampedInt($data['pct'] ?? null, 0, 100),
            'eta_s' => self::clampedInt($data['eta_s'] ?? null, 0, 86400),
            'zt' => $zt,
            'duration_seconds' => DurationParser::toSeconds($data['duration_seconds'] ?? $data['duration'] ?? null),
            'message' => $failed ? __('The video host could not process this video. Please upload it again.') : null,
        ];
    }

    /**
     * An /uploadstatus answer that says something about the upload: its did or vid, or a state / zt. Anything else (an
     * empty body, an HTML page, {"status":"success"} alone) is not a status.
     *
     * @param  array<string, mixed>  $data
     */
    private static function carriesStatus(array $data): bool
    {
        foreach (['did', 'id', 'vid', 'state', 'processing_status', 'zt'] as $field) {
            if (self::str($data[$field] ?? null) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The page to read after $page of /myvideo, or null when $page is the last one. API v2.2 says to follow next_page
     * until has_more is false; its answers also carry total_page and a "pagination" object with the same facts. So:
     * has_more (top level or in pagination) decides whenever Upload18 sends it, with next_page as the page to read (else
     * simply the next one); without it, next_page alone (missing, null or not after $page = the last page); without
     * either, total_page; and an answer with none of them has more only when this page came back full. A next page is
     * always after $page, so a walk that follows it can never loop.
     *
     * @param  array<string, mixed>  $json
     */
    private static function nextListPage(array $json, int $page, int $perPage, int $count): ?int
    {
        $pagination = is_array($json['pagination'] ?? null) ? $json['pagination'] : [];
        $hasMore = $json['has_more'] ?? $pagination['has_more'] ?? null;
        $next = self::positiveInt($json['next_page'] ?? $pagination['next_page'] ?? null);
        $next = $next !== null && $next > $page ? $next : null;

        if ($hasMore !== null) {
            return Upload18Item::flag($hasMore) ? ($next ?? $page + 1) : null;
        }

        if (array_key_exists('next_page', $json) || array_key_exists('next_page', $pagination)) {
            return $next;
        }

        $totalPages = self::positiveInt($json['total_page'] ?? $pagination['total_pages'] ?? null);

        if ($totalPages !== null) {
            return $totalPages > $page ? $page + 1 : null;
        }

        return $count >= $perPage ? $page + 1 : null;
    }

    private static function str(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        return is_string($value) ? trim($value) : '';
    }

    private static function digits(mixed $value): ?int
    {
        $value = is_string($value) ? trim($value) : $value;

        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        return is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1 ? (int) $value : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && preg_match('/^\d{1,18}$/', trim($value)) === 1) {
            $int = (int) trim($value);

            return $int > 0 ? $int : null;
        }

        if (is_float($value) && $value > 0) {
            return (int) $value;
        }

        return null;
    }

    private static function clampedInt(mixed $value, int $min, int $max): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return max($min, min($max, (int) round((float) $value)));
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true));
    }
}
