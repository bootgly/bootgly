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
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Observability\Metrics;
use Bootgly\ACI\Observability\Probes\Lag;
use Bootgly\ACI\Process\Supervisor;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Worker;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


final class Q35Handler implements Handler
{
   /** @var array<int,int> */
   public static array $seen = [];

   /** @var array<int,string> */
   public static array $retained = [];


   public function handle (Job $Job): void
   {
      if (isset($Job->payload['seq'])) {
         self::$seen[] = (int) $Job->payload['seq'];
      }
      if (isset($Job->payload['allocateMB'])) {
         $mb = (int) $Job->payload['allocateMB'];
         self::$retained[] = str_repeat('X', $mb * 1024 * 1024);
      }
      if (isset($Job->payload['started'])) {
         file_put_contents((string) $Job->payload['started'], (string) posix_getpid());
      }
      if (isset($Job->payload['sleepMs'])) {
         usleep((int) $Job->payload['sleepMs'] * 1_000);
      }
      if (isset($Job->payload['writeFile'])) {
         file_put_contents((string) $Job->payload['writeFile'], 'done');
      }
   }
}


return new Test(
   description: 'Queues\\Worker::run(): Watcher loop, burst drain, stopWhenEmpty, memory recycle (75), SIGTERM drain and QUEUE-15',
   test: new Assertions(Case: function (): Generator {
      $dir = Temporaries::reserve('worker-loop');

      // # 1. Validation bounds
      $Queues = new Queues(['path' => "{$dir}/bounds"]);
      $Worker = new Worker($Queues->fetch('default'), $Queues->Config);
      $invalid = [];
      foreach ([
         static fn () => $Worker->run(sleep: 0.0),
         static fn () => $Worker->run(sleep: Watcher::HORIZON + 1.0),
         static fn () => $Worker->run(recover: -1.0),
         static fn () => $Worker->run(recover: Watcher::HORIZON + 1.0),
         static fn () => $Worker->run(memory: -1),
         static fn () => $Worker->run(memory: 'not-a-size'),
      ] as $case) {
         try {
            $case();
            $invalid[] = false;
         }
         catch (InvalidArgumentException) {
            $invalid[] = true;
         }
      }

      yield new Assertion(description: 'Worker::run() rejects invalid sleep, recover, over-horizon and memory arguments')
         ->expect($invalid, Op::Identical, array_fill(0, 6, true))
         ->assert();

      // # 2. Burst drain (> BURST = 16) + stopWhenEmpty + injected Watcher preservation (H5) + Probes\Lag
      Q35Handler::$seen = [];
      $BurstQueues = new Queues(['path' => "{$dir}/burst"]);
      $BurstQueue = $BurstQueues->fetch('default');
      for ($i = 0; $i < 25; $i++) {
         $BurstQueue->enqueue(new Job(Q35Handler::class, ['seq' => $i]));
      }

      $Loop = new Watcher();
      $Metrics = new Metrics();
      $Lag = new Lag($Metrics, $Loop, interval: 0.005);
      $callerTimerId = $Loop->repeat(60.0, static function (): void {});

      $BurstWorker = new Worker($BurstQueue, $BurstQueues->Config);
      $exitCode = $BurstWorker->run(
         sleep: 0.01,
         recover: 0.0,
         stopWhenEmpty: true,
         Loop: $Loop
      );
      // External Watcher must remain reusable (R2-H1): $Loop->loop restored, caller timers intact
      $loopReusable = $Loop->loop === true;
      $callerTimerSurvived = $Loop->cancel($callerTimerId);
      $lagTimerSurvived = $Loop->cancel($Lag->timer);

      // Re-running Worker::run() on the same external Watcher processes newly enqueued jobs
      $BurstQueue->enqueue(new Job(Q35Handler::class, ['seq' => 25]));
      $exitCode2 = $BurstWorker->run(
         sleep: 0.01,
         recover: 0.0,
         stopWhenEmpty: true,
         Loop: $Loop
      );

      // Caller can still drive its own timers on the shared Watcher after Worker::run() returns
      $callerRanAfter = false;
      $Loop->defer($Loop->Clock->tick + 5_000_000, static function () use (&$callerRanAfter): void {
         $callerRanAfter = true;
      });
      $Loop->loop();
      $Loop->destroy();

      // Stopping Worker then explicitly destroying the shared Watcher must NOT resurrect $Loop->loop (R3-M2)
      $DestroyedLoop = new Watcher();
      $DestroyedWorker = new Worker($BurstQueue, $BurstQueues->Config);
      $DestroyedLoop->defer($DestroyedLoop->Clock->tick, static function () use ($DestroyedWorker, $DestroyedLoop): void {
         $DestroyedWorker->stop();
         $DestroyedLoop->destroy();
      });
      $DestroyedWorker->run(sleep: 0.01, recover: 0.0, Loop: $DestroyedLoop);
      $stayedDestroyed = $DestroyedLoop->loop === false;

      yield new Assertion(description: 'Worker::run(stopWhenEmpty: true) drains > BURST jobs, keeps shared Watcher reusable and respects caller destroy()')
         ->expect([
            'exitCode' => $exitCode,
            'exitCode2' => $exitCode2,
            'processed2' => $BurstWorker->processed,
            'seenCount' => count(Q35Handler::$seen),
            'remaining' => $BurstQueue->count(),
            'memoryDisabled' => $BurstWorker->memory,
            'loopReusable' => $loopReusable,
            'callerTimerSurvived' => $callerTimerSurvived,
            'lagTimerSurvived' => $lagTimerSurvived,
            'callerRanAfter' => $callerRanAfter,
            'stayedDestroyed' => $stayedDestroyed,
         ], Op::Identical, [
            'exitCode' => 0,
            'exitCode2' => 0,
            'processed2' => 1,
            'seenCount' => 26,
            'remaining' => 0,
            'memoryDisabled' => 0,
            'loopReusable' => true,
            'callerTimerSurvived' => true,
            'lagTimerSurvived' => true,
            'callerRanAfter' => true,
            'stayedDestroyed' => true,
         ])
         ->assert();

      // # 3. QUEUE-15: a throwing Processed listener must NOT re-execute a completed job
      Q35Handler::$seen = [];
      $Q15Queues = new Queues(['path' => "{$dir}/q15", 'attempts' => 3]);
      $Q15Queue = $Q15Queues->fetch('default');
      $Q15Queue->enqueue(new Job(Q35Handler::class, ['seq' => 77]));

      $listenerNotified = 0;
      $previousReporters = Throwables::$reporters;
      Throwables::$reporters[] = static function (Throwable $Throwable) use (&$listenerNotified): void {
         if ($Throwable->getMessage() === 'broken-metrics-listener') {
            $listenerNotified++;
         }
      };
      $Broken = static function (): void {
         throw new RuntimeException('broken-metrics-listener');
      };
      Emitter::$Instance->listen(Events::Processed, $Broken);

      try {
         $Q15Worker = new Worker($Q15Queue, $Q15Queues->Config);
         $Q15Worker->run(sleep: 0.01, recover: 0.0, stopWhenEmpty: true);
      }
      finally {
         Emitter::$Instance->forget(Events::Processed, $Broken);
         Throwables::$reporters = $previousReporters;
      }

      yield new Assertion(description: 'A throwing Processed listener is isolated and never re-executes a completed job (QUEUE-15)')
         ->expect([
            'seen' => Q35Handler::$seen,
            'remaining' => $Q15Queue->count(),
            'notified' => $listenerNotified,
         ], Op::Identical, [
            'seen' => [77],
            'remaining' => 0,
            'notified' => 1,
         ])
         ->assert();

      // # 4. Memory ceiling triggers clean RECYCLE (75) after completing the current job
      Q35Handler::$seen = [];
      Q35Handler::$retained = [];
      $MemQueues = new Queues(['path' => "{$dir}/mem"]);
      $MemQueue = $MemQueues->fetch('default');
      $Heavy = new Job(Q35Handler::class, ['seq' => 1, 'allocateMB' => 8]);
      $Heavy->postpone(time() - 2);
      $Second = new Job(Q35Handler::class, ['seq' => 2]);
      $Second->postpone(time() - 1);
      $MemQueue->enqueue($Heavy);
      $MemQueue->enqueue($Second);

      $ceiling = memory_get_usage(true) + (4 * 1024 * 1024);
      $MemWorker = new Worker($MemQueue, $MemQueues->Config);
      $memExit = $MemWorker->run(sleep: 0.01, recover: 0.0, memory: $ceiling, stopWhenEmpty: true);
      Q35Handler::$retained = [];

      yield new Assertion(description: 'Crossing the memory ceiling completes the current job, leaves remaining jobs intact and returns Supervisor::RECYCLE (75)')
         ->expect([
            'exitCode' => $memExit,
            'recycled' => $MemWorker->recycled,
            'effectiveMemory' => $MemWorker->memory === $ceiling,
            'seen' => Q35Handler::$seen,
            'remaining' => $MemQueue->count(),
         ], Op::Identical, [
            'exitCode' => Supervisor::RECYCLE,
            'recycled' => true,
            'effectiveMemory' => true,
            'seen' => [1],
            'remaining' => 1,
         ])
         ->assert();

      // # 5. SIGTERM during an in-flight job completes it cleanly without reserving the next job
      if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
         $SigQueues = new Queues(['path' => "{$dir}/sig"]);
         $SigQueue = $SigQueues->fetch('default');
         $startedFile = "{$dir}/sig.started";
         $marker = "{$dir}/sig.done";
         $Slow = new Job(Q35Handler::class, ['started' => $startedFile, 'sleepMs' => 100, 'writeFile' => $marker]);
         $Slow->postpone(time() - 2);
         $Next = new Job(Q35Handler::class, ['seq' => 999]);
         $Next->postpone(time() - 1);
         $SigQueue->enqueue($Slow);
         $SigQueue->enqueue($Next);

         $child = pcntl_fork();
         if ($child === 0) {
            $ChildWorker = new Worker($SigQueue, $SigQueues->Config);
            $code = $ChildWorker->run(sleep: 0.01, recover: 0.0);
            exit($code);
         }

         // Synchronize on handler start before sending SIGTERM (no blind sleep race)
         $waitDeadline = hrtime(true) + 3_000_000_000;
         while (is_file($startedFile) === false && hrtime(true) < $waitDeadline) {
            usleep(5_000);
         }
         posix_kill($child, SIGTERM);
         pcntl_waitpid($child, $status);
         $childExit = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;

         yield new Assertion(description: 'SIGTERM mid-job lets the in-flight job finish, leaves the next job ready and exits 0')
            ->expect([
               'childExit' => $childExit,
               'inFlightCompleted' => @file_get_contents($marker) === 'done',
               'nextJobPreserved' => $SigQueue->count() === 1,
            ], Op::Identical, [
               'childExit' => 0,
               'inFlightCompleted' => true,
               'nextJobPreserved' => true,
            ])
            ->assert();
      }
   }),
);
