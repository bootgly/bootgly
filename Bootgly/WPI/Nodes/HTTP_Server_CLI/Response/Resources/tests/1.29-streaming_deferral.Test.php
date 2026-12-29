<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\StreamingDeferral;


use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const NAN;
use const PHP_INT_MAX;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function class_exists;
use function count;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function hrtime;
use function in_array;
use function ini_get;
use function ini_set;
use function intdiv;
use function is_resource;
use function max;
use function memory_get_usage;
use function min;
use function ord;
use function pack;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_set_blocking;
use function stream_socket_pair;
use function stripos;
use function strlen;
use function substr;
use function substr_count;
use function unpack;
use Closure;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use WeakReference;

use const Bootgly\WPI;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP\Server\Response\Authentication\Basic;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs as ServerConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Committing as SessionCommitting;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler as SessionHandler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Configs as ResponseConfigs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Eviction;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Sealing;
use Io\Poll\Context;


/**
 * Phase 6 (`v1.6.0`) — Streaming deferral:
 * - (1) `$Response->SSE->stream()`: live deferred Fiber, guards, HTTP/1.0 505, HEAD, Cache-Control merge, retry, auto-close, explicit close, post-head throw abort (uncaught & caught), heartbeat without masking idleTimeout;
 * - (2) `$Response->Stream`: `open()`, `write()`, `emit()` (NDJSON + pre-head JsonException + single-line enforcement), `close($trailers)`, `abort()`, auto-close, `Releasable` clean;
 * - (3) Single-head guarantee on HTTP/1.1 & HTTP/2 across every mutator, nested `defer()`, `Recovering` boundaries (post-head bypass + boundary-opened streams), and `encode()`/`Encoder_HTTP2::frame()` backstops;
 * - (4) Dedicated stream limits: `deferredTimeout: 1` split (live stream survives, plain deferral times out 503), producer `idleTimeout` expiry vs active progress, `Response::$maxStreams` / `Response\Configs(maxStreams:)` cap, and `H-HSC-8` 2,000 idle streams + plain deferral + 1 MiB upload + POST body still charged;
 * - (5) `RSRC-21`: `SSE::open()` `Tick` and `Close` hooks observe own `WPI->Request` and restore ambient `WPI->Request` on HTTP/1.1 & HTTP/2;
 * - (6) `H-HSC-34` (chunked half): under `Connections::$pressured`, `$Response->Stream` emits `Connection: close`, closes after final chunk, and suppresses pipelined requests behind a closing stream.
 */
return new Test(
   description: 'Phase 6: Streaming deferral (SSE->stream, Response->Stream/NDJSON, single-head, deferredTimeout/idleTimeout/maxStreams/H-HSC-8, RSRC-21, H-HSC-34)',
   test: function () {
      $WPI = WPI;
      $OldServer = isSet($WPI->Server) ? $WPI->Server : null;
      $OldReq = isSet($WPI->Request) ? $WPI->Request : null;
      $OldRes = isSet($WPI->Response) ? $WPI->Response : null;
      $OldRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = isSet(TCP_Server_CLI::$Decoder) ? TCP_Server_CLI::$Decoder : null;
      $OldEncoder = isSet(TCP_Server_CLI::$Encoder) ? TCP_Server_CLI::$Encoder : null;
      $OldHandler = SAPI::$Handler ?? null;
      $oldTimeout = Response::$deferredTimeout;
      $oldEviction = Response::$deferredEviction;
      $oldGrace = Evictions::$grace;
      $oldMaxStreams = Response::$maxStreams;
      $oldH2Streams = Decoder_HTTP2::$streams;
      $oldMaxPending = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldMaxConnPending = TCP_Server_CLI::$maxPendingBytes;
      $oldMaxWriteWallTime = TCP_Server_CLI::$maxWriteWallTime;
      $oldMemoryLimit = (string) ini_get('memory_limit');
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;

      $SetPressured = Closure::bind(static function (bool $v): void {
         Connections::$pressured = $v;
      }, null, Connections::class);
      $InitThrottle = Closure::bind(static fn (): bool => Response::throttle(), null, Response::class);
      $GetMeminfo = Closure::bind(static fn (): bool => Response::$meminfo, null, Response::class);
      $SetMeminfo = Closure::bind(static function (bool $v): void {
         Response::$meminfo = $v;
      }, null, Response::class);
      $InitThrottle();
      $oldMeminfo = $GetMeminfo();

      $CloseSockets = static function (array $sockets): void {
         foreach ($sockets as $sock) {
            if (is_resource($sock)) {
               @fclose($sock);
            }
         }
      };

      $Drain = static function ($sock): string {
         $out = '';
         while (is_resource($sock)) {
            $chunk = @fread($sock, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $out .= $chunk;
         }

         return $out;
      };

      $ParseH2 = static function (string $raw): array {
         $frames = [];
         $off = 0;
         $len = strlen($raw);
         while ($off + 9 <= $len) {
            $flen = (ord($raw[$off]) << 16) | (ord($raw[$off + 1]) << 8) | ord($raw[$off + 2]);
            if ($off + 9 + $flen > $len) {
               break;
            }
            $frames[] = [
               'type' => ord($raw[$off + 3]),
               'flags' => ord($raw[$off + 4]),
               'stream' => unpack('N', substr($raw, $off + 5, 4))[1] & 0x7FFFFFFF,
               'payload' => substr($raw, $off + 9, $flen),
            ];
            $off += 9 + $flen;
         }

         return $frames;
      };

      $DecodeHpack = static function (string $block): array {
         $map = [];
         foreach ((new HPACK)->decode($block, PHP_INT_MAX) ?? [] as [$n, $v]) {
            $map[$n] = $v;
         }

         return $map;
      };

      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      try {
         foreach ($Loops as $LoopClass) {
            $loopName = $LoopClass === Poll::class ? 'Poll' : 'Select';
            $IterConns = [];
            $IterSocks = [];
            $IterLoops = [];
            try {
            Buffers::reset();
            TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
            TCP_Server_CLI::$maxWriteWallTime = $oldMaxWriteWallTime;
            Response::$deferredTimeout = 0;
            Response::$deferredEviction = false;
            Response::$maxStreams = 2_048;
            $SetPressured(false);
            $SetMeminfo($oldMeminfo);

            $Server = new HTTP_Server_CLI;
            $ConnHolder = new Connections($Server);
            $Loop = new $LoopClass($ConnHolder);
            $IterLoops[] = $Loop;
            TCP_Server_CLI::$Event = $Loop;

            $makeH1 = static function (string $rawReq, int $port) use ($Server, &$IterConns, &$IterSocks): array {
               [$srv, $cli] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               stream_set_blocking($srv, false);
               stream_set_blocking($cli, false);
               $Conn = new Connection($srv, '127.0.0.1', $port);
               $Conn->status = Connections::STATUS_ESTABLISHED;
               $IterConns[] = $Conn;
               $IterSocks[] = $srv;
               $IterSocks[] = $cli;
               $Req = new Request;
               $Req->decode($Conn, $rawReq, strlen($rawReq));
               $Res = new Response;
               $Res->reset($Conn, $Req);
               HTTP_Server_CLI::$Request = $Req;
               HTTP_Server_CLI::$Response = $Res;

               return [$Conn, $Req, $Res, $srv, $cli];
            };

            $makeH2 = static function (int $port, int $initialWindow = 65_535) use (&$IterConns, &$IterSocks): array {
               [$srv, $cli] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               stream_set_blocking($srv, false);
               stream_set_blocking($cli, false);
               $Conn = new Connection($srv, '127.0.0.1', $port);
               $Conn->status = Connections::STATUS_ESTABLISHED;
               $IterConns[] = $Conn;
               $IterSocks[] = $srv;
               $IterSocks[] = $cli;
               $H2 = new Decoder_HTTP2;
               $Conn->decoded = $H2;
               $settings = $initialWindow === 65_535
                  ? Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
                  : Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', 0x04, $initialWindow));
               $init = HTTP2::PREFACE . $settings;
               $H2->decode($Conn, $init, strlen($init));
               @fread($cli, 65_536); // drain server SETTINGS

               return [$Conn, $H2, $srv, $cli];
            };

            $openH2Stream = static function (
               Connection $Conn,
               Decoder_HTTP2 $H2,
               int $sid,
               string $path,
               string $method = 'GET',
               array $extra = []
            ): array {
               $headers = [
                  [':method', $method],
                  [':scheme', 'http'],
                  [':path', $path],
                  [':authority', 'localhost'],
                  ...$extra,
               ];
               $frame = Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                  $sid,
                  HPACK::encode($headers)
               );
               $H2->decode($Conn, $frame, strlen($frame));
               $Req = HTTP_Server_CLI::$Request;
               $Res = new Response;
               $Res->reset($Conn, $Req);
               HTTP_Server_CLI::$Response = $Res;

               return [$Req, $Res];
            };

            // =================================================================
            // (1) SSE->stream(): guards, HTTP/1.0 505, HEAD, Cache-Control merge,
            //     retry, send/ping, auto-close, explicit close, post-head throw
            // =================================================================
            [$c1, $r1, $res1, $s1, $p1] = $makeH1("GET /sse HTTP/1.1\r\nHost: localhost\r\nLast-Event-ID: ev-9\r\n\r\n", 55001);
            $sseGuards = [];
            try {
               $res1->SSE->stream(static function (): void {});
               $sseGuards['outside_defer'] = false;
            }
            catch (LogicException) {
               $sseGuards['outside_defer'] = true;
            }
            try {
               $res1->SSE->stream(static function (): void {}, watermark: 0);
               $sseGuards['bad_watermark'] = false;
            }
            catch (InvalidArgumentException) {
               $sseGuards['bad_watermark'] = true;
            }
            try {
               $res1->SSE->stream(static function (): void {}, idleTimeout: -1);
               $sseGuards['bad_idle'] = false;
            }
            catch (InvalidArgumentException) {
               $sseGuards['bad_idle'] = true;
            }
            $sseGuards['untouched_wire'] = $Drain($p1) === '';
            $sseGuards['last_id'] = $res1->SSE->last === 'ev-9';

            // Valid SSE->stream() with Cache-Control merge, retry, JSON data, ping, auto-close
            $res1->Header->set('Cache-Control', 'private, no-store');
            $res1->defer(static function (Response $R): void {
               $SSE = $R->SSE;
               $SSE->heartbeat = 0;
               $SSE->retry = 3000;
               $SSE->stream(static function (SSE $S): void {
                  $S->send(['msg' => 'hello'], event: 'greet', id: '1');
                  $S->ping('alive');
                  // return without calling close() -> auto-closes cleanly
               });
            });
            $wireSse1 = $Drain($p1);
            $CloseSockets([$s1, $p1]);

            // HTTP/1.0 -> 505 without running $Work
            [$c10, $r10, $res10, $s10, $p10] = $makeH1("GET /sse10 HTTP/1.0\r\nHost: localhost\r\n\r\n", 55002);
            $h10Ran = false;
            $res10->defer(static function (Response $R) use (&$h10Ran): void {
               $R->SSE->stream(static function () use (&$h10Ran): void {
                  $h10Ran = true;
               });
            });
            $wireH10 = $Drain($p10);
            $CloseSockets([$s10, $p10]);

            // HEAD -> 200 text/event-stream without body and without running $Work
            [$cHead, $rHead, $resHead, $sHead, $pHead] = $makeH1("HEAD /sse-head HTTP/1.1\r\nHost: localhost\r\n\r\n", 55003);
            $headRan = false;
            $resHead->defer(static function (Response $R) use (&$headRan): void {
               $R->SSE->stream(static function () use (&$headRan): void {
                  $headRan = true;
               });
            });
            $wireHead = $Drain($pHead);
            $CloseSockets([$sHead, $pHead]);

            // Post-head throw inside SSE->stream() (both uncaught AND caught in defer()):
            // MUST truncate H1 connection WITHOUT 0\r\n\r\n and emit strictly ONE head!
            [$cErr1, $rErr1, $resErr1, $sErr1, $pErr1] = $makeH1("GET /sse-err1 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55004);
            $resErr1->defer(static function (Response $R): void {
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S): void {
                  $S->send('before-throw');
                  throw new RuntimeException('boom-uncaught');
               });
            });
            $wireErr1 = $Drain($pErr1);
            $CloseSockets([$sErr1, $pErr1]);

            [$cErr2, $rErr2, $resErr2, $sErr2, $pErr2] = $makeH1("GET /sse-err2 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55005);
            $caughtInsideDefer = false;
            $resErr2->defer(static function (Response $R) use (&$caughtInsideDefer): void {
               $R->SSE->heartbeat = 0;
               try {
                  $R->SSE->stream(static function (SSE $S): void {
                     $S->send('before-caught');
                     throw new RuntimeException('boom-caught');
                  });
               }
               catch (RuntimeException) {
                  $caughtInsideDefer = true;
               }
            });
            $wireErr2 = $Drain($pErr2);
            $CloseSockets([$sErr2, $pErr2]);

            yield assert(
               assertion: $sseGuards === [
                     'outside_defer' => true,
                     'bad_watermark' => true,
                     'bad_idle' => true,
                     'untouched_wire' => true,
                     'last_id' => true,
                  ]
                  && str_starts_with($wireSse1, 'HTTP/1.1 200 OK')
                  && substr_count($wireSse1, 'HTTP/1.1 ') === 1
                  && stripos($wireSse1, 'Content-Type: text/event-stream') !== false
                  && stripos($wireSse1, 'Cache-Control: private, no-store, no-cache') !== false
                  && stripos($wireSse1, 'Transfer-Encoding: chunked') !== false
                  && str_contains($wireSse1, "retry: 3000\n\n")
                  && str_contains($wireSse1, "event: greet\nid: 1\ndata: {\"msg\":\"hello\"}\n\n")
                  && str_contains($wireSse1, ": alive\n\n")
                  && str_contains($wireSse1, "0\r\n\r\n")
                  && $h10Ran === false
                  && str_starts_with($wireH10, 'HTTP/1.0 505 ')
                  && $headRan === false
                  && str_starts_with($wireHead, 'HTTP/1.1 200 OK')
                  && stripos($wireHead, 'Transfer-Encoding:') === false
                  && substr_count($wireErr1, 'HTTP/1.1 ') === 1
                  && str_contains($wireErr1, 'before-throw')
                  && str_contains($wireErr1, "0\r\n\r\n") === false
                  && $cErr1->status > Connections::STATUS_ESTABLISHED
                  && $caughtInsideDefer === true
                  && substr_count($wireErr2, 'HTTP/1.1 ') === 1
                  && str_contains($wireErr2, 'before-caught')
                  && str_contains($wireErr2, "0\r\n\r\n") === false
                  && $cErr2->status > Connections::STATUS_ESTABLISHED
                  && Response::$streams === 0,
               description: "({$loopName}) SSE->stream(): guards, Cache-Control merge, retry, send/ping, auto-close, HTTP/1.0 505, HEAD, and post-head throw truncation"
            );

            // =================================================================
            // (2) $Response->Stream: open(), write(), emit() NDJSON, close($trailers),
            //     abort(), auto-close, pre-head JsonException, Releasable clean
            // =================================================================
            [$cSt, $rSt, $resSt, $sSt, $pSt] = $makeH1("GET /ndjson HTTP/1.1\r\nHost: localhost\r\n\r\n", 55006);
            $streamGuards = [];
            try {
               $resSt->Stream->open();
               $streamGuards['outside_defer'] = false;
            }
            catch (LogicException) {
               $streamGuards['outside_defer'] = true;
            }
            try {
               $resSt->Stream->write('x');
               $streamGuards['write_before_open'] = false;
            }
            catch (LogicException) {
               $streamGuards['write_before_open'] = true;
            }
            try {
               $resSt->Stream->close(['x-a' => '1']);
               $streamGuards['trailers_before_open'] = false;
            }
            catch (LogicException) {
               $streamGuards['trailers_before_open'] = true;
            }
            // No-op close before open without trailers
            $resSt->Stream->close();
            $streamGuards['untouched_headers'] = $resSt->Header->get('Content-Type') === '';

            $chunkedFlag = false;
            $writtenBytes = 0;
            $doubleOpenThrew = false;
            $writeAfterCloseFalse = false;
            $badTrailerThrew = false;
            $resSt->defer(static function (Response $R) use (
               &$chunkedFlag, &$writtenBytes, &$doubleOpenThrew, &$writeAfterCloseFalse, &$badTrailerThrew
            ): void {
               $S = $R->Stream;
               // Auto-open NDJSON via emit() + strip JSON_PRETTY_PRINT!
               $S->emit(['a' => 1, 'b' => [2, 3]], JSON_PRETTY_PRINT);
               $S->emit(['a' => 2]);
               $chunkedFlag = $R->chunked === true;
               try {
                  $S->open();
               }
               catch (LogicException) {
                  $doubleOpenThrew = true;
               }
               try {
                  $S->close(['connection' => 'close']);
               }
               catch (InvalidArgumentException) {
                  $badTrailerThrew = true;
               }
               $S->close(['x-total' => '2']);
               $writtenBytes = $S->written;
               $writeAfterCloseFalse = $S->write('late') === false;
            });
            $wireNd = $Drain($pSt);
            $CloseSockets([$sSt, $pSt]);

            // First emit() JsonException throws BEFORE committing 200 head -> clean 500!
            [$cBadJ, $rBadJ, $resBadJ, $sBadJ, $pBadJ] = $makeH1("GET /bad-json HTTP/1.1\r\nHost: localhost\r\n\r\n", 55007);
            $badJsonThrew = false;
            $committedOnBadJson = true;
            $resBadJ->defer(static function (Response $R) use (&$badJsonThrew, &$committedOnBadJson): void {
               try {
                  $R->Stream->emit("\xB1\x31"); // invalid UTF-8
               }
               catch (JsonException) {
                  $badJsonThrew = true;
                  $committedOnBadJson = $R->committed;
                  $R->code(422)->send('bad-utf8');
               }
            });
            $wireBadJ = $Drain($pBadJ);
            $CloseSockets([$sBadJ, $pBadJ]);

            // Stream auto-close when defer() returns without calling close()
            [$cAuto, $rAuto, $resAuto, $sAuto, $pAuto] = $makeH1("GET /auto HTTP/1.1\r\nHost: localhost\r\n\r\n", 55008);
            $resAuto->defer(static function (Response $R): void {
               $R->Stream->open('text/plain', code: 201, headers: ['X-Custom' => 'yes'])->write('auto-closed');
            });
            $wireAuto = $Drain($pAuto);
            $CloseSockets([$sAuto, $pAuto]);

            // Stream::abort() on HTTP/2 emits RST_STREAM(CANCEL) without END_STREAM
            [$cH2St, $h2St, $sH2St, $pH2St] = $makeH2(55009);
            [$rH2A, $resH2A] = $openH2Stream($cH2St, $h2St, 1, '/stream-abort');
            $resH2A->defer(static function (Response $R): void {
               $S = $R->Stream->open('application/octet-stream');
               $S->write('partial');
               $S->abort(Errors::Cancel);
            });
            $h2AbortFrames = $ParseH2($Drain($pH2St));
            $sawAbortRst = false;
            $sawAbortEndStream = false;
            foreach ($h2AbortFrames as $fr) {
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
                  $sawAbortRst = (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Cancel->value;
               }
               if ($fr['stream'] === 1 && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $sawAbortEndStream = true;
               }
            }
            $CloseSockets([$sH2St, $pH2St]);

            yield assert(
               assertion: $streamGuards === [
                     'outside_defer' => true,
                     'write_before_open' => true,
                     'trailers_before_open' => true,
                     'untouched_headers' => true,
                  ]
                  && $chunkedFlag === true
                  && $doubleOpenThrew === true
                  && $badTrailerThrew === true
                  && $writeAfterCloseFalse === true
                  && $writtenBytes === strlen("{\"a\":1,\"b\":[2,3]}\n{\"a\":2}\n")
                  && stripos($wireNd, 'Content-Type: application/x-ndjson') !== false
                  && str_contains($wireNd, "{\"a\":1,\"b\":[2,3]}\n")
                  && str_contains($wireNd, "0\r\nx-total: 2\r\n\r\n")
                  && $badJsonThrew === true
                  && $committedOnBadJson === false
                  && str_starts_with($wireBadJ, 'HTTP/1.1 422 ')
                  && str_starts_with($wireAuto, 'HTTP/1.1 201 Created')
                  && stripos($wireAuto, 'X-Custom: yes') !== false
                  && str_contains($wireAuto, "b\r\nauto-closed\r\n0\r\n\r\n")
                  && $sawAbortRst === true
                  && $sawAbortEndStream === false
                  && Response::$streams === 0,
               description: "({$loopName}) Response->Stream: open/write/emit NDJSON/close+trailers/abort/auto-close and pre-head JsonException"
            );

            // =================================================================
            // (3) Single-head guarantee across ALL mutators, nested defer(),
            //     Recovering boundaries, and encode()/Encoder_HTTP2 backstops
            // =================================================================
            [$cSh, $rSh, $resSh, $sSh, $pSh] = $makeH1("GET /single-head HTTP/1.1\r\nHost: localhost\r\n\r\n", 55010);
            $mutatorGuards = [];
            $backstopEmpty = false;
            $resSh->defer(static function (Response $R) use (&$mutatorGuards, &$backstopEmpty, $cSh): void {
               $S = $R->Stream->open('text/plain');
               $S->write('one-head');
               $attempts = [
                  'send' => static fn () => $R->send('second'),
                  'append' => static fn () => $R->append('second'),
                  'code' => static fn () => $R->code(500),
                  'upload' => static fn () => $R->upload('x'),
                  'end' => static fn () => $R->end(500),
                  'redirect' => static fn () => $R->redirect('/elsewhere'),
                  'authenticate' => static fn () => $R->authenticate(new Basic('realm')),
                  'defer' => static fn () => $R->defer(static function (): void {}),
                  'open' => static fn () => $R->open(),
                  'stream_open' => static fn () => $R->Stream->open(),
                  'sse_open' => static fn () => $R->SSE->open(),
                  'sse_stream' => static fn () => $R->SSE->stream(static function (): void {}),
                  'view_render' => static fn () => $R->View->render('index'),
                  'json_send' => static fn () => $R->JSON->send(['x' => 1]),
               ];
               foreach ($attempts as $name => $fn) {
                  try {
                     $fn();
                     $mutatorGuards[$name] = false;
                  }
                  catch (LogicException) {
                     $mutatorGuards[$name] = true;
                  }
               }
               // Direct encode() backstop must produce zero bytes on committed response
               $len = null;
               $backstopEmpty = $R->encode($cSh, $len) === '' && $len === 0;
               $S->close();
            });
            $wireSh = $Drain($pSh);
            $CloseSockets([$sSh, $pSh]);

            // Recovering boundary:
            //  (a) post-head throw MUST NOT invoke Recovering boundary
            //  (b) pre-head throw caught by Recovering boundary that opens a stream MUST emit strictly 1 head!
            $boundaryCalls = 0;
            $Boundary = new class ($boundaryCalls) implements Recovering {
               public int $mode = 0;
               public int $calls;
               public function __construct (int &$calls)
               {
                  $this->calls = &$calls;
               }
               public function process (object $Request, object $Response, Closure $Next): object
               {
                  return $Next($Request, $Response);
               }
               public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
               {
                  $this->calls++;
                  if ($this->mode === 1) {
                     $Response->Stream->open('text/plain', code: 200)->write('recovered-stream');
                     return $Response;
                  }
                  if ($this->mode === 2) {
                     $Response->Stream->open('text/plain', code: 200)->write('recovered-before-throw');
                     throw new RuntimeException('boundary-post-head-boom');
                  }
                  return $Response->code(500)->send('recovered-500');
               }
            };
            $TestMiddlewares = new Middlewares;
            $TestMiddlewares->prepend($Boundary);
            SAPI::$Middlewares = $TestMiddlewares;

            // (a) post-head throw bypasses boundary
            $Boundary->mode = 0;
            [$cRecA, $rRecA, $resRecA, $sRecA, $pRecA] = $makeH1("GET /rec-a HTTP/1.1\r\nHost: localhost\r\n\r\n", 55011);
            $resRecA->defer(static function (Response $R): void {
               $R->Stream->open('text/plain')->write('already-committed');
               throw new RuntimeException('post-head');
            });
            $wireRecA = $Drain($pRecA);
            $callsAfterA = $boundaryCalls;
            $CloseSockets([$sRecA, $pRecA]);

            // (b) pre-head throw -> boundary opens stream and returns -> 1 head + auto-closed!
            $Boundary->mode = 1;
            [$cRecB, $rRecB, $resRecB, $sRecB, $pRecB] = $makeH1("GET /rec-b HTTP/1.1\r\nHost: localhost\r\n\r\n", 55012);
            $resRecB->defer(static function (Response $R): void {
               throw new RuntimeException('pre-head');
            });
            $wireRecB = $Drain($pRecB);
            $CloseSockets([$sRecB, $pRecB]);

            // (c) pre-head throw -> boundary opens stream then throws -> 1 head + truncated, NO 500!
            $Boundary->mode = 2;
            [$cRecC, $rRecC, $resRecC, $sRecC, $pRecC] = $makeH1("GET /rec-c HTTP/1.1\r\nHost: localhost\r\n\r\n", 55013);
            $resRecC->defer(static function (Response $R): void {
               throw new RuntimeException('pre-head-2');
            });
            $wireRecC = $Drain($pRecC);
            $CloseSockets([$sRecC, $pRecC]);

            // Restore SAPI::$Middlewares
            SAPI::$Middlewares = $OldMiddlewares ?? new Middlewares;

            // HTTP/2 Encoder_HTTP2::frame() backstop on committed stream
            [$cH2B, $h2B, $sH2B, $pH2B] = $makeH2(55014);
            [$rH2B, $resH2B] = $openH2Stream($cH2B, $h2B, 1, '/h2-backstop');
            $h2BackstopEmpty = false;
            $resH2B->defer(static function (Response $R, Request $Snap) use (&$h2BackstopEmpty, $cH2B): void {
               $S = $R->Stream->open('text/plain');
               $S->write('h2-one');
               $len = null;
               $h2BackstopEmpty = Encoder_HTTP2::frame($R, 500, $Snap, [], $cH2B, $len) === '' && $len === 0;
               $S->close();
            });
            $h2BFrames = $ParseH2($Drain($pH2B));
            $h2BHeaderCount = 0;
            foreach ($h2BFrames as $fr) {
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
                  $h2BHeaderCount++;
               }
            }
            $CloseSockets([$sH2B, $pH2B]);

            yield assert(
               assertion: ! in_array(false, $mutatorGuards, true)
                  && $backstopEmpty === true
                  && substr_count($wireSh, 'HTTP/1.1 ') === 1
                  && str_contains($wireSh, "8\r\none-head\r\n0\r\n\r\n")
                  && $callsAfterA === 0
                  && substr_count($wireRecA, 'HTTP/1.1 ') === 1
                  && str_contains($wireRecA, "0\r\n\r\n") === false
                  && substr_count($wireRecB, 'HTTP/1.1 ') === 1
                  && str_contains($wireRecB, "10\r\nrecovered-stream\r\n0\r\n\r\n")
                  && substr_count($wireRecC, 'HTTP/1.1 ') === 1
                  && str_contains($wireRecC, 'recovered-before-throw')
                  && str_contains($wireRecC, "0\r\n\r\n") === false
                  && $h2BackstopEmpty === true
                  && $h2BHeaderCount === 1
                  && Response::$streams === 0,
               description: "({$loopName}) Single-head guarantee across all mutators, Recovering boundaries, and HTTP/1.1 + HTTP/2 encoder backstops"
            );

            // =================================================================
            // (4) Limits: deferredTimeout: 1 split, idleTimeout expiry vs active,
            //     maxStreams cap (503 before head), H-HSC-8 (2,000 idle streams
            //     + plain deferral + 1 MiB upload + buffered POST body still charged)
            // =================================================================
            $negMaxStreamsThrew = false;
            try {
               new ResponseConfigs(maxStreams: -1);
            }
            catch (InvalidArgumentException) {
               $negMaxStreamsThrew = true;
            }
            $cfgOk = (new ResponseConfigs(maxStreams: 500))->maxStreams === 500;

            // Dedicated maxStreams cap -> 503 BEFORE emitting any head bytes
            Response::$maxStreams = 2;
            [$cCapH2, $h2Cap, $sCapH2, $pCapH2] = $makeH2(55015);
            for ($sid = 1; $sid <= 5; $sid += 2) {
               [$rC, $resC] = $openH2Stream($cCapH2, $h2Cap, $sid, "/cap/{$sid}");
               $resC->defer(static function (Response $R): void {
                  $R->Stream->open('text/plain');
                  $R->sleep(60);
               });
            }
            $capFrames = $ParseH2($Drain($pCapH2));
            $capStatuses = [];
            foreach ($capFrames as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $capStatuses[$fr['stream']] = $DecodeHpack($fr['payload'])[':status'] ?? '';
               }
            }
            $streamsAtCap = Response::$streams;
            $cCapH2->close();
            $CloseSockets([$sCapH2, $pCapH2]);
            $streamsAfterCapClose = Response::$streams;

            // R1-S1 / R2-TP1: memory_limit headroom guard refuses stream even when maxStreams === 0
            Response::$maxStreams = 0;
            $memLimitRefused = false;
            $memLimitRecovered = false;
            $curMem = memory_get_usage(true);
            $tightBytes = $curMem + min(4_194_304, intdiv($curMem, 4));
            try {
               ini_set('memory_limit', (string) $tightBytes);
               [$cMemR, , $resMemR, $sMemR, $pMemR] = $makeH1("GET /mem-refuse HTTP/1.1\r\nHost: localhost\r\n\r\n", 55015);
               $resMemR->defer(static function (Response $R): void {
                  $R->Stream->open('text/plain')->write('never');
               });
               $wireMemR = $Drain($pMemR);
               $memLimitRefused = str_starts_with($wireMemR, 'HTTP/1.1 503 ')
                  && stripos($wireMemR, 'Content-Type: text/plain') === false;
               $CloseSockets([$sMemR, $pMemR]);
            }
            finally {
               ini_set('memory_limit', $oldMemoryLimit);
            }
            [$cMemOk, , $resMemOk, $sMemOk, $pMemOk] = $makeH1("GET /mem-ok HTTP/1.1\r\nHost: localhost\r\n\r\n", 55014);
            $resMemOk->defer(static function (Response $R): void {
               $R->Stream->open('text/plain')->write('admitted');
            });
            $wireMemOk = $Drain($pMemOk);
            $memLimitRecovered = str_starts_with($wireMemOk, 'HTTP/1.1 200 ') && str_contains($wireMemOk, 'admitted');
            $CloseSockets([$sMemOk, $pMemOk]);
            Response::$maxStreams = 2_048;

            // Buffered POST body stays charged in Shares::Inbound even after Stream::open()
            $postBody = str_repeat('P', 16_384);
            $rawPost = "POST /post-stream HTTP/1.1\r\nHost: localhost\r\nContent-Length: 16384\r\n\r\n{$postBody}";
            [$cPost, $rPost, $resPost, $sPost, $pPost] = $makeH1($rawPost, 55016);
            $inboundBeforeOpen = 0;
            $inboundAfterOpen = 0;
            $resPost->defer(static function (Response $R) use (&$inboundBeforeOpen, &$inboundAfterOpen): void {
               $inboundBeforeOpen = Buffers::measure(Shares::Inbound);
               $R->Stream->open('text/plain');
               $inboundAfterOpen = Buffers::measure(Shares::Inbound);
               $R->Stream->close();
            });
            $CloseSockets([$sPost, $pPost]);

            // deferredTimeout: 1 split + idleTimeout expiry vs active stream (all on one loop pass!)
            Response::$deferredTimeout = 1;
            $Loop2 = new $LoopClass($ConnHolder);
            $IterLoops[] = $Loop2;
            TCP_Server_CLI::$Event = $Loop2;

            // (a) Live stream survives past deferredTimeout = 1s (1.3s)
            [$cT1, $rT1, $resT1, $sT1, $pT1] = $makeH1("GET /t-live HTTP/1.1\r\nHost: localhost\r\n\r\n", 55017);
            $liveSurvived = false;
            $resT1->defer(static function (Response $R) use (&$liveSurvived): void {
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S) use ($R, &$liveSurvived): void {
                  $S->send('start');
                  $R->sleep(1.3);
                  $S->send('after-1s');
                  $liveSurvived = true;
               });
            });

            // (b) Plain deferral times out at deferredTimeout = 1s -> 503
            [$cT2, $rT2, $resT2, $sT2, $pT2] = $makeH1("GET /t-plain HTTP/1.1\r\nHost: localhost\r\n\r\n", 55018);
            $plainTimedOut = false;
            $resT2->defer(static function (Response $R) use (&$plainTimedOut): void {
               try {
                  $R->sleep(1.3);
                  $R->send('never');
               }
               catch (Timeout $T) {
                  $plainTimedOut = true;
                  throw $T;
               }
            });

            // (c) Stream with idleTimeout: 0.25 aborts when producer stays silent for 0.8s
            [$cT3, $rT3, $resT3, $sT3, $pT3] = $makeH1("GET /t-idle HTTP/1.1\r\nHost: localhost\r\n\r\n", 55019);
            $idleExpired = false;
            $resT3->defer(static function (Response $R) use (&$idleExpired): void {
               $R->Stream->open('text/plain', idleTimeout: 0.25)->write('first');
               try {
                  $R->sleep(1.0);
               }
               catch (Timeout $T) {
                  $idleExpired = true;
                  throw $T;
               }
            });

            // (d) Stream with idleTimeout: 0.30 stays alive past 0.50s when actively writing every 0.12s
            [$cT4, $rT4, $resT4, $sT4, $pT4] = $makeH1("GET /t-active HTTP/1.1\r\nHost: localhost\r\n\r\n", 55020);
            $activeFinished = false;
            $resT4->defer(static function (Response $R) use (&$activeFinished): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.30);
               for ($i = 0; $i < 4; $i++) {
                  $S->write("tick-{$i}|");
                  $R->sleep(0.12);
               }
               $S->close();
               $activeFinished = true;
            });

            // (e) R5-C1: Response::confine() MUST NOT clamp $hardSeconds down to Evictions::$grace (1s)
            //     below $postBudget (1.5s): post-close work finishing at 1.15s completes with Exchange=200 & keep-alive!
            Evictions::$grace = 1;
            [$cR5c1, $rR5c1, $resR5c1, $sR5c1, $pR5c1] = $makeH1("GET /r5c1 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55021);
            $ExR5c1 = Exchange::open($rR5c1);
            $r5c1Code = -1;
            $ExR5c1->observe(static function (Exchange $E, null|int $code) use (&$r5c1Code): void {
               $r5c1Code = $code;
            });
            $r5c1Done = false;
            $resR5c1->defer(static function (Response $R) use (&$r5c1Done): void {
               $S = $R->Stream->open('text/plain');
               $S->write('ok');
               $S->close();
               $R->sleep(1.15);
               $r5c1Done = true;
            }, timeout: 1.5);

            $Loop2->defer((int) hrtime(true) + 1_800_000_000, static function () use ($Loop2): void {
               $Loop2->destroy();
            });
            $Loop2->loop();

            Evictions::$grace = $oldGrace;
            $wireT1 = $Drain($pT1);
            $wireT2 = $Drain($pT2);
            $wireT3 = $Drain($pT3);
            $wireT4 = $Drain($pT4);
            $wireR5c1 = $Drain($pR5c1);
            $r5c1Ok = $r5c1Done === true
               && $r5c1Code === 200
               && $cR5c1->status === Connections::STATUS_ESTABLISHED
               && str_contains($wireR5c1, "2\r\nok\r\n0\r\n\r\n");
            $CloseSockets([$sT1, $pT1, $sT2, $pT2, $sT3, $pT3, $sT4, $pT4, $sR5c1, $pR5c1]);
            Response::$deferredTimeout = 0;
            TCP_Server_CLI::$Event = $Loop;

            // H-HSC-8: 2,000 idle streaming deferrals on one worker + plain deferral + 1 MiB upload
            $h2Conns = [];
            $h2Socks = [];
            $opened2k = 0;
            $refused2k = 0;
            for ($c = 0; $c < 20; $c++) {
               [$Conn2k, $H22k, $srv2k, $cli2k] = $makeH2(55100 + $c);
               $h2Conns[] = $Conn2k;
               $h2Socks[] = $srv2k;
               $h2Socks[] = $cli2k;
               for ($s = 0; $s < 100; $s++) {
                  [$rq, $rs] = $openH2Stream($Conn2k, $H22k, 1 + ($s * 2), "/idle/{$c}/{$s}");
                  try {
                     $rs->defer(static function (Response $R) use (&$opened2k): void {
                        $R->Stream->open('text/event-stream');
                        $opened2k++;
                        $R->sleep(60);
                     });
                  }
                  catch (Refusal) {
                     $refused2k++;
                  }
                  if (($s & 7) === 7) {
                     @fread($cli2k, 65_536);
                  }
               }
               @fread($cli2k, 65_536);
            }
            $inboundAt2k = Buffers::measure(Shares::Inbound);
            $streamsAt2k = Response::$streams;

            // Plain deferral on top of 2,000 idle streams (drain wire to verify full HTTP 200)
            [$cPl, $rPl, $resPl, $sPl, $pPl] = $makeH1("GET /plain HTTP/1.1\r\nHost: localhost\r\n\r\n", 55200);
            $plainAt2k = false;
            try {
               $resPl->defer(static function (Response $R): void {
                  $R->send('ok-at-2k');
               });
               $wirePl = $Drain($pPl);
               $plainAt2k = str_starts_with($wirePl, 'HTTP/1.1 200 ') && str_contains($wirePl, 'ok-at-2k');
            }
            catch (Refusal) {
               $plainAt2k = false;
            }
            $cPl->close();
            $CloseSockets([$sPl, $pPl]);

            // Real 1 MiB HTTP/1.1 POST upload decoded + deferred on top of 2,000 idle streams
            $upPayload = str_repeat('U', 1_048_576);
            [$cUp, , $resUp, $sUp, $pUp] = $makeH1(
               "POST /upload-1m HTTP/1.1\r\nHost: localhost\r\nContent-Length: 1048576\r\n\r\n{$upPayload}",
               55201
            );
            $uploadAt2k = false;
            try {
               $resUp->defer(static function (Response $R, Request $Snap): void {
                  $R->send((string) strlen($Snap->Body->raw));
               });
               $wireUp = $Drain($pUp);
               $uploadAt2k = str_starts_with($wireUp, 'HTTP/1.1 200 ') && str_contains($wireUp, '1048576');
            }
            catch (Refusal) {
               $uploadAt2k = false;
            }
            $cUp->close();
            $CloseSockets([$sUp, $pUp]);
            unset($upPayload);

            foreach ($h2Conns as $Conn2k) {
               $Conn2k->close();
            }
            $CloseSockets($h2Socks);
            $h2Conns = [];
            gc_collect_cycles();
            $inboundAfter2k = Buffers::measure(Shares::Inbound);
            $streamsAfter2k = Response::$streams;

            yield assert(
               assertion: $oldMaxStreams === 2_048
                  && $negMaxStreamsThrew === true
                  && $cfgOk === true
                  && $capStatuses === [1 => '200', 3 => '200', 5 => '503']
                  && $streamsAtCap === 2
                  && $streamsAfterCapClose === 0
                  && $memLimitRefused === true
                  && $memLimitRecovered === true
                  && $inboundBeforeOpen > $inboundAfterOpen
                  && $inboundAfterOpen >= Buffers::weigh(16_384)
                  && $liveSurvived === true
                  && str_contains($wireT1, 'after-1s')
                  && str_contains($wireT1, "0\r\n\r\n")
                  && $plainTimedOut === true
                  && str_starts_with($wireT2, 'HTTP/1.1 503 ')
                  && $idleExpired === true
                  && str_contains($wireT3, "0\r\n\r\n") === false
                  && $activeFinished === true
                  && str_contains($wireT4, "tick-3|\r\n0\r\n\r\n")
                  && $r5c1Ok === true
                  && $opened2k === 2_000
                  && $refused2k === 0
                  && $inboundAt2k === 0
                  && $streamsAt2k === 2_000
                  && $plainAt2k === true
                  && $uploadAt2k === true
                  && $inboundAfter2k === 0
                  && $streamsAfter2k === 0,
               description: "({$loopName}) Limits: default maxStreams=2048, memory_limit OOM guard, deferredTimeout split, idleTimeout expiry vs active, maxStreams 503, POST body retained, H-HSC-8 2,000 idle streams + real 1 MiB HTTP POST upload"
            );

            // =================================================================
            // (5) RSRC-21: SSE::open() Tick & Close observe own WPI->Request
            //     and restore ambient WPI->Request on HTTP/1.1 & HTTP/2
            // =================================================================
            $FireTick = Closure::bind(static fn (SSE $S): mixed => $S->tick(), null, SSE::class);

            // HTTP/1.1
            [$cA, $rA, $resA, $sA, $pA] = $makeH1("GET /r21/a HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer tok-a\r\nCookie: sid=a\r\n\r\n", 55301);
            $rA->pin();
            $h1Tick = null;
            $h1Close = null;
            $sseA = $resA->SSE;
            $sseA->heartbeat = 0;
            $sseA->open(
               Tick: static function (SSE $S) use (&$h1Tick): void {
                  $R = WPI->Request;
                  $h1Tick = [$R->URI, $R->headers['authorization'] ?? '', $R->Cookies->get('sid')];
                  $S->send('t');
               },
               interval: 1,
               Close: static function () use (&$h1Close): void {
                  $R = WPI->Request;
                  $h1Close = [$R->URI, $R->headers['authorization'] ?? '', $R->Cookies->get('sid')];
               }
            );
            // Interleaved client C overwrites ambient Server::$Request with its own pinned SSE request
            [$cC, $rC, $resC2, $sC, $pC] = $makeH1("GET /r21/c HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer tok-c\r\nCookie: sid=c\r\n\r\n", 55302);
            $rC->pin();
            $sseC = $resC2->SSE;
            $sseC->heartbeat = 0;
            $sseC->open(Tick: static function (): void {}, interval: 10);

            $FireTick($sseA);
            $h1RestoredAfterTick = WPI->Request->URI === '/r21/c';
            $sseA->close();
            $h1RestoredAfterClose = WPI->Request->URI === '/r21/c';
            $sseC->close();
            $CloseSockets([$sA, $pA, $sC, $pC]);

            // HTTP/2
            [$cH2R, $h2R, $sH2R, $pH2R] = $makeH2(55303);
            [$rH2a, $resH2a] = $openH2Stream($cH2R, $h2R, 1, '/h2/r21/a', 'GET', [
               ['authorization', 'Bearer h2-a'],
               ['cookie', 'sid=h2a'],
            ]);
            $rH2a->pin();
            $h2Tick = null;
            $h2Close = null;
            $sseH2a = $resH2a->SSE;
            $sseH2a->heartbeat = 0;
            $sseH2a->open(
               Tick: static function (SSE $S) use (&$h2Tick): void {
                  $R = WPI->Request;
                  $h2Tick = [$R->URI, $R->headers['authorization'] ?? '', $R->Cookies->get('sid')];
                  $S->send('t2');
               },
               interval: 1,
               Close: static function () use (&$h2Close): void {
                  $R = WPI->Request;
                  $h2Close = [$R->URI, $R->headers['authorization'] ?? '', $R->Cookies->get('sid')];
               }
            );
            [$rH2c, $resH2c] = $openH2Stream($cH2R, $h2R, 3, '/h2/r21/c', 'GET', [
               ['authorization', 'Bearer h2-c'],
               ['cookie', 'sid=h2c'],
            ]);
            $rH2c->pin();

            $FireTick($sseH2a);
            $h2RestoredAfterTick = WPI->Request->URI === '/h2/r21/c';
            $sseH2a->close();
            $h2RestoredAfterClose = WPI->Request->URI === '/h2/r21/c';
            $CloseSockets([$sH2R, $pH2R]);

            yield assert(
               assertion: $h1Tick === ['/r21/a', 'Bearer tok-a', 'a']
                  && $h1Close === ['/r21/a', 'Bearer tok-a', 'a']
                  && $h1RestoredAfterTick === true
                  && $h1RestoredAfterClose === true
                  && $h2Tick === ['/h2/r21/a', 'Bearer h2-a', 'h2a']
                  && $h2Close === ['/h2/r21/a', 'Bearer h2-a', 'h2a']
                  && $h2RestoredAfterTick === true
                  && $h2RestoredAfterClose === true,
               description: "({$loopName}) RSRC-21: SSE::open() Tick and Close hooks observe own WPI->Request and restore ambient context on HTTP/1.1 & HTTP/2"
            );

            // =================================================================
            // (6) H-HSC-34 (chunked half): pressured HTTP/1.1 Stream emits
            //     Connection: close at head and closes after terminal chunk
            // =================================================================
            $SetPressured(true);
            $SetMeminfo(true);
            [$cPr, $rPr, $resPr, $sPr, $pPr] = $makeH1("GET /pressured-stream HTTP/1.1\r\nHost: localhost\r\n\r\n", 55401);
            $resPr->defer(static function (Response $R): void {
               $S = $R->Stream->open('text/plain');
               $S->write('under-pressure');
               $S->close();
            });
            $wirePr = $Drain($pPr);
            $prClosed = $cPr->status > Connections::STATUS_ESTABLISHED
               || $cPr->lingering > 0
               || $cPr->closeAfterWrite
               || $cPr->closeAfterDrain;
            $SetPressured(false);
            $SetMeminfo($oldMeminfo);
            $CloseSockets([$sPr, $pPr]);

            // Control: unpressured HTTP/1.1 Stream stays keep-alive (no Connection: close)
            [$cUn, $rUn, $resUn, $sUn, $pUn] = $makeH1("GET /unpressured-stream HTTP/1.1\r\nHost: localhost\r\n\r\n", 55402);
            $resUn->defer(static function (Response $R): void {
               $S = $R->Stream->open('text/plain');
               $S->write('keep-alive');
               $S->close();
            });
            $wireUn = $Drain($pUn);
            $unKeptAlive = $cUn->status === Connections::STATUS_ESTABLISHED
               && $cUn->lingering === 0
               && $cUn->closeAfterWrite === false;
            $CloseSockets([$sUn, $pUn]);

            yield assert(
               assertion: stripos($wirePr, 'Transfer-Encoding: chunked') !== false
                  && stripos($wirePr, 'Connection: close') !== false
                  && str_contains($wirePr, "e\r\nunder-pressure\r\n0\r\n\r\n")
                  && $prClosed === true
                  && stripos($wireUn, 'Transfer-Encoding: chunked') !== false
                  && stripos($wireUn, 'Connection: close') === false
                  && $unKeptAlive === true,
               description: "({$loopName}) H-HSC-34: pressured HTTP/1.1 chunked Stream emits Connection: close and closes after final chunk (unpressured stays keep-alive)"
            );

            // =================================================================
            // (7) Round 1 Adversarial Regression & Coverage Pins (TP-1..TP-14,
            //     R1-S1..R1-S9, R1-C1..R1-C9)
            // =================================================================
            $Loop3 = new $LoopClass($ConnHolder);
            $IterLoops[] = $Loop3;
            TCP_Server_CLI::$Event = $Loop3;

            // (7a) TP-1 + R1-C4 + R1-S7 + R1-C6:
            //  - SSE::stream() with heartbeat=1 & idleTimeout=1.5 emits `:\n\n` AND still hits idleTimeout (timer cleaned in finally)
            //  - Writer::pulse() skips (returns false) when parked/at watermark
            //  - Explicit $SSE->close() inside $Work: single 0\r\n\r\n, send() returns false, Response::$streams drops 1->0 BEFORE defer() returns (TP-7)
            //  - SSE::stream() with heartbeat=PHP_INT_MAX runs cleanly without post-head throw (R1-C4)
            //  - SSE::stream() refused by maxStreams preserves Cache-Control header (R1-S7)
            //  - SSE::stream() throwing Timeout on H2 emits RST_STREAM(ENHANCE_YOUR_CALM) (R1-C6)
            $GetIncomplete = Closure::bind(static fn (Decoder_HTTP2 $H): int => $H->incompleteSince, null, Decoder_HTTP2::class);
            $GetDeferred = Closure::bind(
               static fn (Decoder_HTTP2 $H): int => Decoder_HTTP2::$Deferred !== null ? (Decoder_HTTP2::$Deferred[$H] ?? 0) : 0,
               null,
               Decoder_HTTP2::class
            );
            $GetDeferredTotal = Closure::bind(
               static fn (): int => Decoder_HTTP2::$deferredTotal,
               null,
               Decoder_HTTP2::class
            );
            $FireSsePulse = Closure::bind(static function (SSE $S): void {
               $S->wrote = 0;
               $S->pulse();
            }, null, SSE::class);
            $GetMemo = Closure::bind(static fn (Decoder_HTTP2 $H): mixed => $H->memo, null, Decoder_HTTP2::class);
            $GetH2ParkClean = Closure::bind(
               static fn (Decoder_HTTP2 $H): bool => $H->incompleteSince === 0 && $H->idleDeadline === 0 && $H->reclaimIdle === true,
               null,
               Decoder_HTTP2::class
            );
            $GetPendingTimers = Closure::bind(static fn (object $L): int => $L->Timers->pending, null, $LoopClass);

            [$cHb, , $resHb, $sHb, $pHb] = $makeH1("GET /sse-hb HTTP/1.1\r\nHost: localhost\r\n\r\n", 55501);
            $hbTimedOut = false;
            $resHb->defer(static function (Response $R) use (&$hbTimedOut): void {
               $R->SSE->heartbeat = 1;
               try {
                  $R->SSE->stream(static function (SSE $S) use ($R): void {
                     $S->send('hb-start');
                     $R->sleep(2.1);
                  }, idleTimeout: 1.45);
               }
               catch (Timeout $T) {
                  $hbTimedOut = true;
                  throw $T;
               }
            });

            // TP-2: Pre-head sleep(0.05) arms deferredTimeout=1 BEFORE open(), then stream survives 1.25s
            Response::$deferredTimeout = 1;
            [$cPreArm, , $resPreArm, $sPreArm, $pPreArm] = $makeH1("GET /pre-arm HTTP/1.1\r\nHost: localhost\r\n\r\n", 55502);
            $preArmSurvived = false;
            $resPreArm->defer(static function (Response $R) use (&$preArmSurvived): void {
               $R->sleep(0.05); // Arms $Deadline before open()!
               $S = $R->Stream->open('text/plain');
               $S->write('armed-before-open|');
               $R->sleep(1.25);
               $S->write('survived-1s');
               $S->close();
               $preArmSurvived = true;
            });

            // R1-C1: Recovering boundary commits stream under deferredTimeout=0.25 -> survives $Walk past 0.45s
            $RecWalk = new class implements Recovering {
               public bool $survived = false;
               public function process (object $Request, object $Response, Closure $Next): object
               {
                  return $Next($Request, $Response);
               }
               public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
               {
                  $S = $Response->Stream->open('text/plain');
                  $S->write('walk-start|');
                  $Response->sleep(0.45);
                  $S->write('walk-end');
                  $S->close();
                  $this->survived = true;

                  return $Response;
               }
            };
            $WalkMws = new Middlewares;
            $WalkMws->prepend($RecWalk);
            SAPI::$Middlewares = $WalkMws;
            [$cWalk, , $resWalk, $sWalk, $pWalk] = $makeH1("GET /rec-walk HTTP/1.1\r\nHost: localhost\r\n\r\n", 55503);
            $resWalk->defer(static function (): void {
               throw new RuntimeException('trigger-walk');
            }, timeout: 0.25);
            SAPI::$Middlewares = new Middlewares;

            // R1-S2 + R2-S1 + R2-TP2: HEAD timeout (unbounded deferredTimeout=0 via idleTimeout AND maxWriteWallTime fallback)
            // + synchronous disconnect cancellation on H2, H1 keep-alive, and H1 Connection: close (zero-FD DoS fix)!
            Response::$deferredTimeout = 0;

            // (a) Unbounded HEAD + idleTimeout: 0.15 (NO defer timeout:) exercises Response.php:2785 fallback
            [$cHeadZ, $h2HeadZ, $sHeadZ, $pHeadZ] = $makeH2(55504);
            [, $resHeadZ1] = $openH2Stream($cHeadZ, $h2HeadZ, 1, '/head-zombie-to', 'HEAD');
            $headTimedOut = false;
            $resHeadZ1->defer(static function (Response $R) use (&$headTimedOut): void {
               $R->Stream->open('text/plain', idleTimeout: 0.15);
               try {
                  $R->sleep(1.5);
               }
               catch (Timeout) {
                  $headTimedOut = true;
               }
            });

            // (b) Unbounded HEAD + idleTimeout: null falls back to TCP_Server_CLI::$maxWriteWallTime
            TCP_Server_CLI::$maxWriteWallTime = 1;
            [$cHeadFb, , $resHeadFb, $sHeadFb, $pHeadFb] = $makeH1("HEAD /head-fallback HTTP/1.1\r\nHost: localhost\r\n\r\n", 55530);
            $headFallbackTimedOut = false;
            $resHeadFb->defer(static function (Response $R) use (&$headFallbackTimedOut): void {
               $R->Stream->open('text/plain');
               try {
                  $R->sleep(1.5);
               }
               catch (Timeout) {
                  $headFallbackTimedOut = true;
               }
            });
            TCP_Server_CLI::$maxWriteWallTime = $oldMaxWriteWallTime;

            // (c) H2 HEAD disconnect with deferredTimeout = 0 — verified at +20ms safe-point (deferredTimeout=0, maxWriteWallTime=30)
            [$cHeadD, $h2HeadD, $sHeadD, $pHeadD] = $makeH2(55508);
            [, $resHeadD] = $openH2Stream($cHeadD, $h2HeadD, 1, '/head-zombie-disc', 'HEAD');
            $headDiscFinished = false;
            $headDiscFinally = false;
            $resHeadD->defer(static function (Response $R) use (&$headDiscFinished, &$headDiscFinally): void {
               $R->Stream->open('text/plain');
               try {
                  $R->sleep(1.5);
                  $headDiscFinished = true;
               }
               finally {
                  $headDiscFinally = true;
               }
            });
            $cHeadD->close();

            // (d) HTTP/1.1 keep-alive HEAD disconnect — verified at +20ms safe-point (deferredTimeout=0, maxWriteWallTime=30)
            [$cHeadKa, , $resHeadKa, $sHeadKa, $pHeadKa] = $makeH1("HEAD /head-h1-ka HTTP/1.1\r\nHost: localhost\r\n\r\n", 55531);
            $headKaFinished = false;
            $headKaFinally = false;
            $resHeadKa->defer(static function (Response $R) use (&$headKaFinished, &$headKaFinally): void {
               $R->Stream->open('text/plain');
               try {
                  $R->sleep(1.5);
                  $headKaFinished = true;
               }
               finally {
                  $headKaFinally = true;
               }
            });
            $cHeadKa->close();

            // (e) R2-S1: HTTP/1.1 HEAD + Connection: close stays attached until settlement; peer FIN cancels zombie Fiber at safe-point!
            [$cHeadCl, , $resHeadCl, $sHeadCl, $pHeadCl] = $makeH1("HEAD /head-h1-close HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 55532);
            $headClFinished = false;
            $headClFinally = false;
            $resHeadCl->defer(static function (Response $R) use (&$headClFinished, &$headClFinally): void {
               $R->Stream->open('text/plain');
               try {
                  $R->sleep(1.5);
                  $headClFinished = true;
               }
               finally {
                  $headClFinally = true;
               }
            });
            $wireHeadCl = $Drain($pHeadCl);
            $headClAttachedBeforeFin = $cHeadCl->status === Connections::STATUS_ESTABLISHED;
            $cHeadCl->close();

            // (f) R3-TP2 + R3-S1/R3-C2 + R3-S4/R3-C1: post-close H1 Connection:close, post-close H2 (empty & non-empty backlog), and post-abort H2
            [$cPostClH1, , $resPostClH1] = $makeH1("GET /post-cl-h1 HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 55560);
            $postClH1Finished = false;
            $postClH1Finally = false;
            $resPostClH1->defer(static function (Response $R) use (&$postClH1Finished, &$postClH1Finally): void {
               $S = $R->Stream->open('text/plain');
               $S->write('x');
               $S->close();
               try {
                  $R->sleep(1.5);
                  $postClH1Finished = true;
               }
               finally {
                  $postClH1Finally = true;
               }
            });
            $postClH1Attached = $cPostClH1->status === Connections::STATUS_ESTABLISHED;
            $cPostClH1->close();

            [$cPostClH2, $h2PostClH2] = $makeH2(55561);
            [, $resPostClH2] = $openH2Stream($cPostClH2, $h2PostClH2, 1, '/post-cl-h2');
            $postClH2Finished = false;
            $postClH2Finally = false;
            $resPostClH2->defer(static function (Response $R) use (&$postClH2Finished, &$postClH2Finally): void {
               $S = $R->Stream->open('text/plain');
               $S->write('x');
               $S->close();
               try {
                  $R->sleep(1.5);
                  $postClH2Finished = true;
               }
               finally {
                  $postClH2Finally = true;
               }
            });
            $postClH2Slots = $h2PostClH2->opened === 0
               && $GetDeferred($h2PostClH2) === 1
               && $GetIncomplete($h2PostClH2) === 0;
            $cPostClH2->close();

            // R3-S1 / R3-C2 / R4-TP4: H2 Writer::close() with non-empty $Stream->backlog transfers slot from $opened to $Deferred on pump() drain!
            [$cPostClBg, $h2PostClBg, , $pPostClBg] = $makeH2(55562, initialWindow: 1);
            [, $resPostClBg] = $openH2Stream($cPostClBg, $h2PostClBg, 1, '/post-cl-h2-bg');
            $postClBgFinished = false;
            $postClBgFinally = false;
            $resPostClBg->defer(static function (Response $R) use (&$postClBgFinished, &$postClBgFinally): void {
               $S = $R->Stream->open('text/plain');
               $S->write('AB'); // 1 byte stays in $Stream->backlog
               $S->close();
               try {
                  $R->sleep(1.5);
                  $postClBgFinished = true;
               }
               finally {
                  $postClBgFinally = true;
               }
            });
            $Drain($pPostClBg);
            $postClBgPreDrain = $h2PostClBg->opened === 1 && $GetDeferred($h2PostClBg) === 0;
            $wuBg = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 64));
            $h2PostClBg->decode($cPostClBg, $wuBg, strlen($wuBg));
            $Drain($pPostClBg);
            $postClBgTransferred = $postClBgPreDrain && $h2PostClBg->opened === 0 && $GetDeferred($h2PostClBg) === 1;
            $cPostClBg->close();

            // R4-TP4: Keep-alive H2 relay() -1 release observer decrements $Deferred back to 0 when Fiber finishes on open connection!
            [$cRelayKeep, $h2RelayKeep, , $pRelayKeep] = $makeH2(55567, initialWindow: 1);
            [, $resRelayKeep] = $openH2Stream($cRelayKeep, $h2RelayKeep, 1, '/relay-keep');
            $resRelayKeep->defer(static function (Response $R): void {
               $S = $R->Stream->open('text/plain');
               $S->write('AB');
               $S->close();
               $R->sleep(0.06);
            });
            $Drain($pRelayKeep);
            $relayKeepPre = $h2RelayKeep->opened === 1 && $GetDeferred($h2RelayKeep) === 0;
            $relayKeepMid = false;
            $relayKeepCleaned = false;
            $Loop3->defer((int) hrtime(true) + 10_000_000, static function () use (
               $cRelayKeep, $h2RelayKeep, $pRelayKeep, $Drain, $GetDeferred, &$relayKeepMid
            ): void {
               $wu = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 64));
               $h2RelayKeep->decode($cRelayKeep, $wu, strlen($wu));
               $Drain($pRelayKeep);
               $relayKeepMid = $h2RelayKeep->opened === 0 && $GetDeferred($h2RelayKeep) === 1;
            });
            $Loop3->defer((int) hrtime(true) + 140_000_000, static function () use (
               $h2RelayKeep, $GetDeferred, &$relayKeepCleaned
            ): void {
               $relayKeepCleaned = $h2RelayKeep->opened === 0 && $GetDeferred($h2RelayKeep) === 0;
            });

            [$cPostAbH2, $h2PostAbH2] = $makeH2(55563);
            [, $resPostAbH2] = $openH2Stream($cPostAbH2, $h2PostAbH2, 1, '/post-ab-h2');
            $postAbH2Finished = false;
            $postAbH2Finally = false;
            $resPostAbH2->defer(static function (Response $R) use (&$postAbH2Finished, &$postAbH2Finally): void {
               $S = $R->Stream->open('text/plain');
               $S->write('x');
               $S->abort();
               try {
                  $R->sleep(1.5);
                  $postAbH2Finished = true;
               }
               finally {
                  $postAbH2Finally = true;
               }
            });
            $postAbH2Slots = $h2PostAbH2->opened === 0 && $GetDeferred($h2PostAbH2) === 1;
            $cPostAbH2->close();

            $headDiscSyncOk = false;
            $headKaSyncOk = false;
            $headClSyncOk = false;
            $postDetachOk = false;
            $Loop3->defer((int) hrtime(true) + 20_000_000, static function () use (
               &$headDiscSyncOk, &$headKaSyncOk, &$headClSyncOk, &$postDetachOk,
               &$headDiscFinally, &$headDiscFinished,
               &$headKaFinally, &$headKaFinished,
               &$headClFinally, &$headClFinished,
               &$postClH1Finally, &$postClH1Finished, $postClH1Attached,
               &$postClH2Finally, &$postClH2Finished, $postClH2Slots,
               &$postClBgFinally, &$postClBgFinished, $postClBgTransferred,
               &$postAbH2Finally, &$postAbH2Finished, $postAbH2Slots,
               $headClAttachedBeforeFin, $wireHeadCl
            ): void {
               $headDiscSyncOk = $headDiscFinally === true && $headDiscFinished === false;
               $headKaSyncOk = $headKaFinally === true && $headKaFinished === false;
               $headClSyncOk = $headClFinally === true && $headClFinished === false
                  && $headClAttachedBeforeFin === true
                  && str_starts_with($wireHeadCl, 'HTTP/1.1 200 ')
                  && stripos($wireHeadCl, 'Connection: close') !== false;
               $postDetachOk = $postClH1Attached === true
                  && $postClH1Finally === true && $postClH1Finished === false
                  && $postClH2Slots === true
                  && $postClH2Finally === true && $postClH2Finished === false
                  && $postClBgTransferred === true
                  && $postClBgFinally === true && $postClBgFinished === false
                  && $postAbH2Slots === true
                  && $postAbH2Finally === true && $postAbH2Finished === false;
            });

            // (g) R3-S2 / R4-S1 / R4-TP2: Isolated-loop proof of post-stream confinement across ALL 4 paths
            //     (H1 abort, H2 abort, H1 close, H2 close) + exact Shares::Inbound POOL_SHARE accounting
            //     (pre-abort < 65_536, post-abort >= 65_536, post-hard-cancel === 0) + fail-closed Inbound exhaustion!
            //     (Executed on dedicated isolated loop right after $Loop3 finishes so Shares::Inbound starts at 0.)

            // R1-S5: Post-idleTimeout catch sleeping past budget gets re-armed Timeout!
            [$cPostTo, , $resPostTo, $sPostTo, $pPostTo] = $makeH1("GET /post-idle-rearm HTTP/1.1\r\nHost: localhost\r\n\r\n", 55505);
            $caughtFirstTo = false;
            $caughtSecondTo = false;
            $resPostTo->defer(static function (Response $R) use (&$caughtFirstTo, &$caughtSecondTo): void {
               $R->Stream->open('text/plain', idleTimeout: 0.15)->write('a');
               try {
                  $R->sleep(1.0);
               }
               catch (Timeout) {
                  $caughtFirstTo = true;
                  try {
                     $R->sleep(1.0);
                  }
                  catch (Timeout) {
                     $caughtSecondTo = true;
                  }
               }
            }, timeout: 0.15);

            // R2-TP5: Unbounded (deferredTimeout=0, no timeout:) post-explicit-close sleep hits retire() idleTimeout fallback!
            [$cPostClTo, , $resPostClTo, $sPostClTo, $pPostClTo] = $makeH1("GET /post-close-rearm HTTP/1.1\r\nHost: localhost\r\n\r\n", 55533);
            $postCloseReArmTo = false;
            $resPostClTo->defer(static function (Response $R) use (&$postCloseReArmTo): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.15);
               $S->write('done');
               $S->close();
               try {
                  $R->sleep(1.0);
               }
               catch (Timeout) {
                  $postCloseReArmTo = true;
               }
            });

            // R2-C1 [HIGH]: Error-path Sealing committing HEAD + idleTimeout: 0.05 MUST stop Deadline and NEVER poison pooled Fiber!
            $HeadSeal = new class implements Middleware, Sealing {
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  $WPI = WPI;
                  if ($WPI->Response->committed === false && $WPI->Response->opening === false) {
                     $WPI->Response->Stream->open('text/plain', idleTimeout: 0.05);
                  }
               }
            };
            $HeadSealMws = new Middlewares;
            $HeadSealMws->prepend($HeadSeal);
            SAPI::$Middlewares = $HeadSealMws;
            [$cPoison1, , $resPoison1, $sPoison1, $pPoison1] = $makeH1("HEAD /poison-1 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55534);
            $poisonTimersBefore = $GetPendingTimers($Loop3);
            $resPoison1->defer(static function (): void {
               throw new RuntimeException('head-seal-poison');
            });
            $poisonTimersAfter = $GetPendingTimers($Loop3);
            $wirePoison1 = $Drain($pPoison1);
            SAPI::$Middlewares = new Middlewares;
            [$cPoison2, , $resPoison2, $sPoison2, $pPoison2] = $makeH1("GET /poison-2 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55535);
            $poisonReq2Clean = false;
            $resPoison2->defer(static function (Response $R) use (&$poisonReq2Clean): void {
               $R->sleep(0.18);
               $R->send('req2-clean');
               $poisonReq2Clean = true;
            });

            // TP-5: HTTP/2 backpressure park longer than idleTimeout (0.15s) does NOT false-abort; WINDOW_UPDATE at 0.28s resumes & finishes!
            [$cBpTo, $h2BpTo, $sBpTo, $pBpTo] = $makeH2(55506, initialWindow: 1024);
            [, $resBpTo] = $openH2Stream($cBpTo, $h2BpTo, 1, '/bp-vs-idle');
            $bpToFinished = false;
            $pulseSkipped = null;
            $resBpTo->defer(static function (Response $R) use (&$bpToFinished, &$pulseSkipped, $Loop3): void {
               $W = $R->open(code: 200, headers: ['Content-Type' => 'text/plain'], watermark: 1024, idleTimeout: 0.15);
               $Loop3->defer((int) hrtime(true) + 60_000_000, static function () use ($W, &$pulseSkipped): void {
                  $pulseSkipped = $W->pulse(":\n\n") === false;
               });
               $W->write(str_repeat('B', 4096));
               $R->sleep(0.08);
               $W->close();
               $bpToFinished = true;
            });
            $Loop3->defer((int) hrtime(true) + 280_000_000, static function () use ($cBpTo, $h2BpTo, $pBpTo): void {
               @fread($pBpTo, 65_536);
               $wu = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 16_384))
                  . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 16_384));
               $h2BpTo->decode($cBpTo, $wu, strlen($wu));
            });

            // R2-TP3 + R3-TP1: H-HSC-34 backpressured pipelined HTTP/1.1 request held in Decoder_Holding with pendingBuffer !== ''
            // genuinely suspends (installing Decoder_Holding), holds `/pipe-second` in carry, reaches Exchange.php:869, and NEVER dispatches `/pipe-second`!
            $SetPressured(true);
            $SetMeminfo(true);
            $prevEnc = TCP_Server_CLI::$Encoder;
            $prevDec = TCP_Server_CLI::$Decoder;
            $prevHdl = SAPI::$Handler ?? null;
            TCP_Server_CLI::$Encoder = new Encoder_;
            $pipeSecondRan = false;
            $pipeHeldBeforeWake = false;
            $pipeReached869 = false;
            [$sPipe, $pPipe] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($sPipe, false);
            stream_set_blocking($pPipe, false);
            $CPipe = new Connection($sPipe, '127.0.0.1', 55507);
            $CPipe->status = Connections::STATUS_ESTABLISHED;
            $IterConns[] = $CPipe; $IterSocks[] = $sPipe; $IterSocks[] = $pPipe;
            SAPI::$Handler = static function (Request $Req, Response $Res) use (&$pipeSecondRan, $CPipe): Response {
               if ($Req->URI === '/pipe-second') {
                  $pipeSecondRan = true;
                  return $Res->send('SECOND-RAN');
               }
               return $Res->defer(static function (Response $R) use ($CPipe): void {
                  $R->sleep(0.01); // Suspend so Response::defer() installs Decoder_Holding and holds `/pipe-second` in carry!
                  // High watermark so writes saturate kernel sendbuf -> non-empty $CPipe->pendingBuffer before close()
                  $S = $R->Stream->open('text/plain', watermark: 4_194_304);
                  $blob = str_repeat('P', 65_536);
                  for ($i = 0; $i < 24 && $CPipe->pendingBuffer === ''; $i++) {
                     $S->write($blob);
                  }
                  $S->close();
               });
            };
            fwrite(
               $pPipe,
               "GET /pipe-first HTTP/1.1\r\nHost: localhost\r\n\r\nGET /pipe-second HTTP/1.1\r\nHost: localhost\r\n\r\n"
            );
            $CPipe->reading($sPipe);
            $pipeHeldBeforeWake = $CPipe->Decoder instanceof Decoder_Holding
               && str_contains($CPipe->carry, '/pipe-second');
            $Loop3->defer((int) hrtime(true) + 50_000_000, static function () use ($CPipe, &$pipeReached869): void {
               $pipeReached869 = $CPipe->pendingBuffer !== ''
                  && $CPipe->status === Connections::STATUS_ESTABLISHED
                  && $CPipe->closeAfterDrain === true
                  && $CPipe->Decoder instanceof Decoder_Holding;
            });
            $wirePipe = '';
            $Loop3->defer((int) hrtime(true) + 120_000_000, static function () use ($pPipe, $Drain, &$wirePipe): void {
               $wirePipe .= $Drain($pPipe);
            });
            $Loop3->defer((int) hrtime(true) + 260_000_000, static function () use ($pPipe, $Drain, &$wirePipe): void {
               $wirePipe .= $Drain($pPipe);
            });

            $Loop3->defer((int) hrtime(true) + 1_750_000_000, static function () use ($Loop3): void {
               $Loop3->destroy();
            });
            $Loop3->loop();

            $wireHb = $Drain($pHb);
            $wirePreArm = $Drain($pPreArm);
            $wireWalk = $Drain($pWalk);
            $wirePipe .= $Drain($pPipe);
            $wirePoison2 = $Drain($pPoison2);
            $pipeEOF = is_resource($pPipe) === false || feof($pPipe) || $CPipe->status > Connections::STATUS_ESTABLISHED;
            $bpFrames = $ParseH2($Drain($pBpTo));
            $bpHasRst = false;
            $bpEnd = false;
            foreach ($bpFrames as $fr) {
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
                  $bpHasRst = true;
               }
               if ($fr['stream'] === 1 && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $bpEnd = true;
               }
            }

            $SetPressured(false);
            $SetMeminfo($oldMeminfo);
            Response::$deferredTimeout = 0;
            if ($prevEnc !== null) {
               TCP_Server_CLI::$Encoder = $prevEnc;
            }
            if ($prevDec !== null) {
               TCP_Server_CLI::$Decoder = $prevDec;
            }
            SAPI::$Handler = $prevHdl ?? static fn (Request $Q, Response $S): Response => $S;

            // (7a-iso) Isolated confinement proof (R3-S2 / R4-S1 / R4-TP2): clean Shares::Inbound = 0 baseline!
            Buffers::reset();
            $LoopIso = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso;
            TCP_Server_CLI::$Event = $LoopIso;

            // (i) H1 abort infinite catch(Timeout) loop: pre-abort < 65_536, post-abort >= 65_536, hard-killed < 3, Inbound === 0 after!
            [$cAbLoop, , $resAbLoop] = $makeH1("GET /abort-loop HTTP/1.1\r\nHost: localhost\r\n\r\n", 55564);
            $abortLoopCount = 0;
            $abortLoopFinally = false;
            $resAbLoop->defer(static function (Response $R) use (&$abortLoopCount, &$abortLoopFinally): void {
               $R->Stream->open('text/plain', idleTimeout: 0.08)->write('x');
               try {
                  while (true) {
                     try {
                        $R->sleep(1.0);
                     }
                     catch (Timeout) {
                        $abortLoopCount++;
                     }
                  }
               }
               finally {
                  $abortLoopFinally = true;
               }
            });
            $abortInboundPre = -1;
            $abortInboundMid = -1;
            $abortInboundAfter = -1;
            $abortLoopHardKilledEarly = false;
            $LoopIso->defer((int) hrtime(true) + 20_000_000, static function () use (&$abortInboundPre): void {
               $abortInboundPre = Buffers::measure(Shares::Inbound);
            });
            $LoopIso->defer((int) hrtime(true) + 120_000_000, static function () use (&$abortInboundMid): void {
               $abortInboundMid = Buffers::measure(Shares::Inbound);
            });
            $LoopIso->defer((int) hrtime(true) + 320_000_000, static function () use (
               &$abortLoopHardKilledEarly, &$abortInboundAfter, &$abortLoopFinally, &$abortLoopCount
            ): void {
               $abortLoopHardKilledEarly = $abortLoopFinally === true && $abortLoopCount >= 1 && $abortLoopCount < 3;
               $abortInboundAfter = Buffers::measure(Shares::Inbound);
            });
            $LoopIso->defer((int) hrtime(true) + 360_000_000, static function () use ($LoopIso): void {
               $LoopIso->destroy();
            });
            $LoopIso->loop();

            // (ii) R4-S1: H2 abort, H1 close, AND H2 close post-stream catch(Timeout) loops ALL charge >= 65_536 & hard-cancel!
            $LoopIso2 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso2;
            TCP_Server_CLI::$Event = $LoopIso2;
            [$cH2AbLoop, $h2AbLoop] = $makeH2(55568);
            [, $resH2AbLoop] = $openH2Stream($cH2AbLoop, $h2AbLoop, 1, '/h2-abort-loop');
            $h2AbCount = 0; $h2AbFin = false;
            $resH2AbLoop->defer(static function (Response $R) use (&$h2AbCount, &$h2AbFin): void {
               $R->Stream->open('text/plain', idleTimeout: 0.08)->write('x');
               try { while (true) { try { $R->sleep(1.0); } catch (Timeout) { $h2AbCount++; } } }
               finally { $h2AbFin = true; }
            });
            // R6-TP1: suspend BEFORE $S->close() so confinement runs via self::$Leave (NOT initial defer()!)
            [$cH1ClLoop, , $resH1ClLoop] = $makeH1("GET /h1-cl-loop HTTP/1.1\r\nHost: localhost\r\n\r\n", 55569);
            $h1ClCount = 0; $h1ClFin = false;
            $resH1ClLoop->defer(static function (Response $R) use (&$h1ClCount, &$h1ClFin): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.12);
               $S->write('x');
               $R->sleep(0.01);
               $S->close();
               try { while (true) { try { $R->sleep(1.0); } catch (Timeout) { $h1ClCount++; } } }
               finally { $h1ClFin = true; }
            });
            [$cH2ClLoop, $h2ClLoop] = $makeH2(55570);
            [, $resH2ClLoop] = $openH2Stream($cH2ClLoop, $h2ClLoop, 1, '/h2-cl-loop');
            $h2ClCount = 0; $h2ClFin = false;
            $resH2ClLoop->defer(static function (Response $R) use (&$h2ClCount, &$h2ClFin): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.12);
               $S->write('x');
               $S->close();
               try { while (true) { try { $R->sleep(1.0); } catch (Timeout) { $h2ClCount++; } } }
               finally { $h2ClFin = true; }
            });
            $r4s1InboundMid = 0;
            $r4s1AllHardKilled = false;
            $r4s1InboundAfter = -1;
            $LoopIso2->defer((int) hrtime(true) + 110_000_000, static function () use (&$r4s1InboundMid): void {
               $r4s1InboundMid = Buffers::measure(Shares::Inbound);
            });
            $LoopIso2->defer((int) hrtime(true) + 380_000_000, static function () use (
               &$r4s1AllHardKilled, &$r4s1InboundAfter,
               &$h2AbFin, &$h2AbCount, &$h1ClFin, &$h1ClCount, &$h2ClFin, &$h2ClCount
            ): void {
               $r4s1AllHardKilled = $h2AbFin && $h2AbCount >= 1 && $h2AbCount < 3
                  && $h1ClFin && $h1ClCount >= 1 && $h1ClCount < 3
                  && $h2ClFin && $h2ClCount >= 1 && $h2ClCount < 3;
               $r4s1InboundAfter = Buffers::measure(Shares::Inbound);
            });
            $LoopIso2->defer((int) hrtime(true) + 410_000_000, static function () use ($LoopIso2): void {
               $LoopIso2->destroy();
            });
            $LoopIso2->loop();

            // (iii) R4-TP2 / R5-TP1: Fail-closed Shares::Inbound exhaustion cancels confined post-stream Fiber BEFORE destroy()!
            $LoopIso3 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso3;
            TCP_Server_CLI::$Event = $LoopIso3;
            $oldMaxPendingIso = TCP_Server_CLI::$maxWorkerPendingBytes;
            TCP_Server_CLI::$maxWorkerPendingBytes = 262_144; // Shares::Inbound = 131_072 B
            $Filler = new Buffers(Shares::Inbound);
            $Filler->reserve(80_000); // Leaves 51_072 B < 65_536 B (POOL_SHARE), enough to admit pre-head request (~30 KiB)!
            [$cExh, , $resExh] = $makeH1("GET /confine-exh HTTP/1.1\r\nHost: localhost\r\n\r\n", 55571);
            $exhFinished = false;
            $exhFinally = false;
            $resExh->defer(static function (Response $R) use (&$exhFinished, &$exhFinally): void {
               $S = $R->Stream->open('text/plain');
               $S->write('ok');
               $S->close();
               try {
                  $R->sleep(1.5);
                  $exhFinished = true;
               }
               finally {
                  $exhFinally = true;
               }
            });
            $confineExhaustedOk = false;
            $LoopIso3->defer((int) hrtime(true) + 30_000_000, static function () use (
               $LoopIso3, &$confineExhaustedOk, &$exhFinally, &$exhFinished
            ): void {
               $confineExhaustedOk = $exhFinally === true
                  && $exhFinished === false
                  && Buffers::measure(Shares::Inbound) === 80_000;
               $LoopIso3->destroy();
            });
            $LoopIso3->loop();
            $Filler->release();
            TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxPendingIso;

            // (iv) R5-C2: evict: true + confine() releases $Hold in $Settler BEFORE Evictions::evict() (no transient 2× POOL_SHARE spike!)
            Buffers::reset();
            $LoopIso4 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso4;
            TCP_Server_CLI::$Event = $LoopIso4;
            TCP_Server_CLI::$maxWorkerPendingBytes = 262_144; // Shares::Inbound = 131_072 B
            $FillerC2 = new Buffers(Shares::Inbound);
            $FillerC2->reserve(32_768); // Leaves 98_304 B: admits 1× POOL_SHARE (65_536), rejects 2× (131_072)!
            [$cR5c2, , $resR5c2] = $makeH1("GET /r5c2-evict HTTP/1.1\r\nHost: localhost\r\n\r\n", 55573);
            $r5c2Evicted = false;
            $r5c2Finally = false;
            $r5c2InboundInEvict = 0;
            $resR5c2->defer(static function (Response $R) use (&$r5c2Evicted, &$r5c2Finally, &$r5c2InboundInEvict): void {
               $S = $R->Stream->open('text/plain');
               $S->write('ok');
               $S->close();
               try {
                  $R->sleep(5.0);
               }
               catch (Eviction) {
                  $r5c2Evicted = true;
                  // R6-TP4: pins `$this->held -= $released` in Response::open() (exact 1× POOL_SHARE = 65_536 + 32_768 filler)
                  $r5c2InboundInEvict = Buffers::measure(Shares::Inbound);
               }
               finally {
                  $r5c2Finally = true;
               }
            }, evict: true);
            $r5c2InboundMid = 0;
            $r5c2Ok = false;
            $LoopIso4->defer((int) hrtime(true) + 20_000_000, static function () use ($cR5c2, &$r5c2InboundMid): void {
               $r5c2InboundMid = Buffers::measure(Shares::Inbound);
               $cR5c2->close();
            });
            $LoopIso4->defer((int) hrtime(true) + 60_000_000, static function () use (
               $LoopIso4, &$r5c2Ok, &$r5c2Evicted, &$r5c2Finally, &$r5c2InboundMid, &$r5c2InboundInEvict
            ): void {
               $r5c2Ok = $r5c2InboundMid >= 98_304
                  && $r5c2Evicted === true
                  && $r5c2InboundInEvict === 98_304
                  && $r5c2Finally === true
                  && Buffers::measure(Shares::Inbound) === 32_768;
               $LoopIso4->destroy();
            });
            $LoopIso4->loop();
            $FillerC2->release();
            TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxPendingIso;

            // (v) R5-S1:
            //   (a) SSE::pulse() under saturated Shares::Transport skips cleanly without aborting H2 or H1 SSE::stream();
            //   (b) Asynchronous external Stream::abort() while owning Fiber is already suspended confines IMMEDIATELY!
            Buffers::reset();
            $LoopIso5 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso5;
            TCP_Server_CLI::$Event = $LoopIso5;
            TCP_Server_CLI::$maxWorkerPendingBytes = 2_097_152;

            [$cPulseH2, $h2Pulse, , $pPulseH2] = $makeH2(55574);
            [, $resPulseH2] = $openH2Stream($cPulseH2, $h2Pulse, 1, '/r5s1-pulse-h2');
            $ssePulseH2 = null;
            $writerPulseH2 = null;
            $resPulseH2->defer(static function (Response $R) use (&$ssePulseH2, &$writerPulseH2): void {
               $R->SSE->heartbeat = 10;
               $ssePulseH2 = $R->SSE;
               $R->SSE->stream(static function () use ($R, &$writerPulseH2): void {
                  $writerPulseH2 = $R->Writer;
                  $R->sleep(5.0);
               });
            });
            [$cPulseH1, , $resPulseH1, , $pPulseH1] = $makeH1("GET /r5s1-pulse-h1 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55575);
            $ssePulseH1 = null;
            $writerPulseH1 = null;
            $resPulseH1->defer(static function (Response $R) use (&$ssePulseH1, &$writerPulseH1): void {
               $R->SSE->heartbeat = 10;
               $ssePulseH1 = $R->SSE;
               $R->SSE->stream(static function () use ($R, &$writerPulseH1): void {
                  $writerPulseH1 = $R->Writer;
                  $R->sleep(5.0);
               });
            });
            $Drain($pPulseH2);
            $Drain($pPulseH1);
            $TransportFill = new Buffers(Shares::Transport);
            $fillRoom = max(0, TCP_Server_CLI::$maxWorkerPendingBytes - TCP_Server_CLI::$pendingBytes);
            $pulseFilled = $TransportFill->reserve($fillRoom);
            $FireSsePulse($ssePulseH2);
            $FireSsePulse($ssePulseH1);
            $r5s1PulseSurvived = $pulseFilled === true
               && Response::$streams === 2
               && $writerPulseH2->closed === false
               && $writerPulseH2->aborted === false
               && $writerPulseH1->closed === false
               && $writerPulseH1->aborted === false
               && $Drain($pPulseH2) === ''
               && $Drain($pPulseH1) === '';
            $TransportFill->release();

            // R6-S1 + R6-TP2: per-connection $H2->permit() refusal + H1 per-connection $maxPendingBytes + H2 busy window=1
            // (worker budget plentiful, per-connection cap tight -> skips cleanly without aborting H2/H1!)
            [$cPulseBusy, $h2PulseBusy, , $pPulseBusy] = $makeH2(55579, initialWindow: 1);
            [, $resPulseBusy] = $openH2Stream($cPulseBusy, $h2PulseBusy, 1, '/r6s1-win1');
            $ssePulseBusy = null;
            $writerPulseBusy = null;
            $resPulseBusy->defer(static function (Response $R) use (&$ssePulseBusy, &$writerPulseBusy): void {
               $R->SSE->heartbeat = 10;
               $ssePulseBusy = $R->SSE;
               $R->SSE->stream(static function () use ($R, &$writerPulseBusy): void {
                  $writerPulseBusy = $R->Writer;
                  $R->sleep(5.0);
               });
            });
            $Drain($pPulseBusy);
            $FireSsePulse($ssePulseBusy); // window=1 < strlen(":\n\n")=3 -> skips without abort!
            $r6s1Win1Survived = $cPulseBusy->status === Connections::STATUS_ESTABLISHED
               && $writerPulseBusy->closed === false
               && $writerPulseBusy->aborted === false
               && $Drain($pPulseBusy) === '';
            $cPulseBusy->close();
            $ssePulseBusy = null; $writerPulseBusy = null;

            // Per-connection $H2->permit() refusal (worker headroom plentiful, sibling stream fills $H2->weigh() to $maxPendingBytes)
            [, $resPulseSib] = $openH2Stream($cPulseH2, $h2Pulse, 3, '/r6s1-sib');
            $resPulseSib->defer(static function (Response $R): void {
               $R->Stream->open('text/plain');
               $R->sleep(5.0);
            });
            $Drain($pPulseH2);
            $SetCarry = Closure::bind(static function (Connection $C, string $v): void {
               $C->carry = $v;
            }, null, Packages::class);
            TCP_Server_CLI::$maxPendingBytes = 256;
            $SetCarry($cPulseH1, str_repeat('C', 240));
            $FireSsePulse($ssePulseH1); // H1 per-connection $maxPendingBytes -> skips without abort!
            $SetCarry($cPulseH1, '');
            $h2SibStream = $h2Pulse->Streams[3];
            $h2SibStream->Buffers->reserve(256); // Fills $H2->weigh() to $maxPendingBytes (256) while $cPulseH2->measure() === 0!
            $FireSsePulse($ssePulseH2); // Passes afford() ($cPulseH2->measure()=0, $wireNeed=48<=256), hits $H2->permit() === false -> skips without abort!
            $r6s1PerConnSurvived = $cPulseH2->status === Connections::STATUS_ESTABLISHED
               && $writerPulseH2->closed === false
               && $writerPulseH2->aborted === false
               && $Drain($pPulseH2) === ''
               && $cPulseH1->status === Connections::STATUS_ESTABLISHED
               && $writerPulseH1->closed === false
               && $writerPulseH1->aborted === false
               && $Drain($pPulseH1) === '';
            $h2SibStream->Buffers->release();
            TCP_Server_CLI::$maxPendingBytes = $oldMaxConnPending;

            // R7-TP2: Kill deletion of H2 afford() (56 B headroom passes H2->permit 40 B, fails afford 40+48=88 B)
            //         AND kill deletion of wire-idle gate (pendingBuffer !== '' on H2 & H1)!
            $SetPending = Closure::bind(static function (Connection $C, string $v): void {
               $C->pendingBuffer = $v;
            }, null, Packages::class);
            $PartialFill = new Buffers(Shares::Transport);
            $partialRoom = max(0, TCP_Server_CLI::$maxWorkerPendingBytes - TCP_Server_CLI::$pendingBytes - 56);
            $PartialFill->reserve($partialRoom);
            $FireSsePulse($ssePulseH2);
            $r7tp2PartialSkipped = $writerPulseH2->written === 0
               && $writerPulseH2->closed === false
               && $Drain($pPulseH2) === '';
            $PartialFill->release();
            $SetPending($cPulseH2, 'X');
            $SetPending($cPulseH1, 'X');
            $FireSsePulse($ssePulseH2);
            $FireSsePulse($ssePulseH1);
            $r7tp2BusySkipped = $writerPulseH2->written === 0
               && $h2Pulse->Streams[1]->backlog === ''
               && $cPulseH1->pendingBuffer === 'X'
               && $writerPulseH2->closed === false
               && $writerPulseH1->closed === false;
            $SetPending($cPulseH2, '');
            $SetPending($cPulseH1, '');

            $FireSsePulse($ssePulseH2);
            $FireSsePulse($ssePulseH1);
            $h2RecFrames = $ParseH2($Drain($pPulseH2));
            $h2RecHasData = false;
            $h2RecHasRst = false;
            foreach ($h2RecFrames as $fr) {
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_DATA && $fr['payload'] === ":\n\n") {
                  $h2RecHasData = true;
               }
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
                  $h2RecHasRst = true;
               }
            }
            $r5s1PulseRecovered = $h2RecHasData === true
               && $h2RecHasRst === false
               && str_contains($Drain($pPulseH1), ":\n\n");
            $cPulseH2->close();
            $cPulseH1->close();
            $ssePulseH2 = null; $ssePulseH1 = null; $writerPulseH2 = null; $writerPulseH1 = null;

            [$cExtAb, , $resExtAb] = $makeH1("GET /r5s1-ext-abort HTTP/1.1\r\nHost: localhost\r\n\r\n", 55576);
            $extStream = null;
            $extAbToCount = 0;
            $extAbFin = false;
            $resExtAb->defer(static function (Response $R) use (&$extStream, &$extAbToCount, &$extAbFin): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.08);
               $S->write('x');
               $extStream = $S;
               try {
                  while (true) {
                     try {
                        $R->sleep(2.0);
                     }
                     catch (Timeout) {
                        $extAbToCount++;
                     }
                  }
               }
               finally {
                  $extAbFin = true;
               }
            });
            $extAbConfinedOnAbort = false;
            $extAbHardKilled = false;
            $LoopIso5->defer((int) hrtime(true) + 20_000_000, static function () use (
               $cExtAb, &$extStream, &$extAbConfinedOnAbort
            ): void {
               $extStream->abort();
               $extAbConfinedOnAbort = Response::$streams === 0
                  && $cExtAb->status > Connections::STATUS_ESTABLISHED
                  && Buffers::measure(Shares::Inbound) >= 65_536;
            });
            $LoopIso5->defer((int) hrtime(true) + 240_000_000, static function () use (
               $LoopIso5, &$extAbHardKilled, &$extAbFin, &$extAbToCount
            ): void {
               $extAbHardKilled = $extAbFin === true
                  && $extAbToCount >= 1
                  && $extAbToCount < 3
                  && Buffers::measure(Shares::Inbound) === 0;
               $LoopIso5->destroy();
            });
            $LoopIso5->loop();
            $extStream = null;
            TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxPendingIso;

            // (vi) R6-C1 + R6-S2 + R7-C1 + R7-TP1 + R7-TP3:
            //   (a) Writer::expire() under tight Shares::Inbound (< 65_536 free) MUST deliver Response\Timeout
            //       (NOT FiberExit under evict:false, NOT Eviction under evict:true + 20 KiB POST body!),
            //       and a rogue handler (BOTH evict:false AND evict:true + 20 KiB POST!) re-parking while
            //       B's 20 KiB POST body is STILL held MUST fail-closed cancel in $Leave WITHOUT reserving POOL_SHARE
            //       and WITHOUT triggering Eviction (R7-C1 + R7-TP1)!
            //   (b) Detached 0-FD HTTP/1.1 Writer::abort() MUST clamp confine() strictly to Evictions::$grace (0.15s)
            //       even when deferredTimeout=57_600 AND even with evict:true (no 2× grace / no spurious Eviction, R7-C1),
            //       AND connected post-close $hardTimer with evict:true destroys cleanly without spurious Eviction (R7-C1),
            //       AND Evictions::$grace=0 cancels synchronously before loop starts with 0 Inbound reserved (R7-TP3)!
            Buffers::reset();
            $LoopIso6 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso6;
            TCP_Server_CLI::$Event = $LoopIso6;
            TCP_Server_CLI::$maxWorkerPendingBytes = 262_144; // Shares::Inbound = 131_072 B
            $r6c1CaughtA = 'NONE';
            $r6c1CaughtB = 'NONE';
            $r6c1RogueKilled = false;
            $r6c1RogueFin = false;
            $r6c1RogueCaught = false;
            $r6c1RogueFinInbound = 0;
            $r7c1PostRogueCaughtTo = false;
            $r7c1PostRogueEvicted = false;
            $r7c1PostRogueFin = false;
            [$cR6c1A, , $resR6c1A] = $makeH1("GET /r6c1-a HTTP/1.1\r\nHost: localhost\r\n\r\n", 55580);
            $resR6c1A->defer(static function (Response $R) use (&$r6c1CaughtA): void {
               $R->Stream->open('text/plain', idleTimeout: 0.05)->write('a');
               try { $R->sleep(2.0); }
               catch (Timeout) { $r6c1CaughtA = 'Timeout'; }
               catch (Eviction) { $r6c1CaughtA = 'Eviction'; }
            }, evict: false);
            $post20k = str_repeat('B', 20_480);
            [$cR6c1B, , $resR6c1B] = $makeH1(
               "POST /r6c1-b HTTP/1.1\r\nHost: localhost\r\nContent-Length: 20480\r\n\r\n{$post20k}",
               55581
            );
            $resR6c1B->defer(static function (Response $R) use (&$r6c1CaughtB): void {
               $R->Stream->open('text/plain', idleTimeout: 0.05)->write('b');
               try { $R->sleep(2.0); }
               catch (Timeout) { $r6c1CaughtB = 'Timeout'; }
               catch (Eviction) { $r6c1CaughtB = 'Eviction'; }
            }, evict: true);
            // R7-TP1: C expires at 0.03s (BEFORE B releases 20 KiB POST body at 0.05s!) with timeout: 5.0
            // so Deadline(5.0s) cannot mask a missed fail-closed cancel in $Leave!
            [$cR6c1C, , $resR6c1C] = $makeH1("GET /r6c1-c HTTP/1.1\r\nHost: localhost\r\n\r\n", 55582);
            $resR6c1C->defer(static function (Response $R) use (&$r6c1RogueCaught, &$r6c1RogueFin, &$r6c1RogueFinInbound): void {
               $R->Stream->open('text/plain', idleTimeout: 0.03)->write('c');
               try {
                  try { $R->sleep(2.0); }
                  catch (Timeout) {
                     $r6c1RogueCaught = true;
                     $R->sleep(2.0); // Re-parks with 50,000 B free -> fail-closed cancel in $Leave!
                  }
               }
               finally {
                  $r6c1RogueFin = true;
                  $r6c1RogueFinInbound = Buffers::measure(Shares::Inbound);
               }
            }, timeout: 5.0, evict: false);
            // R7-C1 (case 3): 20 KiB POST + evict: true + tight Inbound -> fail-closed cancel MUST clear $evict
            // so Evictions::evict() cannot succeed using $extra = 65_536 - $held <= 50_000!
            [$cR7c1P, , $resR7c1P] = $makeH1(
               "POST /r7c1-post-rogue HTTP/1.1\r\nHost: localhost\r\nContent-Length: 20480\r\n\r\n{$post20k}",
               55587
            );
            $resR7c1P->defer(static function (Response $R) use (&$r7c1PostRogueCaughtTo, &$r7c1PostRogueEvicted, &$r7c1PostRogueFin): void {
               $R->Stream->open('text/plain', idleTimeout: 0.03)->write('p');
               try {
                  try { $R->sleep(2.0); }
                  catch (Timeout) {
                     $r7c1PostRogueCaughtTo = true;
                     try { $R->sleep(2.0); }
                     catch (Eviction) { $r7c1PostRogueEvicted = true; }
                  }
               }
               finally { $r7c1PostRogueFin = true; }
            }, timeout: 5.0, evict: true);
            $FillerR6c1 = new Buffers(Shares::Inbound);
            $FillerR6c1->reserve(max(0, 131_072 - Buffers::measure(Shares::Inbound) - 50_000)); // Leaves 50,000 B < 65,536 B!
            $r7c1PostRogueOk = false;
            $LoopIso6->defer((int) hrtime(true) + 120_000_000, static function () use (
               $LoopIso6, &$r6c1RogueKilled, &$r6c1RogueCaught, &$r6c1RogueFin, &$r6c1RogueFinInbound,
               &$r7c1PostRogueOk, &$r7c1PostRogueCaughtTo, &$r7c1PostRogueEvicted, &$r7c1PostRogueFin
            ): void {
               $r6c1RogueKilled = $r6c1RogueCaught === true
                  && $r6c1RogueFin === true
                  && $r6c1RogueFinInbound < 100_000;
               $r7c1PostRogueOk = $r7c1PostRogueCaughtTo === true
                  && $r7c1PostRogueEvicted === false
                  && $r7c1PostRogueFin === true;
               $LoopIso6->destroy();
            });
            $LoopIso6->loop();
            $FillerR6c1->release();
            $r6c1Ok = $r6c1CaughtA === 'Timeout'
               && $r6c1CaughtB === 'Timeout'
               && $r6c1RogueKilled === true
               && $r7c1PostRogueOk === true;
            TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxPendingIso;

            // R6-S2 + R7-C1:
            //   (1) Detached 0-FD HTTP/1.1 Writer::abort() with evict:true clamps strictly to 1× Evictions::$grace (0.15s)
            //       with ZERO spurious Eviction even when deferredTimeout=57_600!
            //   (2) Connected HTTP/1.1 post-close $hardTimer with evict:true hard-kills at ~0.075s with ZERO spurious Eviction!
            Buffers::reset();
            $LoopIso7 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso7;
            TCP_Server_CLI::$Event = $LoopIso7;
            Evictions::$grace = 0.15;
            Response::$deferredTimeout = 57_600;
            [$cR6s2, , $resR6s2] = $makeH1("GET /r6s2-detached HTTP/1.1\r\nHost: localhost\r\n\r\n", 55583);
            $r6s2Fin = false;
            $r6s2Done = false;
            $r6s2Evicted = false;
            $resR6s2->defer(static function (Response $R) use (&$r6s2Fin, &$r6s2Done, &$r6s2Evicted): void {
               $R->Stream->open('text/plain', idleTimeout: 0.04)->write('x');
               try {
                  while (true) {
                     try { $R->sleep(5.0); }
                     catch (Timeout) {}
                     catch (Eviction) { $r6s2Evicted = true; }
                  }
               }
               finally { $r6s2Fin = true; }
               $r6s2Done = true;
            }, evict: true);
            Response::$deferredTimeout = 0;
            [$cR7c1Conn, , $resR7c1Conn] = $makeH1("GET /r7c1-conn-evict HTTP/1.1\r\nHost: localhost\r\n\r\n", 55588);
            $r7c1ConnFin = false;
            $r7c1ConnEvicted = false;
            $resR7c1Conn->defer(static function (Response $R) use (&$r7c1ConnFin, &$r7c1ConnEvicted): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.05);
               $S->write('c');
               $S->close();
               try {
                  while (true) {
                     try { $R->sleep(5.0); }
                     catch (Timeout) {}
                     catch (Eviction) { $r7c1ConnEvicted = true; }
                  }
               }
               finally { $r7c1ConnFin = true; }
            }, evict: true);
            $r6s2CappedOk = false;
            $LoopIso7->defer((int) hrtime(true) + 270_000_000, static function () use (
               $LoopIso7, $cR6s2, &$r6s2CappedOk, &$r6s2Fin, &$r6s2Done, &$r6s2Evicted,
               &$r7c1ConnFin, &$r7c1ConnEvicted
            ): void {
               $r6s2CappedOk = $r6s2Fin === true
                  && $r6s2Done === false
                  && $r6s2Evicted === false
                  && $r7c1ConnFin === true
                  && $r7c1ConnEvicted === false
                  && $cR6s2->status > Connections::STATUS_ESTABLISHED
                  && Response::$streams === 0
                  && Buffers::measure(Shares::Inbound) === 0;
               $LoopIso7->destroy();
            });
            $LoopIso7->loop();
            // Evictions::$grace = 0 + R7-TP3: detached HTTP/1.1 abort cancels synchronously BEFORE loop starts (0 Inbound reserved!)
            Evictions::$grace = 0;
            $LoopIso8 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopIso8;
            TCP_Server_CLI::$Event = $LoopIso8;
            [$cR6s2z, , $resR6s2z] = $makeH1("GET /r6s2-zero HTTP/1.1\r\nHost: localhost\r\n\r\n", 55584);
            $r6s2zFin = false;
            $resR6s2z->defer(static function (Response $R) use (&$r6s2zFin): void {
               $S = $R->Stream->open('text/plain');
               $S->write('z');
               $S->abort();
               try { $R->sleep(5.0); }
               finally { $r6s2zFin = true; }
            }, evict: true);
            $r6s2ZeroPreInbound = Buffers::measure(Shares::Inbound);
            $r6s2ZeroOk = false;
            $LoopIso8->defer((int) hrtime(true) + 30_000_000, static function () use (
               $LoopIso8, &$r6s2ZeroOk, &$r6s2zFin, $r6s2ZeroPreInbound
            ): void {
               $r6s2ZeroOk = $r6s2ZeroPreInbound === 0
                  && $r6s2zFin === true
                  && Buffers::measure(Shares::Inbound) === 0;
               $LoopIso8->destroy();
            });
            $LoopIso8->loop();
            Response::$deferredTimeout = 0;
            Evictions::$grace = $oldGrace;

            // R7-TP5: Custom Select subclass hits the generic `$Event->bind()` fallback $Leave confinement (`Response.php:4659`)!
            Buffers::reset();
            $LoopCustom = new class ($ConnHolder) extends Select {};
            $IterLoops[] = $LoopCustom;
            TCP_Server_CLI::$Event = $LoopCustom;
            [$cCustom, , $resCustom] = $makeH1("GET /r7tp5-custom-leave HTTP/1.1\r\nHost: localhost\r\n\r\n", 55589);
            $customFin = false;
            $resCustom->defer(static function (Response $R) use (&$customFin): void {
               $S = $R->Stream->open('text/plain', idleTimeout: 0.05);
               $S->write('c');
               $R->sleep(0.01);
               $S->close();
               try {
                  while (true) {
                     try { $R->sleep(2.0); }
                     catch (Timeout) {}
                  }
               }
               finally { $customFin = true; }
            });
            $customMidInbound = 0;
            $r7tp5CustomOk = false;
            $LoopCustom->defer((int) hrtime(true) + 40_000_000, static function () use (&$customMidInbound): void {
               $customMidInbound = Buffers::measure(Shares::Inbound);
            });
            $LoopCustom->defer((int) hrtime(true) + 180_000_000, static function () use (
               $LoopCustom, &$r7tp5CustomOk, &$customMidInbound, &$customFin
            ): void {
               $r7tp5CustomOk = $customMidInbound >= 65_536
                  && $customFin === true
                  && Buffers::measure(Shares::Inbound) === 0;
               $LoopCustom->destroy();
            });
            $LoopCustom->loop();

            TCP_Server_CLI::$Event = $Loop;

            // (7b) Synchronous micro-pins: TP-1 (explicit SSE::close + heartbeat=PHP_INT_MAX + R1-S7 + R1-C6),
            //      TP-4 (meminfo=false GET vs HEAD + deferred chunked), TP-6 (stacked Recovering + $Stream->responded + R1-S9 + R1-C9),
            //      TP-7 (in-callback streams drop), TP-8 (Server::configure maxStreams + 0 + HEAD at cap + post-seal),
            //      TP-9 (8 KiB header retained + idempotent relax + evict), TP-12 (RSRC-21 throwing + singleton Response + POST scrub + WeakRef),
            //      TP-13 (Stream::clean WeakRef, Stream::$closed live hook, Stream::open 201/204/C0/DEL/empty/flags/JSON_PARTIAL_OUTPUT_ON_ERROR/post-close Exchange)
            $streamsInCbClose = [-1, -1];
            $streamsInCbAbort = [-1, -1];
            $sseExplicitAfterSend = true;
            $sseBigHbOk = false;
            [$cEx, , $resEx, $sEx, $pEx] = $makeH1("GET /sse-ex HTTP/1.1\r\nHost: localhost\r\n\r\n", 55510);
            $resEx->defer(static function (Response $R) use (&$streamsInCbClose, &$sseExplicitAfterSend): void {
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S) use (&$streamsInCbClose, &$sseExplicitAfterSend): void {
                  $streamsInCbClose[0] = Response::$streams;
                  $S->send('one');
                  $S->close();
                  $streamsInCbClose[1] = Response::$streams;
                  $sseExplicitAfterSend = $S->send('after-close');
               });
            });
            $wireEx = $Drain($pEx);

            [$cAb, , $resAb, $sAb, $pAb] = $makeH1("GET /st-ab HTTP/1.1\r\nHost: localhost\r\n\r\n", 55511);
            $resAb->defer(static function (Response $R) use (&$streamsInCbAbort): void {
               $S = $R->Stream->open('text/plain');
               $streamsInCbAbort[0] = Response::$streams;
               $S->write('abort-me');
               $S->abort();
               $streamsInCbAbort[1] = Response::$streams;
            });
            $wireAb = $Drain($pAb);

            // R4-TP5: Default-heartbeat SSE::stream() cleans its repeating timer in finally & frees $SSE!
            $sseHbTimersBefore = $GetPendingTimers($Loop);
            [$cDefHb, , $resDefHb] = $makeH1("GET /sse-defhb HTTP/1.1\r\nHost: localhost\r\n\r\n", 55572);
            $sseDefHbRef = null;
            $resDefHb->defer(static function (Response $R) use (&$sseDefHbRef): void {
               $sseDefHbRef = WeakReference::create($R->SSE);
               $R->SSE->stream(static function (SSE $S): void {
                  $S->send('def-hb');
               });
            });
            $sseHbTimersAfter = $GetPendingTimers($Loop);
            gc_collect_cycles();
            $sseDefHbCleaned = $sseHbTimersAfter === $sseHbTimersBefore && $sseDefHbRef->get() === null;

            // R1-C4: heartbeat = PHP_INT_MAX
            [$cBigHb, , $resBigHb, $sBigHb, $pBigHb] = $makeH1("GET /sse-bighb HTTP/1.1\r\nHost: localhost\r\n\r\n", 55512);
            $resBigHb->defer(static function (Response $R) use (&$sseBigHbOk): void {
               $R->SSE->heartbeat = PHP_INT_MAX;
               $R->SSE->stream(static function (SSE $S) use (&$sseBigHbOk): void {
                  $S->send('big-hb-ok');
                  $sseBigHbOk = true;
               });
            });
            $wireBigHb = $Drain($pBigHb);

            // R4-C2 / R5-TP4 / R6-TP5: Masked preset Cache-Control is skipped by SSE::stream(), while unmasked preset merges cleanly!
            [$cMaskCc, , $resMaskCc, , $pMaskCc] = $makeH1("GET /sse-mask-cc HTTP/1.1\r\nHost: localhost\r\n\r\n", 55577);
            $resMaskCc->defer(static function (Response $R): void {
               $R->Header->preset('Cache-Control', 'public, max-age=60');
               $R->Header->remove('Cache-Control');
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S): void {
                  $S->send('masked');
               });
            });
            $wireMaskCc = $Drain($pMaskCc);
            [$cPresetCc, , $resPresetCc, , $pPresetCc] = $makeH1("GET /sse-preset-cc HTTP/1.1\r\nHost: localhost\r\n\r\n", 55585);
            $resPresetCc->defer(static function (Response $R): void {
               $R->Header->preset('Cache-Control', 'private, max-age=30');
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S): void {
                  $S->send('preset');
               });
            });
            $wirePresetCc = $Drain($pPresetCc);
            $sseMaskCcOk = stripos($wireMaskCc, 'public, max-age=60') === false
               && stripos($wireMaskCc, "Cache-Control: no-cache\r\n") !== false
               && stripos($wirePresetCc, "Cache-Control: private, max-age=30, no-cache\r\n") !== false;

            // R1-S7 + TP-8: HTTP_Server_CLI::configure(ResponseConfigs(maxStreams:)) + Cache-Control preserved on Refusal + HEAD bypass at cap + maxStreams: 0
            $CfgSrv = new HTTP_Server_CLI;
            $CfgSrv->configure(
               new ServerConfigs(host: '127.0.0.1', port: 0, workers: 1),
               new ResponseConfigs(maxStreams: 1)
            );
            $cfgAdopted1 = Response::$maxStreams === 1;
            [$cCap1, $h2Cap1, $sCap1, $pCap1] = $makeH2(55513);
            [, $resCap1a] = $openH2Stream($cCap1, $h2Cap1, 1, '/cap-hold');
            $resCap1a->defer(static function (Response $R): void {
               $R->Stream->open('text/plain');
               $R->sleep(60);
            });
            [, $resCap1b] = $openH2Stream($cCap1, $h2Cap1, 3, '/cap-sse-refuse');
            $ccAfterRefusal = '';
            $resCap1b->defer(static function (Response $R) use (&$ccAfterRefusal): void {
               $R->Header->set('Cache-Control', 'private, no-store');
               try {
                  $R->SSE->stream(static function (): void {});
               }
               catch (Refusal) {
                  $ccAfterRefusal = $R->Header->get('Cache-Control');
                  $R->code(503)->send('full');
               }
            });
            // HEAD succeeds even at cap 1/1
            [, $resCap1c] = $openH2Stream($cCap1, $h2Cap1, 5, '/cap-head-ok', 'HEAD');
            $headAtCapOk = false;
            $resCap1c->defer(static function (Response $R) use (&$headAtCapOk): void {
               $R->Stream->open('text/plain');
               $headAtCapOk = true;
            });
            $cCap1->close();
            $CfgSrv->configure(new ResponseConfigs(maxStreams: 0));
            $cfgAdopted0 = Response::$maxStreams === 0;
            Response::$maxStreams = 2_048;

            // R1-C6: SSE::stream() throwing Timeout on H2 -> ENHANCE_YOUR_CALM
            [$cSseTo, $h2SseTo, $sSseTo, $pSseTo] = $makeH2(55514);
            [, $resSseTo] = $openH2Stream($cSseTo, $h2SseTo, 1, '/sse-timeout');
            $resSseTo->defer(static function (Response $R): void {
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S): void {
                  $S->send('before-to');
                  throw new Timeout(0.5);
               });
            });
            $sseToRst = -1;
            foreach ($ParseH2($Drain($pSseTo)) as $fr) {
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
                  $sseToRst = (int) (unpack('N', $fr['payload'])[1] ?? -1);
               }
            }
            $cSseTo->close();

            // TP-4 + R2-TP3 + R2-S4: meminfo=false GET suppresses Connection: close while HEAD still emits Connection: close,
            // pressured deferred non-open() $R->chunked=true (success Response.php:3289 & Recovering error Response.php:3634),
            // AND queued Connection: keep-alive overridden by Connection: close (R2-S4)
            $SetPressured(true);
            $SetMeminfo(false);
            [$cNmGet, , $resNmGet, $sNmGet, $pNmGet] = $makeH1("GET /nm-get HTTP/1.1\r\nHost: localhost\r\n\r\n", 55515);
            $resNmGet->defer(static function (Response $R): void {
               $R->Stream->open('text/plain')->write('nm');
            });
            $wireNmGet = $Drain($pNmGet);
            [$cNmHead, , $resNmHead, $sNmHead, $pNmHead] = $makeH1("HEAD /nm-head HTTP/1.1\r\nHost: localhost\r\n\r\n", 55516);
            $resNmHead->defer(static function (Response $R): void {
               $R->Stream->open('text/plain');
            });
            $wireNmHead = $Drain($pNmHead);

            // Non-open() deferred $R->chunked = true under meminfo=false (suppressed) vs meminfo=true (Connection: close)
            $RecChunked = new class implements Recovering {
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
               {
                  $Response->chunked = true;
                  return $Response->code(500)->send('rec-chunked');
               }
            };
            $ChunkedMws = new Middlewares;
            $ChunkedMws->prepend($RecChunked);
            SAPI::$Middlewares = $ChunkedMws;
            [$cDefChkOff, , $resDefChkOff, , $pDefChkOff] = $makeH1("GET /def-chk-off HTTP/1.1\r\nHost: localhost\r\n\r\n", 55540);
            $resDefChkOff->defer(static function (Response $R): void {
               $R->chunked = true;
               $R->send('chk-off');
            });
            $wireDefChkOff = $Drain($pDefChkOff);
            [$cErrChkOff, , $resErrChkOff, , $pErrChkOff] = $makeH1("GET /err-chk-off HTTP/1.1\r\nHost: localhost\r\n\r\n", 55541);
            $resErrChkOff->defer(static function (): void { throw new RuntimeException('chk-err'); });
            $wireErrChkOff = $Drain($pErrChkOff);

            $SetMeminfo(true);
            [$cDefChkOn, , $resDefChkOn, , $pDefChkOn] = $makeH1("GET /def-chk-on HTTP/1.1\r\nHost: localhost\r\n\r\n", 55542);
            $resDefChkOn->defer(static function (Response $R): void {
               $R->chunked = true;
               $R->send('chk-on');
            });
            $wireDefChkOn = $Drain($pDefChkOn);
            [$cErrChkOn, , $resErrChkOn, , $pErrChkOn] = $makeH1("GET /err-chk-on HTTP/1.1\r\nHost: localhost\r\n\r\n", 55543);
            $resErrChkOn->defer(static function (): void { throw new RuntimeException('chk-err'); });
            $wireErrChkOn = $Drain($pErrChkOn);
            SAPI::$Middlewares = new Middlewares;

            // R2-S4: queued Connection: keep-alive overridden by Connection: close under H-HSC-34
            [$cQConn, , $resQConn, , $pQConn] = $makeH1("GET /q-conn HTTP/1.1\r\nHost: localhost\r\n\r\n", 55544);
            $resQConn->defer(static function (Response $R): void {
               $R->Header->queue('Connection', 'keep-alive');
               $R->Stream->open('text/plain')->write('q');
            });
            $wireQConn = $Drain($pQConn);

            $SetPressured(false);
            $SetMeminfo($oldMeminfo);

            // R2-S1 / R4-TP3: Single HTTP/2 connection HEAD burst with IDENTICAL HPACK path (populates $H2->memo so
            // Decoder_HTTP2.php:2077 memo fast-path AND :2204 slow-path caps are both killed!)
            $Loop4 = new $LoopClass($ConnHolder);
            $IterLoops[] = $Loop4;
            TCP_Server_CLI::$Event = $Loop4;
            [$cH2HeadCap, $h2HeadCap, , $pH2HeadCap] = $makeH2(55545);
            $h2HeadCapUnwound = 0;
            for ($hs = 0; $hs < 128; $hs++) {
               [, $rsH] = $openH2Stream($cH2HeadCap, $h2HeadCap, 1 + ($hs * 2), '/h2-head-cap', 'HEAD');
               $rsH->defer(static function (Response $R) use (&$h2HeadCapUnwound): void {
                  $R->Stream->open('text/plain');
                  try {
                     $R->sleep(60);
                  }
                  finally {
                     $h2HeadCapUnwound++;
                  }
               });
               if (($hs & 7) === 7) {
                  $Drain($pH2HeadCap);
               }
            }
            $Drain($pH2HeadCap);
            $h2HeadOpenedAt128 = $h2HeadCap->opened;
            $h2HeadDeferredAt128 = $GetDeferred($h2HeadCap);
            $h2HeadMemoPopulated = $GetMemo($h2HeadCap) !== null;
            $h2HeadCleanIdle = $GetIncomplete($h2HeadCap) === 0;
            $frame129 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               257,
               HPACK::encode([
                  [':method', 'HEAD'],
                  [':scheme', 'http'],
                  [':path', '/h2-head-cap'],
                  [':authority', 'localhost'],
               ])
            );
            $h2HeadCap->decode($cH2HeadCap, $frame129, strlen($frame129));
            $h2Head129Rst = -1;
            foreach ($ParseH2($Drain($pH2HeadCap)) as $fr) {
               if ($fr['stream'] === 257 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
                  $h2Head129Rst = (int) (unpack('N', $fr['payload'])[1] ?? -1);
               }
            }
            $cH2HeadCap->close();
            $h2HeadCapCleared = $GetDeferred($h2HeadCap) === 0 && $GetDeferredTotal() === 0;
            $h2HeadCapUnwoundBeforeDestroy = 0;
            $Loop4->defer((int) hrtime(true) + 5_000_000, static function () use (
               $Loop4, &$h2HeadCapUnwound, &$h2HeadCapUnwoundBeforeDestroy
            ): void {
               $h2HeadCapUnwoundBeforeDestroy = $h2HeadCapUnwound;
               $Loop4->destroy();
            });
            $Loop4->loop();
            TCP_Server_CLI::$Event = $Loop;

            // R5-TP2 / R6-TP3 / R7-TP4: Decoder_HTTP2::fail() (isolated with rejected=true so linger() doesn't run disconnect()!)
            // AND direct Decoder_HTTP2::disconnect() clear $Deferred[$this] & $deferredTotal!
            [$cH2Fail, $h2Fail, , $pH2Fail] = $makeH2(55578);
            [, $resH2Fail] = $openH2Stream($cH2Fail, $h2Fail, 1, '/h2-fail-deferred', 'HEAD');
            $resH2Fail->defer(static function (Response $R): void {
               $R->Stream->open('text/plain');
               $R->sleep(60);
            });
            $Drain($pH2Fail);
            $h2FailHadDeferred = $GetDeferred($h2Fail) === 1 && $GetDeferredTotal() === 1;
            $cH2Fail->rejected = true;
            $badSettings = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 1, '');
            $h2Fail->decode($cH2Fail, $badSettings, strlen($badSettings));
            $h2FailCleared = $h2FailHadDeferred
               && $cH2Fail->decoded === $h2Fail
               && $GetDeferred($h2Fail) === 0
               && $GetDeferredTotal() === 0;
            $cH2Fail->close();

            // R7-S1: Pre-open AND post-open sibling `clone $Response` CANNOT bypass single-head on HTTP/1.1 or HTTP/2!
            $DummyProto = new class implements Protocol {
               public function negotiate (Request $Request, array &$fields): int { return 101; }
               public function upgrade (
                  Connection $Connection,
                  Request $Request,
                  #[SensitiveParameter] array $fields,
                  #[SensitiveParameter] string $extra
               ): void {}
            };
            [$cSibH1, , $resSibH1, , $pSibH1] = $makeH1("GET /r7s1-h1 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55590);
            $r7s1H1Guards = [];
            $resSibH1->defer(static function (Response $R) use ($cSibH1, $DummyProto, &$r7s1H1Guards): void {
               $Pre = clone $R;
               $S = $R->Stream->open('text/plain');
               $S->write('body-1');
               $Post = clone $R;
               $r7s1H1Guards['postCommitted'] = $Post->committed === true;
               $Pre->hint('</late.css>; rel=preload');
               $Post->hint('</late2.css>; rel=preload');
               foreach (['preOpen' => fn () => $Pre->Stream->open('text/plain'),
                         'postOpen' => fn () => $Post->Stream->open('text/plain'),
                         'preSseOpen' => fn () => $Pre->SSE->open(),
                         'postSseOpen' => fn () => $Post->SSE->open(),
                         'preSseStream' => fn () => $Pre->SSE->stream(static function (): void {}),
                         'preUpgrade' => fn () => $Pre->upgrade($DummyProto),
                         'preDefer' => fn () => $Pre->defer(static function (Response $C): void { $C->send('SMUGGLED'); }),
                         'postDefer' => fn () => $Post->defer(static function (Response $C): void { $C->send('SMUGGLED2'); }),
                         // R1-F2: all 9 post-head mutators on pre-open sibling clone MUST throw LogicException
                         'preInvoke' => fn () => $Pre(200, [], 'SMUGGLED'),
                         'preAuthenticate' => fn () => $Pre->authenticate(new Basic('realm')),
                         'preAppend' => fn () => $Pre->append('SMUGGLED'),
                         'preRedirect' => fn () => $Pre->redirect('/smuggled'),
                         'preCode' => fn () => $Pre->code(500),
                         'preSend' => fn () => $Pre->send('SMUGGLED'),
                         'preUpload' => fn () => $Pre->upload(__FILE__),
                         'preEnd' => fn () => $Pre->end(),
                         'preViewRender' => fn () => $Pre->View->render('missing'),
               ] as $k => $fn) {
                  $threw = false;
                  try { $fn(); } catch (LogicException) { $threw = true; }
                  $r7s1H1Guards[$k] = $threw;
               }
               // R1-T1(b) / M08: pre-open sibling with queued close:true upload MUST NOT mutate $cSibH1->closeAfterWrite
               $ArmCloseUpload = Closure::bind(static function (Response $Target): void {
                  $Target->stream = true;
                  $Target->files = [['close' => true, 'parts' => []]];
               }, null, Response::class);
               $ArmCloseUpload($Pre);
               $len = null;
               $r7s1H1Guards['preEncode'] = $Pre->encode($cSibH1, $len) === ''
                  && $len === 0
                  && $cSibH1->closeAfterWrite === false;
               $len2 = null;
               $r7s1H1Guards['postEncode'] = $Post->encode($cSibH1, $len2) === '' && $len2 === 0;
               $S->close();
               $threwAfterClose = false;
               try {
                  $Pre->defer(static function (Response $C): void { $C->send('SMUGGLED-AFTER'); });
               }
               catch (LogicException) {
                  $threwAfterClose = true;
               }
               $r7s1H1Guards['preDeferAfterClose'] = $threwAfterClose;
            });
            $wireSibH1 = $Drain($pSibH1);
            $r7s1H1Ok = ! in_array(false, $r7s1H1Guards, true)
               && substr_count($wireSibH1, 'HTTP/1.1 ') === 1
               && str_contains($wireSibH1, '103 Early Hints') === false
               && str_contains($wireSibH1, 'SMUGGLED') === false
               && str_contains($wireSibH1, "6\r\nbody-1\r\n0\r\n\r\n");

            [$cSibH2, $h2Sib, , $pSibH2] = $makeH2(55591);
            [, $resSibH2] = $openH2Stream($cSibH2, $h2Sib, 1, '/r7s1-h2');
            $r7s1H2Guards = [];
            $r7s1H2PeakStreams = 0;
            $resSibH2->defer(static function (Response $R) use (&$r7s1H2Guards, &$r7s1H2PeakStreams): void {
               $Pre = clone $R;
               $W = $R->open(code: 200, headers: ['Content-Type' => 'text/plain']);
               $W->write('h2-body');
               $Post = clone $R;
               $Pre->hint('</h2-late.css>; rel=preload');
               foreach (['preOpen' => fn () => $Pre->open(code: 201),
                         'postOpen' => fn () => $Post->open(code: 201),
                         'preSseOpen' => fn () => $Pre->SSE->open(),
                         'postSseOpen' => fn () => $Post->SSE->open(),
                         'preDefer' => fn () => $Pre->defer(static function (Response $C): void { $C->open(code: 201); }),
                         'postDefer' => fn () => $Post->defer(static function (Response $C): void { $C->open(code: 201); }),
               ] as $k => $fn) {
                  $threw = false;
                  try { $fn(); } catch (LogicException) { $threw = true; }
                  $r7s1H2Guards[$k] = $threw;
               }
               $r7s1H2PeakStreams = Response::$streams;
               $W->close();
            });
            $sibH2Headers = 0;
            foreach ($ParseH2($Drain($pSibH2)) as $fr) {
               if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_HEADERS) {
                  $sibH2Headers++;
               }
            }
            $cSibH2->close();
            $r7s1H2Ok = ! in_array(false, $r7s1H2Guards, true)
               && $sibH2Headers === 1
               && $r7s1H2PeakStreams === 1
               && Response::$streams === 0;

            [$cH2Disc, $h2Disc, , $pH2Disc] = $makeH2(55586);
            [, $resH2Disc] = $openH2Stream($cH2Disc, $h2Disc, 1, '/h2-disc-deferred', 'HEAD');
            $resH2Disc->defer(static function (Response $R): void {
               $R->Stream->open('text/plain');
               $R->sleep(60);
            });
            $Drain($pH2Disc);
            $h2DiscHadDeferred = $GetDeferred($h2Disc) === 1 && $GetDeferredTotal() === 1;
            $h2Disc->disconnect(); // Directly kills Decoder_HTTP2.php:1995-1999 BEFORE Ownership::close($cH2Disc)!
            $h2DiscAfterDirect = $GetDeferred($h2Disc) === 0 && $GetDeferredTotal() === 0;
            $cH2Disc->close();
            $h2DiscCleared = $h2DiscHadDeferred && $h2DiscAfterDirect && $GetDeferredTotal() === 0;

            // R3-S4 / R3-C1: Clean 4,096-window H2 stream close MUST NOT poison incompleteSince or Tier 2(d) reclaimIdle!
            [$cH2Clean, $h2Clean, , $pH2Clean] = $makeH2(55565, initialWindow: 4_096);
            [, $resH2Clean] = $openH2Stream($cH2Clean, $h2Clean, 1, '/h2-clean-park');
            $resH2Clean->defer(static function (Response $R): void {
               $S = $R->Stream->open('text/plain');
               $S->write(str_repeat('C', 2_048));
               $S->close();
            });
            $Drain($pH2Clean);
            $h2CleanParkOk = $h2Clean->opened === 0
               && $GetDeferred($h2Clean) === 0
               && $GetH2ParkClean($h2Clean) === true;
            $cH2Clean->close();

            // R2-C2: Evictions::check() MUST run through Stream::write(), Stream::emit(), SSE::send(), and SSE::ping() under evict: true!
            [$cEv2, $h2Ev2, , $pEv2] = $makeH2(55546);
            $evStreamWrite = false;
            $evStreamEmit = false;
            $evSseSend = false;
            $evSsePing = false;
            $injectRst = static function (int $sid) use ($cEv2, $h2Ev2): void {
               $rst = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $sid, pack('N', Errors::Cancel->value));
               $h2Ev2->decode($cEv2, $rst, strlen($rst));
            };
            [, $resEvW] = $openH2Stream($cEv2, $h2Ev2, 1, '/ev-write');
            $resEvW->defer(static function (Response $R) use ($injectRst, &$evStreamWrite): void {
               $S = $R->Stream->open('text/plain');
               $injectRst(1);
               try { $S->write('x'); } catch (Eviction) { $evStreamWrite = true; }
            }, evict: true);
            [, $resEvE] = $openH2Stream($cEv2, $h2Ev2, 3, '/ev-emit');
            $resEvE->defer(static function (Response $R) use ($injectRst, &$evStreamEmit): void {
               $S = $R->Stream->open(Stream::NDJSON);
               $injectRst(3);
               try { $S->emit(['k' => 1]); } catch (Eviction) { $evStreamEmit = true; }
            }, evict: true);
            [, $resEvS] = $openH2Stream($cEv2, $h2Ev2, 5, '/ev-sse-send');
            $resEvS->defer(static function (Response $R) use ($injectRst, &$evSseSend): void {
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S) use ($injectRst, &$evSseSend): void {
                  $injectRst(5);
                  try { $S->send('ev'); } catch (Eviction) { $evSseSend = true; }
               });
            }, evict: true);
            [, $resEvP] = $openH2Stream($cEv2, $h2Ev2, 7, '/ev-sse-ping');
            $resEvP->defer(static function (Response $R) use ($injectRst, &$evSsePing): void {
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S) use ($injectRst, &$evSsePing): void {
                  $injectRst(7);
                  try { $S->ping('hi'); } catch (Eviction) { $evSsePing = true; }
               });
            }, evict: true);
            $cEv2->close();

            // TP-6 + R1-S9 + R1-C9 + R2-S3/R2-C3 + R2-C5 + R2-TP5:
            // stacked 2-boundary Recovering (null AND throwing), success/error Sealing (clean + throwing + no double outer seal + post-seal admit Refusal)
            $outerCalls = 0;
            $OuterB = new class ($outerCalls) implements Recovering {
               public int $calls;
               public function __construct (int &$calls) { $this->calls = &$calls; }
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
               {
                  $this->calls++;
                  return $Response->code(500)->send('outer-ran');
               }
            };
            $InnerNull = new class implements Recovering {
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
               {
                  $Response->Stream->open('text/plain')->write('inner-null');
                  return null; // committed on $Response, returned null -> MUST auto-close and NOT call outer!
               }
            };
            $StackMws = new Middlewares;
            $StackMws->append($OuterB)->append($InnerNull);
            SAPI::$Middlewares = $StackMws;
            [$cStk, , $resStk, $sStk, $pStk] = $makeH1("GET /stacked-null HTTP/1.1\r\nHost: localhost\r\n\r\n", 55517);
            $resStk->defer(static function (): void {
               throw new RuntimeException('boom');
            });
            $wireStk = $Drain($pStk);
            $outerAfterNull = $outerCalls;

            // Stacked 2-boundary Recovering where inner commits stream and THROWS -> outer MUST NOT run and no 0\r\n\r\n!
            $InnerThrow = new class implements Recovering {
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
               {
                  $Response->Stream->open('text/plain')->write('inner-throw');
                  throw new RuntimeException('inner-mid-boom');
               }
            };
            $StackThrowMws = new Middlewares;
            $StackThrowMws->append($OuterB)->append($InnerThrow);
            SAPI::$Middlewares = $StackThrowMws;
            [$cStkT, , $resStkT, , $pStkT] = $makeH1("GET /stacked-throw HTTP/1.1\r\nHost: localhost\r\n\r\n", 55547);
            $resStkT->defer(static function (): void {
               throw new RuntimeException('boom-2');
            });
            $wireStkT = $Drain($pStkT);
            $outerAfterThrow = $outerCalls;

            // Success-path AND error-path Sealing opening stream (clean -> 0\r\n\r\n + outer Seal runs ONCE, R2-C5!)
            $outerSealRuns = 0;
            $OuterSealCount = new class ($outerSealRuns) implements Middleware, Sealing {
               public int $runs;
               public function __construct (int &$runs) { $this->runs = &$runs; }
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void { $this->runs++; }
            };
            $SealOpen = new class implements Middleware, Sealing {
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  $WPI = WPI;
                  if ($WPI->Response->committed === false && $WPI->Response->opening === false) {
                     $WPI->Response->Stream->open('text/plain')->write('seal-stream');
                  }
               }
            };
            $SealMws = new Middlewares;
            $SealMws->append($OuterSealCount)->append($SealOpen);
            SAPI::$Middlewares = $SealMws;
            [$cSlOk, , $resSlOk, , $pSlOk] = $makeH1("GET /seal-ok HTTP/1.1\r\nHost: localhost\r\n\r\n", 55548);
            $resSlOk->defer(static function (Response $R): void {
               $R->code(200);
            });
            $wireSlOk = $Drain($pSlOk);
            $outerSealRunsOk = $outerSealRuns;

            [$cSlErr, , $resSlErr, $sSlErr, $pSlErr] = $makeH1("GET /seal-err HTTP/1.1\r\nHost: localhost\r\n\r\n", 55518);
            $resSlErr->defer(static function (): void {
               throw new RuntimeException('err-into-seal');
            });
            $wireSlErr = $Drain($pSlErr);

            // R2-S3 / R2-C3: Error-path Sealing committing stream and THROWING -> MUST abort (no 0\r\n\r\n, conn closed, Exchange=null)!
            $SealErrThrow = new class implements Middleware, Sealing {
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  $WPI = WPI;
                  if ($WPI->Response->committed === false && $WPI->Response->opening === false) {
                     $WPI->Response->Stream->open('text/plain')->write('seal-abort');
                     throw new RuntimeException('seal-mid-boom');
                  }
               }
            };
            $SealThrowMws = new Middlewares;
            $SealThrowMws->prepend($SealErrThrow);
            SAPI::$Middlewares = $SealThrowMws;
            [$cSlAb, $rSlAb, $resSlAb, , $pSlAb] = $makeH1("GET /seal-err-throw HTTP/1.1\r\nHost: localhost\r\n\r\n", 55549);
            $ExSlAb = Exchange::open($rSlAb);
            $slAbCode = -1;
            $ExSlAb->observe(static function (Exchange $E, null|int $code) use (&$slAbCode): void {
               $slAbCode = $code;
            });
            $resSlAb->defer(static function (): void {
               throw new RuntimeException('err-into-seal-throw');
            });
            $wireSlAb = $Drain($pSlAb);
            $slAbClosed = $cSlAb->status > Connections::STATUS_ESTABLISHED;

            // R2-TP5: Post-seal admit() Refusal when Sealing fills maxStreams = 1 while Response::open() is sealing
            Response::$maxStreams = 1;
            $SealFillCap = new class ($makeH2, $openH2Stream) implements Middleware, Sealing {
               private Closure $MakeH2;
               private Closure $OpenH2;
               public null|Connection $HoldConn = null;
               public function __construct (Closure $MakeH2, Closure $OpenH2)
               {
                  $this->MakeH2 = $MakeH2;
                  $this->OpenH2 = $OpenH2;
               }
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  if ($this->HoldConn !== null) {
                     return;
                  }
                  [$cHold, $h2Hold] = ($this->MakeH2)(55550);
                  $this->HoldConn = $cHold;
                  [, $resHold] = ($this->OpenH2)($cHold, $h2Hold, 1, '/cap-race');
                  $resHold->defer(static function (Response $R): void {
                     $R->Stream->open('text/plain');
                     $R->sleep(60);
                  });
               }
            };
            $SealCapMws = new Middlewares;
            $SealCapMws->prepend($SealFillCap);
            SAPI::$Middlewares = $SealCapMws;
            [$cPostSealCap, , $resPostSealCap, , $pPostSealCap] = $makeH1("GET /post-seal-cap HTTP/1.1\r\nHost: localhost\r\n\r\n", 55551);
            $postSealRefused = false;
            $resPostSealCap->defer(static function (Response $R) use (&$postSealRefused): void {
               try {
                  $R->Stream->open('text/plain');
               }
               catch (Refusal) {
                  $postSealRefused = true;
                  $R->code(503)->send('post-seal-503');
               }
            });
            $SealFillCap->HoldConn?->close();
            Response::$maxStreams = 2_048;
            SAPI::$Middlewares = new Middlewares;

            // Raw::encode() backstop after flipping public $chunked=false, __invoke() after open(), fresh Response(500) on H2 $Stream->responded
            [$cInv, , $resInv, $sInv, $pInv] = $makeH1("GET /inv-guard HTTP/1.1\r\nHost: localhost\r\n\r\n", 55519);
            $invokeThrew = false;
            $rawChunkFalseEmpty = false;
            $resInv->defer(static function (Response $R) use (&$invokeThrew, &$rawChunkFalseEmpty, $cInv): void {
               $R->Stream->open('text/plain')->write('ok');
               try {
                  $R(200, [], 'mutated');
               }
               catch (LogicException) {
                  $invokeThrew = true;
               }
               $R->chunked = false;
               $l = null;
               $rawChunkFalseEmpty = $R->encode($cInv, $l) === '' && $l === 0;
            });

            [$cH2Fresh, $h2Fresh, $sH2Fresh, $pH2Fresh] = $makeH2(55520);
            [, $resH2Fresh] = $openH2Stream($cH2Fresh, $h2Fresh, 1, '/h2-fresh-backstop');
            $h2FreshEmpty = false;
            $resH2Fresh->defer(static function (Response $R, Request $Snap) use (&$h2FreshEmpty, $cH2Fresh): void {
               $R->Stream->open('text/plain')->write('h2-first');
               $l = null;
               $h2FreshEmpty = Encoder_HTTP2::frame(new Response(code: 500), 500, $Snap, [], $cH2Fresh, $l) === '' && $l === 0;
            });
            $cH2Fresh->close();

            // TP-9: 8 KiB HTTP/1.1 custom header retained in Shares::Inbound after Stream::open(), and idempotent 2nd relax() === 0
            $padHdr = str_repeat('H', 8_192);
            [$cHdr, , $resHdr, $sHdr, $pHdr] = $makeH1("GET /big-hdr HTTP/1.1\r\nHost: localhost\r\nX-Pad: {$padHdr}\r\n\r\n", 55521);
            $hdrAfterRelax = 0;
            $secondRelax = -1;
            $resHdr->defer(static function (Response $R, Request $Snap) use (&$hdrAfterRelax, &$secondRelax): void {
               $R->Stream->open('text/plain');
               $hdrAfterRelax = Buffers::measure(Shares::Inbound);
               $secondRelax = $Snap->relax();
               $R->Stream->close();
            });

            // TP-12 + R1-S3 + R1-S4: RSRC-21 singleton isolation, throwing Tick/Close restore, deferred POST body scrubbed, SSE::stream Request released
            [$cR3a, $rR3a, $resR3a, $sR3a, $pR3a] = $makeH1("GET /r21-iso/a HTTP/1.1\r\nHost: localhost\r\n\r\n", 55522);
            HTTP_Server_CLI::$Response = $resR3a;
            $tickSawSecret = true;
            $sseIso = $resR3a->SSE;
            $sseIso->heartbeat = 0;
            $sseIso->open(
               Tick: static function () use (&$tickSawSecret): void {
                  $tickSawSecret = str_contains(WPI->Response->Body->raw, 'SECRET-BOB')
                     || str_contains(WPI->Response->Header->get('Set-Cookie'), 'BOB');
                  throw new RuntimeException('tick-boom');
               },
               interval: 1,
               Close: static function (): void {
                  throw new RuntimeException('close-boom');
               }
            );
            // Reuse worker singleton Response for Tenant B with sensitive Body & Set-Cookie
            [$cR3b, $rR3b, , $sR3b, $pR3b] = $makeH1("GET /r21-iso/b HTTP/1.1\r\nHost: localhost\r\n\r\n", 55523);
            $resR3a->reset($cR3b, $rR3b);
            $resR3a->Header->set('Set-Cookie', 'sid=BOB_PRIVATE');
            $resR3a->Body->raw = '{"apiKey":"SECRET-BOB"}';
            HTTP_Server_CLI::$Response = $resR3a;
            $WPI->Request = $rR3b;
            $WPI->Response = $resR3a;
            $FireTick($sseIso);
            $restoredAfterThrowTick = WPI->Request === $rR3b && WPI->Response === $resR3a;
            $sseIso->close();
            $restoredAfterThrowClose = WPI->Request === $rR3b && WPI->Response === $resR3a;

            // R1-S4: Deferred POST body scrubbed on SSE::open() while URI/Auth stay intact
            $bigPost = str_repeat('Q', 131_072);
            [$cScrub, , $resScrub, $sScrub, $pScrub] = $makeH1("POST /sse-scrub HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer keep-me\r\nContent-Length: 131072\r\n\r\n{$bigPost}", 55524);
            $scrubBodyLen = -1;
            $scrubAuth = '';
            $sseScrub = null;
            $resScrub->defer(static function (Response $R) use (&$scrubBodyLen, &$scrubAuth, &$sseScrub): void {
               $sseScrub = $R->SSE;
               $sseScrub->heartbeat = 0;
               $sseScrub->open(Tick: static function () use (&$scrubBodyLen, &$scrubAuth): void {
                  $scrubBodyLen = strlen(WPI->Request->Body->raw);
                  $scrubAuth = WPI->Request->headers['authorization'] ?? '';
               }, interval: 10);
            });
            $FireTick($sseScrub);
            $sseScrub->close();
            $sseScrub = null;

            // R2-TP5: SSE::stream() & SSE::open()+close() release $Request (WeakReference) AND live SSE::$closed hook on peer drop
            [$cSseRel, , $resSseRel] = $makeH1("GET /sse-rel HTTP/1.1\r\nHost: localhost\r\n\r\n", 55552);
            $sseStreamSnapRef = null;
            $sseStreamHeld = null;
            $sseLiveClosedOnDrop = false;
            $resSseRel->defer(static function (Response $R, Request $Snap) use (
               $cSseRel, &$sseStreamSnapRef, &$sseStreamHeld, &$sseLiveClosedOnDrop
            ): void {
               $sseStreamSnapRef = WeakReference::create($Snap);
               $sseStreamHeld = $R->SSE;
               $R->SSE->heartbeat = 0;
               $R->SSE->stream(static function (SSE $S) use ($cSseRel, &$sseLiveClosedOnDrop): void {
                  $cSseRel->close();
                  $sseLiveClosedOnDrop = $S->closed === true;
               });
            });
            gc_collect_cycles();
            $sseStreamSnapFreed = $sseStreamSnapRef->get() === null;
            $sseStreamHeld = null;

            [$cSseOpenRel, , $resSseOpenRel] = $makeH1("GET /sse-open-rel HTTP/1.1\r\nHost: localhost\r\n\r\n", 55553);
            $sseOpenSnapRef = null;
            $sseOpenHeld = null;
            $resSseOpenRel->defer(static function (Response $R, Request $Snap) use (&$sseOpenSnapRef, &$sseOpenHeld): void {
               $sseOpenSnapRef = WeakReference::create($Snap);
               $sseOpenHeld = $R->SSE;
               $R->SSE->heartbeat = 0;
               $R->SSE->open();
            });
            $sseOpenHeld->close();
            gc_collect_cycles();
            $sseOpenSnapFreed = $sseOpenSnapRef->get() === null;
            $sseOpenHeld = null;

            // TP-13 + R1-S6 + R1-C2 + R1-C5 + R2-S2/R2-C4/R2-TP4: Stream::open() validation (empty/whitespace/C0/DEL/dup case Content-Type/explicit override/queued empty Content-Type/default octet-stream)
            [$cSt1, , $resSt1, $sSt1, $pSt1] = $makeH1("GET /st-201 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55525);
            $stBadTypeThrew = false;
            $stEmptyTypeThrew = false;
            $stDelTypeThrew = false;
            $stWsTypeThrew = false;
            $stHdrEmptyThrew = false;
            $stDupEmptyThrew = false;
            $stDupCrlfThrew = false;
            $stCrlfKeyOverrideThrew = false;
            $stCrlfKeyEmptyThrew = false;
            $st204Threw = false;
            $stPartialThrew = false;
            $stBadIdleThrew = false;
            $stNegIdleThrew = false;
            $stRefRes = null;
            $stHeld = null;
            $resSt1->defer(static function (Response $R) use (
               &$stBadTypeThrew, &$stEmptyTypeThrew, &$stDelTypeThrew, &$stWsTypeThrew,
               &$stHdrEmptyThrew, &$stDupEmptyThrew, &$stDupCrlfThrew,
               &$stCrlfKeyOverrideThrew, &$stCrlfKeyEmptyThrew,
               &$st204Threw, &$stPartialThrew, &$stBadIdleThrew, &$stNegIdleThrew, &$stRefRes, &$stHeld
            ): void {
               try { $R->Stream->open("application/octet-stream\x00"); } catch (InvalidArgumentException) { $stBadTypeThrew = true; }
               try { $R->Stream->open(''); } catch (InvalidArgumentException) { $stEmptyTypeThrew = true; }
               try { $R->Stream->open("text/plain\x7F"); } catch (InvalidArgumentException) { $stDelTypeThrew = true; }
               try { $R->Stream->open('   '); } catch (InvalidArgumentException) { $stWsTypeThrew = true; }
               try { $R->Stream->open(headers: ['content-type' => '']); } catch (InvalidArgumentException) { $stHdrEmptyThrew = true; }
               try { $R->Stream->open(headers: ['Content-Type' => 'text/plain', 'content-type' => '']); } catch (InvalidArgumentException) { $stDupEmptyThrew = true; }
               try { $R->Stream->open(headers: ['Content-Type' => 'text/plain', 'content-type' => "text/html\r\nX-Bad: 1"]); } catch (InvalidArgumentException) { $stDupCrlfThrew = true; }
               try { $R->Stream->open('application/json', headers: ["Content-Type\r\n" => 'text/html']); } catch (InvalidArgumentException) { $stCrlfKeyOverrideThrew = true; }
               try { $R->Stream->open(headers: ["content-type\n" => '']); } catch (InvalidArgumentException) { $stCrlfKeyEmptyThrew = true; }
               try { $R->Stream->open('text/plain', idleTimeout: NAN); } catch (InvalidArgumentException) { $stBadIdleThrew = true; }
               try { $R->Stream->open('text/plain', idleTimeout: -1); } catch (InvalidArgumentException) { $stNegIdleThrew = true; }
               $R->code(204);
               try {
                  $R->Stream->emit(['x' => 1]);
               }
               catch (LogicException) {
                  $st204Threw = true;
               }
               $R->code(201);
               $R->Header->set('Content-Type', 'application/x-ndjson; charset=utf-8');
               try {
                  $R->Stream->emit(["bad" => "\xB1\x31"], JSON_PARTIAL_OUTPUT_ON_ERROR);
               }
               catch (JsonException) {
                  $stPartialThrew = true;
               }
               $R->Stream->emit(['url' => 'a/b'], JSON_UNESCAPED_SLASHES);
               $stRefRes = WeakReference::create($R);
               $stHeld = $R->Stream;
            });
            $wireSt1 = $Drain($pSt1);
            $stClosedAfterClean = $stHeld->closed === true;
            $stResFreed = $stRefRes->get() === null;
            $stHeld = null;

            // Bare Stream::open() -> default application/octet-stream + live Stream::$closed hook on peer drop
            [$cSt2, , $resSt2, $sSt2, $pSt2] = $makeH1("GET /st-live-close HTTP/1.1\r\nHost: localhost\r\n\r\n", 55526);
            $stClosedOnPeerDrop = false;
            $resSt2->defer(static function (Response $R) use ($cSt2, &$stClosedOnPeerDrop): void {
               $S = $R->Stream->open();
               $S->write('bin');
               $cSt2->close();
               $stClosedOnPeerDrop = $S->closed === true;
            });
            $wireSt2 = $Drain($pSt2);

            // R2-S2: explicit $type overrides headers['content-type'], and pre-queued empty Content-Type replaced by application/octet-stream
            [$cSt3, , $resSt3, , $pSt3] = $makeH1("GET /st-override HTTP/1.1\r\nHost: localhost\r\n\r\n", 55554);
            $resSt3->defer(static function (Response $R): void {
               $R->Stream->open('application/json', headers: ['content-type' => 'text/html'])->write('{}');
            });
            $wireSt3 = $Drain($pSt3);

            [$cSt4, , $resSt4, , $pSt4] = $makeH1("GET /st-q-empty HTTP/1.1\r\nHost: localhost\r\n\r\n", 55555);
            $resSt4->defer(static function (Response $R): void {
               $R->Header->queue('Content-Type', '');
               $R->Stream->open()->write('q');
            });
            $wireSt4 = $Drain($pSt4);

            // R3-TP4: Stream::open(headers: ['Content-Type' => 'text/csv']) with $type = null preserves text/csv!
            [$cSt5, , $resSt5, , $pSt5] = $makeH1("GET /st-hdr-csv HTTP/1.1\r\nHost: localhost\r\n\r\n", 55566);
            $resSt5->defer(static function (Response $R): void {
               $R->Stream->open(headers: ['Content-Type' => 'text/csv'])->write('a,b');
            });
            $wireSt5 = $Drain($pSt5);

            [$cPostClose, $rPostClose, $resPostClose, $sPostClose, $pPostClose] = $makeH1("GET /post-close-ex HTTP/1.1\r\nHost: localhost\r\n\r\n", 55527);
            $ExPostClose = Exchange::open($rPostClose);
            $exCode = -1;
            $ExPostClose->observe(static function (Exchange $E, null|int $code) use (&$exCode): void {
               $exCode = $code ?? 0;
            });
            $resPostClose->defer(static function (Response $R): void {
               $S = $R->Stream->open('text/plain');
               $S->write('done-before-throw');
               $S->close();
               $S->close(); // idempotent 2nd close
               throw new RuntimeException('post-close-cleanup-boom');
            });

            yield assert(
               assertion: $hbTimedOut === true
                  && str_contains($wireHb, ":\n\n")
                  && str_contains($wireHb, "0\r\n\r\n") === false
                  && $preArmSurvived === true
                  && str_contains($wirePreArm, 'survived-1s')
                  && str_contains($wirePreArm, "0\r\n\r\n")
                  && $RecWalk->survived === true
                  && str_contains($wireWalk, 'walk-end')
                  && str_contains($wireWalk, "0\r\n\r\n")
                  && $headTimedOut === true
                  && $headFallbackTimedOut === true
                  && $headDiscSyncOk === true
                  && $headKaSyncOk === true
                  && $headClSyncOk === true
                  && $postDetachOk === true
                  && $relayKeepPre === true
                  && $relayKeepMid === true
                  && $relayKeepCleaned === true
                  && $abortInboundPre >= 0 && $abortInboundPre < 65_536
                  && $abortInboundMid >= 65_536
                  && $abortInboundAfter === 0
                  && $abortLoopHardKilledEarly === true
                  && $abortLoopFinally === true
                  && $abortLoopCount < 3
                  && $r4s1InboundMid >= 196_608
                  && $r4s1AllHardKilled === true
                  && $r4s1InboundAfter === 0
                  && $confineExhaustedOk === true
                  && $r5c2Ok === true
                  && $r5s1PulseSurvived === true
                  && $r6s1Win1Survived === true
                  && $r6s1PerConnSurvived === true
                  && $r7tp2PartialSkipped === true
                  && $r7tp2BusySkipped === true
                  && $r5s1PulseRecovered === true
                  && $extAbConfinedOnAbort === true
                  && $extAbHardKilled === true
                  && $r6c1Ok === true
                  && $r6s2CappedOk === true
                  && $r6s2ZeroOk === true
                  && $r7tp5CustomOk === true
                  && $r7s1H1Ok === true
                  && $r7s1H2Ok === true
                  && $caughtFirstTo === true
                  && $caughtSecondTo === true
                  && $postCloseReArmTo === true
                  && str_starts_with($wirePoison1, 'HTTP/1.1 200 OK')
                  && stripos($wirePoison1, 'Content-Type: text/plain') !== false
                  && $poisonTimersAfter === $poisonTimersBefore
                  && $poisonReq2Clean === true
                  && str_contains($wirePoison2, 'req2-clean')
                  && $bpToFinished === true
                  && $pulseSkipped === true
                  && $bpHasRst === false
                  && $bpEnd === true
                  && $pipeHeldBeforeWake === true
                  && $pipeReached869 === true
                  && $pipeSecondRan === false
                  && substr_count($wirePipe, 'HTTP/1.1 ') === 1
                  && stripos($wirePipe, 'Connection: close') !== false
                  && str_contains($wirePipe, "0\r\n\r\n")
                  && $pipeEOF === true
                  && $streamsInCbClose === [1, 0]
                  && $streamsInCbAbort === [1, 0]
                  && $sseExplicitAfterSend === false
                  && substr_count($wireEx, "0\r\n\r\n") === 1
                  && str_contains($wireAb, 'abort-me')
                  && str_contains($wireAb, "0\r\n\r\n") === false
                  && $sseDefHbCleaned === true
                  && $sseBigHbOk === true
                  && str_contains($wireBigHb, 'big-hb-ok')
                  && $sseMaskCcOk === true
                  && $cfgAdopted1 === true
                  && $cfgAdopted0 === true
                  && $ccAfterRefusal === 'private, no-store'
                  && $headAtCapOk === true
                  && $sseToRst === Errors::EnhanceYourCalm->value
                  && stripos($wireNmGet, 'Connection: close') === false
                  && stripos($wireNmHead, 'Connection: close') !== false
                  && stripos($wireDefChkOff, 'Connection: close') === false
                  && stripos($wireErrChkOff, 'Connection: close') === false
                  && stripos($wireDefChkOn, 'Connection: close') !== false
                  && stripos($wireErrChkOn, 'Connection: close') !== false
                  && stripos($wireQConn, 'Connection: close') !== false
                  && stripos($wireQConn, 'Connection: keep-alive') === false
                  && $h2HeadOpenedAt128 === 0
                  && $h2HeadDeferredAt128 === 128
                  && $h2HeadMemoPopulated === true
                  && $h2HeadCleanIdle === true
                  && $h2Head129Rst === Errors::RefusedStream->value
                  && $h2HeadCapCleared === true
                  && $h2HeadCapUnwoundBeforeDestroy === 128
                  && $h2FailCleared === true
                  && $h2DiscCleared === true
                  && $h2CleanParkOk === true
                  && $evStreamWrite === true
                  && $evStreamEmit === true
                  && $evSseSend === true
                  && $evSsePing === true
                  && $outerAfterNull === 0
                  && substr_count($wireStk, 'HTTP/1.1 ') === 1
                  && str_contains($wireStk, "a\r\ninner-null\r\n0\r\n\r\n")
                  && $outerAfterThrow === 0
                  && substr_count($wireStkT, 'HTTP/1.1 ') === 1
                  && str_contains($wireStkT, 'inner-throw')
                  && str_contains($wireStkT, "0\r\n\r\n") === false
                  && substr_count($wireSlOk, 'HTTP/1.1 ') === 1
                  && str_contains($wireSlOk, 'seal-stream')
                  && str_contains($wireSlOk, "0\r\n\r\n")
                  && $outerSealRunsOk === 1
                  && substr_count($wireSlErr, 'HTTP/1.1 ') === 1
                  && str_contains($wireSlErr, 'seal-stream')
                  && str_contains($wireSlErr, "0\r\n\r\n")
                  && substr_count($wireSlAb, 'HTTP/1.1 ') === 1
                  && str_contains($wireSlAb, 'seal-abort')
                  && str_contains($wireSlAb, "0\r\n\r\n") === false
                  && $slAbClosed === true
                  && $slAbCode === null
                  && $postSealRefused === true
                  && $invokeThrew === true
                  && $rawChunkFalseEmpty === true
                  && $h2FreshEmpty === true
                  && $hdrAfterRelax >= Buffers::weigh(8_192)
                  && $secondRelax === 0
                  && $tickSawSecret === false
                  && $restoredAfterThrowTick === true
                  && $restoredAfterThrowClose === true
                  && $scrubBodyLen === 0
                  && $scrubAuth === 'Bearer keep-me'
                  && $sseStreamSnapFreed === true
                  && $sseLiveClosedOnDrop === true
                  && $sseOpenSnapFreed === true
                  && $stBadTypeThrew === true
                  && $stEmptyTypeThrew === true
                  && $stDelTypeThrew === true
                  && $stWsTypeThrew === true
                  && $stHdrEmptyThrew === true
                  && $stDupEmptyThrew === true
                  && $stDupCrlfThrew === true
                  && $stCrlfKeyOverrideThrew === true
                  && $stCrlfKeyEmptyThrew === true
                  && $stBadIdleThrew === true
                  && $stNegIdleThrew === true
                  && $st204Threw === true
                  && $stPartialThrew === true
                  && str_starts_with($wireSt1, 'HTTP/1.1 201 ')
                  && stripos($wireSt1, 'Content-Type: application/x-ndjson; charset=utf-8') !== false
                  && str_contains($wireSt1, '{"url":"a/b"}')
                  && $stClosedAfterClean === true
                  && $stResFreed === true
                  && $stClosedOnPeerDrop === true
                  && stripos($wireSt2, "Content-Type: application/octet-stream\r\n") !== false
                  && stripos($wireSt3, "Content-Type: application/json\r\n") !== false
                  && stripos($wireSt3, 'text/html') === false
                  && stripos($wireSt4, "Content-Type: application/octet-stream\r\n") !== false
                  && stripos($wireSt4, "Content-Type: \r\n") === false
                  && stripos($wireSt5, "Content-Type: text/csv\r\n") !== false
                  && $exCode === 200
                  && Response::$streams === 0,
               description: "({$loopName}) Round 1-6 regression & coverage pins (HEAD/post-close/post-abort H1+H2 deferred slots & backlog handoff, H2 clean park, post-stream confinement & Evictions::grace detached cap, Writer::expire Timeout under tight Inbound, optional pulse transport/per-conn guards, pooled-Fiber Deadline isolation, Evictions::check, Sealing abort/no-double-seal, backpressured H-HSC-34 pipeline, Stream Content-Type & CR/LF header names, RSRC-21/SSE lifecycle)"
            );

            // =================================================================
            // (8) Orchestrator Review Round 1 Fixes & Mutation-Proof Pins
            //     (R1-F1, R1-F2, R1-F3, R1-F4, R1-T1, R1-T2, R1-L1, R1-L2)
            // =================================================================

            // (8a) R1-F1: Post-HEAD deferred Fibers enter Response::confine() non-catchable
            //      hard-cancel WITHOUT double-charging Shares::Inbound, releasing H1 Connection: close
            //      socket (EOF) and H2 Decoder_HTTP2::$Deferred slot (stream 3 accepted)!
            Buffers::reset();
            $LoopR1F1 = new $LoopClass($ConnHolder);
            $IterLoops[] = $LoopR1F1;
            TCP_Server_CLI::$Event = $LoopR1F1;
            Decoder_HTTP2::$streams = 1;
            try {
               [$cF1H1, , $resF1H1, , $pF1H1] = $makeH1("HEAD /r1f1-h1 HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 55601);
               $f1H1To = 0;
               $f1H1Fin = false;
               $resF1H1->defer(static function (Response $R) use (&$f1H1To, &$f1H1Fin): void {
                  $R->Stream->open('text/plain');
                  try {
                     while (true) {
                        try {
                           $R->sleep(1.0);
                        }
                        catch (Timeout) {
                           $f1H1To++;
                        }
                     }
                  }
                  finally {
                     $f1H1Fin = true;
                  }
               }, timeout: 0.08);
               $f1H1InboundMid = Buffers::measure(Shares::Inbound);

               [$cF1H2, $h2F1, , $pF1H2] = $makeH2(55602);
               [, $resF1H2] = $openH2Stream($cF1H2, $h2F1, 1, '/r1f1-h2', 'HEAD');
               $f1H2To = 0;
               $f1H2Fin = false;
               $resF1H2->defer(static function (Response $R) use (&$f1H2To, &$f1H2Fin): void {
                  $R->Stream->open('text/plain');
                  try {
                     while (true) {
                        try {
                           $R->sleep(1.0);
                        }
                        catch (Timeout) {
                           $f1H2To++;
                        }
                     }
                  }
                  finally {
                     $f1H2Fin = true;
                  }
               }, timeout: 0.08);
               $f1H2DeferredMid = $GetDeferred($h2F1);
               $f1CombinedInboundMid = Buffers::measure(Shares::Inbound);

               $f1H1Ok = false;
               $f1H2Ok = false;
               $f1InboundAfter = -1;
               $LoopR1F1->defer((int) hrtime(true) + 220_000_000, static function () use (
                  $cF1H1, $pF1H1, $cF1H2, $h2F1, $pF1H2, $Drain, $ParseH2, $openH2Stream,
                  $GetDeferred, $GetDeferredTotal,
                  &$f1H1To, &$f1H1Fin, &$f1H2To, &$f1H2Fin,
                  &$f1H1Ok, &$f1H2Ok, &$f1InboundAfter
               ): void {
                  $wireF1H1 = $Drain($pF1H1);
                  $f1H1Ok = $f1H1Fin === true
                     && $f1H1To >= 1
                     && $f1H1To < 3
                     && str_starts_with($wireF1H1, 'HTTP/1.1 200 ')
                     && (feof($pF1H1) || $cF1H1->status > Connections::STATUS_ESTABLISHED);

                  $Drain($pF1H2);
                  $deferredCleared = $GetDeferred($h2F1) === 0 && $GetDeferredTotal() === 0;
                  $openH2Stream($cF1H2, $h2F1, 3, '/r1f1-h2-s3', 'GET');
                  $s3Refused = false;
                  foreach ($ParseH2($Drain($pF1H2)) as $fr) {
                     if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_RST_STREAM) {
                        $s3Refused = true;
                     }
                  }
                  $f1H2Ok = $f1H2Fin === true
                     && $f1H2To >= 1
                     && $f1H2To < 3
                     && $deferredCleared === true
                     && $s3Refused === false
                     && isSet($h2F1->Streams[3]);
                  $cF1H2->close();
                  $f1InboundAfter = Buffers::measure(Shares::Inbound);
               });
               $LoopR1F1->defer((int) hrtime(true) + 260_000_000, static function () use ($LoopR1F1): void {
                  $LoopR1F1->destroy();
               });
               $LoopR1F1->loop();
            }
            finally {
               Decoder_HTTP2::$streams = $oldH2Streams;
               TCP_Server_CLI::$Event = $Loop;
            }
            $r1f1Ok = $f1H1InboundMid > 0
               && $f1H1InboundMid < 65_536
               && $f1H2DeferredMid === 1
               && $f1CombinedInboundMid < 65_536
               && $f1H1Ok === true
               && $f1H2Ok === true
               && $f1InboundAfter === 0
               && Response::$streams === 0;

            // (8b) R1-F3: Post-seal H-HSC-8 Refusal AND throwing Sealing rollback for BOTH
            //      SSE::stream() AND Stream::emit() restore headers/status/body cleanly for 503 JSON fallback!
            Response::$maxStreams = 1;
            $SealFillF3 = new class ($makeH2, $openH2Stream) implements Middleware, Sealing {
               private Closure $MakeH2;
               private Closure $OpenH2;
               public null|Connection $HoldConn = null;
               public function __construct (Closure $MakeH2, Closure $OpenH2)
               {
                  $this->MakeH2 = $MakeH2;
                  $this->OpenH2 = $OpenH2;
               }
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  if ($this->HoldConn !== null) {
                     return;
                  }
                  [$cHold, $h2Hold] = ($this->MakeH2)(55603);
                  $this->HoldConn = $cHold;
                  [, $resHold] = ($this->OpenH2)($cHold, $h2Hold, 1, '/r1f3-hold');
                  $resHold->defer(static function (Response $R): void {
                     $R->Stream->open('text/plain');
                     $R->sleep(60);
                  });
               }
            };
            $F3RefMws = new Middlewares;
            $F3RefMws->prepend($SealFillF3);
            SAPI::$Middlewares = $F3RefMws;
            [$cF3Ref, , $resF3Ref, , $pF3Ref] = $makeH1("GET /r1f3-sse-refusal HTTP/1.1\r\nHost: localhost\r\n\r\n", 55604);
            $f3RefSnapshotOk = false;
            $resF3Ref->defer(static function (Response $R) use (&$f3RefSnapshotOk): void {
               $R->Header->set('Cache-Control', 'private, max-age=60');
               $R->Header->set('X-Pre', 'keep');
               $R->Body->raw = 'seed-f3';
               try {
                  $R->SSE->stream(static function (): void {});
               }
               catch (Refusal) {
                  $f3RefSnapshotOk = $R->code === 200
                     && $R->Header->get('Cache-Control') === 'private, max-age=60'
                     && $R->Header->get('X-Pre') === 'keep'
                     && $R->Header->get('X-Accel-Buffering') === ''
                     && $R->Header->get('Content-Type') === ''
                     && $R->Body->raw === 'seed-f3';
                  $R->code(503)->JSON->send(['error' => 'sse-refused']);
               }
            });
            $wireF3Ref = $Drain($pF3Ref);
            $SealFillF3->HoldConn?->close();
            Response::$maxStreams = 2_048;

            $SealThrowOnce = new class implements Middleware, Sealing {
               public bool $armed = true;
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  if ($this->armed) {
                     $this->armed = false;
                     throw new RuntimeException('seal-rollback-boom');
                  }
               }
            };
            $F3ThrowMws = new Middlewares;
            $F3ThrowMws->prepend($SealThrowOnce);
            SAPI::$Middlewares = $F3ThrowMws;

            [$cF3Sse, , $resF3Sse, , $pF3Sse] = $makeH1("GET /r1f3-sse-throw HTTP/1.1\r\nHost: localhost\r\n\r\n", 55605);
            $f3SseThrowSnapOk = false;
            $resF3Sse->defer(static function (Response $R) use (&$f3SseThrowSnapOk): void {
               $R->Header->set('Cache-Control', 'private, max-age=60');
               $R->Header->set('X-Pre', 'keep-sse');
               try {
                  $R->SSE->stream(static function (): void {});
               }
               catch (RuntimeException) {
                  $f3SseThrowSnapOk = $R->code === 200
                     && $R->Header->get('Cache-Control') === 'private, max-age=60'
                     && $R->Header->get('X-Pre') === 'keep-sse'
                     && $R->Header->get('X-Accel-Buffering') === ''
                     && $R->Header->get('Content-Type') === '';
                  $R->code(503)->JSON->send(['error' => 'sse-seal-failed']);
               }
            });
            $wireF3Sse = $Drain($pF3Sse);

            $SealThrowOnce->armed = true;
            [$cF3Ndj, , $resF3Ndj, , $pF3Ndj] = $makeH1("GET /r1f3-ndjson-throw HTTP/1.1\r\nHost: localhost\r\n\r\n", 55606);
            $f3NdjThrowSnapOk = false;
            $resF3Ndj->defer(static function (Response $R) use (&$f3NdjThrowSnapOk): void {
               $R->Body->raw = 'seed-ndj';
               try {
                  $R->Stream->emit(['ok' => true]);
               }
               catch (RuntimeException) {
                  $f3NdjThrowSnapOk = $R->code === 200
                     && $R->Header->get('Content-Type') === ''
                     && $R->Body->raw === 'seed-ndj';
                  $R->code(503)->JSON->send(['error' => 'ndjson-seal-failed']);
               }
            });
            $wireF3Ndj = $Drain($pF3Ndj);
            SAPI::$Middlewares = new Middlewares;

            $r1f3Ok = $f3RefSnapshotOk === true
               && str_starts_with($wireF3Ref, 'HTTP/1.1 503 ')
               && stripos($wireF3Ref, 'Content-Type: application/json') !== false
               && stripos($wireF3Ref, 'text/event-stream') === false
               && stripos($wireF3Ref, 'Cache-Control: no-cache') === false
               && stripos($wireF3Ref, 'X-Accel-Buffering: no') === false
               && stripos($wireF3Ref, 'Cache-Control: private, max-age=60') !== false
               && stripos($wireF3Ref, 'X-Pre: keep') !== false
               && str_contains($wireF3Ref, '{"error":"sse-refused"}')
               && $f3SseThrowSnapOk === true
               && str_starts_with($wireF3Sse, 'HTTP/1.1 503 ')
               && stripos($wireF3Sse, 'Content-Type: application/json') !== false
               && stripos($wireF3Sse, 'text/event-stream') === false
               && stripos($wireF3Sse, 'Cache-Control: no-cache') === false
               && stripos($wireF3Sse, 'X-Accel-Buffering: no') === false
               && str_contains($wireF3Sse, '{"error":"sse-seal-failed"}')
               && $f3NdjThrowSnapOk === true
               && str_starts_with($wireF3Ndj, 'HTTP/1.1 503 ')
               && stripos($wireF3Ndj, 'Content-Type: application/json') !== false
               && stripos($wireF3Ndj, 'application/x-ndjson') === false
               && str_contains($wireF3Ndj, '{"error":"ndjson-seal-failed"}');

            // (8c) R1-F4: HTTP/1.0 Stream::open() strips Connection: keep-alive on close-delimited stream
            [$cF4H10, , $resF4H10, , $pF4H10] = $makeH1("GET /r1f4-http10 HTTP/1.0\r\nHost: localhost\r\n\r\n", 55607);
            $resF4H10->defer(static function (Response $R): void {
               $S = $R->Stream->open('text/plain', headers: ['Connection' => 'keep-alive']);
               $S->write('v10-body');
               $S->close();
            });
            $wireF4H10 = $Drain($pF4H10);
            $r1f4Ok = str_starts_with($wireF4H10, 'HTTP/1.')
               && str_contains($wireF4H10, ' 200 ')
               && stripos($wireF4H10, 'keep-alive') === false
               && stripos($wireF4H10, 'Transfer-Encoding') === false
               && str_contains($wireF4H10, "\r\n\r\nv10-body")
               && (feof($pF4H10) || $cF4H10->status > Connections::STATUS_ESTABLISHED);

            // (8d) R1-T1(a): Post-R8 R8-C1 stale retained clones after finished exchange no-op cleanly (M03-M06)
            [$cT1a, , $resT1a, , $pT1a] = $makeH1("GET /r1t1-stale HTTP/1.1\r\nHost: localhost\r\n\r\n", 55608);
            $PreCloneT1 = clone $resT1a;
            $StaleT1 = null;
            $resT1a->defer(static function (Response $R) use (&$StaleT1): void {
               $StaleT1 = $R;
               $S = $R->Stream->open('text/plain');
               $S->write('done');
               $S->close();
            });
            $Drain($pT1a);
            $r1t1StaleDeferOk = false;
            $r1t1PreDeferOk = false;
            $r1t1CopyCommittedFalse = false;
            $r1t1CopyDeferOk = false;
            $r1t1SseNoopOk = false;
            try {
               $StaleT1->defer(static function (): void {});
               $r1t1StaleDeferOk = true;
               $PreCloneT1->defer(static function (): void {});
               $r1t1PreDeferOk = true;
               $CopyT1 = clone $StaleT1;
               $CopyPreT1 = clone $PreCloneT1;
               $r1t1CopyCommittedFalse = $CopyT1->committed === false && $CopyPreT1->committed === false;
               $CopyT1->defer(static function (): void {});
               $r1t1CopyDeferOk = true;
               $SseStaleT1 = $StaleT1->SSE;
               $SseStaleT1->heartbeat = 0;
               $SseStaleT1->open();
               $r1t1SseNoopOk = $SseStaleT1->opened === false;
            }
            catch (LogicException) {
               $r1t1StaleDeferOk = false;
            }
            $r1t1Ok = $r1t1StaleDeferOk === true
               && $r1t1PreDeferOk === true
               && $r1t1CopyCommittedFalse === true
               && $r1t1CopyDeferOk === true
               && $r1t1SseNoopOk === true;

            // (8e) R1-T2: Non-CRLF RFC 9110 tchar header names (M31) & pre-mutation 204 invariant (M40)
            $m40SealCalls = 0;
            $SealM40 = new class ($m40SealCalls) implements Middleware, Sealing {
               public int $calls;
               public function __construct (int &$calls) { $this->calls = &$calls; }
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void { $this->calls++; }
            };
            $M40Mws = new Middlewares;
            $M40Mws->prepend($SealM40);
            SAPI::$Middlewares = $M40Mws;
            [$cT2, , $resT2] = $makeH1("GET /r1t2-tchar-204 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55609);
            $m31SpaceThrew = false;
            $m31ColonThrew = false;
            $m31EmptyThrew = false;
            $m40Threw = false;
            $m40Untouched = false;
            $resT2->defer(static function (Response $R) use (
               &$m31SpaceThrew, &$m31ColonThrew, &$m31EmptyThrew, &$m40Threw, &$m40Untouched, &$m40SealCalls
            ): void {
               try { $R->Stream->open('text/plain', headers: ['X-Bad Header' => '1']); } catch (InvalidArgumentException) { $m31SpaceThrew = true; }
               try { $R->Stream->open('text/plain', headers: ['X-Col:on' => '1']); } catch (InvalidArgumentException) { $m31ColonThrew = true; }
               try { $R->Stream->open('text/plain', headers: ['' => '1']); } catch (InvalidArgumentException) { $m31EmptyThrew = true; }

               $R->Body->raw = 'seed-m40';
               try {
                  $R->Stream->open('text/plain', code: 204, headers: ['X-Leaked' => '1']);
               }
               catch (LogicException) {
                  $m40Threw = true;
               }
               $m40Untouched = $R->code === 200
                  && $R->Header->get('X-Leaked') === ''
                  && $R->Body->raw === 'seed-m40'
                  && $m40SealCalls === 0;
            });
            SAPI::$Middlewares = new Middlewares;
            $r1t2Ok = $m31SpaceThrew === true
               && $m31ColonThrew === true
               && $m31EmptyThrew === true
               && $m40Threw === true
               && $m40Untouched === true;

            // (8f) R1-L1: Synchronous (non-deferred) POST SSE::open() body scrub (M51)
            $syncPostBody = str_repeat('S', 65_536);
            [$cL1, , $resL1] = $makeH1(
               "POST /r1l1-sync-sse HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer sync-ok\r\nContent-Length: 65536\r\n\r\n{$syncPostBody}",
               55610
            );
            $syncScrubLen = -1;
            $syncScrubAuth = '';
            $SseSyncL1 = $resL1->SSE;
            $SseSyncL1->heartbeat = 0;
            $SseSyncL1->open(Tick: static function () use (&$syncScrubLen, &$syncScrubAuth): void {
               $syncScrubLen = strlen(WPI->Request->Body->raw);
               $syncScrubAuth = WPI->Request->headers['authorization'] ?? '';
            }, interval: 10);
            $FireTick($SseSyncL1);
            $SseSyncL1->close();
            $r1l1Ok = $syncScrubLen === 0 && $syncScrubAuth === 'Bearer sync-ok';

            // (8g) R1-L2: M17 (independent Response hint() on responded H2 stream),
            //      M56 (Writer::retire() settling while writeRegistered === true),
            //      M14/M15 (Sealing calling authenticate() & redirect() while Response::$opening === true)
            [$cM17, $h2M17, , $pM17] = $makeH2(55611);
            [, $resM17] = $openH2Stream($cM17, $h2M17, 1, '/r1l2-m17');
            $m17Bytes = -1;
            $resM17->defer(static function (Response $R, Request $Snap) use ($cM17, $pM17, $Drain, &$m17Bytes): void {
               $S = $R->Stream->open('text/plain');
               $S->write('h2-m17');
               $Drain($pM17);
               $Indep = new Response;
               $Indep->reset($cM17, $Snap);
               $Indep->hint('</late-m17.css>; rel=preload');
               $m17Bytes = strlen($Drain($pM17));
               $S->close();
            });
            $cM17->close();

            [$cM56, , $resM56, , $pM56] = $makeH1("HEAD /r1l2-m56 HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n", 55612);
            $resM56->defer(static function (Response $R) use ($cM56): void {
               $R->Stream->open('text/plain');
               $cM56->writeRegistered = true;
            });
            $m56Ok = $cM56->closeAfterDrain === true
               && $cM56->closeAfterWrite === true
               && $cM56->status === Connections::STATUS_ESTABLISHED;
            $cM56->writeRegistered = false;
            $cM56->close();
            $Drain($pM56);

            $m14AuthThrew = false;
            $m15RedirThrew = false;
            $SealM14M15 = new class ($m14AuthThrew, $m15RedirThrew) implements Middleware, Sealing {
               public bool $authThrew;
               public bool $redirThrew;
               public function __construct (bool &$authThrew, bool &$redirThrew)
               {
                  $this->authThrew = &$authThrew;
                  $this->redirThrew = &$redirThrew;
               }
               public function process (object $Request, object $Response, Closure $Next): object { return $Next($Request, $Response); }
               public function seal (Request $Request, Response $Response): void
               {
                  if ($Response->opening === false) {
                     return;
                  }
                  try { $Response->authenticate(new Basic('realm')); } catch (LogicException) { $this->authThrew = true; }
                  try { $Response->redirect('/x'); } catch (LogicException) { $this->redirThrew = true; }
               }
            };
            $M14Mws = new Middlewares;
            $M14Mws->prepend($SealM14M15);
            SAPI::$Middlewares = $M14Mws;
            [$cM14, , $resM14, , $pM14] = $makeH1("GET /r1l2-m14-m15 HTTP/1.1\r\nHost: localhost\r\n\r\n", 55613);
            $resM14->defer(static function (Response $R): void {
               $R->Stream->open('text/plain')->write('m14-ok');
            });
            $wireM14 = $Drain($pM14);
            SAPI::$Middlewares = new Middlewares;

            $r1l2Ok = $m17Bytes === 0
               && $m56Ok === true
               && $m14AuthThrew === true
               && $m15RedirThrew === true
               && str_starts_with($wireM14, 'HTTP/1.1 200 ')
               && stripos($wireM14, 'Location:') === false
               && str_contains($wireM14, 'm14-ok');

            yield assert(
               assertion: $r1f1Ok === true
                  && $r1f3Ok === true
                  && $r1f4Ok === true
                  && $r1t1Ok === true
                  && $r1t2Ok === true
                  && $r1l1Ok === true
                  && $r1l2Ok === true
                  && Response::$streams === 0,
               description: "({$loopName}) Orchestrator Round 1 fixes & mutation pins (R1-F1 post-HEAD hard-cancel H1+H2, R1-F2 9 pre-open mutators, R1-F3 post-seal Refusal & throwing Sealing rollback, R1-F4 HTTP/1.0 keep-alive strip, R1-T1 R8-C1/C2 M03-M08, R1-T2 tchar/204 M31/M40, R1-L1 sync POST SSE scrub M51, R1-L2 M14/M15/M17/M56)"
            );

            // =================================================================
            // (9) D33 NET-M2 (post-Stream::open Session integrity) & NET-L2
            //     (RFC 9110 §6.5.1 inbound & outbound H2 forbidden trailers)
            // =================================================================
            $OldSessionHandler = SessionHandler::$instance;
            $oldSessionSecure = Session::$secure;
            $Store = new class implements SessionCommitting {
               /** @var array<string, string> */
               public array $rows = [];
               /** @var array<string, string> */
               public array $revs = [];
               public int $writes = 0;
               public int $destroys = 0;

               public function read (string $sessionId): string|false
               {
                  return $this->rows[$sessionId] ?? false;
               }
               public function write (string $sessionId, string $sessionData): bool
               {
                  $this->writes++;
                  $this->rows[$sessionId] = $sessionData;
                  $this->revs[$sessionId] = 'r' . $this->writes;

                  return true;
               }
               public function fetch (string $sessionId, null|string &$revision = null): string|false
               {
                  if (isSet($this->rows[$sessionId]) === false) {
                     return false;
                  }
                  $revision = $this->revs[$sessionId] ?? 'r0';

                  return $this->rows[$sessionId];
               }
               public function commit (string $sessionId, string $sessionData, null|string &$revision): bool
               {
                  if ($revision !== null && ($this->revs[$sessionId] ?? null) !== $revision) {
                     return false;
                  }
                  $this->writes++;
                  $this->rows[$sessionId] = $sessionData;
                  $revision = 'r' . $this->writes;
                  $this->revs[$sessionId] = $revision;

                  return true;
               }
               public function revoke (string $sessionId, string $revision): bool
               {
                  if (($this->revs[$sessionId] ?? null) !== $revision) {
                     return false;
                  }
                  $this->destroys++;
                  unset($this->rows[$sessionId], $this->revs[$sessionId]);

                  return true;
               }
               public function touch (string $sessionId): bool
               {
                  return isSet($this->rows[$sessionId]);
               }
               public function destroy (string $sessionId): bool
               {
                  $this->destroys++;
                  unset($this->rows[$sessionId], $this->revs[$sessionId]);

                  return true;
               }
               public function purge (int $maxLifetime): bool
               {
                  return true;
               }
            };
            try {
               SessionHandler::$instance = $Store;
               Session::$secure = false;

               // (9a) Seed an existing session before streaming
               [, $reqSeed, $resSeed] = $makeH1("GET /d33-login HTTP/1.1\r\nHost: localhost\r\n\r\n", 55620);
               $reqSeed->Session->set('user', 'alice');
               $sid = $reqSeed->Session->id;
               $reqSeed->Session->save();
               $reqSeed = null;
               $resSeed = null;
               $writesAfterSeed = $Store->writes;

               // (9b) Post-open Session::set() on an already-loaded session persists synchronously in Response::loop() finally
               [, $reqPostSet, $resPostSet, , $pPostSet] = $makeH1(
                  "GET /d33-post-set HTTP/1.1\r\nHost: localhost\r\nCookie: PHPSID={$sid}\r\n\r\n",
                  55621
               );
               $resPostSet->defer(static function (Response $R, Request $Q): void {
                  $R->Stream->open('text/plain');
                  $Q->Session->set('post', 'persisted');
                  $R->Stream->write('ok');
                  $R->Stream->close();
               });
               $Drain($pPostSet);
               $writesAfterPostSet = $Store->writes;
               $savedAfterPostSet = $Store->rows[$sid] ?? '';
               $postSetPersisted = $writesAfterPostSet === $writesAfterSeed + 1
                  && str_contains($savedAfterPostSet, 'persisted');

               // (9c) Post-open Session::regenerate() throws LogicException without destroying $sid or persisting on GC
               $regenThrew = false;
               [, $reqPostRegen, $resPostRegen, , $pPostRegen] = $makeH1(
                  "GET /d33-post-regen HTTP/1.1\r\nHost: localhost\r\nCookie: PHPSID={$sid}\r\n\r\n",
                  55622
               );
               $resPostRegen->defer(static function (Response $R, Request $Q) use (&$regenThrew): void {
                  $R->Stream->open('text/plain');
                  try {
                     $Q->Session->regenerate();
                  }
                  catch (LogicException) {
                     $regenThrew = true;
                  }
                  $R->Stream->write('done');
                  $R->Stream->close();
               });
               $wireRegen = $Drain($pPostRegen);
               $reqPostRegen = null;
               $resPostRegen = null;
               gc_collect_cycles();
               $regenSafe = $regenThrew === true
                  && $Store->destroys === 0
                  && $Store->writes === $writesAfterPostSet
                  && isset($Store->rows[$sid])
                  && stripos($wireRegen, 'Set-Cookie:') === false;

               // (9d) Post-open Session::set/put/delete/forget/flush on a brand-new un-emitted session throw LogicException before mutating and never persist on GC (M4c/M4d/M4f)
               $freshPostThrew = [];
               foreach (['set', 'put', 'delete', 'forget', 'flush'] as $op) {
                  $threwOp = false;
                  [, $reqNewPost, $resNewPost, , $pNewPost] = $makeH1(
                     "GET /d33-new-post-{$op} HTTP/1.1\r\nHost: localhost\r\n\r\n",
                     55623
                  );
                  $resNewPost->defer(static function (Response $R, Request $Q) use ($op, &$threwOp): void {
                     $R->Stream->open('text/plain');
                     try {
                        match ($op) {
                           'set' => $Q->Session->set('ghost', 'nope'),
                           'put' => $Q->Session->put(['ghost' => 'nope']),
                           'delete' => $Q->Session->delete('ghost'),
                           'forget' => $Q->Session->forget(['ghost']),
                           'flush' => $Q->Session->flush(),
                        };
                     }
                     catch (LogicException) {
                        $threwOp = true;
                     }
                     $R->Stream->write('done');
                     $R->Stream->close();
                  });
                  $Drain($pNewPost);
                  $reqNewPost = null;
                  $resNewPost = null;
                  $freshPostThrew[$op] = $threwOp;
               }
               gc_collect_cycles();
               $newPostSafe = $freshPostThrew === [
                  'set' => true,
                  'put' => true,
                  'delete' => true,
                  'forget' => true,
                  'flush' => true,
               ]
                  && $Store->writes === $writesAfterPostSet
                  && count($Store->rows) === 1;

               // (9d2) Post-SSE::open() Session::regenerate() and brand-new Session::set() also throw LogicException (SC-6)
               $sseRegenThrew = false;
               $sseNewThrew = false;
               [, $reqSseRegen, $resSseRegen, $sSseRegen, $pSseRegen] = $makeH1(
                  "GET /d33-sse-regen HTTP/1.1\r\nHost: localhost\r\nCookie: PHPSID={$sid}\r\n\r\n",
                  55626
               );
               $SseEx1 = Exchange::open($reqSseRegen);
               Exchange::track($resSseRegen, $SseEx1);
               $SseUnit1 = $resSseRegen->SSE->open();
               try {
                  $reqSseRegen->Session->regenerate();
               }
               catch (LogicException) {
                  $sseRegenThrew = true;
               }
               $SseUnit1->close();
               $Drain($pSseRegen);
               Exchange::release($reqSseRegen);
               Exchange::untrack($resSseRegen);

               [, $reqSseNew, $resSseNew, $sSseNew, $pSseNew] = $makeH1(
                  "GET /d33-sse-new HTTP/1.1\r\nHost: localhost\r\n\r\n",
                  55627
               );
               $SseEx2 = Exchange::open($reqSseNew);
               Exchange::track($resSseNew, $SseEx2);
               $SseUnit2 = $resSseNew->SSE->open();
               try {
                  $reqSseNew->Session->set('ghost', 'nope');
               }
               catch (LogicException) {
                  $sseNewThrew = true;
               }
               $SseUnit2->close();
               $Drain($pSseNew);
               Exchange::release($reqSseNew);
               Exchange::untrack($resSseNew);
               $reqSseRegen = null;
               $resSseRegen = null;
               $reqSseNew = null;
               $resSseNew = null;
               gc_collect_cycles();
               $sseSessionSafe = $sseRegenThrew === true
                  && $sseNewThrew === true
                  && $Store->destroys === 0
                  && $Store->writes === $writesAfterPostSet
                  && count($Store->rows) === 1;
            }
            finally {
               SessionHandler::$instance = $OldSessionHandler;
               Session::$secure = $oldSessionSecure;
            }

            // (9e) D33 NET-L2: Inbound H2 trailers carrying ALL 6 RFC 9110 §6.5.1 auth/cookie fields are rejected with RST_STREAM PROTOCOL_ERROR (M6a/M6b)
            [$cTrIn, $h2TrIn, , $pTrIn] = $makeH2(55624);
            $inTrailerRejected = true;
            foreach ([
               1 => ['authorization', 'Bearer tok'],
               3 => ['cookie', 'a=1'],
               5 => ['proxy-authenticate', 'Basic'],
               7 => ['proxy-authorization', 'Basic x'],
               9 => ['set-cookie', 'a=1'],
               11 => ['www-authenticate', 'Basic'],
            ] as $tsid => $pair) {
               $reqHead = Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  HTTP2::FLAG_END_HEADERS,
                  $tsid,
                  HPACK::encode([
                     [':method', 'POST'],
                     [':scheme', 'http'],
                     [':path', '/d33-tr'],
                     [':authority', 'localhost'],
                  ])
               );
               $reqData = Frame::pack(HTTP2::FRAME_DATA, 0, $tsid, 'hi');
               $reqTr = Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                  $tsid,
                  HPACK::encode([$pair])
               );
               $blob = $reqHead . $reqData . $reqTr;
               $h2TrIn->decode($cTrIn, $blob, strlen($blob));
               $wireTr = $Drain($pTrIn);
               $expectedRst = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $tsid, pack('N', Errors::Protocol->value));
               if (str_contains($wireTr, $expectedRst) === false) {
                  $inTrailerRejected = false;
               }
            }

            // (9f) D33 NET-L2: Outbound Response\Writer refuses ALL 6 RFC 9110 §6.5.1 auth/cookie trailers with InvalidArgumentException (M6c/M6d)
            $outTrailerRejected = [];
            foreach ([
               'authorization' => 'Bearer x',
               'cookie' => 'a=1',
               'proxy-authenticate' => 'Basic',
               'proxy-authorization' => 'Basic x',
               'set-cookie' => 'a=1',
               'www-authenticate' => 'Basic',
            ] as $tName => $tVal) {
               $rejected = false;
               [, , $resTrOut, , $pTrOut] = $makeH1("GET /d33-out-tr HTTP/1.1\r\nHost: localhost\r\n\r\n", 55625);
               $resTrOut->defer(static function (Response $R) use ($tName, $tVal, &$rejected): void {
                  $R->Stream->open('text/plain');
                  try {
                     $R->Stream->close([$tName => $tVal]);
                  }
                  catch (InvalidArgumentException) {
                     $rejected = true;
                     $R->Stream->close();
                  }
               });
               $Drain($pTrOut);
               $outTrailerRejected[$tName] = $rejected;
            }

            yield assert(
               assertion: $postSetPersisted === true
                  && $regenSafe === true
                  && $newPostSafe === true
                  && $sseSessionSafe === true
                  && $inTrailerRejected === true
                  && $outTrailerRejected === [
                     'authorization' => true,
                     'cookie' => true,
                     'proxy-authenticate' => true,
                     'proxy-authorization' => true,
                     'set-cookie' => true,
                     'www-authenticate' => true,
                  ]
                  && Response::$streams === 0,
               description: "({$loopName}) D33 NET-M2, SC-6 & NET-L2: post-open Stream/SSE Session guards (set/put/delete/forget/flush/regenerate) and all 6 RFC 9110 §6.5.1 inbound/outbound H2 forbidden trailers"
            );
            }
            finally {
               foreach ($IterConns as $Conn) {
                  if ($Conn->status <= Connections::STATUS_ESTABLISHED) {
                     $Conn->close();
                  }
               }
               $CloseSockets($IterSocks);
               foreach ($IterLoops as $L) {
                  $L->destroy();
               }
               $IterConns = [];
               $IterSocks = [];
               $IterLoops = [];
            }
         }
      }
      finally {
         ini_set('memory_limit', $oldMemoryLimit);
         $SetPressured(false);
         $SetMeminfo($oldMeminfo);
         Response::$deferredTimeout = $oldTimeout;
         Response::$deferredEviction = $oldEviction;
         Evictions::$grace = $oldGrace;
         Response::$maxStreams = $oldMaxStreams;
         Decoder_HTTP2::$streams = $oldH2Streams;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxConnPending;
         TCP_Server_CLI::$maxWriteWallTime = $oldMaxWriteWallTime;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldDecoder !== null) {
            TCP_Server_CLI::$Decoder = $OldDecoder;
         }
         if ($OldEncoder !== null) {
            TCP_Server_CLI::$Encoder = $OldEncoder;
         }
         SAPI::$Handler = $OldHandler ?? static fn (Request $Q, Response $S): Response => $S;
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         if ($OldReq !== null) {
            $WPI->Request = $OldReq;
         }
         if ($OldRes !== null) {
            $WPI->Response = $OldRes;
         }
         if ($OldRouter !== null) {
            $WPI->Router = $OldRouter;
         }
         SAPI::$Middlewares = $OldMiddlewares ?? new Middlewares;
         Buffers::reset();
      }
   }
);
