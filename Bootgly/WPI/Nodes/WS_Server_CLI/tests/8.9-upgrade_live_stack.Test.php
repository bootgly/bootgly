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
 * A route's WebSocket endpoint behind a realistic middleware stack, on a live
 * `HTTP_Server_CLI` (Foreground, one worker, one port).
 *
 * The global pipeline is `AccessLog` (outermost), `CORS` (`*`),
 * `SecureHeaders`, `ETag` and `Compression`:
 *
 * - **The 101 is the handshake alone** — a plain route answered through the
 *   same stack carries `Server`, `Date`, the CORS and security fields, an
 *   `ETag` and a `Content-Encoding` (the control), while the upgrade's 101 is
 *   byte for byte the status line, `Upgrade`, `Connection`,
 *   `Sec-WebSocket-Accept`, the negotiated subprotocol and extension, and the
 *   `Set-Cookie` line the route queued — no other field, not the one the route
 *   `set()` itself — and the next bytes are a WebSocket frame.
 * - **The cookie carry** — behind the Session guard (`Authentication`), a
 *   handshake that rotates the session (`regenerate()`) carries the rotated
 *   `Set-Cookie` on its 101; the next plain request presenting it is
 *   authenticated as the same identity, and the rotated-out cookie no longer
 *   is.
 * - **CSWSH** — on a non-anonymous endpoint, an authenticated handshake from
 *   another site's `Origin` is refused `403`, and so is the opaque origin
 *   `null`; the same-origin one with the identity the route middleware set is
 *   answered `101`. A handshake the route left unauthenticated is refused
 *   `403` with or without an `Origin`, and the endpoint warns about it once
 *   in the worker's log, not once per refusal.
 * - **The identity reaches the session** — the identity the route middleware
 *   (or the route closure, setting `$Request->identity`) authenticated is the
 *   one `MessageReceived` reads.
 * - **AccessLog** — the access line of every upgraded request reads `101`, of
 *   a refused one `403`.
 */
return new Test(
   description: 'A route WebSocket upgrade behind a global middleware stack: a bare 101 with the carried cookies, CSWSH refusals, identity and access log',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || function_exists('stream_socket_client') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Group = posix_setsid();
if ($Group === false || $Group === -1) {
   exit(125);
}

require getenv('UPGRADE_STACK_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\API\Workables\Server\Middlewares;
use Bootgly\WPI\Modules\HTTP\Server\Response\Raw\Header\Cookie;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\AccessLog;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Session as SessionGuard;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Compression;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\CORS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\ETag;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\SecureHeaders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as Hooks;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

// ! The endpoints, built once before the fork and captured by the routes
$Echo = new Upgrade(anonymous: true, subprotocols: ['chat']);
$Echo->on(Hooks::MessageReceived, static fn (Session $Session, Message $Message): string => "echo:{$Message->payload}");
$Private = new Upgrade();
$Private->on(Hooks::MessageReceived, static fn (Session $Session, Message $Message): string => "{$Session->identity}:{$Message->payload}");
$Guarded = new Authentication(new Authenticating(new SessionGuard));

// ! The global stack: AccessLog outermost, ETag outside Compression
SAPI::$Middlewares = new Middlewares;
SAPI::$Middlewares->pipe(
   new AccessLog,
   new CORS(origins: ['*']),
   new SecureHeaders,
   new ETag,
   new Compression(minSize: 16)
);

$Server = new HTTP_Server_CLI(Modes::Foreground);
$Server->configure(new HTTP_Server_CLI\Configs(
   host: '127.0.0.1',
   port: (int) getenv('UPGRADE_STACK_PORT'),
   workers: 1,
));
$Server->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($Echo, $Private, $Guarded): Generator {
   // # The control: a plain answer through the same stack
   yield $Router->route('/hello', static fn (Request $Request, Response $Response): Response => $Response(body: str_repeat('hello ', 8)));
   // # The session: signed in on a plain request
   yield $Router->route('/login', static function (Request $Request, Response $Response): Response {
      $Request->Session?->set('identity', 'alice');

      return $Response(body: 'signed in');
   });
   yield $Router->route('/me', static fn (Request $Request, Response $Response): Response => $Response(body: (string) $Request->identity), middlewares: [$Guarded]);
   // # Anonymous: a cookie queued, a field set, then the switch
   yield $Router->route('/ws/echo', static function (Request $Request, Response $Response) use ($Echo): Response {
      $Response->Header->Cookies->append(new Cookie('theme', 'dark'));
      $Response->Header->set('X-Route', 'echo');

      return $Response->upgrade($Echo);
   });
   // # The identity the route middleware set; the session rotates on the switch
   yield $Router->route('/ws/private', static function (Request $Request, Response $Response) use ($Private): Response {
      $Response->upgrade($Private);
      if ($Response->code === 101) {
         $Request->Session?->regenerate();
      }

      return $Response;
   }, middlewares: [$Guarded]);
   // # The identity the route closure set
   yield $Router->route('/ws/closure', static function (Request $Request, Response $Response) use ($Private): Response {
      $Request->identity = 'bob';

      return $Response->upgrade($Private);
   });
   // # No identity at all
   yield $Router->route('/ws/open', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Private));
   yield $Router->route('/*', static fn (Request $Request, Response $Response): Response => $Response(code: 404, body: 'not found'));
});
$Server->start();
PHP;

      // ! The child's storage: its pids, its sessions and its output
      $Storage = Temporaries::reserve('upgrade-live-stack');
      $output = "{$Storage}/server.out";
      $errors = "{$Storage}/server.err";

      // @ Reserve a free loopback port.
      $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
      $port = (int) substr($name, (int) strrpos($name, ':') + 1);
      if (is_resource($Reservation)) {
         fclose($Reservation);
      }
      $origin = "http://127.0.0.1:{$port}";

      /** A connected client, or false. */
      $Dial = static function () use ($port) {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, 3);

         return $Client;
      };
      /**
       * Read one response head (through its blank line) and its
       * Content-Length body; nothing after them.
       *
       * @return array{0:string,1:string}
       */
      $Answer = static function ($Client): array {
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               return [$head, ''];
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
      /**
       * One plain request on its own connection.
       *
       * @return array{0:string,1:string}
       */
      $Fetch = static function (string $path, string $fields = '') use ($Dial, $Answer, $port): array {
         $Client = $Dial();
         if ($Client === false) {
            return ['', ''];
         }
         @fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n{$fields}Connection: close\r\n\r\n");
         $Result = $Answer($Client);
         fclose($Client);

         return $Result;
      };
      /**
       * A handshake on its own connection: the client, its accept key and
       * the response head (and body, for a refusal).
       *
       * @return array{0:false|resource,1:string,2:string,3:string}
       */
      $Handshake = static function (string $path, string $fields = '') use ($Dial, $port): array {
         $Client = $Dial();
         if ($Client === false) {
            return [false, '', '', ''];
         }
         $key = base64_encode(random_bytes(16));
         $accept = base64_encode(sha1("{$key}258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true));
         @fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n{$fields}\r\n");
         // ! A 101 has no body: read the head alone, the frames stay queued
         $head = '';
         $body = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               break;
            }
            $head .= $byte;
         }
         if (str_starts_with($head, 'HTTP/1.1 101') === false) {
            $length = preg_match('/^Content-Length:\s*(\d+)/mi', $head, $Match) === 1 ? (int) $Match[1] : 0;
            while (strlen($body) < $length) {
               $chunk = @fread($Client, $length - strlen($body));
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $body .= $chunk;
            }
            fclose($Client);

            return [false, $accept, $head, $body];
         }

         return [$Client, $accept, $head, $body];
      };
      /** A masked text frame. */
      $Frame = static function (string $payload): string {
         $length = strlen($payload);
         $mask = random_bytes(4);
         $masked = '';
         for ($index = 0; $index < $length; $index++) {
            $masked .= $payload[$index] ^ $mask[$index % 4];
         }

         return chr(0x81) . chr(0x80 | $length) . $mask . $masked;
      };
      /**
       * Read exactly $length bytes, or fewer at EOF/timeout.
       *
       * @param resource $Client
       */
      $Exact = static function ($Client, int $length): string {
         $data = '';
         while (strlen($data) < $length) {
            $chunk = @fread($Client, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
               break;
            }
            $data .= $chunk;
         }

         return $data;
      };
      /**
       * Send one text message and read the next frame back: its opcode and
       * its payload (inflated when RSV1 says it is compressed).
       *
       * @param resource $Client
       */
      $Talk = static function ($Client, string $payload) use ($Frame, $Exact): string {
         @fwrite($Client, $Frame($payload));
         $head = $Exact($Client, 2);
         if (strlen($head) !== 2) {
            return 'no frame';
         }
         $first = ord($head[0]);
         $length = ord($head[1]) & 0x7f;
         if ($length === 126) {
            $length = (int) (unpack('n', $Exact($Client, 2))[1] ?? 0);
         }
         else if ($length === 127) {
            $length = (int) (unpack('J', $Exact($Client, 8))[1] ?? 0);
         }
         $data = $Exact($Client, $length);
         if (($first & 0x40) !== 0) {
            // ! RFC 7692: a sync-flushed raw deflate block, its tail removed
            $Inflater = inflate_init(ZLIB_ENCODING_RAW);
            $data = $Inflater === false ? '' : (string) @inflate_add($Inflater, "{$data}\x00\x00\xff\xff", ZLIB_SYNC_FLUSH);
         }

         return sprintf('opcode %d: %s', $first & 0x0f, $data);
      };
      /** The status line of a head. */
      $Status = static fn (string $head): string => (string) strstr($head, "\r\n", true);
      /** One header value of a head, or null. */
      $Field = static function (string $head, string $name): null|string {
         $quoted = preg_quote($name, '/');

         return preg_match("/^{$quoted}:[ \\t]*([^\\r\\n]*)/mi", $head, $Match) === 1
            ? $Match[1]
            : null;
      };

      $Environment = (array) getenv();
      $Environment['UPGRADE_STACK_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['UPGRADE_STACK_PORT'] = (string) $port;
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

      $Observed = [];
      $Stack = [];
      $Carry = [];
      $Hijack = [];
      $Identity = [];
      $Access = [];
      $attributes = '';
      $master = 0;
      $Process = null;
      $clean = false;
      $log = '';
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $errors, 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

         // @ Wait until it accepts
         $listening = false;
         $deadline = hrtime(true) + 10_000_000_000;
         while ($master > 0 && $listening === false && hrtime(true) < $deadline) {
            usleep(50_000);
            $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.5);
            if ($Probe !== false) {
               fclose($Probe);
               $listening = true;
            }
         }
         $Observed['the server listens'] = $listening;

         if ($listening) {
            // # The control: the stack is live on a plain answer
            [$head] = $Fetch('/hello', "Accept-Encoding: gzip\r\nOrigin: {$origin}\r\n");
            $Stack['control: 200'] = $Status($head);
            $Stack['control: every stack field present'] = [
               'Server' => $Field($head, 'Server') !== null,
               'Date' => $Field($head, 'Date') !== null,
               'Access-Control-Allow-Origin' => $Field($head, 'Access-Control-Allow-Origin') !== null,
               'X-Content-Type-Options' => $Field($head, 'X-Content-Type-Options') !== null,
               'Content-Security-Policy' => $Field($head, 'Content-Security-Policy') !== null,
               'ETag' => $Field($head, 'ETag') !== null,
               'Content-Encoding' => $Field($head, 'Content-Encoding') !== null,
            ];

            // # The 101 through the whole stack: the handshake and the cookie
            [$Client, $accept, $head] = $Handshake('/ws/echo', "Origin: {$origin}\r\nAccept-Encoding: gzip, deflate\r\n"
               . "Sec-WebSocket-Protocol: chat, superchat\r\nSec-WebSocket-Extensions: permessage-deflate\r\n"
               . "If-None-Match: *\r\n");
            $Stack['101 head (the accept key as <accept>)'] = str_replace($accept, '<accept>', $head);
            $Stack['101: the next bytes are a frame'] = $Client === false ? 'not upgraded' : $Talk($Client, 'ping');
            if ($Client !== false) {
               fclose($Client);
            }

            // # The cookie carry: sign in, upgrade behind the Session guard
            [$head, $body] = $Fetch('/login');
            // ! The attributes a plain response gives the session cookie
            $first = '';
            if (preg_match('/^Set-Cookie: PHPSID=([0-9a-f]{32})(;[^\r\n]*)?\r$/mi', $head, $Match) === 1) {
               $first = $Match[1];
               $attributes = $Match[2] ?? '';
            }
            $Carry['signed in with a session cookie'] = $Status($head) === 'HTTP/1.1 200 OK' && $first !== '';

            // # CSWSH, authenticated: another site, then the opaque origin
            [, , $head] = $Handshake('/ws/private', "Origin: http://evil.example\r\nCookie: PHPSID={$first}\r\n");
            $Hijack['cross-site Origin'] = $Status($head);
            [, , $head] = $Handshake('/ws/private', "Origin: null\r\nCookie: PHPSID={$first}\r\n");
            $Hijack['Origin null'] = $Status($head);

            // # Same origin, the identity the route middleware set
            [$Client, $accept, $head] = $Handshake('/ws/private', "Origin: {$origin}\r\nCookie: PHPSID={$first}\r\n");
            $Hijack['same origin, identified by the route middleware'] = $Status($head);
            $second = preg_match('/^Set-Cookie: PHPSID=([0-9a-f]{32})/mi', $head, $Match) === 1 ? $Match[1] : '';
            $Carry['the session id rotated on the handshake'] = $second !== '' && $second !== $first;
            $Carry['101 head (the accept key as <accept>, the rotated id as <id>)'] = $second === ''
               ? str_replace($accept, '<accept>', $head)
               : str_replace([$accept, $second], ['<accept>', '<id>'], $head);
            $Identity['route middleware'] = $Client === false ? 'not upgraded' : $Talk($Client, 'hi');
            if ($Client !== false) {
               fclose($Client);
            }

            // # The rotated cookie authenticates the next plain request; the old one no longer
            [$head, $body] = $Fetch('/me', "Cookie: PHPSID={$second}\r\n");
            $Carry['the rotated cookie: same identity'] = [$Status($head), $body];
            [$head] = $Fetch('/me', "Cookie: PHPSID={$first}\r\n");
            $Carry['the rotated-out cookie'] = $Status($head);

            // # No identity: refused, with and without an Origin; one warning
            [, , $head] = $Handshake('/ws/open', "Origin: {$origin}\r\n");
            $Hijack['no identity, same origin'] = $Status($head);
            [, , $head] = $Handshake('/ws/open');
            $Hijack['no identity, no Origin'] = $Status($head);

            // # The identity the route closure set
            [$Client] = $Handshake('/ws/closure', "Origin: {$origin}\r\n");
            $Identity['route closure'] = $Client === false ? 'not upgraded' : $Talk($Client, 'yo');
            if ($Client !== false) {
               fclose($Client);
            }

            // ! Let the worker write its last lines
            usleep(300_000);
         }
         $Observed['master alive'] = is_resource($Process) && proc_get_status($Process)['running'];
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

         $log = (string) @file_get_contents($output) . (string) @file_get_contents($errors);

         // ! Remove the reservation — only inside it, and only when it is
         //   where Temporaries put it
         $Real = realpath($Storage);
         $Parent = realpath(dirname($Storage));
         if ($Real !== false && $Parent !== false && str_starts_with($Real, "{$Parent}/")) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($Real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Entries as $Entry) {
               /** @var SplFileInfo $Entry */
               $path = $Entry->getPathname();
               if (str_starts_with($path, "{$Real}/") === false) {
                  continue;
               }
               $Entry->isDir() && $Entry->isLink() === false ? @rmdir($path) : @unlink($path);
            }
            @rmdir($Real);
         }
      }
      $Observed['group clean'] = $clean;
      $Observed['no fatal in the server output'] = preg_match('/PHP (Fatal|Warning)|Uncaught|crashed/', $log) !== 1;

      // @ The access lines and the one-time warning
      $Access['/ws/echo'] = preg_match_all('#GET /ws/echo → 101 in#u', $log);
      $Access['/ws/private (accepted)'] = preg_match_all('#GET /ws/private → 101 in#u', $log);
      $Access['/ws/private (refused)'] = preg_match_all('#GET /ws/private → 403 in#u', $log);
      $Access['/ws/closure'] = preg_match_all('#GET /ws/closure → 101 in#u', $log);
      $Access['/ws/open'] = preg_match_all('#GET /ws/open → 403 in#u', $log);
      $Hijack['the unauthenticated warning, once'] = substr_count($log, 'the route left the request unauthenticated');

      yield new Assertion(description: 'the server booted, served every row and stopped clean')
         ->expect($Observed, Op::Identical, [
            'the server listens' => true,
            'master alive' => true,
            'group clean' => true,
            'no fatal in the server output' => true,
         ])
         ->assert();

      yield new Assertion(description: 'the stack decorates a plain answer, never the 101: the handshake and the queued Set-Cookie alone, then frames')
         ->expect($Stack, Op::Identical, [
            'control: 200' => 'HTTP/1.1 200 OK',
            'control: every stack field present' => [
               'Server' => true,
               'Date' => true,
               'Access-Control-Allow-Origin' => true,
               'X-Content-Type-Options' => true,
               'Content-Security-Policy' => true,
               'ETag' => true,
               'Content-Encoding' => true,
            ],
            '101 head (the accept key as <accept>)' => "HTTP/1.1 101 Switching Protocols\r\n"
               . "Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: <accept>\r\n"
               . "Sec-WebSocket-Protocol: chat\r\n"
               . "Sec-WebSocket-Extensions: permessage-deflate; server_no_context_takeover; client_no_context_takeover\r\n"
               . "Set-Cookie: theme=dark\r\n\r\n",
            '101: the next bytes are a frame' => 'opcode 1: echo:ping',
         ])
         ->assert();

      yield new Assertion(description: 'the session rotated on the handshake travels on the 101 and authenticates the next request')
         ->expect($Carry, Op::Identical, [
            'signed in with a session cookie' => true,
            'the session id rotated on the handshake' => true,
            '101 head (the accept key as <accept>, the rotated id as <id>)' => "HTTP/1.1 101 Switching Protocols\r\n"
               . "Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: <accept>\r\n"
               . "Set-Cookie: PHPSID=<id>{$attributes}\r\n\r\n",
            'the rotated cookie: same identity' => ['HTTP/1.1 200 OK', 'alice'],
            'the rotated-out cookie' => 'HTTP/1.1 401 Unauthorized',
         ])
         ->assert();

      yield new Assertion(description: 'CSWSH: another site and the opaque origin are refused, an unauthenticated handshake too (one warning)')
         ->expect($Hijack, Op::Identical, [
            'cross-site Origin' => 'HTTP/1.1 403 Forbidden',
            'Origin null' => 'HTTP/1.1 403 Forbidden',
            'same origin, identified by the route middleware' => 'HTTP/1.1 101 Switching Protocols',
            'no identity, same origin' => 'HTTP/1.1 403 Forbidden',
            'no identity, no Origin' => 'HTTP/1.1 403 Forbidden',
            'the unauthenticated warning, once' => 1,
         ])
         ->assert();

      yield new Assertion(description: 'the identity the route authenticated is the one MessageReceived reads')
         ->expect($Identity, Op::Identical, [
            'route middleware' => 'opcode 1: alice:hi',
            'route closure' => 'opcode 1: bob:yo',
         ])
         ->assert();

      yield new Assertion(description: 'the access line of an upgraded request reads 101, of a refused one 403')
         ->expect($Access, Op::Identical, [
            '/ws/echo' => 1,
            '/ws/private (accepted)' => 1,
            '/ws/private (refused)' => 2,
            '/ws/closure' => 1,
            '/ws/open' => 2,
         ])
         ->assert();
   })
);
