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
 * Window boundary: a body exactly as large as the send window still
 * available is sent whole, in one DATA frame carrying END_STREAM; a body one
 * octet larger sends the window's octets without END_STREAM and the last
 * octet only after a WINDOW_UPDATE grants it (RFC 9113 §6.9).
 *
 * - Leg 1 bounds the STREAM window (SETTINGS_INITIAL_WINDOW_SIZE 300) with a
 *   300- and a 301-octet response.
 * - Leg 2 bounds the CONNECTION window (stream windows wide open): a first
 *   response spends the initial 65,535 octets down to 500; a 500-octet
 *   response then fits it exactly; after a connection WINDOW_UPDATE of 500, a
 *   501-octet response is one octet short.
 */
return new Test(
   description: 'It should send a body equal to the h2 send window whole and hold the octet past it for WINDOW_UPDATE',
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

      // --- Leg 1: the stream window

      $Client = new Client;
      $Client->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 300));
      $Client->expect(HTTP2::FRAME_SETTINGS);

      // @ Exactly the stream window
      $Client->send($open(1, '/sized/300'));
      $exact = $collect($Client, 300);
      yield new Assertion(
         description: 'Stream window 300, body 300 → one 300-octet DATA frame with END_STREAM',
      )
         ->expect([$exact['frames'], ($exact['bodies'][1] ?? '') === $sized(300)])
         ->to->be([[[1, 300, true]], true])
         ->assert();

      // @ One octet past the stream window
      $Client->send($open(3, '/sized/301'));
      $short = $collect($Client, 300, 0.5);
      yield new Assertion(
         description: 'Stream window 300, body 301 → 300 octets without END_STREAM, then nothing',
      )
         ->expect($short['frames'])
         ->to->be([[3, 300, false]])
         ->assert();

      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 1)));
      $last = $collect($Client, 1);
      yield new Assertion(
         description: 'Stream WINDOW_UPDATE(1) → the last octet with END_STREAM, body byte-exact',
      )
         ->expect([
            $last['frames'],
            ($short['bodies'][3] ?? '') . ($last['bodies'][3] ?? '') === $sized(301)
         ])
         ->to->be([[[3, 1, true]], true])
         ->assert();
      $Client->close();

      // --- Leg 2: the connection window

      $Client = new Client;
      $Client->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 1 << 30));
      $Client->expect(HTTP2::FRAME_SETTINGS);

      // @ Spend the initial connection window down to 500 octets
      $Client->send($open(1, '/sized/65035'));
      $spent = $collect($Client, 65035);
      yield new Assertion(
         description: 'A 65,035-octet response leaves 500 octets of connection window',
      )
         ->expect($spent['streams'])
         ->to->be([1 => [65035, true]])
         ->assert();

      // @ Exactly the connection window
      $Client->send($open(3, '/sized/500'));
      $exact = $collect($Client, 500);
      yield new Assertion(
         description: 'Connection window 500, body 500 → one 500-octet DATA frame with END_STREAM',
      )
         ->expect([$exact['frames'], ($exact['bodies'][3] ?? '') === $sized(500)])
         ->to->be([[[3, 500, true]], true])
         ->assert();

      // @ One octet past the connection window
      $Client->send(
         Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 500))
         . $open(5, '/sized/501')
      );
      $short = $collect($Client, 500, 0.5);
      yield new Assertion(
         description: 'Connection window 500, body 501 → 500 octets without END_STREAM, then nothing',
      )
         ->expect($short['frames'])
         ->to->be([[5, 500, false]])
         ->assert();

      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1)));
      $last = $collect($Client, 1);
      yield new Assertion(
         description: 'Connection WINDOW_UPDATE(1) → the last octet with END_STREAM, body byte-exact',
      )
         ->expect([
            $last['frames'],
            ($short['bodies'][5] ?? '') . ($last['bodies'][5] ?? '') === $sized(501)
         ])
         ->to->be([[[5, 1, true]], true])
         ->assert();
      $Client->close();
   })
);
