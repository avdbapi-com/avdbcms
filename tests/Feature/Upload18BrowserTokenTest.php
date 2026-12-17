<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Upload18Service;
use App\Support\Upload18\KeyInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Upload18 API v2.2 keys and the member upload config (AVDBCMS 1.3.0). The browser never gets the site's key or an upload
 * token any more: a visitor's IP is never on the key's whitelist, so a token would be unusable from a browser. Instead the
 * server mints a signed storage-node upload URL per upload (POST /directupload, not IP-bound, CORS *) and hands only that
 * URL to the browser (CONTRACT_130 §2). Every server call to Upload18 still sends the key in the Authorization: Bearer
 * header only. The Upload18 connection card warns the owner about a key that is too powerful or too weak
 * (KeyInfo / Upload18DiagnosticsController).
 */
class Upload18BrowserTokenTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'u18r_SITEkeyForTests0123456789abcdefABCDE';

    private const API = 'https://upload18.test/api';

    /** The signed storage-node URL the server mints for the browser; its own "key" query is the node session, not the API key. */
    private const NODE = 'https://node7.upload18.test/upload?key=signed-node-session';

    /** What the fake Upload18 answers: directupload => [status, json], keyinfo => [status, json] */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.upload18.api_key' => self::KEY,
            'services.upload18.api_url' => self::API,
            'services.upload18.default_cid' => '15',
            'services.upload18.default_mycid' => '0',
            'services.upload18.default_fid' => '18',
            'services.upload18.allow_server_fallback' => false,
            'site.allow_uploads' => true,
        ]);

        $this->answers = [
            'directupload' => [200, ['status' => 'success', 'data' => ['upload_url' => self::NODE, 'expires_at' => null]]],
            'keyinfo' => [200, ['status' => 'success', 'data' => ['type' => 'restricted', 'scopes' => ['upload', 'read']]]],
        ];

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            $path = (string) (parse_url($request->url(), PHP_URL_PATH) ?? '');

            foreach (['directupload', 'keyinfo'] as $endpoint) {
                if (str_ends_with($path, '/'.$endpoint)) {
                    [$status, $json] = $this->answers[$endpoint];

                    return $json === null ? Http::response('', $status) : Http::response($json, $status);
                }
            }

            if (str_contains($request->url(), '/uploadstatus')) {
                return Http::response(['status' => 'success', 'id' => 7, 'vid' => 'abc', 'zt' => '2']);
            }

            if (str_contains($request->url(), '/myvideo')) {
                return Http::response(['status' => 'success', 'data' => [['id' => 7, 'vid' => 'abc', 'zt' => '2', 'size_bytes' => 10]], 'total_page' => 1]);
            }

            // getvideodetail / updatevideo / deletevideo and anything else on the API.
            return Http::response(['status' => 'success', 'data' => ['id' => 7, 'vid' => 'abc', 'zt' => '2']]);
        });
    }

    public function test_the_browser_gets_a_signed_storage_node_url_never_the_key(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->getJson(route('videos.upload18.config'))
            ->assertOk()
            ->assertJsonPath('upload_mode', 'node')
            ->assertJsonPath('upload_url', self::NODE)
            ->assertJsonPath('direct_only', true)
            ->assertJsonPath('allow_server_fallback', false)
            ->assertJsonPath('server_chunk_url', null)
            ->assertJsonPath('pending_url', route('videos.upload18.pending', [], false))
            ->assertJsonMissingPath('apikey');

        // The site's key never reaches the browser (the node URL's own signed "key" query is the node session, not the key).
        $this->assertStringNotContainsString(self::KEY, $response->getContent());

        // The mint is a POST /directupload that carries the key in the Authorization header only, never in the URL or body.
        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/directupload')) {
                return false;
            }

            return $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer '.self::KEY)
                && ! str_contains($request->url(), self::KEY)
                && ! str_contains((string) $request->body(), self::KEY);
        });
        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), self::KEY)
            || str_contains((string) $request->body(), self::KEY));
    }

    public function test_the_config_folder_is_sent_to_the_node_mint_when_one_is_set(): void
    {
        config(['services.upload18.default_mycid' => '139']);

        $this->actingAs(User::factory()->create())->getJson(route('videos.upload18.config'))->assertOk();

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/directupload')) {
                return false;
            }

            $body = json_decode((string) $request->body(), true);

            return is_array($body) && (int) ($body['mycid'] ?? 0) === 139;
        });
    }

    public function test_the_config_mint_is_limited_to_thirty_an_hour_per_member(): void
    {
        // ADDENDUM A2: 30 node mints an hour per member (RateLimiter key upload18-config:<id>), on top of auth/quota. Raise
        // the shared per-minute upload limit here so only the config's own hourly limit decides when it refuses.
        config(['site.upload_rate_limit' => 1000]);
        $member = User::factory()->create();

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($member)->getJson(route('videos.upload18.config'))->assertOk();
        }

        $this->actingAs($member)
            ->getJson(route('videos.upload18.config'))
            ->assertStatus(429)
            ->assertJsonPath('code', 'rate_limited');

        // Another member still has their own allowance.
        $this->actingAs(User::factory()->create())->getJson(route('videos.upload18.config'))->assertOk();
    }

    public function test_when_upload18_will_not_mint_the_member_gets_a_safe_error_and_no_key(): void
    {
        // A key problem (the owner must fix the key/whitelist): a member-safe 503, never the key or Upload18's own detail.
        $this->answers['directupload'] = [403, ['status' => 'error', 'error_code' => 'ip_not_allowed', 'client_ip' => '203.0.113.9']];

        $keyProblem = $this->actingAs(User::factory()->create())
            ->getJson(route('videos.upload18.config'))
            ->assertStatus(503)
            ->assertJsonPath('code', 'upload18_key')
            ->assertJsonMissingPath('apikey');

        $this->assertStringNotContainsString(self::KEY, $keyProblem->getContent());
        $this->assertStringNotContainsString('203.0.113.9', $keyProblem->getContent());

        // A passing problem (busy/5xx): a member-safe "busy" error with the retry hint.
        $this->answers['directupload'] = [503, ['status' => 'error', 'error_code' => 'upload_server_unavailable']];

        $busy = $this->actingAs(User::factory()->create())
            ->getJson(route('videos.upload18.config'))
            ->assertStatus(503)
            ->assertJsonPath('code', 'upload18_busy')
            ->assertJsonMissingPath('apikey');

        $this->assertStringNotContainsString(self::KEY, $busy->getContent());
    }

    public function test_the_node_mint_is_logged_with_the_host_only_never_the_url_or_key(): void
    {
        Log::spy();

        $this->actingAs(User::factory()->create())->getJson(route('videos.upload18.config'))->assertOk();

        // ADDENDUM A2: the owner can follow every mint, but the log keeps only the node host and the expiry, never the
        // signed URL (its "key" query is a credential) or the API key.
        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []): bool {
            if (! str_contains($message, 'node upload URL minted')) {
                return false;
            }

            $dump = $message.' '.json_encode($context);

            return ($context['node_host'] ?? null) === 'node7.upload18.test'
                && ! str_contains($dump, self::KEY)
                && ! str_contains($dump, 'signed-node-session')
                && ! str_contains($dump, self::NODE);
        })->once();
    }

    public function test_every_server_call_sends_the_key_as_a_bearer_header_only(): void
    {
        $service = app(Upload18Service::class);
        $service->listVideos(1, 10);
        $service->listVideosStrict(1, 10);
        $service->findVideoByDid('7', 10, 1);
        $service->findItems(['7'], 10, 1);
        $service->statusForDid('7');
        $service->getVideoDetail('abc');
        $service->itemByVid('abc', '7');
        $service->updateVideo('abc', ['name' => 'Renamed', 'apikey' => 'never-sent']);
        $service->deleteVideo('abc');
        $service->directUpload();
        $service->keyInfo();

        $recorded = Http::recorded();
        $this->assertGreaterThanOrEqual(10, $recorded->count());

        foreach ($recorded as [$request]) {
            /** @var HttpRequest $request */
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.self::KEY), 'Bearer header on '.$request->url());
            $this->assertStringNotContainsString('apikey', $request->url());
            $this->assertStringNotContainsString(self::KEY, $request->url());
            $this->assertStringNotContainsString('apikey', (string) $request->body());
            $this->assertStringNotContainsString(self::KEY, (string) $request->body());
        }
    }

    public function test_the_upload18_card_warns_about_a_key_that_is_too_powerful_or_too_weak(): void
    {
        $cases = [
            'master' => [[200, ['status' => 'success', 'data' => ['type' => 'master', 'scopes' => ['upload', 'read', 'edit', 'delete']]]], 'This is your Upload18 master key, which Upload18 no longer accepts'],
            'delete' => [[200, ['status' => 'success', 'data' => ['type' => 'restricted', 'scopes' => ['upload', 'read', 'delete']]]], 'This key can also edit or delete your Upload18 videos.'],
            'no-read' => [[200, ['status' => 'success', 'data' => ['type' => 'restricted', 'scopes' => ['upload']]]], 'This key cannot read your video list'],
            'no-upload' => [[200, ['status' => 'success', 'data' => ['type' => 'restricted', 'scopes' => ['read']]]], 'This key cannot upload videos.'],
            'refused' => [[401, ['status' => 'error', 'error_code' => 'invalid_api_key']], 'Upload18 does not accept this key'],
            'token' => [[200, ['status' => 'success', 'data' => ['type' => 'upload_token', 'scopes' => ['upload']]]], 'This is a short-lived upload token, not a key.'],
        ];

        foreach ($cases as $name => [$answer, $text]) {
            $this->answers['keyinfo'] = $answer;
            config(['services.upload18.api_key' => self::KEY.'-'.$name]);

            $html = view('admin.settings.extras.card-settings-videos-upload18')->render();

            $this->assertStringContainsString('Check your Upload18 key', $html, $name);
            $this->assertStringContainsString($text, $html, $name);
            $this->assertStringNotContainsString(self::KEY, $html, $name);
        }

        $this->answers['keyinfo'] = [200, ['status' => 'success', 'data' => ['type' => 'restricted', 'scopes' => ['read', 'upload']]]];
        config(['services.upload18.api_key' => self::KEY.'-good']);
        $html = view('admin.settings.extras.card-settings-videos-upload18')->render();
        $this->assertStringNotContainsString('Check your Upload18 key', $html);
        $this->assertStringContainsString('Key checked: a restricted key with Upload + Read.', $html);

        // Upload18 could not be asked: no warning, no claim either way.
        $this->answers['keyinfo'] = [502, null];
        config(['services.upload18.api_key' => self::KEY.'-down']);
        $html = view('admin.settings.extras.card-settings-videos-upload18')->render();
        $this->assertStringNotContainsString('Check your Upload18 key', $html);
        $this->assertStringNotContainsString('Key checked', $html);

        // No key saved: the card says to add one (the key field is below it) and asks Upload18 nothing.
        config(['services.upload18.api_key' => '']);
        $calls = Http::recorded()->count();
        $html = view('admin.settings.extras.card-settings-videos-upload18')->render();
        $this->assertStringContainsString('Add your Upload18 key', $html);
        $this->assertSame($calls, Http::recorded()->count());
    }

    /**
     * The card never waits for Upload18 once a key was checked: it shows the last answer and asks again after the page was
     * sent. Only a key never checked before (the owner just saved it) is asked while the page is made.
     */
    public function test_the_upload18_card_never_waits_for_upload18_once_the_key_was_checked(): void
    {
        config(['services.upload18.api_key' => self::KEY.'-card']);
        $card = fn (): string => view('admin.settings.extras.card-settings-videos-upload18')->render();

        // A key never checked before: asked now, so the owner sees at once what the new key may do.
        $this->assertStringContainsString('Key checked: a restricted key with Upload + Read.', $card());
        $this->assertSame(1, $this->sent('/keyinfo'));

        // The same day: the kept answer, nothing asked.
        $this->assertStringContainsString('Key checked', $card());
        $this->app->terminate();
        $this->assertSame(1, $this->sent('/keyinfo'));

        // A day later the key became a master key on Upload18: the page still shows the last answer at once ...
        $this->travel(25)->hours();
        $this->answers['keyinfo'] = [200, ['status' => 'success', 'data' => ['type' => 'master', 'scopes' => ['upload', 'read', 'edit', 'delete']]]];
        $this->assertStringContainsString('Key checked', $card());
        $this->assertSame(1, $this->sent('/keyinfo'), 'nothing is asked while the page is made');

        // ... and Upload18 is asked once the page was sent; the next page shows the new answer.
        $this->app->terminate();
        $this->assertSame(2, $this->sent('/keyinfo'));
        $this->assertStringContainsString('This is your Upload18 master key, which Upload18 no longer accepts', $card());
        $this->app->terminate();
        $this->assertSame(2, $this->sent('/keyinfo'));
    }

    public function test_the_card_asks_keyinfo_about_once_a_day_per_key(): void
    {
        $card = fn (): string => view('admin.settings.extras.card-settings-videos-upload18')->render();

        $card();
        $card();
        $this->assertSame(1, $this->sent('/keyinfo'));

        $this->travel(25)->hours();
        $card();
        $this->app->terminate();
        $this->assertSame(2, $this->sent('/keyinfo'));

        // Another key is asked about at once.
        config(['services.upload18.api_key' => self::KEY.'X']);
        $card();
        $this->assertSame(3, $this->sent('/keyinfo'));
    }

    public function test_keyinfo_answers_are_read_safely(): void
    {
        // No key ever reaches a browser now (1.3.0): allowsBrowserFallback() is always false; isRecommended()/problems()
        // are what the connection card reads instead.
        $restricted = KeyInfo::fromAnswer(['status' => 'success', 'data' => ['type' => 'restricted', 'scopes' => ['upload', 'read']]]);
        $this->assertFalse($restricted->allowsBrowserFallback());
        $this->assertSame([], $restricted->problems());
        $this->assertTrue($restricted->isRecommended());

        $text = KeyInfo::fromAnswer(['data' => ['type' => 'restricted', 'permissions' => 'upload, read , delete']]);
        $this->assertFalse($text->allowsBrowserFallback());
        $this->assertSame(['edit_delete'], $text->problems());

        $map = KeyInfo::fromAnswer(['data' => ['type' => 'Restricted', 'scopes' => ['upload' => true, 'read' => '1', 'edit' => false]]]);
        $this->assertFalse($map->allowsBrowserFallback());
        $this->assertTrue($map->isRecommended());

        $star = KeyInfo::fromAnswer(['data' => ['scopes' => ['*']]]);
        $this->assertTrue($star->isMaster());
        $this->assertFalse($star->allowsBrowserFallback());

        $this->assertSame(['invalid'], KeyInfo::fromAnswer(null, 401)->problems());
        $this->assertSame(['invalid'], KeyInfo::fromAnswer(['status' => 'error', 'error_code' => 'invalid_api_key'])->problems());
        $this->assertSame(KeyInfo::UNKNOWN, KeyInfo::fromAnswer('<html>')->status);
        $this->assertSame(KeyInfo::UNKNOWN, KeyInfo::fromAnswer(['status' => 'success', 'data' => []])->status);
        $this->assertFalse(KeyInfo::fromAnswer(['status' => 'success', 'data' => ['type' => 'restricted']])->allowsBrowserFallback());
        $this->assertSame(['token'], KeyInfo::fromAnswer(['data' => ['type' => 'upload_token', 'scopes' => ['upload']]])->problems());
    }

    private function sent(string $endpoint): int
    {
        return Http::recorded(fn (HttpRequest $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $endpoint))->count();
    }
}
