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
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * A response body is admitted under the worker's buffer budget before its
 * stream adopts it: `Encoder_HTTP2` reserves the body's footprint through
 * `Decoder_HTTP2::permit()` — a small body too, one that fits the send
 * windows and a single DATA frame. Refused, only that stream is reset
 * (RST_STREAM ENHANCE_YOUR_CALM) and torn down — closed, which notifies the
 * owners attached to it, dropped from the connection's streams, its
 * concurrency slot released; the connection and its other streams live on.
 * This case presses the worker budget; 7.7 presses the per-connection cap
 * `permit()` also enforces (`TCP_Server_CLI::$maxPendingBytes`).
 *
 * The suite's `/pressure/<n>` route attaches a counting teardown owner to
 * its stream (`Ownership`) and reserves all but 8 KiB of the worker's
 * `Buffers` budget — room for request heads, not for a 10,000-octet body
 * (about 12 KiB once weighed) — then answers n octets. `/pressure-restore`
 * releases the reservation, over a new connection when the first one did
 * not (a failed run must not leave the worker pressed). `/streams-report`
 * answers how many streams its connection holds and how many teardowns the
 * owner counted since the last report. Two connections, default SETTINGS
 * (stream windows 65,535, frame size 16,384), their connection windows
 * opened wide. The second one asks `/streams-report` before the pressure:
 * its first header block reserves its HPACK table, which the pressure leaves
 * no room for, and the teardown count starts from 0.
 *
 * - Stream 1 asks 100,000 octets: 65,535 flow (its stream window), the other
 *   34,465 park behind it.
 * - Stream 3, `/pressure/10000` → RST_STREAM(ENHANCE_YOUR_CALM); over the
 *   whole record no DATA, no END_STREAM, no frame after the reset.
 * - The second connection, under the same pressure, in one write:
 *   `Decoder_HTTP2::$streams` + 1 streams of `/pressure/10000` — one past the
 *   concurrency cap — then a 100-octet body → each of those streams
 *   RST_STREAM(ENHANCE_YOUR_CALM), no other reset (no REFUSED_STREAM), and
 *   the body served whole; then `/streams-report` → its own stream the only
 *   one the connection holds, and one teardown for each `/pressure/10000`
 *   stream (stream 3 and the burst): a refused stream is torn down, never
 *   held against the cap.
 * - Stream 5, under the same pressure, a 100-octet body → served whole.
 * - Stream 7 releases the reservation; stream 1 stayed parked at its window.
 * - A WINDOW_UPDATE on stream 1 → its 34,465 parked octets with END_STREAM,
 *   the 100,000-octet body byte-exact.
 * - Stream 9, `/sized/10000` → the refused size, served whole.
 * - No GOAWAY, and no RST_STREAM but stream 3's.
 */
return new Test(
   description: 'It should reset only its own h2 stream when a small response is refused its buffer reservation under worker pressure',
   test: new Assertions(Case: function (): Generator {
      // ! The `/sized/<n>` body: every 8-byte block spells its own offset
      $Sized = static function (int $size): string {
         $body = '';
         for ($offset = 0; $offset < $size; $offset += 8) {
            $body .= sprintf('%08x', $offset);
         }

         return substr($body, 0, $size);
      };
      $Open = static fn (int $stream, string $path): string => Frame::pack(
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

      $Client = new Client;
      $Burst = new Client;
      // ! Every frame each connection got, in order, by connection
      $frames = [];
      $Read = static function (Client $Connection, float $timeout) use (&$frames): bool {
         $frame = $Connection->frame($timeout);
         if ($frame === null) {
            return false;
         }
         $frames[spl_object_id($Connection)][] = $frame;

         return true;
      };
      /**
       * What one stream of a connection got so far: its `:status`, DATA
       * octets and body, END_STREAM, the RST_STREAM error code, and how many
       * frames followed that reset.
       *
       * @return array{status: string, octets: int, body: string, ended: bool, reset: null|int, late: int}
       */
      $Inspect = static function (Client $Connection, int $stream) use (&$frames): array {
         $state = ['status' => '', 'octets' => 0, 'body' => '', 'ended' => false, 'reset' => null, 'late' => 0];

         // @@
         foreach ($frames[spl_object_id($Connection)] ?? [] as $frame) {
            if ($frame['stream'] !== $stream) {
               continue;
            }
            // ? A frame after the stream's RST_STREAM
            if ($state['reset'] !== null) {
               $state['late']++;
            }

            if ($frame['type'] === HTTP2::FRAME_HEADERS) {
               foreach ((new HPACK)->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  if ($name === ':status') {
                     $state['status'] = $value;
                  }
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA) {
               $state['octets'] += strlen($frame['payload']);
               $state['body'] .= $frame['payload'];
            }
            else if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
               $state['reset'] = unpack('N', $frame['payload'])[1] ?? null;
               continue;
            }
            else {
               continue;
            }

            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $state['ended'] = true;
            }
         }

         // :
         return $state;
      };
      // ! Read `$Connection` until `$stream` ends, is reset or got `$octets`
      //   DATA octets — or 3 s pass
      $Await = static function (Client $Connection, int $stream, int $octets = PHP_INT_MAX) use ($Read, $Inspect): array {
         $deadline = microtime(true) + 3.0;
         $state = $Inspect($Connection, $stream);

         // @@
         while ($state['ended'] === false && $state['reset'] === null && $state['octets'] < $octets) {
            if ($Read($Connection, $deadline - microtime(true)) === false) {
               break;
            }
            $state = $Inspect($Connection, $stream);
         }

         // :
         return $state;
      };
      /**
       * A connection's record: its GOAWAYs, and every RST_STREAM as
       * `[stream, error code]`, in order.
       *
       * @return array{0: int, 1: array<int, array{0: int, 1: null|int}>}
       */
      $Tally = static function (Client $Connection) use (&$frames): array {
         $goaways = 0;
         $resets = [];

         // @@
         foreach ($frames[spl_object_id($Connection)] ?? [] as $frame) {
            if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
               $goaways++;
            }
            else if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
               $resets[] = [$frame['stream'], unpack('N', $frame['payload'])[1] ?? null];
            }
         }

         // :
         return [$goaways, $resets];
      };

      // @ Every exchange first: the reservation is released before any
      //   assertion. Default SETTINGS; the connection windows opened wide, so
      //   only the stream windows bound DATA
      $released = false;
      try {
         $Client->preface();
         $Client->expect(HTTP2::FRAME_SETTINGS);
         $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 2147483647 - 65535)));

         // @ The second connection: its HPACK table reserved before the
         //   pressure, and the teardown count started from 0
         $Burst->preface();
         $Burst->expect(HTTP2::FRAME_SETTINGS);
         $Burst->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 2147483647 - 65535)));
         $Burst->send($Open(1, '/streams-report'));
         $Await($Burst, 1);

         // @ Stream 1: 65,535 octets flow, 34,465 park behind its stream window
         $Client->send($Open(1, '/sized/100000'));
         $Await($Client, 1, 65535);

         // @ Stream 3: worker pressure; 10,000 octets fit the windows and one
         //   frame
         $Client->send($Open(3, '/pressure/10000'));
         $Await($Client, 3);

         // @ The second connection, under the same pressure: one stream more
         //   than the concurrency cap admits at once, each refused, then a
         //   100-octet body — one write, served in order
         $count = Decoder_HTTP2::$streams + 1;
         $last = 1 + 2 * $count;
         $batch = '';
         for ($stream = 3; $stream <= $last; $stream += 2) {
            $batch .= $Open($stream, '/pressure/10000');
         }
         $batch .= $Open($last + 2, '/sized/100');
         $Burst->send($batch);
         $survivor = $Await($Burst, $last + 2);
         [$burstGoaways, $burstResets] = $Tally($Burst);

         // @ Then what the second connection still holds, and the teardowns
         //   the `/pressure/10000` streams ran
         $Burst->send($Open($last + 4, '/streams-report'));
         $census = $Await($Burst, $last + 4);
         $Burst->close();

         // @ Stream 5: the same pressure; 100 octets fit the room left
         $Client->send($Open(5, '/sized/100'));
         $small = $Await($Client, 5);

         // @ Stream 7: the reservation released
         $Client->send($Open(7, '/pressure-restore'));
         $restored = $Await($Client, 7);
         $released = $restored['body'] === 'restored';
         $parked = $Inspect($Client, 1);

         // @ Stream 1 resumes on its WINDOW_UPDATE
         $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 34465)));
         $resumed = $Await($Client, 1);

         // @ Stream 9: the refused size, without pressure
         $Client->send($Open(9, '/sized/10000'));
         $served = $Await($Client, 9);

         // @@ Then anything still in flight (a late GOAWAY, RST_STREAM or
         //    frame on stream 3)
         while ($Read($Client, 0.3)) {
            // ...
         }
      }
      finally {
         $Client->close();
         // ! Closing a closed client is a no-op
         $Burst->close();

         // ? The first connection did not release the reservation: a new one
         //   does, so the cases after this one run under the worker's whole
         //   budget (its HPACK table fits the room the closed connections
         //   gave back)
         if ($released === false) {
            $Fallback = new Client;
            $Fallback->preface();
            $Fallback->expect(HTTP2::FRAME_SETTINGS);
            $Fallback->send($Open(1, '/pressure-restore'));
            $Fallback->expect(HTTP2::FRAME_DATA, 3.0);
            $Fallback->close();
         }
      }

      // ! The second connection's resets: the refused streams that missed
      //   their ENHANCE_YOUR_CALM, and any other reset
      $calmed = [];
      $others = [];
      foreach ($burstResets as [$stream, $code]) {
         if ($code === Errors::EnhanceYourCalm->value && $stream <= $last) {
            $calmed[] = $stream;
            continue;
         }
         $others[] = [$stream, $code];
      }
      $missed = array_values(array_diff(range(3, $last, 2), $calmed));
      // ! Every `/pressure/10000` stream: stream 3 and the burst
      $teardowns = $count + 1;

      // ! Stream 3 over the whole record, and the connection-level record
      $refused = $Inspect($Client, 3);
      [$goaways, $resets] = $Tally($Client);

      yield new Assertion(
         description: 'Stream 3, a 10,000-octet body under worker pressure → RST_STREAM(ENHANCE_YOUR_CALM); over the whole record no DATA, no END_STREAM, no frame after the reset',
      )
         ->expect([$refused['reset'], $refused['octets'], $refused['ended'], $refused['late']])
         ->to->be([Errors::EnhanceYourCalm->value, 0, false, 0])
         ->assert();

      yield new Assertion(
         description: "The second connection, under the same pressure: {$count} streams, one past the concurrency cap → each RST_STREAM(ENHANCE_YOUR_CALM), no other reset (no REFUSED_STREAM); then a 100-octet body → :status 200, byte-exact, END_STREAM; no GOAWAY up to it",
      )
         ->expect([$missed, $others, $survivor['status'], $survivor['body'] === $Sized(100), $survivor['ended'], $survivor['reset'], $burstGoaways])
         ->to->be([[], [], '200', true, true, null, 0])
         ->assert();

      yield new Assertion(
         description: "Then /streams-report on the second connection → its own stream the only one the connection holds (no refused stream kept), and one teardown for each of the {$teardowns} /pressure/10000 streams (stream 3 and the burst): each refused stream closed, the owner attached to it notified",
      )
         ->expect([$census['status'], $census['body']])
         ->to->be(['200', "streams=1;teardowns={$teardowns}"])
         ->assert();

      yield new Assertion(
         description: 'Stream 5, under the same pressure, a 100-octet body → :status 200, whole and byte-exact, END_STREAM',
      )
         ->expect([$small['status'], $small['body'] === $Sized(100), $small['ended'], $small['reset']])
         ->to->be(['200', true, true, null])
         ->assert();

      yield new Assertion(
         description: 'Stream 7 releases the reservation; stream 1 stayed parked at its 65,535-octet window',
      )
         ->expect([$restored['status'], $restored['body'], $restored['ended'], $parked['octets'], $parked['ended'], $parked['reset']])
         ->to->be(['200', 'restored', true, 65535, false, null])
         ->assert();

      yield new Assertion(
         description: 'WINDOW_UPDATE on stream 1 → its 34,465 parked octets with END_STREAM, the 100,000-octet body byte-exact',
      )
         ->expect([$resumed['octets'], $resumed['ended'], $resumed['reset'], $resumed['body'] === $Sized(100000)])
         ->to->be([100000, true, null, true])
         ->assert();

      yield new Assertion(
         description: 'Stream 9, the refused size without pressure → :status 200, 10,000 octets byte-exact, END_STREAM',
      )
         ->expect([$served['status'], $served['body'] === $Sized(10000), $served['ended'], $served['reset']])
         ->to->be(['200', true, true, null])
         ->assert();

      yield new Assertion(
         description: "The connection lives: no GOAWAY, no RST_STREAM but stream 3's",
      )
         ->expect([$goaways, $resets])
         ->to->be([0, [[3, Errors::EnhanceYourCalm->value]]])
         ->assert();
   })
);
