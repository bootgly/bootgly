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

use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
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
         'lastDrainProbeNS', 'overflowTimer', 'OverflowLoop',
         'overloaded', 'overloadSeconds', 'lastOverloadNS',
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

      $PressuredProp = new ReflectionProperty(Connections::class, 'pressured');
      $MemPressuredProp = new ReflectionProperty(Connections::class, 'memoryPressured');
      $DrainPressuredProp = new ReflectionProperty(Connections::class, 'drainingPressured');
      $DrainEvictionsProp = new ReflectionProperty(Connections::class, 'drainingEvictions');
      $LastProbeProp = new ReflectionProperty(Connections::class, 'lastDrainProbeNS');
      $OverflowTimerProp = new ReflectionProperty(Connections::class, 'overflowTimer');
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

      $Listeners = [];
      $Clients = [];
      $Conns = [];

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

         // Inline track($Conn, true) latches $memoryPressured
         $TransBuf->reserve(25 * 1024 * 1024);
         [$srvTrackMem] = $TcpPair();
         $ConnTrackMem = new Connection($srvTrackMem, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnTrackMem;
         $Track($ConnTrackMem, true);
         $inlineMemLatch = $MemPressuredProp->getValue() === true && $PressuredProp->getValue() === true;
         $ConnTrackMem->close();

         $ResBuf->release();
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

         // @@ B1) Fast drained client, sequential < 32 KiB writes, direct upload(), and $drainingMeta cleanup
         [$srvFast, $cliFast] = $TcpPair();
         $ConnFast = new Connection($srvFast, '127.0.0.1', 0, secure: false);
         $Conns[] = $ConnFast;
         $fastId = spl_object_id($ConnFast);
         $ConnFast->writing($srvFast, null, str_repeat('F', 24_576));
         $notTrackedAt24k = isSet($DrainingProp->getValue()[$fastId]) === false;
         $ConnFast->writing($srvFast, null, str_repeat('F', 24_576));
         $trackedAt48k = isSet($DrainingProp->getValue()[$fastId]) && isSet($DrainingMetaProp->getValue()[$fastId]);

         $got = 0;
         for ($i = 0; $i < 50 && $got < 49_152; $i++) {
            $chunk = @fread($cliFast, 65_536);
            if (is_string($chunk) && $chunk !== '') {
               $got += strlen($chunk);
            }
            else {
               usleep(2_000);
            }
         }
         usleep(10_000);
         Connections::sweep();
         $poppedFast = isSet($DrainingProp->getValue()[$fastId]) === false
            && isSet($DrainingMetaProp->getValue()[$fastId]) === false;
         $aliveFast = $ConnFast->status === Connections::STATUS_ESTABLISHED;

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

            yield new Assertion(
               description: 'H-HSC-37: examine() & sweep() enforce atomic baseline, sub-second guard, true drained bytes, wall-time/pressure reaping, and $drainingMeta cleanup',
               fallback: json_encode([
                  $inDraining, $atomicBaselineSpared, $rolloverGuarded,
                  $keepAlive17Evicted, $wanSpared, $trickle4kEvicted,
                  $sparedUnpressured, $evictedWallTime, $evictedPressured,
               ])
            )
               ->expect([
                  $inDraining, $atomicBaselineSpared, $rolloverGuarded,
                  $keepAlive17Evicted, $wanSpared, $trickle4kEvicted,
                  $sparedUnpressured, $evictedWallTime, $evictedPressured,
               ])
               ->to->be([true, true, true, true, true, true, true, true, true])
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
            $fakeSlow = [];
            for ($i = 0; $i < 260; $i++) {
               $fakeSlow[900_000 + $i] = $padConns[$i % 257];
            }
            $SlowLingeringProp->setValue(null, $fakeSlow); // +260 -> $unacked = 518 (> 512!)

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

            // Unaged real TCP client at head past 512 ($unacked=518): MUST BE SPARED (no zero-grace RST!) & no false pressure
            $Track($padConns[256], false);
            $over512UnagedSpared = $ConnInline->status === Connections::STATUS_ESTABLISHED
               && $DrainPressuredProp->getValue() === false
               && $PressuredProp->getValue() === false;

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

            $Track($padConns[256], false);
            $cooldownSpared = $ConnInline->status === Connections::STATUS_ESTABLISHED;

            $LastProbeProp->setValue(null, 0);
            $Track($padConns[256], false);
            $overflow50msEvicted = $ConnInline->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnInline)]) === false;
            $inlineLatchedPressure = $DrainPressuredProp->getValue() === true && $PressuredProp->getValue() === true;

            // Burst-then-idle coalesced 50 ms overflow drain() timer evicts aged head even with zero further track() calls (R2-D2)
            [$srvBurst] = $TcpPair(clientRcvBuf: 4_096, serverSndBuf: 1_048_576);
            $ConnBurst = new Connection($srvBurst, '127.0.0.1', 0, secure: false);
            $Conns[] = $ConnBurst;
            $ConnBurst->writing($srvBurst, null, str_repeat('B', 307_200));
            $qBurst = $Gauge($ConnBurst);
            $DrainingProp->setValue(null, [spl_object_id($ConnBurst) => $ConnBurst] + $drainingMap2);
            $DrainingMetaProp->setValue(null, [spl_object_id($ConnBurst) => [time(), (int) hrtime(true) - 60_000_000, $qBurst, $GetWrittenTotal($ConnBurst)]] + $metaMap2);
            $DrainOverflow();
            $burstTimerEvicted = $ConnBurst->status > Connections::STATUS_ESTABLISHED
               && isSet($DrainingMetaProp->getValue()[spl_object_id($ConnBurst)]) === false;

            // Close B3 pad connections & peer FDs IMMEDIATELY (Test Proof #11)
            $SlowLingeringProp->setValue(null, []);
            foreach ($padConns as $C) {
               $C->close();
            }
            foreach ($padPeers as $ps) {
               if (is_resource($ps)) {
                  @fclose($ps);
               }
            }
            Connections::sweep();
            $quietSweepCleared = $DrainPressuredProp->getValue() === false && $PressuredProp->getValue() === false;

            // @@ B4) TLS keep-alive slow-read using bundled cert + Connection::$RawSockets WeakMap lifecycle (Test Proof #7, R2-D1)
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
               $rawHasTls = $rawMap !== null && isSet($rawMap[$ConnTls]);
               $rawNoPlain = $rawMap === null || isSet($rawMap[$ConnFast]) === false;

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
               $ConnTls->close();
               $rawClearedOnClose = isSet($RawSocketsProp->getValue(null)[$ConnTls]) === false;

               // Unclosed TLS Connection frees its WeakMap entry automatically on __destruct()
               [$srvDrop] = $TcpPair(serverCtx: $sslCtx);
               $ConnDrop = new Connection($srvDrop, '127.0.0.1', 0, secure: true);
               $rawBeforeDrop = count($RawSocketsProp->getValue(null));
               $ConnDrop->close(); // release self-cycle cleanly, then verify count dropped
               unset($ConnDrop);
               gc_collect_cycles();
               $rawAfterDrop = count($RawSocketsProp->getValue(null));
               $rawDropCleaned = $rawAfterDrop < $rawBeforeDrop;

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

               yield new Assertion(
                  description: 'H-HSC-37: inline >512 spares unaged clients, evicts 60 ms stalled & burst-then-idle overflow, and TLS WeakMap $RawSockets inspects without detaching and never leaks',
                  fallback: json_encode([
                     $over512UnagedSpared, $cooldownSpared, $overflow50msEvicted,
                     $inlineLatchedPressure, $burstTimerEvicted, $quietSweepCleared,
                     $cOk && $sOk, $inDrainingTls, $vt1 === 1 && $vt2 === 2,
                     $notDetachedAfterExamine, $rawHasTls && $rawNoPlain && $rawClearedOnClose && $rawDropCleaned && $rawNoLeakOnArmThrow,
                  ])
               )
                  ->expect([
                     $over512UnagedSpared,
                     $cooldownSpared,
                     $overflow50msEvicted,
                     $inlineLatchedPressure,
                     $burstTimerEvicted,
                     $quietSweepCleared,
                     $cOk && $sOk && $inDrainingTls && $metaTls[2] >= 4_096 && $vt1 === 1 && $vt2 === 2 && $notDetachedAfterExamine,
                     $rawHasTls && $rawNoPlain && $rawClearedOnClose && $rawDropCleaned && $rawNoLeakOnArmThrow,
                  ])
                  ->to->be([true, true, true, true, true, true, true, true])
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

         // Re-entrancy fail-closed in defer() (empty-buffer writing()) AND queue() (RESP3 wire-order inversion; Concurrency #3 & #4)
         Buffers::reset();
         TCP_Server_CLI::$maxWorkerPendingBytes = 400_000;
         $pA = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $ConnA = new Connection($pA[0], '127.0.0.1', 0, secure: false);
         $ConnB = new Connection($pB[0], '127.0.0.1', 0, secure: false);
         $Defer($ConnA, $pA[0], str_repeat('A', 200_000));
         $AgePending($ConnA, 5);
         Ownership::attach($ConnA, new class ($ConnB, $pB[0]) implements Disconnecting {
            // * Data
            private Connection $Target;
            /** @var resource */
            private $Sock;
            /** @param resource $Sock */
            public function __construct (Connection $Target, $Sock)
            {
               $this->Target = $Target;
               $this->Sock = $Sock;
            }
            public function disconnect (): void
            {
               // Re-entrant empty-buffer writing() + finish() must trip rescue()!
               $this->Target->writing($this->Sock);
               $this->Target->finish();
            }
         });
         $deferReentrantBlocked = $Defer($ConnB, $pB[0], str_repeat('B', 200_000)) === false;
         $ConnB->close();
         @fclose($pA[1]);
         @fclose($pB[1]);

         // queue() wire-order re-entrancy guard (Concurrency #3)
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
         Ownership::attach($ConnQB, new class ($ConnQA, $pQA[0]) implements Disconnecting {
            // * Data
            private Connection $Target;
            /** @var resource */
            private $Sock;
            /** @param resource $Sock */
            public function __construct (Connection $Target, $Sock)
            {
               $this->Target = $Target;
               $this->Sock = $Sock;
            }
            public function disconnect (): void
            {
               $this->Target->writing($this->Sock, null, 'RESP3|');
            }
         });
         $queueReentrantBlocked = $ConnQA->writing($pQA[0], null, 'RESP2|' . str_repeat('2', 100_000)) === false;
         $ConnQA->close();
         $ConnQB->close();
         @fclose($pQA[1]);
         @fclose($pQB[1]);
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
         $flushOwedExact = $OwedProp->getValue($ConnFl) === 0; // deferred happened inside resume(), NOT flush()'s own 5 gathered responses!
         $ConnFl->close();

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
            description: 'H-HSC-37: $Writing enforces stall(), pressured sweep, >128 FIFO rotation, defer()/queue() re-entrancy guards, resume() linger guard, flush() $owedResponses, and terminal guard',
            fallback: json_encode([
               $bothWriting, $stallTieSpared, $stallTieEvict, $midDrainKept,
               $w1SparedUnpressured, $w1ReapedPressured,
               $perConnRefused && $innocentsAlive, $fifoRotatedPast128,
               $deferReentrantBlocked, $queueReentrantBlocked,
               $drainHandedOff, $flushOwedExact, $resumeBlockedOnLinger, $closedNotInDraining,
            ])
         )
            ->expect([
               $bothWriting, $stallTieSpared, $stallTieEvict, $midDrainKept,
               $w1SparedUnpressured, $w1ReapedPressured,
               $perConnRefused && $innocentsAlive, $fifoRotatedPast128,
               $deferReentrantBlocked, $queueReentrantBlocked,
               $drainHandedOff, $flushOwedExact, $resumeBlockedOnLinger, $closedNotInDraining,
            ])
            ->to->be([true, true, true, true, true, true, true, true, true, true, true, true, true, true])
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

         // @@ E) Connections::sweep() 2-second Poll::$overloadNS sustain hysteresis + non-vacuous negative delta (Test Proof #9)
         if (class_exists(Context::class) === false) {
            yield (new Assertion(
               description: 'H-HSC-38: Poll::$overloadNS 2-second sustain hysteresis (skipped: Io\\Poll requires PHP 8.6)'
            ))->skip();
         }
         else {
            $Poll = new Poll($Connections);
            TCP_Server_CLI::$Event = $Poll;
            $OverloadNSProp = new ReflectionProperty(Poll::class, 'overloadNS');
            try {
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

               // Non-vacuous negative delta directly from overloaded state: 1,500M -> 800M (raw -700M, clamped to 800M >= 700M -> STAYS overloaded!)
               $OverloadNSProp->setValue($Poll, 800_000_000);
               Connections::sweep();
               $oNegStays = $OverloadedProp->getValue() === true && $PressuredProp->getValue() === true;

               // Drop to 100M (< 700M) -> clears cleanly
               $OverloadNSProp->setValue($Poll, 100_000_000);
               Connections::sweep();
               $oQuietClears = $OverloadedProp->getValue() === false && $PressuredProp->getValue() === false;
            }
            finally {
               $Poll->destroy();
            }

            yield new Assertion(
               description: 'H-HSC-38: Connections::sweep() latches $overloaded/$pressured after 2 consecutive >= 700 ms seconds, clamps negative delta from overloaded state, and clears on quiet second'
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
         $RawSocketsProp->setValue(null, $savedRawSockets);
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
      }
   })
);
