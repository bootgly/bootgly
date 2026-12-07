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
 * WebSocket upgrades from deferred work on a live `HTTP_Server_CLI` (one
 * worker, one port): the switch is emitted by the deferred job loop once the
 * work resumes, never before.
 *
 * - `Response::defer()`: a route that defers, parks (`wait()`) and then calls
 *   `upgrade()` answers `101` with the RFC 6455 accept key, and the session
 *   echoes a text and a binary frame.
 * - Frames the client writes right behind the upgrade request, in the same
 *   write, while the deferred work is still parked, are held undecoded (the
 *   connection answers in request order) and, once the switch happens, are
 *   decoded by the WebSocket framer — echoed in order — through the hold's
 *   "slot changed hands" branch; the session keeps working afterwards.
 * - The deferring mode of `Authentication` (a Bearer guard whose lookup
 *   parks) followed by `upgrade()` on a non-anonymous endpoint answers `101`,
 *   and the identity the guard established on the deferral's snapshot
 *   reaches `MessageReceived` (`Session->identity`); an unknown token is
 *   answered `401` with no switch.
 * - A deferred upgrade whose client closes the socket before the work
 *   resumes — before the work called `upgrade()`, or with the upgrade already
 *   pending — crashes nothing: the same worker keeps serving (`/plain` `200`
 *   from the PID that answered before), and the server output carries no
 *   fatal error.
 *
 * The server runs in its own session group (Foreground, one worker), with its
 * storage in a reserved temporary directory, and the group is killed at the end.
 */
return new Test(
   description: 'WS-14 (e): deferred work and deferred Authentication upgrade a live HTTP route to a WebSocket',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Group = posix_setsid();
if ($Group === false || $Group === -1) {
   exit(125);
}

require getenv('DEFERRED_UPGRADE_AUTOBOOT');

use const Bootgly\WPI;
use Bootgly\ACI\Events\Readiness;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Bearer;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as Frames;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

// ! Park the running deferral for a while (a wait() on a socket that never
//   becomes readable, bounded by a deadline)
$Park = static function (Response $Response, float $seconds): void {
   $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
   if ($Pair === false) {
      throw new RuntimeException('Could not allocate a socket pair.');
   }
   [$Never, $Hold] = $Pair;
   stream_set_blocking($Never, false);
   try {
      $Response->wait(Readiness::read($Never, microtime(true) + $seconds));
   }
   finally {
      fclose($Never);
      fclose($Hold);
   }
};

// ! The endpoints, built once before the fork
$Echo = new Upgrade(anonymous: true);
$Echo->on(Frames::MessageReceived, static fn (Session $Session, Message $Message): string => $Message->payload);
$Who = new Upgrade();
$Who->on(Frames::MessageReceived, static function (Session $Session, Message $Message): string {
   $identity = json_encode($Session->identity);

   return "{$Message->payload}|{$identity}";
});

// ! A Bearer guard whose lookup parks, as a database query does
$Bearer = new Bearer(Resolver: static function (string $token, Request $Request) use ($Park): mixed {
   $WPI = WPI;
   $Park($WPI->Response, 0.2);

   return ['tok-alice' => 'alice'][$token] ?? null;
});
$Mode = new Authentication(new Authenticating($Bearer), deferred: true, timeout: 3);

$Server = new HTTP_Server_CLI(Modes::Foreground);
$Server->configure(new HTTP_Server_CLI\Configs(
   host: '127.0.0.1',
   port: (int) getenv('DEFERRED_UPGRADE_PORT'),
   workers: 1,
));
$Server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($Echo, $Who, $Park, $Mode): Generator {
   yield $Router->route('/plain', static fn (Request $Request, Response $Response) => $Response(body: (string) getmypid()));
   yield $Router->route('/ws-defer', static fn (Request $Request, Response $Response) => $Response->defer(
      static function (Response $Response) use ($Echo, $Park): void {
         $Park($Response, 0.3);
         $Response->upgrade($Echo);
      }
   ));
   yield $Router->route('/ws-abandon', static fn (Request $Request, Response $Response) => $Response->defer(
      static function (Response $Response) use ($Echo, $Park): void {
         $Park($Response, 0.6);
         $Response->upgrade($Echo);
      }
   ));
   yield $Router->route('/ws-abandon-pending', static fn (Request $Request, Response $Response) => $Response->defer(
      static function (Response $Response) use ($Echo, $Park): void {
         $Response->upgrade($Echo);
         $Park($Response, 0.6);
      }
   ));
   yield $Router->route(
      '/ws-auth',
      static fn (Request $Request, Response $Response) => $Response->upgrade($Who),
      middlewares: [$Mode]
   );
   yield $Router->route('/*', static fn (Request $Request, Response $Response) => $Response(code: 404, body: 'not found'));
});
$Server->start();
PHP;

      // @ Reserve a free loopback port.
      $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }
      $Storage = Temporaries::reserve('upgrade-live-deferred');
      $stdout = "{$Storage}/server.out";
      $stderr = "{$Storage}/server.err";

      $key = 'dGhlIHNhbXBsZSBub25jZQ==';
      $accept = 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=';

      /** A masked client frame (a zero mask key: the payload as it is). */
      $Frame = static function (int $opcode, string $payload): string {
         $length = strlen($payload);
         $head = chr(0x80 | $opcode);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else {
            $head .= chr(0x80 | 126) . pack('n', $length);
         }

         return "{$head}\x00\x00\x00\x00{$payload}";
      };
      /** An upgrade request head for `$path`. */
      $Head = static function (string $path, array $headers = []) use ($port, $key): string {
         $head = "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n";
         foreach ($headers as $field => $value) {
            $head .= "{$field}: {$value}\r\n";
         }

         return "{$head}\r\n";
      };
      /**
       * Open a connection, write `$bytes` in one write, read the response head
       * byte by byte (nothing past it).
       *
       * @return array{0:mixed,1:string} [the stream or false, the head]
       */
      $Open = static function (string $bytes) use ($port): array {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return [false, ''];
         }
         stream_set_timeout($Client, 3);
         fwrite($Client, $bytes);
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               break;
            }
            $head .= $byte;
         }

         return [$Client, $head];
      };
      /** The status code and the `Sec-WebSocket-Accept` of a response head. */
      $Status = static function (string $head): array {
         $Matches = [];
         preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $head, $Matches);

         return [(int) substr($head, 9, 3), $Matches[1] ?? ''];
      };
      /**
       * Read `$count` server frames (unmasked), or what arrived in 3 s.
       *
       * @return array<int,array{0:int,1:string}> [opcode, payload]
       */
      $Collect = static function ($Client, int $count): array {
         $wire = '';
         $Frames = [];
         $deadline = hrtime(true) + 3_000_000_000;
         while (count($Frames) < $count && hrtime(true) < $deadline) {
            $chunk = @fread($Client, 8192);
            if ($chunk === false || ($chunk === '' && feof($Client))) {
               break;
            }
            $wire .= $chunk;
            // @@ Decode every complete frame
            $Frames = [];
            $offset = 0;
            $total = strlen($wire);
            while ($offset + 2 <= $total) {
               $opcode = ord($wire[$offset]) & 0x0f;
               $length = ord($wire[$offset + 1]) & 0x7f;
               $at = $offset + 2;
               if ($length === 126) {
                  if ($at + 2 > $total) {
                     break;
                  }
                  $length = (int) (unpack('n', substr($wire, $at, 2))[1] ?? 0);
                  $at += 2;
               }
               if ($at + $length > $total) {
                  break;
               }
               $Frames[] = [$opcode, substr($wire, $at, $length)];
               $offset = $at + $length;
            }
         }

         return $Frames;
      };
      /** The PID that answered `/plain` with `200`, or 0. */
      $Plain = static function () use ($Open): int {
         [$Client, $head] = $Open("GET /plain HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
         if ($Client === false) {
            return 0;
         }
         $body = (string) stream_get_contents($Client);
         fclose($Client);

         return (int) substr($head, 9, 3) === 200 ? (int) $body : 0;
      };

      $Environment = (array) getenv();
      $Environment['DEFERRED_UPGRADE_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['DEFERRED_UPGRADE_PORT'] = (string) $port;
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

      $Observed = [];
      $master = 0;
      $Process = null;
      $clean = false;
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

         // @ Wait until the worker answers
         $worker = 0;
         $deadline = hrtime(true) + 10_000_000_000;
         while ($worker === 0 && hrtime(true) < $deadline) {
            usleep(100_000);
            $worker = $Plain();
         }
         $Observed['the worker answers /plain'] = $worker > 0;

         // # defer(): wait(), then upgrade()
         [$Client, $head] = $Open($Head('/ws-defer'));
         $Observed['defer: the switch'] = $Status($head);
         $Echoes = [];
         if ($Client !== false) {
            fwrite($Client, $Frame(0x1, 'deferred-text') . $Frame(0x2, "\x00\x01binary"));
            $Echoes = $Collect($Client, 2);
            fclose($Client);
         }
         $Observed['defer: the echoes'] = $Echoes;

         // # Frames in the same write as the upgrade request, held while the
         //   work is parked, then decoded by the framer
         [$Client, $head] = $Open(
            $Head('/ws-defer') . $Frame(0x1, 'held-1') . $Frame(0x1, 'held-2') . $Frame(0x2, 'held-3')
         );
         $Observed['held: the switch'] = $Status($head);
         $Echoes = [];
         $Later = [];
         if ($Client !== false) {
            $Echoes = $Collect($Client, 3);
            fwrite($Client, $Frame(0x1, 'after'));
            $Later = $Collect($Client, 1);
            fclose($Client);
         }
         $Observed['held: the echoes, in order'] = $Echoes;
         $Observed['held: the session goes on'] = $Later;

         // # Deferred Authentication, then upgrade(): the identity reaches
         //   MessageReceived
         [$Client, $head] = $Open($Head('/ws-auth', ['Authorization' => 'Bearer tok-alice']));
         $Observed['auth: the switch'] = $Status($head);
         $Echoes = [];
         if ($Client !== false) {
            fwrite($Client, $Frame(0x1, 'who'));
            $Echoes = $Collect($Client, 1);
            fclose($Client);
         }
         $Observed['auth: the identity in MessageReceived'] = $Echoes;
         [$Client, $head] = $Open($Head('/ws-auth', ['Authorization' => 'Bearer tok-nobody']));
         $Observed['auth: an unknown token'] = $Status($head);
         if ($Client !== false) {
            fclose($Client);
         }

         // # Abandoned before the work resumes: before upgrade() is called,
         //   and with the upgrade already pending
         foreach (['/ws-abandon' => 'abandon', '/ws-abandon-pending' => 'abandon pending'] as $path => $row) {
            $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
            if ($Client !== false) {
               fwrite($Client, $Head($path));
               usleep(100_000);
               fclose($Client);
            }
            usleep(900_000);
            $Observed["{$row}: the same worker serves /plain"] = $worker > 0 && $Plain() === $worker;
         }
         $Observed['the master runs'] = is_resource($Process) && proc_get_status($Process)['running'];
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
         $clean = $master > 0 && posix_kill(-$master, 0) === false;

         $output = (string) @file_get_contents($stdout) . (string) @file_get_contents($stderr);
         $Observed['no fatal error in the server output'] = preg_match('/Fatal error|Uncaught|Segmentation/i', $output) !== 1;

         // ! Remove the reserved storage — only below the temporaries root
         $real = realpath($Storage);
         $root = realpath(dirname($Storage));
         if ($real !== false && $root !== false && str_starts_with($real, "{$root}/")) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            /** @var SplFileInfo $Entry */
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
      $Observed['group clean'] = $clean;

      yield new Assertion(description: 'deferred upgrades: 101 with the accept key, echoes, held frames in order, the identity, no crash')
         ->expect($Observed, Op::Identical, [
            'the worker answers /plain' => true,
            'defer: the switch' => [101, $accept],
            'defer: the echoes' => [[0x1, 'deferred-text'], [0x2, "\x00\x01binary"]],
            'held: the switch' => [101, $accept],
            'held: the echoes, in order' => [[0x1, 'held-1'], [0x1, 'held-2'], [0x2, 'held-3']],
            'held: the session goes on' => [[0x1, 'after']],
            'auth: the switch' => [101, $accept],
            'auth: the identity in MessageReceived' => [[0x1, 'who|"alice"']],
            'auth: an unknown token' => [401, ''],
            'abandon: the same worker serves /plain' => true,
            'abandon pending: the same worker serves /plain' => true,
            'the master runs' => true,
            'no fatal error in the server output' => true,
            'group clean' => true,
         ])
         ->assert();
   })
);
