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


return new Test(
   description: 'Decompression handles HTTP/2 gzip, deflate, layered chains, 415/400/413 refusals, HEAD empty pass-through, and keeps sibling streams healthy',
   test: new Assertions(Case: function (): Generator {
      $Client = new Client;
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS, 5.0);
      $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));

      $HPACK = new HPACK(4096);

      $exchange = static function (int $stream, array $fields, string $body = '') use ($Client, $HPACK): array {
         $flags = HTTP2::FLAG_END_HEADERS | ($body === '' ? HTTP2::FLAG_END_STREAM : 0);
         $payload = Frame::pack(HTTP2::FRAME_HEADERS, $flags, $stream, HPACK::encode($fields));
         if ($body !== '') {
            $payload .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $stream, $body);
         }
         $Client->send($payload);

         $headers = [];
         $data = '';
         $deadline = microtime(true) + 5.0;
         // @@ Read response frames until stream ends
         while (microtime(true) < $deadline) {
            $frame = $Client->frame($deadline - microtime(true));
            if ($frame === null) {
               break;
            }
            if ($frame['type'] === HTTP2::FRAME_HEADERS && $frame['stream'] === $stream) {
               foreach ($HPACK->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  $headers[$name] = $value;
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA && $frame['stream'] === $stream) {
               $data .= $frame['payload'];
            }
            if ($frame['stream'] === $stream && ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               break;
            }
         }

         return [$headers, $data];
      };

      try {
         // @ Stream 1: gzip JSON payload updates Content-Length and strips Content-Encoding in Request->raw
         $plainGzip = '{"ok":true,"proto":"h2"}';
         $gzip = (string) gzencode($plainGzip);
         [$h1, $d1] = $exchange(1, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/json'],
            ['content-encoding', 'gzip'],
            ['content-length', (string) strlen($gzip)],
         ], $gzip);
         $j1 = json_decode($d1, true);
         $raw1 = is_array($j1) ? (string) ($j1['raw'] ?? '') : '';
         yield new Assertion(
            description: 'HTTP/2 POST gzip inflates JSON, updates Content-Length in Request->raw, and strips Content-Encoding',
            fallback: json_encode(['headers' => $h1, 'body' => $d1])
         )
            ->expect(
               ($h1[':status'] ?? null) === '200'
               && is_array($j1)
               && ($j1['input'] ?? null) === ['ok' => true, 'proto' => 'h2']
               && array_key_exists('enc', $j1) && $j1['enc'] === null
               && ($j1['len'] ?? null) === '24'
               && ($j1['bodyLength'] ?? null) === 24
               && stripos($raw1, 'content-encoding:') === false
               && stripos($raw1, "content-length: 24\r\n") !== false
            )
            ->to->be(true)
            ->assert();

         // @ Stream 3: RFC 1950 zlib deflate without Content-Length does not fabricate Content-Length
         $deflate = (string) gzcompress('{"codec":"zlib"}');
         [$h3, $d3] = $exchange(3, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/json'],
            ['content-encoding', 'deflate'],
         ], $deflate);
         $j3 = json_decode($d3, true);
         yield new Assertion(
            description: 'HTTP/2 POST deflate without Content-Length decodes JSON without inventing Content-Length',
            fallback: json_encode(['headers' => $h3, 'body' => $d3])
         )
            ->expect(
               ($h3[':status'] ?? null) === '200'
               && is_array($j3)
               && ($j3['input'] ?? null) === ['codec' => 'zlib']
               && array_key_exists('len', $j3) && $j3['len'] === null
               && ($j3['bodyLength'] ?? null) === 16
            )
            ->to->be(true)
            ->assert();

         // @ Stream 5: Layered deflate, gzip on opt-in maxLayers: 2 route in HTTP/2
         $layered = (string) gzencode((string) gzcompress('{"layer":2}'));
         [$h5, $d5] = $exchange(5, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression/layered'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/json'],
            ['content-encoding', 'deflate, gzip'],
            ['content-length', (string) strlen($layered)],
         ], $layered);
         $j5 = json_decode($d5, true);
         yield new Assertion(
            description: 'HTTP/2 POST layered deflate, gzip on opt-in maxLayers: 2 peels in reverse order',
            fallback: json_encode(['headers' => $h5, 'body' => $d5])
         )
            ->expect(
               ($h5[':status'] ?? null) === '200'
               && is_array($j5)
               && ($j5['input'] ?? null) === ['layer' => 2]
               && ($j5['len'] ?? null) === '11'
            )
            ->to->be(true)
            ->assert();

         // @ Stream 7: Unsupported coding br returns 415 + Accept-Encoding
         [$h7, $d7] = $exchange(7, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-encoding', 'br'],
         ], 'raw-brotli');
         yield new Assertion(
            description: 'HTTP/2 POST with Content-Encoding: br returns 415 with Accept-Encoding',
            fallback: json_encode(['headers' => $h7, 'body' => $d7])
         )
            ->expect(
               ($h7[':status'] ?? null) === '415'
               && ($h7['accept-encoding'] ?? null) === 'gzip, deflate'
               && $d7 === 'Unsupported Media Type'
            )
            ->to->be(true)
            ->assert();

         // @ Stream 9: Raw RFC 1951 deflate bypass rejected as 400 Bad Request
         [$h9, $d9] = $exchange(9, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-encoding', 'deflate'],
         ], (string) gzdeflate('raw-bypass'));
         yield new Assertion(
            description: 'HTTP/2 POST with raw RFC 1951 deflate under Content-Encoding: deflate returns 400',
            fallback: json_encode(['headers' => $h9, 'body' => $d9])
         )
            ->expect(($h9[':status'] ?? null) === '400' && $d9 === 'Bad Request')
            ->to->be(true)
            ->assert();

         // @ Stream 11: 2 MiB gzip bomb rejected with 413 Content Too Large
         $bomb = (string) gzencode(str_repeat("\0", 2_097_152));
         [$h11, $d11] = $exchange(11, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-encoding', 'gzip'],
            ['content-length', (string) strlen($bomb)],
         ], $bomb);
         yield new Assertion(
            description: 'HTTP/2 POST 2 MiB gzip bomb aborts with 413 Content Too Large',
            fallback: json_encode(['headers' => $h11, 'body' => $d11])
         )
            ->expect(($h11[':status'] ?? null) === '413' && $d11 === 'Content Too Large')
            ->to->be(true)
            ->assert();

         // @ Stream 13: Compressed JSON structural bomb rejected with 413
         $jsonBomb = '[' . str_repeat('[0],', 240_000) . '[0]]';
         $compressedJsonBomb = (string) gzencode($jsonBomb);
         [$h13, $d13] = $exchange(13, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-type', 'application/json'],
            ['content-encoding', 'gzip'],
            ['content-length', (string) strlen($compressedJsonBomb)],
         ], $compressedJsonBomb);
         yield new Assertion(
            description: 'HTTP/2 POST compressed sub-1MiB JSON structural bomb aborts with 413 via Request::check()',
            fallback: json_encode(['headers' => $h13, 'body' => $d13])
         )
            ->expect(($h13[':status'] ?? null) === '413' && $d13 === 'Content Too Large')
            ->to->be(true)
            ->assert();

         // @ Stream 15 & 17: HEAD with empty body passes and sibling GET stays healthy on same connection
         [$h15, $d15] = $exchange(15, [
            [':method', 'HEAD'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-encoding', 'gzip'],
         ]);
         [$h17, $d17] = $exchange(17, [
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
         ]);
         $j17 = json_decode($d17, true);
         yield new Assertion(
            description: 'HEAD with empty compressed body passes 200 and sibling streams stay healthy after refusals',
            fallback: json_encode(['h15' => $h15, 'h17' => $h17, 'd17' => $d17])
         )
            ->expect(
               ($h15[':status'] ?? null) === '200'
               && ($h17[':status'] ?? null) === '200'
               && is_array($j17)
               && array_key_exists('enc', $j17) && $j17['enc'] === null
            )
            ->to->be(true)
            ->assert();
         // @ Stream 19 & 21: Empty Content-Encoding and chained deflate, gzip under default maxLayers: 1 both return 415
         [$h19, $d19] = $exchange(19, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-encoding', ''],
         ], 'plain');
         [$h21, $d21] = $exchange(21, [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/decompression'],
            [':authority', 'localhost:8085'],
            ['content-encoding', 'deflate, gzip'],
         ], $layered);
         yield new Assertion(
            description: 'HTTP/2 POST with empty Content-Encoding or chained deflate, gzip under default maxLayers: 1 returns 415 with Accept-Encoding',
            fallback: json_encode(['h19' => $h19, 'd19' => $d19, 'h21' => $h21, 'd21' => $d21])
         )
            ->expect(
               ($h19[':status'] ?? null) === '415'
               && ($h19['accept-encoding'] ?? null) === 'gzip, deflate'
               && $d19 === 'Unsupported Media Type'
               && ($h21[':status'] ?? null) === '415'
               && ($h21['accept-encoding'] ?? null) === 'gzip, deflate'
               && $d21 === 'Unsupported Media Type'
            )
            ->to->be(true)
            ->assert();
      }
      finally {
         $Client->close();
      }
   })
);
