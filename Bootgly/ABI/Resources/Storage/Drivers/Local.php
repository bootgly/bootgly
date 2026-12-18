<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Storage\Drivers;


use const BOOTGLY_STORAGE_DIR;
use const DIRECTORY_SEPARATOR;
use const PHP_MAXPATHLEN;
use function array_pop;
use function array_reverse;
use function basename;
use function clearstatcache;
use function copy;
use function count;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function filemtime;
use function filesize;
use function fopen;
use function getcwd;
use function getmypid;
use function implode;
use function in_array;
use function is_dir;
use function is_executable;
use function is_file;
use function is_link;
use function is_string;
use function lstat;
use function ltrim;
use function mkdir;
use function realpath;
use function rename;
use function rmdir;
use function rtrim;
use function scandir;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_copy_to_stream;
use function strlen;
use function substr;
use function uniqid;
use function unlink;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SensitiveParameter;
use SplFileInfo;

use Bootgly\ABI\Code\__String\Path;
use Bootgly\ABI\Context;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ABI\Resources\Storage\Driver;


/**
 * Local filesystem storage driver (default).
 *
 * Always available — no extension required. Paths are normalized and jailed
 * inside the disk root: `resolve()` collapses `..`/`.` textually and refuses a
 * NUL byte, and every operation additionally runs a `realpath()` containment
 * check (`File->guard()`) so a symlink planted inside the root cannot escape it.
 * Directories are jailed before they are created: the deepest one that already
 * exists must resolve inside the root, so nothing is created through an escaping
 * symlink. Writes are atomic (temp file + rename) and listings use a recursive
 * SPL walk.
 */
class Local extends Driver
{
   // * Data
   protected File $Jail;


   /**
    * Build the local driver and bind a realpath jail guard to the disk root.
    *
    * @param array<string,mixed> $options Sensitive: the disk definition may still carry a remote disk's credentials.
    */
   public function __construct (string $root, #[SensitiveParameter] array $options = [])
   {
      parent::__construct($root, $options);

      // * Data
      $this->Jail = new File($this->root, $this->root);

      // @ Anchor relative BOOTGLY_STORAGE_DIR on first Local construction
      Context::anchor();
   }

   /**
    * Upload to a path from a readable stream, creating parent directories as needed.
    *
    * @param resource $source
    * @param array<string,mixed> $options Ignored — the local filesystem has no object metadata.
    */
   public function write (string $path, $source, array $options = []): bool
   {
      $this->error = '';
      $file = $this->resolve($path);
      // ? A NUL byte names no file
      if ($file === null) {
         return $this->fail('Local write: path contains a NUL byte');
      }
      // ? A name of PATH_MAX bytes or more can never exist
      if (strlen($file) >= PHP_MAXPATHLEN) {
         return $this->fail("Local write {$file}: path too long");
      }

      // ! Validate the direct destination (e.g. `projects/bad:scope`, `projects/SymScope`,
      //   or reserved project containers) before preparing its parent directory
      $dir = dirname($file);
      if ($this->verify("write {$file}", $file, create: false, file: true) === false) {
         return false;
      }

      // ! Ensure the parent directory exists inside the root
      if ($this->prepare($dir, "write {$file}") === false) {
         return false;
      }

      // @ Atomic write: stream into a temp file in the jailed parent + rename
      $temp = "{$dir}/" . getmypid() . '.' . uniqid('', true) . '.tmp';
      $out = @fopen($temp, 'wb');
      if ($out === false) {
         return $this->fail("Local write {$file}: cannot open temp file");
      }
      $copied = @stream_copy_to_stream($source, $out);
      @fclose($out);
      if ($copied === false) {
         @unlink($temp);

         return $this->fail("Local write {$file}: stream copy failed");
      }
      if (@rename($temp, $file) === false) {
         @unlink($temp);

         return $this->fail("Local write {$file}: rename failed");
      }

      // :
      return true;
   }

   /**
    * Download a path into a writable stream; false when it is missing or unreadable.
    *
    * @param resource $sink
    */
   public function read (string $path, $sink): bool
   {
      $this->error = '';
      $file = $this->resolve($path);
      // ? A NUL byte names no file
      if ($file === null) {
         return $this->fail('Local read: path contains a NUL byte');
      }
      // ? Project storage context must be safe before probing or reading
      if ($this->verify("read {$file}", $file) === false) {
         return false;
      }

      // ?
      if (is_file($file) === false) {
         return $this->fail("Local read {$file}: not found");
      }
      // ? Jail: refuse to read through a symlink that escapes the root
      if ($this->guard($file) === true) {
         return $this->fail("Local read {$file}: path escapes the disk root");
      }

      $in = @fopen($file, 'rb');
      if ($in === false) {
         return $this->fail("Local read {$file}: cannot open");
      }
      $copied = @stream_copy_to_stream($in, $sink);
      @fclose($in);

      // :
      return $copied !== false
         ? true
         : $this->fail("Local read {$file}: stream copy failed");
   }

   /**
    * Remove one file; returns true when the file no longer exists.
    */
   public function delete (string $path): bool
   {
      $this->error = '';
      $file = $this->resolve($path);
      // ? A NUL byte names no file
      if ($file === null) {
         return $this->fail('Local delete: path contains a NUL byte');
      }
      // ? Project storage context must be safe before probing or unlinking
      if ($this->verify("delete {$file}", $file) === false) {
         return false;
      }

      // ?: Idempotent — nothing to delete
      if (is_file($file) === false) {
         return true;
      }
      // ? Jail: refuse to unlink through a symlink that escapes the root
      if ($this->guard($file) === true) {
         return $this->fail("Local delete {$file}: path escapes the disk root");
      }

      // :
      return @unlink($file) === true
         ? true
         : $this->fail("Local delete {$file}: unlink failed");
   }

   /**
    * Whether a file or directory exists at the path.
    */
   public function check (string $path): bool
   {
      $this->error = '';
      $resolved = $this->resolve($path);
      // ? A NUL byte names no file
      if ($resolved === null) {
         return $this->fail('Local check: path contains a NUL byte');
      }
      // ? Project storage context must be safe before probing
      if ($this->verify("check {$resolved}", $resolved) === false) {
         return false;
      }

      // ? Jail: a path that escapes the root is reported as absent
      if ($this->guard($resolved) === true) {
         return false;
      }

      // :
      return is_file($resolved) === true || is_dir($resolved) === true;
   }

   /**
    * List file paths (disk-relative) under a directory.
    *
    * @return array<int,string>
    */
   public function list (string $path = '', bool $recursive = false): array
   {
      $this->error = '';
      $dir = $this->resolve($path);
      // ? A NUL byte names no directory
      if ($dir === null) {
         $this->error = 'Local list: path contains a NUL byte';

         return [];
      }
      // ? Project storage context must be safe before listing
      if ($this->verify("list {$dir}", $dir) === false) {
         return [];
      }
      // ?
      if (is_dir($dir) === false) {
         return [];
      }
      // ? Jail: never walk a directory that escapes the root
      if ($this->guard($dir) === true) {
         $this->error = "Local list {$dir}: path escapes the disk root";

         return [];
      }
      // ? Project boundary: refuse to list trees containing unsafe project scopes
      if ($this->audit($dir, $recursive, "list {$dir}") === false) {
         return [];
      }

      $root = $this->root . DIRECTORY_SEPARATOR;
      $paths = [];

      // @
      if ($recursive === true) {
         $Iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
         );
         foreach ($Iterator as $Info) {
            if ($Info instanceof SplFileInfo === true && $Info->isFile() === true) {
               $paths[] = $this->relativize($Info->getPathname(), $root);
            }
         }
      }
      else {
         foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($full) === true) {
               $paths[] = $this->relativize($full, $root);
            }
         }
      }

      // :
      return $paths;
   }

   /**
    * Copy a file from one path to another within the disk.
    */
   public function copy (string $from, string $to): bool
   {
      $this->error = '';
      $source = $this->resolve($from);
      $target = $this->resolve($to);
      // ? A NUL byte names no file
      if ($source === null || $target === null) {
         return $this->fail('Local copy: path contains a NUL byte');
      }
      // ? Project storage context must be safe before reading or writing
      if ($this->verify("copy {$source}", $source) === false) {
         return false;
      }
      if (strlen($target) >= PHP_MAXPATHLEN) {
         return $this->fail("Local copy {$target}: path too long");
      }
      $dir = dirname($target);
      if ($this->verify("copy {$target}", $target, create: false, file: true) === false) {
         return false;
      }

      // ?
      if (is_file($source) === false) {
         return $this->fail("Local copy {$source}: source not found");
      }
      // ? Jail: source must resolve inside the root
      if ($this->guard($source) === true) {
         return $this->fail("Local copy {$source}: path escapes the disk root");
      }

      // ! Ensure the target's parent directory exists inside the root
      if ($this->prepare($dir, "copy {$target}") === false) {
         return false;
      }

      // @ Atomic copy: into a temp file inside the jailed parent + rename, so a
      //   symlinked target is replaced instead of written through (as write() and
      //   move() already do — `copy()` is the only path that follows the link)
      $temp = "{$dir}/" . getmypid() . '.' . uniqid('', true) . '.tmp';
      if (@copy($source, $temp) === false) {
         @unlink($temp);

         return $this->fail("Local copy {$target}: copy failed");
      }
      if (@rename($temp, $target) === false) {
         @unlink($temp);

         return $this->fail("Local copy {$target}: copy failed");
      }

      // :
      return true;
   }

   /**
    * Move (rename) a file from one path to another within the disk.
    */
   public function move (string $from, string $to): bool
   {
      $this->error = '';
      $source = $this->resolve($from);
      $target = $this->resolve($to);
      // ? A NUL byte names no file
      if ($source === null || $target === null) {
         return $this->fail('Local move: path contains a NUL byte');
      }
      // ? Project storage context must be safe before reading or moving
      if ($this->verify("move {$source}", $source) === false) {
         return false;
      }
      if (strlen($target) >= PHP_MAXPATHLEN) {
         return $this->fail("Local move {$target}: path too long");
      }
      $dir = dirname($target);
      if ($this->verify("move {$target}", $target, create: false, file: true) === false) {
         return false;
      }

      // ?
      if (is_file($source) === false) {
         return $this->fail("Local move {$source}: source not found");
      }
      // ? Jail: source must resolve inside the root
      if ($this->guard($source) === true) {
         return $this->fail("Local move {$source}: path escapes the disk root");
      }

      // ! Ensure the target's parent directory exists inside the root
      if ($this->prepare($dir, "move {$target}") === false) {
         return false;
      }

      // :
      return @rename($source, $target) === true
         ? true
         : $this->fail("Local move {$target}: rename failed");
   }

   /**
    * File size in bytes; false when the path is missing.
    */
   public function measure (string $path): int|false
   {
      $this->error = '';
      $file = $this->resolve($path);
      // ? A NUL byte names no file
      if ($file === null) {
         return $this->fail('Local measure: path contains a NUL byte');
      }
      // ? Project storage context must be safe before stating
      if ($this->verify("measure {$file}", $file) === false) {
         return false;
      }
      // ?
      if (is_file($file) === false) {
         return false;
      }
      // ? Jail: a path that escapes the root is reported as missing
      if ($this->guard($file) === true) {
         return $this->fail("Local measure {$file}: path escapes the disk root");
      }

      // :
      return @filesize($file);
   }

   /**
    * File metadata (`size` in bytes, `modified` Unix mtime); false when missing.
    *
    * @return array{size:int,modified:int}|false
    */
   public function inspect (string $path): array|false
   {
      $this->error = '';
      $resolved = $this->resolve($path);
      // ? A NUL byte names no file
      if ($resolved === null) {
         return $this->fail('Local inspect: path contains a NUL byte');
      }
      // ? Project storage context must be safe before inspecting
      if ($this->verify("inspect {$resolved}", $resolved) === false) {
         return false;
      }
      // ?
      if (file_exists($resolved) === false) {
         return false;
      }
      // ? Jail: a path that escapes the root is reported as missing
      if ($this->guard($resolved) === true) {
         return $this->fail("Local inspect {$resolved}: path escapes the disk root");
      }

      $size = @filesize($resolved);
      $modified = @filemtime($resolved);
      // ?
      if ($size === false || $modified === false) {
         return false;
      }

      // :
      return ['size' => $size, 'modified' => $modified];
   }

   /**
    * Create a directory (recursively) inside the disk root; returns true when it exists
    * there afterwards — false for one that resolves outside the root, existing or not.
    *
    * Each call re-checks the tree and flushes PHP's realpath cache (see `prepare()`), so
    * make a directory once at setup rather than on every request.
    */
   public function make (string $path): bool
   {
      $this->error = '';
      $dir = $this->resolve($path);
      // ? A NUL byte names no directory
      if ($dir === null) {
         return $this->fail('Local make: path contains a NUL byte');
      }

      // :
      return $this->prepare($dir, "make {$dir}");
   }

   /**
    * Remove every entry under a directory, keeping the directory itself.
    */
   public function clear (string $path = ''): bool
   {
      $this->error = '';
      $dir = $this->resolve($path);
      // ? A NUL byte names no directory
      if ($dir === null) {
         return $this->fail('Local clear: path contains a NUL byte');
      }
      // ? Project storage context must be safe before clearing
      if ($this->verify("clear {$dir}", $dir) === false) {
         return false;
      }
      // ?
      if (is_dir($dir) === false) {
         return true;
      }
      // ? Jail: never recurse-delete a directory that escapes the root
      if ($this->guard($dir) === true) {
         return $this->fail("Local clear {$dir}: path escapes the disk root");
      }
      // ? Project boundary: validate the full subtree before removing any entry
      if ($this->audit($dir, true, "clear {$dir}") === false) {
         return false;
      }

      // @ Depth-first so directories empty before they are removed
      return $this->purge($dir, "clear {$dir}");
   }

   // ---

   /**
    * Resolve a disk-relative path to an absolute path jailed inside the root, or null
    * when the path cannot name a file (it carries a NUL byte).
    */
   private function resolve (string $path): null|string
   {
      // ? NUL names no file — refused on the raw path, before `Path::normalize()` can
      //   drop the component carrying it (`"x\0/../y"` normalizes to `y`)
      if (str_contains($path, "\0") === true) {
         return null;
      }
      // ?
      if ($path === '') {
         return $this->root;
      }

      // @ Normalize collapses `..`/`.`; ltrim keeps the result root-relative
      $relative = ltrim(Path::normalize($path), DIRECTORY_SEPARATOR);
      if ($relative === '') {
         return $this->root;
      }

      // :
      return $this->root . DIRECTORY_SEPARATOR . $relative;
   }

   /**
    * Ensure a directory exists inside the disk root, jailing it before anything is
    * created; false (with the reason on `$error`) when it escapes or cannot be made.
    *
    * The deepest directory that already exists on the way up from `$dir` is judged
    * first — the root, created on demand, caps the climb — so `mkdir()` never follows
    * an escaping symlink: a link below that ancestor is dangling or names a file, and
    * the kernel refuses to create through it. The result is judged again after
    * creation. The realpath cache is flushed first, so a directory swapped for a
    * link since an earlier check is judged as it is now (a successful write flushes
    * it anyway, through `rename()`). The check and `mkdir()` act on path names, so a
    * component swapped between them is not caught here (PHP has no `mkdirat()`).
    */
   private function prepare (string $dir, string $operation): bool
   {
      // ? A name of PATH_MAX bytes or more can never exist — refused before the climb,
      //   whose cost grows with the square of the path length
      if (strlen($dir) >= PHP_MAXPATHLEN) {
         return $this->fail("Local {$operation}: path too long");
      }
      // @ Flush realpath cache and ensure shared `storage/projects` and `storage/projects/<scope>`
      //   exist with safe multi-user permissions before probing or creating anything under them
      if ($this->verify($operation, $dir, create: true) === false) {
         return false;
      }
      // ! The deepest existing directory on the way up — never above the root
      $parent = $dir;
      while (is_dir($parent) === false && $parent !== $this->root && $parent !== dirname($parent)) {
         $parent = dirname($parent);
      }
      // ? Jail before mkdir(): an escaping ancestor is refused while nothing exists yet
      if ($this->guard($parent) === true) {
         return $this->fail("Local {$operation}: path escapes the disk root");
      }
      // ?: Already there
      if ($parent === $dir && is_dir($dir) === true) {
         return true;
      }

      // @ Create the missing tail (a concurrent creator of the same tail is not a failure)
      if (@mkdir($dir, 0755, true) === false && is_dir($dir) === false) {
         return $this->fail("Local {$operation}: mkdir failed");
      }
      // ? Jail again: what now exists must still resolve inside the root
      if ($this->guard($dir) === true) {
         return $this->fail("Local {$operation}: path escapes the disk root");
      }

      // :
      return true;
   }

   /**
    * Fail closed when the disk root or target path (lexical or realpath-resolved)
    * sits inside an unsafe project storage context (or, for file destinations,
    * targets a reserved project container path).
    */
   private function verify (
      string $operation,
      null|string $path = null,
      bool $create = false,
      bool $file = false
   ): bool
   {
      // ! Flush the realpath/stat cache unconditionally so externally swapped symlinks
      //   cannot reuse stale cached resolutions across calls in long-running processes
      clearstatcache(true);

      if (
         $this->validate($this->root, create: $create, file: $file && $path === $this->root) === false
         || ($path !== null && $path !== $this->root && $this->validate($path, create: $create, file: $file) === false)
      ) {
         return $this->fail("Local {$operation}: storage root preparation failed");
      }

      // :
      return true;
   }

   /**
    * Validate a path and every realpath-resolved canonical form of its existing
    * prefixes against `Context::prepare()` (and reserved project containers when
    * targeting a file destination).
    */
   private function validate (string $path, bool $create = false, bool $file = false): bool
   {
      $storage = $this->locate();
      $overlong = strlen($path) >= PHP_MAXPATHLEN;
      $resolvedRoot = $overlong === false ? realpath($this->root) : false;
      $rootPrefix = $resolvedRoot !== false && $resolvedRoot !== $this->root
         ? ($resolvedRoot === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : $resolvedRoot . DIRECTORY_SEPARATOR)
         : '';

      // ? Lexical check first — catches symlinks, canonical storage aliases, and
      //   reserved project containers before realpath follows them
      if ($this->confirm($path, $create, $resolvedRoot, $rootPrefix, $file, $storage) === false) {
         return false;
      }
      // ? Guard against O(N^2) walk-up on overlong paths
      if ($overlong === true) {
         return true;
      }

      // @ Resolve the real target when it exists
      $resolved = realpath($path);
      if (
         $resolved !== false
         && $resolved !== $path
         && $this->confirm($resolved, $create, $resolvedRoot, $rootPrefix, $file, $storage) === false
      ) {
         return false;
      }

      // @@ Walk up ancestor prefixes to catch chained symlinks and non-existent tails
      //    beneath an existing in-root symlink (e.g. `alias/pwned.txt` or `alias/FutureApp`)
      $probe = $path;
      $suffix = [];
      while (true) {
         // ? Stop before dirname() turns `..` / `../..` downward into `.` / `..`
         if ($probe === '..' || basename($probe) === '..') {
            break;
         }
         $parent = dirname($probe);
         if ($parent === $probe) {
            break;
         }
         $suffix[] = basename($probe);
         $probe = $parent;

         $resolvedProbe = realpath($probe);
         if ($resolvedProbe === false || $resolvedProbe === $probe) {
            continue;
         }

         $tail = implode(DIRECTORY_SEPARATOR, array_reverse($suffix));
         $canonical = $resolvedProbe === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR . $tail
            : $resolvedProbe . DIRECTORY_SEPARATOR . $tail;
         if ($this->confirm($canonical, $create, $resolvedRoot, $rootPrefix, $file, $storage) === false) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Validate one candidate against `Context::prepare()` (and reserved project
    * containers for file destinations), mapping canonical forms back through
    * `$this->root` and lexical `BOOTGLY_STORAGE_DIR` when an ancestor above
    * storage is a symlink.
    *
    * @param null|array{0:string,1:string} $storage
    */
   private function confirm (
      string $candidate,
      bool $create,
      false|string $resolvedRoot,
      string $rootPrefix,
      bool $file = false,
      null|array $storage = null
   ): bool
   {
      $storage ??= $this->locate();

      // ? When BOOTGLY_STORAGE_DIR carries a non-leading `..`, fail closed on any
      //   candidate targeting its resolved/lexical storage root (or always when the
      //   canonical target could not be resolved), while keeping unrelated disks working
      if ($storage !== null && $this->traverse($storage[0]) === true) {
         [$lexicalStorage, $canonicalStorage] = $storage;
         if ($canonicalStorage === '') {
            return Context::prepare($candidate, create: $create) !== false;
         }

         $cwd = null;
         $targets = [$candidate];
         if ($candidate !== '') {
            $resolvedCandidate = $candidate;
            if (
               str_starts_with($canonicalStorage, DIRECTORY_SEPARATOR) === true
               && str_starts_with($resolvedCandidate, DIRECTORY_SEPARATOR) === false
            ) {
               $cwd = getcwd();
               if (is_string($cwd) === false) {
                  return false;
               }
               $cwdBase = rtrim($cwd, DIRECTORY_SEPARATOR);
               $resolvedCandidate = $cwdBase . DIRECTORY_SEPARATOR . $resolvedCandidate;
            }
            $normalizedCandidate = $this->normalize($resolvedCandidate);
            if ($normalizedCandidate !== '' && $normalizedCandidate !== $candidate) {
               $targets[] = $normalizedCandidate;
            }
         }
         if (
            $rootPrefix !== ''
            && $resolvedRoot !== false
            && ($candidate === $resolvedRoot || str_starts_with($candidate, $rootPrefix) === true)
         ) {
            $relative = $candidate === $resolvedRoot
               ? ''
               : substr($candidate, strlen($rootPrefix));
            $mappedRoot = $relative === ''
               ? $this->root
               : ($this->root === DIRECTORY_SEPARATOR
                  ? DIRECTORY_SEPARATOR . $relative
                  : $this->root . DIRECTORY_SEPARATOR . $relative);
            if ($mappedRoot !== $candidate) {
               $targets[] = $mappedRoot;
            }
         }

         $canonicalPrefix = $canonicalStorage === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : $canonicalStorage . DIRECTORY_SEPARATOR;
         $lexicalAbsolute = str_starts_with($lexicalStorage, DIRECTORY_SEPARATOR);
         $lexicalPrefix = $lexicalStorage === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : $lexicalStorage . DIRECTORY_SEPARATOR;
         $matchBareLexical = $lexicalAbsolute;
         $anchoredLexical = '';
         $anchoredPrefix = '';
         if ($lexicalAbsolute === false) {
            $anchor = Context::anchor();
            if ($anchor === null) {
               return false;
            }
            $anchorBase = $anchor === DIRECTORY_SEPARATOR
               ? ''
               : rtrim($anchor, DIRECTORY_SEPARATOR);
            $anchoredLexical = $anchorBase . DIRECTORY_SEPARATOR . $lexicalStorage;
            $anchoredPrefix = $anchoredLexical . DIRECTORY_SEPARATOR;
            if ($cwd === null) {
               $cwd = getcwd();
               if (is_string($cwd) === false) {
                  return false;
               }
            }
            $matchBareLexical = $cwd === $anchor;
         }

         foreach ($targets as $target) {
            if ($target === $canonicalStorage || str_starts_with($target, $canonicalPrefix) === true) {
               $relative = $target === $canonicalStorage
                  ? ''
                  : substr($target, strlen($canonicalPrefix));
               $mapped = $relative === ''
                  ? $lexicalStorage
                  : ($lexicalStorage === DIRECTORY_SEPARATOR
                     ? DIRECTORY_SEPARATOR . $relative
                     : $lexicalStorage . DIRECTORY_SEPARATOR . $relative);
               if (Context::prepare($mapped, create: $create) === false) {
                  return false;
               }
            }
            if (
               (
                  $matchBareLexical === true
                  && ($target === $lexicalStorage || str_starts_with($target, $lexicalPrefix) === true)
               )
               || (
                  $anchoredLexical !== ''
                  && ($target === $anchoredLexical || str_starts_with($target, $anchoredPrefix) === true)
               )
            ) {
               if (Context::prepare($target, create: $create) === false) {
                  return false;
               }
            }
         }

         if ($file === true && $this->reserve($candidate, $storage) === true) {
            return false;
         }

         return true;
      }

      if (
         Context::prepare($candidate, create: $create) === false
         || ($file === true && $this->reserve($candidate, $storage) === true)
      ) {
         return false;
      }
      if (
         $rootPrefix !== ''
         && $resolvedRoot !== false
         && ($candidate === $resolvedRoot || str_starts_with($candidate, $rootPrefix) === true)
      ) {
         $relative = $candidate === $resolvedRoot
            ? ''
            : substr($candidate, strlen($rootPrefix));
         $mapped = $relative === ''
            ? $this->root
            : ($this->root === DIRECTORY_SEPARATOR
               ? DIRECTORY_SEPARATOR . $relative
               : $this->root . DIRECTORY_SEPARATOR . $relative);
         if (
            $mapped !== $candidate
            && (
               Context::prepare($mapped, create: $create) === false
               || ($file === true && $this->reserve($mapped, $storage) === true)
            )
         ) {
            return false;
         }
      }

      // @ Map canonical BOOTGLY_STORAGE_DIR paths back to lexical BOOTGLY_STORAGE_DIR
      //   so Context::prepare() validates operations opened on the canonical path
      if ($storage !== null) {
         [$lexicalStorage, $canonicalStorage] = $storage;
         $lexicalBase = $lexicalStorage;
         if (str_starts_with($lexicalBase, DIRECTORY_SEPARATOR) === false) {
            $anchor = Context::anchor();
            if ($anchor === null) {
               return false;
            }
            $anchorBase = $anchor === DIRECTORY_SEPARATOR
               ? ''
               : rtrim($anchor, DIRECTORY_SEPARATOR);
            $lexicalBase = $this->normalize($anchorBase . DIRECTORY_SEPARATOR . $lexicalBase);
         }
         if ($lexicalBase !== $canonicalStorage) {
            $storagePrefix = $canonicalStorage === DIRECTORY_SEPARATOR
               ? DIRECTORY_SEPARATOR
               : $canonicalStorage . DIRECTORY_SEPARATOR;

            $targets = [$candidate];
            if ($candidate !== '') {
               $resolvedCandidate = $candidate;
               if (
                  str_starts_with($canonicalStorage, DIRECTORY_SEPARATOR) === true
                  && str_starts_with($resolvedCandidate, DIRECTORY_SEPARATOR) === false
               ) {
                  $cwd = getcwd();
                  if (is_string($cwd) === false) {
                     return false;
                  }
                  $cwd = rtrim($cwd, DIRECTORY_SEPARATOR);
                  $resolvedCandidate = $cwd . DIRECTORY_SEPARATOR . $resolvedCandidate;
               }
               $normalizedCandidate = $this->normalize($resolvedCandidate);
               if ($normalizedCandidate !== '' && $normalizedCandidate !== $candidate) {
                  $targets[] = $normalizedCandidate;
               }
            }

            foreach ($targets as $target) {
               if ($target !== $canonicalStorage && str_starts_with($target, $storagePrefix) === false) {
                  continue;
               }
               $relative = $target === $canonicalStorage
                  ? ''
                  : substr($target, strlen($storagePrefix));
               $mapped = $relative === ''
                  ? $lexicalBase
                  : ($lexicalBase === DIRECTORY_SEPARATOR
                     ? DIRECTORY_SEPARATOR . $relative
                     : $lexicalBase . DIRECTORY_SEPARATOR . $relative);
               if (
                  $mapped !== $candidate
                  && (
                     Context::prepare($mapped, create: $create) === false
                     || ($file === true && $this->reserve($mapped, $storage) === true)
                  )
               ) {
                  return false;
               }
            }
         }
      }

      // :
      return true;
   }

   /**
    * Whether a raw path carries any `..` segment on an absolute path or any
    * `..` segment after a named segment on a relative path.
    */
   private function traverse (string $path): bool
   {
      $raw = DIRECTORY_SEPARATOR !== '/'
         ? str_replace(DIRECTORY_SEPARATOR, '/', $path)
         : $path;
      $absolute = str_starts_with($raw, '/');
      $seenNonDot = false;

      foreach (explode('/', $raw) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            if ($absolute === true || $seenNonDot === true) {
               return true;
            }

            continue;
         }
         $seenNonDot = true;
      }

      // :
      return false;
   }

   /**
    * Lexically normalize a POSIX path without touching the filesystem,
    * collapsing repeated separators and `.` segments, clamping `..` at `/`
    * for absolute paths while preserving leading `..` segments (and `.` for
    * empty relative results) on relative paths.
    */
   private function normalize (string $path): string
   {
      // ?
      if ($path === '') {
         return '';
      }

      // !
      $raw = DIRECTORY_SEPARATOR !== '/'
         ? str_replace(DIRECTORY_SEPARATOR, '/', $path)
         : $path;
      $absolute = str_starts_with($raw, '/');
      $parts = [];

      // @@
      foreach (explode('/', $raw) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            if ($parts !== [] && $parts[count($parts) - 1] !== '..') {
               array_pop($parts);
            }
            elseif ($absolute === false) {
               $parts[] = '..';
            }

            continue;
         }
         $parts[] = $segment;
      }

      // :
      if ($absolute === true) {
         return $parts === [] ? '/' : '/' . implode('/', $parts);
      }

      return $parts === [] ? '.' : implode('/', $parts);
   }

   /**
    * Resolve `BOOTGLY_STORAGE_DIR` to both its lexical path and its canonical
    * realpath alias (walking up to the deepest existing ancestor when
    * `storage/` does not exist yet). Relative values are anchored to the
    * initial working directory; paths carrying a non-leading `..` keep their
    * uncollapsed raw prefix and resolve their canonical target without
    * lexically collapsing `..` first.
    *
    * @return null|array{0:string,1:string}
    */
   private function locate (): null|array
   {
      // ?
      if (defined('BOOTGLY_STORAGE_DIR') === false) {
         return null;
      }

      // ! Guard empty BOOTGLY_STORAGE_DIR before lexical normalization
      $rawStorage = DIRECTORY_SEPARATOR !== '/'
         ? str_replace(DIRECTORY_SEPARATOR, '/', BOOTGLY_STORAGE_DIR)
         : BOOTGLY_STORAGE_DIR;
      $absoluteStorage = str_starts_with($rawStorage, '/');
      $rawPrefix = rtrim($rawStorage, '/');
      if ($rawPrefix === '' && $absoluteStorage === false) {
         return null;
      }

      // ! Anchor initial cwd once for relative BOOTGLY_STORAGE_DIR
      $anchor = $absoluteStorage === false ? Context::anchor() : null;

      $hasNonLeadingParent = $this->traverse($rawStorage);
      if ($hasNonLeadingParent === true) {
         $lexical = $rawPrefix;
         $probe = $absoluteStorage === true
            ? $rawPrefix
            : (
               $anchor !== null
                  ? ($anchor === DIRECTORY_SEPARATOR
                     ? DIRECTORY_SEPARATOR . $rawPrefix
                     : rtrim($anchor, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rawPrefix)
                  : ''
            );
         $canonical = '';
      }
      else {
         // ! Normalize kit storage lexically without following symlinks
         $lexical = $this->normalize($rawStorage);
         if ($lexical === '') {
            return null;
         }

         if ($absoluteStorage === true) {
            $probe = $lexical;
            $canonical = $lexical;
         }
         elseif ($anchor !== null) {
            $anchorBase = $anchor === DIRECTORY_SEPARATOR
               ? ''
               : rtrim($anchor, DIRECTORY_SEPARATOR);
            $probe = $anchorBase . DIRECTORY_SEPARATOR . $lexical;
            $canonical = $this->normalize($probe);
         }
         else {
            $probe = '';
            $canonical = '';
         }
      }

      // @ Resolve the canonical alias, walking up to the deepest existing ancestor
      //   when `storage/` itself does not exist yet
      if ($probe !== '' && strlen($probe) < PHP_MAXPATHLEN) {
         $suffix = [];
         while (true) {
            $resolvedProbe = realpath($probe);
            if ($resolvedProbe !== false) {
               if ($suffix === []) {
                  $canonical = $resolvedProbe;
               }
               else {
                  $tail = implode(DIRECTORY_SEPARATOR, array_reverse($suffix));
                  $canonical = $this->normalize(
                     $resolvedProbe === DIRECTORY_SEPARATOR
                        ? DIRECTORY_SEPARATOR . $tail
                        : $resolvedProbe . DIRECTORY_SEPARATOR . $tail
                  );
               }

               break;
            }

            // ? Stop before dirname() turns `..` / `../..` downward into `.` / `..`
            if ($probe === '..' || basename($probe) === '..') {
               break;
            }
            $parent = dirname($probe);
            if ($parent === $probe) {
               break;
            }
            $suffix[] = basename($probe);
            $probe = $parent;
         }
      }

      // :
      return [$lexical, $canonical];
   }

   /**
    * Whether a file destination targets the reserved `<storage>/projects`
    * container or a direct `<storage>/projects/<scope>` child (fewer than two
    * segments beneath `<storage>/projects/`), blocking regular files from being
    * planted where project directories belong.
    *
    * @param null|array{0:string,1:string} $storage
    */
   private function reserve (string $candidate, null|array $storage = null): bool
   {
      // ?
      if ($candidate === '') {
         return false;
      }

      $storage ??= $this->locate();
      if ($storage === null) {
         return false;
      }
      [$lexicalStorage, $canonicalStorage] = $storage;

      // @ Build comparison bases from anchored lexical storage and its canonical realpath alias
      $bases = [];
      $cwd = null;
      $lexicalAbsolute = str_starts_with($lexicalStorage, DIRECTORY_SEPARATOR);
      if ($this->traverse($lexicalStorage) === false) {
         if ($lexicalAbsolute === false) {
            $anchor = Context::anchor();
            if ($anchor === null) {
               return true;
            }
            $anchorBase = $anchor === DIRECTORY_SEPARATOR
               ? ''
               : rtrim($anchor, DIRECTORY_SEPARATOR);
            $anchoredLexical = $this->normalize($anchorBase . DIRECTORY_SEPARATOR . $lexicalStorage);
            if ($anchoredLexical !== '') {
               $bases[] = $anchoredLexical;
            }
            $cwd = getcwd();
            if (is_string($cwd) === true && $cwd === $anchor) {
               $bases[] = $lexicalStorage;
            }
         }
         else {
            $bases[] = $lexicalStorage;
         }
      }
      else {
         if ($lexicalAbsolute === true) {
            $bases[] = $lexicalStorage;
         }
         else {
            $anchor = Context::anchor();
            if ($anchor === null) {
               return true;
            }
            $cwd = getcwd();
            if (is_string($cwd) === true && $cwd === $anchor) {
               $bases[] = $lexicalStorage;
            }
         }
      }
      if ($canonicalStorage !== '' && in_array($canonicalStorage, $bases, true) === false) {
         $bases[] = $canonicalStorage;
      }
      if ($bases === []) {
         return false;
      }

      $targets = [];
      $normalized = $this->normalize($candidate);
      if ($normalized !== '') {
         $targets[] = $normalized;
      }

      $hasAbsoluteBase = false;
      foreach ($bases as $base) {
         if (str_starts_with($base, DIRECTORY_SEPARATOR) === true) {
            $hasAbsoluteBase = true;

            break;
         }
      }
      if (str_starts_with($candidate, DIRECTORY_SEPARATOR) === false && $hasAbsoluteBase === true) {
         if ($cwd === null) {
            $cwd = getcwd();
         }
         if (is_string($cwd) === false) {
            return true;
         }
         $cwdBase = rtrim($cwd, DIRECTORY_SEPARATOR);
         $resolved = $this->normalize($cwdBase . DIRECTORY_SEPARATOR . $candidate);
         if ($resolved !== '' && $resolved !== $normalized) {
            $targets[] = $resolved;
         }
      }

      if ($targets === []) {
         return false;
      }

      foreach ($bases as $base) {
         $projects = match ($base) {
            DIRECTORY_SEPARATOR => DIRECTORY_SEPARATOR . 'projects',
            '.' => 'projects',
            default => $base . DIRECTORY_SEPARATOR . 'projects',
         };
         $prefix = $projects . DIRECTORY_SEPARATOR;

         foreach ($targets as $target) {
            if ($target === $projects) {
               return true;
            }
            if (str_starts_with($target, $prefix) === true) {
               $tail = substr($target, strlen($prefix));
               if (str_contains($tail, DIRECTORY_SEPARATOR) === false) {
                  return true;
               }
            }
         }
      }

      // :
      return false;
   }

   /**
    * Verify that a directory tree contains no unsafe project storage context
    * before listing or clearing it, without descending into unsafe subtrees or
    * following symlinks.
    */
   private function audit (string $dir, bool $recursive, string $operation, bool $flush = true): bool
   {
      if ($flush === true) {
         $this->error = '';
      }
      clearstatcache(true);
      if ($flush === false && is_link($dir) === true) {
         return $this->fail("Local {$operation}: storage root preparation failed");
      }

      $entries = @scandir($dir);
      if ($entries === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === true || is_link($dir) === true) {
            return $this->fail("Local {$operation}: directory is unreadable");
         }

         return true;
      }

      // ? A directory readable (`+r`) without search permission (`+x`, e.g. `0400`/`0600`)
      //   lets `scandir()` succeed while blocking `stat()`/`lstat()` on children
      $dot = $dir . DIRECTORY_SEPARATOR . '.';
      clearstatcache(true, $dir);
      clearstatcache(true, $dot);
      if ((DIRECTORY_SEPARATOR === '/' && is_executable($dir) === false) || @lstat($dot) === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === true || is_link($dir) === true) {
            return $this->fail("Local {$operation}: directory is unreadable");
         }

         return true;
      }

      $resolvedDir = realpath($dir);
      if ($resolvedDir === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === true || is_link($dir) === true) {
            return $this->fail("Local {$operation}: directory is unreadable");
         }

         return true;
      }

      $resolvedRoot = realpath($this->root);
      $rootBoundary = $resolvedRoot === false
         ? ''
         : ($resolvedRoot === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : $resolvedRoot . DIRECTORY_SEPARATOR);
      if (
         $resolvedRoot === false
         || ($resolvedDir !== $resolvedRoot && str_starts_with($resolvedDir, $rootBoundary) === false)
      ) {
         return $this->fail("Local {$operation}: path escapes storage root");
      }

      if ($this->validate($dir, create: false) === false) {
         return $this->fail("Local {$operation}: storage root preparation failed");
      }

      $storage = $this->locate();
      $rootPrefix = $resolvedRoot !== $this->root
         ? $rootBoundary
         : '';
      $atProjects = basename($dir) === 'projects'
         || basename($resolvedDir) === 'projects';

      // @@ Validate every symlink, directory, and direct child under `storage/projects/`
      foreach ($entries as $entry) {
         if ($entry === '.' || $entry === '..') {
            continue;
         }

         $pathname = $dir . DIRECTORY_SEPARATOR . $entry;
         clearstatcache(true, $pathname);
         if (is_link($pathname) === true) {
            clearstatcache(true);
            if ($this->validate($pathname, create: false) === false) {
               return $this->fail("Local {$operation}: storage root preparation failed");
            }

            continue;
         }

         $isDirectory = is_dir($pathname);
         if ($isDirectory === true || $atProjects === true || $entry === 'projects') {
            if ($this->confirm($pathname, false, $resolvedRoot, $rootPrefix, storage: $storage) === false) {
               return $this->fail("Local {$operation}: storage root preparation failed");
            }
            if ($resolvedDir !== $dir) {
               $resolvedEntry = $resolvedDir === DIRECTORY_SEPARATOR
                  ? DIRECTORY_SEPARATOR . $entry
                  : $resolvedDir . DIRECTORY_SEPARATOR . $entry;
               if ($this->confirm($resolvedEntry, false, $resolvedRoot, $rootPrefix, storage: $storage) === false) {
                  return $this->fail("Local {$operation}: storage root preparation failed");
               }
            }
         }

         if (
            $recursive === true
            && $isDirectory === true
            && $this->audit($pathname, true, $operation, flush: false) === false
         ) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Recursively remove every entry inside `$dir` depth-first, rejecting
    * non-root symlinks, escaping targets, unreadable/non-searchable directories
    * and unsafe project storage contexts before descending or unlinking, while
    * tolerating concurrently vanished entries and continuing across siblings
    * on soft unlink/rmdir failures.
    */
   private function purge (string $dir, string $operation, bool $flush = true): bool
   {
      if ($flush === true) {
         $this->error = '';
      }
      clearstatcache(true);
      if (($flush === false || $dir !== $this->root) && is_link($dir) === true) {
         return $this->fail("Local {$operation}: storage root preparation failed");
      }

      $entries = @scandir($dir);
      if ($entries === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === true || is_link($dir) === true) {
            return $this->fail("Local {$operation}: directory is unreadable");
         }

         return true;
      }

      // ? A directory readable (`+r`) without search permission (`+x`, e.g. `0400`/`0600`)
      //   lets `scandir()` succeed while blocking `stat()`/`lstat()` on children
      $dot = $dir . DIRECTORY_SEPARATOR . '.';
      clearstatcache(true, $dir);
      clearstatcache(true, $dot);
      if ((DIRECTORY_SEPARATOR === '/' && is_executable($dir) === false) || @lstat($dot) === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === true || is_link($dir) === true) {
            return $this->fail("Local {$operation}: directory is unreadable");
         }

         return true;
      }

      $resolvedDir = realpath($dir);
      if ($resolvedDir === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === true || is_link($dir) === true) {
            return $this->fail("Local {$operation}: directory is unreadable");
         }

         return true;
      }

      $resolvedRoot = realpath($this->root);
      $rootBoundary = $resolvedRoot === false
         ? ''
         : ($resolvedRoot === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : $resolvedRoot . DIRECTORY_SEPARATOR);
      if (
         $resolvedRoot === false
         || ($resolvedDir !== $resolvedRoot && str_starts_with($resolvedDir, $rootBoundary) === false)
      ) {
         return $this->fail("Local {$operation}: path escapes storage root");
      }

      if ($this->validate($dir, create: false) === false) {
         return $this->fail("Local {$operation}: storage root preparation failed");
      }

      $storage = $this->locate();
      $rootPrefix = $resolvedRoot !== $this->root
         ? $rootBoundary
         : '';
      $atProjects = basename($dir) === 'projects'
         || basename($resolvedDir) === 'projects';

      $cleared = true;

      // @@ Depth-first: validate every entry before descending or removing it
      foreach ($entries as $entry) {
         if ($entry === '.' || $entry === '..') {
            continue;
         }

         $pathname = $dir . DIRECTORY_SEPARATOR . $entry;
         clearstatcache(true, $pathname);

         // ? Symlinks are never followed — validate target context, then unlink the link itself
         if (is_link($pathname) === true) {
            clearstatcache(true);
            if ($this->validate($pathname, create: false) === false) {
               return $this->fail("Local {$operation}: storage root preparation failed");
            }
            if (@unlink($pathname) === false) {
               clearstatcache(true, $pathname);
               if (is_link($pathname) === true || file_exists($pathname) === true) {
                  $cleared = false;
               }
            }

            continue;
         }

         $isDirectory = is_dir($pathname);
         if ($isDirectory === true || $atProjects === true || $entry === 'projects') {
            if ($this->confirm($pathname, false, $resolvedRoot, $rootPrefix, storage: $storage) === false) {
               return $this->fail("Local {$operation}: storage root preparation failed");
            }
            if ($resolvedDir !== $dir) {
               $resolvedEntry = $resolvedDir === DIRECTORY_SEPARATOR
                  ? DIRECTORY_SEPARATOR . $entry
                  : $resolvedDir . DIRECTORY_SEPARATOR . $entry;
               if ($this->confirm($resolvedEntry, false, $resolvedRoot, $rootPrefix, storage: $storage) === false) {
                  return $this->fail("Local {$operation}: storage root preparation failed");
               }
            }
         }

         if ($isDirectory === true) {
            if ($this->purge($pathname, $operation, flush: false) === false) {
               if ($this->error !== '') {
                  return false;
               }
               $cleared = false;

               continue;
            }
            if (@rmdir($pathname) === false) {
               clearstatcache(true, $pathname);
               if (file_exists($pathname) === true || is_link($pathname) === true) {
                  $cleared = false;
               }
            }

            continue;
         }

         if (@unlink($pathname) === false) {
            clearstatcache(true, $pathname);
            if (file_exists($pathname) === true || is_link($pathname) === true) {
               $cleared = false;
            }
         }
      }

      // :
      return $cleared;
   }

   /**
    * Whether an absolute path breaches the disk root or routes into an unsafe
    * project storage context once symlinks are resolved (true = blocked).
    * Defers to `File->guard()` (realpath containment, fail-closed), which only
    * matches entries below the root — so the root itself, and any in-root path
    * resolving to it (a link to the root), is contained too.
    */
   private function guard (string $absolute): bool
   {
      clearstatcache(true);

      // ? Refuse any operation when the disk root or target (lexical or realpath-resolved)
      //   sits inside an unsafe project storage context
      if (
         $this->validate($this->root, create: false) === false
         || ($absolute !== $this->root && $this->validate($absolute, create: false) === false)
      ) {
         return true;
      }
      // ?
      if ($absolute === $this->root) {
         return false;
      }
      // ?: Below the root
      if ($this->Jail->guard($absolute) === false) {
         return false;
      }

      // : The root under another name is still the root
      $resolved = realpath($absolute);

      return $resolved === false || $resolved !== realpath($this->root);
   }

   /**
    * Strip the root prefix from an absolute path to make it disk-relative.
    */
   private function relativize (string $full, string $root): string
   {
      // :
      return str_starts_with($full, $root) === true
         ? substr($full, strlen($root))
         : $full;
   }
}
