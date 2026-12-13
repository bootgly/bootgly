<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Events\Signalling;


use Closure;
use WeakMap;
use WeakReference;


/**
 * Process-wide weak registry of event-loop signal trampolines shared across
 * every `Signalling` implementation (`Select`, `Poll`, and custom loops).
 *
 * Prevents cross-loop signal hijacking (`Select ↔ Poll`) without
 * `ReflectionFunction`, and recognizes stale trampolines left behind after
 * release or destruction without pinning any loop instance in memory.
 */
final class Trampolines
{
   // * Metadata
   /** @var null|WeakMap<Closure,array{Owner:WeakReference<object>,signals:array<int,true>}> */
   private static null|WeakMap $Registry = null;


   /**
    * Record that `$Owner` holds `$signal` behind `$Trampoline`.
    */
   public static function claim (Closure $Trampoline, object $Owner, int $signal): void
   {
      $Registry = self::$Registry ??= new WeakMap;
      if (isset($Registry[$Trampoline])) {
         $Entry = $Registry[$Trampoline];
         $Entry['signals'][$signal] = true;
         $Registry[$Trampoline] = $Entry;

         return;
      }

      $Registry[$Trampoline] = [
         'Owner' => WeakReference::create($Owner),
         'signals' => [$signal => true],
      ];
   }

   /**
    * Mark `$signal` released on `$Trampoline` while keeping the weak
    * trampoline identity so a stale restoration is still detected as foreign.
    */
   public static function release (null|Closure $Trampoline, int $signal): void
   {
      if ($Trampoline === null || self::$Registry === null || isset(self::$Registry[$Trampoline]) === false) {
         return;
      }

      $Entry = self::$Registry[$Trampoline];
      unset($Entry['signals'][$signal]);
      self::$Registry[$Trampoline] = $Entry;
   }

   /**
    * Inspect an installed signal handler closure against `$Caller` for `$signal`.
    *
    * @return null|bool `null` when `$Candidate` is not another loop's trampoline,
    *    `true` when another live loop still holds `$signal`,
    *    `false` when `$Candidate` is a stale trampoline of another loop.
    */
   public static function inspect (Closure $Candidate, object $Caller, int $signal): null|bool
   {
      if (self::$Registry === null || isset(self::$Registry[$Candidate]) === false) {
         return null;
      }

      $Entry = self::$Registry[$Candidate];
      $Owner = $Entry['Owner']->get();
      if ($Owner === $Caller) {
         return null;
      }

      return $Owner !== null && isset($Entry['signals'][$signal]);
   }
}
