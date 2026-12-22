<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use const PHP_INT_MAX;
use const PHP_INT_MIN;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_search;
use function array_splice;
use function assert;
use function class_exists;
use function count;
use function dirname;
use function fclose;
use function fopen;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function is_resource;
use function memory_get_usage;
use function ob_get_clean;
use function ob_start;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function time;
use function var_dump;
use Closure;
use Error;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages\Transfer;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Io\Poll\Context;


/**
 * Phase 2B Lever 1 (1.5.5 — Connection 768 B Zend MM bin & lazy cold Transfer split):
 * - Shrinks `Connection` from 91 backed slots (1,536 B Zend MM bin) to <= 43
 *   unique backed slots (empirical 768 B/obj Zend MM bin, saving 768 B/conn)
 *   via an `@internal final class Transfer` holding the 25 strictly cold
 *   properties (with `Redactable` + `#[Secret(['buffer'])]` on `pendingResponses`),
 *   bitfield compaction (`ServerPackages::$state`, `Packages::$flags`,
 *   `Packages::$readCounts`, `Connection::$closeFlags`, `Connection::$life`,
 *   `Connection::$activity`), and `WeakMap` storage (`$Timers`,
 *   `$HandshakeTimers`, `$Watchers`, `$OffsetDecoders`, `$Peers`,
 *   `$PendingWatch`, `$ActivityOverflow`, `$DueOverflow`).
 * - Proves zero `Transfer` allocation across bare construction, plain I/O,
 *   gathered pipelined writes, default-idle & custom `inspect()`, `reconcile()`,
 *   HTTP/1.1 (`Decoder_`/`Encoder_`), HTTP/2 (`Decoder_HTTP2`/`Encoder_HTTP2`),
 *   WS (`Decoder_Framing`), `Response/Raw`, `HTTP_Server_CLI::shed()`, sibling
 *   connections during/after `Packages::queue()` + `drain()` (auto-resetting
 *   `$hasPendingResponses` and by-ref aliases), TLS timer, default writes, and `close()`.
 * - Proves lazy `Transfer` allocates ONLY on cold paths, preserves `&get`
 *   mutations (including `directUploadHandler` by-ref passability), redacts
 *   `pendingResponses[...]['buffer']` in dumps, and frees by refcount on `close()`
 *   with 0 GC cycles.
 * - Proves bitfield boundary round-trips (`$state`, `$flags`, `$readCounts`
 *   32-bit wrap at `PHP_INT_MAX` with 0 warnings, `$closeFlags` + `$due`
 *   anchored to `$started` with 0 `$DueOverflow` across `Connections::sweep()`,
 *   `$life` + `$started` lossless overflow, `$activity` sibling survival &
 *   overflow cleanup), `$OffsetOwner`/`$OffsetTarget`/`$OffsetDecoders`
 *   `$readingDepth` gating & interleaved promotion, nested re-entrant
 *   `reading()` `$gatheredNS` isolation, `wipe()` hygiene, `close()`/`__destruct()`
 *   WeakMap teardown, and strict SemVer PATCH BC.
 */
return new Test(
   description: 'TCP_Server_CLI: Connection 768 B bin (<= 43 backed slots), lazy cold Transfer split (25 properties), zero-alloc H1/H2/WS/Raw/shed, bitfield & wrap bounds, OffsetDecoder/gatheredNS isolation, redaction, and PATCH BC',
   test: function () {
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldHttpRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldHttpResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldHttpRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldConnections = Connections::$Connections;
      $oldIpConnections = Connections::$ipConnections;
      $gcWasEnabled = gc_enabled();

      $Sockets = [];
      /** @var array<int, Connection> $TrackedConnections */
      $TrackedConnections = [];
      $Loop = null;

      $openPair = static function () use (&$Sockets): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open UNIX socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         return $Pair;
      };

      $TransferProp = new ReflectionProperty(Packages::class, 'Transfer');
      $AccountantProp = new ReflectionProperty(Packages::class, 'Accountant');
      $FlagsProp = new ReflectionProperty(Packages::class, 'flags');
      $ReadCountsProp = new ReflectionProperty(Packages::class, 'readCounts');
      $ReadCountProp = new ReflectionProperty(Packages::class, 'readCount');
      $ExpiredReadsProp = new ReflectionProperty(Packages::class, 'expiredReads');
      $GatheredCountProp = new ReflectionProperty(Packages::class, 'gatheredCount');
      $ActiveEpochProp = new ReflectionProperty(Packages::class, 'activeEpoch');
      $EpochProp = new ReflectionProperty(Packages::class, 'epoch');
      $ReadingDepthProp = new ReflectionProperty(Packages::class, 'readingDepth');
      $OffsetDecoderProp = new ReflectionProperty(Packages::class, 'OffsetDecoder');
      $OffsetOwnerProp = new ReflectionProperty(Packages::class, 'OffsetOwner');
      $OffsetTargetProp = new ReflectionProperty(Packages::class, 'OffsetTarget');
      $OffsetDecodersProp = new ReflectionProperty(Packages::class, 'OffsetDecoders');
      $PeersProp = new ReflectionProperty(Packages::class, 'Peers');
      $GatheredNSProp = new ReflectionProperty(Packages::class, 'gatheredNS');
      $HasPendingRespProp = new ReflectionProperty(Packages::class, 'hasPendingResponses');
      $PendingWatchProp = new ReflectionProperty(Packages::class, 'PendingWatch');
      $CarryStartedProp = new ReflectionProperty(Packages::class, 'carryStarted');
      $CarryDeadlineProp = new ReflectionProperty(Packages::class, 'carryDeadline');
      $PendingSinceProp = new ReflectionProperty(Packages::class, 'pendingSince');
      $WriteDeadlineProp = new ReflectionProperty(Packages::class, 'writeDeadlineNS');
      $LingeringSinceProp = new ReflectionProperty(Packages::class, 'lingeringSinceNS');
      $LingerQueuedProp = new ReflectionProperty(Packages::class, 'lingerQueued');
      $OwedProp = new ReflectionProperty(Packages::class, 'owedResponses');
      $TimersMapProp = new ReflectionProperty(Connection::class, 'Timers');
      $HandshakeMapProp = new ReflectionProperty(Connection::class, 'HandshakeTimers');
      $WatchersMapProp = new ReflectionProperty(Connection::class, 'Watchers');
      $RawSocketsProp = new ReflectionProperty(Connection::class, 'RawSockets');
      $ActivityOverflowProp = new ReflectionProperty(Connection::class, 'ActivityOverflow');
      $DueOverflowProp = new ReflectionProperty(Connection::class, 'DueOverflow');
      $CloseFlagsProp = new ReflectionProperty(Connection::class, 'closeFlags');
      $LifeProp = new ReflectionProperty(Connection::class, 'life');
      $ActivityProp = new ReflectionProperty(Connection::class, 'activity');
      $DueProp = new ReflectionProperty(Connection::class, 'due');
      $BucketProp = new ReflectionProperty(Connection::class, 'bucket');
      $CadenceProp = new ReflectionProperty(Connection::class, 'cadence');
      $WatcherProp = new ReflectionProperty(Connection::class, 'Watcher');
      $ResetOnCloseProp = new ReflectionProperty(Connection::class, 'resetOnClose');
      $GracefulOnCloseProp = new ReflectionProperty(Connection::class, 'gracefulOnClose');
      $DetachedProp = new ReflectionProperty(Connection::class, 'detached');
      $StateProp = new ReflectionProperty(ServerPackages::class, 'state');

      $SweeperProp = new ReflectionProperty(Connections::class, 'Sweeper');
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');
      $SupervisedProp = new ReflectionProperty(Connections::class, 'Supervised');
      $BucketsProp = new ReflectionProperty(Connections::class, 'Buckets');
      $HeapProp = new ReflectionProperty(Connections::class, 'Heap');
      $QueuedProp = new ReflectionProperty(Connections::class, 'queued');
      $MinDueProp = new ReflectionProperty(Connections::class, 'minDue');

      $DecH1HasPendingProp = new ReflectionProperty(Decoder_::class, 'hasPendingResponses');
      $DecH1HasPendingClProp = new ReflectionProperty(Decoder_::class, 'HasPending');
      $DecH1PoolProp = new ReflectionProperty(Decoder_::class, 'Pool');
      $ResPkgProp = new ReflectionProperty(Response::class, 'Package');
      $OwnershipScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $DecH2HasPendingProp = new ReflectionProperty(Decoder_HTTP2::class, 'hasPendingResponses');
      $DecH2HasPendingClProp = new ReflectionProperty(Decoder_HTTP2::class, 'HasPending');
      $EncH2HasPendingProp = new ReflectionProperty(Encoder_HTTP2::class, 'hasPendingResponses');
      $EncH2HasPendingClProp = new ReflectionProperty(Encoder_HTTP2::class, 'HasPending');
      $SseHasPendingProp = new ReflectionProperty(SSE::class, 'hasPendingResponses');
      $SseHasPendingClProp = new ReflectionProperty(SSE::class, 'HasPending');

      // ! TP-8 / TP-R2-3: capture all static state touched during test so finally restores it identically
      $oldDisplaySegments = Display::$segments;
      $oldEpoch = (int) $EpochProp->getValue(null);
      $oldGatheredNS = (int) $GatheredNSProp->getValue(null);
      $oldOffsetOwner = $OffsetOwnerProp->getValue(null);
      $oldOffsetTarget = $OffsetTargetProp->getValue(null);
      $oldOffsetDecoders = $OffsetDecodersProp->getValue(null);
      $oldReadingDepth = (int) $ReadingDepthProp->getValue(null);
      $oldPendingWatch = $PendingWatchProp->getValue(null);
      $oldHasPending = (bool) $HasPendingRespProp->getValue(null);
      $OldDueOverflow = $DueOverflowProp->getValue(null);
      $OldActivityOverflow = $ActivityOverflowProp->getValue(null);
      $OldDecPool = $DecH1PoolProp->getValue(null);
      $OldOwnershipScopes = $OwnershipScopesProp->getValue(null);
      $OldSweeper = $SweeperProp->getValue(null);
      $oldSweep = $SweepProp->getValue(null);
      $oldSupervised = $SupervisedProp->getValue(null);
      $oldBuckets = $BucketsProp->getValue(null);
      $OldHeap = $HeapProp->getValue(null);
      $oldQueued = $QueuedProp->getValue(null);
      $oldMinDue = $MinDueProp->getValue(null);

      try {
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         SAPI::$Handler = static fn (string $in): string => "ok:{$in}";

         // # 1) Connection backed slot count <= 43 AND empirical Zend MM bin === 768 B/obj
         $seen = [];
         $backedCount = 0;
         for ($Class = new ReflectionClass(Connection::class); $Class !== false; $Class = $Class->getParentClass()) {
            foreach ($Class->getProperties() as $Property) {
               if ($Property->getDeclaringClass()->name !== $Class->name || $Property->isStatic()) {
                  continue;
               }
               $key = $Property->isPrivate()
                  ? "{$Class->name}::{$Property->name}"
                  : $Property->name;
               if (isSet($seen[$key])) {
                  continue;
               }
               $seen[$key] = true;
               if ($Property->isVirtual() === false) {
                  $backedCount++;
               }
            }
         }

         $ConnClass = new ReflectionClass(Connection::class);
         // Warm up Zend object handle table before measuring 100 instances
         $Warm = [];
         for ($i = 0; $i < 200; $i++) {
            $Warm[] = $ConnClass->newInstanceWithoutConstructor();
         }
         unset($Warm);
         $Sample = [];
         for ($i = 0; $i < 100; $i++) {
            $Sample[$i] = null;
         }
         $memBefore = memory_get_usage(false);
         for ($i = 0; $i < 100; $i++) {
            $Sample[$i] = $ConnClass->newInstanceWithoutConstructor();
         }
         $memAfter = memory_get_usage(false);
         $realBytesPerObj = ($memAfter - $memBefore) / 100;
         unset($Sample);

         $TransferClass = new ReflectionClass(Transfer::class);
         $transferDoc = (string) $TransferClass->getDocComment();
         $transferMethods = [];
         foreach ($TransferClass->getMethods() as $Method) {
            $transferMethods[] = $Method->name;
         }
         $transferClean = $TransferClass->isFinal()
            && str_contains($transferDoc, '@internal')
            && $TransferClass->getConstructor() === null
            && count($TransferClass->getProperties()) === 25
            && $transferMethods === ['__debugInfo'];

         $hotBackedOk = new ReflectionProperty(ServerPackages::class, 'carried')->isVirtual() === false
            && new ReflectionProperty(Connection::class, 'listener')->isVirtual() === false
            && new ReflectionProperty(Packages::class, 'closeAfterWrite')->isVirtual() === false
            && new ReflectionProperty(Packages::class, 'writeRegistered')->isVirtual() === false;

         yield assert(
            assertion: $backedCount <= 43 && $realBytesPerObj === 768 && $transferClean && $hotBackedOk,
            description: "Connection has {$backedCount} backed slots (<= 43), empirical Zend MM allocation === {$realBytesPerObj} B/obj (768 B bin), 4 hot properties stay backed, and Transfer is @internal final with 25 properties + Redactable::__debugInfo"
         );

         // # 2) Zero Transfer allocation across hot paths (bare, plain IO, gather, default-idle + WS inspect, reconcile, H1, H2, WS, Raw, shed, sibling during/after queue+drain+wipe, close)
         $PendingWatchProp->setValue(null, null);
         $HasPendingRespProp->setValue(null, false);
         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         $Loop = class_exists(Context::class) ? new Poll($Collection) : new Select($Collection);
         TCP_Server_CLI::$Event = $Loop;
         TCP_Server_CLI::$connectionIdleTimeout = 60;

         [$S1, $C1] = $openPair();
         $HotConn = new Connection($S1, '127.0.0.1', 51721, 0, false);
         $TrackedConnections[] = $HotConn;
         $nullOnBare = $TransferProp->getValue($HotConn) === null
            && $AccountantProp->getValue($HotConn) === null;

         // Plain read + write
         fwrite($C1, 'ping');
         $HotConn->reading($S1);
         $plainEcho = (string) @fread($C1, 1024);
         $nullAfterPlainIO = $TransferProp->getValue($HotConn) === null && $plainEcho === 'ok:ping';

         // Gathered pipelined write (2 frames in one read)
         TCP_Server_CLI::$Decoder = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               if ($size < 2) {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               $Package->consumed = 2;

               return States::Complete;
            }
         };
         TCP_Server_CLI::$Encoder = new class implements Encoder {
            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               $wire = 'R!';
               $length = 2;

               return $wire;
            }
         };
         fwrite($C1, 'AABB');
         $HotConn->reading($S1);
         $gatherOut = (string) @fread($C1, 1024);
         $nullAfterGather = $TransferProp->getValue($HotConn) === null && $gatherOut === 'R!R!';
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;

         // Default-idle inspect() ($Watcher === null -> scan() + expire()) AND reconcile() keep Transfer === null
         $now = time();
         $HotConn->watch(30);
         $HotConn->inspect($now + 1);
         $HotConn->writes++;
         $HotConn->inspect($now + 120);
         $Reconcile = Closure::bind(
            static function (Packages $P): void {
               $P->reconcile();
            },
            null,
            Packages::class
         );
         $Reconcile($HotConn);
         $nullAfterDefaultIdle = $TransferProp->getValue($HotConn) === null
            && $HotConn->status === Connections::STATUS_ESTABLISHED;

         // Custom WS watcher inspect() at t=1s and t=120s
         $watchedTicks = 0;
         $HotConn->watch(30, static function () use (&$watchedTicks): void {
            $watchedTicks++;
         });
         $HotConn->inspect($now + 1);
         $nullAfterInspect1 = $TransferProp->getValue($HotConn) === null && $watchedTicks === 0;
         $HotConn->inspect($now + 120);
         $nullAfterInspect120 = $TransferProp->getValue($HotConn) === null && $watchedTicks === 1;

         // TLS handshake timer via WeakMap + default-value writes keep Transfer === null
         $HotConn->handshakeTimer = 9001;
         $tlsTimerOk = $HotConn->handshakeTimer === 9001 && $TransferProp->getValue($HotConn) === null;
         $HotConn->handshakeTimer = 0;
         $HotConn->pendingOffset = 0;
         $HotConn->pendingDeadline = 0.0;
         $HotConn->uploading = [];
         $HotConn->downloading = [];
         $HotConn->stagedUploading = [];
         $HotConn->pendingResponses = [];
         $HotConn->timers = [];
         $nullAfterDefaultWrites = $TransferProp->getValue($HotConn) === null
            && $HotConn->handshakeTimer === 0
            && $HasPendingRespProp->getValue(null) === false;

         // Probe & stall & classify closures keep Transfer === null
         $Probe = (Closure::bind(static fn (): Closure => Connection::probe(), null, Connection::class))();
         $Stall = (Closure::bind(static fn (): Closure => Connection::stall(), null, Connection::class))();
         $Classify = (Closure::bind(static fn (): Closure => Connection::classify(), null, Connection::class))();
         $Probe($HotConn, $now + 10, 0, 2);
         $Stall($HotConn, $now + 10, 0, 2);
         $Classify($HotConn, 0, 1);
         $nullAfterProbes = $TransferProp->getValue($HotConn) === null;

         // close() keeps Transfer === null, cleans WeakMaps, and leaves $hasPendingResponses === false
         $HotConn->close();
         $nullAfterClose = $TransferProp->getValue($HotConn) === null
            && $WatcherProp->getValue($HotConn) === null
            && $HotConn->handshakeTimer === 0
            && $HasPendingRespProp->getValue(null) === false;

         // TP-2: Real HTTP/1.1 (Decoder_/Encoder_), HTTP/2 (Decoder_HTTP2/Encoder_HTTP2), WS (Decoder_Framing), Response/Raw, HTTP_Server_CLI::shed()
         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(body: 'ok-proto');
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_;

         [$Sh1, $Ch1] = $openPair();
         $H1Conn = new Connection($Sh1, '127.0.0.1', 51731, 0, false);
         $TrackedConnections[] = $H1Conn;
         fwrite($Ch1, "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $H1Conn->reading($Sh1);
         $h1Wire = (string) @fread($Ch1, 4096);
         $h1ZeroTransferOk = str_contains($h1Wire, 'ok-proto')
            && $TransferProp->getValue($H1Conn) === null
            && $HasPendingRespProp->getValue(null) === false;

         [$Sh2, $Ch2] = $openPair();
         $H2Conn = new Connection($Sh2, '127.0.0.1', 51732, 0, false);
         $TrackedConnections[] = $H2Conn;
         $H2ProtoDec = new Decoder_HTTP2;
         $H2Conn->Decoder = $H2ProtoDec;
         $H2Conn->decoded = $H2ProtoDec;
         $h2Input = HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
            . Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_STREAM | HTTP2::FLAG_END_HEADERS,
               1,
               "\x82\x84\x86\x01\x09localhost"
            );
         fwrite($Ch2, $h2Input);
         $H2Conn->reading($Sh2);
         $h2Wire = (string) @fread($Ch2, 8192);
         $h2ZeroTransferOk = str_contains($h2Wire, 'ok-proto')
            && $TransferProp->getValue($H2Conn) === null
            && $HasPendingRespProp->getValue(null) === false;

         [$Sws, $Cws] = $openPair();
         $WsConn = new Connection($Sws, '127.0.0.1', 51733, 0, false);
         $TrackedConnections[] = $WsConn;
         $WsConn->decoded = new Session($WsConn);
         $WsConn->Decoder = new Decoder_Framing;
         TCP_Server_CLI::$Encoder = null;
         SAPI::$Handler = static fn (): string => '';
         fwrite($Cws, "\x81\x82\x00\x00\x00\x00hi");
         $WsConn->reading($Sws);
         $wsZeroTransferOk = $TransferProp->getValue($WsConn) === null
            && $HasPendingRespProp->getValue(null) === false;

         // Response/Raw HEAD + GET file upload check: HEAD keeps Transfer === null, GET never flips $hasPendingResponses
         [$Sraw, ] = $openPair();
         $RawConn = new Connection($Sraw, '127.0.0.1', 51734, 0, false);
         $TrackedConnections[] = $RawConn;
         $RawReq = new Request;
         $RawReq->method = 'HEAD';
         HTTP_Server_CLI::$Request = $RawReq;
         $RawRes = new Response;
         $ResFilesProp = new ReflectionProperty(Response::class, 'files');
         $ResStreamProp = new ReflectionProperty(Response::class, 'stream');
         $fileRec = [['file' => __FILE__, 'parts' => [['offset' => 0, 'length' => 16]], 'pads' => [], 'close' => false]];
         $ResFilesProp->setValue($RawRes, $fileRec);
         $ResStreamProp->setValue($RawRes, true);
         $rawLen = null;
         $RawRes->encode($RawConn, $rawLen);
         $rawHeadZeroTransfer = $TransferProp->getValue($RawConn) === null
            && $HasPendingRespProp->getValue(null) === false;
         $RawReq->method = 'GET';
         $ResFilesProp->setValue($RawRes, $fileRec);
         $ResStreamProp->setValue($RawRes, true);
         $RawRes->encode($RawConn, $rawLen);
         $rawGetNoLatch = $HasPendingRespProp->getValue(null) === false;
         $RawConn->close();

         // TP-R2-2: HTTP_Server_CLI::shed() inspects answered clean connection (kept ESTABLISHED via unread peer byte)
         // without closing it, allocating Transfer, or flipping $hasPendingResponses
         [$Sshed, $Cshed] = $openPair();
         $ShedConn = new Connection($Sshed, '127.0.0.1', 51735, 0, false);
         $TrackedConnections[] = $ShedConn;
         $ShedConn->writes = 1;
         fwrite($Cshed, 'G');
         Connections::$Connections = [$ShedConn->id => $ShedConn];
         $HttpStub = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
         $Shed = Closure::bind(
            static function (HTTP_Server_CLI $Srv): void {
               $Srv->shed();
            },
            null,
            HTTP_Server_CLI::class
         );
         $Shed($HttpStub);
         $shedZeroTransfer = $ShedConn->status === Connections::STATUS_ESTABLISHED
            && $TransferProp->getValue($ShedConn) === null
            && $HasPendingRespProp->getValue(null) === false;
         Connections::$Connections = [];
         $ShedConn->close();

         // TP-R2-4: TCP_Server_CLI/commands/connections.php diagnostic inspects clean connection without allocating Transfer
         [$Scmd, ] = $openPair();
         $CmdConn = new Connection($Scmd, '127.0.0.1', 51751, 0, false);
         $TrackedConnections[] = $CmdConn;
         Connections::$Connections = [$CmdConn->id => $CmdConn];
         $Cmd = require dirname(__DIR__) . '/commands/connections.php';
         $CmdServer = clone $Server;
         $CmdServer->Logger = new Logger(channel: 'test-cmd', global: false);
         $CmdServer->Logger->Handlers = new Handlers;
         $Cmd->context = static function (Closure $Callback) use ($CmdServer): void {
            $Callback->call($CmdServer);
         };
         $cmdRan = $Cmd->run();
         $cmdZeroTransfer = $cmdRan === true
            && $TransferProp->getValue($CmdConn) === null
            && $HasPendingRespProp->getValue(null) === false;
         Connections::$Connections = [];
         $CmdConn->close();

         // TP-R2-4: Response/Resources/SSE::write() on HTTP/2 stream keeps Transfer === null and tracks $hasPendingResponses
         [$Ssse, $Csse] = $openPair();
         $SseConn = new Connection($Ssse, '127.0.0.1', 51752, 0, false);
         $TrackedConnections[] = $SseConn;
         $SseH2 = new Decoder_HTTP2;
         $SseStream = new Stream(1, 65_535, 65_535, new Bodies(65_535, 65_535));
         $SseH2->Streams[1] = $SseStream;
         $SSE = (new ReflectionClass(SSE::class))->newInstanceWithoutConstructor();
         $SseWrite = Closure::bind(
            static function (SSE $Target, string $payload): bool {
               return $Target->write($payload);
            },
            null,
            SSE::class
         );
         (Closure::bind(
            static function (SSE $Target, Connection $Conn, Decoder_HTTP2 $H2, Stream $Stream): void {
               $Target->Connection = $Conn;
               $Target->H2 = $H2;
               $Target->Stream = $Stream;
               $Target->stream = 1;
            },
            null,
            SSE::class
         ))($SSE, $SseConn, $SseH2, $SseStream);
         $sseWroteClean = $SseWrite($SSE, "data: hi\n\n");
         $sseWire1 = (string) @fread($Csse, 4096);
         $sseZeroClean = $sseWroteClean === true
            && str_contains($sseWire1, "data: hi\n\n")
            && $TransferProp->getValue($SseConn) === null
            && $SseHasPendingProp->getValue(null) === false;

         // Sibling connection during AND after another connection queues & drains pendingResponses + wipe() preserving active latch
         [$Sq, $Cq] = $openPair();
         $QueueConn = new Connection($Sq, '127.0.0.1', 51736, 0, false);
         $TrackedConnections[] = $QueueConn;
         $Queue = Closure::bind(
            static function (Packages $P, mixed &$Sock, string $buf, array $uploads): bool {
               return $P->queue($Sock, $buf, $uploads);
            },
            null,
            Packages::class
         );
         $Wipe = Closure::bind(
            static function (): void {
               Connection::wipe();
            },
            null,
            Connection::class
         );
         $queuedOk = $Queue($QueueConn, $Sq, 'queued-sibling-body', []);
         $aliasesTrueDuringQueue = $queuedOk
            && $HasPendingRespProp->getValue(null) === true
            && $DecH1HasPendingProp->getValue(null) === true
            && $DecH2HasPendingProp->getValue(null) === true
            && $EncH2HasPendingProp->getValue(null) === true
            && $SseHasPendingProp->getValue(null) === true;

         // Clean sibling H1 + H2 + SSE requests while $hasPendingResponses === true MUST keep Transfer === null
         SAPI::$Handler = static fn (Request $Req, Response $Res): Response => $Res(body: 'sib-ok');
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_;
         fwrite($Ch1, "GET /sib HTTP/1.1\r\nHost: localhost\r\n\r\n");
         $H1Conn->reading($Sh1);
         $sibH1Wire = (string) @fread($Ch1, 4096);
         fwrite(
            $Ch2,
            Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_STREAM | HTTP2::FLAG_END_HEADERS,
               3,
               "\x82\x84\x86\x01\x09localhost"
            )
         );
         $H2Conn->reading($Sh2);
         $sibH2Wire = (string) @fread($Ch2, 8192);
         $sseWroteSib = $SseWrite($SSE, "data: sib\n\n");
         $sseWire2 = (string) @fread($Csse, 4096);
         $siblingZeroDuringQueue = str_contains($sibH1Wire, 'sib-ok')
            && str_contains($sibH2Wire, 'sib-ok')
            && $sseWroteSib === true
            && str_contains($sseWire2, "data: sib\n\n")
            && $TransferProp->getValue($H1Conn) === null
            && $TransferProp->getValue($H2Conn) === null
            && $TransferProp->getValue($SseConn) === null;

         // SEC-5: Connection::wipe() MUST preserve $hasPendingResponses === true while live $QueueConn still holds queued responses
         $Wipe();
         $wipePreservedLatch = $HasPendingRespProp->getValue(null) === true
            && $DecH1HasPendingProp->getValue(null) === true
            && $DecH2HasPendingProp->getValue(null) === true
            && $EncH2HasPendingProp->getValue(null) === true
            && $SseHasPendingProp->getValue(null) === true;

         // Drain $QueueConn -> $hasPendingResponses and all by-ref aliases auto-reset back to false
         $QueueConn->writing($Sq, 0, '');
         $drainedWire = (string) @fread($Cq, 4096);
         $aliasesResetAfterDrain = $drainedWire === 'queued-sibling-body'
            && $HasPendingRespProp->getValue(null) === false
            && $PendingWatchProp->getValue(null) === null
            && $DecH1HasPendingProp->getValue(null) === false
            && $DecH2HasPendingProp->getValue(null) === false
            && $EncH2HasPendingProp->getValue(null) === false
            && $SseHasPendingProp->getValue(null) === false
            && $TransferProp->getValue($H1Conn) === null
            && $TransferProp->getValue($H2Conn) === null
            && $TransferProp->getValue($SseConn) === null;

         // CORR-R2-2 / TP-R3-3: retained &get reference on $pendingResponses stays sticky (mode 2)
         // across non-empty set, queue(), drain(), reset(), and empty set until release()
         [$Sref, $Cref] = $openPair();
         $RefConn = new Connection($Sref, '127.0.0.1', 51753, 0, false);
         $TrackedConnections[] = $RefConn;
         $WaitH2 = Closure::bind(
            static function (Packages $P): bool {
               return Decoder_HTTP2::wait($P);
            },
            null,
            Decoder_HTTP2::class
         );
         $ResetRef = Closure::bind(
            static function (Packages $P, mixed &$Sock): void {
               $P->reset($Sock);
            },
            null,
            Packages::class
         );
         $pendingRef = &$RefConn->pendingResponses;
         $stickyRefOk = ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // Non-empty set MUST NOT downgrade sticky mode 2 -> 1
         $RefConn->pendingResponses = [['buffer' => "HTTP/1.1 200 OK\r\n\r\n", 'uploads' => []]];
         $stickyRefOk = $stickyRefOk
            && ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // queue() MUST NOT downgrade sticky mode 2 -> 1
         $Queue($RefConn, $Sref, 'q', []);
         $stickyRefOk = $stickyRefOk
            && ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // Drain via writing() MUST preserve sticky mode 2
         $RefConn->writing($Sref, 0, '');
         @fread($Cref, 4096);
         $stickyRefOk = $stickyRefOk
            && ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // reset() MUST preserve sticky mode 2
         $ResetRef($RefConn, $Sref);
         $stickyRefOk = $stickyRefOk
            && ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // TP-R4-INFO-1: uploading() with close=true MUST preserve sticky mode 2
         $RefConn->uploading = [[
            'file' => __FILE__,
            'identity' => ['device' => 1, 'inode' => 1, 'mode' => 0100644, 'size' => 0, 'modified' => 1, 'changed' => 1],
            'parts' => [],
            'pads' => [],
            'close' => true,
         ]];
         $RefConn->uploading($Sref);
         $stickyRefOk = $stickyRefOk
            && $RefConn->status === Connections::STATUS_ESTABLISHED
            && ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // Empty set MUST preserve sticky mode 2
         $RefConn->pendingResponses = [];
         $stickyRefOk = $stickyRefOk
            && ($PendingWatchProp->getValue(null)[$RefConn] ?? 0) === 2
            && $HasPendingRespProp->getValue(null) === true;
         // Subsequent push through retained reference is observed by WaitH2
         $pendingRef[] = ['buffer' => "HTTP/1.1 200 OK\r\n\r\n", 'uploads' => []];
         $stickyRefOk = $stickyRefOk
            && $HasPendingRespProp->getValue(null) === true
            && $WaitH2($RefConn) === true;
         $Release = Closure::bind(
            static function (Packages $P): void {
               $P->release();
            },
            null,
            Packages::class
         );
         $Release($RefConn);
         $stickyRefClearedOk = $PendingWatchProp->getValue(null) === null
            && $HasPendingRespProp->getValue(null) === false;
         unset($pendingRef);
         $RefConn->close();

         // PERF-R2-2 / TP-R3-4: GC of standalone Packages that touched $pendingResponses self-heals
         // across ALL FOUR $HasPending closures (Decoder_HTTP2, Decoder_, Encoder_HTTP2, SSE)
         $gcHealedOk = true;
         foreach (
            [$DecH2HasPendingClProp, $DecH1HasPendingClProp, $EncH2HasPendingClProp, $SseHasPendingClProp] as $ClProp
         ) {
            $GcPkg = new class ($H1Conn) extends Packages {};
            $GcPkg->pendingResponses = [['buffer' => 'gc-only', 'uploads' => []]];
            $before = $HasPendingRespProp->getValue(null) === true;
            unset($GcPkg);
            $Closure = $ClProp->getValue(null);
            $result = $Closure instanceof Closure ? $Closure($H1Conn) : true;
            if (
               $before === false
               || $result !== false
               || $PendingWatchProp->getValue(null) !== null
               || $HasPendingRespProp->getValue(null) !== false
            ) {
               $gcHealedOk = false;
            }
         }

         // CORR-R4-3: Decoder_HTTP2::dispatch() lazily calls self::bind() even before decode()/resolve()
         $DecH2BoundProp = new ReflectionProperty(Decoder_HTTP2::class, 'bound');
         $savedH2Bound = (bool) $DecH2BoundProp->getValue(null);
         $SavedH2HasPendingCl = $DecH2HasPendingClProp->getValue(null);
         $dispatchUnboundOk = false;
         try {
            $DecH2BoundProp->setValue(null, false);
            $DecH2HasPendingClProp->setValue(null, null);
            $DispDec = new Decoder_HTTP2;
            $DispStream = new Stream(1, 65_535, 65_535, new Bodies(65_535, 65_535));
            $DispStream->method = 'GET';
            $DispStream->target = '/dispatch-unbound';
            $DispStream->fields = ['host' => 'localhost'];
            $DispatchH2 = Closure::bind(
               static function (Decoder_HTTP2 $Dec, Packages $P, Stream $S): bool {
                  return $Dec->dispatch($P, $S);
               },
               null,
               Decoder_HTTP2::class
            );
            $dispatchUnboundOk = $DispatchH2($DispDec, $H1Conn, $DispStream) === true
               && $DecH2BoundProp->getValue(null) === true
               && $DecH2HasPendingClProp->getValue(null) instanceof Closure
               && HTTP_Server_CLI::$Request->URI === '/dispatch-unbound';
         }
         finally {
            if ($DecH2BoundProp->getValue(null) === false && $savedH2Bound) {
               $DecH2BoundProp->setValue(null, $savedH2Bound);
               $DecH2HasPendingClProp->setValue(null, $SavedH2HasPendingCl);
            }
         }

         $SseConn->close();
         $QueueConn->close();
         $H1Conn->close();
         $H2Conn->close();
         $WsConn->close();
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;
         SAPI::$Handler = static fn (string $in): string => "ok:{$in}";

         yield assert(
            assertion: $nullOnBare
               && $nullAfterPlainIO
               && $nullAfterGather
               && $nullAfterDefaultIdle
               && $nullAfterInspect1
               && $nullAfterInspect120
               && $tlsTimerOk
               && $nullAfterDefaultWrites
               && $nullAfterProbes
               && $nullAfterClose
               && $h1ZeroTransferOk
               && $h2ZeroTransferOk
               && $wsZeroTransferOk
               && $rawHeadZeroTransfer
               && $rawGetNoLatch
               && $shedZeroTransfer
               && $cmdZeroTransfer
               && $sseZeroClean
               && $aliasesTrueDuringQueue
               && $siblingZeroDuringQueue
               && $wipePreservedLatch
               && $aliasesResetAfterDrain
               && $stickyRefOk
               && $stickyRefClearedOk
               && $gcHealedOk
               && $dispatchUnboundOk,
            description: 'Zero Transfer allocation across bare, plain IO, gather, default-idle & WS inspect, reconcile, H1/H2/WS/Raw/shed/connections-cmd/SSE, sibling during/after queue+drain (with auto-resetting aliases, sticky &get ref, GC self-heal, & wipe() latch), and close()'
         );

         // # 3) Lazy Transfer allocates ONLY on cold paths, preserves &get mutations & redaction, and frees by refcount on close() with 0 GC cycles
         gc_collect_cycles();
         gc_disable();

         // (a) Backpressure defer() -> Transfer allocated, freed immediately on close()
         [$Sd, ] = $openPair();
         $DeferConn = new Connection($Sd, '127.0.0.1', 51722, 0, false);
         $TrackedConnections[] = $DeferConn;
         $Defer = Closure::bind(
            static function (Packages $P, mixed &$Sock, string $buf): bool {
               return $P->defer($Sock, $buf);
            },
            null,
            Packages::class
         );
         $deferredOk = $Defer($DeferConn, $Sd, str_repeat('D', 128));
         $DeferTransfer = $TransferProp->getValue($DeferConn);
         $deferAllocOk = $deferredOk
            && $DeferTransfer instanceof Transfer
            && $PendingSinceProp->getValue($DeferConn) > 0
            && $WriteDeadlineProp->getValue($DeferConn) > 0
            && $AccountantProp->getValue($DeferConn) instanceof Buffers;
         $WeakDeferTransfer = $DeferTransfer instanceof Transfer ? WeakReference::create($DeferTransfer) : null;
         unset($DeferTransfer);
         $DeferConn->close();
         $deferFreedOnClose = $TransferProp->getValue($DeferConn) === null
            && $WeakDeferTransfer !== null
            && $WeakDeferTransfer->get() === null;

         // (b) File uploading / downloading / stagedUploading / pendingResponses &get reference mutation, #[Secret(['buffer'])] redaction, + close() refcount release
         [$Su, ] = $openPair();
         $UploadConn = new Connection($Su, '127.0.0.1', 51723, 0, false);
         $TrackedConnections[] = $UploadConn;
         $UploadConn->uploading[] = ['file' => '/tmp/a', 'parts' => [], 'pads' => [], 'close' => false];
         $UploadConn->downloading[] = ['file' => '/tmp/b', 'length' => 10];
         $UploadConn->stagedUploading[] = ['file' => '/tmp/c', 'parts' => []];
         $pendingBeforeTouch = $HasPendingRespProp->getValue(null) === false;
         $secretToken = 'Set-Cookie: session=SUPER_SECRET_TOKEN_72';
         $UploadConn->pendingResponses[] = ['buffer' => $secretToken, 'uploads' => []];
         $pendingFlipped = $HasPendingRespProp->getValue(null) === true;
         $UploadTransfer = $TransferProp->getValue($UploadConn);
         // R1-LOW-5 / TP-11: var_dump($Transfer) MUST redact pendingResponses[...]['buffer']
         ob_start();
         var_dump($UploadTransfer);
         $transferDump = (string) ob_get_clean();
         $transferRedactedOk = $UploadTransfer instanceof Transfer
            && str_contains($transferDump, $secretToken) === false
            && str_contains($transferDump, '[redacted]');
         $WeakUploadTransfer = $UploadTransfer instanceof Transfer ? WeakReference::create($UploadTransfer) : null;
         unset($UploadTransfer);
         $refMutationsOk = $pendingBeforeTouch
            && $pendingFlipped
            && $transferRedactedOk
            && $UploadConn->uploading[0]['file'] === '/tmp/a'
            && $UploadConn->downloading[0]['file'] === '/tmp/b'
            && $UploadConn->stagedUploading[0]['file'] === '/tmp/c'
            && $UploadConn->pendingResponses[0]['buffer'] === $secretToken;
         $UploadConn->close();
         $uploadFreedOnClose = $TransferProp->getValue($UploadConn) === null
            && $WeakUploadTransfer !== null
            && $WeakUploadTransfer->get() === null
            && $HasPendingRespProp->getValue(null) === false
            && $PendingWatchProp->getValue(null) === null;

         // (b2) TP-11: Packages::$directUploadHandler by-reference passability in a subclass
         [$Sdh, ] = $openPair();
         $SubConn = new class ($Sdh, '127.0.0.1', 51737, 0, false) extends Connection {
            /** @param resource $Handle */
            public function attach ($Handle): bool
            {
               $assign = static function (mixed &$target, mixed $value): void {
                  $target = $value;
               };
               $assign($this->directUploadHandler, $Handle);

               return $this->directUploadHandler === $Handle;
            }
         };
         $TrackedConnections[] = $SubConn;
         $MemStream = fopen('php://memory', 'r+');
         $directUploadRefOk = is_resource($MemStream) && $SubConn->attach($MemStream);
         $SubConn->close();
         if (is_resource($MemStream)) {
            @fclose($MemStream);
         }

         // (c) Connection::$timers &get reference mutation + array_splice + close() & __destruct() teardown with non-empty WeakMaps
         [$St, ] = $openPair();
         $TimerConn = new Connection($St, '127.0.0.1', 51724, 0, false);
         $TrackedConnections[] = $TimerConn;
         $TimerConn->timers[] = 101;
         $TimerConn->timers[] = 202;
         $TimerConn->timers[] = 303;
         $idx = array_search(202, $TimerConn->timers, true);
         if ($idx !== false) {
            array_splice($TimerConn->timers, (int) $idx, 1);
         }
         $timersMutatedOk = $TimerConn->timers === [101, 303]
            && $TransferProp->getValue($TimerConn) === null;
         // TP-11: close() with non-empty $Timers, $HandshakeTimers, and $Watchers clears all three WeakMaps
         $TimerConn->handshakeTimer = 9002;
         $WatcherProp->setValue($TimerConn, static function (): void {});
         $TimerConn->close();
         $TimersMap = $TimersMapProp->getValue(null);
         $HandshakeMap = $HandshakeMapProp->getValue(null);
         $WatchersMap = $WatchersMapProp->getValue(null);
         $timersClearedOk = ($TimersMap === null || isSet($TimersMap[$TimerConn]) === false)
            && ($HandshakeMap === null || isSet($HandshakeMap[$TimerConn]) === false)
            && ($WatchersMap === null || isSet($WatchersMap[$TimerConn]) === false);

         // TP-11: __destruct() without prior close() cleans non-empty $Timers, $HandshakeTimers, and $Watchers
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         [$Sdest, ] = $openPair();
         $DestructConn = new Connection($Sdest, '127.0.0.1', 51738, 0, false);
         TCP_Server_CLI::$connectionIdleTimeout = 60;
         $DestructConn->timers[] = 404;
         $DestructConn->handshakeTimer = 9003;
         $WatcherProp->setValue($DestructConn, static function (): void {});
         $timersBeforeDestruct = $TimersMapProp->getValue(null) !== null ? count($TimersMapProp->getValue(null)) : 0;
         $handshakeBeforeDestruct = $HandshakeMapProp->getValue(null) !== null ? count($HandshakeMapProp->getValue(null)) : 0;
         $watchersBeforeDestruct = $WatchersMapProp->getValue(null) !== null ? count($WatchersMapProp->getValue(null)) : 0;
         $WeakDestruct = WeakReference::create($DestructConn);
         unset($DestructConn);
         $timersAfterDestruct = $TimersMapProp->getValue(null) !== null ? count($TimersMapProp->getValue(null)) : 0;
         $handshakeAfterDestruct = $HandshakeMapProp->getValue(null) !== null ? count($HandshakeMapProp->getValue(null)) : 0;
         $watchersAfterDestruct = $WatchersMapProp->getValue(null) !== null ? count($WatchersMapProp->getValue(null)) : 0;
         $destructClearedOk = $WeakDestruct->get() === null
            && $timersAfterDestruct === $timersBeforeDestruct - 1
            && $handshakeAfterDestruct === $handshakeBeforeDestruct - 1
            && $watchersAfterDestruct === $watchersBeforeDestruct - 1;

         // (d) linger(), carryDeadline, Logger, Buffers each lazily allocate Transfer and release on close()
         [$Sl, ] = $openPair();
         $LingerConn = new Connection($Sl, '127.0.0.1', 51725, 0, false);
         $TrackedConnections[] = $LingerConn;
         $LingerConn->finish();
         $LingerTransfer = $TransferProp->getValue($LingerConn);
         $lingerOk = $LingerConn->lingering > 0
            && $LingerTransfer instanceof Transfer
            && $LingeringSinceProp->getValue($LingerConn) > 0
            && $LingerQueuedProp->getValue($LingerConn) === -1;
         $WeakLingerTransfer = $LingerTransfer instanceof Transfer ? WeakReference::create($LingerTransfer) : null;
         unset($LingerTransfer);
         $LingerConn->close();
         $lingerFreed = $TransferProp->getValue($LingerConn) === null
            && $WeakLingerTransfer !== null
            && $WeakLingerTransfer->get() === null;

         [$Sc, ] = $openPair();
         $ColdConn = new Connection($Sc, '127.0.0.1', 51726, 0, false);
         $TrackedConnections[] = $ColdConn;
         $CarryStartedProp->setValue($ColdConn, $now - 5);
         $CarryDeadlineProp->setValue($ColdConn, $now + 5);
         $OwedProp->setValue($ColdConn, 7);
         $Logger = $ColdConn->Logger;
         $Buffers = $ColdConn->Buffers;
         $ColdTransfer = $TransferProp->getValue($ColdConn);
         $WeakColdTransfer = $ColdTransfer instanceof Transfer ? WeakReference::create($ColdTransfer) : null;
         unset($ColdTransfer);
         $coldCompanionsOk = $Logger instanceof Logger
            && $Buffers instanceof Buffers
            && $CarryStartedProp->getValue($ColdConn) === $now - 5
            && $CarryDeadlineProp->getValue($ColdConn) === $now + 5
            && $OwedProp->getValue($ColdConn) === 7;
         unset($Logger, $Buffers);
         $ColdConn->close();
         $coldFreed = $TransferProp->getValue($ColdConn) === null
            && $WeakColdTransfer !== null
            && $WeakColdTransfer->get() === null;

         $cycles = gc_collect_cycles();
         gc_enable();

         yield assert(
            assertion: $deferAllocOk
               && $deferFreedOnClose
               && $refMutationsOk
               && $uploadFreedOnClose
               && $directUploadRefOk
               && $timersMutatedOk
               && $timersClearedOk
               && $destructClearedOk
               && $lingerOk
               && $lingerFreed
               && $coldCompanionsOk
               && $coldFreed
               && $cycles === 0,
            description: "Lazy Transfer allocates on cold paths (defer, uploads, linger, carryDeadline, Logger, Buffers), redacts pendingResponses buffers, preserves &get mutations (including directUploadHandler), cleans WeakMaps on close()/__destruct(), and frees by refcount with {$cycles} GC cycles"
         );

         // # 4) Bitfield boundaries, wrap safety, sweep zero-DueOverflow, OffsetDecoder gating/interleaving, nested gatheredNS, and wipe()
         // (a) Endpoints\Servers\Packages::$state (cache, changed, expired) + backed $carried on constructor-bypassed double
         $Bypass = $ConnClass->newInstanceWithoutConstructor();
         $stateDefaultsOk = $StateProp->getValue($Bypass) === 3
            && $Bypass->cache === true
            && $Bypass->changed === true
            && $Bypass->expired === false
            && $Bypass->carried === false;
         $Bypass->cache = false;
         $Bypass->expired = true;
         $CarriedProp = new ReflectionProperty(ServerPackages::class, 'carried');
         $CarriedProp->setValue($Bypass, true);
         $stateToggleOk = $Bypass->cache === false
            && $Bypass->changed === true
            && $Bypass->expired === true
            && $Bypass->carried === true
            && $StateProp->getValue($Bypass) === 6;
         $Bypass->changed = false;
         $stateToggleOk = $stateToggleOk
            && $Bypass->changed === false
            && $StateProp->getValue($Bypass) === 4;
         $carriedPublicThrew = false;
         try {
            /** @phpstan-ignore property.protectedSet */
            $Bypass->carried = false;
         }
         catch (Error) {
            $carriedPublicThrew = true;
         }

         // (b) Packages::$flags all 11 packed booleans + gatheredCount (17-bit) + activeEpoch (35-bit)
         $FlagsProp->setValue($Bypass, 0);
         $flagNames = [
            'reclaimIdle', 'peerClosed', 'largeWrite', 'uploadAwaiting',
            'outputFailed', 'uploadClosing', 'uploadCloseRequested',
            'truncated', 'unbuffered', 'closeAfterDrain', 'gathering',
         ];
         $flagsIsolationOk = true;
         foreach ($flagNames as $name) {
            $Prop = new ReflectionProperty(Packages::class, $name);
            $Prop->setValue($Bypass, true);
         }
         $GatheredCountProp->setValue($Bypass, 0x1FFFF);
         $ActiveEpochProp->setValue($Bypass, 0x7FFFFFFFF);
         if ($FlagsProp->getValue($Bypass) !== PHP_INT_MAX) {
            $flagsIsolationOk = false;
         }
         $GatheredCountProp->setValue($Bypass, 42);
         $ActiveEpochProp->setValue($Bypass, 123_456_789);
         if (
            $GatheredCountProp->getValue($Bypass) !== 42
            || $ActiveEpochProp->getValue($Bypass) !== 123_456_789
         ) {
            $flagsIsolationOk = false;
         }
         foreach ($flagNames as $name) {
            $Prop = new ReflectionProperty(Packages::class, $name);
            if ($Prop->getValue($Bypass) !== true) {
               $flagsIsolationOk = false;
            }
            $Prop->setValue($Bypass, false);
         }
         if (
            $GatheredCountProp->getValue($Bypass) !== 42
            || $ActiveEpochProp->getValue($Bypass) !== 123_456_789
         ) {
            $flagsIsolationOk = false;
         }

         // private(set) enforcement on virtual $truncated and $gathering
         $privSetThrew = 0;
         foreach (['truncated', 'gathering'] as $privName) {
            try {
               $Bypass->{$privName} = true;
            }
            catch (Error) {
               $privSetThrew++;
            }
         }

         // Wrap-safe harvest() rollover at 35-bit boundary (0x7FFFFFFFF -> 1)
         $Harvest = (Closure::bind(static fn (): Closure => Connection::harvest(), null, Connection::class))();
         $EpochProp->setValue(null, 0x7FFFFFFFF);
         $Harvest();
         $epochWrappedOk = $EpochProp->getValue(null) === 1;
         $EpochProp->setValue(null, $oldEpoch);

         // (c) TP-10: Packages::$readCounts 2×32-bit unsigned + live reading() wrap at PHP_INT_MAX (0 warnings) + scan() bit 31 sync
         $ReadCountProp->setValue($Bypass, 0xFFFFFFFF);
         $ExpiredReadsProp->setValue($Bypass, 0x80000001);
         $readCountsOk = $ReadCountProp->getValue($Bypass) === 0xFFFFFFFF
            && $ExpiredReadsProp->getValue($Bypass) === 0x80000001;
         $ReadCountProp->setValue($Bypass, 0);
         $readCountsOk = $readCountsOk
            && $ReadCountProp->getValue($Bypass) === 0
            && $ExpiredReadsProp->getValue($Bypass) === 0x80000001
            && $ReadCountsProp->getValue($Bypass) !== 0;

         [$Swrap, $Cwrap] = $openPair();
         $WrapConn = new Connection($Swrap, '127.0.0.1', 51739, 0, false);
         $TrackedConnections[] = $WrapConn;
         $ExpiredReadsProp->setValue($WrapConn, 0x7FFFFFFF);
         $ReadCountProp->setValue($WrapConn, 0xFFFFFFFF);
         $seededMaxInt = $ReadCountsProp->getValue($WrapConn) === PHP_INT_MAX;
         $wrapWarnings = 0;
         set_error_handler(static function () use (&$wrapWarnings): bool {
            $wrapWarnings++;

            return true;
         });
         try {
            fwrite($Cwrap, 'x');
            $WrapConn->reading($Swrap);
            @fread($Cwrap, 64);
         }
         finally {
            restore_error_handler();
         }
         // TP-R2-6: assert exact wrapped readCount === 0 & expiredReads === 0x7FFFFFFF BEFORE overwriting for scan()
         $wrappedValuesOk = $ReadCountProp->getValue($WrapConn) === 0
            && $ExpiredReadsProp->getValue($WrapConn) === 0x7FFFFFFF;
         $Scan = (Closure::bind(static fn (): Closure => Connection::scan(), null, Connection::class))();
         $ReadCountProp->setValue($WrapConn, 0x80000001);
         $ExpiredReadsProp->setValue($WrapConn, 0);
         $Scan($WrapConn, $now, true);
         $readCountsOk = $readCountsOk
            && $seededMaxInt
            && $wrapWarnings === 0
            && $wrappedValuesOk
            && $ReadCountProp->getValue($WrapConn) === 0x80000001
            && $ExpiredReadsProp->getValue($WrapConn) === 0x80000001;
         $WrapConn->close();

         // (d) TP-4 / TP-R2-6: Connection::$closeFlags ($due anchored to $started, zero DueOverflow across Connections::sweep()), $life (+ lossless $started), $activity (+ sibling survival & cleanup)
         $DueOverflowProp->setValue(null, null);
         $ActivityOverflowProp->setValue(null, null);

         // Real supervised Connection through Connections::sweep() bucket pop -> DueOverflow stays null even during bucket=0 window
         [$Ssweep, ] = $openPair();
         $SweepConn = new Connection($Ssweep, '127.0.0.1', 51740, 0, false);
         $TrackedConnections[] = $SweepConn;
         $sweepTicks = 0;
         $dueOverflowNullDuringSweep = false;
         $SweepConn->watch(1, static function () use (&$sweepTicks, &$dueOverflowNullDuringSweep, $DueOverflowProp, $BucketProp, $SweepConn): void {
            $sweepTicks++;
            $dueOverflowNullDuringSweep = ($DueOverflowProp->getValue(null) === null && $BucketProp->getValue($SweepConn) === 0);
         });
         $dueOverflowNullAfterWatch = $DueOverflowProp->getValue(null) === null;
         // Force bucket to $now - 1 so Connections::sweep() pops and inspects it
         $origBucket = $BucketProp->getValue($SweepConn);
         $SweepFn = Closure::bind(
            static function () use ($SweepConn, $origBucket, $now): void {
               $id = spl_object_id($SweepConn);
               if (isSet(Connections::$Buckets[$origBucket][$id])) {
                  unset(Connections::$Buckets[$origBucket][$id]);
                  if (Connections::$Buckets[$origBucket] === []) {
                     unset(Connections::$Buckets[$origBucket]);
                  }
               }
               $past = $now - 1;
               Connections::$Buckets[$past][$id] = $SweepConn;
               Connections::$Heap = null;
               Connections::$queued = [];
               Connections::$minDue = PHP_INT_MAX;
               $Enqueue = static function (int $sec): void {
                  Connections::enqueue($sec);
               };
               $Enqueue($past);
            },
            null,
            Connections::class
         );
         $SweepFn();
         $BucketProp->setValue($SweepConn, $now - 1);
         $DueProp->setValue($SweepConn, $now - 1);
         $RunSweep = Closure::bind(
            static function (): void {
               Connections::sweep();
            },
            null,
            Connections::class
         );
         $RunSweep();
         $dueOverflowNullAfterSweep = $DueOverflowProp->getValue(null) === null && $sweepTicks === 1;
         $SweepConn->close();
         $dueOverflowNullAfterClose = $DueOverflowProp->getValue(null) === null;

         // Exact +33_554_431 / -33_554_432 inline bounds, +33_554_432 / -33_554_433 overflow bounds, and overflow -> inline cleanup
         $CloseFlagsProp->setValue($Bypass, 0);
         $LifeProp->setValue($Bypass, 0);
         $Bypass->started = $now;
         $ResetOnCloseProp->setValue($Bypass, true);
         $GracefulOnCloseProp->setValue($Bypass, true);
         $DetachedProp->setValue($Bypass, true);
         $BucketProp->setValue($Bypass, $now);
         $DueProp->setValue($Bypass, $now + 33_554_431);
         $closeFlagsOk = $dueOverflowNullAfterWatch
            && $dueOverflowNullDuringSweep
            && $dueOverflowNullAfterSweep
            && $dueOverflowNullAfterClose
            && $ResetOnCloseProp->getValue($Bypass) === true
            && $GracefulOnCloseProp->getValue($Bypass) === true
            && $DetachedProp->getValue($Bypass) === true
            && $Bypass->due === $now + 33_554_431
            && $DueOverflowProp->getValue(null) === null;
         // Min negative 26-bit signed delta (-33_554_432) stays inline without DueOverflow
         $DueProp->setValue($Bypass, $now - 33_554_432);
         $closeFlagsOk = $closeFlagsOk
            && $Bypass->due === $now - 33_554_432
            && $DueOverflowProp->getValue(null) === null;
         // Exact +33_554_432 and -33_554_433 spill to DueOverflow, and returning inline nulls DueOverflow
         $DueProp->setValue($Bypass, $now + 33_554_432);
         $closeFlagsOk = $closeFlagsOk
            && $Bypass->due === $now + 33_554_432
            && $DueOverflowProp->getValue(null) !== null;
         $DueProp->setValue($Bypass, $now - 33_554_433);
         $closeFlagsOk = $closeFlagsOk
            && $Bypass->due === $now - 33_554_433
            && $DueOverflowProp->getValue(null) !== null;
         $DueProp->setValue($Bypass, $now + 10);
         $closeFlagsOk = $closeFlagsOk
            && $Bypass->due === $now + 10
            && $DueOverflowProp->getValue(null) === null;
         // Zeroing bucket + due leaves exact bits 0..2 === 7 and DueOverflow === null
         $BucketProp->setValue($Bypass, 0);
         $DueProp->setValue($Bypass, 0);
         $closeFlagsOk = $closeFlagsOk
            && $Bypass->due === 0
            && $DueOverflowProp->getValue(null) === null
            && $CloseFlagsProp->getValue($Bypass) === 7;
         $duePrivThrew = false;
         try {
            /** @phpstan-ignore property.privateSet */
            $Bypass->due = 123;
         }
         catch (Error) {
            $duePrivThrew = true;
         }

         // $life: all-ones -> lowered values checking sibling survival + lossless $started overflow + $started mutation preserving active $due
         $LifeProp->setValue($Bypass, 0);
         $CadenceProp->setValue($Bypass, 0x3FFFFFFF);
         $Bypass->started = 0x1FFFFFFFF;
         $lifeOk = $LifeProp->getValue($Bypass) === PHP_INT_MAX;
         $CadenceProp->setValue($Bypass, 15);
         $lifeOk = $lifeOk && $CadenceProp->getValue($Bypass) === 15 && $Bypass->started === 0x1FFFFFFFF;
         $Bypass->started = 0;
         $lifeOk = $lifeOk && $CadenceProp->getValue($Bypass) === 15 && $Bypass->started === 0;
         // $started mutation preserves $due across inline -> overflow -> inline
         $Bypass->started = $now;
         $DueProp->setValue($Bypass, $now + 60);
         $Bypass->started = -1;
         $lifeOk = $lifeOk && $Bypass->started === -1 && $Bypass->due === $now + 60;
         $Bypass->started = (1 << 33) + 42;
         $lifeOk = $lifeOk && $Bypass->started === (1 << 33) + 42 && $Bypass->due === $now + 60;
         $Bypass->started = $now + 20;
         $lifeOk = $lifeOk
            && $Bypass->started === $now + 20
            && $Bypass->due === $now + 60
            && $DueOverflowProp->getValue(null) === null
            && $ActivityOverflowProp->getValue(null) === null;
         $DueProp->setValue($Bypass, 0);

         // $activity: inline sibling survival, exact overflow bounds (0x80000000 / 0x100000000), and cleanup to null
         $ActivityProp->setValue($Bypass, 0);
         $Bypass->used = $now;
         $Bypass->expiration = 60;
         $activityOk = $Bypass->used === $now && $Bypass->expiration === 60 && $ActivityOverflowProp->getValue(null) === null;
         $Bypass->expiration = 0x80000000;
         $activityOk = $activityOk && $Bypass->expiration === 0x80000000 && $Bypass->used === $now && $ActivityOverflowProp->getValue(null) !== null;
         $Bypass->used = 0x100000000;
         $activityOk = $activityOk && $Bypass->used === 0x100000000 && $Bypass->expiration === 0x80000000;
         $Bypass->expiration = PHP_INT_MIN;
         $Bypass->used = PHP_INT_MAX;
         $activityOk = $activityOk && $Bypass->expiration === PHP_INT_MIN && $Bypass->used === PHP_INT_MAX;
         // Clearing expiration back in-range MUST NOT disturb overflowed $used === PHP_INT_MAX
         $Bypass->expiration = 60;
         $activityOk = $activityOk && $Bypass->expiration === 60 && $Bypass->used === PHP_INT_MAX;
         // Clearing used back in-range empties and nulls $ActivityOverflow
         $Bypass->used = $now;
         $activityOk = $activityOk
            && $Bypass->expiration === 60
            && $Bypass->used === $now
            && $ActivityOverflowProp->getValue(null) === null;

         // (e) TP-3: OffsetDecoder $readingDepth gating, interleaved H2/WS transitions, throw cleanup, and WeakReference freeing
         $Bypass2 = $ConnClass->newInstanceWithoutConstructor();
         $DecA = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               return States::Incomplete;
            }
         };
         $DecB = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               return States::Incomplete;
            }
         };
         $OffsetOwnerProp->setValue(null, null);
         $OffsetTargetProp->setValue(null, null);
         $OffsetDecodersProp->setValue(null, null);

         // Direct decode outside reading() ($readingDepth === 0) MUST NOT pin strong $OffsetOwner (frees by refcount)
         $ReadingDepthProp->setValue(null, 0);
         $DirectConn = $ConnClass->newInstanceWithoutConstructor();
         $WeakDirect = WeakReference::create($DirectConn);
         $MarkWS = Closure::bind(
            static function (Packages $P, Decoder $D): void {
               Decoder_Framing::mark($P, $D);
            },
            null,
            Decoder_Framing::class
         );
         $MarkWS($DirectConn, $DecA);
         $directNoStrongPin = $OffsetOwnerProp->getValue(null) === null
            && $OffsetDecoderProp->getValue($DirectConn) === $DecA;
         unset($DirectConn);
         $directFreedOk = $WeakDirect->get() === null;

         // Inside reading() ($readingDepth > 0): fast slot + overflow + nulling both + interleaved promotion through H2 $UseOffset & WS $MarkOffset
         $ReadingDepthProp->setValue(null, 1);
         $OffsetDecoderProp->setValue($Bypass, $DecA);
         $offsetFastOk = $OffsetOwnerProp->getValue(null) === $Bypass
            && $OffsetTargetProp->getValue(null) === $DecA
            && $OffsetDecoderProp->getValue($Bypass) === $DecA;
         $OffsetDecoderProp->setValue($Bypass2, $DecB);
         $offsetIsoOk = $offsetFastOk
            && $OffsetDecoderProp->getValue($Bypass) === $DecA
            && $OffsetDecoderProp->getValue($Bypass2) === $DecB
            && $OffsetDecodersProp->getValue(null) !== null;
         // Setting $OffsetDecoder = null clears BOTH $OffsetOwner and $OffsetDecoders (and nulls map when empty)
         $OffsetDecoderProp->setValue($Bypass, null);
         $OffsetDecoderProp->setValue($Bypass2, null);
         $offsetClearBothOk = $OffsetOwnerProp->getValue(null) === null
            && $OffsetTargetProp->getValue(null) === null
            && $OffsetDecodersProp->getValue(null) === null;

         // Interleaved 2-connection spill -> release $P1 -> promote $P2 via Decoder_HTTP2::$UseOffset & Decoder_Framing::$MarkOffset -> zero stale WeakMap entry
         $H2Dec = new Decoder_HTTP2;
         $OptH2 = Closure::bind(
            static function (Packages $P, Decoder_HTTP2 $D): void {
               Decoder_HTTP2::opt($P, $D);
            },
            null,
            Decoder_HTTP2::class
         );
         [$Sp1, ] = $openPair();
         [$Sp2, ] = $openPair();
         $P1 = new Connection($Sp1, '127.0.0.1', 51741, 0, false);
         $P2 = new Connection($Sp2, '127.0.0.1', 51742, 0, false);
         $TrackedConnections[] = $P2;
         $WeakP1 = WeakReference::create($P1);
         $OptH2($P1, $H2Dec);
         $OptH2($P2, $H2Dec);
         $P1->close();
         unset($P1);
         $p1FreedAfterClose = $WeakP1->get() === null && $OffsetOwnerProp->getValue(null) === null;
         // Promote $P2 into $OffsetOwner -> must evict its prior $OffsetDecoders entry so release()/relay() leaves zero resurrection
         $OptH2($P2, $H2Dec);
         $h2PromotedClean = $OffsetOwnerProp->getValue(null) === $P2
            && $OffsetDecodersProp->getValue(null) === null;
         $P2->close();
         $h2ReleasedClean = $OffsetOwnerProp->getValue(null) === null
            && $OffsetDecoderProp->getValue($P2) === null;

         // Same spill -> promote -> release via Decoder_Framing::mark()
         [$Sp3, ] = $openPair();
         [$Sp4, ] = $openPair();
         $P3 = new Connection($Sp3, '127.0.0.1', 51743, 0, false);
         $P4 = new Connection($Sp4, '127.0.0.1', 51744, 0, false);
         $TrackedConnections[] = $P3;
         $TrackedConnections[] = $P4;
         $MarkWS($P3, $DecA);
         $MarkWS($P4, $DecB);
         $P3->close();
         $MarkWS($P4, $DecB);
         $wsPromotedClean = $OffsetOwnerProp->getValue(null) === $P4
            && $OffsetDecodersProp->getValue(null) === null;
         $P4->close();
         $wsReleasedClean = $OffsetOwnerProp->getValue(null) === null
            && $OffsetDecoderProp->getValue($P4) === null;
         $ReadingDepthProp->setValue(null, 0);

         // Throwing decode() inside reading() MUST restore $readingDepth === 0 and clear $OffsetOwner
         [$Sthrow, $Cthrow] = $openPair();
         $ThrowConn = new Connection($Sthrow, '127.0.0.1', 51745, 0, false);
         $TrackedConnections[] = $ThrowConn;
         TCP_Server_CLI::$Decoder = new class ($MarkWS) implements Decoder {
            private Closure $Mark;

            public function __construct (Closure $Mark)
            {
               $this->Mark = $Mark;
            }

            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               ($this->Mark)($Package, $this);
               throw new RuntimeException('decode-boom');
            }
         };
         fwrite($Cthrow, 'boom');
         $decodeThrew = false;
         try {
            $ThrowConn->reading($Sthrow);
         }
         catch (RuntimeException) {
            $decodeThrew = true;
         }
         $throwCleanedOk = $decodeThrew
            && $ReadingDepthProp->getValue(null) === 0
            && $OffsetOwnerProp->getValue(null) === null
            && $OffsetDecodersProp->getValue(null) === null;
         TCP_Server_CLI::$Decoder = null;
         $ThrowConn->close();

         // (f) TP-5: Nested re-entrant reading() isolates and restores outer $gatheredNS on both normal return and inner exception
         [$Sout, $Cout] = $openPair();
         [$Sin, $Cin] = $openPair();
         $OuterConn = new Connection($Sout, '127.0.0.1', 51746, 0, false);
         $InnerConn = new Connection($Sin, '127.0.0.1', 51747, 0, false);
         $TrackedConnections[] = $OuterConn;
         $TrackedConnections[] = $InnerConn;

         TCP_Server_CLI::$Decoder = new class ($GatheredNSProp, $InnerConn, $Sin, $Cin) implements Decoder {
            private ReflectionProperty $GatheredNSProp;
            private Connection $InnerConn;
            /** @var resource */
            private $Sin;
            /** @var resource */
            private $Cin;
            private int $step = 0;
            public bool $sawZeroNormal = false;
            public bool $restoredNormal = false;
            public bool $sawZeroThrow = false;
            public bool $restoredThrow = false;
            public int $throwMode = 0;

            /**
             * @param resource $Sin
             * @param resource $Cin
             */
            public function __construct (
               ReflectionProperty $GatheredNSProp,
               Connection $InnerConn,
               $Sin,
               $Cin
            )
            {
               $this->GatheredNSProp = $GatheredNSProp;
               $this->InnerConn = $InnerConn;
               $this->Sin = $Sin;
               $this->Cin = $Cin;
            }

            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               if ($Package === $this->InnerConn) {
                  $seen = (int) $this->GatheredNSProp->getValue(null);
                  $this->GatheredNSProp->setValue(null, 999_999);
                  if ($this->throwMode === 1) {
                     $this->sawZeroNormal = ($seen === 0);
                     $Package->consumed = $size;

                     return States::Complete;
                  }
                  $this->sawZeroThrow = ($seen === 0);
                  throw new RuntimeException('inner-reading-boom');
               }
               $this->step++;
               $Package->consumed = 2;
               if ($this->step === 2) {
                  $this->GatheredNSProp->setValue(null, 777_777);
                  $this->throwMode = 1;
                  fwrite($this->Cin, 'in');
                  $this->InnerConn->reading($this->Sin);
                  $this->restoredNormal = ((int) $this->GatheredNSProp->getValue(null) === 777_777);

                  $this->throwMode = 2;
                  fwrite($this->Cin, 'er');
                  try {
                     $this->InnerConn->reading($this->Sin);
                  }
                  catch (RuntimeException) {}
                  $this->restoredThrow = ((int) $this->GatheredNSProp->getValue(null) === 777_777);
               }

               return States::Complete;
            }
         };
         $NestedDec = TCP_Server_CLI::$Decoder;
         TCP_Server_CLI::$Encoder = new class implements Encoder {
            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               $length = 2;

               return 'OK';
            }
         };
         fwrite($Cout, 'AABB');
         $OuterConn->reading($Sout);
         @fread($Cout, 256);
         @fread($Cin, 256);
         $nestedGatheredNSOk = $NestedDec->sawZeroNormal
            && $NestedDec->restoredNormal
            && $NestedDec->sawZeroThrow
            && $NestedDec->restoredThrow;
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;
         $OuterConn->close();
         $InnerConn->close();

         // Fix 1 regression guard: wipe() MUST NOT clear live WeakMap bindings ($Peers, $Timers, $HandshakeTimers, $Watchers)
         [$Sw, ] = $openPair();
         $LiveConn = new Connection($Sw, '127.0.0.1', 51729, 0, false);
         $TrackedConnections[] = $LiveConn;
         $StandalonePeer = new class ($LiveConn) extends Packages {};
         $LiveConn->timers = [777];
         $LiveConn->handshakeTimer = 888;
         $LiveWatcher = static function (): void {};
         $WatcherProp->setValue($LiveConn, $LiveWatcher);
         $PendingWatchProp->setValue(null, null);
         $HasPendingRespProp->setValue(null, true);

         $Wipe();
         $wipeOk = $RawSocketsProp->getValue(null) === null
            && $GatheredNSProp->getValue(null) === 0
            && $OffsetOwnerProp->getValue(null) === null
            && $OffsetTargetProp->getValue(null) === null
            && $HasPendingRespProp->getValue(null) === false
            && $StandalonePeer->Connection === $LiveConn
            && $LiveConn->timers === [777]
            && $LiveConn->handshakeTimer === 888
            && $WatcherProp->getValue($LiveConn) === $LiveWatcher;
         $LiveConn->timers = [];
         $LiveConn->handshakeTimer = 0;
         $LiveConn->close();

         yield assert(
            assertion: $stateDefaultsOk
               && $stateToggleOk
               && $carriedPublicThrew
               && $flagsIsolationOk
               && $privSetThrew === 2
               && $epochWrappedOk
               && $readCountsOk
               && $closeFlagsOk
               && $duePrivThrew
               && $lifeOk
               && $activityOk
               && $directNoStrongPin
               && $directFreedOk
               && $offsetIsoOk
               && $offsetClearBothOk
               && $p1FreedAfterClose
               && $h2PromotedClean
               && $h2ReleasedClean
               && $wsPromotedClean
               && $wsReleasedClean
               && $throwCleanedOk
               && $nestedGatheredNSOk
               && $wipeOk,
            description: 'All packed bitfields ($state, $flags, $readCounts wrap + scan, $closeFlags+$due sweep zero-overflow, $life+$started lossless, $activity), OffsetDecoder $readingDepth gating + H2/WS promotion + throw cleanup, nested $gatheredNS isolation, and wipe() preserving WeakMaps hold'
         );

         // # 5) Strict SemVer PATCH BC: zero new public/protected properties or methods on ServerPackages, Packages, or Connection
         $collectNonPrivate = static function (string $className): array {
            $Class = new ReflectionClass($className);
            $props = [];
            foreach ($Class->getProperties() as $Prop) {
               if ($Prop->getDeclaringClass()->name === $className && $Prop->isPrivate() === false) {
                  $props[] = $Prop->name;
               }
            }
            sort($props);

            $methods = [];
            foreach ($Class->getMethods() as $Method) {
               if ($Method->getDeclaringClass()->name === $className && $Method->isPrivate() === false) {
                  $methods[] = $Method->name;
               }
            }
            sort($methods);

            return [$props, $methods];
         };

         [$spProps, $spMethods] = $collectNonPrivate(ServerPackages::class);
         [$pkgProps, $pkgMethods] = $collectNonPrivate(Packages::class);
         [$connProps, $connMethods] = $collectNonPrivate(Connection::class);

         $expectedSpProps = [
            'Decoder', 'Encoder', 'Template', 'cache', 'callbacks', 'carried',
            'changed', 'consumed', 'decoded', 'expired', 'input', 'known',
            'output', 'rejected',
         ];
         $expectedPkgProps = [
            'Buffers', 'Connection', 'Decoder', 'Logger', 'carry',
            'closeAfterDrain', 'closeAfterWrite', 'directUploadHandler',
            'directUploadRate', 'directUploadRemaining', 'downloading',
            'drained', 'gathering', 'lingering', 'outputFailed',
            'pendingBuffer', 'pendingDeadline', 'pendingOffset',
            'pendingResponses', 'stagedUploading', 'truncated', 'unbuffered',
            'uploadAwaiting', 'uploadCloseRequested', 'uploadClosing',
            'uploading', 'writeRegistered',
         ];
         $expectedConnProps = [
            'Socket', 'due', 'encrypted', 'expiration', 'expiredWrites',
            'handshakeTimer', 'handshaking', 'id', 'ip', 'listener', 'port',
            'started', 'status', 'timers', 'used', 'writes',
         ];

         $expectedSpMethods = ['__construct', '__debugInfo'];
         $expectedPkgMethods = [
            '__construct', 'abort', 'account', 'defer', 'disarm', 'diverge',
            'download', 'downloading', 'fail', 'finish', 'identify', 'measure',
            'pump', 'queue', 'read', 'reading', 'reject', 'release', 'reserve',
            'reset', 'retain', 'transmit', 'upload', 'uploading', 'weigh',
            'write', 'writing',
         ];
         $expectedConnMethods = [
            '__construct', '__destruct', 'check', 'close', 'expire',
            'handshake', 'inspect', 'limit', 'watch',
         ];

         $newPrivatesOk = $TransferProp->isPrivate()
            && $ReadCountsProp->isPrivate()
            && $ReadingDepthProp->isPrivate()
            && $OffsetOwnerProp->isPrivate()
            && $OffsetTargetProp->isPrivate()
            && $OffsetDecodersProp->isPrivate()
            && $PeersProp->isPrivate()
            && $HasPendingRespProp->isPrivate()
            && $PendingWatchProp->isPrivate()
            && $StateProp->isPrivate()
            && $LifeProp->isPrivate()
            && $ActivityProp->isPrivate()
            && $ActivityOverflowProp->isPrivate()
            && $DueOverflowProp->isPrivate()
            && $TimersMapProp->isPrivate()
            && $HandshakeMapProp->isPrivate()
            && $WatchersMapProp->isPrivate()
            && $DecH1HasPendingClProp->isPrivate()
            && $DecH2HasPendingProp->isPrivate()
            && $DecH2HasPendingClProp->isPrivate()
            && $EncH2HasPendingProp->isPrivate()
            && $EncH2HasPendingClProp->isPrivate()
            && $SseHasPendingProp->isPrivate()
            && $SseHasPendingClProp->isPrivate()
            && (new ReflectionMethod(Connection::class, 'mark'))->isPrivate()
            && (new ReflectionProperty(Connection::class, 'MarkUnbuffered'))->isPrivate()
            && (new ReflectionProperty(HTTP_Server_CLI::class, 'HasTransfer'))->isPrivate()
            && (new ReflectionProperty(Response::class, 'QueueVacant'))->isPrivate();

         yield assert(
            assertion: $spProps === $expectedSpProps
               && $spMethods === $expectedSpMethods
               && $pkgProps === $expectedPkgProps
               && $pkgMethods === $expectedPkgMethods
               && $connProps === $expectedConnProps
               && $connMethods === $expectedConnMethods
               && $newPrivatesOk,
            description: 'Strict SemVer PATCH BC: exact public/protected property and method surfaces preserved across ServerPackages, Packages, and Connection; all new backing slots, WeakMaps, and H2 pending aliases are private'
         );
      }
      finally {
         if ($gcWasEnabled) {
            gc_enable();
         }
         else {
            gc_disable();
         }
         foreach ($TrackedConnections as $Tracked) {
            try {
               $Tracked->close();
            }
            catch (Throwable) {}
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }
         if ($Loop !== null) {
            try {
               $Loop->destroy();
            }
            catch (Throwable) {}
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $OldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldHttpRequest !== null) {
            HTTP_Server_CLI::$Request = $OldHttpRequest;
         }
         if ($OldHttpResponse !== null) {
            HTTP_Server_CLI::$Response = $OldHttpResponse;
         }
         else if (isSet(HTTP_Server_CLI::$Response)) {
            $ResPkgProp->setValue(HTTP_Server_CLI::$Response, null);
         }
         if ($OldHttpRouter !== null) {
            HTTP_Server_CLI::$Router = $OldHttpRouter;
         }
         Display::$segments = $oldDisplaySegments;
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         $SweeperProp->setValue(null, $OldSweeper);
         $SweepProp->setValue(null, $oldSweep);
         $SupervisedProp->setValue(null, $oldSupervised);
         $BucketsProp->setValue(null, $oldBuckets);
         $HeapProp->setValue(null, $OldHeap);
         $QueuedProp->setValue(null, $oldQueued);
         $MinDueProp->setValue(null, $oldMinDue);
         $EpochProp->setValue(null, $oldEpoch);
         $GatheredNSProp->setValue(null, $oldGatheredNS);
         $OffsetOwnerProp->setValue(null, $oldOffsetOwner);
         $OffsetTargetProp->setValue(null, $oldOffsetTarget);
         $OffsetDecodersProp->setValue(null, $oldOffsetDecoders);
         $ReadingDepthProp->setValue(null, $oldReadingDepth);
         $PendingWatchProp->setValue(null, $oldPendingWatch);
         $HasPendingRespProp->setValue(null, $oldHasPending);
         $DueOverflowProp->setValue(null, $OldDueOverflow);
         $ActivityOverflowProp->setValue(null, $OldActivityOverflow);
         $DecH1PoolProp->setValue(null, $OldDecPool);
         $OwnershipScopesProp->setValue(
            null,
            ($OldOwnershipScopes === null || count($OldOwnershipScopes) === 0) ? null : $OldOwnershipScopes
         );
      }
   }
);
