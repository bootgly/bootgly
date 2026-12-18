<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\E2E_MultiListener;


use const STREAM_CLIENT_CONNECT;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function strpos;
use function substr;
use function unpack;
use Generator;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


return new Test(
   description: 'One HTTP_Server_CLI serves 4 mixed listeners simultaneously (plain Auto, TLS HTTP1, TLS Auto, plain HTTP2) with scheme/L1/cache isolation',
   test: new Assertions(Case: function (): Generator {
      $RawHTTP1 = static function (int $port, string $raw, bool $TLS = false, null|string $alpn = null): array {
         $scheme = $TLS ? 'ssl' : 'tcp';
         $SSL = [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
         ];
         if ($alpn !== null) {
            $SSL['alpn_protocols'] = $alpn;
         }
         $Socket = @stream_socket_client(
            "{$scheme}://127.0.0.1:{$port}",
            $c,
            $m,
            2.0,
            STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => $SSL])
         );
         if ($Socket === false) {
            return ['', ''];
         }
         stream_set_timeout($Socket, 2);
         $meta = stream_get_meta_data($Socket);
         $negotiated = (string) ($meta['crypto']['alpn_protocol'] ?? '');
         fwrite($Socket, $raw);
         $response = '';
         $expected = null;
         while (($chunk = @fread($Socket, 8192)) !== false && $chunk !== '') {
            $response .= $chunk;
            if ($expected === null && ($sep = strpos($response, "\r\n\r\n")) !== false) {
               if (preg_match('/^content-length:\s*(\d+)/mi', $response, $m) === 1) {
                  $expected = $sep + 4 + (int) $m[1];
               }
            }
            if ($expected !== null && strlen($response) >= $expected) {
               break;
            }
         }
         fclose($Socket);

         return [$response, $negotiated];
      };

      $ErrorCode = static function (null|array $frame): null|int {
         $payload = $frame['payload'] ?? '';
         if (strlen($payload) < 8) {
            return null;
         }
         /** @var array{last: int, error: int} $parts */
         $parts = unpack('Nlast/Nerror', $payload);

         return $parts['error'];
      };

      // # 1) :8111 plain Auto — serves HTTP/1.1 AND cleartext h2c prior knowledge
      [$plainH1] = $RawHTTP1(8111, "GET /p8111 HTTP/1.1\r\nHost: localhost:8111\r\nConnection: close\r\n\r\n");

      $H2CAuto = new Client('tcp://127.0.0.1:8111');
      $H2CAuto->preface();
      $H2CAuto->expect(HTTP2::FRAME_SETTINGS);
      $H2CAuto->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/p8111-h2c'],
            [':authority', 'localhost:8111'],
         ])
      ));
      $h2cAutoData = $H2CAuto->expect(HTTP2::FRAME_DATA);
      $H2CAuto->close();

      yield new Assertion(
         description: ':8111 (plain Auto) serves both HTTP/1.1 and cleartext h2c with scheme=http'
      )
         ->expect([
            str_starts_with($plainH1, 'HTTP/1.1 200 OK') && str_contains($plainH1, 'method=GET;uri=/p8111;protocol=HTTP/1.1;scheme=http'),
            $h2cAutoData['payload'] ?? '',
         ])
         ->to->be([
            true,
            'method=GET;uri=/p8111-h2c;protocol=HTTP/2;scheme=http',
         ])
         ->assert();

      // # 2) :8112 TLS HTTP1 — negotiates http/1.1 (never h2) even when client offers h2,http/1.1 or h2-only
      [$tlsH1, $alpn8112] = $RawHTTP1(
         8112,
         "GET /p8112 HTTP/1.1\r\nHost: localhost:8112\r\nConnection: close\r\n\r\n",
         TLS: true,
         alpn: 'h2,http/1.1'
      );
      [, $alpn8112H2Only] = $RawHTTP1(
         8112,
         "GET /p8112-h2only HTTP/1.1\r\nHost: localhost:8112\r\nConnection: close\r\n\r\n",
         TLS: true,
         alpn: 'h2'
      );

      yield new Assertion(
         description: ':8112 (TLS HTTP1) strips h2 from ALPN, negotiates http/1.1 (never h2) and serves HTTPS HTTP/1.1'
      )
         ->expect([
            $alpn8112,
            $alpn8112H2Only !== 'h2',
            str_starts_with($tlsH1, 'HTTP/1.1 200 OK') && str_contains($tlsH1, 'method=GET;uri=/p8112;protocol=HTTP/1.1;scheme=https'),
         ])
         ->to->be([
            'http/1.1',
            true,
            true,
         ])
         ->assert();

      // # 3) :8113 TLS Auto — serves BOTH ALPN h2 and ALPN http/1.1
      $H2TLS = new Client('ssl://127.0.0.1:8113', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'h2,http/1.1',
         ],
      ]);
      $alpn8113H2 = (string) (stream_get_meta_data($H2TLS->Socket)['crypto']['alpn_protocol'] ?? '');
      $H2TLS->preface();
      $H2TLS->expect(HTTP2::FRAME_SETTINGS);
      $H2TLS->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/p8113-h2'],
            [':authority', 'localhost:8113'],
         ])
      ));
      $h2TlsData = $H2TLS->expect(HTTP2::FRAME_DATA);
      $H2TLS->close();

      [$tlsAutoH1, $alpn8113H1] = $RawHTTP1(
         8113,
         "GET /p8113-h1 HTTP/1.1\r\nHost: localhost:8113\r\nConnection: close\r\n\r\n",
         TLS: true,
         alpn: 'http/1.1'
      );

      yield new Assertion(
         description: ':8113 (TLS Auto) serves ALPN h2 AND ALPN http/1.1 with scheme=https'
      )
         ->expect([
            $alpn8113H2,
            $h2TlsData['payload'] ?? '',
            $alpn8113H1,
            str_starts_with($tlsAutoH1, 'HTTP/1.1 200 OK') && str_contains($tlsAutoH1, 'method=GET;uri=/p8113-h1;protocol=HTTP/1.1;scheme=https'),
         ])
         ->to->be([
            'h2',
            'method=GET;uri=/p8113-h2;protocol=HTTP/2;scheme=https',
            'http/1.1',
            true,
         ])
         ->assert();

      // # 4) :8114 plain HTTP2 (h2c-only) — serves h2c and rejects HTTP/1.1 with GOAWAY(PROTOCOL_ERROR)
      $H2Only = new Client('tcp://127.0.0.1:8114');
      $H2Only->preface();
      $H2Only->expect(HTTP2::FRAME_SETTINGS);
      $H2Only->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/p8114-h2c'],
            [':authority', 'localhost:8114'],
         ])
      ));
      $h2OnlyData = $H2Only->expect(HTTP2::FRAME_DATA);
      $H2Only->close();

      $H2Reject = new Client('tcp://127.0.0.1:8114');
      $H2Reject->send("GET / HTTP/1.1\r\nHost: localhost:8114\r\n\r\n");
      $goaway = $H2Reject->expect(HTTP2::FRAME_GOAWAY);
      $H2Reject->close();

      yield new Assertion(
         description: ':8114 (plain HTTP2) serves h2c and rejects HTTP/1.1 with GOAWAY(PROTOCOL_ERROR)'
      )
         ->expect([
            $h2OnlyData['payload'] ?? '',
            $goaway['type'] ?? null,
            $ErrorCode($goaway),
         ])
         ->to->be([
            'method=GET;uri=/p8114-h2c;protocol=HTTP/2;scheme=http',
            HTTP2::FRAME_GOAWAY,
            Errors::Protocol->value,
         ])
         ->assert();

      // # 5) Cross-listener live L1 isolation: warm absolute-form `http://` on :8111, then reject exact bytes on TLS :8112
      $absReq = "GET http://parity.test/l1-live HTTP/1.1\r\nHost: parity.test\r\nConnection: close\r\n\r\n";
      $plainAbsOk = true;
      for ($i = 0; $i < 4; $i++) {
         [$r] = $RawHTTP1(8111, $absReq);
         $plainAbsOk = $plainAbsOk && str_starts_with($r, 'HTTP/1.1 200 OK');
      }
      $tlsAbsRejected = true;
      for ($i = 0; $i < 4; $i++) {
         [$r] = $RawHTTP1(8112, $absReq, TLS: true, alpn: 'http/1.1');
         $tlsAbsRejected = $tlsAbsRejected && str_starts_with($r, 'HTTP/1.1 400');
      }

      yield new Assertion(
         description: 'Live cross-listener L1 cache never lets plain absolute-form http:// bypass TLS scheme parity on :8112'
      )
         ->expect([$plainAbsOk, $tlsAbsRejected])
         ->to->be([true, true])
         ->assert();

      // # 6) Cross-listener live route-cache scheme isolation on `/cached` with keep-alive (NO Connection: close!)
      //      Proves Cache::store() + Cache::fetch() genuinely engage (identical hits= on 2nd keep-alive request)
      //      and http (:8111) vs https (:8112) stay strictly isolated even on the exact same Host + URI.
      $KeepAliveTwice = static function (int $port, string $raw, bool $TLS = false): array {
         $scheme = $TLS ? 'ssl' : 'tcp';
         $Socket = @stream_socket_client(
            "{$scheme}://127.0.0.1:{$port}",
            $c,
            $m,
            2.0,
            STREAM_CLIENT_CONNECT,
            stream_context_create([
               'ssl' => [
                  'verify_peer' => false,
                  'verify_peer_name' => false,
                  'allow_self_signed' => true,
                  'alpn_protocols' => 'http/1.1',
               ],
            ])
         );
         if ($Socket === false) {
            return ['', ''];
         }
         stream_set_timeout($Socket, 2);
         $ReadOne = static function ($Sock): string {
            $buf = '';
            $expected = null;
            while (($chunk = @fread($Sock, 8192)) !== false && $chunk !== '') {
               $buf .= $chunk;
               if ($expected === null && ($sep = strpos($buf, "\r\n\r\n")) !== false) {
                  if (preg_match('/^content-length:\s*(\d+)/mi', $buf, $m) === 1) {
                     $expected = $sep + 4 + (int) $m[1];
                  }
               }
               if ($expected !== null && strlen($buf) >= $expected) {
                  break;
               }
            }

            return $buf;
         };
         fwrite($Socket, $raw);
         $first = $ReadOne($Socket);
         fwrite($Socket, $raw);
         $second = $ReadOne($Socket);
         fclose($Socket);

         return [$first, $second];
      };

      $cachedReq = "GET /cached HTTP/1.1\r\nHost: shared.test\r\n\r\n";
      // Warm BOTH SO_REUSEPORT workers on HTTP :8111 and prove live cache replay (exact same body/hits on 2nd keep-alive request)
      $httpReplayed = false;
      $httpAllOk = true;
      $httpWarmedWorkers = [];
      for ($i = 0; $i < 16 && ($i < 4 || count($httpWarmedWorkers) < 2); $i++) {
         [$r1, $r2] = $KeepAliveTwice(8111, $cachedReq, TLS: false);
         $b1 = ($s = strpos($r1, "\r\n\r\n")) !== false ? substr($r1, $s + 4) : '';
         $b2 = ($s = strpos($r2, "\r\n\r\n")) !== false ? substr($r2, $s + 4) : '';
         $ok = str_starts_with($r1, 'HTTP/1.1 200 OK')
            && str_starts_with($r2, 'HTTP/1.1 200 OK')
            && str_contains($b1, 'scheme=http;')
            && str_contains($b2, 'scheme=http;')
            && $b1 === $b2;
         $httpAllOk = $httpAllOk && $ok;
         if ($ok && preg_match('/worker=(\d+)/', $b1, $wm) === 1) {
            $httpWarmedWorkers[$wm[1]] = true;
            $httpReplayed = true;
         }
      }

      // Now query HTTPS :8112 on the exact same Host + URI and verify worker-PID overlap with warmed HTTP workers
      $httpsReplayed = false;
      $httpsAllOk = true;
      $workerOverlap = false;
      for ($i = 0; $i < 16 && ($i < 4 || $workerOverlap === false); $i++) {
         [$r1, $r2] = $KeepAliveTwice(8112, $cachedReq, TLS: true);
         $b1 = ($s = strpos($r1, "\r\n\r\n")) !== false ? substr($r1, $s + 4) : '';
         $b2 = ($s = strpos($r2, "\r\n\r\n")) !== false ? substr($r2, $s + 4) : '';
         $ok = str_starts_with($r1, 'HTTP/1.1 200 OK')
            && str_starts_with($r2, 'HTTP/1.1 200 OK')
            && str_contains($b1, 'scheme=https;')
            && str_contains($b2, 'scheme=https;')
            && $b1 === $b2;
         $httpsAllOk = $httpsAllOk && $ok;
         if ($ok && preg_match('/worker=(\d+)/', $b1, $wm) === 1) {
            $httpsReplayed = true;
            if (isSet($httpWarmedWorkers[$wm[1]])) {
               $workerOverlap = true;
            }
         }
      }

      yield new Assertion(
         description: 'Live keep-alive route cache replays same-scheme hits and isolates http (:8111) vs https (:8112) on the same worker'
      )
         ->expect([$httpAllOk, $httpReplayed, $httpsAllOk, $httpsReplayed, $workerOverlap])
         ->to->be([true, true, true, true, true])
         ->assert();
   })
);
