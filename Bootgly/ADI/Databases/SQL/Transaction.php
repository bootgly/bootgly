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


use function array_search;
use function array_slice;
use function count;
use function usleep;
use BackedEnum;
use Stringable;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Databases\SQL as SQLDatabase;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Repository;
use Bootgly\ADI\Databases\SQL\Transaction\Events;


/**
 * SQL transaction pinned to one pooled database connection.
 */
class Transaction implements Awaiting, Querying
{
   /**
    * How many statements an abandoned transaction refuses at once while another is
    * in flight (see abandon()): more than a cleanup asks for, and what work that
    * retries without end asks for in milliseconds.
    */
   private const int REFUSALS = 1_000;

   // * Config
   public SQLDatabase $Database;
   // ! Serial surface: one pending operation at a time.
   public protected(set) bool $pipelining = false;

   // * Data
   public private(set) null|Connection $Connection = null;
   public private(set) null|Operation $Operation = null;
   public private(set) int $depth = 0;

   // * Metadata
   // ! The BEGIN this transaction was opened with. A transaction exists only if
   //   that statement actually reached the server and succeeded.
   private null|Operation $Begin = null;
   /** @var array<int,string> */
   private array $savepoints = [];
   private int $saves = 0;
   // ! See abandon().
   private bool $abandoned = false;
   private int $refusals = 0;


   /**
    * Start a database transaction immediately.
    */
   public function __construct (SQLDatabase $Database)
   {
      // * Config
      $this->Database = $Database;

      // * Data
      $this->Operation = $this->create('BEGIN', lock: true);
      $this->depth = 1;

      // * Metadata
      $this->Begin = $this->Operation;
   }

   /**
    * Start a nested transaction as a savepoint.
    */
   public function begin (): Operation
   {
      if ($this->probe() === false) {
         // ? Told by identity: the operation in flight IS the BEGIN this
         //   transaction was opened with — nobody awaited it yet.
         $message = $this->Operation === $this->Begin
            ? 'SQL transaction BEGIN is still in flight: await it before the next operation.'
            : 'SQL transaction operation is still active.';

         return $this->fail('BEGIN', [], $message);
      }

      // @ Events — transaction begin (guarded: zero-alloc when no listeners)
      $Emitter = Emitter::$Instance;
      $Emitter->check(Events::Begin) && $Emitter->emit(Events::Begin, $this);

      if ($this->depth <= 0) {
         $this->Operation = $this->create('BEGIN', lock: true);
         $this->depth = 1;
         $this->Begin = $this->Operation;
         $this->abandoned = false;
         $this->refusals = 0;

         return $this->Operation;
      }

      return $this->save();
   }

   /**
    * Run one SQL statement inside the transaction connection.
    *
    * @param string|Builder|Query $query
    * @param array<int|string,mixed> $parameters
    */
   public function query (string|Builder|Query $query, array $parameters = [], null|object $Scope = null): Operation
   {
      $Normalized = new Normalized($query, $parameters);
      $SQL = $Normalized->SQL;
      $parameters = $Normalized->parameters;

      if ($this->probe() === false) {
         return $this->fail($SQL, $parameters, 'SQL transaction operation is still active.');
      }

      if ($this->verify() === false) {
         return $this->fail($SQL, $parameters, 'SQL transaction is not active.');
      }

      // ? With no replica to route to, nobody asks what the text does.
      if ($this->Database->ReplicaPools !== [] && $Normalized->reading === false) {
         $this->Database->touch($Scope);
      }

      return $this->create($SQL, $parameters);
   }

   /**
    * Start a SQL query builder for one transaction table.
    */
   public function table (BackedEnum|Stringable|Builder|Query $Table, null|BackedEnum|Stringable $Alias = null): Builder
   {
      $Builder = new Builder($this->Database->Dialect);

      return $Builder->table($Table, $Alias);
   }

   /**
    * Create one ORM repository context for this transaction.
    *
    * @param class-string $Entity
    */
   public function map (string $Entity, null|object $Scope = null, null|Awaiting $Awaiting = null): Repository
   {
      return Repository::create(
         $this,
         $this->Database->Dialect,
         $this->Database->Models,
         $Entity,
         $Scope,
         $Awaiting ?? $this
      );
   }

   /**
    * Await one transaction SQL operation through the owning database.
    */
   public function await (Operation $Operation): Operation
   {
      return $this->Database->await($Operation);
   }

   /**
    * Commit the current transaction or release the current savepoint.
    */
   public function commit (): Operation
   {
      // ? Half done: its caller never came back (see abandon()). A dead
      //   transaction still reports inactive, while a live one refuses ahead of
      //   probe() so commit() never advances or sleeps for a statement in flight.
      if ($this->abandoned && $this->depth === 1) {
         if ($this->verify() === false) {
            return $this->fail('COMMIT', [], 'SQL transaction is not active.');
         }

         return $this->fail('COMMIT', [], 'SQL transaction was abandoned: it can only be rolled back.');
      }

      if ($this->probe() === false) {
         return $this->fail('COMMIT', [], 'SQL transaction operation is still active.');
      }

      if ($this->verify() === false) {
         return $this->fail('COMMIT', [], 'SQL transaction is not active.');
      }

      // @ Events — transaction commit (guarded: zero-alloc when no listeners)
      $Emitter = Emitter::$Instance;
      $Emitter->check(Events::Commit) && $Emitter->emit(Events::Commit, $this);

      // ? A listener may have lost the session, and the next caller's transaction
      //   may be on the same Connection by now: this COMMIT would end that one.
      //   Nothing is left to commit: closed, the object can begin again — but
      //   not by an inner level, or its next begin() would open, and commit, a
      //   transaction apart from the outer one.
      if ($this->verify() === false) {
         if ($this->depth <= 1) {
            $this->depth = 0;
            $this->savepoints = [];
            $this->Connection = null;
         }

         return $this->fail('COMMIT', [], 'SQL transaction is not active.');
      }

      if ($this->depth > 1) {
         return $this->release();
      }

      $Operation = $this->create('COMMIT', unlock: true);
      $this->depth = 0;
      $this->savepoints = [];
      $this->Connection = null;

      return $Operation;
   }

   /**
    * Roll back the current transaction or savepoint.
    */
   public function rollback (null|string $name = null): Operation
   {
      $savepointing = $this->depth > 1 || $name !== null;

      // ? Only the top-level teardown may overtake an outstanding statement. A
      //   savepoint rollback is an ordinary statement on the serial surface, but
      //   a transaction that refuses to roll back strands its pool reservation
      //   and leaves the server session open inside the transaction.
      if ($savepointing && $this->probe() === false) {
         return $this->fail('ROLLBACK', [], 'SQL transaction operation is still active.');
      }

      if ($this->verify() === false) {
         return $this->fail('ROLLBACK', [], 'SQL transaction is not active.');
      }

      // @ Events — transaction rollback (guarded: zero-alloc when no listeners)
      $Emitter = Emitter::$Instance;
      $Emitter->check(Events::Rollback) && $Emitter->emit(Events::Rollback, $this);

      if ($savepointing) {
         // ? As in commit(): abort() looks for itself.
         if ($this->verify() === false) {
            return $this->fail('ROLLBACK', [], 'SQL transaction is not active.');
         }

         $index = $this->locate($name);

         // ? Either the stack is empty, or an earlier teardown already destroyed
         //   this name along with everything above its own target.
         if ($index < 0) {
            return $this->fail('ROLLBACK', [], 'SQL transaction savepoint is not available.');
         }

         $target = $this->savepoints[$index];

         // @ ROLLBACK TO destroys every savepoint established after its target
         //   and keeps the target itself, so a named rollback truncates the
         //   stack just above it. Retiring exactly one level left every newer
         //   name in place and the framework then named savepoints the server
         //   had already destroyed. The unnamed form ends the level it names,
         //   which is this API's own contract, so it drops the target too.
         $this->savepoints = array_slice($this->savepoints, 0, $name === null ? $index : $index + 1);
         $this->depth = count($this->savepoints) + 1;

         $savepoint = $this->quote($target);

         return $this->create("ROLLBACK TO SAVEPOINT {$savepoint}");
      }

      // ---
      return $this->abort();
   }

   /**
    * Abort the whole transaction at any depth: discard the outstanding statement
    * and compose the top-level `ROLLBACK`, which ends every savepoint with it
    * and gives the pool reservation back.
    *
    * When the session goes with that statement, the server rolls back by itself:
    * no `ROLLBACK` is sent, the transaction closes, and the operation returned is
    * the refusal of an inactive one.
    *
    * Emits no transaction event — it is the teardown a caller that can no
    * longer wait uses (a deferred response whose Fiber is being destroyed),
    * where a listener cannot suspend.
    */
   public function abort (): Operation
   {
      if ($this->verify() === false) {
         return $this->fail('ROLLBACK', [], 'SQL transaction is not active.');
      }

      $this->discard();

      // ? The session may have gone with that statement, and the pool may already
      //   have opened another caller's on the same Connection: a ROLLBACK sent
      //   there ends that caller's transaction, whose COMMIT then reports success.
      if ($this->verify() === false) {
         $this->depth = 0;
         $this->savepoints = [];
         $this->Connection = null;

         return $this->fail('ROLLBACK', [], 'SQL transaction is not active.');
      }

      $Operation = $this->create('ROLLBACK', unlock: true);
      $this->depth = 0;
      $this->savepoints = [];
      $this->Connection = null;

      return $Operation;
   }

   /**
    * Abandon the transaction to its rollback: the code that ran it was cut in the
    * middle and never comes back — a deferred response whose Fiber is being
    * destroyed. Only its cleanup may still ask for something here.
    *
    * A statement of that cleanup is refused at once while the one left in flight
    * goes on, as any other: sent after it, one that waits for a lock of another
    * request would hold the process that has to release it. Work that retries what
    * is refused would never end, though, since nobody else advances the one in
    * flight meanwhile: past `REFUSALS` of them, each one looks at it and rests for
    * a millisecond, so that work goes on when it ends. `commit()` is refused from
    * here on: only a savepoint is released.
    */
   public function abandon (): void
   {
      $this->abandoned = true;
   }

   /**
    * Create one nested transaction savepoint.
    */
   public function save (null|string $name = null): Operation
   {
      if ($this->probe() === false) {
         return $this->fail('SAVEPOINT', [], 'SQL transaction operation is still active.');
      }

      if ($this->verify() === false) {
         return $this->fail('SAVEPOINT', [], 'SQL transaction is not active.');
      }

      $name ??= "bootgly_{$this->saves}";
      $this->saves++;
      $this->savepoints[] = $name;
      $this->depth++;

      $savepoint = $this->quote($name);

      return $this->create("SAVEPOINT {$savepoint}");
   }

   /**
    * Release the current nested transaction savepoint.
    */
   public function release (null|string $name = null): Operation
   {
      if ($this->probe() === false) {
         return $this->fail('RELEASE SAVEPOINT', [], 'SQL transaction operation is still active.');
      }

      if ($this->verify() === false || $this->depth <= 1) {
         return $this->fail('RELEASE SAVEPOINT', [], 'SQL transaction savepoint is not active.');
      }

      $index = $this->locate($name);

      // ?
      if ($index < 0) {
         return $this->fail('RELEASE SAVEPOINT', [], 'SQL transaction savepoint is not available.');
      }

      $target = $this->savepoints[$index];

      // @ RELEASE destroys its target and everything established after it, so
      //   the stack truncates below it either way.
      $this->savepoints = array_slice($this->savepoints, 0, $index);
      $this->depth = count($this->savepoints) + 1;

      $savepoint = $this->quote($target);

      return $this->create("RELEASE SAVEPOINT {$savepoint}");
   }

   /**
    * Create and assign one SQL operation to the transaction connection.
    *
    * @param array<int|string,mixed> $parameters
    */
   private function create (string $SQL, array $parameters = [], bool $lock = false, bool $unlock = false): Operation
   {
      $this->attach();

      $Operation = new Operation($this->Connection, $SQL, $parameters, $this->Database->Config->timeout);
      $Operation->lock = $lock;
      $Operation->unlock = $unlock;

      $this->Database->Pool->assign($Operation);
      $this->attach($Operation->Connection);
      $this->Operation = $Operation;

      return $Operation;
   }

   /**
    * Attach the transaction to a pool-assigned connection.
    */
   private function attach (null|Connection $Connection = null): null|Connection
   {
      if ($Connection !== null) {
         $this->Connection = $Connection;

         return $this->Connection;
      }

      // ? Recover a late pool assignment only while this transaction is open.
      //   Once depth reaches zero, the connection carried by COMMIT/ROLLBACK is
      //   historical: reusing the object must acquire a new exclusive claim,
      //   not pin BEGIN onto whoever is serving on that connection now.
      if (
         $this->depth > 0
         && $this->Connection === null
         && $this->Operation !== null
         && $this->Operation->Connection !== null
      ) {
         $this->Connection = $this->Operation->Connection;
      }

      return $this->Connection;
   }

   /**
    * Check whether the transaction is ready to accept SQL operations.
    *
    * @phpstan-impure
    */
   private function verify (): bool
   {
      $this->attach();

      // ? A BEGIN that failed opened nothing. `depth` is set the moment the
      //   statement is composed, long before the server sees it, so without
      //   this the transaction reports itself open on a connection that never
      //   started one — and everything the caller runs lands in autocommit and
      //   survives the rollback it asks for, with no error anywhere.
      if ($this->Begin !== null && $this->Begin->state === OperationStates::Failed) {
         return false;
      }

      // ? The session BEGIN ran on must still be the one attached. A dropped
      //   connection loses its driver, and the pool can hand the same object to
      //   another caller with a new one — a statement composed now would run
      //   inside that caller's session, and its teardown would end it.
      $Protocol = $this->Begin?->Protocol;

      if ($Protocol !== null && $this->Connection !== null && $this->Connection->Protocol !== $Protocol) {
         return false;
      }

      return $this->depth > 0 && $this->Connection !== null;
   }

   /**
    * Check whether the previous transaction operation has completed, advancing it
    * for work that retries without end when nobody else will (see abandon()).
    */
   private function probe (): bool
   {
      $Operation = $this->Operation;

      // ?:
      if ($Operation === null || $Operation->finished) {
         return true;
      }

      if ($this->abandoned === false || ++$this->refusals <= self::REFUSALS) {
         return false;
      }

      // @
      $this->Database->advance($Operation);

      if ($Operation->finished) { // @phpstan-ignore if.alwaysFalse (advance() may finish it)
         return true;
      }

      usleep(1_000);

      // :
      return false;
   }

   /**
    * Discard the statement the top-level teardown overtakes.
    */
   private function discard (): void
   {
      $Operation = $this->Operation;

      // ? Nothing outstanding — the teardown is the only statement in flight.
      if ($Operation === null || $Operation->finished) {
         return;
      }

      // @ Withdrawn through its pool, as a caller that stops waiting withdraws
      //   one: the driver reconciles the statement's wire there, and its
      //   failure drops a command the wire never carried — flushed after the
      //   transaction ends, it would run in autocommit on a connection the
      //   pool has by then handed to somebody else. A statement already on
      //   the wire keeps its slot counted until its own deadline when its
      //   session drops (`Pool::withdraw()`): the server still runs it.
      //   Reconciled on the driver alone, that session dropped with its slot
      //   freed, so every overtaken statement let one more session open past
      //   `max` while it ran.
      $this->Database->Pool->withdraw($Operation);

      // ! Detach it from the pool for good. The caller still holds this object —
      //   Repository::save() returns it and Hooks::Saved publishes it — and
      //   awaiting a finished operation still reaches Pool::release(), which
      //   would hand back a connection the pool has since lent to somebody else.
      $Operation->Protocol = null;
      $Operation->Connection = null;
   }

   /**
    * Create one failed SQL operation without touching the pool.
    *
    * @param array<int|string,mixed> $parameters
    */
   private function fail (string $SQL, array $parameters, string $message): Operation
   {
      $Operation = new Operation($this->Connection, $SQL, $parameters, $this->Database->Config->timeout);
      $Operation->fail($message);

      // ! The refused operation never becomes the tracked one: it is already
      //   finished, so adopting it would report the serial surface as free while
      //   the statement that caused the refusal is still in flight — one
      //   rejection would then admit everything after it.

      return $Operation;
   }

   /**
    * Locate one live savepoint on the local stack, most recent first.
    */
   private function locate (null|string $name): int
   {
      // ?: An unnamed target is whatever sits on top of the stack.
      if ($name === null) {
         return count($this->savepoints) - 1;
      }

      // @@ Both engines resolve a duplicated savepoint name to the most recent
      //    one, so this walks backwards: array_search() finds the oldest and
      //    would truncate the stack far below what the server destroyed.
      for ($index = count($this->savepoints) - 1; $index >= 0; $index--) {
         if ($this->savepoints[$index] === $name) {
            return $index;
         }
      }

      // :
      return -1;
   }

   /**
    * Quote one SQL identifier for savepoint statements.
    */
   private function quote (string $name): string
   {
      return $this->Database->Dialect->quote($name);
   }
}
