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
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Watcher: Signalling trap/untrap, idle wakeup, exclusivity, fork destroy and exception containment',
   skip: function_exists('pcntl_signal') === false
      || function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $previousUsr1 = pcntl_signal_get_handler(SIGUSR1);
      $previousUsr2 = pcntl_signal_get_handler(SIGUSR2);

      $Watcher = new Watcher();
      $Other = new Watcher();

      try {
         // # Invalid signals refused
         $rejected = [];
         foreach ([0, -1, SIGKILL, SIGSTOP] as $bad) {
            try {
               $Watcher->trap($bad, static function (): void {});
               $rejected[] = false;
            }
            catch (InvalidArgumentException) {
               $rejected[] = true;
            }
         }

         yield new Assertion(description: 'Watcher implements Signalling and refuses uncatchable signals')
            ->expect([
               'signalling' => $Watcher instanceof Signalling,
               'rejected' => $rejected,
            ], Op::Identical, [
               'signalling' => true,
               'rejected' => [true, true, true, true],
            ])
            ->assert();

         // # Cross-loop exclusivity + idle signal wakeup (0 streams, 0 timers)
         $received = [];
         $Watcher->trap(SIGUSR1, static function (int $signal) use ($Watcher, &$received): void {
            $received[] = $signal;
            $Watcher->destroy();
         });

         $exclusive = false;
         try {
            $Other->trap(SIGUSR1, static function (): void {});
         }
         catch (LogicException) {
            $exclusive = true;
         }

         // Fork a tiny signaller child so it wakes the blocked signal-only wait
         $parentPID = posix_getpid();
         $childPID = pcntl_fork();
         if ($childPID === 0) {
            usleep(40_000);
            posix_kill($parentPID, SIGUSR1);
            exit(0);
         }

         $started = hrtime(true);
         try {
            $Watcher->loop();
         }
         finally {
            if ($childPID > 0) {
               pcntl_waitpid($childPID, $status);
            }
         }
         $elapsed = hrtime(true) - $started;

         // After destroy(), custom prior disposition is restored (not just SIG_DFL)
         $restored = pcntl_signal_get_handler(SIGUSR1) === $previousUsr1;
         $customHandler = static function (): void {};
         pcntl_signal(SIGUSR1, $customHandler);
         $Other->trap(SIGUSR1, static function (): void {});
         $untrapped = $Other->untrap(SIGUSR1);
         $customRestored = pcntl_signal_get_handler(SIGUSR1) === $customHandler;
         pcntl_signal(SIGUSR1, $previousUsr1);
         $untrapAgain = $Other->untrap(SIGUSR1);

         yield new Assertion(description: 'A signal wakes an idle Watcher, enforces exclusivity and restores custom dispositions on destroy/untrap')
            ->expect([
               'exclusive' => $exclusive,
               'received' => $received,
               'wokePromptly' => $elapsed < 2_000_000_000,
               'restored' => $restored,
               'customRestored' => $customRestored,
               'untrapped' => $untrapped,
               'untrapAgain' => $untrapAgain,
            ], Op::Identical, [
               'exclusive' => true,
               'received' => [SIGUSR1],
               'wokePromptly' => true,
               'restored' => true,
               'customRestored' => true,
               'untrapped' => true,
               'untrapAgain' => false,
            ])
            ->assert();

         // # Pre-wait signal race (H2), SIGNAL_WAIT bound (2nd tick inside Selector::wait),
         //   continuous-signal I/O non-starvation (R2-H2), and throwing Fiber finally in destroy() (M4)
         $RaceClock = new class extends Clock {
            public int $reads = 0;
            public int $triggerOn = 1;
            public int $tick {
               get {
                  $this->reads++;
                  if ($this->reads === $this->triggerOn) {
                     posix_kill(posix_getpid(), SIGUSR1);
                  }

                  return (int) hrtime(true);
               }
            }
         };
         $RaceLoop = new Watcher($RaceClock);
         $raceCaught = false;
         $RaceLoop->trap(SIGUSR1, static function () use ($RaceLoop, &$raceCaught): void {
            $raceCaught = true;
            $RaceLoop->destroy();
         });
         $raceStart = hrtime(true);
         $RaceLoop->loop();
         $raceElapsedMs = (hrtime(true) - $raceStart) / 1_000_000;

         // Fire on the 2nd $tick read (inside Selector::wait(), AFTER pre-wait flush) to pin SIGNAL_WAIT (250ms, not 60s)
         $CapClock = clone $RaceClock;
         $CapClock->reads = 0;
         $CapClock->triggerOn = 2;
         $CapLoop = new Watcher($CapClock);
         $capCaught = false;
         $CapLoop->trap(SIGUSR1, static function () use ($CapLoop, &$capCaught): void {
            $capCaught = true;
            $CapLoop->destroy();
         });
         $capStart = hrtime(true);
         $CapLoop->loop();
         $capElapsedMs = (hrtime(true) - $capStart) / 1_000_000;

         // Continuous signals must NEVER starve ready stream I/O (R2-H2)
         [$StarveA, $StarveB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($StarveA, false);
         fwrite($StarveB, 'ready');
         $StarveLoop = new Watcher();
         $starveSigs = 0;
         $starveRead = '';
         $StarveLoop->add($StarveA, Scheduler::SCHEDULE_READ, static function ($Stream) use ($StarveLoop, &$starveRead): void {
            $starveRead = (string) fread($Stream, 32);
            $StarveLoop->destroy();
         });
         $StarveLoop->trap(SIGUSR1, static function () use ($StarveLoop, &$starveSigs): void {
            $starveSigs++;
            if ($starveSigs < 50) {
               $StarveLoop->defer($StarveLoop->Clock->tick, static function (): void {
                  posix_kill(posix_getpid(), SIGUSR1);
               });
            }
            else {
               $StarveLoop->destroy();
            }
         });
         posix_kill(posix_getpid(), SIGUSR1);
         $StarveLoop->loop();
         fclose($StarveA);
         fclose($StarveB);

         $destroyOrigins = [];
         $prevReporters = Throwables::$reporters;
         Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$destroyOrigins): void {
            $destroyOrigins[] = $context['origin'] ?? '';
         };
         $LeakLoop = new Watcher();
         $LeakLoop->trap(SIGUSR1, static function (): void {});
         $FinallyFiber = new Fiber(static function (): void {
            try {
               Fiber::suspend('parked');
            }
            finally {
               throw new RuntimeException('finally-boom');
            }
         });
         $LeakLoop->schedule($FinallyFiber, $FinallyFiber->start());
         unset($FinallyFiber);
         try {
            $LeakLoop->destroy();
         }
         finally {
            Throwables::$reporters = $prevReporters;
         }
         $restoredAfterFinally = pcntl_signal_get_handler(SIGUSR1) === $previousUsr1;

         yield new Assertion(description: 'Pre-wait signals, SIGNAL_WAIT cap, signal-flood stream fairness and destroy() signal restoration all hold')
            ->expect([
               'raceCaught' => $raceCaught,
               'racePrompt' => $raceElapsedMs < 200.0,
               'capCaught' => $capCaught,
               'capBounded' => $capElapsedMs < 1_000.0,
               'starveRead' => $starveRead,
               'restoredAfterFinally' => $restoredAfterFinally,
               'destroyReported' => in_array('loop.destroy', $destroyOrigins, true),
            ], Op::Identical, [
               'raceCaught' => true,
               'racePrompt' => true,
               'capCaught' => true,
               'capBounded' => true,
               'starveRead' => 'ready',
               'restoredAfterFinally' => true,
               'destroyReported' => true,
            ])
            ->assert();

         // # Exception containment in signal handler + fork child destroy() hygiene
         $origins = [];
         $previousReporters = Throwables::$reporters;
         Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$origins): void {
            $origins[] = $context['origin'] ?? '';
         };

         try {
            $Parent = new Watcher();
            $secondRan = false;
            $Parent->trap(SIGUSR1, static function (): void {
               throw new RuntimeException('signal-boom');
            });
            $Parent->trap(SIGUSR2, static function () use ($Parent, &$secondRan): void {
               $secondRan = true;
               $Parent->destroy();
            });

            // Fork child while parent traps SIGUSR1/SIGUSR2: child destroys inherited loop and traps on a fresh one
            $forkChild = pcntl_fork();
            if ($forkChild === 0) {
               $Parent->destroy();
               $ChildLoop = new Watcher();
               $got = false;
               $ChildLoop->trap(SIGUSR1, static function () use ($ChildLoop, &$got): void {
                  $got = true;
                  $ChildLoop->destroy();
               });
               posix_kill(posix_getpid(), SIGUSR1);
               $ChildLoop->loop();
               exit($got ? 0 : 1);
            }

            $childExit = -1;
            if ($forkChild > 0) {
               pcntl_waitpid($forkChild, $childStatus);
               $childExit = pcntl_wifexited($childStatus) ? pcntl_wexitstatus($childStatus) : -1;
            }

            // Send both signals to parent: throwing SIGUSR1 must not prevent SIGUSR2 from running
            posix_kill(posix_getpid(), SIGUSR1);
            posix_kill(posix_getpid(), SIGUSR2);
            $Parent->loop();
         }
         finally {
            $Parent->destroy();
            Throwables::$reporters = $previousReporters;
         }

         yield new Assertion(description: 'A throwing signal handler is reported while remaining signals dispatch, and forked children release parent traps cleanly')
            ->expect([
               'childExit' => $childExit,
               'secondRan' => $secondRan,
               'reported' => in_array('loop.signal', $origins, true),
            ], Op::Identical, [
               'childExit' => 0,
               'secondRan' => true,
               'reported' => true,
            ])
            ->assert();
      }
      finally {
         $Watcher->destroy();
         $Other->destroy();
         pcntl_signal(SIGUSR1, $previousUsr1);
         pcntl_signal(SIGUSR2, $previousUsr2);
      }
   }),
);
