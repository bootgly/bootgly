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


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function base64_decode;
use function count;
use function escapeshellarg;
use function fclose;
use function fread;
use function function_exists;
use function gzencode;
use function is_array;
use function is_resource;
use function json_decode;
use function microtime;
use function ord;
use function pack;
use function shell_exec;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function usleep;
use Generator;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;
use SensitiveParameter;

use const Bootgly\WPI;
use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Compression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\ETag;


return new Test(
   description: 'Router\\GRPC security, correctness & performance regressions (R1-01..R1-20, R2-01..R2-09, R3-01..R3-04)',
   test: new Assertions(Case: function (): Generator {
      $SumReq = new SumRequest;
      $SumReq->a = 10;
      $SumReq->b = 32;
      $sumFrame = Wire::pack(Protobuf::encode($SumReq));

      // # 1. `R1-01` & `R1-14`: GRPC\Reader `Buffers(Shares::Inbound)` budget exhaustion + fail-closed terminal retry
      $savedWorkerCap = TCP_Server_CLI::$maxWorkerPendingBytes;
      $inboundBefore = Buffers::measure(Shares::Inbound);
      $budgetStatus = null;
      $retryStatus = null;
      $inboundAfterClose = -1;
      try {
         // Budget cap 128 B -> Inbound share cap is 64 B; 256 B frame exceeds Inbound share!
         TCP_Server_CLI::$maxWorkerPendingBytes = 128;
         $Req = new Request;
         $BigChunk = new ChunkRequest;
         $BigChunk->data = str_repeat('M', 256);
         $Req->Body->raw = Wire::pack(Protobuf::encode($BigChunk));
         $Reader = new Reader($Req, new Context($Req), ChunkRequest::class, 4096);

         try {
            $Reader->receive();
         }
         catch (Status $Status) {
            $budgetStatus = $Status->Code;
         }

         // `R1-14`: second receive() after terminal failure MUST re-throw same failure (never return null!)
         try {
            $Reader->receive();
         }
         catch (Status $Second) {
            $retryStatus = $Second->Code;
         }

         $Reader->close();
         $inboundAfterClose = Buffers::measure(Shares::Inbound);
      }
      finally {
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
      }

      // Also verify `Writer::send()` on unbound non-settled Response throws Status(Codes::Internal) (`R1-15`)
      $writerUnboundCode = null;
      try {
         $DirectWriter = new Writer(new Response, new Context(new Request), SumReply::class);
         $DirectWriter->send(new SumReply);
      }
      catch (Status $Status) {
         $writerUnboundCode = $Status->Code;
      }

      yield new Assertion(
         description: 'GRPC\\Reader enforces Shares::Inbound buffer budget (R1-01), re-throws terminal failures fail-closed (R1-14), and Writer::send() rejects unbound LogicException with INTERNAL (R1-15)'
      )
         ->expect([
            $budgetStatus,
            $retryStatus,
            $inboundAfterClose,
            $writerUnboundCode,
         ])
         ->to->be([
            Codes::ResourceExhausted,
            Codes::ResourceExhausted,
            $inboundBefore,
            Codes::Internal,
         ])
         ->assert();

      // # 2. `R1-02`: Default finite idle timeout kills silent ClientStream AND silent streamed Unary
      //      (even with wallTimeout: 0, idleTimeout: 0 on GRPC), while 1-byte trickles survive past idleTimeout!
      $IdleClient = Harness::connect(Harness::PORT_AUTO, false);

      // 2a. Silent ClientStream on `idleTimeout: 1` -> DEADLINE_EXCEEDED ('4')
      $IdleClient->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/idle.TimeoutService/Trickle'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/grpc'],
      ])));
      $rSilentCS = Harness::collect($IdleClient, 1, 4.0);

      // 2b. 1-byte trickle every 350ms for 1.4s (> 1s idleTimeout!) completes with OK because `idleQuantum = 1`
      $TrickleChunk = new ChunkRequest;
      $TrickleChunk->data = 'ab';
      $trickleWire = Wire::pack(Protobuf::encode($TrickleChunk));
      $IdleClient->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/idle.TimeoutService/Trickle'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/grpc'],
      ])));
      for ($pos = 0; $pos < 4; $pos++) {
         $IdleClient->send(Frame::pack(HTTP2::FRAME_DATA, 0, 3, $trickleWire[$pos]));
         usleep(350_000);
      }
      $IdleClient->send(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, substr($trickleWire, 4)));
      $rTrickle = Harness::collect($IdleClient, 3, 4.0);
      $TrickleSummary = $rTrickle['data'] !== ''
         ? Protobuf::decode(Wire::unpack($rTrickle['data']), ChunkSummary::class)
         : null;

      // 2c. Silent streamed Unary on `GRPC(wallTimeout: 0, idleTimeout: 0)` MUST STILL time out under `Decoder_HTTP2::$maxStreamIdleTime`!
      Harness::configure(['maxStreamIdleTime' => 1]);
      try {
         $IdleClient->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/zero.TimeoutService/UnaryCheck'],
            [':authority', 'localhost:' . Harness::PORT_AUTO],
            ['content-type', 'application/grpc'],
         ])));
         $rSilentUnary = Harness::collect($IdleClient, 5, 4.0);
      }
      finally {
         Harness::configure(['reset' => true]);
      }
      $IdleClient->close();

      yield new Assertion(
         description: 'Finite idle timeouts kill silent ClientStream and silent streamed Unary (even when GRPC sets 0), while 1-byte trickles survive via idleQuantum: 1 (R1-02)'
      )
         ->expect([
            $rSilentCS['headers']['grpc-status'] ?? '',
            $TrickleSummary?->count,
            $TrickleSummary?->bytes,
            $rTrickle['trailers']['grpc-status'] ?? '',
            $rSilentUnary['headers']['grpc-status'] ?? '',
         ])
         ->to->be([
            '4',
            1,
            2,
            '0',
            '4',
         ])
         ->assert();

      // # 3. `R1-04`, `R1-05`, `R1-12`, `R1-13`, `R1-15`, `R1-16`, `R1-20`
      $RegClient = Harness::connect(Harness::PORT_AUTO, false);

      // `R1-05`: merge() preserves `grpc-status-details-bin` AND `$Status->Trailers` overrides colliding `$Context->Trailers`
      $DetReq = new EchoRequest;
      $DetReq->text = 'details-bin';
      $rDetails = Harness::call($RegClient, 1, '/benchmark.BenchmarkService/FailUnary', Wire::pack(Protobuf::encode($DetReq)));
      $detailsBin = base64_decode((string) ($rDetails['headers']['grpc-status-details-bin'] ?? ''), true);

      // `R1-12`: execute() ProtobufFailure preserves `$Context->Trailers`
      $TinyReq = new EchoRequest;
      $TinyReq->count = 64; // exceeds maxSendSize: 32
      $rTiny = Harness::call($RegClient, 3, '/benchmark.BenchmarkService/TinyReply', Wire::pack(Protobuf::encode($TinyReq)));

      // `R1-13`: Throwing `Status(Codes::Ok)` without message on fast Unary, contextful Unary, streamed Unary & ClientStream -> INTERNAL ('13')
      $OkFastReq = new SumRequest;
      $OkFastReq->a = -999;
      $OkFastReq->b = -999;
      $okFastFrame = Wire::pack(Protobuf::encode($OkFastReq));
      $rOkFast = Harness::call($RegClient, 5, '/benchmark.BenchmarkService/GetSum', $okFastFrame);
      $OkCtxReq = new EchoRequest;
      $OkCtxReq->text = 'ok-throw';
      $rOkCtx = Harness::call($RegClient, 7, '/benchmark.BenchmarkService/FailUnary', Wire::pack(Protobuf::encode($OkCtxReq)));
      $rOkStreamed = Harness::call($RegClient, 9, '/streamed.UnaryService/GetSum', $okFastFrame);
      $OkCSChunk = new ChunkRequest;
      $OkCSChunk->data = 'ok-throw';
      $rOkCS = Harness::call($RegClient, 11, '/benchmark.BenchmarkService/SumStream', Wire::pack(Protobuf::encode($OkCSChunk)));

      // `R1-16`: ETag + `If-None-Match: *` on buffered unary gRPC -> 200 application/grpc + grpc-status: 0 (never 304!)
      $rETag = Harness::call(
         $RegClient,
         13,
         '/aux.CoexistService/ETagSum',
         $sumFrame,
         extraHeaders: [['if-none-match', '*']],
      );

      // `R1-20`: Middleware queued/set Content-Type overridden by `application/grpc`
      $rCTOverride = Harness::call($RegClient, 15, '/aux.CoexistService/CTSum', $sumFrame);

      // `R1-15`: Nested deferral with same `$Response` runs inline AND cloned `$Response`
      // hands off cleanly to nested `$Clone->defer()`; unbound `new Response` throws `LogicException` loudly
      $NestReq = new EchoRequest;
      $NestReq->text = 'hi';
      $rNestSame = Harness::call($RegClient, 17, '/aux.CoexistService/NestedSame', Wire::pack(Protobuf::encode($NestReq)));
      $rNestClone = Harness::call($RegClient, 19, '/aux.CoexistService/NestedClone', Wire::pack(Protobuf::encode($NestReq)));

      $UnboundSvc = new Service('unbound.Test');
      $UnboundSvc->bind(
         name: 'Stream',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Req, Writer $W): void {
            $W->send(new EchoReply);
         },
      );
      $UnboundGRPC = new GRPC($UnboundSvc);
      $UnboundReq = new Request;
      $UnboundReq->stream = 1;
      (new ReflectionProperty(Request::class, 'method'))->setValue($UnboundReq, 'POST');
      (new ReflectionProperty(Request::class, 'URI'))->setValue($UnboundReq, '/unbound.Test/Stream');
      $UnboundReq->Header->adopt(['content-type' => 'application/grpc']);
      $unboundThrewLogic = false;
      try {
         $UnboundGRPC($UnboundReq, new Response);
      }
      catch (LogicException) {
         $unboundThrewLogic = true;
      }

      $RegClient->close();

      // `R1-04` + `R2-05`: Large Trailers-Only block AND large non-empty-body trailing block
      // on `$syncState === 1` exceeding `maxPendingBytes: 131_072` -> RST_STREAM(ENHANCE_YOUR_CALM)
      $HugeClient = Harness::connect(Harness::PORT_AUTO, false);
      Harness::configure(['maxPendingBytes' => 131_072]);
      try {
         $HugeReq = new EchoRequest;
         $HugeReq->text = 'huge-trailers-only';
         $rHugeTO = Harness::call($HugeClient, 1, '/benchmark.BenchmarkService/FailUnary', Wire::pack(Protobuf::encode($HugeReq)));

         $HugeOkReq = new EchoRequest;
         $HugeOkReq->text = 'huge-ok-trailer';
         $HugeOkReq->count = 1;
         $rHugeOk = Harness::call($HugeClient, 3, '/benchmark.BenchmarkService/EchoMeta', Wire::pack(Protobuf::encode($HugeOkReq)));
      }
      finally {
         Harness::configure(['reset' => true]);
         $HugeClient->close();
      }

      yield new Assertion(
         description: 'merge() details-bin (R1-05), execute() ProtobufFailure trailers (R1-12), Status(Ok) rejection (R1-13), ETag (R1-16), Content-Type override (R1-20), nested/unbound defer (R1-15), Trailers-Only budget (R1-04) & non-empty sync trailer budget (R2-05) all hold'
      )
         ->expect([
            ($rDetails['headers']['grpc-status'] ?? '') === '3'
               && $detailsBin === "\x08\x03\x12\x03bad"
               && ($rDetails['headers']['x-ctx'] ?? '') === 'kept'
               && ($rDetails['headers']['x-collide'] ?? '') === 'from-status',
            ($rTiny['headers']['grpc-status'] ?? '') === '8'
               && ($rTiny['headers']['x-proto-tr'] ?? '') === 'preserved'
               && ($rTiny['headers']['x-tiny-hdr'] ?? '') === 'present',
            ($rOkFast['headers']['grpc-status'] ?? '') === '13'
               && ($rOkCtx['headers']['grpc-status'] ?? '') === '13'
               && ($rOkStreamed['headers']['grpc-status'] ?? '') === '13'
               && ($rOkCS['headers']['grpc-status'] ?? '') === '13',
            ($rETag['headers'][':status'] ?? '') === '200'
               && ($rETag['headers']['content-type'] ?? '') === 'application/grpc'
               && ($rETag['trailers']['grpc-status'] ?? '') === '0'
               && Protobuf::decode(Wire::unpack($rETag['data']), SumReply::class)->result === 42,
            ($rCTOverride['headers']['content-type'] ?? '') === 'application/grpc'
               && ($rCTOverride['trailers']['grpc-status'] ?? '') === '0'
               && Protobuf::decode(Wire::unpack($rCTOverride['data']), SumReply::class)->result === 42,
            Protobuf::decode(Wire::unpack($rNestSame['data']), EchoReply::class)->text === 'same:hi'
               && ($rNestSame['trailers']['grpc-status'] ?? '') === '0',
            Protobuf::decode(Wire::unpack($rNestClone['data']), EchoReply::class)->text === 'clone:hi'
               && ($rNestClone['trailers']['grpc-status'] ?? '') === '0'
               && $unboundThrewLogic,
            $rHugeTO['rst'],
            $rHugeOk['rst'],
         ])
         ->to->be([
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            Errors::EnhanceYourCalm->value,
            Errors::EnhanceYourCalm->value,
         ])
         ->assert();

      // # 4. `R1-T5`: Stream unexpected Throwable sanitization (pre & post), conclude() invalid trailer fallback (pre & post),
      //      and buffered vs streamed unary edge parity (0-msg, 2-msg, corrupt protobuf, gzip bomb)
      $EdgeClient = Harness::connect(Harness::PORT_AUTO, false);

      $PreUnexp = new EchoRequest;
      $PreUnexp->text = 'unexpected-pre';
      $rStreamPreUnexp = Harness::call($EdgeClient, 1, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($PreUnexp)));

      $PostUnexp = new EchoRequest;
      $PostUnexp->text = 'unexpected-post';
      $PostUnexp->count = 3;
      $rStreamPostUnexp = Harness::call($EdgeClient, 3, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($PostUnexp)));

      $BadPre = new EchoRequest;
      $BadPre->text = 'bad-trailer-pre';
      $rConcludePre = Harness::call($EdgeClient, 5, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($BadPre)));

      $BadPost = new EchoRequest;
      $BadPost->text = 'bad-trailer-post';
      $BadPost->count = 1;
      $rConcludePost = Harness::call($EdgeClient, 7, '/benchmark.BenchmarkService/StreamReplies', Wire::pack(Protobuf::encode($BadPost)));

      // Buffered vs streamed unary edge parity: 0-msg, 2-msg, corrupt protobuf, gzip bomb
      $rBufZero = Harness::call($EdgeClient, 9, '/benchmark.BenchmarkService/GetSum', '');
      $rBufTwo = Harness::call($EdgeClient, 11, '/benchmark.BenchmarkService/GetSum', "{$sumFrame}{$sumFrame}");
      $corruptFrame = Wire::pack("\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF\xFF"); // invalid varint tag
      $rBufCorrupt = Harness::call($EdgeClient, 13, '/benchmark.BenchmarkService/GetSum', $corruptFrame);
      $rStrCorrupt = Harness::call($EdgeClient, 15, '/streamed.UnaryService/GetSum', $corruptFrame);

      $gzipBombParity = true;
      if (function_exists('gzencode') && function_exists('inflate_init')) {
         // 5 MiB of zeros compresses to ~5 KiB -> exceeds 4 MiB default maxReceiveSize on inflate!
         $bombGzip = (string) gzencode(str_repeat("\x00", 5 * 1024 * 1024), 9);
         $bombFrame = "\x01" . pack('N', strlen($bombGzip)) . $bombGzip;
         $rBufBomb = Harness::call(
            $EdgeClient,
            17,
            '/benchmark.BenchmarkService/GetSum',
            $bombFrame,
            extraHeaders: [['grpc-encoding', 'gzip']],
         );
         $rStrBomb = Harness::call(
            $EdgeClient,
            19,
            '/streamed.UnaryService/GetSum',
            $bombFrame,
            extraHeaders: [['grpc-encoding', 'gzip']],
         );
         $gzipBombParity = ($rBufBomb['headers']['grpc-status'] ?? '') === '8'
            && ($rStrBomb['headers']['grpc-status'] ?? '') === '8';
      }
      $EdgeClient->close();

      yield new Assertion(
         description: 'GRPC::stream() sanitizes pre/post unexpected Throwables, conclude() handles invalid trailers pre/post, and buffered vs streamed unary match on 0-msg/2-msg/corrupt/gzip-bomb (R1-T5)'
      )
         ->expect([
            $rStreamPreUnexp['headerFrames'] === 1
               && ($rStreamPreUnexp['headers']['grpc-status'] ?? '') === '13'
               && str_contains((string) ($rStreamPreUnexp['headers']['grpc-message'] ?? ''), 'STREAM_SECRET') === false,
            $rStreamPostUnexp['dataFrames'] >= 1
               && ($rStreamPostUnexp['trailers']['grpc-status'] ?? '') === '13'
               && str_contains((string) ($rStreamPostUnexp['trailers']['grpc-message'] ?? ''), 'STREAM_SECRET') === false,
            $rConcludePre['headerFrames'] === 1 && ($rConcludePre['headers']['grpc-status'] ?? '') === '13',
            $rConcludePost['dataFrames'] >= 1 && ($rConcludePost['trailers']['grpc-status'] ?? '') === '13',
            ($rBufZero['headers']['grpc-status'] ?? '') === '13'
               && ($rBufTwo['headers']['grpc-status'] ?? '') === '13'
               && ($rBufCorrupt['headers']['grpc-status'] ?? '') === '13'
               && ($rStrCorrupt['headers']['grpc-status'] ?? '') === '13',
            $gzipBombParity,
         ])
         ->to->be([
            true,
            true,
            true,
            true,
            true,
            true,
         ])
         ->assert();

      // # 5. `R1-08`, `R2-04` & `R3-02`: Reflection + real `zend.exception_ignore_args=0` subprocess trace-redaction proof
      $hasSensitive = static function (string $class, string $method, string $param): bool {
         $Reflection = new ReflectionMethod($class, $method);
         foreach ($Reflection->getParameters() as $Parameter) {
            if ($Parameter->getName() === $param) {
               return count($Parameter->getAttributes(SensitiveParameter::class)) > 0;
            }
         }

         return false;
      };

      $autobootEsc = escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php');
      $fixturesEsc = escapeshellarg(__DIR__ . '/fixtures.php');
      $subCode = <<<'PHP'
require __AUTOBOOT__;
require __FIXTURES__;
use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Map;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\EchoRequest;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer;
final class R3TraceMsg extends Message {
   #[Field(1, Types::String)]
   public string $text = '';
   /** @var array<int|string,string> */
   #[Map(2, Types::Int32, Types::String)]
   public array $labels = [];
   /** @var array<int,mixed> */
   #[Field(3, Types::Int32, repeated: true)]
   public array $nums = [];
}
$check = static function (Throwable $T, string $needle): bool {
   for ($Ex = $T; $Ex !== null; $Ex = $Ex->getPrevious()) {
      $dump = print_r($Ex->getTrace(), true) . "\n" . $Ex->getTraceAsString();
      if (str_contains($dump, $needle)) {
         return false;
      }
   }
   return str_contains(print_r($T->getTrace(), true), 'SensitiveParameterValue');
};
$results = [];
$secDec = 'SECRET_PROTO_WIRE_LEAK_777';
try { ProtobufWire::decode("\x0a\x1a" . $secDec . "\x80\x80\x80\x80\x80\x80\x80\x80\x80\x80\x80", EchoRequest::class); $results['decode'] = false; }
catch (Throwable $T) { $results['decode'] = $check($T, $secDec); }
$MWrite = new R3TraceMsg; $MWrite->text = 'SECRET_WRITE_' . str_repeat('X', 64);
try { Protobuf::encode($MWrite, maxSize: 16); $results['write'] = false; }
catch (Throwable $T) { $results['write'] = $check($T, 'SECRET_WRITE_'); }
$MSort = new R3TraceMsg; $MSort->labels = ['bad' => 'SECRET_SORT_VAL'];
try { Protobuf::encode($MSort); $results['sort'] = false; }
catch (Throwable $T) { $results['sort'] = $check($T, 'SECRET_SORT_VAL'); }
$MBundle = new R3TraceMsg; $MBundle->nums = [1, 'SECRET_BUNDLE_VAL'];
try { Protobuf::encode($MBundle); $results['bundle'] = false; }
catch (Throwable $T) { $results['bundle'] = $check($T, 'SECRET_BUNDLE_VAL'); }
$W = new Writer(new Response, new Context(new Request), R3TraceMsg::class, maxSize: 16);
try { $W->send($MWrite); $results['writer'] = false; }
catch (Throwable $T) { $results['writer'] = $check($T, 'SECRET_WRITE_'); }
echo json_encode($results);
PHP;
      $subCode = str_replace(['__AUTOBOOT__', '__FIXTURES__'], [$autobootEsc, $fixturesEsc], $subCode);
      $traceResult = json_decode(
         (string) shell_exec(
            escapeshellarg(PHP_BINARY) . ' -d zend.exception_ignore_args=0 -r ' . escapeshellarg($subCode)
         ),
         true
      );

      yield new Assertion(
         description: '#[SensitiveParameter] is present across secret-carrying APIs (R1-08) and Protobuf\\Wire decode/encode walkers + GRPC\\Writer redact traces under zend.exception_ignore_args=0 (R2-04, R3-02)'
      )
         ->expect([
            $hasSensitive(Stream::class, 'open', 'headers'),
            $hasSensitive(Response::class, 'open', 'headers'),
            $hasSensitive(Wire::class, 'pack', 'payload'),
            $hasSensitive(Wire::class, 'unpack', 'frame'),
            $hasSensitive(Wire::class, 'extract', 'buffer'),
            $hasSensitive(Protobuf::class, 'decode', 'bytes'),
            $hasSensitive(ProtobufWire::class, 'decode', 'bytes'),
            $hasSensitive(ProtobufWire::class, 'scan', 'bytes'),
            $hasSensitive(ProtobufWire::class, 'write', 'value'),
            $hasSensitive(ProtobufWire::class, 'bundle', 'value'),
            $hasSensitive(ProtobufWire::class, 'omit', 'encoded'),
            $hasSensitive(ProtobufWire::class, 'sort', 'map'),
            $hasSensitive(Writer::class, 'send', 'Message'),
            $hasSensitive(Writer::class, '__invoke', 'Message'),
            $traceResult,
         ])
         ->to->be([
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            ['decode' => true, 'write' => true, 'sort' => true, 'bundle' => true, 'writer' => true],
         ])
         ->assert();

      // # 6. `R1-17` & `R2-T1`: Batched `$syncHeads` edge cases (genuinely memo-primed 2x `$hBlock` split read,
      //      mid-batch RST_STREAM, and genuinely memo-primed `content-length: 9` wrong-length DATA inside `redeem()`)
      $SyncClient = Harness::connect(Harness::PORT_AUTO, false);
      $hBlock = HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/benchmark.BenchmarkService/GetSum'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/grpc'],
      ]);
      // Prime HPACK memo with TWO identical raw `$hBlock` requests (streams 1 & 3 -> 2nd sighting promotes `$this->memo`)
      $SyncClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $hBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $sumFrame)
      );
      $rPrime1 = Harness::collect($SyncClient, 1);
      $SyncClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $hBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, $sumFrame)
      );
      $rPrime2 = Harness::collect($SyncClient, 3);

      // 6a. Split read mid-batch (streams 5..23 genuinely enter `$syncHeads`!): send 10 HEADERS first, pause, then 10 DATA frames
      $heads10 = '';
      $datas10 = '';
      for ($i = 0; $i < 10; $i++) {
         $sid = 5 + ($i * 2);
         $Req = new SumRequest;
         $Req->a = $i;
         $Req->b = 50;
         $heads10 .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hBlock);
         $datas10 .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, Wire::pack(Protobuf::encode($Req)));
      }
      $SyncClient->send($heads10);
      usleep(40_000);
      $SyncClient->send($datas10);

      $splitDone = [];
      $splitDl = microtime(true) + 4.0;
      $splitBufs = [];
      while (count($splitDone) < 10 && microtime(true) < $splitDl) {
         $fr = $SyncClient->frame($splitDl - microtime(true));
         if ($fr === null) {
            break;
         }
         $sid = $fr['stream'];
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $splitBufs[$sid] = ($splitBufs[$sid] ?? '') . $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $splitDone[$sid] = Harness::decode($fr['payload'])['grpc-status'] ?? '';
         }
      }
      $splitExact = count($splitDone) === 10;
      for ($i = 0; $i < 10 && $splitExact; $i++) {
         $sid = 5 + ($i * 2);
         $Rep = Protobuf::decode(Wire::unpack($splitBufs[$sid] ?? ''), SumReply::class);
         if ($Rep->result !== $i + 50 || ($splitDone[$sid] ?? '') !== '0') {
            $splitExact = false;
         }
      }

      // 6b. RST_STREAM mid-batch: send 6 HEADERS + RST_STREAM on middle stream + 5 DATA frames in ONE write!
      $batchRst = '';
      for ($i = 0; $i < 6; $i++) {
         $sid = 25 + ($i * 2);
         $batchRst .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hBlock);
      }
      $cancelledSid = 29; // 3rd of the 6
      $batchRst .= Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $cancelledSid, pack('N', Errors::Cancel->value));
      for ($i = 0; $i < 6; $i++) {
         $sid = 25 + ($i * 2);
         if ($sid === $cancelledSid) {
            continue;
         }
         $Req = new SumRequest;
         $Req->a = $i;
         $Req->b = 200;
         $batchRst .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, Wire::pack(Protobuf::encode($Req)));
      }
      $SyncClient->send($batchRst);

      $rstDone = [];
      $rstBufs = [];
      $rstDl = microtime(true) + 4.0;
      while (count($rstDone) < 5 && microtime(true) < $rstDl) {
         $fr = $SyncClient->frame($rstDl - microtime(true));
         if ($fr === null) {
            break;
         }
         $sid = $fr['stream'];
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $rstBufs[$sid] = ($rstBufs[$sid] ?? '') . $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $rstDone[$sid] = Harness::decode($fr['payload'])['grpc-status'] ?? '';
         }
      }
      $rstExact = count($rstDone) === 5 && isSet($rstDone[$cancelledSid]) === false;
      for ($i = 0; $i < 6 && $rstExact; $i++) {
         $sid = 25 + ($i * 2);
         if ($sid === $cancelledSid) {
            continue;
         }
         $Rep = Protobuf::decode(Wire::unpack($rstBufs[$sid] ?? ''), SumReply::class);
         if ($Rep->result !== $i + 200 || ($rstDone[$sid] ?? '') !== '0') {
            $rstExact = false;
         }
      }
      $SyncClient->close();

      // 6c. Genuine `content-length` mismatch inside `$syncHeads::redeem()`:
      //     prime `$memo[7] = strlen($sumFrame)` with 2 identical `content-length` requests,
      //     then batch 5H+5D where middle stream 9 sends wrong-length DATA (5 bytes != 9 bytes)!
      $ClClient = Harness::connect(Harness::PORT_AUTO, false);
      $clLen = strlen($sumFrame);
      $clBlock = HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/benchmark.BenchmarkService/GetSum'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/grpc'],
         ['content-length', (string) $clLen],
      ]);
      $ClClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $clBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $sumFrame)
      );
      Harness::collect($ClClient, 1);
      $ClClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $clBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, $sumFrame)
      );
      Harness::collect($ClClient, 3);

      $batchCl = '';
      for ($i = 0; $i < 5; $i++) {
         $sid = 5 + ($i * 2);
         $batchCl .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $clBlock);
      }
      for ($i = 0; $i < 5; $i++) {
         $sid = 5 + ($i * 2);
         $dataPayload = $sid === 9 ? substr($sumFrame, 0, 5) : $sumFrame;
         $batchCl .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $dataPayload);
      }
      $ClClient->send($batchCl);

      $clDone = [];
      $clBufs = [];
      $clBadRst = null;
      $clDl = microtime(true) + 4.0;
      while ((count($clDone) < 4 || $clBadRst === null) && microtime(true) < $clDl) {
         $fr = $ClClient->frame($clDl - microtime(true));
         if ($fr === null) {
            break;
         }
         $sid = $fr['stream'];
         if ($sid === 9 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
            $clBadRst = true;
            continue;
         }
         if ($sid === 9 && $fr['type'] === HTTP2::FRAME_HEADERS) {
            $clBadRst = (Harness::decode($fr['payload'])[':status'] ?? '') !== '200';
            continue;
         }
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $clBufs[$sid] = ($clBufs[$sid] ?? '') . $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $clDone[$sid] = Harness::decode($fr['payload'])['grpc-status'] ?? '';
         }
      }
      $ClClient->close();

      $clExact = count($clDone) === 4 && $clBadRst === true;
      for ($i = 0; $i < 5 && $clExact; $i++) {
         $sid = 5 + ($i * 2);
         if ($sid === 9) {
            continue;
         }
         $Rep = Protobuf::decode(Wire::unpack($clBufs[$sid] ?? ''), SumReply::class);
         if ($Rep->result !== 42 || ($clDone[$sid] ?? '') !== '0') {
            $clExact = false;
         }
      }

      yield new Assertion(
         description: 'Batched $syncHeads handles 2x-primed split TCP reads, mid-batch RST_STREAM, and primed content-length mismatch inside redeem() cleanly (R1-17, R2-T1)'
      )
         ->expect([
            Protobuf::decode(Wire::unpack($rPrime1['data']), SumReply::class)->result,
            Protobuf::decode(Wire::unpack($rPrime2['data']), SumReply::class)->result,
            $splitExact,
            $rstExact,
            $clExact,
         ])
         ->to->be([
            42,
            42,
            true,
            true,
            true,
         ])
         ->assert();

      // # 7. `R2-01`: `resolve()` `FLAG_MEMO_NO_INLINE` protects JSON 413 budget & multipart uploads on 2H+2D split batches
      $JsonClient = Harness::connect(Harness::PORT_AUTO, false);
      $jsonHead = HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/test/json-check'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', 'application/json'],
      ]);
      // Prime JSON memo via split-packet `resolve()` (2H then 2D)
      $JsonClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $jsonHead)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $jsonHead)
      );
      usleep(20_000);
      $JsonClient->send(
         Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, '{"a":1}')
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, '{"b":2}')
      );
      $jPrimes = Harness::gather($JsonClient, [1, 3]);
      $jP1 = $jPrimes[1];
      $jP2 = $jPrimes[3];

      // Tighten worker budget so a ~54x-amplifying JSON array exceeds `Request::check()` budget -> MUST answer 413!
      $bigJson = '[' . str_repeat('[0],', 1_500) . '[0]]';
      Harness::configure(['maxWorkerPendingBytes' => 262_144]);
      try {
         $JsonClient->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $jsonHead)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $jsonHead)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, $bigJson)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 7, $bigJson)
         );
         $jBatch = Harness::gather($JsonClient, [5, 7]);
         $jB1 = $jBatch[5];
         $jB2 = $jBatch[7];
      }
      finally {
         Harness::configure(['reset' => true]);
         $JsonClient->close();
      }

      // Multipart 2H+2D after split-packet `resolve()` priming: `$Request->files` MUST remain intact on EVERY stream!
      $MpClient = Harness::connect(Harness::PORT_AUTO, false);
      $boundary = 'BootglyBoundaryR201';
      $mpHead = HPACK::encode([
         [':method', 'POST'],
         [':scheme', 'http'],
         [':path', '/test/multipart-check'],
         [':authority', 'localhost:' . Harness::PORT_AUTO],
         ['content-type', "multipart/form-data; boundary={$boundary}"],
      ]);
      $mpBody = "--{$boundary}\r\n"
         . "Content-Disposition: form-data; name=\"f\"; filename=\"hello.txt\"\r\n"
         . "Content-Type: text/plain\r\n\r\n"
         . "payload-123\r\n"
         . "--{$boundary}--\r\n";
      // 2H+2D priming
      $MpClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $mpHead)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $mpHead)
      );
      usleep(20_000);
      $MpClient->send(
         Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $mpBody)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, $mpBody)
      );
      Harness::gather($MpClient, [1, 3]);
      // 2H+2D single-write batch after memo promotion
      $MpClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $mpHead)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $mpHead)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, $mpBody)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 7, $mpBody)
      );
      $mpBatch = Harness::gather($MpClient, [5, 7]);
      $mpR1 = $mpBatch[5];
      $mpR2 = $mpBatch[7];
      $MpClient->close();
      $mpDec1 = json_decode($mpR1['data'], true);
      $mpDec2 = json_decode($mpR2['data'], true);

      yield new Assertion(
         description: 'resolve() sets FLAG_MEMO_NO_INLINE so 2H+2D JSON budget enforcement returns 413 and 2H+2D multipart uploads preserve $Request->files (R2-01)'
      )
         ->expect([
            ($jP1['headers'][':status'] ?? '') === '200' && ($jP2['headers'][':status'] ?? '') === '200',
            ($jB1['headers'][':status'] ?? '') === '413' && ($jB2['headers'][':status'] ?? '') === '413',
            is_array($mpDec1) && ($mpDec1['files'] ?? 0) === 1 && ($mpDec1['name'] ?? '') === 'hello.txt' && ($mpDec1['size'] ?? 0) === 11,
            is_array($mpDec2) && ($mpDec2['files'] ?? 0) === 1 && ($mpDec2['name'] ?? '') === 'hello.txt' && ($mpDec2['size'] ?? 0) === 11,
         ])
         ->to->be([
            true,
            true,
            true,
            true,
         ])
         ->assert();

      // # 8. `R2-02` & `R2-03`: `$syncHeads` hydration on trailing HEADERS, WINDOW_UPDATE (+/overflow/0),
      //      malformed PRIORITY (bad length / self-dependency), and fallible `hydrate()` zero-leak budget check
      $HydClient = Harness::connect(Harness::PORT_AUTO, false);
      // Prime `$hBlock` twice
      $HydClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $hBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $sumFrame)
      );
      Harness::collect($HydClient, 1);
      $HydClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $hBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, $sumFrame)
      );
      Harness::collect($HydClient, 3);

      // 8a-1. `R3-T1`: Direct `$syncHeads` hydration on trailing HEADERS with NO intervening DATA:
      //       HEADERS(5, !ES) + HEADERS(7, !ES) + trailing HEADERS(5, ES) + DATA(7, ES)
      //       directly hits `Decoder_HTTP2` `FRAME_HEADERS` `isSet($this->syncHeads[5])` guard!
      $trailBlock = HPACK::encode([['x-client-trailer', 'ok']]);
      $HydClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $trailBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 7, $sumFrame)
      );
      $rDirectTrails = Harness::gather($HydClient, [5, 7]);
      $rDirectTrail5 = $rDirectTrails[5];
      $rDirectTrail7 = $rDirectTrails[7];

      // 8a-2. Batch HEADERS(9) + HEADERS(11) + DATA(9, no END_STREAM) + trailing HEADERS(9, END_STREAM) + DATA(11, END_STREAM)
      $HydClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 9, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 11, $hBlock)
         . Frame::pack(HTTP2::FRAME_DATA, 0, 9, $sumFrame)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 9, $trailBlock)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 11, $sumFrame)
      );
      $rTrails = Harness::gather($HydClient, [9, 11]);
      $rTrail5 = $rTrails[9];
      $rTrail7 = $rTrails[11];

      // 8b. WINDOW_UPDATE on queued `$syncHeads`: positive (+1024 on 13), overflow (0x7FFFFFFF on 15), zero (0 on 17), healthy sibling (19)
      $HydClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 13, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 15, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 17, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 19, $hBlock)
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 13, pack('N', 1024))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 15, pack('N', 0x7FFF_FFFF))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 17, pack('N', 0))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 13, $sumFrame)
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 19, $sumFrame)
      );
      $rWus = Harness::gather($HydClient, [13, 15, 17, 19]);
      $rWuPos = $rWus[13];
      $rWuOvf = $rWus[15];
      $rWuZero = $rWus[17];
      $rWuSib = $rWus[19];

      // 8c. Malformed PRIORITY on queued `$syncHeads`: bad length (4B on 21), self-dependency (23), healthy sibling (25)
      $HydClient->send(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 21, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 23, $hBlock)
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 25, $hBlock)
         . Frame::pack(HTTP2::FRAME_PRIORITY, 0, 21, "\x00\x00\x00\x00")
         . Frame::pack(HTTP2::FRAME_PRIORITY, 0, 23, pack('NC', 23, 16))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 25, $sumFrame)
      );
      $rPris = Harness::gather($HydClient, [21, 23, 25]);
      $rPriLen = $rPris[21];
      $rPriSelf = $rPris[23];
      $rPriSib = $rPris[25];
      $HydClient->close();

      // 8d. `R2-03`: Direct `Decoder_HTTP2` fallible `hydrate()` budget failure returns `States::Rejected` with 0 B leaked Buffers
      $savedConnPending = TCP_Server_CLI::$maxPendingBytes;
      $beforeTotalBuffers = Buffers::measure();
      $hydrateRejected = false;
      $hydrateNoLeak = false;
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $ConnUnit = null;
      try {
         if ($Pair !== false) {
            $H2Unit = new Decoder_HTTP2;
            $ConnUnit = new Connection($Pair[0], '127.0.0.1', 12345, 0, false);
            $ConnUnit->decoded = $H2Unit;
            // Mark prefaced & settled and inject primed memo + 2 queued `$syncHeads` entries via Reflection
            (new ReflectionProperty(Decoder_HTTP2::class, 'prefaced'))->setValue($H2Unit, true);
            (new ReflectionProperty(Decoder_HTTP2::class, 'settled'))->setValue($H2Unit, true);
            (new ReflectionProperty(Decoder_HTTP2::class, 'peak'))->setValue($H2Unit, 7);
            (new ReflectionProperty(Decoder_HTTP2::class, 'last'))->setValue($H2Unit, 7);
            (new ReflectionProperty(Decoder_HTTP2::class, 'opened'))->setValue($H2Unit, 2);
            (new ReflectionProperty(Decoder_HTTP2::class, 'Package'))->setValue($H2Unit, $ConnUnit);
            (new ReflectionProperty(Decoder_HTTP2::class, 'memo'))->setValue($H2Unit, [
               0, false, 'POST', 'http', '/benchmark.BenchmarkService/GetSum', 'localhost', ['content-type' => 'application/grpc'], null, 16_384, 128, $H2Unit->HPACK, null
            ]);
            (new ReflectionProperty(Decoder_HTTP2::class, 'syncHeads'))->setValue($H2Unit, [5 => 16_384, 7 => 16_384]);
            $CountersProp = new ReflectionProperty(Decoder_HTTP2::class, 'counters');
            $CountersProp->setValue($H2Unit, ((int) $CountersProp->getValue($H2Unit)) | (1 << 60));

            // Lower `$maxPendingBytes` below `16_384` so `hydrate()`'s `admit()` fails mid-loop!
            TCP_Server_CLI::$maxPendingBytes = 1024;
            $rstWire = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value));
            $state = $H2Unit->decode($ConnUnit, $rstWire, strlen($rstWire));
            $hydrateRejected = ($state === States::Rejected) && $ConnUnit->rejected;
            $hydrateNoLeak = ($H2Unit->HPACKBuffers->retained === 0)
               && ($H2Unit->Buffers->retained === 0)
               && ($H2Unit->opened === 0)
               && (Buffers::measure() === $beforeTotalBuffers);
         }
      }
      finally {
         TCP_Server_CLI::$maxPendingBytes = $savedConnPending;
         if ($ConnUnit !== null) {
            $ConnUnit->close();
         }
         if ($Pair !== false) {
            if (is_resource($Pair[0])) {
               @fclose($Pair[0]);
            }
            if (is_resource($Pair[1])) {
               @fclose($Pair[1]);
            }
         }
      }

      yield new Assertion(
         description: '$syncHeads hydrates cleanly on direct & post-DATA trailing HEADERS (R2-02, R3-T1), WINDOW_UPDATE (+/overflow/0), malformed PRIORITY, and fallible hydrate() fails closed with 0 B leaked buffers (R2-03)'
      )
         ->expect([
            ($rDirectTrail5['headers']['grpc-status'] ?? '') === '13' && $rDirectTrail5['rst'] === null,
            Protobuf::decode(Wire::unpack($rDirectTrail7['data']), SumReply::class)->result === 42 && ($rDirectTrail7['trailers']['grpc-status'] ?? '') === '0',
            Protobuf::decode(Wire::unpack($rTrail5['data']), SumReply::class)->result === 42 && ($rTrail5['trailers']['grpc-status'] ?? '') === '0',
            Protobuf::decode(Wire::unpack($rTrail7['data']), SumReply::class)->result === 42 && ($rTrail7['trailers']['grpc-status'] ?? '') === '0',
            Protobuf::decode(Wire::unpack($rWuPos['data']), SumReply::class)->result === 42 && ($rWuPos['trailers']['grpc-status'] ?? '') === '0',
            $rWuOvf['rst'],
            $rWuZero['rst'],
            Protobuf::decode(Wire::unpack($rWuSib['data']), SumReply::class)->result === 42 && ($rWuSib['trailers']['grpc-status'] ?? '') === '0',
            $rPriLen['rst'],
            $rPriSelf['rst'],
            Protobuf::decode(Wire::unpack($rPriSib['data']), SumReply::class)->result === 42 && ($rPriSib['trailers']['grpc-status'] ?? '') === '0',
            $hydrateRejected,
            $hydrateNoLeak,
         ])
         ->to->be([
            true,
            true,
            true,
            true,
            true,
            Errors::FlowControl->value,
            Errors::Protocol->value,
            true,
            Errors::FrameSize->value,
            Errors::Protocol->value,
            true,
            true,
            true,
         ])
         ->assert();

      // # 9. `R3-01`, `R3-03`, `R3-04` & `R3-T1`:
      //      - Overwriting `Content-Type: application/grpc` -> `text/plain` still allows ETag & Compression
      //      - `Header::own()` reclassifies after CRLF strip (`R3-03`)
      //      - `Header::$typed` tracks `remove('Content-Type')` (`R3-04`)
      //      - `Encoder_HTTP2::$AdmitSyncBlock` with `$RawStreams !== []` checks `$need` against worker cap (`R3-01`)
      $MwReq = new Request;
      $MwReq->Header->adopt(['if-none-match' => '*', 'accept-encoding' => 'gzip']);

      $ResOverrideEtag = new Response;
      $ResOverrideEtag->Header->set('Content-Type', 'application/grpc');
      $ResOverrideEtag->Header->set('Content-Type', 'text/plain');
      $ResOverrideEtag->Body->raw = str_repeat('a', 2048);
      (new ETag)->process($MwReq, $ResOverrideEtag, static fn (object $Req, object $Res): object => $Res);

      $ResOverrideComp = new Response;
      $ResOverrideComp->Header->set('Content-Type', 'application/grpc');
      $ResOverrideComp->Header->set('Content-Type', 'text/plain');
      $ResOverrideComp->Body->raw = str_repeat('a', 2048);
      (new Compression)->process($MwReq, $ResOverrideComp, static fn (object $Req, object $Res): object => $Res);

      $ResOwnEtag = new Response;
      $ResOwnEtag->Header->own("Content-Type\r\n", 'application/grpc');
      $ResOwnEtag->Body->raw = str_repeat('b', 2048);
      (new ETag)->process($MwReq, $ResOwnEtag, static fn (object $Req, object $Res): object => $Res);

      $ResOwnComp = new Response;
      $ResOwnComp->Header->own("Content-Type\r\n", 'application/grpc');
      $ResOwnComp->Body->raw = str_repeat('b', 2048);
      (new Compression)->process($MwReq, $ResOwnComp, static fn (object $Req, object $Res): object => $Res);

      $ResOwnBin = new Response;
      $ResOwnBin->Header->own("x-secret-bin\r\n", 'c2VjcmV0');
      $ResOwnBin->Header->build();

      $ResTyped = new Response;
      $ResTyped->Header->set('Content-Type', 'application/json');
      $typedBeforeRemove = $ResTyped->Header->typed;
      $ResTyped->Header->remove('Content-Type');
      $typedAfterRemove = $ResTyped->Header->typed;

      // R3-01: `$AdmitSyncBlock` worker budget check with `$RawStreams !== []`
      $savedEnc = TCP_Server_CLI::$Encoder ?? null;
      $savedMaxConn = TCP_Server_CLI::$maxPendingBytes;
      $savedMaxWorker = TCP_Server_CLI::$maxWorkerPendingBytes;
      $savedReq = HTTP_Server_CLI::$Request ?? null;
      $savedRes = HTTP_Server_CLI::$Response ?? null;
      $savedRtr = HTTP_Server_CLI::$Router ?? null;
      $WpiRef = WPI;
      $savedWpiSrv = $WpiRef->Server ?? null;
      $admitFrameTypes = [];
      $PairAdmit = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $H2Admit = null;
      $ConnAdmit = null;
      try {
         if ($PairAdmit !== false) {
            stream_set_blocking($PairAdmit[0], false);
            stream_set_blocking($PairAdmit[1], false);
            $WpiRef->Server = new HTTP_Server_CLI(Mode: Modes::Test);
            HTTP_Server_CLI::$Request = new Request;
            HTTP_Server_CLI::$Response = new Response;
            HTTP_Server_CLI::$Router = new Router;
            TCP_Server_CLI::$Encoder = new Encoder_;
            TCP_Server_CLI::$maxPendingBytes = 10_000_000;
            TCP_Server_CLI::$maxWorkerPendingBytes = 200_000;

            $ConnAdmit = new Connection($PairAdmit[0], '127.0.0.1', 55009, 0, false);
            $H2Admit = new Decoder_HTTP2;
            $ConnAdmit->Decoder = $H2Admit;
            $ConnAdmit->decoded = $H2Admit;
            $preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
            $H2Admit->decode($ConnAdmit, $preface, strlen($preface));
            @fread($PairAdmit[1], 65_536);

            // Open stream 1 in `$RawStreams` (non-END_STREAM POST)
            $h1 = HPACK::encode([[':method', 'POST'], [':scheme', 'http'], [':path', '/s1'], [':authority', 'localhost']]);
            $H2Admit->decode($ConnAdmit, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $h1), 9 + strlen($h1));

            // Send large sync GET stream 3 (sets `$syncStream` with big `$syncHead` while `$RawStreams !== []`)
            $bigHeaders = [[':method', 'GET'], [':scheme', 'http'], [':path', '/s3'], [':authority', 'localhost']];
            for ($i = 0; $i < 10; $i++) {
               $bigHeaders[] = ["x-pad-{$i}", str_repeat('P', 1000)];
            }
            $h3 = HPACK::encode($bigHeaders);
            $H2Admit->decode($ConnAdmit, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $h3), 9 + strlen($h3));

            $bufTotal = (int) (new ReflectionProperty(Decoder_HTTP2::class, 'buffersTotal'))->getValue();
            $trVal = str_repeat('T', 8000);
            $trWeigh = Buffers::weigh(strlen(HPACK::encode([['grpc-status', '0'], ['x-big', $trVal]])));
            // Set worker cap so `$trWeigh` alone fits (`$bufTotal + $trWeigh + 100`),
            // while `$need = $syncHead + $trWeigh` exceeds worker cap!
            TCP_Server_CLI::$maxWorkerPendingBytes = $bufTotal + $trWeigh + 100;

            $ResT = new Response;
            $ResT->Body->raw = '';
            $ResT->trailers = ['grpc-status' => '0', 'x-big' => $trVal];
            $outLen = 0;
            $wireT = Encoder_HTTP2::frame($ResT, 200, HTTP_Server_CLI::$Request, [], $ConnAdmit, $outLen);
            $off = 0;
            $wireLen = strlen($wireT);
            while ($off + 9 <= $wireLen) {
               $fLen = (ord($wireT[$off]) << 16) | (ord($wireT[$off + 1]) << 8) | ord($wireT[$off + 2]);
               $admitFrameTypes[] = ord($wireT[$off + 3]);
               $off += 9 + $fLen;
            }
         }
      }
      finally {
         if ($H2Admit !== null) {
            $H2Admit->disconnect();
         }
         if ($ConnAdmit !== null) {
            $ConnAdmit->close();
         }
         if ($PairAdmit !== false) {
            if (is_resource($PairAdmit[0])) {
               @fclose($PairAdmit[0]);
            }
            if (is_resource($PairAdmit[1])) {
               @fclose($PairAdmit[1]);
            }
         }
         TCP_Server_CLI::$maxPendingBytes = $savedMaxConn;
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedMaxWorker;
         if ($savedEnc !== null) {
            TCP_Server_CLI::$Encoder = $savedEnc;
         }
         if ($savedReq !== null) {
            HTTP_Server_CLI::$Request = $savedReq;
         }
         if ($savedRes !== null) {
            HTTP_Server_CLI::$Response = $savedRes;
         }
         if ($savedRtr !== null) {
            HTTP_Server_CLI::$Router = $savedRtr;
         }
         if ($savedWpiSrv !== null) {
            $WpiRef->Server = $savedWpiSrv;
         }
      }

      yield new Assertion(
         description: 'CT grpc->text/plain override preserves ETag/Compression, Header::own() reclassifies after CRLF strip (R3-03), Header::$typed tracks remove() (R3-04), and AdmitSyncBlock charges $need with RawStreams!==[] (R3-01)'
      )
         ->expect([
            $ResOverrideEtag->code === 304 && $ResOverrideEtag->Header->get('ETag') !== '',
            $ResOverrideComp->Header->get('Content-Encoding') === 'gzip',
            $ResOwnEtag->code === 200 && $ResOwnEtag->Header->get('ETag') === '',
            $ResOwnComp->Header->get('Content-Encoding') === '',
            $ResOwnBin->Header->sensitive,
            $typedBeforeRemove,
            $typedAfterRemove,
            $admitFrameTypes,
         ])
         ->to->be([
            true,
            true,
            true,
            true,
            true,
            true,
            false,
            [HTTP2::FRAME_RST_STREAM],
         ])
         ->assert();
   })
);
