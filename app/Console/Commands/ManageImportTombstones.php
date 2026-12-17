<?php

namespace App\Console\Commands;

use App\Support\ImportTombstones;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * List or clear import tombstones (IMPORTERS-4): the record of imported videos an admin deleted for good, which the AVDB
 * and XVID importers skip so they are not recreated. This command is the documented way to let a deleted item be
 * imported again without a full "Clean All".
 *
 *   php artisan imports:tombstones list
 *   php artisan imports:tombstones list --source=avdb
 *   php artisan imports:tombstones forget --source=avdb --id=12345 --id=67890
 *   php artisan imports:tombstones clear --source=xvid
 */
class ManageImportTombstones extends Command
{
    protected $signature = 'imports:tombstones
        {action=list : list, forget, or clear}
        {--source= : the importer: avdb or xvid}
        {--id=* : one or more remote ids to forget}';

    protected $description = 'List or clear import tombstones so deleted AVDB/XVID videos can be imported again';

    public function handle(): int
    {
        if (! ImportTombstones::tableReady()) {
            $this->warn('The import_tombstones table does not exist yet (run the migrations first).');

            return self::SUCCESS;
        }

        $action = strtolower(trim((string) $this->argument('action')));
        $source = strtolower(trim((string) ($this->option('source') ?? '')));

        if ($source !== '' && ! in_array($source, [ImportTombstones::SOURCE_AVDB, ImportTombstones::SOURCE_XVID], true)) {
            $this->error('Unknown --source. Use "avdb" or "xvid".');

            return self::FAILURE;
        }

        return match ($action) {
            'list' => $this->listTombstones($source),
            'forget' => $this->forgetTombstones($source),
            'clear' => $this->clearTombstones($source),
            default => $this->unknownAction($action),
        };
    }

    private function listTombstones(string $source): int
    {
        $sources = $source !== '' ? [$source] : [ImportTombstones::SOURCE_AVDB, ImportTombstones::SOURCE_XVID];

        foreach ($sources as $src) {
            $count = ImportTombstones::countForSource($src);
            $this->line("{$src}: {$count} ".\Illuminate\Support\Str::plural('tombstone', $count).".");

            if ($count > 0) {
                $rows = DB::table(ImportTombstones::TABLE)
                    ->where('source', $src)
                    ->orderByDesc('id')
                    ->limit(50)
                    ->get(['remote_id', 'title', 'created_at']);

                $this->table(
                    ['remote_id', 'title', 'deleted_at'],
                    $rows->map(fn ($row): array => [
                        (string) $row->remote_id,
                        (string) ($row->title ?? ''),
                        (string) ($row->created_at ?? ''),
                    ])->all()
                );

                if ($count > 50) {
                    $this->line('… and '.($count - 50).' more.');
                }
            }
        }

        return self::SUCCESS;
    }

    private function forgetTombstones(string $source): int
    {
        if ($source === '') {
            $this->error('forget needs --source=avdb or --source=xvid.');

            return self::FAILURE;
        }

        $ids = array_values(array_filter(array_map('trim', (array) $this->option('id')), fn (string $id): bool => $id !== ''));
        if ($ids === []) {
            $this->error('forget needs at least one --id=<remote id>.');

            return self::FAILURE;
        }

        $removed = 0;
        foreach ($ids as $id) {
            $removed += ImportTombstones::forget($source, $id);
        }

        $this->info("Removed {$removed} ".\Illuminate\Support\Str::plural('tombstone', $removed)." for {$source}. Those items can be imported again.");

        return self::SUCCESS;
    }

    private function clearTombstones(string $source): int
    {
        if ($source === '') {
            $this->error('clear needs --source=avdb or --source=xvid.');

            return self::FAILURE;
        }

        $removed = ImportTombstones::clearSource($source);
        $this->info("Cleared {$removed} ".\Illuminate\Support\Str::plural('tombstone', $removed)." for {$source}. Those items can be imported again.");

        return self::SUCCESS;
    }

    private function unknownAction(string $action): int
    {
        $this->error("Unknown action \"{$action}\". Use list, forget, or clear.");

        return self::FAILURE;
    }
}
