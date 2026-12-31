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


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_fill;
use function array_keys;
use function count;
use function debug_zval_dump;
use function fclose;
use function file_put_contents;
use function fopen;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function gc_status;
use function getenv;
use function hrtime;
use function is_array;
use function is_resource;
use function json_decode;
use function max;
use function memory_get_usage;
use function min;
use function ob_get_clean;
use function ob_start;
use function ord;
use function pack;
use function preg_match;
use function print_r;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function stat;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;
use function unpack;
use function usleep;
use function var_dump;
use Closure;
use Fiber;
use Generator;
use LogicException;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handling;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


/**
 * Phase 4C (`v1.5.4`) — Zero-Stream Sync GET HTTP/2 Fast-Path:
 * - (1) Zero-Stream Sync GET fast path stays unmaterialized through `resolve()`
 *   and `Encoder_HTTP2::frame()` (1-frame, multi-frame, `HEAD`, `204`/empty),
 *   emits exact wire bytes, debits `$H2->window`, resets `$syncStream`/`$syncMeta`/`$opened`,
 *   leaves `TCP_Server_CLI::$pendingBytes` leak-free, and guards `Request::adopt()` empty-body writes;
 * - (2) Transparent lazy materialization on EVERY external trigger:
 *   `$H2->Streams[$id]`, `count($H2->Streams)`, `foreach ($H2->Streams ...)`,
 *   `Response::defer()`, `Response::hint()` (103 Early Hints), `SSE::open()`,
 *   and `$Stream->sustained = true`;
 * - (3) Fast-lane fallbacks inside `Encoder_HTTP2::frame()`:
 *   TCP backpressure (`pendingBuffer !== ''`), peer/connection window exhaustion
 *   (partial drain + `WINDOW_UPDATE` finish), `> DATA_BATCH`, and `upload()` file chunks;
 * - (4) Fail-closed budget enforcement:
 *   `resolve()` head rejection under lowered `$maxPendingBytes` & `$maxWorkerPendingBytes`,
 *   `frame()` body rejection under lowered `$maxPendingBytes` & `$maxWorkerPendingBytes`
 *   (without materializing `Stream`, exact `HEADERS + RST_STREAM(ENHANCE_YOUR_CALM)` + `curb()`),
 *   and mid-handler budget exhaustion before `materialize()`;
 * - (5) Sibling streams coexistence (incomplete POST + sync GET):
 *   exact `weigh()`, `$weighCache`, `opened`, `hold()`, `watch()`, and `expire()`
 *   without materializing the sync GET;
 * - (6) Control, lifecycle, security & subclass edge cases:
 *   throwing `Received` listener (`deny()`), `reset()`, peer `FRAME_RST_STREAM`
 *   (+ rapid-reset cap overflow), `disconnect()`, `fail()`, consecutive `decode()`
 *   without `frame()`, `Content-Length: 5` mismatch vs `Content-Length: 0` on `END_STREAM`,
 *   `x-bootgly-test` without mutating 3-tuple `$syncMeta`, `#[Secret]` redaction of `$syncMeta`
 *   across `var_dump`/`print_r`/`debug_zval_dump`/`Dumper` without triggering `&get`,
 *   subclasses overriding `permit()`/`dispatch()`, `FLAG_DRAIN_FAILED` bypass, and Round 2
 *   regression proofs (`R1-SEC-1`, `R1-CC-1`, `R1-CC-2`, `R1-CC-4`, `R1-CC-5`);
 * - (7) Virtual `&get + set` `$Streams` live-sync over `$RawStreams` (full reassignment,
 *   element assign/unset, post-`disconnect()`/`fail()` continuity) and `0` GC roots / `0` GC
 *   cycles refcount teardown (`WeakReference` under `gc_disable()`);
 * - (8) Strict SemVer PATCH BC, `Decoder_HTTP2` backed slot count === `74` (`1,280 B` Zend MM bin),
 *   and exact `$counters` bit layout / disjointness + `Encoder_HTTP2` parity.
 */
return new Test(
   description: 'Phase 4C: Zero-Stream Sync GET HTTP/2 fast path, transparent lazy materialization, fast-lane fallbacks, fail-closed budgets, sibling coexistence, lifecycle/security/subclass/Round-2 parity, and 74-slot PATCH BC',
   test: new Assertions(Case: function (): Generator {
      // ! Save every static/global touched by this suite
      $WPI = WPI;
      $OldServer = isSet($WPI->Server) ? $WPI->Server : null;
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
      $oldListenerProtocols = HTTP_Server_CLI::$ListenerProtocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldProduction = SAPI::$production;
      $oldTestIndex = SAPI::$testIndexHeader;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldWpiRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWpiResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWpiRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldEmitter = Emitter::$Instance;
      $OldSessionHandler = SessionHandler::$instance;
      $OldLoggerSinks = Logger::$Sinks;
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
      $LingeringProp = new ReflectionProperty(Connections::class, 'Lingering');
      $SupervisedProp = new ReflectionProperty(Connections::class, 'Supervised');
      $CarryingProp = new ReflectionProperty(Connections::class, 'Carrying');
      $SelectedProp = new ReflectionProperty(Connections::class, 'Selected');
      $ResponsePoolProp = new ReflectionProperty(Response::class, 'Pool');
      $ResponseDeferralsProp = new ReflectionProperty(Response::class, 'deferrals');
      $OwnershipScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $OwnershipLiveProp = new ReflectionProperty(Ownership::class, 'liveLifetimes');
      $BuffersTotalProp = new ReflectionProperty(Buffers::class, 'total');
      $BuffersHeldProp = new ReflectionProperty(Buffers::class, 'held');
      $BuffersEpochProp = new ReflectionProperty(Buffers::class, 'epoch');
      $SapiKeyProp = new ReflectionProperty(SAPI::class, 'key');
      $oldSapiKey = $SapiKeyProp->getValue(null);

      $EncoderRef = new ReflectionClass(Encoder_::class);
      $encoderKeys = [
         'wire', 'Admitted', 'admittedBody', 'admittedFields', 'admittedPrepared',
         'admittedQueued', 'admittedMasked', 'admittedType', 'admittedPreset',
         'admittedCode', 'admittedHints', 'admittedStream', 'admittedChunked',
         'admittedEncoded', 'adopted', 'handled', 'mutated', 'observed', 'mediated', 'guarded',
      ];
      $SavedEncoder = [];
      foreach ($encoderKeys as $key) {
         $SavedEncoder[$key] = $EncoderRef->getProperty($key)->getValue(null);
      }

      $OldSweeper = $SweeperProp->getValue(null);
      $oldSweep = $SweepProp->getValue(null);
      $OldLingering = $LingeringProp->getValue(null);
      $OldSupervised = $SupervisedProp->getValue(null);
      $OldCarrying = $CarryingProp->getValue(null);
      $OldSelected = $SelectedProp->getValue(null);
      $OldResponsePool = $ResponsePoolProp->getValue(null);
      $oldDeferrals = $ResponseDeferralsProp->getValue(null);
      $OldScopes = $OwnershipScopesProp->getValue(null);
      $oldLiveLifetimes = $OwnershipLiveProp->getValue(null);
      $oldBuffersEpoch = $BuffersEpochProp->getValue(null);

      $StreamsProp = new ReflectionProperty(Decoder_HTTP2::class, 'Streams');
      $RawStreamsProp = new ReflectionProperty(Decoder_HTTP2::class, 'RawStreams');
      $SyncStreamProp = new ReflectionProperty(Decoder_HTTP2::class, 'syncStream');
      $SyncMetaProp = new ReflectionProperty(Decoder_HTTP2::class, 'syncMeta');
      $WeighCacheProp = new ReflectionProperty(Decoder_HTTP2::class, 'weighCache');
      $CountersProp = new ReflectionProperty(Decoder_HTTP2::class, 'counters');
      $BudgetWindowProp = new ReflectionProperty(Decoder_HTTP2::class, 'budgetWindow');
      $BudgetRefusalsProp = new ReflectionProperty(Decoder_HTTP2::class, 'budgetRefusals');
      $ChurnProp = new ReflectionProperty(Decoder_HTTP2::class, 'churn');
      $SinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'since');
      $AbortedAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'abortedAt');
      $IncompleteAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteAborts');
      $UncompletedAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'uncompletedAborts');
      $ReclaimableProp = new ReflectionProperty(Decoder_HTTP2::class, 'reclaimable');
      $ReclaimIdleProp = new ReflectionProperty(Decoder_HTTP2::class, 'reclaimIdle');
      $ControlWroteProp = new ReflectionProperty(Decoder_HTTP2::class, 'controlWrote');
      $PipeliningProp = new ReflectionProperty(Decoder_HTTP2::class, 'pipelining');
      $ResponseExchangeProp = new ReflectionProperty(Response::class, 'Exchange');
      $ResponseCancelProp = new ReflectionProperty(Response::class, 'Cancellation');
      $FLAG_EXACT = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_EXACT'))->getValue();
      $FLAG_DRAIN_FAILED = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_DRAIN_FAILED'))->getValue();

      $callWeigh = Closure::bind(static fn (Decoder_HTTP2 $D): int => $D->weigh(), null, Decoder_HTTP2::class);
      $callHold = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->hold(), null, Decoder_HTTP2::class);
      $callOwe = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->owe(), null, Decoder_HTTP2::class);
      $callWatch = Closure::bind(static function (Decoder_HTTP2 $D): void {
         $D->watch();
      }, null, Decoder_HTTP2::class);
      $callExpire = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->expire(), null, Decoder_HTTP2::class);
      $callReset = Closure::bind(static fn (Decoder_HTTP2 $D, int $stream, Errors $Error): null => $D->reset($stream, $Error), null, Decoder_HTTP2::class);
      $callFail = Closure::bind(static fn (Decoder_HTTP2 $D, Packages $P, Errors $Error, string $debug): States => $D->fail($P, $Error, $debug), null, Decoder_HTTP2::class);
      $callPump = Closure::bind(static function (Decoder_HTTP2 $D, Packages $P): void {
         $D->pump($P);
      }, null, Decoder_HTTP2::class);
      $callRetain = Closure::bind(static function (Response $R, Cancellation $C): void {
         $R->retain($C);
      }, null, Response::class);
      $callSubstitute = Closure::bind(static fn (): Response => Response::substitute(), null, Response::class);
      $bindResponse = Closure::bind(static function (Response $R, Connection $P, Request $Req): void {
         $R->Package = $P;
         $R->Request = $Req;
      }, null, Response::class);
      $callReqWeigh = Closure::bind(static fn (Request $R): int => $R->weigh(), null, Request::class);

      $Sockets = [];
      $Live = [];
      $TempFiles = [];
      $Select = null;
      $Collection = null;
      $portSeq = 56500;

      $open = static function (string $IP = '127.0.0.1', bool $encrypted = false) use (&$Sockets, &$Live, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Phase 4C test could not open UNIX socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         $Conn = new Connection($Pair[0], $IP, ++$portSeq, 0, false);
         if ($encrypted) {
            $Conn->encrypted = true;
         }
         $Live[] = $Conn;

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

      $headersFrame = static function (int $stream, string $method, string $path, array $extra = [], bool $endStream = true, string $scheme = 'http'): string {
         $list = [
            [':method', $method],
            [':scheme', $scheme],
            [':path', $path],
            [':authority', 'phase4c.test'],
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

      $newH2 = static function (string $IP = '127.0.0.1', bool $encrypted = false) use ($open, $drain): array {
         [$Conn, $Sock, $Peer] = $open($IP, $encrypted);
         $H2 = new Decoder_HTTP2;
         $Conn->Decoder = $H2;
         $Conn->decoded = $H2;
         $preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $H2->decode($Conn, $preface, strlen($preface));
         $H2->outbox = '';
         $drain($Peer);

         return [$Conn, $Sock, $Peer, $H2];
      };

      try {
         Timer::del();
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

         // R3-TP-7: Pre-pump materialize() fail-closed guards in FRAME_HEADERS & FRAME_CONTINUATION
         //          when TCP_Server_CLI::$Event is not initialized (inline when unset, subprocess fallback otherwise)
         $r3Tp7PrePumpOk = false;
         if (isSet(TCP_Server_CLI::$Event) === false) {
            $r3Tp7PrePumpOk = true;
            foreach (['headers', 'continuation'] as $r3Tp7Variant) {
               [$ConnP7, , $PeerP7, $H2P7] = $newH2($r3Tp7Variant === 'headers' ? '10.43.0.1' : '10.43.0.2');
               $SiblingP7 = new Stream(1, 65_535, 65_535, $H2P7->Bodies, 0);
               $SiblingP7->ended = true;
               $SiblingP7->backlog = 'r3-tp7-parked';
               $SiblingP7->drained = time();
               $H2P7->window = 0;
               $H2P7->Streams = [1 => $SiblingP7];

               $TriggerReqP7 = new Request;
               $TriggerReqP7->attributes['r3tp7'] = new class ($BuffersTotalProp) {
                  private ReflectionProperty $TotalProp;

                  public function __construct (ReflectionProperty $TotalProp)
                  {
                     $this->TotalProp = $TotalProp;
                  }

                  public function __destruct ()
                  {
                     $total = (int) $this->TotalProp->getValue(null);
                     TCP_Server_CLI::$maxWorkerPendingBytes = $total + 1;
                  }
               };
               HTTP_Server_CLI::$Request = $TriggerReqP7;
               unset($TriggerReqP7);

               if ($r3Tp7Variant === 'headers') {
                  $wireP7 = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100))
                     . $headersFrame(3, 'GET', '/r3-tp7-hdr', [], true);
               }
               else {
                  $blockP7 = HPACK::encode([
                     [':method', 'GET'],
                     [':scheme', 'http'],
                     [':path', '/r3-tp7-cont'],
                     [':authority', 'phase4c.test'],
                  ]);
                  $splitP7 = (int) (strlen($blockP7) / 2);
                  $wireP7 = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100))
                     . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 3, substr($blockP7, 0, $splitP7))
                     . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 3, substr($blockP7, $splitP7));
               }

               try {
                  $stP7 = $H2P7->decode($ConnP7, $wireP7, strlen($wireP7));
               }
               finally {
                  TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
               }
               $peerWireP7 = $drain($PeerP7);
               $variantP7Ok = $stP7 === States::Rejected
                  && $ConnP7->rejected === true
                  && $SyncStreamProp->getValue($H2P7) === 0
                  && $RawStreamsProp->getValue($H2P7) === []
                  && $H2P7->opened === 0
                  && str_contains($peerWireP7, pack('N', Errors::EnhanceYourCalm->value))
                  && str_contains($peerWireP7, 'r3-tp7-parked') === false;
               $H2P7->disconnect();
               if ($variantP7Ok === false) {
                  $r3Tp7PrePumpOk = false;
               }
            }
            Buffers::reset();
         }
         else {
            $r3Tp7Script = <<<'PHP'
               require (string) getenv('BOOTGLY_R3TP7_AUTOBOOT');
               $noEvent = isset(\Bootgly\WPI\Interfaces\TCP_Server_CLI::$Event) === false;
               \Bootgly\WPI\Interfaces\TCP_Server_CLI::$maxPendingBytes = 8 * 1024 * 1024;
               \Bootgly\WPI\Interfaces\TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
               \Bootgly\WPI\Interfaces\TCP_Server_CLI::$connectionIdleTimeout = 0;
               \Bootgly\WPI\Interfaces\TCP_Server_CLI::$maxWriteWallTime = 5;
               $TotalProp = new ReflectionProperty(\Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers::class, 'total');
               $SyncProp = new ReflectionProperty(\Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2::class, 'syncStream');
               $RawProp = new ReflectionProperty(\Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2::class, 'RawStreams');
               $results = ['noEvent' => $noEvent];
               foreach (['headers', 'continuation'] as $variant) {
                  $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  stream_set_blocking($Pair[0], false);
                  stream_set_blocking($Pair[1], false);
                  $Conn = new \Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection($Pair[0], '10.43.0.9', 56499, 0, false);
                  $H2 = new \Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
                  $Conn->Decoder = $H2;
                  $Conn->decoded = $H2;
                  $preface = \Bootgly\WPI\Modules\HTTP2::PREFACE . \Bootgly\WPI\Modules\HTTP2\Frame::pack(\Bootgly\WPI\Modules\HTTP2::FRAME_SETTINGS, 0, 0, '');
                  $H2->decode($Conn, $preface, strlen($preface));
                  $H2->outbox = '';
                  while (($c = @fread($Pair[1], 65_536)) !== false && $c !== '') {}
                  $Sibling = new \Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream(1, 65_535, 65_535, $H2->Bodies, 0);
                  $Sibling->ended = true;
                  $Sibling->backlog = 'r3-tp7-parked';
                  $Sibling->drained = time();
                  $H2->window = 0;
                  $H2->Streams = [1 => $Sibling];
                  $Trigger = new \Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
                  $Trigger->attributes['r3tp7'] = new class ($TotalProp) {
                     private ReflectionProperty $TotalProp;
                     public function __construct (ReflectionProperty $TotalProp) { $this->TotalProp = $TotalProp; }
                     public function __destruct () { \Bootgly\WPI\Interfaces\TCP_Server_CLI::$maxWorkerPendingBytes = ((int) $this->TotalProp->getValue(null)) + 1; }
                  };
                  \Bootgly\WPI\Nodes\HTTP_Server_CLI::$Request = $Trigger;
                  unset($Trigger);
                  $block = \Bootgly\WPI\Modules\HTTP2\HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', "/r3-tp7-{$variant}"], [':authority', 'phase4c.test']]);
                  if ($variant === 'headers') {
                     $wire = \Bootgly\WPI\Modules\HTTP2\Frame::pack(\Bootgly\WPI\Modules\HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100))
                        . \Bootgly\WPI\Modules\HTTP2\Frame::pack(\Bootgly\WPI\Modules\HTTP2::FRAME_HEADERS, \Bootgly\WPI\Modules\HTTP2::FLAG_END_HEADERS | \Bootgly\WPI\Modules\HTTP2::FLAG_END_STREAM, 3, $block);
                  }
                  else {
                     $split = (int) (strlen($block) / 2);
                     $wire = \Bootgly\WPI\Modules\HTTP2\Frame::pack(\Bootgly\WPI\Modules\HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100))
                        . \Bootgly\WPI\Modules\HTTP2\Frame::pack(\Bootgly\WPI\Modules\HTTP2::FRAME_HEADERS, \Bootgly\WPI\Modules\HTTP2::FLAG_END_STREAM, 3, substr($block, 0, $split))
                        . \Bootgly\WPI\Modules\HTTP2\Frame::pack(\Bootgly\WPI\Modules\HTTP2::FRAME_CONTINUATION, \Bootgly\WPI\Modules\HTTP2::FLAG_END_HEADERS, 3, substr($block, $split));
                  }
                  $st = $H2->decode($Conn, $wire, strlen($wire));
                  \Bootgly\WPI\Interfaces\TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
                  $peerWire = '';
                  while (($c = @fread($Pair[1], 65_536)) !== false && $c !== '') { $peerWire .= $c; }
                  $results[$variant] = $st === \Bootgly\WPI\Endpoints\Servers\Decoder\States::Rejected
                     && $Conn->rejected === true
                     && $SyncProp->getValue($H2) === 0
                     && $RawProp->getValue($H2) === []
                     && $H2->opened === 0
                     && str_contains($peerWire, pack('N', \Bootgly\WPI\Modules\HTTP2\Errors::EnhanceYourCalm->value))
                     && str_contains($peerWire, 'r3-tp7-parked') === false;
                  $H2->disconnect();
                  if (is_resource($Pair[0])) { @fclose($Pair[0]); }
                  if (is_resource($Pair[1])) { @fclose($Pair[1]); }
               }
               echo 'R3TP7 ' . json_encode($results) . "\n";
               PHP;
            $r3Tp7Env = (array) getenv();
            $r3Tp7Root = BOOTGLY_ROOT_DIR;
            $r3Tp7Env['BOOTGLY_R3TP7_AUTOBOOT'] = "{$r3Tp7Root}autoboot.php";
            $r3Tp7Proc = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $r3Tp7Script],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
               $r3Tp7Pipes,
               BOOTGLY_ROOT_BASE,
               $r3Tp7Env
            );
            if (is_resource($r3Tp7Proc)) {
               stream_set_blocking($r3Tp7Pipes[1], false);
               $r3Tp7Out = '';
               $r3Tp7Deadline = hrtime(true) + 10_000_000_000;
               do {
                  $r3Tp7Out .= (string) stream_get_contents($r3Tp7Pipes[1]);
                  $r3Tp7Status = proc_get_status($r3Tp7Proc);
                  if ($r3Tp7Status['running'] === false) {
                     break;
                  }
                  usleep(5_000);
               }
               while (hrtime(true) < $r3Tp7Deadline);
               if ($r3Tp7Status['running']) {
                  proc_terminate($r3Tp7Proc);
               }
               $r3Tp7Out .= (string) stream_get_contents($r3Tp7Pipes[1]);
               fclose($r3Tp7Pipes[1]);
               $r3Tp7Exit = proc_close($r3Tp7Proc);
               if ($r3Tp7Exit === 0 && preg_match('/^R3TP7 (.+)$/m', $r3Tp7Out, $r3Tp7Match) === 1) {
                  $r3Tp7Parsed = json_decode($r3Tp7Match[1], true);
                  $r3Tp7PrePumpOk = is_array($r3Tp7Parsed)
                     && ($r3Tp7Parsed['noEvent'] ?? false) === true
                     && ($r3Tp7Parsed['headers'] ?? false) === true
                     && ($r3Tp7Parsed['continuation'] ?? false) === true;
               }
            }
         }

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
         $ResponsePoolProp->setValue(null, []);

         // ==================================================================
         // (1) Zero-Stream Sync GET Fast Path (1-frame, multi-frame, HEAD, 204, adopt)
         // ==================================================================
         [$Conn1, $Sock1, $Peer1, $H21] = $newH2('10.43.1.1');
         // Warm HPACK reservation on first request so base ledger is steady
         $warmFrame = $headersFrame(1, 'GET', '/warm', [], true);
         $H21->decode($Conn1, $warmFrame, strlen($warmFrame));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'warm'), 200, HTTP_Server_CLI::$Request, [], $Conn1, $len);
         $baseLedger = TCP_Server_CLI::$pendingBytes;
         $baseTotal = (int) $BuffersTotalProp->getValue(null);

         $sawInHandler = [];
         $body1 = 'Hello, Zero-Stream HTTP/2!';
         $winBefore1 = $H21->window;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H21, $RawStreamsProp, $SyncStreamProp, $SyncMetaProp, $body1, &$sawInHandler
         ): Response {
            $syncVal = (int) $SyncStreamProp->getValue($H21);
            $rawStreams = $RawStreamsProp->getValue($H21);
            $meta = $SyncMetaProp->getValue($H21);
            $sawInHandler = [
               'syncNonZero' => $syncVal !== 0,
               'syncId' => $syncVal >> 32,
               'syncHeadPositive' => ($syncVal & 0xFFFF_FFFF) > 0,
               'rawStreamsEmpty' => $rawStreams === [],
               'metaValid' => is_array($meta)
                  && count($meta) === 3
                  && $meta[0] === 'GET'
                  && $meta[1] === '/sync-get'
                  && ($meta[2]['host'] ?? null) === 'phase4c.test',
               'opened' => $H21->opened,
               'reqBodyLen' => $Req->Body->length,
               'reqBodyDown' => $Req->Body->downloaded,
               'reqBodyPos' => $Req->Body->position,
            ];

            return $Res(code: 200, body: $body1);
         };
         fwrite($Peer1, $headersFrame(3, 'GET', '/sync-get', [], true));
         $Conn1->reading($Sock1);
         $wire1 = $drain($Peer1);
         [$frames1, $exact1] = $parseFrames($wire1);
         $Codec1 = new HPACK(4096);
         $head1 = $Codec1->decode($frames1[0]['payload'] ?? '', 16_384);
         $status1 = '';
         foreach ($head1 ?? [] as [$n, $v]) {
            if ($n === ':status') {
               $status1 = $v;
            }
         }

         $afterSync1 = [
            'exact' => $exact1,
            'frameCount' => count($frames1),
            'types' => [$frames1[0]['type'] ?? -1, $frames1[1]['type'] ?? -1],
            'status' => $status1,
            'body' => $frames1[1]['payload'] ?? '',
            'endStream' => (($frames1[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0,
            'winDebited' => $winBefore1 - $H21->window === strlen($body1),
            'syncCleared' => $SyncStreamProp->getValue($H21) === 0,
            'metaCleared' => $SyncMetaProp->getValue($H21) === null,
            'openedZero' => $H21->opened === 0,
            'rawEmpty' => $RawStreamsProp->getValue($H21) === [],
            'ledgerDelta' => TCP_Server_CLI::$pendingBytes - $baseLedger,
            'totalDelta' => (int) $BuffersTotalProp->getValue(null) - $baseTotal,
         ];

         // Multi-frame Sync GET (20,000 B > 16,384 frame limit, fits both windows & DATA_BATCH)
         $bodyMulti = str_repeat('m', 20_000);
         $winBeforeMulti = $H21->window;
         $multiRawEmpty = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H21, $RawStreamsProp, $SyncStreamProp, $bodyMulti, &$multiRawEmpty): Response {
            $multiRawEmpty = $RawStreamsProp->getValue($H21) === [] && (int) $SyncStreamProp->getValue($H21) !== 0;

            return $Res(code: 200, body: $bodyMulti);
         };
         fwrite($Peer1, $headersFrame(5, 'GET', '/sync-multi', [], true));
         $Conn1->reading($Sock1);
         $wireMulti = $drain($Peer1);
         [$framesMulti, $exactMulti] = $parseFrames($wireMulti);
         $Codec1->decode($framesMulti[0]['payload'] ?? '', 16_384);
         $multiData = '';
         $multiDataCount = 0;
         foreach ($framesMulti as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $multiData .= $fr['payload'];
               $multiDataCount++;
            }
         }

         // HEAD with non-empty body (stays unmaterialized, 0 DATA, content-length preserved, 0 window debit)
         $winBeforeHead = $H21->window;
         $headRawEmpty = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H21, $RawStreamsProp, $SyncStreamProp, &$headRawEmpty): Response {
            $headRawEmpty = $RawStreamsProp->getValue($H21) === [] && (int) $SyncStreamProp->getValue($H21) !== 0;

            return $Res(code: 200, body: 'twelve bytes');
         };
         fwrite($Peer1, $headersFrame(7, 'HEAD', '/sync-head', [], true));
         $Conn1->reading($Sock1);
         $wireHead = $drain($Peer1);
         [$framesHead, $exactHead] = $parseFrames($wireHead);
         $headFields = $Codec1->decode($framesHead[0]['payload'] ?? '', 16_384) ?? [];
         $headCL = '';
         foreach ($headFields as [$n, $v]) {
            if ($n === 'content-length') {
               $headCL = $v;
            }
         }

         // 204 empty body (stays unmaterialized, 1 HEADERS(END_STREAM), 0 DATA)
         $emptyRawEmpty = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H21, $RawStreamsProp, $SyncStreamProp, &$emptyRawEmpty): Response {
            $emptyRawEmpty = $RawStreamsProp->getValue($H21) === [] && (int) $SyncStreamProp->getValue($H21) !== 0;

            return $Res(code: 204, body: '');
         };
         fwrite($Peer1, $headersFrame(9, 'GET', '/sync-204', [], true));
         $Conn1->reading($Sock1);
         $wireEmpty = $drain($Peer1);
         [$framesEmpty, $exactEmpty] = $parseFrames($wireEmpty);

         // Request::adopt() empty-body guard on reused Request (dirty -> 0 -> 0)
         $ReusedReq = new Request;
         $ReusedReq->adopt($Conn1, 'POST', '/dirty', ['host' => 'phase4c.test'], 'payload', 11);
         $ReusedReq->Body->position = 4;
         $ReusedReq->adopt($Conn1, 'GET', '/clean1', ['host' => 'phase4c.test'], '', 13);
         $clean1 = [$ReusedReq->Body->raw, $ReusedReq->Body->length, $ReusedReq->Body->downloaded, $ReusedReq->Body->position];
         $ReusedReq->adopt($Conn1, 'GET', '/clean2', ['host' => 'phase4c.test'], '', 15);
         $clean2 = [$ReusedReq->Body->raw, $ReusedReq->Body->length, $ReusedReq->Body->downloaded, $ReusedReq->Body->position];

         yield new Assertion(
            description: '1: Zero-Stream Sync GET (1-frame, multi-frame, HEAD, 204) stays unmaterialized end-to-end with exact wire/window/ledger parity and Request::adopt() empty-body reset'
         )
            ->expect([
               'inHandler' => $sawInHandler,
               'afterSync1' => $afterSync1,
               'multi' => [
                  'exact' => $exactMulti,
                  'rawEmpty' => $multiRawEmpty && $RawStreamsProp->getValue($H21) === [],
                  'dataFrames' => $multiDataCount,
                  'bodyMatch' => $multiData === $bodyMulti,
                  'winDebited' => $winBeforeMulti - $H21->window === 20_000,
                  'opened' => $H21->opened,
               ],
               'head' => [
                  'exact' => $exactHead,
                  'rawEmpty' => $headRawEmpty && $RawStreamsProp->getValue($H21) === [],
                  'frameCount' => count($framesHead),
                  'endStream' => (($framesHead[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0,
                  'cl' => $headCL,
                  'winUnchanged' => $H21->window === $winBeforeHead,
               ],
               'empty204' => [
                  'exact' => $exactEmpty,
                  'rawEmpty' => $emptyRawEmpty && $RawStreamsProp->getValue($H21) === [],
                  'frameCount' => count($framesEmpty),
                  'endStream' => (($framesEmpty[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0,
                  'ledgerDelta' => TCP_Server_CLI::$pendingBytes - $baseLedger,
               ],
               'adoptReset' => ['clean1' => $clean1, 'clean2' => $clean2],
            ])
            ->to->be([
               'inHandler' => [
                  'syncNonZero' => true,
                  'syncId' => 3,
                  'syncHeadPositive' => true,
                  'rawStreamsEmpty' => true,
                  'metaValid' => true,
                  'opened' => 1,
                  'reqBodyLen' => 0,
                  'reqBodyDown' => 0,
                  'reqBodyPos' => 0,
               ],
               'afterSync1' => [
                  'exact' => true,
                  'frameCount' => 2,
                  'types' => [HTTP2::FRAME_HEADERS, HTTP2::FRAME_DATA],
                  'status' => '200',
                  'body' => $body1,
                  'endStream' => true,
                  'winDebited' => true,
                  'syncCleared' => true,
                  'metaCleared' => true,
                  'openedZero' => true,
                  'rawEmpty' => true,
                  'ledgerDelta' => 0,
                  'totalDelta' => 0,
               ],
               'multi' => [
                  'exact' => true,
                  'rawEmpty' => true,
                  'dataFrames' => 2,
                  'bodyMatch' => true,
                  'winDebited' => true,
                  'opened' => 0,
               ],
               'head' => [
                  'exact' => true,
                  'rawEmpty' => true,
                  'frameCount' => 1,
                  'endStream' => true,
                  'cl' => '12',
                  'winUnchanged' => true,
               ],
               'empty204' => [
                  'exact' => true,
                  'rawEmpty' => true,
                  'frameCount' => 1,
                  'endStream' => true,
                  'ledgerDelta' => 0,
               ],
               'adoptReset' => [
                  'clean1' => ['', 0, 0, 0],
                  'clean2' => ['', 0, 0, 0],
               ],
            ])
            ->assert();

         // ==================================================================
         // (2) Transparent Lazy Materialization on EVERY External Trigger
         // ==================================================================
         [$Conn2, $Sock2, $Peer2, $H22] = $newH2('10.43.2.1');
         // Warm HPACK
         $Codec2 = new HPACK(4096);
         $syncCodec2 = static function (string $wire) use ($parseFrames, $Codec2): void {
            [$frames] = $parseFrames($wire);
            foreach ($frames as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $Codec2->decode($fr['payload'], 16_384);
               }
            }
         };
         $fWarm2 = $headersFrame(1, 'GET', '/w2', [], true);
         $H22->decode($Conn2, $fWarm2, strlen($fWarm2));
         $len = null;
         $syncCodec2(Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $Conn2, $len));
         $baseLedger2 = TCP_Server_CLI::$pendingBytes;

         $matResults = [];

         // 2a: Direct read $H2->Streams[$id] (both cleartext http and encrypted https)
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22, $RawStreamsProp, $SyncStreamProp, $SyncMetaProp, &$matResults): Response {
            $beforeRaw = $RawStreamsProp->getValue($H22);
            $Stream = $H22->Streams[$Req->stream] ?? null;
            $matResults['indexRead'] = $beforeRaw === []
               && $Stream instanceof Stream
               && $Stream->id === $Req->stream
               && $Stream->method === 'GET'
               && $Stream->target === '/mat-index'
               && $Stream->scheme === 'http'
               && $Stream->authority === 'phase4c.test'
               && $Stream->ended === true
               && $Stream->head > 0
               && $Stream->Buffers->retained === $Stream->head
               && $SyncStreamProp->getValue($H22) === 0
               && $SyncMetaProp->getValue($H22) === null
               && $H22->opened === 1;

            return $Res(code: 200, body: 'idx');
         };
         fwrite($Peer2, $headersFrame(3, 'GET', '/mat-index', [], true));
         $Conn2->reading($Sock2);
         $syncCodec2($drain($Peer2));

         // 2a-https: 3-tuple $syncMeta materializes scheme='https' on encrypted connection
         [$Conn2s, , , $H22s] = $newH2('10.43.2.2', encrypted: true);
         $fHttps = $headersFrame(1, 'GET', '/mat-https', [], true, scheme: 'https');
         $H22s->decode($Conn2s, $fHttps, strlen($fHttps));
         $metaHttps = $SyncMetaProp->getValue($H22s);
         $MatHttps = $H22s->Streams[1] ?? null;
         $matResults['httpsMaterialize'] = is_array($metaHttps)
            && count($metaHttps) === 3
            && $MatHttps instanceof Stream
            && $MatHttps->scheme === 'https'
            && $MatHttps->authority === 'phase4c.test'
            && $MatHttps->method === 'GET'
            && $MatHttps->target === '/mat-https';
         $H22s->disconnect();

         // 2b: count($H2->Streams)
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22, $RawStreamsProp, $SyncStreamProp, &$matResults): Response {
            $beforeRaw = $RawStreamsProp->getValue($H22);
            $cnt = count($H22->Streams);
            $matResults['countRead'] = $beforeRaw === []
               && $cnt === 1
               && $SyncStreamProp->getValue($H22) === 0
               && isSet($RawStreamsProp->getValue($H22)[$Req->stream]);

            return $Res(code: 200, body: 'cnt');
         };
         fwrite($Peer2, $headersFrame(5, 'GET', '/mat-count', [], true));
         $Conn2->reading($Sock2);
         $syncCodec2($drain($Peer2));

         // 2c: foreach ($H2->Streams ...)
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22, $RawStreamsProp, $SyncStreamProp, &$matResults): Response {
            $beforeRaw = $RawStreamsProp->getValue($H22);
            $ids = [];
            foreach ($H22->Streams as $sid => $S) {
               $ids[] = [$sid, $S->target];
            }
            $matResults['foreachRead'] = $beforeRaw === []
               && $ids === [[$Req->stream, '/mat-foreach']]
               && $SyncStreamProp->getValue($H22) === 0;

            return $Res(code: 200, body: 'fe');
         };
         fwrite($Peer2, $headersFrame(7, 'GET', '/mat-foreach', [], true));
         $Conn2->reading($Sock2);
         $syncCodec2($drain($Peer2));

         // 2d: Response::defer()
         $deferSawMat = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22, $RawStreamsProp, $SyncStreamProp, &$deferSawMat): Response {
            return $Res->defer(static function (Response $D) use ($H22, $RawStreamsProp, $SyncStreamProp, $Req, &$deferSawMat): void {
               $deferSawMat = $SyncStreamProp->getValue($H22) === 0
                  && isSet($RawStreamsProp->getValue($H22)[$Req->stream]);
               $D(code: 200, body: 'deferred-ok');
            });
         };
         fwrite($Peer2, $headersFrame(9, 'GET', '/mat-defer', [], true));
         $Conn2->reading($Sock2);
         $wireDefer = $drain($Peer2);
         $syncCodec2($wireDefer);
         $matResults['defer'] = $deferSawMat
            && str_contains($wireDefer, 'deferred-ok')
            && $H22->opened === 0
            && $SyncStreamProp->getValue($H22) === 0;

         // 2e: Response::hint() (103 Early Hints)
         $hintMat = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22, $RawStreamsProp, $SyncStreamProp, &$hintMat): Response {
            $beforeRaw = $RawStreamsProp->getValue($H22);
            $Res->hint('</style.css>; rel=preload; as=style');
            $hintMat = $beforeRaw === []
               && $SyncStreamProp->getValue($H22) === 0
               && isSet($RawStreamsProp->getValue($H22)[$Req->stream]);

            return $Res(code: 200, body: 'hinted');
         };
         fwrite($Peer2, $headersFrame(11, 'GET', '/mat-hint', [], true));
         $Conn2->reading($Sock2);
         $wireHint = $drain($Peer2);
         [$framesHint, $exactHint] = $parseFrames($wireHint);
         $h103 = $Codec2->decode($framesHint[0]['payload'] ?? '', 16_384) ?? [];
         $h200 = $Codec2->decode($framesHint[1]['payload'] ?? '', 16_384) ?? [];
         $matResults['earlyHints'] = $hintMat
            && $exactHint
            && ($h103[0] ?? null) === [':status', '103']
            && ($h200[0] ?? null) === [':status', '200']
            && ($framesHint[2]['payload'] ?? '') === 'hinted';

         // 2f: SSE::open() + send() + close()
         $sseMat = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22, $RawStreamsProp, $SyncStreamProp, &$sseMat): Response {
            $beforeRaw = $RawStreamsProp->getValue($H22);
            $SSE = $Res->SSE;
            $SSE->open();
            $raw = $RawStreamsProp->getValue($H22);
            $sseMat = $beforeRaw === []
               && $SyncStreamProp->getValue($H22) === 0
               && isSet($raw[$Req->stream])
               && $raw[$Req->stream]->sustained === true;
            $SSE->send('hello-sse');
            $SSE->close();

            return $Res;
         };
         fwrite($Peer2, $headersFrame(13, 'GET', '/mat-sse', [], true));
         $Conn2->reading($Sock2);
         $wireSSE = $drain($Peer2);
         $matResults['sse'] = $sseMat
            && str_contains($wireSSE, 'data: hello-sse')
            && $H22->opened === 0
            && $SyncStreamProp->getValue($H22) === 0;

         // 2g: Setting $Stream->sustained = true keeps stream open without END_STREAM
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H22): Response {
            $Stream = $H22->Streams[$Req->stream] ?? null;
            if ($Stream !== null) {
               $Stream->sustained = true;
            }

            return $Res(code: 200, body: 'sustain-chunk');
         };
         fwrite($Peer2, $headersFrame(15, 'GET', '/mat-sustained', [], true));
         $Conn2->reading($Sock2);
         $wireSus = $drain($Peer2);
         [$framesSus, $exactSus] = $parseFrames($wireSus);
         $susDataEnded = (($framesSus[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0;
         $susStillOpen = isSet($RawStreamsProp->getValue($H22)[15]) && $H22->opened === 1;
         // Clean up sustained stream via peer RST_STREAM
         fwrite($Peer2, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 15, pack('N', Errors::Cancel->value)));
         $Conn2->reading($Sock2);
         $drain($Peer2);
         $matResults['sustained'] = $exactSus
            && $susDataEnded === false
            && $susStillOpen
            && $H22->opened === 0
            && TCP_Server_CLI::$pendingBytes === $baseLedger2;

         yield new Assertion(
            description: '2: Transparent lazy materialization works across $Streams[$id] (http + https 3-tuple), count(), foreach(), defer(), earlyHints(), SSE, and sustained streams with zero ledger leaks'
         )
            ->expect($matResults)
            ->to->be([
               'indexRead' => true,
               'httpsMaterialize' => true,
               'countRead' => true,
               'foreachRead' => true,
               'defer' => true,
               'earlyHints' => true,
               'sse' => true,
               'sustained' => true,
            ])
            ->assert();

         // ==================================================================
         // (3) Fast-Lane Fallbacks inside Encoder_HTTP2::frame()
         // ==================================================================
         $fallbackResults = [];

         // 3a: TCP backpressure ($Package->pendingBuffer !== '')
         [$Conn3a, , $Peer3a, $H23a] = $newH2('10.43.3.1');
         $f3a = $headersFrame(1, 'GET', '/fb-bp', [], true);
         $H23a->decode($Conn3a, $f3a, strlen($f3a));
         $Conn3a->pendingBuffer = 'already-queued';
         $len = null;
         $wireBp = Encoder_HTTP2::frame(new Response(code: 200, body: 'parked-bp'), 200, HTTP_Server_CLI::$Request, [], $Conn3a, $len);
         [$framesBp] = $parseFrames($wireBp);
         $rawBp = $RawStreamsProp->getValue($H23a);
         $bpParked = count($framesBp) === 1
            && ($framesBp[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && isSet($rawBp[1])
            && $rawBp[1]->backlog === 'parked-bp'
            && $SyncStreamProp->getValue($H23a) === 0;
         $Conn3a->pendingBuffer = '';
         $callPump($H23a, $Conn3a);
         $wireBpDrain = $drain($Peer3a);
         $fallbackResults['backpressure'] = $bpParked
            && str_contains($wireBpDrain, 'parked-bp')
            && $H23a->opened === 0;

         // 3b: Peer initial window exhaustion (100 B window, 500 B body -> partial + WINDOW_UPDATE)
         [$Conn3b, $Sock3b, $Peer3b, $H23b] = $newH2('10.43.3.2');
         $H23b->Remote->window = 100;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: str_repeat('p', 500));
         fwrite($Peer3b, $headersFrame(1, 'GET', '/fb-peer-win', [], true));
         $Conn3b->reading($Sock3b);
         $wirePw1 = $drain($Peer3b);
         [$framesPw1] = $parseFrames($wirePw1);
         $pwParked = ($framesPw1[1]['len'] ?? 0) === 100
            && isSet($RawStreamsProp->getValue($H23b)[1])
            && $SyncStreamProp->getValue($H23b) === 0;
         fwrite($Peer3b, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 400)));
         $Conn3b->reading($Sock3b);
         $wirePw2 = $drain($Peer3b);
         [$framesPw2] = $parseFrames($wirePw2);
         $fallbackResults['peerWindow'] = $pwParked
            && ($framesPw2[0]['len'] ?? 0) === 400
            && (($framesPw2[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && $H23b->opened === 0;

         // 3c: Connection window exhaustion (100 B conn window, 500 B body -> partial + conn WINDOW_UPDATE)
         [$Conn3c, $Sock3c, $Peer3c, $H23c] = $newH2('10.43.3.3');
         $H23c->window = 100;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: str_repeat('c', 500));
         fwrite($Peer3c, $headersFrame(1, 'GET', '/fb-conn-win', [], true));
         $Conn3c->reading($Sock3c);
         $wireCw1 = $drain($Peer3c);
         [$framesCw1] = $parseFrames($wireCw1);
         $cwParked = ($framesCw1[1]['len'] ?? 0) === 100
            && isSet($RawStreamsProp->getValue($H23c)[1])
            && $SyncStreamProp->getValue($H23c) === 0;
         fwrite($Peer3c, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 400)));
         $Conn3c->reading($Sock3c);
         $wireCw2 = $drain($Peer3c);
         [$framesCw2] = $parseFrames($wireCw2);
         $fallbackResults['connWindow'] = $cwParked
            && ($framesCw2[0]['len'] ?? 0) === 400
            && (($framesCw2[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && $H23c->opened === 0;

         // 3d: > DATA_BATCH (1 MiB + 100 B body with wide windows)
         [$Conn3d, , , $H23d] = $newH2('10.43.3.4');
         $H23d->window = 4 * 1024 * 1024;
         $H23d->Remote->window = 4 * 1024 * 1024;
         $f3d = $headersFrame(1, 'GET', '/fb-batch', [], true);
         $H23d->decode($Conn3d, $f3d, strlen($f3d));
         $bigSize = Decoder_HTTP2::DATA_BATCH + 100;
         $len = null;
         $wireBatch1 = Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('B', $bigSize)), 200, HTTP_Server_CLI::$Request, [], $Conn3d, $len);
         [$framesBatch1] = $parseFrames($wireBatch1);
         $batchData1 = 0;
         foreach ($framesBatch1 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $batchData1 += $fr['len'];
            }
         }
         $rawBatch = $RawStreamsProp->getValue($H23d);
         $batchMat = isSet($rawBatch[1]) && $SyncStreamProp->getValue($H23d) === 0 && $batchData1 < $bigSize;
         // Drain remainder directly from stream
         $batchData2 = 0;
         $batchDone = false;
         if (isSet($rawBatch[1])) {
            [$remWire, $batchDone] = $H23d->drain($rawBatch[1], 1);
            [$remFrames] = $parseFrames($remWire);
            foreach ($remFrames as $fr) {
               if ($fr['type'] === HTTP2::FRAME_DATA) {
                  $batchData2 += $fr['len'];
               }
            }
            $rawBatch[1]->close();
            $H23d->Streams = [];
            $H23d->opened = 0;
         }
         $fallbackResults['overDataBatch'] = $batchMat && $batchDone && ($batchData1 + $batchData2 === $bigSize);

         // 3e: upload() file chunks ($files !== [])
         [$Conn3e, , , $H23e] = $newH2('10.43.3.5');
         $tmpFile = tempnam(sys_get_temp_dir(), 'bootgly-4c-upload-');
         if ($tmpFile === false) {
            throw new RuntimeException('Could not create temp file for Phase 4C upload fallback test.');
         }
         $TempFiles[] = $tmpFile;
         $fileContent = 'FILE-CONTENT-PHASE-4C-STREAM';
         file_put_contents($tmpFile, $fileContent);
         $st = stat($tmpFile);
         $filesPayload = [[
            'file' => $tmpFile,
            'identity' => [
               'device' => $st['dev'],
               'inode' => $st['ino'],
               'mode' => $st['mode'],
               'size' => $st['size'],
               'modified' => $st['mtime'],
               'changed' => $st['ctime'],
            ],
            'parts' => [['offset' => 0, 'length' => strlen($fileContent)]],
            'pads' => [],
         ]];
         $f3e = $headersFrame(1, 'GET', '/fb-upload', [], true);
         $H23e->decode($Conn3e, $f3e, strlen($f3e));
         $beforeUploadRawEmpty = $RawStreamsProp->getValue($H23e) === [] && (int) $SyncStreamProp->getValue($H23e) !== 0;
         $len = null;
         $wireUpload = Encoder_HTTP2::frame(new Response(code: 200, body: ''), 200, HTTP_Server_CLI::$Request, $filesPayload, $Conn3e, $len);
         [$framesUp, $exactUp] = $parseFrames($wireUpload);

         // R2-TP-4 (a): HEAD with $files !== [] -> 1 FRAME_HEADERS(END_STREAM), content-length === strlen($fileContent), 0 DATA
         $f3eHead = $headersFrame(3, 'HEAD', '/fb-upload-head', [], true);
         $H23e->decode($Conn3e, $f3eHead, strlen($f3eHead));
         $beforeHeadUploadRawEmpty = $RawStreamsProp->getValue($H23e) === [] && (int) $SyncStreamProp->getValue($H23e) !== 0;
         $len = null;
         $wireUploadHead = Encoder_HTTP2::frame(new Response(code: 200, body: ''), 200, HTTP_Server_CLI::$Request, $filesPayload, $Conn3e, $len);
         [$framesUpHead, $exactUpHead] = $parseFrames($wireUploadHead);
         $upHeadFields = (new HPACK(4096))->decode($framesUpHead[0]['payload'] ?? '', 16_384) ?? [];
         $upHeadCL = '';
         foreach ($upHeadFields as [$n, $v]) {
            if ($n === 'content-length') {
               $upHeadCL = $v;
            }
         }
         $uploadHeadOk = $beforeHeadUploadRawEmpty
            && $exactUpHead
            && count($framesUpHead) === 1
            && ($framesUpHead[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && (($framesUpHead[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && $upHeadCL === (string) strlen($fileContent)
            && $SyncStreamProp->getValue($H23e) === 0
            && $H23e->opened === 0;

         // R2-TP-4 (b): 0-length part $files + raw body takes direct $fitsBatch fast lane ($Stream->drained === 0)
         $zeroPartFiles = [[
            'file' => $tmpFile,
            'identity' => $filesPayload[0]['identity'],
            'parts' => [['offset' => 0, 'length' => 0]],
            'pads' => [],
         ]];
         $f3eZero = $headersFrame(5, 'GET', '/fb-upload-zero-part', [], true);
         $H23e->decode($Conn3e, $f3eZero, strlen($f3eZero));
         $StreamZero = $H23e->Streams[5] ?? null;
         $len = null;
         $wireUploadZero = Encoder_HTTP2::frame(new Response(code: 200, body: 'raw-zero-part'), 200, HTTP_Server_CLI::$Request, $zeroPartFiles, $Conn3e, $len);
         [$framesUpZero, $exactUpZero] = $parseFrames($wireUploadZero);
         $uploadZeroPartOk = $StreamZero instanceof Stream
            && $StreamZero->drained === 0
            && $exactUpZero
            && count($framesUpZero) === 2
            && ($framesUpZero[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($framesUpZero[1]['type'] ?? -1) === HTTP2::FRAME_DATA
            && ($framesUpZero[1]['payload'] ?? '') === 'raw-zero-part'
            && (($framesUpZero[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && $H23e->opened === 0;

         $fallbackResults['uploadFiles'] = $beforeUploadRawEmpty
            && $exactUp
            && ($framesUp[1]['payload'] ?? '') === $fileContent
            && (($framesUp[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && $SyncStreamProp->getValue($H23e) === 0
            && $H23e->opened === 0
            && $uploadHeadOk
            && $uploadZeroPartOk;

         yield new Assertion(
            description: '3: Encoder_HTTP2::frame() fast-lane fallbacks (backpressure, peer window, connection window, > DATA_BATCH, upload files) transparently materialize and preserve exact semantics'
         )
            ->expect($fallbackResults)
            ->to->be([
               'backpressure' => true,
               'peerWindow' => true,
               'connWindow' => true,
               'overDataBatch' => true,
               'uploadFiles' => true,
            ])
            ->assert();

         // ==================================================================
         // (4) Fail-Closed Budget Enforcement (resolve, frame, mid-handler materialize, R1-TP-1/2/3/7)
         // ==================================================================
         $budgetResults = [];
         $savedConnCap = TCP_Server_CLI::$maxPendingBytes;
         $savedWorkerCap = TCP_Server_CLI::$maxWorkerPendingBytes;

         // 4a: resolve() head rejection under lowered $maxPendingBytes
         [$Conn4a, , $Peer4a, $H24a] = $newH2('10.43.4.1');
         // Warm HPACK reservation first
         $H24a->decode($Conn4a, $headersFrame(1, 'GET', '/w4a', [], true), strlen($headersFrame(1, 'GET', '/w4a', [], true)));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn4a, $len);
         $drain($Peer4a);
         $ledger4a = TCP_Server_CLI::$pendingBytes;
         TCP_Server_CLI::$maxPendingBytes = $H24a->HPACKBuffers->retained + 100;
         $st4a = $H24a->decode($Conn4a, $headersFrame(3, 'GET', '/head-conn-fail', [], true), strlen($headersFrame(3, 'GET', '/head-conn-fail', [], true)));
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $wire4a = $drain($Peer4a);
         $budgetResults['resolveConnCap'] = $st4a === States::Rejected
            && $Conn4a->rejected === true
            && str_contains($wire4a, pack('N', Errors::EnhanceYourCalm->value))
            && $SyncStreamProp->getValue($H24a) === 0
            && $H24a->opened === 0
            && TCP_Server_CLI::$pendingBytes <= $ledger4a;

         // 4a2 (R1-TP-1): Sibling-open resolve() connection-cap refusal (opened > 0)
         [$Conn4a2, , $Peer4a2, $H24a2] = $newH2('10.43.4.11');
         $f4a2Post = $headersFrame(1, 'POST', '/sib-open-post', [], false);
         $H24a2->decode($Conn4a2, $f4a2Post, strlen($f4a2Post));
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H24a2) + 100;
         $f4a2Get = $headersFrame(3, 'GET', '/sib-open-get-fail', [], true);
         $st4a2 = $H24a2->decode($Conn4a2, $f4a2Get, strlen($f4a2Get));
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $wire4a2 = $drain($Peer4a2);
         $budgetResults['resolveSiblingConnCap'] = $st4a2 === States::Rejected
            && $Conn4a2->rejected === true
            && str_contains($wire4a2, pack('N', Errors::EnhanceYourCalm->value))
            && $SyncStreamProp->getValue($H24a2) === 0
            && $H24a2->opened === 0
            && $RawStreamsProp->getValue($H24a2) === [];

         // 4b: resolve() head rejection under lowered $maxWorkerPendingBytes
         [$Conn4b, , $Peer4b, $H24b] = $newH2('10.43.4.2');
         $H24b->decode($Conn4b, $headersFrame(1, 'GET', '/w4b', [], true), strlen($headersFrame(1, 'GET', '/w4b', [], true)));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn4b, $len);
         $drain($Peer4b);
         TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + 100;
         $st4b = $H24b->decode($Conn4b, $headersFrame(3, 'GET', '/head-worker-fail', [], true), strlen($headersFrame(3, 'GET', '/head-worker-fail', [], true)));
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         $wire4b = $drain($Peer4b);
         $budgetResults['resolveWorkerCap'] = $st4b === States::Rejected
            && $Conn4b->rejected === true
            && str_contains($wire4b, pack('N', Errors::EnhanceYourCalm->value))
            && $SyncStreamProp->getValue($H24b) === 0
            && $H24b->opened === 0;

         // 4c: frame() body rejection under lowered $maxPendingBytes (WITHOUT touching $Streams!)
         [$Conn4c, , $Peer4c, $H24c] = $newH2('10.43.4.3');
         $H24c->decode($Conn4c, $headersFrame(1, 'GET', '/body-conn-fail', [], true), strlen($headersFrame(1, 'GET', '/body-conn-fail', [], true)));
         $syncHead4c = (int) $SyncStreamProp->getValue($H24c) & 0xFFFF_FFFF;
         $win4cBefore = $H24c->window;
         $ledger4cBefore = TCP_Server_CLI::$pendingBytes;
         $body4c = str_repeat('R', 8_192);
         // 1 octet short of HPACK + syncHead + weigh(8192)
         TCP_Server_CLI::$maxPendingBytes = $H24c->HPACKBuffers->retained + $syncHead4c + Buffers::weigh(strlen($body4c)) - 1;
         $len = null;
         $wire4c = Encoder_HTTP2::frame(new Response(code: 200, body: $body4c), 200, HTTP_Server_CLI::$Request, [], $Conn4c, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         [$frames4c, $exact4c] = $parseFrames($wire4c);
         $rstCode4c = strlen($frames4c[1]['payload'] ?? '') === 4 ? (unpack('N', $frames4c[1]['payload'])[1] ?? 0) : 0;
         $budgetResults['frameConnCap'] = $exact4c
            && count($frames4c) === 2
            && ($frames4c[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && (($frames4c[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) === 0
            && ($frames4c[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $rstCode4c === Errors::EnhanceYourCalm->value
            && $RawStreamsProp->getValue($H24c) === []
            && $SyncStreamProp->getValue($H24c) === 0
            && $SyncMetaProp->getValue($H24c) === null
            && $H24c->opened === 0
            && $H24c->window === $win4cBefore
            && (int) $BudgetRefusalsProp->getValue($H24c) === 1
            && (int) $UncompletedAbortsProp->getValue($H24c) === 1
            && $ReclaimableProp->getValue($H24c) === true
            && $ReclaimIdleProp->getValue($H24c) === false
            && $Conn4c->rejected === false
            && TCP_Server_CLI::$pendingBytes === $ledger4cBefore;

         // 4c2 (R1-TP-2): uncompletedAborts cap overflow inside park(false, 0, true) triggers GOAWAY(ENHANCE_YOUR_CALM)
         [$Conn4c2, , $Peer4c2, $H24c2] = $newH2('10.43.4.12');
         $f4c2 = $headersFrame(1, 'GET', '/abort-cap-fail', [], true);
         $H24c2->decode($Conn4c2, $f4c2, strlen($f4c2));
         $UncompletedAbortsProp->setValue($H24c2, min(8, Decoder_HTTP2::$resets));
         $syncHead4c2 = (int) $SyncStreamProp->getValue($H24c2) & 0xFFFF_FFFF;
         $body4c2 = str_repeat('A', 8_192);
         TCP_Server_CLI::$maxPendingBytes = $H24c2->HPACKBuffers->retained + $syncHead4c2 + Buffers::weigh(strlen($body4c2)) - 1;
         $len = null;
         $wire4c2 = Encoder_HTTP2::frame(new Response(code: 200, body: $body4c2), 200, HTTP_Server_CLI::$Request, [], $Conn4c2, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $peerWire4c2 = $drain($Peer4c2);
         $budgetResults['frameAbortCapGoaway'] = $wire4c2 === ''
            && $len === 0
            && $Conn4c2->rejected === true
            && str_contains($peerWire4c2, pack('N', Errors::EnhanceYourCalm->value));

         // 4c3 (R1-TP-2): Sync-lane curb() === false triggers GOAWAY(ENHANCE_YOUR_CALM) and frame() returns ''
         [$Conn4c3, , $Peer4c3, $H24c3] = $newH2('10.43.4.13');
         $f4c3 = $headersFrame(1, 'GET', '/curb-cap-fail', [], true);
         $H24c3->decode($Conn4c3, $f4c3, strlen($f4c3));
         $BudgetWindowProp->setValue($H24c3, time());
         $BudgetRefusalsProp->setValue($H24c3, max(256, Decoder_HTTP2::$streams * 2));
         $syncHead4c3 = (int) $SyncStreamProp->getValue($H24c3) & 0xFFFF_FFFF;
         $body4c3 = str_repeat('C', 8_192);
         TCP_Server_CLI::$maxPendingBytes = $H24c3->HPACKBuffers->retained + $syncHead4c3 + Buffers::weigh(strlen($body4c3)) - 1;
         $len = null;
         $wire4c3 = Encoder_HTTP2::frame(new Response(code: 200, body: $body4c3), 200, HTTP_Server_CLI::$Request, [], $Conn4c3, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $peerWire4c3 = $drain($Peer4c3);
         $budgetResults['frameCurbOverflow'] = $wire4c3 === ''
            && $len === 0
            && $Conn4c3->rejected === true
            && str_contains($peerWire4c3, pack('N', Errors::EnhanceYourCalm->value));

         // 4c4 (R1-TP-1): Sibling-open $SyncAdmit exact-boundary pair (opened === 2: -1 refused, exact succeeds, both unmaterialized)
         [$Conn4c4, , , $H24c4] = $newH2('10.43.4.14');
         $f4c4Post = $headersFrame(1, 'POST', '/sib-admit-post', [], false);
         $H24c4->decode($Conn4c4, $f4c4Post, strlen($f4c4Post));
         $f4c4Get1 = $headersFrame(3, 'GET', '/sib-admit-refuse', [], true);
         $H24c4->decode($Conn4c4, $f4c4Get1, strlen($f4c4Get1));
         $body4c4 = str_repeat('S', 8_192);
         $openedAtRefuse = $H24c4->opened;
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H24c4) + Buffers::weigh(8_192) - 1;
         $len = null;
         $wire4c4Ref = Encoder_HTTP2::frame(new Response(code: 200, body: $body4c4), 200, HTTP_Server_CLI::$Request, [], $Conn4c4, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         [$frames4c4Ref, $exact4c4Ref] = $parseFrames($wire4c4Ref);
         $rstCode4c4 = strlen($frames4c4Ref[1]['payload'] ?? '') === 4 ? (unpack('N', $frames4c4Ref[1]['payload'])[1] ?? 0) : 0;
         $sibRefusedOk = $openedAtRefuse === 2
            && $exact4c4Ref
            && count($frames4c4Ref) === 2
            && ($frames4c4Ref[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($frames4c4Ref[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $rstCode4c4 === Errors::EnhanceYourCalm->value
            && array_keys($RawStreamsProp->getValue($H24c4)) === [1]
            && $SyncStreamProp->getValue($H24c4) === 0
            && $H24c4->opened === 1;

         $f4c4Get2 = $headersFrame(5, 'GET', '/sib-admit-pass', [], true);
         $H24c4->decode($Conn4c4, $f4c4Get2, strlen($f4c4Get2));
         $openedAtPass = $H24c4->opened;
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H24c4) + Buffers::weigh(8_192);
         $len = null;
         $wire4c4Pass = Encoder_HTTP2::frame(new Response(code: 200, body: $body4c4), 200, HTTP_Server_CLI::$Request, [], $Conn4c4, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         [$frames4c4Pass, $exact4c4Pass] = $parseFrames($wire4c4Pass);
         $sibPassHead = (new HPACK(4096))->decode($frames4c4Pass[0]['payload'] ?? '', 16_384) ?? [];
         $sibPassedOk = $openedAtPass === 2
            && $exact4c4Pass
            && count($frames4c4Pass) === 2
            && ($sibPassHead[0] ?? null) === [':status', '200']
            && ($frames4c4Pass[1]['type'] ?? -1) === HTTP2::FRAME_DATA
            && ($frames4c4Pass[1]['payload'] ?? '') === $body4c4
            && (($frames4c4Pass[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && array_keys($RawStreamsProp->getValue($H24c4)) === [1]
            && $SyncStreamProp->getValue($H24c4) === 0
            && $H24c4->opened === 1;
         $H24c4->disconnect();
         $budgetResults['siblingSyncAdmitBoundary'] = $sibRefusedOk && $sibPassedOk;

         // 4d: frame() body rejection under lowered $maxWorkerPendingBytes (WITHOUT touching $Streams!)
         $H24c->decode($Conn4c, $headersFrame(3, 'GET', '/body-worker-fail', [], true), strlen($headersFrame(3, 'GET', '/body-worker-fail', [], true)));
         $syncHead4d = (int) $SyncStreamProp->getValue($H24c) & 0xFFFF_FFFF;
         $win4dBefore = $H24c->window;
         $body4d = str_repeat('W', 8_192);
         TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + $syncHead4d + Buffers::weigh(strlen($body4d)) - 1;
         $len = null;
         $wire4d = Encoder_HTTP2::frame(new Response(code: 200, body: $body4d), 200, HTTP_Server_CLI::$Request, [], $Conn4c, $len);
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         [$frames4d, $exact4d] = $parseFrames($wire4d);
         $rstCode4d = strlen($frames4d[1]['payload'] ?? '') === 4 ? (unpack('N', $frames4d[1]['payload'])[1] ?? 0) : 0;
         // Connection stays alive and serves the next request cleanly
         $H24c->decode($Conn4c, $headersFrame(5, 'GET', '/after-refusal', [], true), strlen($headersFrame(5, 'GET', '/after-refusal', [], true)));
         $len = null;
         $wire4dNext = Encoder_HTTP2::frame(new Response(code: 200, body: 'alive'), 200, HTTP_Server_CLI::$Request, [], $Conn4c, $len);
         $budgetResults['frameWorkerCap'] = $exact4d
            && count($frames4d) === 2
            && ($frames4d[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($frames4d[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $rstCode4d === Errors::EnhanceYourCalm->value
            && $RawStreamsProp->getValue($H24c) === []
            && $SyncStreamProp->getValue($H24c) === 0
            && $H24c->opened === 0
            && $H24c->window === $win4dBefore - 5
            && (int) $BudgetRefusalsProp->getValue($H24c) === 2
            && str_contains($wire4dNext, 'alive');

         // 4e: Mid-handler worker budget exhaustion BEFORE touching $H2->Streams -> materialize() fails closed
         [$Conn4e, , $Peer4e, $H24e] = $newH2('10.43.4.5');
         $H24e->decode($Conn4e, $headersFrame(1, 'GET', '/mid-handler-oom', [], true), strlen($headersFrame(1, 'GET', '/mid-handler-oom', [], true)));
         $beforeOomRaw = $RawStreamsProp->getValue($H24e);
         TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + 1;
         $matStream4e = $H24e->Streams[1] ?? null;
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         $wire4e = $drain($Peer4e);
         $len = null;
         $postOomFrame = Encoder_HTTP2::frame(new Response(code: 200, body: 'nope'), 200, HTTP_Server_CLI::$Request, [], $Conn4e, $len);
         $budgetResults['midHandlerMaterializeFailClosed'] = $beforeOomRaw === []
            && $matStream4e === null
            && $Conn4e->rejected === true
            && str_contains($wire4e, pack('N', Errors::EnhanceYourCalm->value))
            && $RawStreamsProp->getValue($H24e) === []
            && $SyncStreamProp->getValue($H24e) === 0
            && $SyncMetaProp->getValue($H24e) === null
            && $H24e->opened === 0
            && $postOomFrame === ''
            && $len === 0;

         // 4e2 (R1-TP-7): Single-head exact-boundary materialize() without double-counting $syncHead
         [$Conn4e2, , , $H24e2] = $newH2('10.43.4.15');
         $f4e2 = $headersFrame(1, 'GET', '/mat-exact-head', [], true);
         $H24e2->decode($Conn4e2, $f4e2, strlen($f4e2));
         $syncHead4e2 = (int) $SyncStreamProp->getValue($H24e2) & 0xFFFF_FFFF;
         TCP_Server_CLI::$maxPendingBytes = $H24e2->HPACKBuffers->retained + $H24e2->Buffers->retained + $syncHead4e2;
         $Mat4e2 = $H24e2->Streams[1] ?? null;
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $budgetResults['materializeExactBoundary'] = $Mat4e2 instanceof Stream
            && $Mat4e2->id === 1
            && $Mat4e2->Buffers->retained === $syncHead4e2
            && $SyncStreamProp->getValue($H24e2) === 0
            && $Conn4e2->rejected === false
            && $H24e2->opened === 1;
         $H24e2->disconnect();

         // 4f (R1-TP-3): Fallback materialize() failure preserves [FRAME_PING(ACK), FRAME_GOAWAY(ENHANCE_YOUR_CALM)] wire order
         [$Conn4f, , $Peer4f, $H24f] = $newH2('10.43.4.16');
         $f4f = $headersFrame(1, 'GET', '/fallback-outbox-order', [], true);
         $H24f->decode($Conn4f, $f4f, strlen($f4f));
         $H24f->outbox .= Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '12345678');
         $H24f->Remote->window = 10;
         TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + 1;
         $len = null;
         $wire4fRet = Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('x', 100)), 200, HTTP_Server_CLI::$Request, [], $Conn4f, $len);
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         $peerWire4f = $drain($Peer4f);
         [$frames4f, $exact4f] = $parseFrames($peerWire4f);
         $goawayCode4f = strlen($frames4f[1]['payload'] ?? '') >= 8
            ? (unpack('Nlast/Nerr', $frames4f[1]['payload'])['err'] ?? 0)
            : 0;
         $budgetResults['fallbackOutboxOrder'] = $exact4f
            && $Conn4f->rejected === true
            && count($frames4f) === 2
            && ($frames4f[0]['type'] ?? -1) === HTTP2::FRAME_PING
            && (($frames4f[0]['flags'] ?? 0) & HTTP2::FLAG_ACK) !== 0
            && ($frames4f[0]['payload'] ?? '') === '12345678'
            && ($frames4f[1]['type'] ?? -1) === HTTP2::FRAME_GOAWAY
            && $goawayCode4f === Errors::EnhanceYourCalm->value
            && $H24f->outbox === ''
            && $wire4fRet === ''
            && $len === 0;

         yield new Assertion(
            description: '4: Fail-closed budget checks hold in resolve() (solo + sibling conn + worker), frame() (conn + worker + abortCap + curb + sibling exact boundary), exact materialize(), and fallback PING+GOAWAY ordering'
         )
            ->expect($budgetResults)
            ->to->be([
               'resolveConnCap' => true,
               'resolveSiblingConnCap' => true,
               'resolveWorkerCap' => true,
               'frameConnCap' => true,
               'frameAbortCapGoaway' => true,
               'frameCurbOverflow' => true,
               'siblingSyncAdmitBoundary' => true,
               'frameWorkerCap' => true,
               'midHandlerMaterializeFailClosed' => true,
               'materializeExactBoundary' => true,
               'fallbackOutboxOrder' => true,
            ])
            ->assert();

         // ==================================================================
         // (5) Sibling Streams Coexistence (Incomplete POST + Sync GET) & weigh() Paths A/B/C
         // ==================================================================
         // 5-PathA (R1-TP-1): weigh() Path A (solo sync GET, RawStreams === [])
         [$Conn5a, , , $H25a] = $newH2('10.43.5.10');
         $f5a = $headersFrame(1, 'GET', '/weigh-path-a', [], true);
         $H25a->decode($Conn5a, $f5a, strlen($f5a));
         $syncHead5a = (int) $SyncStreamProp->getValue($H25a) & 0xFFFF_FFFF;
         $weighPathAOk = $RawStreamsProp->getValue($H25a) === []
            && $callWeigh($H25a) === ($H25a->Buffers->retained + $H25a->HPACKBuffers->retained + $syncHead5a);
         $H25a->disconnect();

         [$Conn5, , , $H25] = $newH2('10.43.5.1');
         $H25->decode($Conn5, $headersFrame(1, 'POST', '/sib-post', [], false), strlen($headersFrame(1, 'POST', '/sib-post', [], false)));
         $postHead = $RawStreamsProp->getValue($H25)[1]->Buffers->retained;
         $postBaseWeigh = $callWeigh($H25);
         $cacheBeforeGet = (int) $WeighCacheProp->getValue($H25);

         $H25->decode($Conn5, $headersFrame(3, 'GET', '/sib-get', [], true), strlen($headersFrame(3, 'GET', '/sib-get', [], true)));
         $openedDuring = $H25->opened;
         $syncVal5 = (int) $SyncStreamProp->getValue($H25);
         $syncHead5 = $syncVal5 & 0xFFFF_FFFF;
         // 5-PathB (R1-TP-1): cached sibling POST + sync GET
         $sibWeigh = $callWeigh($H25);
         $cacheAfterSib = (int) $WeighCacheProp->getValue($H25);
         // 5-PathC (R1-TP-1): $weighCache = -1 miss with sibling POST + sync GET
         $WeighCacheProp->setValue($H25, -1);
         $sibWeighMiss = $callWeigh($H25);
         $cacheAfterMiss = (int) $WeighCacheProp->getValue($H25);

         $sibHold = $callHold($H25);
         $callWatch($H25);
         $sibExpire = $callExpire($H25);
         $rawKeysDuringSib = array_keys($RawStreamsProp->getValue($H25));
         $syncStillActive = (int) $SyncStreamProp->getValue($H25) === $syncVal5;

         // Complete sync GET stream 3 via frame() while POST stream 1 remains open
         $len = null;
         $sibGetWire = Encoder_HTTP2::frame(new Response(code: 200, body: 'sib-ok'), 200, HTTP_Server_CLI::$Request, [], $Conn5, $len);
         $afterGetRawKeys = array_keys($RawStreamsProp->getValue($H25));
         $afterGetOpened = $H25->opened;
         $afterGetWeigh = $callWeigh($H25);

         // Now finish POST stream 1
         $H25->decode($Conn5, $dataFrame(1, 'post-body', true), strlen($dataFrame(1, 'post-body', true)));
         $len = null;
         $sibPostWire = Encoder_HTTP2::frame(new Response(code: 200, body: 'post-ok'), 200, HTTP_Server_CLI::$Request, [], $Conn5, $len);

         yield new Assertion(
            description: '5: Sibling incomplete POST + sync GET keep exact weigh() (Paths A/B/C), $weighCache, opened (2 -> 1 -> 0), hold(), watch(), and expire() without materializing the sync GET'
         )
            ->expect([
               'syncId' => $syncVal5 >> 32,
               'openedDuring' => $openedDuring === 2 && $afterGetOpened === 1 && $H25->opened === 0,
               'rawKeysDuring' => $rawKeysDuringSib,
               'syncNotMaterialized' => $syncStillActive,
               'weighPathA' => $weighPathAOk,
               'weighPathBExact' => $sibWeigh === $postBaseWeigh + $syncHead5,
               'weighPathCExact' => $sibWeighMiss === $postBaseWeigh + $syncHead5
                  && $cacheAfterMiss >= 0
                  && ($cacheAfterMiss & 0xFFFF_FFFF) === $postHead,
               'cachePreserved' => $cacheBeforeGet >= 0
                  && $cacheAfterSib === $cacheBeforeGet
                  && ($cacheAfterSib & 0xFFFF_FFFF) === $postHead,
               'holdTrue' => $sibHold,
               'expireFalse' => $sibExpire === false,
               'afterGetKeys' => $afterGetRawKeys,
               'afterGetWeigh' => $afterGetWeigh === $postBaseWeigh,
               'wiresOk' => str_contains($sibGetWire, 'sib-ok') && str_contains($sibPostWire, 'post-ok'),
            ])
            ->to->be([
               'syncId' => 3,
               'openedDuring' => true,
               'rawKeysDuring' => [1],
               'syncNotMaterialized' => true,
               'weighPathA' => true,
               'weighPathBExact' => true,
               'weighPathCExact' => true,
               'cachePreserved' => true,
               'holdTrue' => true,
               'expireFalse' => true,
               'afterGetKeys' => [1],
               'afterGetWeigh' => true,
               'wiresOk' => true,
            ])
            ->assert();

         // ==================================================================
         // (6) Control, Lifecycle, Security, Subclass & FLAG_DRAIN_FAILED Edge Cases
         // ==================================================================
         $edgeResults = [];

         // 6a (R1-TP-5): Throwing Received listener -> Encoder_::encode() -> deny() on unmaterialized sync GET
         [$Conn6a, $Sock6a, $Peer6a, $H26a] = $newH2('10.43.6.1');
         $ThrowEmitter = new Emitter;
         $ThrowEmitter->listen(RequestEvents::Received, static function (): void {
            throw new RuntimeException('received-refused');
         });
         Emitter::$Instance = $ThrowEmitter;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'unreachable');
         fwrite($Peer6a, $headersFrame(1, 'GET', '/deny-sync', [], true));
         $Conn6a->reading($Sock6a);
         $wireDeny = $drain($Peer6a);
         Emitter::$Instance = $OldEmitter;
         [$framesDeny, $exactDeny] = $parseFrames($wireDeny);
         $denyFields = (new HPACK(4096))->decode($framesDeny[0]['payload'] ?? '', 16_384) ?? [];
         $edgeResults['denyThrowingReceived'] = $exactDeny
            && count($framesDeny) === 1
            && ($framesDeny[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && (($framesDeny[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && ($denyFields[0] ?? null) === [':status', '500']
            && $RawStreamsProp->getValue($H26a) === []
            && $SyncStreamProp->getValue($H26a) === 0
            && $SyncMetaProp->getValue($H26a) === null
            && $H26a->opened === 0
            && $ControlWroteProp->getValue($H26a) === true
            && (int) $UncompletedAbortsProp->getValue($H26a) === 1
            && $ReclaimableProp->getValue($H26a) === true
            && $Conn6a->rejected === false;

         // 6b: reset() on unmaterialized sync GET
         $H26a->decode($Conn6a, $headersFrame(3, 'GET', '/reset-sync', [], true), strlen($headersFrame(3, 'GET', '/reset-sync', [], true)));
         $callReset($H26a, 3, Errors::Cancel);
         [$framesRst] = $parseFrames($H26a->outbox);
         $H26a->outbox = '';
         $edgeResults['resetSync'] = count($framesRst) === 1
            && ($framesRst[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $RawStreamsProp->getValue($H26a) === []
            && $SyncStreamProp->getValue($H26a) === 0
            && $SyncMetaProp->getValue($H26a) === null
            && $H26a->opened === 0;

         // 6c (R1-TP-5): Peer FRAME_RST_STREAM on unmaterialized sync GET (+ abortedAt, uncompletedAborts, rapid-reset overflow)
         $churnBefore = (int) $ChurnProp->getValue($H26a);
         $uncompletedBefore6c = (int) $UncompletedAbortsProp->getValue($H26a);
         $AbortedAtProp->setValue($H26a, 0);
         $H26a->decode($Conn6a, $headersFrame(5, 'GET', '/peer-rst-sync', [], true), strlen($headersFrame(5, 'GET', '/peer-rst-sync', [], true)));
         $rstPeer = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value));
         $H26a->decode($Conn6a, $rstPeer, strlen($rstPeer));
         $peerRstSingleOk = $RawStreamsProp->getValue($H26a) === []
            && $SyncStreamProp->getValue($H26a) === 0
            && $SyncMetaProp->getValue($H26a) === null
            && $H26a->opened === 0
            && (int) $ChurnProp->getValue($H26a) === $churnBefore + 1
            && (int) $AbortedAtProp->getValue($H26a) > 0
            && (int) $UncompletedAbortsProp->getValue($H26a) === $uncompletedBefore6c + 1;

         // 6c2: Rapid-reset cap overflow on sync stream -> States::Rejected + GOAWAY(ENHANCE_YOUR_CALM)
         [$Conn6c2, , $Peer6c2, $H26c2] = $newH2('10.43.6.13');
         $f6c2 = $headersFrame(1, 'GET', '/peer-rst-overflow', [], true);
         $H26c2->decode($Conn6c2, $f6c2, strlen($f6c2));
         $SinceProp->setValue($H26c2, time());
         $ChurnProp->setValue($H26c2, Decoder_HTTP2::$resets);
         $rstOverflow = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
         $stRstOverflow = $H26c2->decode($Conn6c2, $rstOverflow, strlen($rstOverflow));
         $wireRstOverflow = $drain($Peer6c2);
         $edgeResults['peerRstSync'] = $peerRstSingleOk
            && $stRstOverflow === States::Rejected
            && $Conn6c2->rejected === true
            && str_contains($wireRstOverflow, pack('N', Errors::EnhanceYourCalm->value))
            && $SyncStreamProp->getValue($H26c2) === 0
            && $H26c2->opened === 0;

         // 6d: disconnect() while sync stream active (never materializes!)
         [$Conn6d, , , $H26d] = $newH2('10.43.6.4');
         $H26d->decode($Conn6d, $headersFrame(1, 'GET', '/disc-sync', [], true), strlen($headersFrame(1, 'GET', '/disc-sync', [], true)));
         $H26d->disconnect();
         $edgeResults['disconnectSync'] = $RawStreamsProp->getValue($H26d) === []
            && $SyncStreamProp->getValue($H26d) === 0
            && $SyncMetaProp->getValue($H26d) === null
            && $H26d->opened === 0;

         // 6e: fail() while sync stream active (never materializes!)
         [$Conn6e, , , $H26e] = $newH2('10.43.6.5');
         $H26e->decode($Conn6e, $headersFrame(1, 'GET', '/fail-sync', [], true), strlen($headersFrame(1, 'GET', '/fail-sync', [], true)));
         $callFail($H26e, $Conn6e, Errors::Internal, 'sync-fail');
         $edgeResults['failSync'] = $RawStreamsProp->getValue($H26e) === []
            && $SyncStreamProp->getValue($H26e) === 0
            && $SyncMetaProp->getValue($H26e) === null
            && $H26e->opened === 0
            && $Conn6e->rejected === true;

         // 6f: Consecutive decode() calls without frame() -> defensive materialize of stream 1
         [$Conn6f, , , $H26f] = $newH2('10.43.6.6');
         $H26f->decode($Conn6f, $headersFrame(1, 'GET', '/consec-1', [], true), strlen($headersFrame(1, 'GET', '/consec-1', [], true)));
         $H26f->decode($Conn6f, $headersFrame(3, 'GET', '/consec-3', [], true), strlen($headersFrame(3, 'GET', '/consec-3', [], true)));
         $rawKeys6f = array_keys($RawStreamsProp->getValue($H26f));
         $edgeResults['consecutiveDecode'] = $rawKeys6f === [1]
            && ((int) $SyncStreamProp->getValue($H26f) >> 32) === 3
            && $H26f->opened === 2;
         $H26f->disconnect();

         // 6g: Content-Length: 5 on END_STREAM takes slow path & fails CL mismatch; Content-Length: 0 takes sync path
         [$Conn6g, , , $H26g] = $newH2('10.43.6.7');
         $fCL5 = $headersFrame(1, 'POST', '/cl-mismatch', [['content-length', '5']], true);
         $stCL5 = $H26g->decode($Conn6g, $fCL5, strlen($fCL5));
         $cl5Aborts = (int) $IncompleteAbortsProp->getValue($H26g);
         $fCL0 = $headersFrame(3, 'POST', '/cl-zero', [['content-length', '0']], true);
         $stCL0 = $H26g->decode($Conn6g, $fCL0, strlen($fCL0));
         $cl0Sync = $RawStreamsProp->getValue($H26g) === [] && ((int) $SyncStreamProp->getValue($H26g) >> 32) === 3;
         $cl0MatLen = ($H26g->Streams[3] ?? null)?->length;
         $edgeResults['contentLength'] = $stCL5 === States::Incomplete
            && $cl5Aborts >= 2
            && $stCL0 === States::Complete
            && $cl0Sync
            && $cl0MatLen === 0;
         $H26g->disconnect();

         // 6h: x-bootgly-test header in Environments::Test without mutating 3-tuple $syncMeta[2]
         [$Conn6h, , , $H26h] = $newH2('10.43.6.8');
         SAPI::$Environment = Environments::Test;
         SAPI::$testIndexHeader = null;
         $fTestHdr = $headersFrame(1, 'GET', '/test-hdr', [['x-bootgly-test', '42']], true);
         $H26h->decode($Conn6h, $fTestHdr, strlen($fTestHdr));
         $metaBeforeMat = $SyncMetaProp->getValue($H26h);
         $reqHasTestHdr = isSet(HTTP_Server_CLI::$Request->headers['x-bootgly-test']);
         $idxCaptured = SAPI::$testIndexHeader;
         $matStream6h = $H26h->Streams[1] ?? null;
         SAPI::$Environment = Environments::Production;
         SAPI::$testIndexHeader = null;
         $edgeResults['testHeader'] = $idxCaptured === 42
            && $reqHasTestHdr === false
            && is_array($metaBeforeMat)
            && count($metaBeforeMat) === 3
            && ($metaBeforeMat[2]['x-bootgly-test'] ?? null) === '42'
            && ($matStream6h?->fields['x-bootgly-test'] ?? null) === '42';
         $H26h->disconnect();

         // 6i (R1-TP-8): #[Secret] redaction of 3-tuple $syncMeta across ALL 4 dump channels WITHOUT materializing
         [$Conn6i, , , $H26i] = $newH2('10.43.6.9');
         $secretTok = 'SYNTH-PHASE4C-BEARER-SECRET-TOKEN';
         $secretCoo = 'SYNTH-PHASE4C-COOKIE-SECRET-VALUE';
         $fSec = $headersFrame(1, 'GET', '/secret-check', [
            ['authorization', "Bearer {$secretTok}"],
            ['cookie', "sid={$secretCoo}"],
         ], true);
         $H26i->decode($Conn6i, $fSec, strlen($fSec));
         $metaBeforeDump = $SyncMetaProp->getValue($H26i);
         $Dumper = new Dumper('plain');
         $Dumper->depth = 32;
         $Dumper->strings = 1_000_000;
         $Dumper->items = 10_000;
         $DumpChannels = [
            'var_dump' => static function (object $Obj): string {
               ob_start();
               var_dump($Obj);

               return (string) ob_get_clean();
            },
            'print_r' => static fn (object $Obj): string => print_r($Obj, true),
            'debug_zval_dump' => static function (object $Obj): string {
               ob_start();
               debug_zval_dump($Obj);

               return (string) ob_get_clean();
            },
            'Dumper' => static fn (object $Obj): string => $Dumper->dump($Obj),
         ];
         $allChannelsRedacted = is_array($metaBeforeDump) && count($metaBeforeDump) === 3;
         foreach ($DumpChannels as $DumpChannel) {
            $dumpOut = $DumpChannel($H26i);
            if (
               str_contains($dumpOut, $secretTok)
               || str_contains($dumpOut, $secretCoo)
               || str_contains($dumpOut, Secret::MASK) === false
            ) {
               $allChannelsRedacted = false;
            }
         }
         $edgeResults['secretRedacted'] = $allChannelsRedacted
            && $SyncMetaProp->getValue($H26i) === $metaBeforeDump
            && $RawStreamsProp->getValue($H26i) === []
            && ((int) $SyncStreamProp->getValue($H26i) >> 32) === 1;
         $H26i->disconnect();

         // 6j: Subclasses overriding permit() / dispatch() bypass sync fast path cleanly
         [$Conn6j1, , $Peer6j1] = $open('10.43.6.10');
         $SubPermit = new class extends Decoder_HTTP2 {
            public int $permitCalls = 0;

            public function permit (Buffers $Buffers, int $bytes): bool
            {
               $this->permitCalls++;

               return parent::permit($Buffers, $bytes);
            }
         };
         $Conn6j1->Decoder = $SubPermit;
         $Conn6j1->decoded = $SubPermit;
         $pre = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $SubPermit->decode($Conn6j1, $pre, strlen($pre));
         $SubPermit->outbox = '';
         $drain($Peer6j1);
         $permitsBefore = $SubPermit->permitCalls;
         $SubPermit->decode($Conn6j1, $headersFrame(1, 'GET', '/sub-permit', [], true), strlen($headersFrame(1, 'GET', '/sub-permit', [], true)));
         $subPermitOk = ((int) $CountersProp->getValue($SubPermit) & $FLAG_EXACT) === 0
            && $SyncStreamProp->getValue($SubPermit) === 0
            && isSet($RawStreamsProp->getValue($SubPermit)[1])
            && $SubPermit->permitCalls > $permitsBefore;

         [$Conn6j2, , $Peer6j2] = $open('10.43.6.11');
         $SubDispatch = new class extends Decoder_HTTP2 {
            public int $dispatchCalls = 0;

            protected function dispatch (Packages $Package, Stream $Stream): bool
            {
               $this->dispatchCalls++;

               return parent::dispatch($Package, $Stream);
            }
         };
         $Conn6j2->Decoder = $SubDispatch;
         $Conn6j2->decoded = $SubDispatch;
         $SubDispatch->decode($Conn6j2, $pre, strlen($pre));
         $SubDispatch->outbox = '';
         $drain($Peer6j2);
         $SubDispatch->decode($Conn6j2, $headersFrame(1, 'GET', '/sub-dispatch', [], true), strlen($headersFrame(1, 'GET', '/sub-dispatch', [], true)));
         $subDispatchOk = $SyncStreamProp->getValue($SubDispatch) === 0
            && $SubDispatch->dispatchCalls === 1;

         $edgeResults['subclasses'] = $subPermitOk && $subDispatchOk;

         // 6k (R1-TP-4 + R2-TP-2): FLAG_DRAIN_FAILED bypasses $Finish clean fast path (Path 1 solo + Path 2 sibling-pipelining)
         [$Conn6k, , , $H26k] = $newH2('10.43.6.14');
         $f6k = $headersFrame(1, 'GET', '/drain-failed-flag', [], true);
         $H26k->decode($Conn6k, $f6k, strlen($f6k));
         $CountersProp->setValue($H26k, (int) $CountersProp->getValue($H26k) | $FLAG_DRAIN_FAILED);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn6k, $len);
         $drainFailedSoloOk = (((int) $CountersProp->getValue($H26k)) & $FLAG_DRAIN_FAILED) === 0
            && $ControlWroteProp->getValue($H26k) === true
            && (int) $UncompletedAbortsProp->getValue($H26k) === 1
            && $ReclaimableProp->getValue($H26k) === true
            && $ReclaimIdleProp->getValue($H26k) === false;
         $H26k->disconnect();

         // R2-TP-2 (M6d): $Finish Path 2 — sibling incomplete POST stream 1 + sync GET stream 3 + pipelining = true + FLAG_DRAIN_FAILED
         [$Conn6k2, , , $H26k2] = $newH2('10.43.6.15');
         $f6k2Post = $headersFrame(1, 'POST', '/drain-failed-sib-post', [], false);
         $H26k2->decode($Conn6k2, $f6k2Post, strlen($f6k2Post));
         $f6k2Get = $headersFrame(3, 'GET', '/drain-failed-sib-get', [], true);
         $H26k2->decode($Conn6k2, $f6k2Get, strlen($f6k2Get));
         $PipeliningProp->setValue($H26k2, true);
         $CountersProp->setValue($H26k2, (int) $CountersProp->getValue($H26k2) | $FLAG_DRAIN_FAILED);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn6k2, $len);
         $drainFailedSibOk = (((int) $CountersProp->getValue($H26k2)) & $FLAG_DRAIN_FAILED) === 0
            && (int) $UncompletedAbortsProp->getValue($H26k2) === 1
            && $H26k2->opened === 1
            && $SyncStreamProp->getValue($H26k2) === 0;
         $H26k2->disconnect();
         $edgeResults['drainFailedBypass'] = $drainFailedSoloOk && $drainFailedSibOk;

         yield new Assertion(
            description: '6: deny(), reset(), peer RST_STREAM (+ rapid-reset overflow), disconnect(), fail(), consecutive decode(), CL mismatch/zero, x-bootgly-test, 4-channel #[Secret] dumps, subclasses, and FLAG_DRAIN_FAILED all behave identically'
         )
            ->expect($edgeResults)
            ->to->be([
               'denyThrowingReceived' => true,
               'resetSync' => true,
               'peerRstSync' => true,
               'disconnectSync' => true,
               'failSync' => true,
               'consecutiveDecode' => true,
               'contentLength' => true,
               'testHeader' => true,
               'secretRedacted' => true,
               'subclasses' => true,
               'drainFailedBypass' => true,
            ])
            ->assert();

         // ==================================================================
         // (6R) Round 2 Production Regression Proofs (R1-SEC-1, R1-CC-1/2/4/5)
         // ==================================================================
         $r2Results = [];

         // R1-SEC-1 (a): Backpressured single-stream Response::defer() under tight worker cap -> stream-local 503 Refusal
         //               (inject pendingBuffer inside handler so resolve() stays on unmaterialized sync GET fast path)
         $ProbeReq = new Request;
         $ProbeReq->stream = 1;
         $captureDelta = $callReqWeigh($ProbeReq);

         [$ConnR1a, $SockR1a, $PeerR1a, $H2R1a] = $newH2('10.43.9.1');
         $workRanR1a = false;
         $unmaterializedBeforeDeferR1a = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $ConnR1a, $H2R1a, $BuffersTotalProp, $SyncStreamProp, $captureDelta, &$workRanR1a, &$unmaterializedBeforeDeferR1a
         ): Response {
            $ConnR1a->pendingBuffer = 'bp';
            $t = (int) $BuffersTotalProp->getValue(null);
            $syncHead = (int) $SyncStreamProp->getValue($H2R1a) & 0xFFFF_FFFF;
            $unmaterializedBeforeDeferR1a = $syncHead > 0;
            TCP_Server_CLI::$maxWorkerPendingBytes = $t + $syncHead + $captureDelta - 1;

            return $Res->defer(static function (Response $D) use (&$workRanR1a): void {
               $workRanR1a = true;
               $D(code: 200, body: 'must-not-run');
            });
         };
         fwrite($PeerR1a, $headersFrame(1, 'GET', '/r1-sec1-bp', [], true));
         $ConnR1a->reading($SockR1a);
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         $bpStream = $drain($PeerR1a) . $ConnR1a->pendingBuffer;
         foreach ($ConnR1a->pendingResponses as $entry) {
            if (is_array($entry) && isSet($entry['buffer'])) {
               $bpStream .= (string) $entry['buffer'];
            }
         }
         $bpPrefixIntact = substr($bpStream, 0, 2) === 'bp';
         [$framesR1a] = $parseFrames(substr($bpStream, 2));
         $hR1a = (new HPACK(4096))->decode($framesR1a[0]['payload'] ?? '', 16_384) ?? [];
         $inboundHeldR1a = $BuffersHeldProp->getValue(null)[Shares::Inbound->value] ?? -1;
         $ConnR1a->pendingBuffer = '';
         $ConnR1a->pendingResponses = [];
         $r2Results['r1Sec1BackpressuredDefer'] = $unmaterializedBeforeDeferR1a
            && $bpPrefixIntact
            && ($hR1a[0] ?? null) === [':status', '503']
            && $ConnR1a->rejected === false
            && $workRanR1a === false
            && $inboundHeldR1a === 0;
         $H2R1a->disconnect();

         // R1-SEC-1 (b): Un-backpressured sibling POST + sync GET Response::defer() -> stream-local 503 Refusal, sibling survives
         [$ConnR1b, $SockR1b, $PeerR1b, $H2R1b] = $newH2('10.43.9.2');
         $fR1bPost = $headersFrame(1, 'POST', '/r1-sec1-sib-post', [], false);
         fwrite($PeerR1b, $fR1bPost);
         $ConnR1b->reading($SockR1b);
         $drain($PeerR1b);
         $workRanR1b = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H2R1b, $BuffersTotalProp, $SyncStreamProp, $captureDelta, &$workRanR1b
         ): Response {
            if ($Req->stream === 3) {
               $t = (int) $BuffersTotalProp->getValue(null);
               $syncHead = (int) $SyncStreamProp->getValue($H2R1b) & 0xFFFF_FFFF;
               TCP_Server_CLI::$maxWorkerPendingBytes = $t + $syncHead + $captureDelta - 1;

               return $Res->defer(static function (Response $D) use (&$workRanR1b): void {
                  $workRanR1b = true;
                  $D(code: 200, body: 'must-not-run');
               });
            }

            return $Res(code: 200, body: 'sib-post-survived');
         };
         fwrite($PeerR1b, $headersFrame(3, 'GET', '/r1-sec1-sib-get', [], true));
         $ConnR1b->reading($SockR1b);
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         $wireR1bGet = $drain($PeerR1b);
         [$framesR1bGet] = $parseFrames($wireR1bGet);
         $hR1bGet = (new HPACK(4096))->decode($framesR1bGet[0]['payload'] ?? '', 16_384) ?? [];
         $sibAliveAfter503 = isSet($RawStreamsProp->getValue($H2R1b)[1]) && $H2R1b->opened === 1;
         $inboundHeldR1b = $BuffersHeldProp->getValue(null)[Shares::Inbound->value] ?? -1;
         // Complete sibling POST stream 1 cleanly
         fwrite($PeerR1b, $dataFrame(1, 'post-data', true));
         $ConnR1b->reading($SockR1b);
         $wireR1bPost = $drain($PeerR1b);
         $r2Results['r1Sec1SiblingDefer'] = ($hR1bGet[0] ?? null) === [':status', '503']
            && $ConnR1b->rejected === false
            && $workRanR1b === false
            && $inboundHeldR1b === 0
            && $sibAliveAfter503
            && str_contains($wireR1bPost, 'sib-post-survived')
            && $H2R1b->opened === 0;
         $H2R1b->disconnect();

         // R1-SEC-1 (c): Response::retain() cancels $Cancellation when $H2->Streams[$stream] is null,
         //               and Response::defer() fails closed without running $work on mid-handler materialize() OOM
         [$ConnR1c, , , $H2R1c] = $newH2('10.43.9.3');
         $fR1c = $headersFrame(1, 'GET', '/r1-sec1-retain', [], true);
         $H2R1c->decode($ConnR1c, $fR1c, strlen($fR1c));
         $ReqR1c = HTTP_Server_CLI::$Request;
         $H2R1c->Streams = [];
         $ResR1c = new Response;
         $bindResponse($ResR1c, $ConnR1c, $ReqR1c);
         $FiberR1c = new Fiber(static fn (): null => null);
         $CancelR1c = Cancellation::open($FiberR1c);
         $callRetain($ResR1c, $CancelR1c);
         $retainCancelledOk = $CancelR1c->settled === true && $CancelR1c->cancelled === true;
         $H2R1c->disconnect();

         [$ConnR1d, $SockR1d, $PeerR1d, $H2R1d] = $newH2('10.43.9.12');
         $workRanR1d = false;
         $deferredFlagR1d = false;
         $exchangeFinishedR1d = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $BuffersTotalProp, $ResponseExchangeProp, &$workRanR1d, &$deferredFlagR1d, &$exchangeFinishedR1d
         ): Response {
            TCP_Server_CLI::$maxWorkerPendingBytes = (int) $BuffersTotalProp->getValue(null) + 1;
            $Out = $Res->defer(static function (Response $D) use (&$workRanR1d): void {
               $workRanR1d = true;
               $D(code: 200, body: 'must-not-run');
            });
            $deferredFlagR1d = $Out->deferred;
            $exchangeFinishedR1d = $ResponseExchangeProp->getValue($Out)?->finished === true;

            return $Out;
         };
         fwrite($PeerR1d, $headersFrame(1, 'GET', '/r1-sec1-mat-oom', [], true));
         $ConnR1d->reading($SockR1d);
         TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
         $wireR1d = $drain($PeerR1d);
         $inboundHeldR1d = $BuffersHeldProp->getValue(null)[Shares::Inbound->value] ?? -1;
         $r2Results['r1Sec1RetainNullStream'] = $retainCancelledOk
            && $deferredFlagR1d === true
            && $exchangeFinishedR1d === true
            && $workRanR1d === false
            && $ConnR1d->rejected === true
            && str_contains($wireR1d, pack('N', Errors::EnhanceYourCalm->value))
            && $inboundHeldR1d === 0;
         $H2R1d->disconnect();

         // R1-CC-1: FRAME_WINDOW_UPDATE on active unmaterialized sync stream (overflow RST + valid increment)
         [$ConnCc1, , $PeerCc1, $H2Cc1] = $newH2('10.43.9.4');
         $fCc1a = $headersFrame(1, 'GET', '/r1-cc1-overflow', [], true);
         $H2Cc1->decode($ConnCc1, $fCc1a, strlen($fCc1a));
         $wuOverflow = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 0x7FFF_FFFF));
         $H2Cc1->decode($ConnCc1, $wuOverflow, strlen($wuOverflow));
         $wireCc1a = $drain($PeerCc1);
         [$framesCc1a] = $parseFrames($wireCc1a);
         $rstCc1a = strlen($framesCc1a[0]['payload'] ?? '') === 4 ? (unpack('N', $framesCc1a[0]['payload'])[1] ?? 0) : 0;
         $cc1OverflowOk = count($framesCc1a) === 1
            && ($framesCc1a[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && ($framesCc1a[0]['stream'] ?? 0) === 1
            && $rstCc1a === Errors::FlowControl->value
            && $H2Cc1->opened === 0
            && $SyncStreamProp->getValue($H2Cc1) === 0
            && $RawStreamsProp->getValue($H2Cc1) === []
            && $ConnCc1->rejected === false;

         $fCc1b = $headersFrame(3, 'GET', '/r1-cc1-valid', [], true);
         $H2Cc1->decode($ConnCc1, $fCc1b, strlen($fCc1b));
         $initWinCc1 = $H2Cc1->Remote->window;
         $wuValid = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 10_000));
         $H2Cc1->decode($ConnCc1, $wuValid, strlen($wuValid));
         $cc1ValidOk = $SyncStreamProp->getValue($H2Cc1) === 0
            && isSet($RawStreamsProp->getValue($H2Cc1)[3])
            && $RawStreamsProp->getValue($H2Cc1)[3]->window === $initWinCc1 + 10_000
            && $H2Cc1->opened === 1
            && $ConnCc1->rejected === false;
         $H2Cc1->disconnect();
         $r2Results['r1Cc1WindowUpdate'] = $cc1OverflowOk && $cc1ValidOk;

         // R1-CC-2: Virtual $Streams set hook + cap guards (clear, replace without clobber/double-count, injected $Big)
         [$ConnCc2a, , , $H2Cc2a] = $newH2('10.43.9.5');
         $fCc2a = $headersFrame(1, 'GET', '/r1-cc2-clear', [], true);
         $H2Cc2a->decode($ConnCc2a, $fCc2a, strlen($fCc2a));
         $H2Cc2a->Streams = [];
         $len = null;
         $ghostWire = Encoder_HTTP2::frame(new Response(code: 200, body: 'ghost'), 200, HTTP_Server_CLI::$Request, [], $ConnCc2a, $len);
         $cc2ClearOk = $SyncStreamProp->getValue($H2Cc2a) === 0
            && $SyncMetaProp->getValue($H2Cc2a) === null
            && $H2Cc2a->opened === 0
            && $H2Cc2a->Streams === []
            && $ghostWire === ''
            && $len === 0;
         $H2Cc2a->disconnect();

         [$ConnCc2b, , , $H2Cc2b] = $newH2('10.43.9.6');
         $fCc2b = $headersFrame(1, 'GET', '/r1-cc2-replace', [], true);
         $H2Cc2b->decode($ConnCc2b, $fCc2b, strlen($fCc2b));
         $CustomStream = new Stream(1, 12_345, 65_535, $H2Cc2b->Bodies, 0);
         $H2Cc2b->Streams = [1 => $CustomStream];
         $cc2ReplaceOk = $SyncStreamProp->getValue($H2Cc2b) === 0
            && $SyncMetaProp->getValue($H2Cc2b) === null
            && $H2Cc2b->opened === 1
            && ($H2Cc2b->Streams[1] ?? null) === $CustomStream
            && $CustomStream->window === 12_345
            && $callWeigh($H2Cc2b) === ($H2Cc2b->Buffers->retained + $H2Cc2b->HPACKBuffers->retained + $CustomStream->Buffers->retained);
         $CustomStream->close();
         $H2Cc2b->Streams = [];
         $H2Cc2b->opened = 0;
         $H2Cc2b->disconnect();

         // R2-TP-3 (R2-M4b): $Streams set hook invalidates warm $weighCache across same-count replacement
         [$ConnCc2w, , , $H2Cc2w] = $newH2('10.43.9.13');
         $OrigStream = new Stream(1, 65_535, 65_535, $H2Cc2w->Bodies, 0);
         $OrigStream->Buffers->reserve(100);
         $H2Cc2w->Streams = [1 => $OrigStream];
         $warmWeigh = $callWeigh($H2Cc2w);
         $warmCacheBefore = (int) $WeighCacheProp->getValue($H2Cc2w);
         $ReplacementStream = new Stream(1, 65_535, 65_535, $H2Cc2w->Bodies, 0);
         $ReplacementStream->Buffers->reserve(16_384);
         $H2Cc2w->Streams = [1 => $ReplacementStream];
         $cacheAfterReplace = (int) $WeighCacheProp->getValue($H2Cc2w);
         $weighAfterReplace = $callWeigh($H2Cc2w);
         $cc2WeighCacheOk = $warmCacheBefore >= 0
            && $warmWeigh === ($H2Cc2w->Buffers->retained + $H2Cc2w->HPACKBuffers->retained + $OrigStream->Buffers->retained)
            && $cacheAfterReplace === -1
            && $weighAfterReplace === ($H2Cc2w->Buffers->retained + $H2Cc2w->HPACKBuffers->retained + $ReplacementStream->Buffers->retained)
            && $weighAfterReplace !== $warmWeigh;
         $OrigStream->close();
         $ReplacementStream->close();
         $H2Cc2w->Streams = [];
         $H2Cc2w->disconnect();

         // Injected $H2->Streams[99] = $Big caught by resolve() when opened === 0
         [$ConnCc2c, , $PeerCc2c, $H2Cc2c] = $newH2('10.43.9.7');
         $fCc2cWarm = $headersFrame(1, 'GET', '/r1-cc2-w', [], true);
         $H2Cc2c->decode($ConnCc2c, $fCc2cWarm, strlen($fCc2cWarm));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $ConnCc2c, $len);
         $drain($PeerCc2c);
         $BigResolve = new Stream(99, 65_535, 65_535, $H2Cc2c->Bodies, 0);
         $BigResolve->Buffers->reserve(16_384);
         $H2Cc2c->Streams[99] = $BigResolve;
         TCP_Server_CLI::$maxPendingBytes = $H2Cc2c->HPACKBuffers->retained + 16_384 + 100;
         $fCc2cFail = $headersFrame(3, 'GET', '/r1-cc2-big-resolve', [], true);
         $stCc2c = $H2Cc2c->decode($ConnCc2c, $fCc2cFail, strlen($fCc2cFail));
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         $wireCc2c = $drain($PeerCc2c);
         $cc2BigResolveOk = $stCc2c === States::Rejected
            && $ConnCc2c->rejected === true
            && str_contains($wireCc2c, pack('N', Errors::EnhanceYourCalm->value));

         // Injected $H2->Streams[99] = $Big caught by $SyncAdmit even when opened === 1
         [$ConnCc2d, , , $H2Cc2d] = $newH2('10.43.9.8');
         $BigAdmit = new Stream(99, 65_535, 65_535, $H2Cc2d->Bodies, 0);
         $BigAdmit->Buffers->reserve(16_384);
         $H2Cc2d->Streams[99] = $BigAdmit;
         $fCc2d = $headersFrame(1, 'GET', '/r1-cc2-big-admit', [], true);
         $H2Cc2d->decode($ConnCc2d, $fCc2d, strlen($fCc2d));
         $openedBeforeBigAdmit = $H2Cc2d->opened;
         TCP_Server_CLI::$maxPendingBytes = $callWeigh($H2Cc2d) + Buffers::weigh(8_192) - 1;
         $len = null;
         $wireCc2d = Encoder_HTTP2::frame(new Response(code: 200, body: str_repeat('Z', 8_192)), 200, HTTP_Server_CLI::$Request, [], $ConnCc2d, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         [$framesCc2d] = $parseFrames($wireCc2d);
         $rstCc2d = strlen($framesCc2d[1]['payload'] ?? '') === 4 ? (unpack('N', $framesCc2d[1]['payload'])[1] ?? 0) : 0;
         $cc2BigAdmitOk = $openedBeforeBigAdmit === 1
            && count($framesCc2d) === 2
            && ($framesCc2d[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($framesCc2d[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $rstCc2d === Errors::EnhanceYourCalm->value
            && array_keys($RawStreamsProp->getValue($H2Cc2d)) === [99]
            && $SyncStreamProp->getValue($H2Cc2d) === 0
            && $H2Cc2d->opened === 0;
         $BigAdmit->close();
         $H2Cc2d->Streams = [];
         $H2Cc2d->disconnect();
         $r2Results['r1Cc2SetHookAndCaps'] = $cc2ClearOk && $cc2ReplaceOk && $cc2WeighCacheOk && $cc2BigResolveOk && $cc2BigAdmitOk;

         // R1-CC-4: clone $H2 throws LogicException
         $CloneTarget = new Decoder_HTTP2;
         $cloneThrew = false;
         try {
            $ClonedH2 = clone $CloneTarget;
            unset($ClonedH2);
         }
         catch (LogicException) {
            $cloneThrew = true;
         }
         $r2Results['r1Cc4CloneThrows'] = $cloneThrew;

         // R1-CC-5 / R2-SEC-2: Header subclass forces materialization BEFORE Header::build() and handles ALL 5 scenarios:
         //   (1) $H2->window = 0 -> parks, no negative window
         //   (2) $Stream->window = 0 -> parks
         //   (3) $Stream->sustained = true -> keeps stream open, no END_STREAM
         //   (4) mid-build() budget exhaustion -> HEADERS + RST_STREAM(ENHANCE_YOUR_CALM)
         //   (5a) $H2->deny($stream, 403) -> emits only 403 HEADERS(END_STREAM), no duplicate 200
         //   (5b) throwing build() -> materialized Stream intact & accounted in $RawStreams

         // (1) $H2->window = 0 inside Header::build()
         [$ConnSec2a, , , $H2Sec2a] = $newH2('10.43.9.9');
         $fSec2a = $headersFrame(1, 'GET', '/r2-sec2-conn-win0', [], true);
         $H2Sec2a->decode($ConnSec2a, $fSec2a, strlen($fSec2a));
         $ResSec2a = new Response(code: 200, body: 'win0-body');
         $HdrSec2a = new class ($H2Sec2a, $SyncStreamProp, $RawStreamsProp) extends Header {
            private Decoder_HTTP2 $Decoder;
            private ReflectionProperty $SyncProp;
            private ReflectionProperty $RawProp;
            public bool $materializedBeforeBuild = false;

            public function __construct (Decoder_HTTP2 $Decoder, ReflectionProperty $SyncProp, ReflectionProperty $RawProp)
            {
               parent::__construct();
               $this->Decoder = $Decoder;
               $this->SyncProp = $SyncProp;
               $this->RawProp = $RawProp;
            }

            public function build (): true
            {
               $this->materializedBeforeBuild = $this->SyncProp->getValue($this->Decoder) === 0
                  && isSet($this->RawProp->getValue($this->Decoder)[1]);
               $this->Decoder->window = 0;

               return parent::build();
            }
         };
         $ResSec2a->Header = $HdrSec2a;
         $len = null;
         $wireSec2a = Encoder_HTTP2::frame($ResSec2a, 200, HTTP_Server_CLI::$Request, [], $ConnSec2a, $len);
         [$framesSec2a] = $parseFrames($wireSec2a);
         $rawSec2a = $RawStreamsProp->getValue($H2Sec2a);
         $sec2Win0Ok = $HdrSec2a->materializedBeforeBuild
            && count($framesSec2a) === 1
            && ($framesSec2a[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && (($framesSec2a[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) === 0
            && $H2Sec2a->window === 0
            && isSet($rawSec2a[1])
            && $rawSec2a[1]->backlog === 'win0-body'
            && $H2Sec2a->opened === 1;
         $H2Sec2a->disconnect();

         // (2) $Stream->window = 0 inside Header::build()
         [$ConnSec2b, , , $H2Sec2b] = $newH2('10.43.9.10');
         $fSec2b = $headersFrame(1, 'GET', '/r2-sec2-stream-win0', [], true);
         $H2Sec2b->decode($ConnSec2b, $fSec2b, strlen($fSec2b));
         $ResSec2b = new Response(code: 200, body: 'stream-win0-body');
         $HdrSec2b = new class ($H2Sec2b, $SyncStreamProp, $RawStreamsProp) extends Header {
            private Decoder_HTTP2 $Decoder;
            private ReflectionProperty $SyncProp;
            private ReflectionProperty $RawProp;
            public bool $materializedBeforeBuild = false;

            public function __construct (Decoder_HTTP2 $Decoder, ReflectionProperty $SyncProp, ReflectionProperty $RawProp)
            {
               parent::__construct();
               $this->Decoder = $Decoder;
               $this->SyncProp = $SyncProp;
               $this->RawProp = $RawProp;
            }

            public function build (): true
            {
               $this->materializedBeforeBuild = $this->SyncProp->getValue($this->Decoder) === 0
                  && isSet($this->RawProp->getValue($this->Decoder)[1]);
               $Stream = $this->Decoder->Streams[1] ?? null;
               if ($Stream !== null) {
                  $Stream->window = 0;
               }

               return parent::build();
            }
         };
         $ResSec2b->Header = $HdrSec2b;
         $len = null;
         $wireSec2b = Encoder_HTTP2::frame($ResSec2b, 200, HTTP_Server_CLI::$Request, [], $ConnSec2b, $len);
         [$framesSec2b] = $parseFrames($wireSec2b);
         $rawSec2b = $RawStreamsProp->getValue($H2Sec2b);
         $sec2StreamWin0Ok = $HdrSec2b->materializedBeforeBuild
            && count($framesSec2b) === 1
            && ($framesSec2b[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && (($framesSec2b[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) === 0
            && isSet($rawSec2b[1])
            && $rawSec2b[1]->window === 0
            && $rawSec2b[1]->backlog === 'stream-win0-body'
            && $H2Sec2b->opened === 1;
         $H2Sec2b->disconnect();

         // (3) $Stream->sustained = true inside Header::build()
         [$ConnSec2c, , , $H2Sec2c] = $newH2('10.43.9.11');
         $fSec2c = $headersFrame(1, 'GET', '/r2-sec2-sustained', [], true);
         $H2Sec2c->decode($ConnSec2c, $fSec2c, strlen($fSec2c));
         $ResSec2c = new Response(code: 200, body: 'sustain-hdr-body');
         $HdrSec2c = new class ($H2Sec2c) extends Header {
            private Decoder_HTTP2 $Decoder;

            public function __construct (Decoder_HTTP2 $Decoder)
            {
               parent::__construct();
               $this->Decoder = $Decoder;
            }

            public function build (): true
            {
               $Stream = $this->Decoder->Streams[1] ?? null;
               if ($Stream !== null) {
                  $Stream->sustained = true;
               }

               return parent::build();
            }
         };
         $ResSec2c->Header = $HdrSec2c;
         $len = null;
         $wireSec2c = Encoder_HTTP2::frame($ResSec2c, 200, HTTP_Server_CLI::$Request, [], $ConnSec2c, $len);
         [$framesSec2c] = $parseFrames($wireSec2c);
         $rawSec2c = $RawStreamsProp->getValue($H2Sec2c);
         $sec2SustainedOk = count($framesSec2c) === 2
            && ($framesSec2c[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($framesSec2c[1]['type'] ?? -1) === HTTP2::FRAME_DATA
            && ($framesSec2c[1]['payload'] ?? '') === 'sustain-hdr-body'
            && (($framesSec2c[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) === 0
            && isSet($rawSec2c[1])
            && $H2Sec2c->opened === 1;
         $H2Sec2c->disconnect();

         // (4) Mid-build() budget exhaustion refuses with HEADERS + RST_STREAM(ENHANCE_YOUR_CALM)
         [$ConnSec2d, , , $H2Sec2d] = $newH2('10.43.9.14');
         $fSec2d = $headersFrame(1, 'GET', '/r2-sec2-budget', [], true);
         $H2Sec2d->decode($ConnSec2d, $fSec2d, strlen($fSec2d));
         $ResSec2d = new Response(code: 200, body: str_repeat('M', 8_192));
         $HdrSec2d = new class ($H2Sec2d, $callWeigh) extends Header {
            private Decoder_HTTP2 $Decoder;
            /** @var Closure(Decoder_HTTP2): int */
            private Closure $Weigh;
            public null|Stream $Captured = null;

            /** @param Closure(Decoder_HTTP2): int $Weigh */
            public function __construct (Decoder_HTTP2 $Decoder, Closure $Weigh)
            {
               parent::__construct();
               $this->Decoder = $Decoder;
               $this->Weigh = $Weigh;
            }

            public function build (): true
            {
               $this->Captured = $this->Decoder->Streams[1] ?? null;
               TCP_Server_CLI::$maxPendingBytes = ($this->Weigh)($this->Decoder) + Buffers::weigh(8_192) - 1;

               return parent::build();
            }
         };
         $ResSec2d->Header = $HdrSec2d;
         $len = null;
         $wireSec2d = Encoder_HTTP2::frame($ResSec2d, 200, HTTP_Server_CLI::$Request, [], $ConnSec2d, $len);
         TCP_Server_CLI::$maxPendingBytes = $savedConnCap;
         [$framesSec2d] = $parseFrames($wireSec2d);
         $rstSec2d = strlen($framesSec2d[1]['payload'] ?? '') === 4 ? (unpack('N', $framesSec2d[1]['payload'])[1] ?? 0) : 0;
         $sec2BudgetOk = $HdrSec2d->Captured instanceof Stream
            && $HdrSec2d->Captured->Buffers->retained === 0
            && $RawStreamsProp->getValue($H2Sec2d) === []
            && $SyncStreamProp->getValue($H2Sec2d) === 0
            && $H2Sec2d->opened === 0
            && (int) $UncompletedAbortsProp->getValue($H2Sec2d) === 1
            && $ReclaimableProp->getValue($H2Sec2d) === true
            && count($framesSec2d) === 2
            && ($framesSec2d[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($framesSec2d[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $rstSec2d === Errors::EnhanceYourCalm->value
            && $ConnSec2d->rejected === false;
         $H2Sec2d->disconnect();

         // (5a) $H2->deny($stream, 403) inside Header::build() preserves pre-queued outbox (PING ACK + 403 HEADERS(END_STREAM))
         [$ConnSec2e, , , $H2Sec2e] = $newH2('10.43.9.15');
         $fSec2e = $headersFrame(1, 'GET', '/r2-sec2-deny', [], true);
         $H2Sec2e->decode($ConnSec2e, $fSec2e, strlen($fSec2e));
         $pingAckSec2e = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, 'r3m4dpak');
         $H2Sec2e->outbox = $pingAckSec2e;
         $ResSec2e = new Response(code: 200, body: 'must-not-emit');
         $HdrSec2e = new class ($H2Sec2e) extends Header {
            private Decoder_HTTP2 $Decoder;
            public null|Stream $Captured = null;

            public function __construct (Decoder_HTTP2 $Decoder)
            {
               parent::__construct();
               $this->Decoder = $Decoder;
            }

            public function build (): true
            {
               $this->Captured = $this->Decoder->Streams[1] ?? null;
               $this->Decoder->deny(1, 403);

               return parent::build();
            }
         };
         $ResSec2e->Header = $HdrSec2e;
         $len = null;
         $wireSec2e = Encoder_HTTP2::frame($ResSec2e, 200, HTTP_Server_CLI::$Request, [], $ConnSec2e, $len);
         [$framesSec2e, $exactSec2e] = $parseFrames($wireSec2e);
         $deny403Fields = (new HPACK(4096))->decode($framesSec2e[1]['payload'] ?? '', 16_384) ?? [];
         $sec2DenyOk = $exactSec2e
            && $HdrSec2e->Captured instanceof Stream
            && $HdrSec2e->Captured->Buffers->retained === 0
            && count($framesSec2e) === 2
            && ($framesSec2e[0]['type'] ?? -1) === HTTP2::FRAME_PING
            && (($framesSec2e[0]['flags'] ?? 0) & HTTP2::FLAG_ACK) !== 0
            && ($framesSec2e[0]['payload'] ?? '') === 'r3m4dpak'
            && ($framesSec2e[1]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && (($framesSec2e[1]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) !== 0
            && ($deny403Fields[0] ?? null) === [':status', '403']
            && $len === strlen($wireSec2e)
            && $H2Sec2e->outbox === ''
            && $RawStreamsProp->getValue($H2Sec2e) === []
            && $SyncStreamProp->getValue($H2Sec2e) === 0
            && $H2Sec2e->opened === 0;
         $H2Sec2e->disconnect();

         // (5b) Throwing Header::build() leaves materialized Stream intact & accounted in $RawStreams
         [$ConnSec2f, , , $H2Sec2f] = $newH2('10.43.9.16');
         $fSec2f = $headersFrame(1, 'GET', '/r2-sec2-throw', [], true);
         $H2Sec2f->decode($ConnSec2f, $fSec2f, strlen($fSec2f));
         $syncHeadSec2f = (int) $SyncStreamProp->getValue($H2Sec2f) & 0xFFFF_FFFF;
         $ResSec2f = new Response(code: 200, body: str_repeat('T', 8_192));
         $ResSec2f->Header = new class extends Header {
            public function build (): true
            {
               throw new RuntimeException('header-build-boom');
            }
         };
         $hdrThrew = false;
         try {
            $len = null;
            Encoder_HTTP2::frame($ResSec2f, 200, HTTP_Server_CLI::$Request, [], $ConnSec2f, $len);
         }
         catch (RuntimeException) {
            $hdrThrew = true;
         }
         $rawSec2f = $RawStreamsProp->getValue($H2Sec2f);
         $sec2ThrowOk = $hdrThrew
            && $SyncStreamProp->getValue($H2Sec2f) === 0
            && $SyncMetaProp->getValue($H2Sec2f) === null
            && isSet($rawSec2f[1])
            && $rawSec2f[1]->Buffers->retained === $syncHeadSec2f
            && $H2Sec2f->opened === 1;
         $H2Sec2f->disconnect();

         // (5c) fail() inside Header::build() suppresses stolen & post-fail outbox, returning '' and $len === 0 (R3-M4c)
         [$ConnSec2g, , , $H2Sec2g] = $newH2('10.43.9.24');
         $fSec2g = $headersFrame(1, 'GET', '/r2-sec2-fail', [], true);
         $H2Sec2g->decode($ConnSec2g, $fSec2g, strlen($fSec2g));
         $H2Sec2g->outbox = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, 'r3m4cpak');
         $ResSec2g = new Response(code: 200, body: 'must-not-emit');
         $HdrSec2g = new class ($H2Sec2g, $ConnSec2g, $callFail) extends Header {
            private Decoder_HTTP2 $Decoder;
            private Connection $Conn;
            /** @var Closure(Decoder_HTTP2, Packages, Errors, string): States */
            private Closure $Fail;

            /** @param Closure(Decoder_HTTP2, Packages, Errors, string): States $Fail */
            public function __construct (Decoder_HTTP2 $Decoder, Connection $Conn, Closure $Fail)
            {
               parent::__construct();
               $this->Decoder = $Decoder;
               $this->Conn = $Conn;
               $this->Fail = $Fail;
            }

            public function build (): true
            {
               ($this->Fail)($this->Decoder, $this->Conn, Errors::Internal, 'hdr-fail');
               $this->Decoder->outbox = 'post-fail';

               return parent::build();
            }
         };
         $ResSec2g->Header = $HdrSec2g;
         $len = null;
         $wireSec2g = Encoder_HTTP2::frame($ResSec2g, 200, HTTP_Server_CLI::$Request, [], $ConnSec2g, $len);
         $sec2FailOk = $wireSec2g === ''
            && $len === 0
            && $H2Sec2g->outbox === ''
            && $ConnSec2g->rejected === true
            && $RawStreamsProp->getValue($H2Sec2g) === []
            && $SyncStreamProp->getValue($H2Sec2g) === 0
            && $H2Sec2g->opened === 0;
         $H2Sec2g->disconnect();
         $r2Results['r1Cc5HeaderBuildReentrancy'] = $sec2Win0Ok
            && $sec2StreamWin0Ok
            && $sec2SustainedOk
            && $sec2BudgetOk
            && $sec2DenyOk
            && $sec2ThrowOk
            && $sec2FailOk;

         // ==================================================================
         // Round 3 Production Regression Proofs (R2-SEC-1, R2-CC-1, R2-CC-2/SEC-4, R2-CC-3)
         // ==================================================================
         // R2-SEC-1: All 5 encoder early-exit sites (substitute, manualDeferred, handledDeferred,
         //           exchangeFinished, sessionCatchFinished) materialize HTTP/2 sync GET on BOTH
         //           Encoder_::encode() and Encoder_Testing::encode() (normal charge + tight cap GOAWAY)
         $sec1CasesOk = true;
         foreach (['prod', 'test'] as $encMode) {
            foreach (['substitute', 'manualDeferred', 'handledDeferred', 'exchangeFinished', 'sessionCatchFinished'] as $deferKind) {
               // (i) Normal budget: materializes & charges $head to Buffers::$total
               [$ConnS1, , $PeerS1, $H2S1] = $newH2('10.43.9.17');
               $fS1Warm = $headersFrame(1, 'GET', '/r2-sec1-w', [], true);
               $H2S1->decode($ConnS1, $fS1Warm, strlen($fS1Warm));
               $len = null;
               Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $ConnS1, $len);
               $drain($PeerS1);

               $fS1 = $headersFrame(3, 'GET', "/r2-sec1-{$encMode}-{$deferKind}", [], true);
               $H2S1->decode($ConnS1, $fS1, strlen($fS1));
               $syncHeadS1 = (int) $SyncStreamProp->getValue($H2S1) & 0xFFFF_FFFF;
               $totalBeforeS1 = (int) $BuffersTotalProp->getValue(null);
               $handledFiredS1 = false;
               $HandledListenerS1 = null;
               $ThrowingStoreS1 = null;
               if ($deferKind === 'handledDeferred') {
                  $HandledListenerS1 = static function (Emission $Emission) use (&$handledFiredS1): void {
                     $handledFiredS1 = true;
                     $Resp = $Emission->payload[1] ?? null;
                     if ($Resp instanceof Response) {
                        $Resp->deferred = true;
                     }
                  };
                  Emitter::$Instance->listen(RequestEvents::Handled, $HandledListenerS1);
               }
               else if ($deferKind === 'sessionCatchFinished') {
                  $ThrowingStoreS1 = new class implements Handling {
                     public bool $threw = false;

                     public function read (string $sessionId): string|false
                     {
                        return false;
                     }

                     public function write (string $sessionId, string $sessionData): bool
                     {
                        $this->threw = true;
                        throw new RuntimeException('r3-tp4-session-save-boom');
                     }

                     public function touch (string $sessionId): bool
                     {
                        return true;
                     }

                     public function destroy (string $sessionId): bool
                     {
                        return true;
                     }

                     public function purge (int $maxLifetime): bool
                     {
                        return true;
                     }
                  };
                  SessionHandler::$instance = $ThrowingStoreS1;
               }
               SAPI::$Handler = static function (Request $Req, Response $Res) use ($deferKind, $callSubstitute): Response {
                  if ($deferKind === 'substitute') {
                     return $callSubstitute();
                  }
                  if ($deferKind === 'manualDeferred') {
                     $Res->deferred = true;

                     return $Res;
                  }
                  if ($deferKind === 'handledDeferred') {
                     return $Res(code: 200, body: 'handled-sync');
                  }
                  if ($deferKind === 'exchangeFinished') {
                     $Res->guard();
                     $Ex = Exchange::open($Req);
                     Exchange::track($Res, $Ex);
                     $Ex->finish(null);

                     return $Res;
                  }
                  // sessionCatchFinished
                  $Req->Session?->set('r3tp4', 'dirty');
                  $Res->guard();
                  $Ex = Exchange::open($Req);
                  Exchange::track($Res, $Ex);
                  $Ex->finish(null);

                  return $Res;
               };
               try {
                  $len = null;
                  $wireS1 = $encMode === 'prod'
                     ? Encoder_::encode($ConnS1, $len)
                     : Encoder_Testing::encode($ConnS1, $len);
               }
               finally {
                  if ($HandledListenerS1 !== null) {
                     Emitter::$Instance->forget(RequestEvents::Handled, $HandledListenerS1);
                  }
                  if ($ThrowingStoreS1 !== null) {
                     SessionHandler::$instance = $OldSessionHandler;
                  }
               }
               $rawS1 = $RawStreamsProp->getValue($H2S1);
               $totalAfterS1 = (int) $BuffersTotalProp->getValue(null);
               $caseNormalOk = $syncHeadS1 > 0
                  && $wireS1 === ''
                  && $SyncStreamProp->getValue($H2S1) === 0
                  && isSet($rawS1[3])
                  && $rawS1[3]->Buffers->retained === $syncHeadS1
                  && $totalAfterS1 === $totalBeforeS1 + $syncHeadS1
                  && $ConnS1->rejected === false
                  && ($deferKind !== 'handledDeferred' || $handledFiredS1 === true)
                  && ($deferKind !== 'sessionCatchFinished' || $ThrowingStoreS1->threw === true);
               $H2S1->disconnect();

               // (ii) Tight worker cap: materialize() fails closed with GOAWAY(ENHANCE_YOUR_CALM)
               [$ConnS1Cap, , $PeerS1Cap, $H2S1Cap] = $newH2('10.43.9.18');
               $fS1Cap = $headersFrame(1, 'GET', "/r2-sec1-cap-{$encMode}-{$deferKind}", [], true);
               $H2S1Cap->decode($ConnS1Cap, $fS1Cap, strlen($fS1Cap));
               $syncHeadS1Cap = (int) $SyncStreamProp->getValue($H2S1Cap) & 0xFFFF_FFFF;
               $totalBeforeCap = (int) $BuffersTotalProp->getValue(null);
               $handledFiredCap = false;
               $HandledListenerCap = null;
               $ThrowingStoreCap = null;
               if ($deferKind === 'handledDeferred') {
                  $HandledListenerCap = static function (Emission $Emission) use (&$handledFiredCap, $totalBeforeCap): void {
                     $handledFiredCap = true;
                     TCP_Server_CLI::$maxWorkerPendingBytes = $totalBeforeCap + 1;
                     $Resp = $Emission->payload[1] ?? null;
                     if ($Resp instanceof Response) {
                        $Resp->deferred = true;
                     }
                  };
                  Emitter::$Instance->listen(RequestEvents::Handled, $HandledListenerCap);
               }
               else if ($deferKind === 'sessionCatchFinished') {
                  $ThrowingStoreCap = new class implements Handling {
                     public bool $threw = false;

                     public function read (string $sessionId): string|false
                     {
                        return false;
                     }

                     public function write (string $sessionId, string $sessionData): bool
                     {
                        $this->threw = true;
                        throw new RuntimeException('r3-tp4-session-save-cap-boom');
                     }

                     public function touch (string $sessionId): bool
                     {
                        return true;
                     }

                     public function destroy (string $sessionId): bool
                     {
                        return true;
                     }

                     public function purge (int $maxLifetime): bool
                     {
                        return true;
                     }
                  };
                  SessionHandler::$instance = $ThrowingStoreCap;
               }
               SAPI::$Handler = static function (Request $Req, Response $Res) use ($deferKind, $callSubstitute, $totalBeforeCap): Response {
                  if ($deferKind === 'handledDeferred') {
                     return $Res(code: 200, body: 'handled-sync-cap');
                  }
                  TCP_Server_CLI::$maxWorkerPendingBytes = $totalBeforeCap + 1;
                  if ($deferKind === 'substitute') {
                     return $callSubstitute();
                  }
                  if ($deferKind === 'manualDeferred') {
                     $Res->deferred = true;

                     return $Res;
                  }
                  if ($deferKind === 'exchangeFinished') {
                     $Res->guard();
                     $Ex = Exchange::open($Req);
                     Exchange::track($Res, $Ex);
                     $Ex->finish(null);

                     return $Res;
                  }
                  // sessionCatchFinished
                  $Req->Session?->set('r3tp4', 'dirty-cap');
                  $Res->guard();
                  $Ex = Exchange::open($Req);
                  Exchange::track($Res, $Ex);
                  $Ex->finish(null);

                  return $Res;
               };
               try {
                  $len = null;
                  $wireS1Cap = $encMode === 'prod'
                     ? Encoder_::encode($ConnS1Cap, $len)
                     : Encoder_Testing::encode($ConnS1Cap, $len);
               }
               finally {
                  TCP_Server_CLI::$maxWorkerPendingBytes = $savedWorkerCap;
                  if ($HandledListenerCap !== null) {
                     Emitter::$Instance->forget(RequestEvents::Handled, $HandledListenerCap);
                  }
                  if ($ThrowingStoreCap !== null) {
                     SessionHandler::$instance = $OldSessionHandler;
                  }
               }
               $peerWireS1Cap = $drain($PeerS1Cap);
               $caseCapOk = $syncHeadS1Cap > 0
                  && $wireS1Cap === ''
                  && $SyncStreamProp->getValue($H2S1Cap) === 0
                  && $RawStreamsProp->getValue($H2S1Cap) === []
                  && $H2S1Cap->opened === 0
                  && $ConnS1Cap->rejected === true
                  && str_contains($peerWireS1Cap, pack('N', Errors::EnhanceYourCalm->value))
                  && ($deferKind !== 'handledDeferred' || $handledFiredCap === true)
                  && ($deferKind !== 'sessionCatchFinished' || $ThrowingStoreCap->threw === true);
               $H2S1Cap->disconnect();

               if ($caseNormalOk === false || $caseCapOk === false) {
                  $sec1CasesOk = false;
               }
            }
         }
         $r2Results['r2Sec1EncoderDeferredMaterialize'] = $sec1CasesOk;

         // R2-CC-1: resolve() bypasses sync fast path when $outbox !== '' (4 x PING + GET) or pre-backpressured
         [$ConnR3cc1a, , $PeerR3cc1a, $H2R3cc1a] = $newH2('10.43.9.19');
         $fCc1aWarm = $headersFrame(1, 'GET', '/r2-cc1-w', [], true);
         $H2R3cc1a->decode($ConnR3cc1a, $fCc1aWarm, strlen($fCc1aWarm));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $ConnR3cc1a, $len);
         $drain($PeerR3cc1a);
         $totalBeforeCc1a = (int) $BuffersTotalProp->getValue(null);
         $pingBurst = str_repeat(Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678'), 4)
            . $headersFrame(3, 'GET', '/r2-cc1-outbox', [], true);
         $stCc1a = $H2R3cc1a->decode($ConnR3cc1a, $pingBurst, strlen($pingBurst));
         $rawCc1a = $RawStreamsProp->getValue($H2R3cc1a);
         $totalAfterCc1a = (int) $BuffersTotalProp->getValue(null);
         $peerPingsCc1a = $drain($PeerR3cc1a);
         [$pingFramesCc1a, $pingExactCc1a] = $parseFrames($peerPingsCc1a);
         $cc1OutboxOk = $stCc1a === States::Complete
            && $SyncStreamProp->getValue($H2R3cc1a) === 0
            && isSet($rawCc1a[3])
            && $rawCc1a[3]->Buffers->retained > 0
            && $totalAfterCc1a === $totalBeforeCc1a + $rawCc1a[3]->Buffers->retained
            && $pingExactCc1a
            && count($pingFramesCc1a) === 4;
         $H2R3cc1a->disconnect();

         [$ConnR3cc1b, , , $H2R3cc1b] = $newH2('10.43.9.20');
         $fCc1bWarm = $headersFrame(1, 'GET', '/r2-cc1-bw', [], true);
         $H2R3cc1b->decode($ConnR3cc1b, $fCc1bWarm, strlen($fCc1bWarm));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $ConnR3cc1b, $len);
         $totalBeforeCc1b = (int) $BuffersTotalProp->getValue(null);
         $ConnR3cc1b->pendingBuffer = 'pre-backpressured';
         $fCc1b = $headersFrame(3, 'GET', '/r2-cc1-pre-bp', [], true);
         $stCc1b = $H2R3cc1b->decode($ConnR3cc1b, $fCc1b, strlen($fCc1b));
         $rawCc1b = $RawStreamsProp->getValue($H2R3cc1b);
         $totalAfterCc1b = (int) $BuffersTotalProp->getValue(null);
         $ConnR3cc1b->pendingBuffer = '';
         $cc1PreBpOk = $stCc1b === States::Complete
            && $SyncStreamProp->getValue($H2R3cc1b) === 0
            && isSet($rawCc1b[3])
            && $rawCc1b[3]->Buffers->retained > 0
            && $totalAfterCc1b === $totalBeforeCc1b + $rawCc1b[3]->Buffers->retained;
         $H2R3cc1b->disconnect();
         $r2Results['r2Cc1ResolveOutboxAndBackpressure'] = $cc1OutboxOk && $cc1PreBpOk;

         // R2-CC-2 + R2-SEC-4: $H2->Streams = [99 => $Custom] while sync GET is active keeps $opened exact,
         //                     and owe(), SETTINGS(+1000), WINDOW_UPDATE(+500 / overflow), pump(), RST_STREAM(99)
         //                     operate cleanly without $opened ever dropping below 0
         [$ConnR3cc2, , $PeerR3cc2, $H2R3cc2] = $newH2('10.43.9.21');
         $fCc2Sync = $headersFrame(101, 'GET', '/r2-cc2-sync', [], true);
         $H2R3cc2->decode($ConnR3cc2, $fCc2Sync, strlen($fCc2Sync));
         $Custom99 = new Stream(99, 0, 65_535, $H2R3cc2->Bodies, 0);
         $Custom99->ended = true;
         $Custom99->backlog = 'parked-99';
         $Custom99->drained = time();
         $H2R3cc2->window = 0;
         $H2R3cc2->Streams = [99 => $Custom99];
         $cc2OpenedOne = $H2R3cc2->opened === 1 && $SyncStreamProp->getValue($H2R3cc2) === 0;
         $cc2OweTrue = $callOwe($H2R3cc2) === true;

         // SETTINGS(INITIAL_WINDOW_SIZE = 65535 + 1000)
         $settingsDelta = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 66_535));
         $H2R3cc2->decode($ConnR3cc2, $settingsDelta, strlen($settingsDelta));
         $drain($PeerR3cc2);
         $cc2SettingsOk = $Custom99->window === 1_000;

         // WINDOW_UPDATE(99, +500)
         $wu99 = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 99, pack('N', 500));
         $H2R3cc2->decode($ConnR3cc2, $wu99, strlen($wu99));
         $cc2WuOk = $Custom99->window === 1_500;

         // pump() drains 'parked-99' and closes stream 99 cleanly
         $H2R3cc2->window = 65_535;
         $callPump($H2R3cc2, $ConnR3cc2);
         $wirePump99 = $drain($PeerR3cc2);
         $cc2PumpOk = str_contains($wirePump99, 'parked-99')
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         // WINDOW_UPDATE(99, 0x7fffffff) overflow with $opened === 0 (inserted via &get) -> RST_STREAM, $opened stays 0
         $Custom99Ov = new Stream(99, 100, 65_535, $H2R3cc2->Bodies, 0);
         $Custom99Ov->ended = true;
         $H2R3cc2->Streams[99] = $Custom99Ov;
         $wu99Ov = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 99, pack('N', 0x7FFF_FFFF));
         $H2R3cc2->decode($ConnR3cc2, $wu99Ov, strlen($wu99Ov));
         $wireOv99 = $drain($PeerR3cc2);
         [$framesOv99] = $parseFrames($wireOv99);
         $rstOv99 = strlen($framesOv99[0]['payload'] ?? '') === 4 ? (unpack('N', $framesOv99[0]['payload'])[1] ?? 0) : 0;
         $cc2OvOk = ($framesOv99[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && ($framesOv99[0]['stream'] ?? 0) === 99
            && $rstOv99 === Errors::FlowControl->value
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         // RST_STREAM(99) with $opened === 0 (inserted via &get) -> removes stream cleanly, $opened stays 0
         $Custom99Rst = new Stream(99, 100, 65_535, $H2R3cc2->Bodies, 0);
         $Custom99Rst->ended = true;
         $H2R3cc2->Streams[99] = $Custom99Rst;
         $rst99 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 99, pack('N', Errors::Cancel->value));
         $H2R3cc2->decode($ConnR3cc2, $rst99, strlen($rst99));
         $cc2RstOk = $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         // R3-TP-1: Dedicated $opened === 0 sub-sequence (inserted via &get without bumping $opened)
         // (1) owe() gate at $opened === 0
         $DesyncStream = new Stream(99, 0, 65_535, $H2R3cc2->Bodies, 0);
         $DesyncStream->ended = true;
         $DesyncStream->backlog = 'desync-settings-99';
         $DesyncStream->drained = time();
         $H2R3cc2->window = 65_535;
         $H2R3cc2->Streams[99] = $DesyncStream;
         $cc2DesyncOweOk = $H2R3cc2->opened === 0 && $callOwe($H2R3cc2) === true;

         // (2) SETTINGS(INITIAL_WINDOW_SIZE += 1000) with $opened === 0: delta + $pump + pump() + underflow guard
         $settingsDesync = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 67_535));
         $H2R3cc2->decode($ConnR3cc2, $settingsDesync, strlen($settingsDesync));
         $wireDesyncSettings = $drain($PeerR3cc2);
         $cc2DesyncSettingsOk = $DesyncStream->window === 1_000 - strlen('desync-settings-99')
            && str_contains($wireDesyncSettings, 'desync-settings-99')
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         // (2b) drain() file-open failure & fread-EOF underflow guards at $opened === 0
         $DesyncDrainOpen = new Stream(99, 65_535, 65_535, $H2R3cc2->Bodies, 0);
         $DesyncDrainOpen->ended = true;
         $DesyncDrainOpen->chunks = [[
            'file' => '/nonexistent-r3-tp1-file',
            'offset' => 0,
            'length' => 16,
            'position' => 0,
            'identity' => [],
         ]];
         $H2R3cc2->Streams[99] = $DesyncDrainOpen;
         $callPump($H2R3cc2, $ConnR3cc2);
         $wireDrainOpen = $drain($PeerR3cc2);
         [$framesDrainOpen] = $parseFrames($wireDrainOpen);
         $rstDrainOpen = strlen($framesDrainOpen[0]['payload'] ?? '') === 4 ? (unpack('N', $framesDrainOpen[0]['payload'])[1] ?? 0) : 0;
         $cc2DesyncDrainOpenOk = ($framesDrainOpen[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && ($framesDrainOpen[0]['stream'] ?? 0) === 99
            && $rstDrainOpen === Errors::Internal->value
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         [$ConnDrainRead, , $PeerDrainRead] = $open('10.43.9.25');
         $H2DrainRead = new class extends Decoder_HTTP2 {
            /**
             * @param array<string,mixed> $segment
             * @return resource|false
             */
            protected function open (array $segment, int $position): mixed
            {
               return fopen('php://memory', 'rb');
            }
         };
         $ConnDrainRead->Decoder = $H2DrainRead;
         $ConnDrainRead->decoded = $H2DrainRead;
         $prefaceDrainRead = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $H2DrainRead->decode($ConnDrainRead, $prefaceDrainRead, strlen($prefaceDrainRead));
         $H2DrainRead->outbox = '';
         $drain($PeerDrainRead);
         $DesyncDrainRead = new Stream(99, 65_535, 65_535, $H2DrainRead->Bodies, 0);
         $DesyncDrainRead->ended = true;
         $DesyncDrainRead->chunks = [[
            'file' => 'php://memory',
            'offset' => 0,
            'length' => 16,
            'position' => 0,
            'identity' => [],
         ]];
         $H2DrainRead->Streams[99] = $DesyncDrainRead;
         $callPump($H2DrainRead, $ConnDrainRead);
         $wireDrainRead = $drain($PeerDrainRead);
         [$framesDrainRead] = $parseFrames($wireDrainRead);
         $rstDrainRead = strlen($framesDrainRead[0]['payload'] ?? '') === 4 ? (unpack('N', $framesDrainRead[0]['payload'])[1] ?? 0) : 0;
         $cc2DesyncDrainReadOk = ($framesDrainRead[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && ($framesDrainRead[0]['stream'] ?? 0) === 99
            && $rstDrainRead === Errors::Internal->value
            && $RawStreamsProp->getValue($H2DrainRead) === []
            && $H2DrainRead->opened === 0;
         $H2DrainRead->disconnect();

         // (3) WINDOW_UPDATE(0, +500) with $opened === 0 & stream blocked only on connection $window === 0
         $DesyncWu0 = new Stream(99, 65_535, 65_535, $H2R3cc2->Bodies, 0);
         $DesyncWu0->ended = true;
         $DesyncWu0->backlog = 'desync-wu0-99';
         $DesyncWu0->drained = time();
         $H2R3cc2->window = 0;
         $H2R3cc2->Streams[99] = $DesyncWu0;
         $wu0Desync = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 500));
         $H2R3cc2->decode($ConnR3cc2, $wu0Desync, strlen($wu0Desync));
         $wireDesyncWu0 = $drain($PeerR3cc2);
         $cc2DesyncWu0Ok = str_contains($wireDesyncWu0, 'desync-wu0-99')
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;
         $H2R3cc2->window = 65_535;

         // (4) Trailers HEADERS(99, END_STREAM) on an incomplete $opened === 0 &get-inserted stream
         $DesyncTrailer = new Stream(99, 65_535, 65_535, $H2R3cc2->Bodies, 0);
         $DesyncTrailer->ended = false;
         $DesyncTrailer->method = 'POST';
         $DesyncTrailer->target = '/desync-trailer';
         $DesyncTrailer->fields = ['host' => 'phase4c.test'];
         $H2R3cc2->Streams[99] = $DesyncTrailer;
         $trailerDesync = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            99,
            HPACK::encode([['x-trailer', 'ok']])
         );
         $stDesyncTrailer = $H2R3cc2->decode($ConnR3cc2, $trailerDesync, strlen($trailerDesync));
         $cc2DesyncTrailerOk = $stDesyncTrailer === States::Complete
            && $DesyncTrailer->ended === true
            && HTTP_Server_CLI::$Request->URI === '/desync-trailer'
            && $H2R3cc2->opened === 0
            && $ConnR3cc2->rejected === false;

         // (5) deny(99, 403) & expire() (incomplete + stalled) on $opened === 0 &get-inserted streams
         $H2R3cc2->outbox = '';
         $H2R3cc2->deny(99, 403);
         [$framesDesyncDeny] = $parseFrames($H2R3cc2->outbox);
         $H2R3cc2->outbox = '';
         $desyncDenyFields = (new HPACK(4096))->decode($framesDesyncDeny[0]['payload'] ?? '', 16_384) ?? [];
         $cc2DesyncDenyOk = count($framesDesyncDeny) === 1
            && ($framesDesyncDeny[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
            && ($framesDesyncDeny[0]['stream'] ?? 0) === 99
            && ($desyncDenyFields[0] ?? null) === [':status', '403']
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         $DesyncExpInc = new Stream(97, 65_535, 65_535, $H2R3cc2->Bodies, 1);
         $DesyncExpInc->ended = false;
         $H2R3cc2->Streams[97] = $DesyncExpInc;
         $expIncRan = $callExpire($H2R3cc2);
         [$framesExpInc] = $parseFrames($H2R3cc2->outbox);
         $H2R3cc2->outbox = '';
         $rstExpInc = strlen($framesExpInc[0]['payload'] ?? '') === 4 ? (unpack('N', $framesExpInc[0]['payload'])[1] ?? 0) : 0;
         $cc2DesyncExpIncOk = $expIncRan === true
            && ($framesExpInc[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && ($framesExpInc[0]['stream'] ?? 0) === 97
            && $rstExpInc === Errors::EnhanceYourCalm->value
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         $DesyncExpStall = new Stream(95, 0, 65_535, $H2R3cc2->Bodies, 0);
         $DesyncExpStall->ended = true;
         $DesyncExpStall->backlog = 'stalled-desync';
         $DesyncExpStall->drained = time() - TCP_Server_CLI::$maxWriteWallTime - 5;
         $H2R3cc2->Streams[95] = $DesyncExpStall;
         $expStallRan = $callExpire($H2R3cc2);
         [$framesExpStall] = $parseFrames($H2R3cc2->outbox);
         $H2R3cc2->outbox = '';
         $rstExpStall = strlen($framesExpStall[0]['payload'] ?? '') === 4 ? (unpack('N', $framesExpStall[0]['payload'])[1] ?? 0) : 0;
         $cc2DesyncExpStallOk = $expStallRan === true
            && ($framesExpStall[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && ($framesExpStall[0]['stream'] ?? 0) === 95
            && $rstExpStall === Errors::EnhanceYourCalm->value
            && $RawStreamsProp->getValue($H2R3cc2) === []
            && $H2R3cc2->opened === 0;

         $H2R3cc2->disconnect();
         $r2Results['r2Cc2StreamsOpenedAndUnderflow'] = $cc2OpenedOne
            && $cc2OweTrue
            && $cc2SettingsOk
            && $cc2WuOk
            && $cc2PumpOk
            && $cc2OvOk
            && $cc2RstOk
            && $cc2DesyncOweOk
            && $cc2DesyncSettingsOk
            && $cc2DesyncDrainOpenOk
            && $cc2DesyncDrainReadOk
            && $cc2DesyncWu0Ok
            && $cc2DesyncTrailerOk
            && $cc2DesyncDenyOk
            && $cc2DesyncExpIncOk
            && $cc2DesyncExpStallOk;

         // R2-CC-3: Inline nested HTTP/2 Response::defer() when $H2->Streams was cleared (Site 1)
         //          or stream Ownership closed before retain() (Site 2) cancels $Parent & skips outer seal/encode
         $OldMwR3 = SAPI::$Middlewares;
         $SealTracker = new class implements Middleware, Sealing {
            public bool $sealedInFiber = false;

            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Response $Out */
               $Out = $Next($Request, $Response);

               return $Out;
            }

            public function seal (Request $Request, Response $Response): void
            {
               $this->sealedInFiber = true;
            }
         };
         $TestMwR3 = new Middlewares;
         $TestMwR3->prepend($SealTracker);
         $parentCancelSite1 = false;
         $innerRanSite1 = false;
         $wireR3cc3a = '';
         $parentCancelSite2 = false;
         $innerRanSite2 = false;
         $wireR3cc3b = '';
         SAPI::$Middlewares = $TestMwR3;
         try {
            [$ConnR3cc3a, $SockR3cc3a, $PeerR3cc3a, $H2R3cc3a] = $newH2('10.43.9.22');
            $OrigStreamSite1 = null;
            SAPI::$Handler = static function (Request $Req, Response $Res) use (
               $H2R3cc3a, $ResponseCancelProp, &$parentCancelSite1, &$innerRanSite1, &$OrigStreamSite1
            ): Response {
               return $Res->defer(static function (Response $Outer) use (
                  $H2R3cc3a, $ResponseCancelProp, &$parentCancelSite1, &$innerRanSite1, &$OrigStreamSite1
               ): void {
                  $Parent = $ResponseCancelProp->getValue($Outer);
                  $OrigStreamSite1 = $H2R3cc3a->Streams[1] ?? null;
                  $H2R3cc3a->Streams = [];
                  $Outer->defer(static function (Response $Inner) use (&$innerRanSite1): void {
                     $innerRanSite1 = true;
                     $Inner(code: 200, body: 'must-not-run');
                  });
                  $parentCancelSite1 = $Parent instanceof Cancellation
                     && $Parent->cancelled === true
                     && $Parent->settled === true;
               });
            };
            fwrite($PeerR3cc3a, $headersFrame(1, 'GET', '/r2-cc3-site1', [], true));
            $ConnR3cc3a->reading($SockR3cc3a);
            $wireR3cc3a = $drain($PeerR3cc3a);
            if ($OrigStreamSite1 instanceof Stream) {
               $OrigStreamSite1->close();
            }
            $H2R3cc3a->disconnect();

            [$ConnR3cc3b, $SockR3cc3b, $PeerR3cc3b, $H2R3cc3b] = $newH2('10.43.9.23');
            $OrigStreamSite2 = null;
            SAPI::$Handler = static function (Request $Req, Response $Res) use (
               $H2R3cc3b, $ResponseCancelProp, $ResponseExchangeProp, &$parentCancelSite2, &$innerRanSite2, &$OrigStreamSite2
            ): Response {
               return $Res->defer(static function (Response $Outer) use (
                  $H2R3cc3b, $ResponseCancelProp, $ResponseExchangeProp, &$parentCancelSite2, &$innerRanSite2, &$OrigStreamSite2
               ): void {
                  $Parent = $ResponseCancelProp->getValue($Outer);
                  $OrigStreamSite2 = $H2R3cc3b->Streams[1] ?? null;
                  $ClosedStream = new Stream(1, 65_535, 65_535, $H2R3cc3b->Bodies, 0);
                  $ClosedStream->close();
                  $H2R3cc3b->Streams[1] = $ClosedStream;
                  $Outer->defer(static function (Response $Inner) use (&$innerRanSite2): void {
                     $innerRanSite2 = true;
                     $Inner(code: 200, body: 'must-not-run');
                  });
                  $OuterExchange = $ResponseExchangeProp->getValue($Outer);
                  $parentCancelSite2 = $Parent instanceof Cancellation
                     && $Parent->cancelled === true
                     && $Parent->settled === true
                     && $OuterExchange instanceof Exchange
                     && $OuterExchange->finished === true;
               });
            };
            fwrite($PeerR3cc3b, $headersFrame(1, 'GET', '/r2-cc3-site2', [], true));
            $ConnR3cc3b->reading($SockR3cc3b);
            $wireR3cc3b = $drain($PeerR3cc3b);
            if ($OrigStreamSite2 instanceof Stream) {
               $OrigStreamSite2->close();
            }
            $H2R3cc3b->disconnect();
         }
         finally {
            SAPI::$Middlewares = $OldMwR3;
         }

         $r2Results['r2Cc3InlineNestedDeferCancel'] = $parentCancelSite1
            && $innerRanSite1 === false
            && $wireR3cc3a === ''
            && $parentCancelSite2
            && $innerRanSite2 === false
            && $wireR3cc3b === ''
            && $SealTracker->sealedInFiber === false;
         $r2Results['r3Tp7PrePumpMaterialize'] = $r3Tp7PrePumpOk;

         yield new Assertion(
            description: '6R: Round 2 & Round 3 production regression proofs (R1-SEC-1, R1-CC-1/2/4, R2-SEC-1/2, R2-CC-1/2/3, R2-SEC-4, R3-TP-7)'
         )
            ->expect($r2Results)
            ->to->be([
               'r1Sec1BackpressuredDefer' => true,
               'r1Sec1SiblingDefer' => true,
               'r1Sec1RetainNullStream' => true,
               'r1Cc1WindowUpdate' => true,
               'r1Cc2SetHookAndCaps' => true,
               'r1Cc4CloneThrows' => true,
               'r1Cc5HeaderBuildReentrancy' => true,
               'r2Sec1EncoderDeferredMaterialize' => true,
               'r2Cc1ResolveOutboxAndBackpressure' => true,
               'r2Cc2StreamsOpenedAndUnderflow' => true,
               'r2Cc3InlineNestedDeferCancel' => true,
               'r3Tp7PrePumpMaterialize' => true,
            ])
            ->assert();

         // ==================================================================
         // (7) Virtual `&get + set` `$Streams` Live-Sync & 0 GC Roots / 0 GC Cycles Proof
         // ==================================================================
         [$Conn7, , , $H27] = $newH2('10.43.7.1');
         $S7a = new Stream(1, 65_535, 65_535, $H27->Bodies, 0);
         $S7b = new Stream(3, 65_535, 65_535, $H27->Bodies, 0);
         $S7c = new Stream(5, 65_535, 65_535, $H27->Bodies, 0);

         // Full external reassignment `$H2->Streams = [...]`
         $H27->Streams = [1 => $S7a];
         $aliasAfterAssign = ($RawStreamsProp->getValue($H27)[1] ?? null) === $S7a
            && count($RawStreamsProp->getValue($H27)) === 1;

         // External element add `$H2->Streams[$id] = ...`
         $H27->Streams[3] = $S7b;
         $aliasAfterAdd = ($RawStreamsProp->getValue($H27)[3] ?? null) === $S7b
            && count($RawStreamsProp->getValue($H27)) === 2;

         // External `unset($H2->Streams[$id])`
         unset($H27->Streams[1]);
         $aliasAfterUnset = isSet($RawStreamsProp->getValue($H27)[1]) === false
            && ($RawStreamsProp->getValue($H27)[3] ?? null) === $S7b
            && count($RawStreamsProp->getValue($H27)) === 1;

         // Internal clear via `disconnect()` clears BOTH `$RawStreams` and `$Streams` AND keeps live-sync
         $H27->disconnect();
         $clearedAfterDisconnect = $RawStreamsProp->getValue($H27) === []
            && $H27->Streams === [];
         $H27->Streams = [5 => $S7c];
         $aliasSurvivesDisconnect = ($RawStreamsProp->getValue($H27)[5] ?? null) === $S7c;
         $S7a->close();
         $S7c->close();
         $H27->Streams = [];

         // Internal clear via `fail()` clears BOTH AND keeps live-sync
         [$Conn7f, , , $H27f] = $newH2('10.43.7.2');
         $S7f1 = new Stream(1, 65_535, 65_535, $H27f->Bodies, 0);
         $S7f2 = new Stream(3, 65_535, 65_535, $H27f->Bodies, 0);
         $H27f->Streams = [1 => $S7f1];
         $callFail($H27f, $Conn7f, Errors::Internal, 'alias-fail');
         $clearedAfterFail = $RawStreamsProp->getValue($H27f) === []
            && $H27f->Streams === [];
         $H27f->Streams[3] = $S7f2;
         $aliasSurvivesFail = ($RawStreamsProp->getValue($H27f)[3] ?? null) === $S7f2;
         $S7f2->close();
         $H27f->Streams = [];

         // WeakReference 0-GC-cycle proof under `gc_disable()` (untouched WITHOUT disconnect + fresh + torn-down exercised instance)
         gc_disable();
         try {
            $UntouchedH2 = new Decoder_HTTP2;
            $UntouchedRef = WeakReference::create($UntouchedH2);
            unset($UntouchedH2);
            $untouchedFreedNoGC = $UntouchedRef->get() === null;

            $FreshH2 = new Decoder_HTTP2;
            $FreshStream = new Stream(1, 65_535, 65_535, $FreshH2->Bodies, 0);
            $FreshH2->Streams = [1 => $FreshStream];
            $FreshH2->disconnect();
            $FreshRef = WeakReference::create($FreshH2);
            unset($FreshStream, $FreshH2);
            $freshFreedNoGC = $FreshRef->get() === null;

            [$Conn7w, $Sock7w, $Peer7w, $H27w] = $newH2('10.43.7.3');
            SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'gc-check');
            fwrite(
               $Peer7w,
               $headersFrame(1, 'POST', '/gc-post', [], false)
               . $dataFrame(1, 'payload', true)
               . $headersFrame(3, 'GET', '/gc-get', [], true)
            );
            $Conn7w->reading($Sock7w);
            $drain($Peer7w);
            $H27w->disconnect();
            $Conn7w->Decoder = null;
            $Conn7w->decoded = null;
            $TornRef = WeakReference::create($H27w);
            unset($H27w);
            $tornFreedNoGC = $TornRef->get() === null;
         }
         finally {
            if ($gcWasEnabled) {
               gc_enable();
            }
         }

         // R1-TP-7 / R2-TP-1: 0 GC roots added and 0 GC cycles collected after constructing & dropping untouched Decoder_HTTP2
         gc_collect_cycles();
         $WarmRootH2 = new Decoder_HTTP2;
         unset($WarmRootH2);
         $rootsBeforeH2 = gc_status()['roots'];
         for ($i = 0; $i < 5; $i++) {
            $RootProbeH2 = new Decoder_HTTP2;
            unset($RootProbeH2);
         }
         $rootsDeltaH2 = gc_status()['roots'] - $rootsBeforeH2;
         $cyclesH2 = gc_collect_cycles();

         yield new Assertion(
            description: '7: Virtual &get+set $Streams stays live-synced over $RawStreams across assign/index/unset/disconnect()/fail(), frees untouched & exercised instances under gc_disable(), and leaves 0 GC roots / 0 GC cycles'
         )
            ->expect([
               'aliasAfterAssign' => $aliasAfterAssign,
               'aliasAfterAdd' => $aliasAfterAdd,
               'aliasAfterUnset' => $aliasAfterUnset,
               'clearedAfterDisconnect' => $clearedAfterDisconnect,
               'aliasSurvivesDisconnect' => $aliasSurvivesDisconnect,
               'clearedAfterFail' => $clearedAfterFail,
               'aliasSurvivesFail' => $aliasSurvivesFail,
               'untouchedFreedNoGC' => $untouchedFreedNoGC,
               'freshFreedNoGC' => $freshFreedNoGC,
               'tornFreedNoGC' => $tornFreedNoGC,
               'zeroGCRootsAndCycles' => $rootsDeltaH2 === 0 && $cyclesH2 === 0,
            ])
            ->to->be([
               'aliasAfterAssign' => true,
               'aliasAfterAdd' => true,
               'aliasAfterUnset' => true,
               'clearedAfterDisconnect' => true,
               'aliasSurvivesDisconnect' => true,
               'clearedAfterFail' => true,
               'aliasSurvivesFail' => true,
               'untouchedFreedNoGC' => true,
               'freshFreedNoGC' => true,
               'tornFreedNoGC' => true,
               'zeroGCRootsAndCycles' => true,
            ])
            ->assert();

         // ==================================================================
         // (8) Strict SemVer PATCH BC, 76 Backed Slots (1,280 B Bin), & $counters Bit Layout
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

         $streamsHooks = $StreamsProp->getHooks();
         $streamsHookOk = $StreamsProp->isVirtual() === true
            && $StreamsProp->isPublic() === true
            && array_keys($streamsHooks) === ['get', 'set']
            && $streamsHooks['get']->returnsReference() === true;

         // R1-TP-4: Exact bit positions, pairwise disjointness across ALL $counters constants, and Encoder_HTTP2 parity
         $decConst = static fn (string $name): int => (int) (new ReflectionClassConstant(Decoder_HTTP2::class, $name))->getValue();
         $encConst = static fn (string $name): int => (int) (new ReflectionClassConstant(Encoder_HTTP2::class, $name))->getValue();
         $emptyMask = $decConst('EMPTY_MASK');
         $retiredShift = $decConst('RETIRED_SHIFT');
         $retiredMask = $decConst('RETIRED_MASK');
         $decExact = $decConst('FLAG_EXACT');
         $decWatchDirty = $decConst('FLAG_WATCH_DIRTY');
         $decHasMore = $decConst('FLAG_HAS_MORE');
         $decReadMore = $decConst('FLAG_READ_MORE');
         $decPumping = $decConst('FLAG_PUMPING');
         $decMoreData = $decConst('FLAG_MORE_DATA');
         $decDrainFailed = $decConst('FLAG_DRAIN_FAILED');
         $masks = [
            $emptyMask,
            $retiredMask << $retiredShift,
            $decExact,
            $decWatchDirty,
            $decHasMore,
            $decReadMore,
            $decPumping,
            $decMoreData,
            $decDrainFailed,
         ];
         $usedBits = 0;
         $disjoint = true;
         foreach ($masks as $mask) {
            if ($mask === 0 || ($usedBits & $mask) !== 0) {
               $disjoint = false;
            }
            $usedBits |= $mask;
         }
         $flagParityOk = $disjoint
            && $emptyMask === 0xFFFF
            && $retiredShift === 16
            && $retiredMask === 0xFFFF_FFFF
            && $decExact === (1 << 48)
            && $decWatchDirty === (1 << 49)
            && $decHasMore === (1 << 50)
            && $decReadMore === (1 << 51)
            && $decPumping === (1 << 52)
            && $decMoreData === (1 << 53)
            && $decDrainFailed === (1 << 54)
            && $encConst('FLAG_EXACT') === $decExact
            && $encConst('FLAG_WATCH_DIRTY') === $decWatchDirty
            && $encConst('FLAG_HAS_MORE') === $decHasMore
            && $encConst('FLAG_DRAIN_FAILED') === $decDrainFailed;

         $newSymbols = [
            [Decoder_HTTP2::class, 'const', 'FLAG_PUMPING'],
            [Decoder_HTTP2::class, 'const', 'FLAG_MORE_DATA'],
            [Decoder_HTTP2::class, 'const', 'FLAG_DRAIN_FAILED'],
            [Decoder_HTTP2::class, 'property', 'syncStream'],
            [Decoder_HTTP2::class, 'property', 'syncMeta'],
            [Decoder_HTTP2::class, 'property', 'RawStreams'],
            [Decoder_HTTP2::class, 'property', 'buffersTotal'],
            [Decoder_HTTP2::class, 'method', 'materialize'],
            [Encoder_HTTP2::class, 'const', 'FLAG_DRAIN_FAILED'],
            [Encoder_HTTP2::class, 'property', 'SyncAdmit'],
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
         $noStreamsRef = (new ReflectionClass(Encoder_HTTP2::class))->hasProperty('StreamsRef') === false;

         yield new Assertion(
            description: '8: Decoder_HTTP2 stays at 76 backed instance slots (1,280 B Zend MM bin), $Streams is virtual &get+set, all $counters bits are exact & disjoint with Encoder_HTTP2 parity, StreamsRef is removed, and every new symbol is strictly private'
         )
            ->expect([
               'slotCount' => $slotCount,
               'zendBinOk' => $bytesPerObj <= 1_280,
               'streamsHookOk' => $streamsHookOk,
               'flagParityOk' => $flagParityOk,
               'noStreamsRef' => $noStreamsRef,
               'bcViolations' => $bcViolations,
            ])
            ->to->be([
               'slotCount' => 76,
               'zendBinOk' => true,
               'streamsHookOk' => true,
               'flagParityOk' => true,
               'noStreamsRef' => true,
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
         foreach ($TempFiles as $path) {
            @unlink($path);
         }
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // ...
            }
         }
         Timer::del();

         $SweeperProp->setValue(null, $OldSweeper);
         $SweepProp->setValue(null, $oldSweep);
         $LingeringProp->setValue(null, $OldLingering);
         $SupervisedProp->setValue(null, $OldSupervised);
         $CarryingProp->setValue(null, $OldCarrying);
         $SelectedProp->setValue(null, $OldSelected);
         $ResponsePoolProp->setValue(null, $OldResponsePool);
         $ResponseDeferralsProp->setValue(null, $oldDeferrals);
         $OwnershipScopesProp->setValue(null, $OldScopes);
         $OwnershipLiveProp->setValue(null, $oldLiveLifetimes);
         foreach ($SavedEncoder as $key => $val) {
            $EncoderRef->getProperty($key)->setValue(null, $val);
         }

         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         else if ($Collection !== null) {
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
         HTTP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         SAPI::$Handler = $OldHandler ?? static fn (): string => '';
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         SAPI::$production = $oldProduction;
         SAPI::$testIndexHeader = $oldTestIndex;
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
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
         SessionHandler::$instance = $OldSessionHandler;
         Logger::$Sinks = $OldLoggerSinks;
         Throwables::$reporters = $OldReporters;
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         Decoder_HTTP2::$streams = $oldMaxStreams;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         Decoder_HTTP2::$resets = $oldResets;
         Request::$allowedHosts = $oldAllowedHosts;
         if ($gcWasEnabled) {
            gc_enable();
         }
         Cache::flush();
         Buffers::reset();
         $BuffersEpochProp->setValue(null, $oldBuffersEpoch);
         $SapiKeyProp->setValue(null, $oldSapiKey);
      }
   }),
);
