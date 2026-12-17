<?php

namespace Tests\Unit;

use App\Console\Commands\ImportAvdbVideos;
use App\Console\Commands\ImportXvidVideos;
use App\Enums\VideoStatus;
use App\Http\Controllers\Admin\AvdbImportController;
use App\Models\AvdbImportRun;
use App\Models\User;
use App\Models\Video;
use App\Models\XvidImportRun;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * A running import stops at its next cancellation checkpoint (the command's shouldCancel(), asked between items and
 * pages) once its run asks for it: the run row was deleted, or cancel_requested is set by Stop, Force stop or Clean All.
 *
 * AVDBCMS 1.3.0 (IMPORTERS-6): XVIDAPI's Force stop and Clean All only set the run's status to "cancelled", while its
 * importer reads cancel_requested; the import went on creating videos and then wrote "finished" over the cancelled
 * status. Both importers' Force stop and Clean All now set cancel_requested, and so does the XVIDAPI progress check that
 * marks a silent run failed. (IMPORTERS-7) Clean All AVDB deletes in id batches, so a site with more imported videos
 * than one query may name (65,535 placeholders on MySQL) is cleaned instead of failing after the runs were stopped.
 */
class AvdbImportCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_cancels_when_tracking_run_was_deleted(): void
    {
        $run = AvdbImportRun::query()->create([
            'status' => 'running',
            'settings' => [],
            'started_at' => now(),
        ]);

        $command = new ImportAvdbVideos;
        $reflection = new ReflectionClass($command);
        $property = $reflection->getProperty('run');
        $property->setAccessible(true);
        $property->setValue($command, $run);

        $run->delete();

        $method = $reflection->getMethod('shouldCancel');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($command));
    }

    public function test_force_stop_makes_a_running_avdb_import_stop_at_its_next_checkpoint(): void
    {
        $admin = User::factory()->admin()->create();
        $running = AvdbImportRun::query()->create(['status' => 'running', 'settings' => [], 'started_at' => now()]);
        $finished = AvdbImportRun::query()->create(['status' => 'completed', 'settings' => [], 'started_at' => now()->subHour(), 'finished_at' => now()->subMinutes(50)]);
        $command = $this->commandFor(new ImportAvdbVideos, $running);
        $this->assertFalse($this->shouldCancel($command), 'running on');

        $this->actingAs($admin)->postJson(route('admin.avdb-import.force-stop'))
            ->assertOk()
            ->assertJson(['success' => true, 'cancelled_runs' => 1]);

        $this->assertTrue($this->shouldCancel($command), 'the importer stops at its next checkpoint');
        $this->assertSame(['cancelled', true], [$running->fresh()->status, $running->fresh()->cancel_requested]);
        $this->assertSame(['completed', false], [$finished->fresh()->status, $finished->fresh()->cancel_requested], 'a finished run is left as it is');
    }

    public function test_clean_all_avdb_makes_a_running_avdb_import_stop_too(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $running = AvdbImportRun::query()->create(['status' => 'running', 'settings' => [], 'started_at' => now()]);
        $command = $this->commandFor(new ImportAvdbVideos, $running);

        $this->actingAs($admin)->postJson(route('admin.avdb-import.clean'))->assertOk()->assertJson(['success' => true]);

        $this->assertTrue($this->shouldCancel($command));
        $this->assertSame(['cancelled', true], [$running->fresh()->status, $running->fresh()->cancel_requested]);
    }

    public function test_xvid_force_stop_clean_all_and_the_inactivity_check_make_a_running_xvid_import_stop(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();

        // Force stop
        $running = XvidImportRun::query()->create(['status' => 'running', 'settings' => [], 'started_at' => now()]);
        $finished = XvidImportRun::query()->create(['status' => 'finished', 'settings' => [], 'started_at' => now()->subHour(), 'finished_at' => now()->subMinutes(50)]);
        $command = $this->commandFor(new ImportXvidVideos, $running);
        $this->assertFalse($this->shouldCancel($command));

        $this->actingAs($admin)->postJson(route('admin.xvid-import.force-stop'))->assertOk()->assertJson(['success' => true]);

        $this->assertTrue($this->shouldCancel($command), 'the importer reads cancel_requested, not the status');
        $this->assertSame(['cancelled', true], [$running->fresh()->status, $running->fresh()->cancel_requested]);
        $this->assertSame(['finished', false], [$finished->fresh()->status, $finished->fresh()->cancel_requested], 'a finished run is left as it is');

        // Clean All XVIDAPI, a queued run and a running one
        $queued = XvidImportRun::query()->create(['status' => 'queued', 'settings' => []]);
        $starting = XvidImportRun::query()->create(['status' => 'starting', 'settings' => [], 'started_at' => now()]);
        $queuedCommand = $this->commandFor(new ImportXvidVideos, $queued);
        $startingCommand = $this->commandFor(new ImportXvidVideos, $starting);

        $this->actingAs($admin)->postJson(route('admin.xvid-import.clean'))->assertOk()->assertJson(['success' => true]);

        $this->assertTrue($this->shouldCancel($queuedCommand));
        $this->assertTrue($this->shouldCancel($startingCommand));
        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertSame('cancelled', $starting->fresh()->status);

        // a run that stopped reporting for more than 30 minutes is marked failed, and a process still alive behind it
        // stops at its next checkpoint instead of writing "finished" over that later
        $silent = XvidImportRun::query()->create(['status' => 'running', 'settings' => [], 'started_at' => now()->subHour()]);
        DB::table('xvid_import_runs')->where('id', $silent->id)->update(['updated_at' => now()->subMinutes(31)]);
        $silentCommand = $this->commandFor(new ImportXvidVideos, $silent);
        $this->assertFalse($this->shouldCancel($silentCommand));

        $this->actingAs($admin)->getJson(route('admin.xvid-import.progress', $silent))->assertOk();

        $this->assertSame(['failed', true], [$silent->fresh()->status, $silent->fresh()->cancel_requested]);
        $this->assertTrue($this->shouldCancel($silentCommand));
    }

    public function test_clean_all_avdb_deletes_more_imported_videos_than_one_batch_in_batches(): void
    {
        Storage::fake('local');
        $batch = (int) (new ReflectionClassConstant(AvdbImportController::class, 'DELETE_ID_CHUNK'))->getValue();
        $this->assertGreaterThan(0, $batch);
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->create();
        $member = Video::factory()->for($owner)->create(['avdb_id' => null, 'xvid_id' => null, 'file' => null]);

        // one batch and one more of imported videos, written directly (the importer's own path is tested elsewhere)
        $total = $batch + 1;
        $now = now()->toDateTimeString();
        foreach (array_chunk(range(1, $total), 100) as $numbers) {
            DB::table('videos')->insert(array_map(fn (int $number): array => [
                'uuid' => 'clean-all-'.$number,
                'title' => 'Imported '.$number,
                'slug' => 'imported-'.$number,
                'original_file_name' => 'IMP-'.$number,
                'user_id' => $owner->id,
                'avdb_id' => 800000 + $number,
                'embed_code' => 'imp-'.$number,
                'status' => VideoStatus::PUBLIC->value,
                'created_at' => $now,
                'updated_at' => $now,
            ], $numbers));
        }

        $first = Video::query()->where('avdb_id', 800001)->firstOrFail();
        $last = Video::query()->where('avdb_id', 800000 + $total)->firstOrFail();
        foreach ([$first, $last] as $video) {
            DB::table('video_translations')->insert(['video_id' => $video->id, 'locale' => 'vi', 'title' => 'Bản dịch '.$video->id, 'created_at' => $now, 'updated_at' => $now]);
        }

        $largest = 0;
        $videoDeletes = 0;
        DB::listen(function ($query) use (&$largest, &$videoDeletes): void {
            $largest = max($largest, count($query->bindings));

            if (preg_match('/^\s*delete\s+from\s+"?videos"?\s/i', (string) $query->sql) === 1) {
                $videoDeletes++;
            }
        });

        $this->actingAs($admin)->postJson(route('admin.avdb-import.clean'))
            ->assertOk()
            ->assertJson(['success' => true, 'deleted' => $total]);

        $this->assertSame(0, Video::withTrashed()->whereNotNull('avdb_id')->count(), 'every imported video is gone');
        $this->assertTrue(Video::query()->whereKey($member->id)->exists(), 'a member\'s upload stays');
        $this->assertSame(0, DB::table('video_translations')->whereIn('video_id', [$first->id, $last->id])->count(), 'with their rows in the other tables, in the last batch too');
        $this->assertGreaterThanOrEqual(2, $videoDeletes, 'the videos are deleted in batches');
        $this->assertLessThanOrEqual($batch + 1, $largest, 'no query names more ids than one batch');
    }

    private function commandFor(Command $command, AvdbImportRun|XvidImportRun $run): Command
    {
        $property = (new ReflectionClass($command))->getProperty('run');
        $property->setValue($command, $run);

        return $command;
    }

    private function shouldCancel(Command $command): bool
    {
        return (bool) (new ReflectionClass($command))->getMethod('shouldCancel')->invoke($command);
    }
}
