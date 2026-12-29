<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues\Drivers;


use function array_key_exists;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function count;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function floor;
use function fopen;
use function fwrite;
use function hrtime;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function lstat;
use function max;
use function microtime;
use function mkdir;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function random_bytes;
use function rename;
use function rewind;
use function scandir;
use function serialize;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function time;
use function umask;
use function unlink;
use RuntimeException;

use Bootgly\ABI\Context;
use Bootgly\ABI\IO\FS\File as FSFile;
use Bootgly\ACI\Queues\Driver;
use Bootgly\ACI\Queues\Job;


/**
 * Filesystem queue driver (default).
 *
 * Always available — no extension required. Per queue:
 * `storage/queues/<name>/{ready,reserved,failed}/` (or
 * `storage/projects/<scope>/queues/<name>/...` when a project is mounted).
 * A job is one file named `<available-ts>-<monotonic-seq>-<id>.job`
 * (zero-padded ts + 16-hex monotonic sequence → lexical order == strict FIFO/due order;
 * legacy `<available-ts>-<id>.job` files remain readable and claimable).
 *
 * enqueue   = serialize + atomic temp+rename into `ready/` (`FSFile->replace()`, honoring
 *             `Config::$durable`: a worker never sees a partial job).
 * reserve   = scan `ready/` in order, atomic rename of the first due file into
 *             `reserved/` — the rename IS the claim, so competing workers never
 *             pick the same job (a true lost race vanishes and moves on; permission
 *             or filesystem errors throw; corrupt records are quarantined into `failed/`
 *             and throw).
 * complete  = unlink the reserved file (returns false if the reservation is missing or unlink fails).
 * release   = atomically claim the reserved file, rewrite into `ready/` with a future ts (and one more attempt), then unlink the staged claim.
 * bury      = atomically move the reserved file into `failed/` (returns false if the reservation was lost).
 * recover   = atomically claim reserved files older than the visibility timeout and return them to `ready/` (corrupt ones are quarantined).
 */
class File extends Driver
{
   /**
    * Pattern matching crash-orphaned staging files in `reserved/` created by `reserve()`, `release()` or `recover()`.
    */
   private const string STAGING_PATTERN = '/^\.(?:claim|release|recover)-(?:(\d+)-)?[0-9a-f]{16}-([^.].*\.job)$/D';
   /**
    * Maximum tracked claim entries (live + tombstones) kept per queue before evicting the oldest tombstones.
    */
   private const int TOMBSTONE_LIMIT = 4096;

   // * Metadata
   /**
    * Process-local monotonic sequence guard (combines `hrtime(true)` with an in-process counter).
    */
   private static int $sequence = 0;
   /**
    * Reserved filenames claimed by this driver instance, keyed by queue name and job id.
    *
    * @var array<string,array<string,string>>
    */
   private array $claimed = [];
   /**
    * Current Unix timestamp, in whole seconds, from the Config Clock.
    */
   private int $now {
      get => $this->Config->Clock->time;
   }


   /**
    * Write the job as an atomic `ready/` file, stamping its availability.
    *
    * @param string $queue Target queue name.
    * @param Job $Job Job to enqueue.
    */
   public function enqueue (string $queue, Job $Job): bool
   {
      // ! Stamp availability so the file name matches the serialized state
      if ($Job->available <= 0) {
         // ! A hook read passed straight to a call crashes PHP 8.5's tracing JIT
         $now = $this->now;
         $Job->postpone($now);
      }

      // @
      $ready = $this->locate($queue, 'ready');

      // :
      return $this->write($ready, $this->format($Job->available, $Job->id), serialize($Job));
   }

   /**
    * Atomically claim the next due `ready/` file by renaming it into `reserved/`.
    *
    * @param string $queue Queue to claim from.
    */
   public function reserve (string $queue): null|Job
   {
      $now = $this->now;

      $ready = $this->locate($queue, 'ready');
      $this->verify($ready);
      // ?
      if (is_dir($ready) === false) {
         return null;
      }

      $reserved = $this->locate($queue, 'reserved');

      // @ Files come back lexically sorted == by due timestamp and monotonic sequence
      foreach ($this->scan($ready) as $file) {
         // ? Not due yet — every later file is due even later (sorted), so stop
         if ((int) explode('-', $file, 2)[0] > $now) {
            break;
         }

         $this->prepare($reserved);

         $source = "{$ready}/{$file}";
         $target = "{$reserved}/{$file}";
         $claimMs = (int) floor(microtime(true) * 1000);
         $nonce = bin2hex(random_bytes(8));
         $staged = "{$reserved}/.claim-{$claimMs}-{$nonce}-{$file}";

         // ? Atomic claim into hidden staging: the rename winner owns the job
         if (@rename($source, $staged) === false) {
            // ? Source vanished — another worker won the race
            clearstatcache(true, $source);
            if (file_exists($source) === false) {
               continue;
            }

            throw new RuntimeException("Failed to reserve job file {$file} on queue {$queue}.");
         }

         // ? Never follow symlinks or open/chmod non-regular or hardlinked files (FIFO, dir, device, nlink > 1)
         clearstatcache(true, $staged);
         $stat = @lstat($staged);
         if (is_array($stat) === false) {
            continue;
         }
         if (((int) $stat['mode'] & 0170000) !== 0100000 || (int) $stat['nlink'] !== 1) {
            try {
               $this->quarantine($queue, $staged, $file);
            }
            catch (RuntimeException $Exception) {
               clearstatcache(true, $staged);
               if (is_array(@lstat($staged)) === false) {
                  continue;
               }

               throw $Exception;
            }

            throw new RuntimeException("Non-regular or hardlinked job file {$file} quarantined on queue {$queue}.");
         }

         // ! Open without O_CREAT, read bytes, and rewrite byte 0 in-place so the
         //   kernel updates mtime to now BEFORE publishing into `reserved/` — closing
         //   the rename()+touch() race against concurrent recover()/clear() without
         //   ever creating 0-byte ghost files.
         $raw = false;
         $handle = @fopen($staged, 'r+b');
         if ($handle === false) {
            // ? Concurrent clear() removed the staged file before open
            clearstatcache(true, $staged);
            if (file_exists($staged) === false) {
               continue;
            }

            // @ Restore owner write permission on a read-only (e.g. 0400) job file
            //   so byte-0 rewrite still refreshes mtime (chmod never creates on ENOENT)
            if (@chmod($staged, 0600) === true) {
               $handle = @fopen($staged, 'r+b');
               if ($handle === false) {
                  clearstatcache(true, $staged);
                  if (file_exists($staged) === false) {
                     continue;
                  }
               }
            }
         }

         if ($handle !== false) {
            $raw = stream_get_contents($handle);
            if (is_string($raw) === true && $raw !== '') {
               rewind($handle);
               @fwrite($handle, $raw[0]);
            }
            fclose($handle);
         }
         else {
            // ! Read-only fallback (e.g. foreign-owned 0444 fixture or EROFS)
            $raw = @file_get_contents($staged);
         }

         $Job = is_string($raw) === true ? $this->decode($raw) : null;
         // ? Corrupt record — quarantine into failed/ and fail loudly (never silent @unlink)
         if ($Job === null) {
            clearstatcache(true, $staged);
            if (file_exists($staged) === false) {
               continue;
            }

            try {
               $this->quarantine($queue, $staged, $file);
            }
            catch (RuntimeException $Exception) {
               clearstatcache(true, $staged);
               if (file_exists($staged) === false) {
                  continue;
               }

               throw $Exception;
            }

            throw new RuntimeException("Corrupt job file {$file} quarantined on queue {$queue}.");
         }

         // @ Publish into reserved/ already carrying fresh mtime === now
         if (@rename($staged, $target) === false) {
            clearstatcache(true, $staged);
            if (file_exists($staged) === false) {
               continue;
            }

            throw new RuntimeException("Failed to reserve job file {$file} on queue {$queue}.");
         }

         $this->claimed[$queue][$Job->id] = $file;

         // :
         return $Job;
      }

      // :
      return null;
   }

   /**
    * Delete the job's reserved file.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to acknowledge.
    */
   public function complete (string $queue, Job $Job): bool
   {
      $reserved = $this->locate($queue, 'reserved');
      $this->verify($reserved);
      $file = $this->find($queue, $reserved, $Job);

      // ? Reservation already gone (reaped or never claimed)
      if ($file === null) {
         if (($this->claimed[$queue][$Job->id] ?? '') !== '') {
            $this->retire($queue, $Job->id);
         }

         return false;
      }

      if (@unlink($file) === false) {
         clearstatcache(true, $file);
         if (file_exists($file) === false && ($this->claimed[$queue][$Job->id] ?? '') !== '') {
            $this->retire($queue, $Job->id);
         }

         return false;
      }

      $this->retire($queue, $Job->id);

      // :
      return true;
   }

   /**
    * Requeue the job into `ready/` with a later availability and one more attempt.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to requeue.
    * @param int $delay Seconds until the job becomes due again.
    */
   public function release (string $queue, Job $Job, int $delay = 0): bool
   {
      $reserved = $this->locate($queue, 'reserved');
      $this->verify($reserved);
      $old = $this->find($queue, $reserved, $Job);
      // ? Reservation already gone (reaped or never claimed)
      if ($old === null) {
         if (($this->claimed[$queue][$Job->id] ?? '') !== '') {
            $this->retire($queue, $Job->id);
         }

         return false;
      }

      // @ Atomically claim the reserved file before writing the requeued copy
      $stageMs = (int) floor(microtime(true) * 1000);
      $nonce = bin2hex(random_bytes(8));
      $base = basename($old);
      $staging = "{$reserved}/.release-{$stageMs}-{$nonce}-{$base}";
      if (@rename($old, $staging) === false) {
         clearstatcache(true, $old);
         if (file_exists($old) === false && ($this->claimed[$queue][$Job->id] ?? '') !== '') {
            $this->retire($queue, $Job->id);
         }

         return false;
      }

      // ! Build an updated copy first so a failed write never mutates $Job in memory
      $Updated = clone $Job;
      $Updated->attempt();
      $Updated->postpone($this->now + $delay);

      $ready = $this->locate($queue, 'ready');
      $name = $this->format($Updated->available, $Updated->id);
      if ($this->write($ready, $name, serialize($Updated)) === false) {
         @rename($staging, $old);

         return false;
      }

      // @ Drop the staged reserved file once the new ready file is in place
      if (@unlink($staging) === false) {
         clearstatcache(true, $staging);
         if (file_exists($staging) === true) {
            if (@unlink("{$ready}/{$name}") === true) {
               @rename($staging, $old);
            }

            return false;
         }
      }

      $this->retire($queue, $Job->id);
      $Job->attempt();
      $Job->postpone($Updated->available);

      // :
      return true;
   }

   /**
    * Move the job's reserved file into the `failed/` dead-letter directory.
    *
    * Returns `false` if the reservation was already lost.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to dead-letter.
    */
   public function bury (string $queue, Job $Job): bool
   {
      $reserved = $this->locate($queue, 'reserved');
      $this->verify($reserved);
      $old = $this->find($queue, $reserved, $Job);
      // ? Reservation already gone (reaped or never claimed)
      if ($old === null) {
         if (($this->claimed[$queue][$Job->id] ?? '') !== '') {
            $this->retire($queue, $Job->id);
         }

         return false;
      }

      $failed = $this->locate($queue, 'failed');
      $this->prepare($failed);

      $name = basename($old);
      if (@rename($old, "{$failed}/{$name}") === false) {
         clearstatcache(true, $old);
         if (file_exists($old) === false && ($this->claimed[$queue][$Job->id] ?? '') !== '') {
            $this->retire($queue, $Job->id);
         }

         return false;
      }

      $this->retire($queue, $Job->id);

      // :
      return true;
   }

   /**
    * Return `reserved/` files older than the visibility timeout to `ready/`.
    *
    * Corrupt reserved files are quarantined into `failed/` and reported via `RuntimeException`.
    * Expired crash-orphaned `.claim-*`, `.release-*` and `.recover-*` staging files are recovered or quarantined too.
    *
    * @param string $queue Queue to recover stale claims for.
    */
   public function recover (string $queue): int
   {
      $reserved = $this->locate($queue, 'reserved');
      $this->verify($reserved);
      // ?
      if (is_dir($reserved) === false) {
         return 0;
      }

      $now = $this->now;
      // ! Staleness is wall-clock vs filemtime/stage timestamp (both real time), never the Config clock
      $wall = time();
      $deadline = $wall - $this->Config->visibility;
      $stageGrace = max(1, $this->Config->visibility);
      $stageDeadline = $wall - $stageGrace;
      $nowMs = (int) floor(microtime(true) * 1000);
      $stageDeadlineMs = $nowMs - ($stageGrace * 1000);

      $ready = $this->locate($queue, 'ready');
      $count = 0;
      $quarantined = [];

      // @@ Scan normal reserved files and expired crash-orphaned staging files
      foreach ($this->scan($reserved, staged: true) as $entry) {
         $stageRaw = null;
         if (str_starts_with($entry, '.') === true) {
            if (preg_match(self::STAGING_PATTERN, $entry, $matches) !== 1) {
               continue;
            }
            if ($matches[1] !== '') {
               $stageRaw = $matches[1];
            }
            $origFile = $matches[2];
         }
         else {
            $origFile = $entry;
         }

         $entryPath = "{$reserved}/{$entry}";

         // ? Inspect entry without following symlinks; non-regular or hardlinked entries are immediately due for quarantine
         clearstatcache(true, $entryPath);
         $entryStat = @lstat($entryPath);
         if (is_array($entryStat) === false) {
            continue;
         }
         if (((int) $entryStat['mode'] & 0170000) === 0100000 && (int) $entryStat['nlink'] === 1) {
            // ? Still within the visibility window
            if ($stageRaw !== null) {
               if (strlen($stageRaw) >= 13) {
                  if ((int) $stageRaw > $stageDeadlineMs) {
                     continue;
                  }
               }
               elseif ((int) $stageRaw >= $stageDeadline) {
                  continue;
               }
            }
            else {
               $mtime = (int) $entryStat['mtime'];
               if ($this->Config->visibility > 0 ? $mtime >= $deadline : $mtime > $deadline) {
                  continue;
               }
            }
         }

         // @ Atomically claim the expired reserved file before reading or requeuing it
         $claimMs = (int) floor(microtime(true) * 1000);
         $nonce = bin2hex(random_bytes(8));
         $claimed = "{$reserved}/.recover-{$claimMs}-{$nonce}-{$origFile}";
         if (@rename($entryPath, $claimed) === false) {
            clearstatcache(true, $entryPath);
            if (is_array(@lstat($entryPath)) === false) {
               continue;
            }

            throw new RuntimeException("Failed to claim expired reserved job file {$origFile} on queue {$queue}.");
         }

         // ? Never follow symlinks or open non-regular or hardlinked files (FIFO, dir, device, dangling symlink, nlink > 1)
         clearstatcache(true, $claimed);
         $claimedStat = @lstat($claimed);
         if (is_array($claimedStat) === false) {
            continue;
         }
         if (((int) $claimedStat['mode'] & 0170000) !== 0100000 || (int) $claimedStat['nlink'] !== 1) {
            try {
               $this->quarantine($queue, $claimed, $origFile);
            }
            catch (RuntimeException $Exception) {
               clearstatcache(true, $claimed);
               $remainingStat = @lstat($claimed);
               if (is_array($remainingStat) === false) {
                  continue;
               }
               @rename($claimed, $entryPath);

               throw $Exception;
            }
            $quarantined[] = $origFile;
            continue;
         }

         $Job = $this->load($claimed);
         if ($Job === null) {
            // ? Concurrent clear() removed the staged claim before load() finished
            clearstatcache(true, $claimed);
            $afterLoadStat = @lstat($claimed);
            if (is_array($afterLoadStat) === false) {
               continue;
            }

            // @ Quarantine corrupt reserved file into failed/ instead of leaving it forever
            try {
               $this->quarantine($queue, $claimed, $origFile);
            }
            catch (RuntimeException $Exception) {
               clearstatcache(true, $claimed);
               $afterFailStat = @lstat($claimed);
               if (is_array($afterFailStat) === false) {
                  continue;
               }
               @rename($claimed, $entryPath);

               throw $Exception;
            }
            $quarantined[] = $origFile;
            continue;
         }

         // @ Make it due now and move it back to ready
         $Job->postpone($now);
         $newName = $this->format($now, $Job->id);
         if ($this->write($ready, $newName, serialize($Job)) === false) {
            @rename($claimed, $entryPath);

            throw new RuntimeException("Failed to requeue expired reserved job file {$origFile} on queue {$queue}.");
         }

         // @ Drop the staged claim file; rollback the new ready file and restore the reserved file if unlink fails
         if (@unlink($claimed) === false) {
            clearstatcache(true, $claimed);
            if (is_array(@lstat($claimed)) === true) {
               if (@unlink("{$ready}/{$newName}") === true) {
                  @rename($claimed, $entryPath);
               }

               throw new RuntimeException("Failed to remove claimed reserved job file {$origFile} on queue {$queue}.");
            }
         }

         if (($this->claimed[$queue][$Job->id] ?? null) === $origFile) {
            $this->retire($queue, $Job->id);
         }
         $count++;
      }

      if ($quarantined !== []) {
         $files = implode(', ', $quarantined);
         throw new RuntimeException("Quarantined corrupt reserved job file(s) on queue {$queue}: {$files}.");
      }

      // :
      return $count;
   }

   /**
    * Count the `ready/` files for a queue.
    *
    * @param string $queue Queue to count.
    */
   public function count (string $queue): int
   {
      $ready = $this->locate($queue, 'ready');
      $this->verify($ready);
      // ?
      if (is_dir($ready) === false) {
         return 0;
      }

      // :
      return count($this->scan($ready));
   }

   /**
    * Delete every `ready/`, `reserved/` and `failed/` file for a queue.
    *
    * Returns `false` if any existing file could not be removed.
    *
    * @param string $queue Queue to clear.
    */
   public function clear (string $queue): bool
   {
      $this->verify($this->locate($queue));
      $cleared = true;

      foreach (['ready', 'reserved', 'failed'] as $sub) {
         $dir = $this->locate($queue, $sub);
         if (is_dir($dir) === false) {
            continue;
         }

         foreach ($this->scan($dir, staged: $sub === 'reserved') as $file) {
            $filePath = "{$dir}/{$file}";
            if (@unlink($filePath) === false) {
               clearstatcache(true, $filePath);
               if (file_exists($filePath) === true) {
                  $cleared = false;
               }
            }
         }
      }

      if ($cleared === true) {
         unset($this->claimed[$queue]);
      }

      // :
      return $cleared;
   }

   /**
    * Enumerate queue directories under `Config::$path`.
    *
    * @return list<string>
    */
   public function list (): array
   {
      $path = $this->Config->path;
      if (is_dir($path) === false) {
         return [];
      }

      $entries = @scandir($path);
      if ($entries === false) {
         return [];
      }

      $names = [];
      foreach ($entries as $entry) {
         if ($entry === '.' || $entry === '..') {
            continue;
         }
         if (is_dir("{$path}/{$entry}") === true) {
            $names[] = $entry;
         }
      }

      sort($names);

      // :
      return $names;
   }

   // ---

   /**
    * Mint a strictly monotonic sequence number for same-second FIFO ordering.
    */
   private static function stamp (): int
   {
      $now = (int) hrtime(true);
      if ($now <= self::$sequence) {
         $now = self::$sequence + 1;
      }
      self::$sequence = $now;

      // :
      return $now;
   }

   /**
    * Resolve a queue sub-directory, sanitising the queue name.
    */
   private function locate (string $queue, string $sub = ''): string
   {
      $name = preg_replace('/[^A-Za-z0-9_\-]/', '_', $queue) ?? 'default';
      $base = "{$this->Config->path}/{$name}";

      // :
      return $sub === '' ? $base : "{$base}/{$sub}";
   }

   /**
    * Build a job file name: zero-padded due timestamp + monotonic hex sequence + id (lexical == strict FIFO/due order).
    */
   private function format (int $available, string $id): string
   {
      // :
      return sprintf('%011d-%016x-%s.job', $available, self::stamp(), $id);
   }

   /**
    * Locate a job's reserved file (O(1) via the instance's claimed map without fallthrough on loss,
    * or timestamp-matched scan for untracked cross-instance calls and legacy `<ts>-<id>.job` filenames).
    */
   private function find (string $queue, string $reserved, Job $Job): null|string
   {
      // ?: Fast path — file claimed by this driver instance (never fall through to another worker's claim)
      if (array_key_exists($Job->id, $this->claimed[$queue] ?? []) === true) {
         $tracked = $this->claimed[$queue][$Job->id];
         if ($tracked === '') {
            return null;
         }

         $path = "{$reserved}/{$tracked}";
         clearstatcache(true, $path);

         return is_file($path) === true ? $path : null;
      }

      // ? No reserved directory to scan
      if (is_dir($reserved) === false) {
         return null;
      }

      // @@ Untracked cross-instance scan (requires matching availability timestamp prefix)
      $prefix = sprintf('%011d', $Job->available);
      $pattern = '/^' . preg_quote($prefix, '/') . '(?:-[0-9a-f]{16})?-' . preg_quote($Job->id, '/') . '\.job$/';
      foreach ($this->scan($reserved) as $entry) {
         if (preg_match($pattern, $entry) === 1) {
            return "{$reserved}/{$entry}";
         }
      }

      // :
      return null;
   }

   /**
    * Record a tombstone for a finished or lost claim so stale duplicate calls never fall through
    * to the untracked prefix scan, while bounding per-queue tombstone memory on long-running workers.
    */
   private function retire (string $queue, string $id): void
   {
      unset($this->claimed[$queue][$id]);
      $this->claimed[$queue][$id] = '';

      $overflow = count($this->claimed[$queue]) - self::TOMBSTONE_LIMIT;
      if ($overflow <= 0) {
         return;
      }

      foreach ($this->claimed[$queue] as $key => $value) {
         if ($value !== '' || $key === $id) {
            continue;
         }

         unset($this->claimed[$queue][$key]);
         if (--$overflow <= 0) {
            break;
         }
      }
   }

   /**
    * Move a corrupt `.job` file into `failed/corrupt-<file>`; throw if quarantine fails.
    */
   private function quarantine (string $queue, string $path, string $file): string
   {
      $failed = $this->locate($queue, 'failed');
      $this->prepare($failed);

      $target = "{$failed}/corrupt-{$file}";
      if (@rename($path, $target) === false) {
         throw new RuntimeException(
            "Corrupt job file {$file} on queue {$queue} could not be quarantined into {$failed}."
         );
      }

      // :
      return $target;
   }

   /**
    * List `.job` files in a directory, lexically sorted (== due order).
    *
    * When `$staged` is `true`, `.claim-*.job`, `.release-*.job` and `.recover-*.job` staging files
    * are included alongside normal `.job` files (still skipping `.`, `..`, and `.tmp` files).
    *
    * @return array<int,string>
    */
   private function scan (string $dir, bool $staged = false): array
   {
      $entries = @scandir($dir);
      // ?
      if ($entries === false) {
         clearstatcache(true, $dir);
         if (is_dir($dir) === false) {
            return [];
         }

         throw new RuntimeException("Failed to scan queue directory {$dir}.");
      }

      $files = [];
      foreach ($entries as $entry) {
         if (str_ends_with($entry, '.job') === false) {
            continue;
         }

         if (str_starts_with($entry, '.') === false) {
            $files[] = $entry;
         }
         elseif (
            $staged === true
            && (
               str_starts_with($entry, '.claim-') === true
               || str_starts_with($entry, '.release-') === true
               || str_starts_with($entry, '.recover-') === true
            )
         ) {
            $files[] = $entry;
         }
      }

      // :
      return $files;
   }

   /**
    * Fail closed when a queue directory targets an unsafe project storage context.
    */
   private function verify (string $dir, bool $create = false): void
   {
      if (Context::prepare($dir, create: $create) === false) {
         $reason = Context::$reason;
         $message = $reason !== ''
            ? "Queue directory could not be prepared safely: {$dir} ({$reason})"
            : "Queue directory could not be prepared safely: {$dir}";

         throw new RuntimeException($message);
      }
   }

   /**
    * Ensure a queue directory exists with private `0700` permissions (preparing any shared
    * project ancestors first via `Context::prepare()`).
    */
   private function prepare (string $dir): void
   {
      $this->verify($dir, create: true);
      if (is_dir($dir) === true) {
         return;
      }

      $previous = umask(0077);
      try {
         @mkdir($dir, 0700, true);
      }
      finally {
         umask($previous);
      }

      // ? Fail closed when directory creation fails (e.g. unwritable parent or file obstacle)
      clearstatcache(true, $dir);
      if (is_dir($dir) === false) {
         throw new RuntimeException("Failed to create queue directory: {$dir}");
      }
   }

   /**
    * Atomic write through `FSFile->replace()` (temporary + rename), creating the directory lazily
    * on failure. Job files get private `0600` permissions. Durability follows `Config::$durable`
    * (`false` skips fsyncs for throughput; `true` fsyncs both the job file and its parent directory).
    */
   private function write (string $dir, string $name, string $bytes): bool
   {
      $this->verify($dir, create: true);

      $File = new FSFile("{$dir}/{$name}");
      // ! Private job record permissions (never group- or world-readable)
      $permissions = 0600;
      $durable = $this->Config->durable;

      // ? Create the dir lazily — only when the first write fails
      if ($File->replace($bytes, $permissions, durable: $durable) === true) {
         return true;
      }
      $this->prepare($dir);

      // :
      return $File->replace($bytes, $permissions, durable: $durable);
   }

   /**
    * Read and unserialize a job file; null on a missing or corrupt record.
    */
   private function load (string $path): null|Job
   {
      $bytes = @file_get_contents($path);
      // ?
      if ($bytes === false || $bytes === '') {
         return null;
      }

      // :
      return $this->decode($bytes);
   }
}
