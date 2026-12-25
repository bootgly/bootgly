<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use function array_shift;
use function assert;
use function count;
use function str_contains;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Driver;
use Bootgly\ACI\Queues\Drivers\Sync;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Queue;
use Bootgly\ACI\Queues\Worker;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


final class DrainChainHandler implements Handler
{
   /** @var list<string> */
   public static array $order = [];
   public static null|Queue $Target = null;
   public static int $baseTime = 1_700_000_000;


   public function handle (Job $Job): void
   {
      $step = (string) ($Job->payload['step'] ?? '');
      self::$order[] = $step;

      if (($Job->payload['fail'] ?? false) === true) {
         throw new RuntimeException("boom:{$step}");
      }

      if (isset($Job->payload['spawn']) && self::$Target !== null) {
         $nextStep = (string) $Job->payload['spawn'];
         $delay = (int) ($Job->payload['spawnDelay'] ?? 0);
         $Child = new Job(self::class, [
            'step' => $nextStep,
            'spawn' => $Job->payload['grandchild'] ?? null,
            'spawnDelay' => (int) ($Job->payload['grandchildDelay'] ?? 0),
         ]);
         $Child->postpone(self::$baseTime + $delay);
         self::$Target->enqueue($Child);
      }
   }
}


final class RenewProbeHandler implements Handler
{
   /** @var list<bool> */
   public static array $results = [];
   public static null|Job $LastJob = null;
   public static bool $shouldThrow = false;
   public static null|Worker $StopWorker = null;


   public function handle (Job $Job): void
   {
      self::$LastJob = $Job;
      self::$results[] = $Job->renew();

      if (self::$StopWorker !== null) {
         self::$StopWorker->stop();
      }

      if (self::$shouldThrow) {
         throw new RuntimeException('renew-handler-boom');
      }
   }
}


final class DrainBuryProbeDriver extends Driver
{
   /** @var list<Job> */
   public array $Ready = [];
   public bool $buryReturnsFalse = false;
   public bool $buryThrows = false;


   public function enqueue (string $queue, Job $Job): bool
   {
      $this->Ready[] = $Job;

      return true;
   }

   public function reserve (string $queue): null|Job
   {
      return array_shift($this->Ready);
   }

   public function complete (string $queue, Job $Job): bool
   {
      return true;
   }

   public function release (string $queue, Job $Job, int $delay = 0): bool
   {
      return true;
   }

   public function bury (string $queue, Job $Job): bool
   {
      if ($this->buryThrows) {
         throw new RuntimeException('bury driver down');
      }

      return $this->buryReturnsFalse === false;
   }

   public function recover (string $queue): int
   {
      return 0;
   }

   public function count (string $queue): int
   {
      return count($this->Ready);
   }

   public function clear (string $queue): bool
   {
      $this->Ready = [];

      return true;
   }
}


return new Test(
   description: 'Worker::drain() drains queued and delayed chains in due order with $max and $OnFailure, and binds/detaches cooperative $Job->renew()',
   test: function () {
      $dir = Temporaries::reserve('worker-drain');
      $Emitter = Emitter::$Instance;
      $failedEvents = [];
      $onFailed = static function (Emission $Emission) use (&$failedEvents): void {
         $failedEvents[] = $Emission->payload;
      };
      $Emitter->listen(Events::Failed, $onFailed);

      try {
         // # 1. Negative $max throws InvalidArgumentException
         $Clock = new Clock(1_700_000_000);
         $Queues = new Queues(['driver' => 'file', 'path' => "{$dir}/store1", 'clock' => $Clock, 'attempts' => 3]);
         $Queue = $Queues->fetch('default');
         $Worker = new Worker($Queue, $Queues->Config);

         $negThrew = false;
         try {
            $Worker->drain(max: -1);
         }
         catch (InvalidArgumentException) {
            $negThrew = true;
         }

         // # 2. Due-order drain respecting $max and $ignoreDelay=false
         DrainChainHandler::$order = [];
         DrainChainHandler::$Target = null;

         $Due2 = new Job(DrainChainHandler::class, ['step' => 'due-2']);
         $Due2->postpone(1_700_000_000);
         $Due1 = new Job(DrainChainHandler::class, ['step' => 'due-1']);
         $Due1->postpone(1_699_999_990);
         $Future = new Job(DrainChainHandler::class, ['step' => 'future-300']);
         $Future->postpone(1_700_000_300);

         $Queue->enqueue($Due2);
         $Queue->enqueue($Future);
         $Queue->enqueue($Due1);

         $firstCount = $Worker->drain(max: 1, ignoreDelay: false);
         $secondCount = $Worker->drain(max: 0, ignoreDelay: false);

         yield assert(
            assertion: $negThrew === true
               && $firstCount === 1
               && $secondCount === 1
               && DrainChainHandler::$order === ['due-1', 'due-2']
               && $Queue->count() === 1,
            description: 'Worker::drain() runs due jobs in due order up to $max and leaves delayed jobs queued when ignoreDelay is false'
         );

         // # 3. ignoreDelay: true drains delayed chains (A -> delayed B -> delayed C) in due order via real File claim path
         DrainChainHandler::$order = [];
         DrainChainHandler::$Target = $Queue;
         DrainChainHandler::$baseTime = $Clock->time;

         $ChainA = new Job(DrainChainHandler::class, [
            'step' => 'chain-A',
            'spawn' => 'chain-B',
            'spawnDelay' => 600,
            'grandchild' => 'chain-C',
            'grandchildDelay' => 3600,
         ]);
         $ChainA->postpone(1_700_000_120);
         $Queue->enqueue($ChainA);

         // Existing future-300 is due at +300 (after chain-A at +120, before chain-B at +600 and chain-C at +3600)
         $chainCount = $Worker->drain(ignoreDelay: true);

         yield assert(
            assertion: $chainCount === 4
               && DrainChainHandler::$order === ['chain-A', 'future-300', 'chain-B', 'chain-C']
               && $Queue->count() === 0
               && $Queues->Config->Clock === $Clock,
            description: 'Worker::drain(ignoreDelay: true) drains delayed chains in exact due order through the real driver and restores Config::$Clock'
         );

         // # 4. OnFailure hands failures immediately to the closure (buried, no backoff retry loop) and keeps draining
         DrainChainHandler::$order = [];
         DrainChainHandler::$Target = null;
         $failedEvents = [];
         $capturedFailures = [];

         $Bad = new Job(DrainChainHandler::class, ['step' => 'bad', 'fail' => true]);
         $Bad->postpone(1_700_000_010);
         $Good = new Job(DrainChainHandler::class, ['step' => 'after-bad']);
         $Good->postpone(1_700_000_020);
         $Queue->enqueue($Bad);
         $Queue->enqueue($Good);

         $cbCount = $Worker->drain(
            ignoreDelay: true,
            OnFailure: static function (Job $Job, Throwable $Throwable) use (&$capturedFailures): void {
               $capturedFailures[] = [$Job->payload['step'] ?? '', $Throwable->getMessage()];
            }
         );

         yield assert(
            assertion: $cbCount === 2
               && DrainChainHandler::$order === ['bad', 'after-bad']
               && $capturedFailures === [['bad', 'boom:bad']]
               && count($failedEvents) === 1
               && ($failedEvents[0][2] ?? null) === false
               && $Queue->count() === 0,
            description: 'Worker::drain(OnFailure: ...) buries failing jobs immediately, invokes the callback without retrying, and continues draining'
         );

         // # 5. Cooperative $Job->renew() is bound during handle() (Worker AND Sync::enqueue()) and detached in finally even on throw
         RenewProbeHandler::$results = [];
         RenewProbeHandler::$LastJob = null;
         RenewProbeHandler::$shouldThrow = false;
         RenewProbeHandler::$StopWorker = null;

         // 5a. Sync::enqueue() directly binds $Job->bind() and unbinds in finally (both on success and on throw)
         $SyncDirect = new Queues(['driver' => 'sync', 'clock' => $Clock, 'attempts' => 2]);
         /** @var Sync $SyncDirectDriver */
         $SyncDirectDriver = $SyncDirect->Drivers->fetch('sync');
         $SyncDirectJob = new Job(RenewProbeHandler::class, ['step' => 'sync-direct']);
         $SyncDirect->fetch('default')->enqueue($SyncDirectJob);
         $syncDirectDetachedThrew = false;
         try {
            $SyncDirectJob->renew();
         }
         catch (RuntimeException) {
            $syncDirectDetachedThrew = true;
         }

         $SyncThrow = new Queues(['driver' => 'sync', 'clock' => $Clock, 'attempts' => 1]);
         $FailingSyncJob = new Job(RenewProbeHandler::class, ['step' => 'sync-throw']);
         RenewProbeHandler::$shouldThrow = true;
         $SyncThrow->fetch('default')->enqueue($FailingSyncJob);
         RenewProbeHandler::$shouldThrow = false;
         $syncThrowDetachedThrew = false;
         try {
            $FailingSyncJob->renew();
         }
         catch (RuntimeException) {
            $syncThrowDetachedThrew = true;
         }

         // 5b. Worker::drain() binds $Job->renew(), detaches in finally on throw, and honors $Worker->stop() inside a handler
         RenewProbeHandler::$results = [];
         $SyncQueues = new Queues(['driver' => 'sync', 'clock' => $Clock, 'attempts' => 1]);
         $SyncDriver = $SyncQueues->Drivers->fetch('sync');
         $SyncQueue = $SyncQueues->fetch('default');
         $SyncJob1 = new Job(RenewProbeHandler::class, ['step' => 'stop-here']);
         $SyncJob2 = new Job(RenewProbeHandler::class, ['step' => 'should-not-run']);
         $SyncDriver->release('default', $SyncJob1, 0);
         $SyncDriver->release('default', $SyncJob2, 0);
         $SyncWorker = new Worker($SyncQueue, $SyncQueues->Config);
         RenewProbeHandler::$StopWorker = $SyncWorker;
         RenewProbeHandler::$shouldThrow = true;
         $syncDrained = $SyncWorker->drain();
         RenewProbeHandler::$StopWorker = null;
         RenewProbeHandler::$shouldThrow = false;

         $detachedAfterThrow = false;
         try {
            RenewProbeHandler::$LastJob?->renew();
         }
         catch (RuntimeException) {
            $detachedAfterThrow = true;
         }

         yield assert(
            assertion: count($SyncDirectDriver->Processed['default'] ?? []) === 1
               && ($SyncDirectDriver->Failed['default'] ?? []) === []
               && $syncDirectDetachedThrew === true
               && $syncThrowDetachedThrew === true
               && $syncDrained === 1
               && RenewProbeHandler::$results === [true]
               && $detachedAfterThrow === true
               && $SyncQueue->count() === 1,
            description: 'Sync::enqueue() and Worker bind $Job->renew() for the handler, detach it in finally even when throwing, and drain() halts on $Worker->stop()'
         );

         // # 6. drain(OnFailure: ...) handles bury() throwing (rethrows without calling OnFailure) & bury() returning false (emits Failed cause + calls OnFailure),
         //      and drain(ignoreDelay: true) preserves deprecated Config::$clock Closure
         $failedEvents = [];
         $BuryConfig = new Config(['attempts' => 1]);
         $BuryDriver = new DrainBuryProbeDriver($BuryConfig);
         $BuryQueue = new Queue('default', $BuryDriver);
         $BuryWorker = new Worker($BuryQueue, $BuryConfig);

         $BuryDriver->buryThrows = true;
         $BuryQueue->enqueue(new Job(DrainChainHandler::class, ['step' => 'bury-throw', 'fail' => true]));
         $onFailCalledOnThrow = false;
         $buryThrowMsg = '';
         try {
            $BuryWorker->drain(OnFailure: static function () use (&$onFailCalledOnThrow): void {
               $onFailCalledOnThrow = true;
            });
         }
         catch (RuntimeException $Exception) {
            $buryThrowMsg = $Exception->getMessage();
         }

         $failedEvents = [];
         $BuryDriver->buryThrows = false;
         $BuryDriver->buryReturnsFalse = true;
         $BuryQueue->enqueue(new Job(DrainChainHandler::class, ['step' => 'bury-false', 'fail' => true]));
         $onFailCalledOnFalse = false;
         $BuryWorker->drain(OnFailure: static function () use (&$onFailCalledOnFalse): void {
            $onFailCalledOnFalse = true;
         });
         $buryFalseCause = $failedEvents[0][1] ?? null;

         // Deprecated Config::$clock Closure preservation
         $legacyClosure = static fn (): int => 1_700_000_000;
         $LegacyQueues = new Queues(['driver' => 'file', 'path' => "{$dir}/legacy-clock", 'clock' => $legacyClosure]);
         $LegacyQueue = $LegacyQueues->fetch('default');
         $LegacyJob = new Job(DrainChainHandler::class, ['step' => 'legacy-clk']);
         $LegacyJob->postpone(1_700_000_500);
         $LegacyQueue->enqueue($LegacyJob);
         $LegacyWorker = new Worker($LegacyQueue, $LegacyQueues->Config);
         $legacyDrained = $LegacyWorker->drain(ignoreDelay: true);

         yield assert(
            assertion: $onFailCalledOnThrow === false
               && str_contains($buryThrowMsg, 'bury driver down')
               && $onFailCalledOnFalse === true
               && $buryFalseCause instanceof RuntimeException
               && str_contains($buryFalseCause->getMessage(), 'Failed to bury job')
               && $legacyDrained === 1
               && $LegacyQueues->Config->clock === $legacyClosure,
            description: 'drain(OnFailure) rethrows on bury() exception without invoking callback, emits Failed cause on bury() false, and drain(ignoreDelay: true) preserves deprecated Config::$clock'
         );
      }
      finally {
         DrainChainHandler::$Target = null;
         RenewProbeHandler::$StopWorker = null;
         RenewProbeHandler::$shouldThrow = false;
         $Emitter->forget(Events::Failed, $onFailed);
         remove_recursively($dir);
      }
   }
);
