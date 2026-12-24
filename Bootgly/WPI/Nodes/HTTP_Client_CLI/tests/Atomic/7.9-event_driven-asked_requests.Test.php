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
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;


/**
 * An event-driven client sends what it was asked to send, once: the prepared request on each
 * connection opened for it, or on the connection that answers next when none was. Each
 * connection keeps its own answer.
 */
return new Test(
   description: 'It should send each event-driven request once and keep the answers of two connections apart',
   test: function () {
      $first = '/first 200 OK ok';
      $next = '/next 200 OK ok';
      $refused = '/invalid 0 Invalid Response';
      $Expected = [
         'nothing asked' => [[$first, $first], ['POST /first x', 'POST /first x'], true],
         'prepared, /first' => [[$first, $next], ['POST /first x', 'POST /next y'], true],
         'prepared, /until-close' => [[$next, '/until-close 200 OK ok'], ['POST /next y', 'POST /until-close x'], true],
         'prepared by a timer' => [[$next, '/slow 200 OK ok'], ['POST /next y', 'POST /slow x'], true],
         'prepared by a hook' => [[$first, $next], ['POST /first x', 'POST /next y'], true],
         'asked once' => [[$first, $first, $next], ['GET /next', 'POST /first x', 'POST /first x'], true],
         'opened later' => [[$first, $next], ['GET /next', 'POST /first x'], true],
         'opened later, asked again' => [[$first, $next, $next], ['GET /next', 'GET /next', 'POST /first x'], true],
         'opened later, closed' => [[$next, '/until-close 200 OK ok'], ['GET /next', 'POST /until-close x'], true],
         'opened later, opened' => [[$first, $first, $next], ['GET /next', 'POST /first x', 'POST /first x'], true],
         'opened later, failed inside' => [
            [$first, '/mute 0 Connection Lost', $next], ['GET /first', 'GET /mute', 'GET /next'], true
         ],
         'prepared later' => [[$first, $next, $next], ['GET /next', 'GET /next', 'POST /first x'], true],
         'opened later, nothing asked' => [[$first], ['POST /first x'], true],
         'asked, then opened' => [[$first, $next], ['POST /first x', 'POST /next y'], true],
         'opened, then asked' => [[$first, $first, $next], ['POST /first x', 'POST /first x', 'POST /next y'], true],
         'asked, opened, asked again' => [[$first, $next, $next], ['GET /next', 'GET /next', 'POST /first x'], true],
         '/close' => [['/close 200 OK ok', $next], ['GET /next', 'POST /close x'], true],
         '/close, nothing asked' => [['/close 200 OK ok'], ['POST /close x'], false],
         '/close, opened' => [['/close 200 OK ok', '/close 200 OK ok'], ['POST /close x', 'POST /close x'], false],
         '/close-held, nothing asked' => [['/close-held 200 OK ok'], ['POST /close-held x'], false],
         '/close, opened later' => [
            ['/close 200 OK ok', '/close 200 OK ok'], ['POST /close x', 'POST /close x', 'POST /mute x'], true
         ],
         '/until-close' => [[$next, '/until-close 200 OK ok'], ['GET /next', 'POST /until-close x'], true],
         '/until-close, nothing asked' => [['/until-close 200 OK ok'], ['POST /until-close x'], false],
         '/until-close, opened' => [
            ['/until-close 200 OK ok', '/until-close 200 OK ok'], ['POST /until-close x', 'POST /until-close x'], false
         ],
         'closed by the callback' => [[$first, $next], ['GET /next', 'POST /first x'], true],
         'prepared during a dial' => [['/close 200 OK ok', $next, $next], ['GET /next', 'POST /close x', 'POST /next y'], true],
         'closed when idle' => [['/late 200 OK ok'], ['POST /late x'], false],
         'failed' => [[$refused], ['POST /invalid x'], false],
         'failed, opened' => [[$refused, $next], ['GET /next', 'POST /invalid x'], true],
         'failed, opened later' => [[$first, $refused, $next], ['GET /next', 'POST /first x', 'POST /invalid x'], true],
         'failed, tried again' => [[$refused, $refused], ['POST /invalid x', 'POST /invalid x'], false],
         'failed, closed' => [[$refused], ['POST /invalid x'], false],
         'failed, all closed, opened, /invalid' => [
            [$first, $refused, $next], ['GET /next', 'POST /first x', 'POST /invalid x'], true
         ],
         'failed, all closed, opened, /drop' => [
            ['/drop 0 Connection Closed', $first, $next], ['GET /next', 'POST /drop x', 'POST /first x'], true
         ],
         'failed inside' => [[$first, '/mute 0 Connection Lost', $next], ['GET /first', 'GET /mute', 'GET /next'], true],
         'opened inside' => [[$first, '/mute 0 Connection Lost', $next], ['GET /first', 'GET /mute', 'POST /next y'], true],
         'asked, then aborted' => [[$first], ['POST /first x'], false],
         'asked, aborted, opened' => [[$first, $next], ['GET /next', 'POST /first x'], true],
         'asked, aborted, opened later' => [[$first, $next], ['GET /next', 'POST /first x'], true],
         'aborted, opened later' => [[$first], ['POST /first x'], true],
         'aborted, then asked' => [[$first, $next], ['GET /next', 'POST /first x', 'POST /first x'], true],
         'aborted, asked, opened later' => [[$first, $next], ['GET /next', 'POST /first x'], true],
         'aborted, asked again' => [[$first, $next, $next], ['GET /next', 'GET /next', 'POST /first x'], true],
         'delivered, then aborted' => '200 ok',
         'asked again, bare' => [[$first, $next, $next], ['POST /first x', 'POST /next', 'POST /next y'], true],
         'expected' => [['/up 200 OK ok', '/up 200 OK ok'], ['POST /up z', 'POST /up z'], true],
         'redirected' => [['/landing 200 OK ok', '/turns 200 OK ok'], ['POST /landing x m', 'POST /turns x m', 'POST /turns x m'], true],
         'redirected, asked meanwhile' => [
            ['/landing 200 OK ok', '/landing 200 OK ok', '/landing 200 OK ok'],
            ['GET /landing', 'GET /landing', 'GET /landing', 'GET /moved', 'GET /moved', 'GET /moved'], true
         ],
         'redirected, another body' => [
            ['/landing 200 OK ok', '/turns 200 OK ok'], ['POST /landing y m', 'POST /turns x m', 'POST /turns y m'], true
         ],
         'redirected, another header' => [
            ['/landing 200 OK ok', '/turns 200 OK ok'], ['POST /landing x n', 'POST /turns x m', 'POST /turns x n'], true
         ],
         'asked again, limits' => [array_fill(0, 3, '/interim 200 OK ok'), array_fill(0, 3, 'GET /interim'), true],
         'asked again, redirects' => [
            ['/landing 200 OK ok', '/turns 200 OK ok'], ['GET /landing', 'GET /to-turns', 'GET /turns', 'GET /turns'], true
         ],
         'two connections' => [
            [
               '/pair 200 OK 000000', '/pair 200 OK 000000', '/pair 200 OK 000000',
               '/pair 200 OK 111111', '/pair 200 OK 111111', '/pair 200 OK 111111',
               '/pair-first 200 OK 000000', '/pair-first 200 OK 111111',
               '/pair-other 200 OK 000000', '/pair-other 200 OK 111111'
            ],
            [
               ...array_fill(0, 6, 'GET /pair'), ...array_fill(0, 2, 'GET /pair-other'),
               ...array_fill(0, 2, 'POST /pair-first x')
            ],
            true
         ],
      ];

      $Evidence = ['error' => ''];
      /** @var null|HTTP_Client_CLI $Client */
      $Client = null;
      $PID = 0;

      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Listener === false || $Pair === false) {
         throw new RuntimeException('could not create the mock origin');
      }
      $port = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock origin');
         }
         // @ Child: an origin that reports each request it reads (`method target body mark`) and
         //   answers by the target. The connections of a scenario are numbered from 0
         if ($PID === 0) {
            $Peers = [];
            $Held = [];
            $turns = 0;
            while (true) {
               $read = [$Listener, $Pair[1], ...$Peers];
               $write = $except = null;
               if ((int) @stream_select($read, $write, $except, 20) === 0) {
                  break;
               }
               foreach ($read as $Socket) {
                  if ($Socket === $Listener) {
                     $Peers[] = stream_socket_accept($Listener);

                     continue;
                  }
                  $input = @fread($Socket, 65_536);
                  // ? Another scenario begins
                  if ($Socket === $Pair[1]) {
                     $Peers = [];
                     $Held = [];
                     $turns = 0;
                     fwrite($Socket, '.');

                     break;
                  }
                  $number = array_search($Socket, $Peers, true);
                  if ($input === '' || $input === false) {
                     unset($Peers[$number]);
                     fclose($Socket);

                     continue;
                  }
                  [$head, $body] = explode("\r\n\r\n", $input, 2);
                  [$method, $target] = explode(' ', $head);
                  if (stripos($head, "\r\nExpect: 100-continue") !== false) {
                     fwrite($Socket, "HTTP/1.1 100 Continue\r\n\r\n");
                     $body = (string) fread($Socket, 65_536);
                  }
                  $mark = preg_match('/^X-Mark: (\S+)/m', $head, $matches) === 1 ? $matches[1] : '';
                  fwrite($Pair[1], trim("{$method} {$target} {$body} {$mark}") . "\n");

                  // # Two connections answered at the same time, half a body each in turn
                  if (str_starts_with($target, '/pair')) {
                     $Held[$number] = $Socket;
                     if (count($Held) === 2) {
                        foreach (["HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\n", ''] as $part) {
                           foreach ($Held as $index => $Peer) {
                              fwrite($Peer, $part . str_repeat((string) $index, 3));
                              usleep(5_000);
                           }
                        }
                        $Held = [];
                     }

                     continue;
                  }

                  fwrite($Socket, match ($target) {
                     '/mute', '/drop' => '',
                     '/invalid' => "HTTP/1.1 200 OK\r\nContent-Length: -1\r\n\r\n",
                     '/slow' => (static function (): string {
                        usleep(60_000);

                        return "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok";
                     })(),
                     '/moved' => "HTTP/1.1 307 Away\r\nLocation: /landing\r\nContent-Length: 0\r\n\r\n",
                     // # The first one leaves the closing to the client
                     '/close-held', '/close' => "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 2\r\n\r\nok",
                     '/until-close' => "HTTP/1.1 200 OK\r\n\r\nok",
                     '/to-turns' => "HTTP/1.1 307 Away\r\nLocation: /turns\r\nContent-Length: 0\r\n\r\n",
                     // # 1,120 bytes, with most of the interim answers one request may have
                     '/interim' => str_repeat("HTTP/1.1 102 -\r\n\r\n", 60) . "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
                     // # The second time, a redirect that sends the request again
                     '/turns' => ++$turns === 2
                        ? "HTTP/1.1 307 Away\r\nLocation: /landing\r\nContent-Length: 0\r\n\r\n"
                        : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
                     default => "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok"
                  });
                  if ($target === '/late') {
                     usleep(50_000);
                     fwrite($Socket, "HTTP/1.1 408 Request Timeout\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                  }
                  if ($target === '/drop' || $target === '/close' || $target === '/until-close' || $target === '/late') {
                     unset($Peers[$number]);
                     fclose($Socket);
                  }
               }
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         fclose($Listener);
         fclose($Pair[1]);
         $Pipe = $Pair[0];

         /**
          * Run a client until it has called back as often as expected, and nothing happens for a
          * while: `$Prepare` before the loop, `$Then` in each callback, with the number of the
          * callback, `$Again` once the loop has ended by itself, to run it a second time.
          */
         $Run = static function (
            string $scenario, Closure $Prepare, Closure $Then, null|Closure $Again = null
         ) use ($Expected, $port, $Pipe, &$Client): array {
            [$awaited, , $stays] = $Expected[$scenario] ?? [['once'], [], true];
            // ! What must not happen has this long to happen, after the timers of the scenario (0.1 s)
            $silence = str_contains($scenario, 'opened later') ? 0.25 : 0.1;
            pcntl_alarm(8);
            stream_set_blocking($Pipe, true);
            fwrite($Pipe, '.');
            fread($Pipe, 1);
            stream_set_blocking($Pipe, false);

            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $port));
            $answers = [];
            $stopped = false;
            $quiet = microtime(true) + 3;
            $Client->on(Events::ResponseReceive, static function ($Request, $Response) use (
               &$answers, &$quiet, $Client, $Then, $awaited, $stays, $silence
            ): void {
               // ? Something is still to come: another callback, or the end of the loop
               $quiet = microtime(true) + ($stays && count($answers) + 1 >= count($awaited) ? $silence : 3);
               $answers[] = trim("{$Request->URI} {$Response->code} {$Response->status} {$Response->Body->raw}");
               $Then($Client, count($answers), $Response);
            });
            $Prepare($Client);
            $Turn = static function () use (&$Turn, $Client, &$quiet, &$stopped): void {
               if (microtime(true) < $quiet) {
                  $Client->Event->defer(microtime(true) + 0.02, $Turn);

                  return;
               }
               $stopped = true;
               $Client->Event->loop = false; // @phpstan-ignore-line
            };
            $Turn();
            $Client->Event->loop = true; // @phpstan-ignore-line
            $Client->Event->loop();
            if ($Again !== null && $stopped === false) {
               $Again($Client);
               $Turn();
               $Client->Event->loop = true; // @phpstan-ignore-line
               $Client->Event->loop();
            }
            $Turn = null;
            pcntl_alarm(0);
            sort($answers);
            $requests = explode("\n", trim((string) stream_get_contents($Pipe)));
            sort($requests);
            // ! Whether the loop was still on when the time was up
            $result = [$answers, $requests, $stopped];
            $Client->abort();

            return $result;
         };
         $Nothing = static function (): void {};
         /** Prepare a POST and open connections for it. */
         $Open = static fn (int $connections = 1, string $target = '/first') => static function (HTTP_Client_CLI $Client) use ($connections, $target): void {
            $Client->request('POST', $target, [], 'x');
            for ($index = 0; $index < $connections; $index++) {
               $Client->connect();
            }
         };
         /** Ask once, in the first callback. */
         $Once = static fn (Closure $Ask) => static function (HTTP_Client_CLI $Client, int $number) use ($Ask): void {
            if ($number === 1) {
               $Ask($Client);
            }
         };

         // ## What is sent
         // # Nothing asked for: nothing sent
         $Evidence['nothing asked'] = $Run('nothing asked', $Open(2), $Nothing);
         // # Prepared after the connection was opened: sent when it answers
         foreach (['/first', '/until-close'] as $target) {
            $Evidence["prepared, {$target}"] = $Run("prepared, {$target}", static function (HTTP_Client_CLI $Client) use ($target): void {
               $Client->request('POST', $target, [], 'x');
               $Client->connect();
               $Client->request('POST', '/next', [], 'y');
            }, $Nothing);
         }
         // # The same, by a timer and by a hook, with the first request in flight
         $Evidence['prepared by a timer'] = $Run('prepared by a timer', static function (HTTP_Client_CLI $Client) use ($Open): void {
            $Open(target: '/slow')($Client);
            $Client->Event->defer(microtime(true) + 0.02, static function () use ($Client): void {
               $Client->request('POST', '/next', [], 'y');
            });
         }, $Nothing);
         $Evidence['prepared by a hook'] = $Run('prepared by a hook', static function (HTTP_Client_CLI $Client) use ($Open): void {
            $written = 0;
            $Client->on(Events::DataWrite, static function () use ($Client, &$written): void {
               if (++$written === 1) {
                  $Client->request('POST', '/next', [], 'y');
               }
            });
            $Open()($Client);
         }, $Nothing);
         // # Asked for by one of the callbacks: sent on that connection only
         $Evidence['asked once'] = $Run('asked once', $Open(2), $Once(static fn ($Client) => $Client->request('GET', '/next')));
         // # A connection opened later sends nothing that was sent before
         $Evidence['opened later'] = $Run('opened later', $Open(), $Once(static function ($Client): void {
            $Client->request('GET', '/next');
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client): void {
               $Client->connect();
            });
         }));
         // # The same, asked for again, by a callback of a connection that closes, after a connection
         //   the callback opened, and after another callback ran inside it
         $Later = static function (HTTP_Client_CLI $Client): void {
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client): void {
               $Client->connect();
            });
         };
         $Evidence['opened later, asked again'] = $Run('opened later, asked again', $Open(), static function (HTTP_Client_CLI $Client, int $number) use ($Later): void {
            if ($number < 3) {
               $Client->request('GET', '/next');
            }
            if ($number === 2) {
               $Later($Client);
            }
         });
         $Evidence['opened later, closed'] = $Run('opened later, closed', $Open(target: '/until-close'), $Once(static function ($Client) use ($Later): void {
            $Client->request('GET', '/next');
            $Later($Client);
         }));
         $Evidence['opened later, opened'] = $Run('opened later, opened', $Open(), $Once(static function ($Client) use ($Later): void {
            $Client->connect();
            $Client->request('GET', '/next');
            $Later($Client);
         }));
         $Evidence['opened later, failed inside'] = $Run('opened later, failed inside', static function (HTTP_Client_CLI $Client): void {
            $Client->request('GET', '/mute');
            $Client->connect();
            $Client->request('GET', '/first');
            $Client->connect();
         }, $Once(static function ($Client) use ($Later): void {
            $Connections = $Client->Connections->Connections;
            reset($Connections)->close();
            $Client->request('GET', '/next');
            $Later($Client);
         }));
         // # Prepared by a timer, after a callback: for every connection opened from then on
         $Evidence['prepared later'] = $Run('prepared later', $Open(), $Once(static function ($Client): void {
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client): void {
               $Client->request('GET', '/next');
               $Client->connect();
               $Client->connect();
            });
         }));
         $Evidence['opened later, nothing asked'] = $Run('opened later, nothing asked', $Open(), $Once(static function ($Client): void {
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client): void {
               $Client->connect();
            });
         }));
         // # Opened by the callback: it takes what the callback asked for before or, with nothing
         //   asked for, the request the answer was for
         $Evidence['asked, then opened'] = $Run('asked, then opened', $Open(), $Once(static function ($Client): void {
            $Client->request('POST', '/next', [], 'y');
            $Client->connect();
         }));
         $Evidence['opened, then asked'] = $Run('opened, then asked', $Open(), $Once(static function ($Client): void {
            $Client->connect();
            $Client->request('POST', '/next', [], 'y');
         }));
         $Evidence['asked, opened, asked again'] = $Run('asked, opened, asked again', $Open(), $Once(static function ($Client): void {
            $Client->request('GET', '/next');
            $Client->connect();
            $Client->request('GET', '/next');
         }));

         // ## The connection that answered closes
         foreach (['/close', '/until-close'] as $target) {
            $Evidence[$target] = $Run($target, $Open(target: $target), $Once(static fn ($Client) => $Client->request('GET', '/next')));
            $Evidence["{$target}, nothing asked"] = $Run("{$target}, nothing asked", $Open(target: $target), $Nothing);
            $Evidence["{$target}, opened"] = $Run("{$target}, opened", $Open(target: $target), $Once(static fn ($Client) => $Client->connect()));
         }
         $Evidence['/close-held, nothing asked'] = $Run('/close-held, nothing asked', $Open(target: '/close-held'), $Nothing);
         // # Opened later: the request of the answer whose connection closed is sent again
         $Evidence['/close, opened later'] = $Run('/close, opened later', static function (HTTP_Client_CLI $Client) use ($Open): void {
            $Open(target: '/mute')($Client);
            $Open(target: '/close')($Client);
         }, $Once($Later));
         // # Closed by the callback
         $Evidence['closed by the callback'] = $Run('closed by the callback', $Open(), $Once(static function ($Client): void {
            foreach ($Client->Connections->Connections as $Connection) {
               $Connection->close();
            }
            $Client->request('GET', '/next');
         }));
         // # Closed by the origin after the answer, with bytes nobody asked for before: no other callback
         $Evidence['closed when idle'] = $Run('closed when idle', $Open(target: '/late'), $Nothing);

         // # Another request prepared while the client dials for the one asked for: sent after it
         $Evidence['prepared during a dial'] = $Run('prepared during a dial', static function (HTTP_Client_CLI $Client) use ($Open, $port): void {
            $dials = 0;
            $Client->Resolution = static function () use ($Client, &$dials): array {
               if (++$dials === 2) {
                  $Client->request('POST', '/next', [], 'y');
               }

               return ['127.0.0.1'];
            };
            $Client->configure(new HTTP_Client_CLI\Configs(host: 'origin.test', port: $port));
            $Open(target: '/close')($Client);
         }, $Once(static fn ($Client) => $Client->request('GET', '/next')));

         // ## A failure: what its callback asks for waits for `connect()`
         $Evidence['failed'] = $Run('failed', $Open(target: '/invalid'), $Once(static fn ($Client) => $Client->request('GET', '/next')));
         $Evidence['failed, opened'] = $Run('failed, opened', $Open(target: '/invalid'), $Once(static function ($Client): void {
            $Client->request('GET', '/next');
            $Client->connect();
         }));
         // # Later: what the callback asked for, and not the request that failed
         $Evidence['failed, opened later'] = $Run('failed, opened later', static function (HTTP_Client_CLI $Client) use ($Open): void {
            $Open()($Client);
            $Open(target: '/invalid')($Client);
         }, static function (HTTP_Client_CLI $Client, int $number, $Response) use ($Later): void {
            if ($Response->code === 0) {
               $Client->request('GET', '/next');
               $Later($Client);
            }
         });
         // # With nothing asked for, `connect()` tries the same request again
         $Evidence['failed, tried again'] = $Run('failed, tried again', $Open(target: '/invalid'), $Once(static fn ($Client) => $Client->connect()));
         // # The callback closes the connection of the answer that failed: nothing is left to wait for
         $Evidence['failed, closed'] = $Run('failed, closed', $Open(target: '/invalid'), $Once(static function ($Client): void {
            foreach ($Client->Connections->Connections as $Connection) {
               $Connection->close();
            }
         }));
         // # The callback closes the other connection too, which leaves nothing pending, and then opens one
         foreach (['/invalid', '/drop'] as $target) {
            $Evidence["failed, all closed, opened, {$target}"] = $Run("failed, all closed, opened, {$target}", static function (HTTP_Client_CLI $Client) use ($Open, $target): void {
               $Open()($Client);
               $Open(target: $target)($Client);
            }, static function (HTTP_Client_CLI $Client, int $number, $Response): void {
               if ($Response->code === 0) {
                  foreach ($Client->Connections->Connections as $Connection) {
                     $Connection->close();
                  }
                  $Client->request('GET', '/next');
                  $Client->connect();
               }
            });
         }
         // # Inside the callback of an answer, which closes the connection of the other request:
         //   what the inner callback asks for goes on the connection that answered
         $Evidence['failed inside'] = $Run('failed inside', static function (HTTP_Client_CLI $Client): void {
            $Client->request('GET', '/mute');
            $Client->connect();
            $Client->request('GET', '/first');
            $Client->connect();
         }, static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number === 1) {
               $Connections = $Client->Connections->Connections;
               reset($Connections)->close();
            }
            else if ($number === 2) {
               $Client->request('GET', '/next');
            }
         });

         // # The same, and the inner callback opens a connection: it sends what the outer one asked for
         $Evidence['opened inside'] = $Run('opened inside', static function (HTTP_Client_CLI $Client): void {
            $Client->request('GET', '/mute');
            $Client->connect();
            $Client->request('GET', '/first');
            $Client->connect();
         }, static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number === 1) {
               $Connections = $Client->Connections->Connections;
               $Client->request('POST', '/next', [], 'y');
               reset($Connections)->close();
            }
            else if ($number === 2) {
               $Client->connect();
            }
         });

         // ## `abort()` in the callback
         $Evidence['asked, then aborted'] = $Run('asked, then aborted', $Open(), $Once(static function ($Client): void {
            $Client->request('GET', '/next');
            $Client->abort();
         }));
         // # The one asked for stays for the next connection, opened when the loop has ended; one that
         //   was sent does not
         $Connect = static fn (HTTP_Client_CLI $Client) => $Client->connect();
         $Evidence['asked, aborted, opened later'] = $Run('asked, aborted, opened later', $Open(), $Once(static function ($Client): void {
            $Client->request('GET', '/next');
            $Client->abort();
         }), $Connect);
         $Evidence['aborted, opened later'] = $Run('aborted, opened later', $Open(), $Once(static fn ($Client) => $Client->abort()), $Connect);
         // # The one asked for before stays for the connection the callback opens
         $Evidence['asked, aborted, opened'] = $Run('asked, aborted, opened', $Open(), $Once(static function ($Client): void {
            $Client->request('GET', '/next');
            $Client->abort();
            $Client->connect();
         }));
         $Evidence['aborted, then asked'] = $Run('aborted, then asked', $Open(2), $Once(static function ($Client): void {
            $Client->abort();
            $Client->request('GET', '/next');
         }));
         $Evidence['aborted, asked, opened later'] = $Run('aborted, asked, opened later', $Open(), $Once(static function ($Client): void {
            $Client->abort();
            $Client->request('GET', '/next');
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client): void {
               $Client->connect();
            });
         }));
         $Evidence['aborted, asked again'] = $Run('aborted, asked again', $Open(), static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number === 2) {
               $Client->abort();
            }
            if ($number < 3) {
               $Client->request('GET', '/next');
            }
         });
         // # An answer already delivered is not a request to abandon
         $Kept = null;
         $Run('delivered', $Open(), static function (HTTP_Client_CLI $Client, int $number, $Response) use (&$Kept): void {
            $Kept = $Response;
         });
         $Evidence['delivered, then aborted'] = "{$Kept?->code} {$Kept?->Body->raw}";

         // ## What a request carries
         // # The same target again, with no header nor body: not the ones of the request before
         $Evidence['asked again, bare'] = $Run('asked again, bare', $Open(), static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number < 3) {
               $Client->request('POST', '/next', [], $number === 1 ? 'y' : null);
            }
         });
         // # The body goes after a 100 Continue: of the first request of a connection, and of the same
         //   one asked again
         $Expecting = static function (HTTP_Client_CLI $Client): void {
            $Client->request('POST', '/up', ['Expect' => '100-continue'], 'z');
         };
         $Evidence['expected'] = $Run('expected', static function (HTTP_Client_CLI $Client) use ($Expecting): void {
            $Expecting($Client);
            $Client->connect();
         }, $Once($Expecting));
         // # A redirect that keeps the method sends the body of its own request again: the first one
         //   of a connection, and one for the target of the request before
         $Evidence['redirected'] = $Run('redirected', static function (HTTP_Client_CLI $Client): void {
            $Client->request('POST', '/turns', ['X-Mark' => 'm'], 'x');
            $Client->connect();
            $Client->connect();
         }, $Nothing);
         // # Asked for again while the redirect is followed: the target asked for, not the one of the
         //   redirect
         $written = 0;
         $Evidence['redirected, asked meanwhile'] = $Run('redirected, asked meanwhile', static function (HTTP_Client_CLI $Client) use (&$written): void {
            $Client->on(Events::DataWrite, static function () use ($Client, &$written): void {
               if (++$written === 3) {
                  $Client->request('GET', '/moved');
               }
            });
            $Client->request('GET', '/moved');
            $Client->connect();
         }, $Once(static fn ($Client) => $Client->request('GET', '/moved')));
         foreach (['another body' => ['y', 'm'], 'another header' => ['x', 'n']] as $how => [$body, $mark]) {
            $Evidence["redirected, {$how}"] = $Run("redirected, {$how}", static function (HTTP_Client_CLI $Client): void {
               $Client->request('POST', '/turns', ['X-Mark' => 'm'], 'x');
               $Client->connect();
            }, $Once(static function ($Client) use ($body, $mark): void {
               $Client->request('POST', '/turns', ['X-Mark' => $mark], $body);
            }));
         }

         // # The same request again on its connection starts every limit over: the bytes and the interim
         //   answers it may take, and the redirects it may follow
         $Evidence['asked again, limits'] = $Run('asked again, limits', static function (HTTP_Client_CLI $Client): void {
            $Client->maxResponseBytes = 2_000;
            $Client->request('GET', '/interim');
            $Client->connect();
         }, static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number < 3) {
               $Client->request('GET', '/interim');
            }
         });
         $Evidence['asked again, redirects'] = $Run('asked again, redirects', static function (HTTP_Client_CLI $Client): void {
            $Client->maxRedirects = 1;
            $Client->request('GET', '/to-turns');
            $Client->connect();
         }, $Once(static fn ($Client) => $Client->request('GET', '/turns')));

         // ## Two connections that ask for the same requests keep their answers apart
         $targets = ['/pair', '/pair', '/pair-other', '/pair'];
         $asked = 0;
         $Evidence['two connections'] = $Run('two connections', $Open(2, '/pair-first'), static function (HTTP_Client_CLI $Client) use ($targets, &$asked): void {
            $target = $targets[intdiv($asked++, 2)] ?? null;
            if ($target !== null) {
               $Client->request('GET', $target);
            }
         });
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         // ! Before the handler goes: a pending alarm would end the runner
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $Alarm);
         $Client?->abort();
         if ($PID > 0) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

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
