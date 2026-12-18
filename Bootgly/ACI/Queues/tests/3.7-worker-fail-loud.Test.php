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


use function chmod;
use function count;
use function function_exists;
use function mkdir;
use function posix_geteuid;
use function str_contains;
use Generator;
use RuntimeException;
use Throwable;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Queues;
use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Driver;
use Bootgly\ACI\Queues\Events;
use Bootgly\ACI\Queues\Job;
use Bootgly\ACI\Queues\Queue;
use Bootgly\ACI\Queues\tests\Recorder;
use Bootgly\ACI\Queues\tests\Thrower;
use Bootgly\ACI\Queues\Worker;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/Recorder.php';
require_once __DIR__ . '/Thrower.php';


final class Q37FailingDriver extends Driver
{
   public bool $failComplete = false;
   public bool $failRelease = false;
   public bool $failBury = false;
   public bool $throwOnComplete = false;
   public int $releaseCalls = 0;
   public int $buryCalls = 0;
   private null|Job $Next = null;


   public function enqueue (string $queue, Job $Job): bool
   {
      $this->Next = $Job;

      return true;
   }

   public function reserve (string $queue): null|Job
   {
      $Job = $this->Next;
      $this->Next = null;

      return $Job;
   }

   public function complete (string $queue, Job $Job): bool
   {
      if ($this->throwOnComplete === true) {
         throw new RuntimeException('complete transport error');
      }

      return $this->failComplete === false;
   }

   public function release (string $queue, Job $Job, int $delay = 0): bool
   {
      $this->releaseCalls++;

      return $this->failRelease === false;
   }

   public function bury (string $queue, Job $Job): bool
   {
      $this->buryCalls++;

      return $this->failBury === false;
   }

   public function recover (string $queue): int
   {
      return 0;
   }

   public function count (string $queue): int
   {
      return $this->Next !== null ? 1 : 0;
   }

   public function clear (string $queue): bool
   {
      $this->Next = null;

      return true;
   }
}


return new Test(
   description: 'Queues\\Worker: complete(), release(), and bury() failures emit Failed with cause and throw without emitting Processed',
   test: new Assertions(Case: function (): Generator {
      $Emitter = Emitter::$Instance;
      $processed = [];
      $failed = [];
      $onProcessed = static function (Emission $E) use (&$processed): void {
         $processed[] = $E->payload;
      };
      $onFailed = static function (Emission $E) use (&$failed): void {
         $failed[] = $E->payload;
      };

      $Emitter->listen(Events::Processed, $onProcessed);
      $Emitter->listen(Events::Failed, $onFailed);

      $directory = Temporaries::reserve('worker-fail-loud');
      $nonRoot = function_exists('posix_geteuid') === false || posix_geteuid() !== 0;

      try {
         // # 1. complete() returns false → NO Processed, emits Failed(willRetry: false), throws, does NOT call release/bury
         Recorder::$handled = [];
         $processed = [];
         $failed = [];
         $Config1 = new Config(['attempts' => 3]);
         $Driver1 = new Q37FailingDriver($Config1);
         $Driver1->failComplete = true;
         $Queue1 = new Queue('default', $Driver1);
         $Worker1 = new Worker($Queue1, $Config1);
         $Queue1->enqueue(new Job(Recorder::class, ['case' => 'complete-false']));

         $completeErr = null;
         try {
            $Worker1->tick();
         }
         catch (RuntimeException $Exception) {
            $completeErr = $Exception;
         }

         yield new Assertion(description: 'Worker emits Failed(false) and throws when complete() returns false, without emitting Processed or retrying')
            ->expect([
               'handlerRan' => Recorder::$handled === [['case' => 'complete-false']],
               'processedEvents' => count($processed),
               'failedEvents' => count($failed),
               'failedWillRetry' => $failed[0][2] ?? null,
               'failedCause' => isset($failed[0][1]) && $failed[0][1] instanceof RuntimeException
                  && str_contains($failed[0][1]->getMessage(), 'Failed to acknowledge completed job'),
               'threw' => $completeErr instanceof RuntimeException
                  && str_contains($completeErr->getMessage(), 'Failed to acknowledge completed job'),
               'noReleaseOrBury' => $Driver1->releaseCalls === 0 && $Driver1->buryCalls === 0,
            ], Op::Identical, [
               'handlerRan' => true,
               'processedEvents' => 0,
               'failedEvents' => 1,
               'failedWillRetry' => false,
               'failedCause' => true,
               'threw' => true,
               'noReleaseOrBury' => true,
            ])
            ->assert();

         // # 2. complete() throws → NO Processed, emits Failed(willRetry: false), rethrows, does NOT call release/bury
         $processed = [];
         $failed = [];
         $Driver1->failComplete = false;
         $Driver1->throwOnComplete = true;
         $Queue1->enqueue(new Job(Recorder::class, ['case' => 'complete-throw']));

         $throwErr = null;
         try {
            $Worker1->tick();
         }
         catch (Throwable $Throwable) {
            $throwErr = $Throwable;
         }

         yield new Assertion(description: 'Worker emits Failed(false) and rethrows when complete() throws, without calling release/bury')
            ->expect([
               'processedEvents' => count($processed),
               'failedEvents' => count($failed),
               'threwMessage' => $throwErr?->getMessage(),
               'noReleaseOrBury' => $Driver1->releaseCalls === 0 && $Driver1->buryCalls === 0,
            ], Op::Identical, [
               'processedEvents' => 0,
               'failedEvents' => 1,
               'threwMessage' => 'complete transport error',
               'noReleaseOrBury' => true,
            ])
            ->assert();

         // # 3. release() returns false → emits Failed(willRetry: false) wrapping original throwable, and throws
         $processed = [];
         $failed = [];
         $Config3 = new Config(['attempts' => 3]);
         $Driver3 = new Q37FailingDriver($Config3);
         $Driver3->failRelease = true;
         $Queue3 = new Queue('default', $Driver3);
         $Worker3 = new Worker($Queue3, $Config3);
         $Queue3->enqueue(new Job(Thrower::class));

         $releaseErr = null;
         try {
            $Worker3->tick();
         }
         catch (RuntimeException $Exception) {
            $releaseErr = $Exception;
         }

         yield new Assertion(description: 'Worker emits Failed(false) with cause and throws when release() returns false')
            ->expect([
               'processedEvents' => count($processed),
               'failedEvents' => count($failed),
               'failedWillRetry' => $failed[0][2] ?? null,
               'threw' => $releaseErr instanceof RuntimeException
                  && str_contains($releaseErr->getMessage(), 'Failed to release job'),
               'hasOriginalPrevious' => $releaseErr?->getPrevious() instanceof Throwable,
            ], Op::Identical, [
               'processedEvents' => 0,
               'failedEvents' => 1,
               'failedWillRetry' => false,
               'threw' => true,
               'hasOriginalPrevious' => true,
            ])
            ->assert();

         // # 4. bury() returns false on real File driver with read-only failed/ directory
         if ($nonRoot === true) {
            $processed = [];
            $failed = [];
            $roPath = "{$directory}/ro-failed";
            $Clock = new Clock(1_700_000_000);
            $Queues = new Queues(['path' => $roPath, 'clock' => $Clock, 'attempts' => 1]);
            $Queue = $Queues->fetch('default');
            $Worker = new Worker($Queue, $Queues->Config);
            $Queue->enqueue(new Job(Thrower::class));
            mkdir("{$roPath}/default/failed", 0755, true);
            chmod("{$roPath}/default/failed", 0555);

            $buryErr = null;
            try {
               $Worker->tick();
            }
            catch (RuntimeException $Exception) {
               $buryErr = $Exception;
            }
            finally {
               chmod("{$roPath}/default/failed", 0755);
            }

            yield new Assertion(description: 'Worker emits Failed(false) with cause and throws when File::bury() fails on read-only failed/')
               ->expect([
                  'processedEvents' => count($processed),
                  'failedEvents' => count($failed),
                  'failedWillRetry' => $failed[0][2] ?? null,
                  'threw' => $buryErr instanceof RuntimeException
                     && str_contains($buryErr->getMessage(), 'Failed to bury job'),
                  'hasOriginalPrevious' => $buryErr?->getPrevious() instanceof Throwable,
               ], Op::Identical, [
                  'processedEvents' => 0,
                  'failedEvents' => 1,
                  'failedWillRetry' => false,
                  'threw' => true,
                  'hasOriginalPrevious' => true,
               ])
               ->assert();
         }
      }
      finally {
         $Emitter->forget(Events::Processed, $onProcessed);
         $Emitter->forget(Events::Failed, $onFailed);
         remove_recursively($directory);
      }
   }),
);
