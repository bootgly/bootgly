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

require_once __DIR__ . '/Client.php';


/**
 * Live HTTP/2 E2E proof of Phase 6b (v1.7.0):
 * - COMPLIANCE H2-1: multiplexed healthy POST on stream 1 + over-cap headers on
 *   stream 3 (HEADERS + CONTINUATION <= 16384/frame, > 16384 decoded, with dynamic
 *   table insertion) -> stream 3 gets 431 (NO GOAWAY), stream 1 completes 200,
 *   and stream 5 uses the dynamic table entry inserted by stream 3;
 * - DEC-18: refused upload (declared CL > maxBodySize) + DATA + late trailing
 *   HEADERS(END_STREAM) -> 413 + RST_STREAM(NO_ERROR), NO GOAWAY, next stream 200;
 * - Buffered $Response->trailers (D6): unary gRPC with body + ['grpc-status' => '0'],
 *   Buffered Trailers-Only error (1 HEADERS frame), and window-starved large body;
 * - Streaming Stream::end() Trailers-Only inside defer() (normal + early answer
 *   before request body ends -> single HEADERS(END_STREAM) + RST_STREAM(NO_ERROR));
 * - Compression middleware skips application/grpc + application/grpc+proto, and
 *   Decompression passes through stream: true without Content-Encoding.
 */
return new Test(
   description: 'It should serve live HTTP/2 Phase 6b compliance (H2-1 431 multiplexing, DEC-18 late trailers), buffered trailers (D6), Stream::end() Trailers-Only, and gRPC middleware rules',
   test: new Assertions(Case: function (): Generator {
      $Decode = static function (string $block): array {
         $map = [];
         foreach ((new HPACK)->decode($block, PHP_INT_MAX) ?? [] as [$n, $v]) {
            if (isSet($map[$n])) {
               if (is_array($map[$n]) === false) {
                  $map[$n] = [$map[$n]];
               }
               $map[$n][] = $v;
            }
            else {
               $map[$n] = $v;
            }
         }

         return $map;
      };

      $readStream = static function (Client $Client, int $sid, float $timeout = 3.0): array {
         $frames = [];
         $goaway = false;
         $deadline = microtime(true) + $timeout;
         while (microtime(true) < $deadline) {
            $fr = $Client->frame($deadline - microtime(true));
            if ($fr === null) {
               break;
            }
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $goaway = true;
               break;
            }
            if ($fr['stream'] !== $sid) {
               continue;
            }
            $frames[] = $fr;
            if (
               ($fr['type'] === HTTP2::FRAME_HEADERS || $fr['type'] === HTTP2::FRAME_DATA)
               && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            ) {
               break;
            }
            if ($fr['type'] === HTTP2::FRAME_RST_STREAM) {
               break;
            }
         }

         return [$frames, $goaway];
      };

      // # 1. H2-1 COMPLIANCE: live multiplexed healthy POST (stream 1) + over-cap
      //      headers with dynamic-table insertion (stream 3) + dynamic-indexed stream 5
      $C1 = new Client('tcp://127.0.0.1:8085');
      $C1->preface();
      $C1->expect(HTTP2::FRAME_SETTINGS);
      // Open stream 1 (POST /h2-sib, incomplete)
      $C1->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS,
         1,
         HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/h2-sib'],
            [':authority', 'localhost:8085'],
            ['content-length', '5'],
         ])
      ));
      // Send stream 3 with 17 KiB cookie BEFORE incremental-indexed `x-h21-sync: alive`
      // (strictly post-overflow dynamic-table insertion -> index 62, F1!) split across HEADERS + CONTINUATION
      $overBlock = HPACK::encode([
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/over-cap'],
         [':authority', 'localhost:8085'],
      ]) . HPACK::encode([['cookie', str_repeat('c', 17_000)]]) . "\x40\x0ax-h21-sync\x05alive";
      $C1->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 3, substr($overBlock, 0, 10_000))
         . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 3, substr($overBlock, 10_000))
      );
      [$s3Frames, $s3Goaway] = $readStream($C1, 3);
      $s3Status = isset($s3Frames[0]) && $s3Frames[0]['type'] === HTTP2::FRAME_HEADERS
         ? (string) ($Decode($s3Frames[0]['payload'])[':status'] ?? '')
         : '';

      // Now finish stream 1 POST body -> must complete 200 on the SAME connection!
      $C1->send(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'hello'));
      [$s1Frames, $s1Goaway] = $readStream($C1, 1);
      $s1Status = '';
      $s1Body = '';
      foreach ($s1Frames as $fr) {
         if ($fr['type'] === HTTP2::FRAME_HEADERS) {
            $s1Status = (string) ($Decode($fr['payload'])[':status'] ?? '');
         }
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $s1Body .= $fr['payload'];
         }
      }

      // Stream 5 references dynamic index 62 (`\xbe` -> `x-h21-sync: alive`) inserted by stream 3!
      $s5Block = HPACK::encode([
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/phase6b/echo-header'],
         [':authority', 'localhost:8085'],
      ]) . "\xbe";
      $C1->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $s5Block));
      [$s5Frames, $s5Goaway] = $readStream($C1, 5);
      $s5Body = '';
      foreach ($s5Frames as $fr) {
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $s5Body .= $fr['payload'];
         }
      }
      $C1->close();

      yield new Assertion(
         description: 'H2-1 live multiplexed: stream 3 over-cap headers gets 431 (no GOAWAY), sibling stream 1 completes 200, and stream 5 reads HPACK dynamic index 62'
      )
         ->expect([
            $s3Goaway,
            $s3Status,
            $s1Goaway,
            $s1Status,
            $s1Body,
            $s5Goaway,
            $s5Body,
         ])
         ->to->be([
            false,
            '431',
            false,
            '200',
            'method=POST;uri=/h2-sib;protocol=HTTP/2;body=hello',
            false,
            'x-h21-sync=alive',
         ])
         ->assert();

      // # 2. DEC-18 live: declared CL > maxBodySize (413) AND head-reset (`connection: close`
      //      -> RST_STREAM(PROTOCOL_ERROR), F3) + DATA + late trailing HEADERS(END_STREAM)
      //      carrying an incrementally-indexed header verified by a subsequent stream
      $C2 = new Client('tcp://127.0.0.1:8085');
      $C2->preface();
      $C2->expect(HTTP2::FRAME_SETTINGS);
      $C2->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/dec18'],
            [':authority', 'localhost:8085'],
            ['content-length', '11000000'],
            ['content-type', 'application/x-www-form-urlencoded'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('b', 2_000))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([['x-t', '1']]))
         // Stream 3: head-reset (forbidden `connection: close`) + DATA + late trailing HEADERS inserting dynamic index 62 (`x-h21-sync: late-reset`)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/dec18-reset'],
            [':authority', 'localhost:8085'],
            ['connection', 'close'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 3, 'ignored-body')
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, "\x40\x0ax-h21-sync\x0alate-reset")
         // Stream 5: references dynamic index 62 (`\xbe`) inserted by stream 3's dropped late trailers!
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/phase6b/echo-header'],
            [':authority', 'localhost:8085'],
         ]) . "\xbe")
      );
      $dec18Got413 = false;
      $dec18GotRst3 = false;
      $dec18Got200 = false;
      $dec18Body5 = '';
      $dec18Goaway = false;
      $deadline = microtime(true) + 3.0;
      while (($dec18Got413 === false || $dec18GotRst3 === false || $dec18Body5 === '') && microtime(true) < $deadline) {
         $fr = $C2->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
            $dec18Goaway = true;
            break;
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS && ($Decode($fr['payload'])[':status'] ?? '') === '413') {
            $dec18Got413 = true;
         }
         if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Protocol->value) {
            $dec18GotRst3 = true;
         }
         if ($fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_HEADERS && ($Decode($fr['payload'])[':status'] ?? '') === '200') {
            $dec18Got200 = true;
         }
         if ($fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_DATA) {
            $dec18Body5 .= $fr['payload'];
         }
      }
      $C2->close();

      yield new Assertion(
         description: 'DEC-18 live: 413-refused & head-reset streams followed by DATA + late trailing HEADERS drop cleanly (0 GOAWAY) while keeping HPACK dynamic table synced'
      )
         ->expect([$dec18Got413, $dec18GotRst3, $dec18Got200, $dec18Body5, $dec18Goaway])
         ->to->be([true, true, true, 'x-h21-sync=late-reset', false])
         ->assert();

      // # 3. Buffered $Response->trailers (D6): single-packet unary gRPC POST (R1-06a)
      //      + Trailers-Only + window-starved large body
      $C3 = new Client('tcp://127.0.0.1:8085');
      $C3->preface();
      $C3->expect(HTTP2::FRAME_SETTINGS);
      $C3->send(
         // Single-packet POST HEADERS(!ES) + 9-byte LPM DATA(ES) -> exercises R1-06a sync POST + D6 trail() fast path!
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/phase6b/grpc-unary'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/grpc'],
            ['grpc-accept-encoding', 'identity'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, "\x00\x00\x00\x00\x04\x08\x15\x10\x15")
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/phase6b/grpc-trailers-only'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/grpc'],
         ]))
      );
      $c3ByStream = [];
      $c3Done = [1 => false, 3 => false];
      $deadline = microtime(true) + 3.0;
      while (($c3Done[1] === false || $c3Done[3] === false) && microtime(true) < $deadline) {
         $fr = $C3->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         $sid = $fr['stream'];
         if ($sid === 1 || $sid === 3) {
            $c3ByStream[$sid][] = $fr;
            if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $c3Done[$sid] = true;
            }
         }
      }
      $C3->close();

      $uFrames = $c3ByStream[1] ?? [];
      $uHead = isset($uFrames[0]) ? $Decode($uFrames[0]['payload']) : [];
      $uTrail = isset($uFrames[2]) ? $Decode($uFrames[2]['payload']) : [];
      $toFrames = $c3ByStream[3] ?? [];
      $toHead = isset($toFrames[0]) ? $Decode($toFrames[0]['payload']) : [];

      yield new Assertion(
         description: 'Buffered $Response->trailers (D6) live: unary gRPC emits HEADERS + DATA(0) + trailing HEADERS(END_STREAM); empty body emits single Trailers-Only HEADERS'
      )
         ->expect([
            count($uFrames),
            $uHead[':status'] ?? '',
            $uHead['content-type'] ?? '',
            isSet($uHead['content-length']),
            $uFrames[1]['flags'] ?? -1,
            $uFrames[1]['payload'] ?? '',
            $uTrail['grpc-status'] ?? '',
            count($toFrames),
            ($toFrames[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM,
            isSet($toHead['content-length']),
            $toHead['grpc-status'] ?? '',
            $toHead['grpc-message'] ?? '',
         ])
         ->to->be([
            3,
            '200',
            'application/grpc',
            false,
            0,
            "\x00\x00\x00\x00\x02\x08\x2a",
            '0',
            1,
            HTTP2::FLAG_END_STREAM,
            false,
            '12',
            'unimplemented',
         ])
         ->assert();

      // # 3b. Window-starved buffered $Response->trailers (INITIAL_WINDOW_SIZE = 16)
      $C3w = new Client('tcp://127.0.0.1:8085');
      $C3w->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 16));
      $C3w->expect(HTTP2::FRAME_SETTINGS);
      $C3w->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/phase6b/grpc-starved'],
         [':authority', 'localhost:8085'],
      ])));
      $firstData = $C3w->expect(HTTP2::FRAME_DATA);
      $starvedBuf = $firstData['payload'] ?? '';
      $starvedTrailer = [];
      $C3w->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 1024)));
      $deadline = microtime(true) + 3.0;
      while ($starvedTrailer === [] && microtime(true) < $deadline) {
         $fr = $C3w->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
            $starvedBuf .= $fr['payload'];
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $starvedTrailer = $Decode($fr['payload']);
         }
      }
      $C3w->close();

      yield new Assertion(
         description: 'Window-starved buffered $Response->trailers parks trailers and emits trailing HEADERS(END_STREAM) after final DATA drains'
      )
         ->expect([strlen($firstData['payload'] ?? ''), strlen($starvedBuf), $starvedTrailer['grpc-status'] ?? ''])
         ->to->be([16, 48, '0'])
         ->assert();

      // # 4. Streaming Stream::end() Trailers-Only inside defer() (early answer before request body ends)
      $C4 = new Client('tcp://127.0.0.1:8085');
      $C4->preface();
      $C4->expect(HTTP2::FRAME_SETTINGS);
      $C4->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/phase6b-end'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/grpc'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('z', 1_000))
      );
      $endHead = [];
      $endRst = -1;
      $endHasData = false;
      $deadline = microtime(true) + 3.0;
      while (($endHead === [] || $endRst === -1) && microtime(true) < $deadline) {
         $fr = $C4->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] !== 1) {
            continue;
         }
         if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $endHead = $Decode($fr['payload']);
         }
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $endHasData = true;
         }
         if ($fr['type'] === HTTP2::FRAME_RST_STREAM) {
            $endRst = unpack('N', $fr['payload'])[1] ?? -1;
         }
      }
      // Verify Response::$streams did not leak and connection stayed alive
      $C4->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/phase6/metrics'],
         [':authority', 'localhost:8085'],
      ])));
      [$mFrames] = $readStream($C4, 3);
      $mBody = '';
      foreach ($mFrames as $fr) {
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $mBody .= $fr['payload'];
         }
      }
      $metrics = json_decode($mBody, true);
      $C4->close();

      yield new Assertion(
         description: 'Stream::end() Trailers-Only inside defer() emits single HEADERS(END_STREAM) + early RST_STREAM(NO_ERROR) with 0 DATA and 0 leaked streams'
      )
         ->expect([
            $endHasData,
            $endHead[':status'] ?? '',
            $endHead['content-type'] ?? '',
            isSet($endHead['content-length']),
            $endHead['grpc-status'] ?? '',
            $endHead['grpc-message'] ?? '',
            $endRst,
            $metrics['streams'] ?? -1,
         ])
         ->to->be([
            false,
            '200',
            'application/grpc',
            false,
            '16',
            'unauthenticated',
            Errors::None->value,
            0,
         ])
         ->assert();

      // # 5. Live Compression gRPC bypass & Decompression stream: true pass-through
      $C5 = new Client('tcp://127.0.0.1:8085');
      $C5->preface();
      $C5->expect(HTTP2::FRAME_SETTINGS);
      $C5->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/phase6b/grpc-compressed'],
            [':authority', 'localhost:8085'],
            ['accept-encoding', 'gzip, deflate'],
         ]))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/phase6b-decomp'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/grpc+proto'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, 'grpc-stream-payload')
      );
      $c5ByStream = [];
      $c5Done = [1 => false, 3 => false];
      $deadline = microtime(true) + 3.0;
      while (($c5Done[1] === false || $c5Done[3] === false) && microtime(true) < $deadline) {
         $fr = $C5->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         $sid = $fr['stream'];
         if ($sid === 1 || $sid === 3) {
            $c5ByStream[$sid][] = $fr;
            if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $c5Done[$sid] = true;
            }
         }
      }
      $C5->close();

      $gHead = isset($c5ByStream[1][0]) ? $Decode($c5ByStream[1][0]['payload']) : [];
      $gBody = '';
      foreach ($c5ByStream[1] ?? [] as $fr) {
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $gBody .= $fr['payload'];
         }
      }
      $dBody = '';
      foreach ($c5ByStream[3] ?? [] as $fr) {
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $dBody .= $fr['payload'];
         }
      }

      yield new Assertion(
         description: 'Live Compression skips application/grpc+proto (no Content-Encoding / no Vary) & Decompression passes through stream: true without Content-Encoding'
      )
         ->expect([
            isSet($gHead['content-encoding']),
            isSet($gHead['vary']),
            strlen($gBody),
            $dBody,
         ])
         ->to->be([
            false,
            false,
            2_048,
            'decomp-pass=grpc-stream-payload',
         ])
         ->assert();
   })
);
