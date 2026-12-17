<?php

namespace App\Support\Upload18;

use Illuminate\Http\Client\Response;
use Throwable;

/**
 * An error answer of the Upload18 API v2.2 (upload18.to), read once and explained in plain words.
 *
 * Upload18 answers errors as JSON {"status":"error","msg":"…","error_code":"…","request_id":"…"} (plus "client_ip" when
 * the caller's address is not on the key's IP whitelist) and sends Retry-After on 429 and 503. This class keeps what the
 * site needs: the HTTP status, the error code, Upload18's own message, the caller IP Upload18 saw, the request id for
 * Upload18's support and the wait it asked for. Never the key or a member's data.
 *
 *  - adminMessage(): what the owner should do (Settings > Videos & uploads, logs, the admin notice);
 *  - memberMessage(): what a member may read on the upload page (no key details);
 *  - category(): KEY (the owner must fix the key or the account), RETRY (wait and try again), UPLOAD (the upload
 *    session must start again), CONFIG (category or folder settings), CHANGES (change protection), NOT_FOUND, OTHER.
 */
final class Upload18Error
{
    public const KEY = 'key';

    public const RETRY = 'retry';

    public const UPLOAD = 'upload';

    public const CONFIG = 'config';

    public const CHANGES = 'changes';

    public const NOT_FOUND = 'not_found';

    public const OTHER = 'other';

    private const KEY_CODES = [
        'missing_api_key', 'invalid_api_key', 'key_expired', 'key_paused', 'master_key_disabled',
        'ip_whitelist_required', 'ip_not_allowed', 'insufficient_scope', 'account_unverified', 'api_access_required',
        'account_restricted', 'quota_exceeded', 'credential_in_query', 'invalid_upload_token', 'upload_token_expired',
        'upload_token_mismatch', 'upload_token_url_not_allowed',
    ];

    private const RETRY_CODES = [
        'rate_limit_exceeded', 'concurrency_limit_exceeded', 'uploadtoken_rate_limited', 'otp_rate_limited',
        'upload_server_unavailable', 'remote_server_unavailable', 'idempotency_in_flight',
    ];

    private const UPLOAD_CODES = [
        'upload_session_expired', 'upload_key_expired', 'duplicate_upload_loop', 'storage_chunk_too_large',
        'idempotency_mismatch', 'invalid_expires_in',
    ];

    private const CONFIG_CODES = ['missing_cid', 'invalid_cid', 'invalid_mycid', 'invalid_folder_id', 'folder_not_found', 'remote_host_unsupported'];

    private const CHANGES_CODES = ['otp_required', 'otp_invalid', 'otp_expired', 'api_changes_blocked', 'otp_unavailable', 'otp_not_enabled'];

    private const NOT_FOUND_CODES = ['video_not_found', 'not_found', 'invalid_vid'];

    public function __construct(
        public readonly int $httpStatus,
        public readonly string $code,
        public readonly string $upstreamMessage = '',
        public readonly ?string $clientIp = null,
        public readonly ?string $requestId = null,
        public readonly ?int $retryAfter = null,
    ) {}

    /**
     * The error of an HTTP answer, or null when it is not an error (2xx without "status":"error"). A non-JSON error
     * page still gives an error with an empty code.
     */
    public static function fromResponse(Response $response): ?self
    {
        $json = self::decode($response->body());

        return self::fromParts(
            $response->status(),
            $json,
            $response->header('Retry-After'),
            $response->header('X-Request-ID'),
        );
    }

    /**
     * The error of an already decoded answer.
     *
     * @param  mixed  $json  the decoded body (array or anything else)
     */
    public static function fromParts(int $httpStatus, mixed $json, mixed $retryAfterHeader = null, mixed $requestIdHeader = null): ?self
    {
        $data = is_array($json) ? $json : [];
        $status = strtolower(trim((string) ($data['status'] ?? '')));
        $isError = $httpStatus >= 400 || $status === 'error';

        if (! $isError) {
            return null;
        }

        $code = strtolower(trim((string) ($data['error_code'] ?? $data['code'] ?? '')));
        $code = preg_match('/^[a-z][a-z0-9_]{0,63}$/', $code) === 1 ? $code : '';

        $message = trim((string) ($data['msg'] ?? $data['message'] ?? ''));
        $message = mb_substr(preg_replace('/\s+/u', ' ', $message) ?? '', 0, 300);

        $clientIp = is_string($data['client_ip'] ?? null) && filter_var(trim($data['client_ip']), FILTER_VALIDATE_IP) !== false
            ? trim($data['client_ip'])
            : null;

        $requestId = $data['request_id'] ?? $requestIdHeader;
        $requestId = is_string($requestId) && preg_match('/^[A-Za-z0-9._-]{1,80}$/', trim($requestId)) === 1 ? trim($requestId) : null;

        $retryAfter = self::retrySeconds($data['retry_after'] ?? $retryAfterHeader);

        return new self($httpStatus, $code, $message, $clientIp, $requestId, $retryAfter);
    }

    /** The error of a thrown exception that carries one (Upload18Unavailable), else null. */
    public static function fromThrowable(?Throwable $e): ?self
    {
        while ($e !== null) {
            if ($e instanceof Upload18Unavailable && $e->error() !== null) {
                return $e->error();
            }

            $e = $e->getPrevious();
        }

        return null;
    }

    public function category(): string
    {
        return match (true) {
            in_array($this->code, self::KEY_CODES, true) => self::KEY,
            in_array($this->code, self::RETRY_CODES, true) => self::RETRY,
            in_array($this->code, self::UPLOAD_CODES, true) => self::UPLOAD,
            in_array($this->code, self::CONFIG_CODES, true) => self::CONFIG,
            in_array($this->code, self::CHANGES_CODES, true) => self::CHANGES,
            in_array($this->code, self::NOT_FOUND_CODES, true) => self::NOT_FOUND,
            $this->code === '' && $this->httpStatus === 401 => self::KEY,
            $this->code === '' && ($this->httpStatus === 429 || $this->httpStatus >= 500) => self::RETRY,
            $this->code === '' && $this->httpStatus === 404 => self::NOT_FOUND,
            default => self::OTHER,
        };
    }

    /** The owner must change the key, its whitelist or the Upload18 account before uploads can work. */
    public function isKeyProblem(): bool
    {
        return $this->category() === self::KEY;
    }

    /** Waiting and asking again may help (rate limit, busy servers, 5xx). */
    public function isRetryable(): bool
    {
        return $this->category() === self::RETRY;
    }

    public function isIpProblem(): bool
    {
        return in_array($this->code, ['ip_whitelist_required', 'ip_not_allowed'], true);
    }

    /** The caller IP Upload18 saw is an IPv6 address. */
    public function clientIpIsIpv6(): bool
    {
        return $this->clientIp !== null && filter_var($this->clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    /** What the owner should do, in plain words (translated). */
    public function adminMessage(): string
    {
        $message = match ($this->code) {
            'missing_api_key' => __('No Upload18 key is saved. Create a restricted key on upload18.to with the Upload and Read permissions and paste it here.'),
            'invalid_api_key', 'key_expired' => __('Upload18 does not accept this key: it was revoked, regenerated or mistyped. Create a new restricted key on upload18.to and paste it here.'),
            'key_paused' => __('This Upload18 key is paused. Resume it on upload18.to or create a new restricted key.'),
            'master_key_disabled' => __('This is your Upload18 master key, and Upload18 no longer accepts master keys for API calls. Create a restricted key with the Upload and Read permissions and paste it here.'),
            'ip_whitelist_required' => __('This Upload18 key has no IP whitelist. On upload18.to, add the public IP address of this server to the key (1 to 5 addresses).'),
            'ip_not_allowed' => $this->clientIp !== null
                ? __('Upload18 sees this server as :ip, which is not on the IP whitelist of the key. Add :ip to the key on upload18.to.', ['ip' => $this->clientIp])
                : __('The IP address of this server is not on the IP whitelist of the key. Add it to the key on upload18.to.'),
            'insufficient_scope' => __('This Upload18 key lacks a permission the site needs. Give it the Upload and Read permissions on upload18.to.'),
            'account_unverified', 'api_access_required' => __('Your Upload18 account must be verified before it can upload. Finish the verification on upload18.to.'),
            'account_restricted', 'quota_exceeded' => __('Your Upload18 account is restricted or over its quota. Check your account on upload18.to.'),
            'credential_in_query' => __('Upload18 refused a request that carried the key in its address. Update AVDBCMS to the latest version.'),
            'invalid_upload_token', 'upload_token_expired', 'upload_token_mismatch', 'upload_token_url_not_allowed' => __('Upload18 refused an upload token. Check the key on upload18.to and try again.'),
            'rate_limit_exceeded', 'concurrency_limit_exceeded', 'uploadtoken_rate_limited', 'otp_rate_limited', 'idempotency_in_flight' => $this->retryAfter !== null
                ? __('Upload18 is limiting requests from this key right now. Try again in :seconds seconds.', ['seconds' => $this->retryAfter])
                : __('Upload18 is limiting requests from this key right now. Try again in a minute.'),
            'upload_server_unavailable', 'remote_server_unavailable' => __('Upload18 has no upload server available right now. Try again later.'),
            'upload_session_expired', 'upload_key_expired' => __('The Upload18 upload session expired. Start the upload again.'),
            'duplicate_upload_loop' => __('Upload18 stopped repeated uploads of the same file. Wait an hour or check the videos already on Upload18.'),
            'storage_chunk_too_large' => __('A piece of the upload was larger than Upload18 accepts (50 MB). Lower the chunk size in Settings.'),
            'missing_cid', 'invalid_cid', 'invalid_mycid', 'invalid_folder_id', 'folder_not_found' => __('Upload18 does not accept the category or folder set in Settings (:code).', ['code' => $this->code]),
            'otp_required', 'otp_invalid', 'otp_expired', 'otp_unavailable', 'otp_not_enabled' => __('Upload18 asks for an e-mailed code before the API may change or delete videos (change protection on upload18.to).'),
            'api_changes_blocked' => __('Upload18 change protection blocks changes through the API (setting on upload18.to).'),
            'video_not_found', 'not_found', 'invalid_vid' => __('Upload18 does not have this video, or it belongs to another account.'),
            default => $this->httpStatus >= 500 || $this->httpStatus === 429
                ? __('Upload18 is not answering normally right now (HTTP :status). Try again later.', ['status' => $this->httpStatus])
                : __('Upload18 answered with an error (:code, HTTP :status).', ['code' => $this->code !== '' ? $this->code : '-', 'status' => $this->httpStatus]),
        };

        if ($this->isIpProblem() && $this->clientIpIsIpv6()) {
            $message .= ' '.__('This server reaches Upload18 over IPv6: add that address too, or turn on "Connect to Upload18 over IPv4 only".');
        }

        return $message;
    }

    /** What a member may read on the upload page (no key or account details). */
    public function memberMessage(): string
    {
        return match ($this->category()) {
            self::RETRY => __('The video host is busy right now. Please try again in a minute.'),
            self::UPLOAD => __('The upload session expired. Please start the upload again.'),
            default => __('Uploads are not available right now. Please try again later.'),
        };
    }

    /** For logs: never the key or a member's data. @return array<string, mixed> */
    public function logContext(): array
    {
        return array_filter([
            'http_status' => $this->httpStatus,
            'error_code' => $this->code !== '' ? $this->code : null,
            'client_ip' => $this->clientIp,
            'request_id' => $this->requestId,
            'retry_after' => $this->retryAfter,
        ], static fn ($value): bool => $value !== null);
    }

    /** A short technical line for an exception message or a log line. */
    public function summary(): string
    {
        return 'HTTP '.$this->httpStatus
            .($this->code !== '' ? ', '.$this->code : '')
            .($this->clientIp !== null ? ', client_ip '.$this->clientIp : '')
            .($this->requestId !== null ? ', request '.$this->requestId : '');
    }

    /** @return array{http_status: int, code: string, client_ip: ?string, request_id: ?string, retry_after: ?int, category: string} */
    public function toArray(): array
    {
        return [
            'http_status' => $this->httpStatus,
            'code' => $this->code,
            'client_ip' => $this->clientIp,
            'request_id' => $this->requestId,
            'retry_after' => $this->retryAfter,
            'category' => $this->category(),
        ];
    }

    private static function decode(string $body): mixed
    {
        $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");

        if ($body === '' || strlen($body) > 1_000_000) {
            return null;
        }

        try {
            return json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    private static function retrySeconds(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && preg_match('/^\s*\d{1,6}\s*$/', $value) === 1)) {
            return max(0, min(86400, (int) $value));
        }

        if (is_float($value) && $value >= 0) {
            return max(0, min(86400, (int) ceil($value)));
        }

        if (is_string($value) && trim($value) !== '') {
            $at = strtotime(trim($value));

            if ($at !== false) {
                return max(0, min(86400, $at - time()));
            }
        }

        return null;
    }
}
