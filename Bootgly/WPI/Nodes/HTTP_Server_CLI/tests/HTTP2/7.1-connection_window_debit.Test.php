<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * The connection send window is one budget shared by every stream (RFC 9113
 * §6.9.1): each DATA octet the server emits debits it, whichever stream
 * carries it, and DATA resumes only on a connection WINDOW_UPDATE — never
 * past the credit it grants.
 *
 * The stream windows are opened wide (SETTINGS_INITIAL_WINDOW_SIZE 2^30),
 * so only the connection window bounds the DATA. A first response spends
 * the 65,535-octet initial connection window down to 100 octets; three
 * 60-octet responses then share those 100 (60 + 40 + 0), then a
 * WINDOW_UPDATE of 30 (20 + 10), then one of 1,000 (the last 50).
 */
return new Test(
   description: 'It should debit the h2 connection send window across streams and resume only on its WINDOW_UPDATE credit',
   test: new Assertions(Case: function (): Generator {
      // ! The `/sized/<n>` body: every 8-byte block spells its own offset
      $sized = static function (int $size): string {
         $body = '';
         for ($offset = 0; $offset < $size; $offset += 8) {
            $body .= sprintf('%08x', $offset);
         }

         return substr($body, 0, $size);
      };
      $open = static fn (int $stream, string $path): string => Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         $stream,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', $path],
            [':authority', 'localhost:8085']
         ])
      );
      /**
       * Read DATA until `$expected` octets arrived, then keep listening for
       * `$quiet` seconds so any octet past the granted credit is caught.
       *
       * @return array{total: int, frames: array<int, array{int, int, bool}>, streams: array<int, array{int, bool}>, bodies: array<int, string>}
       */
      $collect = static function (Client $Client, int $expected, float $quiet = 0.3): array {
         $total = 0;
         $frames = [];
         $streams = [];
         $bodies = [];
         $record = static function (array $frame) use (&$total, &$frames, &$streams, &$bodies): void {
            $id = $frame['stream'];
            $size = strlen($frame['payload']);
            $end = ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
            $total += $size;
            $frames[] = [$id, $size, $end];
            $streams[$id] ??= [0, false];
            $streams[$id][0] += $size;
            $streams[$id][1] = $end;
            $bodies[$id] = ($bodies[$id] ?? '') . $frame['payload'];
         };

         // @@ Until the expected credit was spent
         $deadline = microtime(true) + 3.0;
         while ($total < $expected && microtime(true) < $deadline) {
            $frame = $Client->frame($deadline - microtime(true));
            if ($frame === null) {
               break;
            }
            if ($frame['type'] === HTTP2::FRAME_DATA) {
               $record($frame);
            }
         }
         // @@ Then anything past it
         while (($frame = $Client->frame($quiet)) !== null) {
            if ($frame['type'] === HTTP2::FRAME_DATA) {
               $record($frame);
            }
         }

         ksort($streams);

         // :
         return ['total' => $total, 'frames' => $frames, 'streams' => $streams, 'bodies' => $bodies];
      };

      // @ Stream windows wide open: only the connection window bounds DATA
      $Client = new Client;
      $Client->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 1 << 30));
      $Client->expect(HTTP2::FRAME_SETTINGS);

      // @ Spend the initial connection window down to 100 octets
      $Client->send($open(1, '/sized/65435'));
      $spent = $collect($Client, 65435);
      yield new Assertion(
         description: 'A 65,435-octet response spends the initial connection window, complete with END_STREAM',
      )
         ->expect([$spent['streams'], ($spent['bodies'][1] ?? '') === $sized(65435)])
         ->to->be([[1 => [65435, true]], true])
         ->assert();

      // @ Three 60-octet responses share the 100 octets left
      $Client->send($open(3, '/sized/60') . $open(5, '/sized/60') . $open(7, '/sized/60'));
      $first = $collect($Client, 100);
      yield new Assertion(
         description: '100 octets of connection credit → 60 (END_STREAM) + 40 + 0 across three streams, never more',
      )
         ->expect([$first['total'], $first['streams']])
         ->to->be([100, [3 => [60, true], 5 => [40, false]]])
         ->assert();

      // @ No credit left: nothing flows without a connection WINDOW_UPDATE
      $stalled = $collect($Client, 0, 0.5);
      yield new Assertion(
         description: 'Exhausted connection window → no DATA until a connection WINDOW_UPDATE',
      )
         ->expect($stalled['total'])
         ->to->be(0)
         ->assert();

      // @ 30 octets of credit: the 20 left of stream 5, then 10 of stream 7
      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 30)));
      $second = $collect($Client, 30);
      yield new Assertion(
         description: 'Connection WINDOW_UPDATE(30) → exactly 30 octets: 20 (END_STREAM) on stream 5, 10 on stream 7',
      )
         ->expect([$second['total'], $second['streams']])
         ->to->be([30, [5 => [20, true], 7 => [10, false]]])
         ->assert();

      // @ Ample credit: only the 50 octets still owed
      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1000)));
      $third = $collect($Client, 50);
      yield new Assertion(
         description: 'Connection WINDOW_UPDATE(1000) → the last 50 octets of stream 7 with END_STREAM',
      )
         ->expect([$third['total'], $third['streams']])
         ->to->be([50, [7 => [50, true]]])
         ->assert();

      // @ Byte-exact reassembly across the three credit steps
      $bodies = [];
      foreach ([3, 5, 7] as $stream) {
         $bodies[$stream] = ($first['bodies'][$stream] ?? '')
            . ($second['bodies'][$stream] ?? '')
            . ($third['bodies'][$stream] ?? '');
      }
      yield new Assertion(
         description: 'Every stream reassembles its exact 60-octet body',
      )
         ->expect($bodies)
         ->to->be([3 => $sized(60), 5 => $sized(60), 7 => $sized(60)])
         ->assert();

      $Client->close();
   })
);
