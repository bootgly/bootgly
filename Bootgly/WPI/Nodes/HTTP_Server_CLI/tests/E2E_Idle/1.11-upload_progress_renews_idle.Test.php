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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client as H2Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Idle\Routes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * TCP-91 live E2E against `E2E_Idle` (`connectionIdleTimeout: 2`):
 * - Tick 0 installs all body decoders with headers + small initial bytes (H2:
 *   PREFACE + SETTINGS + HEADERS with 0 DATA bytes), then ticks 1..7 pace
 *   `7 × 4,096 B` (`28,672 B < 32,768 B` `$replenish`, zero `WINDOW_UPDATE`)
 *   at `0.60 s` intervals (`~4.20 s` total, past `connectionIdleTimeout: 2`).
 * - Active HTTP/1.1 Content-Length, chunked, multipart, and HTTP/2 `h2c`
 *   uploads all complete with `200 OK` and exact byte counts.
 * - Controls: a silent idle connection and a low-rate `< 4 KiB` drip (256 B
 *   per interval) are still reaped at `connectionIdleTimeout`.
 */
$Probe = new class {
   /** @var array<string,mixed> */
   public array $cl = [];
   /** @var array<string,mixed> */
   public array $chunked = [];
   /** @var array<string,mixed> */
   public array $multipart = [];
   public int $h2Status = 0;
   /** @var array<string,mixed> */
   public array $h2Body = [];
   public int $h2WindowUpdates = 0;
   public float $elapsed = 0.0;
   public null|float $silentReaped = null;
   public null|float $dripReaped = null;
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $initSize = 64;
      $chunks = 7;
      $chunkSize = 4_096;
      $totalBytes = $chunks * $chunkSize; // 28,672 B (< 32,768 B HTTP/2 $replenish)
      $http1Bytes = $initSize + $totalBytes; // 28,736 B (64 B initial body + 7 × 4,096 B)
      $interval = 0.60; // 7 intervals (ticks 0..7) = 4.20 s (>= 405 ms worst-case H2 slack against 2 s idle)

      $CL = null;
      $Chunked = null;
      $Multipart = null;
      $H2 = null;
      $Silent = null;
      $Drip = null;
      $h2Closed = false;

      // ! Nonblocking write helper that finishes a single small chunk without dropping bytes
      $WriteAll = static function ($Socket, string $data): bool {
         $len = strlen($data);
         $sent = 0;
         $deadline = microtime(true) + 2.0;

         while ($sent < $len && microtime(true) < $deadline) {
            $written = @fwrite($Socket, $sent === 0 ? $data : substr($data, $sent));
            if ($written === false) {
               return false;
            }
            if ($written > 0) {
               $sent += $written;
               continue;
            }

            $read = null;
            $write = [$Socket];
            $except = null;
            @stream_select($read, $write, $except, 0, 20_000);
         }

         return $sent === $len;
      };

      // ! Read one complete HTTP/1.1 response from an already-sent request socket
      $ReadHTTP1 = static function ($Socket, float $timeout): array {
         $wire = '';
         $head = '';
         $body = '';
         $eof = false;
         $deadline = microtime(true) + $timeout;

         while (microtime(true) < $deadline) {
            $read = [$Socket];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 50_000) === 1) {
               $chunk = @fread($Socket, 65536);
               if ($chunk === false || $chunk === '') {
                  $eof = true;
                  break;
               }
               $wire .= $chunk;
            }

            $sep = strpos($wire, "\r\n\r\n");
            if ($sep === false) {
               continue;
            }
            $head = substr($wire, 0, $sep);
            $body = substr($wire, $sep + 4);
            $matches = [];
            if (preg_match('/\r\nContent-Length:[ \t]*(\d+)/i', $head, $matches) !== 1) {
               break;
            }
            $length = (int) $matches[1];
            if (strlen($body) >= $length) {
               $body = substr($body, 0, $length);
               break;
            }
         }

         $matches = [];
         $code = preg_match('#^HTTP/\d(?:\.\d)? (\d{3})#', $head, $matches) === 1
            ? (int) $matches[1]
            : 0;
         $decoded = json_decode($body, true);

         return [
            'code' => $code,
            'json' => is_array($decoded) ? $decoded : [],
            'eof' => $eof,
         ];
      };

      try {
         // @ Open all 4 active uploads + 2 idle controls concurrently against the live worker
         $CL = Client::open($hostPort);
         $Chunked = Client::open($hostPort);
         $Multipart = Client::open($hostPort);
         $H2 = new H2Client("tcp://{$hostPort}");
         $Silent = Client::open($hostPort);
         $Drip = Client::open($hostPort);

         $started = microtime(true);

         $boundary = 'BOOTGLY_TCP91_E2E';
         $mpPrefix = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"note\"\r\n\r\n"
            . "tcp91\r\n"
            . "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"upload\"; filename=\"stream.bin\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n";
         $mpSuffix = "\r\n--{$boundary}--\r\n";
         $mpLength = strlen($mpPrefix) + $totalBytes + strlen($mpSuffix);

         $clHead = "POST /idle/upload HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "X-Bootgly-Test: {$testIndex}\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Content-Length: {$http1Bytes}\r\n\r\n";
         $chkHead = "POST /idle/upload HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "X-Bootgly-Test: {$testIndex}\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Transfer-Encoding: chunked\r\n\r\n";
         $mpHead = "POST /idle/upload HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "X-Bootgly-Test: {$testIndex}\r\n"
            . "Content-Type: multipart/form-data; boundary={$boundary}\r\n"
            . "Content-Length: {$mpLength}\r\n\r\n{$mpPrefix}";
         $dripHead = "POST /idle/upload HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "X-Bootgly-Test: {$testIndex}\r\n"
            . "Content-Type: application/octet-stream\r\n"
            . "Content-Length: {$http1Bytes}\r\n\r\n";
         $h2Headers = Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS,
            1,
            HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/idle/upload'],
               [':authority', 'localhost'],
               ['x-bootgly-test', (string) $testIndex],
               ['content-type', 'application/octet-stream'],
               ['content-length', (string) $totalBytes],
            ])
         );

         $clInit = str_repeat('a', $initSize);
         $chkInit = "40\r\n" . str_repeat('c', $initSize) . "\r\n";
         $clChunk = str_repeat('A', $chunkSize);
         $chkChunk = "1000\r\n" . str_repeat('C', $chunkSize) . "\r\n";
         $mpChunk = str_repeat('M', $chunkSize);
         $h2Chunk = str_repeat('H', $chunkSize);
         $dripChunk = str_repeat('d', 256);

         // @ Drain control frames arriving on H2 during upload ticks, stopping at any HEADERS/DATA response frame
         $DrainH2Control = static function () use ($H2, $Probe): void {
            while (strlen($H2->buffer) >= 9) {
               $word = (ord($H2->buffer[0]) << 24)
                  | (ord($H2->buffer[1]) << 16)
                  | (ord($H2->buffer[2]) << 8)
                  | ord($H2->buffer[3]);
               $length = $word >> 8;
               $type = $word & 0xff;
               if (strlen($H2->buffer) < 9 + $length) {
                  break;
               }
               if ($type === HTTP2::FRAME_HEADERS || $type === HTTP2::FRAME_DATA) {
                  break;
               }
               if ($type === HTTP2::FRAME_WINDOW_UPDATE) {
                  $Probe->h2WindowUpdates++;
               }
               $H2->buffer = substr($H2->buffer, 9 + $length);
            }
         };

         // @@ Tick 0 installs decoders (headers + small initial bytes; H2 sends 0 DATA); ticks 1..7 stream 7 × 4 KiB
         for ($tick = 0; $tick <= $chunks; $tick++) {
            $last = ($tick === $chunks);

            if ($tick === 0) {
               $WriteAll($CL, $clHead . $clInit);
               $WriteAll($Chunked, $chkHead . $chkInit);
               $WriteAll($Multipart, $mpHead);
               if (
                  $WriteAll(
                     $H2->Socket,
                     HTTP2::PREFACE
                     . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
                     . $h2Headers
                  ) === false
               ) {
                  $h2Closed = true;
               }
               $WriteAll($Drip, $dripHead . $dripChunk);
            }
            else {
               $WriteAll($CL, $clChunk);
               $WriteAll($Chunked, $last ? "{$chkChunk}0\r\n\r\n" : $chkChunk);
               $WriteAll($Multipart, $last ? "{$mpChunk}{$mpSuffix}" : $mpChunk);
               if ($h2Closed === false) {
                  if (
                     $WriteAll(
                        $H2->Socket,
                        Frame::pack(HTTP2::FRAME_DATA, $last ? HTTP2::FLAG_END_STREAM : 0, 1, $h2Chunk)
                     ) === false
                  ) {
                     $h2Closed = true;
                  }
               }
               if ($Probe->dripReaped === null && is_resource($Drip)) {
                  if ($WriteAll($Drip, $dripChunk) === false) {
                     $Probe->dripReaped = microtime(true) - $started;
                     Client::close($Drip);
                     $Drip = null;
                  }
               }
            }

            if ($last) {
               break;
            }

            // @ Wait until next tick while actively polling controls & draining server H2 SETTINGS/ACK
            $nextTick = $started + (($tick + 1) * $interval);
            while (microtime(true) < $nextTick) {
               $read = [];
               if ($h2Closed === false && is_resource($H2->Socket)) {
                  $read[] = $H2->Socket;
               }
               if ($Probe->silentReaped === null && is_resource($Silent)) {
                  $read[] = $Silent;
               }
               if ($Probe->dripReaped === null && is_resource($Drip)) {
                  $read[] = $Drip;
               }
               $rem = $nextTick - microtime(true);
               if ($rem <= 0.0) {
                  break;
               }
               $waitUs = min(50_000, max(1_000, (int) ($rem * 1_000_000)));
               if ($read === []) {
                  usleep($waitUs);
                  continue;
               }
               $write = null;
               $except = null;
               $ready = @stream_select($read, $write, $except, 0, $waitUs);
               if ($ready === false || $ready === 0) {
                  continue;
               }

               foreach ($read as $Sock) {
                  if ($Sock === $H2->Socket) {
                     $bytes = @fread($H2->Socket, 65536);
                     if ($bytes === false || $bytes === '') {
                        $h2Closed = true;
                     }
                     else {
                        $H2->buffer .= $bytes;
                        $DrainH2Control();
                     }
                     continue;
                  }
                  if ($Sock === $Silent) {
                     $bytes = @fread($Silent, 4096);
                     if ($bytes === false || $bytes === '') {
                        $Probe->silentReaped = microtime(true) - $started;
                        Client::close($Silent);
                        $Silent = null;
                     }
                     continue;
                  }
                  if ($Sock === $Drip) {
                     $bytes = @fread($Drip, 4096);
                     if ($bytes === false || $bytes === '') {
                        $Probe->dripReaped = microtime(true) - $started;
                        Client::close($Drip);
                        $Drip = null;
                     }
                  }
               }
            }
         }

         $Probe->elapsed = microtime(true) - $started;

         // @ Collect responses for all 4 completed uploads
         $Probe->cl = $ReadHTTP1($CL, 3.0);
         $Probe->chunked = $ReadHTTP1($Chunked, 3.0);
         $Probe->multipart = $ReadHTTP1($Multipart, 3.0);

         // @ Read HTTP/2 HEADERS + DATA frames (counting any late WINDOW_UPDATE)
         $h2HeadersFrame = null;
         $h2Payload = '';
         $h2Deadline = microtime(true) + 3.0;
         while (microtime(true) < $h2Deadline) {
            $Frame = $H2->frame($h2Deadline - microtime(true));
            if ($Frame === null) {
               break;
            }
            if ($Frame['type'] === HTTP2::FRAME_WINDOW_UPDATE) {
               $Probe->h2WindowUpdates++;
               continue;
            }
            if ($Frame['type'] === HTTP2::FRAME_HEADERS && $Frame['stream'] === 1) {
               $h2HeadersFrame = $Frame;
               if (($Frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  break;
               }
               continue;
            }
            if ($Frame['type'] === HTTP2::FRAME_DATA && $Frame['stream'] === 1) {
               $h2Payload .= $Frame['payload'];
               if (($Frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
                  break;
               }
            }
         }
         if ($h2HeadersFrame !== null) {
            $map = [];
            foreach (((new HPACK)->decode($h2HeadersFrame['payload'], PHP_INT_MAX) ?? []) as $key => $pair) {
               if (is_array($pair) && count($pair) === 2) {
                  $map[$pair[0]] = $pair[1];
               }
               else {
                  $map[$key] = $pair;
               }
            }
            $Probe->h2Status = (int) ($map[':status'] ?? 0);
         }
         $h2Decoded = json_decode($h2Payload, true);
         $Probe->h2Body = is_array($h2Decoded) ? $h2Decoded : [];

         // @ Final safety check if a control lingered slightly past tick 6
         if ($Probe->silentReaped === null && is_resource($Silent)) {
            $extra = Client::wait($Silent, 0.5);
            if ($extra !== null) {
               $Probe->silentReaped = microtime(true) - $started;
            }
         }
         if ($Probe->dripReaped === null && is_resource($Drip)) {
            $extra = Client::wait($Drip, 0.5);
            if ($extra !== null) {
               $Probe->dripReaped = microtime(true) - $started;
            }
         }
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $Probe->error = "{$class}: {$Throwable->getMessage()}";
      }
      finally {
         if (is_resource($CL)) {
            Client::close($CL);
         }
         if (is_resource($Chunked)) {
            Client::close($Chunked);
         }
         if (is_resource($Multipart)) {
            Client::close($Multipart);
         }
         if ($H2 instanceof H2Client) {
            $H2->close();
         }
         if (is_resource($Silent)) {
            Client::close($Silent);
         }
         if (is_resource($Drip)) {
            Client::close($Drip);
         }
      }

      return "GET /idle/ping HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },

   response: static function (Request $Request, Response $Response, Router $Router): Generator {
      yield $Router->route('/idle/upload', static function (Request $Request, Response $Response) {
         $fileBytes = 0;
         $fileError = -1;
         $file = $Request->files['upload'] ?? null;
         if (is_array($file)) {
            $fileBytes = is_int($file['size'] ?? null) ? $file['size'] : 0;
            $fileError = is_int($file['error'] ?? null) ? $file['error'] : -1;
         }

         return $Response->JSON->send([
            'protocol' => $Request->protocol,
            'raw' => strlen($Request->Body->raw),
            'field' => is_string($Request->fields['note'] ?? null) ? strlen($Request->fields['note']) : 0,
            'file' => $fileBytes,
            'file_error' => $fileError,
         ]);
      }, POST);

      yield from Routes::mount($Router);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $expectedBytes = 28_672;
      $expectedHttp1Bytes = 28_736;
      $evidence = json_encode([
         'error' => $Probe->error,
         'elapsed' => $Probe->elapsed,
         'cl' => $Probe->cl,
         'chunked' => $Probe->chunked,
         'multipart' => $Probe->multipart,
         'h2_status' => $Probe->h2Status,
         'h2_body' => $Probe->h2Body,
         'h2_window_updates' => $Probe->h2WindowUpdates,
         'silent_reaped' => $Probe->silentReaped,
         'drip_reaped' => $Probe->dripReaped,
      ]);

      yield new Assertion(
         description: 'Active HTTP/1.1 Content-Length upload streaming >= 4 KiB past connectionIdleTimeout completes with 200 and exact bytes',
         fallback: "HTTP/1.1 CL upload failed or was reaped: {$evidence}"
      )
         ->expect([
            $Probe->error,
            $Probe->cl['code'] ?? 0,
            $Probe->cl['json']['protocol'] ?? '',
            $Probe->cl['json']['raw'] ?? -1,
         ])
         ->to->be(['', 200, 'HTTP/1.1', $expectedHttp1Bytes])
         ->assert();

      yield new Assertion(
         description: 'Active HTTP/1.1 chunked upload streaming >= 4 KiB past connectionIdleTimeout completes with 200 and exact bytes',
         fallback: "HTTP/1.1 chunked upload failed or was reaped: {$evidence}"
      )
         ->expect([
            $Probe->chunked['code'] ?? 0,
            $Probe->chunked['json']['protocol'] ?? '',
            $Probe->chunked['json']['raw'] ?? -1,
         ])
         ->to->be([200, 'HTTP/1.1', $expectedHttp1Bytes])
         ->assert();

      yield new Assertion(
         description: 'Active HTTP/1.1 multipart upload streaming >= 4 KiB past connectionIdleTimeout completes with 200 and exact field/file bytes',
         fallback: "HTTP/1.1 multipart upload failed or was reaped: {$evidence}"
      )
         ->expect([
            $Probe->multipart['code'] ?? 0,
            $Probe->multipart['json']['protocol'] ?? '',
            $Probe->multipart['json']['field'] ?? -1,
            $Probe->multipart['json']['file'] ?? -1,
            $Probe->multipart['json']['file_error'] ?? -1,
         ])
         ->to->be([200, 'HTTP/1.1', 5, $expectedBytes, 0])
         ->assert();

      yield new Assertion(
         description: 'Active HTTP/2 h2c DATA upload (< 32 KiB replenish, zero WINDOW_UPDATE) streaming >= 4 KiB past connectionIdleTimeout completes with 200 and exact bytes',
         fallback: "HTTP/2 h2c DATA upload failed or was reaped: {$evidence}"
      )
         ->expect([
            $Probe->h2Status,
            $Probe->h2Body['protocol'] ?? '',
            $Probe->h2Body['raw'] ?? -1,
            $Probe->h2WindowUpdates,
         ])
         ->to->be([200, 'HTTP/2', $expectedBytes, 0])
         ->assert();

      yield new Assertion(
         description: 'All active uploads actually streamed past the 2 s connectionIdleTimeout window',
         fallback: "Upload stream finished too quickly to cross the idle reaper: {$evidence}"
      )
         ->expect($Probe->elapsed)
         ->to->delimit(3.9, 8.5)
         ->assert();

      yield new Assertion(
         description: 'Control: a silent idle connection on the same worker is still reaped at connectionIdleTimeout',
         fallback: "Silent idle connection was not reaped within the expected window: {$evidence}"
      )
         ->expect($Probe->silentReaped ?? -1.0)
         ->to->delimit(0.9, 4.5)
         ->assert();

      yield new Assertion(
         description: 'Control: a low-rate < 4 KiB HTTP/1.1 drip (256 B/tick) is still reaped at connectionIdleTimeout',
         fallback: "Low-rate < 4 KiB drip was not reaped within the expected window: {$evidence}"
      )
         ->expect($Probe->dripReaped ?? -1.0)
         ->to->delimit(0.9, 4.5)
         ->assert();
   })
);
