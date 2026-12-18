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
use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SHUT_WR;
use const STREAM_SOCK_STREAM;
use function assert;
use function count;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function hrtime;
use function is_resource;
use function ord;
use function stream_context_create;
use function stream_get_meta_data;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function strpos;
use Closure;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Server_Packages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


/**
 * TCP-75 / TCP-71 — a close after the last response lingers, on plain TCP
 * and on TLS.
 *
 * Pinned on real connections, with a `Select` loop installed:
 *
 * - a `Connection: close` response written at once, and one that drains
 *   behind owed output, end in a lingering close: the write side is shut,
 *   the peer reads the response and EOF, and what it still sends is
 *   discarded — never answered with a reset — until its own EOF closes; a
 *   response pipelined behind others that ends the connection lingers too,
 *   and nothing behind it runs — nor behind a close a handler asked for
 *   while output was owed, once that output drained;
 * - a second `linger()` on a lingering connection changes nothing: one
 *   deadline timer;
 * - over TLS the same close sends `close_notify` before the FIN — read raw
 *   on the wire through a plain relay, on TLS 1.2 where the alert record is
 *   visible — so the peer reads the response and a clean EOF, and its late
 *   records are discarded.
 *
 * Like `1.42`, it leaves `TCP_Server_CLI::$Event` and `Server::$Handler` set
 * when they were uninitialized before it ran: a later case must not rely on
 * them being unset.
 */
return new Test(
   description: 'TCP_Server_CLI: a close after the last response lingers, on plain TCP and on TLS',
   test: function () {
      $HadEvent = new ReflectionProperty(TCPServer::class, 'Event')->isInitialized();
      $OldEvent = $HadEvent ? TCPServer::$Event : null;
      $OldDecoder = TCPServer::$Decoder;
      $OldEncoder = TCPServer::$Encoder;
      $HadHandler = new ReflectionProperty(SAPI::class, 'Handler')->isInitialized();
      $OldHandler = $HadHandler ? SAPI::$Handler : null;
      $Sockets = [];
      /** @var array<int,Connection> $Connections */
      $Connections = [];

      $pair = static function () use (&$Sockets): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('1.43 could not open a socket pair.');
         }
         foreach ($Pair as $Socket) {
            stream_set_blocking($Socket, false);
            $Sockets[] = $Socket;
         }

         return $Pair;
      };
      // ! Wait (bounded) until the server end has something to read; a relay,
      //   when there is one, carries the bytes there meanwhile.
      $await = static function ($Socket, null|Closure $Pump = null): void {
         $deadline = (int) hrtime(true) + 1_000_000_000;
         do {
            if ($Pump !== null) {
               $Pump();
            }
            // ? Closed by the server already: nothing left to wait for, and
            //   the case's own assertion names what broke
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
      // ! Everything the peer can read now: the bytes, and whether EOF follows.
      $receive = static function ($Client, null|Closure $Pump = null): array {
         $wire = '';
         $deadline = (int) hrtime(true) + 1_000_000_000;
         while ((int) hrtime(true) < $deadline) {
            if ($Pump !== null) {
               $Pump();
            }
            $chunk = @fread($Client, 65_536);
            if ($chunk === false) {
               return [$wire, false];
            }
            if ($chunk === '') {
               if (feof($Client)) {
                  return [$wire, true];
               }
               $Reads = [$Client];
               $Writes = null;
               $Excepts = null;
               @stream_select($Reads, $Writes, $Excepts, 0, 1_000);
               continue;
            }
            $wire .= $chunk;
         }

         return [$wire, false];
      };

      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCPServer::$context) ? TCPServer::$context : null;
      TCPServer::$context = [];

      try {
         $Collection = new ReflectionClass(Connections::class)->newInstanceWithoutConstructor();
         $Selector = new Select($Collection);
         TCPServer::$Event = $Selector;
         $Reads = new ReflectionProperty(Select::class, 'reads');
         $watched = static function ($Socket) use ($Reads, $Selector): bool {
            /** @var array<int,resource> $Watched */
            $Watched = $Reads->getValue($Selector);

            return isSet($Watched[(int) $Socket]);
         };
         TCPServer::$Decoder = null;
         TCPServer::$Encoder = null;
         $hits = 0;
         // ! The handler run that asks to close (`Connection: close`), and the
         //   one that asks to close once owed output drains.
         $closing = 0;
         $draining = 0;
         $Current = null;
         SAPI::$Handler = static function () use (&$hits, &$closing, &$draining, &$Current): string {
            $hits++;
            if ($hits === $closing && $Current instanceof Connection) {
               $Current->closeAfterWrite = true;
            }
            if ($hits === $draining && $Current instanceof Connection) {
               $Current->closeAfterDrain = true;
            }
            return 'answer;';
         };

         // # TCP-75: a close-delimited response written at once lingers
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40143);
         $Connections[] = $Connection;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Connection->closeAfterWrite = true;

         fwrite($Client, 'request;');
         $Connection->reading($Server);
         [$wire, $EOF] = $receive($Client);

         yield assert(
            assertion: $wire === 'answer;' && $EOF
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0
               && $watched($Server),
            description: "a response that ends the connection is followed by EOF, not a close: the connection lingers (peer read: {$wire})"
         );

         // @ The peer is still sending: discarded, never handled
         fwrite($Client, 'late-request;');
         $await($Server);
         $Connection->reading($Server);

         yield assert(
            assertion: $hits === 1
               && $Connection->status === Connections::STATUS_ESTABLISHED,
            description: "what the peer sends while the connection lingers is discarded (handler runs: {$hits})"
         );

         // @ The peer's EOF ends the lingering
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         $await($Server);
         $Connection->reading($Server);

         yield assert(
            assertion: $Connection->status > Connections::STATUS_ESTABLISHED
               && $Connection->lingering === 0,
            description: 'the peer EOF closes the lingering connection'
         );

         // # TCP-75: a close-delimited response that drains lingers too
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40144);
         $Connections[] = $Connection;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Connection->pendingBuffer = 'queued-tail;';
         $Connection->closeAfterDrain = true;

         $Connection->writing($Server);
         [$wire, $EOF] = $receive($Client);

         yield assert(
            assertion: $wire === 'queued-tail;' && $EOF
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0
               && $watched($Server),
            description: "a close that waited for owed output lingers once it drains (peer read: {$wire})"
         );

         // @ A second linger changes nothing: the write side is already shut
         //   and one deadline timer runs (the loop's deadline timers live in
         //   the timer engine it composes)
         $Store = new ReflectionProperty(Select::class, 'Timers')->getValue($Selector);
         $Timers = new ReflectionProperty(Timers::class, 'MonotonicTimers');
         $timers = count($Timers->getValue($Store));
         new ReflectionMethod($Connection, 'linger')->invoke($Connection);

         yield assert(
            assertion: count($Timers->getValue($Store)) === $timers
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0,
            description: 'lingering again on a lingering connection adds no second deadline timer'
         );

         // @ The same close completed by a write on an idle writer
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40145);
         $Connections[] = $Connection;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Connection->closeAfterDrain = true;

         $Connection->writing($Server, null, 'last;');
         [$wire, $EOF] = $receive($Client);

         yield assert(
            assertion: $wire === 'last;' && $EOF
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0,
            description: "a pending close completed at once by a write lingers too (peer read: {$wire})"
         );

         // # TCP-71: over TLS, the lingering close sends close_notify first.
         //   A plain relay sits between the client and the server, so the
         //   bytes the server sends are read raw; TLS 1.2 keeps the record
         //   type of the alert visible on the wire (TLS 1.3 hides it).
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
         $Front = @stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         if ($Listener === false || $Front === false) {
            throw new RuntimeException("1.43 could not listen: {$code} {$message}");
         }
         $Sockets[] = $Listener;
         $Sockets[] = $Front;
         $front = (string) stream_socket_get_name($Front, false);
         $address = (string) stream_socket_get_name($Listener, false);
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
         $Near = is_resource($Client) ? @stream_socket_accept($Front, 2) : false;
         $Far = @stream_socket_client("tcp://{$address}", $code, $message, 2);
         $Server = is_resource($Far) ? @stream_socket_accept($Listener, 2) : false;
         if (
            is_resource($Client) === false || is_resource($Near) === false
            || is_resource($Far) === false || is_resource($Server) === false
         ) {
            throw new RuntimeException('1.43 could not connect the TLS pair.');
         }
         foreach ([$Client, $Near, $Far, $Server] as $Socket) {
            $Sockets[] = $Socket;
            stream_set_blocking($Socket, false);
         }
         // ! The relay: bytes and EOF cross it both ways; what the server
         //   sends is kept raw
         $raw = '';
         $ended = [false, false];
         $Pump = static function () use (&$raw, &$ended, $Near, $Far): void {
            $up = @fread($Near, 65_536);
            if ($up !== false && $up !== '') {
               @fwrite($Far, $up);
            }
            else if ($ended[0] === false && feof($Near)) {
               $ended[0] = true;
               stream_socket_shutdown($Far, STREAM_SHUT_WR);
            }
            $down = @fread($Far, 65_536);
            if ($down !== false && $down !== '') {
               $raw .= $down;
               @fwrite($Near, $down);
            }
            else if ($ended[1] === false && feof($Far)) {
               $ended[1] = true;
               stream_socket_shutdown($Near, STREAM_SHUT_WR);
            }
         };

         // @@ Handshake both ends in turn, through the relay
         $client = 0;
         $server = 0;
         $deadline = (int) hrtime(true) + 2_000_000_000;
         while (($client !== true || $server !== true) && (int) hrtime(true) < $deadline) {
            $Pump();
            if ($client !== true) {
               $client = @stream_socket_enable_crypto(
                  $Client,
                  true,
                  STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
               );
            }
            $Pump();
            if ($server !== true) {
               $server = @stream_socket_enable_crypto(
                  $Server,
                  true,
                  STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
               );
            }
            if ($client === false || $server === false) {
               throw new RuntimeException('1.43 TLS handshake failed.');
            }
         }

         $Connection = new Connection($Server, '127.0.0.1', 40146);
         $Connections[] = $Connection;
         $Connection->encrypted = true;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Connection->closeAfterWrite = true;

         fwrite($Client, 'request;');
         $await($Server, $Pump);
         $Connection->reading($Server);
         [$wire, $EOF] = $receive($Client, $Pump);
         // ! The records the server sent, in order: the last one before its
         //   FIN must be an alert (21) — the close_notify
         $offset = 0;
         $last = 0;
         $size = strlen($raw);
         while ($offset + 5 <= $size) {
            $last = ord($raw[$offset]);
            $offset += 5 + ((ord($raw[$offset + 3]) << 8) | ord($raw[$offset + 4]));
         }

         yield assert(
            assertion: $client === true && $server === true
               && $wire === 'answer;' && $EOF
               && $ended[1] && $offset === $size && $last === 21
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0
               && isSet(stream_get_meta_data($Server)['crypto']) === false,
            description: "over TLS the response is followed by close_notify, then the FIN, and the connection lingers (peer read: {$wire}; last record type: {$last})"
         );

         // @ The peer's late records are discarded, its EOF closes
         @fwrite($Client, 'late-request;');
         $await($Server, $Pump);
         $Connection->reading($Server);
         $lingered = $Connection->status === Connections::STATUS_ESTABLISHED;
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         $await($Server, $Pump);
         $Connection->reading($Server);

         yield assert(
            assertion: $lingered && $hits === 2
               && $Connection->status > Connections::STATUS_ESTABLISHED,
            description: "over TLS the late records are discarded and the peer EOF closes (handler runs: {$hits})"
         );

         // # TCP-75: a decoder that frames on `;`, so requests pipeline
         TCPServer::$Decoder = new class implements Decoder {
            public function decode (Server_Packages $Package, string $buffer, int $size): States
            {
               $end = strpos($buffer, ';');
               if ($end === false) {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }

               $Package->consumed = $end + 1;

               return States::Complete;
            }
         };

         // # TCP-75: a pipelined request that ends the connection lingers too
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40149);
         $Connections[] = $Connection;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Current = $Connection;
         $hits = 0;
         $closing = 2;

         fwrite($Client, 'first;second;third;');
         $Connection->reading($Server);
         [$wire, $EOF] = $receive($Client);
         $closing = 0;

         yield assert(
            assertion: $wire === 'answer;answer;' && $EOF
               && $hits === 2
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0,
            description: "a pipelined response that ends the connection lingers, and nothing behind it runs (peer read: {$wire})"
         );

         // # A handler asks to close once owed output drains, mid-pipeline:
         //   the drain completes inside the write and lingers, and nothing
         //   pipelined behind it runs (no answer could reach the peer)
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40150);
         $Connections[] = $Connection;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Current = $Connection;
         $hits = 0;
         $draining = 1;
         $Connection->pendingBuffer = 'queued-tail;';

         fwrite($Client, 'first;second;third;');
         $Connection->reading($Server);
         [$wire, $EOF] = $receive($Client);
         $draining = 0;

         yield assert(
            assertion: $wire === 'queued-tail;answer;' && $EOF
               && $hits === 1
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0,
            description: "a close that drains inside the pipeline lingers, and nothing behind it runs (handler runs: {$hits}; peer read: {$wire})"
         );

         // @ The same close asked by a request further down the pipeline
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40151);
         $Connections[] = $Connection;
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Current = $Connection;
         $hits = 0;
         $draining = 2;

         fwrite($Client, 'first;second;third;');
         $Connection->reading($Server);
         [$wire, $EOF] = $receive($Client);
         $draining = 0;

         yield assert(
            assertion: $wire === 'answer;answer;' && $EOF
               && $hits === 2
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0,
            description: "a close a pipelined request asks for lingers once it drains, and nothing behind it runs (handler runs: {$hits}; peer read: {$wire})"
         );
      }
      finally {
         if ($oldContext !== null) {
            TCPServer::$context = $oldContext;
         }
         // @ Close every connection first: it leaves no deadline timer or
         //   read watcher on the loop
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
         if ($OldHandler instanceof Closure) {
            SAPI::$Handler = $OldHandler;
         }
         if ($HadEvent && $OldEvent !== null) {
            TCPServer::$Event = $OldEvent;
         }
      }
   }
);
