<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Schedule;


use const BOOTGLY_STORAGE_DIR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use function chmod;
use function clearstatcache;
use function defined;
use function explode;
use function fclose;
use function flock;
use function fopen;
use function fstat;
use function function_exists;
use function hash;
use function is_array;
use function is_dir;
use function is_link;
use function lstat;
use function mkdir;
use function posix_geteuid;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;
use function umask;
use RuntimeException;

use Bootgly\ABI\Context;


/**
 * Per-job advisory file lock for overlap prevention.
 *
 * A non-blocking exclusive `flock` on `Context::locate('schedule/')<safe-id>.lock`;
 * a second holder (e.g. an overlapping worker invocation) fails to acquire and the
 * run is skipped. Same idiom as `ACI/Process/State::lock()`.
 */
final class Lock
{
   // * Data
   /**
    * The lock file path.
    */
   public private(set) string $file;

   // * Metadata
   private string $dir;
   /** @var null|resource */
   private mixed $handle = null;


   /**
    * @throws RuntimeException When the schedule directory cannot be resolved,
    *    fails ancestor/symlink validation, or cannot be created.
    */
   public function __construct (string $id)
   {
      $dir = Context::locate('schedule/');
      if ($dir === '') {
         throw new RuntimeException('Failed to resolve schedule directory: storage directory is not configured.');
      }

      $this->dir = $dir;
      $safe = self::sanitize($id);
      $this->file = "{$dir}{$safe}.lock";

      // ! Ensure the schedule directory exists safely — refuse symlinks and unsafe ancestors
      $this->inspect();

      $dirPath = rtrim($this->dir, '/');
      if (Context::prepare($this->dir) === false) {
         $reason = Context::$reason !== '' ? ': ' . Context::$reason : '';
         throw new RuntimeException("Failed to create schedule directory (unsafe project storage): {$this->dir}{$reason}");
      }
      if (is_dir($this->dir) === false) {
         $previousMask = umask(0077);
         try {
            $created = @mkdir($this->dir, 0700, true);
         }
         finally {
            umask($previousMask);
         }
         clearstatcache(true, $dirPath);
         if ($created === false && (is_link($dirPath) === true || is_dir($this->dir) === false)) {
            throw new RuntimeException("Failed to create schedule directory: {$this->dir}");
         }
      }
      $this->inspect();
   }

   /**
    * Try to acquire an exclusive, non-blocking lock.
    *
    * Returns false when another holder already owns it (overlap).
    *
    * @throws RuntimeException When storage ancestors, schedule directory, or lock file fail validation or cannot be opened.
    */
   public function acquire (): bool
   {
      // ? Always validate storage ancestors and schedule leaf before touching the lock
      $this->inspect();

      if ($this->handle === null) {
         $dirPath = rtrim($this->dir, '/');
         if (Context::prepare($dirPath) === false) {
            $reason = Context::$reason !== '' ? ': ' . Context::$reason : '';
            throw new RuntimeException("Refusing to open schedule lock file under unsafe storage: {$this->file}{$reason}");
         }

         // ! Verify schedule directory is a plain, owner-owned, non-group/world-writable directory before opening or creating lock files
         $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
         clearstatcache(true, $dirPath);
         $dirStat = @lstat($dirPath);
         if (
            is_link($dirPath) === true
            || is_array($dirStat) === false
            || ((int) $dirStat['mode'] & 0170000) !== 0040000
            || ((int) $dirStat['mode'] & 0022) !== 0
            || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
         ) {
            throw new RuntimeException("Refusing to open schedule lock file under unsafe directory: {$this->file}");
         }

         clearstatcache(true, $this->file);
         if (is_link($this->file) === true) {
            throw new RuntimeException("Refusing to open symlinked schedule lock file: {$this->file}");
         }
         $before = @lstat($this->file);
         if (
            is_array($before) === true
            && (
               ((int) $before['mode'] & 0170000) !== 0100000
               || (int) $before['nlink'] !== 1
               || ($EUID >= 0 && (int) $before['uid'] !== $EUID)
            )
         ) {
            throw new RuntimeException("Refusing non-regular, hardlinked, or foreign-owned schedule lock file: {$this->file}");
         }

         $previousMask = umask(0077);
         try {
            $handle = @fopen($this->file, 'a+');
         }
         finally {
            umask($previousMask);
         }
         if ($handle === false) {
            throw new RuntimeException("Failed to open schedule lock file: {$this->file}");
         }

         $opened = @fstat($handle);
         clearstatcache(true, $this->file);
         $named = @lstat($this->file);
         if (
            is_array($opened) === false
            || is_array($named) === false
            || ((int) $opened['mode'] & 0170000) !== 0100000
            || (int) $opened['nlink'] !== 1
            || $opened['dev'] !== $named['dev']
            || $opened['ino'] !== $named['ino']
            || ($EUID >= 0 && (int) $opened['uid'] !== $EUID)
         ) {
            fclose($handle);
            throw new RuntimeException("Refusing non-regular, hardlinked, foreign-owned, or swapped schedule lock file: {$this->file}");
         }

         if (((int) $opened['mode'] & 0777) !== 0600) {
            clearstatcache(true, $dirPath);
            $dirStat = @lstat($dirPath);
            clearstatcache(true, $this->file);
            if (
               is_link($dirPath) === true
               || is_array($dirStat) === false
               || ((int) $dirStat['mode'] & 0170000) !== 0040000
               || ((int) $dirStat['mode'] & 0022) !== 0
               || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
               || is_link($this->file) === true
               || @chmod($this->file, 0600) === false
            ) {
               fclose($handle);
               throw new RuntimeException("Failed to seal schedule lock file permissions: {$this->file}");
            }
            $sealed = @fstat($handle);
            if (
               is_array($sealed) === false
               || ((int) $sealed['mode'] & 0777) !== 0600
               || (int) $sealed['nlink'] !== 1
               || ($EUID >= 0 && (int) $sealed['uid'] !== $EUID)
            ) {
               fclose($handle);
               throw new RuntimeException("Failed to seal schedule lock file permissions: {$this->file}");
            }
         }

         $this->handle = $handle;
      }

      // :
      return flock($this->handle, LOCK_EX | LOCK_NB);
   }

   /**
    * Release the lock, leaving the lock inode in place.
    *
    * The file is deliberately NOT unlinked. Exclusion is keyed to the inode,
    * not to the path: unlinking after unlock lets a concurrent opener keep the
    * old inode while a third process creates and locks a new inode under the
    * same path — so both are told they own the lock, which is the precise
    * outcome this class exists to prevent. Same rationale, and the same cost of
    * one empty file per job id, as `ACI\Process\State::clean()`.
    */
   public function release (): void
   {
      // ?
      if ($this->handle === null) {
         return;
      }

      flock($this->handle, LOCK_UN);
      fclose($this->handle);

      $this->handle = null;
   }

   /**
    * Validate schedule storage ancestors and leaf directory without creating
    * anything on disk.
    *
    * @throws RuntimeException When any storage ancestor or the schedule
    *    directory is unsafe, symlinked, or non-directory.
    */
   private function inspect (): void
   {
      $dirPath = rtrim($this->dir, '/');

      // ? Validate project-scoped storage ancestors read-only (no mkdir)
      if (Context::prepare($dirPath, create: false) === false) {
         $reason = Context::$reason !== '' ? ': ' . Context::$reason : '';
         throw new RuntimeException("Refusing unsafe schedule storage ancestors: {$this->dir}{$reason}");
      }

      // ? Reject symlinked schedule leaf directory
      clearstatcache(true, $dirPath);
      if (is_link($dirPath) === true) {
         throw new RuntimeException("Refusing symlinked schedule directory: {$this->dir}");
      }

      // ? Walk every existing component from BOOTGLY_STORAGE_DIR down to schedule/ (including unmounted)
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         $storage = BOOTGLY_STORAGE_DIR === '/'
            ? '/'
            : rtrim(BOOTGLY_STORAGE_DIR, '/');
         if ($storage !== '') {
            $storagePrefix = $storage === '/' ? '/' : "{$storage}/";
            if ($dirPath === $storage || str_starts_with("{$dirPath}/", $storagePrefix) === true) {
               $steps = [$storage];
               if ($dirPath !== $storage) {
                  $relative = substr($dirPath, strlen($storagePrefix));
                  $current = $storage === '/' ? '' : $storage;
                  foreach (explode('/', $relative) as $segment) {
                     if ($segment === '') {
                        continue;
                     }
                     $current = "{$current}/{$segment}";
                     $steps[] = $current;
                  }
               }

               foreach ($steps as $step) {
                  clearstatcache(true, $step);
                  if (is_link($step) === true) {
                     throw new RuntimeException("Refusing symlinked schedule storage path: {$step}");
                  }
                  $stepStat = @lstat($step);
                  if (is_array($stepStat) === false) {
                     break;
                  }
                  if (((int) $stepStat['mode'] & 0170000) !== 0040000) {
                     throw new RuntimeException("Refusing non-directory schedule storage path: {$step}");
                  }
               }
            }
         }
      }
   }

   /**
    * Map an arbitrary job id to a flat, collision-free lock filename stem.
    *
    * Plain `[A-Za-z0-9_-]{1,200}` ids stay readable as-is; ids carrying
    * slashes, dots, control bytes, empty strings, or excessive length are
    * sanitized and suffixed with a `.`-delimited 16-hex `xxh128` digest so
    * they cannot escape `$dir`, cannot collide with plain ids or sibling
    * sanitized ids (e.g. `reports/daily` vs `reports_daily`), and can never
    * collide with `State`'s `state.json.lock`.
    */
   private static function sanitize (string $id): string
   {
      // ?: Plain safe identifier — keep readable
      if ($id !== '' && strlen($id) <= 200 && preg_match('/^[A-Za-z0-9_-]+$/D', $id) === 1) {
         return $id;
      }

      $stem = (string) (preg_replace('/[^A-Za-z0-9_-]/', '_', $id) ?? 'job');
      if ($stem === '') {
         $stem = 'job';
      }
      if (strlen($stem) > 180) {
         $stem = substr($stem, 0, 180);
      }
      $digest = substr(hash('xxh128', $id), 0, 16);

      // :
      return "{$stem}.{$digest}";
   }
}
