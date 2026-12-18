<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;
use Io\Poll\Context;


/**
 * Edge-triggered HTTP/1.1 pipeline burst > 64 KiB + `MAX_PIPELINE` parity
 * (`OL-POLL-1` Phase 2):
 *
 * (a) 50 pipelined HTTP/1.1 requests totaling ~100 KiB (> `Packages::READ`
 *     64 KiB) sent in one burst then client silence (socket kept open, no FIN)
 *     → all 50 responses arrive intact on both `Poll` (ET Epoll) and `Select`;
 * (b) 65 pipelined bodyless requests in one read → preserves `Decoder_::MAX_PIPELINE`
 *     (64) semantics identically on both `Poll` and `Select` (429 / rejection
 *     without stranding);
 * (c) `$Loop->scanning === false` on `Poll`.
 */
return new Test(
   description: 'HTTP_Server_CLI Unit: >64 KiB HTTP/1.1 pipeline burst completes cleanly and keeps MAX_PIPELINE=64 parity on Poll and Select',
   test: new Assertions(Case: function (): Generator {
      // ? BOOTGLY_REQUIRE_IO_POLL=1 must never fall back to Select silently
      if (class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') === '1') {
         yield new Assertion(
            description: 'Io\\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it',
         )
            ->expect(false)
            ->to->be(true)
            ->assert();

         return;
      }

      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldEventProp = new ReflectionProperty(TCP_Server_CLI::class, 'Event');
      $hadEvent = $OldEventProp->isInitialized();
      $OldEvent = $hadEvent ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldApplication = TCP_Server_CLI::$Application;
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

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];

         $Server = new HTTP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Collection)
            : new Select($Collection);
         TCP_Server_CLI::$Event = $Loop;
         $WPI->Server = $Server;
         TCP_Server_CLI::$Decoder = new Decoder_;
         $Encoder = new class extends Encoders {
            public static int $count = 0;
            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               self::$count++;
               $wire = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK";
               $length = strlen($wire);

               return $wire;
            }
         };
         $Encoder::$count = 0;
         TCP_Server_CLI::$Encoder = $Encoder;

         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $ec, $em,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 64]])
         );
         if ($Listener === false) {
            throw new RuntimeException("Could not bind loopback listener: {$em}");
         }
         stream_set_blocking($Listener, false);
         $Sockets[] = $Listener;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);
         $addr = (string) stream_socket_get_name($Listener, false);
         $Loop->add($Listener, $Loop::EVENT_CONNECT, true);

         // # (a) 50 pipelined requests x ~2 KiB = ~102 KiB (> 64 KiB) in one burst then silence
         $pad = str_repeat('p', 1980);
         $oneReq = "GET /pipe HTTP/1.1\r\nHost: localhost\r\nX-Pad: {$pad}\r\n\r\n";
         $burst50 = str_repeat($oneReq, 50);

         $ClientA = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
         if ($ClientA === false) {
            throw new RuntimeException("ClientA connect failed: {$em}");
         }
         stream_set_blocking($ClientA, false);
         $Sockets[] = $ClientA;

         $DriverA = new class ($Loop, $burst50, 50) {
            private Poll|Select $Loop;
            private string $out;
            private int $sent = 0;
            public string $in = '';
            public int $replies = 0;
            private int $target;
            public function __construct (Poll|Select $Loop, string $out, int $target)
            {
               $this->Loop = $Loop;
               $this->out = $out;
               $this->target = $target;
            }
            public function writing (mixed $Socket): void
            {
               $n = @fwrite($Socket, substr($this->out, $this->sent));
               if (is_int($n) && $n > 0) {
                  $this->sent += $n;
               }
               if ($this->sent >= strlen($this->out)) {
                  // ! All > 64 KiB written — stop writing (silence, socket open, no FIN)
                  $this->Loop->del($Socket, $this->Loop::EVENT_WRITE);
               }
            }
            public function reading (mixed $Socket): void
            {
               $chunk = @fread($Socket, 65_536);
               if (is_string($chunk) && $chunk !== '') {
                  $this->in .= $chunk;
                  $this->replies = substr_count($this->in, "HTTP/1.1 200 OK\r\n");
                  if ($this->replies >= $this->target) {
                     $this->Loop->loop = false;
                  }
               }
            }
         };
         $Loop->add($ClientA, $Loop::EVENT_WRITE, $DriverA);
         $Loop->add($ClientA, $Loop::EVENT_READ, $DriverA);
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         $Loop->del($ClientA, $Loop::EVENT_READ);
         $Loop->del($ClientA, $Loop::EVENT_WRITE);
         fclose($ClientA);

         yield new Assertion(
            description: '(a) 50 pipelined HTTP/1.1 requests (~102 KiB > 64 KiB) in one burst all receive 200 OK',
         )
            ->expect([strlen($burst50) > 65_536, $DriverA->replies, $Encoder::$count])
            ->to->be([true, 50, 50])
            ->assert();

         // # (b) >64 pipelined requests in one read keeps MAX_PIPELINE=64 rejection semantics
         $Encoder::$count = 0;
         $burst65 = str_repeat("GET /cap HTTP/1.1\r\nHost: localhost\r\n\r\n", 65);
         $ClientB = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
         if ($ClientB === false) {
            throw new RuntimeException("ClientB connect failed: {$em}");
         }
         stream_set_blocking($ClientB, false);
         $Sockets[] = $ClientB;

         $DriverB = new class ($Loop, $burst65) {
            private Poll|Select $Loop;
            private string $out;
            private int $sent = 0;
            public string $in = '';
            public bool $eof = false;
            public function __construct (Poll|Select $Loop, string $out)
            {
               $this->Loop = $Loop;
               $this->out = $out;
            }
            public function writing (mixed $Socket): void
            {
               $n = @fwrite($Socket, substr($this->out, $this->sent));
               if (is_int($n) && $n > 0) {
                  $this->sent += $n;
               }
               if ($this->sent >= strlen($this->out)) {
                  $this->Loop->del($Socket, $this->Loop::EVENT_WRITE);
               }
            }
            public function reading (mixed $Socket): void
            {
               $chunk = @fread($Socket, 65_536);
               if (is_string($chunk) && $chunk !== '') {
                  $this->in .= $chunk;
               }
               if ($chunk === '' && feof($Socket)) {
                  $this->eof = true;
                  $this->Loop->loop = false;
               }
            }
         };
         $Loop->loop = true;
         $Loop->add($ClientB, $Loop::EVENT_WRITE, $DriverB);
         $Loop->add($ClientB, $Loop::EVENT_READ, $DriverB);
         $Loop->defer(microtime(true) + 2.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         $scanning = $Loop instanceof Poll ? ($Loop->edge && $Loop->scanning) : false;
         $Loop->destroy();

         yield new Assertion(
            description: '(b) 65 pipelined bodyless requests in one read still enforces MAX_PIPELINE=64 pre-flight (1 executed, closed cleanly, scanning=false)',
         )
            ->expect([$Encoder::$count, substr_count($DriverB->in, "HTTP/1.1 200 OK\r\n"), $DriverB->eof, $scanning])
            ->to->be([1, 1, true, false])
            ->assert();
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
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Application = $OldApplication;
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
   })
);
