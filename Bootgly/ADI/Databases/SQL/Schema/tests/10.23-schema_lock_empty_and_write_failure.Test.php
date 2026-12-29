<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\LockFullDisk;


use const E_USER_WARNING;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use function assert;
use function chmod;
use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function in_array;
use function is_file;
use function mkdir;
use function posix_geteuid;
use function str_contains;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function strlen;
use function substr;
use function touch;
use function trigger_error;
use function unlink;
use RuntimeException;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL\Lock;


/**
 * Deterministic in-memory stream wrapper simulating full-disk write/flush/close
 * failures on lock files without requiring root privileges or tmpfs mounts.
 */
final class FailingLockStream
{
   // * Config
   public static string $mode = 'ok';

   // * Data
   /** @var array<string,string> */
   public static array $files = [];
   /** @var array<string,bool> */
   public static array $locks = [];

   // * Metadata
   public mixed $context = null;
   private string $path = '';
   private int $position = 0;


   public static function reset (string $mode = 'ok'): void
   {
      self::$mode = $mode;
      self::$files = [];
      self::$locks = [];
   }

   public function stream_open (string $path, string $mode, int $options, null|string &$openedPath): bool
   {
      $this->path = $path;
      $this->position = 0;

      if ($mode === 'x') {
         if (isset(self::$files[$path])) {
            return false;
         }
         self::$files[$path] = '';

         return true;
      }

      if ($mode === 'c') {
         if (isset(self::$files[$path]) === false) {
            self::$files[$path] = '';
         }

         return true;
      }

      if (isset(self::$files[$path]) === false) {
         return false;
      }

      return true;
   }

   public function stream_lock (int $operation): bool
   {
      $mode = $operation & ~LOCK_NB;

      if ($mode === LOCK_UN) {
         self::$locks[$this->path] = false;

         return true;
      }

      if ($mode === LOCK_EX) {
         if (self::$locks[$this->path] ?? false) {
            return false;
         }
         self::$locks[$this->path] = true;

         return true;
      }

      return true;
   }

   public function stream_write (string $data): int|false
   {
      if (self::$mode === 'write-fail') {
         trigger_error('fwrite(): Write of ' . strlen($data) . ' bytes failed with errno=28 No space left on device', E_USER_WARNING);

         return false;
      }

      if (self::$mode === 'short-write') {
         if (self::$files[$this->path] === '') {
            self::$files[$this->path] .= substr($data, 0, 4);

            return 4;
         }
         trigger_error('fwrite(): Write failed with errno=28 No space left on device', E_USER_WARNING);

         return 0;
      }

      self::$files[$this->path] = (self::$files[$this->path] ?? '') . $data;
      $this->position += strlen($data);

      return strlen($data);
   }

   public function stream_read (int $count): string
   {
      $buffer = self::$files[$this->path] ?? '';
      $slice = substr($buffer, $this->position, $count);
      $this->position += strlen($slice);

      return $slice;
   }

   public function stream_eof (): bool
   {
      return $this->position >= strlen(self::$files[$this->path] ?? '');
   }

   public function stream_flush (): bool
   {
      if (self::$mode === 'flush-fail') {
         trigger_error('fflush(): No space left on device', E_USER_WARNING);

         return false;
      }

      return true;
   }

   public function stream_close (): void
   {
   }

   /**
    * @return array<int|string,int>|false
    */
   public function stream_stat (): array|false
   {
      if (isset(self::$files[$this->path]) === false) {
         return false;
      }

      return $this->describe(strlen(self::$files[$this->path]));
   }

   public function unlink (string $path): bool
   {
      if (isset(self::$files[$path]) === false) {
         return false;
      }
      unset(self::$files[$path]);

      return true;
   }

   /**
    * @return array<int|string,int>|false
    */
   public function url_stat (string $path, int $flags): array|false
   {
      if (str_contains($path, '.lock') === false) {
         return $this->describe(0, true);
      }

      if (isset(self::$files[$path]) === false) {
         return false;
      }

      return $this->describe(strlen(self::$files[$path]));
   }

   /**
    * @return array<int|string,int>
    */
   private function describe (int $size, bool $directory = false): array
   {
      $mode = $directory ? 0040755 : 0100644;
      $links = $directory ? 2 : 1;

      return [
         0 => 0, 1 => 0, 2 => $mode, 3 => $links, 4 => 0, 5 => 0, 6 => 0,
         7 => $size, 8 => 0, 9 => 0, 10 => 0, 11 => 4096, 12 => 0,
         'dev' => 0, 'ino' => 0, 'mode' => $mode, 'nlink' => $links, 'uid' => 0, 'gid' => 0, 'rdev' => 0,
         'size' => $size, 'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => 4096, 'blocks' => 0,
      ];
   }
}


return new Test(
   description: 'SQL Lock: cleans up on write/flush/close failure (full disk) and reclaims abandoned 0-byte lock files',
   test: function () {
      $base = Temporaries::reserve('sql-lock-full-disk');
      $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
      $scheme = 'bootglyfullfs';
      if (in_array($scheme, stream_get_wrappers(), true)) {
         stream_wrapper_unregister($scheme);
      }
      stream_wrapper_register($scheme, FailingLockStream::class);

      $capture = static function (callable $action): array {
         try {
            return ['value' => $action(), 'error' => null];
         }
         catch (RuntimeException $Exception) {
            return ['value' => null, 'error' => $Exception->getMessage()];
         }
      };

      try {
         // # 1. Write, partial-write, and flush failures unlink the lock file, keep $locked false, and name the path
         foreach (['write-fail', 'short-write', 'flush-fail'] as $mode) {
            FailingLockStream::reset($mode);
            $path = "{$scheme}://disk/App.lock";
            $Lock = new Lock($path);
            $result = $capture(static fn (): bool => $Lock->acquire());

            yield assert(
               assertion: $result['error'] !== null
                  && str_contains($result['error'], $path)
                  && str_contains($result['error'], 'No space left on device')
                  && isset(FailingLockStream::$files[$path]) === false
                  && $Lock->locked === false,
               description: "Lock::acquire() cleans up and throws naming path on {$mode}: " . (string) $result['error']
            );

            // @ Once space returns, acquiring the same lock path succeeds cleanly
            FailingLockStream::$mode = 'ok';
            $recovered = $Lock->acquire();
            $Lock->release();

            yield assert(
               assertion: $recovered === true && isset(FailingLockStream::$files[$path]) === false,
               description: "Lock::acquire() recovers cleanly after {$mode} once space returns"
            );
         }

         // # 2. Pre-existing 0-byte lock file on real filesystem is reclaimed as abandoned
         $emptyDir = "{$base}/empty";
         mkdir($emptyDir, 0700, true);
         $emptyLock = "{$emptyDir}/App.lock";
         touch($emptyLock);

         $Lock = new Lock($emptyLock);
         $acquired = $Lock->acquire();
         $hasPid = $acquired && is_file($emptyLock) && str_contains((string) file_get_contents($emptyLock), 'pid=');
         $Lock->release();
         clearstatcache(true, $emptyLock);

         yield assert(
            assertion: $acquired === true && $hasPid === true && is_file($emptyLock) === false,
            description: 'Pre-existing 0-byte SQL lock file is reclaimed, written with PID metadata, and released cleanly'
         );

         // # 3. Non-empty corrupt lock file still fails closed and is preserved
         $corruptLock = "{$emptyDir}/Corrupt.lock";
         file_put_contents($corruptLock, "not-a-pid-record\n");
         $Corrupt = new Lock($corruptLock);
         $corruptAcquired = $Corrupt->acquire();

         yield assert(
            assertion: $corruptAcquired === false && is_file($corruptLock) === true,
            description: 'Non-empty lock file without a valid pid= record stays fail-closed'
         );
         @unlink($corruptLock);

         // # 4. Pre-existing 0-byte lock in unwritable directory throws naming the lock path (never "already active")
         if ($isRoot === false) {
            $roDir = "{$base}/empty-ro";
            mkdir($roDir, 0700, true);
            $roLock = "{$roDir}/App.lock";
            touch("{$roLock}.guard");
            touch($roLock);
            chmod($roDir, 0500);
            $res = $capture(static fn (): bool => (new Lock($roLock))->acquire());
            chmod($roDir, 0700);
            @unlink($roLock);

            yield assert(
               assertion: $res['error'] !== null
                  && str_contains($res['error'], $roLock)
                  && str_contains($res['error'], 'Permission denied')
                  && str_contains($res['error'], 'already active') === false,
               description: 'Unremovable 0-byte lock throws naming path and OS reason: ' . (string) $res['error']
            );
         }
      }
      finally {
         if (in_array($scheme, stream_get_wrappers(), true)) {
            stream_wrapper_unregister($scheme);
         }
         @chmod("{$base}/empty-ro", 0700);
         remove_recursively($base);
      }
   }
);
