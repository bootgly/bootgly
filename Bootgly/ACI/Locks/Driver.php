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


use Bootgly\ACI\Locks\Config;


/**
 * Named non-blocking lock driver contract.
 *
 * Concrete drivers (`File`, `Database`) provide non-blocking mutual exclusion
 * keyed by name and scoped to one caller identity (`$owner`). A second holder
 * never blocks; it receives `false` and its `release()` frees nothing.
 */
abstract class Driver
{
   // * Config
   public Config $Config;


   public function __construct (Config $Config)
   {
      // * Config
      $this->Config = $Config;
   }

   /**
    * Try to acquire a named lock without blocking.
    *
    * @param string $name Lock name.
    * @param string $owner Opaque owner identity token.
    */
   abstract public function acquire (string $name, string $owner = ''): bool;

   /**
    * Release a named lock only when owned by `$owner`.
    *
    * @param string $name Lock name.
    * @param string $owner Opaque owner identity token.
    */
   abstract public function release (string $name, string $owner = ''): bool;

   /**
    * Check whether `$owner` currently holds the named lock.
    *
    * @param string $name Lock name.
    * @param string $owner Opaque owner identity token.
    */
   abstract public function check (string $name, string $owner = ''): bool;
}
