<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;


if (! class_exists('U1159Connection', false)) {
   class U1159Connection extends Connection
   {
      public bool $closed = false;

      /**
       * @param resource $Socket
       * @param int $writes The answers written on it.
       * @param int $swept How many of them the one-second sweep saw.
       * @param int $since Seconds since the sweep last saw a new one.
       */
      public function __construct (mixed &$Socket, int $writes, int $swept, int $since)
      {
         $this->Socket = $Socket;
         $this->timers = [];
         $this->expiration = 15;
         $this->ip = '127.0.0.1';
         $this->port = 12345;
         $this->encrypted = false;
         $this->handshaking = false;
         $this->handshakeTimer = 0;
         $this->status = Connections::STATUS_ESTABLISHED;
         $this->started = time();
         $this->used = time() - $since;
         $this->writes = $writes;
         $this->expiredWrites = $swept;
      }

      public function close (): true
      {
         $this->closed = true;
         $this->status = Connections::STATUS_CLOSED;
         unset(Connections::$Connections[array_search($this, Connections::$Connections, true)]);

         return true;
      }
   }
}

/**
 * What a reload hands back, pass by pass, and what a recycle does (`shed()`).
 *
 * A reload leaves the server without a worker until the last one is gone, so
 * it closes a connection nobody uses, one that was never used included. A
 * request on the wire is not cut: a connection just opened, or answered since
 * the pass before, is left one more pass. The first pass has none before it
 * and asks the one-second sweep, which says when it last saw a new answer: the
 * pass leaves what was not idle for a whole second, not what the sweep has not
 * seen yet — an answer it saw a moment ago is as fresh as one it did not see.
 *
 * Neither drain closes a connection with work of its own: a request read and
 * not answered, half a request, output still owed, or part of a TLS record,
 * which only `expired` tells. Once a whole record came, it is idle again.
 *
 * A recycle closes the answered ones at once and leaves the never used ones,
 * as before; only it takes the protocol upgrades off the worker's bus, which
 * the replacement of its slot reads from then on.
 *
 * No case waits, nor depends on how long a pass takes: "just now" is a minute
 * ahead of the clock, "long ago" a minute behind it. The two that need the time
 * itself are run again when it went by under them: one a wall second of its own,
 * the other less than the quarter of a second a connection just opened is given.
 */
return new Test(
   description: 'A reload sheds idle and never used connections, one pass after they were last in use',
   test: new Assertions(Case: function (): Generator {
      $Saved = Connections::$Connections;
      $Upgrades = HTTP_Server_CLI::$Upgrades;

      $Pairs = [];
      $detached = 0;
      try {
         /**
          * A connection with nothing to read on its socket: $age seconds old, $read bytes received,
          * its last new answer seen $since seconds ago; $state is what else is set on it.
          *
          * @param array<string,mixed> $state
          */
         $Open = static function (
            int $writes, int $swept, int $since = 60, float $age = 60.0, int $read = 0, array $state = []
         ) use (&$Pairs): U1159Connection {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open a socket pair.');
            }
            $Pairs[] = $Pair;
            $Connection = new U1159Connection($Pair[0], $writes, $swept, $since);
            Closure::bind(function () use ($age, $read, $state): void {
               $this->startedNS = (int) hrtime(true) - (int) ($age * 1_000_000_000);
               $this->readBytes = $read;
               foreach ($state as $property => $value) {
                  $this->{$property} = $value;
               }
            }, $Connection, Packages::class)();

            return $Connection;
         };
         /** @var Closure(bool): Closure(): void A node on a reload or on a recycle; the closure runs one pass. */
         $Drain = static function (bool $reloading): Closure {
            $Node = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
            Closure::bind(function () use ($reloading): void {
               $this->reloading = $reloading;
            }, $Node, TCP_Server_CLI::class)();

            return Closure::bind(function (): void {
               $this->shed();
            }, $Node, HTTP_Server_CLI::class);
         };
         HTTP_Server_CLI::$Upgrades = ['U1159' => [
            'wire' => static function (): void {},
            'detach' => static function () use (&$detached): void {
               $detached++;
            },
            'limit' => 0,
         ]];
         $Cases = static fn (): array => [
            'answered long ago' => $Open(3, 3),
            'answered just before the sweep' => $Open(3, 3, since: -60),
            'answered since the sweep' => $Open(3, 2),
            'answered again between two passes' => $Open(3, 2),
            'answered long ago, half a request read' => $Open(3, 3, state: ['carry' => 'GET / HTTP/1.1']),
            'answered long ago, output pending' => $Open(3, 3, state: ['pendingBuffer' => 'late']),
            'answered long ago, part of a TLS record here' => $Open(3, 3, state: ['encrypted' => true, 'expired' => true]),
            'answered long ago over TLS, nothing pending' => $Open(3, 3, state: ['encrypted' => true]),
            'never used, open for long' => $Open(0, 0),
            'never used, just opened' => $Open(0, 0, age: -60.0),
            'never used, part of its first TLS record here' => $Open(0, 0, state: ['encrypted' => true, 'expired' => true]),
            'its request was read, no answer yet' => $Open(0, 0, read: 40),
         ];
         /**
          * Run three passes; the pass that closed each connection, 0 for none.
          *
          * @return array<string,int>
          */
         $Follow = static function (array $Connections, Closure $Pass): array {
            Connections::$Connections = array_values($Connections);
            $Closed = array_fill_keys(array_keys($Connections), 0);
            for ($pass = 1; $pass <= 3; $pass++) {
               $Pass();
               foreach ($Connections as $name => $Connection) {
                  if ($Connection->closed && $Closed[$name] === 0) {
                     $Closed[$name] = $pass;
                  }
               }
               if ($pass === 1) {
                  $Connections['answered again between two passes']->writes++;
               }
            }

            return $Closed;
         };

         $Reload = $Follow($Cases(), $Drain(true));
         $reloadDetached = $detached;
         $detached = 0;
         $Recycle = $Follow($Cases(), $Drain(false));

         yield new Assertion(description: 'a reload: the pass that closes each connection (0: none)')
            ->expect($Reload, Op::Identical, [
               'answered long ago' => 1,
               'answered just before the sweep' => 2,
               'answered since the sweep' => 2,
               'answered again between two passes' => 3,
               'answered long ago, half a request read' => 0,
               'answered long ago, output pending' => 0,
               'answered long ago, part of a TLS record here' => 0,
               'answered long ago over TLS, nothing pending' => 1,
               'never used, open for long' => 1,
               'never used, just opened' => 0,
               'never used, part of its first TLS record here' => 0,
               'its request was read, no answer yet' => 0,
            ])
            ->assert();

         yield new Assertion(description: 'a recycle: answered ones at once, never used ones never, nor one with work of its own')
            ->expect($Recycle, Op::Identical, [
               'answered long ago' => 1,
               'answered just before the sweep' => 1,
               'answered since the sweep' => 1,
               'answered again between two passes' => 1,
               'answered long ago, half a request read' => 0,
               'answered long ago, output pending' => 0,
               'answered long ago, part of a TLS record here' => 0,
               'answered long ago over TLS, nothing pending' => 1,
               'never used, open for long' => 0,
               'never used, just opened' => 0,
               'never used, part of its first TLS record here' => 0,
               'its request was read, no answer yet' => 0,
            ])
            ->assert();

         yield new Assertion(description: 'the upgrades leave the slot\'s bus on a recycle only: a reload forks no replacement to read it')
            ->expect([$reloadDetached, $detached], Op::Identical, [0, 3])
            ->assert();

         // @ Seen by the sweep in the wall second before this one: a moment ago, or almost two
         //   seconds — whole, in one second of the clock, or again
         do {
            $second = time();
            $Fresh = $Open(3, 3, since: 1);
            Connections::$Connections = [$Fresh];
            $Drain(true)();
         } while (time() !== $second);

         yield new Assertion(description: 'the first pass leaves a connection whose last answer the sweep saw in the second before')
            ->expect($Fresh->closed, Op::Identical, false)
            ->assert();

         // @ The one just opened, by the real clock, once it is older than a pass
         $Pass = $Drain(true);
         do {
            $opened = hrtime(true);
            $Aged = $Open(0, 0, age: 0.0);
            Connections::$Connections = [$Aged];
            $Pass();
         } while (hrtime(true) - $opened > 200_000_000);
         $young = $Aged->closed;
         Closure::bind(function (): void {
            $this->startedNS -= 120_000_000_000;
         }, $Aged, Packages::class)();
         $Pass();

         yield new Assertion(description: 'a connection just opened is left until it is older than a pass')
            ->expect([$young, $Aged->closed], Op::Identical, [false, true])
            ->assert();
      }
      finally {
         HTTP_Server_CLI::$Upgrades = $Upgrades;
         Connections::$Connections = $Saved;
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }
   })
);
