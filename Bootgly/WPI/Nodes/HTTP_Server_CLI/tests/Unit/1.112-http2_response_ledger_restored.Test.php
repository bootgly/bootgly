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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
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
 * The worker's retained-byte ledger (`Buffers`, mirrored by
 * `TCP_Server_CLI::$pendingBytes`) returns to its value before an HTTP/2
 * response once the response is over — whichever way it ends — driven over a
 * real connection on a socket pair. Stream windows are 40,000 octets, the
 * connection window wide open, the peer's frame size the default 16,384
 * octets, and no host allowlist (`Request::$allowedHosts`, cleared by the
 * case); the base is taken after a first exchange, which prices the
 * connection-lifetime HPACK table. Each exchange records, per stream, the
 * DATA octets and frames and the type of every other frame, so a row's shape
 * is asserted, not assumed:
 *
 * - an 8-octet response (one DATA frame) and a 20,000-octet one (two DATA
 *   frames), each sent whole: the ledger is back at its base;
 * - a 50,000-octet response sends 40,000 (three frames) and parks 10,000:
 *   the stream's one token holds exactly its head (`Stream::$head`) plus
 *   `Buffers::weigh(10000)`, the ledger exactly that above its base, then is
 *   back at the base once a WINDOW_UPDATE drains the tail (one frame);
 * - a parked response the client resets (RST_STREAM, which draws no frame
 *   back): back at its base;
 * - a parked response when the connection closes: back at its value before
 *   the connection opened.
 *
 * No event loop runs here, so every response must reach the socket pair in
 * the write that produced it: a short write parks the rest in the transport
 * (`pendingBuffer`), on the same ledger. The Linux AF_UNIX default send
 * buffer (`net.core.wmem_default`, 212,992 octets) takes each 40,000-octet
 * burst whole, and every exchange asserts that its transport kept nothing
 * back (`kept` 0): on a host with a smaller buffer the short write shows
 * there, next to the ledger it skews.
 */
return new Test(
   description: 'HTTP/2: the worker byte ledger returns to its base after one-frame, multi-frame, parked, reset and torn-down responses',
   test: new Assertions(Case: function (): Generator {
      // ! Statics this case writes — directly or through the encoder
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isSet(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $OldCatcher = Catcher::$Environment;
      $OldProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;
      $oldAllowedHosts = Request::$allowedHosts;
      // ! No SIGALRM while this case runs: a pending one waits until the end
      $oldAlarm = pcntl_alarm(0);

      // ! Both views of the ledger: the authoritative total and its mirror
      $Total = new ReflectionProperty(Buffers::class, 'total');
      $Ledger = static fn (): array => [$Total->getValue(), TCP_Server_CLI::$pendingBytes];

      $Sockets = [];
      $Connection = null;
      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         // ! Plain connections: a TLS context an earlier suite left behind
         //   would make every socket pair start a handshake and close
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = new Encoder_Testing;
         TCP_Server_CLI::$Event = (new ReflectionClass(Select::class))->newInstanceWithoutConstructor();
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
         // ! No host allowlist, whatever an earlier case left: every request
         //   here must reach the application
         Request::$allowedHosts = [];
         SAPI::$Handler = static fn (Request $Request, Response $Response): Response => $Response(body: match ($Request->URI) {
            '/multi' => str_repeat('m', 20000),
            '/parked' => str_repeat('p', 50000),
            default => 'answered'
         });

         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         $Sockets = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);

         /**
          * What the server wrote, by stream: the DATA octets and frames, the
          * streams it ended, and the type of every other frame, in wire order.
          *
          * @return array{data: array<int,int>, frames: array<int,int>, ended: array<int,int>, other: array<int,array<int,int>>}
          */
         $Read = static function () use ($Client): array {
            $wire = '';
            while (($chunk = @fread($Client, 65_536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            $data = [];
            $frames = [];
            $ended = [];
            $other = [];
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

               if ($type === HTTP2::FRAME_DATA) {
                  $data[$stream] = ($data[$stream] ?? 0) + $size;
                  $frames[$stream] = ($frames[$stream] ?? 0) + 1;
                  if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                     $ended[] = $stream;
                  }
               }
               else {
                  $other[$stream][] = $type;
               }
            }

            return ['data' => $data, 'frames' => $frames, 'ended' => $ended, 'other' => $other];
         };
         $Open = static fn (int $stream, string $path): string => Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', $path],
               [':authority', 'localhost'],
            ])
         );
         /**
          * Write client frames, let the server read them, and collect what it
          * wrote back — plus the octets its transport kept back unsent.
          *
          * @return array{data: array<int,int>, frames: array<int,int>, ended: array<int,int>, other: array<int,array<int,int>>, kept: int}
          */
         $Exchange = static function (string $frames) use ($Client, $Server, &$Connection, $Read): array {
            fwrite($Client, $frames);
            $Connection?->reading($Server);
            // ! A short write parks the rest in `pendingBuffer` (no event loop
            //   runs here to flush it): 0 is this spec's precondition
            $kept = $Connection === null ? 0 : strlen($Connection->pendingBuffer) - $Connection->pendingOffset;

            return [...$Read(), 'kept' => $kept];
         };
         // ! The one non-DATA frame of every response: its HEADERS
         $headers = [HTTP2::FRAME_HEADERS];

         // @ Before the connection, then its base once the preface settled
         //   and a first exchange priced the connection-lifetime HPACK table
         $before = $Ledger();
         $Connection = new Connection($Server, '127.0.0.1', 40107);
         $warm = $Exchange(
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 40000))
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1 << 20))
            . $Open(1, '/warm')
         );
         $base = $Ledger();

         // @ One frame, then two frames — each sent whole
         $one = $Exchange($Open(3, '/one'));
         $afterOne = $Ledger();
         $multi = $Exchange($Open(5, '/multi'));
         $afterMulti = $Ledger();

         yield new Assertion(description: 'one-frame and multi-frame responses sent whole leave the ledger at its base')
            ->expect([
               'warm' => $warm,
               'one' => $one,
               'after_one' => $afterOne,
               'multi' => $multi,
               'after_multi' => $afterMulti,
            ])
            ->to->be([
               'warm' => [
                  'data' => [1 => 8],
                  'frames' => [1 => 1],
                  'ended' => [1],
                  // ! The server's SETTINGS and its ACK of the client's, then
                  //   the response
                  'other' => [0 => [HTTP2::FRAME_SETTINGS, HTTP2::FRAME_SETTINGS], 1 => $headers],
                  'kept' => 0,
               ],
               'one' => ['data' => [3 => 8], 'frames' => [3 => 1], 'ended' => [3], 'other' => [3 => $headers], 'kept' => 0],
               'after_one' => $base,
               'multi' => ['data' => [5 => 20000], 'frames' => [5 => 2], 'ended' => [5], 'other' => [5 => $headers], 'kept' => 0],
               'after_multi' => $base,
            ])
            ->assert();

         // @ Parked tail, then drained by a WINDOW_UPDATE
         $sent = $Exchange($Open(7, '/parked'));
         $parked = $Ledger();
         // ! The parked stream's one token: its head plus its outbound tail
         $Decoder = $Connection->decoded;
         $Stream = $Decoder instanceof Decoder_HTTP2 ? ($Decoder->Streams[7] ?? null) : null;
         $head = $Stream?->head ?? 0;
         $token = $Stream?->Buffers->retained;
         $Stream = null;
         $drained = $Exchange(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 7, pack('N', 10000)));
         $afterDrain = $Ledger();

         yield new Assertion(description: 'a parked stream holds on its one token exactly its head plus its tail weight above the base, released once drained')
            ->expect([
               'sent' => $sent,
               'head' => $head > 0,
               'token' => $token,
               'parked' => [$parked[0] - $base[0], $parked[1] - $base[1]],
               'drained' => $drained,
               'after_drain' => $afterDrain,
            ])
            ->to->be([
               'sent' => ['data' => [7 => 40000], 'frames' => [7 => 3], 'ended' => [], 'other' => [7 => $headers], 'kept' => 0],
               'head' => true,
               'token' => Buffers::weigh(10000) + $head,
               'parked' => [Buffers::weigh(10000) + $head, Buffers::weigh(10000) + $head],
               'drained' => ['data' => [7 => 10000], 'frames' => [7 => 1], 'ended' => [7], 'other' => [], 'kept' => 0],
               'after_drain' => $base,
            ])
            ->assert();

         // @ Parked tail the client resets
         $parkedReset = $Exchange($Open(9, '/parked'));
         $cancelled = $Exchange(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 9, pack('N', Errors::Cancel->value)));
         $afterReset = $Ledger();

         // @ Parked tail when the connection closes
         $parkedClose = $Exchange($Open(11, '/parked'));
         $Connection->close();
         $Connection = null;
         $afterClose = $Ledger();

         yield new Assertion(description: 'a reset parked tail draws no frame back and returns the ledger to its base; a torn-down connection to its value before it opened')
            ->expect([
               'parked_reset' => $parkedReset,
               'cancelled' => $cancelled,
               'after_reset' => $afterReset,
               'parked_close' => $parkedClose,
               'after_close' => $afterClose,
            ])
            ->to->be([
               'parked_reset' => ['data' => [9 => 40000], 'frames' => [9 => 3], 'ended' => [], 'other' => [9 => $headers], 'kept' => 0],
               // ! The client's RST_STREAM closes the stream: no frame back,
               //   on that stream or any other
               'cancelled' => ['data' => [], 'frames' => [], 'ended' => [], 'other' => [], 'kept' => 0],
               'after_reset' => $base,
               'parked_close' => ['data' => [11 => 40000], 'frames' => [11 => 3], 'ended' => [], 'other' => [11 => $headers], 'kept' => 0],
               'after_close' => $before,
            ])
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
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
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
