<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Video;
use App\Support\ContentSafety;
use App\Support\ImportTombstones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use RuntimeException;
use Tests\TestCase;

/**
 * AVDBCMS 1.3.0 (IMPORTERS-4): an imported video an admin deletes for good (a DMCA takedown, say) is never brought back by
 * the next import. Up to 1.2.3 the AVDB and XVID importers only looked for a live row by avdb_id / xvid_id, so the next
 * run that met the item recreated it as a new public video. Now App\Observers\VideoObserver records a tombstone (source +
 * remote id) when an imported video is force-deleted, and both importers skip a tombstoned item
 * (App\Support\ImportTombstones).
 *
 * Clearing a tombstone lets the item be imported again: "Clean All" in an importer's admin clears that importer's
 * tombstones, and `php artisan imports:tombstones forget|clear` clears one or all of a source. A database without the
 * table (before the migration ran) keeps the 1.2.3 behaviour: nothing is recorded and every item is allowed.
 */
class ImportTombstonesTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_17_000600_create_import_tombstones_table.php';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetTombstoneState();
        Cache::flush();
        ContentSafety::forget();
        Storage::fake();
        Storage::fake('local');
        // the importers' fallback owner is the site's first account: the administrator
        $this->admin = User::factory()->admin()->create(['id' => 1, 'username' => 'admin']);
        $this->fakeFeeds();
    }

    protected function tearDown(): void
    {
        try {
            $this->resetTombstoneState();
        } finally {
            parent::tearDown();
        }
    }

    public function test_an_imported_video_the_admin_deletes_is_not_imported_again_until_its_tombstone_is_forgotten(): void
    {
        $this->importAvdb();
        $video = Video::query()->where('avdb_id', 79643)->firstOrFail();
        $this->assertSame('tomb-79643', $video->embed_code);

        $this->actingAs($this->admin)->delete(route('admin.videos.delete', $video))->assertRedirect();

        $this->assertNull(Video::withTrashed()->find($video->id), 'deleted for good');
        $tombstone = DB::table(ImportTombstones::TABLE)->first();
        $this->assertNotNull($tombstone);
        $this->assertSame([ImportTombstones::SOURCE_AVDB, '79643', 'AVDB tombstone item 79643'], [$tombstone->source, $tombstone->remote_id, $tombstone->title]);
        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 79643));

        // the next import meets the item again and leaves it out
        $this->importAvdb();
        $this->assertFalse(Video::withTrashed()->where('avdb_id', 79643)->exists(), 'a takedown does not come back');
        $this->assertSame(1, DB::table(ImportTombstones::TABLE)->count());

        // the owner wants it back
        $this->artisan('imports:tombstones', ['action' => 'forget', '--source' => 'avdb', '--id' => ['79643']])
            ->expectsOutputToContain('Removed 1 tombstone for avdb.')
            ->assertExitCode(0);
        $this->assertFalse(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 79643));

        $this->importAvdb();
        $again = Video::query()->where('avdb_id', 79643)->firstOrFail();
        $this->assertNotSame($video->id, $again->id, 'imported again as a new video');
    }

    public function test_clean_all_avdb_clears_the_avdb_tombstones_and_leaves_the_xvid_ones(): void
    {
        ImportTombstones::record(ImportTombstones::SOURCE_AVDB, 79643, 'Taken down');
        ImportTombstones::record(ImportTombstones::SOURCE_XVID, 2001, 'Taken down elsewhere');

        $this->importAvdb();
        $this->assertFalse(Video::query()->where('avdb_id', 79643)->exists());

        $this->actingAs($this->admin)->postJson(route('admin.avdb-import.clean'))->assertOk()->assertJson(['success' => true]);

        $this->assertSame(0, ImportTombstones::countForSource(ImportTombstones::SOURCE_AVDB));
        $this->assertSame(1, ImportTombstones::countForSource(ImportTombstones::SOURCE_XVID), 'Clean All AVDB is the AVDB reset only');

        $this->importAvdb();
        $this->assertTrue(Video::query()->where('avdb_id', 79643)->exists(), 'importable again after Clean All');
    }

    public function test_clean_all_xvid_clears_the_xvid_tombstones_and_leaves_the_avdb_ones(): void
    {
        ImportTombstones::record(ImportTombstones::SOURCE_AVDB, 79643, 'Taken down');
        ImportTombstones::record(ImportTombstones::SOURCE_XVID, 2001, 'Taken down elsewhere');

        $this->actingAs($this->admin)->postJson(route('admin.xvid-import.clean'))->assertOk()->assertJson(['success' => true]);

        $this->assertSame(0, ImportTombstones::countForSource(ImportTombstones::SOURCE_XVID));
        $this->assertSame(1, ImportTombstones::countForSource(ImportTombstones::SOURCE_AVDB));

        $this->importXvid();
        $this->assertTrue(Video::query()->where('xvid_id', 2001)->exists());
    }

    public function test_a_deleted_xvid_video_is_skipped_by_the_xvid_importer_until_its_tombstones_are_cleared(): void
    {
        $this->importXvid();
        $video = Video::query()->where('xvid_id', 2001)->firstOrFail();

        // the list's bulk delete goes through the same permanent delete
        $this->actingAs($this->admin)->post(route('admin.bulk.videos'), ['ids' => [$video->id], 'action' => 'delete'])->assertRedirect();

        $this->assertNull(Video::withTrashed()->find($video->id));
        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_XVID, 2001));
        $this->assertFalse(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 2001), 'the id belongs to its own source');

        $this->importXvid();
        $this->assertFalse(Video::withTrashed()->where('xvid_id', 2001)->exists());

        $this->artisan('imports:tombstones', ['action' => 'clear', '--source' => 'xvid'])
            ->expectsOutputToContain('Cleared 1 tombstone for xvid.')
            ->assertExitCode(0);

        $this->importXvid();
        $this->assertTrue(Video::query()->where('xvid_id', 2001)->exists());
    }

    public function test_the_importers_own_cleanup_of_a_trashed_row_leaves_no_tombstone(): void
    {
        $this->importXvid();
        $trashed = Video::query()->where('xvid_id', 2001)->firstOrFail();

        // moving a video to the bin is no permanent delete: nothing recorded
        $trashed->delete();
        $this->assertTrue($trashed->fresh()->trashed());
        $this->assertSame(0, DB::table(ImportTombstones::TABLE)->count());

        // the importer removes the trashed row itself before it imports the item again (withoutRecording)
        $this->importXvid();

        $rows = Video::withTrashed()->where('xvid_id', 2001)->get();
        $this->assertCount(1, $rows);
        $this->assertFalse($rows->first()->trashed());
        $this->assertNotSame($trashed->id, $rows->first()->id);
        $this->assertSame(0, DB::table(ImportTombstones::TABLE)->count(), 'not taken for an admin\'s takedown');

        // withoutRecording() restores the recording afterwards, also after an exception
        try {
            ImportTombstones::withoutRecording(function (): void {
                throw new RuntimeException('a cleanup that failed');
            });
            $this->fail('the exception goes on');
        } catch (RuntimeException $e) {
            $this->assertSame('a cleanup that failed', $e->getMessage());
        }

        $this->assertSame('kept', ImportTombstones::withoutRecording(fn (): string => 'kept'));
        $rows->first()->forceDelete();
        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_XVID, 2001), 'recording is on again');
    }

    public function test_only_imported_videos_leave_a_tombstone_and_a_second_delete_changes_nothing(): void
    {
        $member = Video::factory()->for(User::factory())->create(['file' => null, 'avdb_id' => null, 'xvid_id' => null]);
        $zero = Video::factory()->for(User::factory())->create(['file' => null, 'avdb_id' => 0]);
        $both = Video::factory()->for(User::factory())->create(['file' => null, 'avdb_id' => 555, 'xvid_id' => 777, 'title' => 'Two sources']);

        $member->forceDelete();
        $zero->forceDelete();
        $this->assertSame(0, DB::table(ImportTombstones::TABLE)->count(), 'a member\'s upload and AVDB number 0 are no imports');

        $both->forceDelete();
        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 555));
        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_XVID, 777));

        // recording again keeps the first row and its title
        ImportTombstones::record(ImportTombstones::SOURCE_AVDB, '555', 'Another title');
        ImportTombstones::record(' AVDB ', 555);
        $this->assertSame(1, DB::table(ImportTombstones::TABLE)->where('source', 'avdb')->count());
        $this->assertSame('Two sources', DB::table(ImportTombstones::TABLE)->where('source', 'avdb')->value('title'));

        // nothing to record without a source or an id
        ImportTombstones::record('', 1);
        ImportTombstones::record('avdb', '  ');
        $this->assertSame(2, DB::table(ImportTombstones::TABLE)->count());

        // the source is read without regard to case or blanks, the id as text
        $this->assertTrue(ImportTombstones::isBlocked(' Avdb ', '555'));
        $this->assertTrue(ImportTombstones::isBlocked('avdb', ' 555 '));
        $this->assertFalse(ImportTombstones::isBlocked('avdb', 556));
        $this->assertFalse(ImportTombstones::isBlocked('', 555));

        $this->assertSame(1, ImportTombstones::countForSource('avdb'));
        $this->assertSame(1, ImportTombstones::forget('AVDB', 555));
        $this->assertSame(0, ImportTombstones::forget('avdb', 555), 'nothing left to forget');
        $this->assertSame(1, ImportTombstones::clearSource('xvid'));
        $this->assertSame(0, ImportTombstones::clearSource('xvid'));
        $this->assertSame(0, ImportTombstones::countForSource(''));
    }

    public function test_the_tombstones_command_lists_and_refuses_what_it_cannot_do(): void
    {
        ImportTombstones::record(ImportTombstones::SOURCE_AVDB, 79643, 'Listed takedown');

        $this->artisan('imports:tombstones')
            ->expectsOutputToContain('avdb: 1 tombstone.')
            ->expectsOutputToContain('xvid: 0 tombstones.')
            ->expectsOutputToContain('Listed takedown')
            ->assertExitCode(0);

        $this->artisan('imports:tombstones', ['action' => 'list', '--source' => 'xvid'])
            ->expectsOutputToContain('xvid: 0 tombstones.')
            ->doesntExpectOutputToContain('avdb:')
            ->assertExitCode(0);

        $this->artisan('imports:tombstones', ['action' => 'forget', '--id' => ['79643']])
            ->expectsOutputToContain('forget needs --source=avdb or --source=xvid.')
            ->assertExitCode(1);
        $this->artisan('imports:tombstones', ['action' => 'forget', '--source' => 'avdb'])
            ->expectsOutputToContain('forget needs at least one --id=<remote id>.')
            ->assertExitCode(1);
        $this->artisan('imports:tombstones', ['action' => 'clear'])
            ->expectsOutputToContain('clear needs --source=avdb or --source=xvid.')
            ->assertExitCode(1);
        $this->artisan('imports:tombstones', ['action' => 'clear', '--source' => 'youtube'])
            ->expectsOutputToContain('Unknown --source. Use "avdb" or "xvid".')
            ->assertExitCode(1);
        $this->artisan('imports:tombstones', ['action' => 'purge'])
            ->expectsOutputToContain('Unknown action "purge". Use list, forget, or clear.')
            ->assertExitCode(1);

        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 79643), 'a refused command changes nothing');

        $this->artisan('imports:tombstones', ['action' => 'forget', '--source' => 'avdb', '--id' => ['79643', '1', ' ']])
            ->expectsOutputToContain('Removed 1 tombstone for avdb.')
            ->assertExitCode(0);
    }

    public function test_the_migration_is_idempotent_and_a_database_without_the_table_keeps_the_old_behaviour(): void
    {
        $migration = require base_path(self::MIGRATION);
        ImportTombstones::record(ImportTombstones::SOURCE_AVDB, 79643, 'Kept');

        // a second run changes nothing
        $migration->up();
        $this->assertTrue(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 79643));

        // one row per source and id, enforced by the database too
        try {
            DB::table(ImportTombstones::TABLE)->insert(['source' => 'avdb', 'remote_id' => '79643', 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('a second row for the same source and id');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertSame(1, DB::table(ImportTombstones::TABLE)->count());
        }

        // before the migration (or after down()): nothing recorded, every item allowed, no delete or import breaks
        $migration->down();
        $this->resetTombstoneState();
        $this->assertFalse(Schema::hasTable(ImportTombstones::TABLE));
        $this->assertFalse(ImportTombstones::tableReady());
        $this->assertFalse(ImportTombstones::isBlocked(ImportTombstones::SOURCE_AVDB, 79643));

        $this->importAvdb();
        $video = Video::query()->where('avdb_id', 79643)->firstOrFail();
        $video->forceDelete();
        $this->assertNull(Video::withTrashed()->find($video->id));
        $this->assertSame(0, ImportTombstones::forget('avdb', 79643));
        $this->assertSame(0, ImportTombstones::clearSource('avdb'));
        $this->assertSame(0, ImportTombstones::countForSource('avdb'));
        $this->artisan('imports:tombstones')
            ->expectsOutputToContain('The import_tombstones table does not exist yet (run the migrations first).')
            ->assertExitCode(0);

        // up() on such a database makes the table, with its unique source + id
        $migration->up();
        $this->resetTombstoneState();
        $this->assertTrue(Schema::hasTable(ImportTombstones::TABLE));
        ImportTombstones::record('avdb', 79643, 'First');
        ImportTombstones::record('avdb', 79643, 'Second');
        $this->assertSame(1, DB::table(ImportTombstones::TABLE)->count());
        $this->assertSame(['id', 'source', 'remote_id', 'title', 'created_at', 'updated_at'], Schema::getColumnListing(ImportTombstones::TABLE));
    }

    /** One AVDBAPI import of item 79643 by id, as the admin's ID list runs it. */
    private function importAvdb(): void
    {
        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--creator-assignment' => '0',
        ])->assertExitCode(0);
    }

    /** One XVIDAPI import of item 2001 by id. */
    private function importXvid(): void
    {
        $this->artisan('xvid:import', [
            '--ids' => '2001',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--skip-tag-translations' => true,
        ])->assertExitCode(0);
    }

    private function fakeFeeds(): void
    {
        $avdb = [[
            'id' => 79643,
            'name' => 'AVDB tombstone item 79643',
            'slug' => 'avdb-tombstone-item-79643',
            'movie_code' => 'TOMB-79643',
            'description' => 'A description.',
            'type_id' => 1,
            'type_name' => 'Censored',
            'country' => 'Japan',
            'actor' => 'Some Actor',
            'director' => 'Some Director',
            'tag' => 'Drama',
            'category' => ['Drama'],
            'time' => '00:20:00',
            'vod_pubdate' => '2026-10-01',
            'vod_time' => '2026-10-02 00:00:00',
            'poster_url' => 'https://img.test/79643.jpg',
            'episodes' => ['server_data' => 'tomb-79643'],
        ]];
        $xvid = [[
            'id' => 2001,
            'name' => 'XVID tombstone item 2001',
            'slug' => 'xvid-tombstone-item-2001',
            'description' => 'A description.',
            'type_name' => 'Amateur',
            'tag' => 'Amateur',
            'category' => [],
            'time' => '00:12:00',
            'quality' => 'HD',
            'poster_url' => 'https://img.test/2001.jpg',
            'episodes' => ['server_data' => ['Full' => ['link_embed' => 'https://playrandom.click/play/index/xvidapi-2001']]],
        ]];

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use ($avdb, $xvid) {
            $url = $request->url();
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $only = isset($query['ids']) ? array_map('intval', explode(',', (string) $query['ids'])) : null;
            $pick = fn (array $items): array => array_values(array_filter($items, fn (array $item): bool => $only === null || in_array((int) $item['id'], $only, true)));

            if (str_contains($url, 'avdbapi.com')) {
                $list = $pick($avdb);

                return Http::response(['code' => 1, 'total' => count($list), 'pagecount' => 1, 'list' => $list], 200);
            }

            if (str_contains($url, 'xvidapi.com')) {
                $list = $pick($xvid);

                return Http::response(['code' => 1, 'total' => count($list), 'pagecount' => 1, 'list' => $list], 200);
            }

            return Http::response('', 404);
        });
    }

    /** ImportTombstones keeps its table check and its suppression flag for the life of the process: each test starts fresh. */
    private function resetTombstoneState(): void
    {
        (new ReflectionProperty(ImportTombstones::class, 'tableExists'))->setValue(null, null);
        (new ReflectionProperty(ImportTombstones::class, 'suppressed'))->setValue(null, false);
    }
}
