<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Observability\Metrics;
use Bootgly\ACI\Observability\Probes\Lag;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Doubles\Fake\Clock as FakeClock;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Watcher: defer(), repeat(), cancel(), slack, overrun skip, exception containment and Probes\\Lag',
   test: new Assertions(Case: function (): Generator {
      // # Validation errors on repeat()
      $Watcher = new Watcher();
      $invalid = [];
      foreach ([0.0, -1.0, NAN, INF, Watcher::HORIZON + 1.0] as $bad) {
         try {
            $Watcher->repeat($bad, static function (): void {});
            $invalid[] = false;
         }
         catch (InvalidArgumentException) {
            $invalid[] = true;
         }
      }
      foreach ([-0.1, NAN, INF] as $badSlack) {
         try {
            $Watcher->repeat(0.1, static function (): void {}, slack: $badSlack);
            $invalid[] = false;
         }
         catch (InvalidArgumentException) {
            $invalid[] = true;
         }
      }

      foreach ([NAN, INF, -INF] as $badDeadline) {
         try {
            $Watcher->defer($badDeadline, static function (): void {});
            $invalid[] = false;
         }
         catch (InvalidArgumentException) {
            $invalid[] = true;
         }
      }

      yield new Assertion(description: 'repeat() and defer() reject non-positive, non-finite or over-horizon values and invalid slack')
         ->expect($invalid, Op::Identical, array_fill(0, 11, true))
         ->assert();

      // # Deterministic defer() (wall & monotonic), cancel() and repeat() on FakeClock
      $Clock = new FakeClock(1_700_000_000.0);
      $Clock->advance(1.0); // tick = 1_000_000_000, now = 1_700_000_001.0
      $FakeLoop = new Watcher($Clock);
      $log = [];

      $wallId = $FakeLoop->defer(1_700_000_001.0, static function () use (&$log): void {
         $log[] = 'wall';
      });
      $cancelledId = $FakeLoop->defer(1_700_000_001.0, static function () use (&$log): void {
         $log[] = 'should-not-run';
      });
      $FakeLoop->defer(1_000_000_000, static function () use (&$log): void {
         $log[] = 'mono';
      });

      // Cancel known and unknown timers
      $extraId = $FakeLoop->defer(2_000_000_000, static function (): void {});
      $cancelKnown = $FakeLoop->cancel($extraId);
      $cancelUnknown = $FakeLoop->cancel(999_999);
      $FakeLoop->cancel($cancelledId);

      // Register a due repeater by advancing FakeClock before loop()
      $dues = [];
      $repId = $FakeLoop->repeat(0.1, static function (int $due) use ($Clock, $FakeLoop, &$repId, &$dues): void {
         $dues[] = $due;
         if (count($dues) === 1) {
            // Simulate a 350 ms stall — next pass runs 1.2s late once and skips 1.3s & 1.4s to 1.5s
            $Clock->advance(0.35);
         }
         else if (count($dues) === 2) {
            // Advance to 1.5s so the post-skip grid point fires
            $Clock->advance(0.05);
         }
         else {
            $FakeLoop->cancel($repId);
         }
      });

      // Advance 100 ms so the first grid point (1_100_000_000) is due immediately
      $Clock->advance(0.1);
      $FakeLoop->loop();

      yield new Assertion(description: 'defer() fires both clock domains, cancel() stops timers and repeat() skips missed grid points')
         ->expect([
            'repeating' => $FakeLoop instanceof Repeating,
            'wallId' => $wallId > 0,
            'cancelKnown' => $cancelKnown,
            'cancelUnknown' => $cancelUnknown,
            'log' => $log,
            'dues' => $dues,
         ], Op::Identical, [
            'repeating' => true,
            'wallId' => true,
            'cancelKnown' => true,
            'cancelUnknown' => false,
            'log' => ['wall', 'mono'],
            'dues' => [1_100_000_000, 1_200_000_000, 1_500_000_000],
         ])
         ->assert();

      // # Heap compaction after > 64 cancellations + non-aligned slack alignment
      $CompactClock = new FakeClock(1_700_000_000.0);
      $CompactClock->advance(1.03); // tick = 1_030_000_000 (not aligned to 100 ms quantum)
      $CompactLoop = new Watcher($CompactClock);
      $ids = [];
      for ($i = 0; $i < 70; $i++) {
         $ids[] = $CompactLoop->repeat(1.0, static function (): void {});
      }
      $slackDue = 0;
      $keeper = $CompactLoop->repeat(0.2, static function (int $due) use ($CompactLoop, &$keeper, &$slackDue): void {
         $slackDue = $due;
         $CompactLoop->cancel($keeper);
      }, slack: 0.1);
      foreach ($ids as $id) {
         $CompactLoop->cancel($id);
      }
      $CompactClock->advance(0.3);
      $CompactLoop->loop();

      yield new Assertion(description: 'repeat() rounds an unaligned first run up to the slack quantum and survives heap compaction')
         ->expect($slackDue, Op::Identical, 1_300_000_000)
         ->assert();

      // # Real-clock Probes\Lag compatibility + exception containment
      $origins = [];
      $previousReporters = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$origins): void {
         $origins[] = $context['origin'] ?? '';
      };

      try {
         $RealLoop = new Watcher();
         $Metrics = new Metrics();
         $Lag = new Lag($Metrics, $RealLoop, interval: 0.005);

         $RealLoop->defer($RealLoop->Clock->tick + 2_000_000, static function (): void {
            throw new RuntimeException('defer-boom');
         });
         $throwingRepeat = 0;
         $throwingId = $RealLoop->repeat(0.005, static function () use ($RealLoop, &$throwingRepeat, &$throwingId): void {
            $throwingRepeat++;
            if ($throwingRepeat >= 2) {
               $RealLoop->cancel($throwingId);
            }

            throw new RuntimeException('repeat-boom');
         });
         $RealLoop->defer($RealLoop->Clock->tick + 35_000_000, static function () use ($RealLoop): void {
            $RealLoop->destroy();
         });

         $RealLoop->loop();

         $read = $Metrics->read();
         $lagCount = $read['event_loop_lag_seconds']['series'][0]['count'] ?? 0;
      }
      finally {
         Throwables::$reporters = $previousReporters;
      }

      yield new Assertion(description: 'Probes\\Lag records lag samples on Watcher and throwing timers keep their schedule')
         ->expect([
            'lagTimer' => $Lag->timer > 0,
            'lagCount' => $lagCount >= 2,
            'throwingRepeat' => $throwingRepeat,
            'deferReported' => in_array('loop.defer', $origins, true),
            'repeatReported' => in_array('loop.repeat', $origins, true),
         ], Op::Identical, [
            'lagTimer' => true,
            'lagCount' => true,
            'throwingRepeat' => 2,
            'deferReported' => true,
            'repeatReported' => true,
         ])
         ->assert();
   }),
);
