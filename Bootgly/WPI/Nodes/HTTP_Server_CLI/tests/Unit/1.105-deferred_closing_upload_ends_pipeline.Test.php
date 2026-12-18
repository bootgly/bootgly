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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Recovering;


/**
 * TCP-77 — a deferred closing `upload()` ends the connection: nothing
 * pipelined behind it is handled.
 *
 * `upload(close: true)`, the default, closes the connection once the file is
 * sent; its encode says `Connection: close` and asks the transport to close
 * after the write (`closeAfterWrite`). An HTTP/1.1 deferral that parks holds
 * the requests pipelined behind it, undecoded, and releases them on the tick
 * after its answer is written (H-HSC-6). When that answer is a file larger
 * than the socket can take, it is still owed at the release: the deferred
 * job loop must arm the close the encode asked for, or the release decodes
 * the held requests — a non-idempotent one runs — and their answers are
 * dropped when the file ends the connection.
 *
 * Driven through the real `Response::defer()`, job loop, `upload()`,
 * `writing()` and `linger()` on a real `Select`, over a real connection on a
 * socket pair whose client end reads nothing until the release ran. The file
 * (4 MiB, far more than a socket pair holds) lives in a folder of this
 * case's own under the project `upload()` serves. A route stand-in (the
 * encoder) parks every `/d…` request until the spec opens its gate, then
 * uploads the file; it counts and echoes every other request. Two
 * `POST /side` are pipelined behind each deferral. Pinned:
 *
 * - a closing upload: when the hold is released the file is still owed and
 *   neither `POST /side` has run; the client reads the file — 200, says
 *   `Connection: close`, nothing after its last byte — then EOF, and the
 *   connection lingers; the peer's EOF closes it, no timer left on the loop,
 *   and neither request ever runs;
 * - control, `upload(close: false)`: the same release runs both requests,
 *   answered in order after the file, and the connection stays open;
 * - the errored path: the deferred work fails and the route's error boundary
 *   answers with a closing upload — the same as the first.
 */
if (! class_exists('U1105Gate', false)) {
   /**
    * One parked deferral: the spec opens it.
    */
   class U1105Gate
   {
      // * Data
      public bool $open = false;
   }
}
if (! class_exists('U1105Runs', false)) {
   /**
    * How many of the requests pipelined behind a deferral the route ran.
    */
   class U1105Runs
   {
      // * Data
      public int $sides = 0;
   }
}
if (! class_exists('U1105Encoder', false)) {
   /**
    * Route stand-in: the transport hands it each decoded request.
    */
   class U1105Encoder implements ServerEncoder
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
if (! class_exists('U1105Boundary', false)) {
   /**
    * Route error boundary: answers a failed deferral with a closing upload.
    */
   class U1105Boundary implements Recovering
   {
      // * Data
      public string $file = '';

      public function process (object $Request, object $Response, Closure $Next): object
      {
         return $Next($Request, $Response);
      }

      public function recover (Request $Request, Response $Response, Throwable $Throwable): null|Response
      {
         return $Response->upload($this->file);
      }
   }
}


return new Test(
   description: 'TCP-77: a deferred closing upload() ends the connection — nothing pipelined behind it is handled',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $Parked = new ReflectionProperty(Response::class, 'Pool');
      $Contexts = new ReflectionProperty(Language::class, 'Contexts');
      // ! The loop keeps its timers in one `Timers` engine
      $Store = new ReflectionProperty(Select::class, 'Timers');
      $Timers = new ReflectionProperty(Timers::class, 'MonotonicTimers');
      $WriteTimer = new ReflectionProperty(TCPPackages::class, 'writeTimer');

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
      // ! The payload folder, set only once this case created it
      $folder = null;

      // ! A server end that reads everything the client end sent, up to one
      //   transport read, and a client end that never blocks
      $Open = static function (int $port) use (&$Sockets, &$Connections): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('U1105 could not open a socket pair.');
         }
         [$Server, $Client] = $Pair;
         stream_set_blocking($Server, false);
         stream_set_blocking($Client, false);
         stream_set_read_buffer($Server, 0);
         $Sockets[] = $Server;
         $Sockets[] = $Client;
         $Connection = new Connection($Server, '127.0.0.1', $port);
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
      // ! The client end reads while the reactor flushes what is owed: until
      //   `$Done` holds of what arrived, EOF or the deadline
      $Drain = static function (Select $Select, mixed $Client, Closure $Done) use ($Run, $Receive): array {
         // ? A closed client end has nothing more to read
         if (is_resource($Client) === false) {
            return ['', true, null];
         }

         $wire = '';
         $escaped = null;
         $deadline = microtime(true) + 5.0;

         // @@ One reactor slice, then whatever the client end can read — the
         //    first escape is kept
         do {
            $slice = $Run($Select, static fn (): bool => true, 0.0);
            $escaped ??= $slice;
            $wire .= $Receive($Client);
         } while (feof($Client) === false && $Done($wire) === false && microtime(true) < $deadline);

         return [$wire, feof($Client), $escaped];
      };
      $Compose = static fn (string $path): string => "GET {$path} HTTP/1.1\r\nHost: localhost\r\n\r\n";
      // ! Two non-idempotent requests pipelined behind the deferral
      $side = "POST /side HTTP/1.1\r\nHost: localhost\r\nContent-Length: 0\r\n\r\n";
      $pipelined = "{$side}{$side}";
      // ! Whether the release ran with the upload still owed: the one
      //   one-shot left on the loop is the write deadline of `$Connection`,
      //   which stands only while output is owed
      $Settled = static function (Select $Select, Connection $Connection) use ($Store, $Timers, $WriteTimer): bool {
         $Set = $Timers->getValue($Store->getValue($Select));
         $timer = $WriteTimer->getValue($Connection);

         return is_array($Set) && $timer > 0 && array_keys($Set) === [$timer];
      };
      // ! The one-shots left on the loop
      $Count = static function (Select $Select) use ($Store, $Timers): int {
         $Set = $Timers->getValue($Store->getValue($Select));

         return is_array($Set) ? count($Set) : -1;
      };

      try {
         // ! upload() serves the files of the running project only: the Demo
         //   project every server suite mounts, unless one already is — a
         //   constant, so it stays mounted for the rest of the process
         if (defined('BOOTGLY_PROJECT') === false) {
            define('BOOTGLY_PROJECT', require BOOTGLY_ROOT_DIR . 'projects/Demo/HTTP_Server_CLI/HTTP_Server_CLI.Project.php');
         }
         // ! The file: far larger than a socket pair holds, so the upload is
         //   still owed when the hold is released; in a folder of this case's
         //   own, removed with everything in it at the end
         $base = BOOTGLY_PROJECT->path;
         $pid = getmypid();
         $nonce = bin2hex(random_bytes(4));
         $name = "u1105-{$pid}-{$nonce}";
         if (mkdir("{$base}{$name}", 0o700) === false) {
            throw new RuntimeException('U1105 could not create its payload folder.');
         }
         $folder = "{$base}{$name}";
         $payload = str_repeat('U1105:0123456789', 262_144);
         if (file_put_contents("{$folder}/payload.bin", $payload) !== strlen($payload)) {
            throw new RuntimeException('U1105 could not write its payload.');
         }
         $target = "{$name}/payload.bin";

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
         TCP_Server_CLI::$Encoder = new U1105Encoder;
         // ! The route's chain carries an error boundary: a deferral that
         //   fails is answered with the file
         $Boundary = new U1105Boundary;
         $Boundary->file = $target;
         $WPI->Router = new Router;
         $WPI->Router->Route->Middlewares = [$Boundary];
         // ! The ambient context a deferred segment binds over and restores
         $WPI->Request = new Request;
         $WPI->Response = new Response;
         $Parked->setValue(null, []);
         Response::$deferredTimeout = 0;

         // ! The route stand-in: `/d…` parks until its gate opens, then
         //   uploads the file — closing for `/dclose`, not for `/dkeep`;
         //   `/dfail` fails instead. Anything else counts its run and is
         //   echoed at once.
         /** @var array<string,U1105Gate> $Gates */
         $Gates = [];
         $Runs = new U1105Runs;
         U1105Encoder::$Route = static function (Request $Request, TCPPackages $Package) use (&$Gates, &$Runs, $target): string {
            $path = $Request->URI;
            if (str_starts_with($path, '/d') === false) {
               $Runs->sides++;

               return "echo:{$path}#{$Runs->sides}";
            }

            $Gate = new U1105Gate;
            $Gates[$path] = $Gate;
            $Response = new Response;
            $Response->reset($Package, $Request);
            $Response->defer(static function (Response $Deferred) use ($Gate, $path, $target): void {
               while ($Gate->open === false) {
                  $Deferred->wait();
               }
               // ? Failed work: the route's boundary answers
               if ($path === '/dfail') {
                  throw new RuntimeException('U1105 deferred work failure');
               }

               $Deferred->upload($target, close: $path === '/dclose');
            });

            return '';
         };

         // ! One deferral parked on a fresh connection, the two requests
         //   pipelined behind it held; then its gate opens and the loop runs
         //   until the hold was released — the state that release left
         $Release = static function (string $path, int $port) use (&$Gates, &$Runs, $Select, $Open, $Receive, $Run, $Compose, $Settled, $pipelined): array {
            // ! A count of this connection's own
            $Runs = new U1105Runs;
            [$Connection, $Socket, $Client] = $Open($port);
            fwrite($Client, $Compose($path));
            $Connection->reading($Socket);
            $Hold = $Connection->Decoder;
            fwrite($Client, $pipelined);
            $Connection->reading($Socket);
            $parked = [
               'held' => $Hold instanceof Decoder_Holding && $Connection->Decoder === $Hold,
               'carry' => $Connection->carry === $pipelined,
               'wire' => $Receive($Client),
               'sides' => $Runs->sides,
            ];

            // @ The deferral answers: its write stalls, the release runs on
            //   the tick after it
            $Gates[$path]->open = true;
            $escaped = $Run($Select, static fn (): bool => $Settled($Select, $Connection), 2.0);

            return [$Connection, $Client, [
               'escaped' => $escaped,
               'parked' => $parked,
               'released' => $Settled($Select, $Connection),
               'owed' => $Connection->pendingBuffer !== '',
               'status' => $Connection->status,
               'lingering' => $Connection->lingering,
               'sides' => $Runs->sides,
            ]];
         };
         // ! A closing upload: the release leaves the held requests alone,
         //   the client reads the file then EOF, and the peer's EOF closes
         //   the connection
         $Closing = static function (string $label, string $path, int $port) use (&$Runs, $Select, $Release, $Drain, $Run, $Count, $payload): Generator {
            [$Connection, $Client, $released] = $Release($path, $port);
            $evidence = json_encode($released);

            yield assert(
               assertion: $released === [
                  'escaped' => null,
                  'parked' => ['held' => true, 'carry' => true, 'wire' => '', 'sides' => 0],
                  'released' => true,
                  'owed' => true,
                  'status' => TCPConnections::STATUS_ESTABLISHED,
                  'lingering' => 0,
                  'sides' => 0,
               ],
               description: "{$label}: the hold is released with the file still owed, and neither request pipelined behind it runs: {$evidence}",
            );

            // @ The client reads: the file, then EOF
            [$wire, $EOF, $escaped] = $Drain($Select, $Client, static fn (string $wire): bool => false);
            $head = strstr($wire, "\r\n\r\n", true);
            $ended = [
               'escaped' => $escaped,
               'answer' => str_starts_with($wire, "HTTP/1.1 200 OK\r\n"),
               'closing' => $head !== false && str_contains("{$head}\r\n", "\r\nConnection: close\r\n"),
               'file' => $head !== false && substr($wire, strlen($head) + 4) === $payload,
               'EOF' => $EOF,
               'lingers' => $Connection->lingering > 0,
               'status' => $Connection->status,
               'sides' => $Runs->sides,
            ];
            $evidence = json_encode([
               'state' => $ended,
               'bytes' => strlen($wire),
               'head' => $head === false ? null : $head,
               'tail' => substr($wire, -24),
            ]);

            yield assert(
               assertion: $ended === [
                  'escaped' => null,
                  'answer' => true,
                  'closing' => true,
                  'file' => true,
                  'EOF' => true,
                  'lingers' => true,
                  'status' => TCPConnections::STATUS_ESTABLISHED,
                  'sides' => 0,
               ],
               description: "{$label}: the client reads the file — Connection: close, nothing after its last byte — then EOF, and the connection lingers: {$evidence}",
            );

            // @ The peer's EOF ends the lingering
            stream_socket_shutdown($Client, STREAM_SHUT_WR);
            $escaped = $Run($Select, static fn (): bool => $Connection->status === TCPConnections::STATUS_CLOSED, 1.0);
            $closed = [
               'escaped' => $escaped,
               'status' => $Connection->status,
               'lingering' => $Connection->lingering,
               'timers' => $Count($Select),
               'sides' => $Runs->sides,
            ];
            $evidence = json_encode($closed);

            yield assert(
               assertion: $closed === [
                  'escaped' => null,
                  'status' => TCPConnections::STATUS_CLOSED,
                  'lingering' => 0,
                  'timers' => 0,
                  'sides' => 0,
               ],
               description: "{$label}: the peer's EOF closes the connection, no timer is left on the loop, and the pipelined requests never ran: {$evidence}",
            );
         };

         // @@ A) A closing upload() from deferred work
         yield from $Closing('Closing upload', '/dclose', 41051);

         // @@ B) Control — upload(close: false): the same release runs the
         //    requests held behind it, answered after the file
         [$Connection, $Client, $released] = $Release('/dkeep', 41052);
         $evidence = json_encode($released);

         yield assert(
            assertion: $released === [
               'escaped' => null,
               'parked' => ['held' => true, 'carry' => true, 'wire' => '', 'sides' => 0],
               'released' => true,
               'owed' => true,
               'status' => TCPConnections::STATUS_ESTABLISHED,
               'lingering' => 0,
               'sides' => 2,
            ],
            description: "Control: a non-closing upload's hold is released with the file still owed, and both requests pipelined behind it run: {$evidence}",
         );

         $answers = 'echo:/side#1echo:/side#2';
         [$wire, $EOF, $escaped] = $Drain($Select, $Client, static fn (string $wire): bool => str_ends_with($wire, $answers));
         $head = strstr($wire, "\r\n\r\n", true);
         $kept = [
            'escaped' => $escaped,
            'answer' => str_starts_with($wire, "HTTP/1.1 200 OK\r\n"),
            'closing' => $head !== false && str_contains("{$head}\r\n", "\r\nConnection: close\r\n"),
            'file' => $head !== false && substr($wire, strlen($head) + 4) === "{$payload}{$answers}",
            'EOF' => $EOF,
            'lingering' => $Connection->lingering,
            'status' => $Connection->status,
            'sides' => $Runs->sides,
         ];
         $evidence = json_encode([
            'state' => $kept,
            'bytes' => strlen($wire),
            'head' => $head === false ? null : $head,
            'tail' => substr($wire, -48),
         ]);

         yield assert(
            assertion: $kept === [
               'escaped' => null,
               'answer' => true,
               'closing' => false,
               'file' => true,
               'EOF' => false,
               'lingering' => 0,
               'status' => TCPConnections::STATUS_ESTABLISHED,
               'sides' => 2,
            ],
            description: "Control: the client reads the file, then both pipelined answers in order, and the connection stays open: {$evidence}",
         );

         // @@ C) The errored path: the route's boundary answers failed
         //    deferred work with a closing upload()
         yield from $Closing('Errored path', '/dfail', 41053);
      }
      finally {
         U1105Encoder::$Route = null;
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

         // ! Only what this case created: its payload, then its own folder —
         //   never recursively
         if ($folder !== null) {
            if (is_file("{$folder}/payload.bin")) {
               @unlink("{$folder}/payload.bin");
            }
            @rmdir($folder);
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
