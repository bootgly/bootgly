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
use Bootgly\ADI\Databases\SQL;


/**
 * Only the head of the pipeline writes. When its caller stops advancing it half
 * way, the server waits for the rest of that packet, and nobody queued behind it
 * is ever answered: past its deadline, whoever waits there writes the rest.
 */
return new Test(
   description: 'MySQL: a half-written command nobody advances any more is finished by whoever waits behind it',
   test: function () {
      $OK = "\x00\x00\x00" . pack('v', 2) . pack('v', 0);
      $EOF = "\xFE" . pack('v', 0) . pack('v', 0);
      $column = "\x03def\x00\x00\x00\x01?\x00\x0C" . pack('v', 63) . pack('V', 0) . "\x08" . pack('v', 0) . "\x00\x00\x00";
      // ! One parameter, no column: its definition and an EOF follow
      $prepared = ["\x00" . pack('V', 77) . pack('v', 0) . pack('v', 1) . "\x00" . pack('v', 0), $column, $EOF];
      // ! Past the buffers of the socket pair, and little to write on a slow machine
      $fat = str_repeat('x', 1_000_000);

      $answer = static function (mixed $server, SQL $Database, array $packets): void {
         foreach ($packets as $sequence => $packet) {
            fwrite($server, $Database->Connection->Protocol->Encoder->frame($packet, $sequence + 1));
         }
      };

      /**
       * One connection, whose first command is left half written: the text of a
       * query, its COM_STMT_PREPARE or its COM_STMT_EXECUTE.
       *
       * @param float $timeout Of that command; the ones that follow have a minute.
       */
      $open = static function (float $timeout, string $way = 'text') use ($fat, $answer, $prepared): array {
         [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($client, false);
         stream_set_blocking($server, false);
         stream_set_chunk_size($server, 1_048_576);

         $Database = new SQL([
            'driver' => 'mysql',
            'timeout' => $timeout,
            'secure' => ['mode' => 'disable'],
            'pool' => ['min' => 0, 'max' => 1],
         ]);
         $Database->Connection->attach($client);
         $Holder = match ($way) {
            'text' => $Database->query("UPDATE a SET x = '{$fat}'"),
            'prepare' => $Database->query("UPDATE a SET x = '{$fat}' WHERE id = ?", [1]),
            'execute' => $Database->query('SELECT ?', ["{$fat}y"])
         };
         $Database->advance($Holder);

         if ($way === 'execute') {
            fread($server, 65536);
            $answer($server, $Database, $prepared);
            $Database->advance($Holder);
         }

         $Database->Pool->Config->timeout = 60.0;

         return [$Database, $server, $Holder];
      };
      // ! Read all there is, letting the one that waits write more
      $pump = static function (SQL $Database, mixed $server, object $Operation, string $until): string {
         $wire = '';

         for ($turn = 0; $turn < 20_000 && str_contains($wire, $until) === false; $turn++) {
            $wire .= (string) fread($server, 1_048_576);
            $Database->advance($Operation);
         }

         return $wire;
      };

      foreach (['text' => "x'", 'prepare' => "' WHERE id = ?", 'execute' => 'xy'] as $way => $end) {
         [$Database, $server, $Holder] = $open(0.3, $way);
         $left = strlen($Holder->write);
         $Next = $Database->query('SELECT 2');
         $Database->advance($Next);
         $Readiness = $Next->Readiness;

         yield assert(
            assertion: $left > 0 && $Readiness?->flag === Scheduler::SCHEDULE_READ && $Readiness->deadline === $Holder->deadline,
            description: "{$way}: whoever waits behind a half-written command looks again by its deadline: "
               . json_encode([$left, $Readiness?->flag, $Readiness?->deadline, $Holder->deadline])
         );

         while (microtime(true) < $Holder->deadline) {
            usleep(10_000);
         }

         // ! The server reads the rest before it answers: room to write is what
         //   the next look waits for
         $Database->advance($Next);

         yield assert(
            assertion: $Holder->write !== '' && $Next->Readiness?->flag === Scheduler::SCHEDULE_WRITE,
            description: "{$way}: while part of it is still to go out, whoever writes it waits for room: "
               . json_encode([strlen($Holder->write), $Next->Readiness?->flag])
         );

         $wire = $pump($Database, $server, $Next, $end);
         $whole = str_ends_with($wire, $end) && $Holder->write === '';
         $waits = $Next->finished === false && $Next->Readiness?->flag === Scheduler::SCHEDULE_READ;

         yield assert(
            assertion: $whole && $waits
               && $Holder->error === 'Database operation timed out after 0.3 seconds.'
               && $Holder->revoked,
            description: "{$way}: past its deadline the rest of it goes out, and it times out: "
               . json_encode([$whole, $waits, $Holder->error, $Holder->revoked])
         );

         // @ The server answers that one, which is not the answer of the next
         $answer($server, $Database, match ($way) {
            'text' => ["\x00\x07\x00" . pack('v', 2) . pack('v', 0)],
            'prepare' => $prepared,
            // ! A result set, in many packets: one column, two rows. None is the next one's
            'execute' => ["\x01", $column, $EOF, "\x00\x00" . pack('P', 5), "\x00\x00" . pack('P', 6), $EOF]
         });

         $wire = $pump($Database, $server, $Next, 'SELECT 2');
         $executed = str_contains($wire, "\x17" . pack('V', 77));
         $answer($server, $Database, [$OK]);
         $Database->advance($Next);

         yield assert(
            assertion: $Next->finished && $Next->error === null && $Next->Result?->affected === 0 && $Next->rows === []
               && $executed === false
               && count($Database->Pool->idle) === 1 && $Database->Pool->busy === [],
            description: "{$way}: the next one gets its own answer, and the session is lent again: "
               . json_encode([$Next->error, $Next->Result?->affected, $executed, count($Database->Pool->idle)])
         );

         // ! What the server answered it is nobody's, and its claim is over: a
         //   transaction, which takes no session anyone else still claims, begins
         $Begin = $Database->begin()->Operation;

         yield assert(
            assertion: $Holder->Result === null && $Holder->status === '' && $Begin?->Connection !== null,
            description: "{$way}: the one nobody advanced keeps its timeout, and claims the session no more: "
               . json_encode([$Holder->status, $Begin?->state->name])
         );

         fclose($server);
         $Database->Connection->disconnect();
      }

      // # With no deadline its own caller alone writes it, however long it takes
      [$Database, $server, $Holder] = $open(0.0);
      $left = strlen($Holder->write);
      $Next = $Database->query('SELECT 2');

      for ($turn = 0; $turn < 20; $turn++) {
         fread($server, 1_048_576);
         $Database->advance($Next);
      }

      yield assert(
         assertion: $left > 0 && strlen($Holder->write) === $left && $Next->finished === false,
         description: 'A command with no deadline is never taken over: ' . json_encode([$left, strlen($Holder->write)])
      );

      fclose($server);
      $Database->Connection->disconnect();

      // # Taken back by its caller, it is never completed: the session ends
      [$Database, $server, $Holder] = $open(0.3);
      $Holder->revoked = true;
      $Next = $Database->query('SELECT 2');
      usleep(310_000);
      $length = strlen($Holder->write);
      $wire = '';

      for ($turn = 0; $turn < 20; $turn++) {
         $wire .= (string) fread($server, 1_048_576);
         $Database->advance($Next);
      }

      yield assert(
         assertion: strlen($wire) + $length === strlen("\0\0\0\0\x03UPDATE a SET x = ''") + strlen($fat)
            && $Holder->finished && $Next->finished
            && $Next->error === 'MySQL operation was withdrawn while writing its command.'
            && $Database->Pool->created === 0 && $Database->Pool->busy === [],
         description: 'A withdrawn one is not completed: ' . json_encode([$length, strlen($wire), $Holder->error, $Next->error, $Database->Pool->created])
      );

      fclose($server);

      // # The transport fails under the rest
      [$Database, $server, $Holder] = $open(0.3);
      $Database->Pool->Config->timeout = 0.1;
      $Early = $Database->query('SELECT 1');
      $Database->advance($Early);
      $bounds = [$Early->Readiness?->deadline, $Early->deadline];
      $Database->Pool->Config->timeout = 60.0;
      $Next = $Database->query('SELECT 2');
      $Database->advance($Next);

      yield assert(
         assertion: $bounds[0] === $bounds[1] && $Early->deadline < $Holder->deadline,
         description: 'Whoever ends before the half-written command waits until its own deadline only: ' . json_encode([$bounds, $Holder->deadline])
      );

      usleep(310_000);
      stream_socket_shutdown($server, STREAM_SHUT_RD);
      $Database->advance($Next);

      yield assert(
         assertion: $Holder->finished && $Next->finished && $Next->error !== null
            && $Database->Pool->created === 0 && $Database->Pool->busy === [],
         description: 'A transport that fails under it ends both: ' . json_encode([$Holder->error, $Next->error, $Database->Pool->created])
      );

      fclose($server);
   }
);
