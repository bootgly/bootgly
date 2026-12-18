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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * The exact bytes an HTTP/2 request head reserves while its stream is open.
 *
 * `Decoder_HTTP2::resolve()` charges every admitted head to its stream's one
 * `Buffers` token before the stream adopts it, and records that price in
 * `Stream::$head` (the token holds nothing else until a response tail is
 * parked): the decoded list priced
 * at `2 × Σ(name + value + 32)` plus `1024 + 384` per field (`price()`) — a
 * stable security budget, not an RSS estimate. A refactor of `resolve()` or
 * of the decoder must not move that number. Pinned over a real connection on
 * a socket pair, with three streams held open (no END_STREAM):
 *
 * - (A) the four pseudo-headers alone: 2 × 174 + 1024 + 4 × 384 = 2,908;
 * - (B) ten fields — a query target, a port authority, an empty value, a
 *   repeated name and a cookie: 2 × 461 + 1024 + 10 × 384 = 5,786;
 * - (C) no `:authority`, a `host`, a 1,000-byte and a 300-byte value:
 *   2 × 1,552 + 1024 + 6 × 384 = 6,432;
 * - (A') the list of (A) sent as never-indexed literals instead of the
 *   static-table indexes `HPACK::encode()` picks: the same 2,908 — the
 *   price follows the decoded list, never its wire form.
 *
 * The ledger moves by exactly those heads plus the connection's HPACK
 * reservation — 2 × 4,096 + 1024 + 128 × 384 for the advertised table and 512
 * for its `:path` memo = 58,880 — and closing the connection gives every byte
 * back.
 */
return new Test(
   description: 'HTTP/2 resolve(): a request head reserves its exact price on the stream token',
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
      // ! No SIGALRM while this case runs: a pending one waits until the end
      $oldAlarm = pcntl_alarm(0);
      // ! The retained-byte ledger is worker-wide: prove the case gives back
      //   what it takes instead of asserting an absolute
      $entered = TCP_Server_CLI::$pendingBytes;

      $Sockets = [];
      $Connection = null;
      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         // ! Plain connections: a TLS context an earlier suite left behind
         //   would make every socket pair start a handshake and close
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         TCP_Server_CLI::$Event = new ReflectionClass(Select::class)->newInstanceWithoutConstructor();
         // ! A reactor with no loop: only the timer engine its constructor
         //   composes
         new ReflectionProperty(Select::class, 'Timers')->setValue(TCP_Server_CLI::$Event, new Timers);
         HTTP_Server_CLI::$protocols = Protocols::Auto;
         HTTP_Server_CLI::$enableHTTP2 = true;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         SAPI::$Middlewares = new Middlewares;
         SAPI::$Environment = Environments::Test;
         Catcher::$Environment = null;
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
         $Connection = new Connection($Server, '127.0.0.1', 40108);

         $Head = static fn (int $stream, string $block): string
            => Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $stream, $block);
         // ! RFC 7541 §6.2.3: literal never indexed, new name — no table entry
         $Literal = static function (array $fields): string {
            $block = '';
            foreach ($fields as [$name, $value]) {
               $named = chr(strlen($name));
               $valued = chr(strlen($value));
               $block .= "\x10{$named}{$name}{$valued}{$value}";
            }

            return $block;
         };
         $Pseudo = [
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/'],
            [':authority', 'localhost'],
         ];

         // @ Settle the connection first: the ledger is read from here on
         fwrite($Client, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
         $Connection->reading($Server);
         $settled = TCP_Server_CLI::$pendingBytes;

         // @ Three shapes, each held open on its own stream, then (A) again
         //   as literals
         fwrite($Client, $Head(1, HPACK::encode($Pseudo))
            . $Head(3, HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/upload?id=42'],
               [':authority', 'example.test:8080'],
               ['content-length', '11'],
               ['content-type', 'application/json'],
               ['x-empty', ''],
               ['accept', 'a'],
               ['accept', 'b'],
               ['cookie', 'k=v'],
            ]))
            . $Head(5, HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/'],
               ['host', 'h.test'],
               ['authorization', str_repeat('a', 1_000)],
               ['user-agent', str_repeat('x', 300)],
            ]))
            . $Head(7, $Literal($Pseudo)));
         $Connection->reading($Server);
         $Decoder = $Connection->decoded;

         $heads = [];
         $HPACKReserved = -1;
         if ($Decoder instanceof Decoder_HTTP2) {
            foreach ($Decoder->Streams as $stream => $Stream) {
               $heads[$stream] = [$Stream->head, $Stream->Buffers->retained];
            }
            $HPACKReserved = $Decoder->HPACKBuffers->retained;
         }

         yield new Assertion(
            description: 'each open stream records and holds the exact price of its decoded head, whatever its wire form'
         )
            ->expect($heads, Op::Identical, [
               1 => [2_908, 2_908],
               3 => [5_786, 5_786],
               5 => [6_432, 6_432],
               7 => [2_908, 2_908],
            ])
            ->assert();

         yield new Assertion(
            description: 'the connection reserves its HPACK price: the advertised 4,096-octet table (2 × 4,096 + 1024 + 128 × 384) and its `:path` memo (512) = 58,880'
         )
            ->expect($HPACKReserved, Op::Identical, 58_880)
            ->assert();

         yield new Assertion(
            description: 'the worker ledger moved by exactly those heads plus the HPACK table reservation'
         )
            ->expect(
               TCP_Server_CLI::$pendingBytes - $settled,
               Op::Identical,
               $HPACKReserved + 2_908 + 5_786 + 6_432 + 2_908
            )
            ->assert();

         // @ Teardown gives back every reservation the streams took
         $Connection->close();
         $Connection = null;

         yield new Assertion(
            description: 'closing the connection returns every head reservation to the ledger'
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
