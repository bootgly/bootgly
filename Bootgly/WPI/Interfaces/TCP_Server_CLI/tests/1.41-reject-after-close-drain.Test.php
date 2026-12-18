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
use function count;
use function fclose;
use function feof;
use function fread;
use function get_class;
use function is_resource;
use function stream_set_blocking;
use function stream_socket_pair;
use function stream_socket_shutdown;
use function usleep;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


/**
 * TCP-70 — a rejection that completes a deferred close never lingers on the
 * closed socket.
 *
 * A `Connection: close` response whose tail is still queued (`closeAfterDrain`)
 * is followed by a request the server rejects. When the socket drained in the
 * meantime, the rejection's own write flushes the tail and the drain closes the
 * connection; the lingering close used to run next and shut the closed stream,
 * a TypeError that left the reactor and killed the worker. Since `TCP-75` the
 * drain itself lingers, so the rejection must not linger a second time.
 * Pinned on a real connection over a socket pair, with a `Select` loop
 * installed:
 *
 * - `reject()` returns without a Throwable;
 * - the connection lingers once: one deadline timer on the loop;
 * - the peer reads the queued tail, then the rejection, then EOF;
 * - the peer's EOF closes the connection and leaves no timer behind.
 */
return new Test(
   description: 'TCP_Server_CLI: a rejection that completes a deferred close never lingers on the closed socket',
   test: function () {
      $HadEvent = new ReflectionProperty(TCPServer::class, 'Event')->isInitialized();
      $OldEvent = $HadEvent ? TCPServer::$Event : null;
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('1.41 could not open a socket pair.');
      }
      [$Server, $Client] = $Pair;

      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCPServer::$context) ? TCPServer::$context : null;
      TCPServer::$context = [];

      try {
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Collection = new ReflectionClass(Connections::class)->newInstanceWithoutConstructor();
         $Selector = new Select($Collection);
         TCPServer::$Event = $Selector;
         // ! The loop's deadline timers live in the timer engine it composes
         $Store = new ReflectionProperty(Select::class, 'Timers')->getValue($Selector);
         $Timers = new ReflectionProperty(Timers::class, 'MonotonicTimers');

         // ! A close-delimited response whose tail is still queued
         $Connection = new Connection($Server, '127.0.0.1', 40141);
         $Connection->pendingBuffer = 'queued-tail;';
         $Connection->closeAfterDrain = true;

         // @ The socket has room: the rejection's write drains the tail and closes
         $error = '';
         try {
            $Connection->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
         }
         catch (Throwable $Throwable) {
            $error = get_class($Throwable) . ": {$Throwable->getMessage()}";
         }

         yield assert(
            assertion: $error === '',
            description: "reject() returns without a Throwable when its write completes a deferred close (got: {$error})"
         );
         yield assert(
            assertion: $Connection->status === Connections::STATUS_ESTABLISHED
               && $Connection->lingering > 0
               && count($Timers->getValue($Store)) === 1,
            description: 'the drained close lingers once: one deadline timer on the loop, not a second one for the rejection'
         );

         $wire = (string) fread($Client, 4096);
         yield assert(
            assertion: $wire === "queued-tail;HTTP/1.1 400 Bad Request\r\n\r\n"
               && fread($Client, 4096) === '' && feof($Client),
            description: 'the peer reads the queued tail, then the rejection, then EOF'
         );

         // @ The peer's EOF ends the lingering and its timer
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         usleep(1_000);
         $Connection->reading($Server);
         yield assert(
            assertion: $Connection->status > Connections::STATUS_ESTABLISHED
               && $Connection->lingering === 0
               && count($Timers->getValue($Store)) === 0,
            description: 'the peer EOF closes the connection and leaves no timer on the loop'
         );
      }
      finally {
         if ($oldContext !== null) {
            TCPServer::$context = $oldContext;
         }
         if (is_resource($Server)) {
            fclose($Server);
         }
         if (is_resource($Client)) {
            fclose($Client);
         }
         if ($HadEvent && $OldEvent !== null) {
            TCPServer::$Event = $OldEvent;
         }
      }
   }
);
