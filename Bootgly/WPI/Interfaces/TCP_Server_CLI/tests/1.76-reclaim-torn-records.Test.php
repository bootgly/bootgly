<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as Endpoint_Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;


/**
 * A full worker takes a slot back from a client that stalls or idles. A request
 * head that has arrived in part is neither for 2 s, and stalled after them.
 * Over TLS the part may sit inside a record that has not ended, which OpenSSL
 * does not hand over: the connection then looks as old as its last answer.
 *
 * - The verdict (`Connection::probe()`) for each kind of connection, with a
 *   clock of the spec's own: a head inside a record is judged as a plain one,
 *   and every other kind as it was — an idle one, a silent one, one whose
 *   answer is still going out, a body, HTTP/2, and raw TCP, which has no head.
 * - What dates that part (`Packages::reading()`): the read that finds it, and
 *   none of the later ones, however many bytes follow, until the record ends.
 *   A socket with nothing to read answers a read as OpenSSL does then. The
 *   read that ends a deferral, of a socket nothing says is ready, dates none:
 *   it only releases the request pipelined behind it.
 */
return new Test(
   description: 'Reclaim: over TLS, a request head inside a record that has not ended keeps its slot for 2 s, as a plain one does, and no longer',
   test: new Assertions(Case: function (): Generator {
      $Event = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $Decoder = TCP_Server_CLI::$Decoder;
      $Decoders = TCP_Server_CLI::$Decoders;
      $segments = Display::$segments;
      $idle = TCP_Server_CLI::$connectionIdleTimeout;
      $Pairs = [];

      // ! A protocol whose request never ends
      $Head = new class implements Decoder {
         public function decode (Endpoint_Packages $Package, string $buffer, int $size): States
         {
            $Package->consumed = 0;

            return States::Incomplete;
         }
      };
      /** @param array<string,mixed> $state */
      $Open = static function (array $state) use (&$Pairs): Connection {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not open a socket pair.');
         }
         stream_set_blocking($Pair[0], false);
         $Pairs[] = $Pair;
         $Connection = new Connection($Pair[0], '127.0.0.1', 40_000 + count($Pairs));
         Closure::bind(function () use ($state): void {
            foreach ($state as $property => $value) {
               if ($property === 'tornAt') {
                  self::$Torn ??= new WeakMap;
                  self::$Torn[$this] = $value;
                  continue;
               }
               $this->{$property} = $value;
            }
         }, $Connection, Packages::class)();

         return $Connection;
      };

      try {
         Display::show(Display::NONE);
         TCP_Server_CLI::$Decoders = [];
         // ! No idle timer: without a loop it arms this process's SIGALRM, which
         //   nothing handles here — the runner would die a second later
         TCP_Server_CLI::$connectionIdleTimeout = 0;

         // @@ The verdict
         // ! A minute of life, the last answer or read long ago; the reclaim's age is 2 s
         $now = 1_000_000;
         $answered = ['started' => $now - 60, 'startedNS' => 1, 'writes' => 3, 'expiredWrites' => 3, 'used' => $now - 50];
         $silent = ['started' => $now - 60, 'startedNS' => 1, 'writes' => 0, 'expiredWrites' => 0];
         $torn = static fn (int $age): array => ['encrypted' => true, 'expired' => true, 'tornAt' => $now - $age];
         $Judge = Closure::bind(static fn (): Closure => Connection::probe(), null, Connection::class)();
         /** @param array<string,mixed> $state */
         $Score = static function (array $state, null|Decoder $Protocol = null) use ($Open, $Judge, $Head, $now): string {
            TCP_Server_CLI::$Decoder = $Protocol ?? $Head;
            $score = $Judge($Open($state), $now, 60_000_000_001, 2);

            // :
            return match (true) {
               $score < 0 => 'stalled for ' . ($now + $score + 1) . ' s',
               $score > 0 => 'idle for ' . ($now - $score + 1) . ' s',
               default => 'spared',
            };
         };
         // ! The two states of an HTTP/2 connection and of a body live in a decoder of the connection
         $Own = clone $Head;
         $Verdicts = [
            'plain head, 1 s' => $Score([...$answered, 'carry' => 'GET', 'carryStarted' => $now - 1]),
            'plain head, 2 s' => $Score([...$answered, 'carry' => 'GET', 'carryStarted' => $now - 2]),
            'answered, a head in a record, 1 s' => $Score([...$answered, ...$torn(1)]),
            'answered, a head in a record, 2 s' => $Score([...$answered, ...$torn(2)]),
            'never answered, a head in a record, 1 s' => $Score([...$silent, ...$torn(1)]),
            'never answered, a head in a record, 2 s' => $Score([...$silent, ...$torn(2)]),
            // # The sweep notices earlier bytes and dates them now: that is not the head
            'never answered, a head in a record, 3 s, swept since' => $Score([...$silent, ...$torn(3), 'readAt' => $now - 1]),
            // # Every other kind
            'idle' => $Score($answered),
            'idle over TLS' => $Score([...$answered, 'encrypted' => true]),
            'idle over TLS, a date left behind' => $Score([...$answered, 'encrypted' => true, 'tornAt' => $now - 1]),
            'silent' => $Score($silent),
            'silent over TLS' => $Score([...$silent, 'encrypted' => true]),
            'a head in a record behind an answer going out' => $Score([...$answered, ...$torn(9), 'pendingBuffer' => 'x', 'pendingSince' => $now]),
            'a head in a record behind an answer nobody reads' => $Score([...$answered, ...$torn(1), 'pendingBuffer' => 'x', 'pendingSince' => $now - 7]),
            'HTTP/2 idle, part of a record here' => $Score([
               ...$answered, ...$torn(1), 'Decoder' => $Own, 'ReclaimableDecoder' => $Own, 'reclaimIdle' => true, 'readAt' => $now - 50,
            ]),
            'a body that stalls, part of a record here' => $Score([
               ...$answered, ...$torn(1), 'Decoder' => $Own, 'ReclaimableDecoder' => $Own, 'readAt' => $now - 5,
            ]),
            'a deferred answer, part of a record here' => $Score([...$answered, ...$torn(9), 'Decoder' => $Own]),
         ];
         // # No protocol: bytes, not heads
         TCP_Server_CLI::$Decoder = null;
         $Raw = $Open([...$answered, ...$torn(1)]);
         $score = $Judge($Raw, $now, 60_000_000_001, 2);
         $Verdicts['raw TCP over TLS, part of a record here'] = $score > 0 ? 'idle for ' . ($now - $score + 1) . ' s' : "score {$score}";

         // @@ The date
         TCP_Server_CLI::$Decoder = $Head;
         $Tell = Closure::bind(static fn (Packages $Package): array => [$Package->expired, Packages::$Torn[$Package] ?? null], null, Packages::class);
         $Date = Closure::bind(static function (Packages $Package, int $second): void {
            Packages::$Torn[$Package] = $second;
         }, null, Packages::class);
         $Dates = [];
         foreach (['TLS' => true, 'plain' => false] as $transport => $encrypted) {
            $Connection = $Open(['encrypted' => $encrypted]);
            [$Socket, $Client] = $Pairs[array_key_last($Pairs)];
            $before = time();
            $Connection->reading($Socket);
            [$here, $first] = $Tell($Connection);
            // ! Dated by hand, to see whether a later read moves it
            $encrypted && $Date($Connection, 7);
            $Connection->reading($Socket);
            $Connection->reading($Socket);
            [, $later] = $Tell($Connection);
            fwrite($Client, 'GET /');
            $Connection->reading($Socket);
            $ended = $Tell($Connection);
            // ! That request is over: a head still held has a date of its own (`carryStarted`)
            Closure::bind(function (): void {
               $this->carry = '';
            }, $Connection, Packages::class)();
            $Connection->reading($Socket);
            [$again, $next] = $Tell($Connection);
            $Dates[$transport] = [
               'part of a record is here' => $here,
               'dated by the read that finds it' => $first >= $before && $first <= time(),
               'then' => $later,
               'here once it ended, and its date' => $ended,
               'here with the next one' => $again,
               'which has a date of its own' => $next >= $before && $next <= time(),
            ];
         }
         // # A request held behind a deferred one: the read that releases it, once the
         //   deferral is over, and one of a ready socket while it is not
         $Held = [];
         foreach (['released' => null, 'still held' => $Own] as $when => $Holder) {
            $Connection = $Open(['encrypted' => true, 'carry' => 'GET /', 'Decoder' => $Holder]);
            [$Socket] = $Pairs[array_key_last($Pairs)];
            $Connection->reading($Socket);
            [$here, $date] = $Tell($Connection);
            $Held[$when] = [$here, $date !== null];
         }
      }
      finally {
         Display::show($segments);
         TCP_Server_CLI::$Decoder = $Decoder;
         TCP_Server_CLI::$Decoders = $Decoders;
         TCP_Server_CLI::$connectionIdleTimeout = $idle;
         if ($Event !== null) {
            TCP_Server_CLI::$Event = $Event;
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }

      yield new Assertion(description: 'a head inside a TLS record is spared for 2 s and stalled after them, as a plain one; every other kind is judged as before')
         ->expect($Verdicts, Op::Identical, [
            'plain head, 1 s' => 'spared',
            'plain head, 2 s' => 'stalled for 2 s',
            'answered, a head in a record, 1 s' => 'spared',
            'answered, a head in a record, 2 s' => 'stalled for 2 s',
            'never answered, a head in a record, 1 s' => 'spared',
            'never answered, a head in a record, 2 s' => 'stalled for 2 s',
            'never answered, a head in a record, 3 s, swept since' => 'stalled for 3 s',
            'idle' => 'idle for 50 s',
            'idle over TLS' => 'idle for 50 s',
            'idle over TLS, a date left behind' => 'idle for 50 s',
            'silent' => 'stalled for 60 s',
            'silent over TLS' => 'stalled for 60 s',
            'a head in a record behind an answer going out' => 'spared',
            'a head in a record behind an answer nobody reads' => 'stalled for 7 s',
            'HTTP/2 idle, part of a record here' => 'idle for 50 s',
            'a body that stalls, part of a record here' => 'stalled for 5 s',
            'a deferred answer, part of a record here' => 'spared',
            'raw TCP over TLS, part of a record here' => 'idle for 50 s',
         ])
         ->assert();

      yield new Assertion(description: 'the first read that finds part of a record dates it, a later one does not, and the next record has its own date; a plain connection has none')
         ->expect($Dates, Op::Identical, [
            'TLS' => [
               'part of a record is here' => true,
               'dated by the read that finds it' => true,
               'then' => 7,
               'here once it ended, and its date' => [false, null],
               'here with the next one' => true,
               'which has a date of its own' => true,
            ],
            'plain' => [
               'part of a record is here' => true,
               'dated by the read that finds it' => false,
               'then' => null,
               'here once it ended, and its date' => [true, null],
               'here with the next one' => true,
               'which has a date of its own' => false,
            ],
         ])
         ->assert();

      yield new Assertion(description: 'with a request held behind a deferred one: the read that releases it finds no part of a record, one before it does')
         ->expect($Held, Op::Identical, ['released' => [false, false], 'still held' => [true, true]])
         ->assert();
   })
);
