<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\Updater\InstallData;
use App\Support\Upload18\BundledKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The 1.3.0 Upload18 key migrations (2026_12_17_000200_clear_shared_upload18_key, and its 1.2.3 sibling
 * 2026_10_25_140100_replace_retired_upload18_key, which now clears instead of swapping). From December 2026 Upload18 binds
 * every key to a whitelist of server IPs, so the shared "AVDBCMS public download" key of 1.2.3 (and the older 1.2.0-1.2.2
 * master key) answers 403 and can never work again. A site whose stored upload18_api_key is still exactly one of those
 * retired keys has it CLEARED here (App\Support\Upload18\BundledKey::replaceRetired()), so an upload fails with a clear
 * "create your own restricted key on upload18.to" notice instead of a dead key; any other value is never touched. No key
 * is ever written in code (only the SHA-256 of a retired key). These tests use a made-up retired key: no real key is in
 * them.
 */
class Upload18PublicKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_17_000200_clear_shared_upload18_key';

    private const RETIRED = 'retiredTestKey0000000000000AB';

    protected function setUp(): void
    {
        parent::setUp();

        BundledKey::$retiredHashes = [hash('sha256', self::RETIRED)];
    }

    protected function tearDown(): void
    {
        BundledKey::$retiredHashes = null;

        parent::tearDown();
    }

    public function test_a_site_still_on_the_retired_key_is_cleared_once(): void
    {
        $this->storedKey(self::RETIRED);
        $this->assertSame(self::RETIRED, Setting::getGroup('uploads')['upload18_api_key']);

        $this->migrate();

        $this->assertSame('', $this->value());
        $this->assertSame('', Setting::getGroup('uploads')['upload18_api_key'], 'the settings cache was cleared');
        $this->assertSame(1, $this->audits());

        // The audit tells the owner what to do; it never writes the key itself.
        $details = (string) DB::table('admin_audit_logs')->where('action', BundledKey::AUDIT_ACTION)->value('details');
        $this->assertStringNotContainsString(self::RETIRED, $details);
        $this->assertStringContainsString('upload18.to', $details);

        $this->migrate();

        $this->assertSame('', $this->value());
        $this->assertSame(1, $this->audits(), 'safe to run again');
    }

    public function test_an_owners_own_key_and_an_empty_field_are_never_touched(): void
    {
        foreach (['u18r_OwnersOwnRestrictedKey00000000000000000', ''] as $own) {
            $this->storedKey($own);
            $this->migrate();

            $this->assertSame($own, $this->value());
            $this->assertSame(0, $this->audits());
        }
    }

    public function test_no_settings_row_and_the_retired_key_in_env_gets_a_blank_row(): void
    {
        DB::table('settings')->where('key', 'upload18_api_key')->delete();
        config(['services.upload18.api_key' => self::RETIRED]);

        $this->migrate();

        // A blank row hides the retired .env key (the database row wins), so the site stops sending the dead key.
        $this->assertSame('', $this->value());
        $this->assertSame('uploads', DB::table('settings')->where('key', 'upload18_api_key')->value('group'));
        $this->assertSame(1, $this->audits());
    }

    public function test_both_key_migrations_clear_the_retired_key(): void
    {
        // A site updating straight from 1.2.0-1.2.2 runs the older migration (it clears the master key); a 1.2.3 site runs
        // this one (it clears the 1.2.3 shared key). Both call replaceRetired(), so either clears a site still on a retired
        // key, and running the other afterwards changes nothing (idempotent).
        foreach (['2026_10_25_140100_replace_retired_upload18_key', self::MIGRATION] as $migration) {
            $this->storedKey(self::RETIRED);

            $this->runMigration($migration);
            $this->assertSame('', $this->value(), $migration);

            // The sibling migration run afterwards leaves the already-cleared key alone.
            $this->runMigration($migration === self::MIGRATION ? '2026_10_25_140100_replace_retired_upload18_key' : self::MIGRATION);
            $this->assertSame('', $this->value(), $migration.' (sibling)');
        }
    }

    public function test_only_the_hash_of_the_retired_key_is_in_the_code(): void
    {
        BundledKey::$retiredHashes = null;

        $this->assertNotEmpty(BundledKey::RETIRED_SHA256);
        foreach (BundledKey::RETIRED_SHA256 as $hash) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        }

        // The project's own example.sql ships a blank Upload18 key in 1.3.0 (no key is bundled any more): the row exists,
        // it is not a retired key, and nothing is "shipped".
        $stream = fopen(base_path(InstallData::PATH), 'rb');
        $key = BundledKey::keyFromSqlStream($stream);
        fclose($stream);

        $this->assertNotNull($key, 'example.sql has an upload18_api_key row');
        $this->assertFalse(BundledKey::isRetired($key), 'the bundled key row is not a retired key');
        $this->assertNull(BundledKey::shippedKey(), '1.3.0 ships no bundled key');

        foreach ([
            'app/Support/Upload18/BundledKey.php',
            'database/migrations/2026_10_25_140100_replace_retired_upload18_key.php',
            'database/migrations/'.self::MIGRATION.'.php',
        ] as $file) {
            $this->assertDoesNotMatchRegularExpression('/u18[rt]_[A-Za-z0-9]{8,}/', (string) file_get_contents(base_path($file)), $file);
        }
    }

    private function migrate(): void
    {
        $this->runMigration(self::MIGRATION);
    }

    private function runMigration(string $name): void
    {
        $migration = require database_path('migrations/'.$name.'.php');
        $migration->up();
    }

    private function storedKey(string $value): void
    {
        DB::table('admin_audit_logs')->delete();
        DB::table('settings')->updateOrInsert(['key' => 'upload18_api_key'], ['value' => $value, 'group' => 'uploads', 'updated_at' => now()->subDay()]);
        Setting::clearCache();
    }

    private function value(): ?string
    {
        return DB::table('settings')->where('key', 'upload18_api_key')->value('value');
    }

    private function audits(): int
    {
        return DB::table('admin_audit_logs')->where('action', BundledKey::AUDIT_ACTION)->count();
    }
}
