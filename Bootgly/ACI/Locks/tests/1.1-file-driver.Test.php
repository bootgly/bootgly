<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Locks\Tests\FileDriver;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use function assert;
use function basename;
use function chdir;
use function chmod;
use function count;
use function fclose;
use function fileinode;
use function function_exists;
use function getcwd;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function is_string;
use function mkdir;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_geteuid;
use function proc_close;
use function proc_open;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function stream_get_contents;
use function strlen;
use function symlink;
use function trim;
use function uniqid;
use function unlink;
use function var_export;
use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ACI\Locks;
use Bootgly\ACI\Locks\Driver;
use Bootgly\ACI\Locks\Drivers\File;
use Bootgly\ACI\Schedule\Lock as ScheduleLock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


final class CustomLockDriver extends Driver
{
   /** @var array<string,string> */
   public array $owners = [];


   public function acquire (string $name, string $owner = ''): bool
   {
      if (isset($this->owners[$name])) {
         return false;
      }

      $this->owners[$name] = $owner;

      return true;
   }

   public function release (string $name, string $owner = ''): bool
   {
      if (($this->owners[$name] ?? null) !== $owner) {
         return false;
      }

      unset($this->owners[$name]);

      return true;
   }

   public function check (string $name, string $owner = ''): bool
   {
      return ($this->owners[$name] ?? null) === $owner;
   }
}


final class ThrowingReleaseLockDriver extends Driver
{
   public bool $failOnce = true;
   public int $releaseCalls = 0;
   public bool $serverLocked = false;


   public function acquire (string $name, string $owner = ''): bool
   {
      if ($this->serverLocked) {
         return false;
      }

      $this->serverLocked = true;

      return true;
   }

   public function release (string $name, string $owner = ''): bool
   {
      $this->releaseCalls++;
      if ($this->failOnce) {
         $this->failOnce = false;
         throw new RuntimeException('transient release timeout');
      }

      $this->serverLocked = false;

      return true;
   }

   public function check (string $name, string $owner = ''): bool
   {
      return $this->serverLocked;
   }
}


return new Test(
   description: 'ACI\\Locks (File driver): acquire/check/release, in-process contention, FD cleanup, ancestor/symlink guards, __destruct() fork safety, custom drivers, and Schedule\\Lock interop',
   test: function () {
      $dir = Temporaries::reserve('aci-locks-file');
      $prevProject = Context::$project;
      $prevRoot = Context::$root;

      try {
         // # 1. Two Lock objects of the same name in one process: one acquires, loser's release frees nothing, and failed acquire closes its FD
         $Locks = new Locks(['driver' => 'file', 'path' => $dir]);
         $A = $Locks->fetch('deploy');
         $B = $Locks->fetch('deploy');

         $aFirst = $A->acquire();
         $aAgain = $A->acquire();
         $bContend = $B->acquire();
         $FileDriver = $Locks->Drivers->fetch('file');
         $HandlesProp = new ReflectionProperty(File::class, 'handles');
         $handlesAfterFail = $FileDriver instanceof File ? $HandlesProp->getValue($FileDriver) : [];
         $filePath = $FileDriver instanceof File ? $FileDriver->locate('deploy') : '';
         $openCountAfterBContend = is_array($handlesAfterFail) && isset($handlesAfterFail[$filePath]) && is_array($handlesAfterFail[$filePath])
            ? count($handlesAfterFail[$filePath])
            : -1;
         $aHeld = $A->check();
         $bHeld = $B->check();
         $bRelease = $B->release();
         $aStillHeld = $A->check();
         $C = $Locks->fetch('deploy');
         $cContend = $C->acquire();

         yield assert(
            assertion: $aFirst === true
               && $aAgain === false
               && $bContend === false
               && $openCountAfterBContend === 1
               && $aHeld === true
               && $bHeld === false
               && $bRelease === false
               && $aStillHeld === true
               && $cContend === false,
            description: 'File driver: exactly one Lock acquires, failed acquire closes its FD, re-acquire returns false, and loser release() frees nothing'
         );

         $inode = $filePath !== '' ? fileinode($filePath) : false;

         $aRelease = $A->release();
         $aAfter = $A->check();
         $bAfter = $B->acquire();
         $bAfterCheck = $B->check();
         $bAfterRelease = $B->release();

         yield assert(
            assertion: $aRelease === true
               && $aAfter === false
               && $bAfter === true
               && $bAfterCheck === true
               && $bAfterRelease === true
               && is_file($filePath) === true
               && fileinode($filePath) === $inode,
            description: 'File driver: holder release() frees lock for next waiter while preserving lock file inode'
         );

         $C->release();

         // # 1b. Failed acquire closes FD so unlinking and recreating the lock file cannot cause stale-inode re-acquire
         $UnlinkLocks = new Locks(['driver' => 'file', 'path' => $dir]);
         $U1 = $UnlinkLocks->fetch('unlink-race');
         $U2 = $UnlinkLocks->fetch('unlink-race');
         $u1Acq = $U1->acquire();
         $u2Fail = $U2->acquire();
         $uFile = $FileDriver instanceof File ? $FileDriver->locate('unlink-race') : '';
         if ($uFile !== '') {
            @unlink($uFile);
         }
         $U3 = $UnlinkLocks->fetch('unlink-race');
         $u3Acq = $U3->acquire();
         $U1->release();
         $u2RetryBlocked = $U2->acquire() === false;
         if ($u2RetryBlocked === false) {
            $U2->release();
         }
         $U3->release();

         yield assert(
            assertion: $u1Acq === true && $u2Fail === false && $u3Acq === true && $u2RetryBlocked === true,
            description: 'File driver closes failed flock() descriptor so retry after external unlink cannot lock a stale inode'
         );

         // # 2. Sanitization: slash/dot/empty/newline/>200-byte names stay flat inside $dir and do not collide
         $SlashA = $Locks->fetch('reports/daily');
         $SlashB = $Locks->fetch('reports_daily');
         $Empty = $Locks->fetch('');
         $newlinePath = $FileDriver instanceof File ? $FileDriver->locate("foo\n") : '';
         $plainFooPath = $FileDriver instanceof File ? $FileDriver->locate('foo') : '';
         $longName = str_repeat('a', 210);
         $longPath = $FileDriver instanceof File ? $FileDriver->locate($longName) : '';

         yield assert(
            assertion: $SlashA->acquire() === true
               && $SlashB->acquire() === true
               && $Empty->acquire() === true
               && $FileDriver instanceof File
               && str_ends_with($FileDriver->locate('reports_daily'), '/reports_daily.lock')
               && $FileDriver->locate('reports/daily') !== $FileDriver->locate('reports_daily')
               && $newlinePath !== $plainFooPath
               && str_contains($newlinePath, "\n") === false
               && strlen(basename($longPath)) <= 205
               && $longPath !== "{$dir}/{$longName}.lock",
            description: 'File driver: sanitized lock names (slashes, empty, trailing newline, >200 bytes) stay flat and never collide'
         );

         $SlashA->release();
         $SlashB->release();
         $Empty->release();

         // # 3. Rolling-upgrade interop with Schedule\Lock on isolated Context root (never writes real storage/schedule/)
         Context::bind('locks_interop', "{$dir}/storage/");
         $CtxConfig = new Locks\Config();
         $id = 'interop_' . uniqid('', false);
         $Schedule = new ScheduleLock($id);
         $ScheduleLocks = new Locks([
            'driver' => 'file',
            'path' => rtrim(Context::locate('schedule/'), '/'),
         ]);
         $Named = $ScheduleLocks->fetch($id);

         $schedAcquired = $Schedule->acquire();
         $schedCheckWhileHeld = $Schedule->check();
         $namedBlocked = $Named->acquire();
         $namedRelease = $Named->release();
         $namedStillBlocked = $Named->acquire();
         $Schedule->release();
         $schedCheckAfterRelease = $Schedule->check();
         $namedAcquired = $Named->acquire();
         $schedBlocked = $Schedule->acquire();
         $Named->release();

         @unlink($Schedule->file);

         yield assert(
            assertion: $CtxConfig->prefix === 'locks_interop:'
               && str_contains($Schedule->file, "{$dir}/storage/schedule/")
               && $schedAcquired === true
               && $schedCheckWhileHeld === true
               && $namedBlocked === false
               && $namedRelease === false
               && $namedStillBlocked === false
               && $schedCheckAfterRelease === false
               && $namedAcquired === true
               && $schedBlocked === false,
            description: 'Schedule\\Lock (including check()) and ACI\\Locks File driver share isolated schedule/<id>.lock and Config picks up Context prefix'
         );

         // # 4. Ancestor validation outside BOOTGLY_STORAGE_DIR (world-writable parent, symlinked parent, Context::$root symlink) + UID-scoped temp fallback
         $worldParent = "{$dir}/world_parent";
         mkdir($worldParent, 0777, true);
         chmod($worldParent, 0777);
         $worldRefused = false;
         try {
            (new Locks(['driver' => 'file', 'path' => "{$worldParent}/leaf"]))->fetch('billing')->acquire();
         }
         catch (RuntimeException) {
            $worldRefused = true;
         }
         finally {
            chmod($worldParent, 0700);
         }

         $symTarget = "{$dir}/real_target";
         mkdir($symTarget, 0700, true);
         $symParent = "{$dir}/sym_parent";
         symlink($symTarget, $symParent);
         $symParentRefused = false;
         try {
            (new Locks(['driver' => 'file', 'path' => "{$symParent}/locks"]))->fetch('job')->acquire();
         }
         catch (RuntimeException) {
            $symParentRefused = true;
         }

         $ctxSymSub = "{$dir}/storage/sub_link";
         symlink($symTarget, $ctxSymSub);
         $ctxSymRefused = false;
         try {
            (new Locks(['driver' => 'file', 'path' => "{$ctxSymSub}/locks"]))->fetch('job')->acquire();
         }
         catch (RuntimeException) {
            $ctxSymRefused = true;
         }

         // `..` traversal over a symlinked ancestor ($popped loop) must be refused
         $dotdotSymRefused = false;
         try {
            (new Locks(['driver' => 'file', 'path' => "{$symParent}/../real_target"]))->fetch('job')->acquire();
         }
         catch (RuntimeException) {
            $dotdotSymRefused = true;
         }

         // Non-sticky group-writable (0770) ancestor must be refused
         $groupParent = "{$dir}/group_parent";
         mkdir($groupParent, 0770, true);
         chmod($groupParent, 0770);
         $groupRefused = false;
         try {
            (new Locks(['driver' => 'file', 'path' => "{$groupParent}/leaf"]))->fetch('job')->acquire();
         }
         catch (RuntimeException) {
            $groupRefused = true;
         }
         finally {
            chmod($groupParent, 0700);
         }

         // NUL byte in path must be refused
         $nulRefused = false;
         try {
            (new Locks(['driver' => 'file', 'path' => "{$dir}/bad\0path"]))->fetch('job')->acquire();
         }
         catch (RuntimeException) {
            $nulRefused = true;
         }

         // Relative lock path under $dir resolves via getcwd() and succeeds
         $prevCwd = getcwd();
         $relAccepted = false;
         if (is_string($prevCwd) && @chdir($dir)) {
            try {
               $RelLock = (new Locks(['driver' => 'file', 'path' => 'rel-locks']))->fetch('rel');
               $relAccepted = $RelLock->acquire() === true && $RelLock->release() === true;
            }
            finally {
               @chdir($prevCwd);
            }
         }

         $uidTempScoped = true;
         if (function_exists('proc_open') && function_exists('posix_geteuid')) {
            $euid = posix_geteuid();
            $boot = var_export(BOOTGLY_ROOT_BASE . '/Bootgly/ACI/Locks/Config.php', true);
            $ctxFile = var_export(BOOTGLY_ROOT_BASE . '/Bootgly/ABI/Context.php', true);
            $code = "require {$ctxFile}; require {$boot}; echo (new Bootgly\\ACI\\Locks\\Config())->path;";
            $proc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $code],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $pipes
            );
            if (is_resource($proc)) {
               $out = trim((string) stream_get_contents($pipes[1]));
               fclose($pipes[1]);
               fclose($pipes[2]);
               proc_close($proc);
               $uidTempScoped = str_ends_with($out, "/bootgly-locks-{$euid}");
            }
         }

         yield assert(
            assertion: $worldRefused === true
               && is_dir("{$worldParent}/leaf") === false
               && $symParentRefused === true
               && is_dir("{$symTarget}/locks") === false
               && $ctxSymRefused === true
               && $dotdotSymRefused === true
               && $groupRefused === true
               && is_dir("{$groupParent}/leaf") === false
               && $nulRefused === true
               && $relAccepted === true
               && $uidTempScoped === true,
            description: 'File driver refuses world/group-writable, symlinked, ..-over-symlink, and NUL paths before mkdir(), accepts relative paths, and Config temp fallback is UID-scoped'
         );

         // # 5. Lock::__destruct() releases on GC, preserves parent lock across pcntl_fork(), and retries cleanup in child after throwing release()
         $AutoLock = $Locks->fetch('destruct-auto');
         $autoAcq = $AutoLock->acquire();
         unset($AutoLock);
         $AfterAuto = $Locks->fetch('destruct-auto');
         $afterAutoAcq = $AfterAuto->acquire();
         $AfterAuto->release();

         $forkParentSafe = true;
         $forkThrowDestructCleaned = true;
         if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
            $ParentLock = $Locks->fetch('fork-parent');
            $ParentLock->acquire();
            $childPid = pcntl_fork();
            if ($childPid === 0) {
               // Child destroys inherited Lock without acquiring -> MUST NOT unlock parent!
               unset($ParentLock);
               exit(0);
            }
            if ($childPid > 0) {
               pcntl_waitpid($childPid, $status);
               $Rival = $Locks->fetch('fork-parent');
               $forkParentSafe = $Rival->acquire() === false && $ParentLock->check() === true;
               $ParentLock->release();
            }

            // Lock constructed in parent, acquired in child, explicit release() throws -> child __destruct() MUST retry release()
            $FlakyLocks = new Locks(['driver' => 'flaky']);
            $FlakyLocks->Drivers->register('flaky', ThrowingReleaseLockDriver::class);
            /** @var ThrowingReleaseLockDriver $FlakyDriver */
            $FlakyDriver = $FlakyLocks->Drivers->fetch('flaky');
            $ForkThrowLock = $FlakyLocks->fetch('fork-throw');
            $childPid2 = pcntl_fork();
            if ($childPid2 === 0) {
               $ForkThrowLock->acquire();
               try {
                  $ForkThrowLock->release();
               }
               catch (RuntimeException) {
                  // Expected transient failure
               }
               unset($ForkThrowLock);
               exit($FlakyDriver->releaseCalls === 2 && $FlakyDriver->serverLocked === false ? 0 : 1);
            }
            if ($childPid2 > 0) {
               pcntl_waitpid($childPid2, $status2);
               $forkThrowDestructCleaned = $status2 === 0;
            }
         }

         yield assert(
            assertion: $autoAcq === true
               && $afterAutoAcq === true
               && $forkParentSafe === true
               && $forkThrowDestructCleaned === true,
            description: 'Lock::__destruct() auto-releases owned locks, never unlocks parent locks in forked children, and still cleans up child-acquired locks after a throwing release()'
         );

         // # 6. Custom driver registration, default Drivers::check() with no args, and unknown driver refusal
         $Custom = new Locks(['driver' => 'custom']);
         $Custom->Drivers->register('custom', CustomLockDriver::class);
         $X = $Custom->fetch('task');
         $Y = $Custom->fetch('task');

         $unknownRefused = false;
         try {
            (new Locks(['driver' => 'nonexistent']))->fetch('x');
         }
         catch (InvalidArgumentException) {
            $unknownRefused = true;
         }

         yield assert(
            assertion: $Custom->Drivers->check() === true
               && $Custom->Drivers->check('custom') === true
               && $Custom->Drivers->check('nonexistent') === false
               && $X->acquire() === true
               && $Y->acquire() === false
               && $Y->release() === false
               && $X->check() === true
               && $X->release() === true
               && $Y->acquire() === true
               && $Y->release() === true
               && $unknownRefused === true,
            description: 'Drivers::register() plugs custom drivers, Drivers::check() honors default driver name, and unknown drivers throw InvalidArgumentException'
         );
      }
      finally {
         Context::bind($prevProject, $prevRoot);
         remove_recursively($dir);
      }
   }
);
