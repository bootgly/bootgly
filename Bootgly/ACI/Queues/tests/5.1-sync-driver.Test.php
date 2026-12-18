<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Drivers\Sync;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


final class Q51FlakyHandler implements Handler
{
   public static int $calls = 0;

   /** @var array<int,array<string,mixed>> */
   public static array $handled = [];


   public function handle (Job $Job): void
   {
      self::$calls++;
      $failTimes = (int) ($Job->payload['failTimes'] ?? 0);
      if (self::$calls <= $failTimes) {
         throw new RuntimeException("transient failure #" . self::$calls);
      }

      self::$handled[] = $Job->payload;
   }
}


return new Test(
   description: 'Queues\\Drivers\\Sync: synchronous in-memory execution, event order, retry/bury parity and QUEUE-9 failed-enqueue guard',
   test: new Assertions(Case: function (): Generator {
      // # 1. Happy path + event order (Dispatch BEFORE Processed)
      Q51FlakyHandler::$calls = 0;
      Q51FlakyHandler::$handled = [];

      $order = [];
      $dispatchAvailable = [];
      $Emitter = Emitter::$Instance;
      $onDispatch = static function (Emission $E) use (&$order, &$dispatchAvailable): void {
         $order[] = 'dispatch:' . $E->payload[0];
         $dispatchAvailable[] = $E->payload[1]->available > 0;
      };
      $onProcessed = static function (Emission $E) use (&$order): void {
         $order[] = 'processed:' . $E->payload[0]->payload['tag'];
      };
      $onFailed = static function (Emission $E) use (&$order): void {
         $order[] = 'failed:' . ($E->payload[2] ? 'retry' : 'buried');
      };

      $Emitter->listen(Events::Dispatch, $onDispatch);
      $Emitter->listen(Events::Processed, $onProcessed);
      $Emitter->listen(Events::Failed, $onFailed);

      try {
         $Queues = new Queues(['driver' => 'sync', 'attempts' => 3]);
         $Driver = $Queues->Drivers->fetch();
         $Queue = $Queues->fetch('emails');

         $Job = new Job(Q51FlakyHandler::class, ['tag' => 'ok', 'failTimes' => 0]);
         $enqueued = $Queue->enqueue($Job);

         // # 2. Retry parity: fail once, succeed on try 2
         Q51FlakyHandler::$calls = 0;
         $RetryJob = new Job(Q51FlakyHandler::class, ['tag' => 'flaky', 'failTimes' => 1]);
         $Queue->enqueue($RetryJob);

         // # 3. Dead-letter parity: exhaust all 3 attempts without throwing out of enqueue()
         Q51FlakyHandler::$calls = 0;
         $DeadJob = new Job(Q51FlakyHandler::class, ['tag' => 'dead', 'failTimes' => 99]);
         $deadEnqueued = $Queue->enqueue($DeadJob);

         // # 4. Defense in depth: non-Handler class is refused and dead-lettered
         /** @phpstan-ignore argument.type */
         $BadJob = new Job(stdClass::class, ['tag' => 'bad']);
         $Queue->enqueue($BadJob);

         $isSync = $Driver instanceof Sync;
         $processedCount = $isSync ? count($Driver->Processed['emails'] ?? []) : -1;
         $failedCount = $isSync ? count($Driver->Failed['emails'] ?? []) : -1;
         $readyCount = $Queue->count();
         $idleReserve = $Queue->reserve();

         // # 5. Contract methods: Drivers::check(), release → reserve → complete → clear
         $driverKnown = $Queues->Drivers->check('sync');
         $driverUnknown = $Queues->Drivers->check('does-not-exist');
         $Manual = new Job(Q51FlakyHandler::class, ['tag' => 'manual']);
         $Queue->release($Manual, 0);
         $afterRelease = $Queue->count();
         $Claimed = $Queue->reserve();
         $Queue->complete($Manual);
         $afterManualComplete = $isSync ? count($Driver->Processed['emails'] ?? []) : -1;
         $Queue->clear();
         $afterClearProcessed = $isSync ? count($Driver->Processed['emails'] ?? []) : -1;
         $afterClearFailed = $isSync ? count($Driver->Failed['emails'] ?? []) : -1;
      }
      finally {
         $Emitter->forget(Events::Dispatch, $onDispatch);
         $Emitter->forget(Events::Processed, $onProcessed);
         $Emitter->forget(Events::Failed, $onFailed);
      }

      yield new Assertion(description: 'Sync executes synchronously, stamps Dispatch availability, preserves event order and matches Worker retry/bury parity')
         ->expect([
            'isSync' => $isSync,
            'driverKnown' => $driverKnown,
            'driverUnknown' => $driverUnknown,
            'enqueued' => $enqueued,
            'deadEnqueued' => $deadEnqueued,
            'processedCount' => $processedCount,
            'failedCount' => $failedCount,
            'readyCount' => $readyCount,
            'idleReserve' => $idleReserve,
            'retryAttempts' => $RetryJob->attempts,
            'deadAttempts' => $DeadJob->attempts,
            'afterRelease' => $afterRelease,
            'claimedId' => $Claimed?->id === $Manual->id,
            'afterManualComplete' => $afterManualComplete,
            'afterClearProcessed' => $afterClearProcessed,
            'afterClearFailed' => $afterClearFailed,
            'dispatchAvailable' => $dispatchAvailable,
            'order' => $order,
         ], Op::Identical, [
            'isSync' => true,
            'driverKnown' => true,
            'driverUnknown' => false,
            'enqueued' => true,
            'deadEnqueued' => true,
            'processedCount' => 2,
            'failedCount' => 2,
            'readyCount' => 0,
            'idleReserve' => null,
            'retryAttempts' => 1,
            'deadAttempts' => 2,
            'afterRelease' => 1,
            'claimedId' => true,
            'afterManualComplete' => 3,
            'afterClearProcessed' => 0,
            'afterClearFailed' => 0,
            'dispatchAvailable' => [true, true, true, true],
            'order' => [
               'dispatch:emails',
               'processed:ok',
               'dispatch:emails',
               'failed:retry',
               'processed:flaky',
               'dispatch:emails',
               'failed:retry',
               'failed:retry',
               'failed:buried',
               'dispatch:emails',
               'failed:retry',
               'failed:retry',
               'failed:buried',
            ],
         ])
         ->assert();

      // # 6. Failed File enqueue throws RuntimeException and must NOT emit Events::Dispatch
      $dir = Temporaries::reserve('queue9');
      $filePath = "{$dir}/not-a-dir";
      file_put_contents($filePath, 'blocker');

      $dispatched = 0;
      $countDispatch = static function () use (&$dispatched): void {
         $dispatched++;
      };
      $Emitter->listen(Events::Dispatch, $countDispatch);
      $enqueueError = '';
      try {
         $FileQueues = new Queues(['driver' => 'file', 'path' => $filePath]);
         $FileQueues->fetch('default')->enqueue(new Job(Q51FlakyHandler::class));
      }
      catch (RuntimeException $Exception) {
         $enqueueError = $Exception->getMessage();
      }
      finally {
         $Emitter->forget(Events::Dispatch, $countDispatch);
      }

      yield new Assertion(description: 'Queue::enqueue() throws RuntimeException and does not emit Dispatch when ready/ cannot be created')
         ->expect([
            'error' => $enqueueError,
            'dispatched' => $dispatched,
         ], Op::Identical, [
            'error' => "Failed to create queue directory: {$filePath}/default/ready",
            'dispatched' => 0,
         ])
         ->assert();
   }),
);
