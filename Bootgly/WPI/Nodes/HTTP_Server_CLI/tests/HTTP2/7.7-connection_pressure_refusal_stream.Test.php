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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * The per-connection twin of 7.6: `Decoder_HTTP2::permit()` admits a
 * response body under the connection's retention cap
 * (`TCP_Server_CLI::$maxPendingBytes`) as well as under the worker budget —
 * a small body too, one that fits the send windows and a single DATA frame.
 * The cap weighs what the connection holds: here its HPACK table, its
 * request heads and a parked response tail, each of which `permit()` must
 * count for the body to be refused (its receive carry is empty while a
 * handler answers without deferring, so this case does not pin it). Refused
 * by the connection cap, only that stream is reset (RST_STREAM
 * ENHANCE_YOUR_CALM); the parked tail keeps its wire, and the connection and
 * its other streams live on.
 *
 * The suite's `/connection-pressure/<n>` route sums what the connection
 * holds ledger by ledger — never through `Decoder_HTTP2::weigh()`, the
 * measure `permit()` applies — and lowers the cap to that sum plus the
 * weight of the n octets it then answers, less one octet: room one octet
 * short of a 10,000-octet body (about 12 KiB once weighed), so a `permit()`
 * that leaves out any non-empty ledger admits it. The worker budget keeps its
 * room. `/connection-pressure-restore` puts the cap back, over a new
 * connection when this one did not (a failed run must not leave the cap
 * lowered). One connection, default SETTINGS (stream windows 65,535, frame
 * size 16,384), its connection window opened wide:
 *
 * - Stream 1 asks 100,000 octets: 65,535 flow (its stream window), the other
 *   34,465 park behind it, held by the connection.
 * - Stream 3, `/connection-pressure/10000` → RST_STREAM(ENHANCE_YOUR_CALM);
 *   over the whole record no DATA, no END_STREAM, no frame after the reset.
 * - Stream 5, under the same cap, a 100-octet body → served whole.
 * - Stream 7 restores the cap; stream 1 stayed parked at its window.
 * - A WINDOW_UPDATE on stream 1 → its 34,465 parked octets with END_STREAM,
 *   the 100,000-octet body byte-exact.
 * - Stream 9, `/sized/10000` → the refused size, served whole.
 * - No GOAWAY, and no RST_STREAM but stream 3's.
 */
return new Test(
   description: 'It should reset only its own h2 stream when a small response is refused its buffer reservation under connection pressure',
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
      // ! Every frame the server sends, in order
      $frames = [];
      $Read = static function (float $timeout) use ($Client, &$frames): bool {
         $frame = $Client->frame($timeout);
         if ($frame === null) {
            return false;
         }
         $frames[] = $frame;

         return true;
      };
      /**
       * What one stream got so far: its `:status`, DATA octets and body,
       * END_STREAM, the RST_STREAM error code, and how many frames followed
       * that reset.
       *
       * @return array{status: string, octets: int, body: string, ended: bool, reset: null|int, late: int}
       */
      $Inspect = static function (int $stream) use (&$frames): array {
         $state = ['status' => '', 'octets' => 0, 'body' => '', 'ended' => false, 'reset' => null, 'late' => 0];

         // @@
         foreach ($frames as $frame) {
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
      // ! Read until `$stream` ends, is reset or got `$octets` DATA octets —
      //   or 3 s pass
      $Await = static function (int $stream, int $octets = PHP_INT_MAX) use ($Read, $Inspect): array {
         $deadline = microtime(true) + 3.0;
         $state = $Inspect($stream);

         // @@
         while ($state['ended'] === false && $state['reset'] === null && $state['octets'] < $octets) {
            if ($Read($deadline - microtime(true)) === false) {
               break;
            }
            $state = $Inspect($stream);
         }

         // :
         return $state;
      };

      // @ Every exchange first: the cap is put back before any assertion.
      //   Default SETTINGS; the connection window opened wide, so only the
      //   stream windows bound DATA
      $released = false;
      try {
         $Client->preface();
         $Client->expect(HTTP2::FRAME_SETTINGS);
         $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 2147483647 - 65535)));

         // @ Stream 1: 65,535 octets flow, 34,465 park behind its stream window
         $Client->send($Open(1, '/sized/100000'));
         $Await(1, 65535);

         // @ Stream 3: the cap lowered to what the connection holds plus the
         //   body's weight, less one octet; 10,000 octets fit the windows and
         //   one frame
         $Client->send($Open(3, '/connection-pressure/10000'));
         $Await(3);

         // @ Stream 5: the same cap; 100 octets fit the room left
         $Client->send($Open(5, '/sized/100'));
         $small = $Await(5);

         // @ Stream 7: the cap put back
         $Client->send($Open(7, '/connection-pressure-restore'));
         $restored = $Await(7);
         $released = $restored['body'] === 'restored';
         $parked = $Inspect(1);

         // @ Stream 1 resumes on its WINDOW_UPDATE
         $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 34465)));
         $resumed = $Await(1);

         // @ Stream 9: the refused size, under the cap put back
         $Client->send($Open(9, '/sized/10000'));
         $served = $Await(9);

         // @@ Then anything still in flight (a late GOAWAY, RST_STREAM or
         //    frame on stream 3)
         while ($Read(0.3)) {
            // ...
         }
      }
      finally {
         $Client->close();

         // ? This connection did not put the cap back: a new one does, so
         //   the cases after this one run under the configured cap
         if ($released === false) {
            $Fallback = new Client;
            $Fallback->preface();
            $Fallback->expect(HTTP2::FRAME_SETTINGS);
            $Fallback->send($Open(1, '/connection-pressure-restore'));
            $Fallback->expect(HTTP2::FRAME_DATA, 3.0);
            $Fallback->close();
         }
      }

      // ! Stream 3 over the whole record, and the connection-level record
      $refused = $Inspect(3);
      $goaways = 0;
      $resets = [];
      foreach ($frames as $frame) {
         if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
            $goaways++;
         }
         else if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
            $resets[] = [$frame['stream'], unpack('N', $frame['payload'])[1] ?? null];
         }
      }

      yield new Assertion(
         description: 'Stream 3, a 10,000-octet body weighing one octet more than the room its lowered cap leaves → RST_STREAM(ENHANCE_YOUR_CALM); over the whole record no DATA, no END_STREAM, no frame after the reset',
      )
         ->expect([$refused['reset'], $refused['octets'], $refused['ended'], $refused['late']])
         ->to->be([Errors::EnhanceYourCalm->value, 0, false, 0])
         ->assert();

      yield new Assertion(
         description: 'Stream 5, under the same cap, a 100-octet body → :status 200, whole and byte-exact, END_STREAM',
      )
         ->expect([$small['status'], $small['body'] === $Sized(100), $small['ended'], $small['reset']])
         ->to->be(['200', true, true, null])
         ->assert();

      yield new Assertion(
         description: 'Stream 7 puts the cap back; stream 1 stayed parked at its 65,535-octet window',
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
         description: 'Stream 9, the refused size under the cap put back → :status 200, 10,000 octets byte-exact, END_STREAM',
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
