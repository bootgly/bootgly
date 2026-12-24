<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Connections\tests;


use Closure;
use Fiber;
use Throwable;

use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\WPI\Events;


/**
 * A loop with nothing but what every loop has, over one that has it all: what a
 * custom loop looks like to a connection. It keeps the deadlines it was given
 * and the timers cancelled in it.
 */
final class Bare implements Events, Loops, Scheduler
{
   // * Config
   private Events&Loops&Scheduler $Loop;

   // * Metadata
   /** @var array<int,float|int> The deadline of each timer, by its ID. */
   public private(set) array $deadlines = [];
   /** @var array<int,int> */
   public private(set) array $cancelled = [];


   public function __construct (Events&Loops&Scheduler $Loop)
   {
      // * Config
      $this->Loop = $Loop;
   }

   public function add ($Socket, int $flag, $payload): bool
   {
      return $this->Loop->add($Socket, $flag, $payload);
   }
   public function del ($Socket, int $flag): bool
   {
      return $this->Loop->del($Socket, $flag);
   }
   public function loop (): void
   {
      $this->Loop->loop();
   }
   public function destroy (): void
   {
      $this->Loop->destroy();
   }

   public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
   {
      return $this->Loop->schedule($Fiber, $value, $flag);
   }
   public function defer (float|int $deadline, Closure $Callback): int
   {
      $ID = $this->Loop->defer($deadline, $Callback);
      $this->deadlines[$ID] = $deadline;

      return $ID;
   }
   public function cancel (int $ID): bool
   {
      $this->cancelled[] = $ID;

      return $this->Loop->cancel($ID);
   }
   public function interrupt (Fiber $Fiber, Throwable $Throwable): bool
   {
      return $this->Loop->interrupt($Fiber, $Throwable);
   }
}
