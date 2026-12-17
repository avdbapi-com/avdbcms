<?php

namespace Tests\Feature;

use App\Enums\VideoStatus;
use App\Jobs\UploadToUpload18;
use App\Models\Upload18Claim;
use App\Models\User;
use App\Models\Video;
use App\Services\Upload18Service;
use App\Support\CronControl;
use App\Support\Upload18\PendingUploadFinisher;
use App\Support\Upload18\Upload18Error;
use App\Support\Upload18\Upload18Unavailable;
use App\Support\Upload18\UploadClaims;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Lane W2-B job & finisher coverage (adopted into the suite for 1.3.0): the crash-safe chunk merge and hand-off of
 * UploadToUpload18, the pending-upload finisher, the MEDIA-15 web-poll hold-back of createStatus, the server-fallback
 * chunk allowance, Video::fileUrl, the queue/schedule names, the metadata sync and the HLS repackage command. Upload18 is
 * a local fake; nothing leaves this machine.
 */
class Upload18UploadJobTest extends TestCase
{
    use RefreshDatabase;

    private object $fake;

    private User $member;

    private ?string $cronControlBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Cache::flush();
        config([
            'services.upload18.api_key' => 'site-key-for-tests-w2b',
            'services.upload18.api_url' => 'https://upload18.test/api',
        ]);

        $this->fake = new class extends Upload18Service
        {
            public array $sent = [];

            public ?\Throwable $throw = null;

            public array $answer = ['did' => '2000117099', 'vid' => null, 'marker' => 'avd0123456789abcdef', 'assembling' => false];

            public int $statusCalls = 0;

            /** @var array<string, \Throwable|array> */
            public array $statuses = [];

            public ?\Throwable $statusThrow = null;

            public ?\Throwable $listThrow = null;

            public array $list = [];

            public array $probes = [];

            public ?\App\Support\Upload18\Upload18Item $landed = null;

            public ?\Throwable $probeThrow = null;

            public function findByMarker(string $marker): ?\App\Support\Upload18\Upload18Item
            {
                $this->probes[] = $marker;

                if ($this->probeThrow !== null) {
                    throw $this->probeThrow;
                }

                return $this->landed;
            }

            public function uploadFile(string $path, string $sourceName, array $opts = []): array
            {
                $this->sent[] = ['content' => file_get_contents($path), 'name' => $sourceName, 'opts' => $opts];

                if ($this->throw !== null) {
                    throw $this->throw;
                }

                return $this->answer;
            }

            public function uploadStatus(string $did): array
            {
                $this->statusCalls++;

                if ($this->statusThrow !== null) {
                    throw $this->statusThrow;
                }

                $answer = $this->statuses[$did] ?? ['found' => false, 'ready' => false, 'failed' => false, 'did' => $did, 'vid' => '', 'play_url' => null, 'state' => 'unknown', 'pct' => null, 'eta_s' => null, 'zt' => '0', 'duration_seconds' => null, 'message' => null];

                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            public function listVideos(int $page = 1, int $perPage = 100): array
            {
                if ($this->listThrow !== null) {
                    throw $this->listThrow;
                }

                return ['data' => $this->list, 'has_more' => false, 'next_page' => null, 'total_page' => 1];
            }
        };

        $this->app->instance(Upload18Service::class, $this->fake);
        $this->member = User::factory()->create();

        $path = storage_path('framework/cron-control.json');
        $this->cronControlBefore = is_file($path) ? (string) file_get_contents($path) : null;
    }

    protected function tearDown(): void
    {
        $path = storage_path('framework/cron-control.json');

        if ($this->cronControlBefore === null) {
            @unlink($path);
        } else {
            file_put_contents($path, $this->cronControlBefore);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------- UploadToUpload18

    public function test_merge_upload_and_hand_off(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA', 'BBBBB', 'CCCCC']);

        $job = (new UploadToUpload18($folder, $video, 'MP4'))->withFakeQueueInteractions();
        $job->handle();

        $job->assertNotFailed();
        $job->assertNotReleased();
        $this->assertSame('AAAAABBBBBCCCCC', $this->fake->sent[0]['content']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{20}\.mp4$/', $this->fake->sent[0]['name']);

        $fresh = $video->fresh();
        $this->assertSame('2000117099', $fresh->upload18_vid);
        $this->assertNull($fresh->file);
        $this->assertNull($fresh->uploaded_at);
        $this->assertSame(VideoStatus::DRAFT, $fresh->status);
        $this->assertFalse(Storage::disk('local')->exists('chunks/'.$folder));
        $this->assertSame([], Storage::disk('local')->files('videos'));

        $claim = Upload18Claim::query()->where('did', '2000117099')->firstOrFail();
        $this->assertSame([Upload18Claim::PENDING, $video->id, $this->member->id, 15], [$claim->state, $claim->video_id, $claim->user_id, $claim->file_size]);
        $this->assertNotNull($claim->verified_at);
        $this->assertTrue(UploadClaims::isProcessing($fresh));
        $this->assertNotNull(UploadClaims::pendingFor($fresh));
    }

    public function test_a_stopped_merge_goes_on_where_it_stopped(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA', 'BBBBB', 'CCCCC']);
        $disk = Storage::disk('local');

        // Chunk 1 was appended, recorded and removed; then the attempt appended part of chunk 2 and stopped.
        $disk->delete('chunks/'.$folder.'/000001.part');
        $disk->put('videos/resume01.mp4', 'AAAAABB');
        $disk->put('chunks/'.$folder.'/merge.json', json_encode(['file' => 'resume01.mp4', 'chunk' => 1, 'bytes' => 5]));
        $video->forceFill(['file' => 'resume01.mp4'])->save();

        $job = (new UploadToUpload18($folder, $video->fresh(), 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $job->assertNotFailed();
        $this->assertSame('AAAAABBBBBCCCCC', $this->fake->sent[0]['content']);
        $this->assertSame('resume01.mp4', $this->fake->sent[0]['name']);
        $this->assertFalse($disk->exists('chunks/'.$folder));
    }

    public function test_a_recorded_chunk_not_yet_removed_is_not_merged_twice(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA', 'BBBBB', 'CCCCC']);
        $disk = Storage::disk('local');

        // The attempt recorded chunk 2 but stopped before removing it.
        $disk->delete('chunks/'.$folder.'/000001.part');
        $disk->put('videos/resume02.mp4', 'AAAAABBBBB');
        $disk->put('chunks/'.$folder.'/merge.json', json_encode(['file' => 'resume02.mp4', 'chunk' => 2, 'bytes' => 10]));
        $video->forceFill(['file' => 'resume02.mp4'])->save();

        $job = (new UploadToUpload18($folder, $video->fresh(), 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $this->assertSame('AAAAABBBBBCCCCC', $this->fake->sent[0]['content']);
    }

    public function test_a_stray_chunk_after_a_finished_merge_is_ignored(): void
    {
        [$video, $folder] = $this->draftWithChunks(['CCCCC'], 3);
        Storage::disk('local')->put('videos/done01.mp4', 'AAAAABBBBBCCCCC');
        $video->forceFill(['file' => 'done01.mp4', 'size' => 15])->save();

        $job = (new UploadToUpload18($folder, $video->fresh(), 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $job->assertNotFailed();
        $this->assertSame('AAAAABBBBBCCCCC', $this->fake->sent[0]['content']);
        $this->assertFalse(Storage::disk('local')->exists('chunks/'.$folder));
    }

    public function test_a_passing_upload18_problem_keeps_the_file_and_retries_from_it(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA', 'BBBBB', 'CCCCC']);
        $this->fake->throw = Upload18Unavailable::withError('busy', new Upload18Error(503, 'upload_server_unavailable', '', null, null, 120));

        $job = (new UploadToUpload18($folder, $video, 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $job->assertReleased(120);
        $job->assertNotFailed();
        $fresh = $video->fresh();
        $this->assertNull($fresh->upload18_vid);
        $this->assertSame(VideoStatus::DRAFT, $fresh->status);
        $this->assertNotNull($fresh->file);
        $this->assertSame('AAAAABBBBBCCCCC', Storage::disk('local')->get('videos/'.$fresh->file));
        $this->assertFalse(Storage::disk('local')->exists('chunks/'.$folder));

        // A key problem is retried too (the owner may fix it), with the attempt's own delay.
        $this->fake->throw = Upload18Unavailable::withError('key', new Upload18Error(403, 'ip_not_allowed', '', '203.0.113.9'));
        $second = (new UploadToUpload18($folder, $fresh, 'mp4'))->withFakeQueueInteractions();
        $second->job->attempts = 2;
        $second->handle();
        $second->assertReleased(300);

        // The next attempt sends the same merged file.
        $this->fake->throw = null;
        $third = (new UploadToUpload18($folder, $video->fresh(), 'mp4'))->withFakeQueueInteractions();
        $third->job->attempts = 3;
        $third->handle();

        $third->assertNotReleased();
        $this->assertSame('AAAAABBBBBCCCCC', $this->fake->sent[2]['content']);
        $this->assertSame('2000117099', $video->fresh()->upload18_vid);
        $this->assertSame([], Storage::disk('local')->files('videos'));

        // Every attempt used the same marker, and the later ones asked Upload18 first.
        $marker = $this->fake->sent[0]['opts']['marker'];
        $this->assertMatchesRegularExpression('/^avd[a-f0-9]{16}$/', $marker);
        $this->assertSame([$marker, $marker], [$this->fake->sent[1]['opts']['marker'], $this->fake->sent[2]['opts']['marker']]);
        $this->assertSame([$marker, $marker], $this->fake->probes);
    }

    public function test_a_later_attempt_hands_off_a_copy_that_arrived_after_all(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA', 'BBBBB']);
        $this->fake->landed = \App\Support\Upload18\Upload18Item::fromArray(['id' => '2000117777', 'vid' => '', 'zt' => 1]);

        $job = (new UploadToUpload18($folder, $video, 'mp4'))->withFakeQueueInteractions();
        $job->job->attempts = 2;
        $job->handle();

        $job->assertNotReleased();
        $job->assertNotFailed();
        $this->assertSame([], $this->fake->sent, 'the file is not sent again');
        $this->assertSame('2000117777', $video->fresh()->upload18_vid);
        $this->assertSame($video->id, Upload18Claim::query()->where('did', '2000117777')->value('video_id'));
        $this->assertFalse(Storage::disk('local')->exists('chunks/'.$folder));

        // Upload18 cannot be asked: the attempt waits instead of sending blindly.
        [$other, $otherFolder] = $this->draftWithChunks(['CCCCC']);
        $this->fake->probeThrow = Upload18Unavailable::withError('down', null);
        $blind = (new UploadToUpload18($otherFolder, $other, 'mp4'))->withFakeQueueInteractions();
        $blind->job->attempts = 3;
        $blind->handle();
        $blind->assertReleased(900);
        $this->assertSame([], $this->fake->sent);
    }

    public function test_the_last_attempt_and_a_permanent_answer_fail(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA']);
        $this->fake->throw = Upload18Unavailable::withError('down', null);

        $last = (new UploadToUpload18($folder, $video, 'mp4'))->withFakeQueueInteractions();
        $last->job->attempts = UploadToUpload18::ATTEMPTS;
        $last->handle();
        $last->assertFailed();
        $last->assertNotReleased();

        $this->fake->throw = Upload18Unavailable::withError('too large', new Upload18Error(413, 'storage_chunk_too_large'));
        $permanent = (new UploadToUpload18($folder, $video->fresh(), 'mp4'))->withFakeQueueInteractions();
        $permanent->handle();
        $permanent->assertFailed();
    }

    public function test_lost_upload_data_fails_at_once(): void
    {
        $video = $this->draft();
        $job = (new UploadToUpload18($this->member->id.'/'.hash('sha256', 'nothing'), $video, 'mp4'))->withFakeQueueInteractions();
        $job->handle();
        $job->assertFailed();
        $this->assertSame([], $this->fake->sent);

        // A gap in the chunks.
        [$gap, $folder] = $this->draftWithChunks(['AAAAA', 'BBBBB', 'CCCCC']);
        Storage::disk('local')->delete('chunks/'.$folder.'/000002.part');
        $gapJob = (new UploadToUpload18($folder, $gap, 'mp4'))->withFakeQueueInteractions();
        $gapJob->handle();
        $gapJob->assertFailed();
        $this->assertSame([], $this->fake->sent);
    }

    public function test_failed_marks_a_draft_failed_only_when_upload18_never_got_it(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA']);
        Storage::disk('local')->put('videos/kept.mp4', 'AAAAA');
        $video->forceFill(['file' => 'kept.mp4'])->save();

        (new UploadToUpload18($folder, $video->fresh(), 'mp4'))->failed(new RuntimeException('gave up'));

        $this->assertSame(VideoStatus::FAILED, $video->fresh()->status);
        $this->assertNull($video->fresh()->file);
        $this->assertFalse(Storage::disk('local')->exists('videos/kept.mp4'));
        $this->assertFalse(Storage::disk('local')->exists('chunks/'.$folder));

        $sent = $this->draft(['upload18_vid' => '2000117555']);
        (new UploadToUpload18('1/'.hash('sha256', 'x'), $sent, 'mp4'))->failed(new RuntimeException('late'));
        $this->assertSame(VideoStatus::DRAFT, $sent->fresh()->status);
    }

    public function test_a_retry_after_the_upload_only_finishes_the_hand_off(): void
    {
        $video = $this->draft(['upload18_vid' => '2000117100', 'file' => 'left.mp4', 'size' => 5, 'duration' => '12']);
        Storage::disk('local')->put('videos/left.mp4', 'AAAAA');

        $job = (new UploadToUpload18('1/'.hash('sha256', 'y'), $video, 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $job->assertNotReleased();
        $job->assertNotFailed();
        $this->assertSame([], $this->fake->sent, 'never a second upload');
        $this->assertNull($video->fresh()->file);
        $this->assertFalse(Storage::disk('local')->exists('videos/left.mp4'));
        $claim = Upload18Claim::query()->where('did', '2000117100')->firstOrFail();
        $this->assertSame([$video->id, 5], [$claim->video_id, $claim->file_size]);
        $this->assertEqualsWithDelta(12.0, $claim->file_duration, 0.01);
    }

    public function test_an_assembling_upload_is_handed_off_by_its_marker(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA']);
        $this->fake->answer = ['did' => null, 'vid' => null, 'marker' => 'avd00112233445566aa', 'assembling' => true];

        $job = (new UploadToUpload18($folder, $video, 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $this->assertSame('pending:avd00112233445566aa', $video->fresh()->upload18_vid);
        $claim = Upload18Claim::query()->where('did', 'pending:avd00112233445566aa')->firstOrFail();
        $this->assertSame('avd00112233445566aa', $claim->name_marker);
        $this->assertTrue($claim->isMarkerClaim());
    }

    public function test_a_deleted_draft_is_not_sent(): void
    {
        [$video, $folder] = $this->draftWithChunks(['AAAAA']);
        $video->delete();

        $job = (new UploadToUpload18($folder, Video::withTrashed()->findOrFail($video->id), 'mp4'))->withFakeQueueInteractions();
        $job->handle();

        $this->assertSame([], $this->fake->sent);
        $this->assertFalse(Storage::disk('local')->exists('chunks/'.$folder));
    }

    // ---------------------------------------------------------------- PendingUploadFinisher

    public function test_an_outage_lets_every_due_draft_wait_with_one_call(): void
    {
        $first = $this->draft(['upload18_vid' => '2000117201']);
        $second = $this->draft(['upload18_vid' => '2000117202']);
        UploadClaims::recordServerUpload($first, '2000117201', '', 100, null);
        UploadClaims::recordServerUpload($second, '2000117202', '', 100, null);
        $this->fake->statusThrow = Upload18Unavailable::withError('no answer', null);

        $stats = app(PendingUploadFinisher::class)->run(30);

        $this->assertTrue($stats['unavailable']);
        $this->assertSame(1, $this->fake->statusCalls, 'one Upload18 call for the whole pass');

        foreach (['2000117201', '2000117202'] as $did) {
            $claim = Upload18Claim::query()->where('did', $did)->firstOrFail();
            $this->assertSame([Upload18Claim::PENDING, 'unavailable', 0], [$claim->state, $claim->error, (int) $claim->attempts]);
            $this->assertTrue($claim->next_check_at->isFuture());
        }

        $this->assertFalse(PendingUploadFinisher::due());
    }

    public function test_a_fault_of_the_site_on_one_draft_does_not_stop_the_others(): void
    {
        $first = $this->draft(['upload18_vid' => '2000117301']);
        $second = $this->draft(['upload18_vid' => '2000117302']);
        UploadClaims::recordServerUpload($first, '2000117301', '', 100, null);
        UploadClaims::recordServerUpload($second, '2000117302', '', 100, null);
        $this->fake->statuses['2000117301'] = new RuntimeException('bug');
        $this->fake->statuses['2000117302'] = ['found' => true, 'ready' => true, 'failed' => false, 'did' => '2000117302', 'vid' => 'vid302', 'play_url' => null, 'state' => 'ready', 'pct' => null, 'eta_s' => null, 'zt' => '2', 'duration_seconds' => 30, 'message' => null];

        $stats = app(PendingUploadFinisher::class)->run(30);

        $this->assertSame(1, $stats['finished']);
        $this->assertSame('unavailable', Upload18Claim::query()->where('did', '2000117301')->value('error'));
        $this->assertTrue(Upload18Claim::query()->where('did', '2000117301')->firstOrFail()->next_check_at->isFuture());
        $this->assertSame('vid302', $second->fresh()->embed_code);
    }

    // ---------------------------------------------------------------- createStatus (MEDIA-15)

    public function test_web_polls_hold_back_while_upload18_fails_or_another_check_runs(): void
    {
        $a = $this->draft(['upload18_vid' => '2000117401']);
        $b = $this->draft(['upload18_vid' => '2000117402']);
        UploadClaims::recordServerUpload($a, '2000117401', '', 100, null);
        UploadClaims::recordServerUpload($b, '2000117402', '', 100, null);
        $this->fake->statusThrow = Upload18Unavailable::withError('no answer', null);

        $this->actingAs($this->member)->getJson(route('videos.create-status', ['video' => $a->id]))->assertOk()->assertJsonPath('upload18_pending', true);
        $this->assertSame(1, $this->fake->statusCalls);
        $this->assertSame('unavailable', Upload18Claim::query()->where('did', '2000117401')->value('error'));

        // Draft b is due, but Upload18 just failed a web poll: no call.
        $this->actingAs($this->member)->getJson(route('videos.create-status', ['video' => $b->id]))->assertOk();
        $this->assertSame(1, $this->fake->statusCalls);

        // And the upload window's status answers at once too.
        $this->actingAs($this->member)->getJson(route('videos.upload18.status', ['did' => '2000117402']))->assertStatus(502);
        $this->assertSame(1, $this->fake->statusCalls);

        // Upload18 back, but another web request is checking a draft: still no call; then one.
        $this->travel(31)->seconds();
        $this->fake->statusThrow = null;
        $lock = Cache::lock('upload18:web-draft-check', 30);
        $this->assertTrue($lock->get());
        $this->actingAs($this->member)->getJson(route('videos.create-status', ['video' => $b->id]))->assertOk();
        $this->assertSame(1, $this->fake->statusCalls);
        $lock->release();

        $this->actingAs($this->member)->getJson(route('videos.create-status', ['video' => $b->id]))->assertOk();
        $this->assertSame(2, $this->fake->statusCalls);

        // The lease: right after, the same draft is not due.
        $this->actingAs($this->member)->getJson(route('videos.create-status', ['video' => $b->id]))->assertOk();
        $this->assertSame(2, $this->fake->statusCalls);
    }

    // ---------------------------------------------------------------- RouteServiceProvider (MEDIA-8)

    public function test_server_fallback_pieces_have_their_own_allowance(): void
    {
        config(['site.upload_rate_limit' => 10, 'services.upload18.allow_server_fallback' => true]);
        $video = $this->draft();

        for ($i = 1; $i <= 25; $i++) {
            $status = $this->actingAs($this->member)->postJson(route('videos.upload18.chunk'), ['resumableIdentifier' => 'file-one', 'resumableChunkNumber' => $i])->status();
            $this->assertNotSame(429, $status, "piece {$i}");
        }

        // The member's upload actions are untouched by the pieces.
        $this->actingAs($this->member)->getJson(route('videos.create-status', ['video' => $video->id]))->assertOk();
    }

    // ---------------------------------------------------------------- Video::fileUrl (MEDIA-5)

    public function test_file_url_is_null_without_a_local_file(): void
    {
        $this->assertNull($this->draft(['file' => null, 'embed_code' => null])->file_url);
        $this->assertNull($this->draft(['file' => '', 'embed_code' => null])->file_url);
        $this->assertNull($this->draft(['file' => 'x.mp4', 'embed_code' => 'abc123'])->file_url);
        $this->assertIsString($this->draft(['file' => 'x.mp4', 'embed_code' => null])->file_url);
    }

    // ---------------------------------------------------------------- Kernel (MEDIA-7, IMPORTERS-16)

    public function test_the_schedule_names_the_worker_queues_and_expires_the_import_locks(): void
    {
        config(['queue.default' => 'database']);
        $legacy = 'queue:work --stop-when-empty --max-time=50 --max-jobs=250 --tries=3';
        CronControl::pause($legacy);

        $events = collect($this->app->make(ConsoleKernel::class)->resolveConsoleSchedule()->events());
        /** @var Event $worker */
        $worker = $events->first(fn (Event $event): bool => str_contains((string) $event->command, 'queue:work'));
        $this->assertNotNull($worker);
        $this->assertStringContainsString('--queue=uploads,thumbnails,default --stop-when-empty --max-time=50 --max-jobs=250 --tries=3', (string) $worker->command);

        foreach (['avdb:schedules:run', 'xvid:schedules:run'] as $name) {
            $event = $events->first(fn (Event $event): bool => str_contains((string) $event->command, $name));
            $this->assertTrue($event->withoutOverlapping);
            $this->assertSame(35, $event->expiresAt, $name);
        }

        // The admin's pause of the 1.2.3 worker line still holds and moves to the new line.
        $this->assertFalse($worker->filtersPass($this->app));
        $this->assertFalse(CronControl::isPaused($legacy));
        // The key Tools > Scheduled tasks computes: schedule:list writes "php artisan <line>", CronControl::key() strips it.
        $line = 'queue:work --queue=uploads,thumbnails,default --stop-when-empty --max-time=50 --max-jobs=250 --tries=3';
        $this->assertTrue(CronControl::isPaused($line));
        $this->assertSame($line, CronControl::key('php artisan '.$line));

        // Resumed from the page: it runs again.
        CronControl::resume($line);
        $this->assertTrue($worker->filtersPass($this->app));
    }

    // ---------------------------------------------------------------- SyncUpload18Metadata (MEDIA-16, IMPORTERS-18)

    public function test_metadata_sync_reads_only_the_sites_own_videos(): void
    {
        $own = $this->draft(['embed_code' => 'vid501', 'upload18_vid' => '2000117501', 'duration' => null, 'uploaded_at' => now()]);
        $import = $this->draft(['embed_code' => 'vid502', 'avdb_id' => 'avdb-502', 'duration' => null, 'uploaded_at' => now()]);
        $this->fake->list = [
            ['id' => '2000117501', 'vid' => 'vid501', 'zt' => 2, 'duration_seconds' => 61],
            ['id' => '2000117502', 'vid' => 'vid502', 'zt' => 2, 'duration_seconds' => 62],
        ];

        $this->assertSame(0, Artisan::call('videos:sync-upload18-metadata'));
        $this->assertSame(61, (int) $own->fresh()->getRawOriginal('duration'));
        $this->assertNull($import->fresh()->getRawOriginal('duration'));

        $this->draft(['embed_code' => 'vid503', 'upload18_vid' => '2000117503', 'duration' => null, 'uploaded_at' => now()]);
        $this->fake->listThrow = Upload18Unavailable::withError('down', null);
        $this->assertSame(1, Artisan::call('videos:sync-upload18-metadata'));
    }

    // ---------------------------------------------------------------- RepackageVideoHls (MEDIA-18)

    public function test_repackage_finds_a_local_file_by_uuid_and_by_id(): void
    {
        $video = $this->draft(['file' => 'r.mp4']);
        Storage::disk('local')->put('videos/r.mp4', 'not really a video');

        Artisan::call('video:repackage-hls', ['target' => (string) $video->uuid, '--dry-run' => true]);
        $this->assertStringContainsString('Resolved local file', Artisan::output());

        Artisan::call('video:repackage-hls', ['target' => (string) $video->id, '--dry-run' => true]);
        $this->assertStringContainsString('Resolved local file', Artisan::output());

        $this->assertSame(1, Artisan::call('video:repackage-hls', ['target' => 'no-such-thing', '--dry-run' => true]));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0: Video, 1: string} */
    private function draftWithChunks(array $pieces, int $first = 1): array
    {
        $size = strlen(implode('', $pieces));
        $video = $this->draft(['size' => $first === 1 ? $size : 15]);
        $folder = $this->member->id.'/'.hash('sha256', 'ident-'.$video->id);

        foreach (array_values($pieces) as $index => $piece) {
            Storage::disk('local')->put('chunks/'.$folder.'/'.str_pad((string) ($first + $index), 6, '0', STR_PAD_LEFT).'.part', $piece);
        }

        return [$video->fresh(), $folder];
    }

    private function draft(array $attributes = []): Video
    {
        return Video::factory()->for($this->member, 'user')->create(array_merge([
            'status' => VideoStatus::DRAFT->value,
            'embed_code' => null,
            'upload18_vid' => null,
            'file' => null,
            'uploaded_at' => null,
            'published_at' => null,
            'size' => 15,
            'original_file_name' => 'holiday.mp4',
        ], $attributes));
    }
}
