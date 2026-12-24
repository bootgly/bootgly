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
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Cache Config honors Context::$root, memoizes/forgets per root, describes chmod +t, and falls back to error_log when STDERR is closed',
   test: function () {
      $EUID = posix_geteuid();
      $lab = (string) realpath(Temporaries::reserve('cache-root-warn'));
      chmod($lab, 0o700);
      $boot = "{$lab}/boot.php";
      file_put_contents($boot, '<?php
[, $storage, $code] = $argv;
define(\'BOOTGLY_ROOT_BASE\', ' . var_export(BOOTGLY_ROOT_BASE, true) . ');
define(\'BOOTGLY_ROOT_DIR\', ' . var_export(BOOTGLY_ROOT_DIR, true) . ');
define(\'BOOTGLY_WORKING_BASE\', ' . var_export(BOOTGLY_WORKING_BASE, true) . ');
define(\'BOOTGLY_WORKING_DIR\', ' . var_export(BOOTGLY_WORKING_DIR, true) . ');
define(\'BOOTGLY_STORAGE_BASE\', rtrim($storage, \'/\'));
define(\'BOOTGLY_STORAGE_DIR\', $storage);
define(\'BOOTGLY_VERSION\', ' . var_export(BOOTGLY_VERSION, true) . ');
define(\'BOOTGLY_SAPI\', \'cli\');
spl_autoload_register(static function (string $class): void {
   $file = BOOTGLY_ROOT_DIR . str_replace(\'\\\\\', \'/\', $class) . \'.php\';
   if (is_file($file)) {
      require $file;
   }
});
require BOOTGLY_ROOT_DIR . \'Bootgly/ABI/autoboot.php\';
require $code;
');
      $spawn = static function (string $storage, string $code) use ($lab, $boot): array {
         $id = bin2hex(random_bytes(4));
         $file = "{$lab}/code-{$id}.php";
         $err = "{$lab}/stderr-{$id}.log";
         file_put_contents($file, "<?php\nuse Bootgly\\ABI\\Context;\nuse Bootgly\\ABI\\Resources\\Cache\\Config;\n{$code}");
         $stdout = (string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 ' . escapeshellarg($boot) . ' ' . escapeshellarg($storage) . ' ' . escapeshellarg($file)
            . ' 2>' . escapeshellarg($err)
         );
         $stderr = is_file($err) ? (string) file_get_contents($err) : '';
         @unlink($file);
         @unlink($err);
         $decoded = json_decode(trim($stdout), true);

         return [is_array($decoded) ? $decoded : ['stdout' => $stdout], $stderr];
      };
      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path)) {
            @unlink($path);

            return;
         }
         if (is_dir($path)) {
            @chmod($path, 0o700);
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);

            return;
         }
         @unlink($path);
      };

      try {
         // # 1. Context::$root overrides BOOTGLY_STORAGE_DIR, memoizes per root, and forget() clears only active root
         $kitStorage = "{$lab}/kit-storage";
         $projA = "{$lab}/proj-a";
         $projB = "{$lab}/proj-b";
         mkdir($kitStorage, 0o700, true);
         mkdir($projA, 0o755, true);
         mkdir($projB, 0o755, true);
         $expectedRootMode = $EUID === 0 ? 0o755 : 0o700;

         $rootCode = <<<CODE
         \$rootA = '{$projA}/storage/';
         \$rootB = '{$projB}/storage/';

         Context::bind('SameSlug', \$rootA);
         \$pathA = Config::locate();
         \$statA = @lstat('{$projA}/storage');
         \$modeA = is_array(\$statA) ? ((int) \$statA['mode'] & 0o7777) : -1;

         Context::bind('SameSlug', \$rootB);
         \$pathB = Config::locate();
         \$statB = @lstat('{$projB}/storage');
         \$modeB = is_array(\$statB) ? ((int) \$statB['mode'] & 0o7777) : -1;

         // Remove B's storage and re-locate: forget() must drop only B's memo entry
         @rmdir(\$pathB);
         @rmdir('{$projB}/storage');
         Config::forget();
         \$pathBAgain = Config::locate();
         \$recreatedB = is_dir(\$pathBAgain);

         Context::bind('SameSlug', \$rootA);
         \$pathAAgain = Config::locate();

         echo json_encode([
            'pathA' => \$pathA,
            'modeA' => \$modeA,
            'pathB' => \$pathB,
            'modeB' => \$modeB,
            'pathBAgain' => \$pathBAgain,
            'recreatedB' => \$recreatedB,
            'pathAAgain' => \$pathAAgain,
            'kitProjectsCreated' => is_dir('{$kitStorage}/projects'),
         ]);
         CODE;
         [$rootData, $rootStderr] = $spawn("{$kitStorage}/", $rootCode);

         yield assert(
            assertion: ($rootData['pathA'] ?? null) === "{$projA}/storage/cache"
               && ($rootData['modeA'] ?? null) === $expectedRootMode
               && ($rootData['pathB'] ?? null) === "{$projB}/storage/cache"
               && ($rootData['modeB'] ?? null) === $expectedRootMode
               && ($rootData['pathBAgain'] ?? null) === "{$projB}/storage/cache"
               && ($rootData['recreatedB'] ?? false) === true
               && ($rootData['pathAAgain'] ?? null) === "{$projA}/storage/cache"
               && ($rootData['kitProjectsCreated'] ?? true) === false
               && $rootStderr === '',
            description: 'Cache\\Config::locate() uses Context::$root ahead of BOOTGLY_STORAGE_DIR, creates root 0700/0755, keys memo and forget() by root, and never touches kit storage/projects (' . var_export([$rootData, $rootStderr], true) . ')'
         );

         // # 2. Unsafe non-sticky group-writable dirname($root) falls back to distinct per-root temp dir with chmod +t guidance
         $openParentA = "{$lab}/open-a";
         $openParentB = "{$lab}/open-b";
         mkdir($openParentA, 0o755, true);
         mkdir($openParentB, 0o755, true);
         chmod($openParentA, 0o775);
         chmod($openParentB, 0o777);

         $fallbackCode = <<<CODE
         Context::bind('SameSlug', '{$openParentA}/storage/');
         \$fbA = Config::locate();
         Context::bind('SameSlug', '{$openParentB}/storage/');
         \$fbB = Config::locate();
         echo json_encode(['fbA' => \$fbA, 'fbB' => \$fbB]);
         CODE;
         [$fbData, $fbStderr] = $spawn("{$kitStorage}/", $fallbackCode);
         chmod($openParentA, 0o755);
         chmod($openParentB, 0o755);

         yield assert(
            assertion: is_string($fbData['fbA'] ?? null)
               && is_string($fbData['fbB'] ?? null)
               && $fbData['fbA'] !== $fbData['fbB']
               && str_contains($fbData['fbA'], "/bootgly-{$EUID}/")
               && str_contains($fbData['fbB'], "/bootgly-{$EUID}/")
               && is_dir("{$openParentA}/storage") === false
               && str_contains($fbStderr, "chmod +t {$openParentA}")
               && str_contains($fbStderr, '1775')
               && str_contains($fbStderr, "chmod g-w {$openParentA}")
               && str_contains($fbStderr, "`chmod o-w,+t {$openParentB}` (1775) or `chmod go-w {$openParentB}`"),
            description: 'non-sticky 0775 project dir falls back to distinct per-root temporary caches and recommends chmod +t (1775) or chmod g-w (' . var_export([$fbData, $fbStderr], true) . ')'
         );
         foreach (['fbA', 'fbB'] as $slot) {
            if (is_string($fbData[$slot] ?? null) && str_starts_with($fbData[$slot], "{$lab}/") === false) {
               @rmdir($fbData[$slot]);
            }
         }

         // # 3. Symlinked local storage root is refused without writing behind it
         $symParent = "{$lab}/sym-parent";
         $symOutside = "{$lab}/sym-outside";
         mkdir($symParent, 0o755, true);
         mkdir($symOutside, 0o700, true);
         symlink($symOutside, "{$symParent}/storage");

         $symCode = <<<CODE
         Context::bind('SymLocal', '{$symParent}/storage/');
         echo json_encode(['located' => Config::locate()]);
         CODE;
         [$symData, $symStderr] = $spawn("{$kitStorage}/", $symCode);

         yield assert(
            assertion: is_string($symData['located'] ?? null)
               && str_starts_with($symData['located'], "{$lab}/") === false
               && is_dir("{$symOutside}/cache") === false
               && str_contains($symStderr, 'symbolic link'),
            description: 'symlinked Context::$root falls back without following the link (' . var_export([$symData, $symStderr], true) . ')'
         );
         if (is_string($symData['located'] ?? null) && str_starts_with($symData['located'], "{$lab}/") === false) {
            @rmdir($symData['located']);
         }

         // # 4. warn() after fclose(STDERR) throws no TypeError and writes warning to error_log
         $openErr = "{$lab}/closed-stderr-parent";
         $errorLog = "{$lab}/php-error.log";
         mkdir($openErr, 0o755, true);
         chmod($openErr, 0o775);

         $closedCode = <<<CODE
         ini_set('error_log', '{$errorLog}');
         ini_set('log_errors', '1');
         fclose(STDERR);
         Context::bind('ClosedErr', '{$openErr}/storage/');
         try {
            \$located = Config::locate();
            echo json_encode(['ok' => true, 'located' => \$located]);
         }
         catch (Throwable \$Error) {
            echo json_encode(['ok' => false, 'class' => \$Error::class, 'message' => \$Error->getMessage()]);
         }
         CODE;
         [$closedData, $closedStderr] = $spawn("{$kitStorage}/", $closedCode);
         chmod($openErr, 0o755);
         $logged = is_file($errorLog) ? (string) file_get_contents($errorLog) : '';

         yield assert(
            assertion: ($closedData['ok'] ?? false) === true
               && str_contains($logged, 'Cache\\Config::locate() fell back')
               && str_contains($logged, $openErr)
               && str_contains($logged, 'chmod +t')
               && $closedStderr === '',
            description: 'Cache\\Config::warn() falls back to error_log without throwing when STDERR is closed (' . var_export([$closedData, $logged, $closedStderr], true) . ')'
         );
         if (is_string($closedData['located'] ?? null) && str_starts_with($closedData['located'], "{$lab}/") === false) {
            @rmdir($closedData['located']);
         }

         // # 5. Sticky 01775 dirname($root) creates/uses {$parent}/storage/cache (0700 non-root / 0755 root)
         $stickyParent = "{$lab}/sticky-parent";
         mkdir($stickyParent, 0o755, true);
         chmod($stickyParent, 0o1775);

         $stickyCode = <<<CODE
         Context::bind('StickyLocal', '{$stickyParent}/storage/');
         \$located = Config::locate();
         \$storageStat = @lstat('{$stickyParent}/storage');
         \$storageMode = is_array(\$storageStat) ? ((int) \$storageStat['mode'] & 0o7777) : -1;
         \$cacheStat = @lstat(\$located);
         \$cacheMode = is_array(\$cacheStat) ? ((int) \$cacheStat['mode'] & 0o7777) : -1;
         echo json_encode([
            'located' => \$located,
            'storageMode' => \$storageMode,
            'cacheMode' => \$cacheMode,
         ]);
         CODE;
         [$stickyData, $stickyStderr] = $spawn("{$kitStorage}/", $stickyCode);
         chmod($stickyParent, 0o755);

         yield assert(
            assertion: ($stickyData['located'] ?? null) === "{$stickyParent}/storage/cache"
               && ($stickyData['storageMode'] ?? -1) === $expectedRootMode
               && ($stickyData['cacheMode'] ?? -1) === 0o700
               && $stickyStderr === '',
            description: 'sticky 01775 dirname(Context::$root) creates and uses local storage/cache (0700/0755) without falling back to /tmp (' . var_export([$stickyData, $stickyStderr], true) . ')'
         );

         // # 6. Pre-existing 0775 local storage/ falls back to temp with chmod g-w guidance
         $gwLocalParent = "{$lab}/gw local parent";
         mkdir("{$gwLocalParent}/storage", 0o755, true);
         chmod($gwLocalParent, 0o755);
         chmod("{$gwLocalParent}/storage", 0o775);

         $gwLocalCode = <<<CODE
         Context::bind('GwLocalRoot', '{$gwLocalParent}/storage/');
         echo json_encode(['located' => Config::locate()]);
         CODE;
         [$gwLocalData, $gwLocalStderr] = $spawn("{$kitStorage}/", $gwLocalCode);
         chmod("{$gwLocalParent}/storage", 0o755);

         yield assert(
            assertion: is_string($gwLocalData['located'] ?? null)
               && str_contains($gwLocalData['located'], "/bootgly-{$EUID}/")
               && is_dir("{$gwLocalParent}/storage/cache") === false
               && str_contains($gwLocalStderr, "`chmod g-w '{$gwLocalParent}/storage'`"),
            description: 'pre-existing 0775 local storage/ falls back to private temp cache with chmod g-w guidance (' . var_export([$gwLocalData, $gwLocalStderr], true) . ')'
         );
         if (is_string($gwLocalData['located'] ?? null) && str_starts_with($gwLocalData['located'], "{$lab}/") === false) {
            @rmdir($gwLocalData['located']);
         }

         // # 7. Symlinked dirname(Context::$root) is refused and falls back to temp
         $symDirTarget = "{$lab}/sym-dir-target";
         $symDirLink = "{$lab}/sym-dir-link";
         mkdir($symDirTarget, 0o755, true);
         chmod($symDirTarget, 0o755);
         symlink($symDirTarget, $symDirLink);

         $symDirCode = <<<CODE
         Context::bind('SymDirLocal', '{$symDirLink}/storage/');
         echo json_encode(['located' => Config::locate()]);
         CODE;
         [$symDirData, $symDirStderr] = $spawn("{$kitStorage}/", $symDirCode);

         yield assert(
            assertion: is_string($symDirData['located'] ?? null)
               && str_starts_with($symDirData['located'], "{$lab}/") === false
               && str_contains($symDirData['located'], "/bootgly-{$EUID}/")
               && is_dir("{$symDirTarget}/storage") === false
               && str_contains($symDirStderr, 'symbolic link'),
            description: 'symlinked dirname(Context::$root) is refused without creating storage behind the link and falls back to temp (' . var_export([$symDirData, $symDirStderr], true) . ')'
         );
         if (is_string($symDirData['located'] ?? null) && str_starts_with($symDirData['located'], "{$lab}/") === false) {
            @rmdir($symDirData['located']);
         }
      }
      finally {
         Context::reset();
         Config::forget();
         $purge($lab);
      }
   }
);
