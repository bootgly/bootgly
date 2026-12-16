<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Data\Levels;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Connections\Drain;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Backend;
use Io\Poll\Context;


/**
 * Edge-triggered harvest rearm, kernel-invisible buffers, unread spin bound
 * and Stage 2 drained exemption (OL-POLL-1 Phases 2 & 3):
 *
 * (a) 1 MiB burst then silence → 64 KiB-per-dispatch `Drain` owner receives
 *     every byte cleanly;
 * (b) Legacy non-`Drain` owner reading 64 B/dispatch (default buffer) and a
 *     non-core TLS owner reading 1 KiB/dispatch both receive every byte via
 *     `revisit` (`$Loop->revisits > 0`), with no periodic timer and well
 *     before the deadline (a wait that blocks with revisits queued stalls);
 * (c) `loop = false` mid-wave with 2 ready sockets → the 2nd is served on the
 *     next `loop()` entry with no new bytes;
 * (d) `del(READ)` + `add(READ)` in one pass with unread bytes → delivered;
 * (e) Fiber reads 1 of 10 bytes (read buffer 0) and re-awaits in the same
 *     resume → resumes without new bytes;
 * (f) Default-buffer `fgets()` Fiber and a `user-space` wrapper Fiber resume
 *     from `unread_bytes`; plus two non-consuming Fibers each hit the unread
 *     spin bound and stop spinning, and the worker warns once for both; and a
 *     consuming 8 KiB chunked reader, whose unread count never drops, is not
 *     parked as a spin with its last bytes in PHP's buffer;
 * (g) Edge harvested while an owner is removed/unseated, then re-seated by an
 *     immediately-due timer BEFORE the next flush (same mask, so no fresh ADD
 *     re-polls it) → data delivered with no new write;
 * (h) Stage 2 exemption proof: a deliberately wrong `Drain` (`drained = true`
 *     on a full 64 KiB read) strands on Epoll while a correct one finishes;
 * (i) A non-`Drain` owner seated by `add()` on a stream whose next line PHP
 *     already buffers (kernel queue empty) receives it with no new byte, well
 *     before the deadline;
 * (j) A revisit whose buffered bytes a due deferral consumed before the next
 *     pass is dropped, never dispatched as an empty read;
 * (k) (i) again under `pcntl_async_signals(true)`: the async `add()` branch
 *     queues the revisit and `Kernel::await()` polls without blocking;
 * (l) An async signal handler that stops the loop in the same wake that
 *     harvested a read edge leaves that byte for the next `loop()` entry,
 *     with no new write (the dropped wake is forced);
 * (m) A sliced wave (> `SLICE_BATCH` ready reads) of non-`Drain` owners on
 *     default-buffered streams, plus a socket admitted mid-wave and first
 *     dispatched by `interleave()`, receive every byte with no periodic timer.
 */
return new Test(
   description: 'Poll ET: harvest rearm, non-Drain revisit, Fibers unread/spin bound, and Stage 2 Drain exemption',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Sockets = [];
      $tcpPair = static function (bool $unbuffered = true) use (&$Sockets): array {
         $Srv = stream_socket_server('tcp://127.0.0.1:0', $code, $msg);
         if ($Srv === false) {
            throw new RuntimeException("Could not bind loopback listener: {$msg}");
         }
         $addr = (string) stream_socket_get_name($Srv, false);
         $Client = stream_socket_client("tcp://{$addr}", $code, $msg, 2.0);
         $Peer = stream_socket_accept($Srv, 2.0);
         fclose($Srv);
         if ($Client === false || $Peer === false) {
            throw new RuntimeException('Could not establish loopback TCP pair.');
         }
         stream_set_blocking($Client, false);
         stream_set_blocking($Peer, false);
         if ($unbuffered) {
            stream_set_read_buffer($Peer, 0);
         }
         $Sockets[] = $Client;
         $Sockets[] = $Peer;

         return [$Peer, $Client];
      };
      $unixPair = static function (bool $unbuffered = false) use (&$Sockets): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open unix socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         if ($unbuffered) {
            stream_set_read_buffer($Pair[0], 0);
         }
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];

         return $Pair;
      };

      try {
         // # (a) 1 MiB burst then silence → 64 KiB-per-dispatch Drain owner gets every byte
         [$srvA, $cliA] = $tcpPair(unbuffered: true);
         $Loop = new Poll($Connections);
         $targetBytes = 1_048_576;
         $payload = str_repeat('0123456789abcdef', $targetBytes / 16);
         $Writer = new class ($cliA, $payload) {
            /** @var resource */
            private mixed $Socket;
            private string $data;
            public int $sent = 0;
            public int $total;
            /** @param resource $Socket */
            public function __construct (mixed $Socket, string $data)
            {
               $this->Socket = $Socket;
               $this->data = $data;
               $this->total = strlen($data);
            }
            public function writing (mixed $Socket): bool
            {
               $chunk = substr($this->data, $this->sent, 131_072);
               $written = @fwrite($Socket, $chunk);
               if (is_int($written) && $written > 0) {
                  $this->sent += $written;
               }

               return $this->sent >= $this->total;
            }
         };
         $DrainOwner = new class implements Drain {
            public bool $drained = false;
            public string $got = '';
            public int $calls = 0;
            public function reading (mixed $Socket): void
            {
               $this->calls++;
               $chunk = @fread($Socket, 65_536);
               $len = is_string($chunk) ? strlen($chunk) : 0;
               if ($len > 0) {
                  $this->got .= $chunk;
               }
               $this->drained = is_string($chunk) && $len < 65_536;
            }
         };
         $Loop->add($srvA, Poll::EVENT_READ, $DrainOwner);
         // ! Drive the 1 MiB write on the same loop, then remove write interest (silence, no FIN)
         $WriteDriver = new class ($Writer, $Loop, $cliA) {
            private object $Writer;
            private Poll $Loop;
            /** @var resource */
            private mixed $Socket;
            /** @param resource $Socket */
            public function __construct (object $Writer, Poll $Loop, mixed $Socket)
            {
               $this->Writer = $Writer;
               $this->Loop = $Loop;
               $this->Socket = $Socket;
            }
            public function writing (mixed $Socket): void
            {
               if ($this->Writer->writing($Socket)) {
                  $this->Loop->del($this->Socket, Poll::EVENT_WRITE);
               }
            }
         };
         $Loop->add($cliA, Poll::EVENT_WRITE, $WriteDriver);
         $Loop->repeat(0.002, static function () use ($DrainOwner, $targetBytes, $Loop): void {
            if (strlen($DrainOwner->got) >= $targetBytes) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         $aMatch = strlen($DrainOwner->got) === $targetBytes && hash('sha256', $DrainOwner->got) === hash('sha256', $payload);
         $aRearms = $Loop->rearms;
         $aExemptions = $Loop->exemptions;
         $aScanning = $Loop->edge && $Loop->scanning;
         $aEpoll = $Loop->Backend === Backend::Epoll;
         $Loop->destroy();

         yield assert(
            assertion: $aMatch
               && $aScanning === false
               && ($aEpoll === false || ($aRearms > 0 && $aExemptions >= 1)),
            description: "(a) 1 MiB burst then silence reaches 64 KiB Drain owner in full — len=" . strlen($DrainOwner->got)
               . ", calls={$DrainOwner->calls}, rearms={$aRearms}, exemptions={$aExemptions}, scanning=" . var_export($aScanning, true)
         );

         // # (b) Legacy non-Drain owner reading 64 B/dispatch (default buffer) + non-core TLS 1 KiB owner
         //   No periodic timer: each owner stops the loop once its last byte is in,
         //   so a loop that blocks while revisits are queued sleeps until the
         //   failure-bound deadline instead of being woken every few milliseconds
         [$legR, $legW] = $unixPair(unbuffered: false);
         $Loop = new Poll($Connections);
         $Legacy = new class ($Loop) {
            private Poll $Loop;
            public string $got = '';
            public int $calls = 0;
            public function __construct (Poll $Loop)
            {
               $this->Loop = $Loop;
            }
            public function reading (mixed $Socket): void
            {
               $this->calls++;
               $chunk = @fread($Socket, 64);
               if (is_string($chunk)) {
                  $this->got .= $chunk;
               }
               if (strlen($this->got) >= 8192) {
                  $this->Loop->loop = false;
               }
            }
         };
         $legPayload = str_repeat('L', 8192);
         $Loop->add($legR, Poll::EVENT_READ, $Legacy);
         fwrite($legW, $legPayload);
         $legDeadlined = false;
         $Loop->defer(microtime(true) + 2.0, static function () use ($Loop, &$legDeadlined): void {
            $legDeadlined = true;
            $Loop->loop = false;
         });
         $legStarted = microtime(true);
         $Loop->loop();
         $legElapsed = microtime(true) - $legStarted;
         $legOk = $Legacy->got === $legPayload;
         $legRevisits = $Loop->revisits;
         $legScanning = $Loop->edge && $Loop->scanning;
         $Loop->destroy();

         // ! Non-core TLS owner reading 1 KiB per dispatch from a 32 KiB TLS write
         $tlsNonCoreOk = true;
         $tlsNonCoreRevisits = 1;
         $tlsNonCoreScanning = false;
         $tlsNonCoreDeadlined = false;
         $tlsNonCoreElapsed = 0.0;
         if (extension_loaded('openssl')) {
            $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
            $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
            openssl_x509_export($Certificate, $certPem);
            openssl_pkey_export($Key, $keyPem);
            $tmpDir = Temporaries::reserve('wpi-events-poll-edge-rearm-tls');
            $pemFile = "{$tmpDir}/server.pem";
            file_put_contents($pemFile, "{$certPem}{$keyPem}");

            $TlsSrv = stream_socket_server(
               'tcp://127.0.0.1:0', $ec, $em,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create(['ssl' => ['local_cert' => $pemFile, 'verify_peer' => false]])
            );
            $tlsAddr = (string) stream_socket_get_name($TlsSrv, false);
            $TlsCli = stream_socket_client(
               "tcp://{$tlsAddr}", $ec, $em, 5, STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
            );
            $TlsPeer = stream_socket_accept($TlsSrv, 5);
            fclose($TlsSrv);
            $Sockets[] = $TlsCli;
            $Sockets[] = $TlsPeer;
            stream_set_blocking($TlsCli, false);
            stream_set_blocking($TlsPeer, false);
            for ($i = 0, $cOk = 0, $sOk = 0; $i < 2000 && ($cOk !== true || $sOk !== true); $i++) {
               if ($cOk !== true) {
                  $cOk = stream_socket_enable_crypto($TlsCli, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
               }
               if ($sOk !== true) {
                  $sOk = stream_socket_enable_crypto($TlsPeer, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
               }
               usleep(1000);
            }
            usleep(20_000);
            @fread($TlsCli, 65_536);

            $Loop = new Poll($Connections);
            $TlsLegacy = new class ($Loop) {
               private Poll $Loop;
               public string $got = '';
               public function __construct (Poll $Loop)
               {
                  $this->Loop = $Loop;
               }
               public function reading (mixed $Socket): void
               {
                  $chunk = @fread($Socket, 1024);
                  if (is_string($chunk)) {
                     $this->got .= $chunk;
                  }
                  if (strlen($this->got) >= 32_768) {
                     $this->Loop->loop = false;
                  }
               }
            };
            $Loop->add($TlsPeer, Poll::EVENT_READ, $TlsLegacy);
            $tlsBody = str_repeat('T', 32_768);
            stream_set_blocking($TlsCli, true);
            fwrite($TlsCli, $tlsBody);
            stream_set_blocking($TlsCli, false);
            $Loop->defer(microtime(true) + 2.0, static function () use ($Loop, &$tlsNonCoreDeadlined): void {
               $tlsNonCoreDeadlined = true;
               $Loop->loop = false;
            });
            $tlsStarted = microtime(true);
            $Loop->loop();
            $tlsNonCoreElapsed = microtime(true) - $tlsStarted;
            $tlsNonCoreOk = $TlsLegacy->got === $tlsBody;
            $tlsNonCoreRevisits = $Loop->revisits;
            $tlsNonCoreScanning = $Loop->edge && $Loop->scanning;
            $Loop->destroy();
         }

         yield assert(
            assertion: $legOk && $legRevisits > 0 && $legScanning === false
               && $legDeadlined === false && $legElapsed < 0.5
               && $tlsNonCoreOk && $tlsNonCoreRevisits > 0 && $tlsNonCoreScanning === false
               && $tlsNonCoreDeadlined === false && $tlsNonCoreElapsed < 0.5,
            description: '(b) Non-Drain 64 B plain owner and 1 KiB TLS owner both receive every byte via revisit, well before the 2 s deadline and with no periodic timer — observed: '
               . json_encode([
                  $legOk, $legRevisits, $legScanning, $legDeadlined, round($legElapsed, 3),
                  $tlsNonCoreOk, $tlsNonCoreRevisits, $tlsNonCoreScanning, $tlsNonCoreDeadlined, round($tlsNonCoreElapsed, 3),
               ])
         );

         // # (c) loop = false mid-wave with 2 ready sockets → 2nd served on next loop() with no new data
         [$c1R, $c1W] = $unixPair(unbuffered: true);
         [$c2R, $c2W] = $unixPair(unbuffered: true);
         $Loop = new Poll($Connections);
         $gotC = [];
         $Stopper = new class ($Loop, $gotC) {
            private Poll $Loop;
            /** @var array<int,string> */
            private array $got;
            /** @param array<int,string> $got */
            public function __construct (Poll $Loop, array &$got)
            {
               $this->Loop = $Loop;
               $this->got = &$got;
            }
            public function reading (mixed $Socket): void
            {
               $this->got[] = (string) @fread($Socket, 64);
               $this->Loop->loop = false;
            }
         };
         $Loop->add($c1R, Poll::EVENT_READ, $Stopper);
         $Loop->add($c2R, Poll::EVENT_READ, $Stopper);
         fwrite($c1W, 'one');
         fwrite($c2W, 'two');
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $afterFirstLoop = $gotC;

         // ! Re-enter loop() with NO new data written
         $Loop->loop = true;
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $afterSecondLoop = $gotC;
         sort($afterSecondLoop);
         $Loop->destroy();

         yield assert(
            assertion: count($afterFirstLoop) === 1 && $afterSecondLoop === ['one', 'two'],
            description: '(c) loop = false mid-wave preserves 2nd ready socket for next loop() without new bytes — observed: '
               . json_encode([$afterFirstLoop, $afterSecondLoop])
         );

         // # (d) del(READ) + add(READ) in one pass with unread bytes → delivered
         [$d1R, $d1W] = $unixPair(unbuffered: true);
         $Loop = new Poll($Connections);
         $Reader = new class ($Loop) {
            private Poll $Loop;
            public string $got = '';
            public int $calls = 0;
            public function __construct (Poll $Loop)
            {
               $this->Loop = $Loop;
            }
            public function reading (mixed $Socket): void
            {
               $this->calls++;
               $this->got .= (string) @fread($Socket, 1);
               if ($this->calls === 1) {
                  $this->Loop->del($Socket, Poll::EVENT_READ);
                  $this->Loop->add($Socket, Poll::EVENT_READ, $this);
               }
               if (strlen($this->got) >= 2) {
                  $this->Loop->loop = false;
               }
            }
         };
         $Loop->add($d1R, Poll::EVENT_READ, $Reader);
         fwrite($d1W, 'XY');
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $Reader->got === 'XY' && $Reader->calls === 2,
            description: '(d) del(READ) + add(READ) in one pass with unread bytes delivers the remainder — observed: '
               . json_encode([$Reader->got, $Reader->calls])
         );

         // # (e) Fiber reads 1 of 10 bytes (unbuffered) and re-awaits in same resume → resumes without new bytes
         [$e1R, $e1W] = $unixPair(unbuffered: true);
         $Loop = new Poll($Connections);
         $eGot = '';
         $eAwaits = 0;
         $EFiber = new Fiber(static function () use ($e1R, &$eGot, &$eAwaits, $Loop): void {
            while (strlen($eGot) < 10) {
               $eAwaits++;
               Fiber::suspend(Readiness::read($e1R, microtime(true) + 1.0));
               $chunk = @fread($e1R, 1);
               if ($chunk === '' || $chunk === false) {
                  break;
               }
               $eGot .= $chunk;
            }
            $Loop->loop = false;
         });
         $Loop->schedule($EFiber, $EFiber->start());
         fwrite($e1W, '0123456789');
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $eGot === '0123456789' && $eAwaits === 10,
            description: '(e) Fiber reading 1 of 10 bytes per await resumes without new bytes — observed: '
               . json_encode([$eGot, $eAwaits])
         );

         // # (f) Default-buffer fgets() Fiber, user-space wrapper Fiber, and unread spin bound
         [$f1R, $f1W] = $unixPair(unbuffered: false);
         $Loop = new Poll($Connections);
         $lines = [];
         $FgetsFiber = new Fiber(static function () use ($f1R, &$lines, $Loop): void {
            while (count($lines) < 3) {
               Fiber::suspend(Readiness::read($f1R, microtime(true) + 1.0));
               $line = @fgets($f1R);
               if ($line === false) {
                  break;
               }
               $lines[] = $line;
            }
            $Loop->loop = false;
         });
         $Loop->schedule($FgetsFiber, $FgetsFiber->start());
         fwrite($f1W, "alpha\nbeta\ngamma\n");
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         // ! User-space stream wrapper Fiber resuming from unread_bytes
         [$u1R, $u1W] = $unixPair(unbuffered: false);
         $scheme = 'bootglyedge' . uniqid();
         $Wrapper = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $path, string $mode, int $options, null|string &$openedPath): bool
            {
               return self::$Inner !== null;
            }
            public function stream_read (int $count): string
            {
               if (self::$Inner === null) {
                  return '';
               }

               return (string) @fread(self::$Inner, $count);
            }
            public function stream_eof (): bool
            {
               return self::$Inner === null || feof(self::$Inner);
            }
            /** @return resource|false */
            public function stream_cast (int $castAs)
            {
               return self::$Inner ?? false;
            }
            public function stream_set_option (int $option, int $arg1, null|int $arg2): bool
            {
               return true;
            }
         };
         $Wrapper::$Inner = $u1R;
         stream_wrapper_register($scheme, $Wrapper::class);
         $uGot = '';
         $uStream = null;
         try {
            $uStream = fopen("{$scheme}://buffered", 'r');
            if ($uStream === false) {
               throw new RuntimeException('Could not open user-space stream.');
            }
            stream_set_blocking($uStream, false);
            $Loop = new Poll($Connections);
            $UFiber = new Fiber(static function () use ($uStream, &$uGot, $Loop): void {
               while (strlen($uGot) < 12) {
                  Fiber::suspend(Readiness::read($uStream, microtime(true) + 1.0));
                  $chunk = @fread($uStream, 4);
                  if ($chunk === '' || $chunk === false) {
                     break;
                  }
                  $uGot .= $chunk;
               }
               $Loop->loop = false;
            });
            $Loop->schedule($UFiber, $UFiber->start());
            fwrite($u1W, 'AAAABBBBCCCC');
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $Loop->destroy();
         }
         finally {
            if (is_resource($uStream)) {
               @fclose($uStream);
            }
            $Wrapper::$Inner = null;
            stream_wrapper_unregister($scheme);
         }

         // ! Unread-spin bound: two non-consuming Fibers each stop spinning at
         //   UNREAD_SPIN_LIMIT, and the worker warns once for both
         [$spR, $spW] = $unixPair(unbuffered: false);
         fwrite($spW, str_repeat('S', 64));
         @fread($spR, 1); // Pulls 64 B into PHP's read buffer -> 63 unread_bytes left
         [$sp2R, $sp2W] = $unixPair(unbuffered: false);
         fwrite($sp2W, str_repeat('S', 64));
         @fread($sp2R, 1);
         $oldTap = Logger::$Tap;
         $oldDisplay = Display::$segments;
         $Memory = new Memory;
         $spinCount = 0;
         $spinWarnCount = 0;
         try {
            Display::show(Display::NONE);
            Logger::$Tap = $Memory;
            $Loop = new Poll($Connections);
            $SpinFiber = new Fiber(static function () use ($spR, &$spinCount): void {
               while (true) {
                  $spinCount++;
                  Fiber::suspend(Readiness::read($spR, microtime(true) + 0.5));
                  // ! Deliberately never reads from $spR
               }
            });
            $Loop->schedule($SpinFiber, $SpinFiber->start());
            $SpinFiber2 = new Fiber(static function () use ($sp2R, &$spinCount): void {
               while (true) {
                  $spinCount++;
                  Fiber::suspend(Readiness::read($sp2R, microtime(true) + 0.5));
                  // ! Deliberately never reads from $sp2R
               }
            });
            $Loop->schedule($SpinFiber2, $SpinFiber2->start());
            $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $Loop->destroy();

            foreach ($Memory->Records as $Record) {
               if ($Record->channel === 'WPI.Events.Fibers' && $Record->Level === Levels::Warning) {
                  $spinWarnCount++;
               }
            }
         }
         finally {
            Logger::$Tap = $oldTap;
            Display::show($oldDisplay);
         }

         // ! A consuming chunked reader is no spin: each `fread(8192)` on a
         //   default buffer refills PHP's buffer to the same 8188 unread bytes,
         //   so only the stream position shows progress; 17 chunks = the last
         //   8188 bytes sit in PHP's buffer with an empty kernel queue
         [$chR, $chW] = $unixPair(unbuffered: false);
         $chBody = 139_260;
         fwrite($chW, pack('N', $chBody) . str_repeat('C', $chBody));
         $chGot = 0;
         $chElapsed = 0.0;
         $Loop = new Poll($Connections);
         $ChunkFiber = new Fiber(static function () use ($chR, &$chGot, &$chElapsed, $Loop): void {
            $started = microtime(true);
            Fiber::suspend(Readiness::read($chR, microtime(true) + 2.0));
            $length = unpack('N', (string) @fread($chR, 4))[1] ?? 0;
            while ($chGot < $length) {
               Fiber::suspend(Readiness::read($chR, microtime(true) + 2.0));
               $chunk = @fread($chR, 8192);
               if ($chunk === false) {
                  break;
               }
               $chGot += strlen($chunk);
            }
            $chElapsed = microtime(true) - $started;
            $Loop->loop = false;
         });
         $Loop->schedule($ChunkFiber, $ChunkFiber->start());
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $lines === ["alpha\n", "beta\n", "gamma\n"]
               && $uGot === 'AAAABBBBCCCC'
               && $spinCount > 20 && $spinCount <= 40
               && $spinWarnCount === 1
               && $chGot === $chBody && $chElapsed < 1.0,
            description: '(f) Default-buffer fgets(), user-space wrapper Fiber, unread spin bound for two Fibers (21..40 resumes, 1 warning), and a consuming 8 KiB chunked reader never parked as a spin — observed: '
               . json_encode([$lines, $uGot, $spinCount, $spinWarnCount, $chGot, round($chElapsed, 3)])
         );

         // # (g) Edge harvested while sibling removes owner, then late owner seats → delivered
         [$g1R, $g1W] = $unixPair(unbuffered: true);
         [$g2R, $g2W] = $unixPair(unbuffered: true);
         $Loop = new Poll($Connections);
         $LateOwner = new class ($Loop) {
            private Poll $Loop;
            public string $got = '';
            public function __construct (Poll $Loop) { $this->Loop = $Loop; }
            public function reading (mixed $Socket): void
            {
               $this->got .= (string) @fread($Socket, 64);
               if ($this->got === 'late-ok') {
                  $this->Loop->loop = false;
               }
            }
         };
         $Temporary = new class {
            public int $calls = 0;
            public function reading (mixed $Socket): void { $this->calls++; }
         };
         $Evictor = new class ($Loop, $g2R, $LateOwner) {
            private Poll $Loop;
            /** @var resource */
            private mixed $Target;
            private object $LateOwner;
            /** @param resource $Target */
            public function __construct (Poll $Loop, mixed $Target, object $LateOwner)
            {
               $this->Loop = $Loop;
               $this->Target = $Target;
               $this->LateOwner = $LateOwner;
            }
            public function reading (mixed $Socket): void
            {
               @fread($Socket, 64);
               // ! Remove $Target before its slot runs in this wave, then re-seat it in
               //   the next pass's timer phase, before the pre-wait flush: same mask,
               //   so only the harvest rearm (no fresh ADD) can re-report its bytes
               $this->Loop->del($this->Target, Poll::EVENT_READ);
               $this->Loop->defer(microtime(true), function (): void {
                  $this->Loop->add($this->Target, Poll::EVENT_READ, $this->LateOwner);
               });
            }
         };
         $Loop->add($g1R, Poll::EVENT_READ, $Evictor);
         $Loop->add($g2R, Poll::EVENT_READ, $Temporary);
         fwrite($g1W, 'go');
         fwrite($g2W, 'late-ok');
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $LateOwner->got === 'late-ok',
            description: '(g) Edge harvested while unseated delivers once late owner seats — observed: '
               . json_encode([$LateOwner->got, $Temporary->calls])
         );

         // # (h) Stage 2 exemption proof: wrong drained=true on full read strands on Epoll; correct finishes
         [$hOkR, $hOkW] = $tcpPair(unbuffered: true);
         [$hBadR, $hBadW] = $tcpPair(unbuffered: true);
         // ! Buffer 192 KiB inside kernel receive queue before starting each loop (SO_RCVBUF >= 256 KiB on loopback)
         $burst = str_repeat('H', 196_608);

         // ! Bad Drain: always claims drained = true even after a full 65536 read
         $LoopBad = new Poll($Connections);
         $BadOwner = new class implements Drain {
            public bool $drained = true;
            public int $bytes = 0;
            public int $calls = 0;
            public function reading (mixed $Socket): void
            {
               $this->calls++;
               $chunk = @fread($Socket, 65_536);
               $this->bytes += is_string($chunk) ? strlen($chunk) : 0;
               $this->drained = true;
            }
         };
         $LoopBad->add($hBadR, Poll::EVENT_READ, $BadOwner);
         // ! Pre-fill synchronously via non-blocking loop before entering $LoopBad->loop()
         $sentBad = 0;
         $deadline = microtime(true) + 0.5;
         while ($sentBad < strlen($burst) && microtime(true) < $deadline) {
            $n = @fwrite($hBadW, substr($burst, $sentBad));
            if (is_int($n) && $n > 0) {
               $sentBad += $n;
            }
            else {
               break;
            }
         }
         // ! Let all pre-filled segments settle in the kernel receive queue before wait()
         usleep(10_000);
         $LoopBad->defer(microtime(true) + 0.08, static function () use ($LoopBad): void {
            $LoopBad->loop = false;
         });
         $LoopBad->loop();
         $badEpoll = $LoopBad->Backend === Backend::Epoll;
         $badExemptions = $LoopBad->exemptions;
         $LoopBad->destroy();

         // ! Good Drain: drained = ($len < 65536)
         $LoopGood = new Poll($Connections);
         $GoodOwner = new class ($sentBad, $LoopGood) implements Drain {
            public bool $drained = false;
            public int $bytes = 0;
            private int $expected;
            private Poll $Loop;
            public function __construct (int $expected, Poll $Loop)
            {
               $this->expected = $expected;
               $this->Loop = $Loop;
            }
            public function reading (mixed $Socket): void
            {
               $chunk = @fread($Socket, 65_536);
               $len = is_string($chunk) ? strlen($chunk) : 0;
               $this->bytes += $len;
               $this->drained = is_string($chunk) && $len < 65_536;
               if ($this->bytes >= $this->expected) {
                  $this->Loop->loop = false;
               }
            }
         };
         $LoopGood->add($hOkR, Poll::EVENT_READ, $GoodOwner);
         $sentGood = 0;
         while ($sentGood < $sentBad) {
            $n = @fwrite($hOkW, substr($burst, $sentGood, $sentBad - $sentGood));
            if (is_int($n) && $n > 0) {
               $sentGood += $n;
            }
            else {
               break;
            }
         }
         $LoopGood->defer(microtime(true) + 1.0, static function () use ($LoopGood): void {
            $LoopGood->loop = false;
         });
         $LoopGood->loop();
         $goodRearms = $LoopGood->rearms;
         $LoopGood->destroy();

         yield assert(
            assertion: $sentBad > 65_536
               && ($badEpoll === false || ($BadOwner->bytes < $sentBad && $badExemptions >= 1))
               && $GoodOwner->bytes === $sentGood
               && ($badEpoll === false || $goodRearms >= 1),
            description: '(h) Stage 2 Drain exemption: wrong drained=true on full 64 KiB read strands on Epoll; correct drained finishes — observed: '
               . json_encode([
                  'sent' => $sentBad,
                  'badBytes' => $BadOwner->bytes,
                  'badCalls' => $BadOwner->calls,
                  'badExemptions' => $badExemptions,
                  'goodBytes' => $GoodOwner->bytes,
                  'goodRearms' => $goodRearms,
               ])
         );

         // # (i) Non-Drain owner seated while PHP already buffers its next line (kernel queue empty)
         //   Bounded in time: a wait that blocks with the seat's revisit queued
         //   would only deliver "line2" when the 1 s deadline wakes the loop
         $seatBuffered = static function () use ($unixPair, $Connections): array {
            [$iR, $iW] = $unixPair(unbuffered: false);
            fwrite($iW, "line1\nline2\n");
            usleep(5_000);
            // ! fgets() pulls both lines into PHP's read buffer: no edge will report "line2"
            $firstLine = @fgets($iR);
            $unread = stream_get_meta_data($iR)['unread_bytes'];
            $Loop = new Poll($Connections);
            $LineOwner = new class ($Loop) {
               private Poll $Loop;
               public string $got = '';
               public function __construct (Poll $Loop)
               {
                  $this->Loop = $Loop;
               }
               public function reading (mixed $Socket): void
               {
                  $line = @fgets($Socket);
                  if (is_string($line)) {
                     $this->got .= $line;
                  }
                  if ($this->got === "line2\n") {
                     $this->Loop->loop = false;
                  }
               }
            };
            $Loop->add($iR, Poll::EVENT_READ, $LineOwner);
            $deadlined = false;
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop, &$deadlined): void {
               $deadlined = true;
               $Loop->loop = false;
            });
            $started = microtime(true);
            $Loop->loop();
            $elapsed = microtime(true) - $started;
            $revisits = $Loop->revisits;
            $Loop->destroy();

            return [
               'first' => $firstLine,
               'unread' => $unread,
               'got' => $LineOwner->got,
               'revisits' => $revisits,
               'deadlined' => $deadlined,
               'elapsed' => round($elapsed, 3),
            ];
         };
         $iSeat = $seatBuffered();

         yield assert(
            assertion: $iSeat['first'] === "line1\n" && $iSeat['unread'] > 0 && $iSeat['got'] === "line2\n"
               && $iSeat['revisits'] > 0 && $iSeat['deadlined'] === false && $iSeat['elapsed'] < 0.25,
            description: '(i) Non-Drain owner seated while PHP already buffers its next line receives it with no new byte, well before the deadline — observed: '
               . json_encode($iSeat)
         );

         // # (j) Revisit queued, then the buffered line consumed elsewhere before the next pass
         [$jR, $jW] = $unixPair(unbuffered: false);
         $Loop = new Poll($Connections);
         $StaleOwner = new class ($Loop) {
            private Poll $Loop;
            /** @var array<int,false|string> */
            public array $calls = [];
            public false|string $stolen = false;
            public function __construct (Poll $Loop)
            {
               $this->Loop = $Loop;
            }
            public function reading (mixed $Socket): void
            {
               $this->calls[] = @fgets($Socket);
               if (count($this->calls) === 1) {
                  // ! A due deferral reads the buffered "two" before the next merge
                  $this->Loop->defer(microtime(true), function () use ($Socket): void {
                     $this->stolen = @fread($Socket, 64);
                  });
               }
            }
         };
         $Loop->add($jR, Poll::EVENT_READ, $StaleOwner);
         fwrite($jW, "one\ntwo\n");
         $Loop->defer(microtime(true) + 0.2, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $jRevisits = $Loop->revisits;
         $Loop->destroy();

         yield assert(
            assertion: $StaleOwner->calls === ["one\n"] && $StaleOwner->stolen === "two\n" && $jRevisits > 0,
            description: '(j) Revisit whose buffered bytes were consumed elsewhere is dropped, not dispatched as an empty read — observed: '
               . json_encode([$StaleOwner->calls, $StaleOwner->stolen, $jRevisits])
         );

         // # (k) (i) again under pcntl_async_signals(true): the async add() branch
         //   queues the seat's revisit and Kernel::await() then polls without blocking
         $kSeat = null;
         $kAsync = false;
         $prevAsync = pcntl_async_signals(true);
         try {
            $kSeat = $seatBuffered();
            $kAsync = pcntl_async_signals();
         }
         finally {
            pcntl_async_signals($prevAsync);
         }

         yield assert(
            assertion: $kAsync === true
               && $kSeat['first'] === "line1\n" && $kSeat['unread'] > 0 && $kSeat['got'] === "line2\n"
               && $kSeat['revisits'] > 0 && $kSeat['deadlined'] === false && $kSeat['elapsed'] < 0.25,
            description: '(k) Under pcntl_async_signals(true), a non-Drain owner seated on buffered bytes receives them with no new byte, well before the deadline — observed: '
               . json_encode($kSeat)
         );

         // # (l) An async signal handler stops the loop in the same wake that harvested
         //   a read edge: that dropped wake is forced, so re-entering loop() serves the
         //   byte with no new write (edge-triggered epoll reports an edge only once).
         //   A forked child writes one byte and signals at once, while the parent waits:
         //   `Kernel::await()` dispatches the signal right after the wait returns
         $lStats = ['supported' => false, 'tries' => 0, 'dropped' => 0, 'served' => 0, 'stalled' => 0, 'slowest' => 0.0];
         if (function_exists('pcntl_fork') && function_exists('posix_kill') && function_exists('pcntl_signal')) {
            $lStats['supported'] = true;
            $prevAsync = pcntl_async_signals(true);
            $prevHandler = pcntl_signal_get_handler(SIGUSR1);
            try {
               for ($try = 0; $try < 8; $try++) {
                  [$lR, $lW] = $unixPair(unbuffered: true);
                  $Loop = new Poll($Connections);
                  $ByteOwner = new class ($Loop) {
                     private Poll $Loop;
                     public string $got = '';
                     public function __construct (Poll $Loop)
                     {
                        $this->Loop = $Loop;
                     }
                     public function reading (mixed $Socket): void
                     {
                        $chunk = @fread($Socket, 64);
                        if (is_string($chunk)) {
                           $this->got .= $chunk;
                        }
                        if ($this->got !== '') {
                           $this->Loop->loop = false;
                        }
                     }
                  };
                  $Loop->add($lR, Poll::EVENT_READ, $ByteOwner);
                  $stopped = false;
                  pcntl_signal(SIGUSR1, static function () use ($Loop, &$stopped): void {
                     $stopped = true;
                     $Loop->loop = false;
                  });
                  $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
                     $Loop->loop = false;
                  });
                  $parent = (int) getmypid();
                  $pid = pcntl_fork();
                  if ($pid === 0) {
                     // ! Child: one byte, then the signal, while the parent waits on it
                     usleep(30_000);
                     @fwrite($lW, 'l');
                     posix_kill($parent, SIGUSR1);
                     usleep(500_000);
                     posix_kill((int) getmypid(), SIGKILL);
                     exit(0);
                  }
                  try {
                     $lStats['tries']++;
                     $Loop->loop();
                     if ($stopped && $ByteOwner->got === '') {
                        $lStats['dropped']++;
                        // ! Re-enter with NO new byte written
                        $Loop->loop = true;
                        $Loop->defer(microtime(true) + 0.3, static function () use ($Loop): void {
                           $Loop->loop = false;
                        });
                        $reentered = microtime(true);
                        $Loop->loop();
                        $lStats['slowest'] = max($lStats['slowest'], round(microtime(true) - $reentered, 3));
                        if ($ByteOwner->got === 'l') {
                           $lStats['served']++;
                        }
                        else {
                           $lStats['stalled']++;
                        }
                     }
                  }
                  finally {
                     if ($pid > 0) {
                        posix_kill($pid, SIGKILL);
                        pcntl_waitpid($pid, $status);
                     }
                     $Loop->destroy();
                  }
               }
            }
            finally {
               // ! Every child is reaped: run any signal still pending under this handler
               pcntl_signal_dispatch();
               pcntl_signal(SIGUSR1, $prevHandler ?? SIG_DFL);
               pcntl_async_signals($prevAsync);
            }
         }

         yield assert(
            assertion: $lStats['supported']
               && $lStats['dropped'] >= 1
               && $lStats['stalled'] === 0
               && $lStats['served'] === $lStats['dropped']
               && $lStats['slowest'] < 0.15,
            description: '(l) A signal that stops the loop in the wake that harvested a read edge leaves the byte for the next loop() entry, with no new write — observed: '
               . json_encode($lStats)
         );

         // # (m) A sliced wave (> SLICE_BATCH = 512 ready reads) of non-Drain owners reading
         //   64 B per dispatch from default-buffered streams, plus a read socket admitted
         //   during that wave and first dispatched by its interleave(): slice() and
         //   interleave() queue revisits, so every owner receives every byte with no
         //   periodic timer, well before the failure-bound deadline
         $mCount = 520;
         $mBody = 256;
         $mFreshBody = 1024;
         $mSockets = [];
         $Loop = new Poll($Connections);
         $Wave = new class ($Loop, $mCount, $mBody, $mFreshBody) {
            public Poll $Loop;
            public int $count;
            public int $body;
            public int $freshBody;
            public int $hits = 0;
            public int $done = 0;
            public int $bytes = 0;
            public bool $sliced = false;
            public int $freshAt = 0;
            public string $freshGot = '';
            /** @var null|resource */
            public mixed $Fresh = null;
            public null|object $FreshOwner = null;
            public function __construct (Poll $Loop, int $count, int $body, int $freshBody)
            {
               $this->Loop = $Loop;
               $this->count = $count;
               $this->body = $body;
               $this->freshBody = $freshBody;
            }
            public function inspect (): bool
            {
               return (fn (): bool => $this->slicing)->call($this->Loop);
            }
            public function finish (): void
            {
               if ($this->done === $this->count && strlen($this->freshGot) === $this->freshBody) {
                  $this->Loop->loop = false;
               }
            }
         };
         $Wave->FreshOwner = new class ($Wave) {
            private object $Wave;
            public function __construct (object $Wave)
            {
               $this->Wave = $Wave;
            }
            public function reading (mixed $Socket): void
            {
               $Wave = $this->Wave;
               // ! Wave dispatches done when this socket is first served: fewer
               //   than the wave's owners means interleave() served it mid-wave
               if ($Wave->freshAt === 0) {
                  $Wave->freshAt = $Wave->hits;
               }
               $chunk = @fread($Socket, 64);
               if (is_string($chunk)) {
                  $Wave->freshGot .= $chunk;
               }
               $Wave->finish();
            }
         };
         $FreshPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($FreshPair === false) {
            throw new RuntimeException('Could not open unix socket pair.');
         }
         $mSockets[] = $FreshPair[0];
         $mSockets[] = $FreshPair[1];
         stream_set_blocking($FreshPair[0], false);
         $Wave->Fresh = $FreshPair[0];
         fwrite($FreshPair[1], str_repeat('f', $mFreshBody));
         for ($i = 0; $i < $mCount; $i++) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open unix socket pair.');
            }
            $mSockets[] = $Pair[0];
            $mSockets[] = $Pair[1];
            stream_set_blocking($Pair[0], false);
            $WaveOwner = new class ($Wave) {
               private object $Wave;
               public string $got = '';
               public function __construct (object $Wave)
               {
                  $this->Wave = $Wave;
               }
               public function reading (mixed $Socket): void
               {
                  $Wave = $this->Wave;
                  if (++$Wave->hits === 1) {
                     // ! First dispatch of the wave: admit the fresh socket, then hold
                     //   the wave past SLICE_NS (15 ms) so its 16th dispatch interleaves
                     //   and probes that socket before the wave ends
                     $Wave->sliced = $Wave->inspect();
                     $Wave->Loop->add($Wave->Fresh, Poll::EVENT_READ, $Wave->FreshOwner);
                     usleep(16_000);
                  }
                  $chunk = @fread($Socket, 64);
                  if (is_string($chunk) && $chunk !== '') {
                     $this->got .= $chunk;
                     $Wave->bytes += strlen($chunk);
                     if (strlen($this->got) === $Wave->body) {
                        $Wave->done++;
                        $Wave->finish();
                     }
                  }
               }
            };
            $Loop->add($Pair[0], Poll::EVENT_READ, $WaveOwner);
            fwrite($Pair[1], str_repeat('w', $mBody));
         }
         $WaveOwner = null;
         $mDeadlined = false;
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop, &$mDeadlined): void {
            $mDeadlined = true;
            $Loop->loop = false;
         });
         $mStarted = microtime(true);
         $Loop->loop();
         $mElapsed = microtime(true) - $mStarted;
         $mRevisits = $Loop->revisits;
         $mScanning = $Loop->edge && $Loop->scanning;
         $Loop->destroy();
         foreach ($mSockets as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
         $mSockets = [];

         yield assert(
            assertion: $Wave->sliced === true
               && $Wave->freshAt > 0 && $Wave->freshAt < $mCount
               && $Wave->done === $mCount
               && $Wave->bytes === $mCount * $mBody
               && $Wave->freshGot === str_repeat('f', $mFreshBody)
               && $mRevisits > 0
               && $mScanning === false
               && $mDeadlined === false
               && $mElapsed < 1.5,
            description: '(m) A sliced wave of 520 non-Drain owners and a socket admitted mid-wave (first dispatched by interleave()) receive every byte with no periodic timer, well before the 3 s deadline — observed: '
               . json_encode([
                  'sliced' => $Wave->sliced,
                  'freshAt' => $Wave->freshAt,
                  'done' => $Wave->done,
                  'bytes' => $Wave->bytes,
                  'fresh' => strlen($Wave->freshGot),
                  'revisits' => $mRevisits,
                  'scanning' => $mScanning,
                  'deadlined' => $mDeadlined,
                  'elapsed' => round($mElapsed, 3),
               ])
         );
      }
      finally {
         foreach ($Sockets as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
      }
   }
);
