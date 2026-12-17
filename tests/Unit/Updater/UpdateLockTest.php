<?php

namespace Tests\Unit\Updater;

use App\Support\Updater\UpdateLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernelContract;
use Illuminate\Support\Str;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Carry-over C1 / INSTALLER_UPDATER-7 (AVDBCMS 1.3.0): while a one-click update moves the site's files or runs its database
 * step, App\Support\Updater\UpdateLock holds a tiny file (a unix time stamp under storage/framework) and the scheduler
 * stays off: App\Console\Kernel::handle() ends a run of schedule:run at once with exit code 0, before anything boots; a
 * long-running worker (queue:work, horizon ...) waits until the update is over and ends with exit code 1 so its
 * supervisor starts it again on the finished files; Kernel::schedule() defines no task for a run that booted anyway.
 * Every other command runs as usual.
 *
 * The lock ages out after UpdateLock::TTL, so a crashed update cannot keep the scheduler off for good, and active() never
 * throws and fails open: a lock it cannot read is not in force.
 */
class UpdateLockTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = str_replace('\\', '/', storage_path('framework/testing/update-lock-'.Str::lower(Str::random(10))));
        UpdateLock::$path = $this->folder.'/avdbcms-update.lock';
    }

    protected function tearDown(): void
    {
        try {
            UpdateLock::$path = null;
            $this->removeFolder($this->folder);
        } finally {
            parent::tearDown();
        }
    }

    public function test_a_lock_is_in_force_from_write_until_release(): void
    {
        $this->assertFileDoesNotExist(UpdateLock::path());
        $this->assertFalse(UpdateLock::active(), 'no file: no update');

        $before = time();
        $this->assertTrue(UpdateLock::write(), 'the folder is made when it is missing');
        $this->assertFileExists(UpdateLock::path());
        $stamp = (int) file_get_contents(UpdateLock::path());
        $this->assertGreaterThanOrEqual($before, $stamp, 'a unix time stamp of now');
        $this->assertLessThanOrEqual(time(), $stamp);
        $this->assertTrue(UpdateLock::active());

        // a refresh after every step keeps it in force
        $this->assertTrue(UpdateLock::write());
        $this->assertTrue(UpdateLock::active());

        UpdateLock::release();
        $this->assertFileDoesNotExist(UpdateLock::path());
        $this->assertFalse(UpdateLock::active());

        // releasing again (nothing left to remove) is no error
        UpdateLock::release();
        $this->assertFalse(UpdateLock::active());
    }

    public function test_a_lock_older_than_the_ttl_is_taken_for_a_crashed_update(): void
    {
        $this->assertSame(15 * 60, UpdateLock::TTL);

        $this->stamp((string) (time() - UpdateLock::TTL + 30));
        $this->assertTrue(UpdateLock::active(), 'younger than the TTL');

        $this->stamp((string) (time() - UpdateLock::TTL));
        $this->assertFalse(UpdateLock::active(), 'exactly the TTL: aged out');

        $this->stamp((string) (time() - 6 * 3600));
        $this->assertFalse(UpdateLock::active(), 'a lock an abandoned update left hours ago');
    }

    public function test_a_lock_that_cannot_be_read_is_not_in_force(): void
    {
        foreach (['', 'not a time', '0', '-120', "\0\0\0"] as $content) {
            $this->stamp($content);
            $this->assertFalse(UpdateLock::active(), var_export($content, true));
        }

        // the path is a folder, not a file
        UpdateLock::release();
        mkdir(UpdateLock::path(), 0775, true);
        $this->assertFalse(UpdateLock::active(), 'a folder where the file should be');
        rmdir(UpdateLock::path());

        // a lock that cannot be written says so and throws nothing: here its folder is a file
        file_put_contents($this->folder.'/not-a-folder', 'x');
        UpdateLock::$path = $this->folder.'/not-a-folder/avdbcms-update.lock';
        $this->assertFalse(@UpdateLock::write());
        $this->assertFalse(UpdateLock::active());
        UpdateLock::release();
    }

    public function test_the_lock_lives_in_the_storage_folder_of_the_site_it_names(): void
    {
        UpdateLock::$path = null;

        $this->assertSame(rtrim(str_replace('\\', '/', storage_path()), '/').'/framework/avdbcms-update.lock', UpdateLock::path());
        $this->assertSame(UpdateLock::path(), UpdateLock::path('   '), 'a blank folder is the running site\'s');
        $this->assertSame('D:/sites/demo/storage/framework/avdbcms-update.lock', UpdateLock::path('D:\\sites\\demo\\storage\\'));

        // a test site's update locks that site only, never the scheduler of the process that runs it
        $site = $this->folder.'/site/storage';
        $other = $this->folder.'/other/storage';
        $this->assertNotSame(UpdateLock::path(), UpdateLock::path($site));
        $this->assertTrue(UpdateLock::write($site), 'framework/ is made inside the site\'s storage folder');
        $this->assertFileExists($site.'/framework/avdbcms-update.lock');
        $this->assertTrue(UpdateLock::active($site));
        $this->assertFalse(UpdateLock::active($other));

        UpdateLock::release($site);
        $this->assertFalse(UpdateLock::active($site));

        // the test override names one file for every storage folder
        UpdateLock::$path = $this->folder.'/override.lock';
        $this->assertSame($this->folder.'/override.lock', UpdateLock::path($site));
        $this->assertSame($this->folder.'/override.lock', UpdateLock::path());
    }

    public function test_schedule_run_ends_at_once_with_exit_code_0_while_an_update_holds_the_lock(): void
    {
        $this->assertTrue(UpdateLock::write());
        $output = new BufferedOutput();

        $started = microtime(true);
        $code = $this->kernel()->handle(new ArrayInput(['command' => 'schedule:run']), $output);

        $this->assertSame(0, $code, 'cron sees a normal end');
        $this->assertSame('', $output->fetch(), 'nothing ran: not even "No scheduled commands are ready to run"');
        $this->assertLessThan(2.0, microtime(true) - $started, 'at once, without waiting');
    }

    public function test_a_worker_waits_for_the_update_and_then_ends_with_exit_code_1(): void
    {
        // a lock two seconds from ageing out: in force when the worker starts, gone after one look of the wait loop
        $this->stamp((string) (time() - UpdateLock::TTL + 2));
        $this->assertTrue(UpdateLock::active());
        $output = new BufferedOutput();

        $started = microtime(true);
        $code = $this->kernel()->handle(new ArrayInput(['command' => 'queue:work', '--once' => true, '--stop-when-empty' => true]), $output);
        $waited = microtime(true) - $started;

        $this->assertSame(1, $code, 'a supervisor starts it again on the finished files');
        $this->assertGreaterThanOrEqual(1.0, $waited, 'it waited while the update held the lock');
        $this->assertLessThan(15.0, $waited, 'and stopped waiting once the lock was gone');
        $this->assertSame('', $output->fetch(), 'it never booted a worker on half-swapped files');
    }

    public function test_every_other_command_runs_as_usual_while_the_lock_is_in_force(): void
    {
        $this->assertTrue(UpdateLock::write());
        $output = new BufferedOutput();

        // an admin's own artisan call (here the stock closure command of routes/console.php, which needs nothing else)
        $code = $this->kernel()->handle(new ArrayInput(['command' => 'inspire']), $output);

        $this->assertSame(0, $code);
        $this->assertNotSame('', trim($output->fetch()), 'it ran and printed its quote');
        $this->assertTrue(UpdateLock::active(), 'and left the lock alone');
    }

    public function test_the_schedule_defines_no_task_while_the_lock_is_in_force(): void
    {
        $define = new ReflectionMethod($this->kernel(), 'schedule');

        $this->assertTrue(UpdateLock::write());
        $locked = new Schedule();
        $define->invoke($this->kernel(), $locked);
        $this->assertSame([], $locked->events(), 'a run that booted anyway does nothing');

        UpdateLock::release();
        $free = new Schedule();
        $define->invoke($this->kernel(), $free);
        $commands = array_map(fn ($event): string => (string) $event->command, $free->events());
        $this->assertNotSame([], $commands, 'the tasks are back once the update is over');
        $this->assertNotEmpty(array_filter($commands, fn (string $command): bool => str_contains($command, 'avdb:schedules:run')));
    }

    private function kernel(): \App\Console\Kernel
    {
        $kernel = $this->app->make(ConsoleKernelContract::class);
        $this->assertInstanceOf(\App\Console\Kernel::class, $kernel);

        return $kernel;
    }

    private function stamp(string $content): void
    {
        if (! is_dir(\dirname(UpdateLock::path()))) {
            mkdir(\dirname(UpdateLock::path()), 0775, true);
        }

        file_put_contents(UpdateLock::path(), $content);
    }

    private function removeFolder(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($folder);
    }
}
