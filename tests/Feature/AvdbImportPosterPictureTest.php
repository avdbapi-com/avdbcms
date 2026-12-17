<?php

namespace Tests\Feature;

use App\Console\Commands\ImportAvdbVideos;
use App\Models\Thumbnail;
use App\Models\User;
use App\Models\Video;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Security plan S20, part 3: an AVDB import in download mode stores the provider's poster as the video's thumbnail only
 * when it is a real picture; an HTML or script body (a hostile provider, or someone on the network path) is not stored.
 *
 * AVDBCMS 1.3.0 (SECURITY-7): a poster address comes from the import feed, so it is fetched only from a public internet
 * address (App\Support\OutboundUrl: every address its host resolves to must be public, redirects too), with TLS
 * verification on and a bounded body. An address on this machine, a private network or a cloud metadata service, or a
 * host that resolves to nothing, is never asked for, and the remote poster address is used instead. The posters here
 * sit on a literal public IPv4 address, so the check needs no DNS answer and the test no network (every request is
 * answered by the HTTP fake).
 */
class AvdbImportPosterPictureTest extends TestCase
{
    use RefreshDatabase;

    /** A public internet address (example.com's long-standing one); no request leaves the test. */
    private const POSTER_HOST = '93.184.216.34';

    public function test_only_a_real_poster_picture_is_stored(): void
    {
        Storage::fake('local');
        $jpeg = $this->jpeg();

        Http::preventStrayRequests();
        Http::fake([
            self::POSTER_HOST.'/html.jpg' => Http::response("\xFF\xD8<!DOCTYPE html><script>alert(1)</script>", 200, ['Content-Type' => 'image/jpeg']),
            self::POSTER_HOST.'/real.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $video = Video::factory()->for(User::factory())->create();

        $this->download($video, 'https://'.self::POSTER_HOST.'/html.jpg');
        $this->assertSame(0, Thumbnail::query()->where('video_id', $video->id)->count(), 'an HTML body named .jpg is no picture');

        $this->download($video, 'https://'.self::POSTER_HOST.'/real.jpg');
        $thumbnail = Thumbnail::query()->where('video_id', $video->id)->firstOrFail();
        $this->assertSame($jpeg, Storage::disk('local')->get(Video::THUMBNAIL_FOLDER.'/'.$thumbnail->file));

        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://'.self::POSTER_HOST.'/real.jpg'
            && str_contains(implode(',', $request->header('Accept')), 'image/'));
    }

    public function test_a_poster_that_is_not_on_a_public_internet_address_is_never_fetched(): void
    {
        Storage::fake('local');
        $jpeg = $this->jpeg();

        // any address that were asked would answer a real picture, so a fetch would show as a stored thumbnail
        Http::fake(['*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);

        $video = Video::factory()->for(User::factory())->create();

        foreach ([
            'http://127.0.0.1/poster.jpg',
            'http://127.0.0.1:6379/poster.jpg',
            'http://localhost/poster.jpg',
            'http://169.254.169.254/latest/meta-data/poster.jpg',
            'http://10.0.0.5/poster.jpg',
            'http://192.168.1.20/poster.jpg',
            'http://100.64.0.1/poster.jpg',
            'http://[::1]/poster.jpg',
            'http://[::ffff:10.0.0.5]/poster.jpg',
            'https://192.0.2.10/poster.jpg',
            'https://posters.invalid/poster.jpg',
            'ftp://'.self::POSTER_HOST.'/poster.jpg',
            'file:///etc/passwd',
            '//'.self::POSTER_HOST.'/poster.jpg',
        ] as $posterUrl) {
            $this->download($video, $posterUrl);
            $this->assertSame(0, Thumbnail::query()->where('video_id', $video->id)->count(), $posterUrl.' is not stored');
        }

        Http::assertNothingSent();
    }

    private function download(Video $video, string $posterUrl): void
    {
        (new ReflectionMethod(ImportAvdbVideos::class, 'downloadThumbnail'))
            ->invoke(app(ImportAvdbVideos::class), $video, ['poster_url' => $posterUrl]);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(32, 18);
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }
}
