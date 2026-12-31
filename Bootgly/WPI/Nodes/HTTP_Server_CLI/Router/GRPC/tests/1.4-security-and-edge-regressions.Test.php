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
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function base64_decode;
use function bin2hex;
use function count;
use function escapeshellarg;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function getmypid;
use function gzencode;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function microtime;
use function mkdir;
use function ord;
use function pack;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function shell_exec;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_set_blocking;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function unlink;
use function usleep;
use function var_export;
use Closure;
use FilesystemIterator;
use Generator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameter;
use SplFileInfo;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Message\Unknown;
use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\RPC\GRPC as CoreGRPC;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Health\CheckResponse;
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
            $splitDone[$sid] = Harness::decode($fr['payload'], $fr['fields'] ?? null)['grpc-status'] ?? '';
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
            $rstDone[$sid] = Harness::decode($fr['payload'], $fr['fields'] ?? null)['grpc-status'] ?? '';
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
            $clBadRst = (Harness::decode($fr['payload'], $fr['fields'] ?? null)[':status'] ?? '') !== '200';
            continue;
         }
         if ($fr['type'] === HTTP2::FRAME_DATA) {
            $clBufs[$sid] = ($clBufs[$sid] ?? '') . $fr['payload'];
         }
         else if ($fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $clDone[$sid] = Harness::decode($fr['payload'], $fr['fields'] ?? null)['grpc-status'] ?? '';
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

      // # 9. `SEC-H1`, `COR-L8` & `T4`:
      //   (a) Built-in Health/Check & Health/Watch enforce 4 KiB maxReceiveSize (blocking gzipped >4 KiB payloads
      //       with RESOURCE_EXHAUSTED) and Health/Watch drops captured $Request->Unknowns before subscribing;
      //   (b) Custom ServerStream with default 4 MiB cap charges decoded message memory (incl. Unknowns) against
      //       Shares::Inbound and rejects gzipped 4 MiB bombs with RESOURCE_EXHAUSTED instead of exhausting memory;
      //   (c) Unexpected handler Throwables across all 3 GRPC execution paths (fastUnary, contextful execute, and
      //       deferred stream) notify Throwables::$reporters (COR-L8) and keep raw error text off the wire (T4).
      $HClient = Harness::connect(Harness::PORT_AUTO, false);
      $BigHealthReq = new CheckRequest;
      $BigHealthReq->service = str_repeat('h', 5_000);
      $bigHealthWire = Protobuf::encode($BigHealthReq);
      $healthCheck5k = Harness::call(
         $HClient,
         1,
         '/grpc.health.v1.Health/Check',
         Wire::pack($bigHealthWire),
      );
      $healthWatch5k = Harness::call(
         $HClient,
         3,
         '/grpc.health.v1.Health/Watch',
         Wire::pack($bigHealthWire),
      );
      $healthGzipWatch5kOk = true;
      if (function_exists('gzencode') && function_exists('inflate_init')) {
         $gz5k = (string) gzencode($bigHealthWire, 9);
         $healthWatchGz = Harness::call(
            $HClient,
            5,
            '/grpc.health.v1.Health/Watch',
            "\x01" . pack('N', strlen($gz5k)) . $gz5k,
            extraHeaders: [['grpc-encoding', 'gzip']],
         );
         $healthGzipWatch5kOk = ($healthWatchGz['headers']['grpc-status'] ?? '') === '8';
      }
      $HClient->close();

      // Health/Watch handler clears $Request->Unknowns before subscribing
      $TestHealth = new Health;
      $TestHealth->set('app', CheckResponse\Statuses::Serving);
      $HealthSvc = CoreGRPC::serve($TestHealth);
      $WatchReq = new CheckRequest;
      $WatchReq->service = 'app';
      $WatchReq->Unknowns = [new Unknown(99, 0, 1), new Unknown(100, 2, 'noise')];
      $WatchMethod = $HealthSvc->Methods['Watch'];
      $watchEmitted = 0;
      $Unsub = ($WatchMethod->Handler)($WatchReq, static function (CheckResponse $Update) use (&$watchEmitted): void {
         $watchEmitted++;
      });
      $watchUnknownsCleared = $WatchReq->Unknowns === [] && $watchEmitted === 1;
      if ($Unsub instanceof Closure) {
         $Unsub();
      }

      // SEC-H1 + R2-S3 + R3-S3 + L3-L6 + L3-T5 + L3-T6: Reader::weigh() accounts for payload strings,
      // Unknown entries & string payloads, declared property table width (60-field Message), exact HashTable
      // sizing for small maps & packed lists, and string map keys; Reader::retain() keeps non-empty holds > 0
      $WeighMethod = new ReflectionMethod(Reader::class, 'weigh');
      $HeavyMsg = new EchoRequest;
      $HeavyMsg->text = str_repeat('Z', 1_048_576);
      $heavyWeight = (int) $WeighMethod->invoke(null, $HeavyMsg);
      $UnknownsMsg = new CheckRequest;
      for ($u = 0; $u < 1_000; $u++) {
         $UnknownsMsg->Unknowns[] = new Unknown(50 + $u, 0, $u);
      }
      $unknownsWeight = (int) $WeighMethod->invoke(null, $UnknownsMsg);
      $UnknownPayloadMsg = new CheckRequest;
      $UnknownPayloadMsg->Unknowns[] = new Unknown(77, 2, str_repeat('U', 65_536));
      $unknownPayloadWeight = (int) $WeighMethod->invoke(null, $UnknownPayloadMsg);
      $WideMsg = new class extends Message {
         public int $f01 = 0; public int $f02 = 0; public int $f03 = 0; public int $f04 = 0; public int $f05 = 0;
         public int $f06 = 0; public int $f07 = 0; public int $f08 = 0; public int $f09 = 0; public int $f10 = 0;
         public int $f11 = 0; public int $f12 = 0; public int $f13 = 0; public int $f14 = 0; public int $f15 = 0;
         public int $f16 = 0; public int $f17 = 0; public int $f18 = 0; public int $f19 = 0; public int $f20 = 0;
         public int $f21 = 0; public int $f22 = 0; public int $f23 = 0; public int $f24 = 0; public int $f25 = 0;
         public int $f26 = 0; public int $f27 = 0; public int $f28 = 0; public int $f29 = 0; public int $f30 = 0;
         public int $f31 = 0; public int $f32 = 0; public int $f33 = 0; public int $f34 = 0; public int $f35 = 0;
         public int $f36 = 0; public int $f37 = 0; public int $f38 = 0; public int $f39 = 0; public int $f40 = 0;
         public int $f41 = 0; public int $f42 = 0; public int $f43 = 0; public int $f44 = 0; public int $f45 = 0;
         public int $f46 = 0; public int $f47 = 0; public int $f48 = 0; public int $f49 = 0; public int $f50 = 0;
         public int $f51 = 0; public int $f52 = 0; public int $f53 = 0; public int $f54 = 0; public int $f55 = 0;
         public int $f56 = 0; public int $f57 = 0; public int $f58 = 0; public int $f59 = 0; public int $f60 = 0;
      };
      $wideWeight = (int) $WeighMethod->invoke(null, $WideMsg);
      $PackedIntsMsg = new class extends Message {
         /** @var array<int,int> */
         public array $nums = [];
      };
      for ($n = 0; $n < 2_000; $n++) {
         $PackedIntsMsg->nums[] = $n;
      }
      $packedIntsWeight = (int) $WeighMethod->invoke(null, $PackedIntsMsg);
      // R3-S3 + L3-T6: 1-entry map charges 8-slot HashTable (>= 320 B) and string map keys are weighed
      $SmallMapMsg = new class extends Message {
         /** @var array<string,int> */
         public array $map = ['k' => 1];
      };
      $smallMapWeight = (int) $WeighMethod->invoke(null, $SmallMapMsg);
      $BigKeyMapMsg = new class extends Message {
         /** @var array<string,int> */
         public array $map = [];
      };
      $BigKeyMapMsg->map[str_repeat('K', 65_536)] = 1;
      $bigKeyMapWeight = (int) $WeighMethod->invoke(null, $BigKeyMapMsg);
      // L3-T5: Reader::retain() keeps non-empty message charged on Shares::Inbound
      $RetainReq = new Request;
      $RetainReader = new Reader($RetainReq, new Context($RetainReq), EchoRequest::class, 4096);
      $RetainMsg = new EchoRequest;
      $RetainMsg->text = str_repeat('R', 4096);
      $inBeforeRetain = Buffers::measure(Shares::Inbound);
      $retainAccepted = $RetainReader->retain($RetainMsg);
      $inDuringRetain = Buffers::measure(Shares::Inbound);
      $RetainReader->release();
      $inAfterRetainRelease = Buffers::measure(Shares::Inbound);
      $retainStaysCharged = $retainAccepted
         && ($inDuringRetain - $inBeforeRetain) >= 4096
         && $inAfterRetainRelease === $inBeforeRetain;

      // COR-L8 + T4 + L3-L7: All 3 unexpected Throwable sites (fastUnary, contextful execute, deferred stream)
      // notify Throwables::$reporters, contain throwing reporters, AND strip internal secret markers from grpc-message!
      $savedReporters = Throwables::$reporters;
      $reported = [];
      $marker = 'SECRET_INTERNAL_MARKER_T4_CORL8';
      try {
         Throwables::$reporters = [
            static function (Throwable $T, array $ctx): void {
               throw new RuntimeException('REPORTER_CRASH_L7');
            },
            static function (Throwable $T, array $ctx) use (&$reported): void {
               $reported[] = [
                  'msg' => $T->getMessage(),
                  'interface' => $ctx['interface'] ?? '',
                  'URI' => $ctx['URI'] ?? '',
               ];
            },
         ];

         $ErrSvc = new Service('err.Test');
         $ErrSvc->bind(
            name: 'FastBoom',
            Call: Calls::Unary,
            request: EchoRequest::class,
            response: EchoReply::class,
            Handler: static function (EchoRequest $Req) use ($marker): EchoReply {
               throw new RuntimeException($marker);
            },
         );
         $ErrSvc->bind(
            name: 'CtxBoom',
            Call: Calls::Unary,
            request: EchoRequest::class,
            response: EchoReply::class,
            Handler: static function (EchoRequest $Req, GRPC\Context $Ctx) use ($marker): EchoReply {
               throw new RuntimeException($marker);
            },
         );
         $ErrSvc->bind(
            name: 'StreamBoom',
            Call: Calls::ServerStream,
            request: EchoRequest::class,
            response: EchoReply::class,
            Handler: static function (EchoRequest $Req, GRPC\Writer $W) use ($marker): void {
               throw new RuntimeException($marker);
            },
         );
         $ErrRouter = new GRPC($ErrSvc);
         $echoPayload = Wire::pack(Protobuf::encode(new EchoRequest));

         $URIProp = new ReflectionProperty(Request::class, 'URI');
         $makeReq = static function (string $URI) use ($echoPayload, $URIProp): Request {
            $Req = new Request;
            $Req->stream = 1;
            $Req->method = 'POST';
            $URIProp->setValue($Req, $URI);
            $Req->Header->adopt(['content-type' => 'application/grpc']);
            $Req->Body->raw = $echoPayload;

            return $Req;
         };

         $ResFast = $ErrRouter($makeReq('/err.Test/FastBoom'), new Response);
         $ResCtx = $ErrRouter($makeReq('/err.Test/CtxBoom'), new Response);

         // Live 1-worker subprocess proves:
         //  - R2-S2: 25 idle Health/Watch streams with 1,800 Unknowns each shrink Shares::Inbound via retain()
         //           so a subsequent 256 KiB HTTP upload succeeds with 200 (never 413);
         //  - R2-S1: gzipped 1 MiB ClientStream (no END_STREAM), timed Unary, and ServerStream are ALL bounded
         //           by Shares::Inbound (grpc-status: 8) without killing the 64M worker;
         //  - T4/COR-L8: deferred stream Throwable notification + wire sanitization;
         //  - L3-L8: recursive cleanup leaves no temp directory behind.
         $secH1SubCode = <<<'PHP'
$port = (int) $argv[1];
$log = $argv[2];
$storage = $argv[3];
$_SERVER['SCRIPT_FILENAME'] = '';
define('BOOTGLY_STORAGE_BASE', $storage);
require __AUTOBOOT__;
require __FIXTURES__;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Delay;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Projects\Project;
use Bootgly\API\RPC\GRPC as CoreGRPC;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\EchoReply;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\EchoRequest;

define('BOOTGLY_PROJECT', new Project(name: 'SecH1Test', boot: static function (): void {}, exportable: false));

Throwables::$reporters = [
   static function (Throwable $T, array $ctx) use ($log): void {
      file_put_contents($log, ($ctx['URI'] ?? '') . '|' . $T->getMessage() . "\n", FILE_APPEND);
   },
];

TCP_Server_CLI::$maxWorkerPendingBytes = 8_388_608; // 8 MiB worker budget -> 4 MiB Shares::Inbound

$Health = new Health;
$Health->set('app', Statuses::Serving);

$Svc = new Service('sech1.Test');
$Svc->bind('Hold', Calls::ServerStream, EchoRequest::class, EchoReply::class, static function (EchoRequest $Req, GRPC\Writer $W): void {
   $R = new EchoReply;
   $R->text = (string) strlen($Req->text);
   $W->send($R);
   Response::pause(new Delay(6));
});
$Svc->bind('HoldClient', Calls::ClientStream, EchoRequest::class, EchoReply::class, static function (Reader $Reader): EchoReply {
   $total = 0;
   while (($Msg = $Reader->receive()) !== null) {
      $total += strlen($Msg->text);
   }
   $R = new EchoReply;
   $R->text = (string) $total;
   return $R;
});
$Svc->bind('HoldAbortClient', Calls::ClientStream, EchoRequest::class, EchoReply::class, static function (Reader $Reader): EchoReply {
   $Msg = null;
   try {
      while (($Next = $Reader->receive()) !== null) {
         $Msg = $Next;
      }
   }
   finally {
      if ($Msg !== null) {
         Response::pause(new Delay(6));
      }
   }
   $R = new EchoReply;
   $R->text = (string) strlen($Msg?->text ?? '');
   return $R;
});
$Svc->bind('HoldUnary', Calls::Unary, EchoRequest::class, EchoReply::class, static function (EchoRequest $Req, Context $Ctx): EchoReply {
   Response::pause(new Delay(6));
   $R = new EchoReply;
   $R->text = (string) strlen($Req->text);
   return $R;
});
$Svc->bind('HoldDeferUnary', Calls::Unary, EchoRequest::class, EchoReply::class, static function (EchoRequest $Req): EchoReply {
   Response::pause(new Delay(6));
   $R = new EchoReply;
   $R->text = (string) strlen($Req->text);
   return $R;
});
$Svc->bind('ProbeDeferUnary', Calls::Unary, EchoRequest::class, EchoReply::class, static function (EchoRequest $Req): EchoReply {
   $R = new EchoReply;
   $R->text = (string) Buffers::measure(Shares::Inbound);
   return $R;
});
$Svc->bind('Boom', Calls::ServerStream, EchoRequest::class, EchoReply::class, static function (EchoRequest $Req, GRPC\Writer $W): void {
   throw new RuntimeException('SECRET_STREAM_MARKER_999');
});
$Svc->bind('Ping', Calls::Unary, EchoRequest::class, EchoReply::class, static function (EchoRequest $Req): EchoReply {
   $R = new EchoReply;
   $R->text = 'pong:' . getmypid();
   return $R;
});
$Grpc = new GRPC([$Svc, CoreGRPC::serve($Health)]);
$Server = new HTTP_Server_CLI(Mode: Modes::Foreground);
$Server->configure(new Configs(host: '127.0.0.1', port: $port, workers: 1, protocols: Protocols::HTTP2));
$Server->on(Events::RequestReceived, static function ($Req, $Res, $Router) use ($Grpc): Generator {
   yield $Router->route('/upload', static function ($Request, $Response) {
      return $Response(code: 200, body: (string) strlen($Request->Body->raw));
   }, 'POST');
   foreach ($Grpc->export() as $entry) {
      if ($entry['route'] === '/sech1.Test/HoldDeferUnary' || $entry['route'] === '/sech1.Test/ProbeDeferUnary') {
         $entry['handler'] = static function ($Request, $Response) use ($Grpc) {
            return $Response->defer(static function ($Response, $Request) use ($Grpc): void {
               $Grpc($Request, $Response);
            });
         };
      }
      if ($entry['route'] === '/grpc.health.v1.Health/Watch') {
         $entry['stream'] = true;
      }
      yield $Router->route(...$entry);
   }
});
$Server->start();
PHP;
         $secH1Root = sys_get_temp_dir() . '/bootgly-sech1-' . getmypid() . '-' . bin2hex(random_bytes(4));
         mkdir("{$secH1Root}/storage", 0700, true);
         $secH1Script = "{$secH1Root}/srv.php";
         $secH1Log = "{$secH1Root}/notify.log";
         file_put_contents(
            $secH1Script,
            "<?php\n" . str_replace(
               ['__AUTOBOOT__', '__FIXTURES__'],
               [var_export(BOOTGLY_ROOT_DIR . 'autoboot.php', true), var_export(__DIR__ . '/fixtures.php', true)],
               $secH1SubCode
            )
         );

         $tmpSock = @stream_socket_server('tcp://127.0.0.1:0');
         $secPort = 0;
         if (is_resource($tmpSock)) {
            $sn = (string) stream_socket_get_name($tmpSock, false);
            fclose($tmpSock);
            $secPort = (int) substr($sn, (int) strrpos($sn, ':') + 1);
         }

         $secH1WatchNoStarve = false;
         $secH1WatchStreamNoEndNoStarve = false;
         $secH1ClientStreamBounded = false;
         $secH1AbortFinallyBounded = false;
         $secH1TimedUnaryBounded = false;
         $secH1DeferUnaryBounded = false;
         $secH1BudgetBounded = false;
         $secH1StreamBoomSanitized = false;
         $secH1StreamBoomNotified = false;
         $secH1WorkerAlive = false;
         $secProc = null;
         $secPipes = [];
         try {
            if ($secPort > 0) {
               $secProc = proc_open(
                  [PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'opcache.jit=0', $secH1Script, (string) $secPort, $secH1Log, "{$secH1Root}/storage"],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $secPipes,
                  BOOTGLY_ROOT_DIR
               );
               if (is_resource($secProc)) {
                  $dl = microtime(true) + 6.0;
                  while (microtime(true) < $dl) {
                     $p = @stream_socket_client("tcp://127.0.0.1:{$secPort}", $e1, $e2, 0.2);
                     if (is_resource($p)) {
                        fclose($p);
                        break;
                     }
                     usleep(30_000);
                  }

                  $C = Harness::connect($secPort, false);
                  // First check stream Boom (T4 + COR-L8 deferred stream path)
                  $rBoom = Harness::call($C, 1, '/sech1.Test/Boom', $echoPayload);
                  $boomMsg = (string) ($rBoom['headers']['grpc-message'] ?? '');
                  $secH1StreamBoomSanitized = ($rBoom['headers']['grpc-status'] ?? '') === '13'
                     && str_contains($boomMsg, 'SECRET_STREAM_MARKER_999') === false
                     && str_contains($boomMsg, '.php') === false;

                  // R2-S2: 25 idle Health/Watch streams with 1,800 2-byte Unknowns each (~3.6 KiB wire, ~207 KiB pre-retain
                  // -> 5.17 MiB > 4 MiB Shares::Inbound before fix!) MUST shrink immediately via retain() so a 256 KiB
                  // POST /upload returns 200 instead of 413!
                  $watchUnknownBytes = "\x0a\x03app" . str_repeat("\x10\x01", 1_800);
                  $watchUnknownFrame = Wire::pack($watchUnknownBytes);
                  $hWatch = HPACK::encode([
                     [':method', 'POST'],
                     [':scheme', 'http'],
                     [':path', '/grpc.health.v1.Health/Watch'],
                     [':authority', "127.0.0.1:{$secPort}"],
                     ['content-type', 'application/grpc'],
                  ]);
                  $watchSids = [];
                  $watchDataCount = 0;
                  for ($w = 0; $w < 25; $w++) {
                     $sid = 3 + ($w * 2);
                     $watchSids[] = $sid;
                     $C->send(
                        Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hWatch)
                        . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $watchUnknownFrame)
                     );
                     $wDl = microtime(true) + 2.0;
                     while (microtime(true) < $wDl) {
                        $fr = $C->frame($wDl - microtime(true));
                        if ($fr === null) {
                           break;
                        }
                        if ($fr['stream'] === $sid && $fr['type'] === HTTP2::FRAME_DATA) {
                           $watchDataCount++;
                           break;
                        }
                     }
                  }

                  // Upload 256 KiB while all 25 watchers remain parked open
                  $uploadSid = 55;
                  $uploadBody = str_repeat('U', 262_144);
                  $hUpload = HPACK::encode([
                     [':method', 'POST'],
                     [':scheme', 'http'],
                     [':path', '/upload'],
                     [':authority', "127.0.0.1:{$secPort}"],
                     ['content-type', 'application/octet-stream'],
                     ['content-length', '262144'],
                  ]);
                  $C->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $uploadSid, $hUpload));
                  for ($uOff = 0; $uOff < 262_144; $uOff += 16_384) {
                     $isLast = ($uOff + 16_384) >= 262_144;
                     $C->send(Frame::pack(
                        HTTP2::FRAME_DATA,
                        $isLast ? HTTP2::FLAG_END_STREAM : 0,
                        $uploadSid,
                        substr($uploadBody, $uOff, 16_384)
                     ));
                  }
                  $rUpload = Harness::collect($C, $uploadSid, 3.0);
                  $secH1WatchNoStarve = $watchDataCount === 25
                     && ($rUpload['headers'][':status'] ?? '') === '200'
                     && $rUpload['data'] === '262144';

                  // Reset all 25 parked Watch streams cleanly
                  $watchRsts = '';
                  foreach ($watchSids as $wsid) {
                     $watchRsts .= Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $wsid, pack('N', Errors::Cancel->value));
                  }
                  $C->send($watchRsts);
                  usleep(30_000);

                  // R3-S4: 25 stream:true Health/Watch streams with 1,800 Unknowns each and NO END_STREAM
                  // MUST drop Unknowns and shrink reservation before blocking on the 2nd receive()
                  $watchNoEndSids = [];
                  $watchNoEndBatch = '';
                  for ($w = 0; $w < 25; $w++) {
                     $sid = 161 + ($w * 2);
                     $watchNoEndSids[] = $sid;
                     $watchNoEndBatch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hWatch)
                        . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, $watchUnknownFrame);
                  }
                  $C->send($watchNoEndBatch);
                  usleep(40_000);
                  $uploadSid2 = 215;
                  $C->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $uploadSid2, $hUpload));
                  for ($uOff = 0; $uOff < 262_144; $uOff += 16_384) {
                     $isLast = ($uOff + 16_384) >= 262_144;
                     $C->send(Frame::pack(
                        HTTP2::FRAME_DATA,
                        $isLast ? HTTP2::FLAG_END_STREAM : 0,
                        $uploadSid2,
                        substr($uploadBody, $uOff, 16_384)
                     ));
                  }
                  $rUpload2 = Harness::collect($C, $uploadSid2, 3.0);
                  $secH1WatchStreamNoEndNoStarve = ($rUpload2['headers'][':status'] ?? '') === '200'
                     && $rUpload2['data'] === '262144';
                  $C->close();
                  usleep(40_000);

                  // R2-S1, R3-S1, R3-S2 & SEC-H1/L3-T4: gzipped 1.4 MiB bombs (~1.5 KiB wire each) across
                  // ClientStream (no END_STREAM), ClientStream abort + suspending finally (R3-S2),
                  // timed Unary, deferred-middleware buffered Unary without grpc-timeout (R3-S1),
                  // AND ServerStream (L3-T4: exactly <= 2 fit in 4 MiB Shares::Inbound, >= 8 rejected)!
                  // Use a fresh connection per burst so closing idle streams never trips HTTP/2 Rapid-Reset limits.
                  if (function_exists('gzencode') && function_exists('inflate_init')) {
                     $HoldReq = new EchoRequest;
                     $HoldReq->text = str_repeat('A', 1_400_000);
                     $gz1M = (string) gzencode(Protobuf::encode($HoldReq), 9);
                     $holdFrame = "\x01" . pack('N', strlen($gz1M)) . $gz1M;

                     // (a) R2-S1: ClientStream WITHOUT END_STREAM
                     $CBomb = Harness::connect($secPort, false);
                     $hHoldClient = HPACK::encode([
                        [':method', 'POST'],
                        [':scheme', 'http'],
                        [':path', '/sech1.Test/HoldClient'],
                        [':authority', "127.0.0.1:{$secPort}"],
                        ['content-type', 'application/grpc'],
                        ['grpc-encoding', 'gzip'],
                     ]);
                     $csBatch = '';
                     $csSids = [];
                     for ($k = 0; $k < 10; $k++) {
                        $sid = 1 + ($k * 2);
                        $csSids[] = $sid;
                        $csBatch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hHoldClient)
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, $holdFrame);
                     }
                     $CBomb->send($csBatch);
                     $csExhausted = 0;
                     $csDl = microtime(true) + 3.0;
                     while ($csExhausted < 8 && microtime(true) < $csDl) {
                        $fr = $CBomb->frame($csDl - microtime(true));
                        if ($fr === null) {
                           break;
                        }
                        if ($fr['type'] === HTTP2::FRAME_HEADERS && in_array($fr['stream'], $csSids, true)) {
                           $hm = Harness::decode($fr['payload']);
                           if (($hm['grpc-status'] ?? '') === '8') {
                              $csExhausted++;
                           }
                        }
                     }
                     $secH1ClientStreamBounded = $csExhausted >= 8;
                     $CBomb->close();
                     usleep(40_000);

                     // (a2) R3-S2: ClientStream 1.4 MiB gzip frame + malformed 2nd frame while handler suspends in finally
                     $CBomb = Harness::connect($secPort, false);
                     $hHoldAbort = HPACK::encode([
                        [':method', 'POST'],
                        [':scheme', 'http'],
                        [':path', '/sech1.Test/HoldAbortClient'],
                        [':authority', "127.0.0.1:{$secPort}"],
                        ['content-type', 'application/grpc'],
                        ['grpc-encoding', 'gzip'],
                     ]);
                     $badSecondFrame = "\x00\x00\x00\x00\x04\xFF\xFF"; // incomplete frame at END_STREAM -> abort()
                     $abBatch = '';
                     $abSids = [];
                     for ($k = 0; $k < 10; $k++) {
                        $sid = 1 + ($k * 2);
                        $abSids[] = $sid;
                        $abBatch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hHoldAbort)
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $holdFrame . $badSecondFrame);
                     }
                     $CBomb->send($abBatch);
                     $abExhausted = 0;
                     $abDl = microtime(true) + 3.0;
                     while ($abExhausted < 8 && microtime(true) < $abDl) {
                        $fr = $CBomb->frame($abDl - microtime(true));
                        if ($fr === null) {
                           break;
                        }
                        if ($fr['type'] === HTTP2::FRAME_HEADERS && in_array($fr['stream'], $abSids, true)) {
                           $hm = Harness::decode($fr['payload']);
                           if (($hm['grpc-status'] ?? '') === '8') {
                              $abExhausted++;
                           }
                        }
                     }
                     $secH1AbortFinallyBounded = $abExhausted >= 8;
                     $CBomb->close();
                     usleep(40_000);

                     // (b) R2-S1: Timed Unary (grpc-timeout: 10S + suspending handler)
                     $CBomb = Harness::connect($secPort, false);
                     $hHoldUnary = HPACK::encode([
                        [':method', 'POST'],
                        [':scheme', 'http'],
                        [':path', '/sech1.Test/HoldUnary'],
                        [':authority', "127.0.0.1:{$secPort}"],
                        ['content-type', 'application/grpc'],
                        ['grpc-encoding', 'gzip'],
                        ['grpc-timeout', '10S'],
                     ]);
                     $unBatch = '';
                     $unSids = [];
                     for ($k = 0; $k < 10; $k++) {
                        $sid = 1 + ($k * 2);
                        $unSids[] = $sid;
                        $unBatch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hHoldUnary)
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $holdFrame);
                     }
                     $CBomb->send($unBatch);
                     $unExhausted = 0;
                     $unDl = microtime(true) + 3.0;
                     while ($unExhausted < 8 && microtime(true) < $unDl) {
                        $fr = $CBomb->frame($unDl - microtime(true));
                        if ($fr === null) {
                           break;
                        }
                        if ($fr['type'] === HTTP2::FRAME_HEADERS && in_array($fr['stream'], $unSids, true)) {
                           $hm = Harness::decode($fr['payload']);
                           if (($hm['grpc-status'] ?? '') === '8') {
                              $unExhausted++;
                           }
                        }
                     }
                     $secH1TimedUnaryBounded = $unExhausted >= 8;
                     $CBomb->close();
                     usleep(40_000);

                     // (b2) R3-S1: Buffered Unary without grpc-timeout invoked inside deferred middleware ($Response->defer)
                     $CBomb = Harness::connect($secPort, false);
                     $hHoldDefer = HPACK::encode([
                        [':method', 'POST'],
                        [':scheme', 'http'],
                        [':path', '/sech1.Test/HoldDeferUnary'],
                        [':authority', "127.0.0.1:{$secPort}"],
                        ['content-type', 'application/grpc'],
                        ['grpc-encoding', 'gzip'],
                     ]);
                     $dfBatch = '';
                     $dfSids = [];
                     for ($k = 0; $k < 10; $k++) {
                        $sid = 1 + ($k * 2);
                        $dfSids[] = $sid;
                        $dfBatch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hHoldDefer)
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $holdFrame);
                     }
                     $CBomb->send($dfBatch);
                     $dfExhausted = 0;
                     $dfDl = microtime(true) + 3.0;
                     while ($dfExhausted < 8 && microtime(true) < $dfDl) {
                        $fr = $CBomb->frame($dfDl - microtime(true));
                        if ($fr === null) {
                           break;
                        }
                        if ($fr['type'] === HTTP2::FRAME_HEADERS && in_array($fr['stream'], $dfSids, true)) {
                           $hm = Harness::decode($fr['payload']);
                           if (($hm['grpc-status'] ?? '') === '8') {
                              $dfExhausted++;
                           }
                        }
                     }
                     $secH1DeferUnaryBounded = $dfExhausted >= 8;
                     $CBomb->close();
                     usleep(40_000);

                     // Pin step 5 (uncompressed fastUnary) Fiber guard inside $Response->defer():
                     // 500 2-byte Unknowns = ~1 KiB wire vs ~56 KiB decoded in Reader::$Retained
                     $CProbe = Harness::connect($secPort, false);
                     $rProbeBase = Harness::call($CProbe, 1, '/sech1.Test/ProbeDeferUnary', $echoPayload);
                     $rProbeUnk = Harness::call($CProbe, 3, '/sech1.Test/ProbeDeferUnary', Wire::pack(str_repeat("\x98\x06\x01", 500)));
                     $probeBaseBytes = (int) Protobuf::decode(Wire::unpack($rProbeBase['data']), EchoReply::class)->text;
                     $probeUnkBytes = (int) Protobuf::decode(Wire::unpack($rProbeUnk['data']), EchoReply::class)->text;
                     $secH1DeferUnaryBounded = $secH1DeferUnaryBounded
                        && ($probeUnkBytes - $probeBaseBytes) >= 50_000;
                     $CProbe->close();
                     usleep(20_000);

                     // (c) SEC-H1 + L3-T4: ServerStream (10 gzipped 1.4 MiB Hold requests -> <= 2 fit in 4 MiB Shares::Inbound, >= 8 rejected)
                     $CBomb = Harness::connect($secPort, false);
                     $openedHold = 0;
                     $exhaustedHold = 0;
                     $hHold = HPACK::encode([
                        [':method', 'POST'],
                        [':scheme', 'http'],
                        [':path', '/sech1.Test/Hold'],
                        [':authority', "127.0.0.1:{$secPort}"],
                        ['content-type', 'application/grpc'],
                        ['grpc-encoding', 'gzip'],
                     ]);
                     $holdBatch = '';
                     $holdSids = [];
                     for ($k = 0; $k < 10; $k++) {
                        $sid = 1 + ($k * 2);
                        $holdSids[] = $sid;
                        $holdBatch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $hHold)
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $holdFrame);
                     }
                     $CBomb->send($holdBatch);
                     $holdSeen = [];
                     $waitDl = microtime(true) + 3.0;
                     while (count($holdSeen) < 10 && microtime(true) < $waitDl) {
                        $fr = $CBomb->frame($waitDl - microtime(true));
                        if ($fr === null) {
                           break;
                        }
                        $fsid = $fr['stream'];
                        if (in_array($fsid, $holdSids, true) === false || isSet($holdSeen[$fsid])) {
                           continue;
                        }
                        if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                           $hm = Harness::decode($fr['payload']);
                           if (($hm['grpc-status'] ?? '') === '8') {
                              $holdSeen[$fsid] = true;
                              $exhaustedHold++;
                           }
                        }
                        else if ($fr['type'] === HTTP2::FRAME_DATA) {
                           $holdSeen[$fsid] = true;
                           $openedHold++;
                        }
                     }
                     $secH1BudgetBounded = $openedHold >= 1 && $openedHold <= 2 && $exhaustedHold >= 8;
                     $CBomb->close();
                     usleep(40_000);
                  }
                  else {
                     $secH1ClientStreamBounded = true;
                     $secH1AbortFinallyBounded = true;
                     $secH1TimedUnaryBounded = true;
                     $secH1DeferUnaryBounded = true;
                     $secH1BudgetBounded = true;
                  }

                  // Worker must still be alive and answer Ping
                  $CPing = Harness::connect($secPort, false);
                  $rPing = Harness::call($CPing, 1, '/sech1.Test/Ping', $echoPayload);
                  $secH1WorkerAlive = ($rPing['trailers']['grpc-status'] ?? '') === '0';
                  $CPing->close();

                  usleep(30_000);
                  $logText = is_file($secH1Log) ? (string) file_get_contents($secH1Log) : '';
                  $secH1StreamBoomNotified = str_contains($logText, '/sech1.Test/Boom|SECRET_STREAM_MARKER_999');
               }
            }
         }
         finally {
            if (is_resource($secProc)) {
               @proc_terminate($secProc, SIGKILL);
               foreach ($secPipes as $p) {
                  if (is_resource($p)) {
                     @fclose($p);
                  }
               }
               @proc_close($secProc);
            }
            if (is_dir($secH1Root)) {
               $Iterator = new RecursiveIteratorIterator(
                  new RecursiveDirectoryIterator($secH1Root, FilesystemIterator::SKIP_DOTS),
                  RecursiveIteratorIterator::CHILD_FIRST
               );
               foreach ($Iterator as $Entry) {
                  if ($Entry instanceof SplFileInfo) {
                     if ($Entry->isDir()) {
                        @rmdir($Entry->getPathname());
                     }
                     else {
                        @unlink($Entry->getPathname());
                     }
                  }
               }
               @rmdir($secH1Root);
            }
         }
         $secH1Cleaned = is_dir($secH1Root) === false;
      }
      finally {
         Throwables::$reporters = $savedReporters;
      }

      yield new Assertion(
         description: 'SEC-H1 + R2/R3-S1..S4 + COR-L8 + T4 + L3-T4..T6 + L3-L6..L8: Health 4 KiB cap & Watch retain() no-starve (incl. stream:true no-END_STREAM), Reader::weigh() property/HashTable/map-key/Unknown bytes, ClientStream/abort-finally/Unary/deferred-Unary/ServerStream Shares::Inbound bounds, throwing reporter containment & clean temp teardown'
      )
         ->expect([
            ($healthCheck5k['headers']['grpc-status'] ?? '') === '8',
            ($healthWatch5k['headers']['grpc-status'] ?? '') === '8',
            $healthGzipWatch5kOk,
            $watchUnknownsCleared,
            $heavyWeight >= 1_048_576,
            $unknownsWeight >= 100_000,
            $unknownPayloadWeight >= 65_536,
            $wideWeight >= 1_000,
            $packedIntsWeight >= 32_000 && $packedIntsWeight <= 45_000,
            $smallMapWeight >= 500,
            $bigKeyMapWeight >= 65_536,
            $retainStaysCharged,
            $secH1WatchNoStarve,
            $secH1WatchStreamNoEndNoStarve,
            $secH1ClientStreamBounded,
            $secH1AbortFinallyBounded,
            $secH1TimedUnaryBounded,
            $secH1DeferUnaryBounded,
            $secH1BudgetBounded,
            $secH1WorkerAlive,
            $secH1Cleaned,
            ($ResFast->trailers['grpc-status'] ?? '') === '13'
               && str_contains((string) ($ResFast->trailers['grpc-message'] ?? ''), $marker) === false
               && str_contains((string) ($ResFast->trailers['grpc-message'] ?? ''), 'REPORTER_CRASH_L7') === false
               && str_contains((string) ($ResFast->trailers['grpc-message'] ?? ''), '.php') === false,
            ($ResCtx->trailers['grpc-status'] ?? '') === '13'
               && str_contains((string) ($ResCtx->trailers['grpc-message'] ?? ''), $marker) === false
               && str_contains((string) ($ResCtx->trailers['grpc-message'] ?? ''), 'REPORTER_CRASH_L7') === false
               && str_contains((string) ($ResCtx->trailers['grpc-message'] ?? ''), '.php') === false,
            $secH1StreamBoomSanitized,
            count($reported) === 2
               && $reported[0] === ['msg' => $marker, 'interface' => 'WPI', 'URI' => '/err.Test/FastBoom']
               && $reported[1] === ['msg' => $marker, 'interface' => 'WPI', 'URI' => '/err.Test/CtxBoom'],
            $secH1StreamBoomNotified,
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
         ])
         ->assert();
   })
);
