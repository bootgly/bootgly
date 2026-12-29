<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Database;


use function array_slice;
use function register_shutdown_function;
use function spl_object_id;
use Closure;
use Fiber;
use Throwable;
use UnitEnum;
use WeakMap;

use Bootgly\ABI\Event;
use Bootgly\ABI\Events\Emitter;


/**
 * What the end of an operation tells the application: its awaiter
 * (`Operation::$Waker`) and the listeners of its events.
 *
 * Both are the application's code, and both may use the pool. An operation ends
 * deep inside a call of that pool, with the wire half read or half written and
 * the connection not released yet: whatever they asked for there would be served
 * from that state. While a pool call runs, `$held` is above zero and they wait
 * here; the outermost call delivers them once it has settled everything. An
 * operation that ends outside the pool is announced at once.
 *
 * Process-wide, as the event bus is: one call may span two pools (a replica and
 * its fallback). A driver announces only through here, and no Fiber is suspended
 * by it while `$held` is above zero, because no listener runs then.
 */
final class Announcements
{
   // * Data
   /** Pool calls in progress, one inside the other. */
   public static int $held = 0;
   /** Something waits for the outermost call to end. */
   public static bool $waiting = false;

   // * Metadata
   /** @var array<int,array{Closure,object}> */
   private static array $Wakers = [];
   /** The next of `$Wakers` to run: shifting them would copy the rest each time. */
   private static int $next = 0;
   /** @var array<int,array{Event&UnitEnum,array<int|string,mixed>}> */
   private static array $Events = [];
   /**
    * Deliveries in progress per context: a Fiber's object id, 0 outside one.
    *
    * @var array<int,int>
    */
   private static array $contexts = [];
   /**
    * Listeners told at once by `interject()`, per context, as `$contexts`.
    *
    * @var array<int,int>
    */
   private static array $interjected = [];
   /**
    * Fibers destroyed while a delivery of theirs was suspended.
    *
    * @var null|WeakMap<object,true>
    */
   private static null|WeakMap $Dying = null;
   private static bool $armed = false;


   /**
    * Check whether the running code is being told of an end: an awaiter or a
    * listener, in this very context.
    *
    * @param bool $interjected Whether a listener of `interject()`, which prepares
    *    a new session, counts too.
    */
   public static function check (bool $interjected = false): bool
   {
      if (self::$contexts === [] && ($interjected === false || self::$interjected === [])) {
         return false;
      }

      $Fiber = Fiber::getCurrent();
      $context = $Fiber === null ? 0 : spl_object_id($Fiber);

      // :
      return isset(self::$contexts[$context])
         || ($interjected && isset(self::$interjected[$context]));
   }

   /**
    * Wake the awaiter of a finished operation, now or when the pool call ends.
    */
   public static function wake (Closure $Waker, object $Operation): void
   {
      // ?
      if (self::$held === 0) {
         $Waker($Operation);

         return;
      }

      self::$Wakers[] = [$Waker, $Operation];
      self::$waiting = true;
      self::$armed || self::arm();
   }

   /**
    * Emit an event, now or when the pool call ends. Call it only when somebody
    * listens (`Emitter::check()`): what nobody hears is not worth keeping.
    */
   public static function emit (Event&UnitEnum $Event, mixed ...$payload): void
   {
      // ?
      if (self::$held === 0) {
         Emitter::$Instance->emit($Event, ...$payload);

         return;
      }

      self::$Events[] = [$Event, $payload];
      self::$waiting = true;
      self::$armed || self::arm();
   }

   /**
    * Emit an event at once, although a pool call runs: `Connected`, whose
    * listeners prepare the session before its first statement.
    *
    * Its driver has read all it had to by then, so a listener that uses the pool
    * meets no half-read wire. For it no call runs, and what already waits for the
    * outermost one goes on waiting.
    */
   public static function interject (Event&UnitEnum $Event, mixed ...$payload): void
   {
      $held = self::$held;
      $Wakers = self::$Wakers;
      $Events = self::$Events;

      $Fiber = Fiber::getCurrent();
      $context = $Fiber === null ? 0 : spl_object_id($Fiber);
      // ! As in deliver()
      unset($Fiber);
      self::$interjected[$context] = (self::$interjected[$context] ?? 0) + 1;
      self::$held = 0;
      self::$Wakers = [];
      self::$next = 0;
      self::$Events = [];
      self::$waiting = false;
      $ended = false;

      try {
         Emitter::$Instance->emit($Event, ...$payload);

         $ended = true;
      }
      catch (Throwable $Throwable) {
         $ended = true;

         throw $Throwable;
      }
      finally {
         // ? Neither returned nor thrown: PHP is destroying this Fiber
         if ($ended === false) { // @phpstan-ignore identical.alwaysFalse
            self::bury();
         }

         if (--self::$interjected[$context] === 0) {
            unset(self::$interjected[$context]);
         }

         // ! Added, not set: a Fiber destroyed here may unwind inside another call.
         self::$held += $held;

         if ($Wakers !== []) {
            self::$Wakers = [...$Wakers, ...self::$Wakers];
            self::$next = 0;
         }
         if ($Events !== []) {
            self::$Events = [...$Events, ...self::$Events];
         }

         self::$waiting = self::$Wakers !== [] || self::$Events !== [];
      }
   }

   /**
    * Deliver everything that waited: awaiters first, which usually only schedule
    * a Fiber, then the events, in the order the operations ended.
    *
    * A listener that uses the pool delivers, from inside, only what its own calls
    * finished: the rest stays with this one, so a listener guarded against
    * re-entry misses none of them. When this call is interrupted — an awaiter
    * throws, or the Fiber of a listener is destroyed while suspended — what was
    * not delivered waits for the next one. Made in that dying Fiber, it wakes the
    * awaiters alone: a listener could not suspend there, so the events wait for a
    * call made outside it.
    */
   public static function deliver (): void
   {
      $Fiber = Fiber::getCurrent();
      $dying = $Fiber !== null && self::$Dying !== null && isset(self::$Dying[$Fiber]);
      $context = $Fiber === null ? 0 : spl_object_id($Fiber);
      // ! A strong local kept on the Fiber's own stack while a listener waits would
      //   keep a destroyed request, and the session it holds, until a GC run.
      unset($Fiber);
      self::$contexts[$context] = (self::$contexts[$context] ?? 0) + 1;
      self::$waiting = false;
      $Events = [];
      $told = 0;
      $ended = false;

      try {
         if (self::$Wakers !== []) {
            // @@
            while (isset(self::$Wakers[self::$next])) {
               [$Waker, $Operation] = self::$Wakers[self::$next];
               unset(self::$Wakers[self::$next]);
               self::$next++;

               $Waker($Operation);
            }

            self::$Wakers = [];
            self::$next = 0;
         }

         // ? Unwinding: a listener could not suspend here.
         if ($dying === false) {
            $Events = self::$Events;
            self::$Events = [];
         }

         // @@
         foreach ($Events as [$Event, $payload]) {
            $told++;
            Emitter::$Instance->emit($Event, ...$payload);
         }

         $ended = true;
      }
      catch (Throwable $Throwable) {
         $ended = true;

         throw $Throwable;
      }
      finally {
         // ? Neither returned nor thrown: PHP is destroying this Fiber
         if ($ended === false) { // @phpstan-ignore identical.alwaysFalse
            self::bury();
         }

         if (--self::$contexts[$context] === 0) {
            unset(self::$contexts[$context]);
         }

         if (isset($Events[$told])) {
            self::$Events = [...array_slice($Events, $told), ...self::$Events];
         }

         self::$waiting = self::$Wakers !== [] || self::$Events !== [];
      }
   }

   /**
    * Remember that the current Fiber is being destroyed: no event is told in it
    * any more.
    */
   private static function bury (): void
   {
      $Fiber = Fiber::getCurrent();

      if ($Fiber !== null) {
         self::$Dying ??= new WeakMap;
         self::$Dying[$Fiber] = true;
      }
   }

   /**
    * Deliver at shutdown what a pool call ended by `exit()` — in a signal
    * handler, for one — left waiting: no `finally` runs then, so `$held` would
    * silence the shutdown functions of the application too.
    */
   private static function arm (): void
   {
      self::$armed = true;

      register_shutdown_function(static function (): void {
         self::$held = 0;

         if (self::$waiting) {
            self::deliver();
         }
      });
   }
}
