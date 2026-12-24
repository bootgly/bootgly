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


use const AF_INET;
use const BOOTGLY_ROOT_DIR;
use const PHP_INT_MAX;
use const PHP_OS_FAMILY;
use const SO_RCVBUF;
use const SO_SNDBUF;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use const STREAM_CLIENT_CONNECT;
use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use function array_key_first;
use function class_exists;
use function count;
use function defined;
use function explode;
use function extension_loaded;
use function fclose;
use function feof;
use function file_exists;
use function fopen;
use function fread;
use function ftell;
use function fwrite;
use function gc_collect_cycles;
use function hrtime;
use function is_resource;
use function is_string;
use function json_encode;
use function microtime;
use function rewind;
use function socket_connect;
use function socket_create;
use function socket_export_stream;
use function socket_import_stream;
use function socket_set_option;
use function spl_object_id;
use function str_repeat;
use function stream_context_create;
use function stream_context_set_option;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function time;
use function usleep;
use Closure;
use Generator;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakMap;

use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages as Server_Packages;
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Io\Poll\Context;


/**
 * H-HSC-37 & H-HSC-38 — Kernel `SO_SNDBUF` slow-read reaping, deferred-writer
 * relief, `$SlowLingering` cap, and stress-driven `Connections::$pressured`:
 * (A) `Buffers::measure()` direct tests + `Connections::$pressured` transient
 *     hysteresis without deadlocking against `Shares::Resident` Route Cache;
 * (B) Plaintext, sequential `< 32 KiB`, `upload()`, and TLS keep-alive large
 *     writes in `Connections::$Draining` + `$drainingMeta` cleanup; atomic
 *     baseline, sub-second guard, true drained bytes (slow-WAN >= 16 KiB vs
 *     4 KiB trickle / 17 B keep-alive), inline `> 256` / `> 384` / `> 512`
 *     overflow tiers + coalesced 50 ms `drain()` timer, and `Connection::$RawSockets`
 *     WeakMap lifecycle (TLS, plaintext, close, __destruct, partial arm() throw);
 * (C) Deferred writers (`Connections::$Writing`): 3-state `stall()`, mid-drain
 *     retention, pressured sweep, FIFO rotation past `RECLAIM_SCAN` (130 active
 *     front writers), real `defer()` / `drain()` coalescing / `queue()` relief &
 *     re-entrancy fail-closed guards, `$idle`/`lingering`/`status` resume guard,
 *     `$deferred` `$owedResponses` guard (`writing()` + `flush()`), and terminal guard;
 * (D) `Connections::$SlowLingering` exact cap === 256 with incremental `#257`
 *     (`$Spare` drained TCP, 0 evictions, clean FIN) and `#258` (`$Sever` stalled
 *     TCP, 1 eviction, `$drainingPressured` latch) + `$drainingMeta` cleanup;
 * (E) `Connections::sweep()` 2-second `Poll::$overloadNS` sustain hysteresis +
 *     non-vacuous negative-delta clamping from overloaded state.
 */
return new Test(
   description: 'H-HSC-37/38: Buffers::measure, Connections pressure, $Draining (TCP+TLS+overflow), $Writing relief/reentrancy, $SlowLingering cap, and Poll overload hysteresis',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldMax = TCP_Server_CLI::$maxConnections;
      $oldBudget = TCP_Server_CLI::$maxWorkerPendingBytes;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $oldWriteWall = TCP_Server_CLI::$maxWriteWallTime;
      $oldPendingBytes = TCP_Server_CLI::$pendingBytes;

      $savedConnStatics = [];
      $connProps = [
         'Connections', 'Supervised', 'Sweeper', 'sweep', 'Lingering',
         'SlowLingering', 'Carrying', 'Writing', 'Draining', 'drainingMeta',
         'pressured', 'memoryPressured', 'drainingPressured', 'drainingEvictions',
         'lastDrainProbeNS', 'overflowTimer', 'overflowToken', 'OverflowLoop',
         'overloaded', 'overloadSeconds', 'lastOverloadNS',
         'stalledExhaustedAt', 'reclaimExhaustedAt',
      ];
      foreach ($connProps as $prop) {
         $Ref = new ReflectionProperty(Connections::class, $prop);
         $savedConnStatics[$prop] = $Ref->getValue(null);
      }
      $RawSocketsProp = new ReflectionProperty(Connection::class, 'RawSockets');
      $savedRawSockets = $RawSocketsProp->getValue(null);
      $DetachedProp = new ReflectionProperty(Connection::class, 'detached');
      $OwedProp = new ReflectionProperty(Packages::class, 'owedResponses');
      $GatheredProp = new ReflectionProperty(Packages::class, 'gathered');
      $GatheredCountProp = new ReflectionProperty(Packages::class, 'gatheredCount');
      $CloseAfterDrainProp = new ReflectionProperty(Packages::class, 'closeAfterDrain');
      $RelievingActiveProp = new ReflectionProperty(Packages::class, 'relievingActive');
      $RelievingProp = new ReflectionProperty(Packages::class, 'relieving');
      $DrainingAtProp = new ReflectionProperty(Packages::class, 'drainingAt');
      $TruncatedProp = new ReflectionProperty(Packages::class, 'truncated');

      $PressuredProp = new ReflectionProperty(Connections::class, 'pressured');
      $MemPressuredProp = new ReflectionProperty(Connections::class, 'memoryPressured');
      $DrainPressuredProp = new ReflectionProperty(Connections::class, 'drainingPressured');
      $DrainEvictionsProp = new ReflectionProperty(Connections::class, 'drainingEvictions');
      $LastProbeProp = new ReflectionProperty(Connections::class, 'lastDrainProbeNS');
      $OverflowTimerProp = new ReflectionProperty(Connections::class, 'overflowTimer');
      $OverflowTokenProp = new ReflectionProperty(Connections::class, 'overflowToken');
      $OverloadedProp = new ReflectionProperty(Connections::class, 'overloaded');
      $DrainingProp = new ReflectionProperty(Connections::class, 'Draining');
      $DrainingMetaProp = new ReflectionProperty(Connections::class, 'drainingMeta');
      $WritingProp = new ReflectionProperty(Connections::class, 'Writing');
      $SlowLingeringProp = new ReflectionProperty(Connections::class, 'SlowLingering');

      $Evaluate = Closure::bind(
         static function (): void {
            Connections::evaluate();
         },
         null,
         Connections::class
      );
      $Relieve = Closure::bind(
         static fn (Connection $Skip): bool => Connections::relieve($Skip),
         null,
         Connections::class
      );
      $DrainOverflow = Closure::bind(
         static function (): void {
            Connections::drain();
         },
         null,
         Connections::class
      );
      $Enroll = Closure::bind(
         static function (Connection $Conn, bool $linger, bool $slow): void {
            Connections::enroll($Conn, $linger, $slow);
         },
         null,
         Connections::class
      );
      $Track = Closure::bind(
         static function (Connection $Conn, bool $pending): void {
            Connections::track($Conn, $pending);
         },
         null,
         Connections::class
      );
      $Untrack = Closure::bind(
         static function (Connection $Conn, bool $pending): void {
            Connections::untrack($Conn, $pending);
         },
         null,
         Connections::class
      );
      $UnarmOverflow = Closure::bind(
         static function (): void {
            Connections::unarm();
         },
         null,
         Connections::class
      );
      $ScheduleOverflow = Closure::bind(
         static function (int $nowNS): void {
            Connections::schedule($nowNS);
         },
         null,
         Connections::class
      );
      $WipeRawSockets = Closure::bind(
         static function (): void {
            Connection::wipe();
         },
         null,
         Connection::class
      );
      $Examine = (Closure::bind(
         static fn (): Closure => Connection::examine(),
         null,
         Connection::class
      ))();
      $Stall = (Closure::bind(
         static fn (): Closure => Connection::stall(),
         null,
         Connection::class
      ))();
      $Gauge = Closure::bind(
         static fn (Connection $Target): int => Connection::gauge($Target, false),
         null,
         Connection::class
      );
      $GetWrittenTotal = Closure::bind(
         static fn (Connection $Conn): int => $Conn->writtenTotal,
         null,
         Packages::class
      );
      $AgePending = Closure::bind(
         static function (Connection $Conn, int $secondsAgo, null|int $nsAgo = null): void {
            $Conn->pendingSince = time() - $secondsAgo;
            $Conn->pendingSinceNS = (int) hrtime(true) - ($nsAgo ?? ($secondsAgo * 1_000_000_000));
         },
         null,
         Packages::class
      );
      $SetDrainingMeta = static function (Connection $Conn, int $since, int $sinceNS, int $queued, int $written) use ($DrainingMetaProp): void {
         $map = $DrainingMetaProp->getValue(null);
         $map[spl_object_id($Conn)] = [$since, $sinceNS, $queued, $written];
         $DrainingMetaProp->setValue(null, $map);
      };
      $Defer = Closure::bind(
         static function (Connection $Conn, &$Socket, string $buf): bool {
            return $Conn->defer($Socket, $buf);
         },
         null,
         Packages::class
      );
      $FlushPkg = Closure::bind(
         static function (Connection $Conn, &$Socket): bool {
            return $Conn->flush($Socket);
         },
         null,
         Packages::class
      );
      $QueuePkg = Closure::bind(
         static function (Connection $Conn, &$Socket, string $buf): bool {
            return $Conn->queue($Socket, $buf, []);
         },
         null,
         Packages::class
      );
      $LingerPkg = Closure::bind(
         static function (Connection $Conn): void {
            $Conn->linger();
         },
         null,
         Packages::class
      );
      $TransmitPkg = Closure::bind(
         static function (Connection $Conn, &$Socket, string $buf, int &$written): null|bool {
            return $Conn->transmit($Socket, $buf, $written);
         },
         null,
         Packages::class
      );
      $PumpPkg = Closure::bind(
         static function (Connection $Conn, &$Socket, &$Handler, int $rate, int $length): array {
            return $Conn->pump($Socket, $Handler, $rate, $length);
         },
         null,
         Packages::class
      );
      $IsIdlePkg = Closure::bind(
         static fn (Connection $Conn): bool => $Conn->idle,
         null,
         Packages::class
      );

      $Listeners = [];
      $Clients = [];
      $Conns = [];
      $Loop = null;

      $TcpPair = static function (int $clientRcvBuf = 0, int $serverSndBuf = 0, mixed $serverCtx = null) use (&$Listeners, &$Clients): array {
         $Listener = $serverCtx !== null
            ? stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $serverCtx)
            : stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         if ($Listener === false) {
            throw new RuntimeException("listen failed: {$errstr}");
         }
         $Listeners[] = $Listener;
         $addr = stream_socket_get_name($Listener, false);
         if ($clientRcvBuf > 0 && extension_loaded('sockets')) {
            [$host, $port] = explode(':', (string) $addr);
            $cSock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            if ($cSock === false) {
               throw new RuntimeException('socket_create failed');
            }
            @socket_set_option($cSock, SOL_SOCKET, SO_RCVBUF, $clientRcvBuf);
            if (@socket_connect($cSock, $host, (int) $port) === false) {
               throw new RuntimeException('socket_connect failed');
            }
            $Client = socket_export_stream($cSock);
         }
         else {
            $Client = stream_socket_client("tcp://{$addr}", $errno, $errstr, 2.0, STREAM_CLIENT_CONNECT);
         }
         if ($Client === false) {
            throw new RuntimeException("connect failed: {$errstr}");
         }
         $ServerSock = stream_socket_accept($Listener, 2.0);
         if ($ServerSock === false) {
            throw new RuntimeException('accept failed');
         }
         if ($serverSndBuf > 0 && extension_loaded('sockets')) {
            $s = @socket_import_stream($ServerSock);
            if ($s !== false) {
               @socket_set_option($s, SOL_SOCKET, SO_SNDBUF, $serverSndBuf);
            }
         }
         stream_set_blocking($Client, false);
         stream_set_blocking($ServerSock, false);
         $Clients[] = $Client;

         return [$ServerSock, $Client];
      };

      try {
         $Server = new HTTP_Server_CLI;
         $WPI->Server = $Server;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         TCP_Server_CLI::$maxPendingBytes = 16 * 1024 * 1024;
         TCP_Server_CLI::$maxWriteWallTime = 30;
         Buffers::reset();
         $Connections = new Connections($Server);
         $Loop = new Select($Connections);
         TCP_Server_CLI::$Event = $Loop;

         // @@ A) Buffers::measure() direct API + Memory-pressure hysteresis & Shares::Resident non-deadlock
         $ResBuf = new Buffers(Shares::Resident);
         $InbBuf = new Buffers(Shares::Inbound);
         $TransBuf = new Buffers(Shares::Transport);
         $ResBuf->reserve(1_000_000);
         $InbBuf->reserve(2_000_000);
         $TransBuf->reserve(3_000_000);
         $measureAllOk = Buffers::measure(Shares::Resident) === 1_000_000
            && Buffers::measure(Shares::Inbound) === 2_000_000
            && Buffers::measure(Shares::Transport) === 3_000_000
            && Buffers::measure() === 5_000_000;
         $TransBuf->reserve(1_000_000);
         $InbBuf->release();
         $measureShrinkOk = Buffers::measure() === 1_000_000
            && Buffers::measure(Shares::Inbound) === 0
            && Buffers::measure(Shares::Resident) === 1_000_000;
         $ResBuf->release();
         $TransBuf->release();
         Buffers::reset();
         $measureResetOk = Buffers::measure() === 0 && Buffers::measure(Shares::Resident) === 0;

         TCP_Server_CLI::$pendingBytes = 0;
         $Evaluate();
         $p0 = $PressuredProp->getValue();
         TCP_Server_CLI::$pendingBytes = 32 * 1024 * 1024;
         $Evaluate();
         $p50 = $PressuredProp->getValue();
         TCP_Server_CLI::$pendingBytes = 20 * 1024 * 1024;
         $Evaluate();
         $p31 = $PressuredProp->getValue();
         TCP_Server_CLI::$pendingBytes = 16 * 1024 * 1024;
         $Evaluate();
         $p25 = $PressuredProp->getValue();

         // Shares::Resident 25% Route Cache quota MUST NOT deadlock $memoryPressured exit
         Buffers::reset();
         $ResBuf->reserve(16 * 1024 * 1024);
         $TransBuf->reserve(16 * 1024 * 1024);
         $Evaluate();
         $res16NoPressure = $MemPressuredProp->getValue() === false && $PressuredProp->getValue() === false;
         $TransBuf->reserve(25 * 1024 * 1024);
         $Evaluate();
         $res25Enters = $MemPressuredProp->getValue() === true && $PressuredProp->getValue() === true;
         $TransBuf->reserve(64);
         $Evaluate();
         $resDrainClears = $MemPressuredProp->getValue() === false && $PressuredProp->getValue() === false;

         // Inline track($Conn, true) latches $memoryPressured at exact budget/2 (32 MiB with resident = 0; TP-8)
         $ResBuf->release();
         $TransBuf->reserve(32 * 1024 * 1024);
         [$srvTrackMem] = $TcpPair();
         $ConnTrackMem = new Connection($srvTrackMem, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnTrackMem;
         $Track($ConnTrackMem, true);
         $inlineMemLatch = $MemPressuredProp->getValue() === true && $PressuredProp->getValue() === true;
         $ConnTrackMem->close();

         $TransBuf->release();
         Buffers::reset();
         $Evaluate();

         yield new Assertion(
            description: 'H-HSC-38: Buffers::measure() covers all shares & default null; $memoryPressured excludes Shares::Resident (no deadlock) and latches inline'
         )
            ->expect([
               $measureAllOk && $measureShrinkOk && $measureResetOk,
               $p0, $p50, $p31, $p25,
               $res16NoPressure, $res25Enters, $resDrainClears, $inlineMemLatch,
            ])
            ->to->be([true, false, true, true, false, true, true, true, true])
            ->assert();

         // @@ B1) Fast drained client, sequential < 32 KiB writes, RETRACK_MAX_CONNECTIONS (512) backoff cap, direct upload(), and $drainingMeta cleanup
         [$srvFast, $cliFast] = $TcpPair();
         $ConnFast = new Connection($srvFast, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnFast;
         $fastId = spl_object_id($ConnFast);
         $ConnFast->writing($srvFast, null, str_repeat('F', 24_576));
         $notTrackedAt24k = isSet($DrainingProp->getValue()[$fastId]) === false;
         $ConnFast->writing($srvFast, null, str_repeat('F', 24_576));
         $trackedAt48k = isSet($DrainingProp->getValue()[$fastId])
            && isSet($DrainingMetaProp->getValue()[$fastId])
            && $DrainingAtProp->getValue($ConnFast) === PHP_INT_MAX;

         $DrainPeer = static function ($PeerSock, int $need): int {
            $read = 0;
            for ($i = 0; $i < 60 && $read < $need; $i++) {
               $chunk = @fread($PeerSock, 65_536);
               if (is_string($chunk) && $chunk !== '') {
                  $read += strlen($chunk);
               }
               else {
                  usleep(2_000);
               }
            }
            return $read;
         };
         $got = $DrainPeer($cliFast, 49_152);
         usleep(10_000);
         Connections::sweep();
         // Below RETRACK_MAX_CONNECTIONS (512) & unpressured: confirmed drain advances $drainingAt by +65_536 (KERNEL_WRITE_RETRACK)
         $retrackMark = $GetWrittenTotal($ConnFast) + 65_536;
         $poppedFast = isSet($DrainingProp->getValue()[$fastId]) === false
            && isSet($DrainingMetaProp->getValue()[$fastId]) === false
            && $DrainingAtProp->getValue($ConnFast) === $retrackMark;
         // Next 49_152 B stays OUT of $Draining (< 65_536), then +24_576 B (73_728 >= 65_536) re-enrolls with PHP_INT_MAX (TP-3)
         $ConnFast->writing($srvFast, null, str_repeat('F', 49_152));
         $retrackSparedAt48k = isSet($DrainingProp->getValue()[$fastId]) === false
            && $DrainingAtProp->getValue($ConnFast) === $retrackMark;
         $ConnFast->writing($srvFast, null, str_repeat('F', 24_576));
         $retrackEnrolledAt72k = isSet($DrainingProp->getValue()[$fastId]) === true
            && $DrainingAtProp->getValue($ConnFast) === PHP_INT_MAX;
         $DrainPeer($cliFast, 73_728);
         usleep(10_000);

         // Exact RETRACK_MAX_CONNECTIONS boundary: 511 -> +65_536, 512 -> +32_768;
         // plus TP-R8-5: < 512 under $pressured=true or $drainingPressured=true MUST stay at strict +32_768!
         $ConnsMapPropB1 = new ReflectionProperty(Connections::class, 'Connections');
         $savedConnsB1 = $ConnsMapPropB1->getValue(null);
         $at511 = [];
         for ($k = 0; $k < 511; $k++) {
            $at511[$k] = $ConnFast;
         }
         $ConnsMapPropB1->setValue(null, $at511);
         Connections::sweep();
         $retrackAt511Is64k = isSet($DrainingProp->getValue()[$fastId]) === false
            && $DrainingAtProp->getValue($ConnFast) === $GetWrittenTotal($ConnFast) + 65_536;

         $ConnFast->writing($srvFast, null, str_repeat('F', 73_728));
         $DrainPeer($cliFast, 73_728);
         usleep(10_000);
         $at512 = $at511;
         $at512[511] = $ConnFast;
         $ConnsMapPropB1->setValue(null, $at512);
         Connections::sweep();
         $retrackAt512Strict32k = $retrackAt511Is64k
            && isSet($DrainingProp->getValue()[$fastId]) === false
            && $DrainingAtProp->getValue($ConnFast) === $GetWrittenTotal($ConnFast) + 32_768;

         // < 512 conns with $pressured = true (via $overloaded so evaluate() keeps it latched) -> strict +32_768
         $ConnsMapPropB1->setValue(null, $savedConnsB1);
         $ConnFast->writing($srvFast, null, str_repeat('F', 40_960));
         $DrainPeer($cliFast, 40_960);
         usleep(10_000);
         $OverloadedProp->setValue(null, true);
         Connections::sweep();
         $retrackUnderPressured32k = isSet($DrainingProp->getValue()[$fastId]) === false
            && $DrainingAtProp->getValue($ConnFast) === $GetWrittenTotal($ConnFast) + 32_768;
         $OverloadedProp->setValue(null, false);
         $PressuredProp->setValue(null, false);

         // < 512 conns with $drainingPressured = true (via $drainingEvictions so evaluate() keeps it latched) -> strict +32_768
         $ConnFast->writing($srvFast, null, str_repeat('F', 40_960));
         $DrainPeer($cliFast, 40_960);
         usleep(10_000);
         $DrainEvictionsProp->setValue(null, 1);
         Connections::sweep();
         $retrackUnderDrainPressured32k = isSet($DrainingProp->getValue()[$fastId]) === false
            && $DrainingAtProp->getValue($ConnFast) === $GetWrittenTotal($ConnFast) + 32_768;
         $DrainEvictionsProp->setValue(null, 0);
         $DrainPressuredProp->setValue(null, false);
         $PressuredProp->setValue(null, false);
         $retrackAt512Strict32k = $retrackAt512Strict32k && $retrackUnderPressured32k && $retrackUnderDrainPressured32k;
         $aliveFast = $ConnFast->status === Connections::STATUS_ESTABLISHED;

         // Tiny (< 4 KiB) keep-alive writes enroll at exact KERNEL_WRITE_TRACK (32,768 B; SEC-2 Scenario B)
         [$srvTiny, $cliTiny] = $TcpPair();
         $ConnTiny = new Connection($srvTiny, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnTiny;
         $tinyId = spl_object_id($ConnTiny);
         $tinyPayload = str_repeat('T', 66);
         // 496 * 66 = 32,736 B (< 32,768) -> still untracked; +1 more (32,802 >= 32,768) -> tracked!
         for ($ti = 0; $ti < 496; $ti++) {
            $ConnTiny->writing($srvTiny, null, $tinyPayload);
            if (($ti & 63) === 63) {
               @fread($cliTiny, 65_536);
            }
         }
         $tinyUnder32kUntracked = isSet($DrainingProp->getValue()[$tinyId]) === false;
         $ConnTiny->writing($srvTiny, null, $tinyPayload);
         $tinyAt32kTracked = isSet($DrainingProp->getValue()[$tinyId]) === true
            && $DrainingAtProp->getValue($ConnTiny) === PHP_INT_MAX;
         $ConnTiny->close();
         $poppedFast = $poppedFast
            && $retrackSparedAt48k
            && $retrackEnrolledAt72k
            && $retrackAt512Strict32k
            && $tinyUnder32kUntracked
            && $tinyAt32kTracked;

         // Direct Packages::upload() >= 32 KiB enrolls in $Draining and close() clears $drainingMeta
         [$srvUp] = $TcpPair();
         $ConnUp = new Connection($srvUp, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnUp;
         $upId = spl_object_id($ConnUp);
         $fh = fopen('php://temp', 'r+');
         fwrite($fh, str_repeat('U', 49_152));
         rewind($fh);
         $ConnUp->upload($srvUp, $fh, 65_536, 49_152);
         fclose($fh);
         $uploadTracked = isSet($DrainingProp->getValue()[$upId]) && isSet($DrainingMetaProp->getValue()[$upId]);
         $ConnUp->close();
         $uploadCloseCleanedMeta = isSet($DrainingMetaProp->getValue()[$upId]) === false;

         yield new Assertion(
            description: 'H-HSC-37: sequential < 32 KiB writes & direct upload() enroll in $Draining; pop & close clean $drainingMeta'
         )
            ->expect([$notTrackedAt24k, $trackedAt48k, $got === 49_152, $poppedFast, $aliveFast, $uploadTracked, $uploadCloseCleanedMeta])
            ->to->be([true, true, true, true, true, true, true])
            ->assert();

         // @@ B2/B3/B4) Linux SO_MEMINFO probes, inline >256 / >384 / >512 overflow tiers + 50 ms drain() timer, and TLS WeakMap $RawSockets
         $hasMeminfo = PHP_OS_FAMILY === 'Linux' && extension_loaded('sockets') && defined('SO_MEMINFO');
         if ($hasMeminfo === false) {
            yield (new Assertion(
               description: 'H-HSC-37: Linux SO_MEMINFO kernel slow-read probes (skipped: SO_MEMINFO unavailable)'
            ))->skip();
         }
         else {
            [$srvSlow, $cliSlow] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnSlow = new Connection($srvSlow, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnSlow;
            $ConnSlow->writing($srvSlow, null, str_repeat('S', 307_200));
            $queuedBefore = $Gauge($ConnSlow);
            if ($queuedBefore < 4_096 && $ConnSlow->pendingBuffer === '') {
               $ConnSlow->writing($srvSlow, null, str_repeat('S', 307_200));
               $queuedBefore = $Gauge($ConnSlow);
            }
            $inDraining = isSet($DrainingProp->getValue()[spl_object_id($ConnSlow)])
               && $ConnSlow->pendingBuffer === ''
               && $queuedBefore >= 4_096;

            $tNow = time();
            $tNS = (int) hrtime(true);
            $meta = [0, 0, -1, 0];
            $vBase = $Examine($ConnSlow, $meta, $tNow, $tNS, 30, 0);
            $v1ms = $Examine($ConnSlow, $meta, $tNow, $tNS + 1_000_000, 0, 250_000_000);
            $atomicBaselineSpared = $vBase === 1 && $meta[1] === $tNS && $v1ms === 1;

            $metaRoll = [$tNow, $tNS, $queuedBefore, $GetWrittenTotal($ConnSlow)];
            $rolloverGuarded = $Examine($ConnSlow, $metaRoll, $tNow + 2, $tNS + 1_020_000_000, 2, 0) === 1
               && $Examine($ConnSlow, $metaRoll, $tNow + 2, $tNS + 2_000_000_000, 2, 0) === 2;

            $metaTrick = [$tNow, $tNS, $queuedBefore, $GetWrittenTotal($ConnSlow)];
            $ConnSlow->writing($srvSlow, null, str_repeat('P', 17));
            $keepAlive17Evicted = $Examine($ConnSlow, $metaTrick, $tNow + 1, $tNS + 100_000_000, 0, 50_000_000) === 2;

            $qNow = $Gauge($ConnSlow);
            $wNow = $GetWrittenTotal($ConnSlow);
            $metaWan = [$tNow - 4, $tNS - 4_000_000_000, $qNow, $wNow];
            $readWan = 0;
            for ($i = 0; $i < 40 && $readWan < 24_576; $i++) {
               $ch = @fread($cliSlow, 24_576 - $readWan);
               if (is_string($ch) && $ch !== '') {
                  $readWan += strlen($ch);
               }
               else {
                  usleep(1_000);
               }
            }
            usleep(10_000);
            $wanSpared = $readWan >= 16_384 && $Examine($ConnSlow, $metaWan, $tNow, $tNS, 2, 0) === 1 && $metaWan[0] === $tNow;

            $qAfterWan = $Gauge($ConnSlow);
            $wAfterWan = $GetWrittenTotal($ConnSlow);
            $metaSmallTrickle = [$tNow - 4, $tNS - 4_000_000_000, $qAfterWan, $wAfterWan];
            @fread($cliSlow, 4_096);
            usleep(10_000);
            $trickle4kEvicted = $Examine($ConnSlow, $metaSmallTrickle, $tNow, $tNS, 2, 0) === 2;

            $ConnSlow->writing($srvSlow, null, str_repeat('S', 307_200));
            $qS = $Gauge($ConnSlow);
            $wS = $GetWrittenTotal($ConnSlow);
            $SetDrainingMeta($ConnSlow, time() - 4, (int) hrtime(true) - 4_000_000_000, $qS, $wS);
            Connections::sweep();
            $sparedUnpressured = $ConnSlow->status === Connections::STATUS_ESTABLISHED
               && isSet($DrainingProp->getValue()[spl_object_id($ConnSlow)]);

            $SetDrainingMeta($ConnSlow, time() - 31, (int) hrtime(true) - 31_000_000_000, $qS, $wS);
            Connections::sweep();
            $evictedWallTime = $ConnSlow->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingProp->getValue()[spl_object_id($ConnSlow)]) === false
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnSlow)]) === false;

            [$srvSlow2] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnSlow2 = new Connection($srvSlow2, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnSlow2;
            $ConnSlow2->writing($srvSlow2, null, str_repeat('S', 307_200));
            $qS2 = $Gauge($ConnSlow2);
            $SetDrainingMeta($ConnSlow2, time() - 4, (int) hrtime(true) - 4_000_000_000, $qS2, $GetWrittenTotal($ConnSlow2));
            $MemPressuredProp->setValue(null, true);
            $PressuredProp->setValue(null, true);
            TCP_Server_CLI::$pendingBytes = 40 * 1024 * 1024;
            Connections::sweep();
            $evictedPressured = $ConnSlow2->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingProp->getValue()[spl_object_id($ConnSlow2)]) === false
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnSlow2)]) === false;
            TCP_Server_CLI::$pendingBytes = 0;
            $MemPressuredProp->setValue(null, false);
            $DrainEvictionsProp->setValue(null, 0);
            $DrainPressuredProp->setValue(null, false);
            $PressuredProp->setValue(null, false);
            $Evaluate();

            // Re-entrant sweep() stale $Draining snapshot guard: severing A removes sibling B from $Draining -> NO orphaned $drainingMeta[B] (Test Proof #7)
            [$srvSwA] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            [$srvSwB] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnSwA = new Connection($srvSwA, '127.0.0.1', 0, secure: false);
            $ConnSwB = new Connection($srvSwB, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnSwA;
            $Conns[] = $ConnSwB;
            $ConnSwA->writing($srvSwA, null, str_repeat('A', 307_200));
            $ConnSwB->writing($srvSwB, null, str_repeat('B', 307_200));
            $qSwA = $Gauge($ConnSwA);
            $qSwB = $Gauge($ConnSwB);
            $SetDrainingMeta($ConnSwA, time() - 35, (int) hrtime(true) - 35_000_000_000, $qSwA, $GetWrittenTotal($ConnSwA));
            $SetDrainingMeta($ConnSwB, time(), (int) hrtime(true), $qSwB, $GetWrittenTotal($ConnSwB));
            Ownership::attach($ConnSwA, new class ($ConnSwB, $Untrack) implements Disconnecting {
               // * Data
               private Connection $Sibling;
               private Closure $Untrack;
               public function __construct (Connection $Sibling, Closure $Untrack)
               {
                  $this->Sibling = $Sibling;
                  $this->Untrack = $Untrack;
               }
               public function disconnect (): void
               {
                  ($this->Untrack)($this->Sibling, false);
               }
            });
            Connections::sweep();
            $sweepReentrantNoOrphan = $ConnSwA->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingProp->getValue()[spl_object_id($ConnSwB)]) === false
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnSwB)]) === false;
            $ConnSwB->close();
            $DrainEvictionsProp->setValue(null, 0);
            $DrainPressuredProp->setValue(null, false);
            $PressuredProp->setValue(null, false);
            $Evaluate();

            yield new Assertion(
               description: 'H-HSC-37: examine() & sweep() enforce atomic baseline, sub-second guard, true drained bytes, wall-time/pressure reaping, re-entrant snapshot guard, and $drainingMeta cleanup',
               fallback: json_encode([
                  $inDraining, $atomicBaselineSpared, $rolloverGuarded,
                  $keepAlive17Evicted, $wanSpared, $trickle4kEvicted,
                  $sparedUnpressured, $evictedWallTime, $evictedPressured, $sweepReentrantNoOrphan,
               ])
            )
               ->expect([
                  $inDraining, $atomicBaselineSpared, $rolloverGuarded,
                  $keepAlive17Evicted, $wanSpared, $trickle4kEvicted,
                  $sparedUnpressured, $evictedWallTime, $evictedPressured, $sweepReentrantNoOrphan,
               ])
               ->to->be([true, true, true, true, true, true, true, true, true, true])
               ->assert();

            // @@ B3) Inline >256 AND >512 overflow tiers (NO zero-grace RST past 512, 50 ms overflow grace, coalesced 50 ms drain() timer, immediate peer FD cleanup)
            [$srvInline] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnInline = new Connection($srvInline, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnInline;
            $ConnInline->writing($srvInline, null, str_repeat('I', 307_200));
            $qIn = $Gauge($ConnInline);

            // Pad $SlowLingering with lightweight entries (no 500 extra FDs!) so $unacked > 512!
            $padConns = [];
            $padPeers = [];
            for ($i = 0; $i < 257; $i++) {
               $p = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               stream_set_blocking($p[0], false);
               stream_set_blocking($p[1], false);
               $padPeers[] = $p[1];
               $C = new Connection($p[0], '127.0.0.1', 0, secure: false);
               $padConns[] = $C;
            }
            // ! 383 placeholders are one below DRAINING_CAP by themselves, and over it with any two connections of $Draining: every
            //   probe past the cooldown of 10 ms drops 64 of the pads, so after a pause of the machine the pads alone would leave
            //   the legs below it. Never over it alone: a leg would not tell whether both maps are counted
            $fakeSlow = [];
            for ($i = 0; $i < 383; $i++) {
               $fakeSlow[900_000 + $i] = $padConns[$i % 257];
            }
            $SlowLingeringProp->setValue(null, $fakeSlow); // +383 -> $unacked = 641 (> 512!)

            $drainingMap = [spl_object_id($ConnInline) => $ConnInline];
            $metaMap = [spl_object_id($ConnInline) => [time(), (int) hrtime(true), $qIn, $GetWrittenTotal($ConnInline)]];
            foreach ($padConns as $C) {
               $oid = spl_object_id($C);
               $drainingMap[$oid] = $C;
               $metaMap[$oid] = [0, 0, -1, 0];
            }
            $DrainingProp->setValue(null, $drainingMap);
            $DrainingMetaProp->setValue(null, $metaMap);
            $LastProbeProp->setValue(null, 0);
            $DrainEvictionsProp->setValue(null, 0);
            $DrainPressuredProp->setValue(null, false);
            $PressuredProp->setValue(null, false);

            // Unaged real TCP client at head past 512 ($unacked=641): MUST BE SPARED (no zero-grace RST!), no false pressure,
            // AND arms coalesced 50 ms overflow timer on $unacked > DRAINING_CAP even when $SlowLingering supplies the overflow (Test Proof #4, Correctness #1)
            $UnarmOverflow();
            // ! Dated here, not above: the grace of 50 ms runs from now
            $metaMap[spl_object_id($ConnInline)][1] = (int) hrtime(true);
            $DrainingMetaProp->setValue(null, $metaMap);
            $Track($padConns[256], false);
            $timer1 = $OverflowTimerProp->getValue(null);
            $Track($padConns[256], false);
            $timer2 = $OverflowTimerProp->getValue(null);
            $timerArmedAndCoalesced = $timer1 > 0 && $timer2 === $timer1;
            $over512UnagedSpared = $ConnInline->status === Connections::STATUS_ESTABLISHED
               && $DrainPressuredProp->getValue() === false
               && $PressuredProp->getValue() === false;

            // ! From here until the leg that wants it old, a minute ahead of the clock: it stays the head of the queue, over the
            //   cap, and a pause of the machine must not make it evictable in the middle of legs about other connections
            $metaMap = $DrainingMetaProp->getValue(null);
            $metaMap[spl_object_id($ConnInline)][0] = time() + 60;
            $metaMap[spl_object_id($ConnInline)][1] = (int) hrtime(true) + 60_000_000_000;
            $DrainingMetaProp->setValue(null, $metaMap);

            // Above-DRAINING_CAP enrollment-time baselining (Connections.php:840-906) + TP-R8-5 ($retrack under pressure) + PERF-R8-1 (head rotation at exact 384):
            // 1) Already-drained NEW TCP socket is dropped immediately without entering $Draining (+65_536 unpressured vs +32_768 pressured);
            // 2) Stalled NEW TCP socket is enrolled with pre-stamped $drainingMeta[$id][1] > 0;
            // 3) At exact DRAINING_CAP (384) with already-drained head, enrolling hot socket pops stale head and takes the freed slot (PERF-R8-1)!
            [$srvEnFast, $cliEnFast] = $TcpPair();
            $ConnEnFast = new Connection($srvEnFast, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnEnFast;
            $ConnEnFast->writing($srvEnFast, null, str_repeat('F', 40_000));
            $drainedFast = 0;
            for ($di = 0; $di < 100 && $drainedFast < 40_000 && feof($cliEnFast) === false; $di++) {
               $chunk = @fread($cliEnFast, 16_384);
               if ($chunk === '' || $chunk === false) {
                  usleep(1_000);
                  continue;
               }
               $drainedFast += strlen($chunk);
            }
            usleep(10_000);
            $Untrack($ConnEnFast, false);
            $PressuredProp->setValue(null, true);
            $Track($ConnEnFast, false);
            $PressuredProp->setValue(null, false);
            $trackPressuredStrict32k = $DrainingAtProp->getValue($ConnEnFast) === $GetWrittenTotal($ConnEnFast) + 32_768;
            $DrainPressuredProp->setValue(null, true);
            $Track($ConnEnFast, false);
            $DrainPressuredProp->setValue(null, false);
            $trackPressuredStrict32k = $trackPressuredStrict32k
               && $DrainingAtProp->getValue($ConnEnFast) === $GetWrittenTotal($ConnEnFast) + 32_768;
            $Track($ConnEnFast, false);
            $enrollFastDropped = isSet($DrainingProp->getValue()[spl_object_id($ConnEnFast)]) === false
               && $trackPressuredStrict32k
               && $DrainingAtProp->getValue($ConnEnFast) === $GetWrittenTotal($ConnEnFast) + 65_536;

            // Save >512 $Draining/$SlowLingering fixture before drain() / PERF-R8-1 subtests mutate it
            $savedSlPerf = $SlowLingeringProp->getValue(null);
            $savedDrPerf = $DrainingProp->getValue(null);
            $savedMetaPerf = $DrainingMetaProp->getValue(null);

            // TP-R8-5: Connections::drain() also respects $retrack suppression under $pressured=true & $drainingPressured=true!
            $DrainingProp->setValue(null, [spl_object_id($ConnEnFast) => $ConnEnFast] + $DrainingProp->getValue(null));
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnEnFast) => [0, 0, -1, 0, 0]] + $DrainingMetaProp->getValue(null));
            $PressuredProp->setValue(null, true);
            $DrainOverflow();
            $PressuredProp->setValue(null, false);
            $drainPressuredStrict32k = isSet($DrainingProp->getValue()[spl_object_id($ConnEnFast)]) === false
               && $DrainingAtProp->getValue($ConnEnFast) === $GetWrittenTotal($ConnEnFast) + 32_768;
            $DrainingProp->setValue(null, [spl_object_id($ConnEnFast) => $ConnEnFast] + $savedDrPerf);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnEnFast) => [0, 0, -1, 0, 0]] + $savedMetaPerf);
            $DrainPressuredProp->setValue(null, true);
            $DrainOverflow();
            $DrainPressuredProp->setValue(null, false);
            $drainPressuredStrict32k = $drainPressuredStrict32k
               && isSet($DrainingProp->getValue()[spl_object_id($ConnEnFast)]) === false
               && $DrainingAtProp->getValue($ConnEnFast) === $GetWrittenTotal($ConnEnFast) + 32_768;
            // TP-R9-6: unpressured drain() MUST relax retrack to +65_536!
            $DrainingProp->setValue(null, [spl_object_id($ConnEnFast) => $ConnEnFast] + $savedDrPerf);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnEnFast) => [0, 0, -1, 0, 0]] + $savedMetaPerf);
            $DrainOverflow();
            $drainPressuredStrict32k = $drainPressuredStrict32k
               && isSet($DrainingProp->getValue()[spl_object_id($ConnEnFast)]) === false
               && $DrainingAtProp->getValue($ConnEnFast) === $GetWrittenTotal($ConnEnFast) + 65_536;

            // PERF-R8-1 + SEC-R9-2 + PERF-R9-1 + CL-R9-1 + CC-R9-4 + TP-R9-8:
            // (a) At exact DRAINING_CAP (384) with already-drained head, enrolling hot conn pops stale head and enters $Draining at PHP_INT_MAX;
            // (b) At exact 384 with a 100 ms WAN head (< 250 ms DRAINING_GRACE_NS), head is SPARED (SEC-R9-2);
            // (c) At 385 (> DRAINING_CAP) with drained head, track() skips un-throttled head pop (PERF-R9-1);
            // (d) At exact 384 with 300 ms stalled head ($hVerdict === 2), head is evicted, pressure latches via early-return evaluate(), AND re-entrant defer() on $Connection does NOT dual-enroll into $Draining (CL-R9-1 + TP-R9-8)!
            $fakeSl127 = [];
            for ($k = 0; $k < 127; $k++) {
               $fakeSl127[910_000 + $k] = $padConns[$k];
            }
            $dr384 = [spl_object_id($ConnEnFast) => $ConnEnFast];
            $meta384 = [spl_object_id($ConnEnFast) => [0, 0, -1, 0, 0]];
            for ($k = 0; $k < 256; $k++) {
               $poid = spl_object_id($padConns[$k]);
               $dr384[$poid] = $padConns[$k];
               $meta384[$poid] = [0, 0, -1, 0, 0];
            }
            $SlowLingeringProp->setValue(null, $fakeSl127); // 127 + 257 = 384 === DRAINING_CAP
            $DrainingProp->setValue(null, $dr384);
            $DrainingMetaProp->setValue(null, $meta384);
            $LastProbeProp->setValue(null, (int) hrtime(true)); // suppress batch loop to isolate head-pop
            [$srvHot] = $TcpPair();
            $ConnHot = new Connection($srvHot, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnHot;
            $hotOid = spl_object_id($ConnHot);
            $DrainingAtProp->setValue($ConnHot, PHP_INT_MAX);
            $Track($ConnHot, false);
            $perfHeadRotationOk = isSet($DrainingProp->getValue()[spl_object_id($ConnEnFast)]) === false
               && isSet($DrainingProp->getValue()[$hotOid]) === true
               && $DrainingAtProp->getValue($ConnHot) === PHP_INT_MAX;

            // (b) SEC-R9-2: 100 ms aged stalled head at exact 384 MUST be spared (250 ms grace, NOT 50 ms)!
            [$srvWan384] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnWan384 = new Connection($srvWan384, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnWan384;
            $ConnWan384->writing($srvWan384, null, str_repeat('W', 307_200));
            $wan384Id = spl_object_id($ConnWan384);
            $dr384Wan = [$wan384Id => $ConnWan384];
            $meta384Wan = [$wan384Id => [time(), (int) hrtime(true) - 100_000_000, $Gauge($ConnWan384), $GetWrittenTotal($ConnWan384), 0]];
            for ($k = 0; $k < 256; $k++) {
               $poid = spl_object_id($padConns[$k]);
               $dr384Wan[$poid] = $padConns[$k];
               $meta384Wan[$poid] = [0, 0, -1, 0, 0];
            }
            $SlowLingeringProp->setValue(null, $fakeSl127);
            $DrainingProp->setValue(null, $dr384Wan);
            $DrainingMetaProp->setValue(null, $meta384Wan);
            $LastProbeProp->setValue(null, (int) hrtime(true));
            $Untrack($ConnHot, false);
            $Track($ConnHot, false);
            $wan384SparedOk = $ConnWan384->status === Connections::STATUS_ESTABLISHED
               && $DrainPressuredProp->getValue() === false;

            // (c) PERF-R9-1: at 385 (> DRAINING_CAP), head-pop is skipped (drained head stays untouched during cooldown)!
            $fakeSl128 = $fakeSl127;
            $fakeSl128[910_127] = $padConns[127]; // 128 + 257 = 385
            $SlowLingeringProp->setValue(null, $fakeSl128);
            $DrainingProp->setValue(null, $dr384);
            $DrainingMetaProp->setValue(null, $meta384);
            $LastProbeProp->setValue(null, (int) hrtime(true));
            $Untrack($ConnHot, false);
            $Track($ConnHot, false);
            $overCap385SkipsHeadPop = isSet($DrainingProp->getValue()[spl_object_id($ConnEnFast)]) === true;

            // (d) CL-R9-1 + TP-R9-8: 300 ms stalled head at exact 384 is evicted ($hVerdict===2), latches pressure on early return,
            //     and re-entrant defer() on $ConnHot inside head's disconnect hook MUST NOT dual-enroll $ConnHot in $Draining!
            $meta384Wan[$wan384Id] = [time(), (int) hrtime(true) - 300_000_000, $Gauge($ConnWan384), $GetWrittenTotal($ConnWan384), 0];
            $SlowLingeringProp->setValue(null, $fakeSl127);
            $DrainingProp->setValue(null, $dr384Wan);
            $DrainingMetaProp->setValue(null, $meta384Wan);
            $LastProbeProp->setValue(null, (int) hrtime(true));
            $DrainEvictionsProp->setValue(null, 0);
            $DrainPressuredProp->setValue(null, false);
            $PressuredProp->setValue(null, false);
            Ownership::attach($ConnWan384, new class ($ConnHot, $srvHot, $Defer) implements Disconnecting {
               // * Data
               private Connection $Target;
               /** @var resource */
               private $Sock;
               private Closure $Defer;
               /** @param resource $Sock */
               public function __construct (Connection $Target, $Sock, Closure $Defer)
               {
                  $this->Target = $Target;
                  $this->Sock = $Sock;
                  $this->Defer = $Defer;
               }
               public function disconnect (): void
               {
                  ($this->Defer)($this->Target, $this->Sock, 'REENT');
               }
            });
            $Untrack($ConnHot, false);
            $Track($ConnHot, false);
            $headEvictReentSafeOk = $ConnWan384->status > Connections::STATUS_ESTABLISHED
               && $DrainPressuredProp->getValue() === true
               && $PressuredProp->getValue() === true
               && isSet($WritingProp->getValue()[$hotOid]) === true
               && isSet($DrainingProp->getValue()[$hotOid]) === false;
            $ConnWan384->close();
            $ConnHot->close();
            $DrainEvictionsProp->setValue(null, 0);
            $DrainPressuredProp->setValue(null, false);
            $PressuredProp->setValue(null, false);
            $SlowLingeringProp->setValue(null, $savedSlPerf);
            $DrainingProp->setValue(null, $savedDrPerf);
            $DrainingMetaProp->setValue(null, $savedMetaPerf);
            $enrollFastDropped = $enrollFastDropped
               && $drainPressuredStrict32k
               && $perfHeadRotationOk
               && $wan384SparedOk
               && $overCap385SkipsHeadPop
               && $headEvictReentSafeOk;

            [$srvEnStall] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnEnStall = new Connection($srvEnStall, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnEnStall;
            $ConnEnStall->writing($srvEnStall, null, str_repeat('S', 307_200));
            $Untrack($ConnEnStall, false);
            $Track($ConnEnStall, false);
            $enStallOid = spl_object_id($ConnEnStall);
            $enrollStallBaselined = isSet($DrainingProp->getValue()[$enStallOid])
               && ($DrainingMetaProp->getValue()[$enStallOid][1] ?? 0) > 0;
            $ConnEnFast->close();
            $ConnEnStall->close();

            // Age ConnInline by 60 ms (>= 50 ms DRAINING_OVERFLOW_GRACE_NS, < 250 ms DRAINING_GRACE_NS):
            // 1) Cooldown throttles immediate re-probe; 2) After 10 ms overflow cooldown, 60 ms aged socket IS evicted!
            $drainingMap2 = [spl_object_id($ConnInline) => $ConnInline];
            $metaMap2 = [spl_object_id($ConnInline) => [time(), (int) hrtime(true) - 60_000_000, $qIn, $GetWrittenTotal($ConnInline)]];
            foreach ($padConns as $C) {
               if ($C->status <= Connections::STATUS_ESTABLISHED) {
                  $oid = spl_object_id($C);
                  $drainingMap2[$oid] = $C;
                  $metaMap2[$oid] = [0, 0, -1, 0];
               }
            }
            $DrainingProp->setValue(null, $drainingMap2);
            $DrainingMetaProp->setValue(null, $metaMap2);

            // ! The cooldown of 10 ms runs from now: the probe of a leg above may be older
            $LastProbeProp->setValue(null, (int) hrtime(true));
            $Track($padConns[256], false);
            $cooldownSpared = $ConnInline->status === Connections::STATUS_ESTABLISHED;

            $LastProbeProp->setValue(null, 0);
            $Track($padConns[256], false);
            $overflow50msEvicted = $ConnInline->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnInline)]) === false;
            $inlineLatchedPressure = $DrainPressuredProp->getValue() === true && $PressuredProp->getValue() === true;

            // Real timer-driven 50 ms overflow drain() on Select + Event::destroy() sentinel recovery (Test Proof #4, Security #3, Concurrency #2)
            $UnarmOverflow();
            $TempOvLoop = new Select($Connections);
            $savedEvB3 = TCP_Server_CLI::$Event;
            TCP_Server_CLI::$Event = $TempOvLoop;
            [$srvBurst] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnBurst = new Connection($srvBurst, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnBurst;
            $ConnBurst->writing($srvBurst, null, str_repeat('B', 307_200));
            $qBurst = $Gauge($ConnBurst);
            // Keep 1 fresh stalled TCP sibling + 390 $SlowLingering placeholders so $unacked > DRAINING_CAP persists after $ConnBurst is evicted (proves re-arming!)
            [$srvBurstKeep] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnBurstKeep = new Connection($srvBurstKeep, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnBurstKeep;
            $ConnBurstKeep->writing($srvBurstKeep, null, str_repeat('K', 307_200));
            $fakeSlowKeep = [];
            for ($k = 0; $k < 390; $k++) {
               $fakeSlowKeep[910_000 + $k] = $padConns[$k % 257];
            }
            $SlowLingeringProp->setValue(null, $fakeSlowKeep);
            $DrainingProp->setValue(null, [
               spl_object_id($ConnBurst) => $ConnBurst,
               spl_object_id($ConnBurstKeep) => $ConnBurstKeep,
            ]);
            $DrainingMetaProp->setValue(null, [
               spl_object_id($ConnBurst) => [time(), (int) hrtime(true) - 60_000_000, $qBurst, $GetWrittenTotal($ConnBurst)],
               spl_object_id($ConnBurstKeep) => [time(), (int) hrtime(true) + 5_000_000_000, $Gauge($ConnBurstKeep), $GetWrittenTotal($ConnBurstKeep)],
            ]);
            $LastProbeProp->setValue(null, (int) hrtime(true)); // force cooldown so ONLY the 50 ms timer evicts $ConnBurst!
            $Track($ConnBurstKeep, false);
            $timerArmedBeforeDestroy = $OverflowTimerProp->getValue(null) > 0;
            // destroy() + reuse MUST reset $overflowTimer via drop sentinel AND refuse arming while loop === false (Test Proof #4, Security #3, Concurrency #2)
            $TempOvLoop->destroy();
            $sentinelClearedOnDestroy = $OverflowTimerProp->getValue(null) === 0;
            $LastProbeProp->setValue(null, (int) hrtime(true));
            $Track($ConnBurstKeep, false);
            $destroyedLoopRefusedArm = $OverflowTimerProp->getValue(null) === 0;
            $TempOvLoop->loop = true;
            $LastProbeProp->setValue(null, (int) hrtime(true));
            $Track($ConnBurstKeep, false);
            $timerRearmedAfterDestroy = $OverflowTimerProp->getValue(null) > 0;
            // Let the real 50 ms timer fire on $TempOvLoop and evict $ConnBurst automatically (stop after 120 ms)
            $TempOvLoop->defer((int) hrtime(true) + 120_000_000, static function () use ($TempOvLoop): void {
               $TempOvLoop->loop = false;
            });
            $TempOvLoop->loop();
            $burstTimerEvicted = $ConnBurst->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnBurst)]) === false
               && $ConnBurstKeep->status === Connections::STATUS_ESTABLISHED
               && $OverflowTimerProp->getValue(null) > 0; // re-armed while $Draining !== [] && $unacked > DRAINING_CAP!
            $ConnBurstKeep->close();
            $TempOvLoop->destroy();
            TCP_Server_CLI::$Event = $savedEvB3;
            Connections::sweep(); // claim $savedEvB3 as Sweeper BEFORE seeding $Draining/$SlowLingering

            // Build exact 130-$Draining + 255-$SlowLingering (= 385 = DRAINING_CAP + 1) maps for boundary checks (R5 TP #2/#3)
            $draining130 = [];
            $meta130 = [];
            for ($k = 0; $k < 130; $k++) {
               $oid = spl_object_id($padConns[$k]);
               $draining130[$oid] = $padConns[$k];
               $meta130[$oid] = [0, 0, -1, 0];
            }
            $slow255 = [];
            for ($k = 0; $k < 255; $k++) {
               $slow255[920_000 + $k] = $padConns[130 + ($k % 120)];
            }
            $slow254 = [];
            for ($k = 0; $k < 254; $k++) {
               $slow254[920_000 + $k] = $padConns[130 + ($k % 120)];
            }

            // (1) Non-vacuous Connections::release(): removing a closed $SlowLingering conn drops 385 -> 384 while $Draining is still non-empty -> unarms timer!
            $ConnSlowRel = $padConns[255];
            $ConnSlowRel->close();
            $UnarmOverflow();
            $DrainingProp->setValue(null, $draining130);
            $DrainingMetaProp->setValue(null, $meta130);
            $slowRelMap = $slow254;
            $slowRelMap[spl_object_id($ConnSlowRel)] = $ConnSlowRel;
            $SlowLingeringProp->setValue(null, $slowRelMap);
            $ScheduleOverflow((int) hrtime(true));
            $armedBeforeRelease = $OverflowTimerProp->getValue(null) > 0;
            Connections::release($ConnSlowRel);
            $releaseUnarmedTimer = $armedBeforeRelease
               && count($DrainingProp->getValue()) === 130
               && $OverflowTimerProp->getValue(null) === 0;

            // (2) Connections::enroll() exact 384/385 boundaries (R5 TP #2):
            //     (a) 130 $Draining + 255 $SlowLingering (385, armed): enroll($padConns[0], true, true) -> 129+256=385 keeps timer > 0;
            //     (b) 130 $Draining + 254 $SlowLingering (384, unarmed): enroll($padConns[130], true, true) -> 130+255=385 ARMS timer > 0;
            //     (c) 130 $Draining + 255 $SlowLingering (385, armed): enroll($padConns[0], true, false) -> 129+255=384 UNARMS timer === 0!
            $UnarmOverflow();
            $DrainingProp->setValue(null, $draining130);
            $DrainingMetaProp->setValue(null, $meta130);
            $SlowLingeringProp->setValue(null, $slow255);
            $ScheduleOverflow((int) hrtime(true));
            $Enroll($padConns[0], true, true);
            $enrollKeptAt385 = $OverflowTimerProp->getValue(null) > 0;

            $UnarmOverflow();
            $DrainingProp->setValue(null, $draining130);
            $DrainingMetaProp->setValue(null, $meta130);
            $SlowLingeringProp->setValue(null, $slow254);
            $Enroll($padConns[130], true, true);
            $enrollArmedAt385 = $OverflowTimerProp->getValue(null) > 0;

            $DrainingProp->setValue(null, $draining130);
            $DrainingMetaProp->setValue(null, $meta130);
            $SlowLingeringProp->setValue(null, $slow255);
            $ScheduleOverflow((int) hrtime(true));
            $Enroll($padConns[0], true, false);
            $enrollUnarmedAt384 = $OverflowTimerProp->getValue(null) === 0;
            $enrollKeptOverflowTimer = $enrollKeptAt385 && $enrollArmedAt385 && $enrollUnarmedAt384;

            // (3) Non-vacuous sweep() unarm keeping 1 unaged stalled TCP conn in $Draining ($Draining !== [] && $unacked <= 384; R5 TP #3)
            [$srvSwKeep] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnSwKeep = new Connection($srvSwKeep, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnSwKeep;
            $ConnSwKeep->writing($srvSwKeep, null, str_repeat('U', 307_200));
            $qSwKeep = $Gauge($ConnSwKeep);
            $slow384 = [];
            for ($k = 0; $k < 384; $k++) {
               $slow384[930_000 + $k] = $padConns[$k % 250];
            }
            $DrainingProp->setValue(null, [spl_object_id($ConnSwKeep) => $ConnSwKeep]);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnSwKeep) => [time(), (int) hrtime(true), $qSwKeep, $GetWrittenTotal($ConnSwKeep)]]);
            $SlowLingeringProp->setValue(null, $slow384);
            $ScheduleOverflow((int) hrtime(true));
            $armedBeforeSweep = $OverflowTimerProp->getValue(null) > 0;
            $SlowLingeringProp->setValue(null, []);
            Connections::sweep();
            $sweepUnarmedTimer = $armedBeforeSweep
               && isSet($DrainingProp->getValue()[spl_object_id($ConnSwKeep)]) === true
               && $OverflowTimerProp->getValue(null) === 0;
            $ConnSwKeep->close();

            // (4) sweep() combined count($Draining) + count($SlowLingering) > DRAINING_HIGH_WATER (256) RECLAIM_MIN_AGE eviction + <= 256 control (R5 TP #3)
            TCP_Server_CLI::$maxWriteWallTime = 30;
            $PressuredProp->setValue(null, false);
            $DrainPressuredProp->setValue(null, false);
            [$srvHwSpare] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnHwSpare = new Connection($srvHwSpare, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnHwSpare;
            $ConnHwSpare->writing($srvHwSpare, null, str_repeat('H', 307_200));
            $qHwSpare = $Gauge($ConnHwSpare);
            $DrainingProp->setValue(null, [spl_object_id($ConnHwSpare) => $ConnHwSpare]);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnHwSpare) => [time() - 4, (int) hrtime(true) - 4_000_000_000, $qHwSpare, $GetWrittenTotal($ConnHwSpare)]]);
            $SlowLingeringProp->setValue(null, $slow255); // 1 + 255 = 256 (<= DRAINING_HIGH_WATER) -> SPARED!
            Connections::sweep();
            $hwAt256Spared = $ConnHwSpare->status === Connections::STATUS_ESTABLISHED;

            $slow256 = $slow255;
            $slow256[920_255] = $padConns[130];
            $DrainingProp->setValue(null, [spl_object_id($ConnHwSpare) => $ConnHwSpare]);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnHwSpare) => [time() - 4, (int) hrtime(true) - 4_000_000_000, $qHwSpare, $GetWrittenTotal($ConnHwSpare)]]);
            $SlowLingeringProp->setValue(null, $slow256); // 1 + 256 = 257 (> DRAINING_HIGH_WATER) -> EVICTED at 4s >= RECLAIM_MIN_AGE!
            $DrainPressuredProp->setValue(null, false);
            $PressuredProp->setValue(null, false);
            Connections::sweep();
            // TP-4: single evicting sweep MUST immediately latch $drainingPressured & $pressured via second evaluate()!
            $hwAt257Evicted = $ConnHwSpare->status > Connections::STATUS_ESTABLISHED
               && $DrainPressuredProp->getValue() === true
               && $PressuredProp->getValue() === true;
            $sweepHighWaterOk = $hwAt256Spared && $hwAt257Evicted;
            $SlowLingeringProp->setValue(null, []);

            // (5) Connections::schedule() stale-token guard + catch/refusal token bump on custom Scheduler (R5 Correctness #2 / Concurrency #1)
            $UnarmOverflow();
            $StubSched = new class ($Connections) extends Select {
               // * Data
               public int $mode = 0; // 0 = normal (ignoring cancel), 1 = throw, 2 = return 0
               public int $nextId = 100;
               /** @var array<int, Closure> */
               public array $callbacks = [];
               public function defer (float|int $deadline, Closure $Callback): int
               {
                  $id = $this->nextId++;
                  $this->callbacks[$id] = $Callback;
                  if ($this->mode === 1) {
                     throw new RuntimeException('defer failed');
                  }
                  if ($this->mode === 2) {
                     return 0;
                  }

                  return $id;
               }
               public function cancel (int $ID): bool
               {
                  return false; // simulate uncancelled/throwing custom Scheduler
               }
            };
            TCP_Server_CLI::$Event = $StubSched;
            $DrainingProp->setValue(null, $draining130);
            $DrainingMetaProp->setValue(null, $meta130);
            $ScheduleOverflow((int) hrtime(true));
            $id1 = $OverflowTimerProp->getValue(null);
            $UnarmOverflow();
            $ScheduleOverflow((int) hrtime(true));
            $id2 = $OverflowTimerProp->getValue(null);
            // Fire stale callback #1 while timer #2 is live -> MUST be ignored (timer #2 stays armed, $Draining untouched)!
            ($StubSched->callbacks[$id1])();
            $staleCallbackIgnored = $OverflowTimerProp->getValue(null) === $id2
               && count($DrainingProp->getValue()) === 130;
            $UnarmOverflow();
            // Refusal via throw & via return 0 MUST advance $overflowToken and render captured callbacks inert!
            $StubSched->mode = 1;
            $tokBeforeThrow = $OverflowTokenProp->getValue(null);
            $ScheduleOverflow((int) hrtime(true));
            $tokAfterThrow = $OverflowTokenProp->getValue(null);
            $throwCb = $StubSched->callbacks[$StubSched->nextId - 1];
            $StubSched->mode = 2;
            $tokBeforeZero = $OverflowTokenProp->getValue(null);
            $ScheduleOverflow((int) hrtime(true));
            $tokAfterZero = $OverflowTokenProp->getValue(null);
            $zeroCb = $StubSched->callbacks[$StubSched->nextId - 1];
            $StubSched->mode = 0;
            $ScheduleOverflow((int) hrtime(true));
            $id3 = $OverflowTimerProp->getValue(null);
            $throwCb();
            $zeroCb();
            $scheduleTokenSafeOk = $staleCallbackIgnored
               && $tokAfterThrow === $tokBeforeThrow + 3
               && $tokAfterZero === $tokBeforeZero + 3
               && $OverflowTimerProp->getValue(null) === $id3;
            $UnarmOverflow();
            $StubSched->destroy();
            $DrainingProp->setValue(null, []);
            $DrainingMetaProp->setValue(null, []);
            TCP_Server_CLI::$Event = $savedEvB3;

            // Close B3 pad connections & peer FDs IMMEDIATELY (Test Proof #11)
            foreach ($padConns as $C) {
               $C->close();
            }
            foreach ($padPeers as $ps) {
               if (is_resource($ps)) {
                  @fclose($ps);
               }
            }
            // TP-4: with $Draining === [] and $drainingPressured === true, a SINGLE sweep MUST clear pressure via guarded second evaluate()!
            $DrainEvictionsProp->setValue(null, 1);
            $DrainPressuredProp->setValue(null, true);
            $PressuredProp->setValue(null, true);
            Connections::sweep();
            $quietSweepCleared = $DrainPressuredProp->getValue() === false
               && $PressuredProp->getValue() === false
               && $OverflowTimerProp->getValue(null) === 0;

            // Yield Section B3's non-TLS assertions INDEPENDENTLY before B4's cert check (Test Proof #10)
            yield new Assertion(
               description: 'H-HSC-37: inline >512 spares unaged clients, baselines new enrollments above DRAINING_CAP, arms/coalesces/recovers/unarms 50 ms overflow timer across track/enroll/release/sweep/destroy, evicts 60 ms stalled & burst-then-idle, and clears on quiet sweep',
               fallback: json_encode([
                  $over512UnagedSpared, $timerArmedAndCoalesced,
                  $enrollFastDropped, $enrollStallBaselined,
                  $cooldownSpared, $overflow50msEvicted, $inlineLatchedPressure,
                  $timerArmedBeforeDestroy, $sentinelClearedOnDestroy, $destroyedLoopRefusedArm, $timerRearmedAfterDestroy,
                  $burstTimerEvicted, $releaseUnarmedTimer, $enrollKeptOverflowTimer, $sweepUnarmedTimer,
                  $sweepHighWaterOk, $scheduleTokenSafeOk, $quietSweepCleared,
               ])
            )
               ->expect([
                  $over512UnagedSpared,
                  $timerArmedAndCoalesced,
                  $enrollFastDropped,
                  $enrollStallBaselined,
                  $cooldownSpared,
                  $overflow50msEvicted,
                  $inlineLatchedPressure,
                  $timerArmedBeforeDestroy && $sentinelClearedOnDestroy && $destroyedLoopRefusedArm && $timerRearmedAfterDestroy,
                  $burstTimerEvicted && $releaseUnarmedTimer && $enrollKeptOverflowTimer && $sweepUnarmedTimer && $sweepHighWaterOk && $scheduleTokenSafeOk,
                  $quietSweepCleared,
               ])
               ->to->be([true, true, true, true, true, true, true, true, true, true])
               ->assert();

            // @@ B4) TLS keep-alive slow-read using bundled cert + Connection::$RawSockets WeakMap lifecycle (Test Proof #5 & #7, R2-D1)
            $certFile = BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem';
            $keyFile = BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem';
            if (file_exists($certFile) === false || file_exists($keyFile) === false) {
               yield (new Assertion(
                  description: 'H-HSC-37: TLS keep-alive slow-read & $RawSockets WeakMap (skipped: bundled cert absent)'
               ))->skip();
            }
            else {
               $sslCtx = stream_context_create([
                  'ssl' => [
                     'local_cert' => $certFile,
                     'local_pk' => $keyFile,
                     'allow_self_signed' => true,
                     'verify_peer' => false,
                  ],
               ]);
               [$srvTls, $cliTls] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576, serverCtx: $sslCtx);
               stream_context_set_option($cliTls, 'ssl', 'verify_peer', false);
               stream_context_set_option($cliTls, 'ssl', 'verify_peer_name', false);
               $ConnTls = new Connection($srvTls, '127.0.0.1', 0, secure: true);
               $Conns[] = $ConnTls;

               $rawMap = $RawSocketsProp->getValue(null);
               $rawIsWeakMap = $rawMap instanceof WeakMap;
               $rawHasTls = $rawIsWeakMap && isSet($rawMap[$ConnTls]);
               $rawNoPlain = $rawIsWeakMap === false || isSet($rawMap[$ConnFast]) === false;

               $cOk = false;
               $sOk = false;
               $dl = microtime(true) + 3.0;
               while (($cOk === false || $sOk === false) && microtime(true) < $dl) {
                  if ($cOk === false) {
                     $r = @stream_socket_enable_crypto($cliTls, true, STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT);
                     if ($r === true) {
                        $cOk = true;
                     }
                  }
                  if ($sOk === false) {
                     $r = @stream_socket_enable_crypto($srvTls, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER | STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
                     if ($r === true) {
                        $sOk = true;
                     }
                  }
                  usleep(500);
               }
               $ConnTls->encrypted = true;
               $ConnTls->handshaking = false;
               $ConnTls->status = Connections::STATUS_ESTABLISHED;
               $ConnTls->writing($srvTls, null, str_repeat('T', 307_200));
               $inDrainingTls = isSet($DrainingProp->getValue()[spl_object_id($ConnTls)])
                  && $ConnTls->pendingBuffer === '';
               $metaTls = [0, 0, -1, 0];
               $nowT = time();
               $nowTNS = (int) hrtime(true);
               $vt1 = $Examine($ConnTls, $metaTls, $nowT, $nowTNS, 0, 50_000_000);
               $notDetachedAfterExamine = $DetachedProp->getValue($ConnTls) === false;
               $vt2 = $Examine($ConnTls, $metaTls, $nowT + 1, $nowTNS + 100_000_000, 0, 50_000_000);

               // Swapped public $Socket stream MUST NOT alias cached borrowed TLS Socket in gauge() (Test Proof #5)
               $pSwap = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $origTlsSock = $ConnTls->Socket;
               $ConnTls->Socket = $pSwap[0];
               $swappedGaugeSafe = $Gauge($ConnTls) === 0; // UNIX socket has 0 wmem_queued, NOT 300 KiB from $srvTls!
               $ConnTls->Socket = $origTlsSock;
               @fclose($pSwap[0]);
               @fclose($pSwap[1]);

               $ConnTls->close();
               $rawClearedOnClose = isSet($RawSocketsProp->getValue(null)[$ConnTls]) === false;

               // TP-8: Clean TLS close ($reset === false, $clearedRaw === false) MUST also drop $RawSockets[$ConnCleanTls]!
               [$srvCleanTls] = $TcpPair(serverCtx: $sslCtx);
               $ConnCleanTls = new Connection($srvCleanTls, '127.0.0.1', 0, secure: true);
               $rawHadCleanTls = isSet($RawSocketsProp->getValue(null)[$ConnCleanTls]);
               $ConnCleanTls->close();
               $rawClearedOnClose = $rawClearedOnClose
                  && $rawHadCleanTls
                  && isSet($RawSocketsProp->getValue(null)[$ConnCleanTls]) === false;

               // Unclosed TLS Connection (NO close() call!) frees its WeakMap entry automatically when loop releases handshake timer & GC runs (Test Proof #5)
               $TempDropLoop = new Select($Connections);
               $savedLoopDrop = TCP_Server_CLI::$Event;
               TCP_Server_CLI::$Event = $TempDropLoop;
               [$srvDrop] = $TcpPair(serverCtx: $sslCtx);
               $ConnDrop = new Connection($srvDrop, '127.0.0.1', 0, secure: true);
               $rawBeforeDrop = count($RawSocketsProp->getValue(null));
               $TempDropLoop->destroy();
               unset($ConnDrop, $TempDropLoop);
               gc_collect_cycles();
               $rawAfterDrop = count($RawSocketsProp->getValue(null));
               $rawDropCleaned = $rawAfterDrop < $rawBeforeDrop;
               @fclose($srvDrop);
               TCP_Server_CLI::$Event = $savedLoopDrop;

               // Partial TLS __construct() failure when arm() throws MUST NOT leak into $RawSockets (R2-D1)
               $savedLoopForArm = TCP_Server_CLI::$Event;
               $ThrowingLoop = new class ($Connections) extends Select {
                  public function defer (int|float $at, Closure $Handler): int
                  {
                     throw new RuntimeException('arm_boom');
                  }
               };
               TCP_Server_CLI::$Event = $ThrowingLoop;
               $rawBeforeThrow = count($RawSocketsProp->getValue(null));
               $pFail = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $armThrew = false;
               try {
                  new Connection($pFail[0], '127.0.0.1', 0, secure: true);
               }
               catch (RuntimeException) {
                  $armThrew = true;
               }
               @fclose($pFail[0]);
               @fclose($pFail[1]);
               TCP_Server_CLI::$Event = $savedLoopForArm;
               $rawNoLeakOnArmThrow = $armThrew && count($RawSocketsProp->getValue(null)) === $rawBeforeThrow;

               // Connection::wipe() resets $RawSockets to null (Test Proof #5)
               $WipeRawSockets();
               $rawWipedNull = $RawSocketsProp->getValue(null) === null;

               yield new Assertion(
                  description: 'H-HSC-37: TLS keep-alive slow-read inspects without detaching and WeakMap $RawSockets enforces stream identity, unclosed GC cleanup, arm()-throw safety, and wipe()',
                  fallback: json_encode([
                     $cOk && $sOk, $inDrainingTls, $vt1 === 1 && $vt2 === 2,
                     $notDetachedAfterExamine, $rawIsWeakMap, $rawHasTls, $rawNoPlain,
                     $swappedGaugeSafe, $rawClearedOnClose, $rawDropCleaned, $rawNoLeakOnArmThrow, $rawWipedNull,
                  ])
               )
                  ->expect([
                     $cOk && $sOk && $inDrainingTls && $metaTls[2] >= 4_096 && $vt1 === 1 && $vt2 === 2 && $notDetachedAfterExamine,
                     $rawIsWeakMap && $rawHasTls && $rawNoPlain && $swappedGaugeSafe,
                     $rawClearedOnClose && $rawDropCleaned && $rawNoLeakOnArmThrow && $rawWipedNull,
                  ])
                  ->to->be([true, true, true])
                  ->assert();
            }
         }

         // @@ C) Deferred $Writing: 3-state stall(), pressured sweep, FIFO rotation past RECLAIM_SCAN (130 front writers),
         //       defer()/drain()/queue() rescue() & re-entrancy guards, resume() idle/lingering/status guard, $deferred owedResponses (writing+flush), terminal guard
         [$srvW1] = $TcpPair();
         [$srvW2] = $TcpPair();
         $ConnW1 = new Connection($srvW1, '127.0.0.1', 0, secure: false);
         $ConnW2 = new Connection($srvW2, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnW1;
         $Conns[] = $ConnW2;

         $Defer($ConnW1, $srvW1, str_repeat('A', 65_536));
         $Defer($ConnW2, $srvW2, str_repeat('B', 65_536));
         $bothWriting = isSet($WritingProp->getValue()[spl_object_id($ConnW1)])
            && isSet($WritingProp->getValue()[spl_object_id($ConnW2)]);

         $AgePending($ConnW1, 2, 1_020_000_000);
         $stallTieSpared = $Stall($ConnW1, time(), (int) hrtime(true), 2) === 0;
         $AgePending($ConnW1, 2, 2_000_000_000);
         $stallTieEvict = $Stall($ConnW1, time(), (int) hrtime(true), 2) === 1;

         $savedBuf = $ConnW1->pendingBuffer;
         $ConnW1->pendingBuffer = '';
         $midDrainKept = $Stall($ConnW1, time(), (int) hrtime(true), 2) === 0;
         $ConnW1->pendingBuffer = $savedBuf;

         $AgePending($ConnW1, 4);
         Connections::sweep();
         $w1SparedUnpressured = $ConnW1->status === Connections::STATUS_ESTABLISHED;

         $MemPressuredProp->setValue(null, true);
         $PressuredProp->setValue(null, true);
         TCP_Server_CLI::$pendingBytes = 40 * 1024 * 1024;
         Connections::sweep();
         $w1ReapedPressured = $ConnW1->status > Connections::STATUS_ESTABLISHED
            && isSet($WritingProp->getValue()[spl_object_id($ConnW1)]) === false
            && $ConnW2->status === Connections::STATUS_ESTABLISHED;
         TCP_Server_CLI::$pendingBytes = 0;
         $MemPressuredProp->setValue(null, false);
         $PressuredProp->setValue(null, false);
         $Evaluate();
         $ConnW2->close();

         // Per-connection $maxPendingBytes refusal MUST NOT call relieve() on innocent unpressured writers
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         TCP_Server_CLI::$maxPendingBytes = 1024 * 1024;
         $innocents = [];
         $innocentPeers = [];
         for ($i = 0; $i < 4; $i++) {
            $p = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $innocentPeers[] = $p[1];
            $C = new Connection($p[0], '127.0.0.1', 0, secure: false);
            $Defer($C, $p[0], str_repeat('I', 65_536));
            $AgePending($C, 4);
            $innocents[] = $C;
         }
         $pBig = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnBig = new Connection($pBig[0], '127.0.0.1', 0, secure: false);
         $perConnRefused = $Defer($ConnBig, $pBig[0], str_repeat('X', 2 * 1024 * 1024)) === false;
         $innocentsAlive = true;
         foreach ($innocents as $C) {
            if ($C->status !== Connections::STATUS_ESTABLISHED) {
               $innocentsAlive = false;
            }
            $C->close();
         }
         foreach ($innocentPeers as $ps) {
            @fclose($ps);
         }
         $ConnBig->close();
         @fclose($pBig[1]);

         // FIFO rotation past RECLAIM_SCAN (130 fresh front writers ahead of $ConnSquat -> call 1 rotates & returns false, call 2 evicts & returns true; Test Proof #4)
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         TCP_Server_CLI::$maxPendingBytes = 16 * 1024 * 1024;
         $front130 = [];
         $frontPeers = [];
         for ($i = 0; $i < 130; $i++) {
            $p = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $frontPeers[] = $p[1];
            $C = new Connection($p[0], '127.0.0.1', 0, secure: false);
            $Defer($C, $p[0], str_repeat('F', 4_096));
            $front130[] = $C;
         }
         $pSq = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnSquat = new Connection($pSq[0], '127.0.0.1', 0, secure: false);
         $Defer($ConnSquat, $pSq[0], str_repeat('Q', 65_536));
         $AgePending($ConnSquat, 5);

         $headBefore = array_key_first($WritingProp->getValue());
         $rotCall1 = $Relieve($front130[0]); // scans 128 -> rotates 0..127 to tail -> false
         $headAfter1 = array_key_first($WritingProp->getValue());
         $rotCall2 = $Relieve($front130[0]); // reaches index 130 ($ConnSquat) -> evicts -> true!
         $fifoRotatedPast128 = $rotCall1 === false
            && $headAfter1 !== $headBefore
            && $rotCall2 === true
            && $ConnSquat->status > Connections::STATUS_ESTABLISHED;
         foreach ($front130 as $C) {
            $C->close();
         }
         foreach ($frontPeers as $ps) {
            @fclose($ps);
         }
         @fclose($pSq[1]);

         // Positive Packages::rescue() paths for defer(), drain() coalescing, AND queue() (Test Proof #3)
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 250_000;
         TCP_Server_CLI::$maxPendingBytes = 250_000;
         $pPos1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pPos2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnPosSq1 = new Connection($pPos1[0], '127.0.0.1', 0, secure: false);
         $ConnPosAct = new Connection($pPos2[0], '127.0.0.1', 0, secure: false);
         stream_set_blocking($pPos2[0], false);
         $fillPos = str_repeat('P', 65_536);
         while (@fwrite($pPos2[0], $fillPos) > 0) {}
         $Defer($ConnPosSq1, $pPos1[0], str_repeat('S', 180_000));
         $AgePending($ConnPosSq1, 5);
         $rescueDeferOk = $Defer($ConnPosAct, $pPos2[0], str_repeat('D', 100_000)) === true
            && $ConnPosSq1->status > Connections::STATUS_ESTABLISHED;
         $ConnPosAct->close();
         @fclose($pPos1[1]);
         @fclose($pPos2[1]);

         Buffers::reset();
         $pCo1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pCo2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnCoSq = new Connection($pCo1[0], '127.0.0.1', 0, secure: false);
         $ConnCoAct = new Connection($pCo2[0], '127.0.0.1', 0, secure: false);
         stream_set_blocking($pCo2[0], false);
         while (@fwrite($pCo2[0], $fillPos) > 0) {}
         $Defer($ConnCoSq, $pCo1[0], str_repeat('S', 160_000));
         $AgePending($ConnCoSq, 5);
         $Defer($ConnCoAct, $pCo2[0], str_repeat('1', 20_000));
         $rescueCoalesceOk = $ConnCoAct->writing($pCo2[0], null, str_repeat('2', 100_000)) === true
            && $ConnCoSq->status > Connections::STATUS_ESTABLISHED;
         $ConnCoAct->close();
         @fclose($pCo1[1]);
         @fclose($pCo2[1]);

         Buffers::reset();
         $pQu1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pQu2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnQuSq = new Connection($pQu1[0], '127.0.0.1', 0, secure: false);
         $ConnQuAct = new Connection($pQu2[0], '127.0.0.1', 0, secure: false);
         stream_set_blocking($pQu2[0], false);
         while (@fwrite($pQu2[0], $fillPos) > 0) {}
         $Defer($ConnQuSq, $pQu1[0], str_repeat('S', 160_000));
         $AgePending($ConnQuSq, 5);
         $Defer($ConnQuAct, $pQu2[0], str_repeat('1', 20_000));
         $ConnQuAct->pendingResponses[] = ['buffer' => 'Q1|', 'uploads' => []];
         $rescueQueueOk = $ConnQuAct->writing($pQu2[0], null, str_repeat('2', 100_000)) === true
            && $ConnQuSq->status > Connections::STATUS_ESTABLISHED;
         $ConnQuAct->close();
         @fclose($pQu1[1]);
         @fclose($pQu2[1]);

         // Re-entrancy IMMEDIATE refusal in defer() (pure writing() ONLY — proves $relieving tripwire blocks wire splice BEFORE abort()!; Concurrency #1, Test Proof #3)
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 400_000;
         TCP_Server_CLI::$maxPendingBytes = 400_000;
         $pA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($pB[1], false);
         $ConnA = new Connection($pA[0], '127.0.0.1', 0, secure: false);
         $ConnB = new Connection($pB[0], '127.0.0.1', 0, secure: false);
         $Defer($ConnA, $pA[0], str_repeat('A', 220_000));
         $AgePending($ConnA, 5);
         $deferOwnerRan = false;
         $reentrantWriteRet = true;
         Ownership::attach($ConnA, new class ($ConnB, $pB[0], $deferOwnerRan, $reentrantWriteRet) implements Disconnecting {
            // * Data
            private Connection $Target;
            /** @var resource */
            private $Sock;
            private bool $ran;
            private bool $ret;
            /** @param resource $Sock */
            public function __construct (Connection $Target, $Sock, bool &$ran, bool &$ret)
            {
               $this->Target = $Target;
               $this->Sock = $Sock;
               $this->ran = &$ran;
               $this->ret = &$ret;
            }
            public function disconnect (): void
            {
               $this->ran = true;
               // Pure writing() (NO finish()!) must be REFUSED immediately (return false, 0 spliced bytes on wire!)
               $this->ret = $this->Target->writing($this->Sock, null, '<<SPLICED>>');
            }
         });
         $deferRet = $Defer($ConnB, $pB[0], str_repeat('B', 220_000));
         $splicedBytes = (string) @fread($pB[1], 64);
         $deferReentrantBlocked = $deferRet === false
            && $deferOwnerRan === true
            && $ConnA->status > Connections::STATUS_ESTABLISHED
            && $reentrantWriteRet === false
            && $splicedBytes === ''
            && $RelievingProp->getValue(null) === [];
         $ConnB->close();
         @fclose($pA[1]);
         @fclose($pB[1]);

         // queue() AND drain() coalescing wire-order re-entrancy refusal (Concurrency #1 & #3, Test Proof #3)
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 250_000;
         TCP_Server_CLI::$maxPendingBytes = 250_000;
         $pQA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pQB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnQA = new Connection($pQA[0], '127.0.0.1', 0, secure: false);
         $ConnQB = new Connection($pQB[0], '127.0.0.1', 0, secure: false);
         stream_set_blocking($pQA[0], false);
         $fill = str_repeat('F', 65_536);
         while (@fwrite($pQA[0], $fill) > 0) {}
         $Defer($ConnQB, $pQB[0], str_repeat('S', 180_000));
         $AgePending($ConnQB, 5);
         $Defer($ConnQA, $pQA[0], str_repeat('1', 20_000));
         $ConnQA->pendingResponses[] = ['buffer' => 'RESP1B|', 'uploads' => []];
         $queueOwnerRan = false;
         $queueInnerRet = true;
         Ownership::attach($ConnQB, new class ($ConnQA, $pQA[0], $queueOwnerRan, $queueInnerRet) implements Disconnecting {
            // * Data
            private Connection $Target;
            /** @var resource */
            private $Sock;
            private bool $ran;
            private bool $ret;
            /** @param resource $Sock */
            public function __construct (Connection $Target, $Sock, bool &$ran, bool &$ret)
            {
               $this->Target = $Target;
               $this->Sock = $Sock;
               $this->ran = &$ran;
               $this->ret = &$ret;
            }
            public function disconnect (): void
            {
               $this->ran = true;
               $this->ret = $this->Target->writing($this->Sock, null, 'RESP3|');
            }
         });
         $queueReentrantBlocked = $ConnQA->writing($pQA[0], null, 'RESP2|' . str_repeat('2', 100_000)) === false
            && $queueOwnerRan === true
            && $ConnQB->status > Connections::STATUS_ESTABLISHED
            && $queueInnerRet === false
            && $RelievingProp->getValue(null) === [];
         $ConnQA->close();
         $ConnQB->close();
         @fclose($pQA[1]);
         @fclose($pQB[1]);

         // drain() coalescing re-entrancy refusal (Packages.php:1706, Test Proof #3)
         Buffers::reset();
         $pCA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pCB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnCA = new Connection($pCA[0], '127.0.0.1', 0, secure: false);
         $ConnCB = new Connection($pCB[0], '127.0.0.1', 0, secure: false);
         stream_set_blocking($pCA[0], false);
         while (@fwrite($pCA[0], $fill) > 0) {}
         $Defer($ConnCB, $pCB[0], str_repeat('S', 180_000));
         $AgePending($ConnCB, 5);
         $Defer($ConnCA, $pCA[0], str_repeat('1', 20_000));
         $coalOwnerRan = false;
         $coalInnerRet = true;
         Ownership::attach($ConnCB, new class ($ConnCA, $pCA[0], $coalOwnerRan, $coalInnerRet) implements Disconnecting {
            // * Data
            private Connection $Target;
            /** @var resource */
            private $Sock;
            private bool $ran;
            private bool $ret;
            /** @param resource $Sock */
            public function __construct (Connection $Target, $Sock, bool &$ran, bool &$ret)
            {
               $this->Target = $Target;
               $this->Sock = $Sock;
               $this->ran = &$ran;
               $this->ret = &$ret;
            }
            public function disconnect (): void
            {
               $this->ran = true;
               $this->ret = $this->Target->writing($this->Sock, null, 'RESP3|');
            }
         });
         $coalesceReentrantBlocked = $ConnCA->writing($pCA[0], null, 'RESP2|' . str_repeat('2', 100_000)) === false
            && $coalOwnerRan === true
            && $ConnCB->status > Connections::STATUS_ESTABLISHED
            && $coalInnerRet === false
            && $RelievingProp->getValue(null) === [];
         $ConnCA->close();
         $ConnCB->close();
         @fclose($pCA[1]);
         @fclose($pCB[1]);

         // Non-vacuous re-entrancy guard matrix covering ALL Packages::$relieving entry points (idle/write/flush/defer/queue/transmit/pump/uploading/upload/reject/finish/reading/linger/close) (R5 TP #1, Correctness #3)
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 400_000;
         TCP_Server_CLI::$maxPendingBytes = 400_000;
         $pMA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pMB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($pMB[0], false);
         stream_set_blocking($pMB[1], false);
         $ConnMA = new Connection($pMA[0], '127.0.0.1', 0, secure: false);
         $ConnMB = new Connection($pMB[0], '127.0.0.1', 0, secure: false);
         $Defer($ConnMA, $pMA[0], str_repeat('M', 220_000));
         $AgePending($ConnMA, 5);
         $matrixResults = [];
         $tmpH = fopen('php://memory', 'r+');
         fwrite($tmpH, str_repeat('U', 2_048));
         rewind($tmpH);
         $SpyEncoder = new class implements Encoder {
            // * Metadata
            public static int $calls = 0;
            public static function encode (Server_Packages $Package, null|int &$length): string
            {
               self::$calls++;

               return 'ENCODED';
            }
         };
         $SpyEncoder::$calls = 0;
         $ConnMB->Encoder = $SpyEncoder;
         $matrixIdleBefore = $IsIdlePkg($ConnMB) === true;
         Ownership::attach($ConnMA, new class (
            $ConnMB,
            $pMB[0],
            $pMB[1],
            $tmpH,
            $SpyEncoder,
            $IsIdlePkg,
            $FlushPkg,
            $Defer,
            $QueuePkg,
            $TransmitPkg,
            $PumpPkg,
            $LingerPkg,
            $GatheredProp,
            $GatheredCountProp,
            $CloseAfterDrainProp,
            $RelievingProp,
            $TruncatedProp,
            $matrixResults
         ) implements Disconnecting {
            // * Data
            private Connection $Target;
            /** @var resource */
            private $Sock;
            /** @var resource */
            private $Peer;
            /** @var resource */
            private $Handler;
            private Encoder $SpyEncoder;
            private Closure $IsIdle;
            private Closure $Flush;
            private Closure $Defer;
            private Closure $Queue;
            private Closure $Transmit;
            private Closure $Pump;
            private Closure $Linger;
            private ReflectionProperty $GatheredProp;
            private ReflectionProperty $GatheredCountProp;
            private ReflectionProperty $CloseAfterDrainProp;
            private ReflectionProperty $RelievingProp;
            private ReflectionProperty $TruncatedProp;
            /** @var array<string, bool> */
            private array $results;
            /** @param resource $Sock @param resource $Peer @param resource $Handler @param array<string, bool> $results */
            public function __construct (
               Connection $Target,
               $Sock,
               $Peer,
               $Handler,
               Encoder $SpyEncoder,
               Closure $IsIdle,
               Closure $Flush,
               Closure $Defer,
               Closure $Queue,
               Closure $Transmit,
               Closure $Pump,
               Closure $Linger,
               ReflectionProperty $GatheredProp,
               ReflectionProperty $GatheredCountProp,
               ReflectionProperty $CloseAfterDrainProp,
               ReflectionProperty $RelievingProp,
               ReflectionProperty $TruncatedProp,
               array &$results
            )
            {
               $this->Target = $Target;
               $this->Sock = $Sock;
               $this->Peer = $Peer;
               $this->Handler = $Handler;
               $this->SpyEncoder = $SpyEncoder;
               $this->IsIdle = $IsIdle;
               $this->Flush = $Flush;
               $this->Defer = $Defer;
               $this->Queue = $Queue;
               $this->Transmit = $Transmit;
               $this->Pump = $Pump;
               $this->Linger = $Linger;
               $this->GatheredProp = $GatheredProp;
               $this->GatheredCountProp = $GatheredCountProp;
               $this->CloseAfterDrainProp = $CloseAfterDrainProp;
               $this->RelievingProp = $RelievingProp;
               $this->TruncatedProp = $TruncatedProp;
               $this->results = &$results;
            }
            private function consume (int $oid): bool
            {
               $map = $this->RelievingProp->getValue(null);
               $tripped = ($map[$oid] ?? false) === true;
               $map[$oid] = false;
               $this->RelievingProp->setValue(null, $map);

               return $tripped;
            }
            public function disconnect (): void
            {
               $S = $this->Sock;
               $H = $this->Handler;
               $oid = spl_object_id($this->Target);

               // (0) $relievingActive MUST be true inside active rescue() (TP-1)
               $this->results['activeInside'] = (new ReflectionProperty(Packages::class, 'relievingActive'))->getValue(null) === true;

               // (1) $idle hook MUST return false while relieving even with zero pending/gathered/uploading state
               $this->results['idle'] = ($this->IsIdle)($this->Target) === false;

               // (2) write() MUST NOT invoke primed spy Encoder
               $wRet = $this->Target->write($S);
               $this->results['write'] = $wRet === false
                  && $this->SpyEncoder::$calls === 0
                  && $this->consume($oid);

               // (3) flush() MUST preserve primed $gathered buffer without writing
               $this->GatheredProp->setValue($this->Target, 'GATHERED');
               $this->GatheredCountProp->setValue($this->Target, 1);
               $fRet = ($this->Flush)($this->Target, $S);
               $this->results['flush'] = $fRet === false
                  && $this->GatheredProp->getValue($this->Target) === 'GATHERED'
                  && $this->consume($oid);
               $this->GatheredProp->setValue($this->Target, '');
               $this->GatheredCountProp->setValue($this->Target, 0);

               // (4) defer() & (5) queue()
               $this->results['defer'] = ($this->Defer)($this->Target, $S, 'X') === false
                  && $this->Target->pendingBuffer === ''
                  && $this->consume($oid);
               $this->results['queue'] = ($this->Queue)($this->Target, $S, 'X') === false
                  && $this->consume($oid);

               // (6) transmit() MUST zero caller-supplied $written on relieving refusal (R5 Correctness #3)
               $txWritten = 99;
               $txRet = ($this->Transmit)($this->Target, $S, 'TRANSMIT', $txWritten);
               $this->results['transmit'] = $txRet === false
                  && $txWritten === 0
                  && $this->consume($oid);

               // (7) pump() MUST return failure without reading rewound 2048 B $tmpH
               $pumpRes = ($this->Pump)($this->Target, $S, $H, 1024, 1024);
               $this->results['pump'] = $pumpRes === ['written' => 0, 'read' => 0, 'success' => false, 'deferred' => false]
                  && ftell($H) === 0
                  && $this->consume($oid);

               // (8) uploading() MUST NOT touch non-empty primed $uploading queue or abort connection
               $this->Target->uploading = [['file' => __FILE__, 'parts' => [['offset' => 0, 'length' => 16]], 'pads' => []]];
               $upRet = $this->Target->uploading($S);
               $this->results['uploading'] = $upRet === 0
                  && $this->Target->uploading !== []
                  && $this->Target->status === Connections::STATUS_ESTABLISHED
                  && $this->consume($oid);
               $this->Target->uploading = [];

               // (9) upload() MUST NOT read rewound 2048 B $tmpH or abort connection
               $uRet = $this->Target->upload($S, $H, 1024, 1024);
               $this->results['upload'] = $uRet === 0
                  && ftell($H) === 0
                  && $this->Target->status === Connections::STATUS_ESTABLISHED
                  && $this->consume($oid);

               // (10) reject() MUST NOT set $rejected
               $this->Target->reject('HTTP/1.1 400 Bad Request');
               $this->results['reject'] = $this->Target->rejected === false
                  && $this->consume($oid);

               // (11) finish() MUST NOT linger OR set $closeAfterDrain = true
               $this->Target->finish();
               $this->results['finish'] = $this->Target->lingering === 0
                  && $this->CloseAfterDrainProp->getValue($this->Target) === false
                  && $this->consume($oid);

               // (12) reading() MUST NOT consume primed unread bytes waiting on $S
               @fwrite($this->Peer, 'PING');
               $rRet = $this->Target->reading($S);
               $unread = (string) @fread($S, 16);
               $this->results['reading'] = $rRet === false
                  && $unread === 'PING'
                  && $this->consume($oid);

               // (13) linger() MUST NOT start lingering
               ($this->Linger)($this->Target);
               $this->results['linger'] = $this->Target->lingering === 0
                  && $this->consume($oid);

               // (14) Re-entrant close() during rescue() MUST mark $truncated = true before Ownership::close() runs (Concurrency #1)!
               //      Leave $relieving[$oid] === true so rescue() observes the mutation and returns false.
               $this->Target->close();
               $this->results['truncatedOnClose'] = $this->TruncatedProp->getValue($this->Target) === true
                  && (($this->RelievingProp->getValue(null)[$oid] ?? false) === true);
            }
         });
         $matrixDeferRet = $Defer($ConnMB, $pMB[0], str_repeat('B', 220_000));
         $matrixWire = (string) @fread($pMB[1], 64);
         $rescueMatrixOk = $matrixIdleBefore
            && $matrixDeferRet === false
            && $matrixWire === ''
            && $RelievingProp->getValue(null) === []
            && $RelievingActiveProp->getValue(null) === false
            && $matrixResults === [
               'activeInside' => true,
               'idle' => true,
               'write' => true,
               'flush' => true,
               'defer' => true,
               'queue' => true,
               'transmit' => true,
               'pump' => true,
               'uploading' => true,
               'upload' => true,
               'reject' => true,
               'finish' => true,
               'reading' => true,
               'linger' => true,
               'truncatedOnClose' => true,
            ];
         if (is_resource($tmpH)) {
            @fclose($tmpH);
         }
         $ConnMB->close();
         @fclose($pMA[1]);
         @fclose($pMB[1]);

         // TP-1 + SEC-5/CL-2: Nested rescue() keeps $relievingActive === true for outer A after inner B exits,
         // AND unrelated HTTP/2 Resuming Connection C draining < 4 KiB during A's rescue() STILL calls resume()!
         Buffers::reset();
         (new ReflectionProperty(Connections::class, 'stalledExhaustedAt'))->setValue(null, 0);
         TCP_Server_CLI::$maxWorkerPendingBytes = 400_000;
         TCP_Server_CLI::$maxPendingBytes = 400_000;
         $pNestV1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pNestV2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pNestA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pNestB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         [$srvNestC] = $TcpPair();
         $ConnNestV1 = new Connection($pNestV1[0], '127.0.0.1', 0, secure: false);
         $ConnNestV2 = new Connection($pNestV2[0], '127.0.0.1', 0, secure: false);
         $ConnNestA = new Connection($pNestA[0], '127.0.0.1', 0, secure: false);
         $ConnNestB = new Connection($pNestB[0], '127.0.0.1', 0, secure: false);
         $ConnNestC = new Connection($srvNestC, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnNestC;
         $Defer($ConnNestC, $srvNestC, 'TINY_C');
         $nestCResumed = 0;
         $ConnNestC->decoded = new class ($nestCResumed) implements Resuming {
            // * Data
            private int $count;
            public function __construct (int &$count)
            {
               $this->count = &$count;
            }
            public function resume (): void
            {
               $this->count++;
            }
         };
         $Defer($ConnNestV1, $pNestV1[0], str_repeat('1', 220_000));
         $Defer($ConnNestV2, $pNestV2[0], str_repeat('2', 150_000));
         $AgePending($ConnNestV1, 5);
         $AgePending($ConnNestV2, 5);
         $nestedActiveAfterInner = false;
         $nestedOuterStillBlocked = false;
         Ownership::attach($ConnNestV1, new class (
            $ConnNestA,
            $pNestA[0],
            $ConnNestB,
            $pNestB[0],
            $ConnNestC,
            $srvNestC,
            $Defer,
            $RelievingActiveProp,
            $nestedActiveAfterInner,
            $nestedOuterStillBlocked
         ) implements Disconnecting {
            // * Data
            private Connection $ConnA;
            /** @var resource */
            private $SockA;
            private Connection $ConnB;
            /** @var resource */
            private $SockB;
            private Connection $ConnC;
            /** @var resource */
            private $SockC;
            private Closure $Defer;
            private ReflectionProperty $ActiveProp;
            private bool $activeAfterInner;
            private bool $outerStillBlocked;
            /** @param resource $SockA @param resource $SockB @param resource $SockC */
            public function __construct (
               Connection $ConnA,
               $SockA,
               Connection $ConnB,
               $SockB,
               Connection $ConnC,
               $SockC,
               Closure $Defer,
               ReflectionProperty $ActiveProp,
               bool &$activeAfterInner,
               bool &$outerStillBlocked
            )
            {
               $this->ConnA = $ConnA;
               $this->SockA = $SockA;
               $this->ConnB = $ConnB;
               $this->SockB = $SockB;
               $this->ConnC = $ConnC;
               $this->SockC = $SockC;
               $this->Defer = $Defer;
               $this->ActiveProp = $ActiveProp;
               $this->activeAfterInner = &$activeAfterInner;
               $this->outerStillBlocked = &$outerStillBlocked;
            }
            public function disconnect (): void
            {
               // Unrelated HTTP/2 Connection C draining < 4 KiB during A's rescue() MUST still resume() (SEC-5/CL-2)!
               $this->ConnC->writing($this->SockC, null, '');
               // Trigger inner rescue() on sibling B (evicts V2), then verify $relievingActive stays true for outer A!
               ($this->Defer)($this->ConnB, $this->SockB, str_repeat('B', 280_000));
               $this->activeAfterInner = $this->ActiveProp->getValue(null) === true;
               $this->outerStillBlocked = $this->ConnA->writing($this->SockA, null, 'BLOCKED') === false;
            }
         });
         $Defer($ConnNestA, $pNestA[0], str_repeat('A', 220_000));
         $nestedRescueOk = $nestedActiveAfterInner
            && $nestedOuterStillBlocked
            && $nestCResumed === 1
            && $RelievingActiveProp->getValue(null) === false
            && $RelievingProp->getValue(null) === [];
         $ConnNestA->close();
         $ConnNestB->close();
         $ConnNestC->close();
         @fclose($pNestV1[1]);
         @fclose($pNestV2[1]);
         @fclose($pNestA[1]);
         @fclose($pNestB[1]);
         $rescueMatrixOk = $rescueMatrixOk && $nestedRescueOk;

         // CC-5: Standalone unadmitted Connection in $Writing holding >= 50% worker budget clears $memoryPressured/$pressured on a SINGLE sweep()!
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 200_000;
         TCP_Server_CLI::$maxPendingBytes = 200_000;
         $DrainingProp->setValue(null, []);
         $DrainPressuredProp->setValue(null, false);
         $pStand = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnStand = new Connection($pStand[0], '127.0.0.1', 0, secure: false);
         $Defer($ConnStand, $pStand[0], str_repeat('M', 120_000));
         $standWasPressured = $MemPressuredProp->getValue() === true && $PressuredProp->getValue() === true;
         $AgePending($ConnStand, 5);
         Connections::sweep();
         $standClearedOnSingleSweep = $standWasPressured
            && $ConnStand->status > Connections::STATUS_ESTABLISHED
            && $MemPressuredProp->getValue() === false
            && $PressuredProp->getValue() === false;
         @fclose($pStand[1]);
         $rescueMatrixOk = $rescueMatrixOk && $standClearedOnSingleSweep;

         TCP_Server_CLI::$maxWorkerPendingBytes = 64 * 1024 * 1024;
         TCP_Server_CLI::$maxPendingBytes = 16 * 1024 * 1024;
         Buffers::reset();

         // C6: drain() -> $Draining handoff, negative resume() guard (re-entrant finish()/linger() via monitor()),
         //     AND $deferred owedResponses guard in writing() & flush() (Test Proof #3, Concurrency #5 & #8)
         [$srvDr] = $TcpPair();
         $ConnDr = new Connection($srvDr, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnDr;
         $Defer($ConnDr, $srvDr, str_repeat('D', 49_152));
         $resumedCount = 0;
         $ConnDr->decoded = new class ($resumedCount) implements Resuming {
            private int $count;
            public function __construct (int &$count)
            {
               $this->count = &$count;
            }
            public function resume (): void
            {
               $this->count++;
            }
         };
         $ConnDr->writing($srvDr, null, '');
         $drainHandedOff = isSet($WritingProp->getValue()[spl_object_id($ConnDr)]) === false
            && isSet($DrainingProp->getValue()[spl_object_id($ConnDr)])
            && $resumedCount === 1;

         // SEC-1 / CC-1: Active $Draining socket (Path A) and large-write socket (Path B) deferring < 4 KiB tail
         // MUST preserve $drainingAt <= $writtenTotal and re-enroll in $Draining on drain() (no SO_SNDBUF escape)!
         [$srvEscA] = $TcpPair();
         $ConnEscA = new Connection($srvEscA, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnEscA;
         $ConnEscA->writing($srvEscA, null, str_repeat('E', 49_152));
         $escAId = spl_object_id($ConnEscA);
         $escAWasDraining = isSet($DrainingProp->getValue()[$escAId])
            && $DrainingAtProp->getValue($ConnEscA) === PHP_INT_MAX;
         $Defer($ConnEscA, $srvEscA, str_repeat('t', 100));
         $escAMarkPreserved = $DrainingAtProp->getValue($ConnEscA) === $GetWrittenTotal($ConnEscA);
         $ConnEscA->writing($srvEscA, null, '');
         $escAReenrolled = $escAWasDraining
            && $escAMarkPreserved
            && isSet($WritingProp->getValue()[$escAId]) === false
            && isSet($DrainingProp->getValue()[$escAId]) === true;
         $ConnEscA->close();

         [$srvEscB] = $TcpPair();
         $ConnEscB = new Connection($srvEscB, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnEscB;
         $escBId = spl_object_id($ConnEscB);
         $ConnEscB->writing($srvEscB, null, str_repeat('L', 16_384)); // >= 4 KiB ($largeWrite=true), < 32 KiB
         $Defer($ConnEscB, $srvEscB, str_repeat('s', 200));
         // TP-R8-4: defer() MUST lower $drainingAt to $writtenTotal immediately on $largeWrite (kills deleting `|| $this->largeWrite`)!
         $escBMarkLowered = $DrainingAtProp->getValue($ConnEscB) === $GetWrittenTotal($ConnEscB);
         $ConnEscB->writing($srvEscB, null, '');
         $escBEnrolled = $escBMarkLowered
            && isSet($WritingProp->getValue()[$escBId]) === false
            && isSet($DrainingProp->getValue()[$escBId]) === true;
         $ConnEscB->close();

         // TP-R8-4: fresh socket ($writtenTotal = 0, $drainingAt = 32_768) deferring 6 KiB, draining 5 KiB (latches $largeWrite=true)
         // then draining a < 4 KiB tail (1 KiB, $writtenTotal < 32_768) MUST still enroll via `($wasPending && $this->largeWrite)`!
         [$srvEscC] = $TcpPair();
         $ConnEscC = new Connection($srvEscC, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnEscC;
         $escCId = spl_object_id($ConnEscC);
         $LargeWriteProp = new ReflectionProperty(Packages::class, 'largeWrite');
         $Defer($ConnEscC, $srvEscC, str_repeat('c', 1_024));
         // Simulate step-1 drain having written >= 4_096 B ($largeWrite = true) while $drainingAt stays 32_768 (> $writtenTotal)
         $LargeWriteProp->setValue($ConnEscC, true);
         $DrainingAtProp->setValue($ConnEscC, 32_768);
         $ConnEscC->writing($srvEscC, null, '');
         $escCEnrolled = $GetWrittenTotal($ConnEscC) < 32_768
            && isSet($WritingProp->getValue()[$escCId]) === false
            && isSet($DrainingProp->getValue()[$escCId]) === true;
         $ConnEscC->close();

         // SEC-R8-3: oscillating $Writing <-> $Draining with < 16 KiB drain MUST preserve $pendingSince, $pendingSinceNS, and $writeDeadlineNS!
         $PendingSinceProp = new ReflectionProperty(Packages::class, 'pendingSince');
         $PendingSinceNSProp = new ReflectionProperty(Packages::class, 'pendingSinceNS');
         $PendingProgressProp = new ReflectionProperty(Packages::class, 'pendingProgress');
         $WriteDeadlineNSProp = new ReflectionProperty(Packages::class, 'writeDeadlineNS');
         [$srvOsc] = $TcpPair();
         $ConnOsc = new Connection($srvOsc, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnOsc;
         $oscId = spl_object_id($ConnOsc);
         $ConnOsc->writing($srvOsc, null, str_repeat('O', 16_384));
         $Defer($ConnOsc, $srvOsc, str_repeat('o', 200));
         $oldSinceOsc = time() - 3;
         $oldSinceNSOsc = (int) hrtime(true) - 3_000_000_000;
         $oldDeadlineOsc = (int) hrtime(true) + 10_000_000_000;
         $PendingSinceProp->setValue($ConnOsc, $oldSinceOsc);
         $PendingSinceNSProp->setValue($ConnOsc, $oldSinceNSOsc);
         $WriteDeadlineNSProp->setValue($ConnOsc, $oldDeadlineOsc);
         $ConnOsc->writing($srvOsc, null, ''); // drains 200 B (< 16 KiB) -> carries clock & deadline into $Draining!
         $oscCarriedInDraining = isSet($DrainingProp->getValue()[$oscId]) === true
            && ($DrainingMetaProp->getValue()[$oscId][0] ?? 0) === $oldSinceOsc
            && ($DrainingMetaProp->getValue()[$oscId][4] ?? 0) === $oldDeadlineOsc;
         $Defer($ConnOsc, $srvOsc, str_repeat('p', 200)); // immediate re-defer (< 16 KiB progress) -> MUST preserve old clock & deadline!
         $oscPreservedBackInWriting = $oscCarriedInDraining
            && $PendingSinceProp->getValue($ConnOsc) === $oldSinceOsc
            && $PendingSinceNSProp->getValue($ConnOsc) === $oldSinceNSOsc
            && $WriteDeadlineNSProp->getValue($ConnOsc) === $oldDeadlineOsc
            && $PendingProgressProp->getValue($ConnOsc) === 200;
         // Conversely, draining >= 16 KiB in a single drain() OR across advance() quanta MUST NOT chain stale $writeDeadlineNS onto subsequent keep-alive responses (SEC-R9-1 / CC-R9-2 / TP-R9-7)!
         $ConnOsc->writing($srvOsc, null, '');
         // 20 KiB response hitting advance() past 16_384, finishing with a 2 KiB tail -> monotonic $pendingProgress >= 16_384 drops $carry!
         $Defer($ConnOsc, $srvOsc, str_repeat('M', 2_000));
         $oldDeadlineLong = (int) hrtime(true) + 5_000_000_000;
         $WriteDeadlineNSProp->setValue($ConnOsc, $oldDeadlineLong);
         $AdvanceOsc = Closure::bind(
            static function (Connection $C, int $bytes): void {
               $C->advance($bytes);
            },
            null,
            Packages::class
         );
         $AdvanceOsc($ConnOsc, 18_000); // crosses 16_384 quantum -> monotonic pendingProgress === 18_000
         $ConnOsc->writing($srvOsc, null, ''); // drains 2_000 B tail (< 16 KiB)
         $oscLongRespNoStaleDeadline = isSet($DrainingProp->getValue()[$oscId]) === true
            && ($DrainingMetaProp->getValue()[$oscId][4] ?? -1) === 0;
         $Defer($ConnOsc, $srvOsc, 'NEXT');
         $oscRefreshedOnQuantum = $oscLongRespNoStaleDeadline
            && $PendingSinceProp->getValue($ConnOsc) > $oldSinceOsc
            && $WriteDeadlineNSProp->getValue($ConnOsc) !== $oldDeadlineLong
            && $WriteDeadlineNSProp->getValue($ConnOsc) !== $oldDeadlineOsc;
         $ConnOsc->close();

         // TP-R9-1 + CC-R9-1 + CL-R9-2: verify Connection::examine() on carried 5-tuple $meta (WAN spared on first inline probe, 2s floor evicted, expired wall deadline evicted, sweep evicted, >= 16 KiB drain clears $meta[4] === 0) AND drain() returns false when monitor() severs!
         $examineCarryOk = true;
         if (PHP_OS_FAMILY === 'Linux' && extension_loaded('sockets') && defined('SO_MEMINFO')) {
            [$srvExC, $cliExC] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnExC = new Connection($srvExC, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnExC;
            $ConnExC->writing($srvExC, null, str_repeat('X', 307_200));
            $wExC = $GetWrittenTotal($ConnExC);
            $nowExC = time();
            $nsExC = (int) hrtime(true);
            // 1) CC-R9-1: 100 ms carried userspace $pendingSinceNS on first inline probe ($graceNS=50 ms) MUST spare WAN download (verdict=1, $meta[1] reset to $nowNS)!
            $mWan = [$nowExC, $nsExC - 100_000_000, -1, $wExC, $nsExC + 20_000_000_000];
            $vWan = $Examine($ConnExC, $mWan, $nowExC, $nsExC, 0, 50_000_000);
            // 2) 2.5 s carried stall in inline mode -> verdict=2!
            $mFloor = [$nowExC - 3, $nsExC - 2_500_000_000, -1, $wExC, $nsExC + 20_000_000_000];
            $vFloor = $Examine($ConnExC, $mFloor, $nowExC, $nsExC, 0, 50_000_000);
            // 3) Expired carried wall deadline ($meta[4] <= $nowNS) -> verdict=2!
            $mWall = [$nowExC, $nsExC - 10_000_000, -1, $wExC, $nsExC - 1_000_000];
            $vWall = $Examine($ConnExC, $mWall, $nowExC, $nsExC, 0, 50_000_000);
            // 4) Sweep mode ($stallSeconds=2) on 3 s carried epoch -> verdict=2!
            $mSw = [$nowExC - 3, $nsExC - 3_000_000_000, -1, $wExC, $nsExC + 20_000_000_000];
            $vSw = $Examine($ConnExC, $mSw, $nowExC, $nsExC, 2, 0);
            // 5) Draining >= 16 KiB on peer with carried $meta[4] > $nowNS clears $meta[4] === 0!
            $mClr = [$nowExC, $nsExC, $Gauge($ConnExC), $wExC, $nsExC + 20_000_000_000];
            $pulled = 0;
            for ($pi = 0; $pi < 60 && $pulled < 32_768; $pi++) {
               $ch = @fread($cliExC, 16_384);
               if (is_string($ch) && $ch !== '') {
                  $pulled += strlen($ch);
               }
               else {
                  usleep(1_000);
               }
            }
            usleep(10_000);
            $vClr = $Examine($ConnExC, $mClr, time(), (int) hrtime(true), 2, 0);
            $examineCarryOk = $vWan === 1 && $mWan[1] === $nsExC
               && $vFloor === 2
               && $vWall === 2
               && $vSw === 2
               && ($vClr === 0 || ($vClr === 1 && $mClr[4] === 0));
            $ConnExC->close();
         }

         // CL-R9-2: drain() returns false when monitor($carry) severs $Connection at > DRAINING_CAP!
         $drainSeverReturnsFalse = true;
         if (PHP_OS_FAMILY === 'Linux' && extension_loaded('sockets') && defined('SO_MEMINFO')) {
            [$srvSevD] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnSevD = new Connection($srvSevD, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnSevD;
            $ConnSevD->writing($srvSevD, null, str_repeat('Z', 307_200));
            $Defer($ConnSevD, $srvSevD, 't');
            $WriteDeadlineNSProp->setValue($ConnSevD, (int) hrtime(true) - 1_000_000);
            $savedSlCl = $SlowLingeringProp->getValue(null);
            $padCl = [];
            for ($k = 0; $k < 390; $k++) {
               $padCl[950_000 + $k] = $ConnSevD;
            }
            $SlowLingeringProp->setValue(null, $padCl);
            $drainRet = $ConnSevD->writing($srvSevD, null, '');
            $SlowLingeringProp->setValue(null, $savedSlCl);
            $drainSeverReturnsFalse = $drainRet === false && $ConnSevD->status > Connections::STATUS_ESTABLISHED;
            $ConnSevD->close();
         }
         $oscRefreshedOnQuantum = $oscRefreshedOnQuantum && $examineCarryOk && $drainSeverReturnsFalse;

         // Connection::examine() with pendingBuffer !== '' preserves $drainingAt === $writtenTotal (CC-1)
         [$srvExPend] = $TcpPair();
         $ConnExPend = new Connection($srvExPend, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnExPend;
         $ConnExPend->writing($srvExPend, null, str_repeat('P', 16_384));
         $Defer($ConnExPend, $srvExPend, 'PEND');
         $DrainingAtProp->setValue($ConnExPend, PHP_INT_MAX);
         $exMeta = [0, 0, -1, 0, 0];
         $exPendV = $Examine($ConnExPend, $exMeta, time(), (int) hrtime(true), 0, 50_000_000);
         $examinePendOk = $exPendV === 0
            && $DrainingAtProp->getValue($ConnExPend) === $GetWrittenTotal($ConnExPend);
         $ConnExPend->close();
         $drainHandedOff = $drainHandedOff
            && $escAReenrolled
            && $escBEnrolled
            && $escCEnrolled
            && $oscPreservedBackInWriting
            && $oscRefreshedOnQuantum
            && $examinePendOk;

         // Negative resume() guard: if resume() re-entrantly defers 1 response during flush() of 5 gathered responses,
         // $owedResponses MUST equal 1 (NOT 5 or 6; Concurrency #8 / Test Proof #3)!
         [$srvFl] = $TcpPair();
         $ConnFl = new Connection($srvFl, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnFl;
         $Defer($ConnFl, $srvFl, 'A');
         $ConnFl->decoded = new class ($ConnFl, $srvFl, $Defer) implements Resuming {
            // * Data
            private Connection $Conn;
            /** @var resource */
            private $Sock;
            private Closure $Defer;
            private bool $once = false;
            /** @param resource $Sock */
            public function __construct (Connection $Conn, $Sock, Closure $Defer)
            {
               $this->Conn = $Conn;
               $this->Sock = $Sock;
               $this->Defer = $Defer;
            }
            public function resume (): void
            {
               if ($this->once === false) {
                  $this->once = true;
                  ($this->Defer)($this->Conn, $this->Sock, 'RESUMED_DEFERRED');
               }
            }
         };
         $GatheredProp->setValue($ConnFl, 'G1|G2|G3|G4|G5');
         $GatheredCountProp->setValue($ConnFl, 5);
         $FlushPkg($ConnFl, $srvFl);
         // TP-1: assert BOTH owedResponses === 0 AND that resume() actually ran (non-vacuous)!
         $flushOwedExact = $OwedProp->getValue($ConnFl) === 0
            && $ConnFl->pendingBuffer === 'RESUMED_DEFERRED';
         $ConnFl->close();

         // Packages::writing($Socket, null, '') gathered-only drain $deferred guard (Test Proof #6, Packages.php:1341-1345)
         [$srvWrG] = $TcpPair();
         $ConnWrG = new Connection($srvWrG, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnWrG;
         $Defer($ConnWrG, $srvWrG, 'A');
         $ConnWrG->decoded = new class ($ConnWrG, $srvWrG, $Defer) implements Resuming {
            // * Data
            private Connection $Conn;
            /** @var resource */
            private $Sock;
            private Closure $Defer;
            private bool $once = false;
            /** @param resource $Sock */
            public function __construct (Connection $Conn, $Sock, Closure $Defer)
            {
               $this->Conn = $Conn;
               $this->Sock = $Sock;
               $this->Defer = $Defer;
            }
            public function resume (): void
            {
               if ($this->once === false) {
                  $this->once = true;
                  ($this->Defer)($this->Conn, $this->Sock, 'RESUMED_FROM_WRITING');
               }
            }
         };
         $GatheredProp->setValue($ConnWrG, 'W1|W2|W3');
         $GatheredCountProp->setValue($ConnWrG, 3);
         $ConnWrG->writing($srvWrG, null, '');
         // TP-1: assert BOTH owedResponses === 0 AND that resume() actually ran (non-vacuous)!
         $writingGatherOwedExact = $OwedProp->getValue($ConnWrG) === 0
            && $ConnWrG->pendingBuffer === 'RESUMED_FROM_WRITING';
         $ConnWrG->close();

         // Packages::flush() inlined fast-lane (complete + closeAfterDrain, TRUE partial write 0 < $sent < $available + $owedResponses, error abort; Test Proof #2 & #6)
         [$srvFast1, $cliFast1] = $TcpPair();
         $ConnFast1 = new Connection($srvFast1, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnFast1;
         $GatheredProp->setValue($ConnFast1, 'FAST_OK');
         $GatheredCountProp->setValue($ConnFast1, 2);
         $CloseAfterDrainProp->setValue($ConnFast1, true);
         $fastRet1 = $FlushPkg($ConnFast1, $srvFast1);
         $fastRead1 = '';
         for ($ri = 0; $ri < 50 && strlen($fastRead1) < 7; $ri++) {
            $chunk = @fread($cliFast1, 16);
            if ($chunk === '' || $chunk === false) {
               usleep(1_000);
               continue;
            }
            $fastRead1 .= $chunk;
         }
         $fastCompleteOk = $fastRet1 === true
            && $ConnFast1->writes === 1
            && $ConnFast1->lingering > 0
            && $fastRead1 === 'FAST_OK';
         $ConnFast1->close();

         $pFast2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         stream_set_blocking($pFast2[0], false);
         stream_set_blocking($pFast2[1], false);
         $ConnFast2 = new Connection($pFast2[0], '127.0.0.1', 0, secure: false);
         // 512 KiB > default AF_UNIX wmem (~212 KiB) guarantees 0 < $sent < 524_288 entering Packages.php:1594-1608!
         $GatheredProp->setValue($ConnFast2, str_repeat('Q', 524_288));
         $GatheredCountProp->setValue($ConnFast2, 4);
         $fastPartialOk = $FlushPkg($ConnFast2, $pFast2[0]) === true
            && $GetWrittenTotal($ConnFast2) > 0
            && strlen($ConnFast2->pendingBuffer) > 0
            && strlen($ConnFast2->pendingBuffer) < 524_288
            && $OwedProp->getValue($ConnFast2) === 4;
         $ConnFast2->close();
         @fclose($pFast2[1]);

         $pFast3 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnFast3 = new Connection($pFast3[0], '127.0.0.1', 0, secure: false);
         @fclose($pFast3[1]);
         $GatheredProp->setValue($ConnFast3, 'BROKEN');
         $GatheredCountProp->setValue($ConnFast3, 1);
         $fastErrOk = $FlushPkg($ConnFast3, $pFast3[0]) === false
            && $ConnFast3->status > Connections::STATUS_ESTABLISHED;
         $ConnFast3->close();

         // TP-3: complete fast-lane flush() crossing KERNEL_WRITE_TRACK (24 KiB + 24 KiB) MUST enroll in $Draining with PHP_INT_MAX!
         [$srvFast4, $cliFast4] = $TcpPair();
         $ConnFast4 = new Connection($srvFast4, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnFast4;
         $fast4Id = spl_object_id($ConnFast4);
         $GatheredProp->setValue($ConnFast4, str_repeat('F', 24_576));
         $GatheredCountProp->setValue($ConnFast4, 1);
         $FlushPkg($ConnFast4, $srvFast4);
         $fast4Before32k = isSet($DrainingProp->getValue()[$fast4Id]) === false;
         $GatheredProp->setValue($ConnFast4, str_repeat('F', 24_576));
         $GatheredCountProp->setValue($ConnFast4, 1);
         $FlushPkg($ConnFast4, $srvFast4);
         $fast4TrackOk = $fast4Before32k
            && isSet($DrainingProp->getValue()[$fast4Id]) === true
            && $DrainingAtProp->getValue($ConnFast4) === PHP_INT_MAX;
         $ConnFast4->close();
         @fclose($cliFast4);

         $flushFastLaneOk = $fastCompleteOk && $fastPartialOk && $fastErrOk && $fast4TrackOk;

         // Negative resume() guard on re-entrant finish() -> linger() during monitor() (Concurrency #5)
         $resumeBlockedOnLinger = true;
         if ($hasMeminfo) {
            [$srvLingDr] = $TcpPair();
            $ConnLingDr = new Connection($srvLingDr, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnLingDr;
            $lingResumed = 0;
            $ConnLingDr->decoded = new class ($lingResumed) implements Resuming {
               private int $count;
               public function __construct (int &$count)
               {
                  $this->count = &$count;
               }
               public function resume (): void
               {
                  $this->count++;
               }
            };
            [$srvStall] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnStall = new Connection($srvStall, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnStall;
            $ConnStall->writing($srvStall, null, str_repeat('S', 307_200));
            $qSt = $Gauge($ConnStall);
            Ownership::attach($ConnStall, new class ($ConnLingDr) implements Disconnecting {
               // * Data
               private Connection $Target;
               public function __construct (Connection $Target)
               {
                  $this->Target = $Target;
               }
               public function disconnect (): void
               {
                  $this->Target->finish();
               }
            });
            // Seed $SlowLingering > 256 so ConnLingDr's monitor() triggers inline eviction of ConnStall
            $fakeSl = [];
            for ($k = 0; $k < 257; $k++) {
               $fakeSl[800_000 + $k] = $ConnDr;
            }
            $SlowLingeringProp->setValue(null, $fakeSl);
            $DrainingProp->setValue(null, [spl_object_id($ConnStall) => $ConnStall]);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnStall) => [time() - 5, (int) hrtime(true) - 5_000_000_000, $qSt, $GetWrittenTotal($ConnStall)]]);
            $LastProbeProp->setValue(null, 0);

            $Defer($ConnLingDr, $srvLingDr, str_repeat('R', 49_152));
            $ConnLingDr->writing($srvLingDr, null, '');
            $resumeBlockedOnLinger = $ConnLingDr->lingering > 0 && $lingResumed === 0;
            $SlowLingeringProp->setValue(null, []);
            $ConnLingDr->close();

            // TP-R8-4: negative $this->idle Resuming guard — if monitor() re-entrantly defers output
            // ($pendingBuffer !== '' with $lingering === 0 && $closeAfterDrain === false), resume() MUST NOT run!
            [$srvIdleDr] = $TcpPair();
            $ConnIdleDr = new Connection($srvIdleDr, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnIdleDr;
            $idleResumed = 0;
            $ConnIdleDr->decoded = new class ($idleResumed) implements Resuming {
               private int $count;
               public function __construct (int &$count)
               {
                  $this->count = &$count;
               }
               public function resume (): void
               {
                  $this->count++;
               }
            };
            [$srvStallIdle] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnStallIdle = new Connection($srvStallIdle, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnStallIdle;
            $ConnStallIdle->writing($srvStallIdle, null, str_repeat('S', 307_200));
            $qStIdle = $Gauge($ConnStallIdle);
            Ownership::attach($ConnStallIdle, new class ($ConnIdleDr, $srvIdleDr, $Defer) implements Disconnecting {
               // * Data
               private Connection $Target;
               /** @var resource */
               private $Sock;
               private Closure $Defer;
               /** @param resource $Sock */
               public function __construct (Connection $Target, $Sock, Closure $Defer)
               {
                  $this->Target = $Target;
                  $this->Sock = $Sock;
                  $this->Defer = $Defer;
               }
               public function disconnect (): void
               {
                  ($this->Defer)($this->Target, $this->Sock, 'REENTRANT_PENDING');
               }
            });
            $SlowLingeringProp->setValue(null, $fakeSl);
            $DrainingProp->setValue(null, [spl_object_id($ConnStallIdle) => $ConnStallIdle]);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnStallIdle) => [time() - 5, (int) hrtime(true) - 5_000_000_000, $qStIdle, $GetWrittenTotal($ConnStallIdle), 0]]);
            $LastProbeProp->setValue(null, 0);
            $Defer($ConnIdleDr, $srvIdleDr, str_repeat('I', 49_152));
            $ConnIdleDr->writing($srvIdleDr, null, '');
            $resumeBlockedOnLinger = $resumeBlockedOnLinger
               && $ConnIdleDr->lingering === 0
               && $ConnIdleDr->pendingBuffer === 'REENTRANT_PENDING'
               && $idleResumed === 0;
            $SlowLingeringProp->setValue(null, []);
            $ConnIdleDr->close();
         }

         // Teardown write during disconnect() MUST NOT re-insert closing connection into $Draining
         Ownership::attach($ConnDr, new class ($ConnDr) implements Disconnecting {
            // * Data
            private Connection $Conn;
            public function __construct (Connection $Conn)
            {
               $this->Conn = $Conn;
            }
            public function disconnect (): void
            {
               $S = $this->Conn->Socket;
               $this->Conn->writing($S, null, str_repeat('X', 40_000));
            }
         });
         $ConnDr->close();
         $closedNotInDraining = $ConnDr->status === Connections::STATUS_CLOSED
            && isSet($DrainingProp->getValue()[spl_object_id($ConnDr)]) === false;

         yield new Assertion(
            description: 'H-HSC-37: $Writing enforces stall(), pressured sweep, >128 FIFO rotation, positive & re-entrant rescue() (defer/coalesce/queue), flush() fast-lane & $deferred $owedResponses (writing+flush), resume() linger guard, and terminal guard',
            fallback: json_encode([
               $bothWriting, $stallTieSpared, $stallTieEvict, $midDrainKept,
               $w1SparedUnpressured, $w1ReapedPressured,
               $perConnRefused && $innocentsAlive, $fifoRotatedPast128,
               $rescueDeferOk && $rescueCoalesceOk && $rescueQueueOk,
               [$deferReentrantBlocked, $matrixDeferRet, $matrixWire, $matrixResults, $nestedRescueOk, [$nestedActiveAfterInner, $nestedOuterStillBlocked, $nestCResumed], $standClearedOnSingleSweep, [$standWasPressured, $ConnStand->status, $MemPressuredProp->getValue(), $PressuredProp->getValue()]], $queueReentrantBlocked, $coalesceReentrantBlocked,
               $drainHandedOff, $flushOwedExact && $writingGatherOwedExact && $flushFastLaneOk,
               $resumeBlockedOnLinger, $closedNotInDraining,
            ])
         )
            ->expect([
               $bothWriting, $stallTieSpared, $stallTieEvict, $midDrainKept,
               $w1SparedUnpressured, $w1ReapedPressured,
               $perConnRefused && $innocentsAlive, $fifoRotatedPast128,
               $rescueDeferOk && $rescueCoalesceOk && $rescueQueueOk,
               $deferReentrantBlocked && $rescueMatrixOk, $queueReentrantBlocked, $coalesceReentrantBlocked,
               $drainHandedOff, $flushOwedExact && $writingGatherOwedExact && $flushFastLaneOk,
               $resumeBlockedOnLinger, $closedNotInDraining,
            ])
            ->to->be([true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true])
            ->assert();

         // @@ D) $SlowLingering exact cap === 256: incremental #257 ($Spare drained TCP, 0 evictions, clean FIN)
         //       and #258 ($Sever stalled TCP, 1 eviction, $drainingPressured latch) + $drainingMeta cleanup (Test Proof #5 & #11)
         $DrainEvictionsProp->setValue(null, 0);
         $DrainPressuredProp->setValue(null, false);
         $PressuredProp->setValue(null, false);
         $DrainingProp->setValue(null, []);
         $DrainingMetaProp->setValue(null, []);
         $SlowLingeringProp->setValue(null, []);

         [$srvSpared, $cliSpared] = $TcpPair();
         $ConnSpared = new Connection($srvSpared, '127.0.0.1', 0, secure: false);
         $Enroll($ConnSpared, true, true);

         [$srvSlowLinger, $cliSlowLinger] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
         $ConnSlowLinger = new Connection($srvSlowLinger, '127.0.0.1', 0, secure: false);
         $ConnSlowLinger->writing($srvSlowLinger, null, str_repeat('L', 307_200));
         $Enroll($ConnSlowLinger, true, true);
         $enrollCleanedDrainingMeta = isSet($DrainingMetaProp->getValue()[spl_object_id($ConnSlowLinger)]) === false;

         $lingerConns = [$ConnSpared, $ConnSlowLinger];
         $lingerPeers = [];
         for ($i = 0; $i < 254; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            $lingerPeers[] = $pair[1];
            $C = new Connection($pair[0], '127.0.0.1', 0, secure: false);
            $lingerConns[] = $C;
            $Enroll($C, true, true);
         }

         // Enroll #257 -> evicts ONLY #0 ($ConnSpared, drained TCP): $Spare runs, 0 stalled evictions, NO false pressure, clean peer FIN!
         $p257 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $lingerPeers[] = $p257[1];
         $C257 = new Connection($p257[0], '127.0.0.1', 0, secure: false);
         $lingerConns[] = $C257;
         $Enroll($C257, true, true);
         usleep(5_000);
         $sparedRead = @fread($cliSpared, 1);
         $spared257Ok = count($SlowLingeringProp->getValue()) === 256
            && $ConnSpared->status === Connections::STATUS_CLOSED
            && $ConnSlowLinger->status === Connections::STATUS_ESTABLISHED
            && $DrainEvictionsProp->getValue() === 0
            && $DrainPressuredProp->getValue() === false
            && $PressuredProp->getValue() === false
            && $sparedRead === ''
            && feof($cliSpared);

         // Enroll #258 -> evicts #1 ($ConnSlowLinger, stalled TCP): $Sever runs, $drainingEvictions === 1, $drainingPressured & $pressured latch!
         $p258 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $lingerPeers[] = $p258[1];
         $C258 = new Connection($p258[0], '127.0.0.1', 0, secure: false);
         $lingerConns[] = $C258;
         $Enroll($C258, true, true);
         $stalled258Ok = count($SlowLingeringProp->getValue()) === 256
            && $ConnSlowLinger->status === Connections::STATUS_CLOSED
            && $C258->status === Connections::STATUS_ESTABLISHED
            && ($hasMeminfo === false || ($DrainEvictionsProp->getValue() === 1 && $DrainPressuredProp->getValue() === true && $PressuredProp->getValue() === true));

         foreach ($lingerConns as $C) {
            $C->close();
         }
         foreach ($lingerPeers as $ps) {
            if (is_resource($ps)) {
               @fclose($ps);
            }
         }
         $DrainEvictionsProp->setValue(null, 0);
         $DrainPressuredProp->setValue(null, false);
         $PressuredProp->setValue(null, false);
         $Evaluate();

         yield new Assertion(
            description: 'H-HSC-37: $SlowLingering enforces exact cap === 256: #257 spares drained TCP with 0 false pressure & clean FIN, #258 severs stalled TCP & latches pressure, and enroll() cleans $drainingMeta',
            fallback: json_encode([$enrollCleanedDrainingMeta, $spared257Ok, $stalled258Ok])
         )
            ->expect([$enrollCleanedDrainingMeta, $spared257Ok, $stalled258Ok])
            ->to->be([true, true, true])
            ->assert();

         // @@ E) Connections::sweep() 2-second Poll::$overloadNS sustain hysteresis (active at ANY connection count; SEC-3) and non-vacuous negative delta
         if (class_exists(Context::class) === false) {
            yield (new Assertion(
               description: 'H-HSC-38: Poll::$overloadNS 2-second sustain hysteresis (skipped: Io\\Poll requires PHP 8.6)'
            ))->skip();
         }
         else {
            $Poll = new class ($Connections) extends Poll {
               public int $capacity {
                  get => 65_536;
               }
            };
            TCP_Server_CLI::$Event = $Poll;
            $OverloadNSProp = new ReflectionProperty(Poll::class, 'overloadNS');
            $ConnsMapProp = new ReflectionProperty(Connections::class, 'Connections');
            $savedConnsE = $ConnsMapProp->getValue(null);
            [$srvOver] = $TcpPair();
            $DummyOver = new Connection($srvOver, '127.0.0.1', 0, secure: false);
            $Conns[] = $DummyOver;
            try {
               // SEC-3: Even with a small connection table (10 conns << old 2,048 floor), 2 consecutive >= 700 ms seconds MUST latch $overloaded & $pressured!
               $smallConns = [];
               for ($k = 0; $k < 10; $k++) {
                  $smallConns[$k] = $DummyOver;
               }
               $ConnsMapProp->setValue(null, $smallConns);
               $OverloadNSProp->setValue($Poll, 0);
               Connections::sweep();
               $o0 = $OverloadedProp->getValue() === false && $PressuredProp->getValue() === false;

               // 1st consecutive >= 700 ms -> stays unpressured
               $OverloadNSProp->setValue($Poll, 750_000_000);
               Connections::sweep();
               $o1 = $OverloadedProp->getValue() === false && $PressuredProp->getValue() === false;

               // 2nd consecutive >= 700 ms -> latches $overloaded & $pressured
               $OverloadNSProp->setValue($Poll, 1_500_000_000);
               Connections::sweep();
               $o2 = $OverloadedProp->getValue() === true && $PressuredProp->getValue() === true;

               // Non-vacuous negative delta: 1,500M -> 800M (raw -700M, clamped to 800M >= 700M) STAYS overloaded!
               $OverloadNSProp->setValue($Poll, 800_000_000);
               Connections::sweep();
               $oNegStays = $OverloadedProp->getValue() === true && $PressuredProp->getValue() === true;

               // Drop to 100M (< 700M) -> clears cleanly
               $OverloadNSProp->setValue($Poll, 100_000_000);
               Connections::sweep();
               $oQuietClears = $OverloadedProp->getValue() === false && $PressuredProp->getValue() === false;
            }
            finally {
               $ConnsMapProp->setValue(null, $savedConnsE);
               $DummyOver->close();
               $Poll->destroy();
            }

            yield new Assertion(
               description: 'H-HSC-38: Connections::sweep() latches $overloaded/$pressured after 2 consecutive >= 700 ms seconds even at low connection count, clamps negative delta, and clears on quiet second',
               fallback: json_encode([$o0, $o1, $o2, $oNegStays, $oQuietClears])
            )
               ->expect([$o0, $o1, $o2, $oNegStays, $oQuietClears])
               ->to->be([true, true, true, true, true])
               ->assert();
         }
      }
      finally {
         foreach ($Conns as $C) {
            try {
               $C->close();
            }
            catch (Throwable) {}
         }
         foreach ($Clients as $sock) {
            if (is_resource($sock)) {
               @fclose($sock);
            }
         }
         foreach ($Listeners as $sock) {
            if (is_resource($sock)) {
               @fclose($sock);
            }
         }
         TCP_Server_CLI::$maxConnections = $oldMax;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldBudget;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxWriteWallTime = $oldWriteWall;
         Buffers::reset();
         TCP_Server_CLI::$pendingBytes = $oldPendingBytes;
         foreach ($savedConnStatics as $prop => $val) {
            (new ReflectionProperty(Connections::class, $prop))->setValue(null, $val);
         }
         $RelievingActiveProp->setValue(null, false);
         $RelievingProp->setValue(null, []);
         $RawSocketsProp->setValue(null, $savedRawSockets);
         if (
            isSet(TCP_Server_CLI::$Event)
            && TCP_Server_CLI::$Event !== $OldEvent
            && TCP_Server_CLI::$Event !== $Loop
         ) {
            try {
               TCP_Server_CLI::$Event->destroy();
            }
            catch (Throwable) {}
         }
         if ($Loop !== null) {
            try {
               $Loop->destroy();
            }
            catch (Throwable) {}
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
      }
   })
);
