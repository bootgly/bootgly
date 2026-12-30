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
use const PHP_INT_MAX;
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_fill;
use function chr;
use function count;
use function debug_zval_dump;
use function fclose;
use function file_put_contents;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function gc_status;
use function getenv;
use function hrtime;
use function implode;
use function ini_restore;
use function ini_set;
use function intdiv;
use function is_array;
use function is_resource;
use function max;
use function memory_get_usage;
use function ob_get_clean;
use function ob_start;
use function ord;
use function pack;
use function parse_str;
use function print_r;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function sprintf;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function unpack;
use function usleep;
use function var_dump;
use Closure;
use Generator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Debugging\Data\Throwables\Errors as ThrowablesErrors;
use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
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
use Bootgly\WPI\Modules\HTTP2\HPACK\Huffman;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * Phase 4D — Per-Connection 1-Slot HPACK Header-Block Memo,
 * 2nd-Sighting URI/Query Pre-Fill, Interleaved `watch()` Coalescing,
 * and Phase 4C Carry-Over Polishes:
 * - (1) HPACK Header-Block Memo hit/miss & parity across repeated GET/POST
 *   requests, 2nd-sighting URI/query/queries promotion (`<= 256 B`), `> 256 B`
 *   non-promotion, `Request::$base` override after pre-fill, flat-ASCII query
 *   parity & INI guards, and COW isolation across `$Request->shed()` and
 *   `x-bootgly-test` in `Environments::Test`;
 * - (2) HPACK generation invalidation on `insert()` (normal + overflow-clear),
 *   `store()` (incremental indexing normal + overflow-clear), `resize()`
 *   (direct + wire `0x20..0x3f` + 0-clear), and `$H2->HPACK = new HPACK`;
 * - (3) Security exclusions (never-indexed `0x10..0x1f`, non-allowlisted
 *   regular headers outside `HPACK::MEMOIZABLE` — literal, static-indexed, and
 *   dynamic-indexed, `> 512 B`, `> 24` fields, refused/invalid, trailers,
 *   circular priority, retired, closing, concurrency-refused), dynamic runtime
 *   config re-checks (`$list`, `$allowedHosts`, `$maxBodySize`,
 *   `$Connection->encrypted`), 4-channel `#[Secret]` dump redaction (Sighting
 *   #1 & promoted), teardown clear in `disconnect()`/`fail()`, wire-seeded
 *   worst-case heap `< 58,880 B` (`HPACKCapacity` unchanged, `> 3 KiB` margin),
 *   and `HPACK`/`Decoder_HTTP2` subclass bypass;
 * - (4) `FLAG_READ_MORE` coalescing: `N=16` interleaved
 *   `HEADERS(!ES)+DATA(ES)` pairs allocate `0` timers; trailing incomplete
 *   stream (`States::Incomplete`) and `[HEADERS(1,!ES), HEADERS(3,ES), PING]`
 *   (`States::Complete` with `$hasMore === true && $incompleteCount > 0`) arm
 *   `$H2->timer > 0` before returning; shorter deadlines reconcile immediately
 *   when a timer is already armed (tightened wall-time & parked
 *   `outputDeadlines`); same-read Trailers clears dirty with `0` timers;
 *   `FLAG_READ_MORE` is always cleared on exit;
 * - (5) Phase 4C carry-overs: `$Streams` set hook exact count, `Header`
 *   subclass `build()` re-entrant backpressure for `<= DATA_BATCH` &
 *   `> DATA_BATCH` and `Remote->frame` shrink `32768 → 16384`, and throwing
 *   `Response::reset()`, `Header::own()`, and `SAPI::boot()` materialize
 *   `$syncStream` before rethrow in BOTH `Encoder_` and `Encoder_Testing`;
 * - (6) Slot/bin verification (`HPACK` 11 slots / `256 B` bin with `Redactable`
 *   guard; `Decoder_HTTP2` 76 slots / `1,280 B` bin), strict PATCH BC, `0` GC
 *   roots delta & `0` GC cycles under `gc_disable()` (safe with
 *   `opcache.enable_cli=0` and `--coverage-driver=native`).
 */
return new Test(
   description: 'Phase 4D: HPACK header-block memo, 2nd-sighting URI/query pre-fill, interleaved watch() coalescing, Phase 4C carry-overs, and slot/GC bounds',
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
      $ThrowablesErrorsProp = new ReflectionProperty(ThrowablesErrors::class, 'errors');
      $oldThrowablesErrors = $ThrowablesErrorsProp->getValue(null);
      $oldConnections = Connections::$Connections;
      $oldIpConnections = Connections::$ipConnections;
      $oldMaxStreams = Decoder_HTTP2::$streams;
      $oldList = Decoder_HTTP2::$list;
      $oldWallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldResets = Decoder_HTTP2::$resets;
      $oldAllowedHosts = Request::$allowedHosts;
      $oldMaxBodySize = Request::$maxBodySize;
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

      $MemoBlockProp = new ReflectionProperty(Decoder_HTTP2::class, 'memoBlock');
      $MemoProp = new ReflectionProperty(Decoder_HTTP2::class, 'memo');
      $RawStreamsProp = new ReflectionProperty(Decoder_HTTP2::class, 'RawStreams');
      $SyncStreamProp = new ReflectionProperty(Decoder_HTTP2::class, 'syncStream');
      $CountersProp = new ReflectionProperty(Decoder_HTTP2::class, 'counters');
      $IncompleteCountProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteCount');
      $OutputDeadlinesProp = new ReflectionProperty(Decoder_HTTP2::class, 'outputDeadlines');
      $CheckedAuthorityProp = new ReflectionProperty(Decoder_HTTP2::class, 'checkedAuthority');
      $TimerProp = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
      $TimerDeadlineProp = new ReflectionProperty(Decoder_HTTP2::class, 'timerDeadline');
      $HPACKCapProp = new ReflectionProperty(Decoder_HTTP2::class, 'HPACKCapacity');
      $HPACKGenProp = new ReflectionProperty(HPACK::class, 'generation');
      $HPACKCodedProp = new ReflectionProperty(HPACK::class, 'coded');
      $HPACKClassifiedProp = new ReflectionProperty(HPACK::class, 'classified');
      $ReqURLProp = new ReflectionProperty(Request::class, '_URL');
      $ReqQueryProp = new ReflectionProperty(Request::class, '_query');
      $ReqQueriesProp = new ReflectionProperty(Request::class, '_queries');
      $SelectTimersProp = new ReflectionProperty(Select::class, 'Timers');
      $TimersIdProp = new ReflectionProperty(Timers::class, 'timer');

      $FLAG_EXACT = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_EXACT'))->getValue();
      $FLAG_WATCH_DIRTY = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_WATCH_DIRTY'))->getValue();
      $FLAG_READ_MORE = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_READ_MORE'))->getValue();

      $callFail = Closure::bind(
         static fn (Decoder_HTTP2 $D, Packages $P, Errors $Error, string $debug): States => $D->fail($P, $Error, $debug),
         null,
         Decoder_HTTP2::class
      );

      $Sockets = [];
      $Live = [];
      $TempFiles = [];
      $Select = null;
      $Collection = null;
      $portSeq = 56900;

      $open = static function (string $IP = '127.0.0.1', bool $encrypted = false) use (&$Sockets, &$Live, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Phase 4D test could not open UNIX socket pair.');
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

      $writeInt = static function (int $value, int $prefix, int $first): string {
         $mask = (1 << $prefix) - 1;
         if ($value < $mask) {
            return chr(($first | $value) & 0xFF);
         }
         $out = chr(($first | $mask) & 0xFF);
         $value -= $mask;
         while ($value >= 0x80) {
            $out .= chr(($value & 0x7F) | 0x80);
            $value >>= 7;
         }

         return $out . chr($value & 0xFF);
      };

      $writeStr = static function (string $s) use ($writeInt): string {
         return $writeInt(strlen($s), 7, 0x00) . $s;
      };

      $huffmanEncode = static function (string $plain): string {
         $coded = '';
         $buffer = 0;
         $bits = 0;
         for ($index = 0, $size = strlen($plain); $index < $size; $index++) {
            $symbol = ord($plain[$index]);
            $buffer = ($buffer << Huffman::LENGTHS[$symbol]) | Huffman::CODES[$symbol];
            $bits += Huffman::LENGTHS[$symbol];
            while ($bits >= 8) {
               $bits -= 8;
               $coded .= chr(($buffer >> $bits) & 0xff);
            }
            $buffer &= (1 << $bits) - 1;
         }
         if ($bits > 0) {
            $coded .= chr((($buffer << (8 - $bits)) | ((1 << (8 - $bits)) - 1)) & 0xff);
         }

         return $coded;
      };

      $headersFrame = static function (int $stream, string $method, string $path, array $extra = [], bool $endStream = true, string $scheme = 'http', string $authority = 'phase4d.test'): string {
         $list = [
            [':method', $method],
            [':scheme', $scheme],
            [':path', $path],
            [':authority', $authority],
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

      $newH2 = static function (string $IP = '127.0.0.1', bool $encrypted = false, null|Decoder_HTTP2 $Custom = null) use ($open, $drain): array {
         [$Conn, $Sock, $Peer] = $open($IP, $encrypted);
         $H2 = $Custom ?? new Decoder_HTTP2;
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
         Decoder_HTTP2::$list = 16_384;
         Decoder_HTTP2::$maxRequestWallTime = 300;
         Decoder_HTTP2::$resets = 64;
         Request::$allowedHosts = [];
         Request::$maxBodySize = 10 * 1024 * 1024;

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
         // (1) HPACK Header-Block Memo Hit/Miss, 2nd-Sighting Allocation &
         //     Pre-Fill, Anti-Thrash, Request::$base Toggling, Flat-ASCII
         //     Query Parity, & COW Isolation
         // ==================================================================
         [$Conn1, , , $H21] = $newH2('10.44.1.1');
         $extra10 = [
            ['accept', 'application/json'],
            ['accept-encoding', 'gzip, deflate'],
            ['accept-language', 'en-US'],
            ['cache-control', 'no-cache'],
            ['user-agent', 'bootgly-4d/1.0'],
            ['dnt', '1'],
            ['origin', 'http://phase4d.test'],
            ['pragma', 'no-cache'],
            ['sec-fetch-dest', 'empty'],
            ['sec-fetch-mode', 'cors'],
         ];
         $expectedFields1 = [
            'accept' => 'application/json',
            'accept-encoding' => 'gzip, deflate',
            'accept-language' => 'en-US',
            'cache-control' => 'no-cache',
            'user-agent' => 'bootgly-4d/1.0',
            'dnt' => '1',
            'origin' => 'http://phase4d.test',
            'pragma' => 'no-cache',
            'sec-fetch-dest' => 'empty',
            'sec-fetch-mode' => 'cors',
            'host' => 'phase4d.test',
         ];

         // 7 rotating URIs keep $memo === null throughout (anti-thrash: zero 12-slot allocations)
         $rotatingClean = true;
         for ($i = 0; $i < 7; $i++) {
            $sid = 1 + ($i * 2);
            $fRot = $headersFrame($sid, 'GET', "/rot/{$i}?k={$i}", $extra10, true);
            $stRot = $H21->decode($Conn1, $fRot, strlen($fRot));
            $ReqRot = HTTP_Server_CLI::$Request;
            if (
               $stRot !== States::Complete
               || $MemoProp->getValue($H21) !== null
               || $MemoBlockProp->getValue($H21) === ''
               || $ReqURLProp->getValue($ReqRot) !== null
            ) {
               $rotatingClean = false;
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'r'), 200, $ReqRot, [], $Conn1, $len);
         }

         // Build a cacheable block with a Huffman-coded `:path` literal without indexing
         // so Sighting #3 can prove HPACK::expand() is bypassed completely.
         $huffPath = $huffmanEncode('/baseline2?a=1&b=1');
         $huffBlock = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':authority', 'phase4d.test'],
         ])
            . "\x04" . $writeInt(strlen($huffPath), 7, 0x80) . $huffPath
            . HPACK::encode($extra10);
         $huffFrame = static fn (int $sid): string => Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $sid,
            $huffBlock
         );

         // 1st sighting (miss): records $memoBlock only, keeps $memo === null, Request NOT pre-filled
         $f1 = $huffFrame(15);
         $st1 = $H21->decode($Conn1, $f1, strlen($f1));
         $Req1 = HTTP_Server_CLI::$Request;
         $memo1 = $MemoProp->getValue($H21);
         $block1 = $MemoBlockProp->getValue($H21);
         $total1 = $H21->HPACK->total;
         $sight1Ok = $st1 === States::Complete
            && $block1 === $huffBlock
            && $memo1 === null
            && $ReqURLProp->getValue($Req1) === null
            && $ReqQueryProp->getValue($Req1) === null
            && $ReqQueriesProp->getValue($Req1) === null
            && $Req1->method === 'GET'
            && $Req1->URI === '/baseline2?a=1&b=1'
            && $Req1->scheme === 'http'
            && $Req1->host === 'phase4d.test'
            && $Req1->stream === 15
            && $Req1->Header->fields === $expectedFields1;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 's1'), 200, $Req1, [], $Conn1, $len);

         // 2nd consecutive identical sighting: promotes $memo + $URICache and primes Request immediately
         $f2 = $huffFrame(17);
         $st2 = $H21->decode($Conn1, $f2, strlen($f2));
         $Req2 = HTTP_Server_CLI::$Request;
         $memo2 = $MemoProp->getValue($H21);
         $sight2Ok = $st2 === States::Complete
            && is_array($memo2)
            && $memo2[9] === $total1
            && $memo2[11] === ['/baseline2', 'a=1&b=1', ['a' => '1', 'b' => '1']]
            && $ReqURLProp->getValue($Req2) === '/baseline2'
            && $ReqQueryProp->getValue($Req2) === 'a=1&b=1'
            && $ReqQueriesProp->getValue($Req2) === ['a' => '1', 'b' => '1']
            && $Req2->URL === '/baseline2'
            && $Req2->query === 'a=1&b=1'
            && $Req2->queries === ['a' => '1', 'b' => '1']
            && $Req2->Header->fields === $expectedFields1
            && $Req2->stream === 17;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 's2'), 200, $Req2, [], $Conn1, $len);

         // Intervening non-cacheable request (`authorization`) moves HPACK::$total without mutating table
         $fAuthIntervene = $headersFrame(19, 'GET', '/auth-intervene', [['authorization', 'Bearer tok-4d']], true);
         $H21->decode($Conn1, $fAuthIntervene, strlen($fAuthIntervene));
         $totalAuth = $H21->HPACK->total;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'a'), 200, HTTP_Server_CLI::$Request, [], $Conn1, $len);

         // 3rd sighting (memo hit): skips HPACK::expand() (sentinel in HPACK::$coded stays untouched),
         // restores HPACK::$total, and primes Request directly from $memo[11]
         $HPACKCodedProp->setValue($H21->HPACK, 'sentinel-expand-skip');
         $f3 = $huffFrame(21);
         $st3 = $H21->decode($Conn1, $f3, strlen($f3));
         $Req3 = HTTP_Server_CLI::$Request;
         $sight3Ok = $st3 === States::Complete
            && $totalAuth !== $total1
            && $H21->HPACK->total === $total1
            && $HPACKCodedProp->getValue($H21->HPACK) === 'sentinel-expand-skip'
            && $ReqURLProp->getValue($Req3) === '/baseline2'
            && $ReqQueryProp->getValue($Req3) === 'a=1&b=1'
            && $ReqQueriesProp->getValue($Req3) === ['a' => '1', 'b' => '1']
            && $Req3->method === 'GET'
            && $Req3->URI === '/baseline2?a=1&b=1'
            && $Req3->scheme === 'http'
            && $Req3->host === 'phase4d.test'
            && $Req3->Header->fields === $expectedFields1
            && $Req3->stream === 21;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 's3'), 200, $Req3, [], $Conn1, $len);

         // Long target (> 256 B, compressed block <= 512 B) promotes $memo on 2nd sighting but NEVER promotes $memo[11]
         $longTarget = '/long/' . str_repeat('a', 260) . '?k=1';
         $fLong1 = $headersFrame(23, 'GET', $longTarget, [], true);
         $H21->decode($Conn1, $fLong1, strlen($fLong1));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'l1'), 200, HTTP_Server_CLI::$Request, [], $Conn1, $len);
         $fLong2 = $headersFrame(25, 'GET', $longTarget, [], true);
         $H21->decode($Conn1, $fLong2, strlen($fLong2));
         $ReqLong2 = HTTP_Server_CLI::$Request;
         $memoLong = $MemoProp->getValue($H21);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'l2'), 200, $ReqLong2, [], $Conn1, $len);
         $fLong3 = $headersFrame(27, 'GET', $longTarget, [], true);
         $H21->decode($Conn1, $fLong3, strlen($fLong3));
         $ReqLong3 = HTTP_Server_CLI::$Request;
         $longNoPromoteOk = strlen($longTarget) > 256
            && is_array($memoLong)
            && $memoLong[4] === $longTarget
            && $memoLong[11] === null
            && $ReqURLProp->getValue($ReqLong2) === null
            && $ReqURLProp->getValue($ReqLong3) === null
            && $ReqLong3->URI === $longTarget;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'l3'), 200, $ReqLong3, [], $Conn1, $len);

         // Request::$URL base toggling ('' -> '/api' -> '' -> '/other' -> '/api') on BOTH
         // unprimed (1st sighting) and memo-prefilled (2nd/3rd sighting) Request without mutating $_URL
         $baseToggleUnprimedOk = false;
         $baseTogglePrimedOk = false;
         for ($s = 29; $s <= 33; $s += 2) {
            $fBase = $headersFrame($s, 'GET', '/api/items?p=2', [], true);
            $H21->decode($Conn1, $fBase, strlen($fBase));
            $ReqBase = HTTP_Server_CLI::$Request;
            if ($s === 29) {
               $unprimedBefore = $ReqURLProp->getValue($ReqBase) === null;
               $u0 = $ReqBase->URL;
               $ReqBase->base = '/api';
               $u1 = $ReqBase->URL;
               $ReqBase->base = '';
               $u2 = $ReqBase->URL;
               $ReqBase->base = '/other';
               $u3 = $ReqBase->URL;
               $ReqBase->base = '/api';
               $u4 = $ReqBase->URL;
               $baseToggleUnprimedOk = $unprimedBefore
                  && $u0 === '/api/items'
                  && $u1 === '/items'
                  && $u2 === '/api/items'
                  && $u3 === '/api/items'
                  && $u4 === '/items'
                  && $ReqURLProp->getValue($ReqBase) === '/api/items';
            }
            if ($s === 33) {
               $primedBefore = $ReqURLProp->getValue($ReqBase) === '/api/items';
               $p0 = $ReqBase->URL;
               $ReqBase->base = '/api';
               $p1 = $ReqBase->URL;
               $ReqBase->base = '';
               $p2 = $ReqBase->URL;
               $ReqBase->base = '/other';
               $p3 = $ReqBase->URL;
               $ReqBase->base = '/api';
               $p4 = $ReqBase->URL;
               $baseTogglePrimedOk = $primedBefore
                  && $p0 === '/api/items'
                  && $p1 === '/items'
                  && $p2 === '/api/items'
                  && $p3 === '/api/items'
                  && $p4 === '/items'
                  && $ReqURLProp->getValue($ReqBase) === '/api/items';
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'b'), 200, $ReqBase, [], $Conn1, $len);
         }

         // COW isolation on allowlisted memoized headers across $Request->shed()
         $cowOk = true;
         for ($i = 0; $i < 3; $i++) {
            $sid = 35 + ($i * 2);
            $fCow = $headersFrame($sid, 'GET', '/cow?x=9', [['accept', 'text/plain'], ['user-agent', 'cow/1']], true);
            $H21->decode($Conn1, $fCow, strlen($fCow));
            $ReqCow = HTTP_Server_CLI::$Request;
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'c'), 200, $ReqCow, [], $Conn1, $len);
            $ReqCow->shed();
            $memoAfterShed = $MemoProp->getValue($H21);
            if ($i === 0) {
               if ($memoAfterShed !== null) {
                  $cowOk = false;
               }
            }
            else if (
               is_array($memoAfterShed) === false
               || ($memoAfterShed[6]['accept'] ?? null) !== 'text/plain'
               || ($memoAfterShed[6]['user-agent'] ?? null) !== 'cow/1'
               || $memoAfterShed[11] !== ['/cow', 'x=9', ['x' => '9']]
            ) {
               $cowOk = false;
            }
         }

         // x-bootgly-test is excluded from $memo by allowlist, while SAPI::$testIndexHeader
         // and stripping remain identical in Environments::Test vs Environments::Production
         [$ConnIdx, , , $H2Idx] = $newH2('10.44.1.2');
         SAPI::$Environment = Environments::Test;
         $testIdxOk = true;
         for ($i = 0; $i < 2; $i++) {
            $sid = 1 + ($i * 2);
            SAPI::$testIndexHeader = null;
            $fIdx = $headersFrame($sid, 'GET', '/test-idx?x=9', [['x-bootgly-test', '7']], true);
            $H2Idx->decode($ConnIdx, $fIdx, strlen($fIdx));
            $ReqIdx = HTTP_Server_CLI::$Request;
            if (
               isSet($ReqIdx->Header->fields['x-bootgly-test'])
               || SAPI::$testIndexHeader !== 7
               || $MemoProp->getValue($H2Idx) !== null
               || $MemoBlockProp->getValue($H2Idx) !== ''
            ) {
               $testIdxOk = false;
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 't'), 200, $ReqIdx, [], $ConnIdx, $len);
         }
         SAPI::$Environment = Environments::Production;
         for ($i = 0; $i < 2; $i++) {
            $sid = 5 + ($i * 2);
            SAPI::$testIndexHeader = null;
            $fIdx = $headersFrame($sid, 'GET', '/test-idx?x=9', [['x-bootgly-test', '7']], true);
            $H2Idx->decode($ConnIdx, $fIdx, strlen($fIdx));
            $ReqIdx = HTTP_Server_CLI::$Request;
            if (
               ($ReqIdx->Header->fields['x-bootgly-test'] ?? null) !== '7'
               || SAPI::$testIndexHeader !== null
               || $MemoProp->getValue($H2Idx) !== null
               || $MemoBlockProp->getValue($H2Idx) !== ''
            ) {
               $testIdxOk = false;
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 't'), 200, $ReqIdx, [], $ConnIdx, $len);
         }
         SAPI::$testIndexHeader = null;
         $H2Idx->disconnect();

         // Repeated POST (!END_STREAM) with allowlisted headers promotes on 2nd, hits on 3rd, keeps $memo[11] === null
         $postParityOk = true;
         for ($i = 0; $i < 3; $i++) {
            $sid = 41 + ($i * 2);
            $fPostH = $headersFrame($sid, 'POST', '/submit?k=v', [['content-length', '5'], ['content-type', 'text/plain']], false);
            $stH = $H21->decode($Conn1, $fPostH, strlen($fPostH));
            $S = $RawStreamsProp->getValue($H21)[$sid] ?? null;
            if (
               $i === 2
               && ($S === null || $S->scheme !== 'http' || $S->authority !== 'phase4d.test')
            ) {
               $postParityOk = false;
            }
            $stD = $H21->decode($Conn1, $dataFrame($sid, 'hello', true), strlen($dataFrame($sid, 'hello', true)));
            $ReqP = HTTP_Server_CLI::$Request;
            $memoPost = $MemoProp->getValue($H21);
            if (
               $stH !== States::Incomplete
               || $stD !== States::Complete
               || $ReqP->method !== 'POST'
               || $ReqP->URI !== '/submit?k=v'
               || $ReqP->Body->raw !== 'hello'
               || ($ReqP->Header->fields['content-type'] ?? null) !== 'text/plain'
               || ($i === 0 && $memoPost !== null)
               || ($i >= 1 && (is_array($memoPost) === false || $memoPost[11] !== null))
            ) {
               $postParityOk = false;
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'p'), 200, $ReqP, [], $Conn1, $len);
         }

         // Flat-ASCII query parser parity against parse_str()
         $flatCases = [
            'simple' => ['a=1&b=2', true],
            'eightKeys' => ['k1=1&k2=2&k3=3&k4=4&k5=5&k6=6&k7=7&k8=8', true],
            'nineKeys' => ['k1=1&k2=2&k3=3&k4=4&k5=5&k6=6&k7=7&k8=8&k9=9', false],
            'edgeForms' => ['flag&a=1=2&=skip&0=zero', true],
            'emptyPairs' => ['&a=1&&b=2&', true],
            'percent' => ['a=hello%20world', false],
            'plus' => ['a=1+2', false],
            'dot' => ['a.b=1', false],
            'openBracket' => ['a[0]=1', false],
            'openBracketOnly' => ['a[0=1', false],
            'closeBracket' => ['a]=1', false],
            'space' => ['a b=1', false],
         ];
         $flatParityOk = true;
         $flatSid = 49;
         foreach ($flatCases as [$qStr, $expectPromoted]) {
            $expectedQ = [];
            parse_str($qStr, $expectedQ);
            $ReqFlat = null;
            for ($rep = 0; $rep < 2; $rep++) {
               $fFlat = $headersFrame($flatSid, 'GET', "/flat?{$qStr}", [], true);
               $flatSid += 2;
               $H21->decode($Conn1, $fFlat, strlen($fFlat));
               $ReqFlat = HTTP_Server_CLI::$Request;
               $len = null;
               Encoder_HTTP2::frame(new Response(code: 200, body: 'q'), 200, $ReqFlat, [], $Conn1, $len);
            }
            $memoFlat = $MemoProp->getValue($H21);
            $cachedQ = is_array($memoFlat) && is_array($memoFlat[11]) ? $memoFlat[11][2] : false;
            if (
               ($expectPromoted && $cachedQ !== $expectedQ)
               || ($expectPromoted === false && $cachedQ !== null)
               || $ReqFlat->query !== $qStr
               || $ReqFlat->queries !== $expectedQ
            ) {
               $flatParityOk = false;
            }
         }
         $H21->disconnect();

         // INI guards: arg_separator.input !== '&' and max_input_vars < 8 disqualify flat parsing ($URICache[2] === null)
         $iniScript = <<<'PHP'
            $boot = getenv('BOOTGLY_4D_AUTOBOOT');
            if (is_string($boot) === false || $boot === '') {
               exit(2);
            }
            require $boot;
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               exit(3);
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Conn = new Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection($Pair[0], '127.0.0.1', 56998, 0, false);
            $H2 = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
            $Conn->Decoder = $H2;
            $Conn->decoded = $H2;
            $pre = Bootgly\WPI\Modules\HTTP2::PREFACE . Bootgly\WPI\Modules\HTTP2\Frame::pack(Bootgly\WPI\Modules\HTTP2::FRAME_SETTINGS, 0, 0, '');
            $H2->decode($Conn, $pre, strlen($pre));
            $H2->outbox = '';
            $block = Bootgly\WPI\Modules\HTTP2\HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/flat?a=1&b=2'],
               [':authority', 'phase4d.test'],
            ]);
            $Res = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Response(code: 200, body: 'q');
            foreach ([1, 3] as $sid) {
               $frame = Bootgly\WPI\Modules\HTTP2\Frame::pack(
                  Bootgly\WPI\Modules\HTTP2::FRAME_HEADERS,
                  Bootgly\WPI\Modules\HTTP2::FLAG_END_HEADERS | Bootgly\WPI\Modules\HTTP2::FLAG_END_STREAM,
                  $sid,
                  $block
               );
               $H2->decode($Conn, $frame, strlen($frame));
               $len = null;
               Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2::frame($Res, 200, Bootgly\WPI\Nodes\HTTP_Server_CLI::$Request, [], $Conn, $len);
            }
            $memo = (new ReflectionProperty(Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2::class, 'memo'))->getValue($H2);
            $uriCache = is_array($memo) ? ($memo[11] ?? null) : null;
            $expected = [];
            parse_str('a=1&b=2', $expected);
            $ok = is_array($uriCache)
               && $uriCache[0] === '/flat'
               && $uriCache[1] === 'a=1&b=2'
               && $uriCache[2] === null
               && Bootgly\WPI\Nodes\HTTP_Server_CLI::$Request->queries === $expected;
            $H2->disconnect();
            fclose($Pair[0]);
            fclose($Pair[1]);
            echo $ok ? "INI_GUARD_OK\n" : "INI_GUARD_FAIL\n";
            PHP;
         $iniGuardsOk = true;
         $iniEnv = getenv();
         $iniEnv['BOOTGLY_4D_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         foreach (['arg_separator.input=&;', 'max_input_vars=7'] as $iniFlag) {
            $Pipes = [];
            $Process = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-d', $iniFlag, '-r', $iniScript],
               [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
               $Pipes,
               BOOTGLY_ROOT_BASE,
               $iniEnv
            );
            if (is_resource($Process) === false) {
               $iniGuardsOk = false;
               continue;
            }
            $out = '';
            $exit = -1;
            try {
               stream_set_blocking($Pipes[1], false);
               $deadlineIni = hrtime(true) + 15_000_000_000;
               do {
                  $out .= (string) stream_get_contents($Pipes[1]);
                  $status = proc_get_status($Process);
                  if ($status['running'] === false) {
                     break;
                  }
                  usleep(10_000);
               }
               while (hrtime(true) < $deadlineIni);
               if ($status['running']) {
                  proc_terminate($Process, SIGKILL);
               }
               $out .= (string) stream_get_contents($Pipes[1]);
            }
            finally {
               if (is_resource($Pipes[1])) {
                  fclose($Pipes[1]);
               }
               $exit = proc_close($Process);
            }
            if ($exit !== 0 || str_contains($out, 'INI_GUARD_OK') === false) {
               $iniGuardsOk = false;
            }
         }

         yield new Assertion(
            description: '1: HPACK memo anti-thrash (1st sighting & 7 rotating URIs), 2nd-sighting promotion, 3rd-sighting expand() skip, Request::$base toggling, COW isolation, x-bootgly-test allowlist exclusion, POST parity, flat-ASCII query parser parity, and INI guards hold'
         )
            ->expect([
               'rotatingClean' => $rotatingClean,
               'sight1' => $sight1Ok,
               'sight2' => $sight2Ok,
               'sight3' => $sight3Ok,
               'longNoPromote' => $longNoPromoteOk,
               'baseToggleUnprimed' => $baseToggleUnprimedOk,
               'baseTogglePrimed' => $baseTogglePrimedOk,
               'cowIsolation' => $cowOk,
               'testIdxExcluded' => $testIdxOk,
               'postParity' => $postParityOk,
               'flatParity' => $flatParityOk,
               'iniGuards' => $iniGuardsOk,
            ])
            ->to->be([
               'rotatingClean' => true,
               'sight1' => true,
               'sight2' => true,
               'sight3' => true,
               'longNoPromote' => true,
               'baseToggleUnprimed' => true,
               'baseTogglePrimed' => true,
               'cowIsolation' => true,
               'testIdxExcluded' => true,
               'postParity' => true,
               'flatParity' => true,
               'iniGuards' => true,
            ])
            ->assert();

         // ==================================================================
         // (2) HPACK Generation Invalidation (insert, store, resize, swap)
         // ==================================================================
         $invResults = [];

         // 2a: insert() normal + overflow-clear via HPACK::decode()
         [$Conn2a, , , $H22a] = $newH2('10.44.2.1');
         for ($s = 1; $s <= 3; $s += 2) {
            $fSeed = $headersFrame($s, 'GET', '/inv-seed', [], true);
            $H22a->decode($Conn2a, $fSeed, strlen($fSeed));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2a, $len);
         }
         $gen0 = (int) $HPACKGenProp->getValue($H22a->HPACK);
         // Incremental indexing via decode() -> insert() normal
         $incNormal = "\x40" . $writeStr('x-ins') . $writeStr('v1');
         $H22a->HPACK->decode($incNormal, PHP_INT_MAX);
         $gen1 = (int) $HPACKGenProp->getValue($H22a->HPACK);
         // Next resolve with non-cacheable request sees stale memo and evicts it
         $fEvict1 = $headersFrame(5, 'GET', '/inv-evict', [['authorization', 'Bearer x']], true);
         $H22a->decode($Conn2a, $fEvict1, strlen($fEvict1));
         $evictedAfterInsert = $MemoProp->getValue($H22a) === null && $MemoBlockProp->getValue($H22a) === '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2a, $len);
         // Re-seed (2 sightings) then overflow-clear insert() (> $maximum)
         for ($s = 7; $s <= 9; $s += 2) {
            $H22a->decode($Conn2a, $headersFrame($s, 'GET', '/inv-seed', [], true), strlen($headersFrame($s, 'GET', '/inv-seed', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2a, $len);
         }
         $incOverflow = "\x40" . $writeStr('x-big') . $writeStr(str_repeat('Z', 4_100));
         $H22a->HPACK->decode($incOverflow, PHP_INT_MAX);
         $gen2 = (int) $HPACKGenProp->getValue($H22a->HPACK);
         $H22a->decode($Conn2a, $headersFrame(11, 'GET', '/inv-evict2', [['authorization', 'Bearer y']], true), strlen($headersFrame(11, 'GET', '/inv-evict2', [['authorization', 'Bearer y']], true)));
         $evictedAfterInsertOverflow = $MemoProp->getValue($H22a) === null && $MemoBlockProp->getValue($H22a) === '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2a, $len);
         $invResults['insert'] = $gen0 === 0
            && $gen1 === 1
            && $gen2 === 2
            && $evictedAfterInsert
            && $evictedAfterInsertOverflow;
         $H22a->disconnect();

         // 2b: store() via wire incremental indexing (0x40..0x7f) — normal & overflow-clear
         [$Conn2b, , , $H22b] = $newH2('10.44.2.2');
         for ($s = 1; $s <= 3; $s += 2) {
            $H22b->decode($Conn2b, $headersFrame($s, 'GET', '/store-seed', [], true), strlen($headersFrame($s, 'GET', '/store-seed', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2b, $len);
         }
         $basePseudo = HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/store-inc'], [':authority', 'phase4d.test']]);
         $wireStoreNorm = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            5,
            $basePseudo . "\x40" . $writeStr('x-dyn') . $writeStr('hello')
         );
         $H22b->decode($Conn2b, $wireStoreNorm, strlen($wireStoreNorm));
         $genStore1 = (int) $HPACKGenProp->getValue($H22b->HPACK);
         $evictedStore1 = $MemoProp->getValue($H22b) === null && $MemoBlockProp->getValue($H22b) === '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2b, $len);
         // Re-seed (2 sightings) then overflow-clear via store() (> 4096 B)
         for ($s = 7; $s <= 9; $s += 2) {
            $H22b->decode($Conn2b, $headersFrame($s, 'GET', '/store-seed', [], true), strlen($headersFrame($s, 'GET', '/store-seed', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2b, $len);
         }
         $wireStoreOver = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            11,
            $basePseudo . "\x40" . $writeStr('x-huge') . $writeStr(str_repeat('H', 4_100))
         );
         $H22b->decode($Conn2b, $wireStoreOver, strlen($wireStoreOver));
         $genStore2 = (int) $HPACKGenProp->getValue($H22b->HPACK);
         $evictedStore2 = $MemoProp->getValue($H22b) === null && $MemoBlockProp->getValue($H22b) === '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2b, $len);
         $invResults['store'] = $genStore1 === 1 && $evictedStore1 && $genStore2 === 2 && $evictedStore2;
         $H22b->disconnect();

         // 2c: resize() direct + wire table-size update (0x20..0x3f, including 0-clear)
         [$Conn2c, , , $H22c] = $newH2('10.44.2.3');
         for ($s = 1; $s <= 3; $s += 2) {
            $H22c->decode($Conn2c, $headersFrame($s, 'GET', '/res-seed', [], true), strlen($headersFrame($s, 'GET', '/res-seed', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2c, $len);
         }
         // Direct resize(2048)
         $H22c->HPACK->resize(2048);
         $genRes1 = (int) $HPACKGenProp->getValue($H22c->HPACK);
         // 1st repeat detects stale gen=0, evicts old memo, records block ($memo === null)
         $H22c->decode($Conn2c, $headersFrame(5, 'GET', '/res-seed', [], true), strlen($headersFrame(5, 'GET', '/res-seed', [], true)));
         $evictedAfterDirectResize = $MemoProp->getValue($H22c) === null && $MemoBlockProp->getValue($H22c) !== '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2c, $len);
         // 2nd repeat promotes fresh memo at gen=1
         $H22c->decode($Conn2c, $headersFrame(7, 'GET', '/res-seed', [], true), strlen($headersFrame(7, 'GET', '/res-seed', [], true)));
         $memoAfterDirectResize = $MemoProp->getValue($H22c);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2c, $len);
         // Wire table-size update 0x20 (size = 0) at start of block -> bumps gen & evicts stale memo immediately
         $wireSizeUpdate = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            9,
            "\x20" . HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/res-wire'], [':authority', 'phase4d.test']])
         );
         $H22c->decode($Conn2c, $wireSizeUpdate, strlen($wireSizeUpdate));
         $genRes2 = (int) $HPACKGenProp->getValue($H22c->HPACK);
         $evictedWireResize = $MemoProp->getValue($H22c) === null && $MemoBlockProp->getValue($H22c) === '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2c, $len);
         $invResults['resize'] = $genRes1 === 1
            && $evictedAfterDirectResize
            && is_array($memoAfterDirectResize)
            && $memoAfterDirectResize[0] === 1
            && is_array($memoAfterDirectResize[11])
            && $genRes2 === 2
            && $evictedWireResize;
         $H22c->disconnect();

         // 2d: Swapping $H2->HPACK = new HPACK($H2->Local->table) invalidates even with generation === 0
         [$Conn2d, , , $H22d] = $newH2('10.44.2.4');
         for ($s = 1; $s <= 3; $s += 2) {
            $H22d->decode($Conn2d, $headersFrame($s, 'GET', '/swap-seed', [], true), strlen($headersFrame($s, 'GET', '/swap-seed', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2d, $len);
         }
         $hadPromotedBeforeSwap = ($MemoProp->getValue($H22d)[11] ?? null) !== null;
         $FreshHPACK = new HPACK($H22d->Local->table);
         $H22d->HPACK = $FreshHPACK;
         // 1st repeat detects $memo[10] !== $FreshHPACK, evicts old memo, records block ($memo === null)
         $H22d->decode($Conn2d, $headersFrame(5, 'GET', '/swap-seed', [], true), strlen($headersFrame(5, 'GET', '/swap-seed', [], true)));
         $evictedAfterSwap = $MemoProp->getValue($H22d) === null && $MemoBlockProp->getValue($H22d) !== '';
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2d, $len);
         // 2nd repeat promotes fresh memo bound to $FreshHPACK
         $H22d->decode($Conn2d, $headersFrame(7, 'GET', '/swap-seed', [], true), strlen($headersFrame(7, 'GET', '/swap-seed', [], true)));
         $memoAfterSwap = $MemoProp->getValue($H22d);
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn2d, $len);
         $invResults['swap'] = $hadPromotedBeforeSwap
            && $evictedAfterSwap
            && is_array($memoAfterSwap)
            && $memoAfterSwap[10] === $FreshHPACK
            && is_array($memoAfterSwap[11]);
         $H22d->disconnect();

         yield new Assertion(
            description: '2: HPACK generation invalidates and evicts stale memo across insert() (normal/overflow), store() (normal/overflow), resize() (direct/wire 0x20), and $H2->HPACK object swap'
         )
            ->expect($invResults)
            ->to->be([
               'insert' => true,
               'store' => true,
               'resize' => true,
               'swap' => true,
            ])
            ->assert();

         // ==================================================================
         // (3) Security Exclusions, Allowlist, Hot-Memo Bypass Guards,
         //     Dynamic Runtime Re-Checks, Redaction, DoS Containment,
         //     Worst-Case Heap Budget (< 58,880 B), & Subclass Eviction
         // ==================================================================
         $secResults = [];

         // 3a: Allowlist & protocol exclusions — 2x each must keep $memo === null && $memoBlock === ''
         [$Conn3a, , , $H23a] = $newH2('10.44.3.1');
         $stdPseudo = HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/excl'], [':authority', 'phase4d.test']]);
         $exclSid = 1;
         $exclHeaderCases = [
            ['x-api-key', 'key-4d'],
            ['x-access-code', 'code-4d'],
            ['x-csrf-token', 'csrf-4d'],
            ['referer', 'http://origin.test/secret?t=1'],
            ['authorization', 'Bearer abc'],
            ['cookie', 'sid=xyz'],
            ['proxy-authorization', 'Basic dXNlcjpwYXNz'],
            ['x-bootgly-test', '3'],
         ];
         $exclusionsClean = true;
         foreach ($exclHeaderCases as $hdr) {
            for ($rep = 0; $rep < 2; $rep++) {
               $wireExcl = $headersFrame($exclSid, 'GET', '/excl', [$hdr], true);
               $exclSid += 2;
               $stEx = $H23a->decode($Conn3a, $wireExcl, strlen($wireExcl));
               if ($stEx === States::Complete) {
                  $len = null;
                  Encoder_HTTP2::frame(new Response(code: 200, body: 'e'), 200, HTTP_Server_CLI::$Request, [], $Conn3a, $len);
               }
               $H23a->outbox = '';
               if ($MemoProp->getValue($H23a) !== null || $MemoBlockProp->getValue($H23a) !== '') {
                  $exclusionsClean = false;
               }
            }
         }
         // Static-indexed ($byte >= 0x80) unmemoizable headers (authorization=23, cookie=32, referer=51)
         // sent 2x each must keep $memo === null && $memoBlock === ''
         foreach ([23, 32, 51] as $staticIdx) {
            for ($rep = 0; $rep < 2; $rep++) {
               $wireStatic = Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                  $exclSid,
                  $stdPseudo . chr(0x80 | $staticIdx)
               );
               $exclSid += 2;
               $stEx = $H23a->decode($Conn3a, $wireStatic, strlen($wireStatic));
               if ($stEx === States::Complete) {
                  $len = null;
                  Encoder_HTTP2::frame(new Response(code: 200, body: 'e'), 200, HTTP_Server_CLI::$Request, [], $Conn3a, $len);
               }
               $H23a->outbox = '';
               if (
                  $stEx !== States::Complete
                  || $MemoProp->getValue($H23a) !== null
                  || $MemoBlockProp->getValue($H23a) !== ''
               ) {
                  $exclusionsClean = false;
               }
            }
         }
         // Dynamic-indexed ($byte >= 0x80 | 62) unmemoizable header:
         // stream 1 indexes x-api-key: key-4d via 0x40; streams 3 & 5 reference it via chr(0x80 | 62)
         [$Conn3di, , , $H23di] = $newH2('10.44.3.13');
         $wireDynIdx1 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            $stdPseudo . "\x40" . $writeStr('x-api-key') . $writeStr('key-4d')
         );
         $stDi1 = $H23di->decode($Conn3di, $wireDynIdx1, strlen($wireDynIdx1));
         $ReqDi1 = HTTP_Server_CLI::$Request;
         if (
            $stDi1 !== States::Complete
            || ($ReqDi1->Header->fields['x-api-key'] ?? null) !== 'key-4d'
            || $MemoProp->getValue($H23di) !== null
            || $MemoBlockProp->getValue($H23di) !== ''
         ) {
            $exclusionsClean = false;
         }
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'd'), 200, $ReqDi1, [], $Conn3di, $len);
         foreach ([3, 5] as $diSid) {
            $wireDynRef = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               $diSid,
               $stdPseudo . chr(0x80 | 62)
            );
            $stDiRef = $H23di->decode($Conn3di, $wireDynRef, strlen($wireDynRef));
            $ReqDiRef = HTTP_Server_CLI::$Request;
            if (
               $stDiRef !== States::Complete
               || ($ReqDiRef->Header->fields['x-api-key'] ?? null) !== 'key-4d'
               || $MemoProp->getValue($H23di) !== null
               || $MemoBlockProp->getValue($H23di) !== ''
            ) {
               $exclusionsClean = false;
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'd'), 200, $ReqDiRef, [], $Conn3di, $len);
         }
         $H23di->disconnect();

         $exclBlocks = [
            // Never-indexed literal (0x10..0x1f) with allowlisted name
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $exclSid, $stdPseudo . "\x10" . $writeStr('user-agent') . $writeStr('s')),
            // > 512 B compressed block (allowlisted header)
            $headersFrame($exclSid + 2, 'GET', '/excl', [['user-agent', str_repeat('P', 520)]], true),
            // > 24 fields (25 fields, allowlisted header, compact <= 512 B)
            $headersFrame($exclSid + 4, 'GET', '/excl', array_fill(0, 21, ['accept', '1']), true),
            // Refused method (TRACE -> 501)
            $headersFrame($exclSid + 6, 'TRACE', '/excl', [], true),
            // Bad host (userinfo -> 400)
            $headersFrame($exclSid + 8, 'GET', '/excl', [], true, 'http', 'user@phase4d.test'),
            // Invalid CL > 0 on END_STREAM
            $headersFrame($exclSid + 10, 'POST', '/excl', [['content-length', '5']], true),
            // Circular priority (self-dependency)
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM | HTTP2::FLAG_PRIORITY, $exclSid + 12, pack('NC', $exclSid + 12, 0) . $stdPseudo),
         ];
         foreach ($exclBlocks as $wireExcl) {
            $stEx = $H23a->decode($Conn3a, $wireExcl, strlen($wireExcl));
            if ($stEx === States::Complete) {
               $len = null;
               Encoder_HTTP2::frame(new Response(code: 200, body: 'e'), 200, HTTP_Server_CLI::$Request, [], $Conn3a, $len);
            }
            $H23a->outbox = '';
            if ($MemoProp->getValue($H23a) !== null || $MemoBlockProp->getValue($H23a) !== '') {
               $exclusionsClean = false;
            }
         }

         // Standard allowlisted MEMOIZABLE headers + te: trailers populate $memo on 2nd sighting and hit on 3rd
         $allowHeaders = [
            ['accept', '*/*'],
            ['accept-encoding', 'gzip, deflate'],
            ['user-agent', 'bootgly-allow/1'],
            ['cache-control', 'max-age=0'],
            ['sec-fetch-mode', 'navigate'],
            ['te', 'trailers'],
         ];
         $allowSid = $exclSid + 14;
         $allowlistedOk = true;
         for ($rep = 0; $rep < 3; $rep++) {
            $fAllow = $headersFrame($allowSid, 'GET', '/allow-ok?k=1', $allowHeaders, true);
            $allowSid += 2;
            $stAllow = $H23a->decode($Conn3a, $fAllow, strlen($fAllow));
            $ReqAllow = HTTP_Server_CLI::$Request;
            $memoAllow = $MemoProp->getValue($H23a);
            if ($rep === 0 && ($memoAllow !== null || $MemoBlockProp->getValue($H23a) === '')) {
               $allowlistedOk = false;
            }
            if (
               $rep >= 1
               && (
                  $stAllow !== States::Complete
                  || is_array($memoAllow) === false
                  || $ReqURLProp->getValue($ReqAllow) !== '/allow-ok'
                  || ($ReqAllow->Header->fields['te'] ?? null) !== 'trailers'
               )
            ) {
               $allowlistedOk = false;
            }
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'a'), 200, $ReqAllow, [], $Conn3a, $len);
         }

         // Trailers never populate $memo
         [$Conn3tr, , , $H23tr] = $newH2('10.44.3.2');
         $H23tr->decode($Conn3tr, $headersFrame(1, 'POST', '/tr', [['authorization', 'Bearer skip']], false), strlen($headersFrame(1, 'POST', '/tr', [['authorization', 'Bearer skip']], false)));
         $H23tr->decode($Conn3tr, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([['accept', '1']])), strlen(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([['accept', '1']]))));
         $trailersExcluded = $MemoProp->getValue($H23tr) === null && $MemoBlockProp->getValue($H23tr) === '';
         $H23tr->disconnect();

         // Retired, closing, and concurrency-refused streams never populate $memo
         [$Conn3ret, , , $H23ret] = $newH2('10.44.3.3');
         $H23ret->retire();
         $H23ret->decode($Conn3ret, $headersFrame(1, 'GET', '/ret', [], true), strlen($headersFrame(1, 'GET', '/ret', [], true)));
         $retiredExcluded = $MemoProp->getValue($H23ret) === null && $MemoBlockProp->getValue($H23ret) === '';
         $H23ret->disconnect();

         [$Conn3cls, , , $H23cls] = $newH2('10.44.3.4');
         $H23cls->closing = true;
         $H23cls->decode($Conn3cls, $headersFrame(1, 'GET', '/cls', [], true), strlen($headersFrame(1, 'GET', '/cls', [], true)));
         $closingExcluded = $MemoProp->getValue($H23cls) === null && $MemoBlockProp->getValue($H23cls) === '';
         $H23cls->disconnect();

         [$Conn3cap, , , $H23cap] = $newH2('10.44.3.5');
         $H23cap->opened = Decoder_HTTP2::$streams;
         $H23cap->decode($Conn3cap, $headersFrame(1, 'GET', '/cap', [], true), strlen($headersFrame(1, 'GET', '/cap', [], true)));
         $concurrencyExcluded = $MemoProp->getValue($H23cap) === null && $MemoBlockProp->getValue($H23cap) === '';
         $H23cap->disconnect();
         $H23a->disconnect();

         $secResults['exclusions'] = $exclusionsClean
            && $allowlistedOk
            && $trailersExcluded
            && $retiredExcluded
            && $closingExcluded
            && $concurrencyExcluded;

         // 3b: Hot-memo bypass guards — warm $memo !== null with 2 identical requests,
         //     then send exact $block === $this->memoBlock under all 5 bypass conditions
         $hotBypassBlock = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/hot-bypass'],
            [':authority', 'phase4d.test'],
            ['accept', '*/*'],
         ]);
         $warmHotMemo = static function (string $IP) use ($newH2, $hotBypassBlock, $MemoProp, $MemoBlockProp, $drain): array {
            [$Conn, $Sock, $Peer, $H2] = $newH2($IP);
            for ($s = 1; $s <= 3; $s += 2) {
               $fr = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $s, $hotBypassBlock);
               $H2->decode($Conn, $fr, strlen($fr));
               $len = null;
               Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $Conn, $len);
            }
            $H2->outbox = '';
            $drain($Peer);
            $warmed = is_array($MemoProp->getValue($H2)) && $MemoBlockProp->getValue($H2) === $hotBypassBlock;

            return [$Conn, $Sock, $Peer, $H2, $warmed];
         };

         // (i) circular priority with exact $block
         [$Cbp1, , $Pbp1, $Hbp1, $wBp1] = $warmHotMemo('10.44.3.20');
         $fBpCirc = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM | HTTP2::FLAG_PRIORITY, 5, pack('NC', 5, 0) . $hotBypassBlock);
         $stBpCirc = $Hbp1->decode($Cbp1, $fBpCirc, strlen($fBpCirc));
         [$frBpCirc] = $parseFrames($drain($Pbp1));
         $bpCircularOk = $wBp1
            && $stBpCirc === States::Incomplete
            && ($frBpCirc[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($frBpCirc[0]['payload'] ?? '') === 4
            && (unpack('N', $frBpCirc[0]['payload'])[1] ?? 0) === Errors::Protocol->value;
         $Hbp1->disconnect();

         // (ii) trailing (open stream 1 with !ES, warm $memo on 3 & 5, send trailers on 1 with exact $block)
         [$Cbp2, , $Pbp2, $Hbp2] = $newH2('10.44.3.21');
         $Hbp2->decode($Cbp2, $headersFrame(1, 'POST', '/open-tr', [['authorization', 'Bearer x']], false), strlen($headersFrame(1, 'POST', '/open-tr', [['authorization', 'Bearer x']], false)));
         for ($s = 3; $s <= 5; $s += 2) {
            $fr = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $s, $hotBypassBlock);
            $Hbp2->decode($Cbp2, $fr, strlen($fr));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'w'), 200, HTTP_Server_CLI::$Request, [], $Cbp2, $len);
         }
         $Hbp2->outbox = '';
         $drain($Pbp2);
         $wBp2 = is_array($MemoProp->getValue($Hbp2)) && $MemoBlockProp->getValue($Hbp2) === $hotBypassBlock;
         $fBpTrail = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $hotBypassBlock);
         $stBpTrail = $Hbp2->decode($Cbp2, $fBpTrail, strlen($fBpTrail));
         [$frBpTrail] = $parseFrames($drain($Pbp2));
         $bpTrailingOk = $wBp2
            && $stBpTrail === States::Incomplete
            && (int) $SyncStreamProp->getValue($Hbp2) === 0
            && ($frBpTrail[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($frBpTrail[0]['payload'] ?? '') === 4
            && (unpack('N', $frBpTrail[0]['payload'])[1] ?? 0) === Errors::Protocol->value;
         $Hbp2->disconnect();

         // (iii) retired with exact $block ($last stays frozen), both normal retire() and retired independent of closing
         [$Cbp3, , $Pbp3, $Hbp3, $wBp3] = $warmHotMemo('10.44.3.22');
         $Hbp3->retire();
         $drain($Pbp3);
         $lastBeforeRet = $Hbp3->last;
         $fBpRet = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $hotBypassBlock);
         $stBpRet = $Hbp3->decode($Cbp3, $fBpRet, strlen($fBpRet));
         [$frBpRet] = $parseFrames($drain($Pbp3));
         // Sub-check: $retired === true independent of $closing === false on hot memo
         $hotStillBeforeRetInd = is_array($MemoProp->getValue($Hbp3)) && $MemoBlockProp->getValue($Hbp3) === $hotBypassBlock;
         $Hbp3->closing = false;
         $fBpRetInd = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $hotBypassBlock);
         $stBpRetInd = $Hbp3->decode($Cbp3, $fBpRetInd, strlen($fBpRetInd));
         [$frBpRetInd] = $parseFrames($drain($Pbp3));
         $bpRetiredOk = $wBp3
            && $stBpRet === States::Incomplete
            && $Hbp3->last === $lastBeforeRet
            && ($frBpRet[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($frBpRet[0]['payload'] ?? '') === 4
            && (unpack('N', $frBpRet[0]['payload'])[1] ?? 0) === Errors::RefusedStream->value
            && $hotStillBeforeRetInd
            && $stBpRetInd === States::Incomplete
            && $Hbp3->last === $lastBeforeRet
            && ($frBpRetInd[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($frBpRetInd[0]['payload'] ?? '') === 4
            && (unpack('N', $frBpRetInd[0]['payload'])[1] ?? 0) === Errors::RefusedStream->value;
         $Hbp3->disconnect();

         // (iv) closing with exact $block
         [$Cbp4, , $Pbp4, $Hbp4, $wBp4] = $warmHotMemo('10.44.3.23');
         $Hbp4->closing = true;
         $fBpCls = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $hotBypassBlock);
         $stBpCls = $Hbp4->decode($Cbp4, $fBpCls, strlen($fBpCls));
         [$frBpCls] = $parseFrames($drain($Pbp4));
         $bpClosingOk = $wBp4
            && $stBpCls === States::Incomplete
            && ($frBpCls[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($frBpCls[0]['payload'] ?? '') === 4
            && (unpack('N', $frBpCls[0]['payload'])[1] ?? 0) === Errors::RefusedStream->value;
         $Hbp4->disconnect();

         // (v) concurrency cap (opened >= static::$streams) with exact $block ($opened unchanged)
         [$Cbp5, , $Pbp5, $Hbp5, $wBp5] = $warmHotMemo('10.44.3.24');
         $Hbp5->opened = Decoder_HTTP2::$streams;
         $fBpCap = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $hotBypassBlock);
         $stBpCap = $Hbp5->decode($Cbp5, $fBpCap, strlen($fBpCap));
         [$frBpCap] = $parseFrames($drain($Pbp5));
         $bpCapOk = $wBp5
            && $stBpCap === States::Incomplete
            && $Hbp5->opened === Decoder_HTTP2::$streams
            && ($frBpCap[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($frBpCap[0]['payload'] ?? '') === 4
            && (unpack('N', $frBpCap[0]['payload'])[1] ?? 0) === Errors::RefusedStream->value;
         $Hbp5->disconnect();

         $secResults['hotBypassGuards'] = $bpCircularOk
            && $bpTrailingOk
            && $bpRetiredOk
            && $bpClosingOk
            && $bpCapOk;

         // 3c: Dynamic runtime config changes between identical requests on a hot memo +
         //     valid POST CL:5 (!ES) warmed 2x followed by invalid POST CL:5 (ES) same block
         [$Conn3d, , $Peer3d, $H23d] = $newH2('10.44.3.6');
         for ($s = 1; $s <= 3; $s += 2) {
            $hotPost = $headersFrame($s, 'POST', '/hot-cfg', [['content-length', '100']], false);
            $H23d->decode($Conn3d, $hotPost, strlen($hotPost));
            $H23d->decode($Conn3d, $dataFrame($s, str_repeat('a', 100), true), strlen($dataFrame($s, str_repeat('a', 100), true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $Conn3d, $len);
         }
         $drain($Peer3d);
         $hotListSize = (int) ($MemoProp->getValue($H23d)[9] ?? 0);

         // (i) Request::$allowedHosts tightened -> 400
         Request::$allowedHosts = ['other.test'];
         $H23d->outbox = '';
         $stHost = $H23d->decode($Conn3d, $headersFrame(5, 'POST', '/hot-cfg', [['content-length', '100']], false), strlen($headersFrame(5, 'POST', '/hot-cfg', [['content-length', '100']], false)));
         $wireHost = $drain($Peer3d);
         [$framesHost] = $parseFrames($wireHost);
         $hostHead = (new HPACK(4096))->decode($framesHost[0]['payload'] ?? '', 16_384) ?? [];
         $dynAllowedHostsOk = $stHost === States::Incomplete && ($hostHead[0] ?? null) === [':status', '400'];
         Request::$allowedHosts = [];

         // (ii) Request::$maxBodySize lowered -> 413
         Request::$maxBodySize = 50;
         $H23d->outbox = '';
         $stBody = $H23d->decode($Conn3d, $headersFrame(7, 'POST', '/hot-cfg', [['content-length', '100']], false), strlen($headersFrame(7, 'POST', '/hot-cfg', [['content-length', '100']], false)));
         $wireBody = $drain($Peer3d);
         [$framesBody] = $parseFrames($wireBody);
         $bodyHead = (new HPACK(4096))->decode($framesBody[0]['payload'] ?? '', 16_384) ?? [];
         $dynMaxBodyOk = $stBody === States::Incomplete && ($bodyHead[0] ?? null) === [':status', '413'];
         Request::$maxBodySize = 10 * 1024 * 1024;

         // (iii) $Connection->encrypted flipped false -> true -> RST_STREAM(PROTOCOL_ERROR)
         $Conn3d->encrypted = true;
         $H23d->outbox = '';
         $stEnc = $H23d->decode($Conn3d, $headersFrame(9, 'POST', '/hot-cfg', [['content-length', '100']], false), strlen($headersFrame(9, 'POST', '/hot-cfg', [['content-length', '100']], false)));
         $wireEnc = $drain($Peer3d);
         [$framesEnc] = $parseFrames($wireEnc);
         $rstEnc = strlen($framesEnc[0]['payload'] ?? '') === 4 ? (unpack('N', $framesEnc[0]['payload'])[1] ?? 0) : 0;
         $dynEncryptedOk = $stEnc === States::Incomplete
            && ($framesEnc[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && $rstEnc === Errors::Protocol->value;
         $Conn3d->encrypted = false;

         // (iv) Decoder_HTTP2::$list lowered below $memo[9] -> 431 on stream 11, connection survives (H2-1 / RFC 9113 §10.5.1)
         Decoder_HTTP2::$list = max(1, $hotListSize - 1);
         $H23d->outbox = '';
         $stList = $H23d->decode($Conn3d, $headersFrame(11, 'POST', '/hot-cfg', [['content-length', '100']], false), strlen($headersFrame(11, 'POST', '/hot-cfg', [['content-length', '100']], false)));
         Decoder_HTTP2::$list = 16_384;
         $wireList = $drain($Peer3d);
         [$framesList] = $parseFrames($wireList);
         $listHead = (new HPACK(4096))->decode($framesList[0]['payload'] ?? '', 16_384) ?? [];
         $dynListOk = $stList === States::Incomplete
            && $Conn3d->rejected === false
            && ($listHead[0] ?? null) === [':status', '431'];
         $H23d->disconnect();

         // (v) Valid POST CL:5 (!ES) + DATA(ES) warmed 2x, then invalid POST CL:5 (ES) same block
         [$ConnCl, , $PeerCl, $H2Cl] = $newH2('10.44.3.25');
         for ($s = 1; $s <= 3; $s += 2) {
            $fPost5 = $headersFrame($s, 'POST', '/cl-five?a=1', [['content-length', '5']], false);
            $H2Cl->decode($ConnCl, $fPost5, strlen($fPost5));
            $H2Cl->decode($ConnCl, $dataFrame($s, 'hello', true), strlen($dataFrame($s, 'hello', true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'ok'), 200, HTTP_Server_CLI::$Request, [], $ConnCl, $len);
         }
         $drain($PeerCl);
         $memoClBefore = $MemoProp->getValue($H2Cl);
         $fInvalidEs = $headersFrame(5, 'POST', '/cl-five?a=1', [['content-length', '5']], true);
         $stInvalidEs = $H2Cl->decode($ConnCl, $fInvalidEs, strlen($fInvalidEs));
         [$framesInvalidEs] = $parseFrames($drain($PeerCl));
         $memoClAfter = $MemoProp->getValue($H2Cl);
         $postEsRejectOk = is_array($memoClBefore)
            && $memoClBefore[11] === null
            && $stInvalidEs === States::Incomplete
            && ($framesInvalidEs[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
            && strlen($framesInvalidEs[0]['payload'] ?? '') === 4
            && (unpack('N', $framesInvalidEs[0]['payload'])[1] ?? 0) === Errors::Protocol->value
            && is_array($memoClAfter)
            && $memoClAfter[11] === null;
         $H2Cl->disconnect();

         $secResults['dynamicReChecks'] = $dynAllowedHostsOk
            && $dynMaxBodyOk
            && $dynEncryptedOk
            && $dynListOk
            && $postEsRejectOk;

         // 3d: 4-channel #[Secret] redaction right after Sighting #1 ($memo === null && $memoBlock !== '')
         //     and after Sighting #2 (promoted $memo) + disconnect() & fail() clear
         [$Conn3r, , , $H23r] = $newH2('10.44.3.7');
         $marker = 'SYNTH-PHASE4D-MEMO-MARKER-1.156';
         $Dumper = new Dumper('plain');
         $Dumper->depth = 32;
         $Dumper->strings = 1_000_000;
         $Dumper->items = 10_000;
         $Channels = [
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

         // Sighting #1: $memo === null && $memoBlock !== ''
         $fRed1 = $headersFrame(1, 'GET', "/redact?m={$marker}", [['user-agent', "bootgly-{$marker}"]], true);
         $H23r->decode($Conn3r, $fRed1, strlen($fRed1));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'r'), 200, HTTP_Server_CLI::$Request, [], $Conn3r, $len);
         $block1BeforeDump = $MemoBlockProp->getValue($H23r);
         $redactionSight1Ok = $MemoProp->getValue($H23r) === null
            && $block1BeforeDump !== ''
            && str_contains($block1BeforeDump, $marker);
         foreach ($Channels as $Channel) {
            $out = $Channel($H23r);
            if (str_contains($out, $marker) || str_contains($out, Secret::MASK) === false) {
               $redactionSight1Ok = false;
            }
         }
         $unchangedSight1 = $MemoProp->getValue($H23r) === null
            && $MemoBlockProp->getValue($H23r) === $block1BeforeDump;

         // Sighting #2: promoted $memo !== null && $memoBlock !== ''
         $fRed2 = $headersFrame(3, 'GET', "/redact?m={$marker}", [['user-agent', "bootgly-{$marker}"]], true);
         $H23r->decode($Conn3r, $fRed2, strlen($fRed2));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'r'), 200, HTTP_Server_CLI::$Request, [], $Conn3r, $len);
         $memoBeforeDump = $MemoProp->getValue($H23r);
         $blockBeforeDump = $MemoBlockProp->getValue($H23r);
         $redactionOk = $redactionSight1Ok
            && $unchangedSight1
            && str_contains($blockBeforeDump, $marker)
            && is_array($memoBeforeDump)
            && is_array($memoBeforeDump[11]);
         foreach ($Channels as $Channel) {
            $out = $Channel($H23r);
            if (str_contains($out, $marker) || str_contains($out, Secret::MASK) === false) {
               $redactionOk = false;
            }
         }
         $unchangedByDump = $MemoProp->getValue($H23r) === $memoBeforeDump
            && $MemoBlockProp->getValue($H23r) === $blockBeforeDump;
         $H23r->disconnect();
         $clearedOnDisconnect = $MemoProp->getValue($H23r) === null && $MemoBlockProp->getValue($H23r) === '';

         [$Conn3f, , , $H23f] = $newH2('10.44.3.8');
         for ($s = 1; $s <= 3; $s += 2) {
            $H23f->decode($Conn3f, $headersFrame($s, 'GET', '/fail-clear', [], true), strlen($headersFrame($s, 'GET', '/fail-clear', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 'f'), 200, HTTP_Server_CLI::$Request, [], $Conn3f, $len);
         }
         $hadBeforeFail = $MemoProp->getValue($H23f) !== null;
         $callFail($H23f, $Conn3f, Errors::Internal, 'clear-memo');
         $clearedOnFail = $hadBeforeFail && $MemoProp->getValue($H23f) === null && $MemoBlockProp->getValue($H23f) === '';
         $secResults['redactionAndClear'] = $redactionOk && $unchangedByDump && $clearedOnDisconnect && $clearedOnFail;

         // 3e: Worker-crash DoS containment via full Connection::reading()
         //     (2x & 3x pipelined 65-deep nested bracket queries: raw [], <= 256 B %5B%5D mix, and > 256 B %5B%5D)
         //     Force display_errors=0 because PHP suppresses parse_str()'s max_input_nesting_level warning when display_errors is on
         $prevDisplayErrors = ini_set('display_errors', '0');
         try {
            $dosContainedOk = true;
            $dosTargets = [
               ['/?a' . str_repeat('[]', 65) . '=1', true],
               ['/?a' . str_repeat('%5B%5D', 30) . str_repeat('[]', 35) . '=1', true],
               ['/?a' . str_repeat('%5B%5D', 65) . '=1', false],
            ];
            foreach ($dosTargets as $dIdx => [$dosPath, $expectUriCache]) {
               foreach ([2, 3] as $reps) {
                  [$ConnDos, $SockDos, $PeerDos, $H2Dos] = $newH2("10.44.3." . (30 + ($dIdx * 4) + $reps));
                  $hitsDos = 0;
                  SAPI::$Handler = static function (Request $Req, Response $Res) use (&$hitsDos): Response {
                     $hitsDos++;

                     return $Res(code: 200, body: 'static-ok');
                  };
                  $pipeWire = '';
                  for ($r = 0; $r < $reps; $r++) {
                     $pipeWire .= $headersFrame(1 + ($r * 2), 'GET', $dosPath, [], true);
                  }
                  fwrite($PeerDos, $pipeWire);
                  $threwDos = false;
                  try {
                     $ConnDos->reading($SockDos);
                  }
                  catch (Throwable) {
                     $threwDos = true;
                  }
                  [$framesDos, $exactDos] = $parseFrames($drain($PeerDos));
                  $status200s = 0;
                  $RespHpack = new HPACK(4096);
                  foreach ($framesDos as $fr) {
                     if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                        $decH = $RespHpack->decode($fr['payload'], 16_384) ?? [];
                        if (($decH[0] ?? null) === [':status', '200']) {
                           $status200s++;
                        }
                     }
                  }
                  $memoDos = $MemoProp->getValue($H2Dos);
                  $uriCacheOk = $expectUriCache
                     ? (is_array($memoDos) && is_array($memoDos[11]) && $memoDos[11][2] === null)
                     : (is_array($memoDos) && $memoDos[11] === null);
                  if (
                     $threwDos
                     || $ConnDos->rejected
                     || $exactDos === false
                     || $hitsDos !== $reps
                     || $status200s !== $reps
                     || $uriCacheOk === false
                     || ((int) $CountersProp->getValue($H2Dos) & $FLAG_READ_MORE) !== 0
                  ) {
                     $dosContainedOk = false;
                  }
                  $H2Dos->disconnect();
               }
            }
            // A route that explicitly reads $Request->queries gets a contained HTTP 500 inside Encoder_
            [$ConnDos500, $SockDos500, $PeerDos500, $H2Dos500] = $newH2('10.44.3.48');
            SAPI::$Handler = static function (Request $Req, Response $Res): Response {
               $q = $Req->queries;

               return $Res(code: 200, body: (string) count($q));
            };
            $pipe500 = $headersFrame(1, 'GET', $dosTargets[0][0], [], true)
               . $headersFrame(3, 'GET', $dosTargets[0][0], [], true);
            fwrite($PeerDos500, $pipe500);
            $threw500 = false;
            try {
               $ConnDos500->reading($SockDos500);
            }
            catch (Throwable) {
               $threw500 = true;
            }
            [$frames500, $exact500] = $parseFrames($drain($PeerDos500));
            $status500s = 0;
            $RespHpack500 = new HPACK(4096);
            foreach ($frames500 as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $decH = $RespHpack500->decode($fr['payload'], 16_384) ?? [];
                  if (($decH[0] ?? null) === [':status', '500']) {
                     $status500s++;
                  }
               }
            }
            if ($threw500 || $ConnDos500->rejected || $exact500 === false || $status500s !== 2) {
               $dosContainedOk = false;
            }
            $H2Dos500->disconnect();
            $secResults['dosContainment'] = $dosContainedOk;
         }
         finally {
            if ($prevDisplayErrors !== false) {
               ini_set('display_errors', $prevDisplayErrors);
            }
            else {
               ini_restore('display_errors');
            }
         }

         // 3f: Wire-seeded worst-case idle heap budget (< 58,880 B):
         //     (a) 254 B adversarial 65-key + 36-nested query ($URICache[2] === null);
         //     (b) Wire-seeded dynamic table (8x(0+0) + >4096 B overflow clear + 129x(0+0) +
         //         112x(2+2)+2x(0+0) + 126 B Huffman :path + 255 B authority) + 2x 512 B Huffman
         //         block with 10x2 duplicated allowlisted headers and 256 B 8-key target (> 3 KiB margin)
         $advKeys = [];
         for ($c = ord('a'); $c <= ord('z'); $c++) {
            $advKeys[] = chr($c);
         }
         for ($c = ord('A'); $c <= ord('Z'); $c++) {
            $advKeys[] = chr($c);
         }
         for ($c = ord('0'); $c <= ord('9'); $c++) {
            $advKeys[] = chr($c);
         }
         $advKeys[] = 'k0';
         $advKeys[] = 'k1' . str_repeat('x', 11);
         $advTarget = '/?' . implode('&', $advKeys) . '&z' . str_repeat('[a]', 36) . '=1';

         $writeHuff = static function (string $plain) use ($huffmanEncode, $writeInt): string {
            $coded = $huffmanEncode($plain);

            return $writeInt(strlen($coded), 7, 0x80) . $coded;
         };
         $auth255 = str_repeat('a', 63) . '.' . str_repeat('a', 63) . '.' . str_repeat('a', 63) . '.' . str_repeat('a', 63);
         $huff126 = $huffmanEncode('/' . str_repeat('a', 200));
         $dyn112 = '';
         for ($i = 0; $i < 112; $i++) {
            $dn = chr(97 + intdiv($i, 26)) . chr(97 + ($i % 26));
            $dv = chr(65 + intdiv($i, 26)) . chr(65 + ($i % 26));
            $dyn112 .= "\x40" . $writeStr($dn) . $writeStr($dv);
         }
         $wireSeedOverflow = str_repeat("\x40\x00\x00", 8)
            . "\x40" . $writeStr('x') . $writeStr(str_repeat('z', 4_100));
         $wireSeedDyn = str_repeat("\x40\x00\x00", 129)
            . $dyn112
            . str_repeat("\x40\x00\x00", 2);
         $wireSeedPathAuth = "\x82\x86"
            . "\x01" . $writeHuff($auth255)
            . "\x04" . chr(0x80 | strlen($huff126)) . $huff126;

         $flatPairs = [];
         for ($i = 1; $i <= 7; $i++) {
            $flatPairs[] = "a{$i}=" . str_repeat('a', 28);
         }
         $flatPairs[] = 'a8=' . str_repeat('a', 27);
         $worstTarget = '/?' . implode('&', $flatPairs);
         $dupAllowIdx = [15, 16, 17, 19, 24, 31, 35, 37, 39, 40];
         $worstBlock = "\x82\x86"
            . "\x01" . $writeHuff($auth255)
            . "\x04" . $writeHuff($worstTarget);
         foreach ($dupAllowIdx as $k => $idx) {
            $vLen = $k < 9 ? 9 : 8;
            for ($d = 0; $d < 2; $d++) {
               $worstBlock .= $writeInt($idx, 4, 0x00) . $writeHuff(str_repeat('a', $vLen));
            }
         }
         $ResWorst = new Response(code: 200, body: 'w');

         // Warm code paths first so native coverage tables don't skew heap delta
         [$ConnWarmW, , , $H2WarmW] = $newH2('10.44.3.9');
         foreach ([1 => $wireSeedOverflow, 3 => $wireSeedDyn] as $sid => $sb) {
            $H2WarmW->decode($ConnWarmW, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $sb), 9 + strlen($sb));
            $H2WarmW->outbox = '';
         }
         $H2WarmW->decode($ConnWarmW, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $wireSeedPathAuth), 9 + strlen($wireSeedPathAuth));
         $len = null;
         Encoder_HTTP2::frame($ResWorst, 200, HTTP_Server_CLI::$Request, [], $ConnWarmW, $len);
         for ($s = 7; $s <= 9; $s += 2) {
            $H2WarmW->decode($ConnWarmW, $headersFrame($s, 'GET', $advTarget, [], true), strlen($headersFrame($s, 'GET', $advTarget, [], true)));
            $len = null;
            Encoder_HTTP2::frame($ResWorst, 200, HTTP_Server_CLI::$Request, [], $ConnWarmW, $len);
         }
         for ($s = 11; $s <= 13; $s += 2) {
            $H2WarmW->decode($ConnWarmW, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $s, $worstBlock), 9 + strlen($worstBlock));
            $len = null;
            Encoder_HTTP2::frame($ResWorst, 200, HTTP_Server_CLI::$Request, [], $ConnWarmW, $len);
         }
         $H2WarmW->disconnect();

         // (a) Adversarial 254 B 65-key + 36-nested query idle heap
         [$ConnAdvMem, , , $H2AdvMem] = $newH2('10.44.3.41');
         HTTP_Server_CLI::$Request = new Request;
         gc_collect_cycles();
         $memBeforeAdv = memory_get_usage(false);
         for ($s = 1; $s <= 3; $s += 2) {
            $H2AdvMem->decode($ConnAdvMem, $headersFrame($s, 'GET', $advTarget, [], true), strlen($headersFrame($s, 'GET', $advTarget, [], true)));
            $len = null;
            Encoder_HTTP2::frame($ResWorst, 200, HTTP_Server_CLI::$Request, [], $ConnAdvMem, $len);
         }
         HTTP_Server_CLI::$Request = new Request;
         $memDeltaAdv = memory_get_usage(false) - $memBeforeAdv;
         $memoAdv = $MemoProp->getValue($H2AdvMem);
         $advHeapOk = strlen($advTarget) === 254
            && is_array($memoAdv)
            && is_array($memoAdv[11])
            && $memoAdv[11][2] === null
            && $memDeltaAdv < (int) $HPACKCapProp->getValue($H2AdvMem);
         $H2AdvMem->disconnect();

         // (b) Wire-seeded worst-case idle heap: full 114-entry 256-bucket classified dynamic table +
         //     126 B Huffman :path + 255 B authority + 2x 512 B Huffman block (10x2 duplicated headers + 256 B 8-key target)
         [$ConnMem, , , $H2Mem] = $newH2('10.44.3.10');
         HTTP_Server_CLI::$Request = new Request;
         gc_collect_cycles();
         $memBeforeWorst = memory_get_usage(false);
         foreach ([1 => $wireSeedOverflow, 3 => $wireSeedDyn] as $sid => $sb) {
            $H2Mem->decode($ConnMem, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $sb), 9 + strlen($sb));
            $H2Mem->outbox = '';
         }
         $H2Mem->decode($ConnMem, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $wireSeedPathAuth), 9 + strlen($wireSeedPathAuth));
         $len = null;
         Encoder_HTTP2::frame($ResWorst, 200, HTTP_Server_CLI::$Request, [], $ConnMem, $len);
         for ($s = 7; $s <= 9; $s += 2) {
            $H2Mem->decode($ConnMem, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $s, $worstBlock), 9 + strlen($worstBlock));
            $len = null;
            Encoder_HTTP2::frame($ResWorst, 200, HTTP_Server_CLI::$Request, [], $ConnMem, $len);
         }
         HTTP_Server_CLI::$Request = new Request;
         $memDeltaWorst = memory_get_usage(false) - $memBeforeWorst;
         $hpackCap = (int) $HPACKCapProp->getValue($H2Mem);
         $memoWorst = $MemoProp->getValue($H2Mem);
         $classifiedWorst = $HPACKClassifiedProp->getValue($H2Mem->HPACK);
         $secResults['heapBudget'] = $advHeapOk
            && $hpackCap === 58_880
            && strlen($huff126) === 126
            && strlen($auth255) === 255
            && strlen($worstTarget) === 256
            && strlen($worstBlock) === 512
            && is_array($classifiedWorst)
            && count($classifiedWorst) === 114
            && strlen((string) $HPACKCodedProp->getValue($H2Mem->HPACK)) === 126
            && strlen((string) $CheckedAuthorityProp->getValue($H2Mem)) === 255
            && is_array($memoWorst)
            && count($memoWorst[6]) === 11
            && is_array($memoWorst[6]['accept'] ?? null)
            && count($memoWorst[6]['accept']) === 2
            && is_array($memoWorst[11])
            && is_array($memoWorst[11][2])
            && count($memoWorst[11][2]) === 8
            && $memDeltaWorst < ($hpackCap - 3_072);
         $H2Mem->disconnect();

         // 3g: Hot-memo eviction on HPACK subclass swap (BOTH same-block AND different-block)
         //     + Decoder_HTTP2 subclass bypass
         [$ConnSubH1, , , $H2SubH1] = $newH2('10.44.3.11');
         for ($s = 1; $s <= 3; $s += 2) {
            $H2SubH1->decode($ConnSubH1, $headersFrame($s, 'GET', '/sub-hpack', [], true), strlen($headersFrame($s, 'GET', '/sub-hpack', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 's'), 200, HTTP_Server_CLI::$Request, [], $ConnSubH1, $len);
         }
         $warmedSub1 = is_array($MemoProp->getValue($H2SubH1));
         $SubHPACK1 = new class (4096) extends HPACK {
            public int $calls = 0;

            public function decode (string $block, int $max): null|array
            {
               $this->calls++;

               return parent::decode($block, $max);
            }
         };
         $H2SubH1->HPACK = $SubHPACK1;
         // Same block after swap
         $H2SubH1->decode($ConnSubH1, $headersFrame(5, 'GET', '/sub-hpack', [], true), strlen($headersFrame(5, 'GET', '/sub-hpack', [], true)));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 's'), 200, HTTP_Server_CLI::$Request, [], $ConnSubH1, $len);
         $subHPACKSameOk = $warmedSub1
            && $SubHPACK1->calls === 1
            && $MemoProp->getValue($H2SubH1) === null
            && $MemoBlockProp->getValue($H2SubH1) === '';
         $H2SubH1->disconnect();

         [$ConnSubH2, , , $H2SubH2] = $newH2('10.44.3.42');
         for ($s = 1; $s <= 3; $s += 2) {
            $H2SubH2->decode($ConnSubH2, $headersFrame($s, 'GET', '/sub-hpack', [], true), strlen($headersFrame($s, 'GET', '/sub-hpack', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 's'), 200, HTTP_Server_CLI::$Request, [], $ConnSubH2, $len);
         }
         $warmedSub2 = is_array($MemoProp->getValue($H2SubH2));
         $SubHPACK2 = new class (4096) extends HPACK {
            public int $calls = 0;

            public function decode (string $block, int $max): null|array
            {
               $this->calls++;

               return parent::decode($block, $max);
            }
         };
         $H2SubH2->HPACK = $SubHPACK2;
         // Different block after swap
         $H2SubH2->decode($ConnSubH2, $headersFrame(5, 'GET', '/sub-hpack-other', [], true), strlen($headersFrame(5, 'GET', '/sub-hpack-other', [], true)));
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 's'), 200, HTTP_Server_CLI::$Request, [], $ConnSubH2, $len);
         $subHPACKDiffOk = $warmedSub2
            && $SubHPACK2->calls === 1
            && $MemoProp->getValue($H2SubH2) === null
            && $MemoBlockProp->getValue($H2SubH2) === '';
         $H2SubH2->disconnect();

         $SubDecoder = new class extends Decoder_HTTP2 {
         };
         [$ConnSubD, , , $H2SubD] = $newH2('10.44.3.12', false, $SubDecoder);
         for ($s = 1; $s <= 5; $s += 2) {
            $H2SubD->decode($ConnSubD, $headersFrame($s, 'GET', '/sub-dec', [], true), strlen($headersFrame($s, 'GET', '/sub-dec', [], true)));
            $len = null;
            Encoder_HTTP2::frame(new Response(code: 200, body: 's'), 200, HTTP_Server_CLI::$Request, [], $ConnSubD, $len);
         }
         $subDecBypassOk = ((int) $CountersProp->getValue($H2SubD) & $FLAG_EXACT) === 0
            && $MemoProp->getValue($H2SubD) === null
            && $MemoBlockProp->getValue($H2SubD) === '';
         $H2SubD->disconnect();
         $secResults['subclassBypass'] = $subHPACKSameOk && $subHPACKDiffOk && $subDecBypassOk;

         yield new Assertion(
            description: '3: Memo allowlist & exclusions, hot-memo bypass guards, dynamic runtime re-checks, 4-channel #[Secret] redaction, DoS containment, < 58,880 B wire-seeded worst-case heap (> 3 KiB margin), and subclass eviction/bypass hold'
         )
            ->expect($secResults)
            ->to->be([
               'exclusions' => true,
               'hotBypassGuards' => true,
               'dynamicReChecks' => true,
               'redactionAndClear' => true,
               'dosContainment' => true,
               'heapBudget' => true,
               'subclassBypass' => true,
            ])
            ->assert();

         // ==================================================================
         // (4) Interleaved HEADERS/CONTINUATION/DATA/Trailers watch() Coalescing,
         //     Subclass watch() Preservation, Deadline Reconciliation, & Throw Cleanup
         // ==================================================================
         $watchResults = [];

         // 4a: N = 16 interleaved HEADERS(!ES)+DATA(ES) pairs in one read -> 0 timer allocations
         //     and FLAG_WATCH_DIRTY === 0 inside SAPI::$Handler on EVERY pair (including 1..15 where $hasMore === true)
         $Timers4a = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4a);
         [$Conn4a, $Sock4a, $Peer4a, $H24a] = $newH2('10.44.4.1');
         $timersBefore4a = (int) $TimersIdProp->getValue($Timers4a);
         $dispatched4a = [];
         $cleanDirtyInside4a = true;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24a, $CountersProp, $FLAG_WATCH_DIRTY, &$dispatched4a, &$cleanDirtyInside4a
         ): Response {
            if (((int) $CountersProp->getValue($H24a) & $FLAG_WATCH_DIRTY) !== 0) {
               $cleanDirtyInside4a = false;
            }
            $dispatched4a[$Req->stream] = $Req->Body->raw;

            return $Res(code: 200, body: "ok:{$Req->stream}");
         };
         $interleaved16 = '';
         for ($i = 0; $i < 16; $i++) {
            $sid = 1 + ($i * 2);
            $interleaved16 .= $headersFrame($sid, 'POST', '/interleaved', [['content-length', '4']], false)
               . $dataFrame($sid, sprintf('b%03d', $i), true);
         }
         fwrite($Peer4a, $interleaved16);
         $Conn4a->reading($Sock4a);
         $wire4a = $drain($Peer4a);
         [$frames4a, $exact4a] = $parseFrames($wire4a);
         $timersAfter4a = (int) $TimersIdProp->getValue($Timers4a);
         $ended4a = 0;
         foreach ($frames4a as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $ended4a++;
            }
         }
         $watchResults['interleaved16ZeroTimers'] = $exact4a
            && $cleanDirtyInside4a
            && count($dispatched4a) === 16
            && $ended4a === 16
            && ($timersAfter4a - $timersBefore4a) === 0
            && (int) $TimerProp->getValue($H24a) === 0
            && ((int) $CountersProp->getValue($H24a) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0
            && $H24a->opened === 0;
         $H24a->disconnect();

         // 4b: Trailing incomplete stream left open at end of read (States::Incomplete) arms timer > 0
         $Timers4b = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4b);
         [$Conn4b, $Sock4b, $Peer4b, $H24b] = $newH2('10.44.4.2');
         $timersBefore4b = (int) $TimersIdProp->getValue($Timers4b);
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'b');
         $wireIn4b = $headersFrame(1, 'POST', '/inc-pair', [], false)
            . $dataFrame(1, 'done', true)
            . $headersFrame(3, 'POST', '/inc-open', [], false)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678');
         fwrite($Peer4b, $wireIn4b);
         $Conn4b->reading($Sock4b);
         $drain($Peer4b);
         $timersAfter4b = (int) $TimersIdProp->getValue($Timers4b);
         $raw4b = $RawStreamsProp->getValue($H24b);
         $watchResults['trailingIncompleteArmed'] = ($timersAfter4b - $timersBefore4b) === 1
            && (int) $TimerProp->getValue($H24b) > 0
            && isSet($raw4b[3])
            && (int) $TimerDeadlineProp->getValue($H24b) === $raw4b[3]->deadline
            && ((int) $CountersProp->getValue($H24b) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0;
         $H24b->disconnect();

         // 4c: [HEADERS(1,!ES), HEADERS(3,ES), PING] -> States::Complete with $hasMore === true && $incompleteCount > 0
         //     MUST arm $H2->timer > 0 BEFORE dispatching stream 3 to user handler!
         $Timers4c = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4c);
         [$Conn4c, $Sock4c, $Peer4c, $H24c] = $newH2('10.44.4.3');
         $timerArmedInHandler4c = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24c, $TimerProp, $TimerDeadlineProp, $RawStreamsProp, $CountersProp, $FLAG_WATCH_DIRTY, $FLAG_READ_MORE, &$timerArmedInHandler4c
         ): Response {
            $raw = $RawStreamsProp->getValue($H24c);
            $timerArmedInHandler4c = $Req->stream === 3
               && (int) $TimerProp->getValue($H24c) > 0
               && isSet($raw[1])
               && (int) $TimerDeadlineProp->getValue($H24c) === $raw[1]->deadline
               && ((int) $CountersProp->getValue($H24c) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0;

            return $Res(code: 200, body: 's3');
         };
         $wireIn4c = $headersFrame(1, 'POST', '/open1', [], false)
            . $headersFrame(3, 'GET', '/complete3', [], true)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '87654321');
         fwrite($Peer4c, $wireIn4c);
         $Conn4c->reading($Sock4c);
         $drain($Peer4c);
         $watchResults['completeWithHasMoreAndIncomplete'] = $timerArmedInHandler4c
            && (int) $TimerProp->getValue($H24c) > 0;
         $H24c->disconnect();

         // 4d: Same-read Trailers HEADERS(1,!ES) + HEADERS(1,ES) + trailing PING ($hasMore === true)
         //     clears FLAG_WATCH_DIRTY BEFORE entering SAPI::$Handler with 0 timer allocations
         $Timers4d = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4d);
         [$Conn4d, $Sock4d, $Peer4d, $H24d] = $newH2('10.44.4.4');
         $timersBefore4d = (int) $TimersIdProp->getValue($Timers4d);
         $trailerDispatched = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24d, $CountersProp, $FLAG_WATCH_DIRTY, $FLAG_READ_MORE, &$trailerDispatched
         ): Response {
            $trailerDispatched = $Req->stream === 1
               && $Req->URI === '/trailer-same'
               && ((int) $CountersProp->getValue($H24d) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0;

            return $Res(code: 200, body: 'tr-ok');
         };
         $wireIn4d = $headersFrame(1, 'POST', '/trailer-same', [], false)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([['x-checksum', 'ok']]))
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '11223344');
         fwrite($Peer4d, $wireIn4d);
         $Conn4d->reading($Sock4d);
         $drain($Peer4d);
         $timersAfter4d = (int) $TimersIdProp->getValue($Timers4d);
         $H24d->disconnect();

         // Direct resolve() invocation on Trailers with FLAG_WATCH_DIRTY set and timer === 0 / incompleteCount === 1
         // asserts FLAG_WATCH_DIRTY === 0 immediately on resolve()'s return (before decode()'s post-resolve flush)
         $Timers4d2 = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4d2);
         [$Conn4d2, , , $H24d2] = $newH2('10.44.4.14');
         $timersBefore4d2 = (int) $TimersIdProp->getValue($Timers4d2);
         $callResolve4d = Closure::bind(
            static function (Decoder_HTTP2 $D, Packages $P, int $stream, string $block, bool $ending, bool $trailing, int $addFlags = 0): null|States {
               $D->ending = $ending;
               $D->trailing = $trailing;
               $D->circular = false;
               if ($addFlags !== 0) {
                  $D->counters |= $addFlags;
               }

               return $D->resolve($P, $stream, $block);
            },
            null,
            Decoder_HTTP2::class
         );
         $openBlock4d = HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/trailer-direct'],
            [':authority', 'phase4d.test'],
         ]);
         $callResolve4d($H24d2, $Conn4d2, 1, $openBlock4d, false, false, $FLAG_READ_MORE);
         $preDirectOk = ((int) $CountersProp->getValue($H24d2) & $FLAG_WATCH_DIRTY) !== 0
            && (int) $TimerProp->getValue($H24d2) === 0
            && (int) $IncompleteCountProp->getValue($H24d2) === 1;
         $stDirect4d = $callResolve4d($H24d2, $Conn4d2, 1, HPACK::encode([['x-checksum', 'ok']]), true, true);
         $timersAfter4d2 = (int) $TimersIdProp->getValue($Timers4d2);
         $directTrailerClearOk = $preDirectOk
            && $stDirect4d === States::Complete
            && ((int) $CountersProp->getValue($H24d2) & $FLAG_WATCH_DIRTY) === 0
            && (int) $TimerProp->getValue($H24d2) === 0
            && ($timersAfter4d2 - $timersBefore4d2) === 0;
         $H24d2->disconnect();

         $watchResults['sameReadTrailersZeroTimers'] = $trailerDispatched
            && ($timersAfter4d - $timersBefore4d) === 0
            && (int) $TimerProp->getValue($H24d) === 0
            && ((int) $CountersProp->getValue($H24d) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0
            && $directTrailerClearOk;

         // 4e: FRAME_CONTINUATION coalescing & timer arming:
         //     (i) [HEADERS(1,POST,!ES), HEADERS(3,GET,!EH,ES), CONTINUATION(3,EH), PING]
         $Timers4e1 = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4e1);
         [$Conn4e1, $Sock4e1, $Peer4e1, $H24e1] = $newH2('10.44.4.5');
         $contCompleteArmedOk = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24e1, $TimerProp, $TimerDeadlineProp, $RawStreamsProp, $CountersProp, $FLAG_WATCH_DIRTY, $FLAG_READ_MORE, &$contCompleteArmedOk
         ): Response {
            $raw = $RawStreamsProp->getValue($H24e1);
            $contCompleteArmedOk = $Req->stream === 3
               && (int) $TimerProp->getValue($H24e1) > 0
               && isSet($raw[1])
               && (int) $TimerDeadlineProp->getValue($H24e1) === $raw[1]->deadline
               && ((int) $CountersProp->getValue($H24e1) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0;

            return $Res(code: 200, body: 'c3');
         };
         $contBlock3 = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/cont-3'],
            [':authority', 'phase4d.test'],
         ]);
         $split3 = intdiv(strlen($contBlock3), 2);
         $wire4e1 = $headersFrame(1, 'POST', '/open-c1', [], false)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 3, substr($contBlock3, 0, $split3))
            . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 3, substr($contBlock3, $split3))
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '55667788');
         fwrite($Peer4e1, $wire4e1);
         $Conn4e1->reading($Sock4e1);
         $drain($Peer4e1);
         $H24e1->disconnect();

         //     (ii) [HEADERS(1,POST,!EH,!ES), CONTINUATION(1,EH), DATA(1,ES)] -> 0 timers & clean flags
         $Timers4e2 = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4e2);
         [$Conn4e2, $Sock4e2, $Peer4e2, $H24e2] = $newH2('10.44.4.6');
         $timersBefore4e2 = (int) $TimersIdProp->getValue($Timers4e2);
         $contZeroInsideOk = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24e2, $CountersProp, $FLAG_WATCH_DIRTY, $FLAG_READ_MORE, &$contZeroInsideOk
         ): Response {
            $contZeroInsideOk = $Req->stream === 1
               && $Req->Body->raw === 'cont-body'
               && ((int) $CountersProp->getValue($H24e2) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0;

            return $Res(code: 200, body: 'c1');
         };
         $contBlock1 = HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/cont-1'],
            [':authority', 'phase4d.test'],
         ]);
         $split1 = intdiv(strlen($contBlock1), 2);
         $wire4e2 = Frame::pack(HTTP2::FRAME_HEADERS, 0, 1, substr($contBlock1, 0, $split1))
            . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 1, substr($contBlock1, $split1))
            . $dataFrame(1, 'cont-body', true);
         fwrite($Peer4e2, $wire4e2);
         $Conn4e2->reading($Sock4e2);
         $drain($Peer4e2);
         $timersAfter4e2 = (int) $TimersIdProp->getValue($Timers4e2);
         $contZeroAfterOk = $contZeroInsideOk
            && ($timersAfter4e2 - $timersBefore4e2) === 0
            && (int) $TimerProp->getValue($H24e2) === 0
            && ((int) $CountersProp->getValue($H24e2) & ($FLAG_WATCH_DIRTY | $FLAG_READ_MORE)) === 0;
         $H24e2->disconnect();
         $watchResults['continuationCoalescing'] = $contCompleteArmedOk && $contZeroAfterOk;

         // 4f: Decoder_HTTP2 subclass overriding watch() with idle=0 gets watch() invoked
         //     on BOTH DATA(END_STREAM) and Trailers END_STREAM
         $WatchSub = new class extends Decoder_HTTP2 {
            public int $watchCalls = 0;

            protected function watch (): void
            {
               $this->watchCalls++;
            }
         };
         [$Conn4f, , , $H24f] = $newH2('10.44.4.7', false, $WatchSub);
         $WatchSub->watchCalls = 0;
         $H24f->decode($Conn4f, $headersFrame(1, 'POST', '/sub-data', [], false), strlen($headersFrame(1, 'POST', '/sub-data', [], false)));
         $callsAfterOpen1 = $WatchSub->watchCalls;
         $H24f->decode($Conn4f, $dataFrame(1, 'ok', true), strlen($dataFrame(1, 'ok', true)));
         $callsAfterDataEs = $WatchSub->watchCalls;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 'd'), 200, HTTP_Server_CLI::$Request, [], $Conn4f, $len);

         $H24f->decode($Conn4f, $headersFrame(3, 'POST', '/sub-trail', [], false), strlen($headersFrame(3, 'POST', '/sub-trail', [], false)));
         $callsAfterOpen3 = $WatchSub->watchCalls;
         $fSubTrail = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([['x-t', '1']]));
         $H24f->decode($Conn4f, $fSubTrail, strlen($fSubTrail));
         $callsAfterTrailEs = $WatchSub->watchCalls;
         $len = null;
         Encoder_HTTP2::frame(new Response(code: 200, body: 't'), 200, HTTP_Server_CLI::$Request, [], $Conn4f, $len);
         $watchResults['subclassWatchInvoked'] = $callsAfterOpen1 === 1
            && $callsAfterDataEs === 2
            && $callsAfterOpen3 === 3
            && $callsAfterTrailEs === 4;
         $H24f->disconnect();

         // 4g: Shorter incomplete deadline reconciles stale $timerDeadline BEFORE dispatching
         //     a sibling Complete stream with $hasMore === true (both HEADERS and CONTINUATION)
         $Timers4g = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4g);
         [$Conn4g, $Sock4g, $Peer4g, $H24g] = $newH2('10.44.4.8');
         Decoder_HTTP2::$maxRequestWallTime = 300;
         fwrite($Peer4g, $headersFrame(1, 'POST', '/long-wall', [], false));
         $Conn4g->reading($Sock4g);
         $raw4gInit = $RawStreamsProp->getValue($H24g);
         $longDeadline = $raw4gInit[1]->deadline;
         $deadlineHeadersOk = false;
         $deadlineContOk = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24g, $TimerProp, $TimerDeadlineProp, $RawStreamsProp, $CountersProp, $FLAG_WATCH_DIRTY, $longDeadline, &$deadlineHeadersOk, &$deadlineContOk
         ): Response {
            $raw = $RawStreamsProp->getValue($H24g);
            if ($Req->stream === 5) {
               $deadlineHeadersOk = (int) $TimerProp->getValue($H24g) > 0
                  && isSet($raw[3])
                  && $raw[3]->deadline < $longDeadline
                  && (int) $TimerDeadlineProp->getValue($H24g) === $raw[3]->deadline
                  && ((int) $CountersProp->getValue($H24g) & $FLAG_WATCH_DIRTY) === 0;
            }
            else if ($Req->stream === 9) {
               $deadlineContOk = (int) $TimerProp->getValue($H24g) > 0
                  && isSet($raw[7])
                  && $raw[7]->deadline < $raw[3]->deadline
                  && (int) $TimerDeadlineProp->getValue($H24g) === $raw[7]->deadline
                  && ((int) $CountersProp->getValue($H24g) & $FLAG_WATCH_DIRTY) === 0;
            }

            return $Res(code: 200, body: 'ok');
         };
         Decoder_HTTP2::$maxRequestWallTime = 5;
         $wire4g1 = $headersFrame(3, 'POST', '/short-wall-3', [], false)
            . $headersFrame(5, 'GET', '/complete-5', [], true)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'aabbccdd');
         fwrite($Peer4g, $wire4g1);
         $Conn4g->reading($Sock4g);
         $drain($Peer4g);

         Decoder_HTTP2::$maxRequestWallTime = 1;
         $contBlock9 = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/complete-9'],
            [':authority', 'phase4d.test'],
         ]);
         $split9 = intdiv(strlen($contBlock9), 2);
         $wire4g2 = $headersFrame(7, 'POST', '/short-wall-7', [], false)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 9, substr($contBlock9, 0, $split9))
            . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 9, substr($contBlock9, $split9))
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'eeff0011');
         fwrite($Peer4g, $wire4g2);
         $Conn4g->reading($Sock4g);
         $drain($Peer4g);
         Decoder_HTTP2::$maxRequestWallTime = 300;
         $H24g->disconnect();

         // (a) Tightened $maxRequestWallTime with FRAME_DATA:
         //     streams 1 (100 s) & 3 (300 s) open, lower $maxRequestWallTime = 5,
         //     single read [HEADERS(5, POST, !ES), DATA(3, ES), PING]
         //     -> inside SAPI::$Handler for stream 3, $timerDeadline === $stream5Deadline and FLAG_WATCH_DIRTY === 0
         $Timers4ga = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4ga);
         [$Conn4ga, $Sock4ga, $Peer4ga, $H24ga] = $newH2('10.44.4.15');
         Decoder_HTTP2::$maxRequestWallTime = 100;
         fwrite($Peer4ga, $headersFrame(1, 'POST', '/wall-100', [], false));
         $Conn4ga->reading($Sock4ga);
         $drain($Peer4ga);
         Decoder_HTTP2::$maxRequestWallTime = 300;
         fwrite($Peer4ga, $headersFrame(3, 'POST', '/wall-300', [], false));
         $Conn4ga->reading($Sock4ga);
         $drain($Peer4ga);
         $stream1Deadline4ga = $RawStreamsProp->getValue($H24ga)[1]->deadline;
         $deadlineDataTightOk = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24ga, $TimerProp, $TimerDeadlineProp, $RawStreamsProp, $CountersProp, $FLAG_WATCH_DIRTY, $stream1Deadline4ga, &$deadlineDataTightOk
         ): Response {
            $raw = $RawStreamsProp->getValue($H24ga);
            if ($Req->stream === 3) {
               $deadlineDataTightOk = (int) $TimerProp->getValue($H24ga) > 0
                  && isSet($raw[5])
                  && $raw[5]->deadline < $stream1Deadline4ga
                  && (int) $TimerDeadlineProp->getValue($H24ga) === $raw[5]->deadline
                  && ((int) $CountersProp->getValue($H24ga) & $FLAG_WATCH_DIRTY) === 0;
            }

            return $Res(code: 200, body: 'ok');
         };
         Decoder_HTTP2::$maxRequestWallTime = 5;
         $wire4ga = $headersFrame(5, 'POST', '/wall-5', [], false)
            . $dataFrame(3, 'done', true)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '1234abcd');
         fwrite($Peer4ga, $wire4ga);
         $Conn4ga->reading($Sock4ga);
         $drain($Peer4ga);
         $H24ga->disconnect();

         // (b) Zero-config-mutation parked outputDeadlines:
         //     maxRequestWallTime = 5, maxWriteWallTime = 60, connectionIdleTimeout = 0,
         //     parked stream 1 outputDeadlines[1] = T + ~61s (timer > 0),
         //     pipelined burst [HEADERS(3, GET, ES), HEADERS(5, POST, !ES), HEADERS(7, POST, !ES), DATA(7, 'hi', ES), PING]
         //     -> inside SAPI::$Handler for stream 7, $timerDeadline === $stream5Deadline (NOT parked output deadline) and FLAG_WATCH_DIRTY === 0
         $Timers4gb = new Timers;
         $SelectTimersProp->setValue($Select, $Timers4gb);
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$maxWriteWallTime = 60;
         Decoder_HTTP2::$maxRequestWallTime = 5;
         [$Conn4gb, $Sock4gb, $Peer4gb, $H24gb] = $newH2('10.44.4.16');
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            if ($Req->stream === 1) {
               return $Res(code: 200, body: 'parked-body');
            }

            return $Res(code: 200, body: '');
         };
         $wirePark1 = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 0))
            . $headersFrame(1, 'GET', '/park-1', [], true);
         fwrite($Peer4gb, $wirePark1);
         $Conn4gb->reading($Sock4gb);
         $drain($Peer4gb);
         $outDeadlines4gb = $OutputDeadlinesProp->getValue($H24gb);
         $parkedDeadline1 = (int) ($outDeadlines4gb[1] ?? 0);
         $parkedPreOk = $parkedDeadline1 > 0
            && (int) $TimerProp->getValue($H24gb) > 0
            && (int) $TimerDeadlineProp->getValue($H24gb) === $parkedDeadline1;
         $deadlineDataParkedOk = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $H24gb, $TimerProp, $TimerDeadlineProp, $RawStreamsProp, $CountersProp, $FLAG_WATCH_DIRTY, $parkedDeadline1, &$deadlineDataParkedOk
         ): Response {
            if ($Req->stream === 7) {
               $raw = $RawStreamsProp->getValue($H24gb);
               $deadlineDataParkedOk = (int) $TimerProp->getValue($H24gb) > 0
                  && isSet($raw[5])
                  && $raw[5]->deadline < $parkedDeadline1
                  && (int) $TimerDeadlineProp->getValue($H24gb) === $raw[5]->deadline
                  && ((int) $CountersProp->getValue($H24gb) & $FLAG_WATCH_DIRTY) === 0;
            }

            return $Res(code: 200, body: '');
         };
         $wire4gb = $headersFrame(3, 'GET', '/burst-3', [], true)
            . $headersFrame(5, 'POST', '/burst-5', [], false)
            . $headersFrame(7, 'POST', '/burst-7', [], false)
            . $dataFrame(7, 'hi', true)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '5678ef01');
         fwrite($Peer4gb, $wire4gb);
         $Conn4gb->reading($Sock4gb);
         $drain($Peer4gb);
         TCP_Server_CLI::$maxWriteWallTime = 5;
         Decoder_HTTP2::$maxRequestWallTime = 300;
         $watchResults['shorterDeadlineReconciled'] = $deadlineHeadersOk
            && $deadlineContOk
            && $deadlineDataTightOk
            && $parkedPreOk
            && $deadlineDataParkedOk;
         $H24gb->disconnect();

         // 4h: Throwing HPACK subclass inside resolve() with trailing frame leaves FLAG_READ_MORE === 0
         [$Conn4h, , , $H24h] = $newH2('10.44.4.9');
         $H24h->HPACK = new class (4096) extends HPACK {
            public function decode (string $block, int $max): null|array
            {
               throw new RuntimeException('hpack-boom');
            }
         };
         $wire4h = $headersFrame(1, 'POST', '/throw-hpack', [], false)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '99887766');
         $threwHpack = false;
         try {
            $H24h->decode($Conn4h, $wire4h, strlen($wire4h));
         }
         catch (RuntimeException $E) {
            $threwHpack = $E->getMessage() === 'hpack-boom';
         }
         $watchResults['throwClearsReadMore'] = $threwHpack
            && ((int) $CountersProp->getValue($H24h) & $FLAG_READ_MORE) === 0;
         $H24h->disconnect();

         yield new Assertion(
            description: '4: Interleaved HEADERS/CONTINUATION/DATA/Trailers watch() coalescing, inside-handler FLAG_WATCH_DIRTY clear, subclass watch() preservation, shorter deadline reconciliation, and throwing HPACK FLAG_READ_MORE cleanup hold'
         )
            ->expect($watchResults)
            ->to->be([
               'interleaved16ZeroTimers' => true,
               'trailingIncompleteArmed' => true,
               'completeWithHasMoreAndIncomplete' => true,
               'sameReadTrailersZeroTimers' => true,
               'continuationCoalescing' => true,
               'subclassWatchInvoked' => true,
               'shorterDeadlineReconciled' => true,
               'throwClearsReadMore' => true,
            ])
            ->assert();

         // ==================================================================
         // (5) Phase 4C Carry-Over Regression Proofs
         // ==================================================================
         $carryResults = [];

         // 5a: $Streams set hook sets exact count($value) (no double-count)
         [$Conn5a, , $Peer5a, $H25a] = $newH2('10.44.5.1');
         $S5a1 = new Stream(1, 65_535, 65_535, $H25a->Bodies, 0);
         $S5a1->ended = true;
         $S5a3 = new Stream(3, 65_535, 65_535, $H25a->Bodies, 0);
         $S5a3->ended = true;
         $PeakProp = new ReflectionProperty(Decoder_HTTP2::class, 'peak');
         $PeakProp->setValue($H25a, 3);
         $H25a->opened = 1;
         $H25a->Streams = [1 => $S5a1];
         $openedExact1 = $H25a->opened === 1;
         $rst1 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
         $H25a->decode($Conn5a, $rst1, strlen($rst1));
         $openedZeroAfterRst = $H25a->opened === 0;
         $goawayErr = Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 0, Errors::Protocol->value));
         $stGoaway = $H25a->decode($Conn5a, $goawayErr, strlen($goawayErr));
         $drain($Peer5a);

         [$Conn5a2, , , $H25a2] = $newH2('10.44.5.2');
         $S5b1 = new Stream(1, 65_535, 65_535, $H25a2->Bodies, 0);
         $S5b3 = new Stream(3, 65_535, 65_535, $H25a2->Bodies, 0);
         $H25a2->Streams[1] = $S5b1;
         $H25a2->Streams = [1 => $S5b1, 3 => $S5b3];
         $openedExact2 = $H25a2->opened === 2;
         unset($H25a2->Streams[1]);
         $H25a2->Streams = [];
         $openedExact0 = $H25a2->opened === 0;
         $S5a3->close();
         $S5b1->close();
         $S5b3->close();
         $H25a->disconnect();
         $H25a2->disconnect();
         $carryResults['streamsSetExact'] = $openedExact1
            && $openedZeroAfterRst
            && $stGoaway === States::Rejected
            && $openedExact2
            && $openedExact0;

         // 5b: Header subclass calling $Response->hint() onto a full socket
         //     (setting pendingBuffer/writeRegistered) parks <= DATA_BATCH & > DATA_BATCH
         //     cleanly, and lowering Remote->frame (32768 -> 16384) emits compliant frames
         $bindRes = Closure::bind(
            static function (Response $R, Connection $P, Request $Req): void {
               $R->Package = $P;
               $R->Request = $Req;
            },
            null,
            Response::class
         );
         $buildBpSmall = false;
         $buildBpBig = false;
         foreach (['small' => 4_096, 'big' => Decoder_HTTP2::DATA_BATCH + 100] as $tag => $bodyLen) {
            [$Conn5b, $Sock5b, $Peer5b, $H25b] = $newH2($tag === 'small' ? '10.44.5.3' : '10.44.5.4');
            $H25b->window = 4 * 1024 * 1024;
            $H25b->Remote->window = 4 * 1024 * 1024;
            $H25b->decode($Conn5b, $headersFrame(1, 'GET', "/build-bp-{$tag}", [], true), strlen($headersFrame(1, 'GET', "/build-bp-{$tag}", [], true)));
            $Res5b = new Response(code: 200, body: str_repeat('B', $bodyLen));
            $bindRes($Res5b, $Conn5b, HTTP_Server_CLI::$Request);
            // Saturate kernel send buffer so hint() queues onto pendingBuffer + writeRegistered
            $fill = str_repeat('X', 65_536);
            while (($w = @fwrite($Sock5b, $fill)) !== false && $w > 0) {
               // ...
            }
            $Res5b->Header = new class ($Res5b) extends Header {
               private Response $Res;

               public function __construct (Response $Res)
               {
                  parent::__construct();
                  $this->Res = $Res;
               }

               public function build (): true
               {
                  $this->Res->hint('</early.css>; rel=preload; as=style');

                  return parent::build();
               }
            };
            $len = null;
            $wire5b = Encoder_HTTP2::frame($Res5b, 200, HTTP_Server_CLI::$Request, [], $Conn5b, $len);
            [$frames5b, $exact5b] = $parseFrames($wire5b);
            $raw5b = $RawStreamsProp->getValue($H25b);
            $parkedOk = $Conn5b->pendingBuffer !== ''
               && $Conn5b->writeRegistered === true
               && $exact5b
               && count($frames5b) === 1
               && ($frames5b[0]['type'] ?? -1) === HTTP2::FRAME_HEADERS
               && (($frames5b[0]['flags'] ?? 0) & HTTP2::FLAG_END_STREAM) === 0
               && isSet($raw5b[1])
               && strlen($raw5b[1]->backlog) === $bodyLen
               && $raw5b[1]->responded === true;
            if ($tag === 'small') {
               $buildBpSmall = $parkedOk;
            }
            else {
               $buildBpBig = $parkedOk;
            }
            $Conn5b->pendingBuffer = '';
            $Conn5b->writeRegistered = false;
            $H25b->disconnect();
            $drain($Peer5b);
         }

         // Remote->frame lowered 32768 -> 16384 during Header::build() emits compliant <= 16384 B HEADERS/CONTINUATION/DATA
         [$Conn5bf, , , $H25bf] = $newH2('10.44.5.5');
         $H25bf->Remote->frame = 32_768;
         $H25bf->decode($Conn5bf, $headersFrame(1, 'GET', '/build-frame-shrink', [], true), strlen($headersFrame(1, 'GET', '/build-frame-shrink', [], true)));
         $shrinkBody = str_repeat('F', 20_000);
         $ResShrink = new Response(code: 200, body: $shrinkBody);
         $ResShrink->Header = new class ($H25bf) extends Header {
            private Decoder_HTTP2 $H2;

            public function __construct (Decoder_HTTP2 $H2)
            {
               parent::__construct();
               $this->H2 = $H2;
            }

            public function build (): true
            {
               $this->H2->Remote->frame = 16_384;

               return parent::build();
            }
         };
         // Force > 16384 B response header block (requires HEADERS + CONTINUATION at 16384 limit)
         for ($i = 0; $i < 20; $i++) {
            $ResShrink->Header->set("X-Large-{$i}", str_repeat('H', 1_000));
         }
         $len = null;
         $wireShrink = Encoder_HTTP2::frame($ResShrink, 200, HTTP_Server_CLI::$Request, [], $Conn5bf, $len);
         [$framesShrink, $exactShrink] = $parseFrames($wireShrink);
         $maxFrameLen = 0;
         $hasCont = false;
         $dataCount = 0;
         $dataWire = '';
         foreach ($framesShrink as $fr) {
            if ($fr['len'] > $maxFrameLen) {
               $maxFrameLen = $fr['len'];
            }
            if ($fr['type'] === HTTP2::FRAME_CONTINUATION) {
               $hasCont = true;
            }
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $dataCount++;
               $dataWire .= $fr['payload'];
            }
         }
         $buildShrinkOk = $exactShrink
            && $maxFrameLen <= 16_384
            && $hasCont
            && $dataCount === 2
            && $dataWire === $shrinkBody;
         $H25bf->disconnect();

         // $fitsBatch boundary: Remote->frame shrinks 32,768 -> 16,384 inside Header::build()
         // on a 1,048,280-byte body (fits DATA_BATCH at 32 KiB, exceeds DATA_BATCH by 280 B at 16 KiB)
         [$Conn5bb, , , $H25bb] = $newH2('10.44.5.6');
         $H25bb->Remote->frame = 32_768;
         $H25bb->window = 4 * 1024 * 1024;
         $H25bb->Remote->window = 4 * 1024 * 1024;
         $H25bb->decode($Conn5bb, $headersFrame(1, 'GET', '/build-fits-batch', [], true), strlen($headersFrame(1, 'GET', '/build-fits-batch', [], true)));
         $ResFits = new Response(code: 200, body: str_repeat('Q', 1_048_280));
         $ResFits->Header = new class ($H25bb) extends Header {
            private Decoder_HTTP2 $H2;

            public function __construct (Decoder_HTTP2 $H2)
            {
               parent::__construct();
               $this->H2 = $H2;
            }

            public function build (): true
            {
               $this->H2->Remote->frame = 16_384;

               return parent::build();
            }
         };
         $len = null;
         $wireFits = Encoder_HTTP2::frame($ResFits, 200, HTTP_Server_CLI::$Request, [], $Conn5bb, $len);
         [$framesFits, $exactFits] = $parseFrames($wireFits);
         $dataWireBytes = 0;
         $lastDataFlags = -1;
         foreach ($framesFits as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $dataWireBytes += 9 + $fr['len'];
               $lastDataFlags = $fr['flags'];
            }
         }
         $raw5bb = $RawStreamsProp->getValue($H25bb);
         $buildFitsBatchOk = $exactFits
            && $dataWireBytes > 0
            && $dataWireBytes <= Decoder_HTTP2::DATA_BATCH
            && $lastDataFlags >= 0
            && ($lastDataFlags & HTTP2::FLAG_END_STREAM) === 0
            && isSet($raw5bb[1])
            && strlen($raw5bb[1]->backlog) === 280;
         $H25bb->disconnect();

         $carryResults['headerBuildRefresh'] = $buildBpSmall
            && $buildBpBig
            && $buildShrinkOk
            && $buildFitsBatchOk;

         // 5c: Throwing Response::reset(), Header::own(), and SAPI::boot() materialize $syncStream
         //     BEFORE rethrowing in BOTH Encoder_ and Encoder_Testing
         $throwMaterializeOk = true;
         $throwingBoot = tempnam(sys_get_temp_dir(), 'bootgly-4d-boot-');
         if ($throwingBoot === false) {
            throw new RuntimeException('Could not create temp throwing boot file.');
         }
         $TempFiles[] = $throwingBoot;
         file_put_contents($throwingBoot, "<?php throw new \\RuntimeException('sapi-boot-boom');\n");

         foreach ([Encoder_::class, Encoder_Testing::class] as $encClass) {
            // (i) Throwing Response::reset()
            [$ConnR, , , $H2R] = $newH2('10.44.5.10');
            $H2R->decode($ConnR, $headersFrame(1, 'GET', '/throw-reset', [], true), strlen($headersFrame(1, 'GET', '/throw-reset', [], true)));
            $syncHeadR = (int) $SyncStreamProp->getValue($H2R) & 0xFFFF_FFFF;
            $totalBeforeR = (int) $BuffersTotalProp->getValue(null);
            HTTP_Server_CLI::$Response = new class extends Response {
               public function reset (Packages $Package, Request $Request): void
               {
                  throw new RuntimeException('reset-boom');
               }
            };
            $threwReset = false;
            try {
               $len = null;
               $encClass::encode($ConnR, $len);
            }
            catch (RuntimeException $E) {
               $threwReset = $E->getMessage() === 'reset-boom';
            }
            $rawR = $RawStreamsProp->getValue($H2R);
            $totalAfterR = (int) $BuffersTotalProp->getValue(null);
            if (
               $threwReset === false
               || (int) $SyncStreamProp->getValue($H2R) !== 0
               || isSet($rawR[1]) === false
               || $rawR[1]->Buffers->retained !== $syncHeadR
               || ($totalAfterR - $totalBeforeR) !== $syncHeadR
            ) {
               $throwMaterializeOk = false;
            }
            $H2R->disconnect();

            // (ii) Throwing Header::own() inside Response::encode() (before Encoder_HTTP2::frame())
            [$ConnO, , , $H2O] = $newH2('10.44.5.11');
            $H2O->decode($ConnO, $headersFrame(1, 'GET', '/throw-own', [], true), strlen($headersFrame(1, 'GET', '/throw-own', [], true)));
            $syncHeadO = (int) $SyncStreamProp->getValue($H2O) & 0xFFFF_FFFF;
            $totalBeforeO = (int) $BuffersTotalProp->getValue(null);
            HTTP_Server_CLI::$Response = new Response;
            SAPI::$Handler = static function (Request $Req, Response $Res): Response {
               $Res->Header = new class extends Header {
                  public function own (string $field, null|string $value = null): bool
                  {
                     throw new RuntimeException('own-boom');
                  }
               };
               $Res->Header->set('Content-Length', '5');

               return $Res(code: 200, body: 'hello');
            };
            $threwOwn = false;
            try {
               $len = null;
               $encClass::encode($ConnO, $len);
            }
            catch (RuntimeException $E) {
               $threwOwn = $E->getMessage() === 'own-boom';
            }
            $rawO = $RawStreamsProp->getValue($H2O);
            $totalAfterO = (int) $BuffersTotalProp->getValue(null);
            if (
               $threwOwn === false
               || (int) $SyncStreamProp->getValue($H2O) !== 0
               || isSet($rawO[1]) === false
               || $rawO[1]->Buffers->retained !== $syncHeadO
               || ($totalAfterO - $totalBeforeO) !== $syncHeadO
            ) {
               $throwMaterializeOk = false;
            }
            $H2O->disconnect();
         }

         // (iii) Throwing SAPI::boot() inside Encoder_Testing::encode()
         [$ConnB, , , $H2B] = $newH2('10.44.5.12');
         $H2B->decode($ConnB, $headersFrame(1, 'GET', '/throw-boot', [], true), strlen($headersFrame(1, 'GET', '/throw-boot', [], true)));
         $syncHeadB = (int) $SyncStreamProp->getValue($H2B) & 0xFFFF_FFFF;
         $totalBeforeB = (int) $BuffersTotalProp->getValue(null);
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Environment = Environments::Production;
         SAPI::$production = $throwingBoot;
         $threwBoot = false;
         try {
            $len = null;
            Encoder_Testing::encode($ConnB, $len);
         }
         catch (RuntimeException $E) {
            $threwBoot = $E->getMessage() === 'sapi-boot-boom';
         }
         finally {
            SAPI::$production = '';
         }
         $rawB = $RawStreamsProp->getValue($H2B);
         $totalAfterB = (int) $BuffersTotalProp->getValue(null);
         if (
            $threwBoot === false
            || (int) $SyncStreamProp->getValue($H2B) !== 0
            || isSet($rawB[1]) === false
            || $rawB[1]->Buffers->retained !== $syncHeadB
            || ($totalAfterB - $totalBeforeB) !== $syncHeadB
         ) {
            $throwMaterializeOk = false;
         }
         $H2B->disconnect();
         HTTP_Server_CLI::$Response = new Response;
         $carryResults['throwMaterializes'] = $throwMaterializeOk;

         yield new Assertion(
            description: '5: Phase 4C carry-overs hold: $Streams set exact count, Header subclass build() backpressure + Remote->frame shrink, and Encoder_/Encoder_Testing throw materializes $syncStream'
         )
            ->expect($carryResults)
            ->to->be([
               'streamsSetExact' => true,
               'headerBuildRefresh' => true,
               'throwMaterializes' => true,
            ])
            ->assert();

         // ==================================================================
         // (6) Slot/Bin Checks, Strict PATCH BC, & 0 GC Roots / 0 GC Cycles
         // ==================================================================
         $countSlots = static function (string $class): array {
            $Ref = new ReflectionClass($class);
            $slots = [];
            for ($C = $Ref; $C !== false; $C = $C->getParentClass()) {
               foreach ($C->getProperties() as $P) {
                  if ($P->isStatic() === false && $P->isVirtual() === false) {
                     $key = ($P->isPrivate() ? "{$C->getName()}::" : '') . $P->getName();
                     $slots[$key] = true;
                  }
               }
            }
            $Warm = $Ref->newInstanceWithoutConstructor();
            $Holder = array_fill(0, 100, null);
            gc_collect_cycles();
            $m0 = memory_get_usage(false);
            for ($i = 0; $i < 100; $i++) {
               $Holder[$i] = $Ref->newInstanceWithoutConstructor();
            }
            $m1 = memory_get_usage(false);
            unset($Holder, $Warm);

            return [count($slots), ($m1 - $m0) / 100];
         };

         [$hpackSlots, $hpackBytes] = $countSlots(HPACK::class);
         [$h2Slots, $h2Bytes] = $countSlots(Decoder_HTTP2::class);

         // Strict PATCH BC: every new Phase 4D symbol is strictly private
         $newSymbols = [
            [HPACK::class, 'const', 'CLASS_UNMEMOIZABLE'],
            [HPACK::class, 'const', 'MEMOIZABLE'],
            [HPACK::class, 'property', 'generation'],
            [Decoder_HTTP2::class, 'const', 'FLAG_READ_MORE'],
            [Decoder_HTTP2::class, 'property', 'memoBlock'],
            [Decoder_HTTP2::class, 'property', 'memo'],
            [Decoder_HTTP2::class, 'property', 'HPACKGen'],
            [Decoder_HTTP2::class, 'property', 'HPACKTotal'],
            [Decoder_HTTP2::class, 'property', 'Prime'],
         ];
         $bcViolations = [];
         foreach ($newSymbols as [$cls, $kind, $name]) {
            $Reflect = $kind === 'property'
               ? new ReflectionProperty($cls, $name)
               : new ReflectionClassConstant($cls, $name);
            if ($Reflect->isPrivate() === false) {
               $bcViolations[] = "{$cls}::{$name} ({$kind})";
            }
         }

         // GC roots delta === 0 & GC cycles === 0 (warmed 1st instance; safe under opcache.enable_cli=0)
         gc_collect_cycles();
         $WarmHPACK = new HPACK;
         $WarmH2 = new Decoder_HTTP2;
         unset($WarmHPACK, $WarmH2);
         $rootsBefore = gc_status()['roots'];
         for ($i = 0; $i < 5; $i++) {
            $P1 = new HPACK;
            $P2 = new Decoder_HTTP2;
            unset($P1, $P2);
         }
         $rootsDelta = gc_status()['roots'] - $rootsBefore;
         $cycles = gc_collect_cycles();

         // Memo-populated Decoder_HTTP2 frees cleanly under gc_disable() (both with and without disconnect())
         $ResGc = new Response(code: 200, body: 'g');
         $clearReclaim = Closure::bind(
            static function (TCP_Packages $C): void {
               $C->ReclaimableDecoder = null;
               $C->OffsetDecoder = null;
            },
            null,
            TCP_Packages::class
         );
         gc_collect_cycles();
         gc_disable();
         try {
            [$ConnGc1, , , $H2Gc1] = $newH2('10.44.6.1');
            $H2Gc1->decode($ConnGc1, $headersFrame(1, 'GET', '/gc-memo?a=1', [], true), strlen($headersFrame(1, 'GET', '/gc-memo?a=1', [], true)));
            $len = null;
            Encoder_HTTP2::frame($ResGc, 200, HTTP_Server_CLI::$Request, [], $ConnGc1, $len);
            $H2Gc1->decode($ConnGc1, $headersFrame(3, 'GET', '/gc-memo?a=1', [], true), strlen($headersFrame(3, 'GET', '/gc-memo?a=1', [], true)));
            $len = null;
            Encoder_HTTP2::frame($ResGc, 200, HTTP_Server_CLI::$Request, [], $ConnGc1, $len);
            $H2Gc1->disconnect();
            $ConnGc1->Decoder = null;
            $ConnGc1->decoded = null;
            $RefGc1 = WeakReference::create($H2Gc1);
            unset($H2Gc1);
            $freedDisconnected = $RefGc1->get() === null;

            // Memo-populated Decoder_HTTP2 dropped directly (still holding $memo[10] === $HPACK)
            [$ConnGc2, , , $H2Gc2] = $newH2('10.44.6.2');
            $H2Gc2->decode($ConnGc2, $headersFrame(1, 'GET', '/gc-direct?a=1', [], true), strlen($headersFrame(1, 'GET', '/gc-direct?a=1', [], true)));
            $len = null;
            Encoder_HTTP2::frame($ResGc, 200, HTTP_Server_CLI::$Request, [], $ConnGc2, $len);
            $H2Gc2->decode($ConnGc2, $headersFrame(3, 'GET', '/gc-direct?a=1', [], true), strlen($headersFrame(3, 'GET', '/gc-direct?a=1', [], true)));
            $len = null;
            Encoder_HTTP2::frame($ResGc, 200, HTTP_Server_CLI::$Request, [], $ConnGc2, $len);
            $hadMemoBeforeDrop = is_array($MemoProp->getValue($H2Gc2)) && is_array($MemoProp->getValue($H2Gc2)[11]);
            // Break transport back-refs cleanly before dropping without disconnect()
            Closure::bind(static function (Decoder_HTTP2 $D): void {
               $D->Package = null;
            }, null, Decoder_HTTP2::class)($H2Gc2);
            $clearReclaim($ConnGc2);
            $ConnGc2->Decoder = null;
            $ConnGc2->decoded = null;
            $RefGc2 = WeakReference::create($H2Gc2);
            $RefHPACK2 = WeakReference::create($H2Gc2->HPACK);
            unset($H2Gc2);
            $freedDirectWithMemo = $hadMemoBeforeDrop
               && $RefGc2->get() === null
               && $RefHPACK2->get() === null;
         }
         finally {
            if ($gcWasEnabled) {
               gc_enable();
            }
         }
         $cyclesAfterMemo = gc_collect_cycles();
         unset($ResGc);

         yield new Assertion(
            description: '6: HPACK (11 backed slots / 256 B bin with Redactable guard) & Decoder_HTTP2 (76 backed slots / 1,280 B bin) satisfy PATCH BC and leave 0 GC roots delta / 0 GC cycles under gc_disable()'
         )
            ->expect([
               'hpackSlots' => $hpackSlots,
               'hpackBinOk' => $hpackBytes <= 256,
               'h2Slots' => $h2Slots,
               'h2BinOk' => $h2Bytes <= 1_280,
               'bcViolations' => $bcViolations,
               'rootsDelta' => $rootsDelta,
               'cycles' => $cycles + $cyclesAfterMemo,
               'freedDisconnected' => $freedDisconnected,
               'freedDirectWithMemo' => $freedDirectWithMemo,
            ])
            ->to->be([
               'hpackSlots' => 11,
               'hpackBinOk' => true,
               'h2Slots' => 76,
               'h2BinOk' => true,
               'bcViolations' => [],
               'rootsDelta' => 0,
               'cycles' => 0,
               'freedDisconnected' => true,
               'freedDirectWithMemo' => true,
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
         $ThrowablesErrorsProp->setValue(null, $oldThrowablesErrors);
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         Decoder_HTTP2::$streams = $oldMaxStreams;
         Decoder_HTTP2::$list = $oldList;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         Decoder_HTTP2::$resets = $oldResets;
         Request::$allowedHosts = $oldAllowedHosts;
         Request::$maxBodySize = $oldMaxBodySize;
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
