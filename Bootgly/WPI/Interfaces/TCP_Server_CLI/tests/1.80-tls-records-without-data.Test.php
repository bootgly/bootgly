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
 * Records that bring no data, which PHP's own client cannot send: the client
 * here speaks TLS 1.2 by hand (RSA key exchange, AES-128-CBC with HMAC-SHA1, whose
 * empty record is as long as one with data).
 *
 * - OpenSSL passes over an empty record and returns the one behind it, so the
 *   records `Packages::pull()` saw in the queue are out of step with what it
 *   reads: it stops there, and takes one record past what it saw at most;
 * - an empty record with nothing behind it reads as part of a record would, and
 *   the connection goes on;
 * - a fatal alert ends the session while an answer is still owed. OpenSSL 3.0
 *   fails the next write without a warning: the connection ends all the same,
 *   and does not wait on a socket that stays writable (`transmit()`).
 */
return new Test(
   description: 'TLS: a record without data puts nothing out of step, and a session that a fatal alert ended owes nothing more',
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
         $PEM = Temporaries::reserve('tcp-180-tls') . '/server.pem';
         file_put_contents($PEM, "{$certificate}{$key}");

         TCP_Server_CLI::$context = ['ssl' => ['local_cert' => $PEM, 'verify_peer' => false, 'ciphers' => 'AES128-SHA']];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];
         // # More than both kernels hold: an answer that is still owed
         SAPI::$Handler = static fn (): string => str_repeat('A', 6_291_456);

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         TCP_Server_CLI::$Event = $polling ? new Poll($Collection) : new Select($Collection);

         $Listener = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(TCP_Server_CLI::$context));
         if ($Listener === false) {
            throw new RuntimeException("Could not listen on the loopback: {$error}");
         }
         stream_set_blocking($Listener, false);
         $Sockets = [$Listener];
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);

         // ! A multiplexed protocol that takes what each read brings, and answers it or not
         $Protocol = static fn (bool $silent): Decoder => new class ($silent) implements Decoder, Resuming {
            /** @var array<int> */
            public array $reads = [];
            private bool $silent;
            public function __construct (bool $silent)
            {
               $this->silent = $silent;
            }
            public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
            {
               $this->reads[] = $size;
               $Package->consumed = $size;

               return $this->silent ? States::Incomplete : States::Complete;
            }
            public function resume (): void
            {
            }
         };
         $Shed = Closure::bind(static function (int $lull): void {
            Packages::$lull = $lull;
         }, null, Packages::class);
         // ! TLS 1.2 (RFC 5246): the pseudorandom function, and one sealed record (§6.2.3.2)
         $Expand = static function (string $secret, string $label, string $seed, int $length): string {
            $seed = "{$label}{$seed}";
            $block = $seed;
            $bytes = '';
            while (strlen($bytes) < $length) {
               $block = hash_hmac('sha256', $block, $secret, true);
               $bytes .= hash_hmac('sha256', "{$block}{$seed}", $secret, true);
            }

            return substr($bytes, 0, $length);
         };
         $Seal = static function (array &$state, string $data, int $type = 23): string {
            $data .= hash_hmac('sha1', pack('JCnn', $state['sequence']++, $type, 0x0303, strlen($data)) . $data, $state['MAC'], true);
            $padding = 15 - strlen($data) % 16;
            $data .= str_repeat(chr($padding), $padding + 1);
            $vector = random_bytes(16);
            $sealed = openssl_encrypt($data, 'aes-128-cbc', $state['key'], OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $vector);

            return pack('Cnn', $type, 0x0303, 16 + strlen($sealed)) . "{$vector}{$sealed}";
         };

         /**
          * One client, its handshake done.
          *
          * @return array{Connection,resource,resource,array{MAC:string,key:string,sequence:int}} The server's side, the client, and the keys it seals with
          */
         $Connect = static function (Decoder $Decoder) use ($Listener, $Collection, $certificate, $Expand, $Seal, &$Sockets, &$Accepted): array {
            $Client = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), $code, $error, 2.0, STREAM_CLIENT_CONNECT, stream_context_create(['socket' => ['tcp_nodelay' => true]]));
            if ($Client === false) {
               throw new RuntimeException("Could not connect: {$error}");
            }
            stream_set_blocking($Client, false);
            stream_set_read_buffer($Client, 0);
            $Sockets[] = $Client;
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
            $message = static fn (int $type, string $body): string => chr($type) . substr(pack('N', strlen($body)), 1) . $body;

            // @ ClientHello: RSA key exchange with AES-128-CBC and SHA-1, RSA-SHA256 signatures
            $random = random_bytes(32);
            $transcript = $message(1, "\x03\x03{$random}\x00\x00\x04\x00\x2f\x00\xff\x01\x00\x00\x08\x00\x0d\x00\x04\x00\x02\x04\x01");
            fwrite($Client, pack('Cnn', 22, 0x0301, strlen($transcript)) . $transcript);
            // @@ ServerHello, Certificate, ServerHelloDone
            $flight = '';
            $wire = '';
            while (str_ends_with($flight, "\x0e\x00\x00\x00") === false && microtime(true) < $deadline) {
               $Connection->handshaking && $Connection->reading($Socket);
               $wire .= (string) fread($Client, 65_536);
               while (strlen($wire) >= 5 && strlen($wire) >= 5 + ($size = unpack('n', $wire, 3)[1])) {
                  $flight .= substr($wire, 5, $size);
                  $wire = substr($wire, 5 + $size);
               }
               usleep(200);
            }
            $transcript .= $flight;
            // @ ClientKeyExchange, ChangeCipherSpec, Finished
            $peer = substr($flight, 6, 32);
            $secret = "\x03\x03" . random_bytes(46);
            openssl_public_encrypt($secret, $exchange, $certificate);
            $master = $Expand($secret, 'master secret', "{$random}{$peer}", 48);
            $keys = $Expand($master, 'key expansion', "{$peer}{$random}", 72);
            $state = ['MAC' => substr($keys, 0, 20), 'key' => substr($keys, 40, 16), 'sequence' => 0];
            $exchange = $message(16, pack('n', strlen($exchange)) . $exchange);
            $transcript .= $exchange;
            $finished = $message(20, $Expand($master, 'client finished', hash('sha256', $transcript, true), 12));
            fwrite($Client, pack('Cnn', 22, 0x0303, strlen($exchange)) . "{$exchange}\x14\x03\x03\x00\x01\x01" . $Seal($state, $finished, 22));
            while ($Connection->handshaking && microtime(true) < $deadline) {
               $Connection->reading($Socket);
               usleep(200);
            }
            if ($Connection->handshaking || $Connection->encrypted === false) {
               throw new RuntimeException('The handshake did not end.');
            }
            Closure::bind(function () use ($Decoder): void {
               $this->Decoder = $Decoder;
            }, $Connection, Packages::class)();

            return [$Connection, $Socket, $Client, $state];
         };
         // ! Hand bytes to the server and wait until its kernel holds them
         $Deliver = static function (mixed $Client, mixed $Socket, string $bytes): void {
            fwrite($Client, $bytes);
            $deadline = microtime(true) + 1.0;
            while (strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) < strlen($bytes)) {
               if (microtime(true) > $deadline) {
                  throw new RuntimeException('The bytes did not reach the server.');
               }
               usleep(200);
            }
         };
         $Torn = static fn (Connection $Connection): bool => Closure::bind(fn (): bool => $this->expired, $Connection, Packages::class)();

         // @ An empty record between two messages, then one that is too long to join
         $Decoder = $Protocol(true);
         [$Connection, $Socket, $Client, $state] = $Connect($Decoder);
         $Shed(0);
         $message = str_repeat('m', 40);
         $Deliver($Client, $Socket, $Seal($state, $message) . $Seal($state, '') . $Seal($state, $message));
         $Connection->reading($Socket);
         $Results['between two messages'] = [$Decoder->reads, $Torn($Connection)];
         $Decoder->reads = [];
         $Shed(0);
         $Deliver($Client, $Socket, $Seal($state, $message) . $Seal($state, '') . $Seal($state, $message) . $Seal($state, str_repeat('m', 4_000)));
         $Connection->reading($Socket);
         $Connection->reading($Socket);
         $Results['and a long one'] = [$Decoder->reads, $Torn($Connection)];

         // @ An empty record with nothing behind it, then a message
         $Decoder->reads = [];
         $Shed(0);
         $Deliver($Client, $Socket, $Seal($state, $message) . $Seal($state, ''));
         $Connection->reading($Socket);
         $marked = $Torn($Connection) && Closure::bind(static fn (): bool => isSet(Packages::$Torn[$Connection]), null, Packages::class)();
         $Deliver($Client, $Socket, $Seal($state, $message));
         $Connection->reading($Socket);
         $Results['at the end'] = [$Decoder->reads, $marked, $Torn($Connection) || Closure::bind(static fn (): bool => isSet(Packages::$Torn[$Connection]), null, Packages::class)(), $Connection->status <= Connections::STATUS_ESTABLISHED];
         $Connection->close();

         // @ A fatal alert while an answer is owed, and a client that then takes all the kernel holds
         $Decoder = $Protocol(false);
         [$Connection, $Socket, $Client, $state] = $Connect($Decoder);
         $Deliver($Client, $Socket, $Seal($state, $message));
         $Connection->reading($Socket);
         $owed = Closure::bind(fn (): bool => $this->pendingBuffer !== '', $Connection, Packages::class)();
         $Deliver($Client, $Socket, $Seal($state, "\x02\x50", 21));
         $Connection->reading($Socket);
         // # Before PHP 8.6 no single write tells it: it takes `TLS::ATTEMPTS` of them in a row
         $deadline = microtime(true) + 2.0;
         while ($Connection->status <= Connections::STATUS_ESTABLISHED && microtime(true) < $deadline) {
            while ((string) fread($Client, 1_048_576) !== '') {
               usleep(100);
            }
            $Connection->writing($Socket);
            usleep(1_000);
         }
         $Alerted = [$owed, $Connection->status > Connections::STATUS_ESTABLISHED];
         TCP_Server_CLI::$Event->destroy();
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

      yield new Assertion(description: 'an empty record lets the message behind it join and ends the look, and reads as part of a record when nothing follows')
         ->expect($Results, Op::Identical, [
            'between two messages' => [[80], false],
            'and a long one' => [[80, 4_000], false],
            'at the end' => [[40, 40], true, false, true],
         ])
         ->assert();

      yield new Assertion(description: 'a connection whose session a fatal alert ended closes, though an answer was owed and the socket takes more')
         ->expect($Alerted, Op::Identical, [true, true])
         ->assert();
   })
);
