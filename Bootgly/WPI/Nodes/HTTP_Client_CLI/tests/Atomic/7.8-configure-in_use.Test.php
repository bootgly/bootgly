<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;


/**
 * `configure()` may come from a callback, a timer or another Fiber, with the client in the middle
 * of something: an event-driven connection that has just answered, a dial that waits, a
 * synchronous call. No request goes, credentials included, to an origin it was not made for, and
 * the origin configured last is the one the client keeps.
 */
return new Test(
   description: 'It should keep each request on its origin when the client is configured for another one while in use',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,int> $PIDs */
      $PIDs = [];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];

      // ! The origins, bound before any of them is forked: one knows the port of another.
      //   `T` speaks TLS, and `H` too, which prefers HTTP/2 to HTTP/1.1
      $PEM = (require __DIR__ . '/fixtures/certificate.php')();
      $loose = ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true];
      $Listeners = [];
      $ports = [];
      $Pipes = [];
      foreach (['A', 'B', 'C', 'T', 'H'] as $name) {
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(match ($name) {
               'T' => ['ssl' => ['local_cert' => $PEM]],
               'H' => ['ssl' => ['local_cert' => $PEM, 'alpn_protocols' => 'h2,http/1.1']],
               default => []
            })
         );
         if ($Listener === false) {
            throw new RuntimeException('could not create the mock origin');
         }
         $Listeners[$name] = $Listener;
         $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);
      }
      // ! A port nobody listens on
      $Free = stream_socket_server('tcp://127.0.0.1:0');
      $free = (int) substr((string) strrchr((string) stream_socket_get_name($Free, false), ':'), 1);
      fclose($Free);

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         foreach ($Listeners as $name => $Listener) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $PID = pcntl_fork();
            if ($Pair === false || $PID === -1) {
               throw new RuntimeException('could not fork the mock origin');
            }
            // @ Child: an origin that reports each request it reads (`target:authorization`),
            //   answers it with its own name (`/mute` never, `/away` with a redirect to `/mute`
            //   of `B`, `/held` with one to `/landing` of `B` when the parent says so, `/turn` with
            //   one of its own, `/chain` with one to `/again` of `B`, which closes and sends the
            //   client to its own `/landing`, `/return` with one to `/back` of `B`, which sends the
            //   client to `/landing` of `A`, `/named` with one to `B` by a name) and keeps every
            //   connection but the one of `/again` and of `/bye`, whose answer ends with it
            if ($PID === 0) {
               $Peers = [];
               while (true) {
                  $read = [$Listener, ...$Peers];
                  $write = $except = null;
                  if ((int) @stream_select($read, $write, $except, 20) === 0) {
                     break;
                  }
                  foreach ($read as $Socket) {
                     if ($Socket === $Listener) {
                        $Peer = stream_socket_accept($Listener);
                        if (($name === 'T' || $name === 'H') && @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                           continue;
                        }
                        $Peers[] = $Peer;

                        continue;
                     }
                     $input = @fread($Socket, 65_536);
                     if ($input === '' || $input === false) {
                        unset($Peers[array_search($Socket, $Peers, true)]);
                        fclose($Socket);

                        continue;
                     }
                     $target = explode(' ', $input)[1] ?? '?';
                     $credential = preg_match('/^Authorization: (\S+)/mi', $input, $matches) === 1 ? $matches[1] : '';
                     fwrite($Pair[1], "{$target}:{$credential}\n");
                     if ($target === '/mute') {
                        continue;
                     }
                     if ($target === '/held') {
                        fread($Pair[1], 1);
                     }
                     $away = match ($target) {
                        '/away' => "http://127.0.0.1:{$ports['B']}/mute",
                        '/held' => "http://127.0.0.1:{$ports['B']}/landing",
                        '/chain' => "http://127.0.0.1:{$ports['B']}/again",
                        '/named' => "http://leg.test:{$ports['B']}/landing",
                        '/return' => "http://127.0.0.1:{$ports['B']}/back",
                        '/back' => "http://127.0.0.1:{$ports['A']}/landing",
                        '/turn', '/again' => '/landing',
                        default => ''
                     };
                     $connection = $target === '/again' ? 'close' : 'keep-alive';
                     // ! The protocol TLS agreed on is a part of the answer
                     $body = $name . (stream_get_meta_data($Socket)['crypto']['alpn_protocol'] ?? '');
                     $length = strlen($body);
                     fwrite($Socket, match (true) {
                        $away !== '' => "HTTP/1.1 307 Away\r\nLocation: {$away}\r\nConnection: {$connection}\r\nContent-Length: 0\r\n\r\n",
                        $target === '/bye' => "HTTP/1.1 200 OK\r\n\r\n{$body}",
                        default => "HTTP/1.1 200 OK\r\nContent-Length: {$length}\r\n\r\n{$body}"
                     });
                     if ($target === '/again' || $target === '/bye') {
                        unset($Peers[array_search($Socket, $Peers, true)]);
                        fclose($Socket);
                     }
                  }
               }

               posix_kill(posix_getpid(), SIGKILL);
            }

            // @ Parent
            $PIDs[] = $PID;
            fclose($Pair[1]);
            stream_set_blocking($Pair[0], false);
            $Pipes[$name] = $Pair[0];
         }
         foreach ($Listeners as $Listener) {
            fclose($Listener);
         }

         $Point = static function (HTTP_Client_CLI $Client, string|int $origin, int $min = 0, int $workers = 0) use ($ports, $loose): void {
            $Client->configure(new HTTP_Client_CLI\Configs(
               host: '127.0.0.1',
               port: is_int($origin) ? $origin : $ports[$origin],
               workers: $workers,
               secure: $origin === 'T' || $origin === 'H' ? $loose : null,
               pool: ['min' => $min, 'max' => 2]
            ));
         };
         /** A client that owns its loop. */
         $Own = static function () use (&$Clients): HTTP_Client_CLI {
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Client->timeout = 3;
            $Client->connectTimeout = 3;
            $Clients[] = $Client;

            return $Client;
         };
         $Show = static fn ($Response): string => trim("{$Response->code} {$Response->status} {$Response->Body->raw}");
         /** What each origin read since the last call: only the ones that read something. */
         $Read = static fn (): array => array_filter(array_map(
            static fn ($Pipe): string => str_replace("\n", ' ', trim((string) stream_get_contents($Pipe))), $Pipes
         ));
         /** A request with the credential of the origin it is made for. */
         $Ask = static fn (HTTP_Client_CLI $Client, string $target, string $credential, string $method = 'GET') => $Client->request(
            $method, $target, ['Authorization' => $credential], $method === 'POST' ? 'x' : null
         );

         // ## Event-driven
         /** Run a client whose callback calls `$Then` after each answer but the one of `/two`, until a bit after the last one. */
         $Listen = static function (Closure $Then, null|Closure $Before = null, int $connections = 1) use ($Own, $Point, $Ask, $Show, $Read): array {
            pcntl_alarm(8);
            $Client = $Own();
            $answers = [];
            $Stop = static function (float $delay) use ($Client): void {
               $Client->Event->defer(microtime(true) + $delay, static function () use ($Client): void {
                  $Client->Event->loop = false; // @phpstan-ignore-line
               });
            };
            $Client->on(Events::ResponseReceive, static function ($Request, $Response) use (&$answers, $Client, $Then, $Show, $Stop): void {
               $answers[] = "{$Request->URI} {$Show($Response)}";
               if ($Request->URI !== '/two') {
                  $Then($Client);
               }
               $Stop(0.2);
            });
            if ($Before !== null) {
               $Before($Client);
            }
            else {
               $Point($Client, 'A');
               $Ask($Client, '/one', 'of-A');
            }
            for ($index = 0; $index < $connections; $index++) {
               $Client->connect();
            }
            $Stop(2);
            $Client->Event->loop = true; // @phpstan-ignore-line
            $Client->Event->loop();
            pcntl_alarm(0);
            sort($answers);
            $result = [$answers, $Read(), count($Client->Connections->Connections)];
            $Client->abort();

            return $result;
         };

         // # The next request goes to the origin configured, on a connection of its own
         $Evidence['callback'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Point($Client, 'B');
            $Ask($Client, '/two', 'of-B');
         });
         // # Each connection of the client moves when it answers
         $Evidence['two connections'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point): void {
            $Point($Client, 'B');
            $Client->request('GET', '/two');
         }, connections: 2);
         // # The same target with no header: not the request of the previous origin again
         $asked = false;
         $Evidence['same target'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, &$asked): void {
            // ? Once: the answer to this target comes here too
            if ($asked) {
               return;
            }
            $asked = true;
            $Point($Client, 'B');
            $Client->request('GET', '/one');
         });
         // # The callback opens the new connection itself: sent once
         $Evidence['own connect'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Point($Client, 'B');
            $Ask($Client, '/two', 'of-B', 'POST');
            $Client->connect();
         });
         // # No request is asked for: none is sent
         $Evidence['no request'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point): void {
            $Point($Client, 'B');
         });
         // # Nobody listens there: the callback knows
         $Evidence['refused'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask, $free): void {
            $Point($Client, $free);
            $Ask($Client, '/two', 'of-B');
         });
         // # The handshake fails there, and the connection that answered is gone: what the callback of
         //   the failure asks for, on a third origin, is sent by the connection it opens
         $answered = 0;
         $Evidence['handshake refused'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask, $ports, &$answered): void {
            if (++$answered === 1) {
               $Client->configure(new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $ports['T'], secure: []));
               $Ask($Client, '/strict', 'of-T');
            }
            else {
               $Point($Client, 'B');
               $Ask($Client, '/two', 'of-B');
               $Client->connect();
            }
         }, static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Point($Client, 'A');
            $Ask($Client, '/bye', 'of-A');
         });
         // # The callback asks before it configures: made for the previous origin, sent nowhere
         $Evidence['asked, then configured'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Ask($Client, '/two', 'of-A');
            $Point($Client, 'B');
         });
         // # The connect hook prepares a request of its own: a connection the client dials sends the
         //   one the callback asked for, and one the callback opens sends the one of the hook
         foreach (['connect hook, prepares' => false, 'connect hook, own connect' => true] as $scenario => $own) {
            $asked = false;
            $Evidence[$scenario] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask, $own, &$asked): void {
               // ? Once: the answer to the request of the hook comes here too
               if ($asked) {
                  return;
               }
               $asked = true;
               $Point($Client, 'B');
               $Ask($Client, '/two', 'of-B', 'POST');
               if ($own) {
                  $Client->connect();
               }
            }, static function (HTTP_Client_CLI $Client) use ($Point): void {
               $Client->on(Events::ClientConnect, static function () use ($Client): void {
                  $Client->request('GET', '/hello');
               });
               $Point($Client, 'A');
               $Client->request('GET', '/hello');
            });
         }
         // # The callback opens a connection and asks for nothing: it sends what the hook prepares, and
         //   takes the place of the one of the previous origin
         $Evidence['connect hook, nothing asked'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point): void {
            $Point($Client, 'B');
            $Client->connect();
         }, static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $begun = false;
            $Client->on(Events::ClientConnect, static function () use ($Client, &$begun): void {
               if ($begun) {
                  $Client->request('GET', '/two');
               }
               $begun = true;
            });
            $Point($Client, 'A');
            $Ask($Client, '/one', 'of-A');
         });
         // # The hook of a connection the callback opens configures another origin: what the callback
         //   asked for before was for the previous one
         $Evidence['connect hook, configures'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Ask): void {
            $Ask($Client, '/two', 'of-A');
            $Client->connect();
         }, static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $begun = false;
            $Client->on(Events::ClientConnect, static function () use ($Client, $Point, &$begun): void {
               if ($begun) {
                  $Point($Client, 'B');
               }
               $begun = true;
            });
            $Point($Client, 'A');
            $Ask($Client, '/one', 'of-A');
         });
         // # An origin that prefers HTTP/2, configured before the client is event-driven or after:
         //   this mode speaks HTTP/1.1 only, and offers nothing else
         $Evidence['HTTP/2 origin'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Point($Client, 'H');
            $Ask($Client, '/two', 'of-H');
         });
         $Client = $Own();
         $Point($Client, 'H');
         $body = '';
         $Client->on(Events::ResponseReceive, static function ($Request, $Response) use ($Client, &$body): void {
            $body = $Response->Body->raw;
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Ask($Client, '/one', 'of-H');
         $Client->connect();
         $Client->Event->defer(microtime(true) + 2, static function () use ($Client): void {
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Client->Event->loop = true; // @phpstan-ignore-line
         $Client->Event->loop();
         $Evidence['HTTP/2 origin, configured before'] = [$body, $Read()];

         // # The same origin configured again keeps the connection
         $Evidence['same origin'] = $Listen(static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Before = $Client->Connections->Connections;
            $Point($Client, 'A');
            $Ask($Client, '/two', 'of-A');
            $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client, $Before): void {
               if ($Client->Connections->Connections !== $Before) {
                  throw new RuntimeException('the connection was not kept');
               }
            });
         });
         $Stop = static function (HTTP_Client_CLI $Client): void {
            $Client->Event->loop = false; // @phpstan-ignore-line
         };
         // # Configured while the request is in flight: the redirect it gets is not followed
         $Evidence['redirect in flight'] = $Listen($Stop, static function (HTTP_Client_CLI $Client) use ($Point, $Ask, $Pipes): void {
            $Point($Client, 'A');
            $Ask($Client, '/held', 'of-A');
            $Turn = static function () use (&$Turn, $Client, $Pipes, $Point): void {
               // ? Not read by the origin yet
               if ((string) stream_get_contents($Pipes['A']) === '') {
                  $Client->Event->defer(microtime(true) + 0.01, $Turn);

                  return;
               }
               $Point($Client, 'B');
               fwrite($Pipes['A'], 'x');
               $Turn = null;
            };
            $Client->Event->defer(microtime(true) + 0.01, $Turn);
         });
         // # Configured by the redirect policy, on a hop that keeps the connection: not followed
         $Turn = static function (HTTP_Client_CLI $Client) use ($Point): void {
            $Client->Redirection = static function () use ($Client, $Point): bool {
               $Point($Client, 'B');

               return true;
            };
         };
         $Evidence['policy'] = $Listen($Stop, static function (HTTP_Client_CLI $Client) use ($Point, $Ask, $Turn): void {
            $Turn($Client);
            $Point($Client, 'A');
            $Ask($Client, '/turn', 'of-A');
         });
         foreach (['policy, synchronous' => false, 'policy, batch' => true] as $scenario => $batch) {
            pcntl_alarm(8);
            $Client = $Own();
            $Turn($Client);
            $Point($Client, 'A');
            if ($batch) {
               $Client->batch();
            }
            $Response = $Ask($Client, '/turn', 'of-A');
            $Client->drain();
            $Next = $Ask($Client, '/next', 'of-B');
            $Evidence[$scenario] = [$Response->code, $Show($Next), $Read()];
            $Client->abort();
            pcntl_alarm(0);
         }
         // # Prepared for one origin, and another configured before the connection
         $Evidence['prepared'] = $Listen($Stop, static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Point($Client, 'A');
            $Ask($Client, '/one', 'of-A');
            $Point($Client, 'B');
         });
         // # Prepared before the first origin is configured: it is for that one
         $Evidence['prepared first'] = $Listen($Stop, static function (HTTP_Client_CLI $Client) use ($Point, $Ask): void {
            $Ask($Client, '/one', 'of-A');
            $Point($Client, 'A');
         });
         // # Configured by the connect hook: that connection is not used
         $sockets = [];
         $Evidence['connect hook'] = $Listen($Stop, static function (HTTP_Client_CLI $Client) use ($Point, $Ask, &$sockets): void {
            $moved = false;
            $Client->on(Events::ClientConnect, static function () use ($Client, $Point, $Ask, &$moved): void {
               if ($moved === false) {
                  $moved = true;
                  $Point($Client, 'B');
                  $Ask($Client, '/three', 'of-B');
               }
            });
            $Point($Client, 'A');
            $Ask($Client, '/one', 'of-A');
            $sockets[] = $Client->connect();
         });
         $Evidence['connect hook'][] = $sockets;
         // # Closed by the connect hook: nothing is sent on it, and the next one sends the request
         $sockets = [];
         $Evidence['connect hook, closes'] = $Listen($Stop, static function (HTTP_Client_CLI $Client) use ($Point, $Ask, &$sockets): void {
            $closed = false;
            $Client->on(Events::ClientConnect, static function ($Socket, $Connection) use (&$closed): void {
               if ($closed === false) {
                  $closed = true;
                  $Connection->close();
               }
            });
            $Point($Client, 'A');
            $Ask($Client, '/one', 'of-A');
            $sockets[] = $Client->connect();
            $sockets[] = (fn (): int => count($this->pendingRequests))->call($Client);
         });
         $Evidence['connect hook, closes'][] = $sockets;

         // ## A dial that waits, in a Fiber of the host
         $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         /** An embedded client: `$Parked` is called before each wait, `$Resumed` after it. */
         $Embed = static function (null|Closure $Parked = null, null|Closure $Resumed = null) use ($Host, &$Clients): HTTP_Client_CLI {
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
            $Client->react($Host->Event);
            $Client->schedule(static function (mixed $value = null) use ($Client, $Parked, $Resumed): mixed {
               if ($Parked !== null) {
                  $Parked($Client, $value);
               }
               $result = Fiber::suspend($value);
               if ($Resumed !== null) {
                  $Resumed($Client);
               }

               return $result;
            });
            $Client->timeout = 3;
            $Client->connectTimeout = 3;
            $Clients[] = $Client;

            return $Client;
         };
         /** Run the job in a Fiber of the host, until it ends. */
         $Run = static function (Closure $Job) use ($Host): mixed {
            pcntl_alarm(8);
            $Event = $Host->Event;
            $result = null;
            $Fiber = new Fiber(static function () use ($Job, &$result): void {
               try {
                  $result = $Job();
               }
               catch (Throwable $Throwable) {
                  $result = $Throwable::class . ": {$Throwable->getMessage()}";
               }
            });
            $value = $Fiber->start();
            if ($Fiber->isTerminated() === false) {
               $Event->schedule($Fiber, $value); // @phpstan-ignore-line
            }
            $Turn = static function () use (&$Turn, $Fiber, $Event): void {
               if ($Fiber->isTerminated()) {
                  $Event->loop = false; // @phpstan-ignore-line

                  return;
               }
               $Event->defer(microtime(true) + 0.01, $Turn);
            };
            $Turn();
            $Event->loop = true; // @phpstan-ignore-line
            $Event->loop();
            $Turn = null;
            pcntl_alarm(0);

            return $result;
         };

         // # During the TLS handshake, of the dial of a request or of the warm-up of the pool:
         //   what may be repeated is not, either
         foreach (['GET', 'POST'] as $method) {
            foreach (['handshake' => 0, 'warm-up' => 1] as $stage => $min) {
               $moved = false;
               $Client = $Embed(static function (HTTP_Client_CLI $Client, mixed $value) use ($Point, &$moved): void {
                  if ($moved === false && $value instanceof Readiness && $value->flag === Scheduler::SCHEDULE_READ) {
                     $moved = true;
                     $Point($Client, 'B');
                  }
               });
               $Point($Client, 'T', $min);
               $Client->maxRetries = 2;
               $Client->retryDelay = 0.01;
               $Evidence["{$stage}, {$method}"] = $Run(static function () use ($Client, $Ask, $Show, $Read, $method): array {
                  $Response = $Ask($Client, '/dialed', 'of-T', $method);
                  $Next = $Ask($Client, '/next', 'of-B');

                  return [$Show($Response), $Show($Next), $Read()];
               });
               $Client->abort();
            }
         }
         // # The same origin, configured during the handshake: the request keeps its way
         $moved = false;
         $Client = $Embed(static function (HTTP_Client_CLI $Client, mixed $value) use ($Point, &$moved): void {
            if ($moved === false && $value instanceof Readiness && $value->flag === Scheduler::SCHEDULE_READ) {
               $moved = true;
               $Point($Client, 'T');
            }
         });
         $Point($Client, 'T');
         $Evidence['handshake, same origin'] = $Run(static function () use ($Client, $Ask, $Show, $Read): array {
            return [$Show($Ask($Client, '/dialed', 'of-T')), $Read()];
         });
         $Client->abort();

         // # During the lookup of the name
         $Client = $Own();
         $Client->Resolution = static function () use ($Client, $Point): array {
            $Point($Client, 'B');

            return ['127.0.0.1'];
         };
         $Client->configure(new HTTP_Client_CLI\Configs(host: 'origin.test', port: $ports['A']));
         $Response = $Ask($Client, '/dialed', 'of-A');
         $Next = $Ask($Client, '/next', 'of-B');
         $Evidence['lookup'] = [$Show($Response), $Show($Next), $Read()];
         // # Another request, made during that lookup as a signal handler would: each connection sends
         //   the one it was opened for
         $Nested = null;
         $Client = $Own();
         $begun = false;
         $Client->Resolution = static function () use ($Client, $Ask, &$Nested, &$begun): array {
            if ($begun === false) {
               $begun = true;
               $Nested = $Ask($Client, '/nested', 'of-A');
            }

            return ['127.0.0.1'];
         };
         $Client->configure(new HTTP_Client_CLI\Configs(host: 'origin.test', port: $ports['A'], pool: ['min' => 0, 'max' => 2]));
         $Response = $Ask($Client, '/dialed', 'of-A');
         $Evidence['nested'] = [$Show($Response), $Show($Nested), $Read()];

         // ## While the leg of a redirect opens its connection, by a name
         foreach ([
            // # A request with the credential of the origin configured, whose own answer would be a
            //   redirect: not sent to the target of the redirect, and the client goes back
            'leg, asked' => static fn (HTTP_Client_CLI $Client) => $Ask($Client, '/again', 'of-A'),
            // # The same after `abort()`: the client is at the origin configured again
            'leg, aborted' => static function (HTTP_Client_CLI $Client) use ($Ask) {
               $Client->abort();

               return $Ask($Client, '/nested', 'of-A');
            },
            // # The very origin of the leg is configured: the request of the previous one ends
            'leg, configured there' => static function (HTTP_Client_CLI $Client) use ($Ask, $ports) {
               $Client->configure(new HTTP_Client_CLI\Configs(host: 'leg.test', port: $ports['B']));

               return $Ask($Client, '/nested', 'of-B');
            }
         ] as $scenario => $During) {
            pcntl_alarm(8);
            $Nested = null;
            $begun = false;
            $Client = $Own();
            $Client->Resolution = static function () use ($Client, $During, &$Nested, &$begun): array {
               if ($begun === false) {
                  $begun = true;
                  $Nested = $During($Client);
               }

               return ['127.0.0.1'];
            };
            $Point($Client, 'A');
            $Response = $Ask($Client, '/named', 'of-A', 'POST');
            $Next = $Ask($Client, '/next', 'the-next');
            $Evidence[$scenario] = [$Show($Response), $Show($Nested), $Show($Next), $Read()];
            $Client->abort();
            pcntl_alarm(0);
         }

         // ## A synchronous call that waits
         /** Point the client at an origin once another one has read a request. */
         $Watch = static function (HTTP_Client_CLI $Client, string $reader, string $origin) use ($Pipes, $Point): void {
            $Turn = static function () use (&$Turn, $Client, $Pipes, $Point, $reader, $origin): void {
               if ((string) stream_get_contents($Pipes[$reader]) === '') {
                  $Client->Event->defer(microtime(true) + 0.01, $Turn);

                  return;
               }
               $Point($Client, $origin);
               $Turn = null;
            };
            $Client->Event->defer(microtime(true) + 0.01, $Turn);
         };

         // # For its answer, on the loop of the client and on the one of a host; then on the leg of
         //   a redirect, configured for a third origin, or for the very one the redirect went to.
         //   (The loop of the client forgets its timers when the redirect stops it)
         foreach ([
            'waiting' => [$Own, '/mute', 'A', 'C'],
            'waiting, embedded' => [$Embed, '/mute', 'A', 'C'],
            'redirected' => [$Embed, '/away', 'B', 'C'],
            'redirected, there' => [$Embed, '/away', 'B', 'B']
         ] as $scenario => [$Open, $target, $reader, $origin]) {
            pcntl_alarm(8);
            $Client = $Open();
            $Point($Client, 'A');
            $Client->maxRetries = 1;
            $Client->retryDelay = 0.01;
            $Watch($Client, $reader, $origin);
            $Job = static function () use ($Client, $target, $origin, $Ask, $Show, $Read): array {
               $Response = $Ask($Client, $target, 'of-A');
               $Read();
               $Next = $Ask($Client, '/next', "of-{$origin}");

               return [$Show($Response), $Show($Next), $Read()];
            };
            $Evidence[$scenario] = $Open === $Own ? $Job() : $Run($Job);
            $Client->abort();
            pcntl_alarm(0);
         }

         // # Between the redirect and its leg: the Fiber that follows it has not run yet
         $decided = false;
         $Client = $Embed(Resumed: static function (HTTP_Client_CLI $Client) use ($Point, &$decided): void {
            if ($decided) {
               $decided = false;
               $Point($Client, 'C');
            }
         });
         $Client->Redirection = static function () use (&$decided): bool {
            $decided = true;

            return true;
         };
         $Point($Client, 'A');
         $Evidence['decided'] = $Run(static function () use ($Client, $Ask, $Show, $Read): array {
            $Response = $Ask($Client, '/away', 'of-A');
            $Next = $Ask($Client, '/next', 'of-C');

            return [$Show($Response), $Show($Next), $Read()];
         });
         $Client->abort();

         // # Two calls left on the leg of a redirect, the first one abandoned by `abort()`: its Fiber,
         //   collected later, does not take the client away from the second one
         pcntl_alarm(8);
         $Client = $Embed();
         $Point($Client, 'A');
         $Fibers = [];
         $places = [];
         foreach (['first', 'second'] as $call) {
            $Fiber = new Fiber(static function () use ($Client, $Ask): void {
               $Ask($Client, '/away', 'of-A');
            });
            $Fiber->start();
            // @@ Until it waits on the leg
            while (($Client->port === $ports['B'] && $Client->parked) === false) {
               $Host->Event->defer(microtime(true) + 0.01, static function () use ($Host): void {
                  $Host->Event->loop = false; // @phpstan-ignore-line
               });
               $Host->Event->loop = true; // @phpstan-ignore-line
               $Host->Event->loop();
               $Fiber->resume();
            }
            $Fibers[$call] = $Fiber;
            unset($Fiber);
            if ($call === 'first') {
               $Client->abort();
               $Client->unpark();
               $places[] = $Client->port === $ports['A'];
            }
         }
         unset($Fibers['first']);
         gc_collect_cycles();
         $places[] = $Client->port === $ports['B'];
         $Client->abort();
         $Client->unpark();
         unset($Fibers['second']);
         $places[] = $Client->port === $ports['A'];
         $Read();
         $Evidence['legs abandoned'] = $places;
         pcntl_alarm(0);

         // # Two hops, the second one on another connection of the same origin
         $Client = $Own();
         $Point($Client, 'A');
         $Response = $Ask($Client, '/chain', 'of-A');
         $Next = $Ask($Client, '/next', 'of-A');
         $Evidence['chained'] = [$Show($Response), $Show($Next), $Read()];
         // # Two hops, back to the origin configured: its connection stays in the pool
         $Client = $Own();
         $Point($Client, 'A');
         $Response = $Ask($Client, '/return', 'of-A');
         $Evidence['returned'] = [$Show($Response), $Client->Pool->created, $Read()];

         // # Nobody configures it: the origin comes back whole after the redirect
         $Client = $Own();
         $Point($Client, 'A', workers: 3);
         $Client->timeout = 0.2;
         $Response = $Ask($Client, '/away', 'of-A');
         $Next = $Ask($Client, '/next', 'of-A');
         $Evidence['restored'] = [
            $Show($Response), $Show($Next), $Read(), (fn (): int => $this->workers)->call($Client)
         ];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         // ! Before the handler goes: a pending alarm would end the runner
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $Alarm);
         unlink($PEM);
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         foreach ($PIDs as $PID) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $failed = '0 Connection Failed';
      $dialed = [$failed, '200 OK B', ['B' => '/next:of-B']];
      $Expected = [
         'callback' => [['/one 200 OK A', '/two 200 OK B'], ['A' => '/one:of-A', 'B' => '/two:of-B'], 1],
         'two connections' => [
            ['/one 200 OK A', '/one 200 OK A', '/two 200 OK B', '/two 200 OK B'],
            ['A' => '/one:of-A /one:of-A', 'B' => '/two: /two:'], 2
         ],
         'same target' => [['/one 200 OK A', '/one 200 OK B'], ['A' => '/one:of-A', 'B' => '/one:'], 1],
         'own connect' => [['/one 200 OK A', '/two 200 OK B'], ['A' => '/one:of-A', 'B' => '/two:of-B'], 1],
         'no request' => [['/one 200 OK A'], ['A' => '/one:of-A'], 1],
         'refused' => [['/one 200 OK A', "/two {$failed}"], ['A' => '/one:of-A'], 0],
         'handshake refused' => [
            ['/bye 200 OK A', "/strict {$failed}", '/two 200 OK B'], ['A' => '/bye:of-A', 'B' => '/two:of-B'], 1
         ],
         'asked, then configured' => [['/one 200 OK A'], ['A' => '/one:of-A'], 1],
         'connect hook, prepares' => [['/hello 200 OK A', '/two 200 OK B'], ['A' => '/hello:', 'B' => '/two:of-B'], 1],
         'connect hook, own connect' => [['/hello 200 OK A', '/hello 200 OK B'], ['A' => '/hello:', 'B' => '/hello:'], 1],
         'connect hook, nothing asked' => [['/one 200 OK A', '/two 200 OK B'], ['A' => '/one:of-A', 'B' => '/two:'], 1],
         'connect hook, configures' => [['/one 200 OK A'], ['A' => '/one:of-A'], 1],
         'HTTP/2 origin' => [['/one 200 OK A', '/two 200 OK H'], ['A' => '/one:of-A', 'H' => '/two:of-H'], 1],
         'HTTP/2 origin, configured before' => ['H', ['H' => '/one:of-H']],
         'same origin' => [['/one 200 OK A', '/two 200 OK A'], ['A' => '/one:of-A /two:of-A'], 1],
         'redirect in flight' => [['/held 307 Away'], [], 1],
         'policy' => [['/turn 307 Away'], ['A' => '/turn:of-A'], 1],
         'policy, synchronous' => [0, '200 OK B', ['A' => '/turn:of-A', 'B' => '/next:of-B']],
         'policy, batch' => [0, '200 OK B', ['A' => '/turn:of-A', 'B' => '/next:of-B']],
         'prepared' => [[], [], 1],
         'prepared first' => [['/one 200 OK A'], ['A' => '/one:of-A'], 1],
         'connect hook' => [['/three 200 OK B'], ['B' => '/three:of-B'], 1, [false]],
         'connect hook, closes' => [['/one 200 OK A'], ['A' => '/one:of-A'], 1, [false, 0]],
         'handshake, GET' => $dialed,
         'handshake, POST' => $dialed,
         'warm-up, GET' => $dialed,
         'warm-up, POST' => $dialed,
         'handshake, same origin' => ['200 OK T', ['T' => '/dialed:of-T']],
         'lookup' => $dialed,
         'nested' => ['200 OK A', '200 OK A', ['A' => '/nested:of-A /dialed:of-A']],
         'leg, asked' => ['200 OK B', $failed, '200 OK A', ['A' => '/named:of-A /next:the-next', 'B' => '/landing:']],
         'leg, aborted' => ['0 Redirect Failed', '200 OK A', '200 OK A', ['A' => '/named:of-A /nested:of-A /next:the-next']],
         'leg, configured there' => [
            '0 Redirect Failed', '200 OK B', '200 OK B', ['A' => '/named:of-A', 'B' => '/nested:of-B /next:the-next']
         ],
         'waiting' => [$failed, '200 OK C', ['C' => '/next:of-C']],
         'waiting, embedded' => [$failed, '200 OK C', ['C' => '/next:of-C']],
         'redirected' => [$failed, '200 OK C', ['C' => '/next:of-C']],
         'redirected, there' => [$failed, '200 OK B', ['B' => '/next:of-B']],
         'decided' => [$failed, '200 OK C', ['A' => '/away:of-A', 'C' => '/next:of-C']],
         'legs abandoned' => [true, true, true],
         'chained' => ['200 OK B', '200 OK A', ['A' => '/chain:of-A /next:of-A', 'B' => '/again: /landing:']],
         'returned' => ['200 OK A', 1, ['A' => '/return:of-A /landing:', 'B' => '/back:']],
         'restored' => ['0 Timeout', '200 OK A', ['A' => '/away:of-A /next:of-A', 'B' => '/mute:'], 3],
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
