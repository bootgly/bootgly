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
use function count;
use function fclose;
use function fread;
use function fwrite;
use function json_encode;
use function str_contains;
use function stream_set_blocking;
use function stream_socket_pair;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\KV;


/**
 * The peer says the error and stays silent, its socket open: only the error can tell that the
 * session is over.
 */
return new Test(
   description: 'KV(Redis): a session goes with the error the server ends it with',
   test: function () {
      /** @return array{KV,resource} */
      $Open = static function (): array {
         [$client, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($client, false);
         stream_set_blocking($peer, false);
         $KV = new KV(['driver' => 'redis', 'timeout' => 30.0, 'pool' => ['min' => 0, 'max' => 1]]);
         $KV->Connection->attach($client);

         return [$KV, $peer];
      };

      $errors = [
         'ERR max number of clients reached' => 0,
         'ERR max number of clients + cluster connections reached' => 0,
         'ERR Protocol error: invalid bulk length' => 0,
         'DENIED Running in protected mode because protected mode is enabled' => 0,
         'UNBLOCKED force unblock from blocking operation, instance state changed (master -> replica?)' => 0,
         'DENIED Redis is running in protected mode because protected mode is enabled' => 0,
         'DENIED KeyDB is running in protected mode because protected mode is enabled' => 0,
         // # The session stays after any other
         'ERR unknown command' => 1,
         'UNBLOCKED client unblocked via CLIENT UNBLOCK' => 1,
         'DENIED quota exceeded' => 1,
         'ERR user_script: ERR Protocol error' => 1,
         'WRONGTYPE Operation against a key holding the wrong kind of value' => 1,
      ];
      foreach ($errors as $error => $idle) {
         [$KV, $peer] = $Open();
         $Command = $KV->command('GET', ['a']);
         $KV->advance($Command);
         fread($peer, 8192);
         fwrite($peer, "-{$error}\r\n");
         $KV->advance($Command);

         yield assert(
            assertion: str_contains((string) $Command->error, $error)
               && count($KV->Pool->idle) === $idle
               && $KV->Pool->created === $idle
               && $KV->Pool->busy === [],
            description: "`{$error}` leaves {$idle} session: "
               . json_encode([$Command->error, count($KV->Pool->idle), $KV->Pool->created])
         );
         fclose($peer);
      }

      // # The commands behind it fail with the loss of the session, whoever reads the error
      foreach (['the one it answers', 'the one behind'] as $reader) {
         [$KV, $peer] = $Open();
         $First = $KV->command('GET', ['a']);
         $Second = $KV->command('GET', ['b']);
         $KV->advance($First);
         $KV->advance($Second);
         fread($peer, 8192);
         fwrite($peer, "-ERR max number of clients reached\r\n");
         $KV->advance($reader === 'the one it answers' ? $First : $Second);

         yield assert(
            assertion: $First->error === 'ERR max number of clients reached'
               && $Second->error === 'Redis socket closed.'
               && $KV->Pool->created === 0
               && $KV->Pool->busy === [],
            description: "Read by {$reader}: " . json_encode([$First->error, $Second->error, $KV->Pool->created])
         );
         fclose($peer);
      }
   }
);
