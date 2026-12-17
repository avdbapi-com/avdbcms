<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\ImportXvidVideos;
use App\Http\Middleware\ViewOnlyDemo;
use App\Support\AdminNav;
use App\Support\AppVersion;
use App\Support\LaravelSchedulerCron;
use App\Support\PhpBinary;
use App\Support\StorageExposureProbe;
use App\Support\Updater\ReleaseCheck;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * Slow checks that no admin page waits for: the pages render at once and fetch these after they appear
 * (GET /admin/status/{probe}). Each answer is cached per language (60-600 s; a failure for 120 s) and each check stops
 * after about 3 seconds, so a provider or a disk that does not answer never holds a page.
 *
 * Answer: {ok, probe, status: ok|warn|danger|off, label, detail, data, action: {label, url}|null, checked_at, cached}.
 * A check may keep an answer shorter than its PROBES time (result key "keep", seconds; it is not part of the answer).
 */
class StatusProbeController
{
    /** Probe => seconds a good answer is kept. */
    public const PROBES = [
        'provider' => 300,
        // Does the saved Upload18 key work from this server? (upload18.to binds a key to a whitelist of public IPs.)
        'upload18' => 300,
        'folders' => 600,
        'schedule' => 300,
        'redis' => 60,
        'disk' => 120,
        'database' => 600,
        'health' => 600,
        'php' => 600,
        'updates' => 43200,
        // Can anybody download the files under storage/? (App\Support\StorageExposureProbe; a day.)
        'storage' => 86400,
    ];

    private const FAILURE_SECONDS = 120;

    private const BUDGET_SECONDS = 3;

    public function show(string $probe): JsonResponse
    {
        abort_unless(array_key_exists($probe, self::PROBES), 404);

        return response()->json(self::forViewer(self::result($probe, request()->boolean('refresh'))));
    }

    /**
     * An answer as this administrator is shown it. Answers are kept for every administrator alike, so a view-only demo
     * account's copy drops a link to a closed page there (ViewOnlyDemo::hides()); everybody else gets it unchanged.
     */
    public static function forViewer(array $answer): array
    {
        if (is_array($answer['action'] ?? null) && ViewOnlyDemo::hidesUrl((string) ($answer['action']['url'] ?? ''))) {
            $answer['action'] = null;
        }

        return $answer;
    }

    /** The cached answer of a probe, or null when it has not run lately (the page then asks after it appears). */
    public static function peek(string $probe): ?array
    {
        try {
            $cached = Cache::get(self::key($probe));
        } catch (Throwable) {
            return null;
        }

        return is_array($cached) ? $cached + ['cached' => true] : null;
    }

    /** Run a probe (or answer from its cache) and keep the answer. */
    public static function result(string $probe, bool $fresh = false): array
    {
        if (! $fresh && ($cached = self::peek($probe)) !== null) {
            return $cached;
        }

        $started = microtime(true);

        try {
            $result = match ($probe) {
                'provider' => self::provider(),
                'upload18' => self::upload18(),
                'folders' => self::folders(),
                'schedule' => self::schedule(),
                'redis' => self::redis(),
                'disk' => self::disk(),
                'database' => self::database(),
                'health' => self::health(),
                'php' => self::php(),
                'updates' => self::updates(),
                'storage' => self::storage($fresh),
                default => throw new \InvalidArgumentException('Unknown status probe: '.$probe),
            };
        } catch (Throwable $e) {
            report($e);
            $result = ['status' => 'danger', 'label' => __('This check could not run.'), 'detail' => Str::limit(class_basename($e).': '.$e->getMessage(), 160)];
        }

        $keep = isset($result['keep']) ? max(1, min((int) $result['keep'], self::PROBES[$probe])) : self::PROBES[$probe];
        unset($result['keep']);

        $result = array_merge(['ok' => true, 'probe' => $probe, 'detail' => null, 'data' => [], 'action' => null], $result, [
            'ok' => ($result['status'] ?? 'danger') !== 'danger',
            'checked_at' => now()->toIso8601String(),
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        try {
            Cache::put(self::key($probe), $result, $result['ok'] ? $keep : self::FAILURE_SECONDS);
        } catch (Throwable) {
            // No cache store: the next page asks again.
        }

        return $result + ['cached' => false];
    }

    /** Drops the answer in every language (what made it old, e.g. a folder cleared, holds for all of them). */
    public static function forget(string $probe): void
    {
        foreach (array_unique([app()->getLocale(), ...array_keys((array) config('languages', []))]) as $locale) {
            try {
                Cache::forget(self::key($probe, (string) $locale));
            } catch (Throwable) {
            }
        }
    }

    /** Per language: an answer holds its labels and dates already translated (Home shows them as they are). */
    private static function key(string $probe, ?string $locale = null): string
    {
        return 'admin.status.'.$probe.'.'.($locale ?? app()->getLocale());
    }

    /**
     * A link for the answer, or null when this site cannot open that page (e.g. the operational tools are off). For every
     * administrator alike (the answer is kept for all of them): forViewer() leaves out what one of them is not offered.
     */
    private static function action(string $label, string $route): ?array
    {
        $url = AdminNav::url(['route' => $route, 'params' => []], false);

        return $url === null ? null : ['label' => $label, 'url' => $url];
    }

    /**
     * Do the video providers answer? (Only asked while imports are set up; both at once, within one time budget.)
     * They are asked the way the imports ask them (with the certificate check), and AVDBAPI is asked its import console's
     * question, so the console shows this answer's catalog numbers (data.providers.AVDBAPI.summary) instead of asking
     * the provider again before the page appears.
     */
    private static function provider(): array
    {
        $providers = [
            'AVDBAPI' => (string) config('site.avdb_api_base_url', 'https://avdbapi.com/api.php/provide/vod'),
            'XVIDAPI' => ImportXvidVideos::DEFAULT_API_BASE,
        ];
        $queries = [
            'AVDBAPI' => AvdbImportController::API_SUMMARY_QUERY,
            'XVIDAPI' => ['ac' => 'list', 'at' => 'json', 'pagesize' => 1],
        ];
        $answers = [];
        $started = microtime(true);

        try {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (string $name): mixed => $pool->as($name)
                    ->timeout(self::BUDGET_SECONDS)
                    ->connectTimeout(self::BUDGET_SECONDS)
                    ->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'Mozilla/5.0'])
                    ->get($providers[$name], $queries[$name]),
                array_keys($providers)
            ));
        } catch (Throwable) {
            $responses = [];
        }

        $ms = (int) round((microtime(true) - $started) * 1000);

        foreach (array_keys($providers) as $name) {
            // A provider that does not answer in time comes back as an exception, not a response.
            $response = $responses[$name] ?? null;

            try {
                $data = $response instanceof Response ? $response->json() : null;
                $ok = $response instanceof Response && $response->successful() && is_array($data);
            } catch (Throwable) {
                $data = null;
                $ok = false;
            }

            $answers[$name] = ['ok' => $ok, 'ms' => $ms];

            if ($name === 'AVDBAPI') {
                $answers[$name]['summary'] = AvdbImportController::apiSummaryFrom($ok, $data);
            }
        }

        $down = array_keys(array_filter($answers, fn (array $answer): bool => ! $answer['ok']));

        return [
            'status' => $down === [] ? 'ok' : (count($down) === count($answers) ? 'danger' : 'warn'),
            'label' => $down === [] ? __('Video providers answer') : __(':providers did not answer', ['providers' => \App\Support\AdminText::list($down)]),
            'detail' => $down === [] ? null : __('Imports from there fail until it answers again. Nothing on your site is wrong.'),
            'data' => ['providers' => $answers],
            'action' => $down === [] ? null : self::action(__('See imports'), 'admin.avdb-import.index'),
        ];
    }

    /**
     * Does the saved Upload18 key work from this server? (The video host member uploads go through: upload18.to binds a
     * key to a whitelist of public IPs.) The answer comes from App\Http\Controllers\Admin\Upload18DiagnosticsController,
     * the site's one store of Upload18's /keyinfo answer (a day for a working key, ten minutes for no answer or for a fix
     * made on upload18.to), so this runs no network call unless that answer is due, and then for four seconds at most.
     * A save of the uploads settings drops this probe's answer (SettingsController), so Home follows a new key, address
     * or IPv4 switch at once. Never "danger": a key the owner has not set up yet stops member uploads but is no fault of
     * the site itself, so it is a warning with a link to fix it.
     */
    private static function upload18(): array
    {
        $result = Upload18DiagnosticsController::probeResult(
            Upload18DiagnosticsController::connection(new \App\Services\Upload18Service())
        );

        if (($result['status'] ?? '') !== 'ok') {
            $url = AdminNav::url(['route' => 'admin.settings.page', 'params' => ['page' => 'videos']], false);

            if ($url !== null) {
                $result['action'] = ['label' => __('Open Upload18 settings'), 'url' => $url];
            }
        }

        return $result;
    }

    /** Sizes of the folders on the Cache & storage page (each walk stops after the time budget). */
    private static function folders(): array
    {
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $folders = [];

        foreach (StorageController::folders() as $label => $path) {
            $folders[$label] = self::folderSize($path, $deadline);
        }

        $partial = in_array(true, array_column($folders, 'partial'), true);

        return [
            'status' => 'ok',
            'label' => __('Folder sizes'),
            'detail' => $partial ? __('Some folders hold too many files to count in a few seconds: their sizes are at least what is shown.') : null,
            'data' => ['folders' => $folders],
        ];
    }

    /**
     * The size of a folder, counted until the deadline (microtime): "partial" when it stopped early (the sizes are
     * then at least what is shown). Also used by the old admin's Cache & storage page and the Health check's Server tab,
     * which counted every file before answering (a big storage passed the time limit and answered 500).
     *
     * @return array{exists: bool, size: int, files: int, formatted_size: string, partial: bool}
     */
    public static function folderSize(string $path, float $deadline): array
    {
        if (! is_dir($path)) {
            return ['exists' => false, 'size' => 0, 'files' => 0, 'formatted_size' => '0 B', 'partial' => false];
        }

        $size = 0;
        $files = 0;
        $partial = false;

        try {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));

            foreach ($items as $item) {
                if ($item->isFile()) {
                    $size += (int) $item->getSize();
                    $files++;
                }

                if (($files & 255) === 0 && microtime(true) > $deadline) {
                    $partial = true;
                    break;
                }
            }
        } catch (Throwable) {
            // An unreadable folder counts what could be read.
        }

        return ['exists' => true, 'size' => $size, 'files' => $files, 'formatted_size' => StorageController::formatBytes($size), 'partial' => $partial];
    }

    /**
     * Scheduled tasks (schedule:list) and who started them in the last minutes: the system cron (running), or only the
     * site after page requests (they then wait for visitors: a warning), or nobody. The runs the site starts itself
     * never count as the cron (judge R1B-004: a site whose cron could not run still said "running").
     */
    private static function schedule(): array
    {
        $tasks = CronController::listScheduledTasks();
        $run = LaravelSchedulerCron::runStatus();
        $lastRun = max((int) $run['last_cron'], (int) $run['last_site']) ?: null;
        $cron = $run['source'] === 'cron';

        return [
            'status' => $tasks === [] ? 'off' : ($cron ? 'ok' : 'warn'),
            'label' => match ($run['source']) {
                'cron' => __('Scheduled tasks are running'),
                'site' => __('Scheduled tasks run only while people visit the site'),
                default => __('Scheduled tasks are not running'),
            },
            'detail' => match ($run['source']) {
                'cron' => null,
                'site' => __('Without visitors, daily imports and clean-ups start late or not at all. Add the cron line shown on the Scheduled tasks page.'),
                default => __('Daily imports and clean-ups will not start until this is fixed.'),
            },
            'data' => [
                'tasks' => $tasks,
                'count' => count($tasks),
                'last_run' => $lastRun !== null ? date(DATE_ATOM, $lastRun) : null,
                'source' => $run['source'],
                'last_cron_run' => $run['last_cron'] !== null ? date(DATE_ATOM, $run['last_cron']) : null,
                'last_site_run' => $run['last_site'] !== null ? date(DATE_ATOM, $run['last_site']) : null,
            ],
            'action' => $cron ? null : self::action(__('How to fix'), 'admin.cron.index'),
        ];
    }

    /** Redis: used by this site, and does it answer? */
    private static function redis(): array
    {
        $connection = (string) config('horizon.use', 'default');
        $used = in_array('redis', [config('cache.default'), config('queue.default'), config('session.driver')], true);
        $horizon = class_exists(\Laravel\Horizon\Horizon::class);

        if (! $used && ! $horizon) {
            return ['status' => 'off', 'label' => __('Redis is not used'), 'data' => ['used' => false, 'reachable' => null, 'horizon' => false]];
        }

        $reachable = self::redisAnswers($connection);

        return [
            // Only a site that keeps its cache, queue or sessions in Redis has a problem when it does not answer.
            'status' => $reachable ? 'ok' : ($used ? 'danger' : 'off'),
            'label' => $reachable ? __('Redis answers') : __('Redis does not answer'),
            'detail' => $reachable || ! $used ? null : __('The cache, queue or sessions are set to use Redis.'),
            'data' => ['used' => $used, 'reachable' => $reachable, 'horizon' => $horizon && $reachable],
        ];
    }

    private static function redisAnswers(string $connection): bool
    {
        $config = (array) config('database.redis.'.$connection, []);
        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (int) ($config['port'] ?? 6379);

        // A closed port makes the Redis client wait several seconds: knock first, with the time budget.
        if (empty($config['url']) && ! str_starts_with($host, '/') && ! str_starts_with($host, 'unix:')) {
            $socket = @fsockopen($host, $port, $errno, $error, self::BUDGET_SECONDS);

            if ($socket === false) {
                return false;
            }

            fclose($socket);
        }

        try {
            Redis::connection($connection)->command('PING');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Private files under storage/ must never be downloadable (security plan S03): nginx with the web root at the project
     * folder and only a try_files rule hands them out. Unknown (the site cannot reach itself) shows nothing.
     */
    private static function storage(bool $fresh): array
    {
        return match (StorageExposureProbe::cached($fresh)) {
            StorageExposureProbe::EXPOSED => [
                'status' => 'danger',
                'label' => __('Private files of your site can be downloaded'),
                'detail' => __('The web server hands out files from storage/ (logs with password-reset links, backups, invoices).').' '.StorageExposureProbe::fix(),
                'action' => self::action(__('See details'), 'admin.preflight.index'),
            ],
            StorageExposureProbe::SAFE => ['status' => 'ok', 'label' => __('Private files are not reachable from the web')],
            default => ['status' => 'off', 'label' => __('Not checked: the site could not reach itself'), 'keep' => StorageExposureProbe::KEEP_UNKNOWN_SECONDS],
        };
    }

    private static function disk(): array
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());

        if (! is_numeric($total) || ! is_numeric($free) || $total <= 0) {
            return ['status' => 'off', 'label' => __('Disk space is not known')];
        }

        $percent = (int) round((1 - $free / $total) * 100);

        return [
            'status' => $percent >= 95 ? 'danger' : ($percent >= 90 ? 'warn' : 'ok'),
            'label' => __('Disk :percent% used', ['percent' => $percent]),
            'detail' => $percent >= 90 ? __('Free some space or ask your host for more: uploads, imports and backups stop when the disk is full.') : null,
            'data' => ['percent' => $percent, 'free' => (int) $free, 'total' => (int) $total, 'free_formatted' => StorageController::formatBytes((int) $free)],
            'action' => $percent >= 90 ? self::action(__('Free up space'), 'admin.storage.index') : null,
        ];
    }

    private static function database(): array
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mysql' && $connection->getDriverName() !== 'mariadb') {
            return ['status' => 'off', 'label' => __('Database size is not known')];
        }

        $row = DB::selectOne(
            'SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes FROM information_schema.tables WHERE table_schema = ?',
            [$connection->getDatabaseName()]
        );
        $bytes = (int) ($row->bytes ?? 0);

        return [
            'status' => 'ok',
            'label' => __('Database :size', ['size' => StorageController::formatBytes($bytes)]),
            'data' => ['bytes' => $bytes, 'formatted' => StorageController::formatBytes($bytes)],
        ];
    }

    /** Can this site start PHP processes for background work (the scheduler's runs, imports)? Starts processes. */
    private static function php(): array
    {
        $path = CronController::findPhpBinary();
        $usable = PhpBinary::usable($path);
        // Which build was chosen (CLF-SCHED-01): a real command-line build is preferred; a non-CLI build (LiteSpeed's
        // lsphp) is a last choice that still works, and the detail says so (its output starts with the shebang line).
        $sapi = $usable ? PhpBinary::sapiOf($path) : null;
        $nonCli = $usable && $sapi !== null && $sapi !== 'cli';

        return [
            'status' => $usable ? 'ok' : 'warn',
            'label' => $usable ? __('PHP can run background work') : __('PHP cannot run background work'),
            'detail' => match (true) {
                ! $usable => __('Runs that start a PHP process (scheduled tasks, imports) fall back to slower ways; the host may block them.'),
                $nonCli => __('Using a non-command-line PHP build (:sapi); a command-line (CLI) build is preferred for scheduled tasks and the queue worker.', ['sapi' => $sapi]),
                default => null,
            },
            'data' => ['path' => $path, 'usable' => $usable, 'sapi' => $sapi],
        ];
    }

    /**
     * Is a newer AVDBCMS out? (Home's "AVDBCMS X.Y.Z is available"; nothing installs from here.) The answer of the
     * GitHub check that Tools > Updates shows too, asked with this probe's 3-second budget only when it holds no answer:
     * kept 12 hours, and for one hour when GitHub could not be asked (as ReleaseCheck keeps it). Never "danger": a check
     * that cannot run is no fault of the site, and a two-minute failure cache would spend the server's 60 GitHub
     * requests an hour.
     */
    private static function updates(): array
    {
        $answer = (new ReleaseCheck())->get(self::BUDGET_SECONDS);
        $state = (string) ($answer['state'] ?? 'error');
        $version = $answer['release']['version'] ?? null;
        $data = [
            'state' => $state,
            'current' => AppVersion::CURRENT,
            'version' => is_string($version) ? $version : null,
            'name' => $answer['release']['name'] ?? null,
            'published_at' => $answer['release']['published_at'] ?? null,
            'source' => $answer['source'] ?? null,
        ];

        if ($state === 'available' && is_string($version)) {
            return [
                'status' => 'warn',
                'label' => __('AVDBCMS :version is available', ['version' => $version]),
                'detail' => __('Your site runs AVDBCMS :version.', ['version' => AppVersion::CURRENT]),
                'data' => $data,
                'action' => self::action(__('See the update'), 'admin.updates.index'),
            ];
        }

        return [
            'status' => $state === 'current' ? 'ok' : 'off',
            'label' => ReleaseCheck::message($answer) ?? __('Your site is up to date.'),
            'data' => $data,
            'keep' => $state === 'error' ? 3600 : null,
        ];
    }

    /** The Health check's counts (the same report as its page). */
    private static function health(): array
    {
        $report = (array) app(PreflightController::class)->json()->getData(true);
        $counts = array_merge(['ok' => 0, 'warn' => 0, 'danger' => 0], (array) ($report['counts'] ?? []));
        $problems = (int) $counts['danger'];

        return [
            // Suggestions (warn) are listed on the Health check page; only problems need the administrator.
            'status' => $problems > 0 ? 'danger' : 'ok',
            'label' => $problems > 0
                ? trans_choice('The health check found 1 problem|The health check found :count problems', $problems, ['count' => $problems])
                : __('The health check found no problems'),
            'detail' => $problems > 0 ? __('Each problem comes with what to do about it.') : null,
            'data' => ['counts' => $counts],
            'action' => $problems > 0 ? self::action(__('See details'), 'admin.preflight.index') : null,
        ];
    }
}
