<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AVDBCMS 1.3.0 (IMPORTERS-3): the ready-made "Hourly Automatic Video Sync" schedule seeded before 1.3.0 used
 * language_mode 'auto', which maps each imported video to a country-derived language (default 'ja'). The public feeds
 * show a video to the default/fallback locale only when `language = :locale OR language IS NULL`, so on an English-default
 * site every one-click hourly import landed as 'ja' and was invisible on home, trending, categories, search, channel
 * pages and category counts for the primary audience.
 *
 * 1.3.0 seeds 'global' (language-neutral) instead, like the manual form's default. This brings an already-seeded default
 * schedule to 'global' too, so an owner who later enables it imports videos that everyone sees. Only the exact seeded
 * default is touched (its name and language_mode 'auto'); a schedule an admin created or customised keeps its settings.
 *
 * Idempotent (a second run finds no 'auto' seeded schedule) and safe on 1.2.0-1.2.3 databases; down() does nothing
 * (reverting to 'auto' would re-hide the imported videos).
 */
return new class extends Migration
{
    private const SEEDED_NAME = 'Hourly Automatic Video Sync';

    public function up(): void
    {
        if (! Schema::hasTable('avdb_import_schedules') || ! Schema::hasColumn('avdb_import_schedules', 'settings')) {
            return;
        }

        $rows = DB::table('avdb_import_schedules')
            ->where('name', self::SEEDED_NAME)
            ->get(['id', 'settings']);

        foreach ($rows as $row) {
            $settings = json_decode((string) ($row->settings ?? ''), true);

            if (! is_array($settings) || ($settings['language_mode'] ?? null) !== 'auto') {
                continue;
            }

            $settings['language_mode'] = 'global';
            $settings['language'] = 'null';

            DB::table('avdb_import_schedules')
                ->where('id', $row->id)
                ->update(['settings' => json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: 'global' (visible to every locale) is the correct default for imported videos.
    }
};
