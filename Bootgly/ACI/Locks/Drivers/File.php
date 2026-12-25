<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Locks\Drivers;


use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use function array_pop;
use function chmod;
use function clearstatcache;
use function dirname;
use function explode;
use function fclose;
use function flock;
use function fopen;
use function fstat;
use function function_exists;
use function getcwd;
use function hash;
use function implode;
use function is_array;
use function is_dir;
use function is_link;
use function is_resource;
use function is_string;
use function lstat;
use function mkdir;
use function posix_geteuid;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;
use function umask;
use RuntimeException;

use Bootgly\ABI\Context;
use Bootgly\ACI\Locks\Config;
use Bootgly\ACI\Locks\Driver;


/**
 * Advisory `flock()` file lock driver.
 *
 * Uses one open file description per `(lock file, owner)` so competing `Lock`
 * instances in the same process or across processes exclude each other via
 * `flock(LOCK_EX | LOCK_NB)`. Lock files are never unlinked on release so
 * inode identity stays stable across releases and rolling upgrades with v1.5.5
 * `Schedule\Lock` (`schedule/<safe-id>.lock`).
 */
class File extends Driver
{
   // * Metadata
   /**
    * Normalized directory path with trailing slash.
    */
   private string $dir;
   /**
    * Open file handles per lock path and owner token.
    *
    * @var array<string,array<string,resource>>
    */
   private array $handles = [];
   /**
    * Active lock ownership per lock path and owner token.
    *
    * @var array<string,array<string,true>>
    */
   private array $held = [];


   public function __construct (Config $Config)
   {
      parent::__construct($Config);

      // * Metadata
      $this->dir = $Config->path === '' ? '' : rtrim($Config->path, '/') . '/';
   }

   /**
    * Resolve the flat, collision-free lock file path for `$name`.
    *
    * Preserves `Schedule\Lock`'s exact filename mapping (`<safe-id>.lock`) so
    * old and new processes exclude each other during a rolling upgrade.
    */
   public function locate (string $name): string
   {
      if ($this->dir === '') {
         throw new RuntimeException('Failed to resolve lock directory: storage directory is not configured.');
      }

      $safe = self::sanitize($name);

      // :
      return "{$this->dir}{$safe}.lock";
   }

   /**
    * Validate ancestors and ensure the lock directory exists safely (`0700`),
    * refusing symlinks and unsafe ancestors.
    *
    * @throws RuntimeException When the lock directory cannot be validated or created.
    */
   public function prepare (): void
   {
      if ($this->dir === '') {
         throw new RuntimeException('Failed to resolve lock directory: storage directory is not configured.');
      }

      $this->inspect();

      $dirPath = rtrim($this->dir, '/');
      if (Context::prepare($this->dir) === false) {
         $reason = Context::$reason !== '' ? ': ' . Context::$reason : '';
         throw new RuntimeException("Failed to create lock directory (unsafe project storage): {$this->dir}{$reason}");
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
            throw new RuntimeException("Failed to create lock directory: {$this->dir}");
         }
      }

      $this->inspect();
   }

   /**
    * Try to acquire an exclusive, non-blocking `flock()` on `$name` for `$owner`.
    *
    * @throws RuntimeException When storage ancestors, directory or lock file fail validation.
    */
   public function acquire (string $name, string $owner = ''): bool
   {
      $file = $this->locate($name);

      // ? Refuse in-process re-acquisition on a handle that already holds this lock
      if (isset($this->held[$file][$owner])) {
         return false;
      }

      // ? Ensure directory exists safely and validate ancestors before touching the lock
      $this->prepare();

      if (isset($this->handles[$file][$owner]) === false) {
         $dirPath = rtrim($this->dir, '/');
         if (Context::prepare($dirPath) === false) {
            $reason = Context::$reason !== '' ? ': ' . Context::$reason : '';
            throw new RuntimeException("Refusing to open lock file under unsafe storage: {$file}{$reason}");
         }

         // ! Verify lock directory is a plain, owner-owned, non-group/world-writable directory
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
            throw new RuntimeException("Refusing to open lock file under unsafe directory: {$file}");
         }

         clearstatcache(true, $file);
         if (is_link($file) === true) {
            throw new RuntimeException("Refusing to open symlinked lock file: {$file}");
         }
         $before = @lstat($file);
         if (
            is_array($before) === true
            && (
               ((int) $before['mode'] & 0170000) !== 0100000
               || (int) $before['nlink'] !== 1
               || ($EUID >= 0 && (int) $before['uid'] !== $EUID)
            )
         ) {
            throw new RuntimeException("Refusing non-regular, hardlinked, or foreign-owned lock file: {$file}");
         }

         $previousMask = umask(0077);
         try {
            $handle = @fopen($file, 'a+');
         }
         finally {
            umask($previousMask);
         }
         if ($handle === false) {
            throw new RuntimeException("Failed to open lock file: {$file}");
         }

         $opened = @fstat($handle);
         clearstatcache(true, $file);
         $named = @lstat($file);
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
            throw new RuntimeException("Refusing non-regular, hardlinked, foreign-owned, or swapped lock file: {$file}");
         }

         if (((int) $opened['mode'] & 0777) !== 0600) {
            clearstatcache(true, $dirPath);
            $dirStat = @lstat($dirPath);
            clearstatcache(true, $file);
            if (
               is_link($dirPath) === true
               || is_array($dirStat) === false
               || ((int) $dirStat['mode'] & 0170000) !== 0040000
               || ((int) $dirStat['mode'] & 0022) !== 0
               || ($EUID >= 0 && (int) $dirStat['uid'] !== $EUID)
               || is_link($file) === true
               || @chmod($file, 0600) === false
            ) {
               fclose($handle);
               throw new RuntimeException("Failed to seal lock file permissions: {$file}");
            }
            $sealed = @fstat($handle);
            if (
               is_array($sealed) === false
               || ((int) $sealed['mode'] & 0777) !== 0600
               || (int) $sealed['nlink'] !== 1
               || ($EUID >= 0 && (int) $sealed['uid'] !== $EUID)
            ) {
               fclose($handle);
               throw new RuntimeException("Failed to seal lock file permissions: {$file}");
            }
         }

         $this->handles[$file][$owner] = $handle;
      }

      $locked = flock($this->handles[$file][$owner], LOCK_EX | LOCK_NB);
      if ($locked) {
         $this->held[$file][$owner] = true;
      }
      else {
         $handle = $this->handles[$file][$owner];
         unset($this->handles[$file][$owner]);
         if ($this->handles[$file] === []) {
            unset($this->handles[$file]);
         }
         if (is_resource($handle)) {
            fclose($handle);
         }
      }

      // :
      return $locked;
   }

   /**
    * Release the lock only when held by `$owner`, leaving the lock inode in place.
    *
    * A non-holder closes any cached probe descriptor it opened without touching
    * another owner's lock and returns `false`.
    */
   public function release (string $name, string $owner = ''): bool
   {
      $file = $this->locate($name);
      $wasHeld = isset($this->held[$file][$owner]);

      if ($wasHeld) {
         unset($this->held[$file][$owner]);
         if ($this->held[$file] === []) {
            unset($this->held[$file]);
         }
      }

      if (isset($this->handles[$file][$owner])) {
         $handle = $this->handles[$file][$owner];
         unset($this->handles[$file][$owner]);
         if ($this->handles[$file] === []) {
            unset($this->handles[$file]);
         }

         if (is_resource($handle)) {
            if ($wasHeld) {
               flock($handle, LOCK_UN);
            }
            fclose($handle);
         }
      }

      // :
      return $wasHeld;
   }

   /**
    * Check whether `$owner` currently holds the file lock on `$name`.
    */
   public function check (string $name, string $owner = ''): bool
   {
      $file = $this->locate($name);

      if (isset($this->held[$file][$owner]) === false) {
         return false;
      }

      $handle = $this->handles[$file][$owner] ?? null;
      if (is_resource($handle) === false) {
         unset($this->held[$file][$owner]);

         return false;
      }

      // :
      return true;
   }

   /**
    * Validate every existing ancestor and the leaf lock directory without creating anything on disk.
    *
    * Walks every existing ancestor of the normalized directory path (not only under
    * `BOOTGLY_STORAGE_DIR`), refusing symlinks, non-directories, foreign owners, and
    * non-sticky group/world-writable ancestors before any `mkdir()` or `fopen()`.
    *
    * @throws RuntimeException When any storage ancestor or the lock directory is unsafe.
    */
   private function inspect (): void
   {
      $dirPath = rtrim($this->dir, '/');
      if ($dirPath === '' || str_contains($dirPath, "\0") === true) {
         throw new RuntimeException("Refusing invalid lock directory: {$this->dir}");
      }

      // ? Validate project-scoped storage ancestors read-only (no mkdir)
      if (Context::prepare($dirPath, create: false) === false) {
         $reason = Context::$reason !== '' ? ': ' . Context::$reason : '';
         throw new RuntimeException("Refusing unsafe lock storage ancestors: {$this->dir}{$reason}");
      }

      // ! Resolve relative paths against cwd and lexically normalize (tracking any `..` popped prefixes)
      $candidate = $dirPath;
      if (str_starts_with($candidate, DIRECTORY_SEPARATOR) === false) {
         $cwd = getcwd();
         if (is_string($cwd) === false) {
            throw new RuntimeException("Failed to resolve lock directory: {$this->dir}");
         }
         $candidate = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $candidate;
      }

      [$normalized, $popped] = self::normalize($candidate);
      if ($normalized === '') {
         throw new RuntimeException("Refusing invalid lock directory: {$this->dir}");
      }

      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      $rootState = @lstat(DIRECTORY_SEPARATOR);
      $rootUID = is_array($rootState) === true ? (int) $rootState['uid'] : 0;

      // ? A `..` segment over a symlink, non-directory or replaceable directory changes kernel resolution
      foreach ($popped as $traversed) {
         clearstatcache(true, $traversed);
         $traversedState = @lstat($traversed);
         if (is_array($traversedState) === false) {
            throw new RuntimeException("Refusing unsafe lock storage ancestor: {$traversed}");
         }
         $traversedMode = (int) $traversedState['mode'];
         $traversedType = $traversedMode & 0170000;
         if ($traversedType === 0120000) {
            throw new RuntimeException("Refusing symlinked lock storage path: {$traversed}");
         }
         if ($traversedType !== 0040000) {
            throw new RuntimeException("Refusing non-directory lock storage path: {$traversed}");
         }
         $traversedOwner = (int) $traversedState['uid'];
         if (
            ($EUID >= 0 && $traversedOwner !== 0 && $traversedOwner !== $rootUID && $traversedOwner !== $EUID)
            || (($traversedMode & 0022) !== 0 && ($traversedMode & 01000) === 0)
         ) {
            throw new RuntimeException("Refusing unsafe lock storage ancestor: {$traversed}");
         }
      }

      // @@ Walk every existing component from leaf directory up to root
      $cursor = $normalized;
      while (true) {
         clearstatcache(true, $cursor);
         $state = @lstat($cursor);
         if (is_array($state) === true) {
            $mode = (int) $state['mode'];
            $type = $mode & 0170000;

            if ($cursor === $normalized) {
               if ($type === 0120000) {
                  throw new RuntimeException("Refusing symlinked lock directory: {$this->dir}");
               }
               if ($type !== 0040000) {
                  throw new RuntimeException("Refusing non-directory lock storage path: {$cursor}");
               }
            }
            else {
               if ($type === 0120000) {
                  throw new RuntimeException("Refusing symlinked lock storage path: {$cursor}");
               }
               if ($type !== 0040000) {
                  throw new RuntimeException("Refusing non-directory lock storage path: {$cursor}");
               }

               $owner = (int) $state['uid'];
               if (
                  ($EUID >= 0 && $owner !== 0 && $owner !== $rootUID && $owner !== $EUID)
                  || (($mode & 0022) !== 0 && ($mode & 01000) === 0)
               ) {
                  throw new RuntimeException("Refusing unsafe lock storage ancestor: {$cursor}");
               }
            }
         }

         if ($cursor === DIRECTORY_SEPARATOR) {
            break;
         }

         $parent = dirname($cursor);
         if ($parent === $cursor) {
            break;
         }

         $cursor = $parent;
      }
   }

   /**
    * Lexically normalize an absolute POSIX path and record any prefix popped by `..`.
    *
    * @return array{0:string,1:list<string>}
    */
   private static function normalize (string $path): array
   {
      if ($path === '' || str_starts_with($path, DIRECTORY_SEPARATOR) === false) {
         return ['', []];
      }

      $parts = [];
      $popped = [];

      foreach (explode(DIRECTORY_SEPARATOR, $path) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }

         if ($segment === '..') {
            if ($parts !== []) {
               $popped[] = DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
               array_pop($parts);
            }

            continue;
         }

         $parts[] = $segment;
      }

      $normalized = $parts === []
         ? DIRECTORY_SEPARATOR
         : DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);

      // :
      return [$normalized, $popped];
   }

   /**
    * Map an arbitrary lock name to a flat, collision-free lock filename stem.
    *
    * Plain `[A-Za-z0-9_-]{1,200}` names stay readable as-is; names carrying
    * slashes, dots, control bytes, empty strings, or excessive length are
    * sanitized and suffixed with a `.`-delimited 16-hex `xxh128` digest so
    * they cannot escape `$dir`, cannot collide with plain names or sibling
    * sanitized names, and can never collide with `State`'s `state.json.lock`.
    */
   private static function sanitize (string $name): string
   {
      // ?: Plain safe identifier — keep readable
      if ($name !== '' && strlen($name) <= 200 && preg_match('/^[A-Za-z0-9_-]+$/D', $name) === 1) {
         return $name;
      }

      $stem = (string) (preg_replace('/[^A-Za-z0-9_-]/', '_', $name) ?? 'job');
      if ($stem === '') {
         $stem = 'job';
      }
      if (strlen($stem) > 180) {
         $stem = substr($stem, 0, 180);
      }
      $digest = substr(hash('xxh128', $name), 0, 16);

      // :
      return "{$stem}.{$digest}";
   }
}
