<?php


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;
use Bootgly\ADI\Databases\SQL\Operation;


return new Test(
   description: 'MySQL: statement cache reuses ids and evicts by LRU with COM_STMT_CLOSE',
   test: function () {
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config([
         'driver' => 'mysql',
         'statements' => 2,
         'secure' => ['mode' => 'disable'],
      ]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $MySQL = new MySQL($Config, $Connection);

      $eof = "\xFE" . pack('v', 0) . pack('v', 0);
      $ok = "\x00\x01\x00" . pack('v', 0) . pack('v', 0);
      $definition = "\x03def\x02db\x05table\x05table\x01p\x01p"
         . "\x0C" . pack('v', 45) . pack('V', 255) . chr(Decoder::TYPE_LONGLONG) . pack('v', 0) . "\x00\x00\x00";
      // ! Full prepare dance for an UPDATE (1 parameter, 0 columns) + OK
      $dance = static function (Operation $Operation, int $statement) use (&$MySQL, &$server, $eof, $ok, $definition): void {
         $MySQL->advance($Operation);
         fread($server, 8192);

         $prepared = "\x00" . pack('V', $statement) . pack('v', 0) . pack('v', 1) . "\x00" . pack('v', 0);
         fwrite($server, $MySQL->Encoder->frame($prepared, 1));
         fwrite($server, $MySQL->Encoder->frame($definition, 2));
         fwrite($server, $MySQL->Encoder->frame($eof, 3));
         $MySQL->advance($Operation);
         fread($server, 8192);

         fwrite($server, $MySQL->Encoder->frame($ok, 1));
         $MySQL->advance($Operation);
      };

      $first = 'UPDATE a SET x = ?';
      $second = 'UPDATE b SET x = ?';
      $third = 'UPDATE c SET x = ?';

      // # Miss → prepare → cached
      $One = $MySQL->query($first, [1]);
      $dance($One, 11);

      yield assert(
         assertion: $One->finished && $One->error === null
            && array_column($MySQL->statements, 'SQL') === [$first],
         description: 'The first parameterized command prepares and caches its statement'
      );

      // # Hit → COM_STMT_EXECUTE directly, no COM_STMT_PREPARE
      $Reused = $MySQL->query($first, [2]);

      yield assert(
         assertion: $Reused->prepared && $Reused->write[4] === "\x17"
            && substr($Reused->write, 5, 4) === pack('V', 11),
         description: 'A cache hit executes directly with the cached statement id'
      );

      $MySQL->advance($Reused);
      fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame($ok, 1));
      $MySQL->advance($Reused);

      yield assert(
         assertion: $Reused->finished && $Reused->error === null,
         description: 'The reused statement resolves through the binary protocol'
      );

      // # A refused prepare leaves nothing behind
      $Refused = $MySQL->query($second, ['x']);
      $MySQL->advance($Refused);
      fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame("\xFF" . pack('v', 1146) . "#42S02No such table", 1));
      $MySQL->advance($Refused);

      yield assert(
         assertion: $Refused->error !== null && count($MySQL->statements) === 1,
         description: 'A refused prepare fails its operation'
      );

      // # Fill the cache, touch the first entry, then overflow
      $Two = $MySQL->query($second, [3]);
      $dance($Two, 22);

      $Touched = $MySQL->query($first, [4]);
      $MySQL->advance($Touched);
      fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame($ok, 1));
      $MySQL->advance($Touched);

      yield assert(
         assertion: array_column($MySQL->statements, 'SQL') === [$second, $first],
         description: 'Cache hits touch the LRU order'
      );

      // @ Overflow — the LRU entry (second) is evicted with COM_STMT_CLOSE
      $Three = $MySQL->query($third, [5]);
      $MySQL->advance($Three);
      fread($server, 8192);

      $prepared = "\x00" . pack('V', 33) . pack('v', 0) . pack('v', 1) . "\x00" . pack('v', 0);
      fwrite($server, $MySQL->Encoder->frame($prepared, 1));
      fwrite($server, $MySQL->Encoder->frame($definition, 2));
      fwrite($server, $MySQL->Encoder->frame($eof, 3));
      $MySQL->advance($Three);
      $wire = (string) fread($server, 8192);

      yield assert(
         assertion: substr($wire, 4, 5) === "\x19" . pack('V', 22)
            && str_contains(substr($wire, 9), "\x17" . pack('V', 33)),
         description: 'The eviction rides a COM_STMT_CLOSE ahead of the new EXECUTE'
      );

      fwrite($server, $MySQL->Encoder->frame($ok, 1));
      $MySQL->advance($Three);

      yield assert(
         assertion: $Three->finished
            && array_column($MySQL->statements, 'SQL') === [$first, $third],
         description: 'The cache keeps the touched entry and the new statement'
      );

      // # The types bound are part of the identity
      //   The server keeps an open placeholder at the type an earlier call
      //   gave it, so a string after an integer would read back as 0. A null
      //   gives it no type.
      $Null = $MySQL->query($first, [null]);
      $String = $MySQL->query($first, ['a']);
      $Integer = $MySQL->query($first, [7]);

      yield assert(
         assertion: $Null->prepared
            && $Integer->prepared
            && $String->prepared === false
            && $String->statement !== $Integer->statement,
         description: 'A string prepares a statement of its own where an integer or a null reuses the cached one'
      );

      // @@ Every mix of nulls over four typed columns, then one other type.
      $insert = 'INSERT INTO a VALUES (?, ?, ?, ?)';
      $row = [1, 1.5, true, 'x'];
      $statements = [];

      for ($mask = 0; $mask < 16; $mask++) {
         $values = [];

         foreach ($row as $index => $value) {
            $values[] = ($mask >> $index) & 1 ? null : $value;
         }

         $statements[$MySQL->query($insert, $values)->statement] = true;
      }

      yield assert(
         assertion: count($statements) === 1,
         description: 'Rows whose nulls vary share one statement'
      );

      $All = $MySQL->query('INSERT INTO b VALUES (?, ?)', [null, null]);
      $Late = $MySQL->query('INSERT INTO b VALUES (?, ?)', [null, 1]);
      $Other = $MySQL->query('INSERT INTO b VALUES (?, ?)', [2, 'x']);

      yield assert(
         assertion: $All->statement === $Late->statement
            && $Other->statement !== $Late->statement
            && $MySQL->query('INSERT INTO b VALUES (?, ?)', [3, null])->statement === $Late->statement,
         description: 'A null takes the type that arrives later, and only another type parts the statement'
      );

      fclose($server);
      $Connection->disconnect();

      // # One text with every type
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config([
         'driver' => 'mysql',
         'statements' => 4,
         'secure' => ['mode' => 'disable'],
      ]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $MySQL = new MySQL($Config, $Connection);
      $Types = new ReflectionProperty(MySQL::class, 'types');

      $open = 'UPDATE a SET x = ?';
      $names = [];

      foreach ([1, 1.5, 'abc'] as $index => $value) {
         $Operation = $MySQL->query($open, [$value]);
         $dance($Operation, 50 + $index);
         $names[] = $Operation->statement;
      }

      $found = [];

      foreach ([42, 'abd', 2.5, true, null, 'abe', false, -1] as $value) {
         $Operation = $MySQL->query($open, [$value]);
         $found[] = $Operation->prepared ? array_search($Operation->statement, $names, true) : null;
         $MySQL->advance($Operation);
         fread($server, 8192);
         fwrite($server, $MySQL->Encoder->frame($ok, 1));
         $MySQL->advance($Operation);
      }

      yield assert(
         assertion: count(array_unique($names)) === 3 && $found === [0, 2, 1, 0, 0, 2, 0, 0],
         description: 'An integer, a float and a text have a statement each, found again by the type; a boolean shares the one of the integer'
      );

      // # The types leave with their statement
      //   A name never serves twice: a command that waits with one would meet
      //   the statement of other types.
      $dance($MySQL->query('UPDATE b SET x = ?', [1]), 60);
      $dance($MySQL->query('UPDATE c SET x = ?', [1]), 61);
      $kept = array_map('count', $Types->getValue($MySQL));

      yield assert(
         assertion: count($MySQL->statements) === 4
            && $kept === [$open => 2, 'UPDATE b SET x = ?' => 1, 'UPDATE c SET x = ?' => 1],
         description: 'An evicted statement leaves with its types'
      );

      $Again = $MySQL->query($open, [2.5]);
      $dance($Again, 62);

      yield assert(
         assertion: in_array($Again->statement, $names, true) === false
            && count($Types->getValue($MySQL)[$open]) === 2,
         description: 'The types that come back take a name of their own'
      );

      $Failed = $MySQL->query('UPDATE d SET x = ?', [1]);
      $MySQL->advance($Failed);
      fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame("\xFF" . pack('v', 1146) . "#42S02No such table", 1));
      $MySQL->advance($Failed);

      yield assert(
         assertion: $Failed->error !== null && isset($Types->getValue($MySQL)['UPDATE d SET x = ?']) === false,
         description: 'A refused prepare leaves no types behind'
      );

      // # The session ends: the next one starts from nothing
      $Lost = $MySQL->query($open, ['x']);
      $MySQL->advance($Lost);
      fclose($server);
      $MySQL->advance($Lost);

      yield assert(
         assertion: $Lost->error !== null && $MySQL->statements === [] && $Types->getValue($MySQL) === [],
         description: 'A lost session forgets its statements and their types'
      );

      $Connection->disconnect();

      // # More types than one text keeps
      //   The oldest statement of the same text leaves, and no other text does.
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config(['driver' => 'mysql', 'secure' => ['mode' => 'disable']]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $MySQL = new MySQL($Config, $Connection);
      $Pending = new ReflectionProperty(MySQL::class, 'pending');

      $dance($MySQL->query('UPDATE hot SET x = ?', [1]), 1);

      // ! A command that waits with the first statement of the text
      $row = static fn (int $mask): array => array_map(
         static fn (int $bit): int|string => ($mask >> $bit) & 1 ? 'x' : 1,
         range(0, 5)
      );
      $wide = 'INSERT INTO w VALUES (?, ?, ?, ?, ?, ?)';
      $run = static function (Operation $Operation, int $id, bool $execute = true) use ($MySQL, $server, $eof, $ok, $definition): string {
         $MySQL->advance($Operation);
         $wire = (string) fread($server, 8192);

         if ($Operation->prepared === false) {
            fwrite($server, $MySQL->Encoder->frame("\x00" . pack('V', $id) . pack('v', 0) . pack('v', 6) . "\x00" . pack('v', 0), 1));

            for ($index = 0; $index < 6; $index++) {
               fwrite($server, $MySQL->Encoder->frame($definition, 2 + $index));
            }

            // ? Left between its prepare-OK and its EXECUTE
            if ($execute === false) {
               $MySQL->advance($Operation);

               return $wire;
            }

            fwrite($server, $MySQL->Encoder->frame($eof, 8));
            $MySQL->advance($Operation);
            $wire .= fread($server, 8192);
         }

         fwrite($server, $MySQL->Encoder->frame($ok, 1));
         $MySQL->advance($Operation);

         return $wire;
      };

      $first = $MySQL->query($wide, $row(0));
      $run($first, 100);
      $Waiting = $MySQL->query($wide, $row(0));

      for ($mask = 1; $mask < 8; $mask++) {
         $run($MySQL->query($wide, $row($mask)), 100 + $mask);
      }

      $full = count($MySQL->statements);
      $wire = $run($MySQL->query($wide, $row(8)), 108);
      $late = $run($Waiting, 0);
      $Sweep = $MySQL->query('SELECT 1');
      $MySQL->advance($Sweep);
      $close = (string) fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame($ok, 1));
      $MySQL->advance($Sweep);

      yield assert(
         assertion: $full === 9
            && count($MySQL->statements) === 9
            && count($Types->getValue($MySQL)[$wide]) === 8
            && $MySQL->query('UPDATE hot SET x = ?', [2])->prepared
            && $MySQL->query($wide, $row(1))->prepared,
         description: 'A text keeps eight statements, and gives up its own oldest one for the ninth'
      );

      yield assert(
         assertion: str_contains($wire, "\x19" . pack('V', 100)) === false
            && str_contains($late, "\x17" . pack('V', 100))
            && str_contains($close, "\x19" . pack('V', 100)),
         description: 'The one given up closes on the server after the command that waited with it'
      );

      // # Given up between its prepare-OK and its EXECUTE
      $Head = $MySQL->query($wide, $row(20));
      $run($Head, 120, execute: false);

      for ($mask = 21; $mask < 30; $mask++) {
         $MySQL->query($wide, $row($mask));
      }

      $forgotten = isset($Types->getValue($MySQL)[$wide][$Head->statement]) === false;
      fwrite($server, $MySQL->Encoder->frame($eof, 8));
      $MySQL->advance($Head);
      $wire = (string) fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame($ok, 1));
      $MySQL->advance($Head);
      $Sweep = $MySQL->query('SELECT 1');
      $MySQL->advance($Sweep);
      $close = (string) fread($server, 8192);
      fwrite($server, $MySQL->Encoder->frame($ok, 1));
      $MySQL->advance($Sweep);

      yield assert(
         assertion: $forgotten
            && $Head->finished && $Head->error === null
            && str_contains($wire, "\x17" . pack('V', 120))
            && isset($MySQL->statements[$Head->statement]) === false
            && str_contains($close, "\x19" . pack('V', 120)),
         description: 'A statement given up while its command prepares it runs once and is closed'
      );

      // # Commands named and never sent
      for ($index = 0; $index < 700; $index++) {
         $MySQL->query("UPDATE dropped SET x = ? WHERE id = {$index}", [1]);
      }

      yield assert(
         assertion: count($Pending->getValue($MySQL)) === 256
            && count($Types->getValue($MySQL)) <= 256 + 9,
         description: 'Commands dropped before they are sent leave no list without a bound'
      );

      fclose($server);
      $Connection->disconnect();

      // # statements => 0 — prepare still runs but nothing stays cached
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);

      $Config = new Config([
         'driver' => 'mysql',
         'statements' => 0,
         'secure' => ['mode' => 'disable'],
      ]);
      $Connection = new Connection($Config);
      $Connection->attach($client);
      $Uncached = new MySQL($Config, $Connection);

      $Alone = $Uncached->query('UPDATE d SET x = ?', [6]);
      $Uncached->advance($Alone);
      fread($server, 8192);

      $prepared = "\x00" . pack('V', 44) . pack('v', 0) . pack('v', 1) . "\x00" . pack('v', 0);
      fwrite($server, $Uncached->Encoder->frame($prepared, 1));
      fwrite($server, $Uncached->Encoder->frame($definition, 2));
      fwrite($server, $Uncached->Encoder->frame($eof, 3));
      $Uncached->advance($Alone);
      fread($server, 8192);
      fwrite($server, $Uncached->Encoder->frame($ok, 1));
      $Uncached->advance($Alone);

      yield assert(
         assertion: $Alone->finished && $Alone->error === null
            && $Uncached->statements === [],
         description: 'statements => 0 prepares per command and caches nothing'
      );

      // @ The after-use COM_STMT_CLOSE rides ahead of the next command
      $Next = $Uncached->query('UPDATE e SET x = 1');
      $Uncached->advance($Next);
      $wire = (string) fread($server, 8192);

      yield assert(
         assertion: substr($wire, 4, 5) === "\x19" . pack('V', 44)
            && str_contains($wire, "\x03UPDATE e SET x = 1"),
         description: 'Disabled caching closes the server statement right after its command'
      );

      fwrite($server, $Uncached->Encoder->frame($ok, 1));
      $Uncached->advance($Next);

      fclose($server);
      $Connection->disconnect();
   }
);
