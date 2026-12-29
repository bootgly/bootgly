<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema;


use const PHP_BINARY;
use function assert;
use function chmod;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getmypid;
use function is_file;
use function is_resource;
use function mkdir;
use function posix_geteuid;
use function proc_close;
use function proc_open;
use function str_contains;
use function stream_get_contents;
use function time;
use function touch;
use function trim;
use function unlink;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Lock;
use Bootgly\ADI\Databases\SQL\Schema\Guard;


return new Test(
   description: 'SQL Lock & Guard: distinguish filesystem/permission errors (with exact path) from active lock contention',
   test: function () {
      $base = Temporaries::reserve('sql-lock-permissions');
      $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
      $SQL = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);

      // ! Obtain a guaranteed-dead PID by spawning and reaping a trivial child process
      $deadPid = 999999;
      $pipes = [];
      $Child = @proc_open(
         [PHP_BINARY, '-r', 'echo getmypid();'],
         [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
         $pipes
      );
      if (is_resource($Child)) {
         $pidText = trim((string) stream_get_contents($pipes[1]));
         fclose($pipes[1]);
         proc_close($Child);
         if ($pidText !== '' && (int) $pidText > 0) {
            $deadPid = (int) $pidText;
         }
      }

      $capture = static function (callable $work): array {
         try {
            return ['value' => $work(), 'error' => null];
         }
         catch (RuntimeException $Exception) {
            return ['value' => null, 'error' => $Exception->getMessage()];
         }
      };

      try {
         // # 1. Lock directory path collides with an existing regular file -> throws naming dir
         $fileAsDir = "{$base}/blocked-dir";
         file_put_contents($fileAsDir, 'not a dir');
         $lockPath = "{$fileAsDir}/App.lock";
         $res = $capture(static fn (): bool => (new Lock($lockPath))->acquire());
         yield assert(
            assertion: $res['error'] !== null
               && str_contains($res['error'], $fileAsDir)
               && str_contains($res['error'], 'already active') === false,
            description: 'Non-directory lock parent throws naming path, never "already active": ' . (string) $res['error']
         );

         // # 2. Genuine active lock (live PID) -> Lock::acquire() returns false, Guard::lock() reports active
         $activeDir = "{$base}/active";
         mkdir($activeDir, 0700, true);
         $activeLock = "{$activeDir}/App.lock";
         $pid = (int) getmypid();
         $now = time();
         file_put_contents($activeLock, "pid={$pid}\ntime={$now}\n");
         $Guard = new Guard($SQL, $SQL->Pool, $SQL->structure()->Dialect, $activeDir, $activeLock, 'Seeder');
         $resAcquire = $capture(static fn (): bool => (new Lock($activeLock))->acquire());
         $resGuard = $capture(static function () use ($Guard): void {
            $Guard->lock();
         });
         yield assert(
            assertion: $resAcquire['value'] === false
               && $resAcquire['error'] === null
               && $resGuard['error'] === 'Seeder lock is already active.',
            description: 'Live PID lock returns false and Guard reports Seeder lock is already active: ' . (string) $resGuard['error']
         );

         // # 3. Stale lock in writable directory is reclaimed and acquired
         file_put_contents($activeLock, "pid={$deadPid}\ntime=1\n");
         $ReclaimLock = new Lock($activeLock);
         $acquired = $ReclaimLock->acquire();
         $ReclaimLock->release();
         yield assert(
            assertion: $acquired === true && is_file($activeLock) === false,
            description: 'Stale lock in writable dir is reclaimed, acquired, and released cleanly'
         );

         if ($isRoot === false) {
            // # 4. Uncreatable lock directory (0500 parent) -> throws naming directory
            $roParent = "{$base}/ro-parent";
            mkdir($roParent, 0500, true);
            $roDir = "{$roParent}/locks";
            $roLock = "{$roDir}/App.lock";
            $resDir = $capture(static fn (): bool => (new Lock($roLock))->acquire());
            chmod($roParent, 0700);
            yield assert(
               assertion: $resDir['error'] !== null
                  && str_contains($resDir['error'], $roDir)
                  && str_contains($resDir['error'], 'Permission denied')
                  && str_contains($resDir['error'], 'already active') === false,
               description: 'Unwritable parent throws naming lock directory and OS reason: ' . (string) $resDir['error']
            );

            // # 5. Unopenable guard file (0500 lock dir, no guard) -> throws naming .guard file
            $roGuardDir = "{$base}/ro-guard";
            mkdir($roGuardDir, 0500, true);
            $roGuardLock = "{$roGuardDir}/App.lock";
            $resGuardFile = $capture(static fn (): bool => (new Lock($roGuardLock))->acquire());
            chmod($roGuardDir, 0700);
            yield assert(
               assertion: $resGuardFile['error'] !== null
                  && str_contains($resGuardFile['error'], "{$roGuardLock}.guard")
                  && str_contains($resGuardFile['error'], 'Permission denied')
                  && str_contains($resGuardFile['error'], 'already active') === false,
               description: 'Unopenable guard throws naming .guard path and OS reason: ' . (string) $resGuardFile['error']
            );

            // # 6. Uncreatable lock file (existing writable guard, 0500 lock dir) -> throws naming .lock file
            $roFileDir = "{$base}/ro-file";
            mkdir($roFileDir, 0700, true);
            $roFileLock = "{$roFileDir}/App.lock";
            touch("{$roFileLock}.guard");
            chmod($roFileDir, 0500);
            $resLockFile = $capture(static fn (): bool => (new Lock($roFileLock))->acquire());
            chmod($roFileDir, 0700);
            yield assert(
               assertion: $resLockFile['error'] !== null
                  && str_contains($resLockFile['error'], $roFileLock)
                  && str_contains($resLockFile['error'], 'Permission denied')
                  && str_contains($resLockFile['error'], 'already active') === false,
               description: 'Uncreatable lock file throws naming .lock path and OS reason: ' . (string) $resLockFile['error']
            );

            // # 7. Unreadable existing lock file (0000) -> throws naming .lock file
            $unreadableDir = "{$base}/unreadable";
            mkdir($unreadableDir, 0700, true);
            $unreadableLock = "{$unreadableDir}/App.lock";
            file_put_contents($unreadableLock, "pid={$deadPid}\ntime=1\n");
            chmod($unreadableLock, 0000);
            $resRead = $capture(static fn (): bool => (new Lock($unreadableLock))->acquire());
            chmod($unreadableLock, 0600);
            yield assert(
               assertion: $resRead['error'] !== null
                  && str_contains($resRead['error'], $unreadableLock)
                  && str_contains($resRead['error'], 'Permission denied')
                  && str_contains($resRead['error'], 'already active') === false,
               description: 'Unreadable lock file throws naming .lock path and OS reason: ' . (string) $resRead['error']
            );

            // # 8. Unremovable stale lock file (dead PID, existing writable guard, 0500 dir) -> throws naming .lock file
            $staleDir = "{$base}/stale-ro";
            mkdir($staleDir, 0700, true);
            $staleLock = "{$staleDir}/App.lock";
            touch("{$staleLock}.guard");
            file_put_contents($staleLock, "pid={$deadPid}\ntime=1\n");
            chmod($staleDir, 0500);
            $resUnlink = $capture(static fn (): bool => (new Lock($staleLock))->acquire());
            chmod($staleDir, 0700);
            @unlink($staleLock);
            yield assert(
               assertion: $resUnlink['error'] !== null
                  && str_contains($resUnlink['error'], $staleLock)
                  && str_contains($resUnlink['error'], 'Permission denied')
                  && str_contains($resUnlink['error'], 'already active') === false,
               description: 'Unremovable stale lock throws naming .lock path and OS reason: ' . (string) $resUnlink['error']
            );
         }
      }
      finally {
         @chmod("{$base}/ro-parent", 0700);
         @chmod("{$base}/ro-guard", 0700);
         @chmod("{$base}/ro-file", 0700);
         @chmod("{$base}/stale-ro", 0700);
         @chmod("{$base}/unreadable/App.lock", 0600);
         remove_recursively($base);
      }
   }
);
