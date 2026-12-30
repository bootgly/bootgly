<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\tests;


use const BOOTGLY_ROOT_DIR;
use function base64_encode;
use function count;
use function define;
use function defined;
use function is_array;
use function is_int;
use function is_numeric;
use function is_object;
use function json_decode;
use function json_encode;
use function max;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function sha1;
use function str_contains;
use function str_repeat;
use function strlen;
use function usleep;
use function var_dump;
use Countable;
use Generator;
use ReflectionObject;
use ReflectionProperty;
use RuntimeException;

use const Bootgly\WPI;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\RPC\GRPC\Calls;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Service;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Context;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\ChunkRequest;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\ChunkSummary;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\EchoReply;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\EchoRequest;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\Harness;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\SumReply;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests\SumRequest;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Writer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\ETag;


require_once __DIR__ . '/../../../tests/HTTP2/Client.php';
require_once __DIR__ . '/fixtures.php';


return new Suite(
   // * Config
   autoBoot: function (Suite|null $Suite = null): true {
      Display::show(Display::NONE);

      $savedContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $oldDecoders = TCP_Server_CLI::$Decoders;
      $OldProtocols = TCP_Server_CLI::$Protocols;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $OldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldHealths = HTTP_Server_CLI::$healths;
      $oldPorts = HTTP_Server_CLI::$ports;
      $OldEncoder = HTTP_Server_CLI::$Encoder ?? null;

      if (defined('BOOTGLY_PROJECT') === false) {
         $projectFile = BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/fixtures/demo_project.php';
         $TestProject = require $projectFile;
         define('BOOTGLY_PROJECT', $TestProject);
      }

      $TLS = [
         'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
         'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
         'verify_peer' => false,
      ];

      // @ Boot ONE HTTP_Server_CLI (1 worker for deterministic metrics & Health state)
      //   serving 3 simultaneous listeners:
      //   8117: Protocols::Auto (cleartext h2c + HTTP/1.1 REST coexistence & 426 test)
      //   8118: Protocols::Auto + TLS (ALPN h2 + HTTP/1.1)
      //   8119: Protocols::HTTP2 (dedicated cleartext h2c-only listener)
      $HTTP_Server_CLI = new HTTP_Server_CLI(Mode: Modes::Test);
      $HTTP_Server_CLI->configure(new Configs(
         host: '127.0.0.1',
         port: Harness::PORT_AUTO,
         workers: 1,
         protocols: Protocols::Auto,
         health: '/health',
         Listeners: [
            new Listener(
               port: Harness::PORT_TLS,
               secure: $TLS,
               protocols: Protocols::Auto,
            ),
            new Listener(
               port: Harness::PORT_H2_ONLY,
               protocols: Protocols::HTTP2,
            ),
         ],
      ));

      $Health = new Health(Statuses::Serving);
      $Health->set('app.NotReady', Statuses::NotServing);

      $cancelStats = [
         'started' => 0,
         'finally' => 0,
         'cancelled' => 0,
      ];
      $streamStats = [
         'emitted' => 0,
         'defaultEmitted' => 0,
      ];

      // # Build benchmark + full-cardinality test service
      $Service = new Service('benchmark.BenchmarkService');

      // 1-param unary (hits zero-Fiber D6 fast path with zero Context allocation)
      $Service->bind(
         name: 'GetSum',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): SumReply {
            if ($Request->a === -999 && $Request->b === -999) {
               throw new Status(Codes::Ok, 'bogus-ok');
            }
            $Reply = new SumReply;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
      );

      // 1-param sync slow unary (exercises zero-Fiber `$fastUnary` inline `grpc-timeout` post-call check)
      $Service->bind(
         name: 'FastSlowUnary',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request): EchoReply {
            if ($Request->delay > 0) {
               usleep($Request->delay * 1000);
            }
            $Reply = new EchoReply;
            $Reply->text = "fast:{$Request->text}";
            $Reply->index = $Request->delay;

            return $Reply;
         },
      );

      // 2-param unary exercising ASCII + -bin Metadata (multi-value + empty), numeric key '123',
      // Headers, Trailers, compress, Redactable (var_dump + print_r, decoded AND wire base64)
      $Service->bind(
         name: 'EchoMeta',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context): EchoReply {
            $auth = $Context->Metadata->get('authorization') ?? '';
            $trace = $Context->Metadata->get('x-trace-id') ?? '';
            $bin = $Context->Metadata->get('x-token-bin') ?? '';
            $authBin = $Context->Metadata->get('authorization-bin') ?? '';
            $numKey = $Context->Metadata->get('123') ?? '';
            $rawTokenWire = $Context->Request->headers['x-token-bin'] ?? '';
            $rawAuthBinWire = $Context->Request->headers['authorization-bin'] ?? '';
            $hasExcluded = $Context->Metadata->get('content-type') !== null
               || $Context->Metadata->get('user-agent') !== null
               || $Context->Metadata->get('te') !== null
               || $Context->Metadata->get('host') !== null
               || $Context->Metadata->get('grpc-accept-encoding') !== null;

            // Verify BOTH var_dump($Context) AND print_r($Context, true) redact credentials,
            // decoded -bin values, AND raw wire base64 *-bin headers (`R1-06`)
            ob_start();
            var_dump($Context);
            $dumped = (string) ob_get_clean();
            $printed = print_r($Context, true);
            $checkSafe = static function (string $needle) use ($dumped, $printed): bool {
               return $needle === ''
                  || (str_contains($dumped, $needle) === false && str_contains($printed, $needle) === false);
            };
            $redacted = $checkSafe($auth)
               && $checkSafe($bin)
               && $checkSafe($authBin)
               && $checkSafe(is_array($rawTokenWire) ? (string) ($rawTokenWire[0] ?? '') : (string) $rawTokenWire)
               && $checkSafe(is_array($rawAuthBinWire) ? (string) ($rawAuthBinWire[0] ?? '') : (string) $rawAuthBinWire);

            $Context->Headers->set('x-server-trace', "srv-{$trace}");
            $Context->Headers->add('x-reply-bin', '');
            $Context->Headers->add('x-reply-bin', "\x01\x02\xFE\xFF");
            $Context->Headers->add('x-multi-hdr', 'foo');
            $Context->Headers->add('x-multi-hdr', '');
            $Context->Headers->add('x-multi-hdr', 'bar');
            if ($numKey !== '') {
               $Context->Headers->set('123', "hdr-{$numKey}");
               $Context->Trailers->set('123', "tr-{$numKey}");
            }
            if ($Request->text === 'bad-trailer') {
               $Context->Trailers->set('host', 'forbidden-in-trailer');
            }
            else if ($Request->text === 'huge-ok-trailer') {
               $Context->Trailers->set('x-huge-ok', str_repeat('T', 160_000));
            }
            else {
               $Context->Trailers->set('x-trailer-tag', 'ok-meta');
               $Context->Trailers->add('x-trailer-bin', "\xAA\xBB\xCC");
               $Context->Trailers->add('x-multi-tr', 'one');
               $Context->Trailers->add('x-multi-tr', 'two');
            }

            if ($Request->text === 'compress-me') {
               $Context->compress = true;
            }

            $Reply = new EchoReply;
            $binLen = strlen($bin);
            $exclFlag = $hasExcluded ? '1' : '0';
            $redactFlag = $redacted ? '1' : '0';
            $remFlag = $Context->remaining === null ? 'none' : 'set';
            $Reply->text = "{$Request->text}|auth={$auth}|bin={$binLen}|num={$numKey}|excl={$exclFlag}|redact={$redactFlag}|rem={$remFlag}";
            $Reply->index = $Request->count;

            return $Reply;
         },
      );

      // Timed unary (sleeps for `$Request->delay` ms)
      $Service->bind(
         name: 'SlowUnary',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context): EchoReply {
            if ($Request->delay > 0) {
               WPI->Response->sleep($Request->delay / 1000.0);
            }
            $Reply = new EchoReply;
            $Reply->text = "slept:{$Request->delay}";
            $Reply->index = $Context->remaining === null ? -1 : (int) ($Context->remaining / 1_000_000);

            return $Reply;
         },
      );

      // Error unary (pre-send Status with trailers, details-bin, Status(Ok) throw, huge Trailers-Only, unexpected Throwable)
      $Service->bind(
         name: 'FailUnary',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context): EchoReply {
            if ($Request->text === 'unexpected') {
               throw new RuntimeException('TOP_SECRET_DB_PASSWORD_XYZ');
            }
            if ($Request->text === 'ok-throw') {
               $Context->Trailers->set('x-ctx', 'kept');
               throw new Status(Codes::Ok, 'ok-without-message', new Metadata(['x-ok' => 'yes']));
            }
            if ($Request->text === 'details-bin') {
               $Context->Trailers->set('x-ctx', 'kept');
               $Context->Trailers->set('x-collide', 'from-ctx');
               $Details = Metadata::import([
                  'grpc-status-details-bin' => base64_encode("\x08\x03\x12\x03bad"),
                  'x-collide' => 'from-status',
               ], reserved: true);
               throw new Status(Codes::InvalidArgument, 'rich error', $Details);
            }
            if ($Request->text === 'huge-trailers-only') {
               $Context->Trailers->set('x-huge-pad', str_repeat('H', 160_000));
               throw new Status(Codes::FailedPrecondition, 'huge');
            }
            $Context->Headers->set('x-err-head', 'seen');
            $Context->Trailers->set('x-ctx', 'kept');

            throw new Status(
               Codes::PermissionDenied,
               'access denied',
               new Metadata(['x-why' => 'acl']),
            );
         },
      );

      // Contextful unary with tiny `maxSendSize: 32` to test `execute()` `ProtobufFailure` trailer preservation (`R1-12`)
      $Service->bind(
         name: 'TinyReply',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context): EchoReply {
            $Context->Headers->set('x-tiny-hdr', 'present');
            $Context->Trailers->set('x-proto-tr', 'preserved');
            $Reply = new EchoReply;
            $Reply->text = str_repeat('X', max(1, $Request->count));

            return $Reply;
         },
         maxSendSize: 32,
      );

      // Misbehaving handler returning wrong Message subclass
      $Service->bind(
         name: 'WrongReply',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): EchoReply {
            $Wrong = new EchoReply;
            $Wrong->text = 'wrong';

            return $Wrong;
         },
      );

      // Server-streaming RPC (0-msg, N-msg, backpressure tracking, Writer::__invoke, compress override,
      // wrong type, pre/post unexpected Throwable, pre/post invalid trailer fallback, multi-value initial headers)
      $Service->bind(
         name: 'StreamReplies',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Writer $Writer, Context $Context) use (&$streamStats): void {
            $Context->Headers->set('x-stream-mode', 'server');
            $Context->Headers->add('x-stream-multi', 'one');
            $Context->Headers->add('x-stream-multi', '');
            $Context->Headers->add('x-stream-bin', '');
            $Context->Headers->add('x-stream-bin', "\x09\x0A");

            if ($Request->text === 'unexpected-pre') {
               throw new RuntimeException('STREAM_SECRET_PRE_999');
            }
            if ($Request->text === 'wrong-type') {
               $Wrong = new SumReply;
               $Wrong->result = 1;
               /** @phpstan-ignore argument.type */
               $Writer->send($Wrong);

               return;
            }
            if ($Request->text === 'bad-trailer-pre') {
               $Context->Trailers->set('host', 'forbidden');

               return;
            }

            if ($Request->text === 'big') {
               $streamStats['emitted'] = 0;
            }

            $Context->Trailers->set('x-stream-count', (string) $Request->count);

            for ($i = 1; $i <= $Request->count; $i++) {
               $Reply = new EchoReply;
               $Reply->text = $Request->text === 'big'
                  ? str_repeat('B', 16_384)
                  : "{$Request->text}#{$i}";
               $Reply->index = $i;

               if ($Request->text === 'invoke-writer') {
                  if ($Writer($Reply) === false) {
                     return;
                  }
               }
               else if ($Request->text === 'compress-override') {
                  if ($Writer->send($Reply, compress: $i === 1) === false) {
                     return;
                  }
               }
               else if ($Writer->send($Reply) === false) {
                  return;
               }

               if ($Request->text === 'big') {
                  $streamStats['emitted'] = $i;
               }

               if ($Request->delay > 0 && $i === 2) {
                  WPI->Response->sleep($Request->delay / 1000.0);
               }
               if ($Request->text === 'fail-after-2' && $i === 2) {
                  throw new Status(Codes::Aborted, 'mid-stream fail');
               }
               if ($Request->text === 'unexpected-post' && $i === 1) {
                  throw new RuntimeException('STREAM_SECRET_POST_999');
               }
            }

            if ($Request->text === 'bad-trailer-post') {
               $Context->Trailers->set('host', 'forbidden');
            }
         },
      );

      // Server-streaming RPC with tight `maxSendSize: 32` (`R1-T4` pre-open vs post-open encode limit)
      $Service->bind(
         name: 'TinyStream',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Writer $Writer): void {
            if ($Request->text === 'post-open') {
               $Small = new EchoReply;
               $Small->text = 'ok';
               $Small->index = 1;
               $Writer->send($Small);
            }
            $Oversize = new EchoReply;
            $Oversize->text = str_repeat('Z', 64);
            $Oversize->index = 2;
            $Writer->send($Oversize);
         },
         maxSendSize: 32,
      );

      // Client-streaming RPC with tight 512 B per-method maxReceiveSize (+ Status(Ok) rejection test `R1-13`)
      $Service->bind(
         name: 'SumStream',
         Call: Calls::ClientStream,
         request: ChunkRequest::class,
         response: ChunkSummary::class,
         Handler: static function (Reader $Reader, Context $Context): ChunkSummary {
            $count = 0;
            $bytes = 0;
            $all = '';

            while (($Chunk = $Reader->receive()) !== null) {
               /** @var ChunkRequest $Chunk */
               if ($Chunk->data === 'ok-throw') {
                  throw new Status(Codes::Ok, 'no-summary');
               }
               if ($Chunk->data === 'sleep-450') {
                  WPI->Response->sleep(0.45);
               }
               $count++;
               $bytes += strlen($Chunk->data);
               $all .= $Chunk->data;
            }

            $Context->Trailers->set('x-chunks', (string) $count);
            $Summary = new ChunkSummary;
            $Summary->count = $count;
            $Summary->bytes = $bytes;
            $Summary->digest = sha1($all);

            return $Summary;
         },
         maxReceiveSize: 512,
      );

      // Bidirectional streaming RPC (true interleaved ping-pong)
      $Service->bind(
         name: 'Chat',
         Call: Calls::BidiStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (Reader $Reader, Writer $Writer, Context $Context): void {
            $seq = 0;
            while (($Message = $Reader->receive()) !== null) {
               /** @var EchoRequest $Message */
               $seq++;
               $Reply = new EchoReply;
               $Reply->text = "pong:{$Message->text}";
               $Reply->index = $seq;

               if ($Writer->send($Reply) === false) {
                  return;
               }
            }
            $Context->Trailers->set('x-bidi-turns', (string) $seq);
         },
      );

      // Parked BidiStream handler for RST_STREAM cancellation & leak proof
      $Service->bind(
         name: 'ParkCancel',
         Call: Calls::BidiStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (Reader $Reader, Writer $Writer, Context $Context) use (&$cancelStats): void {
            $cancelStats['started']++;
            try {
               $Ack = new EchoReply;
               $Ack->text = 'parked';
               $Ack->index = 1;
               $Writer->send($Ack);

               while ($Reader->receive() !== null) {
                  // wait until peer sends RST_STREAM
               }
            }
            finally {
               $cancelStats['finally']++;
               if ($Context->cancelled) {
                  $cancelStats['cancelled']++;
               }
            }
         },
      );

      // Separate streamed-mount unary service (`stream: true` test: 1-param + 2-param)
      $StreamedUnary = new Service('streamed.UnaryService');
      $StreamedUnary->bind(
         name: 'GetSum',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): SumReply {
            if ($Request->a === -999 && $Request->b === -999) {
               throw new Status(Codes::Ok, 'bogus-streamed-ok');
            }
            $Reply = new SumReply;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
      );
      $StreamedUnary->bind(
         name: 'EchoMeta',
         Call: Calls::Unary,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Context $Context): EchoReply {
            $trace = $Context->Metadata->get('x-trace-id') ?? '';
            $Context->Headers->set('x-streamed-unary', "seen-{$trace}");
            $Context->Trailers->set('x-streamed-tr', 'yes');
            $Reply = new EchoReply;
            $Reply->text = "streamed:{$Request->text}:{$trace}";
            $Reply->index = $Request->count;

            return $Reply;
         },
      );

      // Separate default-config GRPC handler (`watermark: 65_536`, default finite timeouts) (`R1-T3`)
      $DefaultService = new Service('default.StreamService');
      $DefaultService->bind(
         name: 'BigDefault',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Writer $Writer) use (&$streamStats): void {
            $streamStats['defaultEmitted'] = 0;
            for ($i = 1; $i <= $Request->count; $i++) {
               $Reply = new EchoReply;
               $Reply->text = str_repeat('D', 16_384);
               $Reply->index = $i;
               if ($Writer->send($Reply) === false) {
                  return;
               }
               $streamStats['defaultEmitted'] = $i;
            }
         },
      );

      // Separate GRPC handler with explicit `idleTimeout: 1` for `R1-02` trickle vs silent idle timeout,
      // and one with `wallTimeout: 0, idleTimeout: 0` proving single-request `Unary` ignores `0`!
      $IdleService = new Service('idle.TimeoutService');
      $IdleService->bind(
         name: 'Trickle',
         Call: Calls::ClientStream,
         request: ChunkRequest::class,
         response: ChunkSummary::class,
         Handler: static function (Reader $Reader): ChunkSummary {
            $count = 0;
            $bytes = 0;
            while (($Chunk = $Reader->receive()) !== null) {
               /** @var ChunkRequest $Chunk */
               $count++;
               $bytes += strlen($Chunk->data);
            }
            $Summary = new ChunkSummary;
            $Summary->count = $count;
            $Summary->bytes = $bytes;

            return $Summary;
         },
      );

      $ZeroTimeoutService = new Service('zero.TimeoutService');
      $ZeroTimeoutService->bind(
         name: 'UnaryCheck',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): SumReply {
            $Reply = new SumReply;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
      );

      // Middleware/nested-deferral routes share dedicated service aliases
      $AuxService = new Service('aux.CoexistService');
      $AuxService->bind(
         name: 'ETagSum',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): SumReply {
            $Reply = new SumReply;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
      );
      $AuxService->bind(
         name: 'CTSum',
         Call: Calls::Unary,
         request: SumRequest::class,
         response: SumReply::class,
         Handler: static function (SumRequest $Request): SumReply {
            $Reply = new SumReply;
            $Reply->result = $Request->a + $Request->b;

            return $Reply;
         },
      );
      $AuxService->bind(
         name: 'NestedSame',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Writer $Writer): void {
            $Reply = new EchoReply;
            $Reply->text = "same:{$Request->text}";
            $Reply->index = 1;
            $Writer->send($Reply);
         },
      );
      $AuxService->bind(
         name: 'NestedClone',
         Call: Calls::ServerStream,
         request: EchoRequest::class,
         response: EchoReply::class,
         Handler: static function (EchoRequest $Request, Writer $Writer): void {
            $Reply = new EchoReply;
            $Reply->text = "clone:{$Request->text}";
            $Reply->index = 1;
            $Writer->send($Reply);
         },
      );

      $GRPC = (new GRPC($Service, watermark: 16_384))
         ->register($StreamedUnary, $AuxService)
         ->monitor($Health);
      $DefaultGRPC = new GRPC($DefaultService);
      $IdleGRPC = new GRPC($IdleService, idleTimeout: 1);
      $ZeroTimeoutGRPC = new GRPC($ZeroTimeoutService, wallTimeout: 0, idleTimeout: 0);

      $savedLimits = [
         'deferredTimeout' => Response::$deferredTimeout,
         'maxStreams' => Response::$maxStreams,
         'maxPendingBytes' => TCP_Server_CLI::$maxPendingBytes,
         'maxWorkerPendingBytes' => TCP_Server_CLI::$maxWorkerPendingBytes,
         'maxStreamIdleTime' => Decoder_HTTP2::$maxStreamIdleTime,
      ];

      $HTTP_Server_CLI->on(
         Events::RequestReceived,
         static function (Request $Request, Response $Response, Router $Router) use (
            $GRPC,
            $DefaultGRPC,
            $IdleGRPC,
            $ZeroTimeoutGRPC,
            $Health,
            &$cancelStats,
            &$streamStats,
            $savedLimits,
         ): Generator {
            // # Ordinary REST routes coexisting on the same port
            yield $Router->route(
               '/rest/ping',
               static fn (Request $Req, Response $Res): Response => $Res->send("pong:{$Req->protocol}:{$Req->scheme}"),
               methods: 'GET'
            );

            // # JSON & multipart REST routes for `R2-01` `resolve()` `FLAG_MEMO_NO_INLINE` verification
            yield $Router->route(
               '/test/json-check',
               static function (Request $Req, Response $Res): Response {
                  $decoded = json_decode($Req->input, true);

                  return $Res->send((string) json_encode(['keys' => is_array($decoded) ? count($decoded) : 0]));
               },
               methods: 'POST'
            );
            yield $Router->route(
               '/test/multipart-check',
               static function (Request $Req, Response $Res): Response {
                  $files = $Req->files;
                  $first = is_array($files['f'] ?? null) ? $files['f'] : [];

                  return $Res->send((string) json_encode([
                     'files' => count($files),
                     'name' => (string) ($first['name'] ?? ''),
                     'size' => (int) ($first['size'] ?? 0),
                  ]));
               },
               methods: 'POST'
            );

            yield $Router->route('/test/metrics', static function (Request $Req, Response $Res) use (
               $Health,
               &$cancelStats,
               &$streamStats,
            ): Response {
               $SubscribersProp = new ReflectionProperty($Health, 'Subscribers');
               /** @var array<string,array<int,mixed>> $Subs */
               $Subs = $SubscribersProp->getValue($Health);
               $subCount = 0;
               foreach ($Subs as $list) {
                  $subCount += count($list);
               }

               $bindings = 0;
               $timersPending = 0;
               $timersMono = 0;
               if (isSet(TCP_Server_CLI::$Event)) {
                  $Event = TCP_Server_CLI::$Event;
                  $EventRef = new ReflectionObject($Event);
                  if ($EventRef->hasProperty('Bindings')) {
                     $BindingsVal = $EventRef->getProperty('Bindings')->getValue($Event);
                     if (is_array($BindingsVal) || $BindingsVal instanceof Countable) {
                        $bindings = count($BindingsVal);
                     }
                  }
                  else if ($EventRef->hasProperty('Fibers')) {
                     $FibersObj = $EventRef->getProperty('Fibers')->getValue($Event);
                     if (is_object($FibersObj)) {
                        $FibersRef = new ReflectionObject($FibersObj);
                        if ($FibersRef->hasProperty('Bindings')) {
                           $BindingsVal = $FibersRef->getProperty('Bindings')->getValue($FibersObj);
                           if (is_array($BindingsVal) || $BindingsVal instanceof Countable) {
                              $bindings = count($BindingsVal);
                           }
                        }
                     }
                  }
                  if ($EventRef->hasProperty('Timers')) {
                     $TimersObj = $EventRef->getProperty('Timers')->getValue($Event);
                     if (is_object($TimersObj)) {
                        $TimersRef = new ReflectionObject($TimersObj);
                        if ($TimersRef->hasProperty('pending')) {
                           $val = $TimersRef->getProperty('pending')->getValue($TimersObj);
                           $timersPending = is_int($val) ? $val : 0;
                        }
                        if ($TimersRef->hasProperty('MonotonicTimers')) {
                           $MonoVal = $TimersRef->getProperty('MonotonicTimers')->getValue($TimersObj);
                           if (is_array($MonoVal)) {
                              $timersMono = count($MonoVal);
                           }
                        }
                     }
                  }
               }

               $payload = json_encode([
                  'streams' => Response::$streams,
                  'subscribers' => $subCount,
                  'inbound' => Buffers::measure(Shares::Inbound),
                  'bindings' => $bindings,
                  'timers' => $timersPending,
                  'timers_mono' => $timersMono,
                  'cancelStats' => $cancelStats,
                  'streamEmitted' => $streamStats['emitted'],
                  'defaultEmitted' => $streamStats['defaultEmitted'],
               ]);

               return $Res->send($payload === false ? '{}' : $payload);
            }, methods: 'GET');

            yield $Router->route('/test/health', static function (Request $Req, Response $Res) use ($Health): Response {
               $data = json_decode($Req->input, true);
               if (is_array($data)) {
                  $action = (string) ($data['action'] ?? '');
                  $service = (string) ($data['service'] ?? '');
                  if ($action === 'set') {
                     $status = Statuses::from((int) ($data['status'] ?? 1));
                     $Health->set($service, $status);
                  }
                  else if ($action === 'clear') {
                     $Health->clear($service);
                  }
                  else if ($action === 'flood') {
                     $count = (int) ($data['count'] ?? 1_030);
                     for ($i = 0; $i < $count; $i++) {
                        $Health->set(
                           $service,
                           ($i & 1) === 0 ? Statuses::Serving : Statuses::NotServing
                        );
                     }
                  }
               }

               return $Res->send('ok');
            }, methods: 'POST');

            yield $Router->route('/test/config', static function (Request $Req, Response $Res) use ($savedLimits): Response {
               $data = json_decode($Req->input, true);
               if (is_array($data)) {
                  if (($data['reset'] ?? false) === true) {
                     Response::$deferredTimeout = $savedLimits['deferredTimeout'];
                     Response::$maxStreams = $savedLimits['maxStreams'];
                     TCP_Server_CLI::$maxPendingBytes = $savedLimits['maxPendingBytes'];
                     TCP_Server_CLI::$maxWorkerPendingBytes = $savedLimits['maxWorkerPendingBytes'];
                     Decoder_HTTP2::$maxStreamIdleTime = $savedLimits['maxStreamIdleTime'];
                  }
                  if (isSet($data['deferredTimeout']) && is_numeric($data['deferredTimeout'])) {
                     Response::$deferredTimeout = (float) $data['deferredTimeout'];
                  }
                  if (isSet($data['maxStreams']) && is_int($data['maxStreams'])) {
                     Response::$maxStreams = $data['maxStreams'];
                  }
                  if (isSet($data['maxPendingBytes']) && is_int($data['maxPendingBytes'])) {
                     TCP_Server_CLI::$maxPendingBytes = $data['maxPendingBytes'];
                  }
                  if (isSet($data['maxWorkerPendingBytes']) && is_int($data['maxWorkerPendingBytes'])) {
                     TCP_Server_CLI::$maxWorkerPendingBytes = $data['maxWorkerPendingBytes'];
                  }
                  if (isSet($data['maxStreamIdleTime']) && is_int($data['maxStreamIdleTime'])) {
                     Decoder_HTTP2::$maxStreamIdleTime = $data['maxStreamIdleTime'];
                  }
               }

               return $Res->send((string) json_encode(['ok' => true]));
            }, methods: 'POST');

            // # ETag middleware coexistence route (`R1-16`)
            yield $Router->route(
               '/aux.CoexistService/ETagSum',
               static function (Request $Req, Response $Res) use ($GRPC): Response {
                  $ETag = new ETag;

                  return $ETag->process($Req, $Res, static fn (Request $R, Response $S): Response => $GRPC($R, $S));
               },
               methods: ['POST']
            );

            // # Middleware pre-queued/set Content-Type override route (`R1-20`)
            yield $Router->route(
               '/aux.CoexistService/CTSum',
               static function (Request $Req, Response $Res) use ($GRPC): Response {
                  $Res->Header->queue('Content-Type', 'application/json');
                  $Res->Header->set('content-type', 'text/plain');

                  return $GRPC($Req, $Res);
               },
               methods: ['POST']
            );

            // # Nested deferral routes: same `$Response` AND cloned `$Response` (`R1-15`)
            yield $Router->route(
               '/aux.CoexistService/NestedSame',
               static function (Request $Req, Response $Res) use ($GRPC): Response {
                  return $Res->defer(static function (Response $Deferred, Request $Snap) use ($GRPC): void {
                     $GRPC($Snap, $Deferred);
                  });
               },
               methods: ['POST']
            );
            yield $Router->route(
               '/aux.CoexistService/NestedClone',
               static function (Request $Req, Response $Res) use ($GRPC): Response {
                  return $Res->defer(static function (Response $Deferred, Request $Snap) use ($GRPC): void {
                     $Clone = clone $Deferred;
                     $GRPC($Snap, $Clone);
                  });
               },
               methods: ['POST']
            );

            // # Default watermark (`65_536`) & idle-timeout test routes (`R1-T3`, `R1-02`)
            yield $Router->route('/default.StreamService/BigDefault', $DefaultGRPC, methods: ['POST']);
            yield $Router->route('/idle.TimeoutService/Trickle', $IdleGRPC, methods: ['POST'], stream: true);
            yield $Router->route('/zero.TimeoutService/UnaryCheck', $ZeroTimeoutGRPC, methods: ['POST'], stream: true);

            // # Explicit streamed unary mounts (`stream: true` on `Calls::Unary`)
            yield $Router->route('/streamed.UnaryService/GetSum', $GRPC, methods: ['POST'], stream: true);
            yield $Router->route('/streamed.UnaryService/EchoMeta', $GRPC, methods: ['POST'], stream: true);

            // # Method-agnostic mount to test `405 Method Not Allowed` on GET
            yield $Router->route('/methodcheck.Service/Call', $GRPC, methods: ['GET', 'POST']);

            // # Export all remaining gRPC routes (`stream: false` for Unary/ServerStream,
            //   `stream: true` for ClientStream/BidiStream + `/:service/:method` fallback)
            $customRoutes = [
               '/streamed.UnaryService/GetSum' => true,
               '/streamed.UnaryService/EchoMeta' => true,
               '/aux.CoexistService/ETagSum' => true,
               '/aux.CoexistService/CTSum' => true,
               '/aux.CoexistService/NestedSame' => true,
               '/aux.CoexistService/NestedClone' => true,
            ];
            foreach ($GRPC->export(fallback: true) as $entry) {
               if (isSet($customRoutes[$entry['route']])) {
                  continue;
               }
               yield $Router->route(...$entry);
            }
         }
      );

      HTTP_Server_CLI::$Encoder = new Encoder_;

      $HTTP_Server_CLI->start();
      usleep(450_000);

      try {
         $Suite->autoboot(__DIR__);
         $Suite->autoinstance(true);
         $Suite->summarize();
      }
      finally {
         $HTTP_Server_CLI->Process->stopping = true;
         $HTTP_Server_CLI->Process->Children->terminate();
         $HTTP_Server_CLI->Process->State->clean();

         TCP_Server_CLI::$context = $savedContext;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $oldDecoders;
         TCP_Server_CLI::$Protocols = $OldProtocols;
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         HTTP_Server_CLI::$protocols = $OldHTTPProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$healths = $oldHealths;
         HTTP_Server_CLI::$ports = $oldPorts;
         if ($OldEncoder !== null) {
            HTTP_Server_CLI::$Encoder = $OldEncoder;
         }
      }

      return true;
   },
   autoReport: true,
   suiteName: __NAMESPACE__,
   exitOnFailure: false,
   // * Data
   tests: [
      '1.1-unary-and-protocol',
      '1.2-streaming-and-backpressure',
      '1.3-deadlines-cancellation-and-health',
      '1.4-security-and-edge-regressions',
   ]
);
