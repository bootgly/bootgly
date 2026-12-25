<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;


use function max;
use function microtime;
use function min;
use function spl_object_id;
use function usleep;

use Bootgly\ABI\Events\Selector;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ADI\Database;
use Bootgly\ADI\Database\Operation;
use Bootgly\ADI\Database\Operation\OperationStates;


/**
 * A database resource that also waits where there is no Fiber to park: a route
 * that awaits without `defer()`, a job that already handed off, a `finally`
 * once the client left, a Fiber the application created.
 *
 * The bridge parks nothing there (see `Response::wait()`), and asking again at once
 * would spin until the answer arrives. The process sleeps on the sockets
 * instead: the synchronous mode, in which the worker answers no other request
 * meanwhile.
 */
trait Blockable
{
   /**
    * Block the worker until one of the unfinished operations may go on, for one
    * second at most: the caller then looks at all of them again.
    *
    * An operation parked for a connection is waited for while another in this
    * group runs on that pool (or opens the connection it is pinned to), or
    * while a slot comes back by itself (`Pool::$vacancy`). Any other waits for
    * a request that cannot go on while this wait holds the worker, so the pool
    * refuses it at once (`Pool::refuse()`), and any fallback pool takes it: the
    * caller then waits for all of them together.
    *
    * @param array<int,Operation> $Operations
    */
   private function block (Database $Database, array $Operations): void
   {
      // !
      /** @var array<int,Operation> $Parked */
      $Parked = [];
      $timed = false;
      $reads = [];
      $writes = [];
      $until = microtime(true) + 1.0;

      // @@
      foreach ($Operations as $Operation) {
         if ($Operation->finished) {
            continue;
         }

         // ! Its own deadline, whatever else it waits for: the readiness it shares
         //   with the others of its connection has that of the last one looked at
         if ($Operation->deadline > 0.0) {
            $until = min($until, $Operation->deadline);
         }

         $Readiness = $Operation->Readiness;

         if ($Readiness !== null) {
            if ($Readiness->flag === Scheduler::SCHEDULE_READ) {
               $reads[] = $Readiness->socket;
            }
            // ? Behind the half-written request of an operation nobody advances
            //   meanwhile: the socket has room, none of it for this one, and
            //   would end every sleep at once
            else if (($Writer = $Operation->Protocol?->Writer) !== null && $Writer !== $Operation) {
               $until = min($until, microtime(true) + 0.001);
               $timed = true;
            }
            else {
               $writes[] = $Readiness->socket;
            }

            if ($Readiness->deadline > 0.0) {
               $until = min($until, $Readiness->deadline);
            }

            continue;
         }

         // ?: Handed a connection just now: the next look arms its readiness
         if ($Operation->state !== OperationStates::Pending) {
            return;
         }

         // ? A pinned one waits for its own connection, never for a slot
         if ($Operation->Connection !== null) {
            $Parked[spl_object_id($Operation)] = $Operation;

            continue;
         }

         $vacancy = ($Operation->Pool ?? $Database->Pool)->vacancy;

         if ($vacancy > 0.0 && ($Operation->deadline <= 0.0 || $vacancy < $Operation->deadline)) {
            $until = min($until, $vacancy);
            $timed = true;

            continue;
         }

         $Parked[spl_object_id($Operation)] = $Operation;
      }

      // ? A parked operation with no active one of this group on its pool (or on
      //   the connection it is pinned to), and no slot returning by time, has
      //   nothing to wait for: it is refused, so any fallback pool takes it
      $changed = false;

      // @@
      foreach ($Parked as $Operation) {
         $Pool = $Operation->Pool ?? $Database->Pool;

         // ? A slot may have come back, or its deadline passed, since the caller
         //   looked at it
         $Pool->advance($Operation);

         if ($Operation->state === OperationStates::Pending && ($Operation->Pool ?? $Database->Pool) === $Pool) {
            // ! Asked for each one, and only now: the listeners that an advance or a
            //   refusal runs may give the pool to another operation of the group
            if ($this->expect($Database, $Operation, $Operations)) {
               continue;
            }

            $vacancy = $Operation->Connection === null ? $Pool->vacancy : 0.0;

            if ($vacancy <= 0.0 || ($Operation->deadline > 0.0 && $vacancy >= $Operation->deadline)) {
               $Pool->refuse($Operation);
            }
         }

         $changed = true;
      }

      // ? The caller looks at all of them again
      if ($changed) {
         return;
      }

      $sockets = $reads !== [] || $writes !== [];

      // ? Nothing to wait for
      if ($sockets === false && $timed === false) {
         return;
      }

      // !
      $remaining = max(0, (int) (($until - microtime(true)) * 1_000_000));

      // ? Only time to wait for
      if ($sockets === false) {
         usleep($remaining);

         return;
      }

      // @
      $interrupted = false;
      $selected = Selector::poll(
         $reads,
         $writes,
         $remaining >= 1_000_000 ? 1 : 0,
         $remaining >= 1_000_000 ? 0 : $remaining,
         $interrupted
      );

      // ? The system cannot wait on that socket (a descriptor past the limit of
      //   select(), before PHP 8.6): looked at again shortly
      if ($selected === false && $interrupted === false) { // @phpstan-ignore identical.alwaysTrue (by reference)
         usleep(1_000);
      }
   }

   /**
    * Tell whether another operation of the group, with a connection now, will
    * leave a parked one what it waits for: the connection it is pinned to, or a
    * slot of its pool.
    *
    * @param array<int,Operation> $Operations
    */
   private function expect (Database $Database, Operation $Parked, array $Operations): bool
   {
      $Pool = $Parked->Pool ?? $Database->Pool;

      // @@
      foreach ($Operations as $Operation) {
         // ? Ended, or parked too (`$Parked` itself included)
         if (
            $Operation->finished
            || ($Operation->Readiness === null && $Operation->state === OperationStates::Pending)
         ) {
            continue;
         }

         if (
            $Parked->Connection !== null
               ? $Operation->Connection === $Parked->Connection
               : ($Operation->Pool ?? $Database->Pool) === $Pool
         ) {
            return true;
         }
      }

      return false;
   }
}
