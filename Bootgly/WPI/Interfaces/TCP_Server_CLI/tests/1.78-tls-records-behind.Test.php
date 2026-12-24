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
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Endpoint_Packages;
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Io\Poll\Context;


/**
 * OpenSSL hands over one TLS record per read. The records behind it are looked
 * for in the kernel queue (`Packages::pull()`), and what is found there decides:
 *
 * - a multiplexed protocol (`Resuming`: HTTP/2) takes the whole ones, 32 of
 *   them and 2,304 bytes in a read at most;
 * - any other keeps one per read and takes no look: nothing proves it drained;
 * - an empty queue proves the socket drained;
 * - a record that has not ended, the end of the stream and the FIN stay in the
 *   queue, for the read that finds them first;
 * - a record that fails ends the connection, and is noticed with no event;
 * - on both loops, a look that found nothing spares the next six of the worker,
 *   whatever their connection;
 * - `Poll` spares the re-arm of a socket proved drained, and still reads what
 *   arrives later;
 * - behind a record of 2,304 bytes or more no look is taken.
 *
 * The client's bytes pass through a relay, which decides how much of them has
 * arrived when the server reads. Reads are dispatched by hand, then by a loop.
 */
return new Test(
   description: 'TLS: a multiplexed protocol takes the whole records that wait behind the one read, and an empty queue proves its socket drained',
   skip: extension_loaded('openssl') === false,
   test: new Assertions(Case: function (): Generator {
      // ? BOOTGLY_REQUIRE_IO_POLL=1 must never fall back to Select silently
      $polling = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select';
      if ($polling === false && getenv('BOOTGLY_REQUIRE_IO_POLL') === '1') {
         yield new Assertion(description: 'Io\\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it')
            ->expect($polling, Op::Identical, true)
            ->assert();

         return;
      }

      // ! The state of the server this case replaces
      $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $Handler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $context = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $Statics = [];
      foreach (['Decoder', 'Decoders', 'Encoder', 'maxConnections', 'headroom', 'maxConnectionsPerIP', 'recycling'] as $static) {
         $Statics[$static] = TCP_Server_CLI::${$static};
      }
      $connections = Connections::$Connections;
      $segments = Display::$segments;
      $Sockets = [];
      $Accepted = [];
      $Results = [];

      try {
         Display::show(Display::NONE);
         Timer::del();
         $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
         $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
         openssl_x509_export(openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']), $certificate);
         openssl_pkey_export($Key, $key);
         $PEM = Temporaries::reserve('tcp-178-tls') . '/server.pem';
         file_put_contents($PEM, "{$certificate}{$key}");

         TCP_Server_CLI::$context = ['ssl' => ['local_cert' => $PEM, 'verify_peer' => false]];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];
         SAPI::$Handler = static fn (): string => 'A';

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         $Open = static fn (bool $poll): Poll|Select => $poll ? new Poll($Collection) : new Select($Collection);
         TCP_Server_CLI::$Event = $Open($polling);

         $Listener = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(TCP_Server_CLI::$context));
         $Relay = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         if ($Listener === false || $Relay === false) {
            throw new RuntimeException("Could not listen on the loopback: {$error}");
         }
         stream_set_blocking($Listener, false);
         $Sockets = [$Listener, $Relay];
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);

         // ! Messages of a fixed size: every read says how many of them it brought
         $Protocol = static fn (bool $multiplexed, int $size, bool $silent = false): Decoder => $multiplexed
            ? new class ($size, $silent) implements Decoder, Resuming {
               /** @var array<int> */
               public array $reads = [];
               private int $left = 0;
               private int $size;
               private bool $silent;
               public function __construct (int $size, bool $silent)
               {
                  $this->size = $size;
                  $this->silent = $silent;
               }
               public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
               {
                  // ? Taken, with nothing to answer: no write tells how the connection is
                  if ($this->silent) {
                     $this->reads[] = $size;
                     $Package->consumed = $size;

                     return States::Incomplete;
                  }
                  if ($this->left <= 0) {
                     $this->reads[] = $size;
                     $this->left = $size;
                  }
                  $this->left -= $this->size;
                  $Package->consumed = $this->size;

                  return States::Complete;
               }
               public function resume (): void
               {
               }
            }
            : new class ($size) implements Decoder {
               /** @var array<int> */
               public array $reads = [];
               private int $left = 0;
               private int $size;
               public function __construct (int $size)
               {
                  $this->size = $size;
               }
               public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
               {
                  if ($this->left <= 0) {
                     $this->reads[] = $size;
                     $this->left = $size;
                  }
                  $this->left -= $this->size;
                  $Package->consumed = $this->size;

                  return States::Complete;
               }
            };
         $Shed = Closure::bind(static function (int $lull): void {
            Packages::$lull = $lull;
         }, null, Packages::class);

         /**
          * One client behind the relay, its handshake done.
          *
          * @return array{Connection,resource,resource,resource,resource} The server's side, the client, and both ends of the relay
          */
         $Connect = static function (Decoder $Decoder, int $method = STREAM_CRYPTO_METHOD_TLS_CLIENT) use ($Listener, $Relay, $Collection, &$Sockets, &$Accepted): array {
            // ! No Nagle: the kernel would hold the second record for the acknowledgement of the first
            $Options = stream_context_create([
               'socket' => ['tcp_nodelay' => true],
               'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $Client = stream_socket_client('tcp://' . stream_socket_get_name($Relay, false), $code, $error, 2.0, STREAM_CLIENT_CONNECT, $Options);
            $Near = stream_socket_accept($Relay, 2.0);
            $Far = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), $code, $error, 2.0, STREAM_CLIENT_CONNECT, $Options);
            if ($Client === false || $Near === false || $Far === false) {
               throw new RuntimeException("Could not connect through the relay: {$error}");
            }
            foreach ([$Client, $Near, $Far] as $End) {
               stream_set_blocking($End, false);
               stream_set_read_buffer($End, 0);
               $Sockets[] = $End;
            }
            $before = Connections::$Connections;
            $deadline = microtime(true) + 2.0;
            do {
               $Collection->connect();
               $new = array_diff_key(Connections::$Connections, $before);
            }
            while ($new === [] && microtime(true) < $deadline);
            $Connection = reset($new);
            if ($Connection instanceof Connection === false) {
               throw new RuntimeException('The server accepted no connection.');
            }
            $Accepted[] = $Connection;
            $Socket = $Connection->Socket;

            $done = false;
            while (($done !== true || $Connection->handshaking) && microtime(true) < $deadline) {
               $done = $done === true ? true : @stream_socket_enable_crypto($Client, true, $method);
               fwrite($Far, (string) fread($Near, 65_536));
               $Connection->handshaking && $Connection->reading($Socket);
               fwrite($Near, (string) fread($Far, 65_536));
            }
            if ($done !== true || $Connection->encrypted === false) {
               throw new RuntimeException('The handshake did not end.');
            }
            Closure::bind(function () use ($Decoder): void {
               $this->Decoder = $Decoder;
            }, $Connection, Packages::class)();

            return [$Connection, $Socket, $Client, $Near, $Far];
         };
         // ! What the client wrote, still encrypted
         $Collect = static function (mixed $Near): string {
            $bytes = '';
            $deadline = microtime(true) + 1.0;
            usleep(2_000);
            while (($chunk = (string) fread($Near, 65_536)) !== '' && microtime(true) < $deadline) {
               $bytes .= $chunk;
               usleep(1_000);
            }

            return $bytes;
         };
         // ! Hand bytes to the server and wait until its kernel holds them
         $Deliver = static function (mixed $Far, mixed $Socket, string $bytes): void {
            $held = strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK));
            fwrite($Far, $bytes);
            $deadline = microtime(true) + 1.0;
            while (strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) < $held + strlen($bytes) && microtime(true) < $deadline) {
               usleep(200);
            }
         };
         $Records = static function (mixed $Client, mixed $Near, int $count, int $size) use ($Collect): string {
            for ($record = 0; $record < $count; $record++) {
               fwrite($Client, str_repeat('m', $size));
            }

            return $Collect($Near);
         };

         // @@ How much one read takes, by hand
         foreach (
            [
               // # 40 records of 40 bytes: 1 + 32, then the 7 left
               'multiplexed, 40 records of 40' => [true, 40, 40, 3, 0],
               // # 2,304 bytes: a record counts with its 17 bytes of tag and type
               'multiplexed, 40 records of 100' => [true, 40, 100, 3, 0],
               // # A record that alone passes the bound is read as before, and nothing joins it
               'multiplexed, 3 records of 4,000' => [true, 3, 4_000, 4, 0],
               // # What the first record brought counts: 50 messages in it, and room for 7 more
               'multiplexed, 1 record of 2,000 and 9 of 40' => [true, 9, 40, 3, 50],
               'one by one, 5 records of 40' => [false, 5, 40, 6, 0],
               // # An upload: no room for another, so nothing is looked for
               'multiplexed, 1 full record' => [true, 1, 16_384, 2, 0],
            ] as $case => [$multiplexed, $count, $size, $reads, $first]
         ) {
            $Decoder = $Protocol($multiplexed, $size);
            [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder);
            $Shed(0);
            $head = $first > 0 ? $Records($Client, $Near, 1, $first * $size) : '';
            $Deliver($Far, $Socket, $head . $Records($Client, $Near, $count, $size));
            $drained = [];
            for ($read = 0; $read < $reads; $read++) {
               $Shed(0);
               $Connection->reading($Socket);
               $drained[] = $Connection->drained;
            }
            $Results[$case] = ['messages' => [], 'drained' => $drained];
            foreach ($Decoder->reads as $bytes) {
               $Results[$case]['messages'][] = intdiv($bytes, $size);
            }
            $Connection->close();
         }

         // @@ One record of each length behind a message of 40 bytes: what the read brings
         $Lengths = [];
         foreach ([7, 8, 1_000, 4_000] as $size) {
            $Decoder = $Protocol(true, 40, true);
            [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder);
            $Shed(0);
            $Deliver($Far, $Socket, $Records($Client, $Near, 1, 40) . $Records($Client, $Near, 1, $size));
            $Connection->reading($Socket);
            $Lengths[$size] = $Decoder->reads;
            $Connection->close();
         }

         // @@ What waits behind a message, by hand: the read that brings the message
         $Behind = [];
         foreach (['multiplexed' => true, 'one by one' => false] as $protocol => $multiplexed) {
            foreach (['nothing', 'part of a header', 'part of a record', 'the end of the stream', 'the end of the stream, TLS 1.2', 'the FIN'] as $what) {
               $Decoder = $Protocol($multiplexed, 40);
               // # Up to TLS 1.2 an alert is told by its type, not by its length
               [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder, $what === 'the end of the stream, TLS 1.2'
                  ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                  : STREAM_CRYPTO_METHOD_TLS_CLIENT);
               $Shed(0);
               $first = $Records($Client, $Near, 1, 40);
               $rest = '';
               $second = '';
               if ($what === 'part of a header' || $what === 'part of a record') {
                  $cut = $what === 'part of a header' ? 3 : 30;
                  $second = $Records($Client, $Near, 1, 40);
                  $rest = substr($second, $cut);
                  $second = substr($second, 0, $cut);
               }
               else if ($what === 'the end of the stream' || $what === 'the end of the stream, TLS 1.2') {
                  @stream_socket_enable_crypto($Client, false);
                  $second = $Collect($Near);
               }
               $Deliver($Far, $Socket, "{$first}{$second}");
               if ($what === 'the FIN') {
                  stream_socket_shutdown($Far, STREAM_SHUT_WR);
                  usleep(5_000);
               }
               $warnings = 0;
               set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
                  $warnings += str_contains($message, 'string offset') ? 1 : 0;

                  return false;
               });
               try {
                  $Connection->reading($Socket);
               }
               finally {
                  restore_error_handler();
               }
               $Tell = Closure::bind(fn (): bool => $this->expired, $Connection, Packages::class);
               $queued = @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK);
               $state = [
                  'messages' => array_sum($Decoder->reads) / 40,
                  'warnings' => $warnings,
                  'drained' => $Connection->drained,
                  'left in the queue' => $queued === false ? false : strlen($queued) === strlen($second),
               ];
               // # And the next read finds it, as it would without the look
               $Connection->reading($Socket);
               $state['open after the next read'] = $Connection->status <= Connections::STATUS_ESTABLISHED;
               if ($rest !== '') {
                  $state['known as part of a record'] = $Tell();
                  $Deliver($Far, $Socket, $rest);
                  $Connection->reading($Socket);
                  $state['messages in the end'] = array_sum($Decoder->reads) / 40;
               }
               $Behind[$protocol][$what] = $state;
               $Connection->close();
            }
         }

         // @ A socket that PHP may buffer is not looked at
         $Decoder = $Protocol(true, 40);
         [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder);
         $Shed(0);
         Closure::bind(function (): void {
            $this->unbuffered = false;
         }, $Connection, Packages::class)();
         $Deliver($Far, $Socket, $Records($Client, $Near, 2, 40));
         $Connection->reading($Socket);
         $Connection->reading($Socket);
         $Buffered = [$Decoder->reads, $Connection->drained];
         $Connection->close();
         TCP_Server_CLI::$Event->destroy();

         // @@ The pause: one empty look, six reads without one, and the next look
         $Paused = [];
         foreach ($polling ? ['Poll' => true, 'Select' => false] : ['Select' => false] as $loop => $poll) {
            TCP_Server_CLI::$Event = $Open($poll);
            $Decoder = $Protocol(true, 40);
            [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder);
            $Shed(0);
            $Deliver($Far, $Socket, $Records($Client, $Near, 1, 40));
            $Connection->reading($Socket);
            $drained = [$Connection->drained];
            $Deliver($Far, $Socket, $Records($Client, $Near, 20, 40));
            for ($read = 0; $read < 7; $read++) {
               $Connection->reading($Socket);
               $drained[] = $Connection->drained;
            }
            $Deliver($Far, $Socket, $Records($Client, $Near, 3, 40));
            $Connection->reading($Socket);
            $drained[] = $Connection->drained;
            $Paused[$loop] = ['messages' => [], 'drained' => $drained];
            foreach ($Decoder->reads as $bytes) {
               $Paused[$loop]['messages'][] = intdiv($bytes, 40);
            }
            // # The pause is of the worker: one connection looks, another is spared
            $Neighbour = $Protocol(true, 40);
            [$Other, $Beside, $Peer, $Close, $Away] = $Connect($Neighbour);
            $Shed(0);
            $Deliver($Far, $Socket, $Records($Client, $Near, 1, 40));
            $Connection->reading($Socket);
            $Deliver($Away, $Beside, $Records($Peer, $Close, 3, 40));
            $Other->reading($Beside);
            $Paused[$loop]['another connection'] = [$Connection->drained, $Neighbour->reads, $Other->drained];
            $Other->close();
            $Connection->close();
            TCP_Server_CLI::$Event->destroy();
         }

         // @ `Poll` spares the re-arm of a drained socket, and a later record is an event of its own
         $Spared = null;
         if ($polling) {
            $Loop = $Open(true);
            TCP_Server_CLI::$Event = $Loop;
            $Decoder = $Protocol(true, 40);
            [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder);
            $Shed(0);
            $Deliver($Far, $Socket, $Records($Client, $Near, 1, 40));
            $Loop->add($Socket, $Loop::EVENT_READ, $Connection);
            $started = microtime(true);
            $sent = false;
            $Loop->repeat(0.005, static function () use ($Loop, $Decoder, $Shed, $Records, $Client, $Near, $Far, $started, &$sent): void {
               if ($sent === false && count($Decoder->reads) === 1) {
                  $sent = true;
                  $Shed(0);
                  fwrite($Far, $Records($Client, $Near, 1, 40));
               }
               if (count($Decoder->reads) === 2 || microtime(true) - $started > 2.0) {
                  $Loop->loop = false;
               }
            });
            $Loop->loop();
            $Spared = ['reads' => $Decoder->reads, 'exemptions' => $Loop->exemptions, 'rearms' => $Loop->rearms];
            $Connection->close();
            $Loop->destroy();
         }

         // @@ Dispatched by the loop, with a client that sends nothing more
         $Looped = [];
         foreach ($polling ? ['Poll' => true, 'Select' => false] : ['Select' => false] as $loop => $poll) {
            foreach (['200 records' => 200, 'a damaged record' => 3, 'a damaged record, no answer' => 3, 'the end of the stream' => 3] as $what => $count) {
               $Loop = $Open($poll);
               TCP_Server_CLI::$Event = $Loop;
               $Decoder = $Protocol(true, 40, $what === 'a damaged record, no answer');
               [$Connection, $Socket, $Client, $Near, $Far] = $Connect($Decoder);
               $Shed(0);
               $bytes = $Records($Client, $Near, $count, 40);
               if ($what === 'a damaged record' || $what === 'a damaged record, no answer') {
                  $last = strlen($bytes) - 1;
                  $bytes[$last] = chr(ord($bytes[$last]) ^ 1);
               }
               else if ($what === 'the end of the stream') {
                  @stream_socket_enable_crypto($Client, false);
                  $bytes .= $Collect($Near);
               }
               $Deliver($Far, $Socket, $bytes);
               $Loop->add($Socket, $Loop::EVENT_READ, $Connection);
               $started = microtime(true);
               $Loop->repeat(0.005, static function () use ($Loop, $Connection, $Decoder, $what, $started): void {
                  $ended = $what === '200 records'
                     ? array_sum($Decoder->reads) >= 8_000
                     : $Connection->status > Connections::STATUS_ESTABLISHED;
                  if ($ended || microtime(true) - $started > 2.0) {
                     $Loop->loop = false;
                  }
               });
               $Loop->loop();
               $Looped[$loop][$what] = [
                  'messages' => array_sum($Decoder->reads) / 40,
                  'reads' => count($Decoder->reads),
                  'open' => $Connection->status <= Connections::STATUS_ESTABLISHED,
               ];
               $Connection->close();
               $Loop->destroy();
            }
         }
      }
      finally {
         foreach ($Accepted as $Connection) {
            @$Connection->close();
         }
         foreach ($Sockets as $Socket) {
            is_resource($Socket) && @fclose($Socket);
         }
         isSet($Shed) && $Shed(0);
         Timer::del();
         Connections::$Connections = $connections;
         foreach ($Statics as $static => $value) {
            TCP_Server_CLI::${$static} = $value;
         }
         if ($context !== null) {
            TCP_Server_CLI::$context = $context;
         }
         if ($Event !== null) {
            TCP_Server_CLI::$Event = $Event;
         }
         if ($Handler !== null) {
            SAPI::$Handler = $Handler;
         }
         Display::show($segments);
      }

      yield new Assertion(description: 'a read of a multiplexed protocol takes 32 more records and holds 2,304 bytes at most, any other takes one and proves nothing')
         ->expect($Results, Op::Identical, [
            'multiplexed, 40 records of 40' => ['messages' => [33, 7], 'drained' => [false, false, false]],
            'multiplexed, 40 records of 100' => ['messages' => [21, 19], 'drained' => [false, false, false]],
            'multiplexed, 3 records of 4,000' => ['messages' => [1, 1, 1], 'drained' => [false, false, false, false]],
            'multiplexed, 1 record of 2,000 and 9 of 40' => ['messages' => [57, 2], 'drained' => [false, false, false]],
            'one by one, 5 records of 40' => ['messages' => [1, 1, 1, 1, 1], 'drained' => [false, false, false, false, false, false]],
            'multiplexed, 1 full record' => ['messages' => [1], 'drained' => [false, false]],
         ])
         ->assert();

      yield new Assertion(description: 'a short record and a middle one join the message before them whole; one too short for a frame waits, and so does one that passes the bound')
         ->expect($Lengths, Op::Identical, [7 => [40], 8 => [48], 1_000 => [1_040], 4_000 => [40]])
         ->assert();

      $found = static fn (bool $open, array $more = []): array => [
         'messages' => 1, 'warnings' => 0, 'drained' => false, 'left in the queue' => true, 'open after the next read' => $open, ...$more,
      ];
      $part = $found(true, ['known as part of a record' => true, 'messages in the end' => 2]);
      yield new Assertion(description: 'behind a message, part of a record, the end of the stream and the FIN stay in the queue for the next read, which deals with them')
         ->expect($Behind, Op::Identical, [
            'multiplexed' => [
               'nothing' => ['messages' => 1, 'warnings' => 0, 'drained' => true, 'left in the queue' => false, 'open after the next read' => true],
               'part of a header' => $part,
               'part of a record' => $part,
               'the end of the stream' => $found(false),
               'the end of the stream, TLS 1.2' => $found(false),
               'the FIN' => $found(false),
            ],
            'one by one' => [
               'nothing' => ['messages' => 1, 'warnings' => 0, 'drained' => false, 'left in the queue' => false, 'open after the next read' => true],
               'part of a header' => $part,
               'part of a record' => $part,
               'the end of the stream' => $found(false),
               'the end of the stream, TLS 1.2' => $found(false),
               'the FIN' => $found(false),
            ],
         ])
         ->assert();

      yield new Assertion(description: 'a socket with a read buffer in PHP is read one record at a time and never proved drained')
         ->expect($Buffered, Op::Identical, [[40, 40], false])
         ->assert();

      $paused = [
         'messages' => [1, 1, 1, 1, 1, 1, 1, 14, 3],
         'drained' => [true, false, false, false, false, false, false, false, false],
         'another connection' => [true, [40], false],
      ];
      yield new Assertion(description: 'an empty look spares the next six reads of the worker one, on both loops, and they prove nothing; a look that finds records spares none')
         ->expect($Paused, Op::Identical, $polling ? ['Poll' => $paused, 'Select' => $paused] : ['Select' => $paused])
         ->assert();

      yield new Assertion(description: 'Poll spares the re-arm of a multiplexed protocol whose socket proved drained, and still reads the record that comes later')
         ->expect($Spared, Op::Identical, $polling ? ['reads' => [40, 40], 'exemptions' => 2, 'rearms' => 0] : null)
         ->assert();

      $looped = [
         '200 records' => ['messages' => 200, 'reads' => 7, 'open' => true],
         'a damaged record' => ['messages' => 2, 'reads' => 1, 'open' => false],
         'a damaged record, no answer' => ['messages' => 2, 'reads' => 1, 'open' => false],
         'the end of the stream' => ['messages' => 3, 'reads' => 1, 'open' => false],
      ];
      yield new Assertion(description: 'a silent client has all it sent read by the loop, in few reads, and a connection that a record ended is closed with no event')
         ->expect($Looped, Op::Identical, $polling ? ['Poll' => $looped, 'Select' => $looped] : ['Select' => $looped])
         ->assert();
   })
);
