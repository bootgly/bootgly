<?php


use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Driver;
use Bootgly\ADI\Database\Operation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Pool;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Config as SQLConfig;
use Bootgly\ADI\Databases\SQL\Events;
use Bootgly\ADI\Databases\SQL\Operation as SQLOperation;


return new Test(
   description: 'Database: replica fallback retries with clean per-attempt SQL state',
   test: function () {
      [$replicaClient, $replicaServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      [$primaryClient, $primaryServer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($replicaClient, false);
      stream_set_blocking($replicaServer, false);
      stream_set_blocking($primaryClient, false);
      stream_set_blocking($primaryServer, false);

      $Database = new SQL([
         'pool' => [
            'min' => 0,
            'max' => 1,
         ],
         'routing' => [
            'sticky' => 0.0,
         ],
         'replicas' => [
            [
               'host' => 'replica-fallback.local',
               'pool' => [
                  'min' => 0,
                  'max' => 1,
               ],
            ],
         ],
      ]);
      $Database->Connection->attach($primaryClient);
      $Database->ReplicaPools[0]->Connection->attach($replicaClient);

      // ! PostgreSQL backend framing (single int `value` column)
      $description = static function (): string {
         $payload = pack('n', 1) . "value\0" . pack('N', 0) . pack('n', 0) . pack('N', 23)
            . pack('n', 4) . pack('N', 0xFFFFFFFF) . pack('n', 0);

         return 'T' . pack('N', strlen($payload) + 4) . $payload;
      };
      $row = static function (string $value): string {
         $payload = pack('n', 1) . pack('N', strlen($value)) . $value;

         return 'D' . pack('N', strlen($payload) + 4) . $payload;
      };
      $error = static function (string $message): string {
         $payload = "SERROR\0C57014\0M{$message}\0\0";

         return 'E' . pack('N', strlen($payload) + 4) . $payload;
      };
      $complete = static function (string $tag): string {
         $payload = "{$tag}\0";

         return 'C' . pack('N', strlen($payload) + 4) . $payload;
      };
      $ready = 'Z' . pack('N', 5) . 'I';

      $SQL = 'SELECT value FROM readings';
      $query = 'Q' . pack('N', strlen($SQL) + 5) . "{$SQL}\0";
      $partial = $description() . $row('1') . $row('2')
         . $error('canceling statement due to statement timeout') . $ready;
      $full = $description() . $row('10') . $row('20') . $row('30') . $row('40')
         . $complete('SELECT 4') . $ready;

      // # Replica attempt — partial rows, then statement_timeout
      $Operation = $Database->query($SQL);

      yield assert(
         assertion: $Operation->Pool === $Database->ReplicaPools[0]
            && $Operation->FallbackPool === $Database->Pool,
         description: 'Safe read is routed to the replica with the primary as fallback'
      );

      $Database->advance($Operation);

      yield assert(
         assertion: fread($replicaServer, 8192) === $query,
         description: 'Replica attempt writes the query through the replica socket'
      );

      fwrite($replicaServer, $partial);
      $Database->advance($Operation);

      yield assert(
         assertion: $Operation->fallback
            && $Operation->Pool === $Database->Pool
            && $Operation->error === null
            && $Operation->finished === false
            && $Operation->rows === []
            && $Operation->columns === []
            && $Operation->types === []
            && $Operation->affected === 0,
         description: 'Fallback retry restarts with clean per-attempt SQL state'
      );

      // # Primary attempt — full result
      $Database->advance($Operation);

      yield assert(
         assertion: fread($primaryServer, 8192) === $query,
         description: 'Fallback attempt re-issues the query through the primary socket'
      );

      fwrite($primaryServer, $full);
      $Database->advance($Operation);

      yield assert(
         assertion: $Operation->finished
            && $Operation->error === null
            && count($Operation->rows) === 4
            && ($Operation->rows[0]['value'] ?? null) === 10
            && ($Operation->rows[3]['value'] ?? null) === 40
            && count($Operation->Result->rows ?? []) === 4,
         description: 'Fallback result contains only the primary attempt rows'
      );

      yield assert(
         assertion: $Operation->status === 'SELECT 4'
            && $Operation->affected === 4
            && $Operation->columns === ['value'],
         description: 'Fallback result keeps coherent status, affected count and columns'
      );

      yield assert(
         assertion: count($Database->ReplicaPools[0]->idle) === 1
            && $Database->ReplicaPools[0]->healthy
            && $Database->ReplicaPools[0]->failures === 0
            && count($Database->Pool->idle) === 1,
         description: 'Server-error fallback releases both connections without quarantine'
      );

      // # Synchronous await() across a mid-wait fallback (readiness delegation)
      // ! Answer on the primary only once the replica attempt fails and fallback
      //   acquires the primary session — writing before acquire() would look like
      //   unsolicited bytes on an idle connection to Pool::acquire()'s probe
      $Awaited = $Database->query($SQL);
      fwrite($replicaServer, $partial);
      $answeredPrimary = false;
      $answerPrimary = static function () use (&$answeredPrimary, $primaryServer, $full): void {
         if ($answeredPrimary === false) {
            $answeredPrimary = true;
            fwrite($primaryServer, $full);
         }
      };
      Emitter::$Instance->listen(Events::Failed, $answerPrimary);
      $caught = null;

      try {
         $Database->await($Awaited);
      }
      catch (RuntimeException $Exception) {
         $caught = $Exception->getMessage();
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $answerPrimary);
      }

      yield assert(
         assertion: $caught === null
            && $Awaited->fallback
            && $Awaited->finished
            && $Awaited->error === null
            && count($Awaited->rows) === 4,
         description: 'await() survives a mid-wait replica fallback without a readiness exception'
      );

      // # The replica's error comes alone, and the end of its answer later: by then the operation
      //   runs on the primary, and what is left of the first attempt belongs to nobody. The failure
      //   is announced before the retry clears it, the end once
      $heard = [];
      $Handler = static function ($Emission) use (&$heard): void {
         $heard[] = $Emission->payload[0]->error;
      };
      Emitter::$Instance->listen(Events::Failed, $Handler);
      Emitter::$Instance->listen(Events::Executed, $Handler);
      try {
         $drain = static function ($socket): string {
            return (string) fread($socket, 8192);
         };
         $drain($replicaServer);
         $drain($primaryServer);
         $Split = $Database->query($SQL);
         $Behind = $Database->query($SQL);
         $Database->advance($Split);
         $Database->advance($Behind);
         fwrite($replicaServer, substr($partial, 0, -strlen($ready)));
         $Database->advance($Split);
         $retried = $Split->fallback && $Split->error === null && $heard === ['canceling statement due to statement timeout'];
         $Database->advance($Split);
         fwrite($replicaServer, "{$ready}{$description()}{$row('7')}{$complete('SELECT 1')}{$ready}");
         $Database->advance($Behind);
         $open = $Split->finished === false;
         fwrite($primaryServer, $full);
         $Database->advance($Split);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
         Emitter::$Instance->forget(Events::Executed, $Handler);
      }
      yield assert(
         assertion: $retried
            && $open
            && count($Split->rows) === 4
            && $Split->error === null
            && ($Behind->rows[0]['value'] ?? null) === 7
            && $Behind->fallback === false
            && $heard === ['canceling statement due to statement timeout', null, null]
            && count($Database->ReplicaPools[0]->idle) === 1
            && count($Database->Pool->idle) === 1,
         description: 'The end of the replica\'s answer never resolves the attempt on the primary: '
            . json_encode([$retried, $open, $Split->rows, $Behind->rows, $heard])
      );

      // # The same error, read by a sibling: its caller takes the failure and leaves. The end of that
      //   answer, read later, runs nothing on the primary
      $drain($replicaServer);
      $drain($primaryServer);
      $Left = $Database->query($SQL);
      $Behind = $Database->query($SQL);
      $Database->advance($Left);
      $Database->advance($Behind);
      fwrite($replicaServer, substr($partial, 0, -strlen($ready)));
      $Database->advance($Behind);
      $failed = $Left->finished && $Left->error === 'canceling statement due to statement timeout';
      fwrite($replicaServer, "{$ready}{$description()}{$row('7')}{$complete('SELECT 1')}{$ready}");
      $Database->advance($Behind);
      $wire = $drain($primaryServer);
      $state = json_encode([$failed, $Left->state->name, $Left->fallback, $Behind->rows, $wire, count($Database->Pool->busy)]);
      yield assert(
         assertion: $failed
            && $Left->state === OperationStates::Failed
            && $Left->fallback === false
            && ($Behind->rows[0]['value'] ?? null) === 7
            && $wire === ''
            && $Database->Pool->busy === []
            && count($Database->ReplicaPools[0]->idle) === 1,
         description: "A read whose caller left with its failure is never run again: {$state}"
      );

      // # An operation parked on the replica that fails the moment it is served has the primary too —
      //   after its failure is announced, whatever another listener or awaiter does before
      $Replica = $Database->ReplicaPools[0];
      foreach (['nobody listens', 'a listener asks first', 'an awaiter throws first', 'it expired while it waited'] as $how) {
         $Begin = new SQLOperation(null, 'BEGIN', timeout: 60.0);
         $Begin->lock = true;
         $Replica->assign($Begin);
         $expired = $how === 'it expired while it waited';
         $Parked = $expired ? $Database->query($SQL) : $Database->query('SELECT $1::text AS value', [new stdClass]);
         $waited = $Parked->state === OperationStates::Pending && $Parked->Pool === $Replica;
         $Database->advance($Begin);
         $drain($replicaServer);
         fwrite($replicaServer, "{$complete('BEGIN')}{$ready}");
         $Database->advance($Begin);
         $Commit = new SQLOperation($Begin->Connection, 'COMMIT', timeout: 60.0);
         $Commit->unlock = true;
         $Replica->assign($Commit);
         $Database->advance($Commit);
         $drain($replicaServer);
         fwrite($replicaServer, "{$complete('COMMIT')}{$ready}");

         $heard = [];
         $Failed = static function ($Emission) use ($Parked, &$heard): void {
            $Attempt = $Emission->payload[0];
            $Attempt->SQL === $Parked->SQL && $heard[] = [$Attempt === $Parked, $Attempt->fallback, $Attempt->retriable, $Attempt->state->name, $Attempt->error];
         };
         $Asking = static function () use ($Replica): void {
            $Replica->withdraw(new SQLOperation(null, 'SELECT 1', timeout: 60.0));
         };
         if ($how !== 'nobody listens') {
            Emitter::$Instance->listen(Events::Failed, $Failed);
            Emitter::$Instance->listen(Events::Executed, $Asking, once: true);
         }
         if ($expired) {
            (new ReflectionProperty(Operation::class, 'deadline'))->setValue($Parked, microtime(true) - 1.0);
         }
         if ($how === 'an awaiter throws first') {
            $Commit->Waker = static fn () => throw new RuntimeException('The awaiter failed.');
         }
         $thrown = null;
         $retried = null;
         try {
            $Database->advance($Commit);
         }
         catch (RuntimeException $Exception) {
            $thrown = $Exception->getMessage();
            $retried = $Parked->fallback;
            $Asking();
         }
         finally {
            Emitter::$Instance->forget(Events::Failed, $Failed);
            Emitter::$Instance->forget(Events::Executed, $Asking);
         }
         $failures = match (true) {
            $expired => [[false, false, true, 'Failed', 'Database operation timed out after 30 seconds.']],
            $how === 'nobody listens' => [],
            default => [[false, false, true, 'Failed', $Parked->error], [true, true, false, 'Failed', $Parked->error]]
         };
         yield assert(
            assertion: $waited
               && $Begin->finished
               && $thrown === ($how === 'an awaiter throws first' ? 'The awaiter failed.' : null)
               && $retried !== false
               && $Parked->fallback
               && $Parked->Pool === $Database->Pool
               && $Parked->finished !== $expired
               && ($expired || is_string($Parked->error))
               && $heard === $failures,
            description: "A parked operation refused as it is served is retried on the primary, though {$how}: "
               . json_encode([$waited, $thrown, $Parked->state->name, $Parked->fallback, $heard])
         );
         // @ The primary answers what expired on the replica
         if ($expired) {
            $Database->advance($Parked);
            $drain($primaryServer);
            fwrite($primaryServer, $full);
            $Database->advance($Parked);
            yield assert(
               assertion: $Parked->error === null && count($Parked->rows) === 4 && count($Database->Pool->idle) === 1,
               description: 'An operation that expired parked on the replica is answered by the primary'
            );
         }
      }

      // # Two reads fail in one read of the replica, and the listener of the first one's failure
      //   suspends: the one being driven already runs on the primary, and the other goes there when its
      //   own caller drives it. The second failure is told later, as it was
      foreach ([$replicaServer, $primaryServer] as $socket) {
         $drain($socket);
      }
      $heard = [];
      $Copy = null;
      $Failed = static function ($Emission) use (&$heard, &$Copy): void {
         $Attempt = $Emission->payload[0];
         $heard[] = [$Attempt->SQL, $Attempt->state->name, $Attempt->fallback, $Attempt->error];
         if (count($heard) === 1) {
            Fiber::suspend();
         }
         $Copy = $Attempt;
      };
      Emitter::$Instance->listen(Events::Failed, $Failed);
      try {
         $One = $Database->query($SQL);
         $Two = $Database->query("{$SQL} AS r");
         $Database->advance($One);
         $Database->advance($Two);
         $drain($replicaServer);
         fwrite($replicaServer, "{$partial}{$partial}");
         $Fiber = new Fiber(static fn () => $Database->advance($One));
         $Fiber->start();
         $meanwhile = [$One->fallback, $One->finished, $Two->fallback, $Two->finished, $Two->error];
         // ! Nobody else runs it: its caller may have left with the failure
         $Database->advance($One);
         $order = $drain($primaryServer) === $query;
         fwrite($primaryServer, $full);
         $Database->advance($One);
         $Database->advance($Two);
         $Database->advance($Two);
         $drain($primaryServer);
         fwrite($primaryServer, $full);
         $Database->advance($Two);
         $Fiber->resume();
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Failed);
      }
      $reason = 'canceling statement due to statement timeout';
      $state = json_encode([$meanwhile, $order, count($One->rows), count($Two->rows), $heard]);
      yield assert(
         assertion: $meanwhile === [true, false, false, true, $reason]
            && $order
            && count($One->rows) === 4
            && count($Two->rows) === 4
            && $heard === [[$SQL, 'Failed', false, $reason], ["{$SQL} AS r", 'Failed', false, $reason]],
         description: "Two reads that failed in one read are each retried for its own caller: {$state}"
      );

      // # What was told is a copy: given back to the pool it takes no session from anyone
      $Copy->cancelled = true;
      $books = static fn (): array => [
         count($Replica->idle), count($Replica->busy), count($Database->Pool->idle), count($Database->Pool->busy)
      ];
      $before = $books();
      $Database->advance($Copy);
      $Database->Pool->withdraw($Copy);
      $Database->Pool->cancel($Copy);
      yield assert(
         assertion: $Copy !== $Two && $Copy->Protocol === null && $Copy->error === $reason && $before === [1, 0, 1, 0] && $books() === $before,
         description: 'A failed attempt given back to the pool changes nothing: ' . json_encode([$before, $books()])
      );

      // # Whichever pool call finds a read of another caller failed leaves it to that caller, who may
      //   have left with the failure already: run again by itself, it would hold a slot of the primary
      //   that nobody gives back. A driver that fails its statement as it is placed counts as driven
      $Double = static function (int $max): array {
         $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         [$client, $server] = $pair !== false ? $pair : throw new RuntimeException('No socket pair.');
         $Database = new SQL(['timeout' => 30.0, 'pool' => ['min' => 0, 'max' => $max]]);
         $Database->Connection->attach($client);
         $Driver = new class ($Database->Config, $Database->Connection) extends Driver {
            public null|Operation $Lost = null;
            public bool $refusing = false;
            /** @var array<int,string> */
            public array $prepared = [];
            /** @var array<int,Operation> */
            private array $Completed = [];

            private function lose (): void
            {
               if ($this->Lost !== null) {
                  $this->Completed[] = $this->Lost->fail('The session was lost.');
                  $this->Lost = null;
               }
            }
            public function prepare (Operation $Operation): Operation
            {
               $this->prepared[] = $Operation->SQL;
               $Operation->state = OperationStates::Reading;

               return $this->refusing ? $Operation->fail('Refused.') : $Operation;
            }
            public function advance (Operation $Operation): Operation
            {
               $this->lose();
               $this->Completed[] = $Operation->fail('The session was lost.');

               return $Operation;
            }
            public function cancel (Operation $Operation): Operation
            {
               $this->lose();

               return $Operation->fail('The session was lost.');
            }
            public function detach (Operation $Operation): void
            {
               $this->lose();
            }
            public function probe (): bool
            {
               $this->lose();

               return false;
            }
            public function drain (): array
            {
               $Completed = $this->Completed;
               $this->Completed = [];

               return $Completed;
            }
         };
         $Database->Connection->bind($Driver);

         return [$Database, $Driver, $server];
      };
      foreach (['advance', 'cancel', 'withdraw', 'assign', 'assign, refused'] as $how) {
         [$Primary, $Standby, $one] = $Double(1);
         [$Secondary, $Reader, $two] = $Double(1);
         $Read = static function (string $SQL) use ($Primary): SQLOperation {
            $Operation = new SQLOperation(null, $SQL, timeout: 30.0);
            $Operation->FallbackPool = $Primary->Pool;

            return $Operation;
         };
         $Pool = $Secondary->Pool;
         $Lost = $Read('lost');
         $Driven = $Read('driven');
         $Told = null;
         $Failed = static function ($Emission) use (&$Told): void {
            $Told ??= $Emission->payload[0];
         };
         Emitter::$Instance->listen(Events::Failed, $Failed);
         try {
            if ($how === 'assign, refused') {
               $Reader->refusing = true;
               $Pool->assign($Driven);
            }
            else {
               $Pool->assign($Lost);
               if ($how === 'assign') {
                  // ! Its caller has not flushed it: the session idles, and is found ended by the look
                  $Pool->release($Lost);
                  $Reader->Lost = $Lost;
                  $Pool->assign($Driven);
               }
               else {
                  $Pool->assign($Driven);
                  $Reader->Lost = $Lost;
                  $Pool->$how($Driven);
               }
            }
         }
         finally {
            Emitter::$Instance->forget(Events::Failed, $Failed);
         }
         // ! Only the driven one runs again, unless its caller gave it up
         $prepared = $how === 'advance' || $how === 'assign, refused' ? ['driven'] : [];
         $right = $prepared === [] || ($Driven->fallback && $Driven->finished === false && $Driven->Pool === $Primary->Pool);
         $left = $how === 'assign, refused' || ($Lost->state === OperationStates::Failed && $Lost->fallback === false);
         $idle = count($Primary->Pool->busy) === count($prepared);
         $state = json_encode([$Standby->prepared, $Lost->state->name, $Lost->fallback, $Driven->state->name, $Driven->error]);
         yield assert(
            assertion: $Standby->prepared === $prepared && $right && $left && $idle && $Told instanceof SQLOperation && $Told->error !== null,
            description: "A read another caller finds failed by {$how}() waits for its own: {$state}"
         );
         // @ Its caller comes back for it
         if ($how !== 'assign, refused') {
            $Pool->advance($Lost);
            yield assert(
               assertion: $Lost->fallback && $Lost->Pool === $Primary->Pool,
               description: "A read found failed by {$how}() runs on the primary once its caller asks: {$Lost->state->name}"
            );
         }
         $Primary->Connection->disconnect();
         $Secondary->Connection->disconnect();
         fclose($one);
         fclose($two);
      }

      // # A replica that answers again is healthy again
      $Replica->penalize();
      $drain($replicaServer);
      $Healthy = $Database->query($SQL);
      $Database->advance($Healthy);
      $drain($replicaServer);
      $penalty = $Replica->failures;
      fwrite($replicaServer, $full);
      $Database->advance($Healthy);
      yield assert(
         assertion: $Healthy->Pool === $Replica && count($Healthy->rows) === 4 && $penalty === 1 && $Replica->failures === 0,
         description: 'A read the replica answers clears its failures: ' . json_encode([$penalty, $Replica->failures])
      );

      // # The read of one caller ends the COMMIT of another: its connection is given back then, for its
      //   own caller may never advance what is finished
      $Begin = new SQLOperation(null, 'BEGIN', timeout: 60.0);
      $Begin->lock = true;
      $Replica->assign($Begin);
      $Database->advance($Begin);
      $drain($replicaServer);
      fwrite($replicaServer, "{$complete('BEGIN')}{$ready}");
      $Database->advance($Begin);
      $Inside = new SQLOperation($Begin->Connection, $SQL, timeout: 60.0);
      $Commit = new SQLOperation($Begin->Connection, 'COMMIT', timeout: 60.0);
      $Commit->unlock = true;
      foreach ([$Inside, $Commit] as $Operation) {
         $Replica->assign($Operation);
         $Database->advance($Operation);
      }
      $drain($replicaServer);
      $reserved = count($Replica->busy);
      fwrite($replicaServer, "{$full}{$complete('COMMIT')}{$ready}");
      $Database->advance($Inside);
      $state = json_encode([$reserved, $Inside->state->name, $Commit->state->name, count($Replica->idle), count($Replica->busy)]);
      yield assert(
         assertion: $reserved === 1 && $Inside->finished && $Commit->error === null && $Commit->finished && count($Replica->idle) === 1,
         description: "A COMMIT another caller's read ends gives its connection back: {$state}"
      );

      // # Whether another pool may still run it, should it fail
      $Read = new SQLOperation(null, 'SELECT 1', timeout: 30.0);
      $retriable = ['no other pool' => $Read->retriable];
      $Read->Pool = $Replica;
      $Read->FallbackPool = $Database->Pool;
      $retriable['the primary left'] = $Read->retriable;
      foreach (['fallback', 'cancelled', 'revoked'] as $flag) {
         $Read->$flag = true;
         $retriable[$flag] = $Read->retriable;
         $Read->$flag = false;
      }
      $Read->Pool = $Database->Pool;
      $retriable['already there'] = $Read->retriable;
      yield assert(
         assertion: array_keys(array_filter($retriable)) === ['the primary left'],
         description: 'Only a read the primary has not run yet, and nobody gave up, is retriable: ' . json_encode($retriable)
      );

      // # refuse() takes a parked operation out of pending, fails it for lack of
      //   capacity, hands it to its fallback pool without waiting there, and
      //   leaves non-pending or finished operations untouched
      $Lock = new SQLOperation(null, 'BEGIN', timeout: 60.0);
      $Lock->lock = true;
      $Replica->assign($Lock);
      $Database->advance($Lock);
      $drain($replicaServer);
      fwrite($replicaServer, "{$complete('BEGIN')}{$ready}");
      $Database->advance($Lock);

      $NoFallback = new SQLOperation(null, 'SELECT 1', timeout: 30.0);
      $Replica->assign($NoFallback);
      $heard = [];
      $Failed = static function ($Emission) use (&$heard): void {
         $Attempt = $Emission->payload[0];
         $heard[] = [$Attempt, $Attempt->retriable, $Attempt->error];
      };
      Emitter::$Instance->listen(Events::Failed, $Failed);
      try {
         // @ Non-pending (locked BEGIN already finished; queued/reading untouched)
         $Reading = new SQLOperation($Lock->Connection, 'SELECT 0', timeout: 30.0);
         $Replica->assign($Reading);
         $Replica->refuse($Reading);
         $Replica->refuse($Lock);
         $untouched = $Reading->state === OperationStates::Queued && $Reading->error === null && $Lock->error === null;
         $Database->advance($Reading);
         $drain($replicaServer);
         fwrite($replicaServer, "{$complete('SELECT 0')}{$ready}");
         $Database->advance($Reading);

         // @ Parked with no fallback: fails locally and leaves pending
         $Replica->refuse($NoFallback);
         $noFb = $NoFallback->state === OperationStates::Failed
            && $NoFallback->error === 'Database pool has no capacity for the operation.'
            && $Replica->pending === []
            && count($heard) === 1
            && $heard[0][0] === $NoFallback
            && $heard[0][1] === false;

         // @ Parked with fallback, called through the primary pool (delegates to
         //   the owning replica pool) while primary has no answer written yet:
         //   retried on primary without blocking, Events::Failed gets a clone
         $heard = [];
         $WithFallback = $Database->query($SQL);
         $parked = $WithFallback->state === OperationStates::Pending && $WithFallback->Pool === $Replica;
         $Database->Pool->refuse($WithFallback);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Failed);
      }
      $fallbackState = $parked
         && $Replica->pending === []
         && $WithFallback->fallback
         && $WithFallback->Pool === $Database->Pool
         && $WithFallback->finished === false
         && $WithFallback->error === null
         && count($heard) === 1
         && $heard[0][0] !== $WithFallback
         && $heard[0][1] === true
         && $heard[0][2] === 'Database pool has no capacity for the operation.';
      // @ Complete on primary and unlock replica
      $Database->advance($WithFallback);
      $drain($primaryServer);
      fwrite($primaryServer, $full);
      $Database->advance($WithFallback);
      $Unlock = new SQLOperation($Lock->Connection, 'ROLLBACK', timeout: 60.0);
      $Unlock->unlock = true;
      $Replica->assign($Unlock);
      $Database->advance($Unlock);
      $drain($replicaServer);
      fwrite($replicaServer, "{$complete('ROLLBACK')}{$ready}");
      $Database->advance($Unlock);

      yield assert(
         assertion: $untouched && $noFb && $fallbackState
            && $WithFallback->finished && $WithFallback->error === null && count($WithFallback->rows) === 4
            && count($Replica->idle) === 1 && count($Database->Pool->idle) === 1,
         description: 'Pool::refuse() fails parked work, delegates fallback without waiting, and ignores non-pending operations: '
            . json_encode([$untouched, $noFb, $fallbackState, $WithFallback->error, count($Replica->idle), count($Database->Pool->idle)])
      );

      // @ One no pool took yet, whose fallback is the pool that refuses it
      $Raw = new SQLOperation(null, 'SELECT 1', timeout: 30.0);
      $Raw->FallbackPool = $Replica;
      $told = [];
      $Failed = static function ($Emission) use (&$told, $Raw, $Replica): void {
         $Attempt = $Emission->payload[0];
         $told[] = [$Attempt === $Raw, $Attempt->Pool === $Replica, $Attempt->retriable];
      };
      Emitter::$Instance->listen(Events::Failed, $Failed);
      try {
         $Replica->refuse($Raw);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Failed);
      }
      $retriable = $Raw->retriable;
      $Replica->advance($Raw);

      yield assert(
         assertion: $Raw->state === OperationStates::Failed && $Raw->fallback === false && $Replica->pending === []
            && $retriable === false && $Raw->error === 'Database pool has no capacity for the operation.'
            && $told === [[true, true, false]],
         description: 'Pool::refuse() never takes the operation itself: ' . json_encode([$Raw->state->name, $Raw->fallback, $retriable, $Raw->error, $told])
      );

      // # retry() unit surface — every per-attempt field resets
      $Retry = new SQLOperation(null, 'SELECT 1 AS value');
      $Retry->statement = 'stale';
      $Retry->portal = 'stale_portal';
      $Retry->prepared = true;
      $Retry->status = 'SELECT 2';
      $Retry->rows = [['value' => 1]];
      $Retry->columns = ['value'];
      $Retry->types = [23];
      $Retry->parameterTypes = [23];
      $Retry->affected = 2;
      $Retry->fail('Replica read failed.');
      // ! fail() clears write — re-stain it to prove retry() clears it on its own
      $Retry->write = "\x01";
      $Retry->retry();

      yield assert(
         assertion: $Retry->statement === '' && $Retry->portal === '' && $Retry->prepared === false
            && $Retry->write === '' && $Retry->status === '' && $Retry->rows === []
            && $Retry->columns === [] && $Retry->types === [] && $Retry->parameterTypes === []
            && $Retry->affected === 0 && $Retry->state === OperationStates::Pending
            && $Retry->finished === false && $Retry->error === null,
         description: 'retry() resets every per-attempt SQL protocol field'
      );

      $Pinned = new Connection(new SQLConfig([]));
      $Retry->retry($Pinned);

      yield assert(
         assertion: $Retry->Connection === $Pinned,
         description: 'retry() forwards the pinned connection to the base operation'
      );

      fclose($replicaServer);
      fclose($primaryServer);
      $Database->ReplicaPools[0]->Connection->disconnect();
      $Database->Connection->disconnect();
   }
);
