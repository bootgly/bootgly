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
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * Default File/Redis cache paths and prefixes isolate per mounted
 * project, and a fallback to `/tmp` from an untrusted storage tree emits a
 * loud, once-per-root warning on STDERR.
 */
return new Test(
   description: 'Cache Config isolates default paths/prefixes per project and warns once per root on /tmp fallback',
   test: function () {
      $EUID = posix_geteuid();
      $lab = (string) realpath(Temporaries::reserve('cache-project-isolation'));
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
         file_put_contents($file, "<?php\nuse Bootgly\\ABI\\Context;\nuse Bootgly\\ABI\\Resources\\Cache;\nuse Bootgly\\ABI\\Resources\\Cache\\Config;\n{$code}");
         $stdout = (string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($boot) . ' ' . escapeshellarg($storage) . ' ' . escapeshellarg($file)
            . ' 2>' . escapeshellarg($err)
         );
         $stderr = is_file($err) ? (string) file_get_contents($err) : '';
         @unlink($file);
         @unlink($err);
         $decoded = json_decode(trim($stdout), true);

         return [is_array($decoded) ? $decoded : ['stdout' => $stdout], $stderr];
      };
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
         // # 1. Per-project File cache isolation, memo switching and default prefixing
         mkdir("{$lab}/kit/storage", 0o700, true);
         $code = <<<'CODE'
         $unmountedPath = Config::locate();
         $unmountedPrefix = new Config(['driver' => 'redis'])->prefix;

         Context::bind('Alpha~API');
         $alphaPath = Config::locate();
         $projectsStat = @lstat(rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects');
         $projectsMode = is_array($projectsStat) ? ((int) $projectsStat['mode'] & 0o7777) : -1;
         $alphaMode = fileperms($alphaPath) & 0o777;
         $alphaRedisPrefix = new Config(['driver' => 'redis'])->prefix;
         $alphaExplicitPrefix = new Config(['driver' => 'redis', 'prefix' => 'custom:'])->prefix;
         $alphaOptOutPrefix = new Config(['driver' => 'redis', 'prefix' => ''])->prefix;
         $CacheA = new Cache([]);
         $CacheA->store('user:1', 'from-A');

         // Switch context to Project B: memo must never return Project A's path
         Context::bind('Beta~API');
         $betaPath = Config::locate();
         $betaMode = fileperms($betaPath) & 0o777;
         $CacheB = new Cache([]);
         $betaReadsA = $CacheB->fetch('user:1');
         $CacheB->store('user:1', 'from-B');
         $CacheB->clear();
         $betaAfterClear = $CacheB->fetch('user:1');

         // Switch back to Project A: its cache and value survive Project B's clear()
         Context::bind('Alpha~API');
         $alphaAgainPath = Config::locate();
         $alphaAfterBetaClear = $CacheA->fetch('user:1');

         echo json_encode([
            'unmountedPath' => $unmountedPath,
            'unmountedPrefix' => $unmountedPrefix,
            'projectsMode' => $projectsMode,
            'alphaPath' => $alphaPath,
            'alphaMode' => $alphaMode,
            'alphaRedisPrefix' => $alphaRedisPrefix,
            'alphaExplicitPrefix' => $alphaExplicitPrefix,
            'alphaOptOutPrefix' => $alphaOptOutPrefix,
            'betaPath' => $betaPath,
            'betaMode' => $betaMode,
            'betaReadsA' => $betaReadsA,
            'betaAfterClear' => $betaAfterClear,
            'alphaAgainPath' => $alphaAgainPath,
            'alphaAfterBetaClear' => $alphaAfterBetaClear,
         ]);
         CODE;
         [$data, $stderr] = $spawn("{$lab}/kit/storage/", $code);
         yield assert(
            assertion: ($data['unmountedPath'] ?? null) === "{$lab}/kit/storage/cache"
               && ($data['projectsMode'] ?? null) === 0o755
               && ($data['alphaPath'] ?? null) === "{$lab}/kit/storage/projects/Alpha~API/cache"
               && ($data['alphaMode'] ?? null) === 0o700
               && ($data['betaPath'] ?? null) === "{$lab}/kit/storage/projects/Beta~API/cache"
               && ($data['betaMode'] ?? null) === 0o700
               && ($data['alphaAgainPath'] ?? null) === "{$lab}/kit/storage/projects/Alpha~API/cache"
               && $stderr === '',
            description: 'Config::locate() creates shared storage/projects as 0755 (never 0700) and isolates mounted projects under storage/projects/<scope>/cache (0700) without stale memo entries or spurious warnings (' . var_export([$data, $stderr], true) . ')'
         );
         yield assert(
            assertion: array_key_exists('betaReadsA', $data) && $data['betaReadsA'] === null
               && array_key_exists('betaAfterClear', $data) && $data['betaAfterClear'] === null
               && ($data['alphaAfterBetaClear'] ?? null) === 'from-A',
            description: 'Project B default File cache cannot read or clear Project A cached keys'
         );
         yield assert(
            assertion: ($data['unmountedPrefix'] ?? null) === ''
               && ($data['alphaRedisPrefix'] ?? null) === 'Alpha~API:'
               && ($data['alphaExplicitPrefix'] ?? null) === 'custom:'
               && ($data['alphaOptOutPrefix'] ?? null) === '',
            description: 'default Redis prefix is scoped to <project>: when mounted while explicit prefixes (including empty opt-out) are preserved'
         );

         // # 1b. Sticky group-writable (1775) kit storage creates sticky 1775
         //   storage/projects and private 0700 project/cache dirs without fallback
         mkdir("{$lab}/sticky/storage", 0o700, true);
         chmod("{$lab}/sticky/storage", 0o1775);
         $stickyCode = <<<'CODE'
         Context::bind('Alpha~Sticky');
         $located = Config::locate();
         $projectsStat = @lstat(rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects');
         $projectStat = @lstat(rtrim(BOOTGLY_STORAGE_DIR, '/') . '/projects/Alpha~Sticky');
         $cacheStat = @lstat($located);

         echo json_encode([
            'located' => $located,
            'projectsMode' => is_array($projectsStat) ? ((int) $projectsStat['mode'] & 0o7777) : -1,
            'projectMode' => is_array($projectStat) ? ((int) $projectStat['mode'] & 0o7777) : -1,
            'cacheMode' => is_array($cacheStat) ? ((int) $cacheStat['mode'] & 0o7777) : -1,
         ]);
         CODE;
         [$stickyData, $stickyStderr] = $spawn("{$lab}/sticky/storage/", $stickyCode);
         chmod("{$lab}/sticky/storage", 0o700);
         yield assert(
            assertion: ($stickyData['located'] ?? null) === "{$lab}/sticky/storage/projects/Alpha~Sticky/cache"
               && ($stickyData['projectsMode'] ?? null) === 0o1775
               && ($stickyData['projectMode'] ?? null) === ($EUID === 0 ? 0o755 : 0o700)
               && ($stickyData['cacheMode'] ?? null) === 0o700
               && $stickyStderr === '',
            description: 'sticky group-writable (1775) kit storage creates storage/projects as 1775 and isolates project cache cleanly without /tmp fallback (' . var_export([$stickyData, $stickyStderr], true) . ')'
         );

         // # 2. Group-writable / POSIX-ACL ancestor: falls back to distinct per-project
         //   /tmp directories AND warns loudly once per root on STDERR
         mkdir("{$lab}/acl/storage", 0o700, true);
         chmod("{$lab}/acl", 0o775);
         $code = <<<'CODE'
         Context::bind('Alpha~ACL');
         $first = Config::locate();
         Config::forget();
         $second = Config::locate();

         Context::bind('Beta~ACL');
         $beta = Config::locate();

         echo json_encode([
            'first' => $first,
            'second' => $second,
            'beta' => $beta,
         ]);
         CODE;
         [$acl, $aclStderr] = $spawn("{$lab}/acl/storage/", $code);
         chmod("{$lab}/acl", 0o700);
         $lines = array_values(array_filter(explode("\n", trim($aclStderr)), static fn (string $line): bool => $line !== ''));
         yield assert(
            assertion: is_string($acl['first'] ?? null)
               && is_string($acl['beta'] ?? null)
               && ($acl['first'] ?? null) === ($acl['second'] ?? null)
               && str_contains((string) ($acl['first'] ?? ''), "/bootgly-{$EUID}/")
               && str_contains((string) ($acl['beta'] ?? ''), "/bootgly-{$EUID}/")
               && $acl['first'] !== $acl['beta']
               && is_dir("{$lab}/acl/storage/projects") === false
               && count($lines) === 2
               && str_contains($lines[0], "{$lab}/acl")
               && str_contains($lines[0], 'group/world-writable')
               && str_contains($lines[0], 'Alpha~ACL')
               && str_contains($lines[1], 'Beta~ACL'),
            description: 'a group-writable ancestor falls back to distinct per-project temporary dirs, creates nothing under the untrusted root, and warns once per root on STDERR (' . var_export([$acl, $lines], true) . ')'
         );
         foreach (['first', 'beta'] as $slot) {
            if (is_string($acl[$slot] ?? null) && str_starts_with($acl[$slot], "{$lab}/") === false) {
               @rmdir($acl[$slot]);
            }
         }

         // # 3. Symlink at storage/projects: refused, warns, creates nothing behind it
         mkdir("{$lab}/sym/storage", 0o700, true);
         mkdir("{$lab}/sym/outside", 0o700, true);
         symlink("{$lab}/sym/outside", "{$lab}/sym/storage/projects");
         $code = <<<'CODE'
         Context::bind('Alpha~Sym');
         echo json_encode(['located' => Config::locate()]);
         CODE;
         [$sym, $symStderr] = $spawn("{$lab}/sym/storage/", $code);
         yield assert(
            assertion: is_string($sym['located'] ?? null)
               && str_starts_with($sym['located'], "{$lab}/") === false
               && is_dir("{$lab}/sym/outside/Alpha~Sym") === false
               && str_contains($symStderr, 'symbolic link'),
            description: 'a symlinked storage/projects directory is never followed and warns on STDERR (' . var_export([$sym, $symStderr], true) . ')'
         );
         if (is_string($sym['located'] ?? null) && str_starts_with($sym['located'], "{$lab}/") === false) {
            @rmdir($sym['located']);
         }
      }
      finally {
         Context::reset();
         Config::forget();
         @chmod("{$lab}/acl", 0o700);
         $purge($lab);
      }
   }
);
