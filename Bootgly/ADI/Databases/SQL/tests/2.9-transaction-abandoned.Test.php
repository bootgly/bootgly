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


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function json_encode;
use function microtime;
use function pack;
use function str_contains;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;


/**
 * The code that ran a transaction was cut in the middle of a statement, and only
 * its cleanup still asks. What it asks is refused at once, as for any other, and
 * never sent; only for work that goes on asking, which would never end, is the
 * statement left in flight advanced. Nothing is committed.
 */
return new Test(
   description: 'SQL transaction: abandoned, it refuses its cleanup at once, serves work that retries without end once the statement in flight ends, and commits nothing',
   test: function () {
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);
      $Database = new SQL([
         'driver' => 'pgsql',
         'timeout' => 30.0,
         'secure' => ['mode' => 'disable'],
         'pool' => ['min' => 0, 'max' => 1],
      ]);
      $Database->Connection->attach($client);
      // ! The peer answers what it got, or answers ahead of a look
      $answer = static function (string $command, string $status = 'T') use ($server): string {
         $wire = (string) fread($server, 65536);
         fwrite($server, 'C' . pack('N', strlen($command) + 5) . "{$command}\0" . 'Z' . pack('N', 5) . $status);

         return $wire;
      };

      $Transaction = $Database->begin();
      $Begin = $Transaction->Operation;
      assert($Begin !== null);
      $Database->advance($Begin);
      $answer('BEGIN');
      $Database->advance($Begin);

      // # Its caller is there: the serial guard refuses at once
      $First = $Transaction->query('SELECT 1');
      $Database->advance($First);
      $answer('SELECT 0');
      $Refused = $Transaction->query('SELECT 2');

      yield assert(
         assertion: $Refused->error === 'SQL transaction operation is still active.' && $First->finished === false,
         description: 'With its caller there the next statement is refused, and advances nothing: ' . json_encode($Refused->error)
      );

      // # Its caller is gone. A cleanup is refused as before, however many it asks,
      //   although the answer is there: sent now, one that waits for a lock this
      //   process holds would hold it too
      $Transaction->abandon();
      $refused = [];

      for ($turn = 0; $turn < 1_000; $turn++) {
         $refused[(string) $Transaction->query('SELECT 2')->error] = true;
      }

      yield assert(
         assertion: $refused === ['SQL transaction operation is still active.' => true]
            && $First->finished === false && (string) fread($server, 65536) === '',
         description: 'The statements of a cleanup are refused at once, and never sent: ' . json_encode([$refused, $First->finished])
      );

      // # What still asks is a loop: the statement in flight is looked at
      $Second = $Transaction->query('SELECT 2');

      yield assert(
         assertion: $First->finished && $First->error === null && $Second->error === null,
         description: 'For work that goes on asking the one in flight ends, and the next one is taken: ' . json_encode([$First->error, $Second->error])
      );

      // # No answer yet: refused again, with a rest between two looks
      $Database->advance($Second);
      $started = microtime(true);
      $refused = [];

      for ($turn = 0; $turn < 20; $turn++) {
         $refused[(string) $Transaction->query('SELECT 3')->error] = true;
      }

      $elapsed = microtime(true) - $started;

      yield assert(
         assertion: $refused === ['SQL transaction operation is still active.' => true]
            && $Second->finished === false
            && $elapsed >= 0.02,
         description: 'One that does not end is looked at once per ask, with a rest: ' . json_encode([$refused, $elapsed])
      );

      // # Never committed; a savepoint of the cleanup is still released
      $Commit = $Transaction->commit();
      $wire = $answer('SELECT 0');
      $Save = $Transaction->begin();
      $Database->advance($Save);
      $wire .= $answer('SAVEPOINT');
      $Release = $Transaction->commit();
      $Database->advance($Release);
      $wire .= $answer('RELEASE');
      $Again = $Transaction->commit();
      $wire .= (string) fread($server, 65536);

      yield assert(
         assertion: $Commit->error === 'SQL transaction was abandoned: it can only be rolled back.'
            && $Again->error === $Commit->error
            && $Release->error === null
            && str_contains($wire, 'RELEASE SAVEPOINT') && str_contains($wire, 'COMMIT') === false
            && $Transaction->depth === 1,
         description: 'A commit is refused, a savepoint is released: '
            . json_encode([$Commit->error, $Release->error, $Again->error, $Transaction->depth])
      );

      // # Rolled back, the object begins anew
      $Database->advance($Release);
      $Rollback = $Transaction->rollback();
      $Database->advance($Rollback);
      $wire = $answer('ROLLBACK', 'I');
      $Database->advance($Rollback);
      $idle = count($Database->Pool->idle);
      $Begin = $Transaction->begin();
      $Database->advance($Begin);
      $answer('BEGIN');
      $Database->advance($Begin);
      $Commit = $Transaction->commit();

      yield assert(
         assertion: str_contains($wire, 'ROLLBACK') && $Rollback->error === null && $idle === 1 && $Commit->error === null,
         description: 'It is rolled back on its own session, and the next one it begins commits: '
            . json_encode([$Rollback->error, $idle, $Commit->error])
      );

      // # Abandoned again, it is a new cleanup that asks
      $Database->advance($Commit);
      $answer('COMMIT', 'I');
      $Database->advance($Commit);
      $Begin = $Transaction->begin();
      $Database->advance($Begin);
      $answer('BEGIN');
      $Database->advance($Begin);
      $Last = $Transaction->query('SELECT 4');
      $Database->advance($Last);
      $answer('SELECT 0');
      $Transaction->abandon();
      $Refused = $Transaction->query('SELECT 5');

      yield assert(
         assertion: $Begin->error === null && $Last->error === null
            && $Refused->error === 'SQL transaction operation is still active.' && $Last->finished === false,
         description: 'The next transaction it begins refuses its cleanup at once too: '
            . json_encode([$Begin->error, $Last->finished, $Refused->error])
      );

      fclose($server);
      $Database->Connection->disconnect();

      // # Abandoned whose BEGIN failed: commit() reports inactive, not abandoned
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);
      $Database = new SQL([
         'driver' => 'pgsql',
         'timeout' => 30.0,
         'secure' => ['mode' => 'disable'],
         'pool' => ['min' => 0, 'max' => 1],
      ]);
      $Database->Connection->attach($client);
      $Transaction = $Database->begin();
      $Begin = $Transaction->Operation;
      assert($Begin !== null);
      $Database->advance($Begin);
      fread($server, 65536);
      fclose($server);
      $Transaction->abandon();
      $Database->advance($Begin);
      $Commit = $Transaction->commit();
      $Rollback = $Transaction->rollback();

      yield assert(
         assertion: $Transaction->depth === 1
            && $Commit->error === 'SQL transaction is not active.'
            && $Rollback->error === 'SQL transaction is not active.',
         description: 'An abandoned transaction whose BEGIN failed reports inactive on commit(): '
            . json_encode([$Transaction->depth, $Commit->error, $Rollback->error])
      );

      $Database->Connection->disconnect();

      // # Abandoned whose session dropped: commit() reports inactive, not abandoned
      [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      stream_set_blocking($client, false);
      stream_set_blocking($server, false);
      $Database = new SQL([
         'driver' => 'pgsql',
         'timeout' => 30.0,
         'secure' => ['mode' => 'disable'],
         'pool' => ['min' => 0, 'max' => 1],
      ]);
      $Database->Connection->attach($client);
      $Transaction = $Database->begin();
      $Begin = $Transaction->Operation;
      assert($Begin !== null);
      $Database->advance($Begin);
      fread($server, 65536);
      fwrite($server, 'C' . pack('N', 10) . "BEGIN\0" . 'Z' . pack('N', 5) . 'T');
      $Database->advance($Begin);
      $Query = $Transaction->query('SELECT 1');
      $Database->advance($Query);
      fread($server, 65536);
      $Transaction->abandon();
      fclose($server);
      $Database->advance($Query);
      $Abort = $Transaction->abort();
      $Commit = $Transaction->commit();
      $Rollback = $Transaction->rollback();

      yield assert(
         assertion: $Transaction->depth === 1
            && $Abort->error === 'SQL transaction is not active.'
            && $Commit->error === 'SQL transaction is not active.'
            && $Rollback->error === 'SQL transaction is not active.',
         description: 'An abandoned transaction whose session dropped reports inactive on commit(): '
            . json_encode([$Transaction->depth, $Abort->error, $Commit->error, $Rollback->error])
      );

      $Database->Connection->disconnect();
   }
);
