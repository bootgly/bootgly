<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Config;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Databases\KV\Drivers\Redis;


/**
 * One command writes at a time. When its caller stops advancing it half way, the
 * server waits for the rest of that frame and reads nothing else: past its
 * deadline, whoever waits behind it writes the rest, whose reply is nobody's.
 */
return new Test(
   description: 'KV(Redis): a half-written command nobody advances any more is finished by whoever waits behind it',
   test: function () {
      // ! Past the buffers of the socket pair, and little to write on a slow machine
      $fat = str_repeat('x', 1_000_000);
      $end = "x\r\n";

      /**
       * One session, whose first command is left half written.
       *
       * @param float $timeout Of that command; the ones that follow have a minute.
       */
      $open = static function (float $timeout) use ($fat): array {
         [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($client, false);
         stream_set_blocking($server, false);
         stream_set_chunk_size($server, 1_048_576);

         $Config = new Config(['driver' => 'redis', 'timeout' => $timeout, 'secure' => ['mode' => 'disable']]);
         $Connection = new Connection($Config);
         $Connection->attach($client);
         $Redis = new Redis($Config, $Connection);
         $Holder = $Redis->command('ECHO', [$fat]);
         $Redis->advance($Holder);
         $Config->timeout = 60.0;

         return [$Redis, $Connection, $server, $Holder, $Redis->command('PING')];
      };

      // # With no deadline its own caller alone writes it, however long it takes
      [$Redis, $Connection, $server, $Holder, $Next] = $open(0.0);
      $left = strlen($Holder->write);

      // @@ Room for all of it, were it to write any
      for ($turn = 0; $turn < 20; $turn++) {
         fread($server, 1_048_576);
         $Redis->advance($Next);
      }

      yield assert(
         assertion: $left > 0 && strlen($Holder->write) === $left && $Next->finished === false
            && $Next->Readiness?->flag === Scheduler::SCHEDULE_WRITE && $Redis->Writer === $Holder,
         description: 'A command with no deadline is never taken over: ' . json_encode([$left, strlen($Holder->write)])
      );

      fclose($server);
      $Connection->disconnect();

      // # Past its deadline
      [$Redis, $Connection, $server, $Holder, $Next] = $open(0.3);
      $Redis->advance($Next);
      $left = strlen($Holder->write);
      usleep(310_000);
      $wire = '';

      for ($turn = 0; $turn < 20_000 && $Next->state !== OperationStates::Reading; $turn++) {
         $wire .= (string) fread($server, 1_048_576);
         $Redis->advance($Next);
      }

      $wire .= (string) fread($server, 1_048_576);
      $Completed = $Redis->drain();

      yield assert(
         assertion: $left > 0 && str_ends_with($wire, "{$end}*1\r\n\$4\r\nPING\r\n") && substr_count($wire, 'x') === strlen($fat)
            && $Holder->error === 'Database operation timed out after 0.3 seconds.' && $Holder->revoked,
         description: 'Past its deadline the rest of it goes out, then the next one, and it times out: '
            . json_encode([$left, strlen($wire), $Holder->error, $Holder->revoked])
      );
      yield assert(
         assertion: $Completed === [$Holder] && $Redis->Writer === null && $Redis->detached,
         description: 'The pool is told it ended, and that a reply nobody waits for is owed: '
            . json_encode([count($Completed), $Redis->detached])
      );

      // @ The server answers both
      fwrite($server, "\$2\r\nno\r\n+PONG\r\n");
      $Redis->advance($Next);
      $Completed = $Redis->drain();

      yield assert(
         assertion: $Next->response === 'PONG' && $Holder->response === null
            && $Completed === [$Next] && $Redis->detached === false,
         description: 'The next one gets its own reply, and nothing is owed any more: '
            . json_encode([$Next->response, $Next->error, $Holder->response, count($Completed), $Redis->detached])
      );

      fclose($server);
      $Connection->disconnect();

      // # The transport fails under the rest
      [$Redis, $Connection, $server, $Holder, $Next] = $open(0.3);
      $Redis->advance($Next);
      usleep(310_000);
      fclose($server);
      $Redis->advance($Next);

      yield assert(
         assertion: $Holder->finished && $Holder->write === '' && $Connection->connected === false
            && $Next->error === 'Redis connection was torn down before the command was sent.' && $Next->quarantine,
         description: 'A transport that fails under it ends both, and the next one is never sent: '
            . json_encode([$Holder->error, $Next->error])
      );
   }
);
