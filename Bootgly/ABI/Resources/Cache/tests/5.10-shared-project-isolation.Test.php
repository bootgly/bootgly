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
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * `Shared` derives its SysV segment key from `Context::identify()`
 * (combining `BOOTGLY_STORAGE_DIR` and `Context::$project`) + effective UID,
 * and exposes `probe()` for eager startup preflight verification.
 */
return new Test(
   description: 'Shared isolates SysV keys per project/storage and supports eager probe() preflight',
   skip: extension_loaded('sysvshm') === false || extension_loaded('sysvsem') === false,
   test: function () {
      $derive = static fn (Shared $Driver): int => (fn (): int => $this->derive())->call($Driver);

      $DriverA = null;
      $DriverB = null;
      $lab = (string) realpath(Temporaries::reserve('shared-project-isolation'));
      chmod($lab, 0o700);

      try {
         // # 1. Two mounted projects in the same kit derive distinct SysV keys
         //   and stay completely isolated across store/fetch/clear
         Context::bind('Alpha~Shared');
         $CacheA = new Cache(['driver' => 'shared', 'size' => 262_144]);
         $DriverA = $CacheA->Driver;
         $keyA = $DriverA instanceof Shared ? $derive($DriverA) : 0;
         $CacheA->store('quota', 'A');

         Context::bind('Beta~Shared');
         $CacheB = new Cache(['driver' => 'shared', 'size' => 262_144]);
         $DriverB = $CacheB->Driver;
         $keyB = $DriverB instanceof Shared ? $derive($DriverB) : 0;
         $betaReadsA = $CacheB->fetch('quota');
         $CacheB->store('quota', 'B');
         $CacheB->clear();

         Context::bind('Alpha~Shared');
         $alphaRaw = crc32(
            "bootgly.shared\0" . Context::identify() . "\0" . posix_geteuid() . "\0"
            . (new ReflectionClass(Shared::class))->getFileName()
         ) & 0x7fffffff;
         $expectedKeyA = $alphaRaw > 0 ? $alphaRaw : 1;
         $alphaAfterBetaClear = $CacheA->fetch('quota');

         yield assert(
            assertion: $keyA > 0 && $keyB > 0 && $keyA !== $keyB
               && $keyA === $expectedKeyA
               && $betaReadsA === null
               && $alphaAfterBetaClear === 'A',
            description: "two projects in the same kit derive distinct EUID-bound SysV keys ({$keyA} vs {$keyB}, expected {$expectedKeyA}) and never share or clear each other's entries"
         );

         // # 2. Distinct BOOTGLY_STORAGE_DIR roots derive distinct SysV keys even when unmounted
         mkdir("{$lab}/storage-a", 0o700, true);
         mkdir("{$lab}/storage-b", 0o700, true);
         $deriveChild = static function (string $storageDir) use ($lab): int {
            $script = 'define("BOOTGLY_STORAGE_DIR", $argv[2]);'
               . ' define("BOOTGLY_WORKING_DIR", $argv[3]);'
               . ' spl_autoload_register(static function (string $c) use ($argv): void {'
               . '    $f = $argv[1] . str_replace("\\\\", "/", $c) . ".php";'
               . '    if (is_file($f)) { require $f; }'
               . ' });'
               . ' $Cache = new Bootgly\ABI\Resources\Cache(["driver" => "shared"]);'
               . ' $Driver = $Cache->Driver;'
               . ' echo (fn (): int => $this->derive())->call($Driver);';
            $out = trim((string) shell_exec(
               escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script)
               . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR)
               . ' ' . escapeshellarg("{$storageDir}/")
               . ' ' . escapeshellarg(BOOTGLY_WORKING_DIR)
            ));

            return (int) $out;
         };
         $storageKeyA = $deriveChild("{$lab}/storage-a");
         $storageKeyB = $deriveChild("{$lab}/storage-b");
         yield assert(
            assertion: $storageKeyA > 0 && $storageKeyB > 0 && $storageKeyA !== $storageKeyB,
            description: "distinct BOOTGLY_STORAGE_DIR values derive distinct SysV keys even with the same BOOTGLY_WORKING_DIR ({$storageKeyA} vs {$storageKeyB})"
         );

         // # 3. Unbooted Shared::derive() never touches Config::locate() or fails on untrusted temp dir
         mkdir("{$lab}/open-tmp", 0o700);
         chmod("{$lab}/open-tmp", 0o777);
         $unbootedScript = 'spl_autoload_register(static function (string $c) use ($argv): void {'
            . ' $f = $argv[1] . str_replace("\\\\", "/", $c) . ".php";'
            . ' if (is_file($f)) { require $f; }'
            . '});'
            . '$Cache = new Bootgly\ABI\Resources\Cache(["driver" => "shared"]);'
            . '$Driver = $Cache->Driver;'
            . 'echo (fn (): int => $this->derive())->call($Driver);';
         $unbootedKey = (int) trim((string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg("sys_temp_dir={$lab}/open-tmp")
            . ' -r ' . escapeshellarg($unbootedScript)
            . ' ' . escapeshellarg(BOOTGLY_ROOT_DIR)
         ));
         chmod("{$lab}/open-tmp", 0o700);
         yield assert(
            assertion: $unbootedKey > 0 && is_dir("{$lab}/open-tmp/bootgly-" . posix_geteuid()) === false,
            description: "unbooted Shared::derive() derives key ({$unbootedKey}) without touching the filesystem"
         );

         // # 4. probe() eagerly attaches a valid segment and eagerly fails on bad SysV permissions
         $probeKey = random_int(0x20000000, 0x6fffffff);
         $ProbeCache = new Cache([
            'driver' => 'shared',
            'segment' => $probeKey,
            'size' => 262_144,
            'permissions' => 0600,
         ]);
         $ProbeDriver = $ProbeCache->Driver;
         $attachedBefore = $ProbeDriver instanceof Shared
            && (fn (): bool => isset($this->Segment))->call($ProbeDriver);
         $attachedAfter = false;
         try {
            if ($ProbeDriver instanceof Shared) {
               $ProbeDriver->probe();
            }
            $attachedAfter = $ProbeDriver instanceof Shared
               && (fn (): bool => isset($this->Segment))->call($ProbeDriver);
         }
         finally {
            if ($ProbeDriver instanceof Shared) {
               $ProbeDriver->destroy();
            }
         }
         yield assert(
            assertion: $attachedBefore === false && $attachedAfter === true,
            description: 'Shared::probe() eagerly attaches the SysV segment and semaphore before any cache read or write'
         );

         // # 5. probe() throws immediately when a pre-existing segment violates permissions
         if (is_file('/proc/sysvipc/shm') === true && is_file('/proc/sysvipc/sem') === true) {
            $badKey = random_int(0x20000000, 0x6fffffff);
            while ($badKey === $probeKey || $badKey === $keyA || $badKey === $keyB) {
               $badKey = random_int(0x20000000, 0x6fffffff);
            }
            $BadShm = shm_attach($badKey, 262_144, 0666);
            $BadSem = sem_get($badKey, 1, 0600, true);
            $probeError = '';
            try {
               $BadCache = new Cache([
                  'driver' => 'shared',
                  'segment' => $badKey,
                  'size' => 262_144,
                  'permissions' => 0600,
               ]);
               $BadDriver = $BadCache->Driver;
               if ($BadDriver instanceof Shared) {
                  $BadDriver->probe();
               }
            }
            catch (RuntimeException $Exception) {
               $probeError = $Exception->getMessage();
            }
            finally {
               if ($BadShm !== false) {
                  shm_remove($BadShm);
               }
               if ($BadSem !== false) {
                  sem_remove($BadSem);
               }
            }
            yield assert(
               assertion: str_contains($probeError, 'SysV shm')
                  && str_contains($probeError, 'unexpected owner or permissions'),
               description: "Shared::probe() fails fast on permission mismatch ({$probeError})"
            );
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
         @chmod("{$lab}/open-tmp", 0o700);
         foreach (['storage-a', 'storage-b', 'open-tmp'] as $sub) {
            @rmdir("{$lab}/{$sub}");
         }
         @rmdir($lab);
      }
   }
);
