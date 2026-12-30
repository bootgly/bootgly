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


use function count;
use function json_encode;
use function microtime;
use function pack;
use Generator;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Health\CheckResponse;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;


return new Test(
   description: 'Router\\GRPC grpc-timeout deadlines (independent of Response::$deferredTimeout), pre/post-send Status, open-conn RST_STREAM Fiber/timer/share leak proofs & Health Check/Watch + overflow fast-fail',
   test: new Assertions(Case: function (): Generator {
      // # 1. Invalid grpc-timeout -> INVALID_ARGUMENT (3), 0n -> immediate DEADLINE_EXCEEDED (4)
      $SumReq = new SumRequest;
      $SumReq->a = 1;
      $SumReq->b = 2;
      $sumFrame = Wire::pack(Protobuf::encode($SumReq));

      $T0 = Harness::connect(Harness::PORT_AUTO, false);
      $rBadTimeout = Harness::call(
         $T0,
         1,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-timeout', 'not-valid']],
      );
      $rZeroTimeout = Harness::call(
         $T0,
         3,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-timeout', '0n']],
      );
      // 1-arg `$fastUnary` sync handler exceeding `grpc-timeout` -> DEADLINE_EXCEEDED (4), within timeout -> OK (0)
      $FastSlowReq = new EchoRequest;
      $FastSlowReq->text = 'sync';
      $FastSlowReq->delay = 45;
      $rFastExpired = Harness::call(
         $T0,
         5,
         '/benchmark.BenchmarkService/FastSlowUnary',
         Wire::pack(Protobuf::encode($FastSlowReq)),
         extraHeaders: [['grpc-timeout', '15m']],
      );
      $FastOkReq = new EchoRequest;
      $FastOkReq->text = 'sync-ok';
      $FastOkReq->delay = 0;
      $rFastOk = Harness::call(
         $T0,
         7,
         '/benchmark.BenchmarkService/FastSlowUnary',
         Wire::pack(Protobuf::encode($FastOkReq)),
         extraHeaders: [['grpc-timeout', '2S']],
      );
      $T0->close();

      yield new Assertion(
         description: 'Invalid grpc-timeout returns INVALID_ARGUMENT (3), 0n & expired 1-arg fastUnary return DEADLINE_EXCEEDED (4), and in-budget fastUnary returns OK (0)'
      )
         ->expect([
            $rBadTimeout['headerFrames'],
            $rBadTimeout['headers']['grpc-status'] ?? '',
            $rZeroTimeout['headerFrames'],
            $rZeroTimeout['headers']['grpc-status'] ?? '',
            $rFastExpired['headerFrames'],
            $rFastExpired['headers']['grpc-status'] ?? '',
            $rFastOk['trailers']['grpc-status'] ?? '',
         ])
         ->to->be([
            1,
            '3',
            1,
            '4',
            1,
            '4',
            '0',
         ])
         ->assert();

      // # 2. Live grpc-timeout expiry across ALL 4 call types + immediate zero-leak metrics proof (`R1-T2`)
      $T1 = Harness::connect(Harness::PORT_AUTO, false);

      // 2a. Unary SlowUnary (sleeps 1500ms, timeout 120m) -> Trailers-Only DEADLINE_EXCEEDED (4)
      $SlowReq = new EchoRequest;
      $SlowReq->text = 'slow';
      $SlowReq->delay = 1500;
      $rUnaryTo = Harness::call(
         $T1,
         1,
         '/benchmark.BenchmarkService/SlowUnary',
         Wire::pack(Protobuf::encode($SlowReq)),
         extraHeaders: [['grpc-timeout', '120m']],
      );

      // 2b. ServerStream AFTER Stream::open() (emits 2 msgs, then sleeps 1500ms, timeout 150m)
      $SSReq = new EchoRequest;
      $SSReq->text = 'ss';
      $SSReq->count = 4;
      $SSReq->delay = 1500;
      $rSSTo = Harness::call(
         $T1,
         3,
         '/benchmark.BenchmarkService/StreamReplies',
         Wire::pack(Protobuf::encode($SSReq)),
         extraHeaders: [['grpc-timeout', '150m']],
      );
      $ssReceived = 0;
      $ssBuf = $rSSTo['data'];
      $ssOff = 0;
      while (($p = Wire::extract($ssBuf, Wire::DEFAULT_MAX_SIZE, null, $ssOff)) !== null) {
         Protobuf::decode($p, EchoReply::class);
         $ssReceived++;
      }

      // 2c. ClientStream stalled mid-upload (timeout 150m) -> Trailers-Only DEADLINE_EXCEEDED (4)
      $CSChunk = new ChunkRequest;
      $CSChunk->data = 'one';
      $CSChunk->seq = 1;
      $T1->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/benchmark.BenchmarkService/SumStream'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
            ['grpc-timeout', '150m'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 5, Wire::pack(Protobuf::encode($CSChunk)))
      );
      $rCSTo = Harness::collect($T1, 5);

      // 2d. BidiStream AFTER Stream::open() (1 ping-pong turn, then stalls, timeout 150m)
      $BidiReq = new EchoRequest;
      $BidiReq->text = 'once';
      $T1->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/benchmark.BenchmarkService/Chat'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
            ['grpc-timeout', '150m'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, 7, Wire::pack(Protobuf::encode($BidiReq)))
      );
      $rBidiTo = Harness::collect($T1, 7);
      $T1->close();

      $bidiReply = $rBidiTo['data'] !== ''
         ? Protobuf::decode(Wire::unpack($rBidiTo['data']), EchoReply::class)->text
         : '';

      // Assert zero leaked streams, Fiber bindings, monotonic timers, or inbound shares right after timed-out calls (`R1-T2`)
      $afterTimeout = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['streams'] ?? -1) === 0
            && ($m['bindings'] ?? -1) === 0
            && ($m['timers_mono'] ?? -1) === 0
            && ($m['inbound'] ?? -1) === 0,
      );

      yield new Assertion(
         description: 'Live grpc-timeout expires with DEADLINE_EXCEEDED (4) across all 4 call types and leaves 0 leaked streams/bindings/monotonic timers/inbound shares'
      )
         ->expect([
            $rUnaryTo['headerFrames'],
            $rUnaryTo['headers']['grpc-status'] ?? '',
            $ssReceived,
            $rSSTo['trailers']['grpc-status'] ?? '',
            $rCSTo['headerFrames'],
            $rCSTo['headers']['grpc-status'] ?? '',
            $bidiReply,
            $rBidiTo['trailers']['grpc-status'] ?? '',
            $afterTimeout['streams'] ?? -1,
            $afterTimeout['bindings'] ?? -1,
            $afterTimeout['timers_mono'] ?? -1,
            $afterTimeout['inbound'] ?? -1,
         ])
         ->to->be([
            1,
            '4',
            2,
            '4',
            1,
            '4',
            'pong:once',
            '4',
            0,
            0,
            0,
            0,
         ])
         ->assert();

      // # 3. `Response::$deferredTimeout` decoupling (`R1-09`): short deferredTimeout (0.2s) MUST NOT preempt
      //      longer `grpc-timeout: 3S` on SlowUnary (450ms) or slow ClientStream (450ms)
      Harness::configure(['deferredTimeout' => 0.2]);
      try {
         $DecClient = Harness::connect(Harness::PORT_AUTO, false);
         $MedSlow = new EchoRequest;
         $MedSlow->text = 'decoupled';
         $MedSlow->delay = 450;
         $rDecUnary = Harness::call(
            $DecClient,
            1,
            '/benchmark.BenchmarkService/SlowUnary',
            Wire::pack(Protobuf::encode($MedSlow)),
            extraHeaders: [['grpc-timeout', '3S']],
         );

         $SleepChunk = new ChunkRequest;
         $SleepChunk->data = 'sleep-450';
         $SleepChunk->seq = 1;
         $rDecCS = Harness::call(
            $DecClient,
            3,
            '/benchmark.BenchmarkService/SumStream',
            Wire::pack(Protobuf::encode($SleepChunk)),
            extraHeaders: [['grpc-timeout', '3S']],
         );
         $DecClient->close();
      }
      finally {
         Harness::configure(['reset' => true]);
      }

      $DecUnaryReply = $rDecUnary['data'] !== ''
         ? Protobuf::decode(Wire::unpack($rDecUnary['data']), EchoReply::class)->text
         : '';
      $DecCSReply = $rDecCS['data'] !== ''
         ? Protobuf::decode(Wire::unpack($rDecCS['data']), ChunkSummary::class)->count
         : -1;

      yield new Assertion(
         description: 'Response::$deferredTimeout never preempts grpc-timeout or kills active slow Unary / ClientStream calls'
      )
         ->expect([
            $DecUnaryReply,
            $rDecUnary['trailers']['grpc-status'] ?? '',
            $DecCSReply,
            $rDecCS['trailers']['grpc-status'] ?? '',
         ])
         ->to->be([
            'slept:450',
            '0',
            1,
            '0',
         ])
         ->assert();

      // # 4. Handler Status errors: pre-send Trailers-Only (merged trailers) & post-send trailing HEADERS
      $ErrClient = Harness::connect(Harness::PORT_AUTO, false);
      $PreReq = new EchoRequest;
      $PreReq->text = 'deny';
      $rPre = Harness::call($ErrClient, 1, '/benchmark.BenchmarkService/FailUnary', Wire::pack(Protobuf::encode($PreReq)));

      $PostReq = new EchoRequest;
      $PostReq->text = 'fail-after-2';
      $PostReq->count = 5;
      $rPost = Harness::call($ErrClient, 3, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($PostReq)));
      $ErrClient->close();

      $postMsgs = 0;
      $postBuf = $rPost['data'];
      $postOff = 0;
      while (($p = Wire::extract($postBuf, Wire::DEFAULT_MAX_SIZE, null, $postOff)) !== null) {
         Protobuf::decode($p, EchoReply::class);
         $postMsgs++;
      }

      yield new Assertion(
         description: 'Pre-send handler Status emits merged Trailers-Only (PERMISSION_DENIED) and post-send handler Status emits trailing HEADERS (ABORTED)'
      )
         ->expect([
            $rPre['headerFrames'],
            $rPre['dataFrames'],
            $rPre['headers']['grpc-status'] ?? '',
            Status::decode((string) ($rPre['headers']['grpc-message'] ?? '')),
            $rPre['headers']['x-err-head'] ?? '',
            $rPre['headers']['x-ctx'] ?? '',
            $rPre['headers']['x-why'] ?? '',
            $postMsgs,
            $rPost['trailers']['grpc-status'] ?? '',
            Status::decode((string) ($rPost['trailers']['grpc-message'] ?? '')),
         ])
         ->to->be([
            1,
            0,
            '7',
            'access denied',
            'seen',
            'kept',
            'acl',
            2,
            '10',
            'mid-stream fail',
         ])
         ->assert();

      // # 5. 60S completing call + 60S RST_STREAM on ParkCancel & Health/Watch: poll `/test/metrics`
      //      BEFORE closing TCP (on the SAME open connection!) proving 0 leaked streams, subscribers,
      //      Fiber bindings, inbound shares, and after close 0 monotonic timers (`R1-T2`, `R1-T7`)
      $cancelBefore = Harness::measure()['cancelStats'] ?? ['started' => 0, 'finally' => 0, 'cancelled' => 0];
      $LeakClient = Harness::connect(Harness::PORT_AUTO, false);

      // 5a. 60S completing call leaves 0 monotonic timers once finished
      $r60Ok = Harness::call(
         $LeakClient,
         1,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-timeout', '60S']],
      );
      $after60Ok = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['streams'] ?? -1) === 0
            && ($m['bindings'] ?? -1) === 0
            && ($m['timers_mono'] ?? -1) === 0,
      );

      // 5b. 60S ParkCancel -> wait for 'parked' -> RST_STREAM(CANCEL) -> poll metrics BEFORE closing TCP!
      $LeakClient->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/benchmark.BenchmarkService/ParkCancel'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/grpc'],
         ['grpc-timeout', '60S'],
      ])));
      $parkedMsg = '';
      $pDeadline = microtime(true) + 3.0;
      while ($parkedMsg === '' && microtime(true) < $pDeadline) {
         $fr = $LeakClient->frame($pDeadline - microtime(true));
         if ($fr !== null && $fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_DATA) {
            $parkedMsg = Protobuf::decode(Wire::unpack($fr['payload']), EchoReply::class)->text;
         }
      }
      $LeakClient->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));

      // 5c. 60S Health/Watch on same open conn -> wait for initial status -> RST_STREAM(CANCEL) -> poll BEFORE close!
      $Watch60Req = new CheckRequest;
      $Watch60Req->service = 'app.LeakCheck';
      $LeakClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/grpc.health.v1.Health/Watch'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
            ['grpc-timeout', '60S'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, Wire::pack(Protobuf::encode($Watch60Req)))
      );
      $watch60Got = false;
      $w60Deadline = microtime(true) + 3.0;
      while ($watch60Got === false && microtime(true) < $w60Deadline) {
         $fr = $LeakClient->frame($w60Deadline - microtime(true));
         if ($fr !== null && $fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_DATA) {
            $watch60Got = true;
         }
      }
      $LeakClient->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value)));

      // Poll `/test/metrics` OVER THE SAME OPEN CONNECTION (proving cleanup does not depend on TCP close!)
      $nextMetricStream = 7;
      $beforeClose = Harness::poll(
         static function () use ($LeakClient, &$nextMetricStream): array {
            $sid = $nextMetricStream;
            $nextMetricStream += 2;

            return Harness::measure($LeakClient, $sid);
         },
         static fn (array $m): bool => ($m['streams'] ?? -1) === 0
            && ($m['subscribers'] ?? -1) === 0
            && ($m['bindings'] ?? -1) === 0
            && ($m['inbound'] ?? -1) === 0
            && (($m['cancelStats']['finally'] ?? 0) - ($cancelBefore['finally'] ?? 0)) >= 1,
      );

      // Run a healthy sibling RPC on the same open connection after both RST_STREAMs
      $siblingSid = $nextMetricStream;
      $rSibling = Harness::call($LeakClient, $siblingSid, '/benchmark.BenchmarkService/GetSum', $sumFrame);
      $LeakClient->close();

      // After TCP close, assert monotonic timers are 0 too (`R1-T2`)
      $afterClose = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['timers_mono'] ?? -1) === 0 && ($m['bindings'] ?? -1) === 0,
      );

      yield new Assertion(
         description: '60S completing call & 60S RST_STREAM on ParkCancel/Watch clean up streams, subscribers, Fiber bindings, inbound shares BEFORE TCP close and leave 0 monotonic timers after close'
      )
         ->expect([
            $r60Ok['trailers']['grpc-status'] ?? '',
            $after60Ok['timers_mono'] ?? -1,
            $parkedMsg,
            $watch60Got,
            ($beforeClose['cancelStats']['started'] ?? 0) - ($cancelBefore['started'] ?? 0),
            ($beforeClose['cancelStats']['finally'] ?? 0) - ($cancelBefore['finally'] ?? 0),
            ($beforeClose['cancelStats']['cancelled'] ?? 0) - ($cancelBefore['cancelled'] ?? 0),
            $beforeClose['streams'] ?? -1,
            $beforeClose['subscribers'] ?? -1,
            $beforeClose['bindings'] ?? -1,
            $beforeClose['inbound'] ?? -1,
            Protobuf::decode(Wire::unpack($rSibling['data']), SumReply::class)->result,
            $afterClose['timers_mono'] ?? -1,
            $afterClose['bindings'] ?? -1,
         ])
         ->to->be([
            '0',
            0,
            'parked',
            true,
            1,
            1,
            1,
            0,
            0,
            0,
            0,
            3,
            0,
            0,
         ])
         ->assert();

      // # 6. Live grpc.health.v1.Health Check + live push Watch + bounded-poll cleanup + Watch overflow fast-fail (`R1-07`, `R1-T7`)
      $HC = Harness::connect(Harness::PORT_AUTO, false);

      $ReqOverall = new CheckRequest;
      $ReqOverall->service = '';
      $rOverall = Harness::call($HC, 1, '/grpc.health.v1.Health/Check', Wire::pack(Protobuf::encode($ReqOverall)));

      $ReqNotReady = new CheckRequest;
      $ReqNotReady->service = 'app.NotReady';
      $rNotReady = Harness::call($HC, 3, '/grpc.health.v1.Health/Check', Wire::pack(Protobuf::encode($ReqNotReady)));

      $ReqMissing = new CheckRequest;
      $ReqMissing->service = 'app.Unknown';
      $rMissing = Harness::call($HC, 5, '/grpc.health.v1.Health/Check', Wire::pack(Protobuf::encode($ReqMissing)));

      // Live Watch on initially unknown 'app.Dynamic'
      $ReqWatch = new CheckRequest;
      $ReqWatch->service = 'app.Dynamic';
      $HC->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/grpc.health.v1.Health/Watch'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 7, Wire::pack(Protobuf::encode($ReqWatch)))
      );

      $watchStatuses = [];
      $watchBuf = '';
      $watchOff = 0;
      $readNextWatch = static function () use ($HC, &$watchStatuses, &$watchBuf, &$watchOff): bool {
         $target = count($watchStatuses) + 1;
         $dl = microtime(true) + 3.0;
         while (count($watchStatuses) < $target && microtime(true) < $dl) {
            $fr = $HC->frame($dl - microtime(true));
            if ($fr === null) {
               break;
            }
            if ($fr['stream'] === 7 && $fr['type'] === HTTP2::FRAME_DATA) {
               $watchBuf .= $fr['payload'];
               while (($p = Wire::extract($watchBuf, Wire::DEFAULT_MAX_SIZE, null, $watchOff)) !== null) {
                  $watchStatuses[] = Protobuf::decode($p, CheckResponse::class)->status;
               }
            }
         }

         return count($watchStatuses) >= $target;
      };

      $readNextWatch();
      Harness::fetch('/test/health', 'POST', (string) json_encode(['action' => 'set', 'service' => 'app.Dynamic', 'status' => Statuses::Serving->value]));
      $readNextWatch();
      Harness::fetch('/test/health', 'POST', (string) json_encode(['action' => 'set', 'service' => 'app.Dynamic', 'status' => Statuses::NotServing->value]));
      $readNextWatch();
      Harness::fetch('/test/health', 'POST', (string) json_encode(['action' => 'clear', 'service' => 'app.Dynamic']));
      $readNextWatch();

      $whileMetrics = Harness::measure();
      $HC->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 7, pack('N', Errors::Cancel->value)));

      $rWatchTo = Harness::call(
         $HC,
         9,
         '/grpc.health.v1.Health/Watch',
         Wire::pack(Protobuf::encode($ReqWatch)),
         extraHeaders: [['grpc-timeout', '150m']],
      );
      $HC->close();

      // Watch overflow fast-fail (`R1-07`): trigger 1,030 rapid transitions in one event-loop turn while Watch is parked!
      $OvClient = Harness::connect(Harness::PORT_AUTO, false);
      $ReqOv = new CheckRequest;
      $ReqOv->service = 'app.Overflow';
      $OvClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/grpc.health.v1.Health/Watch'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, Wire::pack(Protobuf::encode($ReqOv)))
      );
      // Read initial ServiceUnknown so we know the Watch Fiber is parked
      $ovInit = false;
      $ovInitDl = microtime(true) + 3.0;
      while ($ovInit === false && microtime(true) < $ovInitDl) {
         $fr = $OvClient->frame($ovInitDl - microtime(true));
         if ($fr !== null && $fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
            $ovInit = true;
         }
      }
      // Flood 1,030 health transitions in one synchronous POST handler -> triggers overflow fast-fail!
      Harness::fetch('/test/health', 'POST', (string) json_encode(['action' => 'flood', 'service' => 'app.Overflow', 'count' => 1_030]));
      $rOv = Harness::collect($OvClient, 1, 3.0);
      $OvClient->close();

      $ovDeliveredAfterInit = 0;
      $ovBuf = $rOv['data'];
      $ovOff = 0;
      while (($p = Wire::extract($ovBuf, Wire::DEFAULT_MAX_SIZE, null, $ovOff)) !== null) {
         Protobuf::decode($p, CheckResponse::class);
         $ovDeliveredAfterInit++;
      }

      $endMetrics = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['subscribers'] ?? -1) === 0
            && ($m['streams'] ?? -1) === 0
            && ($m['bindings'] ?? -1) === 0
            && ($m['timers_mono'] ?? -1) === 0,
      );

      $watchToStatus = $rWatchTo['data'] !== ''
         ? Protobuf::decode(Wire::unpack($rWatchTo['data']), CheckResponse::class)->status
         : null;

      yield new Assertion(
         description: 'grpc.health.v1.Health Check, live push Watch, Watch overflow fast-fail (0 stale drain, RESOURCE_EXHAUSTED) & full resource cleanup all hold'
      )
         ->expect([
            Protobuf::decode(Wire::unpack($rOverall['data']), CheckResponse::class)->status,
            Protobuf::decode(Wire::unpack($rNotReady['data']), CheckResponse::class)->status,
            $rMissing['headerFrames'],
            $rMissing['headers']['grpc-status'] ?? '',
            $watchStatuses,
            $whileMetrics['subscribers'] ?? -1,
            $watchToStatus,
            $rWatchTo['trailers']['grpc-status'] ?? '',
            $ovInit,
            $ovDeliveredAfterInit,
            $rOv['headers']['grpc-status'] ?? '',
            $endMetrics['subscribers'] ?? -1,
            $endMetrics['streams'] ?? -1,
            $endMetrics['bindings'] ?? -1,
            $endMetrics['timers_mono'] ?? -1,
         ])
         ->to->be([
            Statuses::Serving,
            Statuses::NotServing,
            1,
            '5',
            [Statuses::ServiceUnknown, Statuses::Serving, Statuses::NotServing, Statuses::ServiceUnknown],
            1,
            Statuses::ServiceUnknown,
            '4',
            true,
            0,
            '8',
            0,
            0,
            0,
            0,
         ])
         ->assert();
   })
);
