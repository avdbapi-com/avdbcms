<?php

namespace App\Http\Controllers\Admin;

use App\Support\AuditDetails;
use App\Support\ImportAudit;
use App\Support\OutboundUrl;
use App\Console\Commands\ImportXvidVideos;
use App\Jobs\RunXvidImport;
use App\Models\Category;
use App\Models\Tag;
use App\Models\Video;
use App\Models\XvidImportRun;
use App\Models\XvidImportSchedule;
use App\Support\AvdbStarterViews;
use App\Support\Environment;
use App\Support\ImportTombstones;
use App\Support\PhpBinary;
use App\Support\RuntimeEnv;
use App\Support\ShellRunner;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class XvidImportController
{
    private const DEFAULT_API_BASE = ImportXvidVideos::DEFAULT_API_BASE;

    // Category set a cron schedule falls back to when none was ticked (same as the seeded default schedule).
    public const DEFAULT_SCHEDULE_CATEGORIES = [65];

    private const API_SUMMARY_CACHE_SECONDS = 600;

    /** Delete in id batches this size so a huge imported-video set never overflows the DB's bound-parameter limit. */
    private const DELETE_ID_CHUNK = 5000;

    public function index()
    {
        $stats = $this->cachedLocalStats();
        $apiSummary = $this->cachedApiSummary();

        $hasImportRuns = Schema::hasTable('xvid_import_runs');
        if ($hasImportRuns) {
            $this->markStaleImportRuns();
        }

        $latestRun = $hasImportRuns
            ? XvidImportRun::latest('id')->first()
            : null;

        $recentRuns = $hasImportRuns
            ? XvidImportRun::latest('id')->limit(15)->get()
            : collect();

        $latestRunPayload = $latestRun ? $this->formatRun($latestRun) : null;

        self::ensureDefaultScheduleExists();

        $importSchedules = Schema::hasTable('xvid_import_schedules')
            ? XvidImportSchedule::latest('id')->limit(20)->get()
            : collect();

        $xvidCategories = ImportXvidVideos::CATEGORY_MAP;
        $defaultApiBase = self::DEFAULT_API_BASE;
        $starterViewModes = AvdbStarterViews::modes();
        $starterViewDefaults = AvdbStarterViews::defaults();

        return view('admin.xvid-import.index', compact(
            'stats',
            'apiSummary',
            'xvidCategories',
            'latestRun',
            'recentRuns',
            'latestRunPayload',
            'importSchedules',
            'defaultApiBase',
            'starterViewModes',
            'starterViewDefaults'
        ));
    }

    /**
     * Read the provider's advertised catalog total for the specification card.
     * The importer itself remains usable when this optional metadata request is
     * unavailable; the card falls back to N/A in that case.
     *
     * @return array{available:bool,total:int,pages:int,page_size:int,categories:int}
     */
    private function cachedApiSummary(): array
    {
        $cacheKey = 'xvidapi_admin_api_summary_v4';
        $cached = Cache::get($cacheKey);

        // Only a validated provider response is cacheable. This also clears
        // unavailable values written by older versions so a transient outage
        // cannot keep the card stuck on N/A for the full cache window.
        if (is_array($cached) && ($cached['available'] ?? false) === true) {
            return $cached;
        }
        if ($cached !== null) {
            Cache::forget($cacheKey);
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0',
                    'Accept' => 'application/json',
                ])
                ->get(self::DEFAULT_API_BASE, [
                    'ac' => 'list',
                    'at' => 'json',
                    'pagesize' => 100,
                ]);

            $data = $response->json();
            $totalRaw = is_array($data) ? ($data['total'] ?? null) : null;
            $pageCountRaw = is_array($data) ? ($data['pagecount'] ?? null) : null;
            $limitRaw = is_array($data) ? ($data['limit'] ?? null) : null;
            $validInteger = static fn (mixed $value): bool => (is_int($value)
                || (is_string($value) && preg_match('/^\d+$/', $value) === 1))
                && filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) !== false;

            if (! $response->successful() || ! is_array($data)
                || ! in_array($data['code'] ?? null, [1, '1'], true)
                || ! $validInteger($totalRaw) || ! $validInteger($pageCountRaw)
                || ! $validInteger($limitRaw) || (int) $limitRaw < 1
                || ((int) $totalRaw > 0 && (int) $pageCountRaw < 1)) {
                return ['available' => false, 'total' => 0, 'pages' => 0, 'page_size' => 0, 'categories' => 0];
            }

            $total = (int) $totalRaw;
            $pages = $total === 0 ? 0 : (int) $pageCountRaw;
            $pageSize = (int) $limitRaw;
            $summary = [
                'available' => true,
                'total' => $total,
                'pages' => $pages,
                'page_size' => $pageSize,
                'categories' => is_array($data) && is_array($data['class'] ?? null)
                    ? count($data['class'])
                    : count(ImportXvidVideos::CATEGORY_MAP),
            ];

            Cache::put($cacheKey, $summary, now()->addSeconds(self::API_SUMMARY_CACHE_SECONDS));

            return $summary;
        } catch (\Throwable $e) {
            Log::notice('XVIDAPI specification metadata unavailable: '.$e->getMessage());

            return ['available' => false, 'total' => 0, 'pages' => 0, 'page_size' => 0, 'categories' => 0];
        }
    }

    /**
     * The API base an import uses: an http(s) address on the internet, without its trailing slash; anything else (empty,
     * not an address, this server or a private network) is the default XVIDAPI address.
     */
    private function normalizeApiUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');

        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            || ! OutboundUrl::isPublic($url)) {
            return self::DEFAULT_API_BASE;
        }

        return $url;
    }

    public function testConnection(Request $request)
    {
        $raw = trim((string) $request->input('api_base_url', ''));

        // An address that is not on the internet is never fetched (see AvdbImportController::testConnection()).
        if ($raw !== '' && filter_var($raw, FILTER_VALIDATE_URL) && ! OutboundUrl::isPublic($raw)) {
            return response()->json(['success' => false, 'message' => OutboundUrl::refusal()]);
        }

        $apiBase = $this->normalizeApiUrl($raw);

        $start = microtime(true);
        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
                    'Accept' => 'application/json',
                ])
                ->withOptions(OutboundUrl::options($apiBase))
                ->get($apiBase, ['ac' => 'detail', 'at' => 'json', 'pagesize' => 1]);

            $elapsedMs = (int) round((microtime(true) - $start) * 1000);

            if (! $response->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => __('API returned HTTP status :status', ['status' => $response->status()]),
                    'response_time_ms' => $elapsedMs,
                ]);
            }

            $data = $response->json();
            if (! is_array($data) || ! isset($data['code'])) {
                return response()->json([
                    'success' => false,
                    'message' => __('Invalid JSON response from XVIDAPI.'),
                    'response_time_ms' => $elapsedMs,
                ]);
            }

            $totalVideos = (int) ($data['total'] ?? 0);
            $classesCount = count($data['class'] ?? ImportXvidVideos::CATEGORY_MAP);

            return response()->json([
                'success' => true,
                'total' => $totalVideos,
                'formatted_total' => number_format($totalVideos),
                'response_time_ms' => $elapsedMs,
                'categories_count' => $classesCount,
                // two numbers in one line: the label form reads right for every number in every language
                'message' => __('Connected. Videos: :total. Categories: :cats.', [
                    'total' => number_format($totalVideos),
                    'cats' => $classesCount,
                ]),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => __('Connection failed: :error', ['error' => $e->getMessage()]),
            ]);
        }
    }

    public function startImport(Request $request)
    {
        $data = $request->validate([
            'api_base_url' => 'nullable|string|max:500',
            'categories' => 'nullable|array',
            'categories.*' => 'integer',
            'pages' => 'nullable|integer|min:1|max:50000',
            'start_page' => 'nullable|integer|min:1',
            'pagesize' => 'nullable|integer|min:1|max:100',
            'delay' => 'nullable|integer|min:0|max:10000',
            'skip_thumbs' => 'nullable|boolean',
            'skip_tags' => 'nullable|boolean',
            'dry_run' => 'nullable|boolean',
            'ids' => 'nullable|string|max:20000',
            'search_wd' => 'nullable|string|max:150',
            'search_code' => 'nullable|string|max:100',
            'search_actor' => 'nullable|string|max:150',
            'search_director' => 'nullable|string|max:150',
            'search_writer' => 'nullable|string|max:150',
            'search_category' => 'nullable|string|max:150',
            'updated_hours' => 'nullable|integer|min:0|max:8760',
            'year' => ['nullable', 'string', 'max:9', 'regex:/^\d{4}(-\d{4})?$/'],
            'search_source_language' => ['nullable', 'string', 'max:10', 'regex:/^[a-z]{2,3}(-[a-z]{2,4})?$/'],
            'translate_tags' => 'nullable|boolean',
            'sort_direction' => 'nullable|in:desc,asc',
            'starter_views_mode' => 'nullable|string',
            'starter_views_min' => 'nullable|integer|min:0',
            'starter_views_max' => 'nullable|integer|min:0',
            'starter_views_spread_days' => 'nullable|integer|min:1',
            'starter_views_daily_stats' => 'nullable|boolean',
            'starter_views_existing_zero' => 'nullable|boolean',
        ]);

        $data['delay'] = (int) ($data['delay'] ?? 0);
        $data['start_page'] = (int) ($data['start_page'] ?? 1);
        $data['pages'] = (int) ($data['pages'] ?? 1);
        $data['pagesize'] = (int) ($data['pagesize'] ?? 50);
        $data['sort_direction'] = $data['sort_direction'] ?? 'desc';

        $ids = trim((string) ($data['ids'] ?? ''));
        $categories = array_values(array_filter(array_map('intval', (array) ($data['categories'] ?? []))));

        if ($ids === '' && $categories === []) {
            return response()->json([
                'success' => false,
                'message' => __('Please select at least one category or enter video IDs.'),
            ], 422);
        }

        $settings = [
            'api_base_url' => $this->normalizeApiUrl((string) ($data['api_base_url'] ?? '')),
            'categories' => $categories,
            'pages' => (int) ($data['pages'] ?? 1),
            'start_page' => (int) ($data['start_page'] ?? 1),
            'pagesize' => (int) ($data['pagesize'] ?? 50),
            'delay' => (int) ($data['delay'] ?? 0),
            'skip_thumbs' => $request->boolean('skip_thumbs', true),
            'skip_tags' => $request->boolean('skip_tags'),
            'dry_run' => $request->boolean('dry_run'),
            'ids' => $ids,
            'search_wd' => trim((string) ($data['search_wd'] ?? '')),
            'search_code' => trim((string) ($data['search_code'] ?? '')),
            'search_actor' => trim((string) ($data['search_actor'] ?? '')),
            'search_director' => trim((string) ($data['search_director'] ?? '')),
            'search_writer' => trim((string) ($data['search_writer'] ?? '')),
            'search_category' => trim((string) ($data['search_category'] ?? '')),
            'updated_hours' => (int) ($data['updated_hours'] ?? 0),
            'year' => trim((string) ($data['year'] ?? '')),
            'search_source_language' => trim((string) ($data['search_source_language'] ?? '')),
            'translate_tags' => $request->boolean('translate_tags', true),
            'sort_direction' => (string) ($data['sort_direction'] ?? 'desc'),
            'starter_views_mode' => $data['starter_views_mode'] ?? AvdbStarterViews::MODE_DISABLED,
            'starter_views_min' => (int) ($data['starter_views_min'] ?? AvdbStarterViews::defaults()['min']),
            'starter_views_max' => (int) ($data['starter_views_max'] ?? AvdbStarterViews::defaults()['max']),
            'starter_views_spread_days' => (int) ($data['starter_views_spread_days'] ?? AvdbStarterViews::defaults()['spread_days']),
            'starter_views_daily_stats' => $request->boolean('starter_views_daily_stats', false),
            'starter_views_existing_zero' => $request->boolean('starter_views_existing_zero', false),
            'date_seed' => (string) Str::uuid(),
        ];

        $run = XvidImportRun::create([
            'status' => 'queued',
            'settings' => $settings,
            'message' => __('Queued.'),
            'log' => '[' . now()->format('H:i:s') . '] ' . __('Queued XVIDAPI import run.'),
        ]);

        $started = $this->startBackgroundImport($run);

        // Tools > Logs > Admin actions (R3-019): the run's number (started now or queued), and whether it is a dry run.
        AuditLogController::log('import.xvid.started', ImportAudit::run((int) $run->id, (bool) $settings['dry_run']));

        return response()->json([
            'success' => true,
            'run_id' => $run->id,
            'message' => $started ? __('Import started in background.') : __('Queued for processing.'),
        ]);
    }

    public function progress(XvidImportRun $run)
    {
        $this->markStaleRunIfInactive($run);
        $run->refresh();
        $this->autoStartQueuedRun($run);
        $run->refresh();

        return response()->json([
            'success' => true,
            'run' => $this->formatRun($run),
        ]);
    }

    public function stop(XvidImportRun $run)
    {
        $active = in_array((string) $run->status, ['queued', 'starting', 'running'], true) && ! $run->cancel_requested;
        $run->forceFill([
            'cancel_requested' => true,
            'message' => __('Cancellation requested...'),
        ])->save();
        $run->appendLog(__('User requested cancellation.'));

        // a run that was still going (a finished one, or a second click, changes nothing)
        if ($active) {
            AuditLogController::log('import.xvid.stopped', ImportAudit::run((int) $run->id));
        }

        return response()->json([
            'success' => true,
            'message' => __('Cancellation signal sent.'),
        ]);
    }

    public function forceStop()
    {
        $stopped = $this->stopActiveRuns();

        // the runs it stopped ("#12, #13"); none running: nothing written
        if ($stopped !== []) {
            AuditLogController::log('import.xvid.force_stopped', AuditDetails::ids($stopped));
        }

        return response()->json([
            'success' => true,
            'message' => __('All active XVIDAPI import runs force stopped.'),
        ]);
    }

    public function stats()
    {
        return response()->json($this->cachedLocalStats());
    }

    /**
     * Stops every XVIDAPI import that is queued or running.
     *
     * @return list<int> the runs it stopped
     */
    private function stopActiveRuns(): array
    {
        $ids = XvidImportRun::whereIn('status', ['queued', 'starting', 'running'])->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($ids !== []) {
            XvidImportRun::whereIn('id', $ids)->whereIn('status', ['queued', 'starting', 'running'])->update([
                'status' => 'cancelled',
                // IMPORTERS-6: the running importer only stops when cancel_requested is set (it reads that flag, not the
                // status). Without this, Force stop / Clean All left the import creating videos and then overwriting the
                // 'cancelled' status with 'finished'.
                'cancel_requested' => true,
                'message' => __('Force stopped by admin.'),
                'finished_at' => now(),
            ]);
        }

        return $ids;
    }

    public function clean()
    {
        $stopped = count($this->stopActiveRuns());
        // "Clean All" is the reset: let items an admin deleted be imported again (IMPORTERS-4).
        ImportTombstones::clearSource(ImportTombstones::SOURCE_XVID);

        $videoIds = Video::withTrashed()
            ->where(function ($q) {
                $q->whereNotNull('xvid_id')->orWhere('provider', 'xvidapi');
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $count = count($videoIds);

        if ($count === 0) {
            Cache::forget('xvidapi_admin_stats');

            // nothing deleted: a row only when it stopped an import
            if ($stopped > 0) {
                AuditLogController::log('import.xvid.cleaned', ImportAudit::cleaned(0, 0, $stopped));
            }

            return response()->json([
                'success' => true,
                'deleted' => 0,
                'message' => __('No XVIDAPI videos found to delete.'),
            ]);
        }

        // IMPORTERS-7: delete in id batches, never one whereIn over every id, so a site with more than ~65k imported
        // videos does not overflow the database's bound-parameter limit (which would delete nothing after the runs were
        // already stopped). IMPORTERS-8: collect the thumbnail files first and remove them, so Clean All does not leave
        // the downloaded images behind on disk.
        $idChunks = array_chunk($videoIds, self::DELETE_ID_CHUNK);

        $thumbnailFiles = [];
        foreach ($idChunks as $chunk) {
            foreach (DB::table('thumbnails')->whereIn('video_id', $chunk)->whereNotNull('file')->pluck('file') as $file) {
                if ($file !== null && $file !== '') {
                    $thumbnailFiles[] = $file;
                }
            }
        }

        DB::transaction(function () use ($idChunks): void {
            $hasDailyStats = Schema::hasTable('video_view_daily_stats');

            foreach ($idChunks as $chunk) {
                DB::table('video_translations')->whereIn('video_id', $chunk)->delete();
                DB::table('video_tags')->whereIn('video_id', $chunk)->delete();
                DB::table('thumbnails')->whereIn('video_id', $chunk)->delete();
                DB::table('views')->whereIn('video_id', $chunk)->delete();
                if ($hasDailyStats) {
                    DB::table('video_view_daily_stats')->whereIn('video_id', $chunk)->delete();
                }
                DB::table('comments')->whereIn('video_id', $chunk)->delete();
                DB::table('subtitles')->whereIn('video_id', $chunk)->delete();
                DB::table('playlist_has_videos')->whereIn('video_id', $chunk)->delete();
                DB::table('playback_progress_signals')->whereIn('video_id', $chunk)->delete();
                DB::table('featured_content')->whereIn('video_id', $chunk)->delete();
                DB::table('interactions')->where('likeable_type', Video::class)->whereIn('likeable_id', $chunk)->delete();
                DB::table('reports')->where('reportable_type', Video::class)->whereIn('reportable_id', $chunk)->delete();
                DB::table('videos')->whereIn('id', $chunk)->delete();
            }
        });

        foreach ($thumbnailFiles as $file) {
            Storage::disk('local')->delete(Video::THUMBNAIL_FOLDER.'/'.$file);
        }

        Cache::forget('xvidapi_admin_stats');
        AuditLogController::log('import.xvid.cleaned', ImportAudit::cleaned($count, 0, $stopped));

        return response()->json([
            'success' => true,
            'deleted' => $count,
            'message' => trans_choice('Deleted 1 XVIDAPI video and its details.|Deleted :count XVIDAPI videos and their details.', $count, ['count' => number_format($count)]),
        ]);
    }

    public function storeSchedule(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'frequency' => 'required|in:interval,hourly,daily,weekly,monthly',
            'interval_minutes' => 'nullable|integer|min:5|max:1440',
            'run_time' => 'nullable|string|regex:/^\d{1,2}:\d{2}$/',
            'weekday' => 'nullable|integer|between:0,6',
            'month_day' => 'nullable|integer|between:1,31',
            'categories' => 'nullable|array',
            'pages' => 'required|integer|min:1|max:500',
            'start_page' => 'required|integer|min:1',
            'pagesize' => 'required|integer|min:1|max:100',
            'delay' => 'required|integer|min:0|max:10000',
            'skip_thumbs' => 'nullable|boolean',
            'skip_tags' => 'nullable|boolean',
            'skip_if_active' => 'nullable|boolean',
            'updated_hours' => 'nullable|integer|min:0|max:8760',
        ]);

        // An empty category list would make every run import nothing, so fall back to the default set.
        $categories = array_values(array_filter(array_map('intval', (array) ($data['categories'] ?? []))));
        if ($categories === []) {
            $categories = self::DEFAULT_SCHEDULE_CATEGORIES;
        }

        $schedule = new XvidImportSchedule();
        $schedule->fill(self::withCronExpression([
            'name' => $data['name'],
            'is_active' => true,
            'categories' => $categories,
            'pages' => (int) $data['pages'],
            'start_page' => (int) $data['start_page'],
            'pagesize' => (int) $data['pagesize'],
            'delay' => (int) $data['delay'],
            'settings' => [
                'frequency' => $data['frequency'],
                'interval_minutes' => (int) ($data['interval_minutes'] ?? 60),
                'run_time' => $data['run_time'] ?? '03:00',
                'weekday' => (int) ($data['weekday'] ?? 0),
                'month_day' => (int) ($data['month_day'] ?? 1),
                'skip_thumbs' => $request->boolean('skip_thumbs', true),
                'skip_tags' => $request->boolean('skip_tags'),
                'skip_if_active' => $request->boolean('skip_if_active', true),
                'updated_hours' => (int) ($data['updated_hours'] ?? 0),
            ],
            'next_run_at' => now()->addMinutes(5),
        ]));
        $schedule->save();
        AuditLogController::log('import.xvid.schedule.created', AuditDetails::titled($schedule, 'name'));

        return response()->json([
            'success' => true,
            'message' => __('Schedule created successfully.'),
        ]);
    }

    /**
     * Pause or switch on. Switched on, the next run is worked out from the schedule's timing (a paused schedule may
     * still hold a run time from long ago, which would have started it at once); paused, it has none.
     */
    public function toggleSchedule(XvidImportSchedule $schedule)
    {
        $active = ! $schedule->is_active;
        $schedule->update([
            'is_active' => $active,
            'next_run_at' => $active ? $schedule->calculateNextRunAt() : null,
        ]);
        AuditLogController::log($active ? 'import.xvid.schedule.on' : 'import.xvid.schedule.off', AuditDetails::titled($schedule, 'name'));

        return back()->with('success', $active ? __('Schedule enabled.') : __('Schedule paused.'));
    }

    public function runScheduleNow(XvidImportSchedule $schedule)
    {
        Artisan::call('xvid:schedules:run', ['--id' => $schedule->id]);
        AuditLogController::log('import.xvid.schedule.run', AuditDetails::titled($schedule, 'name'));

        return back()->with('success', __('Schedule triggered successfully.'));
    }

    public function destroySchedule(XvidImportSchedule $schedule)
    {
        $name = AuditDetails::titled($schedule, 'name');
        $schedule->delete();
        AuditLogController::log('import.xvid.schedule.deleted', $name);

        return back()->with('success', __('Schedule deleted.'));
    }

    public function destroyRun(XvidImportRun $run)
    {
        $id = (int) $run->id;
        $run->delete();
        AuditLogController::log('import.xvid.run_deleted', ImportAudit::run($id));

        return back()->with('success', __('Run history deleted.'));
    }

    public function cleanFinishedRuns()
    {
        $finished = XvidImportRun::whereIn('status', ['finished', 'cancelled', 'failed']);
        $ids = (clone $finished)->orderBy('id')->limit(AuditDetails::LIST_MAX)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $deleted = $finished->delete();

        if ($deleted > 0) {
            AuditLogController::log('import.xvid.runs_deleted', AuditDetails::ids($ids, $deleted));
        }

        return back()->with('success', __('Finished run history cleared.'));
    }

    private function cachedLocalStats(): array
    {
        return Cache::remember('xvidapi_admin_stats', 60, function () {
            $totalVideos = Video::withTrashed()->whereNotNull('xvid_id')->count();
            $importedToday = Video::whereNotNull('xvid_id')
                ->where('created_at', '>=', now()->startOfDay())
                ->count();
            $xvidCategoriesCount = Video::whereNotNull('xvid_id')
                ->distinct('category_id')
                ->count('category_id');
            $activeRuns = XvidImportRun::whereIn('status', ['queued', 'starting', 'running'])->count();

            return [
                'total_videos' => $totalVideos,
                'imported_today' => $importedToday,
                'active_categories' => $xvidCategoriesCount,
                'active_runs' => $activeRuns,
            ];
        });
    }

    /**
     * The ready-made schedule of a new site: paused, hourly at :30. It has no next run until it is switched on
     * (toggleSchedule() then works it out from its timing), so the list says "Paused" instead of a time in the past,
     * and its cron line agrees with its name (the table's default is the daily "0 3 * * *").
     */
    public static function ensureDefaultScheduleExists(): ?XvidImportSchedule
    {
        if (! Schema::hasTable('xvid_import_schedules') || XvidImportSchedule::query()->exists()) {
            return null;
        }

        try {
            return XvidImportSchedule::create(self::withCronExpression([
                'name' => 'Hourly XVIDAPI Video Sync',
                'is_active' => false,
                'categories' => [65],
                'pages' => 1,
                'start_page' => 1,
                'pagesize' => 50,
                'delay' => 0,
                'settings' => [
                    'frequency' => XvidImportSchedule::FREQUENCY_HOURLY,
                    'interval_minutes' => 60,
                    'run_time' => '00:30',
                    'weekday' => 1,
                    'month_day' => 1,
                    'skip_if_active' => true,
                    'categories' => [65],
                    'pages' => 1,
                    'start_page' => 1,
                    'pagesize' => 50,
                    'delay' => 0,
                    'skip_thumbs' => true,
                    'skip_tags' => false,
                    'dry_run' => false,
                    'api_base_url' => config('site.xvid_api_base_url', self::DEFAULT_API_BASE),
                    'sort_direction' => 'desc',
                    'starter_views_mode' => 'disabled',
                ],
                'next_run_at' => null,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to create default XVIDAPI import schedule: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The attributes with the cron line of their timing in the `expression` column, when the table has that column
     * (example.sql and the 2026_09_12 migration create it; nothing runs by it, the scheduler reads the timing in
     * settings, but the stored line must not say "daily at 03:00" for an hourly schedule).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function withCronExpression(array $attributes): array
    {
        try {
            $hasColumn = Schema::hasColumn('xvid_import_schedules', 'expression');
        } catch (\Throwable) {
            $hasColumn = false;
        }

        if ($hasColumn) {
            $attributes['expression'] = self::cronExpression((array) ($attributes['settings'] ?? []));
        }

        return $attributes;
    }

    /**
     * The cron line of a schedule timing (settings: frequency, run_time, weekday, month_day, interval_minutes), as
     * XvidImportSchedule::calculateNextRunAt() reads it: hourly at :30 -> "30 * * * *", daily at 03:00 ->
     * "0 3 * * *", weekly on Monday -> "0 3 * * 1", monthly on day 1 -> "0 3 1 * *", every 15 minutes -> "*\/15 * * * *".
     *
     * @param  array<string, mixed>  $settings
     */
    public static function cronExpression(array $settings): string
    {
        $hour = 3;
        $minute = 0;
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim((string) ($settings['run_time'] ?? '03:00')), $time)) {
            $hour = max(0, min(23, (int) $time[1]));
            $minute = max(0, min(59, (int) $time[2]));
        }

        return match ((string) ($settings['frequency'] ?? XvidImportSchedule::FREQUENCY_DAILY)) {
            XvidImportSchedule::FREQUENCY_INTERVAL => (static function (int $every): string {
                if ($every < 60) {
                    return '*/'.$every.' * * * *';
                }

                $hours = intdiv($every, 60);

                return $hours >= 24 ? '0 0 * * *' : '0 */'.$hours.' * * *';
            })(max(5, min(1440, (int) ($settings['interval_minutes'] ?? 60)))),
            XvidImportSchedule::FREQUENCY_HOURLY => $minute.' * * * *',
            XvidImportSchedule::FREQUENCY_WEEKLY => $minute.' '.$hour.' * * '.max(0, min(6, (int) ($settings['weekday'] ?? 0))),
            XvidImportSchedule::FREQUENCY_MONTHLY => $minute.' '.$hour.' '.max(1, min(31, (int) ($settings['month_day'] ?? 1))).' * *',
            default => $minute.' '.$hour.' * * *',
        };
    }

    public function startBackgroundImport(XvidImportRun $run): bool
    {
        $mode = strtolower(trim((string) RuntimeEnv::get('XVID_IMPORT_MODE', 'auto')));
        if ($mode === 'queue') {
            try {
                RunXvidImport::dispatch($run->id);
                $run->appendLog('Dispatched to background queue.');

                $php = $this->phpBinary();
                if ($php && Environment::canRunProcesses() && PhpBinary::usable($php)) {
                    ShellRunner::runBackground(
                        [$php, base_path('artisan'), 'queue:work', '--once', '--timeout=3600'],
                        storage_path('logs/queue-worker.log'),
                        base_path()
                    );
                }

                return true;
            } catch (\Throwable $e) {
                Log::warning('Queue dispatch failed, attempting subprocess: ' . $e->getMessage());
            }
        }

        if ($this->canSpawnImportProcess()) {
            return $this->spawnProcessImport($run);
        }

        return $this->runInlineImport($run);
    }

    private function canSpawnImportProcess(): bool
    {
        $php = $this->phpBinary();
        return Environment::canRunProcesses() && PhpBinary::usable($php);
    }

    private function phpBinary(): ?string
    {
        return PhpBinary::resolve(['XVID_IMPORT_PHP_BINARY', 'AVDB_IMPORT_PHP_BINARY']);
    }

    private function spawnProcessImport(XvidImportRun $run): bool
    {
        $php = $this->phpBinary();
        if (! PhpBinary::usable($php)) {
            return $this->runInlineImport($run);
        }

        $artisan = base_path('artisan');
        $log = storage_path("logs/xvid-import-{$run->id}.log");
        $command = [$php, $artisan, 'xvid:import', '--run-id=' . $run->id];

        $run->forceFill([
            'status' => 'starting',
            'message' => __('Starting background import process.'),
            'started_at' => now(),
            'updated_at' => now(),
        ])->save();

        $ok = ShellRunner::runBackground($command, $log, base_path());
        if ($ok) {
            $run->appendLog('Spawned detached background process.');
            return true;
        }

        return $this->runInlineImport($run);
    }

    private function autoStartQueuedRun(XvidImportRun $run): void
    {
        if ($run->status !== 'queued' || $run->started_at || $run->cancel_requested) {
            return;
        }

        // IMPORTERS-17: in queue mode the run was dispatched to the queue (RunXvidImport) and must wait for a worker.
        // Claiming it here as 'starting' makes the queued job skip it (it only runs a 'queued' run) while the re-dispatch
        // is dropped by ShouldBeUnique, so on a host where the extra queue:work --once cannot start the run never runs.
        // AVDB guards the same way (AvdbImportController::autoStartQueuedRun).
        if (strtolower(trim((string) RuntimeEnv::get('XVID_IMPORT_MODE', 'auto'))) === 'queue') {
            return;
        }

        $claimed = XvidImportRun::query()
            ->whereKey($run->id)
            ->where('status', 'queued')
            ->whereNull('started_at')
            ->where('cancel_requested', false)
            ->update([
                'status' => 'starting',
                'message' => __('Starting queued import automatically.'),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        $run->refresh();
        $run->appendLog(__('Auto-started queued import in background.'));

        $this->startBackgroundImport($run);
    }

    private function runInlineImport(XvidImportRun $run): bool
    {
        try {
            @ignore_user_abort(true);
            @set_time_limit(0);
            Artisan::call('xvid:import', ['--run-id' => $run->id]);
            return true;
        } catch (\Throwable $e) {
            Log::error('Inline XVIDAPI import failed: ' . $e->getMessage());
            return false;
        }
    }

    private function markStaleImportRuns(): void
    {
        XvidImportRun::whereIn('status', ['queued', 'starting', 'running'])
            ->where('updated_at', '<', now()->subMinutes(30))
            ->update([
                'status' => 'failed',
                // IMPORTERS-6: also ask a process that is still alive but no longer reporting to stop at its next
                // cancellation checkpoint, so it cannot later overwrite this with 'finished'.
                'cancel_requested' => true,
                'message' => __('Marked failed due to inactivity.'),
                'finished_at' => now(),
            ]);
    }

    private function markStaleRunIfInactive(XvidImportRun $run): void
    {
        if (in_array($run->status, ['queued', 'starting', 'running'], true)) {
            if ($run->updated_at && $run->updated_at->lt(now()->subMinutes(30))) {
                $run->forceFill([
                    'status' => 'failed',
                    // IMPORTERS-6: stop a still-alive but silent process at its next checkpoint.
                    'cancel_requested' => true,
                    'message' => __('Marked failed due to inactivity.'),
                    'finished_at' => now(),
                ])->save();
            }
        }
    }

    private function formatRun(?XvidImportRun $run): ?array
    {
        if (! $run) {
            return null;
        }

        return [
            'id' => $run->id,
            'status' => $run->status,
            'imported' => $run->imported,
            'skipped' => $run->skipped,
            'updated' => $run->updated,
            'failed' => $run->failed,
            'tags_created' => $run->tags_created,
            'thumbs_downloaded' => $run->thumbs_downloaded,
            'total_pages' => $run->total_pages,
            'completed_pages' => $run->completed_pages,
            'progress' => $run->progress,
            'current_category' => $run->current_category,
            'current_page' => $run->current_page,
            'message' => $run->message,
            'log' => $run->log,
            'cancel_requested' => $run->cancel_requested,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
