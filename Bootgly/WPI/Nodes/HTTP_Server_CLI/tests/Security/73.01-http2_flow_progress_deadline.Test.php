<?php

use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Security PoC — a flow-stalled HTTP/2 response must be bounded by TIME, not
 * only by the aggregate volume budget.
 *
 * A peer that advertises a zero window and then withholds WINDOW_UPDATE parks
 * a whole response body in worker memory. The aggregate budget caps how MUCH
 * can be parked; nothing capped how LONG. The transport idle reaper does not
 * help, because the peer can keep the connection "active" by eliciting writes —
 * periodic PINGs, whose ACKs refresh write activity — so a sub-budget backlog
 * could be held indefinitely.
 *
 * The attack advertises a zero window, requests a body, then PINGs steadily
 * without ever granting credit. The stream must be reset once its
 * flow-control clock stops advancing.
 *
 * The parking route lowers `maxWriteWallTime` inside the worker so the case
 * runs in seconds instead of the 30s default, and the HTTP/1 harness route —
 * which runs after the h2 legs — restores it, so no later case inherits a
 * shortened write deadline.
 */
$probe = [
   'error' => '',
   'calm' => 0,
   'frames' => 0,
   'pings' => 0,
   // ! H-HSC-22 attack leg: a <= 4 KiB file trickled 1 byte per tick MUST be
   //   reset once progress falls below the 16 KiB write-progress quantum.
   'trickle_calm' => 0,
   'trickle_bytes' => 0,
   'trickle_ticks' => 0,
   // ! Progressing-file control: a transfer draining >= 16 KiB per tick must
   //   never be reset by the same deadline.
   'file_reset' => 0,
   'file_bytes' => 0,
   'file_ticks' => 0,
];

return new Test(
   description: 'a flow-stalled HTTP/2 stream must be reset once progress stops',

   request: static function (string $hostPort, int $testIndex) use (&$probe): string {
      try {
         $socket = @stream_socket_client(
            "tcp://{$hostPort}", $errorNumber, $errorMessage, timeout: 5
         );
         if (! is_resource($socket)) {
            throw new RuntimeException("connect failed: {$errorNumber} {$errorMessage}");
         }

         stream_set_blocking($socket, true);
         stream_set_timeout($socket, 2);

         // @ h2c prior knowledge with a ZERO initial send window.
         @fwrite(
            $socket,
            "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"
            . Frame::pack(
               HTTP2::FRAME_SETTINGS, 0, 0,
               pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 0)
            )
            . Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               1,
               HPACK::encode([
                  [':method', 'GET'],
                  [':scheme', 'http'],
                  [':path', '/m6-park'],
                  [':authority', 'localhost'],
                  ['x-bootgly-test', (string) $testIndex],
               ])
            )
         );

         // @ Keep the connection "active" without ever granting credit — this
         //   is what defers the transport idle reaper.
         $wire = '';
         $deadline = microtime(true) + 8.0;
         while (microtime(true) < $deadline) {
            @fwrite($socket, Frame::pack(HTTP2::FRAME_PING, 0, 0, 'M6PINGxx'));
            $probe['pings']++;

            $chunk = @fread($socket, 65535);
            if ($chunk !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            else if (@feof($socket)) {
               break;
            }

            if (str_contains($wire, 'M6-RESET-SEEN')) {
               break;
            }
            usleep(300000);
         }
         @fclose($socket);

         // @ Walk frames for RST_STREAM(ENHANCE_YOUR_CALM).
         $offset = 0;
         $length = strlen($wire);
         while ($offset + 9 <= $length) {
            $header = substr($wire, $offset, 9);
            $size = (ord($header[0]) << 16) | (ord($header[1]) << 8) | ord($header[2]);
            $type = ord($header[3]);
            if ($size > 0x1000000 || $offset + 9 + $size > $length) {
               break;
            }

            $probe['frames']++;
            if ($type === HTTP2::FRAME_RST_STREAM && $size >= 4) {
               /** @var array{1:int} $parts */
               $parts = unpack('N', substr($wire, $offset + 9, 4));
               if ($parts[1] === Errors::EnhanceYourCalm->value) {
                  $probe['calm']++;
               }
            }

            $offset += 9 + $size;
         }

         // ---

         // @ H-HSC-22 attack leg — a <= 4 KiB file trickled 1 byte per tick.
         //   The file branch enforces the same 16 KiB per-stream quantum as raw
         //   backlog and pad segments, so 1-byte WINDOW_UPDATE trickles cannot
         //   indefinitely refresh `$Stream->drained` past `maxWriteWallTime`.
         $socket = @stream_socket_client(
            "tcp://{$hostPort}", $errorNumber, $errorMessage, timeout: 5
         );
         if (! is_resource($socket)) {
            throw new RuntimeException("trickle-leg connect failed: {$errorNumber} {$errorMessage}");
         }

         stream_set_blocking($socket, true);
         stream_set_timeout($socket, 2);

         @fwrite(
            $socket,
            "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"
            . Frame::pack(
               HTTP2::FRAME_SETTINGS, 0, 0,
               pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 0)
            )
            . Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               1,
               HPACK::encode([
                  [':method', 'GET'],
                  [':scheme', 'http'],
                  [':path', '/m6-file-trickle'],
                  [':authority', 'localhost'],
                  ['x-bootgly-test', (string) $testIndex],
               ])
            )
         );

         $wire = '';
         for ($tick = 0; $tick < 8; $tick++) {
            @fwrite($socket, Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 1)));
            $probe['trickle_ticks']++;

            $chunk = @fread($socket, 65535);
            if ($chunk !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            else if (@feof($socket)) {
               break;
            }

            usleep(700000);
         }
         @fclose($socket);

         $offset = 0;
         $length = strlen($wire);
         while ($offset + 9 <= $length) {
            $header = substr($wire, $offset, 9);
            $size = (ord($header[0]) << 16) | (ord($header[1]) << 8) | ord($header[2]);
            $type = ord($header[3]);
            if ($size > 0x1000000 || $offset + 9 + $size > $length) {
               break;
            }

            if ($type === HTTP2::FRAME_DATA) {
               $probe['trickle_bytes'] += $size;
            }
            if ($type === HTTP2::FRAME_RST_STREAM && $size >= 4) {
               /** @var array{1:int} $parts */
               $parts = unpack('N', substr($wire, $offset + 9, 4));
               if ($parts[1] === Errors::EnhanceYourCalm->value) {
                  $probe['trickle_calm']++;
               }
            }

            $offset += 9 + $size;
         }

         // ---

         // @ Control leg — a FILE response draining >= 16 KiB per tick. The
         //   deadline must measure real flow progress, not the original park
         //   time: every >= 16 KiB quantum advances the clock, exactly as the
         //   raw-backlog and in-memory-pad branches do. Otherwise a
         //   demonstrably progressing transfer is reset mid-flight.
         $socket = @stream_socket_client(
            "tcp://{$hostPort}", $errorNumber, $errorMessage, timeout: 5
         );
         if (! is_resource($socket)) {
            throw new RuntimeException("file-leg connect failed: {$errorNumber} {$errorMessage}");
         }

         stream_set_blocking($socket, true);
         stream_set_timeout($socket, 2);

         @fwrite(
            $socket,
            "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"
            . Frame::pack(
               HTTP2::FRAME_SETTINGS, 0, 0,
               pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 0)
            )
            . Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               1,
               HPACK::encode([
                  [':method', 'GET'],
                  [':scheme', 'http'],
                  [':path', '/m6-file'],
                  [':authority', 'localhost'],
                  ['x-bootgly-test', (string) $testIndex],
               ])
            )
         );

         // @ 16 KiB of legitimate credit per tick (stream + connection window)
         //   every 1.6s under `maxWriteWallTime = 2` (output deadline 3.0s):
         //   - real 16 KiB quantum refreshes every 1.6s (floor delta <= 2s, never expires);
         //   - a 32 KiB / 64 KiB / never-refresh mutant waits >= 3.2s (> 3.0s) and is reset.
         //   Drain all available bytes on every tick (plus post-loop) so RST_STREAM
         //   and full 16 KiB DATA payloads are never left unread in the kernel buffer.
         $wire = '';
         $tickInterval = 1.6;
         stream_set_blocking($socket, false);
         for ($tick = 0; $tick < 8; $tick++) {
            $tickStart = microtime(true);
            @fwrite(
               $socket,
               Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 16_384))
               . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 16_384))
            );
            $probe['file_ticks']++;

            $tickDeadline = $tickStart + $tickInterval;
            while (microtime(true) < $tickDeadline) {
               $remaining = $tickDeadline - microtime(true);
               $sec = (int) $remaining;
               $usec = (int) (($remaining - $sec) * 1_000_000);
               $read = [$socket];
               $write = $except = null;
               $ready = @stream_select($read, $write, $except, max(0, $sec), max(0, $usec));
               if ($ready === false) {
                  break;
               }
               if ($ready === 0) {
                  continue;
               }
               while (($chunk = @fread($socket, 65535)) !== false && $chunk !== '') {
                  $wire .= $chunk;
               }
               if (@feof($socket)) {
                  break 2;
               }
            }
         }
         // @ Final non-blocking drain before closing so trailing frames/RST_STREAM are captured.
         $finalDeadline = microtime(true) + 0.25;
         while (microtime(true) < $finalDeadline) {
            $read = [$socket];
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, 0, 50_000);
            if ($ready === false || $ready === 0) {
               break;
            }
            while (($chunk = @fread($socket, 65535)) !== false && $chunk !== '') {
               $wire .= $chunk;
            }
            if (@feof($socket)) {
               break;
            }
         }
         @fclose($socket);

         $offset = 0;
         $length = strlen($wire);
         while ($offset + 9 <= $length) {
            $header = substr($wire, $offset, 9);
            $size = (ord($header[0]) << 16) | (ord($header[1]) << 8) | ord($header[2]);
            $type = ord($header[3]);
            if ($size > 0x1000000 || $offset + 9 + $size > $length) {
               break;
            }

            if ($type === HTTP2::FRAME_DATA) {
               $probe['file_bytes'] += $size;
            }
            if ($type === HTTP2::FRAME_RST_STREAM) {
               $probe['file_reset']++;
            }

            $offset += 9 + $size;
         }
      }
      catch (Throwable $Throwable) {
         $probe['error'] = $Throwable::class . ': ' . $Throwable->getMessage();
      }

      return "GET /m6-harness HTTP/1.1\r\n"
         . "X-Bootgly-Test: {$testIndex}\r\n"
         . "Host: localhost\r\nConnection: close\r\n\r\n";
   },

   response: static function (Request $Request, Response $Response, Router $Router) {
      // ! Captured per worker: the parking route shortens the write deadline,
      //   the harness route puts it back.
      static $original = null;

      yield $Router->route('/m6-park', static function (
         Request $Request,
         Response $Response
      ) use (&$original): Response {
         $original ??= TCP_Server_CLI::$maxWriteWallTime;
         TCP_Server_CLI::$maxWriteWallTime = 1;

         return $Response(body: str_repeat('M', 262144));
      }, GET);

      yield $Router->route('/m6-file-trickle', static function (
         Request $Request,
         Response $Response
      ) use (&$original): Response {
         $original ??= TCP_Server_CLI::$maxWriteWallTime;
         TCP_Server_CLI::$maxWriteWallTime = 2;

         // ! A <= 4 KiB file: 1-byte WINDOW_UPDATE ticks stay below the 16 KiB
         //   progress quantum, so the deadline sweep MUST reset the stream.
         return $Response->upload('statics/alphanumeric.txt');
      }, GET);

      yield $Router->route('/m6-file', static function (
         Request $Request,
         Response $Response
      ) use (&$original): Response {
         $original ??= TCP_Server_CLI::$maxWriteWallTime;
         // ! Two seconds, so a 700ms 16 KiB credit tick is unambiguously inside
         //   the window while three ticks without a clock advance are outside it.
         TCP_Server_CLI::$maxWriteWallTime = 2;

         // ! A 256 KiB file segment — 8 × 16 KiB ticks consume 128 KiB, so the
         //   transfer only ever progresses cleanly without completing.
         $large = BOOTGLY_PROJECT->path . 'statics/m6-file-quantum.bin';
         if (is_file($large) === false || filesize($large) !== 262_144) {
            file_put_contents($large, str_repeat('Q', 262_144));
         }

         return $Response->upload('statics/m6-file-quantum.bin');
      }, GET);

      yield $Router->route('/m6-harness', static function (
         Request $Request,
         Response $Response
      ) use (&$original): Response {
         if ($original !== null) {
            TCP_Server_CLI::$maxWriteWallTime = $original;
         }
         $large = BOOTGLY_PROJECT->path . 'statics/m6-file-quantum.bin';
         if (is_file($large)) {
            @unlink($large);
         }

         return $Response(body: 'HARNESS-OK');
      }, GET);

      yield $Router->route('/*', static function (Request $Request, Response $Response) {
         return $Response(code: 404, body: 'Not Found');
      });
   },

   test: static function (string $response) use (&$probe): bool|string {
      if (! str_contains($response, 'HARNESS-OK')) {
         return 'M6 harness request did not reach /m6-harness.';
      }
      if ($probe['error'] !== '') {
         return 'M6 fixture error: ' . $probe['error'];
      }

      // ? Control — the attack must actually have kept the connection busy,
      //   otherwise a reset (or its absence) says nothing about the deadline.
      if ($probe['pings'] < 3 || $probe['frames'] < 2) {
         return 'M6 control failed: the connection was not exercised ('
            . $probe['pings'] . ' pings, ' . $probe['frames'] . ' frames), so the result '
            . 'is not attributable to the flow-progress deadline.';
      }

      // ? H-HSC-22 — 1-byte WINDOW_UPDATE trickles on a <= 4 KiB file must NOT
      //   keep refreshing `$Stream->drained` past `maxWriteWallTime`.
      if ($probe['trickle_bytes'] < 1) {
         return 'M6 trickle control failed: the 1-byte trickle leg emitted '
            . $probe['trickle_bytes'] . ' DATA bytes over ' . $probe['trickle_ticks']
            . ' credit ticks.';
      }
      if ($probe['trickle_calm'] === 0) {
         return 'CONFIRMED H-HSC-22: a <= 4 KiB file trickled 1 byte per tick '
            . 'refreshed $Stream->drained indefinitely without reaching the '
            . '16 KiB write-progress quantum — no RST_STREAM(ENHANCE_YOUR_CALM).';
      }

      // ? Control — the progressing file leg must have actually moved >= 112 KiB
      //   (at least 7 × 16 KiB ticks), otherwise "it was not reset" proves nothing.
      if ($probe['file_bytes'] < 114_688) {
         return 'M6 file control failed: the progressing transfer emitted only '
            . $probe['file_bytes'] . ' DATA bytes over ' . $probe['file_ticks']
            . ' credit ticks, so the deadline was never exercised against real progress.';
      }

      if ($probe['file_reset'] > 0) {
         return 'CONFIRMED M6: a file transfer that WAS progressing at >= 16 KiB '
            . 'per tick was reset after emitting ' . $probe['file_bytes']
            . ' DATA bytes — successful >= 16 KiB file reads must advance the '
            . 'flow-progress clock.';
      }

      if ($probe['calm'] === 0) {
         return 'CONFIRMED M6: a flow-stalled stream held its parked response body while the '
            . 'peer kept the connection alive with ' . $probe['pings'] . ' PINGs and never '
            . 'granted credit — no RST_STREAM(ENHANCE_YOUR_CALM) in ' . $probe['frames']
            . ' frames. Retention was bounded by volume but never by time.';
      }

      return true;
   },
);
