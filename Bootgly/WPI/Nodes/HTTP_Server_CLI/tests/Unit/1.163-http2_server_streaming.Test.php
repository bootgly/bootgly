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


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SO_RCVBUF;
use const SO_SNDBUF;
use const SOL_SOCKET;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_key_exists;
use function count;
use function escapeshellarg;
use function fclose;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function hrtime;
use function ini_get;
use function ini_set;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function memory_get_usage;
use function microtime;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function ord;
use function pack;
use function rmdir;
use function shell_exec;
use function socket_import_stream;
use function socket_set_option;
use function str_contains;
use function str_repeat;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_pair;
use function stripos;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function uniqid;
use function unlink;
use function unpack;
use function var_dump;
use function var_export;
use Closure;
use Fiber;
use Generator;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Matcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Configs as RequestConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Causes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Failure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Stream as RawStream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\AccessLog;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\BodyParser;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Compression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\CSRF;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Decompression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\ETag;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Validator;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Validator\Sources;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;


/**
 * Phase 5 (`v1.6.0`) — HTTP/2 server streaming (`5a`, `5b`, `5c`):
 * - (1) `Router::route(..., stream: true)` (group inheritance, `stream: false` opt-out, `serve()`, shadowing, `cache:` refusal, `wire()` auto-warm), `Matcher` & `Request\Configs` streamed limits validation + slot invariance (`Decoder_HTTP2` === 76 backed slots);
 * - (2) `COMPLIANCE DEC-5` inbound HTTP/2 trailer field validation + valid trailer exposure on `$Request->Body->trailers`;
 * - (3) `5a` early answers (`RST_STREAM(NO_ERROR)`), 100 consecutive early `401`s on one connection with 0 reset-churn GOAWAY, and `hold()` counting early-dispatched streams;
 * - (4) `5b` safety traps (`input`/`fields`/`files`/`Body->raw`/`raw`/`receive`/`download` throw `LogicException`), `read()` outside `defer()`, and middleware contracts (`BodyParser`, `Decompression`, `CSRF`, `Validator`);
 * - (5) `5b` flow control (stream window reopens only on handler `read()`; connection window returns on arrival so unread uploads never stall sibling buffered requests);
 * - (6) `5b` integrity (`LengthMismatch` never returns EOF), dedicated streamed limits (`maxStreamBodySize`, `maxStreamIdleTime` with 16 KiB quantum defeating 1-byte drips, `maxStreamWallTime`), and 0-byte streamed routes;
 * - (7) `5c` full-duplex HTTP/2 streaming, independent window stalls (request stream window, response stream window, connection window), validated response trailers, post-head error reset, and `Response::open()` guards;
 * - (8) `5b`+`5c` HTTP/1.1 portability (`Body->read()` single-chunk fallback), HTTP/1.1 chunked `Writer` + trailers + TCP backpressure + keep-alive reuse + post-head truncation, and pooled `Request`/`Response` hygiene;
 * - (9) `5c` peer `RST_STREAM` / TCP disconnect cleanup across all 4 states (pre-head, mid-request-read, mid-response-write, mid-trailer) under both `evict: false` and `evict: true` → 0 leaked Fibers, 0 timers, 0 reserved `Buffers`/`Bodies` bytes.
 */
return new Test(
   description: 'Phase 5: HTTP/2 server streaming (5a early answers & DEC-5 trailers, 5b opt-in streamed requests & flow control, 5c full-duplex response Writer, backpressure, trailers & eviction)',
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
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldProduction = SAPI::$production;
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
      $oldMaxConnBody = Decoder_HTTP2::$maxConnectionBodySize;
      $oldWallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldResets = Decoder_HTTP2::$resets;
      $OldStreamed = Decoder_HTTP2::$Streamed;
      $oldStreamIdle = Decoder_HTTP2::$maxStreamIdleTime;
      $oldStreamWall = Decoder_HTTP2::$maxStreamWallTime;
      $oldStreamBodySize = Request::$maxStreamBodySize;
      $oldAllowedHosts = Request::$allowedHosts;
      $oldDeferredEviction = Response::$deferredEviction;
      $oldDeferredTimeout = Response::$deferredTimeout;

      $ResponsePoolProp = new ReflectionProperty(Response::class, 'Pool');
      $OldResponsePool = $ResponsePoolProp->getValue(null);
      $SelectFibersProp = new ReflectionProperty(Select::class, 'Fibers');
      $SelectSleepsProp = new ReflectionProperty(Select::class, 'Sleeps');
      $SelectTimersProp = new ReflectionProperty(Select::class, 'Timers');
      $DecoderPoolProp = new ReflectionProperty(Decoder_::class, 'Pool');
      $OldDecoderPool = $DecoderPoolProp->getValue(null);

      $callHold = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->hold(), null, Decoder_HTTP2::class);
      $callExpire = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->expire(), null, Decoder_HTTP2::class);
      $readIncompleteCount = Closure::bind(static fn (Decoder_HTTP2 $D): int => $D->incompleteCount, null, Decoder_HTTP2::class);
      $readBacklogRemaining = Closure::bind(
         static fn (Decoder_HTTP2 $D, int $sid): int => strlen($D->Streams[$sid]->backlog) - ($D->backlogOffsets[$sid]['offset'] ?? 0),
         null,
         Decoder_HTTP2::class
      );
      $callFlush = Closure::bind(
         static fn (Decoder_HTTP2 $D, Connection $C): bool => $D->flush($C),
         null,
         Decoder_HTTP2::class
      );

      $Sockets = [];
      $Live = [];
      $Select = null;
      $Collection = null;
      $portSeq = 57100;

      $open = static function (string $IP = '127.0.0.1') use (&$Sockets, &$Live, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Phase 5 test could not open UNIX socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         $Conn = new Connection($Pair[0], $IP, ++$portSeq, 0, false);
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

      $writeAll = static function (mixed $Peer, Connection $Conn, mixed $Sock, string $data): void {
         $len = strlen($data);
         $off = 0;
         while ($off < $len) {
            $n = @fwrite($Peer, substr($data, $off));
            if ($n === false || $n === 0) {
               $Conn->reading($Sock);
               continue;
            }
            $off += $n;
         }
         $Conn->reading($Sock);
         while (is_resource($Sock)) {
            $r = [$Sock];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 0, 0) !== 1) {
               break;
            }
            $Conn->reading($Sock);
         }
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

      $decodeHeaders = static function (string $block, null|HPACK $Codec = null): array {
         $HPACK = $Codec ?? new HPACK(4096);
         $list = $HPACK->decode($block, 65_536) ?? [];
         $map = [];
         foreach ($list as [$name, $value]) {
            if (isSet($map[$name])) {
               if (is_array($map[$name]) === false) {
                  $map[$name] = [$map[$name]];
               }
               $map[$name][] = $value;
            }
            else {
               $map[$name] = $value;
            }
         }

         return $map;
      };

      $headersFrame = static function (
         int $stream,
         string $method,
         string $path,
         array $extra = [],
         bool $endStream = false
      ): string {
         $list = [
            [':method', $method],
            [':scheme', 'http'],
            [':path', $path],
            [':authority', 'phase5.test'],
         ];
         foreach ($extra as $pair) {
            $list[] = $pair;
         }
         $flags = HTTP2::FLAG_END_HEADERS | ($endStream ? HTTP2::FLAG_END_STREAM : 0);

         return Frame::pack(HTTP2::FRAME_HEADERS, $flags, $stream, HPACK::encode($list));
      };

      $dataFrame = static function (int $stream, string $body, bool $endStream = false): string {
         return Frame::pack(HTTP2::FRAME_DATA, $endStream ? HTTP2::FLAG_END_STREAM : 0, $stream, $body);
      };

      $trailerFrame = static function (int $stream, array $pairs): string {
         return Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode($pairs)
         );
      };

      $newH2 = static function (string $IP = '127.0.0.1', null|int $initialWindow = null) use ($open, $drain): array {
         [$Conn, $Sock, $Peer] = $open($IP);
         $H2 = new Decoder_HTTP2;
         $Conn->Decoder = $H2;
         $Conn->decoded = $H2;
         $settingsPayload = $initialWindow === null ? '' : pack('nN', 0x4, $initialWindow);
         $preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $settingsPayload);
         $H2->decode($Conn, $preface, strlen($preface));
         $H2->outbox = '';
         $drain($Peer);

         return [$Conn, $Sock, $Peer, $H2];
      };

      $pumpReactor = static function (Select $Loop, int $ticks = 6): void {
         for ($i = 0; $i < $ticks; $i++) {
            $Loop->defer(microtime(true) + 0.002, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop = true;
            $Loop->loop();
         }
         // Keep `$Loop->loop = true` between test steps so `Evictions::evict()`
         // does not treat the test reactor as shutting down.
         $Loop->loop = true;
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
         Decoder_HTTP2::$Streamed = null;
         Decoder_HTTP2::$maxStreamIdleTime = 30;
         Decoder_HTTP2::$maxStreamWallTime = 300;
         Request::$maxStreamBodySize = 100 * 1024 * 1024;
         Request::$allowedHosts = [];
         Response::$deferredEviction = false;
         Response::$deferredTimeout = 0;

         $Server = new HTTP_Server_CLI;
         $Collection = new Connections($Server);
         $Select = new Select($Collection);
         $Select->loop = true;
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
         $DecoderPoolProp->setValue(null, null);

         // ==================================================================
         // (1) Router::route(..., stream: true), Matcher (canonical Router syntax),
         //     Request\Configs limits & slot invariance (Decoder_HTTP2=76, Body=7, Request=39, Stream=29)
         // ==================================================================
         $Matcher = new Matcher([
            'POST /upload',
            '/ping',
            'POST|PUT /files/:id<int>',
            'POST /alpha/:code<alpha>',
            'POST /alnum/:code<alphanum>',
            'POST /blobs/:id<uuid>',
            'POST /plain/:name',
            '/ingest/:path*',
            '/wild/*',
            '/items/:slug<slug>/data',
         ]);
         $CatchAllMatcher = new Matcher(['/*']);
         $matcherOk = $Matcher->match('POST', '/upload')
            && $Matcher->match('POST', '/upload/?x=1')
            && $Matcher->match('GET', '/upload') === false
            && $Matcher->match('GET', '/ping')
            && $Matcher->match('DELETE', '/ping')
            && $Matcher->match('PUT', '/files/42')
            && $Matcher->match('POST', '/files/99?raw=1')
            && $Matcher->match('PUT', '/files/abc') === false
            && $Matcher->match('DELETE', '/files/42') === false
            && $Matcher->match('POST', '/alpha/AbCd')
            && $Matcher->match('POST', '/alpha/Ab1') === false
            && $Matcher->match('POST', '/alnum/abc123')
            && $Matcher->match('POST', '/alnum/abc-123') === false
            && $Matcher->match('POST', '/blobs/123e4567-e89b-12d3-a456-426614174000')
            && $Matcher->match('POST', '/blobs/not-a-uuid') === false
            && $Matcher->match('POST', '/plain/any-segment_1')
            && $Matcher->match('POST', '/plain/a/b') === false
            && $Matcher->match('POST', '/ingest/a/b/c')
            && $Matcher->match('POST', '/ingest') === false
            && $Matcher->match('POST', "/ingest/a\nb") === false
            && $Matcher->match('POST', '/wild/x/y')
            && $Matcher->match('POST', '/wild') === false
            && $Matcher->match('PATCH', '/items/my_item-1/data')
            && $Matcher->match('PATCH', '/items/bad.slug/data') === false
            && $Matcher->match('GET', '') === false
            && $Matcher->match('GET', '?foo=bar') === false
            && $CatchAllMatcher->match('POST', '/')
            && $CatchAllMatcher->match('GET', '/anything/nested');

         $invalidPatterns = [
            '',
            'relative/path',
            'BOGUS /upload',
            'POST /upload?a=1',
            'POST /upload#frag',
            'POST /a//b',
            'POST /*/tail',
            'POST /foo*bar',
            'POST /a:b',
            'POST /:123',
            'POST /:*',
            'POST /:<int>',
            'POST /files/:id:int',
            'POST /items/:code:alnum',
            'POST /items/:code<alnum>',
            'POST /a/:bad<unknown>',
            'POST /ingest/:path*/tail',
            "POST /bad\npath",
         ];
         $rejectedCount = 0;
         foreach ($invalidPatterns as $bad) {
            try {
               new Matcher([$bad]);
            }
            catch (InvalidArgumentException) {
               $rejectedCount++;
            }
         }

         // @ Router::route(..., stream: true) — static, dynamic, inline regex,
         //   pre-set param regex, group inheritance, explicit `stream: false` opt-out,
         //   `serve()` non-streamed inside streamed group, overlapping buffered static &
         //   dynamic shadowing, unrelated bucket pruning (SEC-4), overridden static route,
         //   Registration::$stream, invalid regex refusal (SEC-9), rewind rollback & `cache:` refusal.
         $noop = static fn (Request $R, Response $S): Response => $S(code: 200, body: 'ok');
         $StreamRouter = new Router;
         $StreamRouter->Route->Params->code = '[A-Z]{3}';
         $StreamRouter->route('/upload', $noop, methods: 'POST', stream: true);
         $StreamRouter->route('/any-up', $noop, stream: true);
         $StreamRouter->route('/any-up', $noop, methods: 'GET', stream: false);
         // Actually overlaps `/files/:id<int>` on POST /files/42 (PUT /files/42 still streams!)
         $StreamRouter->route('/files/42', $noop, methods: 'POST');
         $StreamRouter->route('/files/:id<int>', $noop, methods: ['POST', 'PUT'], stream: true);
         // Buffered dynamic route shadowing a later streamed dynamic route in the same bucket (M25)
         $StreamRouter->route('/dyn/:id<int>', $noop, methods: 'POST');
         $StreamRouter->route('/dyn/:slug<slug>', $noop, methods: 'POST', stream: true);
         // Unrelated buffered dynamic route with custom regex must be pruned from Matcher (SEC-4)
         $StreamRouter->route('/admin/:tok(([a-z]+)+b)', $noop, methods: 'GET');
         $StreamRouter->route('/regex/:n(\d+)', $noop, methods: 'POST', stream: true);
         $StreamRouter->route('/preset/:code', $noop, methods: 'POST', stream: true);
         $StreamRouter->route('/override', $noop, methods: 'POST', stream: true);
         $StreamRouter->route('/override', $noop, methods: 'POST', stream: false);
         $StreamRouter->route('/ingest/:*', static function () use ($StreamRouter, $noop): Generator {
            yield $StreamRouter->route('chunks', $noop);
            yield $StreamRouter->route('status', $noop, stream: false);
            yield $StreamRouter->serve('ping', 'pong');
         }, methods: 'POST', stream: true);
         // Sibling non-streamed group after a streamed group must NOT inherit stream: true (M20)
         $StreamRouter->route('/plain-group/:*', static function () use ($StreamRouter, $noop): Generator {
            yield $StreamRouter->route('item', $noop);
         }, methods: 'POST');

         $cacheStreamRejected = false;
         try {
            $StreamRouter->route('/bad-cache-stream', $noop, methods: 'GET', cache: ['TTL' => 30], stream: true);
         }
         catch (InvalidArgumentException) {
            $cacheStreamRejected = true;
         }

         // Inherited group stream: true + child cache: throws during warm() and rolls back (M17b),
         // and restores $groupStream in finally so post-failure routes stay non-streamed (M20 / R2-F6)
         $BadGroupRouter = new Router;
         $BadGroupRouter->route('/bad-grp/:*', static function () use ($BadGroupRouter, $noop): Generator {
            yield $BadGroupRouter->route('cached', $noop, methods: 'GET', cache: ['TTL' => 30]);
         }, stream: true);
         $inheritedCacheRejected = false;
         try {
            $BadGroupRouter->warm();
         }
         catch (InvalidArgumentException) {
            $inheritedCacheRejected = $BadGroupRouter->cached === false && $BadGroupRouter->Streamed === null;
         }
         $BadGroupRouter->route('/after-fail', $noop, methods: 'POST');
         $afterFailReg = $BadGroupRouter->Routes[count($BadGroupRouter->Routes) - 1] ?? null;
         $inheritedCacheRejected = $inheritedCacheRejected
            && $afterFailReg !== null
            && $afterFailReg->path === '/after-fail'
            && $afterFailReg->stream === false;

         // R2-F1: buffered first-segment wildcard ($first, 0) ahead of streamed param-first ('', $segCount > 0)
         $WildParamRouter = new Router;
         $WildParamRouter->route('/foo/:rest*', $noop, methods: 'POST');
         $WildParamRouter->route('/:tenant/:id', $noop, methods: 'POST', stream: true);
         $WildParamRouter->warm();
         $wildParamShadowOk = $WildParamRouter->Streamed !== null
            && $WildParamRouter->Streamed->match('POST', '/foo/123') === false
            && $WildParamRouter->Streamed->match('POST', '/bar/123') === true;

         // Invalid pre-set regex containing unescaped delimiter '/' rejected at registration (SEC-9)
         $BadRegexRouter = new Router;
         $BadRegexRouter->Route->Params->bad = 'a/b';
         $badRegexRejected = false;
         try {
            $BadRegexRouter->route('/delim/:bad', $noop, methods: 'POST', stream: true);
         }
         catch (InvalidArgumentException) {
            $badRegexRejected = true;
         }

         // Method-specific buffered static shadowing agnostic streamed static with NO dynamic routes (M24)
         $StaticShadowRouter = new Router;
         $StaticShadowRouter->route('/agnostic', $noop, stream: true);
         $StaticShadowRouter->route('/agnostic', $noop, methods: 'GET', stream: false);
         $StaticShadowRouter->warm();
         $staticShadowOk = $StaticShadowRouter->Streamed !== null
            && $StaticShadowRouter->Streamed->match('POST', '/agnostic') === true
            && $StaticShadowRouter->Streamed->match('GET', '/agnostic') === false;

         // Router::rewind() / restore() rolls back streamed tables cleanly (M26)
         $RewindRouter = new Router;
         $RewindRouter->rewind();
         $RewindRouter->route('/abandoned', $noop, methods: 'POST', stream: true);
         $RewindRouter->rewind();
         $RewindRouter->route('/kept', $noop, methods: 'POST');
         $RewindRouter->warm();
         $rewindRollbackOk = $RewindRouter->Streamed === null;

         // Re-entrant warm() inside a route Generator preserves compiled $Streamed (C2-3)
         $ReentrantWarmRouter = new Router;
         $ReentrantWarmRouter->warm((static function () use ($ReentrantWarmRouter, $noop): Generator {
            yield $ReentrantWarmRouter->route('/re-warm', $noop, methods: 'POST', stream: true);
            $ReentrantWarmRouter->warm();
         })());
         $reentrantWarmOk = $ReentrantWarmRouter->Streamed !== null
            && $ReentrantWarmRouter->Streamed->match('POST', '/re-warm') === true;

         $StreamRouter->warm();
         $Compiled = $StreamRouter->Streamed;
         $MatcherDynamicProp = new ReflectionProperty(Matcher::class, 'dynamic');
         /** @var array<string,mixed> $compiledDynamic */
         $compiledDynamic = $Compiled !== null ? $MatcherDynamicProp->getValue($Compiled) : [];
         $unrelatedBucketPruned = isSet($compiledDynamic['admin']) === false;
         $registrationFlags = [];
         foreach ($StreamRouter->Routes as $Reg) {
            $registrationFlags[$Reg->path] = $Reg->stream;
         }
         $routerStreamOk = $Compiled !== null
            && $Compiled->match('POST', '/upload')
            && $Compiled->match('GET', '/upload') === false
            && $Compiled->match('POST', '/any-up')
            && $Compiled->match('GET', '/any-up') === false
            && $Compiled->match('POST', '/files/42') === false
            && $Compiled->match('PUT', '/files/42')
            && $Compiled->match('POST', '/files/99')
            && $Compiled->match('POST', '/files/abc') === false
            && $Compiled->match('POST', '/dyn/123') === false
            && $Compiled->match('POST', '/dyn/abc-slug')
            && $Compiled->match('POST', '/regex/123')
            && $Compiled->match('POST', '/regex/abc') === false
            && $Compiled->match('POST', '/preset/ABC')
            && $Compiled->match('POST', '/preset/abc') === false
            && $Compiled->match('POST', '/override') === false
            && $Compiled->match('POST', '/ingest/chunks')
            && $Compiled->match('GET', '/ingest/chunks') === false
            && $Compiled->match('POST', '/ingest/status') === false
            && $Compiled->match('POST', '/ingest/ping') === false
            && $Compiled->match('POST', '/plain-group/item') === false
            && ($registrationFlags['/upload'] ?? false) === true
            && ($registrationFlags['/files/42'] ?? true) === false
            && ($registrationFlags['/ingest/chunks'] ?? false) === true
            && ($registrationFlags['/ingest/status'] ?? true) === false
            && ($registrationFlags['/ingest/ping'] ?? true) === false
            && ($registrationFlags['/plain-group/item'] ?? true) === false
            && $unrelatedBucketPruned
            && $cacheStreamRejected
            && $inheritedCacheRejected
            && $badRegexRejected
            && $wildParamShadowOk
            && $staticShadowOk
            && $rewindRollbackOk
            && $reentrantWarmOk;

         // @ Router with no streamed routes (or only overridden-to-false) compiles to null
         $PlainRouter = new Router;
         $PlainRouter->route('/up', $noop, methods: 'POST', stream: true);
         $PlainRouter->route('/up', $noop, methods: 'POST', stream: false);
         $PlainRouter->warm();
         $plainNullOk = $PlainRouter->Streamed === null;

         // @ Catch-all streamed route shadowed by buffered static & dynamic routes
         $CatchRouter = new Router;
         $CatchRouter->route('/health', $noop, methods: 'GET');
         $CatchRouter->route('/items/:id<int>', $noop, methods: 'POST');
         $CatchRouter->route('/*', $noop, stream: true);
         $CatchRouter->warm();
         $catchShadowOk = $CatchRouter->Streamed !== null
            && $CatchRouter->Streamed->match('GET', '/health') === false
            && $CatchRouter->Streamed->match('POST', '/health') === true
            && $CatchRouter->Streamed->match('POST', '/items/7') === false
            && $CatchRouter->Streamed->match('POST', '/items/abc') === true
            && $CatchRouter->Streamed->match('POST', '/') === true;

         $badLimitsRejected = 0;
         foreach ([
            static fn (): RequestConfigs => new RequestConfigs(maxStreamBodySize: -1),
            static fn (): RequestConfigs => new RequestConfigs(maxStreamIdleTime: 0),
            static fn (): RequestConfigs => new RequestConfigs(maxStreamWallTime: 0),
         ] as $badLimit) {
            try {
               $badLimit();
            }
            catch (InvalidArgumentException) {
               $badLimitsRejected++;
            }
         }

         $callWire = Closure::bind(
            static function (HTTP_Server_CLI $S): void {
               $S->wire(0);
            },
            null,
            HTTP_Server_CLI::class
         );

         // @ wire() auto-warms inline Generator RequestReceived
         $ConfigServer = new HTTP_Server_CLI;
         $ConfigServer->configure(
            new Configs(host: '127.0.0.1', port: 8080, workers: 1),
            new RequestConfigs(maxStreamBodySize: 123_456, maxStreamIdleTime: 11, maxStreamWallTime: 77)
         );
         $ConfigServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               yield $Rt->route('/up', $noop, methods: 'POST', stream: true);
            }
         );
         $callWire($ConfigServer);
         $configuredOk = HTTP_Server_CLI::$Router->cached === true
            && Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('POST', '/up')
            && Request::$maxStreamBodySize === 123_456
            && Decoder_HTTP2::$maxStreamIdleTime === 11
            && Decoder_HTTP2::$maxStreamWallTime === 77;

         // @ __construct() clears stale Decoder_HTTP2::$Streamed, and loading() + wire() auto-wire &
         //   auto-warm direct $Router->route() in production Modes::Daemon with unset SAPI::$Handler (L3-F1 / C2-1 / M30)
         $DirectServer = new HTTP_Server_CLI(Mode: Modes::Daemon);
         $resetOnConstructOk = Decoder_HTTP2::$Streamed === null;
         $DirectServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $DirectServer::$Router->route('/direct', $noop, methods: 'PUT', stream: true);
         $callWire($DirectServer);
         $directInProcessOk = HTTP_Server_CLI::$Router->cached === true
            && Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('PUT', '/direct')
            && Decoder_HTTP2::$Streamed->match('GET', '/direct') === false;
         $daemonProbe = 'require ' . var_export(BOOTGLY_ROOT_DIR . 'autoboot.php', true) . ';'
            . 'use Bootgly\API\Endpoints\Server\Modes;'
            . 'use Bootgly\API\Workables\Server as SAPI;'
            . 'use Bootgly\WPI\Nodes\HTTP_Server_CLI;'
            . 'use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;'
            . 'use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;'
            . 'use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;'
            . 'use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;'
            . 'use const Bootgly\WPI;'
            . 'use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;'
            // Standalone Router::routing() before any HTTP_Server_CLI sets WPI::$Router must not throw
            . '$W = WPI; $W->Request = new Request; $W->Response = new Response;'
            . '$Solo = new Router;'
            . '$Solo->route("/solo", static fn (Request $R, Response $P): Response => $P(code: 200), methods: "POST", stream: true);'
            . 'foreach ($Solo->routing() as $_) {}'
            . '$soloOk = $Solo->cached && Decoder_HTTP2::$Streamed === null;'
            . '$S = new HTTP_Server_CLI(Mode: Modes::Daemon);'
            . '$S->configure(new Configs(host: "127.0.0.1", port: 8080, workers: 1));'
            . '$S::$Router->route("/direct", static fn (Request $R, Response $P): Response => $P(code: 200), methods: "PUT", stream: true);'
            . 'Closure::bind(static function (HTTP_Server_CLI $X): void { $X->loading(); $X->wire(0); }, null, HTTP_Server_CLI::class)($S);'
            . 'echo ($soloOk && isSet(SAPI::$Handler) && HTTP_Server_CLI::$Router->cached && Decoder_HTTP2::$Streamed !== null && Decoder_HTTP2::$Streamed->match("PUT", "/direct") && Decoder_HTTP2::$Streamed->match("GET", "/direct") === false) ? "OK" : "FAIL";';
         $daemonOut = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($daemonProbe));
         $directWireOk = $directInProcessOk && trim((string) $daemonOut) === 'OK';

         // @ wire() auto-warms delegating Generator-returning closure (SEC-3) & Router::load() single/multi-set (M29)
         $DelegateServer = new HTTP_Server_CLI;
         $DelegateServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $mount = static function (Router $Rt) use ($noop): Generator {
            yield $Rt->route('/delegated', $noop, methods: 'POST', stream: true);
         };
         $DelegateServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static fn (Request $R, Response $S, Router $Rt): Generator => $mount($Rt)
         );
         $callWire($DelegateServer);
         $delegateWireOk = HTTP_Server_CLI::$Router->cached === true
            && Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('POST', '/delegated');

         $loadDir = sys_get_temp_dir() . '/bootgly-h2-load-' . uniqid('', true);
         $loadWireOk = false;
         try {
            mkdir("{$loadDir}/routes", 0700, true);
            file_put_contents(
               "{$loadDir}/routes/one.routes.php",
               "<?php\nreturn static function (\\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Request \$R, \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response \$S, \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Router \$Rt): \\Generator {\n"
               . "   yield \$Rt->route('/loaded-one', static fn (): \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response => \$S(code: 200), methods: 'POST', stream: true);\n"
               . "};\n"
            );
            file_put_contents(
               "{$loadDir}/routes/two.routes.php",
               "<?php\nreturn static function (\\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Request \$R, \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response \$S, \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Router \$Rt): \\Generator {\n"
               . "   yield \$Rt->route('/loaded-two', static fn (): \\Bootgly\\WPI\\Nodes\\HTTP_Server_CLI\\Response => \$S(code: 200), methods: 'PUT', stream: true);\n"
               . "};\n"
            );
            file_put_contents("{$loadDir}/router.index.php", "<?php\nreturn ['one'];\n");
            $LoadSingle = new HTTP_Server_CLI;
            $LoadSingle->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
            $LoadSingle->on(HTTP_Server_CLI\Events::RequestReceived, $LoadSingle::$Router->load($loadDir));
            $callWire($LoadSingle);
            $singleOk = HTTP_Server_CLI::$Router->cached === true
               && Decoder_HTTP2::$Streamed !== null
               && Decoder_HTTP2::$Streamed->match('POST', '/loaded-one');

            file_put_contents("{$loadDir}/router.index.php", "<?php\nreturn ['one', 'two'];\n");
            $LoadMulti = new HTTP_Server_CLI;
            $LoadMulti->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
            $LoadMulti->on(HTTP_Server_CLI\Events::RequestReceived, $LoadMulti::$Router->load($loadDir));
            $callWire($LoadMulti);
            $multiOk = HTTP_Server_CLI::$Router->cached === true
               && Decoder_HTTP2::$Streamed !== null
               && Decoder_HTTP2::$Streamed->match('POST', '/loaded-one')
               && Decoder_HTTP2::$Streamed->match('PUT', '/loaded-two');

            $loadWireOk = $singleOk && $multiOk;
         }
         finally {
            foreach (["{$loadDir}/routes/one.routes.php", "{$loadDir}/routes/two.routes.php", "{$loadDir}/router.index.php"] as $f) {
               if (is_file($f)) {
                  unlink($f);
               }
            }
            if (is_dir("{$loadDir}/routes")) {
               rmdir("{$loadDir}/routes");
            }
            if (is_dir($loadDir)) {
               rmdir($loadDir);
            }
         }
         $delegateWireOk = $delegateWireOk && $loadWireOk;

         // @ wire() safely rolls back throwing, Response-yielding, and 0-route Generators (SEC-1)
         //   and skips warm-up under Encoder_Testing (C2-6)
         $GuardServer1 = new HTTP_Server_CLI;
         $GuardServer1->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $GuardServer1->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt): Generator {
               yield $S->defer(static function (): void {});
            }
         );
         $callWire($GuardServer1);
         $wireThrowRollbackOk = HTTP_Server_CLI::$Router->cached === false && Decoder_HTTP2::$Streamed === null;

         $GuardServer2 = new HTTP_Server_CLI;
         $GuardServer2->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $GuardServer2->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               if ($R->URI === '') {
                  yield $S(code: 404, body: 'early');
                  return;
               }
               yield $Rt->route('/api', $noop, methods: 'GET');
            }
         );
         $callWire($GuardServer2);
         $wireEarlyYieldRollbackOk = HTTP_Server_CLI::$Router->cached === false && HTTP_Server_CLI::$Router->Routes === [];

         $GuardServer3 = new HTTP_Server_CLI;
         $GuardServer3->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $GuardServer3->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               if ($R->URI === '') {
                  return;
               }
               yield $Rt->route('/api', $noop, methods: 'GET');
            }
         );
         $callWire($GuardServer3);
         $wireEmptyRollbackOk = HTTP_Server_CLI::$Router->cached === false;

         // @ R3-F1: conditional cold Generator delegating `yield from $Router->routing()`
         //   must NOT commit an empty 0-route warmed Router
         $GuardServer4 = new HTTP_Server_CLI;
         $GuardServer4->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $GuardServer4->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               if ($R->URI !== '') {
                  yield $Rt->route('/hello', $noop, methods: 'GET');
               }
               yield from $Rt->routing();
            }
         );
         $callWire($GuardServer4);
         $wireEmptyRollbackOk = $wireEmptyRollbackOk
            && HTTP_Server_CLI::$Router->cached === false
            && HTTP_Server_CLI::$Router->Routes === [];

         // @ R3-F2 / R4-F2 / R4-F4: wire() rollback reverts `$Router` in-place preserving
         //   BOTH `$Router` identity (captured `use ($Router)` pre-registered groups) and
         //   `$Router->Route` identity (pre-bound non-static closures), restoring Params,
         //   path, Middlewares, and even a replaced `$Rt->Route = new Route`
         $BoundServer = new HTTP_Server_CLI;
         $BoundServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $OrigBoundRouter = $BoundServer::$Router;
         $OrigRoute = $OrigBoundRouter->Route;
         $boundSeen = '';
         $groupPanelSeen = false;
         $groupFlattenCount = 0;
         $OrigBoundRouter->route('/pre/:id', function (Request $Req, Response $Res) use (&$boundSeen): Response {
            $boundSeen = "{$this->Params->id}:{$this->path}";
            return $Res(code: 200, body: $boundSeen);
         }, methods: 'GET');
         $OrigBoundRouter->route('/admin/:*', static function () use ($OrigBoundRouter, &$groupPanelSeen, &$groupFlattenCount): Generator {
            $groupFlattenCount++;
            yield $OrigBoundRouter->route('panel', static function (Request $Req, Response $Res) use (&$groupPanelSeen): Response {
               $groupPanelSeen = true;
               return $Res(code: 200, body: 'ADMIN-OK');
            }, methods: 'GET');
         });
         $DummyRouteMw = new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }
         };
         $BoundServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop, $DummyRouteMw): Generator {
               if ($R->URI === '') {
                  $Rt->Route->Params->poison = 'LEAK';
                  $Rt->Route->path = '/poisoned';
                  $Rt->Route->Middlewares = [$DummyRouteMw];
                  $Rt->Route = new Router\Route;
                  yield $S(code: 404, body: 'early');
                  return;
               }
               yield $Rt->route('/app', $noop, methods: 'GET');
            }
         );
         $callWire($BoundServer);
         // R4-F3: group closure must NOT have been flattened during aborted wire()
         $r3f2RolledBack = HTTP_Server_CLI::$Router === $OrigBoundRouter
            && HTTP_Server_CLI::$Router->cached === false
            && $groupFlattenCount === 0
            && HTTP_Server_CLI::$Router->Route === $OrigRoute
            && HTTP_Server_CLI::$Router->Route->Params->poison === null
            && HTTP_Server_CLI::$Router->Route->path === ''
            && HTTP_Server_CLI::$Router->Route->Middlewares === [];
         $BoundReq = new Request;
         (Closure::bind(static function (Request $Req): void {
            $Req->method = 'GET';
            $Req->URI = '/pre/42';
         }, null, Request::class))($BoundReq);
         $WPI->Request = $BoundReq;
         $WPI->Response = new Response;
         $BoundGen = (SAPI::$Handler)($BoundReq, $WPI->Response, HTTP_Server_CLI::$Router);
         foreach (HTTP_Server_CLI::$Router->routing($BoundGen) as $_) {
         }
         $AdminReq = new Request;
         (Closure::bind(static function (Request $Req): void {
            $Req->method = 'GET';
            $Req->URI = '/admin/panel';
         }, null, Request::class))($AdminReq);
         $WPI->Request = $AdminReq;
         $WPI->Response = new Response;
         HTTP_Server_CLI::$Router->resolve();
         $wireRollbackRouteBindOk = $r3f2RolledBack
            && $boundSeen === '42:/pre/42'
            && $groupPanelSeen === true
            && $groupFlattenCount === 1;

         // @ R4-F1: pre-registered pending group + conditional 0-route Generator (and
         //   `yield from $Router->routing()`) must NOT flatten/commit prematurely,
         //   and an empty new group with 0 routes rolls back; sub-Generator
         //   `yield from $Router->routing($subGen)` warms cleanly (R4-F4)
         $PreGrpServer = new HTTP_Server_CLI;
         $PreGrpServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $PreGrpRouter = $PreGrpServer::$Router;
         $preGrpFlattens = 0;
         $PreGrpRouter->route('/pre-grp/:*', static function () use ($PreGrpRouter, $noop, &$preGrpFlattens): Generator {
            $preGrpFlattens++;
            yield $PreGrpRouter->route('item', $noop, methods: 'GET');
         });
         $PreGrpServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               if ($R->URI !== '') {
                  yield $Rt->route('/dyn-app', $noop, methods: 'GET');
               }
               yield from $Rt->routing();
            }
         );
         $callWire($PreGrpServer);
         $r4f1Ok = HTTP_Server_CLI::$Router->cached === false && $preGrpFlattens === 0;

         $EmptyGrpServer = new HTTP_Server_CLI;
         $EmptyGrpServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $EmptyGrpServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt): Generator {
               yield $Rt->route('/empty-grp/:*', static function (): Generator {
                  if (false) {
                     yield false;
                  }
               });
            }
         );
         $callWire($EmptyGrpServer);
         $r4f1Ok = $r4f1Ok && HTTP_Server_CLI::$Router->cached === false && HTTP_Server_CLI::$Router->Routes === [];

         $SubGenServer = new HTTP_Server_CLI;
         $SubGenServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $SubGenServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               yield from $Rt->routing((static function () use ($Rt, $noop): Generator {
                  yield $Rt->route('/sub-stream', $noop, methods: 'POST', stream: true);
               })());
            }
         );
         $callWire($SubGenServer);
         $r4f1Ok = $r4f1Ok
            && HTTP_Server_CLI::$Router->cached === true
            && Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('POST', '/sub-stream') === true;
         $wireRollbackRouteBindOk = $wireRollbackRouteBindOk && $r4f1Ok;

         // @ R3-F3: pre-start `Router::intercept()` middlewares do NOT leak onto `SAPI::$Handler` routes
         $MwServer = new HTTP_Server_CLI;
         $MwServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $mwLog = [];
         $PreMw = new class ($mwLog) implements Middleware {
            // * Data
            /** @var array<int,string> */
            public array $log;
            /** @param array<int,string> $log */
            public function __construct (array &$log)
            {
               $this->log = &$log;
            }
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Request $Request */
               $this->log[] = $Request->URI;
               return $Next($Request, $Response);
            }
         };
         $MwServer::$Router->intercept($PreMw);
         $MwServer::$Router->route('/admin', $noop, methods: 'GET');
         $MwServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               yield $Rt->route('/public', $noop, methods: 'GET');
            }
         );
         $callWire($MwServer);
         foreach (['/admin', '/public'] as $probeUri) {
            $MwReq = new Request;
            (Closure::bind(static function (Request $Req, string $u): void {
               $Req->method = 'GET';
               $Req->URI = $u;
            }, null, Request::class))($MwReq, $probeUri);
            $WPI->Request = $MwReq;
            $WPI->Response = new Response;
            $MwServer::$Router->resolve();
         }
         $wireMiddlewareIsolatedOk = $mwLog === ['/admin'];

         $TestingServer = new HTTP_Server_CLI(Mode: Modes::Test);
         $TestingServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $testingRan = false;
         Decoder_HTTP2::$Streamed = new Matcher(['POST /stale']);
         $TestingServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop, &$testingRan): Generator {
               $testingRan = true;
               yield $Rt->route('/t', $noop, methods: 'POST', stream: true);
            }
         );
         $callWire($TestingServer);
         $testingWireSkippedOk = $testingRan === false
            && HTTP_Server_CLI::$Router->cached === false
            && Decoder_HTTP2::$Streamed === null;

         // @ R2-F2: pre-populated $Router->route('/pre') + explicit Generator on(RequestReceived)
         //   drains BOTH /pre and /app instead of locking $Router early with only /pre
         $HybridServer = new HTTP_Server_CLI;
         $HybridServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $HybridServer::$Router->route('/pre', $noop, methods: 'GET');
         $HybridServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop): Generator {
               yield $Rt->route('/app', $noop, methods: 'POST', stream: true);
            }
         );
         $callWire($HybridServer);
         $hybridPaths = [];
         foreach (HTTP_Server_CLI::$Router->Routes as $Reg) {
            $hybridPaths[$Reg->path] = true;
         }
         $hybridWireOk = HTTP_Server_CLI::$Router->cached === true
            && isSet($hybridPaths['/pre'], $hybridPaths['/app'])
            && Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('POST', '/app') === true;

         // @ R2-F4: cold Generator ending with `yield from $Router->routing()` warms without
         //   executing `/` or `/*` handlers before a client connects, and leaves Stream 1 active
         $catchAllBootCalls = 0;
         $YieldRoutingServer = new HTTP_Server_CLI;
         $YieldRoutingServer->configure(new Configs(host: '127.0.0.1', port: 8080, workers: 1));
         $YieldRoutingServer->on(
            HTTP_Server_CLI\Events::RequestReceived,
            static function (Request $R, Response $S, Router $Rt) use ($noop, &$catchAllBootCalls): Generator {
               yield $Rt->route('/up', $noop, methods: 'POST', stream: true);
               yield $Rt->route('/*', static function (Request $Req, Response $Res) use (&$catchAllBootCalls): Response {
                  $catchAllBootCalls++;
                  return $Res(code: 200, body: 'catch');
               });
               yield from $Rt->routing();
            }
         );
         $callWire($YieldRoutingServer);
         $yieldRoutingWireOk = $catchAllBootCalls === 0
            && Router::$Warming === null
            && HTTP_Server_CLI::$Router->cached === true
            && Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('POST', '/up') === true;

         // @ R2-F3: Encoder_Testing::encode() clears Decoder_HTTP2::$Streamed AFTER user dispatch
         //   so Test 0's streamed Router never leaks into Test 1's HTTP/2 HEADERS decode
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         HTTP_Server_CLI::$Response = new Response;
         $WPI->Response = HTTP_Server_CLI::$Response;
         Decoder_HTTP2::$Streamed = null;
         SAPI::$Handler = static function (Request $Req, Response $Res, Router $Rt) use ($noop): Generator {
            yield $Rt->route('/t0-stream', $noop, methods: 'POST', stream: true);
         };
         [$ConnEncT, $SockEncT, $PeerEncT] = $newH2('10.50.1.99');
         $writeAll($PeerEncT, $ConnEncT, $SockEncT, Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/t0-stream'],
               [':authority', 'localhost'],
            ])
         ));
         $encoderTestingClearedOk = Decoder_HTTP2::$Streamed === null;
         @fclose($PeerEncT);
         @fclose($SockEncT);

         // @ Router::routing() clears stale Decoder_HTTP2::$Streamed on active server Router (SEC-5)
         //   while standalone scratch Router does not clobber active server Decoder_HTTP2::$Streamed (C2-6)
         $ActiveRouter = new Router;
         HTTP_Server_CLI::$Router = $ActiveRouter;
         $WPI->Router = $ActiveRouter;
         Decoder_HTTP2::$Streamed = new Matcher(['POST /stale']);
         $ActiveRouter->route('/buffered', $noop, methods: 'POST');
         foreach ($ActiveRouter->routing() as $_) {
         }
         $routingClearedStaleOk = Decoder_HTTP2::$Streamed === null;
         Decoder_HTTP2::$Streamed = new Matcher(['POST /keep']);
         $ScratchRouter = new Router;
         $ScratchRouter->route('/scratch', $noop, methods: 'POST', stream: true);
         foreach ($ScratchRouter->routing() as $_) {
         }
         $scratchIsolatedOk = Decoder_HTTP2::$Streamed !== null
            && Decoder_HTTP2::$Streamed->match('POST', '/keep') === true
            && Decoder_HTTP2::$Streamed->match('POST', '/scratch') === false;

         // Restore server pointers altered by test servers above
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_;
         HTTP_Server_CLI::$Router = $Router;
         HTTP_Server_CLI::$Response = new Response;
         $WPI->Router = $Router;
         $WPI->Response = HTTP_Server_CLI::$Response;
         Decoder_HTTP2::$Streamed = null;
         Request::$maxStreamBodySize = 100 * 1024 * 1024;
         Decoder_HTTP2::$maxStreamIdleTime = 30;
         Decoder_HTTP2::$maxStreamWallTime = 300;

         // Hot-object backed instance slot invariants
         $countSlots = static function (string $class): int {
            /** @var class-string $class */
            $slots = 0;
            foreach ((new ReflectionClass($class))->getProperties() as $Prop) {
               if ($Prop->isStatic() === false && $Prop->isVirtual() === false) {
                  $slots++;
               }
            }
            return $slots;
         };

         yield new Assertion(
            description: '1: Router::route(stream:), canonical Matcher grammar, wire()/loading() auto-warm, Request\\Configs validation & hot-object slot invariants'
         )
            ->expect([
               'matcher' => $matcherOk,
               'invalidRejected' => $rejectedCount,
               'routerStream' => $routerStreamOk,
               'plainNull' => $plainNullOk,
               'catchShadow' => $catchShadowOk,
               'badLimitsRejected' => $badLimitsRejected,
               'configured' => $configuredOk,
               'resetOnConstruct' => $resetOnConstructOk,
               'directWire' => $directWireOk,
               'delegateWire' => $delegateWireOk,
               'wireRollback' => $wireThrowRollbackOk
                  && $wireEarlyYieldRollbackOk
                  && $wireEmptyRollbackOk
                  && $wireRollbackRouteBindOk
                  && $wireMiddlewareIsolatedOk,
               'testingWireSkipped' => $testingWireSkippedOk,
               'hybridWire' => $hybridWireOk,
               'yieldRoutingWire' => $yieldRoutingWireOk,
               'encoderTestingCleared' => $encoderTestingClearedOk,
               'routingSync' => $routingClearedStaleOk && $scratchIsolatedOk,
               'h2Slots' => $countSlots(Decoder_HTTP2::class),
               'bodySlots' => $countSlots(Body::class),
               'reqSlots' => $countSlots(Request::class),
               'streamSlots' => $countSlots(Stream::class),
            ])
            ->to->be([
               'matcher' => true,
               'invalidRejected' => count($invalidPatterns),
               'routerStream' => true,
               'plainNull' => true,
               'catchShadow' => true,
               'badLimitsRejected' => 3,
               'configured' => true,
               'resetOnConstruct' => true,
               'directWire' => true,
               'delegateWire' => true,
               'wireRollback' => true,
               'testingWireSkipped' => true,
               'hybridWire' => true,
               'yieldRoutingWire' => true,
               'encoderTestingCleared' => true,
               'routingSync' => true,
               'h2Slots' => 76,
               'bodySlots' => 7,
               'reqSlots' => 41,
               'streamSlots' => 29,
            ])
            ->assert();

         // ==================================================================
         // (2) COMPLIANCE DEC-5: invalid trailer fields rejected with PROTOCOL_ERROR
         //     + valid trailers captured on streamed requests
         // ==================================================================
         Decoder_HTTP2::$Streamed = null;
         [$Conn2, $Sock2, $Peer2, $H22] = $newH2('10.50.2.1');
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: "ok:{$Req->input}");

         $badTrailers = [
            'pseudo' => [[':status', '200']],
            'uppercase' => [['X-Check', 'abc']],
            'space_name' => [['bad name', 'abc']],
            'ctl_nul' => [['x-val', "a\x00b"]],
            'ctl_lf' => [['x-val', "a\nb"]],
            'connection' => [['connection', 'close']],
            'keep-alive' => [['keep-alive', 'timeout=5']],
            'proxy-connection' => [['proxy-connection', 'keep-alive']],
            'transfer-encoding' => [['transfer-encoding', 'chunked']],
            'upgrade' => [['upgrade', 'h2c']],
            'te' => [['te', 'trailers']],
            'host' => [['host', 'evil.test']],
            'trailer' => [['trailer', 'x-a']],
            'content-length' => [['content-length', '5']],
            'leading_sp' => [['x-val', ' abc']],
            'leading_tab' => [['x-val', "\tabc"]],
            'trailing_sp' => [['x-val', 'abc ']],
            'trailing_tab' => [['x-val', "abc\t"]],
         ];
         $dec5Rejected = 0;
         $sid = 1;
         $batch = 0;
         foreach ($badTrailers as $pairs) {
            // Interleave a valid stream every 4 rejections so H-HSC-21's
            // consecutive-abort DoS cap (8 without completion) does not close
            // the connection while we verify all 14 RFC 9113/9110 rules.
            if ($batch % 4 === 0) {
               fwrite(
                  $Peer2,
                  $headersFrame($sid, 'POST', '/buffered', [], false)
                  . $dataFrame($sid, 'ok', true)
               );
               $Conn2->reading($Sock2);
               $drain($Peer2);
               $sid += 2;
            }
            $batch++;
            fwrite(
               $Peer2,
               $headersFrame($sid, 'POST', '/buffered', [], false)
               . $dataFrame($sid, 'hello', false)
               . $trailerFrame($sid, $pairs)
            );
            $Conn2->reading($Sock2);
            $wire = $drain($Peer2);
            [$frames] = $parseFrames($wire);
            foreach ($frames as $fr) {
               if (
                  $fr['type'] === HTTP2::FRAME_RST_STREAM
                  && $fr['stream'] === $sid
                  && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Protocol->value
               ) {
                  $dec5Rejected++;
                  break;
               }
            }
            $sid += 2;
         }
         // Connection must still be alive after all bad-trailer stream resets!
         fwrite(
            $Peer2,
            $headersFrame($sid, 'POST', '/buffered', [], false)
            . $dataFrame($sid, 'alive', false)
            . $trailerFrame($sid, [['x-checksum', 'sha256=ok']])
         );
         $Conn2->reading($Sock2);
         $aliveWire = $drain($Peer2);
         [$aliveFrames] = $parseFrames($aliveWire);
         $aliveBody = '';
         foreach ($aliveFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === $sid) {
               $aliveBody .= $fr['payload'];
            }
         }
         $Conn2->close();

         yield new Assertion(
            description: '2: COMPLIANCE DEC-5 rejects every forbidden/malformed trailer field with RST_STREAM(PROTOCOL_ERROR) while keeping connection alive'
         )
            ->expect([
               'rejected' => $dec5Rejected,
               'alive' => $aliveBody,
            ])
            ->to->be([
               'rejected' => count($badTrailers),
               'alive' => 'ok:alive',
            ])
            ->assert();

         // ==================================================================
         // (3) 5a: Early answers emit RST_STREAM(NO_ERROR), 100 consecutive early
         //     401s on ONE connection cause 0 GOAWAY / 0 churn, and hold() counts early dispatch
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /auth-upload', 'POST /hold-check']);
         [$Conn3, $Sock3, $Peer3, $H23] = $newH2('10.50.3.1');
         $holdDuringEarly = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H23, $callHold, &$holdDuringEarly): Response {
            if ($Req->URI === '/hold-check') {
               $holdDuringEarly = $callHold($H23);

               return $Res(code: 401, body: 'denied');
            }

            return $Res(code: 401, body: 'unauthorized');
         };

         // Check hold() on early-dispatched stream before END_STREAM
         fwrite($Peer3, $headersFrame(1, 'POST', '/hold-check', [], false));
         $Conn3->reading($Sock3);
         $drain($Peer3);
         // Send late DATA + late RST_STREAM on stream 1 (in-flight from client before it saw 401)
         fwrite(
            $Peer3,
            $dataFrame(1, str_repeat('x', 4096), false)
            . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))
         );
         $Conn3->reading($Sock3);
         $drain($Peer3);

         // 100 consecutive early 401s (exceeds $resets = 64) with in-flight DATA frames!
         $early401Count = 0;
         $earlyRstNoError = 0;
         $goawaySeen = false;
         $Dec3 = new HPACK(4096);
         for ($i = 0; $i < 100; $i++) {
            $streamId = 3 + ($i * 2);
            fwrite(
               $Peer3,
               $headersFrame($streamId, 'POST', '/auth-upload', [['content-length', '1024']], false)
               . $dataFrame($streamId, str_repeat('u', 512), false)
               . $dataFrame($streamId, str_repeat('v', 512), true)
            );
            $Conn3->reading($Sock3);
            $wire = $drain($Peer3);
            [$frames] = $parseFrames($wire);
            $got401 = false;
            $gotNoErr = false;
            foreach ($frames as $fr) {
               if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
                  $goawaySeen = true;
               }
               if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === $streamId) {
                  $hdrs = $decodeHeaders($fr['payload'], $Dec3);
                  if (($hdrs[':status'] ?? '') === '401') {
                     $got401 = true;
                  }
               }
               if (
                  $fr['type'] === HTTP2::FRAME_RST_STREAM
                  && $fr['stream'] === $streamId
                  && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::None->value
               ) {
                  $gotNoErr = true;
               }
            }
            if ($got401) {
               $early401Count++;
            }
            if ($gotNoErr) {
               $earlyRstNoError++;
            }
         }
         // Connection still alive for stream 203!
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'still-open');
         fwrite($Peer3, $headersFrame(203, 'GET', '/alive', [], true));
         $Conn3->reading($Sock3);
         $wireAfter100 = $drain($Peer3);
         [$framesAfter100] = $parseFrames($wireAfter100);
         $bodyAfter100 = '';
         foreach ($framesAfter100 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 203) {
               $bodyAfter100 .= $fr['payload'];
            }
         }
         $incompleteAfter100 = $readIncompleteCount($H23);
         $Conn3->close();

         yield new Assertion(
            description: '3: 5a early answers emit RST_STREAM(NO_ERROR), 100 consecutive early 401s cause 0 GOAWAY/churn, and hold() counts early dispatch'
         )
            ->expect([
               'holdEarly' => $holdDuringEarly,
               'early401' => $early401Count,
               'rstNoError' => $earlyRstNoError,
               'goaway' => $goawaySeen,
               'incompleteCount' => $incompleteAfter100,
               'after100' => $bodyAfter100,
            ])
            ->to->be([
               'holdEarly' => true,
               'early401' => 100,
               'rstNoError' => 100,
               'goaway' => false,
               'incompleteCount' => 0,
               'after100' => 'still-open',
            ])
            ->assert();

         // ==================================================================
         // (4) 5b safety traps + read() outside defer + middleware integration
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /traps', 'POST /mw-bp', 'POST /mw-other']);
         [$Conn4, $Sock4, $Peer4, $H24] = $newH2('10.50.4.1');
         $traps = [];
         $mwChecks = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$traps, &$mwChecks): Response {
            if ($Req->URI === '/traps') {
               $accessors = [
                  'input' => static fn (): mixed => $Req->input,
                  'fields' => static fn (): mixed => $Req->fields,
                  'files' => static fn (): mixed => $Req->files,
                  'body_raw' => static fn (): mixed => $Req->Body->raw,
                  'req_raw' => static fn (): mixed => $Req->raw,
                  'input_fn' => static fn (): mixed => $Req->input(),
                  'receive' => static fn (): mixed => $Req->receive(),
                  'download' => static fn (): mixed => $Req->download(),
                  'read_sync' => static fn (): mixed => $Req->Body->read(),
               ];
               foreach ($accessors as $k => $fn) {
                  try {
                     $fn();
                     $traps[$k] = 'no-throw';
                  }
                  catch (LogicException) {
                     $traps[$k] = LogicException::class;
                  }
               }

               return $Res(code: 200, body: 'traps-checked');
            }

            if ($Req->URI === '/mw-other') {
               $Next = static fn (object $R, object $S): object => $S(code: 200, body: 'passed');
               // Decompression passes through stream: true when Content-Encoding is absent
               $Decomp = new Decompression;
               $rDecomp = $Decomp->process($Req, $Res, $Next);
               $mwChecks['decompression_passthrough'] = ($rDecomp instanceof Response && $rDecomp->code === 200)
                  ? 'ok'
                  : 'fail';
               // Decompression STILL throws LogicException on stream: true WITH Content-Encoding
               $Req->Header->append('Content-Encoding', 'gzip');
               try {
                  $Decomp->process($Req, $Res, $Next);
                  $mwChecks['decompression'] = 'no-throw';
               }
               catch (LogicException $E) {
                  $mwChecks['decompression'] = str_contains($E->getMessage(), 'Decompression')
                     ? 'threw-named'
                     : $E->getMessage();
               }
               $Req->Header->remove('Content-Encoding');

               foreach ([
                  'csrf' => new CSRF,
                  'validator_fields' => new Validator([], Sources::Fields),
                  'validator_files' => new Validator([], Sources::Files),
               ] as $name => $Mw) {
                  try {
                     $Mw->process($Req, $Res, $Next);
                     $mwChecks[$name] = 'no-throw';
                  }
                  catch (LogicException $E) {
                     $mwChecks[$name] = str_contains($E->getMessage(), match ($name) {
                        'csrf' => 'CSRF',
                        default => 'Validator',
                     }) ? 'threw-named' : $E->getMessage();
                  }
               }
               // Headers & Queries validators still work on streamed requests
               $HeaderVal = new Validator([], Sources::Headers);
               $QueryVal = new Validator([], Sources::Queries);
               $r1 = $HeaderVal->process($Req, $Res, $Next);
               $r2 = $QueryVal->process($Req, $Res, $Next);
               $mwChecks['validator_headers'] = ($r1 instanceof Response && $r1->code === 200) ? 'ok' : 'fail';
               $mwChecks['validator_queries'] = ($r2 instanceof Response && $r2->code === 200) ? 'ok' : 'fail';

               return $Res(code: 200, body: 'mw-checked');
            }

            // /mw-bp: BodyParser(maxSize: 10) tightens Reader limit
            $BP = new BodyParser(maxSize: 10);

            return $BP->process($Req, $Res, static function (Request $R, Response $S): Response {
               return $S->defer(static function (Response $S, Request $Snap): void {
                  $acc = '';
                  while (($chunk = $Snap->Body->read()) !== null) {
                     $acc .= $chunk;
                  }
                  $S(code: 200, body: $acc);
               });
            });
         };

         $Dec4 = new HPACK(4096);
         $syncDec4 = static function (string $wire) use ($parseFrames, $decodeHeaders, $Dec4): void {
            [$frames] = $parseFrames($wire);
            foreach ($frames as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $decodeHeaders($fr['payload'], $Dec4);
               }
            }
         };

         fwrite($Peer4, $headersFrame(1, 'POST', '/traps', [], false));
         $Conn4->reading($Sock4);
         $syncDec4($drain($Peer4));

         fwrite($Peer4, $headersFrame(3, 'POST', '/mw-other', [], false));
         $Conn4->reading($Sock4);
         $syncDec4($drain($Peer4));

         // BodyParser rejects declared CL > maxSize synchronously with 413 + RST_STREAM(NO_ERROR)
         fwrite($Peer4, $headersFrame(5, 'POST', '/mw-bp', [['content-length', '50']], false));
         $Conn4->reading($Sock4);
         $wireBpCL = $drain($Peer4);
         [$framesBpCL] = $parseFrames($wireBpCL);
         $bpCLStatus = '';
         foreach ($framesBpCL as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 5) {
               $bpCLStatus = (string) ($decodeHeaders($fr['payload'], $Dec4)[':status'] ?? '');
            }
         }

         // BodyParser without CL enforces limit incrementally inside Reader::read() -> 413
         fwrite($Peer4, $headersFrame(7, 'POST', '/mw-bp', [], false));
         $Conn4->reading($Sock4);
         $pumpReactor($Select);
         fwrite($Peer4, $dataFrame(7, '123456789012345', true));
         $Conn4->reading($Sock4);
         $pumpReactor($Select);
         $wireBpStream = $drain($Peer4);
         [$framesBpStream] = $parseFrames($wireBpStream);
         $bpStreamStatus = '';
         foreach ($framesBpStream as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 7) {
               $bpStreamStatus = (string) ($decodeHeaders($fr['payload'], $Dec4)[':status'] ?? '');
            }
         }
         $Conn4->close();

         yield new Assertion(
            description: '4: 5b buffered accessors & sync read() throw LogicException; BodyParser enforces cap; Decompression/CSRF/Validator(Fields|Files) refuse by name'
         )
            ->expect([
               'traps' => $traps,
               'mw' => $mwChecks,
               'bpCL' => $bpCLStatus,
               'bpStream' => $bpStreamStatus,
            ])
            ->to->be([
               'traps' => [
                  'input' => LogicException::class,
                  'fields' => LogicException::class,
                  'files' => LogicException::class,
                  'body_raw' => LogicException::class,
                  'req_raw' => LogicException::class,
                  'input_fn' => LogicException::class,
                  'receive' => LogicException::class,
                  'download' => LogicException::class,
                  'read_sync' => LogicException::class,
               ],
               'mw' => [
                  'decompression_passthrough' => 'ok',
                  'decompression' => 'threw-named',
                  'csrf' => 'threw-named',
                  'validator_fields' => 'threw-named',
                  'validator_files' => 'threw-named',
                  'validator_headers' => 'ok',
                  'validator_queries' => 'ok',
               ],
               'bpCL' => '413',
               'bpStream' => '413',
            ])
            ->assert();

         // ==================================================================
         // (5) 5b Flow control: stream window waits for read(), connection window
         //     returns on arrival, unread upload NEVER stalls sibling buffered stream
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /slow-reader']);
         [$Conn5, $Sock5, $Peer5, $H25] = $newH2('10.50.5.1');
         $unblockReader = false;
         $readTotal = 0;
         $readTrailers = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$unblockReader, &$readTotal, &$readTrailers): Response {
            if ($Req->URI === '/sibling') {
               return $Res(code: 200, body: "sibling:{$Req->input}");
            }

            return $Res->defer(static function (Response $S, Request $Snap) use (&$unblockReader, &$readTotal, &$readTrailers): void {
               while ($unblockReader === false) {
                  $S->wait();
               }
               while (($chunk = $Snap->Body->read()) !== null) {
                  $readTotal += strlen($chunk);
               }
               $readTrailers = $Snap->Body->trailers;
               $S(code: 200, body: "read={$readTotal}");
            });
         };

         // Open streamed upload on stream 1 and saturate full 65,535-byte stream window WITHOUT handler reading
         fwrite($Peer5, $headersFrame(1, 'POST', '/slow-reader', [], false));
         $Conn5->reading($Sock5);
         $pumpReactor($Select, 2);
         $writeAll(
            $Peer5,
            $Conn5,
            $Sock5,
            $dataFrame(1, str_repeat('A', 16_384), false)
            . $dataFrame(1, str_repeat('B', 16_384), false)
            . $dataFrame(1, str_repeat('C', 16_384), false)
            . $dataFrame(1, str_repeat('D', 16_383), false)
         );
         $fcWire = $drain($Peer5);
         [$fcFrames] = $parseFrames($fcWire);
         $connWindowUpdates = 0;
         $stream1WindowUpdatesBeforeRead = 0;
         foreach ($fcFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_WINDOW_UPDATE) {
               if ($fr['stream'] === 0) {
                  $connWindowUpdates++;
               }
               else if ($fr['stream'] === 1) {
                  $stream1WindowUpdatesBeforeRead++;
               }
            }
         }
         $stream1SupplyExhausted = ($H25->Streams[1]->supply ?? -1) === 0;

         // Sibling buffered POST on stream 3 completes immediately while stream 1 sits completely unread!
         fwrite(
            $Peer5,
            $headersFrame(3, 'POST', '/sibling', [], false)
            . $dataFrame(3, 'fast-sibling', true)
         );
         $Conn5->reading($Sock5);
         $sibWire = $drain($Peer5);
         [$sibFrames] = $parseFrames($sibWire);
         $sibBody = '';
         foreach ($sibFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 3) {
               $sibBody .= $fr['payload'];
            }
         }

         // Now let handler read stream 1 -> stream 1 WINDOW_UPDATE MUST be emitted!
         $unblockReader = true;
         $pumpReactor($Select, 6);
         $reopenWire = $drain($Peer5);
         [$reopenFrames] = $parseFrames($reopenWire);
         $stream1ReopenCredit = 0;
         foreach ($reopenFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_WINDOW_UPDATE && $fr['stream'] === 1) {
               $stream1ReopenCredit += (int) (unpack('N', $fr['payload'])[1] ?? 0);
            }
         }

         // Finish stream 1 with another chunk + validated request trailers
         fwrite(
            $Peer5,
            $dataFrame(1, str_repeat('E', 1000), false)
            . $trailerFrame(1, [['x-digest', 'sha256:cafe'], ['x-tag', 'a'], ['x-tag', 'b']])
         );
         $Conn5->reading($Sock5);
         $pumpReactor($Select, 6);
         $done1Wire = $drain($Peer5);
         [$done1Frames] = $parseFrames($done1Wire);
         $done1Body = '';
         foreach ($done1Frames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 1) {
               $done1Body .= $fr['payload'];
            }
         }
         $Conn5->close();

         yield new Assertion(
            description: '5: Stream window waits for read(), connection window returns on arrival, unread upload does not stall sibling, and trailers arrive on EOF'
         )
            ->expect([
               'connWU' => $connWindowUpdates > 0,
               'stream1WUBeforeRead' => $stream1WindowUpdatesBeforeRead,
               'stream1SupplyZero' => $stream1SupplyExhausted,
               'siblingBody' => $sibBody,
               'stream1ReopenCredit' => $stream1ReopenCredit,
               'done1Body' => $done1Body,
               'trailers' => $readTrailers,
            ])
            ->to->be([
               'connWU' => true,
               'stream1WUBeforeRead' => 0,
               'stream1SupplyZero' => true,
               'siblingBody' => 'sibling:fast-sibling',
               'stream1ReopenCredit' => 49_152,
               'done1Body' => 'read=66535',
               'trailers' => ['x-digest' => 'sha256:cafe', 'x-tag' => ['a', 'b']],
            ])
            ->assert();

         // ==================================================================
         // (6) 5b Integrity (LengthMismatch never EOF), 0-byte streamed route,
         //     and IdleTimeout (16 KiB quantum) / WallTimeout
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /check-eof']);
         [$Conn6, $Sock6, $Peer6, $H26] = $newH2('10.50.6.1');
         $observedCauses = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$observedCauses): Response {
            $tag = $Req->Header->get('x-case') ?? 'default';

            return $Res->defer(static function (Response $S, Request $Snap) use ($tag, &$observedCauses): void {
               if ($tag === 'zero') {
                  $trapped = false;
                  try {
                     $_ = $Snap->input;
                  }
                  catch (LogicException) {
                     $trapped = true;
                  }
                  $eof = $Snap->Body->read() === null;
                  $observedCauses[$tag] = $trapped && $eof ? 'zero-ok' : 'zero-fail';
                  $S(code: 200, body: 'zero-ok');
                  return;
               }
               if ($tag === 'uncaught-short') {
                  while ($Snap->Body->read() !== null) {
                  }
                  $S(code: 200, body: 'never');
                  return;
               }

               try {
                  while ($Snap->Body->read() !== null) {
                  }
                  $observedCauses[$tag] = 'eof';
               }
               catch (Failure $F) {
                  $observedCauses[$tag] = $F->Cause->value;
               }
               $S(code: 200, body: 'handled');
            });
         };

         // 6a: 0-byte streamed route (END_STREAM on HEADERS)
         fwrite($Peer6, $headersFrame(1, 'POST', '/check-eof', [['x-case', 'zero']], true));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 4);
         $drain($Peer6);

         // 6b: Short body (CL: 20, peer sends 5 + END_STREAM) -> Failure(LengthMismatch)
         fwrite($Peer6, $headersFrame(3, 'POST', '/check-eof', [['x-case', 'short'], ['content-length', '20']], false));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 3);
         fwrite($Peer6, $dataFrame(3, '12345', true));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 4);
         $drain($Peer6);

         // 6c: Excess body (CL: 5, peer sends 10) -> Failure(LengthMismatch)
         fwrite($Peer6, $headersFrame(5, 'POST', '/check-eof', [['x-case', 'excess'], ['content-length', '5']], false));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 3);
         fwrite($Peer6, $dataFrame(5, '0123456789', false));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 4);
         $drain($Peer6);

         // 6d: Uncaught short body resets stream with PROTOCOL_ERROR (no fake 200)
         fwrite($Peer6, $headersFrame(7, 'POST', '/check-eof', [['x-case', 'uncaught-short'], ['content-length', '20']], false));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 3);
         fwrite($Peer6, $dataFrame(7, 'abc', true));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 4);
         $uncaughtShortWire = $drain($Peer6);
         [$uncaughtShortFrames] = $parseFrames($uncaughtShortWire);
         $uncaughtShortProtoErr = false;
         foreach ($uncaughtShortFrames as $fr) {
            if (
               $fr['type'] === HTTP2::FRAME_RST_STREAM
               && $fr['stream'] === 7
               && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Protocol->value
            ) {
               $uncaughtShortProtoErr = true;
            }
         }

         // 6e: IdleTimeout — 1-byte DATA drip does NOT refresh idleDeadline (requires 16 KiB quantum)
         Decoder_HTTP2::$maxStreamIdleTime = 2;
         fwrite($Peer6, $headersFrame(9, 'POST', '/check-eof', [['x-case', 'idle']], false));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 3);
         $initialIdleDeadline = $H26->Streams[9]->idleDeadline ?? 0;
         // Send 100 single-byte DATA frames (< 16 KiB): idleDeadline must NOT move!
         $drips = '';
         for ($d = 0; $d < 100; $d++) {
            $drips .= $dataFrame(9, 'x', false);
         }
         fwrite($Peer6, $drips);
         $Conn6->reading($Sock6);
         $idleAfterDrip = $H26->Streams[9]->idleDeadline ?? -1;
         $dripDidNotRefresh = $initialIdleDeadline > 0 && $idleAfterDrip === $initialIdleDeadline;
         // Force expiry on idleDeadline
         $H26->Streams[9]->idleDeadline = (int) hrtime(true) - 1;
         $callExpire($H26);
         $pumpReactor($Select, 4);
         $drain($Peer6);

         // 6f: WallTimeout — expires even after >= 16 KiB progress
         Decoder_HTTP2::$maxStreamIdleTime = 30;
         fwrite($Peer6, $headersFrame(11, 'POST', '/check-eof', [['x-case', 'wall']], false));
         $Conn6->reading($Sock6);
         $pumpReactor($Select, 3);
         $writeAll($Peer6, $Conn6, $Sock6, $dataFrame(11, str_repeat('W', 16_384), false));
         $pumpReactor($Select, 2);
         $H26->Streams[11]->deadline = (int) hrtime(true) - 1;
         $callExpire($H26);
         $pumpReactor($Select, 4);
         $drain($Peer6);
         $Conn6->close();

         yield new Assertion(
            description: '6: LengthMismatch never returns EOF (PROTOCOL_ERROR when uncaught), 0-byte streamed route safe, 1-byte drips do not refresh idleDeadline, WallTimeout fires'
         )
            ->expect([
               'causes' => $observedCauses,
               'uncaughtProtoErr' => $uncaughtShortProtoErr,
               'dripDidNotRefresh' => $dripDidNotRefresh,
            ])
            ->to->be([
               'causes' => [
                  'zero' => 'zero-ok',
                  'short' => Causes::LengthMismatch->value,
                  'excess' => Causes::LengthMismatch->value,
                  'idle' => Causes::IdleTimeout->value,
                  'wall' => Causes::WallTimeout->value,
               ],
               'uncaughtProtoErr' => true,
               'dripDidNotRefresh' => true,
            ])
            ->assert();

         // ==================================================================
         // (7) 5c Full-duplex HTTP/2 streaming, independent stalls on all 3
         //     windows, validated response trailers, post-head error & open() guards
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /duplex', 'POST /post-err']);
         // Start with small peer initial stream window (4096 B) to force response stream-window stall!
         [$Conn7, $Sock7, $Peer7, $H27] = $newH2('10.50.7.1', initialWindow: 4096);
         $duplexStage = 0;
         $openGuards = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$duplexStage, &$openGuards): Response {
            if ($Req->URI === '/open-guards') {
               try {
                  $Res->open();
                  $openGuards['outside_defer'] = 'no-throw';
               }
               catch (LogicException) {
                  $openGuards['outside_defer'] = LogicException::class;
               }

               return $Res->defer(static function (Response $S) use (&$openGuards): void {
                  try {
                     $S->open(code: 204);
                     $openGuards['status_204'] = 'no-throw';
                  }
                  catch (LogicException) {
                     $openGuards['status_204'] = LogicException::class;
                  }
                  try {
                     $S->open(watermark: 0);
                     $openGuards['watermark_0'] = 'no-throw';
                  }
                  catch (InvalidArgumentException) {
                     $openGuards['watermark_0'] = InvalidArgumentException::class;
                  }
                  $W = $S->open(code: 200, headers: ['X-Streamed' => 'yes']);
                  foreach ([
                     'double_open' => static fn (): mixed => $S->open(),
                     'send_after' => static fn (): mixed => $S->send('x'),
                     'code_after' => static fn (): mixed => $S->code(201),
                     'defer_after' => static fn (): mixed => $S->defer(static function (): void {}),
                     'sse_after' => static fn (): mixed => $S->SSE->open(),
                  ] as $k => $fn) {
                     try {
                        $fn();
                        $openGuards[$k] = 'no-throw';
                     }
                     catch (LogicException) {
                        $openGuards[$k] = LogicException::class;
                     }
                  }
                  $W->write('guards-ok');
                  $W->close();
               });
            }

            if ($Req->URI === '/post-err') {
               return $Res->defer(static function (Response $S): void {
                  $W = $S->open(code: 200);
                  $W->write('before-boom');
                  throw new RuntimeException('post-head-boom');
               });
            }

            // /duplex: open head BEFORE request END_STREAM, echo each chunk back,
            //          test response stream-window stall and connection-window stall,
            //          then close with validated trailers!
            return $Res->defer(static function (Response $S, Request $Snap) use (&$duplexStage): void {
               $W = $S->open(code: 200, headers: ['Content-Type' => 'application/octet-stream'], watermark: 2048);
               // Chunk 1 from request -> echoed BEFORE request END_STREAM!
               $c1 = $Snap->Body->read();
               $duplexStage = 1;
               $W->write("echo1:{$c1}");
               // Write 8192 bytes (> 4096 peer stream window, > 2048 watermark) -> parks on stream window!
               $duplexStage = 2;
               $W->write(str_repeat('R', 8192));
               $duplexStage = 3;
               // Write 4096 bytes while connection window is 0 -> parks on connection window!
               $W->write(str_repeat('C', 4096));
               $duplexStage = 4;
               // Read chunk 2 and EOF
               $c2 = $Snap->Body->read();
               $eof = $Snap->Body->read();
               $W->write("echo2:{$c2}:eof=" . ($eof === null ? '1' : '0'));
               $W->close(['x-digest' => 'sha256:duplex', 'x-chunks' => '4']);
               $duplexStage = 5;
            });
         };

         // Validate outgoing trailer rejections
         $badOutTrailers = [
            [':status' => '200'],
            ['X-Upper' => '1'],
            ['connection' => 'close'],
            ['transfer-encoding' => 'chunked'],
            ['te' => 'trailers'],
            ['content-length' => '1'],
            ['host' => 'example.com'],
            ['trailer' => 'x-a'],
            ['x-ctl' => "a\r\nb"],
            ['x-ws' => ' padded '],
         ];
         $outTrailersRejected = 0;
         foreach ($badOutTrailers as $badT) {
            try {
               Writer::validate($badT);
            }
            catch (InvalidArgumentException) {
               $outTrailersRejected++;
            }
         }

         // Test open() guards on stream 1
         fwrite($Peer7, $headersFrame(1, 'GET', '/open-guards', [], true));
         $Conn7->reading($Sock7);
         $pumpReactor($Select, 4);
         $drain($Peer7);

         // Test full-duplex on stream 3:
         // Step A: send HEADERS(no END_STREAM) + chunk 1 (no END_STREAM)
         fwrite($Peer7, $headersFrame(3, 'POST', '/duplex', [], false) . $dataFrame(3, 'ping1', false));
         $Conn7->reading($Sock7);
         $pumpReactor($Select, 4);
         $dupWire1 = $drain($Peer7);
         [$dupFrames1] = $parseFrames($dupWire1);
         $gotEarlyHead = false;
         $dupBody = '';
         foreach ($dupFrames1 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 3 && ($fr['flags'] & HTTP2::FLAG_END_STREAM) === 0) {
               $gotEarlyHead = true;
            }
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 3) {
               $dupBody .= $fr['payload'];
            }
         }
         // Handler MUST be parked at stage 2 because stream window (4096) exhausted while writing 8192 bytes!
         $parkedOnStreamWin = $duplexStage === 2;

         // Step B: open stream 3 send window (32768), while clamping connection send window
         // to the exact remaining bytes of stage 2 (parked backlog + 1 unsent 2048B slice)
         // so stage 2 finishes, stage 3 enters with connection window === 0, and parks there!
         $remStream3 = $readBacklogRemaining($H27, 3) + 2048;
         $H27->window = $remStream3;
         fwrite($Peer7, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 32_768)));
         $Conn7->reading($Sock7);
         $pumpReactor($Select, 6);
         $dupWire2 = $drain($Peer7);
         [$dupFrames2] = $parseFrames($dupWire2);
         foreach ($dupFrames2 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 3) {
               $dupBody .= $fr['payload'];
            }
         }
         // Handler moved past stage 2 into stage 3 and parked on connection window === 0!
         $parkedOnConnWin = $duplexStage === 3 && $H27->window === 0;

         // Step C: grant connection WINDOW_UPDATE -> handler resumes, waits for request chunk 2!
         fwrite($Peer7, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 32_768)));
         $Conn7->reading($Sock7);
         $pumpReactor($Select, 6);
         $dupWire3 = $drain($Peer7);
         [$dupFrames3] = $parseFrames($dupWire3);
         foreach ($dupFrames3 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 3) {
               $dupBody .= $fr['payload'];
            }
         }
         $waitingForReqChunk2 = $duplexStage === 4;

         // Step D: send request chunk 2 + END_STREAM -> handler echoes chunk 2 and emits response trailers with END_STREAM!
         fwrite($Peer7, $dataFrame(3, 'ping2', true));
         $Conn7->reading($Sock7);
         $pumpReactor($Select, 6);
         $dupWire4 = $drain($Peer7);
         [$dupFrames4] = $parseFrames($dupWire4);
         $respTrailers = [];
         $respTrailerEndStream = false;
         foreach ($dupFrames4 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 3) {
               $dupBody .= $fr['payload'];
            }
            if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 3) {
               $respTrailers = $decodeHeaders($fr['payload']);
               $respTrailerEndStream = ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
            }
         }

         // Test post-head throw on stream 5: must emit HEADERS(200) + DATA('before-boom') + RST_STREAM(CANCEL), NEVER a second HEADERS
         fwrite($Peer7, $headersFrame(5, 'POST', '/post-err', [], true));
         $Conn7->reading($Sock7);
         $pumpReactor($Select, 6);
         $errWire = $drain($Peer7);
         [$errFrames] = $parseFrames($errWire);
         $errHeaderCount = 0;
         $errRstCancel = false;
         foreach ($errFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 5) {
               $errHeaderCount++;
            }
            if (
               $fr['type'] === HTTP2::FRAME_RST_STREAM
               && $fr['stream'] === 5
               && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Cancel->value
            ) {
               $errRstCancel = true;
            }
         }
         $Conn7->close();

         yield new Assertion(
            description: '7: 5c full-duplex HTTP/2 streaming, independent stream/connection window stalls, response trailers, post-head RST_STREAM, and open() guards'
         )
            ->expect([
               'outTrailersRejected' => $outTrailersRejected,
               'openGuards' => $openGuards,
               'earlyHead' => $gotEarlyHead,
               'parkedStreamWin' => $parkedOnStreamWin,
               'parkedConnWin' => $parkedOnConnWin,
               'waitingChunk2' => $waitingForReqChunk2,
               'finalStage' => $duplexStage,
               'bodyMatch' => $dupBody === 'echo1:ping1' . str_repeat('R', 8192) . str_repeat('C', 4096) . 'echo2:ping2:eof=1',
               'respTrailers' => $respTrailers,
               'respTrailerEnd' => $respTrailerEndStream,
               'postErrHeaders' => $errHeaderCount,
               'postErrRstCancel' => $errRstCancel,
            ])
            ->to->be([
               'outTrailersRejected' => count($badOutTrailers),
               'openGuards' => [
                  'outside_defer' => LogicException::class,
                  'status_204' => LogicException::class,
                  'watermark_0' => InvalidArgumentException::class,
                  'double_open' => LogicException::class,
                  'send_after' => LogicException::class,
                  'code_after' => LogicException::class,
                  'defer_after' => LogicException::class,
                  'sse_after' => LogicException::class,
               ],
               'earlyHead' => true,
               'parkedStreamWin' => true,
               'parkedConnWin' => true,
               'waitingChunk2' => true,
               'finalStage' => 5,
               'bodyMatch' => true,
               'respTrailers' => ['x-digest' => 'sha256:duplex', 'x-chunks' => '4'],
               'respTrailerEnd' => true,
               'postErrHeaders' => 1,
               'postErrRstCancel' => true,
            ])
            ->assert();

         // ==================================================================
         // (8) 5b+5c HTTP/1.1 portability (Body->read()), chunked Writer +
         //     trailers + keep-alive reuse + post-head truncation + pool hygiene
         // ==================================================================
         Decoder_HTTP2::$Streamed = null;
         [$Conn8, $Sock8, $Peer8] = $open('10.50.8.1');
         $h1BpStage = 0;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$h1BpStage): Response {
            if ($Req->URI === '/h1-stream') {
               return $Res->defer(static function (Response $S, Request $Snap): void {
                  $c1 = $Snap->Body->read();
                  $c2 = $Snap->Body->read();
                  $W = $S->open(code: 200, headers: ['Content-Type' => 'text/plain']);
                  $W->write("one:{$c1}:eof=" . ($c2 === null ? '1' : '0'));
                  $W->close(['x-sig' => 'h1-ok']);
               });
            }
            if ($Req->URI === '/h1-next') {
               return $Res(code: 200, body: "reuse:{$Req->input}:streamed=" . ($Req->Body->streamed ? '1' : '0'));
            }
            if ($Req->URI === '/h1-trunc') {
               return $Res->defer(static function (Response $S): void {
                  $W = $S->open(code: 200);
                  $W->write('partial');
                  throw new RuntimeException('h1-post-head-error');
               });
            }
            if ($Req->URI === '/h1-bp') {
               return $Res->defer(static function (Response $S) use (&$h1BpStage): void {
                  $h1BpStage = 1;
                  $W = $S->open(code: 200, watermark: 16_384);
                  // Write 2 MiB in 256 KiB chunks so the UNIX socket send buffer fills
                  // and Writer parks on TCP write backlog until Peer drains.
                  for ($i = 0; $i < 8; $i++) {
                     $W->write(str_repeat('B', 262_144));
                  }
                  $h1BpStage = 2;
                  $W->close(['x-bp' => 'done']);
                  $h1BpStage = 3;
               });
            }

            return $Res(code: 200, body: 'ok');
         };

         // Request 1: HTTP/1.1 Body->read() + chunked Writer + trailers on keep-alive connection
         fwrite($Peer8, "POST /h1-stream HTTP/1.1\r\nHost: phase5.test\r\nContent-Length: 5\r\n\r\nhello");
         $Conn8->reading($Sock8);
         $pumpReactor($Select, 6);
         $h1Wire1 = $drain($Peer8);
         $h1ChunkedOk = str_contains($h1Wire1, "Transfer-Encoding: chunked\r\n")
            && str_contains($h1Wire1, "f\r\none:hello:eof=1\r\n0\r\nx-sig: h1-ok\r\n\r\n");

         // Request 2 on SAME keep-alive connection: verifies pool/decoded/Response hygiene!
         fwrite($Peer8, "POST /h1-next HTTP/1.1\r\nHost: phase5.test\r\nContent-Length: 5\r\n\r\nworld");
         $Conn8->reading($Sock8);
         $pumpReactor($Select, 4);
         $h1Wire2 = $drain($Peer8);
         $h1KeepAliveOk = str_contains($h1Wire2, 'reuse:world:streamed=0');
         $Conn8->close();

         // Request 3: HTTP/1.1 post-head throw closes connection WITHOUT `0\r\n\r\n`
         [$Conn8b, $Sock8b, $Peer8b] = $open('10.50.8.2');
         fwrite($Peer8b, "GET /h1-trunc HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $Conn8b->reading($Sock8b);
         $pumpReactor($Select, 6);
         $h1TruncWire = $drain($Peer8b);
         $h1TruncOk = str_contains($h1TruncWire, "7\r\npartial\r\n")
            && str_contains($h1TruncWire, "0\r\n\r\n") === false
            && $Conn8b->status > Connections::STATUS_ESTABLISHED;

         // Request 4: HTTP/1.1 TCP write backpressure parks Fiber and resumes on drain
         [$Conn8c, $Sock8c, $Peer8c] = $open('10.50.8.3');
         fwrite($Peer8c, "GET /h1-bp HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $Conn8c->reading($Sock8c);
         // Do NOT drain $Peer8c yet: kernel socket buffer fills -> Writer parks at stage 1!
         $h1BpParked = $h1BpStage === 1;
         // Now drain Peer8c and pump the event loop until Writer finishes!
         $h1BpWire = '';
         for ($step = 0; $step < 64 && $h1BpStage < 3; $step++) {
            $h1BpWire .= $drain($Peer8c);
            $pumpReactor($Select, 1);
         }
         $h1BpWire .= $drain($Peer8c);
         $h1BpResumed = $h1BpStage === 3 && str_contains($h1BpWire, "0\r\nx-bp: done\r\n\r\n");
         $Conn8c->close();

         yield new Assertion(
            description: '8: HTTP/1.1 Body->read() portability, chunked Writer + trailers + TCP backpressure, keep-alive pool hygiene, and post-head truncation'
         )
            ->expect([
               'chunked' => $h1ChunkedOk,
               'keepAlive' => $h1KeepAliveOk,
               'truncated' => $h1TruncOk,
               'bpParked' => $h1BpParked,
               'bpResumed' => $h1BpResumed,
            ])
            ->to->be([
               'chunked' => true,
               'keepAlive' => true,
               'truncated' => true,
               'bpParked' => true,
               'bpResumed' => true,
            ])
            ->assert();

         // ==================================================================
         // (9) 5c Peer RST_STREAM / disconnect cleanup across all 4 states
         //     (pre-head, mid-request-read, mid-response-write, mid-trailer)
         //     under BOTH evict: false AND evict: true -> 0 leaked Fibers, timers, Buffers
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /evict-state']);
         $evictResults = [];
         foreach ([false, true] as $evictMode) {
            $label = $evictMode ? 'evict_on' : 'evict_off';
            $TimersObj = $SelectTimersProp->getValue($Select);
            $baseTimers = $TimersObj->pending;
            $basePending = TCP_Server_CLI::$pendingBytes;
            $baseInbound = Buffers::measure(Buffers\Shares::Inbound);
            $baseTransport = Buffers::measure(Buffers\Shares::Transport);

            [$Conn9, $Sock9, $Peer9, $H29] = $newH2($evictMode ? '10.50.9.2' : '10.50.9.1', initialWindow: 1024);
            $finallyCounts = ['pre_head' => 0, 'mid_read' => 0, 'mid_write' => 0, 'mid_trailer' => 0];
            $evictionCaught = ['pre_head' => 0, 'mid_read' => 0, 'mid_write' => 0];
            $midReadCauses = [];

            SAPI::$Handler = static function (Request $Req, Response $Res) use ($evictMode, &$finallyCounts, &$evictionCaught, &$midReadCauses): Response {
               $state = $Req->Header->get('x-state') ?? '';
               $tag = $Req->Header->get('x-tag') ?? '';

               return $Res->defer(static function (Response $S, Request $Snap) use ($state, $tag, &$finallyCounts, &$evictionCaught, &$midReadCauses): void {
                  try {
                     if ($state === 'pre_head') {
                        $S->sleep(30);
                     }
                     else if ($state === 'mid_read') {
                        $Snap->Body->read();
                     }
                     else if ($state === 'mid_write') {
                        $W = $S->open(code: 200, watermark: 1024);
                        $W->write(str_repeat('Z', 4096));
                     }
                     else if ($state === 'mid_trailer') {
                        $W = $S->open(code: 200, watermark: 8192);
                        $W->write(str_repeat('T', 2048)); // 1024 sent, 1024 parked in backlog
                        $W->close(['x-tail' => 'pending']);
                     }
                  }
                  catch (Eviction) {
                     if (isSet($evictionCaught[$state])) {
                        $evictionCaught[$state]++;
                     }
                     if ($state === 'mid_read' && $tag !== '') {
                        try {
                           $Snap->Body->read();
                        }
                        catch (Failure $F) {
                           $midReadCauses[$tag] = $F->Cause->value;
                        }
                     }
                  }
                  finally {
                     if (isSet($finallyCounts[$state])) {
                        $finallyCounts[$state]++;
                     }
                  }
               }, evict: $evictMode);
            };

            // Launch all 4 states on streams 1, 3, 5, 7
            fwrite(
               $Peer9,
               $headersFrame(1, 'POST', '/evict-state', [['x-state', 'pre_head']], false)
               . $headersFrame(3, 'POST', '/evict-state', [['x-state', 'mid_read'], ['x-tag', 'rst']], false)
               . $headersFrame(5, 'POST', '/evict-state', [['x-state', 'mid_write']], false)
               . $headersFrame(7, 'POST', '/evict-state', [['x-state', 'mid_trailer']], false)
            );
            $Conn9->reading($Sock9);
            $pumpReactor($Select, 6);
            $drain($Peer9);

            // Peer resets streams 1, 3, 5, 7 mid-flight!
            fwrite(
               $Peer9,
               Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value))
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 7, pack('N', Errors::Cancel->value))
            );
            $Conn9->reading($Sock9);
            $pumpReactor($Select, 10);
            $drain($Peer9);

            // Also test full TCP disconnect with a parked mid-read stream 9
            fwrite($Peer9, $headersFrame(9, 'POST', '/evict-state', [['x-state', 'mid_read'], ['x-tag', 'disc']], false));
            $Conn9->reading($Sock9);
            $pumpReactor($Select, 4);
            $Conn9->close();
            $pumpReactor($Select, 10);

            $activeFibers = count($SelectFibersProp->getValue($Select));
            $sleeps = $SelectSleepsProp->getValue($Select);
            $activeSleeps = $sleeps !== null ? count($sleeps) : 0;
            $timersDelta = $TimersObj->pending - $baseTimers;

            $evictResults[$label] = [
               'finally' => $finallyCounts,
               'caught' => $evictionCaught,
               'midReadCauses' => $midReadCauses,
               'evictionsLeft' => Evictions::count(),
               'activeFibers' => $activeFibers,
               'activeSleeps' => $activeSleeps,
               'timersDelta' => $timersDelta,
               'pendingDelta' => TCP_Server_CLI::$pendingBytes - $basePending,
               'inboundDelta' => Buffers::measure(Buffers\Shares::Inbound) - $baseInbound,
               'transportDelta' => Buffers::measure(Buffers\Shares::Transport) - $baseTransport,
               'bodiesRetained' => $H29->Bodies->retained,
               'streamsOpen' => $H29->opened,
            ];
         }

         // F14: Full-duplex peer TCP disconnect AFTER Response::open() throws Failure(Causes::Disconnected)
         $duplexDiscCause = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$duplexDiscCause): Response {
            return $Res->defer(static function (Response $S, Request $Snap) use (&$duplexDiscCause): void {
               $W = $S->open(code: 200);
               $S->wait();
               $W->write('probe');
               try {
                  $Snap->Body->read();
               }
               catch (Failure $F) {
                  $duplexDiscCause = $F->Cause->value;
               }
            });
         };
         [$Conn9d, $Sock9d, $Peer9d] = $newH2('10.50.9.3');
         fwrite($Peer9d, $headersFrame(1, 'POST', '/evict-state', [], false));
         $Conn9d->reading($Sock9d);
         @fclose($Peer9d);
         $pumpReactor($Select, 6);
         $Conn9d->close();

         yield new Assertion(
            description: '9: Peer RST_STREAM & TCP disconnect across all 4 states (evict off & on) distinguish Reset vs Disconnected (incl. full-duplex) and leave 0 leaks'
         )
            ->expect([
               'evict' => $evictResults,
               'duplexDiscCause' => $duplexDiscCause,
            ])
            ->to->be([
               'evict' => [
                  'evict_off' => [
                     'finally' => ['pre_head' => 1, 'mid_read' => 2, 'mid_write' => 1, 'mid_trailer' => 1],
                     'caught' => ['pre_head' => 0, 'mid_read' => 0, 'mid_write' => 0],
                     'midReadCauses' => [],
                     'evictionsLeft' => 0,
                     'activeFibers' => 0,
                     'activeSleeps' => 0,
                     'timersDelta' => 0,
                     'pendingDelta' => 0,
                     'inboundDelta' => 0,
                     'transportDelta' => 0,
                     'bodiesRetained' => 0,
                     'streamsOpen' => 0,
                  ],
                  'evict_on' => [
                     'finally' => ['pre_head' => 1, 'mid_read' => 2, 'mid_write' => 1, 'mid_trailer' => 1],
                     'caught' => ['pre_head' => 1, 'mid_read' => 2, 'mid_write' => 1],
                     'midReadCauses' => ['rst' => Causes::Reset->value, 'disc' => Causes::Disconnected->value],
                     'evictionsLeft' => 0,
                     'activeFibers' => 0,
                     'activeSleeps' => 0,
                     'timersDelta' => 0,
                     'pendingDelta' => 0,
                     'inboundDelta' => 0,
                     'transportDelta' => 0,
                     'bodiesRetained' => 0,
                     'streamsOpen' => 0,
                  ],
               ],
               'duplexDiscCause' => Causes::Disconnected->value,
            ])
            ->assert();

         // ==================================================================
         // (10) TM2 + F3 + F6 + F12: Late-frame admission, CVE-2019-9518 empty
         //      DATA flood guards, 70x early+RST, late trailers HPACK sync,
         //      pipelined early RST_STREAM(NO_ERROR), all 6 early-answer sites,
         //      and parked early response surviving request idleDeadline
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher([
            'POST /early-sync',
            'POST /early-park',
            'POST /early-drop',
            'POST /hold-open',
            'POST /early-writer',
            'HEAD /early-writer-head',
            'POST /early-sse',
            'HEAD /early-sse-head',
            'POST /early-sse-abort',
            'POST /fail-reader',
         ]);
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            if ($Req->URI === '/early-sync') {
               return $Res(code: 401, body: 'no');
            }
            if ($Req->URI === '/early-park') {
               return $Res(code: 401, body: str_repeat('P', 4096));
            }
            if ($Req->URI === '/early-drop') {
               return $Res(code: 401, body: str_repeat('D', 100_000));
            }
            if ($Req->URI === '/hold-open') {
               return $Res->defer(static function (Response $S): void {
                  $S->sleep(5);
               });
            }
            if ($Req->URI === '/early-writer') {
               return $Res->defer(static function (Response $S): void {
                  $W = $S->open(code: 200);
                  $W->write('early-w');
                  $W->close();
               });
            }
            if ($Req->URI === '/early-writer-head') {
               return $Res->defer(static function (Response $S): void {
                  $S->open(code: 200);
               });
            }
            if ($Req->URI === '/early-sse') {
               $SSE = $Res->SSE;
               $SSE->heartbeat = 0;
               $SSE->open();
               $SSE->send('ev');
               $SSE->close();
               return $Res;
            }
            if ($Req->URI === '/early-sse-head') {
               $SSE = $Res->SSE;
               $SSE->heartbeat = 0;
               $SSE->open();
               return $Res;
            }
            if ($Req->URI === '/early-sse-abort') {
               $SSE = $Res->SSE;
               $SSE->heartbeat = 0;
               $SSE->open();
               $SSE->send(str_repeat('X', 13 * 1024 * 1024)); // hits cap -> SSE::abort()
               return $Res;
            }
            if ($Req->URI === '/fail-reader') {
               return $Res->defer(static function (Response $S, Request $Snap): void {
                  try {
                     $Snap->Body->read();
                  }
                  catch (Failure) {
                     // handled
                  }
                  $S->sleep(5);
               });
            }
            return $Res(code: 200, body: 'ok:' . ($Req->Header->get('x-dyn') ?? ''));
         };

         // 10a: Late empty DATA(END_STREAM) admitted + 70 consecutive early 401 + late RST + late trailing HEADERS HPACK sync
         [$Conn10a, $Sock10a, $Peer10a, $H210a] = $newH2('10.50.10.1');
         fwrite(
            $Peer10a,
            $headersFrame(1, 'POST', '/early-sync', [], false)
            . $dataFrame(1, '', true)
         );
         $Conn10a->reading($Sock10a);
         $w10EmptyEnd = $drain($Peer10a);
         [$f10EmptyEnd] = $parseFrames($w10EmptyEnd);
         $lateEmptyEndNoGoaway = true;
         $lateEmptyEndNoStreamClosed = true;
         foreach ($f10EmptyEnd as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $lateEmptyEndNoGoaway = false;
            }
            if ($fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::StreamClosed->value) {
               $lateEmptyEndNoStreamClosed = false;
            }
         }

         // 70 early 401s each followed by late peer RST_STREAM (exceeds $resets=64)
         $goaway70Rst = false;
         for ($i = 0; $i < 70; $i++) {
            $sid10 = 3 + ($i * 2);
            fwrite(
               $Peer10a,
               $headersFrame($sid10, 'POST', '/early-sync', [], false)
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $sid10, pack('N', Errors::Cancel->value))
            );
            $Conn10a->reading($Sock10a);
            [$frs] = $parseFrames($drain($Peer10a));
            foreach ($frs as $fr) {
               if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
                  $goaway70Rst = true;
               }
            }
         }

         // Late trailing HEADERS updating HPACK dynamic table keeps HPACK synced for next stream
         $HPACKClient = new HPACK(4096);
         fwrite($Peer10a, $headersFrame(143, 'POST', '/early-sync', [], false));
         $Conn10a->reading($Sock10a);
         $drain($Peer10a);
         // Literal header field with incremental indexing (0x40): x-dyn: synced-val (dynamic index 62)
         $indexedDynBlock = "\x40\x05x-dyn\x0asynced-val";
         fwrite(
            $Peer10a,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 143, $indexedDynBlock)
            . Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               145,
               HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/after-dyn'], [':authority', 'phase5.test']]) . "\xbe"
            )
         );
         $Conn10a->reading($Sock10a);
         $wDyn = $drain($Peer10a);
         [$fDyn] = $parseFrames($wDyn);
         $dynBody = '';
         foreach ($fDyn as $fr) {
            if ($fr['stream'] === 145 && $fr['type'] === HTTP2::FRAME_DATA) {
               $dynBody .= $fr['payload'];
            }
         }
         unset($HPACKClient);

         // F6 (R2-F6): Open an incomplete stream 147 FIRST so `$H2->opened > 0 && $incompleteCount === $opened`,
         // then pipeline two early answers (streams 149 & 151) in ONE read -> hits `$Finish` fast-return #2 guard!
         fwrite($Peer10a, $headersFrame(147, 'POST', '/hold-open', [], false));
         $Conn10a->reading($Sock10a);
         $drain($Peer10a);
         fwrite(
            $Peer10a,
            $headersFrame(149, 'POST', '/early-sync', [], false)
            . $headersFrame(151, 'POST', '/early-sync', [], false)
         );
         $Conn10a->reading($Sock10a);
         [$fPipe] = $parseFrames($drain($Peer10a));
         $pipeRst147 = false;
         $pipeRst149 = false;
         foreach ($fPipe as $fr) {
            if ($fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::None->value) {
               if ($fr['stream'] === 149) {
                  $pipeRst147 = true;
               }
               if ($fr['stream'] === 151) {
                  $pipeRst149 = true;
               }
            }
         }
         $Conn10a->close();

         // C5: Empty non-END_STREAM DATA flood on an ALREADY-CLOSED early-answered stream in `Bodies::$early` -> GOAWAY
         [$Conn10c5, $Sock10c5, $Peer10c5] = $newH2('10.50.10.5');
         fwrite($Peer10c5, $headersFrame(1, 'POST', '/early-sync', [], false));
         $Conn10c5->reading($Sock10c5);
         $drain($Peer10c5);
         fwrite($Peer10c5, str_repeat($dataFrame(1, '', false), 70));
         $Conn10c5->reading($Sock10c5);
         [$fEmptyClosed] = $parseFrames($drain($Peer10c5));
         $goawayEmptyClosed = false;
         foreach ($fEmptyClosed as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $goawayEmptyClosed = true;
            }
         }
         $Conn10c5->close();

         // C8: Encoder_HTTP2::$Drop early-answer cleanup under tight connection pending budget
         $oldMaxPend10 = TCP_Server_CLI::$maxPendingBytes;
         [$Conn10c8, $Sock10c8, $Peer10c8, $H210c8] = $newH2('10.50.10.6');
         TCP_Server_CLI::$maxPendingBytes = 65_536;
         fwrite($Peer10c8, $headersFrame(1, 'POST', '/early-drop', [], false));
         $Conn10c8->reading($Sock10c8);
         [$fDropEarly] = $parseFrames($drain($Peer10c8));
         $dropEarlyRst = false;
         foreach ($fDropEarly as $fr) {
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
               $dropEarlyRst = true;
            }
         }
         $dropEarlyInc = $readIncompleteCount($H210c8);
         $Conn10c8->close();
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPend10;

         // 10b: F3 CVE-2019-9518 empty non-END_STREAM DATA flood rejected on BOTH failed-reader AND parked-early branches
         [$Conn10b1, $Sock10b1, $Peer10b1] = $newH2('10.50.10.2');
         fwrite(
            $Peer10b1,
            $headersFrame(1, 'POST', '/fail-reader', [['content-length', '1']], false)
            . $dataFrame(1, 'exceed', false)
            . str_repeat($dataFrame(1, '', false), 35)
         );
         $Conn10b1->reading($Sock10b1);
         [$fEmptyFail] = $parseFrames($drain($Peer10b1));
         $goawayEmptyFail = false;
         foreach ($fEmptyFail as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $goawayEmptyFail = true;
            }
         }
         $Conn10b1->close();

         [$Conn10b2, $Sock10b2, $Peer10b2, $H210b2] = $newH2('10.50.10.3', initialWindow: 512);
         fwrite($Peer10b2, $headersFrame(1, 'POST', '/early-park', [], false));
         $Conn10b2->reading($Sock10b2);
         $drain($Peer10b2);
         // F12: parked early response cleared idleDeadline & survives expire()
         $parkedIdleZero = isset($H210b2->Streams[1]) && $H210b2->Streams[1]->idleDeadline === 0 && $H210b2->Streams[1]->deadline === 0;
         $callExpire($H210b2);
         $parkedSurvivedExpire = isset($H210b2->Streams[1]);
         fwrite($Peer10b2, str_repeat($dataFrame(1, '', false), 35));
         $Conn10b2->reading($Sock10b2);
         [$fEmptyParked] = $parseFrames($drain($Peer10b2));
         $goawayEmptyParked = false;
         foreach ($fEmptyParked as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $goawayEmptyParked = true;
            }
         }
         $Conn10b2->close();

         // 10c: All 6 early-answer completion sites (pump, Writer::close, Writer HEAD, SSE::close, SSE HEAD, SSE::abort)
         [$Conn10c, $Sock10c, $Peer10c, $H210c] = $newH2('10.50.10.4', initialWindow: 1024);
         $earlySites = [];
         // Site 1: Decoder_HTTP2::pump() completing parked early 401 on WINDOW_UPDATE
         fwrite($Peer10c, $headersFrame(1, 'POST', '/early-park', [], false));
         $Conn10c->reading($Sock10c);
         $drain($Peer10c);
         fwrite($Peer10c, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 8192)));
         $Conn10c->reading($Sock10c);
         [$fSite1] = $parseFrames($drain($Peer10c));
         $earlySites['pump'] = false;
         foreach ($fSite1 as $fr) {
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::None->value) {
               $earlySites['pump'] = true;
            }
         }
         // Sites 2..6: Writer::close, Writer HEAD, SSE::close, SSE HEAD, SSE::abort
         foreach ([
            ['sid' => 3, 'method' => 'POST', 'path' => '/early-writer', 'key' => 'writer_close', 'err' => Errors::None->value],
            ['sid' => 5, 'method' => 'HEAD', 'path' => '/early-writer-head', 'key' => 'writer_head', 'err' => Errors::None->value],
            ['sid' => 7, 'method' => 'POST', 'path' => '/early-sse', 'key' => 'sse_close', 'err' => Errors::None->value],
            ['sid' => 9, 'method' => 'HEAD', 'path' => '/early-sse-head', 'key' => 'sse_head', 'err' => Errors::None->value],
            ['sid' => 11, 'method' => 'POST', 'path' => '/early-sse-abort', 'key' => 'sse_abort', 'err' => Errors::Cancel->value],
         ] as $site) {
            fwrite($Peer10c, $headersFrame($site['sid'], $site['method'], $site['path'], [], false));
            $Conn10c->reading($Sock10c);
            $pumpReactor($Select, 4);
            [$fSite] = $parseFrames($drain($Peer10c));
            $earlySites[$site['key']] = false;
            foreach ($fSite as $fr) {
               if ($fr['stream'] === $site['sid'] && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === $site['err']) {
                  $earlySites[$site['key']] = true;
               }
            }
         }
         $incAfterSites = $readIncompleteCount($H210c);
         $Conn10c->close();

         yield new Assertion(
            description: '10: TM2/F3/F6/F12 late-frame admission, CVE-2019-9518 empty DATA flood guards, 70x early+RST, HPACK sync, pipelined early RST, all 6 early-answer sites & parked early survival'
         )
            ->expect([
               'lateEmptyEndOk' => $lateEmptyEndNoGoaway && $lateEmptyEndNoStreamClosed,
               'goaway70Rst' => $goaway70Rst,
               'dynSynced' => $dynBody,
               'pipeRst147' => $pipeRst147,
               'pipeRst149' => $pipeRst149,
               'goawayEmptyFail' => $goawayEmptyFail,
               'goawayEmptyParked' => $goawayEmptyParked,
               'goawayEmptyClosed' => $goawayEmptyClosed,
               'dropEarlyOk' => $dropEarlyRst && $dropEarlyInc === 0,
               'parkedIdleZero' => $parkedIdleZero,
               'parkedSurvivedExpire' => $parkedSurvivedExpire,
               'earlySites' => $earlySites,
               'incAfterSites' => $incAfterSites,
            ])
            ->to->be([
               'lateEmptyEndOk' => true,
               'goaway70Rst' => false,
               'dynSynced' => 'ok:synced-val',
               'pipeRst147' => true,
               'pipeRst149' => true,
               'goawayEmptyFail' => true,
               'goawayEmptyParked' => true,
               'goawayEmptyClosed' => true,
               'dropEarlyOk' => true,
               'parkedIdleZero' => true,
               'parkedSurvivedExpire' => true,
               'earlySites' => [
                  'pump' => true,
                  'writer_close' => true,
                  'writer_head' => true,
                  'sse_close' => true,
                  'sse_head' => true,
                  'sse_abort' => true,
               ],
               'incAfterSites' => 0,
            ])
            ->assert();

         // ==================================================================
         // (11) TM3 + F1 + F4 + F11 + F13 + L1 + L3: 1-byte DATA coalescing &
         //      sibling Bodies::$footprint invariance, maxStreamBodySize=0 +
         //      Reader::limit() monotonicity, >=16 KiB idle refresh & 0-supply
         //      pause, Budget/408/503 mapping, bodyless CL underflow guard,
         //      Body::close() semantics, Reader redaction & Failure trace scrub
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher([
            'POST /amp',
            'POST /sib-read',
            'POST /partial-fp',
            'POST /unlim',
            'POST /unlim-bp',
            'POST /idle-ops',
            'POST /budget-hit',
            'POST /timeout-408',
            'POST /cl-trailer',
            'POST /body-close',
            'POST /closed-leak',
         ]);
         SAPI::$Middlewares = new Middlewares;
         $FootProp = new ReflectionProperty(Decoder_HTTP2\Bodies::class, 'footprint');
         $ReaderChunksProp = new ReflectionProperty(Reader::class, 'chunks');

         // 11a: F1 coalescing (32,768 x 1-byte DATA) + exact sibling & partial-chunk Bodies::$footprint
         $unblockPartial11 = false;
         $partialRead1Len = 0;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$unblockPartial11, &$partialRead1Len): Response {
            if ($Req->URI === '/amp') {
               return $Res->defer(static function (Response $S): void {
                  $S->sleep(10);
               });
            }
            if ($Req->URI === '/sib-read') {
               return $Res->defer(static function (Response $S, Request $Snap): void {
                  $n = 0;
                  while (($c = $Snap->Body->read()) !== null) {
                     $n += strlen($c);
                  }
                  $S(code: 200, body: "n={$n}");
               });
            }
            if ($Req->URI === '/partial-fp') {
               return $Res->defer(static function (Response $S, Request $Snap) use (&$unblockPartial11, &$partialRead1Len): void {
                  while ($unblockPartial11 === false) {
                     $S->wait();
                  }
                  $c1 = $Snap->Body->read();
                  $partialRead1Len = strlen((string) $c1);
                  $S->sleep(5);
               });
            }
            return $Res(code: 200, body: 'ok');
         };
         [$Conn11a, $Sock11a, $Peer11a, $H211a] = $newH2('10.50.11.1');
         fwrite($Peer11a, $headersFrame(1, 'POST', '/amp', [], false));
         $Conn11a->reading($Sock11a);
         $drain($Peer11a);
         gc_collect_cycles();
         $memBefore11 = memory_get_usage(false);
         $batch1B = str_repeat($dataFrame(1, 'a', false), 512);
         for ($b = 0; $b < 64; $b++) {
            $writeAll($Peer11a, $Conn11a, $Sock11a, $batch1B);
            $drain($Peer11a);
         }
         $memDelta11 = memory_get_usage(false) - $memBefore11;
         $ampChunkCount = isset($H211a->Streams[1]->Reader) ? count($ReaderChunksProp->getValue($H211a->Streams[1]->Reader)) : -1;
         $ampRatioOk = $memDelta11 < 32_768 * 4 && $ampChunkCount > 0 && $ampChunkCount <= 4;
         fwrite($Peer11a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $Conn11a->reading($Sock11a);
         $pumpReactor($Select, 4);
         $drain($Peer11a);

         // Sibling buffered stream 3 holds 65,535 B while sibling streamed stream 5 consumes 2,000 x 1-byte chunks
         $writeAll(
            $Peer11a,
            $Conn11a,
            $Sock11a,
            $headersFrame(3, 'POST', '/buffered-sib', [], false)
            . $dataFrame(3, str_repeat('B', 16_384), false)
            . $dataFrame(3, str_repeat('B', 16_384), false)
            . $dataFrame(3, str_repeat('B', 16_384), false)
            . $dataFrame(3, str_repeat('B', 16_383), false)
         );
         $drain($Peer11a);
         $sibFootBefore = $FootProp->getValue($H211a->Bodies);
         fwrite($Peer11a, $headersFrame(5, 'POST', '/sib-read', [], false));
         $Conn11a->reading($Sock11a);
         $drain($Peer11a);
         $oneBx100 = str_repeat($dataFrame(5, 'x', false), 100);
         for ($c = 0; $c < 20; $c++) {
            $writeAll($Peer11a, $Conn11a, $Sock11a, $oneBx100);
            $pumpReactor($Select, 2);
            $drain($Peer11a);
         }
         fwrite($Peer11a, $dataFrame(5, '', true));
         $Conn11a->reading($Sock11a);
         $pumpReactor($Select, 4);
         $drain($Peer11a);
         $sibFootExact = $H211a->Bodies->retained === 65_535 && $FootProp->getValue($H211a->Bodies) === $sibFootBefore;

         // R2-F1b: 2 uncoalesced chunks (16,384 + 3,616 B) on stream 7; reading chunk 1 leaves exact weigh(3,616) delta!
         $writeAll(
            $Peer11a,
            $Conn11a,
            $Sock11a,
            $headersFrame(7, 'POST', '/partial-fp', [], false)
            . $dataFrame(7, str_repeat('P', 16_384), false)
            . $dataFrame(7, str_repeat('Q', 3_616), false)
         );
         $drain($Peer11a);
         $unblockPartial11 = true;
         $pumpReactor($Select, 6);
         $partialFpExact = $partialRead1Len === 16_384
            && $H211a->Bodies->retained === (65_535 + 3_616)
            && $FootProp->getValue($H211a->Bodies) === ($sibFootBefore + Buffers::weigh(3_616));
         $sibFootExact = $sibFootExact && $partialFpExact;
         $Conn11a->close();

         // 11b: F13 maxStreamBodySize (HEAD 413 + 0=unlimited + BodyParser cap + Reader::limit monotonicity)
         $LimitMono = new Reader(0);
         $LimitMono->limit(10);
         $afterSet10 = $LimitMono->maxBytes;
         $LimitMono->limit(100);
         $afterRaise100 = $LimitMono->maxBytes;
         $LimitMono->limit(5);
         $afterLower5 = $LimitMono->maxBytes;
         $limitMonoOk = $afterSet10 === 10 && $afterRaise100 === 10 && $afterLower5 === 5;

         Request::$maxStreamBodySize = 10;
         [$Conn11b, $Sock11b, $Peer11b] = $newH2('10.50.11.2');
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            if ($Req->URI === '/unlim-bp') {
               return (new BodyParser(maxSize: 10))->process($Req, $Res, static function (Request $R, Response $S): Response {
                  return $S->defer(static function (Response $S, Request $Snap): void {
                     while ($Snap->Body->read() !== null) {
                     }
                     $S(code: 200, body: 'ok');
                  });
               });
            }
            return $Res->defer(static function (Response $S, Request $Snap): void {
               $buf = '';
               while (($c = $Snap->Body->read()) !== null) {
                  $buf .= $c;
               }
               $S(code: 200, body: "got:{$buf}:rec={$Snap->Body->received}:end=" . ($Snap->Body->ended ? '1' : '0'));
            });
         };
         $Dec11b = new HPACK(4096);
         fwrite($Peer11b, $headersFrame(1, 'POST', '/unlim', [['content-length', '20']], false));
         $Conn11b->reading($Sock11b);
         [$fCap413] = $parseFrames($drain($Peer11b));
         $capAtHeaders413 = '';
         foreach ($fCap413 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $h11b = $decodeHeaders($fr['payload'], $Dec11b);
               if ($fr['stream'] === 1) {
                  $capAtHeaders413 = (string) ($h11b[':status'] ?? '');
               }
            }
         }
         Request::$maxStreamBodySize = 0; // unlimited!
         fwrite(
            $Peer11b,
            $headersFrame(3, 'POST', '/unlim', [['content-length', '5']], false)
            . $dataFrame(3, 'hello', true)
            . $headersFrame(5, 'POST', '/unlim', [], false)
            . $dataFrame(5, 'world', true)
            . $headersFrame(7, 'POST', '/unlim-bp', [], false)
            . $dataFrame(7, '123456789012', true)
         );
         $Conn11b->reading($Sock11b);
         $pumpReactor($Select, 6);
         [$fUnlim] = $parseFrames($drain($Peer11b));
         $unlimCLBody = '';
         $unlimNoCLBody = '';
         $unlimBpStatus = '';
         foreach ($fUnlim as $fr) {
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_DATA) {
               $unlimCLBody .= $fr['payload'];
            }
            if ($fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_DATA) {
               $unlimNoCLBody .= $fr['payload'];
            }
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $h11b = $decodeHeaders($fr['payload'], $Dec11b);
               if ($fr['stream'] === 7) {
                  $unlimBpStatus = (string) ($h11b[':status'] ?? '');
               }
            }
         }
         $Conn11b->close();
         Request::$maxStreamBodySize = 100 * 1024 * 1024;

         // 11c: H5 (>= 16 KiB advances idleDeadline), H6 (supply===0 pauses & read re-arms), H3/H9/H10 (Budget->503, Idle/Wall->408), F4/F8/F9, F11
         $unblockIdle = false;
         $clTrailerCause = null;
         $bodyCloseCheck = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$unblockIdle, &$clTrailerCause, &$bodyCloseCheck): Response {
            if ($Req->URI === '/idle-ops') {
               return $Res->defer(static function (Response $S, Request $Snap) use (&$unblockIdle): void {
                  while ($unblockIdle === false) {
                     $S->wait();
                  }
                  $Snap->Body->read();
                  $Snap->Body->read();
                  $Snap->Body->read();
                  $S->sleep(5);
               });
            }
            if ($Req->URI === '/budget-hit' || $Req->URI === '/timeout-408') {
               return $Res->defer(static function (Response $S, Request $Snap): void {
                  while ($Snap->Body->read() !== null) {
                  }
                  $S(code: 200, body: 'never');
               });
            }
            if ($Req->URI === '/cl-trailer') {
               return $Res->defer(static function (Response $S, Request $Snap) use (&$clTrailerCause): void {
                  try {
                     while ($Snap->Body->read() !== null) {
                     }
                  }
                  catch (Failure $F) {
                     $clTrailerCause = $F->Cause->value;
                  }
                  $S(code: 200, body: 'caught');
               });
            }
            if ($Req->URI === '/body-close') {
               return $Res->defer(static function (Response $S, Request $Snap) use (&$bodyCloseCheck): void {
                  $Snap->Body->close();
                  $readCause = 'none';
                  try {
                     $Snap->Body->read();
                  }
                  catch (Failure $F) {
                     $readCause = $F->Cause->value;
                  }
                  $rawTrapped = false;
                  try {
                     $_ = $Snap->Body->raw;
                  }
                  catch (LogicException) {
                     $rawTrapped = true;
                  }
                  $bodyCloseCheck = [
                     'streamed' => $Snap->Body->streamed,
                     'ended' => $Snap->Body->ended,
                     'readCause' => $readCause,
                     'rawTrapped' => $rawTrapped,
                  ];
                  $S(code: 200, body: 'ok');
               });
            }
            if ($Req->URI === '/closed-leak') {
               return $Res->defer(static function (Response $S, Request $Snap): void {
                  $Snap->Body->close();
                  $Snap->Body->read(); // uncaught Body\Failure(Causes::Closed)
               });
            }
            return $Res(code: 200, body: 'ok');
         };

         [$Conn11c, $Sock11c, $Peer11c, $H211c] = $newH2('10.50.11.3');
         Decoder_HTTP2::$maxStreamIdleTime = 5;
         // H5 + H6 on stream 1
         fwrite($Peer11c, $headersFrame(1, 'POST', '/idle-ops', [], false));
         $Conn11c->reading($Sock11c);
         $pumpReactor($Select, 2);
         $lowIdleDeadline = (int) hrtime(true) + 1_000_000_000; // 1s in future (< 5s maxStreamIdleTime)
         $H211c->Streams[1]->idleDeadline = $lowIdleDeadline;
         $writeAll($Peer11c, $Conn11c, $Sock11c, $dataFrame(1, str_repeat('Q', 16_384), false));
         $idleAdvanced16k = ($H211c->Streams[1]->idleDeadline ?? 0) > $lowIdleDeadline;
         // Exhaust rest of 65,535 stream window -> supply===0 pauses idleDeadline to 0!
         $writeAll(
            $Peer11c,
            $Conn11c,
            $Sock11c,
            $dataFrame(1, str_repeat('Q', 16_384), false)
            . $dataFrame(1, str_repeat('Q', 16_384), false)
            . $dataFrame(1, str_repeat('Q', 16_383), false)
         );
         $idlePausedZero = ($H211c->Streams[1]->supply ?? -1) === 0 && ($H211c->Streams[1]->idleDeadline ?? -1) === 0;
         // Unblock handler to read -> replenishes stream window & re-arms idleDeadline > 0!
         $unblockIdle = true;
         $pumpReactor($Select, 6);
         $idleRearmed = ($H211c->Streams[1]->idleDeadline ?? 0) > 0;
         fwrite($Peer11c, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $Conn11c->reading($Sock11c);
         $pumpReactor($Select, 4);
         $drain($Peer11c);

         // H9: uncaught IdleTimeout (stream 3) & WallTimeout (stream 5) -> 408
         fwrite(
            $Peer11c,
            $headersFrame(3, 'POST', '/timeout-408', [], false)
            . $headersFrame(5, 'POST', '/timeout-408', [], false)
         );
         $Conn11c->reading($Sock11c);
         $pumpReactor($Select, 4);
         $H211c->Streams[3]->idleDeadline = (int) hrtime(true) - 1;
         $H211c->Streams[5]->deadline = (int) hrtime(true) - 1;
         $callExpire($H211c);
         $pumpReactor($Select, 6);
         [$fT408] = $parseFrames($drain($Peer11c));
         $idle408 = '';
         $wall408 = '';
         foreach ($fT408 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $st = (string) ($decodeHeaders($fr['payload'])[':status'] ?? '');
               if ($fr['stream'] === 3) {
                  $idle408 = $st;
               }
               if ($fr['stream'] === 5) {
                  $wall408 = $st;
               }
            }
         }

         // F8: streamed trailing HEADERS with Content-Length mismatch -> LengthMismatch
         fwrite(
            $Peer11c,
            $headersFrame(7, 'POST', '/cl-trailer', [['content-length', '10']], false)
            . $dataFrame(7, '12345', false)
            . $trailerFrame(7, [['x-end', '1']])
         );
         $Conn11c->reading($Sock11c);
         $pumpReactor($Select, 6);
         $drain($Peer11c);

         // F4 + F9: bodyless HEADERS(END_STREAM, content-length: 10) -> PROTOCOL_ERROR, incompleteCount === 0, late delta === 0
         $lateBeforeBodylessCL = $H211c->Bodies->late;
         fwrite($Peer11c, $headersFrame(9, 'POST', '/cl-trailer', [['content-length', '10']], true));
         $Conn11c->reading($Sock11c);
         [$fBodylessCL] = $parseFrames($drain($Peer11c));
         $bodylessCLRst = false;
         foreach ($fBodylessCL as $fr) {
            if ($fr['stream'] === 9 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Protocol->value) {
               $bodylessCLRst = true;
            }
         }
         $incAfterBodylessCL = $readIncompleteCount($H211c);
         $lateAfterBodylessCL = $H211c->Bodies->late - $lateBeforeBodylessCL;

         // F11: Body::close() keeps traps + throws Closed; uncaught Closed resets stream cleanly
         fwrite($Peer11c, $headersFrame(11, 'POST', '/body-close', [], false));
         $Conn11c->reading($Sock11c);
         $pumpReactor($Select, 4);
         $drain($Peer11c);
         fwrite($Peer11c, $headersFrame(13, 'POST', '/closed-leak', [], false));
         $Conn11c->reading($Sock11c);
         $pumpReactor($Select, 6);
         [$fClosedLeak] = $parseFrames($drain($Peer11c));
         $closedLeakRst = false;
         foreach ($fClosedLeak as $fr) {
            if ($fr['stream'] === 13 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Cancel->value) {
               $closedLeakRst = true;
            }
         }
         $openedAfterClosedLeak = $H211c->opened;
         $Conn11c->close();

         // H3 + H10: Bodies budget exhaustion -> Causes::Budget -> uncaught HTTP 503
         Decoder_HTTP2::$maxConnectionBodySize = 1024;
         [$Conn11d, $Sock11d, $Peer11d] = $newH2('10.50.11.4');
         fwrite(
            $Peer11d,
            $headersFrame(1, 'POST', '/budget-hit', [], false)
            . $dataFrame(1, str_repeat('M', 2048), false)
         );
         $Conn11d->reading($Sock11d);
         $pumpReactor($Select, 6);
         [$fBud503] = $parseFrames($drain($Peer11d));
         $budget503 = '';
         foreach ($fBud503 as $fr) {
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
               $budget503 = (string) ($decodeHeaders($fr['payload'])[':status'] ?? '');
            }
         }
         $Conn11d->close();
         Decoder_HTTP2::$maxConnectionBodySize = $oldMaxConnBody;
         Decoder_HTTP2::$maxStreamIdleTime = 30;

         // L1: Reader Redactable + #[Secret] hides authorization/cookie trailers & chunks
         $SecReader = new Reader(1024);
         $SecReader->push('TOP-SECRET-BODY-123', 19);
         $SecReader->finish(['authorization' => 'Bearer SECRET-JWT', 'cookie' => 'sid=SECRET', 'x-ok' => 'visible']);
         ob_start();
         var_dump($SecReader);
         $readerDump = (string) ob_get_clean();
         $readerRedacted = str_contains($readerDump, 'TOP-SECRET-BODY-123') === false
            && str_contains($readerDump, 'SECRET-JWT') === false
            && str_contains($readerDump, 'sid=SECRET') === false
            && str_contains($readerDump, 'visible');

         // L3: Failure::$trace strips Fiber::class, 'args', and 'object' under zend.exception_ignore_args=0
         $oldIgnoreArgs = ini_get('zend.exception_ignore_args');
         ini_set('zend.exception_ignore_args', '0');
         $failureTraceClean = true;
         $Maker = static function (object $SecretObj, string $secretPayload): Failure {
            return new Failure(Causes::Reset, 'scrub-check');
         };
         $FailFiber = new Fiber(static fn () => $Maker($Conn11d, 'RAW-BUFFER-SECRET'));
         $FailFiber->start();
         $FailObj = $FailFiber->getReturn();
         if ($oldIgnoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $oldIgnoreArgs);
         }
         if ($FailObj instanceof Failure) {
            foreach ($FailObj->getTrace() as $frame) {
               if (
                  ($frame['class'] ?? null) === Fiber::class
                  || array_key_exists('args', $frame)
                  || array_key_exists('object', $frame)
               ) {
                  $failureTraceClean = false;
                  break;
               }
            }
         }
         else {
            $failureTraceClean = false;
         }

         yield new Assertion(
            description: '11: TM3/F1/F4/F11/F13/L1/L3 coalescing & sibling footprint, maxStreamBodySize=0 + limit monotonicity, idle quantum/pause, 408/503, bodyless CL, Body::close(), redaction & trace scrub'
         )
            ->expect([
               'ampRatioOk' => $ampRatioOk,
               'sibFootExact' => $sibFootExact,
               'limitMonoOk' => $limitMonoOk,
               'capAtHeaders413' => $capAtHeaders413,
               'unlimCLBody' => $unlimCLBody,
               'unlimNoCLBody' => $unlimNoCLBody,
               'unlimBpStatus' => $unlimBpStatus,
               'idleAdvanced16k' => $idleAdvanced16k,
               'idlePausedZero' => $idlePausedZero,
               'idleRearmed' => $idleRearmed,
               'idle408' => $idle408,
               'wall408' => $wall408,
               'budget503' => $budget503,
               'clTrailerCause' => $clTrailerCause,
               'bodylessCLRst' => $bodylessCLRst,
               'incAfterBodylessCL' => $incAfterBodylessCL,
               'lateAfterBodylessCL' => $lateAfterBodylessCL,
               'bodyCloseCheck' => $bodyCloseCheck,
               'closedLeakRst' => $closedLeakRst,
               'openedAfterClosedLeak' => $openedAfterClosedLeak,
               'readerRedacted' => $readerRedacted,
               'failureTraceClean' => $failureTraceClean,
            ])
            ->to->be([
               'ampRatioOk' => true,
               'sibFootExact' => true,
               'limitMonoOk' => true,
               'capAtHeaders413' => '413',
               'unlimCLBody' => 'got:hello:rec=5:end=1',
               'unlimNoCLBody' => 'got:world:rec=5:end=1',
               'unlimBpStatus' => '413',
               'idleAdvanced16k' => true,
               'idlePausedZero' => true,
               'idleRearmed' => true,
               'idle408' => '408',
               'wall408' => '408',
               'budget503' => '503',
               'clTrailerCause' => Causes::LengthMismatch->value,
               'bodylessCLRst' => true,
               'incAfterBodylessCL' => 0,
               'lateAfterBodylessCL' => 0,
               'bodyCloseCheck' => [
                  'streamed' => true,
                  'ended' => false,
                  'readCause' => Causes::Closed->value,
                  'rawTrapped' => true,
               ],
               'closedLeakRst' => true,
               'openedAfterClosedLeak' => 0,
               'readerRedacted' => true,
               'failureTraceClean' => true,
            ])
            ->assert();

         // ==================================================================
         // (12) TM4 + F2 + F5 + F7 + F8 + F16 + L2: Writer lifecycle/AccessLog/
         //      Fiber pooling/GC refcount/explicit abort, pre-commit sealing
         //      (Compression/ETag/304/re-entrancy), open(headers:) merge, TE strip,
         //      Writer::measure() $backlogOffsets & Writer::wait() trickle stall
         // ==================================================================
         Decoder_HTTP2::$Streamed = null;
         $ResponsePoolProp->setValue(null, []);
         $logs12 = [];
         $Access12 = new AccessLog(Formatter: static function (array $entry) use (&$logs12): string {
            $logs12[] = [
               'target' => $entry['target'],
               'code' => $entry['code'],
               'bytes' => $entry['bytes'],
               'id' => $entry['id'],
               'cancelled' => $entry['cancelled'],
            ];
            return '';
         });
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe($Access12, new Compression(minSize: 0), new ETag);

         $postEvict12 = [];
         $writerProps12 = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$postEvict12, &$writerProps12): Response {
            if ($Req->URI === '/w-explicit') {
               return $Res->defer(static function (Response $S) use (&$postEvict12, &$writerProps12): void {
                  $S->Header->set('X-Request-Id', 'id-inline-1');
                  $S->Body->raw = 'stale-seed';
                  $W = $S->open(code: 200, headers: ['Content-Type' => 'text/plain'], watermark: 4096);
                  $W->write('hello-stream');
                  $S->wait();
                  $W->close();
                  $writerProps12 = [
                     'written' => $W->written,
                     'watermark' => $W->watermark,
                     'closed' => $W->closed,
                     'aborted' => $W->aborted,
                  ];
                  try {
                     $S->sleep(0.01);
                     $postEvict12['explicit'] = 'none';
                  }
                  catch (Eviction) {
                     $postEvict12['explicit'] = 'evicted';
                  }
               }, evict: true);
            }
            if ($Req->URI === '/w-auto') {
               return $Res->defer(static function (Response $S): void {
                  $S->wait();
                  $S->Header->set('X-Request-Id', 'id-after-2');
                  $W = $S->open(code: 201);
                  $W->write('auto-body');
                  // intentionally return without $W->close() -> auto-close!
               }, evict: false);
            }
            if ($Req->URI === '/w-abort') {
               return $Res->defer(static function (Response $S) use (&$postEvict12): void {
                  $S->wait();
                  $W = $S->open(code: 200);
                  $W->write('part');
                  $W->abort(Errors::Internal);
                  try {
                     $S->sleep(0.01);
                     $postEvict12['abort'] = $W->aborted ? 'none' : 'not-aborted';
                  }
                  catch (Eviction) {
                     $postEvict12['abort'] = 'evicted';
                  }
               }, evict: true);
            }
            if ($Req->URI === '/w-head') {
               return $Res->defer(static function (Response $S) use (&$postEvict12): void {
                  $W = $S->open(code: 200);
                  try {
                     $S->sleep(0.01);
                     $postEvict12['head'] = $W->closed ? 'none' : 'not-closed';
                  }
                  catch (Eviction) {
                     $postEvict12['head'] = 'evicted';
                  }
               }, evict: true);
            }
            return $Res(code: 200, body: 'ok');
         };

         [$Conn12a, $Sock12a, $Peer12a, $H212a] = $newH2('10.50.12.1');
         fwrite($Peer12a, $headersFrame(1, 'GET', '/w-explicit', [['accept-encoding', 'gzip'], ['if-none-match', '*']], true));
         $Conn12a->reading($Sock12a);
         $pumpReactor($Select, 8);
         $w12Exp = $drain($Peer12a);
         $pool12AfterExplicit = count($ResponsePoolProp->getValue(null));

         fwrite($Peer12a, $headersFrame(3, 'GET', '/w-auto', [], true));
         $Conn12a->reading($Sock12a);
         $pumpReactor($Select, 8);
         $w12Auto = $drain($Peer12a);
         [$f12Auto] = $parseFrames($w12Auto);
         $autoEndStream = false;
         foreach ($f12Auto as $fr) {
            if ($fr['stream'] === 3 && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $autoEndStream = true;
            }
         }
         $autoOpenedZero = $H212a->opened === 0;

         fwrite($Peer12a, $headersFrame(5, 'GET', '/w-abort', [], true));
         $Conn12a->reading($Sock12a);
         $pumpReactor($Select, 8);
         $drain($Peer12a);

         fwrite($Peer12a, $headersFrame(7, 'HEAD', '/w-head', [], true));
         $Conn12a->reading($Sock12a);
         $pumpReactor($Select, 8);
         $drain($Peer12a);
         $Conn12a->close();

         // Verify Compression did NOT stamp content-encoding on stream 1
         [$f12Exp] = $parseFrames($w12Exp);
         $stream1NoGzip = true;
         foreach ($f12Exp as $fr) {
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
               $hdrs12 = $decodeHeaders($fr['payload']);
               if (isSet($hdrs12['content-encoding']) || ($hdrs12[':status'] ?? '') !== '200') {
                  $stream1NoGzip = false;
               }
            }
         }

         // F5: Custom Sealing middleware mutating status to 304 OR re-entering open() throws LogicException before wire bytes
         $Mut304 = new class implements Middleware, Sealing {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               return $Next($Request, $Response);
            }
            public function seal (Request $Request, Response $Response): void
            {
               if ($Request->URI === '/reenter') {
                  $Response->open(code: 200);
               }
               else {
                  $Response->code(304);
               }
            }
         };
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe($Mut304);
         $sealGuardErrs = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$sealGuardErrs): Response {
            $u = $Req->URI;
            return $Res->defer(static function (Response $S) use ($u, &$sealGuardErrs): void {
               try {
                  $S->open(code: 200);
                  $sealGuardErrs[$u] = 'no-throw';
               }
               catch (LogicException) {
                  $sealGuardErrs[$u] = LogicException::class;
               }
               $S(code: 200, body: 'clean');
            });
         };
         [$Conn12b, $Sock12b, $Peer12b] = $open('10.50.12.2');
         fwrite($Peer12b, "GET /mut304 HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $Conn12b->reading($Sock12b);
         $pumpReactor($Select, 6);
         $wMut304 = $drain($Peer12b);
         fwrite($Peer12b, "GET /reenter HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $Conn12b->reading($Sock12b);
         $pumpReactor($Select, 6);
         $drain($Peer12b);
         $Conn12b->close();
         $no304Smuggle = str_contains($wMut304, 'Transfer-Encoding: chunked') === false;

         // F16: open(headers:) overrides prior Header::set() & preserves prior Header::prepare(); L2: compress() strips TE
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            $Res->Header->set('Content-Type', 'application/json');
            $Res->Header->prepare(['X-Pre' => 'keep']);
            return $Res->defer(static function (Response $S): void {
               $W = $S->open(code: 200, headers: ['Content-Type' => 'text/event-stream', 'X-New' => 'yes']);
               $W->write('ok');
               $W->close();
            });
         };
         [$Conn12c, $Sock12c, $Peer12c] = $open('10.50.12.3');
         fwrite($Peer12c, "GET /hdr-merge HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $Conn12c->reading($Sock12c);
         $pumpReactor($Select, 6);
         $wHdrMerge = $drain($Peer12c);
         $Conn12c->close();
         $hdrMergeOk = stripos($wHdrMerge, 'Content-Type: text/event-stream') !== false
            && stripos($wHdrMerge, 'Content-Type: application/json') === false
            && stripos($wHdrMerge, 'X-Pre: keep') !== false
            && stripos($wHdrMerge, 'X-New: yes') !== false;
         $teStripped = isSet($decodeHeaders(Encoder_HTTP2::compress(200, "Server: Bootgly\r\nTE: gzip\r\nConnection: close", 0))['te']) === false;

         // F2 GC refcount check under gc_disable()
         gc_collect_cycles();
         gc_disable();
         $ResponsePoolProp->setValue(null, []);
         $gcRefs = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$gcRefs): Response {
            return $Res->defer(static function (Response $S, Request $Snap) use (&$gcRefs): void {
               $W = $S->open(code: 200);
               $W->write('ok');
               $W->close();
               $gcRefs = [
                  'Response' => WeakReference::create($S),
                  'Request' => WeakReference::create($Snap),
                  'Writer' => WeakReference::create($W),
               ];
            });
         };
         [$Conn12g, $Sock12g, $Peer12g] = $newH2('10.50.12.4');
         fwrite($Peer12g, $headersFrame(1, 'GET', '/gc', [], true));
         $Conn12g->reading($Sock12g);
         $pumpReactor($Select, 4);
         $drain($Peer12g);
         $Conn12g->close();
         $Conn12g->Decoder = null;
         $Conn12g->decoded = null;
         $ResponsePoolProp->setValue(null, []);
         $pumpReactor($Select, 4);
         $gcNoCycleLeak = $gcRefs['Response']->get() === null
            && $gcRefs['Request']->get() === null
            && $gcRefs['Writer']->get() === null;
         gc_enable();

         // F8 + I7: Writer::measure() subtracts $backlogOffsets (watermark=512 parks after 512/1024 drain, then wakes on WU(1)!)
         $f8Stage = 0;
         $f8Ret = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$f8Stage, &$f8Ret): Response {
            return $Res->defer(static function (Response $S) use (&$f8Stage, &$f8Ret): void {
               $W = $S->open(code: 200, watermark: 512);
               $f8Stage = 1;
               $f8Ret = $W->write(str_repeat('A', 1024));
               $f8Stage = 2;
               $W->close();
            });
         };
         [$Conn12f8, $Sock12f8, $Peer12f8] = $newH2('10.50.12.5', initialWindow: 512);
         fwrite($Peer12f8, $headersFrame(1, 'GET', '/f8', [], true));
         $Conn12f8->reading($Sock12f8);
         $pumpReactor($Select, 4);
         $drain($Peer12f8);
         $f8ParkedBeforeWU = $f8Stage === 1;
         fwrite($Peer12f8, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 1)));
         $Conn12f8->reading($Sock12f8);
         $pumpReactor($Select, 6);
         $drain($Peer12f8);
         $Conn12f8->close();
         $f8WokeImmediately = $f8ParkedBeforeWU && $f8Stage === 2 && $f8Ret === true;

         // F7: Writer::wait() aborts with ENHANCE_YOUR_CALM on sub-quantum trickle (1 B @ wm=1 AND 2 KiB @ wm=4096)
         TCP_Server_CLI::$maxWriteWallTime = 1;
         $trickleAborts = [];
         foreach (['wm1' => [1, 1, 10], 'wm4096' => [4096, 2048, 4096]] as $tk => [$wm, $wu, $sz]) {
            $abortedTk = null;
            SAPI::$Handler = static function (Request $Req, Response $Res) use ($wm, $sz, &$abortedTk): Response {
               return $Res->defer(static function (Response $S) use ($wm, $sz, &$abortedTk): void {
                  $W = $S->open(code: 200, watermark: $wm);
                  for ($k = 0; $k < 4; $k++) {
                     if ($W->write(str_repeat('T', $sz)) === false) {
                        $abortedTk = true;
                        return;
                     }
                  }
                  $W->close();
                  $abortedTk = false;
               });
            };
            [$Ct, $St, $Pt] = $newH2($tk === 'wm1' ? '10.50.12.6' : '10.50.12.7', initialWindow: 0);
            fwrite($Pt, $headersFrame(1, 'GET', '/trickle', [], true));
            $Ct->reading($St);
            $drain($Pt);
            $rstCalm = false;
            for ($step = 0; $step < 4; $step++) {
               $Select->defer((int) hrtime(true) + 400_000_000, static function () use ($Select): void {
                  $Select->loop = false;
               });
               $Select->loop = true;
               $Select->loop();
               $Select->loop = true;
               if ($Ct->status <= Connections::STATUS_ESTABLISHED) {
                  @fwrite($Pt, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', $wu)));
                  $Ct->reading($St);
               }
               $pumpReactor($Select, 2);
               [$ft] = $parseFrames($drain($Pt));
               foreach ($ft as $fr) {
                  if ($fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::EnhanceYourCalm->value) {
                     $rstCalm = true;
                  }
               }
               if ($rstCalm) {
                  break;
               }
            }
            $Ct->close();
            $trickleAborts[$tk] = ($abortedTk === true && $rstCalm);
         }
         TCP_Server_CLI::$maxWriteWallTime = 5;

         yield new Assertion(
            description: '12: TM4/F2/F5/F7/F8/F16/L2 Writer lifecycle, AccessLog, pooling, GC refcount, sealing guards, header merge, TE strip, backlogOffsets & trickle stalls'
         )
            ->expect([
               'logs' => $logs12,
               'postEvict' => $postEvict12,
               'autoClosedOnWire' => $autoEndStream && $autoOpenedZero,
               'writerProps' => $writerProps12,
               'poolReused' => $pool12AfterExplicit >= 1,
               'stream1NoGzip' => $stream1NoGzip,
               'sealGuardErrs' => $sealGuardErrs,
               'no304Smuggle' => $no304Smuggle,
               'hdrMergeOk' => $hdrMergeOk,
               'teStripped' => $teStripped,
               'gcNoCycleLeak' => $gcNoCycleLeak,
               'f8WokeImmediately' => $f8WokeImmediately,
               'trickleAborts' => $trickleAborts,
            ])
            ->to->be([
               'logs' => [
                  ['target' => '/w-explicit', 'code' => 200, 'bytes' => 12, 'id' => 'id-inline-1', 'cancelled' => false],
                  ['target' => '/w-auto', 'code' => 201, 'bytes' => 9, 'id' => 'id-after-2', 'cancelled' => false],
                  ['target' => '/w-abort', 'code' => null, 'bytes' => null, 'id' => null, 'cancelled' => true],
                  ['target' => '/w-head', 'code' => 200, 'bytes' => 0, 'id' => null, 'cancelled' => false],
               ],
               'postEvict' => ['explicit' => 'none', 'abort' => 'none', 'head' => 'none'],
               'autoClosedOnWire' => true,
               'writerProps' => [
                  'written' => 12,
                  'watermark' => 4096,
                  'closed' => true,
                  'aborted' => false,
               ],
               'poolReused' => true,
               'stream1NoGzip' => true,
               'sealGuardErrs' => [
                  '/mut304' => LogicException::class,
                  '/reenter' => LogicException::class,
               ],
               'no304Smuggle' => true,
               'hdrMergeOk' => true,
               'teStripped' => true,
               'gcNoCycleLeak' => true,
               'f8WokeImmediately' => true,
               'trickleAborts' => ['wm1' => true, 'wm4096' => true],
            ])
            ->assert();

         // ==================================================================
         // (13) TM4 + F10 + I1-I5 + I11-I17: Parked-backlog >16 KiB trailers
         //      (CONTINUATION), post-head LengthMismatch/Timeout RST codes,
         //      cross-Fiber write & pre-write Eviction, full open() guards
         //      (304/100/append/upload/end/upgrade/hint), HTTP/1.1 HEAD+close/
         //      trailers, HTTP/1.0 Writer, and HTTP/1.1 Body::read() outside defer
         // ==================================================================
         Decoder_HTTP2::$Streamed = new Matcher(['POST /post-len']);
         SAPI::$Middlewares = new Middlewares;
         $DummyProto = new class implements Protocol {
            public function negotiate (Request $Request, array &$fields): int
            {
               return 101;
            }
            public function upgrade (
               Connection $Connection,
               Request $Request,
               #[SensitiveParameter] array $fields,
               #[SensitiveParameter] string $extra
            ): void
            {
            }
         };

         // 13a: Parked-backlog Writer::close($bigTrailers > 16 KiB -> CONTINUATION) + post-head LengthMismatch & Timeout
         $bigTrailerVal = str_repeat('v', 18_000);
         $extraOpenGuards = [];
         $crossFiberErr = null;
         $preWriteEvicted = false;
         $SharedWriter = null;
         $Conn13a2 = null;
         $Sock13a2 = null;
         $Peer13a2 = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (
            $bigTrailerVal,
            $DummyProto,
            &$extraOpenGuards,
            &$crossFiberErr,
            &$preWriteEvicted,
            &$SharedWriter,
            &$Conn13a2,
            &$Sock13a2,
            &$Peer13a2
         ): Response {
            if ($Req->URI === '/big-trailers') {
               return $Res->defer(static function (Response $S) use ($bigTrailerVal): void {
                  $W = $S->open(code: 200);
                  $W->write('parked');
                  $W->close(['x-big' => $bigTrailerVal]);
               });
            }
            if ($Req->URI === '/post-len') {
               return $Res->defer(static function (Response $S, Request $Snap): void {
                  $W = $S->open(code: 200);
                  $W->write('head-sent');
                  while ($Snap->Body->read() !== null) {
                  }
               });
            }
            if ($Req->URI === '/post-timeout') {
               return $Res->defer(static function (Response $S): void {
                  // Phase 6: deferredTimeout stops at head commitment; producer
                  // idleTimeout bounds post-head silence and maps to ENHANCE_YOUR_CALM.
                  $W = $S->open(code: 200, idleTimeout: 0.05);
                  $W->write('slow');
                  $S->sleep(5);
               });
            }
            if ($Req->URI === '/post-timeout-throw') {
               return $Res->defer(static function (Response $S): void {
                  // Pins Response::loop() Writer::classify(Timeout) while Writer is open.
                  $W = $S->open(code: 200);
                  $W->write('throwing-timeout');
                  throw new Timeout(0.05);
               });
            }
            if ($Req->URI === '/extra-guards') {
               return $Res->defer(static function (Response $S) use ($DummyProto, &$extraOpenGuards, &$SharedWriter): void {
                  foreach ([
                     'status_304' => static fn (): mixed => $S->open(code: 304),
                     'status_100' => static fn (): mixed => $S->open(code: 100),
                  ] as $gk => $gfn) {
                     try {
                        $gfn();
                        $extraOpenGuards[$gk] = 'no-throw';
                     }
                     catch (Throwable $E) {
                        $extraOpenGuards[$gk] = $E::class;
                     }
                  }
                  $W = $S->open(code: 200);
                  $SharedWriter = $W;
                  foreach ([
                     'append_after' => static fn (): mixed => $S->append('x'),
                     'upload_after' => static fn (): mixed => $S->upload('statics/alphanumeric.txt'),
                     'end_after' => static fn (): mixed => $S->end(),
                     'upgrade_after' => static fn (): mixed => $S->upgrade($DummyProto),
                  ] as $gk => $gfn) {
                     try {
                        $gfn();
                        $extraOpenGuards[$gk] = 'no-throw';
                     }
                     catch (LogicException) {
                        $extraOpenGuards[$gk] = LogicException::class;
                     }
                  }
                  $extraOpenGuards['hint_after'] = $S->hint('</a.css>; rel=preload') === $S ? 'returned-self' : 'other';
                  $S->sleep(0.05);
                  $W->close();
               });
            }
            if ($Req->URI === '/cross-fiber') {
               return $Res->defer(static function (Response $S) use (&$SharedWriter, &$crossFiberErr): void {
                  if ($SharedWriter instanceof Writer) {
                     try {
                        $SharedWriter->write('hijack');
                        $crossFiberErr = 'no-throw';
                     }
                     catch (LogicException) {
                        $crossFiberErr = LogicException::class;
                     }
                  }
                  $S(code: 200, body: 'done');
               });
            }
            if ($Req->URI === '/pre-write-evict') {
               return $Res->defer(static function (Response $S) use (&$preWriteEvicted, &$Conn13a2, &$Sock13a2, &$Peer13a2): void {
                  $W = $S->open(code: 200);
                  // Trigger peer RST_STREAM synchronously while this Fiber is running so
                  // `Evictions::$pending > 0` is armed BEFORE `$W->write()` executes (kills I16!).
                  if ($Conn13a2 !== null && is_resource($Sock13a2) && is_resource($Peer13a2)) {
                     fwrite($Peer13a2, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 17, pack('N', Errors::Cancel->value)));
                     $Conn13a2->reading($Sock13a2);
                  }
                  try {
                     $W->write('after-evict');
                     $preWriteEvicted = false;
                  }
                  catch (Eviction) {
                     $preWriteEvicted = true;
                  }
               }, evict: true);
            }
            return $Res(code: 200, body: 'ok');
         };

         [$Conn13a, $Sock13a, $Peer13a] = $newH2('10.50.13.1', initialWindow: 0);
         // Parked >16 KiB trailers on stream 1
         fwrite($Peer13a, $headersFrame(1, 'GET', '/big-trailers', [], true));
         $Conn13a->reading($Sock13a);
         $pumpReactor($Select, 4);
         $drain($Peer13a);
         fwrite($Peer13a, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 65_535)));
         $Conn13a->reading($Sock13a);
         $pumpReactor($Select, 6);
         [$fBigTr] = $parseFrames($drain($Peer13a));
         $sawContinuation = false;
         $bigTrBlock = '';
         $bigTrEnd = false;
         $bigTrDataCount = 0;
         $bigTrDataNoEnd = true;
         foreach ($fBigTr as $fr) {
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA) {
               $bigTrDataCount++;
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $bigTrDataNoEnd = false;
               }
            }
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
               $bigTrBlock .= $fr['payload'];
               $bigTrEnd = ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
            }
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_CONTINUATION) {
               $sawContinuation = true;
               $bigTrBlock .= $fr['payload'];
            }
         }
         $bigTrDecoded = $decodeHeaders($bigTrBlock);
         $Conn13a->close();

         // I14: Decoder_HTTP2::drain() post-loop tail-only trailer emission when backlog is empty
         [$Conn13i14, $Sock13i14, $Peer13i14, $H213i14] = $newH2('10.50.13.7');
         $TailStream = new Stream(1, 65_535, 65_535, $H213i14->Bodies, 0);
         $TailStream->trailers = HPACK::encode([['x-tail', 'only']]);
         [$tailFrames, $tailDone] = $H213i14->drain($TailStream, 1);
         [$fTailOnly] = $parseFrames($tailFrames);
         $tailOnlyOk = $tailDone
            && $TailStream->trailers === null
            && count($fTailOnly) === 1
            && $fTailOnly[0]['type'] === HTTP2::FRAME_HEADERS
            && ($fTailOnly[0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && ($decodeHeaders($fTailOnly[0]['payload'])['x-tail'] ?? '') === 'only';
         $TailStream->close();
         $Conn13i14->close();

         // Normal-window connection for post-head error RST codes, open() guards, cross-Fiber & pre-write Eviction
         [$Conn13a2, $Sock13a2, $Peer13a2] = $newH2('10.50.13.6');
         // Post-head LengthMismatch (stream 1 -> PROTOCOL_ERROR), idleTimeout (stream 3 -> ENHANCE_YOUR_CALM),
         // & open-Writer Timeout throw (stream 11 -> ENHANCE_YOUR_CALM)
         fwrite(
            $Peer13a2,
            $headersFrame(1, 'POST', '/post-len', [['content-length', '10']], false)
            . $dataFrame(1, 'short', true)
            . $headersFrame(3, 'GET', '/post-timeout', [], true)
            . $headersFrame(11, 'GET', '/post-timeout-throw', [], true)
         );
         $Conn13a2->reading($Sock13a2);
         $Select->defer((int) hrtime(true) + 80_000_000, static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop = true;
         $Select->loop();
         $Select->loop = true;
         $pumpReactor($Select, 6);
         [$fPostErrs] = $parseFrames($drain($Peer13a2));
         $postLenRst = -1;
         $postTimeoutRst = -1;
         $postTimeoutThrowRst = -1;
         foreach ($fPostErrs as $fr) {
            if ($fr['type'] === HTTP2::FRAME_RST_STREAM) {
               $ec = (int) (unpack('N', $fr['payload'])[1] ?? -1);
               if ($fr['stream'] === 1) {
                  $postLenRst = $ec;
               }
               if ($fr['stream'] === 3) {
                  $postTimeoutRst = $ec;
               }
               if ($fr['stream'] === 11) {
                  $postTimeoutThrowRst = $ec;
               }
            }
         }

         // Extra open() guards (stream 13) + cross-Fiber write attempt (stream 15) + pre-write Eviction (stream 17)
         fwrite(
            $Peer13a2,
            $headersFrame(13, 'GET', '/extra-guards', [], true)
            . $headersFrame(15, 'GET', '/cross-fiber', [], true)
            . $headersFrame(17, 'GET', '/pre-write-evict', [], true)
         );
         $Conn13a2->reading($Sock13a2);
         $pumpReactor($Select, 4);
         $Select->defer((int) hrtime(true) + 80_000_000, static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop = true;
         $Select->loop();
         $Select->loop = true;
         $pumpReactor($Select, 6);
         [$fExtra] = $parseFrames($drain($Peer13a2));
         $no103OnHint = true;
         foreach ($fExtra as $fr) {
            if ($fr['stream'] === 13 && $fr['type'] === HTTP2::FRAME_HEADERS) {
               if (($decodeHeaders($fr['payload'])[':status'] ?? '') === '103') {
                  $no103OnHint = false;
               }
            }
         }
         $Conn13a2->close();

         // 13b: F10 + I11 + F5 HTTP/1.x checks (HEAD+close, open(['Connection'=>'close']), HEAD+trailers, HTTP/1.0 Writer + trailer throw, sync Body::read() throw)
         $h1SyncReadErr = null;
         $h1HeadTrErr = null;
         $h10TrErr = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$h1SyncReadErr, &$h1HeadTrErr, &$h10TrErr): Response {
            if ($Req->URI === '/h1-sync-read') {
               try {
                  $Req->Body->read();
                  $h1SyncReadErr = 'no-throw';
               }
               catch (LogicException) {
                  $h1SyncReadErr = LogicException::class;
               }
               return $Res(code: 200, body: 'ok');
            }
            if ($Req->URI === '/h1-head-close') {
               return $Res->defer(static function (Response $S) use (&$h1HeadTrErr): void {
                  $W = $S->open(code: 200);
                  try {
                     $W->close(['x-digest' => 'ok']);
                  }
                  catch (Throwable $E) {
                     $h1HeadTrErr = $E::class;
                  }
               });
            }
            if ($Req->URI === '/h1-hdr-close') {
               return $Res->defer(static function (Response $S): void {
                  $W = $S->open(code: 200, headers: ['Connection' => 'close']);
                  $W->write('bye');
                  $W->close();
               });
            }
            if ($Req->URI === '/h10-writer') {
               return $Res->defer(static function (Response $S) use (&$h10TrErr): void {
                  $W = $S->open(code: 200);
                  $W->write('plain10');
                  try {
                     $W->close(['x-bad' => '1']);
                  }
                  catch (LogicException) {
                     $h10TrErr = LogicException::class;
                  }
                  $W->close();
               });
            }
            return $Res(code: 200, body: 'ok');
         };

         [$C13b1, $S13b1, $P13b1] = $open('10.50.13.2');
         fwrite($P13b1, "POST /h1-sync-read HTTP/1.1\r\nHost: phase5.test\r\nContent-Length: 3\r\n\r\nabc");
         $C13b1->reading($S13b1);
         $drain($P13b1);
         $C13b1->close();

         [$C13b2, $S13b2, $P13b2] = $open('10.50.13.3');
         fwrite($P13b2, "HEAD /h1-head-close HTTP/1.1\r\nHost: phase5.test\r\nConnection: close\r\n\r\n");
         $C13b2->reading($S13b2);
         $pumpReactor($Select, 4);
         $wHeadClose = $drain($P13b2);
         $headCloseSettled = $C13b2->status > Connections::STATUS_ESTABLISHED || is_resource($C13b2->Socket) === false;
         $C13b2->close();

         [$C13b3, $S13b3, $P13b3] = $open('10.50.13.4');
         fwrite($P13b3, "GET /h1-hdr-close HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $C13b3->reading($S13b3);
         $pumpReactor($Select, 4);
         $wHdrClose = $drain($P13b3);
         $hdrCloseSettled = $C13b3->status > Connections::STATUS_ESTABLISHED || is_resource($C13b3->Socket) === false;
         $C13b3->close();

         [$C13b4, $S13b4, $P13b4] = $open('10.50.13.5');
         fwrite($P13b4, "GET /h10-writer HTTP/1.0\r\nHost: phase5.test\r\n\r\n");
         $C13b4->reading($S13b4);
         $pumpReactor($Select, 4);
         $w10 = $drain($P13b4);
         $C13b4->close();
         $h10PlainOk = str_contains($w10, 'Transfer-Encoding:') === false && str_contains($w10, "\r\n\r\nplain10");

         yield new Assertion(
            description: '13: TM4/F10/I1-I5/I11-I17 parked >16 KiB trailers (CONTINUATION), post-head error RST codes, cross-Fiber/Eviction/open guards, HTTP/1.1 HEAD+close & HTTP/1.0'
         )
            ->expect([
               'bigTrContinuation' => $sawContinuation,
               'bigTrDataNoEnd' => $bigTrDataCount >= 1 && $bigTrDataNoEnd,
               'bigTrEnd' => $bigTrEnd,
               'bigTrValMatch' => ($bigTrDecoded['x-big'] ?? '') === $bigTrailerVal,
               'tailOnlyOk' => $tailOnlyOk,
               'postLenRst' => $postLenRst,
               'postTimeoutRst' => $postTimeoutRst,
               'postTimeoutThrowRst' => $postTimeoutThrowRst,
               'extraOpenGuards' => $extraOpenGuards,
               'no103OnHint' => $no103OnHint,
               'crossFiberErr' => $crossFiberErr,
               'preWriteEvicted' => $preWriteEvicted,
               'h1SyncReadErr' => $h1SyncReadErr,
               'h1HeadTrErr' => $h1HeadTrErr,
               'headCloseSettled' => $headCloseSettled && str_contains($wHeadClose, 'Connection: close'),
               'hdrCloseSettled' => $hdrCloseSettled && str_contains($wHdrClose, 'Connection: close'),
               'h10PlainOk' => $h10PlainOk,
               'h10TrErr' => $h10TrErr,
            ])
            ->to->be([
               'bigTrContinuation' => true,
               'bigTrDataNoEnd' => true,
               'bigTrEnd' => true,
               'bigTrValMatch' => true,
               'tailOnlyOk' => true,
               'postLenRst' => Errors::Protocol->value,
               'postTimeoutRst' => Errors::EnhanceYourCalm->value,
               'postTimeoutThrowRst' => Errors::EnhanceYourCalm->value,
               'extraOpenGuards' => [
                  'status_304' => LogicException::class,
                  'status_100' => InvalidArgumentException::class,
                  'append_after' => LogicException::class,
                  'upload_after' => LogicException::class,
                  'end_after' => LogicException::class,
                  'upgrade_after' => LogicException::class,
                  'hint_after' => 'returned-self',
               ],
               'no103OnHint' => true,
               'crossFiberErr' => LogicException::class,
               'preWriteEvicted' => true,
               'h1SyncReadErr' => LogicException::class,
               'h1HeadTrErr' => null,
               'headCloseSettled' => true,
               'hdrCloseSettled' => true,
               'h10PlainOk' => true,
               'h10TrErr' => LogicException::class,
            ])
            ->assert();

         // ==================================================================
         // (14) Round 2 Regression Pins (R2-SC-1..R2-SC-6, R2T-M1):
         //      - R2-SC-1: Bursty healthy HTTP/2 (INITIAL_WINDOW_SIZE=8192) &
         //        HTTP/1.1 (SO_SNDBUF=4096) pause > maxWriteWallTime without
         //        false abort;
         //      - R2-SC-2: Sync early HTTP/2 answer leaves 0 leaked timers;
         //      - R2-SC-3: Backlogged early Writer::close() & parked frame()
         //        release Bodies bytes immediately & Reader::close() wakes Fiber;
         //      - R2-SC-4 / R2-SC-6: HTTP/1.1 Body::close() no-replay + Closed
         //        + Body::$active resets to false on Request::clean();
         //      - R2-SC-5: Outer X-Request-Id does not clobber inline open();
         //      - R2T-M1: Body has no __get(), streamed uses Raw\Stream,
         //        scrub()/reset() restore plain Body::class.
         // ==================================================================
         // 14a: R2-SC-1 (HTTP/2 INITIAL_WINDOW_SIZE=8192 + HTTP/1.1 SO_SNDBUF=4096)
         TCP_Server_CLI::$maxWriteWallTime = 1;
         Decoder_HTTP2::$Streamed = null;
         SAPI::$Middlewares = new Middlewares;
         $r2H2Burst1 = null;
         $r2H2Burst2 = null;
         $r2H2Done = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r2H2Burst1, &$r2H2Burst2, &$r2H2Done): Response {
            return $Res->defer(static function (Response $S) use (&$r2H2Burst1, &$r2H2Burst2, &$r2H2Done): void {
               $W = $S->open(code: 200, watermark: 4096);
               $r2H2Burst1 = $W->write(str_repeat('A', 12_288));
               $S->sleep(1.15);
               $r2H2Burst2 = $W->write(str_repeat('B', 12_288));
               $W->close();
               $r2H2Done = true;
            });
         };
         [$C14h2, $S14h2, $P14h2] = $newH2('10.50.14.1', initialWindow: 8192);
         fwrite($P14h2, $headersFrame(1, 'GET', '/bursty-h2', [], true));
         $C14h2->reading($S14h2);
         $pumpReactor($Select, 4);
         $wire14h2 = $drain($P14h2);
         fwrite(
            $P14h2,
            Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 12_288))
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 12_288))
         );
         $C14h2->reading($S14h2);
         $pumpReactor($Select, 4);
         $wire14h2 .= $drain($P14h2);
         $wu2Sent14 = false;
         $t14 = microtime(true);
         while ($r2H2Done === false && microtime(true) - $t14 < 2.0) {
            $Select->defer((int) hrtime(true) + 15_000_000, static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;
            $Select->loop();
            $Select->loop = true;
            $chunk14 = $drain($P14h2);
            if ($chunk14 !== '') {
               $wire14h2 .= $chunk14;
               if ($wu2Sent14 === false) {
                  $wu2Sent14 = true;
                  @fwrite(
                     $P14h2,
                     Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 12_288))
                     . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 12_288))
                  );
                  $C14h2->reading($S14h2);
               }
            }
         }
         $wire14h2 .= $drain($P14h2);
         [$f14h2] = $parseFrames($wire14h2);
         $r2H2Data = 0;
         $r2H2End = false;
         $r2H2Rst = false;
         foreach ($f14h2 as $fr) {
            if ($fr['type'] === HTTP2::FRAME_RST_STREAM) {
               $r2H2Rst = true;
            }
            if ($fr['type'] === HTTP2::FRAME_DATA && $fr['stream'] === 1) {
               $r2H2Data += strlen($fr['payload']);
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $r2H2End = true;
               }
            }
         }
         $C14h2->close();
         $r2H2BurstyOk = $r2H2Burst1 === true && $r2H2Burst2 === true && $r2H2Rst === false && $r2H2End && $r2H2Data === 24_576;

         $r2H1Burst1 = null;
         $r2H1Burst2 = null;
         $r2H1Done = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r2H1Burst1, &$r2H1Burst2, &$r2H1Done): Response {
            return $Res->defer(static function (Response $S) use (&$r2H1Burst1, &$r2H1Burst2, &$r2H1Done): void {
               $W = $S->open(code: 200, watermark: 4096);
               $r2H1Burst1 = $W->write(str_repeat('A', 45_056));
               $S->sleep(1.15);
               $r2H1Burst2 = $W->write(str_repeat('B', 12_288));
               $W->close();
               $r2H1Done = true;
            });
         };
         [$C14h1, $S14h1, $P14h1] = $open('10.50.14.2');
         if (function_exists('socket_import_stream')) {
            $s0 = socket_import_stream($S14h1);
            $s1 = socket_import_stream($P14h1);
            if ($s0 !== false && $s1 !== false) {
               @socket_set_option($s0, SOL_SOCKET, SO_SNDBUF, 4096);
               @socket_set_option($s1, SOL_SOCKET, SO_RCVBUF, 4096);
            }
         }
         fwrite($P14h1, "GET /bursty-h1 HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $C14h1->reading($S14h1);
         $wire14h1 = '';
         $t14h1 = microtime(true);
         while ($r2H1Done === false && microtime(true) - $t14h1 < 2.2) {
            $Select->defer((int) hrtime(true) + 15_000_000, static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;
            $Select->loop();
            $Select->loop = true;
            $wire14h1 .= $drain($P14h1);
         }
         $pumpReactor($Select, 4);
         $wire14h1 .= $drain($P14h1);
         $C14h1->close();
         $r2H1BurstyOk = $r2H1Burst1 === true && $r2H1Burst2 === true && str_contains($wire14h1, "\r\n0\r\n\r\n");
         TCP_Server_CLI::$maxWriteWallTime = 5;

         // 14b: R2-SC-2 (sync early HTTP/2 answer leaves 0 leaked reactor timers)
         Decoder_HTTP2::$Streamed = new Matcher(['POST /r2-early', 'POST /r2-park-w', 'POST /r2-park-s', 'POST /r2-stream-cls']);
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 401, body: 'no');
         $H2TimerProp = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
         $H2TimerClProp = new ReflectionProperty(Decoder_HTTP2::class, 'Timer');
         [$C14t, $S14t, $P14t, $H214t] = $newH2('10.50.14.3');
         fwrite($P14t, $headersFrame(1, 'POST', '/r2-early', [], false));
         $C14t->reading($S14t);
         $drain($P14t);
         $r2NoTimerLeak = $H2TimerProp->getValue($H214t) === 0 && $H2TimerClProp->getValue($H214t) === null;
         $C14t->close();

         // 14c: R2-SC-3 (backlogged early Writer::close() & parked frame() release Bodies + Reader::close() wakes Fiber)
         $r2RetBeforeW = -1;
         $r2RetAfterW = -1;
         $r2RetAfterWBeforeClose = -1;
         $r2ReadAfterW = null;
         $r2ReadBeforeClose = null;
         $r2FiberDone = false;
         $r2FiberDoneBeforeClose = false;
         [$C14p1, $S14p1, $P14p1, $H214p1] = $newH2('10.50.14.4', initialWindow: 0);
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H214p1, &$r2RetAfterW, &$r2ReadAfterW, &$r2FiberDone): Response {
            return $Res->defer(static function (Response $S, Request $Snap) use ($H214p1, &$r2RetAfterW, &$r2ReadAfterW, &$r2FiberDone): void {
               $S->wait();
               $W = $S->open(code: 401);
               $W->write(str_repeat('E', 4096));
               $W->close();
               $r2RetAfterW = $H214p1->Bodies->retained;
               try {
                  $Snap->Body->read();
                  $r2ReadAfterW = 'no-throw';
               }
               catch (Failure $F) {
                  $r2ReadAfterW = $F->Cause->value;
               }
               $r2FiberDone = true;
            });
         };
         fwrite($P14p1, $headersFrame(1, 'POST', '/r2-park-w', [], false));
         $C14p1->reading($S14p1);
         $writeAll($P14p1, $C14p1, $S14p1, $dataFrame(1, str_repeat('D', 16_384), false));
         $r2RetBeforeW = $H214p1->Bodies->retained;
         $pumpReactor($Select, 6);
         $r2RetAfterWBeforeClose = $H214p1->Bodies->retained;
         $r2ReadBeforeClose = $r2ReadAfterW;
         $r2FiberDoneBeforeClose = $r2FiberDone;
         $drain($P14p1);
         $C14p1->close();

         $r2RetBeforeSyncPark = -1;
         [$C14p2, $S14p2, $P14p2, $H214p2] = $newH2('10.50.14.5', initialWindow: 0);
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res->defer(static function (Response $S): void {
            $S->wait();
            $S(code: 401, body: str_repeat('E', 4096));
         });
         fwrite($P14p2, $headersFrame(1, 'POST', '/r2-park-s', [], false));
         $C14p2->reading($S14p2);
         $writeAll($P14p2, $C14p2, $S14p2, $dataFrame(1, str_repeat('D', 16_384), false));
         $r2RetBeforeSyncPark = $H214p2->Bodies->retained;
         $pumpReactor($Select, 6);
         $drain($P14p2);
         $r2RetAfterSyncPark = $H214p2->Bodies->retained;
         $C14p2->close();

         // Reader::close() wakes a parked Reader::read() Fiber immediately
         $r2WakeCause = null;
         $ParkedReader = new Reader(1024);
         [$C14wk, $S14wk, $P14wk] = $open('10.50.14.6');
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($ParkedReader, &$r2WakeCause): Response {
            return $Res->defer(static function (Response $S) use ($ParkedReader, &$r2WakeCause): void {
               try {
                  $ParkedReader->read();
                  $r2WakeCause = 'no-throw';
               }
               catch (Failure $F) {
                  $r2WakeCause = $F->Cause->value;
               }
               $S(code: 200, body: 'woken');
            });
         };
         fwrite($P14wk, "GET /wake-reader HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $C14wk->reading($S14wk);
         $pumpReactor($Select, 2);
         $ParkedReader->close();
         $pumpReactor($Select, 4);
         $drain($P14wk);
         $C14wk->close();

         // 14d: R2-SC-4 & R2-SC-6 (HTTP/1.1 Body::close() no replay + Closed + Body::$active reset)
         $r2H1Replay = [];
         $r2H1PreCloseCause = null;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r2H1Replay, &$r2H1PreCloseCause): Response {
            if ($Req->URI === '/r2-replay') {
               return $Res->defer(static function (Response $S, Request $Snap) use (&$r2H1Replay): void {
                  $r2H1Replay['r1'] = $Snap->Body->read();
                  $r2H1Replay['r2'] = $Snap->Body->read();
                  $Snap->Body->close();
                  $r2H1Replay['r3'] = $Snap->Body->read();
                  $S(code: 200, body: 'ok');
               });
            }
            return $Res->defer(static function (Response $S, Request $Snap) use (&$r2H1PreCloseCause): void {
               $Snap->Body->close();
               try {
                  $Snap->Body->read();
                  $r2H1PreCloseCause = 'no-throw';
               }
               catch (Failure $F) {
                  $r2H1PreCloseCause = $F->Cause->value;
               }
               $S(code: 200, body: 'ok');
            });
         };
         [$C14b1, $S14b1, $P14b1] = $open('10.50.14.7');
         fwrite($P14b1, "POST /r2-replay HTTP/1.1\r\nHost: phase5.test\r\nContent-Length: 5\r\n\r\nhello");
         $C14b1->reading($S14b1);
         $pumpReactor($Select, 4);
         $drain($P14b1);
         fwrite($P14b1, "POST /r2-preclose HTTP/1.1\r\nHost: phase5.test\r\nContent-Length: 5\r\n\r\nhello");
         $C14b1->reading($S14b1);
         $pumpReactor($Select, 4);
         $drain($P14b1);
         $C14b1->close();
         gc_collect_cycles();
         $BodyActiveProp = new ReflectionProperty(Body::class, 'active');
         $r2ActiveCleared = $BodyActiveProp->getValue(null) === false;

         // 14e: R2-SC-5 (outer middleware X-Request-Id does not clobber inline Response::open())
         $r2AlIds = [];
         $R2Al = new AccessLog(Formatter: static function (array $entry) use (&$r2AlIds): string {
            $r2AlIds[] = $entry['id'];
            return '';
         });
         $R2OuterId = new class implements Middleware {
            public function process (object $Request, object $Response, Closure $Next): object
            {
               /** @var Response $Response */
               $Response->Header->set('X-Request-Id', 'from-mw');
               return $Next($Request, $Response);
            }
         };
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Middlewares->pipe($R2Al, $R2OuterId);
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res->defer(static function (Response $S): void {
            $W = $S->open(code: 201, headers: ['X-Request-Id' => 'from-open-inline']);
            $W->write('hi');
            $W->close();
         });
         [$C14al, $S14al, $P14al] = $newH2('10.50.14.8');
         fwrite($P14al, $headersFrame(1, 'GET', '/r2-al', [], true));
         $C14al->reading($S14al);
         $pumpReactor($Select, 6);
         $drain($P14al);
         $C14al->close();
         SAPI::$Middlewares = new Middlewares;

         // 14f: R2T-M1 (base Body has no __get(), streamed uses Raw\Stream, scrub()/reset() restore Body::class)
         $baseBodyNoMagicGet = (new ReflectionClass(Body::class))->hasMethod('__get') === false;
         $r2StreamBodyClass = '';
         $r2RawTrappedPre = false;
         $r2RawTrappedPost = false;
         $r2RestoredAfterScrub = '';
         $r2RestoredAfterReset = '';
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r2StreamBodyClass, &$r2RawTrappedPre, &$r2RawTrappedPost): Response {
            $r2StreamBodyClass = $Req->Body::class;
            try {
               $_ = $Req->Body->raw;
            }
            catch (LogicException) {
               $r2RawTrappedPre = true;
            }
            $Req->Body->close();
            try {
               $_ = $Req->Body->raw;
            }
            catch (LogicException) {
               $r2RawTrappedPost = true;
            }
            return $Res(code: 200, body: 'ok');
         };
         [$C14m1, $S14m1, $P14m1] = $newH2('10.50.14.9');
         fwrite($P14m1, $headersFrame(1, 'POST', '/r2-stream-cls', [], false));
         $C14m1->reading($S14m1);
         $drain($P14m1);
         $C14m1->close();
         $TestReq14 = new Request;
         $TestStreamBody14 = new RawStream;
         $TestStreamBody14->attach(new Reader(1024));
         (Closure::bind(static function (Request $R, RawStream $B): void {
            $R->Body = $B;
         }, null, Request::class))($TestReq14, $TestStreamBody14);
         $TestReq14->scrub();
         $r2RestoredAfterScrub = $TestReq14->Body::class;
         $TestStreamBody14b = new RawStream;
         $TestStreamBody14b->attach(new Reader(1024));
         (Closure::bind(static function (Request $R, RawStream $B): void {
            $R->Body = $B;
         }, null, Request::class))($TestReq14, $TestStreamBody14b);
         $TestReq14->Body->detach();
         $TestReq14->reset();
         $r2RestoredAfterReset = $TestReq14->Body::class;

         yield new Assertion(
            description: '14: Round 2 regression pins (R2-SC-1 bursty idle pauses, R2-SC-2 zero early timer leak, R2-SC-3 backlogged Reader release & wake, R2-SC-4/6 H1 Body::close() & $active, R2-SC-5 AccessLog inline ID, R2T-M1 Raw\Stream without Body::__get)'
         )
            ->expect([
               'r2H2BurstyOk' => $r2H2BurstyOk,
               'r2H1BurstyOk' => $r2H1BurstyOk,
               'r2NoTimerLeak' => $r2NoTimerLeak,
               'r2RetBeforeW' => $r2RetBeforeW,
               'r2RetAfterW' => $r2RetAfterW,
               'r2RetAfterWBeforeClose' => $r2RetAfterWBeforeClose,
               'r2ReadBeforeClose' => $r2ReadBeforeClose,
               'r2FiberDoneBeforeClose' => $r2FiberDoneBeforeClose,
               'r2RetBeforeSyncPark' => $r2RetBeforeSyncPark,
               'r2RetAfterSyncPark' => $r2RetAfterSyncPark,
               'r2WakeCause' => $r2WakeCause,
               'r2H1Replay' => $r2H1Replay,
               'r2H1PreCloseCause' => $r2H1PreCloseCause,
               'r2ActiveCleared' => $r2ActiveCleared,
               'r2AlIds' => $r2AlIds,
               'baseBodyNoMagicGet' => $baseBodyNoMagicGet,
               'r2StreamBodyClass' => $r2StreamBodyClass,
               'r2RawTrappedPre' => $r2RawTrappedPre,
               'r2RawTrappedPost' => $r2RawTrappedPost,
               'r2RestoredAfterScrub' => $r2RestoredAfterScrub,
               'r2RestoredAfterReset' => $r2RestoredAfterReset,
            ])
            ->to->be([
               'r2H2BurstyOk' => true,
               'r2H1BurstyOk' => true,
               'r2NoTimerLeak' => true,
               'r2RetBeforeW' => 16_384,
               'r2RetAfterW' => 0,
               'r2RetAfterWBeforeClose' => 0,
               'r2ReadBeforeClose' => Causes::Closed->value,
               'r2FiberDoneBeforeClose' => true,
               'r2RetBeforeSyncPark' => 16_384,
               'r2RetAfterSyncPark' => 0,
               'r2WakeCause' => Causes::Closed->value,
               'r2H1Replay' => ['r1' => 'hello', 'r2' => null, 'r3' => null],
               'r2H1PreCloseCause' => Causes::Closed->value,
               'r2ActiveCleared' => true,
               'r2AlIds' => ['from-open-inline'],
               'baseBodyNoMagicGet' => true,
               'r2StreamBodyClass' => RawStream::class,
               'r2RawTrappedPre' => true,
               'r2RawTrappedPost' => true,
               'r2RestoredAfterScrub' => Body::class,
               'r2RestoredAfterReset' => Body::class,
            ])
            ->assert();

         // ===================================================================
         // 15. Round 3 regression pins (`R3-1`..`R3-5`)
         // ===================================================================
         // 15a: R3-1 — Burst 1 with small window (4096) + empty-backlog idle pause > maxWriteWallTime + small final tail + close()
         TCP_Server_CLI::$maxWriteWallTime = 1;
         Decoder_HTTP2::$Streamed = null;
         $r3B1Ret = null;
         $r3B2Ret = null;
         $r3ClosedDone = false;
         [$C15a, $S15a, $P15a] = $newH2('10.50.15.1', initialWindow: 4096);
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r3B1Ret, &$r3B2Ret, &$r3ClosedDone): Response {
            return $Res->defer(static function (Response $S) use (&$r3B1Ret, &$r3B2Ret, &$r3ClosedDone): void {
               $W = $S->open(code: 200, watermark: 4096);
               $r3B1Ret = $W->write(str_repeat('A', 8192));
               $S->sleep(2.1);
               $r3B2Ret = $W->write('FINAL_TAIL_PAYLOAD');
               $W->close();
               $r3ClosedDone = true;
            });
         };
         fwrite($P15a, $headersFrame(1, 'GET', '/r3-stale-drained', [], true));
         $C15a->reading($S15a);
         $tick15 = static function (float $sec) use ($Select): void {
            $tid = $Select->defer((int) hrtime(true) + (int) ($sec * 1_000_000_000), static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;
            $Select->loop();
            $Select->cancel($tid);
            $Select->loop = true;
         };
         $tick15(0.03);
         $wire15a = $drain($P15a);
         fwrite($P15a, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 4096)));
         $C15a->reading($S15a);
         $tick15(0.02);
         $wire15a .= $drain($P15a);
         $t15a = microtime(true);
         while ($r3ClosedDone === false && microtime(true) - $t15a < 3.0) {
            $tick15(0.02);
            $wire15a .= $drain($P15a);
         }
         $tick15(0.05);
         $wire15a .= $drain($P15a);
         fwrite($P15a, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 4096)));
         $C15a->reading($S15a);
         $tick15(0.03);
         $wire15a .= $drain($P15a);
         $C15a->close();
         TCP_Server_CLI::$maxWriteWallTime = 5;

         $r3RstCodes = [];
         $r3Data = '';
         $r3SawEnd = false;
         [$frames15a] = $parseFrames($wire15a);
         foreach ($frames15a as $fr15) {
            if ($fr15['type'] === HTTP2::FRAME_RST_STREAM && $fr15['stream'] === 1) {
               $r3RstCodes[] = unpack('N', $fr15['payload'])[1] ?? -1;
            }
            if ($fr15['type'] === HTTP2::FRAME_DATA && $fr15['stream'] === 1) {
               $r3Data .= $fr15['payload'];
               if (($fr15['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $r3SawEnd = true;
               }
            }
         }
         $r3TailOk = $r3B1Ret === true
            && $r3B2Ret === true
            && $r3RstCodes === []
            && str_contains($r3Data, 'FINAL_TAIL_PAYLOAD')
            && $r3SawEnd
            && strlen($r3Data) === 8210;

         // 15b: R3-2 — assume() (attached & detached) and scrub() (detached) restore Body::class, and Body::$specialized returns to 0
         $setBody15 = Closure::bind(static function (Request $R, Body $B): void {
            $R->Body = $B;
         }, null, Request::class);
         $BodySpecProp = new ReflectionProperty(Body::class, 'specialized');
         [$C15b, $S15b, $P15b] = $open('10.50.15.2');
         $Tpl15 = new Request;
         $Req15a = new Request;
         $SB15a = new RawStream;
         $SB15a->attach(new Reader(1024));
         $setBody15($Req15a, $SB15a);
         unset($SB15a);
         $Req15a->assume($Tpl15, $C15b);
         $r3AssumeAttachedClass = $Req15a->Body::class;

         $SB15b = new RawStream;
         $SB15b->attach(new Reader(1024));
         $SB15b->detach();
         $setBody15($Req15a, $SB15b);
         unset($SB15b);
         $Req15a->assume($Tpl15, $C15b);
         $r3AssumeDetachedClass = $Req15a->Body::class;

         $SB15c = new RawStream;
         $SB15c->attach(new Reader(1024));
         $SB15c->detach();
         $setBody15($Req15a, $SB15c);
         unset($SB15c);
         $Req15a->scrub();
         $r3ScrubDetachedClass = $Req15a->Body::class;
         $C15b->close();
         unset($TestReq14, $TestStreamBody14, $TestStreamBody14b, $Req15a, $Tpl15);
         gc_collect_cycles();
         $r3SpecializedZero = $BodySpecProp->getValue(null) === 0;

         // 15c: R3-3 — DATA(END_STREAM=1) -> close() -> read() throws Closed; empty END_STREAM=1 -> close() -> read() throws Closed; read() -> null -> close() -> read() returns null
         Decoder_HTTP2::$Streamed = new Matcher(['POST /r3-ended-buf', 'POST /r3-empty', 'POST /r3-eof-idemp']);
         $r3EndedBufRead = null;
         $r3EmptyCloseRead = null;
         $r3EofIdemp = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r3EndedBufRead, &$r3EmptyCloseRead, &$r3EofIdemp): Response {
            return $Res->defer(static function (Response $S, Request $Snap) use (&$r3EndedBufRead, &$r3EmptyCloseRead, &$r3EofIdemp): void {
               if ($Snap->URI === '/r3-ended-buf') {
                  $S->sleep(0.02);
                  $Snap->Body->close();
                  try {
                     $v = $Snap->Body->read();
                     $r3EndedBufRead = $v === null ? 'null' : "data:{$v}";
                  }
                  catch (Failure $F) {
                     $r3EndedBufRead = $F->Cause->value;
                  }
               }
               else if ($Snap->URI === '/r3-empty') {
                  $Snap->Body->close();
                  try {
                     $v = $Snap->Body->read();
                     $r3EmptyCloseRead = $v === null ? 'null' : "data:{$v}";
                  }
                  catch (Failure $F) {
                     $r3EmptyCloseRead = $F->Cause->value;
                  }
               }
               else {
                  $r3EofIdemp['r1'] = $Snap->Body->read();
                  $r3EofIdemp['r2'] = $Snap->Body->read();
                  $Snap->Body->close();
                  $r3EofIdemp['r3'] = $Snap->Body->read();
               }
               $S(code: 200, body: 'ok');
            });
         };
         [$C15c, $S15c, $P15c] = $newH2('10.50.15.3');
         fwrite(
            $P15c,
            $headersFrame(1, 'POST', '/r3-ended-buf', [['content-length', '11']], false)
            . $dataFrame(1, 'secret-1234', true)
            . $headersFrame(3, 'POST', '/r3-empty', [], true)
            . $headersFrame(5, 'POST', '/r3-eof-idemp', [['content-length', '5']], false)
            . $dataFrame(5, 'hello', true)
         );
         $C15c->reading($S15c);
         $tick15(0.05);
         $drain($P15c);
         $C15c->close();
         Decoder_HTTP2::$Streamed = null;

         // 15d: R3-4 — Response::reset() clears committed/opening/Writer on a live opened clone
         $r3ResResetOk = false;
         $r3CloneOpened = null;
         [$C15d, $S15d, $P15d] = $open('10.50.15.4');
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$r3CloneOpened): Response {
            return $Res->defer(static function (Response $S) use (&$r3CloneOpened): void {
               $W = $S->open(code: 200);
               $r3CloneOpened = $S;
               $S->sleep(5.0);
               $W->close();
            });
         };
         fwrite($P15d, "GET /r3-res-reset HTTP/1.1\r\nHost: phase5.test\r\n\r\n");
         $C15d->reading($S15d);
         $drain($P15d);
         if ($r3CloneOpened instanceof Response) {
            $wasCommitted = $r3CloneOpened->committed && $r3CloneOpened->Writer !== null;
            $r3CloneOpened->reset($C15d, new Request);
            $r3CloneOpened->send('ok');
            $r3ResResetOk = $wasCommitted
               && $r3CloneOpened->committed === false
               && $r3CloneOpened->opening === false
               && $r3CloneOpened->Writer === null;
         }
         $C15d->close();
         $pumpReactor($Select, 2);

         // 15e: R3-5 — Request::adopt() clears Body::$Consumed after Body::close()
         [$C15e, $S15e, $P15e] = $open('10.50.15.5');
         $Req15e = new Request;
         $Req15e->Body->close();
         $Req15e->adopt($C15e, 'POST', '/r3-adopt', [], 'fresh', 1);
         $ConsumedProp15 = new ReflectionProperty(Body::class, 'Consumed');
         $consumedMap15 = $ConsumedProp15->getValue(null);
         $r3AdoptClearedConsumed = $consumedMap15 === null || isSet($consumedMap15[$Req15e->Body]) === false;
         $C15e->close();

         yield new Assertion(
            description: '15: Round 3 regression pins (R3-1 stale drained across idle pause, R3-2 Raw\Stream refcount & assume/scrub restore, R3-3 Reader::close() over unread END_STREAM, R3-4 Response::reset() cold guard, R3-5 Request::adopt() Body::$Consumed detach)'
         )
            ->expect([
               'r3TailOk' => $r3TailOk,
               'r3AssumeAttachedClass' => $r3AssumeAttachedClass,
               'r3AssumeDetachedClass' => $r3AssumeDetachedClass,
               'r3ScrubDetachedClass' => $r3ScrubDetachedClass,
               'r3SpecializedZero' => $r3SpecializedZero,
               'r3EndedBufRead' => $r3EndedBufRead,
               'r3EmptyCloseRead' => $r3EmptyCloseRead,
               'r3EofIdemp' => $r3EofIdemp,
               'r3ResResetOk' => $r3ResResetOk,
               'r3AdoptClearedConsumed' => $r3AdoptClearedConsumed,
            ])
            ->to->be([
               'r3TailOk' => true,
               'r3AssumeAttachedClass' => Body::class,
               'r3AssumeDetachedClass' => Body::class,
               'r3ScrubDetachedClass' => Body::class,
               'r3SpecializedZero' => true,
               'r3EndedBufRead' => Causes::Closed->value,
               'r3EmptyCloseRead' => Causes::Closed->value,
               'r3EofIdemp' => ['r1' => 'hello', 'r2' => null, 'r3' => null],
               'r3ResResetOk' => true,
               'r3AdoptClearedConsumed' => true,
            ])
            ->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
         if ($Select !== null) {
            $Select->loop = false;
            $Select->destroy();
         }
         Timer::del();
         Cache::flush();
         Buffers::reset();
         $ResponsePoolProp->setValue(null, $OldResponsePool);
         $DecoderPoolProp->setValue(null, $OldDecoderPool);
         Decoder_HTTP2::$Streamed = $OldStreamed;
         Decoder_HTTP2::$maxStreamIdleTime = $oldStreamIdle;
         Decoder_HTTP2::$maxStreamWallTime = $oldStreamWall;
         Decoder_HTTP2::$streams = $oldMaxStreams;
         Decoder_HTTP2::$maxConnectionBodySize = $oldMaxConnBody;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         Decoder_HTTP2::$resets = $oldResets;
         Request::$maxStreamBodySize = $oldStreamBodySize;
         Request::$allowedHosts = $oldAllowedHosts;
         Response::$deferredEviction = $oldDeferredEviction;
         Response::$deferredTimeout = $oldDeferredTimeout;
         TCP_Server_CLI::$Application = $oldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxWorkerPending;
         TCP_Server_CLI::$maxWriteWallTime = $oldMaxWriteWallTime;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         SAPI::$production = $oldProduction;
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
      }
   })
);
