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


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function chr;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function in_array;
use function is_resource;
use function json_encode;
use function pack;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function usleep;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection\ConnectionStates;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Transaction\Events;


/**
 * Some errors are the server's last word: every PostgreSQL FATAL or PANIC, and a few MySQL codes.
 * The hang-up follows them by a millisecond or two, so a session given back meanwhile fails the
 * next operation too. The driver ends such a session on the error itself: the operation it answers
 * fails with it, and the next one is served by another session.
 *
 * The peer here says the error and stays silent, its socket open: only the error can tell.
 */
return new Test(
   description: 'Pool: a session goes with the error the server ends it with',
   test: function () {
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      if ($Listener === false) {
         throw new RuntimeException('Could not open the listener that counts new dials.');
      }
      $name = (string) stream_socket_get_name($Listener, false);
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);

      // ! One frame of each protocol
      $PG = static function (string $type, string $payload): string {
         $size = pack('N', strlen($payload) + 4);

         return "{$type}{$size}{$payload}";
      };
      $MY = static function (string $payload, int $sequence = 1): string {
         $size = substr(pack('V', strlen($payload)), 0, 3);
         $id = chr($sequence);

         return "{$size}{$id}{$payload}";
      };
      $ERR = static function (int $code, string $state, string $message) use ($MY): string {
         $errno = pack('v', $code);

         return $MY("\xFF{$errno}#{$state}{$message}");
      };
      $ready = $PG('Z', 'I');
      $done = "{$PG('C', "SELECT 0\0")}{$ready}";
      $fatal = $PG('E', "SFATAL\0VFATAL\0C57P01\0Mterminating connection due to administrator command\0\0");
      $OK = $MY("\x00\x00\x00\x02\x00\x00\x00");

      $drain = static function ($peer): string {
         $bytes = '';
         while (($chunk = (string) fread($peer, 65536)) !== '') {
            $bytes = "{$bytes}{$chunk}";
         }

         return $bytes;
      };
      // ! A session over a socket pair, already open and idle
      $Attach = static function (Connection $Connection) {
         [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($client, false);
         stream_set_blocking($peer, false);
         $Connection->attach($client);

         return $peer;
      };
      $config = static fn (string $driver): array => [
         'driver' => $driver,
         'host' => '127.0.0.1',
         'port' => $port,
         'timeout' => 60.0,
         'secure' => ['mode' => 'disable'],
         'pool' => ['min' => 0, 'max' => 1],
      ];
      // ! A pool of one, and the server's end of its session
      $Open = static function (string $driver) use ($Attach, $config): array {
         $Database = new SQL($config($driver));

         return [$Database, $Attach($Database->Connection)];
      };
      // @ Ask for one more statement: is it served by a new session, or by the old one?
      $Next = static function (SQL $Database, $peer) use ($Listener, $drain): array {
         $drain($peer);
         $Operation = $Database->query('SELECT 1');
         $Database->advance($Operation);
         $Accepted = @stream_socket_accept($Listener, $Operation->Connection?->state === ConnectionStates::Ready ? 0.0 : 1.0);
         $result = ['dialed' => $Accepted !== false, 'reused' => $drain($peer) !== '', 'error' => $Operation->error];
         $Database->Connection->disconnect();
         fclose($peer);
         if ($Accepted !== false) {
            fclose($Accepted);
         }

         return $result;
      };
      $count = static fn (Pool $Pool): array => [$Pool->created, count($Pool->idle), count($Pool->busy), count($Pool->pending)];

      // # The errors a server hangs up after, and those a statement brought on itself: no replica pays for them
      $long = 'terminating connection due to administrator command';
      $own = ['1153', '1156', '4081', '4082'];
      $endings = [
         'pgsql FATAL' => ['pgsql', $fatal, $long, '57P01'],
         'pgsql FATAL in another language' => ['pgsql', $PG('E', "S\u{412}\u{410}\u{416}\u{41D}\u{41E}\0VFATAL\0C57P05\0Mbye\0\0"), 'bye', '57P05'],
         'pgsql FATAL of a server that sends one severity' => ['pgsql', $PG('E', "SFATAL\0C57P01\0Mbye\0\0"), 'bye', '57P01'],
         'pgsql FATAL with the SQLSTATE of a retry' => ['pgsql', $PG('E', "SFATAL\0VFATAL\0C40001\0Mbye\0\0"), 'bye', '40001'],
         'pgsql PANIC' => ['pgsql', $PG('E', "SPANIC\0VPANIC\0CXX000\0Mbye\0\0"), 'bye', 'XX000'],
         'mysql 1053' => ['mysql', $ERR(1053, '08S01', 'bye'), '1053: bye', '1053'],
         'mysql 1153' => ['mysql', $ERR(1153, '08S01', 'bye'), '1153: bye', '1153'],
         'mysql 1156' => ['mysql', $ERR(1156, '08S01', 'bye'), '1156: bye', '1156'],
         'mysql 1927' => ['mysql', $ERR(1927, '70100', 'bye'), '1927: bye', '1927'],
         'mysql 4031' => ['mysql', $ERR(4031, 'HY000', 'bye'), '4031: bye', '4031'],
         'mysql 4081' => ['mysql', $ERR(4081, 'HY000', 'bye'), '4081: bye', '4081'],
         'mysql 4082' => ['mysql', $ERR(4082, 'HY000', 'bye'), '4082: bye', '4082'],
      ];
      foreach ($endings as $case => [$driver, $answer, $error, $code]) {
         foreach (['plain' => [], 'prepared' => [7]] as $form => $parameters) {
            [$Database, $peer] = $Open($driver);
            $Operation = $Database->query($parameters === [] ? 'SELECT 1' : 'SELECT $1::int', $parameters);
            $Database->advance($Operation);
            fwrite($peer, $answer);
            $Database->advance($Operation);
            $counts = $count($Database->Pool);
            $next = $Next($Database, $peer);
            yield assert(
               assertion: $Operation->error === $error
                  && $Operation->code === $code
                  && $Operation->quarantine !== in_array($code, $own, true)
                  && $counts === [0, 0, 0, 0]
                  && $next === ['dialed' => true, 'reused' => false, 'error' => null],
               description: "{$case}, {$form}: its operation fails with it and the next one gets another session: "
                  . json_encode([$Operation->error, $Operation->code, $Operation->quarantine, $counts, $next])
            );
         }
      }

      // # The errors that look like them: the session is still good
      $kept = [
         'pgsql ERROR with the SQLSTATE of a shutdown' => ['pgsql', "{$PG('E', "SERROR\0VERROR\0C57P01\0MFATAL\0\0")}{$ready}", 'FATAL'],
         'pgsql ERROR another language calls FATAL' => ['pgsql', "{$PG('E', "SFATAL\0VERROR\0C22012\0Mdivision by zero\0\0")}{$ready}", 'division by zero'],
         'mysql 1047' => ['mysql', $ERR(1047, '08S01', 'Unknown command'), '1047: Unknown command'],
         'mysql 1317' => ['mysql', $ERR(1317, '70100', 'Query execution was interrupted'), '1317: Query execution was interrupted'],
         'mysql 1644 with the SQLSTATE of a lost connection' => ['mysql', $ERR(1644, '08S01', 'mine'), '1644: mine'],
      ];
      foreach ($kept as $case => [$driver, $answer, $error]) {
         [$Database, $peer] = $Open($driver);
         $Operation = $Database->query('SELECT 1');
         $Database->advance($Operation);
         fwrite($peer, $answer);
         $Database->advance($Operation);
         $counts = $count($Database->Pool);
         $next = $Next($Database, $peer);
         yield assert(
            assertion: $Operation->error === $error
               && $Operation->quarantine === false
               && $counts === [1, 1, 0, 0]
               && $next === ['dialed' => false, 'reused' => true, 'error' => null],
            description: "{$case}: the operation fails and its session serves the next one: "
               . json_encode([$Operation->error, $counts, $next])
         );
      }

      // # Callers that share the session: the error is of one statement, the loss of all, whoever reads it
      foreach (['pgsql' => [$fatal, $long, '57P01', 'PostgreSQL'], 'mysql' => [$ERR(1053, '08S01', 'bye'), '1053: bye', '1053', 'MySQL']] as $driver => [$answer, $error, $code, $label]) {
         foreach (['its own caller', 'the other caller'] as $reader) {
            [$Database, $peer] = $Open($driver);
            $First = $Database->query('SELECT 1');
            $Second = $Database->query('SELECT 2');
            $Database->advance($First);
            $Database->advance($Second);
            fwrite($peer, $answer);
            $Database->advance($reader === 'its own caller' ? $First : $Second);
            $counts = $count($Database->Pool);
            $next = $Next($Database, $peer);
            yield assert(
               assertion: [$First->error, $First->code] === [$error, $code]
                  && [$Second->error, $Second->code] === ["{$label} socket closed.", null]
                  && $counts === [0, 0, 0, 0]
                  && $next === ['dialed' => true, 'reused' => false, 'error' => null],
               description: "{$driver}: two statements on the session, the error read by {$reader}: "
                  . json_encode([$First->error, $Second->error, $counts, $next])
            );
         }
      }

      // # A replica: a read another pool may still run is sent there by its own caller
      $big = "SELECT '" . str_repeat('x', 4_000_000) . "'";
      $reads = [
         'pgsql, both sent' => ['pgsql', $fatal, $done, 'SELECT 2'],
         'pgsql, the second half written' => ['pgsql', $fatal, $done, $big],
         'mysql' => ['mysql', $ERR(1053, '08S01', 'bye'), $OK, 'SELECT 2'],
      ];
      foreach ($reads as $case => [$driver, $answer, $served, $SQL]) {
         $Database = new SQL($config($driver) + ['replicas' => [$config($driver)]]);
         $primary = $Attach($Database->Connection);
         $peer = $Attach($Database->ReplicaPools[0]->Connection);
         $First = $Database->query('SELECT 1');
         $Second = $Database->query($SQL);
         $Database->advance($First);
         $Database->advance($Second);
         $routed = $First->Pool === $Database->ReplicaPools[0] && $Second->Pool === $Database->ReplicaPools[0];
         fwrite($peer, $answer);

         // @@ As a deferred response does: nobody advances a finished operation again
         foreach ([$First, $Second] as $Operation) {
            $asked = false;
            for ($turn = 0; $turn < 1_000 && $Operation->finished === false; $turn++) {
               $Database->advance($Operation);
               is_resource($peer) && fclose($peer);
               if ($drain($primary) !== '' && $asked === false) {
                  $asked = true;
                  fwrite($primary, $served);
               }
            }
         }
         yield assert(
            assertion: $routed
               && $First->finished && $First->error === null && $First->fallback
               && $Second->finished && $Second->error === null && $Second->fallback
               && $count($Database->ReplicaPools[0]) === [0, 0, 0, 0],
            description: "{$case}: two reads of a replica whose session ends are both answered by the primary: "
               . json_encode([$routed, $First->error, $Second->error, $count($Database->ReplicaPools[0])])
         );
         $Database->Connection->disconnect();
         fclose($primary);
      }

      // # Alone there, with the server silent behind its error: the replica's pool counts it, unless the statement brought it on
      foreach (['pgsql' => [$fatal, 1], 'mysql 1053' => [$ERR(1053, '08S01', 'bye'), 1], 'mysql 1153' => [$ERR(1153, '08S01', 'bye'), 0]] as $case => [$answer, $failures]) {
         $driver = $case === 'pgsql' ? 'pgsql' : 'mysql';
         $Database = new SQL($config($driver) + ['replicas' => [$config($driver)]]);
         $primary = $Attach($Database->Connection);
         $peer = $Attach($Database->ReplicaPools[0]->Connection);
         $Read = $Database->query('SELECT 1');
         $Database->advance($Read);
         fwrite($peer, $answer);
         $Database->advance($Read);
         yield assert(
            assertion: $Read->fallback
               && $Database->ReplicaPools[0]->failures === $failures
               && $count($Database->ReplicaPools[0]) === [0, 0, 0, 0],
            description: "{$case}: one read of a replica counts {$failures} failure: "
               . json_encode([$Read->fallback, $Database->ReplicaPools[0]->failures, $count($Database->ReplicaPools[0])])
         );
         $Database->Connection->disconnect();
         fclose($primary);
         fclose($peer);
      }

      // # Said behind the last answer, in the same read: the session is not idle, it is over
      foreach (['pgsql' => "{$done}{$fatal}", 'mysql' => $OK . $ERR(4031, 'HY000', 'bye')] as $driver => $answer) {
         [$Database, $peer] = $Open($driver);
         $Operation = $Database->query('SELECT 1');
         $Database->advance($Operation);
         fwrite($peer, $answer);
         $Database->advance($Operation);
         $counts = $count($Database->Pool);
         $next = $Next($Database, $peer);
         yield assert(
            assertion: $Operation->finished && $Operation->error === null
               && $counts === [0, 0, 0, 0]
               && $next === ['dialed' => true, 'reused' => false, 'error' => null],
            description: "{$driver}: the session ends right behind an answer: " . json_encode([$Operation->error, $counts, $next])
         );
      }

      // # Inside a transaction: the reservation goes with the session, and nothing of it reaches the next one
      foreach (['pgsql' => [$fatal, "{$PG('C', "BEGIN\0")}{$PG('Z', 'T')}"], 'mysql' => [$ERR(1927, '70100', 'bye'), $OK]] as $driver => [$answer, $begun]) {
         [$Database, $peer] = $Open($driver);
         $Transaction = $Database->begin();
         $Begin = $Transaction->Operation;
         if ($Begin === null) {
            throw new RuntimeException('The transaction composed no BEGIN.');
         }
         $Database->advance($Begin);
         fwrite($peer, $begun);
         $Database->advance($Begin);
         $Statement = $Transaction->query('SELECT 1');
         $Database->advance($Statement);
         fwrite($peer, $answer);
         $Database->advance($Statement);
         $counts = $count($Database->Pool);
         $Late = $Transaction->query('SELECT 2');
         $Commit = $Transaction->commit();
         $next = $Next($Database, $peer);
         yield assert(
            assertion: $Begin->error === null
               && $Statement->error !== null
               && $counts === [0, 0, 0, 0]
               && $Late->error === 'SQL transaction is not active.'
               && $Commit->error === 'SQL transaction is not active.'
               && $next === ['dialed' => true, 'reused' => false, 'error' => null],
            description: "{$driver}: a transaction ends with its session: "
               . json_encode([$Statement->error, $counts, $Late->error, $Commit->error, $next])
         );
      }

      // # A listener of an inner commit() that loses it: the level is refused, and opens no transaction apart from the outer one
      foreach (['pgsql' => [$fatal, "{$PG('C', "BEGIN\0")}{$PG('Z', 'T')}"], 'mysql' => [$ERR(1927, '70100', 'bye'), $OK]] as $driver => [$answer, $begun]) {
         [$Database, $peer] = $Open($driver);
         $Transaction = $Database->begin();
         foreach ([$Transaction->Operation, null] as $Level) {
            $Level ??= $Transaction->begin();
            $Database->advance($Level);
            fwrite($peer, $begun);
            $Database->advance($Level);
         }
         $Previous = Emitter::$Instance;
         Emitter::$Instance = new Emitter;
         Emitter::$Instance->listen(Events::Commit, static function () use ($Database, $Transaction, $peer, $answer): void {
            $Audit = $Transaction->query('SELECT 1');
            $Database->advance($Audit);
            fwrite($peer, $answer);
            $Database->advance($Audit);
         });
         try {
            $Commit = $Transaction->commit();
         }
         finally {
            Emitter::$Instance = $Previous;
         }
         $depth = $Transaction->depth;
         $Again = $Transaction->begin();
         yield assert(
            assertion: $Commit->error === 'SQL transaction is not active.'
               && $depth === 2
               && $Again->error === 'SQL transaction is not active.',
            description: "{$driver}: an inner commit() whose listener loses the session: "
               . json_encode([$Commit->error, $depth, $Again->error])
         );
         $Database->Connection->disconnect();
         fclose($peer);
      }

      // # A login refused: at the greeting, and after it. From 4000 on, the numbers of MySQL mean something else on MariaDB
      $Greeting = static fn (string $version): string => $MY("\x0A{$version}\0" . pack('V', 7) . "12345678\0" . "\xFF\xF7\x21\x02\x00\x0F\x80\x15" . str_repeat("\0", 10) . "123456789012\0mysql_native_password\0", 0);
      foreach (['8.4.0', '11.4.2-MariaDB'] as $version) {
         foreach ([1045 => 0, 1927 => 1, 4031 => 1, 4081 => 1, 4082 => 1] as $number => $logged) {
            $Database = new SQL($config('mysql'));
            $Operation = $Database->query('SELECT 1');
            $Database->advance($Operation);
            $peer = stream_socket_accept($Listener, 5.0);
            if ($peer === false) {
               throw new RuntimeException('The operation opened no session.');
            }
            stream_set_blocking($peer, false);
            // @@ The greeting, the login, the session's statements: each answered once
            $steps = $logged === 1
               ? [$Greeting($version), $MY("\x00\x00\x00\x02\x00\x00\x00", 2), $ERR($number, 'HY000', 'mine')]
               : [$Greeting($version), $MY("\xFF\x15\x04#28000Access denied", 2)];
            fwrite($peer, $steps[0]);
            for ($turn = 0, $step = 1; $turn < 5_000 && $Operation->finished === false; $turn++) {
               $Database->advance($Operation);
               if ($drain($peer) !== '' && isset($steps[$step])) {
                  fwrite($peer, $steps[$step++]);
               }
               usleep(100);
            }
            $kept = $number >= 4000 && $version !== '8.4.0' ? 1 : 0;
            yield assert(
               assertion: $Operation->code === (string) $number
                  && $Operation->quarantine === ($logged === 0 || ($kept === 0 && $number < 4081))
                  && $count($Database->Pool) === [$kept, $kept, 0, 0],
               description: "{$version}, {$number}: leaves {$kept} session: "
                  . json_encode([$Operation->error, $Operation->quarantine, $count($Database->Pool)])
            );
            $Database->Connection->disconnect();
            fclose($peer);
         }
      }
      // # … and in place of the greeting
      $Database = new SQL($config('mysql'));
      $Operation = $Database->query('SELECT 1');
      $Database->advance($Operation);
      $peer = stream_socket_accept($Listener, 5.0);
      if ($peer === false) {
         throw new RuntimeException('The operation opened no session.');
      }
      fwrite($peer, $MY("\xFF\x10\x04Too many connections", 0));
      for ($turn = 0; $turn < 5_000 && $Operation->finished === false; $turn++) {
         $Database->advance($Operation);
         usleep(200);
      }
      yield assert(
         assertion: $Operation->code === '1040' && $Operation->quarantine && $count($Database->Pool) === [0, 0, 0, 0],
         description: 'mysql: a server that refuses the session at its start: '
            . json_encode([$Operation->error, $Operation->code, $Operation->quarantine, $count($Database->Pool)])
      );
      fclose($peer);

      // # While the session opens: the error is kept, and counts against a replica as a refused dial does
      $Database = new SQL($config('pgsql'));
      $Operation = $Database->query('SELECT 1');
      $Database->advance($Operation);
      $peer = stream_socket_accept($Listener, 5.0);
      if ($peer === false) {
         throw new RuntimeException('The operation opened no session.');
      }
      for ($turn = 0; $turn < 50 && $Operation->state !== OperationStates::Authenticating; $turn++) {
         $Database->advance($Operation);
      }
      fwrite($peer, $PG('E', "SFATAL\0VFATAL\0C57P03\0Mthe database system is starting up\0\0"));
      for ($turn = 0; $turn < 5_000 && $Operation->finished === false; $turn++) {
         $Database->advance($Operation);
         usleep(200);
      }
      $counts = $count($Database->Pool);
      yield assert(
         assertion: $Operation->error === 'the database system is starting up'
            && $Operation->code === '57P03'
            && $Operation->quarantine
            && $counts === [0, 0, 0, 0],
         description: 'pgsql: a server that refuses the session at its start: '
            . json_encode([$Operation->error, $Operation->code, $Operation->quarantine, $counts])
      );
      fclose($peer);

      // # The answer nobody waits for any more is the one that ends the session
      foreach (['pgsql' => [$fatal, 'PostgreSQL'], 'mysql' => [$ERR(4031, 'HY000', 'bye'), 'MySQL']] as $driver => [$answer, $label]) {
         [$Database, $peer] = $Open($driver);
         $Left = $Database->query('SELECT 1');
         $Database->advance($Left);
         $Database->withdraw($Left);
         $Behind = $Database->query('SELECT 2');
         $Database->advance($Behind);
         fwrite($peer, $answer);
         $Database->advance($Behind);
         yield assert(
            assertion: $Behind->error === "{$label} socket closed." && $count($Database->Pool) === [0, 0, 0, 0],
            description: "{$driver}: a statement behind a withdrawn one the session ends on: "
               . json_encode([$Behind->error, $count($Database->Pool)])
         );
         fclose($peer);
      }

      // # The same while the statement behind it is half written: past the socket buffers
      foreach (['on the withdrawn statement', 'on the one being written', 'on one whose caller let its deadline pass'] as $where) {
         [$Database, $peer] = $Open('pgsql');
         $Left = $Database->query('SELECT 1');
         $Database->advance($Left);
         $Database->withdraw($Left);
         $Big = $Database->query($big);
         $Database->advance($Big);
         $partial = $Big->state === OperationStates::Querying;
         $Operation = $Big;
         $expected = $where === 'on the one being written' ? $long : 'PostgreSQL socket closed.';
         // ! Two answers go first: the withdrawn statement's and the session reset's
         fwrite($peer, $where === 'on the withdrawn statement' ? $fatal : "{$done}{$done}{$fatal}");
         $Database->advance($Big);

         if ($where === 'on one whose caller let its deadline pass') {
            $Operation = $Database->query('SELECT 2');
            (new ReflectionProperty(Operation::class, 'deadline'))->setValue($Big, 1.0);
            $expected = 'PostgreSQL connection was torn down before the query was sent.';
         }
         for ($turn = 0; $turn < 1_000 && $Operation->finished === false; $turn++) {
            $drain($peer);
            $Database->advance($Operation);
         }
         yield assert(
            assertion: $partial && $Operation->error === $expected && $count($Database->Pool) === [0, 0, 0, 0],
            description: "pgsql: the session ends {$where} while a batch is half written: "
               . json_encode([$partial, $Operation->error, $count($Database->Pool)])
         );
         fclose($peer);
      }

      // # One already told its own error keeps it: the server left before the ReadyForQuery behind it
      [$Database, $peer] = $Open('pgsql');
      $Told = $Database->query('SELECT 1 / 0');
      $Database->advance($Told);
      fwrite($peer, $PG('E', "SERROR\0VERROR\0C22012\0Mdivision by zero\0\0"));
      $Database->advance($Told);
      $Behind = $Database->query('SELECT 2');
      $Database->advance($Behind);
      fwrite($peer, $fatal);
      $Database->advance($Behind);
      yield assert(
         assertion: [$Told->error, $Told->code] === ['division by zero', '22012']
            && $Behind->error === 'PostgreSQL socket closed.'
            && $count($Database->Pool) === [0, 0, 0, 0],
         description: 'pgsql: the session ends behind an error already told: '
            . json_encode([$Told->error, $Behind->error, $count($Database->Pool)])
      );
      fclose($peer);

      // # A cancel that finds the session ended is told so, and sends nothing
      [$Database, $peer] = $Open('pgsql');
      $Operation = $Database->query('SELECT 1');
      $Database->advance($Operation);
      fwrite($peer, $fatal);
      $Database->cancel($Operation);
      yield assert(
         assertion: $Operation->error === $long
            && $Operation->cancelled === false
            && $count($Database->Pool) === [0, 0, 0, 0]
            && @stream_socket_accept($Listener, 0.0) === false,
         description: 'pgsql: a cancel reads the end of the session first: '
            . json_encode([$Operation->error, $Operation->cancelled, $count($Database->Pool)])
      );
      fclose($peer);
      fclose($Listener);
   }
);
