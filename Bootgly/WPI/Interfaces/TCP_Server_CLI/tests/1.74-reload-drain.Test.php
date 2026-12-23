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
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


// ! Embedded fixture: a real Foreground server, run as this file, so a
//   reload re-executes it (the master re-runs its own entry script)
if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--reload-drain-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   $port = (int) ($_SERVER['argv'][3] ?? 0);
   $secure = ($_SERVER['argv'][4] ?? '') === 'tls';
   $signs = (string) ($_SERVER['argv'][5] ?? '');
   $budget = (int) ($_SERVER['argv'][6] ?? 0);
   // ?
   if (realpath("{$root}/autoboot.php") === false || $port < 1024 || $port > 65535 || is_dir($signs) === false) {
      exit(2);
   }
   // ! A reload re-executes this file in the same session: setsid() then fails, harmlessly
   @posix_setsid();

   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";

   TCP_Server_CLI::$drainTimeout = $budget;

   // ! Says how many passes its drain made, so the spec waits for passes, not for a time
   final class ReloadDrainProbe extends HTTP_Server_CLI
   {
      public static string $signs = '';
      private int $sheds = 0;

      protected function shed (): void
      {
         parent::shed();

         $this->sheds++;
         touch(self::$signs . "/pass-{$this->sheds}");
      }
   }
   ReloadDrainProbe::$signs = $signs;

   $Server = new ReloadDrainProbe(Modes::Foreground);
   $Server->configure(new HTTP_Server_CLI\Configs(
      host: '127.0.0.1',
      port: $port,
      workers: 1,
      secure: $secure ? [
         'local_cert' => "{$root}/@/certificates/localhost.cert.pem",
         'local_pk' => "{$root}/@/certificates/localhost.key.pem",
         'verify_peer' => false,
         'allow_self_signed' => true,
      ] : null,
      connectionIdleTimeout: 0,
   ));
   $Server->on(
      HTTP_Server_CLI\Events::RequestReceived,
      static function (Request $Request, Response $Response) use ($signs): Response {
         // # Whether the one-second sweep saw every answer: a connection it
         //   did not is no idle one yet
         if ($Request->URI === '/swept') {
            $swept = true;
            foreach (Connections::$Connections as $Connection) {
               if (Closure::bind(fn (): bool => $this->expiredWrites !== $this->writes, $Connection, Connection::class)()) {
                  $swept = false;
               }
            }

            return $Response(body: $swept ? 'swept' : 'not yet');
         }
         // # How many connections hold part of a TLS record, and nothing else tells
         if ($Request->URI === '/torn') {
            return $Response(body: (string) count(array_filter(
               Connections::$Connections,
               static fn (Connection $Connection): bool => $Connection->encrypted && $Connection->expired
            )));
         }
         // # What the command line set, then what `php.ini` did
         if ($Request->URI === '/settings') {
            return $Response(body: ini_get('serialize_precision') . ' ' . ini_get('precision'));
         }
         // # More than a client that does not read lets out
         if ($Request->URI === '/big') {
            return $Response(body: str_repeat('x', 8_000_000));
         }
         // # In progress when the reload begins, and it dispatches the drain
         //   itself, as a handler that waits on a loop of its own does
         if ($Request->URI === '/hold') {
            touch("{$signs}/held");
            while (TCP_Server_CLI::$draining === false) {
               usleep(5_000);
               pcntl_signal_dispatch();
            }

            return $Response(body: 'held');
         }
         // # Deferred until the spec says so
         if ($Request->URI === '/defer') {
            return $Response->defer(static function (Response $Deferred) use ($signs): void {
               touch("{$signs}/deferred");
               while (is_file("{$signs}/release") === false) {
                  usleep(5_000);
                  clearstatcache();
                  $Deferred->wait();
               }
               $Deferred(body: 'deferred');
            });
         }
         if ($Request->method === 'POST') {
            return $Response(body: 'got ' . strlen($Request->input));
         }

         return $Response(body: (string) getmypid());
      }
   );
   $Server->start();
   exit(0);
}


/**
 * A reload waits for the work its workers have in progress, and for nothing
 * else: until the last old worker is gone no port of the server answers.
 *
 * One Foreground `HTTP_Server_CLI`, one worker, no idle timeout and a drain
 * budget of 120 s (`drainTimeout`), so what this spec waits for (30 s at
 * most) is never the budget's doing. Every step waits for a state it can
 * see, not for a time. When SIGUSR2 comes the worker has:
 *
 * - an HTTP/1 connection idle since its answer, one opened and never used,
 *   and an HTTP/2 one between two streams: closed while the work below is
 *   still in progress — the HTTP/2 one with a GOAWAY;
 * - one whose request is being answered by a handler that dispatches the
 *   drain in the middle of it, with the next request of its client already
 *   sent: both are answered, the second one with `Connection: close`, and
 *   the connection ends there. A client that never stops asking cannot hold
 *   the reload;
 * - work in progress: a request half received — on a connection that was
 *   answered before and on one that was not —, a body half received, a
 *   deferred response on each kind of connection, a download its client does
 *   not read and an HTTP/2 stream. It outlives three more passes of the drain
 *   before it ends, as a later pass could cut what the first one left. Each
 *   one is answered whole, only then does the server come back, with a new
 *   worker.
 *
 * Over TLS: a connection idle since its answer, one with nothing after its
 * handshake and one whose last request came in two parts do not hold a reload
 * either. A request of which only part of a TLS record has arrived is work in
 * progress, though not one byte of it can be read: the first request of its
 * connection, and a later one.
 *
 * The fresh image runs with the options PHP was started with (`-d`), and with
 * what `php.ini` says by then.
 *
 * With a budget of 2 s, a deferred response that never ends is cut, and not
 * before those 2 s are over: a stuck peer cannot hold a reload for longer.
 */
return new Test(
   description: 'Reload: idle and never used connections do not hold it, a busy one ends with Connection: close, work in progress is answered whole, and the options of the launch survive',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      // ! Storage of this spec alone: state, PID and handoff files, the server logs
      $Storage = Temporaries::reserve('reload-drain');
      $limit = 30.0;

      /** Wait until `$Seen` answers other than false; its answer, or false after `$limit`. */
      $Await = static function (Closure $Seen) use ($limit): mixed {
         $until = hrtime(true) + (int) ($limit * 1_000_000_000);
         do {
            $seen = $Seen();
            if ($seen !== false) {
               return $seen;
            }
            usleep(5_000);
            clearstatcache();
         } while (hrtime(true) < $until);

         // :
         return false;
      };
      /**
       * Boot one server of this file's fixture, run `$Drive` against it, then
       * end its session group.
       *
       * @return array<string,mixed>
       */
      $Run = static function (bool $secure, int $budget, Closure $Drive) use ($Storage, $Await): array {
         // @ Reserve a free loopback port
         $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }
         $signs = "{$Storage}/signs-{$port}";
         mkdir($signs);

         $Environment = (array) getenv();
         $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";
         // ! The machine's own `php.ini` files, then this spec's
         $Environment['PHP_INI_SCAN_DIR'] = ":{$signs}";
         file_put_contents("{$signs}/probe.ini", "serialize_precision = 5\nprecision = 5\n");
         $log = "{$Storage}/server-{$port}.log";
         $Process = proc_open(
            [
               PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'serialize_precision=7', __FILE__,
               '--reload-drain-probe', BOOTGLY_ROOT_BASE, (string) $port, $secure ? 'tls' : 'plain', $signs, (string) $budget,
            ],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         /**
          * A connection to the server.
          *
          * @return false|resource
          */
         $Dial = static function () use ($port, $secure) {
            $Context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
            $scheme = $secure ? 'ssl' : 'tcp';
            $Client = @stream_socket_client("{$scheme}://127.0.0.1:{$port}", $code, $message, 5.0, STREAM_CLIENT_CONNECT, $Context);
            if ($Client !== false) {
               stream_set_blocking($Client, false);
            }

            return $Client;
         };
         /** One request on a connection of its own: its body, or false. */
         $Ask = static function (string $path) use ($Dial, $Await): string|false {
            $Client = $Dial();
            if ($Client === false) {
               return false;
            }
            fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $wire = '';
            $Await(static function () use ($Client, &$wire): bool {
               $wire .= (string) @fread($Client, 8192);

               return feof($Client);
            });
            fclose($Client);

            return str_starts_with($wire, 'HTTP/1.1 200') ? substr($wire, (int) strpos($wire, "\r\n\r\n") + 4) : false;
         };

         $Observed = [];
         try {
            $first = $Await(static fn (): string|false => $Ask('/'));
            $Observed['server up'] = $first !== false;
            if ($first !== false) {
               $Observed += $Drive($master, $signs, $Dial, $Ask, $first, $port);
            }
         }
         finally {
            // ! The whole session group; never PID 0/-1 (this runner's group).
            if ($master > 0) {
               posix_kill(-$master, SIGKILL);
            }
            if (is_resource($Process)) {
               proc_close($Process);
            }
         }

         // :
         return $Observed;
      };
      /** An HTTP/2 frame. */
      $Frame = static fn (int $type, int $flags, int $stream, string $payload = ''): string => substr(pack('N', strlen($payload)), 1)
         . chr($type) . chr($flags) . pack('N', $stream) . $payload;
      /** A GET on `$stream`, in static HPACK indexes. */
      $Stream = static fn (int $stream, string $path): string => $Frame(0x1, 0x5, $stream, "\x82\x86\x04" . chr(strlen($path)) . "{$path}\x01\x09localhost");
      /**
       * The frames of a wire: `goaway`, `ended <stream> <DATA>`.
       *
       * @return array<int,string>
       */
      $Parse = static function (string $wire): array {
         $Seen = [];
         $data = [];
         $offset = 0;
         while (strlen($wire) - $offset >= 9) {
            $length = unpack('N', "\x00" . substr($wire, $offset, 3))[1];
            $type = ord($wire[$offset + 3]);
            $flags = ord($wire[$offset + 4]);
            $stream = unpack('N', substr($wire, $offset + 5, 4))[1];
            $payload = substr($wire, $offset + 9, $length);
            if (strlen($payload) < $length) {
               break;
            }
            $offset += 9 + $length;
            if ($type === 0x7) {
               $Seen[] = 'goaway';
            }
            if ($type === 0x0) {
               $data[$stream] = ($data[$stream] ?? '') . $payload;
            }
            if (($type === 0x0 || $type === 0x1) && ($flags & 0x1) !== 0) {
               $Seen[] = "ended {$stream} " . ($data[$stream] ?? '');
            }
         }

         // :
         return $Seen;
      };

      try {
         // @ HTTP/1 and HTTP/2, plain
         $Plain = $Run(false, 120, static function (int $master, string $signs, Closure $Dial, Closure $Ask, string $first) use ($Await, $Frame, $Stream, $Parse): array {
            $get = "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n";
            $preface = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n" . $Frame(0x4, 0, 0);
            $Clients = [];
            foreach (['idle', 'unused', 'busy', 'head', 'body', 'deferred', 'h2 idle', 'h2 stream', 'half', 'again', 'big'] as $name) {
               $Client = $Dial();
               if ($Client === false) {
                  return ['connected' => false];
               }
               $Clients[$name] = $Client;
            }
            $wires = array_fill_keys(array_keys($Clients), '');
            $Ended = [];
            // ! The connection whose client does not read, while it does not
            $unread = '';
            /** Read every connection until `$Seen` holds; whether it did. */
            $Until = static function (Closure $Seen) use ($Await, $Clients, &$wires, &$Ended, &$unread): bool {
               return $Await(static function () use ($Clients, &$wires, &$Ended, &$unread, $Seen): bool {
                  foreach ($Clients as $name => $Client) {
                     if (isSet($Ended[$name]) || $name === $unread) {
                        continue;
                     }
                     while (($chunk = (string) @fread($Client, 65_536)) !== '') {
                        $wires[$name] .= $chunk;
                     }
                     if (feof($Client)) {
                        // ! As a client does: it closes its end too
                        $Ended[$name] = fclose($Client);
                     }
                  }

                  return $Seen();
               });
            };

            // ! Answered once, and seen idle by the worker's own sweep
            foreach (['idle', 'busy', 'body', 'half', 'again', 'big'] as $name) {
               fwrite($Clients[$name], $get);
            }
            fwrite($Clients['h2 idle'], $preface . $Stream(1, '/'));
            $answered = $Until(static function () use (&$wires, $Parse, $first): bool {
               foreach (['idle', 'busy', 'body', 'half', 'again', 'big'] as $name) {
                  if (str_ends_with($wires[$name], "\r\n\r\n{$first}") === false) {
                     return false;
                  }
               }

               return in_array("ended 1 {$first}", $Parse($wires['h2 idle']), true);
            });
            $swept = $Await(static fn (): bool => $Ask('/swept') === 'swept');
            foreach ($wires as $name => $_) {
               $wires[$name] = '';
            }

            // ! The work in progress
            fwrite($Clients['head'], "GET / HTTP/1.1\r\nHost: loc");
            fwrite($Clients['body'], "POST / HTTP/1.1\r\nHost: localhost\r\nContent-Length: 10\r\n\r\n12345");
            fwrite($Clients['h2 stream'], $preface . $Stream(1, '/defer'));
            $streamed = $Await(static fn (): bool => is_file("{$signs}/deferred"));
            @unlink("{$signs}/deferred");
            $deferred = true;
            foreach (['deferred', 'again'] as $name) {
               fwrite($Clients[$name], "GET /defer HTTP/1.1\r\nHost: localhost\r\n\r\n");
               $deferred = $Await(static fn (): bool => is_file("{$signs}/deferred")) && $deferred;
               @unlink("{$signs}/deferred");
            }
            fwrite($Clients['half'], "GET / HTTP/1.1\r\nHost: loc");
            $unread = 'big';
            fwrite($Clients['big'], "GET /big HTTP/1.1\r\nHost: localhost\r\n\r\n");
            fwrite($Clients['busy'], "GET /hold HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $held = $Await(static fn (): bool => is_file("{$signs}/held"));
            // ! In the worker's socket before the reload: it reads it draining
            fwrite($Clients['busy'], $get);

            // @ Reload
            posix_kill($master, SIGUSR2);
            $handed = $Until(static function () use (&$Ended, &$wires, $Parse): bool {
               return isSet($Ended['idle'], $Ended['unused'], $Ended['busy'], $Ended['h2 idle'])
                  && in_array('goaway', $Parse($wires['h2 stream']), true);
            });
            $before = $wires;
            $waiting = array_values(array_diff(array_keys($Clients), array_keys($Ended)));
            // ?
            if ($handed === false) {
               return ['the reload waits for' => $waiting, 'busy got' => $before['busy']];
            }

            // ! The work outlives three more passes: a later one could cut it too
            $passed = 1;
            while (is_file("{$signs}/pass-" . ($passed + 1))) {
               $passed++;
            }
            $outlived = $Until(static fn (): bool => is_file("{$signs}/pass-" . ($passed + 3)));

            // @ The work ends
            foreach (['head' => "alhost\r\n\r\n", 'half' => "alhost\r\n\r\n", 'body' => '67890'] as $name => $rest) {
               isSet($Ended[$name]) || @fwrite($Clients[$name], $rest);
            }
            $unread = '';
            touch("{$signs}/release");
            $finished = $Until(static function () use (&$Ended, $Clients): bool {
               return count($Ended) === count($Clients);
            });
            $second = $Await(static fn (): string|false => $Ask('/'));
            foreach ($Clients as $Client) {
               is_resource($Client) && fclose($Client);
            }

            $Bodies = [];
            foreach (['head', 'half', 'body', 'deferred', 'again', 'big'] as $name) {
               $Bodies[$name] = str_starts_with($wires[$name], 'HTTP/1.1 200')
                  ? substr($wires[$name], (int) strpos($wires[$name], "\r\n\r\n") + 4)
                  : '';
            }
            $answers = explode('HTTP/1.1 200 OK', $before['busy']);

            // :
            return [
               'the state the reload finds' => [$answered, $swept, $streamed, $deferred, $held],
               'the reload waits for' => $waiting,
               'idle, unused: ended, nothing sent' => [$before['idle'], $before['unused']],
               'busy: the request in progress and the one behind it' => [
                  str_ends_with($answers[1] ?? '', "\r\n\r\nheld"),
                  str_ends_with($answers[2] ?? '', "\r\n\r\n{$first}"),
                  count($answers) - 1,
               ],
               'busy: only the last answer says close' => [
                  stripos($answers[1] ?? '', "\r\nConnection: close") !== false,
                  stripos($answers[2] ?? '', "\r\nConnection: close") !== false,
               ],
               'h2 idle: told and closed' => $Parse($before['h2 idle']),
               'three more passes, then the work in progress ended' => [$outlived, $finished],
               'head' => [$Bodies['head'] === $first, $Bodies['half'] === $first],
               'body' => $Bodies['body'],
               'deferred' => [$Bodies['deferred'], $Bodies['again']],
               'the bytes of the download' => strlen($Bodies['big']),
               'h2 stream' => $Parse($wires['h2 stream']),
               'a new worker answers' => $second !== false && $second !== $first,
            ];
         });
         // @ Over TLS
         $Secure = $Run(true, 120, static function (int $master, string $signs, Closure $Dial, Closure $Ask, string $first, int $port) use ($Await): array {
            $get = "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n";
            $Idle = $Dial();
            $Unused = $Dial();
            /**
             * A TLS client whose bytes pass through this spec, which can so hold
             * back the end of a record: its own end, the one its bytes come out
             * of, and the connection to the server.
             *
             * @return array{0:resource,1:resource,2:resource}|false
             */
            $Tear = static function () use ($port): array|false {
               $Context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
               $Listener = stream_socket_server('tcp://127.0.0.1:0');
               $Client = $Listener === false ? false : stream_socket_client(
                  'tcp://' . stream_socket_get_name($Listener, false), $code, $message, 5.0, STREAM_CLIENT_CONNECT, $Context
               );
               $Near = $Client === false ? false : stream_socket_accept($Listener, 5.0);
               $Far = $Near === false ? false : @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 5.0);
               if ($Far === false) {
                  return false;
               }
               foreach ([$Client, $Near, $Far] as $End) {
                  stream_set_blocking($End, false);
               }

               // :
               return [$Client, $Near, $Far];
            };
            /** Pass what is there: everything the server sent, and all or the first `$limit` bytes the client did. */
            $Pass = static function (array $Torn, null|int $limit = null): string {
               [, $Near, $Far] = $Torn;
               $sealed = (string) @fread($Near, 65_536);
               $sealed === '' || fwrite($Far, substr($sealed, 0, $limit ?? strlen($sealed)));
               $answer = (string) @fread($Far, 65_536);
               $answer === '' || fwrite($Near, $answer);

               // : What was held back
               return $limit === null ? '' : substr($sealed, $limit);
            };
            /** One whole answer of the client, its bytes passed on meanwhile. */
            $Take = static function (array $Torn) use ($Await, $Pass): string {
               $wire = '';
               $Await(static function () use ($Torn, $Pass, &$wire): bool {
                  $Pass($Torn);
                  $wire .= (string) @fread($Torn[0], 65_536);

                  return preg_match('/\r\n\r\n\d+$/', $wire) === 1 || feof($Torn[0]);
               });

               return $wire;
            };
            /** Send a request, but the end of its one TLS record: what was held back. */
            $Hold = static function (array $Torn) use ($Await, $Pass): string {
               fwrite($Torn[0], "GET / HTTP/1.1\r\nHost: localhost\r\nX-Pad: " . str_repeat('p', 2_000) . "\r\n\r\n");

               return (string) $Await(static function () use ($Torn, $Pass): string|false {
                  $rest = $Pass($Torn, 100);

                  return $rest === '' ? false : $rest;
               });
            };

            // ! Three of them, each past its handshake
            $Torn = [];
            $shaken = true;
            foreach (['first', 'later', 'whole'] as $name) {
               $Peer = $Tear();
               if ($Peer === false || $Idle === false || $Unused === false) {
                  return ['connected' => false];
               }
               $shaken = $Await(static function () use ($Peer, $Pass): bool {
                  $done = @stream_socket_enable_crypto($Peer[0], true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                  $Pass($Peer);

                  return $done === true;
               }) && $shaken;
               $Torn[$name] = $Peer;
            }
            // ! Idle since its answer; a later request to come; one that came in two parts and was answered
            fwrite($Idle, $get);
            $wire = '';
            $answered = $Await(static function () use ($Idle, &$wire): bool {
               $wire .= (string) @fread($Idle, 8192);

               return str_contains($wire, "\r\n\r\n");
            });
            fwrite($Torn['later'][0], $get);
            $answered = str_ends_with($Take($Torn['later']), "\r\n\r\n{$first}") && $answered;
            $rest = $Hold($Torn['whole']);
            $split = $Await(static fn (): bool => $Ask('/torn') === '1');
            fwrite($Torn['whole'][2], $rest);
            $answered = str_ends_with($Take($Torn['whole']), "\r\n\r\n{$first}") && $answered;
            $healed = $Ask('/torn') === '0';
            // ! In progress: part of one record of each is all the server has
            $Rest = ['first' => $Hold($Torn['first']), 'later' => $Hold($Torn['later'])];
            $torn = $Await(static fn (): bool => $Ask('/torn') === '2');

            // @ Reload
            posix_kill($master, SIGUSR2);
            $ended = $Await(static function () use ($Idle, $Unused, $Torn): bool {
               return ((string) @fread($Idle, 8192) === '' && feof($Idle))
                  && ((string) @fread($Unused, 8192) === '' && feof($Unused))
                  && ((string) @fread($Torn['whole'][2], 8192) === '' && feof($Torn['whole'][2]));
            });
            // ! As a client does: it closes its end too
            foreach ([$Idle, $Unused, ...$Torn['whole']] as $End) {
               fclose($End);
            }
            $passed = 1;
            while (is_file("{$signs}/pass-" . ($passed + 1))) {
               $passed++;
            }
            $outlived = $Await(static fn (): bool => is_file("{$signs}/pass-" . ($passed + 3)));

            // @ The records end
            $Got = [];
            foreach ($Rest as $name => $rest) {
               @fwrite($Torn[$name][2], $rest);
               $wire = $Take($Torn[$name]);
               $Got[$name] = [str_ends_with($wire, "\r\n\r\n{$first}"), stripos($wire, "\r\nConnection: close") !== false];
               foreach ($Torn[$name] as $End) {
                  fclose($End);
               }
            }
            $second = $ended ? $Await(static fn (): string|false => $Ask('/')) : false;

            // :
            return [
               'the state the reload finds' => [$shaken, $answered, $split, $healed, $torn],
               'idle, unused, once in two parts: ended' => $ended,
               'three more passes' => $outlived,
               'the first request of a connection: whole, Connection: close' => $Got['first'],
               'a later one: whole, Connection: close' => $Got['later'],
               'a new worker answers' => $second !== false && $second !== $first,
            ];
         });
         // @ Stuck
         $Stuck = $Run(false, 2, static function (int $master, string $signs, Closure $Dial, Closure $Ask, string $first) use ($Await): array {
            $Client = $Dial();
            if ($Client === false) {
               return ['connected' => false];
            }
            fwrite($Client, "GET /defer HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $deferred = $Await(static fn (): bool => is_file("{$signs}/deferred"));
            $settings = [$Ask('/settings')];
            file_put_contents("{$signs}/probe.ini", "serialize_precision = 6\nprecision = 6\n");

            // @ Reload, late in a wall-clock second: a budget counted in those would end early
            $Await(static fn (): bool => fmod(microtime(true), 1.0) > 0.6);
            $started = hrtime(true);
            posix_kill($master, SIGUSR2);
            $wire = '';
            $ended = $Await(static function () use ($Client, &$wire): bool {
               $wire .= (string) @fread($Client, 8192);

               return feof($Client);
            });
            $lasted = hrtime(true) - $started;
            $second = $Await(static fn (): string|false => $Ask('/'));
            fclose($Client);
            $settings[] = $Ask('/settings');

            // :
            return [
               'in progress' => $deferred,
               'cut, unanswered' => [$ended, $wire],
               'not before the budget is over' => $lasted >= 2_000_000_000,
               'a new worker answers' => $second !== false && $second !== $first,
               'the -d of the launch and the php.ini of the moment' => $settings,
            ];
         });
      }
      finally {
         exec('rm -rf ' . escapeshellarg($Storage));
      }

      yield new Assertion(description: 'a reload hands back idle, unused and busy connections at once and answers the work in progress whole')
         ->expect($Plain, Op::Identical, [
            'server up' => true,
            'the state the reload finds' => [true, true, true, true, true],
            'the reload waits for' => ['head', 'body', 'deferred', 'h2 stream', 'half', 'again', 'big'],
            'idle, unused: ended, nothing sent' => ['', ''],
            'busy: the request in progress and the one behind it' => [true, true, 2],
            'busy: only the last answer says close' => [false, true],
            'h2 idle: told and closed' => ['goaway'],
            'three more passes, then the work in progress ended' => [true, true],
            'head' => [true, true],
            'body' => 'got 10',
            'deferred' => ['deferred', 'deferred'],
            'the bytes of the download' => 8_000_000,
            'h2 stream' => ['goaway', 'ended 1 deferred'],
            'a new worker answers' => true,
         ])
         ->assert();

      yield new Assertion(description: 'over TLS too, where part of a record is a request in progress nothing else tells')
         ->expect($Secure, Op::Identical, [
            'server up' => true,
            'the state the reload finds' => [true, true, true, true, true],
            'idle, unused, once in two parts: ended' => true,
            'three more passes' => true,
            'the first request of a connection: whole, Connection: close' => [true, true],
            'a later one: whole, Connection: close' => [true, true],
            'a new worker answers' => true,
         ])
         ->assert();

      yield new Assertion(description: 'work that never ends is cut when the budget is over, not before; the fresh image has the options of the launch and reads php.ini again')
         ->expect($Stuck, Op::Identical, [
            'server up' => true,
            'in progress' => true,
            'cut, unanswered' => [true, ''],
            'not before the budget is over' => true,
            'a new worker answers' => true,
            'the -d of the launch and the php.ini of the moment' => ['7 5', '7 6'],
         ])
         ->assert();
   })
);
