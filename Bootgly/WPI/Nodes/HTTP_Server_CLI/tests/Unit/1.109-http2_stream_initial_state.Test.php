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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * An HTTP/2 `Stream` starts in one exact state, and its id is written once.
 *
 * `Decoder_HTTP2::resolve()` builds one `Stream` per admitted request head and
 * every later path — flow control, body accounting, the deadline sweep, SSE,
 * teardown — reads the fields it starts with. Pinned:
 *
 * - (a) every property of a directly constructed stream: the constructor
 *   inputs where they land (`id`, `window`, `supply`, `Bodies`, `deadline`),
 *   every other one at its start value — `head` 0 — and one empty Transport
 *   `Buffers` token of the current ledger generation, its own; the deadline
 *   defaults to 0; no declared property is left uninitialized;
 * - (b) the stream `resolve()` opens for a HEADERS without END_STREAM, over a
 *   real connection on a socket pair: the peer's SETTINGS_INITIAL_WINDOW_SIZE
 *   as its send window, the decoder's own as its receive window, the
 *   decoder's `Bodies`, a deadline `maxRequestWallTime` ahead, the decoded
 *   head adopted, its admitted price in `head` and held by its one token,
 *   and every other field still at its start value;
 * - (c) `id` is readonly: neither code outside the class nor the class's own
 *   scope can write it a second time.
 */
return new Test(
   description: 'HTTP/2 Stream: exact initial state, directly and as resolve() opens it; the id is written once',
   test: new Assertions(Case: function (): Generator {
      // ! The ledger generation a fresh token must carry
      $Epoch = new ReflectionProperty(Buffers::class, 'epoch');
      $Stamp = new ReflectionProperty(Buffers::class, 'stamp');
      $Closed = new ReflectionProperty(Stream::class, 'closed');
      $Token = static fn (Buffers $Buffers): array => [
         'share' => $Buffers->Share,
         'retained' => $Buffers->retained,
         'current' => $Stamp->getValue($Buffers) === $Epoch->getValue(),
      ];
      // ! Every property a stream declares today, read as one map
      $Shape = static function (Stream $Stream, Bodies $Bodies) use ($Token, $Closed): array {
         return [
            'method' => $Stream->method,
            'target' => $Stream->target,
            'scheme' => $Stream->scheme,
            'authority' => $Stream->authority,
            'fields' => $Stream->fields,
            'body' => $Stream->body,
            'Bodies' => $Stream->Bodies === $Bodies,
            'id' => $Stream->id,
            'head' => $Stream->head,
            'deadline' => $Stream->deadline,
            'window' => $Stream->window,
            'supply' => $Stream->supply,
            'pending' => $Stream->pending,
            'backlog' => $Stream->backlog,
            'Buffers' => $Token($Stream->Buffers),
            'drained' => $Stream->drained,
            'chunks' => $Stream->chunks,
            'chunk' => $Stream->chunk,
            'length' => $Stream->length,
            'ended' => $Stream->ended,
            'responded' => $Stream->responded,
            'sustained' => $Stream->sustained,
            'closed' => $Closed->getValue($Stream),
            'Owner' => $Stream->Owner,
         ];
      };
      $Uninitialized = static function (Stream $Stream): array {
         $names = [];
         foreach (new ReflectionClass(Stream::class)->getProperties() as $Property) {
            if ($Property->isStatic() === false && $Property->isInitialized($Stream) === false) {
               $names[] = $Property->name;
            }
         }

         return $names;
      };
      $Transport = ['share' => Shares::Transport, 'retained' => 0, 'current' => true];

      // # (a) A directly constructed stream
      $Bodies = new Bodies(1024, 1024);
      $Direct = new Stream(7, 1_111, 2_222, $Bodies, 33);
      $Defaulted = new Stream(9, 1, 1, $Bodies);

      yield new Assertion(
         description: '(a) a constructed stream holds its inputs, every start value and one empty Transport token of its own'
      )
         ->expect([
            'shape' => $Shape($Direct, $Bodies),
            'uninitialized' => $Uninitialized($Direct),
            'default_deadline' => $Defaulted->deadline,
            'own_token' => $Defaulted->Buffers !== $Direct->Buffers,
         ], Op::Identical, [
            'shape' => [
               'method' => '',
               'target' => '',
               'scheme' => '',
               'authority' => '',
               'fields' => [],
               'body' => '',
               'Bodies' => true,
               'id' => 7,
               'head' => 0,
               'deadline' => 33,
               'window' => 1_111,
               'supply' => 2_222,
               'pending' => 0,
               'backlog' => '',
               'Buffers' => $Transport,
               'drained' => 0,
               'chunks' => [],
               'chunk' => 0,
               'length' => null,
               'ended' => false,
               'responded' => false,
               'sustained' => false,
               'closed' => false,
               'Owner' => null,
            ],
            'uninitialized' => [],
            'default_deadline' => 0,
            'own_token' => true,
         ])
         ->assert();

      // # (c) The id is written once
      $writes = [];
      try {
         $Direct->id = 11;
         $writes['outside'] = 'written';
      }
      catch (Error $Error) {
         $writes['outside'] = $Error::class;
      }
      try {
         Closure::bind(static function (Stream $Stream): void {
            $Stream->id = 13;
         }, null, Stream::class)($Direct);
         $writes['inside'] = 'written';
      }
      catch (Error $Error) {
         $writes['inside'] = $Error::class;
      }
      $writes['id'] = $Direct->id;

      yield new Assertion(
         description: '(c) the id is readonly: a second write fails from outside and from the class scope'
      )
         ->expect($writes, Op::Identical, [
            'outside' => Error::class,
            'inside' => Error::class,
            'id' => 7,
         ])
         ->assert();

      // # (b) The stream resolve() opens — over a real connection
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
         $Connection = new Connection($Server, '127.0.0.1', 40107);

         // @ A peer that announces its own initial window, then opens a
         //   POST whose body is still to come
         $before = (int) hrtime(true);
         fwrite($Client, HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', 0x4, 12_345))
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/state?x=1'],
               [':authority', 'localhost:8080'],
               ['content-length', '5'],
               ['accept', '*/*'],
               ['x-dup', 'a'],
               ['x-dup', 'b'],
            ])));
         $Connection->reading($Server);
         $after = (int) hrtime(true);
         $Decoder = $Connection->decoded;

         $Opened = $Decoder instanceof Decoder_HTTP2 ? ($Decoder->Streams[1] ?? null) : null;
         $resolved = null;
         if ($Decoder instanceof Decoder_HTTP2 && $Opened instanceof Stream) {
            $resolved = $Shape($Opened, $Decoder->Bodies);
            // ! The deadline is a clock reading: pin its window, not its value
            $resolved['deadline'] = $Opened->deadline >= $before + 300 * 1_000_000_000
               && $Opened->deadline <= $after + 300 * 1_000_000_000;
            // ! The head price is pinned exactly by its own spec (1.110): here
            //   it is recorded and is all the one token holds before a response
            $resolved['head'] = $Opened->head > 0;
            $resolved['Buffers']['retained'] = $Opened->Buffers->retained === $Opened->head;
            $resolved['local'] = $Opened->supply === $Decoder->Local->window;
         }

         yield new Assertion(
            description: '(b) resolve() opens a stream with the peer window, its own receive window, its Bodies, a wall-time deadline and the decoded head'
         )
            ->expect($resolved, Op::Identical, [
               'method' => 'POST',
               'target' => '/state?x=1',
               'scheme' => 'http',
               'authority' => 'localhost:8080',
               'fields' => [
                  'content-length' => '5',
                  'accept' => '*/*',
                  'x-dup' => ['a', 'b'],
                  'host' => 'localhost:8080',
               ],
               'body' => '',
               'Bodies' => true,
               'id' => 1,
               'head' => true,
               'deadline' => true,
               'window' => 12_345,
               'supply' => $Decoder instanceof Decoder_HTTP2 ? $Decoder->Local->window : -1,
               'pending' => 0,
               'backlog' => '',
               'Buffers' => ['share' => Shares::Transport, 'retained' => true, 'current' => true],
               'drained' => 0,
               'chunks' => [],
               'chunk' => 0,
               'length' => 5,
               'ended' => false,
               'responded' => false,
               'sustained' => false,
               'closed' => false,
               'Owner' => null,
               'local' => true,
            ])
            ->assert();

         // @ Teardown gives back every reservation the stream took
         $Connection->close();
         $Connection = null;

         yield new Assertion(
            description: '(b) closing the connection returns the stream reservation to the ledger'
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
