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
      }
      finally {
         pcntl_async_signals($prevAsync);
      }
   }
);
