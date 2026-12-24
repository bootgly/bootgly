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
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Connections\tests\Bare;
use Bootgly\WPI\Connections\tests\Handmade;
use Bootgly\WPI\Connections\TLS;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Endpoint_Packages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages\Transfer;
use Io\Poll\Context;


require_once BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Connections/tests/Bare.php';
require_once BOOTGLY_ROOT_DIR . 'Bootgly/WPI/Connections/tests/Handmade.php';


/**
 * A TLS 1.3 client that stops reading and asks for key updates in return leaves
 * the server's session unable to read on: the answers do not fit in the full
 * socket, and the records behind them stay in the kernel queue, which reports
 * the connection on every pass. The worker spun on it for as long as the client
 * liked, up to the idle timeout.
 *
 * - The connection waits for room in the socket, not for bytes; it owes no
 *   output for that, so it still counts as an idle one. With room, it reads on;
 * - the same while a close waits for owed output, whose reads are discarded;
 * - an answer written meanwhile keeps the wait, whichever of them ends first;
 * - bytes held for the decoder are still decoded;
 * - the next record stays in the kernel, where an event reports it, and a client
 *   that ended its half is not watched for reads again.
 *
 * The opposite wait is as endless: a client that sends a part of a key update
 * while an answer is on its way leaves the write waiting for the rest, on a
 * socket that has room.
 *
 * - The connection waits for bytes, and then writes on. Its output is still owed:
 *   the write deadline counts;
 * - one that took no more reads, as its close was pending, takes none after it;
 * - a client that ends its half sends no rest: the connection ends;
 * - before PHP 8.6 the wait is a guess, and a write is tried again by itself. The
 *   try that is due goes with its wait;
 * - a loop that tells nothing of what it watches gets the reads back, and one that
 *   refuses the socket closes the connection.
 */
return new Test(
   description: 'TLS: a session that waits for the opposite of what was tried is watched for that, and spins no worker',
   skip: extension_loaded('openssl') === false || extension_loaded('sockets') === false,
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
      foreach (['Decoder', 'Decoders', 'Encoder', 'maxConnections', 'headroom', 'maxConnectionsPerIP', 'recycling', 'maxWriteWallTime'] as $static) {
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
         TCP_Server_CLI::$context = ['ssl' => [
            'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
            'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
            'verify_peer' => false,
         ]];
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Decoders = [];
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         TCP_Server_CLI::$recycling = false;
         Connections::$Connections = [];
         $received = '';
         SAPI::$Handler = static function (string $input) use (&$received): string {
            $received .= $input;

            return '';
         };

         $Server = new TCP_Server_CLI(Mode: Modes::Test);
         $Collection = new Connections($Server);
         // ! What the loop is told: `OnAdd` runs before a socket is watched, and may refuse it
         $Loop = $polling
            ? new class ($Collection) extends Poll {
               public null|Closure $OnAdd = null;
               public function add ($Socket, int $flag, mixed $payload): bool
               {
                  if ($this->OnAdd !== null && ($this->OnAdd)($flag) === false) {
                     return false;
                  }

                  return parent::add($Socket, $flag, $payload);
               }
            }
            : new class ($Collection) extends Select {
               public null|Closure $OnAdd = null;
               public function add ($Socket, int $flag, mixed $payload): bool
               {
                  if ($this->OnAdd !== null && ($this->OnAdd)($flag) === false) {
                     return false;
                  }

                  return parent::add($Socket, $flag, $payload);
               }
            };
         TCP_Server_CLI::$Event = $Loop;
         $Listener = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(TCP_Server_CLI::$context));
         stream_set_blocking($Listener, false);
         Handmade::shrink($Listener);
         $Sockets[] = $Listener;
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);

         // ! A connection whose client reads nothing, and asked for two key updates in
         //   return behind a full socket; a message waits behind them. Or not yet
         $connect = static function (bool $full = true) use ($Listener, $Collection, &$Sockets, &$Accepted): array {
            $Client = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), context: stream_context_create(['socket' => ['tcp_nodelay' => true]]));
            stream_set_blocking($Client, false);
            stream_set_read_buffer($Client, 0);
            Handmade::shrink($Client, $full ? 4_096 : 131_072);
            $Sockets[] = $Client;
            $before = Connections::$Connections;
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               $Collection->connect();
               $new = array_diff_key(Connections::$Connections, $before);
            }
            while ($new === [] && hrtime(true) < $deadline);
            $Connection = reset($new);
            if ($Connection instanceof Connection === false) {
               throw new RuntimeException('1.81: the server accepted no connection.');
            }
            $Accepted[] = $Connection;
            $Socket = $Connection->Socket;
            Handmade::shrink($Socket, $full ? 4_096 : 131_072);
            $advance = static function () use ($Connection, &$Socket): void {
               if ($Connection->handshaking) {
                  $Connection->reading($Socket);
               }
               usleep(100);
            };
            $Peer = new Handmade($Client);
            $Peer->connect($advance);
            while ($Connection->handshaking && hrtime(true) < $deadline) {
               $advance();
            }

            if ($full === false) {
               return [$Connection, $Socket, $Client, $Peer];
            }

            Handmade::fill($Socket);
            $bytes = $Peer->renew() . $Peer->renew() . $Peer->seal('behind');
            fwrite($Client, $bytes);
            while (strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) < strlen($bytes)) {
               if (hrtime(true) > $deadline) {
                  throw new RuntimeException('1.81: the records did not reach the server.');
               }
               usleep(100);
            }

            return [$Connection, $Socket, $Client];
         };
         // ! What the loop watches the socket for: to read, to write
         $watch = static fn (mixed $Socket): array => [
            isSet(new ReflectionProperty($polling ? Poll::class : Select::class, 'reading')->getValue($Loop)[(int) $Socket]),
            isSet(new ReflectionProperty($polling ? Poll::class : Select::class, 'writing')->getValue($Loop)[(int) $Socket]),
         ];
         // ! Run the loop: the share of that time it kept the CPU busy
         $run = static function (int $milliseconds) use ($Loop): float {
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
         // ! Let the client take what the kernel holds, until the server got a message
         $drain = static function (mixed $Client, Closure $Done) use ($run): bool {
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               while ((string) @fread($Client, 1_048_576) !== '');
               $run(2);
            }
            while ($Done() === false && hrtime(true) < $deadline);

            return $Done();
         };

         // ! Let the client take what the kernel holds, until the server's socket has room
         $relieve = static function (mixed $Client, mixed $Socket): void {
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               while ((string) @fread($Client, 1_048_576) !== '');
               usleep(1_000);
               $read = null;
               $write = [$Socket];
               $except = null;
            }
            while (@stream_select($read, $write, $except, 0) === 0 && hrtime(true) < $deadline);
         };

         // @ An idle connection
         [$Connection, $Socket, $Client] = $connect();
         $Results['idle: watched'] = $watch($Socket);
         // ! A spin ends by itself once the full socket gets a little room: a short look
         $busy = $run(60);
         $Results['idle: parked'] = [$busy < 0.5, $watch($Socket), $Connection->writeRegistered, $received];
         $Results['idle: read on'] = [$drain($Client, static function () use (&$received): bool {
            return $received === 'behind';
         }), $watch($Socket)];
         $Connection->close();

         // @ A close that waits for owed output
         $received = '';
         [$Connection, $Socket, $Client] = $connect();
         $Connection->reading($Socket);
         $Connection->writing($Socket, null, 'goodbye');
         $Connection->finish();
         $Loop->add($Socket, $Loop::EVENT_READ, $Connection);
         $busy = $run(60);
         $Results['closing: parked'] = [$busy < 0.5, $watch($Socket), $Connection->writeRegistered];
         $Results['closing: ended'] = [$drain($Client, static fn (): bool => $Connection->lingering > 0), $received];
         $Connection->close();

         // @ An answer that leaves by itself, while the read still waits for the loop
         $received = '';
         [$Connection, $Socket, $Client] = $connect();
         $Connection->reading($Socket);
         $Connection->writing($Socket, null, 'first');
         $owed = $Connection->writeRegistered;
         $relieve($Client, $Socket);
         $Connection->writing($Socket, null, 'second');
         $Results['answered: still parked'] = [$owed, $Connection->writeRegistered, $watch($Socket)];
         $Results['answered: read on'] = [$drain($Client, static function () use (&$received): bool {
            return $received === 'behind';
         }), $watch($Socket)];
         $Connection->close();

         // @ Bytes held for the decoder
         [$Connection, $Socket, $Client] = $connect();
         $Decoder = new class implements Decoder {
            public string $input = '';
            public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
            {
               $this->input .= $buffer;
               $Package->consumed = $size;

               return States::Incomplete;
            }
         };
         Closure::bind(function () use ($Decoder): void {
            $this->Decoder = $Decoder;
            $this->carry = 'held';
         }, $Connection, Packages::class)();
         $Connection->reading($Socket);
         $Results['held: decoded'] = [$Decoder->input, $watch($Socket)];
         $Connection->close();

         // @ Room that comes at once: the next record is still in the kernel
         [$Connection, $Socket, $Client] = $connect();
         $Loop->OnAdd = static function () use ($relieve, $Client, $Socket): void {
            $relieve($Client, $Socket);
         };
         $Connection->reading($Socket);
         $Loop->OnAdd = null;
         $Results['idle: queued'] = strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) > 0;
         $Connection->close();

         // @ A client that ends its half meanwhile, on a connection about to close
         [$Connection, $Socket, $Client] = $connect();
         $Connection->reading($Socket);
         $Connection->writing($Socket, null, 'goodbye');
         $Connection->finish();
         $relieve($Client, $Socket);
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         $ended = Closure::bind(fn (): bool => $this->peerClosed, $Connection, Packages::class);
         $deadline = hrtime(true) + 2_000_000_000;
         while ($ended() === false && hrtime(true) < $deadline) {
            $Connection->reading($Socket);
            usleep(100);
         }
         $told = [];
         $Loop->OnAdd = static function (int $flag) use (&$told, $Loop): void {
            $told[] = $flag === $Loop::EVENT_READ;
         };
         $Connection->writing($Socket);
         $Loop->OnAdd = null;
         $Results['ended: reads no more'] = [$ended(), in_array(true, $told, true)];
         $Connection->close();

         // @ A part of a key update while an answer is on its way, then the rest and a
         //   message; the same while a close is pending
         $halve = static function (bool $rejected = false) use ($connect, $run, $drain, $watch): array {
            [$Connection, $Socket, $Client, $Peer] = $connect(full: false);
            $Connection->writing($Socket, null, str_repeat('x', 2_000_000));
            [$head, $rest] = $Peer->halve();
            fwrite($Client, $head);
            $deadline = hrtime(true) + 2_000_000_000;
            while (strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) < strlen($head) && hrtime(true) < $deadline) {
               usleep(100);
            }
            $Connection->reading($Socket);
            if ($rejected) {
               $Connection->reject('refused');
            }
            $crossed = $drain($Client, static fn (): bool => $watch($Socket) === [true, false]);

            return [$Connection, $Socket, $Client, $Peer, $rest, $crossed];
         };
         foreach (['answer' => false, 'refusal' => true] as $case => $rejected) {
            $received = '';
            [$Connection, $Socket, $Client, $Peer, $rest, $crossed] = $halve($rejected);
            $busy = $run(60);
            $Results["{$case}: waits"] = [$crossed, $busy < 0.5, $Connection->writeRegistered];
            fwrite($Client, $rest . $Peer->seal('behind'));
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               $run(5);
            }
            while (($rejected ? $watch($Socket) !== [false, true] : $received === '') && hrtime(true) < $deadline);
            $Results["{$case}: goes on"] = [$watch($Socket), $Connection->writeRegistered, $received];
            $Results["{$case}: ends"] = [
               $drain($Client, static fn (): bool => $Connection->writeRegistered === false),
               $Connection->lingering > 0
            ];
            $Connection->close();
         }

         // @ A client that ends its half instead
         [$Connection, $Socket, $Client] = $halve();
         stream_socket_shutdown($Client, STREAM_SHUT_WR);
         $deadline = hrtime(true) + 2_000_000_000;
         while ($Connection->status <= Connections::STATUS_ESTABLISHED && hrtime(true) < $deadline) {
            $run(5);
         }
         $Results['answer: cut'] = $Connection->status > Connections::STATUS_ESTABLISHED;
         $Connection->close();

         // @ A client that stays silent, up to the write deadline
         TCP_Server_CLI::$maxWriteWallTime = 1;
         $started = hrtime(true);
         [$Connection, , , , , $crossed] = $halve();
         while ($Connection->status <= Connections::STATUS_ESTABLISHED && hrtime(true) - $started < 3_000_000_000) {
            $run(20);
         }
         $Results['answer: bounded'] = [$crossed, $Connection->status > Connections::STATUS_ESTABLISHED];
         TCP_Server_CLI::$maxWriteWallTime = $Statics['maxWriteWallTime'];
         $Connection->close();

         // @ A guess that was wrong: PHP 8.6 makes none. The writes that moved nothing are
         //   forgotten with one that does
         [$Connection, $Socket, $Client] = $connect(full: false);
         $TLS = new TLS;
         $Attempts = new ReflectionProperty(TLS::class, 'attempts');
         $Attempts->setValue($TLS, 40);
         $sent = Closure::bind(function () use ($Socket, $TLS): int {
            $this->Transfer = new Transfer;
            $this->Transfer->TLS = $TLS;
            $written = 0;
            $this->transmit($Socket, 'x', $written);

            return $written;
         }, $Connection, Packages::class)();
         $Results['guess: cleared'] = [$sent, $Attempts->getValue($TLS)];
         $Connection->writing($Socket, null, str_repeat('x', 2_000_000));
         if (function_exists('stream_socket_get_crypto_status') === false) {
            Closure::bind(function () use ($Socket): void {
               $this->park($this, $Socket, TLS::READ);
            }, $Connection, Packages::class)();
         }
         $Results['guess: goes on'] = $drain($Client, static fn (): bool => $Connection->writeRegistered === false);

         // @ A loop that has nothing but what every loop has
         $park = static fn (Connection $Connection, mixed $Socket, bool $back = true): bool => Closure::bind(function () use ($Socket, $back): bool {
            $this->Transfer ??= new Transfer;
            $this->Transfer->TLS ??= new TLS;

            return $this->park($this, $Socket, TLS::READ) && ($back === false || $this->unpark($this, $Socket));
         }, $Connection, Packages::class)();
         $Bare = new Bare($Loop);
         TCP_Server_CLI::$Event = $Bare;
         $passed = $park($Connection, $Socket);
         TCP_Server_CLI::$Event = $Loop;
         $Results['bare: read on'] = [$passed, $watch($Socket)];
         $Results['bare: tries'] = [count($Bare->deadlines), $Bare->cancelled === array_keys($Bare->deadlines)];

         // @ A loop with no place for the socket: at the wait, and after it
         $Loop->OnAdd = static fn (int $flag): bool => false;
         $Results['refused'] = [$park($Connection, $Socket, false), $Connection->status > Connections::STATUS_ESTABLISHED];
         $Loop->OnAdd = null;
         $Connection->close();
         [$Connection, $Socket] = $connect(full: false);
         $adds = 0;
         $Loop->OnAdd = static function (int $flag) use (&$adds): bool {
            return ++$adds < 2;
         };
         $Results['refused, back'] = [$park($Connection, $Socket), $adds, $Connection->status > Connections::STATUS_ESTABLISHED];
         $Loop->OnAdd = null;
         $Connection->close();

         $Loop->destroy();
      }
      finally {
         foreach ($Accepted as $Connection) {
            @$Connection->close();
         }
         foreach ($Sockets as $Socket) {
            is_resource($Socket) && @fclose($Socket);
         }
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

      $expected = [
         'idle: watched' => [true, false],
         'idle: parked' => [true, [false, true], false, ''],
         'idle: read on' => [true, [true, false]],
         'closing: parked' => [true, [false, true], true],
         'closing: ended' => [true, ''],
         'answered: still parked' => [true, false, [false, true]],
         'answered: read on' => [true, [true, false]],
         'held: decoded' => ['held', [false, true]],
         'idle: queued' => true,
         'ended: reads no more' => [true, false],
         'answer: waits' => [true, true, true],
         'answer: goes on' => [[true, true], true, 'behind'],
         'answer: ends' => [true, false],
         'refusal: waits' => [true, true, true],
         'refusal: goes on' => [[false, true], true, ''],
         'refusal: ends' => [true, true],
         'answer: cut' => true,
         'answer: bounded' => [true, true],
         'guess: cleared' => [1, 0],
         'guess: goes on' => true,
         'bare: read on' => [true, [true, false]],
         'bare: tries' => [function_exists('stream_socket_get_crypto_status') ? 0 : 1, true],
         'refused' => [false, true],
         'refused, back' => [false, 2, true],
      ];
      foreach ($expected as $case => $value) {
         yield new Assertion(description: "The connection waits for what its session does, and then goes on ({$case})")
            ->expect($Results[$case], Op::Identical, $value)
            ->assert();
      }
   })
);
