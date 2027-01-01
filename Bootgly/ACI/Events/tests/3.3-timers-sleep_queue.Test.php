<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'ACI\Events\Timers sleep() FIFO fast-lane merges 2-way with MonotonicSchedule in exact (deadline, ID) order, prunes stale cancellations, holds mid-pass sleeps past watermark, and drains safely under async signals and Fibers',
   test: function () {
      $read = static function (Timers $Timers, string $property): mixed {
         return new ReflectionProperty(Timers::class, $property)->getValue($Timers);
      };

      // # 1. Non-decreasing sleep() wave coexists with earlier and later defer() timers without spilling
      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $ran = [];
      $Owner = new stdClass;
      $Fiber = new Fiber(static function (): void {});
      $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$ran): bool {
         $ran[] = "s{$gen}";

         return true;
      };

      // ! Far defer() timer (like Response::arm() 1s pool trim) must NOT spill uniform sleeps
      $Timers->defer($origin + 60_000_000_000, static function () use (&$ran): void {
         $ran[] = 'far';
      });
      $Timers->defer($origin - 5_000_000, static function () use (&$ran): void {
         $ran[] = 'd1';
      });
      $Timers->sleep($origin - 4_000_000, $Wake, $Owner, $Fiber, 1, 0, 0);
      $Timers->defer($origin - 3_000_000, static function () use (&$ran): void {
         $ran[] = 'd2';
      });
      $Timers->sleep($origin - 2_000_000, $Wake, $Owner, $Fiber, 2, 0, 0);
      $Timers->sleep($origin - 1_000_000, $Wake, $Owner, $Fiber, 3, 0, 0);

      /** @var SplMinHeap<array{int,int}> $Heap */
      $Heap = $read($Timers, 'MonotonicSchedule');
      $heapCountBefore = $Heap->count();
      $queueDepthBefore = (int) $read($Timers, 'sleepQueueTail') - (int) $read($Timers, 'sleepQueueHead');

      $Timers->tick();
      yield assert(
         assertion: $heapCountBefore === 3
            && $queueDepthBefore === 3
            && $ran === ['d1', 's1', 'd2', 's2', 's3']
            && $Timers->pending === 1
            && $read($Timers, 'sleepQueueHead') === 0
            && $read($Timers, 'sleepQueueTail') === 0,
         description: 'mixed defer() + non-decreasing sleep() stays in FIFO fast-lane alongside heap and fires in exact deadline order — observed: '
            . json_encode([$heapCountBefore, $queueDepthBefore, $ran, $Timers->pending])
      );

      // # 2. Out-of-order sleeps interleave cleanly with FIFO sleeps (including rescan back to queue and ID tie-breaks)
      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $ran = [];
      $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$ran): bool {
         $ran[] = "s{$gen}";

         return true;
      };
      // ! Enqueued in FIFO: t-30, t-10
      $Timers->sleep($origin - 30_000_000, $Wake, $Owner, $Fiber, 1, 0, 0);
      $Timers->sleep($origin - 10_000_000, $Wake, $Owner, $Fiber, 2, 0, 0);
      // ! Out-of-order (< t-10): goes to MonotonicSchedule: t-40, t-20, t-30 (tie with s1, higher ID -> after s1)
      $Timers->sleep($origin - 40_000_000, $Wake, $Owner, $Fiber, 3, 0, 0);
      $Timers->sleep($origin - 20_000_000, $Wake, $Owner, $Fiber, 4, 0, 0);
      $Timers->sleep($origin - 30_000_000, $Wake, $Owner, $Fiber, 5, 0, 0);

      $Timers->tick();
      yield assert(
         assertion: $ran === ['s3', 's1', 's5', 's4', 's2'] && $Timers->pending === 0,
         description: 'out-of-order sleeps merge 2-way with FIFO queue in exact (deadline, ID) order — observed: ' . json_encode($ran)
      );

      // # 3. Cancelling > SLACK queued sleeps triggers prune() without polluting staleMonotonic; bound() skips stale heads
      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID): bool {
         return true;
      };
      $IDs = [];
      for ($i = 0; $i < 200; $i++) {
         $IDs[] = $Timers->sleep($origin + 60_000_000_000 + $i * 1_000, $Wake, $Owner, $Fiber, $i, 0, 0);
      }
      foreach ($IDs as $index => $ID) {
         if ($index % 4 !== 0) {
            $Timers->cancel($ID);
         }
      }
      // ! Also cancel the earliest live head ($IDs[0]) so bound() must skip it to $IDs[4]
      $Timers->cancel($IDs[0]);
      $Timers->bound();

      /** @var SplMinHeap<array{int,int}> $Heap */
      $Heap = $read($Timers, 'MonotonicSchedule');
      $expectedMin = $origin + 60_000_000_000 + 4 * 1_000;
      yield assert(
         assertion: $Timers->pending === 49
            && $Heap->count() === 0
            && $read($Timers, 'staleMonotonic') === 0
            && $read($Timers, 'staleSleep') <= 64
            && ((int) $read($Timers, 'sleepQueueTail') - (int) $read($Timers, 'sleepQueueHead')) < 200
            && $Timers->monotonic === $expectedMin,
         description: 'cancelling 151 of 200 queued sleeps prunes FIFO without touching MonotonicSchedule and keeps exact bound() — observed: '
            . json_encode([
               'pending' => $Timers->pending,
               'heap' => $Heap->count(),
               'staleMono' => $read($Timers, 'staleMonotonic'),
               'staleSleep' => $read($Timers, 'staleSleep'),
               'queueLen' => (int) $read($Timers, 'sleepQueueTail') - (int) $read($Timers, 'sleepQueueHead'),
               'monotonicOk' => $Timers->monotonic === $expectedMin,
            ])
      );

      // # 4. Mid-pass sleep armed past watermark is held aside even when `$more === true` forces step() to loop back
      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $ran = [];
      $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$ran): bool {
         $ran[] = "held-{$gen}";

         return true;
      };
      $heldDeadline = $origin - 5_000_000;
      $Timers->defer($origin - 10_000_000, static function () use ($Timers, $Wake, $Owner, $Fiber, &$ran, $heldDeadline): void {
         $ran[] = 'first';
         $Timers->sleep($heldDeadline, $Wake, $Owner, $Fiber, 1, 0, 0);
      });
      // ! A second due defer() makes `$more === true` so step() re-enters `$hasSleep` and executes the watermark hold
      $Timers->defer($origin - 1_000_000, static function () use (&$ran): void {
         $ran[] = 'second';
      });
      $Timers->tick();
      $afterFirst = $ran;
      $queueAfterFirst = (int) $read($Timers, 'sleepQueueTail') - (int) $read($Timers, 'sleepQueueHead');
      $Timers->tick();
      yield assert(
         assertion: $afterFirst === ['first', 'second']
            && $queueAfterFirst === 0
            && $ran === ['first', 'second', 'held-1']
            && $Timers->pending === 0,
         description: 'due sleep armed mid-pass past watermark is held aside when $more === true and fires on the next tick — observed: '
            . json_encode([$afterFirst, $queueAfterFirst, $ran, $Timers->pending])
      );

      // # 5. drain() under async signals and inside a Fiber spills FIFO queue and fires in order
      $previous = pcntl_async_signals(true);
      try {
         $Timers = new Timers;
         $origin = (int) hrtime(true);
         $ran = [];
         $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$ran): bool {
            $ran[] = "a{$gen}";

            return true;
         };
         $Timers->sleep($origin - 2_000_000, $Wake, $Owner, $Fiber, 1, 0, 0);
         $Timers->sleep($origin - 1_000_000, $Wake, $Owner, $Fiber, 2, 0, 0);
         $Timers->tick();
      }
      finally {
         pcntl_async_signals($previous);
      }
      yield assert(
         assertion: $ran === ['a1', 'a2'] && $Timers->pending === 0 && $read($Timers, 'sleepQueueTail') === 0,
         description: 'drain() under async signals spills and fires queued sleeps in order — observed: ' . json_encode($ran)
      );

      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $ran = [];
      $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$ran): bool {
         $ran[] = "f{$gen}";

         return true;
      };
      $Timers->sleep($origin - 2_000_000, $Wake, $Owner, $Fiber, 1, 0, 0);
      $Timers->sleep($origin - 1_000_000, $Wake, $Owner, $Fiber, 2, 0, 0);
      $Runner = new Fiber(static function () use ($Timers): void {
         $Timers->tick();
      });
      $Runner->start();
      yield assert(
         assertion: $ran === ['f1', 'f2'] && $Timers->pending === 0 && $read($Timers, 'sleepQueueTail') === 0,
         description: 'drain() inside a Fiber spills and fires queued sleeps in order — observed: ' . json_encode($ran)
      );

      // # 6. Monotonic heap compact() alongside live queued sleeps spills FIFO cleanly without duplicating or underflowing $staleMonotonic
      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $ran = [];
      $Wake = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$ran): bool {
         $ran[] = "cs{$gen}";

         return true;
      };
      $sleepIds = [];
      for ($i = 0; $i < 10; $i++) {
         $sleepIds[] = $Timers->sleep($origin - 50_000_000 + $i * 1_000, $Wake, $Owner, $Fiber, $i, 0, 0);
      }
      $deferIds = [];
      for ($i = 0; $i < 80; $i++) {
         $deferIds[] = $Timers->defer($origin - 40_000_000 + $i * 1_000, static function () use (&$ran, $i): void {
            $ran[] = "cd{$i}";
         });
      }
      // ! Keep 1 future defer alive across tick() so MonotonicTimers never empties and any staleMonotonic underflow stays observable
      $Timers->defer($origin + 60_000_000_000, static function (): void {});
      // ! Cancel 75 of 80 defers: staleMonotonic (75) > SLACK (64) and > count(MonotonicTimers) (16) -> triggers compact()
      for ($i = 0; $i < 75; $i++) {
         $Timers->cancel($deferIds[$i]);
      }
      $staleAfterCompact = $read($Timers, 'staleMonotonic');
      $queueAfterCompact = (int) $read($Timers, 'sleepQueueTail') - (int) $read($Timers, 'sleepQueueHead');
      // ! Cancel 5 spilled sleeps: staleSleep must stay 0 (proving spill() cleared 'queued') and staleMonotonic must stay exact across tick()
      for ($i = 0; $i < 5; $i++) {
         $Timers->cancel($sleepIds[$i]);
      }
      $staleSleepAfterSpillCancel = $read($Timers, 'staleSleep');
      $Timers->tick();
      $staleAfterTick = $read($Timers, 'staleMonotonic');
      yield assert(
         assertion: $queueAfterCompact === 0
            && $staleSleepAfterSpillCancel === 0
            && is_int($staleAfterCompact) && $staleAfterCompact >= 0
            && $staleAfterTick === 0
            && $Timers->pending === 1
            && count($ran) === 10
            && $ran === ['cs5', 'cs6', 'cs7', 'cs8', 'cs9', 'cd75', 'cd76', 'cd77', 'cd78', 'cd79'],
         description: 'compact() alongside live queued sleeps spills FIFO cleanly with no duplicates and non-negative $staleMonotonic — observed: '
            . json_encode([$queueAfterCompact, $staleSleepAfterSpillCancel, $staleAfterCompact, $staleAfterTick, $Timers->pending, $ran])
      );

      // # 7. mask() queued-sleep prune + spill/compact, clear() destructor re-arm, unpinned $Wake returning false, and align() both orderings
      $previous = pcntl_async_signals(true);
      try {
         $Timers = new Timers;
         $origin = (int) hrtime(true);
         $WakeNoop = static fn (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID): bool => true;
         $mIds = [];
         for ($i = 0; $i < 160; $i++) {
            $mIds[] = $Timers->sleep($origin + 60_000_000_000 + $i * 1_000, $WakeNoop, $Owner, $Fiber, $i, 0, 0);
         }
         // ! Keep $mIds[0] alive so monotonicNext stays at head 0 and staleSleep exceeds SLACK -> forces mask() prune()
         for ($i = 1; $i <= 130; $i++) {
            $Timers->cancel($mIds[$i]);
         }
         $maskPending = $Timers->pending;
         $maskStaleSleep = $read($Timers, 'staleSleep');
         $maskStaleMono = $read($Timers, 'staleMonotonic');
         $maskQueueLen = (int) $read($Timers, 'sleepQueueTail') - (int) $read($Timers, 'sleepQueueHead');

         // ! mask() spill() before compact() under async signals (mirrors #6)
         $TimersMC = new Timers;
         $mcRan = [];
         $WakeMC = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$mcRan): bool {
            $mcRan[] = "ms{$gen}";

            return true;
         };
         $mcSleeps = [];
         for ($i = 0; $i < 5; $i++) {
            $mcSleeps[] = $TimersMC->sleep($origin - 50_000_000 + $i * 1_000, $WakeMC, $Owner, $Fiber, $i, 0, 0);
         }
         $mcDefers = [];
         for ($i = 0; $i < 80; $i++) {
            $mcDefers[] = $TimersMC->defer($origin - 40_000_000 + $i * 1_000, static function () use (&$mcRan, $i): void {
               $mcRan[] = "md{$i}";
            });
         }
         $TimersMC->defer($origin + 60_000_000_000, static function (): void {});
         for ($i = 0; $i < 75; $i++) {
            $TimersMC->cancel($mcDefers[$i]);
         }
         $maskCompactQueue = (int) $read($TimersMC, 'sleepQueueTail') - (int) $read($TimersMC, 'sleepQueueHead');
         $TimersMC->cancel($mcSleeps[0]);
         $maskCompactStaleSleep = $read($TimersMC, 'staleSleep');
         $TimersMC->tick();
         $maskCompactStale = $read($TimersMC, 'staleMonotonic');
         $maskCompactCount = count($mcRan);
      }
      finally {
         pcntl_async_signals($previous);
      }

      // ! align() ordering in both directions (sleep earlier than defer, and defer earlier than sleep)
      $TimersA = new Timers;
      $origin = (int) hrtime(true);
      $sEarly = $origin + 10_000_000_000;
      $dLate = $origin + 20_000_000_000;
      $dEarlier = $origin + 5_000_000_000;
      $sId = $TimersA->sleep($sEarly, static fn (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID): bool => true, $Owner, $Fiber, 1, 0, 0);
      $TimersA->defer($dLate, static function (): void {});
      $dId = $TimersA->defer($dEarlier, static function (): void {});
      $alignDeferFirst = $TimersA->monotonic === $dEarlier;
      $TimersA->cancel($dId);
      $alignSleepNext = $TimersA->monotonic === $sEarly;
      $TimersA->cancel($sId);
      $alignLateAfterQueueEmpty = $TimersA->monotonic === $dLate && $read($TimersA, 'sleepQueueTail') === 0;

      // ! Unpinned $Wake returning false still fires subsequent due timers in the same pass
      $TimersU = new Timers;
      $origin = (int) hrtime(true);
      $uRan = [];
      $WakeFalse = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$uRan): bool {
         $uRan[] = "u{$gen}";

         return false;
      };
      $TimersU->sleep($origin - 3_000_000, $WakeFalse, $Owner, $Fiber, 1, 0, 0);
      $TimersU->sleep($origin - 2_000_000, $WakeFalse, $Owner, $Fiber, 2, 0, 0);
      $TimersU->defer($origin - 1_000_000, static function () use (&$uRan): void {
         $uRan[] = 'ud';
      });
      $TimersU->tick();

      // ! clear() whose drained destructor re-arms a sleep() keeps pending exact and clears 'queued'
      $TimersC = new Timers;
      $origin = (int) hrtime(true);
      $cRan = [];
      $WakeC = static function (object $O, Fiber $F, int $gen, int $bind, int $det, int $ID) use (&$cRan): bool {
         $cRan[] = "re{$gen}";

         return true;
      };
      $ReArmer = new class($TimersC, $origin, $WakeC, $Owner, $Fiber) {
         // * Data
         private Timers $Timers;
         private int $origin;
         private Closure $Wake;
         private object $Owner;
         /** @var Fiber<mixed,mixed,mixed,mixed> */
         private Fiber $Fiber;

         /**
          * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
          */
         public function __construct (
            Timers $Timers,
            int $origin,
            Closure $Wake,
            object $Owner,
            Fiber $Fiber,
         )
         {
            $this->Timers = $Timers;
            $this->origin = $origin;
            $this->Wake = $Wake;
            $this->Owner = $Owner;
            $this->Fiber = $Fiber;
         }
         public function __destruct ()
         {
            $this->Timers->sleep($this->origin - 1_000_000, $this->Wake, $this->Owner, $this->Fiber, 9, 0, 0);
         }
      };
      $TimersC->defer($origin + 60_000_000_000, static function () use ($ReArmer): void {
         $_ = $ReArmer;
      });
      unset($ReArmer);
      $TimersC->clear();
      $cPendingAfterClear = $TimersC->pending;
      /** @var array<int,array<string,mixed>> $cMonoMap */
      $cMonoMap = $read($TimersC, 'MonotonicTimers');
      $cQueuedCleared = true;
      foreach ($cMonoMap as $cEntry) {
         if (($cEntry[7] ?? false) === true) {
            $cQueuedCleared = false;
         }
      }
      $TimersC->tick();

      yield assert(
         assertion: $maskPending === 30
            && is_int($maskStaleSleep) && $maskStaleSleep <= 64
            && $maskQueueLen < 160
            && $maskStaleMono === 0
            && $maskCompactQueue === 0 && $maskCompactStaleSleep === 0 && $maskCompactStale === 0 && $maskCompactCount === 9
            && $alignDeferFirst
            && $alignSleepNext
            && $alignLateAfterQueueEmpty
            && $uRan === ['u1', 'u2', 'ud'] && $TimersU->pending === 0
            && $cPendingAfterClear === 1 && $cQueuedCleared && $cRan === ['re9'] && $TimersC->pending === 0,
         description: 'mask() prune + spill/compact, align() both orderings, unpinned $Wake=false continuation, and clear() destructor sleep re-arm stay exact — observed: '
            . json_encode([
               'mask' => [$maskPending, $maskStaleSleep, $maskQueueLen, $maskStaleMono, $maskCompactQueue, $maskCompactStale, $maskCompactCount],
               'align' => [$alignDeferFirst, $alignSleepNext, $alignLateAfterQueueEmpty],
               'unpinned' => [$uRan, $TimersU->pending],
               'clear' => [$cPendingAfterClear, $cQueuedCleared, $cRan, $TimersC->pending],
            ])
      );
   }
);
