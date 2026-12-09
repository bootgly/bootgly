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
 * The HTTP/2 twin of the HTTP/1 framing regression (Security 36.01): the
 * encoder alone owns response framing over h2. `/framing` supplies
 * Content-Length and Transfer-Encoding through every Header insertion
 * source — prepare (the `$Response()` headers), set, append, queue and the
 * worker-persistent preset — in mixed letter case. Every response must carry
 * exactly one `content-length`, equal to its DATA octets (to the octets a GET
 * would carry, for HEAD), and no `transfer-encoding` (RFC 9113 §8.2.2).
 * Beside the framing presets, `/framing` presets the non-framing
 * `X-Framing-Preset: live`: the encoder masks the framing ones, so this one
 * is what the wire shows while the presets are live.
 *
 * - Streams 1 and 3: two `/framing` responses on one connection (the second
 *   one replays memoized header state), END_STREAM on their DATA frame.
 * - Stream 5: HEAD `/framing` — HEADERS with END_STREAM, no DATA.
 * - Stream 7: another route while the framing presets are still live
 *   (`x-framing-preset: live`).
 * - Stream 9 removes the presets (`/framing-restore`): it and stream 11 are
 *   served without them (no `x-framing-preset`).
 * - Streams 13 (GET) and 15 (HEAD): `/framing-length` supplies
 *   Content-Length alone (prepare, set, append, queue; no Transfer-Encoding)
 *   — the one shape where only the Content-Length framing bit is set, which
 *   the encoder must still own.
 * - No frame on any stream after its END_STREAM — none an exchange skipped,
 *   none in the 0.3 s after the last one: no DATA after the HEAD response.
 */
return new Test(
   description: 'It should own content-length and transfer-encoding on h2 responses whatever framing the application supplies',
   test: new Assertions(Case: function (): Generator {
      // ! Every frame an exchange skipped: `[stream, type]` of each frame on a
      //   non-zero stream other than the one it awaited — exchanges run one
      //   at a time, so that stream had already ended
      $stray = [];
      /**
       * One request; its response's framing fields, control fields, DATA and
       * how the stream ended: the frame that carried END_STREAM (`HEADERS` or
       * `DATA`), `RST_STREAM`, or null when nothing ended it within 3 s.
       *
       * @return array{content-length: array<int, string>, transfer-encoding: array<int, string>, control: array<int, string>, preset: array<int, string>, body: string, data: int, end: null|string}
       */
      $Exchange = static function (Client $Client, int $stream, string $method, string $path) use (&$stray): array {
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode([
               [':method', $method],
               [':scheme', 'http'],
               [':path', $path],
               [':authority', 'localhost:8085']
            ])
         ));

         // @@ Until this stream ends: HPACK blocks are context-free
         $fields = [];
         $body = '';
         $data = 0;
         $end = null;
         $deadline = microtime(true) + 3.0;
         while ($end === null && microtime(true) < $deadline) {
            $frame = $Client->frame($deadline - microtime(true));
            if ($frame === null) {
               break;
            }
            // ? Another stream's frame (stream 0 carries connection control)
            if ($frame['stream'] !== $stream) {
               if ($frame['stream'] !== 0) {
                  $stray[] = [$frame['stream'], $frame['type']];
               }
               continue;
            }
            // ? A reset ends the stream too
            if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
               $end = 'RST_STREAM';
               break;
            }

            if ($frame['type'] === HTTP2::FRAME_HEADERS) {
               foreach ((new HPACK)->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  $fields[$name][] = $value;
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA) {
               $body .= $frame['payload'];
               $data++;
            }
            else {
               continue;
            }

            // @ END_STREAM: note the frame that carried it
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $end = $frame['type'] === HTTP2::FRAME_HEADERS ? 'HEADERS' : 'DATA';
            }
         }

         // :
         return [
            'content-length' => $fields['content-length'] ?? [],
            'transfer-encoding' => $fields['transfer-encoding'] ?? [],
            'control' => $fields['x-framing-control'] ?? [],
            'preset' => $fields['x-framing-preset'] ?? [],
            'body' => $body,
            'data' => $data,
            'end' => $end
         ];
      };

      // @ Every exchange first: the presets are removed before any assertion
      $Client = new Client;
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS);

      $first = $Exchange($Client, 1, 'GET', '/framing');
      $second = $Exchange($Client, 3, 'GET', '/framing');
      $head = $Exchange($Client, 5, 'HEAD', '/framing');
      $preset = $Exchange($Client, 7, 'GET', '/framing-preset');
      $restore = $Exchange($Client, 9, 'GET', '/framing-restore');
      $after = $Exchange($Client, 11, 'GET', '/framing-after');
      $length = $Exchange($Client, 13, 'GET', '/framing-length');
      $lengthHead = $Exchange($Client, 15, 'HEAD', '/framing-length');

      // @@ Then anything still in flight on a stream, until 0.3 s of silence
      while (($frame = $Client->frame(0.3)) !== null) {
         if ($frame['stream'] !== 0) {
            $stray[] = [$frame['stream'], $frame['type']];
         }
      }
      $Client->close();

      $owned = [
         'content-length' => ['3'],
         'transfer-encoding' => [],
         'control' => ['preserved'],
         'preset' => ['live'],
         'body' => 'abc',
         'data' => 1,
         'end' => 'DATA'
      ];
      yield new Assertion(
         description: 'GET /framing → one content-length: 3, no transfer-encoding, control fields and body kept, END_STREAM on the DATA',
      )
         ->expect($first)
         ->to->be($owned)
         ->assert();

      yield new Assertion(
         description: 'A second GET /framing on the same connection → the same single encoder-owned framing',
      )
         ->expect($second)
         ->to->be($owned)
         ->assert();

      yield new Assertion(
         description: 'HEAD /framing → one content-length: 3 (the GET body), no transfer-encoding, END_STREAM on its HEADERS frame, no DATA ahead of it',
      )
         ->expect($head)
         ->to->be([
            'content-length' => ['3'],
            'transfer-encoding' => [],
            'control' => ['preserved'],
            'preset' => ['live'],
            'body' => '',
            'data' => 0,
            'end' => 'HEADERS'
         ])
         ->assert();

      $echo = 'method=GET;uri=/framing-preset;protocol=HTTP/2;body=';
      yield new Assertion(
         description: 'Another route while the framing presets live → one body-derived content-length, no transfer-encoding, the preset still live',
      )
         ->expect($preset)
         ->to->be([
            'content-length' => [(string) strlen($echo)],
            'transfer-encoding' => [],
            'control' => [],
            'preset' => ['live'],
            'body' => $echo,
            'data' => 1,
            'end' => 'DATA'
         ])
         ->assert();

      $echo = 'method=GET;uri=/framing-after;protocol=HTTP/2;body=';
      yield new Assertion(
         description: 'The restore and the route after it → no preset left, one body-derived content-length, no transfer-encoding',
      )
         ->expect([$restore, $after])
         ->to->be([
            [
               'content-length' => ['8'],
               'transfer-encoding' => [],
               'control' => [],
               'preset' => [],
               'body' => 'restored',
               'data' => 1,
               'end' => 'DATA'
            ],
            [
               'content-length' => [(string) strlen($echo)],
               'transfer-encoding' => [],
               'control' => [],
               'preset' => [],
               'body' => $echo,
               'data' => 1,
               'end' => 'DATA'
            ]
         ])
         ->assert();

      yield new Assertion(
         description: 'Content-Length alone (no Transfer-Encoding sourced), GET and HEAD /framing-length → one content-length: 3, no transfer-encoding; DATA END_STREAM on the GET, END_STREAM on the HEAD\'s HEADERS',
      )
         ->expect([$length, $lengthHead])
         ->to->be([
            [
               'content-length' => ['3'],
               'transfer-encoding' => [],
               'control' => ['preserved'],
               'preset' => [],
               'body' => 'abc',
               'data' => 1,
               'end' => 'DATA'
            ],
            [
               'content-length' => ['3'],
               'transfer-encoding' => [],
               'control' => ['preserved'],
               'preset' => [],
               'body' => '',
               'data' => 0,
               'end' => 'HEADERS'
            ]
         ])
         ->assert();

      yield new Assertion(
         description: 'No frame on a stream after its END_STREAM (no DATA after the HEAD response) — none skipped by the exchanges, none in the 0.3 s after the last',
      )
         ->expect($stray)
         ->to->be([])
         ->assert();
   })
);
