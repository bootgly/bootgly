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
 * WS-14 (live, one worker): a route of a real `HTTP_Server_CLI` that calls
 * `$Response->upgrade($Endpoint)` on a `WS_Server_CLI\Upgrade` switches its
 * connection only when the upgraded Response itself is emitted — through the
 * production `Encoder_` — and no `101` ever reaches the wire otherwise.
 *
 * - control: the upgraded route answers the exact handshake `101` and echoes
 *   a text frame;
 * - a route that throws after `upgrade()` is answered `500`, no `101`;
 * - a route that sets `$Response(code: 500)` after `upgrade()` sends that
 *   response (its body), no `101`;
 * - a global middleware that replaces the upgraded Response sends the
 *   replacement (`200`, its body), no `101`, and the keep-alive connection
 *   serves a plain request after it;
 * - a deferred work that upgrades inline (no `wait()`), followed by a global
 *   middleware that replaces the Response: only the `101` head reaches the
 *   client — no HTTP response bytes after it — and the connection speaks
 *   WebSocket (a text frame is echoed);
 * - a refused upgrade (`403` for a cross-origin `Origin`, `400` for a
 *   handshake without `Sec-WebSocket-Key`) is a normal response, and a plain
 *   request on the same keep-alive connection is answered after it.
 */
return new Test(
   description: 'WS-14: a live HTTP route never sends a 101 without the switch, and an inline deferred switch sends only the 101',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('WS_UNSWITCHED_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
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

$Server = new HTTP_Server_CLI(Modes::Foreground);
$Server->configure(new HTTP_Server_CLI\Configs(
   host: '127.0.0.1',
   port: (int) getenv('WS_UNSWITCHED_PORT'),
   workers: 1,
));
$Server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($Echo): Generator {
   yield $Router->route('/hello', static fn (Request $Request, Response $Response): Response => $Response(body: 'hello'));
   yield $Router->route('/ws', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Echo));
   yield $Router->route('/ws-throw', static function (Request $Request, Response $Response) use ($Echo): never {
      $Response->upgrade($Echo);

      throw new RuntimeException('WS-14 failure after upgrade');
   });
   yield $Router->route('/ws-500', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Echo)(code: 500, body: 'cancelled'));
   yield $Router->route('/ws-replace', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Echo));
   yield $Router->route('/ws-inline-replace', static fn (Request $Request, Response $Response): Response => $Response->defer(
      static function (Response $Deferred) use ($Echo): void {
         $Deferred->upgrade($Echo);
      }
   ));
   yield $Router->route('/*', static fn (Request $Request, Response $Response): Response => $Response(code: 404, body: 'none'));
});
// ! A global middleware that replaces the response of a route ending in `-replace`
SAPI::$Middlewares->pipe(new class implements Middleware {
   public function process (object $Request, object $Response, Closure $Next): object
   {
      $Result = $Next($Request, $Response);
      if ($Request instanceof Request && str_ends_with($Request->URI, '-replace')) {
         return new Response(code: 200, body: 'replaced');
      }

      return $Result;
   }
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
      // ! This run's storage: the server's state and its output stay inside it
      $Storage = Temporaries::reserve('upgrade-live-unswitched');

      /** A masked client frame (zero mask key: the payload as it is). */
      $Frame = static function (int $opcode, string $payload): string {
         return chr(0x80 | $opcode) . chr(0x80 | strlen($payload)) . "\x00\x00\x00\x00{$payload}";
      };
      /** An upgrade request for `$path`, with `$extra` header lines. */
      $Handshake = static function (string $path, int $port, string $extra = '', bool $key = true): string {
         $field = $key ? "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n" : '';

         return "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\n{$field}Sec-WebSocket-Version: 13\r\n{$extra}\r\n";
      };
      /** A plain keep-alive request for `$path`. */
      $Plain = static fn (string $path, int $port): string => "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n\r\n";
      /** A client socket on `$port`, or false. */
      $Dial = static function (int $port) {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1.0);
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, 2);

         return $Client;
      };
      /**
       * One HTTP/1.1 response: the head (CRLFCRLF included) and its
       * Content-Length body; null when the peer ends first.
       *
       * @return null|array{0:string,1:string}
       */
      $Receive = static function ($Client): null|array {
         stream_set_blocking($Client, true);
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               return null;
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

         return [$head, $body];
      };
      /** Whatever else arrives within `$window` seconds, without blocking. */
      $Rest = static function ($Client, float $window): string {
         stream_set_blocking($Client, false);
         $wire = '';
         $deadline = hrtime(true) + (int) ($window * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            $chunk = @fread($Client, 65_536);
            if (is_string($chunk) && $chunk !== '') {
               $wire .= $chunk;
               continue;
            }
            if (feof($Client)) {
               break;
            }
            usleep(10_000);
         }
         stream_set_blocking($Client, true);

         return $wire;
      };
      /** Exactly `$size` bytes, or fewer when the peer ends first. */
      $Exact = static function ($Client, int $size): string {
         stream_set_blocking($Client, true);
         $wire = '';
         while (strlen($wire) < $size) {
            $chunk = @fread($Client, $size - strlen($wire));
            if ($chunk === false || $chunk === '') {
               break;
            }
            $wire .= $chunk;
         }

         return $wire;
      };
      /** The status line of a head. */
      $Status = static fn (null|array $Answer): string => $Answer === null ? 'closed' : (string) strstr($Answer[0], "\r\n", true);

      $Environment = (array) getenv();
      $Environment['WS_UNSWITCHED_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['WS_UNSWITCHED_PORT'] = (string) $port;
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

      $accepted = "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
         . "Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n\r\n";
      $echo = "\x81\x04ping";

      $Observed = [];
      $Clients = [];
      $master = 0;
      $Process = null;
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
            [
               0 => ['file', '/dev/null', 'r'],
               1 => ['file', "{$Storage}/server.out", 'a'],
               2 => ['file', "{$Storage}/server.err", 'a'],
            ],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

         // @ Wait until the worker answers a plain request
         $listening = false;
         $deadline = hrtime(true) + 10_000_000_000;
         while ($listening === false && hrtime(true) < $deadline) {
            usleep(50_000);
            $Probe = $Dial($port);
            if ($Probe === false) {
               continue;
            }
            fwrite($Probe, $Plain('/hello', $port));
            $listening = $Status($Receive($Probe)) === 'HTTP/1.1 200 OK';
            fclose($Probe);
         }
         $Observed['server listens'] = $listening;

         if ($listening) {
            // @ Control: the upgraded route switches and echoes
            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws', $port));
            $head = $Exact($Client, strlen($accepted));
            fwrite($Client, $Frame(0x1, 'ping'));
            $Observed['control: the 101 head'] = $head === $accepted;
            $Observed['control: echo'] = bin2hex($Exact($Client, strlen($echo)));

            // @ A throw after upgrade(): the Catcher's 500, no 101
            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws-throw', $port));
            $Answer = $Receive($Client);
            $wire = ($Answer === null ? '' : implode('', $Answer)) . $Rest($Client, 0.3);
            $Observed['throw: status'] = $Status($Answer);
            $Observed['throw: no 101 on the wire'] = str_contains($wire, 'HTTP/1.1 101') === false;

            // @ A status set in place after upgrade(): that response, no 101
            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws-500', $port));
            $Answer = $Receive($Client);
            $wire = ($Answer === null ? '' : implode('', $Answer)) . $Rest($Client, 0.3);
            $Observed['in place: status'] = $Status($Answer);
            $Observed['in place: body'] = $Answer[1] ?? null;
            $Observed['in place: no 101 on the wire'] = str_contains($wire, 'HTTP/1.1 101') === false;

            // @ A global middleware replaces the upgraded Response: the
            //   replacement, no 101, then a plain request on the same connection
            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws-replace', $port));
            $Answer = $Receive($Client);
            $rest = $Rest($Client, 0.3);
            $wire = ($Answer === null ? '' : implode('', $Answer)) . $rest;
            $Observed['replaced: status'] = $Status($Answer);
            $Observed['replaced: body'] = $Answer[1] ?? null;
            $Observed['replaced: no 101 on the wire'] = str_contains($wire, 'HTTP/1.1 101') === false;
            $Observed['replaced: nothing after the response'] = $rest;
            @fwrite($Client, $Plain('/hello', $port));
            $Next = $Receive($Client);
            $Observed['replaced: the next request'] = [$Status($Next), $Next[1] ?? null];

            // @ An inline deferred switch, then a replacing middleware: only
            //   the 101 head, and the connection speaks WebSocket
            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws-inline-replace', $port));
            $head = $Exact($Client, strlen($accepted));
            $Observed['inline: the 101 head'] = $head === $accepted ? 'accepted' : $head;
            $Observed['inline: nothing after the head'] = $Rest($Client, 0.3);
            @fwrite($Client, $Frame(0x1, 'ping'));
            $Observed['inline: echo'] = bin2hex($Exact($Client, strlen($echo)));
            $Observed['inline: nothing after the echo'] = $Rest($Client, 0.2);

            // @ Refused upgrades are normal responses on a kept connection
            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws', $port, "Origin: http://evil.example\r\n"));
            $Answer = $Receive($Client);
            $Observed['refused 403: status'] = $Status($Answer);
            @fwrite($Client, $Plain('/hello', $port));
            $Next = $Receive($Client);
            $Observed['refused 403: the next request'] = [$Status($Next), $Next[1] ?? null];

            $Client = $Clients[] = $Dial($port);
            fwrite($Client, $Handshake('/ws', $port, key: false));
            $Answer = $Receive($Client);
            $Observed['refused 400: status'] = $Status($Answer);
            @fwrite($Client, $Plain('/hello', $port));
            $Next = $Receive($Client);
            $Observed['refused 400: the next request'] = [$Status($Next), $Next[1] ?? null];
         }
      }
      finally {
         foreach ($Clients as $Client) {
            if (is_resource($Client)) {
               @fclose($Client);
            }
         }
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

         // @ Remove this run's storage — only inside the reserved directory
         $real = realpath($Storage);
         $parent = realpath(dirname($Storage));
         if ($real !== false && $parent !== false && str_starts_with($real, "{$parent}/") && $real !== $parent) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Entries as $Entry) {
               $path = (string) $Entry->getPathname();
               if (str_starts_with($path, "{$real}/") === false) {
                  continue;
               }
               $Entry->isDir() && $Entry->isLink() === false ? @rmdir($path) : @unlink($path);
            }
            @rmdir($real);
         }
      }

      yield new Assertion(description: 'a live HTTP route never sends a 101 without the switch; an inline deferred switch sends only the 101; a refused upgrade keeps the connection')
         ->expect($Observed, Op::Identical, [
            'server listens' => true,
            'control: the 101 head' => true,
            'control: echo' => bin2hex($echo),
            'throw: status' => 'HTTP/1.1 500 Internal Server Error',
            'throw: no 101 on the wire' => true,
            'in place: status' => 'HTTP/1.1 500 Internal Server Error',
            'in place: body' => 'cancelled',
            'in place: no 101 on the wire' => true,
            'replaced: status' => 'HTTP/1.1 200 OK',
            'replaced: body' => 'replaced',
            'replaced: no 101 on the wire' => true,
            'replaced: nothing after the response' => '',
            'replaced: the next request' => ['HTTP/1.1 200 OK', 'hello'],
            'inline: the 101 head' => 'accepted',
            'inline: nothing after the head' => '',
            'inline: echo' => bin2hex($echo),
            'inline: nothing after the echo' => '',
            'refused 403: status' => 'HTTP/1.1 403 Forbidden',
            'refused 403: the next request' => ['HTTP/1.1 200 OK', 'hello'],
            'refused 400: status' => 'HTTP/1.1 400 Bad Request',
            'refused 400: the next request' => ['HTTP/1.1 200 OK', 'hello'],
            'group clean' => true,
         ])
         ->assert();
   }),
);
