<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process\Supervisor;
use Bootgly\ACI\Process\Supervisor\Restarts;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Handler;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Worker;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


final class Q36SupervisedHandler implements Handler
{
   /** @var array<int,string> */
   public static array $retained = [];


   public function handle (Job $Job): void
   {
      $dir = (string) ($Job->payload['dir'] ?? '');
      $id = (string) ($Job->payload['id'] ?? '0');

      // # Simulate a hard worker crash (SIGKILL) on the first execution of a poison-once job
      if (($Job->payload['crashOnce'] ?? false) === true) {
         $flag = "{$dir}/crashed-{$id}.flag";
         if (is_file($flag) === false) {
            file_put_contents($flag, (string) posix_getpid());
            posix_kill(posix_getpid(), SIGKILL);
         }
      }

      if (isset($Job->payload['allocateMB'])) {
         self::$retained[] = str_repeat('M', (int) $Job->payload['allocateMB'] * 1024 * 1024);
      }

      if (isset($Job->payload['startedFile'])) {
         file_put_contents((string) $Job->payload['startedFile'], (string) posix_getpid());
      }

      if (isset($Job->payload['sleepMs'])) {
         usleep((int) $Job->payload['sleepMs'] * 1_000);
      }

      // Append PID record for exact-delivery verification
      file_put_contents("{$dir}/done-{$id}.log", posix_getpid() . "\n", FILE_APPEND | LOCK_EX);
   }
}


return new Test(
   description: 'Supervised queue consumption: multi-worker empty termination, crash+refork+visibility recovery, memory recycle and graceful drain',
   skip: function_exists('pcntl_fork') === false
      || function_exists('pcntl_signal') === false
      || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $dir = Temporaries::reserve('queue-supervised');

      // # 1. Multi-worker (3 workers) --stop-when-empty: 18 jobs each processed exactly once
      $p1 = "{$dir}/parallel";
      mkdir($p1, 0775, true);
      $Config1 = new Config(['path' => "{$p1}/q"]);
      $Producer1 = new Queues($Config1);
      $Queue1 = $Producer1->fetch('default');
      for ($i = 0; $i < 18; $i++) {
         $Queue1->enqueue(new Job(Q36SupervisedHandler::class, ['dir' => $p1, 'id' => (string) $i]));
      }

      $Sup1 = new Supervisor(workers: 3, Restarts: Restarts::Failure, drain: 5.0);
      $ok1 = $Sup1->run(static function () use ($Config1): int {
         $Queues = new Queues($Config1);
         $Worker = new Worker($Queues->fetch('default'), $Queues->Config);

         return $Worker->run(sleep: 0.01, recover: 0.0, stopWhenEmpty: true);
      });

      $exactOnce = true;
      for ($i = 0; $i < 18; $i++) {
         $lines = @file("{$p1}/done-{$i}.log", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
         if (is_array($lines) === false || count($lines) !== 1) {
            $exactOnce = false;
            break;
         }
      }

      yield new Assertion(description: '3 supervised workers drain 18 jobs exactly once and exit cleanly on stopWhenEmpty')
         ->expect([
            'ok' => $ok1,
            'exactOnce' => $exactOnce,
            'remaining' => $Queue1->count(),
            'crashes' => $Sup1->crashes,
            'restarts' => $Sup1->restarts,
         ], Op::Identical, [
            'ok' => true,
            'exactOnce' => true,
            'remaining' => 0,
            'crashes' => 0,
            'restarts' => 0,
         ])
         ->assert();

      // # 2. Worker hard crash (SIGKILL) mid-job → Supervisor reforks → visibility timeout recovers job
      $p2 = "{$dir}/crash";
      mkdir($p2, 0775, true);
      $Config2 = new Config(['path' => "{$p2}/q", 'visibility' => 1]);
      $Producer2 = new Queues($Config2);
      $Queue2 = $Producer2->fetch('default');
      $Queue2->enqueue(new Job(Q36SupervisedHandler::class, ['dir' => $p2, 'id' => 'poison', 'crashOnce' => true]));
      $Queue2->enqueue(new Job(Q36SupervisedHandler::class, ['dir' => $p2, 'id' => 'after']));

      $Sup2 = new Supervisor(
         workers: 1,
         Restarts: Restarts::Failure,
         backoff: 0.05,
         backoffCap: 0.2,
         drain: 5.0
      );
      $ok2 = $Sup2->run(static function () use ($Config2, $p2): int {
         $Queues = new Queues($Config2);
         $Queue = $Queues->fetch('default');
         $Worker = new Worker($Queue, $Queues->Config);

         // Wait until both jobs complete (reaper recovers the stale claim once visibility=1s passes)
         $Loop = new Bootgly\ACI\Events\Watcher();
         $Loop->repeat(0.05, static function () use ($Loop, $p2): void {
            if (is_file("{$p2}/done-poison.log") && is_file("{$p2}/done-after.log")) {
               $Loop->destroy();
            }
         });
         $Loop->defer($Loop->Clock->tick + 6_000_000_000, static function () use ($Loop): void {
            $Loop->destroy();
         });

         $code = $Worker->run(sleep: 0.05, recover: 0.2, Loop: $Loop);
         $Loop->destroy();

         return $code;
      });

      yield new Assertion(description: 'A SIGKILLed worker is reforked and its stale reserved job is recovered and delivered once visibility expires')
         ->expect([
            'ok' => $ok2,
            'crashes' => $Sup2->crashes >= 1,
            'restarts' => $Sup2->restarts >= 1,
            'poisonDelivered' => is_file("{$p2}/done-poison.log"),
            'afterDelivered' => is_file("{$p2}/done-after.log"),
            'remaining' => $Queue2->count(),
         ], Op::Identical, [
            'ok' => true,
            'crashes' => true,
            'restarts' => true,
            'poisonDelivered' => true,
            'afterDelivered' => true,
            'remaining' => 0,
         ])
         ->assert();

      // # 3. Memory limit recycle (exit 75) under Supervisor: immediate refork with fresh PID finishes queue
      $p3 = "{$dir}/memory";
      mkdir($p3, 0775, true);
      $Config3 = new Config(['path' => "{$p3}/q"]);
      $Producer3 = new Queues($Config3);
      $Queue3 = $Producer3->fetch('default');
      $Heavy3 = new Job(Q36SupervisedHandler::class, ['dir' => $p3, 'id' => 'heavy', 'allocateMB' => 8]);
      $Heavy3->postpone(time() - 2);
      $Next3 = new Job(Q36SupervisedHandler::class, ['dir' => $p3, 'id' => 'next']);
      $Next3->postpone(time() - 1);
      $Queue3->enqueue($Heavy3);
      $Queue3->enqueue($Next3);

      $ceiling = memory_get_usage(true) + (4 * 1024 * 1024);
      $Sup3 = new Supervisor(workers: 1, Restarts: Restarts::Failure, backoff: 10.0, drain: 5.0);
      $ok3 = $Sup3->run(static function () use ($Config3, $ceiling): int {
         $Queues = new Queues($Config3);
         $Worker = new Worker($Queues->fetch('default'), $Queues->Config);

         return $Worker->run(sleep: 0.01, recover: 0.0, memory: $ceiling, stopWhenEmpty: true);
      });

      $pidHeavy = trim((string) @file_get_contents("{$p3}/done-heavy.log"));
      $pidNext = trim((string) @file_get_contents("{$p3}/done-next.log"));

      yield new Assertion(description: 'Memory recycle exits 75, reforks immediately with a new PID and completes remaining jobs')
         ->expect([
            'ok' => $ok3,
            'recycles' => $Sup3->recycles,
            'crashes' => $Sup3->crashes,
            'distinctPIDs' => $pidHeavy !== '' && $pidNext !== '' && $pidHeavy !== $pidNext,
            'remaining' => $Queue3->count(),
         ], Op::Identical, [
            'ok' => true,
            'recycles' => 1,
            'crashes' => 0,
            'distinctPIDs' => true,
            'remaining' => 0,
         ])
         ->assert();

      // # 4. Graceful drain on SIGTERM: in-flight job completes, backlog stays untouched in ready/
      $p4 = "{$dir}/drain";
      mkdir($p4, 0775, true);
      $Config4 = new Config(['path' => "{$p4}/q"]);
      $Producer4 = new Queues($Config4);
      $Queue4 = $Producer4->fetch('default');
      $startedFile = "{$p4}/inflight.started";
      $Queue4->enqueue(new Job(Q36SupervisedHandler::class, [
         'dir' => $p4,
         'id' => 'inflight',
         'startedFile' => $startedFile,
         'sleepMs' => 100,
      ]));

      $parentPID = posix_getpid();
      $signaller = pcntl_fork();
      if ($signaller === 0) {
         $deadline = hrtime(true) + 3_000_000_000;
         while (is_file($startedFile) === false && hrtime(true) < $deadline) {
            usleep(5_000);
         }
         // Enqueue a immediately-due backlog job while inflight is running, then signal SIGTERM
         $BacklogQueue = (new Queues($Config4))->fetch('default');
         $BacklogQueue->enqueue(new Job(Q36SupervisedHandler::class, ['dir' => $p4, 'id' => 'backlog']));
         posix_kill($parentPID, SIGTERM);
         exit(0);
      }

      $Sup4 = new Supervisor(workers: 1, Restarts: Restarts::Failure, drain: 5.0);
      try {
         $ok4 = $Sup4->run(static function () use ($Config4): int {
            $Queues = new Queues($Config4);
            $Worker = new Worker($Queues->fetch('default'), $Queues->Config);

            return $Worker->run(sleep: 0.01, recover: 0.0);
         });
      }
      finally {
         if ($signaller > 0) {
            pcntl_waitpid($signaller, $sigStatus);
         }
      }

      yield new Assertion(description: 'Graceful drain on SIGTERM finishes the in-flight job cleanly and preserves remaining backlog')
         ->expect([
            'ok' => $ok4,
            'draining' => $Sup4->draining,
            'inflightDone' => is_file("{$p4}/done-inflight.log"),
            'backlogUntouched' => is_file("{$p4}/done-backlog.log") === false && $Queue4->count() === 1,
         ], Op::Identical, [
            'ok' => true,
            'draining' => true,
            'inflightDone' => true,
            'backlogUntouched' => true,
         ])
         ->assert();
   }),
);
