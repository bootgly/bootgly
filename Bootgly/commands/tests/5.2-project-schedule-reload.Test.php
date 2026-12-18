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


use const BOOTGLY_ROOT_DIR;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const PHP_BINARY;
use const SIGHUP;
use const SIGKILL;
use const SIGTERM;
use const SIGUSR2;
use function array_pop;
use function assert;
use function count;
use function fclose;
use function file;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function hrtime;
use function implode;
use function is_array;
use function is_file;
use function is_link;
use function is_resource;
use function json_decode;
use function mkdir;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function rmdir;
use function scandir;
use function str_contains;
use function stream_get_contents;
use function stream_set_blocking;
use function unlink;
use function usleep;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: '`ScheduleCommand`: traps SIGUSR2/SIGHUP to reload schedule.php live, keeps previous schedule on failure, wires mounted project schedule.php through run(), and exits non-zero on boot failure',
   skip: function_exists('proc_open') === false
      || function_exists('pcntl_signal') === false
      || function_exists('posix_kill') === false,
   test: function () {
      $dir = Temporaries::reserve('schedule-reload');
      $activeProcesses = [];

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

      $terminate = static function (mixed $Process, array $pipes): void {
         if (is_resource($Process) === false) {
            return;
         }
         $status = proc_get_status($Process);
         if ($status['running'] === true && (int) $status['pid'] > 0) {
            @posix_kill((int) $status['pid'], SIGKILL);
         }
         foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
               @fclose($pipe);
            }
         }
         @proc_close($Process);
      };

      try {
         mkdir("{$dir}/storage", 0755, true);
         $logFile = "{$dir}/ticks.log";
         $scheduleFile = "{$dir}/schedule.php";

         $writeSchedule = static function (string $file, string $tag, int $jobs = 1) use ($logFile): void {
            $body = '';
            for ($i = 1; $i <= $jobs; $i++) {
               $body .= <<<PHP
   \$Schedule->add('job_{$tag}_{$i}', static function (): void {
      file_put_contents('{$logFile}', "{$tag}:{$i}\\n", FILE_APPEND | LOCK_EX);
   })->repeat('* * * * *');

PHP;
            }
            file_put_contents(
               $file,
               "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n{$body}};\n"
            );
         };

         $readUntil = static function (string &$stdout, string &$stderr, array $pipes, string $needle, float $timeoutSec = 4.0): bool {
            $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
            while (hrtime(true) < $deadline) {
               $stdout .= (string) fread($pipes[1], 4096);
               $stderr .= (string) fread($pipes[2], 4096);
               if (str_contains($stdout, $needle) === true) {
                  return true;
               }
               usleep(10_000);
            }
            return false;
         };

         // # 1. Live reload via SIGUSR2 and failed reload recovery via SIGHUP, proving active Schedule swaps on tick
         $writeSchedule($scheduleFile, 'v1', 1);

         $harness = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';

$Clock = new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_780_000_020);
$Loop = new Bootgly\ACI\Events\Watcher($Clock);
stream_set_blocking(STDIN, false);
$Loop->add(STDIN, Bootgly\ACI\Events\Scheduler::SCHEDULE_READ, static function ($Stream) use ($Clock, $Loop): void {
   $chunk = fread($Stream, 64);
   if ($chunk === '' || $chunk === false) {
      if (feof($Stream)) {
         $Loop->del($Stream, Bootgly\ACI\Events\Scheduler::SCHEDULE_READ);
      }
      return;
   }
   $ticks = substr_count($chunk, 'T');
   if ($ticks > 0) {
      $Clock->advance(60 * $ticks);
   }
});

$Command = new Bootgly\commands\ScheduleCommand();
$Load = new ReflectionMethod($Command, 'load');
$Work = new ReflectionMethod($Command, 'work');
$file = BOOTGLY_WORKING_DIR . 'schedule.php';
$Schedule = $Load->invoke($Command, $file);
exit($Work->invoke($Command, $Schedule, $file, $Loop) ? 0 : 1);
PHP;

         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-r', $harness, $dir, BOOTGLY_ROOT_DIR],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir
         );
         if (is_resource($Process)) {
            $activeProcesses[] = [$Process, $pipes];
         }

         $stdout = '';
         $stderr = '';
         $exit = -1;
         $aliveAfterError = false;
         $waitLines = static function (int $expectedCount, float $timeoutSec = 4.0) use ($logFile): array {
            $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
            while (hrtime(true) < $deadline) {
               $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
               if ($lines !== false && count($lines) >= $expectedCount) {
                  return $lines;
               }
               usleep(10_000);
            }
            return @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
         };

         $reloadedOk = false;
         $reloadFailedReported = false;
         $lines = [];
         if (is_resource($Process)) {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $status = proc_get_status($Process);
            $PID = (int) $status['pid'];

            // Step 1: Initial boot executes v1:1
            $readUntil($stdout, $stderr, $pipes, 'Schedule worker started.');
            $waitLines(1);

            // Step 2: Update schedule.php to v2 (2 jobs) and send SIGUSR2
            $writeSchedule($scheduleFile, 'v2', 2);
            posix_kill($PID, SIGUSR2);
            $reloadedOk = $readUntil($stdout, $stderr, $pipes, 'Schedule reloaded') && str_contains($stdout, '(2 job(s))');

            // Step 3: Trigger next minute tick — must run v2:1 and v2:2, NOT v1:1
            fwrite($pipes[0], 'T');
            $waitLines(3);

            // Step 4: Corrupt schedule.php with a ParseError and send SIGHUP
            file_put_contents($scheduleFile, "<?php\nreturn static function ( { BROKEN\n");
            posix_kill($PID, SIGHUP);
            $reloadFailedReported = $readUntil($stdout, $stderr, $pipes, 'Schedule reload failed:');
            $aliveAfterError = proc_get_status($Process)['running'] === true;

            // Step 5: Trigger another tick — previous v2 schedule must keep running
            fwrite($pipes[0], 'T');
            $lines = $waitLines(5);

            // Step 6: Graceful shutdown via SIGTERM
            posix_kill($PID, SIGTERM);
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], true);
            stream_set_blocking($pipes[2], true);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($Process);
            array_pop($activeProcesses);
         }

         yield assert(
            assertion: $reloadedOk === true
               && $reloadFailedReported === true
               && str_contains($stderr, '[schedule.reload]')
               && $aliveAfterError === true
               && $lines === ['v1:1', 'v2:1', 'v2:2', 'v2:1', 'v2:2']
               && $exit === 0
               && str_contains($stdout, 'Schedule worker stopped.'),
            description: 'SIGUSR2 reloads schedule.php live, SIGHUP reload error logs and keeps the previous schedule ticking, and SIGTERM stops cleanly — got: ' . implode(',', $lines)
         );

         // # 2. ProjectCommand::schedule(['Proj', 'run']) -> ScheduleCommand::run(['run']) wires the mounted project's schedule.php into work() (no Reflection)
         $projBase = "{$dir}/project-run";
         mkdir("{$projBase}/storage", 0755, true);
         mkdir("{$projBase}/projects/Proj", 0755, true);
         file_put_contents("{$projBase}/projects/Bootgly.projects.php", "<?php return ['Proj' => ['interfaces' => ['WPI']]];");
         file_put_contents("{$projBase}/projects/Proj/Proj.Project.php", <<<'PHP'
<?php
use Bootgly\API\Projects\Project;
return new Project(
   boot: static function (): void { echo 'BOOT_ENTRY_RAN'; },
   exportable: false,
   name: 'Proj'
);
PHP);
         // Kit-root decoy schedule.php MUST be ignored when Proj is mounted
         file_put_contents("{$projBase}/schedule.php", "<?php throw new RuntimeException('decoy kit-root schedule');");
         $projScheduleFile = "{$projBase}/projects/Proj/schedule.php";
         $writeSchedule($projScheduleFile, 'proj_v1', 1);

         $projectRunScript = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
Bootgly\CLI->Commands->register(Command: new Bootgly\commands\ScheduleCommand, Script: Bootgly\CLI);
exit((new Bootgly\commands\ProjectCommand)->schedule(['Proj', 'run'], []) ? 0 : 1);
PHP;
         $pPipes = [];
         $ProjProcess = proc_open(
            [PHP_BINARY, '-r', $projectRunScript, $projBase, BOOTGLY_ROOT_DIR],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pPipes,
            $projBase
         );
         if (is_resource($ProjProcess)) {
            $activeProcesses[] = [$ProjProcess, $pPipes];
         }

         $projOut = '';
         $projErr = '';
         $projExit = -1;
         $projStarted = false;
         $projReloaded = false;
         $projRole = '';
         if (is_resource($ProjProcess)) {
            stream_set_blocking($pPipes[1], false);
            stream_set_blocking($pPipes[2], false);
            $projPID = (int) proc_get_status($ProjProcess)['pid'];

            $projStarted = $readUntil($projOut, $projErr, $pPipes, 'Schedule worker started.');

            // Inspect enrolled state document written by ProjectCommand::schedule()
            $stateFile = "{$projBase}/storage/projects/Proj/pids/Proj.{$projPID}.json";
            if (is_file($stateFile)) {
               $doc = json_decode((string) file_get_contents($stateFile), true);
               if (is_array($doc)) {
                  $projRole = (string) ($doc['role'] ?? '');
               }
            }

            // Update ONLY the mounted project's schedule.php to 2 jobs and send SIGUSR2
            $writeSchedule($projScheduleFile, 'proj_v2', 2);
            posix_kill($projPID, SIGUSR2);
            $projReloaded = $readUntil($projOut, $projErr, $pPipes, 'Schedule reloaded')
               && str_contains($projOut, '(2 job(s))');

            posix_kill($projPID, SIGTERM);
            stream_set_blocking($pPipes[1], true);
            stream_set_blocking($pPipes[2], true);
            $projOut .= (string) stream_get_contents($pPipes[1]);
            $projErr .= (string) stream_get_contents($pPipes[2]);
            fclose($pPipes[1]);
            fclose($pPipes[2]);
            $projExit = proc_close($ProjProcess);
            array_pop($activeProcesses);
         }

         yield assert(
            assertion: $projStarted === true
               && $projReloaded === true
               && $projRole === 'schedule'
               && $projExit === 0
               && str_contains($projOut, 'Schedule worker stopped.')
               && str_contains($projOut, 'BOOT_ENTRY_RAN') === false,
            description: 'ProjectCommand::schedule(run) -> ScheduleCommand::run(run) enrolls role=schedule, wires mounted project schedule.php into work() for SIGUSR2 reload, ignores kit-root decoy, and stops cleanly'
         );

         // # 3. Broken schedule.php on boot exits non-zero (so systemd Restart=on-failure recovers)
         $brokenDir = "{$dir}/broken-boot";
         mkdir("{$brokenDir}/storage", 0755, true);
         file_put_contents("{$brokenDir}/schedule.php", "<?php\nthrow new RuntimeException('boot boom https://u:secret@example.test');\n");
         $bootScript = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';
exit((new Bootgly\commands\ScheduleCommand())->run(['run']) ? 0 : 1);
PHP;
         $bPipes = [];
         $BootProcess = proc_open(
            [PHP_BINARY, '-r', $bootScript, $brokenDir, BOOTGLY_ROOT_DIR],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $bPipes,
            $brokenDir
         );
         if (is_resource($BootProcess)) {
            $activeProcesses[] = [$BootProcess, $bPipes];
         }
         $bootExit = 0;
         $bootOut = '';
         $bootErr = '';
         if (is_resource($BootProcess)) {
            $bootOut = (string) stream_get_contents($bPipes[1]);
            $bootErr = (string) stream_get_contents($bPipes[2]);
            fclose($bPipes[1]);
            fclose($bPipes[2]);
            $bootExit = proc_close($BootProcess);
            array_pop($activeProcesses);
         }

         yield assert(
            assertion: $bootExit !== 0
               && str_contains($bootOut, 'Failed to load schedule:')
               && str_contains($bootErr, '[schedule.boot]')
               && str_contains($bootOut . $bootErr, 'secret') === false,
            description: 'a failing schedule.php on boot returns non-zero, logs [schedule.boot], and redacts URI secrets'
         );
      }
      finally {
         foreach ($activeProcesses as [$Proc, $procPipes]) {
            $terminate($Proc, $procPipes);
         }
         $removeTree($dir);
      }
   }
);
