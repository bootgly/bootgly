<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Clock;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler as LogHandler;
use Bootgly\ACI\Logs\Handlers as LogHandlers;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process;
use Bootgly\ACI\Process\Children;
use Bootgly\ACI\Process\Events;
use Bootgly\ACI\Process\Supervisor;
use Bootgly\ACI\Process\Supervisor\Restarts;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Process\\Supervisor: multi-worker pool, crash backoff, max-restarts, recycle (75), graceful drain and SIGKILL escalation',
   skip: function_exists('pcntl_fork') === false
      || function_exists('pcntl_signal') === false
      || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      // # Validation bounds (including HORIZON and signal validation)
      $invalid = [];
      foreach ([
         static fn () => new Supervisor(workers: 0),
         static fn () => new Supervisor(backoff: -0.1),
         static fn () => new Supervisor(backoff: Watcher::HORIZON + 1.0),
         static fn () => new Supervisor(backoff: 2.0, backoffCap: 1.0),
         static fn () => new Supervisor(stability: -1.0),
         static fn () => new Supervisor(maxRestarts: -1),
         static fn () => new Supervisor(drain: -0.5),
         static fn () => new Supervisor(drain: Watcher::HORIZON + 1.0),
         static fn () => new Supervisor(signal: 0),
         static fn () => new Supervisor(signal: SIGSTOP),
      ] as $case) {
         try {
            $case();
            $invalid[] = false;
         }
         catch (InvalidArgumentException) {
            $invalid[] = true;
         }
      }

      $StopValidator = new Supervisor(workers: 1);
      foreach ([
         static fn () => $StopValidator->stop(0),
         static fn () => $StopValidator->stop(SIGSTOP),
      ] as $case) {
         try {
            $case();
            $invalid[] = false;
         }
         catch (InvalidArgumentException) {
            $invalid[] = true;
         }
      }

      yield new Assertion(description: 'Supervisor rejects invalid configuration bounds, over-horizon durations and invalid stop signals')
         ->expect($invalid, Op::Identical, array_fill(0, 12, true))
         ->assert();

      $dir = Temporaries::reserve('supervisor');

      // # 1. Multi-worker clean completion under Restarts::Failure (exit 0 not reforked)
      $Clean = new Supervisor(workers: 3, Restarts: Restarts::Failure);
      $cleanOk = $Clean->run(static function (int $index) use ($dir): int {
         file_put_contents("{$dir}/clean-{$index}.ok", (string) posix_getpid());

         return 0;
      });
      $cleanFiles = [
         is_file("{$dir}/clean-0.ok"),
         is_file("{$dir}/clean-1.ok"),
         is_file("{$dir}/clean-2.ok"),
      ];

      yield new Assertion(description: 'Clean exit 0 workers finish without refork under Restarts::Failure')
         ->expect([
            'ok' => $cleanOk,
            'files' => $cleanFiles,
            'restarts' => $Clean->restarts,
            'crashes' => $Clean->crashes,
         ], Op::Identical, [
            'ok' => true,
            'files' => [true, true, true],
            'restarts' => 0,
            'crashes' => 0,
         ])
         ->assert();

      // # 2. Crash + exponential backoff refork + eventual recovery
      $crashCounter = "{$dir}/crash.count";
      file_put_contents($crashCounter, '0');
      $Backoff = new Supervisor(
         workers: 1,
         Restarts: Restarts::Failure,
         backoff: 0.03,
         backoffCap: 0.2,
         stability: 5.0,
         maxRestarts: 5
      );
      $started = hrtime(true);
      $recoveredOk = $Backoff->run(static function () use ($crashCounter): int {
         $attempt = (int) file_get_contents($crashCounter) + 1;
         file_put_contents($crashCounter, (string) $attempt);

         return $attempt < 3 ? 1 : 0;
      });
      $backoffElapsedMs = (hrtime(true) - $started) / 1_000_000;

      // # 3. Max-restarts exhaustion returns false
      $Exhaust = new Supervisor(
         workers: 1,
         Restarts: Restarts::Failure,
         backoff: 0.01,
         backoffCap: 0.02,
         stability: 5.0,
         maxRestarts: 2
      );
      $exhaustOk = $Exhaust->run(static fn (): int => 1);

      yield new Assertion(description: 'Crash backoff reforks with delay and stops once maxRestarts is exceeded')
         ->expect([
            'recoveredOk' => $recoveredOk,
            'attempts' => (int) file_get_contents($crashCounter),
            'backoffCrashes' => $Backoff->crashes,
            'backoffRestarts' => $Backoff->restarts,
            'backoffWaited' => $backoffElapsedMs >= 80.0, // 30ms + 60ms = 90ms
            'exhaustOk' => $exhaustOk,
            'exhaustCrashes' => $Exhaust->crashes,
            'exhaustRestarts' => $Exhaust->restarts,
            'exhaustedSlot' => $Exhaust->exhausted[0] ?? false,
         ], Op::Identical, [
            'recoveredOk' => true,
            'attempts' => 3,
            'backoffCrashes' => 2,
            'backoffRestarts' => 2,
            'backoffWaited' => true,
            'exhaustOk' => false,
            'exhaustCrashes' => 3,
            'exhaustRestarts' => 2,
            'exhaustedSlot' => true,
         ])
         ->assert();

      // # 4. Voluntary recycle (RECYCLE = 75) reforks immediately with ZERO backoff even when backoff = 10s
      $recycleCounter = "{$dir}/recycle.count";
      file_put_contents($recycleCounter, '0');
      $Recycler = new Supervisor(
         workers: 1,
         Restarts: Restarts::Failure,
         backoff: 10.0,
         backoffCap: 30.0
      );
      $started = hrtime(true);
      $recycleOk = $Recycler->run(static function () use ($recycleCounter): int {
         $attempt = (int) file_get_contents($recycleCounter) + 1;
         file_put_contents($recycleCounter, (string) $attempt);

         return $attempt < 3 ? Supervisor::RECYCLE : 0;
      });
      $recycleElapsedMs = (hrtime(true) - $started) / 1_000_000;

      yield new Assertion(description: 'RECYCLE (75) resets streak and reforks immediately without crash backoff')
         ->expect([
            'ok' => $recycleOk,
            'attempts' => (int) file_get_contents($recycleCounter),
            'recycles' => $Recycler->recycles,
            'crashes' => $Recycler->crashes,
            'streak' => $Recycler->streaks[0] ?? -1,
            'immediate' => $recycleElapsedMs < 2_000.0,
         ], Op::Identical, [
            'ok' => true,
            'attempts' => 3,
            'recycles' => 2,
            'crashes' => 0,
            'streak' => 0,
            'immediate' => true,
         ])
         ->assert();

      // # 5. Graceful drain: SIGTERM lets worker finish in-flight work before exiting
      $drainReady = "{$dir}/drain.ready";
      $drainDone = "{$dir}/drain.done";
      $parentPID = posix_getpid();

      $signaller = pcntl_fork();
      if ($signaller === 0) {
         $deadline = hrtime(true) + 3_000_000_000;
         while (is_file($drainReady) === false && hrtime(true) < $deadline) {
            usleep(5_000);
         }
         posix_kill($parentPID, SIGTERM);
         exit(0);
      }

      $Drain = new Supervisor(workers: 1, Restarts: Restarts::Failure, drain: 5.0);
      try {
         $drainOk = $Drain->run(static function () use ($drainReady, $drainDone): int {
            $Loop = new Watcher();
            $Loop->trap(SIGTERM, static function () use ($Loop, $drainDone): void {
               // Simulate completing an in-flight unit of work before stopping
               usleep(40_000);
               file_put_contents($drainDone, 'completed');
               $Loop->destroy();
            });
            file_put_contents($drainReady, (string) posix_getpid());
            $Loop->loop();

            return 0;
         });
      }
      finally {
         if ($signaller > 0) {
            pcntl_waitpid($signaller, $sigStatus);
         }
      }

      // # 6. Drain escalation under EINTR (H3): stubborn workers ignoring SIGTERM are SIGKILLed & reaped cleanly
      $stubbornPidFile = "{$dir}/stubborn.pids";
      $prevUsr2 = pcntl_signal_get_handler(SIGUSR2);
      pcntl_signal(SIGUSR2, static function (): void {}, false);

      $signaller2 = pcntl_fork();
      if ($signaller2 === 0) {
         $deadline = hrtime(true) + 3_000_000_000;
         while (hrtime(true) < $deadline) {
            $lines = array_filter(explode("\n", trim((string) @file_get_contents($stubbornPidFile))));
            if (count($lines) >= 2) {
               break;
            }
            usleep(5_000);
         }
         posix_kill($parentPID, SIGTERM);
         usleep(100_000);
         for ($i = 0; $i < 60; $i++) {
            posix_kill($parentPID, SIGUSR2);
            usleep(500);
         }
         exit(0);
      }

      $Escalate = new Supervisor(workers: 2, Restarts: Restarts::Failure, drain: 0.12);
      $started = hrtime(true);
      try {
         $escalateOk = $Escalate->run(static function () use ($stubbornPidFile): int {
            pcntl_signal(SIGTERM, SIG_IGN);
            file_put_contents($stubbornPidFile, posix_getpid() . "\n", FILE_APPEND | LOCK_EX);
            usleep(10_000_000);

            return 0;
         });
      }
      finally {
         if ($signaller2 > 0) {
            @posix_kill($signaller2, SIGKILL);
            while (
               pcntl_waitpid($signaller2, $sigStatus2) === -1
               && function_exists('pcntl_get_last_error')
               && defined('PCNTL_EINTR')
               && pcntl_get_last_error() === PCNTL_EINTR
            ) {
            }
         }
         pcntl_signal_dispatch();
         pcntl_signal(SIGUSR2, $prevUsr2);
      }
      $escalateElapsedMs = (hrtime(true) - $started) / 1_000_000;
      $stubbornPIDs = array_values(array_filter(array_map('intval', explode("\n", trim((string) @file_get_contents($stubbornPidFile))))));
      $allStubbornReaped = count($stubbornPIDs) === 2;
      foreach ($stubbornPIDs as $sPID) {
         if (Process::check($sPID) || pcntl_waitpid($sPID, $sSt, WNOHANG) !== -1) {
            $allStubbornReaped = false;
         }
      }

      // # 7. Restarts::Always, Restarts::Never, stability reset, uncaught Throwable, Boot/Shutdown events & M8 cancelled-backoff restarts count
      $alwaysCount = "{$dir}/always.count";
      file_put_contents($alwaysCount, '0');
      $Always = new Supervisor(
         workers: 1,
         Restarts: Restarts::Always,
         backoff: 0.01,
         backoffCap: 0.02,
         stability: 5.0,
         maxRestarts: 2
      );
      $alwaysOk = $Always->run(static function () use ($alwaysCount): int {
         $n = (int) file_get_contents($alwaysCount) + 1;
         file_put_contents($alwaysCount, (string) $n);

         return 0;
      });

      $Never = new Supervisor(workers: 1, Restarts: Restarts::Never);
      $neverThrowOk = $Never->run(static function (): int {
         throw new RuntimeException('worker-crash-in-never');
      });

      $NeverRecycle = new Supervisor(workers: 1, Restarts: Restarts::Never);
      $neverRecycleOk = $NeverRecycle->run(static fn (): int => Supervisor::RECYCLE);

      // Stability reset: 2 crashes separated by > stability (40ms) never exhaust maxRestarts=1
      $stabCount = "{$dir}/stab.count";
      file_put_contents($stabCount, '0');
      $Stable = new Supervisor(
         workers: 1,
         Restarts: Restarts::Failure,
         backoff: 0.005,
         backoffCap: 0.01,
         stability: 0.04,
         maxRestarts: 1
      );
      $stableOk = $Stable->run(static function () use ($stabCount): int {
         $n = (int) file_get_contents($stabCount) + 1;
         file_put_contents($stabCount, (string) $n);
         usleep(55_000);

         return $n < 3 ? 1 : 0;
      });

      // Exit-code clamp (R2-M7): returning 256 (0 mod 256) or 331 (75/RECYCLE mod 256) must be classified as crash (1)
      $Clamp256 = new Supervisor(workers: 1, Restarts: Restarts::Never);
      $clamp256Ok = $Clamp256->run(static fn (): int => 256);

      $Clamp331 = new Supervisor(workers: 1, Restarts: Restarts::Failure, backoff: 0.005, maxRestarts: 1);
      $clamp331Ok = $Clamp331->run(static fn (): int => 331);

      // M8 + Shutdown event: SIGQUIT during long backoff cancels timer without incrementing $restarts
      // Synchronize on the crashing worker's PID exiting before sending SIGQUIT (zero blind sleep race)
      $shutdownFired = false;
      $onShutdown = static function (Emission $E) use (&$shutdownFired): void {
         $shutdownFired = true;
      };
      Emitter::$Instance->listen(Events::Shutdown, $onShutdown);
      $bootFile = "{$dir}/boot.event";
      $onBoot = static function (Emission $E) use ($bootFile): void {
         file_put_contents($bootFile, 'booted', FILE_APPEND | LOCK_EX);
      };
      Emitter::$Instance->listen(Events::Boot, $onBoot);

      $crashPidFile = "{$dir}/cancel-backoff.pid";
      $CancelBackoff = new Supervisor(workers: 1, Restarts: Restarts::Failure, backoff: 5.0, drain: 0.2);
      $sig3 = pcntl_fork();
      if ($sig3 === 0) {
         $deadline = hrtime(true) + 3_000_000_000;
         $crashedPID = 0;
         while ($crashedPID <= 0 && hrtime(true) < $deadline) {
            if (is_file($crashPidFile)) {
               $crashedPID = (int) trim((string) @file_get_contents($crashPidFile));
            }
            if ($crashedPID <= 0) {
               usleep(5_000);
            }
         }
         while ($crashedPID > 0 && Process::check($crashedPID) && hrtime(true) < $deadline) {
            usleep(5_000);
         }
         // Give parent SIGCHLD handler time to run classify() and arm the 5s backoff timer
         usleep(40_000);
         posix_kill($parentPID, SIGQUIT);
         exit(0);
      }
      try {
         $CancelBackoff->run(static function () use ($crashPidFile): int {
            $tmpPid = "{$crashPidFile}.tmp";
            file_put_contents($tmpPid, (string) posix_getpid());
            rename($tmpPid, $crashPidFile);

            return 1;
         });
      }
      finally {
         if ($sig3 > 0) {
            pcntl_waitpid($sig3, $sig3St);
         }
         Emitter::$Instance->forget(Events::Shutdown, $onShutdown);
         Emitter::$Instance->forget(Events::Boot, $onBoot);
      }

      // # 8. R3-H1 + R2-L8: unexpected exception escaping loop() with throwing Logger still
      //   SIGKILLs & reaps live children, restores signal traps, resets $running and preserves original exception
      $prevSigterm = pcntl_signal_get_handler(SIGTERM);
      $logFaultOrigins = [];
      $prevReporters = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$logFaultOrigins): void {
         $logFaultOrigins[] = $context['origin'] ?? '';
      };

      $AbortLogger = new Logger('sup-abort');
      $AbortLogger->Handlers = new LogHandlers();
      $AbortLogger->Handlers->push(new class extends LogHandler {
         protected function write (string $formatted, Record $Record): bool
         {
            throw new RuntimeException('log-sink-failed');
         }
      });
      $abortPIDs = [];
      $AbortClock = new class extends Clock {
         // * Data
         public null|Closure $OnAbort = null;

         // * Metadata
         public int $reads = 0;
         public int $tick {
            get {
               $this->reads++;
               if ($this->reads >= 3) {
                  if ($this->OnAbort !== null) {
                     ($this->OnAbort)();
                  }

                  throw new RuntimeException('clock-abort-boom');
               }

               return (int) hrtime(true);
            }
         }
      };

      $AbortSup = new Supervisor(workers: 2, drain: 0.2, Clock: $AbortClock, Logger: $AbortLogger);
      $AbortClock->OnAbort = static function () use ($AbortSup, &$abortPIDs): void {
         $abortPIDs = array_values($AbortSup->Children->PIDs);
      };
      $abortCaught = '';
      try {
         $AbortSup->run(static function (): int {
            usleep(10_000_000);

            return 0;
         });
      }
      catch (RuntimeException $Exception) {
         $abortCaught = $Exception->getMessage();
      }
      finally {
         Throwables::$reporters = $prevReporters;
      }
      $abortReaped = count($abortPIDs) === 2;
      foreach ($abortPIDs as $aPID) {
         if (Process::check($aPID) || pcntl_waitpid($aPID, $aSt, WNOHANG) !== -1) {
            $abortReaped = false;
         }
      }
      $abortSigtermRestored = pcntl_signal_get_handler(SIGTERM) === $prevSigterm;

      // # 9. R2-L9: Children::terminate(timeout: 0) kills & reaps stubborn children under EINTR
      $TermChildren = new Children();
      $termPIDs = [];
      $termReadyFile = "{$dir}/term-eintr.pids";
      for ($ti = 0; $ti < 2; $ti++) {
         $tp = pcntl_fork();
         if ($tp === 0) {
            pcntl_signal(SIGTERM, SIG_IGN);
            file_put_contents($termReadyFile, posix_getpid() . "\n", FILE_APPEND | LOCK_EX);
            usleep(10_000_000);
            exit(0);
         }
         $TermChildren->push($tp, $ti);
         $termPIDs[] = $tp;
      }
      $tDeadline = hrtime(true) + 2_000_000_000;
      while (hrtime(true) < $tDeadline) {
         $lines = array_filter(explode("\n", trim((string) @file_get_contents($termReadyFile))));
         if (count($lines) >= 2) {
            break;
         }
         usleep(5_000);
      }
      $prevTermUsr2 = pcntl_signal_get_handler(SIGUSR2);
      $usr2Hits = 0;
      pcntl_signal(SIGUSR2, static function () use (&$usr2Hits): void {
         $usr2Hits++;
      }, false);
      $eintrSpammer = pcntl_fork();
      if ($eintrSpammer === 0) {
         for ($k = 0; $k < 200; $k++) {
            posix_kill($parentPID, SIGUSR2);
            usleep(250);
         }
         exit(0);
      }
      $uDeadline = hrtime(true) + 500_000_000;
      while ($usr2Hits === 0 && hrtime(true) < $uDeadline) {
         pcntl_signal_dispatch();
         usleep(500);
      }
      try {
         $TermChildren->terminate(timeout: 0, signal: SIGTERM);
      }
      finally {
         if ($eintrSpammer > 0) {
            @posix_kill($eintrSpammer, SIGKILL);
            while (
               pcntl_waitpid($eintrSpammer, $es) === -1
               && function_exists('pcntl_get_last_error')
               && defined('PCNTL_EINTR')
               && pcntl_get_last_error() === PCNTL_EINTR
            ) {
            }
         }
         pcntl_signal_dispatch();
         pcntl_signal(SIGUSR2, $prevTermUsr2);
      }
      $childrenTerminated = $TermChildren->PIDs === [];
      foreach ($termPIDs as $tPID) {
         if (Process::check($tPID) || pcntl_waitpid($tPID, $tSt, WNOHANG) !== -1) {
            $childrenTerminated = false;
         }
      }

      // # Layer & organizational invariants on Supervisor.php
      $source = (string) file_get_contents(BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Process/Supervisor.php');

      yield new Assertion(description: 'Graceful drain, EINTR-safe escalation/terminate, Always/Never/stability policies, abort cleanup with throwing Logger, exit-code clamp and layer rules hold')
         ->expect([
            'drainOk' => $drainOk,
            'draining' => $Drain->draining,
            'inFlightCompleted' => @file_get_contents($drainDone) === 'completed',
            'escalateOk' => $escalateOk,
            'escalatedPromptly' => $escalateElapsedMs >= 100.0 && $escalateElapsedMs < 2_000.0,
            'allStubbornReaped' => $allStubbornReaped,
            'alwaysOk' => $alwaysOk,
            'alwaysAttempts' => (int) file_get_contents($alwaysCount),
            'alwaysRestarts' => $Always->restarts,
            'neverThrowOk' => $neverThrowOk,
            'neverThrowCrashes' => $Never->crashes,
            'neverThrowRestarts' => $Never->restarts,
            'neverRecycleOk' => $neverRecycleOk,
            'neverRecycleRestarts' => $NeverRecycle->restarts,
            'stableOk' => $stableOk,
            'stableAttempts' => (int) file_get_contents($stabCount),
            'clamp256Ok' => $clamp256Ok,
            'clamp256Crashes' => $Clamp256->crashes,
            'clamp331Ok' => $clamp331Ok,
            'clamp331Recycles' => $Clamp331->recycles,
            'cancelledBackoffCrashes' => $CancelBackoff->crashes,
            'cancelledBackoffRestarts' => $CancelBackoff->restarts,
            'shutdownFired' => $shutdownFired,
            'bootFired' => @file_get_contents($bootFile) === 'booted',
            'abortCaught' => $abortCaught,
            'abortNotRunning' => $AbortSup->running,
            'abortReaped' => $abortReaped,
            'abortSigtermRestored' => $abortSigtermRestored,
            'abortLogNotified' => in_array('supervisor.log', $logFaultOrigins, true),
            'childrenTerminated' => $childrenTerminated,
            'noWpiImport' => str_contains($source, 'Bootgly\\WPI') === false,
            'noProcessParentImport' => str_contains($source, 'use Bootgly\\ACI\\Process;') === false,
         ], Op::Identical, [
            'drainOk' => true,
            'draining' => true,
            'inFlightCompleted' => true,
            'escalateOk' => true,
            'escalatedPromptly' => true,
            'allStubbornReaped' => true,
            'alwaysOk' => false,
            'alwaysAttempts' => 3,
            'alwaysRestarts' => 2,
            'neverThrowOk' => false,
            'neverThrowCrashes' => 1,
            'neverThrowRestarts' => 0,
            'neverRecycleOk' => true,
            'neverRecycleRestarts' => 0,
            'stableOk' => true,
            'stableAttempts' => 3,
            'clamp256Ok' => false,
            'clamp256Crashes' => 1,
            'clamp331Ok' => false,
            'clamp331Recycles' => 0,
            'cancelledBackoffCrashes' => 1,
            'cancelledBackoffRestarts' => 0,
            'shutdownFired' => true,
            'bootFired' => true,
            'abortCaught' => 'clock-abort-boom',
            'abortNotRunning' => false,
            'abortReaped' => true,
            'abortSigtermRestored' => true,
            'abortLogNotified' => true,
            'childrenTerminated' => true,
            'noWpiImport' => true,
            'noProcessParentImport' => true,
         ])
         ->assert();
   }),
);
