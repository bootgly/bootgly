<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Events;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Pool;


return new Test(
   description: 'Pool::check() drains pending TLS records on multiplexed connections so close_notify closes the connection while live frames keep it usable (HCLI-35)',
   test: new Assertions(Case: function (): Generator {
      $pemPath = (string) tempnam(sys_get_temp_dir(), 'pool24');
      $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $csr = openssl_csr_new(['commonName' => 'localhost'], $pkey, ['digest_alg' => 'sha256']);
      $x509 = openssl_csr_sign($csr, null, $pkey, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($x509, $certOut);
      openssl_pkey_export($pkey, $keyOut);
      file_put_contents($pemPath, $certOut . $keyOut);

      $pids = [];
      $conns = [];
      $servers = [];

      $dialTLS = static function (Closure $PeerAction) use ($pemPath, &$pids, &$conns, &$servers): array {
         $ctx = stream_context_create(['ssl' => ['local_cert' => $pemPath, 'verify_peer' => false]]);
         $Srv = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
         $servers[] = $Srv;
         $addr = (string) stream_socket_get_name($Srv, false);

         $pid = pcntl_fork();
         if ($pid === 0) {
            $Peer = @stream_socket_accept($Srv, 5);
            if ($Peer !== false && @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true) {
               $PeerAction($Peer);
            }
            if (is_resource($Peer)) {
               @fclose($Peer);
            }
            @fclose($Srv);
            posix_kill(posix_getpid(), SIGKILL);
         }
         $pids[] = $pid;

         $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $readData = '';
         $Client->on(Events::DataRead, static function ($Socket, $Conn) use (&$readData): void {
            $readData .= $Conn->input;
         });
         $clientCtx = stream_context_create([
            'ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false,
               'allow_self_signed' => true,
            ]
         ]);
         $Socket = stream_socket_client("tcp://{$addr}", $ce, $cm, 5, STREAM_CLIENT_CONNECT, $clientCtx);
         $Connection = new Connection($Socket, true, $Client);
         $conns[] = $Connection;

         return [$Connection, &$readData];
      };

      try {
         // # 1. Direct TLS close_notify while parked (h2 capacity > 1)
         [$Conn1] = $dialTLS(static function ($Peer): void {
            // Immediately close cleanly with TLS close_notify (no app data)
            @stream_socket_enable_crypto($Peer, false);
         });
         usleep(80_000);
         $Pool1 = new Pool(['max' => 2]);
         $Pool1->attach($Conn1, capacity: 100);

         yield new Assertion(description: 'Pool::check() returns false and closes connection on parked TLS close_notify')
            ->expect([$Pool1->check($Conn1), $Conn1->status === Connection::STATUS_CLOSED])
            ->to->be([false, true])
            ->assert();

         yield new Assertion(description: 'Pool::acquire() discards the closed multiplexed connection')
            ->expect([$Pool1->acquire() === null, $Pool1->created === 0])
            ->to->be([true, true])
            ->assert();

         // # 2. Multiple TLS records followed by close_notify while parked
         [$Conn2] = $dialTLS(static function ($Peer): void {
            @fwrite($Peer, 'rec1');
            usleep(15_000);
            @fwrite($Peer, 'rec2');
            usleep(15_000);
            @fwrite($Peer, 'rec3');
            usleep(15_000);
            @stream_socket_enable_crypto($Peer, false);
         });
         usleep(120_000);
         $Pool2 = new Pool(['max' => 2]);
         $Pool2->attach($Conn2, capacity: 100);

         yield new Assertion(description: 'Pool::check() drains multi-record TLS stream + close_notify and reports dead')
            ->expect([$Pool2->check($Conn2), $Conn2->status === Connection::STATUS_CLOSED])
            ->to->be([false, true])
            ->assert();

         // # 3. Healthy TLS control frame while parked (peer stays open)
         $received = '';
         $ctx3 = stream_context_create(['ssl' => ['local_cert' => $pemPath, 'verify_peer' => false]]);
         $Srv3 = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx3);
         $servers[] = $Srv3;
         $addr3 = (string) stream_socket_get_name($Srv3, false);
         $pid3 = pcntl_fork();
         if ($pid3 === 0) {
            $Peer = @stream_socket_accept($Srv3, 5);
            if ($Peer !== false && @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true) {
               @fwrite($Peer, 'PINGFRAME');
               usleep(500_000);
               @fclose($Peer);
            }
            @fclose($Srv3);
            posix_kill(posix_getpid(), SIGKILL);
         }
         $pids[] = $pid3;

         $Client3 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $Client3->on(Events::DataRead, static function ($Socket, $Conn) use (&$received): void {
            $received .= $Conn->input;
         });
         $Socket3 = stream_socket_client("tcp://{$addr3}", $ce, $cm, 5, STREAM_CLIENT_CONNECT, stream_context_create([
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]
         ]));
         $Conn3 = new Connection($Socket3, true, $Client3);
         $conns[] = $Conn3;
         usleep(80_000);

         $Pool3 = new Pool(['max' => 2]);
         $Pool3->attach($Conn3, capacity: 100);
         $alive = $Pool3->check($Conn3);
         $acquired = $Pool3->acquire();

         yield new Assertion(description: 'Pool::check() drains live TLS frame into DataRead and keeps multiplexed connection reusable')
            ->expect([$alive, $received === 'PINGFRAME', $acquired === $Conn3])
            ->to->be([true, true, true])
            ->assert();
      }
      finally {
         foreach ($conns as $C) {
            $C->close();
         }
         foreach ($servers as $S) {
            if (is_resource($S)) {
               @fclose($S);
            }
         }
         foreach ($pids as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $st);
         }
         @unlink($pemPath);
      }
   })
);
