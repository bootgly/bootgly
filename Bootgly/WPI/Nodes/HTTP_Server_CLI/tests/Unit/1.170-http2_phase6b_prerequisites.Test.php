<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Matcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header as ResponseRawHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Stream as ResponseStream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * Phase 6b (v1.7.0) HTTP/2 prerequisites, bug closures, and buffered unary gRPC fast path (`D6`):
 * - (1) `DEC-16`: pre-refusal active upload survives sibling 413 refusal on a >15 s connection
 *       while post-refusal rotating uploads and 1-byte trickles stay blocked (`H-HSC-20`/`R13-H1`);
 * - (2) `DEC-18`: late trailing `HEADERS(END_STREAM)` (single-frame + CONTINUATION) after
 *       refusal (413) or head reset (PROTOCOL_ERROR) keeps HPACK table in sync, charges churn,
 *       and drops without `GOAWAY(PROTOCOL_ERROR, 'invalid stream id')`; duplicates still fail;
 * - (3) Per-stream gRPC idle/wall policy (`Body::tune()` / `Reader::tune()`): ordinary HTTP
 *       streamed routes preserve 300 s / 30 s / 16 KiB untouched; opted-in `wallTimeout: 0,
 *       idleTimeout: 0` disables timers and `idleQuantum: 1` refreshes idle on small chunks;
 * - (4) Buffered `$Response->trailers` (`D6` zero-Fiber fast path): canonical `['grpc-status' => '0']`
 *       single-buffer emission, cache isolation vs normal responses, multi-frame chunked DATA(0),
 *       window-starved backlog trailers, Buffered Trailers-Only, validation before `$H2` mutation,
 *       `Response::reset()` scrub, and HTTP/1.1 chunked trailers;
 * - (5) Streaming Trailers-Only inside `defer()` (`Stream::end()` / `Response::finish()`):
 *       HTTP/2 single `HEADERS(END_HEADERS | END_STREAM)`, early answer + `RST_STREAM(NO_ERROR)`,
 *       zero `Response::$streams` leak, HTTP/1.1 chunked trailers, and HTTP/1.0 `LogicException`.
 */
return new Test(
   description: 'Phase 6b: DEC-16 sibling upload survival, DEC-18 late trailers, per-stream gRPC tune(), buffered HTTP/2 trailers (D6), and Stream::end() Trailers-Only',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = isSet($WPI->Server) ? $WPI->Server : null;
      $oldApplication = TCP_Server_CLI::$Application;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldWpiRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWpiResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWpiRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $OldEmitter = Emitter::$Instance;
      $oldConnections = Connections::$Connections;
      $oldIpConnections = Connections::$ipConnections;
      $OldStreamed = Decoder_HTTP2::$Streamed;
      $oldStreamIdle = Decoder_HTTP2::$maxStreamIdleTime;
      $oldStreamWall = Decoder_HTTP2::$maxStreamWallTime;
      $oldMaxBodySize = Request::$maxBodySize;

      $StreamAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'streamAtSec');
      $IncompleteSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteSince');
      $IncompleteAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteAborts');
      $IdleDeadlineProp = new ReflectionProperty(Decoder_HTTP2::class, 'idleDeadline');
      $ChurnProp = new ReflectionProperty(Decoder_HTTP2::class, 'churn');
      $callExpire = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->expire(), null, Decoder_HTTP2::class);

      $Sockets = [];
      $Live = [];
      $portSeq = 58200;

      $open = static function (string $IP = '127.0.0.1') use (&$Sockets, &$Live, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Phase 6b unit test could not open UNIX socket pair.');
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

      $readAll = static function (Connection $Conn, mixed $Sock): void {
         for ($i = 0; $i < 32 && $Conn->rejected === false && is_resource($Sock); $i++) {
            $Conn->reading($Sock);
            if ($Conn->rejected || is_resource($Sock) === false) {
               break;
            }
            $r = [$Sock];
            $w = null;
            $e = null;
            if (@stream_select($r, $w, $e, 0, 0) !== 1) {
               break;
            }
         }
      };

      $parseFrames = static function (string $wire): array {
         $frames = [];
         $len = strlen($wire);
         $off = 0;
         while ($len - $off >= 9) {
            /** @var array{word: int, flags: int, stream: int} $h */
            $h = unpack('Nword/Cflags/Nstream', $wire, $off);
            $size = $h['word'] >> 8;
            if ($len - $off < 9 + $size) {
               break;
            }
            $frames[] = [
               'type' => $h['word'] & 0xff,
               'flags' => $h['flags'],
               'stream' => $h['stream'] & 0x7fffffff,
               'payload' => $size === 0 ? '' : substr($wire, $off + 9, $size),
            ];
            $off += 9 + $size;
         }

         return $frames;
      };

      $decodeMap = static function (string $block, null|HPACK $Codec = null): array {
         $map = [];
         foreach (($Codec ?? new HPACK)->decode($block, PHP_INT_MAX) ?? [] as [$n, $v]) {
            if (isSet($map[$n])) {
               if (is_array($map[$n]) === false) {
                  $map[$n] = [$map[$n]];
               }
               $map[$n][] = $v;
            }
            else {
               $map[$n] = $v;
            }
         }

         return $map;
      };

      $headersFrame = static function (int $sid, string $method, string $path, array $extra = [], bool $end = true): string {
         $fields = [
            [':method', $method],
            [':scheme', 'http'],
            [':path', $path],
            [':authority', 'localhost'],
         ];
         foreach ($extra as $pair) {
            $fields[] = $pair;
         }
         $flags = HTTP2::FLAG_END_HEADERS | ($end ? HTTP2::FLAG_END_STREAM : 0);

         return Frame::pack(HTTP2::FRAME_HEADERS, $flags, $sid, HPACK::encode($fields));
      };

      $pumpReactor = static function (Select $Loop, int $ticks = 6): void {
         for ($i = 0; $i < $ticks; $i++) {
            $Loop->defer(microtime(true) + 0.002, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop = true;
            $Loop->loop();
         }
         $Loop->loop = true;
      };

      try {
         Emitter::$Instance = new Emitter;
         SAPI::$Environment = Environments::Production;
         SAPI::$Middlewares = new SAPI\Middlewares;
         TCP_Server_CLI::$Application = HTTP_Server_CLI::class;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [new Decoder_];
         TCP_Server_CLI::$Encoder = new Encoder_;
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         $Server = new HTTP_Server_CLI;
         $Connections = new Connections($Server);
         $Select = new Select($Connections);
         $Select->loop = true;
         TCP_Server_CLI::$Event = $Select;
         $Router = new Router;
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = $Router;
         $WPI->Request = HTTP_Server_CLI::$Request;
         $WPI->Response = HTTP_Server_CLI::$Response;
         $WPI->Router = $Router;

         $newH2 = static function (string $IP) use ($open, $drain): array {
            [$Conn, $Sock, $Peer] = $open($IP);
            $Conn->Decoder = new Decoder_HTTP2;
            $Conn->decoded = $Conn->Decoder;
            fwrite($Peer, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
            $Conn->reading($Sock);
            $drain($Peer);

            return [$Conn, $Sock, $Peer, $Conn->Decoder];
         };

         // ==================================================================
         // (1) DEC-16: Pre-refusal active sibling upload survives 413 refusal
         //     on a >15 s connection; post-refusal rotating uploads stay blocked
         // ==================================================================
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: "len=" . strlen($Req->Body->raw));
         Request::$maxBodySize = 10_000;
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         [$Conn1, $Sock1, $Peer1, $H21] = $newH2('10.60.1.1');
         // Complete stream 1 GET so connection is dispatched, then age streamAtSec to 20s ago
         fwrite($Peer1, $headersFrame(1, 'GET', '/a', [], true));
         $Conn1->reading($Sock1);
         $drain($Peer1);
         $oldAnswer = time() - 20;
         $StreamAtProp->setValue($H21, $oldAnswer);

         // Open streams 3 and 5 before refusal; stream 3 sends 5 KiB (>= 4 KiB progress)
         fwrite(
            $Peer1,
            $headersFrame(3, 'POST', '/upload', [], false)
            . $headersFrame(5, 'POST', '/upload', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('a', 5_000))
         );
         $Conn1->reading($Sock1);
         $drain($Peer1);

         // Stream 5 overflows maxBodySize (12 KiB > 10 KiB) -> 413 + RST_STREAM(NO_ERROR)
         fwrite($Peer1, Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('q', 12_000)));
         $readAll($Conn1, $Sock1);
         $wireRefuse = $drain($Peer1);
         $framesRefuse = $parseFrames($wireRefuse);
         $got413 = false;
         $gotGoawayOnRefuse = false;
         foreach ($framesRefuse as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 5 && ($decodeMap($fr['payload'])[':status'] ?? '') === '413') {
               $got413 = true;
            }
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $gotGoawayOnRefuse = true;
            }
         }
         $latchedAborts = $IncompleteAbortsProp->getValue($H21);
         $latchedPeak = $H21->Bodies->latchedPeak;
         $survivedRefusal = $Conn1->rejected === false && $got413 && $gotGoawayOnRefuse === false;

         // Backdate incompleteSince slightly, then stream 3 sends another 4.2 KiB -> MUST renew
         $midTime = time() - 5;
         $IncompleteSinceProp->setValue($H21, $midTime);
         fwrite($Peer1, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('b', 4_200)));
         $Conn1->reading($Sock1);
         $renewedByPreLatch = $Conn1->rejected === false && $IncompleteSinceProp->getValue($H21) >= $midTime + 4;

         // Post-refusal NEW stream 7 (id > latchedPeak) MUST NOT renew when sending 5 KiB
         $IncompleteSinceProp->setValue($H21, $midTime);
         fwrite(
            $Peer1,
            $headersFrame(7, 'POST', '/rotate', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 7, str_repeat('r', 5_000))
         );
         $Conn1->reading($Sock1);
         $blockedNewRotation = $IncompleteSinceProp->getValue($H21) === $midTime;

         // Finish stream 3 cleanly -> 200 OK with full 9,200 bytes
         fwrite($Peer1, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, ''));
         $Conn1->reading($Sock1);
         $wireS3 = $drain($Peer1);
         $s3Status = '';
         $s3Body = '';
         foreach ($parseFrames($wireS3) as $fr) {
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_HEADERS) {
               $s3Status = (string) ($decodeMap($fr['payload'])[':status'] ?? '');
            }
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_DATA) {
               $s3Body .= $fr['payload'];
            }
         }
         $Conn1->close();

         // Negative control (H-HSC-20 / R13-H1): if stream 3 is cancelled after refusal
         // leaving only post-refusal stream 7, guard() immediately closes with GOAWAY(idle timeout)
         [$Conn1b, $Sock1b, $Peer1b, $H21b] = $newH2('10.60.1.2');
         fwrite($Peer1b, $headersFrame(1, 'GET', '/a', [], true));
         $Conn1b->reading($Sock1b);
         $drain($Peer1b);
         $StreamAtProp->setValue($H21b, time() - 20);
         fwrite(
            $Peer1b,
            $headersFrame(3, 'POST', '/u', [], false)
            . $headersFrame(5, 'POST', '/u', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('a', 5_000))
         );
         $Conn1b->reading($Sock1b);
         $drain($Peer1b);
         fwrite($Peer1b, Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('q', 12_000)));
         $readAll($Conn1b, $Sock1b);
         $drain($Peer1b);
         // Open post-latch stream 7, send 5 KiB on it, then reset pre-latch stream 3 -> must GOAWAY!
         fwrite(
            $Peer1b,
            $headersFrame(7, 'POST', '/rot', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 7, str_repeat('r', 5_000))
            . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
         );
         $Conn1b->reading($Sock1b);
         $wireRot = $drain($Peer1b);
         $rotGoaway = false;
         foreach ($parseFrames($wireRot) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY && str_contains($fr['payload'], 'idle timeout')) {
               $rotGoaway = true;
            }
         }
         $Conn1b->close();
         Request::$maxBodySize = $oldMaxBodySize;

         yield new Assertion(
            description: '1: DEC-16 pre-refusal active sibling upload survives 413 on >15 s connection & completes 200; post-refusal rotation still blocked by H-HSC-20'
         )
            ->expect([
               'survivedRefusal' => $survivedRefusal,
               'latched' => $latchedAborts >= 2 && $latchedPeak === 5,
               'renewedByPreLatch' => $renewedByPreLatch,
               'blockedNewRotation' => $blockedNewRotation,
               's3Status' => $s3Status,
               's3Body' => $s3Body,
               'rotGoaway' => $rotGoaway && $Conn1b->rejected,
            ])
            ->to->be([
               'survivedRefusal' => true,
               'latched' => true,
               'renewedByPreLatch' => true,
               'blockedNewRotation' => true,
               's3Status' => '200',
               's3Body' => 'len=9200',
               'rotGoaway' => true,
            ])
            ->assert();

         // ==================================================================
         // (2) DEC-18: Late trailing HEADERS(END_STREAM) after head 413 or
         //     PROTOCOL_ERROR reset syncs HPACK, charges churn, drops cleanly
         // ==================================================================
         Request::$maxBodySize = 10_000;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(
            code: 200,
            body: 'hdr=' . ($Req->Header->get('x-late-sync') ?? 'missing')
         );
         [$Conn2, $Sock2, $Peer2, $H22] = $newH2('10.60.2.1');
         // Stream 1 refused at head (declared CL 50,000 > 10,000) + DATA + late trailers
         // split across HEADERS + CONTINUATION with incremental indexing (`x-late-sync: synced`)
         $lateTrailerBlock = "\x40\x0bx-late-sync\x06synced";
         fwrite(
            $Peer2,
            $headersFrame(1, 'POST', '/big', [['content-length', '50000']], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('b', 2_000))
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 1, substr($lateTrailerBlock, 0, 8))
            . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 1, substr($lateTrailerBlock, 8))
         );
         $Conn2->reading($Sock2);
         $wireDec18a = $drain($Peer2);
         $churnAfter1 = $ChurnProp->getValue($H22);
         $goawayAfter1 = false;
         foreach ($parseFrames($wireDec18a) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $goawayAfter1 = true;
            }
         }
         // Stream 3 now references dynamic index 62 (`\xbe` -> `x-late-sync: synced`) inserted by dropped trailer!
         $s3Block = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/after-late'],
            [':authority', 'localhost'],
         ]) . "\xbe";
         fwrite($Peer2, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $s3Block));
         $Conn2->reading($Sock2);
         $wireDec18b = $drain($Peer2);
         $s3SyncedBody = '';
         foreach ($parseFrames($wireDec18b) as $fr) {
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_DATA) {
               $s3SyncedBody .= $fr['payload'];
            }
         }

         // Stream 5 reset at head (forbidden `connection: close`) + DATA + late trailing HEADERS(END_STREAM)
         fwrite(
            $Peer2,
            $headersFrame(5, 'POST', '/bad-head', [['connection', 'close']], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 5, 'ignored')
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, HPACK::encode([['x-t', '1']]))
            . $headersFrame(7, 'GET', '/alive', [], true)
         );
         $Conn2->reading($Sock2);
         $wireDec18c = $drain($Peer2);
         $s7Alive = false;
         $goawayAfter5 = false;
         foreach ($parseFrames($wireDec18c) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $goawayAfter5 = true;
            }
            if ($fr['stream'] === 7 && $fr['type'] === HTTP2::FRAME_HEADERS && ($decodeMap($fr['payload'])[':status'] ?? '') === '200') {
               $s7Alive = true;
            }
         }

         // Duplicate late trailing HEADERS on stream 1 (already consumed!) MUST fail with GOAWAY(PROTOCOL_ERROR)
         fwrite($Peer2, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([['x-dup', '2']])));
         $Conn2->reading($Sock2);
         $wireDec18Dup = $drain($Peer2);
         $dupGoawayProto = false;
         foreach ($parseFrames($wireDec18Dup) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY && str_contains($fr['payload'], 'invalid stream id')) {
               $dupGoawayProto = true;
            }
         }
         $Conn2->close();
         Request::$maxBodySize = $oldMaxBodySize;

         yield new Assertion(
            description: '2: DEC-18 late trailers (413 + PROTOCOL_ERROR reset, single + CONTINUATION) sync HPACK, charge churn, drop cleanly; duplicate trips GOAWAY'
         )
            ->expect([
               'noGoaway1' => $goawayAfter1 === false,
               'churnCharged' => $churnAfter1 >= 2,
               'hpackSynced' => $s3SyncedBody,
               'noGoaway5' => $goawayAfter5 === false,
               's7Alive' => $s7Alive,
               'dupGoawayProto' => $dupGoawayProto,
            ])
            ->to->be([
               'noGoaway1' => true,
               'churnCharged' => true,
               'hpackSynced' => 'hdr=synced',
               'noGoaway5' => true,
               's7Alive' => true,
               'dupGoawayProto' => true,
            ])
            ->assert();

         // ==================================================================
         // (3) Per-stream gRPC idle/wall policy (default HTTP untouched vs tune())
         // ==================================================================
         Decoder_HTTP2::$maxStreamIdleTime = 30;
         Decoder_HTTP2::$maxStreamWallTime = 300;
         Decoder_HTTP2::$Streamed = Matcher::compile(
            [
               'POST' => [
                  '/http/stream' => true,
                  '/grpc/tuned' => true,
                  '/grpc/quantum' => true,
               ],
            ],
            [],
            null
         );
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            return $Res->defer(static function (Response $R, Request $Snap): void {
               if ($Snap->URI === '/grpc/tuned') {
                  $Snap->Body->tune(wallTimeout: 0, idleTimeout: 0);
               }
               else if ($Snap->URI === '/grpc/quantum') {
                  $Snap->Body->tune(idleTimeout: 5, idleQuantum: 1);
               }
               $acc = '';
               while (($chunk = $Snap->Body->read()) !== null) {
                  $acc .= $chunk;
               }
               $R(code: 200, body: $acc);
            });
         };

         [$Conn3, $Sock3, $Peer3, $H23] = $newH2('10.60.3.1');
         // (a) Ordinary HTTP streamed route keeps 300s / 30s / 16 KiB untouched
         fwrite($Peer3, $headersFrame(1, 'POST', '/http/stream', [], false));
         $Conn3->reading($Sock3);
         $pumpReactor($Select, 3);
         $httpStream = $H23->Streams[1] ?? null;
         $httpDefaultsOk = $httpStream !== null
            && $httpStream->deadline > 0
            && $httpStream->idleDeadline > 0
            && $httpStream->wallTimeout === null
            && $httpStream->idleTimeout === null
            && $httpStream->idleQuantum === null;
         $oldHttpIdle = $httpStream?->idleDeadline ?? 0;
         // Small 10-byte chunk MUST NOT refresh idleDeadline on ordinary HTTP stream
         fwrite($Peer3, Frame::pack(HTTP2::FRAME_DATA, 0, 1, '0123456789'));
         $Conn3->reading($Sock3);
         $httpSmallNoRefresh = ($H23->Streams[1]->idleDeadline ?? -1) === $oldHttpIdle;

         // (b) Opted-in gRPC stream with wallTimeout: 0, idleTimeout: 0 clears both deadlines
         fwrite($Peer3, $headersFrame(3, 'POST', '/grpc/tuned', [], false));
         $Conn3->reading($Sock3);
         $pumpReactor($Select, 3);
         $tunedStream = $H23->Streams[3] ?? null;
         $tunedDisabledOk = $tunedStream !== null
            && $tunedStream->deadline === 0
            && $tunedStream->idleDeadline === 0
            && $tunedStream->wallTimeout === 0
            && $tunedStream->idleTimeout === 0
            && $callExpire($H23) === false;

         // (c) Opted-in gRPC stream with idleTimeout: 5, idleQuantum: 1 refreshes on 7-byte chunk
         fwrite($Peer3, $headersFrame(5, 'POST', '/grpc/quantum', [], false));
         $Conn3->reading($Sock3);
         $pumpReactor($Select, 3);
         $qStream = $H23->Streams[5] ?? null;
         $qBefore = (int) hrtime(true) + 1_000_000_000;
         if ($qStream !== null) {
            $qStream->idleDeadline = $qBefore;
         }
         fwrite($Peer3, Frame::pack(HTTP2::FRAME_DATA, 0, 5, '7-bytes'));
         $Conn3->reading($Sock3);
         $qAfter = $H23->Streams[5]->idleDeadline ?? 0;
         $quantumRefreshedOk = $qStream !== null
            && $qStream->idleQuantum === 1
            && $qAfter > $qBefore + 2_000_000_000;

         // Validation guards on Reader::tune()
         $BadReader = new Reader(1024);
         $badWall = false;
         $badIdle = false;
         $badQuantum = false;
         try {
            $BadReader->tune(wallTimeout: -1);
         }
         catch (InvalidArgumentException) {
            $badWall = true;
         }
         try {
            $BadReader->tune(idleTimeout: -1);
         }
         catch (InvalidArgumentException) {
            $badIdle = true;
         }
         try {
            $BadReader->tune(idleQuantum: 0);
         }
         catch (InvalidArgumentException) {
            $badQuantum = true;
         }
         $Conn3->close();
         Decoder_HTTP2::$Streamed = null;

         yield new Assertion(
            description: '3: Per-stream tune() leaves ordinary HTTP 300s/30s/16 KiB untouched while opted-in streams support wallTimeout:0/idleTimeout:0 & idleQuantum:1'
         )
            ->expect([
               'httpDefaultsOk' => $httpDefaultsOk,
               'httpSmallNoRefresh' => $httpSmallNoRefresh,
               'tunedDisabledOk' => $tunedDisabledOk,
               'quantumRefreshedOk' => $quantumRefreshedOk,
               'validation' => [$badWall, $badIdle, $badQuantum],
            ])
            ->to->be([
               'httpDefaultsOk' => true,
               'httpSmallNoRefresh' => true,
               'tunedDisabledOk' => true,
               'quantumRefreshedOk' => true,
               'validation' => [true, true, true],
            ])
            ->assert();

         // ==================================================================
         // (4) Buffered $Response->trailers (D6 fast path) + cache isolation +
         //     window-starved backlog + Trailers-Only + validation + HTTP/1.1
         // ==================================================================
         $grpcOkParity = HPACK::encode([['grpc-status', '0']]) === "\x00\x0bgrpc-status\x010";

         [$Conn4, $Sock4, $Peer4, $H24] = $newH2('10.60.4.1');
         // 4a: Unary gRPC buffered fast path (`['grpc-status' => '0']`) + alternating normal HTTP/2 (cache isolation!)
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            if ($Req->URI === '/grpc.Sum/GetSum') {
               $Res->Header->set('Content-Type', 'application/grpc');
               $Res->trailers = ['grpc-status' => '0'];
               return $Res(code: 200, body: "\x00\x00\x00\x00\x02\x08\x2a");
            }
            if ($Req->URI === '/grpc.Sum/Unimplemented') {
               $Res->Header->set('Content-Type', 'application/grpc');
               $Res->trailers = ['grpc-status' => '12', 'grpc-message' => 'unimplemented'];
               return $Res(code: 200, body: '');
            }
            if ($Req->URI === '/grpc.Sum/Large') {
               $Res->Header->set('Content-Type', 'application/grpc');
               $Res->trailers = ['grpc-status' => '0', 'x-meta' => ['a', 'b']];
               return $Res(code: 200, body: str_repeat('G', 40_000));
            }
            return $Res(code: 200, body: 'Hello, World!');
         };

         fwrite(
            $Peer4,
            $headersFrame(1, 'POST', '/grpc.Sum/GetSum', [['content-type', 'application/grpc']], false)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, "\x00\x00\x00\x00\x00")
            . $headersFrame(3, 'GET', '/hello', [], true)
            . $headersFrame(5, 'POST', '/grpc.Sum/GetSum', [['content-type', 'application/grpc']], false)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, "\x00\x00\x00\x00\x00")
            . $headersFrame(7, 'POST', '/grpc.Sum/Unimplemented', [['content-type', 'application/grpc']], true)
            . $headersFrame(9, 'POST', '/grpc.Sum/Large', [['content-type', 'application/grpc']], true)
         );
         $Conn4->reading($Sock4);
         $wire4 = $drain($Peer4);
         $Dec4 = new HPACK(4096);
         $byStream4 = [];
         foreach ($parseFrames($wire4) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $fr['decoded'] = $decodeMap($fr['payload'], $Dec4);
            }
            $byStream4[$fr['stream']][] = $fr;
         }

         // Stream 1: HEADERS(no END_STREAM, no CL) + DATA(flags=0) + HEADERS(END_STREAM, grpc-status=0)
         $s1f = $byStream4[1] ?? [];
         $s1Head = $s1f[0]['decoded'] ?? [];
         $s1Trail = $s1f[2]['decoded'] ?? [];
         $unaryOk = count($s1f) === 3
            && $s1f[0]['type'] === HTTP2::FRAME_HEADERS
            && ($s1f[0]['flags'] & HTTP2::FLAG_END_STREAM) === 0
            && isSet($s1Head['content-length']) === false
            && ($s1Head['content-type'] ?? '') === 'application/grpc'
            && $s1f[1]['type'] === HTTP2::FRAME_DATA
            && ($s1f[1]['flags'] & HTTP2::FLAG_END_STREAM) === 0
            && $s1f[1]['payload'] === "\x00\x00\x00\x00\x02\x08\x2a"
            && $s1f[2]['type'] === HTTP2::FRAME_HEADERS
            && ($s1f[2]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && ($s1Trail['grpc-status'] ?? '') === '0';

         // Stream 3 (normal HTTP between two gRPC calls): MUST have content-length: 13 and DATA(END_STREAM)
         $s3f = $byStream4[3] ?? [];
         $s3Head = $s3f[0]['decoded'] ?? [];
         $cacheIsoNormalOk = count($s3f) === 2
            && ($s3Head['content-length'] ?? '') === '13'
            && ($s3f[1]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && $s3f[1]['payload'] === 'Hello, World!';

         // Stream 5 (second gRPC after normal HTTP): still NO content-length + trailing grpc-status=0
         $s5f = $byStream4[5] ?? [];
         $s5Head = $s5f[0]['decoded'] ?? [];
         $cacheIsoGrpcOk = count($s5f) === 3
            && isSet($s5Head['content-length']) === false
            && ($s5f[2]['flags'] & HTTP2::FLAG_END_STREAM) !== 0;

         // Stream 7 (Buffered Trailers-Only): EXACTLY 1 HEADERS(END_HEADERS | END_STREAM) frame, no CL, no DATA
         $s7f = $byStream4[7] ?? [];
         $s7Head = $s7f[0]['decoded'] ?? [];
         $trailersOnlyBufOk = count($s7f) === 1
            && $s7f[0]['type'] === HTTP2::FRAME_HEADERS
            && ($s7f[0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && isSet($s7Head['content-length']) === false
            && ($s7Head[':status'] ?? '') === '200'
            && ($s7Head['content-type'] ?? '') === 'application/grpc'
            && ($s7Head['grpc-status'] ?? '') === '12'
            && ($s7Head['grpc-message'] ?? '') === 'unimplemented';

         // Stream 9 (40 KiB multi-frame body + multi-value trailers): all DATA flags=0, last frame HEADERS(END_STREAM)
         $s9f = $byStream4[9] ?? [];
         $s9DataBytes = 0;
         $s9DataHadEnd = false;
         foreach ($s9f as $fr) {
            if ($fr['type'] === HTTP2::FRAME_DATA) {
               $s9DataBytes += strlen($fr['payload']);
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $s9DataHadEnd = true;
               }
            }
         }
         $s9Last = $s9f[count($s9f) - 1] ?? null;
         $s9Trail = $s9Last['decoded'] ?? [];
         $multiFrameOk = $s9DataBytes === 40_000
            && $s9DataHadEnd === false
            && $s9Last !== null
            && $s9Last['type'] === HTTP2::FRAME_HEADERS
            && ($s9Last['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && ($s9Trail['grpc-status'] ?? '') === '0'
            && ($s9Trail['x-meta'] ?? null) === ['a', 'b'];

         // 4b: Window-starved buffered trailers (parked in Stream::$trailers until WINDOW_UPDATE)
         $H24->Remote->window = 10;
         fwrite($Peer4, $headersFrame(11, 'POST', '/grpc.Sum/GetSum', [['content-type', 'application/grpc']], true));
         $Conn4->reading($Sock4);
         // Body is 7 bytes -> fits in 10! Now test 20-byte body with window=10:
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            $Res->Header->set('Content-Type', 'application/grpc');
            $Res->trailers = ['grpc-status' => '0'];
            return $Res(code: 200, body: '0123456789abcdefghij');
         };
         fwrite($Peer4, $headersFrame(13, 'POST', '/grpc.Sum/Starved', [], true));
         $Conn4->reading($Sock4);
         $wireStarved1 = $drain($Peer4);
         $starvedEarlyEnd = false;
         $starvedBody = '';
         foreach ($parseFrames($wireStarved1) as $fr) {
            if ($fr['stream'] === 13 && $fr['type'] === HTTP2::FRAME_DATA) {
               $starvedBody .= $fr['payload'];
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  $starvedEarlyEnd = true;
               }
            }
         }
         $parkedHasTrailers = isset($H24->Streams[13]) && $H24->Streams[13]->trailers !== null;
         fwrite(
            $Peer4,
            Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100))
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 13, pack('N', 100))
         );
         $Conn4->reading($Sock4);
         $wireStarved2 = $drain($Peer4);
         $starvedGotTrail = false;
         foreach ($parseFrames($wireStarved2) as $fr) {
            if ($fr['stream'] === 13 && $fr['type'] === HTTP2::FRAME_DATA) {
               $starvedBody .= $fr['payload'];
            }
            if ($fr['stream'] === 13 && $fr['type'] === HTTP2::FRAME_HEADERS && ($fr['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $starvedGotTrail = ($decodeMap($fr['payload'])['grpc-status'] ?? '') === '0';
            }
         }

         // 4c: Invalid trailers throw BEFORE mutating $H2->outbox, and Response::reset() clears $trailers
         $H24->outbox = 'preserve-me';
         $BadRes = new Response(code: 200, body: 'x');
         $BadRes->trailers = ['Bad-Upper' => '1'];
         $BadReq = new Request;
         $BadReq->method = 'POST';
         $BadReq->stream = 15;
         $lenBad = null;
         $invalidThrew = false;
         try {
            Encoder_HTTP2::frame($BadRes, 200, $BadReq, [], $Conn4, $lenBad);
         }
         catch (InvalidArgumentException) {
            $invalidThrew = true;
         }
         $outboxPreserved = $H24->outbox === 'preserve-me';
         $H24->outbox = '';
         $BadRes->reset($Conn4, $BadReq);
         $resetClearedTrailers = $BadRes->trailers === [];

         // 4d: HTTP/1.1 buffered trailers emit chunked encoding + trailing header section
         $H1Req = new Request;
         $H1Req->method = 'POST';
         $H1Req->protocol = 'HTTP/1.1';
         $H1Req->stream = 0;
         $H1Res = new Response(code: 200, body: 'hi');
         $H1Res->reset($Conn4, $H1Req);
         $H1Res(code: 200, body: 'hi');
         $H1Res->trailers = ['x-sum' => '42'];
         $h1Len = null;
         $h1Wire = $H1Res->encode($Conn4, $h1Len);
         $h1BufferedOk = str_contains($h1Wire, "Transfer-Encoding: chunked\r\n")
            && str_contains($h1Wire, 'Content-Length:') === false
            && str_ends_with($h1Wire, "\r\n\r\n2\r\nhi\r\n0\r\nx-sum: 42\r\n\r\n");
         $Conn4->close();

         yield new Assertion(
            description: '4: Buffered $Response->trailers (D6) handles canonical unary gRPC, cache isolation, Trailers-Only, multi-frame, window-starved backlog, fail-fast validation, reset(), and HTTP/1.1'
         )
            ->expect([
               'grpcOkParity' => $grpcOkParity,
               'unaryOk' => $unaryOk,
               'cacheIsoNormalOk' => $cacheIsoNormalOk,
               'cacheIsoGrpcOk' => $cacheIsoGrpcOk,
               'trailersOnlyBufOk' => $trailersOnlyBufOk,
               'multiFrameOk' => $multiFrameOk,
               'starvedOk' => $starvedEarlyEnd === false && $parkedHasTrailers && $starvedBody === '0123456789abcdefghij' && $starvedGotTrail,
               'invalidThrew' => $invalidThrew && $outboxPreserved,
               'resetCleared' => $resetClearedTrailers,
               'h1BufferedOk' => $h1BufferedOk,
            ])
            ->to->be([
               'grpcOkParity' => true,
               'unaryOk' => true,
               'cacheIsoNormalOk' => true,
               'cacheIsoGrpcOk' => true,
               'trailersOnlyBufOk' => true,
               'multiFrameOk' => true,
               'starvedOk' => true,
               'invalidThrew' => true,
               'resetCleared' => true,
               'h1BufferedOk' => true,
            ])
            ->assert();

         // ==================================================================
         // (5) Streaming Trailers-Only inside defer(): Stream::end() (HTTP/2
         //     normal + early answer + guards + HTTP/1.1 + HTTP/1.0 refusal)
         // ==================================================================
         Decoder_HTTP2::$Streamed = Matcher::compile(
            ['POST' => ['/stream/end-early' => true]],
            [],
            null
         );
         $endStreamCountBefore = Response::$streams;
         $endChecks = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$endChecks): Response {
            if ($Req->URI === '/stream/end-outside') {
               try {
                  $Res->Stream->end(['grpc-status' => '12']);
                  $endChecks['outside'] = 'no-throw';
               }
               catch (LogicException) {
                  $endChecks['outside'] = LogicException::class;
               }
               return $Res(code: 200, body: 'checked');
            }
            return $Res->defer(static function (Response $R, Request $Snap) use (&$endChecks): void {
               if ($Snap->URI === '/stream/end-empty') {
                  try {
                     $R->Stream->end([]);
                     $endChecks['empty'] = 'no-throw';
                  }
                  catch (InvalidArgumentException) {
                     $endChecks['empty'] = InvalidArgumentException::class;
                  }
                  $R(code: 200, body: 'checked');
                  return;
               }
               if ($Snap->URI === '/stream/end-early') {
                  $R->Stream->end(
                     trailers: ['grpc-status' => '7', 'grpc-message' => 'permission denied'],
                     type: 'application/grpc',
                     code: 200,
                     headers: ['x-grpc-end' => 'yes'],
                  );
                  $endChecks['flags'] = [$R->Stream->opened, $R->Stream->closed, Response::$streams];
                  try {
                     $R->Stream->open();
                     $endChecks['openAfterEnd'] = 'no-throw';
                  }
                  catch (LogicException) {
                     $endChecks['openAfterEnd'] = LogicException::class;
                  }
                  return;
               }
               if ($Snap->URI === '/stream/end-h1') {
                  $R->Stream->end(
                     trailers: ['grpc-status' => '12', 'grpc-message' => 'unimplemented'],
                     type: 'application/grpc',
                  );
                  return;
               }
               if ($Snap->URI === '/stream/end-h10') {
                  try {
                     $R->Stream->end(['grpc-status' => '12'], 'application/grpc');
                     $endChecks['h10'] = 'no-throw';
                  }
                  catch (LogicException) {
                     $endChecks['h10'] = LogicException::class;
                  }
                  $R(code: 200, body: 'h10');
               }
            });
         };

         [$Conn5, $Sock5, $Peer5, $H25] = $newH2('10.60.5.1');
         fwrite(
            $Peer5,
            $headersFrame(1, 'POST', '/stream/end-outside', [], true)
            . $headersFrame(3, 'POST', '/stream/end-empty', [], true)
            . $headersFrame(5, 'POST', '/stream/end-early', [['content-type', 'application/grpc']], false)
         );
         $Conn5->reading($Sock5);
         $pumpReactor($Select, 6);
         $wire5 = $drain($Peer5);
         $s5Frames = [];
         foreach ($parseFrames($wire5) as $fr) {
            if ($fr['stream'] === 5) {
               $s5Frames[] = $fr;
            }
         }
         $s5EndHead = isset($s5Frames[0]) ? $decodeMap($s5Frames[0]['payload']) : [];
         $s5EndRst = (isset($s5Frames[1]) && $s5Frames[1]['type'] === HTTP2::FRAME_RST_STREAM)
            ? (unpack('N', $s5Frames[1]['payload'])[1] ?? -1)
            : -1;
         $streamEndH2Ok = count($s5Frames) === 2
            && $s5Frames[0]['type'] === HTTP2::FRAME_HEADERS
            && ($s5Frames[0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && isSet($s5EndHead['content-length']) === false
            && ($s5EndHead['content-type'] ?? '') === 'application/grpc'
            && ($s5EndHead['x-grpc-end'] ?? '') === 'yes'
            && ($s5EndHead['grpc-status'] ?? '') === '7'
            && ($s5EndHead['grpc-message'] ?? '') === 'permission denied'
            && $s5EndRst === Errors::None->value;
         $Conn5->close();

         // HTTP/1.1 Stream::end() -> chunked head + 0\r\n<trailers>\r\n
         [$Conn5h1, $Sock5h1, $Peer5h1] = $open('10.60.5.2');
         fwrite($Peer5h1, "POST /stream/end-h1 HTTP/1.1\r\nHost: localhost\r\nContent-Length: 0\r\n\r\n");
         $Conn5h1->reading($Sock5h1);
         $pumpReactor($Select, 6);
         $wire5h1 = $drain($Peer5h1);
         $streamEndH1Ok = str_contains($wire5h1, "Transfer-Encoding: chunked\r\n")
            && str_contains($wire5h1, 'Content-Length:') === false
            && str_contains($wire5h1, "Content-Type: application/grpc\r\n")
            && str_ends_with($wire5h1, "\r\n\r\n0\r\ngrpc-status: 12\r\ngrpc-message: unimplemented\r\n\r\n");
         $Conn5h1->close();

         // HTTP/1.0 Stream::end() -> throws LogicException
         [$Conn5h10, $Sock5h10, $Peer5h10] = $open('10.60.5.3');
         fwrite($Peer5h10, "POST /stream/end-h10 HTTP/1.0\r\nHost: localhost\r\nContent-Length: 0\r\n\r\n");
         $Conn5h10->reading($Sock5h10);
         $pumpReactor($Select, 6);
         $drain($Peer5h10);
         $Conn5h10->close();
         Decoder_HTTP2::$Streamed = null;

         yield new Assertion(
            description: '5: Stream::end() Trailers-Only works on HTTP/2 (single HEADERS+END_STREAM + early RST_STREAM(NO_ERROR) + 0 streams leak) and HTTP/1.1, and rejects HTTP/1.0 & invalid calls'
         )
            ->expect([
               'outside' => $endChecks['outside'] ?? null,
               'empty' => $endChecks['empty'] ?? null,
               'flags' => $endChecks['flags'] ?? null,
               'openAfterEnd' => $endChecks['openAfterEnd'] ?? null,
               'h2Ok' => $streamEndH2Ok,
               'h1Ok' => $streamEndH1Ok,
               'h10' => $endChecks['h10'] ?? null,
               'streamsDelta' => Response::$streams - $endStreamCountBefore,
            ])
            ->to->be([
               'outside' => LogicException::class,
               'empty' => InvalidArgumentException::class,
               'flags' => [true, true, $endStreamCountBefore],
               'openAfterEnd' => LogicException::class,
               'h2Ok' => true,
               'h1Ok' => true,
               'h10' => LogicException::class,
               'streamsDelta' => 0,
            ])
            ->assert();

         // ==================================================================
         // (6) R1-05 & F2: DEC-16 anti-slowloris hardening
         //     (a) <4 KiB trickle on active sibling does NOT renew incompleteSince
         //     (b) valid 4.2 KiB renewal arms idleDeadline > 0
         //     (c) 0-byte pre-latch sibling CANNOT promote post-latch (Vector A)
         //     (d) idleQuantum: 1 streamed route CANNOT bypass 4 KiB floor (Vector B)
         // ==================================================================
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(code: 200, body: 'ok');
         Request::$maxBodySize = 10_000;
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         // (6a & 6b): <4 KiB trickle fails to renew; 4.2 KiB renews & sets idleDeadline > 0
         [$Conn6a, $Sock6a, $Peer6a, $H26a] = $newH2('10.60.6.1');
         fwrite($Peer6a, $headersFrame(1, 'GET', '/a', [], true));
         $readAll($Conn6a, $Sock6a);
         $drain($Peer6a);
         $StreamAtProp->setValue($H26a, time() - 20);
         fwrite(
            $Peer6a,
            $headersFrame(3, 'POST', '/u', [], false)
            . $headersFrame(5, 'POST', '/u', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('a', 5_000))
         );
         $readAll($Conn6a, $Sock6a);
         $drain($Peer6a);
         fwrite($Peer6a, Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('q', 12_000)));
         $readAll($Conn6a, $Sock6a);
         $drain($Peer6a);
         $trickleAnchor = time() - 5;
         $IncompleteSinceProp->setValue($H26a, $trickleAnchor);
         // 100-byte trickle on active pre-latch stream 3 MUST NOT advance incompleteSince
         fwrite($Peer6a, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('t', 100)));
         $readAll($Conn6a, $Sock6a);
         $trickleNoRenew = $IncompleteSinceProp->getValue($H26a) === $trickleAnchor;
         // 4.2 KiB real progress on stream 3 renews AND keeps idleDeadline > 0
         fwrite($Peer6a, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('r', 4_200)));
         $readAll($Conn6a, $Sock6a);
         $renewIdleArmed = $IncompleteSinceProp->getValue($H26a) >= $trickleAnchor + 4
            && $IdleDeadlineProp->getValue($H26a) > 0;
         $Conn6a->close();

         // (6c) Vector A: 0-byte pre-latch stream 3 + stream 5 refused -> stream 3 sends
         //      two x 4.2 KiB post-latch -> MUST stay blocked & close with GOAWAY(idle timeout)
         [$Conn6c, $Sock6c, $Peer6c, $H26c] = $newH2('10.60.6.2');
         fwrite($Peer6c, $headersFrame(1, 'GET', '/a', [], true));
         $readAll($Conn6c, $Sock6c);
         $drain($Peer6c);
         $StreamAtProp->setValue($H26c, time() - 20);
         // Open stream 3 (0 bytes sent before latch!) and stream 5 (refused >10 KiB)
         fwrite(
            $Peer6c,
            $headersFrame(3, 'POST', '/zero-pre', [], false)
            . $headersFrame(5, 'POST', '/refuse', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('q', 12_000))
         );
         $readAll($Conn6c, $Sock6c);
         $wire6c = $drain($Peer6c);
         // Even if stream 3 sends two x 4.2 KiB after latch, connection was already closed (or rejects on guard)
         if ($Conn6c->rejected === false) {
            fwrite(
               $Peer6c,
               Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('x', 4_200))
               . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('y', 4_200))
            );
            $readAll($Conn6c, $Sock6c);
            $wire6c .= $drain($Peer6c);
         }
         $vecAGoaway = false;
         foreach ($parseFrames($wire6c) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY && str_contains($fr['payload'], 'idle timeout')) {
               $vecAGoaway = true;
            }
         }
         $Conn6c->close();

         // (6d) Vector B: streamed route with idleQuantum: 1 + 0 bytes pre-latch sending 1 byte
         //      (or even 5 KiB post-latch!) refreshes ONLY stream-level idleDeadline — NEVER
         //      connection-level incompleteSince / Connection->used or Bodies::check()!
         Decoder_HTTP2::$Streamed = Matcher::compile(['POST' => ['/stream/q1' => true]], [], null);
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            if ($Req->URI === '/stream/q1') {
               return $Res->defer(static function (Response $R, Request $Snap): void {
                  $Snap->Body->tune(idleTimeout: 30, idleQuantum: 1);
                  while ($Snap->Body->read() !== null) {
                  }
                  $R(code: 200, body: 'done');
               });
            }
            return $Res(code: 200, body: 'ok');
         };
         [$Conn6d, $Sock6d, $Peer6d, $H26d] = $newH2('10.60.6.3');
         fwrite($Peer6d, $headersFrame(1, 'GET', '/a', [], true));
         $readAll($Conn6d, $Sock6d);
         $drain($Peer6d);
         $StreamAtProp->setValue($H26d, time() - 20);
         fwrite($Peer6d, $headersFrame(3, 'POST', '/stream/q1', [], false));
         $readAll($Conn6d, $Sock6d);
         $pumpReactor($Select, 3);
         $drain($Peer6d);
         // Refusal on sibling stream 5 latches connection while stream 3 has 0 bytes
         fwrite(
            $Peer6d,
            $headersFrame(5, 'POST', '/refuse', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('q', 12_000))
         );
         $readAll($Conn6d, $Sock6d);
         $drain($Peer6d);
         $oldSince6d = time() - 10;
         $IncompleteSinceProp->setValue($H26d, $oldSince6d);
         $Conn6d->used = $oldSince6d;
         $s6d = $H26d->Streams[3] ?? null;
         $streamIdleBefore = (int) hrtime(true) + 1_000_000_000;
         if ($s6d !== null) {
            $s6d->idleDeadline = $streamIdleBefore;
         }
         // 1-byte DATA hits stream idleQuantum:1, MUST NOT advance connection incompleteSince/used or Bodies::check()
         fwrite($Peer6d, Frame::pack(HTTP2::FRAME_DATA, 0, 3, 'z'));
         $readAll($Conn6d, $Sock6d);
         $vecBStreamRefreshed = ($H26d->Streams[3]?->idleDeadline ?? 0) > $streamIdleBefore + 5_000_000_000;
         $vecBConnBlocked1B = $IncompleteSinceProp->getValue($H26d) === $oldSince6d
            && $Conn6d->used === $oldSince6d
            && $H26d->Bodies->check(3) === false;
         // Even 5 KiB post-latch on stream 3 (0 bytes pre-latch) stays blocked by frozen latchedProgressed
         fwrite($Peer6d, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('z', 5_000)));
         $readAll($Conn6d, $Sock6d);
         $vecBConnBlocked5K = $IncompleteSinceProp->getValue($H26d) === $oldSince6d
            && $Conn6d->used === $oldSince6d
            && $H26d->Bodies->check(3) === false;
         $Conn6d->close();
         Decoder_HTTP2::$Streamed = null;
         Request::$maxBodySize = $oldMaxBodySize;

         yield new Assertion(
            description: '6: R1-05/F2 DEC-16 hardening blocks <4 KiB trickles, arms idleDeadline on renewal, blocks 0-byte pre-latch promotion (Vector A) and idleQuantum:1 slow-loris (Vector B)'
         )
            ->expect([
               'trickleNoRenew' => $trickleNoRenew,
               'renewIdleArmed' => $renewIdleArmed,
               'vecAGoaway' => $vecAGoaway && $Conn6c->rejected,
               'vecBOk' => $vecBStreamRefreshed && $vecBConnBlocked1B && $vecBConnBlocked5K,
            ])
            ->to->be([
               'trickleNoRenew' => true,
               'renewIdleArmed' => true,
               'vecAGoaway' => true,
               'vecBOk' => true,
            ])
            ->assert();

         // ==================================================================
         // (7) F1/F3/R1-19/R1-20: Overflowing request trailers, overflowing late
         //     trailers, RST_STREAM consuming endedTrailers, and saturated 431 cap
         // ==================================================================
         $oldList7 = Decoder_HTTP2::$list;
         $oldStreams7 = Decoder_HTTP2::$streams;
         Decoder_HTTP2::$list = 256;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(
            code: 200,
            body: 't=' . ($Req->Header->get('x-ot-sync') ?? 'none')
         );
         [$Conn7, $Sock7, $Peer7, $H27] = $newH2('10.60.7.1');
         // 7a: Open stream 1, send overflowing trailing HEADERS (>256 B) with post-overflow dynamic index 62 -> RST_STREAM(PROTOCOL_ERROR), HPACK synced
         $overTrailBlock = HPACK::encode([['x-big-t', str_repeat('t', 300)]]) . "\x40\x09x-ot-sync\x04sync";
         fwrite(
            $Peer7,
            $headersFrame(1, 'POST', '/open', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, 0, 1, 'hi')
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $overTrailBlock)
         );
         $readAll($Conn7, $Sock7);
         $wire7a = $drain($Peer7);
         $otRstProto = false;
         $otGoaway = false;
         foreach ($parseFrames($wire7a) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $otGoaway = true;
            }
            if ($fr['stream'] === 1 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Protocol->value) {
               $otRstProto = true;
            }
         }
         // Stream 3 references dynamic index 62 inserted by stream 1's overflowing trailers!
         Decoder_HTTP2::$list = 16_384;
         fwrite($Peer7, Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            3,
            HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/check'], [':authority', 'localhost']]) . "\xbe"
         ));
         $readAll($Conn7, $Sock7);
         $wire7b = $drain($Peer7);
         $otSyncedBody = '';
         foreach ($parseFrames($wire7b) as $fr) {
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_DATA) {
               $otSyncedBody .= $fr['payload'];
            }
         }

         // 7b: Overflowing late trailer after head reset -> charges churn, drops cleanly without GOAWAY
         Decoder_HTTP2::$list = 256;
         $churnBefore7b = $ChurnProp->getValue($H27);
         fwrite(
            $Peer7,
            $headersFrame(5, 'POST', '/bad', [['connection', 'close']], false)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, HPACK::encode([['x-big-late', str_repeat('l', 300)]]))
         );
         $readAll($Conn7, $Sock7);
         $wire7c = $drain($Peer7);
         $lateOverNoGoaway = $Conn7->rejected === false;
         foreach ($parseFrames($wire7c) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $lateOverNoGoaway = false;
            }
         }
         $lateOverChurned = $ChurnProp->getValue($H27) >= $churnBefore7b + 2;

         // 7c (R1-19): head reset -> peer RST_STREAM consumes endedTrailers -> subsequent late HEADERS trips GOAWAY(PROTOCOL_ERROR)
         Decoder_HTTP2::$list = 16_384;
         fwrite(
            $Peer7,
            $headersFrame(7, 'POST', '/bad2', [['connection', 'close']], false)
            . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 7, pack('N', Errors::Cancel->value))
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, HPACK::encode([['x-after-rst', '1']]))
         );
         $readAll($Conn7, $Sock7);
         $wire7d = $drain($Peer7);
         $rstConsumedGoaway = false;
         foreach ($parseFrames($wire7d) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_GOAWAY && str_contains($fr['payload'], 'invalid stream id')) {
               $rstConsumedGoaway = true;
            }
         }
         $Conn7->close();

         // 7d (R1-20): Saturated opened >= static::$streams + overflowing HEADERS -> RST_STREAM(REFUSED_STREAM), NOT 431
         Decoder_HTTP2::$list = 256;
         Decoder_HTTP2::$streams = 1;
         [$Conn7d, $Sock7d, $Peer7d, $H27d] = $newH2('10.60.7.2');
         fwrite(
            $Peer7d,
            $headersFrame(1, 'POST', '/hold', [], false)
            . $headersFrame(3, 'GET', '/over', [['x-huge', str_repeat('h', 300)]], true)
         );
         $readAll($Conn7d, $Sock7d);
         $wire7e = $drain($Peer7d);
         $satRefused = false;
         $satGot431 = false;
         foreach ($parseFrames($wire7e) as $fr) {
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::RefusedStream->value) {
               $satRefused = true;
            }
            if ($fr['stream'] === 3 && $fr['type'] === HTTP2::FRAME_HEADERS && ($decodeMap($fr['payload'])[':status'] ?? '') === '431') {
               $satGot431 = true;
            }
         }
         $Conn7d->close();
         Decoder_HTTP2::$list = $oldList7;
         Decoder_HTTP2::$streams = $oldStreams7;

         yield new Assertion(
            description: '7: F1/F3/R1-19/R1-20 overflowing open & late trailers sync HPACK/charge churn, peer RST_STREAM consumes endedTrailers, and saturated overflow emits REFUSED_STREAM'
         )
            ->expect([
               'otRstProto' => $otRstProto && $otGoaway === false,
               'otSyncedBody' => $otSyncedBody,
               'lateOverOk' => $lateOverNoGoaway && $lateOverChurned,
               'rstConsumedGoaway' => $rstConsumedGoaway,
               'satRefused' => $satRefused && $satGot431 === false,
            ])
            ->to->be([
               'otRstProto' => true,
               'otSyncedBody' => 't=sync',
               'lateOverOk' => true,
               'rstConsumedGoaway' => true,
               'satRefused' => true,
            ])
            ->assert();

         // ==================================================================
         // (8) F6/R1-04/R1-07/R1-10/R1-12: Buffered $Response->trailers edge matrix
         // ==================================================================
         [$Conn8, $Sock8, $Peer8, $H28] = $newH2('10.60.8.1');
         // 8a: HTTP/2 HEAD with trailers (emits HEADERS(END_STREAM) with CL, no trailers/DATA)
         //     + empty-body ['grpc-status' => '0'] Trailers-Only
         //     + small body with custom trailer (cached on repeat)
         SAPI::$Handler = static function (Request $Req, Response $Res): Response {
            if ($Req->method === 'HEAD') {
               $Res->trailers = ['grpc-status' => '0'];
               return $Res(code: 200, body: 'head-body');
            }
            if ($Req->URI === '/empty-ok') {
               $Res->Header->set('Content-Type', 'application/grpc');
               $Res->trailers = ['grpc-status' => '0'];
               return $Res(code: 200, body: '');
            }
            $Res->Header->set('Content-Type', 'application/grpc');
            $Res->trailers = ['x-custom' => 'val'];
            return $Res(code: 200, body: 'abc');
         };
         fwrite(
            $Peer8,
            $headersFrame(1, 'HEAD', '/h', [], true)
            . $headersFrame(3, 'POST', '/empty-ok', [], true)
            . $headersFrame(5, 'POST', '/custom', [], true)
         );
         $readAll($Conn8, $Sock8);
         $wire8 = $drain($Peer8);
         $byS8 = [];
         foreach ($parseFrames($wire8) as $fr) {
            $byS8[$fr['stream']][] = $fr;
         }
         $h2HeadMap = isset($byS8[1][0]) ? $decodeMap($byS8[1][0]['payload']) : [];
         $h2HeadOk = count($byS8[1] ?? []) === 1
            && ($h2HeadMap['content-length'] ?? '') === '9'
            && isSet($h2HeadMap['grpc-status']) === false;
         $emptyOkMap = isset($byS8[3][0]) ? $decodeMap($byS8[3][0]['payload']) : [];
         $emptyOkTrailersOnly = count($byS8[3] ?? []) === 1
            && ($byS8[3][0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
            && isSet($emptyOkMap['content-length']) === false
            && ($emptyOkMap['grpc-status'] ?? '') === '0';
         $customTrailMap = isset($byS8[5][2]) ? $decodeMap($byS8[5][2]['payload']) : [];
         $customBodyOk = count($byS8[5] ?? []) === 3
            && ($byS8[5][1]['payload'] ?? '') === 'abc'
            && ($customTrailMap['x-custom'] ?? '') === 'val';

         // 8b: R1-04 status guards (204, 304, 100) on HTTP/2 & HTTP/1.1 + HTTP/1.0 refusal + HTTP/1.1 HEAD
         $CodeProp = new ReflectionProperty(Response::class, 'code');
         $h2BadStatuses = [];
         foreach ([100, 204, 304] as $badCode) {
            $RBad = new Response(code: 200, body: '');
            $RBad->trailers = ['grpc-status' => '0'];
            $ReqBad = new Request;
            $ReqBad->method = 'POST';
            $ReqBad->stream = 9;
            $lBad = null;
            try {
               Encoder_HTTP2::frame($RBad, $badCode, $ReqBad, [], $Conn8, $lBad);
               $h2BadStatuses[$badCode] = 'no-throw';
            }
            catch (LogicException) {
               $h2BadStatuses[$badCode] = LogicException::class;
            }
         }
         $h1BadStatuses = [];
         foreach ([100, 204, 304] as $badCode) {
            $ReqH1 = new Request;
            $ReqH1->method = 'POST';
            $ReqH1->protocol = 'HTTP/1.1';
            $ReqH1->stream = 0;
            $ResH1 = new Response;
            $ResH1->reset($Conn8, $ReqH1);
            if ($badCode >= 200) {
               $ResH1(code: $badCode, body: '');
            }
            else {
               $CodeProp->setValue($ResH1, $badCode);
            }
            $ResH1->trailers = ['x-t' => '1'];
            $lH1 = null;
            try {
               $ResH1->encode($Conn8, $lH1);
               $h1BadStatuses[$badCode] = 'no-throw';
            }
            catch (LogicException) {
               $h1BadStatuses[$badCode] = LogicException::class;
            }
         }
         $ReqH10 = new Request;
         $ReqH10->method = 'POST';
         $ReqH10->protocol = 'HTTP/1.0';
         $ReqH10->stream = 0;
         $ResH10 = new Response;
         $ResH10->reset($Conn8, $ReqH10);
         $ResH10(code: 200, body: 'x');
         $ResH10->trailers = ['x-t' => '1'];
         $lH10 = null;
         $h10BufferedThrew = false;
         try {
            $ResH10->encode($Conn8, $lH10);
         }
         catch (LogicException) {
            $h10BufferedThrew = true;
         }
         $ReqH1Head = new Request;
         $ReqH1Head->method = 'HEAD';
         $ReqH1Head->protocol = 'HTTP/1.1';
         $ReqH1Head->stream = 0;
         $ResH1Head = new Response;
         $ResH1Head->reset($Conn8, $ReqH1Head);
         $ResH1Head(code: 200, body: 'head-body');
         $ResH1Head->trailers = ['grpc-status' => '0'];
         $lH1H = null;
         $h1HeadWire = $ResH1Head->encode($Conn8, $lH1H);
         $h1HeadOk = str_contains($h1HeadWire, "Content-Length: 9\r\n")
            && str_contains($h1HeadWire, 'grpc-status') === false;

         // 8c: Response::stash() refuses caching when $Response->trailers !== [] (and caches when [])
         Cache::flush();
         $ReqStash = new Request;
         $rawStash = "GET /stash-test HTTP/1.1\r\nHost: localhost\r\n\r\n";
         $ReqStash->decode($Conn8, $rawStash, strlen($rawStash));
         $ResStash = new Response;
         $ResStash->reset($Conn8, $ReqStash);
         $ResStash(code: 200, body: 'ok');
         $ResStash->cache = 60;
         $ResStash->trailers = ['grpc-status' => '0'];
         $stashKey = Cache::compose($ReqStash);
         $ResStash->stash("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
         $stashRefusedWithTrailers = Cache::fetch($stashKey) === null;
         $ResStash->trailers = [];
         $ResStash->cache = 60;
         $ResStash->stash("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
         $stashAllowedWithoutTrailers = Cache::fetch($stashKey) !== null;
         Cache::flush();
         $stashRefused = $stashRefusedWithTrailers && $stashAllowedWithoutTrailers;

         // 8d (R1-10): Failed file queue emits plain 500 + content-length: 0, NEVER grpc-status: 0
         fwrite($Peer8, $headersFrame(7, 'POST', '/missing-file', [], true));
         $H28->outbox = '';
         $readAll($Conn8, $Sock8);
         $drain($Peer8);
         // Drive Encoder_HTTP2::frame() directly on a fresh stream with an invalid file entry
         $H28->decode($Conn8, $headersFrame(9, 'POST', '/q-fail', [], true), strlen($headersFrame(9, 'POST', '/q-fail', [], true)));
         $ResQFail = new Response(code: 200, body: '');
         $ResQFail->Header->set('Content-Type', 'application/grpc');
         $ResQFail->trailers = ['grpc-status' => '0'];
         $ReqQFail = new Request;
         $ReqQFail->method = 'POST';
         $ReqQFail->stream = 9;
         $lQF = null;
         $qFailWire = Encoder_HTTP2::frame(
            $ResQFail,
            200,
            $ReqQFail,
            [['file' => '/nonexistent/path/missing.bin', 'identity' => 'invalid']],
            $Conn8,
            $lQF
         );
         $qFailFrames = $parseFrames($qFailWire);
         $qFailMap = isset($qFailFrames[0]) ? $decodeMap($qFailFrames[0]['payload']) : [];
         $qFailOk = count($qFailFrames) === 1
            && ($qFailMap[':status'] ?? '') === '500'
            && ($qFailMap['content-length'] ?? '') === '0'
            && isSet($qFailMap['grpc-status']) === false;

         // 8e (R1-07): Response::$trailers #[Secret] redaction in var_dump() + #[SensitiveParameter] in trace
         $secretVal = 'SUPER-SECRET-GRPC-TOKEN-R107';
         $ResSec = new Response(code: 200, body: 'ok');
         $ResSec->trailers = ['x-token-bin' => $secretVal];
         ob_start();
         var_dump($ResSec);
         $dumpSec = (string) ob_get_clean();
         $secretDumpOk = str_contains($dumpSec, $secretVal) === false && str_contains($dumpSec, Secret::MASK);
         $sensitiveTraceOk = false;
         try {
            Writer::validate(['Invalid-Header' => $secretVal]);
         }
         catch (InvalidArgumentException $E) {
            $sensitiveTraceOk = str_contains($E->getTraceAsString(), $secretVal) === false;
         }
         $Conn8->close();

         yield new Assertion(
            description: '8: F6/R1-04/R1-07/R1-10/R1-12 buffered trailers HEAD, 100/204/304/HTTP1.0 guards, stash() refusal, empty grpc-status:0, failed file queue 500, and Secret/SensitiveParameter redaction'
         )
            ->expect([
               'h2HeadOk' => $h2HeadOk,
               'emptyOkTrailersOnly' => $emptyOkTrailersOnly,
               'customBodyOk' => $customBodyOk,
               'h2BadStatuses' => $h2BadStatuses,
               'h1BadStatuses' => $h1BadStatuses,
               'h10BufferedThrew' => $h10BufferedThrew,
               'h1HeadOk' => $h1HeadOk,
               'stashRefused' => $stashRefused,
               'qFailOk' => $qFailOk,
               'secretDumpOk' => $secretDumpOk,
               'sensitiveTraceOk' => $sensitiveTraceOk,
            ])
            ->to->be([
               'h2HeadOk' => true,
               'emptyOkTrailersOnly' => true,
               'customBodyOk' => true,
               'h2BadStatuses' => [100 => LogicException::class, 204 => LogicException::class, 304 => LogicException::class],
               'h1BadStatuses' => [100 => LogicException::class, 204 => LogicException::class, 304 => LogicException::class],
               'h10BufferedThrew' => true,
               'h1HeadOk' => true,
               'stashRefused' => true,
               'qFailOk' => true,
               'secretDumpOk' => true,
               'sensitiveTraceOk' => true,
            ])
            ->assert();

         // ==================================================================
         // (9) F8 & F9: Stream::end() edge matrix + Reader::tune() supply replenish & wallTimeout
         // ==================================================================
         $f8 = [];
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$f8): Response {
            return $Res->defer(static function (Response $R, Request $Snap) use (&$f8): void {
               if ($Snap->URI === '/f8/non-early') {
                  $R->Stream->end(['grpc-status' => '12', 'grpc-message' => 'unimplemented'], 'application/grpc');
                  // End twice -> LogicException
                  try {
                     $R->Stream->end(['grpc-status' => '0']);
                     $f8['twice'] = 'no-throw';
                  }
                  catch (LogicException) {
                     $f8['twice'] = LogicException::class;
                  }
                  // Parking after Stream::end() still works cleanly
                  $R->sleep(0.01);
                  $f8['parkedAfter'] = true;
                  return;
               }
               if ($Snap->URI === '/f8/after-open') {
                  $R->Stream->open('text/plain');
                  try {
                     $R->Stream->end(['grpc-status' => '0']);
                     $f8['afterOpen'] = 'no-throw';
                  }
                  catch (LogicException) {
                     $f8['afterOpen'] = LogicException::class;
                  }
                  $R->Stream->close();
                  return;
               }
               if ($Snap->URI === '/f8/guards') {
                  try {
                     $R->Stream->end(['grpc-status' => '0'], code: 204);
                  }
                  catch (LogicException) {
                     $f8['code204'] = LogicException::class;
                  }
                  try {
                     $R->Stream->end(['grpc-status' => '0'], type: "bad\r\ntype");
                  }
                  catch (InvalidArgumentException) {
                     $f8['badType'] = InvalidArgumentException::class;
                  }
                  try {
                     $R->Stream->end(['grpc-status' => '0'], headers: ["Bad\r\nName" => 'v']);
                  }
                  catch (InvalidArgumentException) {
                     $f8['badHeader'] = InvalidArgumentException::class;
                  }
                  try {
                     $R->Stream->end(['Bad-Trailer' => '1']);
                  }
                  catch (InvalidArgumentException) {
                     $f8['badTrailer'] = InvalidArgumentException::class;
                  }
                  $R(code: 200, body: 'guards-ok');
               }
            });
         };
         [$Conn9, $Sock9, $Peer9, $H29] = $newH2('10.60.9.1');
         fwrite(
            $Peer9,
            $headersFrame(1, 'POST', '/f8/non-early', [], true)
            . $headersFrame(3, 'POST', '/f8/after-open', [], true)
            . $headersFrame(5, 'POST', '/f8/guards', [], true)
         );
         $readAll($Conn9, $Sock9);
         $pumpReactor($Select, 12);
         $wire9 = $drain($Peer9);
         $s1f9 = [];
         foreach ($parseFrames($wire9) as $fr) {
            if ($fr['stream'] === 1) {
               $s1f9[] = $fr;
            }
         }
         $nonEarlyOk = count($s1f9) === 1
            && $s1f9[0]['type'] === HTTP2::FRAME_HEADERS
            && ($s1f9[0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
         $Conn9->close();

         // F9: exhaust stream supply on idleTimeout: 0 tuned stream -> trigger $Replenish -> idleDeadline stays 0;
         //     tune(wallTimeout: 5) updates $Stream->deadline into [now+4s, now+6s]
         Decoder_HTTP2::$Streamed = Matcher::compile(['POST' => ['/f9/tune' => true]], [], null);
         $f9ReadDone = false;
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$f9ReadDone): Response {
            return $Res->defer(static function (Response $R, Request $Snap) use (&$f9ReadDone): void {
               $Snap->Body->tune(wallTimeout: 5, idleTimeout: 0);
               $got = 0;
               while ($got < 65_535 && ($chunk = $Snap->Body->read()) !== null) {
                  $got += strlen($chunk);
               }
               $f9ReadDone = $got === 65_535;
               $R(code: 200, body: 'tuned');
            });
         };
         [$Conn9b, $Sock9b, $Peer9b, $H29b] = $newH2('10.60.9.2');
         fwrite($Peer9b, $headersFrame(1, 'POST', '/f9/tune', [], false));
         $readAll($Conn9b, $Sock9b);
         $pumpReactor($Select, 3);
         $s9 = $H29b->Streams[1] ?? null;
         $nowNs = (int) hrtime(true);
         $wallBoundsOk = $s9 !== null
            && $s9->deadline >= $nowNs + 3_000_000_000
            && $s9->deadline <= $nowNs + 6_500_000_000;
         // Fill all 65,535 bytes of stream receive window (in 16 KiB DATA frames) so supply hits 0, then Fiber read() triggers $Replenish
         $rem9 = 65_535;
         while ($rem9 > 0) {
            $take = min(16_384, $rem9);
            fwrite($Peer9b, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('s', $take)));
            $rem9 -= $take;
         }
         $readAll($Conn9b, $Sock9b);
         $pumpReactor($Select, 6);
         $idleStillZero = ($H29b->Streams[1]?->idleDeadline ?? 0) === 0;
         $Conn9b->close();
         Decoder_HTTP2::$Streamed = null;

         yield new Assertion(
            description: '9: F8/F9 Stream::end() non-early/guards/post-end-park and Reader::tune() supply-replenish + wallTimeout:5 bounds'
         )
            ->expect([
               'nonEarlyOk' => $nonEarlyOk,
               'twice' => $f8['twice'] ?? null,
               'parkedAfter' => $f8['parkedAfter'] ?? false,
               'afterOpen' => $f8['afterOpen'] ?? null,
               'code204' => $f8['code204'] ?? null,
               'badType' => $f8['badType'] ?? null,
               'badHeader' => $f8['badHeader'] ?? null,
               'badTrailer' => $f8['badTrailer'] ?? null,
               'wallBoundsOk' => $wallBoundsOk,
               'f9ReadDone' => $f9ReadDone,
               'idleStillZero' => $idleStillZero,
            ])
            ->to->be([
               'nonEarlyOk' => true,
               'twice' => LogicException::class,
               'parkedAfter' => true,
               'afterOpen' => LogicException::class,
               'code204' => LogicException::class,
               'badType' => InvalidArgumentException::class,
               'badHeader' => InvalidArgumentException::class,
               'badTrailer' => InvalidArgumentException::class,
               'wallBoundsOk' => true,
               'f9ReadDone' => true,
               'idleStillZero' => true,
            ])
            ->assert();

         // ==================================================================
         // (10) R1-06a & R1-13: Single-packet inline buffered POST zero-stream
         //      fast lane + grpc-accept-encoding memo + all fallbacks + materialize()
         //      length preservation + connection WINDOW_UPDATE replenishment
         // ==================================================================
         $SyncStreamProp = new ReflectionProperty(Decoder_HTTP2::class, 'syncStream');
         $RawStreamsProp = new ReflectionProperty(Decoder_HTTP2::class, 'RawStreams');
         $MemoProp10 = new ReflectionProperty(Decoder_HTTP2::class, 'memo');

         $r10 = [];
         [$Conn10, $Sock10, $Peer10, $H210] = $newH2('10.60.10.1');
         SAPI::$Handler = static function (Request $Req, Response $Res) use ($H210, $SyncStreamProp, $RawStreamsProp, &$r10): Response {
            $tag = $Req->URI;
            $r10[$tag] = [
               'sync' => $SyncStreamProp->getValue($H210) !== 0,
               'rawEmpty' => $RawStreamsProp->getValue($H210) === [],
               'body' => $Req->Body->raw,
            ];
            if ($tag === '/grpc/materialize') {
               // Trigger lazy materialization mid-handler & inspect declared Stream::$length
               $Mat = $H210->Streams[$Req->stream] ?? null;
               $r10['matLength'] = $Mat?->length;
            }
            if ($tag === '/grpc/getsum') {
               $Res->Header->set('Content-Type', 'application/grpc');
               $Res->trailers = ['grpc-status' => '0'];
               return $Res(code: 200, body: "\x00\x00\x00\x00\x02\x08\x2a");
            }
            return $Res(code: 200, body: 'len=' . strlen($Req->Body->raw));
         };

         $grpcPost = static fn (int $sid, string $path, string $body, array $extra = []): string => $headersFrame(
            $sid,
            'POST',
            $path,
            array_merge([['content-type', 'application/grpc'], ['grpc-accept-encoding', 'identity']], $extra),
            false
         ) . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $body);

         // 10a: 2 consecutive single-packet unary gRPC POSTs -> both take sync fast lane, 2nd promotes $memo (R1-13)
         $payload9 = "\x00\x00\x00\x00\x04\x08\x15\x10\x15";
         fwrite($Peer10, $grpcPost(1, '/grpc/getsum', $payload9));
         $readAll($Conn10, $Sock10);
         $drain($Peer10);
         fwrite($Peer10, $grpcPost(3, '/grpc/getsum', $payload9));
         $readAll($Conn10, $Sock10);
         $wire10a = $drain($Peer10);
         $memoAfterGrpc = $MemoProp10->getValue($H210);
         $grpcSyncOk = ($r10['/grpc/getsum']['sync'] ?? false) === true
            && ($r10['/grpc/getsum']['rawEmpty'] ?? false) === true
            && ($r10['/grpc/getsum']['body'] ?? '') === $payload9
            && is_array($memoAfterGrpc)
            && is_array($memoAfterGrpc[11]);

         // 10b: Mismatched content-length -> falls back to Stream -> RST_STREAM(PROTOCOL_ERROR)
         fwrite($Peer10, $grpcPost(5, '/grpc/bad-cl', $payload9, [['content-length', '20']]));
         $readAll($Conn10, $Sock10);
         $wire10b = $drain($Peer10);
         $badClRst = false;
         foreach ($parseFrames($wire10b) as $fr) {
            if ($fr['stream'] === 5 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::Protocol->value) {
               $badClRst = true;
            }
         }

         // 10c: Padded DATA -> falls back to Stream and delivers unpadded body
         fwrite(
            $Peer10,
            $headersFrame(7, 'POST', '/grpc/padded', [['content-type', 'application/grpc']], false)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED | HTTP2::FLAG_END_STREAM, 7, "\x03abc\x00\x00\x00")
         );
         $readAll($Conn10, $Sock10);
         $drain($Peer10);
         $paddedFallbackOk = ($r10['/grpc/padded']['sync'] ?? true) === false
            && ($r10['/grpc/padded']['body'] ?? '') === 'abc';

         // 10d: JSON body -> falls back to Stream so Request::check() runs
         fwrite(
            $Peer10,
            $headersFrame(9, 'POST', '/json', [['content-type', 'application/json']], false)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 9, '{"ok":1}')
         );
         $readAll($Conn10, $Sock10);
         $drain($Peer10);
         $jsonFallbackOk = ($r10['/json']['sync'] ?? true) === false
            && ($r10['/json']['body'] ?? '') === '{"ok":1}';

         // 10e: Multipart -> falls back to Stream
         $mpBody = "--b10\r\nContent-Disposition: form-data; name=\"k\"\r\n\r\nv\r\n--b10--\r\n";
         fwrite(
            $Peer10,
            $headersFrame(11, 'POST', '/mp', [['content-type', 'multipart/form-data; boundary=b10']], false)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 11, $mpBody)
         );
         $readAll($Conn10, $Sock10);
         $drain($Peer10);
         $mpFallbackOk = ($r10['/mp']['sync'] ?? true) === false;

         // 10f: Split-packet POST -> falls back to Stream
         fwrite($Peer10, $headersFrame(13, 'POST', '/split', [['content-type', 'application/grpc']], false));
         $readAll($Conn10, $Sock10);
         fwrite($Peer10, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 13, 'part'));
         $readAll($Conn10, $Sock10);
         $drain($Peer10);
         $splitFallbackOk = ($r10['/split']['sync'] ?? true) === false
            && ($r10['/split']['body'] ?? '') === 'part';

         // 10g: Mid-handler materialize() preserves declared content-length (9, NOT 0!)
         fwrite($Peer10, $grpcPost(15, '/grpc/materialize', $payload9, [['content-length', '9']]));
         $readAll($Conn10, $Sock10);
         $drain($Peer10);
         $matLengthOk = ($r10['matLength'] ?? -1) === 9;

         // 10h: Connection WINDOW_UPDATE replenishment across single-packet inline POSTs (> 32 KiB)
         $gotConnWu = false;
         $sidWu = 17;
         $chunk4k = str_repeat('w', 4_096);
         for ($k = 0; $k < 10; $k++, $sidWu += 2) {
            fwrite($Peer10, $grpcPost($sidWu, '/grpc/wu', $chunk4k));
            $readAll($Conn10, $Sock10);
            foreach ($parseFrames($drain($Peer10)) as $fr) {
               if ($fr['stream'] === 0 && $fr['type'] === HTTP2::FRAME_WINDOW_UPDATE) {
                  $gotConnWu = true;
               }
            }
         }

         // 10i: Streamed route -> falls back cleanly to Reader even in a single packet
         Decoder_HTTP2::$Streamed = Matcher::compile(['POST' => ['/stream/inline' => true]], [], null);
         $streamFallbackBody = '';
         SAPI::$Handler = static function (Request $Req, Response $Res) use (&$streamFallbackBody): Response {
            return $Res->defer(static function (Response $R, Request $Snap) use (&$streamFallbackBody): void {
               while (($c = $Snap->Body->read()) !== null) {
                  $streamFallbackBody .= $c;
               }
               $R(code: 200, body: 's');
            });
         };
         fwrite($Peer10, $grpcPost($sidWu, '/stream/inline', 'stream-inline-ok'));
         $readAll($Conn10, $Sock10);
         $pumpReactor($Select, 6);
         $drain($Peer10);
         $Conn10->close();
         Decoder_HTTP2::$Streamed = null;

         yield new Assertion(
            description: '10: R1-06a/R1-13 single-packet inline buffered POST sync lane, grpc-accept-encoding memo, all fallbacks (CL mismatch, padded, JSON, multipart, split, streamed), materialize() length, and connection WINDOW_UPDATE'
         )
            ->expect([
               'grpcSyncOk' => $grpcSyncOk,
               'badClRst' => $badClRst,
               'paddedFallbackOk' => $paddedFallbackOk,
               'jsonFallbackOk' => $jsonFallbackOk,
               'mpFallbackOk' => $mpFallbackOk,
               'splitFallbackOk' => $splitFallbackOk,
               'matLengthOk' => $matLengthOk,
               'gotConnWu' => $gotConnWu,
               'streamFallbackBody' => $streamFallbackBody,
            ])
            ->to->be([
               'grpcSyncOk' => true,
               'badClRst' => true,
               'paddedFallbackOk' => true,
               'jsonFallbackOk' => true,
               'mpFallbackOk' => true,
               'splitFallbackOk' => true,
               'matLengthOk' => true,
               'gotConnWu' => true,
               'streamFallbackBody' => 'stream-inline-ok',
            ])
            ->assert();

         // ==================================================================
         // (11) R2-T1: SensitiveParameter reflection across all 6 R1-07 methods,
         //      R1-12 trailer-cache secret/-bin exclusion & array non-collision,
         //      R1-06b $AdmitDirect budget refusal, R2-01 zero-leak + failed
         //      TooLarge sibling() exclusion, and R2-05 HTTP/1.1 mode guards
         // ==================================================================
         // 11a: ReflectionMethod SensitiveParameter::class across all 6 R1-07 methods
         $sensitiveSpecs = [
            [Response::class, 'finish', ['trailers', 'headers']],
            [ResponseStream::class, 'end', ['trailers', 'headers']],
            [ResponseStream::class, 'close', ['trailers']],
            [Writer::class, '__construct', ['trailers']],
            [Writer::class, 'validate', ['trailers']],
            [Writer::class, 'close', ['trailers']],
         ];
         $sensitiveAttrsOk = true;
         foreach ($sensitiveSpecs as [$cls, $method, $expectedParams]) {
            $Rm = new ReflectionMethod($cls, $method);
            $byName = [];
            foreach ($Rm->getParameters() as $param) {
               $byName[$param->getName()] = $param;
            }
            foreach ($expectedParams as $pName) {
               if (
                  isSet($byName[$pName]) === false
                  || count($byName[$pName]->getAttributes(SensitiveParameter::class)) === 0
               ) {
                  $sensitiveAttrsOk = false;
               }
            }
         }

         // 11b (R1-12): Trailer cache skips HTTP::SECRET_HEADERS & *-bin and never collides
         //      between ['a' => '1'] and ['a' => ['1', '2']]
         $CachedTrailersProp = new ReflectionProperty(Encoder_HTTP2::class, 'cachedTrailers');
         [$Conn11, $Sock11, $Peer11, $H211] = $newH2('10.60.11.1');
         $emitTrailerTest = static function (int $sid, array $trailers) use ($Conn11, $H211, $headersFrame): string {
            $hdr = $headersFrame($sid, 'POST', '/t11', [['content-type', 'application/grpc']], true);
            $H211->decode($Conn11, $hdr, strlen($hdr));
            $Res = new Response(code: 200, body: '');
            $Res->Header->set('Content-Type', 'application/grpc');
            $Res->trailers = $trailers;
            $Req = new Request;
            $Req->method = 'POST';
            $Req->stream = $sid;
            $len = null;
            return Encoder_HTTP2::frame($Res, 200, $Req, [], $Conn11, $len);
         };
         $Dec11 = new HPACK;
         $wire11_1 = $emitTrailerTest(1, ['grpc-status' => '12', 'grpc-message' => 'unimplemented']);
         $cachedAfterErr = $CachedTrailersProp->getValue();
         $wire11_3 = $emitTrailerTest(3, ['grpc-status-details-bin' => 'YmFk']);
         $cachedAfterBin = $CachedTrailersProp->getValue();
         $wire11_5 = $emitTrailerTest(5, ['x-api-key' => 'secret-k']);
         $cachedAfterSecret = $CachedTrailersProp->getValue();
         $wireSingleA = $emitTrailerTest(7, ['a' => '1']);
         $cachedAfterSingleA = $CachedTrailersProp->getValue();
         $wireMultiA = $emitTrailerTest(9, ['a' => ['1', '2']]);
         $cachedAfterMultiA = $CachedTrailersProp->getValue();
         foreach ([$wire11_1, $wire11_3, $wire11_5] as $w11) {
            foreach ($parseFrames($w11) as $f11) {
               if ($f11['type'] === HTTP2::FRAME_HEADERS) {
                  $Dec11->decode($f11['payload'], 16384);
               }
            }
         }
         $singleAFrames = $parseFrames($wireSingleA);
         foreach ($singleAFrames as $f11) {
            if ($f11['type'] === HTTP2::FRAME_HEADERS) {
               $Dec11->decode($f11['payload'], 16384);
            }
         }
         $multiAFrames = $parseFrames($wireMultiA);
         $multiAFields = isset($multiAFrames[0]) ? ($Dec11->decode($multiAFrames[0]['payload'], 16384) ?? []) : [];
         $aVals = [];
         foreach ($multiAFields as [$fn, $fv]) {
            if ($fn === 'a') {
               $aVals[] = $fv;
            }
         }
         $r112CacheOk = $cachedAfterErr === ['grpc-status' => '12', 'grpc-message' => 'unimplemented']
            && $cachedAfterBin === $cachedAfterErr
            && $cachedAfterSecret === $cachedAfterErr
            && $cachedAfterSingleA === ['a' => '1']
            && $cachedAfterMultiA === ['a' => '1']
            && $aVals === ['1', '2']
            && isset($singleAFrames[0]);

         // 11c (R1-06b): $AdmitDirect budget refusal on materialized direct response
         $oldMaxPending11 = TCP_Server_CLI::$maxPendingBytes;
         // Split packet so stream 11 is materialized in RawStreams (NOT syncStream)
         $h11 = $headersFrame(11, 'POST', '/admit-direct', [['content-type', 'application/grpc']], false);
         $d11 = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 11, 'ok');
         $H211->decode($Conn11, $h11, strlen($h11));
         $H211->decode($Conn11, $d11, strlen($d11));
         $ResAdmit = new Response(code: 200, body: str_repeat('B', 4_096));
         $ResAdmit->Header->set('Content-Type', 'application/grpc');
         $ResAdmit->trailers = ['grpc-status' => '0'];
         $ReqAdmit = new Request;
         $ReqAdmit->method = 'POST';
         $ReqAdmit->stream = 11;
         TCP_Server_CLI::$maxPendingBytes = 1024;
         try {
            $lAdmit = null;
            $admitWire = Encoder_HTTP2::frame($ResAdmit, 200, $ReqAdmit, [], $Conn11, $lAdmit);
         }
         finally {
            TCP_Server_CLI::$maxPendingBytes = $oldMaxPending11;
         }
         $admitFrames = $parseFrames($admitWire);
         $admitGotData = false;
         $admitGotRstCalm = false;
         foreach ($admitFrames as $fr) {
            if ($fr['stream'] === 11 && $fr['type'] === HTTP2::FRAME_DATA) {
               $admitGotData = true;
            }
            if ($fr['stream'] === 11 && $fr['type'] === HTTP2::FRAME_RST_STREAM && (unpack('N', $fr['payload'])[1] ?? -1) === Errors::EnhanceYourCalm->value) {
               $admitGotRstCalm = true;
            }
         }
         $admitDirectRefused = $admitGotRstCalm && $admitGotData === false;
         $Conn11->close();

         // 11d (R2-01): Zero-leak of Bodies::$progress / $latchedProgressed after repeated
         //      TooLarge streamed requests + failed TooLarge stream excluded from sibling()
         $ProgressProp = new ReflectionProperty(Bodies::class, 'progress');
         $LatchedProgProp = new ReflectionProperty(Bodies::class, 'latchedProgressed');
         $SiblingMethod = new ReflectionMethod(Decoder_HTTP2::class, 'sibling');
         $oldMaxStreamBody11 = Request::$maxStreamBodySize;
         Decoder_HTTP2::$Streamed = Matcher::compile(['POST' => ['/r201/stream' => true]], [], null);
         try {
            // Part A: 200 repeated TooLarge streamed requests on an unlatched connection -> 0 leak
            Request::$maxStreamBodySize = 100;
            SAPI::$Handler = static function (Request $Req, Response $Res): Response {
               return $Res->defer(static function (Response $R, Request $Snap): void {
                  while ($Snap->Body->read() !== null) {
                  }
                  $R(code: 413, body: 'too-large');
               });
            };
            [$Conn11d, $Sock11d, $Peer11d, $H211d] = $newH2('10.60.11.2');
            $data200 = str_repeat('T', 200);
            for ($i = 0; $i < 200; $i++) {
               $sid = 1 + ($i * 2);
               fwrite(
                  $Peer11d,
                  $headersFrame($sid, 'POST', '/r201/stream', [], false)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $data200)
               );
               $readAll($Conn11d, $Sock11d);
               $pumpReactor($Select, 2);
               $drain($Peer11d);
            }
            $unlatchedLeakFree = $ProgressProp->getValue($H211d->Bodies) === []
               && $LatchedProgProp->getValue($H211d->Bodies) === [];
            $Conn11d->close();

            // Part B: On a latched connection, a pre-latch >= 4 KiB streamed upload that
            //         later fails with TooLarge (without END_STREAM) is dropped immediately
            //         from Bodies and excluded from sibling()!
            Request::$maxStreamBodySize = 8_192;
            SAPI::$Handler = static function (Request $Req, Response $Res): Response {
               if ($Req->URI === '/r201/ok') {
                  return $Res(code: 200, body: 'ok');
               }
               return $Res->defer(static function (Response $R, Request $Snap): void {
                  $Snap->Body->read();
                  $R->sleep(0.05);
                  $R(code: 413, body: 'late-too-large');
               });
            };
            [$Conn11e, $Sock11e, $Peer11e, $H211e] = $newH2('10.60.11.3');
            // Dispatch once so $H211e->dispatched === true
            fwrite($Peer11e, $headersFrame(1, 'GET', '/r201/ok', [], true));
            $readAll($Conn11e, $Sock11e);
            $drain($Peer11e);
            // Open streamed upload on stream 3 and push 5 KiB (>= 4 KiB, <= 8 KiB limit)
            fwrite(
               $Peer11e,
               $headersFrame(3, 'POST', '/r201/stream', [], false)
               . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 5_000))
            );
            $readAll($Conn11e, $Sock11e);
            // Trigger latch via 2 refused incomplete buffered uploads (413)
            $oldBodyCap11 = Request::$maxBodySize;
            Request::$maxBodySize = 16;
            fwrite(
               $Peer11e,
               $headersFrame(5, 'POST', '/r201/buf', [], false)
               . Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('X', 32))
               . $headersFrame(7, 'POST', '/r201/buf', [], false)
               . Frame::pack(HTTP2::FRAME_DATA, 0, 7, str_repeat('X', 32))
            );
            $readAll($Conn11e, $Sock11e);
            $drain($Peer11e);
            Request::$maxBodySize = $oldBodyCap11;
            $eligibleBeforeFail = $H211e->Bodies->check(3) === true
               && $SiblingMethod->invoke($H211e) === true;
            // Now push 5 KiB more on stream 3 (10,000 > 8,192 -> TooLarge, WITHOUT END_STREAM)
            fwrite($Peer11e, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 5_000)));
            $readAll($Conn11e, $Sock11e);
            $droppedAfterTooLarge = $H211e->Bodies->check(3) === false
               && $ProgressProp->getValue($H211e->Bodies) === []
               && $LatchedProgProp->getValue($H211e->Bodies) === []
               && $SiblingMethod->invoke($H211e) === false;
            $Conn11e->close();
         }
         finally {
            Decoder_HTTP2::$Streamed = null;
            Request::$maxStreamBodySize = $oldMaxStreamBody11;
         }

         // 11e (R2-05): HTTP/1.1 $Response->trailers fails closed with LogicException
         //      when $stream, $chunked, or $encoded is already true
         [$Conn11f, , , ] = $newH2('10.60.11.4');
         $r205Guards = [];
         foreach (['stream', 'chunked', 'encoded'] as $flagProp) {
            $ReqF = new Request;
            $ReqF->method = 'POST';
            $ReqF->protocol = 'HTTP/1.1';
            $ReqF->stream = 0;
            $ResF = new Response;
            $ResF->reset($Conn11f, $ReqF);
            $ResF(code: 200, body: 'abc');
            $ResF->trailers = ['grpc-status' => '0'];
            $ResF->$flagProp = true;
            $lF = null;
            try {
               $ResF->encode($Conn11f, $lF);
               $r205Guards[$flagProp] = 'no-throw';
            }
            catch (LogicException) {
               $r205Guards[$flagProp] = LogicException::class;
            }
         }
         $Conn11f->close();

         yield new Assertion(
            description: '11: R2-T1 SensitiveParameter reflection (6 methods), R1-12 secret/-bin cache exclusion & array non-collision, R1-06b $AdmitDirect budget refusal, R2-01 zero-leak & sibling() exclusion, and R2-05 HTTP/1.1 mode guards'
         )
            ->expect([
               'sensitiveAttrsOk' => $sensitiveAttrsOk,
               'r112CacheOk' => $r112CacheOk,
               'admitDirectRefused' => $admitDirectRefused,
               'unlatchedLeakFree' => $unlatchedLeakFree,
               'eligibleBeforeFail' => $eligibleBeforeFail,
               'droppedAfterTooLarge' => $droppedAfterTooLarge,
               'r205Guards' => $r205Guards,
            ])
            ->to->be([
               'sensitiveAttrsOk' => true,
               'r112CacheOk' => true,
               'admitDirectRefused' => true,
               'unlatchedLeakFree' => true,
               'eligibleBeforeFail' => true,
               'droppedAfterTooLarge' => true,
               'r205Guards' => [
                  'stream' => LogicException::class,
                  'chunked' => LogicException::class,
                  'encoded' => LogicException::class,
               ],
            ])
            ->assert();

         // ==================================================================
         // (11) PERF-L3 (8x HPACK overflow hard abort -> ENHANCE_YOUR_CALM),
         //      PERF-L4 ($memo[12] === self::$Streamed swap invalidation),
         //      and COR-L7 (Response\Raw\Header::verify() canonical trailer validator)
         // ==================================================================
         $savedListCap = Decoder_HTTP2::$list;
         $perfL3Goaway = false;
         $perfL3Error = -1;
         $perfL3InlineGoaway = false;
         $perfL3InlineError = -1;
         $perfL3Mod431 = false;
         $perfL4MemoInvalidated = false;
         $perfL4InlineInvalidated = false;
         $corL7Ok = false;
         try {
            // PERF-L3a: Extreme > 8x header-list bomb (list = 256 B; 60 x 1-byte indexed `:method GET` = 2580 B > 2048 B)
            //           aborts decoding early and emits GOAWAY(ENHANCE_YOUR_CALM) in BOTH resolve() and absorb() (inline DATA)
            $p11Preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
            Decoder_HTTP2::$list = 256;
            [$ConnExt, , $PeerExt] = $open();
            $H2Ext = new Decoder_HTTP2;
            $ConnExt->Decoder = $H2Ext;
            $ConnExt->decoded = $H2Ext;
            $H2Ext->decode($ConnExt, $p11Preface, strlen($p11Preface));
            $drain($PeerExt);
            $H2Ext->outbox = '';
            $extremeBlock = str_repeat("\x82", 60);
            $extFrame = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $extremeBlock);
            $H2Ext->decode($ConnExt, $extFrame, strlen($extFrame));
            $extWire = $drain($PeerExt) . $H2Ext->outbox;
            foreach ($parseFrames($extWire) as $fr) {
               if ($fr['type'] === HTTP2::FRAME_GOAWAY && strlen($fr['payload']) >= 8) {
                  $perfL3Goaway = true;
                  /** @var array{1:int} $code */
                  $code = unpack('N', substr($fr['payload'], 4, 4));
                  $perfL3Error = $code[1];
               }
            }
            $H2Ext->disconnect();
            $ConnExt->close();

            // PERF-L3a2 (L3-L4): Same extreme > 8x bomb paired with inline DATA(END_STREAM) -> hits absorb()
            [$ConnExt2, , $PeerExt2] = $open();
            $H2Ext2 = new Decoder_HTTP2;
            $ConnExt2->Decoder = $H2Ext2;
            $ConnExt2->decoded = $H2Ext2;
            $H2Ext2->decode($ConnExt2, $p11Preface, strlen($p11Preface));
            $drain($PeerExt2);
            $H2Ext2->outbox = '';
            $extInline = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $extremeBlock)
               . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'hi');
            $H2Ext2->decode($ConnExt2, $extInline, strlen($extInline));
            $extWire2 = $drain($PeerExt2) . $H2Ext2->outbox;
            foreach ($parseFrames($extWire2) as $fr) {
               if ($fr['type'] === HTTP2::FRAME_GOAWAY && strlen($fr['payload']) >= 8) {
                  $perfL3InlineGoaway = true;
                  /** @var array{1:int} $code */
                  $code = unpack('N', substr($fr['payload'], 4, 4));
                  $perfL3InlineError = $code[1];
               }
            }
            $H2Ext2->disconnect();
            $ConnExt2->close();

            // PERF-L3b: Moderate overflow (list = 256 B; 10 x 1-byte indexed `:method GET` = 430 B <= 2048 B)
            //           still answers 431 and keeps the connection alive (no GOAWAY)
            [$ConnMod, , $PeerMod] = $open();
            $H2Mod = new Decoder_HTTP2;
            $ConnMod->Decoder = $H2Mod;
            $ConnMod->decoded = $H2Mod;
            $H2Mod->decode($ConnMod, $p11Preface, strlen($p11Preface));
            $drain($PeerMod);
            $H2Mod->outbox = '';
            $modBlock = str_repeat("\x82", 10);
            $modFrame = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $modBlock);
            $H2Mod->decode($ConnMod, $modFrame, strlen($modFrame));
            $modWire = $drain($PeerMod) . $H2Mod->outbox;
            $modHas431 = false;
            $modHasGoaway = false;
            foreach ($parseFrames($modWire) as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $m = $decodeMap($fr['payload']);
                  if (($m[':status'] ?? '') === '431') {
                     $modHas431 = true;
                  }
               }
               if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
                  $modHasGoaway = true;
               }
            }
            $perfL3Mod431 = $modHas431 && $modHasGoaway === false;
            $H2Mod->disconnect();
            $ConnMod->close();

            // PERF-L4: Swapping Decoder_HTTP2::$Streamed invalidates the memoized streamed-route decision ($memo[12])
            //          across BOTH resolve() (HEADERS-only) AND absorb() (HEADERS + inline DATA in same read, L3-L3)
            Decoder_HTTP2::$list = $savedListCap;
            Decoder_HTTP2::$Streamed = new Matcher(['POST /stream-only']);
            [$ConnM] = $open();
            $H2M = new Decoder_HTTP2;
            $ConnM->Decoder = $H2M;
            $ConnM->decoded = $H2M;
            $H2M->decode($ConnM, $p11Preface, strlen($p11Preface));
            $H2M->outbox = '';
            $postBlock = HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/memo-target'],
               [':authority', 'localhost'],
            ]);
            // 2 sightings prime `$this->memo` with `$memo[12] === $Streamed1`
            foreach ([1, 3] as $sid) {
               $f = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $postBlock)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'ok');
               $H2M->decode($ConnM, $f, strlen($f));
               $H2M->outbox = '';
            }
            $MemoProp = new ReflectionProperty(Decoder_HTTP2::class, 'memo');
            $primedMemo = $MemoProp->getValue($H2M);
            $hadMemo = is_array($primedMemo) && ($primedMemo[12] ?? null) === Decoder_HTTP2::$Streamed;

            // Now swap `$Streamed` so `POST /memo-target` becomes streamed — HEADERS-only hits resolve()
            Decoder_HTTP2::$Streamed = new Matcher(['POST /memo-target']);
            $f5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlock);
            $H2M->decode($ConnM, $f5, strlen($f5));
            $Stream5 = $H2M->Streams[5] ?? null;
            $perfL4MemoInvalidated = $hadMemo && $Stream5 !== null && $Stream5->Reader !== null;
            $H2M->disconnect();
            $ConnM->close();

            // L3-L3: Inline HEADERS+DATA in same read hits absorb() -> swap $Streamed -> must open streamed Reader!
            Decoder_HTTP2::$Streamed = new Matcher(['POST /stream-only']);
            [$ConnM2] = $open();
            $H2M2 = new Decoder_HTTP2;
            $ConnM2->Decoder = $H2M2;
            $ConnM2->decoded = $H2M2;
            $H2M2->decode($ConnM2, $p11Preface, strlen($p11Preface));
            $H2M2->outbox = '';
            foreach ([1, 3] as $sid) {
               $f = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $postBlock)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'ok');
               $H2M2->decode($ConnM2, $f, strlen($f));
               $H2M2->outbox = '';
            }
            Decoder_HTTP2::$Streamed = new Matcher(['POST /memo-target']);
            $f5Inline = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlock)
               . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, 'ok');
            $H2M2->decode($ConnM2, $f5Inline, strlen($f5Inline));
            $Stream5Inline = $H2M2->Streams[5] ?? null;
            $perfL4InlineInvalidated = $Stream5Inline !== null && $Stream5Inline->Reader !== null;
            $H2M2->disconnect();
            $ConnM2->close();

            // L3-T3: Batched HEADERS+HEADERS in same read hits enqueue() -> swap $Streamed -> must open streamed Reader!
            Decoder_HTTP2::$Streamed = new Matcher(['POST /stream-only']);
            [$ConnM3] = $open();
            $H2M3 = new Decoder_HTTP2;
            $ConnM3->Decoder = $H2M3;
            $ConnM3->decoded = $H2M3;
            $H2M3->decode($ConnM3, $p11Preface, strlen($p11Preface));
            $H2M3->outbox = '';
            foreach ([1, 3] as $sid) {
               $f = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, $postBlock)
                  . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'ok');
               $H2M3->decode($ConnM3, $f, strlen($f));
               $H2M3->outbox = '';
            }
            (new ReflectionProperty(Decoder_HTTP2::class, 'RawStreams'))->setValue($H2M3, []);
            (new ReflectionProperty(Decoder_HTTP2::class, 'opened'))->setValue($H2M3, 0);
            (new ReflectionProperty(Decoder_HTTP2::class, 'syncStream'))->setValue($H2M3, 0);
            Decoder_HTTP2::$Streamed = new Matcher(['POST /memo-target']);
            $f5Batch = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $postBlock);
            $H2M3->decode($ConnM3, $f5Batch, strlen($f5Batch));
            $Stream5Batch = $H2M3->Streams[5] ?? null;
            /** @var array<int,mixed> $syncHeads3 */
            $syncHeads3 = (new ReflectionProperty(Decoder_HTTP2::class, 'syncHeads'))->getValue($H2M3);
            $perfL4EnqueueInvalidated = $Stream5Batch !== null
               && $Stream5Batch->Reader !== null
               && isSet($syncHeads3[5]) === false;
            $H2M3->disconnect();
            $ConnM3->close();

            // COR-L7: Header::verify() validates directly & Writer::validate() delegates identically
            $v1 = ResponseRawHeader::verify(['grpc-status' => '0', 'x-meta' => ['a', 'b']]);
            $v2 = Writer::validate(['grpc-status' => '0', 'x-meta' => ['a', 'b']]);
            $rejectedUpper = false;
            try {
               ResponseRawHeader::verify(['Bad-Upper' => '1']);
            }
            catch (InvalidArgumentException) {
               $rejectedUpper = true;
            }
            $corL7Ok = $v1 === [['grpc-status', '0'], ['x-meta', 'a'], ['x-meta', 'b']]
               && $v2 === $v1
               && $rejectedUpper === true;
         }
         finally {
            Decoder_HTTP2::$list = $savedListCap;
         }

         yield new Assertion(
            description: '11: PERF-L3 8x HPACK overflow aborts with ENHANCE_YOUR_CALM in resolve() & absorb() while moderate stays 431, PERF-L4 $Streamed swap invalidates $memo[12] in resolve(), absorb() & enqueue(), and COR-L7 Header::verify() matches Writer::validate()'
         )
            ->expect([
               'perfL3Goaway' => $perfL3Goaway,
               'perfL3Error' => $perfL3Error,
               'perfL3InlineGoaway' => $perfL3InlineGoaway,
               'perfL3InlineError' => $perfL3InlineError,
               'perfL3Mod431' => $perfL3Mod431,
               'perfL4MemoInvalidated' => $perfL4MemoInvalidated,
               'perfL4InlineInvalidated' => $perfL4InlineInvalidated,
               'perfL4EnqueueInvalidated' => $perfL4EnqueueInvalidated,
               'corL7Ok' => $corL7Ok,
            ])
            ->to->be([
               'perfL3Goaway' => true,
               'perfL3Error' => Errors::EnhanceYourCalm->value,
               'perfL3InlineGoaway' => true,
               'perfL3InlineError' => Errors::EnhanceYourCalm->value,
               'perfL3Mod431' => true,
               'perfL4MemoInvalidated' => true,
               'perfL4InlineInvalidated' => true,
               'perfL4EnqueueInvalidated' => true,
               'corL7Ok' => true,
            ])
            ->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {
            }
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }

         Decoder_HTTP2::$Streamed = $OldStreamed;
         Decoder_HTTP2::$maxStreamIdleTime = $oldStreamIdle;
         Decoder_HTTP2::$maxStreamWallTime = $oldStreamWall;
         Request::$maxBodySize = $oldMaxBodySize;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$Application = $oldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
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
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         Emitter::$Instance = $OldEmitter;
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
      }
   })
);
