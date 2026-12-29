<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Locks;


use function bin2hex;
use function getmypid;
use function random_bytes;
use Throwable;

use Bootgly\ACI\Locks\Driver;


/**
 * A single named non-blocking lock handle bound to a driver.
 *
 * Each `Lock` instance carries its own opaque owner identity so two `Lock`
 * objects for the same name in the same process compete properly: at most one
 * acquires, and the loser's `release()` frees nothing.
 */
class Lock
{
   // * Config
   public private(set) string $name;

   // * Metadata
   private Driver $Driver;
   private string $owner;
   private int $origin;
   private int $pid = 0;
   private bool $held = false;


   public function __construct (string $name, Driver $Driver)
   {
      // * Config
      $this->name = $name;

      // * Metadata
      $this->Driver = $Driver;
      $this->owner = bin2hex(random_bytes(16));
      $this->origin = (int) getmypid();
   }

   /**
    * Try to acquire the lock without blocking.
    */
   public function acquire (): bool
   {
      $acquired = $this->Driver->acquire($this->name, $this->owner);

      if ($acquired) {
         $this->held = true;
         $this->pid = (int) getmypid();
      }

      // :
      return $acquired;
   }

   /**
    * Release the lock if held by this handle.
    */
   public function release (): bool
   {
      $released = $this->Driver->release($this->name, $this->owner);

      $this->held = false;
      $this->pid = 0;

      // :
      return $released;
   }

   /**
    * Check whether this handle currently holds the lock.
    */
   public function check (): bool
   {
      $active = $this->Driver->check($this->name, $this->owner);

      if ($active === false) {
         $this->held = false;
         $this->pid = 0;
      }

      // :
      return $active;
   }

   /**
    * Release resources owned by this process when the handle is destroyed.
    *
    * Never unlocks a parent's lock from inside a forked child process.
    */
   public function __destruct ()
   {
      $current = (int) getmypid();

      if ($this->held) {
         if ($this->pid !== $current) {
            return;
         }
      }
      else if ($this->origin !== $current) {
         return;
      }

      try {
         $this->Driver->release($this->name, $this->owner);
      }
      catch (Throwable) {
         // @ Best-effort cleanup on object destruction.
      }
   }
}
