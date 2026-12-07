<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Repeating;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;


/**
 * One listener readiness drains the accept backlog (TCP-83), in process on
 * loopback: a burst queued before the call is accepted by one `connect()`,
 * at most `ACCEPTS` per call, the rest by the next; the drain's empty accept
 * neither waits nor counts a refusal, while the reported one still counts
 * its failure; a refusal of the peer alone (`peer`, `blacklist`, `ip`) lets
 * the drain go on, any other stops it with the rest left queued, and a
 * worker-wide ceiling already reached (`capacity`, `headroom`, pending
 * handshakes, a zero one counted as one) stops it before an accept it would
 * refuse; a worker that starts recycling mid-drain stops it; `connect()`
 * returns whether any connection was admitted.
 *
 * The loop is a stub that offers recurring timers, so a connection's idle
 * expiration rides the supervision sweep and no `Timer` alarm is armed; the
 * accept calls are counted, and refusals forced, through a subclass of the
 * registry. A client bound to 127.0.0.2 needs the Linux loopback /8.
 */
return new Test(
   description: 'TCP accept: one readiness drains the backlog up to its budget, stopping at a worker-wide refusal or recycling',
   test: function () {
      // ! A loop that registers every socket but the ones it is told to
      //   refuse, running a hook on each registration
      $Loop = new class implements Events, Loops, Repeating {
         public int $adds = 0;
         /** @var array<int,true> */
         public array $refuse = [];
         public null|Closure $Hook = null;
         public function add ($Socket, int $flag, $payload): bool
         {
            $this->adds++;
            if ($this->Hook !== null) {
               ($this->Hook)();
            }

            return isSet($this->refuse[$this->adds]) === false;
         }
         public function del ($Socket, int $flag): bool { return true; }
         public function loop (): void {}
         public function destroy (): void {}
         public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool { return false; }
         public function defer (float|int $deadline, Closure $Callback): int { return 0; }
         public function cancel (int $ID): bool { return false; }
         public function interrupt (Fiber $Fiber, Throwable $Throwable): bool { return false; }
         public function repeat (float $interval, Closure $Callback, float $slack = 0.0): int { return 1; }
      };
      $segments = Display::$segments;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $context = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $recycling = TCP_Server_CLI::$recycling;
      $ceilings = [
         TCP_Server_CLI::$maxConnections,
         TCP_Server_CLI::$headroom,
         TCP_Server_CLI::$maxConnectionsPerIP,
         TCP_Server_CLI::$maxPendingHandshakes,
      ];
      $socketTimeout = (string) ini_get('default_socket_timeout');
      $Clients = [];
      Display::show(Display::NONE);

      try {
         // ! Plain TCP — no TLS context left by another spec — and an accept
         //   that waits would wait 2 s
         TCP_Server_CLI::$context = [];
         ini_set('default_socket_timeout', '2');
         $Server = new TCP_Server_CLI(Modes::Test);
         TCP_Server_CLI::$Event = $Loop;
         TCP_Server_CLI::$recycling = false;
         TCP_Server_CLI::$maxConnections = 0;
         TCP_Server_CLI::$headroom = 0;
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         // ! A loopback listener as the server's socket, its backlog above the
         //   budget: a full backlog would hold the burst's dials in SYN retries
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0', $code, $message,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 512]])
         );
         yield assert(
            assertion: is_resource($Listener),
            description: 'loopback listener'
         );
         stream_set_blocking($Listener, false);
         new ReflectionProperty(TCP_Server_CLI::class, 'Socket')->setValue($Server, $Listener);
         $address = (string) stream_socket_get_name($Listener, false);
         // ! Queue `$count` connections from `$bind` on the listener's backlog
         $queue = static function (int $count, string $bind = '127.0.0.1') use ($address, &$Clients): void {
            for ($i = 0; $i < $count; $i++) {
               $Clients[] = stream_socket_client(
                  "tcp://$address", $code, $message, 1.0, STREAM_CLIENT_CONNECT,
                  stream_context_create(['socket' => ['bindto' => "$bind:0"]])
               );
            }
            usleep(50_000);
         };
         // ! The registry, counting its accept calls and reporting the
         //   refusals a case forces in place of admitting
         $Collection = new class ($Server) extends Connections {
            public int $accepts = 0;
            /** @var list<string> Refusals for the next accepted sockets, in order */
            public array $forced = [];
            /** @return resource|false */
            protected function accept (bool $reported)
            {
               $this->accepts++;

               return parent::accept($reported);
            }
            protected function admit ($Socket): null|string
            {
               // ? A forced refusal: the socket is closed as a refused one is
               if ($this->forced !== []) {
                  @fclose($Socket);

                  return array_shift($this->forced);
               }

               return parent::admit($Socket);
            }
         };
         // ! One readiness: [whether admitted, accept calls, seconds taken]
         $drain = static function () use ($Collection): array {
            $accepts = $Collection->accepts;
            $started = hrtime(true);
            $admitted = $Collection->connect();

            return [$admitted, $Collection->accepts - $accepts, (hrtime(true) - $started) / 1e9];
         };
         // ! The per-readiness budget; 1 where no drain exists (one accept per readiness)
         $Class = new ReflectionClass(Connections::class);
         $budget = $Class->hasConstant('ACCEPTS') ? (int) $Class->getConstant('ACCEPTS') : 1;
         $refusals = static fn (): int => array_sum(Connections::$refused);
         $live = static fn (): int => count(Connections::$Connections);

         // @ A burst of 5: one readiness accepts all of them, then finds the backlog empty
         $accepted = Connections::$accepted;
         $refused = $refusals();
         $errors = Connections::$errors['connection'];
         $queue(5);
         [$admitted, $calls, $elapsed] = $drain();
         yield assert(
            assertion: $admitted === true
               && Connections::$accepted - $accepted === 5
               && $live() === 5
               && $calls === 6,
            description: "a burst of 5 queued connections: one connect() accepts all 5 ($calls accept calls)"
         );
         yield assert(
            assertion: $refusals() === $refused
               && Connections::$errors['connection'] === $errors
               && $elapsed < 0.5,
            description: sprintf('the drain ends on the empty backlog at once (%.3f s), counting no refusal nor error', $elapsed)
         );

         // @ The budget: ACCEPTS + 3 queued — one readiness takes ACCEPTS, the next the rest
         $accepted = Connections::$accepted;
         $queue($budget + 3);
         [, $firstCalls] = $drain();
         $first = Connections::$accepted - $accepted;
         [, $secondCalls] = $drain();
         $second = Connections::$accepted - $accepted - $first;
         yield assert(
            assertion: $budget >= 2
               && $first === $budget && $firstCalls === $budget
               && $second === 3 && $secondCalls === 4,
            description: "at most ACCEPTS ($budget) per readiness: $first in $firstCalls calls, then $second in $secondCalls"
         );

         // @ A refusal of one peer lets the drain go on: two refused by the
         //   per-IP ceiling around one admitted from another address
         $accepted = Connections::$accepted;
         $perIP = Connections::$refused['ip'];
         $before = $live();
         TCP_Server_CLI::$maxConnectionsPerIP = 1;
         $queue(1);
         $queue(1, '127.0.0.2');
         $queue(1);
         [$admitted, $calls] = $drain();
         TCP_Server_CLI::$maxConnectionsPerIP = 0;
         yield assert(
            assertion: $admitted === true
               && Connections::$refused['ip'] - $perIP === 2
               && Connections::$accepted - $accepted === 1
               && $live() - $before === 1
               && $calls === 4,
            description: "per-IP refusals of the 1st and 3rd do not stop the drain: the 2nd admitted ($calls accept calls)"
         );

         // @ So does the blacklist: two blacklisted around one admitted from another address
         $accepted = Connections::$accepted;
         $blacklisted = Connections::$refused['blacklist'];
         Connections::$blacklist['127.0.0.1'] = true;
         $queue(1);
         $queue(1, '127.0.0.2');
         $queue(1);
         [$admitted, $calls] = $drain();
         unset(Connections::$blacklist['127.0.0.1']);
         yield assert(
            assertion: $admitted === true
               && Connections::$refused['blacklist'] - $blacklisted === 2
               && Connections::$accepted - $accepted === 1
               && $calls === 4,
            description: "blacklisted 1st and 3rd do not stop the drain: the 2nd admitted ($calls accept calls)"
         );

         // @ Every refusal takes its side of the drain: the peer's own go on,
         //   any other stops it with the rest queued for the next readiness
         $Sides = [];
         foreach (Connections::REFUSALS as $reason) {
            $Collection->forced = [$reason];
            $queue(2);
            [, $calls] = $drain();
            $Sides[$reason] = match ($calls) {
               3 => 'continues',
               1 => 'stops',
               default => "$calls calls",
            };
            // ? The connection a stop left queued, for the next reason
            if ($calls === 1) {
               $drain();
            }
         }
         $Collection->forced = [];
         $expected = [
            'accept' => 'stops', 'peer' => 'continues', 'blacklist' => 'continues',
            'capacity' => 'stops', 'headroom' => 'stops', 'ip' => 'continues',
            'handshakes' => 'stops', 'loop' => 'stops',
         ];
         $observed = implode(', ', array_map(
            static fn (string $reason, string $side): string => "$reason $side",
            array_keys($Sides), $Sides
         ));
         yield assert(
            assertion: $Sides === $expected,
            description: "each refusal takes its side of the drain: $observed"
         );

         // @@ A worker-wide ceiling stops the drain: with room for one, the
         //    drain admits it and stops before an accept the ceiling would
         //    refuse; full, the reported connection is refused and false is
         //    returned; the last one stays queued
         foreach (['capacity', 'headroom'] as $ceiling) {
            $shed = Connections::$refused[$ceiling];
            $accepted = Connections::$accepted;
            $room = $live() + 1;
            if ($ceiling === 'capacity') {
               TCP_Server_CLI::$maxConnections = $room;
            }
            else {
               TCP_Server_CLI::$headroom = Select::CAPACITY - $room;
            }
            $queue(3);
            [$roomy, $roomyCalls] = $drain();
            [$full, $fullCalls] = $drain();
            $shed = Connections::$refused[$ceiling] - $shed;
            TCP_Server_CLI::$maxConnections = 0;
            TCP_Server_CLI::$headroom = 0;
            [$later, $laterCalls] = $drain();
            yield assert(
               assertion: $roomy === true && $roomyCalls === 1
                  && $full === false && $fullCalls === 1 && $shed === 1
                  && $later === true && $laterCalls === 2
                  && Connections::$accepted - $accepted === 2,
               description: "at $ceiling: room for 1 admits it with no accept beyond ($roomyCalls call); full refuses the reported one and returns false ($fullCalls call, $shed shed); the last waits"
            );
         }

         // @ The event loop's refusal stops it too, after an admission: true is returned
         $accepted = Connections::$accepted;
         $before = $live();
         $loop = Connections::$refused['loop'];
         $Loop->refuse = [$Loop->adds + 2 => true];
         $queue(3);
         [$admitted, $calls] = $drain();
         $loopShed = Connections::$refused['loop'] - $loop;
         $stopped = Connections::$accepted - $accepted;
         $Loop->refuse = [];
         [, $laterCalls] = $drain();
         yield assert(
            assertion: $admitted === true && $loopShed === 1 && $stopped === 2 && $calls === 2
               && $live() - $before === 2
               && Connections::$accepted - $accepted === 3 && $laterCalls === 2,
            description: "the 2nd of 3 shed by the loop: the drain stops ($calls calls) and still returns true; the 3rd waits for the next"
         );

         // @ Recycling that starts mid-drain stops it: the admission that spent
         //   the dispatch limit is the last of the readiness
         $accepted = Connections::$accepted;
         $Loop->Hook = static function (): void {
            TCP_Server_CLI::$recycling = true;
         };
         $queue(3);
         [, $calls] = $drain();
         $recycled = Connections::$accepted - $accepted;
         $Loop->Hook = null;
         TCP_Server_CLI::$recycling = false;
         [, $laterCalls] = $drain();
         yield assert(
            assertion: $recycled === 1 && $calls === 1
               && Connections::$accepted - $accepted === 3 && $laterCalls === 3,
            description: 'a worker that starts recycling mid-drain accepts no more; the backlog waits'
         );

         // @ A zero pending-handshake ceiling counts as one, in the guard as in
         //   admission: a reported TLS connection refused for its peer leaves
         //   none pending, so the drain admits the next
         $pending = Connections::$pendingHandshakes;
         $accepted = Connections::$accepted;
         TCP_Server_CLI::$context = ['ssl' => []];
         TCP_Server_CLI::$maxPendingHandshakes = 0;
         $Collection->forced = ['peer'];
         $queue(2);
         [$admitted, $calls] = $drain();
         $Collection->forced = [];
         yield assert(
            assertion: $pending === 0 && $admitted === true && $calls === 2
               && Connections::$accepted - $accepted === 1,
            description: "a zero pending-handshake ceiling counts as one: after a peer refusal the drain admits the next TLS connection ($calls calls)"
         );

         // @ The pending-handshake ceiling stops the drain before an accept it
         //   would refuse: the TLS connection admitted reaches it
         $handshakes = Connections::$refused['handshakes'];
         $accepted = Connections::$accepted;
         TCP_Server_CLI::$context = ['ssl' => []];
         TCP_Server_CLI::$maxPendingHandshakes = Connections::$pendingHandshakes + 1;
         $queue(2);
         [$admitted, $calls] = $drain();
         $pending = Connections::$refused['handshakes'] - $handshakes;
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$maxPendingHandshakes = $ceilings[3];
         [, $laterCalls] = $drain();
         yield assert(
            assertion: $admitted === true && $calls === 1 && $pending === 0
               && Connections::$accepted - $accepted === 2 && $laterCalls === 2,
            description: "at the pending-handshake ceiling the drain stops before its next accept ($calls call, $pending refused); the next readiness takes it"
         );

         // @ The reported accept still counts its failure (an empty backlog, no wait)
         $refused = Connections::$refused['accept'];
         $errors = Connections::$errors['connection'];
         ini_set('default_socket_timeout', '0');
         [$admitted, $calls] = $drain();
         ini_set('default_socket_timeout', '2');
         yield assert(
            assertion: $admitted === false && $calls === 1
               && Connections::$refused['accept'] - $refused === 1
               && Connections::$errors['connection'] - $errors === 1,
            description: 'a readiness whose own accept fails counts one accept refusal and one error'
         );
      }
      finally {
         foreach ($Clients as $Client) {
            if (is_resource($Client)) {
               @fclose($Client);
            }
         }
         if (isSet($Listener) && is_resource($Listener)) {
            fclose($Listener);
         }
         foreach (Connections::$Connections as $Connection) {
            $Connection->close();
         }
         Connections::$Connections = [];
         Connections::$blacklist = [];
         Connections::$ipConnections = [];
         // ! The supervision sweep the stub loop armed: back to none
         $Registry = new ReflectionClass(Connections::class);
         $Registry->getProperty('Supervised')->setValue(null, []);
         $Registry->getProperty('Sweeper')->setValue(null, null);
         $Registry->getProperty('sweep')->setValue(null, 0);
         TCP_Server_CLI::$recycling = $recycling;
         [
            TCP_Server_CLI::$maxConnections,
            TCP_Server_CLI::$headroom,
            TCP_Server_CLI::$maxConnectionsPerIP,
            TCP_Server_CLI::$maxPendingHandshakes,
         ] = $ceilings;
         ini_set('default_socket_timeout', $socketTimeout);
         if ($context !== null) {
            TCP_Server_CLI::$context = $context;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         Display::show($segments);
      }
   }
);
