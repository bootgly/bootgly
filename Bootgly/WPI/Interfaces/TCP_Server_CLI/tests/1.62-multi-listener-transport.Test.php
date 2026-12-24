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


use const BOOTGLY_ROOT_DIR;
use const PHP_INT_MAX;
use const SCM_RIGHTS;
use const SIGKILL;
use const SOL_SOCKET;
use const STREAM_CLIENT_CONNECT;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use const WNOHANG;
use function array_fill;
use function array_keys;
use function array_values;
use function assert;
use function bin2hex;
use function count;
use function fclose;
use function file_exists;
use function file_put_contents;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function getenv;
use function getmypid;
use function hrtime;
use function implode;
use function is_dir;
use function is_resource;
use function json_encode;
use function mkdir;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_getppid;
use function posix_kill;
use function putenv;
use function random_bytes;
use function rewind;
use function rmdir;
use function socket_import_stream;
use function socket_send;
use function socket_sendmsg;
use function spl_object_id;
use function str_contains;
use function str_repeat;
use function stream_context_create;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function time;
use function unlink;
use function usleep;
use Closure;
use Fiber;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Endpoints\Server\Status;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Connections as WPIConnections;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Connections\Packages as WPIPackages;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Configs\Listener;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


/**
 * Multi-listener transport mechanics, in-process:
 * 1. Primary TLS (`$context['ssl']` set) + secondary plain listener: proves
 *    `handshaking` and `$maxPendingHandshakes` never leak onto plain siblings,
 *    and verifies SemVer 1.x zero-arg `Connections::connect()` subclass LSP.
 * 2. Per-listener `$saturated` latch isolation, round-robin fairness under
 *    `maxConnections` saturation, and `Select::CAPACITY` headroom accounting.
 * 3. `Server::$Decoders[$listener]` dispatch when `Server::$Decoder === null`,
 *    keeping `$Connection->Decoder === null` so Tier 2(c) reclamation stays intact.
 * 4. `pause()`, `resume()` (success + partial-refusal rollback), `close()`,
 *    ephemeral `port: 0` multi-worker pinning, runtime `listen()` alias
 *    collision rejection, `describe()`, `advertise()` and `commands/status.php`.
 * 5. PID-owned `release()` prevents forked children from unlinking master's
 *    sealed TLS artifacts.
 * 6. Chunked `SCM_RIGHTS` `relay()`/`receive()` (>200 FDs, >36,544-byte batch-0
 *    framing, ephemeral `port: 0` reload, non-list `resources` rejection,
 *    contract mismatch, and host-mismatch `validate()`).
 */
return new Test(
   description: 'TCP_Server_CLI: multi-listener transport, fairness, headroom, decoders, lifecycle helpers, PID-owned credentials and hardened SCM_RIGHTS',
   test: function () {
      $segments = Display::$segments;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldMaxConnections = TCP_Server_CLI::$maxConnections;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldMaxHandshakes = TCP_Server_CLI::$maxPendingHandshakes;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $oldDecoders = TCP_Server_CLI::$Decoders;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $oldListenerProtocols = TCP_Server_CLI::$ListenerProtocols;
      $oldMaxRequests = TCP_Server_CLI::$maxRequests;
      $oldJitter = TCP_Server_CLI::$jitter;
      $oldMaxMemory = TCP_Server_CLI::$maxMemory;
      $oldCollectors = TCP_Server_CLI::$collectors;
      $oldRefusedHandshakes = Connections::$refused['handshakes'];
      $OldTap = Logger::$Tap;
      $Sockets = [];
      $Clients = [];
      $relayPIDs = [];
      $tempFiles = [];
      $tempDirs = [];
      Display::show(Display::NONE);

      $Reserve = static function (): int {
         $Sock = stream_socket_server('tcp://127.0.0.1:0');
         if ($Sock === false) {
            throw new RuntimeException('Could not reserve loopback port.');
         }
         $name = (string) stream_socket_get_name($Sock, false);
         fclose($Sock);

         return (int) substr($name, (int) strrpos($name, ':') + 1);
      };

      $ReclaimExhaustedProp = new ReflectionProperty(Connections::class, 'reclaimExhaustedAt');
      $StalledExhaustedProp = new ReflectionProperty(Connections::class, 'stalledExhaustedAt');
      $ClearConnections = static function () use ($ReclaimExhaustedProp, $StalledExhaustedProp): void {
         foreach (Connections::$Connections as $Conn) {
            $Conn->close();
         }
         Connections::$Connections = [];
         Connections::$pendingHandshakes = 0;
         $ReclaimExhaustedProp->setValue(null, 0);
         $StalledExhaustedProp->setValue(null, 0);
      };

      $DrainBacklog = static function (mixed ...$Listeners): void {
         foreach ($Listeners as $L) {
            if (is_resource($L) === false) {
               continue;
            }
            while (($Accepted = @stream_socket_accept($L, 0)) !== false) {
               @fclose($Accepted);
            }
         }
      };

      try {
         // # 1) Primary TLS (`$context['ssl']` populated) + secondary plain listener + 1.x subclass LSP
         $LspServer = new TCP_Server_CLI(Mode: Modes::Test);
         $SubConnections = new class ($LspServer) extends Connections {
            public function connect (): bool
            {
               return parent::connect();
            }
         };
         $lspOk = $SubConnections instanceof Connections;

         TCP_Server_CLI::$context = ['ssl' => ['verify_peer' => false]];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 32;
         TCP_Server_CLI::$maxPendingHandshakes = 1;
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$ListenerProtocols = [];

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Listener0 = stream_socket_server('tcp://127.0.0.1:0');
         $Listener1 = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener0 === false || $Listener1 === false) {
            throw new RuntimeException('Could not bind loopback test listeners.');
         }
         $Sockets[] = $Listener0;
         $Sockets[] = $Listener1;
         stream_set_blocking($Listener0, false);
         stream_set_blocking($Listener1, false);
         $addr0 = (string) stream_socket_get_name($Listener0, false);
         $addr1 = (string) stream_socket_get_name($Listener1, false);

         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener0);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($Server, [0 => $Listener0, 1 => $Listener1]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($Server, [
            (int) $Listener0 => ['index' => 0, 'secure' => true],
            (int) $Listener1 => ['index' => 1, 'secure' => false],
         ]);

         $Registry = new Connections($Server);
         $Select = new Select($Registry);
         TCP_Server_CLI::$Event = $Select;
         $Select->add($Listener0, Select::EVENT_CONNECT, true);
         $Select->add($Listener1, Select::EVENT_CONNECT, true);

         // @ Saturate TLS listener 0 (`pendingHandshakes = 1 === maxPendingHandshakes`),
         //   then send 2 simultaneous plain dials to listener 1 + 1 extra TLS dial to listener 0:
         //   both plain dials must be admitted with `handshaking === false` despite `$context['ssl']` being set!
         $Clients[] = stream_socket_client("tcp://{$addr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         usleep(30_000);
         $Select->defer((int) hrtime(true) + 60_000_000, static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop();

         $refusedBefore = Connections::$refused['handshakes'];
         $Clients[] = stream_socket_client("tcp://{$addr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         $Clients[] = stream_socket_client("tcp://{$addr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         $Clients[] = stream_socket_client("tcp://{$addr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         usleep(30_000);
         $Select->loop = true;
         $Select->defer((int) hrtime(true) + 80_000_000, static function () use ($Select): void {
            $Select->loop = false;
         });
         $Select->loop();

         $tlsCount = 0;
         $plainCount = 0;
         $plainHandshaking = false;
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->listener === 0) {
               $tlsCount++;
            }
            else if ($Conn->listener === 1) {
               $plainCount++;
               if ($Conn->handshaking) {
                  $plainHandshaking = true;
               }
            }
         }
         yield assert(
            assertion: $lspOk
               && $tlsCount === 1
               && $plainCount === 2
               && $plainHandshaking === false
               && Connections::$pendingHandshakes === 1
               && Connections::$refused['handshakes'] === $refusedBefore + 1,
            description: 'Primary TLS ($context[ssl]) never leaks onto plain extra listener, respects TLS-only handshake ceiling, and keeps connect(): bool 1.x LSP'
         );

         $ClearConnections();
         $DrainBacklog($Listener0, $Listener1);
         $Select->destroy();

         // # 2) Per-listener $saturated isolation, round-robin fairness under capacity saturation & Select::CAPACITY headroom
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 2;

         $FairContext = stream_context_create(['socket' => ['backlog' => 1024]]);
         $Fair0 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $FairContext);
         $Fair1 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $FairContext);
         if ($Fair0 === false || $Fair1 === false) {
            throw new RuntimeException('Could not bind fairness test listeners.');
         }
         $Sockets[] = $Fair0;
         $Sockets[] = $Fair1;
         stream_set_blocking($Fair0, false);
         stream_set_blocking($Fair1, false);
         $fairAddr0 = (string) stream_socket_get_name($Fair0, false);
         $fairAddr1 = (string) stream_socket_get_name($Fair1, false);

         $FairServer = new TCP_Server_CLI(Mode: Modes::Test);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($FairServer, $Fair0);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($FairServer, [0 => $Fair0, 1 => $Fair1]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($FairServer, [
            (int) $Fair0 => ['index' => 0, 'secure' => false],
            (int) $Fair1 => ['index' => 1, 'secure' => false],
            999_001 => ['index' => 2, 'secure' => false],
            999_002 => ['index' => 3, 'secure' => false],
         ]);
         $FairReg = new Connections($FairServer);
         $CapSelect = new Select($FairReg);
         TCP_Server_CLI::$Event = $CapSelect;
         $LimitMethod = new ReflectionMethod(Connections::class, 'limit');
         $ClassifyMethod = new ReflectionMethod(Connections::class, 'classify');
         // ! 4 listeners + headroom 2 => reserve = 2 + 3 = 5 => limit = 1000 - 5 = 995
         $limit4 = $LimitMethod->invoke(null);
         $DummyConn = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         Connections::$Connections = array_fill(0, Select::CAPACITY - 6, $DummyConn);
         $classifyBelow = $ClassifyMethod->invoke(null);
         Connections::$Connections = array_fill(0, Select::CAPACITY - 5, $DummyConn);
         $classifyAt = $ClassifyMethod->invoke(null);
         Connections::$Connections = [];
         $CapSelect->destroy();

         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($FairServer, [
            (int) $Fair0 => ['index' => 0, 'secure' => false],
            (int) $Fair1 => ['index' => 1, 'secure' => false],
         ]);
         $FairReg = new Connections($FairServer);
         $FairSelect = new Select($FairReg);
         TCP_Server_CLI::$Event = $FairSelect;
         TCP_Server_CLI::$headroom = 32;

         // @ Saturate listener 0 (>64 queued) then drain 1 client on listener 1: $saturated must stay true!
         $SatProp = new ReflectionProperty(Connections::class, 'saturated');
         $BurstClients = [];
         for ($i = 0; $i < 70; $i++) {
            $BurstClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         $BurstClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         usleep(40_000);
         $FairReg->receive($Fair0);
         $satAfterL0 = $SatProp->getValue(null);
         $FairReg->receive($Fair1);
         $satAfterL1Drain = $SatProp->getValue(null);
         // Draining remaining 6 queued on L0 must now clear $saturated
         $FairReg->receive($Fair0);
         $satAfterL0Drain = $SatProp->getValue(null);

         foreach ($BurstClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);

         // @ Single-wave exact fair split (maxConnections = 4 => L0 === 2, L1 === 2) +
         //   2-wave cursor rotation (maxConnections = 1 => wave 0 (1,0), wave 1 (0,1))
         TCP_Server_CLI::$maxConnections = 4;
         $FairSelect->add($Fair0, Select::EVENT_CONNECT, true);
         $FairSelect->add($Fair1, Select::EVENT_CONNECT, true);
         $SingleClients = [];
         for ($j = 0; $j < 4; $j++) {
            $SingleClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $SingleClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairSelect->loop = true;
         $FairSelect->defer((int) hrtime(true) + 35_000_000, static function () use ($FairSelect): void {
            $FairSelect->loop = false;
         });
         $FairSelect->loop();
         $singleWave = [0 => 0, 1 => 0];
         foreach (Connections::$Connections as $Conn) {
            $singleWave[$Conn->listener] = ($singleWave[$Conn->listener] ?? 0) + 1;
         }
         foreach ($SingleClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);

         // @ Cursor rotation under maxConnections = 1 across 2 ticks (pins Select::$listenerCursor)
         TCP_Server_CLI::$maxConnections = 1;
         $CursorSelect = new Select($FairReg);
         TCP_Server_CLI::$Event = $CursorSelect;
         $CursorSelect->add($Fair0, Select::EVENT_CONNECT, true);
         $CursorSelect->add($Fair1, Select::EVENT_CONNECT, true);
         $CursorClients = [];
         $cursorWaves = [];
         for ($wave = 0; $wave < 2; $wave++) {
            $ClearConnections();
            $DrainBacklog($Fair0, $Fair1);
            $CursorClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $CursorClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            usleep(25_000);
            $CursorSelect->loop = true;
            $CursorSelect->defer((int) hrtime(true) + 35_000_000, static function () use ($CursorSelect): void {
               $CursorSelect->loop = false;
            });
            $CursorSelect->loop();
            $w = [0 => 0, 1 => 0];
            foreach (Connections::$Connections as $Conn) {
               $w[$Conn->listener] = ($w[$Conn->listener] ?? 0) + 1;
            }
            $cursorWaves[] = $w;
         }
         foreach ($CursorClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);
         $CursorSelect->destroy();

         // @ 100% capacity with 10 reclaimable $Lingering slots: receive(L0, 2, 2) + receive(L1, 2, 1) splits 5/5 symmetrically
         TCP_Server_CLI::$maxConnections = 10;
         TCP_Server_CLI::$Event = $FairSelect;
         $LingerClients = [];
         for ($i = 0; $i < 10; $i++) {
            $LingerClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(30_000);
         $FairReg->receive($Fair0);
         $LingeringProp = new ReflectionProperty(Packages::class, 'lingering');
         $LingeringMapProp = new ReflectionProperty(Connections::class, 'Lingering');
         $lingerMap = [];
         foreach (Connections::$Connections as $Conn) {
            $LingeringProp->setValue($Conn, 1024);
            $lingerMap[spl_object_id($Conn)] = $Conn;
         }
         $LingeringMapProp->setValue(null, $lingerMap);
         $ReclaimClients = [];
         for ($i = 0; $i < 8; $i++) {
            $ReclaimClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $ReclaimClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(30_000);
         $FairReg->receive($Fair0, 2, 2);
         $FairReg->receive($Fair1, 2, 1);
         $reclaimSplit = [0 => 0, 1 => 0];
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->lingering === 0) {
               $reclaimSplit[$Conn->listener] = ($reclaimSplit[$Conn->listener] ?? 0) + 1;
            }
         }
         foreach ($LingerClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         foreach ($ReclaimClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);

         // @ 100% capacity with `$budget === 0` (4 aged Tier 2(c) connections, zero $Lingering/$SlowLingering):
         //   receive(L0, 2, 2) + receive(L1, 2, 1) must admit symmetrically [0 => 1, 1 => 1]
         TCP_Server_CLI::$maxConnections = 4;
         $ZeroBudgetClients = [];
         for ($i = 0; $i < 4; $i++) {
            $ZeroBudgetClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairReg->receive($Fair0);
         $StartedProp = new ReflectionProperty(Connection::class, 'started');
         $StartedNSProp = new ReflectionProperty(Packages::class, 'startedNS');
         $agedTime = time() - 10;
         foreach (Connections::$Connections as $Conn) {
            $StartedProp->setValue($Conn, $agedTime);
            $StartedNSProp->setValue($Conn, 0);
         }
         $ReclaimExhaustedProp->setValue(null, 0);
         $StalledExhaustedProp->setValue(null, 0);
         $ZeroArrivalClients = [];
         for ($i = 0; $i < 3; $i++) {
            $ZeroArrivalClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $ZeroArrivalClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairReg->receive($Fair0, 2, 2);
         $FairReg->receive($Fair1, 2, 1);
         $zeroBudgetSplit = [0 => 0, 1 => 0];
         foreach (Connections::$Connections as $Conn) {
            if ($StartedProp->getValue($Conn) !== $agedTime) {
               $zeroBudgetSplit[$Conn->listener] = ($zeroBudgetSplit[$Conn->listener] ?? 0) + 1;
            }
         }
         foreach ($ZeroBudgetClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         foreach ($ZeroArrivalClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);

         // @ Near-capacity `0 < $budget < $shareBurst` (maxConnections = 10, 8 aged Tier 2(c) + 2 free => budget = 2):
         //   receive(L0, 2, 2) + receive(L1, 2, 1) must admit [0 => 1, 1 => 1] (no last-listener Tier 2/3 priority inversion)
         TCP_Server_CLI::$maxConnections = 10;
         $PartialSeedClients = [];
         for ($i = 0; $i < 8; $i++) {
            $PartialSeedClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairReg->receive($Fair0);
         foreach (Connections::$Connections as $Conn) {
            $StartedProp->setValue($Conn, $agedTime);
            $StartedNSProp->setValue($Conn, 0);
         }
         $ReclaimExhaustedProp->setValue(null, 0);
         $StalledExhaustedProp->setValue(null, 0);
         $PartialArrivalClients = [];
         for ($i = 0; $i < 8; $i++) {
            $PartialArrivalClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $PartialArrivalClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairReg->receive($Fair0, 2, 2);
         $FairReg->receive($Fair1, 2, 1);
         $partialBudgetSplit = [0 => 0, 1 => 0];
         foreach (Connections::$Connections as $Conn) {
            if ($StartedProp->getValue($Conn) !== $agedTime) {
               $partialBudgetSplit[$Conn->listener] = ($partialBudgetSplit[$Conn->listener] ?? 0) + 1;
            }
         }
         foreach ($PartialSeedClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         foreach ($PartialArrivalClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);

         // @ 100% capacity with 10 saturated $SlowLingering: receive(L0, 2, 2) + receive(L1, 2, 1) splits [0 => 5, 1 => 5]
         TCP_Server_CLI::$maxConnections = 10;
         $SlowClients = [];
         for ($i = 0; $i < 10; $i++) {
            $SlowClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairReg->receive($Fair0);
         $SlowLingeringMapProp = new ReflectionProperty(Connections::class, 'SlowLingering');
         $slowMap = [];
         foreach (Connections::$Connections as $Conn) {
            $LingeringProp->setValue($Conn, 1024);
            $slowMap[spl_object_id($Conn)] = $Conn;
         }
         $SlowLingeringMapProp->setValue(null, $slowMap);
         $SatProp->setValue(null, true);
         $SlowArrivalClients = [];
         for ($i = 0; $i < 8; $i++) {
            $SlowArrivalClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $SlowArrivalClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FairReg->receive($Fair0, 2, 2);
         $FairReg->receive($Fair1, 2, 1);
         $SatProp->setValue(null, false);
         $slowLingerSplit = [0 => 0, 1 => 0];
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->lingering === 0) {
               $slowLingerSplit[$Conn->listener] = ($slowLingerSplit[$Conn->listener] ?? 0) + 1;
            }
         }
         foreach ($SlowClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         foreach ($SlowArrivalClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);

         // @ TLS handshake fair sharing: 2 ready TLS listeners split maxPendingHandshakes = 2 => (1, 1);
         //   mixed 1 TLS + 1 plain never divides the sole TLS listener's budget by plain siblings (admits 2 TLS)
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$maxPendingHandshakes = 2;
         $TlsFairServer = new TCP_Server_CLI(Mode: Modes::Test);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($TlsFairServer, $Fair0);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($TlsFairServer, [0 => $Fair0, 1 => $Fair1]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($TlsFairServer, [
            (int) $Fair0 => ['index' => 0, 'secure' => true],
            (int) $Fair1 => ['index' => 1, 'secure' => true],
         ]);
         $TlsFairReg = new Connections($TlsFairServer);
         $TlsFairSelect = new Select($TlsFairReg);
         TCP_Server_CLI::$Event = $TlsFairSelect;
         $TlsFairSelect->add($Fair0, Select::EVENT_CONNECT, true);
         $TlsFairSelect->add($Fair1, Select::EVENT_CONNECT, true);
         $TlsClients = [];
         for ($i = 0; $i < 3; $i++) {
            $TlsClients[] = stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $TlsClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $TlsFairSelect->defer((int) hrtime(true) + 35_000_000, static function () use ($TlsFairSelect): void {
            $TlsFairSelect->loop = false;
         });
         $TlsFairSelect->loop();
         $tlsFairSplit = [0 => 0, 1 => 0];
         foreach (Connections::$Connections as $Conn) {
            $tlsFairSplit[$Conn->listener] = ($tlsFairSplit[$Conn->listener] ?? 0) + 1;
         }
         foreach ($TlsClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);
         $TlsFairSelect->destroy();

         // Mixed 1 TLS + 1 plain: sole TLS listener retains full maxPendingHandshakes = 2 budget
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($TlsFairServer, [
            (int) $Fair0 => ['index' => 0, 'secure' => true],
            (int) $Fair1 => ['index' => 1, 'secure' => false],
         ]);
         $MixedTlsReg = new Connections($TlsFairServer);
         $MixedTlsSelect = new Select($MixedTlsReg);
         TCP_Server_CLI::$Event = $MixedTlsSelect;
         $MixedClients = [
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         usleep(25_000);
         $MixedTlsReg->receive($Fair0, 2, 2);
         $soleTlsAdmitted = Connections::$pendingHandshakes;
         foreach ($MixedClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1);
         $MixedTlsSelect->destroy();

         // Mixed 4-listener topology (L0=Plain, L1=TLS, L2=TLS, L3=Plain) with trailing plain listener:
         // maxPendingHandshakes = 6 splits 3/3 across L1 and L2 (100% utilization, zero 4:3 trailing-plain skew)
         $MixL2 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $FairContext);
         $MixL3 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $FairContext);
         if ($MixL2 === false || $MixL3 === false) {
            throw new RuntimeException('Could not bind 4-listener TLS mix sockets.');
         }
         $Sockets[] = $MixL2;
         $Sockets[] = $MixL3;
         stream_set_blocking($MixL2, false);
         stream_set_blocking($MixL3, false);
         $mixAddr2 = (string) stream_socket_get_name($MixL2, false);
         $mixAddr3 = (string) stream_socket_get_name($MixL3, false);

         TCP_Server_CLI::$maxPendingHandshakes = 6;
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($TlsFairServer, [0 => $Fair0, 1 => $Fair1, 2 => $MixL2, 3 => $MixL3]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($TlsFairServer, [
            (int) $Fair0 => ['index' => 0, 'secure' => false],
            (int) $Fair1 => ['index' => 1, 'secure' => true],
            (int) $MixL2 => ['index' => 2, 'secure' => true],
            (int) $MixL3 => ['index' => 3, 'secure' => false],
         ]);
         $FourMixReg = new Connections($TlsFairServer);
         $FourMixSelect = new Select($FourMixReg);
         TCP_Server_CLI::$Event = $FourMixSelect;
         $FourBatch = [$Fair0, $Fair1, $MixL2, $MixL3];
         $FourMixWaves = [];
         for ($wave = 0; $wave < 2; $wave++) {
            $FourMixClients = [
               stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
               stream_socket_client("tcp://{$mixAddr3}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            ];
            for ($i = 0; $i < 4; $i++) {
               $FourMixClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
               $FourMixClients[] = stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            }
            usleep(25_000);
            $FourMixReg->receive($Fair0, 4, 4, $FourBatch);
            $FourMixReg->receive($Fair1, 4, 3);
            $FourMixReg->receive($MixL2, 4, 2);
            $FourMixReg->receive($MixL3, 4, 1);
            $wTls = [1 => 0, 2 => 0];
            foreach (Connections::$Connections as $Conn) {
               if ($Conn->listener === 1 || $Conn->listener === 2) {
                  $wTls[$Conn->listener]++;
               }
            }
            $FourMixWaves[] = $wTls;
            foreach ($FourMixClients as $C) {
               if (is_resource($C)) {
                  @fclose($C);
               }
            }
            $ClearConnections();
            $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         }

         // Wave 3 on SAME $FourMixReg simulating skipped index 0 (`receive(L1, 3, 2)` then `receive(L2, 3, 1)`):
         // completed Wave 2 already reset $secureServed, so Wave 3 still splits [1 => 3, 2 => 3] without starvation
         $SkipClients = [];
         for ($i = 0; $i < 4; $i++) {
            $SkipClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $SkipClients[] = stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FourMixReg->receive($Fair1, 3, 2);
         $FourMixReg->receive($MixL2, 3, 1);
         $skipIdx0Tls = [1 => 0, 2 => 0];
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->listener === 1 || $Conn->listener === 2) {
               $skipIdx0Tls[$Conn->listener]++;
            }
         }
         foreach ($SkipClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);

         // Partial-ready mixed wave with leading plain listener: [L0=Plain, L1=TLS, L3=Plain] ready while L2=TLS is idle:
         // exercises lazy $waveBatch handoff across L0 -> L1 so L1 gets the FULL 6/6 pending-handshake budget
         $PartialMixClients = [
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$mixAddr3}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         for ($i = 0; $i < 6; $i++) {
            $PartialMixClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FourMixReg->receive($Fair0, 3, 3, [$Fair0, $Fair1, $MixL3]);
         $FourMixReg->receive($Fair1, 3, 2);
         $FourMixReg->receive($MixL3, 3, 1);
         $partialReadyTls = 0;
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->listener === 1) {
               $partialReadyTls++;
            }
         }
         foreach ($PartialMixClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);

         // Aborted-wave reset (`$this->waveRemaining > 0 && $this->remaining >= $this->waveRemaining`):
         // abort Wave A after remaining=3 (never reaching remaining=1), then start Wave B at skipped-i0 (4, 3) -> (4, 2)
         $AbortClients = [
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         usleep(20_000);
         $FourMixReg->receive($Fair0, 4, 4, $FourBatch);
         $FourMixReg->receive($Fair1, 4, 3);
         foreach ($AbortClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         $AfterAbortClients = [];
         for ($i = 0; $i < 4; $i++) {
            $AfterAbortClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $AfterAbortClients[] = stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $FourMixReg->receive($Fair1, 4, 3);
         $FourMixReg->receive($MixL2, 4, 2);
         $abortedWaveTls = [1 => 0, 2 => 0];
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->listener === 1 || $Conn->listener === 2) {
               $abortedWaveTls[$Conn->listener]++;
            }
         }
         foreach ($AfterAbortClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);

         // Overflow-safe PHP_INT_MAX ceiling never throws TypeError or wedges $inConnect
         TCP_Server_CLI::$maxPendingHandshakes = PHP_INT_MAX;
         $OverflowClients = [
            stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         usleep(20_000);
         $FourMixReg->receive($Fair1, 2, 2, [$Fair1, $MixL2]);
         $FourMixReg->receive($MixL2, 2, 1);
         $overflowInConnect = new ReflectionProperty(Connections::class, 'inConnect')->getValue($FourMixReg);
         $overflowSafeOk = $overflowInConnect === false && Connections::$pendingHandshakes === 2;
         foreach ($OverflowClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         TCP_Server_CLI::$maxPendingHandshakes = 6;

         // Live single-tick Select::loop() partial-ready $batch handoff:
         // register all 4 listeners (2 TLS + 2 plain), connect only to L0 (plain) + L1 (TLS) leaving L2 (TLS) idle ->
         // Select::loop() must pass $batch at i=0 so L1 admits all 6/6 handshakes in ONE single tick
         $LoopBatchReg = new class ($TlsFairServer) extends Connections {
            public null|Select $Loop = null;
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $res = parent::receive($Socket, $share, $remaining, $batch);
               if ($this->Loop !== null && $remaining <= 1) {
                  $this->Loop->loop = false;
               }

               return $res;
            }
         };
         $LoopBatchSelect = new Select($LoopBatchReg);
         $LoopBatchReg->Loop = $LoopBatchSelect;
         TCP_Server_CLI::$Event = $LoopBatchSelect;
         $LoopBatchSelect->add($Fair0, Select::EVENT_CONNECT, true);
         $LoopBatchSelect->add($Fair1, Select::EVENT_CONNECT, true);
         $LoopBatchSelect->add($MixL2, Select::EVENT_CONNECT, true);
         $LoopBatchSelect->add($MixL3, Select::EVENT_CONNECT, true);
         $LoopBatchClients = [
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         for ($i = 0; $i < 6; $i++) {
            $LoopBatchClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $LoopBatchSelect->defer((int) hrtime(true) + 100_000_000, static function () use ($LoopBatchSelect): void {
            $LoopBatchSelect->loop = false;
         });
         $LoopBatchSelect->loop();
         $selectLoopBatchTls = 0;
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->listener === 1) {
               $selectLoopBatchTls++;
            }
         }
         foreach ($LoopBatchClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         $LoopBatchSelect->destroy();

         // Live single-tick Select::loop() $ActiveListeners pre-filtering:
         // a readable socket deletes $Fair0 during the read pass while $Fair0/$Fair1/$MixL2 are all ready ->
         // Acceptor spy must observe ONLY $Fair1 and $MixL2 with share=2, remaining 2->1, and 2-element $batch on call 0
         $SpyCalls = [];
         $SpySelect = null;
         $SpyAcceptor = new class ($SpyCalls, $SpySelect) implements WPIConnections, Acceptor {
            /** @var list<array{id:int,share:int,remaining:int,batchCount:int}> */
            private array $calls;
            private mixed $SelectRef;
            /** @param list<array{id:int,share:int,remaining:int,batchCount:int}> $calls */
            public function __construct (array &$calls, mixed &$SelectRef)
            {
               $this->calls = &$calls;
               $this->SelectRef = &$SelectRef;
            }
            public function connect (): bool { return false; }
            public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
            {
               $this->calls[] = [
                  'id' => is_resource($Socket) ? (int) $Socket : 0,
                  'share' => $share,
                  'remaining' => $remaining,
                  'batchCount' => count($batch),
               ];
               if ($remaining <= 1 && $this->SelectRef instanceof Select) {
                  $this->SelectRef->loop = false;
               }

               return true;
            }
         };
         $SpySelect = new Select($SpyAcceptor);
         $SpyPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($SpyPair === false) {
            throw new RuntimeException('Could not open read-pass spy socket pair.');
         }
         [$SpyR, $SpyW] = $SpyPair;
         $Sockets[] = $SpyR;
         $Sockets[] = $SpyW;
         stream_set_blocking($SpyR, false);
         stream_set_blocking($SpyW, false);
         $DropPkg = new class ($SpySelect, $Fair0) implements WPIPackages {
            private Select $Loop;
            /** @var mixed */
            private mixed $Target;
            public function __construct (Select $Loop, mixed $Target)
            {
               $this->Loop = $Loop;
               $this->Target = $Target;
            }
            public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
            {
               @fread($Socket, 16);
               $this->Loop->del($this->Target, Select::EVENT_CONNECT);

               return true;
            }
            public function writing (&$Socket, null|int $length = null): bool { return true; }
            public function read (&$Socket): void {}
            public function write (&$Socket, null|int $length = null): bool { return true; }
         };
         $SpySelect->add($Fair0, Select::EVENT_CONNECT, true);
         $SpySelect->add($Fair1, Select::EVENT_CONNECT, true);
         $SpySelect->add($MixL2, Select::EVENT_CONNECT, true);
         $SpySelect->add($SpyR, Select::EVENT_READ, $DropPkg);
         $SpyClients = [
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         fwrite($SpyW, 'x');
         usleep(25_000);
         $SpySelect->defer((int) hrtime(true) + 100_000_000, static function () use ($SpySelect): void {
            $SpySelect->loop = false;
         });
         $SpySelect->loop();
         $selectPrefilterOk = $SpyCalls === [
            ['id' => (int) $Fair1, 'share' => 2, 'remaining' => 2, 'batchCount' => 2],
            ['id' => (int) $MixL2, 'share' => 2, 'remaining' => 1, 'batchCount' => 0],
         ];
         foreach ($SpyClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         $SpySelect->destroy();
         $FourMixSelect->destroy();

         // @ Nested receive() inside a 2-TLS multi-share wave WITH an idle 3rd TLS listener in $Server->listening
         //   preserves outer listener/secure AND $secureServed AND $waveSecure (wiping $waveSecure would drop L2 to 1)
         $NestServer = new TCP_Server_CLI(Mode: Modes::Test);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($NestServer, $Fair0);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($NestServer, [0 => $Fair0, 1 => $Fair1, 2 => $MixL2, 3 => $MixL3]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($NestServer, [
            (int) $Fair0 => ['index' => 0, 'secure' => false],
            (int) $Fair1 => ['index' => 1, 'secure' => true],
            (int) $MixL2 => ['index' => 2, 'secure' => true],
            (int) $MixL3 => ['index' => 3, 'secure' => true],
         ]);
         $NestedReg = new class ($NestServer, $Fair0) extends Connections {
            /** @var mixed */
            private mixed $innerSocket;
            private bool $nestedOnce = false;
            public function __construct (TCP_Server_CLI &$Server, mixed $InnerSocket)
            {
               parent::__construct($Server);
               $this->innerSocket = $InnerSocket;
            }
            protected function admit ($Socket): null|string
            {
               $result = parent::admit($Socket);
               if ($this->nestedOnce === false) {
                  $this->nestedOnce = true;
                  $this->receive($this->innerSocket);
               }

               return $result;
            }
         };
         $NestSelect = new Select($NestedReg);
         TCP_Server_CLI::$Event = $NestSelect;
         TCP_Server_CLI::$maxPendingHandshakes = 4;
         $NestClients = [
            stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
            stream_socket_client("tcp://{$fairAddr0}", $c, $m, 1.0, STREAM_CLIENT_CONNECT),
         ];
         usleep(25_000);
         $NestedReg->receive($Fair1, 3, 3, [$Fair1, $MixL2, $Fair0]);
         $NestedReg->receive($MixL2, 3, 2);
         $nestedL1Secure = 0;
         $nestedL2Secure = 0;
         $nestedL0Plain = 0;
         foreach (Connections::$Connections as $Conn) {
            if ($Conn->listener === 1 && $Conn->handshaking === true) {
               $nestedL1Secure++;
            }
            else if ($Conn->listener === 2 && $Conn->handshaking === true) {
               $nestedL2Secure++;
            }
            else if ($Conn->listener === 0 && $Conn->handshaking === false) {
               $nestedL0Plain++;
            }
         }
         foreach ($NestClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         $NestSelect->destroy();

         // @ Direct nested connect() inside a 3-TLS wave preserves outer $secureServed/$waveSecure via $inConnect
         $DirectNestServer = new TCP_Server_CLI(Mode: Modes::Test);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($DirectNestServer, $Fair1);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($DirectNestServer, [0 => $Fair1, 1 => $MixL2, 2 => $MixL3]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($DirectNestServer, [
            (int) $Fair1 => ['index' => 0, 'secure' => true],
            (int) $MixL2 => ['index' => 1, 'secure' => true],
            (int) $MixL3 => ['index' => 2, 'secure' => true],
         ]);
         $DirectNestReg = new class ($DirectNestServer) extends Connections {
            private bool $nestedOnce = false;
            protected function admit ($Socket): null|string
            {
               $result = parent::admit($Socket);
               if ($this->nestedOnce === false) {
                  $this->nestedOnce = true;
                  $this->connect();
               }

               return $result;
            }
         };
         $DirectNestSelect = new Select($DirectNestReg);
         TCP_Server_CLI::$Event = $DirectNestSelect;
         TCP_Server_CLI::$maxPendingHandshakes = 6;
         $DirectNestClients = [];
         for ($i = 0; $i < 4; $i++) {
            $DirectNestClients[] = stream_socket_client("tcp://{$fairAddr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         for ($i = 0; $i < 2; $i++) {
            $DirectNestClients[] = stream_socket_client("tcp://{$mixAddr2}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
            $DirectNestClients[] = stream_socket_client("tcp://{$mixAddr3}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         }
         usleep(25_000);
         $DirectNestReg->receive($Fair1, 3, 3, [$Fair1, $MixL2, $MixL3]);
         $DirectNestReg->receive($MixL2, 3, 2);
         $DirectNestReg->receive($MixL3, 3, 1);
         $directNestSplit = [0 => 0, 1 => 0, 2 => 0];
         foreach (Connections::$Connections as $Conn) {
            $directNestSplit[$Conn->listener] = ($directNestSplit[$Conn->listener] ?? 0) + 1;
         }
         foreach ($DirectNestClients as $C) {
            if (is_resource($C)) {
               @fclose($C);
            }
         }
         $ClearConnections();
         $DrainBacklog($Fair0, $Fair1, $MixL2, $MixL3);
         $DirectNestSelect->destroy();
         $FairSelect->destroy();
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$maxPendingHandshakes = $oldMaxHandshakes;

         yield assert(
            assertion: $limit4 === Select::CAPACITY - 5
               && $classifyBelow === null
               && $classifyAt === 'headroom'
               && $satAfterL0 === true
               && $satAfterL1Drain === true
               && $satAfterL0Drain === false
               && $singleWave === [0 => 2, 1 => 2]
               && $cursorWaves === [[0 => 1, 1 => 0], [0 => 0, 1 => 1]]
               && $reclaimSplit === [0 => 5, 1 => 5]
               && $zeroBudgetSplit === [0 => 1, 1 => 1]
               && $partialBudgetSplit === [0 => 1, 1 => 1]
               && $slowLingerSplit === [0 => 5, 1 => 5]
               && $tlsFairSplit === [0 => 1, 1 => 1]
               && $soleTlsAdmitted === 2
               && $FourMixWaves === [[1 => 3, 2 => 3], [1 => 3, 2 => 3]]
               && $skipIdx0Tls === [1 => 3, 2 => 3]
               && $partialReadyTls === 6
               && $abortedWaveTls === [1 => 3, 2 => 3]
               && $overflowSafeOk
               && $selectLoopBatchTls === 6
               && $selectPrefilterOk
               && $nestedL1Secure === 2
               && $nestedL2Secure === 2
               && $nestedL0Plain === 1
               && $directNestSplit === [0 => 4, 1 => 1, 2 => 1],
            description: 'Multi-listener headroom limit/classify(), saturation isolation, exact fair split, cursor rotation, $budget===0/partial/$Lingering/$SlowLingering fairness, Select::loop() pre-filter/$batch handoff, aborted-wave/overflow/nested receive() & connect() isolation hold'
         );

         // # 3) Admitted listener-1 connection uses Server::$Decoders[1] across reading() AND pipelined relay() while keeping $Connection->Decoder === null (Tier 2c)
         $decodedCalls = 0;
         $CustomDecoder = new class ($decodedCalls) implements Decoder {
            private int $count;
            public function __construct (int &$count)
            {
               $this->count = &$count;
            }
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               $this->count++;
               if ($size < 2) {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               $Package->consumed = 2;

               return States::Complete;
            }
         };
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [1 => $CustomDecoder];
         TCP_Server_CLI::$Encoder = null;
         SAPI::$Handler = static fn (): string => 'ok';

         $AdmitServer = new TCP_Server_CLI(Mode: Modes::Test);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($AdmitServer, $Listener0);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($AdmitServer, [0 => $Listener0, 1 => $Listener1]);
         new ReflectionProperty(TCP_Server_CLI::class, 'listening')->setValue($AdmitServer, [
            (int) $Listener0 => ['index' => 0, 'secure' => false],
            (int) $Listener1 => ['index' => 1, 'secure' => false],
         ]);
         $AdmitReg = new Connections($AdmitServer);
         $AdmitSelect = new Select($AdmitReg);
         TCP_Server_CLI::$Event = $AdmitSelect;

         $Client3 = stream_socket_client("tcp://{$addr1}", $c, $m, 1.0, STREAM_CLIENT_CONNECT);
         if ($Client3 === false) {
            throw new RuntimeException('Could not connect to listener 1 for decoder test.');
         }
         $Clients[] = $Client3;
         usleep(25_000);
         $AdmitReg->receive($Listener1);
         $admittedList = array_values(Connections::$Connections);
         $Admitted3 = $admittedList[0] ?? null;
         $admittedOk = $Admitted3 instanceof Connection
            && $Admitted3->listener === 1
            && $Admitted3->Decoder === null;
         $tier2cScore = 0;
         $pipelinedReply = '';
         if ($Admitted3 instanceof Connection) {
            // Age silently by 10s so Tier 2(c) probe scores it reclaimable (< 0)
            $oldTime = time() - 10;
            new ReflectionProperty(Connection::class, 'started')->setValue($Admitted3, $oldTime);
            new ReflectionProperty(Packages::class, 'startedNS')->setValue($Admitted3, 0);
            /** @var Closure(Connection, int, int, int): int $Probe */
            $Probe = new ReflectionMethod(Connection::class, 'probe')->invoke(null);
            $tier2cScore = $Probe($Admitted3, time(), (int) hrtime(true), 2);

            // Send two pipelined 2-byte frames so frame 1 runs reading() and frame 2 runs relay()
            fwrite($Client3, "a\nb\n");
            usleep(20_000);
            $AdmittedSocket = $Admitted3->Socket;
            if (is_resource($AdmittedSocket)) {
               $Admitted3->reading($AdmittedSocket);
            }
            stream_set_blocking($Client3, false);
            usleep(10_000);
            $pipelinedReply = (string) fread($Client3, 64);
         }
         $decoderAfterPipeline = $Admitted3 instanceof Connection && $Admitted3->Decoder === null;
         $ClearConnections();
         $AdmitSelect->destroy();
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }

         yield assert(
            assertion: $admittedOk
               && $tier2cScore < 0
               && $decodedCalls === 2
               && $pipelinedReply === 'okok'
               && $decoderAfterPipeline,
            description: 'Admitted listener-1 connection dispatches Server::$Decoders[1] across reading() and pipelined relay() while keeping $Connection->Decoder === null for Tier 2(c) reclamation'
         );

         // # 4) pause(), resume() (partial rollback + success), close(), port: 0 multi-worker, listen() alias collision, describe()/advertise()/status.php
         $StubLoop = new class implements Events, Loops, Scheduler {
            /** @var list<array{op:string,id:int}> */
            public array $ops = [];
            public int $refuseId = 0;
            public function add ($Socket, int $flag, $payload): bool
            {
               $id = (int) $Socket;
               $this->ops[] = ['op' => 'add', 'id' => $id];

               return $id !== $this->refuseId;
            }
            public function del ($Socket, int $flag): bool
            {
               $this->ops[] = ['op' => 'del', 'id' => (int) $Socket];

               return true;
            }
            public function loop (): void {}
            public function destroy (): void {}
            public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool { return false; }
            public function defer (float|int $deadline, Closure $Callback): int { return 0; }
            public function cancel (int $ID): bool { return false; }
            public function interrupt (Fiber $Fiber, Throwable $Throwable): bool { return false; }
         };
         $StubLoop->refuseId = (int) $Listener1;

         $CtrlServer = new TCP_Server_CLI(Mode: Modes::Test);
         TCP_Server_CLI::$Event = $StubLoop;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($CtrlServer, $Listener0);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($CtrlServer, [0 => $Listener0, 1 => $Listener1]);
         new ReflectionProperty(TCP_Server_CLI::class, 'Status')->setValue($CtrlServer, Status::Paused);
         new ReflectionProperty(Process::class, 'master')->setValue($CtrlServer->Process, posix_getppid());

         $resumedFail = $CtrlServer->resume();
         $rolledBack = $StubLoop->ops === [
            ['op' => 'add', 'id' => (int) $Listener0],
            ['op' => 'add', 'id' => (int) $Listener1],
            ['op' => 'del', 'id' => (int) $Listener0],
         ];

         // Now allow resume() to succeed, then pause() both sockets, then close() fresh sockets
         $StubLoop->refuseId = 0;
         $StubLoop->ops = [];
         $resumedOk = $CtrlServer->resume();
         $resumeOps = $StubLoop->ops;

         $StubLoop->ops = [];
         $pausedOk = $CtrlServer->pause();
         $pauseOps = $StubLoop->ops;

         $CloseA = stream_socket_server('tcp://127.0.0.1:0');
         $CloseB = stream_socket_server('tcp://127.0.0.1:0');
         if ($CloseA === false || $CloseB === false) {
            throw new RuntimeException('Could not bind close test sockets.');
         }
         $CloseServer = new TCP_Server_CLI(Mode: Modes::Test);
         TCP_Server_CLI::$Event = $StubLoop;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($CloseServer, $CloseA);
         new ReflectionProperty(TCP_Server_CLI::class, 'Sockets')->setValue($CloseServer, [0 => $CloseA, 1 => $CloseB]);
         $CloseServer->close();
         $closedBoth = is_resource($CloseA) === false && is_resource($CloseB) === false;

         yield assert(
            assertion: $resumedFail === false && $rolledBack
               && $resumedOk === true && $CtrlServer->Status === Status::Paused
               && $resumeOps === [['op' => 'add', 'id' => (int) $Listener0], ['op' => 'add', 'id' => (int) $Listener1]]
               && $pausedOk === true
               && $pauseOps === [['op' => 'del', 'id' => (int) $Listener0], ['op' => 'del', 'id' => (int) $Listener1]]
               && $closedBoth,
            description: 'resume() rolls back on partial refusal and adds all listeners on success; pause() removes all; close() closes all'
         );

         // @ listen() partial bind failure + port: 0 multi-worker pinning + runtime alias collision (127.0.0.1 vs 127.1)
         $portA = $Reserve();
         $Blocker = stream_socket_server(
            'tcp://127.0.0.1:0',
            $ec,
            $em,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['so_reuseport' => false]])
         );
         if ($Blocker === false) {
            throw new RuntimeException('Could not bind blocker socket.');
         }
         $Sockets[] = $Blocker;
         $blockerName = (string) stream_socket_get_name($Blocker, false);
         $portB = (int) substr($blockerName, (int) strrpos($blockerName, ':') + 1);

         $ListenMethod = new ReflectionMethod(TCP_Server_CLI::class, 'listen');
         $ListenersProp = new ReflectionProperty(TCP_Server_CLI::class, 'Listeners');
         $PoolProp = new ReflectionProperty(TCP_Server_CLI::class, 'pool');

         $FailServer = new TCP_Server_CLI(Mode: Modes::Test);
         $FailServer->configure(new Configs(
            host: '127.0.0.1', port: $portA, workers: 2, Listeners: [new Listener(port: $portB)]
         ));
         $FailConnections = new Connections($FailServer);
         TCP_Server_CLI::$Event = new Select($FailConnections);
         $listenOk = $ListenMethod->invoke($FailServer);
         $VerifyA = @stream_socket_server(
            "tcp://127.0.0.1:{$portA}",
            $ec,
            $em,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['so_reuseport' => false]])
         );
         $portAReleased = is_resource($VerifyA);
         if (is_resource($VerifyA)) {
            fclose($VerifyA);
         }

         // @ port: 0 with workers: 2 pins sibling workers of each listener to the same kernel-assigned port
         $EphServer = new TCP_Server_CLI(Mode: Modes::Test);
         $EphServer->configure(new Configs(
            host: '127.0.0.1', port: 0, workers: 2, Listeners: [new Listener(port: 0)]
         ));
         $ephOk = $ListenMethod->invoke($EphServer);
         /** @var array<int,resource> $ephFds */
         $ephFds = $ListenersProp->getValue($EphServer);
         /** @var array<int,list<int>> $ephPool */
         $ephPool = $PoolProp->getValue($EphServer);
         $ephPinned = $ephOk
            && count($ephPool[0] ?? []) === 2
            && count($ephPool[1] ?? []) === 2
            && stream_socket_get_name($ephFds[$ephPool[0][0]], false) === stream_socket_get_name($ephFds[$ephPool[0][1]], false)
            && stream_socket_get_name($ephFds[$ephPool[1][0]], false) === stream_socket_get_name($ephFds[$ephPool[1][1]], false)
            && stream_socket_get_name($ephFds[$ephPool[0][0]], false) !== stream_socket_get_name($ephFds[$ephPool[1][0]], false);
         foreach ($ephFds as $Fd) {
            is_resource($Fd) && fclose($Fd);
         }
         $ListenersProp->setValue($EphServer, []);
         $PoolProp->setValue($EphServer, []);

         // @ Runtime alias collision: 127.0.0.1 vs 127.1 on same port fails closed in listen()
         $aliasPort = $Reserve();
         $AliasServer = new TCP_Server_CLI(Mode: Modes::Test);
         $AliasServer->configure(new Configs(
            host: '127.0.0.1', port: $aliasPort, workers: 1, Listeners: [new Listener(host: '127.1', port: $aliasPort)]
         ));
         $aliasRejected = $ListenMethod->invoke($AliasServer) === false
            && $ListenersProp->getValue($AliasServer) === [];

         // @ describe(), advertise() and commands/status.php output with IPv4 + IPv6 listeners
         $BannerServer = new TCP_Server_CLI(Mode: Modes::Foreground);
         $BannerServer->configure(new Configs(
            host: '127.0.0.1',
            port: 8080,
            workers: 2,
            Listeners: [new Listener(host: '::1', port: 8443, secure: ['verify_peer' => false])]
         ));
         /** @var array<string,mixed> $described */
         $described = new ReflectionMethod(TCP_Server_CLI::class, 'describe')->invoke($BannerServer);
         $describedListeners = $described['listeners'] ?? null;
         $adMessages = [];
         Logger::$Tap = new class ($adMessages) extends Handler {
            /** @var array<int,string> */
            private array $captured;
            /** @param array<int,string> $messages */
            public function __construct (array &$messages)
            {
               parent::__construct();
               $this->captured = &$messages;
            }
            protected function write (string $formatted, Record $Record): bool
            {
               $this->captured[] = $Record->message;

               return true;
            }
         };
         Display::show(Display::MESSAGE);
         try {
            $BannerServer->advertise();
         }
         finally {
            Display::show(Display::NONE);
            Logger::$Tap = $OldTap;
         }
         $adBanner = implode("\n", $adMessages);

         $StatusCmd = require BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Interfaces/TCP_Server_CLI/commands/status.php';
         $StatusCmd->context = static fn (Closure $Fn): mixed => $Fn->call($BannerServer);
         $MemStream = fopen('php://memory', 'w+b');
         $Output = CLI->Terminal->Output;
         $OldOutStream = $Output->stream;
         $statusText = '';
         if (is_resource($MemStream)) {
            try {
               $Output->stream = $MemStream;
               $StatusCmd->run();
               rewind($MemStream);
               $statusText = (string) stream_get_contents($MemStream);
            }
            finally {
               $Output->stream = $OldOutStream;
               fclose($MemStream);
            }
         }

         yield assert(
            assertion: $listenOk === false
               && $ListenersProp->getValue($FailServer) === []
               && $PoolProp->getValue($FailServer) === []
               && $portAReleased
               && $ephPinned
               && $aliasRejected
               && $describedListeners === [
                  ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'tcp'],
                  ['host' => '::1', 'port' => 8443, 'scheme' => 'tcp'],
               ]
               && str_contains($adBanner, 'tcp://127.0.0.1:8080')
               && str_contains($adBanner, 'tcp://[::1]:8443')
               && str_contains($statusText, 'tcp://127.0.0.1:8080, tcp://[::1]:8443'),
            description: 'listen() fails closed on bind error or alias collision, pins port: 0 siblings, and describe()/advertise()/status.php render all listeners'
         );

         // # 5) PID-owned release() protects master's sealed TLS artifact from forked children
         $credDir = sys_get_temp_dir() . '/bootgly-tls-test-owner-' . getmypid() . '-' . bin2hex(random_bytes(4));
         mkdir($credDir, 0700, true);
         $tempDirs[] = $credDir;
         $credFile = "{$credDir}/certificate.pem";
         file_put_contents($credFile, 'dummy-cert');
         $HandleForeign = fopen($credFile, 'rb');
         $ReleaseMethod = new ReflectionMethod(TCP_Server_CLI::class, 'release');
         $ReleaseMethod->invoke($BannerServer, [
            'directory' => $credDir,
            'files' => [$credFile],
            'handles' => is_resource($HandleForeign) ? [$HandleForeign] : [],
            'owner' => posix_getpid() + 1
         ]);
         $foreignPreserved = is_resource($HandleForeign) === false && file_exists($credFile) && is_dir($credDir);

         $HandleOwner = fopen($credFile, 'rb');
         $ReleaseMethod->invoke($BannerServer, [
            'directory' => $credDir,
            'files' => [$credFile],
            'handles' => is_resource($HandleOwner) ? [$HandleOwner] : [],
            'owner' => posix_getpid()
         ]);
         $ownerCleaned = is_resource($HandleOwner) === false && file_exists($credFile) === false && is_dir($credDir) === false;

         yield assert(
            assertion: $foreignPreserved && $ownerCleaned,
            description: 'release() closes inherited handles without deleting foreign-PID directories and unlinks only owner-PID artifacts'
         );

         // # 6) Hardened SCM_RIGHTS relay()/receive(): 211 FDs, real relay() >36 KiB framing, 2-byte short head,
         //      ephemeral port: 0 reload (positive + sibling mismatch), cross-listener collision, non-list resources,
         //      and AF_UNIX/host validate() rejection
         if (function_exists('socket_sendmsg') && function_exists('pcntl_fork')) {
            $p0 = $Reserve();
            $p1 = $Reserve();
            $pWrong = $Reserve();

            $RelayMethod = new ReflectionMethod(TCP_Server_CLI::class, 'relay');
            $ReceiveMethod = new ReflectionMethod(TCP_Server_CLI::class, 'receive');
            $ValidateMethod = new ReflectionMethod(TCP_Server_CLI::class, 'validate');
            $ReapChild = static function (int $pid) use (&$relayPIDs): void {
               if ($pid > 1) {
                  $w = pcntl_waitpid($pid, $st);
                  if ($w === $pid || $w === -1) {
                     unset($relayPIDs[$pid]);
                  }
               }
            };

            // ! 2 listeners × 105 workers = 210 listener FDs + state.lock = 211 FDs (> 200 batch size → 2 batches)
            $Sender = new TCP_Server_CLI(Mode: Modes::Test);
            $Sender->configure(new Configs(
               host: '127.0.0.1', port: $p0, workers: 105, Listeners: [new Listener(port: $p1)]
            ));
            $tempFiles[] = $Sender->Process->State->pidLockFile;
            $SenderConnections = new Connections($Sender);
            TCP_Server_CLI::$Event = new Select($SenderConnections);
            $Sender->Process->State->lock();
            $senderBound = $ListenMethod->invoke($Sender);
            $relayed = $senderBound && $RelayMethod->invoke($Sender);
            $relayPID = (int) getenv('BOOTGLY_RELOAD_HANDOFF_PID');
            if ($relayPID > 1) {
               $relayPIDs[$relayPID] = true;
            }
            foreach ($ListenersProp->getValue($Sender) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($Sender, []);
            $PoolProp->setValue($Sender, []);
            $Sender->Process->State->detach();

            $Receiver = new TCP_Server_CLI(Mode: Modes::Test);
            $Receiver->configure(new Configs(
               host: '127.0.0.1', port: $p0, workers: 2, Listeners: [new Listener(port: $p1)]
            ));
            $received = $relayed && $ReceiveMethod->invoke($Receiver) === true;
            $ReapChild($relayPID);

            /** @var array<int,resource> $recListeners */
            $recListeners = $ListenersProp->getValue($Receiver);
            /** @var array<int,list<int>> $recPool */
            $recPool = $PoolProp->getValue($Receiver);
            $portsOk = count($recListeners) === 4
               && count($recPool) === 2
               && count($recPool[0] ?? []) === 2
               && count($recPool[1] ?? []) === 2;
            if ($portsOk) {
               foreach ($recPool[0] as $k) {
                  $portsOk = $portsOk && $ValidateMethod->invoke($Receiver, $recListeners[$k], $p0, '127.0.0.1') === true;
               }
               foreach ($recPool[1] as $k) {
                  $portsOk = $portsOk && $ValidateMethod->invoke($Receiver, $recListeners[$k], $p1, '127.0.0.1') === true;
               }
            }
            // @ Host-mismatch and AF_UNIX `:port`-suffix validation reject non-matching descriptors
            $hostMismatchRejected = $portsOk
               && $ValidateMethod->invoke($Receiver, $recListeners[$recPool[0][0]], $p0, '127.0.0.2') === false;
            $unixDir = sys_get_temp_dir() . '/bootgly-unix-val-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($unixDir, 0700, true);
            $tempDirs[] = $unixDir;
            $unixPath = "{$unixDir}/127.0.0.1:{$p0}";
            $tempFiles[] = $unixPath;
            $UnixSock = stream_socket_server("unix://{$unixPath}");
            if ($UnixSock === false) {
               throw new RuntimeException('Could not open AF_UNIX validation test socket.');
            }
            $Sockets[] = $UnixSock;
            $unixRejected = $ValidateMethod->invoke($Receiver, $UnixSock, $p0, '127.0.0.1') === false
               && $ValidateMethod->invoke($Receiver, $UnixSock, 0) === false;

            // @ A changed listener list is taken: the primary is kept, the listener that left is closed
            $relayed2 = $received && $RelayMethod->invoke($Receiver);
            $relayPID2 = (int) getenv('BOOTGLY_RELOAD_HANDOFF_PID');
            if ($relayPID2 > 1) {
               $relayPIDs[$relayPID2] = true;
            }
            foreach ($recListeners as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($Receiver, []);
            $PoolProp->setValue($Receiver, []);
            $Receiver->Process->State->detach();

            $Mismatched = new TCP_Server_CLI(Mode: Modes::Test);
            $Mismatched->configure(new Configs(
               host: '127.0.0.1', port: $p0, workers: 2, Listeners: [new Listener(port: $pWrong)]
            ));
            $changeTaken = $relayed2
               && $ReceiveMethod->invoke($Mismatched) === true
               && array_keys($PoolProp->getValue($Mismatched)) === [0]
               && count($ListenersProp->getValue($Mismatched)) === 2;
            foreach ($ListenersProp->getValue($Mismatched) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($Mismatched, []);
            $PoolProp->setValue($Mismatched, []);
            $Mismatched->Process->State->detach();
            $ReapChild($relayPID2);
            $Receiver->Process->State->clean();

            // @ Ephemeral port: 0 reload succeeds and pins sibling workers to the same kernel-assigned port
            $EphSender = new TCP_Server_CLI(Mode: Modes::Test);
            $EphSender->configure(new Configs(
               host: '127.0.0.1', port: 0, workers: 2, Listeners: [new Listener(port: 0)]
            ));
            $tempFiles[] = $EphSender->Process->State->pidLockFile;
            $EphSender->Process->State->lock();
            $ephRelayed = $ListenMethod->invoke($EphSender) && $RelayMethod->invoke($EphSender);
            $ephPID = (int) getenv('BOOTGLY_RELOAD_HANDOFF_PID');
            if ($ephPID > 1) {
               $relayPIDs[$ephPID] = true;
            }
            foreach ($ListenersProp->getValue($EphSender) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($EphSender, []);
            $PoolProp->setValue($EphSender, []);
            $EphSender->Process->State->detach();

            $EphReceiver = new TCP_Server_CLI(Mode: Modes::Test);
            $EphReceiver->configure(new Configs(
               host: '127.0.0.1', port: 0, workers: 2, Listeners: [new Listener(port: 0)]
            ));
            $ephReceived = $ephRelayed && $ReceiveMethod->invoke($EphReceiver) === true;
            $ReapChild($ephPID);
            foreach ($ListenersProp->getValue($EphReceiver) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($EphReceiver, []);
            $PoolProp->setValue($EphReceiver, []);
            $EphReceiver->Process->State->clean();

            // @ Real relay() -> receive() with > 36,544-byte batch-0 JSON exercises relay()'s 32 KiB head + tail send loop
            $bigUser = str_repeat('u', 40_000);
            $BigRelaySender = new TCP_Server_CLI(Mode: Modes::Test);
            $BigRelaySender->configure(new Configs(
               host: '127.0.0.1', port: $p0, workers: 1, user: $bigUser
            ));
            $tempFiles[] = $BigRelaySender->Process->State->pidLockFile;
            $BigRelaySender->Process->State->lock();
            $bigRelayed = $ListenMethod->invoke($BigRelaySender) && $RelayMethod->invoke($BigRelaySender);
            $bigRelayPID = (int) getenv('BOOTGLY_RELOAD_HANDOFF_PID');
            if ($bigRelayPID > 1) {
               $relayPIDs[$bigRelayPID] = true;
            }
            foreach ($ListenersProp->getValue($BigRelaySender) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($BigRelaySender, []);
            $PoolProp->setValue($BigRelaySender, []);
            $BigRelaySender->Process->State->detach();

            $BigRelayReceiver = new TCP_Server_CLI(Mode: Modes::Test);
            $BigRelayReceiver->configure(new Configs(
               host: '127.0.0.1', port: $p0, workers: 1, user: $bigUser
            ));
            $bigRelayHandled = $bigRelayed && $ReceiveMethod->invoke($BigRelayReceiver) === true;
            $ReapChild($bigRelayPID);
            foreach ($ListenersProp->getValue($BigRelayReceiver) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($BigRelayReceiver, []);
            $PoolProp->setValue($BigRelayReceiver, []);
            $BigRelayReceiver->Process->State->clean();

            // @ Non-list `resources` JSON object is rejected cleanly via $Abort (no uncaught ErrorException)
            $badDir = sys_get_temp_dir() . '/bootgly-bad-handoff-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($badDir, 0700, true);
            $tempDirs[] = $badDir;
            $badSockPath = "{$badDir}/handoff.sock";
            $tempFiles[] = $badSockPath;
            $badToken = bin2hex(random_bytes(32));
            $BadServerSock = stream_socket_server("unix://{$badSockPath}");
            $DummyFD = stream_socket_server('tcp://127.0.0.1:0');
            if ($BadServerSock === false || $DummyFD === false) {
               throw new RuntimeException('Could not open bad-handoff unix test socket.');
            }
            $Sockets[] = $BadServerSock;
            $Sockets[] = $DummyFD;

            $badChild = pcntl_fork();
            if ($badChild === 0) {
               $Accepted = @stream_socket_accept($BadServerSock, 3);
               fclose($BadServerSock);
               if (is_resource($Accepted)) {
                  @fread($Accepted, 65);
                  $Ctrl = socket_import_stream($Accepted);
                  if ($Ctrl !== false) {
                     $badPayload = (string) json_encode([
                        'batch' => 0,
                        'batches' => 1,
                        'contract' => [
                           'host' => '127.0.0.1',
                           'port' => $p0,
                           'listeners' => [['host' => '127.0.0.1', 'port' => $p0]],
                           'user' => null,
                           'group' => null,
                           'mode' => Modes::Test->value,
                        ],
                        'resources' => ['assoc_key' => 'listener.0.0']
                     ]);
                     $frame = pack('N', strlen($badPayload)) . $badPayload;
                     @socket_sendmsg($Ctrl, [
                        'iov' => [$frame],
                        'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$DummyFD]]]
                     ], 0);
                  }
                  fclose($Accepted);
               }
               fclose($DummyFD);
               exit(0);
            }
            $relayPIDs[$badChild] = true;
            putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$badSockPath}");
            putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$badToken}");
            putenv("BOOTGLY_RELOAD_HANDOFF_PID={$badChild}");
            $BadReceiver = new TCP_Server_CLI(Mode: Modes::Test);
            $BadReceiver->configure(new Configs(host: '127.0.0.1', port: $p0, workers: 1));
            $nonListRejected = $ReceiveMethod->invoke($BadReceiver) === false;
            $ReapChild($badChild);

            // @ Ephemeral port: 0 sibling mismatch (2 workers on 2 different ephemeral ports) fails closed
            $ephBadDir = sys_get_temp_dir() . '/bootgly-ephbad-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($ephBadDir, 0700, true);
            $tempDirs[] = $ephBadDir;
            $ephBadSockPath = "{$ephBadDir}/handoff.sock";
            $tempFiles[] = $ephBadSockPath;
            $ephBadToken = bin2hex(random_bytes(32));
            $EphBadServerSock = stream_socket_server("unix://{$ephBadSockPath}");
            $DiffFD0 = stream_socket_server('tcp://127.0.0.1:0');
            $DiffFD1 = stream_socket_server('tcp://127.0.0.1:0');
            if ($EphBadServerSock === false || $DiffFD0 === false || $DiffFD1 === false) {
               throw new RuntimeException('Could not open ephemeral-mismatch test sockets.');
            }
            $Sockets[] = $EphBadServerSock;
            $Sockets[] = $DiffFD0;
            $Sockets[] = $DiffFD1;
            $EphBadReceiver = new TCP_Server_CLI(Mode: Modes::Test);
            $EphBadReceiver->configure(new Configs(host: '127.0.0.1', port: 0, workers: 2));
            $tempFiles[] = $EphBadReceiver->Process->State->pidLockFile;
            $EphBadReceiver->Process->State->lock();
            $EphBadLock = $EphBadReceiver->Process->State->export();
            if (is_resource($EphBadLock) === false) {
               throw new RuntimeException('Could not export lock for ephemeral-mismatch test.');
            }
            $ephBadChild = pcntl_fork();
            if ($ephBadChild === 0) {
               $Accepted = @stream_socket_accept($EphBadServerSock, 3);
               fclose($EphBadServerSock);
               if (is_resource($Accepted)) {
                  @fread($Accepted, 65);
                  $Ctrl = socket_import_stream($Accepted);
                  if ($Ctrl !== false) {
                     $payload = (string) json_encode([
                        'batch' => 0,
                        'batches' => 1,
                        'contract' => [
                           'host' => '127.0.0.1',
                           'port' => 0,
                           'listeners' => [['host' => '127.0.0.1', 'port' => 0]],
                           'user' => null,
                           'group' => null,
                           'mode' => Modes::Test->value,
                        ],
                        'resources' => ['state.lock', 'listener.0.0', 'listener.0.1']
                     ]);
                     $frame = pack('N', strlen($payload)) . $payload;
                     @socket_sendmsg($Ctrl, [
                        'iov' => [$frame],
                        'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$EphBadLock, $DiffFD0, $DiffFD1]]]
                     ], 0);
                     @fread($Accepted, 2);
                  }
                  fclose($Accepted);
               }
               fclose($EphBadLock);
               fclose($DiffFD0);
               fclose($DiffFD1);
               exit(0);
            }
            $relayPIDs[$ephBadChild] = true;
            $EphBadReceiver->Process->State->detach();
            putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$ephBadSockPath}");
            putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$ephBadToken}");
            putenv("BOOTGLY_RELOAD_HANDOFF_PID={$ephBadChild}");
            $ephMismatchRejected = $ReceiveMethod->invoke($EphBadReceiver) === false;
            $ReapChild($ephBadChild);
            $EphBadReceiver->Process->State->clean();

            // @ Cross-listener reload collision: listener.0.0 and listener.1.0 bound to the same port fails closed
            $crossDir = sys_get_temp_dir() . '/bootgly-cross-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($crossDir, 0700, true);
            $tempDirs[] = $crossDir;
            $crossSockPath = "{$crossDir}/handoff.sock";
            $tempFiles[] = $crossSockPath;
            $crossToken = bin2hex(random_bytes(32));
            $CrossServerSock = stream_socket_server("unix://{$crossSockPath}");
            $ReuseCtx = stream_context_create(['socket' => ['so_reuseport' => true]]);
            $SameFD0 = stream_socket_server('tcp://127.0.0.1:0', $ec, $em, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ReuseCtx);
            if ($CrossServerSock === false || $SameFD0 === false) {
               throw new RuntimeException('Could not open cross-collision test sockets.');
            }
            $samePortName = (string) stream_socket_get_name($SameFD0, false);
            $samePort = (int) substr($samePortName, (int) strrpos($samePortName, ':') + 1);
            $SameFD1 = stream_socket_server(
               "tcp://127.0.0.1:{$samePort}",
               $ec,
               $em,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create(['socket' => ['so_reuseport' => true]])
            );
            if ($SameFD1 === false) {
               throw new RuntimeException('Could not bind second SO_REUSEPORT socket for cross-collision test.');
            }
            $Sockets[] = $CrossServerSock;
            $Sockets[] = $SameFD0;
            $Sockets[] = $SameFD1;
            $CrossReceiver = new TCP_Server_CLI(Mode: Modes::Test);
            $CrossReceiver->configure(new Configs(
               host: '127.0.0.1', port: 0, workers: 1, Listeners: [new Listener(port: 0)]
            ));
            $tempFiles[] = $CrossReceiver->Process->State->pidLockFile;
            $CrossReceiver->Process->State->lock();
            $CrossLock = $CrossReceiver->Process->State->export();
            if (is_resource($CrossLock) === false) {
               throw new RuntimeException('Could not export lock for cross-collision test.');
            }
            $crossChild = pcntl_fork();
            if ($crossChild === 0) {
               $Accepted = @stream_socket_accept($CrossServerSock, 3);
               fclose($CrossServerSock);
               if (is_resource($Accepted)) {
                  @fread($Accepted, 65);
                  $Ctrl = socket_import_stream($Accepted);
                  if ($Ctrl !== false) {
                     $payload = (string) json_encode([
                        'batch' => 0,
                        'batches' => 1,
                        'contract' => [
                           'host' => '127.0.0.1',
                           'port' => 0,
                           'listeners' => [
                              ['host' => '127.0.0.1', 'port' => 0],
                              ['host' => '127.0.0.1', 'port' => 0],
                           ],
                           'user' => null,
                           'group' => null,
                           'mode' => Modes::Test->value,
                        ],
                        'resources' => ['state.lock', 'listener.0.0', 'listener.1.0']
                     ]);
                     $frame = pack('N', strlen($payload)) . $payload;
                     @socket_sendmsg($Ctrl, [
                        'iov' => [$frame],
                        'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$CrossLock, $SameFD0, $SameFD1]]]
                     ], 0);
                     @fread($Accepted, 2);
                  }
                  fclose($Accepted);
               }
               fclose($CrossLock);
               fclose($SameFD0);
               fclose($SameFD1);
               exit(0);
            }
            $relayPIDs[$crossChild] = true;
            $CrossReceiver->Process->State->detach();
            putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$crossSockPath}");
            putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$crossToken}");
            putenv("BOOTGLY_RELOAD_HANDOFF_PID={$crossChild}");
            $crossCollisionRejected = $ReceiveMethod->invoke($CrossReceiver) === false;
            $ReapChild($crossChild);
            $CrossReceiver->Process->State->clean();

            // @ Short 2-byte socket_sendmsg() head + socket_send() remainder succeeds (`=== true`)
            $shortDir = sys_get_temp_dir() . '/bootgly-short-handoff-' . getmypid() . '-' . bin2hex(random_bytes(4));
            mkdir($shortDir, 0700, true);
            $tempDirs[] = $shortDir;
            $shortSockPath = "{$shortDir}/handoff.sock";
            $tempFiles[] = $shortSockPath;
            $shortToken = bin2hex(random_bytes(32));
            $ShortServerSock = stream_socket_server("unix://{$shortSockPath}");
            $ShortListenerFD = stream_socket_server('tcp://127.0.0.1:0');
            if ($ShortServerSock === false || $ShortListenerFD === false) {
               throw new RuntimeException('Could not open short-head test sockets.');
            }
            $Sockets[] = $ShortServerSock;
            $Sockets[] = $ShortListenerFD;
            $shortPortName = (string) stream_socket_get_name($ShortListenerFD, false);
            $shortPort = (int) substr($shortPortName, (int) strrpos($shortPortName, ':') + 1);
            $ShortReceiver = new TCP_Server_CLI(Mode: Modes::Test);
            $ShortReceiver->configure(new Configs(host: '127.0.0.1', port: $shortPort, workers: 1));
            $tempFiles[] = $ShortReceiver->Process->State->pidLockFile;
            $ShortReceiver->Process->State->lock();
            $ShortLockFile = $ShortReceiver->Process->State->export();
            if (is_resource($ShortLockFile) === false) {
               throw new RuntimeException('Could not export short-head state lock.');
            }
            $shortPayload = (string) json_encode([
               'batch' => 0,
               'batches' => 1,
               'contract' => [
                  'host' => '127.0.0.1',
                  'port' => $shortPort,
                  'listeners' => [['host' => '127.0.0.1', 'port' => $shortPort]],
                  'user' => null,
                  'group' => null,
                  'mode' => Modes::Test->value,
               ],
               'resources' => ['state.lock', 'listener.0.0']
            ]);
            $shortChild = pcntl_fork();
            if ($shortChild === 0) {
               $Accepted = @stream_socket_accept($ShortServerSock, 3);
               fclose($ShortServerSock);
               if (is_resource($Accepted)) {
                  @fread($Accepted, 65);
                  $Ctrl = socket_import_stream($Accepted);
                  if ($Ctrl !== false) {
                     $frame = pack('N', strlen($shortPayload)) . $shortPayload;
                     @socket_sendmsg($Ctrl, [
                        'iov' => [substr($frame, 0, 2)],
                        'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$ShortLockFile, $ShortListenerFD]]]
                     ], 0);
                     usleep(10_000);
                     $tail = substr($frame, 2);
                     $off = 0;
                     while ($off < strlen($tail)) {
                        $rem = substr($tail, $off);
                        $w = @socket_send($Ctrl, $rem, strlen($rem), 0);
                        if ($w === false || $w === 0) {
                           break;
                        }
                        $off += $w;
                     }
                     @fread($Accepted, 2);
                  }
                  fclose($Accepted);
               }
               fclose($ShortLockFile);
               fclose($ShortListenerFD);
               exit(0);
            }
            $relayPIDs[$shortChild] = true;
            $ShortReceiver->Process->State->detach();
            putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$shortSockPath}");
            putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$shortToken}");
            putenv("BOOTGLY_RELOAD_HANDOFF_PID={$shortChild}");
            $shortHeadHandled = $ReceiveMethod->invoke($ShortReceiver) === true;
            $ReapChild($shortChild);
            foreach ($ListenersProp->getValue($ShortReceiver) as $Fd) {
               is_resource($Fd) && fclose($Fd);
            }
            $ListenersProp->setValue($ShortReceiver, []);
            $PoolProp->setValue($ShortReceiver, []);
            $ShortReceiver->Process->State->clean();

            // @ Sibling-worker host pinning on hostname listeners (localhost w0=[::1]:P vs w1=127.0.0.1:P fails closed)
            $hostPinRejected = true;
            $PinProbe6 = @stream_socket_server('tcp://[::1]:0');
            if (is_resource($PinProbe6)) {
               $pinPortName = (string) stream_socket_get_name($PinProbe6, false);
               $pinPort = (int) substr($pinPortName, (int) strrpos($pinPortName, ':') + 1);
               $PinFD4 = @stream_socket_server("tcp://127.0.0.1:{$pinPort}");
               if (is_resource($PinFD4)) {
                  $pinDir = sys_get_temp_dir() . '/bootgly-hostpin-' . getmypid() . '-' . bin2hex(random_bytes(4));
                  mkdir($pinDir, 0700, true);
                  $tempDirs[] = $pinDir;
                  $pinSockPath = "{$pinDir}/handoff.sock";
                  $tempFiles[] = $pinSockPath;
                  $pinToken = bin2hex(random_bytes(32));
                  $PinServerSock = stream_socket_server("unix://{$pinSockPath}");
                  if ($PinServerSock === false) {
                     throw new RuntimeException('Could not open host-pinning test socket.');
                  }
                  $Sockets[] = $PinServerSock;
                  $Sockets[] = $PinProbe6;
                  $Sockets[] = $PinFD4;
                  $PinReceiver = new TCP_Server_CLI(Mode: Modes::Test);
                  $PinReceiver->configure(new Configs(host: 'localhost', port: $pinPort, workers: 2));
                  $tempFiles[] = $PinReceiver->Process->State->pidLockFile;
                  $PinReceiver->Process->State->lock();
                  $PinLock = $PinReceiver->Process->State->export();
                  if (is_resource($PinLock) === false) {
                     throw new RuntimeException('Could not export lock for host-pinning test.');
                  }
                  $pinChild = pcntl_fork();
                  if ($pinChild === 0) {
                     $Accepted = @stream_socket_accept($PinServerSock, 3);
                     fclose($PinServerSock);
                     if (is_resource($Accepted)) {
                        @fread($Accepted, 65);
                        $Ctrl = socket_import_stream($Accepted);
                        if ($Ctrl !== false) {
                           $payload = (string) json_encode([
                              'batch' => 0,
                              'batches' => 1,
                              'contract' => [
                                 'host' => 'localhost',
                                 'port' => $pinPort,
                                 'listeners' => [['host' => 'localhost', 'port' => $pinPort]],
                                 'user' => null,
                                 'group' => null,
                                 'mode' => Modes::Test->value,
                              ],
                              'resources' => ['state.lock', 'listener.0.0', 'listener.0.1']
                           ]);
                           $frame = pack('N', strlen($payload)) . $payload;
                           @socket_sendmsg($Ctrl, [
                              'iov' => [$frame],
                              'control' => [['level' => SOL_SOCKET, 'type' => SCM_RIGHTS, 'data' => [$PinLock, $PinProbe6, $PinFD4]]]
                           ], 0);
                           @fread($Accepted, 2);
                        }
                        fclose($Accepted);
                     }
                     fclose($PinLock);
                     fclose($PinProbe6);
                     fclose($PinFD4);
                     exit(0);
                  }
                  $relayPIDs[$pinChild] = true;
                  $PinReceiver->Process->State->detach();
                  putenv("BOOTGLY_RELOAD_HANDOFF_PATH={$pinSockPath}");
                  putenv("BOOTGLY_RELOAD_HANDOFF_TOKEN={$pinToken}");
                  putenv("BOOTGLY_RELOAD_HANDOFF_PID={$pinChild}");
                  $hostPinRejected = $ReceiveMethod->invoke($PinReceiver) === false;
                  $ReapChild($pinChild);
                  $PinReceiver->Process->State->clean();
               }
               else {
                  fclose($PinProbe6);
               }
            }

            yield assert(
               assertion: $senderBound && $relayed && $received && $portsOk
                  && $hostMismatchRejected && $unixRejected && $changeTaken
                  && $ephReceived && $bigRelayHandled && $nonListRejected
                  && $ephMismatchRejected && $crossCollisionRejected && $shortHeadHandled
                  && $hostPinRejected,
               description: 'relay()/receive() handles 211-FD 2-batch handoff, real relay() >36 KiB framing, 2-byte short head, ephemeral port: 0 reload/mismatch, sibling host pinning, cross-listener collision, host/AF_UNIX validation, a changed listener list and non-list rejection'
            );
         }
      }
      finally {
         foreach (['BOOTGLY_RELOAD_HANDOFF_PATH', 'BOOTGLY_RELOAD_HANDOFF_TOKEN', 'BOOTGLY_RELOAD_HANDOFF_PID'] as $env) {
            putenv($env);
         }
         foreach (array_keys($relayPIDs) as $rPid) {
            if ($rPid > 1 && pcntl_waitpid($rPid, $st, WNOHANG) === 0) {
               @posix_kill($rPid, SIGKILL);
               @pcntl_waitpid($rPid, $st);
            }
         }
         foreach ($Clients as $Client) {
            if (is_resource($Client)) {
               @fclose($Client);
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
         foreach ($tempFiles as $file) {
            if ($file !== '' && file_exists($file)) {
               @unlink($file);
            }
         }
         foreach ($tempDirs as $dir) {
            if ($dir !== '' && is_dir($dir)) {
               @rmdir($dir);
            }
         }
         $ClearConnections();
         Connections::$refused['handshakes'] = $oldRefusedHandshakes;
         TCP_Server_CLI::$maxConnections = $oldMaxConnections;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxPendingHandshakes = $oldMaxHandshakes;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Decoders = $oldDecoders;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         TCP_Server_CLI::$ListenerProtocols = $oldListenerProtocols;
         TCP_Server_CLI::$maxRequests = $oldMaxRequests;
         TCP_Server_CLI::$jitter = $oldJitter;
         TCP_Server_CLI::$maxMemory = $oldMaxMemory;
         TCP_Server_CLI::$collectors = $oldCollectors;
         Logger::$Tap = $OldTap;
         TCP_Server_CLI::$context = $oldContext ?? [];
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         Display::show($segments);
      }
   }
);
