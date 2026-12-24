<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Faults;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Suspects;


return new Test(
   description: 'It should end a dial that waits when another origin is configured, and keep it when it is the same one',
   test: new Assertions(Case: function (): Generator {
      // ! An origin whose accept queue is full drops new SYNs until one is accepted: a dial to it
      //   waits, then connects (Linux sends the SYN again after 1 second)
      $Context = stream_context_create(['socket' => ['backlog' => 0]]);
      $Open = static function () use ($Context): array {
         $Listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $Context);
         $address = (string) stream_socket_get_name($Listener, false);
         $Fill = stream_socket_client("tcp://{$address}", $code, $message, 1);

         return [$Listener, (int) explode(':', $address)[1], $Fill];
      };
      $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);

      /** Dial in a Fiber; `$Parked` is called at the first wait, and `$Turn` at each one. */
      $Dial = static function (TCP_Client_CLI $Client, null|Closure $Parked, null|Closure $Turn = null) use ($Host): mixed {
         $Client->react($Host->Event);
         $Client->schedule(static fn (mixed $value = null): mixed => Fiber::suspend($value));
         $Client->connectTimeout = 4;
         $Socket = null;
         $Fiber = new Fiber(static function () use ($Client, &$Socket): void {
            $Socket = $Client->connect();
         });
         $value = $Fiber->start();
         // @@ Wait for what the dial waits for, then resume it
         while ($Fiber->isTerminated() === false) {
            if ($Parked !== null) {
               $Parked();
               $Parked = null;
            }
            if ($Turn !== null) {
               $Turn();
            }
            if ($value instanceof Readiness && is_resource($value->socket)) {
               $wait = max(0.0, $value->deadline - microtime(true));
               $read = $value->flag === Scheduler::SCHEDULE_WRITE ? [] : [$value->socket];
               $write = $value->flag === Scheduler::SCHEDULE_WRITE ? [$value->socket] : [];
               $except = null;
               @stream_select($read, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1_000_000));
            }
            $value = $Fiber->resume();
         }

         return $Socket;
      };

      // @ During the TCP connect: another origin, then the same one again
      foreach (['another origin' => false, 'the same origin' => true] as $how => $same) {
         [$Listener, $port, $Fill] = $Open();
         $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
         $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port));
         $origin = $Client->origin;
         $connected = 0;
         $Client->onClientConnect = static function () use (&$connected): void {
            $connected++;
         };
         $parked = false;
         $Socket = $Dial($Client, static function () use ($Client, $Listener, $port, $same, &$parked): void {
            $parked = true;
            $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $same ? $port : $port + 1));
            fclose(stream_socket_accept($Listener));
         });

         yield new Assertion(
            description: "configured during the connect: {$how}",
            fallback: "The dial did not follow the origin ({$how}): " . json_encode([$parked, $Socket !== false, $connected, $Client->Connections->Fault?->name, count($Client->Connections->Connections), $Client->origin - $origin, $Client->Connections->errors['connection']])
         )
            ->expect([
               $parked, $Socket !== false, $connected, $Client->Connections->Fault,
               count($Client->Connections->Connections), $Client->origin - $origin,
               $Client->Connections->errors['connection']
            ])
            ->to->be($same ? [true, true, 1, null, 1, 0, 0] : [true, false, 0, Faults::Local, 0, 1, 1])
            ->assert();

         foreach ($Client->Connections->Connections as $Connection) {
            $Connection->close();
         }
         fclose($Fill);
         fclose($Listener);
      }

      // @ During the TLS handshake, which the peer completes: the connect hook is not called. The
      //   disconnect hook is, as for a handshake that fails: the TCP connection was open
      $Key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
      $Certificate = openssl_csr_sign(
         openssl_csr_new(['commonName' => '127.0.0.1'], $Key, ['digest_alg' => 'sha256']), null, $Key, 1, ['digest_alg' => 'sha256']
      );
      openssl_x509_export($Certificate, $certificate);
      openssl_pkey_export($Key, $key);
      $PEM = Temporaries::reserve('tcp-dial-configured') . '/origin.pem';
      file_put_contents($PEM, "{$certificate}{$key}");
      foreach (['another origin' => 1, 'the same origin' => 0] as $how => $offset) {
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['ssl' => ['local_cert' => $PEM]])
         );
         $port = (int) explode(':', (string) stream_socket_get_name($Listener, false))[1];
         $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
         $Point = static function (int $port) use ($Client): void {
            $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port, secure: ['verify_peer' => false, 'verify_peer_name' => false]));
         };
         $Point($port);
         $called = [];
         $Client->onClientConnect = static function () use (&$called): void {
            $called[] = 'connect';
         };
         $Client->onClientDisconnect = static function () use (&$called): void {
            $called[] = 'disconnect';
         };
         $Peer = null;
         $agreed = 0;
         $Socket = $Dial($Client, static fn () => $Point($port + $offset), static function () use ($Listener, &$Peer, &$agreed): void {
            if ($Peer === null) {
               $Peer = stream_socket_accept($Listener);
               stream_set_blocking($Peer, false);
            }
            // @@ Until it waits for the other side again
            while ($agreed === 0) {
               $read = [$Peer];
               $write = $except = null;
               if (stream_select($read, $write, $except, 0, 100_000) !== 1) {
                  break;
               }
               $agreed = stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            }
         });

         yield new Assertion(
            description: "configured during the handshake: {$how}",
            fallback: "The handshake did not follow the origin ({$how}): " . json_encode([$Socket !== false, $called])
         )
            ->expect([$Socket !== false, $called])
            ->to->be($offset === 0 ? [true, ['connect']] : [false, ['disconnect']])
            ->assert();
         foreach ($Client->Connections->Connections as $Connection) {
            $Connection->close();
         }
         fclose($Listener);
      }

      // @ During the wait for a silent address of a name: the next one is not dialed
      $Blackhole = @stream_socket_server('tcp://127.0.0.4:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $Context);
      $address = $Blackhole === false ? ':0' : (string) stream_socket_get_name($Blackhole, false);
      $port = (int) explode(':', $address)[1];
      $Upstream = $Blackhole === false ? false : @stream_socket_server("tcp://127.0.0.2:{$port}");
      // ? A system with only 127.0.0.1 on its loopback (macOS without an alias), or a taken port
      if ($Blackhole === false || $Upstream === false) {
         yield new Assertion(description: 'two addresses cannot be bound: the walk is not measured')->skip();
      }
      else {
         $Fill = stream_socket_client("tcp://{$address}", $code, $message, 1);
         $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
         $Client->configure(new TCP_Client_CLI\Configs(host: 'upstream.test', port: $port));
         $Client->Resolution = static fn (): array => ['127.0.0.4', '127.0.0.2'];
         $Socket = $Dial($Client, static function () use ($Client, $port): void {
            $Client->configure(new TCP_Client_CLI\Configs(host: 'other.test', port: $port));
         });
         $read = [$Upstream];
         $write = $except = null;

         yield new Assertion(
            description: 'configured during the wait for a silent address: the next address of the name is not dialed',
            fallback: 'The next address was dialed for an origin that left!'
         )
            ->expect([$Socket, stream_select($read, $write, $except, 0, 50_000), $Client->Connections->Fault])
            ->to->be([false, 0, Faults::Local])
            ->assert();
         Suspects::clear('127.0.0.4', $port);
         fclose($Fill);
         fclose($Upstream);
         fclose($Blackhole);
      }

      // @ During the lookup: the addresses of one origin are not dialed with the port of another
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      $port = (int) explode(':', (string) stream_socket_get_name($Listener, false))[1];
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
      $Client->configure(new TCP_Client_CLI\Configs(host: 'upstream.test', port: 1));
      $Client->Resolution = static function () use ($Client, $port): array {
         $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.2', port: $port));

         return ['127.0.0.1'];
      };
      $Socket = $Client->connect();
      $read = [$Listener];
      $write = $except = null;

      yield new Assertion(
         description: 'configured during the lookup: nothing is dialed, and no address is to blame',
         fallback: 'An address was dialed for an origin that left!'
      )
         ->expect([
            $Socket, stream_select($read, $write, $except, 0, 50_000), Suspects::split(['127.0.0.1'], $port)[1],
            $Client->Connections->errors['connection']
         ])
         ->to->be([false, 0, [], 1])
         ->assert();
      fclose($Listener);

      // @ Before the socket is waited for. Without a resolver PHP looks the name up while it creates
      //   the socket, and the handler of a signal received there runs only when that returns
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      $port = (int) explode(':', (string) stream_socket_get_name($Listener, false))[1];
      foreach (['127.0.0.1' => null, 'upstream.test' => static fn (): array => ['127.0.0.1']] as $host => $Resolution) {
         $Client = new class (TCP_Client_CLI::MODE_EMBEDDED) extends TCP_Client_CLI {
            public function __construct (int $mode)
            {
               parent::__construct($mode);

               $Client = $this;
               $this->Connections = new class ($Client) extends Connections {
                  public null|Closure $Before = null;

                  public function connect (mixed ...$arguments): bool
                  {
                     ($this->Before)();

                     return parent::connect(...$arguments);
                  }
               };
            }
         };
         $Client->configure(new TCP_Client_CLI\Configs(host: $host, port: $port));
         $Client->Resolution = $Resolution;
         $connected = 0;
         $Client->onClientConnect = static function () use (&$connected): void {
            $connected++;
         };
         $Connections = $Client->Connections;
         $Connections->Before = static function () use ($Client, $port): void {
            $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port + 1));
         };

         yield new Assertion(
            description: "configured between the socket and its wait: {$host}",
            fallback: 'The connection of an origin that left was taken for the one configured!'
         )
            ->expect([$Client->connect(), $connected, $Client->Connections->Fault, $Client->Connections->Connections])
            ->to->be([false, 0, Faults::Local, []])
            ->assert();
      }
      fclose($Listener);

      // @ The connection of an origin keeps its number
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      $port = (int) explode(':', (string) stream_socket_get_name($Listener, false))[1];
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port));
      $Client->connect();
      $Connection = array_values($Client->Connections->Connections)[0] ?? null;
      $before = $Connection?->origin === $Client->origin;
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port, workers: 2));
      $same = $Connection?->origin === $Client->origin;
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port, secure: []));
      $after = $Connection?->origin === $Client->origin;

      yield new Assertion(
         description: 'a connection belongs to the origin it was dialed for: other workers do not change it, TLS options do',
         fallback: 'The origin of the connection is wrong: ' . json_encode([$before, $same, $after])
      )
         ->expect([$before, $same, $after])
         ->to->be([true, true, false])
         ->assert();
      $Connection?->close();

      // @ A connect hook finds in the registry the connections opened before, and not its own, which
      //   is there when the dial ends. One closed on the way is not
      $seen = [];
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port));
      $Client->onClientDisconnect = static function () use (&$seen): void {
         $seen[] = 'closed';
      };
      $Client->onClientConnect = static function () use ($Client, &$seen): void {
         $seen[] = count($Client->Connections->Connections);
         // # One connection at a time: the new one takes the place of the one before
         foreach ($Client->Connections->Connections as $Connection) {
            $Connection->close();
         }
      };
      $connected = [is_resource($Client->connect()), is_resource($Client->connect())];

      yield new Assertion(
         description: 'a connect hook sees the connections opened before its own',
         fallback: 'The registry is wrong: ' . json_encode([$connected, $seen, count($Client->Connections->Connections)])
      )
         ->expect([$connected, $seen, count($Client->Connections->Connections)])
         ->to->be([[true, true], [0, 1, 'closed'], 1])
         ->assert();

      // @ A hook that throws closes its connection. A disconnect hook that throws leaves nothing closed
      //   in the registry
      $seen = [];
      $Client->onClientConnect = static function (): never {
         throw new RuntimeException('of the connect hook');
      };
      $Kept = array_values($Client->Connections->Connections)[0];
      try {
         $Client->connect();
      }
      catch (RuntimeException $Exception) {
         $seen[] = $Exception->getMessage();
      }
      $Client->onClientDisconnect = static function (): never {
         throw new RuntimeException('of the disconnect hook');
      };
      try {
         $Kept->close();
      }
      catch (RuntimeException $Exception) {
         $seen[] = $Exception->getMessage();
      }

      yield new Assertion(
         description: 'a hook that throws leaves no closed connection in the registry',
         fallback: 'The registry is wrong: ' . json_encode([$seen, count($Client->Connections->Connections)])
      )
         ->expect([$seen, $Client->Connections->Connections])
         ->to->be([['closed', 'of the connect hook', 'of the disconnect hook'], []])
         ->assert();

      // @ A dial reads the TLS options with no `__get()`: PHP does not call it a second time for the
      //   dial of a signal handler that runs inside it, and that one would throw
      $Client = new class (TCP_Client_CLI::MODE_EMBEDDED) extends TCP_Client_CLI {
         /** @var array<int,string> */
         public array $asked = [];

         public function __get (string $name): mixed
         {
            $this->asked[] = $name;

            return parent::__get($name);
         }
      };
      $Client->configure(new TCP_Client_CLI\Configs(host: '127.0.0.1', port: $port));

      yield new Assertion(
         description: 'a dial asks nothing of `__get()`',
         fallback: 'A dial went through __get(): ' . json_encode($Client->asked)
      )
         ->expect([is_resource($Client->connect()), $Client->asked, $Client->secure])
         ->to->be([true, [], null])
         ->assert();
      array_values($Client->Connections->Connections)[0]->close();
      fclose($Listener);
   })
);
