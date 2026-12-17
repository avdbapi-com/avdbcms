<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AVDBCMS 1.3.0: the file-name marker of an Upload18 upload (App\Support\Upload18\UploadMarker), a give-up window that
 * only counts Upload18's answers, and a fresh check of the drafts kept before 1.3.0.
 *
 *  - name_marker: browsers now upload straight to a storage node, which may answer "assembling" (HTTP 202) without a
 *    did. The browser then announces the upload by its marker ("avd" + 16 hex) instead of a did, and the claim keeps the
 *    placeholder did "pending:<marker>" until the server finds the real did by searching Upload18 for the marker. This
 *    column holds that marker so the scheduler and the status endpoint can resolve such claims and so a marker can be
 *    announced only once. Nullable (claims made before 1.3.0, and did claims whose browser never needed a marker, have
 *    none); a unique index lets many rows keep NULL while no two uploads share a marker.
 *  - answered_seconds: how much of the 24-hour give-up window a pending draft has used, counting only the time between
 *    checks that Upload18 answered (App\Support\Upload18\UploadClaims::windowUsed(); ADDENDUM A9: an Upload18 outage never
 *    uses up the window). 0 on every existing row.
 *  - The drafts still pending from before 1.3.0 were checked through the old API: they are checked again at once with the
 *    new one (next_check_at = now, attempts = 0; ADDENDUM A9), and their give-up window starts again now (answered_seconds
 *    starts at 0 and last_checked_at = now, the moment it counts from), so none of them is failed "not found" before the
 *    new API has looked for it.
 *
 * The reset runs only while a column of this migration is still missing, that is on a database from before 1.3.0, and
 * before the columns are added, so a run that is cut off half way resets again on the next run; it touches pending rows
 * only and writes fixed values, so a second run changes nothing more. Idempotent and safe on 1.2.0-1.2.3 databases.
 * down() drops both columns (the reset needs no undo: those drafts were only checked again).
 */
return new class extends Migration
{
    private const TABLE = 'upload18_claims';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $hasMarker = Schema::hasColumn(self::TABLE, 'name_marker');
        $hasWindow = Schema::hasColumn(self::TABLE, 'answered_seconds');

        if ($hasMarker && $hasWindow) {
            return;
        }

        $this->checkPendingClaimsAgain();

        Schema::table(self::TABLE, function (Blueprint $table) use ($hasMarker, $hasWindow): void {
            if (! $hasMarker) {
                $table->string('name_marker', 24)->nullable()->after('vid');
                $table->unique('name_marker', 'upload18_claims_name_marker_unique');
            }

            if (! $hasWindow) {
                $table->unsignedInteger('answered_seconds')->default(0)->after('attempts');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (Schema::hasColumn(self::TABLE, 'name_marker')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropUnique('upload18_claims_name_marker_unique');
                $table->dropColumn('name_marker');
            });
        }

        if (Schema::hasColumn(self::TABLE, 'answered_seconds')) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropColumn('answered_seconds');
            });
        }
    }

    /**
     * ADDENDUM A9: every draft still pending is checked again at once with the new API, with a fresh give-up window.
     * One UPDATE over the pending rows (the scheduler's state index); finished and failed claims are not touched.
     */
    private function checkPendingClaimsAgain(): void
    {
        $now = now();

        DB::table(self::TABLE)
            ->where('state', 'pending')
            ->update([
                'attempts' => 0,
                'next_check_at' => $now,
                'last_checked_at' => $now,
                'updated_at' => $now,
            ]);
    }
};
