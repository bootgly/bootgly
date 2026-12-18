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
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * An HTTP/2 stream holds what it retains on one ledger token: its decoded
 * request head, at the price `resolve()` admitted, plus its in-memory
 * outbound tail. Driven over a real connection on a socket pair (stream
 * windows 40,000 octets, the connection window wide open), every leg reads
 * the sum of ALL the `Buffers` tokens the stream holds — however many it
 * declares — against the head price computed here from the decoded list
 * (`2 × Σ(name + value + 32) + 1024 + 384` per field, `Decoder_HTTP2::price()`):
 *
 * - (a) an open stream (HEADERS, no END_STREAM): its tokens sum to the head
 *   price;
 * - (b) a 50,000-octet response sends 40,000 and parks 10,000: head +
 *   `weigh(10000)`;
 * - (c) a WINDOW_UPDATE of 4,000 drains part of it (the drain reconciles the
 *   token from `measure()`): head + `weigh(6000)`;
 * - (d) the last 6,000 octets end the stream: its tokens hold 0; a parked
 *   stream the peer resets: 0; the connection closed: the worker ledger back
 *   at its value before the connection opened;
 * - (e) the per-connection cap judges a response by its tail's growth on an
 *   admitted stream: a cap one octet short of what the connection holds plus
 *   a 1,000-octet body's weight resets that stream (RST_STREAM
 *   ENHANCE_YOUR_CALM, no DATA) and returns its head; at the exact cap the
 *   body is one DATA frame.
 *
 * Structural (one token, by construction): the stream declares exactly one
 * `Buffers` token; `head` records the admitted price (0 once closed);
 * `measure()` is head + tail; and a teardown callback that resizes the token
 * from `measure()` while `close()` notifies the stream's owner leaves it at
 * 0 — `close()` zeroes `head` before that callback can run.
 *
 * Mutants that turn this red: `Encoder_HTTP2::frame()` reserving the tail
 * without the head (e); `measure()` without the head (c, structural) — `drain()`'s reconcile re-adds
 * a head `frame()` dropped, so only the cap decision (e) shows that one;
 * `admit()` not recording the head (b, structural); `close()` skipping the
 * release (d); `close()` zeroing the head only after notifying the owner, or
 * never (the teardown leg).
 */
return new Test(
   description: 'HTTP/2: a stream holds its head price plus its outbound tail on one ledger token, from resolve to close',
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
      $oldCap = TCP_Server_CLI::$maxPendingBytes;
      // ! No SIGALRM while this case runs: a pending one waits until the end
      $oldAlarm = pcntl_alarm(0);
      // ! The retained-byte ledger is worker-wide: prove the case gives back
      //   what it takes instead of asserting an absolute
      $entered = TCP_Server_CLI::$pendingBytes;

      // ! Every `Buffers` token a stream holds, whatever it declares: their
      //   count and the bytes they retain
      $Tokens = static function (Stream $Stream): array {
         $count = 0;
         $bytes = 0;
         foreach (new ReflectionObject($Stream)->getProperties() as $Property) {
            if ($Property->isStatic() || $Property->isInitialized($Stream) === false) {
               continue;
            }
            $Value = $Property->getValue($Stream);
            if ($Value instanceof Buffers) {
               $count++;
               $bytes += $Value->retained;
            }
         }

         return ['count' => $count, 'bytes' => $bytes];
      };
      // ! The decoded head's price (`Decoder_HTTP2::price()`), computed here
      $Price = static function (array $fields): int {
         $list = 0;
         foreach ($fields as [$name, $value]) {
            $list += strlen($name) + strlen($value) + 32;
         }

         return 2 * $list + 1024 + count($fields) * 384;
      };
      // ! The recorded head price — structural: read only where it exists,
      //   so the behavioural legs also run on a tree without it
      $Recorded = static fn (null|Stream $Stream): null|int => $Stream !== null && property_exists($Stream, 'head')
         ? $Stream->head
         : null;
      $Head = static fn (string $path): array => [
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', $path],
         [':authority', 'localhost'],
         ['x-ledger', str_repeat('h', 500)],
      ];

      $Sockets = [];
      $Connection = null;
      /** @var array<int,null|Stream> $Streams */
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
         // ! No host allowlist, whatever an earlier case left
         Request::$allowedHosts = [];
         // ! `/parked` answers 50,000 octets; `/refused` and `/admitted`
         //   1,000 under a connection cap of what the connection holds —
         //   every token of every open stream, summed — plus the body's
         //   weight, less one octet or exact. Every route keeps its stream.
         SAPI::$Handler = static function (Request $Request, Response $Response) use (&$Connection, &$Streams, $Tokens): Response {
            $Decoder = $Connection?->decoded;
            $Streams[$Request->stream] = $Decoder instanceof Decoder_HTTP2
               ? ($Decoder->Streams[$Request->stream] ?? null)
               : null;

            if (($Request->URI === '/refused' || $Request->URI === '/admitted') && $Decoder instanceof Decoder_HTTP2) {
               $held = $Decoder->Buffers->retained + $Decoder->HPACKBuffers->retained;
               foreach ($Decoder->Streams as $Open) {
                  $held += $Tokens($Open)['bytes'];
               }

               TCP_Server_CLI::$maxPendingBytes = $held + Buffers::weigh(1000) - ($Request->URI === '/refused' ? 1 : 0);
            }

            return $Response(body: match ($Request->URI) {
               '/parked' => str_repeat('p', 50000),
               '/refused', '/admitted' => str_repeat('c', 1000),
               default => 'answered',
            });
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
          * Write client frames, let the server read them and collect the
          * frame types it wrote back, by stream, in wire order.
          *
          * @return array<int,array<int,int>>
          */
         $Exchange = static function (string $frames) use ($Client, $Server, &$Connection): array {
            fwrite($Client, $frames);
            $Connection?->reading($Server);
            $wire = '';
            while (($chunk = @fread($Client, 65_536)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            $types = [];
            $offset = 0;
            while (strlen($wire) - $offset >= 9) {
               $size = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
               $stream = ((ord($wire[$offset + 5]) & 0x7f) << 24) | (ord($wire[$offset + 6]) << 16)
                  | (ord($wire[$offset + 7]) << 8) | ord($wire[$offset + 8]);
               $types[$stream][] = ord($wire[$offset + 3]);
               $offset += 9 + $size;
            }

            return $types;
         };
         $Open = static fn (int $stream, string $path, int $flags): string => Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | $flags,
            $stream,
            HPACK::encode($Head($path))
         );
         $price = $Price($Head('/parked'));

         $Connection = new Connection($Server, '127.0.0.1', 40119);
         $Exchange(
            HTTP2::PREFACE
            . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 40000))
            . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1 << 20))
         );

         // # (a) An open stream: HEADERS without END_STREAM
         $Exchange($Open(1, '/parked', 0));
         $Decoder = $Connection->decoded;
         $Opened = $Decoder instanceof Decoder_HTTP2 ? ($Decoder->Streams[1] ?? null) : null;
         $open = $Opened === null ? null : $Tokens($Opened)['bytes'];

         // # (b) A parked tail: 40,000 sent, 10,000 parked
         $Exchange($Open(3, '/parked', HTTP2::FLAG_END_STREAM));
         $Parked = $Streams[3] ?? null;
         $parked = $Parked === null ? null : $Tokens($Parked)['bytes'];
         $parkedMeasure = $Parked?->measure();
         $parkedHead = $Recorded($Parked);

         // # (c) A partial drain: 4,000 more sent, 6,000 parked
         $Exchange(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 4000)));
         $partial = $Parked === null ? null : $Tokens($Parked)['bytes'];
         $partialMeasure = $Parked?->measure();

         // # (d) The rest drained: the stream ends and closes
         $Exchange(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 6000)));
         $ended = [
            'open' => $Decoder instanceof Decoder_HTTP2 && isSet($Decoder->Streams[3]),
            'bytes' => $Parked === null ? null : $Tokens($Parked)['bytes'],
         ];

         // @ A parked stream the peer resets
         $Exchange($Open(5, '/parked', HTTP2::FLAG_END_STREAM));
         $Reset = $Streams[5] ?? null;
         $beforeReset = $Reset === null ? null : $Tokens($Reset)['bytes'];
         $Exchange(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', Errors::Cancel->value)));
         $reset = [
            'open' => $Decoder instanceof Decoder_HTTP2 && isSet($Decoder->Streams[5]),
            'parked' => $beforeReset === $price + Buffers::weigh(10000),
            'bytes' => $Reset === null ? null : $Tokens($Reset)['bytes'],
         ];

         yield new Assertion(
            description: '(a-d) the stream tokens hold the head price, plus the parked tail, plus what a partial drain left — then 0'
         )
            ->expect([
               'open' => $open,
               'parked' => $parked,
               'partial' => $partial,
               'ended' => $ended,
               'reset' => $reset,
            ])
            ->to->be([
               'open' => $price,
               'parked' => $price + Buffers::weigh(10000),
               'partial' => $price + Buffers::weigh(6000),
               'ended' => ['open' => false, 'bytes' => 0],
               'reset' => ['open' => false, 'parked' => true, 'bytes' => 0],
            ])
            ->assert();

         // # (e) The per-connection cap judges the tail's growth beside the head
         $before = TCP_Server_CLI::$pendingBytes;
         $refused = $Exchange($Open(9, '/refused', HTTP2::FLAG_END_STREAM));
         $Refused = $Streams[9] ?? null;
         $afterRefused = TCP_Server_CLI::$pendingBytes - $before;
         TCP_Server_CLI::$maxPendingBytes = $oldCap;
         $before = TCP_Server_CLI::$pendingBytes;
         $admitted = $Exchange($Open(11, '/admitted', HTTP2::FLAG_END_STREAM));
         $Admitted = $Streams[11] ?? null;
         $afterAdmitted = TCP_Server_CLI::$pendingBytes - $before;
         TCP_Server_CLI::$maxPendingBytes = $oldCap;

         yield new Assertion(
            description: '(e) one octet short of the cap resets the admitted stream and returns its head; the exact cap sends the body'
         )
            ->expect([
               'refused' => $refused,
               'refused_open' => $Decoder instanceof Decoder_HTTP2 && isSet($Decoder->Streams[9]),
               'refused_tokens' => $Refused === null ? null : $Tokens($Refused)['bytes'],
               'refused_ledger' => $afterRefused,
               'admitted' => $admitted,
               'admitted_open' => $Decoder instanceof Decoder_HTTP2 && isSet($Decoder->Streams[11]),
               'admitted_tokens' => $Admitted === null ? null : $Tokens($Admitted)['bytes'],
               'admitted_ledger' => $afterAdmitted,
            ])
            ->to->be([
               'refused' => [9 => [HTTP2::FRAME_HEADERS, HTTP2::FRAME_RST_STREAM]],
               'refused_open' => false,
               'refused_tokens' => 0,
               'refused_ledger' => 0,
               'admitted' => [11 => [HTTP2::FRAME_HEADERS, HTTP2::FRAME_DATA]],
               'admitted_open' => false,
               'admitted_tokens' => 0,
               'admitted_ledger' => 0,
            ])
            ->assert();

         // @ Teardown: the open stream 1 and the connection give back the rest
         $openHead = $Recorded($Opened);
         $openMeasure = $Opened?->measure();
         $Connection->close();
         $Connection = null;

         yield new Assertion(
            description: '(d) closing the connection returns the ledger to its value before the connection'
         )
            ->expect([
               'stream' => $Opened === null ? null : $Tokens($Opened)['bytes'],
               'ledger' => TCP_Server_CLI::$pendingBytes - $entered,
            ])
            ->to->be(['stream' => 0, 'ledger' => 0])
            ->assert();

         // # Structural: one token, `head` recorded, `measure()` head-inclusive
         yield new Assertion(
            description: 'one token per stream; head records the admitted price (0 once closed); measure() is head + tail'
         )
            ->expect([
               'tokens' => $Opened === null ? null : $Tokens($Opened)['count'],
               'open_head' => $openHead,
               'open_measure' => $openMeasure,
               'parked_head' => $parkedHead,
               'parked_measure' => $parkedMeasure,
               'partial_measure' => $partialMeasure,
               'closed_head' => [$Recorded($Opened), $Recorded($Parked), $Recorded($Reset)],
            ])
            ->to->be([
               'tokens' => 1,
               'open_head' => $price,
               'open_measure' => $price,
               'parked_head' => $price,
               'parked_measure' => $price + Buffers::weigh(10000),
               'partial_measure' => $price + Buffers::weigh(6000),
               'closed_head' => [0, 0, 0],
            ])
            ->assert();

         // # Structural: a teardown callback that resizes the token from
         //   `measure()` while close() notifies the owner leaves it at 0
         $before = TCP_Server_CLI::$pendingBytes;
         $Torn = new Stream(7, 65_535, 65_535, new Bodies(1024, 1024));
         $Torn->head = 512;
         $Torn->backlog = str_repeat('t', 100);
         $Torn->Buffers->reserve($Torn->head + Buffers::weigh(100));
         $charged = TCP_Server_CLI::$pendingBytes - $before;
         $Torn->Owner = new class ($Torn) implements Disconnecting {
            // * Data
            public Stream $Stream;
            // * Metadata
            public null|int $measured = null;

            public function __construct (Stream $Stream)
            {
               $this->Stream = $Stream;
            }

            public function disconnect (): void
            {
               // @ What a drain reconcile run from a teardown callback does
               $this->measured = $this->Stream->measure();
               $this->Stream->Buffers->reserve($this->measured);
            }
         };
         $Owner = $Torn->Owner;
         $Torn->close();

         yield new Assertion(
            description: 'a teardown callback resizing the token from measure() during close() leaves head and token at 0'
         )
            ->expect([
               'charged' => $charged,
               'measured' => $Owner->measured ?? -1,
               'head' => $Torn->head,
               'token' => $Torn->Buffers->retained,
               'ledger' => TCP_Server_CLI::$pendingBytes - $before,
            ])
            ->to->be([
               'charged' => 512 + Buffers::weigh(100),
               'measured' => 0,
               'head' => 0,
               'token' => 0,
               'ledger' => 0,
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
         TCP_Server_CLI::$maxPendingBytes = $oldCap;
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
