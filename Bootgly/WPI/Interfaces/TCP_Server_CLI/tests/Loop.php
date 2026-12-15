<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\tests;


use ReflectionProperty;

use Bootgly\ACI\Events\Timers;
use Bootgly\WPI\Events\Select;


/**
 * Shared event-loop double of the gathered-write specs: every watcher
 * registration succeeds — the fixture sockets are user-space streams the
 * real reactor refuses — and is recorded; timers are the real ones.
 */
final class Loop extends Select
{
   /**
    * The flags add() was asked for, in order.
    *
    * @var array<int,int>
    */
   public array $added = [];
   /**
    * The flags del() was asked for, in order.
    *
    * @var array<int,int>
    */
   public array $removed = [];


   public function __construct ()
   {
      // ! The real timer engine — the one piece of Select::__construct() the
      //   gathered-write paths (linger, write deadline) arm and cancel
      new ReflectionProperty(Select::class, 'Timers')->setValue($this, new Timers);
   }

   public function add ($Socket, int $flag, mixed $payload): bool
   {
      $this->added[] = $flag;

      return true;
   }

   public function del ($Socket, int $flag): bool
   {
      $this->removed[] = $flag;

      return true;
   }
}
