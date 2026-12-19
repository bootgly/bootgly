<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function assert;
use function count;
use function fclose;
use function is_resource;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use Error;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame as ClientFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;


/**
 * Phase 2A Lever 3b (`CC-4` + `CC-7` + `TP-5`) — `WS_Server_CLI\Session::$Buffers`
 * is a backed `public private(set)` property with a lazy `get` hook:
 * - Fresh sessions, single-frame TEXT/BINARY messages (fast path), 0-byte
 *   messages (slow path), PING/PONG control frames, `FIN=0` 0-byte opening
 *   fragments, `evict()` scans over idle sessions, `hold(0, 0)`, `release()`,
 *   and `disconnect()` keep `$buffered === false` / `$Buffers` uninitialized
 *   (0 `Buffers` objects allocated).
 * - Partial carries and non-empty fragmented messages (`FIN=0`) lazily allocate
 *   `Buffers(Shares::Inbound)`, charge the worker ledger accurately, and
 *   release cleanly on completion or `disconnect()`.
 * - Manual `$Session->Buffers->reserve(1024)` with `deadline === 0` and
 *   `carryBefore === 0` is still released on the next single-frame completion
 *   (`CC-7` parity via `$anyBuffered`).
 * - Reflection preserves `isPrivateSet() === true`, `isVirtual() === false`,
 *   `(array)` non-allocation, `<= 34` backed slots (`640 B` Zend MM bin), and
 *   strict SemVer PATCH BC.
 */
return new Test(
   description: 'WS_Server_CLI: Session::$Buffers backed lazy private(set) hook, 0-byte FIN=0 fragment, manual-reserve parity, 640 B bin, and PATCH BC',
   test: function () {
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldCap = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldConnections = Connections::$Connections;
      $base = TCP_Server_CLI::$pendingBytes;

      $BufferedProp = new ReflectionProperty(Session::class, 'buffered');
      $InternalProp = new ReflectionProperty(Session::class, 'internal');
      $AnyBufferedProp = new ReflectionProperty(Session::class, 'anyBuffered');
      $BuffersProp = new ReflectionProperty(Session::class, 'Buffers');
      $FramingAnyProp = new ReflectionProperty(Decoder_Framing::class, 'anyBuffered');
      $FramingRetainedProp = new ReflectionProperty(Decoder_Framing::class, 'Retained');
      $oldInternal = $InternalProp->getValue(null);
      $oldAnyBuffered = $AnyBufferedProp->getValue(null);

      $Sockets = [];
      /** @var array<int, Connection> $TrackedConnections */
      $TrackedConnections = [];
      /** @var array<int, Session> $Sessions */
      $Sessions = [];

      try {
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $InternalProp->setValue(null, false);
         $AnyBufferedProp->setValue(null, false);
         $Decoder = new Decoder_Framing;

         $open = static function () use (&$Sockets, &$TrackedConnections, &$Sessions): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open UNIX socket pair.');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Sockets[] = $Pair[0];
            $Sockets[] = $Pair[1];

            $Conn = new Connection($Pair[0], '127.0.0.1', 52570 + count($Sessions), 0, false);
            $Session = new Session($Conn);
            $Conn->decoded = $Session;
            Connections::$Connections[$Conn->id] = $Conn;
            $TrackedConnections[] = $Conn;
            $Sessions[] = $Session;

            return [$Conn, $Session];
         };

         // # 1) Idle construct + single-frame TEXT/BINARY + 0-byte TEXT + PING + PONG -> 0 Buffers
         [$ConnIdle, $Idle] = $open();
         $uninitOnConstruct = $BufferedProp->getValue($Idle) === false
            && $BuffersProp->isInitialized($Idle) === false;

         $text = ClientFrame::encode(WS::OPCODE_TEXT, 'hello-ws-2a');
         $stateText = $Decoder->decode($ConnIdle, $text, strlen($text));
         $binary = ClientFrame::encode(WS::OPCODE_BINARY, "\x01\x02\x03\x04");
         $stateBin = $Decoder->decode($ConnIdle, $binary, strlen($binary));
         $empty = ClientFrame::encode(WS::OPCODE_TEXT, '');
         $stateEmpty = $Decoder->decode($ConnIdle, $empty, strlen($empty));
         $ping = ClientFrame::encode(WS::OPCODE_PING, 'p');
         $statePing = $Decoder->decode($ConnIdle, $ping, strlen($ping));
         $Idle->awaitingPong = true;
         $pong = ClientFrame::encode(WS::OPCODE_PONG, 'p');
         $statePong = $Decoder->decode($ConnIdle, $pong, strlen($pong));
         $Idle->hold(0, 0);

         $uninitAfterPlainFrames = $BufferedProp->getValue($Idle) === false
            && $BuffersProp->isInitialized($Idle) === false
            && $stateText === States::Complete
            && $stateBin === States::Complete
            && $stateEmpty === States::Complete
            && $statePing === States::Complete
            && $statePong === States::Complete;

         yield assert(
            assertion: $uninitOnConstruct && $uninitAfterPlainFrames,
            description: 'WS Session keeps $Buffers uninitialized across construct, single-frame TEXT/BINARY, empty frame, PING/PONG, and hold(0, 0)'
         );

         // # 2) Partial carry + 0-byte FIN=0 opening fragment (TP-5/TP-R2-5) + PERF-R2-1 ($anyBuffered stays false across internal hold/evict/release)
         [$ConnFrag, $Frag] = $open();
         $full = ClientFrame::encode(WS::OPCODE_BINARY, str_repeat('F', 4096));
         $part1 = substr($full, 0, 100);
         $part2 = substr($full, 100);

         $statePart1 = $Decoder->decode($ConnFrag, $part1, strlen($part1));
         $FragRaw = $BuffersProp->getRawValue($Frag);
         $allocatedOnCarry = $statePart1 === States::Incomplete
            && $BufferedProp->getValue($Frag) === true
            && $BuffersProp->isInitialized($Frag) === true
            && $FragRaw instanceof Buffers
            && $FragRaw->Share === Shares::Inbound
            && $FragRaw->retained === Buffers::weigh(100)
            && $Frag->deadline !== 0
            && $AnyBufferedProp->getValue(null) === false
            && $InternalProp->getValue(null) === false;

         $statePart2 = $Decoder->decode($ConnFrag, $part2, strlen($part2));
         $releasedOnComplete = $statePart2 === States::Complete
            && $FragRaw instanceof Buffers
            && $FragRaw->retained === 0
            && $Frag->deadline === 0
            && (TCP_Server_CLI::$pendingBytes - $base) === 0
            && $AnyBufferedProp->getValue(null) === false
            && $InternalProp->getValue(null) === false;

         // TP-5: real FIN=0 0-byte opening fragment arms deadline WITHOUT allocating Buffers,
         // then a non-empty FIN=0 continuation allocates & charges, and FIN=1 releases to 0 — all keeping $anyBuffered === false.
         [$ConnZeroFrag, $ZeroFrag] = $open();
         $openZero = ClientFrame::encode(WS::OPCODE_TEXT, '', fin: false);
         $stateZeroOpen = $Decoder->decode($ConnZeroFrag, $openZero, strlen($openZero));
         $zeroOpenOk = $stateZeroOpen === States::Complete
            && $ZeroFrag->deadline !== 0
            && $BufferedProp->getValue($ZeroFrag) === false
            && $BuffersProp->isInitialized($ZeroFrag) === false
            && $AnyBufferedProp->getValue(null) === false;

         $contPayload = str_repeat('M', 512);
         $contFrame = ClientFrame::encode(WS::OPCODE_CONTINUATION, $contPayload, fin: false);
         $stateCont = $Decoder->decode($ConnZeroFrag, $contFrame, strlen($contFrame));
         $ZeroFragRaw = $BuffersProp->getRawValue($ZeroFrag);
         $contAllocatedOk = $stateCont === States::Complete
            && $BufferedProp->getValue($ZeroFrag) === true
            && $ZeroFragRaw instanceof Buffers
            && $ZeroFragRaw->retained === Buffers::weigh(512)
            && $AnyBufferedProp->getValue(null) === false
            && $InternalProp->getValue(null) === false;

         $endFrame = ClientFrame::encode(WS::OPCODE_CONTINUATION, '!', fin: true);
         $stateEnd = $Decoder->decode($ConnZeroFrag, $endFrame, strlen($endFrame));
         $endReleasedOk = $stateEnd === States::Complete
            && $ZeroFrag->Message?->payload === "{$contPayload}!"
            && $ZeroFragRaw instanceof Buffers
            && $ZeroFragRaw->retained === 0
            && $ZeroFrag->deadline === 0
            && (TCP_Server_CLI::$pendingBytes - $base) === 0
            && $AnyBufferedProp->getValue(null) === false;

         // TP-R2-5: split 2-read 0-byte FIN=0 opening fragment — partial carry holds > 0, then completing
         // the 0-byte opening fragment releases retained to 0 while keeping deadline !== 0 and $anyBuffered === false.
         [$ConnSplitZero, $SplitZero] = $open();
         $splitZeroWire = ClientFrame::encode(WS::OPCODE_TEXT, '', fin: false);
         $splitZeroPart1 = substr($splitZeroWire, 0, 3);
         $splitZeroPart2 = substr($splitZeroWire, 3);
         $stateSplitZero1 = $Decoder->decode($ConnSplitZero, $splitZeroPart1, strlen($splitZeroPart1));
         $SplitZeroRaw = $BuffersProp->getRawValue($SplitZero);
         $splitZeroCarryOk = $stateSplitZero1 === States::Incomplete
            && $SplitZeroRaw instanceof Buffers
            && $SplitZeroRaw->retained === Buffers::weigh(3)
            && $AnyBufferedProp->getValue(null) === false;

         $stateSplitZero2 = $Decoder->decode($ConnSplitZero, $splitZeroPart2, strlen($splitZeroPart2));
         $splitZeroCompleteOk = $stateSplitZero2 === States::Complete
            && $SplitZeroRaw instanceof Buffers
            && $SplitZeroRaw->retained === 0
            && $SplitZero->deadline !== 0
            && $AnyBufferedProp->getValue(null) === false
            && $InternalProp->getValue(null) === false;

         // PERF-R2-1: external read AFTER an internal hold() already initialized $Buffers flips $anyBuffered = true
         $_ = $Frag->Buffers;
         $externalAfterInternalFlips = $AnyBufferedProp->getValue(null) === true
            && $InternalProp->getValue(null) === false;

         // CC-7 (fast path): manual $Session->Buffers->reserve(1024) with deadline === 0 and carryBefore === 0
         // is released cleanly by the next non-empty single-frame completion via $anyBuffered parity.
         [$ConnManual, $Manual] = $open();
         $manualReserved = $Manual->Buffers->reserve(1024)
            && $Manual->deadline === 0
            && $Manual->carry === ''
            && $Manual->Buffers->retained === 1024;
         $singleText = ClientFrame::encode(WS::OPCODE_TEXT, 'manual-ok');
         $stateManual = $Decoder->decode($ConnManual, $singleText, strlen($singleText));
         $manualReleased = $stateManual === States::Complete
            && $Manual->Buffers->retained === 0
            && (TCP_Server_CLI::$pendingBytes - $base) === 0;

         // TP-R2-5 / CC-7 (slow path): manual reserve(1024) + 0-byte TEXT frame releases retained to 0.
         [$ConnManualZero, $ManualZero] = $open();
         $manualZeroReserved = $ManualZero->Buffers->reserve(1024)
            && $ManualZero->deadline === 0
            && $ManualZero->carry === ''
            && $ManualZero->Buffers->retained === 1024;
         $zeroText = ClientFrame::encode(WS::OPCODE_TEXT, '');
         $stateManualZero = $Decoder->decode($ConnManualZero, $zeroText, strlen($zeroText));
         $manualZeroReleased = $stateManualZero === States::Complete
            && $ManualZero->Buffers->retained === 0
            && (TCP_Server_CLI::$pendingBytes - $base) === 0;

         yield assert(
            assertion: $allocatedOnCarry
               && $releasedOnComplete
               && $zeroOpenOk
               && $contAllocatedOk
               && $endReleasedOk
               && $splitZeroCarryOk
               && $splitZeroCompleteOk
               && $externalAfterInternalFlips
               && $manualReserved
               && $manualReleased
               && $manualZeroReserved
               && $manualZeroReleased,
            description: 'WS Session internal holds keep $anyBuffered === false (PERF-R2-1), external read flips it true, split 0-byte FIN=0 clears retained while arming deadline, and fast/slow paths release manual reservations (CC-7/TP-R2-5)'
         );

         // # 3) evict() scans idle bystander sessions WITHOUT allocating Buffers or flipping $anyBuffered
         $AnyBufferedProp->setValue(null, false);
         Connections::$Connections = [$ConnIdle->id => $ConnIdle];
         $bigHold = Buffers::weigh(600_014);
         TCP_Server_CLI::$maxWorkerPendingBytes = 2 * $bigHold;

         [$ConnBig, $Big] = $open();
         $bigFrame = substr(ClientFrame::encode(WS::OPCODE_BINARY, str_repeat('B', 1_000_000)), 0, 600_014);
         $Decoder->decode($ConnBig, $bigFrame, strlen($bigFrame));

         [$ConnSmall, $Small] = $open();
         $smallFrame = substr(ClientFrame::encode(WS::OPCODE_TEXT, str_repeat('s', 200)), 0, 100);
         $stateSmall = $Decoder->decode($ConnSmall, $smallFrame, strlen($smallFrame));

         $evictionOk = $stateSmall === States::Incomplete
            && $Big->disconnected === true
            && $Small->disconnected === false
            && $BufferedProp->getValue($Idle) === false
            && $BuffersProp->isInitialized($Idle) === false
            && $AnyBufferedProp->getValue(null) === false
            && $InternalProp->getValue(null) === false;

         $Idle->disconnect();
         $idleStillLazyAfterDisconnect = $BufferedProp->getValue($Idle) === false
            && $BuffersProp->isInitialized($Idle) === false;

         yield assert(
            assertion: $evictionOk && $idleStillLazyAfterDisconnect,
            description: 'WS Session::evict() evicts the largest holder without allocating Buffers on idle bystander sessions, and disconnect() keeps idle $Buffers uninitialized'
         );

         // # 4) CC-4 Reflection contract + (array) non-allocation + 640 B bin (<= 34 backed slots) + PATCH BC
         [$ConnPub, $Pub] = $open();
         $uninitBeforeCast = $BuffersProp->isInitialized($Pub) === false;
         $cast = (array) $Pub;
         $uninitAfterCast = $BuffersProp->isInitialized($Pub) === false && isSet($cast['Buffers']) === false;

         $pubBuffers = $Pub->Buffers;
         $readOk = $pubBuffers instanceof Buffers
            && $pubBuffers->Share === Shares::Inbound
            && $BuffersProp->isInitialized($Pub) === true
            && $BuffersProp->getRawValue($Pub) === $pubBuffers;
         $writeRejected = false;
         try {
            $Pub->Buffers = new Buffers(Shares::Inbound); // @phpstan-ignore property.privateSet (verifying runtime private(set) enforcement)
         }
         catch (Error) {
            $writeRejected = true;
         }

         $backedCount = 0;
         $Class = new ReflectionClass(Session::class);
         foreach ($Class->getProperties() as $Property) {
            if ($Property->isStatic() === false && $Property->isVirtual() === false) {
               $backedCount++;
            }
         }
         $objBytes = 40 + 16 * $backedCount;
         $binFits640 = $backedCount <= 34 && $objBytes <= 640;
         $patchBcOk = $BuffersProp->isPublic()
            && $BuffersProp->isPrivateSet()
            && $BuffersProp->isVirtual() === false
            && $BufferedProp->isPrivate()
            && $InternalProp->isPrivate()
            && $AnyBufferedProp->isPrivate()
            && $FramingAnyProp->isPrivate()
            && $FramingRetainedProp->isPrivate();

         yield assert(
            assertion: $uninitBeforeCast
               && $uninitAfterCast
               && $readOk
               && $writeRejected
               && $binFits640
               && $patchBcOk,
            description: "WS Session::\$Buffers preserves backed public private(set) contract, (array) non-allocation, {$backedCount} backed slots ({$objBytes} B <= 640 B bin), and strictly private helpers (PATCH BC)"
         );
      }
      finally {
         foreach ($Sessions as $Session) {
            try {
               $Session->disconnect();
            }
            catch (Throwable) {}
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
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldCap;
         Connections::$Connections = $oldConnections;
         $InternalProp->setValue(null, $oldInternal);
         $AnyBufferedProp->setValue(null, $oldAnyBuffered);
      }
   }
);
