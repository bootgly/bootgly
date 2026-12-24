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
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Connections as Owner;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Endpoint_Packages;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Io\Poll\Context;


/**
 * `download()` stores what a peer sends, in as many reads as it takes, and
 * always returns: with the length, or with what came before the peer ended, went
 * silent, or the file took no more.
 *
 * Each case runs in a child that an alarm ends: a `download()` that spins would
 * hold the whole suite. Only the cases about silence have an idle limit, so no
 * other one can pass because of it, nor fail on a machine that pauses. The two
 * that measure it run again when they miss: a defect misses every time.
 */
return new Test(
   description: 'download() takes a body that arrives in parts, and returns when the peer ends, stalls or the file is full',
   skip: extension_loaded('openssl') === false,
   test: new Assertions(Case: function (): Generator {
      $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
      openssl_x509_export(openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']), $certificate);
      openssl_pkey_export($Key, $key);
      $folder = Temporaries::reserve('tcp-download');
      file_put_contents("{$folder}/server.pem", "{$certificate}{$key}");

      /** @return array{resource,resource} The server end and its peer, both non-blocking. */
      $Open = static function (bool $secure) use ($folder): array {
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => "{$folder}/server.pem", 'verify_peer' => false]])
         );
         $Peer = stream_socket_client(
            'tcp://' . stream_socket_get_name($Listener, false), $code, $message, 5, STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
         );
         $Near = stream_socket_accept($Listener, 5);
         fclose($Listener);
         foreach ([$Near, $Peer] as $End) {
            stream_set_blocking($End, false);
            stream_set_read_buffer($End, 0);
         }
         $near = $far = $secure === false;
         $deadline = microtime(true) + 5;
         while (($near !== true || $far !== true) && microtime(true) < $deadline) {
            $far === true || $far = stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $near === true || $near = stream_socket_enable_crypto($Near, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
         }
         if ($near !== true || $far !== true) {
            throw new RuntimeException('The TLS handshake did not complete.');
         }

         return [$Near, $Peer];
      };

      // ! 50,000 bytes in which no part repeats another
      $body = implode('', range(10_000, 19_999));
      // ! A file that takes 1,000 bytes a write, and nothing past 3,000. PHP offers
      //   the rest again within one `fwrite()`: the refusal in between ends that call
      $Narrow = new class {
         public mixed $context;
         public static string $bytes = '';
         private bool $refusing = false;

         public function stream_open (string $path, string $mode, int $options, null|string &$opened): bool
         {
            return true;
         }
         public function stream_write (string $data): int
         {
            $taken = $this->refusing ? '' : substr($data, 0, min(1_000, 3_000 - strlen(self::$bytes)));
            $this->refusing = $this->refusing === false;
            self::$bytes .= $taken;

            return strlen($taken);
         }
         public function stream_close (): void
         {}
      };

      /**
       * Run `$Case` in a child, against `$Feed`: what the peer does, in a process of its own.
       *
       * @return array<string,mixed>|string What the case answered, or why it did not.
       */
      $Run = static function (bool $secure, Closure $Feed, Closure $Case, int $idle = 0) use ($Open, $folder): array|string {
         $answer = "{$folder}/" . uniqid('answer-', true);
         $PID = pcntl_fork();
         if ($PID === 0) {
            // ! The default action of the alarm ends a child that spins
            pcntl_async_signals(false);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_alarm(15);
            $fed = 0;
            try {
               [$Near, $Peer] = $Open($secure);
               $fed = pcntl_fork();
               if ($fed === 0) {
                  pcntl_alarm(15);
                  $Feed($Peer);
                  sleep(15);
                  posix_kill(posix_getpid(), SIGKILL);
               }
               TCP_Server_CLI::$connectionIdleTimeout = $idle;
               $answered = $Case($Near);
            }
            catch (Throwable $Throwable) {
               $answered = $Throwable::class . ": {$Throwable->getMessage()}";
            }
            file_put_contents("{$answer}.part", json_encode($answered));
            rename("{$answer}.part", $answer);
            if ($fed > 0) {
               posix_kill($fed, SIGKILL);
               pcntl_waitpid($fed, $status);
            }
            // ! No shutdown function of the suite runs in the child
            posix_kill(posix_getpid(), SIGKILL);
         }
         pcntl_waitpid($PID, $status);

         return is_file($answer)
            ? json_decode((string) file_get_contents($answer), true)
            : 'no answer: ended by signal ' . pcntl_wtermsig($status);
      };
      /** @return array{0:int,1:bool,2:string} Bytes stored, whether they are the ones sent, what stays on the socket. */
      $Take = static function ($Near, int $rate, int $length) use ($folder, $body): array {
         $path = "{$folder}/" . uniqid('file-', true);
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $File = fopen($path, 'w+');
         $stored = $Connection->download($Near, $File, $rate, $length);
         $rest = (string) fread($Near, 65_536);

         return [$stored, file_get_contents($path) === substr($body, 0, $stored), $rest];
      };
      /** The answer of `$Case`, which reads the clock: a machine that pauses gets two more tries. */
      $Insist = static function (Closure $Case, array $expected): array|string {
         for ($try = 1; ($answer = $Case()) !== $expected && $try < 3; $try++);

         return $answer;
      };
      /** @return int The CPU this process has taken, in microseconds. */
      $Clock = static function (): int {
         $usage = getrusage();

         return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
            + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
      };
      $Observed = [];

      foreach (['plain' => false, 'TLS' => true] as $transport => $secure) {
         $Observed[$transport] = [
            'in parts, some of them late' => $Run($secure, static function ($Peer) use ($body): void {
               foreach (str_split($body, 12_500) as $part) {
                  fwrite($Peer, $part);
                  usleep(5_000);
               }
            }, static fn ($Near) => $Take($Near, 65_536, 50_000)),
            'read in parts, then an end' => $Run($secure, static function ($Peer) use ($body): void {
               fwrite($Peer, substr($body, 0, 16_000));
               // ! No `close_notify`: behind the record the queue has only the end
               stream_socket_shutdown($Peer, STREAM_SHUT_WR);
            }, static fn ($Near) => $Take($Near, 1_000, 16_000)),
            'a peer that ends early' => $Run($secure, static function ($Peer) use ($body): void {
               fwrite($Peer, substr($body, 0, 700));
               stream_socket_shutdown($Peer, STREAM_SHUT_WR);
            }, static fn ($Near) => $Take($Near, 65_536, 50_000)),
            'bytes behind the file' => $Run($secure, static function ($Peer) use ($body): void {
               fwrite($Peer, substr($body, 0, 1_500) . 'next');
            }, static fn ($Near) => $Take($Near, 1_000, 1_500)),
         ];
      }

      // # Silence: 0.7 s between the parts, 2.8 s in all, then none
      $patient = ['stored' => 500, 'same' => true, 'waited without the CPU' => true];
      $silent = $Insist(static fn () => $Run(false, static function ($Peer) use ($body): void {
         foreach ([0, 700_000, 700_000, 700_000, 700_000] as $turn => $pause) {
            usleep($pause);
            fwrite($Peer, substr($body, $turn * 100, 100));
         }
      }, static function ($Near) use ($Take, $Clock): array {
         $before = $Clock();
         [$stored, $same] = $Take($Near, 65_536, 50_000);

         return ['stored' => $stored, 'same' => $same, 'waited without the CPU' => $Clock() - $before < 500_000];
      }, 2), $patient);

      // # The same wait on a descriptor past `FD_SETSIZE`
      $limits = posix_getrlimit();
      $hard = $limits['hard openfiles'];
      $high = $hard !== 'unlimited' && $hard < 2_048 ? null : $Run(false, static function ($Peer): void {}, static function () use ($Take, $Clock): array {
         posix_setrlimit(POSIX_RLIMIT_NOFILE, 2_048, 2_048);
         $Held = [];
         while (count($Held) < 1_100) {
            $Held[] = fopen('/dev/null', 'r');
         }
         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         $Peer = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false));
         $Near = stream_socket_accept($Listener, 5);
         stream_set_blocking($Near, false);
         stream_set_read_buffer($Near, 0);
         fwrite($Peer, '100');
         $before = $Clock();
         [$stored, $same] = $Take($Near, 65_536, 50_000);

         return ['stored' => $stored, 'same' => $same, 'waited without the CPU' => $Clock() - $before < 500_000];
      }, 2);

      // # Files that do not take it all
      $Files = ['narrow' => $Run(false, static function ($Peer) use ($body): void {
         fwrite($Peer, $body);
      }, static function ($Near) use ($Narrow, $body): array {
         stream_wrapper_register('narrow', $Narrow::class);
         $File = fopen('narrow://file', 'w');
         $stored = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor()->download($Near, $File, 65_536, 50_000);

         return [$stored, $Narrow::$bytes === substr($body, 0, 3_000)];
      })];
      if (is_writable('/dev/full')) {
         $Files['full'] = $Run(false, static function ($Peer) use ($body): void {
            fwrite($Peer, $body);
         }, static function ($Near): array {
            $File = fopen('/dev/full', 'w');

            return [new ReflectionClass(Connection::class)->newInstanceWithoutConstructor()->download($Near, $File, 65_536, 50_000)];
         });
      }

      /** @return array{0:Poll|Select,1:Decoder,2:Connection} A loop that watches a TLS connection, and what records its bytes. */
      $Serve = static function ($Near): array {
         $Protocol = new class implements Decoder {
            public string $input = '';

            public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
            {
               $this->input .= $buffer;
               $Package->consumed = $size;

               return States::Incomplete;
            }
         };
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$Decoder = $Protocol;
         TCP_Server_CLI::$Decoders = [];
         $Collection = new class implements Owner {
            public function connect (): bool { return true; }
         };
         $Loop = class_exists(Context::class) && getenv('BOOTGLY_TEST_LOOP') !== 'select'
            ? new Poll($Collection)
            : new Select($Collection);
         TCP_Server_CLI::$Event = $Loop;
         $Connection = new Connection($Near, '127.0.0.1', 1, 0, false);
         $Connection->encrypted = true;
         $Loop->add($Near, $Loop::EVENT_READ, $Connection);

         return [$Loop, $Protocol, $Connection];
      };

      // # The bytes behind the file, in the same TLS record: the loop delivers them
      $next = $Run(true, static function ($Peer): void {
         fwrite($Peer, 'FILEnext');
      }, static function ($Near) use ($folder, $Serve): array {
         [$Loop, $Protocol, $Connection] = $Serve($Near);
         $path = "{$folder}/framed";
         $Connection->downloading = [['file' => $path, 'length' => 4]];
         $stored = $Connection->downloading($Near);
         $early = $Protocol->input;

         $deadline = microtime(true) + 5;
         $Loop->repeat(0.005, static function () use ($Loop, $Protocol, $deadline): void {
            if ($Protocol->input !== '' || microtime(true) >= $deadline) {
               $Loop->destroy();
            }
         });
         $Loop->loop();

         return ['stored' => $stored, 'file' => file_get_contents($path), 'before it returned' => $early, 'delivered' => $Protocol->input];
      });

      // # A file of more than one read's worth: it arrives whole, once, and leaves the queue
      $whole = $Run(false, static function ($Peer) use ($body): void {
         stream_set_blocking($Peer, true);
         fwrite($Peer, substr(str_repeat($body, 22), 0, 1_048_576 + 5_000) . 'next');
      }, static function ($Near) use ($folder, $body): array {
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $Connection->downloading = [['file' => "{$folder}/whole", 'length' => 1_048_576 + 5_000]];
         $stored = $Connection->downloading($Near);

         return [
            'stored' => $stored,
            'same' => file_get_contents("{$folder}/whole") === substr(str_repeat($body, 22), 0, 1_048_576 + 5_000),
            'behind it' => (string) fread($Near, 100),
            'still queued' => count($Connection->downloading),
         ];
      });
      // # The same file from a peer that never sends: one idle limit, not two
      $once = ['stored' => 0, 'limits waited' => 1];
      $large = $Insist(static fn () => $Run(false, static function ($Peer): void {}, static function ($Near) use ($folder): array {
         $Connection = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
         $Connection->downloading = [['file' => "{$folder}/large", 'length' => 1_048_576 + 5_000]];
         $started = hrtime(true);
         $stored = $Connection->downloading($Near);

         return ['stored' => $stored, 'limits waited' => intdiv(hrtime(true) - $started, 2_000_000_000)];
      }, 2), $once);

      // # What waits behind a file is delivered once, and an end behind it is met
      $Behind = [];
      foreach ([
         'two files in one record' => ['AAAABBBBnext', false, 2],
         'taken by the caller' => ['AAAAtail', false, 1],
         'an end, with no FIN' => ['AAAAnext', true, 1],
         'an end another read met first' => ['AAAAnext', true, 1],
      ] as $how => [$record, $ended, $files]) {
         $Behind[$how] = $Run(true, static function ($Peer) use ($record, $ended): void {
            fwrite($Peer, $record);
            $ended && stream_socket_enable_crypto($Peer, false);
         }, static function ($Near) use ($Serve, $files, $how, $ended): array {
            [$Loop, $Protocol, $Connection] = $Serve($Near);
            // ! The whole record is in the kernel queue, and the end behind it (5 bytes: a record header)
            $deadline = microtime(true) + 5;
            do {
               usleep(500);
               $queue = (string) @stream_socket_recvfrom($Near, 4_096, STREAM_PEEK);
               $size = strlen($queue) < 5 ? 4_096 : 5 + unpack('n', $queue, 3)[1];
            } while (strlen($queue) < $size + ($ended ? 5 : 0) && microtime(true) < $deadline);

            $File = fopen('php://memory', 'w+');
            for ($file = 0; $file < $files; $file++) {
               $Connection->download($Near, $File, 65_536, 4);
            }
            $taken = $how === 'taken by the caller' ? fread($Near, 4) : '';
            $how === 'an end another read met first' && $Connection->reading($Near);
            $deadline = microtime(true) + ($ended ? 5 : 0.3);
            $Loop->repeat(0.005, static function () use ($Loop, $Near, $deadline): void {
               if (is_resource($Near) === false || microtime(true) >= $deadline) {
                  $Loop->destroy();
               }
            });
            $Loop->loop();

            return [rewind($File) ? stream_get_contents($File) : '', $taken, $Protocol->input, $Connection->expired, is_resource($Near)];
         });
      }

      $expected = [
         'in parts, some of them late' => [50_000, true, ''],
         'read in parts, then an end' => [16_000, true, ''],
         'a peer that ends early' => [700, true, ''],
         'bytes behind the file' => [1_500, true, 'next'],
      ];
      yield new Assertion(description: 'every byte of the length is stored, in order and once, and none that follows it')
         ->expect([$Observed['plain'], $Observed['TLS']], Op::Identical, [$expected, $expected])
         ->assert();
      yield new Assertion(description: 'the idle limit counts from the last bytes, and the wait takes no CPU')
         ->expect($silent, Op::Identical, $patient)
         ->assert();
      yield new Assertion(description: 'the wait takes no CPU on a descriptor past FD_SETSIZE either')
         ->expect($high, Op::Identical, $high === null ? null : ['stored' => 3, 'same' => true, 'waited without the CPU' => true])
         ->assert();
      yield new Assertion(description: 'what a file does not take at once is written again, and a file that takes nothing ends the download')
         ->expect($Files, Op::Identical, ['narrow' => [3_000, true]] + (isSet($Files['full']) ? ['full' => [0]] : []))
         ->assert();
      yield new Assertion(description: 'over TLS, the bytes behind the file in its own record reach the next read, not the download')
         ->expect($next, Op::Identical, ['stored' => 4, 'file' => 'FILE', 'before it returned' => '', 'delivered' => 'next'])
         ->assert();
      yield new Assertion(description: 'they are delivered once, leave an idle connection when they were taken, and do not hide the end behind them')
         ->expect($Behind, Op::Identical, [
            'two files in one record' => ['AAAABBBB', '', 'next', false, true],
            'taken by the caller' => ['AAAA', 'tail', '', false, true],
            'an end, with no FIN' => ['AAAA', '', 'next', true, false],
            'an end another read met first' => ['AAAA', '', 'next', true, false],
         ])
         ->assert();
      yield new Assertion(description: 'a file larger than one read is stored whole, and what follows it stays on the socket')
         ->expect($whole, Op::Identical, ['stored' => 1_048_576 + 5_000, 'same' => true, 'behind it' => 'next', 'still queued' => 0])
         ->assert();
      yield new Assertion(description: 'a silent peer holds a large file for one idle limit')
         ->expect($large, Op::Identical, $once)
         ->assert();
   })
);
