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
   description: 'ACI\Events\Timers keeps one-shots in min-heaps: deadline order, FIFO ties, the pass watermark, mid-pass cancel/clear, incremental compaction closed by cancels and ticks, held entries across suspended passes, FiberExit-safe restore, no re-entry mid heap change and exact pass gates',
   test: function () {
      // ! Reflection on the heap internals the policy is about
      $Heap = static function (Timers $Timers, string $property): SplMinHeap {
         /** @var SplMinHeap<array{float|int,int}> $Schedule */
         $Schedule = new ReflectionProperty(Timers::class, $property)->getValue($Timers);

         return $Schedule;
      };
      $read = static function (Timers $Timers, string $property): int {
         /** @var int $value */
         $value = new ReflectionProperty(Timers::class, $property)->getValue($Timers);

         return $value;
      };
      $live = static function (Timers $Timers, string $property): int {
         /** @var array<int,mixed> $Map */
         $Map = new ReflectionProperty(Timers::class, $property)->getValue($Timers);

         return count($Map);
      };

      // # 1. Out-of-order deadlines fire in deadline order, ties in registration order
      foreach (['wall', 'monotonic'] as $domain) {
         $Timers = new Timers;
         $ran = [];
         $base = $domain === 'wall' ? microtime(true) - 10.0 : (int) hrtime(true) - 10_000_000_000;
         $slots = range(0, 199);
         mt_srand(20261215);
         shuffle($slots);
         foreach ($slots as $slot) {
            $deadline = $domain === 'wall'
               ? $base + $slot * 0.001
               : $base + $slot * 1_000_000;
            $Timers->defer($deadline, static function () use (&$ran, $slot): void {
               $ran[] = $slot;
            });
         }
         // ! Three ties at one deadline, registered after the rest
         $tie = $domain === 'wall' ? $base + 300.0 * 0.001 : $base + 300 * 1_000_000;
         foreach (['a', 'b', 'c'] as $label) {
            $Timers->defer($tie, static function () use (&$ran, $label): void {
               $ran[] = $label;
            });
         }

         $wait = $Timers->tick();
         $expected = [...range(0, 199), 'a', 'b', 'c'];
         yield assert(
            assertion: $ran === $expected && $wait === null && $Timers->pending === 0,
            description: "{$domain}: 200 shuffled deadlines fire sorted, a 3-way tie fires FIFO, nothing is left — first: "
               . json_encode(array_slice($ran, 0, 5))
         );
      }

      // # 2. The pass watermark: a due timer armed by a callback waits for the next tick
      $Timers = new Timers;
      $ran = [];
      $held = (int) hrtime(true) - 5_000_000_000;
      $Timers->defer((int) hrtime(true) - 1_000, static function () use ($Timers, &$ran, $held): void {
         $ran[] = 'first';
         $Timers->defer($held, static function () use (&$ran): void {
            $ran[] = 'held';
         });
      });
      $Timers->defer((int) hrtime(true) + 60_000_000_000, static function () use (&$ran): void {
         $ran[] = 'far';
      });
      $wait = $Timers->tick();
      $afterPass = $ran;
      $monotonicAfterPass = $Timers->monotonic;
      $Timers->tick();
      yield assert(
         assertion: $afterPass === ['first']
            && $wait === 0.0
            && $monotonicAfterPass === $held
            && $ran === ['first', 'held']
            && $Timers->pending === 1,
         description: 'monotonic: a past deadline armed mid-pass is held for the next tick, bounds the wait at 0 and is the exact $monotonic — observed: '
            . json_encode(['after' => $afterPass, 'wait' => $wait, 'monotonic' => $monotonicAfterPass === $held, 'ran' => $ran])
      );

      $Timers = new Timers;
      $ran = [];
      $Timers->defer(microtime(true) - 1.0, static function () use ($Timers, &$ran): void {
         $ran[] = 'first';
         $Timers->defer(microtime(true) - 5.0, static function () use (&$ran): void {
            $ran[] = 'held';
         });
      });
      $wait = $Timers->tick();
      $afterPass = $ran;
      $Timers->tick();
      yield assert(
         assertion: $afterPass === ['first'] && $wait === 0.0 && $ran === ['first', 'held'] && $Timers->pending === 0,
         description: 'wall: a past deadline armed mid-pass is held for the next tick and bounds the wait at 0 — observed: '
            . json_encode(['after' => $afterPass, 'wait' => $wait, 'ran' => $ran])
      );

      // # 3. Mid-pass cancel and clear
      $Timers = new Timers;
      $ran = [];
      $later = 0;
      $Timers->defer((int) hrtime(true) - 2_000, static function () use ($Timers, &$ran, &$later): void {
         $ran[] = 'canceller';
         $ran[] = $Timers->cancel($later) ? 'cancelled' : 'missed';
      });
      $later = $Timers->defer((int) hrtime(true) - 1_000, static function () use (&$ran): void {
         $ran[] = 'later';
      });
      $Timers->tick();
      yield assert(
         assertion: $ran === ['canceller', 'cancelled'] && $Timers->pending === 0 && $Timers->monotonic === 0,
         description: 'a due timer cancelled by an earlier callback of the same pass never runs — observed: ' . json_encode($ran)
      );

      $Timers = new Timers;
      $ran = [];
      $Timers->defer(microtime(true) - 3.0, static function () use ($Timers, &$ran): void {
         $ran[] = 'clearer';
         $Timers->clear();
      });
      $Timers->defer(microtime(true) - 2.0, static function () use (&$ran): void {
         $ran[] = 'wall-after';
      });
      $Timers->defer((int) hrtime(true) - 1_000, static function () use (&$ran): void {
         $ran[] = 'mono-after';
      });
      $wait = $Timers->tick();
      yield assert(
         assertion: $ran === ['clearer']
            && $wait === null
            && $Timers->pending === 0
            && $Heap($Timers, 'WallSchedule')->isEmpty()
            && $Heap($Timers, 'MonotonicSchedule')->isEmpty(),
         description: 'clear() from a callback stops the pass and leaves both heaps empty — observed: ' . json_encode($ran)
      );

      // # 4. Lazy deletion stays bounded: heap = live + stale, a rebuild sheds the stale
      foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic']] as [$domain, $map, $heap, $stale]) {
         $Timers = new Timers;
         $IDs = [];
         for ($i = 0; $i < 200; $i++) {
            $deadline = $domain === 'wall' ? microtime(true) + 60.0 + $i : (int) hrtime(true) + 60_000_000_000 + $i;
            $IDs[] = $Timers->defer($deadline, static function (): void {});
         }
         $invariant = true;
         $rebuilt = false;
         $peak = 0;
         foreach ($IDs as $index => $ID) {
            if ($index % 4 === 0) {
               continue;
            }
            $Timers->cancel($ID);
            $count = $Heap($Timers, $heap)->count();
            $invariant = $invariant && $count === $live($Timers, $map) + $read($Timers, $stale);
            $rebuilt = $rebuilt || $count < $peak;
            $peak = max($peak, $count);
         }
         yield assert(
            assertion: $invariant
               && $rebuilt
               && $live($Timers, $map) === 50
               && $Heap($Timers, $heap)->count() < 200
               && $read($Timers, $stale) <= max(64, $live($Timers, $map))
               && $Timers->pending === 50,
            description: "{$domain}: cancelling 150 of 200 keeps heap = live + stale, rebuilds once the stale outnumber the live and leaves "
               . $Heap($Timers, $heap)->count() . ' entries for 50 live'
         );
      }

      // # 5. A rebuild during a pass does not duplicate the held entries
      // ! heap = live + stale, with the stale never negative: a duplicated or
      //   double-counted entry breaks it at once
      $balanced = static function (Timers $Timers, string $map, string $heap, string $stale) use ($Heap, $read, $live): bool {
         return $Heap($Timers, $heap)->count() === $live($Timers, $map) + $read($Timers, $stale)
            && $read($Timers, $stale) >= 0;
      };
      // ! A swapped-in heap must hold every live timer: the books balance by construction there
      $covers = static function (Timers $Timers, string $map, string $heap) use ($Heap): bool {
         /** @var array<int,mixed> $Map */
         $Map = new ReflectionProperty(Timers::class, $map)->getValue($Timers);
         $Present = [];
         foreach (clone $Heap($Timers, $heap) as [$deadline, $ID]) {
            $Present[$ID] = true;
         }

         return array_diff_key($Map, $Present) === [];
      };
      foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic']] as [$domain, $map, $heap, $stale]) {
         foreach ([false, true] as $async) {
            $Timers = new Timers;
            $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
            $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
            $ran = [];
            // ! One far live timer: the map never empties, so nothing resets the books
            $Timers->defer($at(120_000), static function (): void {});
            $victims = [];
            for ($i = 0; $i < 150; $i++) {
               $victims[] = $Timers->defer($at(60_000 + $i), static function (): void {});
            }
            $Timers->defer($at(-3), static function () use ($Timers, &$ran, $at): void {
               $ran[] = 'armer';
               // ! Sorts before the compactor: held aside before the rebuild runs
               $Timers->defer($at(-9), static function () use (&$ran): void {
                  $ran[] = 'held';
               });
            });
            $shrunk = 0;
            $Timers->defer($at(-1), static function () use ($Timers, &$ran, $victims, $Heap, $heap, &$shrunk, $async): void {
               $ran[] = 'compactor';
               $previous = pcntl_async_signals($async);
               // ! Latest first: the live heap top hides the stale from align(),
               //   so only a rebuild can shed them
               foreach (array_reverse($victims) as $ID) {
                  $Timers->cancel($ID);
               }
               pcntl_async_signals($previous);
               $shrunk = $Heap($Timers, $heap)->count();
            });
            $Timers->tick();
            $afterPass = $balanced($Timers, $map, $heap, $stale);
            $Timers->tick();
            $Timers->tick();
            $heldRuns = count(array_keys($ran, 'held', true));
            $mode = $async ? 'async signals' : 'sync signals';
            yield assert(
               assertion: $ran === ['armer', 'compactor', 'held']
                  && $shrunk < 150
                  && $heldRuns === 1
                  && $afterPass
                  && $balanced($Timers, $map, $heap, $stale)
                  && $Timers->pending === 1,
               description: "{$domain} ({$mode}): an entry held aside while a callback rebuilds the heap fires exactly once and the books balance — observed: "
                  . json_encode(['ran' => $ran, 'heap' => $shrunk, 'afterPass' => $afterPass])
            );
         }
      }

      // # 5b. A held entry cancelled mid-pass is uncounted, never re-inserted
      foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic']] as [$domain, $map, $heap, $stale]) {
         $Timers = new Timers;
         $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
         $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
         $ran = [];
         $held = 0;
         $Timers->defer($at(120_000), static function (): void {});
         $Timers->defer($at(-3), static function () use ($Timers, &$ran, &$held, $at): void {
            $ran[] = 'armer';
            $held = $Timers->defer($at(-9), static function () use (&$ran): void {
               $ran[] = 'held';
            });
         });
         $Timers->defer($at(-1), static function () use ($Timers, &$ran, &$held): void {
            $ran[] = $Timers->cancel($held) ? 'cancelled' : 'missed';
         });
         $Timers->tick();
         $Timers->tick();
         yield assert(
            assertion: $ran === ['armer', 'cancelled']
               && $balanced($Timers, $map, $heap, $stale)
               && $Heap($Timers, $heap)->count() === 1
               && $Timers->pending === 1,
            description: "{$domain}: a held entry cancelled before the pass ends never runs and leaves no stale behind — observed: "
               . json_encode(['ran' => $ran, 'heap' => $Heap($Timers, $heap)->count(), 'stale' => $read($Timers, $stale)])
         );
      }

      // # 5c. A pass that empties the map drops a held entry cancelled before
      foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic']] as [$domain, $map, $heap, $stale]) {
         $Timers = new Timers;
         $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
         $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
         $ran = [];
         $held = 0;
         $Timers->defer($at(-5), static function () use ($Timers, &$ran, &$held, $at): void {
            $ran[] = 'armer';
            $held = $Timers->defer($at(-9), static function () use (&$ran): void {
               $ran[] = 'held';
            });
         });
         $Timers->defer($at(-3), static function () use ($Timers, &$ran, &$held): void {
            $ran[] = $Timers->cancel($held) ? 'cancelled' : 'missed';
         });
         // ! The last live timer: firing it empties the map mid-pass
         $Timers->defer($at(-1), static function () use (&$ran): void {
            $ran[] = 'last';
         });
         $Timers->tick();
         $Timers->tick();
         yield assert(
            assertion: $ran === ['armer', 'cancelled', 'last']
               && $balanced($Timers, $map, $heap, $stale)
               && $Heap($Timers, $heap)->isEmpty()
               && $Timers->pending === 0,
            description: "{$domain}: emptying the map mid-pass drops a held entry cancelled earlier, with no stale left — observed: "
               . json_encode(['ran' => $ran, 'stale' => $read($Timers, $stale)])
         );
      }

      // # 5d. Cancelling the nearest of tied deadlines keeps $monotonic exact
      $Timers = new Timers;
      $origin = (int) hrtime(true);
      $first = $Timers->defer($origin + 60_000_000_000, static function (): void {});
      $Timers->defer($origin + 60_000_000_000, static function (): void {});
      $Timers->defer($origin + 90_000_000_000, static function (): void {});
      $Timers->cancel($first);
      $tied = $Timers->monotonic;
      $Timers->cancel($first + 1);
      $after = $Timers->monotonic;
      yield assert(
         assertion: $tied === $origin + 60_000_000_000 && $after === $origin + 90_000_000_000,
         description: 'cancelling the top of a tie keeps $monotonic on the tie, cancelling the tie moves it to the next deadline — observed: '
            . json_encode(['tied' => $tied - $origin, 'after' => $after - $origin])
      );

      // # 6. Scale: 10k armed, 5 due — only the due fire, in order, and the bound is exact
      $Timers = new Timers;
      $ran = [];
      $now = (int) hrtime(true);
      mt_srand(10_000);
      $nearest = PHP_INT_MAX;
      for ($i = 0; $i < 10_000; $i++) {
         $deadline = $now + 60_000_000_000 + mt_rand(0, 1_000_000_000);
         $nearest = min($nearest, $deadline);
         $Timers->defer($deadline, static function (): void {});
      }
      foreach ([5, 3, 1, 4, 2] as $order) {
         $Timers->defer($now - $order * 1_000, static function () use (&$ran, $order): void {
            $ran[] = $order;
         });
      }
      $wait = $Timers->tick();
      yield assert(
         assertion: $ran === [5, 4, 3, 2, 1]
            && $Timers->pending === 10_000
            && $Timers->monotonic === $nearest
            && $wait !== null && $wait > 59.0 && $wait <= 61.1,
         description: '10k armed + 5 due: the 5 fire earliest-first, 10k stay, $monotonic is the exact nearest deadline — observed: '
            . json_encode(['ran' => $ran, 'pending' => $Timers->pending, 'wait' => $wait])
      );

      // # 7. A pass unwound by FiberExit restores the held entries and drops the running one
      $Timers = new Timers;
      $ran = [];
      $guards = 0;
      $origin = (int) hrtime(true);
      $Timers->defer($origin - 3_000, static function () use ($Timers, &$ran, $origin): void {
         $ran[] = 'armer';
         $Timers->defer($origin - 9_000, static function () use (&$ran): void {
            $ran[] = 'held';
         });
      });
      $Timers->defer($origin - 2_000, static function () use (&$ran): void {
         $ran[] = 'suspender';
         Fiber::suspend();
         $ran[] = 'never';
      });
      $Timers->defer($origin - 1_000, static function () use (&$ran): void {
         $ran[] = 'after';
      });
      $Fiber = new Fiber(static function () use ($Timers, &$guards): void {
         $Timers->tick(null, static function () use (&$guards): void {
            $guards++;
         });
      });
      $Fiber->start();
      $suspended = $Fiber->isSuspended();
      $pendingSuspended = $Timers->pending;
      // @ Destroy the suspended Fiber: its frames unwind through `finally` only
      $Fiber = null;
      $pendingUnwound = $Timers->pending;
      // ! Two guards per callback dropped in a Fiber: the armer's and the unwound suspender's
      $guardsUnwound = $guards;
      $Timers->tick();
      yield assert(
         assertion: $suspended
            && $pendingSuspended === 2
            && $pendingUnwound === 2
            && $guardsUnwound === 4
            && $ran === ['armer', 'suspender', 'held', 'after']
            && $Timers->pending === 0
            && $Heap($Timers, 'MonotonicSchedule')->isEmpty(),
         description: 'FiberExit mid-pass: the held entry is restored, the suspended callback is dropped under its guard, the next tick runs the rest in order — observed: '
            . json_encode(['ran' => $ran, 'suspended' => $pendingSuspended, 'unwound' => $pendingUnwound, 'guards' => $guardsUnwound])
      );

      // # 8. A rebuild is incremental: no cancel copies more than one stride
      $Shadow = static function (Timers $Timers, string $property): null|SplMinHeap {
         /** @var null|SplMinHeap<array{float|int,int}> $Rebuilt */
         $Rebuilt = new ReflectionProperty(Timers::class, $property)->getValue($Timers);

         return $Rebuilt;
      };
      /** @var int $stride */
      $stride = new ReflectionClassConstant(Timers::class, 'STRIDE')->getValue();
      foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall', 'WallShadow'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic', 'MonotonicShadow']] as [$domain, $map, $heap, $stale, $shadow]) {
         $Timers = new Timers;
         $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
         $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
         $fired = [];
         $Entries = [];
         $arm = static function (int $label, float|int $deadline) use ($Timers, &$fired, &$Entries): void {
            $Entries[$label] = [$deadline, $Timers->defer($deadline, static function () use (&$fired, $label): void {
               $fired[] = $label;
            })];
         };
         $due = static function () use (&$Entries, $at): array {
            $Due = array_filter($Entries, static fn (array $Entry): bool => $Entry[0] < $at(0));
            uasort($Due, static fn (array $A, array $B): int => [$A[0], $A[1]] <=> [$B[0], $B[1]]);

            return array_keys($Due);
         };
         mt_srand(808);
         // ! Even labels due on 64 shared deadlines (ties everywhere), odd ones far ahead
         for ($label = 0; $label < 3000; $label++) {
            $arm($label, $label % 2 === 0 ? $at(-1 - mt_rand(0, 63)) : $at(600_000 + mt_rand(0, 63)));
         }
         $victims = array_keys($Entries);
         shuffle($victims);
         $victims = array_slice($victims, 0, 2400);
         $copiedMax = 0;
         $spanned = false;
         $swaps = 0;
         $books = true;
         $next = 3000;
         $midTick = null;
         foreach ($victims as $index => $victim) {
            // @ A timer armed while a rebuild is open must land in the rebuilt heap
            if ($index % 50 === 49) {
               $arm($next++, $at(-1 - mt_rand(0, 63)));
            }
            if (isset($Entries[$victim]) === false) {
               continue;
            }
            $Before = $Heap($Timers, $heap);
            $open = $Shadow($Timers, $shadow);
            $copiedBefore = $open?->count() ?? 0;
            $Timers->cancel($Entries[$victim][1]);
            unset($Entries[$victim]);
            $After = $Heap($Timers, $heap);
            $Open = $Shadow($Timers, $shadow);
            if ($After !== $Before) {
               $swaps++;
               $copied = $After->count() - $copiedBefore;
               $books = $books && $covers($Timers, $map, $heap);
            }
            else {
               $copied = $Open === null ? 0 : $Open->count() - $copiedBefore;
            }
            $copiedMax = max($copiedMax, $copied);
            $spanned = $spanned || ($open !== null && $Open !== null);
            $books = $books && $balanced($Timers, $map, $heap, $stale);
            // @ Once, mid-rebuild: arm the nearest far timer (only `defer()` can put it
            //   in the rebuilt heap), then fire every due timer under the walk's feet
            if ($Open !== null && $midTick === null) {
               $arm($next++, $at(500_000));
               $books = $books && $balanced($Timers, $map, $heap, $stale);
               $expected = $due();
               $fired = [];
               $Timers->tick();
               $midTick = $fired === $expected && $Shadow($Timers, $shadow) !== null;
               $Entries = array_diff_key($Entries, array_flip($expected));
               $books = $books && $balanced($Timers, $map, $heap, $stale);
            }
         }
         $expected = $due();
         $fired = [];
         $Timers->tick();
         $remaining = $Timers->pending === count($Entries) - count($expected);
         $nearest = min(array_column(array_diff_key($Entries, array_flip($expected)), 0));
         $exact = $domain === 'wall' || $Timers->monotonic === $nearest;
         yield assert(
            assertion: $copiedMax <= $stride
               && $copiedMax > 0
               && $spanned
               && $swaps >= 2
               && $midTick === true
               && $books
               && $fired === $expected
               && $remaining
               && $exact,
            description: "{$domain}: 2400 cancels of 3000 rebuild the heap in strides of at most {$stride}; timers armed or fired mid-rebuild keep their order and the far ones stay exact — observed: "
               . json_encode(['copiedMax' => $copiedMax, 'spanned' => $spanned, 'swaps' => $swaps, 'midTick' => $midTick, 'books' => $books, 'ordered' => $fired === $expected, 'remaining' => $remaining, 'exact' => $exact])
         );
      }

      // # 9. A pass suspended in a Fiber does not hide the entries it held aside
      $suspend = static function (Timers $Timers, array &$ran): Fiber {
         $origin = (int) hrtime(true);
         $Timers->defer($origin + 60_000_000_000, static function (): void {});
         $Timers->defer($origin - 3_000, static function () use ($Timers, &$ran, $origin): void {
            $ran[] = 'armer';
            $Timers->defer($origin - 9_000, static function () use (&$ran): void {
               $ran[] = 'held';
            });
         });
         $Timers->defer($origin - 2_000, static function () use (&$ran): void {
            $ran[] = 'suspender';
            Fiber::suspend();
            $ran[] = 'resumed';
         });
         $Fiber = new Fiber(static function () use ($Timers): void {
            $Timers->tick();
         });
         $Fiber->start();

         return $Fiber;
      };
      // @ Another stack's pass takes the held entry over by itself
      $Timers = new Timers;
      $ran = [];
      $Fiber = $suspend($Timers, $ran);
      $monotonicWhile = $Timers->monotonic;
      $Timers->tick();
      $ranWhile = $ran;
      $Fiber->resume();
      $Timers->tick();
      yield assert(
         assertion: $monotonicWhile === 0
            && $ranWhile === ['armer', 'suspender', 'held']
            && $ran === ['armer', 'suspender', 'held', 'resumed']
            && $Fiber->isTerminated()
            && $Timers->pending === 1
            && $balanced($Timers, 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic'),
         description: 'a due entry held aside by a suspended Fiber-hosted pass fires once on the next pass of another stack — observed: '
            . json_encode(['monotonic' => $monotonicWhile, 'while' => $ranWhile, 'ran' => $ran])
      );
      // @ ... and bound() never reports a far wait while it is due
      $Timers = new Timers;
      $ran = [];
      $Fiber = $suspend($Timers, $ran);
      $boundWhile = $Timers->bound();
      $Fiber = null;
      $Timers->tick();
      yield assert(
         assertion: $boundWhile === 0.0
            && $ran === ['armer', 'suspender', 'held']
            && $Timers->pending === 1
            && $balanced($Timers, 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic'),
         description: 'while a Fiber-hosted pass is suspended its held entry bounds the wait at 0 — observed: '
            . json_encode(['bound' => $boundWhile, 'ran' => $ran])
      );

      // # 10. Differential fuzz: defers, cancels and ticks against a sorted reference model
      foreach (['wall', 'monotonic'] as $domain) {
         foreach ([1, 2, 3, 4] as $seed) {
            [$map, $heap, $stale, $shadow] = $domain === 'wall'
               ? ['Timers', 'WallSchedule', 'staleWall', 'WallShadow']
               : ['MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic', 'MonotonicShadow'];
            $rebuilds = 0;
            $opened = 0;
            // ! Even seeds cancel under async signals: the masked cancel path
            $async = $seed % 2 === 0;
            $previous = pcntl_async_signals($async);
            mt_srand(20261215 + $seed);
            $Timers = new Timers;
            $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
            $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
            /** @var array<int,array{0:float|int,1:int}> $Model label => [deadline, ID] */
            $Model = [];
            $Born = [];
            $fired = [];
            $label = 0;
            $fault = null;
            $Make = null;
            $Make = static function (int $self) use (&$Make, &$fired, &$Born, &$label, $Timers, $at): Closure {
               return static function () use ($self, &$Make, &$fired, &$Born, &$label, $Timers, $at): void {
                  $fired[] = $self;
                  // @ Every 7th callback arms a due child: held for the next pass
                  if ($self % 7 === 0) {
                     $child = ++$label;
                     $deadline = $at(-1 - mt_rand(0, 200));
                     $Born[$child] = [$deadline, $Timers->defer($deadline, $Make($child))];
                  }
               };
            };
            // ! Grow past several strides first, then cancel hard: rebuilds span many cancels
            for ($op = 0; $op < 4000 && $fault === null; $op++) {
               $Before = $Heap($Timers, $heap);
               $roll = mt_rand(0, 99);
               [$deferring, $cancelling] = $op < 2500 ? [90, 94] : [15, 90];
               if ($roll < $deferring) {
                  $self = ++$label;
                  $deadline = $roll % 5 === 0 ? $at(-1 - mt_rand(0, 200)) : $at(600_000 + mt_rand(0, 1000));
                  $Model[$self] = [$deadline, $Timers->defer($deadline, $Make($self))];
               }
               else if ($roll < $cancelling) {
                  if ($Model !== []) {
                     $victim = array_rand($Model);
                     if ($Timers->cancel($Model[$victim][1]) === false) {
                        $fault = "op {$op}: cancel of live #{$victim} returned false";
                     }
                     unset($Model[$victim]);
                  }
                  if ($Timers->cancel(PHP_INT_MAX) !== false) {
                     $fault = "op {$op}: cancel of an unknown ID returned true";
                  }
               }
               else {
                  $Due = array_filter($Model, static fn (array $Entry): bool => $Entry[0] < $at(0));
                  uasort($Due, static fn (array $A, array $B): int => [$A[0], $A[1]] <=> [$B[0], $B[1]]);
                  $fired = [];
                  $Timers->tick();
                  if ($fired !== array_keys($Due)) {
                     $fault = "op {$op}: tick fired " . json_encode(array_slice($fired, 0, 8)) . ' instead of ' . json_encode(array_slice(array_keys($Due), 0, 8));
                  }
                  $Model = array_diff_key($Model, $Due) + $Born;
                  $Born = [];
               }
               // ! A swap with live timers on both sides is a rebuild, not an emptied heap
               if ($Heap($Timers, $heap) !== $Before && $Model !== [] && $Before->count() > 1) {
                  $rebuilds++;
                  if ($fault === null && $covers($Timers, $map, $heap) === false) {
                     $fault = "op {$op}: a rebuilt heap lost a live timer";
                  }
               }
               if ($Shadow($Timers, $shadow) !== null) {
                  $opened++;
               }
               if ($fault === null && $balanced($Timers, $map, $heap, $stale) === false) {
                  $fault = "op {$op}: heap " . $Heap($Timers, $heap)->count() . " != live {$live($Timers, $map)} + stale {$read($Timers, $stale)}";
               }
               if ($fault === null && $Timers->pending !== count($Model)) {
                  $fault = "op {$op}: pending {$Timers->pending} != model " . count($Model);
               }
               if ($fault === null && $domain === 'monotonic' && $Model !== [] && $op % 5 === 0) {
                  $nearest = min(array_column($Model, 0));
                  if ($Timers->monotonic !== $nearest) {
                     $fault = "op {$op}: monotonic {$Timers->monotonic} != nearest {$nearest}";
                  }
               }
            }
            $peak = $label;
            foreach ($Model as $Entry) {
               $Timers->cancel($Entry[1]);
            }
            pcntl_async_signals($previous);
            yield assert(
               assertion: $fault === null
                  && $rebuilds > 0
                  && $opened > 0
                  && $Timers->pending === 0
                  && $Heap($Timers, $heap)->isEmpty(),
               description: "{$domain} seed {$seed} (" . ($async ? 'async' : 'sync') . " signals): 4000 random defers/cancels/ticks match the reference model — {$peak} timers, {$rebuilds} rebuilds, {$opened} ops with a rebuild open, "
                  . ($fault ?? 'no divergence')
            );
         }
      }

      // # 11. Re-entry during a heap change: a cycle collected inside defer() whose
      //   destructor cancels a timer loses nothing and corrupts nothing
      $drop = static function (Closure $OnDrop): void {
         $Cycle = new class {
            public null|object $Self = null;
            public null|Closure $OnDrop = null;

            public function __destruct ()
            {
               $OnDrop = $this->OnDrop;
               $this->OnDrop = null;
               if ($OnDrop !== null) {
                  $OnDrop();
               }
            }
         };
         $Cycle->OnDrop = $OnDrop;
         $Cycle->Self = $Cycle;
         // ! Garbage only the cycle collector frees
         unset($Cycle);
         // ! More cyclic garbage: a collection that frees under 100 raises the
         //   collector's threshold for the rest of the process
         for ($extra = 0; $extra < 128; $extra++) {
            $Garbage = new stdClass;
            $Garbage->Self = $Garbage;
            unset($Garbage);
         }
      };
      // ! The root buffer `$short` entries before a collection: the next possible
      //   roots — inside defer() — start it
      $fill = static function (int $short): array {
         $Kept = [];
         $target = gc_status()['threshold'] - $short;
         while (gc_status()['roots'] < $target - 1) {
            $Object = new stdClass;
            $Kept[] = $Object;
            unset($Object);
         }

         return $Kept;
      };
      foreach ([false, true] as $async) {
         $previous = pcntl_async_signals($async);
         foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic']] as [$domain, $map, $heap, $stale]) {
            foreach (['far', 'top'] as $place) {
               $during = 0;
               $lost = 0;
               $Thrown = [];
               $books = true;
               for ($short = 0; $short <= 20; $short++) {
                  $Timers = new Timers;
                  $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
                  $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
                  $IDs = [];
                  for ($index = 0; $index < 1000; $index++) {
                     $IDs[] = $Timers->defer($at(600_000 + $index), static function (): void {});
                  }
                  // ! 501 cancels open a rebuild that stays open: 499 live span two strides
                  for ($index = 0; $index < 501; $index++) {
                     $Timers->cancel($IDs[999 - $index]);
                  }
                  $victim = $place === 'top' ? $IDs[0] : $IDs[249];
                  $dropped = false;
                  gc_collect_cycles();
                  $drop(static function () use ($Timers, $victim, &$dropped): void {
                     $dropped = true;
                     $Timers->cancel($victim);
                  });
                  $Kept = $fill($short);
                  $fired = false;
                  $inside = false;
                  try {
                     $Timers->defer($at(-1), static function () use (&$fired): void {
                        $fired = true;
                     });
                     $inside = $dropped;
                     $Timers->tick();
                  }
                  catch (Throwable $Throwable) {
                     $Thrown[] = "{$short}: {$Throwable->getMessage()}";
                  }
                  unset($Kept);
                  // ! A cycle not collected yet is collected now, before the books are read
                  gc_collect_cycles();
                  if ($inside) {
                     $during++;
                     if ($fired === false) {
                        $lost++;
                     }
                  }
                  $books = $books
                     && $balanced($Timers, $map, $heap, $stale)
                     && $Timers->pending === $live($Timers, $map);
               }
               yield assert(
                  assertion: $during > 0 && $lost === 0 && $Thrown === [] && $books,
                  description: "{$domain} ({$place} victim, " . ($async ? 'async' : 'sync') . ' signals): a destructor that cancels a timer from a cycle collected inside defer() loses no timer and never corrupts the heap — observed: '
                     . json_encode(['during' => $during, 'lost' => $lost, 'thrown' => array_slice($Thrown, 0, 2), 'books' => $books])
               );
            }
         }
         pcntl_async_signals($previous);
      }
      // @ ... nor inside bound(): a top cancelled mid-peek never becomes $monotonic
      $during = 0;
      $wrong = 0;
      for ($short = 0; $short <= 20; $short++) {
         $Timers = new Timers;
         $origin = (int) hrtime(true);
         $IDs = [];
         for ($index = 0; $index < 300; $index++) {
            $IDs[] = $Timers->defer($origin + 600_000_000_000 + $index * 1_000, static function (): void {});
         }
         $dropped = false;
         gc_collect_cycles();
         $drop(static function () use ($Timers, $IDs, &$dropped): void {
            $dropped = true;
            $Timers->cancel($IDs[0]);
         });
         $Kept = $fill($short);
         $Timers->bound();
         $inside = $dropped;
         unset($Kept);
         if ($inside) {
            $during++;
            /** @var array<int,array{deadline:int,Callback:Closure}> $Map */
            $Map = new ReflectionProperty(Timers::class, 'MonotonicTimers')->getValue($Timers);
            if ($Timers->monotonic !== min(array_column($Map, 'deadline'))) {
               $wrong++;
            }
         }
      }
      yield assert(
         assertion: $during > 0 && $wrong === 0,
         description: 'a destructor that cancels the nearest timer from a cycle collected inside bound() leaves $monotonic on the next live deadline — observed: '
            . json_encode(['during' => $during, 'wrong' => $wrong])
      );
      // ! Every placement of a collection that runs `$OnDrop` while `$Act` works:
      //   how often it ran inside `$Act`, and every throw or broken book
      $reenter = static function (Closure $Setup, Closure $OnDrop, Closure $Act, Closure $Check) use ($drop, $fill): array {
         $during = 0;
         $Failures = [];
         for ($short = 0; $short <= 30; $short++) {
            /** @var Timers $Timers */
            $Timers = $Setup();
            $dropped = false;
            gc_collect_cycles();
            $drop(static function () use ($OnDrop, $Timers, &$dropped): void {
               $dropped = true;
               $OnDrop($Timers);
            });
            $Kept = $fill($short);
            try {
               $Act($Timers);
            }
            catch (Throwable $Throwable) {
               $Failures[] = "{$short}: {$Throwable->getMessage()}";
            }
            $inside = $dropped;
            unset($Kept);
            // ! A cycle not collected yet is collected now, before the books are read
            gc_collect_cycles();
            try {
               $kept = $Check($Timers);
            }
            catch (Throwable $Throwable) {
               $kept = false;
               $Failures[] = "{$short}: {$Throwable->getMessage()}";
            }
            if ($inside) {
               $during++;
            }
            if ($kept === false && count($Failures) < 3) {
               $Failures[] = "{$short}: books";
            }
         }

         return [$during, $Failures];
      };
      $repeaters = static fn (Timers $Timers): bool => $covers($Timers, 'Repeaters', 'Schedule')
         && $Timers->pending === $live($Timers, 'Repeaters');
      // @ ... nor inside a repeater pass, nor inside repeat(): a repeater armed
      //   meanwhile lands on the heap, which stays whole
      foreach (['a repeater pass' => true, 'repeat()' => false] as $site => $pass) {
         [$during, $Failures] = $reenter(
            static function () use ($pass): Timers {
               $Timers = new Timers;
               for ($index = 0; $index < 200; $index++) {
                  $Timers->repeat($pass ? 0.001 : 5.0, static function (int $due): void {});
               }
               if ($pass) {
                  usleep(3_000);
               }

               return $Timers;
            },
            static function (Timers $Timers): void {
               $Timers->repeat(5.0, static function (int $due): void {});
            },
            static function (Timers $Timers) use ($pass): void {
               if ($pass) {
                  $Timers->tick();
               }
               else {
                  $Timers->repeat(5.0, static function (int $due): void {});
               }
            },
            $repeaters,
         );
         yield assert(
            assertion: $during > 0 && $Failures === [],
            description: "a destructor that arms a repeater from a cycle collected inside {$site} never corrupts the heap or loses a repeater — observed: "
               . json_encode(['during' => $during, 'failures' => $Failures])
         );
      }
      // @ ... nor while a pass restores the entries a suspended pass held aside
      //   (the restore opens the pass, so no step runs first to take the collection)
      $Parked = null;
      [$during, $Failures] = $reenter(
         static function () use (&$Parked): Timers {
            $Timers = new Timers;
            $origin = (int) hrtime(true);
            $Timers->defer($origin + 600_000_000_000, static function (): void {});
            $Timers->defer($origin - 3_000, static function () use ($Timers, $origin): void {
               // ! Due children armed mid-pass: held aside while the pass is suspended
               for ($index = 0; $index < 8; $index++) {
                  $Timers->defer($origin - 9_000 - $index, static function (): void {});
               }
            });
            $Timers->defer($origin - 2_000, static function (): void {
               Fiber::suspend();
            });
            $Parked = new Fiber(static function () use ($Timers): void {
               $Timers->tick();
            });
            $Parked->start();

            return $Timers;
         },
         static function (Timers $Timers): void {
            $Timers->defer((int) hrtime(true) + 600_000_000_000, static function (): void {});
         },
         static function (Timers $Timers): void {
            $Timers->tick();
         },
         static function (Timers $Timers) use (&$Parked, $covers, $live): bool {
            $kept = $covers($Timers, 'MonotonicTimers', 'MonotonicSchedule')
               && $Timers->pending === $live($Timers, 'MonotonicTimers');
            // ! The parked pass ends here, so no suspended Fiber outlives its case
            $Parked?->resume();
            $Parked = null;

            return $kept;
         },
      );
      yield assert(
         assertion: $during > 0 && $Failures === [],
         description: 'a destructor that arms a timer from a cycle collected while a pass restores the entries a suspended pass held aside never corrupts the heap or loses a timer — observed: '
            . json_encode(['during' => $during, 'failures' => $Failures])
      );
      // @ ... nor while clear() rebuilds the heaps for timers its drains re-armed
      [$during, $Failures] = $reenter(
         static function (): Timers {
            $Timers = new Timers;
            $origin = (int) hrtime(true);
            // ! Few re-armed timers: the drains stay short, so the collection placements reach the rebuild
            for ($index = 0; $index < 8; $index++) {
               // ! Dropping the callback re-arms a timer: the drain leaves the map non-empty
               $Rearm = new class {
                  public null|Closure $OnDrop = null;

                  public function __destruct ()
                  {
                     if ($this->OnDrop !== null) {
                        ($this->OnDrop)();
                     }
                  }
               };
               $Rearm->OnDrop = static function () use ($Timers, $origin): void {
                  $Timers->defer($origin + 600_000_000_000, static function (): void {});
               };
               $Timers->defer($origin + 600_000_000_000 + $index, static function () use ($Rearm): void {});
               unset($Rearm);
            }

            return $Timers;
         },
         static function (Timers $Timers): void {
            $Timers->defer((int) hrtime(true) + 600_000_000_000, static function (): void {});
         },
         static function (Timers $Timers): void {
            $Timers->clear();
         },
         static fn (Timers $Timers): bool => $covers($Timers, 'MonotonicTimers', 'MonotonicSchedule')
            && $Timers->pending === $live($Timers, 'MonotonicTimers'),
      );
      yield assert(
         assertion: $during > 0 && $Failures === [],
         description: 'a destructor that arms a timer from a cycle collected while clear() rebuilds the heaps never loses that timer — observed: '
            . json_encode(['during' => $during, 'failures' => $Failures])
      );

      // # 12. A rebuild left open closes on ticks alone, with no cancel and no growth
      foreach ([['wall', 'Timers', 'WallSchedule', 'staleWall', 'WallShadow'], ['monotonic', 'MonotonicTimers', 'MonotonicSchedule', 'staleMonotonic', 'MonotonicShadow']] as [$domain, $map, $heap, $stale, $shadow]) {
         $Timers = new Timers;
         $origin = $domain === 'wall' ? microtime(true) : (int) hrtime(true);
         $at = static fn (int $ms): float|int => $domain === 'wall' ? $origin + $ms / 1000 : $origin + $ms * 1_000_000;
         $IDs = [];
         for ($index = 0; $index < 1000; $index++) {
            $IDs[] = $Timers->defer($at(600_000 + $index), static function (): void {});
         }
         for ($index = 0; $index < 501; $index++) {
            $Timers->cancel($IDs[999 - $index]);
         }
         $opened = $Shadow($Timers, $shadow) !== null;
         $closedAt = null;
         $largest = 0;
         // @@ Traffic that arms and fires but never cancels
         for ($round = 1; $round <= 2000; $round++) {
            $Timers->defer($at(-1), static function (): void {});
            $Timers->tick();
            if ($closedAt === null && $Shadow($Timers, $shadow) === null) {
               $closedAt = $round;
            }
            $largest = max($largest, $Heap($Timers, $heap)->count() + ($Shadow($Timers, $shadow)?->count() ?? 0));
         }
         yield assert(
            assertion: $opened
               && $closedAt !== null
               && $closedAt <= intdiv(499, $stride) + 1
               && $largest <= 1000 + 499 + 2
               && $Shadow($Timers, $shadow) === null
               && $balanced($Timers, $map, $heap, $stale)
               && $Timers->pending === 499,
            description: "{$domain}: a rebuild opened by cancels closes within its strides on ticks alone, and 2000 armed-and-fired timers never grow the heaps — observed: "
               . json_encode(['opened' => $opened, 'closedAt' => $closedAt, 'largest' => $largest, 'pending' => $Timers->pending])
         );
      }

      // # 13. The pass gates stay exact
      // @ bound() lifts the wall floor to the next live deadline once the nearest fired
      $Timers = new Timers;
      $origin = microtime(true);
      $Timers->defer($origin - 1.0, static function (): void {});
      $Timers->defer($origin + 100.0, static function (): void {});
      $Timers->tick();
      $floor = new ReflectionProperty(Timers::class, 'wallFloor')->getValue($Timers);
      yield assert(
         assertion: $floor === $origin + 100.0 && $Timers->pending === 1,
         description: 'after the nearest wall timer fires, bound() makes the wall floor the next live deadline, so later passes are skipped until it is due — observed: '
            . json_encode(['floor' => $floor, 'expected' => $origin + 100.0])
      );
      // @ A swap while a suspended pass holds an entry re-aligns $monotonic on the spot
      $Timers = new Timers;
      $ran = [];
      $Fiber = $suspend($Timers, $ran);
      /** @var list<array{int,int}> $Held */
      $Held = new ReflectionProperty(Timers::class, 'MonotonicHeld')->getValue($Timers);
      $base = (int) hrtime(true) + 120_000_000_000;
      $IDs = [];
      for ($index = 0; $index < 200; $index++) {
         $IDs[] = $Timers->defer($base + $index, static function (): void {});
      }
      $Before = $Heap($Timers, 'MonotonicSchedule');
      $swapped = null;
      $nearest = null;
      foreach ($IDs as $ID) {
         $Timers->cancel($ID);
         if ($Heap($Timers, 'MonotonicSchedule') !== $Before) {
            $swapped = $Timers->monotonic;
            /** @var array<int,array{deadline:int,Callback:Closure}> $Map */
            $Map = new ReflectionProperty(Timers::class, 'MonotonicTimers')->getValue($Timers);
            $nearest = min(array_column($Map, 'deadline'));
            break;
         }
      }
      $Fiber = null;
      yield assert(
         assertion: count($Held) === 1 && $swapped !== null && $swapped === $nearest,
         description: 'a rebuild that swaps in while a suspended pass holds a due entry leaves $monotonic on the nearest live deadline, not 0 — observed: '
            . json_encode(['held' => count($Held), 'monotonic' => $swapped, 'nearest' => $nearest])
      );
      // @ A wall cancel moves an open rebuild even once the live timers outnumber the stale
      $Timers = new Timers;
      $origin = microtime(true);
      $IDs = [];
      for ($index = 0; $index < 1000; $index++) {
         $IDs[] = $Timers->defer($origin + 600.0 + $index, static function (): void {});
      }
      for ($index = 0; $index < 501; $index++) {
         $Timers->cancel($IDs[999 - $index]);
      }
      $opened = $Shadow($Timers, 'WallShadow')?->count();
      for ($index = 0; $index < 600; $index++) {
         $Timers->defer($origin + 900.0 + $index, static function (): void {});
      }
      $armed = $Shadow($Timers, 'WallShadow')?->count();
      $Timers->cancel($IDs[0]);
      $after = $Shadow($Timers, 'WallShadow')?->count();
      yield assert(
         assertion: $opened === $stride
            && $armed === $stride + 600
            && $after === null
            && $covers($Timers, 'Timers', 'WallSchedule')
            && $balanced($Timers, 'Timers', 'WallSchedule', 'staleWall'),
         description: 'a wall cancel below the rebuild threshold still moves the open rebuild to its swap — observed: '
            . json_encode(['opened' => $opened, 'armed' => $armed, 'after' => $after])
      );

      // # 14. A handler that throws when the deferred signals are delivered leaves nothing half-done
      $prevUsr1 = pcntl_signal_get_handler(SIGUSR1);
      $prevAsync = pcntl_async_signals();
      $throws = 0;
      $thrown = 0;
      $outcomes = [];
      try {
         pcntl_async_signals(false);
         pcntl_signal(SIGUSR1, static function () use (&$throws, &$thrown): void {
            if ($throws > 0) {
               $throws--;
               $thrown++;
               throw new RuntimeException("signal {$thrown}");
            }
         }, false);
         // ! Sent while asynchronous signals are off, the signals wait: the next section of Timers delivers them
         $queue = static function (int $count = 1) use (&$throws, &$thrown): void {
            pcntl_async_signals(false);
            for ($index = 0; $index < $count; $index++) {
               posix_kill(getmypid(), SIGUSR1);
            }
            $throws = $count;
            $thrown = 0;
            pcntl_async_signals(true);
         };
         // ! A signal still waiting is delivered to the harmless handler, never to the previous one
         $flush = static function () use (&$throws): void {
            $throws = 0;
            pcntl_signal_dispatch();
         };
         $at = static fn (string $domain, int $ms): float|int => $domain === 'wall'
            ? microtime(true) + $ms / 1000
            : (int) hrtime(true) + $ms * 1_000_000;
         // @ A pass: the timer it took still runs, and the throw reaches the caller
         foreach (['wall', 'monotonic'] as $domain) {
            $Timers = new Timers;
            $ran = [];
            for ($index = 0; $index < 3; $index++) {
               $Timers->defer(
                  $domain === 'wall' ? microtime(true) - 1.0 + $index / 1000 : (int) hrtime(true) - 1_000_000 + $index,
                  static function () use (&$ran, $index): void {
                     $ran[] = $index;
                  }
               );
            }
            $queue();
            $threw = null;
            try {
               $Timers->tick();
            }
            catch (RuntimeException $Exception) {
               $threw = $Exception->getMessage();
            }
            $flush();
            $Timers->tick();
            $outcomes["{$domain} pass"] = $threw === 'signal 1' && $ran === [0, 1, 2] && $Timers->pending === 0;
         }
         // @ ... also when the turn that delivers the signal takes nothing (the timer behind went away)
         foreach (['wall', 'monotonic'] as $domain) {
            $Timers = new Timers;
            $ran = [];
            $second = 0;
            $Timers->defer($at($domain, -2), static function () use (&$ran, &$second, $Timers, $queue): void {
               $ran[] = 'first';
               $Timers->cancel($second);
               $queue();
            });
            $second = $Timers->defer($at($domain, -1), static function () use (&$ran): void {
               $ran[] = 'second';
            });
            $Timers->defer($at($domain, 60_000), static function (): void {});
            $threw = null;
            try {
               $Timers->tick();
            }
            catch (RuntimeException $Exception) {
               $threw = $Exception->getMessage();
            }
            $flush();
            $outcomes["{$domain} turn that takes nothing"] = $threw === 'signal 1' && $ran === ['first'] && $Timers->pending === 1;
         }
         // @ ... and when the pass stops after the timer it took ($Running says stop, nothing else due)
         $Timers = new Timers;
         $ran = 0;
         $Timers->defer($at('wall', -1), static function () use (&$ran): void {
            $ran++;
         });
         $queue();
         $threw = null;
         try {
            $Timers->tick(static fn (): bool => false);
         }
         catch (RuntimeException $Exception) {
            $threw = $Exception->getMessage();
         }
         $flush();
         $outcomes['pass told to stop'] = $threw === 'signal 1' && $ran === 1 && $Timers->pending === 0;
         // @ ... and when a Fiber hosts the pass
         $Timers = new Timers;
         $ran = 0;
         $Timers->defer($at('monotonic', -1), static function () use (&$ran): void {
            $ran++;
         });
         $queue();
         $threw = null;
         $Fiber = new Fiber(static function () use ($Timers): void {
            $Timers->tick();
         });
         try {
            $Fiber->start();
         }
         catch (RuntimeException $Exception) {
            $threw = $Exception->getMessage();
         }
         $flush();
         $outcomes['fiber-hosted pass'] = $threw === 'signal 1' && $ran === 1 && $Timers->pending === 0;
         // @ defer() and repeat(): a call that throws arms nothing (its caller has no ID to cancel)
         $Registers = [
            'defer wall' => static fn (Timers $Timers): int => $Timers->defer(microtime(true) + 60.0, static function (): void {}),
            'defer monotonic' => static fn (Timers $Timers): int => $Timers->defer((int) hrtime(true) + 60_000_000_000, static function (): void {}),
            'repeat' => static fn (Timers $Timers): int => $Timers->repeat(60.0, static function (int $due): void {}),
         ];
         foreach ($Registers as $call => $Register) {
            $Timers = new Timers;
            $queue();
            $ID = null;
            $threw = null;
            try {
               $ID = $Register($Timers);
            }
            catch (RuntimeException $Exception) {
               $threw = $Exception->getMessage();
            }
            $flush();
            $outcomes[$call] = $threw === 'signal 1' && $ID === null && $Timers->pending === 0;
         }
         // @ ... withdrawn while still masked: the caller sees the first throw, the second signal waits
         $Timers = new Timers;
         $queue(2);
         $ID = null;
         $threw = null;
         try {
            $ID = $Timers->defer(microtime(true) + 60.0, static function (): void {});
         }
         catch (RuntimeException $Exception) {
            $threw = $Exception->getMessage();
         }
         $waiting = $throws;
         $flush();
         $outcomes['two signals'] = $threw === 'signal 1' && $waiting === 1 && $ID === null && $Timers->pending === 0;
         // @ A repeater pass: the run it took still happens
         $Timers = new Timers;
         $runs = 0;
         $Timers->repeat(0.001, static function (int $due) use (&$runs): void {
            $runs++;
         });
         usleep(3_000);
         $queue();
         $threw = null;
         try {
            $Timers->tick();
         }
         catch (RuntimeException $Exception) {
            $threw = $Exception->getMessage();
         }
         $flush();
         $outcomes['repeater pass'] = $threw === 'signal 1' && $runs === 1 && $Timers->pending === 1;
         // @ ... also when the turn that delivers the signal takes nothing, or the pass is told to stop
         $Timers = new Timers;
         $runs = [];
         $second = 0;
         $Timers->repeat(0.001, static function (int $due) use (&$runs, &$second, $Timers, $queue): void {
            $runs[] = 'first';
            if ($second > 0) {
               $Timers->cancel($second);
               $second = -1;
               $queue();
            }
         });
         $second = $Timers->repeat(0.002, static function (int $due) use (&$runs): void {
            $runs[] = 'second';
         });
         usleep(3_000);
         $threw = null;
         try {
            $Timers->tick();
         }
         catch (RuntimeException $Exception) {
            $threw = $Exception->getMessage();
         }
         $flush();
         $outcomes['repeater turn that takes nothing'] = $threw === 'signal 1' && $runs === ['first'] && $Timers->pending === 1;
         $Timers = new Timers;
         $runs = 0;
         $Timers->repeat(0.001, static function (int $due) use (&$runs): void {
            $runs++;
         });
         usleep(3_000);
         $queue();
         $threw = null;
         try {
            $Timers->tick(static fn (): bool => false);
         }
         catch (RuntimeException $Exception) {
            $threw = $Exception->getMessage();
         }
         $flush();
         $outcomes['repeater pass told to stop'] = $threw === 'signal 1' && $runs === 1 && $Timers->pending === 1;
      }
      finally {
         $throws = 0;
         pcntl_signal_dispatch();
         pcntl_async_signals(false);
         pcntl_signal(SIGUSR1, $prevUsr1, false);
         pcntl_async_signals($prevAsync);
      }
      yield assert(
         assertion: count($outcomes) === 13 && in_array(false, $outcomes, true) === false && gc_enabled(),
         description: 'a signal handler that throws when Timers delivers the signals it deferred leaves nothing half-done: a pass still runs the timer it took and raises the throw even when the turn took nothing, the pass is told to stop or a Fiber hosts it (wall, monotonic, repeater), and a defer() or repeat() that throws arms nothing, withdrawn before the next signal — observed: '
            . json_encode($outcomes)
      );
   }
);
