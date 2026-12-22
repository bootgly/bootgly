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


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SOCK_STREAM;
use function assert;
use function fclose;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function gc_status;
use function get_object_vars;
use function is_resource;
use function ob_get_clean;
use function ob_start;
use function str_contains;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function var_dump;
use Closure;
use Error;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\UDP_Server_CLI\Connections\Connection as UDPConnection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_ as HTTPDecoder;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_ as WSDecoder;


/**
 * Phase 2A (TCP transport memory & zero-cycle invariants):
 * - Lever 1: `Connection` breaks the `$this->Connection === $this` self-cycle
 *   via virtual `$Connection` + private `$Peer`, so closing and dropping a
 *   `Connection` frees it immediately by refcount (`WeakReference::get() === null`)
 *   with `0` GC cycles collected and `0` net GC root growth, while preserving
 *   `$Connection->Connection === $Connection` before, during, and after `close()`,
 *   standalone `Packages` peer resolution, and uninitialized-property `Error`.
 *   Direct `$closeFlags` / `$flags` bit ops keep private virtual hooks intact
 *   and enforce mutual exclusion on `sever()`/`spare()`.
 * - Lever 2 (`CC-1`): `ServerPackages::$callbacks` is an uninitialized backed
 *   `&get` hook (`isVirtual() === false`, `isInitialized() === false`, 0 array
 *   alloc / 0 `IS_REFERENCE` until read, explicit `= []` / `unset([0])` /
 *   post-`close()` stay `[]`, constructor-bypassed subclasses never throw on
 *   `isSet`/`get_object_vars`/`var_dump`, `#[Secret]` redaction preserved, and
 *   `UDP_Server_CLI\Connections\Connection` inherits the same lazy behavior).
 * - Lever 3a: `TCP_Server_CLI\Packages::$Buffers` is lazily allocated on first
 *   read or non-zero retention (`$Accountant === null` across plain read/write/
 *   gather-budget/reset/release/close; `reconcile()` drops retained bytes back
 *   to `0` without `close()`).
 * - Zend MM bin & SemVer PATCH BC: `Connection` stays at `<= 93` backed slots
 *   (`1,536 B` bin) with zero new public/protected symbols.
 */
return new Test(
   description: 'TCP_Server_CLI: Connection zero-cycle refcount destruction, lazy callbacks/Buffers, flags parity, uninitialized-Packages safety, 1536 B bin ceiling, and PATCH BC',
   test: function () {
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $oldConnections = Connections::$Connections;
      $oldIpConnections = Connections::$ipConnections;
      $oldBase = TCP_Server_CLI::$pendingBytes;
      $gcWasEnabled = gc_enabled();

      $Sockets = [];
      /** @var array<int, Connection|UDPConnection> $TrackedConnections */
      $TrackedConnections = [];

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

      $AccountantProp = new ReflectionProperty(Packages::class, 'Accountant');
      $PeerProp = new ReflectionProperty(Packages::class, 'Peer');
      $ReboundProp = new ReflectionProperty(Packages::class, 'rebound');
      $oldRebound = $ReboundProp->getValue(null);
      $CallbacksProp = new ReflectionProperty(ServerPackages::class, 'callbacks');
      $CloseFlagsProp = new ReflectionProperty(Connection::class, 'closeFlags');
      $ResetOnCloseProp = new ReflectionProperty(Connection::class, 'resetOnClose');
      $GracefulOnCloseProp = new ReflectionProperty(Connection::class, 'gracefulOnClose');
      $DetachedProp = new ReflectionProperty(Connection::class, 'detached');
      $FlagsProp = new ReflectionProperty(Packages::class, 'flags');
      $ReclaimIdleProp = new ReflectionProperty(Packages::class, 'reclaimIdle');
      $PeerClosedProp = new ReflectionProperty(Packages::class, 'peerClosed');

      try {
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         SAPI::$Handler = static fn (string $in): string => "echo:{$in}";

         // # 1) Lever 1: zero-cycle refcount destruction + 0 net GC roots + Connection identity across close lifecycle
         gc_collect_cycles();
         gc_disable();

         [$ServerSock, $ClientSock] = $openPair();
         $Conn = new Connection($ServerSock, '127.0.0.1', 51710, 0, false);
         Connections::$Connections[$Conn->id] = $Conn;
         $WeakConn = WeakReference::create($Conn);

         $selfBefore = $Conn->Connection === $Conn && $PeerProp->getValue($Conn) === null;
         $selfDuringDisconnect = false;
         $Conn->decoded = new class ($Conn, $selfDuringDisconnect) implements Disconnecting {
            private Connection $Owner;
            private bool $matched;

            public function __construct (Connection $Owner, bool &$matched)
            {
               $this->Owner = $Owner;
               $this->matched = &$matched;
            }
            public function disconnect (): void
            {
               $this->matched = $this->Owner->Connection === $this->Owner;
            }
         };

         fwrite($ClientSock, 'hello-2a');
         $Conn->reading($ServerSock);
         $echoed = (string) @fread($ClientSock, 1024);

         $Conn->close();
         $selfAfterClose = $Conn->Connection === $Conn;
         $rawCallbacksAfterClose = $CallbacksProp->getRawValue($Conn);
         $inputAfterClose = $Conn->input;

         unset($Conn);
         $freedByRefcount = $WeakConn->get() === null;
         unset($WeakConn);

         // @ Prove 0 net GC root growth across 32 full open/read/write/close cycles (after static maps warmed)
         $rootsBefore = gc_status()['roots'];
         $allFreedByRefcount = true;
         for ($i = 0; $i < 32; $i++) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open UNIX socket pair.');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $LoopConn = null;
            try {
               $LoopConn = new Connection($Pair[0], '127.0.0.1', 51720 + $i, 0, false);
               Connections::$Connections[$LoopConn->id] = $LoopConn;
               $Weak = WeakReference::create($LoopConn);
               fwrite($Pair[1], 'ping');
               $LoopConn->reading($Pair[0]);
               @fread($Pair[1], 1024);
               $LoopConn->close();
            }
            finally {
               if ($LoopConn instanceof Connection) {
                  $LoopConn->close();
               }
               if (is_resource($Pair[0])) {
                  @fclose($Pair[0]);
               }
               if (is_resource($Pair[1])) {
                  @fclose($Pair[1]);
               }
            }
            unset($LoopConn, $Pair);
            if ($Weak->get() !== null) {
               $allFreedByRefcount = false;
            }
            unset($Weak);
         }
         $rootsAfter = gc_status()['roots'];
         $collected = gc_collect_cycles();
         gc_enable();

         yield assert(
            assertion: $selfBefore
               && $selfDuringDisconnect
               && $selfAfterClose
               && $echoed === 'echo:hello-2a'
               && $rawCallbacksAfterClose === []
               && $inputAfterClose === ''
               && $freedByRefcount
               && $allFreedByRefcount
               && $collected === 0
               && ($rootsAfter - $rootsBefore) === 0,
            description: 'Lever 1: Connection destroys immediately by refcount on close (0 GC cycles, 0 net roots across 32 cycles), preserves $Connection === $this before/during/after close(), and drops $callbacks/$input on close()'
         );

         // # 2) Lever 1: standalone Packages $Peer resolution & uninitialized Error + safe release()/reset() + TP-6 decoder/Frame guards
         [$S1, ] = $openPair();
         [$S2, ] = $openPair();
         $Conn1 = new Connection($S1, '127.0.0.1', 51711, 0, false);
         $Conn2 = new Connection($S2, '127.0.0.1', 51712, 0, false);
         $TrackedConnections[] = $Conn1;
         $TrackedConnections[] = $Conn2;

         $ReboundProp->setValue(null, false);
         $Standalone = new class ($Conn1) extends Packages {};
         $peerResolved = $Standalone->Connection === $Conn1 && $PeerProp->getValue($Standalone) === $Conn1;
         $Standalone->Connection = $Conn2;
         $peerRebound = $Standalone->Connection === $Conn2
            && $PeerProp->getValue($Standalone) === $Conn2
            && $ReboundProp->getValue(null) === false;
         $Conn1->Connection = $Conn1;
         $selfSetStaysNull = $PeerProp->getValue($Conn1) === null
            && $Conn1->Connection === $Conn1
            && $ReboundProp->getValue(null) === false;

         // CC-R2-3: Connection subclass invoking Packages::__construct($OtherConn) flips Packages::$rebound
         [$S3, ] = $openPair();
         $ReboundSub = new class ($S3, $Conn2) extends Connection {
            /** @param resource $Socket */
            public function __construct (&$Socket, Connection $Peer)
            {
               $this->Socket = $Socket;
               Packages::__construct($Peer);
            }
         };
         $ctorReboundFlipped = $ReboundProp->getValue(null) === true
            && $ReboundSub->Connection === $Conn2
            && $PeerProp->getValue($ReboundSub) === $Conn2;
         $ReboundProp->setValue(null, false);

         $Uninit = new class extends Packages {
            public function __construct () {}

            public function clean (mixed &$Sock): void
            {
               $this->reset($Sock);
               $this->release();
            }
         };
         $uninitThrew = false;
         try {
            $_ = $Uninit->Connection;
         }
         catch (Error $Error) {
            $uninitThrew = str_contains($Error->getMessage(), 'must not be accessed before initialization');
         }

         // TP-6: constructor-bypassed uninitialized TCP_Packages must not throw in Frame::parse(), HTTP Decoder_, or WS Decoder_
         $absReq = "GET http://example.test/p HTTP/1.1\r\nHost: example.test\r\n\r\n";
         $frameOk = Frame::parse($Uninit, $absReq, strlen($absReq)) instanceof Frame;
         $httpDecOk = new HTTPDecoder()->decode($Uninit, "\r\n", 2) === States::Incomplete;
         $wsDecOk = new WSDecoder()->decode($Uninit, "GET / HTTP/1.1\r\n", 16) === States::Incomplete;
         $Uninit->clean($S1);

         $Conn1->close();
         $Conn2->close();

         yield assert(
            assertion: $peerResolved
               && $peerRebound
               && $selfSetStaysNull
               && $ctorReboundFlipped
               && $uninitThrew
               && $frameOk
               && $httpDecOk
               && $wsDecOk,
            description: 'Lever 1: standalone Packages resolves/rebinds $Peer without flipping $rebound, Connection subclass ctor rebind flips $rebound (CC-R2-3), and uninitialized Packages stays safe in Frame/HTTP/WS decoders'
         );

         // # 3) Lever 1: direct $closeFlags / $flags bit ops keep virtual private hooks in parity + sever()/spare() mutual exclusion
         [$Sf, ] = $openPair();
         $FlagConn = new Connection($Sf, '127.0.0.1', 51713, 0, false);
         $TrackedConnections[] = $FlagConn;
         $FlagConn->encrypted = true;
         $Detach = new ReflectionMethod(Connection::class, 'detach');
         $Detach->invoke($FlagConn, $Sf);
         $detachedHook = $DetachedProp->getValue($FlagConn) === true && ($CloseFlagsProp->getValue($FlagConn) & 4) === 4;

         $ResetOnCloseProp->setValue($FlagConn, true);
         $GracefulOnCloseProp->setValue($FlagConn, true);
         $bothBits = $CloseFlagsProp->getValue($FlagConn) === 7
            && $ResetOnCloseProp->getValue($FlagConn) === true
            && $GracefulOnCloseProp->getValue($FlagConn) === true;

         $ReclaimIdleProp->setValue($FlagConn, true);
         $PeerClosedProp->setValue($FlagConn, true);
         $pkgFlagsOk = $FlagsProp->getValue($FlagConn) === 3
            && $ReclaimIdleProp->getValue($FlagConn) === true
            && $PeerClosedProp->getValue($FlagConn) === true;

         $FlagConn->close();
         $postCloseBits = ($CloseFlagsProp->getValue($FlagConn) & 3) === 0
            && ($CloseFlagsProp->getValue($FlagConn) & 4) === 4
            && $ResetOnCloseProp->getValue($FlagConn) === false
            && $GracefulOnCloseProp->getValue($FlagConn) === false
            && $DetachedProp->getValue($FlagConn) === true;

         // TP-7: sever() and spare() enforce mutual exclusion of bits 1 & 2 before close() clears both
         $SeverMethod = new ReflectionMethod(Connection::class, 'sever');
         $SpareMethod = new ReflectionMethod(Connection::class, 'spare');
         [$Ss, ] = $openPair();
         $capturedSeverFlags = -1;
         $SeverConn = new class ($Ss, $CloseFlagsProp, $capturedSeverFlags) extends Connection {
            private ReflectionProperty $Probe;
            private int $seen;

            /** @param resource $Socket */
            public function __construct (&$Socket, ReflectionProperty $Probe, int &$seen)
            {
               $this->Probe = $Probe;
               $this->seen = &$seen;
               parent::__construct($Socket, '127.0.0.1', 51716, 0, false);
            }
            public function close (): true
            {
               $this->seen = (int) $this->Probe->getValue($this);

               return parent::close();
            }
         };
         $TrackedConnections[] = $SeverConn;
         $GracefulOnCloseProp->setValue($SeverConn, true);
         $SeverMethod->invoke($SeverConn);
         $severMutualExcl = ($capturedSeverFlags & 3) === 1
            && ($CloseFlagsProp->getValue($SeverConn) & 3) === 0;

         [$Sp, ] = $openPair();
         $capturedSpareFlags = -1;
         $SpareConn = new class ($Sp, $CloseFlagsProp, $capturedSpareFlags) extends Connection {
            private ReflectionProperty $Probe;
            private int $seen;

            /** @param resource $Socket */
            public function __construct (&$Socket, ReflectionProperty $Probe, int &$seen)
            {
               $this->Probe = $Probe;
               $this->seen = &$seen;
               parent::__construct($Socket, '127.0.0.1', 51717, 0, false);
            }
            public function close (): true
            {
               $this->seen = (int) $this->Probe->getValue($this);

               return parent::close();
            }
         };
         $TrackedConnections[] = $SpareConn;
         $ResetOnCloseProp->setValue($SpareConn, true);
         $SpareMethod->invoke($SpareConn);
         $spareMutualExcl = ($capturedSpareFlags & 3) === 2
            && ($CloseFlagsProp->getValue($SpareConn) & 3) === 0;

         yield assert(
            assertion: $detachedHook && $bothBits && $pkgFlagsOk && $postCloseBits && $severMutualExcl && $spareMutualExcl,
            description: 'Lever 1: direct $closeFlags/$flags bit ops stay in parity with private virtual hooks and sever()/spare() enforce mutual exclusion before close() clears bits 1 & 2'
         );

         // # 4) Lever 2 (CC-1 + TP-7): lazy uninitialized $callbacks (&get backed hook, explicit empty/unset, bypass safety, UDP)
         [$Sc, $Cc] = $openPair();
         $CbConn = new Connection($Sc, '127.0.0.1', 51714, 0, false);
         $TrackedConnections[] = $CbConn;
         $isBacked = $CallbacksProp->isVirtual() === false;
         $uninitOnConstruct = $CallbacksProp->isInitialized($CbConn) === false;

         $secret = 'SYNTH-2A-CALLBACK-SECRET';
         $CbConn->input = $secret;
         ob_start();
         var_dump($CbConn);
         $dumpBeforeRead = (string) ob_get_clean();
         $stillLazyAfterDump = $CallbacksProp->isInitialized($CbConn) === false
            && str_contains($dumpBeforeRead, $secret) === false
            && str_contains($dumpBeforeRead, Secret::MASK);

         $firstRead = $CbConn->callbacks[0] === $secret;
         $CbConn->input = 'SYNTH-2A-UPDATED';
         $tracksLiveRef = $CbConn->callbacks[0] === 'SYNTH-2A-UPDATED';
         $CbConn->callbacks[] = 'extra-arg';
         $spread = (static fn (string ...$args): array => $args)(...$CbConn->callbacks);
         $spreadOk = $spread === ['SYNTH-2A-UPDATED', 'extra-arg'];

         ob_start();
         var_dump($CbConn);
         $dumpAfterRead = (string) ob_get_clean();
         $maskedAfterRead = str_contains($dumpAfterRead, 'SYNTH-2A-UPDATED') === false
            && str_contains($dumpAfterRead, 'extra-arg') === false
            && str_contains($dumpAfterRead, Secret::MASK);

         // CC-1: explicit `$Conn->callbacks = []` stays empty on read and raw write()
         $rawWriteArgs = null;
         SAPI::$Handler = static function (mixed ...$args) use (&$rawWriteArgs): string {
            $rawWriteArgs = $args;

            return 'raw-empty-ok';
         };
         $CbConn->callbacks = [];
         $explicitEmptyStaysEmpty = $CbConn->callbacks === [];
         $CbConn->write($Sc);
         $rawWriteGotEmpty = $rawWriteArgs === [] && (string) @fread($Cc, 1024) === 'raw-empty-ok';

         // CC-1: unset($Conn->callbacks[0]) stays empty on re-read
         [$Sc2, ] = $openPair();
         $CbConn2 = new Connection($Sc2, '127.0.0.1', 51718, 0, false);
         $TrackedConnections[] = $CbConn2;
         $CbConn2->input = 'unset-me';
         unset($CbConn2->callbacks[0]);
         $unsetStaysEmpty = $CbConn2->callbacks === [];
         $CbConn2->close();

         // CC-1: post-close `$Conn->callbacks` stays `[]` on re-read
         $CbConn->close();
         $clearedOnClose = $CallbacksProp->getRawValue($CbConn) === []
            && $CbConn->callbacks === []
            && $CbConn->input === '';

         // CC-1: constructor-bypassed subclasses never throw on isSet / get_object_vars / var_dump
         $Bypassed = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $bypassNoThrow = true;
         $bypassEmpty = false;
         try {
            $bypassIsset = isSet($Bypassed->callbacks);
            $bypassVars = get_object_vars($Bypassed);
            ob_start();
            var_dump($Bypassed);
            ob_get_clean();
            $bypassEmpty = $bypassIsset && ($bypassVars['callbacks'] ?? null) === [] && $Bypassed->callbacks === [];
         }
         catch (Throwable) {
            $bypassNoThrow = false;
         }

         // TP-7: UDP Connection inherits lazy uninitialized $callbacks and aliases $input on first read
         $UdpSock = @stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
         if ($UdpSock === false) {
            throw new RuntimeException("Could not open UDP socket: {$errstr}");
         }
         $Sockets[] = $UdpSock;
         $UdpConn = new UDPConnection($UdpSock, '127.0.0.1:51799');
         // ! Closed with the others: with the UDP stats on (an earlier case
         //   leaves them so) its idle timer arms this process's SIGALRM, which
         //   nothing handles here — the runner would die a second later
         $TrackedConnections[] = $UdpConn;
         $udpLazy = $CallbacksProp->isInitialized($UdpConn) === false;
         $UdpConn->input = 'udp-payload-2a';
         $udpAlias = $UdpConn->callbacks[0] === 'udp-payload-2a';
         $UdpConn->input = 'udp-payload-updated';
         $udpLiveRef = $UdpConn->callbacks[0] === 'udp-payload-updated';

         SAPI::$Handler = static fn (string $in): string => "echo:{$in}";

         yield assert(
            assertion: $isBacked
               && $uninitOnConstruct
               && $stillLazyAfterDump
               && $firstRead
               && $tracksLiveRef
               && $spreadOk
               && $maskedAfterRead
               && $explicitEmptyStaysEmpty
               && $rawWriteGotEmpty
               && $unsetStaysEmpty
               && $clearedOnClose
               && $bypassNoThrow
               && $bypassEmpty
               && $udpLazy
               && $udpAlias
               && $udpLiveRef,
            description: 'Lever 2 (CC-1 + TP-7): $callbacks starts uninitialized, stays lazy across dump, honors explicit []/unset/close without resurrecting, is safe on constructor-bypassed subclasses, and works lazily on UDP Connection'
         );

         // # 5) Lever 3a + TP-6: lazy TCP_Server_CLI\Packages::$Buffers + reconcile() release + write() gather budget
         [$Sb, $Cb] = $openPair();
         $BufConn = new Connection($Sb, '127.0.0.1', 51715, 0, false);
         $TrackedConnections[] = $BufConn;
         $lazyOnConstruct = $AccountantProp->getValue($BufConn) === null;

         // Plain write + reset + reserve(0) + release keep $Accountant === null
         $BufConn->writing($Sb, null, 'small-ok');
         $DrainReset = Closure::bind(
            static function (Packages $P, mixed &$Sock): void {
               $P->reserve(0);
               $P->reset($Sock);
               $P->release();
            },
            null,
            Packages::class
         );
         $DrainReset($BufConn, $Sb);
         $stillNullAfterPlainIO = $AccountantProp->getValue($BufConn) === null;

         // TP-6: Packages::write() lazy gather budget check with small $maxPendingBytes keeps $Accountant === null
         TCP_Server_CLI::$maxPendingBytes = Buffers::weigh(64);
         SAPI::$Handler = static fn (): string => str_repeat('G', 16);
         $SetGather = Closure::bind(
            static function (Packages $P, bool $on): string {
               $P->gathering = $on;

               return $P->gathered;
            },
            null,
            Packages::class
         );
         $SetGather($BufConn, true);
         $BufConn->callbacks = [];
         $BufConn->write($Sb);
         $gatheredSmall = strlen($SetGather($BufConn, true)) === 16
            && $AccountantProp->getValue($BufConn) === null;
         // Larger response exceeding small $maxPendingBytes flushes gather + writes without allocating Buffers
         SAPI::$Handler = static fn (): string => str_repeat('L', 256);
         $BufConn->write($Sb);
         $flushedOversized = $SetGather($BufConn, false) === ''
            && $AccountantProp->getValue($BufConn) === null;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         @fread($Cb, 4096);

         // Retain carry -> lazily allocates Buffers and charges worker ledger; retain('', 0, 0) reconciles to 0 without close()
         $Retain = Closure::bind(
            static function (Packages $P, string $data): void {
               $P->retain($data, 0, strlen($data));
            },
            null,
            Packages::class
         );
         $payload = str_repeat('C', 2048);
         $Retain($BufConn, $payload);
         $allocatedOnRetain = $AccountantProp->getValue($BufConn) instanceof Buffers
            && $BufConn->Buffers->retained === Buffers::weigh(2048)
            && (TCP_Server_CLI::$pendingBytes - $oldBase) === Buffers::weigh(2048);

         $Retain($BufConn, '');
         $reconciledWithoutClose = $BufConn->Buffers->retained === 0
            && (TCP_Server_CLI::$pendingBytes - $oldBase) === 0;

         $BufConn->close();

         yield assert(
            assertion: $lazyOnConstruct
               && $stillNullAfterPlainIO
               && $gatheredSmall
               && $flushedOversized
               && $allocatedOnRetain
               && $reconciledWithoutClose,
            description: 'Lever 3a (TP-6): TCP Packages::$Buffers stays null across plain IO and small-cap gather checks, allocates on retention, and reconciles to 0 via retain("", 0, 0) without close()'
         );

         // # 6) Zend MM bin ceiling (<= 93 backed slots -> 1,536 B bin) & strict PATCH BC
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
         $objBytes = 40 + 16 * $backedCount;
         $binFits1536 = $backedCount <= 93 && $objBytes <= 1_536;

         $privateOk = $PeerProp->isPrivate()
            && $ReboundProp->isPrivate()
            && new ReflectionMethod(Packages::class, 'reconcile')->isPrivate()
            && new ReflectionProperty(Packages::class, 'Connection')->isPublic()
            && new ReflectionProperty(Packages::class, 'Connection')->isVirtual()
            && $CallbacksProp->isPublic()
            && $CallbacksProp->isVirtual() === false;

         yield assert(
            assertion: $binFits1536 && $privateOk,
            description: "Phase 2A TCP invariants: Connection has {$backedCount} backed slots ({$objBytes} B <= 1,536 B bin) and all new symbols are strictly private"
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
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConnections;
         $ReboundProp->setValue(null, $oldRebound);
      }
   }
);
