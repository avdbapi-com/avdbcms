<?php

namespace Tests\Unit\Upload18;

use App\Models\Setting;
use App\Support\Upload18\Upload18Hosts;
use App\Support\Upload18\Upload18Playback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * AVDBCMS 1.3.0: App\Support\Upload18\Upload18Playback builds the one address that plays an Upload18 video, at the moment
 * the page is made: https://<playback domain>/play/index/<id>. The playback domain is the owner's choice, else the one
 * the site last saw in Upload18's own answers (remember(): API play_url answers and Upload18's public feed), else
 * playrandom.click. A saved Upload18 play address on any domain Upload18 used for playing plays the same id on the current
 * domain; another provider's player (helvid.com, 321watch.workers.dev) plays as it is; anything else plays nothing, as in
 * 1.2.3, so an embed code can never put an arbitrary page in the frame.
 */
class Upload18PlaybackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_the_playback_domain_is_the_owners_choice_else_the_one_seen_else_playrandom_click(): void
    {
        $this->assertSame(Upload18Hosts::DEFAULT_PLAY_HOST, Upload18Playback::host());
        $this->assertSame('playrandom.click', Upload18Playback::host());
        $this->assertFalse(Upload18Playback::isOverridden());

        $this->setUploads(Upload18Playback::SETTING_HOST, 'seen.example');
        $this->assertSame('seen.example', Upload18Playback::host());
        $this->assertFalse(Upload18Playback::isOverridden());

        // the owner's choice wins, typed as an address or a bare host
        $this->setUploads(Upload18Playback::SETTING_OVERRIDE, 'https://Mine.Example/play/index/x');
        $this->assertSame('mine.example', Upload18Playback::host());
        $this->assertTrue(Upload18Playback::isOverridden());

        // a choice that is no playback domain (upload18.to refuses to be framed, an IP address) is not used
        foreach (['upload18.to', 'https://upload18.org/', '127.0.0.1', 'not a host'] as $invalid) {
            $this->setUploads(Upload18Playback::SETTING_OVERRIDE, $invalid);
            $this->assertSame('seen.example', Upload18Playback::host(), $invalid);
            $this->assertFalse(Upload18Playback::isOverridden(), $invalid);
        }

        // nor a seen value that is not one
        $this->setUploads(Upload18Playback::SETTING_OVERRIDE, '');
        $this->setUploads(Upload18Playback::SETTING_HOST, 'www.upload18.to');
        $this->assertSame('playrandom.click', Upload18Playback::host());
    }

    public function test_a_bare_id_plays_on_the_current_playback_domain(): void
    {
        $this->assertSame('https://playrandom.click/play/index/hoks-243', Upload18Playback::embedUrlForId('hoks-243'));
        $this->assertSame('https://playrandom.click/play/index/hoks-243', Upload18Playback::embedUrl('hoks-243'));
        $this->assertSame('https://playrandom.click/play/index/hoks-243', Upload18Playback::embedUrl("  hoks-243 \n"));
        $this->assertSame('https://playrandom.click/play/index/xvidapi-12345', Upload18Playback::embedUrl('xvidapi-12345'));

        // every video follows when Upload18 moves its playback domain
        $this->assertTrue(Upload18Playback::remember('https://newplay.example/play/index/anything'));
        $this->assertSame('https://newplay.example/play/index/hoks-243', Upload18Playback::embedUrl('hoks-243'));
    }

    public function test_a_saved_play_address_on_any_domain_upload18_played_on_plays_the_same_id_on_the_current_one(): void
    {
        // 1.2.x saved full addresses on upload18.org (and its other domains); imports carried the playback domain
        foreach ([
            'https://upload18.org/play/index/abc123',
            'https://www.upload18.net/play/index/abc123?autoplay=1',
            'HTTPS://upload18.com/play/index/abc123/',
            'https://upload18.to/play/index/abc123',
            'https://playrandom.click/play/index/abc123',
        ] as $saved) {
            $this->assertSame('https://playrandom.click/play/index/abc123', Upload18Playback::embedUrl($saved), $saved);
            $this->assertSame('abc123', Upload18Playback::idFromEmbedCode($saved), $saved);
        }

        // a domain the site saw earlier stays recognised after Upload18 moved on
        Upload18Playback::remember('https://oldplay.example/play/index/one');
        Upload18Playback::remember('https://newplay.example/play/index/two');
        $this->assertSame('newplay.example', Upload18Playback::host());
        $this->assertSame('https://newplay.example/play/index/z9', Upload18Playback::embedUrl('https://oldplay.example/play/index/z9'));
        $this->assertSame('https://newplay.example/play/index/z9', Upload18Playback::embedUrl('https://playrandom.click/play/index/z9'), 'a known domain');
        $this->assertSame('z9', Upload18Playback::idFromEmbedCode('https://oldplay.example/play/index/z9'));
    }

    public function test_another_providers_player_plays_as_it_is_and_anything_else_plays_nothing(): void
    {
        $this->assertSame('https://helvid.com/e/xyz', Upload18Playback::embedUrl('https://helvid.com/e/xyz'));
        $this->assertSame('https://player.321watch.workers.dev/v/1', Upload18Playback::embedUrl('https://player.321watch.workers.dev/v/1'));
        $this->assertNull(Upload18Playback::idFromEmbedCode('https://helvid.com/e/xyz'), 'not an Upload18 video');

        // an old Upload18 address that is not a play address (an imported stream link) is read as it is, as 1.2.3 did
        $this->assertSame('https://upload18.cc/stream/abc.m3u8', Upload18Playback::embedUrl('https://upload18.cc/stream/abc.m3u8'));

        foreach ([
            null,
            '',
            '   ',
            'https://unknownplay.example/play/index/abc',
            'https://evil.example/frame',
            'https://upload18.org.evil.example/play/index/abc',
            'https://evilhelvid.com/e/xyz',
            'javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            '//evil.example/play/index/abc',
            '<iframe src="https://playrandom.click/play/index/abc"></iframe>',
            'abc def',
            'ftp://upload18.org/play/index/abc',
        ] as $embedCode) {
            $this->assertNull(Upload18Playback::embedUrl($embedCode), var_export($embedCode, true));
        }

        $this->assertNull(Upload18Playback::idFromEmbedCode('https://unknownplay.example/play/index/abc'));
        $this->assertNull(Upload18Playback::idFromEmbedCode(''));
        $this->assertNull(Upload18Playback::idFromEmbedCode(null));
        $this->assertSame('abc', Upload18Playback::idFromEmbedCode(' abc '));

        // a domain plays only once Upload18 itself named it
        Upload18Playback::remember('https://unknownplay.example/play/index/from-upload18');
        $this->assertSame('https://unknownplay.example/play/index/abc', Upload18Playback::embedUrl('https://unknownplay.example/play/index/abc'));
    }

    public function test_the_playback_domain_of_a_feed_is_the_one_most_of_its_play_addresses_use(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<rss version="5.1"><list page="1" pagecount="40" pagesize="5" recordcount="200">
<video><id>101</id><name><![CDATA[First]]></name><play_url><![CDATA[https://NewPlay.Example/play/index/aaa]]></play_url></video>
<video><id>102</id><name><![CDATA[Second]]></name><play_url><![CDATA[https://newplay.example/play/index/bbb]]></play_url></video>
<video><id>103</id><name><![CDATA[Third]]></name><play_url><![CDATA[https://otherplay.example/play/index/ccc]]></play_url></video>
<video><id>104</id><name><![CDATA[Fourth]]></name><pic><![CDATA[https://upload18.cc/poster/104.jpg]]></pic></video>
</list></rss>
XML;
        $this->assertSame('newplay.example', Upload18Playback::playHostFromFeed($xml));

        // JSON as PHP's json_encode writes it (escaped slashes)
        $json = json_encode(['status' => 'success', 'list' => [
            ['vid' => 'a1', 'play_url' => 'https://otherplay.example/play/index/a1'],
            ['vid' => 'a2', 'play_url' => 'https://newplay.example/play/index/a2'],
            ['vid' => 'a3', 'play_url' => 'https://newplay.example/play/index/a3'],
        ]]);
        $this->assertStringContainsString('https:\/\/newplay.example', (string) $json);
        $this->assertSame('newplay.example', Upload18Playback::playHostFromFeed((string) $json));
        $this->assertSame('newplay.example', Upload18Playback::playHostFromFeed(json_encode(['play_url' => 'https://newplay.example/play/index/one'], JSON_UNESCAPED_SLASHES)));

        // upload18.to (and its old domains) is never the playback domain, however often it appears; nor an IP address
        $this->assertSame('playrandom.click', Upload18Playback::playHostFromFeed(
            'https://upload18.to/play/index/x https://upload18.to/play/index/y https://upload18.org/play/index/z '
            .'http://127.0.0.1/play/index/w https://playrandom.click/play/index/v'
        ));

        foreach (['', 'no addresses at all', '{"status":"success","list":[]}', 'https://upload18.to/play/index/x', 'http://10.0.0.1/play/index/y', 'https://newplay.example/watch/abc'] as $body) {
            $this->assertNull(Upload18Playback::playHostFromFeed($body), $body);
        }
    }

    public function test_remember_writes_only_when_the_playback_domain_changed(): void
    {
        $writes = $this->countSettingWrites();

        // not a play address of a playback domain: nothing is written
        foreach ([null, '', 'https://newplay.example/watch/abc', 'https://upload18.to/play/index/abc', 'https://upload18.org/play/index/abc', 'http://127.0.0.1/play/index/abc', 'newplay.example/play/index/abc'] as $playUrl) {
            $this->assertFalse(Upload18Playback::remember($playUrl), var_export($playUrl, true));
        }
        $this->assertSame(0, $writes(), 'no write for an address that teaches nothing');
        $this->assertSame([], Upload18Playback::seenHosts());

        // a new domain: written, and it is now the site's playback domain
        $this->assertTrue(Upload18Playback::remember('https://newplay.example/play/index/abc'));
        $this->assertGreaterThan(0, $writes());
        $this->assertSame('newplay.example', Upload18Playback::host());
        $this->assertSame(['newplay.example'], Upload18Playback::seenHosts());
        $this->assertSame('newplay.example', Setting::query()->where('key', Upload18Playback::SETTING_HOST)->value('value'));
        $this->assertSame('uploads', Setting::query()->where('key', Upload18Playback::SETTING_HOST)->value('group'));

        // the same domain again (every API answer carries it): nothing is written
        $before = $writes();
        $this->assertFalse(Upload18Playback::remember('https://newplay.example/play/index/def'));
        $this->assertFalse(Upload18Playback::remember('https://NEWPLAY.EXAMPLE/play/index/ghi'));
        $this->assertSame($before, $writes(), 'an unchanged domain is not written again');

        // Upload18 moves on: the newest first, the earlier one stays recognised
        $this->assertTrue(Upload18Playback::remember('https://nextplay.example/play/index/abc'));
        $this->assertSame('nextplay.example', Upload18Playback::host());
        $this->assertSame(['nextplay.example', 'newplay.example'], Upload18Playback::seenHosts());

        // the current domain seen again while the seen list names another first: the list is brought in order, the
        // domain itself does not change
        $this->setUploads(Upload18Playback::SETTING_SEEN, json_encode(['newplay.example', 'nextplay.example']));
        $this->assertFalse(Upload18Playback::remember('https://nextplay.example/play/index/abc'));
        $this->assertSame(['nextplay.example', 'newplay.example'], Upload18Playback::seenHosts());
    }

    public function test_remember_logs_a_change_of_playback_domain_and_keeps_at_most_twelve_seen(): void
    {
        Log::spy();

        Upload18Playback::remember('https://first.example/play/index/a');
        Upload18Playback::remember('https://second.example/play/index/a');

        Log::shouldHaveReceived('info')->withArgs(fn ($message): bool => is_string($message)
            && str_contains($message, 'from first.example to second.example'))->once();

        foreach (range(1, Upload18Playback::MAX_SEEN + 3) as $number) {
            Upload18Playback::remember('https://play'.$number.'.example/play/index/a');
        }

        $seen = Upload18Playback::seenHosts();
        $this->assertCount(Upload18Playback::MAX_SEEN, $seen);
        $this->assertSame('play'.(Upload18Playback::MAX_SEEN + 3).'.example', $seen[0], 'the newest first');
        $this->assertNotContains('first.example', $seen, 'the oldest drop out');
    }

    public function test_the_owners_choice_stays_while_upload18s_domain_is_still_noted(): void
    {
        $this->setUploads(Upload18Playback::SETTING_OVERRIDE, 'mine.example');

        $this->assertTrue(Upload18Playback::remember('https://newplay.example/play/index/a'));

        $this->assertSame('mine.example', Upload18Playback::host());
        $this->assertSame('https://mine.example/play/index/a1', Upload18Playback::embedUrl('a1'));
        $this->assertSame(['newplay.example'], Upload18Playback::seenHosts());
        $this->assertSame('https://mine.example/play/index/a1', Upload18Playback::embedUrl('https://newplay.example/play/index/a1'));
    }

    public function test_the_seen_list_reads_only_playback_domains(): void
    {
        foreach (['not json', '"newplay.example"', '{"a":1', '42', '', 'null'] as $raw) {
            $this->setUploads(Upload18Playback::SETTING_SEEN, $raw);
            $this->assertSame([], Upload18Playback::seenHosts(), $raw);
        }

        $this->setUploads(Upload18Playback::SETTING_SEEN, json_encode(['upload18.to', 'Good.Example', 'good.example', '127.0.0.1', 5, null, 'https://other.example/play/index/x', ['x']]));
        $this->assertSame(['good.example', 'other.example'], Upload18Playback::seenHosts());

        $many = array_map(fn (int $number): string => 'host'.$number.'.example', range(1, 20));
        $this->setUploads(Upload18Playback::SETTING_SEEN, json_encode($many));
        $this->assertSame(array_slice($many, 0, Upload18Playback::MAX_SEEN), Upload18Playback::seenHosts());
    }

    public function test_the_frame_hosts_are_the_current_domain_first_then_the_seen_and_known_ones_once_each(): void
    {
        $this->assertSame(['playrandom.click'], Upload18Playback::frameHosts());

        Upload18Playback::remember('https://oldplay.example/play/index/a');
        Upload18Playback::remember('https://newplay.example/play/index/a');
        $this->assertSame(['newplay.example', 'oldplay.example', 'playrandom.click'], Upload18Playback::frameHosts());

        Upload18Playback::remember('https://playrandom.click/play/index/a');
        $this->assertSame(['playrandom.click', 'newplay.example', 'oldplay.example'], Upload18Playback::frameHosts(), 'no duplicates');

        $this->setUploads(Upload18Playback::SETTING_OVERRIDE, 'mine.example');
        $this->assertSame(['mine.example', 'playrandom.click', 'newplay.example', 'oldplay.example'], Upload18Playback::frameHosts());

        foreach (Upload18Playback::frameHosts() as $host) {
            $this->assertFalse(Upload18Hosts::isUpload18Host($host), $host.' (upload18.to refuses to be framed)');
        }
    }

    public function test_the_public_feed_check_learns_the_domain_without_a_key_at_most_once_per_ten_minutes(): void
    {
        $feed = '<rss><list><video><play_url>https://feedplay.example/play/index/a</play_url></video>'
            .'<video><play_url>https://feedplay.example/play/index/b</play_url></video></list></rss>';
        Http::fake(['upload18.to/api/index*' => Http::response($feed, 200, ['Content-Type' => 'application/xml'])]);

        $this->assertSame('feedplay.example', Upload18Playback::refreshFromPublicFeed());
        $this->assertSame('feedplay.example', Upload18Playback::host());
        $this->assertContains('feedplay.example', Upload18Playback::seenHosts());

        Http::assertSentCount(1);
        // the public feed needs no key, so none is sent: no key in the address, no key header (PSR header names are
        // compared without regard to case)
        Http::assertSent(function (HttpRequest $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $psr = $request->toPsrRequest();

            return str_starts_with($request->url(), Upload18Hosts::PUBLIC_FEED.'?')
                && $request->method() === 'GET'
                && array_keys($query) === ['per_page']
                && ! $psr->hasHeader('Authorization')
                && ! $psr->hasHeader('X-API-Key');
        });

        // asked again within FEED_CHECK_SECONDS: no request
        $this->assertNull(Upload18Playback::refreshFromPublicFeed());
        Http::assertSentCount(1);

        // the scheduler's forced check asks again
        $this->assertSame('feedplay.example', Upload18Playback::refreshFromPublicFeed(10, true));
        Http::assertSentCount(2);
    }

    public function test_a_feed_that_fails_or_names_no_domain_changes_nothing(): void
    {
        Http::fake(['upload18.to/api/index*' => Http::sequence()
            ->push('busy', 503)
            ->push('{"status":"success","list":[]}', 200)
            ->push('<rss><list><video><play_url>https://upload18.to/play/index/a</play_url></video></list></rss>', 200)
            ->pushFailedConnection()]);

        foreach (['HTTP 503', 'no play address', 'only upload18.to', 'no connection'] as $case) {
            $this->assertNull(Upload18Playback::refreshFromPublicFeed(5, true), $case);
            $this->assertSame('playrandom.click', Upload18Playback::host(), $case);
            $this->assertSame([], Upload18Playback::seenHosts(), $case);
        }

        Http::assertSentCount(4);
    }

    private function setUploads(string $key, ?string $value): void
    {
        Setting::set($key, (string) $value, Upload18Playback::GROUP);
    }

    /** @return \Closure(): int the number of writes (inserts and updates) to the settings table since this call */
    private function countSettingWrites(): \Closure
    {
        $count = 0;

        DB::listen(function ($query) use (&$count): void {
            if (preg_match('/^\s*(insert\s+(or\s+\w+\s+)?into|update)\s+"?settings"?/i', (string) $query->sql) === 1) {
                $count++;
            }
        });

        return function () use (&$count): int {
            return $count;
        };
    }
}
