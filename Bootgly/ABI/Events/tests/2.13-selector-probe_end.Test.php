<?php

use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * `Probe::end()` answers what `feof()` answers, except that it never takes a
 * byte from the kernel queue of a TLS stream: an end behind bytes that wait
 * there (a `close_notify` is one) is told once they are read.
 */
return new Test(
   description: 'Selector\Probe::end() tells the end of a plain and of a TLS peer, and leaves what waits on the socket',
   skip: extension_loaded('openssl') === false,
   test: new Assertions(Case: function (): Generator {
      $Sockets = [];
      $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
      openssl_x509_export(openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']), $certificate);
      openssl_pkey_export($Key, $key);
      $PEM = Temporaries::reserve('abi-probe-end') . '/server.pem';
      file_put_contents($PEM, "{$certificate}{$key}");

      /** @return array{resource,resource} The end under test (the TLS server) and its peer. */
      $Open = static function (bool $secure) use (&$Sockets, $PEM): array {
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => $PEM, 'verify_peer' => false]])
         );
         $Peer = stream_socket_client(
            'tcp://' . stream_socket_get_name($Listener, false), $code, $message, 5, STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
         );
         $Near = stream_socket_accept($Listener, 5);
         fclose($Listener);
         array_push($Sockets, $Near, $Peer);
         stream_set_blocking($Near, false);
         stream_set_blocking($Peer, false);
         if ($secure) {
            $near = $far = false;
            $deadline = microtime(true) + 5;
            while (($near !== true || $far !== true) && microtime(true) < $deadline) {
               $far === true || $far = stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
               $near === true || $near = stream_socket_enable_crypto($Near, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            }
            if ($near !== true || $far !== true) {
               throw new RuntimeException('The TLS handshake did not complete.');
            }
         }

         return [$Near, $Peer];
      };
      $Queued = static fn ($Near): int => strlen((string) @stream_socket_recvfrom($Near, 65_536, STREAM_PEEK));

      $Answers = [];
      try {
         foreach (['plain' => false, 'TLS' => true] as $transport => $secure) {
            // # Nothing to read
            [$Near] = $Open($secure);
            $Answers[$transport]['open'] = Probe::end($Near);

            // # Bytes on the socket, then in PHP's own buffer, then none
            [$Near, $Peer] = $Open($secure);
            fwrite($Peer, 'bytes');
            // ! No `close_notify`: once the bytes are in PHP's buffer, the queue has only the end
            stream_socket_shutdown($Peer, STREAM_SHUT_WR);
            usleep(2_000);
            $before = $Queued($Near);
            $Answers[$transport]['bytes, then an end'] = Probe::end($Near);
            $Answers[$transport]['the bytes stay'] = $before > 0 && $Queued($Near) === $before;
            fread($Near, 2);
            $Answers[$transport]['bytes in the buffer of PHP'] = Probe::end($Near);
            fread($Near, 65_536);
            fread($Near, 65_536);
            $Answers[$transport]['all read'] = Probe::end($Near);

            // # An end with nothing before it
            [$Near, $Peer] = $Open($secure);
            stream_socket_shutdown($Peer, STREAM_SHUT_WR);
            usleep(2_000);
            $Answers[$transport]['an end alone'] = Probe::end($Near);
         }
      }
      finally {
         foreach ($Sockets as $Socket) {
            is_resource($Socket) && fclose($Socket);
         }
      }

      $expected = [
         'open' => false,
         'bytes, then an end' => false,
         'the bytes stay' => true,
         'bytes in the buffer of PHP' => false,
         'all read' => true,
         'an end alone' => true,
      ];
      yield new Assertion(description: 'an end is told only with no byte before it, on both transports, and no byte moves')
         ->expect($Answers, Op::Identical, ['plain' => $expected, 'TLS' => $expected])
         ->assert();
   })
);
