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
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Io\Poll\Context;


/**
 * TLS record-boundary and TLS 1.3 Finished+request delivery under ET `Poll`
 * and `Select` (`OL-POLL-1` Phase 2):
 *
 * (a) 64 back-to-back 1 KiB TLS records in one burst → all 64 KiB received
 *     intact by server `Packages::reading()` in < 0.9 s while the client stays
 *     silent for 1.2 s (a stall cannot hide behind the client's FIN edge);
 * (b) 4 x 16 KiB (= 64 KiB) TLS records in one burst → all 64 KiB received
 *     intact under the same bound (proves `Packages::reading()`'s
 *     1-record-per-`fread` never deadlocks requests > 16 KiB under ET: a TLS
 *     read with records behind it never claims `drained`);
 * (c) TLS 1.3 HTTP GET sent immediately with client Finished (no further
 *     client bytes ever sent) → answered promptly with `200 OK`;
 * (d) `$Loop->scanning === false` on Poll across all TLS connections.
 */
return new Test(
   description: 'TCP_Server_CLI TLS: 64x1 KiB records, 4x16 KiB records, and TLS 1.3 Finished+GET all deliver without stall',
   skip: extension_loaded('openssl') === false,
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
      $oldMaxPendingHs = TCP_Server_CLI::$maxPendingHandshakes;
      $oldRecycling = TCP_Server_CLI::$recycling;

      $Sockets = [];
      Display::show(Display::NONE);

      $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
      $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($Certificate, $certPem);
      openssl_pkey_export($Key, $keyPem);
      $tmpDir = Temporaries::reserve('tcp-167-tls-records');
      $pemFile = "{$tmpDir}/server.pem";
      file_put_contents($pemFile, "{$certPem}{$keyPem}");

      try {
         Timer::del();
         TCP_Server_CLI::$context = [
            'ssl' => [
               'local_cert' => $pemFile,
               'verify_peer' => false,
            ],
         ];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$maxPendingHandshakes = 16;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Collection)
            : new Select($Collection);
         TCP_Server_CLI::$Event = $Loop;

         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $ec, $em,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(TCP_Server_CLI::$context)
         );
         if ($Listener === false) {
            throw new RuntimeException("Could not bind TLS listener: {$em}");
         }
         stream_set_blocking($Listener, false);
         $Sockets[] = $Listener;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);
         $addr = (string) stream_socket_get_name($Listener, false);
         $Loop->add($Listener, $Loop::EVENT_CONNECT, true);

         $received = '';
         $targetBytes = 0;
         $replyMode = false;
         $doneAt = 0.0;
         SAPI::$Handler = static function (string $chunk) use (&$received, &$targetBytes, &$replyMode, &$doneAt, $Loop): string {
            if ($replyMode) {
               $received .= $chunk;
               if (str_contains($received, "\r\n\r\n")) {
                  return "HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nTLS3";
               }

               return '';
            }
            $received .= $chunk;
            if ($targetBytes > 0 && strlen($received) >= $targetBytes) {
               $doneAt = microtime(true);
               $Loop->loop = false;
            }

            return '';
         };

         // ! Helper: fork a blocking TLS client so handshake + exact record burst run cleanly
         $runClient = static function (Closure $ClientWork) use ($addr): array {
            $Channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Channel === false) {
               throw new RuntimeException('Could not open client report channel.');
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
               throw new RuntimeException('Could not fork TLS client.');
            }
            if ($pid === 0) {
               fclose($Channel[0]);
               $res = ['ok' => false, 'reply' => ''];
               try {
                  $res = $ClientWork($addr);
               }
               catch (Throwable $T) {
                  $res = ['ok' => false, 'error' => $T->getMessage()];
               }
               fwrite($Channel[1], (string) json_encode($res));
               fclose($Channel[1]);
               posix_kill(posix_getpid(), SIGKILL);
               exit(0);
            }
            fclose($Channel[1]);

            return [$pid, $Channel[0]];
         };
         $reapClient = static function (array $Handle): array {
            [$pid, $Read] = $Handle;
            $deadline = microtime(true) + 3.0;
            $waited = 0;
            $status = 0;
            while ($waited === 0 && microtime(true) < $deadline) {
               $waited = pcntl_waitpid($pid, $status, WNOHANG);
               if ($waited === 0) {
                  usleep(5_000);
               }
            }
            if ($waited === 0) {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $status);
            }
            $out = json_decode((string) stream_get_contents($Read), true);
            fclose($Read);

            return is_array($out) ? $out : [];
         };

         // # (a) 64 back-to-back 1 KiB TLS records (64 KiB total) then client silence
         $received = '';
         $targetBytes = 65_536;
         $replyMode = false;
         $expectedA = '';
         for ($i = 0; $i < 64; $i++) {
            $expectedA .= str_repeat(chr(65 + ($i % 26)), 1024);
         }
         $HandleA = $runClient(static function (string $addr) use ($expectedA): array {
            $Client = stream_socket_client(
               "ssl://{$addr}", $ec, $em, 3.0,
               STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
            );
            if ($Client === false) {
               return ['ok' => false, 'error' => $em];
            }
            // ! Flush 64 separate 1 KiB TLS records back-to-back, then hold open silently
            for ($i = 0; $i < 64; $i++) {
               fwrite($Client, substr($expectedA, $i * 1024, 1024));
               fflush($Client);
            }
            // ! Hold the socket open without FIN past the bound below, so only the
            //   per-dispatch TLS rearm (never a FIN edge) can drain the queued records
            usleep(1_200_000);
            fclose($Client);

            return ['ok' => true];
         });
         $doneAt = 0.0;
         $startedA = microtime(true);
         $Loop->loop = true;
         $Stop = $Loop->defer(microtime(true) + 2.5, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->cancel($Stop);
         $repA = $reapClient($HandleA);
         $tookA = $doneAt > 0.0 ? $doneAt - $startedA : -1.0;
         $okA = strlen($received) === 65_536 && $received === $expectedA && ($repA['ok'] ?? false) === true
            && $tookA >= 0.0 && $tookA < 0.9;

         yield assert(
            assertion: $okA,
            description: '(a) 64 back-to-back 1 KiB TLS records arrive intact in < 0.9 s, before the client FIN — observed len='
               . strlen($received) . ', took=' . round($tookA, 3) . ' s, client=' . json_encode($repA)
         );

         // # (b) 4 x 16 KiB (= 64 KiB) TLS records in one burst then client silence
         $received = '';
         $targetBytes = 65_536;
         $replyMode = false;
         $expectedB = str_repeat('0123456789ABCDEF', 4096);
         $HandleB = $runClient(static function (string $addr) use ($expectedB): array {
            $Client = stream_socket_client(
               "ssl://{$addr}", $ec, $em, 3.0,
               STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
            );
            if ($Client === false) {
               return ['ok' => false, 'error' => $em];
            }
            fwrite($Client, $expectedB);
            fflush($Client);
            // ! Silent past the bound below (no FIN edge to rescue a stall)
            usleep(1_200_000);
            fclose($Client);

            return ['ok' => true];
         });
         $doneAt = 0.0;
         $startedB = microtime(true);
         $Loop->loop = true;
         $Stop = $Loop->defer(microtime(true) + 2.5, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->cancel($Stop);
         $repB = $reapClient($HandleB);
         $tookB = $doneAt > 0.0 ? $doneAt - $startedB : -1.0;
         $okB = strlen($received) === 65_536 && $received === $expectedB && ($repB['ok'] ?? false) === true
            && $tookB >= 0.0 && $tookB < 0.9;

         yield assert(
            assertion: $okB,
            description: '(b) 4 x 16 KiB (64 KiB) TLS burst arrives intact in < 0.9 s, before the client FIN, without deadlocking past 16 KiB — observed len='
               . strlen($received) . ', took=' . round($tookB, 3) . ' s, client=' . json_encode($repB)
         );

         // # (c) TLS 1.3 Finished + immediate GET in the same flight (no further client bytes)
         $received = '';
         $targetBytes = 0;
         $replyMode = true;
         $HandleC = $runClient(static function (string $addr): array {
            $Client = stream_socket_client(
               "tcp://{$addr}", $ec, $em, 3.0,
               STREAM_CLIENT_CONNECT,
               stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
            );
            if ($Client === false) {
               return ['ok' => false, 'error' => $em];
            }
            $method = defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')
               ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
               : STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (@stream_socket_enable_crypto($Client, true, $method) !== true) {
               fclose($Client);

               return ['ok' => false, 'error' => 'tls13 handshake failed'];
            }
            // ! Send GET immediately right after client Finished, then send NOTHING else
            fwrite($Client, "GET /tls13 HTTP/1.1\r\nHost: localhost\r\n\r\n");
            fflush($Client);
            stream_set_timeout($Client, 1);
            $reply = '';
            $dl = microtime(true) + 1.5;
            while (microtime(true) < $dl && str_contains($reply, 'TLS3') === false) {
               $c = @fread($Client, 4096);
               if (is_string($c) && $c !== '') {
                  $reply .= $c;
               }
            }
            fclose($Client);

            return ['ok' => str_contains($reply, 'TLS3'), 'reply' => $reply];
         });
         $Loop->loop = true;
         $Loop->repeat(0.005, static function () use ($HandleC, $Loop): void {
            $st = 0;
            if (pcntl_waitpid($HandleC[0], $st, WNOHANG) > 0) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 2.5, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $repC = $reapClient($HandleC);
         $scanning = $Loop instanceof Poll ? ($Loop->edge && $Loop->scanning) : false;
         $Loop->destroy();

         yield assert(
            assertion: ($repC['ok'] ?? false) === true && $scanning === false,
            description: '(c) TLS 1.3 Finished+GET answered promptly with no further client bytes and scanning=false — observed: '
               . json_encode([$repC, 'scanning' => $scanning])
         );
      }
      finally {
         foreach (Connections::$Connections as $Connection) {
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
         TCP_Server_CLI::$maxPendingHandshakes = $oldMaxPendingHs;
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
