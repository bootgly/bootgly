<?php

use Io\Poll\Context;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;


/**
 * `Repeating::repeat()` on the Select reactor, and on the Poll one where PHP
 * ships `Io\Poll`: recurring callbacks on a fixed monotonic grid, in the id
 * space of `defer()`, stopped with `cancel()`.
 *
 * The private `tick()` is what `loop()` calls on every iteration; sections A–G
 * and J–K drive it by hand against the real clock, H–I run the real `loop()`.
 */
return new Test(
   description: 'Select::repeat() and Poll::repeat() should run a callback on a fixed monotonic grid, skip missed periods, survive a throwing callback and stop on cancel()',
   test: new Assertions(Case: function (): Generator {
      // ! The loops this spec runs on: `Select` always, `Poll` where PHP ships `Io\Poll` (8.6+);
      //   `BOOTGLY_REQUIRE_IO_POLL=1` turns a missing `Io\Poll` into a failure
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];
      $Connections = new class implements Connections {
         public function connect (): bool
         {
            return true;
         }
      };
      // ! A sleep a signal cannot cut short
      $wait = static function (int $until): void {
         while (($left = $until - (int) hrtime(true)) > 0) {
            usleep((int) max(1, min(20_000, $left / 1_000)));
         }
      };
      $MS = 1_000_000;
      $Reporters = Throwables::$reporters;
      $Sockets = [];

      yield assert(
         assertion: class_exists(Context::class) || getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
         description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
      );

      try {
         foreach ($Loops as $Loop) {
            $name = $Loop === Poll::class ? 'Poll' : 'Select';
            // ! What the loop blocks in while it waits
            $waiter = $Loop === Poll::class ? 'Io\Poll' : 'stream_select()';
            $Reflection = new ReflectionClass($Loop);
            $tick = $Reflection->getMethod('tick');
            $TimersProp = $Loop === Poll::class ? $Reflection->getProperty('Timers') : null;
            $TimersReflection = $Loop === Poll::class ? new ReflectionClass(Timers::class) : $Reflection;
            $timersOf = static fn (Select|Poll $Target): object => $TimersProp !== null ? $TimersProp->getValue($Target) : $Target;
            $RepeatersProp = $TimersReflection->getProperty('Repeaters');
            $ScheduleProp = $TimersReflection->getProperty('Schedule');
            $StaleProp = $TimersReflection->getProperty('stale');
            $Repeaters = static fn (Select|Poll $Target): array => $RepeatersProp->getValue($timersOf($Target));
            $Schedule = static fn (Select|Poll $Target): SplMinHeap => $ScheduleProp->getValue($timersOf($Target));
            $Stale = static fn (Select|Poll $Target): int => $StaleProp->getValue($timersOf($Target));
            $reactor = static function () use (&$Connections, $Loop): Select|Poll {
               return new $Loop($Connections);
            };

            // @@ A) The capability is optional: Scheduler and Loops gained nothing
            $names = static fn (string $interface): array => array_map(
               static fn (ReflectionMethod $Method): string => $Method->getName(),
               new ReflectionClass($interface)->getMethods()
            );
            $Legacy = new class implements Loops, Scheduler {
               public function add ($Socket, int $flag, $payload): bool { return true; }
               public function del ($Socket, int $flag): bool { return true; }
               public function loop (): void {}
               public function destroy (): void {}
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool { return false; }
               public function defer (float|int $deadline, Closure $Callback): int { return 0; }
               public function cancel (int $ID): bool { return false; }
               public function interrupt (Fiber $Fiber, Throwable $Throwable): bool { return false; }
            };

            yield assert(
               assertion: $names(Scheduler::class) === ['schedule', 'defer', 'cancel', 'interrupt']
                  && $names(Loops::class) === ['add', 'del', 'loop', 'destroy']
                  && $Legacy instanceof Repeating === false
                  && $reactor() instanceof Repeating
                  && is_subclass_of(Repeating::class, Scheduler::class),
               description: "[{$name}] Scheduler and Loops keep their methods, a loop written against them stays valid and is not Repeating, {$name} is — observed: "
                  . json_encode([$names(Scheduler::class), $names(Loops::class), $Legacy instanceof Repeating])
            );

            // @@ B) Refused intervals, the resolution floor, the shared id space
            $Reactor = $reactor();
            $refused = [];
            foreach ([0.0, -1.0, NAN, INF, -INF, $Loop::HORIZON * 2] as $interval) {
               try {
                  $Reactor->repeat($interval, static function (): void {});
                  $refused[] = false;
               }
               catch (InvalidArgumentException) {
                  $refused[] = true;
               }
            }
            $deferred = $Reactor->defer(microtime(true) + 60.0, static function (): void {});
            $floor = $Reactor->repeat(0.000_000_001, static function (): void {});
            $horizon = $Reactor->repeat($Loop::HORIZON, static function (): void {});
            $monotonic = $Reactor->defer((int) hrtime(true) + 60_000_000_000, static function (): void {});
            $Set = $Repeaters($Reactor);

            yield assert(
               assertion: $refused === [true, true, true, true, true, true]
                  && count($Set) === 2
                  && [$floor, $horizon, $monotonic] === [$deferred + 1, $deferred + 2, $deferred + 3]
                  && $Set[$floor]['interval'] === (int) ($Loop::RESOLUTION * 1_000_000_000)
                  && $Set[$horizon]['interval'] === (int) ($Loop::HORIZON * 1_000_000_000),
               description: "[{$name}] zero, negative, NAN, ±INF and past-the-horizon intervals are refused and register nothing; a shorter-than-resolution one is raised to it; ids continue the defer() sequence — observed: "
                  . json_encode(['refused' => $refused, 'ids' => [$deferred, $floor, $horizon, $monotonic], 'floor' => $Set[$floor]['interval'] ?? null])
            );

            $cancelled = [$Reactor->cancel($floor), $Reactor->cancel($floor), $Reactor->cancel($horizon), $Reactor->cancel(999_999)];

            yield assert(
               assertion: $cancelled === [true, false, true, false] && $Repeaters($Reactor) === [],
               description: "[{$name}] cancel() stops a recurring timer once, and answers false for one already stopped or unknown — observed: " . json_encode($cancelled)
            );

            // @@ C) The grid: not before the interval, once per period, no drift
            $Reactor = $reactor();
            $idle = $tick->invoke($Reactor);
            $runs = 0;
            $before = (int) hrtime(true);
            $ID = $Reactor->repeat(0.05, static function () use (&$runs): void {
               $runs++;
            });
            $after = (int) hrtime(true);
            $first = $Repeaters($Reactor)[$ID]['deadline'];
            $bound = $tick->invoke($Reactor);
            $early = $runs;

            $wait($first + 2 * $MS);
            $tick->invoke($Reactor);
            $once = $runs;
            $second = $Repeaters($Reactor)[$ID]['deadline'];
            $tick->invoke($Reactor);
            $same = $runs;

            yield assert(
               assertion: $idle === null
                  && $first >= $before + 50 * $MS && $first <= $after + 50 * $MS
                  && $bound !== null && $bound > 0.0 && $bound <= 0.05
                  && $early === 0 && $once === 1 && $same === 1
                  && $second === $first + 50 * $MS,
               description: "[{$name}] no timer means no deadline; the first run is one interval after registration and bounds the selector wait; a due callback runs once per period and its next deadline is exactly one interval after the previous one — observed: "
                  . json_encode(['idle' => $idle, 'bound' => $bound, 'runs' => [$early, $once, $same], 'step' => $second - $first])
            );

            // @@ C') A shorter timer registered after a longer one becomes the nearest
            $Far = $reactor();
            $Far->repeat(30.0, static function (): void {});
            $far = $tick->invoke($Far);
            $near = 0;
            $nearID = $Far->repeat(0.02, static function () use (&$near): void {
               $near++;
            });
            $bound = $tick->invoke($Far);
            $wait($Repeaters($Far)[$nearID]['deadline'] + $MS);
            $tick->invoke($Far);
            // @ ...and once it is cancelled the far one bounds the wait again
            $Far->cancel($nearID);
            $tick->invoke($Far);
            $rest = $tick->invoke($Far);

            yield assert(
               assertion: $far !== null && $far > 29.0 && $far <= 30.0
                  && $bound !== null && $bound <= 0.02
                  && $near === 1
                  && $rest !== null && $rest > 29.0,
               description: "[{$name}] the selector wait follows the nearest recurring deadline as timers come and go — observed: "
                  . json_encode(['far' => $far, 'bound' => $bound, 'runs' => $near, 'rest' => $rest])
            );

            // @@ D) Missed periods are skipped, never replayed
            $wait($second + 3 * 50 * $MS + 10 * $MS);
            $now = (int) hrtime(true);
            $tick->invoke($Reactor);
            $late = $runs;
            $third = $Repeaters($Reactor)[$ID]['deadline'];
            $tick->invoke($Reactor);
            $burst = $runs;

            yield assert(
               assertion: $late === 2 && $burst === 2
                  && $third > $now
                  && $third - $now <= 50 * $MS
                  && ($third - $first) % (50 * $MS) === 0,
               description: "[{$name}] a run reached more than three periods late runs once, the missed ones are dropped, and the next deadline is the first point of the original grid after it — observed: "
                  . json_encode(['runs' => [$late, $burst], 'ahead_ms' => ($third - $now) / $MS, 'offgrid_ns' => ($third - $first) % (50 * $MS)])
            );
            $Reactor->cancel($ID);

            // @@ E) A callback that throws is reported and keeps its schedule
            $Reactor = $reactor();
            $Reported = [];
            Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reported): void {
               $Reported[] = [$Throwable->getMessage(), $context];
            }];
            $throws = 0;
            $ID = $Reactor->repeat(0.02, static function () use (&$throws): void {
               $throws++;
               throw new RuntimeException("boom {$throws}");
            });
            $escaped = false;
            try {
               $wait($Repeaters($Reactor)[$ID]['deadline'] + $MS);
               $tick->invoke($Reactor);
               $wait($Repeaters($Reactor)[$ID]['deadline'] + $MS);
               $tick->invoke($Reactor);
            }
            catch (Throwable) {
               $escaped = true;
            }
            // ! A reporter that itself fails must not escape either
            Throwables::$reporters = [static function (): void {
               throw new LogicException('reporter');
            }];
            try {
               $wait($Repeaters($Reactor)[$ID]['deadline'] + $MS);
               $tick->invoke($Reactor);
            }
            catch (Throwable) {
               $escaped = true;
            }
            Throwables::$reporters = $Reporters;

            yield assert(
               assertion: $escaped === false && $throws === 3
                  && $Reported === [
                     ['boom 1', ['origin' => 'loop.repeat', 'id' => $ID]],
                     ['boom 2', ['origin' => 'loop.repeat', 'id' => $ID]],
                  ]
                  && isset($Repeaters($Reactor)[$ID]),
               description: "[{$name}] a throwing callback never escapes the reactor, is reported with its origin and id, and runs again on its next period — observed: "
                  . json_encode(['escaped' => $escaped, 'throws' => $throws, 'reported' => $Reported])
            );
            $Reactor->cancel($ID);

            // @@ F) Cancelling and registering inside a callback
            $Reactor = $reactor();
            $Log = [];
            $IDs = [];
            $IDs['self'] = $Reactor->repeat(0.02, static function () use (&$Log, &$IDs, $Reactor): void {
               $Log[] = 'self';
               $Reactor->cancel($IDs['self']);
            });
            $IDs['killer'] = $Reactor->repeat(0.02, static function () use (&$Log, &$IDs, $Reactor): void {
               $Log[] = 'killer';
               // @ One that this pass has not reached yet, and one it already ran
               $Reactor->cancel($IDs['victim']);
               $Reactor->cancel($IDs['self']);
               $IDs['born'] ??= $Reactor->repeat(0.02, static function () use (&$Log): void {
                  $Log[] = 'born';
               });
            });
            $IDs['victim'] = $Reactor->repeat(0.02, static function () use (&$Log): void {
               $Log[] = 'victim';
            });
            $IDs['bystander'] = $Reactor->repeat(0.02, static function () use (&$Log): void {
               $Log[] = 'bystander';
            });
            $wait($Repeaters($Reactor)[$IDs['bystander']]['deadline'] + $MS);
            $tick->invoke($Reactor);
            $pass = $Log;
            $alive = array_keys($Repeaters($Reactor));
            $wait($Repeaters($Reactor)[$IDs['born']]['deadline'] + $MS);
            $bound = $tick->invoke($Reactor);
            $next = array_slice($Log, count($pass));

            yield assert(
               assertion: $pass === ['self', 'killer', 'bystander']
                  && $alive === [$IDs['killer'], $IDs['bystander'], $IDs['born']]
                  && $next === ['killer', 'bystander', 'born']
                  && $bound !== null && $bound <= 0.02,
               description: "[{$name}] a callback may cancel itself and others: one cancelled before its turn never runs in that pass, and one registered inside a callback first runs on a later pass — observed: "
                  . json_encode(['pass' => $pass, 'next' => $next, 'alive' => $alive])
            );

            // @@ F') The wait handed to the selector is measured after the callbacks ran
            $Reactor = $reactor();
            $Reactor->repeat(30.0, static function (): void {});
            $slowID = $Reactor->repeat(0.02, static function () use ($wait, $MS): void {
               // ! A callback that takes 15 ms of its 20 ms period
               $wait((int) hrtime(true) + 15 * $MS);
            });
            $wait($Repeaters($Reactor)[$slowID]['deadline'] + $MS);
            $bound = $tick->invoke($Reactor);
            $remaining = ($Repeaters($Reactor)[$slowID]['deadline'] - (int) hrtime(true)) / 1_000_000_000;
            // @ ...and a callback that stops its own timer leaves nothing to wait for
            $selfID = 0;
            $selfID = $Reactor->repeat(0.001, static function () use (&$selfID, $Reactor): void {
               $Reactor->cancel($selfID);
            });
            $Reactor->cancel($slowID);
            $wait($Repeaters($Reactor)[$selfID]['deadline'] + $MS);
            $tick->invoke($Reactor);
            $rest = $tick->invoke($Reactor);

            yield assert(
               assertion: $bound !== null && $bound >= 0.0 && $bound - max(0.0, $remaining) < 0.005
                  && $remaining < 0.010
                  && $rest !== null && $rest > 29.0
                  && count($Repeaters($Reactor)) === 1,
               description: "[{$name}] the wait is the time left after a slow callback returned, not before it ran, and a timer that stopped itself bounds nothing — observed: "
                  . json_encode(['bound' => $bound, 'remaining' => $remaining, 'rest' => $rest])
            );

            // @@ G) destroy() drops every recurring timer, also from a callback
            $Reactor = $reactor();
            $Log = [];
            $Reactor->repeat(0.02, static function () use (&$Log, $Reactor): void {
               $Log[] = 'destroyer';
               $Reactor->destroy();
            });
            $orphan = $Reactor->repeat(0.02, static function () use (&$Log): void {
               $Log[] = 'orphan';
            });
            $wait($Repeaters($Reactor)[$orphan]['deadline'] + $MS);
            $bound = $tick->invoke($Reactor);

            yield assert(
               assertion: $Log === ['destroyer']
                  && $Repeaters($Reactor) === []
                  && count($Schedule($Reactor)) === 0 && $Stale($Reactor) === 0
                  && $bound === null
                  && $Reactor->cancel($orphan) === false
                  && $tick->invoke($Reactor) === null,
               description: "[{$name}] destroy() leaves no recurring timer behind — the rest of the pass is skipped and a reused reactor starts with no deadline — observed: "
                  . json_encode(['log' => $Log, 'bound' => $bound])
            );

            // @@ H) The real loop with no descriptor: the timer wakes the idle sleep
            $Reactor = $reactor();
            $Stamps = [];
            $started = (int) hrtime(true);
            $Reactor->repeat(0.02, static function () use (&$Stamps, $Reactor): void {
               $Stamps[] = (int) hrtime(true);
               if (count($Stamps) === 5) {
                  $Reactor->loop = false;
               }
            });
            $Reactor->loop();
            $elapsed = ((int) hrtime(true) - $started) / $MS;
            $Reactor->destroy();

            yield assert(
               assertion: count($Stamps) === 5 && $elapsed >= 100.0 && $elapsed < 900.0,
               description: "[{$name}] an idle loop with no descriptor runs a 20 ms timer five times in about 100 ms, not on its one-second idle sleep — observed: "
                  . json_encode(['runs' => count($Stamps), 'elapsed_ms' => $elapsed])
            );

            // @@ I) The real loop blocked in the selector: the timer bounds the wait
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
               throw new RuntimeException('Could not create the socket pair.');
            }
            $Sockets[] = $pair;
            $Reactor = $reactor();
            $Reactor->loop = true;
            // ! A registered descriptor that never becomes readable: without a
            //   deadline the selector would block on it forever
            $Reactor->add($pair[0], $Loop::EVENT_READ, null);
            $Stamps = [];
            $started = (int) hrtime(true);
            $ID = $Reactor->repeat(0.02, static function () use (&$Stamps, $Reactor): void {
               $Stamps[] = (int) hrtime(true);
               if (count($Stamps) === 5) {
                  $Reactor->loop = false;
               }
            });
            $due = $Repeaters($Reactor)[$ID]['deadline'];
            $Reactor->loop();
            $elapsed = ((int) hrtime(true) - $started) / $MS;
            $Gaps = [];
            // ! One run per period: run k never comes before grid point k — a
            //   late wakeup may shorten a gap, never pull a run ahead of its point
            $ahead = 0;
            foreach ($Stamps as $index => $stamp) {
               if ($index > 0) {
                  $Gaps[] = ($stamp - $Stamps[$index - 1]) / $MS;
               }
               if ($stamp < $due + $index * 20 * $MS) {
                  $ahead++;
               }
            }
            $Reactor->destroy();

            yield assert(
               assertion: count($Stamps) === 5 && $elapsed >= 100.0 && $elapsed < 900.0
                  && $ahead === 0,
               description: "[{$name}] a loop blocked in {$waiter} on an idle descriptor wakes for a 20 ms timer five times in about 100 ms, one run per period — observed: "
                  . json_encode(['runs' => count($Stamps), 'elapsed_ms' => $elapsed, 'gaps_ms' => $Gaps])
            );

            // @@ J) A pass costs what is due, not what is waiting
            // ! 3000 timers whose first runs are spread over 300 ms, as streams
            //   opened at different instants are: about one wakeup per timer.
            //   A pass that walked every timer would burn the whole window —
            //   millions of visits; one that pops only the due ones needs a few
            //   milliseconds of CPU.
            $Reactor = $reactor();
            $runs = 0;
            $Order = [];
            for ($index = 0; $index < 3_000; $index++) {
               $Reactor->repeat(0.2 + $index * 0.000_1, static function () use (&$runs, &$Order, $index): void {
                  // ! Order of the first runs only: an early timer is due again
                  //   before a late one first runs
                  static $first = true;
                  $runs++;
                  if ($first) {
                     $first = false;
                     $Order[] = $index;
                  }
               });
            }
            $Usage = getrusage();
            $started = (int) hrtime(true);
            // ! Until the last timer first ran — about 500 ms — capped at 2 s
            while (count($Order) < 3_000 && (int) hrtime(true) - $started < 2_000 * $MS) {
               $pause = $tick->invoke($Reactor);
               if ($pause !== null && $pause > 0.0) {
                  usleep((int) min(2_000, $pause * 1_000_000));
               }
            }
            $Spent = getrusage();
            $CPU = ($Spent['ru_utime.tv_sec'] - $Usage['ru_utime.tv_sec'])
               + ($Spent['ru_utime.tv_usec'] - $Usage['ru_utime.tv_usec']) / 1_000_000
               + ($Spent['ru_stime.tv_sec'] - $Usage['ru_stime.tv_sec'])
               + ($Spent['ru_stime.tv_usec'] - $Usage['ru_stime.tv_usec']) / 1_000_000;
            $Reactor->destroy();

            yield assert(
               assertion: $runs >= 3_000 && $Order === range(0, 2_999) && $CPU < 0.25,
               description: "[{$name}] 3000 timers with staggered deadlines each run, in deadline order, for a CPU cost that follows the runs — observed: "
                  . json_encode(['runs' => $runs, 'ordered' => $Order === range(0, 2_999), 'cpu_s' => round($CPU, 3)])
            );

            // @@ K) Stopped timers leave nothing behind that grows or wakes the reactor
            $Reactor = $reactor();
            $IDs = [];
            $Ran = [];
            for ($index = 0; $index < 200; $index++) {
               $IDs[$index] = $Reactor->repeat(0.5 + $index * 0.000_01, static function () use (&$Ran, $index): void {
                  $Ran[] = $index;
               });
            }
            // @ Stop three of every four: the heap sheds their entries once they
            //   outnumber the timers alive
            $Sizes = [];
            foreach ($IDs as $index => $ID) {
               if ($index % 4 !== 0) {
                  $Reactor->cancel($ID);
                  $Sizes[] = count($Schedule($Reactor));
               }
            }
            $alive = count($Repeaters($Reactor));
            $kept = count($Schedule($Reactor));
            $counted = $Stale($Reactor);
            // @ Nothing is due yet — a rebuilt heap kept every deadline
            $tick->invoke($Reactor);
            $early = count($Ran);
            // @ Every deadline passes: the leftovers surface and are dropped
            $wait(max(array_column($Repeaters($Reactor), 'deadline')) + 1 * $MS);
            $tick->invoke($Reactor);
            $settled = [count($Schedule($Reactor)), $Stale($Reactor)];
            // @ Stop the rest: the last timer takes the heap with it
            foreach ($IDs as $index => $ID) {
               if ($index % 4 === 0) {
                  $Reactor->cancel($ID);
               }
            }

            yield assert(
               // ? 200 entries until the leftovers (101) outnumber the timers
               //   alive (99): rebuilt to 99, then 49 more cancels leave 49 behind
               assertion: $alive === 50 && max($Sizes) === 200 && $kept === 99 && $counted === 49
                  && $early === 0 && $settled === [50, 0]
                  && $Ran === range(0, 196, 4)
                  && count($Schedule($Reactor)) === 0 && $Stale($Reactor) === 0
                  && $tick->invoke($Reactor) === null,
               description: "[{$name}] cancelling 150 of 200 timers rebuilds the heap once the leftovers outnumber the timers alive and counts the rest; the leftovers are dropped as they surface; the 50 survivors run once each, on time and in deadline order; the last cancel leaves an empty heap with no deadline — observed: "
                  . json_encode(['alive' => $alive, 'heap_peak' => max($Sizes), 'heap_after_cancels' => $kept, 'counted' => $counted, 'early' => $early, 'settled' => $settled, 'ran' => count($Ran), 'heap_after_all' => count($Schedule($Reactor))])
            );

            // @ A stopped timer that was the nearest is dropped by the next pass,
            //   which waits for the one behind it
            $Reactor = $reactor();
            $near = $Reactor->repeat(0.05, static function (): void {});
            $next = $Reactor->repeat(0.06, static function (): void {});
            $far = $Reactor->repeat(0.5, static function (): void {});
            $Reactor->cancel($near);
            $Reactor->cancel($next);
            // ! A handful of leftovers is not worth a rebuild, even when they
            //   outnumber the timers alive
            $before = [count($Schedule($Reactor)), $Stale($Reactor)];
            $pause = $tick->invoke($Reactor);
            $after = [count($Schedule($Reactor)), $Stale($Reactor)];
            $Reactor->destroy();

            yield assert(
               assertion: $before === [3, 2]
                  && $pause !== null && $pause > 0.3 && $pause <= 0.5 && $after === [1, 0],
               description: "[{$name}] two stopped timers ahead of the one alive stay in the heap until the next pass, which drops them and waits for the timer alive — observed: "
                  . json_encode(['before' => $before, 'wait' => $pause, 'after' => $after])
            );

            // @ destroy() forgets the leftovers with the timers
            $Reactor = $reactor();
            $near = $Reactor->repeat(0.05, static function (): void {});
            $next = $Reactor->repeat(0.06, static function (): void {});
            $Reactor->repeat(0.5, static function (): void {});
            $Reactor->cancel($near);
            $Reactor->cancel($next);
            $held = [count($Schedule($Reactor)), $Stale($Reactor)];
            $Reactor->destroy();
            $dropped = [count($Repeaters($Reactor)), count($Schedule($Reactor)), $Stale($Reactor)];

            yield assert(
               assertion: $held === [3, 2] && $dropped === [0, 0, 0],
               description: "[{$name}] destroy() with stopped timers still in the heap leaves no timer, no heap entry and no leftover count — observed: "
                  . json_encode(['held' => $held, 'dropped' => $dropped])
            );

            // @@ L) Slack: the timers of one slack share their grid points, so
            //    they come due in one pass
            $Reactor = $reactor();
            $quantum = 50 * $MS;
            $interval = 200 * $MS;
            // ! Start right after a point of the slack's grid: the six
            //   registrations below all fall inside the same quantum
            $wait((intdiv((int) hrtime(true), $quantum) + 1) * $quantum + $MS);
            $runs = 0;
            $IDs = [];
            $anchored = [];
            $before = (int) hrtime(true);
            for ($timer = 0; $timer < 6; $timer++) {
               $IDs[] = $Reactor->repeat(0.2, static function () use (&$runs): void {
                  $runs++;
               }, 0.05);
               $anchored[] = $Reactor->repeat(0.2, static function (): void {});
            }
            $after = (int) hrtime(true);
            $Set = $Repeaters($Reactor);
            $shared = array_values(array_unique(array_map(static fn (int $ID): int => $Set[$ID]['deadline'], $IDs)));
            $apart = count(array_unique(array_map(static fn (int $ID): int => $Set[$ID]['deadline'], $anchored)));
            foreach ($anchored as $ID) {
               $Reactor->cancel($ID);
            }
            $first = $shared[0] ?? 0;
            $wait($first);
            $tick->invoke($Reactor);
            $together = $runs;
            $Set = $Repeaters($Reactor);
            $moved = array_values(array_unique(array_map(static fn (int $ID): int => $Set[$ID]['deadline'], $IDs)));
            $Reactor->destroy();

            yield assert(
               assertion: count($shared) === 1
                  && $first % $quantum === 0
                  && $first >= $before + $interval && $first < $after + $interval + $quantum
                  && $apart === 6
                  && $together === 6
                  && $moved === [$first + $interval],
               description: "[{$name}] six timers of one slack share one deadline — on the grid of the slack, not before the interval and less than one slack late — where six without it have six; one pass runs them all and the next run is one interval later — observed: "
                  . json_encode(['shared' => count($shared), 'onGrid' => $first % $quantum, 'late' => ($first - $before - $interval) / $MS, 'apart' => $apart, 'together' => $together, 'moved' => count($moved)])
            );

            $Reactor = $reactor();
            $refused = [];
            foreach ([-1.0, NAN, INF, -INF] as $slack) {
               try {
                  $Reactor->repeat(0.05, static function (): void {}, $slack);
                  $refused[] = false;
               }
               catch (InvalidArgumentException) {
                  $refused[] = true;
               }
            }
            $registered = count($Repeaters($Reactor));
            // ! Above the interval it is the interval; below the resolution, the
            //   resolution; zero keeps the anchor at registration
            $wide = $Reactor->repeat(0.05, static function (): void {}, 5.0);
            // ! A finite slack too long to count in nanoseconds is the interval too
            $huge = $Reactor->repeat(0.05, static function (): void {}, 1e12);
            $latest = (int) hrtime(true) + 2 * 50 * $MS;
            $fine = $Reactor->repeat(0.05, static function (): void {}, 0.000_000_001);
            $before = (int) hrtime(true);
            $none = $Reactor->repeat(0.05, static function (): void {}, 0.0);
            $after = (int) hrtime(true);
            $Set = $Repeaters($Reactor);
            $Reactor->destroy();

            yield assert(
               assertion: $refused === [true, true, true, true] && $registered === 0
                  && $Set[$wide]['deadline'] % (50 * $MS) === 0 && $Set[$wide]['deadline'] <= $latest
                  && $Set[$huge]['deadline'] % (50 * $MS) === 0 && $Set[$huge]['deadline'] <= $latest
                  && $Set[$fine]['deadline'] % (int) ($Loop::RESOLUTION * 1_000_000_000) === 0
                  && $Set[$none]['deadline'] >= $before + 50 * $MS && $Set[$none]['deadline'] <= $after + 50 * $MS,
               description: "[{$name}] a negative, NAN or infinite slack is refused and registers nothing; one above the interval is the interval, one below the resolution is the resolution, zero keeps the grid anchored at registration — observed: "
                  . json_encode(['refused' => $refused, 'registered' => $registered, 'wide' => $Set[$wide]['deadline'] % (50 * $MS), 'fine' => $Set[$fine]['deadline'] % 1_000_000])
            );

            // @@ M) A one-shot cancelled by a callback of the same pass does not
            //    run, in either clock domain
            $Reactor = $reactor();
            $ran = [];
            $answers = [];
            $second = 0;
            $due = microtime(true) - 0.001;
            $Reactor->defer($due, static function () use (&$ran, &$answers, &$second, $Reactor): void {
               $ran[] = 'wall first';
               $answers[] = $Reactor->cancel($second);
            });
            $second = $Reactor->defer($due, static function () use (&$ran): void {
               $ran[] = 'wall second';
            });
            $tick->invoke($Reactor);
            $fourth = 0;
            $due = (int) hrtime(true) - 1_000;
            $Reactor->defer($due, static function () use (&$ran, &$answers, &$fourth, $Reactor): void {
               $ran[] = 'monotonic first';
               $answers[] = $Reactor->cancel($fourth);
            });
            $fourth = $Reactor->defer($due, static function () use (&$ran): void {
               $ran[] = 'monotonic second';
            });
            $tick->invoke($Reactor);
            $idle = $tick->invoke($Reactor);
            $Reactor->destroy();

            yield assert(
               assertion: $ran === ['wall first', 'monotonic first'] && $answers === [true, true] && $idle === null,
               description: "[{$name}] a one-shot that an earlier callback of the same pass cancelled does not run, on the wall clock and on the monotonic one, and cancel() answered true — observed: "
                  . json_encode(['ran' => $ran, 'answers' => $answers, 'idle' => $idle])
            );

            // @@ L) The due instant: each run receives the grid point it was due at
            $Reactor = $reactor();
            $Runs = [];
            $ID = 0;
            $ID = $Reactor->repeat(0.02, static function (int $due) use (&$Runs, &$ID, $Reactor, $Repeaters, $wait, $MS): void {
               $Runs[] = [$due, (int) hrtime(true)];
               // ! The first run holds its pass 15 ms past the next grid point,
               //   already committed before the callback runs
               if (count($Runs) === 1) {
                  $wait($Repeaters($Reactor)[$ID]['deadline'] + 15 * $MS);
               }
            });
            $first = $Repeaters($Reactor)[$ID]['deadline'];
            // ! The loop reaches the first point 50 ms (2.5 periods) late
            $wait($first + 50 * $MS);
            $tick->invoke($Reactor);
            // ! Scheduled from the pass's clock, before the first run held it
            $second = $Repeaters($Reactor)[$ID]['deadline'];
            $tick->invoke($Reactor);
            $Reactor->destroy();

            yield assert(
               assertion: count($Runs) === 2
                  && $Runs[0][0] === $first && $Runs[0][1] - $Runs[0][0] >= 50 * $MS
                  && $Runs[1][0] === $second && $second > $first + 50 * $MS
                  && ($second - $first) % (20 * $MS) === 0
                  && $Runs[1][1] - $Runs[1][0] >= 15 * $MS,
               description: "[{$name}] a late run receives the grid point it was due at, and the run after a pass held past the next point receives that point — observed: "
                  . json_encode([
                     'runs' => count($Runs),
                     'lates_ms' => array_map(static fn (array $Run): float => ($Run[1] - $Run[0]) / $MS, $Runs),
                     'second_offset_ms' => ($second - $first) / $MS,
                  ])
            );
         }
      }
      finally {
         Throwables::$reporters = $Reporters;
         foreach ($Sockets as $pair) {
            fclose($pair[0]);
            fclose($pair[1]);
         }
      }
   })
);
