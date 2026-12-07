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


/**
 * A session that closes itself delivers what it already sent, and its Close
 * frame, to a peer that keeps sending: the connection ends through the
 * transport's lingering close, never an immediate one — whose reset, the
 * moment the peer's next frame arrives, would discard the output the peer has
 * not read yet.
 *
 * Nothing follows the Close frame either: a second `close()`, a `send()` and
 * a reply after it write nothing (a write after the lingering close shut the
 * write side would fail and reset the connection too).
 *
 * The server runs in its own session, in Interactive mode with one worker. A
 * peer with a small receive window echoes 256 KiB, asks the handler to close,
 * then sends one more frame before it reads.
 */
return new Test(
   description: 'A WebSocket session that closes should deliver its pending output and one Close to a peer that keeps sending',
   skip: function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false
      || function_exists('proc_open') === false
      || function_exists('socket_create') === false,
   test: new Assertions(Case: function (): Generator {
      $Script = <<<'PHP'
$Session = posix_setsid();
if ($Session === false || $Session === -1) {
   exit(125);
}

require getenv('CLOSING_AUTOBOOT');

use Bootgly\ACI\Process;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Nodes\WS_Server_CLI;

final class ClosingSession extends WS_Server_CLI
{
   protected function work (Process $Process, int $index): void
   {
      file_put_contents((string) getenv('CLOSING_NOTES'), json_encode([
         'boot' => posix_getpid(),
      ]) . "\n", FILE_APPEND | LOCK_EX);

      parent::work($Process, $index);
   }
}

$Server = new ClosingSession(Modes::Interactive);
$Server->configure(new WS_Server_CLI\Configs(
   host: '127.0.0.1',
   port: (int) getenv('CLOSING_PORT'),
   workers: 1,
));
$Server->on(WS_Server_CLI\Events::MessageReceived, static function ($Session, $Message): null|string {
   if ($Message->payload === 'quit') {
      $Session->close(4000, 'bye');

      return null;
   }
   if ($Message->payload === 'twice') {
      $Session->close(4000, 'bye');
      $Session->close(1000);
      $Session->send('after');

      return 'reply';
   }

   return $Message->payload;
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
      $notes = (string) tempnam(sys_get_temp_dir(), 'bootgly-closing-session-');

      /** A masked client frame. */
      $Frame = static function (int $opcode, string $payload): string {
         $length = strlen($payload);
         $head = chr(0x80 | $opcode);
         if ($length < 126) {
            $head .= chr(0x80 | $length);
         }
         else if ($length < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $length);
         }
         else {
            $head .= chr(0x80 | 127) . pack('J', $length);
         }

         // ! A zero mask key: the payload as it is
         return "{$head}\x00\x00\x00\x00{$payload}";
      };
      /** A handshaken peer whose receive window is small, or false. */
      $Connect = static function (int $port) {
         $Socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         if ($Socket === false) {
            return false;
         }
         socket_set_option($Socket, SOL_SOCKET, SO_RCVBUF, 4096);
         if (@socket_connect($Socket, '127.0.0.1', $port) === false) {
            socket_close($Socket);

            return false;
         }
         $Client = socket_export_stream($Socket);
         stream_set_timeout($Client, 2);
         fwrite($Client, "GET / HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Version: 13\r\n\r\n");
         $head = '';
         while (str_contains($head, "\r\n\r\n") === false) {
            $byte = fread($Client, 1);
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
       * Read to the end — EOF, a reset, or 3 s — and decode the frames.
       *
       * @return array{0: array<int,array{0:int,1:string}>, 1: string, 2: int}
       */
      $Collect = static function ($Client): array {
         stream_set_blocking($Client, false);
         $wire = '';
         $end = 'timeout';
         $deadline = hrtime(true) + 3_000_000_000;
         while (hrtime(true) < $deadline) {
            $Read = [$Client];
            $Write = null;
            $Except = null;
            if (@stream_select($Read, $Write, $Except, 0, 100_000) === 0) {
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
         }
         $Frames = [];
         $offset = 0;
         $total = strlen($wire);
         while ($offset + 2 <= $total) {
            $opcode = ord($wire[$offset]) & 0x0f;
            $length = ord($wire[$offset + 1]) & 0x7f;
            $at = $offset + 2;
            if ($length === 126) {
               $length = (int) (unpack('n', substr($wire, $at, 2))[1] ?? 0);
               $at += 2;
            }
            else if ($length === 127) {
               $length = (int) (unpack('J', substr($wire, $at, 8))[1] ?? 0);
               $at += 8;
            }
            if ($at + $length > $total) {
               $Frames[] = [$opcode, 'truncated'];
               break;
            }
            $payload = substr($wire, $at, $length);
            $Frames[] = $opcode === 0x8
               ? [$opcode, (string) (unpack('n', $payload)[1] ?? '') . ' ' . substr($payload, 2)]
               : [$opcode, $length === 262_144 ? 'echo' : $payload];
            $offset = $at + $length;
         }

         return [$Frames, $end, $total];
      };
      /** One leg: echo 256 KiB, send the command, then one late frame, then read. */
      $Leg = static function (int $port, string $command) use ($Connect, $Collect, $Frame): null|array {
         $Client = $Connect($port);
         if ($Client === false) {
            return null;
         }
         fwrite($Client, $Frame(0x2, str_repeat('E', 262_144)));
         usleep(150_000);
         fwrite($Client, $Frame(0x1, $command));
         usleep(300_000);
         @fwrite($Client, $Frame(0x1, 'late'));
         usleep(300_000);
         $Result = $Collect($Client);
         fclose($Client);

         return $Result;
      };
      /**
       * The notes the server left so far.
       *
       * @return array<int,array<string,mixed>>
       */
      $Notes = static function () use ($notes): array {
         $Records = [];
         foreach ((array) @file($notes, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $Record = json_decode((string) $line, true);
            if (is_array($Record)) {
               $Records[] = $Record;
            }
         }

         return $Records;
      };

      $Environment = (array) getenv();
      $Environment['CLOSING_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      $Environment['CLOSING_PORT'] = (string) $port;
      $Environment['CLOSING_NOTES'] = $notes;

      $Observed = [];
      $Legs = ['quit' => null, 'twice' => null];
      $master = 0;
      $Pipes = [];
      $Process = null;
      $clean = false;
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $Script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         foreach ($Pipes as $Pipe) {
            stream_set_blocking($Pipe, false);
         }

         // @ Wait for the worker, then for its listener
         $worker = 0;
         $deadline = hrtime(true) + 10_000_000_000;
         while ($worker === 0 && hrtime(true) < $deadline) {
            usleep(20_000);
            foreach ($Pipes as $Pipe) {
               stream_get_contents($Pipe);
            }
            foreach ($Notes() as $Note) {
               $worker = (int) ($Note['boot'] ?? $worker);
            }
         }
         $Observed['the worker booted'] = $worker > 0;
         $listening = false;
         while ($worker > 0 && $listening === false && hrtime(true) < $deadline) {
            usleep(50_000);
            $Probe = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.5);
            if ($Probe !== false) {
               fclose($Probe);
               $listening = true;
            }
         }
         $Observed['the server listens'] = $listening;

         // @ The legs
         if ($listening) {
            $Legs['quit'] = $Leg($port, 'quit');
            $Legs['twice'] = $Leg($port, 'twice');
         }
         $Observed['the worker went on'] = $worker > 0 && posix_kill($worker, 0);

         // @ A fast stop ends the master and its worker
         if ($master > 0) {
            posix_kill($master, SIGTERM);
         }
         $deadline = hrtime(true) + 8_000_000_000;
         while (is_resource($Process) && proc_get_status($Process)['running'] && hrtime(true) < $deadline) {
            usleep(20_000);
         }
      }
      finally {
         // ! The whole session group; never PID 0/-1 (this runner's group).
         if ($master > 0) {
            posix_kill(-$master, SIGKILL);
         }
         foreach ($Pipes as $Pipe) {
            @fclose($Pipe);
         }
         if (is_resource($Process)) {
            proc_close($Process);
         }
         $cleanup = hrtime(true) + 1_000_000_000;
         while ($master > 0 && posix_kill(-$master, 0) && hrtime(true) < $cleanup) {
            usleep(10_000);
         }
         $clean = $master > 0 && posix_kill(-$master, 0) === false;
         foreach ((array) @scandir(BOOTGLY_STORAGE_DIR . 'pids') as $file) {
            if (str_starts_with((string) $file, 'ClosingSession') && str_contains((string) $file, ".{$port}.")) {
               @unlink(BOOTGLY_STORAGE_DIR . "pids/{$file}");
            }
         }
         @unlink($notes);
      }
      $Observed['group clean'] = $clean;

      yield new Assertion(description: 'the server booted, served both legs and stopped clean')
         ->expect($Observed, Op::Identical, [
            'the worker booted' => true,
            'the server listens' => true,
            'the worker went on' => true,
            'group clean' => true,
         ])
         ->assert();

      yield new Assertion(description: 'close(): the 256 KiB echo and the Close reach a peer that sent after it, then EOF')
         ->expect($Legs['quit'], Op::Identical, [
            [[0x2, 'echo'], [0x8, '4000 bye']],
            'eof',
            262_144 + 10 + 7,
         ])
         ->assert();

      yield new Assertion(description: 'close() twice, send() and a reply: one Close, nothing after it, then EOF')
         ->expect($Legs['twice'], Op::Identical, [
            [[0x2, 'echo'], [0x8, '4000 bye']],
            'eof',
            262_144 + 10 + 7,
         ])
         ->assert();
   })
);
