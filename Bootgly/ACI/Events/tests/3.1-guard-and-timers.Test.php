<?php

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Guard;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'ACI\Events\Guard and Timers isolate destructors, mask signals cleanly, and schedule wall, monotonic and recurring callbacks',
   test: function () {
      // # 1. Guard::mask() / sync() fast-path when async signals are disabled
      $prevAsync = pcntl_async_signals(false);
      $guardCalls = 0;
      $OnGuard = static function () use (&$guardCalls): void {
         $guardCalls++;
      };
      try {
         $async = true;
         Guard::mask($async);
         Guard::sync($async, true, $OnGuard);
         yield assert(
            assertion: $async === false && $guardCalls === 1 && pcntl_async_signals() === false,
            description: 'Guard::mask() fast-bypasses when async signals are off and sync() invokes onGuard once'
         );

         // # 2. Guard::mask() / sync() restores async signals when enabled, pushes 0 GC roots, and never runs masked GC (R32-H5, R33-H5, R33-L4)
         pcntl_async_signals(true);
         $guardCalls = 0;
         $async2 = false;
         gc_collect_cycles();
         $rootsBefore = gc_status()['roots'];
         Guard::mask($async2);
         $rootsAfter = gc_status()['roots'];
         $during = pcntl_async_signals();
         Guard::sync($async2, false, $OnGuard);
         $after = pcntl_async_signals();
         $maskArity = (new ReflectionMethod(Guard::class, 'mask'))->getNumberOfParameters();
         // R33-H5: Guard::sync() pre-unmask $OnGuard() runs under gc_disable() & inside try/finally so async signals cannot stay stuck false
         $syncMaskedGc = false;
         $syncThrowCaught = false;
         $asyncAfterSyncThrow = false;
         $GuardObj = new stdClass;
         $GuardObjClosure = static function () use ($GuardObj): void { $_ = $GuardObj; };
         gc_collect_cycles();
         $ASync = new class($syncMaskedGc) {
            public mixed $other = null;
            private bool $maskedGc;
            public function __construct (bool &$maskedGc) { $this->maskedGc = &$maskedGc; }
            public function __destruct ()
            {
               if (pcntl_async_signals() === false) {
                  $this->maskedGc = true;
               }
            }
         };
         $BSync = new stdClass; $ASync->other = $BSync; $BSync->other = $ASync; unset($ASync, $BSync);
         $tSync = gc_status()['threshold'];
         while (gc_status()['roots'] < $tSync - 1) { $O = new stdClass; $O->self = $O; $O = null; }
         $async3 = false;
         Guard::mask($async3);
         Guard::sync($async3, false, $GuardObjClosure);
         $asyncAfterSyncGc = pcntl_async_signals();
         $async4 = false;
         Guard::mask($async4);
         try {
            Guard::sync($async4, false, static function (): void { throw new RuntimeException('SYNC_GUARD_BOOM'); });
         }
         catch (RuntimeException $E) {
            $syncThrowCaught = $E->getMessage() === 'SYNC_GUARD_BOOM';
         }
         $asyncAfterSyncThrow = pcntl_async_signals();
         pcntl_async_signals(false);
         yield assert(
            assertion: $async2 === true && $during === false && $after === true && $guardCalls === 2
               && $rootsAfter === $rootsBefore && $maskArity === 1
               && $syncMaskedGc === false && $asyncAfterSyncGc === true
               && $syncThrowCaught === true && $asyncAfterSyncThrow === true,
            description: 'Guard::mask()/sync() disables async signals, pushes 0 GC roots, avoids masked GC in sync(), and restores async on throw'
         );

         // # 3. Guard::drain() isolates throwing destructors and invokes onGuard between items
         $Items = [];
         $dropped = [];
         $guardCalls = 0;
         for ($i = 1; $i <= 3; $i++) {
            $Items[$i] = new class($i, $dropped) {
               // * Metadata
               private int $id;
               /** @var array<int,int> */
               private array $dropped;

               /** @param array<int,int> $dropped */
               public function __construct (int $id, array &$dropped)
               {
                  $this->id = $id;
                  $this->dropped = &$dropped;
               }
               public function __destruct ()
               {
                  $this->dropped[] = $this->id;
                  throw new RuntimeException("dtor-{$this->id}");
               }
            };
         }
         $First = null;
         Guard::drain($Items, $First, $OnGuard);
         yield assert(
            assertion: $Items === []
               && count($dropped) === 3
               && $First instanceof RuntimeException
               && $First->getMessage() === 'dtor-3'
               && $guardCalls >= 6,
            description: 'Guard::drain() tears down every entry despite throwing destructors and captures the first exception'
         );

         // # 4. Timers: defer (wall + monotonic), repeat, cancel, pending count, clear
         $Timers = new Timers;
         yield assert(
            assertion: $Timers->pending === 0 && $Timers->tick() === null,
            description: 'Empty Timers has pending === 0 and returns null from tick()'
         );

         $ran = [];
         $w1 = $Timers->defer(microtime(true) - 1.0, static function () use (&$ran): void {
            $ran[] = 'wall';
         });
         $m1 = $Timers->defer((int) hrtime(true) - 1_000, static function () use (&$ran): void {
            $ran[] = 'mono';
         });
         $m2 = $Timers->defer((int) hrtime(true) + 60_000_000_000, static function () use (&$ran): void {
            $ran[] = 'cancelled';
         });
         $r1 = $Timers->repeat(0.005, static function (int $due) use (&$ran): void {
            $ran[] = "rep:{$due}";
         });

         yield assert(
            assertion: $Timers->pending === 4 && [$m1, $m2, $r1] === [$w1 + 1, $w1 + 2, $w1 + 3],
            description: 'Timers tracks pending count and shares monotonic ID space across defer() and repeat()'
         );

         $cancelled = $Timers->cancel($m2);
         $cancelledAgain = $Timers->cancel($m2);
         $wait = $Timers->tick();
         yield assert(
            assertion: $cancelled === true
               && $cancelledAgain === false
               && $ran === ['wall', 'mono']
               && $Timers->pending === 1
               && $wait !== null
               && $wait > 0.0
               && $wait <= 0.02,
            description: 'Timers fires due wall and monotonic callbacks, skips cancelled ones, and bounds wait by repeater'
         );

         // # 5. Repeater fires on fixed grid and isolates throwing callback via Throwables::notify()
         $Reporters = Throwables::$reporters;
         $reported = [];
         Throwables::$reporters = [
            static function (Throwable $T, array $context) use (&$reported): void {
               $reported[] = [$T->getMessage(), $context['origin'] ?? null];
            },
         ];
         try {
            $Timers->repeat(0.001, static function (): void {
               throw new RuntimeException('boom-repeater');
            });
            usleep(6_000);
            $Timers->tick();
         }
         finally {
            Throwables::$reporters = $Reporters;
         }

         yield assert(
            assertion: $reported === [['boom-repeater', 'loop.repeat']] && count($ran) === 3,
            description: 'Timers reports throwing repeaters through Throwables::notify() and keeps running sibling repeaters'
         );

         $First = null;
         $Timers->clear($First);
         yield assert(
            assertion: $Timers->pending === 0 && $First === null && $Timers->tick() === null,
            description: 'Timers::clear() empties all schedules cleanly'
         );

         // # 6. Guard::discard() depth-3 nested exception destructors invoke OnGuard on every step
         $guardCalls = 0;
         $depths = [];
         $makeChain = null;
         $makeChain = static function (int $depth) use (&$makeChain, &$depths): Throwable {
            return new class($depth, $makeChain, $depths) extends RuntimeException {
               // * Metadata
               private int $depth;
               /** @var Closure(int):Throwable */
               private Closure $Make;
               /** @var array<int,int> */
               private array $depths;
               /**
                * @param Closure(int):Throwable $Make
                * @param array<int,int> $depths
                */
               public function __construct (int $depth, Closure $Make, array &$depths)
               {
                  parent::__construct("chain-{$depth}");
                  $this->depth = $depth;
                  $this->Make = $Make;
                  $this->depths = &$depths;
               }
               public function __destruct ()
               {
                  $this->depths[] = $this->depth;
                  if ($this->depth > 1) {
                     throw ($this->Make)($this->depth - 1);
                  }
               }
            };
         };
         $Chain = $makeChain(3);
         Guard::discard($Chain, $OnGuard);
         yield assert(
            assertion: $Chain === null && $depths === [3, 2, 1] && $guardCalls >= 4,
            description: 'Guard::discard() iteratively drops depth-3 throwing exceptions and invokes OnGuard between steps — observed: '
               . json_encode([$depths, $guardCalls])
         );

         // # 7. Guard::sync(dispatch: true) still runs OnGuard when a dispatched signal handler throws
         $prevUsr1 = pcntl_signal_get_handler(SIGUSR1);
         $guardCalls = 0;
         $syncThrew = null;
         try {
            pcntl_async_signals(false);
            pcntl_signal(SIGUSR1, static function (): void {
               throw new RuntimeException('sig-sync-boom');
            }, false);
            posix_kill(getmypid(), SIGUSR1);
            try {
               Guard::sync(true, true, $OnGuard);
            }
            catch (RuntimeException $E) {
               $syncThrew = $E->getMessage();
            }
            $asyncAfterThrow = pcntl_async_signals();
         }
         finally {
            pcntl_async_signals(false);
            pcntl_signal(SIGUSR1, $prevUsr1, false);
            pcntl_signal_dispatch();
         }
         yield assert(
            assertion: $syncThrew === 'sig-sync-boom' && $asyncAfterThrow === true && $guardCalls === 2,
            description: 'Guard::sync(dispatch: true) invokes OnGuard in finally even when a dispatched signal handler throws — observed: '
               . json_encode([$syncThrew, $asyncAfterThrow, $guardCalls])
         );

         // # 8. Timers::defer(NAN) throws InvalidArgumentException; throwing destructors in fire()/pulse() stay contained; bound() works
         $nanRejected = false;
         try {
            $Timers->defer(NAN, static function (): void {});
         }
         catch (InvalidArgumentException) {
            $nanRejected = true;
         }

         $Reporters = Throwables::$reporters;
         $dtorReports = [];
         Throwables::$reporters = [
            static function (Throwable $T, array $context) use (&$dtorReports): void {
               $dtorReports[] = [$T->getMessage(), $context['origin'] ?? null];
            },
         ];
         $dtorSurvived = false;
         try {
            $Bomb1 = new class {
               public function __destruct ()
               {
                  throw new RuntimeException('fire-dtor-boom');
               }
            };
            $Timers->defer(microtime(true) - 1.0, static function () use ($Bomb1): void {
               $_ = $Bomb1;
            });
            unset($Bomb1);

            $Bomb2 = new class {
               public function __destruct ()
               {
                  throw new RuntimeException('pulse-dtor-boom');
               }
            };
            $rid = 0;
            $rid = $Timers->repeat(0.001, static function () use ($Timers, &$rid, $Bomb2): void {
               $_ = $Bomb2;
               $Timers->cancel($rid);
            });
            unset($Bomb2);

            usleep(4_000);
            $Timers->tick();
            $dtorSurvived = true;
         }
         finally {
            Throwables::$reporters = $Reporters;
         }

         $emptyBound = $Timers->bound();
         $nearId = $Timers->defer(microtime(true) + 0.05, static function (): void {});
         $nearBound = $Timers->bound();
         $dueId = $Timers->defer(microtime(true) - 1.0, static function (): void {});
         $dueBound = $Timers->bound();
         $Timers->cancel($nearId);
         $Timers->cancel($dueId);

         yield assert(
            assertion: $nanRejected === true
               && $dtorSurvived === true
               && $dtorReports === [['pulse-dtor-boom', 'loop.repeat']]
               && $emptyBound === null
               && $nearBound !== null && $nearBound > 0.0 && $nearBound <= 0.1
               && $dueBound === 0.0,
            description: 'Timers rejects NAN deadlines, isolates fire()/pulse() throwing destructors, and computes bound() accurately — observed: '
               . json_encode([$nanRejected, $dtorSurvived, $dtorReports, $emptyBound, $nearBound, $dueBound])
         );

         // # 9. Timers::cancel() re-checks entry existence after $OnGuard() re-entrancy (no Undefined array key / negative $pending)
         $TRe = new Timers;
         $reId = $TRe->defer(microtime(true) + 60.0, static function (): void {});
         $reMonoId = $TRe->defer((int) hrtime(true) + 60_000_000_000, static function (): void {});
         $reRepId = $TRe->repeat(60.0, static function (): void {});
         $reThrown = null;
         try {
            $re1 = $TRe->cancel($reId, static function () use ($TRe, $reId): void {
               $TRe->cancel($reId);
            });
            $re2 = $TRe->cancel($reMonoId, static function () use ($TRe, $reMonoId): void {
               $TRe->cancel($reMonoId);
            });
            $re3 = $TRe->cancel($reRepId, static function () use ($TRe, $reRepId): void {
               $TRe->cancel($reRepId);
            });
         }
         catch (Throwable $T) {
            $reThrown = $T->getMessage();
            $re1 = $re2 = $re3 = true;
         }
         $pendingAfterRe = $TRe->pending;
         $firedAfterRe = false;
         $TRe->defer(microtime(true) - 1.0, static function () use (&$firedAfterRe): void {
            $firedAfterRe = true;
         });
         $TRe->tick();

         yield assert(
            assertion: $reThrown === null
               && $re1 === false
               && $re2 === false
               && $re3 === false
               && $pendingAfterRe === 0
               && $firedAfterRe === true,
            description: 'Timers::cancel() handles re-entrant cancellation inside $OnGuard without Undefined array key or negative $pending — observed: '
               . json_encode([$reThrown, $re1, $re2, $re3, $pendingAfterRe, $firedAfterRe])
         );

         // # 10. Timers::cancel() (wall, monotonic, repeater) and fire() suppress cyclic GC across pending-- / unset() (R23-M1, R24-M5)
         $TGc = new Timers;
         $armTimerGc = static function (Timers $T, bool &$flag): void {
            $flag = false;
            gc_collect_cycles();
            $A = new class($T, $flag) {
               public mixed $other = null;
               private Timers $Timers;
               private bool $flag;
               public function __construct (Timers $Timers, bool &$flag) { $this->Timers = $Timers; $this->flag = &$flag; }
               public function __destruct ()
               {
                  if ($this->Timers->pending >= 0) {
                     $this->Timers->clear();
                     $this->flag = true;
                  }
               }
            };
            $B = new stdClass;
            $A->other = $B;
            $B->other = $A;
            unset($A, $B);
            $thresh = gc_status()['threshold'];
            while (gc_status()['roots'] < $thresh - 2) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
         };

         $gcWallId = $TGc->defer(microtime(true) + 60.0, static function (): void {});
         $clearWall = false;
         $armTimerGc($TGc, $clearWall);
         $prematureWall = $clearWall;
         $TGc->cancel($gcWallId);
         $pWall = $TGc->pending;
         $clearDuringWall = $clearWall;
         gc_collect_cycles();

         $gcMonoId = $TGc->defer((int) hrtime(true) + 60_000_000_000, static function (): void {});
         $clearMono = false;
         $armTimerGc($TGc, $clearMono);
         $prematureMono = $clearMono;
         $TGc->cancel($gcMonoId);
         $pMono = $TGc->pending;
         $clearDuringMono = $clearMono;
         gc_collect_cycles();

         $gcRepId = $TGc->repeat(60.0, static function (): void {});
         $clearRep = false;
         $armTimerGc($TGc, $clearRep);
         $prematureRep = $clearRep;
         $TGc->cancel($gcRepId);
         $pRep = $TGc->pending;
         $clearDuringRep = $clearRep;
         gc_collect_cycles();

         $fireRan = false;
         $TGc->defer(microtime(true) - 1.0, static function () use (&$fireRan): void {
            $fireRan = true;
         });
         $clearFire = false;
         $armTimerGc($TGc, $clearFire);
         $prematureFire = $clearFire;
         $TGc->tick();
         $pAfterFire = $TGc->pending;
         $clearDuringFire = $clearFire;
         gc_collect_cycles();

         // R25-M5: 2-due-timer fire() where Timer #1 arms a throwing GC bomb across [1, 2, 3] so
         // Timer #2's unset($Timers[$ID]) would throw if Timers::fire()'s unlink gc_disable() were removed
         $unlinkLog = ['cb1', 'cb2'];
         $unlinkThrew = false;
         $pAfterTwoFire = 0;
         foreach ([1, 2, 3] as $unlinkDelta) {
            $runLog = [];
            $unlinkCb1 = null;
            $unlinkCb1 = static function () use (&$runLog, &$unlinkCb1, $unlinkDelta): void {
               $runLog[] = 'cb1';
               gc_collect_cycles();
               // Mark $unlinkCb1 GC_PURPLE so returning from Timer #1 pushes 0 extra roots
               $Pin = $unlinkCb1;
               $Pin = null;
               $Bomb1 = new class {
                  public mixed $other = null;
                  public function __destruct ()
                  {
                     throw new RuntimeException('FIRE_UNLINK_BOOM');
                  }
               };
               $Bomb2 = new stdClass;
               $Bomb1->other = $Bomb2;
               $Bomb2->other = $Bomb1;
               unset($Bomb1, $Bomb2);
               $thresh = gc_status()['threshold'];
               while (gc_status()['roots'] < $thresh - $unlinkDelta) {
                  $O = new stdClass;
                  $O->self = $O;
                  $O = null;
               }
            };
            $TGc->defer(microtime(true) - 2.0, $unlinkCb1);
            $TGc->defer(microtime(true) - 1.0, static function () use (&$runLog): void {
               $runLog[] = 'cb2';
            });
            try {
               $TGc->tick();
            }
            catch (Throwable) {
               $unlinkThrew = true;
            }
            if ($runLog !== ['cb1', 'cb2']) {
               $unlinkLog = $runLog;
            }
            if ($TGc->pending !== 0) {
               $pAfterTwoFire = $TGc->pending;
            }
            $unlinkCb1 = null;
            try {
               gc_collect_cycles();
            }
            catch (Throwable) {
            }
         }

         $postGcFired = false;
         $TGc->defer(microtime(true) - 1.0, static function () use (&$postGcFired): void {
            $postGcFired = true;
         });
         $pendingBeforeTick = $TGc->pending;
         $TGc->tick();
         $pendingAfterTick = $TGc->pending;

         yield assert(
            assertion: $prematureWall === false && $pWall === 0 && $clearDuringWall === false
               && $prematureMono === false && $pMono === 0 && $clearDuringMono === false
               && $prematureRep === false && $pRep === 0 && $clearDuringRep === false
               && $prematureFire === false && $fireRan === true && $pAfterFire === 0
               && $unlinkThrew === false && $unlinkLog === ['cb1', 'cb2'] && $pAfterTwoFire === 0
               && $pendingBeforeTick === 1
               && $postGcFired === true
               && $pendingAfterTick === 0,
            description: 'Timers::cancel() (all 3 tables) and fire() never underflow or corrupt $pending under cyclic GC pressure — observed: '
               . json_encode([$prematureWall, $pWall, $clearDuringWall, $prematureMono, $pMono, $clearDuringMono, $prematureRep, $pRep, $clearDuringRep, $prematureFire, $fireRan, $pAfterFire, $clearDuringFire, $unlinkThrew, $unlinkLog, $pAfterTwoFire, $pendingBeforeTick, $postGcFired, $pendingAfterTick])
         );

         // # 11. Timers::$next tracks nearest live repeater deadline (ns) iff no one-shots exist (R28-M6, R29-L3, R29-L6)
         $TNext = new Timers;
         $n0 = $TNext->next;
         $rSlow = $TNext->repeat(60.0, static function (int $due): void {});
         $n1 = $TNext->next;
         $rFast = $TNext->repeat(0.01, static function (int $due): void {});
         $n2 = $TNext->next;
         $dOne = $TNext->defer(microtime(true) + 30.0, static function (): void {});
         $n3 = $TNext->next;
         $TNext->cancel($dOne);
         $n4 = $TNext->next;
         // Monotonic defer + cancel restores cached repeater deadline without heap scans (R29-L6)
         $dMono = $TNext->defer((int) hrtime(true) + 30_000_000_000, static function (): void {});
         $nMono = $TNext->next;
         $TNext->cancel($dMono);
         $nAfterMono = $TNext->next;
         // Multi-one-shot ternary checks (R30-L4, R31-M6): while another one-shot remains live (same-table OR cross-table),
         // cancel(), fire() (isolated with Running=false before bound()/sync()), and sync() keep $next === 0
         $dWallA = $TNext->defer(microtime(true) + 30.0, static function (): void {});
         $dWallA2 = $TNext->defer(microtime(true) + 31.0, static function (): void {});
         $TNext->cancel($dWallA);
         $nAfterCancelWallWithWall = $TNext->next;
         $dMonoA = $TNext->defer((int) hrtime(true) + 30_000_000_000, static function (): void {});
         $dMonoA2 = $TNext->defer((int) hrtime(true) + 31_000_000_000, static function (): void {});
         $TNext->cancel($dWallA2);
         $nAfterCancelWallWithMono = $TNext->next;
         $TNext->cancel($dMonoA);
         $nAfterCancelMonoWithMono = $TNext->next;
         $nInFireWallWithMono = -1;
         $TNext->defer(microtime(true) - 1.0, static function () use ($TNext, &$nInFireWallWithMono): void {
            $nInFireWallWithMono = $TNext->next;
         });
         $TNext->tick(Running: static fn (): bool => false);
         $nAfterFireWallWithMono = $TNext->next;
         // With ONLY a monotonic one-shot live ($Timers === []), bound()->sync() keeps $next === 0 (M1.8a, R32-M4)
         $TNext->bound();
         $nSyncMonoOnly = $TNext->next;
         $dWallB = $TNext->defer(microtime(true) + 30.0, static function (): void {});
         $TNext->cancel($dMonoA2);
         $nAfterCancelMonoWithWall = $TNext->next;
         // With ONLY a wall-clock one-shot live ($MonotonicTimers === []), bound()->sync() and fire() keep $next === 0
         $TNext->bound();
         $nSyncWallOnly = $TNext->next;
         $nInFireWallWithWall = -1;
         $TNext->defer(microtime(true) - 1.0, static function () use ($TNext, &$nInFireWallWithWall): void {
            $nInFireWallWithWall = $TNext->next;
         });
         $TNext->tick(Running: static fn (): bool => false);
         $nAfterFireWallWithWall = $TNext->next;
         $TNext->cancel($dWallB);
         $nAfterCancelLastWall = $TNext->next;
         // Due one-shot fire() refreshes $next BEFORE running callback & even when $Running stops before bound() (R29-L6)
         $nInFire = -1;
         $stopAfterFire = false;
         $TNext->defer(microtime(true) - 1.0, static function () use ($TNext, &$nInFire, &$stopAfterFire): void {
            $nInFire = $TNext->next;
            $stopAfterFire = true;
         });
         $TNext->tick(Running: static function () use (&$stopAfterFire): bool {
            return $stopAfterFire === false;
         });
         $nAfterFire = $TNext->next;
         usleep(15_000);
         $TNext->tick();
         $n5 = $TNext->next;
         $TNext->cancel($rFast);
         $n6Lazy = $TNext->next;
         $TNext->tick();
         $n6 = $TNext->next;
         // Due repeater pulse() refreshes $next inside callback AND at pulse() tail after skipping stale heap entries even when $Running stops before bound() (R29-L6)
         $nInPulse = -1;
         $rP2 = 0;
         $rP1 = $TNext->repeat(0.005, static function (int $due) use ($TNext, &$nInPulse, &$rP2): void {
            $nInPulse = $TNext->next;
            $TNext->cancel($rP2);
         });
         $rP2 = $TNext->repeat(0.006, static function (int $due): void {});
         $nPulseBefore = $TNext->next;
         usleep(10_000);
         $pulseRunningCalls = 0;
         $TNext->tick(Running: static function () use (&$pulseRunningCalls): bool {
            // Call 1 (inside pulse after $rP1): true -> pulse pops stale $rP2, breaks at $rSlow, runs pulse() tail sync().
            // Call 2 (in tick after pulse returns): false -> skips bound(), isolating pulse() tail sync().
            return ++$pulseRunningCalls === 1;
         });
         $nAfterPulseTail = $TNext->next;
         $TNext->cancel($rP1);
         $TNext->tick();
         // clear() resets BOTH $next and $repeaterNext to 0 BEFORE draining repeater destructors (R29-L3, R30-L4)
         $nextInClearDtor = -1;
         $nextAfterClearOneShot = -1;
         $ClearObs = new class($TNext, $nextInClearDtor, $nextAfterClearOneShot) {
            private Timers $Timers;
            private int $seen;
            private int $seenAfterOneShot;
            public function __construct (Timers $Timers, int &$seen, int &$seenAfterOneShot) { $this->Timers = $Timers; $this->seen = &$seen; $this->seenAfterOneShot = &$seenAfterOneShot; }
            public function __destruct ()
            {
               $this->seen = $this->Timers->next;
               $d = $this->Timers->defer(microtime(true) + 30.0, static function (): void {});
               $this->Timers->cancel($d);
               $this->seenAfterOneShot = $this->Timers->next;
            }
         };
         $TNext->repeat(60.0, static function (int $due) use ($ClearObs): void { $_ = $ClearObs; });
         unset($ClearObs);
         $TNext->clear();
         $n7 = $TNext->next;
         // Cancelling all repeaters resets $repeaterNext to 0 so subsequent one-shot defer+cancel leaves $next === 0 (R30-L4)
         $rSolo = $TNext->repeat(60.0, static function (int $due): void {});
         $TNext->cancel($rSolo);
         $dAfterAllRep = $TNext->defer(microtime(true) + 30.0, static function (): void {});
         $TNext->cancel($dAfterAllRep);
         $nAfterAllRepCancel = $TNext->next;

         yield assert(
            assertion: $n0 === 0
               && $n1 > 0
               && $n2 > 0 && $n2 < $n1
               && $n3 === 0
               && $n4 === $n2
               && $nMono === 0
               && $nAfterMono === $n2
               && $nAfterCancelWallWithWall === 0
               && $nAfterCancelWallWithMono === 0
               && $nAfterCancelMonoWithMono === 0
               && $nInFireWallWithMono === 0
               && $nAfterFireWallWithMono === 0
               && $nSyncMonoOnly === 0
               && $nAfterCancelMonoWithWall === 0
               && $nSyncWallOnly === 0
               && $nInFireWallWithWall === 0
               && $nAfterFireWallWithWall === 0
               && $nAfterCancelLastWall === $n2
               && $nInFire === $n2
               && $nAfterFire === $n2
               && $n5 > $n2
               && $n6Lazy === 0
               && $n6 === $n1
               && $nInPulse > $nPulseBefore
               && $nAfterPulseTail > $nPulseBefore && $nAfterPulseTail <= $n1
               && $nextInClearDtor === 0
               && $nextAfterClearOneShot === 0
               && $n7 === 0
               && $nAfterAllRepCancel === 0,
            description: 'Timers::$next tracks nearest live repeater deadline across defer/cancel/fire/pulse/clear — observed: '
               . json_encode([$n0, $n1, $n2, $n3, $n4, $nMono, $nAfterMono, $nAfterCancelWallWithWall, $nAfterCancelWallWithMono, $nAfterCancelMonoWithMono, $nInFireWallWithMono, $nAfterFireWallWithMono, $nSyncMonoOnly, $nAfterCancelMonoWithWall, $nSyncWallOnly, $nInFireWallWithWall, $nAfterFireWallWithWall, $nAfterCancelLastWall, $nInFire, $nAfterFire, $n5, $n6Lazy, $n6, $nPulseBefore, $nInPulse, $nAfterPulseTail, $nextInClearDtor, $nextAfterClearOneShot, $n7, $nAfterAllRepCancel])
         );

         // # 12. Timers::$monotonic tracks nearest monotonic deadline across repeaters + monotonic one-shots (while preserving strict repeater-only $next)
         $TMono = new Timers;
         $m0 = $TMono->monotonic;
         $rMonoSlow = $TMono->repeat(60.0, static function (int $due): void {});
         $mRepOnly = $TMono->monotonic;
         $nRepOnly = $TMono->next;
         $earlyNs = (int) hrtime(true) + 1_000_000_000;
         $lateNs = (int) hrtime(true) + 120_000_000_000;
         $idEarly = $TMono->defer($earlyNs, static function (): void {});
         $mWithEarly = $TMono->monotonic;
         $nWithEarly = $TMono->next;
         $idLate = $TMono->defer($lateNs, static function (): void {});
         $mWithLate = $TMono->monotonic;
         // Pure-monotonic O(1) bypass return value in tick() (TP-6c)
         $monoTickWait = $TMono->tick();
         // Cancel earliest monotonic one-shot -> $monotonic falls back to repeater (< $lateNs), while $next stays 0
         $TMono->cancel($idEarly);
         $mAfterCancelEarly = $TMono->monotonic;
         $nAfterCancelEarly = $TMono->next;
         // Stale-heap-top repeater ($repeaterNext === 0) beside a monotonic one-shot forces $monotonic === 0 (TP-6d)
         $rMonoFaster = $TMono->repeat(10.0, static function (int $due): void {});
         $TMono->cancel($rMonoFaster);
         $mWithStaleRepTop = $TMono->monotonic;
         $TMono->bound();
         // Cancel repeater -> $monotonic becomes $lateNs (sole remaining monotonic one-shot)
         $TMono->cancel($rMonoSlow);
         $mAfterCancelRep = $TMono->monotonic;
         // Wall-clock one-shot forces $monotonic === 0; cancelling it restores $lateNs
         $idWall = $TMono->defer(microtime(true) + 10.0, static function (): void {});
         $mWithWall = $TMono->monotonic;
         $TMono->cancel($idWall);
         $mAfterCancelWall = $TMono->monotonic;
         // Due monotonic one-shot fires in tick(): check inside callback AND with Running=false before bound() (TP-6b)
         $dueMonoFired = false;
         $mInDueCb = -1;
         $TMono->defer((int) hrtime(true) - 1_000, static function () use ($TMono, &$dueMonoFired, &$mInDueCb): void {
            $dueMonoFired = true;
            $mInDueCb = $TMono->monotonic;
         });
         $TMono->tick(Running: static fn (): bool => false);
         $mAfterDueStop = $TMono->monotonic;
         $TMono->bound();
         $mAfterDueFire = $TMono->monotonic;
         // Non-positive monotonic deadline forces $monotonic === 0 even when a +60s timer is deferred after it (TP-6a)
         $idZero = $TMono->defer(0, static function (): void {});
         $mWithZero = $TMono->monotonic;
         $idAfterZero = $TMono->defer((int) hrtime(true) + 60_000_000_000, static function (): void {});
         $mAfterZeroPlusPos = $TMono->monotonic;
         $TMono->cancel($idAfterZero);
         $TMono->cancel($idZero);
         $mAfterCancelZero = $TMono->monotonic;
         // Cancel last monotonic one-shot, then defer a later one -> $monotonic updates cleanly (TP-6e)
         $TMono->cancel($idLate);
         $mAfterCancelLast = $TMono->monotonic;
         $freshNs = (int) hrtime(true) + 50_000_000_000;
         $idFresh = $TMono->defer($freshNs, static function (): void {});
         $mAfterFresh = $TMono->monotonic;
         $TMono->cancel($idFresh);
         // PERF-2 / TP-6f: N = 40 (> 32) ordered FIFO monotonic timers keep O(1) exact $monotonic on cancel;
         // out-of-order shorter insertion at N = 40 resets $monotonic === 0 on min cancel safely
         $fifoIds = [];
         $fifoBase = (int) hrtime(true) + 10_000_000_000;
         for ($k = 0; $k < 40; $k++) {
            $fifoIds[$k] = $TMono->defer($fifoBase + ($k * 1_000_000_000), static function (): void {});
         }
         $TMono->cancel($fifoIds[0]);
         $mFifo40AfterCancel0 = $TMono->monotonic;
         $oooEarlyId = $TMono->defer($fifoBase - 5_000_000_000, static function (): void {});
         $mOooBeforeCancel = $TMono->monotonic;
         $TMono->cancel($oooEarlyId);
         $mOoo40AfterCancelMin = $TMono->monotonic;
         $TMono->clear();
         // CC-9: clear() resets $monotonic to 0 BEFORE draining BOTH $MonotonicTimers AND $Repeaters destructors
         $monoInMonoDtor = -1;
         $tickInMonoDtor = -1.0;
         $ClearMonoTimerObs = new class($TMono, $monoInMonoDtor, $tickInMonoDtor) {
            private Timers $Timers;
            private int $seen;
            private null|float $tickSeen;
            public function __construct (Timers $Timers, int &$seen, null|float &$tickSeen)
            {
               $this->Timers = $Timers;
               $this->seen = &$seen;
               $this->tickSeen = &$tickSeen;
            }
            public function __destruct ()
            {
               $this->seen = $this->Timers->monotonic;
               $this->tickSeen = $this->Timers->tick();
            }
         };
         $TMono->defer((int) hrtime(true) + 60_000_000_000, static function () use ($ClearMonoTimerObs): void { $_ = $ClearMonoTimerObs; });
         unset($ClearMonoTimerObs);
         $TMono->clear();
         $monoInClearDtor = -1;
         $ClearMonoObs = new class($TMono, $monoInClearDtor) {
            private Timers $Timers;
            private int $seen;
            public function __construct (Timers $Timers, int &$seen) { $this->Timers = $Timers; $this->seen = &$seen; }
            public function __destruct () { $this->seen = $this->Timers->monotonic; }
         };
         $TMono->repeat(60.0, static function (int $due) use ($ClearMonoObs): void { $_ = $ClearMonoObs; });
         unset($ClearMonoObs);
         $TMono->clear();
         $mAfterClear = $TMono->monotonic;

         // H2 (SEC-2/CC-3): cancel() unsets foreach $Item before gc_enable() and $OnGuard()
         $TItem = new Timers;
         $itemEvents = [];
         $OnGuardItem = static function () use (&$itemEvents): void {
            $itemEvents[] = 'GUARD';
         };
         $VictimItem = new class($itemEvents) {
            /** @var array<int,string> */
            private array $events;
            /** @param array<int,string> $events */
            public function __construct (array &$events) { $this->events = &$events; }
            public function __destruct () { $this->events[] = 'VICTIM_DTOR'; }
         };
         $idItemLate = $TItem->defer((int) hrtime(true) + 20_000_000_000, static function () use ($VictimItem): void { $_ = $VictimItem; });
         unset($VictimItem);
         $CancellerItem = new class($TItem, $idItemLate, $OnGuardItem, $itemEvents) {
            private Timers $Timers;
            private int $target;
            private Closure $Guard;
            /** @var array<int,string> */
            private array $events;
            /** @param array<int,string> $events */
            public function __construct (Timers $Timers, int $target, Closure $Guard, array &$events)
            {
               $this->Timers = $Timers;
               $this->target = $target;
               $this->Guard = $Guard;
               $this->events = &$events;
            }
            public function __destruct ()
            {
               $this->events[] = 'CANCELLER_START';
               $this->Timers->cancel($this->target, $this->Guard);
               $this->events[] = 'CANCELLER_END';
            }
         };
         $idItemEarly = $TItem->defer((int) hrtime(true) + 10_000_000_000, static function () use ($CancellerItem): void { $_ = $CancellerItem; });
         unset($CancellerItem);
         $TItem->cancel($idItemEarly, $OnGuardItem);
         $victimPos = array_search('VICTIM_DTOR', $itemEvents, true);
         $lastGuardPos = array_key_last($itemEvents);
         $itemUnsetOk = $victimPos !== false && $lastGuardPos !== null && $itemEvents[$lastGuardPos] === 'GUARD' && $victimPos < $lastGuardPos;

         // H3 (CC-2/CONC-2/SEC-3): clear() must NOT clobber monotonicOrdered=false when drain destructor re-defers OOO timers
         $TClearOoo = new Timers;
         $rearmIds = [];
         $rearmBase = (int) hrtime(true);
         $d100 = $rearmBase + 100_000_000_000;
         $d5 = $rearmBase + 5_000_000_000;
         $d20 = $rearmBase + 20_000_000_000;
         $RearmObj = new class($TClearOoo, $d100, $d5, $d20, $rearmIds) {
            private Timers $Timers;
            private int $d100;
            private int $d5;
            private int $d20;
            /** @var array<int,int> */
            private array $ids;
            /** @param array<int,int> $ids */
            public function __construct (Timers $Timers, int $d100, int $d5, int $d20, array &$ids)
            {
               $this->Timers = $Timers;
               $this->d100 = $d100;
               $this->d5 = $d5;
               $this->d20 = $d20;
               $this->ids = &$ids;
            }
            public function __destruct ()
            {
               $this->ids[] = $this->Timers->defer($this->d100, static function (): void {});
               $this->ids[] = $this->Timers->defer($this->d5, static function (): void {});
               $this->ids[] = $this->Timers->defer($this->d20, static function (): void {});
            }
         };
         $TClearOoo->defer($rearmBase + 60_000_000_000, static function () use ($RearmObj): void { $_ = $RearmObj; });
         unset($RearmObj);
         $TClearOoo->clear();
         $TClearOoo->bound();
         $TClearOoo->cancel($rearmIds[1]);
         $clearOooMono = $TClearOoo->monotonic;
         $clearOooBound = $TClearOoo->bound();
         $TClearOoo->clear();
         $clearOooOk = $clearOooMono === $d20 && $clearOooBound !== null && $clearOooBound <= 25.0;

         // M3 (CONC-3): cancel() inside a Fiber whose destructor suspends & unwinds via FiberExit still runs $OnGuard in finally
         $TFib = new Timers;
         $fibGuards = 0;
         $OnGuardFib = static function () use (&$fibGuards): void {
            $fibGuards++;
         };
         $SuspDtor = new class {
            public function __destruct ()
            {
               Fiber::suspend('dtor-suspend');
            }
         };
         $idFib = $TFib->defer((int) hrtime(true) + 30_000_000_000, static function () use ($SuspDtor): void { $_ = $SuspDtor; });
         unset($SuspDtor);
         $CancelFiber = new Fiber(static function () use ($TFib, $idFib, $OnGuardFib): void {
            $TFib->cancel($idFib, $OnGuardFib);
         });
         $fibSuspVal = $CancelFiber->start();
         $CancelFiber = null;
         $fiberExitGuardOk = $fibSuspVal === 'dtor-suspend' && $fibGuards === 2;

         // M7 (TP-R12-5 #1): cancel($id, $OnGuard) with throwing closure destructor under pcntl_async_signals(false)
         $TThrow = new Timers;
         $throwGuards = 0;
         $OnGuardThrow = static function () use (&$throwGuards): void {
            $throwGuards++;
         };
         $ThrowObj = new class {
            public function __destruct () { throw new RuntimeException('CANCEL_MONO_DTOR'); }
         };
         $idThrow = $TThrow->defer((int) hrtime(true) + 30_000_000_000, static function () use ($ThrowObj): void { $_ = $ThrowObj; });
         unset($ThrowObj);
         $throwCaught = false;
         try {
            $TThrow->cancel($idThrow, $OnGuardThrow);
         }
         catch (RuntimeException $Ex) {
            $throwCaught = $Ex->getMessage() === 'CANCEL_MONO_DTOR';
         }
         $asyncFalseCatchOk = $throwCaught && $throwGuards === 2 && gc_enabled() === true;

         // M7 (TP-R12-5 #2) + M4 (CONC-4) + TP-R13-4: FIFO-40 & OOO-40 cancel under pcntl_async_signals(true)
         $TAsync = new Timers;
         $asyncGuards = 0;
         $asyncMaskedSeen = 0;
         $OnGuardAsync = static function () use (&$asyncGuards, &$asyncMaskedSeen): void {
            $asyncGuards++;
            if (pcntl_async_signals() === false) {
               $asyncMaskedSeen++;
            }
         };
         pcntl_async_signals(true);
         try {
            $aBase = (int) hrtime(true) + 10_000_000_000;
            $aIds = [];
            for ($k = 0; $k < 40; $k++) {
               $aIds[$k] = $TAsync->defer($aBase + ($k * 1_000_000_000), static function (): void {});
            }
            $TAsync->cancel($aIds[0], $OnGuardAsync);
            $aFifoMono = $TAsync->monotonic;
            $aOooId = $TAsync->defer($aBase - 5_000_000_000, static function (): void {});
            $TAsync->cancel($aOooId, $OnGuardAsync);
            $aOooMono = $TAsync->monotonic;
            // Wall-clock cancel under pcntl_async_signals(true) also runs Guard::mask + $OnGuard
            $aWallId = $TAsync->defer(microtime(true) + 30.0, static function (): void {});
            $TAsync->cancel($aWallId, $OnGuardAsync);
            $TAsync->clear();
         }
         finally {
            pcntl_async_signals(false);
         }
         $asyncCancelOk = $aFifoMono === $aBase + 1_000_000_000
            && $aOooMono === $aBase + 1_000_000_000
            && $asyncGuards === 12
            && $asyncMaskedSeen === 3
            && gc_enabled() === true;

         // M7 (TP-R12-5 #3): fresh FIFO fire() updates $monotonic to $t2 inside callback AND after stop
         $TFifoFire = new Timers;
         $t1Fire = (int) hrtime(true) + 5_000_000;
         $t2Fire = (int) hrtime(true) + 60_000_000_000;
         $mInFifoFire = -1;
         $TFifoFire->defer($t1Fire, static function () use ($TFifoFire, &$mInFifoFire): void {
            $mInFifoFire = $TFifoFire->monotonic;
         });
         $TFifoFire->defer($t2Fire, static function (): void {});
         usleep(8_000);
         $TFifoFire->tick(Running: static fn (): bool => false);
         $mAfterFifoFire = $TFifoFire->monotonic;
         $TFifoFire->clear();
         $fifoFireOk = $mInFifoFire === $t2Fire && $mAfterFifoFire === $t2Fire;

         // M7 (TP-R12-5 #4) + TP-R13-11: ordered bound() returns [0.0, 1.2] alongside a +60s wall-clock timer
         $TBound = new Timers;
         $TBound->defer(microtime(true) + 60.0, static function (): void {});
         $TBound->defer((int) hrtime(true) + 1_000_000_000, static function (): void {});
         $boundVal = $TBound->bound();
         $TBound->clear();
         $orderedBoundOk = $boundVal !== null && $boundVal >= 0.0 && $boundVal <= 1.2;

         // M7 (TP-R12-5 #5): fresh defer(0) -> defer(+60s) -> defer(-1) -> cancel($id0) keeps $monotonic === 0
         $TZeroOrder = new Timers;
         $zId0 = $TZeroOrder->defer(0, static function (): void {});
         $TZeroOrder->defer((int) hrtime(true) + 60_000_000_000, static function (): void {});
         $TZeroOrder->defer(-1, static function (): void {});
         $TZeroOrder->cancel($zId0);
         $mZeroOrder = $TZeroOrder->monotonic;
         $TZeroOrder->clear();
         $zeroOrderOk = $mZeroOrder === 0;

         // M7 (TP-R12-5 #6): fire() outer finally drops $Timer and invokes $OnGuard even if $OnGuard throws in Guard::discard()
         $TFireFin = new Timers;
         $fireFinDtor = false;
         $fireFinGuardCalls = 0;
         $FireFinObj = new class($fireFinDtor) {
            private bool $ran;
            public function __construct (bool &$ran) { $this->ran = &$ran; }
            public function __destruct () { $this->ran = true; }
         };
         $TFireFin->defer((int) hrtime(true) - 1_000, static function () use ($FireFinObj): void {
            $_ = $FireFinObj;
            throw new RuntimeException('FIRE_CB_ERR');
         });
         unset($FireFinObj);
         $fireFinCaught = false;
         try {
            $TFireFin->tick(
               OnGuard: static function () use (&$fireFinGuardCalls): void {
                  $fireFinGuardCalls++;
                  if ($fireFinGuardCalls === 1) {
                     throw new RuntimeException('GUARD_ERR');
                  }
               }
            );
         }
         catch (RuntimeException $Ex) {
            $fireFinCaught = $Ex->getMessage() === 'GUARD_ERR';
         }
         $fireOuterFinallyOk = $fireFinCaught && $fireFinDtor === true && $fireFinGuardCalls >= 2;

         // M8 (PERF-1): self-healing $monotonicOrdered recovery after lone short timer cancels + bound()
         $THeal = new Timers;
         $healBase = (int) hrtime(true) + 30_000_000_000;
         $healIds = [];
         for ($k = 0; $k < 40; $k++) {
            $healIds[$k] = $THeal->defer($healBase + ($k * 1_000_000_000), static function (): void {});
         }
         $shortLinger = $THeal->defer((int) hrtime(true) + 2_000_000_000, static function (): void {});
         $THeal->cancel($shortLinger);
         $THeal->bound();
         $THeal->cancel($healIds[0]);
         $healMono = $THeal->monotonic;
         $THeal->clear();
         // TP-R13-3: negative direction of self-heal in cancel() (<=32) and bound() (>32) must NOT falsely mark unordered maps ordered
         $TNegCancel = new Timers;
         $negBase = (int) hrtime(true);
         $negA = $negBase + 30_000_000_000;
         $negB = $negBase + 10_000_000_000;
         $negC = $negBase + 20_000_000_000;
         $TNegCancel->defer($negA, static function (): void {});
         $negBId = $TNegCancel->defer($negB, static function (): void {});
         $TNegCancel->defer($negC, static function (): void {});
         $negZId = $TNegCancel->defer(0, static function (): void {});
         $TNegCancel->cancel($negZId);
         $TNegCancel->cancel($negBId);
         $negCancelMono = $TNegCancel->monotonic;
         $TNegCancel->clear();

         $TNegBound = new Timers;
         $negBoundIds = [];
         $negBoundDls = [];
         for ($k = 0; $k < 34; $k++) {
            $negBoundDls[$k] = $negBase + ((60 - $k) * 1_000_000_000);
            $negBoundIds[$k] = $TNegBound->defer($negBoundDls[$k], static function (): void {});
         }
         $TNegBound->cancel($negBoundIds[33]);
         $TNegBound->bound();
         $TNegBound->cancel($negBoundIds[32]);
         $negBoundMono = $TNegBound->monotonic;
         $TNegBound->clear();
         $selfHealOk = $healMono === $healBase + 1_000_000_000
            && $negCancelMono === $negC
            && $negBoundMono === $negBoundDls[31];

         yield assert(
            assertion: $m0 === 0
               && $mRepOnly > 0 && $mRepOnly === $nRepOnly
               && $mWithEarly === $earlyNs && $nWithEarly === 0
               && $mWithLate === $earlyNs
               && $monoTickWait !== null && $monoTickWait > 0.0 && $monoTickWait <= 1.5
               && $mAfterCancelEarly === $mRepOnly && $nAfterCancelEarly === 0
               && $mWithStaleRepTop === 0
               && $mAfterCancelRep === $lateNs
               && $mWithWall === 0
               && $mAfterCancelWall === $lateNs
               && $dueMonoFired === true && $mInDueCb === $lateNs && $mAfterDueStop === $lateNs && $mAfterDueFire === $lateNs
               && $mWithZero === 0 && $mAfterZeroPlusPos === 0
               && $mAfterCancelZero === $lateNs
               && $mAfterCancelLast === 0 && $mAfterFresh === $freshNs
               && $mFifo40AfterCancel0 === $fifoBase + 1_000_000_000
               && $mOooBeforeCancel === $fifoBase - 5_000_000_000
               && $mOoo40AfterCancelMin === $fifoBase + 1_000_000_000
               && $monoInMonoDtor === 0 && $tickInMonoDtor === null
               && $monoInClearDtor === 0
               && $mAfterClear === 0
               && $itemUnsetOk
               && $clearOooOk
               && $fiberExitGuardOk
               && $asyncFalseCatchOk
               && $asyncCancelOk
               && $fifoFireOk
               && $orderedBoundOk
               && $zeroOrderOk
               && $fireOuterFinallyOk
               && $selfHealOk,
            description: 'Timers::$monotonic tracks min(repeater, monotonic one-shot) across defer/cancel/fire/wall/zero/stale-top/FIFO-40/OOO-40/clear/async/FiberExit/self-heal while $next stays repeater-only — observed: '
               . json_encode([$m0, $mRepOnly, $nRepOnly, $mWithEarly, $nWithEarly, $mWithLate, $monoTickWait, $mAfterCancelEarly, $nAfterCancelEarly, $mWithStaleRepTop, $mAfterCancelRep, $mWithWall, $mAfterCancelWall, $dueMonoFired, $mInDueCb, $mAfterDueStop, $mAfterDueFire, $mWithZero, $mAfterZeroPlusPos, $mAfterCancelZero, $mAfterCancelLast, $mAfterFresh, $mFifo40AfterCancel0 === $fifoBase + 1_000_000_000, $mOooBeforeCancel === $fifoBase - 5_000_000_000, $mOoo40AfterCancelMin, $monoInMonoDtor, $tickInMonoDtor, $monoInClearDtor, $mAfterClear, $itemUnsetOk, $clearOooOk, $fiberExitGuardOk, $asyncFalseCatchOk, $asyncCancelOk, $fifoFireOk, $orderedBoundOk, $zeroOrderOk, $fireOuterFinallyOk, $selfHealOk])
         );

         // # A wall one-shot and a repeater cancelled in a Fiber keep their guard through FiberExit,
         //   and a repeater cancelled under async signals is masked and leaves $next exact
         $exits = [];
         foreach (['wall', 'repeater'] as $kind) {
            $TExit = new Timers;
            $exitGuards = 0;
            $SuspendingDtor = new class {
               public function __destruct ()
               {
                  Fiber::suspend('dtor-suspend');
               }
            };
            $Holder = static function (int $due = 0) use ($SuspendingDtor): void {
               $_ = $SuspendingDtor;
            };
            $exitId = $kind === 'wall'
               ? $TExit->defer(microtime(true) + 30.0, $Holder)
               : $TExit->repeat(30.0, $Holder);
            unset($SuspendingDtor, $Holder);
            $ExitFiber = new Fiber(static function () use ($TExit, $exitId, &$exitGuards): void {
               $TExit->cancel($exitId, static function () use (&$exitGuards): void {
                  $exitGuards++;
               });
            });
            $exitSuspended = $ExitFiber->start();
            // @ Destroy the suspended Fiber: the release unwinds through `finally` only
            $ExitFiber = null;
            $exits[$kind] = ['suspended' => $exitSuspended, 'guards' => $exitGuards, 'pending' => $TExit->pending];
         }

         $TRep = new Timers;
         $repGuards = 0;
         $repMasked = 0;
         $previousRepAsync = pcntl_async_signals(true);
         try {
            $repSlow = $TRep->repeat(60.0, static function (int $due): void {});
            $repFast = $TRep->repeat(10.0, static function (int $due): void {});
            $repNextBefore = $TRep->next;
            $TRep->cancel($repFast, static function () use (&$repGuards, &$repMasked): void {
               $repGuards++;
               if (pcntl_async_signals() === false) {
                  $repMasked++;
               }
            });
            $repNextAfter = $TRep->next;
         }
         finally {
            pcntl_async_signals($previousRepAsync);
         }
         /** @var array<int,array{deadline:int}> $RepeatersLeft */
         $RepeatersLeft = new ReflectionProperty(Timers::class, 'Repeaters')->getValue($TRep);
         $repSlowDeadline = $RepeatersLeft[$repSlow]['deadline'] ?? -1;

         yield assert(
            assertion: $exits['wall'] === ['suspended' => 'dtor-suspend', 'guards' => 2, 'pending' => 0]
               && $exits['repeater'] === ['suspended' => 'dtor-suspend', 'guards' => 2, 'pending' => 0]
               && $repGuards === 4
               && $repMasked === 1
               && $repNextBefore < $repSlowDeadline
               // ! Never the cancelled repeater's deadline: the next live one, or 0 (unknown)
               && in_array($repNextAfter, [0, $repSlowDeadline], true)
               && gc_enabled() === true,
            description: 'Timers::cancel() of a wall one-shot and of a repeater runs its guard through a FiberExit unwind, and a repeater cancelled under async signals is masked and drops its deadline from $next — observed: '
               . json_encode(['exits' => $exits, 'guards' => $repGuards, 'masked' => $repMasked, 'next' => $repNextAfter === $repNextBefore ? 'stale' : $repNextAfter])
         );
      }
      finally {
         pcntl_async_signals($prevAsync);
      }
   }
);
