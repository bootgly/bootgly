<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Connections as Owner;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Endpoint_Packages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection as Client_Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection as Server_Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\SSE;
use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Session as Client_Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session as Server_Session;
use Io\Poll\Context;


/**
 * On TLS, `feof()` moves a record that has just arrived from the kernel queue
 * into OpenSSL, where no `Io\Poll` wait reports it: its connection then waits
 * for the next bytes of its peer (TCP-96). Whoever asks a TLS peer for its end
 * must leave the record where the event loop sees it.
 *
 * - The reads of both transports ask after a read that returned nothing. The
 *   record lands exactly between the two: the read flags `$expired`, and the
 *   doubles deliver it from a hook of that property.
 * - The supervisors of a WebSocket and of an event stream ask from a timer, at
 *   any moment.
 *
 * The end itself is still met, by the loop: a `close_notify`, a FIN with none
 * and a reset. It runs on `Poll`, and on `Select` where PHP has no `Io\Poll`.
 */
return new Test(
   description: 'TLS: asking a peer for its end leaves the record that has just arrived where the event loop reports it',
   skip: extension_loaded('openssl') === false,
   test: new Assertions(Case: function (): Generator {
      if (class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') === '1') {
         throw new RuntimeException('BOOTGLY_REQUIRE_IO_POLL=1, and this PHP has no Io\Poll');
      }

      $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $context = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $Decoder = TCP_Server_CLI::$Decoder;
      $Decoders = TCP_Server_CLI::$Decoders;
      $idle = TCP_Server_CLI::$connectionIdleTimeout;
      $segments = Display::$segments;
      // ! With no loop timer the supervisors arm a real alarm
      $Handler = pcntl_signal_get_handler(SIGALRM);
      $alarm = pcntl_alarm(0);
      pcntl_signal(SIGALRM, static function (): void {});
      $Sockets = [];
      $Kept = [];

      $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
      openssl_x509_export(openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']), $certificate);
      openssl_pkey_export($Key, $key);
      $PEM = Temporaries::reserve('wpi-tls-end') . '/server.pem';
      file_put_contents($PEM, "{$certificate}{$key}");

      /** @return array{resource,resource} The two ends of a TLS connection: server, client. */
      $Open = static function () use (&$Sockets, $PEM): array {
         // ! No Nagle on either end: it holds a second record back for about 40 ms
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create([
               'socket' => ['tcp_nodelay' => true],
               'ssl' => ['local_cert' => $PEM, 'verify_peer' => false],
            ])
         );
         $Client = stream_socket_client(
            'tcp://' . stream_socket_get_name($Listener, false), $code, $message, 5, STREAM_CLIENT_CONNECT,
            stream_context_create([
               'socket' => ['tcp_nodelay' => true],
               'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ])
         );
         $Server = stream_socket_accept($Listener, 5);
         fclose($Listener);
         $Ends = [[$Server, STREAM_CRYPTO_METHOD_TLS_SERVER], [$Client, STREAM_CRYPTO_METHOD_TLS_CLIENT]];
         foreach ($Ends as [$End]) {
            stream_set_blocking($End, false);
            stream_set_read_buffer($End, 0);
            $Sockets[] = $End;
         }
         $done = [false, false];
         $deadline = microtime(true) + 5;
         while ($done !== [true, true] && microtime(true) < $deadline) {
            foreach ($Ends as $side => [$End, $method]) {
               $done[$side] = $done[$side] ?: stream_socket_enable_crypto($End, true, $method) === true;
            }
         }
         if ($done !== [true, true]) {
            throw new RuntimeException('The TLS handshake did not complete.');
         }
         // @@ The session tickets of TLS 1.3 reach the client after the handshake
         do {
            $read = [$Client];
            $none = null;
            $ready = stream_select($read, $none, $none, 0, 20_000);
            $ready && fread($Client, 65_536);
         } while ($ready);

         return [$Server, $Client];
      };
      /** A record leaves `$Far`, and is in the kernel queue of `$Near` when this returns. */
      $Send = static function ($Far, $Near, string $record = 'record'): void {
         fwrite($Far, $record);
         $deadline = microtime(true) + 2;
         while (@stream_socket_recvfrom($Near, 1, STREAM_PEEK) === false && microtime(true) < $deadline) {
            usleep(200);
         }
      };
      $Holds = static fn ($Near): bool => (string) @stream_socket_recvfrom($Near, 1, STREAM_PEEK) !== '';

      // ! A protocol whose request never ends: it records what reaches it
      $Protocol = new class implements Decoder {
         public string $input = '';

         public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
         {
            $this->input = $buffer;
            $Package->consumed = 0;

            return States::Incomplete;
         }
      };
      /** @param null|Closure $OnEmpty Runs once, right after a read that returned nothing. */
      $Serve = static function ($Socket, null|Closure $OnEmpty = null) use (&$Kept): Server_Connection {
         $Connection = new class ($Socket, '127.0.0.1', 1, 0, false) extends Server_Connection {
            public null|Closure $OnEmpty = null;
            public bool $closed = false;
            public bool $expired {
               get => parent::$expired::get();
               set (bool $value) {
                  parent::$expired::set($value);
                  $OnEmpty = $this->OnEmpty;
                  if ($value && $OnEmpty !== null) {
                     $this->OnEmpty = null;
                     $OnEmpty();
                  }
               }
            }

            public function writing (&$Socket, null|int $length = null, string $buffer = ''): bool
            {
               return true;
            }

            public function close (): true
            {
               $this->closed = true;
               $this->status = Connections::STATUS_CLOSED;
               TCP_Server_CLI::$Event->del($this->Socket, TCP_Server_CLI::$Event::EVENT_READ);

               return true;
            }
         };
         $Connection->encrypted = true;
         $Connection->OnEmpty = $OnEmpty;
         $Kept[] = $Connection;

         return $Connection;
      };
      $Dial = static function ($Socket, null|Closure $OnEmpty = null) use (&$Kept): Client_Connection {
         $Connection = new class ($Socket) extends Client_Connection {
            public null|Closure $OnEmpty = null;
            public bool $closed = false;
            public bool $expired {
               set (bool $value) {
                  $this->expired = $value;
                  $OnEmpty = $this->OnEmpty;
                  if ($value && $OnEmpty !== null) {
                     $this->OnEmpty = null;
                     $OnEmpty();
                  }
               }
            }

            public function close (): true
            {
               $this->closed = true;
               TCP_Server_CLI::$Event->del($this->Socket, TCP_Server_CLI::$Event::EVENT_READ);

               return true;
            }
         };
         $Connection->encrypted = true;
         $Connection->OnEmpty = $OnEmpty;
         $Kept[] = $Connection;

         return $Connection;
      };

      try {
         Display::show(Display::NONE);
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = $Protocol;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $Collection = new class implements Owner {
            public function connect (): bool { return true; }
         };
         /** Run a loop over one connection until `$Done` answers true, or for 1 s. */
         $Watch = static function (object $Connection, Closure $Done) use ($Collection): bool {
            $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
               ? new Poll($Collection)
               : new Select($Collection);
            TCP_Server_CLI::$Event = $Loop;
            $Loop->add($Connection->Socket, $Loop::EVENT_READ, $Connection);
            $deadline = microtime(true) + 1;
            $Loop->repeat(0.005, static function () use ($Loop, $Done, $deadline): void {
               if ($Done() || microtime(true) >= $deadline) {
                  $Loop->destroy();
               }
            });
            $Loop->loop();

            return $Done();
         };

         // @@ A record that lands behind an empty read
         $Read = [];
         // # Server
         [$Near, $Far] = $Open();
         $Connection = $Serve($Near, static fn () => $Send($Far, $Near));
         TCP_Server_CLI::$Event = new Select($Collection);
         $Connection->reading($Near);
         $Read['server'] = [
            'left open' => $Connection->closed === false,
            'delivered behind the read' => $Connection->OnEmpty === null,
            'still in the kernel queue' => $Holds($Near),
            'served by the loop' => $Watch($Connection, static fn (): bool => $Protocol->input === 'record'),
         ];
         // # Server, the second question of the same read
         [$Near, $Far] = $Open();
         $Connection = $Serve($Near);
         $Send($Far, $Near);
         $Connection->fail($Near, 'read');
         $Read['server, fail()'] = ['left open' => $Connection->closed === false, 'still in the kernel queue' => $Holds($Near)];
         // # Server, an answer still owed: a live peer goes on being read
         [$Near, $Far] = $Open();
         $Connection = $Serve($Near);
         new ReflectionProperty(Packages::class, 'pendingBuffer')->setValue($Connection, 'owed');
         TCP_Server_CLI::$Event = new Select($Collection);
         TCP_Server_CLI::$Event->add($Near, Select::EVENT_READ, $Connection);
         $Connection->reading($Near);
         $Read['server, output owed'] = [
            'left open' => $Connection->closed === false,
            'still watched' => isSet(new ReflectionProperty(Select::class, 'reads')->getValue(TCP_Server_CLI::$Event)[(int) $Near]),
         ];
         // # Server, a record behind the bytes of a download
         [$Near, $Far] = $Open();
         $Connection = $Serve($Near);
         $Send($Far, $Near, 'file');
         fwrite($Far, 'record');
         usleep(5_000);
         $File = fopen('php://memory', 'r+');
         $stored = $Connection->download($Near, $File, 65_536, 4);
         $Read['server, download()'] = ['stored' => $stored, 'still in the kernel queue' => $Holds($Near)];
         // # Client
         [$Far, $Near] = $Open();
         $Connection = $Dial($Near, static fn () => $Send($Far, $Near));
         $Connection->reading($Near);
         $Read['client'] = [
            'left open' => $Connection->closed === false,
            'delivered behind the read' => $Connection->OnEmpty === null,
            'still in the kernel queue' => $Holds($Near),
            'served by the loop' => $Watch($Connection, static fn (): bool => $Connection->input === 'record'),
         ];

         // @@ A record that lands before a supervisor's turn
         TCP_Server_CLI::$Event = new Select($Collection);
         $Supervised = [];
         // # The WebSocket server
         [$Near, $Far] = $Open();
         $Session = new Server_Session($Serve($Near));
         $Send($Far, $Near);
         $Session->supervise();
         $Supervised['WebSocket server'] = [$Holds($Near), $Session->disconnected];
         // ! No bytes before this end: nothing but the supervisor can tell it here
         [$Near, $Far] = $Open();
         $Session = new Server_Session($Serve($Near));
         stream_socket_shutdown($Far, STREAM_SHUT_WR);
         usleep(2_000);
         $Session->supervise();
         $Supervised['WebSocket server, an ended peer'] = $Session->disconnected;
         // # The WebSocket client
         [$Far, $Near] = $Open();
         $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
         $Client->configure(new WS_Client_CLI\Configs(host: '127.0.0.1', port: 1, heartbeatInterval: 30, compression: false));
         $Client->reset();
         $Session = new Client_Session($Dial($Near), 'test-key', $Client);
         $Send($Far, $Near);
         $Session->supervise();
         $Supervised['WebSocket client'] = [$Holds($Near), $Session->disconnected];
         [$Far, $Near] = $Open();
         $Client->reset();
         $Session = new Client_Session($Dial($Near), 'test-key', $Client);
         stream_socket_shutdown($Far, STREAM_SHUT_WR);
         usleep(2_000);
         $Session->supervise();
         $Supervised['WebSocket client, an ended peer'] = $Session->disconnected;
         // # An event stream
         [$Near, $Far] = $Open();
         $SSE = new SSE(new Response);
         $SSE->heartbeat = 0;
         $SSE->bind($Serve($Near), null);
         $SSE->open(static function (): void {});
         $Send($Far, $Near);
         $SSE->supervise();
         $Supervised['event stream'] = [$Holds($Near), $SSE->closed];
         $SSE->close();

         // @@ An end right behind the last record, with no FIN: no event tells it again
         $Behind = [];
         foreach ([
            'close_notify' => static fn ($Far) => stream_socket_enable_crypto($Far, false),
            'nothing' => static fn ($Far) => null,
         ] as $how => $End) {
            [$Far, $Near] = $Open();
            $Connection = $Dial($Near);
            $Send($Far, $Near);
            $End($Far);
            usleep(2_000);
            $Connection->reading($Near);
            $Behind[$how] = [$Connection->input, $Connection->peerEOF, $Connection->closed];
         }

         // @@ What the read hook of a client meets: the connection still open, whatever came behind the record
         $Hooked = [];
         foreach (['a record' => $Send, 'an end' => null] as $what => $Next) {
            [$Far, $Near] = $Open();
            $Connection = $Dial($Near);
            $seen = [];
            $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
            $Client->onDataRead = static function () use ($Connection, $Next, $Far, $Near, &$seen): void {
               $seen[] = [$Connection->input, $Connection->closed];
               $Next !== null && $Next($Far, $Near);
            };
            $Connection->Client = $Client;
            $Send($Far, $Near);
            if ($Next === null) {
               stream_socket_enable_crypto($Far, false);
               usleep(2_000);
            }
            $Connection->reading($Near);
            $Hooked[$what] = ['seen' => $seen, 'closed after it' => $Connection->closed, 'still in the kernel queue' => $Holds($Near)];
         }

         // @@ A WebSocket client that owes output when the server closes and ends in one go
         [$Far, $Near] = $Open();
         $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
         $Client->configure(new WS_Client_CLI\Configs(host: '127.0.0.1', port: 1, compression: false));
         $Client->reset();
         new ReflectionMethod($Client, 'wire')->invoke($Client);
         $Connection = $Dial($Near);
         $Connection->Client = $Client;
         $Session = new Client_Session($Connection, 'test-key', $Client);
         $Session->established = true;
         $Client->Session = $Session;
         $Connection->output = 'owed';
         $Send($Far, $Near, "\x88\x02\x03\xe8");
         stream_socket_enable_crypto($Far, false);
         usleep(2_000);
         $Connection->reading($Near);
         $Drained = [
            'left open' => $Connection->closed === false,
            'a deadline bounds it' => $Session->closeTimer !== 0,
            // ! The close frame of a client: 2 bytes, a mask of 4 and the code
            'owed' => [substr($Connection->output, 0, 5), strlen($Connection->output)],
         ];
         // ! The write that ends the output
         ($Client->onDataWrite)($Near, $Connection);
         $Drained['closed once it is written'] = $Connection->closed && $Session->disconnected;

         // @@ The end of the peer, right behind an empty read
         $Ends = [];
         foreach ([
            'close_notify' => static fn ($Far) => stream_socket_enable_crypto($Far, false),
            'FIN alone' => static fn ($Far) => stream_socket_shutdown($Far, STREAM_SHUT_WR),
            // ! Closed with bytes it never read
            'reset' => static fn ($Far) => fclose($Far),
         ] as $how => $End) {
            foreach (['server' => $Serve, 'client' => $Dial] as $side => $Make) {
               [$Near, $Far] = $side === 'server' ? $Open() : array_reverse($Open());
               $how === 'reset' && fwrite($Near, 'unread');
               $Connection = $Make($Near, static function () use ($End, $Far): void {
                  $End($Far);
                  usleep(2_000);
               });
               TCP_Server_CLI::$Event = new Select($Collection);
               $Connection->reading($Near);
               $Ends[$how][$side] = $Connection->OnEmpty === null
                  && ($Connection->closed || $Watch($Connection, static fn (): bool => $Connection->closed));
            }
         }
      }
      finally {
         Timer::del();
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $Handler === false ? SIG_DFL : $Handler);
         $alarm > 0 && pcntl_alarm($alarm);
         Display::show($segments);
         TCP_Server_CLI::$Decoder = $Decoder;
         TCP_Server_CLI::$Decoders = $Decoders;
         TCP_Server_CLI::$connectionIdleTimeout = $idle;
         if ($context !== null) {
            TCP_Server_CLI::$context = $context;
         }
         if ($Event !== null) {
            TCP_Server_CLI::$Event = $Event;
         }
         foreach ($Sockets as $Socket) {
            is_resource($Socket) && fclose($Socket);
         }
      }

      yield new Assertion(description: 'a record that lands between an empty read and the question stays in the kernel queue, and the loop delivers it')
         ->expect($Read, Op::Identical, [
            'server' => ['left open' => true, 'delivered behind the read' => true, 'still in the kernel queue' => true, 'served by the loop' => true],
            'server, fail()' => ['left open' => true, 'still in the kernel queue' => true],
            'server, output owed' => ['left open' => true, 'still watched' => true],
            'server, download()' => ['stored' => 4, 'still in the kernel queue' => true],
            'client' => ['left open' => true, 'delivered behind the read' => true, 'still in the kernel queue' => true, 'served by the loop' => true],
         ])
         ->assert();

      yield new Assertion(description: 'a supervisor leaves the record in the kernel queue and its peer connected, and tells a peer that ended')
         ->expect($Supervised, Op::Identical, [
            'WebSocket server' => [true, false],
            'WebSocket server, an ended peer' => true,
            'WebSocket client' => [true, false],
            'WebSocket client, an ended peer' => true,
            'event stream' => [true, false],
         ])
         ->assert();

      yield new Assertion(description: 'the client closes on an end that came with the last record, once the record is delivered')
         ->expect($Behind, Op::Identical, ['close_notify' => ['record', true, true], 'nothing' => ['record', false, false]])
         ->assert();

      yield new Assertion(description: 'the hook gets the record on an open connection, and a record that lands meanwhile stays in the kernel queue')
         ->expect($Hooked, Op::Identical, [
            'a record' => ['seen' => [['record', false]], 'closed after it' => false, 'still in the kernel queue' => true],
            'an end' => ['seen' => [['record', false]], 'closed after it' => true, 'still in the kernel queue' => false],
         ])
         ->assert();

      yield new Assertion(description: 'a WebSocket client writes what it owes, its close frame included, before that end closes it')
         ->expect($Drained, Op::Identical, [
            'left open' => true,
            'a deadline bounds it' => true,
            'owed' => ["owed\x88", 12],
            'closed once it is written' => true,
         ])
         ->assert();

      yield new Assertion(description: 'an end that arrives behind an empty read still closes the connection')
         ->expect($Ends, Op::Identical, [
            'close_notify' => ['server' => true, 'client' => true],
            'FIN alone' => ['server' => true, 'client' => true],
            'reset' => ['server' => true, 'client' => true],
         ])
         ->assert();
   })
);
