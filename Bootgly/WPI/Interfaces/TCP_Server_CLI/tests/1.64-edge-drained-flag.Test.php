<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Connections\Drain;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Io\Poll\Context;


/**
 * Stage 2 `Drain` contract on `TCP_Server_CLI\Packages` (`OL-POLL-1` Phase 3):
 *
 * Verifies the full `$drained` truth table across plain accepted connections,
 * unaccepted/direct connections, TLS, handshakes, relieving, `follow()`,
 * `discard()`, OOB-split incomplete framing (a lone head and a pipelined tail
 * behind a complete request), and Poll telemetry (keep-alive takes ~0 forced
 * rearms/req on the server side, plain and over TLS, where the empty kernel
 * queue is the proof). Runs on both `Poll` (PHP 8.6+) and `Select` (PHP 8.5
 * parity), which takes no proof over TLS: it has nothing to re-arm.
 */
return new Test(
   description: 'TCP_Server_CLI Packages: Drain::$drained table, unaccepted guard, OOB incomplete recovery, and Poll rearm telemetry',
   test: function () {
      // ? BOOTGLY_REQUIRE_IO_POLL=1 must never fall back to Select silently
      if (class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') === '1') {
         yield assert(
            assertion: false,
            description: 'Io\\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
         );

         return;
      }

      $OldEventProp = new ReflectionProperty(TCP_Server_CLI::class, 'Event');
      $hadEvent = $OldEventProp->isInitialized();
      $OldEvent = $hadEvent ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldHandlerProp = new ReflectionProperty(SAPI::class, 'Handler');
      $hadHandler = $OldHandlerProp->isInitialized();
      $OldHandler = $hadHandler ? SAPI::$Handler : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldConnections = Connections::$Connections;
      $oldDisplay = Display::$segments;
      $oldMaxConns = TCP_Server_CLI::$maxConnections;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldMaxPerIp = TCP_Server_CLI::$maxConnectionsPerIP;
      $oldRecycling = TCP_Server_CLI::$recycling;

      $Sockets = [];
      $CreatedConnections = [];
      Display::show(Display::NONE);

      $makeLoop = static function (Connections $Collection): Poll|Select {
         return class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Collection)
            : new Select($Collection);
      };

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         $Loop = $makeLoop($Collection);
         TCP_Server_CLI::$Event = $Loop;

         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $ec, $em,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 64]])
         );
         if ($Listener === false) {
            throw new RuntimeException("Could not bind loopback listener: {$em}");
         }
         stream_set_blocking($Listener, false);
         $Sockets[] = $Listener;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);
         $addr = (string) stream_socket_get_name($Listener, false);

         SAPI::$Handler = static fn (): string => '';

         // ! Helper: open a real accepted connection via Connections::connect() so $unbuffered = true
         $acceptPair = static function () use ($addr, $Collection, &$Sockets, &$CreatedConnections): array {
            $Client = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
            if ($Client === false) {
               throw new RuntimeException("Client connect failed: {$em}");
            }
            stream_set_blocking($Client, false);
            $Sockets[] = $Client;
            usleep(5_000);
            $before = Connections::$Connections;
            $Collection->connect();
            $diff = array_diff_key(Connections::$Connections, $before);
            $Connection = reset($diff);
            if ($Connection instanceof Connection === false) {
               throw new RuntimeException('Accepted Connection was not registered.');
            }
            $CreatedConnections[] = $Connection;
            $ServerSocket = $Connection->Socket;
            $Sockets[] = $ServerSocket;

            return [$Connection, $Connection, $ServerSocket, $Client];
         };

         // # 1. Short plain read -> true; empty '' read -> true; full 64 KiB read -> false
         [$Conn1, $Pkg1, $Srv1, $Cli1] = $acceptPair();
         fwrite($Cli1, 'hello');
         usleep(5_000);
         $Pkg1->reading($Srv1);
         $shortPlain = $Pkg1 instanceof Drain && $Pkg1->drained === true;

         // ! Empty '' read (nothing in kernel queue) -> true
         $Pkg1->reading($Srv1);
         $emptyPlain = $Pkg1->drained === true;

         // ! Full 64 KiB read -> false (buffer >= 128 KiB so fread(65536) returns full 65536)
         $big = str_repeat('F', 131_072);
         $written = 0;
         $deadline = microtime(true) + 0.5;
         while ($written < strlen($big) && microtime(true) < $deadline) {
            $n = @fwrite($Cli1, substr($big, $written));
            if (is_int($n) && $n > 0) {
               $written += $n;
            }
            else {
               break;
            }
         }
         usleep(5_000);
         $Pkg1->reading($Srv1);
         $fullPlain = $Pkg1->drained === false;
         // ! Drain remainder so socket is clean
         while (strlen((string) @fread($Srv1, 65_536)) > 0) {
         }

         yield assert(
            assertion: $shortPlain && $emptyPlain && $fullPlain,
            description: 'Plain accepted Packages: short read -> drained=true, empty read -> drained=true, full 64 KiB -> drained=false — observed: '
               . json_encode([$shortPlain, $emptyPlain, $fullPlain])
         );

         // # 2. Direct unaccepted Connection ($unbuffered === false) -> drained=false even on short plain read
         $UnixPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($UnixPair === false) {
            throw new RuntimeException('Could not open unix socket pair.');
         }
         stream_set_blocking($UnixPair[0], false);
         stream_set_blocking($UnixPair[1], false);
         $Sockets[] = $UnixPair[0];
         $Sockets[] = $UnixPair[1];
         $DirectConn = new Connection($UnixPair[0], '127.0.0.1', 41064);
         $CreatedConnections[] = $DirectConn;
         $DirectPkg = $DirectConn;
         fwrite($UnixPair[1], 'short');
         $DirectPkg->reading($UnixPair[0]);
         $directUnaccepted = $DirectPkg->drained === false;

         // # 3. Relieving early return -> drained=false
         [$Conn3, $Pkg3, $Srv3, $Cli3] = $acceptPair();
         fwrite($Cli3, 'short-relieve');
         usleep(5_000);
         $Pkg3->reading($Srv3); // sets drained=true first
         $wasDrainedBeforeRelieve = $Pkg3->drained === true;
         $oid3 = spl_object_id($Pkg3);
         (static function () use ($oid3): void {
            self::$relievingActive = true;
            self::$relieving[$oid3] = false;
         })->bindTo(null, Packages::class)();
         try {
            $Pkg3->reading($Srv3);
            $relievingDrained = $Pkg3->drained;
         }
         finally {
            (static function () use ($oid3): void {
               unset(self::$relieving[$oid3]);
               self::$relievingActive = self::$relieving !== [];
            })->bindTo(null, Packages::class)();
         }

         // # 4. Handshake path -> drained=false
         [$Conn4, $Pkg4, $Srv4, $Cli4] = $acceptPair();
         fwrite($Cli4, 'x');
         usleep(5_000);
         $Pkg4->reading($Srv4); // sets drained=true
         (function (): void {
            $this->handshaking = true;
         })->call($Conn4);
         $Pkg4->reading($Srv4);
         $handshakeDrained = $Pkg4->drained;
         (function (): void {
            $this->handshaking = false;
         })->call($Conn4);

         yield assert(
            assertion: $directUnaccepted
               && $wasDrainedBeforeRelieve
               && $relievingDrained === false
               && $handshakeDrained === false,
            description: 'Unaccepted Connection, relieving early return, and handshake path all keep drained=false — observed: '
               . json_encode([$directUnaccepted, $wasDrainedBeforeRelieve, $relievingDrained, $handshakeDrained])
         );

         // # 5. follow() short -> true, follow() full 64 KiB -> false; discard() short -> true, discard() full -> false
         [$Conn5, $Pkg5, $Srv5, $Cli5] = $acceptPair();
         $FollowDecoder = new class implements Decoder {
            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               return States::Complete;
            }
         };
         Closure::bind(static function (Packages $Target) use ($FollowDecoder): void {
            $Target->Decoder = $FollowDecoder;
            $Target->ReclaimableDecoder = $FollowDecoder;
            $Target->reclaimIdle = false;
         }, null, Packages::class)($Pkg5);

         fwrite($Cli5, 'short-follow');
         usleep(5_000);
         Closure::bind(static function (Packages $Target, &$Socket): void {
            $Target->follow($Socket);
         }, null, Packages::class)($Pkg5, $Srv5);
         $followShort = $Pkg5->drained === true;

         // ! Full 64 KiB follow()
         Closure::bind(static function (Packages $Target) use ($FollowDecoder): void {
            $Target->Decoder = $FollowDecoder;
            $Target->ReclaimableDecoder = $FollowDecoder;
            $Target->reclaimIdle = false;
         }, null, Packages::class)($Pkg5);
         $w5 = 0;
         while ($w5 < strlen($big)) {
            $n = @fwrite($Cli5, substr($big, $w5));
            if (is_int($n) && $n > 0) {
               $w5 += $n;
            }
            else {
               break;
            }
         }
         usleep(5_000);
         Closure::bind(static function (Packages $Target, &$Socket): void {
            $Target->follow($Socket);
         }, null, Packages::class)($Pkg5, $Srv5);
         $followFull = $Pkg5->drained === false;
         while (strlen((string) @fread($Srv5, 65_536)) > 0) {
         }

         // ! discard() short and full
         [$Conn6, $Pkg6, $Srv6, $Cli6] = $acceptPair();
         Closure::bind(static function (Packages $Target): void {
            $Target->lingering = hrtime(true) + 60_000_000_000;
         }, null, Packages::class)($Pkg6);
         fwrite($Cli6, 'short-discard');
         usleep(5_000);
         $Pkg6->reading($Srv6);
         $discardShort = $Pkg6->drained === true;

         $w6 = 0;
         while ($w6 < strlen($big)) {
            $n = @fwrite($Cli6, substr($big, $w6));
            if (is_int($n) && $n > 0) {
               $w6 += $n;
            }
            else {
               break;
            }
         }
         usleep(5_000);
         $Pkg6->reading($Srv6);
         $discardFull = $Pkg6->drained === false;
         while (is_resource($Srv6) && strlen((string) @fread($Srv6, 65_536)) > 0) {
         }

         yield assert(
            assertion: $followShort && $followFull && $discardShort && $discardFull,
            description: 'follow() and discard(): short read -> drained=true, full 64 KiB -> drained=false — observed: '
               . json_encode([$followShort, $followFull, $discardShort, $discardFull])
         );

         // # 6. OOB-split incomplete request head recovers on Poll without stalling (States::Incomplete resets drained=false)
         $oobOk = true;
         if (function_exists('socket_import_stream') && function_exists('socket_send') && defined('MSG_OOB')) {
            $OobLoop = $makeLoop($Collection);
            TCP_Server_CLI::$Event = $OobLoop;
            $OobDecoder = new class implements Decoder {
               public string $seen = '';
               public bool $completed = false;
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $this->seen .= $buffer;
                  if (str_contains($this->seen, "\r\n\r\n")) {
                     $this->completed = true;

                     return States::Complete;
                  }

                  return States::Incomplete;
               }
            };
            TCP_Server_CLI::$Decoder = $OobDecoder;
            SAPI::$Handler = static function () use ($OobLoop): string {
               $OobLoop->loop = false;

               return "HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\nOOB";
            };
            [$ConnOob, $PkgOob, $SrvOob, $CliOob] = $acceptPair();
            $RawOob = socket_import_stream($CliOob);
            if ($RawOob !== false) {
               // ! Send prefix + OOB urgent byte + suffix BEFORE entering the loop:
               //   tcp_recvmsg stops at the urgent mark (short read < 64 KiB),
               //   settle() sees States::Incomplete and clears $drained = false so Poll re-arms!
               fwrite($CliOob, 'GET /oob ');
               socket_send($RawOob, '!', 1, MSG_OOB);
               fwrite($CliOob, "HTTP/1.1\r\nHost: x\r\n\r\n");
               usleep(10_000);

               $OobLoop->defer(microtime(true) + 1.0, static function () use ($OobLoop): void {
                  $OobLoop->loop = false;
               });
               $OobLoop->loop();
               $oobReply = (string) @fread($CliOob, 4096);
               $oobOk = $OobDecoder->completed === true && str_contains($oobReply, 'OOB');
            }
            $OobLoop->destroy();
            TCP_Server_CLI::$Decoder = null;
         }

         yield assert(
            assertion: $oobOk,
            description: 'OOB-split incomplete HTTP head clears drained=false on States::Incomplete and completes cleanly'
         );

         // # 6b. OOB-split pipelined tail: one complete request plus a second head cut at
         //   the urgent mark arrive in ONE short read. relay() answers the first and decodes
         //   the tail States::Incomplete, which must clear drained=false (the short read had
         //   set it true): the bytes past the mark are queued with no edge left to report them
         $pipeObserved = ['supported' => false];
         $pipeOk = true;
         if (function_exists('socket_import_stream') && function_exists('socket_send') && defined('MSG_OOB')) {
            $pipeObserved['supported'] = true;
            $PipeLoop = $makeLoop($Collection);
            TCP_Server_CLI::$Event = $PipeLoop;
            $PipeDecoder = new class implements Decoder {
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $end = strpos($buffer, "\r\n\r\n");
                  if ($end === false) {
                     $Package->consumed = 0;

                     return States::Incomplete;
                  }
                  $Package->consumed = $end + 4;

                  return States::Complete;
               }
            };
            TCP_Server_CLI::$Decoder = $PipeDecoder;
            $pipeAnswers = 0;
            $pipeTarget = 0;
            SAPI::$Handler = static function () use (&$pipeAnswers, &$pipeTarget, $PipeLoop): string {
               $pipeAnswers++;
               if ($pipeAnswers === $pipeTarget) {
                  $PipeLoop->loop = false;
               }

               return "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nPIPE";
            };
            // ! Request 1 + head of request 2, the urgent byte, then the rest of request 2
            $split = static function (mixed $Client): bool {
               $Raw = socket_import_stream($Client);
               if ($Raw === false) {
                  return false;
               }
               fwrite($Client, "GET /p1 HTTP/1.1\r\nHost: x\r\n\r\nGET /p2 ");
               socket_send($Raw, '!', 1, MSG_OOB);
               fwrite($Client, "HTTP/1.1\r\nHost: x\r\n\r\n");
               usleep(10_000);

               return true;
            };

            // @ Direct dispatch: the read stops at the urgent mark, request 1 is
            //   answered and the pipelined tail is Incomplete -> drained=false
            [$ConnPD, $PkgPD, $SrvPD, $CliPD] = $acceptPair();
            $pipeObserved['directSplit'] = $split($CliPD);
            $PkgPD->reading($SrvPD);
            $pipeObserved['directDrained'] = $PkgPD->drained;
            $pipeObserved['directAnswers'] = $pipeAnswers;
            // ! The next read takes the bytes past the urgent mark: request 2 completes
            $PkgPD->reading($SrvPD);
            $pipeObserved['directAnswersAfter'] = $pipeAnswers;
            $pipeObserved['directReplies'] = substr_count((string) @fread($CliPD, 4096), '200 OK');
            $ConnPD->close();

            // @ Loop dispatch: the second request completes with no new byte from the client
            [$ConnPL, $PkgPL, $SrvPL, $CliPL] = $acceptPair();
            $pipeAnswers = 0;
            $pipeTarget = 2;
            $pipeObserved['loopSplit'] = $split($CliPL);
            $pipeDeadlined = false;
            $PipeLoop->defer(microtime(true) + 1.0, static function () use ($PipeLoop, &$pipeDeadlined): void {
               $pipeDeadlined = true;
               $PipeLoop->loop = false;
            });
            $pipeStarted = microtime(true);
            $PipeLoop->loop = true;
            $PipeLoop->loop();
            $pipeObserved['loopElapsed'] = round(microtime(true) - $pipeStarted, 3);
            $pipeObserved['loopAnswers'] = $pipeAnswers;
            $pipeObserved['loopDeadlined'] = $pipeDeadlined;
            $pipeObserved['loopReplies'] = substr_count((string) @fread($CliPL, 4096), '200 OK');
            $pipeObserved['poll'] = $PipeLoop instanceof Poll;
            $ConnPL->close();
            $PipeLoop->destroy();
            TCP_Server_CLI::$Decoder = null;

            $pipeOk = $pipeObserved['directSplit'] === true
               && $pipeObserved['directDrained'] === false
               && $pipeObserved['directAnswers'] === 1
               && $pipeObserved['directAnswersAfter'] === 2
               && $pipeObserved['directReplies'] === 2
               && $pipeObserved['loopSplit'] === true
               && $pipeObserved['loopAnswers'] === 2
               && $pipeObserved['loopReplies'] === 2
               && $pipeObserved['loopDeadlined'] === false
               && $pipeObserved['loopElapsed'] < 0.5;
         }

         yield assert(
            assertion: $pipeOk,
            description: 'OOB-split pipelined tail: relay() keeps drained=false on the Incomplete tail and the 2nd request completes with no new bytes — observed: '
               . json_encode($pipeObserved)
         );

         // # 6c. An urgent byte behind a COMPLETE message: not supported. The short read
         //   proves the socket drained, so on edge-triggered Epoll the next message may
         //   wait. What is kept: nothing is lost, and the peer's next bytes bring it all
         $urgent = ['supported' => false];
         $urgentOk = true;
         if (function_exists('socket_import_stream') && function_exists('socket_send') && defined('MSG_OOB')) {
            $UrgentLoop = $makeLoop($Collection);
            TCP_Server_CLI::$Event = $UrgentLoop;
            [$ConnU, , , $CliU] = $acceptPair();
            $urgent = ['supported' => true, 'seen' => ''];
            SAPI::$Handler = static function (string $input) use (&$urgent, $UrgentLoop): string {
               $urgent['seen'] .= $input;
               if (str_contains($urgent['seen'], 'third')) {
                  $UrgentLoop->loop = false;
               }

               return '';
            };
            fwrite($CliU, "first\n");
            socket_send(socket_import_stream($CliU), '!', 1, MSG_OOB);
            fwrite($CliU, "second\n");
            usleep(10_000);
            $UrgentLoop->defer(microtime(true) + 0.05, static function () use ($CliU, &$urgent): void {
               $urgent['before the next bytes'] = $urgent['seen'];
               fwrite($CliU, "third\n");
               // ! Armed only now: a machine that pauses never stops the loop before the read
               $UrgentLoop->defer(microtime(true) + 5.0, static function () use ($UrgentLoop): void {
                  $UrgentLoop->loop = false;
               });
            });
            $UrgentLoop->loop();
            $ConnU->close();
            $UrgentLoop->destroy();

            $urgentOk = $urgent['seen'] === "first\nsecond\nthird\n"
               && str_starts_with($urgent['before the next bytes'] ?? '', "first\n");
         }

         yield assert(
            assertion: $urgentOk,
            description: 'Urgent data behind a complete message: the message after it is read with the next bytes at the latest, in order, and the urgent byte is never handed over — observed: '
               . json_encode($urgent)
         );

         // # 7. Telemetry on Poll: keep-alive ~0 rearms/req, plain and over TLS
         $Loop->destroy();
         $TelLoop = $makeLoop($Collection);
         TCP_Server_CLI::$Event = $TelLoop;
         $reqCount = 0;
         SAPI::$Handler = static function () use (&$reqCount): string {
            $reqCount++;

            return "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK";
         };
         [$ConnPlain, $PkgPlain, $SrvPlain, $CliPlain] = $acceptPair();
         $rearmsBeforePlain = $TelLoop instanceof Poll ? $TelLoop->rearms : 0;
         $exemptBeforePlain = $TelLoop instanceof Poll ? $TelLoop->exemptions : 0;

         $ClientDriver = new class ($TelLoop, 10) {
            public int $replies = 0;
            private Poll|Select $Loop;
            private int $target;
            public function __construct (Poll|Select $Loop, int $target)
            {
               $this->Loop = $Loop;
               $this->target = $target;
            }
            public function reading (mixed $Socket): void
            {
               $chunk = (string) @fread($Socket, 4096);
               $this->replies += substr_count($chunk, '200 OK');
               if ($this->replies >= $this->target) {
                  $this->Loop->loop = false;

                  return;
               }
               @fwrite($Socket, "GET /ka HTTP/1.1\r\nHost: x\r\n\r\n");
            }
         };
         $TelLoop->add($CliPlain, $TelLoop::EVENT_READ, $ClientDriver);
         fwrite($CliPlain, "GET /ka HTTP/1.1\r\nHost: x\r\n\r\n");
         $stop = $TelLoop->defer(microtime(true) + 10.0, static function () use ($TelLoop): void {
            $TelLoop->loop = false;
         });
         $TelLoop->loop();
         // ! The TLS leg runs this loop too: the stop of this one must not end it
         $TelLoop->cancel($stop);
         $plainRearms = $TelLoop instanceof Poll ? $TelLoop->rearms - $rearmsBeforePlain : 0;
         $plainExempts = $TelLoop instanceof Poll ? $TelLoop->exemptions - $exemptBeforePlain : 0;
         $TelLoop->del($CliPlain, $TelLoop::EVENT_READ);
         $ConnPlain->close();

         // ! TLS keep-alive: the last read proves the socket drained, on Poll alone, and is spared its rearm
         $isPoll = $TelLoop instanceof Poll;
         $tlsDrained = $isPoll;
         $tlsReplies = 5;
         $tlsExempts = 5;
         $tlsScanning = false;
         if (extension_loaded('openssl')) {
            $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
            $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
            openssl_x509_export($Certificate, $certPem);
            openssl_pkey_export($Key, $keyPem);
            $tmpDir = Temporaries::reserve('tcp-164-tls');
            $pemFile = "{$tmpDir}/server.pem";
            file_put_contents($pemFile, "{$certPem}{$keyPem}");

            TCP_Server_CLI::$context = [
               'ssl' => [
                  'local_cert' => $pemFile,
                  'verify_peer' => false,
               ],
            ];
            $TlsListener = stream_socket_server(
               'tcp://127.0.0.1:0', $ec, $em,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create(TCP_Server_CLI::$context)
            );
            stream_set_blocking($TlsListener, false);
            $Sockets[] = $TlsListener;
            new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $TlsListener);
            $tlsAddr = (string) stream_socket_get_name($TlsListener, false);

            $TlsClient = stream_socket_client(
               "tcp://{$tlsAddr}", $ec, $em, 2.0,
               STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
            );
            stream_set_blocking($TlsClient, false);
            $Sockets[] = $TlsClient;
            usleep(5_000);

            $beforeTls = Connections::$Connections;
            $Collection->connect();
            $diffTls = array_diff_key(Connections::$Connections, $beforeTls);
            $TlsConn = reset($diffTls);
            $CreatedConnections[] = $TlsConn;
            $TlsPkg = $TlsConn;

            // ! Drive TLS handshake via the loop while client steps enable_crypto
            $TlsClientDriver = new class ($TelLoop, 5) {
               public bool $handshook = false;
               public int $replies = 0;
               private Poll|Select $Loop;
               private int $target;
               public function __construct (Poll|Select $Loop, int $target)
               {
                  $this->Loop = $Loop;
                  $this->target = $target;
               }
               public function step (mixed $Socket): void
               {
                  if ($this->handshook === false) {
                     $res = @stream_socket_enable_crypto($Socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                     if ($res === true) {
                        $this->handshook = true;
                        @fwrite($Socket, "GET /tls HTTP/1.1\r\nHost: x\r\n\r\n");
                     }

                     return;
                  }
                  $chunk = (string) @fread($Socket, 4096);
                  $n = substr_count($chunk, '200 OK');
                  if ($n > 0) {
                     $this->replies += $n;
                     if ($this->replies >= $this->target) {
                        $this->Loop->loop = false;

                        return;
                     }
                     @fwrite($Socket, "GET /tls HTTP/1.1\r\nHost: x\r\n\r\n");
                  }
               }
            };

            $exemptBeforeTls = $TelLoop instanceof Poll ? $TelLoop->exemptions : 0;
            $TelLoop->loop = true;
            $TelLoop->repeat(0.002, static function () use ($TlsClientDriver, $TlsClient): void {
               $TlsClientDriver->step($TlsClient);
            });
            $TelLoop->defer(microtime(true) + 10.0, static function () use ($TelLoop): void {
               $TelLoop->loop = false;
            });
            $TelLoop->loop();

            $tlsDrained = $TlsPkg->drained;
            $tlsReplies = $TlsClientDriver->replies;
            $tlsExempts = $TelLoop instanceof Poll ? $TelLoop->exemptions - $exemptBeforeTls : 5;
            $tlsScanning = $TelLoop instanceof Poll ? ($TelLoop->edge && $TelLoop->scanning) : false;
            $TlsConn->close();
         }

         $TelLoop->destroy();

         yield assert(
            assertion: $ClientDriver->replies === 10
               && $tlsDrained === $isPoll
               && $tlsReplies === 5
               && $tlsScanning === false
               && ($isPoll === false || ($plainExempts >= 10 && $plainRearms <= 12 && $tlsExempts >= 5)),
            description: 'Keep-alive telemetry: 10 plain and 5 TLS requests exempt on server side, scanning=false — observed: '
               . json_encode([
                  'poll' => $isPoll,
                  'plainReplies' => $ClientDriver->replies,
                  'plainExempts' => $plainExempts,
                  'plainRearms' => $plainRearms,
                  'tlsReplies' => $tlsReplies,
                  'tlsDrained' => $tlsDrained,
                  'tlsExempts' => $tlsExempts,
                  'scanning' => $tlsScanning,
               ])
         );
      }
      finally {
         foreach ($CreatedConnections as $Connection) {
            if ($Connection instanceof Connection) {
               @$Connection->close();
            }
         }
         foreach ($Sockets as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
         Timer::del();
         Connections::$Connections = $oldConnections;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$maxConnections = $oldMaxConns;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxConnectionsPerIP = $oldMaxPerIp;
         TCP_Server_CLI::$recycling = $oldRecycling;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($hadEvent && $OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($hadHandler && $OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         Display::show($oldDisplay);
      }
   }
);
