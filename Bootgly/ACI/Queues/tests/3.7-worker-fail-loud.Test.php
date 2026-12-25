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
   public bool $throwOnRelease = false;
   public bool $throwOnBury = false;
   public int $releaseCalls = 0;
   public int $buryCalls = 0;
   /** @var list<Job> */
   private array $Queue = [];


   public function enqueue (string $queue, Job $Job): bool
   {
      $this->Queue[] = $Job;

      return true;
   }

   public function reserve (string $queue): null|Job
   {
      if ($this->Queue === []) {
         return null;
      }

      return array_shift($this->Queue);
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

      if ($this->throwOnRelease === true) {
         throw new RuntimeException('release transport error');
      }

      return $this->failRelease === false;
   }

   public function bury (string $queue, Job $Job): bool
   {
      $this->buryCalls++;

      if ($this->throwOnBury === true) {
         throw new RuntimeException('bury transport error');
      }

      return $this->failBury === false;
   }

   public function recover (string $queue): int
   {
      return 0;
   }

   public function count (string $queue): int
   {
      return count($this->Queue);
   }

   public function clear (string $queue): bool
   {
      $this->Queue = [];

      return true;
   }
}


return new Test(
   description: 'Queues\\Worker: lost leases (false) emit Failed and let the worker continue; real driver exceptions emit Failed and rethrow',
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
         // # 1. complete() returns false (lost lease) → NO Processed, emits Failed(willRetry: false), does NOT throw, worker keeps running
         Recorder::$handled = [];
         $processed = [];
         $failed = [];
         $Config1 = new Config(['attempts' => 3]);
         $Driver1 = new Q37FailingDriver($Config1);
         $Driver1->failComplete = true;
         $Queue1 = new Queue('default', $Driver1);
         $Worker1 = new Worker($Queue1, $Config1);
         $Queue1->enqueue(new Job(Recorder::class, ['case' => 'complete-false']));
         $Queue1->enqueue(new Job(Recorder::class, ['case' => 'after-lost-lease']));

         $completeErr = null;
         $firstTick = false;
         $secondTick = false;
         try {
            $firstTick = $Worker1->tick();
            $Driver1->failComplete = false;
            $secondTick = $Worker1->tick();
         }
         catch (RuntimeException $Exception) {
            $completeErr = $Exception;
         }

         yield new Assertion(description: 'Worker emits Failed(false) and continues running when complete() returns false (lost lease), without emitting Processed or retrying')
            ->expect([
               'firstTick' => $firstTick,
               'secondTick' => $secondTick,
               'handlersRan' => Recorder::$handled === [['case' => 'complete-false'], ['case' => 'after-lost-lease']],
               'processedEvents' => count($processed),
               'failedEvents' => count($failed),
               'failedWillRetry' => $failed[0][2] ?? null,
               'failedCause' => isset($failed[0][1]) && $failed[0][1] instanceof RuntimeException
                  && str_contains($failed[0][1]->getMessage(), 'Failed to acknowledge completed job'),
               'threw' => $completeErr !== null,
               'noReleaseOrBury' => $Driver1->releaseCalls === 0 && $Driver1->buryCalls === 0,
            ], Op::Identical, [
               'firstTick' => true,
               'secondTick' => true,
               'handlersRan' => true,
               'processedEvents' => 1,
               'failedEvents' => 1,
               'failedWillRetry' => false,
               'failedCause' => true,
               'threw' => false,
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

         // # 3. release() returns false (lost lease) → emits Failed(willRetry: false) wrapping original throwable, does NOT throw; release() throws → rethrows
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

         $failedCause3 = $failed[0][1] ?? null;

         // Real driver error on release() still throws
         $Driver3->failRelease = false;
         $Driver3->throwOnRelease = true;
         $Queue3->enqueue(new Job(Thrower::class));
         $releaseThrowErr = null;
         try {
            $Worker3->tick();
         }
         catch (RuntimeException $Exception) {
            $releaseThrowErr = $Exception;
         }

         yield new Assertion(description: 'Worker emits Failed(false) and continues when release() returns false, and rethrows when release() throws')
            ->expect([
               'processedEvents' => count($processed),
               'failedEvents' => count($failed),
               'failedWillRetry' => $failed[0][2] ?? null,
               'lostLeaseCause' => $failedCause3 instanceof RuntimeException
                  && str_contains($failedCause3->getMessage(), 'Failed to release job')
                  && $failedCause3->getPrevious() instanceof Throwable,
               'lostLeaseThrew' => $releaseErr !== null,
               'driverThrowMessage' => $releaseThrowErr instanceof RuntimeException
                  && str_contains($releaseThrowErr->getMessage(), 'release transport error'),
            ], Op::Identical, [
               'processedEvents' => 0,
               'failedEvents' => 2,
               'failedWillRetry' => false,
               'lostLeaseCause' => true,
               'lostLeaseThrew' => false,
               'driverThrowMessage' => true,
            ])
            ->assert();

         // # 4a. In-memory bury() lost-lease (false) emits Failed(false) and continues; bury() throwing rethrows (runs under all UIDs, including root)
         $processed = [];
         $failed = [];
         $Config4a = new Config(['attempts' => 1]);
         $Driver4a = new Q37FailingDriver($Config4a);
         $Driver4a->failBury = true;
         $Queue4a = new Queue('default', $Driver4a);
         $Worker4a = new Worker($Queue4a, $Config4a);
         $Queue4a->enqueue(new Job(Thrower::class));

         $buryFalseErr = null;
         try {
            $Worker4a->tick();
         }
         catch (RuntimeException $Exception) {
            $buryFalseErr = $Exception;
         }

         $failedCause4a = $failed[0][1] ?? null;

         $Config4b = new Config(['attempts' => 1]);
         $Driver4b = new Q37FailingDriver($Config4b);
         $Driver4b->throwOnBury = true;
         $Queue4b = new Queue('default', $Driver4b);
         $Worker4b = new Worker($Queue4b, $Config4b);
         $Queue4b->enqueue(new Job(Thrower::class));
         $buryThrowErr = null;
         try {
            $Worker4b->tick();
         }
         catch (RuntimeException $Exception) {
            $buryThrowErr = $Exception;
         }

         yield new Assertion(description: 'Worker emits Failed(false) with cause and continues when bury() returns false, and rethrows when bury() throws')
            ->expect([
               'processedEvents' => count($processed),
               'failedEvents' => count($failed),
               'failedWillRetry' => $failed[0][2] ?? null,
               'lostLeaseCause' => $failedCause4a instanceof RuntimeException
                  && str_contains($failedCause4a->getMessage(), 'Failed to bury job')
                  && $failedCause4a->getPrevious() instanceof Throwable,
               'lostLeaseThrew' => $buryFalseErr !== null,
               'driverThrowMessage' => $buryThrowErr instanceof RuntimeException
                  && str_contains($buryThrowErr->getMessage(), 'bury transport error'),
            ], Op::Identical, [
               'processedEvents' => 0,
               'failedEvents' => 2,
               'failedWillRetry' => false,
               'lostLeaseCause' => true,
               'lostLeaseThrew' => false,
               'driverThrowMessage' => true,
            ])
            ->assert();

         // # 4b. Real File driver with read-only failed/ directory (non-root only)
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

            $failedCause4 = $failed[0][1] ?? null;

            yield new Assertion(description: 'File driver bury() returning false on read-only failed/ emits Failed(false) with cause and continues')
               ->expect([
                  'processedEvents' => count($processed),
                  'failedEvents' => count($failed),
                  'failedWillRetry' => $failed[0][2] ?? null,
                  'lostLeaseCause' => $failedCause4 instanceof RuntimeException
                     && str_contains($failedCause4->getMessage(), 'Failed to bury job')
                     && $failedCause4->getPrevious() instanceof Throwable,
                  'lostLeaseThrew' => $buryErr !== null,
               ], Op::Identical, [
                  'processedEvents' => 0,
                  'failedEvents' => 1,
                  'failedWillRetry' => false,
                  'lostLeaseCause' => true,
                  'lostLeaseThrew' => false,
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
