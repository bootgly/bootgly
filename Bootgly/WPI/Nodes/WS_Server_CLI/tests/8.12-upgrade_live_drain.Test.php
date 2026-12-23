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
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;


// ! Embedded fixture: a real Foreground server, run as this file, so a
//   reload re-executes it (the master re-runs its own entry script)
if (
   realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)
   && ($_SERVER['argv'][1] ?? null) === '--ws-upgrade-drain-probe'
) {
   $root = rtrim((string) ($_SERVER['argv'][2] ?? ''), '/');
   $node = (string) ($_SERVER['argv'][3] ?? '');
   $port = (int) ($_SERVER['argv'][4] ?? 0);
   $maxRequests = (int) ($_SERVER['argv'][5] ?? 0);
   // ?
   if (
      realpath("{$root}/autoboot.php") === false
      || $port < 1024 || $port > 65535
      || in_array($node, ['http', 'ws'], true) === false
   ) {
      exit(2);
   }
   // ! A reload re-executes this file in the same session: setsid() then fails, harmlessly
   @posix_setsid();

   $_SERVER['SCRIPT_FILENAME'] = '';
   require "{$root}/autoboot.php";

   // ! A short drain, so a session the drain held would show against it
   TCP_Server_CLI::$drainTimeout = 4;

   // # The dedicated WebSocket server
   if ($node === 'ws') {
      $Server = new WS_Server_CLI(Modes::Foreground);
      $Server->configure(new WS_Server_CLI\Configs(host: '127.0.0.1', port: $port, workers: 1));
      $Server->on(
         WS_Server_CLI\Events::MessageReceived,
         static fn ($Session, $Message): string => $Message->payload === 'pid' ? (string) getmypid() : $Message->payload
      );
      $Server->start();
      exit(0);
   }

   // # The HTTP node: the endpoint is built once, before the fork
   $Echo = new Upgrade(anonymous: true);
   $Echo->on(
      WS_Server_CLI\Events::MessageReceived,
      static fn (Session $Session, Message $Message): string => $Message->payload === 'pid' ? (string) getmypid() : $Message->payload
   );

   $Server = new HTTP_Server_CLI(Modes::Foreground);
   $Server->configure(new HTTP_Server_CLI\Configs(
      host: '127.0.0.1',
      port: $port,
      workers: 1,
      maxRequests: $maxRequests,
      jitter: 0.0,
   ));
   $Server->on(
      HTTP_Server_CLI\Events::RequestReceived,
      static function (Request $Request, Response $Response, Router $Router) use ($Echo): Generator {
         yield $Router->route('/pid', static fn (Request $Request, Response $Response): Response => $Response(body: (string) getmypid()));
         yield $Router->route('/ws', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Echo));
         // # Accepted at once, then held until the worker drains
         yield $Router->route('/ws-defer', static fn (Request $Request, Response $Response): Response => $Response->defer(
            static function (Response $Deferred) use ($Echo): void {
               $Deferred->upgrade($Echo);

               $until = hrtime(true) + 8_000_000_000;
               // @@
               while (TCP_Server_CLI::$draining === false && hrtime(true) < $until) {
                  usleep(20_000);
                  $Deferred->wait();
               }
            }
         ));
      }
   );
   $Server->start();
   exit(0);
}


/**
 * WS-14 (drain, live) — a worker that drains or stops says goodbye to its
 * WebSocket sessions: each one gets a Close frame with `1001 Going Away` and
 * its connection ends at once — long before `drainTimeout` (4 s here) would
 * cut it — on the HTTP node, where the session came from a route's
 * `$Response->upgrade()`, as on the dedicated `WS_Server_CLI`. A drain
 * (recycle, reload) sends the Close when it starts, before its first
 * once-a-second tick (under 0.9 s).
 *
 * HTTP node (`HTTP_Server_CLI`, one worker, Foreground, this file re-run as
 * the server so a reload re-executes it):
 * - recycling (`maxRequests: 3`, `jitter: 0`): a plain request (1), the
 *   upgrade — the session counts as one request — (2), and a request on
 *   another connection (3) recycle the worker; the session gets `1001` and
 *   EOF under 2 s, and the replacement worker answers the next request;
 * - reload (SIGUSR2 to the master): the session gets `1001` and EOF under
 *   2 s. An upgrade request half sent when the drain begins, and completed
 *   during it, is refused with `503` — never `101` — both on a keep-alive
 *   connection that already carried a request and on one that carried none,
 *   whose rest comes 1.5 s into it (without a half request the drain closes
 *   both, idle): on this node no session is ever established after
 *   the drain began, so the drain's every-tick retire pass has no session to
 *   reach there. A deferred upgrade accepted before the drain and emitted
 *   during it serializes no `101`: `503`, then the connection closes. The
 *   fresh image serves upgrades again;
 * - stop (SIGTERM to the master): a session of the fresh image gets `1001`
 *   and EOF under 2 s.
 *
 * Dedicated `WS_Server_CLI` (one worker): reload and stop give the session
 * `1001` and EOF under 2 s too. A handshake half sent when the reload begins
 * is not cut: its rest comes 1.5 s into the drain and gets the `101` from the
 * draining worker, then `1001` at the drain's next tick, within ~1 s: the
 * every-tick retire pass reaches it. A connection that never sent a byte is
 * closed while that one is still awaited, with nothing sent: it would hold the
 * reload until its idle timeout (15 s).
 */
return new Test(
   description: 'WS-14: draining, reloading and stopping workers close WebSocket sessions with 1001 at once, on the HTTP node and the dedicated server',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      // ! Storage of this spec alone: state, PID and handoff files, the server logs
      $Storage = Temporaries::reserve('upgrade-live-drain');

      /** A free loopback port. */
      $Reserve = static function (): int {
         $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }

         // :
         return (int) substr($name, (int) strrpos($name, ':') + 1);
      };
      /**
       * A connection to `$port`, retried until `$wait` seconds pass.
       *
       * @return false|resource
       */
      $Dial = static function (int $port, float $wait = 1.0) {
         $until = hrtime(true) + (int) ($wait * 1_000_000_000);
         do {
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.5);
            if ($Client !== false) {
               stream_set_timeout($Client, 2);

               return $Client;
            }
            usleep(50_000);
         } while (hrtime(true) < $until);

         // :
         return false;
      };
      /** A WebSocket handshake request. */
      $Upgrade = static fn (string $path, int $port): string => "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n"
         . "Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
         . "Sec-WebSocket-Version: 13\r\n\r\n";
      /** A masked client frame (zero mask key: the payload as it is). */
      $Frame = static fn (int $opcode, string $payload): string => chr(0x80 | $opcode) . chr(0x80 | strlen($payload))
         . "\x00\x00\x00\x00{$payload}";
      /**
       * One response head (and its Content-Length body), blocking.
       *
       * @param resource $Client
       *
       * @return array{0:int,1:string} [status (0 when none), body]
       */
      $Answer = static function ($Client): array {
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               return [0, $head];
            }
            $head .= $byte;
         }
         $length = preg_match('/^Content-Length:\s*(\d+)/mi', $head, $Match) === 1 ? (int) $Match[1] : 0;
         $body = '';
         while (strlen($body) < $length) {
            $chunk = @fread($Client, $length - strlen($body));
            if ($chunk === false || $chunk === '') {
               break;
            }
            $body .= $chunk;
         }

         // :
         return [(int) substr($head, 9, 3), $body];
      };
      /**
       * One unmasked server frame's payload (short frames), blocking.
       *
       * @param resource $Client
       */
      $Message = static function ($Client): string {
         $head = (string) @fread($Client, 2);
         if (strlen($head) < 2) {
            return '';
         }
         $length = ord($head[1]) & 0x7f;
         $payload = '';
         while (strlen($payload) < $length) {
            $chunk = @fread($Client, $length - strlen($payload));
            if ($chunk === false || $chunk === '') {
               break;
            }
            $payload .= $chunk;
         }

         // :
         return $payload;
      };
      /**
       * Decode what one connection received: the status of the HTTP head it
       * starts with (0 when none), whether a `101` appears anywhere, and the
       * WebSocket frames after a `101` (`close <code>`, `text <payload>`…).
       *
       * @return array{status:int,switched:bool,frames:array<int,string>}
       */
      $Decode = static function (string $wire): array {
         $status = str_starts_with($wire, 'HTTP/1.1 ') ? (int) substr($wire, 9, 3) : 0;
         $Frames = [];
         $at = strpos($wire, "\r\n\r\n");
         if ($status === 101 && $at !== false) {
            $offset = $at + 4;
            $total = strlen($wire);
            // @@
            while ($offset + 2 <= $total) {
               $opcode = ord($wire[$offset]) & 0x0f;
               $length = ord($wire[$offset + 1]) & 0x7f;
               if ($offset + 2 + $length > $total) {
                  $Frames[] = 'truncated';
                  break;
               }
               $payload = substr($wire, $offset + 2, $length);
               $Frames[] = match ($opcode) {
                  0x8 => 'close ' . (strlen($payload) >= 2 ? (string) unpack('n', $payload)[1] : ''),
                  0x1 => "text {$payload}",
                  default => "opcode {$opcode}",
               };
               $offset += 2 + $length;
            }
         }

         // :
         return [
            'status' => $status,
            'switched' => str_contains($wire, ' 101 '),
            'frames' => $Frames,
         ];
      };
      /**
       * Watch connections from `$t0` (hrtime): write each scheduled request at
       * its second, and record each connection's bytes, when its first head
       * ended, when a Close frame first arrived and when it reached EOF
       * (seconds after `$t0`). Stops at `$horizon` or once `$Done` says so.
       *
       * @param array<string,resource> $Clients
       * @param array<int,array{0:float,1:string,2:string}> $Schedule [second, client, bytes]
       *
       * @return array<string,array{wire:string,head:null|float,close:null|float,eof:null|float}>
       */
      $Watch = static function (array $Clients, array $Schedule, int $t0, float $horizon, Closure $Done) use ($Decode): array {
         $States = [];
         foreach ($Clients as $name => $Client) {
            stream_set_blocking($Client, false);
            $States[$name] = ['wire' => '', 'head' => null, 'close' => null, 'eof' => null];
         }
         // @@
         while (true) {
            $now = (hrtime(true) - $t0) / 1e9;
            foreach ($Schedule as $index => [$second, $name, $bytes]) {
               if ($now >= $second) {
                  @fwrite($Clients[$name], $bytes);
                  unset($Schedule[$index]);
               }
            }
            if ($now >= $horizon || ($Schedule === [] && $Done($States))) {
               break;
            }

            $Read = [];
            foreach ($Clients as $name => $Client) {
               if ($States[$name]['eof'] === null) {
                  $Read[$name] = $Client;
               }
            }
            if ($Read === []) {
               usleep(20_000);
               continue;
            }
            $Write = null;
            $Except = null;
            if (@stream_select($Read, $Write, $Except, 0, 20_000) < 1) {
               continue;
            }
            $now = (hrtime(true) - $t0) / 1e9;
            foreach ($Read as $Client) {
               $name = (string) array_search($Client, $Clients, true);
               $chunk = @fread($Client, 65_536);
               if ($chunk === false || ($chunk === '' && feof($Client))) {
                  $States[$name]['eof'] = $now;
                  continue;
               }
               $States[$name]['wire'] .= $chunk;
               if ($States[$name]['head'] === null && str_contains($States[$name]['wire'], "\r\n\r\n")) {
                  $States[$name]['head'] = $now;
               }
               if ($States[$name]['close'] === null) {
                  // ! A session handshaken before the watch receives frames only
                  $wire = $States[$name]['wire'];
                  $wire = str_starts_with($wire, 'HTTP/') ? $wire : "HTTP/1.1 101 x\r\n\r\n{$wire}";
                  foreach ($Decode($wire)['frames'] as $Frame) {
                     if (str_starts_with($Frame, 'close')) {
                        $States[$name]['close'] = $now;
                     }
                  }
               }
            }
         }

         // :
         return $States;
      };
      /**
       * Boot one server of this file's fixture, run `$Drive` against it,
       * then end its session group. `$Drive` gets the port, the master PID
       * and the process; it returns its observations.
       *
       * @return array<string,mixed>
       */
      $Run = static function (string $node, int $maxRequests, Closure $Drive) use ($Storage, $Reserve, $Dial): array {
         $port = $Reserve();
         $log = "{$Storage}/{$node}-{$port}.log";

         $Environment = (array) getenv();
         $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

         $Observed = [];
         $master = 0;
         $Process = null;
         try {
            $Process = proc_open(
               [
                  PHP_BINARY, '-d', 'opcache.jit=0', __FILE__,
                  '--ws-upgrade-drain-probe', BOOTGLY_ROOT_BASE, $node, (string) $port, (string) $maxRequests,
               ],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
               $Pipes,
               BOOTGLY_ROOT_BASE,
               $Environment,
            );
            $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

            // @ Wait until it accepts — a bare connection is no request
            $Probe = $master > 0 ? $Dial($port, 10.0) : false;
            if ($Probe !== false) {
               fclose($Probe);
            }
            $Observed['server up'] = $Probe !== false;
            if ($Probe !== false) {
               $Observed += $Drive($port, $master, $Process);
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
            $cleanup = hrtime(true) + 2_000_000_000;
            while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
               usleep(10_000);
            }
            $Observed['group clean'] = $master > 0 && posix_kill(-$master, 0) === false;
         }
         $Observed['no crash logged'] = str_contains((string) @file_get_contents($log), 'crashed') === false;

         // :
         return $Observed;
      };
      /** Whether the master process ended within `$seconds`. */
      $Exit = static function ($Process, float $seconds): bool {
         $until = hrtime(true) + (int) ($seconds * 1_000_000_000);
         while (is_resource($Process) && proc_get_status($Process)['running'] && hrtime(true) < $until) {
            usleep(20_000);
         }

         // :
         return is_resource($Process) && proc_get_status($Process)['running'] === false;
      };
      /**
       * A session on `$port`: handshaken, and its echo proved; or false.
       *
       * @return false|resource
       */
      $Open = static function (int $port, string $path, float $wait = 1.0) use ($Dial, $Upgrade, $Answer, $Frame, $Message) {
         $Client = $Dial($port, $wait);
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, (int) ceil(max(2.0, $wait)));
         fwrite($Client, $Upgrade($path, $port));
         [$status] = $Answer($Client);
         stream_set_timeout($Client, 2);
         fwrite($Client, $Frame(0x1, 'ping'));
         if ($status !== 101 || $Message($Client) !== 'ping') {
            fclose($Client);

            return false;
         }

         // :
         return $Client;
      };
      /** A request's answer on a fresh connection: [status, body]. */
      $Ask = static function (int $port, string $path) use ($Dial, $Answer): array {
         $Client = $Dial($port);
         if ($Client === false) {
            return [0, ''];
         }
         fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
         $Result = $Answer($Client);
         fclose($Client);

         // :
         return $Result;
      };
      /** Whether every named watched connection reached EOF. */
      $Ended = static fn (array $States, array $names): bool => array_filter(
         $names,
         static fn (string $name): bool => $States[$name]['eof'] === null
      ) === [];
      /** Seconds rounded for the failure messages. */
      $Round = static fn (null|float $seconds): null|float => $seconds === null ? null : round($seconds, 3);

      $Timings = [];
      try {
         // @ HTTP node — recycling: plain request (1), upgrade (2), plain request (3)
         $Recycle = $Run('http', 3, static function (int $port) use ($Open, $Ask, $Watch, $Decode, $Dial, &$Timings, $Round): array {
            [$status, $first] = $Ask($port, '/pid');
            $Session = $Open($port, '/ws');
            if ($status !== 200 || $Session === false) {
               return ['session open and echoing' => false];
            }

            $Trigger = $Dial($port);
            if ($Trigger === false) {
               return ['session open and echoing' => true, 'trigger connected' => false];
            }
            $t0 = hrtime(true);
            fwrite($Trigger, "GET /pid HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
            $States = $Watch(
               ['session' => $Session, 'trigger' => $Trigger],
               [],
               $t0,
               3.0,
               static fn (array $States): bool => $States['session']['eof'] !== null && $States['trigger']['eof'] !== null
            );
            fclose($Session);
            fclose($Trigger);
            $Decoded = $Decode('HTTP/1.1 101 x' . "\r\n\r\n" . $States['session']['wire']);
            $Timings['recycle'] = ['close' => $Round($States['session']['close']), 'eof' => $Round($States['session']['eof'])];

            // @ The replacement serves the slot
            $replacement = 0;
            $until = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $until) {
               [$code, $body] = $Ask($port, '/pid');
               if ($code === 200 && $body !== $first) {
                  $replacement = (int) $body;
                  break;
               }
               usleep(100_000);
            }

            // :
            return [
               'session open and echoing' => true,
               'trigger connected' => true,
               'the third request is answered' => str_starts_with($States['trigger']['wire'], 'HTTP/1.1 200'),
               'session: Close 1001 and nothing else' => $Decoded['frames'] === ['close 1001'],
               'session: EOF under 2 s' => $States['session']['eof'] !== null && $States['session']['eof'] < 2.0,
               'session: Close before the first drain tick' => $States['session']['close'] !== null && $States['session']['close'] < 0.9,
               'a replacement worker answers next' => $replacement > 0,
            ];
         });
         // @ HTTP node — reload, then stop on the fresh image
         $HTTP = $Run('http', 0, static function (int $port, int $master, $Process) use ($Open, $Dial, $Answer, $Upgrade, $Watch, $Decode, $Ended, $Exit, &$Timings, $Round): array {
            $Session = $Open($port, '/ws');
            $Keep = $Dial($port);
            $Late = $Dial($port);
            $Deferred = $Dial($port);
            if ($Session === false || $Keep === false || $Late === false || $Deferred === false) {
               return ['session open and echoing' => $Session !== false, 'peers connected' => false];
            }
            fwrite($Keep, "GET /pid HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n\r\n");
            [$kept] = $Answer($Keep);
            fwrite($Deferred, $Upgrade('/ws-defer', $port));
            // ! Half an upgrade request keeps a connection open in the drain
            $half = substr($Upgrade('/ws', $port), 0, 40);
            $rest = substr($Upgrade('/ws', $port), 40);
            fwrite($Keep, $half);
            fwrite($Late, $half);
            // ! The deferred upgrade is accepted and held; the late peer is accepted
            usleep(300_000);
            stream_set_blocking($Deferred, false);
            $early = (string) @fread($Deferred, 4096);

            $t0 = hrtime(true);
            posix_kill($master, SIGUSR2);
            $States = $Watch(
               ['session' => $Session, 'keep' => $Keep, 'late' => $Late, 'deferred' => $Deferred],
               [[0.4, 'keep', $rest], [1.5, 'late', $rest]],
               $t0,
               3.5,
               static fn (array $States): bool => $Ended($States, ['session', 'deferred'])
                  && $States['keep']['head'] !== null
                  && $States['late']['head'] !== null
            );
            foreach ([$Session, $Keep, $Late, $Deferred] as $Client) {
               fclose($Client);
            }
            $Timings['http reload'] = [
               'close' => $Round($States['session']['close']),
               'eof' => $Round($States['session']['eof']),
               'deferred eof' => $Round($States['deferred']['eof']),
            ];
            $SessionDecoded = $Decode("HTTP/1.1 101 x\r\n\r\n{$States['session']['wire']}");
            $KeepDecoded = $Decode($States['keep']['wire']);
            $LateDecoded = $Decode($States['late']['wire']);
            $DeferredDecoded = $Decode($States['deferred']['wire']);

            // @ The fresh image serves upgrades again; then it stops
            $Fresh = $Open($port, '/ws', 10.0);
            $Stopped = [];
            $exited = false;
            if ($Fresh !== false) {
               $t1 = hrtime(true);
               posix_kill($master, SIGTERM);
               $Stopped = $Watch(
                  ['fresh' => $Fresh],
                  [],
                  $t1,
                  3.0,
                  static fn (array $States): bool => $States['fresh']['eof'] !== null
               );
               fclose($Fresh);
               $exited = $Exit($Process, 5.0);
               $Timings['http stop'] = ['close' => $Round($Stopped['fresh']['close']), 'eof' => $Round($Stopped['fresh']['eof'])];
            }
            $FreshDecoded = $Decode("HTTP/1.1 101 x\r\n\r\n" . ($Stopped['fresh']['wire'] ?? ''));

            // :
            return [
               'session open and echoing' => true,
               'peers connected' => true,
               'keep-alive request answered 200' => $kept === 200,
               'deferred: nothing before the drain' => $early === '',
               'reload — session: Close 1001 and nothing else' => $SessionDecoded['frames'] === ['close 1001'],
               'reload — session: EOF under 2 s' => $States['session']['eof'] !== null && $States['session']['eof'] < 2.0,
               'reload — session: Close before the first drain tick' => $States['session']['close'] !== null && $States['session']['close'] < 0.9,
               'mid-drain upgrade on the keep-alive connection: 503' => $KeepDecoded['status'],
               'mid-drain upgrade on the keep-alive connection: no 101' => $KeepDecoded['switched'],
               'upgrade sent 1.5 s into the drain: 503' => $LateDecoded['status'],
               'upgrade sent 1.5 s into the drain: no 101' => $LateDecoded['switched'],
               'deferred upgrade emitted mid-drain: 503' => $DeferredDecoded['status'],
               'deferred upgrade emitted mid-drain: no 101' => $DeferredDecoded['switched'],
               'deferred upgrade emitted mid-drain: connection closed' => $States['deferred']['eof'] !== null,
               'the fresh image upgrades' => $Fresh !== false,
               'stop — session: Close 1001 and nothing else' => $FreshDecoded['frames'] === ['close 1001'],
               'stop — session: EOF under 2 s' => ($Stopped['fresh']['eof'] ?? null) !== null && $Stopped['fresh']['eof'] < 2.0,
               'stop — the master exited' => $exited,
            ];
         });
         // @ Dedicated WS_Server_CLI — reload (with a late handshake and a silent peer), then stop
         $WS = $Run('ws', 0, static function (int $port, int $master, $Process) use ($Open, $Dial, $Upgrade, $Watch, $Decode, $Ended, $Exit, &$Timings, $Round): array {
            $Session = $Open($port, '/');
            $Late = $Dial($port);
            $Silent = $Dial($port);
            if ($Session === false || $Late === false || $Silent === false) {
               return ['session open and echoing' => $Session !== false, 'peers connected' => false];
            }
            // ! Half a handshake keeps a connection open in the drain
            fwrite($Late, substr($Upgrade('/', $port), 0, 40));
            // ! Both peers are accepted by the worker before the drain
            usleep(300_000);

            $t0 = hrtime(true);
            posix_kill($master, SIGUSR2);
            $States = $Watch(
               ['session' => $Session, 'late' => $Late, 'silent' => $Silent],
               [[1.5, 'late', substr($Upgrade('/', $port), 40)]],
               $t0,
               4.0,
               static fn (array $States): bool => $Ended($States, ['session', 'late', 'silent'])
            );
            fclose($Session);
            fclose($Late);
            fclose($Silent);
            $SessionDecoded = $Decode("HTTP/1.1 101 x\r\n\r\n{$States['session']['wire']}");
            $LateDecoded = $Decode($States['late']['wire']);
            $head = $States['late']['head'];
            $close = $States['late']['close'];
            $Timings['ws reload'] = [
               'close' => $Round($States['session']['close']),
               'eof' => $Round($States['session']['eof']),
               'late head' => $Round($head),
               'late close' => $Round($close),
               'late eof' => $Round($States['late']['eof']),
               'silent eof' => $Round($States['silent']['eof']),
            ];

            // @ The fresh image serves; then it stops
            $Fresh = $Open($port, '/', 10.0);
            $Stopped = [];
            $exited = false;
            if ($Fresh !== false) {
               $t1 = hrtime(true);
               posix_kill($master, SIGTERM);
               $Stopped = $Watch(
                  ['fresh' => $Fresh],
                  [],
                  $t1,
                  3.0,
                  static fn (array $States): bool => $States['fresh']['eof'] !== null
               );
               fclose($Fresh);
               $exited = $Exit($Process, 5.0);
               $Timings['ws stop'] = ['close' => $Round($Stopped['fresh']['close']), 'eof' => $Round($Stopped['fresh']['eof'])];
            }
            $FreshDecoded = $Decode("HTTP/1.1 101 x\r\n\r\n" . ($Stopped['fresh']['wire'] ?? ''));

            // :
            return [
               'session open and echoing' => true,
               'peers connected' => true,
               'reload — session: Close 1001 and nothing else' => $SessionDecoded['frames'] === ['close 1001'],
               'reload — session: EOF under 2 s' => $States['session']['eof'] !== null && $States['session']['eof'] < 2.0,
               'reload — session: Close before the first drain tick' => $States['session']['close'] !== null && $States['session']['close'] < 0.9,
               'never sent a byte: ended before the late handshake, nothing sent' => $States['silent']['eof'] !== null
                  && $States['silent']['eof'] < 1.5 && $States['silent']['wire'] === '',
               'handshake ended 1.5 s into the drain: 101' => $LateDecoded['status'],
               'handshake ended 1.5 s into the drain: then Close 1001 only' => $LateDecoded['frames'],
               'handshake ended 1.5 s into the drain: Close within 1.3 s of its 101' => $head !== null && $close !== null && $close - $head < 1.3,
               'handshake ended 1.5 s into the drain: EOF' => $States['late']['eof'] !== null,
               'the fresh image upgrades' => $Fresh !== false,
               'stop — session: Close 1001 and nothing else' => $FreshDecoded['frames'] === ['close 1001'],
               'stop — session: EOF under 2 s' => ($Stopped['fresh']['eof'] ?? null) !== null && $Stopped['fresh']['eof'] < 2.0,
               'stop — the master exited' => $exited,
            ];
         });
      }
      finally {
         // ! Only inside this spec's own reservation
         $real = realpath($Storage);
         $parent = realpath(dirname($Storage));
         if ($real !== false && $parent !== false && str_starts_with($real, "{$parent}/")) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            // @@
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
      $timings = json_encode($Timings);

      yield new Assertion(description: "HTTP node, recycling: the upgrade counts as a request; the third request retires the session with 1001 at once ({$timings})")
         ->expect($Recycle, Op::Identical, [
            'server up' => true,
            'session open and echoing' => true,
            'trigger connected' => true,
            'the third request is answered' => true,
            'session: Close 1001 and nothing else' => true,
            'session: EOF under 2 s' => true,
            'session: Close before the first drain tick' => true,
            'a replacement worker answers next' => true,
            'group clean' => true,
            'no crash logged' => true,
         ])
         ->assert();

      yield new Assertion(description: "HTTP node, reload and stop: 1001 at once; no 101 once the drain began ({$timings})")
         ->expect($HTTP, Op::Identical, [
            'server up' => true,
            'session open and echoing' => true,
            'peers connected' => true,
            'keep-alive request answered 200' => true,
            'deferred: nothing before the drain' => true,
            'reload — session: Close 1001 and nothing else' => true,
            'reload — session: EOF under 2 s' => true,
            'reload — session: Close before the first drain tick' => true,
            'mid-drain upgrade on the keep-alive connection: 503' => 503,
            'mid-drain upgrade on the keep-alive connection: no 101' => false,
            'upgrade sent 1.5 s into the drain: 503' => 503,
            'upgrade sent 1.5 s into the drain: no 101' => false,
            'deferred upgrade emitted mid-drain: 503' => 503,
            'deferred upgrade emitted mid-drain: no 101' => false,
            'deferred upgrade emitted mid-drain: connection closed' => true,
            'the fresh image upgrades' => true,
            'stop — session: Close 1001 and nothing else' => true,
            'stop — session: EOF under 2 s' => true,
            'stop — the master exited' => true,
            'group clean' => true,
            'no crash logged' => true,
         ])
         ->assert();

      yield new Assertion(description: "dedicated WS_Server_CLI, reload and stop: 1001 at once; a handshake ended mid-drain gets 101, then 1001 at the next tick; a silent peer is closed ({$timings})")
         ->expect($WS, Op::Identical, [
            'server up' => true,
            'session open and echoing' => true,
            'peers connected' => true,
            'reload — session: Close 1001 and nothing else' => true,
            'reload — session: EOF under 2 s' => true,
            'reload — session: Close before the first drain tick' => true,
            'never sent a byte: ended before the late handshake, nothing sent' => true,
            'handshake ended 1.5 s into the drain: 101' => 101,
            'handshake ended 1.5 s into the drain: then Close 1001 only' => ['close 1001'],
            'handshake ended 1.5 s into the drain: Close within 1.3 s of its 101' => true,
            'handshake ended 1.5 s into the drain: EOF' => true,
            'the fresh image upgrades' => true,
            'stop — session: Close 1001 and nothing else' => true,
            'stop — session: EOF under 2 s' => true,
            'stop — the master exited' => true,
            'group clean' => true,
            'no crash logged' => true,
         ])
         ->assert();
   })
);
