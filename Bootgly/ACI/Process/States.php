<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process;


use const BOOTGLY_STORAGE_DIR;
use function count;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_link;
use function is_string;
use function preg_match;
use function rtrim;
use function scandir;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strrpos;
use function substr;
use Throwable;

use Bootgly\ABI\Context;
use Bootgly\ACI\Process\State;


/**
 * Discovery over the instance registries (`storage/projects/<scope>/pids/` and
 * legacy `storage/pids/`): locate, enumerate and re-authenticate running
 * instances by their ENCODED id — the filename-safe form produced by the
 * project registry (callers encode before calling; this layer never derives
 * names).
 */
class States
{
   /**
    * Locate a running instance's authenticated process data.
    *
    * Searches the active project context (when mounted), the project's own
    * `storage/projects/<id>/pids/` subtree, and legacy `storage/pids/`.
    *
    * @param string $id Encoded registry id (e.g. `Demo~HTTP_Server_CLI`).
    * @param null|string $instance Optional instance qualifier — the bound port for servers,
    *                              the master PID for console instances.
    *
    * @return null|array{master:int,workers:array<int>,retirees:array<int>,started:int,status?:string,type:string,role?:string,host?:string,port?:int,tap?:string,project?:string,AutoTLS?:array<string,mixed>}
    */
   public static function locate (string $id, null|string $instance = null): null|array
   {
      $short = self::normalize($id);

      foreach (self::collect($id) as [$scope, $pidsDir]) {
         $file = $instance !== null
            ? "{$pidsDir}{$short}.{$instance}.json"
            : "{$pidsDir}{$short}.json";
         if (is_link($file) || is_file($file) === false) {
            continue;
         }

         try {
            $State = new State($id, $instance, project: $scope);
         }
         catch (Throwable) {
            continue;
         }

         $data = self::inspect($State);
         if ($data !== null) {
            return $data;
         }
      }

      return null;
   }

   /**
    * List all running instances registered under an encoded id.
    *
    * Discovers instances across both `storage/projects/<id>/pids/` (and active
    * `Context::$project`) and legacy `storage/pids/`.
    *
    * @param string $id Encoded registry id.
    *
    * @return array<string, array{master:int,workers:array<int>,retirees:array<int>,started:int,status?:string,type:string,role?:string,host?:string,port?:int,tap?:string,project?:string,AutoTLS?:array<string,mixed>}>
    *         Keys are instance qualifiers ('' for legacy unqualified files, the bound
    *         port — or console master PID — otherwise)
    */
   public static function scan (string $id): array
   {
      $short = self::normalize($id);
      $prefix = "{$short}.";
      $prefixLen = strlen($prefix);
      $instances = [];

      foreach (self::collect($id) as [$scope, $pidsDir]) {
         $dir = rtrim($pidsDir, '/');
         if (is_link($dir) || is_dir($dir) === false) {
            continue;
         }

         // @ Primary unqualified instance
         $primaryFile = "{$pidsDir}{$short}.json";
         if (
            isSet($instances['']) === false
            && is_link($primaryFile) === false
            && is_file($primaryFile)
         ) {
            try {
               $State = new State($id, null, project: $scope);
               $primary = self::inspect($State);
               if ($primary !== null) {
                  $instances[''] = $primary;
               }
            }
            catch (Throwable) {
            }
         }

         // @ Qualified instances (e.g. Demo~HTTP_Server_CLI.8082.json)
         $entries = @scandir($dir);
         if ($entries === false) {
            continue;
         }
         foreach ($entries as $entry) {
            if (
               str_starts_with($entry, $prefix) === false
               || str_ends_with($entry, '.json') === false
            ) {
               continue;
            }
            $instance = substr($entry, $prefixLen, -5);
            if ($instance === '' || isSet($instances[$instance])) {
               continue;
            }
            $file = "{$pidsDir}{$entry}";
            if (is_link($file) || is_file($file) === false) {
               continue;
            }

            try {
               $State = new State($id, $instance, project: $scope);
               $data = self::inspect($State);
               if ($data !== null) {
                  $instances[$instance] = $data;
               }
            }
            catch (Throwable) {
            }
         }
      }

      return $instances;
   }

   /**
    * Re-authenticate a PID immediately before a control action.
    *
    * @param string $id Encoded registry id.
    * @param string $instance Instance qualifier ('' for the unqualified file).
    * @param int $PID Process to authenticate.
    * @param null|int $parent Required parent PID, when the role demands one.
    *
    * @phpstan-impure The kernel process and flock state can change between calls.
    */
   public static function authenticate (
      string $id,
      string $instance,
      int $PID,
      null|int $parent = null
   ): bool
   {
      $short = self::normalize($id);
      $qualifier = $instance !== '' ? $instance : null;

      foreach (self::collect($id) as [$scope, $pidsDir]) {
         $lock = $qualifier !== null
            ? "{$pidsDir}{$short}.{$qualifier}.lock"
            : "{$pidsDir}{$short}.lock";
         if (is_link($lock) || is_file($lock) === false) {
            continue;
         }

         try {
            $State = new State($id, $qualifier, project: $scope);
         }
         catch (Throwable) {
            continue;
         }

         if ($State->authenticate($PID, $parent)) {
            return true;
         }
      }

      return false;
   }

   /**
    * Resolve the `State` descriptor for an existing instance across per-project
    * and legacy `pids/` registries without creating missing directories.
    *
    * Prefers a live authenticated instance; otherwise returns the first
    * existing safe `State` (for reading tombstones/stale records).
    *
    * @param string $id Encoded registry id.
    * @param null|string $instance Optional instance qualifier.
    */
   public static function resolve (string $id, null|string $instance = null): null|State
   {
      $short = self::normalize($id);
      $Fallback = null;

      foreach (self::collect($id) as [$scope, $pidsDir]) {
         $pidFile = $instance !== null
            ? "{$pidsDir}{$short}.{$instance}.json"
            : "{$pidsDir}{$short}.json";
         $lockFile = $instance !== null
            ? "{$pidsDir}{$short}.{$instance}.lock"
            : "{$pidsDir}{$short}.lock";

         if (
            (is_link($pidFile) || is_file($pidFile) === false)
            && (is_link($lockFile) || is_file($lockFile) === false)
         ) {
            continue;
         }

         try {
            $State = new State($id, $instance, project: $scope);
         }
         catch (Throwable) {
            continue;
         }

         if (self::inspect($State) !== null) {
            return $State;
         }

         $Fallback ??= $State;
      }

      return $Fallback;
   }

   /**
    * List non-symlink state JSON files on disk across both per-project
    * `storage/projects/<scope>/pids/` and legacy `storage/pids/`.
    *
    * When `$id` is empty, lists every state file across the entire kit;
    * otherwise filters to files belonging to `$id`.
    *
    * @param string $id Optional encoded registry id.
    *
    * @return array<int,string> Absolute state JSON file paths.
    */
   public static function list (string $id = ''): array
   {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      if (is_link($storage) || is_dir($storage) === false) {
         return [];
      }

      $files = [];
      if ($id !== '') {
         $short = self::normalize($id);
         $prefix = "{$short}.";

         foreach (self::collect($id) as [, $pidsDir]) {
            $dir = rtrim($pidsDir, '/');
            if (is_link($dir) || is_dir($dir) === false) {
               continue;
            }
            $entries = @scandir($dir);
            if ($entries === false) {
               continue;
            }
            foreach ($entries as $entry) {
               if (
                  $entry !== "{$short}.json"
                  && (str_starts_with($entry, $prefix) === false || str_ends_with($entry, '.json') === false)
               ) {
                  continue;
               }
               $file = "{$pidsDir}{$entry}";
               if (is_link($file) === false && is_file($file)) {
                  $files[] = $file;
               }
            }
         }

         return $files;
      }

      // @ Kit-wide scan: all per-project `storage/projects/*/pids/*.json` first
      $projects = "{$storage}/projects";
      if (is_link($projects) === false && is_dir($projects)) {
         $projectDirs = @scandir($projects);
         if ($projectDirs !== false) {
            foreach ($projectDirs as $entry) {
               if ($entry === '.' || $entry === '..') {
                  continue;
               }
               $projectDir = "{$projects}/{$entry}";
               if (is_link($projectDir) || is_dir($projectDir) === false) {
                  continue;
               }
               $pids = "{$projectDir}/pids";
               if (is_link($pids) || is_dir($pids) === false) {
                  continue;
               }
               $stateFiles = @scandir($pids);
               if ($stateFiles === false) {
                  continue;
               }
               foreach ($stateFiles as $name) {
                  if (str_ends_with($name, '.json') === false) {
                     continue;
                  }
                  $file = "{$pids}/{$name}";
                  if (is_link($file) === false && is_file($file)) {
                     $files[] = $file;
                  }
               }
            }
         }
      }

      // @ Plus legacy `storage/pids/*.json`
      $legacy = "{$storage}/pids";
      if (is_link($legacy) === false && is_dir($legacy)) {
         $stateFiles = @scandir($legacy);
         if ($stateFiles !== false) {
            foreach ($stateFiles as $name) {
               if (str_ends_with($name, '.json') === false) {
                  continue;
               }
               $file = "{$legacy}/{$name}";
               if (is_link($file) === false && is_file($file)) {
                  $files[] = $file;
               }
            }
         }
      }

      return $files;
   }

   /**
    * Read and authenticate one `State` instance's document and lineage.
    *
    * @return null|array{master:int,workers:array<int>,retirees:array<int>,started:int,status?:string,type:string,role?:string,host?:string,port?:int,tap?:string,project?:string,AutoTLS?:array<string,mixed>}
    */
   private static function inspect (State $State): null|array
   {
      $data = $State->read();
      if (
         is_array($data) === false
         || is_int($data['master'] ?? null) === false
         || $data['master'] <= 0
         || is_array($data['workers'] ?? null) === false
         || count($data['workers']) > 4096
         || is_int($data['started'] ?? null) === false
         || is_string($data['type'] ?? null) === false
         || $data['type'] === ''
         || (
            $data['type'] === 'WPI'
            && (
               is_string($data['host'] ?? null) === false
               || is_int($data['port'] ?? null) === false
            )
         )
         || $State->authenticate($data['master']) === false
      ) {
         return null;
      }

      $Workers = [];
      $seen = [];
      foreach ($data['workers'] as $workerPID) {
         if (
            is_int($workerPID) === false
            || $workerPID <= 0
            || isSet($seen[$workerPID])
         ) {
            return null;
         }
         $seen[$workerPID] = true;
         if ($State->authenticate($workerPID, parent: $data['master'])) {
            $Workers[] = $workerPID;
         }
      }
      $data['workers'] = $Workers;

      // @ The retirees — workers still draining a recycle, replaced in their
      //   slots — are signalled by the same stop paths: held to the same
      //   proof. Absent from a state an older server wrote.
      $retirees = $data['retirees'] ?? [];
      if (is_array($retirees) === false || count($retirees) > 4096) {
         return null;
      }
      $retiring = [];
      foreach ($retirees as $retireePID) {
         if (
            is_int($retireePID) === false
            || $retireePID <= 0
            || isSet($seen[$retireePID])
         ) {
            return null;
         }
         $seen[$retireePID] = true;
         if ($State->authenticate($retireePID, parent: $data['master'])) {
            $retiring[] = $retireePID;
         }
      }
      $data['retirees'] = $retiring;

      // ? The Auto-TLS helper PID rides in the SAME runtime-writable discovery
      //   state as everything else here, but unlike master/workers it used to
      //   pass through unauthenticated — the stop path then signalled it after
      //   only a `/proc/<pid>/cmdline` substring match, so a compromised
      //   runtime UID could point it at another project's similarly titled
      //   helper and let a privileged operator deliver the signal (audit M6).
      //
      // ! Bind it to the already-authenticated master HERE, while that master
      //   is still alive. The signal site runs after the master is SIGKILLed,
      //   at which point the helper may already be reparented and PPid can no
      //   longer prove anything.
      $lease = $data['AutoTLS'] ?? null;
      if (is_array($lease)) {
         $helper = $lease['helper'] ?? null;
         if (
            is_int($helper) === false
            || $helper < 2
            || $State->authenticate($helper, parent: $data['master']) === false
         ) {
            unset($lease['helper']);
            $data['AutoTLS'] = $lease;
         }
      }

      /** @var array{master:int,workers:array<int>,retirees:array<int>,started:int,status?:string,type:string,role?:string,host?:string,port?:int,tap?:string,project?:string,AutoTLS?:array<string,mixed>} $data */
      return $data;
   }

   /**
    * Build the ordered, deduplicated `[scope, pidsDir]` candidates for `$id`.
    *
    * @return array<int,array{0:string,1:string}>
    */
   private static function collect (string $id): array
   {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/';
      $candidates = [];
      $seen = [];

      $active = Context::$project;
      if ($active !== '') {
         $candidates[] = [$active, "{$storage}projects/{$active}/pids/"];
         $seen[$active] = true;
      }

      if ($id !== '' && self::validate($id) && isSet($seen[$id]) === false) {
         $candidates[] = [$id, "{$storage}projects/{$id}/pids/"];
         $seen[$id] = true;
      }

      $candidates[] = ['', "{$storage}pids/"];

      return $candidates;
   }

   /** Extract the short name from an FQCN, matching `State::__construct()`. */
   private static function normalize (string $id): string
   {
      $pos = strrpos($id, '\\');

      return $pos !== false ? substr($id, $pos + 1) : $id;
   }

   /** Validate that a string is a single safe encoded project slug. */
   private static function validate (string $slug): bool
   {
      return strlen($slug) <= 255
         && preg_match('/^(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})+$/D', $slug) === 1
         && preg_match('/^\.+$/D', $slug) !== 1;
   }
}
