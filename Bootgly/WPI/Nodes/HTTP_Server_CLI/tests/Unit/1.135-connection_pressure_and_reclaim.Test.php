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
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Waiting;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * TCP-92 & H-HSC-16 — Connection lifecycle, pressure hysteresis, and reclamation:
 * (A) `Connections::sweep()` tracks write activity between ticks so an idle
 *     keep-alive connection expires in 1× `connectionIdleTimeout`;
 * (B) HTTP/1.1 incomplete heads and `\r\n` drips expire at an absolute 5 s
 *     deadline via `Connections::sweep()` even when `connectionIdleTimeout === 0`,
 *     `States::Rejected` clears the carry deadline, and custom TCP decoders
 *     are never affected;
 * (C) Pressure hysteresis (75% on / 50% off), quiet-second `$saturated` decay,
 *     adaptive `Connection: close` on HTTP/1.1, HTTP/1.0 keep-alive, and
 *     deferred `Response::loop()` without poisoning cache or breaking `Handled`
 *     upgrades/deferrals (while cancelled upgrades still close);
 * (D) `Connections::admit()` reclamation priority (O(1) Tier 1 `$Lingering` >
 *     Tier 2 Stalled > Tier 3 Idle keep-alive), sparing fresh/Ownership/live
 *     SSE+HTTP2+WS/active uploads/brief write spikes/active transfers, checking
 *     `maxConnectionsPerIP` & `maxPendingHandshakes` before `reclaim()`,
 *     negative per-second cache, `linger()` preservation below ceiling, and
 *     `Connection` subclass `protected int $expiredWrites` BC.
 */
return new Test(
   description: 'TCP-92 & H-HSC-16: sweep drives 1x idle & 5s head deadlines, pressure hysteresis & adaptive close preserve upgrades/cache, and reclaim prioritizes stalled over idle safely',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMax = TCP_Server_CLI::$maxConnections;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldPerIP = TCP_Server_CLI::$maxConnectionsPerIP;
      $oldPendingHS = TCP_Server_CLI::$maxPendingHandshakes;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $oldEnableH2 = HTTP_Server_CLI::$enableHTTP2;
      $OldEmitter = Emitter::$Instance;
      $Scopes = new ReflectionProperty(Ownership::class, 'Scopes');
      $savedScopes = $Scopes->getValue();
      $oldConnections = Connections::$Connections;
      $oldIpConns = Connections::$ipConnections;
      $oldBlacklist = Connections::$blacklist;
      $oldPendingCount = Connections::$pendingHandshakes;
      $oldRefused = Connections::$refused;
      $oldErrors = Connections::$errors;

      $Sockets = [];
      $Live = [];
      $Listener = null;

      try {
         Timer::del();
         Cache::flush();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 32;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$maxPendingHandshakes = 256;
         $Server = new HTTP_Server_CLI;
         $Collection = new Connections($Server);
         TCP_Server_CLI::$Event = new Select($Collection);
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_;
         $WPI->Server = $Server;

         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener === false) {
            throw new RuntimeException('Could not bind loopback listener');
         }
         $address = stream_socket_get_name($Listener, false);
         if ($address === false) {
            throw new RuntimeException('Could not resolve listener address');
         }

         $writeReady = static function ($Peer, $ServerSock, string $data): void {
            fwrite($Peer, $data);
            $r = [$ServerSock];
            $w = null;
            $e = null;
            @stream_select($r, $w, $e, 1, 0);
         };

         $accept = static function (string $IP = '127.0.0.1') use ($Listener, $address, &$Sockets, &$Live): array {
            $Client = stream_socket_client("tcp://{$address}", $c, $m, 2.0);
            $Accepted = stream_socket_accept($Listener, 2.0);
            if ($Client === false || $Accepted === false) {
               throw new RuntimeException('Could not establish loopback pair');
            }
            stream_set_blocking($Client, false);
            stream_set_blocking($Accepted, false);
            $Sockets[] = $Client;
            $Sockets[] = $Accepted;
            $Conn = new Connection($Accepted, $IP, 51050 + count($Live));
            $Live[] = $Conn;

            return [$Conn, $Accepted, $Client];
         };

         $evalPressure = Closure::bind(static function (): bool {
            Connections::evaluate();

            return Connections::$pressured;
         }, null, Connections::class);
         $getPressured = Closure::bind(static fn (): bool => Connections::$pressured, null, Connections::class);
         $setSaturated = Closure::bind(static function (bool $sat, bool $recent): void {
            Connections::$saturated = $sat;
            Connections::$saturatedRecently = $recent;
         }, null, Connections::class);
         $getLingeringCount = Closure::bind(static fn (): int => count(Connections::$Lingering), null, Connections::class);
         $isCarrying = Closure::bind(static fn (Connection $C): bool => isSet(Connections::$Carrying[spl_object_id($C)]), null, Connections::class);
         $CarryStarted = new ReflectionProperty(TCPPackages::class, 'carryStarted');
         $CarryDeadline = new ReflectionProperty(TCPPackages::class, 'carryDeadline');
         $PendingSince = new ReflectionProperty(TCPPackages::class, 'pendingSince');
         $PendingSinceNS = new ReflectionProperty(TCPPackages::class, 'pendingSinceNS');
         $ReclaimableProp = new ReflectionProperty(TCPPackages::class, 'ReclaimableDecoder');
         $ReadsProp = new ReflectionProperty(TCPPackages::class, 'readCount');
         $ExpiredReadsProp = new ReflectionProperty(TCPPackages::class, 'expiredReads');
         $ReadAtProp = new ReflectionProperty(TCPPackages::class, 'readAt');
         $ReadAtNSProp = new ReflectionProperty(TCPPackages::class, 'readAtNS');
         $StartedNSProp = new ReflectionProperty(TCPPackages::class, 'startedNS');
         $ExpiredWritesProp = new ReflectionProperty(Connection::class, 'expiredWrites');
         $Due = new ReflectionProperty(Connection::class, 'due');

         // @ A) TCP-92: Connections::sweep() drives 1× idle timeout (rollover-safe)
         TCP_Server_CLI::$connectionIdleTimeout = 2;
         [$ConnA, $SockA] = $accept();
         $now = time();
         $ConnA->started = $now - 3;
         $ConnA->used = $now - 3;
         $Due->setValue($ConnA, $now + 5); // not yet due -> sweep syncs writes
         $ConnA->writing($SockA, null, 'ok');
         $beforeSweep = time();
         Connections::sweep();
         $afterSweep = time();
         $aDue = $Due->getValue($ConnA);
         $aSynced = $ConnA->status === Connections::STATUS_ESTABLISHED
            && $ExpiredWritesProp->getValue($ConnA) === 1
            && $aDue >= $beforeSweep + 2
            && $aDue <= $afterSweep + 2;
         // Now advance past 1× timeout (2 s) and run real Connections::sweep()
         $ConnA->used = time() - 2;
         $Due->setValue($ConnA, time());
         Connections::sweep();
         $aClosedBySweep = $ConnA->status > Connections::STATUS_ESTABLISHED;

         // @ B1) H-HSC-16: 5s header-read deadline via sweep(), stable across drips,
         //       and cleared cleanly when split head completes on read #2
         TCP_Server_CLI::$connectionIdleTimeout = 60;
         [$ConnB1, $SockB1, $PeerB1] = $accept();
         $writeReady($PeerB1, $SockB1, "GET /slow HTTP/1.1\r\nHost: 127.0.0.1\r\n");
         $ConnB1->reading($SockB1);
         $b1Anchor = $CarryStarted->getValue($ConnB1);
         $writeReady($PeerB1, $SockB1, "X-Drip: 1\r\n");
         $ConnB1->reading($SockB1);
         $b1Stable = $ConnB1->carry !== '' && $CarryStarted->getValue($ConnB1) === $b1Anchor && $b1Anchor > 0;
         // Backdate deadline to now+5 (rollover-safe alive) then now (closed by real sweep())
         $CarryDeadline->setValue($ConnB1, time() + 5);
         Connections::sweep();
         $b1AliveBefore = $ConnB1->status === Connections::STATUS_ESTABLISHED;
         $CarryDeadline->setValue($ConnB1, time());
         Connections::sweep();
         $b1ClosedBySweep = $ConnB1->status > Connections::STATUS_ESTABLISHED;

         SAPI::$Middlewares = new Middlewares;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(code: 200, body: 'ok');
         [$ConnB1b, $SockB1b, $PeerB1b] = $accept();
         $writeReady($PeerB1b, $SockB1b, "GET /split-ok HTTP/1.1\r\n");
         $ConnB1b->reading($SockB1b);
         $b1bArmed = $CarryDeadline->getValue($ConnB1b) > 0 && $isCarrying($ConnB1b);
         $writeReady($PeerB1b, $SockB1b, "Host: 127.0.0.1\r\n\r\n");
         $ConnB1b->reading($SockB1b);
         $b1SplitCleared = $b1bArmed
            && $CarryStarted->getValue($ConnB1b) === 0
            && $CarryDeadline->getValue($ConnB1b) === 0
            && $isCarrying($ConnB1b) === false;

         // @ B2) M1: connectionIdleTimeout === 0 STILL enforces 5s head deadline via $Carrying,
         //       >8 leading CRLFs reject 400, and R2-H7 14-byte h2c prefix stays under 5s deadline
         //       while fragmented full 24-byte h2c preface installs Decoder_HTTP2 & drops $Carrying
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         [$ConnB2, $SockB2, $PeerB2] = $accept();
         $writeReady($PeerB2, $SockB2, "\r\n");
         $ConnB2->reading($SockB2);
         $b2ArmedZeroIdle = $ConnB2->due === 0 && $CarryDeadline->getValue($ConnB2) > 0;
         $CarryDeadline->setValue($ConnB2, time());
         Connections::sweep();
         $b2ClosedZeroIdle = $ConnB2->status > Connections::STATUS_ESTABLISHED;

         [$ConnB2b, $SockB2b, $PeerB2b] = $accept();
         $writeReady($PeerB2b, $SockB2b, str_repeat("\r\n", 9));
         $ConnB2b->reading($SockB2b);
         $b2CrlfRejected = $ConnB2b->rejected === true;

         HTTP_Server_CLI::$enableHTTP2 = true;
         [$ConnH2Short, $SockH2Short, $PeerH2Short] = $accept();
         $writeReady($PeerH2Short, $SockH2Short, 'PRI * HTTP/2.0');
         $ConnH2Short->reading($SockH2Short);
         $b2H2ShortArmed = $ConnH2Short->Decoder === null
            && $CarryDeadline->getValue($ConnH2Short) > 0
            && $isCarrying($ConnH2Short);
         $CarryDeadline->setValue($ConnH2Short, time());
         Connections::sweep();
         $b2H2ShortReaped = $b2H2ShortArmed && $ConnH2Short->status > Connections::STATUS_ESTABLISHED;

         [$ConnH2Frag, $SockH2Frag, $PeerH2Frag] = $accept();
         $writeReady($PeerH2Frag, $SockH2Frag, 'P');
         $ConnH2Frag->reading($SockH2Frag);
         $b2H2FragArmed = $CarryDeadline->getValue($ConnH2Frag) > 0 && $isCarrying($ConnH2Frag);
         $writeReady($PeerH2Frag, $SockH2Frag, "RI * HTTP/2.0\r\n\r\nSM\r\n\r\n");
         $ConnH2Frag->reading($SockH2Frag);
         $b2H2FragCleared = $b2H2FragArmed
            && $ConnH2Frag->Decoder instanceof Decoder_HTTP2
            && $CarryStarted->getValue($ConnH2Frag) === 0
            && $CarryDeadline->getValue($ConnH2Frag) === 0
            && $isCarrying($ConnH2Frag) === false;
         $ConnH2Frag->close();

         // @ B3) H9: States::Rejected clears carryStarted/carryDeadline so draining response isn't killed
         TCP_Server_CLI::$connectionIdleTimeout = 60;
         [$ConnB3, $SockB3, $PeerB3] = $accept();
         $writeReady($PeerB3, $SockB3, "GET /part HTTP/1.1\r\n");
         $ConnB3->reading($SockB3);
         $writeReady($PeerB3, $SockB3, "Bad Header Without Colon\r\n\r\n");
         $ConnB3->reading($SockB3);
         $b3Cleared = $CarryStarted->getValue($ConnB3) === 0 && $CarryDeadline->getValue($ConnB3) === 0;

         // @ B4) H5: Custom non-HTTP TCP decoder is NOT closed at 5s
         $SavedHttpDec = TCP_Server_CLI::$Decoder;
         TCP_Server_CLI::$Decoder = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               $Package->consumed = 0;

               return States::Incomplete;
            }
         };
         [$ConnB4, $SockB4, $PeerB4] = $accept();
         $writeReady($PeerB4, $SockB4, 'PARTIAL_BINARY');
         $ConnB4->reading($SockB4);
         $b4NoDeadline = $ConnB4->carry === 'PARTIAL_BINARY' && $CarryDeadline->getValue($ConnB4) === 0;
         $ConnB4->inspect(time() + 10);
         $b4AliveAt10 = $ConnB4->status === Connections::STATUS_ESTABLISHED;
         TCP_Server_CLI::$Decoder = $SavedHttpDec;

         // @ C1) Pressure hysteresis + H6 quiet-second $saturated decay
         TCP_Server_CLI::$maxConnections = 20;
         $DummyConns = [];
         for ($i = 0; $i < 15; $i++) {
            $DummyConns[10000 + $i] = $ConnA;
         }
         Connections::$Connections = array_slice($DummyConns, 0, 10, true);
         $cLow = $evalPressure();
         Connections::$Connections = $DummyConns; // 15/20 = 75%
         $cHigh = $evalPressure();
         Connections::$Connections = array_slice($DummyConns, 0, 12, true); // 60% holds
         $cMid = $evalPressure();
         // Latch $saturated at 50% -> holds until quiet sweep decays it
         Connections::$Connections = array_slice($DummyConns, 0, 10, true);
         $setSaturated(true, true);
         $cHeldBySat = $evalPressure();
         Connections::sweep(); // 1st tick clears saturatedRecently
         $cStillSat1 = $getPressured();
         Connections::sweep(); // 2nd quiet tick clears saturated & pressure
         $cDecayedSat2 = $getPressured();

         // @ C2) Encoder_ HTTP/1.1 cache-safe close, HTTP/1.0 keep-alive close (M2),
         //       Handled upgrade/defer preserved + cancelled upgrade closed (H10),
         //       and deferred Response::loop() adaptive close (M2)
         SAPI::$Middlewares = new Middlewares;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            $Res->cache = 60;

            return $Res(code: 200, body: 'cached-body');
         };
         [$ConnC] = $accept();
         $rawReq = "GET /pressure-test HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";

         Connections::$Connections = [];
         $evalPressure();
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnC, $rawReq, strlen($rawReq));
         $Server::$Response = new Response;
         $len = 0;
         $wirePrime = Encoder_::encode($ConnC, $len);
         $cPrimedClean = str_contains($wirePrime, 'cached-body')
            && stripos($wirePrime, "Connection: close\r\n") === false
            && Cache::$entries !== [];

         Connections::$Connections = $DummyConns;
         $evalPressure();
         $ConnC->closeAfterWrite = false;
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnC, $rawReq, strlen($rawReq));
         $Server::$Response = new Response;
         $len = 0;
         $wirePressured = Encoder_::encode($ConnC, $len);
         $cPressured11 = stripos($wirePressured, "Connection: close\r\n") !== false
            && str_contains($wirePressured, 'cached-body')
            && $ConnC->closeAfterWrite === true;

         // HTTP/1.0 keep-alive under pressure also arms closeAfterWrite (M2)
         $ConnC->closeAfterWrite = false;
         $raw10 = "GET /p10 HTTP/1.0\r\nConnection: keep-alive\r\n\r\n";
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnC, $raw10, strlen($raw10));
         $Server::$Response = new Response;
         $len = 0;
         Encoder_::encode($ConnC, $len);
         $cPressured10 = $Server::$Request->closeConnection === false && $ConnC->closeAfterWrite === true;

         // H10: Handled listener sees closeAfterWrite === false and can upgrade without 503
         $upgraded = false;
         $Proto = new class($upgraded) implements Protocol {
            private bool $flag;

            public function __construct (bool &$flag)
            {
               $this->flag = &$flag;
            }

            public function negotiate (Request $Request, array &$fields): int
            {
               $fields = [];

               return 101;
            }

            public function upgrade (
               Connection $Connection,
               Request $Request,
               array $fields,
               string $extra
            ): void
            {
               $this->flag = true;
            }
         };
         $seenCloseInHandled = null;
         Emitter::$Instance = new Emitter;
         Emitter::$Instance->listen(RequestEvents::Handled, static function (Emission $Emission) use ($ConnC, &$seenCloseInHandled, $Proto): void {
            $R = $Emission->payload[0] ?? null;
            $Res = $Emission->payload[1] ?? null;
            if ($R instanceof Request === false || $Res instanceof Response === false) {
               return;
            }
            $seenCloseInHandled = $ConnC->closeAfterWrite;
            if ($R->URI === '/upgrade-ok') {
               $Res->upgrade($Proto);
            }
            else if ($R->URI === '/upgrade-cancel') {
               $Res->code(403);
            }
         });
         $ConnC->closeAfterWrite = false;
         $reqUp = "GET /upgrade-ok HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnC, $reqUp, strlen($reqUp));
         $Server::$Response = new Response;
         $len = 0;
         $wireUp = Encoder_::encode($ConnC, $len);
         $cHandledUpgradeOk = $seenCloseInHandled === false && $upgraded === true && $wireUp === '' && $ConnC->closeAfterWrite === false;

         // Cancelled upgrade (handler asked 101, Handled cancelled to 403) MUST still close under pressure
         SAPI::$Handler = static function (Request $R, Response $Res) use ($Proto): Response {
            $Res->upgrade($Proto);

            return $Res;
         };
         $ConnC->closeAfterWrite = false;
         $reqCan = "GET /upgrade-cancel HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnC, $reqCan, strlen($reqCan));
         $Server::$Response = new Response;
         $len = 0;
         $wireCan = Encoder_::encode($ConnC, $len);
         $cCancelledUpgradeClosed = str_contains($wireCan, '403')
            && stripos($wireCan, "Connection: close\r\n") !== false
            && $ConnC->closeAfterWrite === true;
         Emitter::$Instance = $OldEmitter;

         // Cache unpoisoned after pressure clears
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            $Res->cache = 60;

            return $Res(code: 200, body: 'cached-body');
         };
         Connections::$Connections = [];
         $evalPressure();
         $ConnC->closeAfterWrite = false;
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnC, $rawReq, strlen($rawReq));
         $Server::$Response = new Response;
         $len = 0;
         $wireAfter = Encoder_::encode($ConnC, $len);
         $cCacheClean = str_contains($wireAfter, 'cached-body')
            && stripos($wireAfter, "Connection: close\r\n") === false
            && $ConnC->closeAfterWrite === false;

         // M2 + R2-M1: Deferred Response::loop() under pressure emits Connection: close,
         // keeps Cache::$entries unpoisoned, closes deferred error (500) path too, and
         // Response::throttle() tracks live pressure transitions via one-time class binding
         Cache::flush();
         Connections::$Connections = $DummyConns;
         $evalPressure();
         [$ConnDef, , $PeerDef] = $accept();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            return $Res->defer(static function (Response $D): void {
               $D->cache = 60;
               $D(code: 200, body: 'deferred-ok');
            });
         };
         $rawDef = "GET /deferred-p HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnDef, $rawDef, strlen($rawDef));
         $Server::$Response = new Response;
         $len = 0;
         Encoder_::encode($ConnDef, $len);
         $r = [$PeerDef];
         $w = null;
         $e = null;
         @stream_select($r, $w, $e, 1, 0);
         $wireDef = (string) @fread($PeerDef, 4096);
         $cDeferredClosed = str_contains($wireDef, 'deferred-ok')
            && stripos($wireDef, "Connection: close\r\n") !== false
            && Cache::$entries === [];

         [$ConnDefErr, , $PeerDefErr] = $accept();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            return $Res->defer(static function (): void {
               throw new RuntimeException('deferred-err');
            });
         };
         $Server::$Request = new Request;
         $Server::$Request->decode($ConnDefErr, $rawDef, strlen($rawDef));
         $Server::$Response = new Response;
         $len = 0;
         Encoder_::encode($ConnDefErr, $len);
         $r = [$PeerDefErr];
         $w = null;
         $e = null;
         @stream_select($r, $w, $e, 1, 0);
         $wireDefErr = (string) @fread($PeerDefErr, 4096);
         $cDeferredErrClosed = str_contains($wireDefErr, '500')
            && stripos($wireDefErr, "Connection: close\r\n") !== false;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(code: 200, body: 'ok');

         $throttleProbe = Closure::bind(static fn (): array => [
            Response::throttle(),
            Response::$pressureBound,
         ], null, Response::class);
         $tOn = $throttleProbe();
         Connections::$Connections = [];
         $evalPressure();
         $tOff = $throttleProbe();
         Connections::$Connections = $DummyConns;
         $evalPressure();
         $tOn2 = $throttleProbe();
         $cThrottleBound = $tOn === [true, true] && $tOff === [false, true] && $tOn2 === [true, true];

         // @ D) M3: linger() at 75%-99% occupancy (pressured, NOT at ceiling) KEEPS lingering
         //      & enrolls in $Lingering; at 100% ceiling closes immediately
         $ConnLinger = null;
         [$ConnLinger] = $accept();
         $ConnLinger->closeAfterWrite = false;
         $Linger = new ReflectionMethod(TCPPackages::class, 'linger');
         Connections::$Connections = $DummyConns; // 15/20 = 75% (< 20 ceiling!)
         $evalPressure();
         $Linger->invoke($ConnLinger);
         $dLingerPreserved = $ConnLinger->lingering > 0
            && $ConnLinger->status === Connections::STATUS_ESTABLISHED
            && $getLingeringCount() >= 1;
         $ConnLinger->close();

         $FullConns = $DummyConns;
         for ($i = 15; $i < 20; $i++) {
            $FullConns[10000 + $i] = $ConnA;
         }
         Connections::$Connections = $FullConns; // 20/20 = 100% ceiling
         [$ConnLingerFull] = $accept();
         $Linger->invoke($ConnLingerFull);
         $dLingerClosedAtCeiling = $ConnLingerFull->lingering === 0
            && $ConnLingerFull->status > Connections::STATUS_ESTABLISHED;

         // @ E) admit() reclamation priority, safety invariants, H7 ceilings, H8 negative cache,
         //      R2-H1 connect() non-eviction, R2-H2 write progress, R2-H3 scan depth, R2-H5/H6
         $Admit = new ReflectionMethod(Connections::class, 'admit');
         $dial = static function () use ($Listener, $address, &$Sockets) {
            $Client = stream_socket_client("tcp://{$address}", $c, $m, 2.0);
            $Sock = stream_socket_accept($Listener, 2.0);
            $Sockets[] = $Client;
            $Sockets[] = $Sock;

            return $Sock;
         };

         // E1: Fresh (<2s) spared + H8 negative cache prevents rescan in same wall second (rollover-safe)
         TCP_Server_CLI::$maxConnections = 1;
         Connections::$ipConnections = [];
         $e1Refusal = null;
         $e1Alive = false;
         $e1Cached = false;
         for ($attempt = 0; $attempt < 2; $attempt++) {
            Connections::sweep();
            [$ConnFresh] = $accept();
            Connections::$Connections = [$ConnFresh->id => $ConnFresh];
            $t0 = time();
            $e1Refusal = $Admit->invoke($Collection, $dial());
            $e1Alive = $ConnFresh->status === Connections::STATUS_ESTABLISHED;
            $ConnFresh->started = $t0 - 5;
            $res2 = $Admit->invoke($Collection, $dial());
            if (time() === $t0) {
               $e1Cached = $res2 === 'capacity'
                  && $ConnFresh->status === Connections::STATUS_ESTABLISHED;
               break;
            }
            $ConnFresh->close();
         }
         // After sweep(), negative cache clears
         Connections::sweep();

         // E2: Ownership spared
         $Owner = new class implements Disconnecting {
            public function disconnect (): void {}
         };
         Ownership::attach($ConnFresh, $Owner);
         $e2Refusal = $Admit->invoke($Collection, $dial());
         $e2Alive = $ConnFresh->status === Connections::STATUS_ESTABLISHED;
         Ownership::detach($ConnFresh, $Owner);

         // E3: C2 + R2-H2 + R2-H6 + R3-H1 + R3-H3 + R3-H4 + R3-M1 + R3-M4 + R4-H1 + R4-L3 —
         //     Live SSE/HTTP2/WS, deferred Req #1 (`Decoder_Holding`, writes=0),
         //     active upload (>= 4 KiB quantum + inspect() refresh + body-completion reset),
         //     carry-resumed POST (`Request::mark()` refreshes `$readAt`, R3-M1),
         //     first-response `writes=0` fresh deferred write spike (R3-H1),
         //     Tier 2(b) monotonic `$pendingSinceNS` rollover grace (R4-L3),
         //     Tier 2(d) outbound-idle protection when `pendingBuffer !== ''` (R4-H1),
         //     brief write spike, multi-second download making >= 16 KiB write progress (R3-H3),
         //     and active `$uploading` are ALL spared!
         TCP_Server_CLI::$maxConnections = 10;
         Connections::sweep();
         [$ConnSSE] = $accept();
         $ConnSSE->started = time() - 60;
         $ConnSSE->used = time() - 60;
         $ConnSSE->writes = 1;
         $ExpiredWritesProp->setValue($ConnSSE, 1);
         $ConnSSE->Decoder = new Decoder_;

         [$ConnHold] = $accept();
         $ConnHold->started = time() - 60;
         $ConnHold->writes = 0;
         $ConnHold->Decoder = new Decoder_Holding;
         $ReadsProp->setValue($ConnHold, 1);
         $ExpiredReadsProp->setValue($ConnHold, 1);
         $ReadAtProp->setValue($ConnHold, time() - 10);

         // Real body decoder + active reading() delivering >= 4 KiB quantum + sweep() inspect() refresh
         [$ConnUp, $SockUp, $PeerUp] = $accept();
         stream_set_read_buffer($SockUp, 0);
         $ConnUp->started = time() - 60;
         $writeReady($PeerUp, $SockUp, "POST /up HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 5000\r\n\r\n12345");
         $ConnUp->reading($SockUp);
         $e3UpWired = $ConnUp->Decoder instanceof Decoder_Waiting
            && $ReclaimableProp->getValue($ConnUp) === $ConnUp->Decoder;
         $ReadAtProp->setValue($ConnUp, time() - 10);
         $ReadAtNSProp->setValue($ConnUp, (int) hrtime(true) - 10_000_000_000);
         // 4096 B chunk arrives -> crosses READ_PROGRESS_QUANTUM; inspect() refreshes readAt & readAtNS
         $writeReady($PeerUp, $SockUp, str_repeat('U', 4096));
         $ConnUp->reading($SockUp);
         $tBeforeInspect = time();
         $tBeforeInspectNS = (int) hrtime(true);
         $ConnUp->inspect($tBeforeInspect);
         $e3UpInspectRefreshed = $ReadAtProp->getValue($ConnUp) >= $tBeforeInspect
            && $ReadAtNSProp->getValue($ConnUp) >= $tBeforeInspectNS;

         // R3-M1: stale $readAt before carry-resumed POST is refreshed by Request::mark()
         [$ConnCarryPost, $SockCarryPost, $PeerCarryPost] = $accept();
         $ConnCarryPost->started = time() - 60;
         $ConnCarryPost->writes = 1;
         $ReadsProp->setValue($ConnCarryPost, 1);
         $ExpiredReadsProp->setValue($ConnCarryPost, 1);
         $ReadAtProp->setValue($ConnCarryPost, time() - 10);
         $CarryReq = new Request;
         $carryPostWire = "POST /carry HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 100\r\n\r\n";
         $CarryReq->decode($ConnCarryPost, $carryPostWire, strlen($carryPostWire));

         // R3-H1: writes=0 connection with a fresh deferred write (EAGAIN on Req #1) MUST be spared
         [$ConnWrite0Spike, $SockWrite0Spike] = $accept();
         $ConnWrite0Spike->started = time() - 5;
         $ConnWrite0Spike->writes = 0;
         $DeferMethod = new ReflectionMethod(TCPPackages::class, 'defer');
         $DeferMethod->invokeArgs($ConnWrite0Spike, [&$SockWrite0Spike, 'first-resp-eagain']);

         // R4-H1: ReclaimableDecoder with active pendingBuffer !== '' MUST be spared by Tier 2(d)
         [$ConnOutBusy, $SockOutBusy] = $accept();
         $ConnOutBusy->started = time() - 60;
         $ConnOutBusy->used = time() - 60;
         $ConnOutBusy->writes = 1;
         $ExpiredWritesProp->setValue($ConnOutBusy, 1);
         $BusyDec = new Decoder_HTTP2;
         $ConnOutBusy->Decoder = $BusyDec;
         $ReclaimableProp->setValue($ConnOutBusy, $BusyDec);
         $ReadAtProp->setValue($ConnOutBusy, time() - 10);
         $ReadAtNSProp->setValue($ConnOutBusy, (int) hrtime(true) - 10_000_000_000);
         $DeferMethod->invokeArgs($ConnOutBusy, [&$SockOutBusy, 'active-outbound-tail']);

         // Real defer() populates $pendingSince on brief write spike
         [$ConnSpike, $SockSpike] = $accept();
         $ConnSpike->started = time() - 60;
         $ConnSpike->used = time() - 60;
         $ConnSpike->writes = 5;
         $ExpiredWritesProp->setValue($ConnSpike, 5);
         $DeferMethod->invokeArgs($ConnSpike, [&$SockSpike, 'short-burst']);

         // R2-H2 + R3-H3: multi-second download pushing >= 16 KiB refreshes $pendingSince -> spared
         $ProgPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($ProgPair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         stream_set_blocking($ProgPair[0], false);
         stream_set_blocking($ProgPair[1], false);
         $Sockets[] = $ProgPair[0];
         $Sockets[] = $ProgPair[1];
         $SockProg = $ProgPair[0];
         $ConnProg = new Connection($SockProg, '127.0.0.1', 51990);
         $Live[] = $ConnProg;
         $ConnProg->started = time() - 60;
         $ConnProg->used = time() - 60;
         $ConnProg->writes = 5;
         $ExpiredWritesProp->setValue($ConnProg, 5);
         // Seed a 1 MiB pendingBuffer on a UNIX socket pair so writing() pushes >= 16 KiB & re-defers
         $DeferMethod->invokeArgs($ConnProg, [&$SockProg, str_repeat('P', 1024 * 1024)]);
         $PendingSince->setValue($ConnProg, time() - 5);
         $tBeforeProg = time();
         $ConnProg->writing($SockProg);
         $e3ProgRefreshed = $ConnProg->pendingBuffer !== '' && $PendingSince->getValue($ConnProg) >= $tBeforeProg;

         [$ConnXfer] = $accept();
         $ConnXfer->started = time() - 60;
         $ConnXfer->used = time() - 60;
         $ConnXfer->writes = 1;
         $ExpiredWritesProp->setValue($ConnXfer, 1);
         $ConnXfer->uploading = [['file' => 'x']];

         // R3-M4 + R4-L3: Rollover-safe monotonic grace for Tier 2(c) `$startedNS`,
         // Tier 2(b) `$pendingSinceNS`, and Tier 2(d) `$readAtNS`
         $e3MonoSpared = false;
         for ($attempt = 0; $attempt < 2; $attempt++) {
            Connections::sweep();
            [$ConnMono] = $accept();
            [$ConnMonoW, $SockMonoW] = $accept();
            [$ConnMonoR] = $accept();
            $t0 = time();
            $nowNS = (int) hrtime(true);
            $ConnMono->started = $t0 - 2;
            $ConnMono->writes = 0;
            $StartedNSProp->setValue($ConnMono, $nowNS);
            $ConnMonoW->started = $t0 - 10;
            $ConnMonoW->writes = 1;
            $DeferMethod->invokeArgs($ConnMonoW, [&$SockMonoW, 'mono-grace']);
            $PendingSince->setValue($ConnMonoW, $t0 - 2);
            $PendingSinceNS->setValue($ConnMonoW, $nowNS);
            $ConnMonoR->started = $t0 - 10;
            $ConnMonoR->writes = 0;
            $MonoRDec = new Decoder_HTTP2;
            $ConnMonoR->Decoder = $MonoRDec;
            $ReclaimableProp->setValue($ConnMonoR, $MonoRDec);
            $ReadAtProp->setValue($ConnMonoR, $t0 - 2);
            $ReadAtNSProp->setValue($ConnMonoR, $nowNS);
            Connections::$Connections = [
               $ConnSSE->id => $ConnSSE,
               $ConnHold->id => $ConnHold,
               $ConnUp->id => $ConnUp,
               $ConnCarryPost->id => $ConnCarryPost,
               $ConnWrite0Spike->id => $ConnWrite0Spike,
               $ConnOutBusy->id => $ConnOutBusy,
               $ConnMono->id => $ConnMono,
               $ConnMonoW->id => $ConnMonoW,
               $ConnMonoR->id => $ConnMonoR,
               $ConnSpike->id => $ConnSpike,
               $ConnProg->id => $ConnProg,
               $ConnXfer->id => $ConnXfer,
            ];
            TCP_Server_CLI::$maxConnections = count(Connections::$Connections);
            $e3Refusal = $Admit->invoke($Collection, $dial());
            if (time() === $t0) {
               $e3MonoSpared = $e3Refusal === 'capacity'
                  && $ConnMono->status === Connections::STATUS_ESTABLISHED
                  && $ConnMonoW->status === Connections::STATUS_ESTABLISHED
                  && $ConnMonoR->status === Connections::STATUS_ESTABLISHED;
               $ConnMono->close();
               $ConnMonoW->pendingBuffer = '';
               $ConnMonoW->close();
               $ConnMonoR->close();
               break;
            }
            $ConnMono->close();
            $ConnMonoW->pendingBuffer = '';
            $ConnMonoW->close();
            $ConnMonoR->close();
         }
         $e3UpAliveBeforeFinish = $ConnUp->status === Connections::STATUS_ESTABLISHED;
         // R3-M6 / R3-L2: finish $ConnUp's body and verify $ReclaimableDecoder resets to null
         $writeReady($PeerUp, $SockUp, str_repeat('E', 899));
         $ConnUp->reading($SockUp);
         $e3UpCleared = $ConnUp->Decoder === null && $ReclaimableProp->getValue($ConnUp) === null;
         $e3AllSpared = $e3MonoSpared
            && $e3UpWired
            && $e3UpInspectRefreshed
            && $e3UpAliveBeforeFinish
            && $e3UpCleared
            && $e3ProgRefreshed
            && $ConnSSE->status === Connections::STATUS_ESTABLISHED
            && $ConnHold->status === Connections::STATUS_ESTABLISHED
            && $ConnCarryPost->status === Connections::STATUS_ESTABLISHED
            && $ConnWrite0Spike->status === Connections::STATUS_ESTABLISHED
            && $ConnOutBusy->status === Connections::STATUS_ESTABLISHED
            && $ConnSpike->status === Connections::STATUS_ESTABLISHED
            && $ConnProg->status === Connections::STATUS_ESTABLISHED
            && $ConnXfer->status === Connections::STATUS_ESTABLISHED;
         foreach ([$ConnSSE, $ConnHold, $ConnUp, $ConnCarryPost, $ConnWrite0Spike, $ConnOutBusy, $ConnSpike, $ConnProg, $ConnXfer] as $C) {
            $C->uploading = [];
            $C->pendingBuffer = '';
            $C->close();
         }

         // E4a: C2 priority — Tier 2 Stalled (Slowloris) evicted BEFORE Tier 3 Idle keep-alive!
         TCP_Server_CLI::$maxConnections = 2;
         Connections::sweep();
         [$ConnIdle] = $accept();
         $ConnIdle->started = time() - 30;
         $ConnIdle->used = time() - 30;
         $ConnIdle->writes = 2;
         $ExpiredWritesProp->setValue($ConnIdle, 2);

         [$ConnSlow] = $accept();
         $ConnSlow->started = time() - 5;
         $ConnSlow->writes = 0;
         $CarryStarted->setValue($ConnSlow, time() - 5);

         Connections::$Connections = [
            $ConnIdle->id => $ConnIdle,
            $ConnSlow->id => $ConnSlow,
         ];
         $e4Refusal = $Admit->invoke($Collection, $dial());
         $e4StalledBeforeIdle = $e4Refusal === null
            && $ConnSlow->status > Connections::STATUS_ESTABLISHED
            && $ConnIdle->status === Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // E4b: Tier 1 O(1) $Lingering evicted BEFORE Tier 2 Stalled!
         TCP_Server_CLI::$maxConnections = 2;
         Connections::sweep();
         [$ConnT2] = $accept();
         $ConnT2->started = time() - 10;
         $ConnT2->writes = 0;
         $CarryStarted->setValue($ConnT2, time() - 10);
         [$ConnT1] = $accept();
         Connections::$Connections = [$ConnT2->id => $ConnT2]; // 1/2 -> below ceiling so linger() enrolls
         $Linger->invoke($ConnT1);
         Connections::$Connections = [
            $ConnT2->id => $ConnT2,
            $ConnT1->id => $ConnT1,
         ];
         $e4Tier1BeforeTier2 = $Admit->invoke($Collection, $dial()) === null
            && $ConnT1->status > Connections::STATUS_ESTABLISHED
            && $ConnT2->status === Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // E4c: Tier 3 aged idle keep-alive reclaimed when no Tier 1/2 exists
         TCP_Server_CLI::$maxConnections = 1;
         Connections::sweep();
         [$ConnT3] = $accept();
         $ConnT3->started = time() - 10;
         $ConnT3->used = time() - 10;
         $ConnT3->writes = 2;
         $ExpiredWritesProp->setValue($ConnT3, 2);
         Connections::$Connections = [$ConnT3->id => $ConnT3];
         $e4Tier3Reclaimed = $Admit->invoke($Collection, $dial()) === null
            && $ConnT3->status > Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // E4d: R2-H3 — 130 idle keep-alives placed ahead of 1 stalled attacker at index 130
         //      STILL evicts the stalled attacker (never breaks at RECLAIM_SCAN=128 on Tier 3)
         $ScanConns = [];
         $IdleHead = [];
         for ($i = 0; $i < 130; $i++) {
            [$Ci] = $accept();
            $Ci->started = time() - 30;
            $Ci->used = time() - 30;
            $Ci->writes = 1;
            $ExpiredWritesProp->setValue($Ci, 1);
            $ScanConns[$Ci->id] = $Ci;
            $IdleHead[] = $Ci;
         }
         [$ConnTailStall] = $accept();
         $ConnTailStall->started = time() - 5;
         $ConnTailStall->writes = 0;
         $ScanConns[$ConnTailStall->id] = $ConnTailStall;
         TCP_Server_CLI::$maxConnections = count($ScanConns);
         Connections::sweep();
         Connections::$Connections = $ScanConns;
         $e4ScanStalledFirst = $Admit->invoke($Collection, $dial()) === null
            && $ConnTailStall->status > Connections::STATUS_ESTABLISHED
            && $IdleHead[0]->status === Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // E5: C2 + R2-H5 + R2-H6 — Persistently stalled write (real defer()), keep-alive
         //     slow-headers (writes=1 + carryStarted), AND Expect: 100-continue / keep-alive
         //     stalled POST body (`writes=1` + `reclaimableDecoder=true`) under `idle=0` reclaimed!
         TCP_Server_CLI::$maxConnections = 1;
         Connections::sweep();
         [$ConnStallW, $SockStallW] = $accept();
         $ConnStallW->started = time() - 10;
         $ConnStallW->writes = 1;
         $DeferMethod->invokeArgs($ConnStallW, [&$SockStallW, 'stalled']);
         $PendingSince->setValue($ConnStallW, time() - 3);
         Connections::$Connections = [$ConnStallW->id => $ConnStallW];
         $e5WriteReclaimed = $Admit->invoke($Collection, $dial()) === null
            && $ConnStallW->status > Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         Connections::sweep();
         [$ConnKaCarry] = $accept();
         $ConnKaCarry->started = time() - 10;
         $ConnKaCarry->writes = 1;
         $CarryStarted->setValue($ConnKaCarry, time() - 5);
         Connections::$Connections = [$ConnKaCarry->id => $ConnKaCarry];
         $e5KaCarryReclaimed = $Admit->invoke($Collection, $dial()) === null
            && $ConnKaCarry->status > Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // R2-H5 + R2-H6 + R3-H4: Expect: 100-continue (`writes=1` + real `Decoder_Waiting`) with `idle=0`
         // AND 1-byte/s RUDY slow-POST trickle MUST STILL be reclaimed by Tier 2(d) (< 4 KiB quantum)
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         Connections::sweep();
         [$ConnStallUp, $SockStallUp, $PeerStallUp] = $accept();
         $ConnStallUp->started = time() - 10;
         $ConnStallUp->writes = 1; // e.g., 100 Continue or prior keep-alive GET already written
         $writeReady($PeerStallUp, $SockStallUp, "POST /expect HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 100\r\n\r\n");
         $ConnStallUp->reading($SockStallUp);
         Connections::$Connections = [$ConnStallUp->id => $ConnStallUp];
         $ReadAtProp->setValue($ConnStallUp, time() - 3);
         // 1-byte RUDY trickle + sweep() MUST NOT refresh $readAt!
         $writeReady($PeerStallUp, $SockStallUp, 'x');
         $ConnStallUp->reading($SockStallUp);
         Connections::sweep();
         $e5UploadReclaimed = $ConnStallUp->due === 0
            && $ReclaimableProp->getValue($ConnStallUp) === $ConnStallUp->Decoder
            && $Admit->invoke($Collection, $dial()) === null
            && $ConnStallUp->status > Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // R3-H3: 1-byte slow-read trickle via transmit() MUST NOT refresh $pendingSince -> reclaimed!
         TCP_Server_CLI::$maxConnections = 1;
         Connections::sweep();
         [$ConnTrickleW, $SockTrickleW] = $accept();
         $ConnTrickleW->started = time() - 10;
         $ConnTrickleW->writes = 1;
         $DeferMethod->invokeArgs($ConnTrickleW, [&$SockTrickleW, 'slow-read-payload']);
         $PendingSince->setValue($ConnTrickleW, time() - 3);
         $AdvanceMethod = new ReflectionMethod(TCPPackages::class, 'advance');
         $AdvanceMethod->invoke($ConnTrickleW, 1); // 1 B trickle < 16 KiB quantum
         Connections::$Connections = [$ConnTrickleW->id => $ConnTrickleW];
         $e5WriteTrickleReclaimed = $Admit->invoke($Collection, $dial()) === null
            && $ConnTrickleW->status > Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }

         // R3-M6 / R2-H5: admit() under connectionIdleTimeout === 0 arms $Sweeper/$sweep,
         // AND sweep() syncs $expiredWrites on $due === 0 so answered idle peer becomes Tier 3 reclaimable
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$maxConnections = 1;
         Closure::bind(static function (): void {
            Connections::$Sweeper = null;
            Connections::$sweep = 0;
         }, null, Connections::class)();
         Connections::$Connections = [];
         $admitZeroIdle = $Admit->invoke($Collection, $dial());
         $e5ZeroIdleArmed = $admitZeroIdle === null
            && Closure::bind(static fn (): bool => Connections::$Sweeper === TCP_Server_CLI::$Event && Connections::$sweep > 0, null, Connections::class)();
         $ZeroIdleConn = reset(Connections::$Connections);
         $ZeroSock = $ZeroIdleConn->Socket;
         $ZeroIdleConn->writing($ZeroSock, null, 'ok');
         $ZeroIdleConn->writing($ZeroSock, null, 'ok');
         Connections::sweep();
         $ZeroIdleConn->used = time() - 5;
         $e5ZeroIdleTier3 = $ZeroIdleConn->due === 0
            && $ExpiredWritesProp->getValue($ZeroIdleConn) === 2
            && $Admit->invoke($Collection, $dial()) === null
            && $ZeroIdleConn->status > Connections::STATUS_ESTABLISHED;
         foreach (Connections::$Connections as $C) {
            $C->close();
         }
         TCP_Server_CLI::$connectionIdleTimeout = 60;

         // E6: H7 + R2-H1 + R3-M2 + R3-M3 — Per-IP refused peer at ceiling returns 'ip' (never 'capacity'),
         //     empty listening backlog & blacklisted burst in `connect()` NEVER evict $ConnInnocent
         //     and NEVER latch `$saturated = true` when `$admitted === false`!
         TCP_Server_CLI::$maxConnections = 1;
         TCP_Server_CLI::$maxConnectionsPerIP = 1;
         Connections::sweep();
         [$ConnInnocent] = $accept('127.0.0.1');
         $ConnInnocent->started = time() - 10;
         $ConnInnocent->writes = 0;
         Connections::$Connections = [$ConnInnocent->id => $ConnInnocent];
         Connections::$ipConnections = ['127.0.0.1' => 1];
         $ipRefBefore = Connections::$refused['ip'];
         $e6PerIPRefusal = $Admit->invoke($Collection, $dial());
         $e6Blocked = $e6PerIPRefusal === 'ip'
            && Connections::$refused['ip'] === $ipRefBefore + 1
            && $ConnInnocent->status === Connections::STATUS_ESTABLISHED;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         Connections::$ipConnections = [];

         // R2-H1: connect() reaching ceiling on $accepts=0 with empty backlog on $accepts=1
         //        AND connect() at ceiling with blacklisted peers MUST NOT evict $ConnInnocent or latch $saturated
         $ServerSockProp = new ReflectionProperty(TCP_Server_CLI::class, 'Socket');
         $ServerSockProp->setValue($Server, $Listener);
         stream_set_blocking($Listener, false);

         TCP_Server_CLI::$maxConnections = 2;
         Connections::sweep();
         Connections::$Connections = [$ConnInnocent->id => $ConnInnocent];
         $FillClient = stream_socket_client("tcp://{$address}", $c, $m, 2.0);
         if ($FillClient !== false) {
            $Sockets[] = $FillClient;
         }
         // $accepts=0 admits $FillClient (fills 2/2 ceiling); $accepts=1 hits empty backlog
         $r = [$Listener];
         $w = null;
         $e = null;
         @stream_select($r, $w, $e, 1, 0);
         $e6EmptyBacklog = $Collection->connect() === true
            && count(Connections::$Connections) === 2
            && $ConnInnocent->status === Connections::STATUS_ESTABLISHED;

         // Now at 2/2 ceiling, >= ACCEPTS blacklisted peers arrive (using subclass with ACCEPTS = 2)
         // -> refused without evicting $ConnInnocent or latching $saturated (R3-M3 revert check)
         $SmallBatch = new class($Server) extends Connections {
            protected const int ACCEPTS = 2;
         };
         // Re-seed $ConnInnocent + 1 filler because new Connections() resets static tables
         $setSaturated(false, false);
         Connections::$Connections = [
            $ConnInnocent->id => $ConnInnocent,
            $ConnA->id => $ConnA,
         ];
         Connections::$blacklist = ['127.0.0.1' => true];
         for ($b = 0; $b < 3; $b++) {
            $BlClient = stream_socket_client("tcp://{$address}", $c, $m, 2.0);
            if ($BlClient !== false) {
               $Sockets[] = $BlClient;
            }
         }
         $r = [$Listener];
         $w = null;
         $e = null;
         @stream_select($r, $w, $e, 1, 0);
         $e6ConnectRes = $SmallBatch->connect();
         // Verify static::ACCEPTS=2 actually stopped at 2/3 queued sockets (non-vacuous R3-M3 revert check)
         $leftover = 0;
         while (($Extra = @stream_socket_accept($Listener, 0)) !== false) {
            $leftover++;
            @fclose($Extra);
         }
         $e6BlacklistNoEvict = $e6ConnectRes === false
            && $leftover >= 1
            && $ConnInnocent->status === Connections::STATUS_ESTABLISHED
            && Closure::bind(static fn (): bool => Connections::$saturated === false, null, Connections::class)();
         Connections::$blacklist = [];
         $ServerSockProp->setValue($Server, null);
         foreach (Connections::$Connections as $C) {
            if ($C instanceof Connection && $C !== $ConnA) {
               $C->close();
            }
         }

         // E8: R4-M3 + R4-M4 — Tier 3 LRU ordering preserved even when $stalledExhaustedAt === $now,
         //     and new Connections() resets both $stalledExhaustedAt and $Selected.
         TCP_Server_CLI::$maxConnections = 2;
         Connections::sweep();
         [$ConnSeed] = $accept();
         Closure::bind(static function (Connection $C): void {
            Connections::$stalledExhaustedAt = time();
            Connections::$Selected = $C;
         }, null, Connections::class)($ConnSeed);
         $e8ResetOnConstruct = (static function () use ($Server): bool {
            new Connections($Server);

            return Closure::bind(
               static fn (): bool => Connections::$stalledExhaustedAt === 0 && Connections::$Selected === null,
               null,
               Connections::class
            )();
         })();
         $ConnSeed->close();
         $e8Tier3Lru = false;
         for ($attempt = 0; $attempt < 2; $attempt++) {
            Connections::sweep();
            [$ConnRecentIdle] = $accept();
            $ConnRecentIdle->started = time() - 60;
            $ConnRecentIdle->used = time() - 5;
            $ConnRecentIdle->writes = 2;
            $ExpiredWritesProp->setValue($ConnRecentIdle, 2);
            [$ConnOldestIdle] = $accept();
            $ConnOldestIdle->started = time() - 60;
            $ConnOldestIdle->used = time() - 50;
            $ConnOldestIdle->writes = 2;
            $ExpiredWritesProp->setValue($ConnOldestIdle, 2);
            Connections::$Connections = [
               $ConnRecentIdle->id => $ConnRecentIdle,
               $ConnOldestIdle->id => $ConnOldestIdle,
            ];
            $t0 = time();
            Closure::bind(static function () use ($t0): void {
               Connections::$stalledExhaustedAt = $t0;
            }, null, Connections::class)();
            $admitRes = $Admit->invoke($Collection, $dial());
            if (time() === $t0) {
               $e8Tier3Lru = $admitRes === null
                  && $ConnOldestIdle->status > Connections::STATUS_ESTABLISHED
                  && $ConnRecentIdle->status === Connections::STATUS_ESTABLISHED;
               foreach (Connections::$Connections as $C) {
                  $C->close();
               }
               break;
            }
            foreach (Connections::$Connections as $C) {
               $C->close();
            }
         }

         // E7: H11 — Subclass declaring `protected int $expiredWrites` and `public private(set) int $reads` compiles cleanly (PATCH BC)
         $SubPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($SubPair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         $Sockets[] = $SubPair[0];
         $Sockets[] = $SubPair[1];
         $SubConn = new class($SubPair[0], '127.0.0.1', 51999) extends Connection {
            public private(set) int $reads = 0;
            protected int $expiredWrites;
         };
         $e7SubclassBc = $SubConn instanceof Connection;
         $SubConn->close();

         yield new Assertion(
            description: 'All TCP-92 & H-HSC-16 invariants hold: sweep, 5s head deadline (including idle=0), pressure hysteresis/decay, upgrade/defer safety, reclaim priority & BC',
         )
            ->expect([
               'a_synced' => $aSynced,
               'a_closed_by_sweep' => $aClosedBySweep,
               'b1_stable' => $b1Stable,
               'b1_alive_before' => $b1AliveBefore,
               'b1_closed_by_sweep' => $b1ClosedBySweep,
               'b1_split_cleared' => $b1SplitCleared,
               'b2_armed_zero_idle' => $b2ArmedZeroIdle,
               'b2_closed_zero_idle' => $b2ClosedZeroIdle,
               'b2_crlf_rejected' => $b2CrlfRejected,
               'b2_h2_short_reaped' => $b2H2ShortReaped,
               'b2_h2_frag_cleared' => $b2H2FragCleared,
               'b3_rejected_cleared' => $b3Cleared,
               'b4_custom_no_deadline' => $b4NoDeadline,
               'b4_custom_alive_at10' => $b4AliveAt10,
               'c_low' => $cLow,
               'c_high' => $cHigh,
               'c_mid' => $cMid,
               'c_held_by_sat' => $cHeldBySat,
               'c_still_sat1' => $cStillSat1,
               'c_decayed_sat2' => $cDecayedSat2,
               'c_primed_clean' => $cPrimedClean,
               'c_pressured_11' => $cPressured11,
               'c_pressured_10' => $cPressured10,
               'c_handled_upgrade_ok' => $cHandledUpgradeOk,
               'c_cancelled_upgrade_closed' => $cCancelledUpgradeClosed,
               'c_cache_clean' => $cCacheClean,
               'c_deferred_closed' => $cDeferredClosed,
               'c_deferred_err_closed' => $cDeferredErrClosed,
               'c_throttle_bound' => $cThrottleBound,
               'd_linger_preserved' => $dLingerPreserved,
               'd_linger_closed_at_ceiling' => $dLingerClosedAtCeiling,
               'e1_refusal' => $e1Refusal,
               'e1_alive' => $e1Alive,
               'e1_neg_cache' => $e1Cached,
               'e2_refusal' => $e2Refusal,
               'e2_alive' => $e2Alive,
               'e3_all_spared' => $e3AllSpared,
               'e4_stalled_before_idle' => $e4StalledBeforeIdle,
               'e4_tier1_before_tier2' => $e4Tier1BeforeTier2,
               'e4_tier3_reclaimed' => $e4Tier3Reclaimed,
               'e4_scan_stalled_first' => $e4ScanStalledFirst,
               'e5_write_reclaimed' => $e5WriteReclaimed,
               'e5_write_trickle_reclaimed' => $e5WriteTrickleReclaimed,
               'e5_ka_carry_reclaimed' => $e5KaCarryReclaimed,
               'e5_upload_reclaimed' => $e5UploadReclaimed,
               'e5_zero_idle_armed' => $e5ZeroIdleArmed,
               'e5_zero_idle_tier3' => $e5ZeroIdleTier3,
               'e6_per_ip_no_evict' => $e6Blocked,
               'e6_empty_backlog_no_evict' => $e6EmptyBacklog,
               'e6_blacklist_no_evict' => $e6BlacklistNoEvict,
               'e7_subclass_bc' => $e7SubclassBc,
               'e8_reset_on_construct' => $e8ResetOnConstruct,
               'e8_tier3_lru' => $e8Tier3Lru,
            ])
            ->to->be([
               'a_synced' => true,
               'a_closed_by_sweep' => true,
               'b1_stable' => true,
               'b1_alive_before' => true,
               'b1_closed_by_sweep' => true,
               'b1_split_cleared' => true,
               'b2_armed_zero_idle' => true,
               'b2_closed_zero_idle' => true,
               'b2_crlf_rejected' => true,
               'b2_h2_short_reaped' => true,
               'b2_h2_frag_cleared' => true,
               'b3_rejected_cleared' => true,
               'b4_custom_no_deadline' => true,
               'b4_custom_alive_at10' => true,
               'c_low' => false,
               'c_high' => true,
               'c_mid' => true,
               'c_held_by_sat' => true,
               'c_still_sat1' => true,
               'c_decayed_sat2' => false,
               'c_primed_clean' => true,
               'c_pressured_11' => true,
               'c_pressured_10' => true,
               'c_handled_upgrade_ok' => true,
               'c_cancelled_upgrade_closed' => true,
               'c_cache_clean' => true,
               'c_deferred_closed' => true,
               'c_deferred_err_closed' => true,
               'c_throttle_bound' => true,
               'd_linger_preserved' => true,
               'd_linger_closed_at_ceiling' => true,
               'e1_refusal' => 'capacity',
               'e1_alive' => true,
               'e1_neg_cache' => true,
               'e2_refusal' => 'capacity',
               'e2_alive' => true,
               'e3_all_spared' => true,
               'e4_stalled_before_idle' => true,
               'e4_tier1_before_tier2' => true,
               'e4_tier3_reclaimed' => true,
               'e4_scan_stalled_first' => true,
               'e5_write_reclaimed' => true,
               'e5_write_trickle_reclaimed' => true,
               'e5_ka_carry_reclaimed' => true,
               'e5_upload_reclaimed' => true,
               'e5_zero_idle_armed' => true,
               'e5_zero_idle_tier3' => true,
               'e6_per_ip_no_evict' => true,
               'e6_empty_backlog_no_evict' => true,
               'e6_blacklist_no_evict' => true,
               'e7_subclass_bc' => true,
               'e8_reset_on_construct' => true,
               'e8_tier3_lru' => true,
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
         if (is_resource($Listener)) {
            @fclose($Listener);
         }
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConns;
         Connections::$blacklist = $oldBlacklist;
         Connections::$pendingHandshakes = $oldPendingCount;
         Connections::$refused = $oldRefused;
         Connections::$errors = $oldErrors;
         Closure::bind(static function (): void {
            Connections::$Supervised = [];
            Connections::$Carrying = [];
            Connections::$Lingering = [];
            Connections::$Sweeper = null;
            Connections::$sweep = 0;
            Connections::$pressured = false;
            Connections::$saturated = false;
            Connections::$saturatedRecently = false;
            Connections::$reclaimExhaustedAt = 0;
            Connections::$stalledExhaustedAt = 0;
            Connections::$Selected = null;
         }, null, Connections::class)();
         Timer::del();
         Cache::flush();
         Emitter::$Instance = $OldEmitter;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxConnections = $oldMax;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxConnectionsPerIP = $oldPerIP;
         TCP_Server_CLI::$maxPendingHandshakes = $oldPendingHS;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Application = $OldApplication;
         HTTP_Server_CLI::$enableHTTP2 = $oldEnableH2;
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         $Scopes->setValue(null, $savedScopes);
      }
   }),
);
