<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Process::daemonize() and announce(): validation, session/umask/chdir/detach and readiness handshake',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_setsid') === false
      || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $Process = new Process('DaemonTest', (string) getmypid());

      // # Invalid timeouts, missing directory and owned-child refusal
      $invalidTimeout = false;
      try {
         $Process->daemonize(timeout: -1.0);
      }
      catch (InvalidArgumentException) {
         $invalidTimeout = true;
      }

      $overHorizon = false;
      try {
         $Process->daemonize(timeout: Watcher::HORIZON + 1.0);
      }
      catch (InvalidArgumentException) {
         $overHorizon = true;
      }

      $dir = Temporaries::reserve('daemonize');

      $badDirCaught = false;
      try {
         $Process->daemonize(directory: "{$dir}/nonexistent-dir", detach: false, timeout: 0.0);
      }
      catch (RuntimeException) {
         $badDirCaught = true;
      }

      // Non-traversable 0600 directory rejected pre-fork when non-root (R2-L10)
      $noExecCaught = true;
      if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
         $noExecDir = "{$dir}/noexec";
         mkdir($noExecDir, 0600);
         chmod($noExecDir, 0600);
         $noExecCaught = false;
         try {
            $Process->daemonize(directory: $noExecDir, detach: false, timeout: 0.0);
         }
         catch (RuntimeException) {
            $noExecCaught = true;
         }
         finally {
            chmod($noExecDir, 0700);
         }
      }

      // Refusal when Process already owns a child
      $Owned = new Process('DaemonOwnedTest', (string) getmypid());
      $Owned->Children->push(999_999, 0);
      $ownedRefused = false;
      try {
         $Owned->daemonize(detach: false, timeout: 0.0);
      }
      catch (RuntimeException) {
         $ownedRefused = true;
      }
      $Owned->Children->remove(999_999);

      // # announce() without an open readiness channel returns false
      $noChannel = $Process->announce();

      $reportFile = "{$dir}/report.json";

      // # Readiness handshake success: setsid + claim + chdir + umask + detach (GC-safe!) + announce()
      $daemonPID = $Process->daemonize(
         directory: $dir,
         umask: 0077,
         detach: true,
         timeout: 5.0
      );
      if ($daemonPID === 0) {
         $actualMask = umask();
         umask($actualMask);
         $fdsBefore = PHP_OS_FAMILY === 'Linux'
            ? [@readlink('/proc/self/fd/0'), @readlink('/proc/self/fd/1'), @readlink('/proc/self/fd/2')]
            : ['/dev/null', '/dev/null', '/dev/null'];
         $pid = posix_getpid();
         $sid = posix_getsid(0);
         $master = $Process->master;
         $cwd = getcwd();
         $Process->announce();

         // Drop $Process and force GC: FDs 0-2 must remain pinned to /dev/null (H1)
         unset($Process);
         gc_collect_cycles();
         $fdsAfterGC = PHP_OS_FAMILY === 'Linux'
            ? [@readlink('/proc/self/fd/0'), @readlink('/proc/self/fd/1'), @readlink('/proc/self/fd/2')]
            : ['/dev/null', '/dev/null', '/dev/null'];
         $probe = fopen("{$dir}/echo-probe.txt", 'w');
         echo 'MUST_NOT_CORRUPT_PROBE';
         if (is_resource($probe)) {
            fclose($probe);
         }

         $payload = json_encode([
            'pid' => $pid,
            'sid' => $sid,
            'master' => $master,
            'cwd' => $cwd,
            'umask' => $actualMask,
            'fdsBefore' => $fdsBefore,
            'fdsAfterGC' => $fdsAfterGC,
            'probe' => (string) @file_get_contents("{$dir}/echo-probe.txt"),
         ]);
         // ! Published whole: the report's name never holds a half-written document
         file_put_contents("{$reportFile}.tmp", (string) $payload);
         rename("{$reportFile}.tmp", $reportFile);
         usleep(500_000);
         exit(0);
      }

      $aliveAfterReady = Process::check($daemonPID);
      // @@ Wait for the daemon's post-GC report until it decodes — its file existing is
      //    not enough — or until the daemon is gone without one
      $raw = '';
      $report = null;
      $reaped = false;
      $waiting = hrtime(true);
      $waitUntil = $waiting + 2_000_000_000;
      do {
         // ! Reaped before the read: a report renamed in before the exit is still seen
         $reaped = pcntl_waitpid($daemonPID, $status, WNOHANG) === $daemonPID;
         $raw = (string) @file_get_contents($reportFile);
         $report = json_decode($raw, true);
         if (is_array($report) || $reaped) {
            break;
         }

         usleep(10_000);
      } while (hrtime(true) < $waitUntil);
      $waited = (int) ((hrtime(true) - $waiting) / 1_000_000);
      // ? Still running: stopped only now (a reaped PID may already name another process)
      if ($reaped === false) {
         @posix_kill($daemonPID, SIGKILL);
         pcntl_waitpid($daemonPID, $status);
      }

      $realDir = realpath($dir);
      $devNull3 = ['/dev/null', '/dev/null', '/dev/null'];
      $excerpt = var_export(substr($raw, 0, 300), true);

      yield new Assertion(
         description: 'daemonize() + announce() enforces guards, redirects FDs 0-2 onto /dev/null across GC and confirms readiness',
         fallback: "The daemon's report as read after {$waited} ms: {$excerpt}"
      )
         ->expect([
            'invalidTimeout' => $invalidTimeout,
            'overHorizon' => $overHorizon,
            'badDirCaught' => $badDirCaught,
            'noExecCaught' => $noExecCaught,
            'ownedRefused' => $ownedRefused,
            'noChannel' => $noChannel,
            'daemonPID' => $daemonPID > 0,
            'aliveAfterReady' => $aliveAfterReady,
            'sidMatchesPid' => is_array($report) && ($report['sid'] ?? -1) === $daemonPID,
            'masterClaimed' => is_array($report) && ($report['master'] ?? -1) === $daemonPID,
            'cwdMatched' => is_array($report) && realpath((string) ($report['cwd'] ?? '')) === $realDir,
            'umaskApplied' => is_array($report) && ($report['umask'] ?? -1) === 0077,
            'fdsBefore' => is_array($report) && ($report['fdsBefore'] ?? null) === $devNull3,
            'fdsAfterGC' => is_array($report) && ($report['fdsAfterGC'] ?? null) === $devNull3,
            'probeClean' => is_array($report) && ($report['probe'] ?? null) === '',
         ], Op::Identical, [
            'invalidTimeout' => true,
            'overHorizon' => true,
            'badDirCaught' => true,
            'noExecCaught' => true,
            'ownedRefused' => true,
            'noChannel' => false,
            'daemonPID' => true,
            'aliveAfterReady' => true,
            'sidMatchesPid' => true,
            'masterClaimed' => true,
            'cwdMatched' => true,
            'umaskApplied' => true,
            'fdsBefore' => true,
            'fdsAfterGC' => true,
            'probeClean' => true,
         ])
         ->assert();

      // # Readiness handshake fault with a forked child must return promptly (M7, not full 5s timeout)
      $faultMessage = '';
      $FaultProcess = new Process('DaemonFaultTest', (string) getmypid());
      $faultStart = hrtime(true);
      try {
         $faultPID = $FaultProcess->daemonize(detach: true, timeout: 5.0);
         if ($faultPID === 0) {
            $sub = pcntl_fork();
            if ($sub === 0) {
               usleep(2_000_000);
               exit(0);
            }
            $FaultProcess->announce("listener address already in use\nextra");
            usleep(500_000);
            exit(1);
         }
      }
      catch (RuntimeException $Exception) {
         $faultMessage = $Exception->getMessage();
      }
      $faultElapsedMs = (hrtime(true) - $faultStart) / 1_000_000;

      // # Readiness handshake timeout: daemon never announces, launcher kills AND reaps it
      $timeoutCaught = false;
      $timeoutPidFile = "{$dir}/timeout.pid";
      $TimeoutProcess = new Process('DaemonTimeoutTest', (string) getmypid());
      try {
         $timeoutPID = $TimeoutProcess->daemonize(detach: true, timeout: 0.6);
         if ($timeoutPID === 0) {
            $tmpPidFile = "{$timeoutPidFile}.tmp";
            file_put_contents($tmpPidFile, (string) posix_getpid());
            rename($tmpPidFile, $timeoutPidFile);
            usleep(5_000_000);
            exit(0);
         }
      }
      catch (RuntimeException $Exception) {
         $timeoutCaught = str_contains($Exception->getMessage(), 'before readiness');
      }
      $timedOutPID = (int) @file_get_contents($timeoutPidFile);
      $timedOutDead = $timedOutPID > 0 && Process::check($timedOutPID) === false;
      $timedOutReaped = $timedOutPID > 0 && pcntl_waitpid($timedOutPID, $tStatus, WNOHANG) === -1;

      // # Fire-and-forget daemonize(timeout: 0.0) returns positive child PID immediately
      $FireProcess = new Process('DaemonFireTest', (string) getmypid());
      $firePID = $FireProcess->daemonize(detach: true, timeout: 0.0);
      if ($firePID === 0) {
         exit(0);
      }
      pcntl_waitpid($firePID, $fireStatus);

      // # Fail-closed /dev/null detach guard (pre-fork & child-side detach(): bool) under open_basedir (R2-M4, R3-L7)
      $detachRefused = false;
      $detachMethodFalse = false;
      if (function_exists('proc_open')) {
         $openBase = BOOTGLY_ROOT_DIR . PATH_SEPARATOR . $dir;
         $probeCode = <<<'PHP'
$_SERVER['SCRIPT_FILENAME'] = '';
require $argv[1];
$P = new Bootgly\ACI\Process('DetachGuard');
$pre = false;
try {
   $P->daemonize(detach: true, timeout: 0.0);
}
catch (RuntimeException $e) {
   $pre = str_contains($e->getMessage(), '/dev/null');
}
$Method = new ReflectionMethod($P, 'detach');
$childDetach = $Method->invoke($P);
file_put_contents($argv[2], json_encode(['pre' => $pre, 'childDetach' => $childDetach]));
PHP;
         $detachReport = "{$dir}/detach-guard.json";
         $dp = [];
         $dEnv = getenv();
         unset($dEnv['BOOTGLY_STORAGE_DIR']);
         $dProc = proc_open(
            [PHP_BINARY, '-d', "open_basedir={$openBase}", '-r', $probeCode, BOOTGLY_ROOT_DIR . 'autoboot.php', $detachReport],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $dp,
            $dir,
            $dEnv
         );
         if (is_resource($dProc)) {
            stream_get_contents($dp[1]);
            stream_get_contents($dp[2]);
            fclose($dp[1]);
            fclose($dp[2]);
            proc_close($dProc);
            $dJson = json_decode((string) @file_get_contents($detachReport), true);
            $detachRefused = is_array($dJson) && ($dJson['pre'] ?? null) === true;
            $detachMethodFalse = is_array($dJson) && ($dJson['childDetach'] ?? null) === false;
         }
      }

      yield new Assertion(description: 'daemonize() sanitizes & surfaces faults promptly even with forked children, fails closed on /dev/null, kills/reaps timed-out daemons and supports timeout=0.0')
         ->expect([
            'faultReported' => str_contains($faultMessage, 'listener address already in use extra'),
            'faultPrompt' => $faultElapsedMs < 2_000.0,
            'timeoutCaught' => $timeoutCaught,
            'timedOutDead' => $timedOutDead,
            'timedOutReaped' => $timedOutReaped,
            'firePID' => $firePID > 0,
            'detachRefused' => $detachRefused,
            'detachMethodFalse' => $detachMethodFalse,
         ], Op::Identical, [
            'faultReported' => true,
            'faultPrompt' => true,
            'timeoutCaught' => true,
            'timedOutDead' => true,
            'timedOutReaped' => true,
            'firePID' => true,
            'detachRefused' => true,
            'detachMethodFalse' => true,
         ])
         ->assert();
   }),
);
