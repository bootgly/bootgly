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
use function explode;
use function fclose;
use function feof;
use function file;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function hrtime;
use function implode;
use function intdiv;
use function is_array;
use function is_file;
use function is_link;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function posix_kill;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function rmdir;
use function scandir;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;
use function substr;
use function substr_count;
use function trim;
use function unlink;
use function usleep;
use function var_export;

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

         // # 1b. Reload transitioning 5-field <-> 6-field cancels and re-arms the pending timer immediately
         $switchLog = "{$dir}/switch.log";
         $switchFile = "{$dir}/switch-schedule.php";
         $writeSwitch = static function (string $expr, string $tag) use ($switchFile, $switchLog): void {
            file_put_contents(
               $switchFile,
               "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
               . "   \$Schedule->add('switch_{$tag}', static function (): void {\n"
               . "      file_put_contents('{$switchLog}', \"{$tag}\\n\", FILE_APPEND | LOCK_EX);\n"
               . "   })->repeat('{$expr}');\n"
               . "};\n"
            );
         };
         $writeSwitch('* * * * *', 'min1');

         $switchHarness = <<<'PHP'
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
   $seconds = (substr_count($chunk, 'S') * 5) + (substr_count($chunk, 'J') * 55);
   if ($seconds > 0) {
      $Clock->advance($seconds);
      echo 'ADV:' . (int) $Clock->now . "\n";
      fflush(STDOUT);
   }
   if (str_contains($chunk, 'P')) {
      echo 'PING:' . (int) $Clock->now . "\n";
      fflush(STDOUT);
   }
});

$Command = new Bootgly\commands\ScheduleCommand();
$Load = new ReflectionMethod($Command, 'load');
$Work = new ReflectionMethod($Command, 'work');
$file = BOOTGLY_WORKING_DIR . $argv[3];
$Schedule = $Load->invoke($Command, $file);
exit($Work->invoke($Command, $Schedule, $file, $Loop) ? 0 : 1);
PHP;
         $swPipes = [];
         $SwProcess = proc_open(
            [PHP_BINARY, '-r', $switchHarness, $dir, BOOTGLY_ROOT_DIR, 'switch-schedule.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $swPipes,
            $dir
         );
         if (is_resource($SwProcess)) {
            $activeProcesses[] = [$SwProcess, $swPipes];
         }
         $waitSwitch = static function (int $expectedCount, float $timeoutSec = 4.0) use ($switchLog): array {
            $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
            while (hrtime(true) < $deadline) {
               $lines = @file($switchLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
               if ($lines !== false && count($lines) >= $expectedCount) {
                  return $lines;
               }
               usleep(10_000);
            }
            return @file($switchLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
         };
         $syncLoop = static function (string &$out, string &$err, array $pipes, string $command, int $target) use ($readUntil): bool {
            fwrite($pipes[0], $command);
            if ($readUntil($out, $err, $pipes, "ADV:{$target}\n") === false) {
               return false;
            }
            fwrite($pipes[0], 'P');

            return $readUntil($out, $err, $pipes, "PING:{$target}\n");
         };

         $swOut = '';
         $swErr = '';
         $swAfterSub = [];
         $swAtMinute = [];
         $swAfterBack = [];
         $swExit = -1;
         $swSyncedSub = false;
         $swSyncedMinute = false;
         $swSyncedBack = false;
         if (is_resource($SwProcess)) {
            stream_set_blocking($swPipes[1], false);
            stream_set_blocking($swPipes[2], false);
            $swPID = (int) proc_get_status($SwProcess)['pid'];

            $readUntil($swOut, $swErr, $swPipes, 'Schedule worker started.');
            $waitSwitch(1);

            // Switch from 5-field (waiting for 1_780_000_080) to 6-field (every 5s) at 1_780_000_020 (20:27:00 UTC) -> advancing +5s must fire!
            $writeSwitch('*/5 * * * * *', 'sub5');
            posix_kill($swPID, SIGUSR2);
            $readUntil($swOut, $swErr, $swPipes, 'Schedule reloaded');
            $swSyncedSub = $syncLoop($swOut, $swErr, $swPipes, 'S', 1_780_000_025);
            $swAfterSub = $waitSwitch(2, 2.0);

            // Jump +55s from 1_780_000_025 to 1_780_000_080 (20:28:00 UTC) — Transition 1 must have cancelled the stale 1_780_000_080 timer (no duplicate sub5)
            $swSyncedMinute = $syncLoop($swOut, $swErr, $swPipes, 'J', 1_780_000_080);
            $swAtMinute = @file($switchLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

            // Switch back to 5-field at 1_780_000_080 -> advancing +5s (to 1_780_000_085) must NOT fire!
            $writeSwitch('* * * * *', 'min2');
            $swOut = '';
            posix_kill($swPID, SIGHUP);
            $readUntil($swOut, $swErr, $swPipes, 'Schedule reloaded');
            $swSyncedBack = $syncLoop($swOut, $swErr, $swPipes, 'S', 1_780_000_085);
            $swAfterBack = @file($switchLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

            posix_kill($swPID, SIGTERM);
            fclose($swPipes[0]);
            stream_set_blocking($swPipes[1], true);
            stream_set_blocking($swPipes[2], true);
            $swOut .= (string) stream_get_contents($swPipes[1]);
            $swErr .= (string) stream_get_contents($swPipes[2]);
            fclose($swPipes[1]);
            fclose($swPipes[2]);
            $swExit = proc_close($SwProcess);
            array_pop($activeProcesses);
         }

         yield assert(
            assertion: $swSyncedSub === true
               && $swSyncedMinute === true
               && $swSyncedBack === true
               && $swAfterSub === ['min1', 'sub5']
               && $swAtMinute === ['min1', 'sub5', 'sub5']
               && $swAfterBack === ['min1', 'sub5', 'sub5']
               && $swExit === 0,
            description: 'live reload cancels stale 1_780_000_080 timer and re-arms immediately across 5-field <-> 6-field transitions — sub=' . implode(',', $swAfterSub) . ' minute=' . implode(',', $swAtMinute) . ' back=' . implode(',', $swAfterBack)
         );

         // # 1c. Re-entrant SIGUSR2 reload during tick() must not create a duplicate timer chain
         $reentrantLog = "{$dir}/reentrant.log";
         $reentrantFile = "{$dir}/reentrant-schedule.php";
         file_put_contents(
            $reentrantFile,
            "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
            . "   \$Schedule->add('reentrant_v1', static function (): void {\n"
            . "      file_put_contents('{$reentrantFile}', \"<?php\\nreturn static function (Bootgly\\\\ACI\\\\Schedule \\\$Schedule): void {\\n"
            . "   \\\$Schedule->add('reentrant_v2', static function (): void {\\n"
            . "      file_put_contents('{$reentrantLog}', \\\"v2\\\\n\\\", FILE_APPEND | LOCK_EX);\\n"
            . "   })->repeat('*/5 * * * * *');\\n};\\n\");\n"
            . "      posix_kill(posix_getpid(), SIGUSR2);\n"
            . "      pcntl_signal_dispatch();\n"
            . "      file_put_contents('{$reentrantLog}', \"v1\\n\", FILE_APPEND | LOCK_EX);\n"
            . "   })->repeat('* * * * *');\n"
            . "};\n"
         );

         $rePipes = [];
         $ReProcess = proc_open(
            [PHP_BINARY, '-r', $switchHarness, $dir, BOOTGLY_ROOT_DIR, 'reentrant-schedule.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $rePipes,
            $dir
         );
         if (is_resource($ReProcess)) {
            $activeProcesses[] = [$ReProcess, $rePipes];
         }

         $reOut = '';
         $reErr = '';
         $reReloaded = false;
         $reSynced1 = false;
         $reSynced2 = false;
         $reLines = [];
         $reExit = -1;
         if (is_resource($ReProcess)) {
            stream_set_blocking($rePipes[1], false);
            stream_set_blocking($rePipes[2], false);
            $rePID = (int) proc_get_status($ReProcess)['pid'];

            $reReloaded = $readUntil($reOut, $reErr, $rePipes, 'Schedule reloaded');
            $reSynced1 = $syncLoop($reOut, $reErr, $rePipes, 'S', 1_780_000_025);
            $reSynced2 = $syncLoop($reOut, $reErr, $rePipes, 'S', 1_780_000_030);
            $reLines = @file($reentrantLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

            posix_kill($rePID, SIGTERM);
            fclose($rePipes[0]);
            stream_set_blocking($rePipes[1], true);
            stream_set_blocking($rePipes[2], true);
            $reOut .= (string) stream_get_contents($rePipes[1]);
            $reErr .= (string) stream_get_contents($rePipes[2]);
            fclose($rePipes[1]);
            fclose($rePipes[2]);
            $reExit = proc_close($ReProcess);
            array_pop($activeProcesses);
         }

         yield assert(
            assertion: $reReloaded === true
               && $reSynced1 === true
               && $reSynced2 === true
               && $reLines === ['v1', 'v2', 'v2']
               && $reExit === 0,
            description: 're-entrant SIGUSR2 reload during tick() does not spawn a duplicate timer chain — got: ' . implode(',', $reLines)
         );

         // # 1d. Async SIGUSR2 reload and SIGTERM loop-stop inside nextTick() (Cron::advance())
         //   must not mutate $nextDue, must not run stale cancel/defer, and must guard the critical section with pcntl_async_signals(false)
         $spyHarness = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';

pcntl_async_signals(true);
$Clock = new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_780_000_020);
$Loop = new class ($Clock) extends Bootgly\ACI\Events\Watcher {
   /** @var list<array<string,mixed>> */
   public array $events = [];

   public function defer (float|int $deadline, Closure $Callback): int
   {
      $id = parent::defer($deadline, $Callback);
      $this->events[] = ['op' => 'defer', 'at' => (int) $deadline, 'id' => $id, 'async' => pcntl_async_signals()];

      return $id;
   }

   public function cancel (int $ID): bool
   {
      $this->events[] = ['op' => 'cancel', 'id' => $ID, 'async' => pcntl_async_signals()];

      return parent::cancel($ID);
   }

   public function destroy (): void
   {
      $this->events[] = ['op' => 'destroy'];
      parent::destroy();
   }
};
stream_set_blocking(STDIN, false);
$Loop->add(STDIN, Bootgly\ACI\Events\Scheduler::SCHEDULE_READ, static function ($Stream) use ($Clock, $Loop): void {
   $chunk = fread($Stream, 64);
   if ($chunk === '' || $chunk === false) {
      if (feof($Stream)) {
         $Loop->del($Stream, Bootgly\ACI\Events\Scheduler::SCHEDULE_READ);
      }
      return;
   }
   $seconds = substr_count($chunk, 'S') * 5;
   if ($seconds > 0) {
      $Clock->advance($seconds);
      echo 'ADV:' . (int) $Clock->now . "\n";
      fflush(STDOUT);
   }
   if (str_contains($chunk, 'P')) {
      echo 'PING:' . (int) $Clock->now . "\n";
      fflush(STDOUT);
   }
});

$Command = new Bootgly\commands\ScheduleCommand();
$Load = new ReflectionMethod($Command, 'load');
$Work = new ReflectionMethod($Command, 'work');
$file = BOOTGLY_WORKING_DIR . $argv[3];
$Schedule = $Load->invoke($Command, $file);
$ok = $Work->invoke($Command, $Schedule, $file, $Loop);
$sigPidFile = BOOTGLY_WORKING_DIR . 'signaller.pid';
if (is_file($sigPidFile)) {
   $sigPid = (int) file_get_contents($sigPidFile);
   if ($sigPid > 0) {
      @pcntl_waitpid($sigPid, $status);
   }
}
echo 'EVENTS:' . json_encode($Loop->events) . "\n";
echo 'ASYNC_AFTER:' . (pcntl_async_signals() ? '1' : '0') . "\n";
exit($ok ? 0 : 1);
PHP;

         $ntReloadDir = "{$dir}/nt-reload";
         mkdir("{$ntReloadDir}/storage", 0755, true);
         $ntReloadLog = "{$ntReloadDir}/ticks.log";
         $ntReloadFile = "{$ntReloadDir}/nexttick-reload.php";
         $ntReloadSigPid = "{$ntReloadDir}/signaller.pid";
         file_put_contents(
            $ntReloadFile,
            "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
            . "   \$Schedule->add('slow_0', static function (): void {})->repeat('0 0 30 2 *');\n"
            . "   \$Schedule->add('slow_1', static function (): void {})->repeat('0 0 30 2 *');\n"
            . "   \$Schedule->add('trigger', static function (): void {\n"
            . "      file_put_contents('{$ntReloadFile}', \"<?php\\nreturn static function (Bootgly\\\\ACI\\\\Schedule \\\$Schedule): void {\\n"
            . "   \\\$Schedule->add('fast_v2', static function (): void {\\n"
            . "      file_put_contents('{$ntReloadLog}', \\\"v2:a\\\\n\\\", FILE_APPEND | LOCK_EX);\\n"
            . "   })->repeat('*/5 * * * * *');\\n"
            . "   \\\$Schedule->add('fast_v2_b', static function (): void {\\n"
            . "      file_put_contents('{$ntReloadLog}', \\\"v2:b\\\\n\\\", FILE_APPEND | LOCK_EX);\\n"
            . "   })->repeat('*/5 * * * * *');\\n};\\n\");\n"
            . "      fflush(STDOUT);\n"
            . "      \$pid = pcntl_fork();\n"
            . "      if (\$pid === 0) {\n"
            . "         usleep(40_000);\n"
            . "         @posix_kill(posix_getppid(), SIGUSR2);\n"
            . "         exit(0);\n"
            . "      }\n"
            . "      if (\$pid > 0) {\n"
            . "         file_put_contents('{$ntReloadSigPid}', (string) \$pid);\n"
            . "      }\n"
            . "      file_put_contents('{$ntReloadLog}', \"v1\\n\", FILE_APPEND | LOCK_EX);\n"
            . "   })->repeat('*/5 * * * * *');\n"
            . "};\n"
         );

         $ntPipes = [];
         $NtProcess = function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('pcntl_async_signals')
            ? proc_open(
               [PHP_BINARY, '-r', $spyHarness, $ntReloadDir, BOOTGLY_ROOT_DIR, 'nexttick-reload.php'],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $ntPipes,
               $ntReloadDir
            )
            : false;
         $ntSpawned = is_resource($NtProcess);
         if ($ntSpawned) {
            $activeProcesses[] = [$NtProcess, $ntPipes];
         }

         $ntOut = '';
         $ntErr = '';
         $ntReloaded = false;
         $ntSynced1 = false;
         $ntSynced2 = false;
         $ntLines = [];
         $ntExit = -1;
         $ntEvents = [];
         $ntAsyncAfter = '';
         if (is_resource($NtProcess)) {
            stream_set_blocking($ntPipes[1], false);
            stream_set_blocking($ntPipes[2], false);
            $ntPID = (int) proc_get_status($NtProcess)['pid'];

            $ntReloaded = $readUntil($ntOut, $ntErr, $ntPipes, 'Schedule reloaded');
            $ntSynced1 = $syncLoop($ntOut, $ntErr, $ntPipes, 'S', 1_780_000_025);
            $ntSynced2 = $syncLoop($ntOut, $ntErr, $ntPipes, 'S', 1_780_000_030);
            $ntLines = @file($ntReloadLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

            posix_kill($ntPID, SIGTERM);
            fclose($ntPipes[0]);
            stream_set_blocking($ntPipes[1], true);
            stream_set_blocking($ntPipes[2], true);
            $ntOut .= (string) stream_get_contents($ntPipes[1]);
            $ntErr .= (string) stream_get_contents($ntPipes[2]);
            fclose($ntPipes[1]);
            fclose($ntPipes[2]);
            $ntExit = proc_close($NtProcess);
            array_pop($activeProcesses);

            foreach (explode("\n", $ntOut) as $line) {
               if (str_starts_with($line, 'EVENTS:')) {
                  $decoded = json_decode(substr($line, 7), true);
                  if (is_array($decoded)) {
                     $ntEvents = $decoded;
                  }
               }
               elseif (str_starts_with($line, 'ASYNC_AFTER:')) {
                  $ntAsyncAfter = trim(substr($line, 12));
               }
            }
         }

         $ntStaleDefer = false;
         $ntStaleCancel = false;
         $ntCriticalGuarded = true;
         $ntDeferIndex = 0;
         foreach ($ntEvents as $event) {
            if (($event['op'] ?? '') === 'defer') {
               $ntDeferIndex++;
               if ((int) ($event['at'] ?? 0) > 1_780_000_100) {
                  $ntStaleDefer = true;
               }
               if ($ntDeferIndex >= 2 && ($event['async'] ?? true) !== false) {
                  $ntCriticalGuarded = false;
               }
            }
            elseif (($event['op'] ?? '') === 'cancel') {
               $ntStaleCancel = true;
               if (($event['async'] ?? true) !== false) {
                  $ntCriticalGuarded = false;
               }
            }
         }

         yield assert(
            assertion: $ntSpawned === true
               && $ntReloaded === true
               && $ntSynced1 === true
               && $ntSynced2 === true
               && $ntLines === ['v1', 'v2:a', 'v2:b', 'v2:a', 'v2:b']
               && $ntStaleDefer === false
               && $ntStaleCancel === false
               && $ntCriticalGuarded === true
               && $ntAsyncAfter === '1'
               && $ntExit === 0,
            description: 'async SIGUSR2 reload inside nextTick() preserves $nextDue for both fast_v2 and fast_v2_b, skips stale cancel/defer, and guards critical sections with pcntl_async_signals(false) — lines=' . implode(',', $ntLines) . ' events=' . json_encode($ntEvents) . ' asyncAfter=' . $ntAsyncAfter
         );

         $ntStopDir = "{$dir}/nt-stop";
         mkdir("{$ntStopDir}/storage", 0755, true);
         $ntStopFile = "{$ntStopDir}/nexttick-stop.php";
         $ntStopSigPid = "{$ntStopDir}/signaller.pid";
         file_put_contents(
            $ntStopFile,
            "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
            . "   \$Schedule->add('slow_0', static function (): void {})->repeat('0 0 30 2 *');\n"
            . "   \$Schedule->add('slow_1', static function (): void {})->repeat('0 0 30 2 *');\n"
            . "   \$Schedule->add('trigger', static function (): void {\n"
            . "      fflush(STDOUT);\n"
            . "      \$pid = pcntl_fork();\n"
            . "      if (\$pid === 0) {\n"
            . "         usleep(40_000);\n"
            . "         @posix_kill(posix_getppid(), SIGTERM);\n"
            . "         exit(0);\n"
            . "      }\n"
            . "      if (\$pid > 0) {\n"
            . "         file_put_contents('{$ntStopSigPid}', (string) \$pid);\n"
            . "      }\n"
            . "   })->repeat('*/5 * * * * *');\n"
            . "};\n"
         );

         $stPipes = [];
         $StProcess = function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && function_exists('pcntl_async_signals')
            ? proc_open(
               [PHP_BINARY, '-r', $spyHarness, $ntStopDir, BOOTGLY_ROOT_DIR, 'nexttick-stop.php'],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $stPipes,
               $ntStopDir
            )
            : false;
         $stSpawned = is_resource($StProcess);
         if ($stSpawned) {
            $activeProcesses[] = [$StProcess, $stPipes];
         }
         $stOut = '';
         $stErr = '';
         $stExit = -1;
         $stEvents = [];
         $stAsyncAfter = '';
         $stTimedOut = false;
         if (is_resource($StProcess)) {
            fclose($stPipes[0]);
            stream_set_blocking($stPipes[1], false);
            stream_set_blocking($stPipes[2], false);
            $open = [1 => $stPipes[1], 2 => $stPipes[2]];
            $selectErrors = 0;
            $deadline = hrtime(true) + 10_000_000_000;
            while ($open !== []) {
               $remainingNs = $deadline - hrtime(true);
               if ($remainingNs <= 0) {
                  $stTimedOut = true;
                  break;
               }
               $read = $open;
               $write = null;
               $except = null;
               $sec = intdiv($remainingNs, 1_000_000_000);
               $usec = intdiv($remainingNs % 1_000_000_000, 1_000);
               $ready = @stream_select($read, $write, $except, $sec, $usec);
               if ($ready === false) {
                  if (++$selectErrors < 8 && $deadline - hrtime(true) > 0) {
                     continue;
                  }
                  break;
               }
               $selectErrors = 0;
               foreach ($read as $fd => $stream) {
                  $chunk = fread($stream, 8192);
                  if ($chunk === '' || $chunk === false) {
                     if (feof($stream)) {
                        fclose($stream);
                        unset($open[$fd]);
                     }
                     continue;
                  }
                  if ($fd === 1) {
                     $stOut .= $chunk;
                  }
                  else {
                     $stErr .= $chunk;
                  }
               }
            }
            if ($stTimedOut === true || $open !== []) {
               $terminate($StProcess, $open);
               array_pop($activeProcesses);
            }
            else {
               $stExit = proc_close($StProcess);
               array_pop($activeProcesses);
            }

            foreach (explode("\n", $stOut) as $line) {
               if (str_starts_with($line, 'EVENTS:')) {
                  $decoded = json_decode(substr($line, 7), true);
                  if (is_array($decoded)) {
                     $stEvents = $decoded;
                  }
               }
               elseif (str_starts_with($line, 'ASYNC_AFTER:')) {
                  $stAsyncAfter = trim(substr($line, 12));
               }
            }
         }
         $stDestroySeen = false;
         $stDeferAfterDestroy = false;
         $stStaleDefer = false;
         $stDeferCount = 0;
         foreach ($stEvents as $event) {
            $op = (string) ($event['op'] ?? '');
            if ($op === 'destroy') {
               $stDestroySeen = true;
            }
            elseif ($op === 'defer') {
               $stDeferCount++;
               if ($stDestroySeen === true) {
                  $stDeferAfterDestroy = true;
               }
               if ((int) ($event['at'] ?? 0) > 1_780_000_100) {
                  $stStaleDefer = true;
               }
            }
         }

         yield assert(
            assertion: $stSpawned === true
               && $stTimedOut === false
               && $stExit === 0
               && $stDestroySeen === true
               && $stDeferCount === 1
               && $stDeferAfterDestroy === false
               && $stStaleDefer === false
               && $stAsyncAfter === '1'
               && str_contains($stOut, 'Schedule worker stopped.'),
            description: "async SIGTERM loop-stop inside nextTick() skips stale defer and restores pcntl_async_signals(true) — defers={$stDeferCount} timedOut=" . ($stTimedOut ? 'yes' : 'no') . ' events=' . json_encode($stEvents) . ' asyncAfter=' . $stAsyncAfter
         );

         // # 1e. SIGUSR2 reload during boot recover() leaves only one timer armed (no duplicate chain or +60s early tick)
         $bootReloadDir = "{$dir}/boot-reload";
         mkdir("{$bootReloadDir}/storage/schedule", 0755, true);
         $bootReloadLog = "{$bootReloadDir}/ticks.log";
         $bootReloadFile = "{$bootReloadDir}/boot-reload.php";
         file_put_contents(
            "{$bootReloadDir}/storage/schedule/state.json",
            json_encode(['boot_v1' => 1_779_999_900])
         );
         file_put_contents(
            $bootReloadFile,
            "<?php\nuse Bootgly\\ACI\\Schedule\\Catchups;\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
            . "   \$Schedule->add('boot_v1', static function (): void {\n"
            . "      file_put_contents('{$bootReloadFile}', \"<?php\\nreturn static function (Bootgly\\\\ACI\\\\Schedule \\\$Schedule): void {\\n"
            . "   \\\$Schedule->add('boot_v2', static function (): void {\\n"
            . "      file_put_contents('{$bootReloadLog}', \\\"v2\\\\n\\\", FILE_APPEND | LOCK_EX);\\n"
            . "   })->repeat('*/5 * * * * *');\\n};\\n\");\n"
            . "      posix_kill(posix_getpid(), SIGUSR2);\n"
            . "      pcntl_signal_dispatch();\n"
            . "      file_put_contents('{$bootReloadLog}', \"v1\\n\", FILE_APPEND | LOCK_EX);\n"
            . "   })->repeat('* * * * *')->recover(Catchups::Once);\n"
            . "};\n"
         );

         $brPipes = [];
         $BrProcess = proc_open(
            [PHP_BINARY, '-r', $spyHarness, $bootReloadDir, BOOTGLY_ROOT_DIR, 'boot-reload.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $brPipes,
            $bootReloadDir
         );
         if (is_resource($BrProcess)) {
            $activeProcesses[] = [$BrProcess, $brPipes];
         }
         $brOut = '';
         $brErr = '';
         $brReloaded = false;
         $brSynced1 = false;
         $brSynced2 = false;
         $brLines = [];
         $brEvents = [];
         $brExit = -1;
         if (is_resource($BrProcess)) {
            stream_set_blocking($brPipes[1], false);
            stream_set_blocking($brPipes[2], false);
            $brPID = (int) proc_get_status($BrProcess)['pid'];

            $brReloaded = $readUntil($brOut, $brErr, $brPipes, 'Schedule reloaded');
            $brSynced1 = $syncLoop($brOut, $brErr, $brPipes, 'S', 1_780_000_025);
            $brSynced2 = $syncLoop($brOut, $brErr, $brPipes, 'S', 1_780_000_030);
            $brLines = @file($bootReloadLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

            posix_kill($brPID, SIGTERM);
            fclose($brPipes[0]);
            stream_set_blocking($brPipes[1], true);
            stream_set_blocking($brPipes[2], true);
            $brOut .= (string) stream_get_contents($brPipes[1]);
            $brErr .= (string) stream_get_contents($brPipes[2]);
            fclose($brPipes[1]);
            fclose($brPipes[2]);
            $brExit = proc_close($BrProcess);
            array_pop($activeProcesses);

            foreach (explode("\n", $brOut) as $line) {
               if (str_starts_with($line, 'EVENTS:')) {
                  $decoded = json_decode(substr($line, 7), true);
                  if (is_array($decoded)) {
                     $brEvents = $decoded;
                  }
               }
            }
         }
         $brDefers = [];
         foreach ($brEvents as $event) {
            if (($event['op'] ?? '') === 'defer') {
               $brDefers[] = (int) ($event['at'] ?? 0);
            }
         }

         yield assert(
            assertion: $brReloaded === true
               && $brSynced1 === true
               && $brSynced2 === true
               && $brLines === ['v1', 'v2', 'v2']
               && $brDefers === [1_780_000_025, 1_780_000_030, 1_780_000_035]
               && $brExit === 0,
            description: 'SIGUSR2 reload during boot recover() arms only a single timer chain without duplicate or +60s early defer — lines=' . implode(',', $brLines) . ' defers=' . implode(',', $brDefers)
         );

         // # 1f. Stale generation $step($oldGen) closure invocation is a no-op after reload increments $generation
         $staleDir = "{$dir}/stale-gen";
         mkdir("{$staleDir}/storage", 0755, true);
         $staleLog = "{$staleDir}/ticks.log";
         $staleFile = "{$staleDir}/stale.php";
         file_put_contents(
            $staleFile,
            "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
            . "   \$Schedule->add('stale_v1', static function (): void {\n"
            . "      file_put_contents('{$staleLog}', \"v1\\n\", FILE_APPEND | LOCK_EX);\n"
            . "   })->repeat('* * * * *');\n"
            . "};\n"
         );
         $staleHarness = <<<'PHP'
define('BOOTGLY_WORKING_BASE', $argv[1]);
define('BOOTGLY_WORKING_DIR', rtrim($argv[1], '/') . '/');
define('BOOTGLY_STORAGE_BASE', rtrim($argv[1], '/') . '/storage');
$_SERVER['SCRIPT_FILENAME'] = '';
require rtrim($argv[2], '/') . '/autoboot.php';

$Clock = new Bootgly\ACI\Tests\Doubles\Fake\Clock(1_780_000_020);
$Loop = new class ($Clock) extends Bootgly\ACI\Events\Watcher {
   /** @var list<Closure> */
   public array $callbacks = [];
   /** @var list<string> */
   public array $ops = [];

   public function defer (float|int $deadline, Closure $Callback): int
   {
      $this->callbacks[] = $Callback;
      $this->ops[] = 'defer:' . (int) $deadline;
      return parent::defer($deadline, $Callback);
   }

   public function cancel (int $ID): bool
   {
      $this->ops[] = 'cancel:' . $ID;
      return parent::cancel($ID);
   }
};
stream_set_blocking(STDIN, false);
$file = BOOTGLY_WORKING_DIR . 'stale.php';
$log = BOOTGLY_WORKING_DIR . 'ticks.log';
$Loop->add(STDIN, Bootgly\ACI\Events\Scheduler::SCHEDULE_READ, static function ($Stream) use ($Loop, $file, $log): void {
   $chunk = fread($Stream, 64);
   if ($chunk === false || $chunk === '') {
      if (feof($Stream)) {
         $Loop->del($Stream, Bootgly\ACI\Events\Scheduler::SCHEDULE_READ);
      }
      return;
   }
   if (str_contains($chunk, 'X')) {
      $staleCallback = $Loop->callbacks[count($Loop->callbacks) - 1];
      file_put_contents(
         $file,
         "<?php\nreturn static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
         . "   \$Schedule->add('stale_v2', static function (): void {\n"
         . "      file_put_contents('{$log}', \"v2\\n\", FILE_APPEND | LOCK_EX);\n"
         . "   })->repeat('* * * * *');\n"
         . "};\n"
      );
      posix_kill(posix_getpid(), SIGUSR2);
      pcntl_signal_dispatch();
      $before = $Loop->ops;
      $callbacksAfterReload = count($Loop->callbacks);
      $ticksBefore = is_file($log) ? (string) file_get_contents($log) : '';
      $staleCallback();
      $after = $Loop->ops;
      $ticksAfter = is_file($log) ? (string) file_get_contents($log) : '';
      echo 'STALE:' . json_encode([
         'sameOps' => $before === $after,
         'sameCallbacks' => $callbacksAfterReload === count($Loop->callbacks),
         'sameTicks' => $ticksBefore === $ticksAfter,
         'opsBefore' => $before,
         'opsAfter' => $after,
      ]) . "\n";
      fflush(STDOUT);
      $Loop->destroy();
   }
});

$Command = new Bootgly\commands\ScheduleCommand();
$Load = new ReflectionMethod($Command, 'load');
$Work = new ReflectionMethod($Command, 'work');
$Schedule = $Load->invoke($Command, $file);
exit($Work->invoke($Command, $Schedule, $file, $Loop) ? 0 : 1);
PHP;
         $slPipes = [];
         $SlProcess = proc_open(
            [PHP_BINARY, '-r', $staleHarness, $staleDir, BOOTGLY_ROOT_DIR],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $slPipes,
            $staleDir
         );
         if (is_resource($SlProcess)) {
            $activeProcesses[] = [$SlProcess, $slPipes];
         }
         $slOut = '';
         $slErr = '';
         $slStarted = false;
         $slGotResult = false;
         $slData = null;
         $slExit = -1;
         if (is_resource($SlProcess)) {
            stream_set_blocking($slPipes[1], false);
            stream_set_blocking($slPipes[2], false);
            $slStarted = $readUntil($slOut, $slErr, $slPipes, 'Schedule worker started.');
            if ($slStarted === true) {
               fwrite($slPipes[0], 'X');
               $slGotResult = $readUntil($slOut, $slErr, $slPipes, 'STALE:');
            }
            if ($slGotResult === false) {
               $terminate($SlProcess, $slPipes);
               array_pop($activeProcesses);
            }
            else {
               fclose($slPipes[0]);
               stream_set_blocking($slPipes[1], true);
               stream_set_blocking($slPipes[2], true);
               $slOut .= (string) stream_get_contents($slPipes[1]);
               $slErr .= (string) stream_get_contents($slPipes[2]);
               fclose($slPipes[1]);
               fclose($slPipes[2]);
               $slExit = proc_close($SlProcess);
               array_pop($activeProcesses);
               foreach (explode("\n", $slOut) as $line) {
                  if (str_starts_with($line, 'STALE:')) {
                     $slData = json_decode(substr($line, 6), true);
                  }
               }
            }
         }
         $slTicks = is_file($staleLog) ? (string) file_get_contents($staleLog) : '';

         yield assert(
            assertion: $slStarted === true
               && $slGotResult === true
               && is_array($slData)
               && ($slData['sameOps'] ?? false) === true
               && ($slData['sameCallbacks'] ?? false) === true
               && ($slData['sameTicks'] ?? false) === true
               && $slExit === 0,
            description: "invoking a stale generation step closure after reload is a complete no-op — out={$slOut} ticks={$slTicks}"
         );

         // # 1g. Nested SIGUSR2 inside load() (queued by ext-pcntl and truly re-entrant) leaves v3 active with one timer chain
         $waitForLog = static function (string $file, int $expectedCount, float $timeoutSec = 4.0): array {
            $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
            while (hrtime(true) < $deadline) {
               $entries = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
               if ($entries !== false && count($entries) >= $expectedCount) {
                  return $entries;
               }
               usleep(10_000);
            }
            return @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
         };
         $nestedModes = [
            'queued' => [
               'trigger' => "posix_kill(posix_getpid(), SIGUSR2);\npcntl_signal_dispatch();\n",
               'reloads' => 2,
               'defers' => [0, 1_780_000_080, 1_780_000_025, 1_780_000_025, 1_780_000_030, 1_780_000_035],
               'cancels' => 2,
               'label' => 'queued posix_kill+pcntl_signal_dispatch inside load()',
            ],
            'reentrant' => [
               'trigger' => "\$handler = pcntl_signal_get_handler(SIGUSR2);\nif (is_callable(\$handler)) {\n   \$handler(SIGUSR2);\n}\n",
               'reloads' => 1,
               'defers' => [0, 1_780_000_080, 1_780_000_025, 1_780_000_030, 1_780_000_035],
               'cancels' => 1,
               'label' => 're-entrant SIGUSR2 trampoline inside load()',
            ],
         ];
         foreach ($nestedModes as $mode => $spec) {
            $nestedDir = "{$dir}/nested-reload-{$mode}";
            mkdir("{$nestedDir}/storage", 0755, true);
            $nestedLog = "{$nestedDir}/ticks.log";
            $nestedFile = "{$nestedDir}/nested-reload.php";
            $nestedLogExpr = var_export($nestedLog, true);
            $nestedFileExpr = var_export($nestedFile, true);
            file_put_contents(
               $nestedFile,
               "<?php\n"
               . "return static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
               . "   \$Schedule->add('nested_v1', static function (): void {\n"
               . "      file_put_contents({$nestedLogExpr}, \"v1\\n\", FILE_APPEND | LOCK_EX);\n"
               . "   })->repeat('* * * * *');\n"
               . "};\n"
            );
            $nestedV3 = "<?php\n"
               . "return static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
               . "   \$Schedule->add('nested_v3', static function (): void {\n"
               . "      file_put_contents({$nestedLogExpr}, \"v3\\n\", FILE_APPEND | LOCK_EX);\n"
               . "   })->repeat('*/5 * * * * *');\n"
               . "};\n";
            $nestedV3Expr = var_export($nestedV3, true);
            $nestedV2 = "<?php\n"
               . "file_put_contents({$nestedLogExpr}, \"v2_load\\n\", FILE_APPEND | LOCK_EX);\n"
               . "file_put_contents({$nestedFileExpr}, {$nestedV3Expr});\n"
               . $spec['trigger']
               . "return static function (Bootgly\\ACI\\Schedule \$Schedule): void {\n"
               . "   file_put_contents({$nestedLogExpr}, \"v2_registered\\n\", FILE_APPEND | LOCK_EX);\n"
               . "   \$Schedule->add('nested_v2', static function (): void {\n"
               . "      file_put_contents({$nestedLogExpr}, \"v2\\n\", FILE_APPEND | LOCK_EX);\n"
               . "   })->repeat('*/5 * * * * *');\n"
               . "};\n";

            $nsPipes = [];
            $NsProcess = proc_open(
               [PHP_BINARY, '-r', $spyHarness, $nestedDir, BOOTGLY_ROOT_DIR, 'nested-reload.php'],
               [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
               $nsPipes,
               $nestedDir
            );
            if (is_resource($NsProcess)) {
               $activeProcesses[] = [$NsProcess, $nsPipes];
            }
            $nsOut = '';
            $nsErr = '';
            $nsStarted = false;
            $nsReady = false;
            $nsReloaded = false;
            $nsSynced1 = false;
            $nsSynced2 = false;
            $nsLines = [];
            $nsEvents = [];
            $nsExit = -1;
            if (is_resource($NsProcess)) {
               stream_set_blocking($nsPipes[1], false);
               stream_set_blocking($nsPipes[2], false);
               $nsPID = (int) proc_get_status($NsProcess)['pid'];

               $nsStarted = $readUntil($nsOut, $nsErr, $nsPipes, 'Schedule worker started.');
               if ($nsStarted === true) {
                  $waitForLog($nestedLog, 1);
                  fwrite($nsPipes[0], 'P');
                  $nsReady = $readUntil($nsOut, $nsErr, $nsPipes, "PING:1780000020\n");
                  if ($nsReady === true) {
                     file_put_contents($nestedFile, $nestedV2);
                     posix_kill($nsPID, SIGUSR2);
                     $nsReloaded = $readUntil($nsOut, $nsErr, $nsPipes, 'Schedule reloaded');
                  }
               }
               if ($nsReloaded === true) {
                  $nsSynced1 = $syncLoop($nsOut, $nsErr, $nsPipes, 'S', 1_780_000_025);
                  $nsSynced2 = $syncLoop($nsOut, $nsErr, $nsPipes, 'S', 1_780_000_030);
                  $nsLines = @file($nestedLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
               }

               if ($nsStarted === false || $nsReloaded === false || $nsSynced1 === false || $nsSynced2 === false) {
                  $terminate($NsProcess, $nsPipes);
                  array_pop($activeProcesses);
               }
               else {
                  posix_kill($nsPID, SIGTERM);
                  fclose($nsPipes[0]);
                  stream_set_blocking($nsPipes[1], true);
                  stream_set_blocking($nsPipes[2], true);
                  $nsOut .= (string) stream_get_contents($nsPipes[1]);
                  $nsErr .= (string) stream_get_contents($nsPipes[2]);
                  fclose($nsPipes[1]);
                  fclose($nsPipes[2]);
                  $nsExit = proc_close($NsProcess);
                  array_pop($activeProcesses);
               }

               foreach (explode("\n", $nsOut) as $line) {
                  if (str_starts_with($line, 'EVENTS:')) {
                     $decoded = json_decode(substr($line, 7), true);
                     if (is_array($decoded)) {
                        $nsEvents = $decoded;
                     }
                  }
               }
            }
            $nsDefers = [];
            $nsCancels = 0;
            foreach ($nsEvents as $event) {
               if (($event['op'] ?? '') === 'defer') {
                  $nsDefers[] = (int) ($event['at'] ?? 0);
               }
               elseif (($event['op'] ?? '') === 'cancel') {
                  $nsCancels++;
               }
            }
            $nsReloadCount = substr_count($nsOut, 'Schedule reloaded');

            yield assert(
               assertion: $nsStarted === true
                  && $nsReady === true
                  && $nsReloaded === true
                  && $nsReloadCount === $spec['reloads']
                  && $nsSynced1 === true
                  && $nsSynced2 === true
                  && $nsLines === ['v1', 'v2_load', 'v2_registered', 'v3', 'v3']
                  && $nsDefers === $spec['defers']
                  && $nsCancels === $spec['cancels']
                  && $nsExit === 0,
               description: "{$spec['label']} discards stale v2, keeps v3 active, and leaves one timer chain armed — reloads={$nsReloadCount} lines=" . implode(',', $nsLines) . ' defers=' . implode(',', $nsDefers) . " cancels={$nsCancels} exit={$nsExit}"
            );
         }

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
            $stateFile = "{$projBase}/storage/pids/Proj.{$projPID}.json";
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

         // # 3. Broken schedule.php on boot exits non-zero (so systemd Restart=always recovers)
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
