<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UploadConfigSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** The signed storage-node URL the server mints for the browser; its own "key" query is the node session, not the API key. */
    private const NODE_URL = 'https://node.upload18.example/upload?key=signed-node-session';

    protected function setUp(): void
    {
        parent::setUp();

        // The upload config asks Upload18 for a signed storage-node upload URL (1.3.0, POST /directupload): a test never
        // reaches the real Upload18, and any call the config did not expect fails instead of leaving the test.
        Http::preventStrayRequests();
    }

    /**
     * Every member who may upload sends the file straight from the browser to the storage node (owner, 2026-09-28: uploads
     * failed for members on the server flow; kept 2026-10-25: no VPS bandwidth is a hard requirement), so a regular member
     * gets the direct (node) mode, not the server flow this test asserted before. Its security intent stays: the provider
     * key does not reach a member's browser. Since 1.3.0 the browser gets a signed storage-node URL (not the key and not an
     * upload token: a visitor's IP is never on the restricted key's whitelist, so a token would be unusable in a browser),
     * the key goes only in the Authorization: Bearer header of the server's mint, and the server fallback stays off unless
     * enabled (the restricted Upload + Read key and the full config contract are covered by Upload18BrowserTokenTest).
     */
    public function test_regular_upload_config_mints_a_node_url_never_the_provider_key(): void
    {
        config([
            'services.upload18.api_key' => 'secret-upload18-key',
            'services.upload18.api_url' => 'https://upload18.example/api',
            'services.upload18.default_cid' => '15',
            'services.upload18.default_mycid' => '0',
            'services.upload18.default_fid' => '18',
            'services.upload18.allow_server_fallback' => false,
            'site.allow_uploads' => true,
        ]);
        $this->fakeNodeMint();

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson(route('videos.upload18.config'))->assertOk();
        $payload = $response->json();

        $this->assertSame('node', $payload['upload_mode']);
        $this->assertSame(self::NODE_URL, $payload['upload_url']);
        // 1.3.0: the browser never gets the site's key or an upload token, so there is no "apikey" in the config at all.
        $this->assertArrayNotHasKey('apikey', $payload);
        $this->assertStringNotContainsString('secret-upload18-key', $response->getContent());
        $this->assertNull($payload['server_chunk_url']);
        $this->assertSame(route('videos.upload18.status', [], false), $payload['status_url']);
        $this->assertSame(route('videos.upload18.pending', [], false), $payload['pending_url']);
        $this->assertFalse($payload['allow_server_fallback']);
        $this->assertTrue($payload['direct_only']);
        $this->assertNodeUrlMintedServerSide();
    }

    /**
     * With the server fallback explicitly enabled, a regular member still uploads directly with a signed storage-node URL
     * (not the provider key) and is also offered the server chunk route as the fallback.
     */
    public function test_regular_upload_config_offers_the_server_fallback_when_explicitly_enabled_never_the_provider_key(): void
    {
        config([
            'services.upload18.api_key' => 'secret-upload18-key',
            'services.upload18.api_url' => 'https://upload18.example/api',
            'services.upload18.default_cid' => '15',
            'services.upload18.default_mycid' => '0',
            'services.upload18.default_fid' => '18',
            'services.upload18.allow_server_fallback' => true,
            'site.allow_uploads' => true,
        ]);
        $this->fakeNodeMint();

        Sanctum::actingAs(User::factory()->create());

        $response = $this->getJson(route('videos.upload18.config'))->assertOk();
        $payload = $response->json();

        $this->assertSame('node', $payload['upload_mode']);
        $this->assertSame(self::NODE_URL, $payload['upload_url']);
        $this->assertArrayNotHasKey('apikey', $payload);
        $this->assertStringNotContainsString('secret-upload18-key', $response->getContent());
        $this->assertSame(route('videos.upload18.chunk', [], false), $payload['server_chunk_url']);
        $this->assertSame(route('videos.upload18.status', [], false), $payload['status_url']);
        $this->assertTrue($payload['allow_server_fallback']);
        $this->assertFalse($payload['direct_only']);
        $this->assertNodeUrlMintedServerSide();
    }

    public function test_admin_upload_config_keeps_direct_upload_when_server_fallback_is_disabled(): void
    {
        config([
            'services.upload18.api_key' => 'secret-upload18-key',
            'services.upload18.api_url' => 'https://upload18.example/api',
            'services.upload18.allow_server_fallback' => false,
            'site.allow_uploads' => true,
        ]);
        $this->fakeNodeMint();

        Sanctum::actingAs(User::factory()->create(['is_admin' => true]));

        $response = $this->getJson(route('videos.upload18.config'))->assertOk();
        $payload = $response->json();

        $this->assertSame('node', $payload['upload_mode']);
        $this->assertSame(self::NODE_URL, $payload['upload_url']);
        // 1.3.0: the browser gets a signed storage-node URL, never the site's key (no admin exception).
        $this->assertArrayNotHasKey('apikey', $payload);
        $this->assertStringNotContainsString('secret-upload18-key', $response->getContent());
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer secret-upload18-key'));
        $this->assertNull($payload['server_chunk_url']);
        $this->assertFalse($payload['allow_server_fallback']);
        $this->assertTrue($payload['direct_only']);
    }

    /** Upload18 answers the server's node mint; nothing else may leave the test (preventStrayRequests). */
    private function fakeNodeMint(): void
    {
        Http::fake([
            'upload18.example/api/directupload' => Http::response([
                'status' => 'success',
                'data' => ['upload_url' => self::NODE_URL, 'expires_at' => null],
            ]),
        ]);
    }

    /** The key stayed on the server: it went only in the Authorization header of the mint, never in its URL or body. */
    private function assertNodeUrlMintedServerSide(): void
    {
        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://upload18.example/api/directupload'
            && $request->hasHeader('Authorization', 'Bearer secret-upload18-key')
            && ! str_contains($request->url(), 'secret-upload18-key')
            && ! str_contains($request->body(), 'secret-upload18-key'));
    }
}
