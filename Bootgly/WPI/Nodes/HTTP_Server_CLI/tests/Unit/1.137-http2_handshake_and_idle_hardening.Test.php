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


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function is_resource;
use function max;
use function ord;
use function pack;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function strpos;
use function substr;
use function time;
use function unpack;
use Closure;
use Fiber;
use Generator;
use LogicException;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use const Bootgly\WPI;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Exchange;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * H-HSC-18 — `Decoder_HTTP2`:
 * - Enforces a 5 s handshake deadline (preface + initial client SETTINGS) on
 *   both TLS-ALPN `h2` (even with 0 bytes received) and cleartext `h2c`,
 *   including when `connectionIdleTimeout === 0`;
 * - Stops zero-stream and post-stream idle `PING`/`SETTINGS` traffic from
 *   indefinitely extending idle expiration or bypassing Tier 2(d) capacity
 *   reclamation (including >4 KiB ignored-frame `readBytes` tricks), while
 *   sparing connections with active open streams;
 * - Caps idle non-ACK `PING`/`SETTINGS` floods (64/10 s) and per-block empty
 *   `CONTINUATION` floods (64 frames) with `GOAWAY(ENHANCE_YOUR_CALM)`.
 */
return new Test(
   description: 'H-HSC-18: Decoder_HTTP2 enforces handshake/zero-stream idle deadlines, Tier 2(d) reclaimability, and idle control/CONTINUATION flood caps',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldSinks = Logger::$Sinks;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldWriteWall = TCP_Server_CLI::$maxWriteWallTime;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $oldMaxReqs = TCP_Server_CLI::$maxRequests;
      $oldJitter = TCP_Server_CLI::$jitter;
      $oldMaxMem = TCP_Server_CLI::$maxMemory;
      $oldCollectors = TCP_Server_CLI::$collectors;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldProtocols = TCP_Server_CLI::$Protocols;
      $oldConnections = Connections::$Connections;
      $oldIpConns = Connections::$ipConnections;
      $oldBlacklist = Connections::$blacklist;
      $oldPendingHS = Connections::$pendingHandshakes;
      $oldRefused = Connections::$refused;
      $oldErrors = Connections::$errors;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldHealth = HTTP_Server_CLI::$health;
      $oldMetrics = HTTP_Server_CLI::$metrics;
      $OldAccess = HTTP_Server_CLI::$Access;
      $OldCensus = HTTP_Server_CLI::$Census;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldAllowedHosts = Request::$allowedHosts;
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');

      $Pairs = [];
      $Conns = [];

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         $Server = new HTTP_Server_CLI(Modes::Test);
         $Server->configure(new Configs(
            host: '127.0.0.1',
            port: 0,
            workers: 1,
            secure: ['alpn_protocols' => 'h2,http/1.1'],
            enableHTTP2: true
         ));
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         $Connections = new Connections($Server);
         TCP_Server_CLI::$Event = new Select($Connections);
         Connections::$Connections = [];
         $SweepProp->setValue(null, 0);
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         Request::$allowedHosts = [];
         SAPI::$Handler = static fn (Request $Request, Response $Response): Response => $Response(body: 'ok');

         $Expire = new ReflectionMethod(Decoder_HTTP2::class, 'expire');
         $HandshakeProp = new ReflectionProperty(Decoder_HTTP2::class, 'handshakeDeadline');
         $IdleProp = new ReflectionProperty(Decoder_HTTP2::class, 'idleDeadline');
         $StreamAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'streamAtSec');
         $ConnectedAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'connectedAt');
         $TimerProp = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
         $OutDeadlinesProp = new ReflectionProperty(Decoder_HTTP2::class, 'outputDeadlines');
         $ReadReclaim = Closure::bind(
            static fn (Connection $C): array => [
               'decoder' => $C->ReclaimableDecoder,
               'reclaimIdle' => $C->reclaimIdle,
               'readAt' => $C->readAt,
               'readAtNS' => $C->readAtNS,
               'readBytes' => $C->readBytes,
               'expiredReadBytes' => $C->expiredReadBytes,
            ],
            null,
            Packages::class
         );
         $BackdateReadAt = Closure::bind(
            static function (Connection $C, int $ts): void {
               $C->readAt = $ts;
               $C->readAtNS = (int) hrtime(true) - 10_000_000_000;
            },
            null,
            Packages::class
         );
         $Probe = Closure::bind(
            static fn (): Closure => Connection::probe(),
            null,
            Connection::class
         )();

         $readGoaway = static function ($Peer): null|int {
            $wire = '';
            while (($chunk = @fread($Peer, 65536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            $off = 0;
            $len = strlen($wire);
            while ($len - $off >= 9) {
               $size = (ord($wire[$off]) << 16) | (ord($wire[$off + 1]) << 8) | ord($wire[$off + 2]);
               if ($len - $off < 9 + $size) {
                  break;
               }
               $type = ord($wire[$off + 3]);
               if ($type === HTTP2::FRAME_GOAWAY && $size >= 8) {
                  $u = unpack('Nlast/Nerr', $wire, $off + 9);
                  if ($u !== false) {
                     return (int) $u['err'];
                  }
               }
               $off += 9 + $size;
            }

            return null;
         };

         $make = static function () use (&$Pairs, &$Conns): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Pairs[] = $Pair;
            $Conn = new Connection($Pair[0], '127.0.0.1', 53040 + count($Conns));
            $Conns[] = $Conn;

            return [$Conn, $Pair[0], $Pair[1]];
         };

         // @ A) Real TLS-ALPN `HTTP_Server_CLI::$Protocols['h2']` installer on a silent peer
         //   (0 bytes sent) with idle timeout disabled: arms 5 s handshake timer, is Tier 2(d)
         //   reclaimable, and expires PROTOCOL_ERROR.
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         [$ConnA, , $PeerA] = $make();
         $h2Installer = TCP_Server_CLI::$Protocols['h2'] ?? null;
         $aHasInstaller = $h2Installer instanceof Closure;
         if ($aHasInstaller) {
            $h2Installer($ConnA);
         }
         $DecA = $ConnA->Decoder;

         $aTimerArmed = $DecA instanceof Decoder_HTTP2
            && $TimerProp->getValue($DecA) > 0
            && $HandshakeProp->getValue($DecA) > 0;
         $aMeta = $ReadReclaim($ConnA);
         $BackdateReadAt($ConnA, time() - 3);
         $aProbeScore = $Probe($ConnA, time(), (int) hrtime(true), 2);
         // Advance handshake deadline into the past and fire expire()
         $aExpired = false;
         if ($DecA instanceof Decoder_HTTP2) {
            $HandshakeProp->setValue($DecA, (int) hrtime(true) - 1);
            $aExpired = $Expire->invoke($DecA);
         }
         $aGoaway = $readGoaway($PeerA);

         yield new Assertion(description: 'A) Real ALPN h2 installer arms 5 s handshake timer (even idleTimeout=0), is Tier 2(d) reclaimable, expires PROTOCOL_ERROR')
            ->expect(
               $aHasInstaller
               && $aTimerArmed
               && $aMeta['decoder'] === $DecA
               && $aMeta['reclaimIdle'] === false
               && $aProbeScore < 0
               && $aExpired === true
               && $ConnA->rejected === true
               && $aGoaway === Errors::Protocol->value
            )
            ->to->be(true)
            ->assert();

         // @ B) Cleartext h2c preface without initial SETTINGS:
         //   arms 5 s handshake timer + Tier 2(d), expires PROTOCOL_ERROR; sending SETTINGS settles it.
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         [$ConnB, $SockB, $PeerB] = $make();
         fwrite($PeerB, HTTP2::PREFACE);
         $ConnB->reading($SockB);
         $DecB = $ConnB->Decoder;
         $bArmed = $DecB instanceof Decoder_HTTP2
            && $DecB->settled === false
            && $HandshakeProp->getValue($DecB) > 0
            && $TimerProp->getValue($DecB) > 0
            && $ReadReclaim($ConnB)['decoder'] === $DecB;
         // Send initial client SETTINGS: clears handshakeDeadline, arms zero-stream idleDeadline
         fwrite($PeerB, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnB->reading($SockB);
         $bSettled = $DecB instanceof Decoder_HTTP2
            && $DecB->settled === true
            && $HandshakeProp->getValue($DecB) === 0
            && $IdleProp->getValue($DecB) > 0
            && $ReadReclaim($ConnB)['decoder'] === $DecB;

         yield new Assertion(description: 'B) h2c preface-only arms handshake deadline; client SETTINGS transitions to zero-stream idle deadline')
            ->expect($bArmed && $bSettled)
            ->to->be(true)
            ->assert();

         // @ C) Zero-stream PING-hoard + >4 KiB unknown-frame readBytes bypass attempt:
         //   PING does NOT extend idleDeadline; >4 KiB unknown frames do NOT refresh readAt;
         //   idleDeadline fires GOAWAY(NO_ERROR).
         $cInitialIdle = $IdleProp->getValue($DecB);
         $BackdateReadAt($ConnB, time() - 3);
         $cReadAtBefore = $ReadReclaim($ConnB)['readAt'];
         // Send PING + 5 KiB unknown frame type 0xbb (exceeds 4 KiB READ_PROGRESS_QUANTUM)
         fwrite(
            $PeerB,
            Frame::pack(HTTP2::FRAME_PING, 0, 0, 'keepaliv')
            . pack('NcN', (5000 << 8) | 0xbb, 0, 0) . str_repeat('X', 5000)
         );
         $ConnB->reading($SockB);
         // Simulate 1 s inspect() tick: must NOT advance readAt because sync() updated expiredReadBytes
         $ConnB->inspect(time());
         $cMetaAfter = $ReadReclaim($ConnB);
         $cIdleUnchanged = $IdleProp->getValue($DecB) === $cInitialIdle;
         $cStillReclaimable = $Probe($ConnB, time(), (int) hrtime(true), 2) < 0;
         // Expire zero-stream idle deadline
         $IdleProp->setValue($DecB, (int) hrtime(true) - 1);
         $cExpired = $Expire->invoke($DecB);
         $cGoaway = $readGoaway($PeerB);

         yield new Assertion(description: 'C) Zero-stream PING & 5 KiB junk frames cannot refresh idleDeadline or readAt; expires NO_ERROR')
            ->expect(
               $cIdleUnchanged
               && $cMetaAfter['readAt'] === $cReadAtBefore
               && $cMetaAfter['expiredReadBytes'] === $cMetaAfter['readBytes']
               && $cStillReclaimable
               && $cExpired === true
               && $cGoaway === Errors::None->value
            )
            ->to->be(true)
            ->assert();

         // @ D) Idle PING flood (> 64 non-ACK PINGs in 10 s with opened=0) → GOAWAY(ENHANCE_YOUR_CALM)
         [$ConnD, $SockD, $PeerD] = $make();
         $DecD = new Decoder_HTTP2;
         $ConnD->Decoder = $DecD;
         $ConnD->decoded = $DecD;
         $dWire = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . str_repeat(Frame::pack(HTTP2::FRAME_PING, 0, 0, 'flood123'), 65);
         $dState = $DecD->decode($ConnD, $dWire, strlen($dWire));
         $dGoaway = $readGoaway($PeerD);

         yield new Assertion(description: 'D) 65 idle non-ACK PING frames in one window fail with ENHANCE_YOUR_CALM')
            ->expect($dState === States::Rejected && $dGoaway === Errors::EnhanceYourCalm->value)
            ->to->be(true)
            ->assert();

         // @ E) H-HSC-20 + R4-H2 + R4-M1 + R4-H1 + R4-M2:
         //   - Incomplete POST body with 1-byte DATA trickle stays Tier 2(d) reclaimable (< 0),
         //     while >= 4 KiB real DATA upload refreshes readAt and spares it;
         //   - Completing the stream dispatches & clears idleDeadline, and Encoder_HTTP2 parks
         //     the silent post-stream keep-alive at Tier 3 (> 0, never preempting Tier 2);
         //   - Active outbound `pendingBuffer !== ''` spares probe() (R4-H1) and expire() (R4-M2).
         [$ConnE, $SockE, $PeerE] = $make();
         $postHeaders = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            1,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/upload'],
               [':authority', 'localhost'],
               ['content-length', '4100'],
            ])
         );
         fwrite($PeerE, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postHeaders);
         $ConnE->reading($SockE);
         $DecE = $ConnE->Decoder;
         $BackdateReadAt($ConnE, time() - 5);
         // 1-byte DATA trickle does NOT refresh readAt -> still Tier 2(d) (< 0)
         fwrite($PeerE, Frame::pack(HTTP2::FRAME_DATA, 0, 1, 'x'));
         $ConnE->reading($SockE);
         $ConnE->inspect(time());
         $eStalledBodyReclaimable = $DecE instanceof Decoder_HTTP2
            && $DecE->opened === 1
            && $ReadReclaim($ConnE)['decoder'] === $DecE
            && $ReadReclaim($ConnE)['reclaimIdle'] === false
            && $Probe($ConnE, time(), (int) hrtime(true), 2) < 0;

         // Real 4,096 B DATA upload split across two 2,048 B reads refreshes readAt explicitly -> spared!
         $tBeforeData = time();
         fwrite($PeerE, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('U', 2048)));
         $ConnE->reading($SockE);
         fwrite($PeerE, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('U', 2048)));
         $ConnE->reading($SockE);
         $eActiveUploadSpared = $ReadReclaim($ConnE)['readAt'] >= $tBeforeData
            && $Probe($ConnE, time(), (int) hrtime(true), 2) === 0;

         // Complete stream 1 (remaining 3 bytes + END_STREAM) → dispatches, responds, parks at Tier 3 (> 0)
         fwrite($PeerE, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'end'));
         $ConnE->reading($SockE);
         $eClosedStream = $DecE instanceof Decoder_HTTP2
            && $DecE->opened === 0
            && $IdleProp->getValue($DecE) === 0;
         $BackdateReadAt($ConnE, time() - 5);
         $eSilentPostStreamTier3 = $DecE instanceof Decoder_HTTP2
            && $ReadReclaim($ConnE)['decoder'] === $DecE
            && $ReadReclaim($ConnE)['reclaimIdle'] === true
            && $Probe($ConnE, time(), (int) hrtime(true), 2) > 0;

         // R5-L2: resume() after a deferred single-batch TCP drain refreshes Tier 3 grace
         $tBeforeResume = time();
         if ($DecE instanceof Decoder_HTTP2) {
            $DecE->resume();
         }
         $eResumeRefreshed = $ReadReclaim($ConnE)['readAt'] >= $tBeforeResume
            && $Probe($ConnE, time(), (int) hrtime(true), 2) === 0;
         $BackdateReadAt($ConnE, time() - 5);

         // R4-H1 + R4-M2: active pendingBuffer spares probe(), guard(), and zero-stream expire()
         $fillE = str_repeat('E', 65536);
         for ($k = 0; $k < 64; $k++) {
            $wE = @fwrite($SockE, $fillE);
            if ($wE === false || $wE === 0) {
               break;
            }
         }
         $ConnE->pendingBuffer = 'draining-response-frames';
         $ConnE->writeRegistered = true;
         $eOutboundSparesProbe = $Probe($ConnE, time(), (int) hrtime(true), 2) === 0;
         fwrite($PeerE, Frame::pack(HTTP2::FRAME_PING, 0, 0, 'pendping'));
         $ConnE->reading($SockE);
         $eOutboundSparesGuard = $DecE instanceof Decoder_HTTP2
            && $ConnE->pendingBuffer !== ''
            && $IdleProp->getValue($DecE) === 0;
         $IdleProp->setValue($DecE, (int) hrtime(true) - 1);
         $eOutboundSparesExpire = $Expire->invoke($DecE) === false
            && $ConnE->rejected === false
            && $IdleProp->getValue($DecE) === 0;
         while (($dE = @fread($PeerE, 65536)) !== false && $dE !== '') {
         }
         $ConnE->pendingBuffer = '';
         $ConnE->writeRegistered = false;

         // Follow-up PING with opened=0 re-arms idleDeadline while keeping Tier 3 idle status
         fwrite($PeerE, Frame::pack(HTTP2::FRAME_PING, 0, 0, 'after-s1'));
         $ConnE->reading($SockE);
         $ePostPingArmed = $DecE instanceof Decoder_HTTP2
            && $IdleProp->getValue($DecE) > 0
            && $ReadReclaim($ConnE)['decoder'] === $DecE
            && $ReadReclaim($ConnE)['reclaimIdle'] === true;

         yield new Assertion(description: 'E) Stalled POST is Tier 2(d), 2x2 KiB DATA spares it, completed keep-alive parks at Tier 3, resume refreshes grace, and active pendingBuffer spares probe/guard/expire')
            ->expect(
               $eStalledBodyReclaimable
               && $eActiveUploadSpared
               && $eClosedStream
               && $eSilentPostStreamTier3
               && $eResumeRefreshed
               && $eOutboundSparesProbe
               && $eOutboundSparesGuard
               && $eOutboundSparesExpire
               && $ePostPingArmed
            )
            ->to->be(true)
            ->assert();

         // @ F) Empty CONTINUATION flood (> 64 frames in one block) → GOAWAY(ENHANCE_YOUR_CALM)
         [$ConnF, , $PeerF] = $make();
         $DecF = new Decoder_HTTP2;
         $ConnF->Decoder = $DecF;
         $ConnF->decoded = $DecF;
         $fWire = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . Frame::pack(HTTP2::FRAME_HEADERS, 0, 1, '')
            . str_repeat(Frame::pack(HTTP2::FRAME_CONTINUATION, 0, 1, ''), 65);
         $fState = $DecF->decode($ConnF, $fWire, strlen($fWire));
         $fGoaway = $readGoaway($PeerF);

         yield new Assertion(description: 'F) 65 empty CONTINUATION frames fail with ENHANCE_YOUR_CALM')
            ->expect($fState === States::Rejected && $fGoaway === Errors::EnhanceYourCalm->value)
            ->to->be(true)
            ->assert();

         // @ G) R4-H4: `HEADERS(no END_STREAM) + RST_STREAM + PING` cannot clear idleDeadline
         //   or refresh readAt, AND 65 PINGs while a stream is open still fail ENHANCE_YOUR_CALM.
         [$ConnG, $SockG, $PeerG] = $make();
         fwrite($PeerG, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnG->reading($SockG);
         $DecG = $ConnG->Decoder;
         $gIdleBefore = $DecG instanceof Decoder_HTTP2 ? $IdleProp->getValue($DecG) : 0;
         $gOld = time() - 5;
         if ($DecG instanceof Decoder_HTTP2) {
            $ConnectedAtProp->setValue($DecG, $gOld);
         }
         $BackdateReadAt($ConnG, $gOld);
         $gReadAtBefore = $ReadReclaim($ConnG)['readAt'];
         fwrite(
            $PeerG,
            $postHeaders
            . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'bypass01')
         );
         $ConnG->reading($SockG);
         $gSnap = $DecG instanceof Decoder_HTTP2
            ? max(0, time() - $StreamAtProp->getValue($DecG)) * 1_000_000_000
            : 0;
         $gBypassBlocked = $DecG instanceof Decoder_HTTP2
            && $IdleProp->getValue($DecG) > 0
            && $IdleProp->getValue($DecG) >= $gIdleBefore - $gSnap
            && $IdleProp->getValue($DecG) <= $gIdleBefore
            && $ReadReclaim($ConnG)['readAt'] === $gReadAtBefore
            && $ReadReclaim($ConnG)['reclaimIdle'] === false
            && $Probe($ConnG, time(), (int) hrtime(true), 2) < 0;

         [$ConnG2, , $PeerG2] = $make();
         $DecG2 = new Decoder_HTTP2;
         $ConnG2->Decoder = $DecG2;
         $ConnG2->decoded = $DecG2;
         $g2Wire = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . $postHeaders
            . str_repeat(Frame::pack(HTTP2::FRAME_PING, 0, 0, 'openping'), 65);
         $g2State = $DecG2->decode($ConnG2, $g2Wire, strlen($g2Wire));
         $g2Goaway = $readGoaway($PeerG2);

         // Open-stream SETTINGS flood (> 64 non-ACK SETTINGS) also fails ENHANCE_YOUR_CALM
         [$ConnG3, , $PeerG3] = $make();
         $DecG3 = new Decoder_HTTP2;
         $ConnG3->Decoder = $DecG3;
         $ConnG3->decoded = $DecG3;
         $g3Wire = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . $postHeaders
            . str_repeat(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''), 65);
         $g3State = $DecG3->decode($ConnG3, $g3Wire, strlen($g3Wire));
         $g3Goaway = $readGoaway($PeerG3);

         // R5-H2 + R5-L1: post-dispatch HEADERS+RST_STREAM and CL-mismatch reset() restore historical
         // streamAtSec with readAtNS === 0 (cannot refresh 2 s grace window!)
         [$ConnG4, $SockG4, $PeerG4] = $make();
         $getHttp = Frame::pack(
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
         fwrite($PeerG4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnG4->reading($SockG4);
         $DecG4 = $ConnG4->Decoder;
         $pastTs = time() - 2;
         if ($DecG4 instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecG4, $pastTs);
         }
         $BackdateReadAt($ConnG4, $pastTs);
         // Oscillate HEADERS(POST, s=3) + RST_STREAM(3) + CL-mismatch HEADERS(s=5, END_STREAM, cl=5)
         $post3 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            3,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         $badCl5 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            5,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
               ['content-length', '5'],
            ])
         );
         fwrite(
            $PeerG4,
            $post3
            . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
            . $badCl5
         );
         $ConnG4->reading($SockG4);
         $g4Meta = $ReadReclaim($ConnG4);
         $g4PostDispatchBlocked = $DecG4 instanceof Decoder_HTTP2
            && $g4Meta['readAt'] === $pastTs
            && $g4Meta['readAtNS'] === 0
            && $g4Meta['reclaimIdle'] === false
            && $Probe($ConnG4, time(), (int) hrtime(true), 2) < 0;

         yield new Assertion(description: 'G) Pre/post-dispatch HEADERS+RST/CL-mismatch cannot refresh readAt/idleDeadline, and 65 open-stream PING or SETTINGS fail ENHANCE_YOUR_CALM')
            ->expect(
               $gBypassBlocked
               && $g2State === States::Rejected
               && $g2Goaway === Errors::EnhanceYourCalm->value
               && $g3State === States::Rejected
               && $g3Goaway === Errors::EnhanceYourCalm->value
               && $g4PostDispatchBlocked
            )
            ->to->be(true)
            ->assert();

         // @ H) H-HSC-21: 65 malformed PRIORITY frames (server-emitted RST_STREAM amplification)
         //   hit rapid-reset churn cap and fail with GOAWAY(ENHANCE_YOUR_CALM).
         [$ConnH, , $PeerH] = $make();
         $DecH = new Decoder_HTTP2;
         $ConnH->Decoder = $DecH;
         $ConnH->decoded = $DecH;
         $badPriority = Frame::pack(HTTP2::FRAME_PRIORITY, 0, 1, '1234'); // length 4 != 5 -> FRAME_SIZE_ERROR RST_STREAM
         $hWire = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . str_repeat($badPriority, 65);
         $hState = $DecH->decode($ConnH, $hWire, strlen($hWire));
         $hGoaway = $readGoaway($PeerH);

         yield new Assertion(description: 'H) 65 malformed PRIORITY frames hit server RST_STREAM churn cap with ENHANCE_YOUR_CALM')
            ->expect($hState === States::Rejected && $hGoaway === Errors::EnhanceYourCalm->value)
            ->to->be(true)
            ->assert();

         // @ I) R4-L1: TLS-ALPN h2 with idleTimeout=0 receiving single-packet PREFACE+SETTINGS+GET
         //   cancels the stale 5 s handshake timer cleanly (`timer === 0`).
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         [$ConnI, $SockI, $PeerI] = $make();
         $ConnI->encrypted = true;
         if ($h2Installer instanceof Closure) {
            $h2Installer($ConnI);
         }
         $DecI = $ConnI->Decoder;
         $iArmedBefore = $DecI instanceof Decoder_HTTP2 && $TimerProp->getValue($DecI) > 0;
         $getHttps = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'https'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         fwrite($PeerI, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttps);
         $ConnI->reading($SockI);
         $iTimerCleared = $iArmedBefore
            && $DecI instanceof Decoder_HTTP2
            && $TimerProp->getValue($DecI) === 0
            && $HandshakeProp->getValue($DecI) === 0;

         yield new Assertion(description: 'I) Single-packet TLS-ALPN PREFACE+SETTINGS+GET under idleTimeout=0 cancels stale handshake timer')
            ->expect($iTimerCleared)
            ->to->be(true)
            ->assert();

         // @ J) R5-H1: Peer GOAWAY(NO_ERROR) must NOT block park() — both completed
         //   opened=0 and remaining incomplete stream (opened=1) stay reclaimable.
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         [$ConnJ, $SockJ, $PeerJ] = $make();
         $postJ1 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            1,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         $postJ3 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            3,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         fwrite(
            $PeerJ,
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . $postJ1
            . $postJ3
            . Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 0, Errors::None->value))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, '')
         );
         $ConnJ->reading($SockJ);
         $DecJ = $ConnJ->Decoder;
         $BackdateReadAt($ConnJ, time() - 5);
         $jGoawayReclaimable = $DecJ instanceof Decoder_HTTP2
            && $DecJ->closing === true
            && $DecJ->opened === 1
            && $ReadReclaim($ConnJ)['decoder'] === $DecJ
            && $ReadReclaim($ConnJ)['reclaimIdle'] === false
            && $Probe($ConnJ, time(), (int) hrtime(true), 2) < 0;

         // J2 (R6-L4 / R7-M5): peer GOAWAY(NO_ERROR) BEFORE END_STREAM (so closing === true
         // when stream 1 completes and invokes park(true) with opened === 0) parks Tier 3 idle
         [$ConnJ0, $SockJ0, $PeerJ0] = $make();
         fwrite(
            $PeerJ0,
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . $postJ1
            . Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 1, Errors::None->value))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, '')
         );
         $ConnJ0->reading($SockJ0);
         $DecJ0 = $ConnJ0->Decoder;
         $jGoawayIdle = $DecJ0 instanceof Decoder_HTTP2
            && $DecJ0->closing === true
            && $DecJ0->opened === 0
            && $ReadReclaim($ConnJ0)['decoder'] === $DecJ0
            && $ReadReclaim($ConnJ0)['reclaimIdle'] === true;

         yield new Assertion(description: 'J) Peer GOAWAY(NO_ERROR) does not bypass park() or Tier 2(d)/Tier 3 reclamation')
            ->expect($jGoawayReclaimable && $jGoawayIdle)
            ->to->be(true)
            ->assert();

         // @ K) H-HSC-23: 65 decoder-internal deny(501) TRACE frames hit refuse() churn cap
         //   with GOAWAY(ENHANCE_YOUR_CALM) instead of amplifying unbounded 501 HEADERS.
         [$ConnK, , $PeerK] = $make();
         $DecK = new Decoder_HTTP2;
         $ConnK->Decoder = $DecK;
         $ConnK->decoded = $DecK;
         $traceBlock = HPACK::encode([
            [':method', 'TRACE'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'localhost'],
         ]);
         $kWire = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         for ($s = 1; $s <= 129; $s += 2) {
            $kWire .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $s, $traceBlock);
         }
         $kState = $DecK->decode($ConnK, $kWire, strlen($kWire));
         $kGoaway = $readGoaway($PeerK);

         yield new Assertion(description: 'K) 65 TRACE (501) deny() frames hit refuse() churn cap with ENHANCE_YOUR_CALM')
            ->expect($kState === States::Rejected && $kGoaway === Errors::EnhanceYourCalm->value)
            ->to->be(true)
            ->assert();

         // @ L) H-HSC-24 + H-HSC-25 + SSE::park():
         //   - Zero-window (INITIAL_WINDOW_SIZE=0) GET arms output-stall timer in watch(),
         //     is Tier 2(d) reclaimable even if another GET arrives while stalled, and
         //     expires via expire() when silent;
         //   - 1,000 stream-0 WINDOW_UPDATE(1) frames in one read behind 10 open streams
         //     coalesce pump() to 1 call;
         //   - HTTP/2 SSE close() / abort() re-arm park() reclaimability.
         TCP_Server_CLI::$maxWriteWallTime = 2;
         [$ConnL, $SockL, $PeerL] = $make();
         $zeroWin = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 0));
         fwrite($PeerL, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnL->reading($SockL);
         $DecL = $ConnL->Decoder;
         $lParkedTimer = $DecL instanceof Decoder_HTTP2
            && $DecL->opened === 1
            && $OutDeadlinesProp->getValue($DecL) !== []
            && $TimerProp->getValue($DecL) > 0
            && $ReadReclaim($ConnL)['decoder'] === $DecL
            && $ReadReclaim($ConnL)['reclaimIdle'] === false;
         $BackdateReadAt($ConnL, time() - 5);
         // Backdate stalledSince too and send a 2nd zero-window GET (stream 3): must NOT reset readAt
         $StalledSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'stalledSince');
         if ($DecL instanceof Decoder_HTTP2) {
            $StalledSinceProp->setValue($DecL, time() - 5);
         }
         $getHttp3 = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            3,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         fwrite($PeerL, $getHttp3);
         $ConnL->reading($SockL);
         $lZeroWinReclaim = $Probe($ConnL, time(), (int) hrtime(true), 2) < 0;
         // Backdate Stream::$drained and verify silent expire() resets stalled streams & cleans outputDeadlines
         if ($DecL instanceof Decoder_HTTP2) {
            foreach ($DecL->Streams as $St) {
               $St->drained = time() - 10;
            }
            $Expire->invoke($DecL);
         }
         $lZeroWinExpired = $DecL instanceof Decoder_HTTP2
            && $DecL->opened === 0
            && $OutDeadlinesProp->getValue($DecL) === [];

         // H-HSC-25 (R6-M3): 1,000 WINDOW_UPDATE(0, 1) frames in one read coalesce pump() to 1 call
         [$ConnL2, $SockL2, $PeerL2] = $make();
         $l2Open = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         for ($s = 1; $s <= 19; $s += 2) {
            $l2Open .= Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               $s,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
         }
         $DecL2 = new class extends Decoder_HTTP2 {
            public int $pumps = 0;

            protected function pump (ServerPackages $Package): void
            {
               $this->pumps++;
               parent::pump($Package);
            }
         };
         $ConnL2->Decoder = $DecL2;
         $ConnL2->decoded = $DecL2;
         $DecL2->decode($ConnL2, $l2Open, strlen($l2Open));
         // Park backlog on stream 1 with window=0 so owe() === true exercises H-HSC-25 pump coalescing
         if (isSet($DecL2->Streams[1])) {
            $DecL2->Streams[1]->backlog = 'tail';
            $DecL2->Streams[1]->drained = time();
            $DecL2->Streams[1]->window = 0;
         }
         $wuFlood = str_repeat(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1)), 1000);
         $DecL2->decode($ConnL2, $wuFlood, strlen($wuFlood));
         $l2WindowCoalesced = $DecL2->window === 65535 + 1000 && $DecL2->pumps === 1;

         // SSE::park() on HTTP/2 close() (empty backlog), close() (window-starved draining, R6-M1) & abort() (R6-L4)
         [$ConnL3, $SockL3, $PeerL3] = $make();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            $Res->SSE->open();
            $Res->SSE->close();

            return $Res;
         };
         fwrite($PeerL3, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnL3->reading($SockL3);
         $DecL3 = $ConnL3->Decoder;
         $l3SseParked = $DecL3 instanceof Decoder_HTTP2
            && $DecL3->opened === 0
            && $ReadReclaim($ConnL3)['decoder'] === $DecL3
            && $ReadReclaim($ConnL3)['reclaimIdle'] === true;

         [$ConnL3b, $SockL3b, $PeerL3b] = $make();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            $Res->SSE->open();
            $Res->SSE->send('x');
            $Res->SSE->close();

            return $Res;
         };
         fwrite($PeerL3b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnL3b->reading($SockL3b);
         $DecL3b = $ConnL3b->Decoder;
         $l3bSseDraining = $DecL3b instanceof Decoder_HTTP2
            && $DecL3b->opened === 1
            && $OutDeadlinesProp->getValue($DecL3b) !== []
            && $TimerProp->getValue($DecL3b) > 0
            && $ReadReclaim($ConnL3b)['decoder'] === $DecL3b
            && $ReadReclaim($ConnL3b)['reclaimIdle'] === false;
         if ($l3bSseDraining && isSet($DecL3b->Streams[1])) {
            $DecL3b->Streams[1]->drained = time() - 10;
            $l3bSseDraining = $Expire->invoke($DecL3b) === true
               && $DecL3b->opened === 0
               && strpos($DecL3b->outbox, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))) !== false;
         }

         [$ConnL3c, $SockL3c, $PeerL3c] = $make();
         $SseAbort = new ReflectionMethod(SSE::class, 'abort');
         SAPI::$Handler = static function (Request $R, Response $Res) use ($SseAbort): Response {
            $Res->SSE->open();
            $SseAbort->invoke($Res->SSE);

            return $Res;
         };
         fwrite($PeerL3c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnL3c->reading($SockL3c);
         $DecL3c = $ConnL3c->Decoder;
         // @ Zero completed responses -> aborted SSE stays Tier 2(d) (R8-H1);
         //   after a prior completed response -> aborted SSE returns to Tier 3.
         $l3cZeroCompleted = $DecL3c instanceof Decoder_HTTP2
            && $DecL3c->opened === 0
            && $ReadReclaim($ConnL3c)['decoder'] === $DecL3c
            && $ReadReclaim($ConnL3c)['reclaimIdle'] === false;

         [$ConnL3d, $SockL3d, $PeerL3d] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         fwrite($PeerL3d, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnL3d->reading($SockL3d);
         SAPI::$Handler = static function (Request $R, Response $Res) use ($SseAbort): Response {
            $Res->SSE->open();
            $SseAbort->invoke($Res->SSE);

            return $Res;
         };
         fwrite($PeerL3d, $getHttp3);
         $ConnL3d->reading($SockL3d);
         $DecL3d = $ConnL3d->Decoder;
         $l3cSseAborted = $l3cZeroCompleted
            && $DecL3d instanceof Decoder_HTTP2
            && $DecL3d->opened === 0
            && $ReadReclaim($ConnL3d)['decoder'] === $DecL3d
            && $ReadReclaim($ConnL3d)['reclaimIdle'] === true;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'L) Zero-window slow-read arms watchdog & Tier 2(d) reclaim (H-HSC-24), WINDOW_UPDATE(0,1) coalesces pump to 1 call (H-HSC-25), and HTTP/2 SSE close/draining/abort park cleanly')
            ->expect([
               'l_parked_timer' => $lParkedTimer,
               'l_zero_win_reclaim' => $lZeroWinReclaim,
               'l_zero_win_expired' => $lZeroWinExpired,
               'l2_window_coalesced' => $l2WindowCoalesced,
               'l3_sse_parked' => $l3SseParked,
               'l3b_sse_draining' => $l3bSseDraining,
               'l3c_sse_aborted' => $l3cSseAborted,
            ])
            ->to->be([
               'l_parked_timer' => true,
               'l_zero_win_reclaim' => true,
               'l_zero_win_expired' => true,
               'l2_window_coalesced' => true,
               'l3_sse_parked' => true,
               'l3b_sse_draining' => true,
               'l3c_sse_aborted' => true,
            ])
            ->assert();

         // @ M) Round 6 Highs (R6-H1..H5):
         //   M1 (R6-H1): transport abort during pump() (`status > STATUS_ESTABLISHED` without
         //               `$Package->rejected`) returns States::Rejected without marking dead Package;
         //   M2 (R6-H2): partial initial drain (`INITIAL_WINDOW_SIZE=1`, body='hello') arms timer;
         //   M3 (R6-H3): file-chunk `hold()` requires `FILE_QUANTUM` (4096 B) before unblocking;
         //   M4 (R6-H4): `drain()` finishing a stream (`$done=true`, >=16 KiB) still refreshes
         //               sibling parked stream's `$stalledSince` / `$readAt`;
         //   M5 (R6-H5): `pump()` with `$closed=false` marks Tier 2(d) on window exhaustion and
         //               unmarks when ample window reopens (`hold() === true`).
         $Hold = new ReflectionMethod(Decoder_HTTP2::class, 'hold');
         $Park = new ReflectionMethod(Decoder_HTTP2::class, 'park');
         $Drain = new ReflectionMethod(Decoder_HTTP2::class, 'drain');

         // M1: pump() closes connection (status > STATUS_ESTABLISHED, rejected === false) -> States::Rejected
         [$ConnM1, $SockM1, $PeerM1] = $make();
         $DecM1 = new class extends Decoder_HTTP2 {
            public bool $trip = false;

            protected function pump (ServerPackages $Package): void
            {
               if ($this->trip) {
                  /** @var Packages $Package */
                  $Package->Connection->close();

                  return;
               }
               parent::pump($Package);
            }
         };
         $ConnM1->Decoder = $DecM1;
         $ConnM1->decoded = $DecM1;
         fwrite($PeerM1, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnM1->reading($SockM1);
         $DecM1->trip = true;
         $m1Wu = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1));
         $m1State = $DecM1->decode($ConnM1, $m1Wu, strlen($m1Wu));
         $m1Aborted = $m1State === States::Rejected
            && $ConnM1->status > Connections::STATUS_ESTABLISHED
            && $ReadReclaim($ConnM1)['decoder'] === null;

         // M2: INITIAL_WINDOW_SIZE=1 + 'hello' drains 1 B initially, parks 4 B -> timer MUST be armed
         [$ConnM2, $SockM2, $PeerM2] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'hello');
         $oneByteWin = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 1));
         fwrite($PeerM2, HTTP2::PREFACE . $oneByteWin . $getHttp);
         $ConnM2->reading($SockM2);
         $DecM2 = $ConnM2->Decoder;
         $m2PartialTimer = $DecM2 instanceof Decoder_HTTP2
            && $DecM2->opened === 1
            && $OutDeadlinesProp->getValue($DecM2) !== []
            && $TimerProp->getValue($DecM2) > 0
            && $ReadReclaim($ConnM2)['decoder'] === $DecM2
            && $ReadReclaim($ConnM2)['reclaimIdle'] === false;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // M3: File-segment hold() enforces FILE_QUANTUM (4096 B)
         [$ConnM3, $SockM3, $PeerM3] = $make();
         fwrite($PeerM3, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnM3->reading($SockM3);
         $DecM3 = $ConnM3->Decoder;
         $m3FileQuantum = false;
         if ($DecM3 instanceof Decoder_HTTP2 && isSet($DecM3->Streams[1])) {
            $StreamM3 = $DecM3->Streams[1];
            $StreamM3->backlog = '';
            $StreamM3->chunks = [
               ['file' => __FILE__, 'offset' => 0, 'length' => 8192, 'position' => 0],
            ];
            $StreamM3->chunk = 0;
            $StreamM3->window = 1;
            $DecM3->window = 65535;
            $holdSubQuantum = $Hold->invoke($DecM3);
            $Park->invoke($DecM3, false);
            $reclaimSubQuantum = $ReadReclaim($ConnM3)['decoder'] === $DecM3
               && $ReadReclaim($ConnM3)['reclaimIdle'] === false;
            $StreamM3->window = 4096;
            $holdAtQuantum = $Hold->invoke($DecM3);
            $Park->invoke($DecM3, false);
            $unmarkedAtQuantum = $ReadReclaim($ConnM3)['decoder'] === null;
            $m3FileQuantum = $holdSubQuantum === false
               && $reclaimSubQuantum
               && $holdAtQuantum === true
               && $unmarkedAtQuantum;
         }

         // M4: drain() finishing stream 1 ($done=true, >=16 KiB) still refreshes sibling parked stream 3
         [$ConnM4, $SockM4, $PeerM4] = $make();
         fwrite($PeerM4, HTTP2::PREFACE . $zeroWin . $getHttp . $getHttp3);
         $ConnM4->reading($SockM4);
         $DecM4 = $ConnM4->Decoder;
         $m4DoneRefresh = false;
         if ($DecM4 instanceof Decoder_HTTP2 && isSet($DecM4->Streams[1], $DecM4->Streams[3])) {
            $oldM4 = time() - 8;
            $StreamAtProp->setValue($DecM4, $oldM4);
            $StalledSinceProp->setValue($DecM4, $oldM4);
            $BackdateReadAt($ConnM4, $oldM4);
            $DecM4->Streams[1]->backlog = str_repeat('A', 17_000);
            $DecM4->Streams[1]->window = 20_000;
            $DecM4->window = 65535;
            [, $doneM4] = $Drain->invoke($DecM4, $DecM4->Streams[1], 1, 65536);
            $m4DoneRefresh = $doneM4 === true
               && $StreamAtProp->getValue($DecM4) > $oldM4
               && $StalledSinceProp->getValue($DecM4) > $oldM4
               && $ReadReclaim($ConnM4)['readAt'] > $oldM4;
         }

         // M5 (R6-H5 / R7-M5): invoke pump() directly (bypassing decode():1051 fallback)
         // to prove pump() itself marks Tier 2(d) when window drains to 0, then unmarks when credit opens
         $Pump = new ReflectionMethod(Decoder_HTTP2::class, 'pump');
         [$ConnM5, $SockM5, $PeerM5] = $make();
         fwrite($PeerM5, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnM5->reading($SockM5);
         $DecM5 = $ConnM5->Decoder;
         $m5PumpReclaim = false;
         if ($DecM5 instanceof Decoder_HTTP2 && isSet($DecM5->Streams[1])) {
            $DecM5->Streams[1]->backlog = str_repeat('B', Decoder_HTTP2::DATA_BATCH + 65_536);
            $DecM5->Streams[1]->window = 1;
            $DecM5->window = 65535;
            Closure::bind(static function (Packages $P, Decoder_HTTP2 $D): void {
               $D->unmark($P);
            }, null, Decoder_HTTP2::class)($ConnM5, $DecM5);
            $Pump->invoke($DecM5, $ConnM5);
            $markedAfterExhaust = $DecM5->opened === 1
               && $DecM5->Streams[1]->window === 0
               && $ReadReclaim($ConnM5)['decoder'] === $DecM5
               && $ReadReclaim($ConnM5)['reclaimIdle'] === false;
            $DecM5->window += 2_000_000;
            $DecM5->Streams[1]->window += 2_000_000;
            $Pump->invoke($DecM5, $ConnM5);
            $unmarkedAfterCredit = $DecM5->opened === 1
               && $DecM5->Streams[1]->backlog !== ''
               && $ReadReclaim($ConnM5)['decoder'] === null;
            $m5PumpReclaim = $markedAfterExhaust && $unmarkedAfterCredit;
         }

         yield new Assertion(description: 'M) Round 6 highs hold: pump abort check, partial-drain timer, FILE_QUANTUM hold, done-drain refresh, and pump mark/unmark')
            ->expect([
               'm1_aborted' => $m1Aborted,
               'm2_partial_timer' => $m2PartialTimer,
               'm3_file_quantum' => $m3FileQuantum,
               'm4_done_refresh' => $m4DoneRefresh,
               'm5_marked' => $markedAfterExhaust ?? false,
               'm5_unmarked' => $unmarkedAfterCredit ?? false,
               'm5_pump_reclaim' => $m5PumpReclaim,
            ])
            ->to->be([
               'm1_aborted' => true,
               'm2_partial_timer' => true,
               'm3_file_quantum' => true,
               'm4_done_refresh' => true,
               'm5_marked' => true,
               'm5_unmarked' => true,
               'm5_pump_reclaim' => true,
            ])
            ->assert();

         // @ N) R6-H6 + H-HSC-27 + R6-L1..L3:
         //   N1a (R6-H6): 4 KiB DATA + RST_STREAM does NOT overwrite historical `$streamAtSec`;
         //   N1b (R6-H6): control write flushed while `opened > 0` (`$controlWrote`) still triggers
         //                `guard()` once `RST_STREAM` drops back to `opened === 0`;
         //   N2a (H-HSC-27): interleaved `WINDOW_UPDATE(0,1) + HEADERS(OPTIONS *)` defers `pump()`
         //                   via `schedule()` (0 inline pumps) and engages `$OffsetDecoder` zero-copy;
         //   N2b (H-HSC-27): 257 pipelined GET frames in one `reading()` fail `GOAWAY(ENHANCE_YOUR_CALM)`;
         //   N3 (R6-L1): `expire()` returns `true` when closing output-stalled streams;
         //   N4 (R6-L2): `PING` while `pendingBuffer !== ''` preserves `$parkedResponse` for `resume()`;
         //   N5 (R6-L3): post-`retire()` malformed PRIORITY & >`$streams` REFUSED_STREAM hit `ENHANCE_YOUR_CALM`.
         $ScheduledProp = new ReflectionProperty(Decoder_HTTP2::class, 'scheduled');
         $ParkedRespProp = new ReflectionProperty(Decoder_HTTP2::class, 'parkedResponse');
         $OffsetDecProp = new ReflectionProperty(Packages::class, 'OffsetDecoder');

         // N1a: 4 KiB DATA + RST_STREAM preserves historical $streamAtSec
         [$ConnN1a, $SockN1a, $PeerN1a] = $make();
         fwrite($PeerN1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnN1a->reading($SockN1a);
         $DecN1a = $ConnN1a->Decoder;
         $n1aPreserved = false;
         if ($DecN1a instanceof Decoder_HTTP2) {
            $oldN1a = time() - 12;
            $StreamAtProp->setValue($DecN1a, $oldN1a);
            $BackdateReadAt($ConnN1a, $oldN1a);
            $post3 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               3,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
            $data4k = Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('x', 4096));
            $rst3 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value));
            fwrite($PeerN1a, "{$post3}{$data4k}{$rst3}");
            $ConnN1a->reading($SockN1a);
            $n1aPreserved = $DecN1a->opened === 0
               && $StreamAtProp->getValue($DecN1a) === $oldN1a
               && $ReadReclaim($ConnN1a)['readAt'] === $oldN1a;
         }

         // N1b: Control write flushed while opened=1 (POST+PING) triggers guard() when RST returns to opened=0
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnN1b, $SockN1b, $PeerN1b] = $make();
         fwrite($PeerN1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnN1b->reading($SockN1b);
         $DecN1b = $ConnN1b->Decoder;
         $n1bGuarded = false;
         if ($DecN1b instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecN1b, time() - 10);
            $post3 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               3,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
            $ping = Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678');
            fwrite($PeerN1b, "{$post3}{$ping}");
            $ConnN1b->reading($SockN1b);
            $rst3 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value));
            fwrite($PeerN1b, $rst3);
            $ConnN1b->reading($SockN1b);
            $n1bGuarded = $ConnN1b->rejected === true
               && ($ConnN1b->lingering > 0 || $ConnN1b->status > Connections::STATUS_ESTABLISHED)
               && $readGoaway($PeerN1b) === Errors::None->value;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         // N2a: Interleaved WINDOW_UPDATE(0,1) + HEADERS(OPTIONS * / GET /) defers pump() & engages $OffsetDecoder
         [$ConnN2a, $SockN2a, $PeerN2a] = $make();
         $DecN2a = new class extends Decoder_HTTP2 {
            public int $pumps = 0;

            protected function pump (ServerPackages $Package): void
            {
               $this->pumps++;
               parent::pump($Package);
            }
         };
         $ConnN2a->Decoder = $DecN2a;
         $ConnN2a->decoded = $DecN2a;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'hello');
         fwrite($PeerN2a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnN2a->reading($SockN2a);
         $n2aSawOffset = false;
         $n2aHandled = 0;
         SAPI::$Handler = static function (Request $R, Response $Res) use ($ConnN2a, $DecN2a, $OffsetDecProp, &$n2aSawOffset, &$n2aHandled): Response {
            $n2aHandled++;
            if ($OffsetDecProp->getValue($ConnN2a) === $DecN2a) {
               $n2aSawOffset = true;
            }

            return $Res(body: '');
         };
         $n2aBurst = '';
         $optBlock = HPACK::encode([
            [':method', 'OPTIONS'],
            [':scheme', 'http'],
            [':path', '*'],
            [':authority', 'localhost'],
         ]);
         $getBlock = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'localhost'],
         ]);
         for ($i = 0; $i < 10; $i++) {
            $sidOpt = 3 + $i * 4;
            $sidGet = 5 + $i * 4;
            $n2aBurst .= Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1))
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sidOpt, $optBlock)
               . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1))
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sidGet, $getBlock);
         }
         fwrite($PeerN2a, $n2aBurst);
         $ConnN2a->reading($SockN2a);
         $n2aDeferred = $n2aHandled === 10
            && $DecN2a->peak === 41
            && $DecN2a->pumps === 0
            && $ScheduledProp->getValue($DecN2a) === true
            && $n2aSawOffset;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // N2b: 257 pipelined GET frames in one read fail with GOAWAY(ENHANCE_YOUR_CALM)
         [$ConnN2b, $SockN2b, $PeerN2b] = $make();
         $n2bWire = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         for ($i = 0; $i < 257; $i++) {
            $sid = 1 + $i * 2;
            $n2bWire .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $getBlock);
         }
         fwrite($PeerN2b, $n2bWire);
         $ConnN2b->reading($SockN2b);
         $n2bCapped = $ConnN2b->rejected === true
            && ($ConnN2b->lingering > 0 || $ConnN2b->status > Connections::STATUS_ESTABLISHED)
            && $readGoaway($PeerN2b) === Errors::EnhanceYourCalm->value;

         // N3 (R6-L1 / R7-L3): expire() returns true on BOTH $skewed bump AND output-stalled close,
         // and non-owned stalled streams still pack Errors::EnhanceYourCalm
         [$ConnN3, $SockN3, $PeerN3] = $make();
         fwrite($PeerN3, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnN3->reading($SockN3);
         $DecN3 = $ConnN3->Decoder;
         $n3ExpireTrue = false;
         if ($DecN3 instanceof Decoder_HTTP2 && isSet($DecN3->Streams[1])) {
            $DecN3->Streams[1]->drained = time();
            $OutDeadlinesProp->setValue($DecN3, [1 => (int) hrtime(true) - 1]);
            $n3SkewedTrue = $Expire->invoke($DecN3) === true && $DecN3->opened === 1;
            $DecN3->Streams[1]->drained = time() - 10;
            $n3ExpireTrue = $n3SkewedTrue
               && $Expire->invoke($DecN3) === true
               && $DecN3->opened === 0
               && strpos($DecN3->outbox, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::EnhanceYourCalm->value))) !== false;
         }

         // N4 (R6-L2): PING while socket is backpressured (pendingBuffer !== '') preserves $parkedResponse for resume()
         [$ConnN4, $SockN4, $PeerN4] = $make();
         fwrite($PeerN4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnN4->reading($SockN4);
         $DecN4 = $ConnN4->Decoder;
         $n4ResumeKept = false;
         if ($DecN4 instanceof Decoder_HTTP2) {
            $oldN4 = time() - 10;
            $StreamAtProp->setValue($DecN4, $oldN4);
            $BackdateReadAt($ConnN4, $oldN4);
            // Saturate kernel send buffer so flush() defers PING ACK instead of synchronously draining
            $fillN4 = str_repeat('F', 65536);
            for ($k = 0; $k < 64; $k++) {
               $w = @fwrite($SockN4, $fillN4);
               if ($w === false || $w === 0) {
                  break;
               }
            }
            $ConnN4->pendingBuffer = 'queued';
            $ConnN4->writeRegistered = true;
            $ping = Frame::pack(HTTP2::FRAME_PING, 0, 0, '87654321');
            $DecN4->decode($ConnN4, $ping, strlen($ping));
            $keptWhilePending = $ParkedRespProp->getValue($DecN4) === true;
            while (($drainN4 = @fread($PeerN4, 65536)) !== false && $drainN4 !== '') {
            }
            $ConnN4->pendingBuffer = '';
            $ConnN4->writeRegistered = false;
            $DecN4->resume();
            $n4ResumeKept = $keptWhilePending
               && $ParkedRespProp->getValue($DecN4) === false
               && $ReadReclaim($ConnN4)['readAt'] > $oldN4;
         }

         // N5 (R6-L3): post-retire() malformed PRIORITY and >$streams REFUSED_STREAM both hit ENHANCE_YOUR_CALM
         [$ConnN5a, , $PeerN5a] = $make();
         $DecN5a = new Decoder_HTTP2;
         $ConnN5a->Decoder = $DecN5a;
         $ConnN5a->decoded = $DecN5a;
         $init5 = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $DecN5a->decode($ConnN5a, $init5, strlen($init5));
         $DecN5a->retire();
         // Drain retire()'s initial GOAWAY(NO_ERROR) so $readGoaway() inspects the flood GOAWAY
         while (($drain5a = @fread($PeerN5a, 65536)) !== false && $drain5a !== '') {
         }
         $badPrio5 = str_repeat($badPriority, 65);
         $n5aState = $DecN5a->decode($ConnN5a, $badPrio5, strlen($badPrio5));
         $n5aCapped = $n5aState === States::Rejected && $readGoaway($PeerN5a) === Errors::EnhanceYourCalm->value;

         [$ConnN5b, , $PeerN5b] = $make();
         $DecN5b = new Decoder_HTTP2;
         $ConnN5b->Decoder = $DecN5b;
         $ConnN5b->decoded = $DecN5b;
         $DecN5b->decode($ConnN5b, $init5, strlen($init5));
         $DecN5b->retire();
         while (($drain5b = @fread($PeerN5b, 65536)) !== false && $drain5b !== '') {
         }
         $refuseBurst = '';
         $capN5b = Decoder_HTTP2::$streams + 1;
         for ($i = 0; $i < $capN5b; $i++) {
            $sid = 1 + $i * 2;
            $refuseBurst .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $getBlock);
         }
         $n5bState = $DecN5b->decode($ConnN5b, $refuseBurst, strlen($refuseBurst));
         $n5bCapped = $n5bState === States::Rejected && $readGoaway($PeerN5b) === Errors::EnhanceYourCalm->value;

         yield new Assertion(description: 'N) R6-H6, H-HSC-27 & R6-L1..L3 hold: DATA+RST/controlWrote guard, deferred pump + zero-copy + 256/read cap, expire bool, resume parkedResponse, post-retire flood caps')
            ->expect([
               'n1a_preserved' => $n1aPreserved,
               'n1b_guarded' => $n1bGuarded,
               'n2a_deferred' => $n2aDeferred,
               'n2b_capped' => $n2bCapped,
               'n3_expire_true' => $n3ExpireTrue,
               'n4_resume_kept' => $n4ResumeKept,
               'n5a_capped' => $n5aCapped,
               'n5b_capped' => $n5bCapped,
            ])
            ->to->be([
               'n1a_preserved' => true,
               'n1b_guarded' => true,
               'n2a_deferred' => true,
               'n2b_capped' => true,
               'n3_expire_true' => true,
               'n4_resume_kept' => true,
               'n5a_capped' => true,
               'n5b_capped' => true,
            ])
            ->assert();

         // @ O) Round 7 fixes: R7-H1..H3, H-HSC-28, H-HSC-29, H-HSC-30, R7-M1..M4, R7-L1 & DEC-2
         $IncompleteSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteSince');
         $ControlWroteProp = new ReflectionProperty(Decoder_HTTP2::class, 'controlWrote');
         $BacklogOffsetsProp = new ReflectionProperty(Decoder_HTTP2::class, 'backlogOffsets');
         $QueuedProp = new ReflectionProperty(Decoder_HTTP2::class, 'queuedDispatches');
         $OwedProp = new ReflectionProperty(Packages::class, 'owedResponses');

         // O1 (R7-H1): coalesced WINDOW_UPDATE(1, 1) + CL-mismatch HEADERS must NOT wipe $stalledSince
         [$ConnO1, $SockO1, $PeerO1] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('P', 100));
         fwrite($PeerO1, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnO1->reading($SockO1);
         $DecO1 = $ConnO1->Decoder;
         $o1StalledPreserved = false;
         if ($DecO1 instanceof Decoder_HTTP2 && isSet($DecO1->Streams[1])) {
            $oldO1 = time() - 8;
            $StalledSinceProp->setValue($DecO1, $oldO1);
            $BackdateReadAt($ConnO1, $oldO1);
            $clMismatch3 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               3,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
                  ['content-length', '5'],
               ])
            );
            $wu1Byte = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 1));
            fwrite($PeerO1, "{$wu1Byte}{$clMismatch3}");
            $ConnO1->reading($SockO1);
            $o1StalledPreserved = $StalledSinceProp->getValue($DecO1) === $oldO1
               && $ReadReclaim($ConnO1)['readAt'] === $oldO1;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // O2 (R7-H2): 4 KiB DATA on active upload refreshes $incompleteSince while held stream active,
         // and park(true) clears $incompleteSince on opened === 0
         [$ConnO2, $SockO2, $PeerO2] = $make();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            $Res->SSE->open();

            return $Res;
         };
         fwrite($PeerO2, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnO2->reading($SockO2);
         $DecO2 = $ConnO2->Decoder;
         $o2IncompleteRefreshed = false;
         if ($DecO2 instanceof Decoder_HTTP2) {
            $postO2 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               3,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
            fwrite($PeerO2, $postO2);
            $ConnO2->reading($SockO2);
            $oldO2 = time() - 8;
            $IncompleteSinceProp->setValue($DecO2, $oldO2);
            fwrite($PeerO2, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 4096)));
            $ConnO2->reading($SockO2);
            $o2IncompleteRefreshed = $IncompleteSinceProp->getValue($DecO2) > $oldO2;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // O3 (R7-H3): 4 KiB DATA + RST_STREAM cannot refresh readAt when opened > 0 (stalled) or !dispatched
         [$ConnO3a, $SockO3a, $PeerO3a] = $make();
         fwrite($PeerO3a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnO3a->reading($SockO3a);
         $DecO3a = $ConnO3a->Decoder;
         $o3aBlocked = false;
         if ($DecO3a instanceof Decoder_HTTP2) {
            $oldO3 = time() - 8;
            $StalledSinceProp->setValue($DecO3a, $oldO3);
            $BackdateReadAt($ConnO3a, $oldO3);
            $postO3 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               3,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
            $dataO3 = Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('D', 4096));
            $rstO3 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value));
            fwrite($PeerO3a, "{$postO3}{$dataO3}{$rstO3}");
            $ConnO3a->reading($SockO3a);
            $o3aBlocked = $DecO3a->opened === 1
               && $ReadReclaim($ConnO3a)['readAt'] === $oldO3;
         }
         [$ConnO3b, $SockO3b, $PeerO3b] = $make();
         fwrite($PeerO3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnO3b->reading($SockO3b);
         $DecO3b = $ConnO3b->Decoder;
         $o3bBlocked = false;
         if ($DecO3b instanceof Decoder_HTTP2) {
            $oldO3b = time() - 8;
            $ConnectedAtProp->setValue($DecO3b, $oldO3b);
            $BackdateReadAt($ConnO3b, $oldO3b);
            $postO3b = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS,
               1,
               HPACK::encode([
                  [':method', 'POST'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
            $dataO3b = Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('D', 4096));
            $rstO3b = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
            fwrite($PeerO3b, "{$postO3b}{$dataO3b}{$rstO3b}");
            $ConnO3b->reading($SockO3b);
            $o3bBlocked = $DecO3b->opened === 0
               && $ReadReclaim($ConnO3b)['readAt'] === $oldO3b;
         }

         // O4 (H-HSC-28): decode() skips synchronous pump() while TCP is backpressured
         [$ConnO4, $SockO4, $PeerO4] = $make();
         $DecO4 = new class extends Decoder_HTTP2 {
            public int $pumps = 0;

            protected function pump (ServerPackages $Package): void
            {
               $this->pumps++;
               parent::pump($Package);
            }
         };
         $ConnO4->Decoder = $DecO4;
         $ConnO4->decoded = $DecO4;
         fwrite($PeerO4, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnO4->reading($SockO4);
         $ConnO4->pendingBuffer = 'queued';
         $ConnO4->writeRegistered = true;
         $wuO4 = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1));
         $DecO4->decode($ConnO4, $wuO4, strlen($wuO4));
         $o4BackpressureHeld = $DecO4->pumps === 0;
         $ConnO4->pendingBuffer = '';
         $ConnO4->writeRegistered = false;

         // O5 (H-HSC-29 / OL-H2-7 / R8-H2): backlog cursor avoids O(n²) copy on 1-byte WINDOW_UPDATE drips,
         // reassembles exact wire DATA bytes + single END_STREAM, and sustained SSE uses the same 25% threshold
         [$ConnO5, $SockO5, $PeerO5] = $make();
         fwrite($PeerO5, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnO5->reading($SockO5);
         // Drain handshake/HEADERS so we reassemble only the streamed DATA frames below
         while (($dO5 = @fread($PeerO5, 65536)) !== false && $dO5 !== '') {
         }
         $DecO5 = $ConnO5->Decoder;
         $o5BacklogCursor = false;
         if ($DecO5 instanceof Decoder_HTTP2 && isSet($DecO5->Streams[1])) {
            $bodyO5 = str_repeat('0123456789ABCDEF', 4096); // 65,536 bytes
            $DecO5->Streams[1]->backlog = $bodyO5;
            $DecO5->Streams[1]->window = 0;
            $DecO5->window = 65535;
            $wu1O5 = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 1));
            $wireO5 = '';
            for ($i = 0; $i < 100; $i++) {
               $DecO5->decode($ConnO5, $wu1O5, strlen($wu1O5));
               while (($chO5 = @fread($PeerO5, 65536)) !== false && $chO5 !== '') {
                  $wireO5 .= $chO5;
               }
            }
            $offsetsMid = $BacklogOffsetsProp->getValue($DecO5);
            $midNoCopy = isSet($offsetsMid[1])
               && $offsetsMid[1]['offset'] === 100
               && strlen($DecO5->Streams[1]->backlog) === 65536;
            $wuRestO5 = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100_000))
               . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 100_000));
            $DecO5->decode($ConnO5, $wuRestO5, strlen($wuRestO5));
            while (($chO5 = @fread($PeerO5, 65536)) !== false && $chO5 !== '') {
               $wireO5 .= $chO5;
            }
            // Reassemble DATA frames and verify payload + single terminal END_STREAM
            $assembledO5 = '';
            $endStreamsO5 = 0;
            $offO5 = 0;
            $lenO5 = strlen($wireO5);
            while ($lenO5 - $offO5 >= 9) {
               $szO5 = (ord($wireO5[$offO5]) << 16) | (ord($wireO5[$offO5 + 1]) << 8) | ord($wireO5[$offO5 + 2]);
               if ($lenO5 - $offO5 < 9 + $szO5) {
                  break;
               }
               $tyO5 = ord($wireO5[$offO5 + 3]);
               $flO5 = ord($wireO5[$offO5 + 4]);
               if ($tyO5 === HTTP2::FRAME_DATA) {
                  $assembledO5 .= substr($wireO5, $offO5 + 9, $szO5);
                  if (($flO5 & HTTP2::FLAG_END_STREAM) !== 0) {
                     $endStreamsO5++;
                  }
               }
               $offO5 += 9 + $szO5;
            }
            $o5BacklogCursor = $midNoCopy
               && $DecO5->opened === 0
               && $BacklogOffsetsProp->getValue($DecO5) === []
               && $assembledO5 === $bodyO5
               && $endStreamsO5 === 1;
         }

         // O6a (R7-M1): post-retire() in-flight DATA on $stream > $last does NOT abort pre-retire stream
         [$ConnO6a, , $PeerO6a] = $make();
         $DecO6a = new Decoder_HTTP2;
         $ConnO6a->Decoder = $DecO6a;
         $ConnO6a->decoded = $DecO6a;
         $DecO6a->decode($ConnO6a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1, strlen(HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1));
         $DecO6a->retire();
         while (($d6a = @fread($PeerO6a, 65536)) !== false && $d6a !== '') {
         }
         $inFlightData = $postJ3 . str_repeat(Frame::pack(HTTP2::FRAME_DATA, 0, 3, 'x'), 70);
         $st6a = $DecO6a->decode($ConnO6a, $inFlightData, strlen($inFlightData));
         $o6aSpared = $st6a === States::Incomplete && $DecO6a->opened === 1;
         $floodData = str_repeat(Frame::pack(HTTP2::FRAME_DATA, 0, 3, ''), max(256, Decoder_HTTP2::$streams * 4));
         $st6aFlood = $DecO6a->decode($ConnO6a, $floodData, strlen($floodData));
         $o6aRetireData = $o6aSpared && $st6aFlood === States::Rejected
            && $readGoaway($PeerO6a) === Errors::EnhanceYourCalm->value;

         // O6b (R7-M2): pump() completing last stream clears $controlWrote and leaves $idleDeadline === 0
         [$ConnO6b, $SockO6b, $PeerO6b] = $make();
         fwrite($PeerO6b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnO6b->reading($SockO6b);
         $DecO6b = $ConnO6b->Decoder;
         $o6bPumpClean = false;
         if ($DecO6b instanceof Decoder_HTTP2) {
            fwrite($PeerO6b, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 100)));
            $ConnO6b->reading($SockO6b);
            $o6bPumpClean = $DecO6b->opened === 0
               && $ControlWroteProp->getValue($DecO6b) === false
               && $IdleProp->getValue($DecO6b) === 0;
         }

         // O6c (R7-M3): pipelined GET + PING preserves $parkedResponse during pipelineDepth > 0
         [$ConnO6c, $SockO6c, $PeerO6c] = $make();
         $pingO6c = Frame::pack(HTTP2::FRAME_PING, 0, 0, 'abcdef12');
         fwrite($PeerO6c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp . $pingO6c);
         $ConnO6c->reading($SockO6c);
         $DecO6c = $ConnO6c->Decoder;
         $o6cGatherKept = $DecO6c instanceof Decoder_HTTP2 && $ParkedRespProp->getValue($DecO6c) === true;

         // O6d (R7-M4): SSE::abort() on last stream enforces guard() when idle timeout elapsed
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnO6d, $SockO6d, $PeerO6d] = $make();
         $SseRefO6d = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefO6d): Response {
            $Res->SSE->open();
            $SseRefO6d = $Res->SSE;

            return $Res;
         };
         fwrite($PeerO6d, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnO6d->reading($SockO6d);
         $DecO6d = $ConnO6d->Decoder;
         $o6dSseGuard = false;
         if ($DecO6d instanceof Decoder_HTTP2 && $SseRefO6d instanceof SSE) {
            $StreamAtProp->setValue($DecO6d, time() - 20);
            $SseAbort->invoke($SseRefO6d);
            $o6dSseGuard = $ConnO6d->rejected === true;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // O6e (H-HSC-30 / R8-H5): decoder-owned queuedDispatches cap rejects backpressured flood
         // with ENHANCE_YOUR_CALM, while high transport owedResponses (SSE/control) never kills GET
         [$ConnO6e, $SockO6e, $PeerO6e] = $make();
         fwrite($PeerO6e, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnO6e->reading($SockO6e);
         $DecO6e = $ConnO6e->Decoder;
         $o6eOwedCap = false;
         if ($DecO6e instanceof Decoder_HTTP2) {
            while (($dO6e = @fread($PeerO6e, 65536)) !== false && $dO6e !== '') {
            }
            $ConnO6e->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '00000000');
            $ConnO6e->writeRegistered = true;
            $OwedProp->setValue($ConnO6e, 300);
            $QueuedProp->setValue($DecO6e, 0);
            fwrite($PeerO6e, $getHttp3);
            $ConnO6e->reading($SockO6e);
            $o6eSparedControl = $ConnO6e->rejected === false;
            while (($dO6e = @fread($PeerO6e, 65536)) !== false && $dO6e !== '') {
            }
            $ConnO6e->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '00000000');
            $ConnO6e->writeRegistered = true;
            $QueuedProp->setValue($DecO6e, max(256, Decoder_HTTP2::$streams * 2));
            $getHttp5 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               5,
               HPACK::encode([
                  [':method', 'GET'],
                  [':scheme', 'http'],
                  [':path', '/'],
                  [':authority', 'localhost'],
               ])
            );
            fwrite($PeerO6e, $getHttp5);
            $ConnO6e->reading($SockO6e);
            $expectedGoaway = Frame::pack(
               HTTP2::FRAME_GOAWAY,
               0,
               0,
               pack('NN', $DecO6e->last, Errors::EnhanceYourCalm->value) . 'too many queued requests'
            );
            $o6eOwedCap = $o6eSparedControl
               && $ConnO6e->rejected === true
               && (
                  strpos($ConnO6e->pendingBuffer, $expectedGoaway) !== false
                  || $readGoaway($PeerO6e) === Errors::EnhanceYourCalm->value
               );
         }
         $ConnO6e->pendingBuffer = '';
         $ConnO6e->writeRegistered = false;

         // O6f (R7-L1): handshake SETTINGS + WINDOW_UPDATE(0) + GET without parked tails skips schedule()
         [$ConnO6f, $SockO6f, $PeerO6f] = $make();
         fwrite(
            $PeerO6f,
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1_000_000))
            . $getHttp
         );
         $ConnO6f->reading($SockO6f);
         $DecO6f = $ConnO6f->Decoder;
         $o6fNoSpuriousSchedule = $DecO6f instanceof Decoder_HTTP2 && $ScheduledProp->getValue($DecO6f) === false;

         // O6g (DEC-2): SETTINGS_INITIAL_WINDOW_SIZE positive delta overflowing 2^31 - 1 fails FLOW_CONTROL_ERROR
         [$ConnO6g, , $PeerO6g] = $make();
         $DecO6g = new Decoder_HTTP2;
         $ConnO6g->Decoder = $DecO6g;
         $ConnO6g->decoded = $DecO6g;
         $dec2Wire = HTTP2::PREFACE
            . $zeroWin
            . $postJ1
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 2147483647))
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 2147483647));
         $st6g = $DecO6g->decode($ConnO6g, $dec2Wire, strlen($dec2Wire));
         $o6gDec2 = $st6g === States::Rejected && $readGoaway($PeerO6g) === Errors::FlowControl->value;

         yield new Assertion(description: 'O) Round 7 fixes hold: stalledSince/incompleteSince/DATA+RST, H-HSC-28/29/30, post-retire DATA, pump flush order, gather parkedResponse, SSE::abort guard, handshake schedule, DEC-2')
            ->expect([
               'o1_stalled_preserved' => $o1StalledPreserved,
               'o2_incomplete_refreshed' => $o2IncompleteRefreshed,
               'o3a_stalled_data_rst_blocked' => $o3aBlocked,
               'o3b_undispatched_data_rst_blocked' => $o3bBlocked,
               'o4_backpressure_pump_held' => $o4BackpressureHeld,
               'o5_backlog_cursor_linear' => $o5BacklogCursor,
               'o6a_post_retire_data' => $o6aRetireData,
               'o6b_pump_control_clean' => $o6bPumpClean,
               'o6c_gather_parked_kept' => $o6cGatherKept,
               'o6d_sse_abort_guarded' => $o6dSseGuard,
               'o6e_owed_responses_capped' => $o6eOwedCap,
               'o6f_handshake_no_schedule' => $o6fNoSpuriousSchedule,
               'o6g_dec2_window_overflow' => $o6gDec2,
            ])
            ->to->be([
               'o1_stalled_preserved' => true,
               'o2_incomplete_refreshed' => true,
               'o3a_stalled_data_rst_blocked' => true,
               'o3b_undispatched_data_rst_blocked' => true,
               'o4_backpressure_pump_held' => true,
               'o5_backlog_cursor_linear' => true,
               'o6a_post_retire_data' => true,
               'o6b_pump_control_clean' => true,
               'o6c_gather_parked_kept' => true,
               'o6d_sse_abort_guarded' => true,
               'o6e_owed_responses_capped' => true,
               'o6f_handshake_no_schedule' => true,
               'o6g_dec2_window_overflow' => true,
            ])
            ->assert();

         // @ P) Round 8 fixes: R8-H1..H5, R8-PH1 (H-HSC-28 frame & SSE), R8-M1..M3, R8-L1..L2
         $AbortedAtProp = new ReflectionProperty(Decoder_HTTP2::class, 'abortedAt');
         $DispatchedProp = new ReflectionProperty(Decoder_HTTP2::class, 'dispatched');

         // P1 (R8-H1): zero-window RST_STREAM+GET cycling preserves stalledSince & hits guard(),
         // zero-window GET+RST does not promote to Tier 3, and sibling GET preserves incompleteSince
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnP1a, $SockP1a, $PeerP1a] = $make();
         fwrite($PeerP1a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnP1a->reading($SockP1a);
         $DecP1a = $ConnP1a->Decoder;
         $p1aCyclingBlocked = false;
         if ($DecP1a instanceof Decoder_HTTP2) {
            $oldP1a = time() - 3;
            $StreamAtProp->setValue($DecP1a, $oldP1a);
            $StalledSinceProp->setValue($DecP1a, $oldP1a);
            $BackdateReadAt($ConnP1a, $oldP1a);
            $rst1P1 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
            fwrite($PeerP1a, "{$rst1P1}{$getHttp3}");
            $ConnP1a->reading($SockP1a);
            $keptStalled = $DecP1a->opened === 1
               && $StalledSinceProp->getValue($DecP1a) === $oldP1a
               && $DispatchedProp->getValue($DecP1a) === false
               && $StreamAtProp->getValue($DecP1a) === $oldP1a
               && $IdleProp->getValue($DecP1a) > 0
               && $ReadReclaim($ConnP1a)['readAt'] === $oldP1a
               && $ReadReclaim($ConnP1a)['reclaimIdle'] === false;
            // Expire idleDeadline and send another coalesced RST_STREAM(3)+GET(5): guard() must close before GET(5)
            $IdleProp->setValue($DecP1a, (int) hrtime(true) - 1);
            $rst3P1 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value));
            $get5P1 = Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               5,
               $getBlock
            );
            fwrite($PeerP1a, "{$rst3P1}{$get5P1}");
            $ConnP1a->reading($SockP1a);
            $p1aCyclingBlocked = $keptStalled
               && $ConnP1a->rejected === true
               && $readGoaway($PeerP1a) === Errors::None->value;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         [$ConnP1b, $SockP1b, $PeerP1b] = $make();
         fwrite($PeerP1b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnP1b->reading($SockP1b);
         $DecP1b = $ConnP1b->Decoder;
         $p1bNoTier3 = false;
         if ($DecP1b instanceof Decoder_HTTP2) {
            $oldP1b = time() - 5;
            $StreamAtProp->setValue($DecP1b, $oldP1b);
            $StalledSinceProp->setValue($DecP1b, $oldP1b);
            fwrite($PeerP1b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnP1b->reading($SockP1b);
            $p1bNoTier3 = $DecP1b->opened === 0
               && $DispatchedProp->getValue($DecP1b) === false
               && $StreamAtProp->getValue($DecP1b) === $oldP1b
               && $ReadReclaim($ConnP1b)['reclaimIdle'] === false;
         }

         [$ConnP1c, $SockP1c, $PeerP1c] = $make();
         fwrite($PeerP1c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnP1c->reading($SockP1c);
         $DecP1c = $ConnP1c->Decoder;
         $p1cSiblingIncomplete = false;
         if ($DecP1c instanceof Decoder_HTTP2) {
            $oldP1c = time() - 8;
            $IncompleteSinceProp->setValue($DecP1c, $oldP1c);
            fwrite($PeerP1c, $getHttp3);
            $ConnP1c->reading($SockP1c);
            $p1cSiblingIncomplete = $DecP1c->opened === 1
               && $IncompleteSinceProp->getValue($DecP1c) === $oldP1c;
         }

         // P2 (R8-H2 + R8-H3): sustained SSE skips 4 KiB compaction override (uses 25%),
         // and unblocked concurrent download (reclaimable=false) lets active upload refresh incompleteSince
         [$ConnP2a, $SockP2a, $PeerP2a] = $make();
         fwrite($PeerP2a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnP2a->reading($SockP2a);
         $DecP2a = $ConnP2a->Decoder;
         $p2aSse25Pct = false;
         if ($DecP2a instanceof Decoder_HTTP2 && isSet($DecP2a->Streams[1])) {
            $DecP2a->Streams[1]->sustained = true;
            $DecP2a->Streams[1]->backlog = str_repeat('S', 100_000);
            $DecP2a->Streams[1]->window = 8_192;
            $DecP2a->window = 65_535;
            $Drain->invoke($DecP2a, $DecP2a->Streams[1], 1, 65_536);
            $offsetsP2a = $BacklogOffsetsProp->getValue($DecP2a);
            $noEarlyCompact = isSet($offsetsP2a[1])
               && $offsetsP2a[1]['offset'] === 8_192
               && strlen($DecP2a->Streams[1]->backlog) === 100_000;
            $DecP2a->Streams[1]->window = 20_000;
            $Drain->invoke($DecP2a, $DecP2a->Streams[1], 1, 65_536);
            $p2aSse25Pct = $noEarlyCompact
               && isSet($BacklogOffsetsProp->getValue($DecP2a)[1]) === false
               && strlen($DecP2a->Streams[1]->backlog) === 71_808;
         }

         [$ConnP2b, $SockP2b, $PeerP2b] = $make();
         fwrite($PeerP2b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnP2b->reading($SockP2b);
         $DecP2b = $ConnP2b->Decoder;
         $p2bUploadWithDownload = false;
         if ($DecP2b instanceof Decoder_HTTP2 && isSet($DecP2b->Streams[1])) {
            // Unblock stream 1 download (reclaimable becomes false while stalledSince stays > 0)
            $DecP2b->Streams[1]->backlog = str_repeat('D', 32_768);
            $DecP2b->Streams[1]->window = 8_192;
            $DecP2b->window = 8_192;
            $Park->invoke($DecP2b, false);
            fwrite($PeerP2b, $postJ3);
            $ConnP2b->reading($SockP2b);
            $oldP2b = time() - 8;
            $IncompleteSinceProp->setValue($DecP2b, $oldP2b);
            fwrite($PeerP2b, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 4096)));
            $ConnP2b->reading($SockP2b);
            $p2bUploadWithDownload = $ReadReclaim($ConnP2b)['decoder'] === null
               && $IncompleteSinceProp->getValue($DecP2b) > $oldP2b;
         }

         // P3 (R8-H4 + R8-L1): fresh upload refreshes stale incompleteSince after 10 s cooldown,
         // and undispatched resolve() anchors incompleteSince at connectedAt
         [$ConnP3a, $SockP3a, $PeerP3a] = $make();
         fwrite($PeerP3a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnP3a->reading($SockP3a);
         $DecP3a = $ConnP3a->Decoder;
         $p3aStaleRefreshed = false;
         if ($DecP3a instanceof Decoder_HTTP2) {
            $oldP3a = time() - 20;
            $IncompleteSinceProp->setValue($DecP3a, $oldP3a);
            $AbortedAtProp->setValue($DecP3a, time() - 11);
            fwrite($PeerP3a, $postJ3);
            $ConnP3a->reading($SockP3a);
            $p3aStaleRefreshed = $IncompleteSinceProp->getValue($DecP3a) >= time() - 1;
         }

         [$ConnP3b, $SockP3b, $PeerP3b] = $make();
         fwrite($PeerP3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnP3b->reading($SockP3b);
         $DecP3b = $ConnP3b->Decoder;
         $p3bAnchoredConnected = false;
         if ($DecP3b instanceof Decoder_HTTP2) {
            $oldP3b = time() - 8;
            $ConnectedAtProp->setValue($DecP3b, $oldP3b);
            $BackdateReadAt($ConnP3b, $oldP3b);
            fwrite($PeerP3b, $postJ1);
            $ConnP3b->reading($SockP3b);
            $p3bAnchoredConnected = $IncompleteSinceProp->getValue($DecP3b) === $oldP3b
               && $ReadReclaim($ConnP3b)['readAt'] === $oldP3b;
         }

         // P4 (R8-PH1 / H-HSC-28): backpressured Encoder_HTTP2::frame() & SSE::write() park bytes on Stream
         [$ConnP4a, $SockP4a, $PeerP4a] = $make();
         fwrite($PeerP4a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnP4a->reading($SockP4a);
         $DecP4a = $ConnP4a->Decoder;
         $p4aFrameParked = false;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('B', 65_536));
         if ($DecP4a instanceof Decoder_HTTP2) {
            $ConnP4a->pendingBuffer = 'queued';
            $ConnP4a->writeRegistered = true;
            fwrite($PeerP4a, $getHttp3);
            $ConnP4a->reading($SockP4a);
            $p4aFrameParked = isSet($DecP4a->Streams[3])
               && strlen($DecP4a->Streams[3]->backlog) === 65_536
               && strlen($ConnP4a->pendingBuffer) < 4096;
            $ConnP4a->pendingBuffer = '';
            $ConnP4a->writeRegistered = false;
         }

         [$ConnP4b, $SockP4b, $PeerP4b] = $make();
         $SseRefP4b = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefP4b): Response {
            $Res->SSE->open();
            $SseRefP4b = $Res->SSE;

            return $Res;
         };
         fwrite($PeerP4b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnP4b->reading($SockP4b);
         $DecP4b = $ConnP4b->Decoder;
         $p4bSseParked = false;
         if ($DecP4b instanceof Decoder_HTTP2 && $SseRefP4b instanceof SSE && isSet($DecP4b->Streams[1])) {
            $ConnP4b->pendingBuffer = 'queued';
            $ConnP4b->writeRegistered = true;
            $SseRefP4b->send(str_repeat('E', 4096));
            $p4bSseParked = strlen($DecP4b->Streams[1]->backlog) >= 4096
               && $ConnP4b->pendingBuffer === 'queued';
            $ConnP4b->pendingBuffer = '';
            $ConnP4b->writeRegistered = false;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // P5 (R8-M1 + R8-M2): single isolated RST_STREAM leaves abortedAt=0 (2nd latches it),
         // and RST_STREAM never advances Tier 2(d) readAt forward
         [$ConnP5a, $SockP5a, $PeerP5a] = $make();
         fwrite($PeerP5a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1 . $postJ3);
         $ConnP5a->reading($SockP5a);
         $DecP5a = $ConnP5a->Decoder;
         $p5aSingleRstSpared = false;
         if ($DecP5a instanceof Decoder_HTTP2) {
            fwrite($PeerP5a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnP5a->reading($SockP5a);
            $afterOne = $AbortedAtProp->getValue($DecP5a) === 0;
            fwrite($PeerP5a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnP5a->reading($SockP5a);
            $p5aSingleRstSpared = $afterOne && $AbortedAtProp->getValue($DecP5a) > 0;
         }

         [$ConnP5b, $SockP5b, $PeerP5b] = $make();
         fwrite($PeerP5b, HTTP2::PREFACE . $zeroWin . $getHttp . $postJ3);
         $ConnP5b->reading($SockP5b);
         $DecP5b = $ConnP5b->Decoder;
         $p5bNoForwardReadAt = false;
         if ($DecP5b instanceof Decoder_HTTP2) {
            $oldP5b = time() - 10;
            $newerP5b = time() - 2;
            $StalledSinceProp->setValue($DecP5b, $oldP5b);
            $IncompleteSinceProp->setValue($DecP5b, $newerP5b);
            $BackdateReadAt($ConnP5b, $oldP5b);
            $AbortedAtProp->setValue($DecP5b, time());
            fwrite($PeerP5b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnP5b->reading($SockP5b);
            $p5bNoForwardReadAt = $DecP5b->opened === 1
               && $ReadReclaim($ConnP5b)['readAt'] === $oldP5b;
         }

         // P6 (R8-L2): growing short SSE backlog widens head to 16 B, replacing backlog invalidates cursor
         [$ConnP6, $SockP6, $PeerP6] = $make();
         fwrite($PeerP6, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnP6->reading($SockP6);
         $DecP6 = $ConnP6->Decoder;
         $p6CursorSafety = false;
         if ($DecP6 instanceof Decoder_HTTP2 && isSet($DecP6->Streams[1])) {
            $StP6 = $DecP6->Streams[1];
            $StP6->sustained = true;
            $StP6->backlog = '0123456789'; // 10 bytes (< 16)
            $StP6->window = 2;
            $DecP6->window = 65_535;
            $Drain->invoke($DecP6, $StP6, 1, 65_536);
            $StP6->backlog .= 'ABCDEFGHIJKLMNOPQRST'; // 30 bytes
            $StP6->window = 2;
            $Drain->invoke($DecP6, $StP6, 1, 65_536);
            $offP6 = $BacklogOffsetsProp->getValue($DecP6);
            $widenedHead = isSet($offP6[1])
               && $offP6[1]['offset'] === 4
               && $offP6[1]['head'] === '0123456789ABCDEF';
            // Replace backlog with different prefix: stale cursor must reset cleanly
            $StP6->backlog = 'ZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ';
            $StP6->window = 4;
            [$framesP6, ] = $Drain->invoke($DecP6, $StP6, 1, 65_536);
            $p6CursorSafety = $widenedHead
               && substr($framesP6, 9, 4) === 'ZZZZ';
         }

         yield new Assertion(description: 'P) Round 8 fixes hold: RST+GET cycling guard, SSE 25% compaction, concurrent upload refresh, stale incompleteSince, backpressured frame & SSE, single-RST grace, no forward readAt, cursor safety')
            ->expect([
               'p1a_cycling_blocked' => $p1aCyclingBlocked,
               'p1b_no_tier3' => $p1bNoTier3,
               'p1c_sibling_incomplete' => $p1cSiblingIncomplete,
               'p2a_sse_25pct' => $p2aSse25Pct,
               'p2b_upload_with_download' => $p2bUploadWithDownload,
               'p3a_stale_refreshed' => $p3aStaleRefreshed,
               'p3b_anchored_connected' => $p3bAnchoredConnected,
               'p4a_frame_parked' => $p4aFrameParked,
               'p4b_sse_parked' => $p4bSseParked,
               'p5a_single_rst_spared' => $p5aSingleRstSpared,
               'p5b_no_forward_readat' => $p5bNoForwardReadAt,
               'p6_cursor_safety' => $p6CursorSafety,
            ])
            ->to->be([
               'p1a_cycling_blocked' => true,
               'p1b_no_tier3' => true,
               'p1c_sibling_incomplete' => true,
               'p2a_sse_25pct' => true,
               'p2b_upload_with_download' => true,
               'p3a_stale_refreshed' => true,
               'p3b_anchored_connected' => true,
               'p4a_frame_parked' => true,
               'p4b_sse_parked' => true,
               'p5a_single_rst_spared' => true,
               'p5b_no_forward_readat' => true,
               'p6_cursor_safety' => true,
            ])
            ->assert();

         // @ Q) Round 9 fixes: R9-H1..H4, R9-PH1 (H-HSC-31), R9-M1..M4, R9-PL1, R9-I1
         $StalledAbortedProp = new ReflectionProperty(Decoder_HTTP2::class, 'stalledAborted');
         $BudgetRefusalsProp = new ReflectionProperty(Decoder_HTTP2::class, 'budgetRefusals');
         $BudgetWindowProp = new ReflectionProperty(Decoder_HTTP2::class, 'budgetWindow');
         $headBlock = HPACK::encode([
            [':method', 'HEAD'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'localhost'],
         ]);

         // Q1 (R9-H1): single cancel of a 100 KiB download (>64 KiB already drained) recovers
         // cleanly so subsequent POST upload refreshes incompleteSince AND subsequent SSE close
         // does not trigger GOAWAY(idle timeout)
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnQ1, $SockQ1, $PeerQ1] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('A', 100_000));
         fwrite($PeerQ1, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnQ1->reading($SockQ1);
         while (($dQ1 = @fread($PeerQ1, 65536)) !== false && $dQ1 !== '') {
         }
         $DecQ1 = $ConnQ1->Decoder;
         $q1SingleCancelSpared = false;
         if ($DecQ1 instanceof Decoder_HTTP2) {
            // Single isolated browser cancel after 65,535 B drained
            fwrite($PeerQ1, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnQ1->reading($SockQ1);
            $q1Cleared = $StalledSinceProp->getValue($DecQ1) === 0
               && $StalledAbortedProp->getValue($DecQ1) === false
               && $ReadReclaim($ConnQ1)['reclaimIdle'] === true;
            // Path A: subsequent active POST refreshes incompleteSince on 4 KiB DATA
            fwrite($PeerQ1, $postJ3);
            $ConnQ1->reading($SockQ1);
            $oldQ1 = time() - 8;
            $IncompleteSinceProp->setValue($DecQ1, $oldQ1);
            fwrite($PeerQ1, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 4096)));
            $ConnQ1->reading($SockQ1);
            $q1UploadOk = $IncompleteSinceProp->getValue($DecQ1) > $oldQ1;
            // Path B: subsequent SSE stream closing via RST_STREAM does NOT kill connection
            fwrite($PeerQ1, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnQ1->reading($SockQ1);
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $Res->SSE->open();

               return $Res;
            };
            $get5Q1 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
            fwrite($PeerQ1, $get5Q1);
            $ConnQ1->reading($SockQ1);
            fwrite($PeerQ1, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value)));
            $ConnQ1->reading($SockQ1);
            $q1SingleCancelSpared = $q1Cleared && $q1UploadOk && $ConnQ1->rejected === false;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Q2 (R9-H3): RST_STREAM + HEAD + GET (and RST_STREAM + 2-byte GET + WU(2)) cannot clear
         // stalledSince/idleDeadline, and RST + HEAD + POST during abort cooldown keeps incompleteSince
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnQ2a, $SockQ2a, $PeerQ2a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('B', 32_768));
         fwrite($PeerQ2a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnQ2a->reading($SockQ2a);
         $DecQ2a = $ConnQ2a->Decoder;
         $q2aHeadBypassBlocked = false;
         if ($DecQ2a instanceof Decoder_HTTP2) {
            $oldQ2a = time() - 3;
            $StreamAtProp->setValue($DecQ2a, $oldQ2a);
            $StalledSinceProp->setValue($DecQ2a, $oldQ2a);
            $BackdateReadAt($ConnQ2a, $oldQ2a);
            $rst1Q2 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
            $head3Q2 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $headBlock);
            $get5Q2 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
            fwrite($PeerQ2a, "{$rst1Q2}{$head3Q2}{$get5Q2}");
            $ConnQ2a->reading($SockQ2a);
            $q2aHeadBypassBlocked = $DecQ2a->opened === 1
               && $StalledSinceProp->getValue($DecQ2a) === $oldQ2a
               && $StalledAbortedProp->getValue($DecQ2a) === true
               && $IdleProp->getValue($DecQ2a) > 0
               && $ReadReclaim($ConnQ2a)['readAt'] === $oldQ2a
               && $ReadReclaim($ConnQ2a)['reclaimIdle'] === false;
         }
         // Attack Trace B: POST + 2x RST (abortedAt latched) + HEAD must NOT clear abortedAt / incompleteSince
         [$ConnQ2b, $SockQ2b, $PeerQ2b] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         fwrite($PeerQ2b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1 . $postJ3);
         $ConnQ2b->reading($SockQ2b);
         $DecQ2b = $ConnQ2b->Decoder;
         $q2bPostHeadBlocked = false;
         if ($DecQ2b instanceof Decoder_HTTP2) {
            $oldQ2b = time() - 8;
            $IncompleteSinceProp->setValue($DecQ2b, $oldQ2b);
            $BackdateReadAt($ConnQ2b, $oldQ2b);
            $rst1Q2b = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
            $rst3Q2b = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value));
            $head5Q2b = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $headBlock);
            fwrite($PeerQ2b, "{$rst1Q2b}{$rst3Q2b}{$head5Q2b}");
            $ConnQ2b->reading($SockQ2b);
            $q2bPostHeadBlocked = $AbortedAtProp->getValue($DecQ2b) > 0
               && $IncompleteSinceProp->getValue($DecQ2b) === $oldQ2b
               && $ReadReclaim($ConnQ2b)['readAt'] === $oldQ2b;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         // Q3 (R9-H4): 2 overlapping zero-window streams alternating RST_STREAM + GET arm idleDeadline
         // while opened > 0 and fail with GOAWAY(NO_ERROR) when expire() fires
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnQ3, $SockQ3, $PeerQ3] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('C', 32_768));
         fwrite($PeerQ3, HTTP2::PREFACE . $zeroWin . $getHttp . $getHttp3);
         $ConnQ3->reading($SockQ3);
         $DecQ3 = $ConnQ3->Decoder;
         $q3OverlapGuarded = false;
         if ($DecQ3 instanceof Decoder_HTTP2) {
            $oldQ3 = time() - 3;
            $StreamAtProp->setValue($DecQ3, $oldQ3);
            $StalledSinceProp->setValue($DecQ3, $oldQ3);
            $rst1Q3 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value));
            $get5Q3 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
            fwrite($PeerQ3, "{$rst1Q3}{$get5Q3}");
            $ConnQ3->reading($SockQ3);
            $armedWhileOpen = $DecQ3->opened === 2
               && $StalledAbortedProp->getValue($DecQ3) === true
               && $IdleProp->getValue($DecQ3) > 0
               && $TimerProp->getValue($DecQ3) > 0;
            $IdleProp->setValue($DecQ3, (int) hrtime(true) - 1);
            $expiredQ3 = $Expire->invoke($DecQ3);
            $q3OverlapGuarded = $armedWhileOpen
               && $expiredQ3 === true
               && $ConnQ3->rejected === true
               && $readGoaway($PeerQ3) === Errors::None->value;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Q4 (R9-PH1 / H-HSC-31 + R9-H2): >max(256, $streams*2) response-budget refusals in 10 s
         // terminate with GOAWAY(ENHANCE_YOUR_CALM) without writing frames post-reject, and permit()
         // triggering guard()->fail() returns cleanly without aborting lingering close
         $oldMaxPendingQ4 = TCP_Server_CLI::$maxPendingBytes;
         [$ConnQ4a, $SockQ4a, $PeerQ4a] = $make();
         fwrite($PeerQ4a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnQ4a->reading($SockQ4a);
         while (($dQ4a = @fread($PeerQ4a, 65536)) !== false && $dQ4a !== '') {
         }
         $DecQ4a = $ConnQ4a->Decoder;
         $q4aCurbCapped = false;
         if ($DecQ4a instanceof Decoder_HTTP2) {
            $BudgetWindowProp->setValue($DecQ4a, time());
            $BudgetRefusalsProp->setValue($DecQ4a, max(256, Decoder_HTTP2::$streams * 2));
            TCP_Server_CLI::$maxPendingBytes = 65_536;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('X', 200_000));
            fwrite($PeerQ4a, $getHttp3);
            $ConnQ4a->reading($SockQ4a);
            $q4aCurbCapped = $ConnQ4a->rejected === true
               && $ConnQ4a->status === Connections::STATUS_ESTABLISHED
               && $ConnQ4a->lingering > 0
               && $readGoaway($PeerQ4a) === Errors::EnhanceYourCalm->value;
         }
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingQ4;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Q5 (R9-M1 + R9-M3 + R9-M4 + R9-PL1):
         //   - pump() preserves sibling completion alongside a drainFailed file stream (no clobber)
         //   - guard() re-arms watch() when idleDeadline !== 0 is already set
         //   - park(false) with stalledSince > 0 and incomplete stream clamps readAt to min(incomplete, stalled)
         //   - pump() finishing exact DATA_BATCH does NOT schedule a redundant turn
         [$ConnQ5a, $SockQ5a, $PeerQ5a] = $make();
         fwrite($PeerQ5a, HTTP2::PREFACE . $zeroWin . $getHttp . $getHttp3);
         $ConnQ5a->reading($SockQ5a);
         $DecQ5a = $ConnQ5a->Decoder;
         $q5aSiblingOk = false;
         if ($DecQ5a instanceof Decoder_HTTP2 && isSet($DecQ5a->Streams[1], $DecQ5a->Streams[3])) {
            $DecQ5a->Streams[1]->backlog = str_repeat('G', 20_000);
            $DecQ5a->Streams[1]->window = 20_000;
            $DecQ5a->Streams[3]->backlog = '';
            $DecQ5a->Streams[3]->chunks = [
               ['file' => '/nonexistent/bootgly_r9_missing_file.bin', 'offset' => 0, 'length' => 100, 'position' => 0],
            ];
            $DecQ5a->Streams[3]->chunk = 0;
            $DecQ5a->Streams[3]->window = 100;
            $DecQ5a->window = 65_535;
            $Pump->invoke($DecQ5a, $ConnQ5a);
            $q5aSiblingOk = $DecQ5a->opened === 0
               && $DispatchedProp->getValue($DecQ5a) === true
               && $StalledSinceProp->getValue($DecQ5a) === 0;
         }

         [$ConnQ5b, $SockQ5b, $PeerQ5b] = $make();
         fwrite($PeerQ5b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnQ5b->reading($SockQ5b);
         $DecQ5b = $ConnQ5b->Decoder;
         $q5bAnchorAndTimer = false;
         if ($DecQ5b instanceof Decoder_HTTP2) {
            $oldStalled = time() - 12;
            $newerInc = time() - 2;
            $StalledSinceProp->setValue($DecQ5b, $oldStalled);
            $IncompleteSinceProp->setValue($DecQ5b, $newerInc);
            Closure::bind(static function (Packages $P, Decoder_HTTP2 $D): void {
               $D->unmark($P);
            }, null, Decoder_HTTP2::class)($ConnQ5b, $DecQ5b);
            $Park->invoke($DecQ5b, false, 0, false);
            $clampedAnchor = $ReadReclaim($ConnQ5b)['readAt'] === $oldStalled;
            // R9-M3: guard() with pre-existing non-expired idleDeadline re-arms $timer
            fwrite($PeerQ5b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnQ5b->reading($SockQ5b);
            $TimerProp->setValue($DecQ5b, 0);
            $IdleProp->setValue($DecQ5b, (int) hrtime(true) + 5_000_000_000);
            Closure::bind(static function (Decoder_HTTP2 $D, Packages $P): void {
               $D->guard($P);
            }, null, Decoder_HTTP2::class)($DecQ5b, $ConnQ5b);
            $q5bAnchorAndTimer = $clampedAnchor && $TimerProp->getValue($DecQ5b) > 0;
         }

         // Q6 (R9-PL1 + R9-I1): exact DATA_BATCH final drain skips schedule(); zero-window SSE::write() skips empty writing()
         [$ConnQ6a, $SockQ6a, $PeerQ6a] = $make();
         fwrite($PeerQ6a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnQ6a->reading($SockQ6a);
         $DecQ6a = $ConnQ6a->Decoder;
         $q6aNoRedundantSchedule = false;
         if ($DecQ6a instanceof Decoder_HTTP2 && isSet($DecQ6a->Streams[1])) {
            $DecQ6a->Streams[1]->backlog = str_repeat('Z', Decoder_HTTP2::DATA_BATCH - 9);
            $DecQ6a->Streams[1]->window = Decoder_HTTP2::DATA_BATCH;
            $DecQ6a->window = Decoder_HTTP2::DATA_BATCH;
            $DecQ6a->Remote->frame = Decoder_HTTP2::DATA_BATCH;
            $ScheduledProp->setValue($DecQ6a, false);
            $Pump->invoke($DecQ6a, $ConnQ6a);
            $q6aNoRedundantSchedule = $DecQ6a->opened === 0
               && $ScheduledProp->getValue($DecQ6a) === false;
         }

         [$ConnQ6b, $SockQ6b, $PeerQ6b] = $make();
         $SseRefQ6b = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefQ6b): Response {
            $Res->SSE->open();
            $SseRefQ6b = $Res->SSE;

            return $Res;
         };
         fwrite($PeerQ6b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnQ6b->reading($SockQ6b);
         $DecQ6b = $ConnQ6b->Decoder;
         $q6bSseZeroWinNoSchedule = false;
         if ($DecQ6b instanceof Decoder_HTTP2 && $SseRefQ6b instanceof SSE) {
            $ScheduledProp->setValue($DecQ6b, false);
            $SseRefQ6b->send('hello-zero-win');
            $q6bSseZeroWinNoSchedule = $ScheduledProp->getValue($DecQ6b) === false
               && strlen($DecQ6b->Streams[1]->backlog) > 0;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'Q) Round 9 fixes hold: single-cancel recovery, HEAD/tiny-body & overlap stall guards, H-HSC-31 curb & linger safety, pump/guard/anchor & schedule hygiene')
            ->expect([
               'q1_single_cancel_spared' => $q1SingleCancelSpared,
               'q2a_head_bypass_blocked' => $q2aHeadBypassBlocked,
               'q2b_post_head_blocked' => $q2bPostHeadBlocked,
               'q3_overlap_guarded' => $q3OverlapGuarded,
               'q4a_curb_capped' => $q4aCurbCapped,
               'q5a_sibling_ok' => $q5aSiblingOk,
               'q5b_anchor_and_timer' => $q5bAnchorAndTimer,
               'q6a_no_redundant_schedule' => $q6aNoRedundantSchedule,
               'q6b_sse_zero_win_no_schedule' => $q6bSseZeroWinNoSchedule,
            ])
            ->to->be([
               'q1_single_cancel_spared' => true,
               'q2a_head_bypass_blocked' => true,
               'q2b_post_head_blocked' => true,
               'q3_overlap_guarded' => true,
               'q4a_curb_capped' => true,
               'q5a_sibling_ok' => true,
               'q5b_anchor_and_timer' => true,
               'q6a_no_redundant_schedule' => true,
               'q6b_sse_zero_win_no_schedule' => true,
            ])
            ->assert();

         // @ R) Round 10 fixes: R10-H1 (Flow A & Flow B), R10-H2 (no swallowed response),
         //   R10-H3 (resume/decode guard after backpressure), R10-PH1 (SSE::abort curb),
         //   R10-M2 (DATA cannot advance past stalledSince), R10-M3 (expire != browser cancel),
         //   R10-PM1 (curb controlWrote/guard), R10-PL1 (reset charges count before park)

         // R1a (R10-H1 Flow A): 70 KiB + 100 KiB downloads, single cancel of stream 3 while
         // stream 1 has 4,465 B parked does NOT latch stalledAborted; draining stream 1 recovers
         [$ConnR1a, $SockR1a, $PeerR1a] = $make();
         $r1aSizes = [1 => 70_000, 3 => 100_000];
         $r1aIdx = 0;
         SAPI::$Handler = static function (Request $R, Response $Res) use ($r1aSizes, &$r1aIdx): Response {
            $r1aIdx++;
            $sz = $r1aIdx === 1 ? $r1aSizes[1] : $r1aSizes[3];

            return $Res(body: str_repeat('F', $sz));
         };
         fwrite($PeerR1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp . $getHttp3);
         $ConnR1a->reading($SockR1a);
         while (($dR1a = @fread($PeerR1a, 65536)) !== false && $dR1a !== '') {
         }
         $DecR1a = $ConnR1a->Decoder;
         $r1aFlowAOk = false;
         if ($DecR1a instanceof Decoder_HTTP2) {
            fwrite($PeerR1a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnR1a->reading($SockR1a);
            $afterCancel = $DecR1a->opened === 1 && $StalledAbortedProp->getValue($DecR1a) === false;
            fwrite(
               $PeerR1a,
               Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_535))
               . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 65_535))
            );
            $ConnR1a->reading($SockR1a);
            while (($dR1a = @fread($PeerR1a, 65536)) !== false && $dR1a !== '') {
            }
            $r1aFlowAOk = $afterCancel
               && $DecR1a->opened === 0
               && $StalledSinceProp->getValue($DecR1a) === 0
               && $StalledAbortedProp->getValue($DecR1a) === false
               && $ReadReclaim($ConnR1a)['reclaimIdle'] === true;
         }

         // R1b (R10-H1 Flow B): 60 KiB completes ($window=5,535), 20 KiB parks after draining 5,535 B,
         // single RST_STREAM(3) recovers cleanly to Tier 3 without latching stalledAborted
         [$ConnR1b, $SockR1b, $PeerR1b] = $make();
         $r1bIdx = 0;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$r1bIdx): Response {
            $r1bIdx++;

            return $Res(body: str_repeat('G', $r1bIdx === 1 ? 60_000 : 20_000));
         };
         fwrite($PeerR1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp . $getHttp3);
         $ConnR1b->reading($SockR1b);
         while (($dR1b = @fread($PeerR1b, 65536)) !== false && $dR1b !== '') {
         }
         $DecR1b = $ConnR1b->Decoder;
         $r1bFlowBOk = false;
         if ($DecR1b instanceof Decoder_HTTP2) {
            fwrite($PeerR1b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnR1b->reading($SockR1b);
            $r1bFlowBOk = $DecR1b->opened === 0
               && $StalledSinceProp->getValue($DecR1b) === 0
               && $StalledAbortedProp->getValue($DecR1b) === false
               && $ReadReclaim($ConnR1b)['reclaimIdle'] === true;
         }

         // R2 (R10-H2): completed small response when park(true) triggers guard()->fail() is NOT swallowed
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnR2, $SockR2, $PeerR2] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('M', 32_768));
         fwrite($PeerR2, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnR2->reading($SockR2);
         fwrite($PeerR2, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $ConnR2->reading($SockR2);
         while (($dR2 = @fread($PeerR2, 65536)) !== false && $dR2 !== '') {
         }
         $DecR2 = $ConnR2->Decoder;
         $r2ResponsePreserved = false;
         if ($DecR2 instanceof Decoder_HTTP2) {
            $DecR2->window = 65_535;
            $DecR2->Remote->window = 65_535;
            SAPI::$Handler = static function (Request $R, Response $Res) use ($DecR2, $IdleProp): Response {
               // Simulate idleDeadline expiring while synchronous handler runs
               $IdleProp->setValue($DecR2, (int) hrtime(true) - 1);

               return $Res(body: 'SAVED_ORDER');
            };
            fwrite($PeerR2, $getHttp3);
            $ConnR2->reading($SockR2);
            $wireR2 = '';
            while (($chR2 = @fread($PeerR2, 65536)) !== false && $chR2 !== '') {
               $wireR2 .= $chR2;
            }
            $posBody = strpos($wireR2, 'SAVED_ORDER');
            $posGoaway = strpos($wireR2, Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 3, Errors::None->value) . 'idle timeout'));
            $r2ResponsePreserved = $ConnR2->rejected === true
               && $posBody !== false
               && $posGoaway !== false
               && $posBody < $posGoaway;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // R3 (R10-H3): transient backpressure across idleDeadline -> expire() clears idleDeadline=0,
         // then resume() immediately enforces guard() once pendingBuffer clears; PING also hits guard()
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnR3, $SockR3, $PeerR3] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('N', 32_768));
         fwrite($PeerR3, HTTP2::PREFACE . $zeroWin . $postJ1 . $getHttp3);
         $ConnR3->reading($SockR3);
         $DecR3 = $ConnR3->Decoder;
         $r3ResumeGuarded = false;
         if ($DecR3 instanceof Decoder_HTTP2) {
            $oldR3 = time() - 10;
            $StreamAtProp->setValue($DecR3, $oldR3);
            $StalledSinceProp->setValue($DecR3, $oldR3);
            $ConnR3->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '00000000');
            $ConnR3->writeRegistered = true;
            fwrite($PeerR3, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnR3->reading($SockR3);
            $IdleProp->setValue($DecR3, (int) hrtime(true) - 1);
            $Expire->invoke($DecR3);
            $clearedUnderBp = $IdleProp->getValue($DecR3) === 0 && $ConnR3->rejected === false;
            $ConnR3->pendingBuffer = '';
            $ConnR3->writeRegistered = false;
            $DecR3->resume();
            $r3ResumeGuarded = $clearedUnderBp
               && $ConnR3->rejected === true
               && $readGoaway($PeerR3) === Errors::None->value;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // R4 (R10-PH1 / H-HSC-31): SSE::abort() charges curb() and fails GOAWAY(ENHANCE_YOUR_CALM)
         [$ConnR4, $SockR4, $PeerR4] = $make();
         $SseRefR4 = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefR4): Response {
            $Res->SSE->open();
            $SseRefR4 = $Res->SSE;

            return $Res;
         };
         fwrite($PeerR4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnR4->reading($SockR4);
         while (($dR4 = @fread($PeerR4, 65536)) !== false && $dR4 !== '') {
         }
         $DecR4 = $ConnR4->Decoder;
         $r4SseCurbed = false;
         if ($DecR4 instanceof Decoder_HTTP2 && $SseRefR4 instanceof SSE) {
            $BudgetWindowProp->setValue($DecR4, time());
            $BudgetRefusalsProp->setValue($DecR4, max(256, Decoder_HTTP2::$streams * 2));
            $SseAbort->invoke($SseRefR4);
            $r4SseCurbed = $ConnR4->rejected === true
               && $readGoaway($PeerR4) === Errors::EnhanceYourCalm->value;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // R5 (R10-M2 + R10-M3 + R10-PM1):
         //   - 4 KiB DATA after zero-window RST_STREAM does NOT advance readAt past stalledSince
         //   - server-forced expire() output stall sets stalledAborted=true even when stalledProgressed=true
         //   - undispatched permit()===false sets controlWrote=true and arms idleDeadline via curb()
         [$ConnR5a, $SockR5a, $PeerR5a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('K', 32_768));
         fwrite($PeerR5a, HTTP2::PREFACE . $zeroWin . $getHttp . $postJ3);
         $ConnR5a->reading($SockR5a);
         $DecR5a = $ConnR5a->Decoder;
         $r5aNoAdvance = false;
         if ($DecR5a instanceof Decoder_HTTP2) {
            $oldR5a = time() - 8;
            $StalledSinceProp->setValue($DecR5a, $oldR5a);
            $IncompleteSinceProp->setValue($DecR5a, $oldR5a);
            $BackdateReadAt($ConnR5a, $oldR5a);
            fwrite($PeerR5a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnR5a->reading($SockR5a);
            fwrite($PeerR5a, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 4096)));
            $ConnR5a->reading($SockR5a);
            $r5aNoAdvance = $ReadReclaim($ConnR5a)['readAt'] === $oldR5a
               && $StalledAbortedProp->getValue($DecR5a) === true;
         }

         [$ConnR5b, $SockR5b, $PeerR5b] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('L', 100_000));
         fwrite($PeerR5b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnR5b->reading($SockR5b);
         while (($dR5b = @fread($PeerR5b, 65536)) !== false && $dR5b !== '') {
         }
         $DecR5b = $ConnR5b->Decoder;
         $r5bExpireNotCancel = false;
         if ($DecR5b instanceof Decoder_HTTP2 && isSet($DecR5b->Streams[1])) {
            $DecR5b->Streams[1]->drained = time() - 60;
            $Expire->invoke($DecR5b);
            $r5bExpireNotCancel = $DecR5b->opened === 0
               && $StalledAbortedProp->getValue($DecR5b) === true
               && $StalledSinceProp->getValue($DecR5b) > 0
               && $ReadReclaim($ConnR5b)['reclaimIdle'] === false;
         }

         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnR5c, $SockR5c, $PeerR5c] = $make();
         TCP_Server_CLI::$maxPendingBytes = 65_536;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('P', 200_000));
         fwrite($PeerR5c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnR5c->reading($SockR5c);
         $DecR5c = $ConnR5c->Decoder;
         $r5cPermitGuarded = $DecR5c instanceof Decoder_HTTP2
            && $DecR5c->opened === 0
            && $ControlWroteProp->getValue($DecR5c) === true
            && $IdleProp->getValue($DecR5c) > 0;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'R) Round 10 fixes hold: Flow A/B single-cancel grace, no swallowed response on guard fail, resume guard after backpressure, SSE::abort curb, M2/M3/PM1 invariants')
            ->expect([
               'r1a_flow_a_ok' => $r1aFlowAOk,
               'r1b_flow_b_ok' => $r1bFlowBOk,
               'r2_response_preserved' => $r2ResponsePreserved,
               'r3_resume_guarded' => $r3ResumeGuarded,
               'r4_sse_curbed' => $r4SseCurbed,
               'r5a_no_advance' => $r5aNoAdvance,
               'r5b_expire_not_cancel' => $r5bExpireNotCancel,
               'r5c_permit_guarded' => $r5cPermitGuarded,
            ])
            ->to->be([
               'r1a_flow_a_ok' => true,
               'r1b_flow_b_ok' => true,
               'r2_response_preserved' => true,
               'r3_resume_guarded' => true,
               'r4_sse_curbed' => true,
               'r5a_no_advance' => true,
               'r5b_expire_not_cancel' => true,
               'r5c_permit_guarded' => true,
            ])
            ->assert();

         // @ S) Round 11 fixes: R11-H1 (deferred Ownership detach before park),
         //   R11-M1 (windowProgressed scope + coalesced SETTINGS+RST), R11-M2 (SSE::open HEAD /
         //   SSE::close atomic outbox + pump/resume pumping gate), R11-M3 (SSE >=16KiB clears stall),
         //   R11-L1 (decode() flush post-check), R11-PL1 (refuse() count before deny)
         $WindowProgressedProp = new ReflectionProperty(Decoder_HTTP2::class, 'windowProgressed');
         $StalledProgressedProp = new ReflectionProperty(Decoder_HTTP2::class, 'stalledProgressed');
         $ChurnProp = new ReflectionProperty(Decoder_HTTP2::class, 'churn');
         $SinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'since');

         // S1a (R11-H1 parked): deferred frame() detaches Connection ownership before park()
         // so expired idleDeadline fires GOAWAY(NO_ERROR) and cancels $Cancellation via Stream
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnS1a, $SockS1a, $PeerS1a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('D', 32_768));
         fwrite($PeerS1a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnS1a->reading($SockS1a);
         fwrite($PeerS1a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $ConnS1a->reading($SockS1a);
         while (($dS1a = @fread($PeerS1a, 65536)) !== false && $dS1a !== '') {
         }
         $DecS1a = $ConnS1a->Decoder;
         $s1aDeferredParkGuarded = false;
         if ($DecS1a instanceof Decoder_HTTP2) {
            $CancelS1a = new Cancellation;
            $ResS1a = new Response;
            $ReqS1a = new Request;
            $ReqS1a->method = 'GET';
            $ReqS1a->stream = 3;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $Res->deferred = true;

               return $Res;
            };
            fwrite($PeerS1a, $getHttp3);
            $ConnS1a->reading($SockS1a);
            if (isSet($DecS1a->Streams[3])) {
               $StS1a = $DecS1a->Streams[3];
               Ownership::attach($ConnS1a->Connection, $CancelS1a);
               Ownership::attach($StS1a, $CancelS1a);
               $IdleProp->setValue($DecS1a, (int) hrtime(true) - 1);
               $ResS1a(body: str_repeat('Q', 32_768));
               $lenS1a = null;
               $rawS1a = Encoder_HTTP2::frame($ResS1a, 200, $ReqS1a, [], $ConnS1a, $lenS1a, $CancelS1a);
               $s1aDeferredParkGuarded = $rawS1a === ''
                  && $ConnS1a->rejected === true
                  && $CancelS1a->cancelled === true
                  && $readGoaway($PeerS1a) === Errors::None->value;
            }
         }

         // S1b & S1c (R11-H1 completed): completed deferred frame() detaches own Connection ownership
         // (fires GOAWAY after staged response) while a sibling active Ownership still spares connection
         [$ConnS1b, $SockS1b, $PeerS1b] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('D', 32_768));
         fwrite($PeerS1b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnS1b->reading($SockS1b);
         fwrite($PeerS1b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $ConnS1b->reading($SockS1b);
         while (($dS1b = @fread($PeerS1b, 65536)) !== false && $dS1b !== '') {
         }
         $DecS1b = $ConnS1b->Decoder;
         $s1bDeferredCompleteGuarded = false;
         if ($DecS1b instanceof Decoder_HTTP2) {
            $DecS1b->window = 65_535;
            $DecS1b->Remote->window = 65_535;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $Res->deferred = true;

               return $Res;
            };
            fwrite($PeerS1b, $getHttp3);
            $ConnS1b->reading($SockS1b);
            if (isSet($DecS1b->Streams[3])) {
               $CancelS1b = new Cancellation;
               $StS1b = $DecS1b->Streams[3];
               Ownership::attach($ConnS1b->Connection, $CancelS1b);
               Ownership::attach($StS1b, $CancelS1b);
               $IdleProp->setValue($DecS1b, (int) hrtime(true) - 1);
               $ResS1b = new Response;
               $ResS1b(body: 'DEFERRED_OK');
               $ReqS1b = new Request;
               $ReqS1b->method = 'GET';
               $ReqS1b->stream = 3;
               $lenS1b = null;
               $rawS1b = Encoder_HTTP2::frame($ResS1b, 200, $ReqS1b, [], $ConnS1b, $lenS1b, $CancelS1b);
               $wireS1b = '';
               while (($chS1b = @fread($PeerS1b, 65536)) !== false && $chS1b !== '') {
                  $wireS1b .= $chS1b;
               }
               $posBodyS1b = strpos($wireS1b, 'DEFERRED_OK');
               $posGoawayS1b = strpos($wireS1b, Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 3, Errors::None->value) . 'idle timeout'));
               $s1bDeferredCompleteGuarded = $rawS1b === ''
                  && $ConnS1b->rejected === true
                  && $CancelS1b->cancelled === false
                  && $posBodyS1b !== false
                  && $posGoawayS1b !== false
                  && $posBodyS1b < $posGoawayS1b;
            }
         }

         [$ConnS1c, $SockS1c, $PeerS1c] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('D', 32_768));
         fwrite($PeerS1c, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnS1c->reading($SockS1c);
         fwrite($PeerS1c, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $ConnS1c->reading($SockS1c);
         while (($dS1c = @fread($PeerS1c, 65536)) !== false && $dS1c !== '') {
         }
         $DecS1c = $ConnS1c->Decoder;
         $s1cSiblingSpared = false;
         if ($DecS1c instanceof Decoder_HTTP2) {
            $DecS1c->window = 65_535;
            $DecS1c->Remote->window = 65_535;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               $Res->deferred = true;

               return $Res;
            };
            fwrite($PeerS1c, $getHttp3);
            $ConnS1c->reading($SockS1c);
            if (isSet($DecS1c->Streams[3])) {
               $CancelS1c = new Cancellation;
               $SiblingS1c = new Cancellation;
               $StS1c = $DecS1c->Streams[3];
               Ownership::attach($ConnS1c->Connection, $CancelS1c);
               Ownership::attach($ConnS1c->Connection, $SiblingS1c);
               Ownership::attach($StS1c, $CancelS1c);
               $IdleProp->setValue($DecS1c, (int) hrtime(true) - 1);
               $ResS1c = new Response;
               $ResS1c(body: 'SIBLING_ALIVE');
               $ReqS1c = new Request;
               $ReqS1c->method = 'GET';
               $ReqS1c->stream = 3;
               $lenS1c = null;
               $rawS1c = Encoder_HTTP2::frame($ResS1c, 200, $ReqS1c, [], $ConnS1c, $lenS1c, $CancelS1c);
               Ownership::detach($ConnS1c->Connection, $SiblingS1c);
               $s1cSiblingSpared = $ConnS1c->rejected === false
                  && strpos($rawS1c, 'SIBLING_ALIVE') !== false;
            }
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // S2a & S2b (R11-M1): 60 KiB completes ($window=5,535), then SETTINGS(0)+GET+coalesced
         // SETTINGS(1)+RST_STREAM cannot inherit windowProgressed or clear stalledSince;
         // WINDOW_UPDATE >= 16 KiB clears windowProgressed
         [$ConnS2a, $SockS2a, $PeerS2a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('W', 60_000));
         fwrite($PeerS2a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnS2a->reading($SockS2a);
         while (($dS2a = @fread($PeerS2a, 65536)) !== false && $dS2a !== '') {
         }
         $DecS2a = $ConnS2a->Decoder;
         $s2aWindowProgressedBlocked = false;
         if ($DecS2a instanceof Decoder_HTTP2) {
            $after60k = $WindowProgressedProp->getValue($DecS2a) === true
               && $StalledProgressedProp->getValue($DecS2a) === false;
            $oneWin = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', 4, 1));
            $rst3S2a = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value));
            fwrite($PeerS2a, "{$zeroWin}{$getHttp3}");
            $ConnS2a->reading($SockS2a);
            fwrite($PeerS2a, "{$oneWin}{$rst3S2a}");
            $ConnS2a->reading($SockS2a);
            $s2aWindowProgressedBlocked = $after60k
               && $StalledSinceProp->getValue($DecS2a) > 0
               && $StalledAbortedProp->getValue($DecS2a) === true
               && $WindowProgressedProp->getValue($DecS2a) === false;
         }

         [$ConnS2b, $SockS2b, $PeerS2b] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('W', 60_000));
         fwrite($PeerS2b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnS2b->reading($SockS2b);
         while (($dS2b = @fread($PeerS2b, 65536)) !== false && $dS2b !== '') {
         }
         $DecS2b = $ConnS2b->Decoder;
         $s2bWuClears = false;
         if ($DecS2b instanceof Decoder_HTTP2) {
            $beforeWu = $WindowProgressedProp->getValue($DecS2b) === true;
            fwrite($PeerS2b, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_535)));
            $ConnS2b->reading($SockS2b);
            $s2bWuClears = $beforeWu && $WindowProgressedProp->getValue($DecS2b) === false;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // S3a, S3b, S3c (R11-M2): SSE::close(), SSE::open(HEAD), and Decoder_HTTP2::pump()
         // do NOT prematurely GOAWAY when pendingBuffer synchronously drains during final write
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnS3a, $SockS3a, $PeerS3a] = $make();
         $SseRefS3a = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefS3a): Response {
            $Res->SSE->open();
            $SseRefS3a = $Res->SSE;

            return $Res;
         };
         fwrite($PeerS3a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnS3a->reading($SockS3a);
         while (($dS3a = @fread($PeerS3a, 65536)) !== false && $dS3a !== '') {
         }
         $DecS3a = $ConnS3a->Decoder;
         $s3aSseCloseSafe = false;
         if ($DecS3a instanceof Decoder_HTTP2 && $SseRefS3a instanceof SSE) {
            // Simulate stale controlWrote + expired idleDeadline + synchronously drainable pendingBuffer
            $ControlWroteProp->setValue($DecS3a, true);
            $IdleProp->setValue($DecS3a, (int) hrtime(true) - 1);
            $ConnS3a->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '11111111');
            $SseRefS3a->close();
            $s3aSseCloseSafe = $ConnS3a->rejected === false
               && $DecS3a->opened === 0
               && $ReadReclaim($ConnS3a)['reclaimIdle'] === true;
         }

         [$ConnS3b, $SockS3b, $PeerS3b] = $make();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            $Res->SSE->open();

            return $Res;
         };
         fwrite($PeerS3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnS3b->reading($SockS3b);
         while (($dS3b = @fread($PeerS3b, 65536)) !== false && $dS3b !== '') {
         }
         $DecS3b = $ConnS3b->Decoder;
         $s3bSseHeadSafe = false;
         if ($DecS3b instanceof Decoder_HTTP2) {
            $ControlWroteProp->setValue($DecS3b, true);
            $IdleProp->setValue($DecS3b, (int) hrtime(true) - 1);
            $ConnS3b->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '22222222');
            fwrite($PeerS3b, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $headBlock));
            $ConnS3b->reading($SockS3b);
            $s3bSseHeadSafe = $ConnS3b->rejected === false
               && $DecS3b->opened === 0
               && $ReadReclaim($ConnS3b)['reclaimIdle'] === true;
         }

         [$ConnS3c, $SockS3c, $PeerS3c] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('P', 20_000));
         fwrite($PeerS3c, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnS3c->reading($SockS3c);
         while (($dS3c = @fread($PeerS3c, 65536)) !== false && $dS3c !== '') {
         }
         $DecS3c = $ConnS3c->Decoder;
         $s3cPumpSyncDrainSafe = false;
         if ($DecS3c instanceof Decoder_HTTP2 && isSet($DecS3c->Streams[1])) {
            $DecS3c->window = 65_535;
            $DecS3c->Streams[1]->window = 65_535;
            $ControlWroteProp->setValue($DecS3c, true);
            $IdleProp->setValue($DecS3c, (int) hrtime(true) - 1);
            $ConnS3c->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '33333333');
            $Pump->invoke($DecS3c, $ConnS3c);
            $s3cPumpSyncDrainSafe = $ConnS3c->rejected === false
               && $DecS3c->opened === 0
               && $StalledSinceProp->getValue($DecS3c) === 0
               && $ReadReclaim($ConnS3c)['reclaimIdle'] === true;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // S4 (R11-M3): after prior stall, sustained SSE draining >= 16 KiB with empty outputDeadlines
         // clears stalledSince to 0 (keeping stalledProgressed=false) so SSE::close() lands in Tier 3
         [$ConnS4, $SockS4, $PeerS4] = $make();
         $SseRefS4 = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefS4): Response {
            $Res->SSE->open();
            $SseRefS4 = $Res->SSE;

            return $Res;
         };
         fwrite($PeerS4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnS4->reading($SockS4);
         while (($dS4 = @fread($PeerS4, 65536)) !== false && $dS4 !== '') {
         }
         $DecS4 = $ConnS4->Decoder;
         $s4SseClearsStall = false;
         if ($DecS4 instanceof Decoder_HTTP2 && $SseRefS4 instanceof SSE) {
            $StalledSinceProp->setValue($DecS4, time() - 10);
            $StalledAbortedProp->setValue($DecS4, true);
            $SseRefS4->send(str_repeat('S', 18_000));
            $afterDrain = $StalledSinceProp->getValue($DecS4) === 0
               && $StalledProgressedProp->getValue($DecS4) === false
               && $StalledAbortedProp->getValue($DecS4) === false;
            $SseRefS4->close();
            $s4SseClearsStall = $afterDrain
               && $ConnS4->rejected === false
               && $DecS4->opened === 0
               && $ReadReclaim($ConnS4)['reclaimIdle'] === true;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // S5 (R11-L1): decode() returns States::Rejected when flush() synchronously triggers
         // drain() -> resume() -> guard() -> fail()
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnS5, $SockS5, $PeerS5] = $make();
         fwrite($PeerS5, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnS5->reading($SockS5);
         while (($dS5 = @fread($PeerS5, 65536)) !== false && $dS5 !== '') {
         }
         $DecS5 = $ConnS5->Decoder;
         $s5DecodeFlushRejected = false;
         if ($DecS5 instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecS5, time() - 10);
            $ControlWroteProp->setValue($DecS5, true);
            $IdleProp->setValue($DecS5, (int) hrtime(true) - 1);
            // Non-empty pendingBuffer suppresses guard() at decode() line 1171, then flush() drains it
            // synchronously triggering resume() -> guard() -> fail()
            $ConnS5->pendingBuffer = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '55555555');
            $pingS5 = Frame::pack(HTTP2::FRAME_PING, 0, 0, 'abcdefgh');
            $stateS5 = $DecS5->decode($ConnS5, $pingS5, strlen($pingS5));
            $s5DecodeFlushRejected = $stateS5 === States::Rejected
               && $ConnS5->rejected === true
               && $readGoaway($PeerS5) === Errors::None->value;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;

         // S6 (R11-PL1): refuse() charges count() before deny() so hitting the churn cap fails
         // cleanly with GOAWAY(ENHANCE_YOUR_CALM) without trailing canned HEADERS
         [$ConnS6, $SockS6, $PeerS6] = $make();
         fwrite($PeerS6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnS6->reading($SockS6);
         while (($dS6 = @fread($PeerS6, 65536)) !== false && $dS6 !== '') {
         }
         $DecS6 = $ConnS6->Decoder;
         $s6RefuseBeforeDeny = false;
         if ($DecS6 instanceof Decoder_HTTP2) {
            $SinceProp->setValue($DecS6, time());
            $ChurnProp->setValue($DecS6, Decoder_HTTP2::$resets);
            // Unknown HTTP method is refused via Decoder_HTTP2::refuse($stream, 501)
            $unknownMethodBlock = HPACK::encode([
               [':method', 'BREW'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ]);
            fwrite($PeerS6, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $unknownMethodBlock));
            $ConnS6->reading($SockS6);
            $wireS6 = '';
            while (($chS6 = @fread($PeerS6, 65536)) !== false && $chS6 !== '') {
               $wireS6 .= $chS6;
            }
            $goawayFrameS6 = Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 1, Errors::EnhanceYourCalm->value) . 'stream churn');
            $s6RefuseBeforeDeny = $ConnS6->rejected === true
               && $wireS6 === $goawayFrameS6;
         }

         yield new Assertion(description: 'S) Round 11 fixes hold: deferred Ownership detach, windowProgressed isolation, SSE/pump sync-drain safety, SSE 16 KiB stall clear, decode flush post-check, refuse count before deny')
            ->expect([
               's1a_deferred_park_guarded' => $s1aDeferredParkGuarded,
               's1b_deferred_complete_guarded' => $s1bDeferredCompleteGuarded,
               's1c_sibling_spared' => $s1cSiblingSpared,
               's2a_window_progressed_blocked' => $s2aWindowProgressedBlocked,
               's2b_wu_clears' => $s2bWuClears,
               's3a_sse_close_safe' => $s3aSseCloseSafe,
               's3b_sse_head_safe' => $s3bSseHeadSafe,
               's3c_pump_sync_drain_safe' => $s3cPumpSyncDrainSafe,
               's4_sse_clears_stall' => $s4SseClearsStall,
               's5_decode_flush_rejected' => $s5DecodeFlushRejected,
               's6_refuse_before_deny' => $s6RefuseBeforeDeny,
            ])
            ->to->be([
               's1a_deferred_park_guarded' => true,
               's1b_deferred_complete_guarded' => true,
               's1c_sibling_spared' => true,
               's2a_window_progressed_blocked' => true,
               's2b_wu_clears' => true,
               's3a_sse_close_safe' => true,
               's3b_sse_head_safe' => true,
               's3c_pump_sync_drain_safe' => true,
               's4_sse_clears_stall' => true,
               's5_decode_flush_rejected' => true,
               's6_refuse_before_deny' => true,
            ])
            ->assert();

         // @ T) Round 12 fixes: R12-H1 (incomplete POST + PING/rotation idle guard),
         //   R12-H2 (un-aborted zero-window stall + PING/WU(+2) idle guard),
         //   R12-H3 (nested inline defer() parent Ownership detach + rollback),
         //   R12-M1 (pump DATA-only flush does not set controlWrote),
         //   R12-L2-TCP (resume while pumping sets moreData),
         //   R12-PL1-TCP (inline defer cancelled Exchange records null),
         //   R12-PL1-Sec (circular-priority trailer keeps peak/last),
         //   R12-PL2-Sec (expire() charges count() churn cap)
         $CountersProp = new ReflectionProperty(Decoder_HTTP2::class, 'counters');
         $FLAG_PUMPING = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_PUMPING'))->getValue();
         $FLAG_MORE_DATA = (int) (new ReflectionClassConstant(Decoder_HTTP2::class, 'FLAG_MORE_DATA'))->getValue();

         // T1a (R12-H1): incomplete POST + PING + stream rotation (POST 3 + RST 1) arms idleDeadline
         // while opened===1 and fails GOAWAY(NO_ERROR) when expire() fires
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnT1a, $SockT1a, $PeerT1a] = $make();
         fwrite($PeerT1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnT1a->reading($SockT1a);
         while (($dT1a = @fread($PeerT1a, 65536)) !== false && $dT1a !== '') {
         }
         $DecT1a = $ConnT1a->Decoder;
         $t1aIncompletePostGuarded = false;
         if ($DecT1a instanceof Decoder_HTTP2) {
            $armedOnOpen = $DecT1a->opened === 1
               && $IdleProp->getValue($DecT1a) > 0
               && $TimerProp->getValue($DecT1a) > 0;
            $initialIdleT1a = $IdleProp->getValue($DecT1a);
            fwrite($PeerT1a, Frame::pack(HTTP2::FRAME_PING, 0, 0, 't1aping1'));
            $ConnT1a->reading($SockT1a);
            // Coalesced stream rotation: POST(3) + RST(1) keeps opened 1->2->1
            fwrite($PeerT1a, $postJ3 . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
            $ConnT1a->reading($SockT1a);
            while (($dT1a = @fread($PeerT1a, 65536)) !== false && $dT1a !== '') {
            }
            $t1aSnap = max(0, time() - $StreamAtProp->getValue($DecT1a)) * 1_000_000_000;
            $keptDeadline = $DecT1a->opened === 1
               && $IdleProp->getValue($DecT1a) > 0
               && $IdleProp->getValue($DecT1a) >= $initialIdleT1a - $t1aSnap
               && $IdleProp->getValue($DecT1a) <= $initialIdleT1a;
            $IdleProp->setValue($DecT1a, (int) hrtime(true) - 1);
            $expiredT1a = $Expire->invoke($DecT1a);
            $t1aIncompletePostGuarded = $armedOnOpen
               && $keptDeadline
               && $expiredT1a === true
               && $ConnT1a->rejected === true
               && $readGoaway($PeerT1a) === Errors::None->value;
         }

         // T1b (R12-H1 control): active upload sending >= 4 KiB real DATA refreshes incompleteSince
         // and extends idleDeadline cleanly
         [$ConnT1b, $SockT1b, $PeerT1b] = $make();
         fwrite($PeerT1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnT1b->reading($SockT1b);
         $DecT1b = $ConnT1b->Decoder;
         $t1bUpload4kRefreshes = false;
         if ($DecT1b instanceof Decoder_HTTP2) {
            $oldT1b = time() - 4;
            $IncompleteSinceProp->setValue($DecT1b, $oldT1b);
            $oldIdleT1b = (int) hrtime(true) + 500_000_000;
            $IdleProp->setValue($DecT1b, $oldIdleT1b);
            fwrite($PeerT1b, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('U', 4096)));
            $ConnT1b->reading($SockT1b);
            $t1bUpload4kRefreshes = $ConnT1b->rejected === false
               && $IncompleteSinceProp->getValue($DecT1b) > $oldT1b
               && $IdleProp->getValue($DecT1b) > $oldIdleT1b;
         }

         // T1c (R12-H1 snap-back): dispatched connection (old streamAtSec) opening POST(3) then
         // RST_STREAM(3) snaps idleDeadline back to streamAtSec and fails immediately if elapsed
         [$ConnT1c, $SockT1c, $PeerT1c] = $make();
         fwrite($PeerT1c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnT1c->reading($SockT1c);
         while (($dT1c = @fread($PeerT1c, 65536)) !== false && $dT1c !== '') {
         }
         $DecT1c = $ConnT1c->Decoder;
         $t1cPostRstSnapsBack = false;
         if ($DecT1c instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecT1c, time() - 10);
            fwrite($PeerT1c, $postJ3);
            $ConnT1c->reading($SockT1c);
            $aliveOnPost = $ConnT1c->rejected === false && $IdleProp->getValue($DecT1c) > 0;
            fwrite($PeerT1c, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnT1c->reading($SockT1c);
            $t1cPostRstSnapsBack = $aliveOnPost
               && $ConnT1c->rejected === true
               && $readGoaway($PeerT1c) === Errors::None->value;
         }

         // T2 (R12-H2): un-aborted zero-window stall (stalledAborted===false) + PING + rotating
         // GET(3) + WINDOW_UPDATE(1, +2) stays guarded by idleDeadline and fails GOAWAY(NO_ERROR)
         [$ConnT2, $SockT2, $PeerT2] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         fwrite($PeerT2, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnT2->reading($SockT2);
         while (($dT2 = @fread($PeerT2, 65536)) !== false && $dT2 !== '') {
         }
         $DecT2 = $ConnT2->Decoder;
         $t2UnabortedStallGuarded = false;
         if ($DecT2 instanceof Decoder_HTTP2) {
            $armedStall = $DecT2->opened === 1
               && $StalledSinceProp->getValue($DecT2) > 0
               && $StalledAbortedProp->getValue($DecT2) === false
               && $IdleProp->getValue($DecT2) > 0;
            $initialIdleT2 = $IdleProp->getValue($DecT2);
            fwrite($PeerT2, Frame::pack(HTTP2::FRAME_PING, 0, 0, 't2ping00'));
            $ConnT2->reading($SockT2);
            fwrite($PeerT2, $getHttp3 . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 2)));
            $ConnT2->reading($SockT2);
            while (($dT2 = @fread($PeerT2, 65536)) !== false && $dT2 !== '') {
            }
            $stillPinned = $DecT2->opened === 1
               && $StalledAbortedProp->getValue($DecT2) === false
               && $IdleProp->getValue($DecT2) === $initialIdleT2;
            $IdleProp->setValue($DecT2, (int) hrtime(true) - 1);
            $expiredT2 = $Expire->invoke($DecT2);
            $t2UnabortedStallGuarded = $armedStall
               && $stillPinned
               && $expiredT2 === true
               && $ConnT2->rejected === true
               && $readGoaway($PeerT2) === Errors::None->value;
         }

         // T3a (R12-H3): nested inline Response::defer() detaches $Parent from Connection
         // before running child inline so expired idleDeadline fires GOAWAY(NO_ERROR) after response
         [$ConnT3a, $SockT3a, $PeerT3a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('D', 32_768));
         fwrite($PeerT3a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnT3a->reading($SockT3a);
         fwrite($PeerT3a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $ConnT3a->reading($SockT3a);
         while (($dT3a = @fread($PeerT3a, 65536)) !== false && $dT3a !== '') {
         }
         $DecT3a = $ConnT3a->Decoder;
         $t3aNestedDeferGuarded = false;
         if ($DecT3a instanceof Decoder_HTTP2) {
            $DecT3a->window = 65_535;
            $DecT3a->Remote->window = 65_535;
            SAPI::$Handler = static function (Request $R, Response $Res) use ($DecT3a, $IdleProp): Response {
               return $Res->defer(static function (Response $Outer) use ($DecT3a, $IdleProp): void {
                  $IdleProp->setValue($DecT3a, (int) hrtime(true) - 1);
                  $Outer->defer(static function (Response $Inner): void {
                     $Inner(body: 'NESTED_OK');
                  });
               });
            };
            fwrite($PeerT3a, $getHttp3);
            $ConnT3a->reading($SockT3a);
            $wireT3a = '';
            while (($chT3a = @fread($PeerT3a, 65536)) !== false && $chT3a !== '') {
               $wireT3a .= $chT3a;
            }
            $posBodyT3a = strpos($wireT3a, 'NESTED_OK');
            $posGoawayT3a = strpos($wireT3a, Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 3, Errors::None->value) . 'idle timeout'));
            $t3aNestedDeferGuarded = $ConnT3a->rejected === true
               && $posBodyT3a !== false
               && $posGoawayT3a !== false
               && $posBodyT3a < $posGoawayT3a;
         }

         // T3b (R12-H3 rollback): if nested defer() throws before commit (scheduler returns
         // false without settling the child), $Parent is re-attached to Ownership($Connection)
         [$ConnT3b, $SockT3b, $PeerT3b] = $make();
         $t3bParentReattached = false;
         $BaseEventT3b = TCP_Server_CLI::$Event;
         $RejectEventT3b = new class ($Connections) extends Select {
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
            {
               return false;
            }
         };
         SAPI::$Handler = static function (Request $R, Response $Res) use ($ConnT3b, $RejectEventT3b, $BaseEventT3b, &$t3bParentReattached): Response {
            return $Res->defer(static function (Response $Outer) use ($ConnT3b, $RejectEventT3b, $BaseEventT3b, &$t3bParentReattached): void {
               TCP_Server_CLI::$Event = $RejectEventT3b;
               try {
                  $Outer->defer(static function (Response $Inner): void {
                     Fiber::suspend('reject-by-test-scheduler');
                  });
               }
               catch (LogicException) {
                  $t3bParentReattached = Ownership::check($ConnT3b->Connection);
               }
               finally {
                  TCP_Server_CLI::$Event = $BaseEventT3b;
               }
               $Outer(body: 'RECOVERED_PARENT');
            });
         };
         fwrite($PeerT3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnT3b->reading($SockT3b);
         while (($dT3b = @fread($PeerT3b, 65536)) !== false && $dT3b !== '') {
         }
         $t3bParentReattached = $t3bParentReattached && $ConnT3b->rejected === false;

         // T4 (R12-M1): pure-DATA pump() completion during abort-cooldown (churn=2, controlWrote=false,
         // old streamAtSec) does NOT spuriously set controlWrote=true or GOAWAY
         [$ConnT4, $SockT4, $PeerT4] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('T', 8_192));
         fwrite($PeerT4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnT4->reading($SockT4);
         while (($dT4 = @fread($PeerT4, 65536)) !== false && $dT4 !== '') {
         }
         $DecT4 = $ConnT4->Decoder;
         $t4PumpNoSpuriousControlWrote = false;
         if ($DecT4 instanceof Decoder_HTTP2) {
            // Park a 8 KiB response under TCP backpressure (window > 0, stalledSince === 0)
            $ConnT4->pendingBuffer = 'queued';
            $ConnT4->writeRegistered = true;
            fwrite($PeerT4, $getHttp3);
            $ConnT4->reading($SockT4);
            $ConnT4->pendingBuffer = '';
            $ConnT4->writeRegistered = false;
            $StreamAtProp->setValue($DecT4, time() - 20);
            $AbortedAtProp->setValue($DecT4, time());
            $ControlWroteProp->setValue($DecT4, false);
            $StalledSinceProp->setValue($DecT4, 0);
            $IdleProp->setValue($DecT4, 0);
            $DecT4->outbox = '';
            $Pump->invoke($DecT4, $ConnT4);
            $t4PumpNoSpuriousControlWrote = $ConnT4->rejected === false
               && $DecT4->opened === 0
               && $ControlWroteProp->getValue($DecT4) === false;
         }

         // T5 (R12-PL1-Sec): circular-priority trailer HEADERS on stream 1 after stream 3 completed
         // must NOT regress peak or last below 3
         [$ConnT5, $SockT5, $PeerT5] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         fwrite($PeerT5, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1 . $getHttp3);
         $ConnT5->reading($SockT5);
         while (($dT5 = @fread($PeerT5, 65536)) !== false && $dT5 !== '') {
         }
         $DecT5 = $ConnT5->Decoder;
         $t5CircularTrailerKeepsPeak = false;
         if ($DecT5 instanceof Decoder_HTTP2) {
            $trailerPriority = pack('NC', 1, 0); // self-dependency on stream 1
            fwrite(
               $PeerT5,
               Frame::pack(
                  HTTP2::FRAME_HEADERS,
                  HTTP2::FLAG_PRIORITY | HTTP2::FLAG_END_STREAM | HTTP2::FLAG_END_HEADERS,
                  1,
                  $trailerPriority
               )
            );
            $ConnT5->reading($SockT5);
            $t5CircularTrailerKeepsPeak = $ConnT5->rejected === false
               && $DecT5->peak === 3
               && $DecT5->last === 3;
         }

         // T6 (R12-PL2-Sec): expire() stream reset at churn === $resets charges count() and
         // fails with GOAWAY(ENHANCE_YOUR_CALM) without emitting trailing RST_STREAM
         [$ConnT6, $SockT6, $PeerT6] = $make();
         fwrite($PeerT6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnT6->reading($SockT6);
         while (($dT6 = @fread($PeerT6, 65536)) !== false && $dT6 !== '') {
         }
         $DecT6 = $ConnT6->Decoder;
         $t6ExpireChargesCount = false;
         if ($DecT6 instanceof Decoder_HTTP2 && isSet($DecT6->Streams[1])) {
            $SinceProp->setValue($DecT6, time());
            $ChurnProp->setValue($DecT6, Decoder_HTTP2::$resets);
            $DecT6->Streams[1]->deadline = (int) hrtime(true) - 1;
            $IdleProp->setValue($DecT6, (int) hrtime(true) + 60_000_000_000);
            $Expire->invoke($DecT6);
            $wireT6 = '';
            while (($chT6 = @fread($PeerT6, 65536)) !== false && $chT6 !== '') {
               $wireT6 .= $chT6;
            }
            $goawayFrameT6 = Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 1, Errors::EnhanceYourCalm->value) . 'stream churn');
            $t6ExpireChargesCount = $ConnT6->rejected === true
               && $wireT6 === $goawayFrameT6;
         }

         // T7 (R12-PL1-TCP): inline zero-window defer() cancelled by guard()->fail() records
         // Exchange status === null (not 200)
         [$ConnT7, $SockT7, $PeerT7] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('D', 32_768));
         fwrite($PeerT7, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnT7->reading($SockT7);
         fwrite($PeerT7, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value)));
         $ConnT7->reading($SockT7);
         while (($dT7 = @fread($PeerT7, 65536)) !== false && $dT7 !== '') {
         }
         $DecT7 = $ConnT7->Decoder;
         $t7ExchangeCode = 'unset';
         $PromoteRes = new ReflectionMethod(Response::class, 'promote');
         if ($DecT7 instanceof Decoder_HTTP2) {
            SAPI::$Handler = static function (Request $R, Response $Res) use ($DecT7, $IdleProp, $PromoteRes, &$t7ExchangeCode): Response {
               $ExchangeT7 = $PromoteRes->invoke($Res);
               if ($ExchangeT7 instanceof Exchange) {
                  $ExchangeT7->observe(static function (Exchange $Finished, null|int $code) use (&$t7ExchangeCode): void {
                     $t7ExchangeCode = $code;
                  });
               }
               $IdleProp->setValue($DecT7, (int) hrtime(true) - 1);

               return $Res->defer(static function (Response $D): void {
                  $D(body: str_repeat('Q', 32_768));
               });
            };
            fwrite($PeerT7, $getHttp3);
            $ConnT7->reading($SockT7);
         }
         $t7InlineDeferCancelledExchangeNull = $ConnT7->rejected === true && $t7ExchangeCode === null;

         // T8 (R12-L2-TCP): resume() called while pumping===true with window>0 and owe()===true
         // sets moreData=true so pump() schedules continuation
         [$ConnT8, $SockT8, $PeerT8] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('M', 20_000));
         fwrite($PeerT8, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnT8->reading($SockT8);
         $DecT8 = $ConnT8->Decoder;
         $t8ResumePumpingSetsMoreData = false;
         if ($DecT8 instanceof Decoder_HTTP2 && isSet($DecT8->Streams[1])) {
            $DecT8->window = 65_535;
            $baseCounters = (int) $CountersProp->getValue($DecT8);
            $CountersProp->setValue($DecT8, ($baseCounters | $FLAG_PUMPING) & ~$FLAG_MORE_DATA);
            $DecT8->resume();
            $t8ResumePumpingSetsMoreData = ((int) $CountersProp->getValue($DecT8) & $FLAG_MORE_DATA) !== 0;
            $CountersProp->setValue($DecT8, $baseCounters & ~($FLAG_PUMPING | $FLAG_MORE_DATA));
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'T) Round 12 fixes hold: incomplete POST & un-aborted stall idle guards, nested defer detach/rollback, pump controlWrote, circular trailer peak, expire count, inline cancelled Exchange, resume pumping moreData')
            ->expect([
               't1a_incomplete_post_guarded' => $t1aIncompletePostGuarded,
               't1b_upload_4k_refreshes' => $t1bUpload4kRefreshes,
               't1c_post_rst_snaps_back' => $t1cPostRstSnapsBack,
               't2_unaborted_stall_guarded' => $t2UnabortedStallGuarded,
               't3a_nested_defer_guarded' => $t3aNestedDeferGuarded,
               't3b_parent_reattached' => $t3bParentReattached,
               't4_pump_no_spurious_control_wrote' => $t4PumpNoSpuriousControlWrote,
               't5_circular_trailer_keeps_peak' => $t5CircularTrailerKeepsPeak,
               't6_expire_charges_count' => $t6ExpireChargesCount,
               't7_inline_defer_cancelled_exchange_null' => $t7InlineDeferCancelledExchangeNull,
               't8_resume_pumping_sets_more_data' => $t8ResumePumpingSetsMoreData,
            ])
            ->to->be([
               't1a_incomplete_post_guarded' => true,
               't1b_upload_4k_refreshes' => true,
               't1c_post_rst_snaps_back' => true,
               't2_unaborted_stall_guarded' => true,
               't3a_nested_defer_guarded' => true,
               't3b_parent_reattached' => true,
               't4_pump_no_spurious_control_wrote' => true,
               't5_circular_trailer_keeps_peak' => true,
               't6_expire_charges_count' => true,
               't7_inline_defer_cancelled_exchange_null' => true,
               't8_resume_pumping_sets_more_data' => true,
            ])
            ->assert();

         // @ U) Round 13 fixes: R13-H1 (incompleteAborts latch vs POST+4KiB+RST rotation),
         //   R13-H2 (no 3x streamAtSec->incompleteSince->stalledSince chain & stalledAborted snap while open),
         //   R13-H3 (fresh POST clears stale pre-request keepalive PING idleDeadline),
         //   R13-PM2/M3 (nested HTTP/2 defer detaches $Parent from $Stream, preserves Exchange 200, settles on early return),
         //   R13-M4 (single cancel of active >idleTimeout upload spared),
         //   R13-PM1 (dispatch preserves controlWrote/idleDeadline during abortCooldown for HEAD)
         $IncompleteAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteAborts');
         $UploadProgressedProp = new ReflectionProperty(Decoder_HTTP2::class, 'uploadProgressed');

         // U1a (R13-H1 undispatched): rotating POST(3) + RST(1) after decayed churn window (>10s)
         // increments incompleteAborts=1 (latched for undispatched) and blocks 4 KiB DATA refresh
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnU1a, $SockU1a, $PeerU1a] = $make();
         fwrite($PeerU1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnU1a->reading($SockU1a);
         $DecU1a = $ConnU1a->Decoder;
         $u1aUndispatchedRotationBlocked = false;
         if ($DecU1a instanceof Decoder_HTTP2) {
            $oldU1a = time() - 3;
            $ConnectedAtProp->setValue($DecU1a, $oldU1a);
            $IncompleteSinceProp->setValue($DecU1a, $oldU1a);
            $BackdateReadAt($ConnU1a, $oldU1a);
            $initialIdleU1a = $IdleProp->getValue($DecU1a);
            // Simulate >10 s elapsed since last churn so count() resets churn to 1 (abortedAt stays 0)
            $SinceProp->setValue($DecU1a, time() - 20);
            fwrite(
               $PeerU1a,
               $postJ3
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))
               . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('R', 4096))
            );
            $ConnU1a->reading($SockU1a);
            $u1aSnap = max(0, time() - $StreamAtProp->getValue($DecU1a)) * 1_000_000_000;
            $u1aUndispatchedRotationBlocked = $IncompleteAbortsProp->getValue($DecU1a) === 1
               && $AbortedAtProp->getValue($DecU1a) === 0
               && $IncompleteSinceProp->getValue($DecU1a) === $oldU1a
               && $IdleProp->getValue($DecU1a) > 0
               && $IdleProp->getValue($DecU1a) >= $initialIdleU1a - $u1aSnap
               && $IdleProp->getValue($DecU1a) <= $initialIdleU1a
               && $ReadReclaim($ConnU1a)['readAt'] === $oldU1a;
         }

         // U1b (R13-H1 dispatched): 2nd incomplete abort latches incompleteAborts=2 and blocks 4 KiB DATA refresh
         [$ConnU1b, $SockU1b, $PeerU1b] = $make();
         fwrite($PeerU1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnU1b->reading($SockU1b);
         while (($dU1b = @fread($PeerU1b, 65536)) !== false && $dU1b !== '') {
         }
         $DecU1b = $ConnU1b->Decoder;
         $u1bDispatchedLatched = false;
         if ($DecU1b instanceof Decoder_HTTP2) {
            $postBlockU = HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ]);
            $postU5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlockU);
            $postU7 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $postBlockU);
            fwrite($PeerU1b, $postJ3 . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnU1b->reading($SockU1b);
            $SinceProp->setValue($DecU1b, time() - 20);
            fwrite($PeerU1b, $postU5);
            $ConnU1b->reading($SockU1b);
            $oldU1b = time() - 3;
            $IncompleteSinceProp->setValue($DecU1b, $oldU1b);
            $pinnedIdleU1b = $IdleProp->getValue($DecU1b);
            fwrite(
               $PeerU1b,
               $postU7
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value))
               . Frame::pack(HTTP2::FRAME_DATA, 0, 7, str_repeat('R', 4096))
            );
            $ConnU1b->reading($SockU1b);
            $u1bSnap = max(0, time() - $StreamAtProp->getValue($DecU1b)) * 1_000_000_000;
            $u1bDispatchedLatched = $IncompleteAbortsProp->getValue($DecU1b) === 2
               && $IncompleteSinceProp->getValue($DecU1b) === $oldU1b
               && $IdleProp->getValue($DecU1b) > 0
               && $IdleProp->getValue($DecU1b) >= $pinnedIdleU1b - $u1bSnap
               && $IdleProp->getValue($DecU1b) <= $pinnedIdleU1b;
         }

         // U2a (R13-H2): GET(1) -> POST(3) (incompleteSince) -> SETTINGS(0) + GET(5) does NOT wipe
         // or extend idleDeadline beyond incompleteSince + idleTimeout
         [$ConnU2a, $SockU2a, $PeerU2a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('C', 4096));
         fwrite($PeerU2a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnU2a->reading($SockU2a);
         while (($dU2a = @fread($PeerU2a, 65536)) !== false && $dU2a !== '') {
         }
         $DecU2a = $ConnU2a->Decoder;
         $u2aChainBlocked = false;
         if ($DecU2a instanceof Decoder_HTTP2) {
            fwrite($PeerU2a, $postJ3);
            $ConnU2a->reading($SockU2a);
            $oldU2a = time() - 4;
            $IncompleteSinceProp->setValue($DecU2a, $oldU2a);
            $pinnedIdleU2a = (int) hrtime(true) + 1_000_000_000;
            $IdleProp->setValue($DecU2a, $pinnedIdleU2a);
            $getU5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
            fwrite($PeerU2a, "{$zeroWin}{$getU5}");
            $ConnU2a->reading($SockU2a);
            $u2aChainBlocked = $DecU2a->opened === 2
               && $IdleProp->getValue($DecU2a) === $pinnedIdleU2a;
         }

         // U2b (R13-H2 / TCP R13-L1): flipping stalledAborted=true while sibling parked stream stays
         // open (opened: 2->1) snaps idleDeadline back to old streamAtSec and fails immediately
         [$ConnU2b, $SockU2b, $PeerU2b] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('C', 4096));
         fwrite($PeerU2b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnU2b->reading($SockU2b);
         while (($dU2b = @fread($PeerU2b, 65536)) !== false && $dU2b !== '') {
         }
         $DecU2b = $ConnU2b->Decoder;
         $u2bStalledAbortedSnapsOpen = false;
         if ($DecU2b instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecU2b, time() - 10);
            $getU5b = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
            fwrite($PeerU2b, "{$zeroWin}{$getHttp3}{$getU5b}");
            $ConnU2b->reading($SockU2b);
            $aliveBeforeRst = $ConnU2b->rejected === false && $DecU2b->opened === 2;
            fwrite($PeerU2b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnU2b->reading($SockU2b);
            $u2bStalledAbortedSnapsOpen = $aliveBeforeRst
               && $ConnU2b->rejected === true
               && $readGoaway($PeerU2b) === Errors::None->value;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // U3 (R13-H3): dispatched connection with stale keepalive PING idleDeadline opening clean
         // POST(3) clears stale idleDeadline and re-arms full connectionIdleTimeout
         [$ConnU3, $SockU3, $PeerU3] = $make();
         fwrite($PeerU3, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnU3->reading($SockU3);
         while (($dU3 = @fread($PeerU3, 65536)) !== false && $dU3 !== '') {
         }
         $DecU3 = $ConnU3->Decoder;
         $u3KeepalivePostSpared = false;
         if ($DecU3 instanceof Decoder_HTTP2) {
            $staleIdleU3 = (int) hrtime(true) + 200_000_000;
            $IdleProp->setValue($DecU3, $staleIdleU3);
            fwrite($PeerU3, $postJ3);
            $ConnU3->reading($SockU3);
            $u3KeepalivePostSpared = $ConnU3->rejected === false
               && $DecU3->opened === 1
               && $IdleProp->getValue($DecU3) > $staleIdleU3 + 1_000_000_000;
         }

         // U4a (R13-PM2): HTTP/2 suspended outer defer() -> inline inner defer() records Exchange 200
         // (not null!) and finishes $Parent cleanly without cancelling it
         [$ConnU4a, $SockU4a, $PeerU4a] = $make();
         $u4aExchangeCode = 'unset';
         $u4aOuterCancel = null;
         $u4aOuterFiber = null;
         $SuspendEventU4a = new class ($Connections) extends Select {
            public null|Fiber $Parked = null;
            public null|Closure $OnEnter = null;
            public null|Closure $OnLeave = null;
            public function bind (Fiber $Fiber, Closure $Enter, Closure $Leave): void
            {
               $this->OnEnter = $Enter;
               $this->OnLeave = $Leave;
               parent::bind($Fiber, $Enter, $Leave);
            }
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
            {
               $this->Parked = $Fiber;

               return true;
            }
         };
         $BaseEventU4a = TCP_Server_CLI::$Event;
         TCP_Server_CLI::$Event = $SuspendEventU4a;
         $ResCancelProp = new ReflectionProperty(Response::class, 'Cancellation');
         SAPI::$Handler = static function (Request $R, Response $Res) use ($PromoteRes, $ResCancelProp, &$u4aExchangeCode, &$u4aOuterCancel): Response {
            $ExU4a = $PromoteRes->invoke($Res);
            if ($ExU4a instanceof Exchange) {
               $ExU4a->observe(static function (Exchange $Finished, null|int $code) use (&$u4aExchangeCode): void {
                  $u4aExchangeCode = $code;
               });
            }

            return $Res->defer(static function (Response $Outer) use ($ResCancelProp, &$u4aOuterCancel): void {
               $u4aOuterCancel = $ResCancelProp->getValue($Outer);
               Fiber::suspend('wait-outer');
               $Outer->defer(static function (Response $Inner): void {
                  $Inner(code: 200, body: 'SUSPENDED_OUTER_INLINE_INNER');
               });
            });
         };
         try {
            fwrite($PeerU4a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
            $ConnU4a->reading($SockU4a);
            if ($SuspendEventU4a->Parked instanceof Fiber && $SuspendEventU4a->Parked->isSuspended()) {
               if ($SuspendEventU4a->OnEnter !== null) {
                  ($SuspendEventU4a->OnEnter)();
               }
               try {
                  $SuspendEventU4a->Parked->resume();
               }
               finally {
                  if ($SuspendEventU4a->OnLeave !== null) {
                     ($SuspendEventU4a->OnLeave)();
                  }
               }
            }
         }
         finally {
            TCP_Server_CLI::$Event = $BaseEventU4a;
         }
         $u4aNestedExchange200 = $u4aExchangeCode === 200
            && $u4aOuterCancel instanceof Cancellation
            && $u4aOuterCancel->cancelled === false
            && $ConnU4a->rejected === false;

         // U4b (R13-M3): nested HTTP/2 defer() whose child cancels its Cancellation and suspends
         // settles $Parent cleanly on the line 2980 early return
         [$ConnU4b, $SockU4b, $PeerU4b] = $make();
         $u4bParentCancelled = false;
         SAPI::$Handler = static function (Request $R, Response $Res) use ($ResCancelProp, &$u4bParentCancelled): Response {
            return $Res->defer(static function (Response $Outer) use ($ResCancelProp, &$u4bParentCancelled): void {
               $ParentU4b = $ResCancelProp->getValue($Outer);
               $Outer->defer(static function (Response $Inner) use ($ResCancelProp): void {
                  $ChildU4b = $ResCancelProp->getValue($Inner);
                  if ($ChildU4b instanceof Cancellation) {
                     $ChildU4b->cancel();
                  }
                  Fiber::suspend('settled-child');
               });
               $u4bParentCancelled = $ParentU4b instanceof Cancellation && $ParentU4b->cancelled === true;
            });
         };
         fwrite($PeerU4b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnU4b->reading($SockU4b);
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // U5 (R13-M4): single isolated cancel of an actively progressing upload (>idleTimeout since
         // last completed stream) preserves streamAtSec and arms fresh idleDeadline
         [$ConnU5, $SockU5, $PeerU5] = $make();
         fwrite($PeerU5, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnU5->reading($SockU5);
         while (($dU5 = @fread($PeerU5, 65536)) !== false && $dU5 !== '') {
         }
         $DecU5 = $ConnU5->Decoder;
         $u5SingleUploadCancelSpared = false;
         if ($DecU5 instanceof Decoder_HTTP2) {
            $oldU5 = time() - 20;
            $StreamAtProp->setValue($DecU5, $oldU5);
            fwrite($PeerU5, $postJ3 . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('A', 4096)));
            $ConnU5->reading($SockU5);
            $progressedU5 = $UploadProgressedProp->getValue($DecU5) === true;
            fwrite($PeerU5, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnU5->reading($SockU5);
            $u5SingleUploadCancelSpared = $progressedU5
               && $ConnU5->rejected === false
               && $StreamAtProp->getValue($DecU5) === $oldU5
               && $IdleProp->getValue($DecU5) > 0
               && $UploadProgressedProp->getValue($DecU5) === false;
         }

         // U6 (R13-PM1): during abortCooldown, dispatch() preserves controlWrote and idleDeadline
         // across 0-DATA HEAD so park() enforces guard() and terminates expired connection
         [$ConnU6, $SockU6, $PeerU6] = $make();
         fwrite($PeerU6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnU6->reading($SockU6);
         while (($dU6 = @fread($PeerU6, 65536)) !== false && $dU6 !== '') {
         }
         $DecU6 = $ConnU6->Decoder;
         $u6CooldownHeadGuarded = false;
         if ($DecU6 instanceof Decoder_HTTP2) {
            fwrite(
               $PeerU6,
               $postJ1
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))
               . $postJ3
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
            );
            $ConnU6->reading($SockU6);
            $IdleProp->setValue($DecU6, (int) hrtime(true) - 1);
            $ControlWroteProp->setValue($DecU6, true);
            $headU5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $headBlock);
            fwrite($PeerU6, $headU5);
            $ConnU6->reading($SockU6);
            $u6CooldownHeadGuarded = $ConnU6->rejected === true
               && $readGoaway($PeerU6) === Errors::None->value;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'U) Round 13 fixes hold: incompleteAborts latch, no 3x chain, stalledAborted open snap, keepalive POST spared, nested defer Exchange 200 & early-return settle, single upload cancel grace, cooldown HEAD guard')
            ->expect([
               'u1a_undispatched_rotation_blocked' => $u1aUndispatchedRotationBlocked,
               'u1b_dispatched_latched' => $u1bDispatchedLatched,
               'u2a_chain_blocked' => $u2aChainBlocked,
               'u2b_stalled_aborted_snaps_open' => $u2bStalledAbortedSnapsOpen,
               'u3_keepalive_post_spared' => $u3KeepalivePostSpared,
               'u4a_nested_exchange_200' => $u4aNestedExchange200,
               'u4b_parent_cancelled' => $u4bParentCancelled,
               'u5_single_upload_cancel_spared' => $u5SingleUploadCancelSpared,
               'u6_cooldown_head_guarded' => $u6CooldownHeadGuarded,
            ])
            ->to->be([
               'u1a_undispatched_rotation_blocked' => true,
               'u1b_dispatched_latched' => true,
               'u2a_chain_blocked' => true,
               'u2b_stalled_aborted_snaps_open' => true,
               'u3_keepalive_post_spared' => true,
               'u4a_nested_exchange_200' => true,
               'u4b_parent_cancelled' => true,
               'u5_single_upload_cancel_spared' => true,
               'u6_cooldown_head_guarded' => true,
            ])
            ->assert();

         // @ V) Round 14 fixes: R14-C1 (dispatch CL mismatch / JSON 413 latches incompleteAborts>=2),
         //   R14-H1 (dispatch clears uploadProgressed & park requires incomplete && incompleteAborts===1),
         //   R14-H2 (stale uploadCancelSpared uses remaining time & dispatch preserves idle on incompleteAborts>0),
         //   R14-M1 (abortCooldown HEAD enforces idleDeadline even when controlWrote===false),
         //   R14-PM2 (early-return suspension skips Exchange::finish(null) when !$Cancellation->cancelled),
         //   R14-PM3 (undispatched resolve backward clamp + park $aborted snap),
         //   R14-L1 (expire() latches incompleteAborts>=2)

         // V1 (R14-C1): undispatched CL-mismatch in dispatch() latches incompleteAborts>=2 and blocks
         // subsequent 4 KiB DATA from refreshing incompleteSince, idleDeadline, or readAt
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnV1, $SockV1, $PeerV1] = $make();
         $postClBlock = HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'localhost'],
            ['content-length', '1'],
         ]);
         $postCl1 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postClBlock);
         $postCl3 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $postClBlock);
         fwrite($PeerV1, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postCl1 . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('C', 4096)));
         $ConnV1->reading($SockV1);
         $DecV1 = $ConnV1->Decoder;
         $v1ClMismatchLatches = false;
         if ($DecV1 instanceof Decoder_HTTP2) {
            $oldV1 = time() - 3;
            $ConnectedAtProp->setValue($DecV1, $oldV1);
            $IncompleteSinceProp->setValue($DecV1, $oldV1);
            $BackdateReadAt($ConnV1, $oldV1);
            $SinceProp->setValue($DecV1, time() - 20);
            $pinnedIdleV1 = $IdleProp->getValue($DecV1);
            fwrite(
               $PeerV1,
               $postCl3
               . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, '')
               . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('C', 4096))
            );
            $ConnV1->reading($SockV1);
            $v1ClMismatchLatches = $IncompleteAbortsProp->getValue($DecV1) >= 2
               && $IncompleteSinceProp->getValue($DecV1) === $oldV1
               && $ReadReclaim($ConnV1)['readAt'] === $oldV1
               && $IdleProp->getValue($DecV1) <= $pinnedIdleV1;
         }

         // V2 (R14-H1): dispatch() clears uploadProgressed on END_STREAM so cancelling a deferred
         // route via RST_STREAM cannot trigger uploadCancelSpared
         [$ConnV2, $SockV2, $PeerV2] = $make();
         fwrite($PeerV2, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnV2->reading($SockV2);
         while (($dV2 = @fread($PeerV2, 65536)) !== false && $dV2 !== '') {
         }
         $DecV2 = $ConnV2->Decoder;
         $v2DeferredRstNoGrace = false;
         if ($DecV2 instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecV2, time() - 20);
            $SuspendEventV2 = new class ($Connections) extends Select {
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return true;
               }
            };
            $BaseEventV2 = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $SuspendEventV2;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               return $Res->defer(static function (Response $D): void {
                  Fiber::suspend('wait-v2');
               });
            };
            try {
               fwrite($PeerV2, $postJ3 . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, str_repeat('D', 4096)));
               $ConnV2->reading($SockV2);
               $clearedOnDispatch = $UploadProgressedProp->getValue($DecV2) === false;
               fwrite($PeerV2, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
               $ConnV2->reading($SockV2);
               $v2DeferredRstNoGrace = $clearedOnDispatch
                  && $ConnV2->rejected === true
                  && $readGoaway($PeerV2) === Errors::None->value;
            }
            finally {
               TCP_Server_CLI::$Event = $BaseEventV2;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // V3a (R14-H2 part 1): stale upload cancel (incompleteSince already >= idleTimeout old)
         // does NOT arm a fresh full timeout — fails immediately via guard()
         [$ConnV3a, $SockV3a, $PeerV3a] = $make();
         fwrite($PeerV3a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnV3a->reading($SockV3a);
         while (($dV3a = @fread($PeerV3a, 65536)) !== false && $dV3a !== '') {
         }
         $DecV3a = $ConnV3a->Decoder;
         $v3aStaleUploadCancelFails = false;
         if ($DecV3a instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecV3a, time() - 20);
            fwrite($PeerV3a, $postJ3 . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('S', 4096)));
            $ConnV3a->reading($SockV3a);
            // Upload then stalled for >= idleTimeout (5 s) before peer sends RST_STREAM
            $IncompleteSinceProp->setValue($DecV3a, time() - 6);
            $IdleProp->setValue($DecV3a, (int) hrtime(true) + 1_000_000_000);
            fwrite($PeerV3a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnV3a->reading($SockV3a);
            $v3aStaleUploadCancelFails = $ConnV3a->rejected === true
               && $readGoaway($PeerV3a) === Errors::None->value;
         }

         // V3b (R14-H2 parts 2-3): after 1 spared upload cancel (incompleteAborts===1),
         // SETTINGS(0)+GET(5) preserves idleDeadline in dispatch() and clamps readAt to streamAtSec
         [$ConnV3b, $SockV3b, $PeerV3b] = $make();
         fwrite($PeerV3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnV3b->reading($SockV3b);
         while (($dV3b = @fread($PeerV3b, 65536)) !== false && $dV3b !== '') {
         }
         $DecV3b = $ConnV3b->Decoder;
         $v3bPostCancelZeroWinPreserved = false;
         if ($DecV3b instanceof Decoder_HTTP2) {
            $oldV3b = time() - 10;
            $StreamAtProp->setValue($DecV3b, $oldV3b);
            fwrite($PeerV3b, $postJ3 . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('S', 4096)));
            $ConnV3b->reading($SockV3b);
            fwrite($PeerV3b, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
            $ConnV3b->reading($SockV3b);
            $sparedIdleV3b = $IdleProp->getValue($DecV3b);
            $getV5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
            fwrite($PeerV3b, "{$zeroWin}{$getV5}");
            $ConnV3b->reading($SockV3b);
            $v3bPostCancelZeroWinPreserved = $ConnV3b->rejected === false
               && $DecV3b->opened === 1
               && $IdleProp->getValue($DecV3b) === $sparedIdleV3b
               && $ReadReclaim($ConnV3b)['readAt'] === $oldV3b;
         }

         // V4 (R14-M1): during abortCooldown with controlWrote===false and idleDeadline>0,
         // synchronous HEAD enforces guard() (re-arming timer if live, failing if expired)
         [$ConnV4, $SockV4, $PeerV4] = $make();
         fwrite($PeerV4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnV4->reading($SockV4);
         while (($dV4 = @fread($PeerV4, 65536)) !== false && $dV4 !== '') {
         }
         $DecV4 = $ConnV4->Decoder;
         $v4CooldownHeadNoControlWrote = false;
         if ($DecV4 instanceof Decoder_HTTP2) {
            $postV5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlockU);
            fwrite(
               $PeerV4,
               $postJ3
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
               . $postV5
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value))
            );
            $ConnV4->reading($SockV4);
            $ControlWroteProp->setValue($DecV4, false);
            $IdleProp->setValue($DecV4, (int) hrtime(true) - 1);
            $headV7 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $headBlock);
            fwrite($PeerV4, $headV7);
            $ConnV4->reading($SockV4);
            $v4CooldownHeadNoControlWrote = $ConnV4->rejected === true
               && $readGoaway($PeerV4) === Errors::None->value;
         }

         // V5 (R14-PM2): outer defer() hands off to a parked child defer() (finishing outer normally)
         // then outer hits direct Fiber::suspend() — line 2988 must NOT kill live child's Exchange
         [$ConnV5, $SockV5, $PeerV5] = $make();
         $v5ExchangeCode = 'unset';
         $SuspendEventV5 = new class ($Connections) extends Select {
            public null|Fiber $Child = null;
            public null|Closure $ChildEnter = null;
            public null|Closure $ChildLeave = null;
            public function bind (Fiber $Fiber, Closure $Enter, Closure $Leave): void
            {
               $this->ChildEnter = $Enter;
               $this->ChildLeave = $Leave;
               parent::bind($Fiber, $Enter, $Leave);
            }
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
            {
               $this->Child = $Fiber;

               return true;
            }
         };
         $BaseEventV5 = TCP_Server_CLI::$Event;
         TCP_Server_CLI::$Event = $SuspendEventV5;
         SAPI::$Handler = static function (Request $R, Response $Res) use ($PromoteRes, &$v5ExchangeCode): Response {
            $ExV5 = $PromoteRes->invoke($Res);
            if ($ExV5 instanceof Exchange) {
               $ExV5->observe(static function (Exchange $Finished, null|int $code) use (&$v5ExchangeCode): void {
                  $v5ExchangeCode = $code;
               });
            }

            return $Res->defer(static function (Response $Outer): void {
               $Outer->defer(static function (Response $Inner): void {
                  Fiber::suspend('wait-child-v5');
                  $Inner(code: 200, body: 'CHILD_SURVIVED');
               });
               // Outer already handed off ($C1 finished normally), now suspends directly
               Fiber::suspend('stale-outer-suspend');
            });
         };
         try {
            fwrite($PeerV5, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
            $ConnV5->reading($SockV5);
            $childStillOpen = $v5ExchangeCode === 'unset';
            if ($SuspendEventV5->Child instanceof Fiber && $SuspendEventV5->Child->isSuspended()) {
               if ($SuspendEventV5->ChildEnter !== null) {
                  ($SuspendEventV5->ChildEnter)();
               }
               try {
                  $SuspendEventV5->Child->resume();
               }
               finally {
                  if ($SuspendEventV5->ChildLeave !== null) {
                     ($SuspendEventV5->ChildLeave)();
                  }
               }
            }
            $v5ChildSurvived = $childStillOpen && $v5ExchangeCode === 200;
         }
         finally {
            TCP_Server_CLI::$Event = $BaseEventV5;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // V6 (R14-PM3): undispatched POST(1)+4KiB (old connectedAt) + POST(3) + RST(1)+RST(3)
         // snaps idleDeadline back to connectedAt and fails immediately via guard()
         [$ConnV6, $SockV6, $PeerV6] = $make();
         fwrite($PeerV6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1 . Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('X', 4096)));
         $ConnV6->reading($SockV6);
         $DecV6 = $ConnV6->Decoder;
         $v6UndispatchedSnapFails = false;
         if ($DecV6 instanceof Decoder_HTTP2) {
            $oldV6 = time() - 20;
            $ConnectedAtProp->setValue($DecV6, $oldV6);
            $StreamAtProp->setValue($DecV6, $oldV6);
            fwrite(
               $PeerV6,
               $postJ3
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', Errors::Cancel->value))
               . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
            );
            $ConnV6->reading($SockV6);
            $v6UndispatchedSnapFails = $ConnV6->rejected === true
               && $readGoaway($PeerV6) === Errors::None->value;
         }

         // V7 (R14-L1): server-forced expire() on dispatched connection latches incompleteAborts>=2
         [$ConnV7, $SockV7, $PeerV7] = $make();
         fwrite($PeerV7, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnV7->reading($SockV7);
         while (($dV7 = @fread($PeerV7, 65536)) !== false && $dV7 !== '') {
         }
         $DecV7 = $ConnV7->Decoder;
         $v7ExpireLatches2 = false;
         if ($DecV7 instanceof Decoder_HTTP2) {
            fwrite($PeerV7, $postJ3);
            $ConnV7->reading($SockV7);
            if (isSet($DecV7->Streams[3])) {
               $DecV7->Streams[3]->deadline = (int) hrtime(true) - 1;
               $IdleProp->setValue($DecV7, (int) hrtime(true) + 60_000_000_000);
               $Expire->invoke($DecV7);
               $v7ExpireLatches2 = $IncompleteAbortsProp->getValue($DecV7) >= 2;
            }
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'V) Round 14 fixes hold: CL-mismatch latch, deferred RST no upload grace, stale upload cancel & post-cancel zero-win preservation, cooldown HEAD without controlWrote, nested early-return child survival, undispatched snap, expire latch>=2')
            ->expect([
               'v1_cl_mismatch_latches' => $v1ClMismatchLatches,
               'v2_deferred_rst_no_grace' => $v2DeferredRstNoGrace,
               'v3a_stale_upload_cancel_fails' => $v3aStaleUploadCancelFails,
               'v3b_post_cancel_zero_win_preserved' => $v3bPostCancelZeroWinPreserved,
               'v4_cooldown_head_no_control_wrote' => $v4CooldownHeadNoControlWrote,
               'v5_child_survived' => $v5ChildSurvived,
               'v6_undispatched_snap_fails' => $v6UndispatchedSnapFails,
               'v7_expire_latches_2' => $v7ExpireLatches2,
            ])
            ->to->be([
               'v1_cl_mismatch_latches' => true,
               'v2_deferred_rst_no_grace' => true,
               'v3a_stale_upload_cancel_fails' => true,
               'v3b_post_cancel_zero_win_preserved' => true,
               'v4_cooldown_head_no_control_wrote' => true,
               'v5_child_survived' => true,
               'v6_undispatched_snap_fails' => true,
               'v7_expire_latches_2' => true,
            ])
            ->assert();

         // @ W) Round 15 fixes: R15-C1 (centralized park() server-abort & ended-defer cancel latch),
         //   R15-C2 (windowless uncompletedAborts cap on overlapping held defer/SSE streams),
         //   R15-H1-Sec (direct deny() charges count() churn cap),
         //   R15-H1-TCP (legitimate undispatched concurrent POST uploads spared),
         //   R15-M1 (opened>0 clamped readAt re-marked & guard clamped),
         //   R15-M2 (resume() enforces backpressured aborts),
         //   R15-PL2-Sec (sustained SSE requires full drain or >= 16 KiB to refresh $Stream->drained)
         $UncompletedAbortsProp = new ReflectionProperty(Decoder_HTTP2::class, 'uncompletedAborts');

         // W1a (R15-C1 TCP): Encoder_HTTP2::frame() permit()===false latches incompleteAborts>=2
         // via park() so subsequent 4 KiB DATA cannot refresh incompleteSince or readAt
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnW1a, $SockW1a, $PeerW1a] = $make();
         fwrite($PeerW1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1 . $postJ3);
         $ConnW1a->reading($SockW1a);
         $DecW1a = $ConnW1a->Decoder;
         $w1aPermitRefusalLatches = false;
         if ($DecW1a instanceof Decoder_HTTP2) {
            $oldW1a = time() - 3;
            $ConnectedAtProp->setValue($DecW1a, $oldW1a);
            $StreamAtProp->setValue($DecW1a, $oldW1a);
            $IncompleteSinceProp->setValue($DecW1a, $oldW1a);
            $BackdateReadAt($ConnW1a, $oldW1a);
            $oldMaxPendingW1a = TCP_Server_CLI::$maxPendingBytes;
            TCP_Server_CLI::$maxPendingBytes = 65_536;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('X', 200_000));
            try {
               fwrite($PeerW1a, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, '') . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('R', 4096)));
               $ConnW1a->reading($SockW1a);
               $w1aPermitRefusalLatches = $IncompleteAbortsProp->getValue($DecW1a) >= 1
                  && $IncompleteSinceProp->getValue($DecW1a) === $oldW1a
                  && $ReadReclaim($ConnW1a)['readAt'] === $oldW1a;
            }
            finally {
               TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingW1a;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // W1b (R15-C1 Sec Trace A + R16-H2): dispatched POST /deferred -> 1st sibling cancel spares
         // brand-new upload (incompleteAborts === 1); 2nd rotation latches >= 2 and fires GOAWAY immediately
         [$ConnW1b, $SockW1b, $PeerW1b] = $make();
         fwrite($PeerW1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnW1b->reading($SockW1b);
         while (($dW1b = @fread($PeerW1b, 65536)) !== false && $dW1b !== '') {
         }
         $DecW1b = $ConnW1b->Decoder;
         $w1bEndedDeferRstLatches = false;
         if ($DecW1b instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecW1b, time() - 20);
            $SuspendEventW1b = new class ($Connections) extends Select {
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return true;
               }
            };
            $BaseEventW1b = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $SuspendEventW1b;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               return $Res->defer(static function (Response $D): void {
                  Fiber::suspend('wait-w1b');
               });
            };
            try {
               fwrite($PeerW1b, $postJ3);
               $ConnW1b->reading($SockW1b);
               $postW5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlockU);
               fwrite(
                  $PeerW1b,
                  Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, '')
                  . $postW5
                  . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
               );
               $ConnW1b->reading($SockW1b);
               $firstSpared = $ConnW1b->rejected === false
                  && $IncompleteAbortsProp->getValue($DecW1b) === 1;
               $postW7 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $postBlockU);
               fwrite(
                  $PeerW1b,
                  Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, '')
                  . $postW7
                  . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value))
               );
               $ConnW1b->reading($SockW1b);
               $w1bEndedDeferRstLatches = $firstSpared
                  && $ConnW1b->rejected === true
                  && $readGoaway($PeerW1b) === Errors::None->value;
            }
            finally {
               TCP_Server_CLI::$Event = $BaseEventW1b;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // W2a (R15-C2 Trace A): 9 overlapping undispatched deferred GET + RST_STREAM cycles
         // (with decayed 10 s churn window) hit windowless uncompletedAborts > 8 -> ENHANCE_YOUR_CALM
         [$ConnW2a, $SockW2a, $PeerW2a] = $make();
         $SuspendEventW2a = new class ($Connections) extends Select {
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
            {
               return true;
            }
         };
         $BaseEventW2a = TCP_Server_CLI::$Event;
         TCP_Server_CLI::$Event = $SuspendEventW2a;
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            return $Res->defer(static function (Response $D): void {
               Fiber::suspend('wait-w2a');
            });
         };
         $w2aOverlappingDeferCapped = false;
         try {
            fwrite($PeerW2a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
            $ConnW2a->reading($SockW2a);
            $DecW2a = $ConnW2a->Decoder;
            if ($DecW2a instanceof Decoder_HTTP2) {
               for ($k = 0; $k < 9 && $ConnW2a->rejected === false; $k++) {
                  $curSid = 1 + $k * 2;
                  $nxtSid = $curSid + 2;
                  $SinceProp->setValue($DecW2a, time() - 20);
                  fwrite(
                     $PeerW2a,
                     Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $nxtSid, $getBlock)
                     . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $curSid, pack('N', Errors::Cancel->value))
                  );
                  $ConnW2a->reading($SockW2a);
               }
               $w2aOverlappingDeferCapped = $ConnW2a->rejected === true
                  && $readGoaway($PeerW2a) === Errors::EnhanceYourCalm->value;
            }
         }
         finally {
            TCP_Server_CLI::$Event = $BaseEventW2a;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // W2b (R15-C2 Trace B): 2 overlapping zero-window SSE::abort() cycles while sibling SSE stays
         // open terminate with GOAWAY(ENHANCE_YOUR_CALM)
         [$ConnW2b, $SockW2b, $PeerW2b] = $make();
         $SseListW2b = [];
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseListW2b): Response {
            $Res->SSE->open();
            $SseListW2b[] = $Res->SSE;

            return $Res;
         };
         $getW5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock);
         fwrite($PeerW2b, HTTP2::PREFACE . $zeroWin . $getHttp . $getHttp3 . $getW5);
         $ConnW2b->reading($SockW2b);
         while (($dW2b = @fread($PeerW2b, 65536)) !== false && $dW2b !== '') {
         }
         $w2bOverlappingSseCapped = false;
         if (count($SseListW2b) === 3) {
            $SseAbort->invoke($SseListW2b[0]);
            $afterFirst = $ConnW2b->rejected === false;
            $SseAbort->invoke($SseListW2b[1]);
            $w2bOverlappingSseCapped = $afterFirst
               && $ConnW2b->rejected === true
               && $readGoaway($PeerW2b) === Errors::EnhanceYourCalm->value;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // W3 (R15-H1-Sec): direct Decoder_HTTP2::deny() charges count() churn cap and fails
         // GOAWAY(ENHANCE_YOUR_CALM) past $resets without appending canned HEADERS
         [$ConnW3, $SockW3, $PeerW3] = $make();
         fwrite($PeerW3, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnW3->reading($SockW3);
         while (($dW3 = @fread($PeerW3, 65536)) !== false && $dW3 !== '') {
         }
         $DecW3 = $ConnW3->Decoder;
         $w3DirectDenyCapped = false;
         if ($DecW3 instanceof Decoder_HTTP2) {
            $SinceProp->setValue($DecW3, time());
            $ChurnProp->setValue($DecW3, Decoder_HTTP2::$resets);
            $resW3 = $DecW3->deny(1, 503);
            $w3DirectDenyCapped = $resW3 === States::Rejected
               && $ConnW3->rejected === true
               && $readGoaway($PeerW3) === Errors::EnhanceYourCalm->value;
         }

         // W4 (R15-H1-TCP): legitimate fresh undispatched connection actively uploading POST(1) past
         // connectionIdleTimeout opening concurrent POST(3) HEADERS is NOT killed
         [$ConnW4, $SockW4, $PeerW4] = $make();
         fwrite($PeerW4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnW4->reading($SockW4);
         $DecW4 = $ConnW4->Decoder;
         $w4ConcurrentUndispatchedSpared = false;
         if ($DecW4 instanceof Decoder_HTTP2) {
            $oldW4 = time() - 10;
            $ConnectedAtProp->setValue($DecW4, $oldW4);
            $StreamAtProp->setValue($DecW4, $oldW4);
            // Active 4 KiB upload refreshes idleDeadline to future
            fwrite($PeerW4, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('U', 4096)));
            $ConnW4->reading($SockW4);
            // Client now opens 2nd concurrent POST(3) HEADERS
            fwrite($PeerW4, $postJ3);
            $ConnW4->reading($SockW4);
            $w4ConcurrentUndispatchedSpared = $ConnW4->rejected === false
               && $DecW4->opened === 2;
         }

         // W5 (R15-M1): opened>0 with already Tier 2(d) reclaimable dummy sibling POST: server-forced
         // CL-mismatch re-marks readAt back to streamAtSec AND guard() clamps to streamAtSec failing immediately
         [$ConnW5, $SockW5, $PeerW5] = $make();
         fwrite($PeerW5, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnW5->reading($SockW5);
         while (($dW5 = @fread($PeerW5, 65536)) !== false && $dW5 !== '') {
         }
         $DecW5 = $ConnW5->Decoder;
         $w5ClampedOpenFails = false;
         if ($DecW5 instanceof Decoder_HTTP2) {
            $oldW5 = time() - 20;
            $StreamAtProp->setValue($DecW5, $oldW5);
            fwrite($PeerW5, $postCl3 . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('M', 4096)));
            $ConnW5->reading($SockW5);
            $postW5b = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlockU);
            fwrite($PeerW5, $postW5b . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, ''));
            $ConnW5->reading($SockW5);
            $w5ClampedOpenFails = $ConnW5->rejected === true
               && $readGoaway($PeerW5) === Errors::None->value;
         }

         // W6 (R15-M2): 2 deferred RST_STREAMs arriving while wait($Package)===true (controlWrote=false,
         // idleDeadline=0) are enforced immediately by resume() once TCP backpressure clears
         [$ConnW6, $SockW6, $PeerW6] = $make();
         fwrite($PeerW6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnW6->reading($SockW6);
         while (($dW6 = @fread($PeerW6, 65536)) !== false && $dW6 !== '') {
         }
         $DecW6 = $ConnW6->Decoder;
         $w6ResumeEnforcesAborts = false;
         if ($DecW6 instanceof Decoder_HTTP2) {
            $SuspendEventW6 = new class ($Connections) extends Select {
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return true;
               }
            };
            $BaseEventW6 = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $SuspendEventW6;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               return $Res->defer(static function (Response $D): void {
                  Fiber::suspend('wait-w6');
               });
            };
            try {
               $StreamAtProp->setValue($DecW6, time() - 20);
               fwrite($PeerW6, $getHttp3 . $getW5);
               $ConnW6->reading($SockW6);
               $ConnW6->pendingBuffer = 'bp';
               $ConnW6->writeRegistered = true;
               fwrite(
                  $PeerW6,
                  Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
                  . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value))
               );
               $ConnW6->reading($SockW6);
               $bpSpared = $ConnW6->rejected === false && $IdleProp->getValue($DecW6) === 0;
               $ConnW6->pendingBuffer = '';
               $ConnW6->writeRegistered = false;
               $DecW6->resume();
               $w6ResumeEnforcesAborts = $bpSpared
                  && $ConnW6->rejected === true
                  && $readGoaway($PeerW6) === Errors::None->value;
            }
            finally {
               TCP_Server_CLI::$Event = $BaseEventW6;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // W7 (R15-PL2-Sec): 1-byte WINDOW_UPDATE on backlogged sustained SSE does NOT refresh
         // $Stream->drained, while >= 16 KiB drain or emptying backlog DOES refresh $Stream->drained
         [$ConnW7, $SockW7, $PeerW7] = $make();
         $SseRefW7 = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefW7): Response {
            $Res->SSE->open();
            $SseRefW7 = $Res->SSE;

            return $Res;
         };
         fwrite($PeerW7, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnW7->reading($SockW7);
         $DecW7 = $ConnW7->Decoder;
         $w7SseQuantumDrained = false;
         if ($DecW7 instanceof Decoder_HTTP2 && $SseRefW7 instanceof SSE && isSet($DecW7->Streams[1])) {
            $StW7 = $DecW7->Streams[1];
            $StW7->backlog = str_repeat('E', 32_768);
            $oldDrainedW7 = time() - 20;
            $StW7->drained = $oldDrainedW7;
            $StW7->window = 1;
            $DecW7->window = 65_535;
            $Drain->invoke($DecW7, $StW7, 1, 65_536);
            $noRefreshOn1B = $StW7->drained === $oldDrainedW7;
            $StW7->window = 16_384;
            $Drain->invoke($DecW7, $StW7, 1, 65_536);
            $refreshedOn16K = $StW7->drained > $oldDrainedW7;
            $w7SseQuantumDrained = $noRefreshOn1B && $refreshedOn16K;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'W) Round 15 fixes hold: permit/defer abort latch, overlapping defer & zero-win SSE uncompletedAborts cap, direct deny count, concurrent undispatched upload spared, open-stream clamp, resume backpressured aborts, SSE 16 KiB drained quantum')
            ->expect([
               'w1a_permit_refusal_latches' => $w1aPermitRefusalLatches,
               'w1b_ended_defer_rst_latches' => $w1bEndedDeferRstLatches,
               'w2a_overlapping_defer_capped' => $w2aOverlappingDeferCapped,
               'w2b_overlapping_sse_capped' => $w2bOverlappingSseCapped,
               'w3_direct_deny_capped' => $w3DirectDenyCapped,
               'w4_concurrent_undispatched_spared' => $w4ConcurrentUndispatchedSpared,
               'w5_clamped_open_fails' => $w5ClampedOpenFails,
               'w6_resume_enforces_aborts' => $w6ResumeEnforcesAborts,
               'w7_sse_quantum_drained' => $w7SseQuantumDrained,
            ])
            ->to->be([
               'w1a_permit_refusal_latches' => true,
               'w1b_ended_defer_rst_latches' => true,
               'w2a_overlapping_defer_capped' => true,
               'w2b_overlapping_sse_capped' => true,
               'w3_direct_deny_capped' => true,
               'w4_concurrent_undispatched_spared' => true,
               'w5_clamped_open_fails' => true,
               'w6_resume_enforces_aborts' => true,
               'w7_sse_quantum_drained' => true,
            ])
            ->assert();

         // --- Section X: Round 16 fixes (R16-C1, R16-C2, R16-H1, R16-H2, R16-H3, R16-PH4, R16-L1, R16-PL1) ---
         $GuardDeferredProp = new ReflectionProperty(Decoder_HTTP2::class, 'guardDeferred');
         $optionsBlockX = HPACK::encode([
            [':method', 'OPTIONS'],
            [':scheme', 'http'],
            [':path', '*'],
            [':authority', 'localhost'],
         ]);

         // X1a (R16-C1 frame-order swap): RST_STREAM before HEADERS oscillates hold() true->false->true
         // with decayed 10 s churn window; uncompletedAborts still counts unconditionally (> 8 -> ENHANCE_YOUR_CALM)
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         [$ConnX1a, $SockX1a, $PeerX1a] = $make();
         $SuspendEventX1a = new class ($Connections) extends Select {
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
            {
               return true;
            }
         };
         $BaseEventX1a = TCP_Server_CLI::$Event;
         TCP_Server_CLI::$Event = $SuspendEventX1a;
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            return $Res->defer(static function (Response $D): void {
               Fiber::suspend('wait-x1a');
            });
         };
         $x1aSwapOrderCapped = false;
         try {
            fwrite($PeerX1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
            $ConnX1a->reading($SockX1a);
            $DecX1a = $ConnX1a->Decoder;
            if ($DecX1a instanceof Decoder_HTTP2) {
               for ($k = 0; $k < 9 && $ConnX1a->rejected === false; $k++) {
                  $curSid = 1 + $k * 2;
                  $nxtSid = $curSid + 2;
                  $SinceProp->setValue($DecX1a, time() - 20);
                  fwrite(
                     $PeerX1a,
                     Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $curSid, pack('N', Errors::Cancel->value))
                     . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $nxtSid, $getBlock)
                  );
                  $ConnX1a->reading($SockX1a);
               }
               $x1aSwapOrderCapped = $ConnX1a->rejected === true
                  && $readGoaway($PeerX1a) === Errors::EnhanceYourCalm->value;
            }
         }
         finally {
            TCP_Server_CLI::$Event = $BaseEventX1a;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // X1b (R16-C1 non-overlapping zero-window SSE::abort()): dispatched connection under SETTINGS(0)
         // aborts SSE(3) to opened===0, then SSE(5) -> 2nd zero-window server abort fails ENHANCE_YOUR_CALM
         [$ConnX1b, $SockX1b, $PeerX1b] = $make();
         fwrite($PeerX1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX1b->reading($SockX1b);
         while (($dX1b = @fread($PeerX1b, 65536)) !== false && $dX1b !== '') {
         }
         $SseListX1b = [];
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseListX1b): Response {
            $Res->SSE->open();
            $SseListX1b[] = $Res->SSE;

            return $Res;
         };
         fwrite($PeerX1b, $zeroWin . $getHttp3);
         $ConnX1b->reading($SockX1b);
         while (($dX1b = @fread($PeerX1b, 65536)) !== false && $dX1b !== '') {
         }
         $x1bSequentialSseCapped = false;
         if (count($SseListX1b) === 1) {
            $SseAbort->invoke($SseListX1b[0]);
            $afterFirstX1b = $ConnX1b->rejected === false;
            fwrite($PeerX1b, $getW5);
            $ConnX1b->reading($SockX1b);
            while (($dX1b = @fread($PeerX1b, 65536)) !== false && $dX1b !== '') {
            }
            if (count($SseListX1b) === 2) {
               $SseAbort->invoke($SseListX1b[1]);
               $x1bSequentialSseCapped = $afterFirstX1b
                  && $ConnX1b->rejected === true
                  && $readGoaway($PeerX1b) === Errors::EnhanceYourCalm->value;
            }
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // X1c (R16-C1 batch expire()): 9 expired streams in one expire() pass pass aborts=9 to park()
         // and immediately trip undispatched uncompletedAborts > 8 -> ENHANCE_YOUR_CALM
         [$ConnX1c, $SockX1c, $PeerX1c] = $make();
         $batchPostsX1c = '';
         for ($i = 0; $i < 9; $i++) {
            $batchPostsX1c .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1 + $i * 2, $postBlockU);
         }
         fwrite($PeerX1c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $batchPostsX1c);
         $ConnX1c->reading($SockX1c);
         $DecX1c = $ConnX1c->Decoder;
         $x1cBatchExpireCapped = false;
         if ($DecX1c instanceof Decoder_HTTP2 && $DecX1c->opened === 9) {
            $pastNS = (int) hrtime(true) - 1;
            foreach ($DecX1c->Streams as $StX1c) {
               $StX1c->deadline = $pastNS;
            }
            $Expire->invoke($DecX1c);
            $x1cBatchExpireCapped = $ConnX1c->rejected === true
               && $readGoaway($PeerX1c) === Errors::EnhanceYourCalm->value;
         }

         // X2a (R16-C2): OPTIONS * under SETTINGS(0) after SSE::abort() (even past 10 s cooldown)
         // cannot wipe uncompletedAborts/streamAtSec; 2nd SSE::abort() still terminates ENHANCE_YOUR_CALM
         [$ConnX2a, $SockX2a, $PeerX2a] = $make();
         fwrite($PeerX2a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX2a->reading($SockX2a);
         while (($dX2a = @fread($PeerX2a, 65536)) !== false && $dX2a !== '') {
         }
         $DecX2a = $ConnX2a->Decoder;
         $SseListX2a = [];
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseListX2a): Response {
            if ($R->method === 'OPTIONS') {
               return $Res(code: 204, body: '');
            }
            $Res->SSE->open();
            $SseListX2a[] = $Res->SSE;

            return $Res;
         };
         fwrite($PeerX2a, $zeroWin . $getHttp3);
         $ConnX2a->reading($SockX2a);
         while (($dX2a = @fread($PeerX2a, 65536)) !== false && $dX2a !== '') {
         }
         $x2aOptionsNoWipe = false;
         if ($DecX2a instanceof Decoder_HTTP2 && count($SseListX2a) === 1) {
            $oldStreamX2a = time() - 2;
            $StreamAtProp->setValue($DecX2a, $oldStreamX2a);
            $SseAbort->invoke($SseListX2a[0]);
            $abortedStampedX2a = $AbortedAtProp->getValue($DecX2a) > 0;
            // Decay 10 s abort cooldown so OPTIONS * must be blocked by zeroData + starved/uncompletedAborts
            $AbortedAtProp->setValue($DecX2a, time() - 20);
            fwrite($PeerX2a, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $optionsBlockX));
            $ConnX2a->reading($SockX2a);
            while (($dX2a = @fread($PeerX2a, 65536)) !== false && $dX2a !== '') {
            }
            $preservedAfterOptions = $ConnX2a->rejected === false
               && $UncompletedAbortsProp->getValue($DecX2a) === 1
               && $StreamAtProp->getValue($DecX2a) === $oldStreamX2a
               && $ReadReclaim($ConnX2a)['reclaimIdle'] === false;
            fwrite($PeerX2a, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getBlock));
            $ConnX2a->reading($SockX2a);
            while (($dX2a = @fread($PeerX2a, 65536)) !== false && $dX2a !== '') {
            }
            if (count($SseListX2a) === 2) {
               $SseAbort->invoke($SseListX2a[1]);
               $x2aOptionsNoWipe = $abortedStampedX2a
                  && $preservedAfterOptions
                  && $ConnX2a->rejected === true
                  && $readGoaway($PeerX2a) === Errors::EnhanceYourCalm->value;
            }
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // X2b (R16-C2): 1-byte GET under SETTINGS(1) (starved) after SSE::abort() cannot wipe uncompletedAborts
         [$ConnX2b, $SockX2b, $PeerX2b] = $make();
         fwrite($PeerX2b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX2b->reading($SockX2b);
         while (($dX2b = @fread($PeerX2b, 65536)) !== false && $dX2b !== '') {
         }
         $DecX2b = $ConnX2b->Decoder;
         $SseListX2b = [];
         $oneByteWin = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 1));
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseListX2b): Response {
            if ($R->URI === '/tiny') {
               return $Res(body: 'x');
            }
            $Res->SSE->open();
            $SseListX2b[] = $Res->SSE;

            return $Res;
         };
         $tinyBlockX = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/tiny'],
            [':authority', 'localhost'],
         ]);
         fwrite($PeerX2b, $oneByteWin . $getHttp3);
         $ConnX2b->reading($SockX2b);
         while (($dX2b = @fread($PeerX2b, 65536)) !== false && $dX2b !== '') {
         }
         $x2bStarvedTinyNoWipe = false;
         if ($DecX2b instanceof Decoder_HTTP2 && count($SseListX2b) === 1) {
            $SseAbort->invoke($SseListX2b[0]);
            $AbortedAtProp->setValue($DecX2b, time() - 20);
            fwrite($PeerX2b, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $tinyBlockX));
            $ConnX2b->reading($SockX2b);
            while (($dX2b = @fread($PeerX2b, 65536)) !== false && $dX2b !== '') {
            }
            $preservedTiny = $ConnX2b->rejected === false
               && $UncompletedAbortsProp->getValue($DecX2b) === 1;
            fwrite($PeerX2b, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getBlock));
            $ConnX2b->reading($SockX2b);
            while (($dX2b = @fread($PeerX2b, 65536)) !== false && $dX2b !== '') {
            }
            if (count($SseListX2b) === 2) {
               $SseAbort->invoke($SseListX2b[1]);
               $x2bStarvedTinyNoWipe = $preservedTiny
                  && $ConnX2b->rejected === true
                  && $readGoaway($PeerX2b) === Errors::EnhanceYourCalm->value;
            }
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // X3a (R16-H1 same-read): undispatched POST(1) past connectionIdleTimeout receiving
         // DATA(1, 4096) + HEADERS(3, POST) in ONE read does NOT rewind incompleteSince to connectedAt
         [$ConnX3a, $SockX3a, $PeerX3a] = $make();
         fwrite($PeerX3a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnX3a->reading($SockX3a);
         $DecX3a = $ConnX3a->Decoder;
         $x3aSameReadSpared = false;
         if ($DecX3a instanceof Decoder_HTTP2) {
            $oldX3a = time() - 10;
            $ConnectedAtProp->setValue($DecX3a, $oldX3a);
            $StreamAtProp->setValue($DecX3a, $oldX3a);
            $IncompleteSinceProp->setValue($DecX3a, $oldX3a);
            $IdleProp->setValue($DecX3a, 0);
            fwrite($PeerX3a, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('U', 4096)) . $postJ3);
            $ConnX3a->reading($SockX3a);
            $x3aSameReadSpared = $ConnX3a->rejected === false
               && $DecX3a->opened === 2
               && $IncompleteSinceProp->getValue($DecX3a) > $oldX3a;
         }

         // X3b (R16-H1 completion): undispatched POST(1) completes 200 OK after DATA(1, 4096) + POST(3);
         // sibling POST(3) survives cleanly (incompleteSince was never rewound)
         [$ConnX3b, $SockX3b, $PeerX3b] = $make();
         fwrite($PeerX3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1);
         $ConnX3b->reading($SockX3b);
         $DecX3b = $ConnX3b->Decoder;
         $x3bSiblingCompletionSpared = false;
         if ($DecX3b instanceof Decoder_HTTP2) {
            $oldX3b = time() - 10;
            $ConnectedAtProp->setValue($DecX3b, $oldX3b);
            $StreamAtProp->setValue($DecX3b, $oldX3b);
            $IncompleteSinceProp->setValue($DecX3b, $oldX3b);
            fwrite($PeerX3b, Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('U', 4096)) . $postJ3);
            $ConnX3b->reading($SockX3b);
            fwrite($PeerX3b, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'done'));
            $ConnX3b->reading($SockX3b);
            $x3bSiblingCompletionSpared = $ConnX3b->rejected === false
               && $DecX3b->opened === 1
               && isSet($DecX3b->Streams[3]);
         }

         // X4 (R16-H2): single transient permit()===false on dispatched connection spares brand-new
         // multiplexed POST(3); 2nd refusal latches incompleteAborts===2 and fires GOAWAY immediately
         [$ConnX4, $SockX4, $PeerX4] = $make();
         fwrite($PeerX4, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX4->reading($SockX4);
         while (($dX4 = @fread($PeerX4, 65536)) !== false && $dX4 !== '') {
         }
         $DecX4 = $ConnX4->Decoder;
         $x4SinglePermitSpared = false;
         if ($DecX4 instanceof Decoder_HTTP2) {
            $oldX4 = time() - 20;
            $StreamAtProp->setValue($DecX4, $oldX4);
            fwrite($PeerX4, $postJ3);
            $ConnX4->reading($SockX4);
            $oldMaxPendingX4 = TCP_Server_CLI::$maxPendingBytes;
            TCP_Server_CLI::$maxPendingBytes = 65_536;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('X', 200_000));
            try {
               fwrite($PeerX4, $getW5);
               $ConnX4->reading($SockX4);
               $firstSparedX4 = $ConnX4->rejected === false
                  && $IncompleteAbortsProp->getValue($DecX4) === 1
                  && $ReadReclaim($ConnX4)['readAt'] > $oldX4;
               fwrite($PeerX4, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getBlock));
               $ConnX4->reading($SockX4);
               $x4SinglePermitSpared = $firstSparedX4
                  && $ConnX4->rejected === true
                  && $readGoaway($PeerX4) === Errors::None->value;
            }
            finally {
               TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingX4;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // X5a (R16-H3 single RST under TCP backpressure): guard() sets guardDeferred=true while
         // wait($Package)===true (churn===1, abortedAt===0, controlWrote===false, idleDeadline===0);
         // resume() fires GOAWAY(NO_ERROR) as soon as backpressure clears
         [$ConnX5a, $SockX5a, $PeerX5a] = $make();
         fwrite($PeerX5a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX5a->reading($SockX5a);
         while (($dX5a = @fread($PeerX5a, 65536)) !== false && $dX5a !== '') {
         }
         $DecX5a = $ConnX5a->Decoder;
         $x5aSingleRstBackpressured = false;
         if ($DecX5a instanceof Decoder_HTTP2) {
            $SuspendEventX5a = new class ($Connections) extends Select {
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return true;
               }
            };
            $BaseEventX5a = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $SuspendEventX5a;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               return $Res->defer(static function (Response $D): void {
                  Fiber::suspend('wait-x5a');
               });
            };
            try {
               $StreamAtProp->setValue($DecX5a, time() - 20);
               fwrite($PeerX5a, $getHttp3);
               $ConnX5a->reading($SockX5a);
               $ConnX5a->pendingBuffer = 'bp';
               $ConnX5a->writeRegistered = true;
               fwrite($PeerX5a, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value)));
               $ConnX5a->reading($SockX5a);
               $deferredArmedX5a = $ConnX5a->rejected === false
                  && $AbortedAtProp->getValue($DecX5a) === 0
                  && $ControlWroteProp->getValue($DecX5a) === false
                  && $IdleProp->getValue($DecX5a) === 0
                  && $GuardDeferredProp->getValue($DecX5a) === true;
               $ConnX5a->pendingBuffer = '';
               $ConnX5a->writeRegistered = false;
               $DecX5a->resume();
               $x5aSingleRstBackpressured = $deferredArmedX5a
                  && $ConnX5a->rejected === true
                  && $readGoaway($PeerX5a) === Errors::None->value;
            }
            finally {
               TCP_Server_CLI::$Event = $BaseEventX5a;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // X5b (R16-H3 expire() under TCP backpressure): expire() zeroes elapsed idleDeadline while
         // wait($Package)===true and sets guardDeferred=true so resume() closes immediately once clear
         [$ConnX5b, $SockX5b, $PeerX5b] = $make();
         fwrite($PeerX5b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX5b->reading($SockX5b);
         while (($dX5b = @fread($PeerX5b, 65536)) !== false && $dX5b !== '') {
         }
         $DecX5b = $ConnX5b->Decoder;
         $x5bExpireBackpressured = false;
         if ($DecX5b instanceof Decoder_HTTP2) {
            $StreamAtProp->setValue($DecX5b, time() - 20);
            $ControlWroteProp->setValue($DecX5b, false);
            $AbortedAtProp->setValue($DecX5b, 0);
            $IdleProp->setValue($DecX5b, (int) hrtime(true) - 1);
            $ConnX5b->pendingBuffer = 'bp';
            $ConnX5b->writeRegistered = true;
            $Expire->invoke($DecX5b);
            $deferredArmedX5b = $ConnX5b->rejected === false
               && $IdleProp->getValue($DecX5b) === 0
               && $GuardDeferredProp->getValue($DecX5b) === true;
            $ConnX5b->pendingBuffer = '';
            $ConnX5b->writeRegistered = false;
            $DecX5b->resume();
            $x5bExpireBackpressured = $deferredArmedX5b
               && $ConnX5b->rejected === true
               && $readGoaway($PeerX5b) === Errors::None->value;
         }

         // X6a & X6b (R16-PH4): non-sustained raw backlog & in-memory pad 1-byte WINDOW_UPDATE
         // does NOT refresh $Stream->drained or $outputDeadlines, while >= 16 KiB DOES
         [$ConnX6a, $SockX6a, $PeerX6a] = $make();
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('B', 32_768));
         fwrite($PeerX6a, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnX6a->reading($SockX6a);
         $DecX6a = $ConnX6a->Decoder;
         $x6aRawBacklogQuantum = false;
         if ($DecX6a instanceof Decoder_HTTP2 && isSet($DecX6a->Streams[1])) {
            $StX6a = $DecX6a->Streams[1];
            $oldDrainedX6a = time() - 20;
            $StX6a->drained = $oldDrainedX6a;
            $deadlinesBefore = $OutDeadlinesProp->getValue($DecX6a);
            $oldDeadlineX6a = $deadlinesBefore[1] ?? 0;
            $StX6a->window = 1;
            $DecX6a->window = 65_535;
            $Drain->invoke($DecX6a, $StX6a, 1, 65_536);
            $deadlinesAfter1B = $OutDeadlinesProp->getValue($DecX6a);
            $noRefresh1B = $StX6a->drained === $oldDrainedX6a
               && ($deadlinesAfter1B[1] ?? 0) === $oldDeadlineX6a;
            $StX6a->window = 16_384;
            $Drain->invoke($DecX6a, $StX6a, 1, 65_536);
            $deadlinesAfter16K = $OutDeadlinesProp->getValue($DecX6a);
            $x6aRawBacklogQuantum = $noRefresh1B
               && $StX6a->drained > $oldDrainedX6a
               && ($deadlinesAfter16K[1] ?? 0) > $oldDeadlineX6a;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         [$ConnX6b, $SockX6b, $PeerX6b] = $make();
         fwrite($PeerX6b, HTTP2::PREFACE . $zeroWin . $getHttp);
         $ConnX6b->reading($SockX6b);
         $DecX6b = $ConnX6b->Decoder;
         $x6bPadSegmentQuantum = false;
         if ($DecX6b instanceof Decoder_HTTP2 && isSet($DecX6b->Streams[1])) {
            $StX6b = $DecX6b->Streams[1];
            $StX6b->backlog = '';
            $StX6b->chunks = [['data' => str_repeat('P', 32_768), 'position' => 0]];
            $StX6b->chunk = 0;
            $oldDrainedX6b = time() - 20;
            $StX6b->drained = $oldDrainedX6b;
            $deadlinesBeforeB = $OutDeadlinesProp->getValue($DecX6b);
            $oldDeadlineX6b = $deadlinesBeforeB[1] ?? 0;
            $StX6b->window = 1;
            $DecX6b->window = 65_535;
            $Drain->invoke($DecX6b, $StX6b, 1, 65_536);
            $deadlinesAfter1BB = $OutDeadlinesProp->getValue($DecX6b);
            $noRefresh1BB = $StX6b->drained === $oldDrainedX6b
               && ($deadlinesAfter1BB[1] ?? 0) === $oldDeadlineX6b;
            $StX6b->window = 16_384;
            $Drain->invoke($DecX6b, $StX6b, 1, 65_536);
            $deadlinesAfter16KB = $OutDeadlinesProp->getValue($DecX6b);
            $x6bPadSegmentQuantum = $noRefresh1BB
               && $StX6b->drained > $oldDrainedX6b
               && ($deadlinesAfter16KB[1] ?? 0) > $oldDeadlineX6b;
         }

         // X7 (R16-L1): refuse() forwards States::Rejected from deny() immediately
         [$ConnX7, $SockX7, $PeerX7] = $make();
         fwrite($PeerX7, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $ConnX7->reading($SockX7);
         while (($dX7 = @fread($PeerX7, 65536)) !== false && $dX7 !== '') {
         }
         $DecX7 = $ConnX7->Decoder;
         $x7RefuseForwardsRejected = false;
         if ($DecX7 instanceof Decoder_HTTP2) {
            $RefuseMethod = new ReflectionMethod(Decoder_HTTP2::class, 'refuse');
            $SinceProp->setValue($DecX7, time());
            $ChurnProp->setValue($DecX7, Decoder_HTTP2::$resets);
            $resX7 = $RefuseMethod->invoke($DecX7, 1, 414);
            $x7RefuseForwardsRejected = $resX7 === States::Rejected
               && $ConnX7->rejected === true
               && $readGoaway($PeerX7) === Errors::EnhanceYourCalm->value;
         }

         // X8a & X8b (R16-PL1): excess-stream cap stamps abortedAt on churn >= 2, and
         // mid-CONTINUATION on dispatched idle connection downgrades Tier 3 -> Tier 2(d)
         [$ConnX8a, $SockX8a, $PeerX8a] = $make();
         $oldStreamsX8a = Decoder_HTTP2::$streams;
         Decoder_HTTP2::$streams = 1;
         try {
            fwrite($PeerX8a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $postJ1 . $getHttp3 . $getW5);
            $ConnX8a->reading($SockX8a);
            $DecX8a = $ConnX8a->Decoder;
            $x8aExcessAbortedAt = $DecX8a instanceof Decoder_HTTP2
               && $ChurnProp->getValue($DecX8a) >= 2
               && $AbortedAtProp->getValue($DecX8a) > 0;
         }
         finally {
            Decoder_HTTP2::$streams = $oldStreamsX8a;
         }

         [$ConnX8b, $SockX8b, $PeerX8b] = $make();
         fwrite($PeerX8b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnX8b->reading($SockX8b);
         while (($dX8b = @fread($PeerX8b, 65536)) !== false && $dX8b !== '') {
         }
         $DecX8b = $ConnX8b->Decoder;
         $x8bMidContinuationTier2 = false;
         if ($DecX8b instanceof Decoder_HTTP2) {
            $wasTier3 = $ReadReclaim($ConnX8b)['reclaimIdle'] === true;
            // Send HEADERS without END_HEADERS so $expected === 3 and $opened === 0
            fwrite($PeerX8b, Frame::pack(HTTP2::FRAME_HEADERS, 0, 3, substr($getBlock, 0, 2)));
            $ConnX8b->reading($SockX8b);
            $x8bMidContinuationTier2 = $wasTier3
               && $ConnX8b->rejected === false
               && $DecX8b->opened === 0
               && $ReadReclaim($ConnX8b)['reclaimIdle'] === false;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'X) Round 16 fixes hold: frame-order swap/sequential SSE/batch expire uncompletedAborts, OPTIONS*/tiny starved no-wipe, undispatched concurrent POST no-rewind, single transient permit spared, guardDeferred across resume, raw/pad 16 KiB drained quantum, refuse() forward, excess abortedAt & mid-CONTINUATION Tier 2(d)')
            ->expect([
               'x1a_swap_order_capped' => $x1aSwapOrderCapped,
               'x1b_sequential_sse_capped' => $x1bSequentialSseCapped,
               'x1c_batch_expire_capped' => $x1cBatchExpireCapped,
               'x2a_options_no_wipe' => $x2aOptionsNoWipe,
               'x2b_starved_tiny_no_wipe' => $x2bStarvedTinyNoWipe,
               'x3a_same_read_spared' => $x3aSameReadSpared,
               'x3b_sibling_completion_spared' => $x3bSiblingCompletionSpared,
               'x4_single_permit_spared' => $x4SinglePermitSpared,
               'x5a_single_rst_backpressured' => $x5aSingleRstBackpressured,
               'x5b_expire_backpressured' => $x5bExpireBackpressured,
               'x6a_raw_backlog_quantum' => $x6aRawBacklogQuantum,
               'x6b_pad_segment_quantum' => $x6bPadSegmentQuantum,
               'x7_refuse_forwards_rejected' => $x7RefuseForwardsRejected,
               'x8a_excess_aborted_at' => $x8aExcessAbortedAt,
               'x8b_mid_continuation_tier2' => $x8bMidContinuationTier2,
            ])
            ->to->be([
               'x1a_swap_order_capped' => true,
               'x1b_sequential_sse_capped' => true,
               'x1c_batch_expire_capped' => true,
               'x2a_options_no_wipe' => true,
               'x2b_starved_tiny_no_wipe' => true,
               'x3a_same_read_spared' => true,
               'x3b_sibling_completion_spared' => true,
               'x4_single_permit_spared' => true,
               'x5a_single_rst_backpressured' => true,
               'x5b_expire_backpressured' => true,
               'x6a_raw_backlog_quantum' => true,
               'x6b_pad_segment_quantum' => true,
               'x7_refuse_forwards_rejected' => true,
               'x8a_excess_aborted_at' => true,
               'x8b_mid_continuation_tier2' => true,
            ])
            ->assert();

         // --- Section Y: Round 17 fixes (R17-C1, R17-H1, R17-H2, R17-M1, R17-M2) ---
         TCP_Server_CLI::$connectionIdleTimeout = 5;
         $win16kY = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 16_384));

         // Y1a (R17-C1 Bypass A): after GET / 'ok' ($drainProgress===2), spaced deferred RST_STREAM
         // cycles interleaved with 0-DATA OPTIONS * cannot wipe uncompletedAborts -> ENHANCE_YOUR_CALM
         [$ConnY1a, $SockY1a, $PeerY1a] = $make();
         fwrite($PeerY1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY1a->reading($SockY1a);
         while (($dY1a = @fread($PeerY1a, 65536)) !== false && $dY1a !== '') {
         }
         $DecY1a = $ConnY1a->Decoder;
         $y1aOptionsNoResetAborts = false;
         if ($DecY1a instanceof Decoder_HTTP2) {
            $SuspendEventY1a = new class ($Connections) extends Select {
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return true;
               }
            };
            $BaseEventY1a = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $SuspendEventY1a;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               if ($R->method === 'OPTIONS') {
                  return $Res(code: 204, body: '');
               }
               return $Res->defer(static function (Response $D): void {
                  Fiber::suspend('wait-y1a');
               });
            };
            try {
               $oldResetsY1a = Decoder_HTTP2::$resets;
               Decoder_HTTP2::$resets = 4;
               fwrite($PeerY1a, $getHttp3);
               $ConnY1a->reading($SockY1a);
               $curSid = 3;
               $nextSid = 5;
               for ($k = 0; $k < 5 && $ConnY1a->rejected === false; $k++) {
                  $SinceProp->setValue($DecY1a, time() - 20);
                  $optSid = $nextSid;
                  $deferSid = $nextSid + 2;
                  $nextSid += 4;
                  fwrite(
                     $PeerY1a,
                     Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $curSid, pack('N', Errors::Cancel->value))
                     . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $optSid, $optionsBlockX)
                     . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $deferSid, $getBlock)
                  );
                  $ConnY1a->reading($SockY1a);
                  $curSid = $deferSid;
               }
               $y1aOptionsNoResetAborts = $ConnY1a->rejected === true
                  && $readGoaway($PeerY1a) === Errors::EnhanceYourCalm->value;
            }
            finally {
               Decoder_HTTP2::$resets = $oldResetsY1a ?? 64;
               TCP_Server_CLI::$Event = $BaseEventY1a;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // Y1b (R17-C1 Bypass B): after GET / 'ok' ($drainProgress===2), SETTINGS(0) + SSE::abort(),
         // decay cooldown, SETTINGS(16384) + OPTIONS * (0 DATA) cannot wipe uncompletedAborts
         [$ConnY1b, $SockY1b, $PeerY1b] = $make();
         fwrite($PeerY1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY1b->reading($SockY1b);
         while (($dY1b = @fread($PeerY1b, 65536)) !== false && $dY1b !== '') {
         }
         $DecY1b = $ConnY1b->Decoder;
         $SseListY1b = [];
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseListY1b): Response {
            if ($R->method === 'OPTIONS') {
               return $Res(code: 204, body: '');
            }
            $Res->SSE->open();
            $SseListY1b[] = $Res->SSE;

            return $Res;
         };
         fwrite($PeerY1b, $zeroWin . $getHttp3);
         $ConnY1b->reading($SockY1b);
         while (($dY1b = @fread($PeerY1b, 65536)) !== false && $dY1b !== '') {
         }
         $y1bSettingsToggleOptionsNoWipe = false;
         if ($DecY1b instanceof Decoder_HTTP2 && count($SseListY1b) === 1) {
            $SseAbort->invoke($SseListY1b[0]);
            $AbortedAtProp->setValue($DecY1b, time() - 20);
            fwrite($PeerY1b, $win16kY . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $optionsBlockX));
            $ConnY1b->reading($SockY1b);
            while (($dY1b = @fread($PeerY1b, 65536)) !== false && $dY1b !== '') {
            }
            $keptY1b = $ConnY1b->rejected === false && $UncompletedAbortsProp->getValue($DecY1b) === 1;
            fwrite($PeerY1b, $zeroWin . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getBlock));
            $ConnY1b->reading($SockY1b);
            while (($dY1b = @fread($PeerY1b, 65536)) !== false && $dY1b !== '') {
            }
            if (count($SseListY1b) === 2) {
               $SseAbort->invoke($SseListY1b[1]);
               $y1bSettingsToggleOptionsNoWipe = $keptY1b
                  && $ConnY1b->rejected === true
                  && $readGoaway($PeerY1b) === Errors::EnhanceYourCalm->value;
            }
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Y1c (R17-C1 Bypass C): after GET / 'ok' ($drainProgress===2), SETTINGS(0) + OPTIONS *
         // (0 DATA) cannot refresh streamAtSec or stay Tier 3
         [$ConnY1c, $SockY1c, $PeerY1c] = $make();
         fwrite($PeerY1c, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY1c->reading($SockY1c);
         while (($dY1c = @fread($PeerY1c, 65536)) !== false && $dY1c !== '') {
         }
         $DecY1c = $ConnY1c->Decoder;
         $y1cZeroWinOptionsNoRefresh = false;
         if ($DecY1c instanceof Decoder_HTTP2) {
            $oldStreamY1c = time() - 2;
            $StreamAtProp->setValue($DecY1c, $oldStreamY1c);
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(code: 204, body: '');
            fwrite($PeerY1c, $zeroWin . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $optionsBlockX));
            $ConnY1c->reading($SockY1c);
            while (($dY1c = @fread($PeerY1c, 65536)) !== false && $dY1c !== '') {
            }
            $y1cZeroWinOptionsNoRefresh = $ConnY1c->rejected === false
               && $StreamAtProp->getValue($DecY1c) === $oldStreamY1c
               && $ReadReclaim($ConnY1c)['reclaimIdle'] === false;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // Y1d (R17-C1 streamSent isolation): open SSE(1) draining 1 byte does not leak into concurrent OPTIONS *(3)
         [$ConnY1d, $SockY1d, $PeerY1d] = $make();
         $SseRefY1d = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefY1d): Response {
            if ($R->method === 'OPTIONS') {
               return $Res(code: 204, body: '');
            }
            $Res->SSE->open();
            $SseRefY1d = $Res->SSE;

            return $Res;
         };
         fwrite($PeerY1d, HTTP2::PREFACE . $oneByteWin . $getHttp);
         $ConnY1d->reading($SockY1d);
         $DecY1d = $ConnY1d->Decoder;
         $y1dStreamSentIsolated = false;
         if ($DecY1d instanceof Decoder_HTTP2 && $SseRefY1d instanceof SSE && isSet($DecY1d->Streams[1])) {
            $DecY1d->Streams[1]->backlog = 'AB';
            $Drain->invoke($DecY1d, $DecY1d->Streams[1], 1, 65_536);
            $oldStreamY1d = time() - 2;
            $StreamAtProp->setValue($DecY1d, $oldStreamY1d);
            fwrite($PeerY1d, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $optionsBlockX));
            $ConnY1d->reading($SockY1d);
            $y1dStreamSentIsolated = $StreamAtProp->getValue($DecY1d) === $oldStreamY1d;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Y2a (R17-H1 Bypass A): default Remote->window=65535, connection window=0, SSE::abort(),
         // decay cooldown, WINDOW_UPDATE(0, 2) + 1-byte GET /tiny (leaving window=1 < 16384) cannot wipe uncompletedAborts
         [$ConnY2a, $SockY2a, $PeerY2a] = $make();
         fwrite($PeerY2a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY2a->reading($SockY2a);
         while (($dY2a = @fread($PeerY2a, 65536)) !== false && $dY2a !== '') {
         }
         $DecY2a = $ConnY2a->Decoder;
         $SseRefY2a = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefY2a): Response {
            if ($R->URI === '/tiny') {
               return $Res(body: 'x');
            }
            $Res->SSE->open();
            $SseRefY2a = $Res->SSE;

            return $Res;
         };
         $y2aConnWin1NoWipe = false;
         if ($DecY2a instanceof Decoder_HTTP2) {
            $DecY2a->window = 0;
            fwrite($PeerY2a, $getHttp3);
            $ConnY2a->reading($SockY2a);
            if ($SseRefY2a instanceof SSE) {
               $oldStreamY2a = time() - 2;
               $StreamAtProp->setValue($DecY2a, $oldStreamY2a);
               $SseAbort->invoke($SseRefY2a);
               $AbortedAtProp->setValue($DecY2a, time() - 20);
               fwrite(
                  $PeerY2a,
                  Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 2))
                  . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $tinyBlockX)
               );
               $ConnY2a->reading($SockY2a);
               $y2aConnWin1NoWipe = $DecY2a->window === 1
                  && $UncompletedAbortsProp->getValue($DecY2a) === 1
                  && $StreamAtProp->getValue($DecY2a) === $oldStreamY2a;
            }
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Y2b (R17-H1 Bypass B): default Remote->window=65535, connection window=1, 9 permit()===false
         // refusals stamp abortedAt on #2 and hit ENHANCE_YOUR_CALM at #9 (not 256)
         [$ConnY2b, $SockY2b, $PeerY2b] = $make();
         fwrite($PeerY2b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY2b->reading($SockY2b);
         while (($dY2b = @fread($PeerY2b, 65536)) !== false && $dY2b !== '') {
         }
         $DecY2b = $ConnY2b->Decoder;
         $y2bConnWin1Capped = false;
         if ($DecY2b instanceof Decoder_HTTP2) {
            $DecY2b->window = 1;
            $oldMaxPendingY2b = TCP_Server_CLI::$maxPendingBytes;
            TCP_Server_CLI::$maxPendingBytes = 65_536;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('X', 200_000));
            try {
               $abortedAtOn2 = false;
               for ($k = 0; $k < 9 && $ConnY2b->rejected === false; $k++) {
                  $sid = 3 + $k * 2;
                  fwrite($PeerY2b, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $getBlock));
                  $ConnY2b->reading($SockY2b);
                  if ($ConnY2b->rejected === false) {
                     while (($dY2b = @fread($PeerY2b, 65536)) !== false && $dY2b !== '') {
                     }
                  }
                  if ($k === 1) {
                     $abortedAtOn2 = $AbortedAtProp->getValue($DecY2b) > 0;
                  }
               }
               $y2bConnWin1Capped = $abortedAtOn2
                  && $ConnY2b->rejected === true
                  && $readGoaway($PeerY2b) === Errors::EnhanceYourCalm->value;
            }
            finally {
               TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingY2b;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // Y3a (R17-H2 Trace A): standard 65535-window client downloading 100 KiB on Stream 1 (driving
         // window=0) + 2 transient permit()===false refusals on Streams 3 & 5 in same RTT survives cleanly
         [$ConnY3a, $SockY3a, $PeerY3a] = $make();
         $oldMaxPendingY3a = TCP_Server_CLI::$maxPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = 262_144;
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            if ($R->URI === '/big') {
               return $Res(body: str_repeat('D', 100_000));
            }
            return $Res(body: str_repeat('X', 400_000));
         };
         $bigBlockY = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/big'],
            [':authority', 'localhost'],
         ]);
         $y3aDefaultWinRefusalsSpared = false;
         try {
            fwrite(
               $PeerY3a,
               HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $bigBlockY)
               . $getHttp3
               . $getW5
            );
            $ConnY3a->reading($SockY3a);
            while (($dY3a = @fread($PeerY3a, 65536)) !== false && $dY3a !== '') {
            }
            $DecY3a = $ConnY3a->Decoder;
            $sparedMidRtt = $DecY3a instanceof Decoder_HTTP2
               && $ConnY3a->rejected === false
               && $DecY3a->window === 0
               && isSet($DecY3a->Streams[1]);
            // Client WINDOW_UPDATE completes Stream 1 cleanly
            fwrite(
               $PeerY3a,
               Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_535))
               . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 65_535))
            );
            $ConnY3a->reading($SockY3a);
            while (($dY3a = @fread($PeerY3a, 65536)) !== false && $dY3a !== '') {
            }
            $y3aDefaultWinRefusalsSpared = $sparedMidRtt
               && $ConnY3a->rejected === false
               && $DecY3a instanceof Decoder_HTTP2
               && $DecY3a->opened === 0
               && $UncompletedAbortsProp->getValue($DecY3a) === 0;
         }
         finally {
            TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingY3a;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // Y3b (R17-H2 Trace B): 65,535-byte Stream 1 (window=0) + pipelined 304 on Stream 3 -> Tier 2(d),
         // then WINDOW_UPDATE(0, 65535) promotes healthy idle connection back to Tier 3 preserving streamAtSec
         [$ConnY3b, $SockY3b, $PeerY3b] = $make();
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            if ($R->URI === '/big') {
               return $Res(body: str_repeat('E', 65_535));
            }
            return $Res(code: 304, body: '');
         };
         fwrite(
            $PeerY3b,
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $bigBlockY)
            . $getHttp3
         );
         $ConnY3b->reading($SockY3b);
         while (($dY3b = @fread($PeerY3b, 65536)) !== false && $dY3b !== '') {
         }
         $DecY3b = $ConnY3b->Decoder;
         $y3bWuPromotesTier3 = false;
         if ($DecY3b instanceof Decoder_HTTP2) {
            $oldStreamY3b = time() - 2;
            $StreamAtProp->setValue($DecY3b, $oldStreamY3b);
            $demotedBeforeWu = $DecY3b->window === 0 && $ReadReclaim($ConnY3b)['reclaimIdle'] === false;
            fwrite($PeerY3b, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_535)));
            $ConnY3b->reading($SockY3b);
            $metaY3b = $ReadReclaim($ConnY3b);
            $y3bWuPromotesTier3 = $demotedBeforeWu
               && $ConnY3b->rejected === false
               && $metaY3b['reclaimIdle'] === true
               && $metaY3b['readAt'] === $oldStreamY3b;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Y4a (R17-M1): expired guardDeferred connection receiving POST(3) + DATA(3, 4096) while
         // wait($Package)===true keeps guardDeferred=true & historical incompleteSince -> resume() closes
         [$ConnY4a, $SockY4a, $PeerY4a] = $make();
         fwrite($PeerY4a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY4a->reading($SockY4a);
         while (($dY4a = @fread($PeerY4a, 65536)) !== false && $dY4a !== '') {
         }
         $DecY4a = $ConnY4a->Decoder;
         $y4aGuardDeferredBlocksPost = false;
         if ($DecY4a instanceof Decoder_HTTP2) {
            $oldY4a = time() - 20;
            $StreamAtProp->setValue($DecY4a, $oldY4a);
            $IdleProp->setValue($DecY4a, (int) hrtime(true) - 1);
            $ConnY4a->pendingBuffer = 'bp';
            $ConnY4a->writeRegistered = true;
            $Expire->invoke($DecY4a);
            fwrite($PeerY4a, $postJ3 . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('M', 4096)));
            $ConnY4a->reading($SockY4a);
            $stillAnchoredY4a = $ConnY4a->rejected === false
               && $GuardDeferredProp->getValue($DecY4a) === true
               && $IncompleteSinceProp->getValue($DecY4a) === $oldY4a;
            $ConnY4a->pendingBuffer = '';
            $ConnY4a->writeRegistered = false;
            $DecY4a->resume();
            $y4aGuardDeferredBlocksPost = $stillAnchoredY4a
               && $ConnY4a->rejected === true
               && $readGoaway($PeerY4a) === Errors::None->value;
         }

         // Y4b (R17-M1): expired guardDeferred connection receiving 0-DATA OPTIONS * while
         // wait($Package)===true cannot clear guardDeferred or refresh streamAtSec -> resume() closes
         [$ConnY4b, $SockY4b, $PeerY4b] = $make();
         fwrite($PeerY4b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY4b->reading($SockY4b);
         while (($dY4b = @fread($PeerY4b, 65536)) !== false && $dY4b !== '') {
         }
         $DecY4b = $ConnY4b->Decoder;
         $y4bGuardDeferredBlocksOptions = false;
         if ($DecY4b instanceof Decoder_HTTP2) {
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(code: 204, body: '');
            $oldY4b = time() - 20;
            $StreamAtProp->setValue($DecY4b, $oldY4b);
            $IdleProp->setValue($DecY4b, (int) hrtime(true) - 1);
            // Saturate kernel send buffer so OPTIONS * response stays queued in pendingBuffer
            $fillY4b = str_repeat('F', 65536);
            for ($k = 0; $k < 64; $k++) {
               $w = @fwrite($SockY4b, $fillY4b);
               if ($w === false || $w === 0) {
                  break;
               }
            }
            $ConnY4b->pendingBuffer = 'bp';
            $ConnY4b->writeRegistered = true;
            $Expire->invoke($DecY4b);
            fwrite($PeerY4b, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $optionsBlockX));
            $ConnY4b->reading($SockY4b);
            $stillExpiredY4b = $ConnY4b->rejected === false
               && $GuardDeferredProp->getValue($DecY4b) === true
               && $StreamAtProp->getValue($DecY4b) === $oldY4b;
            while (($dY4b = @fread($PeerY4b, 65536)) !== false && $dY4b !== '') {
            }
            $ConnY4b->pendingBuffer = '';
            $ConnY4b->writeRegistered = false;
            $DecY4b->resume();
            $y4bGuardDeferredBlocksOptions = $stillExpiredY4b
               && $ConnY4b->rejected === true
               && $readGoaway($PeerY4b) === Errors::None->value;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // Y5a (R17-M2 Part 1): concurrent SSE(1) completing via park(true) while Stream 3 is mid-CONTINUATION
         // keeps Tier 2(d) (reclaimIdle===false, parkedResponse===false)
         [$ConnY5a, $SockY5a, $PeerY5a] = $make();
         $SseRefY5a = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefY5a): Response {
            $Res->SSE->open();
            $SseRefY5a = $Res->SSE;

            return $Res;
         };
         fwrite($PeerY5a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY5a->reading($SockY5a);
         $DecY5a = $ConnY5a->Decoder;
         $y5aMidContCloseStaysTier2 = false;
         if ($DecY5a instanceof Decoder_HTTP2 && $SseRefY5a instanceof SSE) {
            fwrite($PeerY5a, Frame::pack(HTTP2::FRAME_HEADERS, 0, 3, substr($getBlock, 0, 2)));
            $ConnY5a->reading($SockY5a);
            $SseRefY5a->close();
            $y5aMidContCloseStaysTier2 = $ConnY5a->rejected === false
               && $DecY5a->opened === 0
               && $ReadReclaim($ConnY5a)['reclaimIdle'] === false
               && $ParkedRespProp->getValue($DecY5a) === false;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Y5b (R17-M2 Part 2): dispatched connection under SETTINGS(0) after SSE::abort() at opened===0
         // stays Tier 2(d) (reclaimIdle===false)
         [$ConnY5b, $SockY5b, $PeerY5b] = $make();
         fwrite($PeerY5b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnY5b->reading($SockY5b);
         while (($dY5b = @fread($PeerY5b, 65536)) !== false && $dY5b !== '') {
         }
         $SseRefY5b = null;
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseRefY5b): Response {
            $Res->SSE->open();
            $SseRefY5b = $Res->SSE;

            return $Res;
         };
         fwrite($PeerY5b, $zeroWin . $getHttp3);
         $ConnY5b->reading($SockY5b);
         $DecY5b = $ConnY5b->Decoder;
         $y5bStarvedAbortStaysTier2 = false;
         if ($DecY5b instanceof Decoder_HTTP2 && $SseRefY5b instanceof SSE) {
            $SseAbort->invoke($SseRefY5b);
            $y5bStarvedAbortStaysTier2 = $ConnY5b->rejected === false
               && $DecY5b->opened === 0
               && $ReadReclaim($ConnY5b)['reclaimIdle'] === false;
         }
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'Y) Round 17 fixes hold: per-stream streamSent $zeroData, symmetric $starved vs $peerStarved, default-window 1-RTT refusals & WINDOW_UPDATE Tier 3 promotion, guardDeferred across POST/DATA/OPTIONS*, mid-CONTINUATION & starved-abort Tier 2(d)')
            ->expect([
               'y1a_options_no_reset_aborts' => $y1aOptionsNoResetAborts,
               'y1b_settings_toggle_options_no_wipe' => $y1bSettingsToggleOptionsNoWipe,
               'y1c_zero_win_options_no_refresh' => $y1cZeroWinOptionsNoRefresh,
               'y1d_stream_sent_isolated' => $y1dStreamSentIsolated,
               'y2a_conn_win1_no_wipe' => $y2aConnWin1NoWipe,
               'y2b_conn_win1_capped' => $y2bConnWin1Capped,
               'y3a_default_win_refusals_spared' => $y3aDefaultWinRefusalsSpared,
               'y3b_wu_promotes_tier3' => $y3bWuPromotesTier3,
               'y4a_guard_deferred_blocks_post' => $y4aGuardDeferredBlocksPost,
               'y4b_guard_deferred_blocks_options' => $y4bGuardDeferredBlocksOptions,
               'y5a_mid_cont_close_stays_tier2' => $y5aMidContCloseStaysTier2,
               'y5b_starved_abort_stays_tier2' => $y5bStarvedAbortStaysTier2,
            ])
            ->to->be([
               'y1a_options_no_reset_aborts' => true,
               'y1b_settings_toggle_options_no_wipe' => true,
               'y1c_zero_win_options_no_refresh' => true,
               'y1d_stream_sent_isolated' => true,
               'y2a_conn_win1_no_wipe' => true,
               'y2b_conn_win1_capped' => true,
               'y3a_default_win_refusals_spared' => true,
               'y3b_wu_promotes_tier3' => true,
               'y4a_guard_deferred_blocks_post' => true,
               'y4b_guard_deferred_blocks_options' => true,
               'y5a_mid_cont_close_stays_tier2' => true,
               'y5b_starved_abort_stays_tier2' => true,
            ])
            ->assert();

         // --- Section Z: Round 18 fixes (R18-H1, R18-H2, R18-PM1, R18-PM2, R18-L1) ---
         $GuardExpiredProp = new ReflectionProperty(Decoder_HTTP2::class, 'guardExpired');
         TCP_Server_CLI::$connectionIdleTimeout = 5;

         // Z1a (R18-H1 Trace A): non-expired backpressured response drain + multiplexed POST upload:
         // guard() sets guardDeferred=true while leaving guardExpired=false so 4 KiB DATA still refreshes
         // incompleteSince and resume() spares the active upload
         [$ConnZ1a, $SockZ1a, $PeerZ1a] = $make();
         fwrite($PeerZ1a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ1a->reading($SockZ1a);
         while (($dZ1a = @fread($PeerZ1a, 65536)) !== false && $dZ1a !== '') {
         }
         $DecZ1a = $ConnZ1a->Decoder;
         $z1aBackpressuredUploadSpared = false;
         if ($DecZ1a instanceof Decoder_HTTP2) {
            $ConnZ1a->pendingBuffer = 'draining-big';
            $ConnZ1a->writeRegistered = true;
            fwrite($PeerZ1a, $postJ3);
            $ConnZ1a->reading($SockZ1a);
            $notExpiredOnOpen = $GuardDeferredProp->getValue($DecZ1a) === true
               && $GuardExpiredProp->getValue($DecZ1a) === false;
            // Simulate response draining past connectionIdleTimeout while POST actively uploads 4 KiB chunks
            $oldZ1a = time() - 10;
            $StreamAtProp->setValue($DecZ1a, $oldZ1a);
            $IncompleteSinceProp->setValue($DecZ1a, $oldZ1a);
            fwrite($PeerZ1a, Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 4096)));
            $ConnZ1a->reading($SockZ1a);
            $refreshedZ1a = $IncompleteSinceProp->getValue($DecZ1a) > $oldZ1a;
            $ConnZ1a->pendingBuffer = '';
            $ConnZ1a->writeRegistered = false;
            $DecZ1a->resume();
            $z1aBackpressuredUploadSpared = $notExpiredOnOpen
               && $refreshedZ1a
               && $ConnZ1a->rejected === false
               && $DecZ1a->opened === 1;
         }

         // Z1b (R18-H1 Trace B): non-expired backpressured drain + PING + 304 completes cleanly
         // and survives resume() without false GOAWAY
         [$ConnZ1b, $SockZ1b, $PeerZ1b] = $make();
         fwrite($PeerZ1b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ1b->reading($SockZ1b);
         while (($dZ1b = @fread($PeerZ1b, 65536)) !== false && $dZ1b !== '') {
         }
         $DecZ1b = $ConnZ1b->Decoder;
         $z1bBackpressured304Spared = false;
         if ($DecZ1b instanceof Decoder_HTTP2) {
            $fillZ1b = str_repeat('F', 65536);
            for ($k = 0; $k < 64; $k++) {
               $w = @fwrite($SockZ1b, $fillZ1b);
               if ($w === false || $w === 0) {
                  break;
               }
            }
            $ConnZ1b->pendingBuffer = 'draining-big';
            $ConnZ1b->writeRegistered = true;
            $pingZ1b = Frame::pack(HTTP2::FRAME_PING, 0, 0, '11223344');
            fwrite($PeerZ1b, $pingZ1b);
            $ConnZ1b->reading($SockZ1b);
            $pingNotExpired = $GuardDeferredProp->getValue($DecZ1b) === true
               && $GuardExpiredProp->getValue($DecZ1b) === false;
            // Now streamAtSec ages past idle timeout while draining, then 304 completes cleanly
            $StreamAtProp->setValue($DecZ1b, time() - 10);
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(code: 304, body: '');
            fwrite($PeerZ1b, $getHttp3);
            $ConnZ1b->reading($SockZ1b);
            while (($dZ1b = @fread($PeerZ1b, 65536)) !== false && $dZ1b !== '') {
            }
            $ConnZ1b->pendingBuffer = '';
            $ConnZ1b->writeRegistered = false;
            $DecZ1b->resume();
            $z1bBackpressured304Spared = $pingNotExpired
               && $ConnZ1b->rejected === false
               && $DecZ1b->opened === 0
               && $ReadReclaim($ConnZ1b)['reclaimIdle'] === true;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // Z2 (R18-H2): default 65,535-window client downloading 70,000 B (tail 4,465 < 16 KiB) + 1
         // transient permit()===false refusal recovers cleanly to Tier 3 when Stream 1 completes
         [$ConnZ2, $SockZ2, $PeerZ2] = $make();
         $oldMaxPendingZ2 = TCP_Server_CLI::$maxPendingBytes;
         TCP_Server_CLI::$maxPendingBytes = 262_144;
         SAPI::$Handler = static function (Request $R, Response $Res): Response {
            if ($R->URI === '/big') {
               return $Res(body: str_repeat('D', 70_000));
            }
            return $Res(body: str_repeat('X', 400_000));
         };
         $z2Tail70kRecovers = false;
         try {
            fwrite(
               $PeerZ2,
               HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $bigBlockY)
               . $getHttp3
            );
            $ConnZ2->reading($SockZ2);
            while (($dZ2 = @fread($PeerZ2, 65536)) !== false && $dZ2 !== '') {
            }
            $DecZ2 = $ConnZ2->Decoder;
            fwrite(
               $PeerZ2,
               Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 65_535))
               . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 65_535))
            );
            $ConnZ2->reading($SockZ2);
            while (($dZ2 = @fread($PeerZ2, 65536)) !== false && $dZ2 !== '') {
            }
            $z2Tail70kRecovers = $DecZ2 instanceof Decoder_HTTP2
               && $ConnZ2->rejected === false
               && $DecZ2->opened === 0
               && $StalledSinceProp->getValue($DecZ2) === 0
               && $StalledAbortedProp->getValue($DecZ2) === false
               && $UncompletedAbortsProp->getValue($DecZ2) === 0
               && $IncompleteAbortsProp->getValue($DecZ2) === 0
               && $IdleProp->getValue($DecZ2) === 0
               && $ReadReclaim($ConnZ2)['reclaimIdle'] === true;
         }
         finally {
            TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingZ2;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
         }

         // Z3a (R18-PM1 Primary): expired guardExpired connection receiving SETTINGS(0) + GET /
         // while backpressured anchors stalledSince on streamAtSec so resume() closes immediately
         [$ConnZ3a, $SockZ3a, $PeerZ3a] = $make();
         fwrite($PeerZ3a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ3a->reading($SockZ3a);
         while (($dZ3a = @fread($PeerZ3a, 65536)) !== false && $dZ3a !== '') {
         }
         $DecZ3a = $ConnZ3a->Decoder;
         $z3aExpiredSettingsGetClosed = false;
         if ($DecZ3a instanceof Decoder_HTTP2) {
            $oldZ3a = time() - 20;
            $StreamAtProp->setValue($DecZ3a, $oldZ3a);
            $IdleProp->setValue($DecZ3a, (int) hrtime(true) - 1);
            $fillZ3a = str_repeat('F', 65536);
            for ($k = 0; $k < 64; $k++) {
               $w = @fwrite($SockZ3a, $fillZ3a);
               if ($w === false || $w === 0) {
                  break;
               }
            }
            $ConnZ3a->pendingBuffer = 'bp';
            $ConnZ3a->writeRegistered = true;
            $Expire->invoke($DecZ3a);
            fwrite($PeerZ3a, $zeroWin . $getHttp3);
            $ConnZ3a->reading($SockZ3a);
            $anchoredOldZ3a = $ConnZ3a->rejected === false
               && $StalledSinceProp->getValue($DecZ3a) === $oldZ3a
               && $ReadReclaim($ConnZ3a)['readAt'] === $oldZ3a;
            while (($dZ3a = @fread($PeerZ3a, 65536)) !== false && $dZ3a !== '') {
            }
            $ConnZ3a->pendingBuffer = '';
            $ConnZ3a->writeRegistered = false;
            $DecZ3a->resume();
            $z3aExpiredSettingsGetClosed = $anchoredOldZ3a
               && $ConnZ3a->rejected === true
               && $readGoaway($PeerZ3a) === Errors::None->value;
         }

         // Z3b (R18-PM1 Secondary): incompleteAborts===1 + POST + expire() while backpressured ->
         // guard() clamps on $wasExpired and resume() closes immediately instead of extending
         [$ConnZ3b, $SockZ3b, $PeerZ3b] = $make();
         fwrite($PeerZ3b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ3b->reading($SockZ3b);
         while (($dZ3b = @fread($PeerZ3b, 65536)) !== false && $dZ3b !== '') {
         }
         $DecZ3b = $ConnZ3b->Decoder;
         $z3bExpiredIncompleteClosed = false;
         if ($DecZ3b instanceof Decoder_HTTP2) {
            $oldZ3b = time() - 20;
            $StreamAtProp->setValue($DecZ3b, $oldZ3b);
            $IncompleteAbortsProp->setValue($DecZ3b, 1);
            fwrite($PeerZ3b, $postJ3);
            $ConnZ3b->reading($SockZ3b);
            $IdleProp->setValue($DecZ3b, (int) hrtime(true) - 1);
            $ConnZ3b->pendingBuffer = 'bp';
            $ConnZ3b->writeRegistered = true;
            $Expire->invoke($DecZ3b);
            $ConnZ3b->pendingBuffer = '';
            $ConnZ3b->writeRegistered = false;
            $DecZ3b->resume();
            $z3bExpiredIncompleteClosed = $ConnZ3b->rejected === true
               && $readGoaway($PeerZ3b) === Errors::None->value;
         }

         // Z4a & Z4b (R18-PM2): repeated deferred RST_STREAM churn and connection-window-starved
         // server refusal #1 demote to Tier 2(d) (reclaimIdle===false)
         [$ConnZ4a, $SockZ4a, $PeerZ4a] = $make();
         fwrite($PeerZ4a, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ4a->reading($SockZ4a);
         while (($dZ4a = @fread($PeerZ4a, 65536)) !== false && $dZ4a !== '') {
         }
         $DecZ4a = $ConnZ4a->Decoder;
         $z4aChurnDemotesTier2 = false;
         if ($DecZ4a instanceof Decoder_HTTP2) {
            $SuspendEventZ4a = new class ($Connections) extends Select {
               public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool
               {
                  return true;
               }
            };
            $BaseEventZ4a = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $SuspendEventZ4a;
            SAPI::$Handler = static function (Request $R, Response $Res): Response {
               return $Res->defer(static function (Response $D): void {
                  Fiber::suspend('wait-z4a');
               });
            };
            try {
               fwrite(
                  $PeerZ4a,
                  $getHttp3
                  . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', Errors::Cancel->value))
                  . $getW5
                  . Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value))
               );
               $ConnZ4a->reading($SockZ4a);
               $z4aChurnDemotesTier2 = $ConnZ4a->rejected === false
                  && $DecZ4a->opened === 0
                  && $ReadReclaim($ConnZ4a)['reclaimIdle'] === false;
            }
            finally {
               TCP_Server_CLI::$Event = $BaseEventZ4a;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         [$ConnZ4b, $SockZ4b, $PeerZ4b] = $make();
         fwrite($PeerZ4b, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ4b->reading($SockZ4b);
         while (($dZ4b = @fread($PeerZ4b, 65536)) !== false && $dZ4b !== '') {
         }
         $DecZ4b = $ConnZ4b->Decoder;
         $z4bConnStarvedRefusalTier2 = false;
         if ($DecZ4b instanceof Decoder_HTTP2) {
            $DecZ4b->window = 0;
            $oldMaxPendingZ4b = TCP_Server_CLI::$maxPendingBytes;
            TCP_Server_CLI::$maxPendingBytes = 65_536;
            SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: str_repeat('X', 200_000));
            try {
               fwrite($PeerZ4b, $getHttp3);
               $ConnZ4b->reading($SockZ4b);
               $z4bConnStarvedRefusalTier2 = $ConnZ4b->rejected === false
                  && $DecZ4b->opened === 0
                  && $ReadReclaim($ConnZ4b)['reclaimIdle'] === false;
            }
            finally {
               TCP_Server_CLI::$maxPendingBytes = $oldMaxPendingZ4b;
               SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');
            }
         }

         // Z5 (R18-L1): re-entrant SSE::$Close hook during SSE::abort() closing a 0-DATA sibling SSE
         // stream under SETTINGS(0) does NOT inherit aborted Stream 1's $streamSent bytes
         [$ConnZ5, $SockZ5, $PeerZ5] = $make();
         $SseListZ5 = [];
         SAPI::$Handler = static function (Request $R, Response $Res) use (&$SseListZ5): Response {
            $CloseZ5 = count($SseListZ5) === 0
               ? static function () use (&$SseListZ5): void {
                  if (isSet($SseListZ5[1])) {
                     $SseListZ5[1]->close();
                  }
               }
               : null;
            $Res->SSE->open(Close: $CloseZ5);
            $SseListZ5[] = $Res->SSE;

            return $Res;
         };
         fwrite($PeerZ5, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp . $getHttp3);
         $ConnZ5->reading($SockZ5);
         $DecZ5 = $ConnZ5->Decoder;
         $z5SseReentrantIsolated = false;
         if ($DecZ5 instanceof Decoder_HTTP2 && count($SseListZ5) === 2 && isSet($DecZ5->Streams[1])) {
            // Stream 1 drains 13 bytes; Stream 3 drains 0 bytes
            $DecZ5->Streams[1]->backlog = 'data: hello\n\n';
            $Drain->invoke($DecZ5, $DecZ5->Streams[1], 1, 65_536);
            $oldZ5 = time() - 2;
            $StreamAtProp->setValue($DecZ5, $oldZ5);
            fwrite($PeerZ5, $zeroWin);
            $ConnZ5->reading($SockZ5);
            $SseAbort->invoke($SseListZ5[0]);
            $z5SseReentrantIsolated = $StreamAtProp->getValue($DecZ5) === $oldZ5
               && $ReadReclaim($ConnZ5)['reclaimIdle'] === false;
         }
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         // Z6 (R19-M1): completed response draining past connectionIdleTimeout ($parkedResponse===true)
         // + PING does NOT latch guardExpired so multiplexed POST + 4 KiB DATA survives resume()
         [$ConnZ6, $SockZ6, $PeerZ6] = $make();
         fwrite($PeerZ6, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ6->reading($SockZ6);
         while (($dZ6 = @fread($PeerZ6, 65536)) !== false && $dZ6 !== '') {
         }
         $DecZ6 = $ConnZ6->Decoder;
         $z6DrainingPingPostSpared = false;
         if ($DecZ6 instanceof Decoder_HTTP2) {
            $oldZ6 = time() - 10;
            $StreamAtProp->setValue($DecZ6, $oldZ6);
            $fillZ6 = str_repeat('F', 65536);
            for ($k = 0; $k < 64; $k++) {
               $w = @fwrite($SockZ6, $fillZ6);
               if ($w === false || $w === 0) {
                  break;
               }
            }
            $ConnZ6->pendingBuffer = 'draining-bundle';
            $ConnZ6->writeRegistered = true;
            $pingZ6 = Frame::pack(HTTP2::FRAME_PING, 0, 0, '55667788');
            fwrite($PeerZ6, $pingZ6);
            $ConnZ6->reading($SockZ6);
            $notExpiredZ6 = $GuardExpiredProp->getValue($DecZ6) === false;
            fwrite($PeerZ6, $postJ3 . Frame::pack(HTTP2::FRAME_DATA, 0, 3, str_repeat('U', 4096)));
            $ConnZ6->reading($SockZ6);
            while (($dZ6 = @fread($PeerZ6, 65536)) !== false && $dZ6 !== '') {
            }
            $ConnZ6->pendingBuffer = '';
            $ConnZ6->writeRegistered = false;
            $DecZ6->resume();
            $z6DrainingPingPostSpared = $notExpiredZ6
               && $ConnZ6->rejected === false
               && $DecZ6->opened === 1;
         }

         // Z7 (R19-PL1): already Tier 3 idle connection sending SETTINGS(0) demotes to Tier 2(d)
         [$ConnZ7, $SockZ7, $PeerZ7] = $make();
         fwrite($PeerZ7, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $getHttp);
         $ConnZ7->reading($SockZ7);
         while (($dZ7 = @fread($PeerZ7, 65536)) !== false && $dZ7 !== '') {
         }
         $z7IdleSettings0Demotes = $ReadReclaim($ConnZ7)['reclaimIdle'] === true;
         fwrite($PeerZ7, $zeroWin);
         $ConnZ7->reading($SockZ7);
         $z7IdleSettings0Demotes = $z7IdleSettings0Demotes
            && $ConnZ7->rejected === false
            && $ReadReclaim($ConnZ7)['reclaimIdle'] === false;

         TCP_Server_CLI::$connectionIdleTimeout = 15;
         SAPI::$Handler = static fn (Request $R, Response $Res): Response => $Res(body: 'ok');

         yield new Assertion(description: 'Z) Round 18+19 fixes hold: guardExpired split spares backpressured POST/304/draining-PING, 70 KiB tail download + refusal recovers cleanly, expired SETTINGS(0)+GET & incompleteAborts=1 closed on resume, churn/starved/SETTINGS(0) Tier 2(d), re-entrant SSE::abort() streamSent isolation')
            ->expect([
               'z1a_backpressured_upload_spared' => $z1aBackpressuredUploadSpared,
               'z1b_backpressured_304_spared' => $z1bBackpressured304Spared,
               'z2_tail_70k_recovers' => $z2Tail70kRecovers,
               'z3a_expired_settings_get_closed' => $z3aExpiredSettingsGetClosed,
               'z3b_expired_incomplete_closed' => $z3bExpiredIncompleteClosed,
               'z4a_churn_demotes_tier2' => $z4aChurnDemotesTier2,
               'z4b_conn_starved_refusal_tier2' => $z4bConnStarvedRefusalTier2,
               'z5_sse_reentrant_isolated' => $z5SseReentrantIsolated,
               'z6_draining_ping_post_spared' => $z6DrainingPingPostSpared,
               'z7_idle_settings0_demotes' => $z7IdleSettings0Demotes,
            ])
            ->to->be([
               'z1a_backpressured_upload_spared' => true,
               'z1b_backpressured_304_spared' => true,
               'z2_tail_70k_recovers' => true,
               'z3a_expired_settings_get_closed' => true,
               'z3b_expired_incomplete_closed' => true,
               'z4a_churn_demotes_tier2' => true,
               'z4b_conn_starved_refusal_tier2' => true,
               'z5_sse_reentrant_isolated' => true,
               'z6_draining_ping_post_spared' => true,
               'z7_idle_settings0_demotes' => true,
            ])
            ->assert();
      }
      finally {
         foreach ($Conns as $Conn) {
            $Conn->close();
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $Stream) {
               if (is_resource($Stream)) {
                  @fclose($Stream);
               }
            }
         }
         Timer::del();
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConns;
         Connections::$blacklist = $oldBlacklist;
         Connections::$pendingHandshakes = $oldPendingHS;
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
         Logger::$Sinks = $OldSinks;
         Request::$allowedHosts = $oldAllowedHosts;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         HTTP_Server_CLI::$health = $oldHealth;
         HTTP_Server_CLI::$metrics = $oldMetrics;
         HTTP_Server_CLI::$Access = $OldAccess;
         HTTP_Server_CLI::$Census = $OldCensus;
         Catcher::$Environment = $OldCatcher;
         SAPI::$Environment = $OldEnvironment;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         TCP_Server_CLI::$Application = $OldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Protocols = $oldProtocols;
         TCP_Server_CLI::$maxWriteWallTime = $oldWriteWall;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxRequests = $oldMaxReqs;
         TCP_Server_CLI::$jitter = $oldJitter;
         TCP_Server_CLI::$maxMemory = $oldMaxMem;
         TCP_Server_CLI::$collectors = $oldCollectors;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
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
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
      }
   })
);
