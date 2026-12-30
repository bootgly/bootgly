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
use function base64_encode;
use function count;
use function fclose;
use function fread;
use function function_exists;
use function fwrite;
use function is_array;
use function iterator_to_array;
use function microtime;
use function ord;
use function pack;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use Generator;
use InvalidArgumentException;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Health\CheckResponse;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer;


return new Test(
   description: 'Router\\GRPC full Must-Hold matrix across h2c/TLS/dedicated HTTP2, streamed unary, protocol refusals, multi-value metadata, gzip, REST coexistence & atomic registration',
   test: new Assertions(Case: function (): Generator {
      $SumReq = new SumRequest;
      $SumReq->a = 17;
      $SumReq->b = 25;
      $sumFrame = Wire::pack(Protobuf::encode($SumReq));

      // # 1. Full Must-Hold matrix over ALL 3 listeners (`PORT_AUTO` h2c, `PORT_TLS` ALPN h2, `PORT_H2_ONLY` Protocols::HTTP2) (`R1-T1`)
      $listeners = [
         'auto' => [Harness::PORT_AUTO, false, 'http'],
         'tls' => [Harness::PORT_TLS, true, 'https'],
         'h2only' => [Harness::PORT_H2_ONLY, false, 'http'],
      ];
      $matrixResults = [];
      $zlibReady = function_exists('gzencode') && function_exists('inflate_init');

      foreach ($listeners as $label => [$port, $TLS, $scheme]) {
         $authority = "localhost:{$port}";
         $Client = Harness::connect($port, $TLS);

         // 1a. Buffered Unary (D6 fast path)
         $rUnary = Harness::call($Client, 1, '/benchmark.BenchmarkService/GetSum', $sumFrame, scheme: $scheme, authority: $authority);
         $UnaryReply = Protobuf::decode(Wire::unpack($rUnary['data']), SumReply::class);

         // 1b. ServerStream (2 messages)
         $SSReq = new EchoRequest;
         $SSReq->text = $label;
         $SSReq->count = 2;
         $rSS = Harness::call($Client, 3, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($SSReq)), scheme: $scheme, authority: $authority);
         $ssCount = 0;
         $ssBuf = $rSS['data'];
         $ssOff = 0;
         while (($p = Wire::extract($ssBuf, Wire::DEFAULT_MAX_SIZE, null, $ssOff)) !== null) {
            Protobuf::decode($p, EchoReply::class);
            $ssCount++;
         }

         // 1c. ClientStream (2 chunks)
         $C1 = new ChunkRequest;
         $C1->data = 'aa';
         $C2 = new ChunkRequest;
         $C2->data = 'bbb';
         $rCS = Harness::call(
            $Client,
            5,
            '/benchmark.BenchmarkService/SumStream',
            Wire::pack(Protobuf::encode($C1)) . Wire::pack(Protobuf::encode($C2)),
            scheme: $scheme,
            authority: $authority,
         );
         $CSSummary = Protobuf::decode(Wire::unpack($rCS['data']), ChunkSummary::class);

         // 1d. BidiStream (1 ping-pong turn)
         $BidiReq = new EchoRequest;
         $BidiReq->text = "bidi-{$label}";
         $rBidi = Harness::call($Client, 7, '/benchmark.BenchmarkService/Chat', Wire::pack(Protobuf::encode($BidiReq)), scheme: $scheme, authority: $authority);
         $BidiReply = Protobuf::decode(Wire::unpack($rBidi['data']), EchoReply::class);

         // 1e. Health::Check + Health::Watch (initial Serving + RST_STREAM cancel)
         $HCReq = new CheckRequest;
         $HCReq->service = '';
         $rHC = Harness::call($Client, 9, '/grpc.health.v1.Health/Check', Wire::pack(Protobuf::encode($HCReq)), scheme: $scheme, authority: $authority);
         $HCReply = Protobuf::decode(Wire::unpack($rHC['data']), CheckResponse::class);

         $Client->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 11, HPACK::encode([
               [':method', 'POST'],
               [':scheme', $scheme],
               [':path', '/grpc.health.v1.Health/Watch'],
               [':authority', $authority],
               ['content-type', 'application/grpc'],
            ]))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 11, Wire::pack(Protobuf::encode($HCReq)))
         );
         $watchStatus = null;
         $wdl = microtime(true) + 3.0;
         while ($watchStatus === null && microtime(true) < $wdl) {
            $fr = $Client->frame($wdl - microtime(true));
            if ($fr !== null && $fr['stream'] === 11 && $fr['type'] === HTTP2::FRAME_DATA) {
               $watchStatus = Protobuf::decode(Wire::unpack($fr['payload']), CheckResponse::class)->status;
            }
         }
         $Client->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 11, pack('N', Errors::Cancel->value)));

         // 1f. UNIMPLEMENTED Trailers-Only + Server Status error + Post-open Deadline
         $rUnimpl = Harness::call($Client, 13, '/unknown.Service/Missing', $sumFrame, scheme: $scheme, authority: $authority);
         $PreReq = new EchoRequest;
         $PreReq->text = 'deny';
         $rStatus = Harness::call($Client, 15, '/benchmark.BenchmarkService/FailUnary', Wire::pack(Protobuf::encode($PreReq)), scheme: $scheme, authority: $authority);
         $ToReq = new EchoRequest;
         $ToReq->text = 'to';
         $ToReq->count = 3;
         $ToReq->delay = 1200;
         $rDeadline = Harness::call(
            $Client,
            17,
            '/benchmark.BenchmarkService/StreamReplies',
            Wire::pack(Protobuf::encode($ToReq)),
            extraHeaders: [['grpc-timeout', '120m']],
            scheme: $scheme,
            authority: $authority,
         );

         // 1g. Multi-value ASCII & -bin initial/trailing metadata + bidirectional gzip
         $MetaReq = new EchoRequest;
         $MetaReq->text = $zlibReady ? 'compress-me' : 'plain';
         $MetaReq->count = 7;
         $metaPayload = Protobuf::encode($MetaReq);
         $metaFrame = $zlibReady
            ? Wire::pack($metaPayload, compressed: true, encoding: Wire::ENCODING_GZIP)
            : Wire::pack($metaPayload);
         $extra = [
            ['x-trace-id', $label],
            ['x-token-bin', rtrim(base64_encode("\xDE\xAD\xBE\xEF"), '=')],
            ['123', 'num-ok'],
         ];
         if ($zlibReady) {
            $extra[] = ['grpc-encoding', 'gzip'];
            $extra[] = ['grpc-accept-encoding', 'identity,gzip'];
         }
         $rMeta = Harness::call(
            $Client,
            19,
            '/benchmark.BenchmarkService/EchoMeta',
            $metaFrame,
            extraHeaders: $extra,
            scheme: $scheme,
            authority: $authority,
         );
         $metaReplyBin = $rMeta['headers']['x-reply-bin'] ?? [];
         $metaDecodedBins = [];
         if (is_array($metaReplyBin)) {
            foreach ($metaReplyBin as $item) {
               $metaDecodedBins[] = base64_decode($item, true);
            }
         }
         $metaGzipOk = $zlibReady
            ? (($rMeta['headers']['grpc-encoding'] ?? '') === 'gzip' && ord($rMeta['data'][0] ?? "\xFF") === 1)
            : true;

         $Client->close();

         $matrixResults[$label] = [
            $UnaryReply->result === 42 && ($rUnary['trailers']['grpc-status'] ?? '') === '0' && isSet($rUnary['headers']['content-length']) === false,
            $ssCount === 2 && ($rSS['trailers']['grpc-status'] ?? '') === '0',
            $CSSummary->count === 2 && $CSSummary->bytes === 5 && ($rCS['trailers']['grpc-status'] ?? '') === '0',
            $BidiReply->text === "pong:bidi-{$label}" && ($rBidi['trailers']['grpc-status'] ?? '') === '0',
            $HCReply->status === Statuses::Serving && $watchStatus === Statuses::Serving,
            $rUnimpl['headerFrames'] === 1 && ($rUnimpl['headers']['grpc-status'] ?? '') === '12',
            $rStatus['headerFrames'] === 1 && ($rStatus['headers']['grpc-status'] ?? '') === '7',
            ($rDeadline['trailers']['grpc-status'] ?? '') === '4',
            ($rMeta['headers']['x-multi-hdr'] ?? []) === ['foo', '', 'bar']
               && $metaDecodedBins === ['', "\x01\x02\xFE\xFF"]
               && ($rMeta['headers']['123'] ?? '') === 'hdr-num-ok'
               && ($rMeta['trailers']['123'] ?? '') === 'tr-num-ok'
               && ($rMeta['trailers']['x-multi-tr'] ?? []) === ['one', 'two']
               && $metaGzipOk,
         ];
      }

      $allTrue = [true, true, true, true, true, true, true, true, true];

      yield new Assertion(
         description: 'Full Must-Hold matrix (all 4 call types, Health Check/Watch, UNIMPLEMENTED, Status, post-open deadline, RST_STREAM, multi-value ASCII/-bin/numeric metadata & gzip) passes on h2c, TLS h2 & dedicated Protocols::HTTP2'
      )
         ->expect($matrixResults)
         ->to->be([
            'auto' => $allTrue,
            'tls' => $allTrue,
            'h2only' => $allTrue,
         ])
         ->assert();

      // # 2. Streamed-mount unary (`stream: true`): 1-msg, 2-param contextful, 0-msg -> INTERNAL, 2-msg -> INTERNAL
      $StreamClient = Harness::connect(Harness::PORT_AUTO, false);
      $rStreamOk = Harness::call($StreamClient, 1, '/streamed.UnaryService/GetSum', $sumFrame);
      $rStreamEmpty = Harness::call($StreamClient, 3, '/streamed.UnaryService/GetSum', '');
      $rStreamMulti = Harness::call($StreamClient, 5, '/streamed.UnaryService/GetSum', "{$sumFrame}{$sumFrame}");
      $SEcho = new EchoRequest;
      $SEcho->text = 'two-param';
      $SEcho->count = 11;
      $rStreamCtx = Harness::call(
         $StreamClient,
         7,
         '/streamed.UnaryService/EchoMeta',
         Wire::pack(Protobuf::encode($SEcho)),
         extraHeaders: [['x-trace-id', 'su-9']],
      );
      $StreamClient->close();

      $ReplyStream = Protobuf::decode(Wire::unpack($rStreamOk['data']), SumReply::class);
      $ReplyStreamCtx = Protobuf::decode(Wire::unpack($rStreamCtx['data']), EchoReply::class);

      yield new Assertion(
         description: 'Streamed-mount unary executes 1-param & 2-param calls and rejects 0-message and 2-message requests with Trailers-Only INTERNAL'
      )
         ->expect([
            $ReplyStream->result,
            $rStreamOk['trailers']['grpc-status'] ?? '',
            $ReplyStreamCtx->text,
            $rStreamCtx['headers']['x-streamed-unary'] ?? '',
            $rStreamCtx['trailers']['x-streamed-tr'] ?? '',
            $rStreamEmpty['headerFrames'],
            $rStreamEmpty['dataFrames'],
            $rStreamEmpty['headers']['grpc-status'] ?? '',
            $rStreamMulti['headerFrames'],
            $rStreamMulti['dataFrames'],
            $rStreamMulti['headers']['grpc-status'] ?? '',
         ])
         ->to->be([
            42,
            '0',
            'streamed:two-param:su-9',
            'seen-su-9',
            'yes',
            1,
            0,
            '13',
            1,
            0,
            '13',
         ])
         ->assert();

      // # 3. Protocol refusals: 415, 405, 426 HTTP/1.1, +proto; charset accepted, identity encoding,
      //      duplicate grpc-encoding/grpc-timeout -> INVALID_ARGUMENT, reflected message truncation (`R1-03`)
      $ProtoClient = Harness::connect(Harness::PORT_AUTO, false);
      $r415 = Harness::call($ProtoClient, 1, '/benchmark.BenchmarkService/GetSum', $sumFrame, contentType: 'application/json');
      $r405 = Harness::call($ProtoClient, 3, '/methodcheck.Service/Call', '', method: 'GET');
      $rSubType = Harness::call(
         $ProtoClient,
         5,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         contentType: 'application/grpc+proto; charset=utf-8',
      );
      $rIdentity = Harness::call(
         $ProtoClient,
         7,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-encoding', 'identity']],
      );
      $rDupEnc = Harness::call(
         $ProtoClient,
         9,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-encoding', 'identity'], ['grpc-encoding', 'gzip']],
      );
      $rDupTo = Harness::call(
         $ProtoClient,
         11,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-timeout', '1S'], ['grpc-timeout', '2S']],
      );
      $longEncoding = str_repeat('E', 200);
      $rLongEnc = Harness::call(
         $ProtoClient,
         13,
         '/benchmark.BenchmarkService/GetSum',
         $sumFrame,
         extraHeaders: [['grpc-encoding', $longEncoding]],
      );
      $LongHealthReq = new CheckRequest;
      $LongHealthReq->service = str_repeat('S', 300);
      $rLongHealth = Harness::call(
         $ProtoClient,
         15,
         '/grpc.health.v1.Health/Check',
         Wire::pack(Protobuf::encode($LongHealthReq)),
      );
      $ProtoClient->close();

      // HTTP/1.1 request to gRPC endpoint -> 426 Upgrade Required
      $portAuto = Harness::PORT_AUTO;
      $h1Socket = stream_socket_client("tcp://127.0.0.1:{$portAuto}", $errno, $errstr, 3);
      $h1Response = '';
      if ($h1Socket !== false) {
         stream_set_timeout($h1Socket, 2);
         fwrite(
            $h1Socket,
            "POST /benchmark.BenchmarkService/GetSum HTTP/1.1\r\n"
            . "Host: localhost:{$portAuto}\r\n"
            . "Content-Type: application/grpc\r\n"
            . "Content-Length: 0\r\n"
            . "Connection: close\r\n\r\n"
         );
         while (($chunk = fread($h1Socket, 4096)) !== false && $chunk !== '') {
            $h1Response .= $chunk;
         }
         fclose($h1Socket);
      }

      $longEncMsg = Status::decode((string) ($rLongEnc['headers']['grpc-message'] ?? ''));
      $longHealthMsg = Status::decode((string) ($rLongHealth['headers']['grpc-message'] ?? ''));

      yield new Assertion(
         description: 'Protocol checks enforce 415/405/426, identity & +proto acceptance, duplicate header rejection, and bounded reflected grpc-message truncation'
      )
         ->expect([
            $r415['headers'][':status'] ?? '',
            $r405['headers'][':status'] ?? '',
            $r405['headers']['allow'] ?? '',
            str_contains($h1Response, 'HTTP/1.1 426') && str_contains($h1Response, 'Upgrade: h2c'),
            Protobuf::decode(Wire::unpack($rSubType['data']), SumReply::class)->result,
            Protobuf::decode(Wire::unpack($rIdentity['data']), SumReply::class)->result,
            $rDupEnc['headerFrames'] === 1 && ($rDupEnc['headers']['grpc-status'] ?? '') === '3',
            $rDupTo['headerFrames'] === 1 && ($rDupTo['headers']['grpc-status'] ?? '') === '3',
            ($rLongEnc['headers']['grpc-status'] ?? '') === '12'
               && ($rLongEnc['headers']['grpc-accept-encoding'] ?? '') === (function_exists('inflate_init') ? 'identity,gzip' : 'identity')
               && strlen($longEncMsg) <= 105
               && str_ends_with($longEncMsg, "...'."),
            ($rLongHealth['headers']['grpc-status'] ?? '') === '5'
               && strlen($longHealthMsg) <= 165
               && str_contains($longHealthMsg, "...' is not registered."),
         ])
         ->to->be([
            '415',
            '405',
            'POST',
            true,
            42,
            42,
            true,
            true,
            true,
            true,
         ])
         ->assert();

      // # 4. Malformed -bin rejection, forbidden HTTP trailer fallback, unexpected exception sanitization, wrong reply & REST coexistence
      $MetaReq = new EchoRequest;
      $MetaReq->text = 'hello-meta';
      $MetaReq->count = 7;
      $metaFrame = Wire::pack(Protobuf::encode($MetaReq));

      $MiscClient = Harness::connect(Harness::PORT_AUTO, false);
      $rMeta = Harness::call(
         $MiscClient,
         1,
         '/benchmark.BenchmarkService/EchoMeta',
         $metaFrame,
         extraHeaders: [
            ['authorization', 'Bearer top-secret-jwt-999'],
            ['authorization-bin', rtrim(base64_encode('TOP_SECRET_AUTH_BIN'), '=')],
            ['x-trace-id', 'tr-42'],
            ['x-token-bin', rtrim(base64_encode("\xDE\xAD\xBE\xEF"), '=')],
            ['user-agent', 'grpc-test/1.0'],
            ['grpc-accept-encoding', 'identity'],
         ],
      );
      $rBadBin = Harness::call(
         $MiscClient,
         3,
         '/benchmark.BenchmarkService/EchoMeta',
         $metaFrame,
         extraHeaders: [['x-token-bin', '!!!not-base64!!!']],
      );
      $BadTrReq = new EchoRequest;
      $BadTrReq->text = 'bad-trailer';
      $rBadTrailer = Harness::call($MiscClient, 5, '/benchmark.BenchmarkService/EchoMeta', Wire::pack(Protobuf::encode($BadTrReq)));

      $UnexpReq = new EchoRequest;
      $UnexpReq->text = 'unexpected';
      $rUnexp = Harness::call($MiscClient, 7, '/benchmark.BenchmarkService/FailUnary', Wire::pack(Protobuf::encode($UnexpReq)));
      $rWrong = Harness::call($MiscClient, 9, '/benchmark.BenchmarkService/WrongReply', $sumFrame);

      // Gzip behavior when ext-zlib is present OR absent (`R1-T7`: no stubbed assertions)
      if ($zlibReady) {
         $CompReq = new EchoRequest;
         $CompReq->text = 'compress-me';
         $CompReq->count = 99;
         $rGzip = Harness::call(
            $MiscClient,
            11,
            '/benchmark.BenchmarkService/EchoMeta',
            Wire::pack(Protobuf::encode($CompReq), compressed: true, encoding: Wire::ENCODING_GZIP),
            extraHeaders: [['grpc-encoding', 'gzip'], ['grpc-accept-encoding', 'identity,gzip']],
         );
         $gzipVerified = ($rGzip['headers']['grpc-encoding'] ?? '') === 'gzip'
            && ord($rGzip['data'][0] ?? "\xFF") === 1
            && Protobuf::decode(Wire::unpack($rGzip['data'], Wire::DEFAULT_MAX_SIZE, Wire::ENCODING_GZIP), EchoReply::class)->index === 99
            && ($rGzip['trailers']['grpc-status'] ?? '') === '0';
      }
      else {
         $rNoZlib = Harness::call(
            $MiscClient,
            11,
            '/benchmark.BenchmarkService/GetSum',
            $sumFrame,
            extraHeaders: [['grpc-encoding', 'gzip']],
         );
         $gzipVerified = ($rNoZlib['headers']['grpc-status'] ?? '') === '12'
            && ($rNoZlib['headers']['grpc-accept-encoding'] ?? '') === 'identity';
      }
      $MiscClient->close();

      $MetaReply = Protobuf::decode(Wire::unpack($rMeta['data']), EchoReply::class);
      [$restH2CStatus, $restH2CBody] = Harness::fetch('/rest/ping', 'GET', '', Harness::PORT_AUTO, false);
      [$restTLSStatus, $restTLSBody] = Harness::fetch('/rest/ping', 'GET', '', Harness::PORT_TLS, true);

      yield new Assertion(
         description: 'Metadata redaction (incl. wire base64 *-bin), malformed -bin rejection, trailer sanitization, exception sanitization, gzip/no-zlib & REST coexistence all hold'
      )
         ->expect([
            $MetaReply->text,
            $rBadBin['headerFrames'] === 1 && ($rBadBin['headers']['grpc-status'] ?? '') === '3',
            ($rBadTrailer['trailers']['grpc-status'] ?? '') === '13',
            $rUnexp['headerFrames'] === 1
               && ($rUnexp['headers']['grpc-status'] ?? '') === '13'
               && str_contains((string) ($rUnexp['headers']['grpc-message'] ?? ''), 'TOP_SECRET') === false,
            $rWrong['headerFrames'] === 1 && ($rWrong['headers']['grpc-status'] ?? '') === '13',
            $gzipVerified,
            "{$restH2CStatus}:{$restH2CBody}",
            "{$restTLSStatus}:{$restTLSBody}",
         ])
         ->to->be([
            'hello-meta|auth=Bearer top-secret-jwt-999|bin=4|num=|excl=0|redact=1|rem=none',
            true,
            true,
            true,
            true,
            true,
            '200:pong:HTTP/2:http',
            '200:pong:HTTP/2:https',
         ])
         ->assert();

      // # 5. Constructor bounds, atomic multi-service register() (`R1-21`), and export() stream flags
      $Dummy = new Service('test.Bounds');
      $Dummy->bind('U', Calls::Unary, SumRequest::class, SumReply::class, static fn (SumRequest $R): SumReply => new SumReply);
      $Dummy->bind('C', Calls::ClientStream, SumRequest::class, SumReply::class, static fn (Reader $R): SumReply => new SumReply);

      $Handler = new GRPC([$Dummy]);
      $exportedWithFallback = iterator_to_array($Handler->export(true));
      $exportedNoFallback = iterator_to_array($Handler->export(false));

      // Atomic variadic register(): 1st service valid, 2nd service collides -> 1st must NOT be left registered!
      $Good = new Service('test.GoodAtomic');
      $Good->bind('Ping', Calls::Unary, SumRequest::class, SumReply::class, static fn (SumRequest $R): SumReply => new SumReply);
      $BadDup = new Service('test.Bounds'); // collides with existing service name
      $atomicRolledBack = false;
      try {
         $Handler->register($Good, $BadDup);
      }
      catch (InvalidArgumentException) {
         $atomicRolledBack = isSet($Handler->Services['test.GoodAtomic']) === false
            && isSet($Handler->Methods['/test.GoodAtomic/Ping']) === false;
      }

      // Intra-batch duplicate service name also rolls back atomically
      $BatchDup = new Service('test.GoodAtomic');
      $intraBatchRolledBack = false;
      try {
         $Handler->register($Good, $BatchDup);
      }
      catch (InvalidArgumentException) {
         $intraBatchRolledBack = isSet($Handler->Services['test.GoodAtomic']) === false
            && isSet($Handler->Methods['/test.GoodAtomic/Ping']) === false;
      }

      $boundsRejected = 0;
      foreach ([
         static fn () => new GRPC(maxReceiveSize: -1),
         static fn () => new GRPC(maxSendSize: -1),
         static fn () => new GRPC(watermark: 0),
         static fn () => new GRPC(wallTimeout: -1),
         static fn () => new GRPC(idleTimeout: -1),
         static fn () => $Handler->register($Dummy),
         static fn () => new Reader(new Request, new Context(new Request), SumRequest::class, -1),
         static fn () => new Writer(new Response, new Context(new Request), SumReply::class, -1),
         static fn () => new Writer(new Response, new Context(new Request), SumReply::class, 1024, 0),
      ] as $case) {
         try {
            $case();
         }
         catch (InvalidArgumentException) {
            $boundsRejected++;
         }
      }

      yield new Assertion(
         description: 'GRPC, Reader, Writer validate bounds, roll back colliding variadic register() atomically, and export() correct stream flags'
      )
         ->expect([
            $Handler->wallTimeout,
            $Handler->idleTimeout,
            count($exportedWithFallback),
            count($exportedNoFallback),
            $exportedNoFallback[0]['route'],
            $exportedNoFallback[0]['stream'],
            $exportedNoFallback[1]['route'],
            $exportedNoFallback[1]['stream'],
            $exportedWithFallback[2]['route'],
            $exportedWithFallback[2]['stream'],
            $atomicRolledBack,
            $intraBatchRolledBack,
            $boundsRejected,
         ])
         ->to->be([
            null,
            null,
            3,
            2,
            '/test.Bounds/U',
            false,
            '/test.Bounds/C',
            true,
            '/:service/:method',
            true,
            true,
            true,
            9,
         ])
         ->assert();
   })
);
