<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\KV;
use Bootgly\ADI\Databases\SQL;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Database driver single-read / capped-drain / TLS short-read parity on
 * edge-triggered `Poll` (`OL-POLL-1` Phase 2 & verification hazard list):
 *
 * Drives the real `PostgreSQL`, `MySQL`, and `Redis` (`KV`) async drivers
 * inside Fibers suspended on `Poll` (`advance()` + `Fiber::suspend($Op->Readiness)`):
 *
 * (a) PostgreSQL plaintext result > `DRAIN * 64 KiB` (`8 * 64 KiB` = 512 KiB;
 *     600 KiB single burst then silence) → completes across multiple awaits;
 * (b) PostgreSQL over TLS with small records (40 x 1 KiB TLS records, tripping
 *     the `< 8192` TLS break heuristic on every record) → completes cleanly
 *     via ET harvest rearm + `Fibers::queue()` `Probe::surface()` / `unread_bytes`;
 * (c) MySQL reply > 8 KiB (`MySQL::read()` single `fread($socket, 8192)` per
 *     wakeup; 48 KiB single burst then silence) → completes cleanly;
 * (d) Redis bulk reply > 16 KiB (`Redis::read()` single `fread($socket, 16384)`
 *     per wakeup; 64 KiB single burst then silence) → completes cleanly;
 * (e) `$Loop->scanning === false` across all four DB driver legs.
 */
return new Test(
   description: 'Poll ET: real PostgreSQL (>512 KiB & TLS 40x1 KiB), MySQL (>8 KiB), and Redis (>16 KiB) drivers complete without stalling',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1'
      || function_exists('pcntl_fork') === false,
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };

      // ! Build a PostgreSQL wire answer for one single-column text row
      $pgRow = static function (string $value): string {
         $rowDescBody = pack('n', 1) . "val\0" . pack('NnNnNn', 0, 0, 25, 0xFFFF, 0xFFFFFFFF, 0);
         $rowDesc = 'T' . pack('N', strlen($rowDescBody) + 4) . $rowDescBody;
         $dataRowBody = pack('nN', 1, strlen($value)) . $value;
         $dataRow = 'D' . pack('N', strlen($dataRowBody) + 4) . $dataRowBody;
         $tag = "SELECT 1\0";
         $cmdComplete = 'C' . pack('N', strlen($tag) + 4) . $tag;
         $readyForQuery = 'Z' . pack('N', 5) . 'I';

         return $rowDesc . $dataRow . $cmdComplete . $readyForQuery;
      };

      // ! Build a classic MySQL text resultset for one single-column text row (> 8 KiB)
      $mysqlRow = static function (string $value): string {
         $pkt = static fn (int $seq, string $payload): string => substr(pack('V', strlen($payload)), 0, 3) . chr($seq) . $payload;
         $lenenc = static function (string $s): string {
            $n = strlen($s);
            if ($n < 251) {
               return chr($n) . $s;
            }
            if ($n < 65536) {
               return "\xfc" . pack('v', $n) . $s;
            }

            return "\xfd" . substr(pack('V', $n), 0, 3) . $s;
         };
         $colDef = $lenenc('def') . $lenenc('') . $lenenc('') . $lenenc('')
            . $lenenc('val') . $lenenc('val')
            . "\x0c" . pack('v', 33) . pack('V', 65535) . "\xfc" . pack('v', 0) . "\x00\x00\x00";
         $eof = "\xfe" . pack('vv', 0, 2);

         return $pkt(1, "\x01")
            . $pkt(2, $colDef)
            . $pkt(3, $eof)
            . $pkt(4, $lenenc($value))
            . $pkt(5, $eof);
      };

      // ! Fork a responder child for a socket pair: reads query bytes, sends reply, holds open until killed
      $spawnPeer = static function (Closure $Serve): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open socket pair for DB wire peer.');
         }
         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork DB wire peer.');
         }
         if ($pid === 0) {
            fclose($Pair[0]);
            try {
               $Serve($Pair[1]);
               // ! Hold socket open silently (no FIN) until parent reaps us
               usleep(3_000_000);
            }
            finally {
               @fclose($Pair[1]);
               posix_kill(posix_getpid(), SIGKILL);
               exit(0);
            }
         }
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         return [$Pair[0], $pid];
      };
      $killPeer = static function (int $pid, mixed $Socket): void {
         if (is_resource($Socket)) {
            @fclose($Socket);
         }
         if ($pid > 0) {
            @posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
         }
      };

      // ! Drive a SQL or KV Operation inside a Fiber scheduled on Poll
      $driveOnPoll = static function (Poll $Loop, object $Client, object $Operation): array {
         $awaits = 0;
         $started = hrtime(true);
         $Fiber = new Fiber(static function () use ($Client, $Operation, &$awaits, $Loop): void {
            while ($Operation->finished === false) {
               $Client->advance($Operation);
               if ($Operation->finished) {
                  break;
               }
               $Readiness = $Operation->Readiness;
               if ($Readiness === null) {
                  break;
               }
               $awaits++;
               Fiber::suspend($Readiness);
            }
            $Loop->loop = false;
         });
         $Loop->loop = true;
         $Loop->schedule($Fiber, $Fiber->start());
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         return [$awaits, (hrtime(true) - $started) / 1e6];
      };

      $Loop = new Poll($Connections);
      try {
         // # (a) PostgreSQL plaintext > DRAIN * 64 KiB (600 KiB burst then silence)
         $pgPayload = str_repeat('P', 614_400);
         $pgWire = $pgRow($pgPayload);
         [$pgSock, $pgPid] = $spawnPeer(static function (mixed $Server) use ($pgWire): void {
            // @ Wait for the client's Simple Query frame ('Q')
            $r = [$Server];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 2) > 0) {
               @fread($Server, 4096);
               $off = 0;
               $len = strlen($pgWire);
               while ($off < $len) {
                  $n = @fwrite($Server, substr($pgWire, $off));
                  if ($n === false || $n === 0) {
                     break;
                  }
                  $off += $n;
               }
               fflush($Server);
            }
         });
         try {
            $PgSQL = new SQL([
               'driver' => 'pgsql',
               'secure' => ['mode' => 'disable'],
               'timeout' => 3.0,
               'pool' => ['min' => 0, 'max' => 1],
            ]);
            $PgSQL->Connection->attach($pgSock);
            $PgOp = $PgSQL->query('SELECT val');
            [$pgAwaits, $pgMs] = $driveOnPoll($Loop, $PgSQL, $PgOp);
            $pgCell = $PgOp->Result?->cell;
            $pgOk = $PgOp->finished && $PgOp->error === null && $pgCell === $pgPayload;
         }
         finally {
            $killPeer($pgPid, $pgSock);
         }

         yield assert(
            assertion: $pgOk && $pgAwaits >= 2 && $pgMs < 1500.0,
            description: sprintf(
               '(a) PostgreSQL plaintext > 8*64 KiB (600 KiB) completes on ET Poll across multiple awaits — ok=%s, awaits=%d, ms=%.1f, err=%s',
               var_export($pgOk, true),
               $pgAwaits,
               $pgMs,
               var_export($PgOp->error ?? null, true)
            )
         );

         // # (b) PostgreSQL over TLS with 40 x 1 KiB small records (tripping < 8192 break heuristic)
         $pgTlsOk = true;
         $pgTlsAwaits = 2;
         $pgTlsMs = 0.0;
         $pgTlsErr = null;
         if (extension_loaded('openssl')) {
            $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
            $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
            openssl_x509_export($Certificate, $certPem);
            openssl_pkey_export($Key, $keyPem);
            $tmpDir = Temporaries::reserve('poll-edge-pg-tls');
            $pemFile = "{$tmpDir}/server.pem";
            file_put_contents($pemFile, "{$certPem}{$keyPem}");

            $TlsSrv = stream_socket_server(
               'tcp://127.0.0.1:0', $ec, $em,
               STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
               stream_context_create(['ssl' => ['local_cert' => $pemFile, 'verify_peer' => false]])
            );
            $tlsAddr = (string) stream_socket_get_name($TlsSrv, false);
            $pgTlsPayload = str_repeat('T', 40_960);
            $pgTlsWire = $pgRow($pgTlsPayload);

            $tlsPid = pcntl_fork();
            if ($tlsPid === -1) {
               throw new RuntimeException('Could not fork PostgreSQL TLS peer.');
            }
            if ($tlsPid === 0) {
               try {
                  $Peer = @stream_socket_accept($TlsSrv, 3.0);
                  @fclose($TlsSrv);
                  if (is_resource($Peer)) {
                     if (@stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
                        $r = [$Peer];
                        $w = $e = null;
                        if (@stream_select($r, $w, $e, 2) > 0) {
                           @fread($Peer, 4096);
                           // ! Flush in 1 KiB TLS records so every server record < 8192
                           $len = strlen($pgTlsWire);
                           for ($off = 0; $off < $len; $off += 1024) {
                              @fwrite($Peer, substr($pgTlsWire, $off, 1024));
                              fflush($Peer);
                           }
                        }
                     }
                     usleep(3_000_000);
                     @fclose($Peer);
                  }
               }
               finally {
                  posix_kill(posix_getpid(), SIGKILL);
                  exit(0);
               }
            }
            fclose($TlsSrv);

            $TlsClient = stream_socket_client(
               "ssl://{$tlsAddr}", $ec, $em, 3.0,
               STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
            );
            try {
               if ($TlsClient === false) {
                  throw new RuntimeException("PostgreSQL TLS client connect failed: {$em}");
               }
               stream_set_blocking($TlsClient, false);
               $PgTls = new SQL([
                  'driver' => 'pgsql',
                  'secure' => ['mode' => 'disable'],
                  'timeout' => 3.0,
                  'pool' => ['min' => 0, 'max' => 1],
               ]);
               // ! The driver detects the crypto stream by itself (`stream_get_meta_data()`),
               //   which arms its TLS `< 8192` break heuristic
               $PgTls->Connection->attach($TlsClient);
               $PgTlsOp = $PgTls->query('SELECT tls_val');
               [$pgTlsAwaits, $pgTlsMs] = $driveOnPoll($Loop, $PgTls, $PgTlsOp);
               $pgTlsErr = $PgTlsOp->error;
               $pgTlsOk = $PgTlsOp->finished && $pgTlsErr === null && $PgTlsOp->Result?->cell === $pgTlsPayload;
            }
            finally {
               $killPeer($tlsPid, $TlsClient);
            }
         }

         yield assert(
            assertion: $pgTlsOk && $pgTlsAwaits >= 2 && $pgTlsMs < 1500.0,
            description: sprintf(
               '(b) PostgreSQL over TLS (40 x 1 KiB small records) completes on ET Poll — ok=%s, awaits=%d, ms=%.1f, err=%s',
               var_export($pgTlsOk, true),
               $pgTlsAwaits,
               $pgTlsMs,
               var_export($pgTlsErr, true)
            )
         );

         // # (c) MySQL reply > 8 KiB (48 KiB burst then silence; MySQL reads 8192/wakeup)
         $myPayload = str_repeat('M', 49_152);
         $myWire = $mysqlRow($myPayload);
         [$mySock, $myPid] = $spawnPeer(static function (mixed $Server) use ($myWire): void {
            $r = [$Server];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 2) > 0) {
               @fread($Server, 4096);
               $off = 0;
               $len = strlen($myWire);
               while ($off < $len) {
                  $n = @fwrite($Server, substr($myWire, $off));
                  if ($n === false || $n === 0) {
                     break;
                  }
                  $off += $n;
               }
               fflush($Server);
            }
         });
         try {
            $MySQL = new SQL([
               'driver' => 'mysql',
               'secure' => ['mode' => 'disable'],
               'timeout' => 3.0,
               'pool' => ['min' => 0, 'max' => 1],
            ]);
            $MySQL->Connection->attach($mySock);
            $MyOp = $MySQL->query('SELECT val');
            [$myAwaits, $myMs] = $driveOnPoll($Loop, $MySQL, $MyOp);
            $myOk = $MyOp->finished && $MyOp->error === null && $MyOp->Result?->cell === $myPayload;
         }
         finally {
            $killPeer($myPid, $mySock);
         }

         yield assert(
            assertion: $myOk && $myAwaits >= 6 && $myMs < 1500.0,
            description: sprintf(
               '(c) MySQL > 8 KiB (48 KiB burst, 8 KiB/wakeup) completes on ET Poll — ok=%s, awaits=%d, ms=%.1f, err=%s',
               var_export($myOk, true),
               $myAwaits,
               $myMs,
               var_export($MyOp->error ?? null, true)
            )
         );

         // # (d) Redis reply > 16 KiB (64 KiB bulk string burst then silence; Redis reads 16384/wakeup)
         $rdPayload = str_repeat('R', 65_536);
         $rdWire = "\$65536\r\n{$rdPayload}\r\n";
         [$rdSock, $rdPid] = $spawnPeer(static function (mixed $Server) use ($rdWire): void {
            $r = [$Server];
            $w = $e = null;
            if (@stream_select($r, $w, $e, 2) > 0) {
               @fread($Server, 4096);
               $off = 0;
               $len = strlen($rdWire);
               while ($off < $len) {
                  $n = @fwrite($Server, substr($rdWire, $off));
                  if ($n === false || $n === 0) {
                     break;
                  }
                  $off += $n;
               }
               fflush($Server);
            }
         });
         try {
            $Redis = new KV([
               'driver' => 'redis',
               'secure' => ['mode' => 'disable'],
               'timeout' => 3.0,
               'pool' => ['min' => 0, 'max' => 1],
            ]);
            $Redis->Connection->attach($rdSock);
            $RdOp = $Redis->command('GET', ['big']);
            [$rdAwaits, $rdMs] = $driveOnPoll($Loop, $Redis, $RdOp);
            $rdOk = $RdOp->finished && $RdOp->error === null && $RdOp->response === $rdPayload;
         }
         finally {
            $killPeer($rdPid, $rdSock);
         }

         $scanning = $Loop->edge && $Loop->scanning;
         yield assert(
            assertion: $rdOk && $rdAwaits >= 4 && $rdMs < 1500.0 && $scanning === false,
            description: sprintf(
               '(d) Redis > 16 KiB (64 KiB burst, 16 KiB/wakeup) completes on ET Poll with scanning=false — ok=%s, awaits=%d, ms=%.1f, scanning=%s, err=%s',
               var_export($rdOk, true),
               $rdAwaits,
               $rdMs,
               var_export($scanning, true),
               var_export($RdOp->error ?? null, true)
            )
         );
      }
      finally {
         $Loop->destroy();
      }
   }
);
