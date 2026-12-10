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
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Watcher: Fiber scheduling (tick, I/O Readiness, deadline expiry, DETACH, interrupt) and zero WPI dependency',
   test: new Assertions(Case: function (): Generator {
      $Watcher = new Watcher();

      // # Tick-based Fiber + DETACH
      $steps = [];
      $TickFiber = new Fiber(static function () use (&$steps): void {
         $steps[] = 1;
         Fiber::suspend('next');
         $steps[] = 2;
         Fiber::suspend(Scheduler::DETACH);
         $steps[] = 3; // must never run after DETACH
      });
      $first = $TickFiber->start();
      $scheduled = $Watcher->schedule($TickFiber, $first);

      // # I/O-bound Fibers: Readiness::write() + bare stream resource + Readiness::read()
      [$Near, $Far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($Near, false);
      stream_set_blocking($Far, false);

      $wroteIo = false;
      $WriteFiber = new Fiber(static function () use ($Far, &$wroteIo): void {
         Fiber::suspend(Readiness::write($Far));
         fwrite($Far, 'fiber-io');
         $wroteIo = true;
      });
      $Watcher->schedule($WriteFiber, $WriteFiber->start());

      $readResult = '';
      $IoFiber = new Fiber(static function () use ($Near, &$readResult): void {
         // Bare stream resource (defaults to SCHEDULE_READ)
         Fiber::suspend($Near);
         $readResult = (string) fread($Near, 32);
      });
      $Watcher->schedule($IoFiber, $IoFiber->start());

      // # Multi-Fiber per-stream deadlines (M1): 20 ms expiry must NOT wake 10 s sibling,
      //   and interrupting a timed Fiber must NOT leave a stale deadline for an untimed sibling
      [$IdleA, $IdleB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($IdleA, false);
      $shortExpired = false;
      $longPremature = false;
      $untimedPremature = false;
      $interruptedMessage = '';

      $ShortFiber = new Fiber(static function () use ($IdleA, $Watcher, &$shortExpired): void {
         Fiber::suspend(Readiness::read($IdleA, deadline: $Watcher->Clock->now + 0.02));
         $shortExpired = true;
      });
      $LongFiber = new Fiber(static function () use ($IdleA, $Watcher, &$longPremature): void {
         Fiber::suspend(Readiness::read($IdleA, deadline: $Watcher->Clock->now + 10.0));
         $longPremature = true;
      });
      $TimedInterruptFiber = new Fiber(static function () use ($IdleA, $Watcher, &$interruptedMessage): void {
         try {
            Fiber::suspend(Readiness::read($IdleA, deadline: $Watcher->Clock->now + 0.015));
         }
         catch (RuntimeException $Exception) {
            $interruptedMessage = $Exception->getMessage();
         }
      });
      $UntimedFiber = new Fiber(static function () use ($IdleA, &$untimedPremature): void {
         Fiber::suspend(Readiness::read($IdleA));
         $untimedPremature = true;
      });

      $Watcher->schedule($ShortFiber, $ShortFiber->start());
      $Watcher->schedule($LongFiber, $LongFiber->start());
      $Watcher->schedule($TimedInterruptFiber, $TimedInterruptFiber->start());
      $Watcher->schedule($UntimedFiber, $UntimedFiber->start());

      $Watcher->defer($Watcher->Clock->tick + 5_000_000, static function () use ($Watcher, $TimedInterruptFiber): void {
         $Watcher->interrupt($TimedInterruptFiber, new RuntimeException('cancelled'));
      });
      $Watcher->defer($Watcher->Clock->tick + 45_000_000, static function () use ($Watcher): void {
         $Watcher->destroy();
      });

      $Watcher->loop();

      // Refusals: unselectable stream, bare closed stream & already terminated Fiber
      $Memory = fopen('php://memory', 'r+');
      $BadFiber = new Fiber(static function () use ($Memory): void {
         Fiber::suspend($Memory);
      });
      $refusedIo = $Watcher->schedule($BadFiber, $BadFiber->start());

      $Closed = fopen('php://temp', 'r+');
      fclose($Closed);
      $ClosedFiber = new Fiber(static function () use ($Closed): void {
         Fiber::suspend($Closed);
      });
      $refusedClosed = $Watcher->schedule($ClosedFiber, $ClosedFiber->start());

      $refusedTerminated = $Watcher->schedule($IoFiber, null);
      $refusedInterrupt = $Watcher->interrupt($IoFiber, new RuntimeException('late'));

      fclose($Memory);
      fclose($Near);
      fclose($Far);
      fclose($IdleA);
      fclose($IdleB);

      // # Containment & recovery (M4): uncaught Fiber throw, refused re-schedule, closed-stream prune
      $reported = [];
      $prevReporters = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$reported): void {
         $reported[] = $context['origin'] ?? '';
      };

      $siblingRan = false;
      $caughtRefusal = false;
      $prunedWoke = false;
      try {
         $Contain = new Watcher();
         $ThrowingFiber = new Fiber(static function (): void {
            Fiber::suspend('go');
            throw new RuntimeException('fiber-crash');
         });
         $SiblingFiber = new Fiber(static function () use (&$siblingRan): void {
            Fiber::suspend('go');
            $siblingRan = true;
         });
         $BadReschedMemory = fopen('php://memory', 'r+');
         $ReschedFiber = new Fiber(static function () use ($BadReschedMemory, &$caughtRefusal): void {
            Fiber::suspend('step');
            try {
               Fiber::suspend($BadReschedMemory);
            }
            catch (RuntimeException) {
               $caughtRefusal = true;
            }
         });
         [$PruneA, $PruneB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($PruneA, false);
         $PruneFiber = new Fiber(static function () use ($PruneA, &$prunedWoke): void {
            Fiber::suspend(Readiness::read($PruneA));
            $prunedWoke = true;
         });

         $Contain->schedule($ThrowingFiber, $ThrowingFiber->start());
         $Contain->schedule($SiblingFiber, $SiblingFiber->start());
         $Contain->schedule($ReschedFiber, $ReschedFiber->start());
         $Contain->schedule($PruneFiber, $PruneFiber->start());

         // Close $PruneA externally so Selector::wait() prunes it and wakes $PruneFiber
         $Contain->defer($Contain->Clock->tick + 5_000_000, static function () use ($PruneA, $PruneB): void {
            fclose($PruneA);
            fclose($PruneB);
         });

         $Contain->loop();
         fclose($BadReschedMemory);
      }
      finally {
         Throwables::$reporters = $prevReporters;
      }

      // # Pausing Watcher ($loop = false) mid-batch preserves remaining Fibers across step/dispatch/expire (R2-M6)
      $PauseLoop = new Watcher();
      $stepOrder = [];
      $StepA = new Fiber(static function () use ($PauseLoop, &$stepOrder): void {
         Fiber::suspend('t');
         $stepOrder[] = 'A';
         $PauseLoop->loop = false;
      });
      $StepB = new Fiber(static function () use (&$stepOrder): void {
         Fiber::suspend('t');
         $stepOrder[] = 'B';
      });
      $PauseLoop->schedule($StepA, $StepA->start());
      $PauseLoop->schedule($StepB, $StepB->start());
      $PauseLoop->loop();
      $stepBeforeResume = $stepOrder;
      $PauseLoop->loop = true;
      $PauseLoop->loop();

      [$DispA, $DispB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($DispA, false);
      fwrite($DispB, 'x');
      $dispOrder = [];
      $DispF1 = new Fiber(static function () use ($DispA, $PauseLoop, &$dispOrder): void {
         Fiber::suspend(Readiness::read($DispA));
         $dispOrder[] = 'D1';
         $PauseLoop->loop = false;
      });
      $DispF2 = new Fiber(static function () use ($DispA, &$dispOrder): void {
         Fiber::suspend(Readiness::read($DispA));
         $dispOrder[] = 'D2';
      });
      $PauseLoop->schedule($DispF1, $DispF1->start());
      $PauseLoop->schedule($DispF2, $DispF2->start());
      $PauseLoop->loop();
      $dispBeforeResume = $dispOrder;
      $PauseLoop->loop = true;
      $PauseLoop->loop();
      fclose($DispA);
      fclose($DispB);

      // Write dispatch pause-preservation (R3-L7)
      [$WDispA, $WDispB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($WDispA, false);
      $wDispOrder = [];
      $WDispF1 = new Fiber(static function () use ($WDispA, $PauseLoop, &$wDispOrder): void {
         Fiber::suspend(Readiness::write($WDispA));
         $wDispOrder[] = 'W1';
         $PauseLoop->loop = false;
      });
      $WDispF2 = new Fiber(static function () use ($WDispA, &$wDispOrder): void {
         Fiber::suspend(Readiness::write($WDispA));
         $wDispOrder[] = 'W2';
      });
      $PauseLoop->schedule($WDispF1, $WDispF1->start());
      $PauseLoop->schedule($WDispF2, $WDispF2->start());
      $PauseLoop->loop();
      $wDispBeforeResume = $wDispOrder;
      $PauseLoop->loop = true;
      $PauseLoop->loop();
      fclose($WDispA);
      fclose($WDispB);

      [$ExpA, $ExpB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($ExpA, false);
      $expOrder = [];
      $past = $PauseLoop->Clock->now - 0.01;
      $ExpF1 = new Fiber(static function () use ($ExpA, $past, $PauseLoop, &$expOrder): void {
         Fiber::suspend(Readiness::read($ExpA, deadline: $past));
         $expOrder[] = 'E1';
         $PauseLoop->loop = false;
      });
      $ExpF2 = new Fiber(static function () use ($ExpA, $past, &$expOrder): void {
         Fiber::suspend(Readiness::read($ExpA, deadline: $past));
         $expOrder[] = 'E2';
      });
      $PauseLoop->schedule($ExpF1, $ExpF1->start());
      $PauseLoop->schedule($ExpF2, $ExpF2->start());
      $PauseLoop->loop();
      $expBeforeResume = $expOrder;
      $PauseLoop->loop = true;
      $PauseLoop->loop();
      fclose($ExpA);
      fclose($ExpB);

      // # Park-generation guard (R3-M3 / R4-M3): sibling interrupt() + re-park in
      //   expire(), read-dispatch(), write-dispatch() and step() must never lose its
      //   new seat/deadline or resume twice in the same batch (no wall-clock race)
      [$SeqA, $SeqB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($SeqA, false);
      stream_set_blocking($SeqB, false);
      $SeqLoop = new Watcher();
      $seqExpEvents = [];
      $seqPast = $SeqLoop->Clock->now - 0.01;
      $SeqExpF2 = new Fiber(static function () use ($SeqA, $SeqLoop, $seqPast, &$seqExpEvents): void {
         try {
            Fiber::suspend(Readiness::read($SeqA, deadline: $seqPast));
            $seqExpEvents[] = 'normal';
         }
         catch (RuntimeException) {
            $seqExpEvents[] = 'rearmed';
            Fiber::suspend(Readiness::read($SeqA, deadline: $SeqLoop->Clock->now + 60.0));
            $seqExpEvents[] = 'premature';
         }
      });
      $SeqExpF1 = new Fiber(static function () use ($SeqA, $SeqLoop, $seqPast, $SeqExpF2): void {
         Fiber::suspend(Readiness::read($SeqA, deadline: $seqPast));
         $SeqLoop->interrupt($SeqExpF2, new RuntimeException('rearm'));
         $SeqLoop->defer($SeqLoop->Clock->tick, static function () use ($SeqLoop): void {
            $SeqLoop->destroy();
         });
      });
      $SeqLoop->schedule($SeqExpF1, $SeqExpF1->start());
      $SeqLoop->schedule($SeqExpF2, $SeqExpF2->start());
      $SeqLoop->loop();

      // read-dispatch() + interrupt() + re-park on drained socket
      $SeqDispLoop = new Watcher();
      fwrite($SeqB, 'byte');
      $seqDispEvents = [];
      $SeqDispF2 = new Fiber(static function () use ($SeqA, &$seqDispEvents): void {
         try {
            Fiber::suspend(Readiness::read($SeqA));
            $seqDispEvents[] = 'normal';
         }
         catch (RuntimeException) {
            $seqDispEvents[] = 'reparked';
            Fiber::suspend(Readiness::read($SeqA));
            $seqDispEvents[] = 'spurious';
         }
      });
      $SeqDispF1 = new Fiber(static function () use ($SeqA, $SeqDispLoop, $SeqDispF2): void {
         Fiber::suspend(Readiness::read($SeqA));
         fread($SeqA, 16);
         $SeqDispLoop->interrupt($SeqDispF2, new RuntimeException('drained'));
         $SeqDispLoop->defer($SeqDispLoop->Clock->tick, static function () use ($SeqDispLoop): void {
            $SeqDispLoop->destroy();
         });
      });
      $SeqDispLoop->schedule($SeqDispF1, $SeqDispF1->start());
      $SeqDispLoop->schedule($SeqDispF2, $SeqDispF2->start());
      $SeqDispLoop->loop();

      // write-dispatch() + interrupt() + re-park on same writable socket
      $SeqWriteLoop = new Watcher();
      $seqWriteEvents = [];
      $SeqWriteF2 = new Fiber(static function () use ($SeqA, &$seqWriteEvents): void {
         try {
            Fiber::suspend(Readiness::write($SeqA));
            $seqWriteEvents[] = 'normal';
         }
         catch (RuntimeException) {
            $seqWriteEvents[] = 'reparked';
            Fiber::suspend(Readiness::write($SeqA));
            $seqWriteEvents[] = 'spurious';
         }
      });
      $SeqWriteF1 = new Fiber(static function () use ($SeqA, $SeqWriteLoop, $SeqWriteF2): void {
         Fiber::suspend(Readiness::write($SeqA));
         $SeqWriteLoop->interrupt($SeqWriteF2, new RuntimeException('write-rearm'));
         $SeqWriteLoop->defer($SeqWriteLoop->Clock->tick, static function () use ($SeqWriteLoop): void {
            $SeqWriteLoop->destroy();
         });
      });
      $SeqWriteLoop->schedule($SeqWriteF1, $SeqWriteF1->start());
      $SeqWriteLoop->schedule($SeqWriteF2, $SeqWriteF2->start());
      $SeqWriteLoop->loop();

      // step() + interrupt() + re-park on tick queue
      $SeqStepLoop = new Watcher();
      $seqStepEvents = [];
      $SeqStepF2 = new Fiber(static function () use (&$seqStepEvents): void {
         try {
            Fiber::suspend('tick');
            $seqStepEvents[] = 'normal';
         }
         catch (RuntimeException) {
            $seqStepEvents[] = 'reparked';
            Fiber::suspend('tick');
            $seqStepEvents[] = 'spurious';
         }
      });
      $SeqStepF1 = new Fiber(static function () use ($SeqStepLoop, $SeqStepF2): void {
         Fiber::suspend('tick');
         $SeqStepLoop->interrupt($SeqStepF2, new RuntimeException('step-rearm'));
         $SeqStepLoop->defer($SeqStepLoop->Clock->tick, static function () use ($SeqStepLoop): void {
            $SeqStepLoop->destroy();
         });
      });
      $SeqStepLoop->schedule($SeqStepF1, $SeqStepF1->start());
      $SeqStepLoop->schedule($SeqStepF2, $SeqStepF2->start());
      $SeqStepLoop->loop();
      fclose($SeqA);
      fclose($SeqB);

      // # Single-seat + suspended-only schedule() invariant (R4-H1)
      [$Rs1A, $Rs1B] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      [$Rs2A, $Rs2B] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($Rs1A, false);
      stream_set_blocking($Rs2A, false);

      // 1) Stream -> stream re-schedule must withdraw seat 1 (zero busy-loop)
      $ReschedClock = new class extends Clock {
         // * Data
         public null|Closure $OnLimit = null;

         // * Metadata
         public int $ticks = 0;
         public int $tick {
            get {
               $this->ticks++;
               if ($this->ticks > 100 && $this->OnLimit !== null) {
                  ($this->OnLimit)();
               }

               return (int) hrtime(true);
            }
         }
      };
      $ReschedLoop = new Watcher($ReschedClock);
      $ReschedClock->OnLimit = static function () use ($ReschedLoop): void {
         $ReschedLoop->destroy();
      };
      $reschedRuns = 0;
      $ReschedF = new Fiber(static function () use ($Rs1A, &$reschedRuns): void {
         Fiber::suspend(Readiness::write($Rs1A));
         $reschedRuns++;
      });
      $ReschedLoop->schedule($ReschedF, $ReschedF->start());
      $ReschedLoop->schedule($ReschedF, Readiness::write($Rs2A));
      $ReschedLoop->loop();
      $reschedStreamOk = $reschedRuns === 1 && $ReschedClock->ticks < 50;

      // 2) Tick -> expired I/O re-schedule must withdraw tick seat (zero busy-loop)
      $TickIoClock = new class extends Clock {
         // * Data
         public null|Closure $OnLimit = null;

         // * Metadata
         public int $ticks = 0;
         public int $tick {
            get {
               $this->ticks++;
               if ($this->ticks > 100 && $this->OnLimit !== null) {
                  ($this->OnLimit)();
               }

               return (int) hrtime(true);
            }
         }
      };
      $TickIoLoop = new Watcher($TickIoClock);
      $TickIoClock->OnLimit = static function () use ($TickIoLoop): void {
         $TickIoLoop->destroy();
      };
      $tickIoRuns = 0;
      $TickIoF = new Fiber(static function () use (&$tickIoRuns): void {
         Fiber::suspend('tick');
         $tickIoRuns++;
      });
      $TickIoLoop->schedule($TickIoF, $TickIoF->start());
      $TickIoLoop->schedule($TickIoF, Readiness::read($Rs1A, deadline: $TickIoLoop->Clock->now - 0.01));
      $TickIoLoop->loop();
      $reschedTickIoOk = $tickIoRuns === 1 && $TickIoClock->ticks < 50;

      // 3) Parked -> refused stream withdraws old seat before delivering refusal
      $RefuseClock = new class extends Clock {
         // * Data
         public null|Closure $OnLimit = null;

         // * Metadata
         public int $ticks = 0;
         public int $tick {
            get {
               $this->ticks++;
               if ($this->ticks > 100 && $this->OnLimit !== null) {
                  ($this->OnLimit)();
               }

               return (int) hrtime(true);
            }
         }
      };
      $RefuseLoop = new Watcher($RefuseClock);
      $RefuseClock->OnLimit = static function () use ($RefuseLoop): void {
         $RefuseLoop->destroy();
      };
      $refuseMem = fopen('php://memory', 'r+');
      $refuseSteps = [];
      $RefuseF = new Fiber(static function () use ($Rs1A, $Rs2A, &$refuseSteps): void {
         try {
            // ! Immediately-ready Seat 1: any leaked seat trips OnLimit fast instead of hanging
            Fiber::suspend(Readiness::write($Rs1A));
            $refuseSteps[] = 'wrong-seat';
         }
         catch (RuntimeException) {
            $refuseSteps[] = 'refused';
            Fiber::suspend(Readiness::write($Rs2A));
            $refuseSteps[] = 'resumed-seat2';
         }
      });
      $RefuseLoop->schedule($RefuseF, $RefuseF->start());
      $refuseRet = $RefuseLoop->schedule($RefuseF, $refuseMem);
      $RefuseLoop->loop();
      fclose($refuseMem);
      $reschedRefuseOk = $refuseRet === true
         && $refuseSteps === ['refused', 'resumed-seat2']
         && $RefuseClock->ticks < 50;

      // 4) Parked -> DETACH / terminated / unstarted / running schedule() + interrupt() stale withdrawal
      $DetachLoop = new Watcher();
      $detachRan = false;
      $DetachF = new Fiber(static function () use ($Rs1A, &$detachRan): void {
         Fiber::suspend(Readiness::write($Rs1A));
         $detachRan = true;
      });
      $DetachLoop->schedule($DetachF, $DetachF->start());
      $detachRet = $DetachLoop->schedule($DetachF, Scheduler::DETACH);
      $UnstartedF = new Fiber(static function (): void {});
      $unstartedRet = $DetachLoop->schedule($UnstartedF, 'tick');
      $selfScheduleRet = null;
      $RunningF = new Fiber(static function () use ($DetachLoop, $Rs1A, &$selfScheduleRet): void {
         $Current = Fiber::getCurrent();
         if ($Current !== null) {
            $selfScheduleRet = $DetachLoop->schedule($Current, Readiness::write($Rs1A));
         }
      });
      $RunningF->start();
      // Externally terminated parked Fiber: both schedule() and interrupt() withdraw stale seats
      $ExtTermF1 = new Fiber(static function () use ($Rs1A): void {
         Fiber::suspend(Readiness::read($Rs1A));
      });
      $DetachLoop->schedule($ExtTermF1, $ExtTermF1->start());
      $ExtTermF1->resume();
      $extSchedRet = $DetachLoop->schedule($ExtTermF1, 'tick');
      $ExtTermF2 = new Fiber(static function () use ($Rs2A): void {
         Fiber::suspend(Readiness::read($Rs2A));
      });
      $DetachLoop->schedule($ExtTermF2, $ExtTermF2->start());
      $ExtTermF2->resume();
      $extIntRet = $DetachLoop->interrupt($ExtTermF2, new RuntimeException('late'));
      // loop() exits immediately only if all stale read seats were withdrawn
      $DetachLoop->loop();
      $reschedGuardOk = $detachRet === false
         && $detachRan === false
         && $unstartedRet === false
         && $selfScheduleRet === false
         && $extSchedRet === false
         && $extIntRet === false;

      // 5) R5-M1: Fiber calling destroy() then suspending must NOT re-seat onto destroyed loop
      $DestroySeatLoop = new Watcher();
      $destroyResurrected = false;
      $DestroySeatF = new Fiber(static function () use ($DestroySeatLoop, $Rs1A, &$destroyResurrected): void {
         Fiber::suspend('tick');
         $DestroySeatLoop->destroy();
         Fiber::suspend(Readiness::write($Rs1A));
         $destroyResurrected = true;
      });
      $DestroySeatLoop->schedule($DestroySeatF, $DestroySeatF->start());
      $DestroySeatLoop->loop();
      $DestroySeatLoop->loop = true;
      $DestroySeatLoop->loop();
      $destroyNoReseat = $destroyResurrected === false;

      // 6) R5-L4: uncaught mid-loop selector refusal MUST report through Throwables
      $midRefusalReported = false;
      $prevReporters3 = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$midRefusalReported): void {
         if (($context['origin'] ?? '') === 'loop.fiber' && str_contains($Throwable->getMessage(), 'selector admission')) {
            $midRefusalReported = true;
         }
      };
      $midMem = fopen('php://memory', 'r+');
      try {
         $MidLoop = new Watcher();
         $MidF = new Fiber(static function () use ($midMem): void {
            Fiber::suspend('tick');
            Fiber::suspend($midMem);
         });
         $MidLoop->schedule($MidF, $MidF->start());
         $MidLoop->loop();
      }
      finally {
         fclose($midMem);
         Throwables::$reporters = $prevReporters3;
      }

      fclose($Rs1A);
      fclose($Rs1B);
      fclose($Rs2A);
      fclose($Rs2B);

      // Secondary uncaught exception inside selector-refusal catch MUST be reported (R3-L7)
      $secondaryReported = false;
      $prevReporters2 = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable) use (&$secondaryReported): void {
         if ($Throwable->getMessage() === 'secondary-boom') {
            $secondaryReported = true;
         }
      };
      $BadMem2 = fopen('php://memory', 'r+');
      try {
         $SecLoop = new Watcher();
         $SecFiber = new Fiber(static function () use ($BadMem2): void {
            try {
               Fiber::suspend($BadMem2);
            }
            catch (RuntimeException) {
               throw new LogicException('secondary-boom');
            }
         });
         $SecLoop->schedule($SecFiber, $SecFiber->start());
      }
      finally {
         fclose($BadMem2);
         Throwables::$reporters = $prevReporters2;
      }

      // # Layer invariant: Watcher introduces zero ACI -> WPI dependency
      $source = (string) file_get_contents(BOOTGLY_ROOT_DIR . 'Bootgly/ACI/Events/Watcher.php');

      yield new Assertion(description: 'Watcher schedules tick/I/O/timed Fibers with per-Fiber deadlines, park-generation safety, containment, pause preservation and zero WPI dependency')
         ->expect([
            'scheduler' => $Watcher instanceof Scheduler,
            'scheduled' => $scheduled,
            'steps' => $steps,
            'wroteIo' => $wroteIo,
            'readResult' => $readResult,
            'shortExpired' => $shortExpired,
            'longPremature' => $longPremature,
            'untimedPremature' => $untimedPremature,
            'interruptedMessage' => $interruptedMessage,
            'refusedIo' => $refusedIo,
            'refusedClosed' => $refusedClosed,
            'refusedTerminated' => $refusedTerminated,
            'refusedInterrupt' => $refusedInterrupt,
            'siblingRan' => $siblingRan,
            'fiberReported' => in_array('loop.fiber', $reported, true),
            'caughtRefusal' => $caughtRefusal,
            'prunedWoke' => $prunedWoke,
            'stepBeforeResume' => $stepBeforeResume,
            'stepAfterResume' => $stepOrder,
            'dispBeforeResume' => $dispBeforeResume,
            'dispAfterResume' => $dispOrder,
            'wDispBeforeResume' => $wDispBeforeResume,
            'wDispAfterResume' => $wDispOrder,
            'expBeforeResume' => $expBeforeResume,
            'expAfterResume' => $expOrder,
            'seqExpEvents' => $seqExpEvents,
            'seqDispEvents' => $seqDispEvents,
            'seqWriteEvents' => $seqWriteEvents,
            'seqStepEvents' => $seqStepEvents,
            'reschedStreamOk' => $reschedStreamOk,
            'reschedTickIoOk' => $reschedTickIoOk,
            'reschedRefuseOk' => $reschedRefuseOk,
            'reschedGuardOk' => $reschedGuardOk,
            'destroyNoReseat' => $destroyNoReseat,
            'midRefusalReported' => $midRefusalReported,
            'secondaryReported' => $secondaryReported,
            'noWpiImport' => str_contains($source, 'Bootgly\\WPI') === false,
         ], Op::Identical, [
            'scheduler' => true,
            'scheduled' => true,
            'steps' => [1, 2],
            'wroteIo' => true,
            'readResult' => 'fiber-io',
            'shortExpired' => true,
            'longPremature' => false,
            'untimedPremature' => false,
            'interruptedMessage' => 'cancelled',
            'refusedIo' => false,
            'refusedClosed' => false,
            'refusedTerminated' => false,
            'refusedInterrupt' => false,
            'siblingRan' => true,
            'fiberReported' => true,
            'caughtRefusal' => true,
            'prunedWoke' => true,
            'stepBeforeResume' => ['A'],
            'stepAfterResume' => ['A', 'B'],
            'dispBeforeResume' => ['D1'],
            'dispAfterResume' => ['D1', 'D2'],
            'wDispBeforeResume' => ['W1'],
            'wDispAfterResume' => ['W1', 'W2'],
            'expBeforeResume' => ['E1'],
            'expAfterResume' => ['E1', 'E2'],
            'seqExpEvents' => ['rearmed'],
            'seqDispEvents' => ['reparked'],
            'seqWriteEvents' => ['reparked'],
            'seqStepEvents' => ['reparked'],
            'reschedStreamOk' => true,
            'reschedTickIoOk' => true,
            'reschedRefuseOk' => true,
            'reschedGuardOk' => true,
            'destroyNoReseat' => true,
            'midRefusalReported' => true,
            'secondaryReported' => true,
            'noWpiImport' => true,
         ])
         ->assert();
   }),
);
