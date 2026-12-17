<?php

namespace Tests\Unit\Upload18;

use App\Support\Upload18\Upload18Hosts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AVDBCMS 1.3.0: App\Support\Upload18\Upload18Hosts is the one place that knows Upload18's addresses. Upload18 lives on
 * upload18.to (API v2.2 at https://upload18.to/api); its old domains upload18.org, .net, .com and .cc are only recognised
 * in data saved before 1.3.0 so it can be rewritten; videos play on an anonymous playback domain (playrandom.click in
 * December 2026); helvid.com and 321watch.workers.dev are other providers' players shown as they are.
 *
 * Every check here is pure (no application, no network): a saved API base becomes upload18.to unless it is an owner's own
 * proxy, a host matches a domain only as itself or a real subdomain (never a look-alike), a play address yields its id
 * only on a host Upload18 plays on, and a playback domain is never an IP address or one of Upload18's own domains (they
 * refuse to be framed).
 */
class Upload18HostsTest extends TestCase
{
    public function test_the_addresses_of_upload18_since_1_3_0(): void
    {
        $this->assertSame('upload18.to', Upload18Hosts::API_HOST);
        $this->assertSame('https://upload18.to/api', Upload18Hosts::API_URL);
        $this->assertSame('https://upload18.to', Upload18Hosts::SITE_URL);
        $this->assertSame('https://upload18.to/info/api', Upload18Hosts::KEYS_PAGE);
        $this->assertSame('https://upload18.to/api/index', Upload18Hosts::PUBLIC_FEED);
        $this->assertSame('playrandom.click', Upload18Hosts::DEFAULT_PLAY_HOST);
        $this->assertSame(['upload18.org', 'upload18.net', 'upload18.com', 'upload18.cc'], Upload18Hosts::LEGACY_HOSTS);
        $this->assertContains(Upload18Hosts::DEFAULT_PLAY_HOST, Upload18Hosts::KNOWN_PLAY_HOSTS);
        $this->assertSame(['helvid.com', '321watch.workers.dev'], Upload18Hosts::PASSTHROUGH_HOSTS);

        // every address the site itself writes is on upload18.to, never on an old domain
        foreach ([Upload18Hosts::API_URL, Upload18Hosts::SITE_URL, Upload18Hosts::KEYS_PAGE, Upload18Hosts::PUBLIC_FEED] as $address) {
            $this->assertSame('upload18.to', Upload18Hosts::hostOf($address), $address);
            $this->assertFalse(Upload18Hosts::isLegacyUrl($address), $address);
        }

        // the playback domains are not Upload18's own domains (those refuse to be framed) and not another provider
        foreach (Upload18Hosts::KNOWN_PLAY_HOSTS as $playHost) {
            $this->assertTrue(Upload18Hosts::isValidPlayHost($playHost), $playHost);
            $this->assertFalse(Upload18Hosts::matchesAny($playHost, Upload18Hosts::PASSTHROUGH_HOSTS), $playHost);
        }
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function apiBases(): array
    {
        return [
            'nothing saved' => [null, Upload18Hosts::API_URL],
            'an empty value' => ['', Upload18Hosts::API_URL],
            'blanks only' => ["  \t ", Upload18Hosts::API_URL],
            'not a string' => [123, Upload18Hosts::API_URL],
            'an array' => [['https://proxy.example.com/api'], Upload18Hosts::API_URL],
            'the 1.2.x default' => ['https://upload18.org/api', Upload18Hosts::API_URL],
            'an old domain with a slash' => ['https://upload18.net/api/', Upload18Hosts::API_URL],
            'an old domain with www and another path' => ['http://www.upload18.com/whatever/v2', Upload18Hosts::API_URL],
            'the old poster domain' => ['https://upload18.cc', Upload18Hosts::API_URL],
            'upload18.to itself' => ['https://upload18.to/api/', Upload18Hosts::API_URL],
            'a subdomain of upload18.to' => ['https://sv.upload18.to/api', Upload18Hosts::API_URL],
            'upper case and a trailing dot' => ['HTTPS://UPLOAD18.ORG./API', Upload18Hosts::API_URL],
            'no http address at all' => ['upload18.org/api', Upload18Hosts::API_URL],
            'another scheme' => ['ftp://proxy.example.com/api', Upload18Hosts::API_URL],
            'an owner\'s proxy' => ['https://proxy.example.com/upload18/api/', 'https://proxy.example.com/upload18/api'],
            'a local test server' => ['http://127.0.0.1:8080/api', 'http://127.0.0.1:8080/api'],
            'a look-alike is not upload18.to' => ['https://upload18.to.evil.example/api/', 'https://upload18.to.evil.example/api'],
            'a name ending in upload18.org is not upload18.org' => ['https://notupload18.org/api', 'https://notupload18.org/api'],
        ];
    }

    #[DataProvider('apiBases')]
    public function test_a_saved_api_base_becomes_upload18_to_unless_it_is_the_owners_own(mixed $saved, string $expected): void
    {
        $this->assertSame($expected, Upload18Hosts::normalizeApiUrl($saved));
    }

    public function test_upload18_hosts_and_old_hosts_are_recognised_with_their_subdomains_only(): void
    {
        foreach (['upload18.to', 'UPLOAD18.TO', 'www.upload18.to', 'upload18.org', 'www.upload18.org', 'sv.upload18.net', 'upload18.com.', 'cdn.upload18.cc'] as $host) {
            $this->assertTrue(Upload18Hosts::isUpload18Host($host), $host);
        }

        foreach (['playrandom.click', 'helvid.com', 'upload18.to.evil.example', 'notupload18.to', 'upload18-org.example', 'upload18.io', 'upload18', ''] as $host) {
            $this->assertFalse(Upload18Hosts::isUpload18Host($host), $host);
        }

        foreach (['upload18.org', 'upload18.net', 'upload18.com', 'upload18.cc', 'www.upload18.org', 'Img.Upload18.CC'] as $host) {
            $this->assertTrue(Upload18Hosts::isLegacyHost($host), $host);
        }

        foreach (['upload18.to', 'www.upload18.to', 'playrandom.click', 'upload18.org.evil.example', ''] as $host) {
            $this->assertFalse(Upload18Hosts::isLegacyHost($host), $host);
        }
    }

    public function test_an_address_on_an_old_domain_is_a_legacy_address(): void
    {
        $this->assertTrue(Upload18Hosts::isLegacyUrl('https://upload18.org/play/index/abc'));
        $this->assertTrue(Upload18Hosts::isLegacyUrl('http://img.upload18.cc/poster.jpg'));
        $this->assertTrue(Upload18Hosts::isLegacyUrl('  https://upload18.net/api  '));

        $this->assertFalse(Upload18Hosts::isLegacyUrl('https://upload18.to/api'));
        $this->assertFalse(Upload18Hosts::isLegacyUrl('https://playrandom.click/play/index/abc'));
        $this->assertFalse(Upload18Hosts::isLegacyUrl(null));
        $this->assertFalse(Upload18Hosts::isLegacyUrl(''));
        $this->assertFalse(Upload18Hosts::isLegacyUrl('upload18.org/play/index/abc'), 'no scheme: not an address');
        $this->assertFalse(Upload18Hosts::isLegacyUrl('ftp://upload18.org/play/index/abc'), 'not http(s)');
    }

    public function test_the_host_of_an_address_is_lower_case_without_a_trailing_dot_and_http_only(): void
    {
        $this->assertSame('upload18.to', Upload18Hosts::hostOf('https://Upload18.TO/api'));
        $this->assertSame('upload18.to', Upload18Hosts::hostOf('HTTPS://Upload18.TO./api'));
        $this->assertSame('playrandom.click', Upload18Hosts::hostOf('https://playrandom.click./play/index/x'));
        $this->assertSame('127.0.0.1', Upload18Hosts::hostOf('http://127.0.0.1:8080/x'));
        $this->assertSame('a.example', Upload18Hosts::hostOf('  https://a.example/x  '));

        foreach ([null, '', 'not an address', 'upload18.to/api', '//upload18.to/api', 'ftp://upload18.to/x', 'javascript:alert(1)', 'data:text/html,<b>x</b>', 'mailto:owner@upload18.to'] as $value) {
            $this->assertSame('', Upload18Hosts::hostOf($value), var_export($value, true));
        }
    }

    public function test_a_host_matches_a_domain_as_itself_or_a_real_subdomain(): void
    {
        $this->assertTrue(Upload18Hosts::matchesHost('upload18.to', 'upload18.to'));
        $this->assertTrue(Upload18Hosts::matchesHost('a.b.upload18.to', 'upload18.to'));
        $this->assertTrue(Upload18Hosts::matchesHost('Upload18.TO.', 'upload18.to.'));
        $this->assertTrue(Upload18Hosts::matchesHost('player.321watch.workers.dev', '321watch.workers.dev'));

        $this->assertFalse(Upload18Hosts::matchesHost('xupload18.to', 'upload18.to'), 'a longer name is not a subdomain');
        $this->assertFalse(Upload18Hosts::matchesHost('upload18.to.evil.example', 'upload18.to'));
        $this->assertFalse(Upload18Hosts::matchesHost('upload18.to', 'www.upload18.to'), 'a parent is not a subdomain');
        $this->assertFalse(Upload18Hosts::matchesHost('', 'upload18.to'));
        $this->assertFalse(Upload18Hosts::matchesHost('upload18.to', ''));
        $this->assertFalse(Upload18Hosts::matchesHost('.', '.'));

        $this->assertTrue(Upload18Hosts::matchesAny('helvid.com', Upload18Hosts::PASSTHROUGH_HOSTS));
        $this->assertTrue(Upload18Hosts::matchesAny('cdn.helvid.com', [null, 42, '', 'helvid.com']), 'entries that are not names are skipped');
        $this->assertTrue(Upload18Hosts::matchesAny('b.example', (static function (): \Generator {
            yield 'a.example';
            yield 'b.example';
        })()), 'any iterable');
        $this->assertFalse(Upload18Hosts::matchesAny('helvid.com', []));
        $this->assertFalse(Upload18Hosts::matchesAny('evilhelvid.com', Upload18Hosts::PASSTHROUGH_HOSTS));
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    public static function playAddresses(): array
    {
        return [
            'an old domain' => ['https://upload18.org/play/index/abc-123', 'abc-123'],
            'an old domain with www' => ['https://www.upload18.net/play/index/a_b', 'a_b'],
            'upload18.to' => ['https://upload18.to/play/index/xvidapi-12345', 'xvidapi-12345'],
            'the known playback domain' => ['https://playrandom.click/play/index/hoks-243', 'hoks-243'],
            'a trailing slash' => ['https://playrandom.click/play/index/hoks-243/', 'hoks-243'],
            'a query and a fragment' => ['https://playrandom.click/play/index/hoks-243?autoplay=1#t=5', 'hoks-243'],
            'http and upper-case host' => ['http://PlayRandom.Click/play/index/Up-1', 'Up-1'],
            'a percent-encoded valid id' => ['https://playrandom.click/play/index/abc%2D1', 'abc-1'],
            'the longest id' => ['https://playrandom.click/play/index/'.str_repeat('a', 160), str_repeat('a', 160)],
            'an id one character too long' => ['https://playrandom.click/play/index/'.str_repeat('a', 161), null],
            'an unknown host' => ['https://newplay.example/play/index/abc', null],
            'a look-alike of an old domain' => ['https://upload18.org.evil.example/play/index/abc', null],
            'a look-alike of the playback domain' => ['https://evilplayrandom.click/play/index/abc', null],
            'another provider' => ['https://helvid.com/play/index/abc', null],
            'not a play path' => ['https://playrandom.click/embed/abc', null],
            'a play path without an id' => ['https://playrandom.click/play/index/', null],
            'a deeper path' => ['https://playrandom.click/play/index/a/b', null],
            'a play path further down' => ['https://playrandom.click/x/play/index/abc', null],
            'a space in the id' => ['https://playrandom.click/play/index/a%20b', null],
            'dots in the id' => ['https://playrandom.click/play/index/%2e%2e', null],
            'a slash in the id' => ['https://playrandom.click/play/index/a%2Fb', null],
            'not http' => ['ftp://upload18.org/play/index/abc', null],
            'a script address' => ['javascript:alert(1)//https://upload18.org/play/index/abc', null],
            'no scheme' => ['upload18.org/play/index/abc', null],
            'longer than 2048 characters' => ['https://playrandom.click/play/index/abc?pad='.str_repeat('x', 2048), null],
            'empty' => ['', null],
            'nothing' => [null, null],
        ];
    }

    #[DataProvider('playAddresses')]
    public function test_a_play_address_yields_its_id_only_on_a_host_upload18_plays_on(?string $url, ?string $id): void
    {
        $this->assertSame($id, Upload18Hosts::playIdFromUrl($url));
    }

    public function test_a_playback_domain_the_site_has_seen_is_recognised_too(): void
    {
        $this->assertNull(Upload18Hosts::playIdFromUrl('https://newplay.example/play/index/abc'));
        $this->assertSame('abc', Upload18Hosts::playIdFromUrl('https://newplay.example/play/index/abc', ['newplay.example']));
        $this->assertSame('abc', Upload18Hosts::playIdFromUrl('https://cdn.newplay.example/play/index/abc', ['newplay.example']), 'its subdomains too');
        $this->assertSame('abc', Upload18Hosts::playIdFromUrl('https://newplay.example/play/index/abc', new \ArrayIterator(['other.example', 'newplay.example'])));

        // entries that are not host names add nothing
        $this->assertNull(Upload18Hosts::playIdFromUrl('https://newplay.example/play/index/abc', [null, '', 7, ['newplay.example']]));
        // a seen domain never makes another host's look-alike a play host
        $this->assertNull(Upload18Hosts::playIdFromUrl('https://newplay.example.evil.example/play/index/abc', ['newplay.example']));
    }

    public function test_an_upload18_id_is_letters_digits_hyphens_and_underscores_up_to_160(): void
    {
        foreach (['hoks-243', 'xvidapi-12345', 'A_b-9', '7', str_repeat('a', 160)] as $id) {
            $this->assertTrue(Upload18Hosts::isValidId($id), $id);
        }

        foreach (['', ' ', ' abc', 'a b', 'a/b', 'a.b', 'a?b', 'a#b', 'ü', str_repeat('a', 161), null, 123, 1.5, true, ['abc']] as $id) {
            $this->assertFalse(Upload18Hosts::isValidId($id), var_export($id, true));
        }
    }

    /**
     * The id pattern has to match the whole value. With "$" and no D modifier, PCRE lets "$" match before a final line
     * break, so "abc\n" passes as an id, and a play address whose id ends in %0A yields "abc\n": an import feed's link is
     * then stored as the embed code "abc\n" (ADDENDUM A3 stores recognised ids), an Upload18 answer's did with a line
     * break passes Upload18Service's check. Upload18 ids never carry a line break.
     */
    public function test_an_id_or_a_play_address_never_carries_a_trailing_line_break(): void
    {
        $this->assertFalse(Upload18Hosts::isValidId("abc\n"), 'an id is the whole value: no trailing line break');
        $this->assertNull(Upload18Hosts::playIdFromUrl('https://playrandom.click/play/index/abc%0A'), 'a play address whose id ends in a line break');
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function playHosts(): array
    {
        return [
            'the known playback domain' => ['playrandom.click', true],
            'upper case' => ['PlayRandom.Click', true],
            'a trailing dot' => ['playrandom.click.', true],
            'blanks around it' => ["  newplay.example \n", true],
            'hyphens and digits' => ['a-b1.example.org', true],
            'a punycode name' => ['xn--bcher-kva.example', true],
            'a top-level domain with a digit inside' => ['example.c1', true],
            'empty' => ['', false],
            'no dot' => ['localhost', false],
            'an IPv4 address' => ['127.0.0.1', false],
            'a public IPv4 address' => ['93.184.216.34', false],
            'an IPv6 address' => ['::1', false],
            'upload18.to refuses to be framed' => ['upload18.to', false],
            'nor its subdomains' => ['www.upload18.to', false],
            'an old domain' => ['upload18.org', false],
            'an old domain\'s subdomain' => ['sv.upload18.net', false],
            'an underscore' => ['bad_host.example', false],
            'a leading hyphen' => ['-bad.example', false],
            'a trailing hyphen in a label' => ['bad-.example', false],
            'a numeric top-level domain' => ['example.123', false],
            'a one-letter top-level domain' => ['a.b', false],
            'an empty label' => ['a..b.example', false],
            'a port' => ['playrandom.click:8443', false],
            'a path' => ['playrandom.click/play', false],
            'a non-ASCII name' => ['éxample.com', false],
            // four labels of the 63 characters a label may have, and a top-level domain: 263 characters in all
            'longer than 253 characters' => [str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63).'.example', false],
            'the same labels within 253 characters' => [str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.example', true],
            'not a string' => [42, false],
            'nothing' => [null, false],
        ];
    }

    #[DataProvider('playHosts')]
    public function test_a_playback_domain_is_a_plain_host_name_that_is_not_upload18s_own(mixed $host, bool $valid): void
    {
        $this->assertSame($valid, Upload18Hosts::isValidPlayHost($host));
    }

    public function test_an_owners_typed_playback_domain_is_reduced_to_the_bare_host(): void
    {
        $this->assertSame('playrandom.click', Upload18Hosts::cleanPlayHost('https://PlayRandom.Click/play/index/x'));
        $this->assertSame('new.example', Upload18Hosts::cleanPlayHost(' https://NEW.example/play/index/a '));
        $this->assertSame('playrandom.click', Upload18Hosts::cleanPlayHost('playrandom.click/play/index/x'));
        $this->assertSame('playrandom.click', Upload18Hosts::cleanPlayHost('playrandom.click?from=owner'));
        $this->assertSame('playrandom.click', Upload18Hosts::cleanPlayHost('playrandom.click#top'));
        $this->assertSame('playrandom.click', Upload18Hosts::cleanPlayHost('PlayRandom.Click'));
        $this->assertSame('newplay.example', Upload18Hosts::cleanPlayHost('  newplay.example.  '));

        foreach (['upload18.to', 'https://upload18.org/play/index/x', 'www.upload18.to/', 'http://127.0.0.1/', '127.0.0.1', 'playrandom.click:8443', 'ftp://playrandom.click/', 'not a host', '', '   ', null, 7, ['playrandom.click']] as $value) {
            $this->assertNull(Upload18Hosts::cleanPlayHost($value), var_export($value, true));
        }
    }
}
