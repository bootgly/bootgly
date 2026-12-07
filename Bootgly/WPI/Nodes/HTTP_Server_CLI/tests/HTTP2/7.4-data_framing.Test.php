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
 * DATA framing of a response body (RFC 9113 §4.2, §6.1) with flow control
 * out of the way (windows at 2^31-1):
 *
 * - No DATA payload exceeds the peer's SETTINGS_MAX_FRAME_SIZE — the 16,384
 *   default, or a larger value the peer advertises. At the edge, a body of
 *   exactly the frame size is one DATA frame and one octet more splits into
 *   the frame size + 1 (16,384 / 16,385 at the default, 20,000 / 20,001 at
 *   20,000).
 * - One decoder callback serializes at most `Decoder_HTTP2::DATA_BATCH`
 *   (1 MiB) of DATA, 9-octet frame headers included: at the 16,384 frame
 *   size, 63 full frames leave room for a 15,808-octet 64th one; at the
 *   16,777,215 maximum, the first frame carries 1,048,567 octets (the batch
 *   less its header) — a body of exactly 1,048,567 octets is one frame,
 *   1,048,568 splits into 1,048,567 + 1. The rest follows on a later reactor
 *   turn, in a fresh batch.
 * - END_STREAM rides on the last DATA frame only; the reassembled body is
 *   byte-exact.
 */
return new Test(
   description: 'It should split h2 response DATA at the peer frame size and the per-callback batch, END_STREAM on the last frame only',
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

      // ! Flow control out of the way: both send windows at 2^31-1
      $wide = static function (Client $Client, string $settings = ''): void {
         $Client->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 2147483647) . $settings);
         $Client->expect(HTTP2::FRAME_SETTINGS);
         $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 2147483647 - 65535)));
      };

      // --- Default peer frame size (16,384)

      $Client = new Client;
      $wide($Client);

      // @ A body past the frame size
      $Client->send($open(1, '/sized/40000'));
      $split = $collect($Client, 40000);
      yield new Assertion(
         description: '40,000-octet body at frame size 16,384 → 16,384 + 16,384 + 7,232, END_STREAM on the last only',
      )
         ->expect([$split['frames'], ($split['bodies'][1] ?? '') === $sized(40000)])
         ->to->be([[[1, 16384, false], [1, 16384, false], [1, 7232, true]], true])
         ->assert();

      // @ A body past the per-callback batch
      $Client->send($open(3, '/sized/1310720'));
      $batched = $collect($Client, 1310720);
      yield new Assertion(
         description: '1.25 MiB body at frame size 16,384 → 63 × 16,384 + 15,808 (1 MiB batch), then 16 × 16,384 + 576',
      )
         ->expect([$batched['frames'], ($batched['bodies'][3] ?? '') === $sized(1310720)])
         ->to->be([
            [
               ...array_fill(0, 63, [3, 16384, false]),
               [3, 15808, false],
               ...array_fill(0, 16, [3, 16384, false]),
               [3, 576, true]
            ],
            true
         ])
         ->assert();

      // @ The frame-size edge: exactly 16,384 octets, then one more
      $Client->send($open(5, '/sized/16384'));
      $edge = $collect($Client, 16384);
      $Client->send($open(7, '/sized/16385'));
      $over = $collect($Client, 16385);
      yield new Assertion(
         description: 'Frame-size edge at 16,384 → a 16,384-octet body is one frame; 16,385 → 16,384 + 1',
      )
         ->expect([
            $edge['frames'],
            $over['frames'],
            ($edge['bodies'][5] ?? '') === $sized(16384) && ($over['bodies'][7] ?? '') === $sized(16385)
         ])
         ->to->be([[[5, 16384, true]], [[7, 16384, false], [7, 1, true]], true])
         ->assert();
      $Client->close();

      // --- A larger peer frame size (20,000)

      $Client = new Client;
      $wide($Client, pack('nN', HTTP2::SETTINGS_MAX_FRAME_SIZE, 20000));

      $Client->send($open(1, '/sized/40000'));
      $split = $collect($Client, 40000);
      yield new Assertion(
         description: '40,000-octet body at frame size 20,000 → 20,000 + 20,000, END_STREAM on the last only',
      )
         ->expect([$split['frames'], ($split['bodies'][1] ?? '') === $sized(40000)])
         ->to->be([[[1, 20000, false], [1, 20000, true]], true])
         ->assert();

      // @ The frame-size edge: exactly 20,000 octets, then one more
      $Client->send($open(3, '/sized/20000'));
      $edge = $collect($Client, 20000);
      $Client->send($open(5, '/sized/20001'));
      $over = $collect($Client, 20001);
      yield new Assertion(
         description: 'Frame-size edge at 20,000 → a 20,000-octet body is one frame; 20,001 → 20,000 + 1',
      )
         ->expect([
            $edge['frames'],
            $over['frames'],
            ($edge['bodies'][3] ?? '') === $sized(20000) && ($over['bodies'][5] ?? '') === $sized(20001)
         ])
         ->to->be([[[3, 20000, true]], [[5, 20000, false], [5, 1, true]], true])
         ->assert();
      $Client->close();

      // --- The largest peer frame size (16,777,215)

      $Client = new Client;
      $wide($Client, pack('nN', HTTP2::SETTINGS_MAX_FRAME_SIZE, 16777215));

      $Client->send($open(1, '/sized/1572864'));
      $batched = $collect($Client, 1572864);
      yield new Assertion(
         description: '1.5 MiB body at frame size 16,777,215 → 1,048,567 (1 MiB batch less its header) + 524,297',
      )
         ->expect([$batched['frames'], ($batched['bodies'][1] ?? '') === $sized(1572864)])
         ->to->be([[[1, 1048567, false], [1, 524297, true]], true])
         ->assert();

      // @ The batch edge: exactly the batch less its header, then one more
      $Client->send($open(3, '/sized/1048567'));
      $edge = $collect($Client, 1048567);
      $Client->send($open(5, '/sized/1048568'));
      $over = $collect($Client, 1048568);
      yield new Assertion(
         description: 'Batch edge at frame size 16,777,215 → a 1,048,567-octet body is one frame; 1,048,568 → 1,048,567 + 1',
      )
         ->expect([
            $edge['frames'],
            $over['frames'],
            ($edge['bodies'][3] ?? '') === $sized(1048567) && ($over['bodies'][5] ?? '') === $sized(1048568)
         ])
         ->to->be([[[3, 1048567, true]], [[5, 1048567, false], [5, 1, true]], true])
         ->assert();
      $Client->close();
   })
);
