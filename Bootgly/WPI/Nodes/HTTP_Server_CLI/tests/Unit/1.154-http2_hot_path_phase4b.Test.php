<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Unit;


use const PHP_INT_MAX;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_STATIC;
use const T_VARIABLE;
use const T_WHITESPACE;
use function array_fill;
use function array_slice;
use function count;
use function fclose;
use function file;
use function fopen;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_enable;
use function gc_enabled;
use function hrtime;
use function implode;
use function in_array;
use function is_array;
use function is_resource;
use function max;
use function memory_get_usage;
use function ord;
use function pack;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function time;
use function token_get_all;
use Closure;
use Fiber;
use Generator;
use LogicException;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;
use WeakMap;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * Phase 4B (`v1.5.3`) — HTTP/2 Hot-Path Refinements, Packed `Decoder_HTTP2`
 * (75 slots / 1,280 B bin), Mid-Pipeline `FLAG_WATCH_DIRTY` Coalescing,
 * `stage()` `hold()` Skip, `R4-SEC-1` 101 Taint, `Encoder_` Bound Statics,
 * Same-Class `private const` Folding, Inline `Request::$queries`, and PATCH BC:
 * - (A) `R4-SEC-1` `101` protocol-switch taint after schedule-rejected `defer()`
 *   on HTTP/1.1 in both `Encoder_` and `Encoder_Testing`, plus non-pooled HTTP/2
 *   `Request` isolation (fresh `Request` per stream, no `$PoolH2`/`$ScrubH2`,
 *   HTTP/2 deferrals do not populate HTTP/1.1 `Decoder_::$Tainted`);
 * - (B) `R2-PERF-1` + `R2-PERF-2` + mid-pipeline `FLAG_WATCH_DIRTY` coalescing
 *   (dropping FIFO & LIFO 20-stream POST pipeline timers to O(1)), deterministic
 *   flush on final `DATA`/`HEADERS`/`CONTINUATION` `States::Complete`,
 *   `States::Incomplete`, and `feed()`, `stage()` `hold()` skip invariance across
 *   all 5 preconditions + active `hold()`, and `R2-PERF-2` fall-through guards;
 * - (C) Packed `$weighCache` (`O(1)` `weigh()`, `charge()`, `drop()`, `$Finish`,
 *   `Buffers::reset()` epoch invalidation, overflow boundaries `> 0xFFFF_FFFF`
 *   bytes, `PHP_INT_MAX` saturation, `epoch >= 32_768`, `count >= 65_536`
 *   collision-free fallback, and `FLAG_EXACT` subclass `permit()` dispatch);
 * - (D) Packed `$counters` (`emptyCount` CVE-2019-9518 limit + window rollover,
 *   `retiredFrames` limit after `retire()`, bit-field isolation, and
 *   `disconnect()`/`fail()` preserving `FLAG_EXACT` while clearing counters
 *   and `FLAG_WATCH_DIRTY`);
 * - (E) Same-class `private const` parity across `Decoder_HTTP2`, `Encoder_HTTP2`,
 *   and `Packages`, `Encoder_` zero `ZEND_BIND_STATIC` + bound statics, and
 *   inline `Request::$queries` parity including deferred snapshot charging;
 * - (F) `Decoder_HTTP2` `<= 75` backed instance slots (`1,280 B` Zend MM bin)
 *   and strict SemVer PATCH BC across all touched classes.
 */
return new Test(
   description: 'Phase 4B: R4-SEC-1 101 taint, packed Decoder_HTTP2 (75 slots / 1,280 B), O(1) weighCache & counters, FLAG_WATCH_DIRTY coalescing, stage() hold() skip, private const folding, Encoder_ bound statics, inline Request::$queries, and PATCH BC',
   test: new Assertions(Case: function (): Generator {
      // ! Save every static/global touched by this suite
      $WPI = WPI;
      $oldApplication = TCP_Server_CLI::$Application;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $oldMaxWorkerPending = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldMaxWriteWallTime = TCP_Server_CLI::$maxWriteWallTime;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldProduction = SAPI::$production;
      $oldTestIndex = SAPI::$testIndexHeader;
      $oldSapiTests = isSet(SAPI::$Tests) ? SAPI::$Tests : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldWpiRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWpiResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWpiRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldEmitter = Emitter::$Instance;
      $OldReporters = Throwables::$reporters;
      $oldConnections = Connections::$Connections;
      $oldIpConnections = Connections::$ipConnections;
      $oldMaxStreams = Decoder_HTTP2::$streams;
      $oldWallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldResets = Decoder_HTTP2::$resets;
      $oldAllowedHosts = Request::$allowedHosts;
      $gcWasEnabled = gc_enabled();

      $SweeperProp = new ReflectionProperty(Connections::class, 'Sweeper');
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');
      $H1PoolProp = new ReflectionProperty(Decoder_::class, 'Pool');
      $TaintedProp = new ReflectionProperty(Decoder_::class, 'Tainted');
      $URIProp = new ReflectionProperty(Request::class, 'URI');
      $QueryProp = new ReflectionProperty(Request::class, '_query');
      $QueriesProp = new ReflectionProperty(Request::class, '_queries');
      $ResponsePoolProp = new ReflectionProperty(Response::class, 'Pool');
      $ResponseDeferralsProp = new ReflectionProperty(Response::class, 'deferrals');
      $OwnershipScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $SapiKeyProp = new ReflectionProperty(SAPI::class, 'key');
      $BuffersEpochProp = new ReflectionProperty(Buffers::class, 'epoch');
      $BuffersRetainedProp = new ReflectionProperty(Buffers::class, 'retained');
      $ReadAtProp = new ReflectionProperty(TCP_Packages::class, 'readAt');
      $PipelineDepthProp = new ReflectionProperty(TCP_Packages::class, 'pipelineDepth');
      $OffsetDecoderProp = new ReflectionProperty(TCP_Packages::class, 'OffsetDecoder');
      $RelayingProp = new ReflectionProperty(TCP_Packages::class, 'Relaying');
      $PipeliningStaticProp = new ReflectionProperty(TCP_Packages::class, 'pipelining');

      $EncoderReflection = new ReflectionClass(Encoder_::class);
      $encoderKeys = [
         'wire', 'Admitted', 'admittedBody', 'admittedFields', 'admittedPrepared',
         'admittedQueued', 'admittedMasked', 'admittedType', 'admittedPreset',
         'admittedCode', 'admittedHints', 'admittedStream', 'admittedChunked',
         'admittedEncoded', 'adopted', 'handled', 'mutated', 'observed', 'mediated', 'guarded',
      ];
      $SavedEncoder = [];
      foreach ($encoderKeys as $key) {
         $SavedEncoder[$key] = $EncoderReflection->getProperty($key)->getValue(null);
      }

      $OldSweeper = $SweeperProp->getValue(null);
      $oldSweep = $SweepProp->getValue(null);
      $OldH1Pool = $H1PoolProp->getValue(null);
      $OldTainted = $TaintedProp->getValue(null);
      $OldResponsePool = $ResponsePoolProp->getValue(null);
      $oldDeferrals = $ResponseDeferralsProp->getValue(null);
      $OldScopes = $OwnershipScopesProp->getValue(null);
      $oldSapiKey = $SapiKeyProp->getValue(null);
      $oldBuffersEpoch = (int) $BuffersEpochProp->getValue(null);

      $Sockets = [];
      $Live = [];
      $Peers = [];
      $Select = null;
      $RejectingSelect = null;
      $CountingSelect = null;
      $Collection = null;
      $portSeq = 56400;

      $open = static function (string $IP = '127.0.0.1', bool $encrypted = false) use (&$Sockets, &$Live, &$Peers, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Phase 4B test could not open UNIX socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         $Conn = new Connection($Pair[0], $IP, ++$portSeq, 0, false);
         $Conn->encrypted = $encrypted;
         $Live[] = $Conn;
         $Peers[spl_object_id($Conn)] = $Pair[1];

         return [$Conn, $Pair[0], $Pair[1]];
      };

      $drain = static function (mixed $Socket): string {
         $wire = '';
         while (is_resource($Socket) && ($chunk = @fread($Socket, 65_536)) !== false && $chunk !== '') {
            $wire .= $chunk;
         }

         return $wire;
      };

      $parseFrames = static function (string $wire): array {
         $frames = [];
         $offset = 0;
         $len = strlen($wire);
         while ($len - $offset >= 9) {
            $plen = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
            $type = ord($wire[$offset + 3]);
            $flags = ord($wire[$offset + 4]);
            $sid = ((ord($wire[$offset + 5]) & 0x7f) << 24)
               | (ord($wire[$offset + 6]) << 16)
               | (ord($wire[$offset + 7]) << 8)
               | ord($wire[$offset + 8]);
            if ($len - $offset < 9 + $plen) {
               break;
            }
            $frames[] = [
               'len' => $plen,
               'type' => $type,
               'flags' => $flags,
               'stream' => $sid,
               'payload' => substr($wire, $offset + 9, $plen),
            ];
            $offset += 9 + $plen;
         }

         return [$frames, $offset === $len];
      };

      $handshaked = static function (Decoder_HTTP2 $Decoder, Connection $Conn): void {
         $preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $Decoder->decode($Conn, $preface, strlen($preface));
         $Decoder->outbox = '';
      };

      $headersFrame = static function (int $stream, string $method, string $path, array $extra = [], bool $endStream = true): string {
         $list = [
            [':method', $method],
            [':scheme', 'http'],
            [':path', $path],
            [':authority', 'phase4b.test'],
         ];
         foreach ($extra as $pair) {
            $list[] = $pair;
         }
         $flags = HTTP2::FLAG_END_HEADERS | ($endStream ? HTTP2::FLAG_END_STREAM : 0);

         return Frame::pack(HTTP2::FRAME_HEADERS, $flags, $stream, HPACK::encode($list));
      };

      $dataFrame = static function (int $stream, string $body, bool $endStream = true): string {
         return Frame::pack(HTTP2::FRAME_DATA, $endStream ? HTTP2::FLAG_END_STREAM : 0, $stream, $body);
      };

      $CountersProp = new ReflectionProperty(Decoder_HTTP2::class, 'counters');
      $WeighCacheProp = new ReflectionProperty(Decoder_HTTP2::class, 'weighCache');
      $EmptyWindowProp = new ReflectionProperty(Decoder_HTTP2::class, 'emptyWindow');
      $IdleProp = new ReflectionProperty(Decoder_HTTP2::class, 'idleDeadline');
      $TimerProp = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
      $TimerDeadlineProp = new ReflectionProperty(Decoder_HTTP2::class, 'timerDeadline');
      $ConnectedAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'connectedAt');
      $ReclaimableProp = new ReflectionProperty(Decoder_HTTP2::class, 'reclaimable');
      $ReclaimIdleProp = new ReflectionProperty(Decoder_HTTP2::class, 'reclaimIdle');
      $StalledSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'stalledSince');
      $IncompleteSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteSince');
      $IncompleteAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteAborts');
      $GuardExpiredProp = new ReflectionProperty(Decoder_HTTP2::class, 'guardExpired');
      $DispatchedProp = new ReflectionProperty(Decoder_HTTP2::class, 'dispatched');
      $StreamAtSecProp = new ReflectionProperty(Decoder_HTTP2::class, 'streamAtSec');
      $DrainProgressProp = new ReflectionProperty(Decoder_HTTP2::class, 'drainProgress');
      $PipeliningProp = new ReflectionProperty(Decoder_HTTP2::class, 'pipelining');
      $ParkedResponseProp = new ReflectionProperty(Decoder_HTTP2::class, 'parkedResponse');
      $ControlWroteProp = new ReflectionProperty(Decoder_HTTP2::class, 'controlWrote');
      $OutputDeadlinesProp = new ReflectionProperty(Decoder_HTTP2::class, 'outputDeadlines');
      $IncompleteCountProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteCount');

      $EMPTY_MASK = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'EMPTY_MASK'))->getValue();
      $RETIRED_SHIFT = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'RETIRED_SHIFT'))->getValue();
      $RETIRED_MASK = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'RETIRED_MASK'))->getValue();
      $FLAG_EXACT = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_EXACT'))->getValue();
      $FLAG_WATCH_DIRTY = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_WATCH_DIRTY'))->getValue();
      $FLAG_HAS_MORE = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_HAS_MORE'))->getValue();

      try {
         Cache::flush();
         Buffers::reset();
         Throwables::$reporters = [];
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$maxPendingBytes = 8 * 1024 * 1024;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         TCP_Server_CLI::$maxWriteWallTime = 5;
         TCP_Server_CLI::$Decoders = [];
         Decoder_HTTP2::$streams = 128;
         Decoder_HTTP2::$maxRequestWallTime = 300;
         Decoder_HTTP2::$resets = 64;
         Request::$allowedHosts = [];

         $Server = new HTTP_Server_CLI;
         $Collection = new Connections($Server);
         $Select = new Select($Collection);
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_;

         $Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Production;
         SAPI::$production = '';
         HTTP_Server_CLI::$Router = $Router;
         HTTP_Server_CLI::$Response = new Response;
         $WPI->Router = $Router;
         $WPI->Response = HTTP_Server_CLI::$Response;

         $H1PoolProp->setValue(null, null);
         $TaintedProp->setValue(null, null);
         $ResponsePoolProp->setValue(null, []);

         // ==================================================================
         // (A) R4-SEC-1: 101 Protocol-Switch Taint After Schedule-Rejected defer()
         //     + Non-Pooled HTTP/2 Request Isolation
         // ==================================================================
         $UpgradeSentinel = new stdClass;
         $UpgradeProtocol = new class ($UpgradeSentinel) implements Protocol {
            private object $Sentinel;

            public function __construct (object $Sentinel)
            {
               $this->Sentinel = $Sentinel;
            }

            public function negotiate (Request $Request, array &$fields): int
            {
               $fields = ['accept' => 'phase4b'];

               return 101;
            }

            public function upgrade (
               Connection $Connection,
               Request $Request,
               #[SensitiveParameter] array $fields,
               #[SensitiveParameter] string $extra
            ): void
            {
               $Connection->decoded = $this->Sentinel;
            }
         };

         $isTainted = static function (Request $Req) use ($TaintedProp): bool {
            $Map = $TaintedProp->getValue(null);

            return $Map instanceof WeakMap && isSet($Map[$Req]);
         };

         $RejectingSelect = new class ($Collection) extends Select {
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
            {
               return false;
            }
         };

         $r4Results = [];
         foreach (['Encoder_' => Encoder_::class, 'Encoder_Testing' => Encoder_Testing::class] as $label => $encoderClass) {
            $H1PoolProp->setValue(null, null);
            $TaintedProp->setValue(null, null);
            TCP_Server_CLI::$Event = $RejectingSelect;
            [$ConnUp] = $open('10.42.1.1');
            $upRaw = "GET /p4b-101 HTTP/1.1\r\nHost: phase4b.test\r\nUpgrade: test\r\nConnection: Upgrade\r\n\r\n";
            (new Decoder_)->decode($ConnUp, $upRaw, strlen($upRaw));
            $upReq = HTTP_Server_CLI::$Request;

            $caughtScheduleReject = false;
            SAPI::$Handler = static function (Request $Req, Response $Res) use ($UpgradeProtocol, &$caughtScheduleReject): Response {
               try {
                  // Trigger a REAL schedule-rejected defer(): Response::$deferrals increments,
                  // Fiber starts & suspends, scheduler returns false -> LogicException & rollback.
                  $Res->defer(static function (): void {
                     Fiber::suspend();
                  });
               }
               catch (LogicException) {
                  $caughtScheduleReject = true;
               }

               return $Res->upgrade($UpgradeProtocol);
            };
            $len = null;
            $upWire = $encoderClass::encode($ConnUp, $len);
            TCP_Server_CLI::$Event = $Select;

            // Re-run a normal sync HTTP/1.1 encode() with the exact tainted $upReq:
            // it MUST NEVER be parked into Decoder_::$Pool!
            $H1PoolProp->setValue(null, null);
            [$ConnRe] = $open('10.42.1.2');
            $ConnRe->decoded = $upReq;
            HTTP_Server_CLI::$Request = $upReq;
            SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'after-101');
            $len = null;
            $reWire = $encoderClass::encode($ConnRe, $len);

            $r4Results[$label] = [
               'caughtReject' => $caughtScheduleReject,
               'switched' => $upWire === '' && $ConnUp->decoded === $UpgradeSentinel,
               'tainted' => $isTainted($upReq),
               'neverPooled' => $reWire !== '' && $H1PoolProp->getValue(null) === null,
            ];
         }

         // A2: HTTP/2 allocates a fresh Request per stream (no H2 pool) and HTTP/2
         //     deferrals do not pollute HTTP/1.1 Decoder_::$Tainted.
         $H1PoolProp->setValue(null, null);
         $TaintedProp->setValue(null, null);
         [$ConnH2Iso, , $PeerH2Iso] = $open('10.42.1.3');
         $H2Iso = new Decoder_HTTP2;
         $ConnH2Iso->Decoder = $H2Iso;
         $ConnH2Iso->decoded = $H2Iso;
         $handshaked($H2Iso, $ConnH2Iso);
         $drain($PeerH2Iso);

         $H2Iso->decode($ConnH2Iso, $headersFrame(1, 'GET', '/h2-a', [], true), strlen($headersFrame(1, 'GET', '/h2-a', [], true)));
         $h2Req1 = HTTP_Server_CLI::$Request;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'a');
         $len = null;
         Encoder_::encode($ConnH2Iso, $len);

         $H2Iso->decode($ConnH2Iso, $headersFrame(3, 'GET', '/h2-b', [], true), strlen($headersFrame(3, 'GET', '/h2-b', [], true)));
         $h2Req2 = HTTP_Server_CLI::$Request;
         $len = null;
         Encoder_::encode($ConnH2Iso, $len);

         $H2Iso->decode($ConnH2Iso, $headersFrame(5, 'GET', '/h2-def', [], true), strlen($headersFrame(5, 'GET', '/h2-def', [], true)));
         $h2DefReq = HTTP_Server_CLI::$Request;
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            return $Res->defer(static function (Response $D): void {
               $D(code: 200, body: 'h2-deferred');
            });
         };
         $len = null;
         Encoder_::encode($ConnH2Iso, $len);

         $noH2PoolSymbols = (new ReflectionClass(Decoder_HTTP2::class))->hasProperty('Pool') === false
            && (new ReflectionClass(Encoder_::class))->hasProperty('PoolH2') === false
            && (new ReflectionClass(Encoder_::class))->hasProperty('ScrubH2') === false
            && (new ReflectionClass(Encoder_Testing::class))->hasProperty('PoolH2') === false
            && (new ReflectionClass(Encoder_Testing::class))->hasProperty('ScrubH2') === false;

         yield new Assertion(
            description: 'A (R4-SEC-1 + H2 isolation): HTTP/1.1 101 switch after schedule-rejected defer() taints Request and never pools in both Encoder_ & Encoder_Testing; HTTP/2 allocates fresh Requests without polluting H1 pool/taint'
         )
            ->expect([
               'r4' => $r4Results,
               'freshH2' => $h2Req1 !== $h2Req2,
               'h1PoolNull' => $H1PoolProp->getValue(null) === null,
               'h2DeferNotTainted' => $isTainted($h2DefReq) === false,
               'noH2PoolSymbols' => $noH2PoolSymbols,
            ])
            ->to->be([
               'r4' => [
                  'Encoder_' => [
                     'caughtReject' => true,
                     'switched' => true,
                     'tainted' => true,
                     'neverPooled' => true,
                  ],
                  'Encoder_Testing' => [
                     'caughtReject' => true,
                     'switched' => true,
                     'tainted' => true,
                     'neverPooled' => true,
                  ],
               ],
               'freshH2' => true,
               'h1PoolNull' => true,
               'h2DeferNotTainted' => true,
               'noH2PoolSymbols' => true,
            ])
            ->assert();

         // ==================================================================
         // (B) R2-PERF-1 + R2-PERF-2 + Mid-Pipeline FLAG_WATCH_DIRTY Coalescing
         //     + stage() hold() Skip Invariance
         // ==================================================================
         $TimersB = new Timers;
         $SelectTimersProp = new ReflectionProperty(Select::class, 'Timers');
         $SelectTimersProp->setValue($Select, $TimersB);
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         // B1: R2-PERF-1 LIFO DATA(END_STREAM) and Trailers END_STREAM with idleDeadline > 0
         [$ConnB1, , $PeerB1] = $open('10.42.2.1');
         $H2B1 = new class extends Decoder_HTTP2 {
            public int $watchCalls = 0;

            protected function watch (): void
            {
               $this->watchCalls++;
               parent::watch();
            }
         };
         $ConnB1->Decoder = $H2B1;
         $ConnB1->decoded = $H2B1;
         $handshaked($H2B1, $ConnB1);
         $drain($PeerB1);

         $open10 = '';
         for ($i = 0; $i < 10; $i++) {
            $open10 .= $headersFrame(1 + ($i * 2), 'POST', "/b1/{$i}", [], false);
         }
         $H2B1->decode($ConnB1, $open10, strlen($open10));
         $shortIdle = (int) hrtime(true) + 15_000_000_000;
         $IdleProp->setValue($H2B1, $shortIdle);
         Closure::bind(static function (Decoder_HTTP2 $H): void {
            $H->watch();
         }, null, Decoder_HTTP2::class)($H2B1);
         $armedOnIdle = $TimerDeadlineProp->getValue($H2B1) === $shortIdle;
         $H2B1->watchCalls = 0;

         $d19 = $dataFrame(19, 'p19', true);
         $H2B1->decode($ConnB1, $d19, strlen($d19));
         $watchAfterFirst = $H2B1->watchCalls;
         $movedOffIdle = $TimerDeadlineProp->getValue($H2B1) !== $shortIdle && $TimerDeadlineProp->getValue($H2B1) > 0;
         $IdleProp->setValue($H2B1, $shortIdle);

         foreach ([17, 15, 13] as $sid) {
            $df = $dataFrame($sid, "p{$sid}", true);
            $H2B1->decode($ConnB1, $df, strlen($df));
            $IdleProp->setValue($H2B1, $shortIdle);
         }
         foreach ([11, 9] as $sid) {
            $tr = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               $sid,
               HPACK::encode([['x-trailer', "t{$sid}"]])
            );
            $H2B1->decode($ConnB1, $tr, strlen($tr));
            $IdleProp->setValue($H2B1, $shortIdle);
         }
         $watchAfterMiddle = $H2B1->watchCalls;

         foreach ([7, 5, 3] as $sid) {
            $df = $dataFrame($sid, "p{$sid}", true);
            $H2B1->decode($ConnB1, $df, strlen($df));
            $IdleProp->setValue($H2B1, $shortIdle);
         }
         $watchBeforeLast = $H2B1->watchCalls;
         $d1 = $dataFrame(1, 'p1', true);
         $H2B1->decode($ConnB1, $d1, strlen($d1));
         $watchAfterLast = $H2B1->watchCalls;

         yield new Assertion(
            description: 'B1 (R2-PERF-1): LIFO DATA(END_STREAM) and Trailers END_STREAM with idleDeadline > 0 skip redundant watch() calls after moving off idleDeadline'
         )
            ->expect([
               'armedOnIdle' => $armedOnIdle,
               'watchAfterFirst' => $watchAfterFirst,
               'movedOffIdle' => $movedOffIdle,
               'watchAfterMiddle' => $watchAfterMiddle,
               'watchBeforeLast' => $watchBeforeLast,
               'watchAfterLast' => $watchAfterLast,
            ])
            ->to->be([
               'armedOnIdle' => true,
               'watchAfterFirst' => 1,
               'movedOffIdle' => true,
               'watchAfterMiddle' => 1,
               'watchBeforeLast' => 1,
               'watchAfterLast' => 2,
            ])
            ->assert();

         // B2: R2-PERF-2 + FLAG_WATCH_DIRTY full-stack pipelined N = 20 POSTs (LIFO & FIFO)
         //     proving BOTH LIFO and FIFO drop timer ops from O(N) to O(1)!
         $TimersNextProp = new ReflectionProperty(Timers::class, 'next');
         $pipelineResults = [];
         foreach (['LIFO', 'FIFO'] as $order) {
            $TimersPipe = new Timers;
            $SelectTimersProp->setValue($Select, $TimersPipe);
            [$ConnP, $SockP, $PeerP] = $open('10.42.2.2');
            $H2P = new class extends Decoder_HTTP2 {
               public int $watchCalls = 0;

               protected function watch (): void
               {
                  $this->watchCalls++;
                  parent::watch();
               }
            };
            $ConnP->Decoder = $H2P;
            $ConnP->decoded = $H2P;
            $handshaked($H2P, $ConnP);
            $drain($PeerP);
            $H2P->watchCalls = 0;
            $timersBefore = (int) $TimersNextProp->getValue($TimersPipe);
            $sawDirtyMidPipeline = false;

            SAPI::$Handler = static function (Request $Req, Response $Res) use ($H2P, $CountersProp, $FLAG_WATCH_DIRTY, &$sawDirtyMidPipeline): Response {
               if (((int) $CountersProp->getValue($H2P) & $FLAG_WATCH_DIRTY) !== 0) {
                  $sawDirtyMidPipeline = true;
               }

               return $Res(code: 200, body: "ok:{$Req->stream}");
            };

            $wireIn = '';
            for ($i = 0; $i < 20; $i++) {
               $wireIn .= $headersFrame(1 + ($i * 2), 'POST', "/pipe/{$i}", [], false);
            }
            if ($order === 'LIFO') {
               for ($i = 19; $i >= 0; $i--) {
                  $wireIn .= $dataFrame(1 + ($i * 2), "body-{$i}", true);
               }
            }
            else {
               for ($i = 0; $i < 20; $i++) {
                  $wireIn .= $dataFrame(1 + ($i * 2), "body-{$i}", true);
               }
            }
            fwrite($PeerP, $wireIn);
            $ConnP->reading($SockP);
            $wireOut = $drain($PeerP);
            [$framesOut, $framesExact] = $parseFrames($wireOut);
            $endedResponses = 0;
            foreach ($framesOut as $fr) {
               if ($fr['type'] === HTTP2::FRAME_DATA && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $endedResponses++;
               }
            }
            $timersAllocated = (int) $TimersNextProp->getValue($TimersPipe) - $timersBefore;

            $pipelineResults[$order] = [
               'exact' => $framesExact,
               'ended' => $endedResponses,
               'opened' => $H2P->opened,
               'reclaimable' => $ReclaimableProp->getValue($H2P),
               'reclaimIdle' => $ReclaimIdleProp->getValue($H2P),
               'idleDeadline' => $IdleProp->getValue($H2P),
               'dirtyCleared' => ((int) $CountersProp->getValue($H2P) & $FLAG_WATCH_DIRTY) === 0,
               'o1Timers' => $H2P->watchCalls <= 5 && $timersAllocated <= 3,
               'deferredSeen' => $order === 'FIFO' ? $sawDirtyMidPipeline : true,
            ];
         }

         yield new Assertion(
            description: 'B2 (R2-PERF-2 + FLAG_WATCH_DIRTY): 20 pipelined POSTs (both LIFO and FIFO) run in O(1) watch/timer ops via mid-pipeline FLAG_WATCH_DIRTY coalescing and settle cleanly'
         )
            ->expect($pipelineResults)
            ->to->be([
               'LIFO' => [
                  'exact' => true,
                  'ended' => 20,
                  'opened' => 0,
                  'reclaimable' => true,
                  'reclaimIdle' => true,
                  'idleDeadline' => 0,
                  'dirtyCleared' => true,
                  'o1Timers' => true,
                  'deferredSeen' => true,
               ],
               'FIFO' => [
                  'exact' => true,
                  'ended' => 20,
                  'opened' => 0,
                  'reclaimable' => true,
                  'reclaimIdle' => true,
                  'idleDeadline' => 0,
                  'dirtyCleared' => true,
                  'o1Timers' => true,
                  'deferredSeen' => true,
               ],
            ])
            ->assert();

         // B3: FLAG_WATCH_DIRTY deterministic flush across EVERY pipeline exit shape:
         //     (i) final DATA(END_STREAM) ($hasMore === false) with sibling incomplete stream still open;
         //     (ii) trailing GET (FRAME_HEADERS Complete, $hasMore === false);
         //     (iii) trailing CONTINUATION (FRAME_CONTINUATION Complete, $hasMore === false);
         //     (iv) trailing States::Incomplete (partial frame);
         //     (v) direct feed() call while FLAG_WATCH_DIRTY is set.
         //     Run with connectionIdleTimeout = 0 so stream deadlines directly govern
         //     timerDeadline (proving FLAG_WATCH_DIRTY flush — not guard() — moves it).
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $flushResults = [];
         foreach (['finalData', 'trailingGet', 'trailingContinuation', 'partialIncomplete'] as $shape) {
            $TimersFlush = new Timers;
            $SelectTimersProp->setValue($Select, $TimersFlush);
            [$ConnF, $SockF, $PeerF] = $open('10.42.2.3');
            $H2F = new class extends Decoder_HTTP2 {
               public int $watchCalls = 0;

               protected function watch (): void
               {
                  $this->watchCalls++;
                  parent::watch();
               }
            };
            $ConnF->Decoder = $H2F;
            $ConnF->decoded = $H2F;
            $handshaked($H2F, $ConnF);
            $drain($PeerF);
            $H2F->watchCalls = 0;
            $sawDirty = false;
            $flushedInHandler = $shape === 'partialIncomplete';
            $finalStream = $shape === 'finalData' ? 9 : 13;
            SAPI::$Handler = static function (Request $Req, Response $Res) use (
               $H2F, $CountersProp, $TimerDeadlineProp, $FLAG_WATCH_DIRTY, $shape, $finalStream, &$sawDirty, &$flushedInHandler
            ): Response {
               if ($Req->stream === 3 && ((int) $CountersProp->getValue($H2F) & $FLAG_WATCH_DIRTY) !== 0) {
                  $sawDirty = true;
               }
               if ($shape !== 'partialIncomplete' && $Req->stream === $finalStream) {
                  $flushedInHandler = ((int) $CountersProp->getValue($H2F) & $FLAG_WATCH_DIRTY) === 0
                     && isSet($H2F->Streams[11])
                     && $TimerDeadlineProp->getValue($H2F) === $H2F->Streams[11]->deadline;
               }

               return $Res(code: 200, body: "f:{$Req->stream}");
            };

            // Open 6 POST streams (1, 3, 5, 7, 9, 11); complete 1, 3, 5, 7, 9 in FIFO order;
            // leave stream 11 incomplete so timer MUST end up armed at Stream[11]->deadline!
            $batch = '';
            for ($i = 0; $i < 6; $i++) {
               $batch .= $headersFrame(1 + ($i * 2), 'POST', "/flush/{$i}", [], false);
            }
            foreach ([1, 3, 5, 7, 9] as $sid) {
               $batch .= $dataFrame($sid, "d{$sid}", true);
            }
            if ($shape === 'trailingGet') {
               $batch .= $headersFrame(13, 'GET', '/trailing-get', [], true);
            }
            else if ($shape === 'trailingContinuation') {
               $contBlock = HPACK::encode([
                  [':method', 'GET'],
                  [':scheme', 'http'],
                  [':path', '/trailing-cont'],
                  [':authority', 'phase4b.test'],
               ]);
               $split = (int) (strlen($contBlock) / 2);
               $batch .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 13, substr($contBlock, 0, $split));
               $batch .= Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 13, substr($contBlock, $split));
            }
            else if ($shape === 'partialIncomplete') {
               // 4 bytes of a truncated 9-byte frame header -> forces States::Incomplete exit
               $batch .= "\x00\x00\x04\x00";
            }

            fwrite($PeerF, $batch);
            $ConnF->reading($SockF);
            $drain($PeerF);

            $remainingDeadline = isset($H2F->Streams[11]) ? $H2F->Streams[11]->deadline : -1;
            $flushResults[$shape] = [
               'sawDirty' => $sawDirty,
               'flushedInHandler' => $flushedInHandler,
               'dirtyCleared' => ((int) $CountersProp->getValue($H2F) & $FLAG_WATCH_DIRTY) === 0,
               'armedAt11' => $remainingDeadline > 0 && $TimerDeadlineProp->getValue($H2F) === $remainingDeadline,
               'o1Watches' => $H2F->watchCalls === 3,
            ];
         }

         // (iv-b) R2-TP-5: Direct Incomplete decode with reclaimable = true (so park(false)
         //        cannot mask FLAG_WATCH_DIRTY flush!) asserts FLAG_WATCH_DIRTY === 0 and
         //        timerDeadline === Stream[1]->deadline.
         $TimersIncDir = new Timers;
         $SelectTimersProp->setValue($Select, $TimersIncDir);
         [$ConnIncDir, , $PeerIncDir] = $open('10.42.2.30');
         $H2IncDir = new Decoder_HTTP2;
         $ConnIncDir->Decoder = $H2IncDir;
         $ConnIncDir->decoded = $H2IncDir;
         $handshaked($H2IncDir, $ConnIncDir);
         $drain($PeerIncDir);
         $H2IncDir->decode($ConnIncDir, $headersFrame(1, 'POST', '/inc-dir', [], false), strlen($headersFrame(1, 'POST', '/inc-dir', [], false)));
         $H2IncDir->Streams[1]->deadline = (int) hrtime(true) + 50_000_000_000;
         $TimerDeadlineProp->setValue($H2IncDir, (int) hrtime(true) + 10_000_000_000);
         $IdleProp->setValue($H2IncDir, 0);
         $ReclaimableProp->setValue($H2IncDir, true);
         $CountersProp->setValue($H2IncDir, (int) $CountersProp->getValue($H2IncDir) | $FLAG_WATCH_DIRTY);
         $incDirState = $H2IncDir->decode($ConnIncDir, "\x00\x00\x04\x00", 4);
         $directIncompleteFlushed = $incDirState === States::Incomplete
            && ((int) $CountersProp->getValue($H2IncDir) & $FLAG_WATCH_DIRTY) === 0
            && $TimerDeadlineProp->getValue($H2IncDir) === $H2IncDir->Streams[1]->deadline;

         // (v) Direct feed() flushes FLAG_WATCH_DIRTY and updates timer to remaining incomplete stream
         $TimersFeed = new Timers;
         $SelectTimersProp->setValue($Select, $TimersFeed);
         [$ConnFd, , $PeerFd] = $open('10.42.2.4');
         $H2Fd = new Decoder_HTTP2;
         $ConnFd->Decoder = $H2Fd;
         $ConnFd->decoded = $H2Fd;
         $handshaked($H2Fd, $ConnFd);
         $drain($PeerFd);
         $H2Fd->decode($ConnFd, $headersFrame(1, 'POST', '/fd1', [], false), strlen($headersFrame(1, 'POST', '/fd1', [], false)));
         $H2Fd->Streams[1]->deadline = (int) hrtime(true) + 50_000_000_000;
         $TimerDeadlineProp->setValue($H2Fd, (int) hrtime(true) + 10_000_000_000);
         $CountersProp->setValue($H2Fd, (int) $CountersProp->getValue($H2Fd) | $FLAG_WATCH_DIRTY);
         $H2Fd->feed("\x00\x00");
         $feedFlushed = ((int) $CountersProp->getValue($H2Fd) & $FLAG_WATCH_DIRTY) === 0
            && $TimerDeadlineProp->getValue($H2Fd) === $H2Fd->Streams[1]->deadline;

         TCP_Server_CLI::$connectionIdleTimeout = 15;

         yield new Assertion(
            description: 'B3 (FLAG_WATCH_DIRTY flush + R2-TP-5): mid-pipeline dirty flag flushes deterministically before handler on final DATA/GET/CONTINUATION, on direct reclaimable Incomplete decode, and on feed()'
         )
            ->expect([
               'shapes' => $flushResults,
               'directIncompleteFlushed' => $directIncompleteFlushed,
               'feedFlushed' => $feedFlushed,
            ])
            ->to->be([
               'shapes' => [
                  'finalData' => [
                     'sawDirty' => true,
                     'flushedInHandler' => true,
                     'dirtyCleared' => true,
                     'armedAt11' => true,
                     'o1Watches' => true,
                  ],
                  'trailingGet' => [
                     'sawDirty' => true,
                     'flushedInHandler' => true,
                     'dirtyCleared' => true,
                     'armedAt11' => true,
                     'o1Watches' => true,
                  ],
                  'trailingContinuation' => [
                     'sawDirty' => true,
                     'flushedInHandler' => true,
                     'dirtyCleared' => true,
                     'armedAt11' => true,
                     'o1Watches' => true,
                  ],
                  'partialIncomplete' => [
                     'sawDirty' => true,
                     'flushedInHandler' => true,
                     'dirtyCleared' => true,
                     'armedAt11' => true,
                     'o1Watches' => true,
                  ],
               ],
               'directIncompleteFlushed' => true,
               'feedFlushed' => true,
            ])
            ->assert();

         // B4: stage() hold() skip invariance — still runs hold()/mark() for all 5
         //     preconditions (reclaimable === false, reclaimIdle === true, $incompleteLatched,
         //     $guardExpired, $stalledSince > 0 && $incompleteAborts > 0), and still
         //     respects hold() === true (e.g. sustained SSE stream prevents mark()).
         $stageChecks = [];

         // (1) reclaimable === false -> marks reclaimable; (2) subsequent sibling opens keep anchor untouched
         [$ConnSt1, , $PeerSt1] = $open('10.42.2.5');
         $H2St1 = new Decoder_HTTP2;
         $ConnSt1->Decoder = $H2St1;
         $ConnSt1->decoded = $H2St1;
         $handshaked($H2St1, $ConnSt1);
         $drain($PeerSt1);
         $H2St1->decode($ConnSt1, $headersFrame(1, 'POST', '/st1', [], false), strlen($headersFrame(1, 'POST', '/st1', [], false)));
         $stageChecks['reclaimableFalse'] = $ReclaimableProp->getValue($H2St1) === true
            && $ReclaimIdleProp->getValue($H2St1) === false;
         $sentinelAnchor = time() - 33;
         $ReadAtProp->setValue($ConnSt1, $sentinelAnchor);
         $siblings = '';
         for ($i = 1; $i < 10; $i++) {
            $siblings .= $headersFrame(1 + ($i * 2), 'POST', "/st1/{$i}", [], false);
         }
         $H2St1->decode($ConnSt1, $siblings, strlen($siblings));
         // Clean siblings skip hold()/mark() (and short-circuit before time() once dispatched),
         // leaving sentinel readAt untouched.
         $stageChecks['siblingsSkippedMark'] = $ReadAtProp->getValue($ConnSt1) === $sentinelAnchor;

         // (2b) R1-TP-4: Direct Closure::bind stage() with reclaimable=false, reclaimIdle=false,
         //      incompleteAborts=0, guardExpired=false, dispatched=true, hadIncomplete=true
         //      flips reclaimable false -> true (proving R1-PERF-5 short-circuit never skips mark()).
         $callStage = Closure::bind(
            static function (Decoder_HTTP2 $D, TCP_Packages $P, bool $hadIncomplete): void {
               $D->stage($P, $hadIncomplete);
            },
            null,
            Decoder_HTTP2::class
         );
         $DispatchedProp->setValue($H2St1, true);
         $ReclaimableProp->setValue($H2St1, false);
         $ReclaimIdleProp->setValue($H2St1, false);
         $IncompleteAbortsProp->setValue($H2St1, 0);
         $GuardExpiredProp->setValue($H2St1, false);
         $callStage($H2St1, $ConnSt1, true);
         $stageChecks['directStageMarksReclaimable'] = $ReclaimableProp->getValue($H2St1) === true
            && $ReclaimIdleProp->getValue($H2St1) === false;

         // (3) reclaimIdle === true -> stage() transitions reclaimIdle -> false
         $ReclaimIdleProp->setValue($H2St1, true);
         $H2St1->decode($ConnSt1, $headersFrame(21, 'POST', '/st-idle', [], false), strlen($headersFrame(21, 'POST', '/st-idle', [], false)));
         $stageChecks['reclaimIdleFlipped'] = $ReclaimableProp->getValue($H2St1) === true
            && $ReclaimIdleProp->getValue($H2St1) === false;

         // (4) $incompleteLatched -> stage() clamps anchor to older streamAtSec
         $nowSt = time();
         $oldAnchor = $nowSt - 40;
         $DispatchedProp->setValue($H2St1, true);
         $StreamAtSecProp->setValue($H2St1, $oldAnchor);
         $IncompleteSinceProp->setValue($H2St1, $nowSt);
         $IncompleteAbortsProp->setValue($H2St1, 2);
         $ReadAtProp->setValue($ConnSt1, $nowSt);
         $H2St1->decode($ConnSt1, $headersFrame(23, 'POST', '/st-latched', [], false), strlen($headersFrame(23, 'POST', '/st-latched', [], false)));
         $stageChecks['latchedClamped'] = $ReadAtProp->getValue($ConnSt1) === $oldAnchor;

         // (5) $guardExpired === true -> stage() clamps anchor to older streamAtSec
         $IncompleteAbortsProp->setValue($H2St1, 0);
         $GuardExpiredProp->setValue($H2St1, true);
         $IncompleteSinceProp->setValue($H2St1, $nowSt);
         $ReadAtProp->setValue($ConnSt1, $nowSt);
         $H2St1->decode($ConnSt1, $headersFrame(25, 'POST', '/st-guard', [], false), strlen($headersFrame(25, 'POST', '/st-guard', [], false)));
         $stageChecks['guardExpiredClamped'] = $ReadAtProp->getValue($ConnSt1) === $oldAnchor;

         // (6) $stalledSince > 0 && $incompleteAborts > 0 -> stage() clamps anchor to older streamAtSec
         $GuardExpiredProp->setValue($H2St1, false);
         $StalledSinceProp->setValue($H2St1, $nowSt - 5);
         $IncompleteAbortsProp->setValue($H2St1, 1);
         $IncompleteSinceProp->setValue($H2St1, $nowSt);
         $ReadAtProp->setValue($ConnSt1, $nowSt);
         $H2St1->decode($ConnSt1, $headersFrame(27, 'POST', '/st-stalled', [], false), strlen($headersFrame(27, 'POST', '/st-stalled', [], false)));
         $stageChecks['stalledAbortClamped'] = $ReadAtProp->getValue($ConnSt1) === $oldAnchor;

         // (7) Active sustained stream (hold() === true) prevents mark() even when reclaimable === false
         [$ConnSse, , $PeerSse] = $open('10.42.2.6');
         $H2Sse = new Decoder_HTTP2;
         $ConnSse->Decoder = $H2Sse;
         $ConnSse->decoded = $H2Sse;
         $handshaked($H2Sse, $ConnSse);
         $drain($PeerSse);
         $H2Sse->decode($ConnSse, $headersFrame(1, 'GET', '/sse', [], true), strlen($headersFrame(1, 'GET', '/sse', [], true)));
         $H2Sse->Streams[1]->sustained = true;
         $ReclaimableProp->setValue($H2Sse, false);
         $H2Sse->decode($ConnSse, $headersFrame(3, 'POST', '/with-sse', [], false), strlen($headersFrame(3, 'POST', '/with-sse', [], false)));
         $stageChecks['holdTrueRespected'] = $ReclaimableProp->getValue($H2Sse) === false;

         // (8) R2-TP-1: 3 stage() fast-return negative subcases
         // (8a) dispatched=false with connectedAt=now-40, incompleteAborts=1 (< 2!) rewinds incompleteSince to connectedAt
         $nowSt2 = time();
         $DispatchedProp->setValue($H2St1, false);
         $ConnectedAtProp->setValue($H2St1, $nowSt2 - 40);
         $IncompleteSinceProp->setValue($H2St1, $nowSt2);
         $IncompleteAbortsProp->setValue($H2St1, 1);
         $ReclaimableProp->setValue($H2St1, true);
         $ReclaimIdleProp->setValue($H2St1, false);
         $GuardExpiredProp->setValue($H2St1, false);
         $StalledSinceProp->setValue($H2St1, 0);
         $callStage($H2St1, $ConnSt1, true);
         $stageChecks['undispatchedLatchedAbort'] = $IncompleteSinceProp->getValue($H2St1) === ($nowSt2 - 40);

         // (8b) hadIncomplete=false with stale incompleteSince=now-14 refreshes incompleteSince & clears idleDeadline
         $DispatchedProp->setValue($H2St1, true);
         $IncompleteAbortsProp->setValue($H2St1, 0);
         $IncompleteSinceProp->setValue($H2St1, $nowSt2 - 14);
         $IdleProp->setValue($H2St1, (int) hrtime(true) + 5_000_000_000);
         $ReclaimableProp->setValue($H2St1, true);
         $ReclaimIdleProp->setValue($H2St1, false);
         $GuardExpiredProp->setValue($H2St1, false);
         $StalledSinceProp->setValue($H2St1, 0);
         $callStage($H2St1, $ConnSt1, false);
         $stageChecks['hadIncompleteFalseRefreshes'] = $IncompleteSinceProp->getValue($H2St1) >= $nowSt2
            && $IdleProp->getValue($H2St1) === 0;

         // (8c) hadIncomplete=true with incompleteSince=0 anchors incompleteSince > 0
         $IncompleteSinceProp->setValue($H2St1, 0);
         $callStage($H2St1, $ConnSt1, true);
         $stageChecks['incompleteSinceZeroAnchored'] = $IncompleteSinceProp->getValue($H2St1) >= $nowSt2;

         // (9) R2-TP-1: 3 pipelined-re-entry (pipelineDepth > 0) decode() expiry subcases
         $getFramePipe = $headersFrame(3, 'GET', '/pipe-exp', [], true);

         // (9a) Elapsed idleDeadline (with future timerDeadline so ONLY idleDeadline branch triggers expire())
         [$ConnPe1, , $PeerPe1] = $open('10.42.2.31');
         $H2Pe1 = new Decoder_HTTP2;
         $ConnPe1->Decoder = $H2Pe1;
         $ConnPe1->decoded = $H2Pe1;
         $handshaked($H2Pe1, $ConnPe1);
         $drain($PeerPe1);
         $IdleProp->setValue($H2Pe1, (int) hrtime(true) - 1_000_000);
         $TimerProp->setValue($H2Pe1, 999);
         $TimerDeadlineProp->setValue($H2Pe1, (int) hrtime(true) + 60_000_000_000);
         $PipelineDepthProp->setValue(null, 1);
         try {
            $pe1State = $H2Pe1->decode($ConnPe1, $getFramePipe, strlen($getFramePipe));
         }
         finally {
            $PipelineDepthProp->setValue(null, 0);
         }
         $stageChecks['pipeReentryIdleExpired'] = $pe1State === States::Rejected && $ConnPe1->rejected === true;

         // (9b) Elapsed Stream->deadline / timerDeadline at pipelineDepth > 0
         [$ConnPe2, , $PeerPe2] = $open('10.42.2.32');
         $H2Pe2 = new Decoder_HTTP2;
         $ConnPe2->Decoder = $H2Pe2;
         $ConnPe2->decoded = $H2Pe2;
         $handshaked($H2Pe2, $ConnPe2);
         $drain($PeerPe2);
         $H2Pe2->decode($ConnPe2, $headersFrame(1, 'POST', '/pe2', [], false), strlen($headersFrame(1, 'POST', '/pe2', [], false)));
         $pastNs = (int) hrtime(true) - 1_000_000;
         $H2Pe2->Streams[1]->deadline = $pastNs;
         $TimerDeadlineProp->setValue($H2Pe2, $pastNs);
         $IdleProp->setValue($H2Pe2, 0);
         $PipelineDepthProp->setValue(null, 1);
         try {
            $H2Pe2->decode($ConnPe2, $getFramePipe, strlen($getFramePipe));
         }
         finally {
            $PipelineDepthProp->setValue(null, 0);
         }
         $stageChecks['pipeReentryStreamExpired'] = isSet($H2Pe2->Streams[1]) === false;

         // (9c) Elapsed outputDeadlines at pipelineDepth > 0 (with future timerDeadline so ONLY outputDeadlines !== [] triggers expire())
         [$ConnPe3, , $PeerPe3] = $open('10.42.2.33');
         $H2Pe3 = new Decoder_HTTP2;
         $ConnPe3->Decoder = $H2Pe3;
         $ConnPe3->decoded = $H2Pe3;
         $handshaked($H2Pe3, $ConnPe3);
         $drain($PeerPe3);
         $H2Pe3->decode($ConnPe3, $headersFrame(1, 'GET', '/pe3', [], true), strlen($headersFrame(1, 'GET', '/pe3', [], true)));
         $H2Pe3->Streams[1]->responded = true;
         $H2Pe3->Streams[1]->backlog = 'stalled-out';
         $H2Pe3->Streams[1]->window = 0;
         $H2Pe3->Streams[1]->drained = time() - 20;
         $OutputDeadlinesProp->setValue($H2Pe3, [1 => (int) hrtime(true) - 1_000_000]);
         $IdleProp->setValue($H2Pe3, 0);
         $TimerProp->setValue($H2Pe3, 999);
         $TimerDeadlineProp->setValue($H2Pe3, (int) hrtime(true) + 60_000_000_000);
         $PipelineDepthProp->setValue(null, 1);
         try {
            $H2Pe3->decode($ConnPe3, $getFramePipe, strlen($getFramePipe));
         }
         finally {
            $PipelineDepthProp->setValue(null, 0);
         }
         $stageChecks['pipeReentryOutputExpired'] = isSet($H2Pe3->Streams[1]) === false;

         yield new Assertion(
            description: 'B4 (stage() hold() skip + R1-PERF-5 + R2-TP-1): skips O(N^2) hold() on clean siblings, preserves mark()/clamp on all preconditions, and enforces pipelined-re-entry expiry for idle/stream/output deadlines'
         )
            ->expect($stageChecks)
            ->to->be([
               'reclaimableFalse' => true,
               'siblingsSkippedMark' => true,
               'directStageMarksReclaimable' => true,
               'reclaimIdleFlipped' => true,
               'latchedClamped' => true,
               'guardExpiredClamped' => true,
               'stalledAbortClamped' => true,
               'holdTrueRespected' => true,
               'undispatchedLatchedAbort' => true,
               'hadIncompleteFalseRefreshes' => true,
               'incompleteSinceZeroAnchored' => true,
               'pipeReentryIdleExpired' => true,
               'pipeReentryStreamExpired' => true,
               'pipeReentryOutputExpired' => true,
            ])
            ->assert();

         // B5 (R1-TP-1 + R1-PERF-1): Fast Path #2 stays fast on 16,384 B and cumulative
         //     10,000 + 8,000 B clean responses (drainProgress wraps to 0, zero park()/watch()
         //     churn), while separate isolated fall-through cases kill EVERY guard independently.
         $twoOpen = $headersFrame(1, 'POST', '/e1', [], false) . $headersFrame(3, 'POST', '/e2', [], false);
         $threeOpen = $twoOpen . $headersFrame(5, 'POST', '/e3', [], false);
         $mkB5 = static function (string $IP, bool $three = false) use ($open, $handshaked, $drain, $twoOpen, $threeOpen, $dataFrame, $IdleProp, $PipeliningProp): array {
            [$Conn, , $Peer] = $open($IP);
            $H2 = new class extends Decoder_HTTP2 {
               public int $watchCalls = 0;

               protected function watch (): void
               {
                  $this->watchCalls++;
                  parent::watch();
               }
            };
            $Conn->Decoder = $H2;
            $Conn->decoded = $H2;
            $handshaked($H2, $Conn);
            $drain($Peer);
            $batch = $three ? $threeOpen : $twoOpen;
            $H2->decode($Conn, $batch, strlen($batch));
            $H2->decode($Conn, $dataFrame(1, 'a', true), strlen($dataFrame(1, 'a', true)));
            $IdleProp->setValue($H2, (int) hrtime(true) + 15_000_000_000);
            $PipeliningProp->setValue($H2, true);
            $H2->watchCalls = 0;

            return [$Conn, $H2];
         };

         $b5 = [];
         // (a1) Single 16,384 B clean response stays on Fast Path #2 (R1-PERF-1)
         [$ConnStay16, $H2Stay16] = $mkB5('10.42.2.7');
         $DrainProgressProp->setValue($H2Stay16, 0);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('x', 16_384)), 200, HTTP_Server_CLI::$Request, [], $ConnStay16, $len);
         $b5['stay16k'] = $ReclaimableProp->getValue($H2Stay16) === false
            && $DrainProgressProp->getValue($H2Stay16) === 0
            && $H2Stay16->watchCalls === 0;

         // (a2) Cumulative 10,000 B + 8,000 B clean responses BOTH stay on Fast Path #2
         [$ConnStayCum, $H2StayCum] = $mkB5('10.42.2.8', true);
         $DrainProgressProp->setValue($H2StayCum, 0);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('x', 10_000)), 200, HTTP_Server_CLI::$Request, [], $ConnStayCum, $len);
         $after10k = $ReclaimableProp->getValue($H2StayCum) === false
            && $DrainProgressProp->getValue($H2StayCum) === 10_000
            && $H2StayCum->watchCalls === 0;
         $H2StayCum->decode($ConnStayCum, $dataFrame(3, 'b', true), strlen($dataFrame(3, 'b', true)));
         $PipeliningProp->setValue($H2StayCum, true);
         $H2StayCum->watchCalls = 0;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('y', 8_000)), 200, HTTP_Server_CLI::$Request, [], $ConnStayCum, $len);
         $b5['stayCumulative'] = $after10k
            && $ReclaimableProp->getValue($H2StayCum) === false
            && $DrainProgressProp->getValue($H2StayCum) === 0
            && $H2StayCum->watchCalls === 0;

         // (b1) Expired idleDeadline alone (fresh incompleteSince -> falls through to park()/guard(),
         //      flips reclaimable false -> true, and re-arms fresh idleDeadline > now)
         [$ConnExp, $H2Exp] = $mkB5('10.42.2.9');
         $expiredTs = (int) hrtime(true) - 1_000_000;
         $IdleProp->setValue($H2Exp, $expiredTs);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnExp, $len);
         $b5['expiredIdleDeadline'] = $ReclaimableProp->getValue($H2Exp) === true
            && $IdleProp->getValue($H2Exp) > $expiredTs;

         // (b2) $now - $incompleteSince >= $idleTimeout (with idleDeadline === 0)
         [$ConnAge, $H2Age] = $mkB5('10.42.2.10');
         $IdleProp->setValue($H2Age, 0);
         $IncompleteSinceProp->setValue($H2Age, time() - 20);
         $len = null;
         $wireAge = Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnAge, $len);
         $b5['expiredIncompleteSince'] = $wireAge === '' && $ConnAge->rejected === true;

         // (b3) $incompleteSince === 0 (with $idleTimeout > 0)
         [$ConnZeroInc, $H2ZeroInc] = $mkB5('10.42.2.11');
         $IdleProp->setValue($H2ZeroInc, 0);
         $IncompleteSinceProp->setValue($H2ZeroInc, 0);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnZeroInc, $len);
         $b5['zeroIncompleteSince'] = $ReclaimableProp->getValue($H2ZeroInc) === true
            && $IncompleteSinceProp->getValue($H2ZeroInc) > 0;

         // (b4) $reclaimIdle === true
         [$ConnIdleFlag, $H2IdleFlag] = $mkB5('10.42.2.12');
         $ReclaimableProp->setValue($H2IdleFlag, true);
         $ReclaimIdleProp->setValue($H2IdleFlag, true);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnIdleFlag, $len);
         $b5['reclaimIdleTrue'] = $ReclaimableProp->getValue($H2IdleFlag) === true
            && $ReclaimIdleProp->getValue($H2IdleFlag) === false;

         // (b5) $Package->closeAfterWrite === true (with FLAG_WATCH_DIRTY set)
         [$ConnCloseAfter, $H2CloseAfter] = $mkB5('10.42.2.13');
         $CountersProp->setValue($H2CloseAfter, (int) $CountersProp->getValue($H2CloseAfter) | $FLAG_WATCH_DIRTY);
         $ConnCloseAfter->closeAfterWrite = true;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnCloseAfter, $len);
         $b5['closeAfterWrite'] = $ReclaimableProp->getValue($H2CloseAfter) === true
            && ((int) $CountersProp->getValue($H2CloseAfter) & $FLAG_WATCH_DIRTY) === 0;

         // (b6) Parked sibling (opened=2, incompleteCount=1 -> outputDeadlines[3] armed)
         [$ConnParkedSib, $H2ParkedSib] = $mkB5('10.42.2.14', true);
         $H2ParkedSib->Streams[3]->ended = true;
         $H2ParkedSib->Streams[3]->responded = true;
         $H2ParkedSib->Streams[3]->backlog = 'parked-body';
         $H2ParkedSib->Streams[3]->window = 0;
         $H2ParkedSib->Streams[3]->drained = time();
         $IncompleteCountProp->setValue($H2ParkedSib, 1);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnParkedSib, $len);
         $parkedDeadlines = (array) $OutputDeadlinesProp->getValue($H2ParkedSib);
         $b5['parkedSibling'] = $ReclaimableProp->getValue($H2ParkedSib) === true
            && isSet($parkedDeadlines[3]);

         // (b7) Stale outputDeadlines entry pruned to []
         [$ConnStaleOut, $H2StaleOut] = $mkB5('10.42.2.15');
         $OutputDeadlinesProp->setValue($H2StaleOut, [99 => (int) hrtime(true) + 5_000_000_000]);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnStaleOut, $len);
         $b5['staleOutputDeadlines'] = $ReclaimableProp->getValue($H2StaleOut) === true
            && $OutputDeadlinesProp->getValue($H2StaleOut) === [];

         // (b8) Remote->window = 4_096 (with H2->window = 65_535)
         [$ConnLowRem, $H2LowRem] = $mkB5('10.42.2.16');
         $H2LowRem->window = 65_535;
         $H2LowRem->Remote->window = 4_096;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnLowRem, $len);
         $b5['lowRemoteWindow'] = $ReclaimableProp->getValue($H2LowRem) === true;

         // (b9) H2->window = 4_096 (with Remote->window = 65_535)
         [$ConnLowWin, $H2LowWin] = $mkB5('10.42.2.17');
         $H2LowWin->window = 4_096;
         $H2LowWin->Remote->window = 65_535;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnLowWin, $len);
         $b5['lowConnWindow'] = $ReclaimableProp->getValue($H2LowWin) === true;

         // (b10) guardExpired = true alone
         [$ConnGuardExp, $H2GuardExp] = $mkB5('10.42.2.18');
         $GuardExpiredProp->setValue($H2GuardExp, true);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnGuardExp, $len);
         $b5['guardExpired'] = $ReclaimableProp->getValue($H2GuardExp) === true;

         // (b11) stalledSince > 0 alone (incompleteAborts = 0)
         [$ConnStallOnly, $H2StallOnly] = $mkB5('10.42.2.19');
         $StalledSinceProp->setValue($H2StallOnly, time() - 1);
         $IncompleteAbortsProp->setValue($H2StallOnly, 0);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnStallOnly, $len);
         $b5['stalledSinceOnly'] = $ReclaimableProp->getValue($H2StallOnly) === true;

         // (b12) incompleteAborts > 0 alone (stalledSince = 0)
         [$ConnAbortOnly, $H2AbortOnly] = $mkB5('10.42.2.20');
         $StalledSinceProp->setValue($H2AbortOnly, 0);
         $IncompleteAbortsProp->setValue($H2AbortOnly, 1);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnAbortOnly, $len);
         $b5['incompleteAbortsOnly'] = $ReclaimableProp->getValue($H2AbortOnly) === true;

         // (b13) R2-TP-4: relayingFalse — direct decode() with 2 DATA frames outside reading()
         //       sets FLAG_HAS_MORE = 1, but frame() falls through Fast Path #2 to reclaimable = true
         [$ConnRelFalse, , $PeerRelFalse] = $open('10.42.2.34');
         $H2RelFalse = new Decoder_HTTP2;
         $ConnRelFalse->Decoder = $H2RelFalse;
         $ConnRelFalse->decoded = $H2RelFalse;
         $handshaked($H2RelFalse, $ConnRelFalse);
         $drain($PeerRelFalse);
         $H2RelFalse->decode($ConnRelFalse, $twoOpen, strlen($twoOpen));
         $twoData = $dataFrame(1, 'a', true) . $dataFrame(3, 'b', true);
         $H2RelFalse->decode($ConnRelFalse, $twoData, strlen($twoData));
         $relFalseHasMoreBefore = ((int) $CountersProp->getValue($H2RelFalse) & $FLAG_HAS_MORE) !== 0
            && $PipeliningProp->getValue($H2RelFalse) === false;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnRelFalse, $len);
         $b5['relayingFalse'] = $relFalseHasMoreBefore
            && $ReclaimableProp->getValue($H2RelFalse) === true
            && ((int) $CountersProp->getValue($H2RelFalse) & $FLAG_HAS_MORE) === 0;

         // (b14) R2-TP-4: stayIdleZeroFresh — connectionIdleTimeout=15, idleDeadline=0,
         //       incompleteSince=time(), pipelining=true stays on Fast Path #2 with watchCalls === 0
         [$ConnStayZero, $H2StayZero] = $mkB5('10.42.2.35');
         $IdleProp->setValue($H2StayZero, 0);
         $IncompleteSinceProp->setValue($H2StayZero, time());
         $H2StayZero->watchCalls = 0;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnStayZero, $len);
         $b5['stayIdleZeroFresh'] = $ReclaimableProp->getValue($H2StayZero) === false
            && $H2StayZero->watchCalls === 0;

         // (b15) R2-TP-4: stayParkedClearsHasMore — window=0 after FLAG_HAS_MORE=1 clears FLAG_HAS_MORE
         [$ConnParkHM, , $PeerParkHM] = $open('10.42.2.36');
         $H2ParkHM = new Decoder_HTTP2;
         $ConnParkHM->Decoder = $H2ParkHM;
         $ConnParkHM->decoded = $H2ParkHM;
         $handshaked($H2ParkHM, $ConnParkHM);
         $drain($PeerParkHM);
         $H2ParkHM->decode($ConnParkHM, $twoOpen, strlen($twoOpen));
         $H2ParkHM->decode($ConnParkHM, $twoData, strlen($twoData));
         $parkHmBefore = ((int) $CountersProp->getValue($H2ParkHM) & $FLAG_HAS_MORE) !== 0;
         $H2ParkHM->Streams[1]->window = 0;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'park-hm'), 200, HTTP_Server_CLI::$Request, [], $ConnParkHM, $len);
         $b5['stayParkedClearsHasMore'] = $parkHmBefore
            && ((int) $CountersProp->getValue($H2ParkHM) & $FLAG_HAS_MORE) === 0
            && isSet($H2ParkHM->Streams[1]);

         yield new Assertion(
            description: 'B5 (R1-TP-1 + R1-PERF-1 + R2-TP-4): 16 KiB, cumulative, and idleDeadline=0 fresh responses stay on Fast Path #2 while every safety guard (including relaying=false and parked FLAG_HAS_MORE clear) triggers fall-through'
         )
            ->expect($b5)
            ->to->be([
               'stay16k' => true,
               'stayCumulative' => true,
               'expiredIdleDeadline' => true,
               'expiredIncompleteSince' => true,
               'zeroIncompleteSince' => true,
               'reclaimIdleTrue' => true,
               'closeAfterWrite' => true,
               'parkedSibling' => true,
               'staleOutputDeadlines' => true,
               'lowRemoteWindow' => true,
               'lowConnWindow' => true,
               'guardExpired' => true,
               'stalledSinceOnly' => true,
               'incompleteAbortsOnly' => true,
               'relayingFalse' => true,
               'stayIdleZeroFresh' => true,
               'stayParkedClearsHasMore' => true,
            ])
            ->assert();

         // B6 (R1-PERF-1 + R1-CC-1 + R1-CC-3 + R1-CC-4):
         //    - R1-PERF-1: 100-stream pipelined POST batch at 16,384 B with idle=15 in BOTH
         //      FIFO and LIFO orders completes in O(1) (<= 4) defers/cancels/watches;
         //    - R1-CC-1: Variant A (GET + POST + POST -> aged incompleteSince) and Variant B
         //      (4096 B DATA clearing idleDeadline -> aged incompleteSince) reject with GOAWAY
         //      idle timeout and NEVER dispatch Stream 5;
         //    - R1-CC-3: pipelined DATA(1)+DATA(3)+RST_STREAM(5) + resume() keeps parkedResponse=false,
         //      preserves controlWrote, and does NOT refresh streamAtSec/readAt;
         //    - R1-CC-4: EAGAIN backpressure + closeConnection=true (closeAfterWrite=true) falls
         //      through Fast Path #2 (flushing FLAG_WATCH_DIRTY, marking reclaimable, arming
         //      timerDeadline for remaining Stream 5) AND Fast Path #1 (marking reclaimable).
         $CountingSelect = new class ($Collection) extends Select {
            public int $deferCount = 0;
            public int $cancelCount = 0;

            public function defer (int|float $deadline, Closure $Callback): int
            {
               $this->deferCount++;

               return parent::defer($deadline, $Callback);
            }

            public function cancel (int $id): bool
            {
               $this->cancelCount++;

               return parent::cancel($id);
            }
         };
         TCP_Server_CLI::$Event = $CountingSelect;
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         $perf1Results = [];
         $body16k = str_repeat('p', 16_384);
         foreach (['FIFO', 'LIFO'] as $order) {
            $SelectTimersProp->setValue($CountingSelect, new Timers);
            $CountingSelect->deferCount = 0;
            $CountingSelect->cancelCount = 0;
            [$Conn100, $Sock100, $Peer100] = $open('10.42.2.21');
            $H2_100 = new class extends Decoder_HTTP2 {
               public int $watchCalls = 0;

               protected function watch (): void
               {
                  $this->watchCalls++;
                  parent::watch();
               }
            };
            $Conn100->Decoder = $H2_100;
            $Conn100->decoded = $H2_100;
            $handshaked($H2_100, $Conn100);
            $drain($Peer100);
            $H2_100->window = 10 * 1024 * 1024;
            $H2_100->Remote->window = 10 * 1024 * 1024;
            $H2_100->Remote->frame = 16_384;
            $H2_100->watchCalls = 0;
            $CountingSelect->deferCount = 0;
            $CountingSelect->cancelCount = 0;

            $out100 = 0;
            SAPI::$Handler = static function (Request $Req, Response $Res) use ($body16k, $Peer100, $drain, &$out100): Response {
               $out100 += strlen($drain($Peer100));

               return $Res(code: 200, body: $body16k);
            };
            $wire100 = '';
            for ($i = 0; $i < 100; $i++) {
               $wire100 .= $headersFrame(1 + ($i * 2), 'POST', "/p100/{$i}", [], false);
            }
            if ($order === 'FIFO') {
               for ($i = 0; $i < 100; $i++) {
                  $wire100 .= $dataFrame(1 + ($i * 2), "d{$i}", true);
               }
            }
            else {
               for ($i = 99; $i >= 0; $i--) {
                  $wire100 .= $dataFrame(1 + ($i * 2), "d{$i}", true);
               }
            }
            fwrite($Peer100, $wire100);
            $Conn100->reading($Sock100);
            $out100 += strlen($drain($Peer100));
            $perf1Results[$order] = [
               'opened' => $H2_100->opened,
               'outOk' => $out100 >= 100 * 16_384,
               'reclaimable' => $ReclaimableProp->getValue($H2_100),
               'reclaimIdle' => $ReclaimIdleProp->getValue($H2_100),
               'dirtyCleared' => ((int) $CountersProp->getValue($H2_100) & $FLAG_WATCH_DIRTY) === 0,
               'hasMoreCleared' => ((int) $CountersProp->getValue($H2_100) & $FLAG_HAS_MORE) === 0,
               'o1' => $H2_100->watchCalls <= 4
                  && $CountingSelect->deferCount <= 4
                  && $CountingSelect->cancelCount <= 4,
            ];
         }
         $CountingSelect->destroy();
         TCP_Server_CLI::$Event = $Select;

         // R1-CC-1 Variant A: GET(1) + POST(3) + POST(5), simulated incompleteSince = time() - 2,
         // pipelined DATA(3, END) + DATA(5, END) with connectionIdleTimeout = 1 -> GOAWAY idle timeout,
         // Stream 5 NEVER dispatched!
         TCP_Server_CLI::$connectionIdleTimeout = 1;
         [$ConnCC1a, $SockCC1a, $PeerCC1a] = $open('10.42.2.22');
         $H2CC1a = new Decoder_HTTP2;
         $ConnCC1a->Decoder = $H2CC1a;
         $ConnCC1a->decoded = $H2CC1a;
         $handshaked($H2CC1a, $ConnCC1a);
         $drain($PeerCC1a);
         $cc1aStreams = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$cc1aStreams): Response {
            $cc1aStreams[] = $Req->stream;

            return $Res(code: 200, body: "s{$Req->stream}");
         };
         fwrite($PeerCC1a, $headersFrame(1, 'GET', '/cc1a-get', [], true));
         $ConnCC1a->reading($SockCC1a);
         $drain($PeerCC1a);
         fwrite($PeerCC1a, $headersFrame(3, 'POST', '/cc1a-3', [], false) . $headersFrame(5, 'POST', '/cc1a-5', [], false));
         $ConnCC1a->reading($SockCC1a);
         $drain($PeerCC1a);
         $IncompleteSinceProp->setValue($H2CC1a, time() - 2);
         $IdleProp->setValue($H2CC1a, 0);
         fwrite($PeerCC1a, $dataFrame(3, 'd3', true) . $dataFrame(5, 'd5', true));
         $ConnCC1a->reading($SockCC1a);
         $cc1aWire = $drain($PeerCC1a);
         [$cc1aFrames] = $parseFrames($cc1aWire);
         $cc1aGoawayIdle = false;
         foreach ($cc1aFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY && str_contains($fr['payload'], 'idle timeout')) {
               $cc1aGoawayIdle = true;
            }
         }
         $r1cc1a = $cc1aStreams === [1, 3] && $ConnCC1a->rejected === true && $cc1aGoawayIdle;

         // R1-CC-1 Variant B: 4096 B DATA(3, END) clears idleDeadline=0, handler ages incompleteSince
         // to time()-2 -> Fast Path #2 falls through -> GOAWAY idle timeout, Stream 5 NEVER dispatched!
         [$ConnCC1b, $SockCC1b, $PeerCC1b] = $open('10.42.2.23');
         $H2CC1b = new Decoder_HTTP2;
         $ConnCC1b->Decoder = $H2CC1b;
         $ConnCC1b->decoded = $H2CC1b;
         $handshaked($H2CC1b, $ConnCC1b);
         $drain($PeerCC1b);
         $cc1bStreams = [];
         $cc1bIdleZeroInHandler = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            &$cc1bStreams, &$cc1bIdleZeroInHandler, $H2CC1b, $IdleProp, $IncompleteSinceProp
         ): Response {
            $cc1bStreams[] = $Req->stream;
            if ($Req->stream === 3) {
               $cc1bIdleZeroInHandler = $IdleProp->getValue($H2CC1b) === 0;
               $IncompleteSinceProp->setValue($H2CC1b, time() - 2);
            }

            return $Res(code: 200, body: "b{$Req->stream}");
         };
         fwrite($PeerCC1b, $headersFrame(1, 'GET', '/cc1b-get', [], true));
         $ConnCC1b->reading($SockCC1b);
         $drain($PeerCC1b);
         fwrite($PeerCC1b, $headersFrame(3, 'POST', '/cc1b-3', [], false) . $headersFrame(5, 'POST', '/cc1b-5', [], false));
         $ConnCC1b->reading($SockCC1b);
         $drain($PeerCC1b);
         $IdleProp->setValue($H2CC1b, (int) hrtime(true) + 15_000_000_000);
         fwrite($PeerCC1b, $dataFrame(3, str_repeat('q', 4_096), true) . $dataFrame(5, 'd5', true));
         $ConnCC1b->reading($SockCC1b);
         $cc1bWire = $drain($PeerCC1b);
         [$cc1bFrames] = $parseFrames($cc1bWire);
         $cc1bGoawayIdle = false;
         foreach ($cc1bFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY && str_contains($fr['payload'], 'idle timeout')) {
               $cc1bGoawayIdle = true;
            }
         }
         $r1cc1b = $cc1bIdleZeroInHandler && $cc1bStreams === [1, 3] && $ConnCC1b->rejected === true && $cc1bGoawayIdle;

         // R1-CC-3: Pipelined DATA(1) + DATA(3) + RST_STREAM(5) followed by resume() leaves
         // parkedResponse === false, preserves controlWrote, and does NOT refresh streamAtSec/readAt.
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         [$ConnCC3, $SockCC3, $PeerCC3] = $open('10.42.2.24');
         $H2CC3 = new Decoder_HTTP2;
         $ConnCC3->Decoder = $H2CC3;
         $ConnCC3->decoded = $H2CC3;
         $handshaked($H2CC3, $ConnCC3);
         $drain($PeerCC3);
         $cc3PostStream1 = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H2CC3, $ControlWroteProp, $ParkedResponseProp, &$cc3PostStream1): Response {
            if ($Req->stream === 3) {
               $cc3PostStream1 = [
                  'parkedAfter1' => $ParkedResponseProp->getValue($H2CC3),
                  'controlAfter1' => $ControlWroteProp->getValue($H2CC3),
               ];
            }

            return $Res(code: 200, body: "c3:{$Req->stream}");
         };
         fwrite($PeerCC3, $threeOpen);
         $ConnCC3->reading($SockCC3);
         $drain($PeerCC3);
         $ControlWroteProp->setValue($H2CC3, true);
         $rst5Frame = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value));
         fwrite($PeerCC3, $dataFrame(1, 'a', true) . $dataFrame(3, 'b', true) . $rst5Frame);
         $ConnCC3->reading($SockCC3);
         $drain($PeerCC3);
         $oldSec = time() - 30;
         $StreamAtSecProp->setValue($H2CC3, $oldSec);
         $ReadAtProp->setValue($ConnCC3, $oldSec);
         $ReclaimableProp->setValue($H2CC3, true);
         $ReclaimIdleProp->setValue($H2CC3, true);
         $H2CC3->resume();
         $r1cc3 = ($cc3PostStream1['parkedAfter1'] ?? true) === false
            && ($cc3PostStream1['controlAfter1'] ?? false) === true
            && $ParkedResponseProp->getValue($H2CC3) === false
            && $ControlWroteProp->getValue($H2CC3) === true
            && $StreamAtSecProp->getValue($H2CC3) === $oldSec
            && $ReadAtProp->getValue($ConnCC3) === $oldSec;

         // R1-CC-4: EAGAIN backpressure + closeConnection=true (closeAfterWrite=true) falls
         // through Fast Path #2 (flushing FLAG_WATCH_DIRTY, marking reclaimable, arming
         // timerDeadline on remaining Stream 5) AND Fast Path #1 (marking reclaimable).
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         [$ConnCC4, $SockCC4, $PeerCC4] = $open('10.42.2.25');
         $H2CC4 = new Decoder_HTTP2;
         $ConnCC4->Decoder = $H2CC4;
         $ConnCC4->decoded = $H2CC4;
         $handshaked($H2CC4, $ConnCC4);
         $drain($PeerCC4);
         $cc4Streams = [];
         $cc4SawDirtyBeforeClose = false;
         $saturate = static function (mixed $Sock): void {
            if (is_resource($Sock)) {
               $pad = str_repeat('z', 65_536);
               while (($w = @fwrite($Sock, $pad)) !== false && $w > 0) {
                  // Fill kernel send buffer for real EAGAIN backpressure
               }
            }
         };
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $SockCC4, $H2CC4, $CountersProp, $FLAG_WATCH_DIRTY, $saturate, &$cc4Streams, &$cc4SawDirtyBeforeClose
         ): Response {
            $cc4Streams[] = $Req->stream;
            if ($Req->stream === 3) {
               $cc4SawDirtyBeforeClose = ((int) $CountersProp->getValue($H2CC4) & $FLAG_WATCH_DIRTY) !== 0;
               $saturate($SockCC4);
               $Req->closeConnection = true;
            }

            return $Res(code: 200, body: '');
         };
         fwrite($PeerCC4, $threeOpen . $dataFrame(1, 'a', true) . $dataFrame(3, 'b', true) . $dataFrame(5, 'c', true));
         $ConnCC4->reading($SockCC4);
         $drain($PeerCC4);
         $r1cc4Fp2 = $cc4SawDirtyBeforeClose
            && $cc4Streams === [1, 3]
            && $ConnCC4->closeAfterDrain === true
            && ((int) $CountersProp->getValue($H2CC4) & $FLAG_WATCH_DIRTY) === 0
            && $ReclaimableProp->getValue($H2CC4) === true
            && isSet($H2CC4->Streams[5])
            && $TimerDeadlineProp->getValue($H2CC4) === $H2CC4->Streams[5]->deadline;

         [$ConnCC4b, $SockCC4b, $PeerCC4b] = $open('10.42.2.26');
         $H2CC4b = new Decoder_HTTP2;
         $ConnCC4b->Decoder = $H2CC4b;
         $ConnCC4b->decoded = $H2CC4b;
         $handshaked($H2CC4b, $ConnCC4b);
         $drain($PeerCC4b);
         $cc4bStreams = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($SockCC4b, $saturate, &$cc4bStreams): Response {
            $cc4bStreams[] = $Req->stream;
            if ($Req->stream === 3) {
               $saturate($SockCC4b);
               $Req->closeConnection = true;
            }

            return $Res(code: 200, body: '');
         };
         fwrite(
            $PeerCC4b,
            $headersFrame(1, 'GET', '/c4-1', [], true)
            . $headersFrame(3, 'GET', '/c4-3', [], true)
            . $headersFrame(5, 'GET', '/c4-5', [], true)
         );
         $ConnCC4b->reading($SockCC4b);
         $drain($PeerCC4b);
         $r1cc4Fp1 = $cc4bStreams === [1, 3]
            && $ConnCC4b->closeAfterDrain === true
            && $H2CC4b->opened === 0
            && $ReclaimableProp->getValue($H2CC4b) === true
            && $ReclaimIdleProp->getValue($H2CC4b) === true;

         // R2-TP-4: startOffset=0 pipelined GET(3)+DATA(1) AND HEADERS+CONTINUATION(3)+DATA(1)
         //          with open POST(1) stay on Fast Path #2 with watchCalls === 1.
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         $r2tp4Pipelines = [];
         foreach (['getPlusData', 'contPlusData'] as $pipeKind) {
            [$ConnTp4, $SockTp4, $PeerTp4] = $open('10.42.2.37');
            $H2Tp4 = new class extends Decoder_HTTP2 {
               public int $watchCalls = 0;

               protected function watch (): void
               {
                  $this->watchCalls++;
                  parent::watch();
               }
            };
            $ConnTp4->Decoder = $H2Tp4;
            $ConnTp4->decoded = $H2Tp4;
            $handshaked($H2Tp4, $ConnTp4);
            $drain($PeerTp4);
            fwrite($PeerTp4, $headersFrame(1, 'POST', '/tp4-post', [], false));
            $ConnTp4->reading($SockTp4);
            $drain($PeerTp4);
            $H2Tp4->watchCalls = 0;

            $tp4Streams = [];
            SAPI::$Handler = static function (Request $Req, Response $Res) use (&$tp4Streams): Response {
               $tp4Streams[] = $Req->stream;

               return $Res(code: 200, body: "tp4:{$Req->stream}");
            };
            if ($pipeKind === 'getPlusData') {
               $pipeBytes = $headersFrame(3, 'GET', '/tp4-get', [], true) . $dataFrame(1, 'body1', true);
            }
            else {
               $tp4Block = HPACK::encode([
                  [':method', 'GET'],
                  [':scheme', 'http'],
                  [':path', '/tp4-cont'],
                  [':authority', 'phase4b.test'],
               ]);
               $tp4Split = (int) (strlen($tp4Block) / 2);
               $pipeBytes = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 3, substr($tp4Block, 0, $tp4Split))
                  . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 3, substr($tp4Block, $tp4Split))
                  . $dataFrame(1, 'body1', true);
            }
            fwrite($PeerTp4, $pipeBytes);
            $ConnTp4->reading($SockTp4);
            $drain($PeerTp4);
            $r2tp4Pipelines[$pipeKind] = $tp4Streams === [3, 1]
               && $H2Tp4->opened === 0
               && $H2Tp4->watchCalls === 1
               && $ReclaimableProp->getValue($H2Tp4) === true
               && $ReclaimIdleProp->getValue($H2Tp4) === true;
         }

         // R2-SEC-1:
         //   (a) Feeding::feed()-buffered multi-frame ConnB (consumed <= 0) leaves
         //       FLAG_HAS_MORE === 0 and OffsetDecoder === null across DATA, HEADERS, & CONTINUATION;
         //   (b) Even if FLAG_HAS_MORE is forced on ConnB while unrelated ConnA is actively inside
         //       Packages::relay() (TCP_Packages::$Relaying === $ConnA), completing ConnB via
         //       Encoder_HTTP2::frame() does NOT misfire Fast Path #2 (ConnB marks reclaimable=true
         //       and arms idleDeadline > 0!), and nested reading() preserves/restores $Relaying.
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         [$ConnFeedB, , $PeerFeedB] = $open('10.42.2.38');
         $H2FeedB = new Decoder_HTTP2;
         $ConnFeedB->Decoder = $H2FeedB;
         $ConnFeedB->decoded = $H2FeedB;
         $handshaked($H2FeedB, $ConnFeedB);
         $drain($PeerFeedB);
         $H2FeedB->decode($ConnFeedB, $twoOpen, strlen($twoOpen));
         $feedContBlock = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/feed-cont'],
            [':authority', 'phase4b.test'],
         ]);
         $feedContSplit = (int) (strlen($feedContBlock) / 2);
         $feedPayloads = [
            'data' => $dataFrame(1, 'f1', true) . $dataFrame(3, 'f3', true),
            'headers' => $headersFrame(5, 'GET', '/feed-get', [], true) . $dataFrame(3, 'f3', true),
            'continuation' => Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 7, substr($feedContBlock, 0, $feedContSplit))
               . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 7, substr($feedContBlock, $feedContSplit))
               . $dataFrame(3, 'f3', true),
         ];
         $feedChecks = [];
         foreach ($feedPayloads as $feedStep => $feedWire) {
            $H2FeedB->feed($feedWire);
            $stFeed = $H2FeedB->decode($ConnFeedB, '', 0);
            $feedChecks[$feedStep] = $stFeed === States::Complete
               && $ConnFeedB->consumed <= 0
               && ((int) $CountersProp->getValue($H2FeedB) & $FLAG_HAS_MORE) === 0
               && $OffsetDecoderProp->getValue($ConnFeedB) === null;
         }

         [$ConnRelA, $SockRelA, $PeerRelA] = $open('10.42.2.39');
         $H2RelA = new Decoder_HTTP2;
         $ConnRelA->Decoder = $H2RelA;
         $ConnRelA->decoded = $H2RelA;
         $handshaked($H2RelA, $ConnRelA);
         $drain($PeerRelA);

         [$ConnRelB, $SockRelB, $PeerRelB] = $open('10.42.2.40');
         $H2RelB = new Decoder_HTTP2;
         $ConnRelB->Decoder = $H2RelB;
         $ConnRelB->decoded = $H2RelB;
         $handshaked($H2RelB, $ConnRelB);
         $drain($PeerRelB);
         $H2RelB->decode($ConnRelB, $twoOpen, strlen($twoOpen));
         $H2RelB->decode($ConnRelB, $dataFrame(1, 'b1', true), strlen($dataFrame(1, 'b1', true)));
         $ReqRelB = HTTP_Server_CLI::$Request;
         $ReclaimableProp->setValue($H2RelB, false);
         $IdleProp->setValue($H2RelB, 0);
         // Force FLAG_HAS_MORE on ConnB while ConnA will be the sole active Packages::$Relaying!
         $CountersProp->setValue($H2RelB, (int) $CountersProp->getValue($H2RelB) | $FLAG_HAS_MORE);

         [$ConnNestedC, $SockNestedC, $PeerNestedC] = $open('10.42.2.41');
         $H2NestedC = new Decoder_HTTP2;
         $ConnNestedC->Decoder = $H2NestedC;
         $ConnNestedC->decoded = $H2NestedC;
         $handshaked($H2NestedC, $ConnNestedC);
         $drain($PeerNestedC);
         fwrite($PeerNestedC, $headersFrame(1, 'GET', '/nested-c', [], true));

         $crossRelAObserved = false;
         $nestedRelNullInside = false;
         $crossRelARestored = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $ConnRelA, $ConnRelB, $ReqRelB, $ConnNestedC, $SockNestedC,
            $RelayingProp, &$crossRelAObserved, &$nestedRelNullInside, &$crossRelARestored
         ): Response {
            if ($Req->URI === '/rel-a1') {
               $crossRelAObserved = $RelayingProp->getValue(null) === $ConnRelA;
               $lenB = null;
               Encoder_HTTP2::frame(new Response(code: 200, body: 'b-resp'), 200, $ReqRelB, [], $ConnRelB, $lenB);
               // Exercise nested re-entrant reading() guard preserving/restoring $Relaying
               $ConnNestedC->reading($SockNestedC);
               $crossRelARestored = $RelayingProp->getValue(null) === $ConnRelA;
            }
            else if ($Req->URI === '/nested-c') {
               $nestedRelNullInside = $RelayingProp->getValue(null) === null;
            }

            return $Res(code: 200, body: "ok:{$Req->URI}");
         };
         fwrite($PeerRelA, $headersFrame(1, 'GET', '/rel-a1', [], true) . $headersFrame(3, 'GET', '/rel-a3', [], true));
         $ConnRelA->reading($SockRelA);
         $drain($PeerRelA);
         $drain($PeerNestedC);
         $r2sec1 = [
            'feedData' => $feedChecks['data'],
            'feedHeaders' => $feedChecks['headers'],
            'feedContinuation' => $feedChecks['continuation'],
            'crossRelAObserved' => $crossRelAObserved,
            'nestedRelNullInside' => $nestedRelNullInside,
            'crossRelARestored' => $crossRelARestored,
            'relayingCleared' => $RelayingProp->getValue(null) === null,
            'pipeliningCleared' => $PipeliningStaticProp->getValue(null) === false,
            'connBReclaimable' => $ReclaimableProp->getValue($H2RelB) === true,
            'connBIdleArmed' => $IdleProp->getValue($H2RelB) > 0,
            'connBHasMoreCleared' => ((int) $CountersProp->getValue($H2RelB) & $FLAG_HAS_MORE) === 0,
         ];

         yield new Assertion(
            description: 'B6 (R1-PERF-1 + R1-CC-1/3/4 + R2-TP-4 + R2-SEC-1): 100-stream 16 KiB POSTs stay O(1), aged idle aborts, RST+resume clocks, closeAfterWrite flushes, startOffset=0 GET/CONT pipelines hit watchCalls=1, and per-Package $Relaying blocks feed()/cross-conn misfires'
         )
            ->expect([
               'perf1' => $perf1Results,
               'r1cc1a' => $r1cc1a,
               'r1cc1b' => $r1cc1b,
               'r1cc3' => $r1cc3,
               'r1cc4Fp2' => $r1cc4Fp2,
               'r1cc4Fp1' => $r1cc4Fp1,
               'r2tp4Pipelines' => $r2tp4Pipelines,
               'r2sec1' => $r2sec1,
            ])
            ->to->be([
               'perf1' => [
                  'FIFO' => [
                     'opened' => 0,
                     'outOk' => true,
                     'reclaimable' => true,
                     'reclaimIdle' => true,
                     'dirtyCleared' => true,
                     'hasMoreCleared' => true,
                     'o1' => true,
                  ],
                  'LIFO' => [
                     'opened' => 0,
                     'outOk' => true,
                     'reclaimable' => true,
                     'reclaimIdle' => true,
                     'dirtyCleared' => true,
                     'hasMoreCleared' => true,
                     'o1' => true,
                  ],
               ],
               'r1cc1a' => true,
               'r1cc1b' => true,
               'r1cc3' => true,
               'r1cc4Fp2' => true,
               'r1cc4Fp1' => true,
               'r2tp4Pipelines' => [
                  'getPlusData' => true,
                  'contPlusData' => true,
               ],
               'r2sec1' => [
                  'feedData' => true,
                  'feedHeaders' => true,
                  'feedContinuation' => true,
                  'crossRelAObserved' => true,
                  'nestedRelNullInside' => true,
                  'crossRelARestored' => true,
                  'relayingCleared' => true,
                  'pipeliningCleared' => true,
                  'connBReclaimable' => true,
                  'connBIdleArmed' => true,
                  'connBHasMoreCleared' => true,
               ],
            ])
            ->assert();

         // ==================================================================
         // (C) Packed $weighCache (O(1) Decoder_HTTP2::weigh() + Overflow Boundaries)
         // ==================================================================
         $callWeigh = Closure::bind(
            static fn (Decoder_HTTP2 $D): int => $D->weigh(),
            null,
            Decoder_HTTP2::class
         );
         $callExpire = Closure::bind(
            static fn (Decoder_HTTP2 $D): bool => $D->expire(),
            null,
            Decoder_HTTP2::class
         );
         $callFail = Closure::bind(
            static fn (Decoder_HTTP2 $D, TCP_Packages $P): States => $D->fail($P, Errors::Protocol, 'test-fail'),
            null,
            Decoder_HTTP2::class
         );
         $callPump = Closure::bind(
            static function (Decoder_HTTP2 $D, TCP_Packages $P): void {
               $D->pump($P);
            },
            null,
            Decoder_HTTP2::class
         );
         $exactWeigh = static function (Decoder_HTTP2 $D): int {
            $sum = $D->Buffers->retained + $D->HPACKBuffers->retained;
            foreach ($D->Streams as $S) {
               $sum = $S->Buffers->retained > PHP_INT_MAX - $sum
                  ? PHP_INT_MAX
                  : $sum + $S->Buffers->retained;
            }

            return $sum;
         };

         $exactStreamSum = static function (Decoder_HTTP2 $D): int {
            $sum = 0;
            foreach ($D->Streams as $S) {
               $sum = $S->Buffers->retained > PHP_INT_MAX - $sum
                  ? PHP_INT_MAX
                  : $sum + $S->Buffers->retained;
            }

            return $sum;
         };
         $cacheExact = static function (Decoder_HTTP2 $D) use ($WeighCacheProp, $BuffersEpochProp, $exactStreamSum): bool {
            $cache = (int) $WeighCacheProp->getValue($D);

            return $cache >= 0
               && ($cache >> 48) === (int) $BuffersEpochProp->getValue(null)
               && (($cache >> 32) & 0xFFFF) === count($D->Streams)
               && ($cache & 0xFFFF_FFFF) === $exactStreamSum($D);
         };
         $getEncoderCharge = static function (): Closure {
            $BoundProp = new ReflectionProperty(Encoder_HTTP2::class, 'reboundBound');
            if ($BoundProp->getValue(null) === false) {
               Closure::bind(static function (): void {
                  Encoder_HTTP2::bind();
               }, null, Encoder_HTTP2::class)();
            }
            /** @var Closure(Decoder_HTTP2, Stream, int): bool $Fn */
            $Fn = (new ReflectionProperty(Encoder_HTTP2::class, 'Charge'))->getValue(null);

            return $Fn;
         };

         [$ConnC, , $PeerC] = $open('10.42.3.1');
         $H2C = new Decoder_HTTP2;
         $ConnC->Decoder = $H2C;
         $ConnC->decoded = $H2C;
         $handshaked($H2C, $ConnC);
         $drain($PeerC);

         $cChecks = [];
         $cChecks['empty'] = $callWeigh($H2C) === $exactWeigh($H2C) && $callWeigh($H2C) === 0;

         // Admit 7 streams: 1, 3, 5, 7, 9, 11, 13
         $seven = '';
         for ($i = 0; $i < 7; $i++) {
            $seven .= $headersFrame(1 + ($i * 2), 'POST', "/w/{$i}", [], false);
         }
         $H2C->decode($ConnC, $seven, strlen($seven));
         $cChecks['admit7'] = $cacheExact($H2C)
            && count($H2C->Streams) === 7
            && $callWeigh($H2C) === $exactWeigh($H2C);

         // Direct-lane response on stream 1 (Encoder_HTTP2::$Charge + pre-close $Drop)
         $H2C->decode($ConnC, $dataFrame(1, 'hi', true), strlen($dataFrame(1, 'hi', true)));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('a', 1_000)), 200, HTTP_Server_CLI::$Request, [], $ConnC, $len);
         $cChecks['directLane'] = $cacheExact($H2C)
            && count($H2C->Streams) === 6
            && $callWeigh($H2C) === $exactWeigh($H2C);

         // Parked response on stream 3 (park -> partial drain -> pump complete), asserting
         // $weighCache continuity BEFORE $callWeigh() at every step (R1-TP-3).
         $H2C->decode($ConnC, $dataFrame(3, 'park', true), strlen($dataFrame(3, 'park', true)));
         $H2C->Streams[3]->window = 100;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('b', 8_000)), 200, HTTP_Server_CLI::$Request, [], $ConnC, $len);
         $cChecks['parked'] = $cacheExact($H2C) && isSet($H2C->Streams[3]) && $callWeigh($H2C) === $exactWeigh($H2C);
         $H2C->Streams[3]->window = 2_000;
         $H2C->drain($H2C->Streams[3], 3);
         $cChecks['partialDrain'] = $cacheExact($H2C) && $callWeigh($H2C) === $exactWeigh($H2C);
         $H2C->Streams[3]->window = 65_535;
         $callPump($H2C, $ConnC);
         $cChecks['pumpedDone'] = $cacheExact($H2C) && isSet($H2C->Streams[3]) === false && $callWeigh($H2C) === $exactWeigh($H2C);

         // Peer RST_STREAM on stream 5 (assert cacheExact BEFORE callWeigh)
         $rst5 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value));
         $H2C->decode($ConnC, $rst5, strlen($rst5));
         $cChecks['rst'] = $cacheExact($H2C) && isSet($H2C->Streams[5]) === false && $callWeigh($H2C) === $exactWeigh($H2C);

         // deny() on stream 7 (assert cacheExact BEFORE callWeigh)
         $H2C->deny(7, 403);
         $cChecks['deny'] = $cacheExact($H2C) && isSet($H2C->Streams[7]) === false && $callWeigh($H2C) === $exactWeigh($H2C);

         // expire() incomplete stream 9 (assert cacheExact BEFORE callWeigh)
         $H2C->Streams[9]->deadline = (int) hrtime(true) - 1_000_000;
         $callExpire($H2C);
         $cChecks['expire'] = $cacheExact($H2C) && isSet($H2C->Streams[9]) === false && $callWeigh($H2C) === $exactWeigh($H2C);

         // expire() output-stalled parked stream 13 (assert cacheExact BEFORE callWeigh)
         $H2C->decode($ConnC, $dataFrame(13, 'stall', true), strlen($dataFrame(13, 'stall', true)));
         $H2C->Streams[13]->window = 100;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('s', 4_000)), 200, HTTP_Server_CLI::$Request, [], $ConnC, $len);
         $H2C->Streams[13]->drained = time() - 20;
         $callExpire($H2C);
         $cChecks['expireOutput'] = $cacheExact($H2C) && isSet($H2C->Streams[13]) === false && $callWeigh($H2C) === $exactWeigh($H2C);

         // R1-TP-3: Real Encoder_HTTP2::frame() budget-refusal exercising pre-close $Drop + Encoder_HTTP2::park($aborted)
         $H2C->decode($ConnC, $headersFrame(15, 'GET', '/refuse-budget', [], true), strlen($headersFrame(15, 'GET', '/refuse-budget', [], true)));
         $refuseCacheInClose = false;
         Ownership::attach($H2C->Streams[15], new class ($H2C, $cacheExact, $refuseCacheInClose) implements Disconnecting {
            private Decoder_HTTP2 $H2;
            private Closure $Check;
            private bool $flag;

            public function __construct (Decoder_HTTP2 $H2, Closure $Check, bool &$flag)
            {
               $this->H2 = $H2;
               $this->Check = $Check;
               $this->flag = &$flag;
            }

            public function disconnect (): void
            {
               $this->flag = ($this->Check)($this->H2) && isSet($this->H2->Streams[15]) === false;
            }
         });
         $savedCapRef = TCP_Server_CLI::$maxPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H2C) + 100;
         $len = null;
         $refuseWire = Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('r', 4_096)), 200, HTTP_Server_CLI::$Request, [], $ConnC, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedCapRef;
         $cChecks['budgetRefusalDropAndPark'] = $refuseCacheInClose
            && isSet($H2C->Streams[15]) === false
            && $WeighCacheProp->getValue($H2C) === -1
            && str_contains($refuseWire, pack('N', Errors::EnhanceYourCalm->value))
            && $callWeigh($H2C) === $exactWeigh($H2C);

         // Buffers::reset() epoch invalidation + stale-epoch refused Encoder_HTTP2::$Charge
         $beforeResetWeigh = $callWeigh($H2C);
         Buffers::reset();
         $afterResetWeigh = $callWeigh($H2C);
         $cChecks['epochResync'] = $afterResetWeigh === $exactWeigh($H2C) && $afterResetWeigh === $beforeResetWeigh;
         $savedWorkerCap = TCP_Server_CLI::$maxWorkerPendingBytes;
         $savedConnCap = TCP_Server_CLI::$maxPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = 64 * 1024 * 1024;
         TCP_Server_CLI::$maxWorkerPendingBytes = 1;
         $ChargeFn = $getEncoderCharge();
         $staleRefused = $ChargeFn($H2C, $H2C->Streams[11], 50_000) === false;
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $cChecks['staleRefuseSync'] = $staleRefused && $callWeigh($H2C) === $exactWeigh($H2C);

         // Manual $H2C->Streams mutation (count mismatch resync)
         $ManualStream = new Stream(99, 65_535, 65_535, $H2C->Bodies, 0);
         $ManualStream->Buffers->reserve(4_096);
         $H2C->Streams[99] = $ManualStream;
         $cChecks['manualAdd'] = $callWeigh($H2C) === $exactWeigh($H2C);
         unset($H2C->Streams[99]);
         $ManualStream->close();
         $cChecks['manualUnset'] = $callWeigh($H2C) === $exactWeigh($H2C);

         // External growing AND shrinking permit() both invalidate weighCache and resync cleanly (R1-TP-2)
         $H2C->permit($H2C->Streams[11]->Buffers, 8_192);
         $dirtyAfterGrow = $WeighCacheProp->getValue($H2C) === -1;
         $growWeighOk = $callWeigh($H2C) === $exactWeigh($H2C) && $cacheExact($H2C);
         $H2C->permit($H2C->Streams[11]->Buffers, 1_024);
         $dirtyAfterShrink = $WeighCacheProp->getValue($H2C) === -1;
         $cChecks['externalPermit'] = $dirtyAfterGrow && $growWeighOk && $dirtyAfterShrink && $callWeigh($H2C) === $exactWeigh($H2C);

         // disconnect() resets weighCache = -1 and weigh() = 0
         $H2C->disconnect();
         $cChecks['disconnect'] = $WeighCacheProp->getValue($H2C) === -1 && $callWeigh($H2C) === 0;

         // fail() resets weighCache = -1 and weigh() = 0
         [$ConnCf, , $PeerCf] = $open('10.42.3.2');
         $H2Cf = new Decoder_HTTP2;
         $ConnCf->Decoder = $H2Cf;
         $ConnCf->decoded = $H2Cf;
         $handshaked($H2Cf, $ConnCf);
         $drain($PeerCf);
         $H2Cf->decode($ConnCf, $headersFrame(1, 'POST', '/fail', [], false), strlen($headersFrame(1, 'POST', '/fail', [], false)));
         $callFail($H2Cf, $ConnCf);
         $cChecks['fail'] = $WeighCacheProp->getValue($H2Cf) === -1 && $callWeigh($H2Cf) === 0;

         // Subclass overriding permit() is dispatched via FLAG_EXACT === 0 (no ZEND_FETCH_CLASS_NAME)
         [$ConnSub, , $PeerSub] = $open('10.42.3.3');
         $H2Sub = new class extends Decoder_HTTP2 {
            public int $permitCalls = 0;

            public function permit (Buffers $Buffers, int $bytes): bool
            {
               $this->permitCalls++;

               return parent::permit($Buffers, $bytes);
            }
         };
         $ConnSub->Decoder = $H2Sub;
         $ConnSub->decoded = $H2Sub;
         $handshaked($H2Sub, $ConnSub);
         $drain($PeerSub);
         $fSub = $headersFrame(1, 'GET', '/sub-permit', [], true);
         $H2Sub->decode($ConnSub, $fSub, strlen($fSub));
         $beforeFramePermits = $H2Sub->permitCalls;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'hello-sub'), 200, HTTP_Server_CLI::$Request, [], $ConnSub, $len);
         $cChecks['subclassPermit'] = ((int) $CountersProp->getValue($H2Sub) & $FLAG_EXACT) === 0
            && ((int) $CountersProp->getValue($H2C) & $FLAG_EXACT) === $FLAG_EXACT
            && $H2Sub->permitCalls === $beforeFramePermits + 1
            && $callWeigh($H2Sub) === $exactWeigh($H2Sub);

         yield new Assertion(
            description: 'C1 (packed $weighCache + R1-TP-2/3): O(1) Decoder_HTTP2::weigh() keeps cache continuity before weigh() across every lifecycle event, budget-refusal pre-close drop, growing/shrinking permit(), and FLAG_EXACT subclass dispatch'
         )
            ->expect($cChecks)
            ->to->be([
               'empty' => true,
               'admit7' => true,
               'directLane' => true,
               'parked' => true,
               'partialDrain' => true,
               'pumpedDone' => true,
               'rst' => true,
               'deny' => true,
               'expire' => true,
               'expireOutput' => true,
               'budgetRefusalDropAndPark' => true,
               'epochResync' => true,
               'staleRefuseSync' => true,
               'manualAdd' => true,
               'manualUnset' => true,
               'externalPermit' => true,
               'disconnect' => true,
               'fail' => true,
               'subclassPermit' => true,
            ])
            ->assert();

         // C2: Packed $weighCache overflow & boundary fallbacks (including R1-TP-2 incremental overflows):
         //     (1) sum > 0xFFFF_FFFF falls back cleanly with weighCache = -1;
         //     (2) PHP_INT_MAX saturation without float overflow;
         //     (3) Buffers::$epoch >= 32_768 falls back cleanly without false hits (non-empty AND empty);
         //     (4) count($Streams) === 65_536 at epoch = 1 never collides with cached count = 0;
         //     (5) Encoder_HTTP2::$Charge incremental 32-bit overflow (0xFFFF_F000 -> 0x1_0000_1000);
         //     (6) resolve() incremental 32-bit overflow (> 0xFFFF_FFFF) and $prevCount === 65_535.
         $overflowChecks = [];
         $H2Ov = new Decoder_HTTP2;
         $callWeigh($H2Ov);
         $S1 = new Stream(1, 65_535, 65_535, $H2Ov->Bodies, 0);
         $S2 = new Stream(3, 65_535, 65_535, $H2Ov->Bodies, 0);
         $BuffersRetainedProp->setValue($S1->Buffers, 0xC000_0000);
         $BuffersRetainedProp->setValue($S2->Buffers, 0xC000_0000);
         $H2Ov->Streams = [1 => $S1, 3 => $S2];
         $bigSum = $callWeigh($H2Ov);
         $overflowChecks['sumOver32Bit'] = $bigSum === 0x1_8000_0000 && $WeighCacheProp->getValue($H2Ov) === -1;

         // PHP_INT_MAX saturation
         $BuffersRetainedProp->setValue($S1->Buffers, PHP_INT_MAX - 10);
         $BuffersRetainedProp->setValue($S2->Buffers, 100);
         $satSum = $callWeigh($H2Ov);
         $overflowChecks['phpIntMaxSat'] = $satSum === PHP_INT_MAX && $WeighCacheProp->getValue($H2Ov) === -1;

         // Epoch >= 32_768 fallback (non-empty AND empty Streams)
         $savedEpochC2 = (int) $BuffersEpochProp->getValue(null);
         $BuffersRetainedProp->setValue($S1->Buffers, 1_024);
         $H2Ov->Streams = [1 => $S1];
         $BuffersEpochProp->setValue(null, 1);
         $callWeigh($H2Ov);
         $cachedEpoch1 = (int) $WeighCacheProp->getValue($H2Ov);
         $BuffersEpochProp->setValue(null, 32_768);
         $BuffersRetainedProp->setValue($S1->Buffers, 2_048);
         $epochHighSum = $callWeigh($H2Ov);
         $H2Ov->Streams = [];
         $epochHighEmptySum = $callWeigh($H2Ov);
         $overflowChecks['epochOver15Bit'] = $cachedEpoch1 >= 0
            && $epochHighSum === 2_048
            && $epochHighEmptySum === 0
            && $WeighCacheProp->getValue($H2Ov) === -1;

         // count($Streams) === 65_536 at epoch = 1 with stale weighCache=(1 << 48)|(0 << 32)|123
         // MUST NOT collide with count=0 (bit-OR of epoch<<16 | 65_536 would have collided!)
         $BuffersEpochProp->setValue(null, 1);
         $BuffersRetainedProp->setValue($S1->Buffers, 10);
         $WeighCacheProp->setValue($H2Ov, (1 << 48) | 123);
         $H2Ov->Streams = array_fill(1, 65_536, $S1);
         $count65536Sum = $callWeigh($H2Ov);
         $overflowChecks['count65536NoCollision'] = $count65536Sum === 655_360
            && $WeighCacheProp->getValue($H2Ov) === -1;

         // Clean up artificial streams & restore epoch before incremental overflow tests
         $H2Ov->Streams = [];
         $BuffersRetainedProp->setValue($S1->Buffers, 0);
         $BuffersRetainedProp->setValue($S2->Buffers, 0);
         $BuffersEpochProp->setValue(null, $savedEpochC2);

         // R1-TP-2: Incremental 32-bit overflow on Encoder_HTTP2::$Charge (0xFFFF_F000 -> 0x1_0000_1000)
         $savedCapOv1 = TCP_Server_CLI::$maxPendingBytes;
         $savedWorkerOv1 = TCP_Server_CLI::$maxWorkerPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = PHP_INT_MAX;
         TCP_Server_CLI::$maxWorkerPendingBytes = PHP_INT_MAX;
         Buffers::reset();
         $H2OvCh = new Decoder_HTTP2;
         $SOvCh = new Stream(1, 65_535, 65_535, $H2OvCh->Bodies, 0);
         $SOvCh->Buffers->reserve(0xFFFF_F000);
         $H2OvCh->Streams = [1 => $SOvCh];
         $warmOvCh = $callWeigh($H2OvCh);
         $cachedBeforeOvCh = (int) $WeighCacheProp->getValue($H2OvCh);
         $ChargeOv = $getEncoderCharge();
         $chargeOvOk = $ChargeOv($H2OvCh, $SOvCh, 0x1_0000_1000);
         $overflowChecks['chargeIncremental32Bit'] = $warmOvCh === 0xFFFF_F000
            && $cachedBeforeOvCh >= 0
            && $chargeOvOk === true
            && $WeighCacheProp->getValue($H2OvCh) === -1
            && $callWeigh($H2OvCh) === 0x1_0000_1000;
         $SOvCh->close();
         $H2OvCh->Streams = [];

         // R1-TP-2: resolve() crossing 0xFFFF_FFFF on new stream admission
         Buffers::reset();
         [$ConnOvRes, , $PeerOvRes] = $open('10.42.3.4');
         $H2OvRes = new Decoder_HTTP2;
         $ConnOvRes->Decoder = $H2OvRes;
         $ConnOvRes->decoded = $H2OvRes;
         $handshaked($H2OvRes, $ConnOvRes);
         $drain($PeerOvRes);
         $H2OvRes->decode($ConnOvRes, $headersFrame(1, 'POST', '/ov1', [], false), strlen($headersFrame(1, 'POST', '/ov1', [], false)));
         $H2OvRes->Streams[1]->Buffers->reserve(0xFFFF_FF00);
         $WeighCacheProp->setValue($H2OvRes, -1);
         $callWeigh($H2OvRes);
         $cachedBeforeResOv = (int) $WeighCacheProp->getValue($H2OvRes);
         $H2OvRes->decode($ConnOvRes, $headersFrame(3, 'POST', '/ov3', [], false), strlen($headersFrame(3, 'POST', '/ov3', [], false)));
         $overflowChecks['resolveIncremental32Bit'] = $cachedBeforeResOv >= 0
            && $WeighCacheProp->getValue($H2OvRes) === -1
            && $callWeigh($H2OvRes) === $exactWeigh($H2OvRes)
            && $exactWeigh($H2OvRes) > 0xFFFF_FFFF;
         $H2OvRes->disconnect();

         // R1-TP-2: resolve() at $prevCount === 65_535 falls back to weighCache = -1
         Buffers::reset();
         [$ConnOvCnt, , $PeerOvCnt] = $open('10.42.3.5');
         $H2OvCnt = new Decoder_HTTP2;
         $ConnOvCnt->Decoder = $H2OvCnt;
         $ConnOvCnt->decoded = $H2OvCnt;
         $handshaked($H2OvCnt, $ConnOvCnt);
         $drain($PeerOvCnt);
         $savedStreamsOv = Decoder_HTTP2::$streams;
         Decoder_HTTP2::$streams = 70_000;
         $H2OvCnt->Local->streams = 70_000;
         $DummyS = new Stream(2, 65_535, 65_535, $H2OvCnt->Bodies, 0);
         $H2OvCnt->Streams = array_fill(10, 65_535, $DummyS);
         $H2OvCnt->opened = 65_535;
         $WeighCacheProp->setValue($H2OvCnt, ((int) $BuffersEpochProp->getValue(null) << 48) | (65_535 << 32));
         $H2OvCnt->decode($ConnOvCnt, $headersFrame(1, 'POST', '/ov-cnt', [], false), strlen($headersFrame(1, 'POST', '/ov-cnt', [], false)));
         $overflowChecks['resolvePrevCount65535'] = count($H2OvCnt->Streams) === 65_536
            && $WeighCacheProp->getValue($H2OvCnt) === -1
            && $callWeigh($H2OvCnt) === $exactWeigh($H2OvCnt);
         $H2OvCnt->Streams = [];
         $H2OvCnt->opened = 0;
         $DummyS->close();
         Decoder_HTTP2::$streams = $savedStreamsOv;
         TCP_Server_CLI::$maxPendingBytes = $savedCapOv1;
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerOv1;
         Buffers::reset();

         yield new Assertion(
            description: 'C2 (packed $weighCache boundaries + R1-TP-2): > 0xFFFF_FFFF sum, PHP_INT_MAX saturation, epoch >= 32_768 (empty & non-empty), count >= 65_536, and incremental $Charge/resolve() overflows fall back cleanly'
         )
            ->expect($overflowChecks)
            ->to->be([
               'sumOver32Bit' => true,
               'phpIntMaxSat' => true,
               'epochOver15Bit' => true,
               'count65536NoCollision' => true,
               'chargeIncremental32Bit' => true,
               'resolveIncremental32Bit' => true,
               'resolvePrevCount65535' => true,
            ])
            ->assert();

         // C3 (R1-SEC-1 + R1-CC-2/R1-SEC-2 + R1-CC-5):
         //    - R1-SEC-1 (under-report 8 MiB bypass & over-report 6 MiB phantom DoS blocked via
         //      pre-close $Drop + SSE::drop()); SSE::open() HEAD, SSE::close(), SSE::abort()
         //      keep $weighCache O(1) exact; detached-stream drain() and count-mismatch/detached
         //      $Charge guards;
         //    - R1-CC-2/R1-SEC-2: subclass permit() throwing during admit() on Connection A does
         //      not leak any static state into Connection B's external permit();
         //    - R1-CC-5: subclass permit() calling $Buffers->reserve() directly via
         //      Encoder_HTTP2::frame() invalidates $weighCache = -1 on parked & direct-lane.
         $c3 = [];
         $SseAbortMethod = new ReflectionMethod(SSE::class, 'abort');

         // (1) R1-SEC-1 under-report 8 MiB cap bypass blocked:
         //     Stream 1 (5 MiB), SSE Stream 3 (1 MiB), Stream 5 (1 MiB), Stream 7 (1 MiB) = 8 MiB.
         //     Stream 1 finishes -> pre-close $Drop drops 5 MiB -> live 3 MiB.
         //     Ownership callback aborts SSE Stream 3 -> SSE::drop() drops 1 MiB -> live 2 MiB.
         //     Attempting permit(Stream 5, 7.5 MiB) -> 7.5 + 1.0 = 8.5 MiB > 8 MiB MUST BE REFUSED!
         Buffers::reset();
         TCP_Server_CLI::$maxPendingBytes = 8 * 1024 * 1024;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         [$ConnSec1a, $SockSec1a, $PeerSec1a] = $open('10.42.3.6');
         $H2Sec1a = new Decoder_HTTP2;
         $ConnSec1a->Decoder = $H2Sec1a;
         $ConnSec1a->decoded = $H2Sec1a;
         $handshaked($H2Sec1a, $ConnSec1a);
         $drain($PeerSec1a);
         $SseSec1a = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$SseSec1a): Response {
            $SseSec1a = $Res->SSE;
            $SseSec1a->open();

            return $Res;
         };
         fwrite($PeerSec1a, $headersFrame(3, 'GET', '/sse-sec1a', [], true));
         $ConnSec1a->reading($SockSec1a);
         $drain($PeerSec1a);
         $H2Sec1a->decode($ConnSec1a, $headersFrame(5, 'POST', '/s5', [], false) . $headersFrame(7, 'POST', '/s7', [], false), strlen($headersFrame(5, 'POST', '/s5', [], false) . $headersFrame(7, 'POST', '/s7', [], false)));
         $H2Sec1a->decode($ConnSec1a, $headersFrame(9, 'GET', '/s9-fin', [], true), strlen($headersFrame(9, 'GET', '/s9-fin', [], true)));
         $H2Sec1a->Streams[3]->Buffers->reserve(1_000_000);
         $H2Sec1a->Streams[5]->Buffers->reserve(1_000_000);
         $H2Sec1a->Streams[7]->Buffers->reserve(1_000_000);
         $H2Sec1a->Streams[9]->Buffers->reserve(5_000_000);
         $WeighCacheProp->setValue($H2Sec1a, -1);
         $callWeigh($H2Sec1a);
         $sec1aObs = [];
         Ownership::attach($H2Sec1a->Streams[9], new class ($H2Sec1a, $SseSec1a, $SseAbortMethod, $cacheExact, $sec1aObs) implements Disconnecting {
            private Decoder_HTTP2 $H2;
            private SSE $SSE;
            private ReflectionMethod $Abort;
            private Closure $Check;
            /** @var array<string, bool> */
            private array $obs;

            /** @param array<string, bool> $obs */
            public function __construct (Decoder_HTTP2 $H2, SSE $SSE, ReflectionMethod $Abort, Closure $Check, array &$obs)
            {
               $this->H2 = $H2;
               $this->SSE = $SSE;
               $this->Abort = $Abort;
               $this->Check = $Check;
               $this->obs = &$obs;
            }

            public function disconnect (): void
            {
               $this->obs['preAbortExact'] = ($this->Check)($this->H2) && count($this->H2->Streams) === 3;
               $this->Abort->invoke($this->SSE);
               $this->obs['postAbortExact'] = ($this->Check)($this->H2) && count($this->H2->Streams) === 2;
               $this->obs['capBypassBlocked'] = $this->H2->permit($this->H2->Streams[5]->Buffers, 7_500_000) === false;
               $this->obs['withinCapAllowed'] = $this->H2->permit($this->H2->Streams[5]->Buffers, 6_500_000) === true;
            }
         });
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: ''), 200, HTTP_Server_CLI::$Request, [], $ConnSec1a, $len);
         $c3['sec1UnderReportBlocked'] = ($sec1aObs['preAbortExact'] ?? false)
            && ($sec1aObs['postAbortExact'] ?? false)
            && ($sec1aObs['capBypassBlocked'] ?? false)
            && ($sec1aObs['withinCapAllowed'] ?? false)
            && $callWeigh($H2Sec1a) === $exactWeigh($H2Sec1a);

         // (2) R1-SEC-1 over-report 6 MiB phantom-byte DoS blocked:
         //     Stream 9 holds 6 MiB, SSE Stream 3 holds 1 MiB (window = 0 so send parks backlog).
         //     Stream 9 finishes -> pre-close $Drop drops 6 MiB BEFORE $Stream9->close()!
         //     Ownership callback calls $Sse3->send(3 MiB) -> 1 + 3 = 4 MiB <= 8 MiB SUCCEEDS!
         Buffers::reset();
         [$ConnSec1b, $SockSec1b, $PeerSec1b] = $open('10.42.3.7');
         $H2Sec1b = new Decoder_HTTP2;
         $ConnSec1b->Decoder = $H2Sec1b;
         $ConnSec1b->decoded = $H2Sec1b;
         $handshaked($H2Sec1b, $ConnSec1b);
         $drain($PeerSec1b);
         $SseSec1b = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$SseSec1b): Response {
            $SseSec1b = $Res->SSE;
            $SseSec1b->open();

            return $Res;
         };
         fwrite($PeerSec1b, $headersFrame(3, 'GET', '/sse-sec1b', [], true));
         $ConnSec1b->reading($SockSec1b);
         $drain($PeerSec1b);
         $H2Sec1b->Streams[3]->window = 0;
         $H2Sec1b->Streams[3]->Buffers->reserve(1_000_000);
         $H2Sec1b->decode($ConnSec1b, $headersFrame(9, 'GET', '/s9-dos', [], true), strlen($headersFrame(9, 'GET', '/s9-dos', [], true)));
         $H2Sec1b->Streams[9]->Buffers->reserve(6_000_000);
         $WeighCacheProp->setValue($H2Sec1b, -1);
         $callWeigh($H2Sec1b);
         $sec1bOk = false;
         Ownership::attach($H2Sec1b->Streams[9], new class ($H2Sec1b, $SseSec1b, $sec1bOk) implements Disconnecting {
            private Decoder_HTTP2 $H2;
            private SSE $SSE;
            private bool $ok;

            public function __construct (Decoder_HTTP2 $H2, SSE $SSE, bool &$ok)
            {
               $this->H2 = $H2;
               $this->SSE = $SSE;
               $this->ok = &$ok;
            }

            public function disconnect (): void
            {
               $this->ok = $this->SSE->send(str_repeat('z', 3_000_000)) === true
                  && isSet($this->H2->Streams[3]);
            }
         });
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: ''), 200, HTTP_Server_CLI::$Request, [], $ConnSec1b, $len);
         $c3['sec1PhantomDosBlocked'] = $sec1bOk && $callWeigh($H2Sec1b) === $exactWeigh($H2Sec1b);

         // (3) R2-TP-2: SSE::open() HEAD, SSE::close(), and SSE::abort() keep $weighCache O(1) exact
         //     BEFORE Stream::close() (verified inside an Ownership Disconnecting callback on each stream!)
         Buffers::reset();
         [$ConnSseOps, $SockSseOps, $PeerSseOps] = $open('10.42.3.8');
         $H2SseOps = new Decoder_HTTP2;
         $ConnSseOps->Decoder = $H2SseOps;
         $ConnSseOps->decoded = $H2SseOps;
         $handshaked($H2SseOps, $ConnSseOps);
         $drain($PeerSseOps);
         // Keep one anchor POST stream open so count transitions 2 -> 1 are non-trivial
         $H2SseOps->decode($ConnSseOps, $headersFrame(1, 'POST', '/anchor', [], false), strlen($headersFrame(1, 'POST', '/anchor', [], false)));
         $callWeigh($H2SseOps);

         $attachSsePreCloseProbe = static function (Decoder_HTTP2 $H2, int $sid, bool &$ok) use ($cacheExact, $callWeigh, $exactWeigh): void {
            Ownership::attach($H2->Streams[$sid], new class ($H2, $sid, $cacheExact, $callWeigh, $exactWeigh, $ok) implements Disconnecting {
               private Decoder_HTTP2 $H2;
               private int $sid;
               private Closure $CacheExact;
               private Closure $CallWeigh;
               private Closure $ExactWeigh;
               private bool $ok;

               public function __construct (Decoder_HTTP2 $H2, int $sid, Closure $CacheExact, Closure $CallWeigh, Closure $ExactWeigh, bool &$ok)
               {
                  $this->H2 = $H2;
                  $this->sid = $sid;
                  $this->CacheExact = $CacheExact;
                  $this->CallWeigh = $CallWeigh;
                  $this->ExactWeigh = $ExactWeigh;
                  $this->ok = &$ok;
               }

               public function disconnect (): void
               {
                  $this->ok = isSet($this->H2->Streams[$this->sid]) === false
                     && ($this->CacheExact)($this->H2)
                     && ($this->CallWeigh)($this->H2) === ($this->ExactWeigh)($this->H2);
               }
            });
         };

         // SSE::open() on HEAD
         $sseHeadInClose = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H2SseOps, $attachSsePreCloseProbe, &$sseHeadInClose): Response {
            $attachSsePreCloseProbe($H2SseOps, $Req->stream, $sseHeadInClose);
            $Res->SSE->open();

            return $Res;
         };
         fwrite($PeerSseOps, $headersFrame(3, 'HEAD', '/sse-head', [], true));
         $ConnSseOps->reading($SockSseOps);
         $drain($PeerSseOps);
         $sseHeadExact = $sseHeadInClose && $cacheExact($H2SseOps) && count($H2SseOps->Streams) === 1 && $callWeigh($H2SseOps) === $exactWeigh($H2SseOps);

         // SSE::close() on GET
         $sseCloseInClose = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H2SseOps, $attachSsePreCloseProbe, &$sseCloseInClose): Response {
            $Res->SSE->open();
            $attachSsePreCloseProbe($H2SseOps, $Req->stream, $sseCloseInClose);
            $Res->SSE->close();

            return $Res;
         };
         fwrite($PeerSseOps, $headersFrame(5, 'GET', '/sse-close', [], true));
         $ConnSseOps->reading($SockSseOps);
         $drain($PeerSseOps);
         $sseCloseExact = $sseCloseInClose && $cacheExact($H2SseOps) && count($H2SseOps->Streams) === 1 && $callWeigh($H2SseOps) === $exactWeigh($H2SseOps);

         // SSE::abort() on GET
         $sseAbortInClose = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H2SseOps, $SseAbortMethod, $attachSsePreCloseProbe, &$sseAbortInClose): Response {
            $Res->SSE->open();
            $attachSsePreCloseProbe($H2SseOps, $Req->stream, $sseAbortInClose);
            $SseAbortMethod->invoke($Res->SSE);

            return $Res;
         };
         fwrite($PeerSseOps, $headersFrame(7, 'GET', '/sse-abort', [], true));
         $ConnSseOps->reading($SockSseOps);
         $drain($PeerSseOps);
         $sseAbortExact = $sseAbortInClose && $cacheExact($H2SseOps) && count($H2SseOps->Streams) === 1 && $callWeigh($H2SseOps) === $exactWeigh($H2SseOps);
         $c3['sseDropsExact'] = $sseHeadExact && $sseCloseExact && $sseAbortExact;

         // (4) Detached-stream drain() guard + count-mismatch (drain() & $Charge) + R2-CC-2 file-fail identity guard
         $beforeDetached = (int) $WeighCacheProp->getValue($H2SseOps);
         $Detached = new Stream(99, 65_535, 65_535, $H2SseOps->Bodies, 0);
         $Detached->backlog = str_repeat('d', 2_048);
         $Detached->Buffers->reserve(4_096);
         $H2SseOps->drain($Detached, 99);
         $drainDetachedUnchanged = (int) $WeighCacheProp->getValue($H2SseOps) === $beforeDetached;
         $ChargeC3 = $getEncoderCharge();
         $ChargeC3($H2SseOps, $Detached, 8_192);
         $chargeDetachedUnchanged = (int) $WeighCacheProp->getValue($H2SseOps) === $beforeDetached;
         $Detached->close();

         // R2-TP-2: Count-mismatch in drain() (Streams[101] injected -> drain(Streams[1], 1) sets $weighCache = -1)
         $H2SseOps->Streams[1]->backlog = str_repeat('x', 2_048);
         $H2SseOps->Streams[1]->Buffers->reserve($H2SseOps->Streams[1]->measure());
         $WeighCacheProp->setValue($H2SseOps, -1);
         $callWeigh($H2SseOps);
         $ExtraDrainS = new Stream(101, 65_535, 65_535, $H2SseOps->Bodies, 0);
         $H2SseOps->Streams[101] = $ExtraDrainS;
         $H2SseOps->drain($H2SseOps->Streams[1], 1);
         $drainCountMismatchDirty = $WeighCacheProp->getValue($H2SseOps) === -1;
         unset($H2SseOps->Streams[101]);
         $ExtraDrainS->close();
         $callWeigh($H2SseOps);

         // Count-mismatch in shrinking $Charge (skips weigh()) invalidates weighCache = -1 instead of corrupting sum
         $ExtraS = new Stream(101, 65_535, 65_535, $H2SseOps->Bodies, 0);
         $H2SseOps->Streams[101] = $ExtraS;
         $ChargeC3($H2SseOps, $H2SseOps->Streams[1], max(0, $H2SseOps->Streams[1]->Buffers->retained - 512));
         $chargeCountMismatchDirty = $WeighCacheProp->getValue($H2SseOps) === -1;
         unset($H2SseOps->Streams[101]);
         $ExtraS->close();

         // R2-CC-2: Direct public drain() with detached Stream carrying a failing file segment
         //          (both open()===false and fread()==='' branches) whose ID collides with live
         //          Streams[1] leaves the live stream intact and $weighCache uncorrupted!
         [$ConnCc2a, , $PeerCc2a] = $open('10.42.3.12');
         $H2Cc2a = new Decoder_HTTP2;
         $ConnCc2a->Decoder = $H2Cc2a;
         $ConnCc2a->decoded = $H2Cc2a;
         $handshaked($H2Cc2a, $ConnCc2a);
         $drain($PeerCc2a);
         $H2Cc2a->decode($ConnCc2a, $headersFrame(1, 'POST', '/live-cc2a', [], false), strlen($headersFrame(1, 'POST', '/live-cc2a', [], false)));
         $LiveCc2a = $H2Cc2a->Streams[1];
         $callWeigh($H2Cc2a);
         $cacheBeforeCc2a = (int) $WeighCacheProp->getValue($H2Cc2a);
         $DetachedOpenFail = new Stream(1, 65_535, 65_535, $H2Cc2a->Bodies, 0);
         $DetachedOpenFail->chunks = [['file' => '/nonexistent/bootgly-r2-cc2-missing', 'length' => 128, 'position' => 0]];
         $DetachedOpenFail->Buffers->reserve(1_024);
         $H2Cc2a->drain($DetachedOpenFail, 1);
         $cc2OpenSafe = ($H2Cc2a->Streams[1] ?? null) === $LiveCc2a
            && $H2Cc2a->opened === 1
            && $IncompleteCountProp->getValue($H2Cc2a) === 1
            && (int) $WeighCacheProp->getValue($H2Cc2a) === $cacheBeforeCc2a
            && $cacheExact($H2Cc2a);

         [$ConnCc2b, , $PeerCc2b] = $open('10.42.3.13');
         $H2Cc2b = new class extends Decoder_HTTP2 {
            protected function open (array $segment, int $position): mixed
            {
               return fopen('php://memory', 'rb');
            }
         };
         $ConnCc2b->Decoder = $H2Cc2b;
         $ConnCc2b->decoded = $H2Cc2b;
         $handshaked($H2Cc2b, $ConnCc2b);
         $drain($PeerCc2b);
         $H2Cc2b->decode($ConnCc2b, $headersFrame(1, 'POST', '/live-cc2b', [], false), strlen($headersFrame(1, 'POST', '/live-cc2b', [], false)));
         $LiveCc2b = $H2Cc2b->Streams[1];
         $DetachedReadFail = new Stream(1, 65_535, 65_535, $H2Cc2b->Bodies, 0);
         $DetachedReadFail->chunks = [['file' => 'php://memory', 'length' => 128, 'position' => 0]];
         $DetachedReadFail->Buffers->reserve(1_024);
         $H2Cc2b->drain($DetachedReadFail, 1);
         $cc2ReadSafe = ($H2Cc2b->Streams[1] ?? null) === $LiveCc2b
            && $H2Cc2b->opened === 1
            && $IncompleteCountProp->getValue($H2Cc2b) === 1
            && $WeighCacheProp->getValue($H2Cc2b) === -1;

         $c3['detachedAndMismatchGuards'] = $drainDetachedUnchanged
            && $chargeDetachedUnchanged
            && $drainCountMismatchDirty
            && $chargeCountMismatchDirty
            && $cc2OpenSafe
            && $cc2ReadSafe
            && $callWeigh($H2SseOps) === $exactWeigh($H2SseOps);

         // (5) R1-CC-2 / R1-SEC-2 + R2-TP-3: Subclass permit() throwing during admit() on Connection A
         //     leaves ZERO leaked static state for Connection B's external permit(), AND exact-class
         //     admit() refuses at $maxPendingBytes (States::Rejected, Stream[3] not inserted).
         Buffers::reset();
         [$ConnThrowA, , $PeerThrowA] = $open('10.42.3.9');
         $H2ThrowA = new class extends Decoder_HTTP2 {
            public function permit (Buffers $Buffers, int $bytes): bool
            {
               if ($Buffers !== $this->HPACKBuffers && $Buffers !== $this->Buffers) {
                  throw new RuntimeException('boom-admit');
               }

               return parent::permit($Buffers, $bytes);
            }
         };
         $ConnThrowA->Decoder = $H2ThrowA;
         $ConnThrowA->decoded = $H2ThrowA;
         $handshaked($H2ThrowA, $ConnThrowA);
         $drain($PeerThrowA);
         $caughtThrowA = false;
         try {
            $H2ThrowA->decode($ConnThrowA, $headersFrame(1, 'POST', '/boom', [], false), strlen($headersFrame(1, 'POST', '/boom', [], false)));
         }
         catch (RuntimeException) {
            $caughtThrowA = true;
         }

         [$ConnIsoB, , $PeerIsoB] = $open('10.42.3.10');
         $H2IsoB = new Decoder_HTTP2;
         $ConnIsoB->Decoder = $H2IsoB;
         $ConnIsoB->decoded = $H2IsoB;
         $handshaked($H2IsoB, $ConnIsoB);
         $drain($PeerIsoB);
         $H2IsoB->decode($ConnIsoB, $headersFrame(1, 'POST', '/b1', [], false) . $headersFrame(3, 'POST', '/b3', [], false), strlen($headersFrame(1, 'POST', '/b1', [], false) . $headersFrame(3, 'POST', '/b3', [], false)));
         $baseIsoB = $callWeigh($H2IsoB);
         $savedCapIsoB = TCP_Server_CLI::$maxPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = $baseIsoB + 100_000;
         $permGrowB = $H2IsoB->permit($H2IsoB->Streams[1]->Buffers, $H2IsoB->Streams[1]->Buffers->retained + 80_000);
         $dirtyAfterB = $WeighCacheProp->getValue($H2IsoB) === -1;
         $breachBlockedB = $H2IsoB->permit($H2IsoB->Streams[3]->Buffers, $H2IsoB->Streams[3]->Buffers->retained + 30_000) === false;

         // R2-TP-3: Exact-class admit() $maxPendingBytes cap refusal -> States::Rejected, Stream[3] not inserted
         [$ConnAdmitCap, , $PeerAdmitCap] = $open('10.42.3.14');
         $H2AdmitCap = new Decoder_HTTP2;
         $ConnAdmitCap->Decoder = $H2AdmitCap;
         $ConnAdmitCap->decoded = $H2AdmitCap;
         $handshaked($H2AdmitCap, $ConnAdmitCap);
         $drain($PeerAdmitCap);
         TCP_Server_CLI::$maxPendingBytes = $savedCapIsoB;
         $H2AdmitCap->decode($ConnAdmitCap, $headersFrame(1, 'POST', '/admit-1', [], false), strlen($headersFrame(1, 'POST', '/admit-1', [], false)));
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H2AdmitCap) + 10;
         $admitCapState = $H2AdmitCap->decode($ConnAdmitCap, $headersFrame(3, 'POST', '/admit-3', [], false), strlen($headersFrame(3, 'POST', '/admit-3', [], false)));
         $admitCapRefused = $admitCapState === States::Rejected && isSet($H2AdmitCap->Streams[3]) === false;
         TCP_Server_CLI::$maxPendingBytes = $savedCapIsoB;

         $c3['throwPermitIsolated'] = $caughtThrowA
            && $permGrowB
            && $dirtyAfterB
            && $breachBlockedB
            && $admitCapRefused
            && $callWeigh($H2IsoB) === $exactWeigh($H2IsoB);

         // (6) R2-CC-1 + R2-SEC-2 + R2-TP-3: Subclasses (FLAG_EXACT === 0) NEVER populate $weighCache
         //     (stays -1 across admit(), weigh(), direct-lane, parked, SSE::send(), drain(), and
         //     throwing direct-reserve permit()), blocking subclass cap bypass and downward drift!
         Buffers::reset();
         [$ConnCC5, , $PeerCC5] = $open('10.42.3.11');
         $H2CC5 = new class extends Decoder_HTTP2 {
            public function permit (Buffers $Buffers, int $bytes): bool
            {
               return $Buffers->reserve($bytes > 0 ? $bytes : 0);
            }
         };
         $ConnCC5->Decoder = $H2CC5;
         $ConnCC5->decoded = $H2CC5;
         $handshaked($H2CC5, $ConnCC5);
         $drain($PeerCC5);
         $H2CC5->decode($ConnCC5, $headersFrame(1, 'POST', '/cc5-park', [], false) . $headersFrame(3, 'GET', '/cc5-direct', [], true), strlen($headersFrame(1, 'POST', '/cc5-park', [], false) . $headersFrame(3, 'GET', '/cc5-direct', [], true)));
         $subAdmitNeverCached = $WeighCacheProp->getValue($H2CC5) === -1;
         // Stream 3 (direct-lane) while Stream 1 stays open: weigh() MUST leave weighCache === -1
         $directCC5WeighOk = $callWeigh($H2CC5) === $exactWeigh($H2CC5) && $WeighCacheProp->getValue($H2CC5) === -1;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('m', 1_024)), 200, HTTP_Server_CLI::$Request, [], $ConnCC5, $len);
         $directCC5Dirty = $WeighCacheProp->getValue($H2CC5) === -1 && $callWeigh($H2CC5) === $exactWeigh($H2CC5) && $WeighCacheProp->getValue($H2CC5) === -1;
         // Stream 1 (parked because window = 0)
         $H2CC5->decode($ConnCC5, $dataFrame(1, 'p', true), strlen($dataFrame(1, 'p', true)));
         $H2CC5->Streams[1]->window = 0;
         $parkedCC5WeighOk = $callWeigh($H2CC5) === $exactWeigh($H2CC5) && $WeighCacheProp->getValue($H2CC5) === -1;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('n', 8_192)), 200, HTTP_Server_CLI::$Request, [], $ConnCC5, $len);
         $parkedCC5Dirty = $WeighCacheProp->getValue($H2CC5) === -1 && $callWeigh($H2CC5) === $exactWeigh($H2CC5) && $WeighCacheProp->getValue($H2CC5) === -1;
         $c3['subclassDirectReserveInvalidates'] = $subAdmitNeverCached
            && $directCC5WeighOk
            && $directCC5Dirty
            && $parkedCC5WeighOk
            && $parkedCC5Dirty;

         // (7) R2-CC-1: (a) End-to-end SSE::open() + SSE::send() on two streams over a Decoder_HTTP2
         //     subclass overriding permit() (calling weigh() + Buffers->reserve() directly) refuses
         //     the 2nd oversized SSE::send() at $maxPendingBytes; (b) repeated permit()+drain() cycles
         //     on that subclass keep weigh() exact and never ratchet downward to 0.
         Buffers::reset();
         [$ConnR2cc1, $SockR2cc1, $PeerR2cc1] = $open('10.42.3.15');
         $H2R2cc1 = new class extends Decoder_HTTP2 {
            public function permit (Buffers $Buffers, int $bytes): bool
            {
               $wanted = $bytes > 0 ? $bytes : 0;
               $growth = $wanted - $Buffers->retained;
               if ($growth > 0) {
                  $retained = $this->weigh();
                  $limit = TCP_Server_CLI::$maxPendingBytes;
                  $limit = $limit > 0 ? $limit : 0;
                  if ($retained > $limit || $growth > $limit - $retained) {
                     return false;
                  }
               }

               return $Buffers->reserve($wanted);
            }
         };
         $ConnR2cc1->Decoder = $H2R2cc1;
         $ConnR2cc1->decoded = $H2R2cc1;
         $handshaked($H2R2cc1, $ConnR2cc1);
         $drain($PeerR2cc1);
         $SseR2Map = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$SseR2Map): Response {
            $SseR2Map[$Req->stream] = $Res->SSE;
            $Res->SSE->open();

            return $Res;
         };
         fwrite($PeerR2cc1, $headersFrame(1, 'GET', '/r2-sse-1', [], true) . $headersFrame(3, 'GET', '/r2-sse-3', [], true));
         $ConnR2cc1->reading($SockR2cc1);
         $drain($PeerR2cc1);
         $H2R2cc1->Streams[1]->window = 0;
         $H2R2cc1->Streams[3]->window = 0;
         $savedCapR2cc1 = TCP_Server_CLI::$maxPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H2R2cc1) + 50_000;
         $r2Sse1Ok = $SseR2Map[1]->send(str_repeat('a', 35_000));
         $r2Sse2Refused = $SseR2Map[3]->send(str_repeat('b', 30_000)) === false;
         TCP_Server_CLI::$maxPendingBytes = $savedCapR2cc1;
         $r2CyclesExact = true;
         for ($i = 0; $i < 5; $i++) {
            $SseR2Map[1]->send(str_repeat('c', 4_096));
            $H2R2cc1->Streams[1]->window = 1_024;
            $H2R2cc1->drain($H2R2cc1->Streams[1], 1);
            $w = $callWeigh($H2R2cc1);
            if ($WeighCacheProp->getValue($H2R2cc1) !== -1 || $w !== $exactWeigh($H2R2cc1) || $w < 30_000) {
               $r2CyclesExact = false;
               break;
            }
         }
         $c3['r2cc1SubclassSseCapAndCycles'] = $r2Sse1Ok
            && $r2Sse2Refused
            && $WeighCacheProp->getValue($H2R2cc1) === -1
            && $r2CyclesExact;

         // (8) R2-SEC-2: Subclass permit() reserving directly and then throwing leaves
         //     $weighCache === -1 and exact subsequent weigh().
         Buffers::reset();
         [$ConnR2sec2, , $PeerR2sec2] = $open('10.42.3.16');
         $H2R2sec2 = new class extends Decoder_HTTP2 {
            public bool $shouldThrow = false;

            public function permit (Buffers $Buffers, int $bytes): bool
            {
               $this->weigh();
               $Buffers->reserve($bytes > 0 ? $bytes : 0);
               if ($this->shouldThrow) {
                  throw new RuntimeException('boom-after-direct-reserve');
               }

               return true;
            }
         };
         $ConnR2sec2->Decoder = $H2R2sec2;
         $ConnR2sec2->decoded = $H2R2sec2;
         $handshaked($H2R2sec2, $ConnR2sec2);
         $drain($PeerR2sec2);
         $H2R2sec2->decode($ConnR2sec2, $headersFrame(1, 'POST', '/r2-sec2', [], false), strlen($headersFrame(1, 'POST', '/r2-sec2', [], false)));
         $beforeSec2 = $callWeigh($H2R2sec2);
         $H2R2sec2->shouldThrow = true;
         $caughtSec2 = false;
         try {
            $ChargeC3($H2R2sec2, $H2R2sec2->Streams[1], $H2R2sec2->Streams[1]->Buffers->retained + 32_768);
         }
         catch (RuntimeException) {
            $caughtSec2 = true;
         }
         $afterSec2 = $callWeigh($H2R2sec2);
         $c3['r2sec2ThrowAfterDirectReserve'] = $caughtSec2
            && $WeighCacheProp->getValue($H2R2sec2) === -1
            && $afterSec2 === $exactWeigh($H2R2sec2)
            && $afterSec2 === $beforeSec2 + 32_768;

         yield new Assertion(
            description: 'C3 (R1-SEC-1/CC-2/CC-5 + R2-CC-1/CC-2/SEC-2/TP-2/TP-3): pre-close drops & SSE probes, drain()/file-fail identity guards, exact admit() cap refusal, and FLAG_EXACT-gated weigh() blocking subclass cap bypass & throw drift'
         )
            ->expect($c3)
            ->to->be([
               'sec1UnderReportBlocked' => true,
               'sec1PhantomDosBlocked' => true,
               'sseDropsExact' => true,
               'detachedAndMismatchGuards' => true,
               'throwPermitIsolated' => true,
               'subclassDirectReserveInvalidates' => true,
               'r2cc1SubclassSseCapAndCycles' => true,
               'r2sec2ThrowAfterDirectReserve' => true,
            ])
            ->assert();

         // ==================================================================
         // (D) Packed $counters (emptyCount, retiredFrames, FLAG_EXACT, FLAG_WATCH_DIRTY)
         // ==================================================================
         // D1: CVE-2019-9518 emptyCount cap (MAX_EMPTY_DATA = 32) + window rollover
         //     preserving retiredFrames, FLAG_EXACT, and FLAG_WATCH_DIRTY
         [$ConnD1, , $PeerD1] = $open('10.42.4.1');
         $H2D1 = new Decoder_HTTP2;
         $ConnD1->Decoder = $H2D1;
         $ConnD1->decoded = $H2D1;
         $handshaked($H2D1, $ConnD1);
         $drain($PeerD1);
         $H2D1->decode($ConnD1, $headersFrame(1, 'POST', '/empty-flood', [], false), strlen($headersFrame(1, 'POST', '/empty-flood', [], false)));
         // Pre-seed retiredFrames = 77 and FLAG_WATCH_DIRTY to prove emptyCount & rollover never clobber sibling fields
         $CountersProp->setValue($H2D1, (int) $CountersProp->getValue($H2D1) | (77 << $RETIRED_SHIFT) | $FLAG_WATCH_DIRTY);
         $emptyFrame = $dataFrame(1, '', false);
         $empty32Ok = true;
         for ($i = 0; $i < 32; $i++) {
            $CountersProp->setValue($H2D1, (int) $CountersProp->getValue($H2D1) | $FLAG_WATCH_DIRTY);
            $st = $H2D1->decode($ConnD1, $emptyFrame, strlen($emptyFrame));
            if ($st !== States::Incomplete) {
               $empty32Ok = false;
               break;
            }
         }
         $c32 = (int) $CountersProp->getValue($H2D1);
         $after32Preserved = $empty32Ok
            && ($c32 & $EMPTY_MASK) === 32
            && (($c32 >> $RETIRED_SHIFT) & $RETIRED_MASK) === 77
            && ($c32 & $FLAG_EXACT) === $FLAG_EXACT;

         // Window rollover resets emptyCount to 0 -> 1 while preserving retiredFrames = 77 & FLAG_EXACT
         $EmptyWindowProp->setValue($H2D1, time() - 15);
         $stRoll = $H2D1->decode($ConnD1, $emptyFrame, strlen($emptyFrame));
         $cRoll = (int) $CountersProp->getValue($H2D1);
         $rolloverPreserved = $stRoll === States::Incomplete
            && ($cRoll & $EMPTY_MASK) === 1
            && (($cRoll >> $RETIRED_SHIFT) & $RETIRED_MASK) === 77
            && ($cRoll & $FLAG_EXACT) === $FLAG_EXACT;

         // 32 more inside the new window -> 32nd succeeds (total 32), 33rd fails with ENHANCE_YOUR_CALM
         // and fail() preserves FLAG_EXACT while zeroing emptyCount, retiredFrames, and FLAG_WATCH_DIRTY
         $batch31 = str_repeat($emptyFrame, 31);
         $st32Again = $H2D1->decode($ConnD1, $batch31, strlen($batch31));
         $st33Fail = $H2D1->decode($ConnD1, $emptyFrame, strlen($emptyFrame));
         $cAfterFail = (int) $CountersProp->getValue($H2D1);
         $emptyLimitFailedClean = $st32Again === States::Incomplete
            && $st33Fail === States::Rejected
            && $cAfterFail === $FLAG_EXACT;

         // D2: Post-retire retiredFrames cap (max(256, static::$streams * 4)) preserves emptyCount & FLAG_EXACT
         $savedStreamsD2 = Decoder_HTTP2::$streams;
         Decoder_HTTP2::$streams = 4;
         [$ConnD2, , $PeerD2] = $open('10.42.4.2');
         $H2D2 = new Decoder_HTTP2;
         $ConnD2->Decoder = $H2D2;
         $ConnD2->decoded = $H2D2;
         $handshaked($H2D2, $ConnD2);
         $drain($PeerD2);
         // Open stream 1 so last = 1, retire(), then open stream 3 (refused -> peak = 3, Stream[3] = null)
         $H2D2->decode($ConnD2, $headersFrame(1, 'GET', '/before-retire', [], true), strlen($headersFrame(1, 'GET', '/before-retire', [], true)));
         $H2D2->retire();
         $H2D2->decode($ConnD2, $headersFrame(3, 'POST', '/after-retire', [], false), strlen($headersFrame(3, 'POST', '/after-retire', [], false)));
         // Pre-seed emptyCount = 19 to prove retiredFrames increments preserve emptyCount & FLAG_EXACT
         $CountersProp->setValue($H2D2, (int) $CountersProp->getValue($H2D2) | 19);
         $postRetireData = $dataFrame(3, '', false);
         $st256 = $H2D2->decode($ConnD2, str_repeat($postRetireData, 256), strlen($postRetireData) * 256);
         $c256 = (int) $CountersProp->getValue($H2D2);
         $retired256Ok = $st256 === States::Incomplete
            && (($c256 >> $RETIRED_SHIFT) & $RETIRED_MASK) === 256
            && ($c256 & $EMPTY_MASK) === 19
            && ($c256 & $FLAG_EXACT) === $FLAG_EXACT;
         $st257Fail = $H2D2->decode($ConnD2, $postRetireData, strlen($postRetireData));
         $retired257Failed = $st257Fail === States::Rejected
            && (int) $CountersProp->getValue($H2D2) === $FLAG_EXACT;
         Decoder_HTTP2::$streams = $savedStreamsD2;

         // D3: disconnect() preserves FLAG_EXACT (exact = FLAG_EXACT, subclass = 0) while clearing all other bits
         [$ConnD3a] = $open('10.42.4.3');
         $H2D3Exact = new Decoder_HTTP2;
         $ConnD3a->Decoder = $H2D3Exact;
         $CountersProp->setValue($H2D3Exact, $FLAG_EXACT | $FLAG_WATCH_DIRTY | (55 << $RETIRED_SHIFT) | 12);
         $H2D3Exact->disconnect();
         $discExact = (int) $CountersProp->getValue($H2D3Exact) === $FLAG_EXACT;

         $H2D3Sub = new class extends Decoder_HTTP2 {};
         $CountersProp->setValue($H2D3Sub, $FLAG_WATCH_DIRTY | (55 << $RETIRED_SHIFT) | 12);
         $H2D3Sub->disconnect();
         $discSub = (int) $CountersProp->getValue($H2D3Sub) === 0;

         yield new Assertion(
            description: 'D (packed $counters): emptyCount CVE-2019-9518 limit + rollover, retiredFrames cap, bit isolation, and disconnect()/fail() FLAG_EXACT preservation'
         )
            ->expect([
               'after32Preserved' => $after32Preserved,
               'rolloverPreserved' => $rolloverPreserved,
               'emptyLimitFailedClean' => $emptyLimitFailedClean,
               'retired256Ok' => $retired256Ok,
               'retired257Failed' => $retired257Failed,
               'discExact' => $discExact,
               'discSub' => $discSub,
            ])
            ->to->be([
               'after32Preserved' => true,
               'rolloverPreserved' => true,
               'emptyLimitFailedClean' => true,
               'retired256Ok' => true,
               'retired257Failed' => true,
               'discExact' => true,
               'discSub' => true,
            ])
            ->assert();

         // ==================================================================
         // (E) Same-Class private const Parity, Encoder_ Bound Statics, Inline Request::$queries
         // ==================================================================
         $constPairs = [
            [Decoder_HTTP2::class, 'FRAME_DATA', HTTP2::FRAME_DATA],
            [Decoder_HTTP2::class, 'FRAME_HEADERS', HTTP2::FRAME_HEADERS],
            [Decoder_HTTP2::class, 'FRAME_PRIORITY', HTTP2::FRAME_PRIORITY],
            [Decoder_HTTP2::class, 'FRAME_RST_STREAM', HTTP2::FRAME_RST_STREAM],
            [Decoder_HTTP2::class, 'FRAME_SETTINGS', HTTP2::FRAME_SETTINGS],
            [Decoder_HTTP2::class, 'FRAME_PUSH_PROMISE', HTTP2::FRAME_PUSH_PROMISE],
            [Decoder_HTTP2::class, 'FRAME_PING', HTTP2::FRAME_PING],
            [Decoder_HTTP2::class, 'FRAME_GOAWAY', HTTP2::FRAME_GOAWAY],
            [Decoder_HTTP2::class, 'FRAME_WINDOW_UPDATE', HTTP2::FRAME_WINDOW_UPDATE],
            [Decoder_HTTP2::class, 'FRAME_CONTINUATION', HTTP2::FRAME_CONTINUATION],
            [Decoder_HTTP2::class, 'FLAG_ACK', HTTP2::FLAG_ACK],
            [Decoder_HTTP2::class, 'FLAG_END_STREAM', HTTP2::FLAG_END_STREAM],
            [Decoder_HTTP2::class, 'FLAG_END_HEADERS', HTTP2::FLAG_END_HEADERS],
            [Decoder_HTTP2::class, 'FLAG_PADDED', HTTP2::FLAG_PADDED],
            [Decoder_HTTP2::class, 'FLAG_PRIORITY', HTTP2::FLAG_PRIORITY],
            [Decoder_HTTP2::class, 'STATUS_ESTABLISHED', Connections::STATUS_ESTABLISHED],
            [Encoder_HTTP2::class, 'FRAME_DATA', HTTP2::FRAME_DATA],
            [Encoder_HTTP2::class, 'FRAME_HEADERS', HTTP2::FRAME_HEADERS],
            [Encoder_HTTP2::class, 'FLAG_END_STREAM', HTTP2::FLAG_END_STREAM],
            [Encoder_HTTP2::class, 'FLAG_END_HEADERS', HTTP2::FLAG_END_HEADERS],
            [Encoder_HTTP2::class, 'STATUS_ESTABLISHED', Connections::STATUS_ESTABLISHED],
            [Encoder_HTTP2::class, 'DATA_BATCH', Decoder_HTTP2::DATA_BATCH],
            [Encoder_HTTP2::class, 'FLAG_EXACT', $FLAG_EXACT],
            [Encoder_HTTP2::class, 'FLAG_WATCH_DIRTY', $FLAG_WATCH_DIRTY],
            [Encoder_HTTP2::class, 'FLAG_HAS_MORE', $FLAG_HAS_MORE],
            [TCP_Packages::class, 'STATUS_ESTABLISHED', Connections::STATUS_ESTABLISHED],
         ];
         $constMismatches = [];
         foreach ($constPairs as [$cls, $name, $expected]) {
            $Const = new ReflectionClassConstant($cls, $name);
            if ($Const->isPrivate() === false || $Const->getValue() !== $expected) {
               $constMismatches[] = "{$cls}::{$name}";
            }
         }

         $EncodeMethod = new ReflectionMethod(Encoder_::class, 'encode');
         $encLines = (array) file((string) $EncodeMethod->getFileName());
         $encSource = implode('', array_slice(
            $encLines,
            $EncodeMethod->getStartLine() - 1,
            $EncodeMethod->getEndLine() - $EncodeMethod->getStartLine() + 1
         ));
         $encTokens = [];
         foreach (token_get_all("<?php {$encSource}") as $tok) {
            if (is_array($tok) && in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
               continue;
            }
            $encTokens[] = $tok;
         }
         $staticVarBindings = 0;
         for ($i = 0, $n = count($encTokens) - 1; $i < $n; $i++) {
            if (
               is_array($encTokens[$i]) && $encTokens[$i][0] === T_STATIC
               && is_array($encTokens[$i + 1]) && $encTokens[$i + 1][0] === T_VARIABLE
            ) {
               $staticVarBindings++;
            }
         }

         $mwWorkedByEncoder = [];
         foreach (['Encoder_' => Encoder_::class, 'Encoder_Testing' => Encoder_Testing::class] as $encLabel => $encClass) {
            $eventsFired = [];
            $EvEmitter = new Emitter;
            Emitter::$Instance = $EvEmitter;
            $EvEmitter->listen(RequestEvents::Received, static function () use (&$eventsFired): void {
               $eventsFired[] = 'received';
            });
            $EvEmitter->listen(RequestEvents::Handled, static function () use (&$eventsFired): void {
               $eventsFired[] = 'handled';
            });
            $ReplacementRes = null;
            $replacedWasGuarded = false;
            $Mw = new class ($ReplacementRes) implements Middleware {
               private null|Response $Replaced;

               public function __construct (null|Response &$Replaced)
               {
                  $this->Replaced = &$Replaced;
               }

               public function process (object $Request, object $Response, Closure $Next): object
               {
                  $Replacement = new Response;
                  $this->Replaced = $Replacement;
                  /** @var Response $Res */
                  $Res = $Next($Request, $Replacement);
                  $Res->Header->set('X-P4B-MW', 'yes');

                  return $Res;
               }
            };
            SAPI::$Middlewares = new Middlewares;
            SAPI::$Middlewares->prepend($Mw);
            SAPI::$Handler = static function (Request $Req, Response $Res) use (&$ReplacementRes, &$replacedWasGuarded): Response {
               $replacedWasGuarded = $Res === $ReplacementRes && $Res->cacheable === false;

               return $Res(code: 200, body: 'mw-ok');
            };
            [$ConnE] = $open('10.42.5.1');
            $rawE = "GET /e-mw HTTP/1.1\r\nHost: phase4b.test\r\n\r\n";
            (new Decoder_)->decode($ConnE, $rawE, strlen($rawE));
            $len = null;
            $wireE = $encClass::encode($ConnE, $len);
            $mwWorkedByEncoder[$encLabel] = $eventsFired === ['received', 'handled']
               && $replacedWasGuarded
               && str_contains($wireE, 'X-P4B-MW: yes')
               && str_contains($wireE, 'mw-ok');
         }
         SAPI::$Middlewares = new Middlewares;
         Emitter::$Instance = new Emitter;

         // R1-CC-7: Request subclass overriding public string $query still governs $queries
         $SubReq = new class extends Request {
            public string $query {
               get => 'sub=yes&k=42';
            }
         };
         $URIProp->setValue($SubReq, '/ignored?raw=no');
         $subReqQueriesOk = $SubReq->queries === ['sub' => 'yes', 'k' => '42'];

         // Inline Request::$queries parity + deferred snapshot charging & Refusal
         $ReqEmpty = new Request;
         $URIProp->setValue($ReqEmpty, '/no-query');
         $emptyQueries = $ReqEmpty->queries;
         $emptyQueryCached = $QueryProp->getValue($ReqEmpty) === '' && $ReqEmpty->query === '';

         $ReqTrail = new Request;
         $URIProp->setValue($ReqTrail, '/trailing?');
         $trailQueries = $ReqTrail->queries;
         $trailQueryCached = $QueryProp->getValue($ReqTrail) === '' && $ReqTrail->query === '';

         $uriMulti = '/search?a=1&b=hello%20world&arr[]=x&arr[]=y';
         $ReqDirect = new Request;
         $URIProp->setValue($ReqDirect, $uriMulti);
         $directQueries = $ReqDirect->queries;
         $directQueryStr = $ReqDirect->query;

         $ReqQueryFirst = new Request;
         $URIProp->setValue($ReqQueryFirst, $uriMulti);
         $firstQueryStr = $ReqQueryFirst->query;
         $firstQueries = $ReqQueryFirst->queries;

         Buffers::reset();
         $ReqSnap1 = new Request;
         $URIProp->setValue($ReqSnap1, $uriMulti);
         $Cap1 = $ReqSnap1->capture();
         $before1 = TCP_Server_CLI::$pendingBytes;
         $cap1Queries = $Cap1->queries;
         $chargedDirect = TCP_Server_CLI::$pendingBytes - $before1;
         $Cap1->clean();

         Buffers::reset();
         $ReqSnap2 = new Request;
         $URIProp->setValue($ReqSnap2, $uriMulti);
         $Cap2 = $ReqSnap2->capture();
         $before2 = TCP_Server_CLI::$pendingBytes;
         $_ = $Cap2->query;
         $cap2Queries = $Cap2->queries;
         $chargedTwoStep = TCP_Server_CLI::$pendingBytes - $before2;
         $Cap2->clean();

         Buffers::reset();
         $ReqRefuse = new Request;
         $URIProp->setValue($ReqRefuse, '/tight?' . str_repeat('k=v&', 200));
         $CapRefuse = $ReqRefuse->capture();
         $savedCap = TCP_Server_CLI::$maxWorkerPendingBytes;
         TCP_Server_CLI::$maxWorkerPendingBytes = 1;
         $refusedQueries = false;
         try {
            $_ = $CapRefuse->queries;
         }
         catch (Refusal) {
            $refusedQueries = true;
         }
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedCap;
         $refusalUncached = $refusedQueries
            && $QueryProp->getValue($CapRefuse) === null
            && $QueriesProp->getValue($CapRefuse) === null;
         $CapRefuse->clean();

         yield new Assertion(
            description: 'E (R1-CC-7 + R1-TP-6): private const parity, Encoder_ zero static $var bindings + bound statics & replacement-Response guard on Encoder_/Encoder_Testing, and inline Request::$queries parity + subclass override'
         )
            ->expect([
               'constMismatches' => $constMismatches,
               'staticBindings' => $staticVarBindings,
               'mwWorked' => $mwWorkedByEncoder,
               'empty' => $emptyQueries === [] && $emptyQueryCached,
               'trailing' => $trailQueries === [] && $trailQueryCached,
               'multiParity' => $directQueries === $firstQueries
                  && $directQueryStr === $firstQueryStr
                  && $directQueries === ['a' => '1', 'b' => 'hello world', 'arr' => ['x', 'y']],
               'chargeParity' => $cap1Queries === $cap2Queries
                  && $chargedDirect === $chargedTwoStep
                  && $chargedDirect > 0,
               'refusalUncached' => $refusalUncached,
               'subReqOverride' => $subReqQueriesOk,
            ])
            ->to->be([
               'constMismatches' => [],
               'staticBindings' => 0,
               'mwWorked' => [
                  'Encoder_' => true,
                  'Encoder_Testing' => true,
               ],
               'empty' => true,
               'trailing' => true,
               'multiParity' => true,
               'chargeParity' => true,
               'refusalUncached' => true,
               'subReqOverride' => true,
            ])
            ->assert();

         // ==================================================================
         // (F) Decoder_HTTP2 Slot Budget (<= 75 slots / 1,280 B Zend MM bin) & Strict PATCH BC
         // ==================================================================
         $H2Ref = new ReflectionClass(Decoder_HTTP2::class);
         $backedSlots = [];
         for ($Class = $H2Ref; $Class !== false; $Class = $Class->getParentClass()) {
            foreach ($Class->getProperties() as $Prop) {
               if ($Prop->isStatic() === false && $Prop->isVirtual() === false) {
                  $key = ($Prop->isPrivate() ? "{$Class->getName()}::" : '') . $Prop->getName();
                  $backedSlots[$key] = true;
               }
            }
         }
         $slotCount = count($backedSlots);

         // Warm 1,280 B Zend MM bin then measure 100 exact instances without constructor
         $Warm = $H2Ref->newInstanceWithoutConstructor();
         $Holder = array_fill(0, 100, null);
         gc_collect_cycles();
         $memBefore = memory_get_usage(false);
         for ($i = 0; $i < 100; $i++) {
            $Holder[$i] = $H2Ref->newInstanceWithoutConstructor();
         }
         $memAfter = memory_get_usage(false);
         $bytesPerObj = ($memAfter - $memBefore) / 100;
         unset($Holder, $Warm);

         $newSymbols = [
            [Decoder_HTTP2::class, 'const', 'EMPTY_MASK'],
            [Decoder_HTTP2::class, 'const', 'RETIRED_SHIFT'],
            [Decoder_HTTP2::class, 'const', 'RETIRED_MASK'],
            [Decoder_HTTP2::class, 'const', 'FLAG_EXACT'],
            [Decoder_HTTP2::class, 'const', 'FLAG_WATCH_DIRTY'],
            [Decoder_HTTP2::class, 'const', 'FLAG_HAS_MORE'],
            [Decoder_HTTP2::class, 'property', 'counters'],
            [Decoder_HTTP2::class, 'property', 'weighCache'],
            [Decoder_HTTP2::class, 'property', 'buffersEpoch'],
            [Decoder_HTTP2::class, 'method', 'drop'],
            [Encoder_HTTP2::class, 'const', 'FLAG_EXACT'],
            [Encoder_HTTP2::class, 'const', 'FLAG_WATCH_DIRTY'],
            [Encoder_HTTP2::class, 'const', 'FLAG_HAS_MORE'],
            [Encoder_HTTP2::class, 'property', 'Charge'],
            [Encoder_HTTP2::class, 'property', 'Drop'],
            [Encoder_HTTP2::class, 'property', 'Relaying'],
            [TCP_Packages::class, 'property', 'Relaying'],
            [Encoder_::class, 'property', 'receivedEvent'],
            [Encoder_::class, 'property', 'handledEvent'],
            [Encoder_::class, 'property', 'Core'],
            [Encoder_Testing::class, 'property', 'receivedEvent'],
            [Encoder_Testing::class, 'property', 'handledEvent'],
            [SSE::class, 'property', 'DropHTTP2'],
            [SSE::class, 'method', 'drop'],
         ];
         $bcViolations = [];
         foreach ($newSymbols as [$cls, $kind, $name]) {
            $Reflect = match ($kind) {
               'property' => new ReflectionProperty($cls, $name),
               'method' => new ReflectionMethod($cls, $name),
               default => new ReflectionClassConstant($cls, $name),
            };
            if ($Reflect->isPrivate() === false) {
               $bcViolations[] = "{$cls}::{$name} ({$kind})";
            }
         }

         yield new Assertion(
            description: 'F: Decoder_HTTP2 stays at <= 76 backed instance slots (1,280 B Zend MM bin, +0 B/conn) and every new Phase 4B symbol is strictly private'
         )
            ->expect([
               'slotCountOk' => $slotCount <= 76,
               'zendBinOk' => $bytesPerObj <= 1_280,
               'bcViolations' => $bcViolations,
            ])
            ->to->be([
               'slotCountOk' => true,
               'zendBinOk' => true,
               'bcViolations' => [],
            ])
            ->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
               // ...
            }
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }
         if ($RejectingSelect !== null) {
            try {
               $RejectingSelect->destroy();
            }
            catch (Throwable) {
               // ...
            }
         }
         if ($CountingSelect !== null) {
            try {
               $CountingSelect->destroy();
            }
            catch (Throwable) {
               // ...
            }
         }
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // ...
            }
         }

         $SweeperProp->setValue(null, $OldSweeper);
         $SweepProp->setValue(null, $oldSweep);
         $H1PoolProp->setValue(null, $OldH1Pool);
         $TaintedProp->setValue(null, $OldTainted);
         $ResponsePoolProp->setValue(null, $OldResponsePool);
         $ResponseDeferralsProp->setValue(null, $oldDeferrals);
         $OwnershipScopesProp->setValue(null, $OldScopes);
         $SapiKeyProp->setValue(null, $oldSapiKey);
         $BuffersEpochProp->setValue(null, $oldBuffersEpoch);
         foreach ($SavedEncoder as $key => $val) {
            $EncoderReflection->getProperty($key)->setValue(null, $val);
         }

         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         else if ($Collection !== null) {
            // @ Never leave a destroyed Select assigned to TCP_Server_CLI::$Event (R1-TP-5)
            TCP_Server_CLI::$Event = new Select($Collection);
         }
         TCP_Server_CLI::$Application = $oldApplication;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxWorkerPending;
         TCP_Server_CLI::$maxWriteWallTime = $oldMaxWriteWallTime;
         SAPI::$Handler = $OldHandler ?? static fn (): string => '';
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         SAPI::$production = $oldProduction;
         SAPI::$testIndexHeader = $oldTestIndex;
         if ($oldSapiTests !== null) {
            SAPI::$Tests = $oldSapiTests;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldWpiRequest !== null) {
            $WPI->Request = $OldWpiRequest;
         }
         if ($OldWpiResponse !== null) {
            $WPI->Response = $OldWpiResponse;
         }
         if ($OldWpiRouter !== null) {
            $WPI->Router = $OldWpiRouter;
         }
         Emitter::$Instance = $OldEmitter;
         Throwables::$reporters = $OldReporters;
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         Decoder_HTTP2::$streams = $oldMaxStreams;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         Decoder_HTTP2::$resets = $oldResets;
         Request::$allowedHosts = $oldAllowedHosts;
         Cache::flush();
         Buffers::reset();
         if ($gcWasEnabled) {
            gc_enable();
         }
      }
   }),
);
