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
use function pack;
use function str_contains;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strrpos;
use function substr;
use function usleep;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Transaction\Events;


/**
 * Aborting a transaction over a statement still in flight withdraws that
 * statement, which may end the session; so may a listener of its Commit or
 * Rollback event. On a full pool the next transaction then opens its own on the
 * same Connection object: a ROLLBACK or a COMMIT composed after that would run
 * there, and the caller of that one would be told the wrong end of its work.
 */
return new Test(
   description: 'SQL transaction: an end composed after the session went never ends the next caller\'s transaction',
   test: function () {
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      if ($Listener === false) {
         throw new RuntimeException('Could not open the listener new dials go to.');
      }
      $name = (string) stream_socket_get_name($Listener, false);
      $Savepoints = new ReflectionProperty(Transaction::class, 'savepoints');
      $begun = "C\0\0\0\x0ABEGIN\0Z\0\0\0\x05T";

      foreach (['is working', 'is opening its session'] as $stage) {
         $ways = $stage === 'is working' ? ['abort', 'rollback', 'commit', 'rollback to a savepoint'] : ['abort', 'rollback'];
         foreach ($ways as $way) {
            [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($client, false);
            stream_set_blocking($peer, false);
            // ! No timeout: the slot of the withdrawn statement is not held
            $Database = new SQL([
               'driver' => 'pgsql',
               'host' => '127.0.0.1',
               'port' => (int) substr($name, (int) strrpos($name, ':') + 1),
               'timeout' => 0.0,
               'secure' => ['mode' => 'disable'],
               'pool' => ['min' => 0, 'max' => 1],
            ]);
            $working = $stage === 'is working';
            $working && $Database->Connection->attach($client);
            $listened = $way === 'commit' || $way === 'rollback to a savepoint';

            $First = $Database->begin();
            $Begin = $First->Operation;
            if ($Begin === null) {
               throw new RuntimeException('The transaction composed no BEGIN.');
            }
            $Database->advance($Begin);
            $Statement = $Begin;
            if ($working) {
               fread($peer, 8192);
               fwrite($peer, $begun);
               $Database->advance($Begin);
               // ! abort() ends the savepoints too
               if ($way === 'abort' || $way === 'rollback to a savepoint') {
                  $Savepoint = $First->save('a');
                  $Database->advance($Savepoint);
                  fread($peer, 8192);
                  fwrite($peer, "C\0\0\0\x0ESAVEPOINT\0Z\0\0\0\x05T");
                  $Database->advance($Savepoint);
               }
               $listened || $Statement = $First->query('SELECT 1');
               $Database->advance($Statement);
            }
            else {
               // ! Its dial, which nobody answers
               stream_socket_accept($Listener, 5.0);
            }
            $flying = $listened || $Statement->finished === false;

            $Second = $Database->begin();
            $Next = $Second->Operation;
            if ($Next === null) {
               throw new RuntimeException('The next transaction composed no BEGIN.');
            }
            $parked = count($Database->Pool->pending) === 1;

            // @
            if ($listened) {
               // ! What it asks there times out, or its caller gives it up: the session goes
               $Handler = static function () use ($First, $Database): void {
                  $Audit = $First->query('SELECT 1');
                  $Database->advance($Audit);
                  $Database->withdraw($Audit);
               };
               $Event = $way === 'commit' ? Events::Commit : Events::Rollback;
               Emitter::$Instance->listen($Event, $Handler, once: true);
               try {
                  $Rollback = $way === 'commit' ? $First->commit() : $First->rollback('a');
               }
               finally {
                  Emitter::$Instance->forget($Event, $Handler);
               }
            }
            else {
               $Rollback = $First->$way();
            }

            $peer = stream_socket_accept($Listener, 5.0);
            if ($peer === false) {
               throw new RuntimeException('The next transaction opened no session.');
            }
            stream_set_blocking($peer, false);
            fwrite($peer, 'R' . pack('NN', 8, 0) . "Z\0\0\0\x05I");
            $wire = '';
            for ($turn = 0; $turn < 5_000 && str_contains($wire, 'BEGIN') === false; $turn++) {
               $Database->advance($Next);
               $bytes = (string) fread($peer, 8192);
               $wire = "{$wire}{$bytes}";
               usleep(200);
            }
            fwrite($peer, $begun);
            for ($turn = 0; $turn < 5_000 && $Next->finished === false; $turn++) {
               $Database->advance($Next);
               usleep(200);
            }
            $Rollback->finished || $Database->advance($Rollback);
            $Insert = $Second->query('SELECT 2');
            $Database->advance($Insert);
            usleep(1_000);
            $bytes = (string) fread($peer, 8192);
            $wire = "{$wire}{$bytes}";
            $kept = count($Database->Pool->busy) === 1 && $Insert->Connection === $Second->Connection;

            $sent = str_contains($wire, 'SELECT 2');
            $ended = str_contains($wire, 'ROLLBACK') || str_contains($wire, 'COMMIT') || str_contains($wire, 'RELEASE');
            // ! With its session gone a transaction closes, so the object begins again; a refused savepoint closes nothing
            $closed = $First->depth === 0 && $First->Connection === null && $Savepoints->getValue($First) === [];
            // ! Parked behind the next one, not refused
            $again = $First->begin()->error === null;
            $state = json_encode([$flying, $parked, $Rollback->error, $First->depth, $closed, $again, $Next->error, $sent, $ended, $kept]);
            yield assert(
               assertion: $flying && $parked
                  && $Rollback->error === 'SQL transaction is not active.'
                  && $closed === ($way !== 'rollback to a savepoint')
                  && $again === $closed
                  && $Next->finished && $Next->error === null
                  && $sent
                  && $ended === false
                  && $kept,
               description: "{$way}() while the transaction {$stage} leaves the next one alone: {$state}"
            );
            $Database->Connection->disconnect();
            fclose($peer);
            while (($Dial = @stream_socket_accept($Listener, 0.0)) !== false) {
               fclose($Dial);
            }
         }
      }

      fclose($Listener);
   }
);
