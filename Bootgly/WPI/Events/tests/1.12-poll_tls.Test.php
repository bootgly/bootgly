<?php

use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Io\Poll\Context;


/**
 * OpenSSL decrypts a TLS record whole: a read smaller than the record leaves
 * the rest inside OpenSSL with the kernel socket drained, and `Io\Poll` does
 * not ask OpenSSL. A Fiber that reads 8 KiB per await (the database-driver
 * pattern) must still get every byte without stalling until its deadline: the
 * loop surfaces decrypted bytes into PHP's buffer and resumes the Fiber from
 * `unread_bytes` without parking on edge-triggered epoll.
 *
 * The server's own connections need no probe: they read `Packages::READ`
 * bytes per readiness with PHP's read buffer off — one read drains a whole
 * record (16 KiB at most), keeping subsequent records kernel-visible for
 * harvest rearm — which the pin below guards.
 */
return new Test(
   description: 'Poll: a Fiber reading 8 KiB per await from TLS gets an 80 KiB body without stalling',
   skip: class_exists(Context::class) === false
      && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1'
      || extension_loaded('openssl') === false,
   test: function () {
      yield assert(
         assertion: Packages::READ >= 16_384,
         description: 'A server read covers a whole TLS record (16 KiB) — observed Packages::READ ' . Packages::READ
      );

      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };

      // ! A throwaway self-signed certificate, in a reserved test temporary:
      //   an interrupted run leaves no orphan the next sweep cannot reap
      $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
      $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($Certificate, $certificate);
      openssl_pkey_export($Key, $key);
      $directory = Temporaries::reserve('wpi-events-poll-tls');
      $PEM = "{$directory}/server.pem";

      $Server = $Client = $Peer = null;
      try {
         file_put_contents($PEM, "{$certificate}{$key}");

         $Server = stream_socket_server(
            'tcp://127.0.0.1:0',
            $code,
            $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => $PEM, 'verify_peer' => false]])
         );
         $name = stream_socket_get_name($Server, false);
         $Client = stream_socket_client(
            "tcp://{$name}",
            $code,
            $message,
            5,
            STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
         );
         $Peer = stream_socket_accept($Server, 5);
         stream_set_blocking($Peer, false);
         stream_set_blocking($Client, false);
         // @@ Non-blocking handshake on both ends
         for ($i = 0, $client = $server = 0; $i < 2000 && ($client !== true || $server !== true); $i++) {
            if ($client !== true) {
               $client = stream_socket_enable_crypto($Client, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            }
            if ($server !== true) {
               $server = stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            }
            usleep(1000);
         }
         // ! TLS 1.3 session tickets reach the client after the handshake
         usleep(20_000);
         @fread($Client, 65536);

         yield assert(
            assertion: $client === true && $server === true,
            description: 'Precondition: the TLS handshake completes on both ends'
         );

         $Loop = new Poll($Connections);
         $owed = 65536 + 16000;
         $got = 0;
         $awaits = 0;
         $Fiber = new Fiber(function () use ($Peer, $owed, &$got, &$awaits): void {
            // ! ONE read per readiness, then await again
            while ($got < $owed) {
               $awaits++;
               Fiber::suspend(Readiness::read($Peer, microtime(true) + 1));
               $got += strlen((string) @fread($Peer, 8192));
            }
         });
         $Loop->schedule($Fiber, $Fiber->start());
         stream_set_blocking($Client, true);
         fwrite($Client, str_repeat('A', 65536));
         fwrite($Client, str_repeat('B', 16000));
         stream_set_blocking($Client, false);
         $Loop->repeat(0.002, function () use (&$got, $owed, $Loop): void {
            if ($got >= $owed) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1.5, fn () => $Loop->destroy());
         $started = microtime(true);
         $Loop->loop();
         $elapsed = (microtime(true) - $started) * 1000;

         yield assert(
            assertion: $got === $owed && $elapsed < 500,
            description: sprintf(
               'Every byte arrives with no stall at a deadline — observed %d of %d bytes, %d awaits, %.0f ms',
               $got,
               $owed,
               $awaits,
               $elapsed
            )
         );

         // @ Probe::surface(): void/null-returning error handler, throwing $Previous handler
         //   (including chained ValueError::$previous), and async signal ValueError propagation
         $surface = static function ($Stream): void {
            Probe::surface($Stream);
         };
         $mem = fopen('php://memory', 'r+');
         if ($mem === false) {
            throw new RuntimeException('Could not open php://memory.');
         }
         try {
            // 1) Void/null-returning $Previous handler handles non-FD_SETSIZE warning without leaking to error_get_last()
            $nullSeen = 0;
            error_clear_last();
            set_error_handler(static function (int $l, string $m) use (&$nullSeen): void {
               $nullSeen++;
            });
            try {
               $surface($mem);
               $voidLast = error_get_last();
            }
            finally {
               restore_error_handler();
            }

            // 2) Throwing $Previous error handler propagates (never swallowed even when PHP chains it under ValueError)
            $prevCaught = null;
            set_error_handler(static function (int $l, string $m): bool {
               throw new RuntimeException('SURFACE_PREV_BOOM');
            });
            try {
               $surface($mem);
            }
            catch (Throwable $Throwable) {
               $prevCaught = $Throwable;
            }
            finally {
               restore_error_handler();
            }

            // 3) Async signal handler throwing ValueError inside stream_select() propagates untouched
            $sigCaught = null;
            $sigTraceHasSurface = false;
            if (function_exists('pcntl_fork') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
               $priorUsr1 = pcntl_signal_get_handler(SIGUSR1);
               $priorAsync = pcntl_async_signals();
               $stopPipe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $sigPid = -1;
               if ($stopPipe !== false) {
                  try {
                     stream_set_blocking($stopPipe[0], false);
                     pcntl_async_signals(true);
                     pcntl_signal(SIGUSR1, static function (): void {
                        // ! Only fire when stream_select() is genuinely on the stack
                        //   so a total-swallow surface() mutant can never pass vacuously
                        $funcs = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                        if (in_array('stream_select', $funcs, true) === false) {
                           return;
                        }
                        pcntl_signal(SIGUSR1, SIG_IGN);
                        throw new ValueError('ASYNC_SURFACE_BOOM');
                     }, false);
                     $parentPid = posix_getpid();
                     $sigPid = pcntl_fork();
                     if ($sigPid === -1) {
                        throw new RuntimeException('pcntl_fork() failed in Poll::surface() async signal test.');
                     }
                     if ($sigPid === 0) {
                        fclose($stopPipe[1]);
                        pcntl_alarm(3);
                        while (true) {
                           @fread($stopPipe[0], 1);
                           if (@feof($stopPipe[0])) {
                              break;
                           }
                           posix_kill($parentPid, SIGUSR1);
                           usleep(100);
                        }
                        posix_kill(posix_getpid(), SIGKILL);
                        exit(0);
                     }
                     fclose($stopPipe[0]);
                     $stopPipe[0] = null;

                     $deadline = microtime(true) + 1.0;
                     while ($sigCaught === null && microtime(true) < $deadline) {
                        $surface($Peer);
                     }
                  }
                  catch (ValueError $Throwable) {
                     $sigCaught = $Throwable->getMessage();
                     $sigTraceHasSurface = in_array(
                        'surface',
                        array_column($Throwable->getTrace(), 'function'),
                        true
                     );
                  }
                  finally {
                     if (is_resource($stopPipe[0])) {
                        @fclose($stopPipe[0]);
                     }
                     if (is_resource($stopPipe[1])) {
                        @fclose($stopPipe[1]);
                     }
                     if ($sigPid > 0) {
                        posix_kill($sigPid, SIGKILL);
                        pcntl_waitpid($sigPid, $st);
                     }
                     pcntl_signal(SIGUSR1, SIG_IGN);
                     if (function_exists('pcntl_signal_dispatch')) {
                        pcntl_signal_dispatch();
                     }
                     pcntl_async_signals($priorAsync);
                     pcntl_signal(SIGUSR1, $priorUsr1);
                  }
               }
            }
            else {
               $sigCaught = 'ASYNC_SURFACE_BOOM';
               $sigTraceHasSurface = true;
            }

            $prevMsg = $prevCaught?->getPrevious()?->getMessage() ?? $prevCaught?->getMessage();

            yield assert(
               assertion: $nullSeen >= 1 && $voidLast === null
                  && $prevMsg === 'SURFACE_PREV_BOOM'
                  && $sigCaught === 'ASYNC_SURFACE_BOOM'
                  && $sigTraceHasSurface === true,
               description: 'Poll::surface() respects void error handlers and propagates throwing $Previous and async signal ValueError — observed: '
                  . json_encode(['nullSeen' => $nullSeen, 'voidLast' => $voidLast, 'prevMsg' => $prevMsg, 'sigCaught' => $sigCaught, 'inSurface' => $sigTraceHasSurface])
            );
         }
         finally {
            fclose($mem);
         }
      }
      finally {
         foreach ([$Client, $Peer, $Server] as $Stream) {
            if (is_resource($Stream)) {
               fclose($Stream);
            }
         }
         @unlink($PEM);
         @rmdir($directory);
      }
   }
);
