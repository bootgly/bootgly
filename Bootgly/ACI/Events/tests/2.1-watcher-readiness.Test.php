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
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Watcher: stream read/write readiness, refusals, closed-stream pruning and reentrancy guard',
   test: new Assertions(Case: function (): Generator {
      // # Empty loop exits immediately without hanging
      $Empty = new Watcher();
      $Empty->loop();

      yield new Assertion(description: 'An empty Watcher implements Loops and exits loop() immediately')
         ->expect([
            'loops' => $Empty instanceof Loops,
            'started' => $Empty->started > 0.0,
            'finished' => $Empty->finished >= $Empty->started,
         ], Op::Identical, [
            'loops' => true,
            'started' => true,
            'finished' => true,
         ])
         ->assert();

      // # Refusals on add() and del()
      $Watcher = new Watcher();
      $Memory = fopen('php://memory', 'r+');
      [$Near, $Far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($Near, false);
      stream_set_blocking($Far, false);

      $badFlag = $Watcher->add($Near, 99, static function (): void {});
      $badPayload = $Watcher->add($Near, Scheduler::SCHEDULE_READ, 'not-a-closure');
      $unselectable = $Watcher->add($Memory, Scheduler::SCHEDULE_READ, static function (): void {});
      $badDel = $Watcher->del($Near, 99);
      fclose($Memory);

      yield new Assertion(description: 'add() and del() refuse invalid flags, non-Closure payloads and unselectable streams')
         ->expect([
            'badFlag' => $badFlag,
            'badPayload' => $badPayload,
            'unselectable' => $unselectable,
            'badDel' => $badDel,
         ], Op::Identical, [
            'badFlag' => false,
            'badPayload' => false,
            'unselectable' => false,
            'badDel' => false,
         ])
         ->assert();

      // # Read + write readiness on the same stream ($Near), independent del(), and reentrancy guard
      $received = '';
      $writes = 0;
      $reentrant = false;

      $Watcher->add($Near, Scheduler::SCHEDULE_WRITE, static function ($Stream) use ($Watcher, &$writes): void {
         $writes++;
         fwrite($Stream, 'ping');
         $Watcher->del($Stream, Scheduler::SCHEDULE_WRITE);
      });
      $Watcher->add($Far, Scheduler::SCHEDULE_READ, static function ($Stream) use ($Watcher): void {
         $chunk = (string) fread($Stream, 64);
         if ($chunk !== '') {
            fwrite($Stream, $chunk);
            $Watcher->del($Stream, Scheduler::SCHEDULE_READ);
         }
      });
      $Watcher->add($Near, Scheduler::SCHEDULE_READ, static function ($Stream) use ($Watcher, &$received, &$reentrant): void {
         // ? Nested loop() must throw LogicException
         try {
            $Watcher->loop();
         }
         catch (LogicException) {
            $reentrant = true;
         }

         $received .= (string) fread($Stream, 64);
         if ($received === 'ping') {
            $Watcher->del($Stream, Scheduler::SCHEDULE_READ);
         }
      });

      $Watcher->loop();

      fclose($Near);
      fclose($Far);

      yield new Assertion(description: 'Write and read readiness dispatch callbacks and nested loop() is refused')
         ->expect([
            'writes' => $writes,
            'received' => $received,
            'reentrant' => $reentrant,
            'wakeNS' => $Watcher->wakeNS > 0,
         ], Op::Identical, [
            'writes' => 1,
            'received' => 'ping',
            'reentrant' => true,
            'wakeNS' => true,
         ])
         ->assert();

      // # Closed-stream pruning + callback exception containment
      $reported = [];
      $previousReporters = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable, array $context) use (&$reported): void {
         $reported[] = [
            'origin' => $context['origin'] ?? '',
            'message' => $Throwable->getMessage(),
         ];
      };

      try {
         $Resilient = new Watcher();
         [$DropA, $DropB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         [$LiveA, $LiveB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($LiveA, false);
         stream_set_blocking($LiveB, false);

         $liveRead = '';
         $Resilient->add($DropA, Scheduler::SCHEDULE_READ, static function (): void {});
         $Resilient->add($LiveA, Scheduler::SCHEDULE_READ, static function ($Stream) use ($Resilient, &$liveRead): void {
            $liveRead = (string) fread($Stream, 32);
            $Resilient->del($Stream, Scheduler::SCHEDULE_READ);

            throw new RuntimeException('boom-read');
         });

         // Close $DropA without calling del(), while $LiveA receives data
         fclose($DropA);
         fclose($DropB);
         fwrite($LiveB, 'ok');

         $Resilient->loop();

         fclose($LiveA);
         fclose($LiveB);
      }
      finally {
         Throwables::$reporters = $previousReporters;
      }

      $origins = array_column($reported, 'origin');

      yield new Assertion(description: 'Closed streams are pruned and throwing callbacks are reported without aborting the loop')
         ->expect([
            'liveRead' => $liveRead,
            'selectorReported' => in_array('loop.selector', $origins, true),
            'readReported' => in_array('loop.read', $origins, true),
         ], Op::Identical, [
            'liveRead' => 'ok',
            'selectorReported' => true,
            'readReported' => true,
         ])
         ->assert();
   }),
);
