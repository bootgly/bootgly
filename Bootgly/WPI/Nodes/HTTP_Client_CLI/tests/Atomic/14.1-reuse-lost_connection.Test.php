<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;


/**
 * A kept-alive HTTP/1.1 connection can end under the request just sent on it. The origin may have
 * read that request before it closed, so it goes out again only when repeating it has the effect
 * of one (an idempotent method), or when no byte of it left the client.
 */
return new Test(
   description: 'It should repeat a request lost with its reused connection only when it is idempotent or none of it was sent',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];
      $PEM = '';

      /**
       * Fork an origin on a free loopback port that serves one connection at a time and reports
       * each request as `connection:method` (`connection:part` for one it did not read whole).
       * Its first connection answers one request, then ends as `$end` says: `idle` (closed at
       * once), `read` (closed after the second request was read), `part` (after the first bytes
       * of it), `reset` (when the parent says so, with bytes it never read: a reset), `close`
       * (when the parent says so), `408` (the same, after a `408` nobody asked for), `first` (closed after the first request, not answered) or
       * `early` (not at all: it answers the first bytes of the second request, and reads the rest
       * of it when the parent says so). It reports the end of that connection as `1:closed`, once it is closed.
       */
      $Fork = static function (string $end) use (&$PIDs): array {
         $Listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Listener === false || $Pair === false) {
            throw new RuntimeException('could not create the mock origin');
         }
         $port = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);

         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock origin');
         }
         // @ Child: the origin
         if ($PID === 0) {
            $number = 0;

            // @@ Serve until the parent kills it
            while ($Peer = @stream_socket_accept($Listener, 15)) {
               $number++;
               $served = 0;
               $answered = false;
               $input = '';

               while (true) {
                  // ! The bytes a reset needs stay unread in the socket: nothing is buffered here
                  // ! A client that expects it gets its 100 before the body
                  if (stripos($input, 'Expect: 100-continue') !== false && str_ends_with($input, "\r\n\r\n")) {
                     fwrite($Peer, "HTTP/1.1 100 Continue\r\n\r\n");
                  }
                  $chunk = (string) @stream_socket_recvfrom($Peer, $end === 'reset' && $number === 1 ? 32 : 65_536);
                  if ($chunk === '') {
                     break;
                  }
                  $input .= $chunk;
                  $method = explode(' ', $input)[0];

                  if ($number === 1 && $served === 1 && $end === 'part') {
                     fwrite($Pair[1], "{$number}:part\n");
                     break;
                  }
                  if ($number === 1 && $served === 1 && $end === 'early' && $answered === false) {
                     $answered = true;
                     fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nearly");
                     fread($Pair[1], 1);
                  }
                  if ($number > 1 || $served === 1 || $end !== 'reset') {
                     $head = strpos($input, "\r\n\r\n");
                     $length = preg_match('/^content-length: (\d+)/im', $input, $matches) === 1 ? (int) $matches[1] : 0;
                     // ? Not whole yet
                     if ($head === false || strlen($input) < $head + 4 + $length) {
                        continue;
                     }
                  }

                  $input = '';
                  $served++;
                  fwrite($Pair[1], "{$number}:{$method}\n");
                  if ($answered) {
                     continue;
                  }
                  if ($number === 1 && ($served === 2 || $end === 'first')) {
                     break;
                  }
                  fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                  if ($number === 1 && $end === 'idle') {
                     break;
                  }
                  if ($number === 1 && in_array($end, ['reset', 'close', '408'], true)) {
                     fread($Pair[1], 1);
                     if ($end === '408') {
                        fwrite($Peer, "HTTP/1.1 408 Request Timeout\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                     }
                     break;
                  }
               }

               fclose($Peer);
               if ($number === 1) {
                  fwrite($Pair[1], "1:closed\n");
               }
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         $PIDs[] = $PID;
         fclose($Listener);
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         // :
         return [$port, $Pair[0]];
      };
      /** A synchronous client that owns its loop, with the default pool. */
      $Dial = static function (int $port, null|array $secure = null) use (&$Clients): HTTP_Client_CLI {
         $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $port, secure: $secure));
         $Client->timeout = 5;
         $Client->maxRetries = 0;
         $Clients[] = $Client;

         return $Client;
      };
      /** What the origin reported; with `$closed`, once its first connection is closed. */
      $logs = [];
      $Read = static function ($Pipe, bool $closed = false) use (&$logs): array {
         $id = get_resource_id($Pipe);
         $end = microtime(true) + 5;
         do {
            $logs[$id] = ($logs[$id] ?? '') . stream_get_contents($Pipe);
            $wait = $closed && str_contains($logs[$id], ':closed') === false && microtime(true) < $end;
            if ($wait) {
               usleep(1_000);
            }
         }
         while ($wait);

         // :
         return explode("\n", trim($logs[$id]));
      };

      try {
         // # Read by the origin, then lost
         foreach (['POST', 'PATCH', 'CONNECT', 'GET', 'get', 'PUT', 'DELETE', 'HEAD', 'OPTIONS', 'TRACE'] as $method) {
            [$port, $Pipe] = $Fork('read');
            $Client = $Dial($port);
            $Client->request('GET', '/');
            $Response = $Client->request($method, '/', [], str_starts_with($method, 'P') ? 'two' : null);
            $answered = "{$Response->code} {$Response->status}";
            $Client->request('LAST', '/');
            $Evidence["read {$method}"] = [$answered, $Read($Pipe)];
         }

         // # Lost on a connection of its own: the caller's retries, for an idempotent method only
         foreach (['POST', 'TRACE'] as $method) {
            [$port, $Pipe] = $Fork('first');
            $Client = $Dial($port);
            $Client->maxRetries = 1;
            $Client->retryDelay = 0.05;
            $Client->retryJitter = 0;
            $Response = $Client->request($method, '/', [], $method === 'POST' ? 'one' : null);
            $answered = "{$Response->code} {$Response->status}";
            $Client->request('LAST', '/');
            $Evidence["retry {$method}"] = [$answered, $Read($Pipe)];
         }

         // # Written in part, cut in the body or in the head: the origin reads its first bytes and closes
         $big = str_repeat('x', 8 * 1024 * 1024);
         foreach (['body' => [[], $big], 'head' => [['X-Big' => $big], 'two']] as $where => [$headers, $body]) {
            [$port, $Pipe] = $Fork('part');
            $Client = $Dial($port);
            $Client->request('GET', '/');
            $Response = $Client->request('POST', '/', $headers, $body);
            $answered = "{$Response->code} {$Response->status}";
            $Client->request('LAST', '/');
            $Evidence["part, {$where}"] = [$answered, $Read($Pipe)];
         }

         // # Closed while idle: found before anything is written
         [$port, $Pipe] = $Fork('idle');
         $Client = $Dial($port);
         $Client->request('GET', '/');
         $Read($Pipe, closed: true);
         $Response = $Client->request('POST', '/', [], 'two');
         $Evidence['idle'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # Reset between the dispatch and the write: no byte of it leaves
         [$port, $Pipe] = $Fork('reset');
         $Client = $Dial($port);
         $Client->request('POST', '/', [], str_repeat('x', 256));
         $Client->batch();
         $Response = $Client->request('POST', '/', [], 'two');
         fwrite($Pipe, 'x');
         $Read($Pipe, closed: true);
         $Client->drain();
         $Evidence['unsent'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # Closed between the dispatch and the write, as a keep-alive timeout does: the socket
         //   would still take the bytes, and nothing would tell them from bytes the origin read
         $scenarios = [
            '' => ['close', []],
            ', with a goodbye' => ['408', []],
            ', expecting' => ['close', ['Expect' => '100-continue']]
         ];
         foreach ($scenarios as $how => [$end, $headers]) {
            [$port, $Pipe] = $Fork($end);
            $Client = $Dial($port);
            $Client->request('GET', '/');
            $Client->batch();
            $Response = $Client->request('POST', '/', $headers, 'two');
            fwrite($Pipe, 'x');
            $Read($Pipe, closed: true);
            $Client->drain();
            $Evidence["closed in a batch{$how}"] = ["{$Response->code} {$Response->status}", $Read($Pipe)];
         }

         // # The same over TLS
         $PEM = (require __DIR__ . '/fixtures/certificate.php')();
         [$port, $Pipe, $PIDs[]] = (require __DIR__ . '/fixtures/script.php')(
            ['one' => [[0, 'answer'], [0.1, 'close']]], h2: false, PEM: $PEM
         );
         $Client = $Dial($port, ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]);
         $Client->request('POST', '/', [], 'one');
         $Client->batch();
         $Response = $Client->request('POST', '/', [], 'two');
         $Read($Pipe, closed: true);
         $Client->drain();
         $Evidence['closed in a batch, TLS'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # Answered while it is still being written: nothing is taken from it. The caller stops
         //   the loop at that point, and drains again
         [$port, $Pipe] = $Fork('early');
         $Client = $Dial($port);
         // ! 8 MiB on a slow machine
         $Client->timeout = 15;
         $Client->request('GET', '/');
         $Client->batch();
         $Response = $Client->request('POST', '/', [], $big);
         $Client->Event->defer(microtime(true) + 0.3, static function () use ($Client): void {
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Client->drain();
         $Client->batch();
         fwrite($Pipe, 'x');
         $Client->drain();
         $Evidence['answered early'] = ["{$Response->code} {$Response->status} {$Response->Body->raw}", preg_grep('/^2:/', $Read($Pipe))];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         foreach ($PIDs as $PID) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
         if ($PEM !== '') {
            unlink($PEM);
         }
      }

      $Expected = [
         'read POST' => ['0 Connection Closed', ['1:GET', '1:POST', '1:closed', '2:LAST']],
         'read PATCH' => ['0 Connection Closed', ['1:GET', '1:PATCH', '1:closed', '2:LAST']],
         'read CONNECT' => ['0 Connection Closed', ['1:GET', '1:CONNECT', '1:closed', '2:LAST']],
         'read GET' => ['200 OK', ['1:GET', '1:GET', '1:closed', '2:GET', '2:LAST']],
         'read get' => ['200 OK', ['1:GET', '1:get', '1:closed', '2:get', '2:LAST']],
         'read PUT' => ['200 OK', ['1:GET', '1:PUT', '1:closed', '2:PUT', '2:LAST']],
         'read DELETE' => ['200 OK', ['1:GET', '1:DELETE', '1:closed', '2:DELETE', '2:LAST']],
         'read HEAD' => ['200 OK', ['1:GET', '1:HEAD', '1:closed', '2:HEAD', '2:LAST']],
         'read OPTIONS' => ['200 OK', ['1:GET', '1:OPTIONS', '1:closed', '2:OPTIONS', '2:LAST']],
         'read TRACE' => ['200 OK', ['1:GET', '1:TRACE', '1:closed', '2:TRACE', '2:LAST']],
         'retry POST' => ['0 Connection Closed', ['1:POST', '1:closed', '2:LAST']],
         'retry TRACE' => ['200 OK', ['1:TRACE', '1:closed', '2:TRACE', '2:LAST']],
         'part, body' => ['0 Connection Closed', ['1:GET', '1:part', '1:closed', '2:LAST']],
         'part, head' => ['0 Connection Closed', ['1:GET', '1:part', '1:closed', '2:LAST']],
         'idle' => ['200 OK', ['1:GET', '1:closed', '2:POST']],
         'unsent' => ['200 OK', ['1:POST', '1:closed', '2:POST']],
         'closed in a batch' => ['200 OK', ['1:GET', '1:closed', '2:POST']],
         'closed in a batch, with a goodbye' => ['200 OK', ['1:GET', '1:closed', '2:POST']],
         'closed in a batch, TLS' => ['200 OK', ['1:one', '1:closed', '2:two']],
         'answered early' => ['200 OK early', []],
         'closed in a batch, expecting' => ['200 OK', ['1:GET', '1:closed', '2:POST']],
      ];

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "Every scenario ran: {$Evidence['error']}"
      );

      foreach ($Expected as $scenario => $expected) {
         yield assert(
            assertion: ($Evidence[$scenario] ?? null) === $expected,
            description: "{$scenario}: " . json_encode($Evidence[$scenario] ?? null)
         );
      }
   }
);
