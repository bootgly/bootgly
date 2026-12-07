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
 * WS-14 peers, live: a WebSocket upgrade on an `HTTP_Server_CLI` route works
 * over TLS and with Bootgly's own `WS_Client_CLI` as the peer.
 *
 * Two Foreground HTTP nodes (one worker each) run the same routes — `/plain`
 * (200 `plain`), `/ws` (an anonymous echo endpoint offering the subprotocol
 * `bootgly.peer`), `/guarded` (a non-anonymous endpoint whose route sets
 * `$Request->identity = 'alice'` and echoes `identity:payload`) and
 * `/anonymous` (the same non-anonymous endpoint, the route sets no identity):
 *
 * - **TLS** — on the node configured with `secure:` (the E2E_TLS localhost
 *   certificate), `/plain` answers 200 and a wss upgrade on `/ws` answers 101
 *   with the RFC 6455 accept key, then echoes a text and a binary frame over
 *   TLS and answers a Close 1000 with Close 1000 and EOF — on the same port.
 *   One keep-alive TLS connection gets the 200 of `/plain` and then the 101
 *   of `/ws`, and echoes over it.
 * - **A5 over TLS** — the non-anonymous same-host endpoint refuses an
 *   `http://` Origin of its own host with 403 although the route set an
 *   identity; the matching `https://` Origin is accepted (101) and the
 *   identity reaches MessageReceived; without an identity the same `https://`
 *   Origin is refused with 403. On the plaintext node the `http://` Origin of
 *   its own host is accepted (the scheme is ignored on plaintext): the 403 is
 *   the TLS rule, not a host mismatch.
 * - **`WS_Client_CLI` peer** — a client in its own process connects to `/ws`
 *   (plaintext, and wss on the TLS node), negotiates `bootgly.peer` and
 *   permessage-deflate, sends a text, a multibyte text and a 100 KB binary
 *   message, receives the three echoes in order and closes: its
 *   Disconnected fires, its `connect()` returns, and the server's endpoint
 *   sees the session close (its Disconnected handler runs once for the
 *   client's session).
 *
 * Each node runs in its own session with its storage in a reserved
 * temporary; the whole process groups are killed and left clean.
 */
return new Test(
   description: 'WS-14: a WebSocket upgrade on an HTTP route works over TLS and with WS_Client_CLI as the peer',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || extension_loaded('openssl') === false,
   test: new Assertions(Case: function (): Generator {
      $Server = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('PEERS_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as Hooks;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

$notes = (string) getenv('PEERS_NOTES');

// ! Built once, pre-fork, and captured by the routes
$Echo = new Upgrade(anonymous: true, subprotocols: ['bootgly.peer']);
$Echo->on(Hooks::MessageReceived, static function (Session $Session, Message $Message): null {
   $Session->send($Message->payload, $Message->binary);

   return null;
});
$Echo->on(Hooks::Disconnected, static function (Session $Session) use ($notes): void {
   $line = json_encode(['closed' => $Session->subprotocol]);
   file_put_contents($notes, "{$line}\n", FILE_APPEND | LOCK_EX);
});
$Guarded = new Upgrade();
$Guarded->on(Hooks::MessageReceived, static fn (Session $Session, Message $Message): string => "{$Session->identity}:{$Message->payload}");

$secure = getenv('PEERS_TLS') === '1'
   ? [
      'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
      'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
      'verify_peer' => false,
   ]
   : null;

$Node = new HTTP_Server_CLI(Modes::Foreground);
$Node->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('PEERS_PORT'),
   workers: 1,
   secure: $secure,
))
   ->on(Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($Echo, $Guarded) {
      yield $Router->route('/plain', static fn (Request $Request, Response $Response) => $Response->Plaintext->send('plain'));
      yield $Router->route('/ws', static fn (Request $Request, Response $Response) => $Response->upgrade($Echo));
      yield $Router->route('/guarded', static function (Request $Request, Response $Response) use ($Guarded) {
         $Request->identity = 'alice';

         return $Response->upgrade($Guarded);
      });
      yield $Router->route('/anonymous', static fn (Request $Request, Response $Response) => $Response->upgrade($Guarded));
      yield $Router->route('/*', static fn (Request $Request, Response $Response) => $Response->code(404)->send('not found'));
   })
   ->start();
PHP;

      $Peer = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('PEERS_AUTOBOOT');

use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Client_CLI\Events;

$Record = [
   'connected' => false,
   'subprotocol' => null,
   'compressed' => null,
   'echoes' => [],
   'disconnected' => false,
   'returned' => false,
];
$Messages = [
   ['alpha', false],
   ['beta 🔒 ç', false],
   [str_repeat("\x00\xff\x7f", 34_000), true],
];

$Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
$Client->configure(new Configs(
   host: '127.0.0.1',
   port: (int) getenv('PEERS_PORT'),
   secure: getenv('PEERS_TLS') === '1' ? ['verify_peer' => false, 'verify_peer_name' => false] : null,
   handshakeTimeout: 3,
   closeTimeout: 2.0,
));
$Client->on(Events::Connected, static function ($Session) use (&$Record, $Messages): void {
   $Record['connected'] = true;
   $Record['subprotocol'] = $Session->subprotocol;
   $Record['compressed'] = $Session->Deflator !== null;
   foreach ($Messages as [$payload, $binary]) {
      $Session->send($payload, $binary);
   }
});
$Client->on(Events::MessageReceived, static function ($Session, $Message) use (&$Record, $Messages): void {
   $length = strlen($Message->payload);
   $hash = md5($Message->payload);
   $Record['echoes'][] = [
      $Message->binary,
      $Message->binary ? "{$length}:{$hash}" : $Message->payload,
   ];
   if (count($Record['echoes']) === count($Messages)) {
      $Session->close(1000, 'done');
   }
});
$Client->on(Events::Disconnected, static function ($Session) use (&$Record): void {
   $Record['disconnected'] = true;
});
$Socket = $Client->connect('/ws', [], ['bootgly.peer']);
$Record['returned'] = $Socket !== false;

file_put_contents((string) getenv('PEERS_RESULT'), json_encode($Record));
exit(0);
PHP;

      // ! The reserved storage of both nodes and every file they write
      $Storage = Temporaries::reserve('upgrade-live-peers');
      $Root = realpath(dirname($Storage));
      $Real = realpath($Storage);
      $guarded = $Root !== false
         && $Real !== false
         && str_starts_with($Real, "{$Root}/")
         && $Real !== $Root;

      /** A free loopback port. */
      $Reserve = static function (): int {
         $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }

         return (int) substr($name, (int) strrpos($name, ':') + 1);
      };
      /**
       * A client socket, TLS when asked (verification off: the localhost
       * certificate), or false.
       *
       * @return resource|false
       */
      $Dial = static function (int $port, bool $TLS, float $timeout = 2.0) {
         $Context = stream_context_create(['ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
         ]]);
         $scheme = $TLS ? 'tls' : 'tcp';
         $Client = @stream_socket_client(
            "{$scheme}://127.0.0.1:{$port}",
            $code,
            $message,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $Context
         );
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, 2);

         return $Client;
      };
      /** Exactly $length bytes, or null on EOF/timeout. */
      $Exact = static function ($Client, int $length): null|string {
         $data = '';
         while (strlen($data) < $length) {
            $chunk = @fread($Client, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
               if (feof($Client) || stream_get_meta_data($Client)['timed_out']) {
                  return null;
               }
               continue;
            }
            $data .= $chunk;
         }

         return $data;
      };
      /** A response head, or '' when the connection ended first. */
      $Head = static function ($Client): string {
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               if (feof($Client) || stream_get_meta_data($Client)['timed_out']) {
                  return '';
               }
               continue;
            }
            $head .= $byte;
         }

         return $head;
      };
      /** The status code of a head (0 when none). */
      $Status = static function (string $head): int {
         return preg_match('#^HTTP/1\.1 (\d{3}) #', $head, $Match) === 1 ? (int) $Match[1] : 0;
      };
      /**
       * A keep-alive GET: its status and body.
       *
       * @return array{0:int,1:string}
       */
      $Fetch = static function ($Client, int $port, string $path) use ($Head, $Status, $Exact): array {
         fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: keep-alive\r\n\r\n");
         $head = $Head($Client);
         $length = preg_match('/^Content-Length:\s*(\d+)/mi', $head, $Match) === 1 ? (int) $Match[1] : 0;
         $body = $length > 0 ? (string) $Exact($Client, $length) : '';

         return [$Status($head), $body];
      };
      $key = 'dGhlIHNhbXBsZSBub25jZQ==';
      $accept = base64_encode(sha1("{$key}258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true));
      /** An upgrade request on $path; its response head. */
      $Upgrade = static function ($Client, int $port, string $path, null|string $origin = null) use ($Head, $key): string {
         $field = $origin === null ? '' : "Origin: {$origin}\r\n";
         fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n{$field}\r\n");

         return $Head($Client);
      };
      /** A masked client frame. */
      $Frame = static function (int $opcode, string $payload): string {
         $length = strlen($payload);
         $head = chr(0x80 | $opcode);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else if ($length < 65536) {
            $extended = pack('n', $length);
            $head .= chr(0x80 | 126);
            $head .= $extended;
         }
         else {
            $extended = pack('J', $length);
            $head .= chr(0x80 | 127);
            $head .= $extended;
         }
         $mask = "\x1f\x2e\x3d\x4c";
         $masked = '';
         for ($i = 0; $i < $length; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
         }

         return "{$head}{$mask}{$masked}";
      };
      /**
       * One server frame: [opcode, payload] (a Close as "code reason", a
       * binary payload hex-encoded), or null.
       *
       * @return null|array{0:int,1:string}
       */
      $Read = static function ($Client) use ($Exact): null|array {
         $head = $Exact($Client, 2);
         if ($head === null) {
            return null;
         }
         $opcode = ord($head[0]) & 0x0f;
         $length = ord($head[1]) & 0x7f;
         if ($length === 126) {
            $length = (int) (unpack('n', (string) $Exact($Client, 2))[1] ?? 0);
         }
         else if ($length === 127) {
            $length = (int) (unpack('J', (string) $Exact($Client, 8))[1] ?? 0);
         }
         $payload = $length > 0 ? $Exact($Client, $length) : '';
         if ($payload === null) {
            return null;
         }

         return match ($opcode) {
            0x8 => [$opcode, trim(sprintf('%s %s', (string) (unpack('n', $payload)[1] ?? ''), substr($payload, 2)))],
            0x2 => [$opcode, bin2hex($payload)],
            default => [$opcode, $payload],
         };
      };
      /** How the connection ends within 3 s: 'eof', 'timeout' or 'data'. */
      $End = static function ($Client): string {
         stream_set_timeout($Client, 3);
         $chunk = @fread($Client, 1);
         if ($chunk !== false && $chunk !== '') {
            return 'data';
         }

         return feof($Client) ? 'eof' : 'timeout';
      };
      /**
       * The notes a node left so far.
       *
       * @return array<int,array<string,mixed>>
       */
      $Notes = static function (string $notes): array {
         $Records = [];
         foreach ((array) @file($notes, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $Record = json_decode((string) $line, true);
            if (is_array($Record)) {
               $Records[] = $Record;
            }
         }

         return $Records;
      };
      /**
       * Spawn a script in its own session, its output in a file.
       *
       * @param array<string,string> $Variables
       *
       * @return array{0:mixed,1:int}
       */
      $Spawn = static function (string $Script, array $Variables, string $output): array {
         $Environment = (array) getenv();
         foreach ($Variables as $name => $value) {
            $Environment[$name] = $value;
         }
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $output, 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $pid = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

         return [$Process, $pid];
      };
      /** Wait until a node completes a (TLS) connection, up to 10 s. */
      $Ready = static function (int $port, bool $TLS) use ($Dial): bool {
         $deadline = hrtime(true) + 10_000_000_000;
         while (hrtime(true) < $deadline) {
            $Probe = $Dial($port, $TLS, 0.5);
            if ($Probe !== false) {
               fclose($Probe);

               return true;
            }
            usleep(50_000);
         }

         return false;
      };

      $Observed = [];
      $Nodes = [];
      $Peers = [];
      $Clean = ['tls node' => false, 'plain node' => false, 'tls peer' => false, 'plain peer' => false];
      try {
         // ? Only a reservation proven under its root is written to and removed
         if ($guarded === false) {
            throw new RuntimeException("The reserved storage is not under its root: {$Storage}");
         }

         // @ Boot both nodes
         foreach (['tls' => true, 'plain' => false] as $name => $TLS) {
            $port = $Reserve();
            [$Process, $pid] = $Spawn($Server, [
               'PEERS_AUTOBOOT' => BOOTGLY_ROOT_DIR . 'autoboot.php',
               'BOOTGLY_STORAGE_DIR' => "{$Real}/",
               'PEERS_PORT' => (string) $port,
               'PEERS_TLS' => $TLS ? '1' : '0',
               'PEERS_NOTES' => "{$Real}/{$name}.notes",
            ], "{$Real}/{$name}.server.log");
            $Nodes[$name] = ['Process' => $Process, 'pid' => $pid, 'port' => $port, 'TLS' => $TLS];
         }
         $Observed['tls node listens'] = $Ready($Nodes['tls']['port'], true);
         $Observed['plain node listens'] = $Ready($Nodes['plain']['port'], false);
         $port = $Nodes['tls']['port'];

         // --- TLS: a route and the upgrade on one port
         $Client = $Dial($port, true);
         $Observed['tls /plain'] = $Client === false ? null : $Fetch($Client, $port, '/plain');
         if ($Client !== false) {
            fclose($Client);
         }

         $Wire = [];
         $Client = $Dial($port, true);
         if ($Client !== false) {
            $head = $Upgrade($Client, $port, '/ws');
            $Wire['status'] = $Status($head);
            $Wire['accept'] = str_contains($head, "\r\nSec-WebSocket-Accept: {$accept}\r\n");
            fwrite($Client, $Frame(0x1, 'tls-hello'));
            $Wire['text'] = $Read($Client);
            fwrite($Client, $Frame(0x2, "\x00\x01\xfe\xff"));
            $Wire['binary'] = $Read($Client);
            fwrite($Client, $Frame(0x8, pack('n', 1000)));
            $Wire['close'] = $Read($Client);
            $Wire['end'] = $End($Client);
            fclose($Client);
         }
         $Observed['wss /ws'] = $Wire;

         $Client = $Dial($port, true);
         $Observed['tls keep-alive /plain then /ws'] = null;
         if ($Client !== false) {
            $First = $Fetch($Client, $port, '/plain');
            $second = $Status($Upgrade($Client, $port, '/ws'));
            fwrite($Client, $Frame(0x1, 'again'));
            $Observed['tls keep-alive /plain then /ws'] = [$First[0], $second, $Read($Client)];
            fclose($Client);
         }

         // --- A5 over TLS: a non-anonymous same-host endpoint
         $Origins = [
            'wss http:// Origin, identity' => ['/guarded', "http://127.0.0.1:{$port}"],
            'wss https:// Origin, identity' => ['/guarded', "https://127.0.0.1:{$port}"],
            'wss https:// Origin, no identity' => ['/anonymous', "https://127.0.0.1:{$port}"],
         ];
         foreach ($Origins as $row => [$path, $origin]) {
            $Client = $Dial($port, true);
            $Observed[$row] = null;
            if ($Client !== false) {
               $code = $Status($Upgrade($Client, $port, $path, $origin));
               $echo = null;
               if ($code === 101) {
                  fwrite($Client, $Frame(0x1, 'who'));
                  $echo = $Read($Client);
               }
               $Observed[$row] = [$code, $echo];
               fclose($Client);
            }
         }
         // ? The scheme is ignored on plaintext: the 403 above is the TLS rule
         $plain = $Nodes['plain']['port'];
         $Client = $Dial($plain, false);
         $Observed['ws http:// Origin, identity'] = null;
         if ($Client !== false) {
            $code = $Status($Upgrade($Client, $plain, '/guarded', "http://127.0.0.1:{$plain}"));
            $echo = null;
            if ($code === 101) {
               fwrite($Client, $Frame(0x1, 'who'));
               $echo = $Read($Client);
            }
            $Observed['ws http:// Origin, identity'] = [$code, $echo];
            fclose($Client);
         }

         // --- WS_Client_CLI as the peer, plaintext and wss
         foreach (['plain' => false, 'tls' => true] as $name => $TLS) {
            $result = "{$Real}/{$name}.peer.json";
            [$Process, $pid] = $Spawn($Peer, [
               'PEERS_AUTOBOOT' => BOOTGLY_ROOT_DIR . 'autoboot.php',
               'BOOTGLY_STORAGE_DIR' => "{$Real}/",
               'PEERS_PORT' => (string) $Nodes[$name]['port'],
               'PEERS_TLS' => $TLS ? '1' : '0',
               'PEERS_RESULT' => $result,
            ], "{$Real}/{$name}.peer.log");
            $Peers[$name] = ['Process' => $Process, 'pid' => $pid];
            $deadline = hrtime(true) + 10_000_000_000;
            while (is_resource($Process) && proc_get_status($Process)['running'] && hrtime(true) < $deadline) {
               usleep(20_000);
            }
            $Record = json_decode((string) @file_get_contents($result), true);
            $Observed["client {$name}"] = is_array($Record) ? $Record : null;

            // @ The endpoint saw the client's session close
            $closed = 0;
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               $closed = 0;
               foreach ($Notes("{$Real}/{$name}.notes") as $Note) {
                  $closed += ($Note['closed'] ?? null) === 'bootgly.peer' ? 1 : 0;
               }
               if ($closed > 0) {
                  break;
               }
               usleep(20_000);
            } while (hrtime(true) < $deadline);
            $Observed["client {$name} closed on the server"] = $closed;
         }

         // @ Both nodes kept serving
         foreach ($Nodes as $name => $Node) {
            $Observed["{$name} node alive"] = is_resource($Node['Process']) && proc_get_status($Node['Process'])['running'];
         }
      }
      finally {
         // ! Whole session groups this spec spawned; never PID 0/-1 (this runner's group)
         foreach (['node' => $Nodes, 'peer' => $Peers] as $kind => $Spawned) {
            foreach ($Spawned as $name => $Child) {
               $pid = $Child['pid'];
               if ($pid > 0) {
                  posix_kill(-$pid, SIGKILL);
               }
               if (is_resource($Child['Process'])) {
                  proc_close($Child['Process']);
               }
               $cleanup = hrtime(true) + 2_000_000_000;
               while ($pid > 0 && posix_kill(-$pid, 0) && hrtime(true) < $cleanup) {
                  usleep(10_000);
               }
               $Clean["{$name} {$kind}"] = $pid > 0 && posix_kill(-$pid, 0) === false;
            }
         }

         // ! Remove only inside the reservation proven under its root
         if ($guarded) {
            $Remove = static function (string $directory) use (&$Remove, $Real): void {
               if (str_starts_with($directory, "{$Real}") === false) {
                  return;
               }
               foreach ((array) @scandir($directory) as $entry) {
                  if ($entry === '.' || $entry === '..' || $entry === false) {
                     continue;
                  }
                  $path = "{$directory}/{$entry}";
                  if (is_dir($path) && is_link($path) === false) {
                     $Remove($path);
                  }
                  else {
                     @unlink($path);
                  }
               }
               @rmdir($directory);
            };
            $Remove((string) $Real);
         }
      }
      $Observed['group clean'] = $Clean;

      // :
      $Echoes = [
         [false, 'alpha'],
         [false, 'beta 🔒 ç'],
         [true, sprintf('102000:%s', md5(str_repeat("\x00\xff\x7f", 34_000)))],
      ];
      $Expected = [
         'connected' => true,
         'subprotocol' => 'bootgly.peer',
         'compressed' => true,
         'echoes' => $Echoes,
         'disconnected' => true,
         'returned' => true,
      ];

      yield new Assertion(description: 'both nodes booted, kept serving and left their groups clean')
         ->expect([
            'tls node listens' => $Observed['tls node listens'] ?? null,
            'plain node listens' => $Observed['plain node listens'] ?? null,
            'tls node alive' => $Observed['tls node alive'] ?? null,
            'plain node alive' => $Observed['plain node alive'] ?? null,
            'group clean' => $Observed['group clean'],
         ], Op::Identical, [
            'tls node listens' => true,
            'plain node listens' => true,
            'tls node alive' => true,
            'plain node alive' => true,
            'group clean' => [
               'tls node' => true,
               'plain node' => true,
               'tls peer' => true,
               'plain peer' => true,
            ],
         ])
         ->assert();

      yield new Assertion(description: 'TLS: /plain answers 200 and /ws upgrades (101, accept, echo, Close) on the same port')
         ->expect([
            'tls /plain' => $Observed['tls /plain'] ?? null,
            'wss /ws' => $Observed['wss /ws'] ?? null,
            'tls keep-alive /plain then /ws' => $Observed['tls keep-alive /plain then /ws'] ?? null,
         ], Op::Identical, [
            'tls /plain' => [200, 'plain'],
            'wss /ws' => [
               'status' => 101,
               'accept' => true,
               'text' => [0x1, 'tls-hello'],
               'binary' => [0x2, '0001feff'],
               'close' => [0x8, '1000'],
               'end' => 'eof',
            ],
            'tls keep-alive /plain then /ws' => [200, 101, [0x1, 'again']],
         ])
         ->assert();

      yield new Assertion(description: 'A5 over TLS: an http:// Origin is refused, the https:// one is accepted with an identity')
         ->expect([
            'wss http:// Origin, identity' => $Observed['wss http:// Origin, identity'] ?? null,
            'wss https:// Origin, identity' => $Observed['wss https:// Origin, identity'] ?? null,
            'wss https:// Origin, no identity' => $Observed['wss https:// Origin, no identity'] ?? null,
            'ws http:// Origin, identity' => $Observed['ws http:// Origin, identity'] ?? null,
         ], Op::Identical, [
            'wss http:// Origin, identity' => [403, null],
            'wss https:// Origin, identity' => [101, [0x1, 'alice:who']],
            'wss https:// Origin, no identity' => [403, null],
            'ws http:// Origin, identity' => [101, [0x1, 'alice:who']],
         ])
         ->assert();

      yield new Assertion(description: 'WS_Client_CLI: connects to /ws, gets its echoes and closes cleanly, plaintext and wss')
         ->expect([
            'client plain' => $Observed['client plain'] ?? null,
            'client plain closed on the server' => $Observed['client plain closed on the server'] ?? null,
            'client tls' => $Observed['client tls'] ?? null,
            'client tls closed on the server' => $Observed['client tls closed on the server'] ?? null,
         ], Op::Identical, [
            'client plain' => $Expected,
            'client plain closed on the server' => 1,
            'client tls' => $Expected,
            'client tls closed on the server' => 1,
         ])
         ->assert();
   })
);
