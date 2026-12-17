<?php

use App\Support\Upload18\BundledKey;
use Illuminate\Database\Migrations\Migration;

/**
 * AVDBCMS 1.3.0: the shared Upload18 key that 1.2.3 shipped in database/install/example.sql ("AVDBCMS public download")
 * no longer works. From December 2026 Upload18 binds every key to a whitelist of server IPs, so a key shared by many
 * sites answers 403 ip_whitelist_required and can never work again. A site whose stored upload18_api_key is still exactly
 * that shared key (or the even older 1.2.0-1.2.2 master key) has it cleared here, so an upload fails with a clear
 * "create your own restricted key on upload18.to" notice instead of a dead key; any other value (the owner's own key, an
 * empty field) is never touched. Logged in Tools > Logs > Admin actions by App\Support\Upload18\BundledKey, which never
 * writes a key in code (only the SHA-256 of a retired key is kept). Safe to run again (the key reads empty then) and on
 * 1.2.0-1.2.3 databases.
 *
 * Together with 2026_10_25_140100 (which now clears instead of swapping): a site updating straight from 1.2.0-1.2.2 runs
 * that older migration for the first time and clears the master key; a 1.2.3 site already ran it, so this one clears the
 * 1.2.3 shared key. Either way replaceRetired() is idempotent, so running both changes nothing twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        BundledKey::replaceRetired();
    }

    public function down(): void
    {
        // Nothing: putting a dead shared key back would only stop every upload of the site again.
    }
};
