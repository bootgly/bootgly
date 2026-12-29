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
 * Live E2E proof of Phase 5 HTTP/2 server streaming against a real forked
 * `HTTP_Server_CLI` worker:
 * - Middleware `401` on a streamed upload read cleanly by `curl --http2-prior-knowledge` (exit 0);
 * - 100 consecutive early `401`s with in-flight `DATA` frames on one TCP connection (0 GOAWAY / 0 reset churn);
 * - Full-duplex streaming on one stream: response HEADERS + DATA arrive BEFORE request END_STREAM, ending with validated response trailers;
 * - Unread streamed upload on stream 1 never stalls a sibling buffered GET on stream 3;
 * - `BodyParser` limit enforced on a streamed upload (`413`);
 * - `COMPLIANCE DEC-5` rejects invalid trailers with `RST_STREAM(PROTOCOL_ERROR)` without closing the connection.
 */
return new Test(
   description: 'It should serve live HTTP/2 server streaming (early 401 curl + 100x zero-churn, full-duplex + trailers, sibling isolation, BodyParser, DEC-5)',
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

      // # 1. Real curl --http2-prior-knowledge upload hitting early 401 -> exit 0!
      //      Note: curl < 8.1.0 (e.g. Debian 12 curl 7.88.1) has upstream bug #10766
      //      where coalesced DATA(END_STREAM)+RST_STREAM(NO_ERROR) received while
      //      upload still has > 64 KiB unsent fails with exit 92; on curl >= 8.1.0
      //      we exercise a 131 KiB multi-window upload, and on older curl a 16 KiB
      //      upload (still early-dispatched at HEADERS before DATA arrives, emitting
      //      RST_STREAM(NO_ERROR) and discarding late DATA). The raw HTTP/2 client
      //      assertion right below unconditionally proves the 131 KiB mid-upload
      //      early 401 + RST_STREAM(NO_ERROR) wire contract on every environment.
      $features = (string) shell_exec('curl --version 2>/dev/null');
      if (str_contains($features, 'nghttp2') || str_contains($features, 'HTTP2')) {
         $curlVersion = preg_match('/^curl\s+([0-9]+\.[0-9]+\.[0-9]+)/m', $features, $m) === 1
            ? $m[1]
            : '0.0.0';
         $uploadBytes = version_compare($curlVersion, '8.1.0', '>=') ? 131_072 : 16_384;
         $lines = [];
         $exitCode = -1;
         exec(
            'php -r \'echo str_repeat("A", ' . $uploadBytes . ');\' | curl -s --max-time 5 --http2-prior-knowledge'
            . ' -X POST --data-binary @- -H "Content-Type: application/octet-stream"'
            . ' -o - -w "|%{http_code}|%{http_version}"'
            . ' http://127.0.0.1:8085/stream/auth 2>/dev/null',
            $lines,
            $exitCode
         );
         yield new Assertion(
            description: 'curl --http2-prior-knowledge upload receiving early 401 exits 0 cleanly'
         )
            ->expect([$exitCode, trim(implode("\n", $lines))])
            ->to->be([0, 'unauthorized|401|2'])
            ->assert();
      }
      else {
         yield (new Assertion(
            description: 'curl --http2-prior-knowledge upload receiving early 401 (skipped: curl lacks HTTP/2 support)'
         ))->skip();
      }

      // # 1b. Raw HTTP/2 client: 131 KiB mid-upload (incomplete at 65,535 B) gets
      //       early 401 + DATA(END_STREAM) + RST_STREAM(NO_ERROR) and keeps conn alive
      $Early = new Client('tcp://127.0.0.1:8085');
      $Early->preface();
      $Early->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/auth'],
            [':authority', 'localhost:8085'],
            ['content-length', '131072'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('A', 16_384))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('A', 16_384))
      );
      $earlyStatus = '';
      $earlyBody = '';
      $earlyRst = -1;
      $earlyEnd = microtime(true) + 3.0;
      while (($earlyStatus === '' || $earlyBody === '' || $earlyRst === -1) && microtime(true) < $earlyEnd) {
         $fr = $Early->frame($earlyEnd - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] !== 1) {
            continue;
         }
         if ($fr['type'] === HTTP2::FRAME_HEADERS) {
            $earlyStatus = (string) ($Decode($fr['payload'])[':status'] ?? '');
         }
         else if ($fr['type'] === HTTP2::FRAME_DATA) {
            $earlyBody .= $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_RST_STREAM) {
            $earlyRst = unpack('N', $fr['payload'])[1] ?? -1;
         }
      }
      // Send additional late in-flight DATA on stream 1, then a normal GET on stream 3
      $Early->send(
         Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('A', 8_192))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/health'],
            [':authority', 'localhost:8085'],
         ]))
      );
      $nextStatus = '';
      $nextEnd = microtime(true) + 3.0;
      while ($nextStatus === '' && microtime(true) < $nextEnd) {
         $fr = $Early->frame($nextEnd - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_HEADERS) {
            $nextStatus = (string) ($Decode($fr['payload'])[':status'] ?? '');
         }
      }
      $Early->close();

      yield new Assertion(
         description: 'Mid-upload early 401 emits HEADERS(401) + DATA(END_STREAM) + RST_STREAM(NO_ERROR) and discards late DATA cleanly'
      )
         ->expect([$earlyStatus, $earlyBody, $earlyRst, $nextStatus])
         ->to->be(['401', 'unauthorized', Errors::None->value, '200'])
         ->assert();

      // # 2. 100 consecutive early 401s with in-flight DATA on ONE connection -> 0 GOAWAY!
      $Client = new Client('tcp://127.0.0.1:8085');
      $Client->preface();

      $got401 = 0;
      $gotNoErrorRst = 0;
      $gotGoaway = false;
      for ($i = 0; $i < 100; $i++) {
         $sid = 1 + ($i * 2);
         $head = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/auth'],
            [':authority', 'localhost:8085'],
            ['content-length', '1024'],
         ]));
         $data = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, str_repeat('x', 1024));
         $Client->send($head . $data);

         $sawHead = false;
         $sawDataEnd = false;
         $sawRst = false;
         $deadline = microtime(true) + 3.0;
         while (($sawHead === false || $sawDataEnd === false || $sawRst === false) && microtime(true) < $deadline) {
            $fr = $Client->frame($deadline - microtime(true));
            if ($fr === null) {
               break;
            }
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $gotGoaway = true;
               break 2;
            }
            if ($fr['stream'] !== $sid) {
               continue;
            }
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $hdrs = $Decode($fr['payload']);
               if (($hdrs[':status'] ?? '') === '401') {
                  $sawHead = true;
               }
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $sawDataEnd = true;
               }
            }
            else if ($fr['type'] === HTTP2::FRAME_DATA && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $sawDataEnd = true;
            }
            else if ($fr['type'] === HTTP2::FRAME_RST_STREAM) {
               if ((unpack('N', $fr['payload'])[1] ?? -1) === Errors::None->value) {
                  $sawRst = true;
               }
            }
         }
         if ($sawHead && $sawDataEnd) {
            $got401++;
         }
         if ($sawRst) {
            $gotNoErrorRst++;
         }
      }

      // Stream 201 on the SAME connection proves connection stayed alive
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         201,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/after-100'],
            [':authority', 'localhost:8085'],
         ])
      ));
      $after100Body = '';
      $deadline = microtime(true) + 3.0;
      while (microtime(true) < $deadline) {
         $fr = $Client->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 201 && $fr['type'] === HTTP2::FRAME_DATA) {
            $after100Body .= $fr['payload'];
            if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               break;
            }
         }
      }

      yield new Assertion(
         description: '100 consecutive early 401s on one HTTP/2 connection emit RST_STREAM(NO_ERROR) with 0 GOAWAY and keep connection alive'
      )
         ->expect([$got401, $gotNoErrorRst, $gotGoaway, str_contains($after100Body, 'uri=/after-100')])
         ->to->be([100, 100, false, true])
         ->assert();

      // # 3. Full-duplex streaming on one stream + request & response trailers
      $Duplex = new Client('tcp://127.0.0.1:8085');
      $Duplex->preface();
      $Duplex->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/duplex'],
            [':authority', 'localhost:8085'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, 'part-one')
      );

      // Must receive response HEADERS + echoed part-one BEFORE we send part-two or END_STREAM!
      $gotEarlyHead = false;
      $earlyBody = '';
      $deadline = microtime(true) + 3.0;
      while (str_contains($earlyBody, '[part-one]') === false && microtime(true) < $deadline) {
         $fr = $Duplex->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
            $gotEarlyHead = ($Decode($fr['payload'])[':status'] ?? '') === '200'
               && ($fr['flags'] & HTTP2::FLAG_END_STREAM) === 0;
         }
         else if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
            $earlyBody .= $fr['payload'];
         }
      }

      // Now send part-two + validated request trailers with END_STREAM
      $Duplex->send(
         Frame::pack(HTTP2::FRAME_DATA, 0, 1, 'part-two')
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
            ['x-req-trailer', 'verified'],
         ]))
      );
      $restBody = '';
      $respTrailers = [];
      $ended = false;
      $deadline = microtime(true) + 3.0;
      while ($ended === false && microtime(true) < $deadline) {
         $fr = $Duplex->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
            $restBody .= $fr['payload'];
         }
         else if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
            $respTrailers = $Decode($fr['payload']);
            $ended = ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
         }
      }

      yield new Assertion(
         description: 'Full-duplex HTTP/2 stream echoes chunk 1 before request END_STREAM, reads request trailers, and emits validated response trailers'
      )
         ->expect([$gotEarlyHead, $earlyBody . $restBody, $respTrailers, $ended])
         ->to->be([
            true,
            '[part-one][part-two]',
            ['x-req-seen' => 'verified', 'x-total' => '16'],
            true,
         ])
         ->assert();

      // # 4. Unread streamed upload on stream 3 does NOT stall sibling buffered GET on stream 5
      $Duplex->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/unread'],
            [':authority', 'localhost:8085'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 16_384))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 16_384))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 16_384))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 16_383))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/sibling-ok'],
            [':authority', 'localhost:8085'],
         ]))
      );
      $sibBody = '';
      $connWUSum = 0;
      $stream3WUSum = 0;
      $deadline = microtime(true) + 3.0;
      while (str_contains($sibBody, 'uri=/sibling-ok') === false && microtime(true) < $deadline) {
         $fr = $Duplex->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['type'] === HTTP2::FRAME_WINDOW_UPDATE) {
            $inc = (int) (unpack('N', $fr['payload'])[1] ?? 0);
            if ($fr['stream'] === 0) {
               $connWUSum += $inc;
            }
            else if ($fr['stream'] === 3) {
               $stream3WUSum += $inc;
            }
         }
         else if ($fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_DATA) {
            $sibBody .= $fr['payload'];
         }
      }
      // Cleanly reset unread stream 3 so worker frees its Fiber
      $Duplex->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));

      yield new Assertion(
         description: 'Unread 64 KiB streamed upload returns connection window on arrival and never stalls sibling GET'
      )
         ->expect([str_contains($sibBody, 'uri=/sibling-ok'), $connWUSum >= 32_768, $stream3WUSum])
         ->to->be([true, true, 0])
         ->assert();

      // # 5. BodyParser limit enforcement on streamed upload (413) + DEC-5 invalid trailer rejection
      $Duplex->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/limit'],
            [':authority', 'localhost:8085'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 7, str_repeat('L', 200))
      );
      $limitStatus = '';
      $deadline = microtime(true) + 3.0;
      while ($limitStatus === '' && microtime(true) < $deadline) {
         $fr = $Duplex->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 7 && $fr['type'] === HTTP2::FRAME_HEADERS) {
            $limitStatus = (string) ($Decode($fr['payload'])[':status'] ?? '');
         }
      }

      // Invalid trailer (`connection: close`) on stream 9 -> RST_STREAM(PROTOCOL_ERROR)
      $Duplex->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 9, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/stream/echo'],
            [':authority', 'localhost:8085'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 9, 'abc')
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 9, HPACK::encode([
            ['connection', 'close'],
         ]))
      );
      $badTrailerCode = -1;
      $deadline = microtime(true) + 3.0;
      while ($badTrailerCode === -1 && microtime(true) < $deadline) {
         $fr = $Duplex->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 9 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
            $badTrailerCode = (int) (unpack('N', $fr['payload'])[1] ?? -1);
         }
      }

      $Client->close();
      $Duplex->close();

      yield new Assertion(
         description: 'BodyParser enforces cap (413) on streamed route and COMPLIANCE DEC-5 rejects forbidden trailers with PROTOCOL_ERROR'
      )
         ->expect([$limitStatus, $badTrailerCode])
         ->to->be(['413', Errors::Protocol->value])
         ->assert();
   })
);
