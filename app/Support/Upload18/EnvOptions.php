<?php

namespace App\Support\Upload18;

/**
 * The two Upload18 options of AVDBCMS 1.3.0 that an owner may set in .env (see .env.example): UPLOAD18_FORCE_IPV4 and
 * UPLOAD18_FOLDER_ID, in the form Settings > Videos & uploads stores them (group "uploads"). The installer stores them
 * with the other UPLOAD18_* values (Installer::writeCoreSettings()) and the update to 1.3.0 seeds the new rows from them
 * (migration 2026_12_17_000500), so an owner who followed .env.example gets what it says; after that the stored rows
 * decide, as for every Upload18 setting (AppServiceProvider and Upload18Service read the row first).
 */
final class EnvOptions
{
    /** The largest Upload18 folder number the admin card accepts (SettingsController: integer, 0-999999). */
    public const MAX_FOLDER_ID = 999999;

    /** upload18_force_ipv4: "1" for an on value (true, 1, "1", "true", "yes", "on" in any case), else "0". */
    public static function forceIpv4(mixed $value): string
    {
        if ($value === true || $value === 1) {
            return '1';
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    }

    /** upload18_folder_id: a folder number (digits, at most MAX_FOLDER_ID, no leading zeros), else "0" (the account default). */
    public static function folderId(mixed $value): string
    {
        $value = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');

        if ($value === '' || ! ctype_digit($value)) {
            return '0';
        }

        $value = ltrim($value, '0');

        return $value !== '' && strlen($value) <= strlen((string) self::MAX_FOLDER_ID) && (int) $value <= self::MAX_FOLDER_ID ? $value : '0';
    }
}
