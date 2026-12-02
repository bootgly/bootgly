<?php

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


// Regression (DEC-6): a `multipart/form-data` body sent with
// `Transfer-Encoding: chunked` reaches `$Request->files` and `$Request->fields`
// exactly as the same parts sent with `Content-Length` do. The chunked decoder
// used to de-chunk the parts into `Body->raw` and stop there, so the route saw
// no file and no field and the upload was silently lost.

return new Test(
   description: 'It should decode a chunked multipart body into files and fields',

   request: function () {
      $boundary = 'X-STREAM-BOUNDARY-C';
      $body =
         "--{$boundary}\r\n" .
         "Content-Disposition: form-data; name=\"doc\"; filename=\"chunked.txt\"\r\n" .
         "Content-Type: text/plain\r\n" .
         "\r\n" .
         "Chunked file content!\r\n" .
         "--{$boundary}\r\n" .
         "Content-Disposition: form-data; name=\"note\"\r\n" .
         "\r\n" .
         "hello\r\n" .
         "--{$boundary}--\r\n";

      yield
         "POST / HTTP/1.1\r\n" .
         "Host: lab.bootgly.com:8080\r\n" .
         "Content-Type: multipart/form-data; boundary={$boundary}\r\n" .
         "Transfer-Encoding: chunked\r\n" .
         "\r\n";

      // @ Chunks cut across part headers, data and boundaries
      foreach (str_split($body, 17) as $chunk) {
         yield dechex(strlen($chunk)) . "\r\n{$chunk}\r\n";
      }
      yield "0\r\n\r\n";
   },
   response: function (Request $Request, Response $Response): Response {
      $files = $Request->files;
      $doc = is_array($files['doc'] ?? null) ? $files['doc'] : [];
      $tmp = (string) ($doc['tmp_name'] ?? '');

      return $Response->JSON->send([
         'streaming' => $Request->Body->streaming,
         'doc_name' => $doc['name'] ?? null,
         'doc_size' => $doc['size'] ?? null,
         'doc_error' => $doc['error'] ?? null,
         'doc_body' => $tmp !== '' && is_file($tmp) ? file_get_contents($tmp) : null,
         'fields' => $Request->fields,
      ]);
   },

   test: function ($response) {
      $body = json_decode(explode("\r\n\r\n", $response, 2)[1] ?? '', true);

      if (! is_array($body)) return 'JSON decode failed: ' . json_encode($response);
      if ($body['streaming'] !== true) return 'streaming should be true: ' . json_encode($body);
      if ($body['doc_name'] !== 'chunked.txt') return 'doc missing or misnamed: ' . json_encode($body);
      if ($body['doc_size'] !== 21) return 'doc size mismatch: ' . json_encode($body);
      if ($body['doc_error'] !== 0) return 'doc error mismatch: ' . json_encode($body);
      if ($body['doc_body'] !== 'Chunked file content!') return 'doc bytes mismatch: ' . json_encode($body);
      if ($body['fields'] !== ['note' => 'hello']) return 'fields mismatch: ' . json_encode($body);

      return true;
   }
);
