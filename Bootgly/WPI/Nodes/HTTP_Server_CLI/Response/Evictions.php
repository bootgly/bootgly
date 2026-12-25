<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


use const PHP_INT_MAX;
use function count;
use function hrtime;
use function intdiv;
use function is_finite;
use function max;
use Closure;
use Fiber;
use stdClass;
use WeakMap;
use WeakReference;

use Bootgly\ADI\Database\Announcements;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;


/**
 * Worker-local ledger and lifecycle of deferred Fibers whose client left
 * (opt-in eviction).
 *
 * Keeps evicted Fibers alive under a grace generation of their own for up to
 * `$grace` seconds — accounted inside the worker's `Buffers` (`Shares::Inbound`)
 * budget alongside live deferred snapshots — so their `finally` and `catch`
 * blocks may await I/O asynchronously without blocking the worker, and exposes
 * `count()` so worker drains (reload, recycle and graceful stop) finish
 * in-flight cleanups before exiting.
 */
final class Evictions
{
   // * Config
   /**
    * Seconds the work of an evicted request may take to finish its `finally`
    * and `catch` blocks asynchronously on the worker loop. Not shortened by a
    * shorter `defer(timeout:)` budget; past it the Fiber is destroyed.
    */
   public static int|float $grace = 10;

   // * Metadata
   /**
    * Fibers whose request is over and whose work still ends, each with:
    * `[accountedBytes, $Context, $ExtraBuffersToken, $evictionPending, $Clear, $Disarm]`.
    *
    * @var null|WeakMap<Fiber<mixed,mixed,mixed,mixed>,array{0:int,1:object,2:null|Buffers,3:bool,4:Closure(object):void,5:Closure():bool}>
    */
   private static null|WeakMap $Fibers = null;
   /**
    * Shared decrement callback captured by per-entry RAII pending guards so
    * GC / `$Event->destroy()` removing a Fiber from `$Fibers` automatically
    * decrements `$pending` with zero counter drift.
    *
    * @var null|Closure():void
    */
   private static null|Closure $Decrement = null;
   /**
    * Count of evicted Fibers whose one `Eviction` has not been delivered yet.
    * Public read lets resource hot paths inline `Evictions::$pending > 0`
    * with zero function call overhead when no eviction is pending.
    *
    * @internal
    */
   public private(set) static int $pending = 0;


   /**
    * Count how many evicted Fibers are still ending on this worker.
    */
   public static function count (): int
   {
      // :
      return self::$Fibers === null ? 0 : count(self::$Fibers);
   }

   /**
    * Admit an evicted deferred Fiber to a grace generation on the worker loop.
    *
    * Its Request snapshot remains accounted in `Buffers` (`Shares::Inbound`)
    * until `Response::loop()` finishes, and any extra floor up to `$floor` is
    * charged in `Buffers` here so evicted work shares the exact Inbound budget
    * with live requests. Running Fibers open their grace generation
    * immediately so `Cancellation::fetch($Fiber)` never drops to `null` before
    * the first suspension; suspended Fibers open it on the next reactor pass.
    * Work suspended by foreign code is never resumed here and is destroyed at
    * the next pass.
    *
    * @internal
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param object $Context The Response generation being evicted.
    * @param Closure(object):void $Enter Execution-segment Enter trampoline.
    * @param Closure(object,Fiber<mixed,mixed,mixed,mixed>,null|Cancellation):void $Leave Execution-segment Leave trampoline.
    * @param stdClass $Parked Pool-parked sentinel for `Poll`.
    * @param Closure(object,null|Fiber<mixed,mixed,mixed,mixed>):(false|array{0:bool,1:mixed}) $Admit Activates (`$Fiber`, returning `[evicted, waitTarget]`) or clears (`null`) the Response's wait capability.
    * @param Closure(object):void $Clear Clears the pending eviction flag on `$Context` when `check()` delivers it.
    * @param int $held Bytes this request snapshot currently holds in `Buffers` (`Shares::Inbound`).
    * @param int $floor Minimum bytes accounted per evicted Fiber.
    * @param bool $running Whether `$Fiber->isRunning()` at cancellation time.
    *
    * @return bool False when the Fiber is destroyed at once: the loop is
    *    stopping, `$grace` is non-positive or non-finite, or `Buffers`
    *    (`Shares::Inbound`) cannot accommodate the evicted Fiber.
    */
   public static function evict (
      Fiber $Fiber,
      object $Context,
      Closure $Enter,
      Closure $Leave,
      stdClass $Parked,
      Closure $Admit,
      Closure $Clear,
      int $held,
      int $floor,
      bool $running = false
   ): bool
   {
      $Event = TCP_Server_CLI::$Event;
      $grace = self::$grace;

      // ? Validate grace duration and active reactor loop
      if (
         is_finite((float) $grace) === false
         || $grace <= 0
         || ($Event instanceof Select === false && $Event instanceof Poll === false)
         || $Event->loop === false
      ) {
         return false;
      }

      // ! Account inside `Buffers` (`Shares::Inbound`) alongside live deferred
      //   snapshots: the snapshot's own `Bodies` reservation stays live until
      //   `Response::loop()` exits, and `$Token` covers any shortfall up to
      //   `$floor` so evicted Fibers can neither under-account running bodies
      //   nor exceed the worker's Inbound budget.
      $held = max(0, $held);
      $extra = max(0, $floor - $held);
      $limit = max(0, TCP_Server_CLI::$maxWorkerPendingBytes);
      $Token = null;

      if ($extra > 0) {
         $Token = new Buffers(Shares::Inbound);

         if ($Token->reserve($extra) === false) {
            return false;
         }
      }
      else if (
         TCP_Server_CLI::$pendingBytes > $limit
         || Buffers::measure(Shares::Inbound) > intdiv($limit, 2)
      ) {
         return false;
      }

      $Fibers = self::$Fibers ??= new WeakMap;
      // ? Pooled Fiber reused before an older context released its entry:
      //   settle the stale entry's pending guard and token before replacing.
      if (isset($Fibers[$Fiber])) {
         $stale = $Fibers[$Fiber];
         ($stale[5])();
         $stale[2]?->release();
      }

      $Decrement = self::$Decrement ??= static function (): void {
         self::$pending = max(0, self::$pending - 1);
      };
      $Guard = new class ($Decrement) {
         // * Data
         /** @var Closure():void */
         private Closure $Decrement;

         // * Metadata
         private bool $active = true;


         /**
          * @param Closure():void $Decrement
          */
         public function __construct (Closure $Decrement)
         {
            $this->Decrement = $Decrement;
         }

         public function __invoke (): bool
         {
            if ($this->active === false) {
               return false;
            }

            $this->active = false;
            ($this->Decrement)();

            return true;
         }

         public function __destruct ()
         {
            if ($this->active) {
               $this->active = false;
               ($this->Decrement)();
            }
         }
      };

      $Fibers[$Fiber] = [$held + $extra, $Context, $Token, true, $Clear, $Guard(...)];
      self::$pending++;

      $now = (int) hrtime(true);
      $headroom = PHP_INT_MAX - $now;
      $scaled = (float) $grace * 1_000_000_000.0;
      $ns = $scaled >= (float) $headroom ? $headroom : max(1, (int) $scaled);

      // ! Weakly reference `$Fiber` inside the generation observer so the
      //   `Cancellation` token never strongly pins the Fiber across shutdown.
      $Ref = WeakReference::create($Fiber);
      $arm = static function (Cancellation $Generation) use ($Event, $Ref, $Context, $Admit, $now, $ns): void {
         $timer = $Event->defer(
            $now + $ns,
            static function () use ($Generation): void {
               $Generation->cancel();
            }
         );
         $Generation->observe(static function () use ($Event, $Ref, $Context, $Admit, $timer): void {
            $Event->cancel($timer);
            $Admit($Context, null);
            $Target = $Ref->get();

            if ($Target !== null) {
               self::release($Target, $Context);
            }
         });
      };

      // ? Running segment: open the grace generation IMMEDIATELY so synchronous
      //   `Eviction` throws in the running segment leave `Cancellation::fetch()`
      //   live for `HTTP`/`S3` in `finally` and for `Database::transact()`.
      if ($running) {
         $Generation = Cancellation::open($Fiber);
         $arm($Generation);

         $Event->defer($now, static function () use ($Event, $Fiber, $Context, $Enter, $Leave, $Parked, $Admit, $Generation): void {
            if ($Generation->settled) {
               return;
            }

            $wait = $Admit($Context, $Fiber);
            if ($wait === false) {
               $Generation->cancel();

               return;
            }

            if ($Event instanceof Poll) {
               $Event->attach($Fiber, $Context, $Enter, $Leave, $Generation, $Parked);
            }
            else {
               $Event->attach($Fiber, $Context, $Enter, $Leave, $Generation);
            }

            // ! If the initial Eviction was already delivered synchronously,
            //   schedule the Fiber's actual suspended wait target (e.g. a
            //   `Readiness` or `Delay`) rather than waking immediately on null.
            $Event->schedule($Fiber, $wait[0] ? null : $wait[1]);
         });

         return true;
      }

      // ! Suspended Fiber: never resume inline — the cancellation may come from
      //   inside a queue walk. The callback alone keeps the Fiber meanwhile: a
      //   loop that stops drops it, which destroys the Fiber.
      $Event->defer($now, static function () use ($Event, $Fiber, $Context, $Enter, $Leave, $Parked, $Admit, $arm): void {
         // ? The work ended meanwhile, or is suspended by code that is not ours
         if ($Admit($Context, $Fiber) === false) {
            self::release($Fiber, $Context);

            return;
         }

         $Generation = Cancellation::open($Fiber);

         if ($Event instanceof Poll) {
            $Event->attach($Fiber, $Context, $Enter, $Leave, $Generation, $Parked);
         }
         else {
            $Event->attach($Fiber, $Context, $Enter, $Leave, $Generation);
         }

         $arm($Generation);

         $Event->schedule($Fiber);
      });

      // :
      return true;
   }

   /**
    * Tell the work, once, that its request is over.
    *
    * Not a listener of the database that waits: it may prepare a session, or
    * hear the ends of others, and its error would never reach the work. The
    * first wait after it tells.
    *
    * @internal
    * @throws Eviction
    */
   public static function tell (bool &$pending): void
   {
      // ?
      if (Announcements::check(true)) {
         return;
      }

      $pending = false;

      if (self::$pending > 0 && self::$Fibers !== null) {
         /** @var null|Fiber<mixed,mixed,mixed,mixed> $Fiber */
         $Fiber = Fiber::getCurrent();

         if ($Fiber !== null && isset(self::$Fibers[$Fiber]) && self::$Fibers[$Fiber][3]) {
            self::$Fibers[$Fiber][3] = false;
            (self::$Fibers[$Fiber][5])();
         }

         unset($Fiber);
      }

      throw new Eviction;
   }

   /**
    * Deliver any pending postponed `Eviction` for the running Fiber before a
    * resource dispatches new outbound I/O (`HTTP`, `S3`) or starts a
    * synchronous operation (`Database`, `KV`).
    *
    * @internal
    * @param null|Fiber<mixed,mixed,mixed,mixed> $Fiber
    *
    * @return bool True when an `Eviction` is pending for this Fiber but still
    *    postponed inside an `Announcements` listener; false when none is pending.
    *
    * @throws Eviction
    */
   public static function check (null|Fiber $Fiber = null): bool
   {
      // ? Fast path: no pending eviction on this worker (self-heal if map emptied)
      if (self::$pending === 0) {
         return false;
      }
      if (self::$Fibers === null || count(self::$Fibers) === 0) {
         self::$pending = 0;

         return false;
      }

      /** @var null|Fiber<mixed,mixed,mixed,mixed> $Current */
      $Current = $Fiber ?? Fiber::getCurrent();

      if (
         $Current === null
         || isset(self::$Fibers[$Current]) === false
         || self::$Fibers[$Current][3] === false
      ) {
         return false;
      }

      if (Announcements::check(true)) {
         return true;
      }

      $entry = self::$Fibers[$Current];
      self::$Fibers[$Current][3] = false;
      ($entry[5])();
      ($entry[4])($entry[1]);

      unset($Current, $Fiber, $entry);

      throw new Eviction;
   }

   /**
    * Mark an evicted Fiber's cleanup finished and close its grace generation.
    *
    * @internal
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   public static function finish (Fiber $Fiber, object $Context): void
   {
      self::release($Fiber, $Context);

      Cancellation::fetch($Fiber)?->finish();
   }

   /**
    * Remove `$Fiber`'s ledger entry when it belongs to `$Context`, updating
    * `$pending` and releasing any extra `Buffers` token.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    */
   private static function release (Fiber $Fiber, object $Context): void
   {
      if (self::$Fibers === null || (self::$Fibers[$Fiber][1] ?? null) !== $Context) {
         return;
      }

      $entry = self::$Fibers[$Fiber];
      unset(self::$Fibers[$Fiber]);
      ($entry[5])();
      $entry[2]?->release();
   }
}
