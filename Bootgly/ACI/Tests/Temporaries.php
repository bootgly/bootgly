<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests;


use function bin2hex;
use function chmod;
use function clearstatcache;
use function closedir;
use function fileowner;
use function function_exists;
use function getmypid;
use function is_array;
use function is_dir;
use function lstat;
use function mkdir;
use function opendir;
use function posix_geteuid;
use function preg_match;
use function random_bytes;
use function readdir;
use function rmdir;
use function rtrim;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;
use Generator;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Process;


/**
 * Per-run test temporaries with automatic orphan reaping.
 *
 * Interrupted test runs (timeouts, kills, crashes) never execute their
 * teardown, so ad-hoc `sys_get_temp_dir()` files accumulate for the machine
 * lifetime — a real workstation measured 23,000+ orphans totaling 34 GiB,
 * inflating the WSL2 VHD and degrading the host over time.
 *
 * reserve() creates every temporary under an owned root of the effective
 * user (see `ROOT`) whose entries are self-describing (`<pid>-<name>-<nonce>`),
 * so sweep() can safely reap any entry whose owning process is gone (or whose
 * age exceeds the PID-reuse guard). Legacy pre-Temporaries patterns are reaped by an explicit curated
 * prefix list and an age floor only — live production state (for example
 * `bootgly-queues`, `bootgly-storage`, `bootgly-tls-*`, `bootgly-reload-*`)
 * is never matched.
 */
class Temporaries
{
   // * Config
   /**
    * Age (seconds) past which an owned entry is reaped even if a process
    * with its recorded PID is alive — the PID may have been reused.
    */
   public const int OWNED_TTL = 86_400;
   /**
    * Age (seconds) a legacy-pattern entry must reach before it is reaped.
    * High enough that any legitimately running suite has finished.
    */
   public const int LEGACY_TTL = 21_600;
   /**
    * Name of the directory (under the system temp dir) owning every
    * reserve()d entry — one per effective user, `<ROOT>-<uid>`. When that
    * name is taken by something that is not a directory of this user only,
    * reserve() makes one of its own beside it, `<ROOT>-<uid>-<pid>-<nonce>`,
    * that no other account can guess; sweep() reaps both, and the entries
    * the shared `<ROOT>` held before roots were per user.
    */
   public const string ROOT = 'bootgly-tests';
   /**
    * Directory entries one sweep() examines at most — the owned root, the
    * temp dir and every tree it reaps together — so a temp dir filled with
    * entries costs a bounded time per run (the rest waits for the next).
    */
   public const int BUDGET = 100_000;
   /**
    * Temp-name prefixes used by pre-Temporaries test suites, reaped by age.
    *
    * Curated: every entry MUST be a test-only pattern. Production surfaces —
    * `bootgly-queues`, `bootgly-storage` (both exact, no trailing hyphen),
    * `bootgly-tls-*`, `bootgly-reload-*` — must never be listed.
    */
   public const array LEGACY = [
      'bootgly-acme-account-link-',
      'bootgly-acme-bootstrap-',
      'bootgly-acme-challenge-e2e-',
      'bootgly-acme-challenge-victim-',
      'bootgly-acme-csr-',
      'bootgly-acme-pebble-e2e-',
      'bootgly-acme-swap-e2e-',
      'bootgly-auth-e2e-',
      'bootgly-cache-events-',
      'bootgly-cache-test-',
      'bootgly-daemon-topology-',
      'bootgly-mail-queue-',
      'bootgly-mail-service-',
      'bootgly-qloop-',
      'bootgly-qmsg-',
      'bootgly-qsec-',
      'bootgly-queue-',
      'bootgly-ratelimit-',
      'bootgly-rbac-test-',
      'bootgly-round2-',
      'bootgly-session-test-',
      'bootgly-state-',
      'bootgly-storage-',
      'bootgly-test-',
      'bootgly-verbatim-',
   ];

   // * Metadata
   /**
    * The owned root this process reserves in — resolved on its first
    * reserve(), per system temp dir.
    *
    * @var array<string,string>
    */
   private static array $roots = [];


   /**
    * Reserve one fresh temporary directory for the calling test process.
    *
    * The entry lives under the owned root as `<pid>-<name>-<nonce>` so a
    * later sweep() can prove ownership. Returns the absolute path without a
    * trailing separator.
    *
    * The root is `<ROOT>-<uid>` and must be a real directory of the effective
    * user that only it can write: when a link, a file or another account's
    * directory holds that name it is never used (nor walked by sweep()), and
    * this process reserves under a root of its own with a name no other
    * account can guess, `<ROOT>-<uid>-<pid>-<nonce>`.
    *
    * @throws InvalidArgumentException When the name is not lowercase alphanumerics/hyphens.
    * @throws RuntimeException When the effective user cannot be told, no root
    *         of this user can be made, or the reservation cannot be created.
    */
   public static function reserve (string $name): string
   {
      // ? The name lands in a filesystem entry sweep() must parse back
      if (preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $name) !== 1) {
         throw new InvalidArgumentException(
            'Temporary names must be lowercase alphanumerics/hyphens.'
         );
      }

      // !
      $temp = rtrim(sys_get_temp_dir(), '/');
      $owner = self::identify();
      // ? Whose root it is cannot be told: none is trusted
      if ($owner === null) {
         throw new RuntimeException('Cannot tell the effective user: no test temporaries root is trusted.');
      }
      $root = self::$roots[$temp] ?? "{$temp}/" . self::ROOT . "-{$owner}";
      if (is_dir($root) === false) {
         @mkdir($root, 0o755, true);
      }
      // ? A root another account planted (or a link, a file) would let it swap
      //   the reservations made under it: never used — this process takes a
      //   root of its own, under a name no other account can guess
      if (self::secure($root, $owner) === false) {
         $root = "{$temp}/" . self::ROOT . "-{$owner}-" . getmypid() . '-' . bin2hex(random_bytes(8));
         if (@mkdir($root, 0o755) === false || self::secure($root, $owner) === false) {
            throw new RuntimeException("Cannot create a test temporaries root of this user only: {$root}");
         }
      }
      self::$roots[$temp] = $root;

      // @
      $path = "{$root}/" . getmypid() . "-{$name}-" . bin2hex(random_bytes(4));
      if (@mkdir($path, 0o700) === false) {
         throw new RuntimeException("Cannot reserve the test temporary: {$path}");
      }

      // :
      return $path;
   }

   /**
    * Reap orphaned test temporaries.
    *
    * Owned entries are removed when their recorded PID is no longer alive or
    * their age exceeds the PID-reuse guard. Legacy-pattern entries are
    * removed by age alone. Only this user's own entries are reaped: another
    * account's entry is left whole at the top level and never read below it,
    * a root or a legacy directory of ours that others can write is left alone
    * (it may have been moved there), and each directory reaped is set to 0700
    * before it is read (nothing in it can be swapped for a link meanwhile).
    * The two named roots are reaped first; directories are read as streams
    * and at most `BUDGET` entries are examined per call. Never throws —
    * reaping is best-effort by design.
    *
    * @param null|string $temp Temp base to sweep — the system temp dir by
    *        default. Injectable so tests exercise the reaper against a
    *        synthetic base instead of the machine's real scratch space.
    *
    * @return int Number of top-level entries removed.
    */
   public static function sweep (null|string $temp = null): int
   {
      $removed = 0;
      $now = time();
      $temp = rtrim($temp ?? sys_get_temp_dir(), '/');
      $budget = self::BUDGET;
      // ? Reaps only what this user owns: an effective user it cannot name reaps nothing
      $owner = self::identify();
      if ($owner === null) {
         return 0;
      }

      // ! The owned roots of this user: its own, and the one all users shared before
      $own = self::ROOT . "-{$owner}";

      // @ The owned roots, by name — before the temp dir is read, so no entry
      //   ahead of them in it can spend the budget they need
      foreach ([$own, self::ROOT] as $base) {
         $root = "{$temp}/{$base}";
         // ? Only a real directory of this user that only it can write
         if (self::secure($root, $owner)) {
            $removed += self::reap($root, $owner, $budget, $now);
         }
      }

      // @ The roots a process made beside its own, then legacy patterns — read as a stream
      foreach (self::scan($temp) as $base) {
         // ? Out of budget
         if (--$budget < 0) {
            break;
         }
         // ? An owned root: reaped above
         if ($base === $own || $base === self::ROOT) {
            continue;
         }
         // ? A root a process made beside its own (`<ROOT>-<uid>-<pid>-<nonce>`) —
         //   never a copy of the root under another name, nor one another account can write
         if (str_starts_with($base, "{$own}-")) {
            $root = "{$temp}/{$base}";
            if (
               preg_match('/\A[1-9][0-9]*-[0-9a-f]{16}\z/D', substr($base, strlen($own) + 1)) === 1
               && self::secure($root, $owner)
            ) {
               $removed += self::reap($root, $owner, $budget, $now);
               // ? Emptied and its process gone
               if (self::check(substr($base, strlen($own) + 1)) === false) {
                  @rmdir($root);
               }
            }

            continue;
         }
         // ? Not a legacy name
         $legacy = false;
         if (str_starts_with($base, 'bootgly-')) {
            foreach (self::LEGACY as $prefix) {
               if (str_starts_with($base, $prefix)) {
                  $legacy = true;
                  break;
               }
            }
         }
         if ($legacy === false) {
            continue;
         }

         $entry = "{$temp}/{$base}";
         $state = @lstat($entry);
         // ? Not this user's — whatever its type: a privileged sweep passes the sticky bit
         if (is_array($state) === false || (int) $state['uid'] !== $owner) {
            continue;
         }
         // ? A directory another account may write (a group or world bit, or an ACL
         //   that shows as one): it could have moved it here from anywhere (its mtime
         //   travels with it), so it is no temporary of ours
         if (((int) $state['mode'] & 0o170000) === 0o040000 && ((int) $state['mode'] & 0o022) !== 0) {
            continue;
         }

         if ($now - (int) $state['mtime'] > self::LEGACY_TTL) {
            $removed += (int) self::purge($entry, $owner, $budget);
         }
      }

      // :
      return $removed;
   }

   /**
    * Tell whether the process a name is tagged with (`<pid>-…`) is alive —
    * false for a name with no PID; fail-safe true when neither `posix_kill`
    * nor `/proc` is available to probe a positive PID.
    */
   private static function check (string $base): bool
   {
      $separator = strpos($base, '-');
      $PID = $separator === false ? 0 : (int) substr($base, 0, $separator);
      if ($PID <= 0) {
         return false;
      }

      // ? Without ext-posix or /proc, never reap a live-looking PID early — let OWNED_TTL age it out
      if (function_exists('posix_kill') === false && @is_dir('/proc') === false) {
         return true;
      }

      // :
      return Process::check($PID);
   }

   /**
    * Reap the entries of one owned root (`<pid>-<name>-<nonce>`) whose
    * process is gone, or that are older than the PID-reuse guard — this
    * user's only.
    *
    * @return int Number of entries removed.
    */
   private static function reap (string $root, int $owner, int &$budget, int $now): int
   {
      $removed = 0;

      // @@
      foreach (self::scan($root) as $base) {
         // ? Out of budget
         if (--$budget < 0) {
            break;
         }

         $entry = "{$root}/{$base}";
         $state = @lstat($entry);
         // ? Not this user's
         if (is_array($state) === false || (int) $state['uid'] !== $owner) {
            continue;
         }

         if (self::check($base) === false || $now - (int) $state['mtime'] > self::OWNED_TTL) {
            $removed += (int) self::purge($entry, $owner, $budget);
         }
      }

      // :
      return $removed;
   }

   /**
    * Read the names in one directory as a stream — never as a list held in
    * memory, which a directory filled with entries would exhaust.
    *
    * @return Generator<int,string>
    */
   private static function scan (string $directory): Generator
   {
      $Directory = @opendir($directory);
      // ?
      if ($Directory === false) {
         return;
      }

      try {
         // @@
         while (($name = readdir($Directory)) !== false) {
            if ($name !== '.' && $name !== '..') {
               yield $name;
            }
         }
      }
      finally {
         closedir($Directory);
      }
   }

   /**
    * Check that an owned root is a real directory of the effective user that
    * only that user can write — never narrowed: a loose one may have been
    * moved in by an account that can write it, so it is no root of ours.
    */
   private static function secure (string $root, null|int $owner): bool
   {
      // ! Fresh: the root may have been made or changed since the last stat
      clearstatcache(true, $root);
      $state = @lstat($root);

      // ? Not there, a link, or not a directory
      if (is_array($state) === false || ((int) $state['mode'] & 0o170000) !== 0o040000) {
         return false;
      }
      // ? Another account's directory (or an owner that cannot be told)
      if ($owner === null || (int) $state['uid'] !== $owner) {
         return false;
      }

      // : Writable by this user alone
      return ((int) $state['mode'] & 0o022) === 0;
   }

   /**
    * Name the effective user — the owner of a file this process creates
    * when ext-posix is missing; null when it cannot be told.
    */
   private static function identify (): null|int
   {
      // ?: ext-posix
      if (function_exists('posix_geteuid')) {
         return posix_geteuid();
      }

      // !
      $probe = @tempnam(sys_get_temp_dir(), 'bootgly-owner-');
      // ?
      if ($probe === false) {
         return null;
      }

      // @
      $owner = @fileowner($probe);
      @unlink($probe);

      // :
      return $owner === false ? null : $owner;
   }

   /**
    * Remove one entry (file, link or directory tree) without following links,
    * descending only into directories of `$owner`: one is set to 0700 before
    * it is read — writable by this user alone, so no other account can swap
    * an entry in it for a link while it is emptied, and readable even when a
    * test left it read-only. Another account's directory is never read: it is
    * removed only when empty. Each entry examined spends `$budget`.
    */
   private static function purge (string $path, int $owner, int &$budget): bool
   {
      try {
         $budget--;
         clearstatcache(true, $path);
         $state = @lstat($path);
         // ? Gone already
         if (is_array($state) === false) {
            return false;
         }
         // ? A file or a link: removed as itself, never followed
         if (((int) $state['mode'] & 0o170000) !== 0o040000) {
            return @unlink($path);
         }
         // ? Another account's directory: never read, removed only when empty
         if ((int) $state['uid'] !== $owner) {
            return @rmdir($path);
         }
         // ! Writable and readable by this user alone while it is read
         if (((int) $state['mode'] & 0o777) !== 0o700 && @chmod($path, 0o700) === false) {
            return false;
         }

         // @@
         foreach (self::scan($path) as $entry) {
            // ? Out of budget: the rest waits for the next sweep
            if ($budget <= 0) {
               break;
            }

            self::purge("{$path}/{$entry}", $owner, $budget);
         }

         // :
         return @rmdir($path);
      }
      catch (Throwable) {
         // ? Permission/race issues on shared /tmp — leave the entry behind
         return false;
      }
   }
}
