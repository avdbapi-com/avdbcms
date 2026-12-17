<?php

namespace App\Console;

use App\Console\Commands\DeleteExpiredChunks;
use App\Console\Commands\DeleteUnconfirmedUsers;
use App\Console\Commands\FinishPendingUploads;
use App\Console\Commands\NormalizeUpload18EmbedCodes;
use App\Console\Commands\Premium\SendCardExpiration;
use App\Console\Commands\Premium\SendTrialsEnd;
use App\Console\Commands\PruneViewHistory;
use App\Console\Commands\PurgeOrphanedVideos;
use App\Console\Commands\PurgeTrashedVideos;
use App\Console\Commands\QueueAvdbDurationSync;
use App\Console\Commands\RecountVideoEngagement;
use App\Console\Commands\RunScheduledAvdbImports;
use App\Console\Commands\RunScheduledXvidImports;
use App\Console\Commands\SendVideoPublishedEvent;
use App\Console\Commands\TidyUpdateFiles;
use App\Support\CronControl;
use App\Support\Updater\UpdateLock;
use App\Support\Updater\Updater;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Laravel\Scout\Console\ImportCommand;
use Symfony\Component\Console\Input\InputInterface;

class Kernel extends ConsoleKernel
{
    /**
     * Long-running workers that a supervisor (supervisord, systemd, a panel, Horizon's master) starts and starts again.
     * One that starts while an update swaps the site's files waits for the swap to end instead of booting on half of
     * them (see handle()).
     */
    private const WORKER_COMMANDS = ['queue:work', 'queue:listen', 'schedule:work', 'horizon', 'horizon:supervisor', 'horizon:work'];

    /** Seconds between two looks at the update lock while a worker waits for an update to end. */
    private const UPDATE_WAIT_POLL_SECONDS = 2;

    /**
     * The expiry of the AVDB / XVID import schedulers' overlap lock, in minutes: just above the 30 minutes after which
     * RunScheduledAvdbImports / RunScheduledXvidImports mark a run without progress stale (STALE_ACTIVE_RUN_MINUTES).
     */
    private const IMPORT_SCHEDULER_MUTEX_MINUTES = 35;

    /**
     * Carry-over C1 and INSTALLER_UPDATER-7, before anything boots. Booting the configuration and the service providers
     * against half-swapped code is what failed in production ("Class App\Support\ConsoleSiteSettings not found"), so the
     * check in schedule() alone came too late. Only UpdateLock's small file is read:
     *  - a run of schedule:run (the cron line, the site's own runs after page requests, Windows' Task Scheduler) that
     *    starts while a one-click update moves the site's files or runs its database step ends here at once, with exit
     *    code 0; the next minute's run goes on once the lock is gone or has aged out (UpdateLock::TTL);
     *  - a worker (WORKER_COMMANDS) that starts then waits until the update is over and ends with exit code 1, so its
     *    supervisor starts it again on the finished files and their autoloader. It never boots or takes a job on half of
     *    them, and a supervisor does not take it for one that cannot start (it ran for seconds, and a non-zero code is
     *    restarted even by supervisord's "autorestart=unexpected"). A worker the scheduler starts is covered too: the run
     *    that would start it is skipped during the lock. The wait is bounded by UpdateLock::TTL; a supervisor's next
     *    start waits again while an update still refreshes its lock.
     * Every other command (an admin's own artisan call included) runs as usual.
     *
     * @param  \Symfony\Component\Console\Input\InputInterface  $input
     * @param  \Symfony\Component\Console\Output\OutputInterface|null  $output
     * @return int
     */
    public function handle($input, $output = null)
    {
        $command = $input instanceof InputInterface ? $input->getFirstArgument() : null;

        if ($command === 'schedule:run' && UpdateLock::active()) {
            return 0;
        }

        if (is_string($command) && in_array($command, self::WORKER_COMMANDS, true) && self::waitedForUpdate()) {
            return 1;
        }

        return parent::handle($input, $output);
    }

    /**
     * Wait while an update holds its lock (at most UpdateLock::TTL). True when there was an update to wait for: the
     * process then ends instead of booting the files it read before or during the swap.
     */
    private static function waitedForUpdate(): bool
    {
        if (! UpdateLock::active()) {
            return false;
        }

        $deadline = time() + UpdateLock::TTL;

        do {
            sleep(self::UPDATE_WAIT_POLL_SECONDS);
            clearstatcache();
        } while (time() < $deadline && UpdateLock::active());

        return true;
    }

    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // No task while the installer is open again or on a fresh upload that is not installed yet (a cron line added
        // before the installation): they would work on a database that is being replaced or does not exist yet.
        if (! \App\Support\LaravelSchedulerCron::schedulesMayRun()) {
            return;
        }

        // Carry-over C1: while a one-click update is swapping the site's files or running its database step, no task is
        // defined for this tick. handle() above already ends a run of schedule:run before it boots; this covers a run
        // that was booting when the lock appeared and schedule:run called inside a process that booted already (an
        // Artisan::call, a test). The lock is a tiny file under storage/framework that the Updater writes from the moment
        // it takes the site down for the swap until the database step is over, and that ages out after 15 minutes, so a
        // crashed update cannot keep the scheduler off for good.
        if (UpdateLock::active()) {
            return;
        }

        $LOG_PATH = storage_path('logs/cron.log');

        $schedule->command(SendVideoPublishedEvent::class)
            ->everyMinute()
            ->withoutOverlapping(10)
            ->skip(fn () => CronControl::isPaused('video:published'))
            ->appendOutputTo($LOG_PATH);
        // Never lose a video: member uploads whose page was closed while Upload18 processed them (pending drafts) are
        // finished here, one short pass a minute for all of them, started only while one is due. (The browser makes the
        // thumbnails now; 1.3.0 no longer generates them server-side from the Upload18 stream.)
        $schedule->command(FinishPendingUploads::class, ['--seconds' => 50])
            ->everyMinute()
            ->withoutOverlapping(10)
            ->runInBackground()
            ->when(fn (): bool => (bool) rescue(fn (): bool => FinishPendingUploads::due(), false, false))
            ->skip(fn () => CronControl::isPaused('upload18:finish-pending --seconds=50'))
            ->appendOutputTo($LOG_PATH);
        // AVDBCMS 1.3.0 retired server-side thumbnail generation from the Upload18 stream (it cannot work with the new
        // host, see DESIGN F), so the "--thumbnails" pass is gone. Browser-made thumbnails and the local-file thumbnails
        // of the server-side fallback job are unchanged; the "never lose a video" finisher above stays.
        // Upload18 rotates its anonymous playback domain, so keep the current one fresh: this reads Upload18's public,
        // key-less feed every 6 hours and remembers the domain (App\Support\Upload18\Upload18Playback), so already-stored
        // videos keep playing. Cheap and self-rate-limited, so it runs in the foreground like the other light tasks.
        $schedule->command('upload18:refresh-play-host')
            ->everySixHours()
            ->withoutOverlapping(10)
            ->skip(fn () => CronControl::isPaused('upload18:refresh-play-host'))
            ->appendOutputTo($LOG_PATH);
        // Videos saved before 1.3.0 keep the full Upload18 player address; "Finish update" reduces at most 20,000 of them
        // to the bare id (ADDENDUM A5) and this goes on with the rest where it stopped, 50 seconds every 10 minutes,
        // started only while the pass is under way (one cache read). In the background: a run can take 50 seconds, and
        // the tasks after it never wait for it. A row not converted yet still plays meanwhile.
        $schedule->command(NormalizeUpload18EmbedCodes::class, ['--seconds' => 50])
            ->everyTenMinutes()
            ->withoutOverlapping(10)
            ->runInBackground()
            ->when(fn (): bool => (bool) rescue(fn (): bool => NormalizeUpload18EmbedCodes::due(), false, false))
            ->skip(fn () => CronControl::isPaused('upload18:normalize-embed-codes --seconds=50'))
            ->appendOutputTo($LOG_PATH);
        // The two member mails go once however many scheduler runs start in their minute (the system cron's and one the
        // site started could otherwise both send them): onOneServer() takes a lock of that minute in the cache.
        $schedule->command(SendTrialsEnd::class)
            ->dailyAt('12:00')
            ->onOneServer()
            ->skip(fn () => CronControl::isPaused('premium:trial_end'))
            ->appendOutputTo($LOG_PATH);
        // at most 50 seconds a run (the rest the next hour), one run at a time, beside the other tasks (DB-RV-2)
        $schedule->command(DeleteUnconfirmedUsers::class)
            ->hourly()
            ->withoutOverlapping(60)
            ->runInBackground()
            ->skip(fn () => CronControl::isPaused('users:delete-unconfirmed'))
            ->appendOutputTo($LOG_PATH);
        $schedule->command(DeleteExpiredChunks::class)
            ->dailyAt('2:00')
            ->skip(fn () => CronControl::isPaused('videos:delete_expired_chunks'))
            ->appendOutputTo($LOG_PATH);
        $schedule->command(PruneViewHistory::class)
            ->dailyAt('2:20')
            ->skip(fn () => CronControl::isPaused('views:prune-history'))
            ->appendOutputTo($LOG_PATH);
        $schedule->command('queue:cleanup-stale --realtime-hours=24 --queued-days=30 --failed-hours=168 --batch-hours=168 --import-run-days=30 --keep-import-runs=50 --session-days=7')
            ->dailyAt('2:40')
            ->withoutOverlapping(15)
            ->skip(fn () => CronControl::isPaused('queue:cleanup-stale --realtime-hours=24 --queued-days=30 --failed-hours=168 --batch-hours=168 --import-run-days=30 --keep-import-runs=50 --session-days=7'))
            ->appendOutputTo($LOG_PATH);
        // On a host that cannot start processes the import runs inline, inside these commands. A host that kills a long
        // cron process left Laravel's default 24-hour overlap lock behind, and no AVDB / XVID schedule ran for a day
        // although the run itself is marked stale after 30 minutes without progress (IMPORTERS-16). The lock now expires
        // just after that: the next run marks the killed one stale and the schedules go on. A run still making progress
        // keeps its run active, so the next one only skips it (skip_if_active, the default) instead of starting another.
        $schedule->command(RunScheduledAvdbImports::class)
            ->everyMinute()
            ->withoutOverlapping(self::IMPORT_SCHEDULER_MUTEX_MINUTES)
            ->skip(fn () => CronControl::isPaused('avdb:schedules:run'))
            ->appendOutputTo($LOG_PATH);
        $schedule->command(RunScheduledXvidImports::class)
            ->everyMinute()
            ->withoutOverlapping(self::IMPORT_SCHEDULER_MUTEX_MINUTES)
            ->skip(fn () => CronControl::isPaused('xvid:schedules:run'))
            ->appendOutputTo($LOG_PATH);
        $schedule->command(QueueAvdbDurationSync::class, [
            '--limit' => 10,
            '--chunk' => 5,
            '--max-runtime' => 12,
            '--remote-concurrency' => 1,
            '--remote-timeout' => 2,
        ])
            ->everyFiveMinutes()
            ->withoutOverlapping(15)
            ->skip(fn () => CronControl::isPaused('avdb:queue-duration-sync --limit=10 --chunk=5 --max-runtime=12 --remote-concurrency=1 --remote-timeout=2'))
            ->appendOutputTo($LOG_PATH);
        $schedule->command(SendCardExpiration::class)
            ->twiceMonthly(1, 16, '09:30')
            ->lastDayOfMonth('09:30')
            ->onOneServer()
            ->skip(fn () => CronControl::isPaused('premium:card_expiration'))
            ->appendOutputTo($LOG_PATH);

        // Sync views_count for videos index Meilisearch
        $schedule->command(ImportCommand::class, ['App\Models\Video'])
            ->skip(fn () => CronControl::isPaused('scout:import App\Models\Video'))
            ->dailyAt('3:00');

        // Clear expired tokens
        $schedule->command('sanctum:prune-expired')
            ->daily()
            ->skip(fn () => CronControl::isPaused('sanctum:prune-expired'))
            ->appendOutputTo($LOG_PATH);

        // Deleting Expired Password Reset Tokens
        $schedule->command('auth:clear-resets')
            ->everyFifteenMinutes()
            ->skip(fn () => CronControl::isPaused('auth:clear-resets'))
            ->appendOutputTo($LOG_PATH);

        // Safety net: purge any lingering soft-deleted records daily
        $schedule->command(PurgeTrashedVideos::class)
            ->dailyAt('3:30')
            ->skip(fn () => CronControl::isPaused('cleanup:purge-trashed'))
            ->appendOutputTo($LOG_PATH);

        // Purge orphaned videos (deleted user) weekly
        $schedule->command(PurgeOrphanedVideos::class)
            ->weeklyOn(0, '4:00')
            ->skip(fn () => CronControl::isPaused('videos:purge-orphaned'))
            ->appendOutputTo($LOG_PATH);

        // One-click updates (Tools > Updates): the work files of a finished update leave their place with one rename
        // and are deleted here in slices (and by the Updates page while it is open). Started only while some wait and
        // no update or undo runs (its own steps empty the trash; a slice here would hold the trash from them).
        $schedule->command(TidyUpdateFiles::class, ['--seconds' => 15])
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->when(fn (): bool => (bool) rescue(fn (): bool => (app()->bound(Updater::class) ? app(Updater::class) : new Updater())->tidyDue(), false, false))
            ->skip(fn () => CronControl::isPaused('updates:tidy --seconds=15'))
            ->appendOutputTo($LOG_PATH);

        // Like, dislike and comment counts of the videos (the studio, the admin lists, search by likes): every video is
        // counted again once a day and right after the update to 1.2.3, in short slices; started only while a pass is due.
        // In the background: a slice can take 50 seconds, and the tasks after it (the queue worker) never wait for it.
        $schedule->command(RecountVideoEngagement::class, ['--seconds' => 50])
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->runInBackground()
            ->when(fn (): bool => (bool) rescue(fn (): bool => RecountVideoEngagement::due(), false, false))
            ->skip(fn () => CronControl::isPaused('videos:recount-engagement --seconds=50'))
            ->appendOutputTo($LOG_PATH);

        // History, subscription and saved-playlist rows that 1.2.0 to 1.2.2 dated with the database server's clock: put in
        // the site's time zone once, right after the update to 1.2.3, in short slices; started only while rows wait.
        $schedule->command(\App\Console\Commands\FixOldRowTimes::class, ['--seconds' => 20])
            ->everyMinute()
            ->withoutOverlapping(10)
            ->when(fn (): bool => (bool) rescue(fn (): bool => \App\Console\Commands\FixOldRowTimes::due(), false, false))
            ->skip(fn () => CronControl::isPaused('history:fix-old-times --seconds=20'))
            ->appendOutputTo($LOG_PATH);

        // Videos whose titles, tags or categories use words that are always blocked: hidden by the update to 1.2.3, in
        // short slices; the scheduler goes on where a big site's update stopped. Started only while the pass is not done.
        $schedule->command(\App\Console\Commands\HideBlockedWordVideos::class, ['--seconds' => 20])
            ->everyMinute()
            ->withoutOverlapping(10)
            ->when(fn (): bool => (bool) rescue(fn (): bool => \App\Console\Commands\HideBlockedWordVideos::due(), false, false))
            ->skip(fn () => CronControl::isPaused('videos:hide-blocked-words --seconds=20'))
            ->appendOutputTo($LOG_PATH);

        // Bell notifications: carries on long work the queue did not finish (mark all as read, delete all, a new video to the
        // subscribers, an admin's notification to everyone) and removes old ones once a day. Started only when there is work.
        $schedule->command(\App\Console\Commands\TidyNotifications::class, ['--seconds' => 20])->everyMinute()->withoutOverlapping(10)->when(fn (): bool => (bool) rescue(fn (): bool => \App\Console\Commands\TidyNotifications::due(), false, false))->skip(fn () => CronControl::isPaused('notifications:tidy --seconds=20'))->appendOutputTo($LOG_PATH);
        // The notifications page's Unread-tab index on a big table: "Finish update" leaves it to this task (it reads the
        // whole table), built online in the background; started only while it is missing.
        $schedule->command(\App\Console\Commands\BuildNotificationIndexes::class)->everyMinute()->withoutOverlapping(120)->runInBackground()->when(fn (): bool => (bool) rescue(fn (): bool => \App\Console\Commands\BuildNotificationIndexes::due(), false, false))->skip(fn () => CronControl::isPaused('notifications:index'))->appendOutputTo($LOG_PATH);

        // The video indexes a bundled site had with other columns (judge R3-009): on a big table "Finish update" leaves
        // them to this task (it reads the whole table), built online in the background; started only while one is not right.
        $schedule->command(\App\Console\Commands\BuildVideoIndexes::class)->everyMinute()->withoutOverlapping(120)->runInBackground()->when(fn (): bool => (bool) rescue(fn (): bool => \App\Console\Commands\BuildVideoIndexes::due(), false, false))->skip(fn () => CronControl::isPaused('videos:index'))->appendOutputTo($LOG_PATH);

        // Home's discovery rails, its shorts shelf and the Ctrl+K search chips of a big site, counted exactly in the background
        // (App\Support\DiscoverySnapshots: a page never waits for them); started only while pages want one.
        $schedule->command(\App\Console\Commands\BuildDiscoverySnapshots::class, ['--seconds' => 50])->everyMinute()->withoutOverlapping(10)->runInBackground()->when(fn (): bool => (bool) rescue(fn (): bool => \App\Console\Commands\BuildDiscoverySnapshots::due(), false, false))->skip(fn () => CronControl::isPaused(\App\Support\DiscoverySnapshots::TASK))->appendOutputTo($LOG_PATH);

        // Cron-driven queue worker.
        // The installer writes QUEUE_CONNECTION=database and typical panel / shared hosts
        // have no supervisor or daemon, so without this nothing ever drains the jobs
        // table (imports, uploads, notifications silently stay queued forever).
        // It names every queue the site's own jobs use (cronWorkerQueues()): a bare worker
        // only drained the connection's default queue, so the opt-in server-fallback upload
        // waited on "uploads" until the 2:00 chunk clean-up took its chunks (MEDIA-7).
        // At most one worker starts per minute; it exits when the queues are empty or after
        // 50 seconds (checked between jobs) so it never overlaps the next scheduler tick.
        // Admins running a real daemon (Horizon / supervisor) can pause it from Admin > Cron.
        if (! in_array(config('queue.default'), ['sync', 'null'], true)) {
            $worker = 'queue:work --queue='.implode(',', self::cronWorkerQueues()).' --stop-when-empty --max-time=50 --max-jobs=250 --tries=3';

            $schedule->command($worker)
                ->everyMinute()
                ->withoutOverlapping(10)
                ->runInBackground()
                ->skip(fn (): bool => self::cronWorkerPaused($worker))
                ->appendOutputTo($LOG_PATH);
        }
    }

    /**
     * The queues the built-in cron worker drains, in this order: the members' uploads first (the opt-in server-fallback
     * upload, UploadToUpload18, on "uploads"), then thumbnails ("thumbnails"), then everything else (the connection's
     * default queue, and the imports' own queue when one is set). Busy background work on the default queue (an import,
     * a notification fan-out) can then never keep a member's upload waiting; an upload that runs long only holds this
     * worker, and the next one starts once its 10-minute overlap lock expires. Only plain queue names are used (letters,
     * digits, "_", ".", ":", "-"), so the command line stays one safe argument.
     *
     * @return list<string>
     */
    private static function cronWorkerQueues(): array
    {
        $connection = (string) config('queue.default');
        $names = [
            config('queue.names.uploads', 'uploads'),
            config('queue.names.thumbnails', 'thumbnails'),
            config("queue.connections.{$connection}.queue", 'default'),
            config('queue.names.default', 'default'),
            config('site.avdb_import_queue'),
        ];
        $queues = [];

        foreach ($names as $name) {
            $name = is_string($name) ? trim($name) : '';

            if ($name !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $name) === 1 && ! in_array($name, $queues, true)) {
                $queues[] = $name;
            }
        }

        return $queues !== [] ? $queues : ['default'];
    }

    /**
     * Whether the admin paused the built-in worker (Tools > Scheduled tasks pauses a task by its command line). A pause
     * set on an earlier command line of this worker (1.2.3 named no queues; the queues can change with the settings)
     * moves to the current one once, so it keeps holding and the page shows and resumes it as usual.
     */
    private static function cronWorkerPaused(string $command): bool
    {
        $current = CronControl::key($command);

        foreach (CronControl::paused() as $paused) {
            if ($paused !== $current && str_starts_with($paused, 'queue:work ')
                && str_contains($paused, '--stop-when-empty') && str_contains($paused, '--max-time=50')) {
                CronControl::resume($paused);
                CronControl::pause($current);
            }
        }

        return CronControl::isPaused($current);
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
