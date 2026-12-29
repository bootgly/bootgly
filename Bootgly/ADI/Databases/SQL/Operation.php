<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL;


use function microtime;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ADI\Database\Announcements;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Operation as DatabaseOperation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Operation\Result;
use Bootgly\ADI\Databases\SQL\Events;


/**
 * Pending SQL database operation.
 *
 * Debug dumps mask its wire buffer: during authentication it carries the
 * password or a response derived from it — PostgreSQL's MD5 response or
 * SCRAM proof, MySQL's scramble.
 */
class Operation extends DatabaseOperation
{
   use Redactable;


   // * Config
   public string $SQL;

   // * Data
   public string $statement = '';
   public string $portal = '';
   public bool $prepared = false;
   #[Secret]
   public string $write = '';
   public string $status = '';
   /** Machine-readable failure code — PostgreSQL SQLSTATE, MySQL errno or
       SQLite extended result code, as the driver reports it. `null` when the
       failure carries none (framework refusals, transport losses). */
   public private(set) null|string $code = null;
   /** @var array<int,array<string,mixed>> */
   public array $rows = [];
   /** @var array<int,string> */
   public array $columns = [];
   /** @var array<int,int> */
   public array $types = [];
   /** @var array<int,int> */
   public array $parameterTypes = [];
   public int $affected = 0;
   /**
    * When true, `resolve()` and `fail()` clear `parameters` and omit rows from
    * `Events::Executed` / `Events::Slow` / `Events::Failed` payloads and traces
    * so sensitive payloads (such as database-backed sessions) never leak.
    */
   public bool $sensitive = false;

   // * Metadata
   /** Slow-query threshold in seconds; `0.0` disables detection (zero overhead — no `microtime()`). */
   public static float $slow = 0.0;
   protected float $started = 0.0;


   /**
    * Create a pending SQL operation.
    *
    * @param array<int|string,mixed> $parameters
    */
   public function __construct (null|Connection $Connection, string $sql, array $parameters = [], float $timeout = 0.0)
   {
      parent::__construct($Connection, $parameters, $timeout);

      // * Config
      $this->SQL = $sql;

      // ? Slow-query timing — only pay the microtime() syscall when enabled
      if (self::$slow > 0.0) {
         $this->started = microtime(true);
      }
   }

   /**
    * Resolve this operation with a result.
    */
   public function resolve (Result $Result): self
   {
      $this->write = '';
      if ($this->sensitive) {
         $this->parameters = [];
         $this->rows = [];
      }
      parent::resolve($Result);

      // @ Events — query executed / slow query (guarded: zero-alloc when no listeners)
      $Emitter = Emitter::$Instance;
      $executed = $Emitter->check(Events::Executed);
      $slow = false;
      $elapsed = 0.0;
      if (self::$slow > 0.0) {
         $elapsed = microtime(true) - $this->started;
         if ($elapsed >= self::$slow) {
            $slow = $Emitter->check(Events::Slow);
         }
      }

      if ($executed || $slow) {
         if ($this->sensitive) {
            $Public = clone $this;
            $Public->Connection = null;
            $Public->Pool = null;
            $Public->FallbackPool = null;
            $Public->Protocol = null;
            $Public->rows = [];
            $Public->Result = new Result(
               $Result->status,
               [],
               $Result->columns,
               $Result->affected,
               $Result->inserted
            );
         }
         else {
            $Public = $this;
         }

         if ($executed) {
            Announcements::emit(Events::Executed, $Public);
         }
         if ($slow) {
            Announcements::emit(Events::Slow, $Public, $elapsed);
         }
      }

      return $this;
   }

   /**
    * Fail this operation with an error message and an optional driver code.
    */
   public function fail (string $error, null|string $code = null): self
   {
      // ! A re-fail replaces the message (pre-existing contract), so the code
      //   must follow it — a stale code paired with a newer cause would let a
      //   classifier read a lost connection as the earlier driver error.
      $failed = $this->state === OperationStates::Failed;

      $this->write = '';
      $this->code = $code;
      if ($this->sensitive) {
         $this->parameters = [];
         $this->rows = [];
         if ($this->Result !== null) {
            $this->Result->rows = [];
         }
      }

      parent::fail($error);

      // @ Events — operation failed, announced once (guarded: zero-alloc when
      //   no listeners; the Emitter isolates listeners, so teardown paths that
      //   run through fail() cannot be unwound by a broken one)
      if ($failed === false) {
         $Emitter = Emitter::$Instance;
         if ($Emitter->check(Events::Failed)) {
            $Attempt = $this;

            if ($this->sensitive) {
               $Attempt = clone $this;
               $Attempt->Connection = null;
               $Attempt->Pool = null;
               $Attempt->FallbackPool = null;
               $Attempt->Protocol = null;
               $Attempt->Result = null;
            }
            // ? Another pool may run the operation again before this is heard, in
            //   the same pool call or while an earlier listener waits: what is
            //   announced is a copy of the failed attempt, of which no driver knows.
            elseif ($this->retriable && Announcements::$held > 0) {
               $Attempt = clone $this;
               $Attempt->Protocol = null;
            }

            Announcements::emit(Events::Failed, $Attempt);
         }
      }

      return $this;
   }

   /**
    * Retry this operation from a clean pending state.
    */
   public function retry (null|Connection $Connection = null): self
   {
      // ! Per-attempt protocol state — a fallback attempt must restart clean
      $this->statement = '';
      $this->portal = '';
      $this->prepared = false;
      $this->write = '';
      $this->status = '';
      $this->rows = [];
      $this->columns = [];
      $this->types = [];
      $this->parameterTypes = [];
      $this->affected = 0;
      $this->code = null;

      parent::retry($Connection);

      // :
      return $this;
   }
}
