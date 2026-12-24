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
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Configs as Transport;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Pool;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Header;


/**
 * A signal handler runs between any two steps of a call. What it configures, or abandons, there
 * holds after the call: no request goes to an origin it was not made for, the client is at the
 * origin configured last, and the call returns.
 *
 * Each case stops a call at one step and calls the handler there: with a real signal where the
 * client holds signals back, directly in the steps that a double of the client can stop. The steps
 * are those between which a request is registered, sent and ended: no request is left on a
 * connection that closed, and none that ended is sent.
 */
return new Test(
   description: 'It should keep each request on its origin when a signal handler configures the client in the middle of a call',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];
      $PID = 0;

      $Listeners = [];
      $ports = [];
      foreach (['A', 'B', 'X'] as $name) {
         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener === false) {
            throw new RuntimeException('could not create the mock origins');
         }
         $Listeners[$name] = $Listener;
         $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);
      }
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('could not create the mock origins');
      }

      // ! A loop nobody stops fails the case instead of hanging the runner
      $Handlers = [SIGALRM => pcntl_signal_get_handler(SIGALRM), SIGUSR1 => pcntl_signal_get_handler(SIGUSR1)];
      $async = pcntl_async_signals(true);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock origins');
         }
         // @ Child: the origins report each request they read (`origin/target:credential`) and answer
         //   with their name; `/away` with a redirect to `/landing` of `X`, `/again` with one to
         //   `/landing` of their own, `/busy` with a 503 the first time, `/close` and close. Of
         //   `/host…` they report the origin its `Host` names, and of `/version` its protocol
         if ($PID === 0) {
            $Peers = [];
            $busy = false;
            while (true) {
               $read = [...array_values($Listeners), ...array_column($Peers, 1)];
               $write = $except = null;
               if ((int) @stream_select($read, $write, $except, 20) === 0) {
                  break;
               }
               foreach ($read as $Socket) {
                  $name = array_search($Socket, $Listeners, true);
                  if ($name !== false) {
                     $Peer = stream_socket_accept($Socket);
                     $Peers[(int) $Peer] = [$name, $Peer];

                     continue;
                  }
                  $name = $Peers[(int) $Socket][0];
                  $input = @fread($Socket, 65_536);
                  if ($input === '' || $input === false) {
                     unset($Peers[(int) $Socket]);
                     fclose($Socket);

                     continue;
                  }
                  $target = explode(' ', $input)[1] ?? '?';
                  $credential = preg_match('/^Authorization: (\S+)/mi', $input, $matches) === 1 ? $matches[1] : '';
                  if (str_starts_with($target, '/host')) {
                     preg_match('/^Host: \S+:(\d+)/m', $input, $matches);
                     $credential = (string) array_search((int) ($matches[1] ?? 0), $ports, true);
                  }
                  if ($target === '/version') {
                     $credential = substr($input, 13, 8);
                  }
                  fwrite($Pair[1], "{$name}{$target}:{$credential} ");
                  fwrite($Socket, match ($target) {
                     '/away' => "HTTP/1.1 307 Away\r\nLocation: http://127.0.0.1:{$ports['X']}/landing\r\nContent-Length: 0\r\n\r\n",
                     '/again' => "HTTP/1.1 307 Away\r\nLocation: /landing\r\nContent-Length: 0\r\n\r\n",
                     '/busy' => ($busy = $busy === false)
                        ? "HTTP/1.1 503 Busy\r\nContent-Length: 0\r\n\r\n"
                        : "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\n{$name}",
                     '/close' => "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 1\r\n\r\n{$name}",
                     default => "HTTP/1.1 200 OK\r\nContent-Length: 1\r\n\r\n{$name}"
                  });
               }
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         foreach ($Listeners as $Listener) {
            fclose($Listener);
         }
         fclose($Pair[1]);
         $Pipe = $Pair[0];
         stream_set_blocking($Pipe, false);

         /** A client that calls `$Handler` once, at `$step`. */
         $Create = static function (string $step, Closure $Handler) use (&$Clients): HTTP_Client_CLI {
            $Client = new class ($step, $Handler) extends HTTP_Client_CLI {
               /** The step to stop at, `''` for none. */
               public string $step = '';
               private Closure $Handler;
               private int $points = 0;
               /** Connections asked for: one more would be of an origin the client had left. */
               public private(set) int $dials = 0;
               private int $looks = 0;
               // ! The second look at the hop cap comes after the last look at the origin
               public int $maxRedirects = 10 {
                  get {
                     $this->interrupt('redirect ' . ++$this->looks);

                     return $this->maxRedirects;
                  }
               }
               // ! The first look at the origin with a request on a connection: it was just registered there
               public protected(set) int $origin = 0 {
                  get {
                     if ($this->pendingRequests !== []) {
                        $this->interrupt('registered');
                     }

                     return $this->origin;
                  }
               }
               // ! The next leg of a redirect is made ready, and its connection carried the one before
               protected null|int $port = null {
                  get {
                     if (array_any($this->pendingRequests, static fn (Request $Request): bool => $Request->bytesReceived === 0)) {
                        $this->interrupt('leg');
                     }

                     return $this->port;
                  }
               }
               // ! The request that bytes answer was found, and they are not counted yet
               public int $bytesReceived = 0 {
                  set {
                     $this->interrupt('read');
                     $this->bytesReceived = $value;
                  }
               }

               public function __construct (string $step, Closure $Handler)
               {
                  parent::__construct(self::MODE_TEST);

                  $this->step = $step;
                  $this->Handler = $Handler;
                  $this->timeout = 1;

                  $Interrupt = $this->interrupt(...);
                  $this->Event = new class ($this->Connections, $Interrupt) extends Select {
                     private Closure $Interrupt;
                     // ! The step between the last look at the work to wait for and the loop
                     public bool $loop = true {
                        set {
                           if ($value) {
                              ($this->Interrupt)('loop');
                           }
                           $this->loop = $value;
                        }
                     }

                     public function __construct (mixed $Connections, Closure $Interrupt)
                     {
                        $this->Interrupt = $Interrupt;

                        parent::__construct($Connections);
                     }

                     public function add ($Socket, int $flag, mixed $payload): bool
                     {
                        $added = parent::add($Socket, $flag, $payload);
                        // ! A request is ready to be written, and its response is not awaited yet
                        if ($flag === self::EVENT_WRITE) {
                           ($this->Interrupt)('ready');
                        }

                        return $added;
                     }
                     public function defer (int|float $deadline, Closure $Callback): int
                     {
                        $timer = parent::defer($deadline, $Callback);
                        ($this->Interrupt)('deferred');

                        return $timer;
                     }
                  };
               }

               /** Call the handler, when this is the step to stop at. */
               public function interrupt (string $step): void
               {
                  // ? The timer of a retry, and not the ones of a request on a connection
                  if ($step === 'deferred' && $this->pendingRequests !== []) {
                     return;
                  }
                  if ($step === $this->step) {
                     $this->step = '';
                     ($this->Handler)($this);
                  }
               }

               protected function point (Transport $Config, null|array $secure): bool
               {
                  // ! By a real signal: the client is between two origins here
                  if ('point ' . ++$this->points === $this->step) {
                     $this->step = '';
                     pcntl_signal(SIGUSR1, fn () => ($this->Handler)($this));
                     posix_kill(posix_getpid(), SIGUSR1);
                  }

                  return parent::point($Config, $secure);
               }
               protected function launch (null|object $Cargo = null)
               {
                  // ! The connection comes to the pool right before its request is registered
                  $Interrupt = $this->interrupt(...);
                  $this->Pool = new class ($Interrupt) extends Pool {
                     private Closure $Interrupt;
                     // ! The step between the last look at the capacity and the queue
                     public int $created {
                        get {
                           $created = parent::$created::get();
                           ($this->Interrupt)("created {$created}");

                           return $created;
                        }
                     }

                     public function __construct (Closure $Interrupt)
                     {
                        $this->Interrupt = $Interrupt;

                        parent::__construct();
                     }

                     public function attach (Connection $Connection, int $capacity = 1, bool $busy = false): self
                     {
                        ($this->Interrupt)('attaching');
                        parent::attach($Connection, $capacity, $busy);
                        ($this->Interrupt)('attach');

                        return $this;
                     }
                  };
                  $this->dials++;
                  $this->interrupt('launch');

                  return parent::launch($Cargo);
               }
            };
            $Clients[] = $Client;

            return $Client;
         };
         $Point = static fn (HTTP_Client_CLI $Client, string $origin) => $Client->configure(
            new HTTP_Client_CLI\Configs(host: '127.0.0.1', port: $ports[$origin])
         );
         $Read = static function () use ($Pipe): string {
            usleep(20_000);

            return trim((string) stream_get_contents($Pipe));
         };
         $Show = static fn ($Response): string => $Response->code === 0 && $Response->status === ''
            ? 'no status'
            : trim("{$Response->code} {$Response->Body->raw}");

         // ## One call, stopped once, and another one with the credential of where the client is
         foreach (['configured' => 'B', 'configured again' => 'A', 'aborted' => 'A'] as $how => $origin) {
            $Handler = static function (HTTP_Client_CLI $Client) use ($Point, $how, $origin): void {
               if ($how === 'aborted') {
                  $Client->abort();
               }
               else {
                  $Point($Client, $origin);
               }
            };
            foreach ([
               // # The client is being pointed at the target of a redirect, and back at its origin
               'point 2' => '/away', 'point 3' => '/away',
               // # Between the check of the request and its dial
               'launch' => '/dialed',
               // # On the new connection, between that check and the request
               'attaching' => '/dialed', 'attach' => '/dialed',
               // # The request is registered, and its connection has not left its connect hook
               'ready' => '/dialed',
               // # The redirect to the same connection is decided, and its request is not registered
               'redirect 2' => '/again',
               // # The request is in flight, and the loop has not begun
               'loop' => '/dialed'
            ] as $step => $target) {
               pcntl_alarm(8);
               $Client = $Create($step, $Handler);
               $Point($Client, 'A');
               $Response = $Client->request('POST', $target, ['Authorization' => 'of-A'], 'x');
               $Next = $Client->request('GET', '/next', ['Authorization' => "of-{$origin}"]);
               $Evidence["{$how}, {$step}"] = [$Show($Response), $Show($Next), $Read(), $Client->dials];
               $Client->abort();
               pcntl_alarm(0);
            }
         }

         // ## The same on a connection used before, with a request that may go out again there: it
         //   does, once, or it ends
         foreach (['configured again', 'aborted'] as $how) {
            foreach ([
               // # The request is registered on the connection
               'registered' => '/dialed',
               // # Its answer was read, and is not counted yet
               'read' => '/dialed',
               // # The next leg of its redirect goes on the same connection
               'leg' => '/again',
               // # Its retry has a timer, and is not in the campaigns yet
               'deferred' => '/busy'
            ] as $step => $target) {
               pcntl_alarm(8);
               $Client = $Create('', static function (HTTP_Client_CLI $Client) use ($Point, $how): void {
                  $how === 'aborted' ? $Client->abort() : $Point($Client, 'A');
               });
               $Client->maxRetries = 1;
               $Client->retryDelay = 0.001;
               $Client->retryOn = [503];
               $Point($Client, 'A');
               $Client->request('GET', '/first');
               $Read();
               $Client->step = $step;
               $Response = $Client->request('GET', $target);
               $left = $Client->step;
               $Client->step = '';
               $Next = $Client->request('GET', '/next');
               $Evidence["used before, {$how}, {$step}"] = [$Show($Response), $Show($Next), $Read(), $left];
               $Client->abort();
               pcntl_alarm(0);
            }
         }

         // ## The socket of a connection used before is closed between the dispatch of a batch and its
         //   `drain()`, which looks at it: the call ends, and the next one is answered
         pcntl_alarm(8);
         $Client = $Create('', static function (): void {});
         $Point($Client, 'A');
         $Client->request('GET', '/first');
         $Client->batch();
         $Response = $Client->request('GET', '/dialed');
         fclose(array_first($Client->Connections->Connections)->Socket);
         $Client->drain();
         $Next = $Client->request('GET', '/next');
         $Evidence['probed'] = [$Response->code, $Response->status !== '', $Show($Next)];
         $Read();

         // ## The policy of a redirect configures the same origin, whose connections close: the
         //   connection of the next leg among them
         pcntl_alarm(8);
         $Client = $Create('', static function (): void {});
         $Point($Client, 'A');
         $Client->Redirection = static function () use ($Client, $Point): bool {
            $Point($Client, 'A');

            return true;
         };
         $Response = $Client->request('POST', '/again', ['Authorization' => 'of-A'], 'x');
         $Next = $Client->request('GET', '/next', ['Authorization' => 'of-A']);
         $Evidence['policy'] = [$Show($Response), $Show($Next), $Read()];

         // ## The same origin is configured in the middle of a write, on a connection used before: the
         //   request may have been read, and only an idempotent method goes out again
         foreach (['POST', 'PUT'] as $method) {
            $Client = $Create('', static function (): void {});
            $Point($Client, 'A');
            $Client->request('GET', '/first', ['Authorization' => 'of-A']);
            $Client->onDataProgress = static function () use ($Client, $Point): void {
               $Client->onDataProgress = null;
               usleep(20_000);
               $Point($Client, 'A');
            };
            $Response = $Client->request($method, '/written', ['Authorization' => 'of-A'], 'x');
            $Evidence["written, {$method}"] = [$Show($Response), $Read()];
         }

         // ## The pool is found full, and emptied before the request is queued: no answer frees a
         //   connection for it
         foreach (['configured again', 'aborted'] as $how) {
            $Client = $Create('created 1', static function (HTTP_Client_CLI $Client) use ($Point, $how): void {
               $how === 'aborted' ? $Client->abort() : $Point($Client, 'A');
            });
            $Point($Client, 'A');
            $Client->batch();
            $Responses = [
               $Client->request('POST', '/dialed', ['Authorization' => 'of-A'], 'x'),
               $Client->request('POST', '/queued', ['Authorization' => 'of-A'], 'x')
            ];
            $Client->drain();
            $Evidence["queued, {$how}"] = [$Show($Responses[1]), $Responses[1]->status, $Read()];
         }
         pcntl_alarm(0);

         // ## Event-driven: between the check of the connection and the request it is given next
         /** Give the request prepared a header that calls `$Handler` when it is read, or built. */
         $Trap = static function (HTTP_Client_CLI $Client, string $step, Closure $Handler): void {
            $Trapped = new class ($step, $Handler) extends Header {
               private string $step;
               private Closure $Handler;
               public array $fields = [] {
                  get {
                     $this->interrupt('read');

                     return $this->fields;
                  }
               }

               public function __construct (string $step, Closure $Handler)
               {
                  parent::__construct();

                  $this->step = $step;
                  $this->Handler = $Handler;
               }

               private function interrupt (string $step): void
               {
                  if (($this->step ?? '') === $step) {
                     $this->step = '';
                     ($this->Handler)();
                  }
               }
               public function build (): string
               {
                  $this->interrupt('built');

                  return parent::build();
               }
            };
            Closure::bind(static function (HTTP_Client_CLI $Client) use ($Trapped): void {
               $Request = $Client->nextRequest;
               $Trapped->fields = $Request->Header->fields;
               Closure::bind(static function () use ($Request, $Trapped): void {
                  $Request->Header = $Trapped;
               }, null, Request::class)();
            }, null, HTTP_Client_CLI::class)($Client);
         };
         /** Run an event-driven client, and list its callbacks. */
         $Run = static function (HTTP_Client_CLI $Client, Closure $Then) use ($Read): array {
            pcntl_alarm(8);
            $answers = [];
            $Client->on(Events::ResponseReceive, static function ($Request, $Response) use ($Client, $Then, &$answers): void {
               $answers[] = "{$Request->URI} {$Response->code}";
               $Then($Client, count($answers));
            });
            $Client->connect();
            $Client->Event->defer(microtime(true) + 0.2, static function () use ($Client): void {
               $Client->Event->loop = false; // @phpstan-ignore-line
            });
            $Client->Event->loop = true; // @phpstan-ignore-line
            $Client->Event->loop();
            pcntl_alarm(0);
            $registered = Closure::bind(
               static fn (HTTP_Client_CLI $Client): array => array_diff_key($Client->pendingRequests, $Client->Connections->Connections),
               null, HTTP_Client_CLI::class
            )($Client);

            return [$answers, $Read(), count($registered)];
         };
         $Nothing = static function (): void {};
         // # Another origin configured while the request is encoded: `Host` names the one it goes to
         $Client = $Create('', $Nothing);
         $Client->on(Events::DataWrite, $Nothing);
         $Point($Client, 'A');
         $Client->request('GET', '/host');
         $Trap($Client, 'built', static fn () => $Point($Client, 'B'));
         $Evidence['encoded, dialed'] = $Run($Client, $Nothing);
         $Client = $Create('', $Nothing);
         $Client->on(Events::DataWrite, $Nothing);
         $Point($Client, 'A');
         $Client->request('GET', '/first');
         $Evidence['encoded, asked'] = $Run($Client, static function (HTTP_Client_CLI $Client, int $number) use ($Trap, $Point): void {
            if ($number === 1) {
               $Client->request('GET', '/host');
               $Trap($Client, 'built', static fn () => $Point($Client, 'B'));
            }
         });
         // # Aborted before it is registered: it is not left on the connection, and calls back
         $Client = $Create('', $Nothing);
         $Client->on(Events::DataWrite, $Nothing);
         $Point($Client, 'A');
         $Client->request('GET', '/first');
         $Evidence['aborted, asked'] = $Run($Client, static function (HTTP_Client_CLI $Client, int $number) use ($Trap): void {
            if ($number === 1) {
               $Client->request('GET', '/first', ['X-Mark' => 'm']);
               $Trap($Client, 'read', static fn () => $Client->abort());
            }
         });

         // # The connection dialed for it is lost before that dial ends: it calls back once
         $Client = $Create('', static function (HTTP_Client_CLI $Client): void {
            foreach ($Client->Connections->Connections as $Connection) {
               $Connection->close();
            }
         });
         $Client->on(Events::DataWrite, $Nothing);
         $Point($Client, 'A');
         $Client->request('GET', '/close');
         $Evidence['lost, dialed'] = $Run($Client, static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number === 1) {
               $Client->request('GET', '/next');
               $Client->step = 'ready';
            }
         });
         // # What is sent on the connection dialed for it is the request prepared, its protocol included
         $Client = $Create('', $Nothing);
         $Client->on(Events::DataWrite, $Nothing);
         $Point($Client, 'A');
         $Client->request('GET', '/close');
         $Evidence['dialed'] = $Run($Client, static function (HTTP_Client_CLI $Client, int $number): void {
            if ($number === 1) {
               $Client->request('GET', '/version');
               Closure::bind(static function () use ($Client): void {
                  $Client->nextRequest->protocol = 'HTTP/1.0';
               }, null, HTTP_Client_CLI::class)();
            }
         });
         // # The connect hook of the application sees the connections opened before, and not its own
         $Client = $Create('', $Nothing);
         $registered = [];
         $Client->on(Events::ClientConnect, static function () use ($Client, &$registered): void {
            $registered[] = count($Client->Connections->Connections);
         });
         $Client->on(Events::DataWrite, $Nothing);
         $Point($Client, 'A');
         $Client->request('GET', '/first');
         $Client->connect();
         $Evidence['hooked'] = [$Run($Client, $Nothing), $registered];

         // ## Another origin configured while the request is built
         $Body = static fn (HTTP_Client_CLI $Client) => [new class ($Client, $Point) implements JsonSerializable {
            private HTTP_Client_CLI $Client;
            private Closure $Point;

            public function __construct (HTTP_Client_CLI $Client, Closure $Point)
            {
               $this->Client = $Client;
               $this->Point = $Point;
            }

            public function jsonSerialize (): string
            {
               ($this->Point)($this->Client, 'B');

               return 'x';
            }
         }];
         $Client = $Create('', static function (): void {});
         $Point($Client, 'A');
         $Response = $Client->request('POST', '/built', ['Authorization' => 'of-A'], $Body($Client));
         $Next = $Client->request('GET', '/next', ['Authorization' => 'of-B']);
         $Evidence['built'] = [$Show($Response), $Show($Next), $Read()];
         // # Event-driven: it is not prepared for the connection opened after it
         $Client = $Create('', static function (): void {});
         $Client->on(Events::ResponseReceive, static function (): void {});
         $Point($Client, 'A');
         $Client->request('POST', '/built', ['Authorization' => 'of-A'], $Body($Client));
         $Client->connect();
         $Client->Event->defer(microtime(true) + 0.1, static function () use ($Client): void {
            $Client->Event->loop = false; // @phpstan-ignore-line
         });
         $Client->Event->loop();
         $Evidence['built, event-driven'] = $Read();

         // ## A connection of the previous origin that came to the pool after `configure()` emptied it
         $Client = $Create('', static function (): void {});
         $Point($Client, 'A');
         $Client->request('GET', '/first', ['Authorization' => 'of-A']);
         $Connection = array_first($Client->Connections->Connections);
         $Client->Pool->drop($Connection);
         $Point($Client, 'B');
         $Client->Pool->attach($Connection);
         $Response = $Client->request('GET', '/next', ['Authorization' => 'of-B']);
         $Evidence['pooled'] = [$Show($Response), $Read(), count($Client->Connections->Connections)];
         // # A connection does not keep the request it was dialed for
         $Evidence['kept'] = array_first($Client->Connections->Connections)->Cargo;
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()}";
      }
      finally {
         // ! Before the handlers go: a pending alarm would end the runner
         pcntl_alarm(0);
         foreach ($Handlers as $signal => $Handler) {
            pcntl_signal($signal, $Handler);
         }
         pcntl_async_signals($async);
         foreach ($Clients as $Client) {
            $Client->abort();
         }
         if ($PID > 0) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $Expected = [
         'configured, point 2' => ['0', '200 B', 'A/away:of-A B/next:of-B', 2],
         'configured, point 3' => ['200 X', '200 B', 'A/away:of-A X/landing: B/next:of-B', 3],
         'configured, launch' => ['0', '200 B', 'B/next:of-B', 2],
         'configured, attaching' => ['0', '200 B', 'B/next:of-B', 2],
         'configured, attach' => ['0', '200 B', 'B/next:of-B', 2],
         'configured, ready' => ['0', '200 B', 'B/next:of-B', 2],
         'configured, redirect 2' => ['0', '200 B', 'A/again:of-A B/next:of-B', 2],
         'configured, loop' => ['0', '200 B', 'B/next:of-B', 2],
         // # The same origin is configured: only its connections, and the request on one, end
         'configured again, point 2' => ['0', '200 A', 'A/away:of-A A/next:of-A', 2],
         'configured again, point 3' => ['200 X', '200 A', 'A/away:of-A X/landing: A/next:of-A', 3],
         'configured again, launch' => ['200 A', '200 A', 'A/dialed:of-A A/next:of-A', 1],
         // # Its connection is in no pool yet, and stays
         'configured again, attaching' => ['200 A', '200 A', 'A/dialed:of-A A/next:of-A', 2],
         'configured again, attach' => ['0', '200 A', 'A/next:of-A', 2],
         'configured again, ready' => ['0', '200 A', 'A/next:of-A', 2],
         'configured again, redirect 2' => ['0', '200 A', 'A/again:of-A A/next:of-A', 2],
         'configured again, loop' => ['0', '200 A', 'A/next:of-A', 2],
         'aborted, point 2' => ['0', '200 A', 'A/away:of-A A/next:of-A', 2],
         'aborted, point 3' => ['200 X', '200 A', 'A/away:of-A X/landing: A/next:of-A', 3],
         'aborted, launch' => ['0', '200 A', 'A/next:of-A', 2],
         'aborted, attaching' => ['0', '200 A', 'A/next:of-A', 2],
         'aborted, attach' => ['0', '200 A', 'A/next:of-A', 2],
         'aborted, ready' => ['0', '200 A', 'A/next:of-A', 2],
         'aborted, redirect 2' => ['0', '200 A', 'A/again:of-A A/next:of-A', 2],
         'aborted, loop' => ['0', '200 A', 'A/next:of-A', 2],
         // # Once on the connection it was given first, and once on a new one, whose answer it gets
         'used before, configured again, registered' => ['200 A', '200 A', 'A/dialed: A/next:', ''],
         'used before, configured again, read' => ['200 A', '200 A', 'A/dialed: A/dialed: A/next:', ''],
         'used before, configured again, leg' => ['200 A', '200 A', 'A/again: A/landing: A/next:', ''],
         'used before, configured again, deferred' => ['200 A', '200 A', 'A/busy: A/busy: A/next:', ''],
         'used before, aborted, registered' => ['0', '200 A', 'A/next:', ''],
         'used before, aborted, read' => ['0', '200 A', 'A/dialed: A/next:', ''],
         'used before, aborted, leg' => ['0', '200 A', 'A/again: A/next:', ''],
         'used before, aborted, deferred' => ['0', '200 A', 'A/busy: A/next:', ''],
         'probed' => [0, true, '200 A'],
         'policy' => ['0', '200 A', 'A/again:of-A A/next:of-A'],
         'written, POST' => ['0', 'A/first:of-A A/written:of-A'],
         'written, PUT' => ['200 A', 'A/first:of-A A/written:of-A A/written:of-A'],
         'queued, configured again' => ['200 A', 'OK', 'A/queued:of-A'],
         'queued, aborted' => ['0', 'Connection Failed', ''],
         'encoded, dialed' => [['/host 200'], 'A/host:A', 0],
         'encoded, asked' => [['/first 200', '/host 200'], 'A/first: A/host:A', 0],
         'aborted, asked' => [['/first 200', '/first 0'], 'A/first:', 0],
         'lost, dialed' => [['/close 200', '/next 0'], 'A/close:', 0],
         'dialed' => [['/close 200', '/version 200'], 'A/close: A/version:HTTP/1.0', 0],
         'hooked' => [[['/first 200', '/first 200'], 'A/first: A/first:', 0], [0, 1]],
         'built' => ['0', '200 B', 'B/next:of-B'],
         'built, event-driven' => '',
         'pooled' => ['200 B', 'A/first:of-A B/next:of-B', 1],
         'kept' => null
      ];

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "Every scenario ran: {$Evidence['error']}"
      );

      foreach ($Expected as $scenario => $expected) {
         yield assert(
            assertion: array_key_exists($scenario, $Evidence) && $Evidence[$scenario] === $expected,
            description: "{$scenario}: " . json_encode($Evidence[$scenario] ?? null)
         );
      }
   }
);
