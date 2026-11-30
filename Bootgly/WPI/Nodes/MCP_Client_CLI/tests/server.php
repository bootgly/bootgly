<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


/**
 * Child-process fixture of the MCP HTTP client specs: a scripted HTTP/1.1
 * server on `127.0.0.1`, port `0`. It writes the port it got as one line on
 * stdout, then answers each request with the next answer of the script and
 * appends the request (method, target, headers, body) to the capture file,
 * one JSON object per line. It exits when its stdin closes.
 *
 * `php server.php <script.json> <capture.jsonl>` — the script is a JSON list
 * of answers, used in order (past its end, the last one repeats):
 * `{"status": 200, "headers": {"Content-Type": "application/json"},
 *   "body": "…", "hold": 0}`. In `body`, `{id}` becomes the request's JSON-RPC
 * id as sent. `hold` keeps the connection open that many seconds after the
 * body, without `Content-Length` (an event stream that does not end); `raw`
 * replaces the whole answer with these bytes.
 */

// ?
[, $script, $capture] = $argv + [null, null, null];
if (is_string($script) === false || is_string($capture) === false) {
   fwrite(STDERR, "usage: server.php <script.json> <capture.jsonl>\n");
   exit(2);
}
$answers = json_decode((string) file_get_contents($script), associative: true);
if (is_array($answers) === false || $answers === []) {
   fwrite(STDERR, "server.php: the script is not a list of answers\n");
   exit(2);
}

// @ Listen
$Server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
if ($Server === false) {
   fwrite(STDERR, "server.php: {$message}\n");
   exit(1);
}
$name = (string) stream_socket_get_name($Server, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

// @@ Serve until stdin closes
$index = 0;
// (connections held open, by expiry: an answer that never ends does not stop the others)
$Held = [];
while (true) {
   foreach ($Held as $key => [$Held_, $until]) {
      if (microtime(true) >= $until) {
         @fclose($Held_);
         unset($Held[$key]);
      }
   }
   $Readable = [$Server, STDIN];
   $Writable = null;
   $Except = null;
   if (@stream_select($Readable, $Writable, $Except, 0, 50_000) === false) {
      continue;
   }
   if (in_array(STDIN, $Readable, true)) {
      $chunk = fread(STDIN, 1024);
      if ($chunk === '' && feof(STDIN)) {
         break;
      }
   }
   if (in_array($Server, $Readable, true) === false) {
      continue;
   }
   $Connection = @stream_socket_accept($Server, 1);
   if ($Connection === false) {
      continue;
   }

   // @@ Requests on this connection, until it closes
   $buffer = '';
   while (true) {
      // ! The head
      while (($end = strpos($buffer, "\r\n\r\n")) === false) {
         $chunk = fread($Connection, 65536);
         if ($chunk === '' || $chunk === false) {
            break 2;
         }
         $buffer .= $chunk;
      }
      $head = substr($buffer, 0, $end);
      $buffer = substr($buffer, $end + 4);
      $Lines = explode("\r\n", $head);
      [$method, $target] = explode(' ', (string) array_shift($Lines)) + [null, null];
      $headers = [];
      foreach ($Lines as $line) {
         $colon = strpos($line, ':');
         if ($colon !== false) {
            $headers[] = [substr($line, 0, $colon), ltrim(substr($line, $colon + 1))];
         }
      }
      $length = 0;
      foreach ($headers as [$field, $value]) {
         if (strtolower($field) === 'content-length') {
            $length = (int) $value;
         }
      }
      // ! The body
      while (strlen($buffer) < $length) {
         $chunk = fread($Connection, 65536);
         if ($chunk === '' || $chunk === false) {
            break 2;
         }
         $buffer .= $chunk;
      }
      $body = substr($buffer, 0, $length);
      $buffer = substr($buffer, $length);
      file_put_contents($capture, json_encode(['method' => $method, 'target' => $target, 'headers' => $headers, 'body' => $body]) . "\n", FILE_APPEND);

      // ! The answer
      $answer = $answers[min($index, count($answers) - 1)];
      $index++;
      $decoded = json_decode($body, associative: true);
      $id = is_array($decoded) && array_key_exists('id', $decoded) ? json_encode($decoded['id']) : 'null';
      $content = str_replace('{id}', (string) $id, (string) ($answer['body'] ?? ''));
      $status = (int) ($answer['status'] ?? 200);
      $hold = (float) ($answer['hold'] ?? 0);

      if (isset($answer['raw'])) {
         $wire = str_replace('{id}', (string) $id, (string) $answer['raw']);
      }
      else {
         $wire = "HTTP/1.1 {$status} Status\r\n";
         foreach ($answer['headers'] ?? [] as $field => $value) {
            $wire .= "{$field}: {$value}\r\n";
         }
         $wire .= $hold > 0 ? "Connection: close\r\n\r\n{$content}" : 'Content-Length: ' . strlen($content) . "\r\nConnection: close\r\n\r\n{$content}";
      }
      fwrite($Connection, $wire);

      // ? An answer that never ends: held open, then dropped
      if ($hold > 0 || isset($answer['raw'])) {
         $Held[] = [$Connection, microtime(true) + $hold];

         continue 2;
      }

      // ! One request per connection
      break;
   }

   @fclose($Connection);
}
