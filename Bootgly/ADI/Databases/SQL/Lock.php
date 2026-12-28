<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL;


use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use function clearstatcache;
use function dirname;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function fflush;
use function file_get_contents;
use function flock;
use function fopen;
use function function_exists;
use function fwrite;
use function getmypid;
use function is_array;
use function is_dir;
use function is_file;
use function preg_match;
use function strlen;
use function strrpos;
use function substr;
use function time;
use function unlink;
use RuntimeException;

use Bootgly\ABI\Context;
use Bootgly\ACI\Process;


/**
 * Local SQL runner lock file.
 *
 * The `.guard` sidecar is persistent by design. It is the reusable advisory
 * `flock()` target that serializes create/reclaim/write critical sections;
 * `release()` removes only the ownership lock file.
 */
class Lock
{
   // * Config
   public private(set) string $file;

   // * Data
   public private(set) bool $locked = false;

   // * Metadata
   // ...


   public function __construct (string $file)
   {
      // * Config
      $this->file = $file;
   }

   /**
    * Acquire the local SQL runner lock.
    *
    * Returns `false` only when another live holder owns the lock. Throws
    * `RuntimeException` naming the failing path when the lock directory,
    * guard file, lock file, or stale lock removal fails for filesystem or
    * permission reasons.
    *
    * @throws RuntimeException When the lock path cannot be created, opened, read, or reclaimed.
    */
   public function acquire (): bool
   {
      $directory = dirname($this->file);
      error_clear_last();
      if (@Context::share($directory) === false) {
         $reason = $this->diagnose();
         throw new RuntimeException("Could not create SQL lock directory {$directory}: {$reason}.");
      }

      $guardFile = "{$this->file}.guard";
      error_clear_last();
      $guard = @fopen($guardFile, 'c');
      if ($guard === false) {
         $reason = $this->diagnose();
         throw new RuntimeException("Could not open SQL lock guard file {$guardFile}: {$reason}.");
      }

      $guarded = false;

      try {
         if (flock($guard, LOCK_EX | LOCK_NB) === false) {
            return false;
         }
         $guarded = true;

         error_clear_last();
         $handle = @fopen($this->file, 'x');
         if ($handle === false) {
            $createReason = $this->diagnose();
            clearstatcache(true, $this->file);
            if (is_file($this->file) === false) {
               // ? Another holder's release() may have unlinked the lock between
               //   fopen('x') and is_file(): retry once before reporting an error
               error_clear_last();
               $handle = @fopen($this->file, 'x');
               if ($handle === false) {
                  $createReason = $this->diagnose();
                  clearstatcache(true, $this->file);
                  if (is_file($this->file) === false) {
                     throw new RuntimeException("Could not create SQL lock file {$this->file}: {$createReason}.");
                  }
               }
            }

            if ($handle === false) {
               if ($this->reclaim() === false) {
                  return false;
               }

               error_clear_last();
               $handle = @fopen($this->file, 'x');
               if ($handle === false) {
                  $recreateReason = $this->diagnose();
                  clearstatcache(true, $this->file);
                  if (is_file($this->file) === false) {
                     error_clear_last();
                     $handle = @fopen($this->file, 'x');
                     if ($handle === false) {
                        $recreateReason = $this->diagnose();
                        clearstatcache(true, $this->file);
                        if (is_file($this->file) === false) {
                           throw new RuntimeException("Could not create SQL lock file {$this->file}: {$recreateReason}.");
                        }

                        return false;
                     }
                  }
                  else {
                     return false;
                  }
               }
            }
         }

         $pid = getmypid();
         $time = time();
         $payload = "pid={$pid}\ntime={$time}\n";
         $length = strlen($payload);
         $written = 0;
         $writeReason = null;

         error_clear_last();
         while ($written < $length) {
            $chunk = @fwrite($handle, $written === 0 ? $payload : substr($payload, $written));
            if ($chunk === false || $chunk === 0) {
               $writeReason = $this->diagnose();
               break;
            }
            $written += $chunk;
         }

         if ($writeReason === null) {
            error_clear_last();
            if (@fflush($handle) === false) {
               $writeReason = $this->diagnose();
            }
         }

         error_clear_last();
         $closed = @fclose($handle);
         if ($writeReason === null && $closed === false) {
            $writeReason = $this->diagnose();
         }

         if ($writeReason !== null) {
            @unlink($this->file);
            clearstatcache(true, $this->file);

            throw new RuntimeException("Could not write SQL lock file {$this->file}: {$writeReason}.");
         }
      }
      finally {
         if ($guarded) {
            flock($guard, LOCK_UN);
         }
         fclose($guard);
      }

      $this->locked = true;

      return true;
   }

   /**
    * Check whether the local SQL runner lock exists.
    */
   public function check (): bool
   {
      return is_file($this->file);
   }

   /**
    * Release the local SQL runner lock.
    */
   public function release (): void
   {
      if ($this->locked && is_file($this->file)) {
         unlink($this->file);
      }

      $this->locked = false;
   }

   /**
    * Reclaim a lock whose writer process no longer exists.
    *
    * @throws RuntimeException When an existing lock file cannot be read or a stale lock file cannot be removed.
    */
   private function reclaim (): bool
   {
      if (is_file($this->file) === false) {
         return false;
      }

      error_clear_last();
      $contents = @file_get_contents($this->file);
      if ($contents === false) {
         clearstatcache(true, $this->file);
         if (is_file($this->file) === true) {
            $reason = $this->diagnose();
            throw new RuntimeException("Could not read SQL lock file {$this->file}: {$reason}.");
         }

         return false;
      }

      // ? Both create (`fopen('x')`) and metadata write run under `.guard` exclusion:
      //   an empty lock file can only come from an aborted write (crash or full disk).
      if ($contents !== '') {
         if (preg_match('/^pid=(\d+)$/m', $contents, $matches) !== 1) {
            return false;
         }

         $pid = (int) $matches[1];
         // ? Fail closed when neither ext-posix nor /proc is usable to prove the holder is gone
         if ($pid > 0 && function_exists('posix_kill') === false && @is_dir('/proc') === false) {
            return false;
         }
         if (Process::check($pid)) {
            return false;
         }
      }

      error_clear_last();
      if (@unlink($this->file) === false) {
         clearstatcache(true, $this->file);
         if (is_file($this->file) === true) {
            $reason = $this->diagnose();
            throw new RuntimeException("Could not remove stale SQL lock file {$this->file}: {$reason}.");
         }

         return false;
      }

      return true;
   }

   /**
    * Extract the concise OS error suffix from the last PHP warning.
    */
   private function diagnose (): string
   {
      $last = error_get_last();
      $message = is_array($last) ? $last['message'] : '';
      if ($message === '') {
         return 'unknown filesystem error';
      }

      $pos = strrpos($message, ': ');

      // :
      return $pos !== false ? substr($message, $pos + 2) : $message;
   }
}
