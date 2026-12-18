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
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Io\Poll\Context;


/**
 * Stage 2 `ReadHangUp` regression (`OL-POLL-1` Phase 3, B-without-ReadHangUp):
 *
 * When a client sends an HTTP/1.1 request and immediately half-closes its write
 * side (`shutdown(WR)`), the data and FIN arrive together. A short plain read
 * marks `Packages::$drained = true`, so ONLY `Event::ReadHangUp` suppressing
 * Stage 2 exemption ensures the server observes EOF promptly instead of
 * leaking the socket into `CLOSE_WAIT` until idle timeout.
 *
 * Runs on both `Poll` (PHP 8.6+) and `Select` (PHP 8.5 parity):
 * - Single request + FIN: response received and server closes in < 100 ms;
 * - 50 iterations: all 50 answered, 0 active connections left, 0 `CLOSE_WAIT`
 *   in `/proc/net/tcp`, and `$Loop->scanning === false` on Poll.
 */
return new Test(
   description: 'TCP_Server_CLI: HTTP request + FIN closes in < 100 ms and leaves 0/50 CLOSE_WAIT',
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
      $oldRecycling = TCP_Server_CLI::$recycling;

      $Sockets = [];
      Display::show(Display::NONE);

      $closeWaitCount = static function (int $port): int {
         $hexPort = sprintf('%04X', $port);
         $table = @file_get_contents('/proc/net/tcp');
         if ($table === false) {
            return 0;
         }
         $count = 0;
         foreach (explode("\n", $table) as $line) {
            $cols = preg_split('/\s+/', trim($line));
            if (is_array($cols) === false || count($cols) < 4) {
               continue;
            }
            if (str_ends_with($cols[1], ":{$hexPort}") && $cols[3] === '08') {
               $count++;
            }
         }

         return $count;
      };

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;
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
            stream_context_create(['socket' => ['backlog' => 128]])
         );
         if ($Listener === false) {
            throw new RuntimeException("Could not bind loopback listener: {$em}");
         }
         stream_set_blocking($Listener, false);
         $Sockets[] = $Listener;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);
         $addr = (string) stream_socket_get_name($Listener, false);
         $port = (int) substr($addr, (int) strrpos($addr, ':') + 1);

         $handled = 0;
         SAPI::$Handler = static function () use (&$handled): string {
            $handled++;

            return "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK";
         };

         $Loop->add($Listener, $Loop::EVENT_CONNECT, true);

         // # 1. Single request + FIN in one burst → response + server close in < 100 ms
         $Client1 = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
         if ($Client1 === false) {
            throw new RuntimeException("Client connect failed: {$em}");
         }
         $Sockets[] = $Client1;
         fwrite($Client1, "GET /one HTTP/1.1\r\nHost: x\r\n\r\n");
         stream_socket_shutdown($Client1, STREAM_SHUT_WR);
         stream_set_blocking($Client1, false);

         $started = hrtime(true);
         $Loop->repeat(0.001, static function () use ($Loop, &$handled): void {
            if ($handled >= 1 && Connections::$Connections === []) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $elapsedMs = (hrtime(true) - $started) / 1e6;

         $reply1 = '';
         $rdDeadline = microtime(true) + 0.5;
         while (microtime(true) < $rdDeadline && str_contains($reply1, 'OK') === false) {
            $chunk = @fread($Client1, 4096);
            if (is_string($chunk) && $chunk !== '') {
               $reply1 .= $chunk;
            }
            else {
               usleep(1_000);
            }
         }
         fclose($Client1);

         yield assert(
            assertion: $handled === 1
               && Connections::$Connections === []
               && str_contains($reply1, '200 OK')
               && $elapsedMs < 100.0,
            description: sprintf(
               'Single HTTP request + FIN answers and closes server connection in < 100 ms — handled=%d, open=%d, elapsed=%.1f ms',
               $handled,
               count(Connections::$Connections),
               $elapsedMs
            )
         );

         // # 2. 50 iterations of request + FIN → all 50 answered & closed, 0 CLOSE_WAIT
         $handled = 0;
         $Clients50 = [];
         for ($i = 0; $i < 50; $i++) {
            $Client = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
            if ($Client !== false) {
               fwrite($Client, "GET /{$i} HTTP/1.1\r\nHost: x\r\n\r\n");
               stream_socket_shutdown($Client, STREAM_SHUT_WR);
               stream_set_blocking($Client, false);
               $Clients50[] = $Client;
               $Sockets[] = $Client;
            }
         }

         $Loop->loop = true;
         $Loop->repeat(0.002, static function () use ($Loop, &$handled): void {
            if ($handled >= 50 && Connections::$Connections === []) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 2.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         $openAfter = count(Connections::$Connections);
         $closeWaits = $closeWaitCount($port);
         $scanning = $Loop instanceof Poll ? ($Loop->edge && $Loop->scanning) : false;
         $Loop->destroy();

         $replies50 = 0;
         foreach ($Clients50 as $Client) {
            $buf = (string) @fread($Client, 4096);
            if (str_contains($buf, '200 OK')) {
               $replies50++;
            }
            @fclose($Client);
         }

         yield assert(
            assertion: $handled === 50
               && $replies50 === 50
               && $openAfter === 0
               && $closeWaits === 0
               && $scanning === false,
            description: "50 request+FIN connections close cleanly with 0 CLOSE_WAIT — handled={$handled}, replies={$replies50}, open={$openAfter}, close_wait={$closeWaits}, scanning="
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
         Connections::$Connections = $oldConnections;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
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
         if ($hadHandler && $OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         Display::show($oldDisplay);
      }
   }
);
