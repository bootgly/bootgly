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
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Pool;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;


/**
 * A connection the server said goodbye to closes when the queue tries it, and its close sends the
 * next request of the queue by another connection, whose dial waits. The request that tried the
 * connection is held meanwhile, in no pending map: `configure()` for another origin, or `abort()`,
 * during that dial must end it too.
 */
return new Test(
   description: 'It should end an HTTP/2 request held, or redirected, when the client leaves its origin',
   test: function () {
      $Evidence = ['error' => ''];
      /** @var array<int,HTTP_Client_CLI> $Clients */
      $Clients = [];
      $PID = 0;

      $Listeners = [];
      $ports = [];
      foreach (['A', 'B'] as $name) {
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
      $Alarm = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, static function (): never {
         throw new RuntimeException('a call never returned');
      });

      try {
         $PID = pcntl_fork();
         if ($PID === -1) {
            throw new RuntimeException('could not fork the mock origins');
         }
         // @ Child: two cleartext HTTP/2 origins that allow one stream, report the body of each
         //   request they read as `origin:body` and answer it, the second one of a connection
         //   with a goodbye (GOAWAY) and the body `turn` with a redirect to `/landing` and a PING
         if ($PID === 0) {
            $Frame = static fn (int $type, int $flags, int $stream, string $payload = ''): string
               => substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
            $Peers = [];
            while (true) {
               $read = [...array_values($Listeners), ...array_column($Peers, 'Socket')];
               $write = $except = null;
               if ((int) @stream_select($read, $write, $except, 20) === 0) {
                  break;
               }
               foreach ($read as $Socket) {
                  $name = array_search($Socket, $Listeners, true);
                  if ($name !== false) {
                     $Peer = stream_socket_accept($Socket);
                     fwrite($Peer, $Frame(4, 0, 0, pack('nN', 3, 1)));
                     $Peers[(int) $Peer] = ['Socket' => $Peer, 'name' => $name, 'buffer' => '', 'begun' => false, 'read' => 0];

                     continue;
                  }
                  $input = @fread($Socket, 65_536);
                  $Peer = &$Peers[(int) $Socket];
                  if ($input === '' || $input === false) {
                     unset($Peers[(int) $Socket], $Peer);
                     fclose($Socket);

                     continue;
                  }
                  $Peer['buffer'] .= $input;
                  // ? The connection preface
                  if ($Peer['begun'] === false && strlen($Peer['buffer']) >= 24) {
                     $Peer['begun'] = true;
                     $Peer['buffer'] = substr($Peer['buffer'], 24);
                  }
                  while ($Peer['begun'] && strlen($Peer['buffer']) >= 9) {
                     $length = unpack('N', "\0" . substr($Peer['buffer'], 0, 3))[1];
                     if (strlen($Peer['buffer']) < 9 + $length) {
                        break;
                     }
                     $type = ord($Peer['buffer'][3]);
                     $stream = unpack('N', substr($Peer['buffer'], 5, 4))[1];
                     $payload = substr($Peer['buffer'], 9, $length);
                     if ($type === 4 && (ord($Peer['buffer'][4]) & 0x1) === 0) {
                        fwrite($Socket, $Frame(4, 0x1, 0));
                     }
                     $Peer['buffer'] = substr($Peer['buffer'], 9 + $length);
                     // ? Every request of this case has a body, in one frame
                     if ($type === 0) {
                        fwrite($Pair[1], "{$Peer['name']}:{$payload} ");
                        // ! `:status: 307` and `location: /landing`, both literal
                        $head = $payload === 'turn' ? "\x08\x03307\x0f\x1f\x08/landing" : "\x88";
                        fwrite($Socket, $Frame(1, 0x5, $stream, $head)
                           . (++$Peer['read'] === 2 ? $Frame(7, 0, 0, pack('NN', $stream, 0)) : '')
                           . ($payload === 'turn' ? $Frame(6, 0, 0, 'are-you?') : ''));
                     }
                  }
                  unset($Peer);
               }
            }

            posix_kill(posix_getpid(), SIGKILL);
         }

         // @ Parent
         foreach ($Listeners as $Listener) {
            fclose($Listener);
         }
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         $Point = static function (HTTP_Client_CLI $Client, string $origin) use ($ports): void {
            $Client->configure(new HTTP_Client_CLI\Configs(
               host: 'origin.test', port: $ports[$origin], pool: ['min' => 0, 'max' => 1], enableHTTP2: true
            ));
         };
         foreach ([
            'nothing' => static function (): void {},
            'another origin' => static fn (HTTP_Client_CLI $Client) => $Point($Client, 'B'),
            // # A connection to it is open when the held request looks for one
            'another origin, in use' => static function (HTTP_Client_CLI $Client) use ($Point): void {
               $Point($Client, 'B');
               $Client->request('POST', '/', [], 'new');
            },
            'aborted' => static fn (HTTP_Client_CLI $Client) => $Client->abort()
         ] as $scenario => $During) {
            pcntl_alarm(8);
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Clients[] = $Client;
            $Client->timeout = 3;
            $dials = 0;
            // ! The wait of the second dial, the one of the third request of the batch
            $Client->Resolution = static function () use ($Client, $During, &$dials): array {
               if (++$dials === 2) {
                  $During($Client);
               }

               return ['127.0.0.1'];
            };
            $Point($Client, 'A');

            // ! The client learns that one stream is allowed
            $Client->request('POST', '/', [], 'first');
            $Client->batch();
            $Responses = [];
            foreach (['sent', 'held', 'dialed'] as $body) {
               $Responses[] = $Client->request('POST', '/', [], $body);
            }
            $Client->drain();
            pcntl_alarm(0);
            usleep(20_000);

            $Evidence[$scenario] = [
               array_map(static fn ($Response): string => trim("{$Response->code} {$Response->status}"), $Responses),
               trim((string) stream_get_contents($Pair[0]))
            ];
         }

         // # Another origin configured, as by a signal handler, on the new connection and right before
         //   its first request
         pcntl_alarm(8);
         $Client = new class (HTTP_Client_CLI::MODE_TEST) extends HTTP_Client_CLI {
            public null|Closure $Attached = null;

            protected function launch (null|object $Cargo = null)
            {
               $this->Pool = new class ($this->Attached) extends Pool {
                  private null|Closure $Attached;

                  public function __construct (null|Closure $Attached)
                  {
                     $this->Attached = $Attached;

                     parent::__construct();
                  }

                  public function attach (Connection $Connection, int $capacity = 1, bool $busy = false): self
                  {
                     parent::attach($Connection, $capacity, $busy);
                     if ($this->Attached !== null) {
                        ($this->Attached)();
                     }

                     return $this;
                  }
               };
               $this->Attached = null;

               return parent::launch($Cargo);
            }
         };
         $Clients[] = $Client;
         $Client->timeout = 3;
         $Client->Resolution = static fn (): array => ['127.0.0.1'];
         $Client->Attached = static fn () => $Point($Client, 'B');
         $Point($Client, 'A');
         $Responses = [$Client->request('POST', '/', [], 'attached'), $Client->request('POST', '/', [], 'next')];
         pcntl_alarm(0);
         usleep(20_000);
         $Evidence['attached'] = [
            array_map(static fn ($Response): string => trim("{$Response->code} {$Response->status}"), $Responses),
            trim((string) stream_get_contents($Pair[0]))
         ];

         // # Another origin configured by the redirect policy: nothing of the request goes on. Nor
         //   when it configures the same one, which closes the connection of the next leg
         foreach (['B' => 'redirect policy', 'A' => 'redirect policy, same origin'] as $origin => $scenario) {
            pcntl_alarm(8);
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Clients[] = $Client;
            $Client->timeout = 3;
            $Client->Resolution = static fn (): array => ['127.0.0.1'];
            $Client->Redirection = static function () use ($Client, $Point, $origin): bool {
               $Point($Client, $origin);

               return true;
            };
            $Point($Client, 'A');
            $Responses = [$Client->request('POST', '/', [], 'turn'), $Client->request('POST', '/', [], 'next')];
            pcntl_alarm(0);
            usleep(20_000);
            $Evidence[$scenario] = [
               array_map(static fn ($Response): string => trim("{$Response->code} {$Response->status}"), $Responses),
               trim((string) stream_get_contents($Pair[0]))
            ];
         }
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
         if ($PID > 0) {
            posix_kill($PID, SIGKILL);
            pcntl_waitpid($PID, $status);
         }
      }

      $ended = [['200', '0 Connection Failed', '0 Connection Failed'], 'A:first A:sent'];
      $Expected = [
         'nothing' => [['200', '200', '200'], 'A:first A:sent A:dialed A:held'],
         'another origin' => $ended,
         'another origin, in use' => [$ended[0], 'A:first A:sent B:new'],
         'aborted' => $ended,
         'attached' => [['0 Connection Failed', '200'], 'B:next'],
         'redirect policy' => [['0 Connection Failed', '200'], 'A:turn B:next'],
         'redirect policy, same origin' => [['0 Connection Failed', '200'], 'A:turn A:next'],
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
