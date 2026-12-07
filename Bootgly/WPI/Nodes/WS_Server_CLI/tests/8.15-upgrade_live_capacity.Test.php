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
 * Mixed capacity on one worker, live: HTTP uploads and the WebSocket
 * messages of a session upgraded on an `HTTP_Server_CLI` route
 * (`$Response->upgrade($Endpoint)`) draw on the same worker ledger — the
 * Inbound share, half of `maxWorkerPendingBytes`.
 *
 * A Foreground server (`workers: 1`, `maxWorkerPendingBytes` 8 MiB, so a
 * 4 MiB Inbound share) serves `/ws` (an echo endpoint of 1 MiB frames and
 * 6 MiB messages), `/small` (an echo endpoint of 16 KiB frames and 64 KiB
 * messages), `/upload` (answers the length of the body it received),
 * `/ledger` (the Inbound room left) and `/pid`.
 *
 * - Its boot logs the warning that a message of up to 7340032 bytes (the
 *   largest endpoint's message plus frame limit) cannot fit the 4194304-byte
 *   Inbound share; a second boot with the default budget logs none.
 * - Control: with nothing else held, a 1.5 MiB message in four fragments
 *   (three unfinished) is echoed whole.
 * - Upload first: an upload held in flight (2.5 MB of a 3 MB body) leaves
 *   less than 2 MiB of Inbound room; the same message is then refused at its
 *   second fragment with Close 1009 (Session::hold(): a hold that does not fit and evicts no
 *   larger session closes this one), and the upload, finished afterwards,
 *   is answered 200 with all 3000000 bytes.
 * - Message first: a session holding the three unfinished fragments leaves
 *   exactly 2 MiB of room; an upload sent then is refused with 503 (the
 *   HTTP/1.1 refusal of a body the Inbound share cannot hold; a body never
 *   evicts a session), and the session, finishing its message afterwards,
 *   gets its echo.
 * - The session budget is per endpoint: on `/small` a 64 KiB message is
 *   echoed, 80 KiB closes 1009, and a 32 KiB frame header closes 1009.
 * - Each fragment above is followed by a ping and sent once its pong is
 *   back, so a refused frame is the first one decoded from its read. The
 *   last row sends the 80 KiB message in one write: its refused fragment is
 *   decoded behind the others of that read, and still gets its Close 1009
 *   (WS-4: the transport used to drop that Close and close at once).
 * - The worker stays healthy: once everything ended the Inbound room is
 *   whole again (4194304), `/pid` still answers from the same worker and
 *   nothing crashed.
 */
return new Test(
   description: 'Mixed capacity: HTTP uploads and upgraded WebSocket messages share the worker Inbound ledger',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('CAPACITY_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events as Hooks;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;

// ! Built once, pre-fork, and captured by the routes
$Echo = static fn (Session $Session, Message $Message): string => $Message->payload;
$Large = new Upgrade(anonymous: true, maxFrameSize: 1_048_576, maxMessageSize: 6_291_456);
$Large->on(Hooks::MessageReceived, $Echo);
$Small = new Upgrade(anonymous: true, maxFrameSize: 16_384, maxMessageSize: 65_536);
$Small->on(Hooks::MessageReceived, $Echo);

$budget = (int) getenv('CAPACITY_BUDGET');
$Server = new HTTP_Server_CLI(Modes::Foreground);
$Server->configure(new HTTP_Server_CLI\Configs(
   host: '127.0.0.1',
   port: (int) getenv('CAPACITY_PORT'),
   workers: 1,
   maxWorkerPendingBytes: $budget > 0 ? $budget : null,
))
   ->on(HTTP_Server_CLI\Events::RequestReceived, static function (Request $Request, Response $Response, Router $Router) use ($Large, $Small): Generator {
      yield $Router->route('/pid', static fn (Request $Request, Response $Response): Response => $Response(body: (string) getmypid()), GET);
      yield $Router->route('/ledger', static function (Request $Request, Response $Response): Response {
         // @ The Inbound room this worker has left
         $Probe = new Buffers(Shares::Inbound);

         return $Response(body: (string) $Probe->available);
      }, GET);
      yield $Router->route('/upload', static fn (Request $Request, Response $Response): Response => $Response(body: (string) strlen($Request->Body->raw)), POST);
      yield $Router->route('/ws', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Large), GET);
      yield $Router->route('/small', static fn (Request $Request, Response $Response): Response => $Response->upgrade($Small), GET);
   })
   ->start();
PHP;

      // ! Sizes
      $MiB = 1_048_576;
      $fragment = 524_288;
      $declared = 3_000_000;
      $held = 2_500_000;

      /** A masked client frame (zero mask key: the payload as it is). */
      $Frame = static function (int $opcode, string $payload, bool $fin = true): string {
         $length = strlen($payload);
         $head = chr(($fin ? 0x80 : 0x00) | $opcode);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else if ($length < 65536) {
            $head .= chr(0x80 | 126);
            $head .= pack('n', $length);
         }
         else {
            $head .= chr(0x80 | 127);
            $head .= pack('J', $length);
         }

         return "{$head}\x00\x00\x00\x00{$payload}";
      };
      /**
       * Upgrade on `$path`: the handshaken client, or false.
       *
       * @return resource|false
       */
      $Open = static function (int $port, string $path) {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, 3);
         $key = 'dGhlIHNhbXBsZSBub25jZQ==';
         @fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\n\r\n");
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === false || $byte === '') {
               break;
            }
            $head .= $byte;
         }
         if (str_starts_with($head, 'HTTP/1.1 101') === false) {
            fclose($Client);

            return false;
         }

         return $Client;
      };
      /**
       * Read server frames until `$Until` says so, EOF, a reset or `$seconds`.
       *
       * @param resource $Client
       *
       * @return array{0:array<int,array{0:int,1:string}>,1:string} The frames
       *         ([opcode, payload]) and how the read ended.
       */
      $Collect = static function ($Client, Closure $Until, float $seconds = 4.0): array {
         stream_set_blocking($Client, false);
         $wire = '';
         $Frames = [];
         $end = 'timeout';
         $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
         while (hrtime(true) < $deadline) {
            // @@ Decode every whole frame read so far
            while (strlen($wire) >= 2) {
               $opcode = ord($wire[0]) & 0x0f;
               $length = ord($wire[1]) & 0x7f;
               $at = 2;
               if ($length === 126) {
                  if (strlen($wire) < 4) {
                     break;
                  }
                  $length = (int) unpack('n', substr($wire, 2, 2))[1];
                  $at = 4;
               }
               else if ($length === 127) {
                  if (strlen($wire) < 10) {
                     break;
                  }
                  $length = (int) unpack('J', substr($wire, 2, 8))[1];
                  $at = 10;
               }
               if (strlen($wire) < $at + $length) {
                  break;
               }
               $Frames[] = [$opcode, substr($wire, $at, $length)];
               $wire = substr($wire, $at + $length);
            }
            if ($Until($Frames)) {
               $end = 'done';
               break;
            }

            $Read = [$Client];
            $Write = null;
            $Except = null;
            if (@stream_select($Read, $Write, $Except, 0, 100_000) === 0) {
               continue;
            }
            $chunk = @fread($Client, 262_144);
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
         }
         stream_set_blocking($Client, true);

         return [$Frames, $end];
      };
      /** The close code among `$Frames`, or 0. */
      $Code = static function (array $Frames): int {
         foreach ($Frames as [$opcode, $payload]) {
            if ($opcode === 0x8) {
               return strlen($payload) >= 2 ? (int) unpack('n', $payload)[1] : 0;
            }
         }

         return 0;
      };
      /** The first data message among `$Frames` (opcode 2), or null. */
      $Data = static function (array $Frames): null|string {
         foreach ($Frames as [$opcode, $payload]) {
            if ($opcode === 0x2) {
               return $payload;
            }
         }

         return null;
      };
      /**
       * Read one HTTP/1.1 response from a connected client.
       *
       * @param resource $Client
       *
       * @return null|array{0:int,1:string} [status, body] — null when closed first.
       */
      $Answer = static function ($Client): null|array {
         stream_set_blocking($Client, true);
         stream_set_timeout($Client, 4);
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = @fread($Client, 1);
            if ($byte === '' || $byte === false) {
               return null;
            }
            $head .= $byte;
         }
         $length = preg_match('/^Content-Length:\s*(\d+)/mi', $head, $Match) === 1 ? (int) $Match[1] : 0;
         $body = '';
         while (strlen($body) < $length) {
            $chunk = @fread($Client, $length - strlen($body));
            if ($chunk === '' || $chunk === false) {
               return null;
            }
            $body .= $chunk;
         }

         return [(int) substr($head, 9, 3), $body];
      };
      /** One plain GET on its own connection: [status, body] or null. */
      $Ask = static function (int $port, string $URI) use ($Answer): null|array {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return null;
         }
         @fwrite($Client, "GET {$URI} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
         $Result = $Answer($Client);
         fclose($Client);

         return $Result;
      };
      /** The Inbound room the worker reports, or -1. */
      $Room = static function (int $port) use ($Ask): int {
         $Result = $Ask($port, '/ledger');

         return $Result !== null && $Result[0] === 200 ? (int) $Result[1] : -1;
      };
      /** An upload of `$declared` bytes: its connected client after `$head` and nothing else. */
      $Upload = static function (int $port) use ($declared) {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 2.0);
         if ($Client === false) {
            return false;
         }
         stream_set_timeout($Client, 4);
         @fwrite($Client, "POST /upload HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/octet-stream\r\nContent-Length: {$declared}\r\nConnection: close\r\n\r\n");

         return $Client;
      };

      // ! The 1.5 MiB message: three unfinished binary fragments and a short last one
      $A = str_repeat('a', $fragment);
      $B = str_repeat('b', $fragment);
      $C = str_repeat('c', $fragment);
      $Fragments = [
         $Frame(0x2, $A, false),
         $Frame(0x0, $B, false),
         $Frame(0x0, $C, false),
      ];
      $Last = $Frame(0x0, 'end');
      $digest = md5("{$A}{$B}{$C}end");
      $Echoed = static fn (array $Frames): bool => $Data($Frames) !== null;
      /**
       * Send `$bytes`, then a ping, and read until its pong (or EOF): every
       * frame of `$bytes` was decoded by then, and the next write starts a
       * read of its own — a refused frame is always the first one decoded
       * from its read (a fault pipelined behind another frame of the same
       * read — WS-4 — has a row of its own).
       *
       * @param resource $Client
       *
       * @return array{0:array<int,array{0:int,1:string}>,1:string}
       */
      $Step = static function ($Client, string $bytes) use ($Frame, $Collect): array {
         @fwrite($Client, $bytes);
         @fwrite($Client, $Frame(0x9, 'sync'));

         return $Collect($Client, static fn (array $Frames): bool => in_array([0xA, 'sync'], $Frames, true));
      };

      /**
       * Boot one server with `$budget` (0 = the default), run `$Drive` on its
       * port, then kill its session group.
       *
       * @return array{0:array<string,mixed>,1:string,2:bool} What `$Drive`
       *         saw, the server log, whether the group was left clean.
       */
      $Run = static function (int $budget, string $label, Closure $Drive) use ($Script): array {
         // @ Reserve a free loopback port
         $Reservation = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }

         // ! Storage of its own; the log goes to files in it
         $Storage = Temporaries::reserve("upgrade-live-capacity-{$label}");
         $stdout = "{$Storage}/server.out";
         $stderr = "{$Storage}/server.err";
         $Environment = (array) getenv();
         $Environment['CAPACITY_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
         $Environment['CAPACITY_PORT'] = (string) $port;
         $Environment['CAPACITY_BUDGET'] = (string) $budget;
         $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

         $Observed = [];
         $log = '';
         $master = 0;
         $Process = null;
         $clean = false;
         try {
            $Process = proc_open(
               [PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'memory_limit=256M', '-r', $Script],
               [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
               $Pipes,
               BOOTGLY_ROOT_BASE,
               $Environment,
            );
            $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;

            // @ Wait until it answers
            $up = false;
            $deadline = hrtime(true) + 10_000_000_000;
            while ($master > 0 && $up === false && hrtime(true) < $deadline) {
               usleep(50_000);
               $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.2);
               if ($Probe !== false) {
                  fclose($Probe);
                  $up = true;
               }
            }
            $Observed['server up'] = $up;
            if ($up) {
               $Observed += $Drive($port);
            }
            $Observed['master alive'] = is_resource($Process) && proc_get_status($Process)['running'];
         }
         finally {
            // ! The whole session group; never PID 0/-1 (this runner's group)
            if ($master > 0) {
               posix_kill(-$master, SIGKILL);
            }
            if (is_resource($Process)) {
               proc_close($Process);
            }
            $cleanup = hrtime(true) + 3_000_000_000;
            while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
               usleep(10_000);
            }
            $clean = $master > 0 && posix_kill(-$master, 0) === false;
            $out = (string) @file_get_contents($stdout);
            $err = (string) @file_get_contents($stderr);
            $log = "{$out}{$err}";

            // @ Remove the storage — only inside the reserved directory
            $real = realpath($Storage);
            $parent = realpath(dirname($Storage));
            $removed = false;
            if ($real !== false && $parent !== false && str_starts_with($real, "{$parent}/")) {
               $Entries = new RecursiveIteratorIterator(
                  new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
                  RecursiveIteratorIterator::CHILD_FIRST
               );
               foreach ($Entries as $Entry) {
                  /** @var SplFileInfo $Entry */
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
               $removed = @rmdir($real);
            }
            $Observed['storage removed'] = $removed;
         }

         return [$Observed, $log, $clean];
      };

      // @ The small budget: 8 MiB, an Inbound share of 4 MiB
      [$Observed, $log, $clean] = $Run(8 * $MiB, 'small', static function (int $port) use (
         $Open, $Collect, $Step, $Code, $Data, $Ask, $Room, $Upload, $Answer, $Frame,
         $Fragments, $Last, $digest, $Echoed, $held, $declared, $MiB
      ): array {
         $Observed = [];
         $Before = $Ask($port, '/pid');
         $pid = $Before !== null && $Before[0] === 200 ? (int) $Before[1] : 0;
         $Observed['the worker answers /pid'] = $pid > 0;
         $Observed['inbound room at rest'] = $Room($port);

         // # Control: the message alone is echoed whole
         $Client = $Open($port, '/ws');
         $Observed['control: upgraded'] = $Client !== false;
         if ($Client !== false) {
            foreach ($Fragments as $bytes) {
               $Step($Client, $bytes);
            }
            @fwrite($Client, $Last);
            [$Frames] = $Collect($Client, $Echoed);
            $Observed['control: the 1.5 MiB message is echoed whole'] = md5((string) $Data($Frames)) === $digest;
            fclose($Client);
         }

         // # Upload first: 2.5 MB of a 3 MB body held in flight
         $Uploading = $Upload($port);
         $Observed['upload first: connected'] = $Uploading !== false;
         if ($Uploading !== false) {
            @fwrite($Uploading, str_repeat('u', $held));
            $room = -1;
            $deadline = hrtime(true) + 3_000_000_000;
            do {
               usleep(20_000);
               $room = $Room($port);
            } while (($room < 0 || $room >= 2 * $MiB) && hrtime(true) < $deadline);
            $Observed['upload first: inbound room under 2 MiB'] = $room >= 0 && $room < 2 * $MiB;

            // @ The same message on a new session: its second fragment cannot be held
            $Client = $Open($port, '/ws');
            $Observed['upload first: upgraded'] = $Client !== false;
            if ($Client !== false) {
               [$Frames] = $Step($Client, $Fragments[0]);
               $Observed['upload first: the first fragment is held'] = in_array([0xA, 'sync'], $Frames, true);
               [$Frames, $end] = $Step($Client, $Fragments[1]);
               $Observed['upload first: the message is closed 1009'] = $Code($Frames);
               $Observed['upload first: no echo'] = $Data($Frames) === null;
               $Observed['upload first: the connection ends'] = $end;
               fclose($Client);
            }

            // @ The rest of the body
            @fwrite($Uploading, str_repeat('u', $declared - $held));
            $Result = $Answer($Uploading);
            $Observed['upload first: the upload is answered whole'] = $Result;
            fclose($Uploading);
         }
         $Observed['inbound room after the upload'] = $Room($port);

         // # Message first: three unfinished fragments held
         $Client = $Open($port, '/ws');
         $Observed['message first: upgraded'] = $Client !== false;
         if ($Client !== false) {
            $Pongs = [];
            foreach ($Fragments as $bytes) {
               [$Frames] = $Step($Client, $bytes);
               $Pongs[] = in_array([0xA, 'sync'], $Frames, true);
            }
            $Observed['message first: the three fragments are held'] = $Pongs === [true, true, true];
            $Observed['message first: inbound room with the message held'] = $Room($port);

            // @ An upload now cannot be held
            $Uploading = $Upload($port);
            $Result = null;
            if ($Uploading !== false) {
               $chunk = str_repeat('u', 65_536);
               $sent = 0;
               while ($sent < $declared) {
                  if (@fwrite($Uploading, $chunk) === false) {
                     break;
                  }
                  $sent += 65_536;
                  // ? The refusal is already there: stop sending
                  $Read = [$Uploading];
                  $Write = null;
                  $Except = null;
                  if (@stream_select($Read, $Write, $Except, 0, 10_000) > 0) {
                     break;
                  }
               }
               $Result = $Answer($Uploading);
               fclose($Uploading);
            }
            $Observed['message first: the upload is refused'] = $Result === null ? null : $Result[0];

            // @ The session finishes its message
            @fwrite($Client, $Last);
            [$Frames] = $Collect($Client, $Echoed);
            $Observed['message first: the session still gets its echo'] = md5((string) $Data($Frames)) === $digest;
            fclose($Client);
         }

         // # The session budget is per endpoint
         $piece = str_repeat('s', 16_384);
         $Client = $Open($port, '/small');
         $Observed['small: upgraded'] = $Client !== false;
         if ($Client !== false) {
            // @ 64 KiB — the endpoint's message limit — is echoed
            $Step($Client, $Frame(0x2, $piece, false));
            $Step($Client, $Frame(0x0, $piece, false));
            $Step($Client, $Frame(0x0, $piece, false));
            [$Frames] = $Step($Client, $Frame(0x0, $piece));
            $Observed['small: a 64 KiB message is echoed'] = strlen((string) $Data($Frames));
            // @ 80 KiB is past it
            for ($index = 0; $index < 4; $index++) {
               $Step($Client, $Frame($index === 0 ? 0x2 : 0x0, $piece, false));
            }
            [$Frames, $end] = $Step($Client, $Frame(0x0, $piece));
            $Observed['small: an 80 KiB message is closed'] = $Code($Frames);
            $Observed['small: the connection ends'] = $end;
            fclose($Client);
         }
         $Client = $Open($port, '/small');
         if ($Client !== false) {
            // @ A frame header past the 16 KiB frame limit
            $Header = $Frame(0x2, str_repeat('f', 32_768));
            [$Frames] = $Step($Client, substr($Header, 0, 1_024));
            $Observed['small: a 32 KiB frame is closed'] = $Code($Frames);
            fclose($Client);
         }
         // # The same 80 KiB message in one write: its refused fragment is
         //   decoded behind the others of the same read (WS-4)
         $Client = $Open($port, '/small');
         if ($Client !== false) {
            $bytes = '';
            for ($index = 0; $index < 5; $index++) {
               $bytes .= $Frame($index === 0 ? 0x2 : 0x0, $piece, $index === 4);
            }
            @fwrite($Client, $bytes);
            [$Frames] = $Collect($Client, static fn (array $Frames): bool => false);
            $Observed['pipelined: an 80 KiB message in one write is closed'] = $Code($Frames);
            fclose($Client);
         }

         // # The worker stays healthy
         $Observed['inbound room at the end'] = $Room($port);
         $After = $Ask($port, '/pid');
         $Observed['the same worker answers /pid after'] = $After !== null && $After[0] === 200 && (int) $After[1] === $pid;

         return $Observed;
      });
      $warning = 'A message of up to 7340032 bytes, which the routes upgrading to Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade accept, cannot fit what unfinished inbound data may hold (4194304 bytes';
      $Observed['the boot warns the endpoint limit does not fit the Inbound share'] = str_contains($log, $warning);
      $Observed['no crash logged'] = str_contains($log, 'crashed') === false;
      $Observed['group clean'] = $clean;

      yield new Assertion(description: 'an upload held in flight leaves too little Inbound room: the WebSocket message is closed 1009, the upload completes')
         ->expect([
            'server up' => $Observed['server up'] ?? null,
            'the worker answers /pid' => $Observed['the worker answers /pid'] ?? null,
            'inbound room at rest' => $Observed['inbound room at rest'] ?? null,
            'control: upgraded' => $Observed['control: upgraded'] ?? null,
            'control: the 1.5 MiB message is echoed whole' => $Observed['control: the 1.5 MiB message is echoed whole'] ?? null,
            'upload first: connected' => $Observed['upload first: connected'] ?? null,
            'upload first: inbound room under 2 MiB' => $Observed['upload first: inbound room under 2 MiB'] ?? null,
            'upload first: upgraded' => $Observed['upload first: upgraded'] ?? null,
            'upload first: the first fragment is held' => $Observed['upload first: the first fragment is held'] ?? null,
            'upload first: the message is closed 1009' => $Observed['upload first: the message is closed 1009'] ?? null,
            'upload first: no echo' => $Observed['upload first: no echo'] ?? null,
            'upload first: the connection ends' => $Observed['upload first: the connection ends'] ?? null,
            'upload first: the upload is answered whole' => $Observed['upload first: the upload is answered whole'] ?? null,
            'inbound room after the upload' => $Observed['inbound room after the upload'] ?? null,
         ], Op::Identical, [
            'server up' => true,
            'the worker answers /pid' => true,
            'inbound room at rest' => 4 * $MiB,
            'control: upgraded' => true,
            'control: the 1.5 MiB message is echoed whole' => true,
            'upload first: connected' => true,
            'upload first: inbound room under 2 MiB' => true,
            'upload first: upgraded' => true,
            'upload first: the first fragment is held' => true,
            'upload first: the message is closed 1009' => 1009,
            'upload first: no echo' => true,
            'upload first: the connection ends' => 'eof',
            'upload first: the upload is answered whole' => [200, (string) $declared],
            'inbound room after the upload' => 4 * $MiB,
         ])
         ->assert();

      yield new Assertion(description: 'an unfinished WebSocket message held leaves too little Inbound room: the upload is refused 503, the session goes on')
         ->expect([
            'message first: upgraded' => $Observed['message first: upgraded'] ?? null,
            'message first: the three fragments are held' => $Observed['message first: the three fragments are held'] ?? null,
            'message first: inbound room with the message held' => $Observed['message first: inbound room with the message held'] ?? null,
            'message first: the upload is refused' => $Observed['message first: the upload is refused'] ?? null,
            'message first: the session still gets its echo' => $Observed['message first: the session still gets its echo'] ?? null,
         ], Op::Identical, [
            'message first: upgraded' => true,
            'message first: the three fragments are held' => true,
            'message first: inbound room with the message held' => 2 * $MiB,
            'message first: the upload is refused' => 503,
            'message first: the session still gets its echo' => true,
         ])
         ->assert();

      yield new Assertion(description: 'the session budget is per endpoint: past its message or frame limit a session is closed 1009')
         ->expect([
            'small: upgraded' => $Observed['small: upgraded'] ?? null,
            'small: a 64 KiB message is echoed' => $Observed['small: a 64 KiB message is echoed'] ?? null,
            'small: an 80 KiB message is closed' => $Observed['small: an 80 KiB message is closed'] ?? null,
            'small: the connection ends' => $Observed['small: the connection ends'] ?? null,
            'small: a 32 KiB frame is closed' => $Observed['small: a 32 KiB frame is closed'] ?? null,
         ], Op::Identical, [
            'small: upgraded' => true,
            'small: a 64 KiB message is echoed' => 65_536,
            'small: an 80 KiB message is closed' => 1009,
            'small: the connection ends' => 'eof',
            'small: a 32 KiB frame is closed' => 1009,
         ])
         ->assert();

      yield new Assertion(description: 'the boot warns the endpoint limit does not fit, and the worker stays healthy')
         ->expect([
            'the boot warns the endpoint limit does not fit the Inbound share' => $Observed['the boot warns the endpoint limit does not fit the Inbound share'],
            'inbound room at the end' => $Observed['inbound room at the end'] ?? null,
            'the same worker answers /pid after' => $Observed['the same worker answers /pid after'] ?? null,
            'master alive' => $Observed['master alive'] ?? null,
            'no crash logged' => $Observed['no crash logged'],
            'group clean' => $Observed['group clean'],
            'storage removed' => $Observed['storage removed'] ?? null,
         ], Op::Identical, [
            'the boot warns the endpoint limit does not fit the Inbound share' => true,
            'inbound room at the end' => 4 * $MiB,
            'the same worker answers /pid after' => true,
            'master alive' => true,
            'no crash logged' => true,
            'group clean' => true,
            'storage removed' => true,
         ])
         ->assert();

      // ! Kept for the last assertion
      $pipelined = $Observed['pipelined: an 80 KiB message in one write is closed'] ?? null;

      // @ The default budget (64 MiB): the endpoint limit fits, no warning
      [$Observed, $log, $clean] = $Run(0, 'default', static function (int $port) use ($Ask): array {
         $Result = $Ask($port, '/pid');

         return [
            'the worker answers /pid' => $Result !== null && $Result[0] === 200 && (int) $Result[1] > 0,
         ];
      });
      $Observed['no Inbound-share warning'] = str_contains($log, 'which the routes upgrading to') === false;
      $Observed['group clean'] = $clean;

      yield new Assertion(description: 'with a budget the endpoint limit fits, the boot logs no Inbound-share warning')
         ->expect($Observed, Op::Identical, [
            'server up' => true,
            'the worker answers /pid' => true,
            'master alive' => true,
            'storage removed' => true,
            'no Inbound-share warning' => true,
            'group clean' => true,
         ])
         ->assert();

      // ! Last, after every other row was checked: the pipelined fault (WS-4)
      yield new Assertion(description: 'a refused fragment decoded behind others of the same read still gets its Close 1009 (WS-4)')
         ->expect([
            'pipelined: an 80 KiB message in one write is closed' => $pipelined,
         ], Op::Identical, [
            'pipelined: an 80 KiB message in one write is closed' => 1009,
         ])
         ->assert();
   }),
);
