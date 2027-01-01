<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Endpoints\Servers;


use function spl_object_id;
use Throwable;
use WeakMap;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\WPI\Endpoints\Servers\Ownership\Scope;


/**
 * Teardown ownership for public/non-final transport and protocol objects.
 *
 * The weak scope registry avoids adding collision-prone public methods to
 * Connection/Stream while keeping late and re-entrant attachment terminal.
 * `attach()`/`detach()` bind and release owners, `close()` notifies them
 * exactly once, and `check()` tells a supervisor whether a scope still
 * carries pending work.
 */
final class Ownership
{
   // * Metadata
   /**
    * Both collections are created on demand, never by the mere act of opening
    * or closing a scope. `attach()` is reachable only from a deferred response,
    * while `close()` runs for every HTTP/2 stream and every connection, so the
    * common scope must not pay for bookkeeping it never uses.
    *
    * A `Lifetime` scope (an HTTP/2 stream) that closes with no entry gets no
    * entry at all: its own `closed` flag is its tombstone, and a late
    * `attach()` writes the entry from it. Any other scope (a connection) and
    * any scope that ever had an entry — every owner of it detached included —
    * keeps the terminal tombstone `close()` writes.
    *
    * @var null|WeakMap<object,Scope>
    */
   private static null|WeakMap $Scopes = null;
   //   Monotonic flag flipped once a watched scope class enters `$Scopes` so
   //   hot pooled paths skip WeakMap checks while only unrelated scopes (e.g.
   //   `Connection`) are registered.
   private static bool $tracked = false;
   /** @var array<class-string, true> */
   private static array $watched = [];
   /** @var array<class-string, true> Exact classes confirmed not matching `$watched` (cleared on `watch()`). */
   private static array $unwatched = [];
   /**
    * Count of open (non-closed) `Lifetime` scopes currently registered in
    * `$Scopes`. While zero, `close()` on an already-closed `Lifetime` scope
    * returns in O(1) without probing or allocating `$Scopes`.
    */
   private static int $liveLifetimes = 0;


   /**
    * Attach one teardown owner to a live scope.
    */
   public static function attach (object $Scope, Disconnecting $Owner): void
   {
      self::join($Scope, $Owner);
   }

   /**
    * Fetch the mutable scope state for `$Scope` without mutating the registry,
    * letting hot callers (`Response::defer()`) combine the backstop check and
    * generation attachment in a single WeakMap lookup.
    *
    * @internal
    */
   public static function fetch (object $Scope): null|Scope
   {
      $Scopes = self::$Scopes;

      return $Scopes === null ? null : ($Scopes[$Scope] ?? null);
   }

   /**
    * Register a scope class whose presence in `$Scopes` must flip `$tracked`
    * so hot pooled paths skip WeakMap checks while only unrelated scopes (e.g.
    * `Connection`) are registered.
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
      if (self::$tracked === false && self::$Scopes !== null) {
         foreach (self::$Scopes as $Existing => $_) {
            if ($Existing instanceof $class) {
               self::$tracked = true;
               break;
            }
         }
      }
   }

   /**
    * Inspect whether any of up to three scopes carries an entry in `$Scopes`
    * (live or closed tombstone) without mutating the registry.
    *
    * @internal
    */
   public static function inspect (
      object $Scope,
      null|object $Second = null,
      null|object $Third = null,
   ): bool
   {
      $Scopes = self::$Scopes;
      if ($Scopes === null) {
         return false;
      }

      return isSet($Scopes[$Scope])
         || ($Second !== null && isSet($Scopes[$Second]))
         || ($Third !== null && isSet($Scopes[$Third]));
   }

   /**
    * Attach one teardown owner to a live scope and return its mutable scope
    * state for direct O(1) detachment, or `null` when the scope was already
    * closed and `$Owner->disconnect()` was notified terminally.
    *
    * @internal
    */
   public static function join (object $Scope, Disconnecting $Owner): null|Scope
   {
      $Scopes = self::$Scopes ??= new WeakMap;
      if (self::$tracked === false && self::$watched !== [] && isSet(self::$unwatched[$Scope::class]) === false) {
         $matched = false;
         foreach (self::$watched as $class => $_) {
            if ($Scope instanceof $class) {
               self::$tracked = true;
               $matched = true;
               break;
            }
         }
         if ($matched === false) {
            self::$unwatched[$Scope::class] = true;
         }
      }
      $State = $Scopes[$Scope] ?? null;

      if ($State === null) {
         // ! A Lifetime scope that closed with no entry was left without a
         //   tombstone by close(): its own flag stands for it. Take the
         //   tombstone from it now, so the branch below records this owner as
         //   notified (and stores the entry) before disconnect() runs.
         if ($Scope instanceof Lifetime && $Scope->closed) {
            $State = new Scope;
            $State->closed = true;
            $Scopes[$Scope] = $State;
         }
         else {
            $State = new Scope;
            $State->Owners[spl_object_id($Owner)] = $Owner;
            $Scopes[$Scope] = $State;
            if ($Scope instanceof Lifetime) {
               self::$liveLifetimes++;
            }

            return $State;
         }
      }

      if ($State->closed) {
         // ! Record terminal notification before invoking extension code.
         //   The same owner can then attach itself from disconnect() without
         //   recursing, and repeated late attachment remains exactly once.
         $Notified = $State->Notified;
         if ($Notified !== null && isSet($Notified[$Owner])) {
            return null;
         }

         // ! A scope that closed without owners carries no Notified map yet.
         //   It has to exist before the callback, or a re-entrant attach from
         //   inside disconnect() would notify this same owner a second time.
         if ($Notified === null) {
            /** @var WeakMap<Disconnecting,true> $Notified */
            $Notified = new WeakMap;
            $State->Notified = $Notified;
         }

         $Notified[$Owner] = true;

         try {
            $Owner->disconnect();
         }
         catch (Throwable $Error) {
            // Late ownership cannot reopen or break a closed scope.
            Throwables::drop($Error);
         }

         return null;
      }

      $State->Owners[spl_object_id($Owner)] = $Owner;

      return $State;
   }

   /**
    * Detach one owner after its work completed normally.
    */
   public static function detach (object $Scope, Disconnecting $Owner): void
   {
      $Scopes = self::$Scopes;
      if ($Scopes === null) {
         return;
      }

      $State = $Scopes[$Scope] ?? null;
      // ! A closed scope retains notified identities as terminal tombstones.
      //   Removing one would allow a later attach to notify it twice.
      if ($State === null || $State->closed) {
         return;
      }

      unset($State->Owners[spl_object_id($Owner)]);
   }

   /**
    * Check whether a live scope still carries at least one attached owner.
    *
    * The transport idle reaper asks this before closing a silent connection:
    * a parked deferred exchange writes nothing while it waits, but its
    * generation is attached here until it settles — pending work, not
    * idleness. A closed scope (its notified tombstones) and an empty scope
    * left allocated by `detach()` both report false.
    */
   public static function check (object $Scope): bool
   {
      // ?
      $Scopes = self::$Scopes;
      if ($Scopes === null) {
         return false;
      }

      $State = $Scopes[$Scope] ?? null;
      if ($State === null || $State->closed) {
         return false;
      }

      // :
      return $State->Owners !== [];
   }

   /**
    * Close a scope and notify every attached owner exactly once.
    */
   public static function close (object $Scope): void
   {
      if ($Scope instanceof Lifetime && $Scope->closed && self::$liveLifetimes === 0) {
         return;
      }

      $Scopes = self::$Scopes;
      if ($Scopes === null) {
         if ($Scope instanceof Lifetime && $Scope->closed) {
            return;
         }
         $Scopes = self::$Scopes = new WeakMap;
      }
      else if ($Scopes->count() === 0) {
         self::$liveLifetimes = 0;
      }
      $State = $Scopes[$Scope] ?? null;

      // ? A Lifetime scope with no entry — the common HTTP/2 stream, nothing
      //   ever attached — already states its closure: no tombstone, and a
      //   late attach() takes it from the flag. Strictly no entry: a scope
      //   whose owners all detached keeps the tombstone written below.
      if ($State === null && $Scope instanceof Lifetime && $Scope->closed) {
         return;
      }

      if ($State !== null && $State->closed) {
         return;
      }

      // ? Nothing ever attached — the common case for every connection. Only
      //   the terminal tombstone is required, so a late attach still observes
      //   closure; both collections stay unallocated and attach() creates the
      //   Notified map on demand.
      if ($State === null) {
         $State = new Scope;
         $State->closed = true;
         $Scopes[$Scope] = $State;
         if (self::$tracked === false && self::$watched !== []) {
            foreach (self::$watched as $class => $_) {
               if ($Scope instanceof $class) {
                  self::$tracked = true;
                  break;
               }
            }
         }

         return;
      }

      if ($State->Owners === []) {
         $State->closed = true;
         if ($Scope instanceof Lifetime && self::$liveLifetimes > 0) {
            self::$liveLifetimes--;
         }

         return;
      }

      /** @var WeakMap<Disconnecting,true> $Notified */
      $Notified = $State->Notified ??= new WeakMap;

      $Pending = $State->Owners;
      foreach ($Pending as $Owner) {
         $Notified[$Owner] = true;
      }

      // ! Commit before callbacks. Weak notified tombstones stop recursive or
      //   repeated attachment without retaining a closed owner/scope cycle;
      //   the local snapshot keeps each pending owner alive through its call.
      //   The owner map is emptied before invoking callbacks — a closed scope
      //   never attaches again.
      $State->closed = true;
      $State->Owners = [];
      if ($Scope instanceof Lifetime && self::$liveLifetimes > 0) {
         self::$liveLifetimes--;
      }

      foreach ($Pending as $Owner) {
         try {
            $Owner->disconnect();
         }
         catch (Throwable $Error) {
            // One teardown owner cannot suppress another or the scope close.
            Throwables::drop($Error);
         }
      }
   }
}
