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
 * A request of a batch waits in the queue while the server allows no more streams. Something must
 * end that wait: the stream before it, when it times out, gives its place to the queue; and with
 * nothing in flight, in a connection that allows no stream at all, the queued request has the
 * response window of its own that it gives back once another request is in flight.
 */
return new Test(
   description: 'It should always end an HTTP/2 request that waits for a stream',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];

      /**
       * Fork an HTTP/2 origin (cleartext) that allows `$streams` streams. It reports the body of
       * every request it reads, then sends what `$script` holds for that request, by its number,
       * as `[delay in seconds, frames...]` steps: `answer`, `unavailable` (503), `refuse`,
       * `streams=N`. Without a script the request is answered. With `$ping`, it sends a PING every
       * 100 ms: frames that are no progress.
       */
      $Fork = static function (int $streams, array $script, bool $ping = false) use (&$PIDs): array {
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
         // @ Child: the origin, one connection
         if ($PID === 0) {
            $Frame = static fn (int $type, int $flags, int $stream, string $payload = ''): string
               => substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
            $Peer = stream_socket_accept($Listener, 15);
            if ($Peer !== false) {
               fwrite($Peer, $Frame(4, 0, 0, pack('nN', 3, $streams)));
            }
            $buffer = '';
            $begun = false;
            $processed = 0;
            /** @var array<int,array{float,string}> $steps */
            $steps = [];
            $next = $ping ? microtime(true) + 0.1 : INF;
            $end = microtime(true) + 20;

            // @@ Serve until the client goes or the parent kills it
            while ($Peer !== false && microtime(true) < $end) {
               $now = microtime(true);
               if ($now >= $next) {
                  $next = $now + 0.1;
                  @fwrite($Peer, $Frame(6, 0, 0, '01234567'));
               }
               foreach ($steps as $index => [$at, $wire]) {
                  if ($now >= $at) {
                     unset($steps[$index]);
                     @fwrite($Peer, $wire);
                  }
               }

               $read = [$Peer];
               $write = $except = null;
               if (@stream_select($read, $write, $except, 0, 10_000) !== 1) {
                  continue;
               }
               $chunk = @fread($Peer, 65_536);
               if ($chunk === '' || $chunk === false) {
                  break;
               }
               $buffer .= $chunk;
               // ? The connection preface
               if ($begun === false) {
                  if (strlen($buffer) < 24) {
                     continue;
                  }
                  $buffer = substr($buffer, 24);
                  $begun = true;
               }

               while (strlen($buffer) >= 9) {
                  $length = unpack('N', "\0" . substr($buffer, 0, 3))[1];
                  if (strlen($buffer) < 9 + $length) {
                     break;
                  }
                  $type = ord($buffer[3]);
                  $flags = ord($buffer[4]);
                  $stream = unpack('N', substr($buffer, 5, 4))[1];
                  $payload = substr($buffer, 9, $length);
                  $buffer = substr($buffer, 9 + $length);
                  if ($type === 4 && ($flags & 0x1) === 0) {
                     fwrite($Peer, $Frame(4, 0x1, 0));
                  }
                  // ? Every request of this case has a body, in one frame
                  if ($type !== 0) {
                     continue;
                  }

                  fwrite($Pair[1], "{$payload}\n");
                  foreach ($script[++$processed] ?? [[0, 'answer']] as $step) {
                     $wire = '';
                     foreach (array_slice($step, 1) as $what) {
                        $wire .= match ($what) {
                           'answer' => $Frame(1, 0x5, $stream, "\x88"),
                           'unavailable' => $Frame(1, 0x5, $stream, "\x08\x03503"),
                           'refuse' => $Frame(3, 0, $stream, pack('N', 7)),
                           default => $Frame(4, 0, 0, pack('nN', 3, (int) substr($what, 8)))
                        };
                     }
                     $steps[] = [microtime(true) + $step[0], $wire];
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
      /** A synchronous client that owns its loop, with the default pool, after one request. */
      $Dial = static function (int $port, float $timeout) use (&$Clients): HTTP_Client_CLI {
         $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $port, enableHTTP2: true));
         $Client->timeout = $timeout;
         $Client->maxRetries = 0;
         $Clients[] = $Client;
         $Client->request('POST', '/', [], 'warm');

         return $Client;
      };
      /** Send one batch, each request with its own body. */
      $Send = static function (HTTP_Client_CLI $Client, string ...$bodies): array {
         $Client->batch();
         $Responses = [];
         foreach ($bodies as $body) {
            $Responses[] = $Client->request('POST', '/', [], $body);
         }
         $Client->drain();

         return array_map(static fn ($Response): string => "{$Response->code} {$Response->status}", $Responses);
      };
      $Read = static fn ($Pipe): array => explode("\n", trim((string) stream_get_contents($Pipe)));

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         // # The stream before it is never answered
         pcntl_alarm(8);
         [$port, $Pipe] = $Fork(1, [2 => []]);
         $Client = $Dial($port, 0.5);
         $Evidence['behind a mute stream'] = [$Send($Client, 'mute', 'queued'), $Read($Pipe)];

         // # No stream is allowed any more: found by the next requests. The frames that keep
         //   coming do not put off the end of their wait
         foreach (['' => false, ', pinging' => true] as $how => $ping) {
            pcntl_alarm(8);
            [$port, $Pipe] = $Fork(1, [1 => [[0, 'streams=0', 'answer']]], $ping);
            $Client = $Dial($port, 0.5);
            $Evidence["no stream{$how}"] = [$Send($Client, 'one', 'two'), $Read($Pipe)];
         }

         // # ... by the requests queued behind the one answered
         pcntl_alarm(8);
         [$port, $Pipe] = $Fork(1, [2 => [[0, 'streams=0', 'answer']]]);
         $Client = $Dial($port, 0.5);
         $Evidence['no stream, queued'] = [$Send($Client, 'one', 'two', 'three'), $Read($Pipe)];

         // # ... by the request the server refuses
         pcntl_alarm(8);
         [$port, $Pipe] = $Fork(1, [2 => [[0, 'streams=0', 'refuse']]]);
         $Client = $Dial($port, 0.5);
         $Response = $Client->request('POST', '/', [], 'one');
         $Evidence['no stream, refused'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # ... by the backoff timer
         pcntl_alarm(8);
         [$port, $Pipe] = $Fork(1, [2 => [[0, 'streams=0', 'unavailable']]]);
         $Client = $Dial($port, 0.5);
         $Client->maxRetries = 1;
         $Client->retryDelay = 0.05;
         $Client->retryOn = [503];
         $Response = $Client->request('POST', '/', [], 'one');
         $Evidence['no stream, retried'] = ["{$Response->code} {$Response->status}", $Read($Pipe)];

         // # For a short period only: the requests wait for it, and the wait of the second one is
         //   not counted while the first is in flight
         pcntl_alarm(15);
         [$port, $Pipe] = $Fork(1, [
            1 => [[0, 'streams=0', 'answer'], [0.9, 'streams=1']],
            2 => [[0.9, 'answer']]
         ]);
         $Client = $Dial($port, 1.5);
         $Evidence['no stream for a while'] = [$Send($Client, 'one', 'two'), $Read($Pipe)];

         // # ... longer than the wait of one request, not than the wait of the next one
         pcntl_alarm(8);
         [$port, $Pipe] = $Fork(1, [1 => [[0, 'streams=0', 'answer'], [1.5, 'streams=1']]]);
         $Client = $Dial($port, 1);
         $Response = $Client->request('POST', '/', [], 'one');
         $Next = $Client->request('POST', '/', [], 'two');
         $Evidence['no stream, then one'] = ["{$Response->code} {$Response->status}", $Next->code, $Read($Pipe)];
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
         'behind a mute stream' => [['0 Timeout', '200 '], ['warm', 'mute', 'queued']],
         'no stream' => [['0 Timeout', '0 Timeout'], ['warm']],
         'no stream, pinging' => [['0 Timeout', '0 Timeout'], ['warm']],
         'no stream, queued' => [['200 ', '0 Timeout', '0 Timeout'], ['warm', 'one']],
         'no stream, refused' => ['0 Timeout', ['warm', 'one']],
         'no stream, retried' => ['0 Timeout', ['warm', 'one']],
         'no stream for a while' => [['200 ', '200 '], ['warm', 'one', 'two']],
         'no stream, then one' => ['0 Timeout', 200, ['warm', 'two']],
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
