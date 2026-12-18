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
use const JSON_FORCE_OBJECT;
use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const LOCK_UN;
use const PHP_EOL;
use const STDERR;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function defined;
use function error_log;
use function explode;
use function fclose;
use function file_get_contents;
use function flock;
use function fopen;
use function fstat;
use function function_exists;
use function fwrite;
use function is_array;
use function is_dir;
use function is_int;
use function is_link;
use function is_numeric;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function lstat;
use function max;
use function mkdir;
use function posix_geteuid;
use function random_bytes;
use function rename;
use function rtrim;
use function str_starts_with;
use function strlen;
use function substr;
use function umask;
use function unlink;
use function usleep;
use JsonException;
use RuntimeException;
use stdClass;

use Bootgly\ABI\Context;
use Bootgly\ABI\IO\FS\File;


/**
 * Last-run persistence for scheduled jobs.
 *
 * A JSON map `id => unix-timestamp` at `Context::locate('schedule/')state.json`
 * (per-project `storage/projects/<scope>/schedule/state.json` when mounted,
 * kit-level `storage/schedule/state.json` when unmounted), used by the catch-up
 * policy to detect missed runs. Construction is strictly read-only (no
 * directory or lock file is created); updates lazily prepare the directory,
 * serialize via an exclusive `flock` on `state.json.lock`, re-read the on-disk
 * map as the single source of truth, and persist atomically via
 * `ABI\IO\FS\File::replace()`, with a sibling `state.json.bak` backup for
 * corruption recovery.
 */
final class State
{
   // * Data
   /**
    * The state file path.
    */
   public private(set) string $file;

   // * Metadata
   private string $dir;
   private string $lock;
   private string $backup;
   /** @var array<string,int> */
   private array $runs;


   /**
    * @throws RuntimeException When the schedule directory cannot be resolved,
    *    when storage ancestors or `schedule/` are unsafe/symlinked/foreign-owned,
    *    when `state.json.lock` is hardlinked/foreign-owned, or when `state.json` is
    *    symlinked/non-regular or corrupt with no valid backup.
    */
   public function __construct ()
   {
      $dir = Context::locate('schedule/');
      if ($dir === '') {
         throw new RuntimeException('Failed to resolve schedule directory: BOOTGLY_STORAGE_DIR is not defined.');
      }

      $this->dir = $dir;
      $this->file = "{$dir}state.json";
      $this->lock = "{$dir}state.json.lock";
      $this->backup = "{$dir}state.json.bak";

      // @ Read-only load — never create directories or lock files on construction
      $this->runs = $this->read();
   }

   /**
    * Last-run timestamp for a job (0 if it never ran).
    */
   public function fetch (string $id): int
   {
      // :
      return $this->runs[$id] ?? 0;
   }

   /**
    * Record a job's last-run timestamp atomically under an exclusive lock.
    *
    * Lazily creates the state directory on first write, re-reads the on-disk
    * map inside the lock as the single source of truth (never resurrecting
    * externally removed jobs or regressing timestamps), and replaces
    * `state.json` atomically so concurrent workers never overwrite each
    * other's records.
    *
    * @throws RuntimeException When creating the directory, locking, reading
    *    corrupt state without backup, encoding, or persisting fails.
    */
   public function update (string $id, int $timestamp): void
   {
      // ! Ensure the state directory exists safely — refuse symlinks and unsafe ancestors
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

      // ! Acquire an exclusive lock on a private 0600 lock inode (retrying across concurrent inode rotations)
      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      $handle = null;

      for ($rotation = 0; $rotation < 5; $rotation++) {
         // ! Verify schedule directory is a plain, owner-owned, non-group/world-writable directory before touching lock files
         clearstatcache(true, $dirPath);
         $dirStat = @lstat($dirPath);
         if (
            is_link($dirPath) === true
            || is_array($dirStat) === false
            || ((int) $dirStat['mode'] & 0170000) !== 0040000
            || ((int) $dirStat['mode'] & 0022) !== 0
            || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
         ) {
            throw new RuntimeException("Refusing unsafe schedule directory: {$this->dir}");
         }

         // ! Serialize concurrent writers on a dedicated 0600 lock file (never following symlinks, hardlinks, or foreign owners)
         clearstatcache(true, $this->lock);
         $before = @lstat($this->lock);
         if (
            is_link($this->lock) === true
            || (
               is_array($before) === true
               && (
                  ((int) $before['mode'] & 0170000) !== 0100000
                  || (int) $before['nlink'] > 1
                  || ($EUID >= 0 && (int) $before['uid'] !== $EUID)
               )
            )
         ) {
            throw new RuntimeException("Refusing symlinked, non-regular, hardlinked, or foreign-owned schedule state lock file: {$this->lock}");
         }
         if (is_array($before) === true && (int) $before['nlink'] === 0) {
            continue;
         }

         $created = $before === false;
         $previousMask = umask(0077);
         try {
            $candidate = $created
               ? @fopen($this->lock, 'x+b')
               : @fopen($this->lock, 'r+b');
            if ($candidate === false && $created === true) {
               clearstatcache(true, $this->lock);
               if (is_link($this->lock) === false && @lstat($this->lock) !== false) {
                  $created = false;
                  $candidate = @fopen($this->lock, 'r+b');
               }
            }
         }
         finally {
            umask($previousMask);
         }
         if ($candidate === false) {
            if ($created === false) {
               clearstatcache(true, $this->lock);
               if (is_link($this->lock) === false && @lstat($this->lock) === false) {
                  continue;
               }
            }
            throw new RuntimeException("Failed to open schedule state lock file: {$this->lock}");
         }

         $opened = @fstat($candidate);
         clearstatcache(true, $this->lock);
         $named = @lstat($this->lock);
         if (
            is_array($opened) === false
            || ((int) $opened['mode'] & 0170000) !== 0100000
            || (int) $opened['nlink'] > 1
            || ($EUID >= 0 && (int) $opened['uid'] !== $EUID)
         ) {
            fclose($candidate);
            throw new RuntimeException("Refusing non-regular, hardlinked, foreign-owned, or swapped schedule state lock file: {$this->lock}");
         }
         if (
            is_array($named) === false
            || (int) $opened['nlink'] !== 1
            || $opened['dev'] !== $named['dev']
            || $opened['ino'] !== $named['ino']
         ) {
            fclose($candidate);
            continue;
         }

         // ! Clamp a newly created lock inode to 0600 (default POSIX ACLs can override umask(0077))
         if ($created === true) {
            $rotated = false;
            $opened = $this->seal($candidate, $this->lock, $EUID, $rotated);
            if ($opened === null) {
               fclose($candidate);
               if ($rotated === true) {
                  continue;
               }
               throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
            }
         }

         $candidateLocked = false;
         try {
            // ? Probe non-blocking LOCK_EX before sealing an exposed lock file so a foreign UID holding O_RDONLY + LOCK_EX cannot stall update() or poison read()
            if (((int) $opened['mode'] & 0077) !== 0) {
               $rotated = false;
               for ($attempt = 0; $attempt < 6; $attempt++) {
                  if (@flock($candidate, LOCK_EX | LOCK_NB) === true) {
                     $candidateLocked = true;
                     break;
                  }
                  clearstatcache(true, $this->lock);
                  $namedNow = @lstat($this->lock);
                  if (
                     is_array($namedNow) === false
                     || $namedNow['dev'] !== $opened['dev']
                     || $namedNow['ino'] !== $opened['ino']
                  ) {
                     $rotated = true;
                     break;
                  }
                  if ($attempt < 5) {
                     usleep(10_000);
                  }
               }
               if ($rotated === true) {
                  continue;
               }
               if ($candidateLocked === false) {
                  throw new RuntimeException("Refusing to seal contended exposed schedule lock: {$this->lock}");
               }
            }

            if ($candidateLocked === false) {
               if (@flock($candidate, LOCK_EX) === false) {
                  throw new RuntimeException("Failed to lock schedule state file: {$this->lock}");
               }
               $candidateLocked = true;
            }

            // ? Verify the locked descriptor still matches the live lock path (a concurrent writer may have rotated an exposed inode)
            clearstatcache(true, $this->lock);
            $current = @lstat($this->lock);
            $held = @fstat($candidate);
            if (
               is_array($current) === false
               || is_array($held) === false
               || (int) $held['nlink'] === 0
               || $current['dev'] !== $held['dev']
               || $current['ino'] !== $held['ino']
            ) {
               continue;
            }
            if (
               is_link($this->lock) === true
               || ((int) $held['mode'] & 0170000) !== 0100000
               || (int) $held['nlink'] > 1
               || ($EUID >= 0 && (int) $held['uid'] !== $EUID)
            ) {
               throw new RuntimeException("Refusing non-regular, hardlinked, foreign-owned, or swapped schedule state lock file: {$this->lock}");
            }

            // ! Replace an exposed lock inode atomically with a brand-new 0600 sibling inode so any retained foreign O_RDONLY fd is stranded on the unlinked old inode
            if (((int) $held['mode'] & 0077) !== 0) {
               clearstatcache(true, $dirPath);
               $dirStat = @lstat($dirPath);
               clearstatcache(true, $this->lock);
               $liveLock = @lstat($this->lock);
               if (
                  is_link($dirPath) === true
                  || is_array($dirStat) === false
                  || ((int) $dirStat['mode'] & 0170000) !== 0040000
                  || ((int) $dirStat['mode'] & 0022) !== 0
                  || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
                  || is_link($this->lock) === true
                  || is_array($liveLock) === false
                  || $liveLock['dev'] !== $held['dev']
                  || $liveLock['ino'] !== $held['ino']
               ) {
                  throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
               }

               $nonce = bin2hex(random_bytes(8));
               $tmp = "{$this->lock}.seal-{$nonce}";
               $previousMask = umask(0077);
               try {
                  $newHandle = @fopen($tmp, 'x+b');
               }
               finally {
                  umask($previousMask);
               }
               if ($newHandle === false) {
                  throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
               }

               $fresh = $this->seal($newHandle, $tmp, $EUID);
               if (
                  $fresh === null
                  || @flock($newHandle, LOCK_EX | LOCK_NB) === false
               ) {
                  fclose($newHandle);
                  @unlink($tmp);
                  throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
               }

               if (@rename($tmp, $this->lock) === false) {
                  @flock($newHandle, LOCK_UN);
                  fclose($newHandle);
                  @unlink($tmp);
                  throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
               }

               // @ Unlock and close the old exposed inode, switching ownership to the freshly sealed 0600 inode
               @flock($candidate, LOCK_UN);
               fclose($candidate);
               $candidate = $newHandle;
               $candidateLocked = true;

               clearstatcache(true, $this->lock);
               $current = @lstat($this->lock);
               $held = @fstat($candidate);
               if (
                  is_array($current) === false
                  || is_array($held) === false
                  || $current['dev'] !== $held['dev']
                  || $current['ino'] !== $held['ino']
               ) {
                  continue;
               }
            }
            elseif (((int) $held['mode'] & 0777) !== 0600) {
               clearstatcache(true, $dirPath);
               $dirStat = @lstat($dirPath);
               clearstatcache(true, $this->lock);
               if (
                  is_link($dirPath) === true
                  || is_array($dirStat) === false
                  || ((int) $dirStat['mode'] & 0170000) !== 0040000
                  || ((int) $dirStat['mode'] & 0022) !== 0
                  || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
                  || is_link($this->lock) === true
                  || @chmod($this->lock, 0600) === false
               ) {
                  throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
               }
               $sealed = @fstat($candidate);
               if (
                  is_array($sealed) === false
                  || ((int) $sealed['mode'] & 0777) !== 0600
                  || (int) $sealed['nlink'] !== 1
                  || ($EUID >= 0 && (int) $sealed['uid'] !== $EUID)
               ) {
                  throw new RuntimeException("Failed to seal schedule state lock file permissions: {$this->lock}");
               }
            }

            $handle = $candidate;
            break;
         }
         finally {
            if ($handle !== $candidate) {
               if ($candidateLocked === true) {
                  @flock($candidate, LOCK_UN);
               }
               fclose($candidate);
            }
         }
      }

      if ($handle === null) {
         throw new RuntimeException("Refusing non-regular, hardlinked, foreign-owned, or swapped schedule state lock file: {$this->lock}");
      }

      try {
         // @ Re-read current on-disk state as the single source of truth
         $runs = $this->load(quarantine: true);
         $runs[$id] = max($runs[$id] ?? 0, $timestamp);

         try {
            $encoded = json_encode($runs, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
         }
         catch (JsonException $Exception) {
            throw new RuntimeException(
               "Failed to encode schedule state: {$Exception->getMessage()}",
               0,
               $Exception
            );
         }

         $File = new File($this->file);
         if ($File->replace($encoded) === false) {
            throw new RuntimeException("Failed to persist schedule state file: {$this->file}");
         }

         // ! Primary state is durable now; keep in-memory runs in sync before backup
         $this->runs = $runs;

         // ! Keep an atomic backup copy so external corruption of state.json never wipes catch-up history
         $Backup = new File($this->backup);
         if ($Backup->replace($encoded, durable: false) === false) {
            throw new RuntimeException("Failed to persist schedule state backup file: {$this->backup}");
         }
      }
      finally {
         @flock($handle, LOCK_UN);
         fclose($handle);
      }
   }

   /**
    * Read the state file under a shared lock into the in-memory map without
    * creating missing directories or lock files.
    *
    * Skips the blocking `LOCK_SH` whenever the lock file has group/world
    * permission bits (where another local UID could hold an `O_RDONLY` fd with
    * `flock(LOCK_EX)`, even after `schedule/` itself is tightened to `0700`);
    * atomic `File::replace()` still guarantees complete reads.
    *
    * @return array<string,int>
    *
    * @throws RuntimeException When storage ancestors or `schedule/` are
    *    unsafe/symlinked/foreign-owned, when `state.json.lock` is
    *    hardlinked/foreign-owned, or when `state.json` is symlinked/non-regular
    *    or corrupt with no valid backup.
    */
   private function read (): array
   {
      // ? Never traverse symlinked, non-directory, or unsafe storage ancestors during read-only load
      $this->inspect();

      // ? Verify existing schedule/ is a plain, owner-owned, non-group/world-writable directory without creating it
      $dirPath = rtrim($this->dir, '/');
      clearstatcache(true, $dirPath);
      $dirStat = @lstat($dirPath);
      if ($dirStat === false) {
         return [];
      }
      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      if (
         ((int) $dirStat['mode'] & 0170000) !== 0040000
         || ((int) $dirStat['mode'] & 0022) !== 0
         || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
      ) {
         throw new RuntimeException("Refusing unsafe schedule directory: {$this->dir}");
      }

      // ? Never follow symlinks or read non-regular state files (FIFO/device/dir)
      clearstatcache(true, $this->file);
      $fileStat = @lstat($this->file);
      if (
         is_link($this->file) === true
         || (is_array($fileStat) === true && ((int) $fileStat['mode'] & 0170000) !== 0100000)
      ) {
         throw new RuntimeException("Refusing symlinked or non-regular schedule state file: {$this->file}");
      }

      for ($attempt = 0; $attempt < 5; $attempt++) {
         clearstatcache(true, $this->lock);
         $lockStat = @lstat($this->lock);

         // ? Neither state nor lock file exists yet — fresh directory
         if ($attempt === 0 && $fileStat === false && $lockStat === false) {
            return [];
         }

         // ? Lock file absent, symlinked, or non-regular — File::replace() guarantees atomic complete reads without mutating disk
         if (
            is_link($this->lock) === true
            || is_array($lockStat) === false
            || ((int) $lockStat['mode'] & 0170000) !== 0100000
         ) {
            return $this->load(quarantine: false);
         }

         // ? Refuse hardlinked or foreign-owned lock file before opening or locking so another UID cannot stall read()
         if (
            (int) $lockStat['nlink'] > 1
            || ($EUID >= 0 && (int) $lockStat['uid'] !== $EUID)
         ) {
            throw new RuntimeException("Refusing hardlinked or foreign-owned schedule state lock file: {$this->lock}");
         }
         if ((int) $lockStat['nlink'] === 0) {
            continue;
         }

         $handle = @fopen($this->lock, 'r');
         if ($handle === false) {
            // : Unreadable lock file — atomic replace guarantees complete reads
            return $this->load(quarantine: false);
         }

         $openedLock = @fstat($handle);
         if (
            is_array($openedLock) === true
            && (
               (int) $openedLock['nlink'] > 1
               || ($EUID >= 0 && (int) $openedLock['uid'] !== $EUID)
            )
         ) {
            fclose($handle);

            throw new RuntimeException("Refusing hardlinked or foreign-owned schedule state lock file: {$this->lock}");
         }
         if (
            is_array($openedLock) === false
            || ((int) $openedLock['mode'] & 0170000) !== 0100000
            || (int) $openedLock['nlink'] !== 1
            || $openedLock['dev'] !== $lockStat['dev']
            || $openedLock['ino'] !== $lockStat['ino']
         ) {
            fclose($handle);

            continue;
         }

         // ? Skip blocking LOCK_SH whenever the lock file has group/world permissions another UID could hold LOCK_EX on
         if (
            ((int) $lockStat['mode'] & 0077) !== 0
            || ((int) $openedLock['mode'] & 0077) !== 0
         ) {
            fclose($handle);

            return $this->load(quarantine: false);
         }

         try {
            @flock($handle, LOCK_SH);

            // ? Re-check live lock inode after LOCK_SH in case a concurrent writer rotated an exposed lock
            clearstatcache(true, $this->lock);
            $currentLock = @lstat($this->lock);
            if (
               is_array($currentLock) === false
               || $currentLock['dev'] !== $openedLock['dev']
               || $currentLock['ino'] !== $openedLock['ino']
            ) {
               continue;
            }

            // :
            return $this->load(quarantine: false);
         }
         finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
         }
      }

      // : Lock rotated concurrently — atomic replace guarantees complete reads
      return $this->load(quarantine: false);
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
    * Load and validate the JSON map from disk, recovering from `state.json.bak`
    * on corruption or throwing when no valid backup exists.
    *
    * @return array<string,int>
    *
    * @throws RuntimeException When `state.json` is symlinked/non-regular, or corrupt/unreadable with no valid backup.
    */
   private function load (bool $quarantine): array
   {
      // ? Never follow symlinks or read non-regular state files (FIFO/device/dir)
      clearstatcache(true, $this->file);
      $fileStat = @lstat($this->file);
      if (
         is_link($this->file) === true
         || (is_array($fileStat) === true && ((int) $fileStat['mode'] & 0170000) !== 0100000)
      ) {
         throw new RuntimeException("Refusing symlinked or non-regular schedule state file: {$this->file}");
      }

      // ? Absent file means fresh/uninitialized state (not corruption)
      if ($fileStat === false) {
         return [];
      }

      $reason = '';
      $contents = @file_get_contents($this->file);
      $parsed = $this->parse($contents, $reason);

      if ($parsed !== null) {
         return $parsed;
      }

      // ? Corrupt or unreadable state.json — try recovering from state.json.bak (never following symlinks or non-regular files)
      clearstatcache(true, $this->backup);
      $backupStat = @lstat($this->backup);
      if (
         is_link($this->backup) === false
         && is_array($backupStat) === true
         && ((int) $backupStat['mode'] & 0170000) === 0100000
      ) {
         $backupReason = '';
         $recovered = $this->parse(@file_get_contents($this->backup), $backupReason);
         if ($recovered !== null) {
            $this->report(
               "Bootgly: Schedule\\State detected corrupt state file `{$this->file}` ({$reason}); "
               . "recovered from backup `{$this->backup}`."
            );
            if ($quarantine === true && is_string($contents) === true) {
               $corruptPath = "{$this->file}.corrupt";
               clearstatcache(true, $corruptPath);
               if (is_link($corruptPath) === false) {
                  $Corrupt = new File($corruptPath);
                  $Corrupt->replace($contents, permissions: 0600, durable: false);
               }
            }

            return $recovered;
         }
      }

      // ! Never silently return [] and wipe Catchups::Once baselines — preserve the corrupt file and fail loudly
      $this->report(
         "Bootgly: Schedule\\State detected corrupt or unreadable state file `{$this->file}` ({$reason}); "
         . 'no valid backup available — preserving file instead of resetting catch-up state.'
      );

      throw new RuntimeException("Corrupt schedule state file: {$this->file} ({$reason})");
   }

   /**
    * Parse and validate a serialized state JSON payload.
    *
    * @return null|array<string,int>
    */
   private function parse (string|false $contents, string &$reason): null|array
   {
      // ?
      if ($contents === false) {
         $reason = 'unreadable file';

         return null;
      }

      try {
         $decoded = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
      }
      catch (JsonException $Exception) {
         $reason = $Exception->getMessage();

         return null;
      }

      // ? Must be a JSON object mapping job id => integer timestamp
      if (($decoded instanceof stdClass) === false) {
         $reason = 'expected JSON object';

         return null;
      }

      $runs = [];
      foreach ((array) $decoded as $key => $value) {
         if (is_int($value) === false && is_numeric($value) === false) {
            $reason = "non-numeric timestamp for job '{$key}'";

            return null;
         }
         $runs[(string) $key] = (int) $value;
      }

      // :
      return $runs;
   }

   /**
    * Verify a freshly created exclusive lock inode matches `lstat()`, clamp it
    * to `0600` (countering default POSIX ACLs), and re-verify both descriptor
    * and pathname. Sets `$rotated = true` when a concurrent writer unlinked or
    * replaced the pathname instead of failing permissions.
    *
    * @param resource $Handle
    *
    * @return null|array<int|string,int>
    */
   private function seal (mixed $Handle, string $path, int $EUID, bool &$rotated = false): null|array
   {
      $rotated = false;
      $opened = @fstat($Handle);
      clearstatcache(true, $path);
      $named = @lstat($path);
      if (
         is_array($opened) === true
         && ((int) $opened['mode'] & 0170000) === 0100000
         && (
            is_array($named) === false
            || (int) $opened['nlink'] === 0
            || (
               ((int) $named['mode'] & 0170000) === 0100000
               && ($opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino'])
            )
         )
      ) {
         $rotated = true;

         return null;
      }
      if (
         is_array($opened) === false
         || is_array($named) === false
         || ((int) $opened['mode'] & 0170000) !== 0100000
         || ((int) $named['mode'] & 0170000) !== 0100000
         || (int) $opened['nlink'] !== 1
         || ($EUID >= 0 && (int) $opened['uid'] !== $EUID)
         || $opened['dev'] !== $named['dev']
         || $opened['ino'] !== $named['ino']
      ) {
         return null;
      }

      if (((int) $opened['mode'] & 0777) !== 0600) {
         if (is_link($path) === true) {
            return null;
         }
         $chmodded = @chmod($path, 0600);
         clearstatcache(true, $path);
         $opened = @fstat($Handle);
         $named = @lstat($path);
         if (
            is_array($opened) === true
            && ((int) $opened['mode'] & 0170000) === 0100000
            && (
               is_array($named) === false
               || (int) $opened['nlink'] === 0
               || (
                  ((int) $named['mode'] & 0170000) === 0100000
                  && ($opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino'])
               )
            )
         ) {
            $rotated = true;

            return null;
         }
         if (
            $chmodded === false
            || is_array($opened) === false
            || is_array($named) === false
            || ((int) $opened['mode'] & 0170000) !== 0100000
            || ((int) $named['mode'] & 0170000) !== 0100000
            || (int) $opened['nlink'] !== 1
            || ($EUID >= 0 && (int) $opened['uid'] !== $EUID)
            || $opened['dev'] !== $named['dev']
            || $opened['ino'] !== $named['ino']
         ) {
            return null;
         }
      }

      if (
         ((int) $opened['mode'] & 0777) !== 0600
         || ((int) $named['mode'] & 0777) !== 0600
      ) {
         return null;
      }

      // :
      return $opened;
   }

   /**
    * Emit an explicit diagnostic to STDERR (or PHP's error log).
    */
   private function report (string $message): void
   {
      if (defined('STDERR') === true && is_resource(STDERR) === true) {
         @fwrite(STDERR, $message . PHP_EOL);
      }
      else {
         error_log($message);
      }
   }
}
