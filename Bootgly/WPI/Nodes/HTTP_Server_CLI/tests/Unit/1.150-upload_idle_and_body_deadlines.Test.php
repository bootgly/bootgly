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
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Streaming;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Waiting;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * TCP-91 & H-HSC-19 — Inbound upload idle renewal and sweep-polled body deadlines:
 * - Leg 1 (TCP-91 HTTP/1.1 & raw TCP): `>= 4 KiB` inbound reads renew `$used`
 *   and slide `$due` to `$now + $cadence` (1×) via `inspect()` and renew via
 *   direct `expire($timeout)` on active `Decoder_Waiting`, `Decoder_Downloading`,
 *   `Decoder_Chunked`, and raw TCP; `< 4 KiB` drips still expire; incomplete
 *   HTTP/1.1 heads (`carryDeadline !== 0`), `Decoder_Streaming`, and idle HTTP/2
 *   (`reclaimIdle === true`) never renew; active body decoders carry no
 *   `Ownership`; `Connection` backed property count stays `<= 90` (`<= 93` full
 *   hierarchy for the 1,536 B Zend MM bin).
 * - Leg 2 (TCP-91 HTTP/2): `< 32 KiB` real `DATA` (`>= 4 KiB`, zero
 *   `WINDOW_UPDATE`) refreshes `$Connection->used`, `inspect()` slides `$due`
 *   to `$used + $cadence` (exact 1×), socket survives past initial timeout, and
 *   closes at exact 1× once silent afterward.
 * - Leg 3 (H-HSC-19): under `connectionIdleTimeout === 0`, sweep-polled
 *   `expire(?Packages)` enforces `Decoder_Waiting` (60 s), `Decoder_Downloading`
 *   (60 s), and `Decoder_Chunked` (30 s body / 5 s trailer), emits `408 Request
 *   Timeout`, clears `Decoder` & `ReclaimableDecoder`, releases `Bodies` /
 *   `Downloads` / temp files, lingers cleanly without double-writing, and falls
 *   back to raw `$this->close()` for legacy 0-arg `expire()` decoders.
 */
return new Test(
   description: 'TCP-91 & H-HSC-19: 4 KiB upload idle renewal across HTTP/1.1, raw TCP, and HTTP/2 DATA plus sweep-polled 408 body deadlines',
   test: new Assertions(Case: function (): Generator {
      // ! Save static and global state mutated during the test
      $WPI = WPI;
      $OldWPIServer = isSet($WPI->Server) ? $WPI->Server : null;
      $OldWPIRequest = isSet($WPI->Request) ? $WPI->Request : null;
      $OldWPIResponse = isSet($WPI->Response) ? $WPI->Response : null;
      $OldWPIRouter = isSet($WPI->Router) ? $WPI->Router : null;
      $savedDisplay = Display::$segments;
      $OldSinks = Logger::$Sinks;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $savedDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMax = TCP_Server_CLI::$maxConnections;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldPerIP = TCP_Server_CLI::$maxConnectionsPerIP;
      $oldPendingHS = TCP_Server_CLI::$maxPendingHandshakes;
      $oldWriteWall = TCP_Server_CLI::$maxWriteWallTime;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $oldMaxReqs = TCP_Server_CLI::$maxRequests;
      $oldJitter = TCP_Server_CLI::$jitter;
      $oldMaxMem = TCP_Server_CLI::$maxMemory;
      $oldCollectors = TCP_Server_CLI::$collectors;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldProtocols = TCP_Server_CLI::$Protocols;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $savedConnStatics = [];
      $connProps = [
         'Connections', 'blacklist', 'ipConnections', 'pendingHandshakes',
         'stats', 'errors', 'reads', 'writes', 'read', 'written',
         'accepted', 'closed', 'refused', 'received', 'sent',
         'Supervised', 'Sweeper', 'sweep',
         'pressured', 'saturated', 'saturatedRecently',
         'memoryPressured', 'overloaded', 'overloadSeconds', 'lastOverloadNS',
         'drainingPressured', 'drainingEvictions', 'lastDrainProbeNS',
         'overflowTimer', 'overflowToken', 'OverflowLoop',
         'saturatedListeners', 'saturatedListenersRecently', 'listeners',
         'Lingering', 'SlowLingering', 'Carrying', 'Writing', 'Draining', 'drainingMeta',
         'reclaimExhaustedAt', 'stalledExhaustedAt', 'Selected',
      ];
      foreach ($connProps as $prop) {
         $Ref = new ReflectionProperty(Connections::class, $prop);
         $savedConnStatics[$prop] = $Ref->getValue(null);
      }
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldHTTPProtocols = HTTP_Server_CLI::$protocols;
      $oldModes = HTTP_Server_CLI::$modes;
      $oldEnableH2 = HTTP_Server_CLI::$enableHTTP2;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldMetrics = HTTP_Server_CLI::$metrics;
      $OldAccess = HTTP_Server_CLI::$Access;
      $OldCensus = HTTP_Server_CLI::$Census;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $oldAllowedHosts = Request::$allowedHosts;
      $oldMaxWorkerBody = Bodies::$maxWorkerBodySize;
      $oldMaxDisk = Downloads::$maxBytesOnDisk;
      $ScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $savedScopes = $ScopesProp->getValue();

      $SaveDownloads = Closure::bind(static fn (): array => [
         'counter' => Downloads::$counter,
         'counterfile' => Downloads::$counterfile,
         'device' => Downloads::$device,
         'inode' => Downloads::$inode,
         'PID' => Downloads::$PID,
         'tracked' => Downloads::$tracked,
      ], null, Downloads::class);
      $RestoreDownloads = Closure::bind(static function (array $state): void {
         $current = Downloads::$counter;
         if (is_resource($current) && $current !== $state['counter']) {
            @fclose($current);
         }
         Downloads::$counter = $state['counter'];
         Downloads::$counterfile = $state['counterfile'];
         Downloads::$device = $state['device'];
         Downloads::$inode = $state['inode'];
         Downloads::$PID = $state['PID'];
         Downloads::$tracked = $state['tracked'];
      }, null, Downloads::class);
      $savedDownloads = $SaveDownloads();

      $GetBodiesTotal = Closure::bind(static fn (): int => Bodies::$total, null, Bodies::class);

      $Sockets = [];
      $Live = [];
      $tempRoot = null;
      $tempCounter = null;
      $Server = null;
      $TestEvent = null;

      try {
         Display::show(Display::NONE);
         Timer::del();
         Cache::flush();

         Closure::bind(static function (): void {
            Connections::$Supervised = [];
            Connections::$Carrying = [];
            Connections::$Lingering = [];
            Connections::$Sweeper = null;
            Connections::$sweep = 0;
            Connections::$Selected = null;
         }, null, Connections::class)();

         // ! Isolated Downloads controller inside a reserved test temporary dir
         $tempRoot = Temporaries::reserve('tcp91-hhsc19');
         $tempCounter = "{$tempRoot}/downloads.counter";
         $downloadsReady = Downloads::init(path: $tempCounter);
         if ($downloadsReady === false) {
            throw new RuntimeException("Downloads::init failed at {$tempCounter}");
         }

         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 32;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$maxPendingHandshakes = 256;

         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            enableHTTP2: true
         ));
         $Collection = new Connections($Server);
         $TestEvent = new Select($Collection);
         TCP_Server_CLI::$Event = $TestEvent;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = new Encoder_;
         $WPI->Server = $Server;
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$Router = new Router;
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         Request::$allowedHosts = [];
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(code: 200, body: 'ok');

         $CarryDeadlineProp = new ReflectionProperty(TCPPackages::class, 'carryDeadline');
         $ReclaimableProp = new ReflectionProperty(TCPPackages::class, 'ReclaimableDecoder');
         $ReclaimIdleProp = new ReflectionProperty(TCPPackages::class, 'reclaimIdle');
         $ReadBytesProp = new ReflectionProperty(TCPPackages::class, 'readBytes');
         $ExpiredReadBytesProp = new ReflectionProperty(TCPPackages::class, 'expiredReadBytes');
         $LingeringProp = new ReflectionProperty(TCPPackages::class, 'lingering');
         $ExpiredWritesProp = new ReflectionProperty(Connection::class, 'expiredWrites');
         $DueProp = new ReflectionProperty(Connection::class, 'due');
         $WaitingDecodedProp = new ReflectionProperty(Decoder_Waiting::class, 'decoded');
         $DownloadingDecodedProp = new ReflectionProperty(Decoder_Downloading::class, 'decoded');
         $DownloadingFilesProp = new ReflectionProperty(Decoder_Downloading::class, 'files');
         $ChunkedDecodedProp = new ReflectionProperty(Decoder_Chunked::class, 'decoded');
         $ChunkedTrailerProp = new ReflectionProperty(Decoder_Chunked::class, 'trailerStarted');
         $H2ReclaimableProp = new ReflectionProperty(Decoder_HTTP2::class, 'reclaimable');
         $H2StalledSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'stalledSince');
         $H2IncompleteAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteAborts');
         $H2AbortedAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'abortedAt');
         $H2GuardExpiredProp = new ReflectionProperty(Decoder_HTTP2::class, 'guardExpired');

         // ! Wall-second-rollover-safe (D - 1) expire() probe (retries once if time() rolled)
         $ProbeExpire = static function (
            Decoder_Waiting|Decoder_Downloading|Decoder_Chunked $Decoder,
            ReflectionProperty $Prop,
            int $offset
         ): bool {
            $now = time();
            $Prop->setValue($Decoder, $now - $offset);
            $expired = $Decoder->expire();
            if (time() !== $now) {
               $now = time();
               $Prop->setValue($Decoder, $now - $offset);
               $expired = $Decoder->expire();
            }

            return $expired;
         };

         // ! Create a UNIX socket pair and wrap the server end in a Connection
         $Make = static function () use (&$Sockets, &$Live): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Sockets[] = $Pair[0];
            $Sockets[] = $Pair[1];
            $Conn = new Connection($Pair[0], '127.0.0.1', 54000 + count($Live));
            $Live[] = $Conn;

            return [$Conn, $Pair[0], $Pair[1]];
         };

         $Feed = static function (Connection $Conn, $Sock, $Peer, string $bytes): void {
            if ($Conn->status > Connections::STATUS_ESTABLISHED) {
               return;
            }
            @fwrite($Peer, $bytes);
            $Conn->reading($Sock);
         };

         $Drain = static function ($Peer): string {
            $wire = '';
            while (($chunk = @fread($Peer, 65536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }

            return $wire;
         };

         // # Leg 1 — TCP-91 HTTP/1.1 & raw TCP 4 KiB quantum renewal, drips, exclusions, Ownership & property budget
         TCP_Server_CLI::$connectionIdleTimeout = 10;

         // @ 1A: Decoder_Waiting (Content-Length)
         [$ConnWait, $SockWait, $PeerWait] = $Make();
         $Feed(
            $ConnWait,
            $SockWait,
            $PeerWait,
            "POST /wait HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('W', 100)
         );
         $waitInstalled = $ConnWait->Decoder instanceof Decoder_Waiting
            && $ReclaimableProp->getValue($ConnWait) === $ConnWait->Decoder
            && Ownership::check($ConnWait) === false;
         $t0 = time();
         $ConnWait->used = $t0 - 15;
         $DueProp->setValue($ConnWait, $t0 + 2);
         $Feed($ConnWait, $SockWait, $PeerWait, str_repeat('W', 4_096));
         $t1 = time();
         $ConnWait->inspect($t1);
         $waitInspectRenewed = $ConnWait->status === Connections::STATUS_ESTABLISHED
            && $ConnWait->writes === 0
            && $ConnWait->used === $t1
            && $DueProp->getValue($ConnWait) === $t1 + 10;

         // Direct expire() renewal (non-Repeating fallback)
         $ConnWait->used = $t1 - 15;
         $Feed($ConnWait, $SockWait, $PeerWait, str_repeat('W', 4_096));
         $tBeforeExp = time();
         $waitExpireResult = $ConnWait->expire(10);
         $waitExpireRenewed = $waitExpireResult === false
            && $ConnWait->status === Connections::STATUS_ESTABLISHED
            && $ConnWait->used >= $tBeforeExp;

         // < 4 KiB drip (256 B) expires on inspect()
         $tDrip = time();
         $ConnWait->used = $tDrip - 15;
         $DueProp->setValue($ConnWait, $tDrip);
         $Feed($ConnWait, $SockWait, $PeerWait, str_repeat('w', 256));
         $ConnWait->inspect($tDrip);
         $waitDripInspectClosed = $ConnWait->status > Connections::STATUS_ESTABLISHED
            && $ConnWait->used === $tDrip - 15;

         // < 4 KiB drip (256 B) expires on direct expire()
         [$ConnWaitDrip, $SockWaitDrip, $PeerWaitDrip] = $Make();
         $Feed(
            $ConnWaitDrip,
            $SockWaitDrip,
            $PeerWaitDrip,
            "POST /wait-drip HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('W', 100)
         );
         $tDrip2 = time();
         $ConnWaitDrip->used = $tDrip2 - 15;
         $Feed($ConnWaitDrip, $SockWaitDrip, $PeerWaitDrip, str_repeat('w', 256));
         $waitDripExpireClosed = $ConnWaitDrip->expire(10) === true
            && $ConnWaitDrip->status > Connections::STATUS_ESTABLISHED
            && $ConnWaitDrip->used === $tDrip2 - 15;

         // Exact READ_PROGRESS_QUANTUM boundary: 4,095 B does NOT renew; +1 B = 4,096 B renews
         [$ConnBound, $SockBound, $PeerBound] = $Make();
         $Feed(
            $ConnBound,
            $SockBound,
            $PeerBound,
            "POST /bound HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('B', 100)
         );
         $t0 = time();
         $ConnBound->used = $t0 - 15;
         $DueProp->setValue($ConnBound, $t0 + 5);
         $Feed($ConnBound, $SockBound, $PeerBound, str_repeat('B', 4_095));
         $ConnBound->inspect($t0);
         $boundary4095NoRenew = $ConnBound->status === Connections::STATUS_ESTABLISHED
            && $ConnBound->used === $t0 - 15
            && $DueProp->getValue($ConnBound) === $t0 + 5;
         $Feed($ConnBound, $SockBound, $PeerBound, 'B');
         $t1 = time();
         $ConnBound->inspect($t1);
         $boundary4096Renews = $ConnBound->status === Connections::STATUS_ESTABLISHED
            && $ConnBound->used === $t1
            && $DueProp->getValue($ConnBound) === $t1 + 10;

         // Read #1 initial body >= 4 KiB renews $used near $due (R1-1) — CL, Chunked, Multipart + large-header controls
         $bigPad = 'X-Pad: ' . str_repeat('H', 4_200) . "\r\n";

         // CL Read #1 >= 4 KiB body renews $used & survives due inspect()
         [$ConnR1Wait, $SockR1Wait, $PeerR1Wait] = $Make();
         $t0 = time();
         $ConnR1Wait->used = $t0 - 15;
         $DueProp->setValue($ConnR1Wait, $t0);
         $Feed(
            $ConnR1Wait,
            $SockR1Wait,
            $PeerR1Wait,
            "POST /r1-wait HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('W', 4_096)
         );
         $t1 = time();
         $r1WaitRenewedAtFeed = $ConnR1Wait->Decoder instanceof Decoder_Waiting
            && $ConnR1Wait->used >= $t0
            && $ConnR1Wait->used <= $t1;
         $ConnR1Wait->inspect($t1);
         $r1WaitAlive = $r1WaitRenewedAtFeed
            && $ConnR1Wait->status === Connections::STATUS_ESTABLISHED
            && $ConnR1Wait->writes === 0
            && $DueProp->getValue($ConnR1Wait) === $ConnR1Wait->used + 10;

         // CL Read #1 >= 4 KiB headers + < 4 KiB body does NOT renew $used
         [$ConnR1WaitCtrl, $SockR1WaitCtrl, $PeerR1WaitCtrl] = $Make();
         $t0 = time();
         $ConnR1WaitCtrl->used = $t0 - 15;
         $DueProp->setValue($ConnR1WaitCtrl, $t0);
         $Feed(
            $ConnR1WaitCtrl,
            $SockR1WaitCtrl,
            $PeerR1WaitCtrl,
            "POST /r1-wait-ctrl HTTP/1.1\r\nHost: 127.0.0.1\r\n{$bigPad}Content-Length: 50000\r\n\r\n" . str_repeat('w', 256)
         );
         $r1WaitCtrlUnchanged = $ConnR1WaitCtrl->Decoder instanceof Decoder_Waiting
            && $ConnR1WaitCtrl->used === $t0 - 15;
         $ConnR1WaitCtrl->inspect(time());
         $r1WaitLargeHeaderNoRenew = $r1WaitCtrlUnchanged
            && $ConnR1WaitCtrl->status > Connections::STATUS_ESTABLISHED
            && $ConnR1WaitCtrl->used === $t0 - 15;

         // Chunked Read #1 >= 4 KiB decoded body renews $used & survives due inspect()
         [$ConnR1Chk, $SockR1Chk, $PeerR1Chk] = $Make();
         $t0 = time();
         $ConnR1Chk->used = $t0 - 15;
         $DueProp->setValue($ConnR1Chk, $t0);
         $Feed(
            $ConnR1Chk,
            $SockR1Chk,
            $PeerR1Chk,
            "POST /r1-chk HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n1000\r\n" . str_repeat('C', 4_096) . "\r\n"
         );
         $t1 = time();
         $r1ChkRenewedAtFeed = $ConnR1Chk->Decoder instanceof Decoder_Chunked
            && $ConnR1Chk->Decoder->totalSize === 4_096
            && $ConnR1Chk->used >= $t0
            && $ConnR1Chk->used <= $t1;
         $ConnR1Chk->inspect($t1);
         $r1ChkAlive = $r1ChkRenewedAtFeed
            && $ConnR1Chk->status === Connections::STATUS_ESTABLISHED
            && $ConnR1Chk->writes === 0
            && $DueProp->getValue($ConnR1Chk) === $ConnR1Chk->used + 10;

         // Chunked Read #1 >= 4 KiB headers + < 4 KiB decoded body does NOT renew $used
         [$ConnR1ChkCtrl, $SockR1ChkCtrl, $PeerR1ChkCtrl] = $Make();
         $t0 = time();
         $ConnR1ChkCtrl->used = $t0 - 15;
         $DueProp->setValue($ConnR1ChkCtrl, $t0);
         $Feed(
            $ConnR1ChkCtrl,
            $SockR1ChkCtrl,
            $PeerR1ChkCtrl,
            "POST /r1-chk-ctrl HTTP/1.1\r\nHost: 127.0.0.1\r\n{$bigPad}Transfer-Encoding: chunked\r\n\r\n100\r\n" . str_repeat('c', 256) . "\r\n"
         );
         $r1ChkCtrlUnchanged = $ConnR1ChkCtrl->Decoder instanceof Decoder_Chunked
            && $ConnR1ChkCtrl->Decoder->totalSize === 256
            && $ConnR1ChkCtrl->used === $t0 - 15;
         $ConnR1ChkCtrl->inspect(time());
         $r1ChkLargeHeaderNoRenew = $r1ChkCtrlUnchanged
            && $ConnR1ChkCtrl->status > Connections::STATUS_ESTABLISHED
            && $ConnR1ChkCtrl->used === $t0 - 15;

         // @ 1B: Decoder_Downloading (multipart/form-data)
         $mpBoundary = 'TCP91BOUNDARY';
         $mpHead = "POST /mp HTTP/1.1\r\nHost: 127.0.0.1\r\n"
            . "Content-Type: multipart/form-data; boundary={$mpBoundary}\r\n"
            . "Content-Length: 50000\r\n\r\n"
            . "--{$mpBoundary}\r\n"
            . "Content-Disposition: form-data; name=\"note\"\r\n\r\n"
            . "hello\r\n"
            . "--{$mpBoundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"part.bin\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . str_repeat('M', 64);
         [$ConnMp, $SockMp, $PeerMp] = $Make();
         $Feed($ConnMp, $SockMp, $PeerMp, $mpHead);
         $mpInstalled = $ConnMp->Decoder instanceof Decoder_Downloading
            && $ReclaimableProp->getValue($ConnMp) === $ConnMp->Decoder
            && Ownership::check($ConnMp) === false;
         $t0 = time();
         $ConnMp->used = $t0 - 15;
         $DueProp->setValue($ConnMp, $t0 + 2);
         $Feed($ConnMp, $SockMp, $PeerMp, str_repeat('M', 4_096));
         $t1 = time();
         $ConnMp->inspect($t1);
         $mpInspectRenewed = $ConnMp->status === Connections::STATUS_ESTABLISHED
            && $ConnMp->writes === 0
            && $ConnMp->used === $t1
            && $DueProp->getValue($ConnMp) === $t1 + 10;

         $ConnMp->used = $t1 - 15;
         $Feed($ConnMp, $SockMp, $PeerMp, str_repeat('M', 4_096));
         $tBeforeExp = time();
         $mpExpireRenewed = $ConnMp->expire(10) === false
            && $ConnMp->status === Connections::STATUS_ESTABLISHED
            && $ConnMp->used >= $tBeforeExp;

         $tDrip = time();
         $ConnMp->used = $tDrip - 15;
         $DueProp->setValue($ConnMp, $tDrip);
         $Feed($ConnMp, $SockMp, $PeerMp, str_repeat('m', 256));
         $ConnMp->inspect($tDrip);
         $mpDripClosed = $ConnMp->status > Connections::STATUS_ESTABLISHED
            && $ConnMp->used === $tDrip - 15;

         // Multipart Read #1 >= 4 KiB body renews $used & survives due inspect()
         [$ConnR1Mp, $SockR1Mp, $PeerR1Mp] = $Make();
         $t0 = time();
         $ConnR1Mp->used = $t0 - 15;
         $DueProp->setValue($ConnR1Mp, $t0);
         $Feed($ConnR1Mp, $SockR1Mp, $PeerR1Mp, $mpHead . str_repeat('M', 4_096));
         $t1 = time();
         $r1MpRenewedAtFeed = $ConnR1Mp->Decoder instanceof Decoder_Downloading
            && $ConnR1Mp->used >= $t0
            && $ConnR1Mp->used <= $t1;
         $ConnR1Mp->inspect($t1);
         $r1MpAlive = $r1MpRenewedAtFeed
            && $ConnR1Mp->status === Connections::STATUS_ESTABLISHED
            && $ConnR1Mp->writes === 0
            && $DueProp->getValue($ConnR1Mp) === $ConnR1Mp->used + 10;

         // Multipart Read #1 >= 4 KiB headers + < 4 KiB body does NOT renew $used
         $mpCtrlHead = "POST /r1-mp-ctrl HTTP/1.1\r\nHost: 127.0.0.1\r\n{$bigPad}"
            . "Content-Type: multipart/form-data; boundary={$mpBoundary}\r\n"
            . "Content-Length: 50000\r\n\r\n"
            . "--{$mpBoundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"part.bin\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . str_repeat('m', 64);
         [$ConnR1MpCtrl, $SockR1MpCtrl, $PeerR1MpCtrl] = $Make();
         $t0 = time();
         $ConnR1MpCtrl->used = $t0 - 15;
         $DueProp->setValue($ConnR1MpCtrl, $t0);
         $Feed($ConnR1MpCtrl, $SockR1MpCtrl, $PeerR1MpCtrl, $mpCtrlHead);
         $r1MpCtrlUnchanged = $ConnR1MpCtrl->Decoder instanceof Decoder_Downloading
            && $ConnR1MpCtrl->used === $t0 - 15;
         $ConnR1MpCtrl->inspect(time());
         $r1MpLargeHeaderNoRenew = $r1MpCtrlUnchanged
            && $ConnR1MpCtrl->status > Connections::STATUS_ESTABLISHED
            && $ConnR1MpCtrl->used === $t0 - 15;

         // @ 1C: Decoder_Chunked
         [$ConnChk, $SockChk, $PeerChk] = $Make();
         $Feed(
            $ConnChk,
            $SockChk,
            $PeerChk,
            "POST /chk HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n10\r\n0123456789abcdef\r\n"
         );
         $chkInstalled = $ConnChk->Decoder instanceof Decoder_Chunked
            && $ReclaimableProp->getValue($ConnChk) === $ConnChk->Decoder
            && Ownership::check($ConnChk) === false;
         $t0 = time();
         $ConnChk->used = $t0 - 15;
         $DueProp->setValue($ConnChk, $t0 + 2);
         $Feed($ConnChk, $SockChk, $PeerChk, "1000\r\n" . str_repeat('C', 4_096) . "\r\n");
         $t1 = time();
         $ConnChk->inspect($t1);
         $chkInspectRenewed = $ConnChk->status === Connections::STATUS_ESTABLISHED
            && $ConnChk->writes === 0
            && $ConnChk->used === $t1
            && $DueProp->getValue($ConnChk) === $t1 + 10;

         $ConnChk->used = $t1 - 15;
         $Feed($ConnChk, $SockChk, $PeerChk, "1000\r\n" . str_repeat('C', 4_096) . "\r\n");
         $tBeforeExp = time();
         $chkExpireRenewed = $ConnChk->expire(10) === false
            && $ConnChk->status === Connections::STATUS_ESTABLISHED
            && $ConnChk->used >= $tBeforeExp;

         $tDrip = time();
         $ConnChk->used = $tDrip - 15;
         $DueProp->setValue($ConnChk, $tDrip);
         $Feed($ConnChk, $SockChk, $PeerChk, "100\r\n" . str_repeat('c', 256) . "\r\n");
         $ConnChk->inspect($tDrip);
         $chkDripClosed = $ConnChk->status > Connections::STATUS_ESTABLISHED
            && $ConnChk->used === $tDrip - 15;

         // @ 1D: Raw TCP ($Decoder === null && $carryDeadline === 0)
         $SavedHttpDecoder = TCP_Server_CLI::$Decoder;
         $SavedHttpEncoder = TCP_Server_CLI::$Encoder;
         $SavedHttpApp = TCP_Server_CLI::$Application;
         $SavedHttpHandler = SAPI::$Handler;
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$Application = null;
         SAPI::$Handler = static fn (): string => '';
         try {
            [$ConnRaw, $SockRaw, $PeerRaw] = $Make();
            $t0 = time();
            $ConnRaw->used = $t0 - 15;
            $DueProp->setValue($ConnRaw, $t0 + 2);
            $Feed($ConnRaw, $SockRaw, $PeerRaw, str_repeat('R', 4_096));
            $t1 = time();
            $ConnRaw->inspect($t1);
            $rawInspectRenewed = $ConnRaw->Decoder === null
               && $CarryDeadlineProp->getValue($ConnRaw) === 0
               && $ConnRaw->writes === 0
               && $ConnRaw->status === Connections::STATUS_ESTABLISHED
               && $ConnRaw->used === $t1
               && $DueProp->getValue($ConnRaw) === $t1 + 10;

            $ConnRaw->used = $t1 - 15;
            $Feed($ConnRaw, $SockRaw, $PeerRaw, str_repeat('R', 4_096));
            $tBeforeExp = time();
            $rawExpireRenewed = $ConnRaw->expire(10) === false
               && $ConnRaw->writes === 0
               && $ConnRaw->status === Connections::STATUS_ESTABLISHED
               && $ConnRaw->used >= $tBeforeExp;

            $tDrip = time();
            $ConnRaw->used = $tDrip - 15;
            $DueProp->setValue($ConnRaw, $tDrip);
            $Feed($ConnRaw, $SockRaw, $PeerRaw, str_repeat('r', 256));
            $ConnRaw->inspect($tDrip);
            $rawDripClosed = $ConnRaw->status > Connections::STATUS_ESTABLISHED
               && $ConnRaw->used === $tDrip - 15;
         }
         finally {
            TCP_Server_CLI::$Decoder = $SavedHttpDecoder;
            TCP_Server_CLI::$Encoder = $SavedHttpEncoder;
            TCP_Server_CLI::$Application = $SavedHttpApp;
            SAPI::$Handler = $SavedHttpHandler;
         }

         // @ 1E: Exclusions (incomplete head, Decoder_Streaming, idle HTTP/2) & Connection property budget
         // 1E.1 Incomplete HTTP/1.1 head ($carryDeadline !== 0)
         [$ConnHead, $SockHead, $PeerHead] = $Make();
         $Feed($ConnHead, $SockHead, $PeerHead, "GET /slow-head HTTP/1.1\r\nHost: 127.0.0.1\r\n");
         $headArmed = $ConnHead->Decoder === null && $CarryDeadlineProp->getValue($ConnHead) > 0;
         $t0 = time();
         $ConnHead->used = $t0 - 15;
         $DueProp->setValue($ConnHead, $t0 + 2);
         // Feed > 4 KiB header line (still < 16 KiB head cap, still incomplete)
         $Feed($ConnHead, $SockHead, $PeerHead, 'X-Pad: ' . str_repeat('h', 4_200) . "\r\n");
         $t1 = time();
         $ConnHead->inspect($t1);
         $headNotRenewed = $headArmed
            && $ConnHead->status === Connections::STATUS_ESTABLISHED
            && $ConnHead->used === $t0 - 15
            && $DueProp->getValue($ConnHead) === $t0 + 2;
         // Still closes when HEADER_READ_TIMEOUT (5 s) is reached
         $CarryDeadlineProp->setValue($ConnHead, $t1);
         $ConnHead->inspect($t1);
         $headClosedAt5s = $ConnHead->status > Connections::STATUS_ESTABLISHED;

         // 1E.2 Decoder_Streaming (SSE inbound discarder)
         [$ConnStream, $SockStream, $PeerStream] = $Make();
         $ConnStream->Decoder = new Decoder_Streaming;
         $t0 = time();
         $ConnStream->used = $t0 - 15;
         $DueProp->setValue($ConnStream, $t0 + 2);
         $Feed($ConnStream, $SockStream, $PeerStream, str_repeat('S', 4_096));
         $t1 = time();
         $ConnStream->inspect($t1);
         $streamNotRenewed = $ConnStream->status === Connections::STATUS_ESTABLISHED
            && $ConnStream->used === $t0 - 15
            && $DueProp->getValue($ConnStream) === $t0 + 2;
         $DueProp->setValue($ConnStream, $t1);
         $ConnStream->inspect($t1);
         $streamClosedWhenDue = $ConnStream->status > Connections::STATUS_ESTABLISHED;

         // 1E.3 Idle HTTP/2 ($reclaimIdle === true)
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         [$ConnH2Idle, $SockH2Idle, $PeerH2Idle] = $Make();
         $getH2 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         $Feed($ConnH2Idle, $SockH2Idle, $PeerH2Idle, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getH2);
         $Drain($PeerH2Idle);
         $ExpiredWritesProp->setValue($ConnH2Idle, $ConnH2Idle->writes);
         $h2IdleState = $ConnH2Idle->Decoder instanceof Decoder_HTTP2
            && $ReclaimableProp->getValue($ConnH2Idle) === $ConnH2Idle->Decoder
            && $ReclaimIdleProp->getValue($ConnH2Idle) === true;
         $t0 = time();
         $ConnH2Idle->used = $t0 - 15;
         $DueProp->setValue($ConnH2Idle, $t0 + 2);
         // 5 KiB ignored unknown frame via real reading() + direct >= 4 KiB readBytes bump hitting scan()
         $Feed($ConnH2Idle, $SockH2Idle, $PeerH2Idle, pack('NcN', (5_000 << 8) | 0xbb, 0, 0) . str_repeat('J', 5_000));
         $t1 = time();
         $ConnH2Idle->inspect($t1);
         $h2IdleWireBlocked = $ConnH2Idle->used === $t0 - 15 && $DueProp->getValue($ConnH2Idle) === $t0 + 2;
         $ReadBytesProp->setValue($ConnH2Idle, (int) $ReadBytesProp->getValue($ConnH2Idle) + 4_096);
         $ConnH2Idle->inspect($t1);
         $h2IdleScanBlocked = $ConnH2Idle->used === $t0 - 15 && $DueProp->getValue($ConnH2Idle) === $t0 + 2;

         // 1E.3b Guard exclusions on active Decoder_Waiting with >= 4 KiB inbound progress (R1-T3)
         // (a) Custom $Conn->watch(10, $Watcher): progress leaves $used/$due unchanged; $Watcher still fires at $due
         [$ConnWatch, $SockWatch, $PeerWatch] = $Make();
         $Feed(
            $ConnWatch,
            $SockWatch,
            $PeerWatch,
            "POST /watch HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('W', 100)
         );
         $watchTicks = 0;
         $ConnWatch->watch(10, static function () use (&$watchTicks): void {
            $watchTicks++;
         });
         $t0 = time();
         $ConnWatch->used = $t0 - 15;
         $DueProp->setValue($ConnWatch, $t0 + 5);
         $Feed($ConnWatch, $SockWatch, $PeerWatch, str_repeat('W', 4_096));
         $ConnWatch->inspect($t0);
         $watchNoRenew = $ConnWatch->status === Connections::STATUS_ESTABLISHED
            && $ConnWatch->used === $t0 - 15
            && $DueProp->getValue($ConnWatch) === $t0 + 5
            && $ExpiredReadBytesProp->getValue($ConnWatch) === $ReadBytesProp->getValue($ConnWatch)
            && $watchTicks === 0;
         $beforeWatchDue = time();
         $ConnWatch->inspect($t0 + 5);
         $afterWatchDue = time();
         $watchFiresAtDue = $watchTicks === 1
            && $ConnWatch->status === Connections::STATUS_ESTABLISHED
            && $ConnWatch->used === $t0 - 15
            && $DueProp->getValue($ConnWatch) >= $beforeWatchDue + 10
            && $DueProp->getValue($ConnWatch) <= $afterWatchDue + 10;

         // (b) $lingering > 0
         [$ConnLinger, $SockLinger, $PeerLinger] = $Make();
         $Feed(
            $ConnLinger,
            $SockLinger,
            $PeerLinger,
            "POST /linger HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('L', 100)
         );
         $t0 = time();
         $ConnLinger->used = $t0 - 15;
         $DueProp->setValue($ConnLinger, $t0 + 5);
         $Feed($ConnLinger, $SockLinger, $PeerLinger, str_repeat('L', 4_096));
         $LingeringProp->setValue($ConnLinger, 65_536);
         $ConnLinger->inspect($t0);
         $lingeringNoRenew = $ConnLinger->status === Connections::STATUS_ESTABLISHED
            && $ConnLinger->used === $t0 - 15
            && $DueProp->getValue($ConnLinger) === $t0 + 5
            && $ExpiredReadBytesProp->getValue($ConnLinger) === $ReadBytesProp->getValue($ConnLinger);

         // (c) $closeAfterDrain === true
         [$ConnDrain, $SockDrain, $PeerDrain] = $Make();
         $Feed(
            $ConnDrain,
            $SockDrain,
            $PeerDrain,
            "POST /drain HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('D', 100)
         );
         $t0 = time();
         $ConnDrain->used = $t0 - 15;
         $DueProp->setValue($ConnDrain, $t0 + 5);
         $Feed($ConnDrain, $SockDrain, $PeerDrain, str_repeat('D', 4_096));
         $ConnDrain->closeAfterDrain = true;
         $ConnDrain->inspect($t0);
         $closeAfterDrainNoRenew = $ConnDrain->status === Connections::STATUS_ESTABLISHED
            && $ConnDrain->used === $t0 - 15
            && $DueProp->getValue($ConnDrain) === $t0 + 5
            && $ExpiredReadBytesProp->getValue($ConnDrain) === $ReadBytesProp->getValue($ConnDrain);

         // (d) $rejected === true
         [$ConnRej, $SockRej, $PeerRej] = $Make();
         $Feed(
            $ConnRej,
            $SockRej,
            $PeerRej,
            "POST /rej HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('R', 100)
         );
         $t0 = time();
         $ConnRej->used = $t0 - 15;
         $DueProp->setValue($ConnRej, $t0 + 5);
         $Feed($ConnRej, $SockRej, $PeerRej, str_repeat('R', 4_096));
         $ConnRej->rejected = true;
         $ConnRej->inspect($t0);
         $rejectedNoRenew = $ConnRej->status === Connections::STATUS_ESTABLISHED
            && $ConnRej->used === $t0 - 15
            && $DueProp->getValue($ConnRej) === $t0 + 5
            && $ExpiredReadBytesProp->getValue($ConnRej) === $ReadBytesProp->getValue($ConnRej);

         // 1E.4 Connection backed property count (pins H-HSC-37 zero-property growth)
         $ConnReflection = new ReflectionClass(Connection::class);
         $visibleBacked = 0;
         foreach ($ConnReflection->getProperties() as $Property) {
            if ($Property->isStatic() === false && $Property->isVirtual() === false) {
               $visibleBacked++;
            }
         }
         $chainBacked = 0;
         $Cursor = $ConnReflection;
         while ($Cursor !== false) {
            foreach ($Cursor->getProperties() as $Property) {
               if (
                  $Property->getDeclaringClass()->getName() === $Cursor->getName()
                  && $Property->isStatic() === false
                  && $Property->isVirtual() === false
               ) {
                  $chainBacked++;
               }
            }
            $Cursor = $Cursor->getParentClass();
         }
         $connPropsWithinBudget = $visibleBacked <= 90 && $chainBacked <= 93;

         yield new Assertion(
            description: 'Leg 1 (TCP-91): 4 KiB quantum renews active HTTP/1.1 body decoders & raw TCP via inspect() and direct expire(); drips expire; exclusions & Connection property budget hold',
         )
            ->expect([
               'wait_installed' => $waitInstalled,
               'wait_inspect_renewed' => $waitInspectRenewed,
               'wait_expire_renewed' => $waitExpireRenewed,
               'wait_drip_inspect_closed' => $waitDripInspectClosed,
               'wait_drip_expire_closed' => $waitDripExpireClosed,
               'boundary_4095_no_renew' => $boundary4095NoRenew,
               'boundary_4096_renews' => $boundary4096Renews,
               'r1_wait_alive' => $r1WaitAlive,
               'r1_wait_large_header_no_renew' => $r1WaitLargeHeaderNoRenew,
               'r1_chk_alive' => $r1ChkAlive,
               'r1_chk_large_header_no_renew' => $r1ChkLargeHeaderNoRenew,
               'r1_mp_alive' => $r1MpAlive,
               'r1_mp_large_header_no_renew' => $r1MpLargeHeaderNoRenew,
               'mp_installed' => $mpInstalled,
               'mp_inspect_renewed' => $mpInspectRenewed,
               'mp_expire_renewed' => $mpExpireRenewed,
               'mp_drip_closed' => $mpDripClosed,
               'chk_installed' => $chkInstalled,
               'chk_inspect_renewed' => $chkInspectRenewed,
               'chk_expire_renewed' => $chkExpireRenewed,
               'chk_drip_closed' => $chkDripClosed,
               'raw_inspect_renewed' => $rawInspectRenewed,
               'raw_expire_renewed' => $rawExpireRenewed,
               'raw_drip_closed' => $rawDripClosed,
               'head_not_renewed' => $headNotRenewed,
               'head_closed_at_5s' => $headClosedAt5s,
               'stream_not_renewed' => $streamNotRenewed,
               'stream_closed_when_due' => $streamClosedWhenDue,
               'h2_idle_state' => $h2IdleState,
               'h2_idle_wire_blocked' => $h2IdleWireBlocked,
               'h2_idle_scan_blocked' => $h2IdleScanBlocked,
               'watch_no_renew' => $watchNoRenew,
               'watch_fires_at_due' => $watchFiresAtDue,
               'lingering_no_renew' => $lingeringNoRenew,
               'close_after_drain_no_renew' => $closeAfterDrainNoRenew,
               'rejected_no_renew' => $rejectedNoRenew,
               'conn_props_within_budget' => $connPropsWithinBudget,
            ])
            ->to->be([
               'wait_installed' => true,
               'wait_inspect_renewed' => true,
               'wait_expire_renewed' => true,
               'wait_drip_inspect_closed' => true,
               'wait_drip_expire_closed' => true,
               'boundary_4095_no_renew' => true,
               'boundary_4096_renews' => true,
               'r1_wait_alive' => true,
               'r1_wait_large_header_no_renew' => true,
               'r1_chk_alive' => true,
               'r1_chk_large_header_no_renew' => true,
               'r1_mp_alive' => true,
               'r1_mp_large_header_no_renew' => true,
               'mp_installed' => true,
               'mp_inspect_renewed' => true,
               'mp_expire_renewed' => true,
               'mp_drip_closed' => true,
               'chk_installed' => true,
               'chk_inspect_renewed' => true,
               'chk_expire_renewed' => true,
               'chk_drip_closed' => true,
               'raw_inspect_renewed' => true,
               'raw_expire_renewed' => true,
               'raw_drip_closed' => true,
               'head_not_renewed' => true,
               'head_closed_at_5s' => true,
               'stream_not_renewed' => true,
               'stream_closed_when_due' => true,
               'h2_idle_state' => true,
               'h2_idle_wire_blocked' => true,
               'h2_idle_scan_blocked' => true,
               'watch_no_renew' => true,
               'watch_fires_at_due' => true,
               'lingering_no_renew' => true,
               'close_after_drain_no_renew' => true,
               'rejected_no_renew' => true,
               'conn_props_within_budget' => true,
            ])
            ->assert();

         // # Leg 2 — TCP-91 HTTP/2 Decoder_HTTP2 < 32 KiB real DATA quantum renewal
         TCP_Server_CLI::$connectionIdleTimeout = 10;
         [$ConnH2, $SockH2, $PeerH2] = $Make();
         $postH2 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            1,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/upload-h2'],
               [':authority', 'localhost'],
               ['content-length', '16384'],
            ])
         );
         $Feed($ConnH2, $SockH2, $PeerH2, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postH2);
         $Drain($PeerH2);
         $ExpiredWritesProp->setValue($ConnH2, $ConnH2->writes);
         $h2WritesBefore = $ConnH2->writes;
         $h2NoOwnership = $ConnH2->Decoder instanceof Decoder_HTTP2 && Ownership::check($ConnH2) === false;

         $t0 = time();
         $ConnH2->started = $t0 - 15;
         $ConnH2->used = $t0 - 7;
         $DueProp->setValue($ConnH2, $t0 + 3);

         // Feed 4,096 B real DATA across two 2,048 B frames (< 32,768 B $replenish -> zero WINDOW_UPDATE!)
         $Feed($ConnH2, $SockH2, $PeerH2, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('D', 2_048)));
         // After only 2,048 B (< 4,096 B quantum), $used and $due must NOT have advanced yet (R1-T2)
         $h2HalfQuantumUnchanged = $ConnH2->used === $t0 - 7
            && $DueProp->getValue($ConnH2) === $t0 + 3;
         $Feed($ConnH2, $SockH2, $PeerH2, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('D', 2_048)));
         $h2OutWire = $Drain($PeerH2);
         $h2NoWindowUpdate = $ConnH2->writes === $h2WritesBefore && $h2OutWire === '';
         $h2UsedAdvanced = $ConnH2->used >= $t0;
         $h2DueBeforeInspect = $DueProp->getValue($ConnH2) === $t0 + 3;

         // inspect() slides $due to exact 1× ($used + $cadence) before initial timeout
         $t1 = time();
         $ConnH2->inspect($t1);
         $h2DueSlidExact1x = $DueProp->getValue($ConnH2) === $ConnH2->used + 10
            && $ConnH2->status === Connections::STATUS_ESTABLISHED;

         // Socket stays open past initial connectionIdleTimeout ($t0 + 3)
         $ConnH2->inspect($t0 + 3);
         $h2AlivePastInitial = $ConnH2->status === Connections::STATUS_ESTABLISHED;

         // Re-arming after a spared due tick enters inspect()'s finally block and honors exact 1× ($used + $cadence), zero 2× drift (R1-T1)
         // Setting $due = $t2 + 7 > $used + 10 ($t2 + 6) bypasses the pre-due slide and executes expire(10) + finally!
         $t2 = time();
         $ConnH2->used = $t2 - 4;
         $DueProp->setValue($ConnH2, $t2 + 7);
         $ConnH2->inspect($t2 + 7);
         $h2RearmNo2xDrift = $ConnH2->status === Connections::STATUS_ESTABLISHED
            && $ConnH2->used === $t2 - 4
            && $DueProp->getValue($ConnH2) === $t2 + 6;

         // Custom $Watcher due tick exercises inspect() finally's else branch ($clock + $cadence, NOT $used + $cadence) (R1-T1)
         [$ConnWatchRearm, , ] = $Make();
         $rearmWatcherTicks = 0;
         $ConnWatchRearm->watch(10, static function () use (&$rearmWatcherTicks): void {
            $rearmWatcherTicks++;
         });
         $tW = time();
         $ConnWatchRearm->used = $tW - 4;
         $DueProp->setValue($ConnWatchRearm, $tW + 7);
         $beforeW = time();
         $ConnWatchRearm->inspect($tW + 7);
         $afterW = time();
         $dueW = $DueProp->getValue($ConnWatchRearm);
         $h2RearmWatcherElse = $rearmWatcherTicks === 1
            && $ConnWatchRearm->status === Connections::STATUS_ESTABLISHED
            && $ConnWatchRearm->used === $tW - 4
            && $dueW >= $beforeW + 10
            && $dueW <= $afterW + 10
            && $dueW !== $tW + 6;

         // Once silent afterward, closes at exact 1× ($used + $cadence)
         $t3 = time();
         $ConnH2->used = $t3 - 10;
         $DueProp->setValue($ConnH2, $t3);
         $ConnH2->inspect($t3);
         $h2ClosedAtExact1x = $ConnH2->status > Connections::STATUS_ESTABLISHED;

         // Negative HTTP/2 renewal guards (R1-T2): >= 4 KiB DATA / unknown frame must NOT renew $used or $due
         $MakeH2Upload = static function () use (
            $Make, $Feed, $Drain, $postH2, $ExpiredWritesProp, $DueProp, $H2ReclaimableProp, $ReclaimIdleProp
         ): array {
            [$Conn, $Sock, $Peer] = $Make();
            $Feed($Conn, $Sock, $Peer, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postH2);
            $Drain($Peer);
            $ExpiredWritesProp->setValue($Conn, $Conn->writes);
            $Dec = $Conn->Decoder;
            $t0 = time();
            $Conn->started = $t0 - 15;
            $Conn->used = $t0 - 7;
            $DueProp->setValue($Conn, $t0 + 5);
            $ready = $Dec instanceof Decoder_HTTP2
               && $H2ReclaimableProp->getValue($Dec) === true
               && $ReclaimIdleProp->getValue($Conn) === false;

            return [$Conn, $Sock, $Peer, $Dec, $t0, $ready];
         };

         // (a) stalledSince > 0 && reclaimable === true
         [$ConnH2Stall, $SockH2Stall, $PeerH2Stall, $DecH2Stall, $tS, $stallReady] = $MakeH2Upload();
         if ($DecH2Stall instanceof Decoder_HTTP2) {
            $H2StalledSinceProp->setValue($DecH2Stall, $tS);
         }
         $Feed($ConnH2Stall, $SockH2Stall, $PeerH2Stall, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('S', 4_096)));
         $h2StallAfterRead = $stallReady
            && $ConnH2Stall->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Stall->used === $tS - 7
            && $DueProp->getValue($ConnH2Stall) === $tS + 5;
         $ConnH2Stall->inspect($tS);
         $h2NegStalledBlocked = $h2StallAfterRead
            && $ConnH2Stall->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Stall->used === $tS - 7
            && $DueProp->getValue($ConnH2Stall) === $tS + 5;

         // (b1) incompleteAborts >= 1
         [$ConnH2Aborts, $SockH2Aborts, $PeerH2Aborts, $DecH2Aborts, $tA1, $abortsReady] = $MakeH2Upload();
         if ($DecH2Aborts instanceof Decoder_HTTP2) {
            $H2IncompleteAbortsProp->setValue($DecH2Aborts, 1);
         }
         $Feed($ConnH2Aborts, $SockH2Aborts, $PeerH2Aborts, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('A', 4_096)));
         $h2AbortsAfterRead = $abortsReady
            && $ConnH2Aborts->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Aborts->used === $tA1 - 7
            && $DueProp->getValue($ConnH2Aborts) === $tA1 + 5;
         $ConnH2Aborts->inspect($tA1);
         $h2NegIncompleteAbortsBlocked = $h2AbortsAfterRead
            && $ConnH2Aborts->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Aborts->used === $tA1 - 7
            && $DueProp->getValue($ConnH2Aborts) === $tA1 + 5;

         // (b2) recent abortedAt (< 10 s ago)
         [$ConnH2AbortedAt, $SockH2AbortedAt, $PeerH2AbortedAt, $DecH2AbortedAt, $tA2, $abortedAtReady] = $MakeH2Upload();
         if ($DecH2AbortedAt instanceof Decoder_HTTP2) {
            $H2AbortedAtProp->setValue($DecH2AbortedAt, $tA2);
         }
         $Feed($ConnH2AbortedAt, $SockH2AbortedAt, $PeerH2AbortedAt, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('B', 4_096)));
         $h2AbortedAtAfterRead = $abortedAtReady
            && $ConnH2AbortedAt->status === Connections::STATUS_ESTABLISHED
            && $ConnH2AbortedAt->used === $tA2 - 7
            && $DueProp->getValue($ConnH2AbortedAt) === $tA2 + 5;
         $ConnH2AbortedAt->inspect($tA2);
         $h2NegRecentAbortedBlocked = $h2AbortedAtAfterRead
            && $ConnH2AbortedAt->status === Connections::STATUS_ESTABLISHED
            && $ConnH2AbortedAt->used === $tA2 - 7
            && $DueProp->getValue($ConnH2AbortedAt) === $tA2 + 5;

         // (c) guardExpired === true
         [$ConnH2Guard, $SockH2Guard, $PeerH2Guard, $DecH2Guard, $tG, $guardReady] = $MakeH2Upload();
         if ($DecH2Guard instanceof Decoder_HTTP2) {
            $H2GuardExpiredProp->setValue($DecH2Guard, true);
         }
         $Feed($ConnH2Guard, $SockH2Guard, $PeerH2Guard, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('G', 4_096)));
         $h2GuardAfterRead = $guardReady
            && $ConnH2Guard->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Guard->used === $tG - 7
            && $DueProp->getValue($ConnH2Guard) === $tG + 5;
         $ConnH2Guard->inspect($tG);
         $h2NegGuardExpiredBlocked = $h2GuardAfterRead
            && $ConnH2Guard->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Guard->used === $tG - 7
            && $DueProp->getValue($ConnH2Guard) === $tG + 5;

         // (d) >= 4 KiB unknown frame on a non-idle reclaimable stream
         [$ConnH2Unk, $SockH2Unk, $PeerH2Unk, , $tU, $unkReady] = $MakeH2Upload();
         $Feed($ConnH2Unk, $SockH2Unk, $PeerH2Unk, pack('NcN', (5_000 << 8) | 0xbb, 0, 1) . str_repeat('U', 5_000));
         $h2UnkAfterRead = $unkReady
            && $ConnH2Unk->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Unk->used === $tU - 7
            && $DueProp->getValue($ConnH2Unk) === $tU + 5;
         $ConnH2Unk->inspect($tU);
         $h2NegUnknownFrameBlocked = $h2UnkAfterRead
            && $ConnH2Unk->status === Connections::STATUS_ESTABLISHED
            && $ConnH2Unk->used === $tU - 7
            && $DueProp->getValue($ConnH2Unk) === $tU + 5;

         yield new Assertion(
            description: 'Leg 2 (TCP-91): HTTP/2 < 32 KiB real DATA renews $used with zero WINDOW_UPDATE, inspect() slides/re-arms exact 1×, negative guards block renewal, and silence closes at exact 1×',
         )
            ->expect([
               'no_ownership' => $h2NoOwnership,
               'half_quantum_unchanged' => $h2HalfQuantumUnchanged,
               'no_window_update' => $h2NoWindowUpdate,
               'used_advanced' => $h2UsedAdvanced,
               'due_before_inspect' => $h2DueBeforeInspect,
               'due_slid_exact_1x' => $h2DueSlidExact1x,
               'alive_past_initial' => $h2AlivePastInitial,
               'rearm_no_2x_drift' => $h2RearmNo2xDrift,
               'rearm_watcher_else' => $h2RearmWatcherElse,
               'closed_at_exact_1x' => $h2ClosedAtExact1x,
               'neg_stalled_blocked' => $h2NegStalledBlocked,
               'neg_incomplete_aborts_blocked' => $h2NegIncompleteAbortsBlocked,
               'neg_recent_aborted_blocked' => $h2NegRecentAbortedBlocked,
               'neg_guard_expired_blocked' => $h2NegGuardExpiredBlocked,
               'neg_unknown_frame_blocked' => $h2NegUnknownFrameBlocked,
            ])
            ->to->be([
               'no_ownership' => true,
               'half_quantum_unchanged' => true,
               'no_window_update' => true,
               'used_advanced' => true,
               'due_before_inspect' => true,
               'due_slid_exact_1x' => true,
               'alive_past_initial' => true,
               'rearm_no_2x_drift' => true,
               'rearm_watcher_else' => true,
               'closed_at_exact_1x' => true,
               'neg_stalled_blocked' => true,
               'neg_incomplete_aborts_blocked' => true,
               'neg_recent_aborted_blocked' => true,
               'neg_guard_expired_blocked' => true,
               'neg_unknown_frame_blocked' => true,
            ])
            ->assert();

         // # Leg 3 — H-HSC-19 sweep-polled expire(?Packages) + 408 Request Timeout under connectionIdleTimeout === 0
         TCP_Server_CLI::$Encoder = new Encoder_;
         TCP_Server_CLI::$connectionIdleTimeout = 0;

         // Close earlier Leg 1/2 connections so Bodies/Downloads baselines are clean
         foreach ($Live as $Earlier) {
            $Earlier->close();
         }
         $Live = [];
         Connections::$Connections = [];

         $bodiesBaseline = $GetBodiesTotal();
         $inboundBaseline = Buffers::measure(Shares::Inbound);

         // @ 3A: Decoder_Waiting (60 s) under connectionIdleTimeout === 0
         [$ConnW408, $SockW408, $PeerW408] = $Make();
         $Feed(
            $ConnW408,
            $SockW408,
            $PeerW408,
            "POST /w408 HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 50000\r\n\r\n" . str_repeat('A', 2_048)
         );
         $DecW = $ConnW408->Decoder;
         $wSetup = $ConnW408->due === 0
            && $DecW instanceof Decoder_Waiting
            && $ReclaimableProp->getValue($ConnW408) === $DecW
            && $DecW->Bodies->retained > 0
            && $DecW->Bodies->head > 0
            && $DecW->Request->Body->raw !== '';
         $ReqW = $DecW instanceof Decoder_Waiting ? $DecW->Request : null;

         $wExpAt59 = true;
         $wExpAt60 = false;
         if ($DecW instanceof Decoder_Waiting) {
            $wExpAt59 = $ProbeExpire($DecW, $WaitingDecodedProp, 59);
            $WaitingDecodedProp->setValue($DecW, time() - 60);
            $wExpAt60 = $DecW->expire();
         }

         Connections::$Connections = [$ConnW408->id => $ConnW408];
         Connections::sweep();
         $wWire1 = $Drain($PeerW408);
         $wSwept408 = $wWire1 === "HTTP/1.1 408 Request Timeout\r\n\r\n"
            && $ConnW408->Decoder === null
            && $ReclaimableProp->getValue($ConnW408) === null
            && $ConnW408->rejected === true
            && $ConnW408->lingering > 0
            && $ConnW408->status === Connections::STATUS_ESTABLISHED
            && $ReqW !== null
            && $ReqW->Body->raw === ''
            && $ReqW->Body->waiting === false
            && $DecW instanceof Decoder_Waiting
            && $DecW->Bodies->retained === 0
            && $DecW->Bodies->head === 0
            && $GetBodiesTotal() === $bodiesBaseline
            && Buffers::measure(Shares::Inbound) === $inboundBaseline;

         // Second inspect() / sweep() tick emits nothing more
         Connections::sweep();
         $ConnW408->inspect(time());
         $wSecondTickSilent = $Drain($PeerW408) === '';
         $ConnW408->close();
         Connections::$Connections = [];

         // @ 3B: Decoder_Downloading (60 s) under connectionIdleTimeout === 0
         [$ConnD408, $SockD408, $PeerD408] = $Make();
         $Feed($ConnD408, $SockD408, $PeerD408, $mpHead);
         // Second read drives decode() -> opens temp file on disk and reserves Downloads quota
         $Feed($ConnD408, $SockD408, $PeerD408, str_repeat('F', 4_096));
         $DecD = $ConnD408->Decoder;
         $dTempFile = '';
         if ($DecD instanceof Decoder_Downloading) {
            $dFiles = $DownloadingFilesProp->getValue($DecD);
            $dTempFile = is_array($dFiles) && is_array($dFiles[0] ?? null) ? (string) ($dFiles[0]['tmp_name'] ?? '') : '';
         }
         clearstatcache(true, $dTempFile);
         $dSetup = $ConnD408->due === 0
            && $DecD instanceof Decoder_Downloading
            && $ReclaimableProp->getValue($ConnD408) === $DecD
            && $dTempFile !== ''
            && is_file($dTempFile)
            && Downloads::peek() > 0
            && $DecD->Bodies->retained > 0
            && $DecD->Bodies->head > 0;

         $dExpAt59 = true;
         $dExpAt60 = false;
         if ($DecD instanceof Decoder_Downloading) {
            $dExpAt59 = $ProbeExpire($DecD, $DownloadingDecodedProp, 59);
            $DownloadingDecodedProp->setValue($DecD, time() - 60);
            $dExpAt60 = $DecD->expire();
         }

         Connections::$Connections = [$ConnD408->id => $ConnD408];
         Connections::sweep();
         $dWire1 = $Drain($PeerD408);
         clearstatcache(true, $dTempFile);
         $dSwept408 = $dWire1 === "HTTP/1.1 408 Request Timeout\r\n\r\n"
            && $ConnD408->Decoder === null
            && $ReclaimableProp->getValue($ConnD408) === null
            && $ConnD408->rejected === true
            && $ConnD408->lingering > 0
            && $ConnD408->status === Connections::STATUS_ESTABLISHED
            && is_file($dTempFile) === false
            && Downloads::peek() === 0
            && $DecD instanceof Decoder_Downloading
            && $DecD->Bodies->retained === 0
            && $DecD->Bodies->head === 0
            && $GetBodiesTotal() === $bodiesBaseline
            && Buffers::measure(Shares::Inbound) === $inboundBaseline;

         Connections::sweep();
         $ConnD408->inspect(time());
         $dSecondTickSilent = $Drain($PeerD408) === '';
         $ConnD408->close();
         Connections::$Connections = [];

         // @ 3C: Decoder_Chunked (30 s body / 5 s trailer) under connectionIdleTimeout === 0
         [$ConnC408, $SockC408, $PeerC408] = $Make();
         $Feed(
            $ConnC408,
            $SockC408,
            $PeerC408,
            "POST /c408 HTTP/1.1\r\nHost: 127.0.0.1\r\nTransfer-Encoding: chunked\r\n\r\n200\r\n" . str_repeat('X', 512) . "\r\n"
         );
         $DecC = $ConnC408->Decoder;
         $cSetup = $ConnC408->due === 0
            && $DecC instanceof Decoder_Chunked
            && $ReclaimableProp->getValue($ConnC408) === $DecC
            && $DecC->Bodies->retained > 0
            && $DecC->Bodies->head > 0;

         $cBodyAt29 = true;
         $cBodyAt30 = false;
         $cTrailerAt4 = true;
         $cTrailerAt5 = false;
         if ($DecC instanceof Decoder_Chunked) {
            $ChunkedTrailerProp->setValue($DecC, 0);
            $cBodyAt29 = $ProbeExpire($DecC, $ChunkedDecodedProp, 29);
            $ChunkedDecodedProp->setValue($DecC, time() - 30);
            $cBodyAt30 = $DecC->expire();

            $ChunkedDecodedProp->setValue($DecC, time());
            $cTrailerAt4 = $ProbeExpire($DecC, $ChunkedTrailerProp, 4);
            $ChunkedTrailerProp->setValue($DecC, time() - 5);
            $cTrailerAt5 = $DecC->expire();

            // Arm 30 s body deadline for the sweep test
            $ChunkedTrailerProp->setValue($DecC, 0);
            $ChunkedDecodedProp->setValue($DecC, time() - 30);
         }

         Connections::$Connections = [$ConnC408->id => $ConnC408];
         Connections::sweep();
         $cWire1 = $Drain($PeerC408);
         $cSwept408 = $cWire1 === "HTTP/1.1 408 Request Timeout\r\n\r\n"
            && $ConnC408->Decoder === null
            && $ReclaimableProp->getValue($ConnC408) === null
            && $ConnC408->rejected === true
            && $ConnC408->lingering > 0
            && $ConnC408->status === Connections::STATUS_ESTABLISHED
            && $DecC instanceof Decoder_Chunked
            && $DecC->Bodies->retained === 0
            && $DecC->Bodies->head === 0
            && $GetBodiesTotal() === $bodiesBaseline
            && Buffers::measure(Shares::Inbound) === $inboundBaseline;

         Connections::sweep();
         $ConnC408->inspect(time());
         $cSecondTickSilent = $Drain($PeerC408) === '';
         $ConnC408->close();
         Connections::$Connections = [];

         // @ 3D: Custom legacy 0-arg expire() decoder without reject() falls back to raw close()
         [$ConnLegacy, , $PeerLegacy] = $Make();
         $ConnLegacy->Decoder = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               $Package->consumed = 0;

               return States::Incomplete;
            }

            public function expire (): bool
            {
               return true;
            }
         };
         $ConnLegacy->inspect(time());
         $legacyFallbackClosed = $ConnLegacy->rejected === false
            && $ConnLegacy->status > Connections::STATUS_ESTABLISHED
            && $Drain($PeerLegacy) === '';

         yield new Assertion(
            description: 'Leg 3 (H-HSC-19): sweep-polled expire(?Packages) under idleTimeout=0 emits 408, clears Decoder/ReclaimableDecoder, releases Bodies/Downloads/tempfiles, and keeps legacy close() fallback',
         )
            ->expect([
               'wait_setup' => $wSetup,
               'wait_exp_59' => $wExpAt59,
               'wait_exp_60' => $wExpAt60,
               'wait_swept_408' => $wSwept408,
               'wait_second_tick_silent' => $wSecondTickSilent,
               'down_setup' => $dSetup,
               'down_exp_59' => $dExpAt59,
               'down_exp_60' => $dExpAt60,
               'down_swept_408' => $dSwept408,
               'down_second_tick_silent' => $dSecondTickSilent,
               'chk_setup' => $cSetup,
               'chk_body_29' => $cBodyAt29,
               'chk_body_30' => $cBodyAt30,
               'chk_trailer_4' => $cTrailerAt4,
               'chk_trailer_5' => $cTrailerAt5,
               'chk_swept_408' => $cSwept408,
               'chk_second_tick_silent' => $cSecondTickSilent,
               'legacy_fallback_closed' => $legacyFallbackClosed,
            ])
            ->to->be([
               'wait_setup' => true,
               'wait_exp_59' => false,
               'wait_exp_60' => true,
               'wait_swept_408' => true,
               'wait_second_tick_silent' => true,
               'down_setup' => true,
               'down_exp_59' => false,
               'down_exp_60' => true,
               'down_swept_408' => true,
               'down_second_tick_silent' => true,
               'chk_setup' => true,
               'chk_body_29' => false,
               'chk_body_30' => true,
               'chk_trailer_4' => false,
               'chk_trailer_5' => true,
               'chk_swept_408' => true,
               'chk_second_tick_silent' => true,
               'legacy_fallback_closed' => true,
            ])
            ->assert();
      }
      finally {
         foreach (Connections::$Connections as $C) {
            if ($C instanceof Connection) {
               $C->close();
            }
         }
         foreach ($Live as $C) {
            $C->close();
         }
         foreach ($Sockets as $S) {
            if (is_resource($S)) {
               @fclose($S);
            }
         }
         if ($TestEvent !== null && $TestEvent !== $OldEvent) {
            $TestEvent->destroy();
         }
         if (
            isSet(TCP_Server_CLI::$Event)
            && TCP_Server_CLI::$Event !== $OldEvent
            && TCP_Server_CLI::$Event !== $TestEvent
         ) {
            TCP_Server_CLI::$Event->destroy();
         }
         foreach ($savedConnStatics as $prop => $val) {
            (new ReflectionProperty(Connections::class, $prop))->setValue(null, $val);
         }

         Timer::del();
         Cache::flush();

         $RestoreDownloads($savedDownloads);
         Downloads::$maxBytesOnDisk = $oldMaxDisk;
         Bodies::$maxWorkerBodySize = $oldMaxWorkerBody;
         if ($tempCounter !== null) {
            @unlink($tempCounter);
         }
         if ($tempRoot !== null) {
            @rmdir($tempRoot);
         }

         if ($Server instanceof HTTP_Server_CLI) {
            $Server->Process->State->clean();
         }

         // @ Restore static and global WPI state (break WPI & aliases first)
         unset($WPI->Request, $WPI->Response, $WPI->Router);

         Display::$segments = $savedDisplay;
         Logger::$Sinks = $OldSinks;
         TCP_Server_CLI::$Application = $OldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $savedDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxConnections = $oldMax;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxConnectionsPerIP = $oldPerIP;
         TCP_Server_CLI::$maxPendingHandshakes = $oldPendingHS;
         TCP_Server_CLI::$maxWriteWallTime = $oldWriteWall;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxRequests = $oldMaxReqs;
         TCP_Server_CLI::$jitter = $oldJitter;
         TCP_Server_CLI::$maxMemory = $oldMaxMem;
         TCP_Server_CLI::$collectors = $oldCollectors;
         TCP_Server_CLI::$context = $oldContext ?? [];
         TCP_Server_CLI::$Protocols = $oldProtocols;
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         HTTP_Server_CLI::$protocols = $oldHTTPProtocols;
         HTTP_Server_CLI::$modes = $oldModes;
         HTTP_Server_CLI::$enableHTTP2 = $oldEnableH2;
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$metrics = $oldMetrics;
         HTTP_Server_CLI::$Access = $OldAccess;
         HTTP_Server_CLI::$Census = $OldCensus;
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         Catcher::$Environment = $OldCatcher;
         Request::$allowedHosts = $oldAllowedHosts;
         $ScopesProp->setValue(null, $savedScopes);

         if ($OldWPIRequest !== null) {
            $WPI->Request = $OldWPIRequest;
         }
         if ($OldWPIResponse !== null) {
            $WPI->Response = $OldWPIResponse;
         }
         if ($OldWPIRouter !== null) {
            $WPI->Router = $OldWPIRouter;
         }
         if ($OldWPIServer !== null) {
            $WPI->Server = $OldWPIServer;
         }
         else {
            unset($WPI->Server);
         }
      }
   }),
);
