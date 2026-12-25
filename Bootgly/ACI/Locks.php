<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI;


use SensitiveParameter;

use Bootgly\ACI\Locks\Config;
use Bootgly\ACI\Locks\Drivers;
use Bootgly\ACI\Locks\Lock;


/**
 * Named non-blocking lock manager over a single active driver.
 *
 * Layer-shared (ABI-only deps) so scheduled jobs, workers and application code
 * share one mutual-exclusion contract across local files (`File`) and SQL
 * session advisory locks (`Database`).
 */
class Locks
{
   // * Config
   public Config $Config;

   // * Data
   public Drivers $Drivers;


   /**
    * @param array<string,mixed>|Config $config
    */
   public function __construct (#[SensitiveParameter] array|Config $config = [])
   {
      // * Config
      $this->Config = $config instanceof Config
         ? $config
         : new Config($config);

      // * Data
      $this->Drivers = new Drivers($this->Config);
   }

   /**
    * Fetch a fresh named Lock handle bound to the active driver.
    *
    * Each call returns a distinct `Lock` handle with its own ownership
    * identity so competing callers in the same process never alias each other.
    */
   public function fetch (string $name): Lock
   {
      // :
      return new Lock($name, $this->Drivers->fetch());
   }
}
