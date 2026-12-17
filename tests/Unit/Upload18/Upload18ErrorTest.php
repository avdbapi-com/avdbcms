<?php

namespace Tests\Unit\Upload18;

use App\Support\Upload18\Upload18Error;
use App\Support\Upload18\Upload18Unavailable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * AVDBCMS 1.3.0: App\Support\Upload18\Upload18Error reads an error answer of Upload18's API v2.2 once and explains it.
 * Upload18 answers {"status":"error","msg":"…","error_code":"…","request_id":"…"} (+ "client_ip" when the caller is not
 * on the key's IP whitelist) and sends Retry-After on 429 and 503.
 *
 * Every error code falls in one category (KEY: the owner must fix the key or the account; RETRY: wait and try again;
 * UPLOAD: start the upload again; CONFIG: category or folder settings; CHANGES: Upload18's change protection;
 * NOT_FOUND; OTHER), and an answer without a code falls back on its HTTP status. The owner reads what to do
 * (adminMessage(), with the IP Upload18 saw and an IPv6 hint), a member reads a short text without key or account details
 * (memberMessage()), and logs get the status, code, client IP, request id and wait only (logContext()): never a key, a
 * token or a storage node's signed address.
 */
class Upload18ErrorTest extends TestCase
{
    private const KEY_CODES = [
        'missing_api_key', 'invalid_api_key', 'key_expired', 'key_paused', 'master_key_disabled', 'ip_whitelist_required',
        'ip_not_allowed', 'insufficient_scope', 'account_unverified', 'api_access_required', 'account_restricted',
        'quota_exceeded', 'credential_in_query', 'invalid_upload_token', 'upload_token_expired', 'upload_token_mismatch',
        'upload_token_url_not_allowed',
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

    /** The three texts a member may read. */
    private const MEMBER_TEXTS = [
        Upload18Error::RETRY => 'The video host is busy right now. Please try again in a minute.',
        Upload18Error::UPLOAD => 'The upload session expired. Please start the upload again.',
        'default' => 'Uploads are not available right now. Please try again later.',
    ];

    /** @return array<string, array{0: string, 1: string}> */
    public static function codes(): array
    {
        $cases = [];

        foreach ([
            Upload18Error::KEY => self::KEY_CODES,
            Upload18Error::RETRY => self::RETRY_CODES,
            Upload18Error::UPLOAD => self::UPLOAD_CODES,
            Upload18Error::CONFIG => self::CONFIG_CODES,
            Upload18Error::CHANGES => self::CHANGES_CODES,
            Upload18Error::NOT_FOUND => self::NOT_FOUND_CODES,
            Upload18Error::OTHER => ['some_new_code', 'internal_error'],
        ] as $category => $codes) {
            foreach ($codes as $code) {
                $cases[$code] = [$code, $category];
            }
        }

        return $cases;
    }

    #[DataProvider('codes')]
    public function test_every_error_code_falls_in_its_category(string $code, string $category): void
    {
        $error = Upload18Error::fromParts(400, ['status' => 'error', 'error_code' => $code, 'msg' => 'Upload18 says no']);

        $this->assertInstanceOf(Upload18Error::class, $error);
        $this->assertSame($code, $error->code);
        $this->assertSame($category, $error->category());
        $this->assertSame($category === Upload18Error::KEY, $error->isKeyProblem());
        $this->assertSame($category === Upload18Error::RETRY, $error->isRetryable());
        $this->assertSame(in_array($code, ['ip_whitelist_required', 'ip_not_allowed'], true), $error->isIpProblem());

        // the owner always reads something to do; a member reads one of three short texts
        $this->assertNotSame('', trim($error->adminMessage()));
        $this->assertSame(self::MEMBER_TEXTS[$category] ?? self::MEMBER_TEXTS['default'], $error->memberMessage());
        $this->assertSame($category, $error->toArray()['category']);
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function statusesWithoutCode(): array
    {
        return [
            '401: the key' => [401, Upload18Error::KEY],
            '429: wait' => [429, Upload18Error::RETRY],
            '500: wait' => [500, Upload18Error::RETRY],
            '502: wait' => [502, Upload18Error::RETRY],
            '503: wait' => [503, Upload18Error::RETRY],
            '404: not found' => [404, Upload18Error::NOT_FOUND],
            '400: other' => [400, Upload18Error::OTHER],
            '403 without a code: other' => [403, Upload18Error::OTHER],
            '200 with status error: other' => [200, Upload18Error::OTHER],
        ];
    }

    #[DataProvider('statusesWithoutCode')]
    public function test_an_answer_without_a_code_falls_back_on_its_http_status(int $status, string $category): void
    {
        $error = Upload18Error::fromParts($status, ['status' => 'error']);

        $this->assertInstanceOf(Upload18Error::class, $error);
        $this->assertSame('', $error->code);
        $this->assertSame($category, $error->category());
    }

    public function test_a_successful_answer_is_no_error(): void
    {
        $this->assertNull(Upload18Error::fromParts(200, ['status' => 'success', 'vid' => 'abc']));
        $this->assertNull(Upload18Error::fromParts(200, null));
        $this->assertNull(Upload18Error::fromParts(204, []));
        $this->assertNull(Upload18Error::fromParts(201, 'created'));
        $this->assertNull(Upload18Error::fromResponse($this->response(200, '{"status":"success","list":[]}')));

        // "status":"error" makes a 200 an error, in any case and with blanks
        $this->assertInstanceOf(Upload18Error::class, Upload18Error::fromParts(200, ['status' => ' ERROR ', 'msg' => 'no']));
        // a body that is not JSON still gives an error for an error status
        $this->assertInstanceOf(Upload18Error::class, Upload18Error::fromParts(500, 'Internal Server Error'));
    }

    public function test_the_code_is_read_in_lower_case_from_error_code_or_code_and_must_look_like_one(): void
    {
        $this->assertSame('invalid_api_key', Upload18Error::fromParts(401, ['error_code' => ' INVALID_API_KEY '])->code);
        $this->assertSame('video_not_found', Upload18Error::fromParts(404, ['code' => 'video_not_found'])->code);
        $this->assertSame('key_paused', Upload18Error::fromParts(403, ['error_code' => 'key_paused', 'code' => 'other_code'])->code, 'error_code first');

        foreach (['bad code!', '1abc', '_abc', str_repeat('a', 65), '<script>', 'key-paused', ''] as $code) {
            $this->assertSame('', Upload18Error::fromParts(429, ['error_code' => $code])->code, $code);
        }

        // a code that is no code falls back on the status
        $this->assertSame(Upload18Error::RETRY, Upload18Error::fromParts(429, ['error_code' => 'bad code!'])->category());
    }

    public function test_upload18s_own_message_is_kept_short_on_one_line(): void
    {
        $this->assertSame('Key is paused', Upload18Error::fromParts(403, ['msg' => "  Key \n is\tpaused  "])->upstreamMessage);
        $this->assertSame('From message', Upload18Error::fromParts(403, ['message' => 'From message'])->upstreamMessage);
        $this->assertSame(300, mb_strlen(Upload18Error::fromParts(403, ['msg' => str_repeat('é', 400)])->upstreamMessage));
        $this->assertSame('', Upload18Error::fromParts(403, [])->upstreamMessage);
    }

    public function test_the_ip_upload18_saw_is_named_to_the_owner_with_an_ipv6_hint(): void
    {
        $ipv4 = Upload18Error::fromParts(403, ['status' => 'error', 'error_code' => 'ip_not_allowed', 'client_ip' => ' 203.0.113.7 ']);
        $this->assertSame('203.0.113.7', $ipv4->clientIp);
        $this->assertTrue($ipv4->isIpProblem());
        $this->assertFalse($ipv4->clientIpIsIpv6());
        $this->assertSame(2, substr_count($ipv4->adminMessage(), '203.0.113.7'), 'Upload18 sees this server as :ip … Add :ip to the key');
        $this->assertStringContainsString('upload18.to', $ipv4->adminMessage());
        $this->assertStringNotContainsString('IPv6', $ipv4->adminMessage());

        $ipv6 = Upload18Error::fromParts(403, ['status' => 'error', 'error_code' => 'ip_not_allowed', 'client_ip' => '2001:db8::1']);
        $this->assertSame('2001:db8::1', $ipv6->clientIp);
        $this->assertTrue($ipv6->clientIpIsIpv6());
        $this->assertStringContainsString('2001:db8::1', $ipv6->adminMessage());
        $this->assertStringContainsString('over IPv6', $ipv6->adminMessage());
        $this->assertStringContainsString('IPv4 only', $ipv6->adminMessage());

        // a key without any whitelist: the hint too when Upload18 saw an IPv6 address
        $noList = Upload18Error::fromParts(403, ['error_code' => 'ip_whitelist_required', 'client_ip' => '2001:db8::2']);
        $this->assertStringContainsString('IP whitelist', $noList->adminMessage());
        $this->assertStringContainsString('IPv4 only', $noList->adminMessage());

        // not an IP problem: no hint, whatever address Upload18 saw
        $limited = Upload18Error::fromParts(429, ['error_code' => 'rate_limit_exceeded', 'client_ip' => '2001:db8::3']);
        $this->assertTrue($limited->clientIpIsIpv6());
        $this->assertStringNotContainsString('IPv6', $limited->adminMessage());

        // no address in the answer: the plain text, no placeholder left
        $unknown = Upload18Error::fromParts(403, ['error_code' => 'ip_not_allowed']);
        $this->assertNull($unknown->clientIp);
        $this->assertFalse($unknown->clientIpIsIpv6());
        $this->assertStringContainsString('not on the IP whitelist', $unknown->adminMessage());
        $this->assertStringNotContainsString(':ip', $unknown->adminMessage());

        // what is not an IP address is not kept
        foreach (['not-an-ip', '999.1.1.1', '203.0.113.7, 10.0.0.1', '', 5] as $value) {
            $this->assertNull(Upload18Error::fromParts(403, ['error_code' => 'ip_not_allowed', 'client_ip' => $value])->clientIp, var_export($value, true));
        }
    }

    public function test_retry_after_is_read_as_seconds_or_as_an_http_date(): void
    {
        $this->assertSame(120, Upload18Error::fromParts(429, [], '120')->retryAfter);
        $this->assertSame(45, Upload18Error::fromParts(429, [], ' 45 ')->retryAfter);
        $this->assertSame(30, Upload18Error::fromParts(429, [], 30)->retryAfter);
        $this->assertSame(2, Upload18Error::fromParts(429, [], 1.2)->retryAfter, 'a fraction rounds up');
        $this->assertSame(0, Upload18Error::fromParts(429, [], '0')->retryAfter);
        $this->assertSame(86400, Upload18Error::fromParts(503, [], '999999')->retryAfter, 'at most a day');
        $this->assertSame(15, Upload18Error::fromParts(429, ['retry_after' => 15], '120')->retryAfter, 'the body\'s value first');
        $this->assertNull(Upload18Error::fromParts(429, [])->retryAfter);
        $this->assertNull(Upload18Error::fromParts(429, [], 'soon')->retryAfter);
        $this->assertNull(Upload18Error::fromParts(429, [], '')->retryAfter);

        // an HTTP date: the seconds until then (a second may pass while the test runs)
        $inTwoMinutes = gmdate('D, d M Y H:i:s', time() + 120).' GMT';
        $seconds = Upload18Error::fromParts(503, [], $inTwoMinutes)->retryAfter;
        $this->assertIsInt($seconds);
        $this->assertGreaterThanOrEqual(118, $seconds);
        $this->assertLessThanOrEqual(120, $seconds);

        $this->assertSame(0, Upload18Error::fromParts(503, [], gmdate('D, d M Y H:i:s', time() - 600).' GMT')->retryAfter, 'a date in the past: no wait');
        $this->assertSame(86400, Upload18Error::fromParts(503, [], gmdate('D, d M Y H:i:s', time() + 3 * 86400).' GMT')->retryAfter, 'at most a day');

        // from a real answer's header
        $error = Upload18Error::fromResponse($this->response(429, '{"status":"error","error_code":"rate_limit_exceeded"}', ['Retry-After' => '90']));
        $this->assertSame(90, $error->retryAfter);
        $this->assertStringContainsString('Try again in 90 seconds.', $error->adminMessage());

        $this->assertStringContainsString('Try again in a minute.', Upload18Error::fromParts(429, ['error_code' => 'rate_limit_exceeded'])->adminMessage());
    }

    public function test_the_request_id_comes_from_the_body_or_the_header_and_must_look_like_one(): void
    {
        $this->assertSame('req-1.a_B', Upload18Error::fromParts(500, ['request_id' => ' req-1.a_B '])->requestId);
        $this->assertSame('from-header', Upload18Error::fromParts(500, [], null, 'from-header')->requestId);
        $this->assertSame('from-body', Upload18Error::fromParts(500, ['request_id' => 'from-body'], null, 'from-header')->requestId);
        $this->assertSame('hdr-9', Upload18Error::fromResponse($this->response(502, '<html>Bad gateway</html>', ['X-Request-ID' => 'hdr-9']))->requestId);

        foreach (['has space', 'https://evil.example/?key=x', str_repeat('a', 81), '<b>', ''] as $value) {
            $this->assertNull(Upload18Error::fromParts(500, ['request_id' => $value])->requestId, $value);
        }
    }

    public function test_the_owner_reads_what_to_do_and_a_member_reads_no_key_or_account_details(): void
    {
        $key = Upload18Error::fromParts(401, ['status' => 'error', 'error_code' => 'invalid_api_key', 'client_ip' => '203.0.113.9', 'request_id' => 'r-77']);
        $this->assertStringContainsString('restricted key', $key->adminMessage());
        $this->assertStringContainsString('upload18.to', $key->adminMessage());
        $this->assertSame(self::MEMBER_TEXTS['default'], $key->memberMessage());

        foreach (array_merge(...array_values(array_map(fn (array $case): array => [$case[0]], self::codes()))) as $code) {
            $member = Upload18Error::fromParts(403, ['error_code' => $code, 'client_ip' => '203.0.113.9', 'request_id' => 'r-77'], '60')->memberMessage();

            foreach (['key', 'Key', 'upload18', 'Upload18', '203.0.113.9', 'r-77', $code, 'IP', 'whitelist', 'account'] as $secret) {
                $this->assertStringNotContainsString($secret, $member, $code.': a member never reads "'.$secret.'"');
            }
        }

        $this->assertStringContainsString('(invalid_cid)', Upload18Error::fromParts(400, ['error_code' => 'invalid_cid'])->adminMessage());
        $this->assertStringContainsString('e-mailed code', Upload18Error::fromParts(403, ['error_code' => 'otp_required'])->adminMessage());
        $this->assertStringContainsString('50 MB', Upload18Error::fromParts(413, ['error_code' => 'storage_chunk_too_large'])->adminMessage());
        $this->assertStringContainsString('master key', Upload18Error::fromParts(403, ['error_code' => 'master_key_disabled'])->adminMessage());
        $this->assertStringContainsString('(HTTP 502)', Upload18Error::fromParts(502, null)->adminMessage());
        $this->assertStringContainsString('(weird_thing, HTTP 400)', Upload18Error::fromParts(400, ['error_code' => 'weird_thing'])->adminMessage());
        $this->assertStringContainsString('(-, HTTP 400)', Upload18Error::fromParts(400, ['status' => 'error'])->adminMessage());
    }

    public function test_logs_get_the_status_code_ip_request_and_wait_only_never_a_key_token_or_address(): void
    {
        $secret = 'k-SECRET-1234567890';
        $nodeUrl = 'https://node9.upload18.net/upload?key=NODESECRET0987';
        $response = $this->response(403, (string) json_encode([
            'status' => 'error',
            'error_code' => 'ip_not_allowed',
            'msg' => 'Key '.$secret.' may not upload to '.$nodeUrl,
            'client_ip' => '198.51.100.20',
            'request_id' => 'req-abc',
            'api_key' => $secret,
            'key' => $secret,
            'token' => 'tok-SECRET',
            'upload_url' => $nodeUrl,
        ]), ['Retry-After' => '30']);

        $error = Upload18Error::fromResponse($response);
        $this->assertInstanceOf(Upload18Error::class, $error);

        $this->assertSame([
            'http_status' => 403,
            'error_code' => 'ip_not_allowed',
            'client_ip' => '198.51.100.20',
            'request_id' => 'req-abc',
            'retry_after' => 30,
        ], $error->logContext());
        $this->assertSame('HTTP 403, ip_not_allowed, client_ip 198.51.100.20, request req-abc', $error->summary());
        $this->assertSame([
            'http_status' => 403,
            'code' => 'ip_not_allowed',
            'client_ip' => '198.51.100.20',
            'request_id' => 'req-abc',
            'retry_after' => 30,
            'category' => Upload18Error::KEY,
        ], $error->toArray());

        $exception = Upload18Unavailable::withError('Upload18 refused the upload', $error);

        foreach ([
            'logContext' => (string) json_encode($error->logContext()),
            'summary' => $error->summary(),
            'toArray' => (string) json_encode($error->toArray()),
            'adminMessage' => $error->adminMessage(),
            'memberMessage' => $error->memberMessage(),
            'exception message' => $exception->getMessage(),
        ] as $where => $text) {
            foreach (['SECRET', 'node9', 'upload18.net', 'key=', 'tok-'] as $leak) {
                $this->assertStringNotContainsString($leak, $text, $where.' must not carry "'.$leak.'"');
            }
        }

        // what is not known is left out of the log context
        $this->assertSame(['http_status' => 500], Upload18Error::fromParts(500, null)->logContext());
    }

    public function test_an_answer_is_read_from_json_even_with_a_byte_order_mark_and_from_an_error_page(): void
    {
        $bom = Upload18Error::fromResponse($this->response(401, "\xEF\xBB\xBF  {\"status\":\"error\",\"error_code\":\"invalid_api_key\",\"msg\":\"bad key\"}"));
        $this->assertSame('invalid_api_key', $bom->code);
        $this->assertSame('bad key', $bom->upstreamMessage);
        $this->assertSame(Upload18Error::KEY, $bom->category());

        $page = Upload18Error::fromResponse($this->response(502, '<!DOCTYPE html><title>502 Bad Gateway</title>'));
        $this->assertSame(502, $page->httpStatus);
        $this->assertSame('', $page->code);
        $this->assertSame(Upload18Error::RETRY, $page->category());
        $this->assertSame(self::MEMBER_TEXTS[Upload18Error::RETRY], $page->memberMessage());

        $empty = Upload18Error::fromResponse($this->response(503, ''));
        $this->assertSame(Upload18Error::RETRY, $empty->category());
    }

    public function test_the_error_travels_with_upload18_unavailable(): void
    {
        $error = Upload18Error::fromParts(403, ['error_code' => 'key_paused', 'request_id' => 'r-1']);
        $exception = Upload18Unavailable::withError('Upload18 did not accept the key', $error);

        $this->assertSame($error, $exception->error());
        $this->assertSame('Upload18 did not accept the key (HTTP 403, key_paused, request r-1)', $exception->getMessage());
        $this->assertSame($error, Upload18Error::fromThrowable($exception));
        $this->assertSame($error, Upload18Error::fromThrowable(new RuntimeException('the upload failed', 0, $exception)), 'found inside a wrapping exception');

        $plain = Upload18Unavailable::withError('Upload18 did not answer', null);
        $this->assertNull($plain->error());
        $this->assertSame('Upload18 did not answer', $plain->getMessage());
        $this->assertNull(Upload18Error::fromThrowable($plain));
        $this->assertNull(Upload18Error::fromThrowable(new RuntimeException('something else')));
        $this->assertNull(Upload18Error::fromThrowable(null));

        $previous = new RuntimeException('cURL error 28');
        $this->assertSame($previous, Upload18Unavailable::withError('Upload18 timed out', null, $previous)->getPrevious());
    }

    /** @param  array<string, string>  $headers */
    private function response(int $status, string $body, array $headers = []): Response
    {
        return new Response(new PsrResponse($status, $headers, $body));
    }
}
