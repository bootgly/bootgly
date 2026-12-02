<?php

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


// Regression (DEC-6): the edges of a chunked multipart body. A body whose
// parts do not parse is refused 400, as with `Content-Length`; a chunked
// request with an empty `boundary` is refused 400; a request pipelined right
// behind the terminal chunk is still answered; and a body with many parts is
// parsed one transport read at a time — handed over whole, every part copied
// the rest of it, and 900 parts before a 4 MB file held the worker for
// seconds.

$exchange = static function (string $hostPort, string $wire, float $seconds = 5.0, string $until = ''): string {
   $Socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
   if ($Socket === false) {
      return "<connect: {$errstr}>";
   }
   stream_set_timeout($Socket, (int) $seconds);
   @fwrite($Socket, $wire);
   $response = '';
   while (! feof($Socket)) {
      $read = @fread($Socket, 65536);
      if ($read === false || ($read === '' && stream_get_meta_data($Socket)['timed_out'])) {
         break;
      }
      $response .= $read;
      // ? The worker may keep the connection: stop at the awaited response
      if ($until !== '' && str_contains($response, $until)) {
         break;
      }
   }
   @fclose($Socket);

   return $response;
};
$chunk = static function (string $body, int $size): string {
   $wire = '';
   foreach (str_split($body, $size) as $piece) {
      $wire .= dechex(strlen($piece)) . "\r\n{$piece}\r\n";
   }

   return "{$wire}0\r\n\r\n";
};
$head = static function (string $boundary, int $testIndex, string $connection = 'close'): string {
   return
      "POST /dec6-edge HTTP/1.1\r\n" .
      "Host: localhost\r\n" .
      "X-Bootgly-Test: {$testIndex}\r\n" .
      "Content-Type: multipart/form-data; boundary={$boundary}\r\n" .
      "Transfer-Encoding: chunked\r\n" .
      "Connection: {$connection}\r\n" .
      "\r\n";
};
$probes = [];

return new Test(
   description: 'It should refuse, pipeline and scale chunked multipart bodies',

   request: function (string $hostPort, int $testIndex = 0) use ($exchange, $chunk, $head, &$probes): string {
      $probes = [];
      $boundary = 'X-EDGE-BOUNDARY';
      $file = "--{$boundary}\r\n" .
         "Content-Disposition: form-data; name=\"doc\"; filename=\"e.txt\"\r\n" .
         "\r\n" .
         "edge\r\n";

      // @ Parts with no terminal boundary
      $response = $exchange($hostPort, $head($boundary, $testIndex) . $chunk($file, 9));
      $probes['truncated'] = strtok($response, "\r\n");

      // @ An empty boundary
      $response = $exchange($hostPort, $head('', $testIndex) . $chunk($file, 9));
      $probes['empty_boundary'] = strtok($response, "\r\n");

      // @ A request pipelined behind the terminal chunk
      $response = $exchange(
         $hostPort,
         $head($boundary, $testIndex, 'keep-alive') . $chunk("{$file}--{$boundary}--\r\n", 9) .
         "GET /dec6-second HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n\r\n",
         until: 'second'
      );
      $probes['pipelined'] = [
         substr_count($response, "HTTP/1.1 200 OK\r\n"),
         str_contains($response, 'files=1'),
         str_contains($response, 'second'),
      ];

      // @ Many parts before a large file
      $body = str_repeat(
         "--{$boundary}\r\nContent-Disposition: form-data; name=\"a[]\"\r\n\r\nv\r\n",
         900
      ) .
         "--{$boundary}\r\n" .
         "Content-Disposition: form-data; name=\"doc\"; filename=\"big.bin\"\r\n" .
         "\r\n" .
         str_repeat('b', 4_000_000) . "\r\n" .
         "--{$boundary}--\r\n";
      $started = microtime(true);
      $response = $exchange($hostPort, $head($boundary, $testIndex) . $chunk($body, 1 << 20), 15.0, 'fields=');
      $probes['many_parts'] = [
         strtok($response, "\r\n"),
         str_contains($response, 'files=1 fields=900'),
         round(microtime(true) - $started, 2),
      ];

      return "GET /dec6-done HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: function (Request $Request, Response $Response): Response {
      if ($Request->URI === '/dec6-second') {
         return $Response(body: 'second');
      }
      $fields = $Request->fields;
      $count = is_array($fields['a'] ?? null) ? count($fields['a']) : 0;

      return $Response(body: 'files=' . count($Request->files) . " fields={$count}");
   },

   test: function ($response) use (&$probes) {
      if (($probes['truncated'] ?? null) !== 'HTTP/1.1 400 Bad Request') {
         return 'Unparsable chunked parts should be refused 400: ' . json_encode($probes);
      }
      if (($probes['empty_boundary'] ?? null) !== 'HTTP/1.1 400 Bad Request') {
         return 'A chunked empty boundary should be refused 400: ' . json_encode($probes);
      }
      if (($probes['pipelined'] ?? null) !== [2, true, true]) {
         return 'The request behind a chunked upload was lost [200s, upload, second]: ' . json_encode($probes);
      }
      [$status, $parsed, $seconds] = $probes['many_parts'] ?? [null, false, 0];
      if ($status !== 'HTTP/1.1 200 OK' || $parsed !== true) {
         return '900 parts and a 4 MB file should parse: ' . json_encode($probes);
      }
      if ($seconds > 1.5) {
         return "900 parts and a 4 MB file took {$seconds} s to parse: " . json_encode($probes);
      }
      if (! str_contains($response, 'files=0')) return 'Main exchange failed: ' . json_encode($response);

      return true;
   }
);
