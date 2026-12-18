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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * `Encoder_HTTP2::frame()`'s direct DATA fast-lane emits a buffered response
 * body directly with END_STREAM whenever it fits the connection send window,
 * the stream send window and `Decoder_HTTP2::DATA_BATCH` (1..N DATA frames
 * sized to the peer frame limit), debiting both windows by its length without
 * parking — the stream's flow-control clock (`Stream::$drained`, stamped when
 * a body parks) stays 0. One octet past either window or the batch parks the
 * body and drains it under flow control. Driven over a real connection on a
 * socket pair, each exchange records the DATA octets and frames per stream,
 * the streams ended, the type of every other frame, the RST_STREAM codes, the
 * connection window it spent and the stream's own window, clock and presence
 * afterwards (the handler keeps each `Stream`):
 *
 * - stream window 300: a 300-octet body is one frame; 301 sends 300 and
 *   parks one, which a stream WINDOW_UPDATE ends;
 * - connection window set to 200: a 200-octet body is one frame; 201 sends
 *   200 and parks one, which a connection WINDOW_UPDATE ends;
 * - peer frame size 16,384 (stream window 40,000): a 16,384-octet body is one
 *   unparked DATA frame; 16,385 is two unparked DATA frames (16,384 + 1) when
 *   windows and DATA_BATCH accommodate it;
 * - a sustained stream (as SSE marks it) is never ended by its response: one
 *   DATA frame without END_STREAM, the stream kept;
 * - a connection cap one octet short of an 8-octet body's weight resets that
 *   stream alone (HEADERS, then RST_STREAM(ENHANCE_YOUR_CALM)), sends no DATA
 *   and debits no window; at the exact cap the body is one frame.
 *
 * The batch bound (`Decoder_HTTP2::DATA_BATCH`) needs frames past the socket
 * pair's send buffer: HTTP2 spec 7.4 pins it over TCP. The worker ledger is
 * back at its base after every response, and at its value before the
 * connection once it closes. No event loop runs here: every exchange asserts
 * that its transport kept nothing back (`kept` 0).
 */
return new Test(
   description: 'HTTP/2: a body within both send windows and DATA_BATCH leaves as 1..N unparked DATA frames debiting both windows; one octet past a window parks; sustained and refused streams keep their state',
   test: new Assertions(Case: function (): Generator {
      // ! Statics this case writes — directly or through the encoder
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldCap = TCP_Server_CLI::$maxPendingBytes;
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
      /** @var array<int,null|Stream> $Streams Each stream, kept by the handler */
      $Streams = [];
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
         // ! `/<route>/<n>` answers n octets. `sustained` marks its stream
         //   sustained first; `refused` and `admitted` lower the connection
         //   cap to what the connection holds plus the body's weight, less
         //   one octet or exact — summed ledger by ledger, as `permit()`
         //   measures it. Every route keeps its stream for the case to read.
         SAPI::$Handler = static function (Request $Request, Response $Response) use (&$Connection, &$Streams): Response {
            $Decoder = $Connection?->decoded;
            $Stream = $Decoder instanceof Decoder_HTTP2 ? ($Decoder->Streams[$Request->stream] ?? null) : null;
            $Streams[$Request->stream] = $Stream;
            [$route, $size] = explode('/', substr($Request->URI, 1)) + [1 => '8'];
            $size = (int) $size;

            if ($route === 'sustained' && $Stream !== null) {
               $Stream->sustained = true;
            }
            if (($route === 'refused' || $route === 'admitted') && $Decoder instanceof Decoder_HTTP2) {
               $held = $Decoder->Buffers->retained + $Decoder->HPACKBuffers->retained;
               // ! One token per open stream: its head plus its tail
               foreach ($Decoder->Streams as $Open) {
                  $held += $Open->Buffers->retained;
               }

               TCP_Server_CLI::$maxPendingBytes = $held + Buffers::weigh($size) - ($route === 'refused' ? 1 : 0);
            }

            return $Response(body: str_repeat('s', $size));
         };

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
          * streams it ended, the type of every other frame in wire order and
          * the code of every RST_STREAM.
          *
          * @return array{data: array<int,int>, frames: array<int,int>, ended: array<int,int>, other: array<int,array<int,int>>, resets: array<int,int>}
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
            $resets = [];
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
               $payload = substr($wire, $offset + 9, $size);
               $offset += 9 + $size;

               if ($type === HTTP2::FRAME_DATA) {
                  $data[$stream] = ($data[$stream] ?? 0) + $size;
                  $frames[$stream] = ($frames[$stream] ?? 0) + 1;
                  if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                     $ended[] = $stream;
                  }
                  continue;
               }

               $other[$stream][] = $type;
               if ($type === HTTP2::FRAME_RST_STREAM && strlen($payload) === 4) {
                  $resets[$stream] = unpack('N', $payload)[1];
               }
            }

            return ['data' => $data, 'frames' => $frames, 'ended' => $ended, 'other' => $other, 'resets' => $resets];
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
          * wrote back, the octets its transport kept back unsent, and the
          * connection send window it spent.
          *
          * @return array{data: array<int,int>, frames: array<int,int>, ended: array<int,int>, other: array<int,array<int,int>>, resets: array<int,int>, kept: int, spent: null|int}
          */
         $Exchange = static function (string $frames) use ($Client, $Server, &$Connection, $Read): array {
            $Decoder = $Connection?->decoded;
            $window = $Decoder instanceof Decoder_HTTP2 ? $Decoder->window : null;
            fwrite($Client, $frames);
            $Connection?->reading($Server);
            // ! A short write parks the rest in `pendingBuffer` (no event loop
            //   runs here to flush it): 0 is this spec's precondition
            $kept = $Connection === null ? 0 : strlen($Connection->pendingBuffer) - $Connection->pendingOffset;
            // ! No decoder before the preface: nothing to spend from yet
            $Decoder = $Connection?->decoded;
            $spent = $window !== null && $Decoder instanceof Decoder_HTTP2 ? $window - $Decoder->window : null;

            return [...$Read(), 'kept' => $kept, 'spent' => $spent];
         };
         /**
          * The stream's own state after its response: its send window, whether
          * its flow-control clock started (a parked body) and whether the
          * connection still holds it.
          *
          * @return array{window: null|int, parked: bool, open: bool}
          */
         $State = static function (int $stream) use (&$Connection, &$Streams): array {
            $Stream = $Streams[$stream] ?? null;
            $Decoder = $Connection?->decoded;

            return [
               'window' => $Stream?->window,
               'parked' => ($Stream?->drained ?? 0) > 0,
               'open' => $Decoder instanceof Decoder_HTTP2 && isSet($Decoder->Streams[$stream]),
            ];
         };
         // ! The one non-DATA frame of every answered response: its HEADERS
         $headers = [HTTP2::FRAME_HEADERS];
         $none = ['data' => [], 'frames' => [], 'ended' => [], 'other' => [], 'resets' => []];

         // @ Before the connection, then its base once the preface settled
         //   and a first exchange priced the connection-lifetime HPACK table.
         //   Stream windows 300; the connection window opened by 1 MiB.
         $before = $Ledger();
         $Connection = new Connection($Server, '127.0.0.1', 40117);
         $warm = $Exchange(
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 300))
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1 << 20))
            . $Open(1, '/lane/8')
         );
         $base = $Ledger();
         $Decoder = $Connection->decoded;

         // --- Leg 1: the stream window (300)

         $exact = $Exchange($Open(3, '/lane/300'));
         $exactState = $State(3);
         $past = $Exchange($Open(5, '/lane/301'));
         $pastState = $State(5);
         $credit = $Exchange(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 5, pack('N', 1)));
         $afterStream = $Ledger();

         yield new Assertion(description: 'stream window 300: a 300-octet body is one unparked DATA frame with END_STREAM spending 300 of each window; 301 sends 300 and parks one octet until a stream WINDOW_UPDATE')
            ->expect([
               'warm' => $warm,
               'exact' => $exact,
               'exact_state' => $exactState,
               'past' => $past,
               'past_state' => $pastState,
               'credit' => $credit,
               'after' => $afterStream,
            ])
            ->to->be([
               'warm' => [
                  'data' => [1 => 8],
                  'frames' => [1 => 1],
                  'ended' => [1],
                  // ! The server's SETTINGS and its ACK of the client's, then
                  //   the response
                  'other' => [0 => [HTTP2::FRAME_SETTINGS, HTTP2::FRAME_SETTINGS], 1 => $headers],
                  'resets' => [],
                  'kept' => 0,
                  'spent' => null,
               ],
               'exact' => [...$none, 'data' => [3 => 300], 'frames' => [3 => 1], 'ended' => [3], 'other' => [3 => $headers], 'kept' => 0, 'spent' => 300],
               'exact_state' => ['window' => 0, 'parked' => false, 'open' => false],
               'past' => [...$none, 'data' => [5 => 300], 'frames' => [5 => 1], 'other' => [5 => $headers], 'kept' => 0, 'spent' => 300],
               'past_state' => ['window' => 0, 'parked' => true, 'open' => true],
               'credit' => [...$none, 'data' => [5 => 1], 'frames' => [5 => 1], 'ended' => [5], 'kept' => 0, 'spent' => 1],
               'after' => $base,
            ])
            ->assert();

         // --- Leg 2: the connection window (set to 200 octets)

         if ($Decoder instanceof Decoder_HTTP2) {
            $Decoder->window = 200;
         }
         $exact = $Exchange($Open(7, '/lane/200'));
         $exactState = $State(7);
         if ($Decoder instanceof Decoder_HTTP2) {
            $Decoder->window = 200;
         }
         $past = $Exchange($Open(9, '/lane/201'));
         $pastState = $State(9);
         $credit = $Exchange(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1)));
         $afterConnection = $Ledger();
         // ! Open the connection window again for the legs after this one
         $Exchange(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1 << 20)));

         yield new Assertion(description: 'connection window 200: a 200-octet body is one unparked DATA frame with END_STREAM spending all of it; 201 sends 200 and parks one octet until a connection WINDOW_UPDATE')
            ->expect([
               'exact' => $exact,
               'exact_state' => $exactState,
               'past' => $past,
               'past_state' => $pastState,
               'credit' => $credit,
               'after' => $afterConnection,
            ])
            ->to->be([
               'exact' => [...$none, 'data' => [7 => 200], 'frames' => [7 => 1], 'ended' => [7], 'other' => [7 => $headers], 'kept' => 0, 'spent' => 200],
               'exact_state' => ['window' => 100, 'parked' => false, 'open' => false],
               'past' => [...$none, 'data' => [9 => 200], 'frames' => [9 => 1], 'other' => [9 => $headers], 'kept' => 0, 'spent' => 200],
               'past_state' => ['window' => 100, 'parked' => true, 'open' => true],
               // ! The WINDOW_UPDATE's credit (1) arrives and is spent at once
               'credit' => [...$none, 'data' => [9 => 1], 'frames' => [9 => 1], 'ended' => [9], 'kept' => 0, 'spent' => 0],
               'after' => $base,
            ])
            ->assert();

         // --- Leg 3: the peer frame size (16,384), stream windows 40,000

         $settings = $Exchange(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 40000)));
         $exact = $Exchange($Open(11, '/lane/16384'));
         $exactState = $State(11);
         $past = $Exchange($Open(13, '/lane/16385'));
         $pastState = $State(13);
         $afterFrame = $Ledger();

         yield new Assertion(description: 'frame size 16,384: a 16,384-octet body is one unparked DATA frame with END_STREAM; 16,385 emits two unparked frames (16,384 + 1) when both windows and DATA_BATCH fit')
            ->expect([
               'settings' => $settings,
               'exact' => $exact,
               'exact_state' => $exactState,
               'past' => $past,
               'past_state' => $pastState,
               'after' => $afterFrame,
            ])
            ->to->be([
               'settings' => [...$none, 'other' => [0 => [HTTP2::FRAME_SETTINGS]], 'kept' => 0, 'spent' => 0],
               'exact' => [...$none, 'data' => [11 => 16384], 'frames' => [11 => 1], 'ended' => [11], 'other' => [11 => $headers], 'kept' => 0, 'spent' => 16384],
               'exact_state' => ['window' => 40000 - 16384, 'parked' => false, 'open' => false],
               'past' => [...$none, 'data' => [13 => 16385], 'frames' => [13 => 2], 'ended' => [13], 'other' => [13 => $headers], 'kept' => 0, 'spent' => 16385],
               'past_state' => ['window' => 40000 - 16385, 'parked' => false, 'open' => false],
               'after' => $base,
            ])
            ->assert();

         // --- Leg 4: a sustained stream, then pressure

         $sustained = $Exchange($Open(15, '/sustained/8'));
         $sustainedState = $State(15);
         $cancelled = $Exchange(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 15, pack('N', Errors::Cancel->value)));
         $afterSustained = $Ledger();

         $refused = $Exchange($Open(17, '/refused/8'));
         TCP_Server_CLI::$maxPendingBytes = $oldCap;
         $refusedState = $State(17);
         $afterRefused = $Ledger();
         $admitted = $Exchange($Open(19, '/admitted/8'));
         TCP_Server_CLI::$maxPendingBytes = $oldCap;
         $admittedState = $State(19);
         $afterAdmitted = $Ledger();

         yield new Assertion(description: 'a sustained stream gets one DATA frame without END_STREAM and stays open; a cap one octet short of the body resets only that stream with no DATA and no window spent; the exact cap sends it as one unparked frame')
            ->expect([
               'sustained' => $sustained,
               'sustained_state' => $sustainedState,
               'cancelled' => $cancelled,
               'after_sustained' => $afterSustained,
               'refused' => $refused,
               'refused_state' => $refusedState,
               'after_refused' => $afterRefused,
               'admitted' => $admitted,
               'admitted_state' => $admittedState,
               'after_admitted' => $afterAdmitted,
            ])
            ->to->be([
               'sustained' => [...$none, 'data' => [15 => 8], 'frames' => [15 => 1], 'other' => [15 => $headers], 'kept' => 0, 'spent' => 8],
               'sustained_state' => ['window' => 40000 - 8, 'parked' => true, 'open' => true],
               // ! The client's RST_STREAM closes the stream: no frame back
               'cancelled' => [...$none, 'kept' => 0, 'spent' => 0],
               'after_sustained' => $base,
               'refused' => [
                  ...$none,
                  'other' => [17 => [HTTP2::FRAME_HEADERS, HTTP2::FRAME_RST_STREAM]],
                  'resets' => [17 => Errors::EnhanceYourCalm->value],
                  'kept' => 0,
                  'spent' => 0,
               ],
               'refused_state' => ['window' => 40000, 'parked' => false, 'open' => false],
               'after_refused' => $base,
               'admitted' => [...$none, 'data' => [19 => 8], 'frames' => [19 => 1], 'ended' => [19], 'other' => [19 => $headers], 'kept' => 0, 'spent' => 8],
               'admitted_state' => ['window' => 40000 - 8, 'parked' => false, 'open' => false],
               'after_admitted' => $base,
            ])
            ->assert();

         // @ The connection closes: the ledger is back where it started
         $Connection->close();
         $Connection = null;
         $afterClose = $Ledger();

         yield new Assertion(description: 'a torn-down connection returns the ledger to its value before it opened')
            ->expect($afterClose)
            ->to->be($before)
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
         TCP_Server_CLI::$maxPendingBytes = $oldCap;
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
