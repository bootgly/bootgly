<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Deadline;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;


/**
 * RES-13: the re-arming deadline of a deferral leaves no cycle behind. Once
 * the generation settles, its Cancellation is freed by refcounting — never
 * left to the cycle collector — and no expiry stays armed on the reactor. A
 * deadline stopped before it is armed (a rejected first wait) arms nothing.
 */
return new Test(
   description: 'Response\Deadline: a settled generation frees its token by refcounting and leaves no expiry armed',
   test: new Assertions(Case: function (): Generator {
      // ! A reactor with no loop: only its timer table is read
      $Event = new ReflectionClass(Select::class)->newInstanceWithoutConstructor();
      (function (): void {
         $this->MonotonicTimers = [];
         $this->Timers = [];
         $this->timer = 0;
         $this->Repeaters = [];
      })->call($Event);
      $count = static fn (): int => count((fn (): array => $this->MonotonicTimers)->call($Event));
      $Fiber = new Fiber(static function (): void {
         Fiber::suspend(1);
      });
      $Fiber->start();
      // ! One generation: arm, observe, settle — as Response::defer() does
      $generate = static function (bool $stopped) use ($Event, $Fiber, $count): array {
         $Cancellation = new Cancellation;
         $Deadline = new Deadline($Event, $Fiber, $Cancellation, 5, static fn (int|float $budget): Timeout => new Timeout($budget));
         if ($stopped) {
            $Deadline->stop();
         }
         $Deadline->arm();
         $armed = $count();
         $Cancellation->observe(static function () use ($Deadline): void {
            $Deadline->stop();
         });
         $Cancellation->finish();

         return [WeakReference::create($Cancellation), $armed];
      };

      $enabled = gc_enabled();
      gc_disable();
      try {
         // @
         [$Token, $armed] = $generate(false);
         $alive = $Token->get() !== null;
         $left = $count();
         [$Stopped, $none] = $generate(true);
      }
      finally {
         if ($enabled) {
            gc_enable();
         }
      }

      yield new Assertion(
         description: 'The armed expiry is cancelled at settle and the token is freed without the collector — ' . json_encode([$armed, $alive, $left])
      )
         ->expect([$armed, $alive, $left])
         ->to->be([1, false, 0])
         ->assert();

      yield new Assertion(
         description: 'A deadline stopped before arm() arms nothing — ' . json_encode([$none, $Stopped->get() !== null])
      )
         ->expect([$none, $Stopped->get() !== null])
         ->to->be([0, false])
         ->assert();
   })
);
