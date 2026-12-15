<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


use function count;
use function hrtime;
use function is_int;
use Closure;
use Throwable;
use WeakMap;

use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Idempotent terminal owner for one admitted HTTP exchange.
 *
 * Request aliases carry the token through controlled Response snapshots. The
 * worker may reuse its live Request while a captured deferred Request remains
 * active; each weak alias then continues to identify the correct exchange
 * without relying on reusable Response or Fiber object identities.
 */
final class Exchange implements Disconnecting
{
   // * Metadata
   /** @var null|WeakMap<Request,self> */
   private static null|WeakMap $Owners = null;
   /** @var null|WeakMap<object,self> */
   private static null|WeakMap $Snapshots = null;
   private static null|Response $Context = null;
   private static null|Packages $Package = null;
   private static null|Request $Request = null;
   private static null|self $Exchange = null;

   /** @var null|WeakMap<Request,true> */
   private null|WeakMap $Aliases = null;
   private bool $finished = false;
   /** @var array<int,Closure(self,null|int):void> */
   private array $Observers = [];
   private null|int $code = null;
   /**
    * Monotonic nanoseconds (`hrtime(true)`) at which this exchange was opened.
    *
    * A terminal observer measures the exchange's duration from it, so a
    * long-lived observer needs no per-exchange state of its own.
    */
   public private(set) int $started;
   /**
    * Monotonic nanoseconds (`hrtime(true)`) at which this exchange finished;
    * `0` while it is still open.
    *
    * Stamped once by the terminal transition, before any observer runs, so an
    * observer handed a finished exchange late still reads its real duration
    * (`ended - started`).
    */
   public private(set) int $ended = 0;


   /**
    * Open an exchange, stamping the monotonic time it was opened at.
    */
   public function __construct ()
   {
      // * Metadata
      $this->started = hrtime(true);
   }

   /**
    * Bind a newly admitted exchange to its live Request owner.
    */
   public static function admit (Request $Owner, self $Exchange): void
   {
      if ($Exchange->finished) { // @phpstan-ignore if.alwaysFalse
         return;
      }

      $Owners = self::$Owners ??= new WeakMap;

      $Previous = $Owners[$Owner] ?? null;
      if ($Previous !== null && $Previous !== $Exchange) {
         self::evict($Owners, $Owner, $Exchange, $Previous);
      }

      if ($Exchange->finished) { // @phpstan-ignore if.alwaysFalse
         return;
      }

      $Owners[$Owner] = $Exchange;
      $Aliases = $Exchange->Aliases ??= new WeakMap;
      $Aliases[$Owner] = true;
   }

   /**
    * Drain displaced exchanges on `$Owner` before admitting `$Exchange`
    * (cold helper keeping `admit()` free of a 0-iteration `while` loop for JIT).
    *
    * @param WeakMap<Request,self> $Owners
    */
   private static function evict (WeakMap $Owners, Request $Owner, self $Exchange, self $Previous): void
   {
      // ! Drain a displaced owner before publishing the requested exchange.
      //   A terminal observer may re-enter admission; looping ensures that an
      //   intervening token cannot be silently orphaned or replace the caller's
      //   final binding.
      while (true) {
         unset($Owners[$Owner]);
         if ($Previous->Aliases !== null) {
            unset($Previous->Aliases[$Owner]);
            if (count($Previous->Aliases) === 0) {
               $Previous->finish(null);
            }
         }

         $Previous = $Owners[$Owner] ?? null;
         if ($Previous === null || $Previous === $Exchange) {
            break;
         }
      }
   }

   /**
    * Share one source Request's exchange with a captured Request alias.
    */
   public static function share (Request $From, Request $To): null|self
   {
      $Exchange = self::fetch($From);
      if ($Exchange !== null) {
         self::admit($To, $Exchange);
      }

      return $Exchange;
   }

   /**
    * Release one reusable Request alias from its previous exchange.
    *
    * A deferred capture keeps its own alias alive while the connection's
    * Request object moves on to the next HTTP message. The next admission can
    * therefore detach the reusable object without cancelling still-owned work.
    */
   public static function release (Request $Owner): null|self
   {
      $Owners = self::$Owners;
      if ($Owners === null) {
         return null;
      }

      $Exchange = $Owners[$Owner] ?? null;
      if ($Exchange === null) {
         return null;
      }

      $Released = $Exchange;
      unset($Owners[$Owner]);
      $Aliases = $Exchange->Aliases;
      if ($Aliases !== null) {
         unset($Aliases[$Owner]);
         if (count($Aliases) === 0) {
            $Exchange->finish(null);
         }
      }

      if (isSet($Owners[$Owner])) {
         self::drain($Owners, $Owner);
      }

      return $Released;
   }

   /**
    * Drain any intervening exchange re-admitted by a terminal observer during
    * `release()` (cold helper keeping `release()` free of a 1-iteration loop for JIT).
    *
    * @param WeakMap<Request,self> $Owners
    */
   private static function drain (WeakMap $Owners, Request $Owner): void
   {
      while (($Exchange = $Owners[$Owner] ?? null) !== null) {
         unset($Owners[$Owner]);
         $Aliases = $Exchange->Aliases;
         if ($Aliases !== null) {
            unset($Aliases[$Owner]);
            if (count($Aliases) === 0) {
               // ! A terminal observer may re-admit another token on this
               //   reusable Request. The loop drains that intervening owner
               //   before the next HTTP message is allowed to proceed.
               $Exchange->finish(null);
            }
         }
      }
   }

   /**
    * Bind the current pre-reset transport context for one Response.
    *
    * The encoder binds and consumes this context immediately through
    * Response::guard() for an exchange admitted beside a demanding public
    * Received listener, before invoking it. A core-only exchange is never
    * bound: it stays on its Request alias until a clone/defer/SSE escape
    * promotes the Response. Keeping it here avoids adding
    * lifecycle arguments to Response's public, overridable method signature.
    */
   public static function bind (
      Response $Owner,
      Packages $Package,
      Request $Request,
      self $Exchange,
   ): void
   {
      self::$Context = $Owner;
      self::$Package = $Package;
      self::$Request = $Request;
      self::$Exchange = $Exchange;
   }

   /**
    * Capture and clear the pre-reset context bound to one Response.
    *
    * @return null|array{Package:Packages,Request:Request,Exchange:self}
    */
   public static function capture (Response $Owner): null|array
   {
      if (self::$Context !== $Owner) {
         return null;
      }

      $Package = self::$Package;
      $Request = self::$Request;
      $Exchange = self::$Exchange;

      self::$Context = null;
      self::$Package = null;
      self::$Request = null;
      self::$Exchange = null;

      if ($Package === null || $Request === null || $Exchange === null) {
         return null;
      }

      return [
         'Package' => $Package,
         'Request' => $Request,
         'Exchange' => $Exchange,
      ];
   }

   /**
    * Retain or clear one weak lifecycle snapshot for a non-Request owner.
    *
    * Unlike active Request aliases, snapshots deliberately survive terminal
    * completion while their weak owner remains alive. A retained Response
    * clone can then reject a late deferred/SSE write after its request ended,
    * without retaining that Response or its body from this registry.
    */
   public static function track (object $Owner, null|self $Exchange): void
   {
      if ($Exchange === null) {
         $Snapshots = self::$Snapshots;
         if ($Snapshots !== null) {
            unset($Snapshots[$Owner]);
         }

         return;
      }

      $Snapshots = self::$Snapshots ??= new WeakMap;
      $Snapshots[$Owner] = $Exchange;
   }

   /**
    * Fetch the exchange carried by one active Request alias or snapshot.
    */
   public static function fetch (object $Owner): null|self
   {
      if ($Owner instanceof Request) {
         $Owners = self::$Owners;
         $Exchange = $Owners === null ? null : ($Owners[$Owner] ?? null);
         if ($Exchange !== null) {
            return $Exchange;
         }
      }

      $Snapshots = self::$Snapshots;

      return $Snapshots === null ? null : ($Snapshots[$Owner] ?? null);
   }


   /**
    * Check whether this exchange has reached its terminal transition.
    */
   public function check (): bool
   {
      return $this->finished;
   }

   /**
    * Inspect whether an active exchange has terminal observers.
    *
    * A demanding (non-passive) public Received listener alone still creates
    * an exchange for clone tombstones, but only an observer such as Telemetry
    * requires a scheduler that can deliver deterministic cancellation.
    */
   public function inspect (): bool
   {
      return $this->finished === false && $this->Observers !== [];
   }


   /**
    * Observe this exchange's terminal transition.
    *
    * A late observer is notified immediately with the retained terminal
    * result. Terminal observers are contained: instrumentation or cleanup
    * must never prevent another observer, serialization or teardown.
    *
    * @param Closure(self,null|int):void $Observer
    */
   public function observe (Closure $Observer): bool
   {
      if ($this->finished) {
         try {
            $Observer($this, $this->code);
         }
         catch (Throwable) {
            // Same containment contract as observers present at transition.
         }

         return false;
      }

      $this->Observers[] = $Observer;

      return true;
   }

   /**
    * Finish the exchange exactly once, with the final response's status code.
    *
    * The final Response itself is accepted too (the 1.3 form, positional or
    * named `Response:`): its `code` is read and the Response is not kept.
    * A null code denotes transport/scheduler cancellation before a final
    * response became observable. Core request/duration metrics still close;
    * no response-status class is invented for that cancellation.
    *
    * @param null|int|Response $Response The final status code, or the final
    *        Response; `null` for a cancellation.
    */
   public function finish (null|int|Response $Response): bool
   {
      if ($this->finished) {
         return false;
      }

      // ! Set before callbacks so a re-entrant disconnect/finish is a no-op.
      $this->finished = true;
      // ! Stamp the end before callbacks too: every observer, present now or
      //   registered late, reads the same duration.
      $this->ended = hrtime(true);
      // ! The exchange keeps the status alone, never the terminal Response:
      //   holding it would pin its captured Request, body and resources for
      //   as long as any listener retained this token. A code (the hot path)
      //   is kept as it is; a Response hands over its code.
      $this->code = is_int($Response)
         ? $Response
         : ($Response instanceof Response ? $Response->code : null);

      // ! Remove every discovery alias before callbacks. A retained Request
      //   clone must never propagate a completed exchange into later work,
      //   and re-entrant admission is then free to publish a new token.
      $Aliases = $this->Aliases;
      $this->Aliases = null;
      $Owners = self::$Owners;
      if ($Aliases !== null && $Owners !== null) {
         foreach ($Aliases as $Owner => $_) {
            if (($Owners[$Owner] ?? null) === $this) {
               unset($Owners[$Owner]);
            }
         }
      }

      $Observers = $this->Observers;
      $this->Observers = [];

      foreach ($Observers as $Observer) {
         try {
            $Observer($this, $this->code);
         }
         catch (Throwable) {
            // Observability/ownership cleanup cannot break exchange teardown.
         }
      }

      return true;
   }

   /**
    * Close an unfinished exchange after transport or scheduler teardown.
    */
   public function disconnect (): void
   {
      $this->finish(null);
   }

   /**
    * Safety net for an admitted token whose final owner graph was collected.
    */
   public function __destruct ()
   {
      $this->finish(null);
   }
}
