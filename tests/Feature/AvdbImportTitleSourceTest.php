<?php

namespace Tests\Feature;

use App\Console\Commands\SyncAvdbDurations;
use App\Jobs\SyncAvdbDurationBatch;
use App\Models\User;
use App\Models\Video;
use App\Support\AvdbCreatorAvatarFactory;
use App\Support\RemoteVideoDuration;
use App\Support\Upload18\Upload18Hosts;
use App\Support\Upload18\Upload18Playback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * The AVDBAPI importer: titles (the API name, or movie_code), translations, starter views, creator channels and durations.
 *
 * AVDBCMS 1.3.0: a duration comes from the feed's own fields only (App\Support\RemoteVideoDuration). Up to 1.2.3 the
 * duration sync fetched the Upload18 player page and its HLS playlist to add up the segment times; upload18.to answers
 * non-browser clients with a Cloudflare challenge and binds its HLS to the viewer's IP, so 1.3.0 retired that lookup: no
 * importer, sync or queue job ever asks Upload18 or its playback domain anything, and a video whose feed item has no
 * running time keeps an empty duration (re-checked against the feed, at most MAX_FAILED_ATTEMPTS times: IMPORTERS-9).
 * A feed's Upload18 play address is stored as its id, and a feed never teaches the site Upload18's playback domain
 * (ADDENDUM A3).
 */
class AvdbImportTitleSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_import_page_renders_movie_code_title_toggle(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.avdb-import.index'))
            ->assertOk()
            ->assertSee('id="useMovieCodeTitle"', false)
            ->assertSee('use_movie_code_title', false)
            ->assertSee('Use movie_code as video title', false);
    }

    public function test_admin_import_page_renders_starter_view_controls(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.avdb-import.index'))
            ->assertOk()
            ->assertSee('id="starterViewsMode"', false)
            ->assertSee('starter_views_mode', false)
            ->assertSee('Generate views', false);
    }

    public function test_admin_import_page_renders_creator_assignment_toggle(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.avdb-import.index'))
            ->assertOk()
            ->assertSee('id="creatorAssignmentEnabled"', false)
            ->assertSee('creator_assignment_enabled', false)
            ->assertSee('Auto-create creator profiles from AVDB metadata', false);
    }

    public function test_avdb_import_uses_api_name_as_title_by_default(): void
    {
        User::factory()->create(['id' => 1]);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseHas('videos', [
            'avdb_id' => 79643,
            'title' => 'BOKD-197 AV debut full API name',
            'slug' => 'bokd-197-av-debut-full-api-name',
            'avdb_code' => 'BOKD-197',
        ]);
    }

    public function test_avdb_category_import_defers_upload18_playlist_duration(): void
    {
        User::factory()->create(['id' => 1]);
        Http::fake(function ($request) {
            $url = (string) $request->url();

            if (str_contains($url, 'avdbapi.com')) {
                return Http::response([
                    'total' => 1,
                    'pagecount' => 1,
                    'list' => [$this->avdbItem([
                        'time' => '',
                        'episodes' => [
                            'server_data' => [
                                'Full' => [
                                    'link_embed' => 'https://playrandom.click/play/index/category-duration',
                                ],
                            ],
                        ],
                    ])],
                ], 200);
            }

            return Http::response('', 404);
        });

        $this->artisan('avdb:import', [
            '--category' => '1',
            '--pages' => '1',
            '--pagesize' => '1',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $video = Video::where('avdb_id', 79643)->firstOrFail();

        $this->assertNull($video->getRawOriginal('duration'));
        // ADDENDUM A3: the feed's Upload18 play address is stored as its id (the player address is made when the page is)
        $this->assertSame('category-duration', $video->embed_code);
        $this->assertUpload18NeverAsked();
    }

    public function test_avdb_import_completion_queues_duration_backfill_jobs(): void
    {
        $this->withRuntimeEnv('AVDB_DURATION_BACKFILL_MODE', 'queue', function (): void {
            config(['queue.default' => 'database']);
            User::factory()->create(['id' => 1]);
            Queue::fake();
            Http::fake(function ($request) {
                $url = (string) $request->url();

                if (str_contains($url, 'avdbapi.com')) {
                    return Http::response([
                        'total' => 1,
                        'pagecount' => 1,
                        'list' => [$this->avdbItem([
                            'time' => '',
                            'episodes' => [
                                'server_data' => [
                                    'Full' => [
                                        'link_embed' => 'https://playrandom.click/play/index/import-auto-duration',
                                    ],
                                ],
                            ],
                        ])],
                    ], 200);
                }

                return Http::response('', 404);
            });

            $this->artisan('avdb:import', [
                '--category' => '1',
                '--pages' => '1',
                '--pagesize' => '1',
                '--skip-thumbs' => true,
                '--skip-tags' => true,
            ])->assertExitCode(0);

            Queue::assertPushed(SyncAvdbDurationBatch::class);
            $this->assertUpload18NeverAsked();
        });
    }

    public function test_avdb_duration_sync_reads_the_feed_duration_and_never_asks_the_upload18_player(): void
    {
        User::factory()->create(['id' => 1]);
        $video = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 79643,
            'duration' => 0,
        ]);

        $this->fakeAvdbDetail(fn (int $id): array => [
            'time' => '00:01:03',
            'episodes' => ['server_data' => ['Full' => ['link_embed' => 'https://playrandom.click/play/index/pkpd-418']]],
        ]);

        $this->artisan('avdb:sync-durations', [
            '--limit' => '1',
            '--chunk' => '1',
        ])->assertExitCode(0);

        $video->refresh();
        $this->assertSame(63, (int) $video->getRawOriginal('duration'));
        $this->assertSame(0, (int) $video->getRawOriginal('avdb_duration_sync_failed_count'));
        $this->assertSame([79643], $this->askedAvdbIds());
        $this->assertUpload18NeverAsked();
    }

    /**
     * 1.2.3 fetched the Upload18 player page and its HLS playlist for a feed item without a running time and added up the
     * segment times. 1.3.0 never does: the duration stays empty, and the attempt is noted so the retry window throttles
     * the next check of the feed.
     */
    public function test_avdb_duration_sync_leaves_a_duration_the_feed_does_not_give_empty(): void
    {
        User::factory()->create(['id' => 1]);
        $video = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 79643,
            'duration' => 0,
        ]);

        $this->fakeAvdbDetail(fn (int $id): array => [
            'time' => '',
            'episodes' => ['server_data' => ['Full' => ['link_embed' => 'https://playrandom.click/play/index/pkpd-418']]],
        ]);

        $this->artisan('avdb:sync-durations', [
            '--limit' => '1',
            '--chunk' => '1',
        ])->expectsOutputToContain('1 could not resolve a duration')->assertExitCode(0);

        $video->refresh();
        $this->assertSame(0, (int) $video->getRawOriginal('duration'), 'no duration is made up');
        $this->assertNotNull($video->getRawOriginal('avdb_duration_sync_attempted_at'), 'the attempt is noted');
        $this->assertSame(1, (int) $video->getRawOriginal('avdb_duration_sync_failed_count'));
        $this->assertUpload18NeverAsked();
    }

    public function test_avdb_duration_sync_fills_normal_backlog_after_priority_ids(): void
    {
        User::factory()->create(['id' => 1]);
        $priorityVideo = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 90001,
            'duration' => null,
            'published_at' => now(),
        ]);
        $backlogVideo = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 90002,
            'duration' => null,
            'published_at' => now()->subDay(),
        ]);

        Cache::put('avdb:duration-priority-video-ids', [$priorityVideo->id], now()->addHour());
        Http::fake(function ($request) {
            parse_str(parse_url((string) $request->url(), PHP_URL_QUERY) ?: '', $query);
            $ids = array_filter(array_map('intval', explode(',', (string) ($query['ids'] ?? ''))));

            return Http::response([
                'list' => array_map(
                    fn (int $id): array => ['id' => $id, 'time' => '01:02:03'],
                    $ids
                ),
            ], 200);
        });

        $this->artisan('avdb:sync-durations', [
            '--limit' => '2',
            '--chunk' => '2',
        ])->assertExitCode(0);

        $this->assertSame(3723, (int) $priorityVideo->refresh()->getRawOriginal('duration'));
        $this->assertSame(3723, (int) $backlogVideo->refresh()->getRawOriginal('duration'));
    }

    /**
     * The 1.2.3 lookup (player page, HLS playlist, a cache of its answers) is gone: the methods other code calls keep their
     * signatures but read the feed item's own fields only and never make a request, whatever their $allowRemote says.
     */
    public function test_remote_video_duration_reads_feed_fields_only_and_makes_no_request(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $link = 'https://playrandom.click/play/index/retired-lookup';
        $item = fn (string $time): array => ['id' => 79643, 'time' => $time, 'episodes' => ['server_data' => ['Full' => ['link_embed' => $link]]]];

        $this->assertNull(RemoteVideoDuration::fromPlayableLink($link));
        $this->assertNull(RemoteVideoDuration::fromPlayableLink('https://upload18.org/play/index/retry-null-duration'));
        $this->assertSame([7 => null, 8 => null], RemoteVideoDuration::fromPlayableLinks([7 => $link, 8 => 'https://upload18.org/play/index/x']));
        $this->assertSame(63, RemoteVideoDuration::fromAvdbItem($item('00:01:03')));
        $this->assertNull(RemoteVideoDuration::fromAvdbItem($item(''), true), 'no feed duration: none, also when a remote lookup is allowed');
        $this->assertSame(95, RemoteVideoDuration::fromDurationFields(['time' => '', 'duration' => '95']));
        $this->assertSame([79643 => 3723, 79644 => null], RemoteVideoDuration::fromAvdbItems([
            ['id' => 79643, 'time' => '01:02:03'],
            ['id' => 79644, 'time' => '', 'episodes' => ['server_data' => ['Full' => ['link_embed' => $link]]]],
        ], true));
        $this->assertSame($link, RemoteVideoDuration::playableLinkFromAvdbItem(['episodes' => ['server_data' => ['Full' => ['link_embed' => '<iframe src="'.$link.'" allowfullscreen></iframe>']]]]));

        Http::assertNothingSent();
    }

    public function test_avdb_duration_sync_notes_every_video_the_feed_has_no_duration_for_and_never_asks_upload18(): void
    {
        User::factory()->create(['id' => 1]);
        foreach (range(1, 4) as $offset) {
            Video::factory()->create([
                'user_id' => 1,
                'avdb_id' => 91000 + $offset,
                'duration' => null,
                'published_at' => now()->subSeconds($offset),
            ]);
        }

        $this->fakeAvdbDetail(fn (int $id): array => [
            'time' => '',
            'episodes' => ['server_data' => ['Full' => ['link_embed' => "https://playrandom.click/play/index/fail-{$id}"]]],
        ]);

        $this->artisan('avdb:sync-durations', [
            '--limit' => '4',
            '--chunk' => '4',
        ])->assertExitCode(0);

        $this->assertSame(4, Video::whereNotNull('avdb_duration_sync_attempted_at')->count());
        $this->assertSame(4, Video::where('avdb_duration_sync_failed_count', 1)->count());
        $this->assertSame([91001, 91002, 91003, 91004], $this->askedAvdbIds(), 'one feed request for the four');
        // 1.2.3 asked Upload18 once per video (4 requests) before it paused the lookup
        $this->assertUpload18NeverAsked();
    }

    /**
     * IMPORTERS-9: a video the feed never has a running time for is re-checked at most MAX_FAILED_ATTEMPTS times. Without
     * the cap, the --watch-retries loop asked the provider for it every retry window forever and never settled.
     */
    public function test_avdb_duration_sync_stops_rechecking_a_video_the_feed_never_has_a_duration_for(): void
    {
        $cap = (int) (new ReflectionClassConstant(SyncAvdbDurations::class, 'MAX_FAILED_ATTEMPTS'))->getValue();
        $this->assertGreaterThan(1, $cap);
        User::factory()->create(['id' => 1]);
        $lastTry = Video::factory()->create(['user_id' => 1, 'avdb_id' => 92001, 'duration' => null, 'published_at' => now()]);
        $givenUp = Video::factory()->create(['user_id' => 1, 'avdb_id' => 92002, 'duration' => null, 'published_at' => now()->subMinute()]);
        DB::table('videos')->where('id', $lastTry->id)->update(['avdb_duration_sync_failed_count' => $cap - 1, 'avdb_duration_sync_attempted_at' => null]);
        DB::table('videos')->where('id', $givenUp->id)->update(['avdb_duration_sync_failed_count' => $cap, 'avdb_duration_sync_attempted_at' => null]);

        $this->fakeAvdbDetail(fn (int $id): array => ['time' => '', 'episodes' => ['server_data' => 'no-duration-'.$id]]);

        $this->artisan('avdb:sync-durations', ['--limit' => '10', '--chunk' => '10'])->assertExitCode(0);

        $this->assertSame([92001], $this->askedAvdbIds(), 'the video at the cap is not asked for again');
        $this->assertSame($cap, (int) DB::table('videos')->where('id', $lastTry->id)->value('avdb_duration_sync_failed_count'));
        $this->assertNull(DB::table('videos')->where('id', $givenUp->id)->value('avdb_duration_sync_attempted_at'));
        $this->assertSame($cap, (int) DB::table('videos')->where('id', $givenUp->id)->value('avdb_duration_sync_failed_count'));

        // both are at the cap now: a run that watches for retries settles at once instead of waiting on them forever
        $this->artisan('avdb:sync-durations', [
            '--until-empty' => true,
            '--watch-retries' => true,
            '--retry-minutes' => '0',
            '--sleep' => '0',
            '--max-runtime' => '3',
        ])->expectsOutputToContain('AVDB duration sync caught up.')
            ->doesntExpectOutputToContain('waiting to retry')
            ->assertExitCode(0);

        $this->assertSame([92001], $this->askedAvdbIds(), 'and the feed is not asked again');
        $this->assertUpload18NeverAsked();
    }

    public function test_avdb_duration_scheduler_queues_laravel_jobs_without_remote_http(): void
    {
        $this->withRuntimeEnv('AVDB_DURATION_BACKFILL_MODE', 'queue', function (): void {
            config(['queue.default' => 'database']);
            User::factory()->create(['id' => 1]);
            $video = Video::factory()->create([
                'user_id' => 1,
                'avdb_id' => 79643,
                'duration' => null,
            ]);

            Queue::fake();
            Http::fake();

            $this->artisan('avdb:queue-duration-sync', [
                '--limit' => '1',
                '--chunk' => '1',
            ])->assertExitCode(0);

            Queue::assertPushed(SyncAvdbDurationBatch::class, function (SyncAvdbDurationBatch $job) use ($video): bool {
                return $job->videoIds === [$video->id];
            });
            Http::assertNothingSent();
        });
    }

    public function test_avdb_duration_scheduler_runs_inline_in_auto_mode(): void
    {
        $this->withRuntimeEnv('AVDB_DURATION_BACKFILL_MODE', 'auto', function (): void {
            config(['queue.default' => 'database']);
            User::factory()->create(['id' => 1]);
            $video = Video::factory()->create([
                'user_id' => 1,
                'avdb_id' => 79643,
                'duration' => null,
            ]);

            Queue::fake();
            Http::fake(function ($request) {
                $url = (string) $request->url();
                if (str_contains($url, 'avdbapi.com')) {
                    return Http::response([
                        'list' => [$this->avdbItem([
                            'time' => '01:02:03',
                            'episodes' => ['server_data' => []],
                        ])],
                    ], 200);
                }

                return Http::response('', 404);
            });

            // one row: 60 s is room enough on a busy machine (5 s ran out before the row under load)
            $this->artisan('avdb:queue-duration-sync', [
                '--limit' => '1',
                '--chunk' => '1',
                '--max-runtime' => '60',
            ])->assertExitCode(0);

            Queue::assertNothingPushed();
            $this->assertSame(3723, (int) $video->fresh()->getRawOriginal('duration'));
        });
    }

    public function test_avdb_duration_scheduler_does_not_run_remote_work_on_sync_queue(): void
    {
        $this->withRuntimeEnv('AVDB_DURATION_BACKFILL_MODE', 'queue', function (): void {
            config(['queue.default' => 'sync']);
            User::factory()->create(['id' => 1]);
            Video::factory()->create([
                'user_id' => 1,
                'avdb_id' => 79643,
                'duration' => null,
            ]);

            Http::fake();

            $this->artisan('avdb:queue-duration-sync', [
                '--limit' => '1',
                '--chunk' => '1',
            ])->assertExitCode(0);

            Http::assertNothingSent();
        });
    }

    public function test_avdb_duration_queue_job_uses_the_feed_duration_only(): void
    {
        User::factory()->create(['id' => 1]);
        $untimed = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 79643,
            'duration' => 0,
        ]);
        $timed = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 79644,
            'duration' => 0,
        ]);

        $this->fakeAvdbDetail(fn (int $id): array => [
            'time' => $id === 79644 ? '00:00:44' : '',
            'episodes' => ['server_data' => ['Full' => ['link_embed' => "https://playrandom.click/play/index/queued-{$id}"]]],
        ]);

        (new SyncAvdbDurationBatch([$untimed->id, $timed->id]))->handle();

        $this->assertSame(44, (int) $timed->refresh()->getRawOriginal('duration'));
        $this->assertSame(0, (int) $untimed->refresh()->getRawOriginal('duration'), 'no feed duration: left empty, the player is not asked');
        $this->assertSame([79643, 79644], $this->askedAvdbIds());
        $this->assertUpload18NeverAsked();
    }

    /**
     * ADDENDUM A3: an import feed's links are only recognised. A play address on a domain Upload18 played on is stored as
     * its id; one on a domain the site has not learned from Upload18 itself is stored as the feed gave it and plays
     * nothing until Upload18's own answers name that domain. The feed never moves the player of every video elsewhere.
     */
    public function test_avdb_import_stores_upload18_ids_and_never_learns_a_playback_domain_from_the_feed(): void
    {
        User::factory()->create(['id' => 1]);
        $links = [
            79643 => 'https://upload18.org/play/index/old-domain-1',
            79644 => 'https://playrandom.click/play/index/known-2',
            79645 => 'https://forged-play.example/play/index/forged-3',
            79646 => 'https://helvid.com/e/other-provider-4',
        ];
        $this->fakeAvdbDetail(fn (int $id): array => [
            'name' => 'Feed link test '.$id,
            'slug' => 'feed-link-test-'.$id,
            'movie_code' => 'FLT-'.$id,
            'episodes' => ['server_data' => ['Full' => ['link_embed' => $links[$id] ?? '']]],
        ]);

        $this->artisan('avdb:import', [
            '--ids' => implode(',', array_keys($links)),
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--creator-assignment' => '0',
        ])->assertExitCode(0);

        $stored = Video::query()->whereIn('avdb_id', array_keys($links))->pluck('embed_code', 'avdb_id')->all();
        $this->assertSame('old-domain-1', $stored[79643]);
        $this->assertSame('known-2', $stored[79644]);
        $this->assertSame('https://forged-play.example/play/index/forged-3', $stored[79645], 'an unknown domain is kept as the feed gave it');
        $this->assertSame('https://helvid.com/e/other-provider-4', $stored[79646], 'another provider is kept as it is');

        // the site's playback domain is untouched by the feed
        $this->assertSame(Upload18Hosts::DEFAULT_PLAY_HOST, Upload18Playback::host());
        $this->assertSame([], Upload18Playback::seenHosts());

        $forged = Video::query()->where('avdb_id', 79645)->firstOrFail();
        $this->assertNull($forged->embed_url, 'a forged domain plays nothing');
        $this->assertSame('https://playrandom.click/play/index/old-domain-1', Video::query()->where('avdb_id', 79643)->firstOrFail()->embed_url);
        $this->assertUpload18NeverAsked(['forged-play.example', 'helvid.com']);
    }

    public function test_avdb_import_can_use_movie_code_as_base_and_localized_title(): void
    {
        User::factory()->create(['id' => 1]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/vi/api.php/provide/vod')) {
                return Http::response([
                    'list' => [$this->avdbItem([
                        'name' => 'BOKD-197 Vietnamese translated title',
                        'description' => 'Vietnamese translated description.',
                    ])],
                ], 200);
            }

            return Http::response([
                'list' => [$this->avdbItem()],
            ], 200);
        });

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--api-lang' => 'vi',
            '--translated-only' => true,
            '--movie-code-title' => true,
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $video = Video::where('avdb_id', 79643)->firstOrFail();

        $this->assertSame('BOKD-197', $video->getRawOriginal('title'));
        $this->assertSame('bokd-197', $video->slug);
        $this->assertSame('BOKD-197', $video->avdb_code);

        $this->assertDatabaseHas('video_translations', [
            'video_id' => $video->id,
            'locale' => 'vi',
            'title' => 'BOKD-197',
            'description' => 'Vietnamese translated description.',
        ]);
    }

    public function test_full_language_import_accepts_locale_titles_that_match_english(): void
    {
        User::factory()->create(['id' => 1]);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--full-langs' => true,
            '--locales' => 'vi,ko',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $video = Video::where('avdb_id', 79643)->firstOrFail();

        $this->assertDatabaseHas('video_translations', [
            'video_id' => $video->id,
            'locale' => 'vi',
            'title' => 'BOKD-197 AV debut full API name',
        ]);
        $this->assertDatabaseHas('video_translations', [
            'video_id' => $video->id,
            'locale' => 'ko',
            'title' => 'BOKD-197 AV debut full API name',
        ]);
    }

    public function test_avdb_import_can_seed_starter_views_without_raw_view_rows(): void
    {
        User::factory()->create(['id' => 1]);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--starter-views' => 'natural',
            '--starter-min' => '123',
            '--starter-max' => '123',
            '--starter-daily-stats' => true,
        ])->assertExitCode(0);

        $video = Video::where('avdb_id', 79643)->firstOrFail();

        $this->assertSame(123, (int) $video->views);
        $this->assertSame(0, DB::table('views')->where('video_id', $video->id)->count());
        $this->assertSame(123, (int) DB::table('video_view_daily_stats')
            ->where('video_id', $video->id)
            ->sum('views_count'));
    }

    public function test_avdb_import_can_seed_existing_zero_view_video_once(): void
    {
        User::factory()->create(['id' => 1]);
        $video = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 79643,
            'views' => 0,
        ]);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--starter-views' => 'natural',
            '--starter-min' => '77',
            '--starter-max' => '77',
            '--starter-daily-stats' => true,
            '--starter-existing-zero' => true,
        ])->assertExitCode(0);

        $this->assertSame(77, (int) $video->refresh()->views);
        $this->assertSame(77, (int) DB::table('video_view_daily_stats')
            ->where('video_id', $video->id)
            ->sum('views_count'));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--starter-views' => 'natural',
            '--starter-min' => '77',
            '--starter-max' => '77',
            '--starter-daily-stats' => true,
            '--starter-existing-zero' => true,
        ])->assertExitCode(0);

        $this->assertSame(77, (int) $video->refresh()->views);
        $this->assertSame(77, (int) DB::table('video_view_daily_stats')
            ->where('video_id', $video->id)
            ->sum('views_count'));
    }

    public function test_avdb_import_assigns_video_to_generated_director_creator(): void
    {
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $video = Video::where('avdb_id', 79643)->firstOrFail();
        $creator = $video->user()->firstOrFail();

        $this->assertNotSame(1, (int) $creator->id);
        $this->assertSame('Director Name', $creator->username);
        $this->assertSame('director', $creator->avdb_creator_source);
        $this->assertSame('Director Name', $creator->avdb_creator_name);
        $this->assertNotNull($creator->avdb_creator_key);
        $this->assertNotNull($creator->email_verified_at);
        $this->assertIsArray($creator->channel_customization);
        $this->assertStringContainsString('Director Name', $creator->description);
    }

    public function test_avdb_import_can_disable_generated_creator_assignment(): void
    {
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
            '--creator-assignment' => '0',
        ])->assertExitCode(0);

        $video = Video::where('avdb_id', 79643)->firstOrFail();

        $this->assertSame(1, (int) $video->user_id);
        $this->assertDatabaseMissing('users', [
            'avdb_creator_source' => 'director',
            'avdb_creator_name' => 'Director Name',
        ]);
    }

    public function test_avdb_import_falls_back_to_first_actor_when_director_is_missing(): void
    {
        Storage::fake();
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem([
                'director' => '',
                'actor' => 'First Actor, Second Actor',
            ])],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $creator = Video::where('avdb_id', 79643)->firstOrFail()->user()->firstOrFail();

        $this->assertSame('First Actor', $creator->username);
        $this->assertSame('actor', $creator->avdb_creator_source);
        $this->assertNotNull($creator->avatar);
        $this->assertStringEndsWith('.svg', $creator->avatar);
        Storage::assertExists(User::AVATAR_FOLDER.'/'.$creator->avatar);
        $avatar = Storage::get(User::AVATAR_FOLDER.'/'.$creator->avatar);
        $this->assertStringContainsString('data-avdb-avatar="actor"', $avatar);
        $this->assertStringContainsString('data-avdb-avatar-style="adult-brand-badge"', $avatar);
        // Generated avatars are static since 2026-10-15: the endless SMIL loops
        // (shine pulse + turning dashed ring) kept every page showing an avatar from going idle. The shine layer stays,
        // drawn at a fixed opacity (AvdbCreatorAvatarFactory::svg(), withoutSmil()).
        $this->assertStringContainsString('fill="url(#shine)"', $avatar);
        $this->assertStringNotContainsString('<animate', $avatar);
        $this->assertStringNotContainsString('repeatCount', $avatar);
    }

    public function test_legacy_animated_creator_avatar_is_served_static(): void
    {
        Storage::fake();
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem([
                'director' => '',
                'actor' => 'First Actor, Second Actor',
            ])],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $creator = Video::where('avdb_id', 79643)->firstOrFail()->user()->firstOrFail();
        $path = User::AVATAR_FOLDER.'/'.$creator->avatar;

        // A file stored before 2026-10-15 keeps the old generator's output: a pulsing shine and a turning dashed ring.
        $legacy = str_replace(
            '<circle cx="128" cy="128" r="107" fill="url(#shine)" opacity="0.74"/>',
            "<circle cx=\"128\" cy=\"128\" r=\"107\" fill=\"url(#shine)\">\n    <animate attributeName=\"opacity\" values=\"0.58;0.9;0.58\" dur=\"8s\" repeatCount=\"indefinite\"/>\n  </circle>",
            Storage::get($path)
        );
        $legacy = (string) preg_replace(
            '#(stroke-dasharray="\d+ 18" opacity="0\.45")/>#',
            "$1>\n      <animateTransform attributeName=\"transform\" type=\"rotate\" from=\"0 128 128\" to=\"360 128 128\" dur=\"26s\" repeatCount=\"indefinite\"/>\n    </circle>",
            $legacy
        );
        $this->assertStringContainsString('<animate attributeName="opacity"', $legacy);
        $this->assertStringContainsString('<animateTransform', $legacy);
        Storage::put($path, $legacy);

        $response = $this->get(route('user.avatar', ['user' => $creator]))->assertOk();
        $served = (string) $response->getContent();

        $this->assertStringNotContainsString('<animate', $served);
        $this->assertStringContainsString('fill="url(#shine)" opacity="0.74"/>', $served);
        $this->assertNotFalse(@simplexml_load_string($served));
        $this->assertSame(AvdbCreatorAvatarFactory::withoutSmil($legacy), $served);

        // the 'static' variant in the version makes browsers drop an animated copy they cached
        $this->assertStringContainsString(
            'v='.substr(sha1($creator->avatar.'|static'), 0, 16),
            $creator->fresh()->avatar_url
        );
    }

    public function test_avdb_import_keeps_admin_owner_when_people_are_missing(): void
    {
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem([
                'director' => '',
                'actor' => '',
                'tag' => 'Solo Tag',
                'category' => '',
            ])],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $creator = Video::where('avdb_id', 79643)->firstOrFail()->user()->firstOrFail();

        $this->assertSame('admin', $creator->username);
        $this->assertNull($creator->avdb_creator_source);
    }

    public function test_avdb_reimport_reassigns_old_admin_import_to_generated_creator(): void
    {
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        $video = Video::factory()->create([
            'user_id' => 1,
            'avdb_id' => 79643,
        ]);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $video->refresh();
        $this->assertNotSame(1, (int) $video->user_id);
        $this->assertSame('Director Name', $video->user->username);
    }

    public function test_avdb_reimport_does_not_steal_manually_assigned_existing_video(): void
    {
        User::factory()->create(['id' => 1, 'username' => 'admin']);
        $manualOwner = User::factory()->create(['username' => 'Manual Owner']);
        $video = Video::factory()->create([
            'user_id' => $manualOwner->id,
            'avdb_id' => 79643,
        ]);
        Http::fake(fn () => Http::response([
            'list' => [$this->avdbItem()],
        ], 200));

        $this->artisan('avdb:import', [
            '--ids' => '79643',
            '--skip-thumbs' => true,
            '--skip-tags' => true,
        ])->assertExitCode(0);

        $this->assertSame((int) $manualOwner->id, (int) $video->refresh()->user_id);
    }

    /**
     * The AVDB detail API (avdbapi.com, ac=detail&ids=…): one item per asked id, avdbItem() with $overrides($id) on top.
     * Any other address answers 404 and is recorded, so assertUpload18NeverAsked() sees it.
     *
     * @param  callable(int): array<string, mixed>  $overrides
     */
    private function fakeAvdbDetail(callable $overrides): void
    {
        Http::fake(function (HttpRequest $request) use ($overrides) {
            $url = $request->url();

            if (! str_contains($url, 'avdbapi.com')) {
                return Http::response('', 404);
            }

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($query['ids'] ?? '')))));

            return Http::response([
                'code' => 1,
                'total' => count($ids),
                'pagecount' => 1,
                'list' => array_map(fn (int $id): array => array_merge($this->avdbItem(['id' => $id]), $overrides($id)), $ids),
            ], 200);
        });
    }

    /** @return list<int> every AVDB id the AVDB API was asked for, sorted */
    private function askedAvdbIds(): array
    {
        $ids = [];

        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), 'avdbapi.com')) {
                continue;
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            foreach (array_filter(array_map('intval', explode(',', (string) ($query['ids'] ?? '')))) as $id) {
                $ids[] = $id;
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * No request went to Upload18 (upload18.to or an old domain), to a playback domain it is known to use, or to any of
     * $alsoHosts: 1.3.0 never asks the player for a duration.
     *
     * @param  list<string>  $alsoHosts
     */
    private function assertUpload18NeverAsked(array $alsoHosts = []): void
    {
        $asked = [];

        foreach (Http::recorded() as [$request]) {
            $host = Upload18Hosts::hostOf($request->url());

            if ($host !== '' && (Upload18Hosts::isUpload18Host($host) || Upload18Hosts::matchesAny($host, [...Upload18Hosts::KNOWN_PLAY_HOSTS, ...$alsoHosts]))) {
                $asked[] = $request->url();
            }
        }

        $this->assertSame([], $asked, 'no request to Upload18 or its playback domain');
    }

    private function avdbItem(array $overrides = []): array
    {
        return array_merge([
            'id' => 79643,
            'name' => 'BOKD-197 AV debut full API name',
            'slug' => 'bokd-197-av-debut-full-api-name',
            'movie_code' => 'BOKD-197',
            'description' => 'English full description.',
            'type_id' => 1,
            'type_name' => 'Censored',
            'country' => 'Japan',
            'actor' => 'Misaki Kaede',
            'director' => 'Director Name',
            'writer' => 'Studio Name',
            'category' => ['Drama', 'Featured'],
            'vod_pubdate' => '2026-10-09',
            'vod_time' => '2026-05-02 00:00:00',
            'episodes' => [
                'server_data' => 'bokd-197',
            ],
        ], $overrides);
    }

    private function withRuntimeEnv(string $key, string $value, callable $callback): void
    {
        $previousEnv = $_ENV[$key] ?? null;
        $previousServer = $_SERVER[$key] ?? null;

        $_ENV[$key] = $value;
        unset($_SERVER[$key]);

        try {
            $callback();
        } finally {
            if ($previousEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $previousServer;
            }
        }
    }
}
