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
 * A SETTINGS_INITIAL_WINDOW_SIZE decrease applies to the streams already open
 * and can leave a stream window negative (RFC 9113 §6.9.2): no DATA flows on
 * that stream until WINDOW_UPDATEs bring it above zero, and then exactly the
 * positive credit flows.
 *
 * Initial window 100; a 150-octet response sends 100 and parks 50 (stream
 * window 0). SETTINGS lowers the initial window to 40: the open stream's
 * window becomes 0 + (40 - 100) = -60. WINDOW_UPDATE(50) → -10, nothing;
 * WINDOW_UPDATE(30) → +20, 20 octets; WINDOW_UPDATE(100) → the last 30 with
 * END_STREAM. A stream opened after the decrease starts at 40.
 */
return new Test(
   description: 'It should hold DATA on an h2 stream whose window a SETTINGS decrease drove negative until WINDOW_UPDATE lifts it above zero',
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

      $Client = new Client;
      $Client->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 100));
      $Client->expect(HTTP2::FRAME_SETTINGS);

      // @ Spend the whole stream window: 100 sent, 50 parked
      $Client->send($open(1, '/sized/150'));
      $first = $collect($Client, 100, 0.5);
      yield new Assertion(
         description: 'Stream window 100, body 150 → 100 octets without END_STREAM, then nothing',
      )
         ->expect($first['frames'])
         ->to->be([[1, 100, false]])
         ->assert();

      // @ Lower the initial window by 60: the open stream goes to -60,
      //   then a WINDOW_UPDATE of 50 leaves it at -10
      $Client->send(
         Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 40))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 50))
      );
      $negative = $collect($Client, 0, 0.5);
      yield new Assertion(
         description: 'Window 0 - 60 + 50 = -10 → no DATA while the stream window is not positive',
      )
         ->expect($negative['frames'])
         ->to->be([])
         ->assert();

      // @ +30 → 20 octets of positive credit
      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 30)));
      $second = $collect($Client, 20);
      yield new Assertion(
         description: 'WINDOW_UPDATE(30) on a -10 window → exactly 20 octets, no END_STREAM',
      )
         ->expect($second['frames'])
         ->to->be([[1, 20, false]])
         ->assert();

      // @ Ample credit → the last 30 octets
      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 100)));
      $third = $collect($Client, 30);
      yield new Assertion(
         description: 'WINDOW_UPDATE(100) → the last 30 octets with END_STREAM, body byte-exact',
      )
         ->expect([
            $third['frames'],
            ($first['bodies'][1] ?? '') . ($second['bodies'][1] ?? '') . ($third['bodies'][1] ?? '') === $sized(150)
         ])
         ->to->be([[[1, 30, true]], true])
         ->assert();

      // @ A stream opened after the decrease starts at the new initial window
      $Client->send($open(3, '/sized/50'));
      $fresh = $collect($Client, 40, 0.5);
      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 10)));
      $rest = $collect($Client, 10);
      yield new Assertion(
         description: 'New stream after the decrease → 40 octets, then the last 10 on WINDOW_UPDATE(10)',
      )
         ->expect([
            $fresh['frames'],
            $rest['frames'],
            ($fresh['bodies'][3] ?? '') . ($rest['bodies'][3] ?? '') === $sized(50)
         ])
         ->to->be([[[3, 40, false]], [[3, 10, true]], true])
         ->assert();
      $Client->close();
   })
);
