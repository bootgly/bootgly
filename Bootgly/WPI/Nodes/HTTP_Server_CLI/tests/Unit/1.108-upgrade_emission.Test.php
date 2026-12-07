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
use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handler;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Catcher;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Protocol;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\AccessLog;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;


/**
 * A route's protocol switch is emitted by both encoders (`Encoder_` and its
 * Test-environment mirror `Encoder_Testing`) and by the deferred job loop,
 * over real connections on socket pairs, the requests decoded by `Decoder_`.
 *
 * The protocol stand-in writes its own `101` head with the extra lines it is
 * handed and takes the connection: a framer that records what reaches it and
 * an encoder that echoes it. Pinned, for both encoders:
 *
 * - accepted: the client reads the protocol's head alone — the route's
 *   `Set-Cookie` lines carried, no field a global middleware added, no HTTP
 *   response — after the `Handled` event saw `101`; bytes pipelined behind
 *   the request in the same write reach the protocol, not HTTP;
 * - the worker's Response answers the next request `200` on a fresh
 *   connection;
 * - no `101` without the switch: a status set in place after `upgrade()`
 *   (`$Response(code: 500)`) is sent as it is, a global middleware that
 *   replaces the response sends its own, a throw after `upgrade()` is the
 *   Catcher's `500`, and a copy returned by the route answers `503` with
 *   `Connection: close` — the protocol never taking the connection;
 * - deferred: an upgrade inside `defer()` after a `wait()` switches from the
 *   job loop — the bytes held behind the parked request reach the protocol
 *   once the hold is released —, and one completed inline before a global
 *   middleware replaces the response still emits only the protocol's head;
 *   a deferred work that throws after `upgrade()`, answered by an error
 *   boundary with the upgraded Response itself, is answered `500`;
 * - the route cache never replays a page to an upgrade request: a cached
 *   route that upgrades when asked to is switched, not replayed;
 * - a protocol whose `upgrade()` throws is reported and its connection
 *   closed with nothing written; the worker answers the next request;
 * - the access log waits for the switch: a synchronous route's line takes
 *   the status the switch ends with — `101`, the `503` a copy is answered
 *   with, none (`cancelled`) when the protocol failed —, marked synchronous.
 */
if (! class_exists('U1108Framer', false)) {
   /**
    * What the protocol's decoder received.
    */
   final class U1108Framer implements Decoder
   {
      // * Metadata
      public static string $last = '';
      public static string $received = '';


      public function decode (Packages $Package, string $buffer, int $size): States
      {
         self::$last = $buffer;
         self::$received .= $buffer;
         $Package->consumed = $size;

         return States::Complete;
      }
   }
}
if (! class_exists('U1108Echo', false)) {
   /**
    * The protocol's encoder: echoes what its decoder received last.
    */
   final class U1108Echo implements Encoder
   {
      public static function encode (Packages $Package, null|int &$length): string
      {
         $wire = U1108Framer::$last === '' ? '' : '[echo:' . U1108Framer::$last . ']';
         U1108Framer::$last = '';
         $length = strlen($wire);

         return $wire;
      }
   }
}
if (! class_exists('U1108Protocol', false)) {
   /**
    * A protocol endpoint that writes its own head and takes the connection.
    */
   final class U1108Protocol implements Protocol
   {
      // * Metadata
      /** @var array<int,array{0:string,1:string}> */
      public private(set) array $Upgrades = [];


      public function negotiate (Request $Request, array &$fields): int
      {
         $fields = ['token' => 'u1108'];

         return 101;
      }

      public function upgrade (
         Connection $Connection,
         Request $Request,
         #[SensitiveParameter] array $fields,
         #[SensitiveParameter] string $extra
      ): void
      {
         // ! The live Request is readable during the call
         $this->Upgrades[] = [$Request->URI, $extra];

         $Connection->decoded = new stdClass;
         $Connection->Decoder = new U1108Framer;
         $Connection->Encoder = new U1108Echo;

         $head = "HTTP/1.1 101 Switching Protocols\r\nX-Protocol: u1108\r\n{$extra}\r\n";
         $Connection->writing($Connection->Socket, strlen($head), $head);
      }
   }
}
if (! class_exists('U1108Boom', false)) {
   /**
    * A protocol endpoint that accepts, then throws while taking the connection.
    */
   final class U1108Boom implements Protocol
   {
      public function negotiate (Request $Request, array &$fields): int
      {
         $fields = [];

         return 101;
      }

      public function upgrade (
         Connection $Connection,
         Request $Request,
         #[SensitiveParameter] array $fields,
         #[SensitiveParameter] string $extra
      ): void
      {
         throw new RuntimeException('U1108 protocol failure');
      }
   }
}
if (! class_exists('U1108Global', false)) {
   /**
    * A global middleware and error boundary: adds a field to every response,
    * replaces the response of a route ending in `-replace`, and answers a
    * deferred failure on a route ending in `-recover` with the Response it is
    * offered.
    */
   final class U1108Global implements Recovering
   {
      public function process (object $Request, object $Response, Closure $Next): object
      {
         $Result = $Next($Request, $Response);
         if ($Request instanceof Request && str_ends_with($Request->URI, '-replace')) {
            return new Response(code: 200, body: 'replaced');
         }
         if ($Result instanceof Response) {
            $Result->Header->set('X-Global', 'on');
         }

         return $Result;
      }

      public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
      {
         return str_ends_with($Request->URI, '-recover') ? $Response : null;
      }
   }
}


return new Test(
   description: 'An HTTP route protocol switch is emitted by both encoders and the deferred job loop — never a 101 without the switch',
   test: function () {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');
      $slots = ['Request', 'Response', 'Router'];

      // ! Whether a WPI slot is bound to its server static (see 1.71)
      $Bound = static function (string $slot) use ($WPI): bool {
         if (
            isset($WPI->{$slot}) === false
            || isset(HTTP_Server_CLI::${$slot}) === false
            || $WPI->{$slot} !== HTTP_Server_CLI::${$slot}
         ) {
            return false;
         }

         $Saved = HTTP_Server_CLI::${$slot};
         $Fresh = match ($slot) {
            'Request' => new Request,
            'Response' => new Response,
            default => new Router,
         };
         HTTP_Server_CLI::${$slot} = $Fresh;
         $bound = $WPI->{$slot} === $Fresh;
         HTTP_Server_CLI::${$slot} = $Saved;

         return $bound;
      };

      // ! Statics this case writes
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldStatics = [];
      $OldSlots = [];
      $bound = [];
      foreach ($slots as $slot) {
         $bound[$slot] = $Bound($slot);
         $OldStatics[$slot] = isset(HTTP_Server_CLI::${$slot}) ? HTTP_Server_CLI::${$slot} : null;
         $OldSlots[$slot] = isset($WPI->{$slot}) ? $WPI->{$slot} : null;
      }
      $OldHandler = isset(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldMiddlewares = isset(SAPI::$Middlewares) ? SAPI::$Middlewares : null;
      $OldEnvironment = SAPI::$Environment;
      $oldIndex = SAPI::$testIndexHeader;
      $OldCatcher = Catcher::$Environment;
      $OldReporters = Throwables::$reporters;
      $OldEmitter = isset(Emitter::$Instance) ? Emitter::$Instance : null;
      $OldPool = $Parked->getValue();
      $OldContexts = $Contexts->getValue();
      $oldTimeout = Response::$deferredTimeout;

      $Sockets = [];
      $Select = null;
      $port = 41108;
      $Evidence = ['error' => ''];

      // ! A server end the encoder writes to and a client end that never blocks
      $Open = static function () use (&$Sockets, &$port): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1108 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         stream_set_read_buffer($Server, 0);
         $Sockets[] = $Server;
         $Sockets[] = $Client;

         return [new Connection($Server, '127.0.0.1', ++$port), $Server, $Client];
      };
      // ! Whatever reached the client end, without blocking
      $Receive = static function (mixed $Client): string {
         $wire = '';
         while (is_resource($Client)) {
            $chunk = @fread($Client, 65_536);
            if ($chunk === false || $chunk === '') {
               break;
            }
            $wire .= $chunk;
         }

         return $wire;
      };
      // ! Bounded reactor slices until `$Done` holds or the deadline passes
      $Run = static function (Select $Select, Closure $Done, float $bound): null|string {
         $deadline = microtime(true) + $bound;

         do {
            $Select->defer(microtime(true) + 0.010, static function () use ($Select): void {
               $Select->loop = false;
            });
            $Select->loop = true;

            try {
               $Select->loop();
            }
            catch (Throwable $Throwable) {
               return $Throwable->getMessage();
            }
         } while ($Done() === false && microtime(true) < $deadline);

         return null;
      };
      $Head = static fn (string $path): string => "GET {$path} HTTP/1.1\r\nHost: localhost\r\nUpgrade: test\r\nConnection: Upgrade\r\n\r\n";
      // ! One request (and whatever follows it in the same write) through
      //   the real decoder and encoder
      $Send = static function (string $wire) use ($Open, $Receive): string {
         [$Connection, $Server, $Client] = $Open();
         fwrite($Client, $wire);
         $Connection->reading($Server);

         return $Receive($Client);
      };
      // ! The status line of a wire, and whether it carries a field
      $Status = static fn (string $wire): string => (string) strstr($wire, "\r\n", true);
      // ! The head the protocol stand-in writes when the route queued no cookie
      $plain = "HTTP/1.1 101 Switching Protocols\r\nX-Protocol: u1108\r\n\r\n";

      try {
         // ! The worker reactor: defer() requires a context-aware scheduler
         $Peers = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         $Select = new Select($Peers);
         TCP_Server_CLI::$Event = $Select;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$Decoder = new Decoder_;
         $Parked->setValue(null, []);
         Response::$deferredTimeout = 0;
         SAPI::$Environment = Environments::Test;
         SAPI::$testIndexHeader = null;
         Catcher::$Environment = null;
         $Reports = [];
         Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reports): void {
            $Reports[] = [$Throwable->getMessage(), $context['phase'] ?? null];
         }];

         HTTP_Server_CLI::$Request = new Request;
         HTTP_Server_CLI::$Response = new Response;
         HTTP_Server_CLI::$Router = new Router;
         $WPI->Request = &HTTP_Server_CLI::$Request;
         $WPI->Response = &HTTP_Server_CLI::$Response;
         $WPI->Router = &HTTP_Server_CLI::$Router;
         $Persistent = HTTP_Server_CLI::$Response;

         $Protocol = new U1108Protocol;
         SAPI::$Handler = static function (Request $Request, Response $Response) use ($Protocol): object {
            return match ($Request->URI) {
               '/ws' => (static function () use ($Request, $Response, $Protocol): Response {
                  $Response->Header->queue('Set-Cookie', 'sid=1108; HttpOnly');

                  return $Response->upgrade($Protocol);
               })(),
               '/ws-500' => $Response->upgrade($Protocol)(code: 500, body: 'cancelled'),
               '/ws-replace' => $Response->upgrade($Protocol),
               '/ws-boom' => $Response->upgrade(new U1108Boom),
               '/ws-copy' => clone $Response->upgrade($Protocol),
               '/ws-throw' => (static function () use ($Response, $Protocol): never {
                  $Response->upgrade($Protocol);

                  throw new RuntimeException('U1108 failure after upgrade');
               })(),
               '/ws-defer' => $Response->defer(static function (Response $Deferred) use ($Protocol): void {
                  $Deferred->wait();
                  $Deferred->upgrade($Protocol);
               }),
               '/ws-inline-replace' => $Response->defer(static function (Response $Deferred) use ($Protocol): void {
                  $Deferred->upgrade($Protocol);
               }),
               '/ws-defer-recover' => $Response->defer(static function (Response $Deferred) use ($Protocol): void {
                  $Deferred->wait();
                  $Deferred->upgrade($Protocol);

                  throw new RuntimeException('U1108 deferred failure after upgrade');
               }),
               default => $Response(body: 'plain'),
            };
         };

         $rows = [];
         foreach ([Encoder_::class, Encoder_Testing::class] as $class) {
            TCP_Server_CLI::$Encoder = new $class;
            $short = substr($class, strrpos($class, '\\') + 1);
            Cache::flush();
            SAPI::$Middlewares = new Middlewares()->pipe(new U1108Global);
            $Emitter = new Emitter;
            $handled = [];
            $Emitter->listen(RequestEvents::Handled, static function (Emission $Emission) use (&$handled): void {
               [$Request, $Response] = $Emission->payload;
               if ($Request instanceof Request && $Response instanceof Response) {
                  $handled[] = "{$Request->URI}:{$Response->code}";
               }
            });
            Emitter::$Instance = $Emitter;
            U1108Framer::$received = '';
            $before = count($Protocol->Upgrades);

            // @ Accepted, with bytes pipelined behind the request
            HTTP_Server_CLI::$Response = $Persistent;
            $accepted = $Send("{$Head('/ws')}FRAME-1");
            $rows["{$short} accepted"] = [
               'wire' => $accepted,
               'handled' => $handled,
               'framer' => U1108Framer::$received,
               'upgrades' => array_slice($Protocol->Upgrades, $before),
            ];

            // @ The next request, on a fresh connection
            $rows["{$short} next"] = $Status($Send("GET /plain HTTP/1.1\r\nHost: localhost\r\n\r\n"));

            // @ No 101 without the switch
            $before = count($Protocol->Upgrades);
            $wires = [];
            foreach (['/ws-500', '/ws-replace', '/ws-throw', '/ws-copy'] as $path) {
               HTTP_Server_CLI::$Response = $Persistent;
               $wire = $Send($Head($path));
               $wires[$path] = [
                  $Status($wire),
                  str_contains($wire, 'HTTP/1.1 101'),
                  str_contains($wire, "\r\nConnection: close\r\n"),
               ];
            }
            $rows["{$short} unswitched"] = [$wires, count($Protocol->Upgrades) - $before];

            // @ Deferred: switched from the job loop after a wait(), with the
            //   bytes held behind the parked request handed to the protocol
            HTTP_Server_CLI::$Response = $Persistent;
            U1108Framer::$received = '';
            $before = count($Protocol->Upgrades);
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, "{$Head('/ws-defer')}FRAME-2");
            $Connection->reading($Server);
            $parked = $Receive($Client);
            $wire = '';
            $escaped = $Run($Select, static function () use (&$wire, $Client, $Receive): bool {
               $wire .= $Receive($Client);

               return str_contains($wire, '[echo:FRAME-2]');
            }, 2.0);
            $rows["{$short} deferred"] = [
               'parked' => $parked,
               'escaped' => $escaped,
               'wire' => $wire,
               'framer' => U1108Framer::$received,
               'upgrades' => array_slice($Protocol->Upgrades, $before),
            ];

            // @ Deferred inline, then a global middleware replaces the response
            HTTP_Server_CLI::$Response = $Persistent;
            $before = count($Protocol->Upgrades);
            $wire = $Send($Head('/ws-inline-replace'));
            $rows["{$short} inline"] = [$wire, count($Protocol->Upgrades) - $before];

            // @ Deferred, throwing after upgrade(), answered by a boundary
            //   with the upgraded Response itself
            HTTP_Server_CLI::$Response = $Persistent;
            $before = count($Protocol->Upgrades);
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, $Head('/ws-defer-recover'));
            $Connection->reading($Server);
            $wire = $Receive($Client);
            $escaped = $Run($Select, static function () use (&$wire, $Client, $Receive): bool {
               $wire .= $Receive($Client);

               return str_contains($wire, "\r\n\r\n");
            }, 2.0);
            $rows["{$short} recovered"] = [
               $Status($wire),
               str_contains($wire, 'HTTP/1.1 101'),
               $escaped,
               count($Protocol->Upgrades) - $before,
            ];

            // @ The route cache: a page stored for a plain request is never
            //   replayed to an upgrade request on the same URI (unmediated:
            //   a global middleware or a Handled listener keeps it uncached)
            $Handler = SAPI::$Handler;
            $Globals = SAPI::$Middlewares;
            SAPI::$Middlewares = new Middlewares;
            Emitter::$Instance = new Emitter;
            HTTP_Server_CLI::$Router = new Router;
            $hits = 0;
            SAPI::$Handler = static function (Request $Request, Response $Response, Router $Router) use ($Protocol, &$hits): Generator {
               yield $Router->route('/cached', static function (Request $Request, Response $Response) use ($Protocol, &$hits): Response {
                  $hits++;

                  return isSet($Request->headers['upgrade'])
                     ? $Response->upgrade($Protocol)
                     : $Response(body: 'cached page');
               }, GET, cache: ['TTL' => 60]);
            };
            $before = count($Protocol->Upgrades);
            HTTP_Server_CLI::$Response = $Persistent;
            $stored = $Send("GET /cached HTTP/1.1\r\nHost: localhost\r\n\r\n");
            HTTP_Server_CLI::$Response = $Persistent;
            $replayed = $Send("GET /cached HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $replays = 2 - $hits;
            $entries = count(Cache::$entries);
            HTTP_Server_CLI::$Response = $Persistent;
            $upgraded = $Send($Head('/cached'));
            SAPI::$Handler = $Handler;
            SAPI::$Middlewares = $Globals;
            Emitter::$Instance = $Emitter;
            $rows["{$short} cached"] = [
               $Status($stored),
               str_ends_with($replayed, 'cached page'),
               [$replays, $entries],
               $upgraded === $plain,
               count($Protocol->Upgrades) - $before,
            ];

            // @ A protocol that throws while taking the connection: reported,
            //   the connection closed with nothing written, the worker serving on
            HTTP_Server_CLI::$Response = $Persistent;
            $reported = count($Reports);
            [$Connection, $Server, $Client] = $Open();
            fwrite($Client, $Head('/ws-boom'));
            $escaped = '';
            try {
               $Connection->reading($Server);
            }
            catch (Throwable $Throwable) {
               $escaped = $Throwable->getMessage();
            }
            $wire = $Receive($Client);
            $rows["{$short} failed"] = [
               $escaped,
               $wire,
               feof($Client),
               array_slice($Reports, $reported),
               $Status($Send("GET /plain HTTP/1.1\r\nHost: localhost\r\n\r\n")),
            ];

            // @ The access log, outermost: no lifecycle was admitted (no
            //   Received listener, no telemetry), so the switch opens its own
            $Capture = new class extends Handler {
               /** @var array<int,Record> */
               public array $Records = [];
               protected function write (string $formatted, Record $Record): bool
               {
                  $this->Records[] = $Record;
                  return true;
               }
            };
            $Log = new AccessLog;
            $Log->Logger->Handlers = new Handlers;
            $Log->Logger->Handlers->push($Capture);
            SAPI::$Middlewares = new Middlewares()->pipe($Log, new U1108Global);
            foreach (['/ws', '/ws-copy', '/ws-boom'] as $path) {
               HTTP_Server_CLI::$Response = $Persistent;
               [$Connection, $Server, $Client] = $Open();
               fwrite($Client, $Head($path));
               try {
                  $Connection->reading($Server);
               }
               catch (Throwable) {
                  // The wire, not the escape, is what this leg reads
               }
               $Receive($Client);
            }
            HTTP_Server_CLI::$Response = $Persistent;
            $Send("GET /plain HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $rows["{$short} logged"] = array_map(
               static fn (Record $Record): array => [
                  $Record->context['URI'] ?? null,
                  $Record->context['code'] ?? null,
                  $Record->context['cancelled'] ?? null,
                  $Record->context['deferred'] ?? null,
               ],
               $Capture->Records
            );

            unset($Connection, $Server, $Client);
         }
         $Evidence['rows'] = $rows;
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }

         // ! Undo the binding first, then restore each slot as it was found
         foreach ($slots as $slot) {
            unset($WPI->{$slot});
            if ($OldStatics[$slot] !== null) {
               HTTP_Server_CLI::${$slot} = $OldStatics[$slot];
            }
            if ($bound[$slot]) {
               $WPI->{$slot} = &HTTP_Server_CLI::${$slot};
            }
            else if ($OldSlots[$slot] !== null) {
               $WPI->{$slot} = $OldSlots[$slot];
            }
         }

         Cache::flush();
         $Parked->setValue(null, $OldPool);
         $Contexts->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($OldMiddlewares !== null) {
            SAPI::$Middlewares = $OldMiddlewares;
         }
         SAPI::$Environment = $OldEnvironment;
         SAPI::$testIndexHeader = $oldIndex;
         Catcher::$Environment = $OldCatcher;
         Throwables::$reporters = $OldReporters;
         if ($OldEmitter !== null) {
            Emitter::$Instance = $OldEmitter;
         }
         U1108Framer::$last = '';
         U1108Framer::$received = '';

         gc_collect_cycles();
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs: {$Evidence['error']}"
      );

      $head = "HTTP/1.1 101 Switching Protocols\r\nX-Protocol: u1108\r\nSet-Cookie: sid=1108; HttpOnly\r\n\r\n";
      foreach (['Encoder_', 'Encoder_Testing'] as $short) {
         $rows = $Evidence['rows'] ?? [];

         yield assert(
            assertion: ($rows["{$short} accepted"] ?? null) === [
               'wire' => "{$head}[echo:FRAME-1]",
               'handled' => ['/ws:101'],
               'framer' => 'FRAME-1',
               'upgrades' => [['/ws', "Set-Cookie: sid=1108; HttpOnly\r\n"]],
            ],
            description: "{$short}: the protocol's head alone reaches the client — Set-Cookie carried, no middleware field —, Handled saw 101, and the pipelined bytes reach the protocol: "
               . json_encode($rows["{$short} accepted"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} next"] ?? null) === 'HTTP/1.1 200 OK',
            description: "{$short}: the next request is answered 200: " . json_encode($rows["{$short} next"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} unswitched"] ?? null) === [
               [
                  '/ws-500' => ['HTTP/1.1 500 Internal Server Error', false, false],
                  '/ws-replace' => ['HTTP/1.1 200 OK', false, false],
                  '/ws-throw' => ['HTTP/1.1 500 Internal Server Error', false, false],
                  '/ws-copy' => ['HTTP/1.1 503 Service Unavailable', false, true],
               ],
               0,
            ],
            description: "{$short}: no 101 without the switch — a status set in place, a replaced response, a throw, a copy (503, close): "
               . json_encode($rows["{$short} unswitched"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} deferred"] ?? null) === [
               'parked' => '',
               'escaped' => null,
               'wire' => "{$plain}[echo:FRAME-2]",
               'framer' => 'FRAME-2',
               'upgrades' => [['/ws-defer', '']],
            ],
            description: "{$short}: a deferred upgrade switches from the job loop, and the held bytes reach the protocol: "
               . json_encode($rows["{$short} deferred"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} inline"] ?? null) === [$plain, 1],
            description: "{$short}: an inline deferred switch followed by a replacing middleware emits only the protocol's head: "
               . json_encode($rows["{$short} inline"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} recovered"] ?? null) === ['HTTP/1.1 500 Internal Server Error', false, null, 0],
            description: "{$short}: a deferred work that throws after upgrade(), answered with the upgraded Response by a boundary, is answered 500 — no 101: "
               . json_encode($rows["{$short} recovered"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} cached"] ?? null) === ['HTTP/1.1 200 OK', true, [1, 1], true, 1],
            description: "{$short}: a page the route cache stored is replayed to a plain request, never to an upgrade request: "
               . json_encode($rows["{$short} cached"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} failed"] ?? null) === ['', '', true, [['U1108 protocol failure', 'upgrade']], 'HTTP/1.1 200 OK'],
            description: "{$short}: a protocol whose upgrade() throws is reported and its connection closed with nothing written; the next request is answered 200: "
               . json_encode($rows["{$short} failed"] ?? null)
         );
         yield assert(
            assertion: ($rows["{$short} logged"] ?? null) === [
               ['/ws', 101, false, false],
               ['/ws-copy', 503, false, false],
               ['/ws-boom', null, true, false],
               ['/plain', 200, false, false],
            ],
            description: "{$short}: the access log writes a synchronous switch's line with the status it ends with — 101, the 503 of a copy, cancelled when the protocol fails: "
               . json_encode($rows["{$short} logged"] ?? null)
         );
      }
   }
);
