<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Storage;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/disk.php';


/**
 * Default local Storage disk roots under `storage/projects/<scope>/files`
 * when a project context is bound, keeping project files isolated from sibling
 * projects and from kit-wide runtime directories.
 */
return new Test(
   description: 'Default local Storage disk isolates mounted projects under storage/projects/<scope>/files',
   test: function () {
      $base = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $slugA = 'StoreA~' . bin2hex(random_bytes(3));
      $slugB = 'StoreB~' . bin2hex(random_bytes(3));
      $purge = static function (string $path) use (&$purge): void {
         if (is_dir($path) && is_link($path) === false) {
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);

            return;
         }
         @unlink($path);
      };

      try {
         // # Unmounted default keeps BOOTGLY_STORAGE_DIR for backwards compatibility
         Context::reset();
         $Unmounted = new Storage();
         yield assert(
            assertion: ($Unmounted->Config->disks['local']['root'] ?? null) === $base,
            description: 'unmounted default local Storage keeps BOOTGLY_STORAGE_DIR root'
         );

         // # Mounted projects isolate under storage/projects/<scope>/files
         Context::bind($slugA);
         $StorageA = new Storage();
         $rootA = $StorageA->Config->disks['local']['root'] ?? null;

         Context::bind($slugB);
         $StorageB = new Storage();
         $rootB = $StorageB->Config->disks['local']['root'] ?? null;

         yield assert(
            assertion: $rootA === "{$base}/projects/{$slugA}/files"
               && $rootB === "{$base}/projects/{$slugB}/files",
            description: "mounted Storage defaults to per-project files/ roots ({$rootA} vs {$rootB})"
         );

         // # Writes and listings stay isolated between projects and off kit runtime dirs
         $StorageA->write('report.csv', source('alpha-data'));
         $StorageB->write('report.csv', source('beta-data'));
         yield assert(
            assertion: grab($StorageA->open(), 'report.csv') === 'alpha-data'
               && grab($StorageB->open(), 'report.csv') === 'beta-data'
               && $StorageA->list() === ['report.csv']
               && $StorageB->list() === ['report.csv'],
            description: 'two mounted projects never collide on identical filenames or see kit runtime directories'
         );

         // # Explicit disk root overrides remain respected while mounted
         $custom = sys_get_temp_dir() . '/bootgly-storage-explicit-' . bin2hex(random_bytes(4));
         $Explicit = new Storage([
            'disks' => [
               'local' => ['driver' => 'local', 'root' => $custom],
            ],
         ]);
         yield assert(
            assertion: ($Explicit->Config->disks['local']['root'] ?? null) === $custom,
            description: 'explicit local disk root is preserved even when a project context is mounted'
         );

         // # Project-local Context::$root takes precedence in Storage\Config and writes (booted and unbooted)
         $localBase = Temporaries::reserve('storage-local-config');
         $localRoot = "{$localBase}/storage";
         $localSlug = 'StoreLocal~' . bin2hex(random_bytes(3));
         Context::bind($localSlug, $localRoot);
         $LocalConfig = new Storage\Config();
         $LocalStorage = new Storage();
         $LocalStorage->write('local.txt', source('local-payload'));
         $bootedLocalRoot = $LocalConfig->disks['local']['root'] ?? null;
         $bootedLocalData = grab($LocalStorage->open(), 'local.txt');
         $bootedLocalFile = is_file("{$localRoot}/files/local.txt");
         $purge($localBase);

         yield assert(
            assertion: $bootedLocalRoot === rtrim($localRoot, '/') . '/files'
               && $bootedLocalData === 'local-payload'
               && $bootedLocalFile === true,
            description: 'booted Storage\Config and Storage resolve and write inside Context::$root/files'
         );

         if (function_exists('proc_open') === true) {
            $unbootedBase = Temporaries::reserve('storage-unbooted-local');
            $unbootedRoot = "{$unbootedBase}/storage";
            $unbootedScript = <<<'PHP'
spl_autoload_register(static function (string $class): void {
   if (str_starts_with($class, 'Bootgly\\')) {
      $file = $GLOBALS['argv'][1] . '/' . str_replace('\\', '/', $class) . '.php';
      if (is_file($file)) {
         require $file;
      }
   }
});
$hasConst = defined('BOOTGLY_STORAGE_DIR');
Bootgly\ABI\Context::bind($argv[2], $argv[3]);
$Config = new Bootgly\ABI\Resources\Storage\Config();
$Storage = new Bootgly\ABI\Resources\Storage();
$stream = fopen('php://temp', 'r+');
fwrite($stream, 'unbooted-payload');
rewind($stream);
$wrote = $Storage->write('sub.txt', $stream);
fclose($stream);
echo json_encode([
   'hasConst' => $hasConst,
   'root' => $Config->disks['local']['root'] ?? null,
   'wrote' => $wrote,
   'file' => is_file(rtrim($argv[3], '/') . '/files/sub.txt')
      ? file_get_contents(rtrim($argv[3], '/') . '/files/sub.txt')
      : null,
]);
PHP;
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $env = getenv();
            unset($env['BOOTGLY_STORAGE_DIR']);
            $Proc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $unbootedScript, dirname(__DIR__, 5), $localSlug, $unbootedRoot],
               $descriptors,
               $pipes,
               null,
               $env
            );
            $unbootedData = null;
            if (is_resource($Proc)) {
               fclose($pipes[0]);
               $stdout = trim((string) stream_get_contents($pipes[1]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               proc_close($Proc);
               $unbootedData = json_decode($stdout, true);
            }
            $purge($unbootedBase);

            yield assert(
               assertion: is_array($unbootedData)
                  && ($unbootedData['hasConst'] ?? true) === false
                  && ($unbootedData['root'] ?? null) === rtrim($unbootedRoot, '/') . '/files'
                  && ($unbootedData['wrote'] ?? false) === true
                  && ($unbootedData['file'] ?? null) === 'unbooted-payload',
               description: 'unbooted child without BOOTGLY_STORAGE_DIR resolves Storage\Config and writes inside Context::$root/files'
            );
         }

         // # Isolated storage context safety: symlinked storage/projects (missing + pre-existing target dirs),
         //   0777 storage/projects/<scope>, unmounted Local(BOOTGLY_STORAGE_DIR), and non-writable 0555 storage/projects
         if (DIRECTORY_SEPARATOR !== '\\' && function_exists('proc_open') === true) {
            $root = dirname(__DIR__, 5);
            $lab = Temporaries::reserve('storage-project-safety');
            $symMissingStorage = "{$lab}/sym-missing/storage";
            $outsideMissing = "{$lab}/outside-missing";
            $symPreStorage = "{$lab}/sym-pre/storage";
            $outsidePre = "{$lab}/outside-pre";
            $wideStorage = "{$lab}/wide/storage";
            $unmountedSymStorage = "{$lab}/unmounted-sym/storage";
            $unmountedInternal = "{$unmountedSymStorage}/internal";
            $unmountedWideStorage = "{$lab}/unmounted-wide/storage";
            $roStorage = "{$lab}/ro-projects/storage";
            $aliasStorage = "{$lab}/alias-unsafe/storage";
            $directScopeStorage = "{$lab}/direct-scope/storage";
            $realKit = "{$lab}/real-kit";
            $linkKit = "{$lab}/link-kit";
            $linkedStorage = "{$linkKit}/storage";
            $cacheSwapStorage = "{$lab}/cache-swap/storage";
            $cacheSwapOutside = "{$lab}/cache-swap-outside";
            $reservedStorage = "{$lab}/reserved/storage";
            $unreadableStorage = "{$lab}/unreadable/storage";
            $purgeStorage = "{$lab}/purge-safety/storage";
            $purgeOutside = "{$lab}/purge-outside";
            $noExec0400Storage = "{$lab}/noexec-0400/storage";
            $noExec0600Storage = "{$lab}/noexec-0600/storage";
            $siblingStorage = "{$lab}/sibling-soft/storage";
            $absentAliasReal = "{$lab}/absent-alias/real";
            $absentAliasLink = "{$lab}/absent-alias/link";
            $emptyConstDisk = "{$lab}/empty-const-disk";
            $ancestorSwapRoot = "{$lab}/ancestor-swap/root";
            $ancestorSwapOutside = "{$lab}/ancestor-swap/outside";
            $symDiskReal = "{$lab}/sym-disk/real-disk";
            $symDiskLink = "{$lab}/sym-disk/link-disk";
            $symDiskStorage = "{$lab}/sym-disk/storage";
            $symScopeTarget = "{$lab}/sym-disk/scope-target";
            $canonAliasReal = "{$lab}/canon-alias/real";
            $canonAliasLink = "{$lab}/canon-alias/link";
            $relDotKit = "{$lab}/rel-dot/kit";
            $relDotOther = "{$lab}/rel-dot/other";
            $relUpKit = "{$lab}/rel-up/kit";
            $relUpOther = "{$lab}/rel-up/other";
            $nonLeadLab = "{$lab}/non-lead";
            $driftLab = "{$lab}/drift";

            $runProc = static function (string $probeCode, array $args) use ($root): array {
               $descriptors = [
                  0 => ['pipe', 'r'],
                  1 => ['pipe', 'w'],
                  2 => ['pipe', 'w'],
               ];
               $Proc = proc_open([PHP_BINARY, '-d', 'opcache.jit=0', '-r', $probeCode, $root, ...$args], $descriptors, $pipes);
               if ($Proc === false) {
                  return ['exit' => -1, 'data' => null, 'stderr' => ''];
               }
               fclose($pipes[0]);
               $stdout = trim((string) stream_get_contents($pipes[1]));
               $stderr = trim((string) stream_get_contents($pipes[2]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               $exit = proc_close($Proc);

               return [
                  'exit' => $exit,
                  'data' => json_decode($stdout, true),
                  'stderr' => $stderr,
               ];
            };

            $runStorageProbe = static function (string $storagePath, string $project) use ($runProc): array {
               $probeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
$Storage = new Bootgly\ABI\Resources\Storage();
$Disk = $Storage->open();

$src = fopen('php://temp', 'r+');
fwrite($src, 'blocked-payload');
rewind($src);
$writeOk = $Storage->write('pwn.txt', $src);
$writeError = $Disk->error;

$sink = fopen('php://temp', 'r+');
$readOk = $Storage->read('secret.txt', $sink);
$readError = $Disk->error;
rewind($sink);
$readBody = (string) stream_get_contents($sink);

$checkOk = $Storage->check('secret.txt');
$checkError = $Disk->error;
$listOut = $Storage->list();
$listError = $Disk->error;
$deleteOk = $Storage->delete('secret.txt');
$deleteError = $Disk->error;
$clearOk = $Storage->clear();
$clearError = $Disk->error;
$copyOk = $Storage->copy('secret.txt', 'copied.txt');
$copyError = $Disk->error;
$moveOk = $Storage->move('secret.txt', 'moved.txt');
$moveError = $Disk->error;
$measureOut = $Storage->measure('secret.txt');
$measureError = $Disk->error;
$inspectOut = $Storage->inspect('secret.txt');
$inspectError = $Disk->error;
$makeOk = $Storage->make('nested');
$makeError = $Disk->error;

echo json_encode([
   'writeOk' => $writeOk,
   'writeError' => $writeError,
   'readOk' => $readOk,
   'readError' => $readError,
   'readBody' => $readBody,
   'checkOk' => $checkOk,
   'checkError' => $checkError,
   'listOut' => $listOut,
   'listError' => $listError,
   'deleteOk' => $deleteOk,
   'deleteError' => $deleteError,
   'clearOk' => $clearOk,
   'clearError' => $clearError,
   'copyOk' => $copyOk,
   'copyError' => $copyError,
   'moveOk' => $moveOk,
   'moveError' => $moveError,
   'measureOut' => $measureOut,
   'measureError' => $measureError,
   'inspectOut' => $inspectOut,
   'inspectError' => $inspectError,
   'makeOk' => $makeOk,
   'makeError' => $makeError,
]);
PHP;

               return $runProc($probeCode, [$storagePath, $project]);
            };

            $runUnmountedProbe = static function (string $storagePath, string $project) use ($runProc): array {
               $probeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local(rtrim(BOOTGLY_STORAGE_DIR, '/'));
$prefix = "projects/{$argv[3]}/files";

$src = fopen('php://temp', 'r+');
fwrite($src, 'blocked-payload');
rewind($src);
$writeOk = $Disk->write("{$prefix}/pwn.txt", $src);
$writeError = $Disk->error;

$sink = fopen('php://temp', 'r+');
$readOk = $Disk->read("{$prefix}/secret.txt", $sink);
$readError = $Disk->error;
rewind($sink);
$readBody = (string) stream_get_contents($sink);

$checkOk = $Disk->check("{$prefix}/secret.txt");
$checkError = $Disk->error;
$listOut = $Disk->list($prefix);
$listError = $Disk->error;
$deleteOk = $Disk->delete("{$prefix}/secret.txt");
$deleteError = $Disk->error;
$clearOk = $Disk->clear($prefix);
$clearError = $Disk->error;
$copyOk = $Disk->copy("{$prefix}/secret.txt", "{$prefix}/copied.txt");
$copyError = $Disk->error;
$moveOk = $Disk->move("{$prefix}/secret.txt", "{$prefix}/moved.txt");
$moveError = $Disk->error;
$measureOut = $Disk->measure("{$prefix}/secret.txt");
$measureError = $Disk->error;
$inspectOut = $Disk->inspect("{$prefix}/secret.txt");
$inspectError = $Disk->error;
$makeOk = $Disk->make("{$prefix}/nested");
$makeError = $Disk->error;

echo json_encode([
   'writeOk' => $writeOk,
   'writeError' => $writeError,
   'readOk' => $readOk,
   'readError' => $readError,
   'readBody' => $readBody,
   'checkOk' => $checkOk,
   'checkError' => $checkError,
   'listOut' => $listOut,
   'listError' => $listError,
   'deleteOk' => $deleteOk,
   'deleteError' => $deleteError,
   'clearOk' => $clearOk,
   'clearError' => $clearError,
   'copyOk' => $copyOk,
   'copyError' => $copyError,
   'moveOk' => $moveOk,
   'moveError' => $moveError,
   'measureOut' => $measureOut,
   'measureError' => $measureError,
   'inspectOut' => $inspectOut,
   'inspectError' => $inspectError,
   'makeOk' => $makeOk,
   'makeError' => $makeError,
]);
PHP;

               return $runProc($probeCode, [$storagePath, $project]);
            };

            $runReadOnlyProbe = static function (string $storagePath, string $project) use ($runProc): array {
               $probeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::bind($argv[3]);
$Storage = new Bootgly\ABI\Resources\Storage();
$Disk = $Storage->open();

$deleteOk = $Storage->delete('missing.txt');
$deleteError = $Disk->error;
$clearOk = $Storage->clear();
$clearError = $Disk->error;
$checkOk = $Storage->check('missing.txt');
$checkError = $Disk->error;
$listOut = $Storage->list();
$listError = $Disk->error;
$measureOut = $Storage->measure('missing.txt');
$measureError = $Disk->error;
$inspectOut = $Storage->inspect('missing.txt');
$inspectError = $Disk->error;
$sink = fopen('php://temp', 'r+');
$readOk = $Storage->read('missing.txt', $sink);
$readError = $Disk->error;
$copyOk = $Storage->copy('missing.txt', 'dst.txt');
$copyError = $Disk->error;
$moveOk = $Storage->move('missing.txt', 'dst.txt');
$moveError = $Disk->error;

echo json_encode([
   'deleteOk' => $deleteOk,
   'deleteError' => $deleteError,
   'clearOk' => $clearOk,
   'clearError' => $clearError,
   'checkOk' => $checkOk,
   'checkError' => $checkError,
   'listOut' => $listOut,
   'listError' => $listError,
   'measureOut' => $measureOut,
   'measureError' => $measureError,
   'inspectOut' => $inspectOut,
   'inspectError' => $inspectError,
   'readOk' => $readOk,
   'readError' => $readError,
   'copyOk' => $copyOk,
   'copyError' => $copyError,
   'moveOk' => $moveOk,
   'moveError' => $moveError,
]);
PHP;

               return $runProc($probeCode, [$storagePath, $project]);
            };

            $allFailedClosed = static function (array $probe): bool {
               if (($probe['exit'] ?? -1) !== 0 || is_array($probe['data'] ?? null) === false) {
                  return false;
               }
               $data = $probe['data'];
               $errorKeys = [
                  'writeError',
                  'readError',
                  'checkError',
                  'listError',
                  'deleteError',
                  'clearError',
                  'copyError',
                  'moveError',
                  'measureError',
                  'inspectError',
                  'makeError',
               ];
               foreach ($errorKeys as $key) {
                  if (str_contains((string) ($data[$key] ?? ''), 'storage root preparation failed') === false) {
                     return false;
                  }
               }

               return ($data['writeOk'] ?? true) === false
                  && ($data['readOk'] ?? true) === false
                  && ($data['readBody'] ?? null) === ''
                  && ($data['checkOk'] ?? true) === false
                  && ($data['listOut'] ?? null) === []
                  && ($data['deleteOk'] ?? true) === false
                  && ($data['clearOk'] ?? true) === false
                  && ($data['copyOk'] ?? true) === false
                  && ($data['moveOk'] ?? true) === false
                  && ($data['measureOut'] ?? true) === false
                  && ($data['inspectOut'] ?? true) === false
                  && ($data['makeOk'] ?? true) === false;
            };

            try {
               // @ 1. Symlinked storage/projects with missing EvilApp/files target directory
               mkdir($symMissingStorage, 0755, true);
               chmod($symMissingStorage, 0755);
               mkdir($outsideMissing, 0755, true);
               chmod($outsideMissing, 0755);
               symlink($outsideMissing, "{$symMissingStorage}/projects");

               $missingProbe = $runStorageProbe($symMissingStorage, 'EvilApp');
               yield assert(
                  assertion: $allFailedClosed($missingProbe) === true
                     && scan($outsideMissing) === [],
                  description: 'symlinked storage/projects with missing EvilApp/files fails closed on all Local operations and creates nothing outside (' . json_encode($missingProbe) . ')'
               );

               // @ 2. Symlinked storage/projects with pre-existing EvilApp/files and secret.txt
               mkdir($symPreStorage, 0755, true);
               chmod($symPreStorage, 0755);
               mkdir("{$outsidePre}/EvilApp/files", 0755, true);
               chmod($outsidePre, 0755);
               file_put_contents("{$outsidePre}/EvilApp/files/secret.txt", 'TOPSECRET');
               symlink($outsidePre, "{$symPreStorage}/projects");

               $preProbe = $runStorageProbe($symPreStorage, 'EvilApp');
               yield assert(
                  assertion: $allFailedClosed($preProbe) === true
                     && is_file("{$outsidePre}/EvilApp/files/pwn.txt") === false
                     && is_file("{$outsidePre}/EvilApp/files/copied.txt") === false
                     && is_file("{$outsidePre}/EvilApp/files/moved.txt") === false
                     && is_dir("{$outsidePre}/EvilApp/files/nested") === false
                     && file_get_contents("{$outsidePre}/EvilApp/files/secret.txt") === 'TOPSECRET',
                  description: 'symlinked storage/projects with pre-existing EvilApp/files fails closed on all Local operations without touching outside files (' . json_encode($preProbe) . ')'
               );

               // @ 3. Pre-existing 0777 storage/projects/EvilApp with pre-existing files/secret.txt
               mkdir("{$wideStorage}/projects/EvilApp/files", 0755, true);
               chmod($wideStorage, 0755);
               chmod("{$wideStorage}/projects", 0755);
               chmod("{$wideStorage}/projects/EvilApp", 0777);
               file_put_contents("{$wideStorage}/projects/EvilApp/files/secret.txt", 'WIDE-SECRET');

               $wideProbe = $runStorageProbe($wideStorage, 'EvilApp');
               yield assert(
                  assertion: $allFailedClosed($wideProbe) === true
                     && is_file("{$wideStorage}/projects/EvilApp/files/pwn.txt") === false
                     && is_file("{$wideStorage}/projects/EvilApp/files/copied.txt") === false
                     && is_file("{$wideStorage}/projects/EvilApp/files/moved.txt") === false
                     && is_dir("{$wideStorage}/projects/EvilApp/files/nested") === false
                     && file_get_contents("{$wideStorage}/projects/EvilApp/files/secret.txt") === 'WIDE-SECRET',
                  description: 'world-writable 0777 storage/projects/EvilApp fails closed on all Local operations without reading or modifying files (' . json_encode($wideProbe) . ')'
               );

               // @ 4. Unmounted Local(BOOTGLY_STORAGE_DIR) cannot bypass Context::prepare() on projects/<scope>/...
               mkdir("{$unmountedInternal}/EvilApp/files", 0755, true);
               chmod($unmountedSymStorage, 0755);
               chmod($unmountedInternal, 0755);
               file_put_contents("{$unmountedInternal}/EvilApp/files/secret.txt", 'INTERNAL-SECRET');
               symlink($unmountedInternal, "{$unmountedSymStorage}/projects");

               mkdir("{$unmountedWideStorage}/projects/EvilApp/files", 0755, true);
               chmod($unmountedWideStorage, 0755);
               chmod("{$unmountedWideStorage}/projects", 0755);
               chmod("{$unmountedWideStorage}/projects/EvilApp", 0777);
               file_put_contents("{$unmountedWideStorage}/projects/EvilApp/files/secret.txt", 'UNMOUNTED-WIDE-SECRET');

               $unmountedSymProbe = $runUnmountedProbe($unmountedSymStorage, 'EvilApp');
               $unmountedWideProbe = $runUnmountedProbe($unmountedWideStorage, 'EvilApp');
               yield assert(
                  assertion: $allFailedClosed($unmountedSymProbe) === true
                     && is_file("{$unmountedInternal}/EvilApp/files/pwn.txt") === false
                     && is_file("{$unmountedInternal}/EvilApp/files/copied.txt") === false
                     && is_file("{$unmountedInternal}/EvilApp/files/moved.txt") === false
                     && is_dir("{$unmountedInternal}/EvilApp/files/nested") === false
                     && file_get_contents("{$unmountedInternal}/EvilApp/files/secret.txt") === 'INTERNAL-SECRET'
                     && $allFailedClosed($unmountedWideProbe) === true
                     && is_file("{$unmountedWideStorage}/projects/EvilApp/files/pwn.txt") === false
                     && is_file("{$unmountedWideStorage}/projects/EvilApp/files/copied.txt") === false
                     && is_file("{$unmountedWideStorage}/projects/EvilApp/files/moved.txt") === false
                     && is_dir("{$unmountedWideStorage}/projects/EvilApp/files/nested") === false
                     && file_get_contents("{$unmountedWideStorage}/projects/EvilApp/files/secret.txt") === 'UNMOUNTED-WIDE-SECRET',
                  description: 'unmounted Local(BOOTGLY_STORAGE_DIR) fails closed on all operations targeting symlinked storage/projects -> storage/internal or 0777 storage/projects/EvilApp (' . json_encode([$unmountedSymProbe, $unmountedWideProbe]) . ')'
               );

               // @ 5. Non-writable 0555 storage/projects: read-only/idempotent calls succeed without mutating disk or setting error
               mkdir("{$roStorage}/projects", 0755, true);
               chmod($roStorage, 0755);
               chmod("{$roStorage}/projects", 0555);

               $roProbe = $runReadOnlyProbe($roStorage, 'ReadOnlyApp');
               $roData = is_array($roProbe['data'] ?? null) ? $roProbe['data'] : [];
               yield assert(
                  assertion: $roProbe['exit'] === 0
                     && ($roData['deleteOk'] ?? null) === true
                     && ($roData['deleteError'] ?? null) === ''
                     && ($roData['clearOk'] ?? null) === true
                     && ($roData['clearError'] ?? null) === ''
                     && ($roData['checkOk'] ?? null) === false
                     && ($roData['checkError'] ?? null) === ''
                     && ($roData['listOut'] ?? null) === []
                     && ($roData['listError'] ?? null) === ''
                     && ($roData['measureOut'] ?? null) === false
                     && ($roData['measureError'] ?? null) === ''
                     && ($roData['inspectOut'] ?? null) === false
                     && ($roData['inspectError'] ?? null) === ''
                     && ($roData['readOk'] ?? true) === false
                     && str_contains((string) ($roData['readError'] ?? ''), 'not found') === true
                     && str_contains((string) ($roData['readError'] ?? ''), 'storage root preparation failed') === false
                     && ($roData['copyOk'] ?? true) === false
                     && str_contains((string) ($roData['copyError'] ?? ''), 'not found') === true
                     && str_contains((string) ($roData['copyError'] ?? ''), 'storage root preparation failed') === false
                     && ($roData['moveOk'] ?? true) === false
                     && str_contains((string) ($roData['moveError'] ?? ''), 'not found') === true
                     && str_contains((string) ($roData['moveError'] ?? ''), 'storage root preparation failed') === false
                     && is_dir("{$roStorage}/projects/ReadOnlyApp") === false
                     && scan("{$roStorage}/projects") === [],
                  description: 'non-writable 0555 storage/projects allows delete(missing)/clear/check/list/measure/inspect and returns not found for read/copy/move without mutating disk (' . json_encode($roProbe) . ')'
               );

               // @ 6. In-root symlink `storage/alias -> storage/projects/UnsafeApp` (0777) and recursive list()/clear() fail closed
               mkdir("{$aliasStorage}/projects/UnsafeApp", 0755, true);
               chmod($aliasStorage, 0755);
               chmod("{$aliasStorage}/projects", 0755);
               chmod("{$aliasStorage}/projects/UnsafeApp", 0777);
               file_put_contents("{$aliasStorage}/projects/UnsafeApp/secret.txt", 'ALIAS-SECRET');
               file_put_contents("{$aliasStorage}/top.txt", 'TOP');
               symlink("{$aliasStorage}/projects/UnsafeApp", "{$aliasStorage}/alias");

               $aliasProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local(rtrim(BOOTGLY_STORAGE_DIR, '/'));

$sink = fopen('php://temp', 'r+');
$readOk = $Disk->read('alias/secret.txt', $sink);
$readError = $Disk->error;
rewind($sink);
$readBody = (string) stream_get_contents($sink);

$src = fopen('php://temp', 'r+');
fwrite($src, 'pwned');
rewind($src);
$writeOk = $Disk->write('alias/pwned.txt', $src);
$writeError = $Disk->error;

$listAlias = $Disk->list('alias');
$listAliasError = $Disk->error;
$deleteAlias = $Disk->delete('alias/secret.txt');
$deleteAliasError = $Disk->error;
$clearAlias = $Disk->clear('alias');
$clearAliasError = $Disk->error;
$makeAlias = $Disk->make('alias/nested');
$makeAliasError = $Disk->error;

$listRootRec = $Disk->list('', true);
$listRootRecError = $Disk->error;
$listProjRec = $Disk->list('projects', true);
$listProjRecError = $Disk->error;
$listProjFlat = $Disk->list('projects', false);
$listProjFlatError = $Disk->error;
$clearProj = $Disk->clear('projects');
$clearProjError = $Disk->error;
$clearRoot = $Disk->clear('');
$clearRootError = $Disk->error;

echo json_encode([
   'readOk' => $readOk,
   'readError' => $readError,
   'readBody' => $readBody,
   'writeOk' => $writeOk,
   'writeError' => $writeError,
   'listAlias' => $listAlias,
   'listAliasError' => $listAliasError,
   'deleteAlias' => $deleteAlias,
   'deleteAliasError' => $deleteAliasError,
   'clearAlias' => $clearAlias,
   'clearAliasError' => $clearAliasError,
   'makeAlias' => $makeAlias,
   'makeAliasError' => $makeAliasError,
   'listRootRec' => $listRootRec,
   'listRootRecError' => $listRootRecError,
   'listProjRec' => $listProjRec,
   'listProjRecError' => $listProjRecError,
   'listProjFlat' => $listProjFlat,
   'listProjFlatError' => $listProjFlatError,
   'clearProj' => $clearProj,
   'clearProjError' => $clearProjError,
   'clearRoot' => $clearRoot,
   'clearRootError' => $clearRootError,
]);
PHP;
               $aliasProbe = $runProc($aliasProbeCode, [$aliasStorage]);
               $aliasData = is_array($aliasProbe['data'] ?? null) ? $aliasProbe['data'] : [];
               $aliasErrorKeys = [
                  'readError',
                  'writeError',
                  'listAliasError',
                  'deleteAliasError',
                  'clearAliasError',
                  'makeAliasError',
                  'listRootRecError',
                  'listProjRecError',
                  'listProjFlatError',
                  'clearProjError',
                  'clearRootError',
               ];
               $aliasAllErrorsClosed = true;
               foreach ($aliasErrorKeys as $key) {
                  if (str_contains((string) ($aliasData[$key] ?? ''), 'storage root preparation failed') === false) {
                     $aliasAllErrorsClosed = false;
                     break;
                  }
               }
               yield assert(
                  assertion: $aliasProbe['exit'] === 0
                     && $aliasAllErrorsClosed === true
                     && ($aliasData['readOk'] ?? true) === false
                     && ($aliasData['readBody'] ?? null) === ''
                     && ($aliasData['writeOk'] ?? true) === false
                     && ($aliasData['listAlias'] ?? null) === []
                     && ($aliasData['deleteAlias'] ?? true) === false
                     && ($aliasData['clearAlias'] ?? true) === false
                     && ($aliasData['makeAlias'] ?? true) === false
                     && ($aliasData['listRootRec'] ?? null) === []
                     && ($aliasData['listProjRec'] ?? null) === []
                     && ($aliasData['listProjFlat'] ?? null) === []
                     && ($aliasData['clearProj'] ?? true) === false
                     && ($aliasData['clearRoot'] ?? true) === false
                     && file_get_contents("{$aliasStorage}/projects/UnsafeApp/secret.txt") === 'ALIAS-SECRET'
                     && is_file("{$aliasStorage}/projects/UnsafeApp/pwned.txt") === false
                     && is_dir("{$aliasStorage}/projects/UnsafeApp/nested") === false
                     && file_get_contents("{$aliasStorage}/top.txt") === 'TOP',
                  description: 'unmounted Local fails closed on in-root symlink alias -> projects/UnsafeApp (0777) and on recursive list()/clear() while leaving files intact (' . json_encode($aliasProbe) . ')'
               );

               // @ 6b. Symlinked ancestor above BOOTGLY_STORAGE_DIR (`link-kit -> real-kit`) still catches
               //   `storage/alias -> storage/projects/UnsafeApp` (0777)
               mkdir("{$realKit}/storage/projects/UnsafeApp", 0755, true);
               chmod("{$realKit}/storage", 0755);
               chmod("{$realKit}/storage/projects", 0755);
               chmod("{$realKit}/storage/projects/UnsafeApp", 0777);
               file_put_contents("{$realKit}/storage/projects/UnsafeApp/secret.txt", 'LINKED-ANCESTOR-SECRET');
               symlink("{$realKit}/storage/projects/UnsafeApp", "{$realKit}/storage/alias");
               symlink($realKit, $linkKit);

               $linkedProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local(rtrim(BOOTGLY_STORAGE_DIR, '/'));

$sink = fopen('php://temp', 'r+');
$readOk = $Disk->read('alias/secret.txt', $sink);
$readError = $Disk->error;
rewind($sink);
$readBody = (string) stream_get_contents($sink);

echo json_encode([
   'readOk' => $readOk,
   'readError' => $readError,
   'readBody' => $readBody,
]);
PHP;
               $linkedProbe = $runProc($linkedProbeCode, [$linkedStorage]);
               $linkedData = is_array($linkedProbe['data'] ?? null) ? $linkedProbe['data'] : [];
               yield assert(
                  assertion: $linkedProbe['exit'] === 0
                     && ($linkedData['readOk'] ?? true) === false
                     && ($linkedData['readBody'] ?? null) === ''
                     && str_contains((string) ($linkedData['readError'] ?? ''), 'storage root preparation failed') === true
                     && file_get_contents("{$realKit}/storage/projects/UnsafeApp/secret.txt") === 'LINKED-ANCESTOR-SECRET',
                  description: 'symlinked ancestor above BOOTGLY_STORAGE_DIR fails closed on alias -> projects/UnsafeApp (0777) (' . json_encode($linkedProbe) . ')'
               );

               // @ 7. Direct `projects/bad:scope` and `projects/SymScope` destinations refuse write/copy/move and list/clear fail closed
               mkdir("{$directScopeStorage}/projects", 0755, true);
               mkdir("{$directScopeStorage}/internal", 0755, true);
               chmod($directScopeStorage, 0755);
               chmod("{$directScopeStorage}/projects", 0755);
               chmod("{$directScopeStorage}/internal", 0755);
               file_put_contents("{$directScopeStorage}/src.txt", 'SRC');
               file_put_contents("{$directScopeStorage}/internal/keep.txt", 'KEEP');
               symlink("{$directScopeStorage}/internal", "{$directScopeStorage}/projects/SymScope");

               $directProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local(rtrim(BOOTGLY_STORAGE_DIR, '/'));

$src1 = fopen('php://temp', 'r+');
fwrite($src1, 'bad');
rewind($src1);
$writeBad = $Disk->write('projects/bad:scope', $src1);
$writeBadError = $Disk->error;

$copyBad = $Disk->copy('src.txt', 'projects/bad:scope');
$copyBadError = $Disk->error;

$moveBad = $Disk->move('src.txt', 'projects/bad:scope');
$moveBadError = $Disk->error;

$src2 = fopen('php://temp', 'r+');
fwrite($src2, 'sym');
rewind($src2);
$writeSym = $Disk->write('projects/SymScope', $src2);
$writeSymError = $Disk->error;

$copySym = $Disk->copy('src.txt', 'projects/SymScope');
$copySymError = $Disk->error;

$moveSym = $Disk->move('src.txt', 'projects/SymScope');
$moveSymError = $Disk->error;

$listRootRec = $Disk->list('', true);
$listRootRecError = $Disk->error;
$listProjRec = $Disk->list('projects', true);
$listProjRecError = $Disk->error;
$clearProj = $Disk->clear('projects');
$clearProjError = $Disk->error;
$clearRoot = $Disk->clear('');
$clearRootError = $Disk->error;

echo json_encode([
   'writeBad' => $writeBad,
   'writeBadError' => $writeBadError,
   'copyBad' => $copyBad,
   'copyBadError' => $copyBadError,
   'moveBad' => $moveBad,
   'moveBadError' => $moveBadError,
   'writeSym' => $writeSym,
   'writeSymError' => $writeSymError,
   'copySym' => $copySym,
   'copySymError' => $copySymError,
   'moveSym' => $moveSym,
   'moveSymError' => $moveSymError,
   'listRootRec' => $listRootRec,
   'listRootRecError' => $listRootRecError,
   'listProjRec' => $listProjRec,
   'listProjRecError' => $listProjRecError,
   'clearProj' => $clearProj,
   'clearProjError' => $clearProjError,
   'clearRoot' => $clearRoot,
   'clearRootError' => $clearRootError,
]);
PHP;
               $directProbe = $runProc($directProbeCode, [$directScopeStorage]);
               $directData = is_array($directProbe['data'] ?? null) ? $directProbe['data'] : [];
               $directErrorKeys = [
                  'writeBadError',
                  'copyBadError',
                  'moveBadError',
                  'writeSymError',
                  'copySymError',
                  'moveSymError',
                  'listRootRecError',
                  'listProjRecError',
                  'clearProjError',
                  'clearRootError',
               ];
               $directAllErrorsClosed = true;
               foreach ($directErrorKeys as $key) {
                  if (str_contains((string) ($directData[$key] ?? ''), 'storage root preparation failed') === false) {
                     $directAllErrorsClosed = false;
                     break;
                  }
               }
               yield assert(
                  assertion: $directProbe['exit'] === 0
                     && $directAllErrorsClosed === true
                     && ($directData['writeBad'] ?? true) === false
                     && ($directData['copyBad'] ?? true) === false
                     && ($directData['moveBad'] ?? true) === false
                     && ($directData['writeSym'] ?? true) === false
                     && ($directData['copySym'] ?? true) === false
                     && ($directData['moveSym'] ?? true) === false
                     && ($directData['listRootRec'] ?? null) === []
                     && ($directData['listProjRec'] ?? null) === []
                     && ($directData['clearProj'] ?? true) === false
                     && ($directData['clearRoot'] ?? true) === false
                     && is_file("{$directScopeStorage}/projects/bad:scope") === false
                     && is_link("{$directScopeStorage}/projects/SymScope") === true
                     && file_get_contents("{$directScopeStorage}/src.txt") === 'SRC'
                     && file_get_contents("{$directScopeStorage}/internal/keep.txt") === 'KEEP',
                  description: 'direct write/copy/move to projects/bad:scope or projects/SymScope and list/clear over symlinked scope all fail closed (' . json_encode($directProbe) . ')'
               );

               // @ 8. Stale realpath_cache after external symlink swap (safe -> UnsafeApp 0777 AND safe -> outside)
               //   must fail closed on read/list/copy/move/delete/clear/check/measure/inspect/write in the SAME PHP process
               mkdir("{$cacheSwapStorage}/safe", 0755, true);
               mkdir("{$cacheSwapStorage}/projects/UnsafeApp", 0755, true);
               mkdir($cacheSwapOutside, 0755, true);
               chmod($cacheSwapStorage, 0755);
               chmod("{$cacheSwapStorage}/safe", 0755);
               chmod("{$cacheSwapStorage}/projects", 0755);
               chmod("{$cacheSwapStorage}/projects/UnsafeApp", 0777);
               chmod($cacheSwapOutside, 0755);
               file_put_contents("{$cacheSwapStorage}/safe/probe.txt", 'SAFE-PROBE');
               file_put_contents("{$cacheSwapStorage}/safe/a.txt", 'SAFE-A');
               file_put_contents("{$cacheSwapStorage}/projects/UnsafeApp/probe.txt", 'UNSAFE-PROBE');
               file_put_contents("{$cacheSwapStorage}/projects/UnsafeApp/a.txt", 'UNSAFE-A');
               file_put_contents("{$cacheSwapOutside}/probe.txt", 'OUTSIDE-PROBE');
               file_put_contents("{$cacheSwapOutside}/a.txt", 'OUTSIDE-A');
               symlink("{$cacheSwapStorage}/safe", "{$cacheSwapStorage}/alias");

               $cacheSwapProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
$safe = "{$storage}/safe";
$unsafe = "{$storage}/projects/UnsafeApp";
$outside = $argv[3];
$alias = "{$storage}/alias";
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($storage);

$swap = static function (string $target) use ($alias): bool {
   $Proc = proc_open(
      [PHP_BINARY, '-n', '-r', 'unlink($argv[1]); symlink($argv[2], $argv[1]);', '--', $alias, $target],
      [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
      $pipes
   );

   return $Proc !== false && proc_close($Proc) === 0;
};

$rearm = static function (string $target) use ($Disk, $safe, $swap): bool {
   if ($swap($safe) === false) {
      return false;
   }
   clearstatcache(true);
   if (
      $Disk->check('alias/probe.txt') !== true
      || $Disk->check('alias/a.txt') !== true
      || $Disk->list('alias', true) === []
   ) {
      return false;
   }

   // ! External swap leaves this process's realpath_cache pointing at storage/safe
   return $swap($target);
};

$probeTarget = static function (string $target) use ($Disk, $rearm): array {
   $armed = true;

   $armed = $armed && $rearm($target);
   $sink = fopen('php://temp', 'r+');
   $readOk = $Disk->read('alias/a.txt', $sink);
   $readError = $Disk->error;
   rewind($sink);
   $readBody = (string) stream_get_contents($sink);

   $armed = $armed && $rearm($target);
   $listOut = $Disk->list('alias', true);
   $listError = $Disk->error;

   $armed = $armed && $rearm($target);
   $copyOk = $Disk->copy('alias/a.txt', 'stolen.txt');
   $copyError = $Disk->error;

   $armed = $armed && $rearm($target);
   $moveOk = $Disk->move('alias/a.txt', 'stolen.txt');
   $moveError = $Disk->error;

   $armed = $armed && $rearm($target);
   $deleteOk = $Disk->delete('alias/a.txt');
   $deleteError = $Disk->error;

   $armed = $armed && $rearm($target);
   $clearOk = $Disk->clear('alias');
   $clearError = $Disk->error;

   $armed = $armed && $rearm($target);
   $checkOk = $Disk->check('alias/a.txt');
   $checkError = $Disk->error;

   $armed = $armed && $rearm($target);
   $measureOut = $Disk->measure('alias/a.txt');
   $measureError = $Disk->error;

   $armed = $armed && $rearm($target);
   $inspectOut = $Disk->inspect('alias/a.txt');
   $inspectError = $Disk->error;

   $armed = $armed && $rearm($target);
   $src = fopen('php://temp', 'r+');
   fwrite($src, 'pwn');
   rewind($src);
   $writeOk = $Disk->write('alias/pwn.txt', $src);
   $writeError = $Disk->error;

   return [
      'armed' => $armed,
      'readOk' => $readOk,
      'readError' => $readError,
      'readBody' => $readBody,
      'listOut' => $listOut,
      'listError' => $listError,
      'copyOk' => $copyOk,
      'copyError' => $copyError,
      'moveOk' => $moveOk,
      'moveError' => $moveError,
      'deleteOk' => $deleteOk,
      'deleteError' => $deleteError,
      'clearOk' => $clearOk,
      'clearError' => $clearError,
      'checkOk' => $checkOk,
      'checkError' => $checkError,
      'measureOut' => $measureOut,
      'measureError' => $measureError,
      'inspectOut' => $inspectOut,
      'inspectError' => $inspectError,
      'writeOk' => $writeOk,
      'writeError' => $writeError,
   ];
};

echo json_encode([
   'unsafe' => $probeTarget($unsafe),
   'outside' => $probeTarget($outside),
]);
PHP;
               $cacheSwapProbe = $runProc($cacheSwapProbeCode, [$cacheSwapStorage, $cacheSwapOutside]);
               $cacheSwapData = is_array($cacheSwapProbe['data'] ?? null) ? $cacheSwapProbe['data'] : [];
               $cacheSwapClosed = static function (array $leg, string $expectedError, bool $checkSetsError): bool {
                  if (($leg['armed'] ?? false) !== true) {
                     return false;
                  }
                  $errorKeys = [
                     'readError',
                     'listError',
                     'copyError',
                     'moveError',
                     'deleteError',
                     'clearError',
                     'measureError',
                     'inspectError',
                     'writeError',
                  ];
                  if ($checkSetsError === true) {
                     $errorKeys[] = 'checkError';
                  }
                  foreach ($errorKeys as $key) {
                     if (str_contains((string) ($leg[$key] ?? ''), $expectedError) === false) {
                        return false;
                     }
                  }

                  return ($leg['readOk'] ?? true) === false
                     && ($leg['readBody'] ?? null) === ''
                     && ($leg['listOut'] ?? null) === []
                     && ($leg['copyOk'] ?? true) === false
                     && ($leg['moveOk'] ?? true) === false
                     && ($leg['deleteOk'] ?? true) === false
                     && ($leg['clearOk'] ?? true) === false
                     && ($leg['checkOk'] ?? true) === false
                     && ($leg['measureOut'] ?? true) === false
                     && ($leg['inspectOut'] ?? true) === false
                     && ($leg['writeOk'] ?? true) === false;
               };
               yield assert(
                  assertion: $cacheSwapProbe['exit'] === 0
                     && $cacheSwapClosed((array) ($cacheSwapData['unsafe'] ?? []), 'storage root preparation failed', true) === true
                     && $cacheSwapClosed((array) ($cacheSwapData['outside'] ?? []), 'path escapes the disk root', false) === true
                     && is_file("{$cacheSwapStorage}/stolen.txt") === false
                     && is_file("{$cacheSwapStorage}/projects/UnsafeApp/pwn.txt") === false
                     && is_file("{$cacheSwapOutside}/pwn.txt") === false
                     && file_get_contents("{$cacheSwapStorage}/projects/UnsafeApp/a.txt") === 'UNSAFE-A'
                     && file_get_contents("{$cacheSwapStorage}/projects/UnsafeApp/probe.txt") === 'UNSAFE-PROBE'
                     && file_get_contents("{$cacheSwapOutside}/a.txt") === 'OUTSIDE-A'
                     && file_get_contents("{$cacheSwapOutside}/probe.txt") === 'OUTSIDE-PROBE',
                  description: 'stale realpath_cache after external alias swap to UnsafeApp (0777) or outside fails closed on all Local operations inside the same process (' . json_encode($cacheSwapProbe) . ')'
               );

               // @ 9. Reserved project container file destinations refuse write/copy/move directly and through alias -> projects
               mkdir($reservedStorage, 0755, true);
               chmod($reservedStorage, 0755);
               file_put_contents("{$reservedStorage}/src.txt", 'SRC');

               $reservedProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($storage);

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

// Phase 1: before storage/projects exists
$writeProjects = $Disk->write('projects', $makeStream('planted'));
$writeProjectsError = $Disk->error;
$writeFutureMissing = $Disk->write('projects/FutureApp', $makeStream('planted'));
$writeFutureMissingError = $Disk->error;
$copyMissing = $Disk->copy('src.txt', 'projects/CopyApp');
$copyMissingError = $Disk->error;
$moveMissing = $Disk->move('src.txt', 'projects/MoveApp');
$moveMissingError = $Disk->error;
$projectsExistsBeforeMake = file_exists("{$storage}/projects") || is_link("{$storage}/projects");

// Phase 2: directory creation via make('projects') remains allowed, while file destinations and alias -> projects stay refused
$makeProjects = $Disk->make('projects');
$makeProjectsError = $Disk->error;
symlink("{$storage}/projects", "{$storage}/alias");

$writeFutureExisting = $Disk->write('projects/FutureApp', $makeStream('planted'));
$writeFutureExistingError = $Disk->error;
$copyExisting = $Disk->copy('src.txt', 'projects/CopyApp');
$copyExistingError = $Disk->error;
$moveExisting = $Disk->move('src.txt', 'projects/MoveApp');
$moveExistingError = $Disk->error;
$writeAliasFuture = $Disk->write('alias/FutureApp', $makeStream('planted'));
$writeAliasFutureError = $Disk->error;
$copyAlias = $Disk->copy('src.txt', 'alias/CopyApp');
$copyAliasError = $Disk->error;
$moveAlias = $Disk->move('src.txt', 'alias/MoveApp');
$moveAliasError = $Disk->error;

echo json_encode([
   'writeProjects' => $writeProjects,
   'writeProjectsError' => $writeProjectsError,
   'writeFutureMissing' => $writeFutureMissing,
   'writeFutureMissingError' => $writeFutureMissingError,
   'copyMissing' => $copyMissing,
   'copyMissingError' => $copyMissingError,
   'moveMissing' => $moveMissing,
   'moveMissingError' => $moveMissingError,
   'projectsExistsBeforeMake' => $projectsExistsBeforeMake,
   'makeProjects' => $makeProjects,
   'makeProjectsError' => $makeProjectsError,
   'writeFutureExisting' => $writeFutureExisting,
   'writeFutureExistingError' => $writeFutureExistingError,
   'copyExisting' => $copyExisting,
   'copyExistingError' => $copyExistingError,
   'moveExisting' => $moveExisting,
   'moveExistingError' => $moveExistingError,
   'writeAliasFuture' => $writeAliasFuture,
   'writeAliasFutureError' => $writeAliasFutureError,
   'copyAlias' => $copyAlias,
   'copyAliasError' => $copyAliasError,
   'moveAlias' => $moveAlias,
   'moveAliasError' => $moveAliasError,
]);
PHP;
               $reservedProbe = $runProc($reservedProbeCode, [$reservedStorage]);
               $reservedData = is_array($reservedProbe['data'] ?? null) ? $reservedProbe['data'] : [];
               $reservedErrorKeys = [
                  'writeProjectsError',
                  'writeFutureMissingError',
                  'copyMissingError',
                  'moveMissingError',
                  'writeFutureExistingError',
                  'copyExistingError',
                  'moveExistingError',
                  'writeAliasFutureError',
                  'copyAliasError',
                  'moveAliasError',
               ];
               $reservedAllErrorsClosed = true;
               foreach ($reservedErrorKeys as $key) {
                  if (str_contains((string) ($reservedData[$key] ?? ''), 'storage root preparation failed') === false) {
                     $reservedAllErrorsClosed = false;
                     break;
                  }
               }
               yield assert(
                  assertion: $reservedProbe['exit'] === 0
                     && $reservedAllErrorsClosed === true
                     && ($reservedData['writeProjects'] ?? true) === false
                     && ($reservedData['writeFutureMissing'] ?? true) === false
                     && ($reservedData['copyMissing'] ?? true) === false
                     && ($reservedData['moveMissing'] ?? true) === false
                     && ($reservedData['projectsExistsBeforeMake'] ?? true) === false
                     && ($reservedData['makeProjects'] ?? false) === true
                     && ($reservedData['makeProjectsError'] ?? null) === ''
                     && ($reservedData['writeFutureExisting'] ?? true) === false
                     && ($reservedData['copyExisting'] ?? true) === false
                     && ($reservedData['moveExisting'] ?? true) === false
                     && ($reservedData['writeAliasFuture'] ?? true) === false
                     && ($reservedData['copyAlias'] ?? true) === false
                     && ($reservedData['moveAlias'] ?? true) === false
                     && is_dir("{$reservedStorage}/projects") === true
                     && scan("{$reservedStorage}/projects") === []
                     && file_get_contents("{$reservedStorage}/src.txt") === 'SRC',
                  description: 'file destinations targeting storage/projects or storage/projects/<scope> (directly or via alias -> projects) fail closed without planting files (' . json_encode($reservedProbe) . ')'
               );

               // @ 10. In-root symlink unlinking in clear(), direct purge() hardening, and unreadable 0000 subdirectories
               mkdir("{$purgeStorage}/safe", 0755, true);
               mkdir("{$purgeStorage}/d2", 0755, true);
               mkdir("{$purgeStorage}/projects/UnsafeApp", 0755, true);
               mkdir($purgeOutside, 0755, true);
               chmod($purgeStorage, 0755);
               chmod("{$purgeStorage}/safe", 0755);
               chmod("{$purgeStorage}/d2", 0755);
               chmod("{$purgeStorage}/projects", 0755);
               chmod("{$purgeStorage}/projects/UnsafeApp", 0777);
               chmod($purgeOutside, 0755);
               file_put_contents("{$purgeStorage}/safe/keep.txt", 'SAFE-KEEP');
               file_put_contents("{$purgeStorage}/projects/UnsafeApp/keep.txt", 'UNSAFE-KEEP');
               file_put_contents("{$purgeOutside}/victim.txt", 'VICTIM');
               symlink("{$purgeStorage}/safe", "{$purgeStorage}/d2/link");
               symlink($purgeOutside, "{$purgeStorage}/sub-outside");

               $purgeProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
$outside = $argv[3];
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($storage);
$Purge = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'purge');

$clearD2Ok = $Disk->clear('d2');
$clearD2Error = $Disk->error;

$purgeSymOutOk = $Purge->invoke($Disk, "{$storage}/sub-outside", "clear {$storage}/sub-outside");
$purgeSymOutError = $Disk->error;

$purgeOutsideOk = $Purge->invoke($Disk, $outside, "clear {$outside}");
$purgeOutsideError = $Disk->error;

$purgeUnsafeOk = $Purge->invoke($Disk, "{$storage}/projects/UnsafeApp", "clear {$storage}/projects/UnsafeApp");
$purgeUnsafeError = $Disk->error;

echo json_encode([
   'clearD2Ok' => $clearD2Ok,
   'clearD2Error' => $clearD2Error,
   'purgeSymOutOk' => $purgeSymOutOk,
   'purgeSymOutError' => $purgeSymOutError,
   'purgeOutsideOk' => $purgeOutsideOk,
   'purgeOutsideError' => $purgeOutsideError,
   'purgeUnsafeOk' => $purgeUnsafeOk,
   'purgeUnsafeError' => $purgeUnsafeError,
]);
PHP;
               $purgeProbe = $runProc($purgeProbeCode, [$purgeStorage, $purgeOutside]);
               $purgeData = is_array($purgeProbe['data'] ?? null) ? $purgeProbe['data'] : [];
               yield assert(
                  assertion: $purgeProbe['exit'] === 0
                     && ($purgeData['clearD2Ok'] ?? false) === true
                     && ($purgeData['clearD2Error'] ?? null) === ''
                     && is_link("{$purgeStorage}/d2/link") === false
                     && file_get_contents("{$purgeStorage}/safe/keep.txt") === 'SAFE-KEEP'
                     && ($purgeData['purgeSymOutOk'] ?? true) === false
                     && str_contains((string) ($purgeData['purgeSymOutError'] ?? ''), 'storage root preparation failed') === true
                     && is_link("{$purgeStorage}/sub-outside") === true
                     && ($purgeData['purgeOutsideOk'] ?? true) === false
                     && str_contains((string) ($purgeData['purgeOutsideError'] ?? ''), 'path escapes storage root') === true
                     && file_get_contents("{$purgeOutside}/victim.txt") === 'VICTIM'
                     && ($purgeData['purgeUnsafeOk'] ?? true) === false
                     && str_contains((string) ($purgeData['purgeUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && file_get_contents("{$purgeStorage}/projects/UnsafeApp/keep.txt") === 'UNSAFE-KEEP',
                  description: 'clear() unlinks valid in-root symlinks without clearing their targets and direct purge() rejects symlinked, escaping, and unsafe 0777 project directories (' . json_encode($purgeProbe) . ')'
               );

               $nonRoot = function_exists('posix_geteuid') === false || posix_geteuid() !== 0;
               if ($nonRoot === true) {
                  mkdir("{$unreadableStorage}/d1/sub", 0755, true);
                  chmod($unreadableStorage, 0755);
                  file_put_contents("{$unreadableStorage}/d1/keep.txt", 'KEEP');
                  chmod("{$unreadableStorage}/d1/sub", 0000);

                  $unreadableProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($storage);
$Purge = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'purge');

$clearThrew = '';
$clearOk = null;
$clearError = '';
try {
   $clearOk = $Disk->clear('d1');
   $clearError = $Disk->error;
}
catch (Throwable $Error) {
   $clearThrew = $Error::class . ': ' . $Error->getMessage();
}

$listThrew = '';
$listOut = null;
$listError = '';
try {
   $listOut = $Disk->list('d1', true);
   $listError = $Disk->error;
}
catch (Throwable $Error) {
   $listThrew = $Error::class . ': ' . $Error->getMessage();
}

$purgeZeroThrew = '';
$purgeZeroOk = null;
$purgeZeroError = '';
try {
   $purgeZeroOk = $Purge->invoke($Disk, "{$storage}/d1/sub", "clear {$storage}/d1/sub");
   $purgeZeroError = $Disk->error;
}
catch (Throwable $Error) {
   $purgeZeroThrew = $Error::class . ': ' . $Error->getMessage();
}

echo json_encode([
   'clearOk' => $clearOk,
   'clearError' => $clearError,
   'clearThrew' => $clearThrew,
   'listOut' => $listOut,
   'listError' => $listError,
   'listThrew' => $listThrew,
   'purgeZeroOk' => $purgeZeroOk,
   'purgeZeroError' => $purgeZeroError,
   'purgeZeroThrew' => $purgeZeroThrew,
]);
PHP;
                  $unreadableProbe = $runProc($unreadableProbeCode, [$unreadableStorage]);
                  $unreadableData = is_array($unreadableProbe['data'] ?? null) ? $unreadableProbe['data'] : [];
                  yield assert(
                     assertion: $unreadableProbe['exit'] === 0
                        && ($unreadableData['clearThrew'] ?? null) === ''
                        && ($unreadableData['clearOk'] ?? true) === false
                        && str_contains((string) ($unreadableData['clearError'] ?? ''), 'directory is unreadable') === true
                        && ($unreadableData['listThrew'] ?? null) === ''
                        && ($unreadableData['listOut'] ?? null) === []
                        && str_contains((string) ($unreadableData['listError'] ?? ''), 'directory is unreadable') === true
                        && ($unreadableData['purgeZeroThrew'] ?? null) === ''
                        && ($unreadableData['purgeZeroOk'] ?? true) === false
                        && str_contains((string) ($unreadableData['purgeZeroError'] ?? ''), 'directory is unreadable') === true
                        && file_get_contents("{$unreadableStorage}/d1/keep.txt") === 'KEEP',
                     description: 'unreadable 0000 subdirectory makes clear(), recursive list(), and direct purge() fail closed without throwing and leaves sibling files intact (' . json_encode($unreadableProbe) . ')'
                  );

                  // @ 11. Non-searchable 0400 and 0600 subdirectories fail closed on clear(), recursive list(), and direct purge()
                  mkdir("{$noExec0400Storage}/d0400/sub", 0755, true);
                  chmod($noExec0400Storage, 0755);
                  file_put_contents("{$noExec0400Storage}/d0400/keep.txt", 'KEEP-0400');
                  file_put_contents("{$noExec0400Storage}/d0400/sub/deep.txt", 'DEEP-0400');
                  chmod("{$noExec0400Storage}/d0400", 0400);

                  mkdir("{$noExec0600Storage}/d0600/sub", 0755, true);
                  chmod($noExec0600Storage, 0755);
                  file_put_contents("{$noExec0600Storage}/d0600/keep.txt", 'KEEP-0600');
                  file_put_contents("{$noExec0600Storage}/d0600/sub/deep.txt", 'DEEP-0600');
                  chmod("{$noExec0600Storage}/d0600", 0600);

                  $noExecProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
$dirName = $argv[3];
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($storage);
$Purge = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'purge');

$clearThrew = '';
$clearOk = null;
$clearError = '';
try {
   $clearOk = $Disk->clear($dirName);
   $clearError = $Disk->error;
}
catch (Throwable $Error) {
   $clearThrew = $Error::class . ': ' . $Error->getMessage();
}

$listThrew = '';
$listOut = null;
$listError = '';
try {
   $listOut = $Disk->list('', true);
   $listError = $Disk->error;
}
catch (Throwable $Error) {
   $listThrew = $Error::class . ': ' . $Error->getMessage();
}

$purgeThrew = '';
$purgeOk = null;
$purgeError = '';
try {
   $purgeOk = $Purge->invoke($Disk, "{$storage}/{$dirName}", "clear {$storage}/{$dirName}");
   $purgeError = $Disk->error;
}
catch (Throwable $Error) {
   $purgeThrew = $Error::class . ': ' . $Error->getMessage();
}

echo json_encode([
   'clearOk' => $clearOk,
   'clearError' => $clearError,
   'clearThrew' => $clearThrew,
   'listOut' => $listOut,
   'listError' => $listError,
   'listThrew' => $listThrew,
   'purgeOk' => $purgeOk,
   'purgeError' => $purgeError,
   'purgeThrew' => $purgeThrew,
]);
PHP;
                  $noExec0400Probe = $runProc($noExecProbeCode, [$noExec0400Storage, 'd0400']);
                  $noExec0600Probe = $runProc($noExecProbeCode, [$noExec0600Storage, 'd0600']);
                  chmod("{$noExec0400Storage}/d0400", 0700);
                  chmod("{$noExec0600Storage}/d0600", 0700);

                  $noExec0400Data = is_array($noExec0400Probe['data'] ?? null) ? $noExec0400Probe['data'] : [];
                  $noExec0600Data = is_array($noExec0600Probe['data'] ?? null) ? $noExec0600Probe['data'] : [];
                  $noExecClosed = static function (array $probe, array $data): bool {
                     return ($probe['exit'] ?? -1) === 0
                        && ($data['clearThrew'] ?? null) === ''
                        && ($data['clearOk'] ?? true) === false
                        && str_contains((string) ($data['clearError'] ?? ''), 'directory is unreadable') === true
                        && ($data['listThrew'] ?? null) === ''
                        && ($data['listOut'] ?? null) === []
                        && str_contains((string) ($data['listError'] ?? ''), 'directory is unreadable') === true
                        && ($data['purgeThrew'] ?? null) === ''
                        && ($data['purgeOk'] ?? true) === false
                        && str_contains((string) ($data['purgeError'] ?? ''), 'directory is unreadable') === true;
                  };
                  yield assert(
                     assertion: $noExecClosed($noExec0400Probe, $noExec0400Data) === true
                        && $noExecClosed($noExec0600Probe, $noExec0600Data) === true
                        && file_get_contents("{$noExec0400Storage}/d0400/keep.txt") === 'KEEP-0400'
                        && file_get_contents("{$noExec0400Storage}/d0400/sub/deep.txt") === 'DEEP-0400'
                        && file_get_contents("{$noExec0600Storage}/d0600/keep.txt") === 'KEEP-0600'
                        && file_get_contents("{$noExec0600Storage}/d0600/sub/deep.txt") === 'DEEP-0600',
                     description: 'non-searchable 0400 and 0600 subdirectories fail closed on clear(), recursive list(), and direct purge() without throwing and preserve files (' . json_encode([$noExec0400Probe, $noExec0600Probe]) . ')'
                  );

                  // @ 12. Soft child unlink failure (0500) returns false with empty error while still cleaning remaining siblings
                  mkdir("{$siblingStorage}/sib/a_readonly", 0755, true);
                  mkdir("{$siblingStorage}/sib/b_removable", 0755, true);
                  chmod($siblingStorage, 0755);
                  file_put_contents("{$siblingStorage}/sib/a_readonly/locked.txt", 'LOCKED');
                  file_put_contents("{$siblingStorage}/sib/b_removable/gone.txt", 'GONE');
                  file_put_contents("{$siblingStorage}/sib/z_top.txt", 'Z-TOP');
                  chmod("{$siblingStorage}/sib/a_readonly", 0500);

                  $siblingProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local(rtrim(BOOTGLY_STORAGE_DIR, '/'));

$clearOk = $Disk->clear('sib');
$clearError = $Disk->error;

echo json_encode([
   'clearOk' => $clearOk,
   'clearError' => $clearError,
]);
PHP;
                  $siblingProbe = $runProc($siblingProbeCode, [$siblingStorage]);
                  $siblingData = is_array($siblingProbe['data'] ?? null) ? $siblingProbe['data'] : [];
                  yield assert(
                     assertion: $siblingProbe['exit'] === 0
                        && ($siblingData['clearOk'] ?? true) === false
                        && ($siblingData['clearError'] ?? null) === ''
                        && file_get_contents("{$siblingStorage}/sib/a_readonly/locked.txt") === 'LOCKED'
                        && is_file("{$siblingStorage}/sib/b_removable/gone.txt") === false
                        && is_dir("{$siblingStorage}/sib/b_removable") === false
                        && is_file("{$siblingStorage}/sib/z_top.txt") === false,
                     description: 'clear() continues removing remaining siblings after a soft unlink failure in a 0500 child directory (' . json_encode($siblingProbe) . ')'
                  );
               }

               // @ 13. Symlinked ancestor above absent BOOTGLY_STORAGE_DIR still blocks reserved project container writes
               mkdir($absentAliasReal, 0755, true);
               chmod($absentAliasReal, 0755);
               symlink($absentAliasReal, $absentAliasLink);

               $absentAliasProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[3]);

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$writeProjects = $Disk->write('projects', $makeStream('planted'));
$writeProjectsError = $Disk->error;
$writeFuture = $Disk->write('projects/FutureApp', $makeStream('planted'));
$writeFutureError = $Disk->error;

echo json_encode([
   'writeProjects' => $writeProjects,
   'writeProjectsError' => $writeProjectsError,
   'writeFuture' => $writeFuture,
   'writeFutureError' => $writeFutureError,
]);
PHP;
               $absentAliasProbe = $runProc(
                  $absentAliasProbeCode,
                  ["{$absentAliasLink}/storage", "{$absentAliasReal}/storage"]
               );
               $absentAliasData = is_array($absentAliasProbe['data'] ?? null) ? $absentAliasProbe['data'] : [];
               yield assert(
                  assertion: $absentAliasProbe['exit'] === 0
                     && ($absentAliasData['writeProjects'] ?? true) === false
                     && str_contains((string) ($absentAliasData['writeProjectsError'] ?? ''), 'storage root preparation failed') === true
                     && ($absentAliasData['writeFuture'] ?? true) === false
                     && str_contains((string) ($absentAliasData['writeFutureError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$absentAliasReal}/storage") === false
                     && is_link("{$absentAliasReal}/storage") === false,
                  description: 'absent BOOTGLY_STORAGE_DIR behind a symlinked ancestor still resolves its canonical alias and blocks reserved project file destinations (' . json_encode($absentAliasProbe) . ')'
               );

               // @ 14. Empty BOOTGLY_STORAGE_DIR emits zero PHP warnings during write()
               mkdir($emptyConstDisk, 0755, true);
               chmod($emptyConstDisk, 0755);

               $emptyConstProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', '');
define('BOOTGLY_STORAGE_DIR', '');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$warnings = [];
set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
   $warnings[] = "{$message} ({$file}:{$line})";
   throw new ErrorException($message, 0, $severity, $file, $line);
});

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[2]);
$stream = fopen('php://temp', 'r+');
fwrite($stream, 'empty-const-payload');
rewind($stream);

$threw = '';
$writeOk = false;
$writeError = '';
try {
   $writeOk = $Disk->write('a.txt', $stream);
   $writeError = $Disk->error;
}
catch (Throwable $Error) {
   $threw = $Error::class . ': ' . $Error->getMessage();
}
finally {
   restore_error_handler();
}

echo json_encode([
   'writeOk' => $writeOk,
   'writeError' => $writeError,
   'threw' => $threw,
   'warnings' => $warnings,
]);
PHP;
               $emptyConstProbe = $runProc($emptyConstProbeCode, [$emptyConstDisk]);
               $emptyConstData = is_array($emptyConstProbe['data'] ?? null) ? $emptyConstProbe['data'] : [];
               yield assert(
                  assertion: $emptyConstProbe['exit'] === 0
                     && ($emptyConstProbe['stderr'] ?? null) === ''
                     && ($emptyConstData['threw'] ?? null) === ''
                     && ($emptyConstData['warnings'] ?? null) === []
                     && ($emptyConstData['writeOk'] ?? false) === true
                     && ($emptyConstData['writeError'] ?? null) === ''
                     && file_get_contents("{$emptyConstDisk}/a.txt") === 'empty-const-payload',
                  description: 'empty BOOTGLY_STORAGE_DIR allows Local::write() to succeed with zero PHP warnings (' . json_encode($emptyConstProbe) . ')'
               );

               // @ 15. Stale ancestor realpath_cache swap during recursive purge(..., flush: false)
               //   and audit(..., flush: false) flushes the full cache and refuses to escape root
               mkdir("{$ancestorSwapRoot}/a/b", 0755, true);
               mkdir("{$ancestorSwapRoot}/c/b", 0755, true);
               mkdir("{$ancestorSwapOutside}/b", 0755, true);
               chmod($ancestorSwapRoot, 0755);
               chmod($ancestorSwapOutside, 0755);
               for ($i = 0; $i < 5; $i++) {
                  file_put_contents("{$ancestorSwapOutside}/b/victim{$i}.txt", "VICTIM-{$i}");
               }

               $ancestorSwapProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$diskRoot = $argv[2];
$outside = $argv[3];
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($diskRoot);
$Purge = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'purge');
$Audit = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'audit');

$swapExternal = static function (string $path, string $backup, string $target): bool {
   $Proc = proc_open(
      [PHP_BINARY, '-n', '-r', 'rename($argv[1], $argv[2]); symlink($argv[3], $argv[1]);', '--', $path, $backup, $target],
      [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
      $pipes
   );

   return $Proc !== false && proc_close($Proc) === 0;
};

// Warm realpath_cache on $diskRoot and $diskRoot/a, then externally swap $diskRoot/a -> $outside
$warmRootA = realpath($diskRoot);
$warmA = realpath("{$diskRoot}/a");
$purgeSwapped = $swapExternal("{$diskRoot}/a", "{$diskRoot}/a_orig", $outside);
$purgeCacheWasStale = $warmRootA !== false && $warmA !== false && realpath("{$diskRoot}/a") === $warmA;
$purgeOk = $Purge->invoke($Disk, "{$diskRoot}/a/b", "clear {$diskRoot}/a/b", false);
$purgeError = $Disk->error;

// Re-warm realpath_cache on $diskRoot and $diskRoot/c, then externally swap $diskRoot/c -> $outside
$warmRootC = realpath($diskRoot);
$warmC = realpath("{$diskRoot}/c");
$auditSwapped = $swapExternal("{$diskRoot}/c", "{$diskRoot}/c_orig", $outside);
$auditCacheWasStale = $warmRootC !== false && $warmC !== false && realpath("{$diskRoot}/c") === $warmC;
$auditOk = $Audit->invoke($Disk, "{$diskRoot}/c/b", true, "clear {$diskRoot}/c/b", false);
$auditError = $Disk->error;

echo json_encode([
   'purgeSwapped' => $purgeSwapped,
   'purgeCacheWasStale' => $purgeCacheWasStale,
   'purgeOk' => $purgeOk,
   'purgeError' => $purgeError,
   'auditSwapped' => $auditSwapped,
   'auditCacheWasStale' => $auditCacheWasStale,
   'auditOk' => $auditOk,
   'auditError' => $auditError,
]);
PHP;
               $ancestorSwapProbe = $runProc($ancestorSwapProbeCode, [$ancestorSwapRoot, $ancestorSwapOutside]);
               $ancestorSwapData = is_array($ancestorSwapProbe['data'] ?? null) ? $ancestorSwapProbe['data'] : [];
               $victimsIntact = true;
               for ($i = 0; $i < 5; $i++) {
                  $victimPath = "{$ancestorSwapOutside}/b/victim{$i}.txt";
                  if (is_file($victimPath) === false || file_get_contents($victimPath) !== "VICTIM-{$i}") {
                     $victimsIntact = false;
                     break;
                  }
               }
               yield assert(
                  assertion: $ancestorSwapProbe['exit'] === 0
                     && ($ancestorSwapData['purgeSwapped'] ?? false) === true
                     && ($ancestorSwapData['purgeCacheWasStale'] ?? false) === true
                     && ($ancestorSwapData['purgeOk'] ?? true) === false
                     && str_contains((string) ($ancestorSwapData['purgeError'] ?? ''), 'path escapes storage root') === true
                     && $victimsIntact === true
                     && ($ancestorSwapData['auditSwapped'] ?? false) === true
                     && ($ancestorSwapData['auditCacheWasStale'] ?? false) === true
                     && ($ancestorSwapData['auditOk'] ?? true) === false
                     && str_contains((string) ($ancestorSwapData['auditError'] ?? ''), 'path escapes storage root') === true,
                  description: 'recursive purge(..., flush: false) and audit(..., flush: false) flush stale ancestor realpath_cache after external swap and leave outside victim files intact (' . json_encode($ancestorSwapProbe) . ')'
               );

               // @ 16. Configured symlinked disk root outside storage/projects allows clear(),
               //   while symlinked storage/projects/<scope> still fails closed
               mkdir($symDiskReal, 0755, true);
               chmod($symDiskReal, 0755);
               symlink($symDiskReal, $symDiskLink);
               mkdir("{$symDiskStorage}/projects", 0755, true);
               chmod($symDiskStorage, 0755);
               chmod("{$symDiskStorage}/projects", 0755);
               mkdir($symScopeTarget, 0755, true);
               chmod($symScopeTarget, 0755);
               file_put_contents("{$symScopeTarget}/keep.txt", 'SCOPE-KEEP');
               symlink($symScopeTarget, "{$symDiskStorage}/projects/SymScope");

               $symDiskProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
$linkDisk = $argv[3];

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($linkDisk);
$writeTopOk = $Disk->write('hello.txt', $makeStream('hello'));
$writeNestedOk = $Disk->write('nested/deep.txt', $makeStream('deep'));
$clearOk = $Disk->clear();
$clearError = $Disk->error;
$listAfter = $Disk->list('', true);

$ScopeDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local("{$storage}/projects/SymScope");
$scopeClearOk = $ScopeDisk->clear();
$scopeClearError = $ScopeDisk->error;

$Purge = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'purge');
$scopePurgeOk = $Purge->invoke($ScopeDisk, $ScopeDisk->root, "clear {$ScopeDisk->root}");
$scopePurgeError = $ScopeDisk->error;

echo json_encode([
   'writeTopOk' => $writeTopOk,
   'writeNestedOk' => $writeNestedOk,
   'clearOk' => $clearOk,
   'clearError' => $clearError,
   'listAfter' => $listAfter,
   'scopeClearOk' => $scopeClearOk,
   'scopeClearError' => $scopeClearError,
   'scopePurgeOk' => $scopePurgeOk,
   'scopePurgeError' => $scopePurgeError,
]);
PHP;
               $symDiskProbe = $runProc($symDiskProbeCode, [$symDiskStorage, $symDiskLink]);
               $symDiskData = is_array($symDiskProbe['data'] ?? null) ? $symDiskProbe['data'] : [];
               yield assert(
                  assertion: $symDiskProbe['exit'] === 0
                     && ($symDiskData['writeTopOk'] ?? false) === true
                     && ($symDiskData['writeNestedOk'] ?? false) === true
                     && ($symDiskData['clearOk'] ?? false) === true
                     && ($symDiskData['clearError'] ?? null) === ''
                     && ($symDiskData['listAfter'] ?? null) === []
                     && is_link($symDiskLink) === true
                     && scan($symDiskReal) === []
                     && ($symDiskData['scopeClearOk'] ?? true) === false
                     && str_contains((string) ($symDiskData['scopeClearError'] ?? ''), 'storage root preparation failed') === true
                     && ($symDiskData['scopePurgeOk'] ?? true) === false
                     && str_contains((string) ($symDiskData['scopePurgeError'] ?? ''), 'storage root preparation failed') === true
                     && file_get_contents("{$symScopeTarget}/keep.txt") === 'SCOPE-KEEP',
                  description: 'clear() succeeds on a configured symlinked disk root outside storage/projects while symlinked storage/projects/<scope> still fails closed (' . json_encode($symDiskProbe) . ')'
               );

               // @ 17. Canonical Local("$d/real/storage") under symlinked BOOTGLY_STORAGE_DIR="$d/link/storage/"
               //   still runs Context::prepare() on 2+ segment project paths
               mkdir("{$canonAliasReal}/storage/projects/UnsafeApp", 0755, true);
               chmod("{$canonAliasReal}/storage", 0755);
               chmod("{$canonAliasReal}/storage/projects", 0755);
               chmod("{$canonAliasReal}/storage/projects/UnsafeApp", 0777);
               file_put_contents("{$canonAliasReal}/storage/projects/UnsafeApp/secret.txt", 'CANON-SECRET');
               symlink($canonAliasReal, $canonAliasLink);

               $canonAliasProbeCode = <<<'PHP'
define('BOOTGLY_STORAGE_BASE', $argv[2]);
define('BOOTGLY_STORAGE_DIR', $argv[2] . '/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[3]);

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$writeUnsafeOk = $Disk->write('projects/UnsafeApp/pwned.txt', $makeStream('pwned'));
$writeUnsafeError = $Disk->error;

$writeBadScopeOk = $Disk->write('projects/bad:scope/pwned.txt', $makeStream('pwned'));
$writeBadScopeError = $Disk->error;

$sink = fopen('php://temp', 'r+');
$readUnsafeOk = $Disk->read('projects/UnsafeApp/secret.txt', $sink);
$readUnsafeError = $Disk->error;
rewind($sink);
$readUnsafeBody = (string) stream_get_contents($sink);

$listRootRec = $Disk->list('', true);
$listRootRecError = $Disk->error;

$clearRootOk = $Disk->clear('');
$clearRootError = $Disk->error;

echo json_encode([
   'writeUnsafeOk' => $writeUnsafeOk,
   'writeUnsafeError' => $writeUnsafeError,
   'writeBadScopeOk' => $writeBadScopeOk,
   'writeBadScopeError' => $writeBadScopeError,
   'readUnsafeOk' => $readUnsafeOk,
   'readUnsafeError' => $readUnsafeError,
   'readUnsafeBody' => $readUnsafeBody,
   'listRootRec' => $listRootRec,
   'listRootRecError' => $listRootRecError,
   'clearRootOk' => $clearRootOk,
   'clearRootError' => $clearRootError,
]);
PHP;
               $canonAliasProbe = $runProc(
                  $canonAliasProbeCode,
                  ["{$canonAliasLink}/storage", "{$canonAliasReal}/storage"]
               );
               $canonAliasData = is_array($canonAliasProbe['data'] ?? null) ? $canonAliasProbe['data'] : [];
               $canonErrorKeys = [
                  'writeUnsafeError',
                  'writeBadScopeError',
                  'readUnsafeError',
                  'listRootRecError',
                  'clearRootError',
               ];
               $canonAllErrorsClosed = true;
               foreach ($canonErrorKeys as $key) {
                  if (str_contains((string) ($canonAliasData[$key] ?? ''), 'storage root preparation failed') === false) {
                     $canonAllErrorsClosed = false;
                     break;
                  }
               }
               yield assert(
                  assertion: $canonAliasProbe['exit'] === 0
                     && $canonAllErrorsClosed === true
                     && ($canonAliasData['writeUnsafeOk'] ?? true) === false
                     && ($canonAliasData['writeBadScopeOk'] ?? true) === false
                     && ($canonAliasData['readUnsafeOk'] ?? true) === false
                     && ($canonAliasData['readUnsafeBody'] ?? null) === ''
                     && ($canonAliasData['listRootRec'] ?? null) === []
                     && ($canonAliasData['clearRootOk'] ?? true) === false
                     && is_file("{$canonAliasReal}/storage/projects/UnsafeApp/pwned.txt") === false
                     && is_file("{$canonAliasReal}/storage/projects/bad:scope/pwned.txt") === false
                     && is_dir("{$canonAliasReal}/storage/projects/bad:scope") === false
                     && file_get_contents("{$canonAliasReal}/storage/projects/UnsafeApp/secret.txt") === 'CANON-SECRET',
                  description: 'canonical Local(real/storage) under symlinked BOOTGLY_STORAGE_DIR(link/storage/) maps back to lexical storage and blocks 2+ segment operations into 0777 or invalid scopes (' . json_encode($canonAliasProbe) . ')'
               );

               // @ 18. Relative dot-segment BOOTGLY_STORAGE_DIR = './' and '.' resolve to ['.', <cwd>],
               //   block reserved project files and 0777 scopes on canonical Local(realpath('.')),
               //   allow healthy scopes/non-project storage files, and never falsely block unrelated disks
               mkdir("{$relDotKit}/storage/projects/UnsafeApp", 0755, true);
               mkdir("{$relDotKit}/storage/projects/SafeApp", 0755, true);
               mkdir($relDotOther, 0755, true);
               chmod("{$relDotKit}/storage", 0755);
               chmod("{$relDotKit}/storage/projects", 0755);
               chmod("{$relDotKit}/storage/projects/UnsafeApp", 0777);
               chmod("{$relDotKit}/storage/projects/SafeApp", 0700);
               chmod($relDotOther, 0755);

               $relDotProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', $argv[3]);
define('BOOTGLY_STORAGE_DIR', $argv[3]);
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$canonical = realpath('.');
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local((string) $canonical);
$Locate = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'locate');
$located = $Locate->invoke($Disk);

$writeReservedOk = $Disk->write('projects/AppA', $makeStream('reserved'));
$writeReservedError = $Disk->error;

$writeUnsafeOk = $Disk->write('projects/UnsafeApp/pwned.txt', $makeStream('pwned'));
$writeUnsafeError = $Disk->error;

$writeSafeOk = $Disk->write("projects/SafeApp/{$argv[5]}.txt", $makeStream('safe-ok'));
$writeSafeError = $Disk->error;

$writeRootOk = $Disk->write("{$argv[5]}.txt", $makeStream('root-ok'));
$writeRootError = $Disk->error;

$OtherDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[4]);
$writeOtherOk = $OtherDisk->write("projects/{$argv[5]}.txt", $makeStream('other-ok'));
$writeOtherError = $OtherDisk->error;

echo json_encode([
   'canonical' => $canonical,
   'located' => $located,
   'writeReservedOk' => $writeReservedOk,
   'writeReservedError' => $writeReservedError,
   'writeUnsafeOk' => $writeUnsafeOk,
   'writeUnsafeError' => $writeUnsafeError,
   'writeSafeOk' => $writeSafeOk,
   'writeSafeError' => $writeSafeError,
   'writeRootOk' => $writeRootOk,
   'writeRootError' => $writeRootError,
   'writeOtherOk' => $writeOtherOk,
   'writeOtherError' => $writeOtherError,
]);
PHP;
               $relDotSlashProbe = $runProc($relDotProbeCode, ["{$relDotKit}/storage", './', $relDotOther, 'slash']);
               $relDotBareProbe = $runProc($relDotProbeCode, ["{$relDotKit}/storage", '.', $relDotOther, 'bare']);

               $relDotPassed = static function (array $probe): bool {
                  if (($probe['exit'] ?? -1) !== 0 || is_array($probe['data'] ?? null) === false) {
                     return false;
                  }
                  $data = $probe['data'];

                  return is_string($data['canonical'] ?? null)
                     && ($data['located'] ?? null) === ['.', $data['canonical']]
                     && ($data['writeReservedOk'] ?? true) === false
                     && str_contains((string) ($data['writeReservedError'] ?? ''), 'storage root preparation failed') === true
                     && ($data['writeUnsafeOk'] ?? true) === false
                     && str_contains((string) ($data['writeUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($data['writeSafeOk'] ?? false) === true
                     && ($data['writeSafeError'] ?? null) === ''
                     && ($data['writeRootOk'] ?? false) === true
                     && ($data['writeRootError'] ?? null) === ''
                     && ($data['writeOtherOk'] ?? false) === true
                     && ($data['writeOtherError'] ?? null) === '';
               };

               yield assert(
                  assertion: $relDotPassed($relDotSlashProbe) === true
                     && $relDotPassed($relDotBareProbe) === true
                     && file_exists("{$relDotKit}/storage/projects/AppA") === false
                     && file_exists("{$relDotKit}/storage/projects/UnsafeApp/pwned.txt") === false
                     && file_get_contents("{$relDotKit}/storage/projects/SafeApp/slash.txt") === 'safe-ok'
                     && file_get_contents("{$relDotKit}/storage/projects/SafeApp/bare.txt") === 'safe-ok'
                     && file_get_contents("{$relDotKit}/storage/slash.txt") === 'root-ok'
                     && file_get_contents("{$relDotKit}/storage/bare.txt") === 'root-ok'
                     && file_get_contents("{$relDotOther}/projects/slash.txt") === 'other-ok'
                     && file_get_contents("{$relDotOther}/projects/bare.txt") === 'other-ok',
                  description: 'relative BOOTGLY_STORAGE_DIR (./ and .) resolves to [., <cwd>], blocks reserved projects/AppA and 0777 UnsafeApp on canonical Local(realpath(.)), allows healthy scopes and unrelated disks (' . json_encode([$relDotSlashProbe, $relDotBareProbe]) . ')'
               );

               // @ 19. Relative parent-segment BOOTGLY_STORAGE_DIR = '../storage/' (and symlinked '../link-storage/')
               //   resolves to ['../storage', <kit>/storage], blocks 0777 scopes and reserved project files on both
               //   canonical Local(realpath('../storage')) and relative Local('../storage'), allows healthy scopes and
               //   non-project/unrelated disks, and rejects symlinked '../link-storage/'
               mkdir("{$relUpKit}/storage/projects/UnsafeApp", 0755, true);
               mkdir("{$relUpKit}/storage/projects/SafeApp", 0755, true);
               mkdir("{$relUpKit}/sub", 0755, true);
               mkdir("{$relUpKit}/real-storage/projects/SafeApp", 0755, true);
               mkdir($relUpOther, 0755, true);
               chmod("{$relUpKit}/storage", 0755);
               chmod("{$relUpKit}/storage/projects", 0755);
               chmod("{$relUpKit}/storage/projects/UnsafeApp", 0777);
               chmod("{$relUpKit}/storage/projects/SafeApp", 0700);
               chmod("{$relUpKit}/sub", 0755);
               chmod("{$relUpKit}/real-storage", 0755);
               chmod("{$relUpKit}/real-storage/projects", 0755);
               chmod("{$relUpKit}/real-storage/projects/SafeApp", 0700);
               chmod($relUpOther, 0755);
               symlink("{$relUpKit}/real-storage", "{$relUpKit}/link-storage");

               $relUpProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', '../storage');
define('BOOTGLY_STORAGE_DIR', '../storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$canonical = realpath('../storage');
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local((string) $canonical);
$Locate = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'locate');
$located = $Locate->invoke($Disk);

$writeUnsafeOk = $Disk->write('projects/UnsafeApp/pwned.txt', $makeStream('pwned'));
$writeUnsafeError = $Disk->error;

$writeFutureOk = $Disk->write('projects/FutureApp', $makeStream('reserved'));
$writeFutureError = $Disk->error;

$writeSafeOk = $Disk->write('projects/SafeApp/ok.txt', $makeStream('safe-up'));
$writeSafeError = $Disk->error;

$writeRootOk = $Disk->write('ok.txt', $makeStream('root-up'));
$writeRootError = $Disk->error;

$RelDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local('../storage');
$relUnsafeOk = $RelDisk->write('projects/UnsafeApp/pwned2.txt', $makeStream('pwned'));
$relUnsafeError = $RelDisk->error;

$relFutureOk = $RelDisk->write('projects/FutureApp2', $makeStream('reserved'));
$relFutureError = $RelDisk->error;

$relSafeOk = $RelDisk->write('projects/SafeApp/ok2.txt', $makeStream('safe-rel'));
$relSafeError = $RelDisk->error;

$DotRelDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local('./../storage');
$dotRelUnsafeOk = $DotRelDisk->write('projects/UnsafeApp/pwned3.txt', $makeStream('pwned'));
$dotRelUnsafeError = $DotRelDisk->error;

$dotRelFutureOk = $DotRelDisk->write('projects/FutureApp3', $makeStream('reserved'));
$dotRelFutureError = $DotRelDisk->error;

$dotRelSafeOk = $DotRelDisk->write('projects/SafeApp/ok3.txt', $makeStream('safe-dot-rel'));
$dotRelSafeError = $DotRelDisk->error;

$OtherDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[3]);
$writeOtherOk = $OtherDisk->write('projects/ok.txt', $makeStream('other-up'));
$writeOtherError = $OtherDisk->error;

echo json_encode([
   'canonical' => $canonical,
   'located' => $located,
   'writeUnsafeOk' => $writeUnsafeOk,
   'writeUnsafeError' => $writeUnsafeError,
   'writeFutureOk' => $writeFutureOk,
   'writeFutureError' => $writeFutureError,
   'writeSafeOk' => $writeSafeOk,
   'writeSafeError' => $writeSafeError,
   'writeRootOk' => $writeRootOk,
   'writeRootError' => $writeRootError,
   'relUnsafeOk' => $relUnsafeOk,
   'relUnsafeError' => $relUnsafeError,
   'relFutureOk' => $relFutureOk,
   'relFutureError' => $relFutureError,
   'relSafeOk' => $relSafeOk,
   'relSafeError' => $relSafeError,
   'dotRelUnsafeOk' => $dotRelUnsafeOk,
   'dotRelUnsafeError' => $dotRelUnsafeError,
   'dotRelFutureOk' => $dotRelFutureOk,
   'dotRelFutureError' => $dotRelFutureError,
   'dotRelSafeOk' => $dotRelSafeOk,
   'dotRelSafeError' => $dotRelSafeError,
   'writeOtherOk' => $writeOtherOk,
   'writeOtherError' => $writeOtherError,
]);
PHP;
               $relUpProbe = $runProc($relUpProbeCode, ["{$relUpKit}/sub", $relUpOther]);
               $relUpData = is_array($relUpProbe['data'] ?? null) ? $relUpProbe['data'] : [];

               $relUpLinkProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', '../link-storage');
define('BOOTGLY_STORAGE_DIR', '../link-storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$canonical = realpath('../link-storage');
$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local((string) $canonical);
$Locate = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'locate');
$located = $Locate->invoke($Disk);

$writeSafeOk = $Disk->write('projects/SafeApp/pwned.txt', $makeStream('pwned'));
$writeSafeError = $Disk->error;

$writeFutureOk = $Disk->write('projects/FutureApp', $makeStream('reserved'));
$writeFutureError = $Disk->error;

echo json_encode([
   'canonical' => $canonical,
   'located' => $located,
   'writeSafeOk' => $writeSafeOk,
   'writeSafeError' => $writeSafeError,
   'writeFutureOk' => $writeFutureOk,
   'writeFutureError' => $writeFutureError,
]);
PHP;
               $relUpLinkProbe = $runProc($relUpLinkProbeCode, ["{$relUpKit}/sub"]);
               $relUpLinkData = is_array($relUpLinkProbe['data'] ?? null) ? $relUpLinkProbe['data'] : [];

               yield assert(
                  assertion: $relUpProbe['exit'] === 0
                     && is_string($relUpData['canonical'] ?? null)
                     && ($relUpData['located'] ?? null) === ['../storage', $relUpData['canonical']]
                     && ($relUpData['writeUnsafeOk'] ?? true) === false
                     && str_contains((string) ($relUpData['writeUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpData['writeFutureOk'] ?? true) === false
                     && str_contains((string) ($relUpData['writeFutureError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpData['writeSafeOk'] ?? false) === true
                     && ($relUpData['writeSafeError'] ?? null) === ''
                     && ($relUpData['writeRootOk'] ?? false) === true
                     && ($relUpData['writeRootError'] ?? null) === ''
                     && ($relUpData['relUnsafeOk'] ?? true) === false
                     && str_contains((string) ($relUpData['relUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpData['relFutureOk'] ?? true) === false
                     && str_contains((string) ($relUpData['relFutureError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpData['relSafeOk'] ?? false) === true
                     && ($relUpData['relSafeError'] ?? null) === ''
                     && ($relUpData['dotRelUnsafeOk'] ?? true) === false
                     && str_contains((string) ($relUpData['dotRelUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpData['dotRelFutureOk'] ?? true) === false
                     && str_contains((string) ($relUpData['dotRelFutureError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpData['dotRelSafeOk'] ?? false) === true
                     && ($relUpData['dotRelSafeError'] ?? null) === ''
                     && ($relUpData['writeOtherOk'] ?? false) === true
                     && ($relUpData['writeOtherError'] ?? null) === ''
                     && file_exists("{$relUpKit}/storage/projects/UnsafeApp/pwned.txt") === false
                     && file_exists("{$relUpKit}/storage/projects/UnsafeApp/pwned2.txt") === false
                     && file_exists("{$relUpKit}/storage/projects/UnsafeApp/pwned3.txt") === false
                     && file_exists("{$relUpKit}/storage/projects/FutureApp") === false
                     && file_exists("{$relUpKit}/storage/projects/FutureApp2") === false
                     && file_exists("{$relUpKit}/storage/projects/FutureApp3") === false
                     && file_get_contents("{$relUpKit}/storage/projects/SafeApp/ok.txt") === 'safe-up'
                     && file_get_contents("{$relUpKit}/storage/projects/SafeApp/ok2.txt") === 'safe-rel'
                     && file_get_contents("{$relUpKit}/storage/projects/SafeApp/ok3.txt") === 'safe-dot-rel'
                     && file_get_contents("{$relUpKit}/storage/ok.txt") === 'root-up'
                     && file_get_contents("{$relUpOther}/projects/ok.txt") === 'other-up'
                     && $relUpLinkProbe['exit'] === 0
                     && is_string($relUpLinkData['canonical'] ?? null)
                     && ($relUpLinkData['located'] ?? null) === ['../link-storage', $relUpLinkData['canonical']]
                     && ($relUpLinkData['writeSafeOk'] ?? true) === false
                     && str_contains((string) ($relUpLinkData['writeSafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($relUpLinkData['writeFutureOk'] ?? true) === false
                     && str_contains((string) ($relUpLinkData['writeFutureError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$relUpKit}/real-storage/projects/SafeApp/pwned.txt") === false
                     && file_exists("{$relUpKit}/real-storage/projects/FutureApp") === false,
                  description: 'relative BOOTGLY_STORAGE_DIR (../storage/ and symlinked ../link-storage/) preserves leading .. in locate(), blocks 0777/reserved/symlinked storage on canonical and relative Local roots, and allows healthy scopes and unrelated disks (' . json_encode([$relUpProbe, $relUpLinkProbe]) . ')'
               );

               // @ 20. Non-leading `..` in BOOTGLY_STORAGE_DIR ('link/../storage/' where link -> elsewhere/sub)
               //   resolves canonical target without collapsing `..`, fails closed on both lexical and canonical
               //   Local roots (including reserved project files), and still allows unrelated disks
               mkdir("{$nonLeadLab}/elsewhere/sub", 0755, true);
               mkdir("{$nonLeadLab}/elsewhere/storage/projects/UnsafeApp", 0755, true);
               mkdir("{$nonLeadLab}/storage/projects/SafeApp", 0755, true);
               mkdir("{$nonLeadLab}/other", 0755, true);
               chmod("{$nonLeadLab}/elsewhere/storage", 0755);
               chmod("{$nonLeadLab}/elsewhere/storage/projects", 0755);
               chmod("{$nonLeadLab}/elsewhere/storage/projects/UnsafeApp", 0777);
               chmod("{$nonLeadLab}/storage", 0755);
               chmod("{$nonLeadLab}/storage/projects", 0755);
               chmod("{$nonLeadLab}/storage/projects/SafeApp", 0700);
               chmod("{$nonLeadLab}/other", 0755);
               symlink("{$nonLeadLab}/elsewhere/sub", "{$nonLeadLab}/link");

               $nonLeadProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', 'link/../storage');
define('BOOTGLY_STORAGE_DIR', 'link/../storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$LexicalDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local('link/../storage');
$lexUnsafeOk = $LexicalDisk->write('projects/UnsafeApp/pwned.txt', $makeStream('pwned'));
$lexUnsafeError = $LexicalDisk->error;

$canonical = realpath('link/../storage');
$CanonDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local((string) $canonical);
$canonUnsafeOk = $CanonDisk->write('projects/UnsafeApp/pwned2.txt', $makeStream('pwned2'));
$canonUnsafeError = $CanonDisk->error;

$canonFutureOk = $CanonDisk->write('projects/FutureApp', $makeStream('reserved'));
$canonFutureError = $CanonDisk->error;

$OtherDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[3]);
$otherOk = $OtherDisk->write('ok.txt', $makeStream('unrelated-ok'));
$otherError = $OtherDisk->error;

echo json_encode([
   'canonical' => $canonical,
   'lexUnsafeOk' => $lexUnsafeOk,
   'lexUnsafeError' => $lexUnsafeError,
   'canonUnsafeOk' => $canonUnsafeOk,
   'canonUnsafeError' => $canonUnsafeError,
   'canonFutureOk' => $canonFutureOk,
   'canonFutureError' => $canonFutureError,
   'otherOk' => $otherOk,
   'otherError' => $otherError,
]);
PHP;
               $nonLeadProbe = $runProc($nonLeadProbeCode, [$nonLeadLab, "{$nonLeadLab}/other"]);
               $nonLeadData = is_array($nonLeadProbe['data'] ?? null) ? $nonLeadProbe['data'] : [];

               $nonLeadMissingProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', 'missing-dir/../storage');
define('BOOTGLY_STORAGE_DIR', 'missing-dir/../storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[3]);
$Locate = new ReflectionMethod(Bootgly\ABI\Resources\Storage\Drivers\Local::class, 'locate');
$located = $Locate->invoke($Disk);

$writeSafeOk = $Disk->write('projects/SafeApp/pwned.txt', $makeStream('pwned'));
$writeSafeError = $Disk->error;

$RelDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local('storage');
$writeRelOk = $RelDisk->write('projects/SafeApp/pwned-rel.txt', $makeStream('pwned-rel'));
$writeRelError = $RelDisk->error;

$OtherDisk = new Bootgly\ABI\Resources\Storage\Drivers\Local($argv[4]);
$writeOtherOk = $OtherDisk->write('pwned.txt', $makeStream('pwned-other'));
$writeOtherError = $OtherDisk->error;

echo json_encode([
   'located' => $located,
   'writeSafeOk' => $writeSafeOk,
   'writeSafeError' => $writeSafeError,
   'writeRelOk' => $writeRelOk,
   'writeRelError' => $writeRelError,
   'writeOtherOk' => $writeOtherOk,
   'writeOtherError' => $writeOtherError,
]);
PHP;
               $nonLeadMissingProbe = $runProc(
                  $nonLeadMissingProbeCode,
                  [$nonLeadLab, "{$nonLeadLab}/storage", "{$nonLeadLab}/other"]
               );
               $nonLeadMissingData = is_array($nonLeadMissingProbe['data'] ?? null) ? $nonLeadMissingProbe['data'] : [];

               yield assert(
                  assertion: $nonLeadProbe['exit'] === 0
                     && is_string($nonLeadData['canonical'] ?? null)
                     && ($nonLeadData['lexUnsafeOk'] ?? true) === false
                     && str_contains((string) ($nonLeadData['lexUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($nonLeadData['canonUnsafeOk'] ?? true) === false
                     && str_contains((string) ($nonLeadData['canonUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($nonLeadData['canonFutureOk'] ?? true) === false
                     && str_contains((string) ($nonLeadData['canonFutureError'] ?? ''), 'storage root preparation failed') === true
                     && ($nonLeadData['otherOk'] ?? false) === true
                     && ($nonLeadData['otherError'] ?? null) === ''
                     && file_exists("{$nonLeadLab}/elsewhere/storage/projects/UnsafeApp/pwned.txt") === false
                     && file_exists("{$nonLeadLab}/elsewhere/storage/projects/UnsafeApp/pwned2.txt") === false
                     && file_exists("{$nonLeadLab}/elsewhere/storage/projects/FutureApp") === false
                     && file_get_contents("{$nonLeadLab}/other/ok.txt") === 'unrelated-ok'
                     && $nonLeadMissingProbe['exit'] === 0
                     && ($nonLeadMissingData['located'] ?? null) === ['missing-dir/../storage', '']
                     && ($nonLeadMissingData['writeSafeOk'] ?? true) === false
                     && str_contains((string) ($nonLeadMissingData['writeSafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($nonLeadMissingData['writeRelOk'] ?? true) === false
                     && str_contains((string) ($nonLeadMissingData['writeRelError'] ?? ''), 'storage root preparation failed') === true
                     && ($nonLeadMissingData['writeOtherOk'] ?? true) === false
                     && str_contains((string) ($nonLeadMissingData['writeOtherError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$nonLeadLab}/storage/projects/SafeApp/pwned.txt") === false
                     && file_exists("{$nonLeadLab}/storage/projects/SafeApp/pwned-rel.txt") === false
                     && file_exists("{$nonLeadLab}/other/pwned.txt") === false,
                  description: 'non-leading .. in BOOTGLY_STORAGE_DIR fails closed on lexical/canonical roots and when unresolvable (missing-dir/../storage/), while resolvable unrelated disks still succeed (' . json_encode([$nonLeadProbe, $nonLeadMissingProbe]) . ')'
               );

               // @ 21. Relative BOOTGLY_STORAGE_DIR shares Context::anchor() across Local and Context so
               //   chdir() drift cannot bypass Context::prepare(), symlinked-relative anchoring, or reserve()
               mkdir("{$driftLab}/kit/storage/projects/UnsafeApp", 0755, true);
               mkdir("{$driftLab}/link-kit/real-storage/projects/SafeApp", 0755, true);
               mkdir("{$driftLab}/alias-kit/real/storage/projects/UnsafeApp", 0755, true);
               mkdir("{$driftLab}/other", 0755, true);
               chmod("{$driftLab}/kit/storage", 0755);
               chmod("{$driftLab}/kit/storage/projects", 0755);
               chmod("{$driftLab}/kit/storage/projects/UnsafeApp", 0777);
               chmod("{$driftLab}/link-kit/real-storage", 0755);
               chmod("{$driftLab}/link-kit/real-storage/projects", 0755);
               chmod("{$driftLab}/link-kit/real-storage/projects/SafeApp", 0700);
               chmod("{$driftLab}/alias-kit/real/storage", 0755);
               chmod("{$driftLab}/alias-kit/real/storage/projects", 0755);
               chmod("{$driftLab}/alias-kit/real/storage/projects/UnsafeApp", 0777);
               chmod("{$driftLab}/other", 0755);
               symlink("{$driftLab}/link-kit/real-storage", "{$driftLab}/link-kit/link-storage");
               symlink("{$driftLab}/alias-kit/real", "{$driftLab}/alias-kit/alias");

               $driftProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', 'storage');
define('BOOTGLY_STORAGE_DIR', 'storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local("{$argv[2]}/storage");
chdir($argv[3]);

$writeUnsafeOk = $Disk->write('projects/UnsafeApp/pwned.txt', $makeStream('pwned'));
$writeUnsafeError = $Disk->error;

$writeFutureOk = $Disk->write('projects/FutureApp', $makeStream('reserved'));
$writeFutureError = $Disk->error;

echo json_encode([
   'writeUnsafeOk' => $writeUnsafeOk,
   'writeUnsafeError' => $writeUnsafeError,
   'writeFutureOk' => $writeFutureOk,
   'writeFutureError' => $writeFutureError,
]);
PHP;
               $driftProbe = $runProc($driftProbeCode, ["{$driftLab}/kit", "{$driftLab}/other"]);
               $driftData = is_array($driftProbe['data'] ?? null) ? $driftProbe['data'] : [];

               $driftLinkProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', 'link-storage');
define('BOOTGLY_STORAGE_DIR', 'link-storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local("{$argv[2]}/real-storage");
chdir($argv[3]);

$writeSafeOk = $Disk->write('projects/SafeApp/pwned.txt', $makeStream('pwned'));
$writeSafeError = $Disk->error;

echo json_encode([
   'writeSafeOk' => $writeSafeOk,
   'writeSafeError' => $writeSafeError,
]);
PHP;
               $driftLinkProbe = $runProc($driftLinkProbeCode, ["{$driftLab}/link-kit", "{$driftLab}/other"]);
               $driftLinkData = is_array($driftLinkProbe['data'] ?? null) ? $driftLinkProbe['data'] : [];

               $driftCrossReserveProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', 'storage');
define('BOOTGLY_STORAGE_DIR', 'storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$prepareOk = Bootgly\ABI\Context::prepare('storage/projects', create: false);
chdir($argv[3]);

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local("{$argv[2]}/storage");
$writeFutureOk = $Disk->write('projects/FutureApp', $makeStream('reserved'));
$writeFutureError = $Disk->error;

echo json_encode([
   'prepareOk' => $prepareOk,
   'writeFutureOk' => $writeFutureOk,
   'writeFutureError' => $writeFutureError,
]);
PHP;
               $driftCrossReserveProbe = $runProc(
                  $driftCrossReserveProbeCode,
                  ["{$driftLab}/kit", "{$driftLab}/other"]
               );
               $driftCrossReserveData = is_array($driftCrossReserveProbe['data'] ?? null)
                  ? $driftCrossReserveProbe['data']
                  : [];

               $driftCrossAliasProbeCode = <<<'PHP'
chdir($argv[2]);
define('BOOTGLY_STORAGE_BASE', 'alias/storage');
define('BOOTGLY_STORAGE_DIR', 'alias/storage/');
require $argv[1] . '/autoboot.php';
Bootgly\ABI\Context::reset();

$makeStream = static function (string $payload) {
   $stream = fopen('php://temp', 'r+');
   fwrite($stream, $payload);
   rewind($stream);

   return $stream;
};

$prepareOk = Bootgly\ABI\Context::prepare('alias/storage/projects/UnsafeApp/x', create: false);
chdir($argv[3]);

$Disk = new Bootgly\ABI\Resources\Storage\Drivers\Local("{$argv[2]}/real/storage");
$writeUnsafeOk = $Disk->write('projects/UnsafeApp/pwned.txt', $makeStream('pwned'));
$writeUnsafeError = $Disk->error;

echo json_encode([
   'prepareOk' => $prepareOk,
   'writeUnsafeOk' => $writeUnsafeOk,
   'writeUnsafeError' => $writeUnsafeError,
]);
PHP;
               $driftCrossAliasProbe = $runProc(
                  $driftCrossAliasProbeCode,
                  ["{$driftLab}/alias-kit", "{$driftLab}/other"]
               );
               $driftCrossAliasData = is_array($driftCrossAliasProbe['data'] ?? null)
                  ? $driftCrossAliasProbe['data']
                  : [];

               yield assert(
                  assertion: $driftProbe['exit'] === 0
                     && ($driftData['writeUnsafeOk'] ?? true) === false
                     && str_contains((string) ($driftData['writeUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && ($driftData['writeFutureOk'] ?? true) === false
                     && str_contains((string) ($driftData['writeFutureError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$driftLab}/kit/storage/projects/UnsafeApp/pwned.txt") === false
                     && file_exists("{$driftLab}/kit/storage/projects/FutureApp") === false
                     && $driftLinkProbe['exit'] === 0
                     && ($driftLinkData['writeSafeOk'] ?? true) === false
                     && str_contains((string) ($driftLinkData['writeSafeError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$driftLab}/link-kit/real-storage/projects/SafeApp/pwned.txt") === false
                     && $driftCrossReserveProbe['exit'] === 0
                     && ($driftCrossReserveData['prepareOk'] ?? null) === true
                     && ($driftCrossReserveData['writeFutureOk'] ?? true) === false
                     && str_contains((string) ($driftCrossReserveData['writeFutureError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$driftLab}/kit/storage/projects/FutureApp") === false
                     && $driftCrossAliasProbe['exit'] === 0
                     && ($driftCrossAliasData['prepareOk'] ?? null) === false
                     && ($driftCrossAliasData['writeUnsafeOk'] ?? true) === false
                     && str_contains((string) ($driftCrossAliasData['writeUnsafeError'] ?? ''), 'storage root preparation failed') === true
                     && file_exists("{$driftLab}/alias-kit/real/storage/projects/UnsafeApp/pwned.txt") === false,
                  description: 'Local and Context share Context::anchor() for relative BOOTGLY_STORAGE_DIR so chdir() drift cannot bypass Context::prepare(), symlinked-relative anchoring, or reserved project container checks (' . json_encode([$driftProbe, $driftLinkProbe, $driftCrossReserveProbe, $driftCrossAliasProbe]) . ')'
               );
            }
            finally {
               @unlink("{$symMissingStorage}/projects");
               @unlink("{$symPreStorage}/projects");
               @unlink("{$unmountedSymStorage}/projects");
               @unlink("{$aliasStorage}/alias");
               @unlink("{$directScopeStorage}/projects/SymScope");
               @unlink("{$realKit}/storage/alias");
               @unlink($linkKit);
               @unlink("{$cacheSwapStorage}/alias");
               @unlink("{$reservedStorage}/alias");
               @unlink("{$purgeStorage}/d2/link");
               @unlink("{$purgeStorage}/sub-outside");
               @unlink($absentAliasLink);
               @unlink("{$ancestorSwapRoot}/a");
               @unlink("{$ancestorSwapRoot}/c");
               @unlink($symDiskLink);
               @unlink("{$symDiskStorage}/projects/SymScope");
               @unlink($canonAliasLink);
               @unlink("{$relUpKit}/link-storage");
               @unlink("{$nonLeadLab}/link");
               @unlink("{$driftLab}/link-kit/link-storage");
               @unlink("{$driftLab}/alias-kit/alias");
               @chmod("{$wideStorage}/projects/EvilApp", 0700);
               @chmod("{$unmountedWideStorage}/projects/EvilApp", 0700);
               @chmod("{$aliasStorage}/projects/UnsafeApp", 0700);
               @chmod("{$realKit}/storage/projects/UnsafeApp", 0700);
               @chmod("{$cacheSwapStorage}/projects/UnsafeApp", 0700);
               @chmod("{$purgeStorage}/projects/UnsafeApp", 0700);
               @chmod("{$unreadableStorage}/d1/sub", 0700);
               @chmod("{$noExec0400Storage}/d0400", 0700);
               @chmod("{$noExec0600Storage}/d0600", 0700);
               @chmod("{$siblingStorage}/sib/a_readonly", 0700);
               @chmod("{$roStorage}/projects", 0755);
               @chmod("{$canonAliasReal}/storage/projects/UnsafeApp", 0700);
               @chmod("{$relDotKit}/storage/projects/UnsafeApp", 0700);
               @chmod("{$relUpKit}/storage/projects/UnsafeApp", 0700);
               @chmod("{$nonLeadLab}/elsewhere/storage/projects/UnsafeApp", 0700);
               @chmod("{$driftLab}/kit/storage/projects/UnsafeApp", 0700);
               @chmod("{$driftLab}/alias-kit/real/storage/projects/UnsafeApp", 0700);
               wipe($lab);
            }
         }
      }
      finally {
         Context::reset();
         $purge("{$base}/projects/{$slugA}");
         $purge("{$base}/projects/{$slugB}");
         @rmdir("{$base}/projects");
      }
   }
);
