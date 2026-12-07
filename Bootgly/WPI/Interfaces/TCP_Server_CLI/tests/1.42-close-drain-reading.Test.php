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


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SHUT_WR;
use const STREAM_SOCK_STREAM;
use function assert;
use function fclose;
use function fread;
use function fwrite;
use function is_resource;
use function stream_set_blocking;
use function stream_socket_pair;
use function stream_socket_shutdown;
use function usleep;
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
 * TCP-72 / TCP-73 — a connection whose close waits for owed output reads no
 * further request, and a peer's half-close never cuts that output short.
 *
 * Pinned on real connections over socket pairs, raw TCP (no decoder: every
 * read reaches the handler), with a `Select` loop installed:
 *
 * - while `closeAfterDrain` holds, a request the peer sends is dropped: the
 *   handler never runs and nothing is appended behind the queued tail;
 * - the peer's EOF during that drain stops the reading only — the connection
 *   stays open, and the drain then delivers the tail and closes;
 * - a peer that half-closes while a response is still queued (no close
 *   pending yet) is not cut off: the reading stops, the tail drains, and the
 *   connection closes after it — the read watcher is gone from the loop after
 *   every EOF (a readable EOF left watched would spin the worker).
 *
 * Like `1.41`, it leaves `TCP_Server_CLI::$Event` and `Server::$Handler` set
 * when they were uninitialized before it ran: a later case must not rely on
 * them being unset.
 */
return new Test(
   description: 'TCP_Server_CLI: a draining close reads no further request and survives the peer half-close',
   test: function () {
      $HadEvent = new ReflectionProperty(TCPServer::class, 'Event')->isInitialized();
      $OldEvent = $HadEvent ? TCPServer::$Event : null;
      $OldDecoder = TCPServer::$Decoder;
      $OldEncoder = TCPServer::$Encoder;
      $HadHandler = new ReflectionProperty(SAPI::class, 'Handler')->isInitialized();
      $OldHandler = $HadHandler ? SAPI::$Handler : null;
      $Sockets = [];

      $pair = static function () use (&$Sockets): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('1.42 could not open a socket pair.');
         }
         foreach ($Pair as $Socket) {
            stream_set_blocking($Socket, false);
            $Sockets[] = $Socket;
         }

         return $Pair;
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
         SAPI::$Handler = static function () use (&$hits): string {
            $hits++;
            return 'answer;';
         };

         // # TCP-72: a close pending behind owed output
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40142);
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Connection->pendingBuffer = 'queued-tail;';
         $Connection->closeAfterDrain = true;

         // @ The peer pipelines another request meanwhile
         fwrite($Client, "next-request\r\n");
         $Connection->reading($Server);

         yield assert(
            assertion: $hits === 0
               && $Connection->pendingBuffer === 'queued-tail;'
               && $Connection->status === Connections::STATUS_ESTABLISHED
               && $watched($Server),
            description: "a request read while the close drains is dropped, not handled, and the reading goes on (handler runs: {$hits})"
         );

         // @ The peer half-closes: its EOF only stops the reading
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         usleep(1_000);
         $Connection->reading($Server);

         yield assert(
            assertion: $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->closeAfterDrain
               && $watched($Server) === false,
            description: 'the peer EOF during the drain stops the reading and leaves the connection draining, not closed'
         );

         // @ The drain completes: the tail reaches the peer, then the close
         $Connection->writing($Server);
         $wire = (string) fread($Client, 4096);

         yield assert(
            assertion: $wire === 'queued-tail;'
               && $Connection->status > Connections::STATUS_ESTABLISHED
               && $hits === 0,
            description: "the drain delivers only the queued tail, then closes (peer read: {$wire})"
         );

         // # TCP-73: a half-close while a response is queued, no close pending
         [$Server, $Client] = $pair();
         $Connection = new Connection($Server, '127.0.0.1', 40143);
         $Selector->add($Server, Select::EVENT_READ, $Connection);
         $Connection->pendingBuffer = 'owed-response;';

         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         usleep(1_000);
         $Connection->reading($Server);

         yield assert(
            assertion: $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->closeAfterDrain
               && $watched($Server) === false,
            description: 'a peer half-close with output owed stops the reading and defers the close to the drain'
         );

         $Connection->writing($Server);
         $wire = (string) fread($Client, 4096);

         yield assert(
            assertion: $wire === 'owed-response;'
               && $Connection->status > Connections::STATUS_ESTABLISHED,
            description: "the owed response drains whole before the close (peer read: {$wire})"
         );
      }
      finally {
         if ($oldContext !== null) {
            TCPServer::$context = $oldContext;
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
