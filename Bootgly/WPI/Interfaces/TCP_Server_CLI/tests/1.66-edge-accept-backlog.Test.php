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
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Io\Poll\Context;


/**
 * Real `TCP_Server_CLI` + `Connections` accept backlog drain under ET `Poll`
 * and `Select` (`OL-POLL-1` Phase 2 & `TCP-93`):
 *
 * - 200 queued loopback TCP connects with no new SYN: all 200 accepted across
 *   multiple `ACCEPTS = 64` passes (`$Loop->scanning === false` on Poll);
 * - `TCP-93`: calling `connect()` on an empty listener returns immediately
 *   (< 50 ms) with timeout `0`, never blocking for `default_socket_timeout`.
 */
return new Test(
   description: 'TCP_Server_CLI: 200 queued connects accepted across ACCEPTS=64 passes, empty connect() never blocks (TCP-93)',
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
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldConnections = Connections::$Connections;
      $oldDisplay = Display::$segments;
      $oldMaxConns = TCP_Server_CLI::$maxConnections;
      $oldHeadroom = TCP_Server_CLI::$headroom;
      $oldMaxPerIp = TCP_Server_CLI::$maxConnectionsPerIP;
      $oldRecycling = TCP_Server_CLI::$recycling;
      $oldSocketTimeout = (string) ini_get('default_socket_timeout');

      $Sockets = [];
      Display::show(Display::NONE);

      try {
         Timer::del();
         ini_set('default_socket_timeout', '2');
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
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
            stream_context_create(['socket' => ['backlog' => 512]])
         );
         if ($Listener === false) {
            throw new RuntimeException("Could not bind loopback listener: {$em}");
         }
         stream_set_blocking($Listener, false);
         $Sockets[] = $Listener;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);
         $addr = (string) stream_socket_get_name($Listener, false);

         // # 1. TCP-93: empty-backlog connect() must NOT wait for default_socket_timeout (2s)
         $t0 = hrtime(true);
         $emptyAdmitted = $Collection->connect();
         $emptyMs = (hrtime(true) - $t0) / 1e6;

         yield assert(
            assertion: $emptyAdmitted === false && $emptyMs < 50.0,
            description: sprintf('TCP-93: empty-backlog connect() returns false immediately (< 50 ms) — observed %.1f ms', $emptyMs)
         );

         // # 2. 200 queued connects with no new SYN → all 200 accepted across passes
         $Loop->add($Listener, $Loop::EVENT_CONNECT, true);
         for ($i = 0; $i < 200; $i++) {
            $Client = @stream_socket_client(
               "tcp://{$addr}", $ec, $em, 2.0,
               STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
            );
            if ($Client !== false) {
               $Sockets[] = $Client;
            }
         }
         usleep(50_000);

         $Loop->repeat(0.002, static function () use ($Loop): void {
            if (count(Connections::$Connections) >= 200) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         $accepted = count(Connections::$Connections);
         $scanning = $Loop instanceof Poll ? ($Loop->edge && $Loop->scanning) : false;
         $Loop->destroy();

         yield assert(
            assertion: $accepted === 200 && $scanning === false,
            description: "All 200 queued connects accepted across ACCEPTS=64 passes with scanning=false — observed accepted={$accepted}, scanning="
               . var_export($scanning, true)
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
         ini_set('default_socket_timeout', $oldSocketTimeout);
         Connections::$Connections = $oldConnections;
         TCP_Server_CLI::$maxConnections = $oldMaxConns;
         TCP_Server_CLI::$headroom = $oldHeadroom;
         TCP_Server_CLI::$maxConnectionsPerIP = $oldMaxPerIp;
         TCP_Server_CLI::$recycling = $oldRecycling;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($hadEvent && $OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         Display::show($oldDisplay);
      }
   }
);
