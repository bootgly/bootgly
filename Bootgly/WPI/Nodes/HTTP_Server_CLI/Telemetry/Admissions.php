<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry;


use Closure;
use Throwable;
use WeakMap;

use Bootgly\ABI\Events\Emitter;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;


/**
 * Non-stoppable request admission observers, isolated from the public event bus.
 *
 * Public Received listeners remain mutable and may stop propagation or throw.
 * Encoders invoke this final registry first so one application listener cannot
 * make an admitted exchange invisible to already-booted core telemetry.
 *
 * The encoders gate core admission on `$admitting`, never on the public event
 * bus: an observer registered here is opened for whatever `Received` listeners
 * exist or go away, and its admission makes the encoders emit nothing.
 */
final class Admissions
{
   // * Metadata
   /**
    * Whether any core observer was registered, on any emitter — the encoders'
    * gate before they call `open()`, which still answers per emitter. Set by
    * `listen()` only, and never cleared (observers are never removed).
    *
    * Publicly writable only because PHP 8.4 has no asymmetric visibility for
    * a static property: it is the per-request gate, so it stays a property
    * read. Never write it — cleared while an observer is registered, every
    * observer stops being admitted, silently. A spec that darkens it for a
    * case puts the value it found back in a `finally`.
    */
   public static bool $admitting = false;
   /** @var null|WeakMap<Emitter,array<int,Closure(Exchange):void>> */
   private static null|WeakMap $Emitters = null;


   /**
    * Register one core observer for an emitter.
    *
    * @param Closure(Exchange):void $Observer
    */
   public static function listen (Emitter $Emitter, Closure $Observer): void
   {
      // ! The encoders' admission gate: one static read on the unobserved
      //   synchronous path, independent of any `Received` listener
      self::$admitting = true;

      $Emitters = self::$Emitters ??= new WeakMap;
      /** @var array<int,Closure(Exchange):void> $Observers */
      $Observers = $Emitters[$Emitter] ?? [];
      $Observers[] = $Observer;
      $Emitters[$Emitter] = $Observers;
   }

   /**
    * Open and admit a lifecycle only when this emitter has core observers.
    *
    * Encoders call this only behind their admission gate (`$admitting`, or a
    * demanding public `Received` listener). Keeping the empty-registry branch
    * allocation-free preserves the observability opt-in contract — an emitter
    * without observers opens nothing even once another emitter has some —
    * while observed requests still receive their token before the mutable
    * public event bus runs.
    */
   public static function open (Emitter $Emitter, Request $Request): null|Exchange
   {
      // ! One registry read per request: the observers read here are the
      //   ones admitted below.
      $Emitters = self::$Emitters;
      $Observers = $Emitters === null ? [] : ($Emitters[$Emitter] ?? []);
      if ($Observers === []) {
         return null;
      }

      $Exchange = new Exchange;
      Exchange::admit($Request, $Exchange);
      self::deliver($Observers, $Exchange);

      return $Exchange;
   }

   /**
    * Admit an exchange to every core observer without public propagation.
    */
   public static function admit (Emitter $Emitter, Exchange $Exchange): void
   {
      $Emitters = self::$Emitters;
      if ($Emitters === null) {
         return;
      }

      self::deliver($Emitters[$Emitter] ?? [], $Exchange);
   }

   /**
    * Deliver an exchange to the given core observers, each one isolated.
    *
    * @param array<int,Closure(Exchange):void> $Observers
    */
   private static function deliver (array $Observers, Exchange $Exchange): void
   {
      foreach ($Observers as $Observer) {
         try {
            $Observer($Exchange);
         }
         catch (Throwable) {
            // ! Core observers are isolated: one broken registry must not
            //   blind later registries or abort application event delivery.
         }
      }
   }
}
