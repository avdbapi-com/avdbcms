<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AvdbImportController;
use App\Models\AvdbImportSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The default AVDBAPI import schedule (Content > Import videos, avdb:run-scheduled; R1B-021): its weekday is stored as
 * the number the schedule form uses (0 = Sunday ... 6 = Saturday), Monday. It was inserted as the text 'monday' into
 * a small number column: MySQL and MariaDB in their non-strict mode stored 0 (switched to Weekly, the schedule ran
 * on Sundays: "Every Sunday at 00:15"), MySQL 8's strict mode refused the insert and no default schedule was made.
 * Schedules that exist are never changed (a stored 0 may be an owner's Sunday).
 *
 * AVDBCMS 1.3.0 (IMPORTERS-3): the default schedule imports language-neutral videos (language_mode "global", like the
 * manual form's default). 1.2.x seeded "auto", which gives each video a language from its country (mostly "ja"), and the
 * public lists show a video to a language only when it has that language or none: on an English site every video of the
 * hourly import stayed off the home page, search, categories, channels and counts. Migration 000700 brings a seeded
 * default that still says "auto" to "global"; a schedule an admin made or changed keeps its settings.
 */
class AvdbDefaultScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const LANGUAGE_MIGRATION = 'database/migrations/2026_12_17_000700_fix_seeded_avdb_schedule_language.php';

    protected function tearDown(): void
    {
        try {
            Carbon::setTestNow();
        } finally {
            parent::tearDown();
        }
    }

    public function test_the_default_schedule_stores_monday_as_the_number_the_form_uses(): void
    {
        $this->assertSame(0, AvdbImportSchedule::query()->count());

        $schedule = AvdbImportController::ensureDefaultScheduleExists();

        $this->assertInstanceOf(AvdbImportSchedule::class, $schedule);
        $raw = DB::table('avdb_import_schedules')->where('id', $schedule->id)->value('weekday');
        $this->assertTrue(is_int($raw) || ctype_digit((string) $raw), 'a number, as the form stores it: '.var_export($raw, true));
        $this->assertSame(1, (int) $raw, 'Monday');

        // switched to Weekly by the owner, it runs on Mondays at its time
        $schedule = $schedule->fresh();
        $schedule->frequency = AvdbImportSchedule::FREQUENCY_WEEKLY;
        $this->assertSame('Every Monday at 00:15', $schedule->scheduleLabel());
        Carbon::setTestNow(Carbon::create(2026, 10, 28, 12, 0, 0)); // a Wednesday
        $next = $schedule->calculateNextRunAt();
        $this->assertSame([Carbon::MONDAY, '00:15'], [$next->dayOfWeek, $next->format('H:i')]);
        $this->assertSame('2026-11-02', $next->toDateString());
    }

    public function test_a_schedule_that_exists_is_left_as_it_is(): void
    {
        // an owner's weekly schedule on Sundays (0): the default insert never runs while any schedule exists
        $owners = AvdbImportSchedule::query()->create([
            'name' => 'Sunday sync', 'enabled' => true, 'frequency' => AvdbImportSchedule::FREQUENCY_WEEKLY,
            'interval_minutes' => 60, 'run_time' => '03:00', 'weekday' => 0, 'month_day' => 1, 'skip_if_active' => true,
            'settings' => ['pages' => 1], 'next_run_at' => now()->addDay(),
        ]);

        $this->assertNull(AvdbImportController::ensureDefaultScheduleExists());

        $this->assertSame(1, AvdbImportSchedule::query()->count());
        $this->assertSame(0, (int) DB::table('avdb_import_schedules')->where('id', $owners->id)->value('weekday'));
        $this->assertSame('Every Sunday at 03:00', $owners->fresh()->scheduleLabel());
    }

    public function test_the_default_schedule_imports_videos_every_language_sees(): void
    {
        $schedule = AvdbImportController::ensureDefaultScheduleExists();

        $this->assertInstanceOf(AvdbImportSchedule::class, $schedule);
        $settings = $schedule->fresh()->settings;
        $this->assertSame('Hourly Automatic Video Sync', $schedule->name);
        $this->assertFalse($schedule->fresh()->enabled, 'off until the owner turns it on');
        $this->assertSame('global', $settings['language_mode'], 'language-neutral, not a language from the country');
        $this->assertSame('null', $settings['language']);
    }

    public function test_the_update_brings_a_seeded_default_from_auto_to_global_and_leaves_other_schedules_alone(): void
    {
        // the default as 1.2.x seeded it
        $seeded = $this->schedule('Hourly Automatic Video Sync', ['language_mode' => 'auto', 'language' => 'null']);
        // the same name, but the owner chose a language
        $chosen = $this->schedule('Hourly Automatic Video Sync', ['language_mode' => 'fixed', 'language' => 'vi']);
        // the owner's own schedule on "auto"
        $owners = $this->schedule('My Japanese sync', ['language_mode' => 'auto', 'language' => 'null']);
        // a broken settings value is skipped, not repaired
        $broken = $this->schedule('Hourly Automatic Video Sync', []);
        DB::table('avdb_import_schedules')->where('id', $broken->id)->update(['settings' => 'not json']);

        $migration = require base_path(self::LANGUAGE_MIGRATION);
        $migration->up();

        $settings = $seeded->fresh()->settings;
        $this->assertSame('global', $settings['language_mode']);
        $this->assertSame('null', $settings['language']);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $settings['categories'], 'the other settings are kept');
        $this->assertSame(50, $settings['pagesize']);

        $this->assertSame(['language_mode' => 'fixed', 'language' => 'vi'], array_intersect_key($chosen->fresh()->settings, ['language_mode' => 1, 'language' => 1]));
        $this->assertSame('auto', $owners->fresh()->settings['language_mode'], 'an admin\'s own schedule keeps its choice');
        $this->assertSame('not json', DB::table('avdb_import_schedules')->where('id', $broken->id)->value('settings'));

        // running it again changes nothing; down() does nothing
        $before = DB::table('avdb_import_schedules')->orderBy('id')->pluck('settings', 'id')->all();
        $migration->up();
        $migration->down();
        $this->assertSame($before, DB::table('avdb_import_schedules')->orderBy('id')->pluck('settings', 'id')->all());
    }

    /** @param  array<string, mixed>  $language */
    private function schedule(string $name, array $language): AvdbImportSchedule
    {
        return AvdbImportSchedule::query()->create([
            'name' => $name, 'enabled' => false, 'frequency' => AvdbImportSchedule::FREQUENCY_HOURLY, 'interval_minutes' => 60,
            'run_time' => '00:15', 'weekday' => 1, 'month_day' => 1, 'skip_if_active' => true,
            'settings' => array_merge(['categories' => [1, 2, 3, 4, 5, 6, 7], 'pages' => 1, 'pagesize' => 50, 'thumbnail_mode' => 'remote'], $language),
            'next_run_at' => now()->addHour(),
        ]);
    }
}
