<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AVDBCMS 1.3.0 (IMPORTERS-4): a note of which imported videos an admin deleted for good, so no importer brings them
 * back.
 *
 * Up to 1.2.3 the AVDB and XVID importers only looked for a live row by avdb_id / xvid_id: a video an admin force-deleted
 * (a DMCA takedown, for example) left no row, so the next import that met the item recreated it as a new public video.
 * 1.3.0 records a "tombstone" (source + remote id) when such a video is force-deleted (App\Observers\VideoObserver), and
 * both importers skip an item whose source + id is tombstoned (App\Support\ImportTombstones).
 *
 * The tombstone keeps only what the importers match on and what an admin needs to recognise a row: the provider
 * ("avdb" / "xvid"), the remote id as text (both providers use numeric ids, kept as text so the table is generic and the
 * importers' string compares are exact), and the title the video had, for the "allow again" list. A unique index on
 * (source, remote_id) makes recording idempotent (a re-delete of the same id changes nothing) and the importers' lookup
 * a single indexed hit. Clearing a tombstone (Clean All in the admin, or `php artisan imports:tombstones forget`) lets
 * the item be imported again.
 *
 * Idempotent and safe on 1.2.0-1.2.3 databases; down() drops the table.
 */
return new class extends Migration
{
    private const TABLE = 'import_tombstones';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            // The importer the id belongs to: "avdb" or "xvid" (App\Support\ImportTombstones).
            $table->string('source', 32);
            // The provider's video id (avdb_id / xvid_id) as text, so the table does not assume a numeric id.
            $table->string('remote_id', 64);
            // The title the deleted video had, so an admin can recognise the row in an "allow again" list.
            $table->string('title', 191)->nullable();
            $table->timestamps();

            $table->unique(['source', 'remote_id'], 'import_tombstones_source_remote_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
