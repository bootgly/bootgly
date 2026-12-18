<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * An HTTP/2 connection keeps exactly one request-deadline timer, armed for
 * its nearest incomplete stream, and a stream that ends with its HEADERS
 * (END_STREAM, no body) never moves it.
 *
 * `Decoder_HTTP2::resolve()` arms the wall-time deadline of a stream whose
 * body is still to come (`maxRequestWallTime` ahead) and builds a bodyless
 * one with deadline 0, so it re-evaluates the timer only for the former —
 * nothing re-evaluates it after a bodyless stream, so step (f) pins that such
 * a stream arms none. The calls this skips are measured by instruction
 * counts, not here: the timer state is the one the decoder always kept.
 * Driven over a real connection on a socket pair, on a Select that holds the
 * timers, in six steps:
 *
 * - (a) stream A opens without END_STREAM: one timer, at A's deadline;
 * - (b) three bodyless streams are answered in one read: the same timer, at
 *   the same deadline, and only A left open;
 * - (c) stream B opens without END_STREAM, later than A: still A's timer;
 * - (d) A's body ends it: the timer moves to B's deadline;
 * - (e) B's body ends it: no timer is left;
 * - (f) a lone bodyless stream, with no incomplete stream open, is answered
 *   and arms no timer.
 */
return new Test(
   description: 'HTTP/2: bodyless streams never move the request-deadline timer of an incomplete stream',
   test: new Assertions(Case: function (): Generator {
      // ! Statics this case writes — directly or through the encoder
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldWallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldAllowedHosts = Request::$allowedHosts;
      // ! No SIGALRM while this case runs: a pending one waits until the end
      $oldAlarm = pcntl_alarm(0);
      // ! The retained-byte ledger is worker-wide: prove the case gives back
      //   what it takes instead of asserting an absolute
      $entered = TCP_Server_CLI::$pendingBytes;

      // ! The decoder's timer and the timers the loop holds, in its one
      //   `Timers` engine
      $Timer = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
      $TimerDeadline = new ReflectionProperty(Decoder_HTTP2::class, 'timerDeadline');
      $Store = new ReflectionProperty(Select::class, 'Timers');
      $Monotonic = new ReflectionProperty(Timers::class, 'MonotonicTimers');

      $Sockets = [];
      $Connection = null;
      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         // ! Plain connections: a TLS context an earlier suite left behind
         //   would make every socket pair start a handshake and close
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         $Select = new ReflectionClass(Select::class)->newInstanceWithoutConstructor();
         // ! A reactor with no loop: only the timer engine its constructor
         //   composes
         $Store->setValue($Select, new Timers);
         TCP_Server_CLI::$Event = $Select;
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
         // ! No host allowlist, whatever an earlier case left: every request
         //   here must reach the application
         Request::$allowedHosts = [];
         SAPI::$Handler = static fn (Request $Request, Response $Response): Response => $Response(body: 'answered');
         Decoder_HTTP2::$maxRequestWallTime = 300;

         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         $Sockets = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         $Connection = new Connection($Server, '127.0.0.1', 40116);

         /**
          * The streams the server ended with a DATA frame, in wire order.
          *
          * @return array<int,int>
          */
         $Ended = static function () use ($Client): array {
            $wire = '';
            while (($chunk = @fread($Client, 65_536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            $ended = [];
            $offset = 0;
            while (strlen($wire) - $offset >= 9) {
               $size = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
               if (strlen($wire) - $offset < 9 + $size) {
                  break;
               }
               $type = ord($wire[$offset + 3]);
               $flags = ord($wire[$offset + 4]);
               $stream = ((ord($wire[$offset + 5]) & 0x7f) << 24) | (ord($wire[$offset + 6]) << 16)
                  | (ord($wire[$offset + 7]) << 8) | ord($wire[$offset + 8]);
               $offset += 9 + $size;

               if ($type === HTTP2::FRAME_DATA && ($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                  $ended[] = $stream;
               }
            }

            return $ended;
         };
         // @ Write client frames and let the server read them
         $Send = static function (string $frames) use ($Client, $Server, &$Connection): void {
            fwrite($Client, $frames);
            $Connection?->reading($Server);
         };
         // ! A POST whose 5-octet body is still to come, and a bodyless GET
         $Post = static fn (int $stream): string => Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            $stream,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/upload'],
               [':authority', 'localhost'],
               ['content-length', '5'],
            ])
         );
         $Get = static fn (int $stream): string => Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/'],
               [':authority', 'localhost'],
            ])
         );
         $Body = static fn (int $stream): string => Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $stream, 'hello');
         // ! The decoder's timer, its deadline, the loop's monotonic timers
         //   (id => deadline) and the streams still open
         $State = static function (Decoder_HTTP2 $Decoder) use ($Timer, $TimerDeadline, $Store, $Monotonic, $Select): array {
            $armed = [];
            foreach ($Monotonic->getValue($Store->getValue($Select)) as $id => $Entry) {
               $armed[$id] = $Entry['deadline'];
            }

            return [
               'timer' => $Timer->getValue($Decoder),
               'deadline' => $TimerDeadline->getValue($Decoder),
               'armed' => $armed,
               'open' => array_keys($Decoder->Streams),
            ];
         };

         // # (a) Stream A opens without END_STREAM
         $Send(HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '') . $Post(1));
         $Decoder = $Connection->decoded;
         if ($Decoder instanceof Decoder_HTTP2 === false || ($Decoder->Streams[1] ?? null) instanceof Stream === false) {
            throw new RuntimeException('The connection did not open stream 1 over HTTP/2.');
         }
         $A = $Decoder->Streams[1];
         $armedA = $State($Decoder);
         $Ended();

         yield new Assertion(
            description: '(a) an incomplete stream arms one timer, at its own deadline'
         )
            ->expect([
               'positive' => $A->deadline > 0 && $armedA['timer'] > 0,
               'deadline' => $armedA['deadline'] === $A->deadline,
               'armed' => $armedA['armed'] === [$armedA['timer'] => $A->deadline],
               'open' => $armedA['open'],
            ], Op::Identical, [
               'positive' => true,
               'deadline' => true,
               'armed' => true,
               'open' => [1],
            ])
            ->assert();

         // # (b) Three bodyless streams, answered in one read
         $Send($Get(3) . $Get(5) . $Get(7));

         yield new Assertion(
            description: '(b) bodyless streams are answered and leave the same timer at the same deadline'
         )
            ->expect([
               'ended' => $Ended(),
               'state' => $State($Decoder),
            ], Op::Identical, [
               'ended' => [3, 5, 7],
               'state' => $armedA,
            ])
            ->assert();

         // # (c) Stream B opens without END_STREAM, after A
         $Send($Post(9));
         $B = $Decoder->Streams[9] ?? null;
         $afterB = $State($Decoder);

         yield new Assertion(
            description: '(c) a later incomplete stream leaves the timer at the nearer deadline'
         )
            ->expect([
               'later' => $B instanceof Stream && $B->deadline > $A->deadline,
               'timer' => $afterB['timer'] === $armedA['timer'],
               'deadline' => $afterB['deadline'] === $A->deadline,
               'armed' => $afterB['armed'] === $armedA['armed'],
               'open' => $afterB['open'],
            ], Op::Identical, [
               'later' => true,
               'timer' => true,
               'deadline' => true,
               'armed' => true,
               'open' => [1, 9],
            ])
            ->assert();

         // # (d) A's body ends it
         $Send($Body(1));
         $afterA = $State($Decoder);

         yield new Assertion(
            description: '(d) ending the nearest stream moves the timer to the next deadline'
         )
            ->expect([
               'ended' => $Ended(),
               'moved' => $afterA['timer'] > 0 && $afterA['timer'] !== $armedA['timer'],
               'deadline' => $B instanceof Stream && $afterA['deadline'] === $B->deadline,
               'armed' => $B instanceof Stream && $afterA['armed'] === [$afterA['timer'] => $B->deadline],
               'open' => $afterA['open'],
            ], Op::Identical, [
               'ended' => [1],
               'moved' => true,
               'deadline' => true,
               'armed' => true,
               'open' => [9],
            ])
            ->assert();

         // # (e) B's body ends it
         $Send($Body(9));

         yield new Assertion(
            description: '(e) no incomplete stream left: no timer is left'
         )
            ->expect([
               'ended' => $Ended(),
               'state' => $State($Decoder),
            ], Op::Identical, [
               'ended' => [9],
               'state' => ['timer' => 0, 'deadline' => 0, 'armed' => [], 'open' => []],
            ])
            ->assert();

         // # (f) A lone bodyless stream, no incomplete stream open
         $Send($Get(11));

         yield new Assertion(
            description: '(f) a lone bodyless stream is answered and arms no timer'
         )
            ->expect([
               'ended' => $Ended(),
               'state' => $State($Decoder),
            ], Op::Identical, [
               'ended' => [11],
               'state' => ['timer' => 0, 'deadline' => 0, 'armed' => [], 'open' => []],
            ])
            ->assert();

         // @ Teardown gives back every reservation the streams took
         $Connection->close();
         $Connection = null;

         yield new Assertion(
            description: 'closing the connection returns the stream reservations to the ledger'
         )
            ->expect(TCP_Server_CLI::$pendingBytes - $entered, Op::Identical, 0)
            ->assert();
      }
      finally {
         try {
            $Connection?->close();
         }
         catch (Throwable) {
            // Teardown only.
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
         Request::$allowedHosts = $oldAllowedHosts;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         HTTP_Server_CLI::$protocols = $OldProtocols;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         Catcher::$Environment = $OldCatcher;
         SAPI::$Environment = $OldEnvironment;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($oldAlarm > 0) {
            pcntl_alarm($oldAlarm);
         }
      }
   })
);
