<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\WaitOutsideDefer;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_fill;
use function array_map;
use function assert;
use function count;
use function fclose;
use function fopen;
use function function_exists;
use function getrusage;
use function hrtime;
use function is_resource;
use function json_encode;
use function max;
use function microtime;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function usleep;
use Fiber;

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Operation as DatabaseOperation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Pool;
use Bootgly\ADI\Databases\KV as KVDatabase;
use Bootgly\ADI\Databases\KV\Operation as KVOperation;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Operation as SQLOperation;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\KV;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Backend;


/** How long the peer takes to answer each request, in seconds. */
const DELAY = 0.15;

/**
 * Counts how many times the resource looks at an operation: a wait that
 * sleeps looks a few times, one that spins thousands.
 */
final class CountingSQL extends SQL
{
   public int $advances = 0;


   public function advance (DatabaseOperation $Operation): SQLOperation
   {
      $this->advances++;
      /** @var SQLOperation $Operation */
      return parent::advance($Operation);
   }
}

final class CountingKV extends KVDatabase
{
   public int $advances = 0;


   public function advance (DatabaseOperation $Operation): KVOperation
   {
      $this->advances++;
      /** @var KVOperation $Operation */
      return parent::advance($Operation);
   }
}

return new Test(
   description: 'Resources: a Database or KV wait outside defer() sleeps until the answer instead of spinning, waits for a slot that comes back by time and is refused when nothing can serve it',
   skip: function_exists('pcntl_fork') === false,
   test: function () {
      $Backends = [];

      /**
       * @param array<string,int> $pool
       *
       * @return array<string,mixed>
       */
      $configure = static fn (string $driver, int $port, array $pool): array => [
         'driver' => $driver,
         'host' => '127.0.0.1',
         'port' => $port,
         'timeout' => 10.0,
         'secure' => ['mode' => 'disable'],
         'pool' => $pool,
      ];

      // ! More than the socket buffers take from a writer whose peer reads nothing
      $fat = str_repeat('x', 6_000_000);

      try {
         // ! One by one: the first is stopped should the second not start
         $Backends[] = new Backend('pgsql', DELAY);
         $Backends[] = new Backend('redis', DELAY);
         $port = $Backends[0]->port;

         // # (a) A route that awaits with no defer(), three times
         $SQL = new CountingSQL($configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Response = new Response;
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $errors = [];
         $elapsed = hrtime(true);

         for ($i = 0; $i < 3; $i++) {
            $errors[] = $Resource->query("SELECT {$i}")->error;
         }

         $elapsed = (hrtime(true) - $elapsed) / 1e9;

         yield assert(
            assertion: $errors === [null, null, null] && $elapsed >= 3 * DELAY,
            description: 'A direct await still gets its answers: ' . json_encode([$errors, $elapsed])
         );
         yield assert(
            assertion: $SQL->advances < 60,
            description: "A direct await sleeps between looks: {$SQL->advances} looks at 3 operations"
         );
         yield assert(
            assertion: count($SQL->Pool->idle) === 1 && $SQL->Pool->busy === [] && $SQL->Pool->pending === [],
            description: 'A direct await leaves its connection idle'
         );

         // # (b) A group on fewer connections than members
         $SQL = new CountingSQL($configure('pgsql', $port, ['min' => 0, 'max' => 2]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Operations = $Resource->drain(array_map(
            static fn (int $i): SQLOperation => $SQL->query("SELECT {$i}"),
            [1, 2, 3, 4, 5]
         ));
         $errors = array_map(static fn (SQLOperation $Operation): null|string => $Operation->error, $Operations);

         yield assert(
            assertion: $errors === [null, null, null, null, null],
            description: 'A direct drain() serves the whole group: ' . json_encode($errors)
         );
         yield assert(
            assertion: $SQL->advances < 200,
            description: "A direct drain() sleeps between looks: {$SQL->advances} looks at 5 operations"
         );

         // # (c) In a Fiber `defer()` did not create
         $SQL = new CountingSQL($configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Fiber = new Fiber(static fn (): null|string => $Resource->query('SELECT 1')->error);
         $Fiber->start();

         yield assert(
            assertion: $Fiber->isTerminated() && $Fiber->getReturn() === null && $SQL->advances < 30,
            description: "A foreign Fiber is answered too, never parked nor spinning: {$SQL->advances} looks"
         );

         // # (d) The only connection is reserved by a transaction nobody can
         //   end while this wait holds the worker
         $Begin = $SQL->begin()->Operation;
         assert($Begin instanceof SQLOperation);
         $SQL->await($Begin);
         $SQL->advances = 0;
         $elapsed = hrtime(true);
         $Refused = $Resource->query('SELECT 1');
         $elapsed = (hrtime(true) - $elapsed) / 1e9;

         yield assert(
            assertion: $Refused->error === 'Database pool has no capacity for the operation.'
               && $elapsed < 0.5
               && $SQL->advances < 10
               && $SQL->Pool->pending === [],
            description: 'With no connection to come, a direct await is refused at once: '
               . json_encode([$Refused->error, $elapsed, $SQL->advances])
         );

         // # (e) A slot held for a withdrawn statement comes back at its
         //   deadline: worth the wait, and the wait sleeps
         $SQL = new CountingSQL($configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Transaction = $SQL->begin();
         assert($Transaction->Operation instanceof SQLOperation);
         $SQL->await($Transaction->Operation);
         $SQL->Config->timeout = 0.8;
         $Withdrawn = $SQL->advance($Transaction->query('SELECT 1'));
         $SQL->withdraw($Withdrawn);
         $held = [$SQL->Pool->created, $SQL->Pool->vacancy > 0.0];
         // ! One that ends before the slot is back has nothing to wait for
         $SQL->Config->timeout = 0.1;
         $Refused = $Resource->query('SELECT 1');
         $SQL->Config->timeout = 10.0;
         $SQL->advances = 0;
         $elapsed = hrtime(true);
         $Served = $Resource->query('SELECT 1');
         $elapsed = (hrtime(true) - $elapsed) / 1e9;

         yield assert(
            assertion: $held === [0, true] && $Served->error === null && $elapsed > 0.3 && $SQL->advances < 30,
            description: 'A slot that comes back by time is waited for, asleep: '
               . json_encode([$held, $Served->error, $elapsed, $SQL->advances])
         );
         yield assert(
            assertion: $Refused->error === 'Database pool has no capacity for the operation.',
            description: 'One that comes back past the deadline of the operation is not: ' . json_encode($Refused->error)
         );
         yield assert(
            assertion: $SQL->Pool->vacancy === 0.0,
            description: 'No slot is held any more'
         );

         // # (e1) Pinned to a session another request is still opening, an
         //   operation waits for that session, never for the slot
         $SQL = new CountingSQL($configure('pgsql', $port, ['min' => 0, 'max' => 2]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Transaction = $SQL->begin();
         assert($Transaction->Operation instanceof SQLOperation);
         $SQL->await($Transaction->Operation);
         $SQL->withdraw($SQL->advance($Transaction->query('SELECT 1')));
         $Backends[0]->pause();
         $Opening = $SQL->advance($SQL->query('SELECT 1'));
         $Pinned = new SQLOperation($Opening->Connection, 'SELECT 2', [], 10.0);
         $SQL->Pool->assign($Pinned);
         $held = [$Pinned->state === OperationStates::Pending, $Pinned->Connection !== null, $SQL->Pool->vacancy > 0.0];
         $SQL->advances = 0;
         $Resource->await($Pinned);
         $Backends[0]->resume();

         yield assert(
            assertion: $held === [true, true, true]
               && $Pinned->error === 'Database pool has no capacity for the operation.'
               && $SQL->advances < 5,
            description: 'An operation pinned to a session nobody opens meanwhile is refused at once: '
               . json_encode([$held, $Pinned->error, $SQL->advances])
         );

         // # (f) Another request left its statement half written on the only
         //   connection: the wait goes on past its deadline, without spinning
         $SQL = new CountingSQL($configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Resource->query('SELECT 1');
         $Backends[0]->pause();
         $SQL->Config->timeout = 0.7;
         $Holder = $SQL->advance($SQL->query("SELECT '{$fat}'"));
         $SQL->Config->timeout = 10.0;
         $held = $Holder->write !== '';
         $Backends[0]->resume();
         $SQL->advances = 0;
         $Served = $Resource->query('SELECT 1');

         yield assert(
            assertion: $held && $Served->error === null && $SQL->advances < 1500,
            description: 'Behind a half-written statement a direct await sleeps too: '
               . json_encode([$held, $Served->error, $SQL->advances])
         );

         // # (g) KV
         $KVDatabase = new CountingKV($configure('redis', $Backends[1]->port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new KV($KVDatabase), 'KV');
         $reply = $Resource->fetch('PING');
         $Commands = $Resource->drain([$Resource->command('PING'), $Resource->command('PING')]);
         $replies = array_map(static fn (KVOperation $Operation): mixed => $Operation->response, $Commands);

         yield assert(
            assertion: $reply === 'PONG' && $replies === ['PONG', 'PONG'],
            description: 'KV: a direct fetch() and drain() get their replies: ' . json_encode([$reply, $replies])
         );
         yield assert(
            assertion: $KVDatabase->advances < 60,
            description: "KV: a direct wait sleeps between looks: {$KVDatabase->advances} looks at 3 commands"
         );

         // ! The half-written command goes past its deadline first; whoever
         //   waits behind it then writes the rest, whose reply is not its own
         $KVDatabase = new CountingKV($configure('redis', $Backends[1]->port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new KV($KVDatabase), 'KV');
         $Resource->fetch('PING');
         $Backends[1]->pause();
         $KVDatabase->Config->timeout = 0.7;
         $Holder = $KVDatabase->advance($KVDatabase->command('ECHO', [$fat]));
         $KVDatabase->Config->timeout = 10.0;
         $held = $Holder->write !== '';
         $Backends[1]->resume();
         $KVDatabase->advances = 0;
         $Late = $Resource->await($Resource->command('PING'));

         yield assert(
            assertion: $held && $Late->response === 'PONG' && $KVDatabase->advances < 1500,
            description: 'KV: behind a half-written command a direct wait sleeps, and is served: '
               . json_encode([$held, $Late->error, $Late->response, $KVDatabase->advances])
         );
         yield assert(
            assertion: $Holder->error === 'Database operation timed out after 0.7 seconds.'
               && $Holder->revoked
               && count($KVDatabase->Pool->idle) === 1
               && $KVDatabase->Pool->busy === [],
            description: 'KV: the command nobody advanced times out, and its session is lent again: '
               . json_encode([$Holder->error, $Holder->revoked, count($KVDatabase->Pool->idle)])
         );

         // # (h) The facade's own wait, behind one too
         foreach (['pgsql', 'redis'] as $id => $driver) {
            $settings = $configure($driver, $Backends[$id]->port, ['min' => 0, 'max' => 1]);
            $Facade = $driver === 'redis' ? new KVDatabase($settings) : new SQL($settings);
            $ask = static fn (string $payload = ''): DatabaseOperation => match (true) {
               $Facade instanceof SQL => $Facade->query("SELECT '{$payload}'"),
               $payload === '' => $Facade->command('PING'),
               default => $Facade->command('ECHO', [$payload])
            };
            $Facade->await($ask());
            $Backends[$id]->pause();
            $Facade->Config->timeout = 0.7;
            $Holder = $Facade->advance($ask($fat));
            $Facade->Config->timeout = 10.0;
            $held = $Holder->write !== '';
            $Backends[$id]->resume();
            $elapsed = hrtime(true);
            $usage = getrusage();
            $Late = $Facade->await($ask());
            $spent = getrusage();
            $elapsed = (hrtime(true) - $elapsed) / 1e9;
            $CPU = $spent['ru_utime.tv_sec'] + $spent['ru_stime.tv_sec'] - $usage['ru_utime.tv_sec'] - $usage['ru_stime.tv_sec']
               + ($spent['ru_utime.tv_usec'] + $spent['ru_stime.tv_usec'] - $usage['ru_utime.tv_usec'] - $usage['ru_stime.tv_usec']) / 1e6;

            yield assert(
               assertion: $held && $Late->error === null && $elapsed > 0.4 && $CPU < $elapsed / 2,
               description: "{$driver}: the facade's wait behind a half-written request sleeps: "
                  . json_encode([$held, $Late->error, $elapsed, $CPU])
            );
         }

         // # (i) A timeout under a second is kept, before a peer that says nothing
         $Backends[0]->pause();
         $SQL = new SQL(['timeout' => 0.2] + $configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $elapsed = hrtime(true);
         $Silent = $Resource->query('SELECT 1');
         $elapsed = (hrtime(true) - $elapsed) / 1e9;
         $Backends[0]->resume();

         yield assert(
            assertion: $Silent->error === 'Database operation timed out after 0.2 seconds.' && $elapsed < 0.8,
            description: 'A direct await ends at the deadline of its operation: ' . json_encode([$Silent->error, $elapsed])
         );

         // # (j) Two operations on one connection, which share what they wait
         //   for: each ends at its own deadline
         $SQL = new SQL($configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Resource->query('SELECT 1');
         $Backends[0]->pause();
         $SQL->Config->timeout = 0.2;
         $First = $SQL->query('SELECT 1');
         $SQL->Config->timeout = 0.8;
         $Second = $SQL->query('SELECT 2');
         $ended = 0.0;
         $First->Waker = static function () use (&$ended): void {
            $ended = microtime(true);
         };
         $Resource->drain([$First, $Second]);
         $Backends[0]->resume();

         yield assert(
            assertion: $First->error === 'Database operation timed out after 0.2 seconds.'
               && $Second->finished
               && $ended > 0.0 && $ended < $Second->deadline,
            description: 'An operation of a group ends at its own deadline, not at that of the last one: '
               . json_encode([$First->error, $ended - $First->deadline, $Second->error])
         );

         // # (k) A socket the system cannot wait on is looked at now and then,
         //   once all ended there is nothing to wait for, a Readiness deadline
         //   earlier than the operation's wakes the wait, and an operation
         //   handed a connection just now returns at once so its readiness arms
         $Unfit = new SQLOperation(null, 'SELECT 1', [], 10.0);
         $Unfit->await(Readiness::read(fopen('php://memory', 'r+')));
         $elapsed = hrtime(true);

         for ($i = 0; $i < 10; $i++) {
            $SQL->block([$First, $Unfit]);
         }

         $elapsed = (hrtime(true) - $elapsed) / 1e9;
         $SQL->block([$First, $Second]);

         yield assert(
            assertion: $elapsed >= 0.01 && $Unfit->finished === false,
            description: 'A socket nothing can wait on does not make the wait spin: ' . json_encode([$elapsed])
         );

         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         assert($Pair !== false);
         [$client, $peer] = $Pair;
         stream_set_blocking($client, false);
         stream_set_blocking($peer, false);

         $Earlier = new SQLOperation(null, 'SELECT 1', [], 10.0);
         $Earlier->await(Readiness::read($client, microtime(true) + 0.08));
         $wake = hrtime(true);
         $SQL->block([$Earlier]);
         $wake = (hrtime(true) - $wake) / 1e9;

         yield assert(
            assertion: $wake < 0.5,
            description: 'A Readiness deadline earlier than the operation\'s bounds the sleep: ' . json_encode([$wake])
         );

         $Waiting = new SQLOperation(null, 'SELECT 1', [], 10.0);
         $Waiting->await(Readiness::read($client, microtime(true) + 0.4));
         $Handed = new SQLOperation(null, 'SELECT 2', [], 10.0);
         $Handed->state = OperationStates::Queued;
         $immediate = hrtime(true);
         $SQL->block([$Waiting, $Handed]);
         $immediate = (hrtime(true) - $immediate) / 1e9;
         fclose($client);
         fclose($peer);

         yield assert(
            assertion: $immediate < 0.2 && $Handed->finished === false && $Handed->error === null,
            description: 'An operation handed a connection just now returns at once without sleeping: '
               . json_encode([$immediate, $Handed->finished, $Handed->error])
         );

         // # (l) Full replica falling back to a quarantined primary: block()
         //   waits asleep for the primary's vacancy (and refuses when that
         //   vacancy comes past the operation's deadline)
         $SQL = new CountingSQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Primary = $SQL->Pool;
         $Replica = $SQL->ReplicaPools[0];
         $Lock = new SQLOperation(null, 'BEGIN', [], 10.0);
         $Lock->lock = true;
         $Replica->assign($Lock);
         $Replica->wait($Lock);

         $SQL->Config->timeout = 0.6;
         $Primary->Config->timeout = 0.6;
         $Transaction = $SQL->begin();
         assert($Transaction->Operation instanceof SQLOperation);
         $SQL->await($Transaction->Operation);
         $SQL->withdraw($SQL->advance($Transaction->query('SELECT 1')));
         $Primary->Config->timeout = 10.0;
         $SQL->Config->timeout = 10.0;

         $Resource = $Response->mount(new Database($SQL), 'Database');
         $held = [$Primary->vacancy > 0.0, $Replica->vacancy === 0.0];

         $Replica->Config->timeout = 0.1;
         $TooShort = $Resource->query('SELECT 1');
         $Replica->Config->timeout = 10.0;

         $SQL->advances = 0;
         $elapsed = hrtime(true);
         $Served = $Resource->query('SELECT 1');
         $elapsed = (hrtime(true) - $elapsed) / 1e9;

         yield assert(
            assertion: $held === [true, true]
               && $TooShort->fallback
               && $TooShort->error === 'Database pool has no capacity for the operation.'
               && $Served->fallback
               && $Served->error === null
               && $elapsed > 0.3
               && $SQL->advances < 40,
            description: 'A fallback read waits asleep for a quarantined primary slot, unless past its deadline: '
               . json_encode([$held, $TooShort->fallback, $TooShort->error, $Served->fallback, $Served->error, $elapsed, $SQL->advances])
         );

         $Unlock = new SQLOperation($Lock->Connection, 'ROLLBACK', [], 10.0);
         $Unlock->unlock = true;
         $Replica->assign($Unlock);
         $Replica->wait($Unlock);

         // # (m) drain() with a full replica and a two-slot primary:
         //   - a slow fallback read runs alongside a fast one and never holds
         //     back a non-fallback sibling's refusal
         //   - a parked replica read does not wait behind an unrelated primary
         //     socket
         $SQL = new SQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 2]));
         $Replica = $SQL->ReplicaPools[0];
         $Lock = new SQLOperation(null, 'BEGIN', [], 10.0);
         $Lock->lock = true;
         $Replica->assign($Lock);
         $Replica->wait($Lock);

         $Resource = $Response->mount(new Database($SQL), 'Database');
         $rearm = static function (SQLOperation $Operation, float &$at): void {
            $Watch = null;
            $Watch = static function (DatabaseOperation $Done) use (&$at, &$Watch): void {
               if ($Done->finished) {
                  $at = microtime(true);
               }
               else {
                  $Done->Waker = $Watch;
               }
            };
            $Operation->Waker = $Watch;
         };

         $Replica->Config->timeout = 0.6;
         $Slow = $SQL->query("SELECT 'HOLD'");
         $Replica->Config->timeout = 10.0;
         $Fast = $SQL->query('SELECT 2');
         $Replica->Config->timeout = 0.2;
         $NoFallback = $SQL->query('SELECT 3');
         $NoFallback->FallbackPool = null;
         $Replica->Config->timeout = 10.0;

         $fastAt = 0.0;
         $noFbAt = 0.0;
         $rearm($Fast, $fastAt);
         $rearm($NoFallback, $noFbAt);

         $Resource->drain([$Slow, $Fast, $NoFallback]);

         yield assert(
            assertion: $Slow->fallback
               && $Slow->error === 'Database operation timed out after 0.6 seconds.'
               && $Fast->fallback
               && $Fast->error === null
               && $fastAt > 0.0 && $fastAt < $Slow->deadline
               && $NoFallback->error === 'Database pool has no capacity for the operation.'
               && $noFbAt > 0.0 && $noFbAt < $Slow->deadline,
            description: 'drain() runs fallback reads together without holding back siblings: '
               . json_encode([$Slow->error, $Fast->error, $fastAt - $Slow->deadline, $NoFallback->error, $noFbAt - $Slow->deadline])
         );

         $PrimaryHeld = new SQLOperation(null, "SELECT 'HOLD'", [], 0.6);
         $SQL->Pool->assign($PrimaryHeld);
         $ReplicaRead = $SQL->query('SELECT 9');
         $repAt = 0.0;
         $rearm($ReplicaRead, $repAt);

         $Resource->drain([$PrimaryHeld, $ReplicaRead]);

         yield assert(
            assertion: $PrimaryHeld->error === 'Database operation timed out after 0.6 seconds.'
               && $ReplicaRead->fallback
               && $ReplicaRead->error === null
               && $repAt > 0.0 && $repAt < $PrimaryHeld->deadline,
            description: 'A parked read on a full replica falls back at once instead of waiting behind an unrelated primary socket: '
               . json_encode([$PrimaryHeld->error, $ReplicaRead->fallback, $ReplicaRead->error, $repAt - $PrimaryHeld->deadline])
         );

         $Unlock = new SQLOperation($Lock->Connection, 'ROLLBACK', [], 10.0);
         $Unlock->unlock = true;
         $Replica->assign($Unlock);
         $Replica->wait($Unlock);

         // # (n) A pinned operation waits for the opening of its own connection
         //   when in the same drain(), but is refused at once behind an
         //   unrelated connection of the same pool
         $SQL = new SQL($configure('pgsql', $port, ['min' => 0, 'max' => 2]));
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Resource->query('SELECT 1');
         $SQL->Config->timeout = 0.6;
         $Unrelated = $SQL->query("SELECT 'HOLD'");
         $SQL->Config->timeout = 10.0;
         $Backends[0]->pause();
         $Opening = $SQL->advance($SQL->query('SELECT 1'));
         $Pinned = new SQLOperation($Opening->Connection, 'SELECT 2', [], 10.0);
         $SQL->Pool->assign($Pinned);
         $pinnedAt = 0.0;
         $rearm($Pinned, $pinnedAt);
         $Resource->drain([$Unrelated, $Pinned]);
         $Backends[0]->resume();

         $Together = new SQLOperation($Opening->Connection, 'SELECT 3', [], 10.0);
         $SQL->Pool->assign($Together);
         $Resource->drain([$Opening, $Together]);

         yield assert(
            assertion: $Unrelated->error === 'Database operation timed out after 0.6 seconds.'
               && $Pinned->error === 'Database pool has no capacity for the operation.'
               && $pinnedAt > 0.0 && $pinnedAt < $Unrelated->deadline
               && $Opening->error === null
               && $Together->error === null,
            description: 'A pinned operation waits only for its own opening connection, not an unrelated one on the same pool: '
               . json_encode([$Pinned->error, $pinnedAt - $Unrelated->deadline, $Opening->error, $Together->error])
         );

         // # (o) Nothing is refused on a slot that came back between the look of
         //   the caller and the wait, nor for being asked for twice
         $SQL = new SQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Primary = $SQL->Pool;
         $Replica = $SQL->ReplicaPools[0];
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $Lock = new SQLOperation(null, 'BEGIN', [], 10.0);
         $Lock->lock = true;
         $Replica->assign($Lock);
         $Replica->wait($Lock);
         // ! The slot of the primary, held for a withdrawn statement until its deadline
         $hold = static function () use ($SQL, $Primary): void {
            $SQL->Config->timeout = 0.6;
            $Primary->Config->timeout = 0.6;
            $Transaction = $SQL->begin();
            assert($Transaction->Operation instanceof SQLOperation);
            $SQL->await($Transaction->Operation);
            $SQL->withdraw($SQL->advance($Transaction->query('SELECT 1')));
            $Primary->Config->timeout = 10.0;
            $SQL->Config->timeout = 10.0;
         };

         $hold();
         $Twice = $SQL->query('SELECT 1');
         $Resource->drain([$Twice, $Twice]);

         $hold();
         $Late = new SQLOperation(null, 'SELECT 1', [], 10.0);
         $Primary->assign($Late);
         $SQL->advance($Late);
         $Behind = new SQLOperation(null, 'SELECT 2', [], 10.0);
         $Primary->assign($Behind);
         $SQL->advance($Behind);
         $parked = $Late->state === OperationStates::Pending && $Behind->state === OperationStates::Pending;
         usleep(max(0, (int) (($Primary->vacancy - microtime(true)) * 1_000_000)) + 5_000);
         $SQL->block([$Late, $Behind]);
         $late = [$Late->error, $Behind->error];
         $Resource->drain([$Late, $Behind]);

         yield assert(
            assertion: $Twice->fallback && $Twice->error === null
               && $parked && $late === [null, null] && $Late->error === null && $Behind->error === null,
            description: 'A slot that came back meanwhile is taken, and an operation asked for twice is refused once: '
               . json_encode([$Twice->fallback, $Twice->error, $parked, $late, $Late->error, $Behind->error])
         );

         // @ A read of the replica that falls back takes the slot that came back
         //   first: the ones behind it wait for its connection
         $hold();
         $Ahead = $SQL->query('SELECT 1');
         $Behind = new SQLOperation(null, 'SELECT 2', [], 10.0);
         $Primary->assign($Behind);
         $parked = $Ahead->Pool === $Replica && $Behind->state === OperationStates::Pending;
         usleep(max(0, (int) (($Primary->vacancy - microtime(true)) * 1_000_000)) + 5_000);
         $SQL->block([$Ahead, $Behind]);
         $behind = $Behind->error;
         $Resource->drain([$Ahead, $Behind]);

         // @ One whose deadline passed moves to its fallback, and is not refused there
         $hold();
         $Replica->Config->timeout = 0.05;
         $Expired = $SQL->query('SELECT 1');
         $Replica->Config->timeout = 10.0;
         usleep(60_000);
         $SQL->block([$Expired]);
         $moved = [$Expired->Pool === $Primary, $Expired->state === OperationStates::Pending, $Expired->error];
         $SQL->withdraw($Expired);

         // @ One whose deadline passed, asked for again on the same pool by its waker
         $Again = new SQLOperation(null, 'SELECT 1', [], 0.05);
         $Primary->assign($Again);
         $Again->Waker = static function (DatabaseOperation $Done) use ($Primary): void {
            $Done->timeout = 10.0;
            $Primary->assign($Done->retry());
         };
         usleep(60_000);
         $SQL->block([$Again]);
         $moved[] = $Again->error;
         $SQL->withdraw($Again);

         yield assert(
            assertion: $parked && $behind === null
               && $Ahead->fallback && $Ahead->error === null && $Behind->error === null
               && $moved === [true, true, null, null],
            description: 'What a refusal changed counts for the others: '
               . json_encode([$parked, $behind, $Ahead->error, $Behind->error, $moved])
         );

         // # (p) A refusal, or a deadline that passed, runs the code of the
         //   application, which may give the pool to one of the same group: the
         //   others wait for that one, in any order they were asked for
         $SQL = new SQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $Primary = $SQL->Pool;
         $Replica = $SQL->ReplicaPools[0];
         $Resource = $Response->mount(new Database($SQL), 'Database');
         $lock = static function (Pool $Pool): SQLOperation {
            $Lock = new SQLOperation(null, 'BEGIN', [], 10.0);
            $Lock->lock = true;
            $Pool->assign($Lock);
            $Pool->wait($Lock);

            return $Lock;
         };
         $unlock = static function (Pool $Pool, SQLOperation $Lock): void {
            $Unlock = new SQLOperation($Lock->Connection, 'ROLLBACK', [], 10.0);
            $Unlock->unlock = true;
            $Pool->assign($Unlock);
            $Pool->wait($Unlock);
         };
         $orders = [];

         foreach (['refused' => 10.0, 'expired' => 0.05] as $end => $timeout) {
            $Lock = $lock($Primary);
            $Heard = new SQLOperation(null, 'SELECT 1', [], $timeout);
            $First = new SQLOperation(null, 'SELECT 2', [], 10.0);
            $Last = new SQLOperation(null, 'BEGIN', [], 10.0);
            $Last->lock = true;
            $Primary->assign($Heard);
            $Primary->assign($First);
            $Primary->assign($Last);
            $Heard->Waker = static function () use ($unlock, $Primary, $Lock): void {
               $unlock($Primary, $Lock);
            };
            if ($end === 'expired') {
               usleep(60_000);
            }
            $SQL->block([$Heard, $Last, $First]);
            $orders[$end] = [$Heard->finished, $First->Connection !== null, $Last->state->name, $Last->error];
            $Resource->drain([$Last, $First]);
            $orders[$end][] = $First->error;
            $orders[$end][] = $Last->error;
            $unlock($Primary, $Last);
         }

         yield assert(
            assertion: $orders['refused'] === [true, true, 'Pending', null, null, null]
               && $orders['expired'] === [true, true, 'Pending', null, null, null],
            description: 'One of the group that got the pool from a listener is waited for: ' . json_encode($orders)
         );

         // @ Asked for twice, it is refused where it waits, and not on its fallback too
         $ReplicaLock = $lock($Replica);
         $Lock = $lock($Primary);
         $Twice = $SQL->query('SELECT 1');
         $SQL->block([$Twice, $Twice]);
         $twice = [$Twice->Pool === $Primary, $Twice->state->name, $Twice->error];
         $SQL->withdraw($Twice);

         // @ One look refuses all of those with nothing to wait for
         $Refused = [];
         for ($i = 0; $i < 3; $i++) {
            $Refused[$i] = new SQLOperation(null, 'SELECT 1', [], 10.0);
            $Primary->assign($Refused[$i]);
         }
         $SQL->block($Refused);
         $refused = array_map(static fn (SQLOperation $Operation): null|string => $Operation->error, $Refused);
         $unlock($Primary, $Lock);

         // @ A slot that comes back by time is waited for by one without a deadline
         $SQL->Config->timeout = 0.6;
         $Primary->Config->timeout = 0.6;
         $Transaction = $SQL->begin();
         assert($Transaction->Operation instanceof SQLOperation);
         $SQL->await($Transaction->Operation);
         $Running = $SQL->advance($Transaction->query('SELECT 1'));
         $Primary->Config->timeout = 10.0;
         $SQL->Config->timeout = 10.0;
         $Heard = new SQLOperation(null, 'SELECT 1', [], 10.0);
         $Patient = new SQLOperation(null, 'SELECT 2', [], 0.0);
         $Primary->assign($Heard);
         $Primary->assign($Patient);
         $Heard->Waker = static function () use ($SQL, $Running): void {
            $SQL->withdraw($Running);
         };
         $SQL->block([$Heard, $Patient]);
         $patient = [$Heard->finished, $Primary->vacancy > 0.0, $Patient->state->name, $Patient->error];
         $Resource->drain([$Patient]);
         $patient[] = $Patient->error;
         $unlock($Replica, $ReplicaLock);

         yield assert(
            assertion: $twice === [true, 'Pending', null]
               && $refused === array_fill(0, 3, 'Database pool has no capacity for the operation.')
               && $patient === [true, true, 'Pending', null, null],
            description: 'Each one is refused once, all of them in one look, and none that a slot comes back for: '
               . json_encode([$twice, $refused, $patient])
         );

         // @ TEST-143: (1a) block() returns immediately without advancing a
         //   Queued sibling beside a genuinely Reading HOLD operation (kills M12a),
         //   and (1b) returns promptly (< 0.2 s) when a Pending BEGIN in $Parked
         //   takes a freed lingering slot beside a Reading HOLD operation (kills M12c)
         $HoldSQL = new SQL($configure('pgsql', $port, ['min' => 0, 'max' => 2]));
         $SlowOp = $HoldSQL->query('SELECT 1 HOLD');
         while ($SlowOp->state !== OperationStates::Reading) {
            $HoldSQL->advance($SlowOp);
            usleep(1_000);
         }
         // (1a) Queued sibling (Readiness === null) returns immediately without being advanced
         $QueuedOp = new SQLOperation(null, 'SELECT 2', [], 10.0);
         $HoldSQL->Pool->assign($QueuedOp);
         $queuedBefore = [$QueuedOp->Readiness === null, $QueuedOp->state === OperationStates::Queued];
         $queuedElapsed = hrtime(true);
         $HoldSQL->block([$SlowOp, $QueuedOp]);
         $queuedElapsed = (hrtime(true) - $queuedElapsed) / 1e9;
         $queuedAfter = [$QueuedOp->Readiness === null, $QueuedOp->state === OperationStates::Queued];
         $HoldSQL->withdraw($QueuedOp);
         // (1b) Slot 2 lingers for 0.08 s after a withdrawn tx statement; BEGIN
         //   SlotOp parks Pending, deadline passes, then block() reclaims slot 2
         $LingerTx = $HoldSQL->begin();
         assert($LingerTx->Operation instanceof SQLOperation);
         $HoldSQL->await($LingerTx->Operation);
         $HoldSQL->Config->timeout = 0.08;
         $HoldSQL->Pool->Config->timeout = 0.08;
         $LingerRun = $HoldSQL->advance($LingerTx->query('SELECT 9 HOLD'));
         $HoldSQL->withdraw($LingerRun);
         $HoldSQL->Config->timeout = 10.0;
         $HoldSQL->Pool->Config->timeout = 10.0;
         $SlotTx = $HoldSQL->begin();
         assert($SlotTx->Operation instanceof SQLOperation);
         $SlotOp = $SlotTx->Operation;
         $slotBefore = $SlotOp->state === OperationStates::Pending;
         usleep(120_000);
         $slotElapsed = hrtime(true);
         $HoldSQL->block([$SlowOp, $SlotOp]);
         $slotElapsed = (hrtime(true) - $slotElapsed) / 1e9;
         $slotState = [$slotBefore, $SlotOp->state === OperationStates::Queued];
         $Backends[0]->release();
         $HoldSQL->withdraw($SlowOp, $SlotOp);

         // @ TEST-143: (2) same pinned operation asked for twice with its
         //   fallback pool full is refused once on its pool, not on fallback too
         $PinSQL = new SQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $PinPrimary = $PinSQL->Pool;
         $PinReplica = $PinSQL->ReplicaPools[0];
         $PinLock = $lock($PinPrimary);
         // ! Pause the peer so the opening handshake stays Connecting with an open
         //   socket; a pinned operation on that connection then stays Pending there
         $Backends[0]->pause();
         $Opening = new SQLOperation(null, 'SELECT 1 HOLD', [], 10.0);
         $PinReplica->assign($Opening);
         $PinReplica->advance($Opening);
         $Pinned = new SQLOperation($Opening->Connection, 'SELECT 2', [], 10.0);
         $Pinned->FallbackPool = $PinPrimary;
         $PinReplica->assign($Pinned);
         $pinnedBefore = [$Pinned->Connection !== null, $Pinned->state === OperationStates::Pending, $Pinned->Pool === $PinReplica];
         $PinSQL->block([$Pinned, $Pinned]);
         $pinnedAfter = [$Pinned->Pool === $PinPrimary, $Pinned->state->name, $Pinned->error];
         $Backends[0]->resume();
         $Backends[0]->release();
         $PinSQL->withdraw($Pinned, $Opening);
         $unlock($PinPrimary, $PinLock);

         yield assert(
            assertion: $queuedBefore === [true, true]
               && $queuedElapsed < 0.2
               && $queuedAfter === [true, true]
               && $slotState === [true, true]
               && $slotElapsed < 0.2
               && $pinnedBefore === [true, true, true]
               && $pinnedAfter === [true, 'Pending', null],
            description: 'TEST-143: block() returns immediately on Queued and slot-taking Pending siblings and deduplicates pinned ops before fallback: '
               . json_encode([$queuedBefore, $queuedElapsed, $queuedAfter, $slotState, $slotElapsed, $pinnedBefore, $pinnedAfter])
         );

         // @ RSRC-26: an expired operation whose listener unlocks the pool and
         //   calls retry() (without assign()) — or retries onto a locked pool
         //   unlocked by a later sibling — is served, never refused
         $RetrySQL = new SQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 1]));
         $RetryPrimary = $RetrySQL->Pool;
         $RetryReplica = $RetrySQL->ReplicaPools[0];
         $RetryResource = $Response->mount(new Database($RetrySQL), 'Database');

         // (a) Direct retry() without assign() after unlocking idle pool
         $RetryLock = $lock($RetryPrimary);
         $Retried = new SQLOperation(null, 'SELECT 202', [], 0.05);
         $RetryPrimary->assign($Retried);
         $Retried->Waker = static function (DatabaseOperation $Done) use ($unlock, $RetryPrimary, $RetryLock): void {
            $unlock($RetryPrimary, $RetryLock);
            $Done->timeout = 10.0;
            $Done->retry();
         };
         usleep(60_000);
         $RetrySQL->block([$Retried]);
         $retryMid = [$Retried->state->name, $Retried->error];
         $RetryResource->drain([$Retried]);

         // (b) Retry onto locked pool followed by a sibling that unlocks it
         $RetryRepLock = $lock($RetryReplica);
         $RetryLock2 = $lock($RetryPrimary);
         $DelayOp = new SQLOperation(null, 'SELECT 100', [], 10.0);
         $RetryReplica->assign($DelayOp);
         $DelayOp->Waker = static function (): void {
            usleep(70_000);
         };
         $Reassigned = new SQLOperation(null, 'SELECT 201', [], 0.05);
         $RetryPrimary->assign($Reassigned);
         $Reassigned->Waker = static function (DatabaseOperation $Done) use ($RetryPrimary): void {
            $Done->timeout = 10.0;
            $RetryPrimary->assign($Done->retry());
         };
         $Unlocker = new SQLOperation(null, 'SELECT 301', [], 0.12);
         $RetryReplica->assign($Unlocker);
         $Unlocker->Waker = static function () use ($unlock, $RetryPrimary, $RetryLock2): void {
            $unlock($RetryPrimary, $RetryLock2);
         };
         $RetryResource->drain([$DelayOp, $Reassigned, $Unlocker]);
         $unlock($RetryReplica, $RetryRepLock);

         // (c) RSRC-26 / DB-7: timeout = 0.0 pinned op on a dead connection whose
         //   listener calls retry() (keeping deadline === 0.0 on the same Pool)
         //   while a later sibling frees a slot is distinguished by monotonic
         //   Operation::$attempts and never refused
         $ZeroSQL = new SQL([
            'replicas' => [$configure('pgsql', $port, ['min' => 0, 'max' => 1])],
            'routing' => ['sticky' => 0.0],
         ] + $configure('pgsql', $port, ['min' => 0, 'max' => 2]));
         $ZeroPrimary = $ZeroSQL->Pool;
         $ZeroReplica = $ZeroSQL->ReplicaPools[0];
         $ZeroResource = $Response->mount(new Database($ZeroSQL), 'Database');
         $ZeroRepLock = $lock($ZeroReplica);
         $Backends[0]->pause();
         $ZeroOpen1 = new SQLOperation(null, 'SELECT 1', [], 10.0);
         $ZeroPrimary->assign($ZeroOpen1);
         $ZeroPrimary->advance($ZeroOpen1);
         $ZeroOpen2 = new SQLOperation(null, 'SELECT 2', [], 10.0);
         $ZeroPrimary->assign($ZeroOpen2);
         $ZeroPrimary->advance($ZeroOpen2);
         $ZeroPinned = new SQLOperation($ZeroOpen1->Connection, 'SELECT 203', [], 0.0);
         $ZeroPrimary->assign($ZeroPinned);
         $zeroAttemptsBefore = $ZeroPinned->attempts;
         assert($ZeroOpen1->Connection !== null && is_resource($ZeroOpen1->Connection->socket));
         fclose($ZeroOpen1->Connection->socket);
         $zeroWakerRuns = 0;
         $ZeroPinned->Waker = static function (DatabaseOperation $Done) use (&$zeroWakerRuns, $ZeroPrimary): void {
            if ($zeroWakerRuns++ > 0) {
               return;
            }
            $Done->timeout = 0.0;
            $ZeroPrimary->assign($Done->retry());
         };
         $ZeroUnlocker = new SQLOperation(null, 'SELECT 302', [], 5.0);
         $ZeroReplica->assign($ZeroUnlocker);
         $ZeroUnlocker->Waker = static function () use ($ZeroPrimary, $ZeroOpen2): void {
            $ZeroPrimary->withdraw($ZeroOpen2);
         };
         $ZeroSQL->block([$ZeroPinned, $ZeroUnlocker]);
         $zeroMid = [$zeroWakerRuns, $ZeroPinned->attempts, $ZeroPinned->error];
         $Backends[0]->resume();
         $ZeroResource->drain([$ZeroPinned]);
         $ZeroSQL->withdraw($ZeroOpen1, $ZeroOpen2, $ZeroUnlocker);
         $unlock($ZeroReplica, $ZeroRepLock);

         yield assert(
            assertion: $retryMid === ['Pending', null]
               && $Retried->state === OperationStates::Finished
               && $Retried->error === null
               && $Reassigned->state === OperationStates::Finished
               && $Reassigned->error === null
               && $zeroAttemptsBefore === 0
               && $zeroMid === [1, 1, null]
               && $ZeroPinned->state === OperationStates::Finished
               && $ZeroPinned->error === null,
            description: 'RSRC-26: expired and timeout=0 dead-pin operations retried by a listener are served via monotonic attempts, never refused: '
               . json_encode([$retryMid, $Retried->state->name, $Retried->error, $Reassigned->state->name, $Reassigned->error, $zeroMid, $ZeroPinned->state->name, $ZeroPinned->error])
         );
      }
      finally {
         foreach ($Backends as $Backend) {
            $Backend->stop();
         }
      }
   }
);
