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
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;


/**
 * `RateLimit`'s default `shared` store isolates SysV segments and prefixes per
 * mounted project, and surfaces SysV attach/permission failures eagerly at
 * startup / `probe()` rather than returning HTTP 500 on the first live request.
 */
return new Test(
   description: 'RateLimit isolates per-project quotas/segments and fails fast on SysV attach errors',
   skip: extension_loaded('shmop') === false || extension_loaded('sysvsem') === false,

   test: function () {
      $CreateMocks = require __DIR__ . '/0.mock.php';
      $Passthrough = static fn (object $Request, object $Response): object => $Response;
      $ReadCache = static function (RateLimit $RateLimit): Cache {
         $Property = new ReflectionProperty(RateLimit::class, 'Cache');
         $Cache = $Property->getValue($RateLimit);

         return $Cache instanceof Cache
            ? $Cache
            : throw new RuntimeException('RateLimit holds no Cache.');
      };
      $DeriveKey = static fn (Shared $Driver): int
         => (fn (): int => $this->derive())->call($Driver);
      $IsAttached = static fn (Shared $Driver): bool
         => (fn (): bool => isset($this->Segment))->call($Driver);
      $CountFree = static fn (Shared $Driver): int
         => (fn (): int => $this->Segment->free)->call($Driver);
      $Send = static function (RateLimit $RateLimit, string $peer) use ($CreateMocks, $Passthrough): int {
         [$Request, $Response] = $CreateMocks(requestProps: ['peer' => $peer]);
         $Result = $RateLimit->process($Request, $Response, $Passthrough);

         return $Result->code;
      };

      $suffix = bin2hex(random_bytes(8));
      $projectA = "Alpha~RateLimit_{$suffix}";
      $projectB = "Beta~RateLimit_{$suffix}";
      $failProject = "FailFast~RateLimit_{$suffix}";
      $Clock = new Clock(20_000);

      $DriverA = null;
      $DriverB = null;

      try {
         // # 1. Two mounted projects with identical explicit `scope: 'auth-login'`
         //   use distinct prefixes, distinct SysV segments, eager attach (non-root),
         //   and completely independent quotas.
         Context::bind($projectA);
         $LimitA = new RateLimit(
            limit: 2,
            window: 60,
            algorithm: Algorithms::Fixed,
            clock: $Clock,
            scope: 'auth-login',
         );
         $CacheA = $ReadCache($LimitA);
         $DriverA = $CacheA->Driver;
         $attachedBeforeProcessA = $DriverA instanceof Shared && $IsAttached($DriverA);
         $keyA = $DriverA instanceof Shared ? $DeriveKey($DriverA) : 0;

         Context::bind($projectB);
         $LimitB = new RateLimit(
            limit: 2,
            window: 60,
            algorithm: Algorithms::Fixed,
            clock: $Clock,
            scope: 'auth-login',
         );
         $CacheB = $ReadCache($LimitB);
         $DriverB = $CacheB->Driver;
         $attachedBeforeProcessB = $DriverB instanceof Shared && $IsAttached($DriverB);
         $keyB = $DriverB instanceof Shared ? $DeriveKey($DriverB) : 0;

         $codesA = [
            $Send($LimitA, '198.51.100.42'),
            $Send($LimitA, '198.51.100.42'),
            $Send($LimitA, '198.51.100.42'),
         ];
         $codesB = [
            $Send($LimitB, '198.51.100.42'),
            $Send($LimitB, '198.51.100.42'),
            $Send($LimitB, '198.51.100.42'),
         ];

         $nonRoot = function_exists('posix_geteuid') === false || posix_geteuid() !== 0;

         yield assert(
            assertion: $CacheA->Config->prefix === "{$projectA}:ratelimit:"
               && $CacheB->Config->prefix === "{$projectB}:ratelimit:"
               && $keyA > 0
               && $keyB > 0
               && $keyA !== $keyB
               && ($nonRoot === false || ($attachedBeforeProcessA && $attachedBeforeProcessB))
               && $codesA === [200, 200, 429]
               && $codesB === [200, 200, 429],
            description: "two projects with identical scope:'auth-login' isolate prefixes, SysV segments ({$keyA} vs {$keyB}) and quotas"
         );

         // # 2. Global ceilings and shared injected Cache backends also isolate
         //   across mounted projects even with identical explicit scopes.
         $SharedMemory = new Cache([
            'driver' => 'memory',
            'prefix' => 'shared-rl:',
            'clock' => $Clock,
         ]);

         Context::bind($projectA);
         $InjectedA = new RateLimit(
            limit: 10,
            window: 60,
            globalLimit: 1,
            algorithm: Algorithms::Fixed,
            clock: $Clock,
            Cache: $SharedMemory,
            scope: 'auth-login',
            globalScope: 'api-global',
         );
         Context::bind($projectB);
         $InjectedB = new RateLimit(
            limit: 10,
            window: 60,
            globalLimit: 1,
            algorithm: Algorithms::Fixed,
            clock: $Clock,
            Cache: $SharedMemory,
            scope: 'auth-login',
            globalScope: 'api-global',
         );

         $globalCodes = [
            $Send($InjectedA, '203.0.113.1'),
            $Send($InjectedA, '203.0.113.2'),
            $Send($InjectedB, '203.0.113.3'),
            $Send($InjectedB, '203.0.113.4'),
         ];

         yield assert(
            assertion: $globalCodes === [200, 429, 200, 429],
            description: 'shared injected Cache isolates per-project principal and global ceilings for identical explicit scopes'
         );

         // # 3. Eager fail-fast on SysV permission/owner mismatch (no defer to process())
         if (is_file('/proc/sysvipc/shm') === true && is_file('/proc/sysvipc/sem') === true) {
            // 3a: explicit probe() on injected Shared store fails before process()
            $badKey = random_int(0x20000000, 0x6fffffff);
            while ($badKey === $keyA || $badKey === $keyB) {
               $badKey = random_int(0x20000000, 0x6fffffff);
            }
            $BadSHM = shmop_open($badKey, 'c', 0666, 262_144);
            $BadSEM = sem_get($badKey, 1, 0600, true);
            $probeError = '';
            try {
               $InjectedBad = new RateLimit(
                  limit: 5,
                  window: 60,
                  Cache: new Cache([
                     'driver' => 'shared',
                     'segment' => $badKey,
                     'size' => 262_144,
                     'permissions' => 0600,
                  ]),
                  scope: 'probe-fail',
               );
               $InjectedBad->probe();
            }
            catch (RuntimeException $Exception) {
               $probeError = $Exception->getMessage();
            }
            finally {
               if ($BadSHM !== false) {
                  shmop_delete($BadSHM);
               }
               if ($BadSEM !== false) {
                  sem_remove($BadSEM);
               }
            }

            yield assert(
               assertion: str_contains($probeError, 'SysV shm')
                  && str_contains($probeError, 'unexpected owner or permissions'),
               description: "RateLimit::probe() fails fast on SysV permission mismatch ({$probeError})"
            );

            // 3b: default `shared` store fails immediately inside __construct() (non-root)
            if ($nonRoot === true) {
               Context::bind($failProject);
               $PreviewCache = new Cache(['driver' => 'shared']);
               $PreviewDriver = $PreviewCache->Driver;
               $derivedFailKey = $PreviewDriver instanceof Shared ? $DeriveKey($PreviewDriver) : 0;

               $CollidingSHM = $derivedFailKey > 0 ? shmop_open($derivedFailKey, 'c', 0666, 262_144) : false;
               $CollidingSEM = $derivedFailKey > 0 ? sem_get($derivedFailKey, 1, 0600, true) : false;
               $constructError = '';
               try {
                  new RateLimit(limit: 5, window: 60, scope: 'auth-login');
               }
               catch (RuntimeException $Exception) {
                  $constructError = $Exception->getMessage();
               }
               finally {
                  if ($CollidingSHM !== false) {
                     shmop_delete($CollidingSHM);
                  }
                  if ($CollidingSEM !== false) {
                     sem_remove($CollidingSEM);
                  }
               }

               yield assert(
                  assertion: str_contains($constructError, 'SysV shm')
                     && str_contains($constructError, 'unexpected owner or permissions'),
                  description: "new RateLimit() fails fast at construction on default shared-store permission mismatch ({$constructError})"
               );
            }
         }

         // # 4. Missing-extension fail-fast, as any user and as root (which defers the
         //   attach, not this). `-n` loads none, and each leg adds back what it names:
         //   a host that comes from 1.5 has the SysV ones and lacks ext-shmop alone
         if (function_exists('shell_exec')) {
            $noExtScript = <<<'PHP'
            spl_autoload_register(static function (string $class) use ($argv): void {
               $file = $argv[1] . str_replace('\\', '/', $class) . '.php';
               if (is_file($file)) {
                  require $file;
               }
            });
            $error = '';
            try {
               new Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit(limit: 5, window: 60, scope: 'no-ext');
            }
            catch (RuntimeException $Exception) {
               $error = $Exception->getMessage();
            }
            echo "\n", json_encode([
               'shmop' => extension_loaded('shmop'),
               'sysvsem' => extension_loaded('sysvsem'),
               'error' => $error,
            ]);
            PHP;
            $users = ['any user' => ''];
            if (trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes') {
               $users['root'] = 'unshare --user --map-root-user ';
            }
            $legs = ['both' => [], 'ext-shmop' => ['sysvsem', 'sysvshm'], 'ext-sysvsem' => ['shmop', 'sysvshm']];
            foreach ($users as $user => $prefix) {
               foreach ($legs as $missing => $extensions) {
                  $load = '-d extension=posix';
                  foreach ($extensions as $extension) {
                     $load .= " -d extension={$extension}";
                  }
                  $noExtOut = trim((string) shell_exec(
                     "PHP_INI_SCAN_DIR= {$prefix}" . escapeshellarg(PHP_BINARY) . " -n {$load} -d display_startup_errors=0 -r "
                     . escapeshellarg($noExtScript) . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR) . ' 2>&1'
                  ));
                  // ! No answer is a failure: a fatal error prints none
                  $lines = explode("\n", $noExtOut);
                  $noExt = json_decode((string) end($lines), true);
                  // ? Compiled into this PHP: nothing can take them away
                  if (is_array($noExt) && $noExt['shmop'] === true && $noExt['sysvsem'] === true) {
                     yield (new Assertion(description: "Without {$missing}: built into this PHP"))->skip();
                     continue;
                  }

                  yield assert(
                     assertion: is_array($noExt)
                        && str_contains((string) $noExt['error'], 'ext-shmop')
                        && str_contains((string) $noExt['error'], 'ext-sysvsem'),
                     description: "RateLimit fails fast at construction without {$missing}, as {$user} ({$noExtOut})"
                  );
               }
            }
         }

         // # 5. RateLimit::verify() probes deferred instances cleanly and clears verified entries
         $DeferredProp = new ReflectionProperty(RateLimit::class, 'Deferred');
         $DeferredCountProp = new ReflectionProperty(RateLimit::class, 'deferred');
         $savedDeferred = $DeferredProp->getValue(null);
         $savedDeferredCount = $DeferredCountProp->getValue(null);
         $DeferredDriver = null;
         $BadDeferredSHM = false;
         $BadDeferredSEM = false;
         try {
            $verifyKey = random_int(0x20000000, 0x6fffffff);
            while ($verifyKey === $keyA || $verifyKey === $keyB) {
               $verifyKey = random_int(0x20000000, 0x6fffffff);
            }
            $DeferredCache = new Cache([
               'driver' => 'shared',
               'segment' => $verifyKey,
               'size' => 262_144,
               'permissions' => 0600,
            ]);
            $DeferredDriver = $DeferredCache->Driver;
            $DeferredLimit = new RateLimit(
               limit: 5,
               window: 60,
               Cache: $DeferredCache,
               scope: 'deferred-verify',
            );
            $DeferredMap = new WeakMap();
            $DeferredMap[$DeferredLimit] = true;
            $DeferredProp->setValue(null, $DeferredMap);
            $DeferredCountProp->setValue(null, 1);

            $attachedBeforeVerify = $DeferredDriver instanceof Shared && $IsAttached($DeferredDriver);
            RateLimit::verify();
            $attachedAfterVerify = $DeferredDriver instanceof Shared && $IsAttached($DeferredDriver);
            $clearedAfterVerify = isset($DeferredMap[$DeferredLimit]) === false && RateLimit::$deferred === 0;

            yield assert(
               assertion: $attachedBeforeVerify === false
                  && $attachedAfterVerify === true
                  && $clearedAfterVerify === true,
               description: 'RateLimit::verify() probes deferred Shared instances and clears verified entries from WeakMap'
            );

            if (is_file('/proc/sysvipc/shm') === true && is_file('/proc/sysvipc/sem') === true) {
               $badVerifyKey = random_int(0x20000000, 0x6fffffff);
               while ($badVerifyKey === $verifyKey || $badVerifyKey === $keyA || $badVerifyKey === $keyB) {
                  $badVerifyKey = random_int(0x20000000, 0x6fffffff);
               }
               $BadDeferredSHM = shmop_open($badVerifyKey, 'c', 0666, 262_144);
               $BadDeferredSEM = sem_get($badVerifyKey, 1, 0600, true);
               $BadDeferredLimit = new RateLimit(
                  limit: 5,
                  window: 60,
                  Cache: new Cache([
                     'driver' => 'shared',
                     'segment' => $badVerifyKey,
                     'size' => 262_144,
                     'permissions' => 0600,
                  ]),
                  scope: 'deferred-verify-bad',
               );
               $DeferredMap[$BadDeferredLimit] = true;
               $DeferredCountProp->setValue(null, 1);
               $verifyError = '';
               try {
                  RateLimit::verify();
               }
               catch (RuntimeException $Exception) {
                  $verifyError = $Exception->getMessage();
               }

               yield assert(
                  assertion: str_contains($verifyError, 'SysV shm')
                     && str_contains($verifyError, 'unexpected owner or permissions')
                     && isset($DeferredMap[$BadDeferredLimit]) === true
                     && RateLimit::$deferred === 1,
                  description: "RateLimit::verify() propagates SysV permission errors and retains failed deferred entries ({$verifyError})"
               );
            }
         }
         finally {
            $DeferredProp->setValue(null, $savedDeferred);
            $DeferredCountProp->setValue(null, $savedDeferredCount);
            if ($DeferredDriver instanceof Shared) {
               $DeferredDriver->destroy();
            }
            if ($BadDeferredSHM !== false) {
               shmop_delete($BadDeferredSHM);
            }
            if ($BadDeferredSEM !== false) {
               sem_remove($BadDeferredSEM);
            }
         }

         // # 6. Real UID-0 child: default RateLimit defers SysV attach, tracks RateLimit::$deferred,
         //   verifies cleanly on RateLimit::verify(), and throws on a colliding 0666 segment
         if (
            function_exists('shell_exec')
            && is_file('/proc/sysvipc/shm') === true
            && is_file('/proc/sysvipc/sem') === true
            && trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes'
         ) {
            $useIpc = trim((string) shell_exec('unshare --user --map-root-user --ipc true >/dev/null 2>&1 && echo yes')) === 'yes';
            $unshareCmd = $useIpc
               ? 'unshare --user --map-root-user --ipc '
               : 'unshare --user --map-root-user ';
            $uid0Script = <<<'PHP'
            require rtrim($argv[1], "/") . "/autoboot.php";
            use Bootgly\ABI\Context;
            use Bootgly\ABI\Resources\Cache;
            use Bootgly\ABI\Resources\Cache\Drivers\Shared;
            use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;

            $euid = posix_geteuid();
            $ReadCache = static fn (RateLimit $RL): Cache => (new ReflectionProperty(RateLimit::class, "Cache"))->getValue($RL);
            $IsAttached = static fn (Shared $D): bool => (fn (): bool => isset($this->Segment))->call($D);
            $DeriveKey = static fn (Shared $D): int => (fn (): int => $this->derive())->call($D);

            $suffix = $argv[2];
            $DriverOk = null;
            $BadSHM = false;
            $BadSEM = false;
            try {
               Context::bind("Uid0Ok~{$suffix}");
               $deferredBefore = RateLimit::$deferred;
               $Limit = new RateLimit(limit: 5, window: 60, scope: "uid0-defer");
               $DriverOk = $ReadCache($Limit)->Driver;
               $attachedBefore = $DriverOk instanceof Shared && $IsAttached($DriverOk);
               $deferredAfterConstruct = RateLimit::$deferred;

               RateLimit::verify();
               $attachedAfter = $DriverOk instanceof Shared && $IsAttached($DriverOk);
               $deferredAfterVerify = RateLimit::$deferred;

               Context::bind("Uid0Bad~{$suffix}");
               $Preview = (new Cache(["driver" => "shared"]))->Driver;
               $badKey = $Preview instanceof Shared ? $DeriveKey($Preview) : 0;
               $BadSHM = $badKey > 0 ? shmop_open($badKey, 'c', 0666, 262_144) : false;
               $BadSEM = $badKey > 0 ? sem_get($badKey, 1, 0600, true) : false;

               $BadLimit = new RateLimit(limit: 5, window: 60, scope: "uid0-defer");
               $badDriver = $ReadCache($BadLimit)->Driver;
               $badAttachedBefore = $badDriver instanceof Shared && $IsAttached($badDriver);
               $deferredBeforeBadVerify = RateLimit::$deferred;

               $badError = "";
               try {
                  RateLimit::verify();
               }
               catch (RuntimeException $E) {
                  $badError = $E->getMessage();
               }
               $deferredAfterBadVerify = RateLimit::$deferred;

               echo json_encode([
                  "euid" => $euid,
                  "deferredBefore" => $deferredBefore,
                  "attachedBefore" => $attachedBefore,
                  "deferredAfterConstruct" => $deferredAfterConstruct,
                  "attachedAfter" => $attachedAfter,
                  "deferredAfterVerify" => $deferredAfterVerify,
                  "badAttachedBefore" => $badAttachedBefore,
                  "deferredBeforeBadVerify" => $deferredBeforeBadVerify,
                  "badError" => $badError,
                  "deferredAfterBadVerify" => $deferredAfterBadVerify,
               ]);
            }
            finally {
               if ($DriverOk instanceof Shared) {
                  $DriverOk->destroy();
               }
               if ($BadSHM !== false) {
                  shmop_delete($BadSHM);
               }
               if ($BadSEM !== false) {
                  sem_remove($BadSEM);
               }
            }
            PHP;

            $uid0Out = trim((string) shell_exec(
               'env -u BOOTGLY_STORAGE_DIR ' . $unshareCmd . escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($uid0Script)
               . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
               . ' ' . escapeshellarg($suffix)
               . ' 2>&1'
            ));
            $uid0Data = json_decode($uid0Out, true);

            yield assert(
               assertion: is_array($uid0Data)
                  && ($uid0Data['euid'] ?? -1) === 0
                  && ($uid0Data['deferredBefore'] ?? -1) === 0
                  && ($uid0Data['attachedBefore'] ?? true) === false
                  && ($uid0Data['deferredAfterConstruct'] ?? 0) === 1
                  && ($uid0Data['attachedAfter'] ?? false) === true
                  && ($uid0Data['deferredAfterVerify'] ?? -1) === 0
                  && ($uid0Data['badAttachedBefore'] ?? true) === false
                  && ($uid0Data['deferredBeforeBadVerify'] ?? 0) === 1
                  && str_contains((string) ($uid0Data['badError'] ?? ''), 'SysV shm')
                  && str_contains((string) ($uid0Data['badError'] ?? ''), 'unexpected owner or permissions')
                  && ($uid0Data['deferredAfterBadVerify'] ?? 0) === 1,
               description: "UID-0 RateLimit defers SysV attach, tracks RateLimit::\$deferred, verifies cleanly and throws on colliding 0666 segment ({$uid0Out})"
            );
         }

         // # 7. RateLimit::probe() fails with CAPACITY_ERROR on a full live segment,
         //   leaves PROBE_BAND absent, and recovers when TTL entries expire while keeping a sentinel intact
         Context::reset();
         $capKey = random_int(0x20000000, 0x6fffffff);
         while ($capKey === $keyA || $capKey === $keyB) {
            $capKey = random_int(0x20000000, 0x6fffffff);
         }
         $CapClock = new Clock(20_000);
         $CapCache = new Cache([
            'driver' => 'shared',
            'segment' => $capKey,
            'size' => 32_768,
            'permissions' => 0600,
            'clock' => $CapClock,
         ]);
         $CapDriver = $CapCache->Driver;
         try {
            $sentinelStored = $CapCache->store('rl-sentinel', 'alive', 0);
            foreach ([1_024, 256, 64, 1] as $chunkSize) {
               $misses = 0;
               for ($i = 0; $i < 256; $i++) {
                  try {
                     $CapCache->store("rl-full-{$chunkSize}-{$i}", str_repeat('r', $chunkSize), 10);
                     $misses = 0;
                  }
                  catch (RuntimeException) {
                     if (++$misses >= 16) {
                        break;
                     }
                  }
               }
            }
            $FullLimit = new RateLimit(limit: 5, window: 60, Cache: $CapCache, scope: 'probe-capacity-full');
            $fullCode = 0;
            $fullMessage = '';
            try {
               $FullLimit->probe();
            }
            catch (RuntimeException $Exception) {
               $fullCode = $Exception->getCode();
               $fullMessage = $Exception->getMessage();
            }
            $fullBeforeExpiry = $CapDriver instanceof Shared && $CountFree($CapDriver) === 0;

            // @ Same-second repeat probe must throttle reclaim even when an entry is already expired at t=20_000
            $PastCache = new Cache([
               'driver' => 'shared',
               'segment' => $capKey,
               'size' => 32_768,
               'permissions' => 0600,
               'clock' => new Clock(19_989),
            ]);
            $PastDriver = $PastCache->Driver;
            $expiredRenewed = $PastDriver instanceof Shared && $PastDriver->renew('rl-full-1024-0', 1);
            $expiredVisible = $CapCache->fetch('rl-full-1024-0');
            $repeatCode = 0;
            $repeatMessage = '';
            try {
               $FullLimit->probe();
            }
            catch (RuntimeException $Exception) {
               $repeatCode = $Exception->getCode();
               $repeatMessage = $Exception->getMessage();
            }
            $fullAfterRepeat = $CapDriver instanceof Shared && $CountFree($CapDriver) === 0;

            // @ Advance fake clock by 1s (20_001, before remaining entries expire at 20_010)
            //   and verify probe() now reclaims the expired entry
            $CapClock->advance(1);
            $recovered = true;
            $recoverError = '';
            try {
               $FullLimit->probe();
            }
            catch (RuntimeException $Exception) {
               $recovered = false;
               $recoverError = $Exception->getMessage();
            }
            $sentinelAfterRecovery = $CapCache->fetch('rl-sentinel');
            $roomAfterRecovery = $CapDriver instanceof Shared && $CountFree($CapDriver) > 0;

            yield assert(
               assertion: $sentinelStored === true
                  && $fullCode === 1
                  && str_contains($fullMessage, 'Shared-memory capacity exhausted')
                  && $fullBeforeExpiry === true
                  && $expiredRenewed === true
                  && $expiredVisible === null
                  && $repeatCode === 1
                  && str_contains($repeatMessage, 'Shared-memory capacity exhausted')
                  && $fullAfterRepeat === true
                  && $recovered === true
                  && $sentinelAfterRecovery === 'alive'
                  && $roomAfterRecovery === true,
               description: "RateLimit::probe() surfaces CAPACITY_ERROR before expiry, throttles same-second repeat reclaim even with an expired entry, recovers on the next second, keeps permanent sentinel intact, and takes no block for itself ({$fullCode}: {$fullMessage}; repeat={$repeatCode}: {$repeatMessage}; renewed=" . ($expiredRenewed ? '1' : '0') . "; recover={$recoverError})"
            );
         }
         finally {
            if ($CapDriver instanceof Shared) {
               $CapDriver->destroy();
            }
         }
      }
      finally {
         Context::reset();
         if ($DriverA instanceof Shared) {
            $DriverA->destroy();
         }
         if ($DriverB instanceof Shared) {
            $DriverB->destroy();
         }
      }
   }
);
