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
use Bootgly\WPI\Modules\HTTP\Client\SSE as ClientSSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;

require_once __DIR__ . '/Client.php';


/**
 * Live E2E proof of Phase 6 streaming deferral against the real forked
 * `HTTP_Server_CLI` worker (`Encoder_` on port 8085):
 * - (1) Full ROADMAP SSE relay (`Browser` -> `defer()` -> `$Response->SSE->stream()` -> `$Response->HTTP->on(Request\Events::Receive, ...)->request(...)` -> Upstream SSE) over HTTP/1.1 & HTTP/2;
 * - (2) Full NDJSON relay (`$Response->Stream->open(Stream::NDJSON)` + `emit()` + trailers) over HTTP/1.1 & HTTP/2;
 * - (3) End-to-end backpressure: stalled HTTP/2 browser stops upstream flood with server transport delta `< 32 KiB`, and `RST_STREAM(CANCEL)` closes upstream immediately and returns `Response::$streams` to `0`;
 * - (4) Live `RSRC-21` over HTTP/2: interleaved SSE streams observe their own `WPI->Request` (`URI`, `Authorization`, `Cookie`) in both `Tick` and `Close` hooks;
 * - (5) Live single-head guarantee: post-head throw emits `RST_STREAM(CANCEL)` on HTTP/2 and truncates HTTP/1.1 without `0\r\n\r\n` or second status line.
 */
return new Test(
   description: 'It should serve live Phase 6 streaming deferral (ROADMAP SSE/NDJSON relay, end-to-end backpressure, RSRC-21, single-head guarantee)',
   test: new Assertions(Case: function (): Generator {
      $Decode = static function (string $block): array {
         $map = [];
         foreach ((new HPACK)->decode($block, PHP_INT_MAX) ?? [] as [$n, $v]) {
            $map[$n] = $v;
         }

         return $map;
      };

      // Bind upstream listener BEFORE fork to eliminate port-bind TOCTOU race
      $Listener = @stream_socket_server('tcp://127.0.0.1:0', $e1, $e2);
      if ($Listener === false) {
         throw new RuntimeException("Upstream bind failed: {$e2}");
      }
      $bound = (string) stream_socket_get_name($Listener, false);
      $upPort = (int) substr($bound, strrpos($bound, ':') + 1);
      $statusFile = tempnam(sys_get_temp_dir(), 'bootgly_p6_up_');
      $WriteStatus = static function (array $data) use ($statusFile): void {
         $tmp = "{$statusFile}.tmp";
         @file_put_contents($tmp, json_encode($data));
         @rename($tmp, $statusFile);
      };

      $upPid = pcntl_fork();
      if ($upPid < 0) {
         fclose($Listener);
         @unlink($statusFile);
         throw new RuntimeException('Upstream pcntl_fork() failed');
      }
      if ($upPid === 0) {
         $L = $Listener;
         stream_set_blocking($L, false);
         $clients = [];
         $floodSent = 0;
         $floodClosed = false;
         $deadline = microtime(true) + 25.0;

         while (microtime(true) < $deadline) {
            $c = @stream_socket_accept($L, 0.0);
            if ($c !== false) {
               stream_set_blocking($c, false);
               $clients[(int) $c] = ['sock' => $c, 'buf' => '', 'mode' => '', 'step' => 0, 'next' => 0.0, 'out' => ''];
            }
            $now = microtime(true);
            foreach ($clients as $id => &$cl) {
               $sock = $cl['sock'];
               if (is_resource($sock) === false) {
                  unset($clients[$id]);
                  continue;
               }
               if ($cl['mode'] === '') {
                  $d = @fread($sock, 8192);
                  if ($d === '' && @feof($sock)) {
                     @fclose($sock);
                     unset($clients[$id]);
                     continue;
                  }
                  if (is_string($d) && $d !== '') {
                     $cl['buf'] .= $d;
                     if (str_contains($cl['buf'], "\r\n\r\n")) {
                        if (str_contains($cl['buf'], 'GET /upstream/sse ')) {
                           $cl['mode'] = 'sse';
                           $cl['out'] = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
                           $cl['next'] = $now;
                        }
                        else if (str_contains($cl['buf'], 'GET /upstream/ndjson ')) {
                           $cl['mode'] = 'ndjson';
                           $cl['out'] = "HTTP/1.1 200 OK\r\nContent-Type: application/x-ndjson\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
                           $cl['next'] = $now;
                        }
                        else if (str_contains($cl['buf'], 'GET /upstream/flood ')) {
                           $cl['mode'] = 'flood';
                           $cl['out'] = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
                           $cl['next'] = $now;
                        }
                        else {
                           @fwrite($sock, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                           @fclose($sock);
                           unset($clients[$id]);
                           continue;
                        }
                     }
                  }
               }
               else if ($cl['mode'] === 'sse') {
                  if ($cl['out'] === '' && $now >= $cl['next']) {
                     $cl['step']++;
                     if ($cl['step'] <= 5) {
                        $ev = "event: token\nid: {$cl['step']}\ndata: tok-{$cl['step']}\n\n";
                        $cl['out'] = dechex(strlen($ev)) . "\r\n{$ev}\r\n";
                        $cl['next'] = $now + 0.01;
                     }
                     else {
                        $cl['out'] = "0\r\n\r\n";
                        $cl['mode'] = 'closing';
                     }
                  }
               }
               else if ($cl['mode'] === 'ndjson') {
                  if ($cl['out'] === '' && $now >= $cl['next']) {
                     $cl['step']++;
                     if ($cl['step'] <= 5) {
                        $ln = json_encode(['n' => $cl['step']]) . "\n";
                        $cl['out'] = dechex(strlen($ln)) . "\r\n{$ln}\r\n";
                        $cl['next'] = $now + 0.01;
                     }
                     else {
                        $cl['out'] = "0\r\n\r\n";
                        $cl['mode'] = 'closing';
                     }
                  }
               }
               else if ($cl['mode'] === 'flood') {
                  $p = @fread($sock, 1);
                  if ($p === '' && @feof($sock)) {
                     $floodClosed = true;
                     $WriteStatus(['sent' => $floodSent, 'closed' => true]);
                     @fclose($sock);
                     unset($clients[$id]);
                     continue;
                  }
                  while ($cl['step'] < 4096) {
                     if ($cl['out'] === '') {
                        $cl['step']++;
                        $payload = 'data: ' . str_repeat('Z', 4080) . "\n\n";
                        $cl['out'] = dechex(strlen($payload)) . "\r\n{$payload}\r\n";
                     }
                     $w = @fwrite($sock, $cl['out']);
                     if ($w === false) {
                        $floodClosed = true;
                        $WriteStatus(['sent' => $floodSent, 'closed' => true]);
                        @fclose($sock);
                        unset($clients[$id]);
                        continue 2;
                     }
                     if ($w === 0) {
                        break;
                     }
                     $floodSent += $w;
                     $cl['out'] = substr($cl['out'], $w);
                  }
                  $WriteStatus(['sent' => $floodSent, 'closed' => $floodClosed]);
                  continue;
               }

               if ($cl['out'] !== '') {
                  $w = @fwrite($sock, $cl['out']);
                  if ($w === false) {
                     @fclose($sock);
                     unset($clients[$id]);
                     continue;
                  }
                  if ($w > 0) {
                     $cl['out'] = substr($cl['out'], $w);
                  }
                  if ($cl['out'] === '' && $cl['mode'] === 'closing') {
                     @fclose($sock);
                     unset($clients[$id]);
                  }
               }
            }
            unset($cl);
            usleep(2_000);
         }
         @fclose($L);
         exit(0);
      }

      $H2 = null;
      $H2R = null;
      $H2T = null;
      $openSocks = [];

      try {
         // Wait briefly for upstream listener to bind
         $upWait = microtime(true) + 3.0;
         while (microtime(true) < $upWait) {
            $t = @stream_socket_client("tcp://127.0.0.1:{$upPort}", $e1, $e2, 0.1);
            if ($t !== false) {
               fclose($t);
               break;
            }
            usleep(20_000);
         }

         $decodeChunked = static function (string $raw): array {
            $body = '';
            $trailers = '';
            $off = 0;
            while (($EOL = strpos($raw, "\r\n", $off)) !== false) {
               $sz = (int) hexdec(substr($raw, $off, $EOL - $off));
               $off = $EOL + 2;
               if ($sz === 0) {
                  $trailers = trim(substr($raw, $off));
                  break;
               }
               $body .= substr($raw, $off, $sz);
               $off += $sz + 2;
            }

            return [$body, $trailers];
         };

         fclose($Listener);
         $Listener = null;
         $expected = [
            ['token', '1', 'tok-1'],
            ['token', '2', 'tok-2'],
            ['token', '3', 'tok-3'],
            ['token', '4', 'tok-4'],
            ['token', '5', 'tok-5'],
         ];
         $expectedNd = [
            ['n' => 1, 'relayed' => true],
            ['n' => 2, 'relayed' => true],
            ['n' => 3, 'relayed' => true],
            ['n' => 4, 'relayed' => true],
            ['n' => 5, 'relayed' => true],
         ];

         // # 1. HTTP/1.1 SSE relay + NDJSON relay with trailers
         $s1 = stream_socket_client('tcp://127.0.0.1:8085', $e1, $e2, 2.0);
         $openSocks[] = $s1;
         stream_set_timeout($s1, 5);
         fwrite($s1, "GET /phase6/relay-sse?up={$upPort} HTTP/1.1\r\nHost: localhost:8085\r\nConnection: close\r\n\r\n");
         $rawSse = (string) stream_get_contents($s1);
         fclose($s1);
         $sep1 = (int) strpos($rawSse, "\r\n\r\n");
         $headSse = substr($rawSse, 0, $sep1);
         [$sseBody, ] = $decodeChunked(substr($rawSse, $sep1 + 4));
         $h1SseEvents = array_map(
            static fn ($ev): array => [$ev->event, $ev->id, $ev->data],
            (new ClientSSE)->feed($sseBody)
         );

         $s2 = stream_socket_client('tcp://127.0.0.1:8085', $e1, $e2, 2.0);
         $openSocks[] = $s2;
         stream_set_timeout($s2, 5);
         fwrite($s2, "GET /phase6/relay-ndjson?up={$upPort} HTTP/1.1\r\nHost: localhost:8085\r\nConnection: close\r\n\r\n");
         $rawNd = (string) stream_get_contents($s2);
         fclose($s2);
         $sep2 = (int) strpos($rawNd, "\r\n\r\n");
         $headNd = substr($rawNd, 0, $sep2);
         [$ndBody, $ndTrailer] = $decodeChunked(substr($rawNd, $sep2 + 4));
         $ndLines = array_values(array_filter(explode("\n", trim($ndBody))));
         $h1NdDecoded = array_map(static fn (string $ln): mixed => json_decode($ln, true), $ndLines);

         yield new Assertion(
            description: 'HTTP/1.1 live ROADMAP SSE relay and NDJSON relay with trailers complete cleanly with strictly one head'
         )
            ->expect([
               str_starts_with($headSse, 'HTTP/1.1 200 '),
               substr_count($rawSse, 'HTTP/1.1 '),
               stripos($headSse, 'Content-Type: text/event-stream') !== false,
               str_ends_with($rawSse, "0\r\n\r\n"),
               $h1SseEvents,
               stripos($headNd, 'Content-Type: application/x-ndjson') !== false,
               $h1NdDecoded,
               $ndTrailer,
            ])
            ->to->be([true, 1, true, true, $expected, true, $expectedNd, 'x-relayed: 5'])
            ->assert();

         // # 2. HTTP/2 SSE relay + NDJSON relay + end-to-end backpressure
         $H2 = new Client('tcp://127.0.0.1:8085');
         $H2->send(
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', 0x04, 4096))
         );
         // Read server SETTINGS and ACK
         $srvSet = $H2->expect(HTTP2::FRAME_SETTINGS);
         if ($srvSet !== null && ($srvSet['flags'] & HTTP2::FLAG_ACK) === 0) {
            $H2->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
         }

         $H2->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
               [':method', 'GET'], [':scheme', 'http'], [':path', "/phase6/relay-sse?up={$upPort}"], [':authority', 'localhost:8085'],
            ]))
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([
               [':method', 'GET'], [':scheme', 'http'], [':path', "/phase6/relay-ndjson?up={$upPort}"], [':authority', 'localhost:8085'],
            ]))
         );

         $h2SseBody = ''; $h2SseDone = false; $h2SseHead = []; $h2SseHeadCount = 0;
         $h2NdBody = ''; $h2NdDone = false; $h2NdHead = []; $h2NdHeadCount = 0; $h2NdTrailers = [];
         $end = microtime(true) + 5.0;
         while (($h2SseDone === false || $h2NdDone === false) && microtime(true) < $end) {
            $fr = $H2->frame($end - microtime(true));
            if ($fr === null) break;
            if ($fr['stream'] === 1) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $h2SseHeadCount++;
                  $h2SseHead = $Decode($fr['payload']);
               }
               else if ($fr['type'] === HTTP2::FRAME_DATA) {
                  $h2SseBody .= $fr['payload'];
                  $n = strlen($fr['payload']);
                  if ($n > 0) {
                     $H2->send(
                        Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $n))
                        . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', $n))
                     );
                  }
                  if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) $h2SseDone = true;
               }
            }
            else if ($fr['stream'] === 3) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $hdr = $Decode($fr['payload']);
                  if (isset($hdr[':status'])) {
                     $h2NdHeadCount++;
                     $h2NdHead = $hdr;
                  }
                  else {
                     $h2NdTrailers = $hdr;
                  }
                  if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) $h2NdDone = true;
               }
               else if ($fr['type'] === HTTP2::FRAME_DATA) {
                  $h2NdBody .= $fr['payload'];
                  $n = strlen($fr['payload']);
                  if ($n > 0) {
                     $H2->send(
                        Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $n))
                        . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', $n))
                     );
                  }
                  if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) $h2NdDone = true;
               }
            }
         }
         $h2SseEvents = array_map(
            static fn ($ev): array => [$ev->event, $ev->id, $ev->data],
            (new ClientSSE)->feed($h2SseBody)
         );
         $h2NdDecoded = array_map(
            static fn (string $ln): mixed => json_decode($ln, true),
            array_values(array_filter(explode("\n", trim($h2NdBody))))
         );

         yield new Assertion(
            description: 'HTTP/2 live ROADMAP SSE relay and NDJSON relay with trailers complete cleanly'
         )
            ->expect([
               $h2SseHeadCount,
               $h2SseHead[':status'] ?? '',
               $h2SseHead['content-type'] ?? '',
               $h2SseDone,
               $h2SseEvents,
               $h2NdHeadCount,
               $h2NdHead[':status'] ?? '',
               $h2NdHead['content-type'] ?? '',
               $h2NdDone,
               $h2NdDecoded,
               $h2NdTrailers['x-relayed'] ?? '',
            ])
            ->to->be([1, '200', 'text/event-stream', true, $expected, 1, '200', 'application/x-ndjson', true, $expectedNd, '5'])
            ->assert();

         // # 3. End-to-end backpressure on HTTP/2: stalled browser stops upstream with bounded server bytes
         $readMetrics = static function (int $sid) use ($H2): array {
            $H2->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([
               [':method', 'GET'], [':scheme', 'http'], [':path', '/phase6/metrics'], [':authority', 'localhost:8085'],
            ])));
            $b = '';
            $dl = microtime(true) + 3.0;
            while (microtime(true) < $dl) {
               $fr = $H2->frame($dl - microtime(true));
               if ($fr === null) break;
               if ($fr['stream'] === $sid && $fr['type'] === HTTP2::FRAME_DATA) {
                  $b .= $fr['payload'];
                  $n = strlen($fr['payload']);
                  if ($n > 0) {
                     $H2->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $n)));
                  }
                  if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) break;
               }
            }

            return json_decode($b, true) ?: [];
         };

         $mBefore = $readMetrics(5);

         // Open flood relay on stream 7 with 4096 B window and DO NOT send stream WINDOW_UPDATE
         $H2->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, HPACK::encode([
            [':method', 'GET'], [':scheme', 'http'], [':path', "/phase6/relay-sse?up={$upPort}&mode=flood"], [':authority', 'localhost:8085'],
         ])));
         $got7 = 0;
         $dl7 = microtime(true) + 2.0;
         while ($got7 < 4096 && microtime(true) < $dl7) {
            $fr = $H2->frame($dl7 - microtime(true));
            if ($fr === null) break;
            if ($fr['stream'] === 7 && $fr['type'] === HTTP2::FRAME_DATA) {
               $got7 += strlen($fr['payload']);
               if (strlen($fr['payload']) > 0) {
                  $H2->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', strlen($fr['payload']))));
               }
            }
         }
         // Poll up to 2.0s for two consecutive samples 200ms apart to stabilize (< 10 MiB of 16.8 MiB flood)
         $upstreamPaused = false;
         $stableUntil = microtime(true) + 2.0;
         $prevSent = -1;
         while (microtime(true) < $stableUntil) {
            usleep(200_000);
            $curSample = json_decode((string) @file_get_contents($statusFile), true) ?: [];
            $curSent = (int) ($curSample['sent'] ?? -1);
            if ($curSent > 0 && $curSent === $prevSent && $curSent < 10_000_000) {
               $upstreamPaused = true;
               break;
            }
            $prevSent = $curSent;
         }

         $mMid = $readMetrics(9);
         $deltaTransport = ($mMid['transport'] ?? 0) - ($mBefore['transport'] ?? 0);

         // Cancel stream 7 -> poll up to 2.0s for upstream EOF & server streams -> 0
         $H2->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 7, pack('N', Errors::Cancel->value)));
         $upAfter = [];
         $pollUntil = microtime(true) + 2.0;
         while (microtime(true) < $pollUntil) {
            $upAfter = json_decode((string) @file_get_contents($statusFile), true) ?: [];
            if (($upAfter['closed'] ?? false) === true) {
               break;
            }
            usleep(20_000);
         }
         $mAfter = $readMetrics(11);

         yield new Assertion(
            description: 'Stalled HTTP/2 browser stops upstream flood with server transport delta in (0, 32 KiB), and RST_STREAM closes upstream & releases stream'
         )
            ->expect([
               $got7 === 4096,
               $upstreamPaused,
               $mMid['streams'] ?? -1,
               $deltaTransport > 0 && $deltaTransport < 32_768,
               $upAfter['closed'] ?? false,
               $mAfter['streams'] ?? -1,
            ])
            ->to->be([true, true, 1, true, true, 0])
            ->assert();

         // # 4. Live RSRC-21 over HTTP/2: interleaved streams read their own WPI->Request in Tick & Close
         $H2R = new Client('tcp://127.0.0.1:8085');
         $H2R->preface();
         $H2R->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
               [':method', 'GET'], [':scheme', 'http'], [':path', '/phase6/rsrc21?tag=a1'], [':authority', 'localhost:8085'],
               ['authorization', 'Bearer live-a1'], ['cookie', 'who=live-a1'],
            ]))
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([
               [':method', 'GET'], [':scheme', 'http'], [':path', '/phase6/rsrc21?tag=c1'], [':authority', 'localhost:8085'],
               ['authorization', 'Bearer live-c1'], ['cookie', 'who=live-c1'],
            ]))
         );
         $r21Data = [1 => '', 3 => ''];
         $r21Done = [1 => false, 3 => false];
         $dlR = microtime(true) + 4.0;
         while (($r21Done[1] === false || $r21Done[3] === false) && microtime(true) < $dlR) {
            $fr = $H2R->frame($dlR - microtime(true));
            if ($fr === null) break;
            if (isset($r21Data[$fr['stream']]) && $fr['type'] === HTTP2::FRAME_DATA) {
               $r21Data[$fr['stream']] .= $fr['payload'];
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $r21Done[$fr['stream']] = true;
               }
            }
         }
         $evA = array_map(static fn ($e) => json_decode($e->data, true), (new ClientSSE)->feed($r21Data[1]));
         $evC = array_map(static fn ($e) => json_decode($e->data, true), (new ClientSSE)->feed($r21Data[3]));

         $H2R->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, HPACK::encode([
            [':method', 'GET'], [':scheme', 'http'], [':path', '/phase6/rsrc21-report'], [':authority', 'localhost:8085'],
         ])));
         $repBody = '';
         $dlRep = microtime(true) + 2.0;
         while (microtime(true) < $dlRep) {
            $fr = $H2R->frame($dlRep - microtime(true));
            if ($fr === null) break;
            if ($fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_DATA) {
               $repBody .= $fr['payload'];
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) break;
            }
         }
         $closedMap = json_decode($repBody, true) ?: [];
         $H2R->close();

         yield new Assertion(
            description: 'Live RSRC-21 over HTTP/2: interleaved SSE Tick and Close hooks each observe their own WPI->Request'
         )
            ->expect([
               $evA[0]['URI'] ?? '',
               $evA[0]['auth'] ?? '',
               $evA[0]['cookie'] ?? '',
               $evA[1]['auth'] ?? '',
               $evC[0]['auth'] ?? '',
               $evC[1]['cookie'] ?? '',
               $closedMap['a1'] ?? null,
               $closedMap['c1'] ?? null,
            ])
            ->to->be([
               '/phase6/rsrc21?tag=a1',
               'Bearer live-a1',
               'live-a1',
               'Bearer live-a1',
               'Bearer live-c1',
               'live-c1',
               ['URI' => '/phase6/rsrc21?tag=a1', 'auth' => 'Bearer live-a1', 'cookie' => 'live-a1'],
               ['URI' => '/phase6/rsrc21?tag=c1', 'auth' => 'Bearer live-c1', 'cookie' => 'live-c1'],
            ])
            ->assert();

         // # 5. Live single-head guarantee on post-head throw (HTTP/2 RST_STREAM + HTTP/1.1 truncation)
         $H2->close();
         $H2T = new Client('tcp://127.0.0.1:8085');
         $H2T->preface();
         $H2T->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
            [':method', 'GET'], [':scheme', 'http'], [':path', '/phase6/throw-mid'], [':authority', 'localhost:8085'],
         ])));
         $h13Headers = 0; $h13Data = ''; $h13Rst = -1; $h13EndStream = false;
         $dl13 = microtime(true) + 3.0;
         while ($h13Rst === -1 && microtime(true) < $dl13) {
            $fr = $H2T->frame($dl13 - microtime(true));
            if ($fr === null) break;
            if ($fr['stream'] === 1) {
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0 && ($fr['type'] === HTTP2::FRAME_HEADERS || $fr['type'] === HTTP2::FRAME_DATA)) {
                  $h13EndStream = true;
               }
               if ($fr['type'] === HTTP2::FRAME_HEADERS) $h13Headers++;
               else if ($fr['type'] === HTTP2::FRAME_DATA) $h13Data .= $fr['payload'];
               else if ($fr['type'] === HTTP2::FRAME_RST_STREAM) $h13Rst = unpack('N', $fr['payload'])[1] ?? -1;
            }
         }
         $H2T->close();

         $s3 = stream_socket_client('tcp://127.0.0.1:8085', $e1, $e2, 2.0);
         $openSocks[] = $s3;
         stream_set_timeout($s3, 3);
         fwrite($s3, "GET /phase6/throw-mid HTTP/1.1\r\nHost: localhost:8085\r\n\r\n");
         $rawThrow = (string) stream_get_contents($s3);
         $s3TimedOut = (bool) (stream_get_meta_data($s3)['timed_out'] ?? true);
         $s3EOF = feof($s3);
         fclose($s3);

         yield new Assertion(
            description: 'Live post-head throw emits strictly 1 head + RST_STREAM(CANCEL) without END_STREAM on HTTP/2 and closes HTTP/1.1 cleanly without 0\\r\\n\\r\\n'
         )
            ->expect([
               $h13Headers,
               $h13Data,
               $h13EndStream,
               $h13Rst,
               substr_count($rawThrow, 'HTTP/1.1 '),
               str_contains($rawThrow, 'before-boom'),
               str_contains($rawThrow, "0\r\n\r\n"),
               $s3TimedOut,
               $s3EOF,
            ])
            ->to->be([1, 'before-boom', false, Errors::Cancel->value, 1, true, false, false, true])
            ->assert();
      }
      finally {
         if ($H2 !== null) {
            $H2->close();
         }
         if ($H2R !== null) {
            $H2R->close();
         }
         if ($H2T !== null) {
            $H2T->close();
         }
         foreach ($openSocks as $sock) {
            if (is_resource($sock)) {
               @fclose($sock);
            }
         }
         if (is_resource($Listener)) {
            @fclose($Listener);
         }
         if ($upPid > 0) {
            posix_kill($upPid, SIGKILL);
            pcntl_waitpid($upPid, $st);
         }
         @unlink($statusFile);
         @unlink("{$statusFile}.tmp");
      }
   })
);
