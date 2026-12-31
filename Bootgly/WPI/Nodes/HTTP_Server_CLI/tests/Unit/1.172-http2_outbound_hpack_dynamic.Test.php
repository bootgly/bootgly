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
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\HPACK\Table;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header as ResponseHeader;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * Outbound HTTP/2 HPACK dynamic table end-to-end wire contract:
 * - (1) Same-second promote-on-4th allocation (`0 B` idle, 1–3-req, `<= 3 req/s`
 *       low-rate keep-alives incl. pending SETTINGS, and `SETTINGS=0`), early
 *       static-cache hit guards, and `equip()` zero-flag clear;
 * - (2) Peer `SETTINGS_HEADER_TABLE_SIZE` wire transitions (`0`, `512`, `1024`,
 *       `2048`, `3072`, `4096`, non-table-size SETTINGS isolation, multi-entry
 *       interval minimums, shrink after `FLAG_TABLE_CAPPED`, and `prepend()` clear);
 * - (3) Pending size-update propagation across every emitter (`deny()`, `expire()`,
 *       `drain()` trailers, sync & materialized `frame()`/`trail()` refusals,
 *       sync trailer-block refusal, small/large/empty-body gRPC Trailers-Only,
 *       warm static cache with pending resize, null-table `Set-Cookie`/gRPC/`prepare()`,
 *       `103` hints, `SSE::open()` GET & HEAD, `Writer::open()`, `Writer::close()`);
 * - (4) Live CRIME/BREACH Never-Indexed (`0x10..0x1f`) on Request #1 and live
 *       Table for all `Table::SENSITIVE` + `HTTP::SECRET_HEADERS` + `*-bin`,
 *       zero cache/memo retention (incl. `trail()` & trailer secret map),
 *       `Redactable` dump masking, primary vs `$memoExtra` heap caps, custom
 *       `Header::build()` outbox preservation, and synchronous owner / public
 *       `SSE::open(Close: ...)` HPACK wire ordering across `$Finish`, `frame()`
 *       & `trail()` refusals/drain, `Writer` HEAD & `close()`, and `SSE` HEAD & `close()`;
 * - (5) Oversized SETTINGS clamp (`2048`), multi-route `$memoExtra`, unary gRPC
 *       `4 B + 1 B` steady state plus isolated armed non-happy fast-lane guards
 *       (error trailer, status 503, >16 KiB body, changed headers, varying body
 *       lengths, pending `outbox` across gRPC/DATA/HEAD), and Zend MM slot
 *       invariants (`Table` 16 slots / `320 B` bin, `Decoder_HTTP2` 76);
 * - (6) Packed `$refusals` isolation across `resolve()`, `absorb()`, `overflow()`,
 *       per-block `CONTINUATION` reset (preserving pending `SETTINGS(0)`), 64/65 cap,
 *       post-retire refusal caps across all three paths, and `$Outbound === null`
 *       after `disconnect()`/`fail()`.
 */
return new Test(
   description: 'Outbound HPACK dynamic table: same-second promote-on-4th, peer SETTINGS transitions across all emitters, CRIME/BREACH Never-Indexed & heap caps, owner wire ordering, fast-lane guards, and packed counter/teardown invariants',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = isSet($WPI->Server) ? $WPI->Server : null;
      $oldApplication = TCP_Server_CLI::$Application;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldWorkerMax = TCP_Server_CLI::$maxWorkerPendingBytes;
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
      $oldMaxReqWall = Decoder_HTTP2::$maxRequestWallTime;
      $oldStreamsCap = Decoder_HTTP2::$streams;

      $callExpire = Closure::bind(static fn (Decoder_HTTP2 $D): bool => $D->expire(), null, Decoder_HTTP2::class);
      $callFail = Closure::bind(
         static fn (Decoder_HTTP2 $D, Connection $C): mixed => $D->fail($C, Errors::Protocol, 'teardown'),
         null,
         Decoder_HTTP2::class
      );
      $CompiledProp = new ReflectionProperty(Table::class, 'compiledMap');
      $CompiledSecProp = new ReflectionProperty(Table::class, 'compiledSecond');
      $IndexProp = new ReflectionProperty(Table::class, 'index');
      $ExtraProp = new ReflectionProperty(Table::class, 'memoExtra');
      $BytesProp = new ReflectionProperty(Table::class, 'memoBytes');
      $RefusalsProp = new ReflectionProperty(Decoder_HTTP2::class, 'refusals');
      $encoderCacheNames = [
         'cachedCode',
         'cachedHeader',
         'cachedSize',
         'cachedBlock',
         'cachedHeaders',
         'cachedData',
         'cachedEndHeaders',
         'cachedDataBytes',
         'cachedEndData',
         'cachedSecond',
         'cachedBlocks',
         'cachedTrailerCode',
         'cachedTrailerHeader',
         'cachedTrailerBlock',
         'cachedTrailerHeaders',
         'cachedTrailerBytes',
         'cachedTrailerData',
         'cachedTrailers',
         'cachedTrailerPairs',
         'cachedTrailerEncoded',
         'secretTrailers',
      ];
      $EncoderCacheProps = [];
      $oldEncoderCaches = [];
      foreach ($encoderCacheNames as $propName) {
         $P = new ReflectionProperty(Encoder_HTTP2::class, $propName);
         $EncoderCacheProps[$propName] = $P;
         $oldEncoderCaches[$propName] = $P->getValue(null);
      }
      $CachedHeadersProp = $EncoderCacheProps['cachedHeaders'];
      $CachedTrailBlockProp = $EncoderCacheProps['cachedTrailerBlock'];
      $CachedTrailHdrProp = $EncoderCacheProps['cachedTrailerHeader'];
      $CachedTrailersProp = $EncoderCacheProps['cachedTrailers'];
      $CachedTrailEncProp = $EncoderCacheProps['cachedTrailerEncoded'];
      $SecretTrailersProp = $EncoderCacheProps['secretTrailers'];

      $oldCompiledMap = $CompiledProp->getValue(null);
      $oldCompiledSec = $CompiledSecProp->getValue(null);

      $Sockets = [];
      $Live = [];
      $portSeq = 59300;

      $open = static function (string $IP) use (&$Sockets, &$Live, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open UNIX socket pair for outbound HPACK test.');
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

      $strictDecode = static function (string $block, HPACK $Codec): null|array {
         return $Codec->decode($block, PHP_INT_MAX);
      };

      $toMap = static function (null|array $fields): array {
         if ($fields === null) {
            return ['__error__' => 'UNDECODABLE'];
         }
         $map = [];
         foreach ($fields as [$n, $v]) {
            $map[$n] = $v;
         }

         return $map;
      };

      $settingsFrame = static fn (int ...$values): string => Frame::pack(
         HTTP2::FRAME_SETTINGS,
         0,
         0,
         implode('', array_map(static fn (int $v): string => pack('nN', 1, $v), $values))
      );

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
         $WPI->Server = $Server;
         $WPI->Request = HTTP_Server_CLI::$Request;
         $WPI->Response = HTTP_Server_CLI::$Response;
         $WPI->Router = $Router;

         $newH2 = static function (string $IP) use ($open, $drain): array {
            [$Conn, $ServerSock, $PeerSock] = $open($IP);
            $H2 = new Decoder_HTTP2;
            $Conn->Decoder = $H2;
            $Conn->decoded = $H2;
            fwrite($PeerSock, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
            $Conn->reading($ServerSock);
            $H2->outbox = '';
            $drain($PeerSock);

            return [$Conn, $ServerSock, $PeerSock, $H2];
         };

         $feed = static function (Connection $Conn, Decoder_HTTP2 $H2, mixed $Peer, string $raw) use ($drain): void {
            $H2->decode($Conn, $raw, strlen($raw));
            $H2->outbox = '';
            $drain($Peer);
         };

         $emit = static function (
            Connection $Conn,
            Decoder_HTTP2 $H2,
            int $sid,
            array $headers = [],
            string $body = 'hi',
            array $trailers = [],
            int $code = 200,
            string $method = 'GET',
            bool $starve = false,
            bool $endStream = true,
            null|string $queuedCookie = null,
            string $outbox = '',
            int $starveBudget = 400
         ) use ($headersFrame, $parseFrames): array {
            $h = $headersFrame($sid, $method, '/p', [], $endStream);
            $H2->decode($Conn, $h, strlen($h));
            if ($outbox !== '') {
               $H2->outbox = $outbox;
            }
            $Res = new Response(code: $code, body: $body);
            $Res->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
            foreach ($headers as $k => $v) {
               $Res->Header->set($k, $v);
            }
            if ($queuedCookie !== null) {
               $Res->Header->queue('Set-Cookie', $queuedCookie);
            }
            if ($trailers !== []) {
               $Res->trailers = $trailers;
            }
            $Req = new Request;
            $Req->method = $method;
            $Req->stream = $sid;
            $len = null;
            $prevMax = TCP_Server_CLI::$maxWorkerPendingBytes;
            if ($starve) {
               TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + $starveBudget;
            }
            try {
               $wire = Encoder_HTTP2::frame($Res, $code, $Req, [], $Conn, $len);

               return $parseFrames($wire);
            }
            finally {
               TCP_Server_CLI::$maxWorkerPendingBytes = $prevMax;
            }
         };

         $ct = ['Content-Type' => 'text/plain'];
         // Promotes on 4th same-second response (sid=7), immune to wall-clock second tick
         $liveH2 = static function (string $IP) use ($newH2, $emit, $ct): array {
            for ($attempt = 0; $attempt < 2; $attempt++) {
               $secBefore = time();
               [$Conn, $ServerSock, $PeerSock, $H2] = $newH2($IP);
               $Codec = new HPACK(4096);
               foreach ([1, 3, 5, 7] as $sid) {
                  $Codec->decode($emit($Conn, $H2, $sid, $ct)[0]['payload'], PHP_INT_MAX);
               }
               if ($H2->Outbound instanceof Table) {
                  return [$Conn, $ServerSock, $PeerSock, $H2, $Codec];
               }
               if (time() !== $secBefore) {
                  continue;
               }
               return [$Conn, $ServerSock, $PeerSock, $H2, $Codec];
            }
            throw new RuntimeException('Failed to promote outbound HPACK table in liveH2 helper.');
         };

         // ====================================================================
         // (1) Same-second promote-on-4th, low-rate <= 3 req/s zero-alloc (incl.
         //     pending SETTINGS), early static-cache hit guards, SETTINGS=0
         //     zero-alloc, and equip() FLAG_TABLE_ZERO clear
         // ====================================================================
         $sec1 = [];
         for ($attempt = 0; $attempt < 2; $attempt++) {
            $secBefore = time();
            [$C1, , , $H1] = $newH2('10.90.1.1');
            $K1 = new HPACK(4096);
            $idleNull = $H1->Outbound === null;
            $p1 = $emit($C1, $H1, 1, $ct)[0]['payload'];
            $after1Null = $H1->Outbound === null;
            $m1 = $toMap($strictDecode($p1, $K1));
            $p2 = $emit($C1, $H1, 3, $ct)[0]['payload'];
            $after2Null = $H1->Outbound === null;
            $m2 = $toMap($strictDecode($p2, $K1));
            $p3 = $emit($C1, $H1, 5, $ct)[0]['payload'];
            $after3Null = $H1->Outbound === null;
            $m3 = $toMap($strictDecode($p3, $K1));
            $p4 = $emit($C1, $H1, 7, $ct)[0]['payload'];
            $after4Live = $H1->Outbound instanceof Table && $H1->Outbound->maximum === Table::MAX_SIZE;
            $p4Signals2048 = str_starts_with($p4, "\x3f\xe1\x0f");
            $m4 = $toMap($strictDecode($p4, $K1));
            $p5 = $emit($C1, $H1, 9, $ct)[0]['payload'];
            $m5 = $toMap($strictDecode($p5, $K1));
            $p6 = $emit($C1, $H1, 11, $ct)[0]['payload'];
            $m6 = $toMap($strictDecode($p6, $K1));

            // Null-table early static-cache hit guards: body size (tested directly after matching 200), status code, and sensitive bypass
            [$Csc, , , $Hsc] = $newH2('10.90.1.5');
            $Ksc = new HPACK(4096);
            $sc200 = $toMap($strictDecode($emit($Csc, $Hsc, 1, $ct, 'hi', [], 200)[0]['payload'], $Ksc));
            $scLen5 = $toMap($strictDecode($emit($Csc, $Hsc, 3, $ct, 'hello', [], 200)[0]['payload'], $Ksc));
            $sc404 = $toMap($strictDecode($emit($Csc, $Hsc, 5, $ct, 'hello', [], 404)[0]['payload'], $Ksc));
            // Prime static cache with (200, $ct, 'hi'), then send sensitive queued 'Server' with identical raw string
            [$Csc2, , , $Hsc2] = $newH2('10.90.1.6');
            $emit($Csc2, $Hsc2, 1, $ct, 'hi', [], 200);
            $CachedHeadersProp->setValue(null, '');
            $hSens = $headersFrame(3, 'GET', '/p');
            $Hsc2->decode($Csc2, $hSens, strlen($hSens));
            $ResSens = new Response(code: 200, body: 'hi');
            $ResSens->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
            $ResSens->Header->set('Content-Type', 'text/plain');
            $ResSens->Header->queue('Server', 'Bootgly');
            $ReqSens = new Request;
            $ReqSens->method = 'GET';
            $ReqSens->stream = 3;
            $sensLen = null;
            Encoder_HTTP2::frame($ResSens, 200, $ReqSens, [], $Csc2, $sensLen);
            $staticCacheGuardsOk = ($sc200[':status'] ?? '') === '200'
               && ($sc404[':status'] ?? '') === '404'
               && ($scLen5['content-length'] ?? '') === '5'
               && $ResSens->Header->sensitive === true
               && $CachedHeadersProp->getValue(null) === '';

            // Cross-second low-rate (<= 3 req/s): shifting the 6-bit second stamp resets counter -> stays null
            // even across a pending SETTINGS(3072) update
            [$Clr, , $Plr, $Hlr] = $newH2('10.90.1.3');
            $Klr = new HPACK(4096);
            $lowRateNull = true;
            $lrSid = 1;
            foreach ([1, 2] as $shiftDelta) {
               for ($r = 0; $r < 3; $r++) {
                  $dec = $toMap($strictDecode($emit($Clr, $Hlr, $lrSid, $ct)[0]['payload'], $Klr));
                  $lrSid += 2;
                  if ($Hlr->Outbound !== null || ($dec[':status'] ?? '') !== '200') {
                     $lowRateNull = false;
                  }
               }
               $rawRef = (int) $RefusalsProp->getValue($Hlr);
               $curSec = ($rawRef >> 57) & 0x3F;
               $shiftedSec = ($curSec - $shiftDelta) & 0x3F;
               $RefusalsProp->setValue($Hlr, ($rawRef & ~(0x3F << 57)) | ($shiftedSec << 57));
            }
            // Pending SETTINGS(3072) in a new second after 3 responses must ALSO reset $inSec and stay null
            $feed($Clr, $Hlr, $Plr, $settingsFrame(3072));
            $lrPend = $emit($Clr, $Hlr, $lrSid, $ct)[0]['payload'];
            $lrSid += 2;
            if (str_starts_with($lrPend, "\x3f\xe1\x0f") === false || $Hlr->Outbound !== null || ($toMap($strictDecode($lrPend, $Klr))[':status'] ?? '') !== '200') {
               $lowRateNull = false;
            }
            for ($r = 0; $r < 2; $r++) {
               $dec = $toMap($strictDecode($emit($Clr, $Hlr, $lrSid, $ct)[0]['payload'], $Klr));
               $lrSid += 2;
               if ($Hlr->Outbound !== null || ($dec[':status'] ?? '') !== '200') {
                  $lowRateNull = false;
               }
            }

            // equip() clears FLAG_TABLE_ZERO when SETTINGS grows from 0 to 4096 so 4th same-second response promotes
            [$CzGrow, , $PzGrow, $HzGrow] = $newH2('10.90.1.4');
            $KzGrow = new HPACK(4096);
            $feed($CzGrow, $HzGrow, $PzGrow, $settingsFrame(0));
            $gz1 = $emit($CzGrow, $HzGrow, 1, $ct)[0]['payload'];
            $strictDecode($gz1, $KzGrow);
            $feed($CzGrow, $HzGrow, $PzGrow, $settingsFrame(4096));
            $gz2 = $emit($CzGrow, $HzGrow, 3, $ct)[0]['payload'];
            $strictDecode($gz2, $KzGrow);
            $gz3 = $emit($CzGrow, $HzGrow, 5, $ct)[0]['payload'];
            $strictDecode($gz3, $KzGrow);
            $gz4 = $emit($CzGrow, $HzGrow, 7, $ct)[0]['payload'];
            $strictDecode($gz4, $KzGrow);
            $equipClearsZero = $gz1[0] === "\x20"
               && str_starts_with($gz2, "\x3f\xe1\x0f")
               && $HzGrow->Outbound instanceof Table
               && $HzGrow->Outbound->maximum === Table::MAX_SIZE;

            // equip() PENDING branch at $inSec === 2 stays null on 3rd response and promotes on 4th
            [$Cp2, , $Pp2, $Hp2] = $newH2('10.90.1.7');
            $Kp2 = new HPACK(4096);
            $strictDecode($emit($Cp2, $Hp2, 1, $ct)[0]['payload'], $Kp2);
            $strictDecode($emit($Cp2, $Hp2, 3, $ct)[0]['payload'], $Kp2);
            $feed($Cp2, $Hp2, $Pp2, $settingsFrame(3072));
            $p2Third = $emit($Cp2, $Hp2, 5, $ct)[0]['payload'];
            $p2ThirdNull = $Hp2->Outbound === null && str_starts_with($p2Third, "\x3f\xe1\x0f");
            $strictDecode($p2Third, $Kp2);
            $p2Fourth = $emit($Cp2, $Hp2, 7, $ct)[0]['payload'];
            $strictDecode($p2Fourth, $Kp2);
            $pendingInSec2Ok = $p2ThirdNull
               && $Hp2->Outbound instanceof Table
               && $Hp2->Outbound->maximum === Table::MAX_SIZE;

            if (time() === $secBefore || $attempt === 1) {
               [$C0, , $P0, $H0] = $newH2('10.90.1.2');
               $K0 = new HPACK(4096);
               $feed($C0, $H0, $P0, $settingsFrame(0));
               $zero1 = $emit($C0, $H0, 1, $ct)[0]['payload'];
               $zero1Null = $H0->Outbound === null;
               $zero2 = $emit($C0, $H0, 3, $ct)[0]['payload'];
               $zero2Null = $H0->Outbound === null;
               $zero3 = $emit($C0, $H0, 5, $ct)[0]['payload'];
               $zero3Null = $H0->Outbound === null;
               $zero4 = $emit($C0, $H0, 7, $ct)[0]['payload'];
               $zero4Null = $H0->Outbound === null;

               $sec1 = [
                  'idleNull' => $idleNull,
                  'after1Null' => $after1Null,
                  'after2Null' => $after2Null,
                  'after3Null' => $after3Null,
                  'after4Live' => $after4Live,
                  'p4Signals2048' => $p4Signals2048,
                  'p5Compact' => strlen($p5) <= 12,
                  'p6MemoHit' => $p6 === $p5,
                  'parity' => $m1 === $m2 && $m2 === $m3 && $m3 === $m4 && $m4 === $m5 && $m5 === $m6 && ($m6['content-type'] ?? '') === 'text/plain',
                  'staticCacheGuardsOk' => $staticCacheGuardsOk,
                  'lowRateNull' => $lowRateNull,
                  'equipClearsZero' => $equipClearsZero,
                  'pendingInSec2Ok' => $pendingInSec2Ok,
                  'zero1' => $zero1[0] === "\x20" && $zero1Null && ($toMap($strictDecode($zero1, $K0))[':status'] ?? '') === '200',
                  'zero2' => $zero2[0] === "\x88" && $zero2Null && ($toMap($strictDecode($zero2, $K0))[':status'] ?? '') === '200',
                  'zero3' => $zero3[0] === "\x88" && $zero3Null && ($toMap($strictDecode($zero3, $K0))[':status'] ?? '') === '200',
                  'zero4' => $zero4[0] === "\x88" && $zero4Null && ($toMap($strictDecode($zero4, $K0))[':status'] ?? '') === '200',
               ];
               break;
            }
         }

         yield new Assertion(
            description: 'Connections stay zero-allocation when idle, after responses #1-#3, under <=3 req/s, and under SETTINGS=0, promoting to Table(2048) on 4th same-second response'
         )
            ->expect($sec1)
            ->to->be(array_fill_keys(array_keys($sec1), true))
            ->assert();

         // ====================================================================
         // (2) Peer SETTINGS_HEADER_TABLE_SIZE wire transitions (null & live)
         // ====================================================================
         $transResults = [];
         foreach (['null' => false, 'live' => true] as $tag => $isLive) {
            $mk = static function (string $IP) use ($isLive, $liveH2, $newH2): array {
               if ($isLive) {
                  return $liveH2($IP);
               }
               $n = $newH2($IP);
               $n[] = new HPACK(4096);

               return $n;
            };

            // 4096 -> 0
            [$C, , $P, $H, $K] = $mk('10.90.2.1');
            $feed($C, $H, $P, $settingsFrame(0));
            $b = $emit($C, $H, 9, $ct)[0]['payload'];
            $transResults["shrink0_{$tag}"] = $b[0] === "\x20" && ($toMap($strictDecode($b, $K))[':status'] ?? '') === '200';

            // 4096 -> 0, 2048
            [$C, , $P, $H, $K] = $mk('10.90.2.2');
            $feed($C, $H, $P, $settingsFrame(0, 2048));
            $b = $emit($C, $H, 9, $ct)[0]['payload'];
            $transResults["0_2048_{$tag}"] = str_starts_with($b, "\x20\x3f\xe1\x0f")
               && ($toMap($strictDecode($b, $K))[':status'] ?? '') === '200'
               && ($isLive ? $H->Outbound?->maximum === 2048 : $H->Outbound === null);

            // 4096 -> 1024, 0, 3072 (first pending clamps to 2048, min becomes 0, final target 2048)
            [$C, , $P, $H, $K] = $mk('10.90.2.3');
            $feed($C, $H, $P, $settingsFrame(1024, 0, 3072));
            $b = $emit($C, $H, 9, $ct)[0]['payload'];
            $transResults["1024_0_3072_{$tag}"] = str_starts_with($b, "\x20\x3f\xe1\x0f")
               && ($toMap($strictDecode($b, $K))[':status'] ?? '') === '200';

            // 4096 -> 512
            [$C, , $P, $H, $K] = $mk('10.90.2.4');
            $feed($C, $H, $P, $settingsFrame(512));
            $b = $emit($C, $H, 9, $ct)[0]['payload'];
            $transResults["512_{$tag}"] = str_starts_with($b, "\x3f\xe1\x03")
               && ($toMap($strictDecode($b, $K))[':status'] ?? '') === '200'
               && $H->Outbound?->maximum === 512;

            // 4096 -> 0, 512
            [$C, , $P, $H, $K] = $mk('10.90.2.5');
            $feed($C, $H, $P, $settingsFrame(0, 512));
            $b = $emit($C, $H, 9, $ct)[0]['payload'];
            $transResults["0_512_{$tag}"] = str_starts_with($b, "\x20\x3f\xe1\x03")
               && ($toMap($strictDecode($b, $K))[':status'] ?? '') === '200'
               && $H->Outbound?->maximum === 512;

            // 0 -> resp -> 4096 (null promotes after 3rd or stays capped on 2nd; live grows to 2048)
            [$C, , $P, $H, $K] = $mk('10.90.2.6');
            $feed($C, $H, $P, $settingsFrame(0));
            $strictDecode($emit($C, $H, 9, $ct)[0]['payload'], $K);
            $feed($C, $H, $P, $settingsFrame(4096));
            $b = $emit($C, $H, 11, $ct)[0]['payload'];
            $transResults["0_then_4096_{$tag}"] = str_starts_with($b, "\x3f\xe1\x0f")
               && ($toMap($strictDecode($b, $K))['content-type'] ?? '') === 'text/plain'
               && ($isLive ? $H->Outbound?->maximum === 2048 : $H->Outbound === null);

            // 0 -> resp -> 4096, 0, 2048 (active is already 0 -> emits ONLY 2048, no redundant \x20)
            [$C, , $P, $H, $K] = $mk('10.90.2.7');
            $feed($C, $H, $P, $settingsFrame(0));
            $strictDecode($emit($C, $H, 9, $ct)[0]['payload'], $K);
            $feed($C, $H, $P, $settingsFrame(4096, 0, 2048));
            $b = $emit($C, $H, 11, $ct)[0]['payload'];
            $transResults["0_then_4096_0_2048_{$tag}"] = str_starts_with($b, "\x3f\xe1\x0f")
               && ($toMap($strictDecode($b, $K))['content-type'] ?? '') === 'text/plain';
         }

         // 4096 -> 3072 clamps first pending to 2048 (3f e1 0f), stays null on #1-#3, promotes on #4 with NO dup
         for ($attempt = 0; $attempt < 2; $attempt++) {
            $secBefore = time();
            [$C3072, , $P3072, $H3072] = $newH2('10.90.2.8');
            $K3072 = new HPACK(4096);
            $feed($C3072, $H3072, $P3072, $settingsFrame(3072));
            $b3072a = $emit($C3072, $H3072, 1, $ct)[0]['payload'];
            $nullAfter3072a = $H3072->Outbound === null;
            $m3072a = $toMap($strictDecode($b3072a, $K3072));
            $b3072b = $emit($C3072, $H3072, 3, $ct)[0]['payload'];
            $nullAfter3072b = $H3072->Outbound === null;
            $m3072b = $toMap($strictDecode($b3072b, $K3072));
            $b3072c = $emit($C3072, $H3072, 5, $ct)[0]['payload'];
            $nullAfter3072c = $H3072->Outbound === null;
            $m3072c = $toMap($strictDecode($b3072c, $K3072));
            $b3072d = $emit($C3072, $H3072, 7, $ct)[0]['payload'];
            $m3072d = $toMap($strictDecode($b3072d, $K3072));
            if (time() === $secBefore || $attempt === 1) {
               $transResults['3072_clamp_lazy_no_dup'] = str_starts_with($b3072a, "\x3f\xe1\x0f")
                  && $nullAfter3072a
                  && ($m3072a[':status'] ?? '') === '200'
                  && str_starts_with($b3072b, "\x3f\xe1\x0f") === false
                  && $nullAfter3072b
                  && ($m3072b[':status'] ?? '') === '200'
                  && str_starts_with($b3072c, "\x3f\xe1\x0f") === false
                  && $nullAfter3072c
                  && ($m3072c[':status'] ?? '') === '200'
                  && str_starts_with($b3072d, "\x3f\xe1\x0f") === false
                  && $H3072->Outbound?->maximum === 2048
                  && ($m3072d[':status'] ?? '') === '200';
               break;
            }
         }

         // Shrink AFTER FLAG_TABLE_CAPPED (4096 -> 2048 -> resp #1 [CAPPED] -> 512 -> resp #2 emits 3f e1 03!)
         [$Ccs, , $Pcs, $Hcs] = $newH2('10.90.2.9');
         $Kcs = new HPACK(4096);
         $feed($Ccs, $Hcs, $Pcs, $settingsFrame(2048));
         $bcs1 = $emit($Ccs, $Hcs, 1, $ct)[0]['payload'];
         $strictDecode($bcs1, $Kcs);
         $feed($Ccs, $Hcs, $Pcs, $settingsFrame(512));
         $bcs2 = $emit($Ccs, $Hcs, 3, $ct)[0]['payload'];
         $transResults['shrink_after_capped'] = str_starts_with($bcs1, "\x3f\xe1\x0f")
            && str_starts_with($bcs2, "\x3f\xe1\x03")
            && $Hcs->Outbound?->maximum === 512
            && ($toMap($strictDecode($bcs2, $Kcs))[':status'] ?? '') === '200';

         // Non-table-size SETTINGS ids (INITIAL_WINDOW_SIZE=4, MAX_CONCURRENT_STREAMS=3) must never overwrite table size
         [$CmixSet, , $PmixSet, $HmixSet] = $newH2('10.90.2.11');
         $KmixSet = new HPACK(4096);
         $mixSetFrame = Frame::pack(
            HTTP2::FRAME_SETTINGS,
            0,
            0,
            pack('nNnNnN', 1, 512, 4, 65535, 3, 100)
         );
         $feed($CmixSet, $HmixSet, $PmixSet, $mixSetFrame);
         $bmixSet = $emit($CmixSet, $HmixSet, 1, $ct)[0]['payload'];
         $transResults['non_id1_settings_ignored'] = str_starts_with($bmixSet, "\x3f\xe1\x03")
            && $HmixSet->Outbound?->maximum === 512
            && ($toMap($strictDecode($bmixSet, $KmixSet))[':status'] ?? '') === '200';

         // prepend() clears FLAG_TABLE_ZERO so subsequent growth to 2048 promotes properly
         for ($attempt = 0; $attempt < 2; $attempt++) {
            $secBefore = time();
            [$Czp, , $Pzp, $Hzp] = $newH2('10.90.2.10');
            $Kzp = new HPACK(4096);
            $feed($Czp, $Hzp, $Pzp, $settingsFrame(0));
            $h = $headersFrame(1, 'GET', '/p');
            $Hzp->decode($Czp, $h, strlen($h));
            $Hzp->outbox = '';
            $Hzp->deny(1, 403);
            $d1 = $parseFrames($Hzp->outbox)[0]['payload'] ?? '';
            $strictDecode($d1, $Kzp);
            $feed($Czp, $Hzp, $Pzp, $settingsFrame(2048));
            $h2 = $headersFrame(3, 'GET', '/p');
            $Hzp->decode($Czp, $h2, strlen($h2));
            $Hzp->outbox = '';
            $Hzp->deny(3, 403);
            $d2 = $parseFrames($Hzp->outbox)[0]['payload'] ?? '';
            $strictDecode($d2, $Kzp);
            foreach ([5, 7, 9, 11] as $sid) {
               $strictDecode($emit($Czp, $Hzp, $sid, $ct)[0]['payload'], $Kzp);
            }
            if (time() === $secBefore || $attempt === 1) {
               $transResults['prepend_clears_zero'] = ($d1[0] ?? '') === "\x20"
                  && str_starts_with($d2, "\x3f\xe1\x0f")
                  && $Hzp->Outbound instanceof Table
                  && $Hzp->Outbound->maximum === 2048;
               break;
            }
         }

         yield new Assertion(
            description: 'Every peer SETTINGS_HEADER_TABLE_SIZE transition (incl. shrink after CAPPED and prepend zero-clear) emits exact RFC 7541 §4.2 updates'
         )
            ->expect($transResults)
            ->to->be(array_fill_keys(array_keys($transResults), true))
            ->assert();

         // ====================================================================
         // (3) Pending resize propagation across every emitter path
         // ====================================================================
         $emitResults = [];
         foreach (['null' => false, 'live' => true] as $tag => $isLive) {
            $mk = static function (string $IP) use ($isLive, $liveH2, $newH2): array {
               if ($isLive) {
                  return $liveH2($IP);
               }
               $n = $newH2($IP);
               $n[] = new HPACK(4096);

               return $n;
            };

            // deny() on 0, 2048, 512, and multi-entry interval min (0, 1024) + (512, 2048)
            [$C, , $P, $H, $K] = $mk('10.90.3.1');
            $feed($C, $H, $P, $settingsFrame(0));
            $h = $headersFrame(9, 'GET', '/p');
            $H->decode($C, $h, strlen($h));
            $H->outbox = '';
            $H->deny(9, 403);
            $f = $parseFrames($H->outbox);
            $emitResults["deny0_{$tag}"] = ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'] ?? '', $K))[':status'] ?? '') === '403';

            [$C, , $P, $H, $K] = $mk('10.90.3.2');
            $feed($C, $H, $P, $settingsFrame(2048));
            $h = $headersFrame(9, 'GET', '/p');
            $H->decode($C, $h, strlen($h));
            $H->outbox = '';
            $H->deny(9, 403);
            $f = $parseFrames($H->outbox);
            $emitResults["deny2048_{$tag}"] = ($isLive
               ? ($f[0]['payload'][0] ?? '') !== "\x3f"
               : str_starts_with($f[0]['payload'] ?? '', "\x3f\xe1\x0f"))
               && ($toMap($strictDecode($f[0]['payload'] ?? '', $K))[':status'] ?? '') === '403';

            [$C, , $P, $H, $K] = $mk('10.90.3.3');
            $feed($C, $H, $P, $settingsFrame(0, 1024));
            $h = $headersFrame(9, 'GET', '/p');
            $H->decode($C, $h, strlen($h));
            $H->outbox = '';
            $H->deny(9, 403);
            $f = $parseFrames($H->outbox);
            $emitResults["deny_0_1024_{$tag}"] = str_starts_with($f[0]['payload'] ?? '', "\x20\x3f\xe1\x07")
               && ($toMap($strictDecode($f[0]['payload'] ?? '', $K))[':status'] ?? '') === '403';

            [$C, , $P, $H, $K] = $mk('10.90.3.31');
            $feed($C, $H, $P, $settingsFrame(512, 2048));
            $h = $headersFrame(9, 'GET', '/p');
            $H->decode($C, $h, strlen($h));
            $H->outbox = '';
            $H->deny(9, 403);
            $f = $parseFrames($H->outbox);
            $emitResults["deny_512_2048_{$tag}"] = str_starts_with($f[0]['payload'] ?? '', "\x3f\xe1\x03\x3f\xe1\x0f")
               && ($toMap($strictDecode($f[0]['payload'] ?? '', $K))[':status'] ?? '') === '403';

            // expire() multipart upload deadline -> 408 HEADERS starts with \x20
            [$C, , $P, $H, $K] = $mk('10.90.3.4');
            $h = $headersFrame(9, 'POST', '/slow', [['content-type', 'multipart/form-data; boundary=b1']], false);
            $H->decode($C, $h, strlen($h));
            $H->outbox = '';
            $feed($C, $H, $P, $settingsFrame(0));
            $H->Streams[9]->deadline = hrtime(true) - 1_000_000;
            $callExpire($H);
            $f = $parseFrames($H->outbox . $drain($P));
            $expHdr = '';
            foreach ($f as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 9) {
                  $expHdr = $fr['payload'];
                  break;
               }
            }
            $emitResults["expire0_{$tag}"] = ($expHdr[0] ?? '') === "\x20"
               && ($toMap($strictDecode($expHdr, $K))[':status'] ?? '') === '408';

            // Sync frame() & trail() budget refusals
            [$C, , $P, $H, $K] = $mk('10.90.3.5');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, str_repeat('B', 8192), [], 200, 'GET', true);
            $emitResults["frameRefuseSync_{$tag}"] = ($f[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))[':status'] ?? '') === '200';

            [$C, , $P, $H, $K] = $mk('10.90.3.6');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, str_repeat('B', 8192), ['grpc-status' => '0'], 200, 'GET', true);
            $emitResults["trailRefuseSync_{$tag}"] = ($f[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))[':status'] ?? '') === '200';

            // Materialized-stream frame() & trail() budget refusals (endStream=false -> real Stream in $H->Streams)
            [$C, , $P, $H, $K] = $mk('10.90.3.51');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, str_repeat('B', 8192), [], 200, 'POST', true, false);
            $emitResults["frameRefuseMat_{$tag}"] = ($f[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))[':status'] ?? '') === '200';

            [$C, , $P, $H, $K] = $mk('10.90.3.52');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, str_repeat('B', 8192), ['grpc-status' => '0'], 200, 'POST', true, false);
            $emitResults["trailRefuseMat_{$tag}"] = ($f[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))[':status'] ?? '') === '200';

            // Sync trailer-block refusal (body fits 3,500 B budget, 4,000 B trailer overflows combined weigh)
            [$C, , $P, $H, $K] = $mk('10.90.3.53');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, 'x', ['grpc-status' => '13', 'grpc-message' => str_repeat('m', 4000)], 200, 'GET', true, true, null, '', 3500);
            $emitResults["trailBlockRefuse_{$tag}"] = ($f[1]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))[':status'] ?? '') === '200';

            // Large Trailers-Only (> 256 B), Small Trailers-Only (<= 256 B), AND empty-body gRPC OK
            [$C, , $P, $H, $K] = $mk('10.90.3.7');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, '', ['grpc-status' => '13', 'grpc-message' => str_repeat('m', 400)]);
            $emitResults["largeTrailersOnly_{$tag}"] = count($f) === 1
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))['grpc-status'] ?? '') === '13';

            [$C, , $P, $H, $K] = $mk('10.90.3.71');
            $feed($C, $H, $P, $settingsFrame(0));
            $f = $emit($C, $H, 9, $ct, '', ['grpc-status' => '13']);
            $emitResults["smallTrailersOnly_{$tag}"] = count($f) === 1
               && ($f[0]['payload'][0] ?? '') === "\x20"
               && ($toMap($strictDecode($f[0]['payload'], $K))['grpc-status'] ?? '') === '13';

            [$C, , $P, $H, $K] = $mk('10.90.3.711');
            $f = $emit($C, $H, 9, ['Content-Type' => 'application/grpc'], '', ['grpc-status' => '0']);
            $emitResults["emptyBodyGrpcOk_{$tag}"] = count($f) === 1
               && ($toMap($strictDecode($f[0]['payload'], $K))['grpc-status'] ?? '') === '0';
         }

         // Null-table Set-Cookie in frame() & trail(), cold AND warm static cache with pending resize, and parked prepare()
         [$Cn1, , $Pn1, $Hn1] = $newH2('10.90.3.72');
         $Kn1 = new HPACK(4096);
         $feed($Cn1, $Hn1, $Pn1, $settingsFrame(0));
         $fScFrame = $emit($Cn1, $Hn1, 1, $ct, 'ok', [], 200, 'GET', false, true, 'sid=null-frame');
         $emitResults['nullSetCookieFrame'] = ($fScFrame[0]['payload'][0] ?? '') === "\x20"
            && ($toMap($strictDecode($fScFrame[0]['payload'], $Kn1))['set-cookie'] ?? '') === 'sid=null-frame';

         [$Cn2, , $Pn2, $Hn2] = $newH2('10.90.3.73');
         $Kn2 = new HPACK(4096);
         $feed($Cn2, $Hn2, $Pn2, $settingsFrame(0));
         $fScTrail = $emit($Cn2, $Hn2, 1, ['Content-Type' => 'application/grpc'], 'ok', ['grpc-status' => '0'], 200, 'POST', false, true, 'sid=null-trail');
         $emitResults['nullSetCookieTrail'] = ($fScTrail[0]['payload'][0] ?? '') === "\x20"
            && ($toMap($strictDecode($fScTrail[0]['payload'], $Kn2))['set-cookie'] ?? '') === 'sid=null-trail';

         $CachedTrailBlockProp->setValue(null, '');
         $CachedTrailHdrProp->setValue(null, '');
         [$Cn3, , $Pn3, $Hn3] = $newH2('10.90.3.74');
         $Kn3 = new HPACK(4096);
         $feed($Cn3, $Hn3, $Pn3, $settingsFrame(0));
         $fGrpcNull1 = $emit($Cn3, $Hn3, 1, ['Content-Type' => 'application/grpc'], 'ok', ['grpc-status' => '0'], 200, 'POST');
         $fGrpcNull2 = $emit($Cn3, $Hn3, 3, ['Content-Type' => 'application/grpc'], 'ok', ['grpc-status' => '0'], 200, 'POST');
         $cachedTB = (string) $CachedTrailBlockProp->getValue(null);
         $emitResults['nullGrpcPrefixNoCacheLeak'] = ($fGrpcNull1[0]['payload'][0] ?? '') === "\x20"
            && ($fGrpcNull2[0]['payload'][0] ?? '') === "\x88"
            && ($cachedTB[0] ?? '') === "\x88"
            && ($toMap($strictDecode($fGrpcNull1[0]['payload'], $Kn3))['content-type'] ?? '') === 'application/grpc'
            && ($toMap($strictDecode($fGrpcNull2[0]['payload'], $Kn3))['content-type'] ?? '') === 'application/grpc';

         // Warm static cache hit with pending SETTINGS(0) on a fresh null-table connection still prepends \x20
         [$Cn3w, , $Pn3w, $Hn3w] = $newH2('10.90.3.741');
         $Kn3w = new HPACK(4096);
         $feed($Cn3w, $Hn3w, $Pn3w, $settingsFrame(0));
         $fGrpcWarm = $emit($Cn3w, $Hn3w, 1, ['Content-Type' => 'application/grpc'], 'ok', ['grpc-status' => '0'], 200, 'POST');
         $emitResults['warmGrpcCachePendingResize'] = ($fGrpcWarm[0]['payload'][0] ?? '') === "\x20"
            && (((string) $CachedTrailBlockProp->getValue(null))[0] ?? '') === "\x88"
            && ($toMap($strictDecode($fGrpcWarm[0]['payload'], $Kn3w))['content-type'] ?? '') === 'application/grpc';

         [$Cn4, , $Pn4, $Hn4] = $newH2('10.90.3.75');
         $Kn4 = new HPACK(4096);
         $feed($Cn4, $Hn4, $Pn4, $settingsFrame(0));
         $fPrepNull = $emit($Cn4, $Hn4, 1, ['Content-Type' => 'application/grpc'], str_repeat('P', 70_000), ['grpc-status' => '0'], 200, 'POST');
         $emitResults['nullPreparePrefix'] = ($fPrepNull[0]['payload'][0] ?? '') === "\x20"
            && ($toMap($strictDecode($fPrepNull[0]['payload'], $Kn4))['content-type'] ?? '') === 'application/grpc';

         // Live sync & materialized refusals keep dynamic table 100% synced for subsequent streams
         [$Cr, , , $Hr, $Kr] = $liveH2('10.90.3.8');
         $fr1 = $emit($Cr, $Hr, 9, ['Content-Type' => 'text/css'], str_repeat('B', 8192), [], 200, 'GET', true);
         $fr2 = $emit($Cr, $Hr, 11, ['Content-Type' => 'text/csv'], '', ['grpc-status' => '13', 'grpc-message' => str_repeat('m', 3000)], 200, 'GET', true);
         $fr3 = $emit($Cr, $Hr, 13, ['Content-Type' => 'text/xml'], str_repeat('B', 8192), [], 200, 'POST', true, false);
         foreach ([...$fr1, ...$fr2, ...$fr3] as $x) {
            if ($x['type'] === HTTP2::FRAME_HEADERS) {
               $strictDecode($x['payload'], $Kr);
            }
         }
         $refusalSyncOk = ($fr2[0]['type'] ?? -1) === HTTP2::FRAME_RST_STREAM;
         foreach ([15 => 'text/css', 17 => 'text/csv', 19 => 'text/xml', 21 => 'text/plain'] as $sid => $expectedCt) {
            if (($toMap($strictDecode($emit($Cr, $Hr, $sid, ['Content-Type' => $expectedCt])[0]['payload'], $Kr))['content-type'] ?? '') !== $expectedCt) {
               $refusalSyncOk = false;
            }
         }
         $emitResults['liveRefusalSync'] = $refusalSyncOk;

         // drain() parked trailers with mid-flight SETTINGS(0)
         [$Cd, $Sd, $Pd, $Hd, $Kd] = $liveH2('10.90.3.9');
         $drain($Pd);
         $fd = $emit($Cd, $Hd, 9, $ct, str_repeat('Q', 70_000), ['grpc-status' => '0']);
         foreach ($fd as $x) {
            if ($x['type'] === HTTP2::FRAME_HEADERS) {
               $strictDecode($x['payload'], $Kd);
            }
         }
         $sm = $emit($Cd, $Hd, 11, ['Content-Type' => 'text/css'], '')[0]['payload'];
         $drainSiblingOk = ($toMap($strictDecode($sm, $Kd))['content-type'] ?? '') === 'text/css';
         $winWire = $settingsFrame(0)
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 200_000))
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 9, pack('N', 200_000));
         fwrite($Pd, $winWire);
         $Cd->reading($Sd);
         $parkedRaw = '';
         $parkedDec = null;
         foreach ($parseFrames($Hd->outbox . $drain($Pd)) as $x) {
            if ($x['type'] === HTTP2::FRAME_HEADERS && $x['stream'] === 9) {
               $parkedRaw = $x['payload'];
               $parkedDec = $strictDecode($parkedRaw, $Kd);
            }
         }
         $emitResults['drainParkedTrailer'] = $drainSiblingOk
            && ($parkedRaw[0] ?? '') === "\x20"
            && $parkedDec === [['grpc-status', '0']];

         // 103 Early Hints, Writer::open(), SSE::open() GET & HEAD after SETTINGS(0)
         $handlers = [
            'hint' => ['GET', static fn (Request $Q, Response $S): Response => $S->hint(['/a.css' => 'style'])(code: 200, body: 'x')],
            'writerOpen' => ['GET', static fn (Request $Q, Response $S): Response => $S->defer(static function (Response $S): void {
               $S->Stream->open('text/plain');
               $S->Stream->write('abc');
               $S->Stream->close(['grpc-status' => '0']);
            })],
            'sseOpenGet' => ['GET', static fn (Request $Q, Response $S): Response => $S->SSE->open()],
            'sseOpenHead' => ['HEAD', static fn (Request $Q, Response $S): Response => $S->SSE->open()],
         ];
         $hIdx = 10;
         foreach ($handlers as $name => [$method, $handlerFn]) {
            [$Ch, $Sh, $Ph, $Hh, $Kh] = $liveH2('10.90.3.' . (++$hIdx));
            $feed($Ch, $Hh, $Ph, $settingsFrame(0));
            SAPI::$Handler = $handlerFn;
            fwrite($Ph, $headersFrame(9, $method, "/{$name}"));
            $readAll($Ch, $Sh);
            $pumpReactor($Select, 3);
            $firstByte = null;
            $decodedStatuses = [];
            foreach ($parseFrames($drain($Ph)) as $x) {
               if ($x['type'] === HTTP2::FRAME_HEADERS) {
                  $firstByte ??= ($x['payload'][0] ?? '');
                  $decodedStatuses[] = $toMap($strictDecode($x['payload'], $Kh))[':status'] ?? null;
               }
            }
            $expectedFirst = $name === 'hint' ? '103' : '200';
            $emitResults[$name] = $firstByte === "\x20" && ($decodedStatuses[0] ?? null) === $expectedFirst;
         }

         // Writer::close() after mid-stream SETTINGS(0) between open() and close()
         [$Cw, $Sw, $Pw, $Hw, $Kw] = $liveH2('10.90.3.20');
         SAPI::$Handler = static fn (Request $Q, Response $S): Response => $S->defer(static function (Response $S): void {
            $S->Stream->open('text/plain');
            $S->Stream->write('abc');
            $S->sleep(0.03);
            $S->Stream->close(['grpc-status' => '0']);
         });
         fwrite($Pw, $headersFrame(9, 'GET', '/writer-close'));
         $readAll($Cw, $Sw);
         $pumpReactor($Select, 1);
         foreach ($parseFrames($drain($Pw)) as $x) {
            if ($x['type'] === HTTP2::FRAME_HEADERS) {
               $strictDecode($x['payload'], $Kw);
            }
         }
         $Hw->decode($Cw, $settingsFrame(0), 15);
         $deadline = microtime(true) + 0.35;
         while (microtime(true) < $deadline) {
            $pumpReactor($Select, 2);
         }
         $closeHdr = '';
         foreach ($parseFrames($drain($Pw)) as $x) {
            if ($x['type'] === HTTP2::FRAME_HEADERS) {
               $closeHdr = $x['payload'];
            }
         }
         $emitResults['writerClose'] = ($closeHdr[0] ?? '') === "\x20"
            && $strictDecode($closeHdr, $Kw) === [['grpc-status', '0']];

         yield new Assertion(
            description: 'Every emitter path flushes pending table size updates without leaking prefixes into static caches'
         )
            ->expect($emitResults)
            ->to->be(array_fill_keys(array_keys($emitResults), true))
            ->assert();

         // ====================================================================
         // (4) Live CRIME/BREACH Never-Indexed, zero leak (incl. trail()), Redactable,
         //     primary/secondary memo heap bounds, and synchronous owner wire ordering
         // ====================================================================
         $allSecrets = array_keys(Table::SENSITIVE);
         foreach (HTTP::SECRET_HEADERS as $sn) {
            if (isSet(Table::SENSITIVE[$sn]) === false) {
               $allSecrets[] = $sn;
            }
         }
         $allSecrets[] = 'x-trace-bin';

         $req1AllNI = true;
         foreach ($allSecrets as $idx => $name) {
            [$Cs, , , $Hs] = $newH2('10.90.4.' . (1 + $idx));
            $val = 'v-secret';
            $payload = $emit($Cs, $Hs, 1, [$name => $val])[0]['payload'];
            $expectedPrefix = match ($name) {
               'authorization' => "\x1f\x08",
               'cookie' => "\x1f\x11",
               'proxy-authenticate' => "\x1f\x21",
               'proxy-authorization' => "\x1f\x22",
               'set-cookie' => "\x1f\x28",
               'www-authenticate' => "\x1f\x2e",
               default => "\x10" . chr(strlen($name)) . $name,
            };
            if (str_contains($payload, "{$expectedPrefix}\x08{$val}") === false) {
               $req1AllNI = false;
            }
         }

         $CompiledProp->setValue(null, []);
         [$Cl, , , $Hl] = $liveH2('10.90.4.99');
         $liveAllNI = true;
         $sid = 9;
         foreach ($allSecrets as $name) {
            $val = 'v-secret';
            $payload = $emit($Cl, $Hl, $sid, [$name => $val])[0]['payload'];
            $sid += 2;
            $expectedPrefix = match ($name) {
               'authorization' => "\x1f\x08",
               'cookie' => "\x1f\x11",
               'proxy-authenticate' => "\x1f\x21",
               'proxy-authorization' => "\x1f\x22",
               'set-cookie' => "\x1f\x28",
               'www-authenticate' => "\x1f\x2e",
               default => "\x10" . chr(strlen($name)) . $name,
            };
            if (str_contains($payload, "{$expectedPrefix}\x08{$val}") === false) {
               $liveAllNI = false;
            }
         }

         // Secret trailers (including Table::SENSITIVE additions) must NOT enter static trailer caches
         $CachedTrailBlockProp->setValue(null, '');
         $CachedTrailHdrProp->setValue(null, '');
         $CachedTrailersProp->setValue(null, []);
         $CachedTrailEncProp->setValue(null, '');
         $SecretTrailersProp->setValue(null, []);
         [$Ctsc, , , $Htsc] = $newH2('10.90.4.100');
         $emit($Ctsc, $Htsc, 1, ['Content-Type' => 'application/grpc'], 'ok', ['grpc-status' => '0'], 200, 'POST', false, true, 'sid=trail-secret-1172');
         $trailSecretExcluded = str_contains((string) $CachedTrailHdrProp->getValue(null), 'trail-secret-1172') === false
            && str_contains((string) $CachedTrailBlockProp->getValue(null), 'trail-secret-1172') === false;
         $secretTrailerExcluded = true;
         $tsSid = 3;
         foreach (['x-xsrf-token', 'x-api-key', 'x-trace-bin'] as $stName) {
            $emit($Ctsc, $Htsc, $tsSid, ['Content-Type' => 'application/grpc'], 'ok', [$stName => 'secret-tr-val'], 200, 'POST');
            $tsSid += 2;
            if (isSet($CachedTrailersProp->getValue(null)[$stName]) || str_contains((string) $CachedTrailEncProp->getValue(null), 'secret-tr-val')) {
               $secretTrailerExcluded = false;
            }
         }

         $OutLive = $Hl->Outbound;
         $secretLeaked = false;
         foreach ($CompiledProp->getValue(null) as $k => $_) {
            if (str_contains((string) $k, 'v-secret')) {
               $secretLeaked = true;
            }
         }
         if ($OutLive instanceof Table) {
            foreach ([$OutLive->memoHeader, $OutLive->memoBase, $OutLive->memoBlock, $OutLive->grpcStamp] as $s) {
               if (str_contains($s, 'v-secret')) {
                  $secretLeaked = true;
               }
            }
            foreach ($IndexProp->getValue($OutLive) as $k => $_) {
               if (str_contains((string) $k, 'v-secret')) {
                  $secretLeaked = true;
               }
            }
            foreach ($ExtraProp->getValue($OutLive) as $k => $v) {
               if (str_contains((string) $k, 'v-secret') || str_contains($v, 'v-secret')) {
                  $secretLeaked = true;
               }
            }
         }

         // Redactable dump of Decoder_HTTP2 masks Table buffers (including non-indexed custom marker)
         $emit($Cl, $Hl, $sid, ['X-Dump-Marker' => 'marker-1172-secret']);
         $sid += 2;
         $emit($Cl, $Hl, $sid, ['X-Dump-Marker' => 'marker-1172-secret']);
         ob_start();
         var_dump($Hl);
         $decoderDump = (string) ob_get_clean();
         $dumpMasked = str_contains($decoderDump, 'Sat, 19 Dec 2026') === false
            && str_contains($decoderDump, 'marker-1172-secret') === false
            && str_contains($decoderDump, 'v-secret') === false;

         // Live memo heap bounds: ~700 B single-route arms primary, 1.85 KB headers omit $memoBlock and cap $memoExtra <= 1 entry / 2,048 B,
         // and 12 compact routes stay within 16 entries / 2,048 B
         [$Ccap, , , $Hcap, $Kcap] = $liveH2('10.90.4.101');
         $capSid = 9;
         $csp700 = str_repeat('x', 620);
         $b700a = $emit($Ccap, $Hcap, $capSid, $ct + ['Content-Security-Policy' => $csp700], 'ok')[0]['payload'];
         $capSid += 2;
         $b700b = $emit($Ccap, $Hcap, $capSid, $ct + ['Content-Security-Policy' => $csp700], 'ok')[0]['payload'];
         $capSid += 2;
         $primary700Hit = $strictDecode($b700a, $Kcap) !== null
            && $strictDecode($b700b, $Kcap) !== null
            && $b700a === $b700b
            && $Hcap->Outbound instanceof Table
            && str_contains($Hcap->Outbound->memoHeader, $csp700)
            && $Hcap->Outbound->memoBlock === '';
         [$Ccap2, , , $Hcap2, $Kcap2] = $liveH2('10.90.4.1011');
         $cap2Sid = 9;
         for ($i = 0; $i < 12; $i++) {
            $loc = '/' . str_repeat('a', 1800) . $i;
            foreach ([0, 1] as $_) {
               $strictDecode($emit($Ccap2, $Hcap2, $cap2Sid, ['Location' => $loc], '', [], 301)[0]['payload'], $Kcap2);
               $cap2Sid += 2;
            }
         }
         $hugeMemoBounded = $Hcap2->Outbound instanceof Table
            && strlen($Hcap2->Outbound->memoHeader) <= 2048
            && $Hcap2->Outbound->memoBlock === ''
            && count($ExtraProp->getValue($Hcap2->Outbound)) === 0
            && $BytesProp->getValue($Hcap2->Outbound) === 0;
         [$Ccap3, , , $Hcap3, $Kcap3] = $liveH2('10.90.4.1012');
         $cap3Sid = 9;
         for ($i = 0; $i < 12; $i++) {
            $loc = '/' . str_repeat('b', 410) . $i;
            foreach ([0, 1] as $_) {
               $strictDecode($emit($Ccap3, $Hcap3, $cap3Sid, ['Location' => $loc], '', [], 301)[0]['payload'], $Kcap3);
               $cap3Sid += 2;
            }
         }
         $mediumMemoBounded = $Hcap3->Outbound instanceof Table
            && count($ExtraProp->getValue($Hcap3->Outbound)) >= 2
            && count($ExtraProp->getValue($Hcap3->Outbound)) <= 16
            && $BytesProp->getValue($Hcap3->Outbound) <= 2560;

         // Synchronous stream-close owner emitting a sibling response stays in exact HPACK wire order across $Finish, refusal, Writer, and drain() failure
         [$Cown, , , $Hown, $Kown] = $liveH2('10.90.4.102');
         $Hown->decode($Cown, $headersFrame(9, 'POST', '/owner', [], false), strlen($headersFrame(9, 'POST', '/owner', [], false)));
         $Hown->decode($Cown, $headersFrame(11, 'POST', '/sib', [], false), strlen($headersFrame(11, 'POST', '/sib', [], false)));
         $ownerWire = '';
         $SyncOwner = new class($Cown, $ownerWire) implements Disconnecting {
            private Connection $Conn;
            private string $wire;

            public function __construct (Connection $Conn, string &$wire)
            {
               $this->Conn = $Conn;
               $this->wire = &$wire;
            }

            public function disconnect (string $reason = ''): void
            {
               $ResSib = new Response(code: 200, body: 'sib');
               $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $ResSib->Header->set('Content-Type', 'text/csv');
               $ReqSib = new Request;
               $ReqSib->method = 'POST';
               $ReqSib->stream = 11;
               $len = null;
               $this->wire .= Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
            }
         };
         Ownership::attach($Hown->Streams[9], $SyncOwner);
         $ResOwn = new Response(code: 200, body: 'own');
         $ResOwn->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
         $ResOwn->Header->set('Content-Type', 'text/csv');
         $ReqOwn = new Request;
         $ReqOwn->method = 'POST';
         $ReqOwn->stream = 9;
         $ownLen = null;
         $ownRet = Encoder_HTTP2::frame($ResOwn, 200, $ReqOwn, [], $Cown, $ownLen);
         $allOwnerFrames = $parseFrames($ownerWire . $ownRet);
         $ownerOrderOk = true;
         $ownerStreams = [];
         foreach ($allOwnerFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $dec = $strictDecode($fr['payload'], $Kown);
               if ($dec === null || ($toMap($dec)['content-type'] ?? '') !== 'text/csv') {
                  $ownerOrderOk = false;
               }
               $ownerStreams[] = $fr['stream'];
            }
         }
         $ownerOrderOk = $ownerOrderOk && $ownerStreams === [9, 11];

         // Refusal path with deny() size-update already in $H->outbox + sync owner emitting sibling
         [$CrefO, , $PrefO, $HrefO, $KrefO] = $liveH2('10.90.4.103');
         $HrefO->decode($CrefO, $headersFrame(9, 'POST', '/r9', [], false), strlen($headersFrame(9, 'POST', '/r9', [], false)));
         $HrefO->decode($CrefO, $headersFrame(11, 'POST', '/r11', [], false), strlen($headersFrame(11, 'POST', '/r11', [], false)));
         $HrefO->decode($CrefO, $headersFrame(13, 'GET', '/r13'), strlen($headersFrame(13, 'GET', '/r13')));
         $feed($CrefO, $HrefO, $PrefO, $settingsFrame(0));
         $HrefO->deny(13, 403); // places \x20 403 HEADERS into $HrefO->outbox
         $refOwnerWire = '';
         Ownership::attach($HrefO->Streams[9], new class($CrefO, $refOwnerWire) implements Disconnecting {
            private Connection $Conn;
            private string $wire;

            public function __construct (Connection $Conn, string &$wire)
            {
               $this->Conn = $Conn;
               $this->wire = &$wire;
            }

            public function disconnect (string $reason = ''): void
            {
               $ResSib = new Response(code: 200, body: 's');
               $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $ResSib->Header->set('Content-Type', 'text/plain');
               $ReqSib = new Request;
               $ReqSib->method = 'POST';
               $ReqSib->stream = 11;
               $len = null;
               $prev = TCP_Server_CLI::$maxWorkerPendingBytes;
               TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
               try {
                  $this->wire .= Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
               }
               finally {
                  TCP_Server_CLI::$maxWorkerPendingBytes = $prev;
               }
            }
         });
         $ResRefO = new Response(code: 200, body: str_repeat('R', 8192));
         $ResRefO->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
         $ResRefO->Header->set('Content-Type', 'text/plain');
         $ReqRefO = new Request;
         $ReqRefO->method = 'POST';
         $ReqRefO->stream = 9;
         $refOLen = null;
         $prevRefMax = TCP_Server_CLI::$maxWorkerPendingBytes;
         TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + 400;
         try {
            $refORet = Encoder_HTTP2::frame($ResRefO, 200, $ReqRefO, [], $CrefO, $refOLen);
         }
         finally {
            TCP_Server_CLI::$maxWorkerPendingBytes = $prevRefMax;
         }
         $refOrderStreams = [];
         $refOrderOk = true;
         foreach ($parseFrames($refOwnerWire . $refORet) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               if ($strictDecode($fr['payload'], $KrefO) === null) {
                  $refOrderOk = false;
               }
               $refOrderStreams[] = $fr['stream'];
            }
         }
         $refOrderOk = $refOrderOk && $refOrderStreams === [13, 11, 9];

         // drain() file-segment open failure closing Stream with sync owner + custom Header::build() appending to $H2->outbox
         [$Cdrn, , , $Hdrn, $Kdrn] = $liveH2('10.90.4.104');
         $Hdrn->decode($Cdrn, $headersFrame(9, 'POST', '/d9', [], false), strlen($headersFrame(9, 'POST', '/d9', [], false)));
         $Hdrn->decode($Cdrn, $headersFrame(11, 'POST', '/d11', [], false), strlen($headersFrame(11, 'POST', '/d11', [], false)));
         $Hdrn->decode($Cdrn, $headersFrame(13, 'GET', '/d13'), strlen($headersFrame(13, 'GET', '/d13')));
         $drnWire = '';
         Ownership::attach($Hdrn->Streams[9], new class($Cdrn, $drnWire) implements Disconnecting {
            private Connection $Conn;
            private string $wire;

            public function __construct (Connection $Conn, string &$wire)
            {
               $this->Conn = $Conn;
               $this->wire = &$wire;
            }

            public function disconnect (string $reason = ''): void
            {
               $ResSib = new Response(code: 200, body: 'sib');
               $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $ResSib->Header->set('Content-Type', 'text/tab-separated-values');
               $ReqSib = new Request;
               $ReqSib->method = 'POST';
               $ReqSib->stream = 11;
               $len = null;
               $this->wire .= Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
            }
         });
         $tmpDrainFile = tempnam(sys_get_temp_dir(), 'bg_h2_drn_');
         $drainOrderOk = false;
         if (is_string($tmpDrainFile)) {
            file_put_contents($tmpDrainFile, str_repeat('z', 5000));
            clearstatcache(true, $tmpDrainFile);
            $st = stat($tmpDrainFile);
            if ($st !== false) {
               $ResDrn = new Response(code: 200, body: '');
               $UnlinkHdr = new class($tmpDrainFile, $Hdrn) extends ResponseHeader {
                  private string $path;
                  private Decoder_HTTP2 $H2;

                  public function __construct (string $path, Decoder_HTTP2 $H2)
                  {
                     parent::__construct();
                     $this->path = $path;
                     $this->H2 = $H2;
                  }

                  public function build (): true
                  {
                     @unlink($this->path);
                     $this->H2->deny(13, 403);

                     return parent::build();
                  }
               };
               (new ReflectionProperty(Response::class, 'Header'))->setValue($ResDrn, $UnlinkHdr);
               $UnlinkHdr->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $UnlinkHdr->set('Content-Type', 'text/tab-separated-values');
               $ReqDrn = new Request;
               $ReqDrn->method = 'POST';
               $ReqDrn->stream = 9;
               $drnLen = null;
               $drnRet = Encoder_HTTP2::frame(
                  $ResDrn,
                  200,
                  $ReqDrn,
                  [[
                     'file' => $tmpDrainFile,
                     'identity' => [
                        'device' => $st['dev'],
                        'inode' => $st['ino'],
                        'mode' => $st['mode'],
                        'size' => $st['size'],
                        'modified' => $st['mtime'],
                        'changed' => $st['ctime'],
                     ],
                     'parts' => [['offset' => 0, 'length' => 5000]],
                     'pads' => [],
                  ]],
                  $Cdrn,
                  $drnLen
               );
               $drnStreams = [];
               $drnDecOk = true;
               foreach ($parseFrames($drnWire . $drnRet) as $fr) {
                  if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                     $dec = $strictDecode($fr['payload'], $Kdrn);
                     if ($dec === null) {
                        $drnDecOk = false;
                     }
                     $drnStreams[] = $fr['stream'];
                  }
               }
               $drainOrderOk = $drnDecOk && $drnStreams === [13, 9, 11];
            }
            @unlink($tmpDrainFile);
         }

         // Writer HEAD with pending SETTINGS(0, 1024) + sync owner emitting sibling keeps size update first
         [$CwrO, $SwrO, $PwrO, $HwrO, $KwrO] = $liveH2('10.90.4.105');
         $feed($CwrO, $HwrO, $PwrO, $settingsFrame(0, 1024));
         $HwrO->outbox = '';
         $drain($PwrO);
         SAPI::$Handler = static fn (Request $Q, Response $S): Response => $S->defer(
            static function (Response $S) use ($CwrO, $SwrO, $HwrO, $headersFrame): void {
               $h11 = $headersFrame(11, 'POST', '/w11', [], false);
               $HwrO->decode($CwrO, $h11, strlen($h11));
               Ownership::attach($HwrO->Streams[9], new class($CwrO, $SwrO) implements Disconnecting {
                  private Connection $Conn;
                  private mixed $Sock;

                  public function __construct (Connection $Conn, mixed $Sock)
                  {
                     $this->Conn = $Conn;
                     $this->Sock = $Sock;
                  }

                  public function disconnect (string $reason = ''): void
                  {
                     $ResSib = new Response(code: 200, body: 'sib');
                     $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
                     $ResSib->Header->set('Content-Type', 'text/plain');
                     $ReqSib = new Request;
                     $ReqSib->method = 'POST';
                     $ReqSib->stream = 11;
                     $len = null;
                     $wire = Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
                     if ($wire !== '') {
                        $this->Conn->writing($this->Sock, strlen($wire), $wire);
                     }
                  }
               });
               $S->Stream->open('text/plain');
            }
         );
         fwrite($PwrO, $headersFrame(9, 'HEAD', '/writer-head'));
         $readAll($CwrO, $SwrO);
         $pumpReactor($Select, 3);
         $wrFrames = $parseFrames($drain($PwrO));
         $wrStreams = [];
         $wrOrderOk = true;
         foreach ($wrFrames as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               if ($wrStreams === [] && str_starts_with($fr['payload'], "\x20\x3f\xe1\x07") === false) {
                  $wrOrderOk = false;
               }
               if ($strictDecode($fr['payload'], $KwrO) === null) {
                  $wrOrderOk = false;
               }
               $wrStreams[] = $fr['stream'];
            }
         }
         $wrFollow = $emit($CwrO, $HwrO, 15, ['Content-Type' => 'text/plain']);
         $writerOrderOk = $wrOrderOk
            && $wrStreams === [9, 11]
            && $strictDecode($wrFollow[0]['payload'] ?? '', $KwrO) !== null;

         // trail() body refusal + large Trailers-Only refusal + trail() drain() file-failure sync-owner ordering
         $runTrailRefusalOwner = static function (string $IP, string $body, array $trailers) use ($liveH2, $headersFrame, $feed, $settingsFrame, $parseFrames, $strictDecode): bool {
            [$C, , $P, $H, $K] = $liveH2($IP);
            $H->decode($C, $headersFrame(9, 'POST', '/t9', [], false), strlen($headersFrame(9, 'POST', '/t9', [], false)));
            $H->decode($C, $headersFrame(11, 'POST', '/t11', [], false), strlen($headersFrame(11, 'POST', '/t11', [], false)));
            $H->decode($C, $headersFrame(13, 'GET', '/t13'), strlen($headersFrame(13, 'GET', '/t13')));
            $feed($C, $H, $P, $settingsFrame(0));
            $H->deny(13, 403);
            $sibWire = '';
            Ownership::attach($H->Streams[9], new class($C, $sibWire) implements Disconnecting {
               private Connection $Conn;
               private string $wire;

               public function __construct (Connection $Conn, string &$wire)
               {
                  $this->Conn = $Conn;
                  $this->wire = &$wire;
               }

               public function disconnect (string $reason = ''): void
               {
                  $ResSib = new Response(code: 200, body: 's');
                  $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
                  $ResSib->Header->set('Content-Type', 'text/plain');
                  $ReqSib = new Request;
                  $ReqSib->method = 'POST';
                  $ReqSib->stream = 11;
                  $len = null;
                  $prev = TCP_Server_CLI::$maxWorkerPendingBytes;
                  TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
                  try {
                     $this->wire .= Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
                  }
                  finally {
                     TCP_Server_CLI::$maxWorkerPendingBytes = $prev;
                  }
               }
            });
            $Res = new Response(code: 200, body: $body);
            $Res->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
            $Res->Header->set('Content-Type', 'application/grpc');
            $Res->trailers = $trailers;
            $Req = new Request;
            $Req->method = 'POST';
            $Req->stream = 9;
            $len = null;
            $prevMax = TCP_Server_CLI::$maxWorkerPendingBytes;
            TCP_Server_CLI::$maxWorkerPendingBytes = TCP_Server_CLI::$pendingBytes + 400;
            try {
               $ret = Encoder_HTTP2::frame($Res, 200, $Req, [], $C, $len);
            }
            finally {
               TCP_Server_CLI::$maxWorkerPendingBytes = $prevMax;
            }
            $streams = [];
            foreach ($parseFrames($sibWire . $ret) as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  if ($strictDecode($fr['payload'], $K) === null) {
                     return false;
                  }
                  $streams[] = $fr['stream'];
               }
            }

            return ($streams[0] ?? 0) === 13 && ($streams[1] ?? 0) === 11;
         };
         $trailRefOrderOk = $runTrailRefusalOwner('10.90.4.106', str_repeat('R', 8192), ['grpc-status' => '0']);
         $trailToRefOrderOk = $runTrailRefusalOwner('10.90.4.107', '', ['grpc-status' => '13', 'grpc-message' => str_repeat('m', 3000)]);

         // trail() drain() file-segment failure with sync owner + custom Header::build() appending to $H2->outbox
         [$Ctdrn, , , $Htdrn, $Ktdrn] = $liveH2('10.90.4.108');
         $Htdrn->decode($Ctdrn, $headersFrame(9, 'POST', '/td9', [], false), strlen($headersFrame(9, 'POST', '/td9', [], false)));
         $Htdrn->decode($Ctdrn, $headersFrame(11, 'POST', '/td11', [], false), strlen($headersFrame(11, 'POST', '/td11', [], false)));
         $Htdrn->decode($Ctdrn, $headersFrame(13, 'GET', '/td13'), strlen($headersFrame(13, 'GET', '/td13')));
         $tdrnWire = '';
         Ownership::attach($Htdrn->Streams[9], new class($Ctdrn, $tdrnWire) implements Disconnecting {
            private Connection $Conn;
            private string $wire;

            public function __construct (Connection $Conn, string &$wire)
            {
               $this->Conn = $Conn;
               $this->wire = &$wire;
            }

            public function disconnect (string $reason = ''): void
            {
               $ResSib = new Response(code: 200, body: 'sib');
               $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $ResSib->Header->set('Content-Type', 'application/x-ndjson');
               $ReqSib = new Request;
               $ReqSib->method = 'POST';
               $ReqSib->stream = 11;
               $len = null;
               $this->wire .= Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
            }
         });
         $tmpTDrn = tempnam(sys_get_temp_dir(), 'bg_h2_tdrn_');
         $trailDrainOrderOk = false;
         $buildOutboxPreserved = false;
         if (is_string($tmpTDrn)) {
            file_put_contents($tmpTDrn, str_repeat('z', 5000));
            clearstatcache(true, $tmpTDrn);
            $stT = stat($tmpTDrn);
            if ($stT !== false) {
               $ResTDrn = new Response(code: 200, body: '');
               $ResTDrn->trailers = ['grpc-status' => '0'];
               $UnlinkDenyHdr = new class($tmpTDrn, $Htdrn) extends ResponseHeader {
                  private string $path;
                  private Decoder_HTTP2 $H2;

                  public function __construct (string $path, Decoder_HTTP2 $H2)
                  {
                     parent::__construct();
                     $this->path = $path;
                     $this->H2 = $H2;
                  }

                  public function build (): true
                  {
                     @unlink($this->path);
                     $this->H2->deny(13, 403);

                     return parent::build();
                  }
               };
               (new ReflectionProperty(Response::class, 'Header'))->setValue($ResTDrn, $UnlinkDenyHdr);
               $UnlinkDenyHdr->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $UnlinkDenyHdr->set('Content-Type', 'application/x-ndjson');
               $ReqTDrn = new Request;
               $ReqTDrn->method = 'POST';
               $ReqTDrn->stream = 9;
               $tdrnLen = null;
               $tdrnRet = Encoder_HTTP2::frame(
                  $ResTDrn,
                  200,
                  $ReqTDrn,
                  [[
                     'file' => $tmpTDrn,
                     'identity' => [
                        'device' => $stT['dev'],
                        'inode' => $stT['ino'],
                        'mode' => $stT['mode'],
                        'size' => $stT['size'],
                        'modified' => $stT['mtime'],
                        'changed' => $stT['ctime'],
                     ],
                     'parts' => [['offset' => 0, 'length' => 5000]],
                     'pads' => [],
                  ]],
                  $Ctdrn,
                  $tdrnLen
               );
               $tdrnStreams = [];
               $tdrnDecOk = true;
               foreach ($parseFrames($tdrnWire . $tdrnRet) as $fr) {
                  if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                     if ($strictDecode($fr['payload'], $Ktdrn) === null) {
                        $tdrnDecOk = false;
                     }
                     $tdrnStreams[] = $fr['stream'];
                  }
               }
               $trailDrainOrderOk = $tdrnDecOk && $tdrnStreams === [13, 9, 11];
               $buildOutboxPreserved = in_array(13, $tdrnStreams, true);
            }
            @unlink($tmpTDrn);
         }

         // SSE::open() HEAD + Writer::close() + SSE::close() (public Close: callback) sync-owner ordering
         [$CsseH, $SsseH, $PsseH, $HsseH, $KsseH] = $liveH2('10.90.4.109');
         $feed($CsseH, $HsseH, $PsseH, $settingsFrame(0, 1024));
         $HsseH->outbox = '';
         $drain($PsseH);
         SAPI::$Handler = static function (Request $Q, Response $S) use ($CsseH, $SsseH, $HsseH, $headersFrame): Response {
            $h11 = $headersFrame(11, 'POST', '/sh11', [], false);
            $HsseH->decode($CsseH, $h11, strlen($h11));
            $Stream9 = $HsseH->Streams[9] ?? null;
            if ($Stream9 !== null) {
               Ownership::attach($Stream9, new class($CsseH, $SsseH) implements Disconnecting {
                  private Connection $Conn;
                  private mixed $Sock;

                  public function __construct (Connection $Conn, mixed $Sock)
                  {
                     $this->Conn = $Conn;
                     $this->Sock = $Sock;
                  }

                  public function disconnect (string $reason = ''): void
                  {
                     $ResSib = new Response(code: 200, body: 'sib');
                     $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
                     $ResSib->Header->set('Content-Type', 'text/plain');
                     $ReqSib = new Request;
                     $ReqSib->method = 'POST';
                     $ReqSib->stream = 11;
                     $len = null;
                     $wire = Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
                     if ($wire !== '') {
                        $this->Conn->writing($this->Sock, strlen($wire), $wire);
                     }
                  }
               });
            }

            return $S->SSE->open();
         };
         fwrite($PsseH, $headersFrame(9, 'HEAD', '/sse-head', [], false) . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 9, ''));
         $readAll($CsseH, $SsseH);
         $pumpReactor($Select, 3);
         $shStreams = [];
         $shOrderOk = true;
         foreach ($parseFrames($drain($PsseH)) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               if ($shStreams === [] && str_starts_with($fr['payload'], "\x20\x3f\xe1\x07") === false) {
                  $shOrderOk = false;
               }
               if ($strictDecode($fr['payload'], $KsseH) === null) {
                  $shOrderOk = false;
               }
               $shStreams[] = $fr['stream'];
            }
         }
         $sseHeadOrderOk = $shOrderOk && $shStreams === [9, 11]
            && $strictDecode($emit($CsseH, $HsseH, 15, ['Content-Type' => 'text/plain'])[0]['payload'] ?? '', $KsseH) !== null;

         // Writer::close() with pending SETTINGS(0, 1024) + sync owner emitting sibling
         [$Cwcl, $Swcl, $Pwcl, $Hwcl, $Kwcl] = $liveH2('10.90.4.110');
         $Hwcl->outbox = '';
         $drain($Pwcl);
         SAPI::$Handler = static fn (Request $Q, Response $S): Response => $S->defer(
            static function (Response $S) use ($Cwcl, $Swcl, $Pwcl, $Hwcl, $Kwcl, $headersFrame, $feed, $settingsFrame, $drain, $parseFrames, $strictDecode): void {
               $S->Stream->open('text/plain');
               $S->Stream->write('abc');
               foreach ($parseFrames($drain($Pwcl)) as $fr) {
                  if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                     $strictDecode($fr['payload'], $Kwcl);
                  }
               }
               $h11 = $headersFrame(11, 'POST', '/wc11', [], false);
               $Hwcl->decode($Cwcl, $h11, strlen($h11));
               $feed($Cwcl, $Hwcl, $Pwcl, $settingsFrame(0, 1024));
               Ownership::attach($Hwcl->Streams[9], new class($Cwcl, $Swcl) implements Disconnecting {
                  private Connection $Conn;
                  private mixed $Sock;

                  public function __construct (Connection $Conn, mixed $Sock)
                  {
                     $this->Conn = $Conn;
                     $this->Sock = $Sock;
                  }

                  public function disconnect (string $reason = ''): void
                  {
                     $ResSib = new Response(code: 200, body: 'sib');
                     $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
                     $ResSib->Header->set('Content-Type', 'text/plain');
                     $ReqSib = new Request;
                     $ReqSib->method = 'POST';
                     $ReqSib->stream = 11;
                     $len = null;
                     $wire = Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $this->Conn, $len);
                     if ($wire !== '') {
                        $this->Conn->writing($this->Sock, strlen($wire), $wire);
                     }
                  }
               });
               $S->Stream->close(['grpc-status' => '0']);
            }
         );
         fwrite($Pwcl, $headersFrame(9, 'GET', '/writer-close-owner'));
         $readAll($Cwcl, $Swcl);
         $pumpReactor($Select, 3);
         $wclStreams = [];
         $wclOrderOk = true;
         foreach ($parseFrames($drain($Pwcl)) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               if ($wclStreams === [] && str_starts_with($fr['payload'], "\x20\x3f\xe1\x07") === false) {
                  $wclOrderOk = false;
               }
               if ($strictDecode($fr['payload'], $Kwcl) === null) {
                  $wclOrderOk = false;
               }
               $wclStreams[] = $fr['stream'];
            }
         }
         $writerCloseOrderOk = $wclOrderOk && $wclStreams === [9, 11]
            && $strictDecode($emit($Cwcl, $Hwcl, 15, ['Content-Type' => 'text/plain'])[0]['payload'] ?? '', $Kwcl) !== null;

         // SSE::close() public Close: hook with pending deny() DTSU in $H2->outbox stays in exact wire order
         [$Cscl, $Sscl, $Pscl, $Hscl, $Kscl] = $liveH2('10.90.4.111');
         $Hscl->outbox = '';
         $drain($Pscl);
         $SseRef = null;
         SAPI::$Handler = static function (Request $Q, Response $S) use (&$SseRef, $Cscl, $Sscl): Response {
            $SseRef = $S->SSE->open(Close: static function () use ($Cscl, $Sscl): void {
               $ResSib = new Response(code: 200, body: 'sib');
               $ResSib->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
               $ResSib->Header->set('Content-Type', 'text/plain');
               $ReqSib = new Request;
               $ReqSib->method = 'POST';
               $ReqSib->stream = 11;
               $len = null;
               $wire = Encoder_HTTP2::frame($ResSib, 200, $ReqSib, [], $Cscl, $len);
               if ($wire !== '') {
                  $Cscl->writing($Sscl, strlen($wire), $wire);
               }
            });

            return $S;
         };
         fwrite($Pscl, $headersFrame(9, 'GET', '/sse-close'));
         $readAll($Cscl, $Sscl);
         $pumpReactor($Select, 2);
         foreach ($parseFrames($drain($Pscl)) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               $strictDecode($fr['payload'], $Kscl);
            }
         }
         $Hscl->decode($Cscl, $headersFrame(11, 'POST', '/sc11', [], false), strlen($headersFrame(11, 'POST', '/sc11', [], false)));
         $Hscl->decode($Cscl, $headersFrame(13, 'GET', '/sc13'), strlen($headersFrame(13, 'GET', '/sc13')));
         $feed($Cscl, $Hscl, $Pscl, $settingsFrame(0, 2048));
         $Hscl->deny(13, 400); // flushes \x20\x3f\xe1\x0f into $Hscl->outbox
         $SseRef?->close();
         $sclStreams = [];
         $sclOrderOk = true;
         foreach ($parseFrames($drain($Pscl)) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               if ($sclStreams === [] && str_starts_with($fr['payload'], "\x20\x3f\xe1\x0f") === false) {
                  $sclOrderOk = false;
               }
               if ($strictDecode($fr['payload'], $Kscl) === null) {
                  $sclOrderOk = false;
               }
               $sclStreams[] = $fr['stream'];
            }
         }
         $sseCloseOrderOk = $sclOrderOk && $sclStreams === [13, 11]
            && $strictDecode($emit($Cscl, $Hscl, 15, ['Content-Type' => 'text/plain'])[0]['payload'] ?? '', $Kscl) !== null;

         // Custom Header::build() emitting a sibling response (or fail()) MUST see pre-build $H2->outbox
         // so staged dynamic-table insertions (e.g. from $Finish) never invert on the wire (frame() AND trail())
         $runBuildSiblingOrder = static function (string $IP, array $trailers, string $contentType) use ($liveH2, $headersFrame, $parseFrames, $strictDecode, $toMap): bool {
            [$Cb, , , $Hb, $Kb] = $liveH2($IP);
            $Hb->decode($Cb, $headersFrame(9, 'POST', '/b9', [], false), strlen($headersFrame(9, 'POST', '/b9', [], false)));
            $Hb->decode($Cb, $headersFrame(11, 'POST', '/b11', [], false), strlen($headersFrame(11, 'POST', '/b11', [], false)));
            $Hb->decode($Cb, $headersFrame(13, 'POST', '/b13', [], false), strlen($headersFrame(13, 'POST', '/b13', [], false)));
            $wire = '';
            Ownership::attach($Hb->Streams[9], new class($Cb, $wire, $trailers, $contentType) implements Disconnecting {
               private Connection $Conn;
               private string $wire;
               /** @var array<string, string> */
               private array $trailers;
               private string $contentType;

               /** @param array<string, string> $trailers */
               public function __construct (Connection $Conn, string &$wire, array $trailers, string $contentType)
               {
                  $this->Conn = $Conn;
                  $this->wire = &$wire;
                  $this->trailers = $trailers;
                  $this->contentType = $contentType;
               }

               public function disconnect (string $reason = ''): void
               {
                  $Res11 = new Response(code: 200, body: 'b11');
                  $Res11->trailers = $this->trailers;
                  $Conn = $this->Conn;
                  $wire = &$this->wire;
                  $trailers = $this->trailers;
                  $ct = $this->contentType;
                  $EmitSibHdr = new class($Conn, $wire, $trailers, $ct) extends ResponseHeader {
                     private Connection $Conn;
                     private string $wire;
                     /** @var array<string, string> */
                     private array $trailers;
                     private string $ct;

                     /** @param array<string, string> $trailers */
                     public function __construct (Connection $Conn, string &$wire, array $trailers, string $ct)
                     {
                        parent::__construct();
                        $this->Conn = $Conn;
                        $this->wire = &$wire;
                        $this->trailers = $trailers;
                        $this->ct = $ct;
                     }

                     public function build (): true
                     {
                        $Res13 = new Response(code: 200, body: 'b13');
                        $Res13->trailers = $this->trailers;
                        $Res13->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
                        $Res13->Header->set('Content-Type', $this->ct);
                        $Req13 = new Request;
                        $Req13->method = 'POST';
                        $Req13->stream = 13;
                        $len = null;
                        $this->wire .= Encoder_HTTP2::frame($Res13, 200, $Req13, [], $this->Conn, $len);

                        return parent::build();
                     }
                  };
                  (new ReflectionProperty(Response::class, 'Header'))->setValue($Res11, $EmitSibHdr);
                  $EmitSibHdr->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
                  $EmitSibHdr->set('Content-Type', $ct);
                  $Req11 = new Request;
                  $Req11->method = 'POST';
                  $Req11->stream = 11;
                  $len = null;
                  $this->wire .= Encoder_HTTP2::frame($Res11, 200, $Req11, [], $this->Conn, $len);
               }
            });
            $Res9 = new Response(code: 200, body: 'b9');
            $Res9->trailers = $trailers;
            $Res9->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
            $Res9->Header->set('Content-Type', $contentType);
            $Req9 = new Request;
            $Req9->method = 'POST';
            $Req9->stream = 9;
            $len9 = null;
            $ret9 = Encoder_HTTP2::frame($Res9, 200, $Req9, [], $Cb, $len9);
            $streams = [];
            foreach ($parseFrames($wire . $ret9) as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $dec = $strictDecode($fr['payload'], $Kb);
                  if ($dec === null) {
                     return false;
                  }
                  if ($streams === [] && ($toMap($dec)['content-type'] ?? '') !== $contentType) {
                     return false;
                  }
                  $streams[] = $fr['stream'];
               }
            }
            $expected = $trailers === [] ? [9, 13, 11] : [9, 9, 13, 13, 11, 11];

            return $streams === $expected;
         };
         $buildSibFrameOrderOk = $runBuildSiblingOrder('10.90.4.112', [], 'text/vcard');
         $buildSibTrailOrderOk = $runBuildSiblingOrder('10.90.4.113', ['grpc-status' => '0'], 'application/grpc+proto');

         // Custom Header::build() calling fail() preserves pre-build $H2->outbox frames ahead of GOAWAY
         [$Cbf, , $Pbf, $Hbf] = $liveH2('10.90.4.114');
         $Hbf->decode($Cbf, $headersFrame(9, 'POST', '/bf9', [], false), strlen($headersFrame(9, 'POST', '/bf9', [], false)));
         $Hbf->outbox = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, 'PREBUILD');
         $ResBf = new Response(code: 200, body: 'bf');
         $FailHdr = new class($Hbf, $Cbf, $callFail) extends ResponseHeader {
            private Decoder_HTTP2 $H2;
            private Connection $Conn;
            private Closure $Fail;

            public function __construct (Decoder_HTTP2 $H2, Connection $Conn, Closure $Fail)
            {
               parent::__construct();
               $this->H2 = $H2;
               $this->Conn = $Conn;
               $this->Fail = $Fail;
            }

            public function build (): true
            {
               ($this->Fail)($this->H2, $this->Conn);

               return parent::build();
            }
         };
         (new ReflectionProperty(Response::class, 'Header'))->setValue($ResBf, $FailHdr);
         $FailHdr->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
         $FailHdr->set('Content-Type', 'text/plain');
         $ReqBf = new Request;
         $ReqBf->method = 'POST';
         $ReqBf->stream = 9;
         $bfLen = null;
         $bfRet = Encoder_HTTP2::frame($ResBf, 200, $ReqBf, [], $Cbf, $bfLen);
         $bfTypes = [];
         foreach ($parseFrames($drain($Pbf) . $bfRet) as $fr) {
            if ($fr['type'] === HTTP2::FRAME_PING && $fr['payload'] === 'PREBUILD') {
               $bfTypes[] = 'PING';
            }
            else if ($fr['type'] === HTTP2::FRAME_GOAWAY) {
               $bfTypes[] = 'GOAWAY';
            }
         }
         $buildFailPreservesOutbox = $bfTypes === ['PING', 'GOAWAY'];

         $sec4 = [
            'req1AllNI' => $req1AllNI,
            'liveAllNI' => $liveAllNI,
            'trailSecretExcluded' => $trailSecretExcluded,
            'secretTrailerExcluded' => $secretTrailerExcluded,
            'secretLeaked' => $secretLeaked === false,
            'dumpMasked' => $dumpMasked,
            'hugeMemoBounded' => $hugeMemoBounded,
            'primary700Hit' => $primary700Hit,
            'mediumMemoBounded' => $mediumMemoBounded,
            'ownerOrderOk' => $ownerOrderOk,
            'refOrderOk' => $refOrderOk,
            'drainOrderOk' => $drainOrderOk,
            'writerOrderOk' => $writerOrderOk,
            'trailRefOrderOk' => $trailRefOrderOk,
            'trailToRefOrderOk' => $trailToRefOrderOk,
            'trailDrainOrderOk' => $trailDrainOrderOk,
            'buildOutboxPreserved' => $buildOutboxPreserved,
            'sseHeadOrderOk' => $sseHeadOrderOk,
            'writerCloseOrderOk' => $writerCloseOrderOk,
            'sseCloseOrderOk' => $sseCloseOrderOk,
            'buildSibFrameOrderOk' => $buildSibFrameOrderOk,
            'buildSibTrailOrderOk' => $buildSibTrailOrderOk,
            'buildFailPreservesOutbox' => $buildFailPreservesOutbox,
         ];

         yield new Assertion(
            description: 'Never-Indexed, zero cache/memo retention, Redactable masking, memo heap caps, and synchronous owner HPACK ordering all hold'
         )
            ->expect($sec4)
            ->to->be(array_fill_keys(array_keys($sec4), true))
            ->assert();

         // ====================================================================
         // (5) Oversized SETTINGS clamp (2048), mixed-route $memoExtra, gRPC 5B steady state,
         //     non-happy fast-lane guards + pending outbox, HEAD & varying lengths, 16/76 slots
         // ====================================================================
         [$Co, , $Po, $Ho, $Ko] = $liveH2('10.90.5.1');
         $feed($Co, $Ho, $Po, $settingsFrame(1 << 20));
         $bo = $emit($Co, $Ho, 9, ['Content-Type' => 'text/css'])[0]['payload'];
         $oversizedClamped = $Ho->Outbound?->maximum === Table::MAX_SIZE
            && ($toMap($strictDecode($bo, $Ko))['content-type'] ?? '') === 'text/css';

         // Mixed shapes on one live connection populate & hit $memoExtra with exact decode parity
         [$Cm, , , $Hm, $Km] = $liveH2('10.90.5.2');
         $mixOk = true;
         $mixShapes = [
            ['Content-Type' => 'text/plain'],
            ['Content-Type' => 'application/json'],
            ['Content-Type' => 'text/css'],
            ['Content-Type' => 'application/grpc'],
         ];
         $mSid = 9;
         for ($round = 0; $round < 4; $round++) {
            foreach ($mixShapes as $shape) {
               $isGrpc = $shape['Content-Type'] === 'application/grpc';
               $frames = $emit($Cm, $Hm, $mSid, $shape, 'body1', $isGrpc ? ['grpc-status' => '0'] : []);
               $mSid += 2;
               $hm = $toMap($strictDecode($frames[0]['payload'], $Km));
               if (($hm['content-type'] ?? '') !== $shape['Content-Type']) {
                  $mixOk = false;
               }
               if ($isGrpc && $strictDecode($frames[2]['payload'], $Km) !== [['grpc-status', '0']]) {
                  $mixOk = false;
               }
            }
         }
         $mixExtraUsed = $Hm->Outbound instanceof Table && count($ExtraProp->getValue($Hm->Outbound)) >= 2;

         // Unary gRPC steady-state helper: promotes on #4 (sid=7), arms on #5 (sid=9), hits 4B+1B lane on #6 (sid=11)
         $armedGrpc = static function (string $IP) use ($newH2, $emit, $strictDecode, $toMap): array {
            for ($attempt = 0; $attempt < 2; $attempt++) {
               $secBefore = time();
               [$Conn, $ServerSock, $PeerSock, $H2] = $newH2($IP);
               $Codec = new HPACK(4096);
               $lastFrames = [];
               $allOk = true;
               foreach ([1, 3, 5, 7, 9, 11] as $sid) {
                  $lastFrames = $emit($Conn, $H2, $sid, ['Content-Type' => 'application/grpc'], 'grpc!', ['grpc-status' => '0']);
                  $hMap = $toMap($strictDecode($lastFrames[0]['payload'], $Codec));
                  $tPairs = $strictDecode($lastFrames[2]['payload'], $Codec);
                  if (($hMap['content-type'] ?? '') !== 'application/grpc' || isSet($hMap['content-length']) || $tPairs !== [['grpc-status', '0']]) {
                     $allOk = false;
                  }
               }
               if ($H2->Outbound instanceof Table && $H2->Outbound->grpcStamp !== "\0") {
                  return [$Conn, $ServerSock, $PeerSock, $H2, $Codec, $lastFrames, $allOk];
               }
               if (time() !== $secBefore) {
                  continue;
               }
               return [$Conn, $ServerSock, $PeerSock, $H2, $Codec, $lastFrames, $allOk];
            }
            throw new RuntimeException('Failed to arm unary gRPC fast lane.');
         };

         [$Cg0, , , $Hg0, $Kg0, $lastGrpcFrames, $grpcOk] = $armedGrpc('10.90.5.30');
         $grpcFiveBytes = strlen($lastGrpcFrames[0]['payload']) === 4
            && strlen($lastGrpcFrames[2]['payload']) === 1
            && $Hg0->Outbound?->grpcStamp !== "\0";

         // Isolated armed fast-lane guards (each starts with grpcStamp !== "\0" on a fresh connection)
         // 1) Trailer grpc-status: 5
         [$Cg1, , , $Hg1, $Kg1] = $armedGrpc('10.90.5.31');
         $armed1 = $Hg1->Outbound?->grpcStamp !== "\0";
         $gErr5 = $emit($Cg1, $Hg1, 13, ['Content-Type' => 'application/grpc'], 'grpc!', ['grpc-status' => '5']);
         $fastGuardErr5 = $armed1
            && ($toMap($strictDecode($gErr5[0]['payload'], $Kg1))[':status'] ?? '') === '200'
            && $strictDecode($gErr5[2]['payload'], $Kg1) === [['grpc-status', '5']];

         // 2) Status 503 with grpc-status: 0
         [$Cg2, , , $Hg2, $Kg2] = $armedGrpc('10.90.5.32');
         $armed2 = $Hg2->Outbound?->grpcStamp !== "\0";
         $g503 = $emit($Cg2, $Hg2, 13, ['Content-Type' => 'application/grpc'], 'grpc!', ['grpc-status' => '0'], 503);
         $fastGuardStatus503 = $armed2
            && ($toMap($strictDecode($g503[0]['payload'], $Kg2))[':status'] ?? '') === '503'
            && $strictDecode($g503[2]['payload'], $Kg2) === [['grpc-status', '0']];

         // 3) 20,000-byte body (> 16,384 peer limit -> >= 2 DATA frames, each <= 16,384 B)
         [$Cg3, , , $Hg3, $Kg3] = $armedGrpc('10.90.5.33');
         $armed3 = $Hg3->Outbound?->grpcStamp !== "\0";
         $gBig = $emit($Cg3, $Hg3, 13, ['Content-Type' => 'application/grpc'], str_repeat('G', 20_000), ['grpc-status' => '0']);
         $dataCount = 0;
         $dataTotal = 0;
         $dataMax = 0;
         $bigHeadOk = false;
         $bigTrailOk = false;
         foreach ($gBig as $fr) {
            if ($fr['type'] === HTTP2::FRAME_HEADERS) {
               if (($fr['flags'] & HTTP2::FLAG_END_STREAM) === 0) {
                  $bigHeadOk = ($toMap($strictDecode($fr['payload'], $Kg3))['content-type'] ?? '') === 'application/grpc';
               }
               else {
                  $bigTrailOk = $strictDecode($fr['payload'], $Kg3) === [['grpc-status', '0']];
               }
            }
            else if ($fr['type'] === HTTP2::FRAME_DATA) {
               $dataCount++;
               $l = strlen($fr['payload']);
               $dataTotal += $l;
               if ($l > $dataMax) {
                  $dataMax = $l;
               }
            }
         }
         $fastGuardBigBody = $armed3 && $bigHeadOk && $bigTrailOk && $dataCount >= 2 && $dataTotal === 20_000 && $dataMax <= 16_384;

         // 4) Different headers with same stamp state
         [$Cg4, , , $Hg4, $Kg4] = $armedGrpc('10.90.5.34');
         $armed4 = $Hg4->Outbound?->grpcStamp !== "\0";
         $gDiff = $emit($Cg4, $Hg4, 13, ['Content-Type' => 'application/grpc', 'X-Extra' => 'diff'], 'grpc!', ['grpc-status' => '0']);
         $fastGuardDiffHdr = $armed4
            && ($toMap($strictDecode($gDiff[0]['payload'], $Kg4))['x-extra'] ?? '') === 'diff'
            && $strictDecode($gDiff[2]['payload'], $Kg4) === [['grpc-status', '0']];

         // 5) Pending PING ACK in $H->outbox on armed gRPC fast lane
         $pingAck = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '12345678');
         [$Cg5, , , $Hg5, $Kg5] = $armedGrpc('10.90.5.35');
         $armed5 = $Hg5->Outbound?->grpcStamp !== "\0";
         $gOutbox = $emit($Cg5, $Hg5, 13, ['Content-Type' => 'application/grpc'], 'grpc!', ['grpc-status' => '0'], 200, 'GET', false, true, null, $pingAck);
         $fastGuardOutboxGrpc = $armed5
            && ($gOutbox[0]['type'] ?? -1) === HTTP2::FRAME_PING
            && ($toMap($strictDecode($gOutbox[1]['payload'], $Kg5))['content-type'] ?? '') === 'application/grpc'
            && $strictDecode($gOutbox[3]['payload'], $Kg5) === [['grpc-status', '0']];

         // 6) Two consecutive armed OK responses with different body lengths (cached DATA prefix guard)
         [$Cg6, , , $Hg6, $Kg6] = $armedGrpc('10.90.5.36');
         $armed6 = $Hg6->Outbound?->grpcStamp !== "\0";
         $gLen1 = $emit($Cg6, $Hg6, 13, ['Content-Type' => 'application/grpc'], 'abc', ['grpc-status' => '0']);
         $gLen2 = $emit($Cg6, $Hg6, 15, ['Content-Type' => 'application/grpc'], 'abcdefghij', ['grpc-status' => '0']);
         $fastGuardVaryGrpcLen = $armed6
            && ($gLen1[1]['payload'] ?? '') === 'abc'
            && ($gLen2[1]['payload'] ?? '') === 'abcdefghij'
            && $strictDecode($gLen1[0]['payload'], $Kg6) !== null
            && $strictDecode($gLen1[2]['payload'], $Kg6) === [['grpc-status', '0']]
            && $strictDecode($gLen2[0]['payload'], $Kg6) !== null
            && $strictDecode($gLen2[2]['payload'], $Kg6) === [['grpc-status', '0']];

         // HEAD END_STREAM + varying Content-Length + pending outbox on DATA & HEAD lanes
         [$Cv, , , $Hv, $Kv] = $liveH2('10.90.5.4');
         // Arm memo with body 'hi' on sid=9, then test DATA lane outbox on sid=11
         $strictDecode($emit($Cv, $Hv, 9, $ct, 'hi')[0]['payload'], $Kv);
         $fOutData = $emit($Cv, $Hv, 11, $ct, 'hi', [], 200, 'GET', false, true, null, $pingAck);
         $fastGuardOutboxData = ($fOutData[0]['type'] ?? -1) === HTTP2::FRAME_PING
            && ($toMap($strictDecode($fOutData[1]['payload'], $Kv))['content-length'] ?? '') === '2';
         // Test HEAD lane outbox & END_STREAM
         $headFrames = $emit($Cv, $Hv, 13, $ct, 'hi', [], 200, 'HEAD', false, true, null, $pingAck);
         $headOk = count($headFrames) === 2
            && ($headFrames[0]['type'] ?? -1) === HTTP2::FRAME_PING
            && ($headFrames[1]['flags'] & HTTP2::FLAG_END_STREAM) === HTTP2::FLAG_END_STREAM
            && ($toMap($strictDecode($headFrames[1]['payload'], $Kv))['content-length'] ?? '') === '2';
         $varyLenOk = true;
         foreach ([15 => 5, 17 => 300, 19 => 5] as $sid => $n) {
            $vf = $emit($Cv, $Hv, $sid, $ct, str_repeat('z', $n));
            if (($toMap($strictDecode($vf[0]['payload'], $Kv))['content-length'] ?? '') !== (string) $n || strlen($vf[1]['payload'] ?? '') !== $n) {
               $varyLenOk = false;
            }
         }

         // Zend MM backed-slot invariants: Table = 16 (+1 Redactable guard = 320 B bin), Decoder_HTTP2 = 76 (1,280 B bin)
         $countBacked = static function (string $class): int {
            $count = 0;
            $Class = new ReflectionClass($class);
            do {
               foreach ($Class->getProperties() as $Prop) {
                  if ($Prop->isStatic() === false && $Prop->class === $Class->name && $Prop->isVirtual() === false) {
                     $count++;
                  }
               }
               $Class = $Class->getParentClass();
            } while ($Class !== false);

            return $count;
         };
         $tableSlots = $countBacked(Table::class);
         $decoderSlots = $countBacked(Decoder_HTTP2::class);

         $sec5 = [
            'oversizedClamped' => $oversizedClamped,
            'mixOk' => $mixOk,
            'mixExtraUsed' => $mixExtraUsed,
            'grpcOk' => $grpcOk,
            'grpcFiveBytes' => $grpcFiveBytes,
            'fastGuardErr5' => $fastGuardErr5,
            'fastGuardStatus503' => $fastGuardStatus503,
            'fastGuardBigBody' => $fastGuardBigBody,
            'fastGuardDiffHdr' => $fastGuardDiffHdr,
            'fastGuardOutboxGrpc' => $fastGuardOutboxGrpc,
            'fastGuardVaryGrpcLen' => $fastGuardVaryGrpcLen,
            'fastGuardOutboxData' => $fastGuardOutboxData,
            'headOk' => $headOk,
            'varyLenOk' => $varyLenOk,
            'tableSlots16' => $tableSlots === 16,
            'decoderSlots76' => $decoderSlots === 76,
         ];

         yield new Assertion(
            description: 'Live oversized SETTINGS clamp, mixed shapes, gRPC 4B+1B + non-happy fast-lane guards/outbox, HEAD/varying lengths, and 16/76 slot bins hold'
         )
            ->expect($sec5)
            ->to->be(array_fill_keys(array_keys($sec5), true))
            ->assert();

         // ====================================================================
         // (6) Packed $refusals isolation across resolve/absorb/overflow/CONTINUATION,
         //     refusal caps, 64/65 CONTINUATION cap, and $Outbound === null on teardown
         // ====================================================================
         // resolve() post-retire refusal preserves pending SETTINGS(0)
         [$Ci1, , $Pi1, $Hi1] = $newH2('10.90.6.1');
         $feed($Ci1, $Hi1, $Pi1, $settingsFrame(0));
         $Hi1->retire();
         $Hi1->outbox = '';
         $lateH = $headersFrame(9, 'GET', '/late');
         $Hi1->decode($Ci1, $lateH, strlen($lateH));
         $retireResolveOk = $Ci1->rejected === false && $Hi1->prepend() === "\x20";

         // absorb() post-retire inline POST+DATA preserves pending SETTINGS(0)
         [$Ci2, , $Pi2, $Hi2] = $newH2('10.90.6.2');
         $feed($Ci2, $Hi2, $Pi2, $settingsFrame(0));
         $Hi2->retire();
         $Hi2->outbox = '';
         $latePost = $headersFrame(9, 'POST', '/late', [], false)
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 9, 'abc');
         $Hi2->decode($Ci2, $latePost, strlen($latePost));
         $retireAbsorbOk = $Ci2->rejected === false && $Hi2->prepend() === "\x20";

         // overflow() post-retire > 16 KiB header list preserves pending SETTINGS(0)
         [$Ci3, , $Pi3, $Hi3] = $newH2('10.90.6.3');
         $feed($Ci3, $Hi3, $Pi3, $settingsFrame(0));
         $Hi3->retire();
         $Hi3->outbox = '';
         $bigFields = [[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'localhost']];
         for ($k = 0; $k < 25; $k++) {
            $bigFields[] = ["x-big-{$k}", str_repeat('v', 700)];
         }
         $bigBlock = HPACK::encode($bigFields);
         $bigWire = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 9, substr($bigBlock, 0, 16_000))
            . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 9, substr($bigBlock, 16_000));
         $Hi3->decode($Ci3, $bigWire, strlen($bigWire));
         $retireOverflowOk = $Ci3->rejected === false && $Hi3->prepend() === "\x20";

         // Post-retire refusal cap rejects when exceeded (> $streams) across resolve(), absorb(), AND overflow()
         Decoder_HTTP2::$streams = 2;
         [$Ci4, , , $Hi4] = $newH2('10.90.6.4');
         $Hi4->retire();
         $Hi4->outbox = '';
         foreach ([1, 3, 5] as $lateSid) {
            $lh = $headersFrame($lateSid, 'GET', '/late');
            $Hi4->decode($Ci4, $lh, strlen($lh));
         }
         $refusalCapResolve = $Ci4->rejected || $Ci4->lingering > 0;

         [$Ci4a, , , $Hi4a] = $newH2('10.90.6.41');
         $Hi4a->retire();
         $Hi4a->outbox = '';
         foreach ([1, 3, 5] as $lateSid) {
            $lp = $headersFrame($lateSid, 'POST', '/late', [], false)
               . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $lateSid, 'abc');
            $Hi4a->decode($Ci4a, $lp, strlen($lp));
         }
         $refusalCapAbsorb = $Ci4a->rejected || $Ci4a->lingering > 0;

         [$Ci4o, , , $Hi4o] = $newH2('10.90.6.42');
         $Hi4o->retire();
         $Hi4o->outbox = '';
         foreach ([1, 3, 5] as $lateSid) {
            $bw = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, $lateSid, substr($bigBlock, 0, 16_000))
               . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, $lateSid, substr($bigBlock, 16_000));
            $Hi4o->decode($Ci4o, $bw, strlen($bw));
         }
         $refusalCapOverflow = $Ci4o->rejected || $Ci4o->lingering > 0;
         Decoder_HTTP2::$streams = $oldStreamsCap;

         $reqBlock = HPACK::encode([[':method', 'GET'], [':scheme', 'http'], [':path', '/'], [':authority', 'localhost']]);
         // Two consecutive 40-frame CONTINUATION blocks survive AND preserve pending SETTINGS(0)
         [$Cp, , $Pp, $Hp] = $newH2('10.90.6.5');
         $feed($Cp, $Hp, $Pp, $settingsFrame(0));
         foreach ([1, 3] as $sid) {
            $w = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, $sid, $reqBlock)
               . str_repeat(Frame::pack(HTTP2::FRAME_CONTINUATION, 0, $sid, ''), 39)
               . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, $sid, '');
            $Hp->decode($Cp, $w, strlen($w));
         }
         $contResetAndPendingOk = $Cp->rejected === false && $Cp->lingering === 0 && $Hp->prepend() === "\x20";

         $contCap = static function (int $n) use ($newH2, $reqBlock): bool {
            [$Cc, , , $Hc] = $newH2('10.90.6.' . (10 + $n));
            $w = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 1, $reqBlock)
               . str_repeat(Frame::pack(HTTP2::FRAME_CONTINUATION, 0, 1, ''), $n - 1)
               . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 1, '');
            $Hc->decode($Cc, $w, strlen($w));

            return $Cc->rejected || $Cc->lingering > 0;
         };
         $cap64Ok = $contCap(64) === false;
         $cap65Reject = $contCap(65) === true;

         // disconnect() and fail() both release $Outbound
         [$Cd1, , , $Hd1] = $liveH2('10.90.6.90');
         $hadBeforeDisconnect = $Hd1->Outbound instanceof Table;
         $Hd1->disconnect();
         $clearedOnDisconnect = $Hd1->Outbound === null;

         [$Cd2, , , $Hd2] = $liveH2('10.90.6.91');
         $hadBeforeFail = $Hd2->Outbound instanceof Table;
         $callFail($Hd2, $Cd2);
         $clearedOnFail = $Hd2->Outbound === null;

         $sec6 = [
            'retireResolveOk' => $retireResolveOk,
            'retireAbsorbOk' => $retireAbsorbOk,
            'retireOverflowOk' => $retireOverflowOk,
            'refusalCapResolve' => $refusalCapResolve,
            'refusalCapAbsorb' => $refusalCapAbsorb,
            'refusalCapOverflow' => $refusalCapOverflow,
            'contResetAndPendingOk' => $contResetAndPendingOk,
            'cap64Ok' => $cap64Ok,
            'cap65Reject' => $cap65Reject,
            'disconnectClears' => $hadBeforeDisconnect && $clearedOnDisconnect,
            'failClears' => $hadBeforeFail && $clearedOnFail,
         ];

         yield new Assertion(
            description: 'Packed $refusals keeps post-retire refusals (resolve/absorb/overflow/cap) and CONTINUATION counters isolated from table flags, and teardown clears $Outbound'
         )
            ->expect($sec6)
            ->to->be(array_fill_keys(array_keys($sec6), true))
            ->assert();
      }
      finally {
         foreach ($Live as $Conn) {
            $Conn->close();
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         TCP_Server_CLI::$Application = $oldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldWorkerMax;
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
         Decoder_HTTP2::$maxRequestWallTime = $oldMaxReqWall;
         Decoder_HTTP2::$streams = $oldStreamsCap;
         $CompiledProp->setValue(null, $oldCompiledMap);
         $CompiledSecProp->setValue(null, $oldCompiledSec);
         foreach ($EncoderCacheProps as $propName => $P) {
            $P->setValue(null, $oldEncoderCaches[$propName]);
         }
      }
   })
);
