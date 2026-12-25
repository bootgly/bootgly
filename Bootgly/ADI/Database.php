<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI;


use SensitiveParameter;
use Throwable;

use Bootgly\ADI\Database\Config;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Drivers;
use Bootgly\ADI\Database\Operation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Pool;
use Bootgly\ADI\Database\Pools;


/**
 * Abstract ADI database transport core.
 *
 * Paradigm facades under Databases/* add concrete access verbs such as SQL
 * query(), KV get()/set() or Document find()/insert(). The singular Database
 * class only wires shared config, connection and pool composition.
 */
abstract class Database
{
   // * Config
   public Config $Config;
   /** @var class-string<Drivers> */
   public string $drivers;

   // * Data
   public Connection $Connection;
   public Pool $Pool;
   public Pools $Pools;

   // * Metadata
   // ...


   /**
    * Create a database transport core from ADI-native config data.
    *
    * @param array<string,mixed>|Config $config
    * @param class-string<Drivers> $drivers
    */
   public function __construct (#[SensitiveParameter] array|Config $config = [], string $drivers = Drivers::class)
   {
      // * Config
      $this->Config = $config instanceof Config
         ? $config
         : new Config($config);
      $this->drivers = $drivers;

      // * Data
      $this->Connection = new Connection($this->Config);
      $this->Pools = new Pools($this->Config, $this->Connection, $drivers);
      $this->Pool = $this->Pools->fetch($this->Config->driver);
   }

   /**
    * Withdraw operations locally because their caller stopped waiting for them —
    * nothing is sent to the server (see `Pool::withdraw()`).
    *
    * Parked operations go first, then the ones that are not reading yet, then
    * the pipelined readers: a slot freed early would promote a parked operation
    * onto the wire for a caller that already left. Writers leave before
    * readers so a reader reconciled on a reserved connection — where the pool
    * still requires a reader to keep the session — never counts a writer that
    * is about to leave as the one that will drain its answer. Every operation
    * is attempted; the first failure is rethrown once all of them ran.
    */
   public function withdraw (Operation ...$Operations): void
   {
      // !
      $Ordered = [[], [], []];

      foreach ($Operations as $Operation) {
         $Ordered[match ($Operation->state) {
            OperationStates::Pending => 0,
            OperationStates::Reading => 2,
            default => 1
         }][] = $Operation;
      }

      // @@
      $Failure = null;

      foreach ($Ordered as $Group) {
         foreach ($Group as $Operation) {
            try {
               ($Operation->Pool ?? $this->Pool)->withdraw($Operation);
            }
            catch (Throwable $Throwable) {
               $Failure ??= $Throwable;
            }
         }
      }

      if ($Failure !== null) {
         throw $Failure;
      }
   }

   /**
    * Block the worker until one of the unfinished operations may go on, for one
    * second at most: the caller then looks at all of them again.
    *
    * Used by synchronous waits outside a deferred Fiber (`Pool::block()`):
    * sleeps on the active sockets instead of spinning, waits for slots returning
    * by time (`Pool::$vacancy`), and refuses parked operations that have no
    * active sibling in this group to free their pool or pinned connection.
    *
    * @param array<int,Operation> $Operations
    */
   public function block (array $Operations): void
   {
      $this->Pool->block($Operations);
   }
}
