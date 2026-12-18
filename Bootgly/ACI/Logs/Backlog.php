<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Logs;


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_STORAGE_DIR;
use const BOOTGLY_WORKING_DIR;
use const SEEK_END;
use function array_keys;
use function array_unique;
use function array_values;
use function basename;
use function clearstatcache;
use function ctype_digit;
use function defined;
use function dirname;
use function fclose;
use function feof;
use function fgets;
use function file_exists;
use function fileinode;
use function filemtime;
use function filesize;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function hrtime;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function json_decode;
use function realpath;
use function rtrim;
use function scandir;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;
use function usort;
use Generator;
use SplPriorityQueue;

use Bootgly\ACI\Logs\Data\Record;


/**
 * Reads the log records a directory of JSON-line sinks has persisted — the backlog —
 * and follows the same files for records appended after the read started.
 */
class Backlog
{
   // Parity with the live tap frame cap (PipeHandler::MAX_FRAME_BYTES).
   public const int MAX_LINE_BYTES = 65536;
   private const float LOCAL_RESCAN_TTL = 2.0;

   // * Config
   public string $directory;
   public bool $rotations;
   /**
    * Additional log directories scanned alongside `$directory`.
    *
    * @var array<int,string>
    */
   public array $directories;


   /**
    * @param string $directory Directory holding `*.log` JSON-line files (e.g. `storage/logs/`).
    * @param bool $rotations Whether rotated archives (`*.log.N`) join the backlog.
    * @param array<int,string> $directories Additional log directories scanned alongside `$directory`.
    */
   public function __construct (string $directory, bool $rotations = true, array $directories = [])
   {
      // * Config
      $this->directory = rtrim($directory, '/') . '/';
      $this->rotations = $rotations;
      $this->directories = [];
      foreach ($directories as $extra) {
         $this->directories[] = rtrim($extra, '/') . '/';
      }
   }

   /**
    * List the log files in the directory — rotated archives (oldest first) before their
    * active file, so per-file order follows append order.
    *
    * Discovers active `.log` files in `$directory`, its immediate non-symlink
    * subdirectories (`<dir>/<project>/*.log`), any explicit `$directories`, and
    * — when `$directory` is the kit's `storage/logs/` — every non-symlink
    * `storage/projects/<scope>/logs/` subtree. Symbolic links are never followed.
    *
    * @param float $since Skip rotated archives last modified before this UNIX timestamp (0 = all).
    * @return array<int,string> Absolute file paths.
    */
   public function scan (float $since = 0.0): array
   {
      // ! Active files + rotations, grouped per active file
      $actives = $this->discover();
      $files = [];
      foreach ($actives as $active) {
         if ($this->rotations === true) {
            $archives = $this->rotate($active);
            // @ Highest numeric suffix = oldest content (x.log.3 before x.log.1)
            usort($archives, static function (string $a, string $b): int {
               $an = (int) substr($a, (int) strrpos($a, '.') + 1);
               $bn = (int) substr($b, (int) strrpos($b, '.') + 1);
               return $bn <=> $an;
            });
            foreach ($archives as $archive) {
               // ? Bound --since reads: a rotation finished before the cutoff holds nothing newer
               if ($since > 0.0 && (float) @filemtime($archive) < $since) {
                  continue;
               }
               $files[] = $archive;
            }
         }
         $files[] = $active;
      }

      // :
      return $files;
   }

   /**
    * Discover every active non-symlink `.log` file across `$directory` (top-level
    * plus direct non-symlink subdirectories), any explicit `$directories`, and
    * per-project `storage/projects/<scope>/logs/` directories when reading the
    * kit's `storage/logs/`.
    *
    * @param null|array<int,string> $localDirectories Cached project-local `storage/logs/` directories,
    *    or `null` to discover them now.
    * @return array<int,string>
    */
   private function discover (null|array $localDirectories = null): array
   {
      $files = $this->collect($this->directory);

      foreach ($this->directories as $extra) {
         foreach ($this->collect($extra) as $file) {
            $files[] = $file;
         }
      }

      // @ Kit log root also discovers legacy `storage/projects/<scope>/logs/` and
      //   project-local `projects/<rel>/storage/logs/` subtrees
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
         if ($this->directory === "{$storage}/logs/") {
            $projects = "{$storage}/projects";
            if (is_link($storage) === false && is_link($projects) === false && is_dir($projects)) {
               $entries = @scandir($projects);
               if ($entries !== false) {
                  foreach ($entries as $entry) {
                     if ($entry === '.' || $entry === '..') {
                        continue;
                     }
                     $projectDir = "{$projects}/{$entry}";
                     if (is_link($projectDir) || is_dir($projectDir) === false) {
                        continue;
                     }
                     foreach ($this->collect("{$projectDir}/logs/") as $file) {
                        $files[] = $file;
                     }
                  }
               }
            }

            foreach ($localDirectories ?? $this->locate() as $localLogs) {
               foreach ($this->collect($localLogs) as $file) {
                  $files[] = $file;
               }
            }
         }
      }

      // :
      return array_values(array_unique($files));
   }

   /**
    * Discover project-local `projects/<rel>/storage/logs/` directories across
    * deduplicated working/root base directories.
    *
    * @return array<int,string>
    */
   private function locate (): array
   {
      $candidates = [];
      if (defined('BOOTGLY_WORKING_DIR') === true) {
         $candidates[] = rtrim(BOOTGLY_WORKING_DIR, '/');
      }
      if (defined('BOOTGLY_ROOT_DIR') === true) {
         $candidates[] = rtrim(BOOTGLY_ROOT_DIR, '/');
      }

      $bases = [];
      foreach ($candidates as $candidate) {
         if ($candidate === '') {
            continue;
         }
         $resolved = realpath($candidate);
         $base = $resolved !== false ? rtrim($resolved, '/') : $candidate;
         if ($base !== '' && in_array($base, $bases, true) === false) {
            $bases[] = $base;
         }
      }

      $directories = [];
      foreach ($bases as $base) {
         $localProjects = "{$base}/projects";
         if (is_link($localProjects) === false && is_dir($localProjects)) {
            $this->browse($localProjects, 0, $directories);
         }
      }

      // :
      return array_values(array_unique($directories));
   }

   /**
    * Recursively locate `projects/<rel>/storage/logs/` directories up to depth 4,
    * skipping symlinks and bulky non-project subtrees, and stopping beneath any
    * directory that already contains `storage/`.
    *
    * @param array<int,string> $directories
    */
   private function browse (string $directory, int $depth, array &$directories): void
   {
      if ($depth >= 4 || is_link($directory) || is_dir($directory) === false) {
         return;
      }

      $entries = @scandir($directory);
      if ($entries === false) {
         return;
      }

      foreach ($entries as $entry) {
         if (
            $entry === '.'
            || $entry === '..'
            || $entry === '.git'
            || $entry === 'vendor'
            || $entry === 'node_modules'
            || $entry === 'storage'
            || $entry === 'tmp'
            || $entry === 'public'
            || $entry === 'tests'
            || $entry === 'cache'
            || $entry === 'build'
            || $entry === 'dist'
         ) {
            continue;
         }

         $child = "{$directory}/{$entry}";
         if (is_link($child) || is_dir($child) === false) {
            continue;
         }

         $localStorage = "{$child}/storage";
         if (is_link($localStorage) === false && is_dir($localStorage)) {
            $localLogs = "{$localStorage}/logs/";
            if (is_link(rtrim($localLogs, '/')) === false && is_dir($localLogs)) {
               $directories[] = $localLogs;
            }
            continue;
         }

         $this->browse($child, $depth + 1, $directories);
      }
   }

   /**
    * Collect non-symlink active `.log` files in one directory and its direct
    * non-symlink subdirectories (bounded depth 1).
    *
    * @return array<int,string>
    */
   private function collect (string $directory): array
   {
      $root = rtrim($directory, '/');
      if ($root === '' || is_link($root) || is_dir($root) === false) {
         return [];
      }

      $entries = @scandir($root);
      if ($entries === false) {
         return [];
      }

      $files = [];
      foreach ($entries as $entry) {
         if ($entry === '.' || $entry === '..') {
            continue;
         }
         $path = "{$root}/{$entry}";
         if (is_link($path)) {
            continue;
         }
         if (is_file($path) && str_ends_with($entry, '.log')) {
            $files[] = $path;
            continue;
         }
         // @ Bounded depth (1): immediate non-symlink subdirectories (`logs/{project}/{channel}.log`)
         if (is_dir($path)) {
            $children = @scandir($path);
            if ($children === false) {
               continue;
            }
            foreach ($children as $child) {
               if ($child === '.' || $child === '..') {
                  continue;
               }
               $nested = "{$path}/{$child}";
               if (is_link($nested) === false && is_file($nested) && str_ends_with($child, '.log')) {
                  $files[] = $nested;
               }
            }
         }
      }

      return $files;
   }

   /**
    * Collect non-symlink numeric rotation archives (`<active>.<N>`) beside an active file.
    *
    * @return array<int,string>
    */
   private function rotate (string $active): array
   {
      $dir = dirname($active);
      $base = basename($active);
      $prefix = "{$base}.";
      $prefixLen = strlen($prefix);

      $entries = @scandir($dir);
      if ($entries === false) {
         return [];
      }

      $archives = [];
      foreach ($entries as $entry) {
         if (str_starts_with($entry, $prefix) === false) {
            continue;
         }
         $suffix = substr($entry, $prefixLen);
         if ($suffix === '' || ctype_digit($suffix) === false) {
            continue;
         }
         $path = "{$dir}/{$entry}";
         if (is_link($path) === false && is_file($path)) {
            $archives[] = $path;
         }
      }

      return $archives;
   }

   /**
    * Read every persisted record, merged ascending by timestamp across files.
    *
    * Malformed lines and lines above MAX_LINE_BYTES are skipped. Each line is rebuilt
    * through Record::import(), so provenance defaults to `framework` and the instance to
    * '' for legacy lines.
    *
    * @param float $since Only records stamped at or after this UNIX timestamp (0 = all).
    * @return Generator<int,Record>
    */
   public function read (float $since = 0.0): Generator
   {
      // ! One reader per file; a k-way merge keyed by record timestamp
      $Readers = [];
      foreach ($this->scan($since) as $index => $file) {
         $Handle = @fopen($file, 'rb');
         if ($Handle === false) {
            continue;
         }
         $Readers[$index] = $Handle;
      }

      /** @var SplPriorityQueue<float,array{0:Record,1:int}> $Queue */
      $Queue = new SplPriorityQueue;
      $advance = function (int $index) use (&$Readers, $Queue, $since): void {
         $Handle = $Readers[$index] ?? null;
         if ($Handle === null) {
            return;
         }
         // @@ Pull the next valid record of this file into the queue
         while (($line = fgets($Handle, self::MAX_LINE_BYTES + 2)) !== false) {
            // ? Oversized line (no newline within the cap): discard through its end
            if (strlen($line) > self::MAX_LINE_BYTES && str_ends_with($line, "\n") === false) {
               while (($rest = fgets($Handle, self::MAX_LINE_BYTES + 2)) !== false) {
                  if (str_ends_with($rest, "\n") === true) {
                     break;
                  }
               }
               continue;
            }

            $data = json_decode($line, true);
            if (is_array($data) === false) {
               continue;
            }

            /** @var array<string,mixed> $data JSON objects decode with string keys */
            $Record = Record::import($data);
            if ($since > 0.0 && $Record->timestamp < $since) {
               continue;
            }

            // @ SplPriorityQueue is a max-heap: negate for ascending time
            $Queue->insert([$Record, $index], -$Record->timestamp);
            return;
         }

         // ? Exhausted
         fclose($Handle);
         unset($Readers[$index]);
      };

      foreach (array_keys($Readers) as $index) {
         $advance($index);
      }

      // @@ Drain ascending, refilling from the emitted record's file
      while ($Queue->isEmpty() === false) {
         /** @var array{0:Record,1:int} $entry */
         $entry = $Queue->extract();
         yield $entry[0];
         $advance($entry[1]);
      }
   }

   /**
    * Follow the directory for content appended after the call — the file-based live lane.
    *
    * Yields raw NDJSON chunks ('' when idle — the caller paces the loop); re-globs so new
    * channel files are picked up, and reopens a file whose inode changed or size shrank
    * (rotation/truncation).
    *
    * @return Generator<int,string>
    */
   public function following (): Generator
   {
      // ! Start at each current end — only NEW content flows
      /** @var array<string,array{0:resource,1:int}> $Handles path => [handle, inode] */
      $Handles = [];
      $open = static function (string $file, bool $end) use (&$Handles): void {
         if (is_link($file)) {
            return;
         }
         $Handle = @fopen($file, 'rb');
         if ($Handle === false) {
            return;
         }
         $stat = fstat($Handle);
         if ($end === true) {
            fseek($Handle, 0, SEEK_END);
         }
         $Handles[$file] = [$Handle, (int) ($stat['ino'] ?? 0)];
      };

      $scanLocal = defined('BOOTGLY_STORAGE_DIR') === true
         && $this->directory === rtrim(BOOTGLY_STORAGE_DIR, '/') . '/logs/';
      $localDirectories = $scanLocal ? $this->locate() : [];
      $lastScan = hrtime(true);

      foreach ($this->discover($localDirectories) as $file) {
         $open($file, true);
      }

      // @@ Poll cycle: rotation/new-file detection + appended bytes — the follow
      //   lane lives as long as its consumer keeps iterating
      while (true) { // @phpstan-ignore-line
         clearstatcache();

         // ? Re-walk project-local `projects/` at most once per TTL instead of every poll cycle
         $now = hrtime(true);
         if ($scanLocal === true && ($now - $lastScan) >= self::LOCAL_RESCAN_TTL * 1_000_000_000) {
            $localDirectories = $this->locate();
            $lastScan = $now;
         }

         // ? New channel files appear mid-follow; rotated files change inode;
         //   copy+truncate keeps the inode but shrinks below our offset
         $chunk = '';
         foreach ($this->discover($localDirectories) as $file) {
            if (isSet($Handles[$file]) === false) {
               $open($file, false);
               continue;
            }
            $inode = (int) @fileinode($file);
            if ($inode !== $Handles[$file][1] && $inode !== 0) {
               // @ Rename rotation: drain the old inode's unread tail before
               //   switching, so no record is lost at the rotation boundary
               while (($tail = fread($Handles[$file][0], self::MAX_LINE_BYTES)) !== false && $tail !== '') {
                  $chunk .= $tail;
               }
               fclose($Handles[$file][0]);
               unset($Handles[$file]);
               $open($file, false);
            }
            else if ((int) @filesize($file) < (int) ftell($Handles[$file][0])) {
               // @ Truncation (same inode, size below our offset): restart at zero
               fseek($Handles[$file][0], 0);
            }
         }

         // @ Read appended bytes from every followed file
         foreach ($Handles as $file => [$Handle, $inode]) {
            if (file_exists($file) === false) {
               fclose($Handle);
               unset($Handles[$file]);
               continue;
            }
            // @@ fread directly: feof() latches true at EOF and would mask later appends
            while (true) {
               $bytes = fread($Handle, self::MAX_LINE_BYTES);
               if ($bytes === false || $bytes === '') {
                  break;
               }
               $chunk .= $bytes;
            }
         }

         yield $chunk;
      }
   }
}
