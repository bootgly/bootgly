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


use InvalidArgumentException;

use Bootgly\ABI\Data\Registry;
use Bootgly\ACI\Locks\Config;
use Bootgly\ACI\Locks\Driver;
use Bootgly\ACI\Locks\Drivers\Database;
use Bootgly\ACI\Locks\Drivers\File;


/**
 * Registry of available named-lock drivers.
 *
 * Drivers are instantiated lazily on first `fetch()`. Custom drivers can be
 * plugged in through `register()` without coupling ACI to higher layers.
 *
 * @extends Registry<Driver>
 */
class Drivers extends Registry
{
   // * Config
   public Config $Config;

   // * Data
   /** @var array<string,class-string<Driver>> */
   protected array $map;


   public function __construct (Config $Config)
   {
      parent::__construct('Lock driver');

      // * Config
      $this->Config = $Config;

      // * Data
      $this->map = [
         'database' => Database::class,
         'file' => File::class,
      ];
   }

   /**
    * Register a lock driver class by name.
    *
    * @param string $name Driver name.
    * @param class-string<Driver> $driver Driver class to instantiate.
    */
   public function register (string $name, string $driver): self
   {
      $this->map[$name] = $driver;

      // :
      return $this;
   }

   /**
    * Check whether a driver name (or the configured default) is registered
    * without instantiating it.
    */
   public function check (string $name = ''): bool
   {
      if ($name === '') {
         $name = $this->Config->driver;
      }

      // :
      return isset($this->items[$name]) || isset($this->map[$name]);
   }

   /**
    * Fetch a driver by name (defaults to the configured driver), building it once.
    */
   public function fetch (string $name = ''): Driver
   {
      if ($name === '') {
         $name = $this->Config->driver;
      }

      // ?: Already instantiated
      if (isset($this->items[$name]) === true) {
         return $this->load($name);
      }

      // ? Unknown driver
      if (isset($this->map[$name]) === false) {
         throw new InvalidArgumentException("Lock driver is not registered: {$name}.");
      }

      // @ Lazily instantiate and cache
      $class = $this->map[$name];
      $Driver = new $class($this->Config);
      $this->store($name, $Driver);

      // :
      return $Driver;
   }
}
