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
 * A request that changes connection is in none of the pending maps for an instant. Closing the
 * dead connection it came from must not halt the loop then: the call would return code 0 with an
 * empty status, and the request would be sent by the NEXT call. A request that ends without a
 * connection must still let the loop stop: the call would never return.
 *
 * With the loop held, a replay is always sent at once — so a request the origin may have
 * processed (a connection error found by this client) goes out again only when its method is
 * idempotent.
 */
return new Test(
   description: 'It should send a request moved to another connection in the same call, return when none takes it, and never repeat a POST the origin may have processed',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];

      /**
       * Fork an origin on a free loopback port. It reports every request it processed
       * as `connection:body` (HTTP/2) or `connection:target` (HTTP/1.1), then does what
       * `$script` holds for that request, by its number: `goaway`, `goaway+close` (both once
       * the answer was taken), `goaway:answer` (with it), `malformed` (no answer),
       * `malformed+gone` (and it stops listening), `503+cap` (with a header list limit no
       * request fits), `503+drop`, `503+drop+gone`, `drop`, `drop+gone` (no answer), `refuse`
       * (the stream), `hold` (its answer waits), `goaway:held` (refuses this stream and, 1.5 s
       * later, answers the one that waits), `answer+close` (both when the parent says so), `answer+end` (closed
       * when the parent says so), `answer+all` (every connection, then) or nothing (`200`). Its entry `0` is what it does on accepting:
       * `answer+gone` answers at once, ends its side and stops listening.
       */
      $Fork = static function (bool $h2, array $script, int $streams = 0) use (&$PIDs): array {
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
            $Frame = static fn (int $type, int $flags, int $stream, string $payload = ''): string
               => substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
            /** @var array<int,resource> $Peers */
            $Peers = [];
            $buffers = [];
            $bodies = [];
            $goodbyes = [];
            $held = 0;
            $accepted = 0;
            $processed = 0;
            $end = microtime(true) + 15;

            // @@ Serve until the parent kills it
            while (microtime(true) < $end) {
               $read = $Listener === null ? $Peers : [$Listener, ...$Peers];
               // ? Nobody left to serve, and nobody else can come
               if ($read === []) {
                  break;
               }
               $write = $except = null;
               if (@stream_select($read, $write, $except, 0, 50_000) === false) {
                  break;
               }

               foreach ($read as $Socket) {
                  // # Accept
                  if ($Socket === $Listener) {
                     $Peer = stream_socket_accept($Listener);
                     stream_set_blocking($Peer, false);
                     $Peers[++$accepted] = $Peer;
                     $buffers[$accepted] = '';
                     $bodies[$accepted] = [];
                     if ($h2) {
                        fwrite($Peer, $Frame(4, 0, 0, $streams > 0 ? pack('nN', 3, $streams) : ''));
                     }
                     if (($script[0] ?? '') === 'answer+gone') {
                        fwrite($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                        stream_socket_shutdown($Peer, STREAM_SHUT_WR);
                        fclose($Listener);
                        $Listener = null;
                     }

                     continue;
                  }

                  // # Read
                  $number = array_search($Socket, $Peers, true);
                  // ? Dropped by an earlier request of this same pass
                  if ($number === false) {
                     continue;
                  }
                  $chunk = @fread($Socket, 65_536);
                  if ($chunk === '' || $chunk === false) {
                     if (feof($Socket)) {
                        fclose($Socket);
                        unset($Peers[$number]);
                     }

                     continue;
                  }
                  $buffers[$number] .= $chunk;

                  // # Parse: [stream, what]
                  $Requests = [];
                  if ($h2) {
                     if (str_starts_with($buffers[$number], 'PRI * HTTP/2.0')) {
                        $buffers[$number] = substr($buffers[$number], 24);
                     }
                     while (strlen($buffers[$number]) >= 9) {
                        $length = unpack('N', "\0" . substr($buffers[$number], 0, 3))[1];
                        if (strlen($buffers[$number]) < 9 + $length) {
                           break;
                        }
                        $type = ord($buffers[$number][3]);
                        $flags = ord($buffers[$number][4]);
                        $stream = unpack('N', substr($buffers[$number], 5, 4))[1];
                        $payload = substr($buffers[$number], 9, $length);
                        $buffers[$number] = substr($buffers[$number], 9 + $length);
                        if ($type === 4 && ($flags & 0x1) === 0) {
                           fwrite($Socket, $Frame(4, 0x1, 0));
                        }
                        if ($type === 0) {
                           $bodies[$number][$stream] = ($bodies[$number][$stream] ?? '') . $payload;
                        }
                        // ? Above the last stream of its GOAWAY: ignored (RFC 9113 §6.8)
                        if ($type <= 1 && $stream > ($goodbyes[$number] ?? PHP_INT_MAX)) {
                           continue;
                        }
                        if ($type <= 1 && ($flags & 0x1) !== 0) {
                           $Requests[] = [$stream, $bodies[$number][$stream] ?? '-'];
                        }
                     }
                  }
                  else if (str_contains($buffers[$number], "\r\n\r\n")) {
                     $Requests[] = [0, explode(' ', $buffers[$number])[1]];
                     $buffers[$number] = '';
                  }

                  // @@ Answer
                  foreach ($Requests as [$stream, $what]) {
                     fwrite($Pair[1], "{$number}:{$what}\n");
                     $act = $script[++$processed] ?? '';
                     $answer = $h2
                        ? $Frame(1, 0x5, $stream, "\x88")
                        : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok";
                     $goaway = $Frame(7, 0, 0, pack('NN', $stream, 0));
                     if ($act === 'hold') {
                        $held = $stream;
                     }
                     if (str_starts_with($act, 'goaway')) {
                        $goodbyes[$number] = $act === 'goaway:held' ? $held : $stream;
                     }
                     if (str_ends_with($act, '+gone')) {
                        fclose($Listener);
                        $Listener = null;
                     }
                     // ! DATA on stream 0: the client finds a connection error
                     $wire = match ($act) {
                        'goaway:answer' => "{$answer}{$goaway}",
                        'malformed', 'malformed+gone' => $Frame(0, 0, 0, 'x'),
                        '503+cap' => $Frame(4, 0, 0, pack('nN', 6, 40)) . $Frame(1, 0x5, $stream, "\x08\x03503"),
                        '503+drop', '503+drop+gone'
                           => "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\n\r\n",
                        'refuse' => $Frame(3, 0, $stream, pack('N', 7)),
                        'goaway:held' => $Frame(1, 0x5, $held, "\x88"),
                        'drop', 'drop+gone', 'hold' => '',
                        default => $answer
                     };
                     if ($act === 'goaway:held') {
                        fwrite($Socket, $Frame(7, 0, 0, pack('NN', $held, 0)));
                        usleep(1_500_000);
                     }
                     if ($act === 'answer+close') {
                        fread($Pair[1], 1);
                     }
                     // ! The goodbye of an idle connection arrives after the answer was taken
                     if ($act === 'goaway' || $act === 'goaway+close') {
                        fwrite($Socket, $answer);
                        usleep(150_000);
                        $wire = $goaway;
                     }
                     fwrite($Socket, $wire);

                     if ($act === 'answer+end' || $act === 'answer+all') {
                        fread($Pair[1], 1);
                     }
                     if ($act === 'answer+all') {
                        foreach ($Peers as $Peer) {
                           fclose($Peer);
                        }
                        $Peers = [];
                        fwrite($Pair[1], "all:closed\n");
                     }
                     if ($act === 'goaway+close' || $act === 'answer+close' || $act === 'answer+end') {
                        // ! Nothing left unread: a reset would take the goodbye with it
                        fread($Socket, 65_536);
                        fclose($Socket);
                        unset($Peers[$number]);
                     }
                     if ($act === 'answer+close' || $act === 'answer+end') {
                        fwrite($Pair[1], "{$number}:closed\n");
                     }
                     // ! A restart: every connection goes away together. The one the request came
                     //   on is the last: a client that sees it end finds the others ended too
                     if (str_contains($act, 'drop')) {
                        unset($Peers[$number]);
                        foreach ($Peers as $Peer) {
                           fclose($Peer);
                        }
                        $Peers = [];
                        fclose($Socket);
                     }
                  }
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
      /** A synchronous client that owns its loop. */
      $Dial = static function (int $port, bool $h2, int $max = 1) use (&$Clients): HTTP_Client_CLI {
         $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Client->configure(new HTTP_Client_CLI\Configs(
            host: '127.0.0.1',
            port: $port,
            pool: ['min' => 0, 'max' => $max],
            enableHTTP2: $h2
         ));
         $Client->timeout = 3;
         $Client->maxRetries = 0;
         $Clients[] = $Client;

         return $Client;
      };
      $Read = static fn ($Pipe): array => explode("\n", trim((string) stream_get_contents($Pipe)));

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });
      pcntl_alarm(30);

      try {
         // # An idle connection the server ended with a GOAWAY, closed or not
         foreach (['goaway', 'goaway+close'] as $act) {
            [$port, $Pipe] = $Fork(true, [1 => $act]);
            $Client = $Dial($port, true);
            $Client->request('POST', '/', [], 'one');
            usleep(400_000);
            $Response = $Client->request('POST', '/', [], 'two');
            $answered = "{$Response->code} {$Response->status}";
            $Client->request('POST', '/', [], 'three');
            $Evidence[$act] = [$answered, $Read($Pipe)];
         }

         // # The GOAWAY rides an answer while another request is queued behind it
         [$port, $Pipe] = $Fork(true, [2 => 'goaway:answer'], streams: 1);
         $Client = $Dial($port, true);
         $Client->request('POST', '/', [], 'one');
         $Client->batch();
         $Second = $Client->request('POST', '/', [], 'two');
         $Third = $Client->request('POST', '/', [], 'three');
         $Client->drain();
         $Evidence['queued'] = ["{$Second->code} {$Third->code}", $Read($Pipe)];

         // # The GOAWAY refuses a stream while the one before it waits for its answer: the pool is
         //   full, and the refused request is queued until that connection ends. That wait is not
         //   counted in its response window
         [$port, $Pipe] = $Fork(true, [2 => 'hold', 3 => 'goaway:held']);
         $Client = $Dial($port, true);
         $Client->request('POST', '/', [], 'one');
         $Client->batch();
         $Second = $Client->request('POST', '/', [], 'two');
         $Client->timeout = 1;
         $Third = $Client->request('POST', '/', [], 'three');
         $Client->timeout = 3;
         $Client->drain();
         $Evidence['refused in flight'] = ["{$Second->code} {$Third->code}", $Read($Pipe)];

         // # A refused stream is sent again on the same connection, and only once
         foreach (['once' => [2 => 'refuse'], 'twice' => [2 => 'refuse', 3 => 'refuse', 4 => 'refuse']] as $times => $script) {
            [$port, $Pipe] = $Fork(true, $script);
            $Client = $Dial($port, true);
            $Client->request('POST', '/', [], 'one');
            $Response = $Client->request('POST', '/', [], 'two');
            $Evidence["refused {$times}"] = ["{$Response->code} {$Response->status}", $Read($Pipe)];
         }

         // # The answer and the close are read together, with a request queued: the queue is served
         //   while its connection is acquired, and that connection is given back
         [$port, $Pipe] = $Fork(true, [2 => 'answer+close'], streams: 1);
         $Client = $Dial($port, true);
         $Client->request('POST', '/', [], 'one');
         $Client->batch();
         $Second = $Client->request('POST', '/', [], 'two');
         $Third = $Client->request('POST', '/', [], 'three');
         // ! The loop reads neither before both are there: once the request was read, it is held
         //   here until the origin says it closed
         $log = '';
         $Hold = static function () use (&$Hold, &$log, $Client, $Pipe): void {
            $log .= stream_get_contents($Pipe);
            if (str_contains($log, '1:two') === false) {
               $Client->Event->defer(microtime(true) + 0.01, $Hold);

               return;
            }
            fwrite($Pipe, 'x');
            $end = microtime(true) + 3;
            while (str_contains($log, '1:closed') === false && microtime(true) < $end) {
               usleep(1_000);
               $log .= stream_get_contents($Pipe);
            }
         };
         $Hold();
         $Client->timeout = 5;
         $Client->drain();
         $Hold = null;
         $log .= stream_get_contents($Pipe);
         $Evidence['closed under the queue'] = [
            "{$Second->code} {$Third->code}", explode("\n", trim($log)), count($Client->Pool->busy), count($Client->Pool->idle)
         ];

         // # HTTP/1.1: one of the two connections of a batch, or both, end before the drain writes
         foreach (['one ended' => 'answer+end', 'both ended' => 'answer+all'] as $scenario => $act) {
            [$port, $Pipe] = $Fork(false, [2 => $act]);
            $Client = $Dial($port, false, max: 2);
            $Client->batch();
            $Client->request('GET', '/a');
            $Client->request('GET', '/b');
            $Client->drain();
            $Client->batch();
            $Third = $Client->request('POST', '/c', [], 'c');
            $Fourth = $Client->request('POST', '/d', [], 'd');
            fwrite($Pipe, 'x');
            // ! Not before the origin says it closed them
            stream_set_blocking($Pipe, true);
            stream_set_timeout($Pipe, 5);
            while (($line = fgets($Pipe)) !== false && str_ends_with($line, ":closed\n") === false);
            stream_set_blocking($Pipe, false);
            $Client->drain();
            $lines = $Read($Pipe);
            sort($lines);
            $Evidence[$scenario] = ["{$Third->code} {$Fourth->code}", $lines];
         }

         // # HTTP/1.1: both pooled connections die under the request
         [$port, $Pipe] = $Fork(false, [3 => 'drop']);
         $Client = $Dial($port, false, max: 2);
         $Client->batch();
         $Client->request('GET', '/a');
         $Client->request('GET', '/b');
         $Client->drain();
         $Response = $Client->request('PUT', '/c', [], 'c');
         $Evidence['restart'] = ["{$Response->code} {$Response->status}", array_slice($Read($Pipe), 2)];

         // # HTTP/1.1: the backoff timer finds both pooled connections dead
         [$port, $Pipe] = $Fork(false, [3 => '503+drop']);
         $Client = $Dial($port, false, max: 2);
         $Client->batch();
         $Client->request('GET', '/a');
         $Client->request('GET', '/b');
         $Client->drain();
         $Client->maxRetries = 1;
         $Client->retryDelay = 0.2;
         $Client->retryJitter = 0;
         $Client->retryOn = [503];
         $Response = $Client->request('GET', '/c');
         $Evidence['backoff'] = ["{$Response->code} {$Response->status}", array_slice($Read($Pipe), 2)];

         // # A connection error found here proves nothing about what the origin did
         foreach (['POST' => 'two', 'PUT' => 'two'] as $method => $body) {
            [$port, $Pipe] = $Fork(true, [2 => 'malformed']);
            $Client = $Dial($port, true);
            $Client->request('POST', '/', [], 'one');
            $Response = $Client->request($method, '/', [], $body);
            $Client->request('GET', '/');
            $Evidence["malformed {$method}"] = ["{$Response->code} {$Response->status}", $Read($Pipe)];
         }

         // # The replay finds nobody listening: the call returns the failure
         pcntl_alarm(5);
         [$port, $Pipe] = $Fork(true, [2 => 'malformed+gone']);
         $Client = $Dial($port, true);
         $Client->request('GET', '/');
         $Response = $Client->request('GET', '/');
         $Evidence['gone'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # The same over HTTP/1.1
         pcntl_alarm(5);
         [$port, $Pipe] = $Fork(false, [2 => 'drop+gone']);
         $Client = $Dial($port, false);
         $Client->request('GET', '/a');
         $Response = $Client->request('GET', '/b');
         $Evidence['gone, HTTP/1.1'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # The backoff timer finds nobody listening
         pcntl_alarm(5);
         [$port, $Pipe] = $Fork(false, [1 => '503+drop+gone']);
         $Client = $Dial($port, false);
         $Client->maxRetries = 1;
         $Client->retryDelay = 0.2;
         $Client->retryJitter = 0;
         $Client->retryOn = [503];
         $Response = $Client->request('GET', '/a');
         $Evidence['gone in the backoff'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # The answer and the close are read together, with a request queued and nobody
         //   listening: the queue is served while its next connection is acquired
         pcntl_alarm(5);
         [$port] = $Fork(false, [0 => 'answer+gone', 1 => 'drop']);
         $Client = $Dial($port, false);
         $Client->batch();
         $First = $Client->request('GET', '/a');
         $Second = $Client->request('GET', '/b');
         // ! Both are there before the drain writes the first request
         usleep(200_000);
         $Client->drain();
         $Evidence['emptied'] = "{$First->code} {$Second->code} {$Second->status}";

         // # The backoff timer re-dispatches a request this client refuses to send
         pcntl_alarm(5);
         [$port, $Pipe] = $Fork(true, [1 => '503+cap']);
         $Client = $Dial($port, true);
         $Client->maxRetries = 1;
         $Client->retryDelay = 0.2;
         $Client->retryJitter = 0;
         $Client->retryOn = [503];
         $Response = $Client->request('GET', '/');
         $Evidence['refused'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         // ! Before the handler goes: a pending alarm would end the runner
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $Alarm);
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         foreach ($PIDs as $PID) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $Expected = [
         'goaway' => ['200 ', ['1:one', '2:two', '2:three']],
         'goaway+close' => ['200 ', ['1:one', '2:two', '2:three']],
         'queued' => ['200 200', ['1:one', '1:two', '2:three']],
         'refused in flight' => ['200 200', ['1:one', '1:two', '1:three', '2:three']],
         'refused once' => ['200 ', ['1:one', '1:two', '1:two']],
         'refused twice' => ['0 HTTP/2 Stream Error: RefusedStream', ['1:one', '1:two', '1:two']],
         'closed under the queue' => ['200 200', ['1:one', '1:two', '1:closed', '2:three'], 0, 1],
         'one ended' => ['200 200', ['1:/c', '3:/d']],
         'both ended' => ['200 200', ['3:/c', '4:/d']],
         'restart' => ['200 OK', ['1:/c', '3:/c']],
         'backoff' => ['200 OK', ['1:/c', '3:/c']],
         'malformed POST' => ['0 HTTP/2 Stream Error: Protocol', ['1:one', '1:two', '2:-']],
         'malformed PUT' => ['200 ', ['1:one', '1:two', '2:two', '2:-']],
         'gone' => ['0 HTTP/2 Stream Error: Protocol', ['1:-', '1:-']],
         'gone, HTTP/1.1' => ['0 Connection Closed', ['1:/a', '1:/b']],
         'gone in the backoff' => ['0 Connection Failed', ['1:/a']],
         'emptied' => '200 0 Connection Failed',
         'refused' => ['0 Request Header Fields Too Large', ['1:-']],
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
