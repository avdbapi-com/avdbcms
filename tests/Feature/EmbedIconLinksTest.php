<?php

namespace Tests\Feature;

use App\Enums\VideoStatus;
use App\Models\Video;
use App\Support\Upload18\Upload18Playback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The embed pages (R1B-023, owner-approved change of their icon links only): every page another site can frame - the
 * player of a public video, and the private, banned, missing and "embedding disabled" pages - links the site's own
 * icons, the ones the main layout links (the owner's "Browser tab icon", else /icons/favicon.ico, and
 * /icons/apple-touch-icon.png). They linked three files under /images/icons/ that no release has, so every embed page
 * opened on its own asked for icons that answer 404.
 *
 * AVDBCMS 1.3.0: every embed page opens with <!DOCTYPE html> (the public player rendered in quirks mode), the public
 * player's icon-only buttons (Play, Close) have names for screen readers and hide their icons, its share links carry the
 * watch address encoded, and its frame shows only Upload18's current player address (an embed code on any other host
 * frames nothing, as in 1.2.3).
 */
class EmbedIconLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['site.allow_embedding' => true, 'site.favicon_url' => '']);
    }

    /** @return array<string, array{0: string}> */
    public static function embedPages(): array
    {
        return [
            'public video' => ['public'],
            'unlisted video' => ['unlisted'],
            'private video' => ['private'],
            'banned video' => ['banned'],
            'missing video' => ['missing'],
            'embedding turned off' => ['disabled'],
        ];
    }

    #[DataProvider('embedPages')]
    public function test_every_icon_an_embed_page_links_is_a_file_of_the_site(string $page): void
    {
        $html = $this->embedPage($page);
        $icons = self::iconLinks($html);

        $this->assertSame(['icon', 'apple-touch-icon'], array_column($icons, 'rel'), $page.': the main layout\'s two icon links, nothing else');
        $this->assertStringNotContainsString('/images/icons/', $html, $page.': no link to the missing /images/icons/ files');

        foreach ($icons as $icon) {
            $path = (string) parse_url($icon['href'], PHP_URL_PATH);
            $this->assertFileExists(public_path(ltrim($path, '/')), $page.': '.$icon['rel'].' '.$icon['href']);
        }

        $this->assertSame([url('/icons/favicon.ico'), url('/icons/apple-touch-icon.png')], array_column($icons, 'href'));
    }

    public function test_the_owners_browser_tab_icon_is_the_icon_of_the_embed_pages_too(): void
    {
        config(['site.favicon_url' => '/uploads/brand/tab-icon.png']);

        foreach (['public', 'private', 'missing'] as $page) {
            $icons = self::iconLinks($this->embedPage($page));
            $this->assertSame([url('/uploads/brand/tab-icon.png'), url('/icons/apple-touch-icon.png')], array_column($icons, 'href'), $page);
        }

        // an icon on another host (a CDN) is linked as it is, as the main layout does
        config(['site.favicon_url' => 'https://cdn.example.test/tab.png']);
        $this->assertSame('https://cdn.example.test/tab.png', self::iconLinks($this->embedPage('public'))[0]['href']);
    }

    #[DataProvider('embedPages')]
    public function test_every_embed_page_opens_in_standards_mode(string $page): void
    {
        $html = $this->embedPage($page);

        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($html), $page.': the doctype comes first');
        $this->assertSame(1, substr_count(strtolower($html), '<!doctype'), $page.': once');
        $this->assertMatchesRegularExpression('/<html lang="[a-z]{2}(-[A-Za-z]+)?" dir="(ltr|rtl)"/', $html, $page);
    }

    public function test_the_players_icon_only_buttons_have_names_and_its_share_links_carry_the_address_encoded(): void
    {
        $video = Video::factory()->forUser()->withStatus(VideoStatus::PUBLIC)->create(['title' => 'Sunset & drive #2']);
        $html = (string) $this->get('/video/'.$video->uuid.'/embed')->assertOk()->getContent();
        $xpath = self::xpath($html);

        foreach (['Play' => 'fa-play-circle', 'Close' => 'fa-xmark'] as $name => $icon) {
            $buttons = $xpath->query('//button[@aria-label="'.$name.'"]');
            $this->assertSame(1, $buttons->length, $name.': one button named for screen readers');
            $glyph = $xpath->query('.//i[contains(@class, "'.$icon.'")]', $buttons->item(0))->item(0);
            $this->assertNotNull($glyph, $name.': its icon');
            $this->assertSame('true', $glyph->getAttribute('aria-hidden'), $name.': the icon is hidden from screen readers');
        }

        // no button is left without a name: a text or an aria-label
        foreach ($xpath->query('//button') as $button) {
            $this->assertTrue(trim($button->textContent) !== '' || trim($button->getAttribute('aria-label')) !== '', 'a button without a name: '.$html);
        }

        // the share overlay names the watch address; each share link carries it (and the title) percent-encoded, so an
        // address with a query or a title with "&" or "#" cannot cut the link short
        $watch = $xpath->query('//a[contains(@class, "fs-5")]')->item(0);
        $this->assertNotNull($watch);
        $route = $watch->getAttribute('href');
        $this->assertSame($route, trim($watch->textContent));
        $this->assertStringContainsString('/video/', $route);

        $shares = array_map(fn (\DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('//a[@target="_blank"]')));
        $this->assertContains('https://www.facebook.com/share.php?u='.rawurlencode($route), $shares);
        $this->assertContains('https://api.whatsapp.com/send/?text='.rawurlencode($route).'&type=custom_url&app_absent=0', $shares);
        $this->assertContains('https://twitter.com/share?text='.rawurlencode('Sunset & drive #2').'&url='.rawurlencode($route), $shares);
    }

    public function test_the_public_player_frames_only_upload18s_current_player_address(): void
    {
        $frame = fn (string $embedCode): ?string => $this->frameSource(
            Video::factory()->forUser()->withStatus(VideoStatus::PUBLIC)->create(['embed_code' => $embedCode, 'file' => null])
        );

        $this->assertSame('https://playrandom.click/play/index/hoks-243', $frame('hoks-243'), 'an Upload18 id');
        $this->assertSame('https://playrandom.click/play/index/old-1', $frame('https://upload18.org/play/index/old-1'), 'a 1.2.x address on an old domain');
        $this->assertSame('https://helvid.com/e/abc', $frame('https://helvid.com/e/abc'), 'another provider\'s player as it is');

        // an embed code on any other host never puts that page in the frame
        foreach (['https://evil.example/play/index/x', 'https://evil.example/frame', 'javascript:alert(1)'] as $embedCode) {
            $this->assertSame('', (string) $frame($embedCode), $embedCode);
        }

        // when Upload18 moves its playback domain, the frame follows
        Upload18Playback::remember('https://newplay.example/play/index/from-upload18');
        $this->assertSame('https://newplay.example/play/index/hoks-243', $frame('hoks-243'));
    }

    /** The src of the public embed page's frame (null when the page has no frame). */
    private function frameSource(Video $video): ?string
    {
        $html = (string) $this->get('/video/'.$video->uuid.'/embed')->assertOk()->getContent();
        $iframe = self::xpath($html)->query('//iframe')->item(0);

        return $iframe?->getAttribute('src');
    }

    private static function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);

        return new \DOMXPath($document);
    }

    /** The HTML of an embed page of the given kind. */
    private function embedPage(string $page): string
    {
        if ($page === 'disabled') {
            config(['site.allow_embedding' => false]);
        }

        $uuid = match ($page) {
            'missing' => '00000000-0000-4000-8000-000000000000',
            default => Video::factory()->forUser()->withStatus(match ($page) {
                'private' => VideoStatus::PRIVATE,
                'banned' => VideoStatus::BANNED,
                'unlisted' => VideoStatus::UNLISTED,
                default => VideoStatus::PUBLIC,
            })->create()->uuid,
        };

        $html = (string) $this->get('/video/'.$uuid.'/embed')->assertOk()->getContent();
        $expected = match ($page) {
            'private' => 'This video is private',
            'banned' => 'This video was banned',
            'missing' => 'This video has been deleted or does not exist.',
            'disabled' => 'Embedding is currently disabled',
            default => 'avd-embed-shell',
        };
        $this->assertStringContainsString($expected, $html, $page);

        return $html;
    }

    /** @return list<array{rel: string, href: string}> every icon link of the page's head, in order */
    private static function iconLinks(string $html): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $icons = [];

        foreach ($document->getElementsByTagName('link') as $link) {
            $rel = strtolower(trim((string) $link->getAttribute('rel')));

            if (in_array('icon', preg_split('/\s+/', $rel) ?: [], true) || $rel === 'apple-touch-icon') {
                $icons[] = ['rel' => $rel, 'href' => (string) $link->getAttribute('href')];
            }
        }

        return $icons;
    }
}
