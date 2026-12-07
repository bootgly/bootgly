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
use const E_USER_WARNING;
use const STREAM_CRYPTO_METHOD_TLS_CLIENT;
use const STREAM_CRYPTO_METHOD_TLS_SERVER;
use const STREAM_SHUT_WR;
use function assert;
use function error_clear_last;
use function error_get_last;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function is_resource;
use function restore_error_handler;
use function set_error_handler;
use function str_repeat;
use function stream_context_create;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function trigger_error;
use Closure;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


/**
 * TCP-79 — a failed TLS write closes the connection at once.
 *
 * PHP reports a failed `SSL_write()` as a zero-byte write, the same value a
 * full socket returns. Read as backpressure, the unsent output stayed parked
 * behind the write watcher of a socket that never stops being writable, and
 * the worker spun on it until the write deadline (30 s). Pinned on real TLS
 * connections, with a `Select` loop installed and the dispatch the reactor
 * makes driven by hand:
 *
 * - a live peer that does not read keeps its connection and its owed output
 *   — a full socket is backpressure, even when an unrelated suppressed
 *   warning was raised right before the write;
 * - a peer that resets the connection while output is owed: the next write
 *   dispatch closes it and drops the output and the write watcher;
 * - a live peer that half-closed its side after the request keeps its
 *   connection and its owed output, as a peer that does not read does;
 * - the same reset under an application error handler that returns nothing,
 *   so no error is recorded: it still closes;
 * - a peer whose TCP connection stays open but whose TLS session went fatal
 *   (a corrupt record), under that handler too: the same.
 *
 * After a reset, OpenSSL 3.0 raises no warning at all: there only the lost
 * peer tells the failure apart, and the reset case pins it.
 *
 * Like `1.43`, it leaves `TCP_Server_CLI::$Event` and `Server::$Handler` set
 * when they were uninitialized before it ran.
 */
return new Test(
   description: 'TCP_Server_CLI: a failed TLS write closes the connection at once instead of spinning until the write deadline',
   test: function () {
      $HadEvent = new ReflectionProperty(TCPServer::class, 'Event')->isInitialized();
      $OldEvent = $HadEvent ? TCPServer::$Event : null;
      $OldDecoder = TCPServer::$Decoder;
      $OldEncoder = TCPServer::$Encoder;
      $HadHandler = new ReflectionProperty(SAPI::class, 'Handler')->isInitialized();
      $OldHandler = $HadHandler ? SAPI::$Handler : null;
      $OldPending = TCPServer::$maxPendingBytes;
      $OldWorkerPending = TCPServer::$maxWorkerPendingBytes;
      $Sockets = [];
      /** @var array<int,Connection> $Connections */
      $Connections = [];
      $handling = false;

      // ! Wait (bounded) until the server end has something to read; a relay,
      //   when there is one, carries the bytes there meanwhile.
      $await = static function ($Socket, null|Closure $Pump = null): void {
         $deadline = (int) hrtime(true) + 1_000_000_000;
         do {
            if ($Pump !== null) {
               $Pump();
            }
            if (is_resource($Socket) === false) {
               return;
            }
            $Reads = [$Socket];
            $Writes = null;
            $Excepts = null;
            if ((int) @stream_select($Reads, $Writes, $Excepts, 0, 1_000) > 0) {
               return;
            }
         } while ((int) hrtime(true) < $deadline);
      };
      // ! A TLS listener and a plain TCP connection to it, both ends
      //   nonblocking; the handshake is driven by `$handshake`.
      $connect = static function () use (&$Sockets): array {
         $Listener = @stream_socket_server(
            'tcp://127.0.0.1:0',
            $code,
            $message,
            context: stream_context_create(['ssl' => [
               'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
               'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
               'verify_peer' => false,
            ]])
         );
         if ($Listener === false) {
            throw new RuntimeException("1.44 could not listen: {$code} {$message}");
         }
         $Sockets[] = $Listener;
         $address = (string) stream_socket_get_name($Listener, false);
         $Client = @stream_socket_client(
            "tcp://{$address}",
            $code,
            $message,
            2,
            context: stream_context_create(['ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false,
               'allow_self_signed' => true,
            ]])
         );
         $Server = is_resource($Client) ? @stream_socket_accept($Listener, 2) : false;
         if (is_resource($Client) === false || is_resource($Server) === false) {
            throw new RuntimeException('1.44 could not connect the TLS pair.');
         }
         foreach ([$Client, $Server] as $Socket) {
            $Sockets[] = $Socket;
            stream_set_blocking($Socket, false);
         }

         return [$Server, $Client];
      };
      $handshake = static function ($Server, $Client, null|Closure $Pump = null): void {
         $client = 0;
         $server = 0;
         $deadline = (int) hrtime(true) + 2_000_000_000;
         while (($client !== true || $server !== true) && (int) hrtime(true) < $deadline) {
            if ($Pump !== null) {
               $Pump();
            }
            if ($client !== true) {
               $client = @stream_socket_enable_crypto($Client, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            }
            if ($Pump !== null) {
               $Pump();
            }
            if ($server !== true) {
               $server = @stream_socket_enable_crypto($Server, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            }
            if ($client === false || $server === false) {
               throw new RuntimeException('1.44 TLS handshake failed.');
            }
         }
         if ($client !== true || $server !== true) {
            throw new RuntimeException('1.44 TLS handshake timed out.');
         }
      };

      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCPServer::$context) ? TCPServer::$context : null;
      TCPServer::$context = [];

      try {
         $Collection = new ReflectionClass(Connections::class)->newInstanceWithoutConstructor();
         $Selector = new Select($Collection);
         TCPServer::$Event = $Selector;
         $Writes = new ReflectionProperty(Select::class, 'writes');
         $writable = static function ($Socket) use ($Writes, $Selector): bool {
            /** @var array<int,resource> $Watched */
            $Watched = $Writes->getValue($Selector);

            return isSet($Watched[(int) $Socket]);
         };
         TCPServer::$Decoder = null;
         TCPServer::$Encoder = null;
         // ! Far more than the loopback buffers take from a peer that does
         //   not read (several MiB once they autotune): the response always
         //   leaves owed output behind, within raised retention limits.
         TCPServer::$maxPendingBytes = 256 * 1024 * 1024;
         TCPServer::$maxWorkerPendingBytes = 512 * 1024 * 1024;
         $body = str_repeat('x', 32 * 1024 * 1024);
         SAPI::$Handler = static fn (): string => $body;

         // # A live peer that does not read: backpressure, never a failure
         [$Server, $Client] = $connect();
         $handshake($Server, $Client);
         $Connection = new Connection($Server, '127.0.0.1', 40160);
         $Connections[] = $Connection;
         $Connection->encrypted = true;
         $Selector->add($Server, Select::EVENT_READ, $Connection);

         fwrite($Client, 'request;');
         $await($Server);
         $Connection->reading($Server);
         $owed = strlen($Connection->pendingBuffer);

         // @ Write dispatches on the full socket, each after an unrelated
         //   suppressed warning: a zero-byte write that only follows a stale
         //   error is still backpressure
         $stale = true;
         for ($i = 0; $i < 3; $i++) {
            @trigger_error('1.44 stale warning', E_USER_WARNING);
            $stale = $stale && error_get_last() !== null;
            $Connection->writing($Server);
         }

         yield assert(
            assertion: $owed > 0 && $stale
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->pendingBuffer !== ''
               && $writable($Server),
            description: "a live peer that does not read keeps its connection and its owed output (owed: {$owed} bytes)"
         );

         // # The peer resets the connection while output is owed
         fclose($Client);
         $await($Server);
         // @ The reactor dispatches the read (the reset) first, then the
         //   write the socket stays ready for
         $Connection->reading($Server);
         $Connection->writing($Server);

         yield assert(
            assertion: $Connection->status > Connections::STATUS_ESTABLISHED
               && $Connection->pendingBuffer === ''
               && $writable($Server) === false,
            description: 'a peer that resets the connection while output is owed: the next write closes it and drops the output'
         );

         // # A live peer that half-closed its side: still backpressure
         [$Server, $Half] = $connect();
         $handshake($Server, $Half);
         $Connection = new Connection($Server, '127.0.0.1', 40163);
         $Connections[] = $Connection;
         $Connection->encrypted = true;
         $Selector->add($Server, Select::EVENT_READ, $Connection);

         fwrite($Half, 'request;');
         $await($Server);
         $Connection->reading($Server);
         $owed = strlen($Connection->pendingBuffer);

         stream_socket_shutdown($Half, STREAM_SHUT_WR);
         $await($Server);
         $Connection->reading($Server);
         for ($i = 0; $i < 3; $i++) {
            $Connection->writing($Server);
         }

         yield assert(
            assertion: $owed > 0
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->pendingBuffer !== ''
               && $writable($Server),
            description: "a live peer that half-closed its side keeps its connection and its owed output (owed: {$owed} bytes)"
         );

         // # The same reset, with no error recorded for the failed write
         [$Server, $Client] = $connect();
         $handshake($Server, $Client);
         $Connection = new Connection($Server, '127.0.0.1', 40162);
         $Connections[] = $Connection;
         $Connection->encrypted = true;
         $Selector->add($Server, Select::EVENT_READ, $Connection);

         fwrite($Client, 'request;');
         $await($Server);
         $Connection->reading($Server);
         $owed = strlen($Connection->pendingBuffer);

         fclose($Client);
         $await($Server);
         // ! An application handler that does not return false (here it
         //   returns nothing) keeps PHP from recording any error, `@` included
         set_error_handler(static function (): void {});
         $handling = true;
         error_clear_last();
         $Connection->reading($Server);
         $Connection->writing($Server);
         $recorded = error_get_last();
         restore_error_handler();
         $handling = false;

         yield assert(
            assertion: $owed > 0 && $recorded === null
               && $Connection->status > Connections::STATUS_ESTABLISHED
               && $Connection->pendingBuffer === ''
               && $writable($Server) === false,
            description: "a reset under an application handler that records no error: the next write still closes it (owed: {$owed} bytes)"
         );

         // # The TCP connection stays open, the TLS session goes fatal: a relay
         //   sits between the client and the server, and a corrupt record is
         //   injected on its server side
         [$Server, $Near] = $connect();
         [$Far, $Client] = (static function () use (&$Sockets): array {
            $Front = @stream_socket_server('tcp://127.0.0.1:0', $code, $message);
            if ($Front === false) {
               throw new RuntimeException("1.44 could not listen: {$code} {$message}");
            }
            $Sockets[] = $Front;
            $front = (string) stream_socket_get_name($Front, false);
            $Client = @stream_socket_client(
               "tcp://{$front}",
               $code,
               $message,
               2,
               context: stream_context_create(['ssl' => [
                  'verify_peer' => false,
                  'verify_peer_name' => false,
                  'allow_self_signed' => true,
               ]])
            );
            $Far = is_resource($Client) ? @stream_socket_accept($Front, 2) : false;
            if (is_resource($Client) === false || is_resource($Far) === false) {
               throw new RuntimeException('1.44 could not connect the relay.');
            }
            foreach ([$Client, $Far] as $Socket) {
               $Sockets[] = $Socket;
               stream_set_blocking($Socket, false);
            }

            return [$Far, $Client];
         })();
         // ! The relay: `$Far` is the client's end, `$Near` the server's
         $Pump = static function () use ($Near, $Far): void {
            $up = @fread($Far, 65_536);
            if ($up !== false && $up !== '') {
               @fwrite($Near, $up);
            }
            $down = @fread($Near, 65_536);
            if ($down !== false && $down !== '') {
               @fwrite($Far, $down);
            }
         };
         $handshake($Server, $Client, $Pump);
         $Connection = new Connection($Server, '127.0.0.1', 40161);
         $Connections[] = $Connection;
         $Connection->encrypted = true;
         $Selector->add($Server, Select::EVENT_READ, $Connection);

         fwrite($Client, 'request;');
         $await($Server, $Pump);
         $Connection->reading($Server);
         $owed = strlen($Connection->pendingBuffer);

         // @ A corrupt application record: the server's TLS session fails
         //   on it, while its TCP connection stays open
         @fwrite($Near, "\x17\x03\x03\x00\x20" . str_repeat("\x00", 32));
         $await($Server);
         // ! Under the application handler that records nothing: the failed
         //   write is still told apart
         set_error_handler(static function (): void {});
         $handling = true;
         $Connection->reading($Server);
         // @ The relay keeps draining what the server already sent, so its
         //   socket is writable again — the reactor dispatches the write
         $deadline = (int) hrtime(true) + 1_000_000_000;
         while ((int) hrtime(true) < $deadline) {
            $down = @fread($Near, 1_048_576);
            if ($down === false || $down === '') {
               break;
            }
         }
         $Connection->writing($Server);
         restore_error_handler();
         $handling = false;

         yield assert(
            assertion: $owed > 0
               && $Connection->status > Connections::STATUS_ESTABLISHED
               && $Connection->pendingBuffer === ''
               && $writable($Server) === false,
            description: "a TLS session that went fatal on an open connection, under an application handler that records no error: the next write closes it and drops the output (owed: {$owed} bytes)"
         );
      }
      finally {
         if ($oldContext !== null) {
            TCPServer::$context = $oldContext;
         }
         if ($handling) {
            restore_error_handler();
         }
         foreach ($Connections as $Connection) {
            $Connection->close();
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
         TCPServer::$Decoder = $OldDecoder;
         TCPServer::$Encoder = $OldEncoder;
         TCPServer::$maxPendingBytes = $OldPending;
         TCPServer::$maxWorkerPendingBytes = $OldWorkerPending;
         if ($OldHandler instanceof Closure) {
            SAPI::$Handler = $OldHandler;
         }
         if ($HadEvent && $OldEvent !== null) {
            TCPServer::$Event = $OldEvent;
         }
      }
   }
);
