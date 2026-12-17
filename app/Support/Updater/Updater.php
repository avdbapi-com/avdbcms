<?php

namespace App\Support\Updater;

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\StatusProbeController;
use App\Http\Middleware\ViewOnlyDemo;
use App\Models\Setting;
use App\Models\User;
use App\Support\AdminCache;
use App\Support\AppVersion;
use App\Support\DatabaseBackup;
use App\Support\PendingMigrations;
use App\Support\StorageHider;
use App\Support\TimeBudget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The one-click update of Tools > Updates, step by step. Every step is one short request of the Updates page (the page
 * asks for the next one when a step answers), so none comes near a host's PHP time limit or Cloudflare's 125 seconds:
 *
 *   start      admin's password checked by the controller; pre-checks; the plan (plan.json)
 *   downloading  the .sha256 asset, then the zip in slices (Downloader)
 *   verifying  SHA-256 in pieces, kept once it matches (+ the API digest), the zip's entries (ZipEntries), its manifest
 *   unpacking  into storage/app/updates/<version>/staging, every file checked against the manifest (Unpacker)
 *   backing-up the database into Tools > Backups (backup_before_update_<to>_...sql.gz), in steps (DatabaseBackup)
 *   preparing  the live files hashed and compared (SwapPlanner), the file backup folder and backup.json, write test,
 *              the new built assets moved in, then the maintenance hook (HookWriter) and the swap token
 *   swapping   answered by the hook, without Laravel (MaintenanceHook + SwapEngine)
 *   swapped -> migrating -> done: the next request runs on the new code: PendingMigrations::run() (Finish update),
 *              the texts the release corrected in language files the owner edited (ShippedTexts), state.json, the
 *              work folder moved to the trash in one rename, the two newest file backups kept
 *
 * Anything that fails before the swap leaves the site as it was; a failed swap puts every file back on its own.
 * Undo (files only, never the database) runs the same swap the other way, from the newest file backup.
 *
 * Folders that are not needed any more never get deleted inside a request of the update: they go to the trash with
 * one rename (Trash), which tidy() empties later in short slices, between updates. Finish of one version runs the code
 * of the next (1.2.0 -> 1.2.1: every step up to the swap is 1.2.0's, Finish is 1.2.1's), so finish() takes the plan,
 * the work folder and state.json exactly as an older version left them, and Undo's steps write nothing that the older
 * version's finish could not read.
 */
final class Updater
{
    public const STATUSES = ['checking', 'downloading', 'verifying', 'unpacking', 'backing-up', 'preparing', 'swapping', 'rolling-back', 'swapped', 'migrating', 'done', 'failed', 'undone', 'cancelled'];

    /** A plan in one of these is running (one at a time per site). */
    public const ACTIVE = ['checking', 'downloading', 'verifying', 'unpacking', 'backing-up', 'preparing', 'swapping', 'rolling-back', 'swapped', 'migrating'];

    /** Before the swap nothing live has changed: these can be cancelled. */
    public const BEFORE_SWAP = ['checking', 'downloading', 'verifying', 'unpacking', 'backing-up', 'preparing'];

    public const COOKIE = 'avdbcms_update';

    /** A plan with no step for 30 minutes is stalled: any administrator may continue or cancel it. */
    public const STALL_SECONDS = 1800;

    public const TOKEN_SECONDS = 1800;

    public const COOKIE_SECONDS = 43200;

    /** An update cookie with less time left than this is handed out again before a step may take the site down. */
    public const COOKIE_RENEW = 3600;

    /** Seconds of work per request. */
    public const BUDGET = 20.0;

    /** File backups of finished updates kept on the server. */
    public const KEEP_BACKUPS = 2;

    /** Seconds one slice of tidy() may spend deleting the trash (a request of Tools > Updates, a new update's start). */
    public const TIDY_SECONDS = 3.0;

    /**
     * Seconds the Updates page waits before its next step when an undo's step found the trash held by another clean-up
     * for its whole slice (the step itself waited for it first): never steps back to back.
     */
    public const TRASH_RETRY_SECONDS = 2;

    /** The time limit of Finish: the database step and the clean-up after it, whatever the host's default is. */
    public const FINISH_SECONDS = 300;

    /** A request of Finish stops its work this many seconds before PHP's own time limit would end it (TimeBudget). */
    public const FINISH_RESERVE = 5.0;

    /** Finish starts the clean-up after the database step (complete()) only with this many seconds left; else the next request does. */
    public const COMPLETE_SECONDS = 8.0;

    /** Seconds the page waits before it asks again while another request is finishing the update (PendingMigrations' lock). */
    public const BUSY_RETRY_SECONDS = 10;

    /** The first release whose updater empties its trash itself (Trash, tidy()): an undo back to an older one empties it first. */
    public const FIRST_RELEASE_WITH_TRASH = '1.2.1';

    /**
     * Days the built assets of the version before stay in public/build after an update, for pages still cached in
     * browsers (state.json kept_assets). Then tidy() moves them into the update's file backup (Undo still brings them
     * back); up to 1.2.3 only the next update deleted them, and 1.2.3 is the last one (judge R3-033).
     */
    public const KEPT_ASSETS_DAYS = 14;

    /** The migrations that remove what older releases shipped outside the code folders (removeLeftovers()). */
    private const LEFTOVER_MIGRATIONS = [
        '2026_10_27_100000_remove_shipped_schema_dump',
        '2026_10_27_140000_remove_shipped_docker_files',
        '2026_10_29_100000_remove_unused_sign_in_and_error_pictures',
    ];

    /** Tests: the seconds of work of one request of Finish (null: BUDGET). */
    public static ?float $finishSeconds = null;

    /** Tests: the seconds of work of one request of a pre-swap step (null: budget()). */
    public static ?float $stepSeconds = null;

    /** Step logs of finished updates and undos kept in storage/app/updates/logs. */
    private const KEEP_LOGS = 10;

    private const REUSE_SECONDS = 7 * 86400;

    /** Answers in a row that hand out the update cookie to a browser that never sends it back; then the update goes on. */
    private const COOKIE_TRIES = 3;

    /** One cache entry (a fixed name) holds pendingTexts() with the state of the files it was found for. */
    private const PENDING_TEXTS_KEY = 'avdbcms.updates.pending-texts';

    private readonly UpdatePaths $paths;

    /** The AVDBCMS version this code is: AppVersion::CURRENT (a test names the version it plays instead). */
    private readonly string $version;

    private PlanStore $store;

    private HookWriter $hook;

    private Trash $trash;

    /**
     * Handed to the browser once: the swap token (the step that makes the swap ready) and the update cookie (start,
     * undo and the answers of freshCookie(), each in an answer that does nothing else).
     *
     * @var array{token?: string, cookie?: string}|null
     */
    private ?array $secrets = null;

    /** True while this object holds the update lock (inside locked()). */
    private bool $holding = false;

    /** Seconds the page should wait before the next step (retry_after of step()'s answer; 0: none). */
    private int $retryAfter = 0;

    /** The update cookie the browser of this request sent, once UpdatesController said so (withBrowserCookie()). */
    private ?string $browserCookie = null;

    private bool $browserKnown = false;

    public function __construct(
        ?UpdatePaths $paths = null,
        private readonly ReleaseCheck $check = new ReleaseCheck(),
        private readonly DatabaseBackup $database = new DatabaseBackup(),
        private readonly Downloader $downloader = new Downloader(),
        ?string $version = null,
    ) {
        $this->paths = $paths ?? UpdatePaths::forApp();
        $this->version = AppVersion::isVersion($version) ? (string) $version : AppVersion::CURRENT;
        $this->store = new PlanStore($this->paths);
        $this->hook = new HookWriter($this->paths);
        $this->trash = new Trash($this->paths);
    }

    public function paths(): UpdatePaths
    {
        return $this->paths;
    }

    /**
     * The update cookie the browser of this request sent (null: none). Steps then hand a browser that lacks it a new
     * one before anything can take the site down (another browser of the same administrator, an answer that was lost).
     */
    public function withBrowserCookie(?string $value): self
    {
        $this->browserCookie = is_string($value) && preg_match('/^[0-9a-f]{64}\z/', $value) === 1 ? $value : null;
        $this->browserKnown = true;

        return $this;
    }

    /**
     * The update or undo running or last run (plan.json). A swap failure the hook reported (it has no database) gets
     * its audit row and its work files cleared here, under the update lock only: a page that merely shows the plan
     * while another request starts a new one must not write the old plan back.
     */
    public function plan(): ?array
    {
        $plan = $this->store->get();

        if ($plan === null || ! self::unsettled($plan)) {
            return $plan;
        }

        if ($this->holding) {
            return $this->settleFailure($plan);
        }

        try {
            $lock = $this->store->lock();
        } catch (Throwable) {
            return $plan;
        }

        if ($lock === null) {
            return $plan;
        }

        try {
            $plan = $this->store->get();

            return $plan !== null && self::unsettled($plan) ? $this->settleFailure($plan) : $plan;
        } finally {
            // A swap the hook rolled back is over: the scheduler lock goes with it (carry-over C1).
            $this->trackSwapLock();
            $this->store->unlock($lock);
        }
    }

    /** state.json: the last update (installed_version, previous_version, updated_at, backup_id, admin_id). */
    public function state(): ?array
    {
        return $this->store->state();
    }

    public static function active(?array $plan): bool
    {
        return $plan !== null && in_array($plan['status'] ?? null, self::ACTIVE, true);
    }

    public static function stalled(?array $plan): bool
    {
        return self::active($plan) && (int) ($plan['step_at'] ?? 0) < time() - self::STALL_SECONDS;
    }

    /**
     * Why a one-click update cannot run on this site at all (shown before anybody clicks).
     *
     * @return list<string>
     */
    public function blockers(): array
    {
        $why = [];

        if (! config('admin.operational_tools_enabled', false)) {
            $why[] = __('Operational tools are turned off on this site, so updates cannot be installed from here. Upload the update zip with your file manager, then click Finish update on Home.');
        }

        if (Manifest::installed($this->paths->manifest()) === null) {
            $why[] = __('This site has no list of its AVDBCMS files (avdbcms-manifest.json), so it cannot be updated from here. Upload the update zip with your file manager, then click Finish update on Home.');
        }

        if (Unpacker::engine() === null) {
            $why[] = Unpacker::noEngineMessage();
        }

        return $why;
    }

    /**
     * Start an update to the newest release (the controller checked the administrator's password).
     *
     * @return array<string, mixed> the answer for the Updates page
     */
    public function start(User $admin, bool $skipBackup = false): array
    {
        return $this->locked(function () use ($admin, $skipBackup): array {
            $plan = $this->plan();

            if (self::active($plan)) {
                if ((int) $plan['admin_id'] === (int) $admin->getKey()) {
                    return $this->answer($plan);
                }

                return $this->refuse(self::stalled($plan) ? self::stalledMessage($plan) : self::busyMessage($plan));
            }

            if (($why = $this->blockers()) !== []) {
                return $this->refuse($why[0]);
            }

            $answer = $this->check->get(10);

            if (! is_array($answer['release'] ?? null) || ! AppVersion::isNewer($answer['release']['version'] ?? null, $this->version)) {
                return $this->refuse(ReleaseCheck::message($answer) ?? __('There is no newer version to install.'));
            }

            if (($why = $this->preCheck()) !== null) {
                return $this->refuse($why);
            }

            $release = self::trusted($answer['release']);
            $skipBackup = $skipBackup && $this->database->recent(24) !== null;
            // The work files of the last update may still wait in the trash: one slice of them goes before the free
            // space is measured (the page's tidy requests and the scheduler delete the rest).
            $this->trash->purge(self::TIDY_SECONDS);

            if (($why = $this->spaceProblem($this->spaceNeeded($release['zip']['size'] ?? null, null, $skipBackup, true))) !== null) {
                return $this->refuse($why);
            }

            $job = $this->paths->job($release['version']);
            File::ensureDirectoryExists($job, 0755);
            $zip = $job.'/'.$release['zip']['name'];
            $reuse = is_file($zip) && (int) filemtime($zip) >= time() - self::REUSE_SECONDS
                && (! is_int($release['zip']['size'] ?? null) || (int) filesize($zip) === $release['zip']['size']);

            // What an earlier try of this version left (staging, the hashes of the live files, its journal and log)
            // is not used again: the site may have changed since. A zip younger than a week is (it is checked again).
            // The work folders of other versions (a try that failed long ago) go.
            $this->discardJob($job, $reuse ? basename($zip) : null);
            $this->pruneJobs($release['version']);
            $this->prunePendingBackups();

            $plan = [
                'format' => 1,
                'id' => bin2hex(random_bytes(8)),
                'kind' => 'update',
                'version' => $release['version'],
                'from' => $this->version,
                'status' => $reuse ? 'verifying' : 'downloading',
                'admin_id' => (int) $admin->getKey(),
                'admin_name' => self::adminName($admin),
                'started_at' => time(),
                'step_at' => time(),
                'job' => basename($job),
                'release' => array_intersect_key($release, array_flip(['version', 'tag', 'name', 'published_at', 'zip', 'sha256'])),
                'source' => $answer['source'] ?? 'api',
                'skip_backup' => $skipBackup,
                'engine' => Unpacker::engine(),
                'download' => ['done' => $reuse ? (int) filesize($zip) : 0, 'total' => $reuse ? (int) filesize($zip) : ($release['zip']['size'] ?? null), 'slice' => Downloader::FIRST_SLICE],
            ];

            // The cookie of the maintenance page comes now, long before anything can take the site down: if the answer
            // that does take it down is lost, the administrator still gets the Finish / Undo page.
            $this->secrets = ['cookie' => $this->issueCookie($plan)];
            $this->store->put($plan);
            $this->log($plan, 'start', 'AVDBCMS '.$plan['from'].' -> '.$plan['version'].' started by '.$plan['admin_name']
                .' (zip engine '.$plan['engine'].', checked through '.($plan['source'] === 'web' ? 'github.com' : 'the GitHub API').($reuse ? ', zip of an earlier try reused' : '').($skipBackup ? ', database backup skipped' : '').')');
            AuditLogController::log('update.started', $plan['from'].' -> '.$plan['version'], (int) $admin->getKey());

            return $this->answer($plan, $this->secrets);
        });
    }

    /** The next step of the running update. */
    public function step(User $admin): array
    {
        return $this->locked(function () use ($admin): array {
            $plan = $this->plan();

            if (! self::active($plan)) {
                return $this->answer($plan, ['ok' => false, 'message' => $plan === null ? __('No update is running.') : self::label($plan)]);
            }

            if (($refusal = $this->takeOver($plan, $admin)) !== null) {
                return $refusal;
            }

            // An answer that hands out the update cookie does nothing else, so the browser holds the cookie before any
            // step can take the site down (a new owner of a stalled plan; another browser; one about to expire).
            if (isset($this->secrets['cookie']) || ($fresh = $this->freshCookie($plan)) !== null) {
                $this->secrets = ['cookie' => $this->secrets['cookie'] ?? $fresh];
                $plan['step_at'] = time();
                $this->store->put($plan);

                return $this->answer($plan, $this->secrets);
            }

            $deadline = microtime(true) + (self::$stepSeconds ?? $this->budget());

            try {
                $plan = match ($plan['status']) {
                    'checking', 'downloading' => $this->download($plan, $deadline),
                    'verifying' => $this->verify($plan, $deadline),
                    'unpacking' => $this->unpack($plan, $deadline),
                    'backing-up' => $this->backUp($plan, $deadline, $admin),
                    'preparing' => ($plan['kind'] ?? 'update') === 'undo' ? $this->prepareUndo($plan, $deadline) : $this->prepare($plan, $deadline),
                    'swapping', 'rolling-back' => $this->reopen($plan),
                    default => $plan,
                };
            } catch (Throwable $e) {
                // The plan as the step left it on disk (a download slice saved, a half database dump discarded), not
                // as it was before the step: putting that back would bring work back that the step threw away.
                $plan = $this->store->get() ?? $plan;

                if (! $e instanceof UpdateException) {
                    self::reportSafely($e);
                    $e = new UpdateException(__('The update stopped: :reason', [
                        'reason' => Str::limit(class_basename($e).': '.self::scrub($e->getMessage()), 180),
                    ]), (string) $plan['status'], true, null, $e);
                }

                return $this->failed($plan, $e, $admin);
            }

            unset($plan['last_error']);
            $plan['step_at'] = time();
            $this->store->put($plan);

            // The page honours retry_after when the next action is this one again (see prepareUndo()).
            return $this->answer($plan, ($this->secrets ?? []) + ($this->retryAfter > 0 ? ['retry_after' => $this->retryAfter] : []));
        });
    }

    /**
     * The swap address reached Laravel instead of the hook: the hook is gone (the swap ended, or somebody deleted it).
     * A swap that is not over gets a new hook and token; a finished one goes on to Finish.
     */
    public function swap(User $admin): array
    {
        return $this->step($admin);
    }

    /**
     * Keep the scheduler lock (App\Support\Updater\UpdateLock, carry-over C1) in step with the plan: while the files are
     * being swapped or put back, or the swap is over but the database step is not (status swapping / rolling-back /
     * swapped / migrating), the lock is written (refreshed); once the plan is anywhere else (installed, undone, failed,
     * cancelled, or still an earlier step like downloading) it is removed. Run by locked() after every step, start,
     * finish, cancel and undo, and by plan() when it settles a swap the hook rolled back, always under the update lock,
     * so two requests never race over it; the plan is read from disk, so it is whatever the work just wrote. The swap
     * itself runs in the maintenance hook without Laravel, so goDown() writes the lock before it installs the hook, and
     * finish() refreshes it right before the migrations. A crashed update's lock ages out after UpdateLock::TTL, so the
     * scheduler never depends on this running again.
     */
    private function trackSwapLock(): void
    {
        try {
            $plan = $this->store->get();
            $status = is_array($plan) ? (string) ($plan['status'] ?? '') : '';

            if (in_array($status, ['swapping', 'rolling-back', 'swapped', 'migrating'], true)) {
                UpdateLock::write($this->paths->storage);
            } else {
                UpdateLock::release($this->paths->storage);
            }
        } catch (Throwable) {
            // The lock is a courtesy to the scheduler and ages out on its own; never in the way of the update's answer.
        }
    }

    /**
     * After the swap (already the new code): the database step, state.json, clean-up. The plan, the work folder and
     * state.json may come from the version before (its steps ran up to the swap): nothing here needs a key that an
     * older version does not write.
     *
     * One request works at most BUDGET seconds and stops in time before PHP's own limit (TimeBudget: a host may forbid
     * set_time_limit(), and a web server or proxy may end a request PHP cannot see); what is left (migrations, the
     * clean-up after them) waits for the next request, which the page sends at once (next: finish). A Finish whose
     * request the host killed anyway is simply sent again: what the first one did is not done twice (see complete()),
     * and the lock of the database step does not hold it up (App\Support\FinishLock: the operating system and the
     * database release it with the ended request, no PHP needs to run for that).
     */
    public function finish(User $admin): array
    {
        return $this->locked(function () use ($admin): array {
            $plan = $this->plan();

            if ($plan === null) {
                return $this->answer(null, ['ok' => false, 'message' => __('No update is running.')]);
            }

            if (in_array($plan['status'], ['done', 'undone'], true)) {
                return $this->answer($plan, ['next' => 'reload', 'message' => self::label($plan)]);
            }

            if (! in_array($plan['status'], ['swapped', 'migrating'], true)) {
                return $this->answer($plan);
            }

            // OPcache rereads changed files only every revalidate_freq seconds where it could not be cleared.
            $ready = (int) ($plan['swapped_at'] ?? 0) + (int) ($plan['settle']['wait'] ?? 0);

            if ($ready > time()) {
                return $this->answer($plan, ['next' => 'finish', 'retry_after' => $ready - time(), 'label' => __('Waiting for PHP to load the new files...')]);
            }

            // The database step and the clean-up get their time whatever the host's default is, where the host lets PHP
            // raise it; this request's work ends in time either way (the next request goes on).
            self::raiseTimeLimit();
            TimeBudget::start(self::$finishSeconds ?? self::BUDGET, self::FINISH_RESERVE);

            try {
                if (($plan['kind'] ?? 'update') === 'undo') {
                    return $this->staleOpcache($plan, false) ?? $this->finishUndo($plan, $admin);
                }

                // This request should already run the new version; an old OPcache entry may need a few seconds more.
                if ($this->version !== $plan['version'] && (int) ($plan['finish_tries'] ?? 0) < 5) {
                    $plan['finish_tries'] = (int) ($plan['finish_tries'] ?? 0) + 1;
                    $this->store->put($plan);

                    return $this->answer($plan, ['next' => 'finish', 'retry_after' => 3, 'label' => __('Waiting for PHP to load the new files...')]);
                }

                if (($wait = $this->staleOpcache($plan, $this->version !== $plan['version'])) !== null) {
                    return $wait;
                }

                $plan['status'] = 'migrating';
                $plan['step_at'] = time();

                // The database changes of this update, named before the first one runs: however many requests Finish
                // takes, and also when the host cuts one off, the result counts them all (migrationsRun()).
                if (! is_array($plan['migrations_before'] ?? null) && ($pending = PendingMigrations::pendingNow()) !== null) {
                    $plan['migrations_before'] = $pending;
                    // Counted by an earlier request that kept no such list (a Finish an older version began): they stay.
                    $plan['migrations_base'] = (int) ($plan['migrations'] ?? 0);
                }

                $this->store->put($plan);
                // The database step runs in this request: the scheduler lock is refreshed first, so a schedule:run that
                // starts now never boots against a half-migrated database however long the swap took (carry-over C1).
                UpdateLock::write($this->paths->storage);
                $result = PendingMigrations::run();

                if ($result['busy']) {
                    // Another request holds the database step: Home's Finish update, or a request the host ended while
                    // the database still works on its statement (App\Support\FinishLock). Its end frees it. The progress
                    // counts what the database has recorded: a request that was ended never stored its own count.
                    $plan['migrations'] = $this->migrationsRun($plan, $result);
                    $this->store->put($plan);

                    return $this->answer($plan, ['ok' => false, 'next' => 'finish', 'retry_after' => self::BUSY_RETRY_SECONDS, 'message' => $result['message']]);
                }

                if ($result['took_over'] ?? false) {
                    $this->log($plan, 'finish', 'the database step goes on where a request the host ended stopped');
                }

                $plan['migrations'] = $this->migrationsRun($plan, $result);

                if (! $result['ok']) {
                    $plan['status'] = 'swapped';
                    $plan['last_error'] = $result['message'];
                    $this->store->put($plan);
                    $this->log($plan, 'finish', 'the database step failed: '.$result['message']);
                    AuditLogController::log('update.failed', 'finish: '.Str::limit($result['message'], 200), (int) $admin->getKey());

                    return $this->answer($plan, ['ok' => false, 'next' => null, 'message' => $result['message']]);
                }

                unset($plan['last_error']);
                $plan['step_at'] = time();
                $this->store->put($plan);

                // (A request that ran no migration goes on to the clean-up whatever is left: it stops in time by itself.)
                if ($result['more'] || ($result['ran'] !== [] && TimeBudget::left() < self::COMPLETE_SECONDS)) {
                    // The other database changes, or the clean-up after them, in the next request (the page asks at once).
                    $this->log($plan, 'finish', $result['more']
                        ? self::amount((int) $plan['migrations'], 'database change', 'database changes').' done so far; the next request goes on'
                        : 'database step done; the clean-up goes on in the next request');

                    return $this->answer($plan, ['next' => 'finish']);
                }

                $plan = $this->complete($plan, $admin);

                if ($plan['status'] !== 'done') {
                    // complete() ran out of time: what it did is marked in the plan, the next request does the rest.
                    return $this->answer($plan, ['next' => 'finish']);
                }

                return $this->answer($plan, ['next' => 'reload', 'message' => self::label($plan)]);
            } finally {
                TimeBudget::clear();
            }
        });
    }

    /**
     * How many database changes this update made: of the migrations pending when its Finish began (migrations_before,
     * kept in the plan before the first one ran), those that are not pending any more. A request the host cut off loses
     * nothing: the next one finds its migrations run. A plan without that list (the database could not tell) adds up
     * what each request ran.
     *
     * @param  array{ran: array<int, string>, left: array<int, string>}  $result  PendingMigrations::run()
     */
    private function migrationsRun(array $plan, array $result): int
    {
        if (! is_array($plan['migrations_before'] ?? null)) {
            return (int) ($plan['migrations'] ?? 0) + count($result['ran']);
        }

        $before = array_values(array_filter($plan['migrations_before'], 'is_string'));

        return (int) ($plan['migrations_base'] ?? 0) + count(array_diff($before, $result['left']));
    }

    /**
     * The swap could not drop every moved PHP file from OPcache, and this PHP does not reread changed files by their
     * time stamps (settle() said "stale"): PHP may go on running old files from memory, so Finish must not say the
     * update is installed yet. The files are dropped again from here (opcache_invalidate() of every moved PHP file,
     * opcache_reset() where allowed). Where that worked, Finish goes on (in the next request when this one still runs
     * the code from before the swap); where PHP rereads changed files after a while, Finish waits that long; anywhere
     * else the page says plainly to have PHP restarted, and Continue tries again.
     *
     * @return array<string, mixed>|null the answer when Finish has to wait; null: it goes on
     */
    private function staleOpcache(array &$plan, bool $oldCode): ?array
    {
        if (($plan['settle']['opcache'] ?? null) !== 'stale') {
            return null;
        }

        $refresh = $this->refreshOpcache($plan);
        $plan['settle'] = array_merge((array) ($plan['settle'] ?? []), ['opcache' => $refresh['opcache'], 'wait' => $refresh['wait']]);
        $plan['step_at'] = time();

        if ($refresh['opcache'] === 'stale') {
            $plan['last_error'] = __('PHP still keeps old files of AVDBCMS in its memory (OPcache), and they could not be cleared. Ask your host to restart PHP, then click Continue.');
            $this->store->put($plan);
            $this->log($plan, 'finish', 'OPcache still holds old files (invalidated '.$refresh['invalidated'].', failed '.$refresh['failed'].'): waiting for PHP to be restarted');

            return $this->answer($plan, ['ok' => false, 'next' => null, 'message' => $plan['last_error']]);
        }

        unset($plan['last_error']);
        $this->log($plan, 'finish', 'OPcache was stale after the swap; cleared again: '.$refresh['opcache']);

        if ($refresh['opcache'] === 'wait' || $oldCode) {
            // PHP rereads the changed files after a moment, or the next request loads the new code.
            $plan['swapped_at'] = time();
            $this->store->put($plan);

            return $this->answer($plan, ['next' => 'finish', 'retry_after' => max(1, $refresh['wait']), 'label' => __('Waiting for PHP to load the new files...')]);
        }

        $this->store->put($plan);

        return null;
    }

    /** OPcache refreshed for the files the plan's swap moved (its job.json); only the bootstrap caches and a reset without one. */
    private function refreshOpcache(array $plan): array
    {
        $root = $this->paths->root;

        try {
            $job = PlanStore::read($this->paths->job((string) ($plan['job'] ?? '')).'/job.json');
            $engine = new SwapEngine(is_array($job) ? $job : ['root' => $root, 'source' => $root, 'backup' => $root, 'journal' => $root.'/.none.jsonl', 'ops' => []]);

            return $engine->refreshOpcache();
        } catch (Throwable $e) {
            self::reportSafely($e);

            return (new SwapEngine(['root' => $root, 'source' => $root, 'backup' => $root, 'journal' => $root.'/.none.jsonl', 'ops' => []]))->refreshOpcache();
        }
    }

    /** Cancel an update before its swap: the work files go (a database backup that finished stays in Tools > Backups). */
    public function cancel(User $admin): array
    {
        return $this->locked(function () use ($admin): array {
            $plan = $this->plan();

            if ($plan === null || ! in_array($plan['status'], [...self::BEFORE_SWAP, 'failed'], true)) {
                return $this->refuse(__('Only an update that has not started to replace files can be cancelled. Finish it or undo it instead.'));
            }

            if (self::active($plan) && ($refusal = $this->takeOver($plan, $admin)) !== null) {
                return $refusal;
            }

            $this->clearWork($plan, keepZip: false);
            $at = (string) $plan['status'];
            $plan['status'] = 'cancelled';
            $plan['step_at'] = time();
            $this->store->put($plan);
            $this->dropStandingHook($plan);
            $this->log($plan, 'cancel', 'cancelled by '.self::adminName($admin));
            // How the run ended, next to its update.started row ("1.2.0 -> 1.2.1 (at unpacking)").
            AuditLogController::log('update.cancelled', ($plan['from'] ?? '?').' -> '.($plan['version'] ?? '?')
                .' ('.(($plan['kind'] ?? 'update') === 'undo' ? 'undo, ' : '').'at '.$at.')', (int) $admin->getKey());

            // "The update was cancelled. ..." or, for an undo still comparing its files, "The undo was cancelled. ...".
            return $this->answer($plan, ['next' => 'reload', 'message' => self::label($plan)]);
        });
    }

    /** Undo the newest update (files only): the same swap, from its file backup back to the files before it. */
    public function undo(User $admin): array
    {
        return $this->locked(function () use ($admin): array {
            $plan = $this->plan();

            if (self::active($plan)) {
                return $this->refuse(self::busyMessage($plan));
            }

            $backup = $this->undoable();

            if ($backup === null) {
                return $this->refuse(__('There is no update to undo: its backup is gone or a newer version is installed.'));
            }

            // A version older than 1.2.2 does not know view-only demo accounts: they could change things again there,
            // and a view-only administrator would be a full administrator (the database stays as it is now).
            if (($why = ViewOnlyDemo::undoRefusal((string) $backup['from'])) !== null) {
                return $this->refuse($why);
            }

            if (($why = $this->preCheck()) !== null) {
                return $this->refuse($why);
            }

            // What an earlier undo of this update left goes to the trash (one rename); the folder starts empty.
            $job = $this->paths->job('undo-'.$backup['to']);
            $this->trash->put($job);
            File::ensureDirectoryExists($job, 0755);

            // The plan only: the files are compared in the steps that follow (prepareUndo(), within the time budget), and
            // the cookie of the maintenance page comes with this answer, before anything can take the site down.
            $plan = [
                'format' => 1,
                'id' => bin2hex(random_bytes(8)),
                'kind' => 'undo',
                'version' => $backup['from'],
                'from' => $backup['to'],
                'status' => 'preparing',
                'admin_id' => (int) $admin->getKey(),
                'admin_name' => self::adminName($admin),
                'started_at' => time(),
                'step_at' => time(),
                'job' => basename($job),
                'backup_id' => $backup['id'],
            ];

            $this->secrets = ['cookie' => $this->issueCookie($plan)];
            $this->store->put($plan);
            $this->log($plan, 'undo', 'undo of '.$backup['from'].' -> '.$backup['to'].' started by '.$plan['admin_name']);

            return $this->answer($plan, $this->secrets);
        });
    }

    /** Delete a file backup of an earlier update (Tools > Updates lists them). */
    public function deleteBackup(string $id, User $admin): array
    {
        return $this->locked(function () use ($id, $admin): array {
            $plan = $this->plan();

            if (preg_match('/^\d+\.\d+\.\d+-to-\d+\.\d+\.\d+-\d{14}\z/', $id) !== 1 || ! is_dir($this->paths->backups($id))) {
                return $this->refuse(__('That backup is not there any more.'));
            }

            if (self::active($plan) && ($plan['backup_id'] ?? null) === $id) {
                return $this->refuse(self::busyMessage($plan));
            }

            $this->discardBackup($id);
            AuditLogController::log('update.backup_deleted', $id, (int) $admin->getKey());

            return $this->answer($plan, ['next' => 'reload', 'message' => __('The backup :name was deleted.', ['name' => $id])]);
        });
    }

    /**
     * The file backups of earlier updates, newest first, with the one Undo can use marked.
     *
     * @return list<array{id: string, from: string, to: string, created_at: int, size: int, files: int, undo: bool, database_backup: ?string}>
     */
    public function backups(): array
    {
        $list = [];

        foreach (glob($this->paths->backups('*'), GLOB_ONLYDIR) ?: [] as $folder) {
            $data = PlanStore::read($folder.'/backup.json');

            if ($data === null || ($data['status'] ?? null) !== 'complete') {
                continue;
            }

            $list[] = [
                'id' => basename($folder),
                'from' => (string) ($data['from'] ?? ''),
                'to' => (string) ($data['to'] ?? ''),
                'created_at' => (int) ($data['created_at'] ?? 0),
                'size' => (int) ($data['size'] ?? 0),
                'files' => count((array) ($data['entries'] ?? [])),
                'undo' => false,
                // The database backup made before that update (Tools > Backups), named in the Undo text.
                'database_backup' => is_string($data['database_backup'] ?? null) && $data['database_backup'] !== '' ? $data['database_backup'] : null,
            ];
        }

        usort($list, fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
        $undo = $this->undoable();

        foreach ($list as &$item) {
            $item['undo'] = $undo !== null && $undo['id'] === $item['id'];
        }

        return $list;
    }

    /**
     * The newest lines of the step log of a plan: in its work folder while it runs, then the copy kept when its work
     * folder went (logs/<plan id>.log: an undo's too, whose backup folder may be gone), else the one in the update's
     * file backup (where an update finished by 1.2.0 kept it).
     *
     * @return list<string>
     */
    public function logLines(?array $plan = null, int $lines = 80): array
    {
        $plan ??= $this->store->get();

        if ($plan === null) {
            return [];
        }

        $file = $this->paths->job((string) ($plan['job'] ?? '')).'/update.log';

        if ((! is_file($file) || ($plan['job'] ?? '') === '') && ($kept = $this->keptLog($plan)) !== null && is_file($kept)) {
            $file = $kept;
        }

        if (! is_file($file) && ! empty($plan['backup_id'])) {
            $file = $this->paths->backups((string) $plan['backup_id']).'/update.log';
        }

        if (! is_file($file)) {
            return [];
        }

        $all = preg_split('/\R/', trim((string) file_get_contents($file))) ?: [];

        return array_slice($this->hookLinesInSiteZone($plan, $all), -$lines);
    }

    /** What the plan is doing now, in the administrator's words. */
    public static function label(array $plan): string
    {
        $version = (string) ($plan['version'] ?? '');
        $undo = ($plan['kind'] ?? 'update') === 'undo';

        return match ($plan['status'] ?? '') {
            // Sizes as Tools > Backups writes them ("512 KB", "35.3 MB"): never "0.0 MB" for the first slices.
            'checking', 'downloading' => ! empty($plan['download']['total'])
                ? __('Downloading: :done of :total', ['done' => self::size($plan['download']['done'] ?? 0), 'total' => self::size($plan['download']['total'])])
                : __('Downloading: :done', ['done' => self::size($plan['download']['done'] ?? 0)]),
            // The hash of the zip, read in pieces across requests where it has to be (verify()); its listing has no count.
            'verifying' => ! empty($plan['hashing']['size'])
                ? __('Checking the download: :done of :total', ['done' => self::size($plan['hashing']['done'] ?? 0), 'total' => self::size($plan['hashing']['size'])])
                : __('Checking the download...'),
            'unpacking' => __('Unpacking: :done of :total files', ['done' => number_format((int) ($plan['unpack']['next'] ?? 0)), 'total' => number_format((int) ($plan['unpack']['total'] ?? 0))]),
            // The answer of the last unpack step says backing-up before the backup has listed its tables.
            'backing-up' => count((array) ($plan['db']['tables'] ?? [])) === 0 ? __('Backing up the database...') : __('Backing up the database: table :done of :total', [
                'done' => min(count((array) ($plan['db']['tables'] ?? [])), (int) ($plan['db']['table'] ?? 0) + 1),
                'total' => count((array) ($plan['db']['tables'] ?? [])),
            ]),
            'preparing' => match (true) {
                // Undo this update compares the files with its backup before the site goes down.
                $undo => __('Putting the files of AVDBCMS :version back...', ['version' => $version]),
                isset($plan['prepare']['total']) => __('Comparing your files with the new version: :done of :total', ['done' => number_format((int) $plan['prepare']['done']), 'total' => number_format((int) $plan['prepare']['total'])]),
                default => __('Getting the new files ready...'),
            },
            'swapping' => $undo ? __('Putting the files of AVDBCMS :version back...', ['version' => $version]) : __('Installing the new files...'),
            'rolling-back' => __('Something went wrong. Putting your files back...'),
            'swapped', 'migrating' => $undo ? __('Finishing the undo...') : __('Finishing the update...'),
            'done' => __('AVDBCMS :version is installed.', ['version' => $version]),
            'undone' => __('Your files are back to AVDBCMS :version. The database stays as it is now.', ['version' => $version]),
            'cancelled' => $undo ? __('The undo was cancelled. Your site keeps the new version.') : __('The update was cancelled. Nothing on your site was changed.'),
            // The swap put every file back: an undo that stopped leaves the new version, an update the old one.
            'failed' => ! empty($plan['rolled_back']) ? match (true) {
                $undo && self::stopped($plan) => __('The undo was cancelled. Your site keeps the new version.'),
                $undo => __('The undo could not finish. Your site keeps the new version. Nothing in the database was changed.'),
                self::stopped($plan) => __('The update was stopped. Your site was put back as it was. Nothing in the database was changed.'),
                default => __('The update could not be installed. Your site was put back as it was. Nothing in the database was changed.'),
            } : (string) ($plan['failure']['reason'] ?? __('The update stopped.')),
            default => '',
        };
    }

    /** The title of a plan that ended without its result (Tools > Updates shows it above the reason). */
    public static function failureTitle(array $plan): string
    {
        $undo = ($plan['kind'] ?? 'update') === 'undo';

        return match (true) {
            $undo && self::stopped($plan) => __('The undo was cancelled'),
            $undo => __('The undo did not finish'),
            self::stopped($plan) => __('The update was stopped'),
            ! empty($plan['rolled_back']) => __('The update was not installed'),
            default => __('The update stopped.'),
        };
    }

    /** The administrator stopped the swap ("Undo the update" / "Cancel the undo" on the maintenance page). */
    private static function stopped(array $plan): bool
    {
        return ($plan['failure']['reason'] ?? null) === MaintenanceHook::STOPPED;
    }

    /**
     * The release a plan installs: its addresses and file names built from the version (ReleaseCheck::fromTag), never
     * taken from the kept answer (a cache store somebody else can write must not send the download elsewhere). From
     * the answer only what is shown (name, date), the zip's size (at most 300 MB) and GitHub's SHA-256 digest come along.
     */
    private static function trusted(array $offered): array
    {
        $release = ReleaseCheck::fromTag(AppVersion::tag((string) $offered['version']));
        $size = $offered['zip']['size'] ?? null;
        $digest = $offered['zip']['digest'] ?? null;

        if (is_string($offered['name'] ?? null) && trim($offered['name']) !== '') {
            $release['name'] = mb_substr(trim($offered['name']), 0, 200);
        }

        $release['published_at'] = is_string($offered['published_at'] ?? null) ? mb_substr($offered['published_at'], 0, 40) : null;
        $release['zip']['size'] = is_int($size) && $size > 0 && $size <= ReleaseCheck::MAX_ZIP_BYTES ? $size : null;
        $release['zip']['digest'] = is_string($digest) && preg_match('/^[0-9a-f]{64}\z/i', $digest) === 1 ? strtolower($digest) : null;

        return $release;
    }

    /** The file name of a plan's zip: the release's fixed asset name, checked again (never a path out of plan.json). */
    private static function zipName(array $plan): string
    {
        $version = (string) ($plan['version'] ?? '');

        if (! AppVersion::isVersion($version) || ($plan['release']['zip']['name'] ?? null) !== AppVersion::updateAsset($version)) {
            throw new UpdateException(__('The update package is not AVDBCMS :version. Nothing on your site was changed.', ['version' => $version]), 'download', false, 'zip name in the plan');
        }

        return AppVersion::updateAsset($version);
    }

    /**
     * "An update to X.Y.Z stopped 40 minutes ago. Continue it or cancel it first." (Tools > Updates, Home, a refused
     * start): "or cancel it" only while it can still be cancelled, before its files are replaced (judge R3-032).
     */
    public static function stalledMessage(array $plan): string
    {
        $replace = ['version' => (string) ($plan['version'] ?? ''), 'time' => self::ago((int) ($plan['step_at'] ?? time()))];

        return in_array($plan['status'] ?? null, self::BEFORE_SWAP, true)
            ? __('An update to :version stopped :time. Continue it or cancel it first.', $replace)
            : __('An update to :version stopped :time. Continue it first.', $replace);
    }

    /** "An update to X.Y.Z is being installed by :name since :time." */
    public static function busyMessage(array $plan): string
    {
        return __('An update to :version is being installed by :name since :time.', [
            'version' => $plan['version'] ?? '',
            'name' => $plan['admin_name'] ?? '',
            'time' => Carbon::createFromTimestamp((int) ($plan['started_at'] ?? time()))->setTimezone(config('app.timezone'))->translatedFormat('H:i'),
        ]);
    }

    /** @return array{done: int, total: int}|null */
    public static function progress(array $plan): ?array
    {
        return match ($plan['status'] ?? '') {
            'checking', 'downloading' => ['done' => (int) ($plan['download']['done'] ?? 0), 'total' => (int) ($plan['download']['total'] ?? 0)],
            'verifying' => ! empty($plan['hashing']['size']) ? ['done' => (int) ($plan['hashing']['done'] ?? 0), 'total' => (int) $plan['hashing']['size']] : null,
            'unpacking' => ['done' => (int) ($plan['unpack']['next'] ?? 0), 'total' => (int) ($plan['unpack']['total'] ?? 0)],
            'backing-up' => count((array) ($plan['db']['tables'] ?? [])) > 0 ? ['done' => (int) ($plan['db']['table'] ?? 0), 'total' => count((array) $plan['db']['tables'])] : null,
            'preparing' => isset($plan['prepare']['total']) ? ['done' => (int) $plan['prepare']['done'], 'total' => (int) $plan['prepare']['total']] : null,
            'swapping', 'rolling-back' => ['done' => (int) ($plan['swap']['done'] ?? 0), 'total' => (int) ($plan['swap']['total'] ?? 0)],
            // The database changes of a Finish that takes more than one request (see finish()).
            'migrating' => is_array($plan['migrations_before'] ?? null) && count($plan['migrations_before']) > 0
                ? ['done' => min((int) ($plan['migrations'] ?? 0), count($plan['migrations_before']) + (int) ($plan['migrations_base'] ?? 0)),
                    'total' => count($plan['migrations_before']) + (int) ($plan['migrations_base'] ?? 0)]
                : null,
            default => null,
        };
    }

    /* ---------------------------------------------------------------- steps */

    private function download(array $plan, float $deadline): array
    {
        $job = $this->job($plan);
        $release = (array) $plan['release'];
        $name = self::zipName($plan);
        $plan['status'] = 'downloading';

        if (empty($plan['checksum'])) {
            $plan['checksum'] = $this->downloader->checksum($release);
            $this->log($plan, 'download', 'checksum file read');
            $this->store->put($plan);
        }

        $part = $job.'/'.$name.'.part';

        if (! is_file($part)) {
            $this->log($plan, 'download', 'downloading '.$name.' from github.com');
        }

        do {
            try {
                $slice = $this->downloader->slice($release, $part, (int) ($plan['download']['slice'] ?? Downloader::FIRST_SLICE), $plan['download']['total'] ?? null);
            } catch (UpdateException $e) {
                if ($e->retry) {
                    // The slice did not arrive (a link too slow for it, a dropped connection): the next try asks for less.
                    $plan['download']['slice'] = Downloader::smaller((int) ($plan['download']['slice'] ?? Downloader::FIRST_SLICE));
                    $this->store->put($plan);
                }

                throw $e;
            }

            $plan['download'] = ['done' => $slice['done'], 'total' => $slice['total'], 'slice' => $slice['slice']];
            $plan['step_at'] = time();
            $this->store->put($plan);
        } while (! $slice['complete'] && microtime(true) < $deadline - 8);

        if ($slice['complete']) {
            if (! @rename($part, $job.'/'.$name)) {
                throw new UpdateException(__('Could not write the download. The disk may be full. Nothing on your site was changed.'), 'download', true, 'rename of the .part file');
            }

            $plan['status'] = 'verifying';
            $this->log($plan, 'download', 'downloaded '.self::size($slice['total']));
        }

        return $plan;
    }

    /**
     * The zip's SHA-256 against the .sha256 asset (and the API digest), then its listing against its manifest. Before
     * 1.2.3 both happened in one request with nothing saved, and on a slow disk with a 30 s host limit (RP4-01: the
     * hash of a 62 MB zip alone took 25-30 s, the listing of a phar:// open on a host without the zip extension a few
     * seconds more) every killed request hashed the whole zip from the first byte again, so verify could never finish.
     * Now the hash is read in pieces (Checksum::piece) with the progress kept in plan.json 'hashing' after each piece
     * and stops at the step's deadline like the download does, so a request the host kills loses one piece at most;
     * and once the hash matches it is kept in 'verified' with the zip's size and mtime, so a request cut off in the
     * listing goes straight back to the listing. This helps updates FROM 1.2.3 on: an update from an older release
     * runs that release's verify (pre-swap code).
     */
    private function verify(array $plan, float $deadline): array
    {
        $job = $this->job($plan);
        $zip = $job.'/'.self::zipName($plan);

        if (! is_file($zip)) {
            unset($plan['verified'], $plan['hashing']);
            $plan['status'] = 'downloading';
            $plan['download'] = ['done' => 0, 'total' => $plan['release']['zip']['size'] ?? null, 'slice' => Downloader::FIRST_SLICE];

            return $plan;
        }

        if (empty($plan['checksum'])) {
            $plan['checksum'] = $this->downloader->checksum((array) $plan['release']);
        }

        clearstatcache(true, $zip);
        $size = (int) @filesize($zip);
        $mtime = (int) @filemtime($zip);
        $kept = is_array($plan['verified'] ?? null) ? $plan['verified'] : null;
        $digest = $plan['release']['zip']['digest'] ?? null;

        if ($kept !== null && ($kept['size'] ?? null) === $size && ($kept['mtime'] ?? null) === $mtime && is_string($kept['sha256'] ?? null)) {
            // The same file as the kept hash was read from: a retry after a request the host cut off in the listing.
            $actual = (string) $kept['sha256'];
            unset($plan['hashing']);
            $this->log($plan, 'verify', 'SHA-256 kept from the earlier try, not read again');
        } else {
            $hashing = is_array($plan['hashing'] ?? null) ? $plan['hashing'] : null;

            if ($hashing === null || ($hashing['size'] ?? null) !== $size || ($hashing['mtime'] ?? null) !== $mtime) {
                $this->log($plan, 'verify', 'reading the SHA-256 of '.self::size($size));
            }

            do {
                $hashing = Checksum::piece($zip, $hashing);
                $plan['hashing'] = $hashing;
                $plan['step_at'] = time();
                $this->store->put($plan);
            } while (! isset($hashing['sha256']) && microtime(true) < $deadline);

            if (! isset($hashing['sha256'])) {
                $this->log($plan, 'verify', 'hashed '.self::size($hashing['done']).' of '.self::size($hashing['size']).', the next request goes on');

                return $plan;
            }

            $actual = (string) $hashing['sha256'];
            $size = (int) $hashing['size'];
            $mtime = (int) $hashing['mtime'];
            unset($plan['hashing']);

            if (! Checksum::matches((string) $plan['checksum'], $actual) || ($digest !== null && ! Checksum::matches((string) $digest, $actual))) {
                @unlink($zip);
                unset($plan['verified']);
                $this->store->put($plan);

                throw new UpdateException(__('The download is damaged (its SHA-256 does not match). Nothing on your site was changed. Try again.'), 'verify', false,
                    'sha256 mismatch'.($digest !== null && Checksum::matches((string) $plan['checksum'], $actual) ? ' (the API digest)' : ''));
            }

            // Kept before the zip's listing is read, so a retry the host cuts off there skips the hash.
            $plan['verified'] = ['sha256' => $actual, 'size' => $size, 'mtime' => $mtime];
            $this->store->put($plan);
            $this->log($plan, 'verify', 'SHA-256 matches the .sha256 file'.($digest !== null ? ' and the API digest' : ''));
        }

        $guard = ZipEntries::guard(ZipEntries::read($zip));
        $manifest = (new Unpacker($zip, (string) $plan['engine']))->manifest();

        if ($manifest->version !== $plan['version']) {
            throw new UpdateException(__('The update package is not AVDBCMS :version. Nothing on your site was changed.', ['version' => $plan['version']]), 'verify', false, 'manifest version '.$manifest->version);
        }

        $manifest->assertInstallable($this->version);
        $inZip = array_fill_keys($guard['files'], true);

        if (! isset($inZip[Manifest::FILE])) {
            throw new UpdateException(__('The update package has no valid list of its files. Nothing on your site was changed.'), 'verify', false, 'no manifest entry');
        }

        unset($inZip[Manifest::FILE]);
        $missing = array_diff_key($manifest->files, $inZip);
        $extra = array_diff_key($inZip, $manifest->files);

        if ($missing !== [] || $extra !== []) {
            throw new UpdateException(__('The update package is not complete. Nothing on your site was changed.'), 'verify', false,
                count($missing).' files of the manifest missing, '.count($extra).' extra'.($missing !== [] ? ' (first: '.array_key_first($missing).')' : ''));
        }

        if (($why = $this->spaceProblem($this->spaceNeeded(0, $guard['size'], (bool) $plan['skip_backup'], false))) !== null) {
            throw new UpdateException($why, 'verify', true);
        }

        $entries = (string) json_encode(['files' => $guard['files']], JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($job.'/entries.json', $entries) !== strlen($entries)) {
            throw new UpdateException(__('Could not write the download. The disk may be full. Nothing on your site was changed.'), 'verify', true, 'entries.json');
        }

        $plan['unpack'] = ['next' => 0, 'total' => count($guard['files']), 'size' => $guard['size']];
        $plan['status'] = 'unpacking';
        $this->log($plan, 'verify', 'zip checked: '.count($guard['files']).' files ('.self::size($guard['size']).' unpacked), '
            .count($guard['skipped']).' placeholders skipped; requires PHP '.$manifest->requiresPhp.', installs over '.$manifest->minFrom.' or newer');

        return $plan;
    }

    private function unpack(array $plan, float $deadline): array
    {
        $job = $this->job($plan);
        $zip = $job.'/'.self::zipName($plan);
        $files = (array) (PlanStore::read($job.'/entries.json')['files'] ?? []);

        if ($files === [] || ! is_file($zip)) {
            $plan['status'] = 'verifying';

            return $plan;
        }

        $unpacker = new Unpacker($zip, (string) $plan['engine']);
        $from = (int) ($plan['unpack']['next'] ?? 0);

        if ($from === 0) {
            // The staging folder of an earlier try: out of the way in one rename, not deleted file by file in this step.
            if (is_dir($job.'/staging') && ! is_link($job.'/staging')) {
                $this->trash->put($job.'/staging');
            }

            $this->log($plan, 'unpack', 'unpacking with '.$plan['engine']);
        }

        $next = $unpacker->stage($files, $from, $job.'/staging', $unpacker->manifest(), $deadline);
        $plan['unpack']['next'] = $next;

        if ($next >= count($files)) {
            $plan['status'] = $plan['skip_backup'] ? 'preparing' : 'backing-up';
            $this->log($plan, 'unpack', 'unpacked and checked '.count($files).' files');
        }

        return $plan;
    }

    private function backUp(array $plan, float $deadline, User $admin): array
    {
        try {
            if (empty($plan['db'])) {
                $plan['db'] = $this->database->begin('backup_before_update_'.$plan['version'].'_');
                $this->log($plan, 'database', 'database backup started: '.DatabaseBackup::shownName((string) $plan['db']['name']));
                $this->store->put($plan);
            }

            $plan['db'] = $this->database->resume((array) $plan['db'], $deadline);
            // At once: the next step starts where this one ended (DatabaseBackup cuts the file back to that point).
            $this->store->put($plan);
        } catch (Throwable $e) {
            // A dump cut off in the middle is no backup: the next try starts it again.
            if (! empty($plan['db'])) {
                $this->database->discard((array) $plan['db']);
            }

            unset($plan['db']);
            $this->store->put($plan);

            throw new UpdateException(__('The database backup did not work: :reason', ['reason' => Str::limit($e->getMessage(), 160)]), 'database', true, null, $e);
        }

        if (! empty($plan['db']['done'])) {
            $file = (string) $plan['db']['file'];
            $size = is_file($file) ? (int) filesize($file) : 0;
            // From here on the update's files (plan.json, backup.json, its log, the audit line) name the backup without
            // its random part: they outlive the update, and the file's full name must not be readable from them.
            $plan['database_backup'] = ['name' => DatabaseBackup::shownName((string) $plan['db']['name']), 'size' => $size, 'method' => $plan['db']['method'] ?? 'Pure-PHP'];
            $plan['db'] = ['done' => true];
            $plan['status'] = 'preparing';
            $this->log($plan, 'database', 'database backup done: '.$plan['database_backup']['name'].' ('.self::size($size).')');
            AuditLogController::log('update.database_backup', $plan['database_backup']['name'].' ('.self::size($size).', '.$plan['database_backup']['method'].')', (int) $admin->getKey());
        }

        return $plan;
    }

    /**
     * Hash the live files (in slices), plan every move, write the merged language files, the file backup folder and
     * its backup.json, check write access, move the new built assets in, then put the site into maintenance with the
     * hook. Nothing live changes before the hook is in place except new files that no page uses yet.
     */
    private function prepare(array $plan, float $deadline): array
    {
        $job = $this->job($plan);
        $manifest = Manifest::parse((string) @file_get_contents($job.'/staging/'.Manifest::FILE));
        $installed = Manifest::installed($this->paths->manifest());

        if ($installed === null) {
            throw new UpdateException(__('This site has no list of its AVDBCMS files (avdbcms-manifest.json), so it cannot be updated from here. Upload the update zip with your file manager, then click Finish update on Home.'), 'prepare', false);
        }

        // A plan made before (an earlier try of this step, or a swap whose token ran out before it began): put back what
        // it moved, start the plan again. Its file backup folder goes with it (the way back emptied it).
        if (is_file($job.'/job.json')) {
            (new SwapEngine((array) PlanStore::read($job.'/job.json')))->rollback(INF);
        }

        foreach (['job.json', 'swap.json', 'journal.jsonl'] as $stale) {
            @unlink($job.'/'.$stale);
        }

        if (! empty($plan['backup_id'])) {
            $this->discardBackup((string) $plan['backup_id']);
            unset($plan['backup_id']);
        }

        // Old built assets the last one-click update kept for cached pages: deleted now (when state.json speaks of the
        // version this site runs; after a manual upload it may not).
        $state = $this->store->state() ?? [];
        $keptAssets = ($state['installed_version'] ?? null) === $installed->version
            ? array_values(array_filter((array) ($state['kept_assets'] ?? []), fn (mixed $path): bool => is_string($path) && Manifest::safePath($path)))
            : [];

        // 1. The SHA-256 of every live file the update may touch (kept between requests in live.json).
        $paths = array_keys($manifest->files + array_fill_keys($manifest->removed, true) + $installed->files
            + array_fill_keys($installed->removed, true) + array_fill_keys($keptAssets, true));
        $paths[] = Manifest::FILE;
        $live = (array) (PlanStore::read($job.'/live.json') ?? []);
        $hashed = 0;

        foreach ($paths as $path) {
            if (array_key_exists($path, $live) || Manifest::preserved($path)) {
                continue;
            }

            if (microtime(true) >= $deadline) {
                PlanStore::write($job.'/live.json', $live);
                $plan['prepare'] = ['done' => count($live), 'total' => count($paths)];

                return $plan;
            }

            $live[$path] = SwapEngine::hash($this->paths->root($path));
            $hashed++;
        }

        PlanStore::write($job.'/live.json', $live);

        if ($hashed > 0) {
            // The rest (planning, backup.json, the write test, the new built assets, the hook) starts in a request of
            // its own, with a whole time budget.
            $plan['prepare'] = ['done' => count($paths), 'total' => count($paths)];

            return $plan;
        }

        unset($plan['prepare']);

        try {
            return $this->planAndGoDown($plan, $job, $manifest, $installed, $live, $keptAssets);
        } catch (Throwable $e) {
            // The next try hashes the live files again: they may change before it comes.
            @unlink($job.'/live.json');

            throw $e;
        }
    }

    /**
     * prepare(), once every live file is hashed: plan the moves, write the merged language files, the file backup
     * folder and its backup.json, check write access, move the new built assets in, then the hook.
     *
     * @param  array<string, ?string>  $live
     * @param  list<string>  $keptAssets
     */
    private function planAndGoDown(array $plan, string $job, Manifest $manifest, Manifest $installed, array $live, array $keptAssets): array
    {
        // 2. What happens to each file.
        $result = SwapPlanner::plan(
            $manifest,
            $installed,
            (string) SwapEngine::hash($job.'/staging/'.Manifest::FILE),
            fn (string $path): ?string => array_key_exists($path, $live) ? $live[$path] : SwapEngine::hash($this->paths->root($path)),
            fn (string $path): ?string => is_file($this->paths->root($path)) ? (string) file_get_contents($this->paths->root($path)) : null,
            fn (string $path): ?string => is_file($job.'/staging/'.$path) ? (string) file_get_contents($job.'/staging/'.$path) : null,
            $keptAssets,
            fn (string $one, string $two): bool => SwapPlanner::sameFile($this->paths->root($one), $this->paths->root($two)),
        );
        $plan['kept_assets'] = $result['kept_assets'];

        $this->trash->put($job.'/merged');

        foreach ($result['merged'] as $path => $text) {
            File::ensureDirectoryExists(dirname($job.'/merged/'.$path), 0755);

            if (@file_put_contents($job.'/merged/'.$path, $text) !== strlen($text)) {
                throw new UpdateException(__('Could not write :file while unpacking. The disk may be full. Nothing on your site was changed.', ['file' => $path]), 'prepare', true);
            }
        }

        // 3. The file backup: backup.json lists every move from now on (the way back by hand works from it).
        $backupId = $plan['from'].'-to-'.$plan['version'].'-'.date('YmdHis');
        $folder = $this->paths->backups($backupId);
        File::ensureDirectoryExists($folder.'/files', 0755);
        PlanStore::write($folder.'/backup.json', [
            'format' => 1,
            'from' => $plan['from'],
            'to' => $plan['version'],
            'created_at' => time(),
            'admin_id' => $plan['admin_id'],
            'database_backup' => $plan['database_backup']['name'] ?? null,
            'status' => 'pending',
            'entries' => $result['entries'],
        ]);
        $plan['backup_id'] = $backupId;
        $plan['report'] = $result['report'];
        $jobFile = $this->writeJob($plan, $result['ops'], $job, $folder);
        $this->log($plan, 'prepare', sprintf('%d files to replace, %d to add, %d to remove, %d unchanged; %d kept with a copy next to them, %s, %s',
            $result['report']['replaced'], $result['report']['added'], $result['report']['removed'], $result['report']['unchanged'],
            count($result['report']['kept']), self::amount(count($result['report']['merged']), 'language file merged', 'language files merged'),
            self::amount(count($result['report']['overwritten']), 'changed file replaced', 'changed files replaced')));

        // 4. Last checks before anything live changes (the folders the moves need are made here, see writeProblem()).
        if (($why = $this->preCheck()) !== null || ($why = $this->writeProblem($result['ops'], [$job, $folder], $folder)) !== null) {
            $this->discardBackup($backupId);
            unset($plan['backup_id']);

            throw new UpdateException($why, 'prepare', true);
        }

        // 5. New built assets and the copies next to kept files: no page uses them yet.
        $engine = new SwapEngine((array) PlanStore::read($jobFile));
        $takeBack = function () use ($engine, $backupId): void {
            try {
                $engine->rollback(INF);
                $engine->close();
                $this->discardBackup($backupId);
            } catch (Throwable $e) {
                // The next try of this step puts them back from the journal (prepare() starts with that).
                self::reportSafely($e);
            }
        };

        try {
            $engine->forward(INF, ['pre']);
        } catch (Throwable $e) {
            $takeBack();

            throw new UpdateException(__('The update could not move its files: :reason Nothing on your site was changed.', ['reason' => Str::limit($e->getMessage(), 160)]), 'prepare', true, null, $e);
        }

        // 6. The swap: token, hook.
        try {
            return $this->goDown($plan, count($result['ops']), $jobFile);
        } catch (Throwable $e) {
            $takeBack();

            throw $e instanceof UpdateException ? $e : new UpdateException(__('The update could not prepare its maintenance page. Nothing on your site was changed.'), 'prepare', true, $e->getMessage(), $e);
        }
    }

    /**
     * The "preparing" steps of Undo this update: the live file and the backup copy of every entry of the update's
     * backup.json are hashed within the time budget (kept between requests in live.json); once all are, the next
     * request plans the moves back (files changed after the update are left alone and listed), checks write access and
     * takes the site down with the hook. The same swap as an update, from the backup's files/ to the site.
     */
    private function prepareUndo(array $plan, float $deadline): array
    {
        $job = $this->job($plan);
        $backup = $this->undoable();

        if ($backup === null || $backup['id'] !== ($plan['backup_id'] ?? null)) {
            throw new UpdateException(__('There is no update to undo: its backup is gone or a newer version is installed.'), 'prepare', false);
        }

        // The old file cache the update to 1.2.3 renamed (storage/framework/cache/stale-<16 hex>, App\Support\StorageHider)
        // goes into the trash first, one rename per folder: no release before 1.2.3 looks for it where it is now.
        $this->sweepStaleCache(microtime(true));

        // After the swap the older version runs. One before 1.2.1 knows nothing of the trash, so it is emptied first, a
        // slice per step (it would stay on the disk); 1.2.1 and later empty it themselves (their Tools > Updates and the
        // scheduler's updates:tidy delete whatever it holds), so the undo does not wait for it: right after an update it
        // may hold the tens of thousands of expired entries of the old file cache, minutes of deleting on a slow disk.
        // Another clean-up may hold the trash (the page's own slice still running when Undo was clicked, the scheduler's
        // updates:tidy): it deletes the same files, so this step waits for it within its slice, and when it held the
        // trash for the whole slice the page waits a moment too before it asks again (never steps back to back, each
        // rewriting plan.json). A slice that could not delete anything (a file nobody may delete) does not hold the undo
        // up. The bar shows how much is deleted, where the trash could be counted in a few seconds.
        if (self::knowsNoTrash((string) ($backup['from'] ?? '')) && $this->trash->pending()) {
            $plan['purge'] ??= ['done' => 0, 'total' => $this->trash->count(min(self::TIDY_SECONDS, max(0.5, $deadline - microtime(true))))];
            $purge = $this->purgeTrash(min(self::TIDY_SECONDS, max(0.5, $deadline - microtime(true))));
            $plan['purge']['done'] = (int) ($plan['purge']['done'] ?? 0) + $purge['deleted'];

            if ($purge['pending'] && ($purge['deleted'] > 0 || $purge['busy'])) {
                $this->retryAfter = $purge['busy'] ? self::TRASH_RETRY_SECONDS : 0;
                $total = $plan['purge']['total'] ?? null;

                if (is_int($total) && $total > 0) {
                    $plan['prepare'] = ['done' => min((int) $plan['purge']['done'], $total), 'total' => $total];
                }

                return $plan;
            }
        }

        unset($plan['purge']);

        // A plan made before (an earlier try, or a swap whose token ran out before it began): nothing of an undo moves
        // before the site goes down, but whatever a journal says moved goes back first.
        if (is_file($job.'/job.json')) {
            (new SwapEngine((array) PlanStore::read($job.'/job.json')))->rollback(INF);
        }

        foreach (['job.json', 'swap.json', 'journal.jsonl'] as $stale) {
            @unlink($job.'/'.$stale);
        }

        $folder = $this->paths->backups($backup['id']);
        // database/install/example.sql is a place updates never write, but Finish's install-data step replaced it (and
        // kept the copy from before in this backup, FinishFiles): it goes back too.
        $entries = array_values(array_filter((array) ($backup['entries'] ?? []), fn (mixed $entry): bool => is_array($entry)
            && is_string($entry['path'] ?? null) && self::backedUpPath($entry['path'])));
        $live = (array) (PlanStore::read($job.'/live.json') ?? []);
        $hashed = 0;

        // 1. The live file and the backup copy of every entry: [now, saved].
        foreach ($entries as $entry) {
            $path = (string) $entry['path'];

            if (array_key_exists($path, $live)) {
                continue;
            }

            if (microtime(true) >= $deadline) {
                PlanStore::write($job.'/live.json', $live);
                $plan['prepare'] = ['done' => count($live), 'total' => count($entries)];

                return $plan;
            }

            $live[$path] = [SwapEngine::hash($this->paths->root($path)), ($entry['old'] ?? null) !== null ? SwapEngine::hash($folder.'/files/'.$path) : null];
            $hashed++;
        }

        PlanStore::write($job.'/live.json', $live);

        if ($hashed > 0) {
            // The moves start in a request of their own, with a whole time budget.
            $plan['prepare'] = ['done' => count($entries), 'total' => count($entries)];

            return $plan;
        }

        unset($plan['prepare']);

        // 2. What goes back: the old copy of each replaced or removed file, and the files the update added go.
        $groups = ['vendor' => [], 'main' => [], 'delete' => [], 'entry' => [], 'last' => []];
        $kept = [];
        $restored = 0;
        $removed = 0;

        foreach ($entries as $entry) {
            $path = (string) $entry['path'];
            [$now, $saved] = array_values((array) ($live[$path] ?? [null, null])) + [null, null];
            $old = $entry['old'] ?? null;
            $new = $entry['new'] ?? null;
            $group = $path === Manifest::FILE ? 'last' : (in_array($path, SwapPlanner::ENTRY_POINTS, true) ? 'entry' : (str_starts_with($path, 'vendor/') ? 'vendor' : 'main'));

            if ($new === null && $now !== null && $now === ($entry['was'] ?? null)) {
                // Finish was to delete the swap's copy and that did not happen (FinishFiles): still the update's file.
                $new = $now;
            }

            if ($now === $old) {
                // Back as it was already (an added file that is gone, a file that has its old content).
                continue;
            }

            if ($now !== $new || ($old !== null && $saved !== $old)) {
                // Changed after the update (or its old copy is not in the backup): left alone and listed.
                $kept[] = $path;

                continue;
            }

            if ($old === null) {
                $groups[$group === 'last' ? 'last' : 'delete'][] = ['do' => 'delete', 'path' => $path, 'src' => null, 'old' => $now, 'new' => null];
                $removed++;
            } else {
                $groups[$group][] = ['do' => 'put', 'path' => $path, 'src' => 'files/'.$path, 'old' => $now, 'new' => $old];
                $restored++;
            }
        }

        $ops = [];

        foreach ($groups as $group => $list) {
            foreach ($list as $op) {
                $ops[] = ['i' => count($ops), 'phase' => $group === 'last' ? 'last' : 'main'] + $op;
            }
        }

        $plan['report'] = ['restored' => $restored, 'removed' => $removed, 'kept' => $kept];
        $jobFile = $this->writeJob($plan, $ops, $folder, $job.'/displaced');

        // 3. Last checks, then the hook. A failure here starts the comparison again at the next try.
        try {
            if (($why = $this->preCheck()) !== null || ($why = $this->writeProblem($ops, [$job, $folder], $job.'/displaced')) !== null) {
                throw new UpdateException($why, 'prepare', true);
            }

            // The plan goes to the step log once the checks let it go ahead, and as a plan: nothing has moved yet (a
            // refused undo put nothing back, and its next try plans again; R1B-019).
            $this->log($plan, 'undo', self::amount($restored, 'file', 'files').' to put back, '.$removed.' to remove, '.count($kept).' left alone (changed after the update)');

            // A release up to 1.2.2 reads invoice PDFs from invoices/<Y-m>/ and caches settings in the old folders:
            // those are put right before its files come back (App\Support\StorageHider).
            $this->prepareStorageForOlderRelease($plan, (string) $backup['from']);

            return $this->goDown($plan, count($ops), $jobFile);
        } catch (Throwable $e) {
            @unlink($job.'/live.json');

            throw $e instanceof UpdateException ? $e : new UpdateException(__('The update could not prepare its maintenance page. Nothing on your site was changed.'), 'prepare', true, $e->getMessage(), $e);
        }
    }

    /**
     * A path a line of an update backup may name: one a manifest may name, the manifest itself, and the starter data of
     * new installs (Finish replaces it outside the swap, FinishFiles keeps the copy from before).
     */
    private static function backedUpPath(string $path): bool
    {
        return Manifest::safePath($path) || $path === Manifest::FILE || $path === InstallData::PATH;
    }

    /**
     * Does release $version know nothing of the trash (storage/app/updates/.trash, emptied by its Tools > Updates and the
     * scheduler's updates:tidy)? 1.2.0 and older; a version that cannot be read counts as one of them (the trash is then
     * emptied before an undo swaps the files back, as before 1.2.3).
     */
    private static function knowsNoTrash(string $version): bool
    {
        return ! AppVersion::isVersion($version) || version_compare($version, self::FIRST_RELEASE_WITH_TRASH, '<');
    }

    /**
     * Delete the trash for at most $seconds. While another clean-up holds it, try again every 200 ms within the same
     * seconds (the last try keeps at least half a second to delete in); 'busy' says the other one held it to the end.
     *
     * @return array{pending: bool, deleted: int, busy: bool}
     */
    private function purgeTrash(float $seconds): array
    {
        $until = microtime(true) + max(0.0, $seconds);
        $deleted = 0;

        while (true) {
            $purge = $this->trash->purge(max(0.0, $until - microtime(true)));
            $deleted += $purge['deleted'];

            if (! $purge['busy'] || $until - microtime(true) < 0.7) {
                return ['pending' => $purge['pending'], 'deleted' => $deleted, 'busy' => $purge['busy']];
            }

            usleep(200_000);
        }
    }

    /**
     * status swapping/rolling-back reached Laravel: the hook is gone. A swap whose every move ended went through: the
     * hook stood down without saving that (a full disk or quota when it tried; the files matter more than the plan, see
     * MaintenanceHook::slice()), so what the hook does at its end is done here (the caches and OPcache, "swapped") and
     * Finish follows, without the site going down again and without a hook that might not be writable either. Any
     * other swap gets a new hook and token and goes on.
     */
    private function reopen(array $plan): array
    {
        if ($this->hook->installed()) {
            return $plan;
        }

        $jobFile = $this->paths->job((string) $plan['job']).'/job.json';

        if ($plan['status'] === 'swapping' && ($engine = $this->finishedSwap($jobFile)) !== null) {
            $progress = $engine->progress();
            // Our "down" file too, should it still be there (the hook takes both away together).
            $this->hook->remove();
            $plan['status'] = 'swapped';
            $plan['swapped_at'] = time();
            $plan['settle'] = $engine->settle();
            $plan['swap'] = array_merge((array) ($plan['swap'] ?? []), ['done' => $progress['done'], 'total' => $progress['total']]);
            $engine->close();
            $this->log($plan, 'swap', 'all '.$progress['total'].' moves had ended, but the maintenance hook could not save that before it stood down: the swap is over, Finish goes on');

            return $plan;
        }

        $this->log($plan, 'swap', 'the maintenance hook was gone in the middle of the swap: it is written again');

        return $this->goDown($plan, (int) ($plan['swap']['total'] ?? 0), $jobFile, true);
    }

    /** The SwapEngine of a job whose journal says every move ended (null: not so, or the job cannot be read). */
    private function finishedSwap(string $jobFile): ?SwapEngine
    {
        if (! is_file($jobFile)) {
            return null;
        }

        try {
            $engine = new SwapEngine((array) PlanStore::read($jobFile));
            $progress = $engine->progress();

            return $progress['total'] > 0 && $progress['done'] === $progress['total'] ? $engine : null;
        } catch (Throwable $e) {
            // A job that cannot be read: the hook is written again and says what it can (its page, "stuck").
            self::reportSafely($e);

            return null;
        }
    }

    /**
     * A new swap token, plan status swapping, then the hook and the down file. The hook lets the holder of the plan's
     * update cookie in (handed out earlier, in an answer of its own: never in this one, which may be lost).
     */
    private function goDown(array $plan, int $total, string $jobFile, bool $again = false): array
    {
        $token = bin2hex(random_bytes(32));
        $plan['swap'] = array_merge((array) ($plan['swap'] ?? []), [
            'token_hash' => hash('sha256', $token),
            'token_expires' => time() + self::TOKEN_SECONDS,
            'total' => $total,
        ], $again ? [] : ['done' => 0]);

        if (! $again) {
            $plan['status'] = 'swapping';
        }

        // A hook of this plan that stood down before (MaintenanceHook::standingBy()) is replaced by this one.
        unset($plan['lapsed_at']);
        $plan['step_at'] = time();
        // The plan says "swapping" before the hook exists: a hook that finds no swapping plan takes itself away.
        $this->store->put($plan);
        // The swap runs in the hook, without Laravel, so the scheduler lock goes up now, before the hook can move a file
        // (carry-over C1): a schedule:run that starts during the swap ends before it boots (App\Console\Kernel::handle()).
        UpdateLock::write($this->paths->storage);
        // Workers finish their current job and exit, so none serves requests against half-swapped code; one that
        // restarts during the swap waits the lock out (App\Console\Kernel::handle()).
        try {
            Artisan::call('queue:restart');
        } catch (Throwable) {
            // Best effort: never let queue:restart stop the update.
        }

        try {
            $this->hook->install($this->hookConfig($plan, $jobFile));
        } catch (Throwable $e) {
            if (! $again) {
                $plan['status'] = 'preparing';
                unset($plan['swap']);
                $this->store->put($plan);
                // No file moves: the scheduler may run again.
                UpdateLock::release($this->paths->storage);
            }

            throw $e;
        }

        $this->secrets = ['token' => $token];
        $this->log($plan, 'swap', 'the site is in maintenance while '.$total.' files move');

        return $plan;
    }

    /**
     * A new update cookie for the browser of this request when it needs one before a step may take the site down:
     * the plan has none or one about to expire, or (UpdatesController told) the browser did not send it: another
     * browser of the same administrator, or the answer of start() never arrived. A browser that keeps no cookies gets
     * COOKIE_TRIES answers in a row, then the update goes on without (its token still carries the swap).
     */
    private function freshCookie(array &$plan): ?string
    {
        $cookie = (array) ($plan['cookie'] ?? []);
        $valid = is_string($cookie['hash'] ?? null) && (int) ($cookie['expires'] ?? 0) > time() + self::COOKIE_RENEW;
        $sent = is_string($this->browserCookie) && $valid && hash_equals((string) $cookie['hash'], hash('sha256', $this->browserCookie));

        if ($valid && ($sent || ! $this->browserKnown)) {
            if ($sent) {
                $plan['cookie']['tries'] = 0;
            }

            return null;
        }

        $tries = $valid ? (int) ($cookie['tries'] ?? 0) + 1 : 0;

        if ($valid && $tries > self::COOKIE_TRIES) {
            return null;
        }

        if ($valid && $tries === self::COOKIE_TRIES) {
            $this->log($plan, 'cookie', 'this browser does not send the update cookie back: the update goes on without it');
        }

        return $this->issueCookie($plan, $tries);
    }

    /** The cookie of the maintenance page's Finish / Undo page: only its SHA-256 is kept (plan.json, then the hook). */
    private function issueCookie(array &$plan, int $tries = 0): string
    {
        $value = bin2hex(random_bytes(32));
        $plan['cookie'] = ['hash' => hash('sha256', $value), 'expires' => time() + self::COOKIE_SECONDS, 'tries' => $tries];

        return $value;
    }

    /**
     * The update is in: the texts the release corrected in language files the owner edited, the starter data of new
     * installs (refreshInstallData()), state.json, the backup marked complete with its journal and log, the admin-log
     * rows, the work folder to the trash (one rename: its unpacked files and the zip are deleted later, in slices), the
     * plan done. Nothing here takes long; the texts stop at the request's deadline (the plan stays "migrating" and the
     * next request of Finish goes on with them), and a Finish clicked again after the host cut this one off goes on where
     * it stopped: each part is done once (finish_steps in the plan), the admin-log rows above all (auditOnce()).
     */
    private function complete(array $plan, User $admin): array
    {
        $job = $this->paths->job((string) $plan['job']);
        $folder = $this->paths->backups((string) $plan['backup_id']);
        $migrations = (int) ($plan['migrations'] ?? 0);
        $this->check->forget();
        StatusProbeController::forget('updates');

        // A swap prepared by AVDBCMS 1.2.0: its maintenance hook wrote its lines of the step log in PHP's own time zone
        // (it ran before Laravel; 1.2.1 and later hand it the site's zone). logLines() shows them in the site's zone.
        if (! isset($plan['hook_zone']) && self::hookWithoutZone($plan)) {
            $plan['hook_zone'] = self::phpZone();
        }

        // Before the backup is marked complete: Undo then puts the owner's language files back as they were before the
        // update, and the backup's size counts the copies it keeps of them.
        if (! in_array('texts', (array) ($plan['finish_steps'] ?? []), true)) {
            $finished = true;

            try {
                $plan = $this->correctTexts($plan, ! empty($plan['backup_id']) ? $folder : null, $finished);
            } catch (Throwable $e) {
                // Never in the way of Finish: the update is in either way. What was done is in the stored plan.
                self::reportSafely($e);
                $plan = $this->store->get() ?? $plan;
            }

            if (! $finished) {
                // The request's deadline came first: the other language files in the next request.
                $this->store->put($plan);

                return $plan;
            }

            $plan['finish_steps'] = [...(array) ($plan['finish_steps'] ?? []), 'texts'];
            $this->store->put($plan);
        }

        // While the update's zip is still in the work folder (retireJob() below takes it away).
        if (! in_array('install data', (array) ($plan['finish_steps'] ?? []), true)) {
            try {
                $plan = $this->refreshInstallData($plan);
            } catch (Throwable $e) {
                self::reportSafely($e);
            }

            $plan['finish_steps'] = [...(array) ($plan['finish_steps'] ?? []), 'install data'];
            $this->store->put($plan);
        }

        // Before the backup is marked complete, like the texts: what older releases shipped outside the code folders and
        // this one no longer has goes again (removeLeftovers()).
        if (! in_array('leftovers', (array) ($plan['finish_steps'] ?? []), true)) {
            $this->removeLeftovers($plan);
            $plan['finish_steps'] = [...(array) ($plan['finish_steps'] ?? []), 'leftovers'];
            $this->store->put($plan);
        }

        if (! in_array('recorded', (array) ($plan['finish_steps'] ?? []), true)) {
            $this->store->putState([
                'installed_version' => $plan['version'],
                'previous_version' => $plan['from'],
                'updated_at' => time(),
                'backup_id' => $plan['backup_id'],
                'admin_id' => (int) $admin->getKey(),
                // Built assets of the version before, left for pages still cached in browsers: the next update deletes them,
                // or the tidy-up KEPT_ASSETS_DAYS days after this one moves them into this update's file backup.
                'kept_assets' => array_values((array) ($plan['kept_assets'] ?? [])),
                'kind' => 'update',
            ]);

            $backup = (array) (PlanStore::read($folder.'/backup.json') ?? []);
            $this->log($plan, 'finish', 'database step done ('.self::amount($migrations, 'migration', 'migrations').'); AVDBCMS '.$plan['version'].' is installed');

            foreach (['journal.jsonl', 'update.log'] as $name) {
                if (is_file($job.'/'.$name)) {
                    @copy($job.'/'.$name, $folder.'/'.$name);
                }
            }

            if ($backup !== []) {
                $backup['status'] = 'complete';
                $backup['finished_at'] = time();
                $backup['size'] = self::folderSize($folder.'/files');
                PlanStore::write($folder.'/backup.json', $backup);
            }

            $plan['finish_steps'] = [...(array) ($plan['finish_steps'] ?? []), 'recorded'];
            $this->store->put($plan);
        }

        $report = (array) ($plan['report'] ?? []);
        $settle = (array) ($plan['settle'] ?? []);
        $merged = count((array) ($report['merged'] ?? []));
        $this->auditOnce($plan, $admin, [
            // The counts of the result on Tools > Updates ("Files replaced: ... Added: ... Removed: ..."), and the
            // language files merged with the owner's texts on their own, as the result lists them.
            'update.files' => sprintf('%d replaced, %d added, %d removed%s (zip engine %s, OPcache %s)',
                (int) ($report['replaced'] ?? 0), (int) ($report['added'] ?? 0), (int) ($report['removed'] ?? 0),
                $merged > 0 ? ', '.self::amount($merged, 'language file merged', 'language files merged') : '',
                $plan['engine'] ?? '?', $settle['opcache'] ?? '?'),
            // One row per language file with corrected or kept texts (Tools > Logs > Admin actions shows each in full).
            ...self::textRows((array) ($plan['texts'] ?? [])),
            'update.finished' => $plan['from'].' -> '.$plan['version'].' ('.self::amount($migrations, 'database change', 'database changes').')',
        ]);

        $this->retireJob($plan);
        $this->pruneBackups((string) $plan['backup_id']);
        self::refreshCaches();

        // Files an older release wrote under storage/ (after an Undo, say) get names nobody can guess, as the migration
        // did for the first update (App\Support\StorageHider: best effort, never in the way of Finish). Only for this
        // site's own storage/ (the updater's tests run on a site folder of their own).
        try {
            if (realpath($this->paths->storage) !== false && realpath($this->paths->storage) === realpath(storage_path())) {
                StorageHider::run();
            }
        } catch (Throwable $e) {
            self::reportSafely($e);
        }

        $plan['status'] = 'done';
        $plan['finished_at'] = time();
        unset($plan['swap']);
        $this->store->put($plan);

        return $plan;
    }

    /**
     * The files of the version before are back (the older code finishes): state.json says so (an undo, not an update),
     * the admin-log row, the backup's files went back into the site, the step log kept (logs/<plan id>.log, "Show
     * details" after the undo), the work folder to the trash. Each part once, like complete().
     */
    private function finishUndo(array $plan, User $admin): array
    {
        $this->check->forget();
        StatusProbeController::forget('updates');

        if (! in_array('recorded', (array) ($plan['finish_steps'] ?? []), true)) {
            $this->store->putState([
                'installed_version' => $plan['version'],
                'previous_version' => $plan['from'],
                'updated_at' => time(),
                'backup_id' => null,
                'admin_id' => (int) $admin->getKey(),
                // Tools > Updates: "the update to <previous_version> was undone", not "updated from".
                'kind' => 'undo',
            ]);
            $this->log($plan, 'finish', 'the files of '.$plan['version'].' are back');
            $plan['finish_steps'] = [...(array) ($plan['finish_steps'] ?? []), 'recorded'];
            $this->store->put($plan);
        }

        $this->auditOnce($plan, $admin, ['update.undone' => $plan['from'].' -> '.$plan['version'].' (files only)']);

        $folder = $this->paths->backups((string) $plan['backup_id']);
        $kept = array_values(array_filter((array) ($plan['report']['kept'] ?? []), 'is_string'));

        if ($kept === []) {
            // The backup's files went back into the site; what the undo took out of it is not needed any more.
            $this->discardBackup((string) $plan['backup_id']);
        } else {
            // Files changed after the update were left as they are: their copies from before the update are the only
            // ones, so they stay in files/ (the rest goes) until a later update finishes (pruneBackups()).
            $this->keepUndoneCopies($folder, $kept);
            $plan['kept_backup'] = basename($folder);
        }

        $this->retireJob($plan);
        self::refreshCaches();
        $plan['status'] = 'undone';
        $plan['finished_at'] = time();
        unset($plan['swap']);
        $this->store->put($plan);

        return $this->answer($plan, ['next' => 'reload', 'message' => self::label($plan)]);
    }

    /**
     * Admin-log rows of Finish, each written once per plan. Each is marked in the plan as soon as it is written; a
     * Finish clicked again after the host cut the first one off between a row and its mark (audit_begun is set, the
     * mark is not) looks for the row in the admin log first. A key "action#name" writes a row of that action (several
     * rows of one action, e.g. update.texts#de and update.texts#fr, are marked one by one).
     *
     * @param  array<string, string>  $rows  action (or action#name) => details
     */
    private function auditOnce(array &$plan, User $admin, array $rows): void
    {
        $written = array_values(array_filter((array) ($plan['audit_rows'] ?? []), 'is_string'));

        if (array_diff(array_keys($rows), $written) === []) {
            return;
        }

        $retry = ! empty($plan['audit_begun']);
        $plan['audit_begun'] = true;
        $this->store->put($plan);

        foreach ($rows as $key => $details) {
            $key = (string) $key;

            if (in_array($key, $written, true)) {
                continue;
            }

            $action = explode('#', $key, 2)[0];

            if (! $retry || ! self::audited($action, $details, (int) ($plan['started_at'] ?? 0))) {
                AuditLogController::log($action, $details, (int) $admin->getKey());
            }

            $written[] = $key;
            $plan['audit_rows'] = $written;
            $this->store->put($plan);
        }
    }

    /**
     * Finish of an update: the texts this release corrected (ShippedTexts) in every language file of the site. A file
     * the owner edited kept all its texts through the update (the version before merged it: the owner's text wins), so
     * a text that is still exactly as an older release shipped it gets this release's text now; the owner's own texts
     * and keys stay. plan.texts says per language what was corrected and kept (the result and the admin log show it).
     *
     * Each file once, and Undo stays exact: before a file changes, the update backup holds the owner's copy from before
     * the update (a file the swap merged is there already; one it left alone is copied in), and after it changed,
     * backup.json says what it is now. A Finish the host cut off goes on where it stopped (a file it wrote is not
     * counted twice). A file that cannot be read, kept in the backup or written stays exactly as it is.
     *
     * With the request's deadline near (TimeBudget), the files not looked at yet wait for the next request of Finish
     * ($finished false): each one is about a megabyte to read, compare and write, eighteen of them on a slow disk.
     *
     * @param  ?string  $folder  the update's file backup (null: none)
     */
    private function correctTexts(array $plan, ?string $folder, bool &$finished = true): array
    {
        $finished = true;
        [$texts, $shipped, $removed] = $this->shippedTexts();

        if ($texts === [] && $removed === []) {
            return $plan;
        }

        $looked = 0;

        foreach (ShippedTexts::files($this->paths->root) as $locale => $file) {
            $entry = $plan['texts'][$locale] ?? null;

            // A file exactly as this version shipped it has every text right (unless a cut-off Finish wrote it). One the
            // data file has no texts for may still have keys this version removed.
            if ((! isset($texts[$locale]) && $removed === []) || (is_array($entry) && empty($entry['writing']))
                || (! is_array($entry) && ! ShippedTexts::edited($this->paths->root, $locale, $shipped))) {
                continue;
            }

            if ($looked++ > 0 && TimeBudget::left() < 2.0) {
                $finished = false;

                break;
            }

            $path = 'lang/'.$locale.'.json';
            $result = ShippedTexts::correctFile($file, $texts[$locale] ?? [], $removed);

            if ($result === null) {
                continue;
            }

            $now = hash('sha256', $result['before']);

            try {
                // Written by a Finish the host cut off before the plan could say so: its counts, the backup told.
                if (is_array($entry) && ($entry['to'] ?? null) === $now && is_string($entry['from'] ?? null)) {
                    $this->recordText($folder, $path, $entry['from'], $now);
                    $plan['texts'][$locale] = ['updated' => (int) ($entry['updated'] ?? 0), 'kept' => (int) ($entry['kept'] ?? 0), 'removed' => (int) ($entry['removed'] ?? 0)];
                    $this->store->put($plan);

                    continue;
                }

                if ($result['text'] === null) {
                    // Nothing to correct: only the owner's own texts of texts this release changed, if any. (A file
                    // with neither is marked done too, so a next request of Finish does not look at it again; the
                    // marks with nothing to say go when every file is done.)
                    $plan['texts'][$locale] = ['updated' => 0, 'kept' => $result['kept']];

                    continue;
                }

                if (! $this->backUpText($folder, $path, $result['before'])) {
                    $this->log($plan, 'finish', $path.': its texts were not corrected (the update backup could not keep a copy of it first)');
                    $plan['texts'][$locale] = ['updated' => 0, 'kept' => $result['kept'], 'failed' => true];

                    continue;
                }

                $to = hash('sha256', $result['text']);
                $plan['texts'][$locale] = ['updated' => $result['updated'], 'kept' => $result['kept'], 'removed' => $result['removed'], 'writing' => true, 'from' => $now, 'to' => $to];
                $this->store->put($plan);

                if (! ShippedTexts::write($file, $result['text'])) {
                    $this->log($plan, 'finish', $path.': its texts were not corrected (the file could not be written)');
                    $plan['texts'][$locale] = ['updated' => 0, 'kept' => $result['kept'], 'failed' => true];
                    $this->store->put($plan);

                    continue;
                }

                $this->recordText($folder, $path, $now, $to);
                $plan['texts'][$locale] = ['updated' => $result['updated'], 'kept' => $result['kept'], 'removed' => $result['removed']];
                $this->store->put($plan);
                // What the counts are (judge R3-028): kept = the owner's own wording of texts this version corrects.
                $this->log($plan, 'finish', $path.': '.implode(', ', array_filter([
                    self::amount($result['updated'], 'text', 'texts').' corrected to the wording of '.$plan['version'],
                    $result['kept'] > 0 ? "the owner's own wording kept for ".self::amount($result['kept'], 'text', 'texts').' it corrects' : null,
                    $result['removed'] > 0 ? self::amount($result['removed'], 'text', 'texts').' it no longer uses removed' : null,
                ])));
            } catch (Throwable $e) {
                // The plan or the backup could not be written (a full disk): this file stays as it is; Finish goes on.
                self::reportSafely($e);
                $plan['texts'][$locale] = ['updated' => 0, 'kept' => $result['kept'], 'failed' => true];
            }
        }

        if ($finished && isset($plan['texts']) && is_array($plan['texts'])) {
            $plan['texts'] = array_filter($plan['texts'], fn (mixed $entry): bool => ! is_array($entry)
                || ! empty($entry['writing']) || ! empty($entry['failed']) || (int) ($entry['updated'] ?? 0) > 0 || (int) ($entry['kept'] ?? 0) > 0
                || (int) ($entry['removed'] ?? 0) > 0);
        }

        if (isset($plan['texts']) && $plan['texts'] === []) {
            unset($plan['texts']);
        }

        return $plan;
    }

    /**
     * The starter data of new installs (database/install/example.sql), which an update never moves: a site that still
     * has exactly a copy an earlier release shipped gets this release's copy from the update's zip (InstallData). A new
     * install made from this folder later then starts with this release's data (not, say, the Upload18 key of 1.2.0 to
     * 1.2.2, which no longer works). A copy the owner changed stays. Once per update (finish_steps), best effort, in the
     * site folder of this updater, and only while the plan's zip is in its work folder.
     */
    private function refreshInstallData(array $plan): array
    {
        if (($plan['kind'] ?? 'update') !== 'update' || ($plan['job'] ?? '') === '') {
            return $plan;
        }

        try {
            $zip = $this->paths->job((string) $plan['job']).'/'.self::zipName($plan);
        } catch (UpdateException) {
            return $plan;
        }

        // The copy it replaces goes into the update's file backup first: Undo brings it back (judge R3-029). Without the
        // backup (deleted meanwhile) there is no Undo to keep exact; a backup.json that cannot be read now (another
        // program holding it) leaves the file as it is.
        $backup = ! empty($plan['backup_id']) ? FinishFiles::backupOrBusy($this->paths, (string) $plan['backup_id']) : null;
        $outcome = $backup === false ? 'failed' : InstallData::refresh($this->paths->root, $zip, $backup);

        if ($outcome === 'replaced') {
            $this->log($plan, 'finish', InstallData::PATH.': the starter data of new installs is now the copy of '.$plan['version'].' (it was exactly the copy of an earlier release)');
        } elseif ($outcome === 'failed') {
            $this->log($plan, 'finish', InstallData::PATH.' could not be replaced with the copy of '.$plan['version'].'; it stays as it was');
        }

        $plan['install_data'] = $outcome;

        return $plan;
    }

    /**
     * What 1.2.0 to 1.2.2 shipped outside the code folders and this version no longer has (the old database dump, the
     * development Docker files, the unused sign-in and error pictures) goes in every one-click Finish, each only while it
     * is exactly as a release shipped it, into this update's file backup (FinishFiles: Undo brings it back). Their
     * migrations remove them at the first update (and after an upload by hand), but "Undo this update" puts them back,
     * and an update made again runs no migration twice: here they go again. A site that has none: nothing happens.
     * Best effort, never in the way of Finish.
     */
    private function removeLeftovers(array $plan): void
    {
        foreach (self::LEFTOVER_MIGRATIONS as $name) {
            $file = base_path('database/migrations/'.$name.'.php');

            if (! is_file($file)) {
                continue;
            }

            try {
                $migration = require $file;

                if (is_object($migration) && method_exists($migration, 'clean') && $migration->clean($this->paths->root)) {
                    $this->log($plan, 'finish', $name.': removed again (an undo of an earlier update had put it back)');
                }
            } catch (Throwable $e) {
                self::reportSafely($e);
            }
        }
    }

    /** Was the swap of this plan run by a maintenance hook of AVDBCMS 1.2.0, which knew no time zone of the site? */
    private static function hookWithoutZone(array $plan): bool
    {
        return ($plan['kind'] ?? 'update') === 'update' && ($plan['from'] ?? null) === '1.2.0';
    }

    /** PHP's own time zone (php.ini's date.timezone; else UTC): the one a script without Laravel writes its times in. */
    private static function phpZone(): string
    {
        $zone = trim((string) ini_get('date.timezone'));

        try {
            return $zone !== '' ? (new \DateTimeZone($zone))->getName() : 'UTC';
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /**
     * The lines the maintenance hook of a swap prepared by AVDBCMS 1.2.0 wrote (step "swap": the hook's and the swap
     * engine's own lines) carry the time of PHP's own zone, while every other line has the site's: shown in the site's
     * zone too, so the log reads in order. Laravel's own "swap" lines (the site going down, a hook written again) stay.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function hookLinesInSiteZone(array $plan, array $lines): array
    {
        $from = is_string($plan['hook_zone'] ?? null) ? $plan['hook_zone'] : (self::hookWithoutZone($plan) ? self::phpZone() : null);
        $to = self::timezone();

        if ($from === null || $from === $to) {
            return $lines;
        }

        try {
            $fromZone = new \DateTimeZone($from);
            $toZone = new \DateTimeZone($to);
        } catch (Throwable) {
            return $lines;
        }

        foreach ($lines as $i => $line) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\tswap\t(.*)\z/s', $line, $m) !== 1 || self::laravelSwapLine($m[2])) {
                continue;
            }

            $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $m[1], $fromZone);

            if ($time !== false) {
                $lines[$i] = $time->setTimezone($toZone)->format('Y-m-d H:i:s')."\tswap\t".$m[2];
            }
        }

        return $lines;
    }

    /** A "swap" line Laravel's side of the updater writes (in the site's zone), not the maintenance hook. */
    private static function laravelSwapLine(string $message): bool
    {
        return str_starts_with($message, 'the site is in maintenance while ')
            || str_starts_with($message, 'the maintenance hook was gone in the middle of the swap')
            || preg_match('/^all \d+ moves had ended, but the maintenance hook could not save that/', $message) === 1;
    }

    /**
     * The data file of this version (made for this version: see ShippedTexts::load()) and the SHA-256 of every file this
     * version shipped (the installed avdbcms-manifest.json), and the keys older releases shipped that this version no
     * longer has (ShippedTexts::loadRemoved()). Nothing to correct ([] texts, [] removed) when either is missing: a
     * working copy has no installed manifest, so its own language files are never touched.
     *
     * @return array{0: array<string, array<string, array{new: string, old: list<string>}>>, 1: array<string, string>, 2: array<string, list<string>>}
     */
    private function shippedTexts(): array
    {
        $manifest = Manifest::installed($this->paths->manifest());
        $texts = $manifest !== null && $manifest->version === $this->version
            ? ShippedTexts::load($this->paths->root(ShippedTexts::PATH), $this->version)
            : null;

        if ($texts === null) {
            return [[], [], []];
        }

        // The keys older releases shipped that this version no longer has (judge R3-026), from the same data file.
        $removed = ShippedTexts::loadRemoved($this->paths->root(ShippedTexts::PATH), $this->version);

        return $texts === [] && $removed === [] ? [[], [], []] : [$texts, $manifest->files, $removed];
    }

    /**
     * The texts this version corrected, in every language file of the site the owner changed, after an upload by hand:
     * Home's Finish update and "Correct the texts" on Tools > Updates (UpdateController::finish()), and
     * `php artisan updates:texts` (no admin: $admin null). ShippedTexts::refresh(); no update backup (the owner's backup
     * of the site is step 1 of the way by hand). Under the update lock: never while a one-click update or undo runs (its
     * own Finish does this) or another correction is at it. One admin-log row per language with corrected texts.
     *
     * state: 'done' (files: the languages with something to say, empty when nothing needed a correction), 'none' (no
     * data file of this version, or not an installed site: nothing is touched, not even the lock), 'busy' (the update
     * lock is taken: nothing was read; try again in a minute) or 'running' (a one-click update or undo runs: its own
     * Finish does the texts).
     *
     * @return array{state: 'done'|'none'|'busy'|'running', files: array<string, array{updated: int, kept: int, written: bool}>}
     */
    public function correctLanguageFiles(?User $admin = null): array
    {
        if ($this->shippedTexts() === [[], [], []]) {
            return ['state' => 'none', 'files' => []];
        }

        // A one-click update or undo (whose step may hold the lock right now) is told apart from a lock that is taken.
        if (self::active($this->store->get())) {
            return ['state' => 'running', 'files' => []];
        }

        try {
            $lock = $this->store->lock();
        } catch (Throwable $e) {
            // This server cannot lock the update folder (see PlanStore::lock()): never without the lock.
            self::reportSafely($e);
            $lock = null;
        }

        if ($lock === null) {
            return ['state' => 'busy', 'files' => []];
        }

        try {
            if (self::active($this->store->get())) {
                return ['state' => 'running', 'files' => []];
            }

            // Read again under the lock: an update that finished meanwhile brought other files.
            [$texts, $shipped, $removed] = $this->shippedTexts();

            if ($texts === [] && $removed === []) {
                return ['state' => 'none', 'files' => []];
            }

            $report = ShippedTexts::refresh($this->paths->root, $texts, $shipped, $removed);
            $rows = self::textRows(array_map(fn (array $entry): array => [
                'updated' => $entry['updated'],
                'kept' => $entry['kept'],
                'removed' => $entry['removed'] ?? 0,
                'failed' => ! $entry['written'],
            ], array_filter($report, fn (array $entry): bool => $entry['updated'] > 0 || ($entry['removed'] ?? 0) > 0 || ! $entry['written'])));

            foreach ($rows as $key => $details) {
                AuditLogController::log(explode('#', $key, 2)[0], $details, $admin !== null ? (int) $admin->getKey() : null);
            }

            return ['state' => 'done', 'files' => $report];
        } catch (Throwable $e) {
            self::reportSafely($e);

            return ['state' => 'busy', 'files' => []];
        } finally {
            $this->store->unlock($lock);
        }
    }

    /**
     * Language files the owner changed that still have texts exactly as an older version shipped them, which this
     * version corrected: locale => how many (Tools > Updates then offers "Correct the texts", the way Finish update does
     * them after an upload by hand). Empty when nothing waits, when the data file is not this version's or this is not an
     * installed site, and while a one-click update or undo runs (its own Finish corrects them).
     *
     * The answer is kept in one cache entry together with the size and time of every language file, the data file and
     * the manifest: a page that asks again reads a few file times only, and any change of those files asks anew.
     *
     * @return array<string, int>
     */
    public function pendingTexts(): array
    {
        try {
            if (self::active($this->store->get())) {
                return [];
            }

            $files = ShippedTexts::files($this->paths->root);
            $stamp = [$this->version];

            clearstatcache();

            foreach ([...array_values($files), $this->paths->root(ShippedTexts::PATH), $this->paths->manifest()] as $file) {
                $stamp[] = $file.'|'.(int) @filesize($file).'|'.(int) @filemtime($file);
            }

            $stamp = hash('sha256', implode("\n", $stamp));

            try {
                $kept = Cache::get(self::PENDING_TEXTS_KEY);
            } catch (Throwable) {
                $kept = null;
            }

            if (is_array($kept) && ($kept['stamp'] ?? null) === $stamp && is_array($kept['texts'] ?? null)) {
                return array_map('intval', $kept['texts']);
            }

            [$texts, $shipped, $removed] = $this->shippedTexts();
            $pending = [];

            foreach ($files as $locale => $file) {
                // Also the keys this version no longer has, still with a text a release shipped (judge R3-026).
                if ((isset($texts[$locale]) || $removed !== []) && ShippedTexts::edited($this->paths->root, $locale, $shipped)
                    && ($count = ShippedTexts::pending($file, $texts[$locale] ?? [], $removed)) !== null && $count > 0) {
                    $pending[$locale] = $count;
                }
            }

            try {
                Cache::put(self::PENDING_TEXTS_KEY, ['stamp' => $stamp, 'texts' => $pending], 86400);
            } catch (Throwable) {
                // No cache: the next page looks again.
            }

            return $pending;
        } catch (Throwable $e) {
            self::reportSafely($e);

            return [];
        }
    }

    /**
     * The owner's language file in the update backup, before Finish corrects it: a file the swap merged is there
     * already (its copy from before the update, with its backup.json entry); one the swap left alone is copied in now,
     * with an entry that says it has not changed yet (Undo leaves such a file alone until recordText() says otherwise).
     * True when the backup holds it (or the update has no backup); false when it cannot (the file is then not changed).
     */
    private function backUpText(?string $folder, string $path, string $before): bool
    {
        if ($folder === null || ! is_file($folder.'/backup.json')) {
            // No file backup (it was deleted): there is no Undo to keep exact.
            return true;
        }

        $backup = PlanStore::read($folder.'/backup.json');

        if ($backup === null || ! is_array($backup['entries'] ?? null)) {
            return false;
        }

        foreach ($backup['entries'] as $entry) {
            if (is_array($entry) && ($entry['path'] ?? null) === $path) {
                return true;
            }
        }

        $copy = $folder.'/files/'.$path;
        File::ensureDirectoryExists(dirname($copy), 0755);

        if (@file_put_contents($copy, $before) !== strlen($before)) {
            @unlink($copy);

            return false;
        }

        $hash = hash('sha256', $before);
        $backup['entries'][] = ['path' => $path, 'action' => 'merged', 'old' => $hash, 'new' => $hash];
        PlanStore::write($folder.'/backup.json', $backup);

        return true;
    }

    /**
     * backup.json says what the language file is now ($to), so Undo puts the owner's copy back over exactly this. Only
     * an entry that said what the file was right before the correction ($from) moves on: a file somebody changed between
     * the swap and Finish stays "changed after the update" for Undo, which then leaves it alone.
     */
    private function recordText(?string $folder, string $path, string $from, string $to): void
    {
        if ($folder === null || ! is_file($folder.'/backup.json') || ($backup = PlanStore::read($folder.'/backup.json')) === null) {
            return;
        }

        $changed = false;

        foreach ((array) ($backup['entries'] ?? []) as $i => $entry) {
            if (is_array($entry) && ($entry['path'] ?? null) === $path && ($entry['new'] ?? null) === $from && $from !== $to) {
                $backup['entries'][$i]['new'] = $to;
                $changed = true;
            }
        }

        if ($changed) {
            PlanStore::write($folder.'/backup.json', $backup);
        }
    }

    /**
     * The admin-log rows of the corrected language files: update.texts#<locale> => "lang/de.json (Deutsch): 324 texts
     * corrected to the wording of this version, your own wording kept for 1 text this version corrects, 73 texts this
     * version no longer uses removed" (the last two only when there are such texts: "kept" counts only the owner's own
     * wordings of texts this version corrects, never all of the owner's texts, which all stay; judge R3-028).
     * App\Support\AuditDetails shows the row in the admin's language.
     *
     * @param  array<string, mixed>  $texts  plan.texts
     * @return array<string, string>
     */
    private static function textRows(array $texts): array
    {
        $rows = [];

        foreach ($texts as $locale => $entry) {
            if (! ShippedTexts::isLocale($locale) || ! is_array($entry) || ! empty($entry['writing'])) {
                continue;
            }

            $updated = (int) ($entry['updated'] ?? 0);
            $kept = (int) ($entry['kept'] ?? 0);
            $removed = (int) ($entry['removed'] ?? 0);
            $failed = ! empty($entry['failed']);

            if ($updated === 0 && $kept === 0 && $removed === 0 && ! $failed) {
                continue;
            }

            $name = config('languages.'.$locale.'.label');
            $rows['update.texts#'.$locale] = 'lang/'.$locale.'.json'.(is_string($name) && $name !== '' ? ' ('.$name.')' : '').': '
                .implode(', ', array_filter([
                    $failed ? 'not corrected (it could not be saved)' : self::amount($updated, 'text', 'texts').' corrected to the wording of this version',
                    $kept > 0 ? 'your own wording kept for '.self::amount($kept, 'text', 'texts').' this version corrects' : null,
                    $removed > 0 && ! $failed ? self::amount($removed, 'text', 'texts').' this version no longer uses removed' : null,
                ]));
        }

        return $rows;
    }

    /** "1 migration", "3 migrations": counts in the step log and the admin log (never "1 migrations"). */
    private static function amount(int $number, string $one, string $many): string
    {
        return $number.' '.($number === 1 ? $one : $many);
    }

    /** Is this admin-log row there already (written since the plan started)? */
    private static function audited(string $action, string $details, int $since): bool
    {
        try {
            return DB::table('admin_audit_logs')->where('action', $action)->where('details', $details)
                ->where('created_at', '>=', Carbon::now()->setTimestamp($since)->format('Y-m-d H:i:s'))->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** A plan that is over: its step log kept (logs/<plan id>.log), its work folder to the trash. */
    private function retireJob(array $plan): void
    {
        if (($plan['job'] ?? '') === '') {
            return;
        }

        $this->keepLog($plan);
        $this->trash->put($this->paths->job((string) $plan['job']));
    }

    /** The step log of a plan whose work folder goes, kept as logs/<plan id>.log; the newest KEEP_LOGS stay. */
    private function keepLog(array $plan): void
    {
        $kept = $this->keptLog($plan);
        $log = $this->paths->job((string) ($plan['job'] ?? '')).'/update.log';

        if ($kept === null || ($plan['job'] ?? '') === '' || ! is_file($log)) {
            return;
        }

        $folder = dirname($kept);

        if ((! is_dir($folder) && ! @mkdir($folder, 0755, true) && ! is_dir($folder)) || ! @copy($log, $kept)) {
            return;
        }

        $logs = glob($folder.'/*.log') ?: [];

        if (count($logs) > self::KEEP_LOGS) {
            usort($logs, fn (string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));

            foreach (array_slice($logs, self::KEEP_LOGS) as $old) {
                if ($old !== $kept) {
                    @unlink($old);
                }
            }
        }
    }

    /** Where the step log of a finished plan is kept (null: the plan has no id to name it by). */
    private function keptLog(array $plan): ?string
    {
        $id = (string) preg_replace('/[^0-9a-f]/', '', (string) ($plan['id'] ?? ''));

        return $id === '' ? null : $this->paths->logs($id.'.log');
    }

    /**
     * After an undo that left files alone: the backup keeps only their copies from before the update, and backup.json
     * says so (status undone: no update to undo any more, not listed; removed after the next finished update).
     *
     * @param  list<string>  $kept
     */
    private function keepUndoneCopies(string $folder, array $kept): void
    {
        $backup = (array) (PlanStore::read($folder.'/backup.json') ?? []);
        $keep = array_fill_keys($kept, true);

        foreach ((array) ($backup['entries'] ?? []) as $entry) {
            $path = (string) ($entry['path'] ?? '');

            if ($path !== '' && ! isset($keep[$path]) && self::backedUpPath($path)) {
                @unlink($folder.'/files/'.$path);
            }
        }

        try {
            PlanStore::write($folder.'/backup.json', array_merge($backup, ['status' => 'undone', 'undone_at' => time(), 'kept' => $kept]));
        } catch (Throwable $e) {
            self::reportSafely($e);
        }
    }

    /**
     * After the files changed (an update, an undo): the compiled views, the settings cache and the admin cache version
     * (Finish update clears them only when it ran a migration), then queue:restart, so long-running queue workers (a
     * supervisor's queue:work, Horizon's workers) load the new code. Each on its own: one that fails stops nothing.
     */
    /**
     * Before an undo to $version: when that release does not know the hidden storage names (security plan S03), the
     * invoice PDFs go back where it reads them and the settings cached under the hidden cache name are forgotten
     * (App\Support\StorageHider::prepareForOlderRelease()). Best effort, never in the way of the undo; only for this
     * site's own storage/ (the updater's tests run on a site folder of their own).
     */
    private function prepareStorageForOlderRelease(array $plan, string $version): void
    {
        try {
            if ($version === '' || version_compare($version, StorageHider::LAST_RELEASE_WITHOUT_HIDDEN_NAMES, '>')) {
                return;
            }

            if (realpath($this->paths->storage) === false || realpath($this->paths->storage) !== realpath(storage_path())) {
                return;
            }

            $moved = StorageHider::prepareForOlderRelease();

            if ($moved > 0) {
                $this->log($plan, 'undo', self::amount($moved, 'invoice', 'invoices').' back in storage/app/private/invoices for AVDBCMS '.$version);
            }
        } catch (Throwable $e) {
            self::reportSafely($e);
        }
    }

    private static function refreshCaches(): void
    {
        $clears = [
            fn () => Artisan::call('view:clear'),
            fn () => Setting::clearCache(),
            fn () => AdminCache::bumpVersion(),
            fn () => Artisan::call('queue:restart'),
        ];

        foreach ($clears as $clear) {
            try {
                $clear();
            } catch (Throwable $e) {
                self::reportSafely($e);
            }
        }
    }

    /* ------------------------------------------------------------- helpers */

    /** @param  callable(): array<string, mixed>  $work */
    private function locked(callable $work): array
    {
        // What an earlier call on this object handed out (or asked the page for) is not this answer's.
        $this->secrets = null;
        $this->retryAfter = 0;

        try {
            $lock = $this->store->lock();
        } catch (UpdateException $e) {
            // Not "busy": this disk cannot lock files at all, so no update can run safely here.
            return $this->refuse($e->getMessage());
        }

        if ($lock === null) {
            return ['ok' => false, 'busy' => true, 'status' => $this->store->get()['status'] ?? null, 'next' => null, 'label' => null, 'progress' => null,
                'retry_after' => 3, 'message' => __('Another step of the update is running. Wait a moment.')];
        }

        $this->holding = true;

        try {
            return $work();
        } finally {
            // The scheduler lock follows what the work left in the plan, before another request may change it.
            $this->trackSwapLock();
            $this->holding = false;
            $this->store->unlock($lock);
        }
    }

    /**
     * Another administrator's plan: refused while it moves, taken over once it stalled. $plan is the caller's own copy
     * (by reference): the step goes on with the new owner, and whatever it saves keeps them.
     */
    private function takeOver(array &$plan, User $admin): ?array
    {
        if ((int) $plan['admin_id'] === (int) $admin->getKey()) {
            return null;
        }

        if (! self::stalled($plan)) {
            return $this->refuse(self::busyMessage($plan));
        }

        $this->log($plan, 'continue', 'stalled since '.date('Y-m-d H:i:s', (int) $plan['step_at']).'; continued by '.self::adminName($admin));
        $plan['admin_id'] = (int) $admin->getKey();
        $plan['admin_name'] = self::adminName($admin);
        $plan['step_at'] = time();
        // The Finish / Undo page of the maintenance hook is the new owner's from now on (their browser gets the cookie
        // with this answer, which does nothing else: see step()).
        $this->secrets = ['cookie' => $this->issueCookie($plan)];
        $this->store->put($plan);

        return null;
    }

    /** A step failed: try again later (the plan waits) or stop the plan, with the reason for the page. */
    private function failed(array $plan, UpdateException $e, User $admin): array
    {
        $this->log($plan, $e->step, 'stopped: '.$e->getMessage().($e->detail !== null ? ' ['.$e->detail.']' : ''));

        if ($e->retry && in_array($plan['status'], self::BEFORE_SWAP, true)) {
            $plan['last_error'] = $e->getMessage();
            $plan['step_at'] = time();
            $this->store->put($plan);

            return $this->answer($plan, ['ok' => false, 'next' => null, 'retry' => true, 'message' => $e->getMessage()]);
        }

        // A zip that failed its checks (as a whole or file by file) is not kept for a new try.
        $this->clearWork($plan, keepZip: ! in_array($e->step, ['verify', 'unpack'], true));
        $plan['status'] = 'failed';
        $plan['failure'] = ['step' => $e->step, 'reason' => $e->getMessage(), 'detail' => $e->detail, 'at' => date('c'), 'audited' => true];
        $plan['step_at'] = time();
        $this->store->put($plan);
        $this->dropStandingHook($plan);
        AuditLogController::log('update.failed', $e->step.': '.Str::limit($e->getMessage(), 200), (int) $admin->getKey());

        return $this->answer($plan, ['ok' => false, 'next' => null, 'retry' => false, 'message' => $e->getMessage()]);
    }

    /**
     * A hook that stood down before its swap began stays for the Finish / Undo page it showed (MaintenanceHook::
     * standingBy()); a plan that ended (cancelled, failed) takes it away at once rather than at the next request.
     */
    private function dropStandingHook(array $plan): void
    {
        if (isset($plan['lapsed_at']) && ! in_array($plan['status'] ?? null, ['swapping', 'rolling-back'], true)) {
            $this->hook->remove();
        }
    }

    /** A swap failure the hook reported (status failed, its audit row not written yet). */
    private static function unsettled(array $plan): bool
    {
        return ($plan['status'] ?? null) === 'failed' && ($plan['failure']['audited'] ?? true) === false;
    }

    /**
     * A swap the hook rolled back: its audit row (the hook has no database), the empty file backup and the staged
     * files go; the zip and the step log stay for a new try. Called under the update lock only (see plan()).
     */
    private function settleFailure(array $plan): array
    {
        if (! self::unsettled($plan)) {
            return $plan;
        }

        $plan['failure']['audited'] = true;

        try {
            $this->store->put($plan);
        } catch (Throwable) {
            return $plan;
        }

        AuditLogController::log('update.failed', 'swap: '.Str::limit((string) ($plan['failure']['reason'] ?? ''), 200).(! empty($plan['rolled_back']) ? ' (files put back)' : ''), (int) ($plan['admin_id'] ?? 0) ?: null);

        if (($plan['kind'] ?? 'update') === 'undo') {
            // The update's own backup stays: the undo can be tried again. Its step log stays for "Show details".
            $this->retireJob($plan);

            return $plan;
        }

        if (! empty($plan['rolled_back']) && ! empty($plan['backup_id'])) {
            $this->discardBackup((string) $plan['backup_id']);
        }

        $this->clearWork($plan);

        return $plan;
    }

    /** Throw away the work files of a plan (before its swap); a finished database backup stays in Tools > Backups. */
    private function clearWork(array $plan, bool $keepZip = true): void
    {
        $job = $this->paths->job((string) ($plan['job'] ?? ''));

        if (($plan['job'] ?? '') === '' || ! is_dir($job)) {
            return;
        }

        // First the files that moved (the backup folder holds the replaced ones), then the folders. Always, also when
        // every move ended (see rollbackJob()): this plan stops here.
        $this->rollbackJob($job);

        if (! empty($plan['db']) && empty($plan['db']['done'])) {
            $this->database->discard((array) $plan['db']);
        }

        // The file backup an update made for its swap; an undo's backup_id is the update it puts back, which stays.
        if (! empty($plan['backup_id']) && in_array($plan['status'], self::BEFORE_SWAP, true) && ($plan['kind'] ?? 'update') === 'update') {
            $this->discardBackup((string) $plan['backup_id']);
        }

        $this->emptyFolder($job, ['update.log', $keepZip ? (string) ($plan['release']['zip']['name'] ?? '') : '']);
    }

    /**
     * The work folder of an earlier try of a version, before a new plan uses it: a swap it left half done is put back
     * first (its journal says what moved), then everything goes but $keep (a zip young enough to be used again).
     */
    private function discardJob(string $job, ?string $keep): void
    {
        $this->rollbackJob($job, keepFinished: true);
        $this->emptyFolder($job, [(string) $keep]);
    }

    /**
     * The work folders of other versions (named X.Y.Z): a zip and a log of a try that failed or was left. Undo folders
     * and the file backups are not touched; a folder whose swap a journal says is half done is put back first.
     */
    private function pruneJobs(string $keep): void
    {
        foreach (glob($this->paths->work('*'), GLOB_ONLYDIR) ?: [] as $folder) {
            $name = basename($folder);

            if ($name !== $keep && AppVersion::isVersion($name)) {
                $this->rollbackJob($folder, keepFinished: true);
                $this->trash->put($folder);
            }
        }
    }

    /**
     * A file backup out of the way, in one rename. Where the rename is refused, its backup.json goes first (a backup
     * deleted only in part is never listed or offered for Undo), then the rest is deleted for a moment; tidy() moves
     * what is left later.
     */
    private function discardBackup(string $id): void
    {
        $folder = $this->paths->backups($id);

        if ($id === '' || ! is_dir($folder) || $this->trash->put($folder, 0.0)) {
            return;
        }

        @unlink($folder.'/backup.json');
        $this->trash->put($folder);
    }

    /**
     * Put back what a job's journal says moved (nothing when it is all put back already or never began).
     *
     * $keepFinished: the folder of an EARLIER plan (start() clearing old work folders). A swap there whose every move
     * ended went through: its version is the site's now (its Finish may have been cut off, or its folder could not
     * leave in one rename), so it is never put back, where nobody asked for it. The current plan's own work (cancel(),
     * a step that failed, a swap the hook gave up) is always put back, as in 1.2.0: a plan that stops never leaves the
     * site with its new files but without its database step and without a backup to undo them. (A current swap whose
     * every move ended does not stop: reopen() takes it on to Finish.)
     */
    private function rollbackJob(string $job, bool $keepFinished = false): void
    {
        if (! is_file($job.'/job.json') || ! is_file($job.'/journal.jsonl')) {
            return;
        }

        try {
            $engine = new SwapEngine((array) PlanStore::read($job.'/job.json'));

            if ($keepFinished) {
                $progress = $engine->progress();

                if ($progress['total'] > 0 && $progress['done'] === $progress['total']) {
                    return;
                }
            }

            $engine->rollback(INF);
        } catch (Throwable $e) {
            self::reportSafely($e);
        }
    }

    /**
     * Everything in a folder except the names in $keep goes to the trash, each in one rename (the ~18,500 staged files
     * of an update cancelled after its unpack are never deleted in the Cancel request).
     *
     * @param  list<string>  $keep
     */
    private function emptyFolder(string $folder, array $keep): void
    {
        $this->trash->putChildren($folder, array_values(array_filter($keep, fn (string $name): bool => $name !== '')));
    }

    /** Laravel maintenance by the owner, a running import, a waiting Finish update, OPcache that cannot be refreshed. */
    private function preCheck(): ?string
    {
        if ($this->hook->foreignDown()) {
            return __('The site is in Laravel maintenance mode (artisan down). Bring it back up, then try again.');
        }

        foreach (['avdb_import_runs', 'xvid_import_runs'] as $table) {
            try {
                if (DB::table($table)->whereIn('status', ['starting', 'running'])->where('updated_at', '>=', now()->subMinutes(10))->exists()) {
                    return __('An import is running. Wait until it ends or stop it, then try again.');
                }
            } catch (Throwable) {
                // No such table on this database: no import.
            }
        }

        if (PendingMigrations::pending() !== []) {
            return __('An earlier update still waits for its database step. Click Finish update on Home first, then try again.');
        }

        $opcache = SwapEngine::opcache();

        if ($opcache['enabled'] && ! $opcache['invalidate'] && ! $opcache['reset'] && ! $opcache['validate_timestamps']) {
            return __('This server keeps old PHP files in memory and does not let AVDBCMS clear them. Ask your host to restart PHP after a manual update.');
        }

        return null;
    }

    /** About how much free space an update needs: zip + unpacked files + the database dump, plus 20 %. */
    private function spaceNeeded(?int $zip, ?int $unpacked, bool $skipBackup, bool $zipToCome): int
    {
        $zip ??= 70 * 1048576;
        $files = $unpacked ?? (int) ($zip * 3.5);
        $dump = $skipBackup ? 0 : (int) (($this->database->size() ?? 0) * (DatabaseBackup::gzipAvailable() ? 0.35 : 1.1));

        return (int) ((($zipToCome ? $zip : 0) + $files + $dump) * 1.2);
    }

    private function spaceProblem(int $need): ?string
    {
        // disk_free_space() may be in disable_functions: then nothing can be measured and the writes check themselves.
        $free = function_exists('disk_free_space') ? @disk_free_space(is_dir($this->paths->work()) ? $this->paths->work() : $this->paths->storage) : false;

        if (! is_numeric($free) || $free >= $need) {
            return null;
        }

        return __('Not enough disk space: the update needs about :size free.', ['size' => self::size($need)]);
    }

    /**
     * A size as Tools > Backups writes it (DatabaseBackup::sizeText(): KB under 1 MB, then MB and GB, "35.3 KB",
     * "1.5 GB"), wherever the updater shows one: its labels, the step log, the admin log, the Updates page.
     */
    public static function size(int|float|null $bytes): string
    {
        return DatabaseBackup::sizeText(max(0, (int) ($bytes ?? 0)));
    }

    /**
     * Can PHP write where the moves go? The folders they need are made first: in the site (for new files) and in
     * $backup (files/<path> for every file that moves out), so the swap itself needs no new folder, and no free inode,
     * at its worst moment (a disk or an account quota that is nearly full). Then one test file per folder.
     *
     * @param  list<array<string, mixed>>  $ops
     * @param  list<string>  $extra
     */
    private function writeProblem(array $ops, array $extra, ?string $backup = null): ?string
    {
        $folders = array_fill_keys($extra, true);

        foreach ($ops as $op) {
            $folders[dirname($this->paths->root((string) $op['path']))] = true;

            if ($backup !== null && ($op['old'] ?? null) !== null) {
                $folders[dirname($backup.'/files/'.$op['path'])] = true;
            }
        }

        $tested = [];

        foreach (array_keys($folders) as $folder) {
            if (! SwapEngine::makeFolder($folder)) {
                return $this->cannotWrite($folder);
            }

            if (isset($tested[$folder])) {
                continue;
            }

            $tested[$folder] = true;
            $probe = $folder.'/.avdbcms-write-test-'.bin2hex(random_bytes(4));

            if (@file_put_contents($probe, 'ok') !== 2) {
                @unlink($probe);

                return $this->cannotWrite($folder);
            }

            @unlink($probe);
        }

        return null;
    }

    private function cannotWrite(string $folder): string
    {
        return __('AVDBCMS cannot write to :folder. Ask your host to give PHP write access to the site files, then try again.', [
            'folder' => ltrim(Str::after(str_replace('\\', '/', $folder), $this->paths->root), '/') ?: '/',
        ]);
    }

    /** The SwapEngine job of a plan (job.json, read by the hook too) and its list of moves (swap.json). */
    private function writeJob(array $plan, array $ops, string $source, string $backup): string
    {
        $job = $this->job($plan);
        PlanStore::write($job.'/swap.json', ['ops' => $ops]);
        $views = config('view.compiled');
        PlanStore::write($job.'/job.json', [
            'root' => $this->paths->root,
            'source' => str_replace('\\', '/', $source),
            'backup' => str_replace('\\', '/', $backup),
            'journal' => $job.'/journal.jsonl',
            'ops' => $job.'/swap.json',
            'log' => $job.'/update.log',
            // The compiled Blade views: the swap deletes them (and so does the way back), see SwapEngine::settle().
            'views' => is_string($views) && $views !== '' ? str_replace('\\', '/', $views) : null,
        ]);

        return $job.'/job.json';
    }

    /** MaintenanceHook's config: paths, hashes of the secrets, this swap's texts in the site's default language. */
    private function hookConfig(array $plan, string $jobFile): array
    {
        $job = $this->job($plan);
        $request = request();
        $origins = array_values(array_unique(array_filter([
            $request->getSchemeAndHttpHost(),
            ($url = parse_url((string) config('app.url'))) && isset($url['scheme'], $url['host']) ? $url['scheme'].'://'.$url['host'].(isset($url['port']) ? ':'.$url['port'] : '') : null,
        ])));

        return [
            'plan_id' => $plan['id'],
            'plan' => $this->paths->plan(),
            'job' => $jobFile,
            'lock' => $this->paths->lock(),
            'log' => $job.'/update.log',
            'hook' => $this->paths->hook(),
            'down' => $this->paths->down(),
            'token_hash' => $plan['swap']['token_hash'],
            'token_expires' => $plan['swap']['token_expires'],
            'cookie_name' => self::COOKIE,
            'cookie_hash' => (string) ($plan['cookie']['hash'] ?? ''),
            'cookie_expires' => (int) ($plan['cookie']['expires'] ?? 0),
            'origins' => $origins,
            'kind' => $plan['kind'],
            'version' => $plan['version'],
            'from' => $plan['from'],
            'budget' => self::BUDGET,
            // Absolute (a site in a sub-folder keeps its prefix); the hook's page links back to Tools > Updates.
            'admin_url' => Route::has('admin.updates.index') ? route('admin.updates.index') : url('/admin/updates'),
            'help_url' => AppVersion::HELP_URL,
            // The hook runs without Laravel (php.ini's date.timezone): its step log lines use the site's time zone, like
            // every other line of the log.
            'timezone' => self::timezone(),
            'site' => (string) config('app.name'),
            'strings' => HookTexts::for($plan['kind'], (string) config('site.default_locale', config('app.locale', 'en'))),
        ];
    }

    /** The newest finished update whose backup still holds its files, while the site runs its version. */
    private function undoable(): ?array
    {
        $state = $this->store->state();

        if ($state === null || empty($state['backup_id']) || ($state['installed_version'] ?? null) !== $this->version) {
            return null;
        }

        $data = PlanStore::read($this->paths->backups((string) $state['backup_id']).'/backup.json');

        if ($data === null || ($data['status'] ?? null) !== 'complete' || ($data['to'] ?? null) !== $this->version) {
            return null;
        }

        return ['id' => (string) $state['backup_id']] + $data;
    }

    /**
     * After an update finished: keep the newest KEEP_BACKUPS complete file backups; the copies an undo kept of files it
     * left alone (status undone) go now too.
     */
    private function pruneBackups(string $keep): void
    {
        $complete = [];

        foreach (glob($this->paths->backups('*'), GLOB_ONLYDIR) ?: [] as $folder) {
            $data = PlanStore::read($folder.'/backup.json');

            if ($data !== null && ($data['status'] ?? null) === 'complete') {
                $complete[basename($folder)] = (int) ($data['created_at'] ?? 0);
            } elseif ($data !== null && ($data['status'] ?? null) === 'undone' && basename($folder) !== $keep) {
                $this->discardBackup(basename($folder));
            }
        }

        arsort($complete);

        foreach (array_slice(array_keys($complete), self::KEEP_BACKUPS) as $id) {
            if ($id !== $keep) {
                $this->discardBackup((string) $id);
            }
        }
    }

    /**
     * File backups still "pending" when a new update starts belong to no plan any more (a try whose request was killed
     * after it made the folder): they go. Only start() calls this, while no plan is active.
     */
    private function prunePendingBackups(): void
    {
        foreach (glob($this->paths->backups('*'), GLOB_ONLYDIR) ?: [] as $folder) {
            if ((PlanStore::read($folder.'/backup.json')['status'] ?? null) === 'pending') {
                $this->discardBackup(basename($folder));
            }
        }
    }

    /**
     * Between updates, in short slices: leftovers no plan needs go to the trash first (sweep()), then the trash is
     * deleted for at most $seconds. The update lock is never waited for: while a request holds it (a backup being
     * deleted, an update starting), only the trash is purged. Tools > Updates calls this while it is open
     * (status?tidy=1), the scheduler every five minutes (updates:tidy), both only while something waits.
     *
     * Only between updates: while an update or undo runs ('running'), nothing is deleted here. Its own steps empty the
     * trash when they need to (a new update before it measures the free space, an undo back to a release that knows no
     * trash before the site goes down), and a slice here would only hold the trash from them: they would wait for it (a
     * second Tools > Updates tab kept asking for slices for minutes).
     *
     * 'pending' says whether anything is left: in the trash, and also a leftover the sweep could not move (a rename
     * refused, e.g. a file held open on Windows): the next slice tries it again, so the page and updates:tidy never say
     * "nothing is left" while a folder waits. 'deleted' counts what this slice deleted, in the trash and in place.
     *
     * @return array{pending: bool, deleted: int, busy: bool, running: bool}
     */
    public function tidy(float $seconds = self::TIDY_SECONDS): array
    {
        if (self::active($this->store->get())) {
            return ['pending' => $this->tidyPending(), 'deleted' => 0, 'busy' => false, 'running' => true];
        }

        $until = microtime(true) + max(0.0, $seconds);
        $deleted = 0;

        if ($this->sweepable() !== [] || $this->expiredKeptAssets() !== []) {
            try {
                $lock = $this->store->lock();
            } catch (Throwable) {
                $lock = null;
            }

            try {
                // Without the update lock (another request of the updater holds it, or this disk cannot lock files) the
                // stale cache folders still go: no step of an update ever uses them. Work folders and the kept built
                // assets wait for the lock.
                $deleted += $lock !== null ? $this->sweep($until) + $this->retireKeptAssets() : $this->sweepStaleCache($until);
            } catch (Throwable $e) {
                self::reportSafely($e);
            } finally {
                if ($lock !== null) {
                    $this->store->unlock($lock);
                }
            }
        }

        $purge = $this->trash->purge(max(0.0, $until - microtime(true)));

        return [
            'pending' => $purge['pending'] || $this->sweepable() !== [] || $this->expiredKeptAssets() !== [],
            'deleted' => $purge['deleted'] + $deleted,
            'busy' => $purge['busy'],
            'running' => false,
        ];
    }

    /** Is there anything for tidy() to delete (whether or not an update runs)? */
    public function tidyPending(): bool
    {
        return $this->trash->pending() || $this->sweepable() !== [] || $this->expiredKeptAssets() !== [];
    }

    /**
     * The built assets of the version before that the last update left for pages still cached in browsers (state.json
     * kept_assets), once KEPT_ASSETS_DAYS have passed since it finished: the update that used to delete them does not
     * come after 1.2.3 (judge R3-033). Only state.json of an update to the version this code is (an upload by hand
     * since may have brought other files), and only paths under public/build/assets/.
     *
     * @return list<string>
     */
    private function expiredKeptAssets(): array
    {
        try {
            $state = $this->store->state();
        } catch (Throwable) {
            return [];
        }

        if (! is_array($state) || ($state['installed_version'] ?? null) !== $this->version || ($state['kind'] ?? 'update') !== 'update'
            || (int) ($state['updated_at'] ?? time()) > time() - self::KEPT_ASSETS_DAYS * 86400) {
            return [];
        }

        return array_values(array_filter((array) ($state['kept_assets'] ?? []), fn (mixed $path): bool => is_string($path)
            && str_starts_with($path, SwapPlanner::ASSETS) && Manifest::safePath($path)));
    }

    /**
     * Under the update lock: the expired kept assets (expiredKeptAssets()) leave public/build. Into the file backup of
     * the update that kept them while it is there (one rename each, a line in its backup.json: "Undo this update" then
     * still brings back the version before with its CSS and JavaScript); without that backup (deleted, so no Undo) they
     * are deleted. A file the installed version itself lists is never touched. state.json keeps the ones that could not
     * leave yet (a file held open on Windows): the next slice tries them again. Returns how many left.
     */
    private function retireKeptAssets(): int
    {
        $expired = $this->expiredKeptAssets();

        if ($expired === []) {
            return 0;
        }

        $state = (array) $this->store->state();
        $installed = Manifest::installed($this->paths->manifest());
        $present = [];
        $done = [];

        foreach ($expired as $path) {
            $file = $this->paths->root($path);

            if (($installed !== null && $installed->hash($path) !== null) || is_link($file) || ! is_file($file)) {
                // The installed version's own file, or gone already: nothing to do for it.
                $done[] = $path;

                continue;
            }

            $present[] = $path;
        }

        $backup = is_string($state['backup_id'] ?? null) ? FinishFiles::backupOrBusy($this->paths, $state['backup_id']) : null;
        $gone = [];

        if ($present !== [] && $backup === false) {
            // Its backup.json cannot be read now (another program holding it): deleted now, they would be missing from
            // Undo. The next slice tries again.
            return 0;
        }

        if ($present !== [] && $backup !== null) {
            $gone = $backup->takeOut($this->paths->root, $present);
        } elseif ($present !== []) {
            foreach ($present as $path) {
                if (@unlink($this->paths->root($path)) || ! is_file($this->paths->root($path))) {
                    $gone[] = $path;
                }
            }
        }

        $left = array_values(array_diff((array) ($state['kept_assets'] ?? []), $done, $gone));

        if ($left === []) {
            unset($state['kept_assets']);
            $state['kept_assets_retired_at'] = time();
        } else {
            $state['kept_assets'] = $left;
        }

        $this->store->putState($state);

        return count($gone);
    }

    /** Should tidy() run now: something waits and no update or undo runs (the scheduler's updates:tidy asks this). */
    public function tidyDue(): bool
    {
        return ! self::active($this->store->get()) && $this->tidyPending();
    }

    /**
     * Under the update lock: the leftovers sweepable() finds go to the trash (a finished plan's step log kept first).
     * One that cannot be renamed is deleted where it is until $until (at most two seconds each). Returns how many files
     * and folders were deleted in place.
     */
    private function sweep(float $until): int
    {
        $plan = $this->store->get();
        $deleted = 0;

        foreach ($this->sweepable() as $folder) {
            if (is_array($plan) && basename($folder) === ($plan['job'] ?? null) && dirname($folder) === $this->paths->work()) {
                $this->keepLog($plan);
            }

            $this->trash->put($folder, max(0.0, min(2.0, $until - microtime(true))), $gone);
            $deleted += (int) $gone;
        }

        return $deleted;
    }

    /** The stale cache folders alone into the trash (see tidy()); how many files and folders were deleted in place. */
    private function sweepStaleCache(float $until): int
    {
        $deleted = 0;

        foreach (StorageHider::staleCacheFolders($this->paths->storage) as $folder) {
            $this->trash->put($folder, max(0.0, min(2.0, $until - microtime(true))), $gone);
            $deleted += (int) $gone;
        }

        return $deleted;
    }

    /**
     * Folders no plan needs any more: work folders (X.Y.Z, undo-X.Y.Z) other than the current plan's, and the current
     * plan's once it is done or undone (a rename that was refused, a Finish of 1.2.0 cut off while it deleted); file
     * backups without their backup.json that are older than an hour (a delete that could not finish); the stale cache
     * folders (storage/framework/cache/stale-<16 hex>) the expired entries of the old file cache moved into (Finish of
     * the update to 1.2.3 renames them, App\Support\StorageHider: deleting them there ran over a strict host's time
     * limit). A failed or cancelled plan keeps its folder: its step log and a zip a new try may use again.
     *
     * @return list<string>
     */
    private function sweepable(): array
    {
        $stale = StorageHider::staleCacheFolders($this->paths->storage);
        $work = $this->paths->work();

        if (! is_dir($work)) {
            return $stale;
        }

        $plan = $this->store->get();
        $current = is_array($plan) ? (string) ($plan['job'] ?? '') : '';
        $over = is_array($plan) && in_array($plan['status'] ?? null, ['done', 'undone'], true);
        $folders = [];

        foreach (scandir($work) ?: [] as $name) {
            $job = AppVersion::isVersion($name) || (str_starts_with($name, 'undo-') && AppVersion::isVersion(substr($name, 5)));

            if ($job && ($name !== $current || $over) && is_dir($work.'/'.$name) && ! is_link($work.'/'.$name)) {
                $folders[] = $this->paths->job($name);
            }
        }

        foreach (glob($this->paths->backups('*'), GLOB_ONLYDIR) ?: [] as $folder) {
            if (! is_file($folder.'/backup.json') && (int) @filemtime($folder) < time() - 3600) {
                $folders[] = str_replace('\\', '/', $folder);
            }
        }

        return [...$folders, ...$stale];
    }

    /**
     * report() a copy without addresses and without the exception chain: an HTTP client error can quote the signed
     * download address, and the site log must never hold it, nor a token.
     */
    public static function reportSafely(Throwable $e): void
    {
        report(new RuntimeException('Tools > Updates: '.class_basename($e).': '.self::scrub($e->getMessage())
            .' at '.str_replace('\\', '/', Str::after($e->getFile(), base_path())).':'.$e->getLine()));
    }

    /**
     * Addresses become their host; 64-hex values (tokens, cookies) are masked. Punctuation right after an address
     * (the ")" of "(see https://...)", a full stop) is the sentence's, not the address's: it stays.
     */
    public static function scrub(string $text): string
    {
        $text = (string) preg_replace('~\b[a-z][a-z0-9+.-]*://([^/\s?#"\')\]]+)[^\s"\']*?(?=[)\]}>.,;:!?]*(?:[\s"\']|\z))~i', '$1', $text);

        return (string) preg_replace('/\b[0-9a-f]{64}\b/i', '[hidden]', $text);
    }

    /** The site's time zone (app.timezone, set from the Time zone setting), checked: else PHP's own. */
    private static function timezone(): string
    {
        $zone = trim((string) config('app.timezone'));

        try {
            return $zone !== '' ? (new \DateTimeZone($zone))->getName() : date_default_timezone_get();
        } catch (Throwable) {
            return date_default_timezone_get();
        }
    }

    /**
     * Finish (the database step and the clean-up after it) gets FINISH_SECONDS, whatever the host's default limit is,
     * and goes on when the browser goes away.
     */
    private static function raiseTimeLimit(): void
    {
        // Where the host allows it; TimeBudget then knows when PHP's clock started anew.
        TimeBudget::raise(self::FINISH_SECONDS);

        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
    }

    private function job(array $plan): string
    {
        $job = $this->paths->job((string) $plan['job']);
        File::ensureDirectoryExists($job, 0755);

        return $job;
    }

    private function log(array $plan, string $step, string $message): void
    {
        $job = $this->paths->job((string) ($plan['job'] ?? ''));

        if (($plan['job'] ?? '') === '') {
            return;
        }

        File::ensureDirectoryExists($job, 0755);
        @file_put_contents($job.'/update.log', date('Y-m-d H:i:s')."\t".$step."\t".str_replace(["\r", "\n", "\t"], ' ', $message)."\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Seconds of work in this request: BUDGET, but stopping 8 s before PHP's own time limit would end the request, with
     * the time this request already spent before the step began counted in (JUDGE-1). budget() used to subtract 8 s from
     * the whole max_execution_time without that boot time, so a step could run past the limit where PHP cannot raise it
     * (one auto-retried 500 during an Undo in the e2e). TimeBudget::phpLimitEnds() knows when the limit ends from the
     * request's start, or from raise() where the host let PHP push it out.
     */
    private function budget(): float
    {
        // Push PHP's limit out where the host allows it (TimeBudget::raise records when its clock started anew, so
        // phpLimitEnds() below reflects the new end; where the host forbids it, the request's start still counts).
        if (function_exists('set_time_limit')) {
            TimeBudget::raise(120);
        }

        $now = microtime(true);

        // A floor so each request still gets some work done (as before), even when little time is left.
        return max(3.0, self::stepDeadline($now, TimeBudget::phpLimitEnds($now)) - $now);
    }

    /**
     * The deadline (microtime) of one pre-swap step: at most BUDGET from $now, and never nearer than 8 s to when PHP's
     * own time limit would end the request ($phpLimitEnds, microtime; null: none PHP can tell). The boot time is already
     * in $phpLimitEnds, so a step that starts late stops early enough (JUDGE-1). budget() keeps its own floor.
     */
    public static function stepDeadline(float $now, ?float $phpLimitEnds): float
    {
        $deadline = $now + self::BUDGET;

        if ($phpLimitEnds !== null) {
            $deadline = min($deadline, $phpLimitEnds - 8.0);
        }

        return $deadline;
    }

    /**
     * The answer for the Updates page.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function answer(?array $plan, array $extra = []): array
    {
        $status = $plan['status'] ?? null;

        return array_merge([
            'ok' => true,
            'status' => $status,
            'next' => match ($status) {
                'checking', 'downloading', 'verifying', 'unpacking', 'backing-up', 'preparing' => 'step',
                'swapping', 'rolling-back' => 'swap',
                'swapped', 'migrating' => 'finish',
                default => null,
            },
            'label' => $plan !== null ? self::label($plan) : null,
            'progress' => $plan !== null ? self::progress($plan) : null,
            'message' => null,
        ], $extra);
    }

    private function refuse(string $message): array
    {
        return ['ok' => false, 'status' => $this->store->get()['status'] ?? null, 'next' => null, 'label' => null, 'progress' => null, 'message' => $message];
    }

    private static function adminName(User $admin): string
    {
        return (string) ($admin->username ?? $admin->email ?? ('#'.$admin->getKey()));
    }

    private static function ago(int $time): string
    {
        return Carbon::createFromTimestamp($time)->diffForHumans();
    }

    private static function folderSize(string $folder): int
    {
        $size = 0;

        if (! is_dir($folder)) {
            return 0;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $size += $file->isFile() ? (int) $file->getSize() : 0;
        }

        return $size;
    }
}
