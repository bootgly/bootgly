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
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Endpoints\Servers\Encoder as ServerEncoder;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections as TCPConnections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;


/**
 * TCP-75 — a deferred-hold release on a lingering connection replays nothing.
 *
 * An HTTP/1.1 connection whose deferral is parked holds the requests
 * pipelined behind it, undecoded in the transport carry, and releases them on
 * the reactor tick after the parked answer is written (H-HSC-6). When that
 * answer ends the connection — here the deferral asks to close only after it
 * parked (`closeConnection` on its request snapshot), so the hold still
 * expects the connection to go on — its write shuts the write side and the
 * connection lingers (RFC 9112 §9.6): still ESTABLISHED, but nothing more can
 * be answered. The release must see the lingering and leave what it holds:
 * never take the hold off nor hand the held bytes back to `reading()`.
 *
 * Driven through the real `Response::defer()`, job loop, `writing()` and
 * `linger()` on a real `Select`, over a real connection on a socket pair
 * that counts its reads. A route stand-in (the encoder) parks every `/d…`
 * request until the spec opens its gate and echoes any other. Pinned:
 *
 * - while `/d1` is parked, the `/e` pipelined behind it is held undecoded;
 * - `/d1` is answered with `Connection: close`, then EOF, and the connection
 *   lingers;
 * - the release ran — the lingering deadline is the one timer left on the
 *   loop — and left everything as it was: the slot keeps its hold, `/e`
 *   stays in the carry undecoded, nothing read the socket on its behalf and
 *   nothing else was answered;
 * - the peer's EOF ends the lingering and closes the connection: `/e` is
 *   never answered.
 */
if (! class_exists('U1104Gate', false)) {
   /**
    * One parked deferral: the spec opens it.
    */
   class U1104Gate
   {
      // * Data
      public bool $open = false;
   }
}
if (! class_exists('U1104Encoder', false)) {
   /**
    * Route stand-in: the transport hands it each decoded request.
    */
   class U1104Encoder implements ServerEncoder
   {
      // * Data
      public static null|Closure $Route = null;

      public static function encode (ServerPackages $Package, null|int &$length): string
      {
         $Route = self::$Route;
         $wire = $Route === null ? '' : $Route(HTTP_Server_CLI::$Request, $Package);
         $length = strlen($wire);

         return $wire;
      }
   }
}
if (! class_exists('U1104Connection', false)) {
   /**
    * A real connection that counts every read handed to it.
    */
   class U1104Connection extends Connection
   {
      // * Metadata
      public private(set) int $reads = 0;

      /**
       * @param resource $Socket
       * @param null|int<1, max> $length
       * @param null|int<0, max> $timeout
       */
      public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool
      {
         $this->reads++;

         return parent::reading($Socket, $length, $timeout);
      }
   }
}


return new Test(
   description: 'TCP-75: a deferred-hold release on a lingering connection replays nothing',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');
      // ! The loop keeps its timers in one `Timers` engine
      $Store = new ReflectionProperty(Select::class, 'Timers');
      $Timers = new ReflectionProperty(Timers::class, 'MonotonicTimers');
      $LingerTimer = new ReflectionProperty(TCPPackages::class, 'lingerTimer');

      // ! Statics this case writes — directly, or through defer() and the
      //   job loop
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldRequest = isset(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldRouter = isset($WPI->Router) ? $WPI->Router : null;
      $OldAmbient = isset($WPI->Request) ? $WPI->Request : null;
      $OldAnswer = isset($WPI->Response) ? $WPI->Response : null;
      $OldPool = $Parked->getValue();
      $OldContexts = $Contexts->getValue();
      $oldTimeout = Response::$deferredTimeout;

      $Sockets = [];
      $Connections = [];
      $Select = null;

      // ! A server end that reads everything the client end sent, up to one
      //   transport read, and a client end that never blocks
      $Open = static function (int $port) use (&$Sockets, &$Connections): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1104 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         stream_set_read_buffer($Server, 0);
         $Sockets[] = $Server;
         $Sockets[] = $Client;
         $Connection = new U1104Connection($Server, '127.0.0.1', $port);
         $Connections[] = $Connection;

         return [$Connection, $Server, $Client];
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
      // ! Bounded run: short reactor slices, each ended by a deferred stop,
      //   until `$Done` holds or the hard deadline passes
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
      $Compose = static fn (string $path): string => "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n";
      // ! Whether the one-shot timers left on the loop are exactly the
      //   lingering deadline of `$Connection` — anything due already ran
      $Settled = static function (Select $Select, Connection $Connection) use ($Store, $Timers, $LingerTimer): bool {
         $Set = $Timers->getValue($Store->getValue($Select));

         return is_array($Set) && array_keys($Set) === [$LingerTimer->getValue($Connection)];
      };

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
         TCP_Server_CLI::$Encoder = new U1104Encoder;
         $WPI->Router = new Router;
         // ! The ambient context a deferred segment binds over and restores
         $WPI->Request = new Request;
         $WPI->Response = new Response;
         $Parked->setValue(null, []);
         Response::$deferredTimeout = 0;

         // ! The route stand-in: `/d…` parks until its gate opens, then asks
         //   to close the connection with its answer; anything else is
         //   echoed at once
         /** @var array<string,U1104Gate> $Gates */
         $Gates = [];
         $echoes = 0;
         U1104Encoder::$Route = static function (Request $Request, TCPPackages $Package) use (&$Gates, &$echoes): string {
            $path = $Request->URI;
            if (str_starts_with($path, '/d') === false) {
               $echoes++;

               return "echo:{$path}";
            }

            $Gate = new U1104Gate;
            $Gates[$path] = $Gate;
            $Response = new Response;
            $Response->reset($Package, $Request);
            $Response->defer(static function (Response $Deferred, Request $Snapshot) use ($Gate, $path): void {
               while ($Gate->open === false) {
                  $Deferred->wait();
               }
               // ! Only now, after the hold was installed for a request
               //   that keeps the connection
               $Snapshot->closeConnection = true;
               $Deferred->Body->raw = "deferred:{$path}";
            });

            return '';
         };

         // @ /d1 parks, /e waits behind it
         [$Connection, $Socket, $Client] = $Open(41041);
         fwrite($Client, $Compose('/d1'));
         $Connection->reading($Socket);
         $Hold = $Connection->Decoder;
         fwrite($Client, $Compose('/e'));
         $Connection->reading($Socket);
         $wire = $Receive($Client);
         $parked = [
            'parked' => array_keys($Gates),
            'held' => $Hold instanceof Decoder_Holding && $Connection->Decoder === $Hold,
            'carry' => $Connection->carry === $Compose('/e'),
            'wire' => $wire,
            'echoes' => $echoes,
         ];
         $evidence = json_encode($parked);

         yield assert(
            assertion: $parked === [
               'parked' => ['/d1'],
               'held' => true,
               'carry' => true,
               'wire' => '',
               'echoes' => 0,
            ],
            description: "While /d1 is parked, the request pipelined behind it is held undecoded and nothing is answered: {$evidence}",
         );

         // @ /d1 is answered and asks to close: its write lingers, and the
         //   release runs on the tick after it
         $reads = $Connection->reads;
         $Gates['/d1']->open = true;
         $escaped = $Run($Select, static function () use (&$wire, $Receive, $Client): bool {
            $wire .= $Receive($Client);

            return feof($Client);
         }, 2.0);
         // ! One slice more: the release, due on the tick after the answer,
         //   has run whatever the slice that wrote the answer ended on
         $escaped ??= $Run($Select, static fn (): bool => true, 0.0);
         $wire .= $Receive($Client);
         $released = [
            'escaped' => $escaped,
            'answered' => substr_count($wire, 'HTTP/1.1 200'),
            'closing' => str_contains($wire, "\r\nConnection: close\r\n"),
            'last' => str_ends_with($wire, 'deferred:/d1'),
            'EOF' => feof($Client),
            'lingers' => $Connection->lingering > 0,
            'status' => $Connection->status,
            'timers' => $Settled($Select, $Connection),
            'slot' => $Connection->Decoder === $Hold,
            'carry' => $Connection->carry === $Compose('/e'),
            'reads' => $Connection->reads - $reads,
            'echoes' => $echoes,
         ];
         $evidence = json_encode(['state' => $released, 'wire' => $wire]);

         yield assert(
            assertion: $released === [
               'escaped' => null,
               'answered' => 1,
               'closing' => true,
               'last' => true,
               'EOF' => true,
               'lingers' => true,
               'status' => TCPConnections::STATUS_ESTABLISHED,
               'timers' => true,
               'slot' => true,
               'carry' => true,
               'reads' => 0,
               'echoes' => 0,
            ],
            description: "A hold released on a lingering connection is left as it was — the slot keeps its hold, the held request stays undecoded, nothing reads on its behalf, nothing else is answered: {$evidence}",
         );

         // @ The peer's EOF ends the lingering: /e is never answered
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         $escaped = $Run($Select, static fn (): bool => $Connection->status === TCPConnections::STATUS_CLOSED, 1.0);
         $wire .= $Receive($Client);
         $closed = [
            'escaped' => $escaped,
            'status' => $Connection->status,
            'lingering' => $Connection->lingering,
            'answered' => substr_count($wire, 'HTTP/1.1 '),
            'echoes' => $echoes,
         ];
         $evidence = json_encode($closed);

         yield assert(
            assertion: $closed === [
               'escaped' => null,
               'status' => TCPConnections::STATUS_CLOSED,
               'lingering' => 0,
               'answered' => 1,
               'echoes' => 0,
            ],
            description: "The peer's EOF closes the lingering connection; the held request is never answered: {$evidence}",
         );
      }
      finally {
         U1104Encoder::$Route = null;
         foreach ($Connections as $Connection) {
            try {
               $Connection->close();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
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

         $Parked->setValue(null, $OldPool);
         $Contexts->setValue(null, $OldContexts);
         Response::$deferredTimeout = $oldTimeout;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldRouter !== null) {
            $WPI->Router = $OldRouter;
         }
         else {
            unset($WPI->Router); // @phpstan-ignore unset.possiblyHookedProperty
         }
         if ($OldAmbient !== null) {
            $WPI->Request = $OldAmbient;
         }
         else {
            unset($WPI->Request); // @phpstan-ignore unset.possiblyHookedProperty
         }
         if ($OldAnswer !== null) {
            $WPI->Response = $OldAnswer;
         }
         else {
            unset($WPI->Response); // @phpstan-ignore unset.possiblyHookedProperty
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }

         // ! The generations this case left behind are cycles: reclaim them
         //   here, not in a later case
         gc_collect_cycles();
      }
   })
);
