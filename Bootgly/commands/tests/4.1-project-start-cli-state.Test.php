<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_ROOT_BASE;
use const PHP_BINARY;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function assert;
use function chmod;
use function escapeshellarg;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_file;
use function is_link;
use function is_resource;
use function mkdir;
use function rmdir;
use function scandir;
use function shell_exec;
use function str_contains;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function trim;
use function unlink;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: '`project start` registers console-only projects in per-project pids registry (and the TUI adopts it)',
   test: function () {
      $removeTree = static function (string $path) use (&$removeTree): void {
         if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
         }
         $entries = @scandir($path);
         if ($entries === false) {
            return;
         }
         foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $removeTree("{$path}/{$entry}");
         }
         @rmdir($path);
      };

      $prepareBase = static function (string $base, int $storageMode): void {
         mkdir("{$base}/projects/Scratch", 0o775, true);
         mkdir("{$base}/storage", 0o755, true);
         chmod("{$base}/storage", $storageMode);

         file_put_contents(
            "{$base}/projects/Bootgly.projects.php",
            "<?php return ['Scratch' => ['interfaces' => ['CLI']]];"
         );
         file_put_contents("{$base}/projects/Scratch/Scratch.Project.php", <<<'PROJECT'
         <?php

         use const Bootgly\CLI;
         use Bootgly\ACI\Logs\Data\Record;
         use Bootgly\ACI\Process\States;
         use Bootgly\API\Projects;
         use Bootgly\API\Projects\Project;

         return new Project(
            boot: static function (): void {
               $id = Projects::encode('Scratch');
               $instance = (string) posix_getpid();

               // # The launcher registered this instance before booting
               $located = States::locate($id, $instance);
               echo 'in-boot:' . ($located !== null && $located['type'] === 'CLI' && ($located['role'] ?? '') === 'cli' ? 'yes' : 'no') . "\n";

               // # ...and stamped it as the instance of every record this process writes
               $stamp = isset(Record::$qualifier) ? Record::$qualifier : null;
               echo 'enroll-stamp:' . ($stamp === $instance ? 'pid' : 'other') . "\n";

               // # A TUI boot adopts the launcher's entry instead of throwing on the held lock
               CLI->Terminal->Input->reading(
                  static function ($read, $write): void {},
                  static function ($reading): void {}
               );
               $after = States::locate($id, $instance);
               echo 'post-reading:' . ($after !== null ? 'kept' : 'cleaned') . "\n";
               $stamp = isset(Record::$qualifier) ? Record::$qualifier : null;
               echo 'post-stamp:' . ($stamp === $instance ? 'pid' : 'other') . "\n";
            },
            exportable: false,
            name: 'Scratch'
         );
         PROJECT);
      };

      // ! Scratch working bases: standard 0755 storage and sticky 1775 group-ACL storage
      $base = Temporaries::reserve('clistate');
      $stickyBase = Temporaries::reserve('clistate-sticky');
      $fixture = escapeshellarg(__DIR__ . '/fixtures/cli_state_probe.php');

      try {
         $prepareBase($base, 0o755);

         // @ Run the launcher fixture in a child (BOOTGLY_PROJECT is once-per-process)
         $environment = 'BOOTGLY_CLI_STATE_ROOT=' . escapeshellarg(BOOTGLY_ROOT_BASE)
            . ' BOOTGLY_CLI_STATE_BASE=' . escapeshellarg($base);
         $output = (string) shell_exec("{$environment} " . escapeshellarg(PHP_BINARY) . " {$fixture} 2>/dev/null");

         yield assert(
            assertion: str_contains($output, 'in-boot:yes'),
            description: 'the console project locates its own per-project registry identity with role=cli during boot — got: ' . trim($output)
         );

         yield assert(
            assertion: str_contains($output, 'post-reading:kept'),
            description: 'Input::reading() adopts the launcher-held lock (no throw, no clean)'
         );

         yield assert(
            assertion: str_contains($output, 'enroll-stamp:pid'),
            description: 'the launcher stamps the console master PID as the record instance before the boot entry runs'
         );

         yield assert(
            assertion: str_contains($output, 'post-stamp:pid'),
            description: 'Input::reading() keeps the same instance qualifier (idempotent with the launcher)'
         );

         // # After exit, state lives strictly under global storage/pids/ and is tombstoned (zero legacy storage/projects/<scope>/pids duplicate)
         $entries = (array) glob("{$base}/storage/pids/Scratch.*.json");
         $locks = (array) glob("{$base}/storage/pids/Scratch.*.lock");
         $legacyEntries = (array) glob("{$base}/storage/projects/Scratch/pids/Scratch.*");
         $tombstoned = true;
         foreach ($entries as $entry) {
            if (is_file((string) $entry) && (string) file_get_contents((string) $entry) !== '') {
               $tombstoned = false;
            }
         }
         yield assert(
            assertion: $entries !== [] && $locks !== [] && $legacyEntries === [] && $tombstoned === true,
            description: 'CLI state lives in global storage/pids/Scratch.<pid>.{json,lock} with no storage/projects/Scratch/pids duplicate, and exit tombstones it'
         );

         // # Sticky 1775 group-ACL storage/ works identically for pre-mount CLI enroll + TUI adoption
         $prepareBase($stickyBase, 0o1775);
         $stickyEnv = 'BOOTGLY_CLI_STATE_ROOT=' . escapeshellarg(BOOTGLY_ROOT_BASE)
            . ' BOOTGLY_CLI_STATE_BASE=' . escapeshellarg($stickyBase);
         $stickyOutput = (string) shell_exec("{$stickyEnv} " . escapeshellarg(PHP_BINARY) . " {$fixture} 2>/dev/null");
         $stickyEntries = (array) glob("{$stickyBase}/storage/pids/Scratch.*.json");
         $stickyLocks = (array) glob("{$stickyBase}/storage/pids/Scratch.*.lock");
         $stickyLegacy = (array) glob("{$stickyBase}/storage/projects/Scratch/pids/Scratch.*");

         yield assert(
            assertion: str_contains($stickyOutput, 'in-boot:yes')
               && str_contains($stickyOutput, 'post-reading:kept')
               && $stickyEntries !== []
               && $stickyLocks !== []
               && $stickyLegacy === [],
            description: 'pre-mount CLI enroll and TUI adoption succeed under sticky 1775 group-ACL storage/ — got: ' . trim($stickyOutput)
         );

         // # --wait / --wait-timeout / --no-wait on `project start`
         $Server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $openPort = 0;
         if (is_resource($Server)) {
            $name = (string) stream_socket_get_name($Server, false);
            $pos = strrpos($name, ':');
            $openPort = $pos !== false ? (int) substr($name, $pos + 1) : 0;
         }

         if ($openPort > 0) {
            try {
               $waitScript = static function (string $optsCode) use ($base): string {
                  $root = escapeshellarg(BOOTGLY_ROOT_BASE);
                  $work = escapeshellarg($base);
                  $code = "define('BOOTGLY_WORKING_BASE', {$work}); define('BOOTGLY_WORKING_DIR', rtrim({$work}, '/') . '/'); define('BOOTGLY_STORAGE_BASE', rtrim({$work}, '/') . '/storage'); \$_SERVER['SCRIPT_FILENAME'] = ''; require rtrim({$root}, '/') . '/autoboot.php'; exit((new Bootgly\\commands\\ProjectCommand)->start(['Scratch'], {$optsCode}) ? 0 : 1);";
                  return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
               };

               $liveOut = $waitScript("['wait' => '127.0.0.1:{$openPort}', 'wait-timeout' => '1']");
               fclose($Server);
               $Server = false;

               $failOut = $waitScript("['wait' => '127.0.0.1:{$openPort}', 'wait-timeout' => '0.1']");
               $skipOut = $waitScript("['no-wait' => true]");
               $conflictOut = $waitScript("['wait' => '127.0.0.1:{$openPort}', 'no-wait' => true]");

               yield assert(
                  assertion: str_contains($liveOut, 'in-boot:yes')
                     && str_contains($failOut, 'Timed out')
                     && str_contains($failOut, 'in-boot:yes') === false
                     && str_contains($skipOut, 'in-boot:yes')
                     && str_contains($conflictOut, 'Cannot combine')
                     && str_contains($conflictOut, 'in-boot:yes') === false,
                  description: "project start enforces --wait/--wait-timeout/--no-wait before booting — live={$liveOut}; fail={$failOut}; conflict={$conflictOut}"
               );
            }
            finally {
               if (is_resource($Server)) {
                  fclose($Server);
               }
            }
         }
      }
      finally {
         $removeTree($base);
         $removeTree($stickyBase);
      }
   }
);
