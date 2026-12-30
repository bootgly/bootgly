<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


use function array_key_exists;
use Closure;
use InvalidArgumentException;

use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;


/**
 * Stateful in-memory registry backing `grpc.health.v1.Health` (`Check` and
 * `Watch`).
 *
 * Tracks per-service `Statuses` (with `''` denoting overall server health) and
 * notifies active watchers on status transitions and removals.
 */
final class Health
{
   // * Data
   /**
    * Registered service health statuses keyed by service name (`''` = overall).
    *
    * @var array<string,Statuses>
    */
   private array $statuses = [];

   // * Metadata
   /**
    * Active watcher callbacks grouped by service name and subscriber id.
    *
    * @var array<string,array<int,Closure>>
    */
   private array $Subscribers = [];
   /**
    * Reverse index mapping subscriber id to its watched service name for O(1)
    * unsubscription.
    *
    * @var array<int,string>
    */
   private array $index = [];
   /** Monotonic subscriber id generator. */
   private int $nextId = 0;


   /**
    * @param null|Statuses $Overall Initial overall server health status (`''`),
    *        or `null` to start with an empty registry.
    *
    * @throws InvalidArgumentException When `$Overall` is `Statuses::ServiceUnknown`.
    */
   public function __construct (null|Statuses $Overall = Statuses::Serving)
   {
      if ($Overall === Statuses::ServiceUnknown) {
         throw new InvalidArgumentException('Statuses::ServiceUnknown is reserved for absent services and cannot be set explicitly.');
      }

      // * Data
      if ($Overall !== null) {
         $this->statuses[''] = $Overall;
      }
   }

   /**
    * Set the serving status for a service and notify watchers when the status
    * changes.
    *
    * @param string $service Service name (`''` for overall server health).
    * @param Statuses $Status New serving status (cannot be `Statuses::ServiceUnknown`).
    *
    * @return static
    *
    * @throws InvalidArgumentException When `$Status` is `Statuses::ServiceUnknown`.
    */
   public function set (string $service, Statuses $Status): static
   {
      if ($Status === Statuses::ServiceUnknown) {
         throw new InvalidArgumentException('Statuses::ServiceUnknown is reserved for absent services and cannot be set explicitly.');
      }

      $previous = $this->statuses[$service] ?? null;
      $this->statuses[$service] = $Status;

      // ? Only broadcast when the status actually changed
      if ($previous === $Status || isSet($this->Subscribers[$service]) === false) {
         return $this;
      }

      // @ Notify snapshot of active listeners, skipping any unsubscribed mid-broadcast
      $Listeners = $this->Subscribers[$service];
      foreach ($Listeners as $id => $Listener) {
         if (isSet($this->Subscribers[$service][$id]) === false) {
            continue;
         }

         $Listener($Status);
      }

      // :
      return $this;
   }

   /**
    * Remove a service's registered health status and notify its watchers with
    * `Statuses::ServiceUnknown`.
    *
    * @param string $service Service name (`''` for overall server health).
    *
    * @return static
    */
   public function clear (string $service): static
   {
      // ? Absent service produces no transition
      if (array_key_exists($service, $this->statuses) === false) {
         return $this;
      }

      $previous = $this->statuses[$service];
      unset($this->statuses[$service]);

      if ($previous === Statuses::ServiceUnknown || isSet($this->Subscribers[$service]) === false) {
         return $this;
      }

      // @ Notify watchers that the service is no longer registered
      $Listeners = $this->Subscribers[$service];
      foreach ($Listeners as $id => $Listener) {
         if (isSet($this->Subscribers[$service][$id]) === false) {
            continue;
         }

         $Listener(Statuses::ServiceUnknown);
      }

      // :
      return $this;
   }

   /**
    * Query the current serving status of a service.
    *
    * @param string $service Service name (`''` for overall server health).
    *
    * @return null|Statuses Current status, or `null` when not registered.
    */
   public function query (string $service): null|Statuses
   {
      // :
      return $this->statuses[$service] ?? null;
   }

   /**
    * Subscribe to future status transitions for a service.
    *
    * @param string $service Service name (`''` for overall server health).
    * @param Closure(Statuses): void $Listener Callback invoked on transitions.
    *
    * @return int Unique subscriber id to pass to `unsubscribe()`.
    */
   public function subscribe (string $service, Closure $Listener): int
   {
      $id = ++$this->nextId;
      $this->Subscribers[$service][$id] = $Listener;
      $this->index[$id] = $service;

      // :
      return $id;
   }

   /**
    * Remove a previously registered watcher by subscriber id.
    *
    * @param int $id Subscriber id returned by `subscribe()`.
    *
    * @return void
    */
   public function unsubscribe (int $id): void
   {
      // ? Unknown or already removed id
      if (isSet($this->index[$id]) === false) {
         return;
      }

      $service = $this->index[$id];
      unset($this->index[$id], $this->Subscribers[$service][$id]);

      if ($this->Subscribers[$service] === []) {
         unset($this->Subscribers[$service]);
      }
   }

   /**
    * Return a value snapshot of all registered service statuses.
    *
    * @return array<string,Statuses>
    */
   public function snapshot (): array
   {
      // :
      return $this->statuses;
   }
}
