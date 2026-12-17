<?php

namespace Tests\Feature\Updater\Support;

use App\Support\DatabaseBackup;
use App\Support\Updater\UpdatePaths;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The one-click updater exactly as AVDBCMS 1.2.3 shipped it (the version the owner's sites run when they update to the
 * release after it: 1.3.0), for the tests of what passes between two versions; see Updater120 for how it works. A
 * 1.2.3 -> next update runs every step up to the swap in 1.2.3's code (its maintenance hook with 1.2.3's SwapEngine and
 * MaintenanceHook inside: its merge of the language files the owner edited too) and Finish in the next version's.
 *
 * The 20 files of app/Support/Updater of the 1.2.3 release (tests/Feature/Updater/Fixtures/updater-1.2.3, as .txt), each
 * checked against the SHA-256 the 1.2.3 release manifest lists, loaded under the namespace NS. Unlike 1.2.2, the 1.2.3
 * Updater.php and TranslationMerge.php also reach FinishFiles, InstallData and ShippedTexts (Finish refreshes the starter
 * data and the shipped texts), so those three frozen files are part of the set.
 */
final class Updater123
{
    public const NS = 'Tests\\Feature\\Updater\\Frozen\\V123';

    /** The SHA-256 of each file in avdbcms-manifest.json of the 1.2.3 release (avdbcms-1.2.3.zip). */
    private const SHA256 = [
        'UpdateException.php' => '3314545de45bcca671d971319924fd0c2851bb00609c291e67d22c3a4a1ceaf1',
        'Checksum.php' => 'ee871c3e7a16d6af9207568a99aaf5b834480a9f5139373bec627593d45cd61a',
        'Downloader.php' => 'efdf7d87546a049f37f2ce0e01c6636ce53d72a5f3178fdc94a3445be163466d',
        'HookTexts.php' => '098679d3528d55fa097a290cab63adb3ab50c5607c179b3d5dcd60804a5598e9',
        'HookWriter.php' => 'ecf962d9b646e9c19b4e13c26210130194c2f02043f0afcb4f2815d658663691',
        'MaintenanceHook.php' => '75e123325b2530ae5b857b029615824a3d09ba4eaf1f0ac29360a2b924a6d2f2',
        'Manifest.php' => 'baa964510b2ea939c659a3f938198ec3a920a74cad3f9557fff0ed81113fc950',
        'PlanStore.php' => 'f7a9b56ae06339d221a2c4c30ba37eb31f73018ffaba4234e4f03572123caf46',
        'ReleaseCheck.php' => '6b8b3d2093a9e3269daa614ae4ec98584e3ac43be88041d1549c014e7572ff1a',
        'SwapEngine.php' => 'b0c6db6a5658c82cab352a2ca898d2db175f5e4dc1e7a1d3f97d59a720cb015c',
        'SwapPlanner.php' => '3a6a912498c26591b3a25b7c899e7f658d155384ffee4e4460d5bac0e50ebc42',
        'TranslationMerge.php' => 'bd350721ffffba7151611bdc08474fe22d76cb1c47356d66b0e20a4582142b2a',
        'Trash.php' => '71d58f9d970e70c0f7cd3376788e234e1c8abb5114ccfc378b6d6b214858f892',
        'Unpacker.php' => '43fbc1290800c731f92d680550677ab0d4c128e8e9f27793e0cdc52400ffd704',
        'UpdatePaths.php' => '4783268d221a497e5a9bc9f85adba137f1fe2bd4b90bf30a9b064721cb07bfef',
        'Updater.php' => 'ce79284e534c18ffefeb0daf00679eabf09dd070b7eea7819f01f0f404c8b75a',
        'ZipEntries.php' => 'ec9362d4b07e3d057051aa04752f60a41a6a8f06118a10054bcbc371524fc0f4',
        'FinishFiles.php' => '5cc21cf21d09b99bf5019509782b97bb4dd02f767d363c3419753c26581f97d6',
        'InstallData.php' => 'c574a3ed84df33e503da5b095e3591d1e5c8dc25ef57783e0e54c8473c78f15c',
        'ShippedTexts.php' => '62a541e7984f6a1d85c42917ccd3d06fec730fe2770f0dd1c7d5f699106623c4',
    ];

    /** 1.2.3's Updater on the site of $paths, playing $version (the version its code is), with the test's database backup. */
    public static function updater(UpdatePaths $paths, DatabaseBackup $database, string $version): object
    {
        self::load();

        $updater = self::NS.'\\Updater';
        $sitePaths = self::NS.'\\UpdatePaths';
        $check = self::NS.'\\ReleaseCheck';
        $downloader = self::NS.'\\Downloader';

        return new $updater(new $sitePaths($paths->root, $paths->storage), new $check(), $database, new $downloader(), $version);
    }

    /** The class name of 1.2.3's $class (e.g. "SwapEngine"). */
    public static function name(string $class): string
    {
        self::load();

        return self::NS.'\\'.$class;
    }

    private static function load(): void
    {
        if (class_exists(self::NS.'\\Updater', false)) {
            return;
        }

        $source = dirname(__DIR__).'/Fixtures/updater-1.2.3';
        // A folder that stays while this PHP runs: HookWriter reads SwapEngine.php and MaintenanceHook.php next to
        // itself whenever it writes a hook, in every test.
        $folder = str_replace('\\', '/', storage_path('framework/testing/updater-1.2.3-'.substr(hash('sha256', implode(',', self::SHA256)), 0, 12)));
        File::ensureDirectoryExists($folder);
        $namespace = self::NS;

        foreach (self::SHA256 as $file => $hash) {
            $code = (string) @file_get_contents($source.'/'.$file.'.txt');

            if (! hash_equals($hash, hash('sha256', $code))) {
                throw new RuntimeException('tests/Feature/Updater/Fixtures/updater-1.2.3/'.$file.'.txt is not the file AVDBCMS 1.2.3 shipped.');
            }

            // strtr() takes the longer key first: HookWriter's "namespace App\\Support\\Updater;" in a double-quoted
            // string, then every plain App\Support\Updater.
            $code = strtr($code, [
                'App\\\\Support\\\\Updater' => str_replace('\\', '\\\\', $namespace),
                'App\\Support\\Updater' => $namespace,
            ]);

            if (! is_file($folder.'/'.$file) || (string) file_get_contents($folder.'/'.$file) !== $code) {
                file_put_contents($folder.'/'.$file, $code);
            }
        }

        foreach (array_keys(self::SHA256) as $file) {
            require_once $folder.'/'.$file;
        }
    }
}
