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
 * The deferring mode of Authentication over HTTP/2: every stream runs its
 * guard chain on its own deferral snapshot and is answered on its own
 * stream. The suite's server parks the Bearer lookup 0.4 s for alice, 0.1 s
 * for bob or a refused token, and 3 s for `tok-slow` — past the 1.5 s guard
 * bound.
 *
 * - Leg 1: two authenticated streams in one flight — bob is answered while
 *   alice is still parked.
 * - Leg 2: one write opens a refused token (stream 1), a lookup past the
 *   bound (stream 3) and an authenticated sibling (stream 5); stream 7 opens
 *   after the bound answered. Stream 1 → `:status 401` with the Bearer
 *   challenge; stream 3 → `:status 503` at about the bound; streams 5 and 7
 *   → `200` on their own snapshots — no RST_STREAM, no GOAWAY.
 */
return new Test(
   description: 'It should authenticate, refuse (401) and bound (503) h2 streams on their own snapshots with the deferring Authentication',
   test: new Assertions(Case: function (): Generator {
      $request = static fn (string $token): array => [
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/auth-mode'],
         [':authority', 'localhost:8085'],
         ['authorization', "Bearer {$token}"]
      ];

      // @ Two streams in one flight: alice's lookup parks longer than bob's
      $Client = new Client;
      $Client->send(
         HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode($request('tok-alice')))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode($request('tok-bob')))
      );

      // @ Collect the DATA frames in arrival order
      $responses = [];
      for ($i = 0; $i < 2; $i++) {
         $data = $Client->expect(HTTP2::FRAME_DATA, 3.0);
         if ($data === null) {
            break;
         }
         $responses[] = [$data['stream'], $data['payload']];
      }
      $Client->close();

      yield new Assertion(
         description: 'Each stream answers its own identity on its own snapshot; bob is answered while alice is still parked',
      )
         ->expect($responses)
         ->to->be([[3, 'identity=bob;snapshot=yes'], [1, 'identity=alice;snapshot=yes']])
         ->assert();

      // --- Leg 2: a refusal, a bound and their siblings on one connection

      // ! What each stream got — HEADERS decoded on arrival (one HPACK
      //   context), its end timed from the first write
      $Client = new Client;
      $HPACK = new HPACK(4096);
      $streams = [];
      $goaways = 0;
      $Collect = static function (array $awaited, float $timeout) use ($Client, $HPACK, &$streams, &$goaways, &$started): void {
         $deadline = microtime(true) + $timeout;

         while (true) {
            // ? Every awaited stream ended or was reset
            $pending = false;
            foreach ($awaited as $stream) {
               $state = $streams[$stream] ?? null;
               if ($state === null || ($state['ended'] === false && $state['reset'] === false)) {
                  $pending = true;
                  break;
               }
            }
            if ($pending === false || microtime(true) >= $deadline) {
               return;
            }

            $frame = $Client->frame($deadline - microtime(true));
            // ? Timed out or the connection closed
            if ($frame === null) {
               return;
            }
            if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
               $goaways++;
               continue;
            }
            if ($frame['stream'] === 0) {
               continue;
            }

            $id = $frame['stream'];
            $state = $streams[$id] ?? ['status' => '', 'challenge' => '', 'body' => '', 'ended' => false, 'reset' => false, 'elapsed' => 0.0];
            if ($frame['type'] === HTTP2::FRAME_HEADERS) {
               foreach ($HPACK->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  if ($name === ':status') {
                     $state['status'] = $value;
                  }
                  else if ($name === 'www-authenticate') {
                     $state['challenge'] = $value;
                  }
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA) {
               $state['body'] .= $frame['payload'];
            }
            else if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
               $state['reset'] = true;
            }
            if (
               ($frame['type'] === HTTP2::FRAME_HEADERS || $frame['type'] === HTTP2::FRAME_DATA)
               && ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            ) {
               $state['ended'] = true;
               $state['elapsed'] = microtime(true) - $started;
            }
            $streams[$id] = $state;
         }
      };

      // @ One write: a refused token, a lookup past the bound, an authenticated sibling
      $started = microtime(true);
      $Client->send(
         HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode($request('tok-nobody')))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode($request('tok-slow')))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, HPACK::encode($request('tok-bob')))
      );
      $Collect([1, 3, 5], 5.0);

      // @ A sibling opened after the bound answered, on the same connection
      $Client->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, HPACK::encode($request('tok-alice')))
      );
      $Collect([7], 3.0);
      $Client->close();

      $evidence = json_encode(['streams' => $streams, 'goaways' => $goaways]);
      $refused = $streams[1] ?? [];
      $bounded = $streams[3] ?? [];
      $elapsed = $bounded['elapsed'] ?? 9.0;

      yield new Assertion(
         description: 'A refused token → stream 1 answers :status 401 with its Bearer challenge (error="invalid_token") and END_STREAM, never reset',
         fallback: "The refusal did not answer on its stream: {$evidence}"
      )
         ->expect([
            $refused['status'] ?? '',
            str_starts_with($refused['challenge'] ?? '', 'Bearer ') && str_contains($refused['challenge'] ?? '', 'error="invalid_token"'),
            $refused['ended'] ?? false,
            $refused['reset'] ?? true
         ])
         ->to->be(['401', true, true, false])
         ->assert();

      yield new Assertion(
         description: 'A lookup past the 1.5 s guard bound → stream 3 answers :status 503 at about the bound with END_STREAM, never reset',
         fallback: "The bound did not answer on its stream: {$evidence}"
      )
         ->expect([
            $bounded['status'] ?? '',
            $bounded['ended'] ?? false,
            $bounded['reset'] ?? true,
            $elapsed >= 1.4 && $elapsed < 2.9
         ])
         ->to->be(['503', true, false, true])
         ->assert();

      yield new Assertion(
         description: 'Sibling streams unaffected: stream 5 (in flight across both) and stream 7 (opened after the 503) → 200 on their own snapshots, no GOAWAY',
         fallback: "A sibling stream was disturbed: {$evidence}"
      )
         ->expect([
            [$streams[5]['status'] ?? '', $streams[5]['body'] ?? '', $streams[5]['ended'] ?? false],
            [$streams[7]['status'] ?? '', $streams[7]['body'] ?? '', $streams[7]['ended'] ?? false],
            $goaways
         ])
         ->to->be([
            ['200', 'identity=bob;snapshot=yes', true],
            ['200', 'identity=alice;snapshot=yes', true],
            0
         ])
         ->assert();
   })
);
