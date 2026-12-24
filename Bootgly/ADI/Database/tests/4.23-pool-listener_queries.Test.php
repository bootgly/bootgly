<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Database;


use const PHP_FLOAT_MIN;
use const PREG_SET_ORDER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_map;
use function assert;
use function chr;
use function count;
use function end;
use function fclose;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function in_array;
use function is_resource;
use function json_encode;
use function microtime;
use function pack;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function usleep;
use Fiber;
use ReflectionProperty;
use RuntimeException;
use stdClass;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection\ConnectionStates;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Databases\KV;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Events;


/**
 * A listener of `Events::Executed` or `Events::Failed` may query the pool that emitted the event —
 * an audit row is the plain case — and a saturated pool co-locates that query on the very session
 * whose answer is being read. Every end is therefore announced when the pool call that found it is
 * over: the whole read delivered, a half-written command settled, a lost session gone. Announced
 * where it is found, the listener's query moves every later answer to the wrong caller.
 *
 * The server is a socketpair that answers each statement it received, and nothing else.
 */
return new Test(
   description: 'Pool: a listener that queries the pool never moves an answer to another caller',
   test: function () {
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      if ($Listener === false) {
         throw new RuntimeException('Could not open the listener new dials go to.');
      }
      $name = (string) stream_socket_get_name($Listener, false);
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);

      // ! One frame of each protocol
      $PG = static function (string $type, string $payload): string {
         $size = pack('N', strlen($payload) + 4);

         return "{$type}{$size}{$payload}";
      };
      $MY = static function (string ...$payloads): string {
         $bytes = '';
         foreach ($payloads as $index => $payload) {
            $size = substr(pack('V', strlen($payload)), 0, 3);
            $id = chr((int) $index + 1);
            $bytes = "{$bytes}{$size}{$id}{$payload}";
         }

         return $bytes;
      };
      $Text = static fn (string $value): string => chr(strlen($value)) . $value;
      // ! What the server answers: a row holding the name asked for, or an error for `bad…`
      $Reply = static function (string $driver, string $name) use ($PG, $MY, $Text): string {
         $bad = str_starts_with($name, 'bad');

         if ($driver === 'redis') {
            $size = strlen($name);

            return "\${$size}\r\n{$name}\r\n";
         }

         if ($driver === 'pgsql') {
            $ready = $PG('Z', 'I');
            if ($name === '') {
               return "{$PG('C', "SELECT 0\0")}{$ready}";
            }
            if ($bad) {
               return "{$PG('E', "SERROR\0VERROR\0C42703\0Mno such column\0\0")}{$ready}";
            }
            $column = pack('n', 1) . "v\0" . pack('NnNnNn', 0, 0, 25, 65535, 4294967295, 0);
            $row = pack('nN', 1, strlen($name)) . $name;

            return "{$PG('T', $column)}{$PG('D', $row)}{$PG('C', "SELECT 1\0")}{$ready}";
         }

         if ($name === '') {
            return $MY("\x00\x00\x00\x02\x00\x00\x00");
         }
         if ($bad) {
            return $MY("\xFF" . pack('v', 1054) . '#42S22no such column');
         }
         $column = "{$Text('def')}{$Text('')}{$Text('')}{$Text('')}{$Text('v')}{$Text('v')}\x0C"
            . pack('vVCvC', 45, 1024, 253, 0, 0) . "\0\0";
         $end = "\xFE\x00\x00\x02\x00";

         return $MY("\x01", $column, $end, $Text($name), $end);
      };
      // @ Answer every statement the peer received since the last call
      $Serve = static function (string $driver, $peer) use ($Reply, $PG): string {
         $bytes = '';
         while (($chunk = (string) fread($peer, 65536)) !== '') {
            $bytes = "{$bytes}{$chunk}";
         }
         // ! The first message of a new PostgreSQL session: no password is asked for
         if ($driver === 'pgsql' && str_contains($bytes, "client_encoding\0")) {
            fwrite($peer, "{$PG('R', pack('N', 0))}{$PG('Z', 'I')}");
         }
         $pattern = $driver === 'redis'
            ? '/ECHO\r\n\$\d+\r\n(\w+)/'
            : "/SELECT '(\w+)' AS v|RELEASE_ALL_LOCKS|pg_advisory_unlock_all/";
         preg_match_all($pattern, $bytes, $matches, PREG_SET_ORDER);
         foreach ($matches as $match) {
            fwrite($peer, $Reply($driver, $match[1] ?? ''));
         }

         return $bytes;
      };
      // ! A pool whose one session is already open
      $Open = static function (string $driver, int $max = 1, bool $replica = false) use ($port): array {
         [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($client, false);
         stream_set_blocking($peer, false);
         $config = [
            'driver' => $driver,
            'host' => '127.0.0.1',
            'port' => $port,
            'timeout' => 60.0,
            'secure' => ['mode' => 'disable'],
            'pool' => ['min' => 0, 'max' => $max],
         ];
         if ($replica) {
            $config['replicas'] = [$config];
         }
         $Database = $driver === 'redis' ? new KV($config) : new SQL($config);
         $Database->Connection->attach($client);

         return [$Database, $peer];
      };
      $Ask = static fn (SQL|KV $Database, string $name): Operation => $Database instanceof KV
         ? $Database->command('ECHO', [$name])
         : $Database->query("SELECT '{$name}' AS v");
      $Finish = static function (string $driver, SQL|KV $Database, $peer, Operation $Operation) use ($Serve): void {
         for ($turn = 0; $turn < 200 && $Operation->finished === false; $turn++) {
            $Database->advance($Operation);
            $Serve($driver, $peer);
         }
      };
      $Read = static fn (null|Operation $Operation): mixed => $Operation?->error
         ?? $Operation->Result->rows[0]['v']
         ?? $Operation->response
         ?? null;
      // @ The server's end of what an operation dialled: a dial another case gave up may arrive late
      $Accept = static function (Operation $Operation) use ($Listener) {
         $socket = $Operation->Connection?->socket;
         $name = is_resource($socket) ? stream_socket_get_name($socket, false) : false;
         do {
            $peer = stream_socket_accept($Listener, 5.0);
         }
         while ($peer !== false && stream_socket_get_name($peer, true) !== $name);

         return $peer;
      };
      // @ Whatever the client sent and nobody answered
      $Drain = static function ($peer): string {
         $bytes = '';
         while (($chunk = (string) fread($peer, 65536)) !== '') {
            $bytes = "{$bytes}{$chunk}";
         }

         return $bytes;
      };
      $large = str_repeat('x', 4_000_000);

      // ! Past its deadline now: no clock is raced
      $Expire = static fn (Operation $Operation) => (new ReflectionProperty(Operation::class, 'deadline'))
         ->setValue($Operation, microtime(true) - 1.0);

      foreach (['pgsql', 'mysql'] as $driver) {
         // # One statement ends — with a row, with an error, or answered to nobody — while two others
         //   wait on its session, and a listener queries the pool at that moment
         $endings = [
            'returned a row' => [Events::Executed, 'alice'],
            'was slow' => [Events::Slow, 'slow'],
            'failed' => [Events::Failed, 'bad'],
            'was withdrawn before' => [Events::Failed, 'gone'],
            'was withdrawn meanwhile' => [Events::Failed, 'left'],
            'waited its turn when another was withdrawn' => [Events::Failed, 'turn'],
            'expired before its error came' => [Events::Failed, 'badlate'],
         ];
         foreach ($endings as $how => [$Event, $first]) {
            [$Database, $peer] = $Open($driver);
            $One = new SQL\Operation(null, "SELECT '{$first}' AS v", timeout: 60.0);
            $Database->Pool->assign($One);
            $Database->advance($One);
            if ($first === 'gone') {
               $Database->Pool->withdraw($One);
            }
            $Turn = $first === 'turn' ? $Database->query("SELECT 'left' AS v") : null;
            $Turn === null || $Database->advance($Turn);
            $Bob = $Database->query("SELECT 'bob' AS v");
            $Carol = $Database->query("SELECT 'carol' AS v");
            $Database->advance($Bob);
            $Database->advance($Carol);

            $heard = [];
            // ! Read inside the listener: a real one awaits there, holding everybody up
            $audit = null;
            $Handler = static function ($Emission) use ($driver, $Database, $peer, $Finish, $Read, &$heard, &$audit): void {
               $heard[] = $Emission->payload[0]->SQL;
               if (count($heard) === 1) {
                  $Audit = $Database->query("SELECT 'audit' AS v");
                  $Finish($driver, $Database, $peer, $Audit);
                  $audit = $Read($Audit);
               }
            };
            Emitter::$Instance->listen($Event, $Handler);
            // ! Every statement is slow past a threshold nothing stays under
            SQL\Operation::$slow = $first === 'slow' ? PHP_FLOAT_MIN : 0.0;
            try {
               if ($first === 'left' || $Turn !== null) {
                  $Database->Pool->withdraw($Turn ?? $One);
               }
               if ($first === 'badlate') {
                  $Expire($One);
               }
               if ($first !== 'gone' && $first !== 'left') {
                  $Finish($driver, $Database, $peer, $One);
               }
               $Finish($driver, $Database, $peer, $Bob);
               $Finish($driver, $Database, $peer, $Carol);
            }
            finally {
               SQL\Operation::$slow = 0.0;
               Emitter::$Instance->forget($Event, $Handler);
            }

            // ! A session whose statement was withdrawn once sent is shared with nobody until it is
            //   reset: the listener's query parks instead. Only MySQL sends one at a time
            $parks = $first === 'left' || ($first === 'turn' && $driver === 'pgsql');

            // @ What is left of a session reset, then the books
            $Last = $Database->query("SELECT 'last' AS v");
            $Finish($driver, $Database, $peer, $Last);
            $Pool = $Database->Pool;
            $answers = [$Read($Bob), $Read($Carol), $Read($Last)];
            $books = [$Pool->created, count($Pool->idle), count($Pool->busy), count($Pool->pending)];
            $state = json_encode([$Read($One), $answers, $audit, $heard, $books]);
            yield assert(
               assertion: $answers === ['bob', 'carol', 'last']
                  && $books === [1, 1, 0, 0]
                  && ($first === 'alice' || $first === 'slow' || $first === 'turn'
                     ? $Read($One) === $first
                     : $One->state === OperationStates::Failed && $One->Result === null)
                  && ($first !== 'badlate' || $One->error === 'Database operation timed out after 60 seconds.')
                  && ($first === 'gone' ? $heard === [] : $audit === ($parks ? null : 'audit')),
               description: "{$driver}: a statement that {$how}: each caller reads its own answer: {$state}"
            );
            $Database->Connection->disconnect();
            fclose($peer);
         }
      }

      // # Nobody waits for a withdrawn statement, nor for the reset written behind it: neither end is
      //   an event of its own, answered or lost with the session
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach ([false, true] as $lost) {
            [$Database, $peer] = $Open($driver);
            $Gone = $Database->query("SELECT 'gone' AS v");
            $Database->advance($Gone);
            $Database->Pool->withdraw($Gone);
            $heard = [];
            $Handler = static function ($Emission) use (&$heard): void {
               $heard[] = $Emission->payload[0]->SQL;
            };
            Emitter::$Instance->listen(Events::Executed, $Handler);
            Emitter::$Instance->listen(Events::Failed, $Handler);
            try {
               $Bob = $Database->query("SELECT 'bob' AS v");
               if ($lost) {
                  $Database->advance($Bob);
                  fread($peer, 65536);
                  fclose($peer);
                  $Database->advance($Bob);
               }
               else {
                  $Finish($driver, $Database, $peer, $Bob);
               }
            }
            finally {
               Emitter::$Instance->forget(Events::Executed, $Handler);
               Emitter::$Instance->forget(Events::Failed, $Handler);
            }
            $state = json_encode([$Read($Bob), $heard]);
            yield assert(
               assertion: $Bob->finished && ($Bob->error !== null) === $lost && $heard === ["SELECT 'bob' AS v"],
               description: "{$driver}: a withdrawn statement ends once, " . ($lost ? 'when its session is lost' : 'when its answer comes') . ": {$state}"
            );
            $Database->Connection->disconnect();
            $lost || fclose($peer);
         }
      }

      // # A command the client refuses once prepared leaves the wire to the next one first
      $prepared = $MY("\x00" . pack('VvvCv', 1, 1, 1, 0, 0), 'parameter', "\xFE\x00\x00\x02\x00", 'column', "\xFE\x00\x00\x02\x00");
      $refusals = [
         'MySQL statement expects 1 parameter, 2 given.' => ['one', 'two'],
         'MySQL cannot bind the parameter at position 0.' => [new stdClass],
      ];
      foreach ($refusals as $refusal => $parameters) {
         [$Database, $peer] = $Open('mysql');
         $Refused = $Database->query('SELECT ? AS v', $parameters);
         $Database->advance($Refused);
         $Bob = $Database->query("SELECT 'bob' AS v");
         $Database->advance($Bob);
         fread($peer, 65536);
         fwrite($peer, $prepared);
         $audit = null;
         $Handler = static function () use ($Database, $peer, $Finish, $Read, &$audit): void {
            $Audit = $Database->query("SELECT 'audit' AS v");
            $Finish('mysql', $Database, $peer, $Audit);
            $audit = $Read($Audit);
         };
         Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
         try {
            $Finish('mysql', $Database, $peer, $Refused);
            $Finish('mysql', $Database, $peer, $Bob);
         }
         finally {
            Emitter::$Instance->forget(Events::Failed, $Handler);
         }
         $state = json_encode([$Refused->error, $Read($Bob), $audit]);
         yield assert(
            assertion: $Refused->error === $refusal && $Read($Bob) === 'bob' && $audit === 'audit',
            description: "mysql: a refused EXECUTE: each caller reads its own answer: {$state}"
         );
         $Database->Connection->disconnect();
         fclose($peer);
      }

      // # The same refused before it was sent, behind the one that prepared its statement: it never
      //   had an answer to wait for, and the next command is still to be written
      [$Database, $peer] = $Open('mysql');
      $One = $Database->query('SELECT ? AS v', ['one']);
      $Refused = $Database->query('SELECT ? AS v', ['one', 'two']);
      $Bob = $Database->query("SELECT 'bob' AS v");
      foreach ([$One, $Refused, $Bob] as $Operation) {
         $Database->advance($Operation);
      }
      fread($peer, 65536);
      fwrite($peer, $prepared);
      $Database->advance($One);
      fread($peer, 65536);
      fwrite($peer, $Reply('mysql', ''));
      $audit = null;
      Emitter::$Instance->listen(Events::Failed, $Handler = static function () use ($Database, $peer, $Finish, $Read, &$audit): void {
         $Audit = $Database->query("SELECT 'audit' AS v");
         $Finish('mysql', $Database, $peer, $Audit);
         $audit = $Read($Audit);
      }, once: true);
      try {
         $Finish('mysql', $Database, $peer, $One);
         $Finish('mysql', $Database, $peer, $Refused);
         $Finish('mysql', $Database, $peer, $Bob);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $state = json_encode([$One->error, $Refused->error, $Read($Bob), $audit]);
      yield assert(
         assertion: $One->finished
            && $One->error === null
            && $Refused->error === 'MySQL statement expects 1 parameter, 2 given.'
            && $Read($Bob) === 'bob'
            && $audit === 'audit',
         description: "mysql: a command refused before it was sent: each caller reads its own answer: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # Two answers in one read, and more arriving while the first is announced: what was read
      //   first is delivered first — by the loop that writes a large batch behind a stand-in, too
      [$Database, $peer] = $Open('pgsql');
      $Gone = $Database->query("SELECT 'gone' AS v");
      $Database->advance($Gone);
      $Database->Pool->withdraw($Gone);
      $Bad = $Database->query("SELECT 'bad' AS v");
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('SELECT $1::text AS v', [$large]);
      $Database->advance($Bad);
      $Database->advance($Bob);
      $Database->advance($Large);
      $writing = $Large->write !== '';
      // ! The session reset is answered too: the withdrawn statement had one written behind it
      fread($peer, 4_096);
      $reset = $Reply('pgsql', '');
      fwrite($peer, "{$Reply('pgsql', 'gone')}{$reset}{$Reply('pgsql', 'bad')}");
      $Handler = static function () use ($Database, $peer, $Reply, $Bob): void {
         fwrite($peer, $Reply('pgsql', 'bob'));
         $Database->advance($Bob);
      };
      Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
      try {
         for ($turn = 0; $turn < 20 && $Bad->finished === false; $turn++) {
            $Database->advance($Large);
         }
         $Database->advance($Bob);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $state = json_encode([$writing, $Bad->error, $Bob->state->name, $Read($Bob), $Large->state->name]);
      yield assert(
         assertion: $writing && $Bad->error === 'no such column' && $Read($Bob) === 'bob' && $Large->finished === false,
         description: "pgsql: answers read while a large batch is written keep their order: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # A batch refused before it was whole on the wire: its answer waited for it, and is
      //   delivered before what a listener's own query brings
      [$Database, $peer] = $Open('pgsql');
      $Gone = $Database->query("SELECT 'gone' AS v");
      $Database->advance($Gone);
      $Database->Pool->withdraw($Gone);
      $Large = $Database->query('SELECT $1::text AS v', [$large]);
      $Database->advance($Large);
      $writing = $Large->write !== '';
      fwrite($peer, "{$Reply('pgsql', 'gone')}{$reset}{$Reply('pgsql', 'bad')}");
      $Database->advance($Large);
      $early = $Large->finished === false;
      $Audit = null;
      $Handler = static function () use ($Database, $peer, $Finish, &$Audit): void {
         $Audit = $Database->query("SELECT 'audit' AS v");
         $Finish('pgsql', $Database, $peer, $Audit);
      };
      Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
      try {
         for ($turn = 0; $turn < 2_000 && $Large->finished === false; $turn++) {
            while ((string) fread($peer, 65536) !== '') {
               continue;
            }
            $Database->advance($Large);
         }
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $state = json_encode([$writing, $early, $Large->error, $Large->rows, $Read($Audit)]);
      yield assert(
         assertion: $writing && $early && $Large->error === 'no such column' && $Large->rows === [] && $Read($Audit) === 'audit',
         description: "pgsql: an answer that came before its batch was whole keeps its order: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # The same refusal read by a sibling ahead of that batch, with its own answer: it still
      //   belongs to the batch, which must not read as a success
      [$Database, $peer] = $Open('pgsql');
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('INSERT INTO nowhere (v) VALUES ($1)', [$large]);
      $Database->advance($Bob);
      $Database->advance($Large);
      $writing = $Large->write !== '';
      fwrite($peer, "{$Reply('pgsql', 'bob')}{$Reply('pgsql', 'bad')}");
      $Database->advance($Bob);
      $early = $Large->finished === false;
      for ($turn = 0; $turn < 2_000 && $Large->finished === false; $turn++) {
         while ((string) fread($peer, 65536) !== '') {
            continue;
         }
         $Database->advance($Large);
      }
      // ! The refusal came whole: the session is ready for whoever asks next
      $Next = $Database->query("SELECT 'next' AS v");
      $Finish('pgsql', $Database, $peer, $Next);
      $After = $Database->query("SELECT 'after' AS v");
      $Finish('pgsql', $Database, $peer, $After);
      $books = [$Database->Pool->created, count($Database->Pool->idle)];
      $state = json_encode([$writing, $early, $Read($Bob), $Large->error, $Read($Next), $Read($After), $books]);
      yield assert(
         assertion: $writing
            && $early
            && $Read($Bob) === 'bob'
            && $Large->error === 'no such column'
            && $Read($Next) === 'next'
            && $Read($After) === 'after'
            && $books === [1, 1],
         description: "pgsql: a batch refused while it is written fails, whoever reads the refusal: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # The same, but its caller's deadline passes first: another one finishes writing that batch, and
      //   what already came answers it — not the statement behind. Nobody hears of it a second time
      [$Database, $peer] = $Open('pgsql');
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('INSERT INTO nowhere (v) VALUES ($1)', [$large]);
      $Database->advance($Bob);
      $Database->advance($Large);
      $writing = $Large->write !== '';
      fwrite($peer, "{$Reply('pgsql', 'bob')}{$Reply('pgsql', 'bad')}");
      $Database->advance($Bob);
      $Drain($peer);
      $Expire($Large);
      $heard = [];
      $Handler = static function ($Emission) use (&$heard): void {
         $heard[] = substr($Emission->payload[0]->SQL, 0, 11);
      };
      Emitter::$Instance->listen(Events::Executed, $Handler);
      Emitter::$Instance->listen(Events::Failed, $Handler);
      try {
         $Next = $Database->query("SELECT 'next' AS v");
         for ($turn = 0; $turn < 2_000 && $Next->finished === false; $turn++) {
            $Database->advance($Next);
            $Serve('pgsql', $peer);
         }
         $After = $Database->query("SELECT 'after' AS v");
         $Finish('pgsql', $Database, $peer, $After);
      }
      finally {
         Emitter::$Instance->forget(Events::Executed, $Handler);
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $state = json_encode([$writing, $Large->error, $Read($Next), $Read($After), $heard]);
      yield assert(
         assertion: $writing
            && $Large->error === 'Database operation timed out after 60 seconds.'
            && $Read($Next) === 'next'
            && $Read($After) === 'after'
            && $heard === ['INSERT INTO', "SELECT 'nex", "SELECT 'aft"],
         description: "pgsql: a batch another caller finishes writing keeps the answer that came early: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # The one that finishes writing it has a large batch too, refused early as well: each refusal
      //   is its own
      [$Database, $peer] = $Open('pgsql');
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('INSERT INTO nowhere (v) VALUES ($1)', [$large]);
      $Database->advance($Bob);
      $Database->advance($Large);
      fwrite($peer, "{$Reply('pgsql', 'bob')}{$Reply('pgsql', 'bad')}");
      $Database->advance($Bob);
      $Expire($Large);
      $Next = $Database->query('INSERT INTO neither (v) VALUES ($1)', [$large]);
      $Protocol = $Database->Connection->Protocol;
      $Writer = new ReflectionProperty($Protocol::class, 'Writing');
      for ($turn = 0; $turn < 2_000 && $Writer->getValue($Protocol) !== $Next; $turn++) {
         $Drain($peer);
         $Database->advance($Next);
      }
      $writing = $Next->finished === false && $Next->write !== '';
      fwrite($peer, "{$PG('E', "SERROR\0VERROR\0C42P01\0Mno such table\0\0")}{$PG('Z', 'I')}");
      for ($turn = 0; $turn < 2_000 && $Next->finished === false; $turn++) {
         $Database->advance($Next);
         $Drain($peer);
      }
      $After = $Database->query("SELECT 'after' AS v");
      $Finish('pgsql', $Database, $peer, $After);
      $state = json_encode([$writing, $Large->error, $Next->error, $Read($After)]);
      yield assert(
         assertion: $writing && $Next->error === 'no such table' && $Read($After) === 'after',
         description: "pgsql: two batches refused while they are written, the first left behind: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # Rows read by the loop that writes a large batch are the rows of the statement they answer
      [$Database, $peer] = $Open('pgsql');
      $Gone = $Database->query("SELECT 'gone' AS v");
      $Database->advance($Gone);
      $Database->Pool->withdraw($Gone);
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('SELECT $1::text AS v', [$large]);
      $Database->advance($Bob);
      $Database->advance($Large);
      $writing = $Large->write !== '';
      fwrite($peer, "{$Reply('pgsql', 'gone')}{$reset}{$Reply('pgsql', 'bob')}");
      $Database->advance($Large);
      $Database->advance($Bob);
      $state = json_encode([$writing, $Read($Bob), $Large->finished]);
      yield assert(
         assertion: $writing && $Read($Bob) === 'bob' && $Large->finished === false,
         description: "pgsql: a live answer read while a large batch is written keeps its rows: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # A NOTIFY right behind an answer is recorded at once: only a batch being written holds
      //   messages back
      [$Database, $peer] = $Open('pgsql');
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Database->advance($Bob);
      $payload = pack('N', 7) . "jobs\0job-1\0";
      fwrite($peer, "{$Reply('pgsql', 'bob')}{$PG('A', $payload)}");
      $Database->advance($Bob);
      $notifications = count($Database->Connection->Protocol->notifications ?? []);
      yield assert(
         assertion: $Read($Bob) === 'bob' && $notifications === 1,
         description: "pgsql: a NOTIFY behind the last answer is recorded with it: {$notifications}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # A batch refused early, whose listener finds the session gone: only the listener's query is lost
      [$Database, $peer] = $Open('pgsql');
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('INSERT INTO nowhere (v) VALUES ($1)', [$large]);
      $Database->advance($Bob);
      $Database->advance($Large);
      fwrite($peer, "{$Reply('pgsql', 'bob')}{$Reply('pgsql', 'bad')}");
      $Database->advance($Bob);
      $Audit = null;
      $Handler = static function () use ($Database, $peer, &$Audit): void {
         $Audit = $Database->query("SELECT 'audit' AS v");
         $Database->advance($Audit);
         fclose($peer);
         for ($turn = 0; $turn < 50 && $Audit->finished === false; $turn++) {
            $Database->advance($Audit);
         }
      };
      Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
      try {
         for ($turn = 0; $turn < 2_000 && $Large->finished === false; $turn++) {
            $Drain($peer);
            $Database->advance($Large);
         }
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $state = json_encode([$Large->error, $Audit?->error, $Database->Pool->created]);
      yield assert(
         assertion: $Large->error === 'no such column' && $Audit?->error !== null && $Database->Pool->created === 0,
         description: "pgsql: a listener that finds the session gone breaks nothing else: {$state}"
      );

      // # A command half on the wire whose caller leaves or runs out of time: its session can carry
      //   nothing else, so what a listener asks at that moment goes to another one
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach (['is withdrawn', 'expires'] as $how) {
            [$Database, $peer] = $Open($driver, 2);
            $Large = $driver === 'pgsql'
               ? $Database->query('SELECT $1::text AS v', [$large])
               : $Database->query("SELECT '{$large}' AS v");
            $Database->advance($Large);
            $writing = $Large->write !== '' && strlen($Large->write) < strlen($large);
            $Bob = $Database->query("SELECT 'bob' AS v");
            $Bob->Connection === $Large->Connection || $Database->Pool->withdraw($Bob);
            $Protocol = $Large->Protocol;
            $Audits = [];
            $Handler = static function () use ($Database, &$Audits): void {
               $Audits[] = $Audit = $Database->query("SELECT 'audit' AS v");
               count($Audits) === 1 && $Database->advance($Audit);
            };
            Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
            $wire = $Drain($peer);
            try {
               if ($how === 'expires') {
                  $Expire($Large);
                  $Database->advance($Large);
               }
               else {
                  $Database->Pool->withdraw($Large);
               }
            }
            finally {
               Emitter::$Instance->forget(Events::Failed, $Handler);
            }
            $wire = "{$wire}{$Drain($peer)}";
            $state = json_encode([$writing, $Large->error, $Audits[0]->state->name, $Audits[0]->error, strlen($wire)]);
            yield assert(
               assertion: $writing
                  && $Large->error !== null
                  && $Audits[0]->error === null
                  && $Audits[0]->Protocol !== null
                  && $Audits[0]->Protocol !== $Protocol
                  && str_contains($wire, "'audit'") === false
                  && str_contains($wire, "'bob'") === false,
               description: "{$driver}: nothing follows a command half written when it {$how}: {$state}"
            );
            $Audits[0]->Connection?->disconnect();
            fclose($peer);
         }
      }

      // # A command cancelled while it waits behind another's leaves the queue before a listener asks
      [$Database, $peer] = $Open('mysql');
      $One = $Database->query("SELECT 'one' AS v");
      $Waiting = $Database->query("SELECT 'waiting' AS v");
      $Bob = $Database->query("SELECT 'bob' AS v");
      foreach ([$One, $Waiting, $Bob] as $Operation) {
         $Database->advance($Operation);
      }
      $audit = null;
      $Handler = static function () use ($Database, $peer, $Finish, $Read, &$audit): void {
         $Audit = $Database->query("SELECT 'audit' AS v");
         $Finish('mysql', $Database, $peer, $Audit);
         $audit = $Read($Audit);
      };
      Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
      try {
         $Database->Pool->cancel($Waiting);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $Finish('mysql', $Database, $peer, $One);
      $Finish('mysql', $Database, $peer, $Bob);
      $state = json_encode([$Waiting->error, $Read($One), $Read($Bob), $audit]);
      yield assert(
         assertion: $Waiting->error === 'Database operation was cancelled before reaching the server.'
            && $Read($One) === 'one'
            && $Read($Bob) === 'bob'
            && $audit === 'audit',
         description: "mysql: a command cancelled while it waited: each caller reads its own answer: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # The session is lost while another caller finishes a batch nobody waits for: the statement
      //   behind it fails unsent, and it never reaches the session the listener's query opened
      [$Database, $peer] = $Open('pgsql');
      while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
         fclose($Dial);
      }
      $Bob = $Database->query("SELECT 'bob' AS v");
      $Large = $Database->query('SELECT $1::text AS v', [$large]);
      $Lost = $Database->query("SELECT 'lost' AS v");
      foreach ([$Bob, $Large, $Lost] as $Operation) {
         $Database->advance($Operation);
      }
      $writing = $Large->write !== '';
      $Expire($Large);
      fclose($peer);
      $New = null;
      $wire = '';
      $audit = null;
      $Handler = static function () use ($Database, $Accept, $Finish, $Read, &$New, &$audit): void {
         $Audit = $Database->query("SELECT 'audit' AS v");
         $Database->advance($Audit);
         $New = $Accept($Audit);
         if ($New === false) {
            throw new RuntimeException('The listener\'s query opened no session.');
         }
         stream_set_blocking($New, false);
         for ($turn = 0; $turn < 2_000 && $Audit->finished === false; $turn++) {
            $Finish('pgsql', $Database, $New, $Audit);
            usleep(500);
         }
         $audit = $Read($Audit);
      };
      $connected = [];
      $Connect = static function () use (&$connected): void {
         $connected[] = Announcements::$held;
      };
      Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
      Emitter::$Instance->listen(Events::Connected, $Connect);
      try {
         for ($turn = 0; $turn < 50 && $Lost->finished === false; $turn++) {
            $Database->advance($Lost);
         }
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
         Emitter::$Instance->forget(Events::Connected, $Connect);
      }
      $answers = [];
      foreach (['alice', 'carol'] as $name) {
         $Operation = $Database->query("SELECT '{$name}' AS v");
         for ($turn = 0; $turn < 2_000 && $Operation->finished === false; $turn++) {
            $Finish('pgsql', $Database, $New, $Operation);
            usleep(500);
         }
         $answers[] = $Read($Operation);
      }
      $state = json_encode([$writing, $Bob->error, $Lost->error, $audit, $answers, $connected, $Database->Pool->created]);
      yield assert(
         assertion: $writing
            && $connected === [0]
            && $Bob->error !== null
            && $Lost->error !== null
            && $audit === 'audit'
            && $answers === ['alice', 'carol']
            && $Database->Pool->created === 1,
         description: "pgsql: a statement waiting behind a lost batch never reaches the next session: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($New);

      // # An awaiter that does not schedule itself but asks and waits on the spot, with the answers of
      //   two others in the same read
      foreach (['pgsql', 'mysql', 'redis'] as $driver) {
         [$Database, $peer] = $Open($driver);
         $Asked = [];
         foreach (['alice', 'bob', 'carol'] as $name) {
            $Asked[$name] = $Ask($Database, $name);
         }
         $nested = null;
         $Asked['alice']->Waker = static function () use ($driver, $Database, $peer, $Ask, $Finish, $Read, &$nested): void {
            $Nested = $Ask($Database, 'nested');
            $Finish($driver, $Database, $peer, $Nested);
            $nested = $Read($Nested);
         };
         foreach ($Asked as $Operation) {
            $Database->advance($Operation);
         }
         $answers = [];
         foreach ($Asked as $Operation) {
            $Finish($driver, $Database, $peer, $Operation);
            $answers[] = $Read($Operation);
         }
         $state = json_encode([$answers, $nested, count($Database->Pool->idle)]);
         yield assert(
            assertion: $answers === ['alice', 'bob', 'carol'] && $nested === 'nested' && count($Database->Pool->idle) === 1,
            description: "{$driver}: an awaiter that waits on the spot moves no answer: {$state}"
         );
         $Database->Connection->disconnect();
         fclose($peer);
      }

      // # The session dies under its callers: what an awaiter asks at that moment is never lent the
      //   dying session, and the driver it gets is the one its connection keeps
      foreach (['pgsql', 'mysql', 'redis'] as $driver) {
         [$Database, $peer] = $Open($driver);
         $One = $Ask($Database, 'one');
         $Two = $Ask($Database, 'two');
         $Unsent = $Ask($Database, 'unsent');
         $Database->advance($One);
         $Database->advance($Two);
         $Dying = $Database->Connection->Protocol;
         $Asked = [];
         $open = null;
         $Pool = $Database->Pool;
         $Two->Waker = static function () use ($Ask, $Database, $Unsent, &$Asked, &$open): void {
            $Database->advance($Unsent);
            $open = $Database->Connection->socket !== null;
            $Asked[] = $Ask($Database, 'audit');
         };
         fclose($peer);
         for ($turn = 0; $turn < 50 && $One->finished === false; $turn++) {
            $Database->advance($One);
         }
         $Asked[] = $Ask($Database, 'next');
         $drivers = [];
         foreach ($Asked as $Operation) {
            $Pool->advance($Operation);
            $drivers[] = $Operation->Protocol !== $Dying
               && ($Operation->Connection === null || $Operation->Connection->Protocol === $Operation->Protocol);
         }
         $state = json_encode([$One->error, $Two->error, $Unsent->error, $open, $drivers, $Asked[0]->error, $Pool->created]);
         yield assert(
            assertion: $One->error !== null
               && $Two->error !== null
               && preg_match('/^\w+ connection was torn down before the (query|command) was sent\.$/', (string) $Unsent->error) === 1
               && $open === false
               && $drivers === [true, true]
               && $Asked[0]->error === null
               && $Pool->created === 1,
            description: "{$driver}: a session is ended before what was on it fails: {$state}"
         );
         $Database->Connection->disconnect();
         foreach ($Asked as $Operation) {
            $Operation->Connection?->disconnect();
         }
      }

      // # A statement withdrawn while the server runs it leaves its session draining. A listener is
      //   not lent that one: it would wait for the very statement nobody wants. It dials while there is
      //   room; without room a blocking wait is refused at once, one that comes back is served there, and
      //   one waited for once nobody is being told waits as any other
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach (['room', 'no room, blocking', 'no room, coming back', 'no room, waited for later'] as $case) {
            [$Database, $peer] = $Open($driver, $case === 'room' ? 2 : 1);
            $Slow = $Database->query("SELECT 'slow' AS v");
            $Database->advance($Slow);
            $Session = $Slow->Connection;
            $Audit = null;
            $refused = null;
            $lent = null;
            $back = null;
            $Handler = static function () use ($Database, $case, $Session, &$Audit, &$refused, &$lent, &$back): void {
               $Audit = new SQL\Operation(null, "SELECT 'audit' AS v", timeout: $case === 'no room, waited for later' ? 0.05 : 30.0);
               $Database->Pool->assign($Audit);
               $lent = $Audit->Connection === $Session;
               if ($case === 'no room, coming back') {
                  $Database->advance($Audit);
                  $back = $Audit->Connection === $Session;
               }
               if ($case === 'no room, blocking') {
                  try {
                     $Database->await($Audit);
                  }
                  catch (RuntimeException $Exception) {
                     $refused = $Exception->getMessage();
                  }
               }
            };
            Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
            try {
               $Database->Pool->withdraw($Slow);
            }
            finally {
               Emitter::$Instance->forget(Events::Failed, $Handler);
            }
            $detached = $Session->Protocol?->detached;
            $kept = $case !== 'room' || ($Audit->Connection !== null && $Audit->Connection !== $Session);
            if ($case === 'no room, coming back') {
               $Finish($driver, $Database, $peer, $Audit);
            }
            if ($case === 'no room, waited for later') {
               try {
                  $Database->await($Audit);
               }
               catch (RuntimeException $Exception) {
                  $refused = $Exception->getMessage();
               }
            }
            $parked = count($Database->Pool->pending);
            // ! Whoever is told nothing is still served there before a dial
            $Next = $Database->query("SELECT 'next' AS v");
            $state = json_encode([$detached, $lent, $back, $refused, $parked, $Audit->state->name, $Audit->error, $Next->Connection === $Session]);
            yield assert(
               assertion: $lent === false
                  && $kept
                  && $back === ($case === 'no room, coming back' ? true : null)
                  && $parked === 0
                  && $refused === match ($case) {
                     'no room, blocking' => 'Database pool has no capacity for the operation.',
                     'no room, waited for later' => 'Database operation timed out after 0.05 seconds.',
                     default => null
                  }
                  && ($case !== 'no room, coming back' || $Read($Audit) === 'audit')
                  && ($case === 'no room, waited for later' || $Next->Connection === $Session),
               description: "{$driver}: a listener is not lent the session of a withdrawn statement, {$case}: {$state}"
            );
            $Session->disconnect();
            $Audit->Connection?->disconnect();
            fclose($peer);
         }
      }

      // # An operation that already waited for a session is no listener's query, although a listener's
      //   own call frees the slot: it is served there, draining or not
      [$Database, $peer] = $Open('pgsql');
      $Slow = $Database->query("SELECT 'slow' AS v");
      $Database->advance($Slow);
      $Begin = null;
      $audit = null;
      $detached = null;
      $Handler = static function () use ($Database, $peer, $Reply, $Read, &$Begin, &$audit, &$detached): void {
         $Audit = $Database->query("SELECT 'audit' AS v");
         // ! Lent the draining session, then written on it
         $Database->advance($Audit);
         $Database->advance($Audit);
         $Behind = $Database->query("SELECT 'behind' AS v");
         $Database->advance($Behind);
         $Begin = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
         $Begin->lock = true;
         $Database->Pool->assign($Begin);
         $Database->Pool->withdraw($Behind);
         fwrite($peer, "{$Reply('pgsql', 'slow')}{$Reply('pgsql', '')}{$Reply('pgsql', 'audit')}");
         $Database->advance($Audit);
         $audit = $Read($Audit);
         $detached = $Database->Connection->Protocol?->detached;
      };
      Emitter::$Instance->listen(Events::Failed, $Handler, once: true);
      try {
         $Database->Pool->withdraw($Slow);
      }
      finally {
         Emitter::$Instance->forget(Events::Failed, $Handler);
      }
      $state = json_encode([$audit, $detached, $Begin->state->name, count($Database->Pool->pending)]);
      yield assert(
         assertion: $audit === 'audit' && $detached === true && $Begin->Connection === $Database->Connection && $Database->Pool->pending === [],
         description: "pgsql: a parked operation is served by the slot a listener's call freed: {$state}"
      );
      $Database->Connection->disconnect();
      fclose($peer);

      // # A listener of `Connected` prepares the session through its driver: what it sends goes before
      //   the statement the session was opened for. What waits for the pool call still waits, and
      //   nobody is lent the session before the listener returns: it is not prepared yet
      while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
         fclose($Dial);
      }
      $Greet = static function ($peer): void {
         // ! Protocol 10, thread 7, no TLS, the native plugin; the password is empty
         $capabilities = 0x0000_0200 | 0x0000_8000 | 0x0008_0000;
         $greeting = "\x0A8.4.2\0" . pack('V', 7) . "ABCDEFGH\0" . pack('v', $capabilities & 0xFFFF)
            . "\xFF" . pack('v', 2) . pack('v', $capabilities >> 16) . chr(21) . str_repeat("\0", 10)
            . "IJKLMNOPQRST\0mysql_native_password\0";
         fwrite($peer, substr(pack('V', strlen($greeting)), 0, 3) . "\0{$greeting}");
      };
      foreach (['pgsql', 'mysql'] as $driver) {
         [$Database, $peer] = $Open($driver);
         $Database->Connection->disconnect();
         fclose($peer);
         $held = null;
         $Setup = null;
         $Other = null;
         $lent = null;
         $Handler = static function ($Emission) use ($Database, &$held, &$Setup, &$Other, &$lent): void {
            $held = Announcements::$held;
            $Other = $Database->query("SELECT 'other' AS v");
            $lent = $Other->Connection !== null;
            $Protocol = $Emission->payload[0]->Protocol;
            $Setup = $Protocol->query("SELECT 'setup' AS v");
            $Protocol->advance($Setup);
         };
         Emitter::$Instance->listen(Events::Connected, $Handler);
         try {
            $First = $Database->query("SELECT 'first' AS v");
            $Database->advance($First);
            $peer = $Accept($First);
            if ($peer === false) {
               throw new RuntimeException('The pool opened no session.');
            }
            stream_set_blocking($peer, false);
            $driver === 'mysql' && $Greet($peer);
            $wire = '';
            $shaken = $driver === 'pgsql';
            for ($turn = 0; $turn < 5_000 && $First->finished === false; $turn++) {
               $Database->advance($First);
               $bytes = $Serve($driver, $peer);
               $wire = "{$wire}{$bytes}";
               if ($shaken === false && $bytes !== '') {
                  $shaken = true;
                  fwrite($peer, "\x07\0\0\x02\0\0\0\x02\0\0\0");
               }
               $bytes === '' && usleep(200);
            }
         }
         finally {
            Emitter::$Instance->forget(Events::Connected, $Handler);
         }
         $Finish($driver, $Database, $peer, $Other);
         $setup = strpos($wire, "SELECT 'setup'");
         $first = strpos($wire, "SELECT 'first'");
         $state = json_encode([$held, $lent, $setup, $first, $Read($Setup), $Read($First), $Read($Other), Announcements::$held]);
         yield assert(
            assertion: $held === 0
               && $setup !== false
               && $first !== false
               && $setup < $first
               && $Read($Setup) === 'setup'
               && $Read($First) === 'first'
               && $lent === false
               && $Read($Other) === 'other'
               && Announcements::$held === 0,
            description: "{$driver}: a session is prepared before its first statement: {$state}"
         );
         $Database->Connection->disconnect();
         fclose($peer);
      }

      // # A listener of `Connected` may wait for what it asks through the pool too, by any of its ways,
      //   a statement the server refuses included: what it read settles that statement and not the
      //   session, which still belongs to the operation it is being opened for. Sent with nothing to
      //   wait for, a statement nobody reads does not hold the slot of a caller that leaves. A caller
      //   whose deadline passes meanwhile sends nothing, and the session serves the next one. A
      //   replica's session is prepared the same way, waited for through the primary's pool
      $ways = ['await', 'await, on a replica', 'wait', 'advance', 'pinned', 'left', 'late', 'late, unread'];
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach ($ways as $way) {
            [$Database, $peer] = $Open($driver, replica: $way === 'await, on a replica');
            $Database->Connection->disconnect();
            fclose($peer);
            $peer = null;
            $First = null;
            $heard = 0;
            $read = [];
            $Handler = static function ($Emission) use (
               $driver, $way, $Database, $Serve, $Read, $Expire, &$peer, &$First, &$heard, &$read
            ): void {
               $heard++;
               $Connection = $Emission->payload[0];
               $Protocol = $Connection->Protocol;
               $statements = $way === 'late' ? [] : ["SELECT 'bad' AS v", "SELECT 'setup' AS v"];
               foreach ($statements as $SQL) {
                  if ($way === 'pinned') {
                     $Asked = new SQL\Operation($Connection, $SQL, timeout: 5.0);
                     $Database->Pool->assign($Asked);
                  }
                  else {
                     $Asked = $Protocol->query($SQL);
                  }
                  $Protocol->advance($Asked);
                  if ($way === 'left' || $way === 'late, unread') {
                     break;
                  }
                  // ! Answered before the wait, which holds everybody up
                  for ($turn = 0; $turn < 500 && $Serve($driver, $peer) === ''; $turn++) {
                     usleep(200);
                  }
                  try {
                     if ($way === 'wait') {
                        $Database->Pool->wait($Asked);
                     }
                     else if ($way === 'advance') {
                        for ($turn = 0; $turn < 500 && $Asked->finished === false; $turn++) {
                           $Database->advance($Asked);
                           $Asked->finished || usleep(200);
                        }
                     }
                     else {
                        $Database->await($Asked);
                     }
                  }
                  catch (RuntimeException) {
                     // Read below
                  }
                  $read[] = $Read($Asked);
               }
               str_starts_with($way, 'late') && $Expire($First);
            };
            Emitter::$Instance->listen(Events::Connected, $Handler);
            try {
               $First = $Database->query("SELECT 'first' AS v");
               $Database->advance($First);
               $peer = $Accept($First);
               if ($peer === false) {
                  throw new RuntimeException('The pool opened no session.');
               }
               stream_set_blocking($peer, false);
               $driver === 'mysql' && $Greet($peer);
               $Bob = $Database->query("SELECT 'bob' AS v");
               $shaken = $driver === 'pgsql';
               for ($turn = 0; $turn < 5_000 && $heard < 2 && ($First->finished && $Bob->finished) === false; $turn++) {
                  $bytes = $Serve($driver, $peer);
                  if ($shaken === false && $bytes !== '') {
                     $shaken = true;
                     fwrite($peer, "\x07\0\0\x02\0\0\0\x02\0\0\0");
                  }
                  $bytes === '' && usleep(200);
                  $Database->advance($First);
                  if ($heard > 0 && $way === 'left') {
                     $Database->Pool->withdraw($First);
                  }
                  $Database->advance($Bob);
               }
            }
            finally {
               Emitter::$Instance->forget(Events::Connected, $Handler);
            }
            $Last = $Database->query("SELECT 'last' AS v");
            $Finish($driver, $Database, $peer, $Last);
            // ! The replica's own, where a read goes
            $Pool = $First->Pool;
            $books = [$Pool->created, count($Pool->idle), count($Pool->busy), count($Pool->pending), Announcements::$held];
            $refused = $driver === 'pgsql' ? 'no such column' : '1054: no such column';
            $state = json_encode([$heard, $read, $Read($First), $Read($Bob), $Read($Last), $books]);
            yield assert(
               assertion: $heard === 1
                  && $read === (in_array($way, ['left', 'late', 'late, unread'], true) ? [] : [$refused, 'setup'])
                  && match ($way) {
                     'left' => str_contains((string) $First->error, 'was withdrawn'),
                     'late', 'late, unread' => str_contains((string) $First->error, 'timed out'),
                     default => $Read($First) === 'first'
                  }
                  && $Read($Bob) === 'bob'
                  && $Read($Last) === 'last'
                  && $books === [1, 1, 0, 0, 0]
                  && ($Pool === $Database->Pool) === ($way !== 'await, on a replica'),
               description: "{$driver}: the session a listener prepares serves whoever comes, {$way}: {$state}"
            );
            $Last->Connection?->disconnect();
            fclose($peer);
            while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
               fclose($Dial);
            }
         }
      }

      // ! When each slot held for a statement nobody waits for comes back
      $Quarantine = new ReflectionProperty(Pool::class, 'quarantine');

      // # A client that leaves while its session is dialled or authenticated frees the slot at once:
      //   no statement runs there
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach (['dialled', 'authenticated'] as $stage) {
            [$Database, $peer] = $Open($driver);
            $Database->Connection->disconnect();
            fclose($peer);
            $peer = null;
            $First = $Database->query("SELECT 'first' AS v");
            $Database->advance($First);
            if ($stage === 'authenticated') {
               $peer = $Accept($First);
               if ($peer === false) {
                  throw new RuntimeException('The pool opened no session.');
               }
               $driver === 'mysql' && $Greet($peer);
               for ($turn = 0; $turn < 5_000 && $First->state !== OperationStates::Authenticating; $turn++) {
                  $Database->advance($First);
                  usleep(200);
               }
            }
            $at = $First->state;
            $Pool = $Database->Pool;
            $Pool->withdraw($First);
            $books = [$Pool->created, count($Pool->idle), count($Pool->busy), count($Quarantine->getValue($Pool))];
            $Next = $Database->query("SELECT 'next' AS v");
            $state = json_encode([$at->name, $books, $Next->state->name]);
            yield assert(
               assertion: $at === ($stage === 'dialled' ? OperationStates::Connecting : OperationStates::Authenticating)
                  && $books === [0, 0, 0, 0]
                  && $Next->Connection === $Database->Connection,
               description: "{$driver}: a session left while it is {$stage} holds no slot: {$state}"
            );
            $Database->Connection->disconnect();
            $peer === null || fclose($peer);
            while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
               fclose($Dial);
            }
         }
      }

      // # Another operation pinned to a session still being opened writes nothing into its handshake,
      //   whose last answer it would take for its own. It waits: then both read their own rows. Given
      //   up, the first one ends the session and the second one with it, which never runs inside the
      //   transaction the next caller opens on that connection. Dropped by its caller, the first one
      //   opens nothing any more: the second one opens the session anew, a listener that waits through
      //   the pool included
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach (['dialled', 'authenticated'] as $stage) {
            foreach (['goes on', 'is given up', 'is dropped', 'is dropped, a BEGIN', 'is dropped, with a listener'] as $how) {
               [$Database, $peer] = $Open($driver);
               $Database->Connection->disconnect();
               fclose($peer);
               $Pool = $Database->Pool;
               $begins = str_ends_with($how, 'BEGIN');
               $First = new SQL\Operation(null, $begins ? 'BEGIN' : "SELECT 'first' AS v", timeout: 60.0);
               $First->lock = $begins;
               $Pool->assign($First);
               $Database->advance($First);
               $peer = $Accept($First);
               if ($peer === false) {
                  throw new RuntimeException('The pool opened no session.');
               }
               stream_set_blocking($peer, false);
               $driver === 'mysql' && $Greet($peer);
               for ($turn = 0; $turn < 5_000 && $stage === 'authenticated' && $First->state !== OperationStates::Authenticating; $turn++) {
                  $Database->advance($First);
                  usleep(200);
               }
               $at = $First->state;
               $Pinned = new SQL\Operation($Database->Connection, "SELECT 'pinned' AS v", timeout: 60.0);
               $Pool->assign($Pinned);
               $Database->advance($Pinned);
               $Other = new SQL\Operation($Database->Connection, "SELECT 'other' AS v", timeout: 60.0);
               $Pool->assign($Other);
               $waited = $Pinned->state === OperationStates::Pending && $Pinned->Connection?->Protocol !== null
                  && count($Pool->pending) === 2;
               $first = $how === 'goes on' ? 'first' : null;
               $books = [];
               $Next = null;
               if ($how === 'is given up') {
                  $Pool->withdraw($First);
                  $books = [$Pool->created, count($Pool->idle), count($Pool->busy), count($Pool->pending)];
                  $Next = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
                  $Next->lock = true;
                  $Pool->assign($Next);
                  $Database->advance($Pinned);
               }
               else if ($how !== 'goes on') {
                  $First = null;
                  gc_collect_cycles();
                  // ! Placed, then dialled
                  $Database->advance($Pinned);
                  $Database->advance($Pinned);
                  fclose($peer);
                  $peer = $Accept($Pinned);
                  if ($peer === false) {
                     throw new RuntimeException('The pinned operation opened no session.');
                  }
                  stream_set_blocking($peer, false);
                  $driver === 'mysql' && $Greet($peer);
               }
               $setup = null;
               $Handler = static function ($Emission) use ($driver, $Database, $Serve, $Read, &$peer, &$setup): void {
                  $Asked = $Emission->payload[0]->Protocol->query("SELECT 'setup' AS v");
                  $Emission->payload[0]->Protocol->advance($Asked);
                  for ($turn = 0; $turn < 500 && $Serve($driver, $peer) === ''; $turn++) {
                     usleep(200);
                  }
                  $Database->await($Asked);
                  $setup = $Read($Asked);
               };
               $listened = $how === 'is dropped, with a listener';
               $listened && Emitter::$Instance->listen(Events::Connected, $Handler);
               try {
                  $shaken = $driver === 'pgsql';
                  for ($turn = 0; $turn < 5_000 && ($Pinned->finished && $Other->finished && $First?->finished !== false) === false; $turn++) {
                     $bytes = $Serve($driver, $peer);
                     if ($shaken === false && $bytes !== '') {
                        $shaken = true;
                        fwrite($peer, "\x07\0\0\x02\0\0\0\x02\0\0\0");
                     }
                     $bytes === '' && usleep(200);
                     $Database->advance($Pinned);
                     $Database->advance($Other);
                     $First === null || $Database->advance($First);
                  }
               }
               finally {
                  $listened && Emitter::$Instance->forget(Events::Connected, $Handler);
               }
               if ($Next === null) {
                  $Last = $Database->query("SELECT 'last' AS v");
                  $Finish($driver, $Database, $peer, $Last);
                  $last = $Read($Last);
                  $books = [$Pool->created, count($Pool->idle), count($Pool->busy), count($Pool->pending)];
               }
               else {
                  $last = $Next->Connection === $Database->Connection ? 'last' : null;
               }
               $lost = 'Database operation lost the connection it was pinned to.';
               $state = json_encode([$at->name, $waited, $Read($First), $Read($Pinned), $Read($Other), $setup, $last, $books]);
               yield assert(
                  assertion: $at === ($stage === 'dialled' ? OperationStates::Connecting : OperationStates::Authenticating)
                     && $waited
                     && ($first === null || $Read($First) === $first)
                     && $Read($Pinned) === ($Next === null ? 'pinned' : $lost)
                     && $Read($Other) === ($Next === null ? 'other' : $lost)
                     && $setup === ($listened ? 'setup' : null)
                     && $last === 'last'
                     && $books === ($Next === null ? [1, 1, 0, 0] : [0, 0, 0, 0]),
                  description: "{$driver}: an operation pinned to a session being {$stage} when the first one {$how}: {$state}"
               );
               $Database->Connection->disconnect();
               fclose($peer);
               while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
                  fclose($Dial);
               }
            }
         }
      }

      // # The listener waits for something, and meanwhile the operation it opened the session for is
      //   given up: the connection carries another handshake when the listener returns, which nobody
      //   may take for a session that is ready. An answer the listener read changes nothing: the session
      //   is not ready before it returns. A statement it still waits for ends with that session, and
      //   never reads the next one. The server still runs that statement: whether the listener waits
      //   for it by itself or gives it up as its client leaves, and whatever the session was opened
      //   for, the slot is held once, for one second, and then serves the next caller. Lost with
      //   nobody behind it, the operation fails, and counts against a replica. An answer read through
      //   the pool lends the session to nobody. Operations pinned to it from the start, which wait
      //   for it, end with it: they never wait for the next one
      $cases = [
         'given up', 'given up after an answer', 'given up after an answer through the pool',
         'given up before an answer', 'given up before a pinned answer', 'left before an answer',
         'left before a pinned answer', 'left before a pinned answer by a BEGIN', 'lost'
      ];
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach ($cases as $how) {
            $shared = $how === 'given up after an answer through the pool';
            $pinned = str_contains($how, 'pinned');
            [$Database, $peer] = $Open($driver, $shared ? 2 : 1);
            $Database->Connection->disconnect();
            fclose($peer);
            $Asked = null;
            $Handler = static function ($Emission) use ($how, $shared, $pinned, $Database, &$Asked): void {
               $Protocol = $Emission->payload[0]->Protocol;
               // ! Nobody answers the second one
               $statements = match ($how) {
                  'given up', 'lost' => [],
                  'given up after an answer',
                  'given up after an answer through the pool' => ["SELECT 'setup' AS v" => null],
                  default => ["SELECT 'setup' AS v" => null, "SELECT 'unanswered'" => 'listener']
               };
               foreach ($statements as $SQL => $told) {
                  if ($pinned) {
                     $Asked = new SQL\Operation($Emission->payload[0], $SQL, timeout: 60.0);
                     $Database->Pool->assign($Asked);
                  }
                  else {
                     $Asked = $Protocol->query($SQL);
                  }
                  $Protocol->advance($Asked);
                  try {
                     while ($Asked->finished === false) {
                        Fiber::suspend($told);
                        $shared ? $Database->advance($Asked) : $Protocol->advance($Asked);
                     }
                  }
                  finally {
                     // ! As every wait that gives control back does when its Fiber is destroyed
                     $pinned && $Database->Pool->withdraw($Asked);
                  }
               }
               if (count($statements) < 2) {
                  Fiber::suspend('listener');
               }
            };
            Emitter::$Instance->listen(Events::Connected, $Handler, once: true);
            try {
               $begins = str_ends_with($how, 'BEGIN');
               $First = new SQL\Operation(null, $begins ? 'BEGIN' : "SELECT 'first' AS v", timeout: 60.0);
               $First->lock = $begins;
               $Database->Pool->assign($First);
               $Database->advance($First);
               $Waiting = new SQL\Operation($Database->Connection, "SELECT 'waiting' AS v", timeout: 60.0);
               $Database->Pool->assign($Waiting);
               $Another = new SQL\Operation($Database->Connection, "SELECT 'another' AS v", timeout: 60.0);
               $Database->Pool->assign($Another);
               $peer = $Accept($First);
               if ($peer === false) {
                  throw new RuntimeException('The pool opened no session.');
               }
               stream_set_blocking($peer, false);
               $driver === 'mysql' && $Greet($peer);
               $Fiber = new Fiber(static function () use ($Database, $First): void {
                  while ($First->finished === false) {
                     $Database->advance($First);
                     $First->finished || Fiber::suspend();
                  }
               });
               $told = $Fiber->start();
               $shaken = $driver === 'pgsql';
               for ($turn = 0; $turn < 5_000 && $told !== 'listener'; $turn++) {
                  $bytes = $Serve($driver, $peer);
                  if ($shaken === false && $bytes !== '') {
                     $shaken = true;
                     fwrite($peer, "\x07\0\0\x02\0\0\0\x02\0\0\0");
                  }
                  $bytes === '' && usleep(200);
                  $told = $Fiber->resume();
               }
            }
            finally {
               Emitter::$Instance->forget(Events::Connected, $Handler);
            }
            // ! Asked between two statements of the listener
            $lent = false;
            if ($shared) {
               $Pool = $Database->Pool;
               $Other = $Database->query("SELECT 'other' AS v");
               $lent = $Other->Connection === $Database->Connection
                  || $Pool->idle !== []
                  || in_array($Database->Connection, $Pool->busy, true) === false;
               $Pool->withdraw($Other);
            }
            $Next = null;
            $slots = [];
            $parked = false;
            $since = 0.0;
            $now = 0.0;
            if ($how === 'lost') {
               $Database->Connection->disconnect();
            }
            else {
               if (str_starts_with($how, 'left')) {
                  $Fiber = null;
                  gc_collect_cycles();
               }
               $since = microtime(true);
               $Database->Pool->withdraw($First);
               $now = microtime(true);
               $slots = $Quarantine->getValue($Database->Pool);
               // ! A BEGIN shares a session with nobody
               $Next = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
               $Next->lock = true;
               $Database->Pool->assign($Next);
               $parked = $Next->Connection === null;
               // @ The hold passes — moved there, never waited out
               $Quarantine->setValue($Database->Pool, array_map(static fn (float $until): float => $until - 1.0, $slots));
               $Database->advance($Next);
               $Database->advance($Next);
            }
            $before = $Database->Connection->state;
            for ($turn = 0; $turn < 50 && $Fiber?->isTerminated() === false; $turn++) {
               $Fiber->resume();
            }
            $after = $Database->Connection->state;
            $waiting = in_array($Waiting, $Database->Pool->pending, true) || in_array($Another, $Database->Pool->pending, true)
               ? 'still parked'
               : $Read($Waiting);
            $asked = match ($how) {
               'given up', 'lost' => null,
               'given up after an answer', 'given up after an answer through the pool' => 'setup',
               'left before a pinned answer',
               'left before a pinned answer by a BEGIN' => 'Database operation was withdrawn: its caller stopped waiting.',
               default => 'Database connection was closed before it was ready.'
            };
            // ! A statement of the listener was still unanswered
            $running = str_contains($how, 'before');
            $held = count($slots) === 1 && $parked && end($slots) >= $since + 1.0 && end($slots) <= $now + 1.0;
            $state = json_encode([$told, $lent, count($slots), $parked, $before->name, $after->name, $First->state->name, $First->error, $Read($Asked), $First->quarantine, $waiting]);
            yield assert(
               assertion: $told === 'listener'
                  && $lent === false
                  && ($running ? $held : $slots === [] && $parked === false)
                  && $after === $before
                  && $after !== ConnectionStates::Ready
                  && ($Next === null || $Next->Connection === $Database->Connection)
                  && $First->state === OperationStates::Failed
                  && $First->quarantine === ($how === 'lost')
                  && $Read($Asked) === $asked
                  && $waiting === 'Database operation lost the connection it was pinned to.'
                  && preg_match(
                     $how === 'lost' ? '/^\w+ connection was torn down before the query was sent\.$/' : '/was withdrawn/',
                     (string) $First->error
                  ) === 1,
               description: "{$driver}: a session {$how} while a listener prepared it is not taken for the next one: {$state}"
            );
            $Database->Connection->disconnect();
            fclose($peer);
            while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
               fclose($Dial);
            }
         }
      }

      // # What a waiting pin is owed. A BEGIN that parked first is not lent the session before it, or
      //   the pinned statement would run inside that transaction. Withdrawn while the first one's
      //   statement runs, it leaves that session busy: the next caller opens its own. With a fallback
      //   pool, it runs there when the opening is given up
      foreach (['pgsql', 'mysql'] as $driver) {
         foreach (['a BEGIN parked first', 'withdrawn', 'a fallback'] as $what) {
            [$Database, $peer] = $Open($driver, $what === 'withdrawn' ? 2 : 1);
            [$Fallback, $answerer] = $Open($driver);
            $Database->Connection->disconnect();
            fclose($peer);
            $Pool = $Database->Pool;
            $First = $Database->query("SELECT 'first' AS v");
            $Database->advance($First);
            $peer = $Accept($First);
            if ($peer === false) {
               throw new RuntimeException('The pool opened no session.');
            }
            stream_set_blocking($peer, false);
            $driver === 'mysql' && $Greet($peer);
            $Begin = new SQL\Operation(null, 'BEGIN', timeout: 60.0);
            $Begin->lock = true;
            $what === 'a BEGIN parked first' && $Pool->assign($Begin);
            $Pinned = new SQL\Operation($Database->Connection, "SELECT 'pinned' AS v", timeout: 60.0);
            $Pinned->FallbackPool = $what === 'a fallback' ? $Fallback->Pool : null;
            $Pool->assign($Pinned);
            // @ Only the first one goes on
            $shaken = false;
            for ($turn = 0; $turn < 5_000 && $what !== 'a fallback' && $First->finished === false; $turn++) {
               $bytes = '';
               if ($shaken === false || $what !== 'withdrawn') {
                  $bytes = $Serve($driver, $peer);
               }
               if ($shaken === false && $bytes !== '') {
                  $shaken = true;
                  $driver === 'mysql' && fwrite($peer, "\x07\0\0\x02\0\0\0\x02\0\0\0");
               }
               $Database->advance($First);
               if ($what === 'withdrawn' && $First->state === OperationStates::Reading && $Database->Connection->state === ConnectionStates::Ready) {
                  break;
               }
               $bytes === '' && usleep(200);
            }
            $right = false;
            if ($what === 'a BEGIN parked first') {
               $right = $Read($First) === 'first' && $Pinned->Protocol !== null && $Begin->Connection === null;
               $Finish($driver, $Database, $peer, $Pinned);
               $right = $right && $Read($Pinned) === 'pinned' && $Begin->Connection === $Database->Connection;
            }
            else if ($what === 'withdrawn') {
               $waited = $Pinned->state === OperationStates::Pending;
               $Pool->withdraw($Pinned);
               $Next = $Database->query("SELECT 'next' AS v");
               $right = $waited && $First->finished === false && count($Pool->busy) === 2 && $Next->Connection !== $First->Connection;
            }
            else {
               $Pool->withdraw($First);
               $Finish($driver, $Database, $answerer, $Pinned);
               $right = $Pinned->fallback && $Read($Pinned) === 'pinned';
            }
            $state = json_encode([
               $Read($First), $Read($Pinned), $Pinned->state->name, $Begin->state->name,
               $Pool->created, count($Pool->idle), count($Pool->busy)
            ]);
            yield assert(
               assertion: $right,
               description: "{$driver}: what an operation waiting for a session is owed, {$what}: {$state}"
            );
            $Database->Connection->disconnect();
            fclose($peer);
            fclose($answerer);
            while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
               fclose($Dial);
            }
         }
      }

      // # Pinned before the first one dials, there is nothing to wait for yet: refused at once, and the
      //   first one keeps its slot
      [$Database, $peer] = $Open('pgsql');
      $Database->Connection->disconnect();
      fclose($peer);
      $First = $Database->query("SELECT 'first' AS v");
      $Pinned = new SQL\Operation($Database->Connection, "SELECT 'pinned' AS v", timeout: 60.0);
      $Database->Pool->assign($Pinned);
      yield assert(
         assertion: $First->state === OperationStates::Queued
            && $Pinned->error === 'Database operation lost the connection it was pinned to.'
            && $Database->Pool->pending === []
            && $Database->Pool->created === 1
            && in_array($First->Connection, $Database->Pool->busy, true),
         description: "An operation pinned to a connection nobody dialled yet is refused: {$Pinned->error}"
      );

      // # What a listener leaves on the session it prepares. The hold ends with the deadline of the
      //   operation the session was opened for, when that comes first, and lasts its second when there
      //   is none. A slow statement the listener gave up still counts when its caller times out behind
      //   it, until its own deadline: in the pool that counts the session, never in the primary's when
      //   that is a replica. A BEGIN it sent and gave up takes the session down: nobody runs
      //   inside that transaction. Left by everybody without a word, the session ends with the operation
      //   pinned to it, which opens no other one
      $Lingering = new ReflectionProperty(Pool::class, 'lingering');
      $Marks = new ReflectionProperty(Operation::class, 'deadline');
      foreach (['pgsql', 'mysql'] as $driver) {
         $cases = [
            'a short deadline', 'no deadline', 'a slow statement given up',
            'a slow statement given up on a replica', 'a BEGIN given up', 'nobody'
         ];
         foreach ($cases as $what) {
            $replica = str_ends_with($what, 'on a replica');
            [$Database, $peer] = $Open($driver, replica: $replica);
            $Database->Connection->disconnect();
            fclose($peer);
            $Pool = $Database->Pool;
            $Asked = null;
            $goes = str_contains($what, 'given up');
            $begins = $what === 'a BEGIN given up';
            $Handler = static function ($Emission) use ($what, $goes, $begins, $Database, &$Asked): void {
               $Protocol = $Emission->payload[0]->Protocol;
               $Asked = $Protocol->query(match ($what) {
                  'nobody' => "SELECT 'setup' AS v",
                  'a BEGIN given up' => 'BEGIN',
                  default => "SELECT 'unanswered'"
               });
               $Asked->lock = $begins;
               // ! Written whole
               for ($turn = 0; $turn < 5 && $Asked->state !== OperationStates::Reading; $turn++) {
                  $Protocol->advance($Asked);
               }
               if ($goes) {
                  $Database->withdraw($Asked);

                  return;
               }
               Fiber::suspend('listener');
            };
            Emitter::$Instance->listen(Events::Connected, $Handler, once: true);
            try {
               $First = $Database->query("SELECT 'first' AS v");
               $Database->advance($First);
               $Waiting = new SQL\Operation($Database->Connection, "SELECT 'waiting' AS v", timeout: 60.0);
               $what === 'nobody' && $Pool->assign($Waiting);
               $peer = $Accept($First);
               if ($peer === false) {
                  throw new RuntimeException('The pool opened no session.');
               }
               stream_set_blocking($peer, false);
               $driver === 'mysql' && $Greet($peer);
               $Fiber = new Fiber(static function () use ($Database, $First): void {
                  while ($First->finished === false) {
                     $Database->advance($First);
                     $First->finished || Fiber::suspend();
                  }
               });
               $told = $Fiber->start();
               $shaken = $driver === 'pgsql';
               for ($turn = 0; $turn < 5_000 && $told !== 'listener' && ($goes === false || $Asked === null); $turn++) {
                  $bytes = $Serve($driver, $peer);
                  if ($shaken === false && $bytes !== '') {
                     $shaken = true;
                     fwrite($peer, "\x07\0\0\x02\0\0\0\x02\0\0\0");
                  }
                  $bytes === '' && usleep(200);
                  $told = $Fiber->resume();
               }
            }
            finally {
               Emitter::$Instance->forget(Events::Connected, $Handler);
            }
            $deadline = 0.0;
            $since = microtime(true);
            if ($what === 'nobody') {
               $First = null;
               $Fiber = null;
               gc_collect_cycles();
               for ($turn = 0; $turn < 5_000 && $Waiting->finished === false; $turn++) {
                  $Database->advance($Waiting);
                  $Serve($driver, $peer) === '' && usleep(200);
               }
            }
            else if ($replica) {
               $Pool->withdraw($First);
            }
            else if ($goes) {
               $begins || $deadline = $Marks->getValue($Asked);
               $begins || $Expire($First);
               for ($turn = 0; $turn < 50 && $First->finished === false; $turn++) {
                  $Fiber->isTerminated() ? $Database->advance($First) : $Fiber->resume();
               }
            }
            else {
               $deadline = $what === 'no deadline' ? 0.0 : $since + 0.4;
               $Marks->setValue($First, $deadline);
               $Pool->withdraw($First);
            }
            $now = microtime(true);
            $slots = $Quarantine->getValue($Pool);
            $books = [$Pool->created, count($Pool->idle), count($Pool->busy), count($slots)];
            $foreign = $replica ? $Lingering->getValue($Pool) : [];
            // ? Answered or not, by how the packets arrive: its slot may be held
            $held = $what === 'nobody' ? count($slots) : (int) ($begins === false && $replica === false);
            $dialled = @stream_socket_accept($Listener, 0.0) !== false;
            $until = (float) end($slots);
            $second = $until >= $since + 1.0 && $until <= $now + 1.0;
            $state = json_encode([$books, $until - $now, $Read($First), $Read($Asked), $Read($Waiting), $dialled]);
            yield assert(
               assertion: $books === [0, 0, 0, $held]
                  && $dialled === false
                  && $foreign === []
                  && match ($what) {
                     'a short deadline', 'a slow statement given up' => $until === $deadline,
                     'no deadline' => $second,
                     'a slow statement given up on a replica' => $First->Pool !== $Pool && $Asked?->state === OperationStates::Failed,
                     'a BEGIN given up' => str_contains((string) $First->error, 'torn down before the query was sent.'),
                     'nobody' => $Waiting->finished
                  },
               description: "{$driver}: what is left on a session a listener prepares, {$what}: {$state}"
            );
            $Fiber = null;
            $Database->Connection->disconnect();
            fclose($peer);
            while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
               fclose($Dial);
            }
         }
      }

      // # SQLite opens its session as the operation is assigned: a Fiber destroyed while the listener
      //   suspends it gives the slot back, for nobody else has that operation
      $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
      $Handler = static fn () => Fiber::suspend();
      Emitter::$Instance->listen(Events::Connected, $Handler, once: true);
      try {
         $Fiber = new Fiber(static fn () => $Database->query("SELECT 'gone' AS v"));
         $Fiber->start();
         $suspended = $Fiber->isSuspended();
         unset($Fiber);
         gc_collect_cycles();
      }
      finally {
         Emitter::$Instance->forget(Events::Connected, $Handler);
      }
      $busy = count($Database->Pool->busy);
      $Bob = $Database->query("SELECT 'bob' AS v");
      $state = json_encode([$suspended, $busy, $Bob->error, $Bob->rows, Announcements::$held]);
      yield assert(
         assertion: $suspended && $busy === 0 && $Bob->error === null && ($Bob->rows[0]['v'] ?? null) === 'bob' && Announcements::$held === 0,
         description: "sqlite: a request that left while its session was prepared leaves no slot behind: {$state}"
      );

      // # A driver that runs its statement as it is assigned: connected is told before it, executed
      //   with it settled, so a listener asks the same connection
      $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
      $told = [];
      $Connect = static function ($Emission) use (&$told): void {
         $told[] = Announcements::$held;
         $told[] = $Emission->payload[0]->Protocol->query('CREATE TEMP TABLE prepared (v TEXT)')->error;
      };
      $Handler = static function ($Emission) use ($Database, &$told): void {
         // ? The listeners' own statements are executed too
         if (str_contains($Emission->payload[0]->SQL, 'bob') === false) {
            return;
         }
         $told[] = $Database->await($Database->query("SELECT 'audit' AS v"))->rows[0]['v'] ?? null;
      };
      Emitter::$Instance->listen(Events::Connected, $Connect);
      Emitter::$Instance->listen(Events::Executed, $Handler);
      try {
         $Bob = $Database->await($Database->query("SELECT 'bob' AS v, COUNT(*) AS c FROM prepared"));
      }
      finally {
         Emitter::$Instance->forget(Events::Connected, $Connect);
         Emitter::$Instance->forget(Events::Executed, $Handler);
      }
      $state = json_encode([$Bob->rows, $told]);
      yield assert(
         assertion: ($Bob->rows[0]['v'] ?? null) === 'bob' && ($Bob->rows[0]['c'] ?? null) === 0 && $told === [0, null, 'audit'],
         description: "sqlite: a listener asks the connection that just answered: {$state}"
      );

      fclose($Listener);
   }
);
