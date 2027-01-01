<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events;


use function spl_object_id;
use function strcasecmp;
use Closure;
use Fiber;
use Throwable;
use WeakMap;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Ownership\Scope;
use Bootgly\WPI\Events\Cancellation\Lease;


/**
 * One terminal generation of scheduled work.
 *
 * Weak aliases let the scheduler and response locate the same generation
 * without adding collision-prone methods to public/non-final reactor classes.
 * A completed old token cannot affect a Fiber after that object is pooled and
 * linked to a new generation.
 */
final class Cancellation implements Disconnecting
{
   // * Metadata
   /** @var null|WeakMap<object,null|self> */
   private static null|WeakMap $Owners = null;
   //   Monotonic flag flipped once a watched owner class enters `$Owners` so
   //   hot pooled paths skip WeakMap checks while only unrelated owners (e.g.
   //   `Fiber`) are registered.
   private static bool $tracked = false;
   /** @var array<class-string, true> */
   private static array $watched = [];
   /** @var array<class-string, true> Exact classes confirmed not matching `$watched` (cleared on `watch()`). */
   private static array $unwatched = [];
   private static bool $fiberWatched = false;
   private static bool $fiberReader = false;
   /** @var array<class-string,Closure(object):(null|self)> */
   private static array $Readers = [];
   /** @var array<class-string,Closure(object):void> */
   private static array $Clearers = [];

   /**
    * Whether this generation has reached a terminal state (finished or cancelled).
    */
   public private(set) bool $settled = false;
   /**
    * Whether this generation ended by cancellation — as opposed to a normal
    * completion or a handoff, which settle it the same way for `check()`.
    */
   public private(set) bool $cancelled = false;

   // ! Hot private nullable-object slots typed `mixed` (strictly typed via
   //   PHPDoc for PHPStan Level 9) to avoid per-write `zend_jit_assign_to_typed_prop`
   //   and `zend_check_user_type_slow` calls in PHP 8.5/8.6 tracing JIT.
   /** @var null|WeakReference<object> */
   private mixed $FirstAlias = null;
   /** @var null|WeakReference<object> */
   private mixed $SecondAlias = null;
   /** @var null|WeakMap<object,true> */
   private mixed $ExtraAliases = null;

   /** @var null|object */
   private mixed $GuardTarget = null;
   /** @var null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
   private mixed $GuardReference = null;
   /** @var null|Closure(object,WeakReference<Fiber<mixed,mixed,mixed,mixed>>,bool):void */
   private mixed $GuardHandler = null;

   /** @var null|Scope */
   private mixed $PrimaryScope = null;
   /** @var null|Scope */
   private mixed $SecondaryScope = null;
   /** @var array<int,Scope> */
   private array $ExtraScopes = [];

   /** @var null|Closure(Fiber<mixed,mixed,mixed,mixed>,self,int):void */
   private mixed $Evict = null;
   /** @var null|WeakReference<Fiber<mixed,mixed,mixed,mixed>> */
   private mixed $EvictFiber = null;
   private int $evictBinding = 0;

   /** @var null|Disconnecting */
   private mixed $CancelTarget = null;
   /** @var array<int,Disconnecting> */
   private array $ExtraCancelTargets = [];

   /** @var array<int,Closure(self,bool):void> */
   private array $Observers = [];


   /**
    * Register a class-level direct reader consulted by `fetch()` on cache miss
    * so non-final framework entities (`Response`, `Request`) can keep their
    * active generation on a private property without inserting short-lived
    * clones into `self::$Owners` or adding public properties/methods.
    *
    * @param class-string $class
    * @param Closure(object):(null|self) $Reader
    * @param null|Closure(object):void $Clearer
    *
    * @internal
    */
   public static function register (string $class, Closure $Reader, null|Closure $Clearer = null): void
   {
      self::$Readers[$class] = $Reader;
      if (strcasecmp($class, Fiber::class) === 0) {
         self::$fiberReader = true;
      }
      if ($Clearer !== null) {
         self::$Clearers[$class] = $Clearer;
      }
      else {
         unset(self::$Clearers[$class]);
      }
   }

   /**
    * Resolve the registered reader/clearer pair for `$Owner`, if any.
    *
    * @return null|array{0:Closure(object):(null|self),1:null|Closure(object):void}
    */
   private static function resolve (object $Owner): null|array
   {
      $class = $Owner::class;
      $Reader = self::$Readers[$class] ?? null;
      if ($Reader !== null) {
         return [$Reader, self::$Clearers[$class] ?? null];
      }

      foreach (self::$Readers as $candidateClass => $Candidate) {
         if ($Owner instanceof $candidateClass) {
            return [$Candidate, self::$Clearers[$candidateClass] ?? null];
         }
      }

      return null;
   }

   /**
    * Open and publish a fresh generation for one owner.
    *
    * @param null|WeakReference<object> $Reference Optional caller-pinned weak
    *    reference for `$Owner` (e.g. a pooled Fiber's cached WeakReference) to
    *    skip per-request `WeakReference::create()` / `EG(weakrefs)` churn.
    */
   public static function open (object $Owner, null|WeakReference $Reference = null): self
   {
      $Token = new self;
      if ($Owner instanceof Fiber && self::$fiberReader === false) {
         $Owners = self::$Owners ??= new WeakMap;
         $Previous = $Owners[$Owner] ?? null;
         if ($Previous !== null) {
            self::drain($Owners, $Owner, $Token, $Previous);
            if ($Token->settled) { // @phpstan-ignore if.alwaysFalse
               return $Token;
            }
         }

         $Owners[$Owner] = $Token;
         if (self::$tracked === false && self::$fiberWatched) {
            self::$tracked = true;
         }
         $Token->FirstAlias = ($Reference !== null && $Reference->get() === $Owner)
            ? $Reference
            : WeakReference::create($Owner);

         return $Token;
      }

      self::link($Owner, $Token);

      return $Token;
   }

   /**
    * Link another weak owner alias to this exact generation.
    */
   public static function link (object $Owner, self $Token): void
   {
      if ($Token->settled) { // @phpstan-ignore if.alwaysFalse
         return;
      }

      if ($Owner instanceof Lease) {
         while (true) {
            $Previous = $Owner->Lease;
            if ($Previous instanceof self === false || $Previous->settled || $Previous === $Token) {
               break;
            }
            $Previous->cancel();
         }

         if ($Token->settled) { // @phpstan-ignore if.alwaysFalse
            return;
         }

         $Owner->claim($Token);

         return;
      }

      $Owners = self::$Owners ??= new WeakMap;

      $Previous = $Owners[$Owner] ?? null;
      if ($Previous !== null && $Previous !== $Token) {
         self::drain($Owners, $Owner, $Token, $Previous);
      }
      if (self::$Readers !== [] && ($Owner instanceof Fiber === false || self::$fiberReader)) {
         $Slot = self::resolve($Owner);
         if ($Slot !== null) {
            [$Reader, $Clearer] = $Slot;
            while (true) {
               $Prior = $Reader($Owner);
               if ($Prior === null || $Prior->settled || $Prior === $Token) {
                  break;
               }
               if ($Clearer !== null) {
                  $Clearer($Owner);
               }
               $Prior->cancel();
               $Reentered = $Owners[$Owner] ?? null;
               if ($Reentered !== null && $Reentered !== $Token) {
                  self::drain($Owners, $Owner, $Token, $Reentered);
               }
            }
         }
      }

      if ($Token->settled) { // @phpstan-ignore if.alwaysFalse
         return;
      }

      $Owners[$Owner] = $Token;
      if (self::$tracked === false && self::$watched !== [] && isSet(self::$unwatched[$Owner::class]) === false) {
         $matched = false;
         foreach (self::$watched as $class => $_) {
            if ($Owner instanceof $class) {
               self::$tracked = true;
               $matched = true;
               break;
            }
         }
         if ($matched === false) {
            self::$unwatched[$Owner::class] = true;
         }
      }
      $Token->record($Owner);
   }

   /**
    * Register an owner class whose presence in `$Owners` must flip `$tracked`
    * so hot pooled paths skip WeakMap checks while only unrelated owners (e.g.
    * `Fiber`) are registered.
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
      self::$unwatched = [];
      if (strcasecmp($class, Fiber::class) === 0) {
         self::$fiberWatched = true;
      }
      if (self::$tracked === false && self::$Owners !== null) {
         foreach (self::$Owners as $Existing => $Token) {
            if ($Token !== null && $Existing instanceof $class) {
               self::$tracked = true;
               break;
            }
         }
      }
   }

   /**
    * Detach up to three owners from their linked cancellation tokens in
    * `self::$Owners` without cancelling those tokens or affecting sibling
    * owners, draining cross-owner re-entrant re-links across up to 8 passes,
    * containing observer destructor throwables, and quarantining any surviving
    * overflow tokens so all targets are guaranteed unlinked.
    *
    * Note: detaches `self::$Owners` WeakMap entries only — registered reader
    * slots (`Request::$Cancellation`, `Response::$Cancellation`) and `Lease`
    * properties are cleared by their own owners.
    *
    * @internal
    */
   public static function unlink (
      object $Owner,
      null|object $Second = null,
      null|object $Third = null,
      bool $quarantine = false,
   ): bool
   {
      $Owners = self::$Owners;
      if ($Owners === null) {
         return false;
      }

      $removed = false;
      $hops = 0;
      if ($quarantine === false) {
         while ($hops < 8) {
            $progress = false;
            if (($Token = $Owners[$Owner] ?? null) !== null) {
               if ($Owner instanceof Fiber) {
                  $Owners[$Owner] = null;
               }
               else {
                  unset($Owners[$Owner]);
               }
               $Token->forget($Owner);
               Throwables::drop($Token);
               $progress = true;
               $removed = true;
            }
            if ($Second !== null && ($Token = $Owners[$Second] ?? null) !== null) {
               if ($Second instanceof Fiber) {
                  $Owners[$Second] = null;
               }
               else {
                  unset($Owners[$Second]);
               }
               $Token->forget($Second);
               Throwables::drop($Token);
               $progress = true;
               $removed = true;
            }
            if ($Third !== null && ($Token = $Owners[$Third] ?? null) !== null) {
               if ($Third instanceof Fiber) {
                  $Owners[$Third] = null;
               }
               else {
                  unset($Owners[$Third]);
               }
               $Token->forget($Third);
               Throwables::drop($Token);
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
         if (($Token = $Owners[$Owner] ?? null) !== null) {
            if ($Owner instanceof Fiber) {
               $Owners[$Owner] = null;
            }
            else {
               unset($Owners[$Owner]);
            }
            $Token->forget($Owner);
            Throwables::quarantine($Token);
            unset($Token);
            $removed = true;
         }
         if ($Second !== null && ($Token = $Owners[$Second] ?? null) !== null) {
            if ($Second instanceof Fiber) {
               $Owners[$Second] = null;
            }
            else {
               unset($Owners[$Second]);
            }
            $Token->forget($Second);
            Throwables::quarantine($Token);
            unset($Token);
            $removed = true;
         }
         if ($Third !== null && ($Token = $Owners[$Third] ?? null) !== null) {
            if ($Third instanceof Fiber) {
               $Owners[$Third] = null;
            }
            else {
               unset($Owners[$Third]);
            }
            $Token->forget($Third);
            Throwables::quarantine($Token);
            unset($Token);
            $removed = true;
         }
      }

      return $removed;
   }

   /**
    * Cancel and fully drain any previous generation linked to `$Owner`
    * (cold helper keeping `link()` free of a 0-iteration `while` loop for JIT).
    *
    * @param WeakMap<object,null|self> $Owners
    */
   private static function drain (WeakMap $Owners, object $Owner, self $Token, self $Previous): void
   {
      // ! Cancel and fully drain a previous generation before publishing the
      //   requested one. Its observers may re-enter link(); the loop removes
      //   every intervening generation without letting a stale callback win.
      while (true) {
         if ($Owner instanceof Fiber) {
            $Owners[$Owner] = null;
         }
         else {
            unset($Owners[$Owner]);
         }
         $Previous->forget($Owner);
         $Previous->cancel();

         $Previous = $Owners[$Owner] ?? null;
         if ($Previous === null || $Previous === $Token) {
            break;
         }
      }
   }

   /**
    * Claim one owner for a generation without terminalizing its prior token.
    *
    * Deferred nesting uses this as a transactional selection lease: the child
    * must be visible while its callback runs, while the parent remains active
    * until scheduler admission commits. A failed child can therefore restore
    * the returned prior generation and let the parent select an error response.
    */
   public static function claim (object $Owner, self $Token): null|self
   {
      if ($Owner instanceof Lease) {
         $Previous = $Owner->claim($Token);

         return $Previous instanceof self ? $Previous : null;
      }

      $Owners = self::$Owners ??= new WeakMap;
      $Previous = $Owners[$Owner] ?? null;
      $SlotClearer = null;
      if ($Previous === null && self::$Readers !== []) {
         $Slot = self::resolve($Owner);
         if ($Slot !== null) {
            [$Reader, $Clearer] = $Slot;
            $Prior = $Reader($Owner);
            if ($Prior !== null && $Prior->settled === false) {
               $Previous = $Prior;
               $SlotClearer = $Clearer;
            }
         }
      }

      if ($Token->settled) {
         return $Previous;
      }
      if ($Previous === $Token) {
         return $Previous;
      }

      if ($Previous !== null) {
         if ($SlotClearer !== null) {
            $SlotClearer($Owner);
         }
         else {
            if ($Owner instanceof Fiber) {
               $Owners[$Owner] = null;
            }
            else {
               unset($Owners[$Owner]);
            }
            // ? Also clear any registered reader-backed slot (e.g. after an
            //   idempotent link($Owner, $Previous)) so finishing $Token never
            //   resurrects $Previous.
            if (self::$Readers !== []) {
               $Slot = self::resolve($Owner);
               if ($Slot !== null && $Slot[1] !== null) {
                  $SlotToken = ($Slot[0])($Owner);
                  if ($SlotToken !== null && $SlotToken !== $Token) {
                     ($Slot[1])($Owner);
                  }
               }
            }
         }
         $Previous->forget($Owner);
      }

      $Owners[$Owner] = $Token;
      if (self::$tracked === false && self::$watched !== [] && isSet(self::$unwatched[$Owner::class]) === false) {
         $matched = false;
         foreach (self::$watched as $class => $_) {
            if ($Owner instanceof $class) {
               self::$tracked = true;
               $matched = true;
               break;
            }
         }
         if ($matched === false) {
            self::$unwatched[$Owner::class] = true;
         }
      }
      $Token->record($Owner);

      return $Previous;
   }

   /**
    * Fetch the generation currently linked to one owner.
    */
   public static function fetch (object $Owner): null|self
   {
      if ($Owner instanceof Lease) {
         $Token = $Owner->Lease;
         if ($Token instanceof self && $Token->settled === false) {
            return $Token;
         }
      }

      $Owners = self::$Owners;
      if ($Owners !== null) {
         $Token = $Owners[$Owner] ?? null;
         if ($Token !== null) {
            return $Token;
         }
      }

      if (self::$Readers !== [] && ($Owner instanceof Fiber === false || self::$fiberReader)) {
         $Slot = self::resolve($Owner);
         if ($Slot !== null) {
            $Token = ($Slot[0])($Owner);
            if ($Token !== null && $Token->settled === false) {
               return $Token;
            }
         }
      }

      return null;
   }


   /**
    * Record one weak owner alias in the inline slots (spilling to a WeakMap
    * only past two aliases).
    */
   private function record (object $Owner): void
   {
      if ($this->FirstAlias === null) {
         $this->FirstAlias = WeakReference::create($Owner);

         return;
      }
      $First = $this->FirstAlias->get();
      if ($First === $Owner) {
         return;
      }
      if ($First === null) {
         $this->FirstAlias = WeakReference::create($Owner);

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
    * Forget one weak owner alias previously recorded on this token.
    */
   private function forget (object $Owner): void
   {
      if ($this->FirstAlias !== null) {
         $First = $this->FirstAlias->get();
         if ($First === null || $First === $Owner) {
            $this->FirstAlias = null;
         }
      }
      if ($this->SecondAlias !== null) {
         $Second = $this->SecondAlias->get();
         if ($Second === null || $Second === $Owner) {
            $this->SecondAlias = null;
         }
      }
      if ($this->ExtraAliases !== null) {
         unset($this->ExtraAliases[$Owner]);
      }
   }

   /**
    * Check whether this generation is terminal.
    */
   public function check (): bool
   {
      return $this->settled;
   }

   /**
    * Attach this generation to one `Ownership` teardown scope and detach it
    * directly on settlement without allocating a closure or doing a second
    * WeakMap lookup. When the caller already resolved a live `$State` via
    * `Ownership::fetch()`, attaches straight into `$State->Owners`.
    *
    * @internal
    */
   public function retain (object $Scope, null|Scope $State = null): bool
   {
      if ($this->settled) {
         return false;
      }

      if ($State !== null && $State->closed === false) {
         $State->Owners[spl_object_id($this)] = $this;
      }
      else {
         $State = Ownership::join($Scope, $this);
         if ($State === null) {
            return false;
         }
      }

      if ($this->settled) { // @phpstan-ignore if.alwaysFalse
         if ($State->closed === false) {
            unset($State->Owners[spl_object_id($this)]);
         }

         return false;
      }

      if ($this->PrimaryScope === null) {
         $this->PrimaryScope = $State;
      }
      else if ($this->SecondaryScope === null) {
         $this->SecondaryScope = $State;
      }
      else {
         $this->ExtraScopes[] = $State;
      }

      return true;
   }

   /**
    * Register the primary generation teardown guard (e.g., Response deadline
    * disarming, Fiber unseating, and cancelled-snapshot cleanup) using a
    * worker-shared closure so `defer()` allocates no per-request closure.
    *
    * @param WeakReference<Fiber<mixed,mixed,mixed,mixed>> $Reference
    * @param Closure(object,WeakReference<Fiber<mixed,mixed,mixed,mixed>>,bool):void $Handler
    *
    * @internal
    */
   public function guard (object $Target, WeakReference $Reference, Closure $Handler): bool
   {
      if ($this->settled) {
         try {
            $Handler($Target, $Reference, $this->cancelled);
         }
         catch (Throwable $Error) {
            // Terminal observers are isolated from one another.
            Throwables::drop($Error);
         }

         return false;
      }

      if ($this->GuardHandler === null && $this->Observers === []) {
         $this->GuardTarget = $Target;
         $this->GuardReference = $Reference;
         $this->GuardHandler = $Handler;

         return true;
      }

      $this->Observers[] = static function (self $Observed, bool $cancelled) use ($Target, $Reference, $Handler): void {
         $Handler($Target, $Reference, $cancelled);
      };

      return true;
   }

   /**
    * Register one scheduler eviction callback for a weakly-held Fiber without
    * allocating a per-binding closure.
    *
    * @param Fiber<mixed,mixed,mixed,mixed> $Fiber
    * @param Closure(Fiber<mixed,mixed,mixed,mixed>,self,int):void $Evict
    *
    * @internal
    */
   public function evict (Fiber $Fiber, Closure $Evict, int $binding = 0): bool
   {
      if ($this->settled) {
         try {
            $Evict($Fiber, $this, $binding);
         }
         catch (Throwable $Error) {
            // Terminal observers are isolated from one another.
            Throwables::drop($Error);
         }

         return false;
      }

      if ($this->Evict === null && $this->Observers === []) {
         $this->Evict = $Evict;
         $GuardRef = $this->GuardReference;
         $this->EvictFiber = ($GuardRef !== null && $GuardRef->get() === $Fiber)
            ? $GuardRef
            : WeakReference::create($Fiber);
         $this->evictBinding = $binding;

         return true;
      }

      $Reference = WeakReference::create($Fiber);
      $this->Observers[] = static function (self $Observed) use ($Reference, $Evict, $binding): void {
         $Target = $Reference->get();
         if ($Target !== null) {
            $Evict($Target, $Observed, $binding);
         }
      };

      return true;
   }

   /**
    * Bind one teardown target notified via `disconnect()` only when this
    * generation ends by cancellation (never on normal completion).
    *
    * @param Disconnecting $Target
    *
    * @internal
    */
   public function relay (object $Target): bool
   {
      if ($this->settled) {
         if ($this->cancelled) {
            try {
               $Target->disconnect();
            }
            catch (Throwable $Error) {
               // Terminal observers are isolated from one another.
               Throwables::drop($Error);
            }
         }

         return false;
      }

      if ($this->CancelTarget === null && $this->Observers === []) {
         $this->CancelTarget = $Target;

         return true;
      }

      if ($this->Observers === []) {
         $this->ExtraCancelTargets[] = $Target;

         return true;
      }

      $this->Observers[] = static function (self $Observed, bool $cancelled) use ($Target): void {
         if ($cancelled) {
            $Target->disconnect();
         }
      };

      return true;
   }

   /**
    * Observe terminal completion or cancellation.
    *
    * @param Closure(self,bool):void $Observer The boolean is true only for
    *    cancellation; a normal handoff/completion reports false.
    */
   public function observe (Closure $Observer): bool
   {
      if ($this->settled) {
         try {
            $Observer($this, $this->cancelled);
         }
         catch (Throwable $Error) {
            // Terminal observers are isolated from one another.
            Throwables::drop($Error);
         }

         return false;
      }

      $this->Observers[] = $Observer;

      return true;
   }

   /**
    * Mark this generation normally complete exactly once.
    */
   public function finish (): bool
   {
      return $this->settle(false);
   }

   /**
    * Cancel this generation exactly once.
    */
   public function cancel (): bool
   {
      return $this->settle(true);
   }

   /**
    * Cancel work owned by a closing transport or protocol scope.
    */
   public function disconnect (): void
   {
      $this->cancel();
   }

   /**
    * Commit one terminal state and notify a stable observer snapshot.
    */
   private function settle (bool $cancelled): bool
   {
      if ($this->settled) {
         return false;
      }

      $this->settled = true;
      $this->cancelled = $cancelled;

      // ! Unpublish this exact generation before callbacks so pooled owners
      //   can be linked to new work without an old observer touching it.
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
      $Owners = self::$Owners;
      if ($Owners !== null) {
         if ($First !== null) {
            $Owner = $First->get();
            if ($Owner !== null && ($Owners[$Owner] ?? null) === $this) {
               if ($Owner instanceof Fiber) {
                  $Owners[$Owner] = null;
               }
               else {
                  unset($Owners[$Owner]);
               }
            }
         }
         if ($Second !== null) {
            $Owner = $Second->get();
            if ($Owner !== null && ($Owners[$Owner] ?? null) === $this) {
               if ($Owner instanceof Fiber) {
                  $Owners[$Owner] = null;
               }
               else {
                  unset($Owners[$Owner]);
               }
            }
         }
         if ($Extra !== null) {
            foreach ($Extra as $Owner => $_) {
               if (($Owners[$Owner] ?? null) === $this) {
                  if ($Owner instanceof Fiber) {
                     $Owners[$Owner] = null;
                  }
                  else {
                     unset($Owners[$Owner]);
                  }
               }
            }
         }
      }

      // ! Snapshot and clear EVERY strong reference before running any
      //   callback so completed generations are freed synchronously by
      //   refcounting with zero cycle-collector debt.
      $GuardTarget = $this->GuardTarget;
      $GuardReference = $this->GuardReference;
      $GuardHandler = $this->GuardHandler;
      if ($GuardHandler !== null) {
         $this->GuardTarget = null;
         $this->GuardReference = null;
         $this->GuardHandler = null;
      }

      $PrimaryScope = $this->PrimaryScope;
      $SecondaryScope = $this->SecondaryScope;
      $ExtraScopes = $this->ExtraScopes;
      if ($PrimaryScope !== null) {
         $this->PrimaryScope = null;
         if ($SecondaryScope !== null) {
            $this->SecondaryScope = null;
         }
         if ($ExtraScopes !== []) {
            $this->ExtraScopes = [];
         }
      }

      $Evict = $this->Evict;
      $EvictFiber = $this->EvictFiber;
      $evictBinding = $this->evictBinding;
      if ($Evict !== null) {
         $this->Evict = null;
         $this->EvictFiber = null;
         $this->evictBinding = 0;
      }

      $CancelTarget = $this->CancelTarget;
      $ExtraCancelTargets = $this->ExtraCancelTargets;
      if ($CancelTarget !== null) {
         $this->CancelTarget = null;
         if ($ExtraCancelTargets !== []) {
            $this->ExtraCancelTargets = [];
         }
      }

      $Observers = $this->Observers;
      if ($Observers !== []) {
         $this->Observers = [];
      }

      if ($GuardHandler !== null && $GuardTarget !== null && $GuardReference !== null) {
         try {
            $GuardHandler($GuardTarget, $GuardReference, $cancelled);
         }
         catch (Throwable $Error) {
            // Cancellation/cleanup must continue through every observer.
            Throwables::drop($Error);
         }
      }

      if ($PrimaryScope !== null) {
         $id = spl_object_id($this);
         if ($PrimaryScope->closed === false) {
            unset($PrimaryScope->Owners[$id]);
         }
         if ($SecondaryScope !== null && $SecondaryScope->closed === false) {
            unset($SecondaryScope->Owners[$id]);
         }
         if ($ExtraScopes !== []) {
            foreach ($ExtraScopes as $Scope) {
               if ($Scope->closed === false) {
                  unset($Scope->Owners[$id]);
               }
            }
         }
      }

      if ($Evict !== null && $EvictFiber !== null) {
         $Target = $EvictFiber->get();
         if ($Target !== null) {
            try {
               $Evict($Target, $this, $evictBinding);
            }
            catch (Throwable $Error) {
               // Cancellation/cleanup must continue through every observer.
               Throwables::drop($Error);
            }
         }
      }

      if ($cancelled && $CancelTarget !== null) {
         try {
            $CancelTarget->disconnect();
         }
         catch (Throwable $Error) {
            // Cancellation/cleanup must continue through every observer.
            Throwables::drop($Error);
         }
         if ($ExtraCancelTargets !== []) {
            foreach ($ExtraCancelTargets as $Target) {
               try {
                  $Target->disconnect();
               }
               catch (Throwable $Error) {
                  // Cancellation/cleanup must continue through every observer.
                  Throwables::drop($Error);
               }
            }
         }
      }

      if ($Observers !== []) {
         foreach ($Observers as $Observer) {
            try {
               $Observer($this, $cancelled);
            }
            catch (Throwable $Error) {
               // Cancellation/cleanup must continue through every observer.
               Throwables::drop($Error);
            }
         }
      }

      return true;
   }
}
