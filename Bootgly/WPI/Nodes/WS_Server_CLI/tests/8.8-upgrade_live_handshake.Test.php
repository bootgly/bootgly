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


/**
 * A route's WebSocket endpoint on a live HTTP node, one port (WS-14): a
 * Foreground `HTTP_Server_CLI` (one worker, plaintext, a 1 s
 * `connectionIdleTimeout`) whose `/ws` route answers
 * `$Response->upgrade($Echo)` with an anonymous echo endpoint, beside a plain
 * `/plain` route.
 *
 * - Handshake and echo: the upgrade answers `101 Switching Protocols` with
 *   the `Sec-WebSocket-Accept` of RFC 6455 §4.2.2; a text frame and a binary
 *   frame are echoed with their opcode; 16 frames written in one write are
 *   all echoed, in order; a Close 1000 is answered with a Close 1000 and the
 *   end of the connection — and a new upgrade on a fresh connection works
 *   again, six times over.
 * - Refusals, as normal HTTP responses: a plain GET of `/ws` → `400`; a bad
 *   `Sec-WebSocket-Version` → `426` with `Sec-WebSocket-Version: 13`; an
 *   HTTP/1.0 upgrade → `400`; `Expect: 100-continue` without a body → `417`;
 *   `Connection: Upgrade, close` → `400`. `Connection: keep-alive, Upgrade`
 *   upgrades (`101`) and echoes.
 * - Route cache: a route that answers `200` to a plain GET (stored by the
 *   route cache, replayed to the next plain GETs) and upgrades when the
 *   request carries `Upgrade` is never replayed to the upgrade request: it
 *   gets its `101`, and its session echoes.
 * - WS-4: a GET `/ws` and an RSV2-flagged frame in the same write — the frame
 *   is decoded behind the `101` as a pipelined one: the `101` arrives, then
 *   only a Close 1002 (nothing echoed), and the connection ends within about
 *   2 s.
 * - Idle: an endpoint with `heartbeatInterval: 0` keeps its session open
 *   past twice the HTTP `connectionIdleTimeout` (the WebSocket session
 *   replaced the HTTP idle reaper) and still echoes, while an idle HTTP
 *   keep-alive connection on the same port is reaped (the control).
 * - `/plain` still answers `200` on the same port at the end.
 */
return new Test(
   description: 'WS-14: a live HTTP route upgrades to a WebSocket on its own port — handshake, echo, refusals, route cache, idle',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('WSU_HANDSHAKE_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as WSEvents;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

// ! Built once, before the fork, and captured by the routes
$Echo = new Upgrade(anonymous: true);
$Echo->on(WSEvents::MessageReceived, static fn (Session $Session, Message $Message): string => $Message->payload);
$Idle = new Upgrade(anonymous: true, heartbeatInterval: 0);
$Idle->on(WSEvents::MessageReceived, static fn (Session $Session, Message $Message): string => $Message->payload);
$hits = 0;

final class UpgradeLiveHandshakeServer extends HTTP_Server_CLI
{
}

$Server = new UpgradeLiveHandshakeServer(Modes::Foreground);
$Server->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('WSU_HANDSHAKE_PORT'),
   workers: 1,
   connectionIdleTimeout: 1,
))
   ->on(Events::RequestReceived, function (Request $Request, Response $Response, Router $Router) use ($Echo, $Idle, &$hits) {
      yield $Router->route('/plain', static fn (Request $Request, Response $Response) => $Response(body: 'plain'));
      yield $Router->route('/ws', static fn (Request $Request, Response $Response) => $Response->upgrade($Echo));
      yield $Router->route('/idle', static fn (Request $Request, Response $Response) => $Response->upgrade($Idle));
      // # One URI: a cached page for a plain GET, an upgrade when asked to
      yield $Router->route('/cached', static function (Request $Request, Response $Response) use ($Echo, &$hits): Response {
         $hits++;

         return isSet($Request->headers['upgrade'])
            ? $Response->upgrade($Echo)
            : $Response(body: "page {$hits}");
      }, cache: ['TTL' => 60]);
      yield $Router->route('/*', static fn (Request $Request, Response $Response) => $Response->code(404)->send('not found'));
   })
   ->start();
PHP;

      // @ Reserve a free loopback port.
      $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }
      $Storage = Temporaries::reserve('upgrade-live-handshake');
      $log = "{$Storage}/server.log";

      $key = 'dGhlIHNhbXBsZSBub25jZQ==';
      $accept = base64_encode(sha1("{$key}258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true));
      /** An upgrade request head. */
      $Upgrade = static function (string $URI, string $extra = '', string $connection = 'Upgrade', string $version = '13', string $protocol = 'HTTP/1.1') use ($port, $key): string {
         return "GET {$URI} {$protocol}\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: {$connection}\r\nSec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: {$version}\r\n{$extra}\r\n";
      };
      /** A masked client frame; `$flags` adds RSV bits to the first byte. */
      $Frame = static function (int $opcode, string $payload, int $flags = 0): string {
         $length = strlen($payload);
         $head = chr(0x80 | $flags | $opcode);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else if ($length < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $length);
         }
         else {
            $head .= chr(0x80 | 127) . pack('J', $length);
         }
         $mask = "\x37\xfa\x21\x3d";
         $masked = $payload ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);

         return "{$head}{$mask}{$masked}";
      };
      /** A connected client, or false. */
      $Open = static function () use ($port) {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, 2);

         return $Client;
      };
      /**
       * Read one response head, past interim `1xx` heads other than `101`.
       *
       * @return array{0:string,1:array<string,string>,2:array<int,string>} [status line, lowercase fields, interim status lines]
       */
      $Head = static function ($Client): array {
         $Interim = [];
         while (true) {
            $head = '';
            while (str_contains($head, "\r\n\r\n") === false) {
               $byte = @fread($Client, 1);
               if ($byte === false || $byte === '') {
                  break;
               }
               $head .= $byte;
            }
            $Lines = explode("\r\n", rtrim($head, "\r\n"));
            $status = (string) array_shift($Lines);
            $Fields = [];
            foreach ($Lines as $line) {
               $colon = strpos($line, ':');
               if ($colon !== false) {
                  $Fields[strtolower(substr($line, 0, $colon))] = trim(substr($line, $colon + 1));
               }
            }
            if (preg_match('/^HTTP\/1\.[01] 1\d\d/', $status) === 1 && str_starts_with($status, 'HTTP/1.1 101') === false) {
               $Interim[] = $status;
               continue;
            }

            return [$status, $Fields, $Interim];
         }
      };
      /** A response body of the head's Content-Length. */
      $Body = static function ($Client, array $Fields): string {
         $length = (int) ($Fields['content-length'] ?? 0);
         $body = '';
         while (strlen($body) < $length) {
            $chunk = @fread($Client, $length - strlen($body));
            if ($chunk === false || $chunk === '') {
               break;
            }
            $body .= $chunk;
         }

         return $body;
      };
      /**
       * Read frames until `$count` are complete (`0`: to the end), the
       * connection ends, or `$seconds` pass.
       *
       * @return array{0:array<int,array{0:int,1:string}>,1:string} [[opcode, payload or "code reason"], end]
       */
      $Frames = static function ($Client, int $count, float $seconds = 2.0): array {
         stream_set_blocking($Client, false);
         $wire = '';
         $Frames = [];
         $end = 'timeout';
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            $Read = [$Client];
            $Write = null;
            $Except = null;
            if (@stream_select($Read, $Write, $Except, 0, 50_000) === 0) {
               continue;
            }
            $chunk = @fread($Client, 65536);
            if ($chunk === false) {
               $end = 'reset';
               break;
            }
            if ($chunk === '') {
               if (feof($Client)) {
                  $end = 'eof';
                  break;
               }
               continue;
            }
            $wire .= $chunk;
            // @@ Every complete frame
            while (strlen($wire) >= 2) {
               $opcode = ord($wire[0]) & 0x0f;
               $length = ord($wire[1]) & 0x7f;
               $at = 2;
               if ($length === 126) {
                  if (strlen($wire) < 4) {
                     break;
                  }
                  $length = (int) (unpack('n', substr($wire, 2, 2))[1] ?? 0);
                  $at = 4;
               }
               else if ($length === 127) {
                  if (strlen($wire) < 10) {
                     break;
                  }
                  $length = (int) (unpack('J', substr($wire, 2, 8))[1] ?? 0);
                  $at = 10;
               }
               if (strlen($wire) < $at + $length) {
                  break;
               }
               $payload = substr($wire, $at, $length);
               $Frames[] = $opcode === 0x8
                  ? [$opcode, trim((string) (unpack('n', $payload)[1] ?? '') . ' ' . substr($payload, 2))]
                  : [$opcode, $payload];
               $wire = (string) substr($wire, $at + $length);
            }
            if ($count > 0 && count($Frames) >= $count) {
               $end = 'ok';
               break;
            }
         }
         stream_set_blocking($Client, true);

         return [$Frames, $end];
      };
      /**
       * One upgrade on a fresh connection.
       *
       * @return array{0:mixed,1:string,2:array<string,string>,3:array<int,string>} [client or false, status line, fields, interim]
       */
      $Dial = static function (string $request) use ($Open, $Head): array {
         $Client = $Open();
         if ($Client === false) {
            return [false, '', [], []];
         }
         fwrite($Client, $request);
         [$status, $Fields, $Interim] = $Head($Client);

         return [$Client, $status, $Fields, $Interim];
      };
      /**
       * A plain GET on a fresh connection.
       *
       * @return array{0:string,1:string}
       */
      $Get = static function (string $URI) use ($Open, $Head, $Body, $port): array {
         $Client = $Open();
         if ($Client === false) {
            return ['', ''];
         }
         fwrite($Client, "GET {$URI} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n\r\n");
         [$status, $Fields] = $Head($Client);
         $body = $Body($Client, $Fields);
         fclose($Client);

         return [$status, $body];
      };

      $Environment = (array) getenv();
      $Environment['WSU_HANDSHAKE_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['WSU_HANDSHAKE_PORT'] = (string) $port;
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

      $Observed = [];
      $Echo = [];
      $Refusals = [];
      $Cache = [];
      $Fault = [];
      $Idle = [];
      $master = 0;
      $Process = null;
      $Pipes = [];
      $clean = false;
      $output = '';
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

         // @ Wait until `/plain` answers
         $up = false;
         $deadline = hrtime(true) + 10_000_000_000;
         while ($master > 0 && $up === false && hrtime(true) < $deadline) {
            usleep(50_000);
            $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.5);
            if ($Probe !== false) {
               fclose($Probe);
               $up = $Get('/plain') === ['HTTP/1.1 200 OK', 'plain'];
            }
         }
         $Observed['/plain answers 200 at boot'] = $up;

         if ($up) {
            // --- (a) Handshake and echo
            [$Client, $status, $Fields] = $Dial($Upgrade('/ws'));
            $Echo['101 Switching Protocols'] = $status;
            $Echo['Upgrade / Connection fields'] = [$Fields['upgrade'] ?? null, $Fields['connection'] ?? null];
            $Echo['Sec-WebSocket-Accept is RFC 6455'] = ($Fields['sec-websocket-accept'] ?? null) === $accept;
            if ($Client !== false) {
               fwrite($Client, $Frame(0x1, 'hello'));
               $Echo['text echo'] = $Frames($Client, 1)[0];
               fwrite($Client, $Frame(0x2, "\x00\x01\xfe\xff"));
               [$Binary] = $Frames($Client, 1);
               $Echo['binary echo'] = array_map(static fn (array $Pair): array => [$Pair[0], bin2hex($Pair[1])], $Binary);
               // ! 16 frames, one write
               $burst = '';
               for ($index = 0; $index < 16; $index++) {
                  $burst .= $Frame(0x1, "f{$index}");
               }
               fwrite($Client, $burst);
               [$Burst, $end] = $Frames($Client, 16);
               $Echo['16 frames in one write, echoed in order'] = [
                  array_map(static fn (array $Pair): string => "{$Pair[0]}:{$Pair[1]}", $Burst),
                  $end,
               ];
               fwrite($Client, $Frame(0x8, pack('n', 1000)));
               $Echo['Close 1000 answered by Close 1000, then the end'] = $Frames($Client, 0);
               fclose($Client);
            }
            // @@ Close 1000, then a new upgrade on a fresh connection
            $rounds = 0;
            for ($round = 1; $round <= 6; $round++) {
               [$Client, $status] = $Dial($Upgrade('/ws'));
               if ($Client === false) {
                  continue;
               }
               fwrite($Client, $Frame(0x1, "round {$round}"));
               $Reply = $Frames($Client, 1);
               fwrite($Client, $Frame(0x8, pack('n', 1000)));
               $Closing = $Frames($Client, 0);
               fclose($Client);
               if (
                  $status === 'HTTP/1.1 101 Switching Protocols'
                  && $Reply === [[[0x1, "round {$round}"]], 'ok']
                  && $Closing === [[[0x8, '1000']], 'eof']
               ) {
                  $rounds++;
               }
            }
            $Echo['close 1000 + re-upgrade on fresh connections (6 rounds)'] = $rounds;

            // --- (a) Refusals: normal HTTP responses
            $Refuse = static function (string $request) use ($Dial): array {
               [$Client, $status, $Fields, $Interim] = $Dial($request);
               if ($Client !== false) {
                  fclose($Client);
               }

               return [$status, $Fields, $Interim];
            };
            $Refusals['plain GET /ws'] = $Refuse("GET /ws HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n\r\n")[0];
            [$status, $Fields] = $Refuse($Upgrade('/ws', version: '8'));
            $Refusals['Sec-WebSocket-Version: 8'] = [$status, $Fields['sec-websocket-version'] ?? null];
            // ! The status alone: the version of the status line is not this row's
            $Refusals['HTTP/1.0 upgrade'] = substr($Refuse($Upgrade('/ws', protocol: 'HTTP/1.0'))[0], 9);
            [$status, $Fields, $Interim] = $Refuse($Upgrade('/ws', extra: "Expect: 100-continue\r\n"));
            $Refusals['Expect: 100-continue without a body'] = $status;
            $Refusals['Connection: Upgrade, close'] = $Refuse($Upgrade('/ws', connection: 'Upgrade, close'))[0];
            [$Client, $status] = $Dial($Upgrade('/ws', connection: 'keep-alive, Upgrade'));
            $Reply = null;
            if ($Client !== false) {
               fwrite($Client, $Frame(0x1, 'kept'));
               $Reply = $Frames($Client, 1);
               fclose($Client);
            }
            $Refusals['Connection: keep-alive, Upgrade'] = [$status, $Reply];

            // --- (a) Route cache: the stored page is never replayed to an upgrade
            $Cache['plain GETs of /cached (the first stored, the next replayed)'] = [
               $Get('/cached'),
               $Get('/cached'),
               $Get('/cached'),
            ];
            [$Client, $status] = $Dial($Upgrade('/cached'));
            $Reply = null;
            if ($Client !== false) {
               fwrite($Client, $Frame(0x1, 'cached ws'));
               $Reply = $Frames($Client, 1);
               fclose($Client);
            }
            $Cache['an upgrade of /cached'] = [$status, $Reply];
            $Cache['a plain GET of /cached after it'] = $Get('/cached');

            // --- (a) WS-4: a faulting frame pipelined behind the head gets its Close
            $Client = $Open();
            if ($Client !== false) {
               $sent = hrtime(true);
               fwrite($Client, $Upgrade('/ws') . $Frame(0x1, 'rsv2', 0x20));
               [$status] = $Head($Client);
               [$After, $end] = $Frames($Client, 0, 3.0);
               $elapsed = (hrtime(true) - $sent) / 1e9;
               fclose($Client);
               $Fault['the 101 arrives'] = $status;
               $Fault['frames before the end'] = $After;
               $Fault['the connection ends within 2 s'] = ($end === 'eof' || $end === 'reset') && $elapsed < 2.0;
            }

            // --- (b) Idle: the session outlives the HTTP idle reaper
            $Keep = $Open();
            $kept = false;
            if ($Keep !== false) {
               fwrite($Keep, "GET /plain HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n\r\n");
               [$status, $Fields] = $Head($Keep);
               $kept = $status === 'HTTP/1.1 200 OK' && $Body($Keep, $Fields) === 'plain';
            }
            [$Client, $status] = $Dial($Upgrade('/idle'));
            $Idle['101 Switching Protocols'] = $status;
            $silent = hrtime(true);
            // ! Silence on both: no frame, no heartbeat, past 2x the 1 s timeout
            $Reaped = $Keep === false ? [[], 'none'] : $Frames($Keep, 0, 3.5);
            $Idle['control: an idle HTTP keep-alive connection is reaped'] = $kept
               && ($Reaped[1] === 'eof' || $Reaped[1] === 'reset');
            $remaining = 3.5 - (hrtime(true) - $silent) / 1e9;
            if ($remaining > 0) {
               usleep((int) ($remaining * 1_000_000));
            }
            $Reply = null;
            if ($Client !== false) {
               $Quiet = $Frames($Client, 0, 0.2);
               $Idle['the session stayed open and silent (3.5 s)'] = $Quiet;
               fwrite($Client, $Frame(0x1, 'still here'));
               $Reply = $Frames($Client, 1);
               fclose($Client);
            }
            $Idle['it still echoes'] = $Reply;
            if ($Keep !== false) {
               fclose($Keep);
            }

            // --- /plain still answers on the same port
            $Observed['/plain answers 200 at the end'] = $Get('/plain') === ['HTTP/1.1 200 OK', 'plain'];
         }
         $Observed['the server is still running'] = is_resource($Process) && proc_get_status($Process)['running'];
      }
      finally {
         // ! The whole session group; never PID 0/-1 (this runner's group)
         if ($master > 0) {
            posix_kill(-$master, SIGKILL);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         $cleanup = hrtime(true) + 2_000_000_000;
         while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }
         $clean = $master > 0 && posix_kill(-$master, 0) === false;
         $output = (string) @file_get_contents($log);

         // ! Remove only inside the reserved storage, which sits under its root
         $real = realpath($Storage);
         $root = realpath(dirname($Storage));
         if ($real !== false && $root !== false && str_starts_with($real, "{$root}/")) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Entries as $Entry) {
               $path = $Entry->getPathname();
               if (str_starts_with($path, "{$real}/") === false) {
                  continue;
               }
               if ($Entry->isDir() && $Entry->isLink() === false) {
                  @rmdir($path);
               }
               else {
                  @unlink($path);
               }
            }
            @rmdir($real);
         }
      }
      $Observed['no crash logged'] = str_contains($output, 'crashed') === false;
      $Observed['group clean'] = $clean;

      yield new Assertion(description: 'the server booted, kept /plain on its port, and stopped clean')
         ->expect($Observed, Op::Identical, [
            '/plain answers 200 at boot' => true,
            '/plain answers 200 at the end' => true,
            'the server is still running' => true,
            'no crash logged' => true,
            'group clean' => true,
         ])
         ->assert();

      yield new Assertion(description: 'the upgrade answers 101 with the RFC accept key; text, binary and 16 one-write frames echo; Close 1000 and re-upgrades work')
         ->expect($Echo, Op::Identical, [
            '101 Switching Protocols' => 'HTTP/1.1 101 Switching Protocols',
            'Upgrade / Connection fields' => ['websocket', 'Upgrade'],
            'Sec-WebSocket-Accept is RFC 6455' => true,
            'text echo' => [[0x1, 'hello']],
            'binary echo' => [[0x2, '0001feff']],
            '16 frames in one write, echoed in order' => [
               array_map(static fn (int $index): string => "1:f{$index}", range(0, 15)),
               'ok',
            ],
            'Close 1000 answered by Close 1000, then the end' => [[[0x8, '1000']], 'eof'],
            'close 1000 + re-upgrade on fresh connections (6 rounds)' => 6,
         ])
         ->assert();

      yield new Assertion(description: 'a malformed or unsupported handshake is refused with a normal HTTP response; keep-alive, Upgrade upgrades')
         ->expect($Refusals, Op::Identical, [
            'plain GET /ws' => 'HTTP/1.1 400 Bad Request',
            'Sec-WebSocket-Version: 8' => ['HTTP/1.1 426 Upgrade Required', '13'],
            'HTTP/1.0 upgrade' => '400 Bad Request',
            'Expect: 100-continue without a body' => 'HTTP/1.1 417 Expectation Failed',
            'Connection: Upgrade, close' => 'HTTP/1.1 400 Bad Request',
            'Connection: keep-alive, Upgrade' => ['HTTP/1.1 101 Switching Protocols', [[[0x1, 'kept']], 'ok']],
         ])
         ->assert();

      yield new Assertion(description: 'route cache: a page stored for a plain GET is replayed to plain GETs, never to the upgrade request')
         ->expect($Cache, Op::Identical, [
            'plain GETs of /cached (the first stored, the next replayed)' => [
               ['HTTP/1.1 200 OK', 'page 1'],
               ['HTTP/1.1 200 OK', 'page 1'],
               ['HTTP/1.1 200 OK', 'page 1'],
            ],
            'an upgrade of /cached' => ['HTTP/1.1 101 Switching Protocols', [[[0x1, 'cached ws']], 'ok']],
            'a plain GET of /cached after it' => ['HTTP/1.1 200 OK', 'page 1'],
         ])
         ->assert();

      yield new Assertion(description: 'WS-4: a faulting frame in the upgrade write gets the 101, then only its Close 1002, and the connection ends')
         ->expect($Fault, Op::Identical, [
            'the 101 arrives' => 'HTTP/1.1 101 Switching Protocols',
            'frames before the end' => [[0x8, '1002']],
            'the connection ends within 2 s' => true,
         ])
         ->assert();

      yield new Assertion(description: 'idle: a session without heartbeat outlives the 1 s HTTP idle reaper and still echoes')
         ->expect($Idle, Op::Identical, [
            '101 Switching Protocols' => 'HTTP/1.1 101 Switching Protocols',
            'control: an idle HTTP keep-alive connection is reaped' => true,
            'the session stayed open and silent (3.5 s)' => [[], 'timeout'],
            'it still echoes' => [[[0x1, 'still here']], 'ok'],
         ])
         ->assert();
   })
);
