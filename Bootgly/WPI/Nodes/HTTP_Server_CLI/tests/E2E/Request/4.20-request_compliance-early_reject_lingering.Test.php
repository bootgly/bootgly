<?php

use Bootgly\ACI\Events\Timers;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


// Regression (TCP-70): a rejection decided from the request head (here an
// empty multipart `boundary`, 400) reaches a client that is still sending
// its body. The server used to close at once: the late body bytes met a
// closed socket, the kernel answered with RST, and the RST destroyed the
// unread 400 in the client's buffer. A lingering close (RFC 9112 §9.6) shuts
// the write side and discards the late bytes, so the client reads the status
// and then EOF at once, and it is bounded: a peer that neither finishes nor
// closes is dropped after the lingering deadline, and a peer that closes
// first leaves no deadline timer behind on the loop.

$statuses = [];
$probes = [];

return new Test(
   description: 'It should deliver an early rejection to a client still sending its body',

   request: function (string $hostPort, int $testIndex = 0) use (&$statuses, &$probes): string {
      $statuses = [];
      $probes = [];
      $body = str_repeat('x', 65536);

      // @@ Head first, body later — as a client writing its whole upload does
      for ($i = 0; $i < 3; $i++) {
         $Socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
         if ($Socket === false) {
            $statuses[] = "<connect: {$errstr}>";
            continue;
         }
         stream_set_timeout($Socket, 3);

         @fwrite($Socket,
            "POST /tcp70 HTTP/1.1\r\n" .
            "Host: localhost\r\n" .
            "Content-Type: multipart/form-data; boundary=\r\n" .
            "Content-Length: 65536\r\n" .
            "\r\n"
         );
         // ! A real client aborts when a body write fails (EPIPE/ECONNRESET),
         //   before it reads anything: every write must be accepted.
         $written = 0;
         usleep(100_000);
         $written += (int) @fwrite($Socket, substr($body, 0, 32768));
         usleep(200_000);
         $written += (int) @fwrite($Socket, substr($body, 32768));
         usleep(200_000);
         $written += (int) @fwrite($Socket, substr($body, 0, 1024));
         usleep(100_000);

         $line = @fgets($Socket);
         $status = is_string($line) ? rtrim($line) : '<reset>';
         $statuses[] = $written === 66560 ? $status : "<write failed after {$written} bytes> {$status}";
         @fclose($Socket);
      }

      // @ The peers above closed first: their lingering deadline timers are gone
      usleep(100_000);
      $Socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
      if ($Socket !== false) {
         stream_set_timeout($Socket, 3);
         @fwrite($Socket, "GET /tcp70-timers HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n\r\n");
         $response = (string) stream_get_contents($Socket);
         $probes['timers'] = explode("\r\n\r\n", $response, 2)[1] ?? '<no body>';
         @fclose($Socket);
      }

      // @ The write side is shut with the status: EOF follows it at once
      $Socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
      if ($Socket !== false) {
         stream_set_timeout($Socket, 3);
         @fwrite($Socket,
            "POST /tcp70 HTTP/1.1\r\nHost: localhost\r\n" .
            "Content-Type: multipart/form-data; boundary=\r\nContent-Length: 65536\r\n\r\n"
         );
         $started = microtime(true);
         $response = '';
         while (! feof($Socket)) {
            $read = @fread($Socket, 8192);
            if ($read === false || ($read === '' && stream_get_meta_data($Socket)['timed_out'])) {
               break;
            }
            $response .= $read;
         }
         $probes['eof'] = [str_starts_with($response, 'HTTP/1.1 400'), feof($Socket), microtime(true) - $started < 1.0];

         // @ ...and a peer that keeps the connection open is dropped by the deadline
         usleep(2_600_000);
         $writes = 0;
         for ($i = 0; $i < 20; $i++) {
            if (@fwrite($Socket, str_repeat('y', 1024)) === false) {
               break;
            }
            $writes++;
            usleep(20_000);
         }
         $probes['deadline'] = $writes < 20;
         @fclose($Socket);
      }

      return "GET /tcp70 HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: function (Request $Request, Response $Response): Response {
      // ? The lingering deadline timers still pending on this worker's loop
      if ($Request->URI === '/tcp70-timers') {
         $Loop = HTTP_Server_CLI::$Event;
         $Linger = new ReflectionMethod(Packages::class, 'linger');
         $pending = 0;
         if ($Loop instanceof Poll) {
            $Store = new ReflectionProperty(Poll::class, 'Timers')->getValue($Loop);
            $Timers = new ReflectionProperty(Timers::class, 'MonotonicTimers')->getValue($Store);
         }
         else if ($Loop instanceof Select) {
            $Timers = new ReflectionProperty(Select::class, 'MonotonicTimers')->getValue($Loop);
         }
         else {
            $Timers = [];
         }
         foreach ($Timers as $Timer) {
            $Callback = new ReflectionFunction($Timer['Callback']);
            if (
               $Callback->getFileName() === $Linger->getFileName()
               && $Callback->getStartLine() >= $Linger->getStartLine()
               && $Callback->getEndLine() <= $Linger->getEndLine()
            ) {
               $pending++;
            }
         }

         return $Response(body: $Loop instanceof Select || $Loop instanceof Poll ? (string) $pending : '<no Select or Poll loop>');
      }

      return $Response(body: 'probe done');
   },

   test: function ($response) use (&$statuses, &$probes) {
      foreach ($statuses as $status) {
         if ($status !== 'HTTP/1.1 400 Bad Request') {
            return 'An early 400 was lost to a reset — observed: ' . json_encode($statuses);
         }
      }
      if (count($statuses) !== 3) return 'Probe did not run: ' . json_encode($statuses);
      if (($probes['timers'] ?? null) !== '0') {
         return 'A peer that closed should leave no lingering timer: ' . json_encode($probes);
      }
      if (($probes['eof'] ?? null) !== [true, true, true]) {
         return 'The status should be followed by EOF at once [status, EOF, < 1 s]: ' . json_encode($probes);
      }
      if (($probes['deadline'] ?? null) !== true) {
         return 'A lingering peer should be dropped after the deadline: ' . json_encode($probes);
      }
      if (! str_contains($response, 'probe done')) return 'Main exchange failed: ' . json_encode($response);

      return true;
   }
);
