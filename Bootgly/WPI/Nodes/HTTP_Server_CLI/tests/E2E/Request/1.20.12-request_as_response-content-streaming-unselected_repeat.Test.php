<?php

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


// Regression (DEC-7): a part name repeated by an unselected file part
// (`filename=""`, which owns no temp file) is not a conflict — the real
// upload keeps the name, before or after it. `[]` names still append every
// part, the unselected one included. The decoder used to refuse any repeated
// name with 400 Bad Request. A name with an inner `[]` (`rows[][doc]`) appends
// too, so a row without a file keeps its place; two real uploads under one
// plain name still conflict.

$conflict = '';

return new Test(
   description: 'It should keep the real upload when an unselected file part repeats its name',

   request: function (string $hostPort, int $testIndex = 0) use (&$conflict) {
      $boundary = 'X-STREAM-BOUNDARY-U';
      $part = static function (string $name, string $filename, string $content) use ($boundary): string {
         return
            "--{$boundary}\r\n" .
            "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\n" .
            "Content-Type: application/octet-stream\r\n" .
            "\r\n" .
            "{$content}\r\n";
      };
      $body =
         $part('first', '', '') .
         $part('first', 'a.bin', 'abcd') .
         $part('last', 'b.bin', 'efgh') .
         $part('last', '', '') .
         $part('pics[]', '', '') .
         $part('pics[]', 'c.bin', 'ijkl') .
         $part('rows[][doc]', '', '') .
         $part('rows[][doc]', 'd.bin', 'mnop') .
         "--{$boundary}--\r\n";
      $length = strlen($body);

      // @ Two real uploads under one plain name, beside an unselected one
      $twice = $part('twice', 'x.bin', 'x') . $part('twice', '', '') . $part('twice', 'y.bin', 'y') .
         "--{$boundary}--\r\n";
      $Socket = @stream_socket_client("tcp://{$hostPort}", $errno, $errstr, timeout: 5);
      $conflict = '<connect>';
      if ($Socket !== false) {
         stream_set_timeout($Socket, 3);
         @fwrite($Socket,
            "POST / HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nConnection: close\r\n" .
            "Content-Type: multipart/form-data; boundary={$boundary}\r\n" .
            'Content-Length: ' . strlen($twice) . "\r\n\r\n{$twice}"
         );
         $line = @fgets($Socket);
         $conflict = is_string($line) ? rtrim($line) : '<reset>';
         @fclose($Socket);
      }

      return
         "POST / HTTP/1.1\r\n" .
         "Host: lab.bootgly.com:8080\r\n" .
         "Content-Type: multipart/form-data; boundary={$boundary}\r\n" .
         "Content-Length: {$length}\r\n" .
         "\r\n" .
         $body;
   },
   response: function (Request $Request, Response $Response): Response {
      $files = $Request->files;
      $summary = static function (mixed $File): mixed {
         if (! is_array($File) || ! isSet($File['error'])) {
            return $File;
         }
         $tmp = (string) ($File['tmp_name'] ?? '');

         return [
            'name' => $File['name'] ?? null,
            'error' => $File['error'],
            'body' => $tmp !== '' && is_file($tmp) ? file_get_contents($tmp) : null,
         ];
      };
      $pics = is_array($files['pics'] ?? null) ? $files['pics'] : [];
      $rows = is_array($files['rows'] ?? null) ? $files['rows'] : [];

      return $Response->JSON->send([
         'first' => $summary($files['first'] ?? null),
         'last' => $summary($files['last'] ?? null),
         'pics' => array_map($summary, $pics),
         'rows' => array_map(
            static fn (mixed $Row): mixed => is_array($Row) ? $summary($Row['doc'] ?? null) : $Row,
            $rows
         ),
      ]);
   },

   test: function ($response) use (&$conflict) {
      if (! str_contains($response, '200 OK')) return 'Should have responded with 200 OK: ' . json_encode($response);

      $body = json_decode(explode("\r\n\r\n", $response, 2)[1] ?? '', true);
      if (! is_array($body)) return 'JSON decode failed: ' . json_encode($response);

      if ($body['first'] !== ['name' => 'a.bin', 'error' => 0, 'body' => 'abcd']) {
         return 'unselected-first name lost its upload: ' . json_encode($body);
      }
      if ($body['last'] !== ['name' => 'b.bin', 'error' => 0, 'body' => 'efgh']) {
         return 'unselected-last name lost its upload: ' . json_encode($body);
      }
      if ($body['pics'] !== [
         ['name' => '', 'error' => 4, 'body' => null],
         ['name' => 'c.bin', 'error' => 0, 'body' => 'ijkl'],
      ]) {
         return '`[]` parts should all append: ' . json_encode($body);
      }
      if ($body['rows'] !== [
         ['name' => '', 'error' => 4, 'body' => null],
         ['name' => 'd.bin', 'error' => 0, 'body' => 'mnop'],
      ]) {
         return 'an inner `[]` row without a file should keep its place: ' . json_encode($body);
      }
      if ($conflict !== 'HTTP/1.1 400 Bad Request') {
         return "two real uploads under one plain name should be refused 400, got {$conflict}";
      }

      return true;
   }
);
