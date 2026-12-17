<?php

namespace Tests\Feature;

use App\Enums\VideoStatus;
use App\Models\Video;
use App\Services\SeoService;
use App\Support\SeoSitemapCache;
use App\Support\Upload18\Upload18Playback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The public SEO endpoints: robots.txt, the sitemap index, the pages and video sitemaps and their stylesheet.
 *
 * AVDBCMS 1.3.0 (ADDENDUM A10, IMPORTERS-10): the player address the video sitemap (video:player_loc) and the watch page's
 * VideoObject (embedUrl) advertise is the site's own embed page, route('video.embed'): a stable address. Upload18's
 * playback address rotates between anonymous domains, so an advertised playback URL goes stale, and an imported video on
 * a domain the site has not learned yet has none at all; the embed page makes the current player when it is opened.
 */
class SeoEndpointTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('publicSeoEndpoints')]
    public function test_public_seo_endpoint_smoke(string $routeName): void
    {
        $this->get(route($routeName))->assertOk();
    }

    public function test_sitemap_index_uses_clean_video_sitemap_urls(): void
    {
        Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create();

        // 1.2.3 refresh (CLF-SEO-01): a member's upload is listed in the default language only (its page in every
        // language names the default-language page as its canonical), so no Vietnamese video sitemap exists for it
        $this->get(route('seo.sitemap'))
            ->assertOk()
            ->assertSee(url('/sitemap-pages-en.xml'), false)
            ->assertSee(url('/sitemap-pages-vi.xml'), false)
            ->assertSee(url('/sitemap-videos-en-1.xml'), false)
            ->assertDontSee(url('/sitemap-videos-vi-1.xml'), false)
            ->assertSee('<?xml-stylesheet type="text/xsl" href="' . url('/sitemap.xsl') . '"?>', false)
            ->assertDontSee('sitemap-videos.xml?from=', false);

        // an AVDBAPI import with a Vietnamese translation: its Vietnamese page is its own canonical, so that sitemap exists
        $import = Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create(['avdb_id' => 70001, 'slug' => 'vietnamese-sitemap-import']);
        $import->translations()->create(['locale' => 'vi', 'title' => 'Vietnamese sitemap import title']);
        SeoSitemapCache::clear();

        $this->get(route('seo.sitemap'))
            ->assertOk()
            ->assertSee(url('/sitemap-videos-vi-1.xml'), false)
            ->assertDontSee(url('/sitemap-videos-fr-1.xml'), false);
    }

    public function test_sitemap_stylesheet_endpoint_is_available(): void
    {
        $this->get(route('seo.sitemap.stylesheet'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->assertSee('<xsl:stylesheet', false)
            ->assertSee('Sitemap Index', false);
    }

    public function test_sitemap_video_limit_is_capped_for_large_video_metadata(): void
    {
        config(['site.sitemap_video_limit' => 10000]);

        $this->get(route('seo.sitemap'))
            ->assertOk();

        $controller = app(\App\Http\Controllers\SeoController::class);
        $method = new \ReflectionMethod($controller, 'sitemapLimit');
        $method->setAccessible(true);

        $this->assertSame(1000, $method->invoke($controller));
    }

    public function test_empty_video_sitemap_response_is_not_cacheable(): void
    {
        $response = $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'th', 'page' => 1]))
            ->assertOk()
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0')
            ->assertHeader('X-Sitemap-Empty', '1');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);
    }

    public function test_sitemap_index_does_not_cache_zero_locale_video_counts(): void
    {
        SeoSitemapCache::clear();

        $this->get(route('seo.sitemap'))
            ->assertOk()
            ->assertDontSee(url('/sitemap-videos-th-1.xml'), false);

        $video = Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create([
                'title' => 'Thai cache sitemap video',
                'slug' => 'thai-cache-sitemap-video',
                'avdb_id' => 700000,
            ]);

        $video->translations()->create([
            'locale' => 'th',
            'title' => 'Thai cache sitemap title',
            'description' => 'Thai cache sitemap description.',
        ]);

        $this->get(route('seo.sitemap'))
            ->assertOk()
            ->assertSee(url('/sitemap-videos-th-1.xml'), false);
    }

    public function test_pages_sitemap_lists_localized_alternates(): void
    {
        $response = $this->get(route('seo.sitemap.pages.locale', ['locale' => 'vi']))
            ->assertOk()
            ->assertSee('xmlns:xhtml="http://www.w3.org/1999/xhtml"', false)
            ->assertSee('<loc>' . url('/vi') . '</loc>', false)
            ->assertSee('hreflang="vi"', false)
            ->assertSee('hreflang="en"', false)
            ->assertSee('hreflang="x-default"', false)
            ->assertSee('href="' . url('/') . '"', false);

        $this->assertXml($response->getContent());
    }

    /**
     * An AVDBAPI video is listed in the languages its watch page is indexable in (App\Support\VideoLanguages: English, the
     * fallback language and the languages of its translations), with alternates to those pages only. Before 1.2.3 round 3
     * (R3-017) this test expected it in every language, also where its page answered 404; since the decision of 29 Oct
     * that page opens with "noindex", and the sitemaps still leave it out.
     */
    public function test_video_sitemap_lists_avdb_videos_in_the_languages_they_are_indexable_in(): void
    {
        $video = Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create([
                'title' => 'Localized AVDB sitemap video',
                'slug' => 'localized-avdb-sitemap-video',
                'description' => 'English sitemap description.',
                'avdb_id' => 12345,
                'embed_code' => 'localized-avdb-sitemap-video',
            ]);

        $video->translations()->create([
            'locale' => 'vi',
            'title' => 'Vietnamese sitemap title',
            'description' => 'Vietnamese sitemap description.',
        ]);

        $response = $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'vi', 'page' => 1]))
            ->assertOk()
            ->assertSee(url('/vi/video/localized-avdb-sitemap-video-' . $video->uuid), false)
            ->assertSee('Vietnamese sitemap title', false)
            ->assertSee('hreflang="en"', false)
            ->assertSee('hreflang="vi"', false)
            ->assertDontSee('hreflang="fr"', false);

        $this->assertXml($response->getContent());

        $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'en', 'page' => 1]))
            ->assertOk()
            ->assertSee(url('/video/localized-avdb-sitemap-video-' . $video->uuid), false);

        $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'fr', 'page' => 1]))
            ->assertOk()
            ->assertDontSee(url('/fr/video/localized-avdb-sitemap-video-' . $video->uuid), false);
    }

    public function test_locale_video_sitemap_paginates_after_locale_filtering(): void
    {
        config(['site.sitemap_video_limit' => 100]);

        // 1.2.3 round 3 (R3-017): an AVDBAPI video is in the Thai sitemap only with a Thai translation (its Thai page
        // answers 404 otherwise), so the 100 videos of the first page have one
        $first = Video::factory()
            ->count(100)
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->sequence(fn ($sequence) => [
                'avdb_id' => 500000 + $sequence->index,
                'title' => 'Thai page AVDB sitemap video ' . $sequence->index,
                'slug' => 'thai-page-avdb-sitemap-video-' . $sequence->index,
            ])
            ->create();

        foreach ($first as $index => $translated) {
            $translated->translations()->create(['locale' => 'th', 'title' => 'Thai sitemap title ' . $index]);
        }

        $video = Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create([
                'title' => 'Thai translated AVDB sitemap video',
                'slug' => 'thai-translated-avdb-sitemap-video',
                'description' => 'English sitemap description.',
                'avdb_id' => 600000,
                'embed_code' => 'thai-translated-avdb-sitemap-video',
            ]);

        $video->translations()->create([
            'locale' => 'th',
            'title' => 'Thai sitemap title',
            'description' => 'Thai sitemap description.',
        ]);

        // the same page of ids, no Thai translation: not in the Thai sitemap
        $englishOnly = Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create([
                'title' => 'English only AVDB sitemap video',
                'slug' => 'english-only-avdb-sitemap-video',
                'avdb_id' => 600001,
            ]);

        SeoSitemapCache::clear();

        $this->get(route('seo.sitemap'))
            ->assertOk()
            ->assertSee(url('/sitemap-videos-th-1.xml'), false)
            ->assertSee(url('/sitemap-videos-th-2.xml'), false);

        $pageOne = $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'th', 'page' => 1]))
            ->assertOk();

        $this->assertSame(100, substr_count($pageOne->getContent(), '<url>'));
        $this->assertXml($pageOne->getContent());

        $response = $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'th', 'page' => 2]))
            ->assertOk()
            ->assertSee(url('/th/video/thai-translated-avdb-sitemap-video-' . $video->uuid), false)
            ->assertDontSee('english-only-avdb-sitemap-video-' . $englishOnly->uuid, false);

        $this->assertSame(1, substr_count($response->getContent(), '<url>'));
        $this->assertXml($response->getContent());
    }

    public function test_the_video_sitemap_names_the_sites_own_embed_page_as_every_videos_player(): void
    {
        $videos = [
            'member upload' => $this->publicVideo(['embed_code' => null, 'file' => 'member-upload.mp4']),
            'Upload18 id' => $this->publicVideo(['embed_code' => 'u18-vid-1', 'file' => null]),
            'address on an old domain' => $this->publicVideo(['embed_code' => 'https://upload18.org/play/index/legacy-1', 'file' => null, 'avdb_id' => 71001]),
            'address on the playback domain' => $this->publicVideo(['embed_code' => 'https://playrandom.click/play/index/known-1', 'file' => null, 'avdb_id' => 71002]),
            'domain not learned yet' => $this->publicVideo(['embed_code' => 'https://newplay.example/play/index/new-1', 'file' => null, 'avdb_id' => 71003]),
        ];
        SeoSitemapCache::clear();

        $xml = (string) $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'en', 'page' => 1]))->assertOk()->getContent();
        $this->assertXml($xml);

        preg_match_all('#<video:player_loc allow_embed="yes">([^<]+)</video:player_loc>#', $xml, $players);
        $this->assertCount(count($videos), $players[1], 'one player address per listed video');

        foreach ($videos as $case => $video) {
            $this->assertContains(route('video.embed', $video), array_map('html_entity_decode', $players[1]), $case);
        }

        // never a playback address (it rotates) and never an old domain
        $this->assertStringNotContainsString('/play/index/', $xml);
        $this->assertStringNotContainsString('upload18.org', $xml);
        $this->assertStringNotContainsString('playrandom.click', $xml);

        // when Upload18 moves its playback domain, the sitemap says the same
        Upload18Playback::remember('https://nextplay.example/play/index/from-upload18');
        SeoSitemapCache::clear();
        $after = (string) $this->get(route('seo.sitemap.videos.locale.page', ['locale' => 'en', 'page' => 1]))->assertOk()->getContent();
        preg_match_all('#<video:player_loc allow_embed="yes">([^<]+)</video:player_loc>#', $after, $stillPlayers);
        $this->assertSame($players[1], $stillPlayers[1]);
    }

    public function test_the_watch_pages_video_object_names_the_sites_own_embed_page(): void
    {
        $video = $this->publicVideo(['embed_code' => 'u18-json-ld', 'file' => null]);

        $html = (string) $this->get(app(SeoService::class)->videoPath($video))->assertOk()->getContent();
        $schema = $this->videoObject($html);

        $this->assertSame(route('video.embed', $video), $schema['embedUrl'] ?? null);
        $this->assertStringNotContainsString('/play/index/', (string) json_encode($schema, JSON_UNESCAPED_SLASHES));
        // the page connects early to the host that plays it: Upload18's current playback domain, never an old one
        $this->assertStringContainsString('<link rel="preconnect" href="https://playrandom.click">', $html);
        $this->assertStringNotContainsString('<link rel="preconnect" href="https://upload18.org">', $html);

        // the same for a video on a domain the site has not learned yet (it has no player address at all)
        $unknown = $this->publicVideo(['embed_code' => 'https://newplay.example/play/index/new-2', 'file' => null, 'avdb_id' => 71004]);
        $this->assertNull($unknown->embed_url);
        $this->assertSame(route('video.embed', $unknown), app(SeoService::class)->videoSchema($unknown)['embedUrl']);
        $this->assertSame(route('video.embed', $unknown), app(SeoService::class)->videoPlayerUrl($unknown));
    }

    public static function publicSeoEndpoints(): array
    {
        return [
            'robots' => ['seo.robots'],
            'sitemap' => ['seo.sitemap'],
            'sitemap stylesheet' => ['seo.sitemap.stylesheet'],
            'pages sitemap' => ['seo.sitemap.pages'],
            'video sitemap' => ['seo.sitemap.videos'],
        ];
    }

    /** A public video of a new channel that the watch page can open (its address takes a real UUID). */
    private function publicVideo(array $attributes): Video
    {
        return Video::factory()
            ->forUser()
            ->withStatus(VideoStatus::PUBLIC)
            ->create(array_merge([
                'uuid' => (string) Str::uuid(),
                'title' => 'Player address video '.Str::random(6),
                'published_at' => now()->subDay(),
                'language' => null,
            ], $attributes));
    }

    /** @return array<string, mixed> the VideoObject of the page's JSON-LD */
    private function videoObject(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $scripts);

        foreach ($scripts[1] as $json) {
            $data = json_decode($json, true);

            foreach (is_array($data) ? [$data, ...($data['@graph'] ?? [])] : [] as $node) {
                if (is_array($node) && ($node['@type'] ?? null) === 'VideoObject') {
                    return $node;
                }
            }
        }

        $this->fail('the watch page has no VideoObject');
    }

    private function assertXml(string $content): void
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $document->loadXML($content);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $this->assertTrue($loaded);
    }
}
