<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections\tests\Bare;
use Bootgly\WPI\Connections\tests\Handmade;
use Bootgly\WPI\Connections\TLS;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Events;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Packages;
use Io\Poll\Context;


require_once BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Connections/tests/Bare.php';
require_once BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Connections/tests/Handmade.php';


/**
 * A server can leave the TLS session of a client waiting for the opposite of
 * what the loop reports, and the loop then spun until the client's timeout —
 * the worker of a server, when that one hosts the client:
 *
 * - it reads nothing and asks for key updates in return: the read waits for
 *   room in the socket, then reads on;
 * - it sends a message and a fatal alert at once, while output is owed, and
 *   takes what the kernel holds: OpenSSL 3.0 fails the next write without a
 *   warning, and the connection closes instead of waiting for a full socket;
 * - it begins a renegotiation (TLS 1.2) and stops there: the write waits for
 *   the server, not for a socket that is always writable, and goes on trying
 *   with each thing it sends;
 * - it sends a part of a key update while output is owed: the same, and the
 *   output leaves once the rest arrives. A protocol that reads nothing while it
 *   writes (HTTP/1.1) gets nothing then either: an answer that comes early waits
 *   until the output has left.
 *
 * On the client's own loop and on an adopted one. Nothing but the read of a
 * dispatch changes what is watched, and what the server sent stays where an event
 * reports it. Reads that the protocol stopped while a write waited stay so, the
 * try that is due goes with its wait, a loop that tells nothing of what it watches
 * gets the reads back, and one that refuses the socket closes the connection.
 */
return new Test(
   description: 'It should watch the socket for what the TLS session waits for, and spin on no server',
   skip: extension_loaded('openssl') === false || extension_loaded('sockets') === false,
   test: new Assertions(Case: function (): Generator {
      $Streams = [];
      /** @var array<int,Connection> $Connections */
      $Connections = [];
      $Results = [];

      $loops = ['own'];
      if (class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select') {
         $loops[] = 'adopted';
      }
      $loops[] = 'told';

      try {
         foreach ($loops as $loop) {
            $received = '';
            $connect = static function (Closure $Greet, array $options, int $size = 4_096) use ($loop, &$Streams, &$Connections, &$received): array {
               $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
               $Hosted = $Client->Connections;
               if ($loop === 'adopted') {
                  $Client->react(new Poll($Hosted));
               }
               else if ($loop === 'told') {
                  $Client->react(new class ($Hosted) extends Select {
                     public null|Closure $OnWait = null;
                     public int $refused = 0;
                     public function add ($Socket, int $flag, mixed $payload): bool
                     {
                        if ($flag === $this->refused) {
                           return false;
                        }
                        if ($flag === self::EVENT_WRITE && $this->OnWait !== null) {
                           ($this->OnWait)();
                        }

                        return parent::add($Socket, $flag, $payload);
                     }
                  });
               }
               $Client->on(Events::DataRead, static function ($Socket, $Connection, $Package) use (&$received): void {
                  $received .= $Package->input;
               });
               $Listener = stream_socket_server('tcp://127.0.0.1:0');
               $Socket = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), context: stream_context_create(['ssl' => $options + [
                  'verify_peer' => false,
                  'verify_peer_name' => false,
                  'allow_self_signed' => true,
               ]]));
               $Raw = stream_socket_accept($Listener, 2);
               array_push($Streams, $Listener, $Socket, $Raw);
               foreach ([$Socket, $Raw] as $Stream) {
                  stream_set_blocking($Stream, false);
                  stream_set_read_buffer($Stream, 0);
                  Handmade::shrink($Stream, $size);
               }
               $settled = 0;
               $Advance = static function () use ($Socket, &$settled): void {
                  if ($settled === 0) {
                     $settled = @stream_socket_enable_crypto($Socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
                  }
                  usleep(100);
               };
               $Peer = $Greet($Raw, $Advance);
               $deadline = hrtime(true) + 2_000_000_000;
               while ($settled === 0 && hrtime(true) < $deadline) {
                  $Advance();
               }
               if ($settled !== true) {
                  throw new RuntimeException('3.4: the handshake did not end.');
               }
               $Connection = new Connection($Socket, false, $Client);
               $Connection->encrypted = true;
               $Connections[] = $Connection;
               $Client->Event->add($Socket, $Client->Event::EVENT_READ, $Connection);

               return [$Connection, $Socket, $Raw, $Peer];
            };
            $deliver = static function (mixed $Raw, mixed $Socket, string $bytes): void {
               fwrite($Raw, $bytes);
               $deadline = hrtime(true) + 2_000_000_000;
               while (strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) < strlen($bytes)) {
                  if (hrtime(true) > $deadline) {
                     throw new RuntimeException('3.4: the records did not reach the client.');
                  }
                  usleep(100);
               }
            };
            // ! What the loop watches the socket for: to read, to write
            $watch = static function (Connection $Connection, int $id): array {
               $Loop = $Connection->Event;
               $class = $Loop instanceof Select ? Select::class : Poll::class;

               return [
                  isSet(new ReflectionProperty($class, 'reading')->getValue($Loop)[$id]),
                  isSet(new ReflectionProperty($class, 'writing')->getValue($Loop)[$id]),
               ];
            };
            // ! Run the loop: the share of that time it kept the CPU busy
            $run = static function (Connection $Connection, int $milliseconds): float {
               $Loop = $Connection->Event;
               $Loop->loop = true;
               $Loop->defer((int) hrtime(true) + $milliseconds * 1_000_000, static function () use ($Loop): void {
                  $Loop->loop = false;
               });
               $before = getrusage();
               $Loop->loop();
               $after = getrusage();
               $spent = 0;
               foreach (['ru_utime', 'ru_stime'] as $clock) {
                  $spent += ($after["{$clock}.tv_sec"] - $before["{$clock}.tv_sec"]) * 1_000_000 + $after["{$clock}.tv_usec"] - $before["{$clock}.tv_usec"];
               }

               return $spent / 1_000 / $milliseconds;
            };
            // ! Let the server take what the kernel holds, until something is so
            $drain = static function (Connection $Connection, mixed $Raw, Closure $Done) use ($run): bool {
               $deadline = hrtime(true) + 2_000_000_000;
               do {
                  while ((string) @fread($Raw, 1_048_576) !== '');
                  $run($Connection, 2);
               }
               while ($Done() === false && hrtime(true) < $deadline);

               return $Done();
            };
            $Greet = static function (mixed $Raw, Closure $Advance): Handmade {
               $Peer = new Handmade($Raw);
               $Peer->accept($Advance);

               return $Peer;
            };

            // @ The next record of a session that waits for room stays in the kernel, even when
            //   that room comes at once; and a read with a limit of its own only reads
            if ($loop === 'told') {
               [$Connection, $Socket, $Raw, $Peer] = $connect($Greet, []);
               Handmade::fill($Socket);
               $deliver($Raw, $Socket, $Peer->renew() . $Peer->renew() . $Peer->seal('behind'));
               $Connection->reading($Socket, null, 0.01);
               $Results[$loop]['timed'] = $watch($Connection, (int) $Socket);
               $Connection->Event->OnWait = static function () use ($Raw, $Socket): void {
                  $deadline = hrtime(true) + 2_000_000_000;
                  do {
                     while ((string) @fread($Raw, 1_048_576) !== '');
                     usleep(1_000);
                     $read = null;
                     $write = [$Socket];
                     $except = null;
                  }
                  while (@stream_select($read, $write, $except, 0) === 0 && hrtime(true) < $deadline);
               };
               $Connection->reading($Socket);
               $Connection->Event->OnWait = null;
               $Results[$loop]['queued'] = strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) > 0;
               // ! The writes that moved nothing are forgotten with one that does
               $TLS = new TLS;
               $Attempts = new ReflectionProperty(TLS::class, 'attempts');
               $Attempts->setValue($TLS, 40);
               new ReflectionProperty(Packages::class, 'TLS')->setValue($Connection, $TLS);
               $Connection->output = 'x';
               $Connection->writing($Socket);
               $Results[$loop]['cleared'] = [$Connection->output, $Attempts->getValue($TLS)];
               $Results[$loop]['read on'] = $drain($Connection, $Raw, static function () use (&$received): bool {
                  return $received === 'behind';
               });

               // ! A write that waits for the server, and that wait over
               $Loop = $Connection->Event;
               $cross = Closure::bind(function (int $status) use ($Socket): void {
                  $this->cross($Socket, $status);
               }, $Connection, Packages::class);
               $uncross = Closure::bind(fn (): bool => $this->uncross($Socket), $Connection, Packages::class);
               $cross(TLS::READ);
               $Loop->del($Socket, $Loop::EVENT_READ);
               $uncross();
               $Results[$loop]['stopped meanwhile'] = $watch($Connection, (int) $Socket);

               $Bare = new Bare($Loop);
               $Event = new ReflectionProperty(Connection::class, 'Event');
               $Event->setValue($Connection, $Bare);
               $cross(TLS::READ);
               $uncross();
               $Event->setValue($Connection, $Loop);
               $Results[$loop]['not told'] = $watch($Connection, (int) $Socket);
               $Results[$loop]['tries'] = [count($Bare->deadlines), $Bare->cancelled === array_keys($Bare->deadlines)];

               $Loop->refused = $Loop::EVENT_READ;
               $cross(TLS::READ);
               $Results[$loop]['refused'] = $Connection->status > Connection::STATUS_ESTABLISHED;
               $Connection->close();
               $Loop->refused = 0;
               [$Connection, $Socket] = $connect($Greet, []);
               $Loop = $Connection->Event;
               $Loop->refused = $Loop::EVENT_READ;
               $Results[$loop]['refused, back'] = [
                  Closure::bind(function () use ($Socket): bool {
                     $this->cross($Socket, TLS::WRITE);

                     return $this->uncross($Socket);
                  }, $Connection, Packages::class)(),
                  $Connection->status > Connection::STATUS_ESTABLISHED
               ];
               $Connection->close();
               $Loop->destroy();

               continue;
            }

            // @ A server that reads nothing and asks for key updates; output is queued meanwhile
            [$Connection, $Socket, $Raw, $Peer] = $connect($Greet, []);
            Handmade::fill($Socket);
            $deliver($Raw, $Socket, $Peer->renew() . $Peer->renew() . $Peer->seal('behind'));
            // ! A spin ends by itself once the full socket gets a little room: a short look
            $busy = $run($Connection, 60);
            $Results[$loop]['read: waits'] = [$busy < 0.5, $watch($Connection, (int) $Socket), $received];
            $Results[$loop]['read: goes on'] = [$drain($Connection, $Raw, static function () use (&$received): bool {
               return $received === 'behind';
            }), $watch($Connection, (int) $Socket)];
            $Connection->close();

            $received = '';
            [$Connection, $Socket, $Raw, $Peer] = $connect($Greet, []);
            Handmade::fill($Socket);
            $deliver($Raw, $Socket, $Peer->renew() . $Peer->renew() . $Peer->seal('behind'));
            $run($Connection, 5);
            $Connection->output = 'owed';
            $Connection->writing($Socket);
            $Connection->Event->add($Socket, $Connection->Event::EVENT_WRITE, $Connection);
            $busy = $run($Connection, 60);
            $Results[$loop]['read: waits, and output'] = [$busy < 0.5, $watch($Connection, (int) $Socket), $Connection->output];
            $Results[$loop]['read: goes on, and output'] = [$drain($Connection, $Raw, static function () use (&$received, $Connection): bool {
               return $received === 'behind' && $Connection->output === '';
            })];
            $Connection->close();

            // @ A message and a fatal alert at once, while output is owed
            $received = '';
            [$Connection, $Socket, $Raw, $Peer] = $connect($Greet, []);
            // ! Its owner ends it with the output: the read that meets the alert does not, the write does
            $Connection->draining = true;
            Handmade::fill($Socket);
            $Connection->output = str_repeat('x', 100_000);
            $Connection->Event->add($Socket, $Connection->Event::EVENT_WRITE, $Connection);
            $deliver($Raw, $Socket, $Peer->seal('last') . $Peer->seal("\x02\x50", 21));
            $run($Connection, 10);
            $alive = $Connection->status <= Connection::STATUS_ESTABLISHED;
            $Results[$loop]['write: ended'] = [$received, $alive, $drain($Connection, $Raw, static fn (): bool => $Connection->status > Connection::STATUS_ESTABLISHED)];
            $Connection->close();

            // @ A renegotiation the server begins, and leaves there
            $received = '';
            // ! A TLS 1.2 server by hand (RFC 5246, RFC 5288): RSA key exchange, AES-128-GCM
            $Start = static function (mixed $Raw, Closure $Advance): Closure {
               $receive = static function (int $count) use ($Raw, $Advance): string {
                  $deadline = hrtime(true) + 2_000_000_000;
                  $flight = '';
                  while ($count-- > 0) {
                     $record = '';
                     $length = 5;
                     while (strlen($record) < $length && hrtime(true) < $deadline) {
                        $Advance();
                        $record .= (string) fread($Raw, $length - strlen($record));
                        if (strlen($record) === 5) {
                           $length = 5 + unpack('n', $record, 3)[1];
                        }
                     }
                     $flight .= $count >= 0 && ord($record[0]) === 22 ? substr($record, 5) : '';
                  }

                  return $flight;
               };
               $expand = static function (string $secret, string $seed, int $length): string {
                  $block = $seed;
                  $bytes = '';
                  while (strlen($bytes) < $length) {
                     $block = hash_hmac('sha256', $block, $secret, true);
                     $bytes .= hash_hmac('sha256', "{$block}{$seed}", $secret, true);
                  }

                  return substr($bytes, 0, $length);
               };
               $frame = static fn (int $type, string $body): string => chr($type) . substr(pack('N', strlen($body)), 1) . $body;
               $key = '';
               $salt = '';
               $sequence = 0;
               $seal = static function (string $data, int $type = 23) use (&$key, &$salt, &$sequence): string {
                  $number = pack('J', $sequence++);
                  $sealed = openssl_encrypt($data, 'aes-128-gcm', $key, OPENSSL_RAW_DATA, "{$salt}{$number}", $tag, $number . pack('Cnn', $type, 0x0303, strlen($data)));

                  return pack('Cnn', $type, 0x0303, 24 + strlen($data)) . "{$number}{$sealed}{$tag}";
               };

               // @ ClientHello; ServerHello, Certificate, ServerHelloDone
               $transcript = $receive(1);
               $random = substr($transcript, 6, 32);
               $mine = random_bytes(32);
               openssl_x509_export((string) file_get_contents(BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem'), $PEM);
               $certificate = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $PEM));
               $entry = substr(pack('N', strlen($certificate)), 1) . $certificate;
               // ! `renegotiation_info`, empty: the client asks for it
               $flight = $frame(2, "\x03\x03{$mine}\x00\x00\x9c\x00\x00\x05\xff\x01\x00\x01\x00")
                  . $frame(11, substr(pack('N', strlen($entry)), 1) . $entry)
                  . $frame(14, '');
               fwrite($Raw, pack('Cnn', 22, 0x0303, strlen($flight)) . $flight);
               $transcript .= $flight;
               // @ ClientKeyExchange, ChangeCipherSpec, Finished; and ours
               $exchange = $receive(1);
               $transcript .= $exchange;
               openssl_private_decrypt(substr($exchange, 6), $secret, (string) file_get_contents(BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem'));
               $master = $expand((string) $secret, "master secret{$random}{$mine}", 48);
               $keys = $expand($master, "key expansion{$mine}{$random}", 40);
               $receive(1);
               $sealed = $receive(1);
               $transcript .= openssl_decrypt(substr($sealed, 8, -16), 'aes-128-gcm', substr($keys, 0, 16), OPENSSL_RAW_DATA, substr($keys, 32, 4) . substr($sealed, 0, 8), substr($sealed, -16), pack('J', 0) . pack('Cnn', 22, 0x0303, 16));
               $key = substr($keys, 16, 16);
               $salt = substr($keys, 36, 4);
               fwrite($Raw, "\x14\x03\x03\x00\x01\x01" . $seal($frame(20, $expand($master, 'server finished' . hash('sha256', $transcript, true), 12)), 22));

               return $seal;
            };
            [$Connection, $Socket, $Raw, $Seal] = $connect($Start, ['ciphers' => 'AES128-GCM-SHA256', 'security_level' => 0]);
            $deliver($Raw, $Socket, $Seal("\x00\x00\x00\x00", 22));
            $run($Connection, 10);
            $Connection->output = 'owed';
            $Connection->Event->add($Socket, $Connection->Event::EVENT_WRITE, $Connection);
            $busy = $run($Connection, 150);
            $Results[$loop]['write: waits'] = [$busy < 0.5, $watch($Connection, (int) $Socket), $Connection->output];
            // ! A message while the renegotiation is still open: the write is tried again
            $deliver($Raw, $Socket, $Seal('hello'));
            $busy = $run($Connection, 50);
            $Results[$loop]['write: still waits'] = [$busy < 0.5, $received, $watch($Connection, (int) $Socket), $Connection->output];
            $Connection->close();

            // @ A part of a key update while output is owed, then the rest and a message. A
            //   protocol reads meanwhile, or it reads only once its output has left
            // ! Or the server ends its half there: the rest never comes
            foreach (['both ways' => [true, false], 'one way' => [false, false], 'cut' => [false, true]] as $protocol => [$reads, $cut]) {
               $received = '';
               $early = null;
               [$Connection, $Socket, $Raw, $Peer] = $connect($Greet, [], 131_072);
               $Loop = $Connection->Event;
               $Connection->Client->on(Events::DataWrite, static function () use ($Loop, $Socket, $Connection, &$early, &$received): void {
                  $early = $received;
                  $Loop->del($Socket, $Loop::EVENT_WRITE);
                  $Loop->add($Socket, $Loop::EVENT_READ, $Connection);
               });
               if ($reads === false) {
                  $Loop->del($Socket, $Loop::EVENT_READ);
               }
               $Connection->output = str_repeat('x', 2_000_000);
               $Loop->add($Socket, $Loop::EVENT_WRITE, $Connection);
               $Connection->writing($Socket);
               [$head, $rest] = $Peer->halve();
               $deliver($Raw, $Socket, $head);
               $Connection->reading($Socket);
               $crossed = $drain($Connection, $Raw, static fn (): bool => $watch($Connection, (int) $Socket) === [true, false]);
               $busy = $run($Connection, 60);
               $Results[$loop]["{$protocol}: waits"] = [$crossed, $busy < 0.5, $Connection->output !== ''];
               if ($cut) {
                  stream_socket_shutdown($Raw, STREAM_SHUT_WR);
                  $deadline = hrtime(true) + 2_000_000_000;
                  while ($Connection->status <= Connection::STATUS_ESTABLISHED && hrtime(true) < $deadline) {
                     $run($Connection, 5);
                  }
                  $Results[$loop]["{$protocol}: ends"] = $Connection->status > Connection::STATUS_ESTABLISHED;
                  $Connection->close();

                  continue;
               }
               fwrite($Raw, $rest . $Peer->seal('hello'));
               $deadline = hrtime(true) + 2_000_000_000;
               do {
                  $run($Connection, 5);
               }
               while (($reads ? $received === '' : $watch($Connection, (int) $Socket) !== [false, true]) && hrtime(true) < $deadline);
               $Results[$loop]["{$protocol}: goes on"] = [$watch($Connection, (int) $Socket), $Connection->output !== '', $received];
               $Results[$loop]["{$protocol}: ends"] = [
                  $drain($Connection, $Raw, static function () use (&$received, $Connection): bool {
                     return $received === 'hello' && $Connection->output === '';
                  }),
                  $early
               ];
               $Connection->close();
            }
            $Connection->Event->destroy();
         }
      }
      finally {
         foreach ($Connections as $Connection) {
            $Connection->close();
         }
         foreach ($Streams as $Stream) {
            is_resource($Stream) && fclose($Stream);
         }
      }

      $expected = [
         'read: waits' => [true, [false, true], ''],
         'read: goes on' => [true, [true, false]],
         'read: waits, and output' => [true, [false, true], 'owed'],
         'read: goes on, and output' => [true],
         'write: ended' => ['last', true, true],
         'write: waits' => [true, [true, false], 'owed'],
         'write: still waits' => [true, 'hello', [true, false], 'owed'],
         'both ways: waits' => [true, true, true],
         'both ways: goes on' => [[true, true], true, 'hello'],
         'both ways: ends' => [true, 'hello'],
         'one way: waits' => [true, true, true],
         'one way: goes on' => [[false, true], true, ''],
         'one way: ends' => [true, ''],
         'cut: waits' => [true, true, true],
         'cut: ends' => true,
      ];
      $told = [
         'timed' => [true, false],
         'queued' => true,
         'cleared' => ['', 0],
         'read on' => true,
         'stopped meanwhile' => [false, false],
         'not told' => [true, false],
         'tries' => [function_exists('stream_socket_get_crypto_status') ? 0 : 1, true],
         'refused' => true,
         'refused, back' => [false, true],
      ];
      foreach ($loops as $loop) {
         foreach ($loop === 'told' ? $told : $expected as $case => $value) {
            yield new Assertion(description: "The connection waits for what its session does ({$loop} loop, {$case})")
               ->expect($Results[$loop][$case], Op::Identical, $value)
               ->assert();
         }
      }
   })
);
