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


use function array_pop;
use function count;
use function hrtime;
use function is_int;
use function is_resource;
use Closure;
use Throwable;
use WeakMap;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Cancellation\Lease;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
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
final class Exchange implements Disconnecting, Lease
{
   // * Metadata
   /** @var null|WeakMap<object,self> */
   private static null|WeakMap $Snapshots = null;
   //   Monotonic flag flipped once a watched owner class enters `$Snapshots`
   //   so hot pooled paths skip WeakMap checks while unused.
   private static bool $tracked = false;
   /** @var array<class-string, true> */
   private static array $watched = [];
   /** @var null|Closure(Request):self */
   private static null|Closure $OpenRequest = null;
   /** @var null|Closure(Request):(null|self) */
   private static null|Closure $ReadRequest = null;
   /** @var null|Closure(Request,self):(null|self) */
   private static null|Closure $BindRequest = null;
   /** @var null|Closure(Request):(null|self) */
   private static null|Closure $ClearRequest = null;
   /** @var null|Closure(null|Request,null|Request,self):void */
   private static null|Closure $UnbindRequest = null;
   /**
    * Pinned weak references per live connection Request so concurrent deferred
    * connections (e.g. 512/worker) reuse their `WeakReference` across repeated
    * `open()` / `finish()` cycles with 100% hit rate and zero `EG(weakrefs)`
    * register/unregister churn, auto-evicting when a connection closes.
    * Adds ~92 B per live connection that has called `defer()` (0 B on sync or
    * idle `CON-1M` connections).
    *
    * @var null|WeakMap<Request,WeakReference<Request>>
    */
   private static null|WeakMap $AliasRefs = null;
   /** @var null|Closure(Response):(null|self) */
   private static null|Closure $ReadResponse = null;
   /** @var null|Closure(Response,null|self):void */
   private static null|Closure $WriteResponse = null;
   private static null|Response $Context = null;
   private static null|Packages $Package = null;
   private static null|Request $Request = null;
   private static null|self $Exchange = null;
   //   Reference alias to `Packages::$rebound`, bound once per worker so
   //   deferred hold release skips the virtual `$Connection` getter unless rebound.
   private static bool $rebound = false;
   private static bool $reboundBound = false;
   /**
    * Worker-local pool of stateless `Decoder_Holding` guards returned ONLY when
    * `Exchange::finish()` synchronously removes `$HoldPackage->Decoder = null`
    * (never when `self::defer()` parks a next-tick release).
    *
    * @var array<int,Decoder_Holding>
    */
   private static array $HoldPool = [];
   private const int HOLD_POOL_LIMIT = 1_024;

   // ! Hot private nullable-object slots typed `mixed` (strictly typed via
   //   PHPDoc for PHPStan Level 9) to avoid per-write `zend_jit_assign_to_typed_prop`.
   /** @var null|WeakReference<Request> */
   private mixed $FirstAlias = null;
   /** @var null|WeakReference<Request> */
   private mixed $SecondAlias = null;
   /** @var null|WeakMap<Request,true> */
   private mixed $ExtraAliases = null;
   /**
    * Whether this exchange has reached its terminal transition.
    */
   public private(set) bool $finished = false;
   /**
    * Whether a response head has already been committed onto the wire for this
    * exchange (`Response::open()` / `SSE::open()`). Shared across sibling
    * `Response` clones so none can emit a second head (`R7-S1`).
    */
   public private(set) bool $committed = false;
   /**
    * Active deferred selection lease carried directly on this exchange.
    *
    * Checked against `$Lease->settled` on read so `Cancellation::settle()`
    * invalidates the lease without storing short-lived Exchange objects in
    * `Cancellation::$Owners`.
    */
   public private(set) null|Cancellation $Lease = null;
   /**
    * Weak identity of an unsettled lease preserved across `finish()` so a
    * late `hold()`/`relay()` arriving after `finish($code)` still cancels
    * that exact generation instead of finishing it, without creating a cycle.
    *
    * @var null|WeakReference<Cancellation>
    */
   private mixed $FinishedLease = null;
   /** @var null|Poll|Select|Scheduler */
   private mixed $HoldScheduler = null;
   /** @var null|Packages */
   private mixed $HoldPackage = null;
   /** @var null|Decoder_Holding */
   private mixed $HoldDecoder = null;
   private bool $holdClose = false;
   /** @var null|Cancellation */
   private mixed $HoldCancellation = null;
   /** @var array<int,Cancellation> */
   private array $Bridges = [];
   /** @var array<int,Closure(self,null|int):void> */
   private array $Observers = [];
   private null|int $code = null;
   /**
    * Streamed body bytes reported by `Response\Writer` when finishing this
    * exchange (`null` for buffered/non-writer responses).
    */
   public private(set) null|int $bytes = null;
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
    * Initialize cached `Request` private-slot closures once per worker so
    * Request ownership avoids static `WeakMap` churn on short-lived snapshots.
    */
   private static function initialize (): void
   {
      /** @var Closure(Request):self $Open */
      $Open = Closure::bind(
         static function (Request $Request): Exchange {
            $Current = $Request->Exchange;
            if ($Current !== null) {
               return $Current;
            }

            $Exchange = new Exchange;
            $Request->Exchange = $Exchange;

            return $Exchange;
         },
         null,
         Request::class,
      );
      /** @var Closure(Request):(null|self) $Read */
      $Read = Closure::bind(
         static fn (Request $Request): null|Exchange => $Request->Exchange,
         null,
         Request::class,
      );
      /** @var Closure(Request,self):(null|self) $Bind */
      $Bind = Closure::bind(
         static function (Request $Request, Exchange $Target): null|Exchange {
            $Previous = $Request->Exchange;
            if ($Previous === null || $Previous === $Target) {
               $Request->Exchange = $Target;

               return null;
            }

            return $Previous;
         },
         null,
         Request::class,
      );
      /** @var Closure(Request):(null|self) $Clear */
      $Clear = Closure::bind(
         static function (Request $Request): null|Exchange {
            $Previous = $Request->Exchange;
            if ($Previous !== null) {
               $Request->Exchange = null;
            }

            return $Previous;
         },
         null,
         Request::class,
      );
      /** @var Closure(null|Request,null|Request,self):void $Unbind */
      $Unbind = Closure::bind(
         static function (null|Request $First, null|Request $Second, Exchange $Target): void {
            if ($First !== null && $First->Exchange === $Target) {
               $First->Exchange = null;
            }
            if ($Second !== null && $Second->Exchange === $Target) {
               $Second->Exchange = null;
            }
         },
         null,
         Request::class,
      );

      self::$OpenRequest = $Open;
      self::$ReadRequest = $Read;
      self::$BindRequest = $Bind;
      self::$ClearRequest = $Clear;
      self::$UnbindRequest = $Unbind;
      if (self::$reboundBound === false) {
         self::$reboundBound = true;
         $ReboundRef = Closure::bind(
            static function & (): bool {
               return Packages::$rebound;
            },
            null,
            Packages::class
         );
         self::$rebound = &$ReboundRef();
      }
   }

   /**
    * Return the active exchange bound to `$Owner` or open, bind, and record a
    * fresh exchange in a single private-slot closure hop.
    *
    * @internal
    */
   public static function open (Request $Owner): self
   {
      if (self::$OpenRequest === null) {
         self::initialize();
      }
      /** @var Closure(Request):self $Open */
      $Open = self::$OpenRequest;

      $Exchange = $Open($Owner);
      if ($Exchange->FirstAlias === null) {
         $Refs = self::$AliasRefs ??= new WeakMap;
         $Exchange->FirstAlias = $Refs[$Owner] ??= WeakReference::create($Owner);
      }

      return $Exchange;
   }

   /**
    * Record `$Owner` as a weak alias of this live exchange when the caller
    * (`Request::capture()`) has already bound `$Owner->Exchange = $this` on a
    * fresh clone (avoids `Exchange::admit()`'s private-slot closure hop).
    *
    * @internal
    */
   public function alias (Request $Owner): void
   {
      if ($this->finished) {
         return;
      }

      $this->record($Owner);
   }

   /**
    * Bind a newly admitted exchange to its live Request owner.
    */
   public static function admit (Request $Owner, self $Exchange): void
   {
      if ($Exchange->finished) { // @phpstan-ignore if.alwaysFalse
         return;
      }

      if (self::$BindRequest === null) {
         self::initialize();
      }
      /** @var Closure(Request,self):(null|self) $Bind */
      $Bind = self::$BindRequest;

      $Previous = $Bind($Owner, $Exchange);
      if ($Previous !== null) {
         self::evict($Owner, $Exchange, $Previous);

         if ($Exchange->finished) { // @phpstan-ignore if.alwaysFalse
            return;
         }

         $Bind($Owner, $Exchange);
      }

      $Exchange->record($Owner);
   }

   /**
    * Drain displaced exchanges on `$Owner` before admitting `$Exchange`
    * (cold helper keeping `admit()` free of a 0-iteration `while` loop for JIT).
    */
   private static function evict (Request $Owner, self $Exchange, self $Previous): void
   {
      /** @var Closure(Request):(null|self) $Clear */
      $Clear = self::$ClearRequest;
      /** @var Closure(Request):(null|self) $Read */
      $Read = self::$ReadRequest;

      // ! Drain a displaced owner before publishing the requested exchange.
      //   A terminal observer may re-enter admission; looping ensures that an
      //   intervening token cannot be silently orphaned or replace the caller's
      //   final binding.
      while (true) {
         $Clear($Owner);
         if ($Previous->forget($Owner)) {
            $Previous->finish(null);
         }

         $Previous = $Read($Owner);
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
      if (self::$ClearRequest === null) {
         self::initialize();
      }
      /** @var Closure(Request):(null|self) $Clear */
      $Clear = self::$ClearRequest;

      $Exchange = $Clear($Owner);
      if ($Exchange === null) {
         return null;
      }

      $Released = $Exchange;
      if ($Exchange->forget($Owner)) {
         $Exchange->finish(null);

         /** @var Closure(Request):(null|self) $Read */
         $Read = self::$ReadRequest;
         if ($Read($Owner) !== null) {
            self::drain($Owner);
         }
      }

      return $Released;
   }

   /**
    * Drain any intervening exchange re-admitted by a terminal observer during
    * `release()` (cold helper keeping `release()` free of a 1-iteration loop for JIT).
    */
   private static function drain (Request $Owner): void
   {
      /** @var Closure(Request):(null|self) $Clear */
      $Clear = self::$ClearRequest;

      while (($Exchange = $Clear($Owner)) !== null) {
         if ($Exchange->forget($Owner)) {
            // ! A terminal observer may re-admit another token on this
            //   reusable Request. The loop drains that intervening owner
            //   before the next HTTP message is allowed to proceed.
            $Exchange->finish(null);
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
      if ($Owner instanceof Response) {
         $Write = self::$WriteResponse;
         if ($Write === null) {
            /** @var Closure(Response,null|self):void $Write */
            $Write = Closure::bind(
               static function (Response $Response, null|Exchange $Target): void {
                  $Response->Exchange = $Target;
               },
               null,
               Response::class,
            );
            self::$WriteResponse = $Write;
         }

         $Write($Owner, $Exchange);

         return;
      }

      if ($Exchange === null) {
         $Snapshots = self::$Snapshots;
         if ($Snapshots !== null) {
            unset($Snapshots[$Owner]);
         }

         return;
      }

      $Snapshots = self::$Snapshots ??= new WeakMap;
      $Snapshots[$Owner] = $Exchange;
      if (self::$tracked === false && self::$watched !== []) {
         foreach (self::$watched as $class => $_) {
            if ($Owner instanceof $class) {
               self::$tracked = true;
               break;
            }
         }
      }
   }

   /**
    * Register an owner class whose presence in `$Snapshots` must flip
    * `$tracked` so hot pooled paths skip WeakMap checks while only unrelated
    * snapshot owners are registered.
    *
    * @param class-string $class
    *
    * @internal
    */
   public static function watch (string $class): void
   {
      if (isSet(self::$watched[$class])) {
         return;
      }

      self::$watched[$class] = true;
      if (self::$tracked === false && self::$Snapshots !== null) {
         foreach (self::$Snapshots as $Existing => $_) {
            if ($Existing instanceof $class) {
               self::$tracked = true;
               break;
            }
         }
      }
   }

   /**
    * Remove weak lifecycle snapshots recorded in `self::$Snapshots` for up to
    * three owners (e.g. a pooled Request and its Header/Body), draining
    * cross-owner re-entrant re-tracking across up to 8 passes, containing
    * destructor throwables, and quarantining any surviving overflow entries so
    * all targets are guaranteed detached.
    *
    * Note: detaches `self::$Snapshots` WeakMap entries only — active `Request`
    * aliases are cleared via `release()`, and `Response` slots via
    * `track($Response, null)`.
    *
    * @internal
    */
   public static function untrack (
      object $Owner,
      null|object $Second = null,
      null|object $Third = null,
      bool $quarantine = false,
   ): bool
   {
      $Snapshots = self::$Snapshots;
      if ($Snapshots === null) {
         return false;
      }

      $removed = false;
      $hops = 0;
      if ($quarantine === false) {
         while ($hops < 8) {
            $progress = false;
            if (isSet($Snapshots[$Owner])) {
               $Removed = $Snapshots[$Owner];
               unset($Snapshots[$Owner]);
               Throwables::drop($Removed);
               $progress = true;
               $removed = true;
            }
            if ($Second !== null && isSet($Snapshots[$Second])) {
               $Removed = $Snapshots[$Second];
               unset($Snapshots[$Second]);
               Throwables::drop($Removed);
               $progress = true;
               $removed = true;
            }
            if ($Third !== null && isSet($Snapshots[$Third])) {
               $Removed = $Snapshots[$Third];
               unset($Snapshots[$Third]);
               Throwables::drop($Removed);
               $progress = true;
               $removed = true;
            }
            if ($progress === false) {
               break;
            }
            ++$hops;
         }
      }

      if ($quarantine || $hops >= 8) {
         if (isSet($Snapshots[$Owner])) {
            $Remaining = $Snapshots[$Owner];
            unset($Snapshots[$Owner]);
            Throwables::quarantine($Remaining);
            unset($Remaining);
            $removed = true;
         }
         if ($Second !== null && isSet($Snapshots[$Second])) {
            $Remaining = $Snapshots[$Second];
            unset($Snapshots[$Second]);
            Throwables::quarantine($Remaining);
            unset($Remaining);
            $removed = true;
         }
         if ($Third !== null && isSet($Snapshots[$Third])) {
            $Remaining = $Snapshots[$Third];
            unset($Snapshots[$Third]);
            Throwables::quarantine($Remaining);
            unset($Remaining);
            $removed = true;
         }
      }

      return $removed;
   }

   /**
    * Fetch the exchange carried by one active Request alias or snapshot.
    */
   public static function fetch (object $Owner): null|self
   {
      if ($Owner instanceof Response) {
         $Read = self::$ReadResponse;
         if ($Read === null) {
            /** @var Closure(Response):(null|self) $Read */
            $Read = Closure::bind(
               static fn (Response $Response): null|Exchange => $Response->Exchange,
               null,
               Response::class,
            );
            self::$ReadResponse = $Read;
         }

         return $Read($Owner);
      }

      if ($Owner instanceof Request) {
         if (self::$ReadRequest === null) {
            self::initialize();
         }
         /** @var Closure(Request):(null|self) $Read */
         $Read = self::$ReadRequest;
         $Exchange = $Read($Owner);
         if ($Exchange !== null) {
            return $Exchange;
         }
      }

      $Snapshots = self::$Snapshots;

      return $Snapshots === null ? null : ($Snapshots[$Owner] ?? null);
   }


   /**
    * Record one weak Request alias in the inline slots (spilling to a WeakMap
    * only past two aliases).
    */
   private function record (Request $Owner): void
   {
      if ($this->FirstAlias === null) {
         $Refs = self::$AliasRefs ??= new WeakMap;
         $this->FirstAlias = $Refs[$Owner] ??= WeakReference::create($Owner);

         return;
      }
      $First = $this->FirstAlias->get();
      if ($First === $Owner) {
         return;
      }
      if ($First === null) {
         $Refs = self::$AliasRefs ??= new WeakMap;
         $this->FirstAlias = $Refs[$Owner] ??= WeakReference::create($Owner);

         return;
      }
      if ($this->SecondAlias === null) {
         $this->SecondAlias = WeakReference::create($Owner);

         return;
      }
      $Second = $this->SecondAlias->get();
      if ($Second === $Owner) {
         return;
      }
      if ($Second === null) {
         $this->SecondAlias = WeakReference::create($Owner);

         return;
      }

      $Extra = $this->ExtraAliases ??= new WeakMap;
      $Extra[$Owner] = true;
   }

   /**
    * Forget one weak Request alias and report whether zero live aliases remain.
    */
   private function forget (Request $Owner): bool
   {
      $remaining = false;
      if ($this->FirstAlias !== null) {
         $First = $this->FirstAlias->get();
         if ($First === null || $First === $Owner) {
            $this->FirstAlias = null;
         }
         else {
            $remaining = true;
         }
      }
      if ($this->SecondAlias !== null) {
         $Second = $this->SecondAlias->get();
         if ($Second === null || $Second === $Owner) {
            $this->SecondAlias = null;
         }
         else {
            $remaining = true;
         }
      }
      if ($this->ExtraAliases !== null) {
         unset($this->ExtraAliases[$Owner]);
         if (count($this->ExtraAliases) > 0) {
            $remaining = true;
         }
      }

      return $remaining === false;
   }

   /**
    * Claim this exchange's active cancellation lease without terminalizing any
    * prior lease, returning the previously active lease if any.
    *
    * @internal
    */
   public function claim (Cancellation|Disconnecting $Token): null|Cancellation
   {
      $Previous = $this->Lease;
      if ($Previous !== null && $Previous->settled) {
         $Previous = null;
      }
      if ($Token instanceof Cancellation === false || $Token->settled) {
         return $Previous;
      }

      $this->Lease = $Token;

      return $Previous;
   }

   /**
    * Acquire a distinct `Decoder_Holding` instance from the worker pool.
    *
    * @internal
    */
   public static function acquire (): Decoder_Holding
   {
      return array_pop(self::$HoldPool) ?? new Decoder_Holding;
   }

   /**
    * Register the HTTP/1.1 deferred hold release and generation bridge directly
    * on this exchange without allocating a per-request closure.
    *
    * @param Poll|Select|Scheduler $Event
    *
    * @internal
    */
   public function hold (
      object $Event,
      Packages $Package,
      Decoder_Holding $Hold,
      bool $close,
      Cancellation $Cancellation,
   ): void
   {
      if ($this->finished) {
         self::defer($Event, $Package, $Hold, $this->code, $close);
         self::settle($Cancellation, $this->code, $this->Lease ?? $this->FinishedLease?->get());

         return;
      }

      if ($this->HoldDecoder === null) {
         $this->HoldScheduler = $Event;
         $this->HoldPackage = $Package;
         $this->HoldDecoder = $Hold;
         $this->holdClose = $close;
         if ($this->HoldCancellation === null) {
            $this->HoldCancellation = $Cancellation;
         }
         else {
            $this->Bridges[] = $Cancellation;
         }

         return;
      }

      $this->observe(static function (self $Finished, null|int $code) use (
         $Event,
         $Package,
         $Hold,
         $close,
         $Cancellation,
      ): void {
         self::defer($Event, $Package, $Hold, $code, $close);
         self::settle($Cancellation, $code, $Finished->Lease);
      });
   }

   /**
    * Bridge one deferred generation to this exchange's terminal completion
    * without allocating a closure (used when no HTTP/1.1 hold is installed).
    *
    * @internal
    */
   public function relay (Cancellation $Cancellation): void
   {
      if ($this->finished) {
         self::settle($Cancellation, $this->code, $this->Lease ?? $this->FinishedLease?->get());

         return;
      }

      if ($this->HoldCancellation === null) {
         $this->HoldCancellation = $Cancellation;
      }
      else {
         $this->Bridges[] = $Cancellation;
      }
   }

   /**
    * Schedule deferred HTTP/1.1 hold release on the next reactor tick (slow
    * path when pipelined carry, Connection: close, cancellation, or a replaced
    * decoder prevents immediate synchronous release).
    */
   private static function defer (
      Poll|Select|Scheduler $Event,
      Packages $Package,
      Decoder_Holding $Hold,
      null|int $code,
      bool $close,
   ): void
   {
      // ! Observers run before the parked response is written:
      //   release the hold on the next tick, behind it
      try {
         $Event->defer((int) hrtime(true), static function () use (
            $Package,
            $Hold,
            $code,
            $close,
         ): void {
            if (self::$reboundBound === false) {
               self::initialize();
            }
            $Connection = (self::$rebound === false && $Package instanceof Connection)
               ? $Package
               : $Package->Connection;
            $Socket = $Connection->Socket;
            // ? Closed, or lingering after a close that shut the
            //   write side: nothing held can be answered
            if (
               $Connection->status > Connections::STATUS_ESTABLISHED
               || $Connection->lingering > 0
            ) {
               return;
            }
            // ? The slot changed hands (an SSE stream): its decoder
            //   takes the held bytes, so their charge is not kept
            //   for the life of the stream
            if ($Package->Decoder !== $Hold) {
               if ($Package->carry !== '') {
                  try {
                     $Package->reading($Socket);
                  }
                  catch (Throwable $Error) {
                     $Connection->close();
                     Throwables::drop($Error);
                  }
               }

               return;
            }
            // ? Unanswered, asked to close, or already marked close-after-write/drain
            //   (e.g. a pressured chunked streaming response, H-HSC-34): nothing may follow
            if ($code === null || $close || $Package->closeAfterWrite || $Package->closeAfterDrain) {
               $Package->closeAfterDrain = true;
               $Package->writing($Socket);

               return;
            }

            // @ Decode the held requests, in order
            $Package->Decoder = null;
            if ($Package->carry !== '') {
               try {
                  $Package->reading($Socket);
               }
               catch (Throwable $Error) {
                  $Connection->close();
                  Throwables::drop($Error);
               }
            }
         });
      }
      catch (Throwable $Error) {
         // Keep exchange cancellation settlement isolated from defer() failures.
         Throwables::drop($Error);
      }
   }

   /**
    * Settle a bridged generation when its exchange terminates.
    */
   private static function settle (
      Cancellation $Cancellation,
      null|int $code,
      null|Cancellation $Lease,
   ): void
   {
      if ($Cancellation->settled) {
         return;
      }

      if ($code !== null && $Lease !== $Cancellation) {
         $Cancellation->finish();
      }
      else {
         $Cancellation->cancel();
      }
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
         catch (Throwable $Error) {
            // Same containment contract as observers present at transition.
            Throwables::drop($Error);
         }

         return false;
      }

      $this->Observers[] = $Observer;

      return true;
   }

   /**
    * Record that the response head for this exchange has been committed onto
    * the wire so sibling `Response` clones cannot emit a second head (`R7-S1`).
    */
   public function commit (): void
   {
      $this->committed = true;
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
    * @param null|int $bytes Optional final streamed response body byte count
    *        (supplied by `Response\Writer` completion).
    */
   public function finish (null|int|Response $Response, null|int $bytes = null): bool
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
      $code = is_int($Response)
         ? $Response
         : ($Response instanceof Response ? $Response->code : null);
      $this->code = $code;
      if ($code !== null && $bytes !== null) {
         $this->bytes = $bytes;
      }
      else if ($this->bytes !== null) {
         $this->bytes = null;
      }

      // ! Remove every discovery alias before callbacks. A retained Request
      //   clone must never propagate a completed exchange into later work,
      //   and re-entrant admission is then free to publish a new token.
      $First = $this->FirstAlias;
      $Second = $this->SecondAlias;
      $Extra = $this->ExtraAliases;
      if ($First !== null) {
         $this->FirstAlias = null;
      }
      if ($Second !== null) {
         $this->SecondAlias = null;
      }
      if ($Extra !== null) {
         $this->ExtraAliases = null;
      }
      if ($First !== null || $Second !== null || $Extra !== null) {
         if (self::$UnbindRequest === null) {
            self::initialize();
         }
         /** @var Closure(null|Request,null|Request,self):void $Unbind */
         $Unbind = self::$UnbindRequest;

         $FirstOwner = $First?->get();
         $SecondOwner = $Second?->get();
         if ($FirstOwner !== null || $SecondOwner !== null) {
            $Unbind($FirstOwner, $SecondOwner, $this);
         }
         if ($Extra !== null) {
            foreach ($Extra as $Owner => $_) {
               $Unbind($Owner, null, $this);
            }
         }
      }

      // ! Snapshot and clear hold/bridge/observer state before invoking any
      //   callback so completed exchanges drop every reference synchronously.
      $HoldScheduler = $this->HoldScheduler;
      $HoldPackage = $this->HoldPackage;
      $HoldDecoder = $this->HoldDecoder;
      $holdClose = $this->holdClose;
      $HoldCancellation = $this->HoldCancellation;
      $Bridges = $this->Bridges;
      $Observers = $this->Observers;

      if ($HoldDecoder !== null) {
         $this->HoldScheduler = null;
         $this->HoldPackage = null;
         $this->HoldDecoder = null;
         $this->holdClose = false;
      }
      if ($HoldCancellation !== null) {
         $this->HoldCancellation = null;
      }
      if ($Bridges !== []) {
         $this->Bridges = [];
      }
      if ($Observers !== []) {
         $this->Observers = [];
      }

      if ($HoldDecoder !== null && $HoldPackage !== null && $HoldScheduler !== null) {
         // ? Fast path: answered non-closing HTTP/1.1 request with no pipelined
         //   tail carried behind it. The response writes synchronously before
         //   control returns to the reactor, so releasing `$HoldDecoder`
         //   immediately avoids arming a per-request zero-delay timer and extra
         //   wakeup while preserving exact RFC 9112 §9.3.2 ordering.
         if (self::$reboundBound === false) {
            self::initialize();
         }
         $HoldConnection = (self::$rebound === false && $HoldPackage instanceof Connection)
            ? $HoldPackage
            : $HoldPackage->Connection;
         if (
            $code !== null
            && $holdClose === false
            && $HoldPackage->Decoder === $HoldDecoder
            && $HoldPackage->carry === ''
            && $HoldPackage->gathering === false
            && $HoldPackage->rejected === false
            && $HoldPackage->closeAfterWrite === false
            && $HoldPackage->closeAfterDrain === false
            && is_resource($HoldConnection->Socket)
            && $HoldConnection->status <= Connections::STATUS_ESTABLISHED
            && $HoldConnection->lingering === 0
         ) {
            $HoldPackage->Decoder = null;
            if (count(self::$HoldPool) < self::HOLD_POOL_LIMIT) {
               self::$HoldPool[] = $HoldDecoder;
            }
         }
         else {
            self::defer($HoldScheduler, $HoldPackage, $HoldDecoder, $code, $holdClose);
         }
      }

      if ($HoldCancellation !== null && $HoldCancellation->settled === false) {
         self::settle($HoldCancellation, $code, $this->Lease);
      }
      if ($Bridges !== []) {
         foreach ($Bridges as $Bridged) {
            if ($Bridged->settled === false) {
               self::settle($Bridged, $code, $this->Lease);
            }
         }
      }

      if ($Observers !== []) {
         foreach ($Observers as $Observer) {
            try {
               $Observer($this, $code);
            }
            catch (Throwable $Error) {
               // Observability/ownership cleanup cannot break exchange teardown.
               Throwables::drop($Error);
            }
         }
      }

      if ($this->Lease !== null) {
         if ($this->Lease->settled === false) {
            $this->FinishedLease = WeakReference::create($this->Lease);
         }
         $this->Lease = null;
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
      if ($this->finished === false) {
         $this->finish(null);
      }
   }
}
