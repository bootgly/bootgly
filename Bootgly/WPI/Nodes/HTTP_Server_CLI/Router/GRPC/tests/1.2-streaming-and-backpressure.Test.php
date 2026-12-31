<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests;


use function base64_decode;
use function count;
use function function_exists;
use function is_array;
use function microtime;
use function ord;
use function pack;
use function sha1;
use function str_repeat;
use function strlen;
use function substr;
use Generator;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;


return new Test(
   description: 'Router\\GRPC ServerStream (0-msg Trailers-Only, real Fiber parking & default 65536 watermark backpressure with 55+ unary + streaming siblings, Writer overrides/limits/Refusal), ClientStream & BidiStream',
   test: new Assertions(Case: function (): Generator {
      // # 1. ServerStream: 0-message Trailers-Only OK + 5-message stream + multi-value initial headers over h2c & TLS h2
      $ZeroReq = new EchoRequest;
      $ZeroReq->text = 'empty';
      $ZeroReq->count = 0;

      $MultiReq = new EchoRequest;
      $MultiReq->text = 'msg';
      $MultiReq->count = 5;

      $S1 = Harness::connect(Harness::PORT_AUTO, false);
      $rZero = Harness::call($S1, 1, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($ZeroReq)));
      $rMultiH2C = Harness::call($S1, 3, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($MultiReq)));
      $S1->close();

      $S1TLS = Harness::connect(Harness::PORT_TLS, true);
      $rMultiTLS = Harness::call(
         $S1TLS,
         1,
         '/benchmark.BenchmarkService/StreamReplies',
         Wire::pack(Protobuf::encode($MultiReq)),
         scheme: 'https',
         authority: 'localhost:' . Harness::PORT_TLS,
      );
      $S1TLS->close();

      $h2cTexts = [];
      $buf = $rMultiH2C['data'];
      $off = 0;
      while (($payload = Wire::extract($buf, Wire::DEFAULT_MAX_SIZE, null, $off)) !== null) {
         $h2cTexts[] = Protobuf::decode($payload, EchoReply::class)->text;
      }

      $tlsCount = 0;
      $bufTls = $rMultiTLS['data'];
      $offTls = 0;
      while (($payload = Wire::extract($bufTls, Wire::DEFAULT_MAX_SIZE, null, $offTls)) !== null) {
         Protobuf::decode($payload, EchoReply::class);
         $tlsCount++;
      }

      $streamBins = [];
      $rawStreamBins = $rMultiH2C['headers']['x-stream-bin'] ?? [];
      if (is_array($rawStreamBins)) {
         foreach ($rawStreamBins as $item) {
            $streamBins[] = base64_decode($item, true);
         }
      }

      yield new Assertion(
         description: 'ServerStream emits single-frame Trailers-Only OK for 0 messages and ordered LPM messages + multi-value headers/trailers over h2c & TLS h2'
      )
         ->expect([
            $rZero['headerFrames'],
            $rZero['dataFrames'],
            $rZero['headers']['grpc-status'] ?? '',
            $rZero['headers']['x-stream-mode'] ?? '',
            $rZero['headers']['x-stream-count'] ?? '',
            $rMultiH2C['headers']['x-stream-mode'] ?? '',
            $rMultiH2C['headers']['x-stream-multi'] ?? [],
            $streamBins,
            $rMultiH2C['trailers']['grpc-status'] ?? '',
            $rMultiH2C['trailers']['x-stream-count'] ?? '',
            $h2cTexts,
            $tlsCount,
            $rMultiTLS['trailers']['grpc-status'] ?? '',
         ])
         ->to->be([
            1,
            0,
            '0',
            'server',
            '0',
            'server',
            ['one', ''],
            ['', "\x09\x0A"],
            '0',
            '5',
            ['msg#1', 'msg#2', 'msg#3', 'msg#4', 'msg#5'],
            5,
            '0',
         ])
         ->assert();

      // # 2. Real Fiber parking proof (`R1-T3`): slow-client ServerStream parks BEFORE WINDOW_UPDATE
      //      (`streams === 1, streamEmitted < 12, strlen($s1Data) === 16_384`), while 55 concurrent unary
      //      streams PLUS a concurrent deferred ServerStream sibling proceed on the SAME connection!
      $BackClient = Harness::connect(
         Harness::PORT_AUTO,
         false,
         pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 16_384)
      );

      // Stream 1: large ServerStream (12 * ~16 KiB = ~196 KiB > 16 KiB stream window + 16 KiB watermark)
      $BigReq = new EchoRequest;
      $BigReq->text = 'big';
      $BigReq->count = 12;
      $BackClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/benchmark.BenchmarkService/StreamReplies'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, Wire::pack(Protobuf::encode($BigReq)))
      );

      // Wait until Stream 1 fills its 16 KiB stream window
      $s1Data = '';
      $s1Trailers = [];
      $s1Done = false;
      $deadline = microtime(true) + 3.0;
      while (strlen($s1Data) < 16_384 && microtime(true) < $deadline) {
         $fr = $BackClient->frame($deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
            $s1Data .= $fr['payload'];
         }
      }

      // Prove real Fiber parking BEFORE sending WINDOW_UPDATE (`R1-T3`)
      $parkedMetrics = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['streams'] ?? 0) === 1 && ($m['streamEmitted'] ?? 0) >= 1,
      );
      $parkedStreams = $parkedMetrics['streams'] ?? -1;
      $parkedEmitted = (int) ($parkedMetrics['streamEmitted'] ?? 99);
      $parkedBytes = strlen($s1Data);

      // Pipeline 55 concurrent unary streams (3..111) PLUS a concurrent deferred ServerStream sibling (113)
      $concurrentCount = 55;
      $batch = '';
      for ($i = 0; $i < $concurrentCount; $i++) {
         $sid = 3 + ($i * 2);
         $Sum = new SumRequest;
         $Sum->a = $i;
         $Sum->b = 100;
         $batch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/benchmark.BenchmarkService/GetSum'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ]))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, Wire::pack(Protobuf::encode($Sum)));
      }
      $SibReq = new EchoRequest;
      $SibReq->text = 'sib';
      $SibReq->count = 3;
      $sibStream = 113;
      $batch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sibStream, HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/benchmark.BenchmarkService/StreamReplies'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/grpc'],
      ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sibStream, Wire::pack(Protobuf::encode($SibReq)));

      // Replenish connection-level window slightly so siblings fit while Stream 1 stays window-starved
      $BackClient->send(
         Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_536))
         . $batch
      );

      $unaryData = [];
      $unaryOk = 0;
      $sibData = '';
      $sibDone = false;
      $sibStatus = '';
      $unaryDeadline = microtime(true) + 5.0;
      while (($unaryOk < $concurrentCount || $sibDone === false) && microtime(true) < $unaryDeadline) {
         $fr = $BackClient->frame($unaryDeadline - microtime(true));
         if ($fr === null) {
            break;
         }
         $sid = $fr['stream'];
         if ($sid === 1) {
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $s1Data .= $fr['payload'];
            }
            continue;
         }
         if ($sid === $sibStream) {
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $sibData .= $fr['payload'];
            }
            else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $tr = Harness::decode($fr['payload'], $fr['fields'] ?? null);
               $sibStatus = (string) ($tr['grpc-status'] ?? '');
               $sibDone = true;
            }
            continue;
         }
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $unaryData[$sid] = ($unaryData[$sid] ?? '') . $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $tr = Harness::decode($fr['payload'], $fr['fields'] ?? null);
            if (($tr['grpc-status'] ?? '') === '0') {
               $unaryOk++;
            }
         }
      }

      $allUnaryExact = ($unaryOk === $concurrentCount);
      if ($allUnaryExact) {
         for ($i = 0; $i < $concurrentCount; $i++) {
            $sid = 3 + ($i * 2);
            $Rep = Protobuf::decode(Wire::unpack($unaryData[$sid] ?? ''), SumReply::class);
            if ($Rep->result !== $i + 100) {
               $allUnaryExact = false;
               break;
            }
         }
      }

      $sibMsgs = 0;
      $sibOff = 0;
      while (($p = Wire::extract($sibData, Wire::DEFAULT_MAX_SIZE, null, $sibOff)) !== null) {
         Protobuf::decode($p, EchoReply::class);
         $sibMsgs++;
      }

      // Unblock Stream 1 and drain all 12 large messages
      $BackClient->send(
         Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 524_288))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 524_288))
      );

      $s1Deadline = microtime(true) + 5.0;
      while ($s1Done === false && microtime(true) < $s1Deadline) {
         $fr = $BackClient->frame($s1Deadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] !== 1) {
            continue;
         }
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $s1Data .= $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $s1Trailers = Harness::decode($fr['payload'], $fr['fields'] ?? null);
            $s1Done = true;
         }
      }
      $BackClient->close();

      $s1Msgs = 0;
      $s1Off = 0;
      while (($payload = Wire::extract($s1Data, Wire::DEFAULT_MAX_SIZE, null, $s1Off)) !== null) {
         $Decoded = Protobuf::decode($payload, EchoReply::class);
         if (strlen($Decoded->text) === 16_384) {
            $s1Msgs++;
         }
      }

      yield new Assertion(
         description: 'Slow-client ServerStream genuinely parks its Fiber before WINDOW_UPDATE while 55 concurrent unary streams + a streaming sibling complete unblocked, then drains all 12 frames'
      )
         ->expect([
            $parkedStreams,
            $parkedEmitted < 12,
            $parkedBytes,
            $unaryOk,
            $allUnaryExact,
            $sibDone && $sibMsgs === 3 && $sibStatus === '0',
            $s1Done,
            $s1Msgs,
            $s1Trailers['grpc-status'] ?? '',
         ])
         ->to->be([
            1,
            true,
            16_384,
            55,
            true,
            true,
            true,
            12,
            '0',
         ])
         ->assert();

      // # 3. Default 65,535 B HTTP/2 initial window / default 65,536 B GRPC watermark backpressure check (`R1-T3`)
      $DefClient = Harness::connect(Harness::PORT_AUTO, false);
      $DefReq = new EchoRequest;
      $DefReq->text = 'def';
      $DefReq->count = 16; // 16 * ~16 KiB = ~262 KiB > 65,535 B window + 65,536 B watermark
      $DefClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/default.StreamService/BigDefault'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, Wire::pack(Protobuf::encode($DefReq)))
      );

      $defData = '';
      $defDeadline = microtime(true) + 3.0;
      while (strlen($defData) < 65_535 && microtime(true) < $defDeadline) {
         $fr = $DefClient->frame($defDeadline - microtime(true));
         if ($fr === null) {
            break;
         }
         if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
            $defData .= $fr['payload'];
         }
      }
      $defParked = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['streams'] ?? 0) === 1 && ($m['defaultEmitted'] ?? 0) >= 4,
      );
      $defBytesBefore = strlen($defData);
      $defEmittedBefore = (int) ($defParked['defaultEmitted'] ?? 99);

      $DefClient->send(
         Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 524_288))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 524_288))
      );
      $defRest = Harness::collect($DefClient, 1, 5.0);
      $DefClient->close();
      $defData .= $defRest['data'];
      $defCount = 0;
      $defOff = 0;
      while (($p = Wire::extract($defData, Wire::DEFAULT_MAX_SIZE, null, $defOff)) !== null) {
         Protobuf::decode($p, EchoReply::class);
         $defCount++;
      }

      yield new Assertion(
         description: 'Default 65,535 B HTTP/2 window and 65,536 B GRPC watermark park producer before WINDOW_UPDATE and drain all 16 frames cleanly'
      )
         ->expect([
            $defBytesBefore,
            $defEmittedBefore < 16,
            $defCount,
            $defRest['headers']['grpc-status'] ?? '',
         ])
         ->to->be([
            65_535,
            true,
            16,
            '0',
         ])
         ->assert();

      // # 4. Writer contracts (`R1-T4`): Writer::__invoke(), streaming compress overrides (+ unaccepted fallback),
      //      encode-before-open maxSendSize (pre-open Trailers-Only '8' vs post-open trailing '8'), wrong type ('13'), Refusal ('14')
      $WClient = Harness::connect(Harness::PORT_AUTO, false);

      $InvReq = new EchoRequest;
      $InvReq->text = 'invoke-writer';
      $InvReq->count = 2;
      $rInv = Harness::call($WClient, 1, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($InvReq)));
      $invMsgs = [];
      $invBuf = $rInv['data'];
      $invOff = 0;
      while (($p = Wire::extract($invBuf, Wire::DEFAULT_MAX_SIZE, null, $invOff)) !== null) {
         $invMsgs[] = Protobuf::decode($p, EchoReply::class)->text;
      }

      $CompOvReq = new EchoRequest;
      $CompOvReq->text = 'compress-override';
      $CompOvReq->count = 2;
      $zlibReady = function_exists('gzencode') && function_exists('inflate_init');
      $rCompAcc = Harness::call(
         $WClient,
         3,
         '/benchmark.BenchmarkService/StreamReplies',
         Wire::pack(Protobuf::encode($CompOvReq)),
         extraHeaders: [['grpc-accept-encoding', 'identity,gzip']],
      );
      $rCompUnacc = Harness::call(
         $WClient,
         5,
         '/benchmark.BenchmarkService/StreamReplies',
         Wire::pack(Protobuf::encode($CompOvReq)),
         extraHeaders: [['grpc-accept-encoding', 'identity']],
      );

      // Parse flags of msg 1 & msg 2 on accepted stream (compressed=true then compressed=false)
      $compOvOk = true;
      if ($zlibReady) {
         $rawAcc = $rCompAcc['data'];
         $flag1 = ord($rawAcc[0] ?? "\xFF");
         $offAcc = 0;
         $p1 = Wire::extract($rawAcc, Wire::DEFAULT_MAX_SIZE, Wire::ENCODING_GZIP, $offAcc);
         $flag2 = ord($rawAcc[$offAcc] ?? "\xFF");
         $p2 = Wire::extract($rawAcc, Wire::DEFAULT_MAX_SIZE, Wire::ENCODING_GZIP, $offAcc);
         $compOvOk = ($rCompAcc['headers']['grpc-encoding'] ?? '') === 'gzip'
            && $flag1 === 1
            && $flag2 === 0
            && $p1 !== null && Protobuf::decode($p1, EchoReply::class)->index === 1
            && $p2 !== null && Protobuf::decode($p2, EchoReply::class)->index === 2;
      }
      // Unaccepted gzip client must receive uncompressed frames and no grpc-encoding header
      $unaccFlag1 = ord($rCompUnacc['data'][0] ?? "\xFF");
      $unaccOk = isSet($rCompUnacc['headers']['grpc-encoding']) === false
         && $unaccFlag1 === 0
         && ($rCompUnacc['trailers']['grpc-status'] ?? '') === '0';

      // Encode-before-open maxSendSize: pre-open Trailers-Only '8' vs post-open trailing '8'
      $PreSizeReq = new EchoRequest;
      $PreSizeReq->text = 'pre-open';
      $rPreSize = Harness::call($WClient, 7, '/benchmark.BenchmarkService/TinyStream', Wire::pack(Protobuf::encode($PreSizeReq)));

      $PostSizeReq = new EchoRequest;
      $PostSizeReq->text = 'post-open';
      $rPostSize = Harness::call($WClient, 9, '/benchmark.BenchmarkService/TinyStream', Wire::pack(Protobuf::encode($PostSizeReq)));

      // Wrong response class in Writer::send() -> Trailers-Only INTERNAL ('13')
      $WrongWReq = new EchoRequest;
      $WrongWReq->text = 'wrong-type';
      $WrongWReq->count = 1;
      $rWrongW = Harness::call($WClient, 11, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($WrongWReq)));

      // Refusal (`Response::$maxStreams = 1` with 1 active stream open) -> Trailers-Only UNAVAILABLE ('14')
      Harness::configure(['maxStreams' => 1]);
      try {
         $WClient->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 13, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/benchmark.BenchmarkService/ParkCancel'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ])));
         $parkedCap = false;
         $capDl = microtime(true) + 3.0;
         while ($parkedCap === false && microtime(true) < $capDl) {
            $fr = $WClient->frame($capDl - microtime(true));
            if ($fr !== null && $fr['stream'] === 13 && $fr['type'] === HTTP2::FRAME_DATA) {
               $parkedCap = true;
            }
         }
         $RefReq = new EchoRequest;
         $RefReq->text = 'refused';
         $RefReq->count = 1;
         $rRefusal = Harness::call($WClient, 15, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($RefReq)));
         $WClient->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 13, pack('N', Errors::Cancel->value)));
      }
      finally {
         Harness::configure(['reset' => true]);
      }
      $WClient->close();
      Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['streams'] ?? -1) === 0,
      );

      yield new Assertion(
         description: 'Writer::__invoke(), per-message compress overrides, unaccepted-gzip fallback, pre/post-open maxSendSize RESOURCE_EXHAUSTED, wrong class INTERNAL & Refusal UNAVAILABLE all hold'
      )
         ->expect([
            $invMsgs,
            $rInv['trailers']['grpc-status'] ?? '',
            $compOvOk,
            $unaccOk,
            $rPreSize['headerFrames'] === 1 && $rPreSize['dataFrames'] === 0 && ($rPreSize['headers']['grpc-status'] ?? '') === '8',
            $rPostSize['dataFrames'] >= 1 && ($rPostSize['trailers']['grpc-status'] ?? '') === '8',
            $rWrongW['headerFrames'] === 1 && ($rWrongW['headers']['grpc-status'] ?? '') === '13',
            $rRefusal['headerFrames'] === 1 && ($rRefusal['headers']['grpc-status'] ?? '') === '14',
         ])
         ->to->be([
            ['invoke-writer#1', 'invoke-writer#2'],
            '0',
            true,
            true,
            true,
            true,
            true,
            true,
         ])
         ->assert();

      // # 5. ClientStream: split + coalesced frames, gzip, RESOURCE_EXHAUSTED oversize, truncated EOF
      $CS = Harness::connect(Harness::PORT_AUTO, false);
      $frames = [];
      $expectedRaw = '';
      for ($i = 1; $i <= 5; $i++) {
         $C = new ChunkRequest;
         $C->data = "part-{$i}-" . str_repeat('x', 20);
         $C->seq = $i;
         $expectedRaw .= $C->data;
         $frames[] = Wire::pack(Protobuf::encode($C));
      }
      $f0 = $frames[0];
      $CS->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/benchmark.BenchmarkService/SumStream'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, substr($f0, 0, 3))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, substr($f0, 3))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 1, "{$frames[1]}{$frames[2]}{$frames[3]}")
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $frames[4])
      );
      $rCS = Harness::collect($CS, 1);
      $Summary = Protobuf::decode(Wire::unpack($rCS['data']), ChunkSummary::class);

      $BigChunk = new ChunkRequest;
      $BigChunk->data = str_repeat('O', 600);
      $BigChunk->seq = 1;
      $rOversize = Harness::call(
         $CS,
         3,
         '/benchmark.BenchmarkService/SumStream',
         Wire::pack(Protobuf::encode($BigChunk), maxSize: 2048),
      );
      $rTrunc = Harness::call(
         $CS,
         5,
         '/benchmark.BenchmarkService/SumStream',
         "\x00\x00\x00\x00\x20partial",
      );

      if ($zlibReady) {
         $G1 = new ChunkRequest;
         $G1->data = str_repeat('gzip-chunk-', 10);
         $G1->seq = 1;
         $G2 = new ChunkRequest;
         $G2->data = str_repeat('second-one-', 10);
         $G2->seq = 2;
         $rCSGzip = Harness::call(
            $CS,
            7,
            '/benchmark.BenchmarkService/SumStream',
            Wire::pack(Protobuf::encode($G1), compressed: true, encoding: Wire::ENCODING_GZIP)
               . Wire::pack(Protobuf::encode($G2), compressed: true, encoding: Wire::ENCODING_GZIP),
            extraHeaders: [['grpc-encoding', 'gzip']],
         );
         $GzipSummary = Protobuf::decode(Wire::unpack($rCSGzip['data']), ChunkSummary::class);
         $gzipCsOk = ($GzipSummary->count === 2 && $GzipSummary->digest === sha1("{$G1->data}{$G2->data}"));
      }
      else {
         $rCSNoZlib = Harness::call(
            $CS,
            7,
            '/benchmark.BenchmarkService/SumStream',
            "\x01\x00\x00\x00\x00",
            extraHeaders: [['grpc-encoding', 'gzip']],
         );
         $gzipCsOk = ($rCSNoZlib['headers']['grpc-status'] ?? '') === '12';
      }
      $CS->close();

      yield new Assertion(
         description: 'ClientStream aggregates split/coalesced & gzip frames, enforces RESOURCE_EXHAUSTED oversize cap, and rejects truncated EOF with INTERNAL'
      )
         ->expect([
            $Summary->count,
            $Summary->bytes,
            $Summary->digest,
            $rCS['trailers']['grpc-status'] ?? '',
            $rCS['trailers']['x-chunks'] ?? '',
            $rOversize['headers']['grpc-status'] ?? '',
            $rTrunc['headers']['grpc-status'] ?? '',
            $gzipCsOk,
         ])
         ->to->be([
            5,
            strlen($expectedRaw),
            sha1($expectedRaw),
            '0',
            '5',
            '8',
            '13',
            true,
         ])
         ->assert();

      // # 6. BidiStream: true interleaved ping-pong over ONE stream on h2c, TLS h2, and dedicated HTTP2
      $runBidi = static function (int $port, bool $TLS): array {
         $Client = Harness::connect($port, $TLS);
         $Client->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', $TLS ? 'https' : 'http'],
            [':path', '/benchmark.BenchmarkService/Chat'],
            [':authority', "localhost:{$port}"],
            ['content-type', 'application/grpc'],
         ])));

         $replies = [];
         $gotHead = false;
         $buf = '';
         $off = 0;

         for ($turn = 1; $turn <= 3; $turn++) {
            $Msg = new EchoRequest;
            $Msg->text = "turn-{$turn}";
            $Msg->count = $turn;
            $Client->send(Frame::pack(HTTP2::FRAME_DATA, 0, 1, Wire::pack(Protobuf::encode($Msg))));

            $deadline = microtime(true) + 3.0;
            while (count($replies) < $turn && microtime(true) < $deadline) {
               $fr = $Client->frame($deadline - microtime(true));
               if ($fr === null) {
                  break;
               }
               if ($fr['stream'] !== 1) {
                  continue;
               }
               if ($fr['type'] === HTTP2::FRAME_HEADERS && $gotHead === false) {
                  $gotHead = true;
               }
               else if ($fr['type'] === HTTP2::FRAME_DATA) {
                  $buf .= $fr['payload'];
                  while (($payload = Wire::extract($buf, Wire::DEFAULT_MAX_SIZE, null, $off)) !== null) {
                     $replies[] = Protobuf::decode($payload, EchoReply::class)->text;
                  }
               }
            }
         }

         $Client->send(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, ''));
         $trail = Harness::collect($Client, 1);
         $Client->close();

         return [
            $replies,
            $trail['headers']['grpc-status'] ?? '',
            $trail['headers']['x-bidi-turns'] ?? '',
         ];
      };

      $bidiH2C = $runBidi(Harness::PORT_AUTO, false);
      $bidiTLS = $runBidi(Harness::PORT_TLS, true);
      $bidiDed = $runBidi(Harness::PORT_H2_ONLY, false);

      yield new Assertion(
         description: 'BidiStream interleaves 3 live request/response ping-pong turns over one stream on h2c, TLS h2, and dedicated Protocols::HTTP2'
      )
         ->expect([$bidiH2C, $bidiTLS, $bidiDed])
         ->to->be([
            [['pong:turn-1', 'pong:turn-2', 'pong:turn-3'], '0', '3'],
            [['pong:turn-1', 'pong:turn-2', 'pong:turn-3'], '0', '3'],
            [['pong:turn-1', 'pong:turn-2', 'pong:turn-3'], '0', '3'],
         ])
         ->assert();
   })
);
