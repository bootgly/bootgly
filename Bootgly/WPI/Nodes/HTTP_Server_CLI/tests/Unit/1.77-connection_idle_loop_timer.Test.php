<?php

use Io\Poll\Context;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Events\Timer\Registry;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections\Peer;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;


/**
 * The idle expiration of a TCP connection has one owner per worker: the event
 * loop when it offers recurring timers (`Repeating`), the static `Timer`
 * otherwise — never both. On the loop the worker runs ONE supervision sweep,
 * a one-second recurring timer, whatever the number of connections: each
 * connection carries the wall second of its next periodic check
 * (`Connection::$due`) and no static task is registered, so the worker's
 * SIGALRM stays unarmed.
 *
 * It runs on `Select`, and on `Poll` where PHP ships `Io\Poll`: the private
 * `tick()` of each is what its `loop()` calls on every iteration; it is
 * driven by hand here, against the real clock.
 */
return new Test(
   description: 'A TCP connection should keep its idle expiration on the one supervision sweep of a loop that offers recurring timers, on the static Timer otherwise, and leave it on every close path',
   test: new Assertions(Case: function (): Generator {
      // ! The loops this spec runs on: `Select` always, `Poll` where PHP ships `Io\Poll` (8.6+);
      //   `BOOTGLY_REQUIRE_IO_POLL=1` turns a missing `Io\Poll` into a failure
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];
      $Supervised = new ReflectionProperty(Connections::class, 'Supervised');
      $supervised = static fn (Connection $Connection): bool
         => isset($Supervised->getValue()[spl_object_id($Connection)]);
      $Reporters = Throwables::$reporters;
      // ! A loop with no timers of its own: the connection stays on the static Timer
      $Legacy = new class implements Events, Loops, Scheduler {
         /** @var array<int> */
         public array $cancelled = [];
         public function add ($Socket, int $flag, $payload): bool { return true; }
         public function del ($Socket, int $flag): bool { return true; }
         public function loop (): void {}
         public function destroy (): void {}
         public function schedule (Fiber $Fiber, mixed $value = null, int $flag = self::SCHEDULE_READ): bool { return false; }
         public function defer (float|int $deadline, Closure $Callback): int { return 0; }
         public function cancel (int $ID): bool { $this->cancelled[] = $ID; return false; }
         public function interrupt (Fiber $Fiber, Throwable $Throwable): bool { return false; }
      };
      // ! A sleep a signal cannot cut short
      $wait = static function (int $until): void {
         while (($left = $until - (int) hrtime(true)) > 0) {
            usleep((int) max(1, min(20_000, $left / 1_000)));
         }
      };
      // ! Whole seconds a connection was armed for. The second it was armed in is one of those from
      //   `$since` to now, two of them when a boundary falls between: `$interval` when its due second
      //   fits one, else the distance from `$since`
      $ahead = static function (Connection $Connection, int $interval, int $since): int {
         $due = $Connection->due;

         return $due >= $since + $interval && $due <= time() + $interval ? $interval : $due - $since;
      };
      $Sockets = [];
      $Connecteds = [];
      // ! A real established loopback pair: the Connection needs a peer name
      $open = static function () use (&$Sockets, &$Connecteds): Connection {
         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener === false) {
            throw new RuntimeException('Could not create the loopback listener.');
         }
         $Sockets[] = $Listener;
         $Client = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), $code, $message, 2.0);
         $Accepted = stream_socket_accept($Listener, 2.0);
         if ($Client === false || $Accepted === false) {
            throw new RuntimeException('Could not establish the loopback pair.');
         }
         $Sockets[] = $Client;
         $Sockets[] = $Accepted;
         [$IP, $port] = Peer::parse((string) stream_socket_get_name($Accepted, true));

         $Connection = new Connection($Accepted, $IP, $port);
         $Connecteds[] = $Connection;

         return $Connection;
      };
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldHandler = pcntl_signal_get_handler(SIGALRM);
      $NS = 1_000_000_000;

      yield assert(
         assertion: class_exists(Context::class) || getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
         description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
      );

      foreach ($Loops as $Loop) {
         $name = $Loop === Poll::class ? 'Poll' : 'Select';
         $Reflection = new ReflectionClass($Loop);
         $tick = $Reflection->getMethod('tick');
         // ! Both loops keep their timers in one `Timers` engine
         $TimersProp = $Reflection->getProperty('Timers');
         $RepeatersProp = new ReflectionProperty(Timers::class, 'Repeaters');
         $repeatersOf = static fn (Select|Poll $Target): array => $RepeatersProp->getValue(
            $TimersProp->getValue($Target)
         );

         try {
            // ! Hermetic timer and server statics (same pattern as 1.4)
            Timer::del();
            TCP_Server_CLI::$context = [];
            $Server = new TCP_Server_CLI;
            $Connections = new Connections($Server);
            $Reactor = new $Loop($Connections);
            TCP_Server_CLI::$Event = $Reactor;

            $intervals = static fn (Select|Poll $Reactor): array => array_values(array_column($repeatersOf($Reactor), 'interval'));

            // @@ A) The loop is the owner: one sweep for the worker, no static
            //       task, so no alarm is armed
            TCP_Server_CLI::$connectionIdleTimeout = 1;
            $idle = $intervals($Reactor);
            $opened = time();
            $Idle = $open();
            $Busy = $open();
            $dues = [$ahead($Idle, 1, $opened), $ahead($Busy, 1, $opened)];

            yield assert(
               assertion: $idle === [] && $intervals($Reactor) === [$NS]
                  && $dues === [1, 1]
                  && $supervised($Idle) && $supervised($Busy)
                  && $Idle->timers === [] && $Busy->timers === []
                  && Registry::snapshot() === [],
               description: "[{$name}] on a loop with recurring timers the first connection arms one one-second sweep for the worker, every connection after it only joins — a due second each, no loop timer and no static Timer task of its own — observed: "
                  . json_encode(['idle' => $idle, 'loop' => $intervals($Reactor), 'dues' => $dues, 'timers' => [$Idle->timers, $Busy->timers], 'static' => Registry::snapshot()])
            );

            // @@ B) Idle expiration on the sweep: not before the interval, then
            //       the silent connection goes and the one that wrote is renewed once
            // ! The ticks are placed by what they must find, the deadline of the sweep's timer and the
            //   due second of the connections: a clock read before those opened would time the opening
            $sweeps = static fn (): int => (int) array_column($repeatersOf($Reactor), 'deadline')[0];
            $reach = static function (int $second) use ($sweeps, $wait): void {
               $wait($sweeps());
               while (time() < $second) {
                  usleep(1_000);
               }
            };
            // ! The early tick counts only when the clock, read after it, is still short of the sweep's
            //   deadline: past it that sweep is right to reap, and this process was only not scheduled in
            //   time. The leg is then made again, on two fresh connections that join the running sweep
            $tries = 0;
            do {
               if ($tries > 0) {
                  $Idle->close();
                  $Busy->close();
                  $Idle = $open();
                  $Busy = $open();
               }
               $tries++;
               $deadline = $sweeps();
               $wait($deadline - (int) (0.5 * $NS));
               $tick->invoke($Reactor);
               $early = [$Idle->status, $Busy->status];
               $timely = (int) hrtime(true) < $deadline;
            }
            while ($timely === false && $tries < 20);

            yield assert(
               assertion: $timely,
               description: "[{$name}] a tick placed half a second before the sweep's deadline ends before it — observed: late in all {$tries} tries: this process was not scheduled in time, or the tick itself waited, so the leg cannot tell an early reap from a due one"
            );

            $Busy->writes++;
            $reach(max($Idle->due, $Busy->due));
            $renewed = time();
            $tick->invoke($Reactor);
            $first = [$Idle->status, $Busy->status, $Idle->due, $supervised($Idle), $supervised($Busy), $ahead($Busy, 1, $renewed)];
            $reach($Busy->due);
            $tick->invoke($Reactor);
            $second = [$Busy->status, $Busy->due, $supervised($Busy), $intervals($Reactor)];

            yield assert(
               assertion: $early === [Connections::STATUS_ESTABLISHED, Connections::STATUS_ESTABLISHED]
                  && $first === [Connections::STATUS_CLOSED, Connections::STATUS_ESTABLISHED, 0, false, true, 1]
                  && $second === [Connections::STATUS_CLOSED, 0, false, [$NS]],
               description: "[{$name}] the silent connection is closed by the sweep that follows its interval — released from inside the walk — a write renews the other for exactly one more interval, and the sweep stays armed with nothing left to supervise — observed: "
                  . json_encode(['tries' => $tries, 'early' => $early, 'first' => $first, 'second' => $second])
            );

            // @@ C) close() takes the connection off the sweep and releases it
            TCP_Server_CLI::$connectionIdleTimeout = 3600;
            $opened = time();
            $Closed = $open();
            $before = [$ahead($Closed, 3600, $opened), $supervised($Closed)];
            $Closed->close();
            $after = [$Closed->due, $supervised($Closed)];
            $Closed->close();
            $Weak = WeakReference::create($Closed);
            array_pop($Connecteds);
            unset($Closed);
            gc_collect_cycles();

            yield assert(
               assertion: $before === [3600, true] && $after === [0, false] && $Weak->get() === null,
               description: "[{$name}] close() takes the connection off the sweep on its first transition — a second close is a no-op and the closed connection is collected — observed: "
                  . json_encode(['before' => $before, 'after' => $after, 'released' => $Weak->get() === null])
            );

            // @@ D) An expiration the loop cannot schedule leaves no check, anywhere
            TCP_Server_CLI::$connectionIdleTimeout = (int) ($Loop::HORIZON * 2);
            $Eternal = $open();
            $eternal = [$Eternal->due, $supervised($Eternal), $Eternal->timers, Registry::snapshot()];
            TCP_Server_CLI::$connectionIdleTimeout = 0;
            $Disabled = $open();
            $disabled = [$Disabled->due, $supervised($Disabled), $Disabled->timers, Registry::snapshot()];

            yield assert(
               assertion: $eternal === [0, false, [], []] && $disabled === [0, false, [], []],
               description: "[{$name}] an expiration beyond the loop horizon, like a disabled one, leaves the connection off the sweep and registers nothing on the static Timer — observed: "
                  . json_encode(['eternal' => $eternal, 'disabled' => $disabled])
            );

            // @@ E) watch(): a protocol's own check takes the place of the idle
            //       expiration; a throwing check is reported and starves no other;
            //       a non-positive interval stops the check
            $Watched = $open();
            $Beside = $open();
            $runs = [0, 0];
            $Reported = [];
            Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reported): void {
               $Reported[] = [$Throwable->getMessage(), array_keys($context), $context['origin'] ?? null];
            }];
            $installed = [
               $Watched->watch(1, static function () use (&$runs): void {
                  $runs[0]++;
                  throw new RuntimeException('check');
               }),
               $Beside->watch(1, static function () use (&$runs): void {
                  $runs[1]++;
               }),
               $supervised($Watched),
               $supervised($Beside)
            ];
            // ! Not due yet: the direct call is a no-op, like the sweep's
            $Watched->inspect($Watched->due - 1);
            $premature = $runs;
            $registered = (int) hrtime(true);
            $escaped = false;
            try {
               $wait($registered + (int) (2.1 * $NS));
               $swept = time();
               $tick->invoke($Reactor);
            }
            catch (Throwable) {
               $escaped = true;
            }
            Throwables::$reporters = $Reporters;
            $ran = $runs;
            // ! A sweep that keeps running is never armed anew: one more
            //   connection, seconds after it was armed, joins the same timer
            $sweep = array_keys($repeatersOf($Reactor));
            TCP_Server_CLI::$connectionIdleTimeout = 3600;
            $Joined = $open();
            $joined = [$supervised($Joined), array_keys($repeatersOf($Reactor)) === $sweep];
            $rearmed = $ahead($Watched, 1, $swept);
            $stopped = [$Watched->watch(0), $Watched->due, $supervised($Watched)];
            $Watched->inspect(time() + 3600);
            $Beside->close();
            $late = [$Beside->watch(1), $Beside->due, $supervised($Beside)];

            yield assert(
               assertion: $installed === [true, true, true, true] && $premature === [0, 0]
                  && $escaped === false && $ran === [1, 1]
                  && $Reported === [['check', ['origin', 'id'], 'loop.repeat']]
                  && $rearmed === 1
                  && $Watched->status === Connections::STATUS_ESTABLISHED
                  && $stopped === [true, 0, false] && $runs === [1, 1]
                  && $late === [true, 0, false] && $joined === [true, true],
               description: "[{$name}] watch() installs a check of its own in place of the idle expiration: it runs once per interval, a throwing one is reported, re-armed and starves no other; watch(0) stops it, a closed connection is never put back on the sweep, and a running sweep is joined, not armed anew — observed: "
                  . json_encode(['joined' => $joined, 'installed' => $installed, 'premature' => $premature, 'escaped' => $escaped, 'ran' => $ran, 'reported' => $Reported, 'rearmed' => $rearmed, 'stopped' => $stopped, 'runs' => $runs, 'late' => $late])
            );

            // @@ E2) A check is re-armed from the clock once it ran, not from the
            //        second its sweep started at: a sweep that read the clock
            //        seconds ago (earlier checks of the walk took time) must not
            //        leave the next check overdue — a WebSocket supervisor would
            //        run again at once and drop a peer it has just pinged
            TCP_Server_CLI::$connectionIdleTimeout = 0;
            $Due = new ReflectionProperty(Connection::class, 'due');
            $Paced = $open();
            $paces = 0;
            $Paced->watch(2, static function () use (&$paces): void {
               $paces++;
            });
            // ! Bracketed by one wall second, so the comparison is exact
            do {
               $second = time();
               $Due->setValue($Paced, $second - 3);
               $Paced->inspect($second - 3);
            }
            while (time() !== $second);
            $paced = [$paces >= 1, $Paced->due - $second];
            // ! The idle expiration, with activity seen by the late check
            TCP_Server_CLI::$connectionIdleTimeout = 2;
            $Renewed = $open();
            do {
               $second = time();
               $Renewed->writes++;
               $Due->setValue($Renewed, $second - 3);
               $Renewed->inspect($second - 3);
            }
            while (time() !== $second);
            $renewed = [$Renewed->status, $Renewed->used - $second, $Renewed->due - $second];
            // ! A check that stops itself stays stopped
            TCP_Server_CLI::$connectionIdleTimeout = 0;
            $Stopper = $open();
            $Stopper->watch(2, static function () use ($Stopper): void {
               $Stopper->watch(0);
            });
            $Due->setValue($Stopper, time() - 3);
            $Stopper->inspect(time());
            $stopper = [$Stopper->due, $supervised($Stopper), $Stopper->status];

            yield assert(
               assertion: $paced === [true, 2]
                  && $renewed === [Connections::STATUS_ESTABLISHED, 0, 2]
                  && $stopper === [0, false, Connections::STATUS_ESTABLISHED],
               description: "[{$name}] a check run by a sweep whose second is stale is re-armed one full interval from the clock — its own check and the idle expiration alike — and a check that stops itself is not re-armed — observed: "
                  . json_encode(['paced' => $paced, 'renewed' => $renewed, 'stopper' => $stopper])
            );

            // @@ F) The sweep follows the worker's loop: another loop gets a timer
            //       of its own, over its own connections only; a loop whose owner
            //       already runs the sweep — the worker's ticker does — is joined
            //       with no timer armed, and that sweep is what reaps
            TCP_Server_CLI::$connectionIdleTimeout = 3600;
            $Other = new $Loop($Connections);
            TCP_Server_CLI::$Event = $Other;
            $Moved = $open();
            $moved = [$intervals($Other), $supervised($Moved), $supervised($Joined), count($Supervised->getValue())];
            $Other->destroy();

            $Driven = new $Loop($Connections);
            TCP_Server_CLI::$Event = $Driven;
            Connections::sweep();
            TCP_Server_CLI::$connectionIdleTimeout = 1;
            // ! Bracketed by one wall second: the first sweep below runs before the connection is due
            do {
               $second = time();
               $Ridden = $open();
               $ridden = [$intervals($Driven), $supervised($Ridden), $supervised($Moved), $Ridden->due - $second];
               Connections::sweep();
               $ridden[] = $Ridden->status;
            }
            while (time() !== $second);
            while (time() < $Ridden->due) {
               usleep(1_000);
            }
            Connections::sweep();
            $ridden[] = $Ridden->status;
            $ridden[] = $intervals($Driven);
            $Driven->destroy();
            TCP_Server_CLI::$Event = $Reactor;

            yield assert(
               assertion: $moved === [[$NS], true, false, 1]
                  && $ridden === [[], true, false, 1, Connections::STATUS_ESTABLISHED, Connections::STATUS_CLOSED, []],
               description: "[{$name}] a different loop gets a sweep timer of its own over its own connections only; on a loop whose owner already calls sweep() a connection joins with no timer armed, and that call reaps it after its interval — observed: "
                  . json_encode(['moved' => $moved, 'ridden' => $ridden])
            );

            // @@ G) A loop without the capability keeps the static Timer, alone
            // ! That Timer arms the alarm of this process, due in a second: unhandled, it would kill a
            //   process that was not scheduled in time to reach the close() that disarms it
            pcntl_signal(SIGALRM, static function (): void {});
            TCP_Server_CLI::$Event = $Legacy;
            TCP_Server_CLI::$connectionIdleTimeout = 3600;
            $Static = $open();
            $ids = $Static->timers;
            $static = [count($ids), $Static->due, $supervised($Static), $ids === Registry::snapshot(), $Static->watch(5)];
            $Static->close();
            $released = [$Static->timers, Registry::snapshot(), $Legacy->cancelled];

            yield assert(
               assertion: $static === [1, 0, false, true, false] && $released === [[], [], []],
               description: "[{$name}] on a loop without recurring timers the expiration is one static Timer task, deleted on close; watch() installs nothing and says so, and the loop is asked to cancel nothing — observed: "
                  . json_encode(['static' => $static, 'released' => $released])
            );

            // @@ H) An instance that never ran its constructor still destructs
            $Shell = new ReflectionClass(Connection::class)->newInstanceWithoutConstructor();
            $Shell->timers = [];
            $failure = '';
            try {
               unset($Shell);
            }
            catch (Throwable $Throwable) {
               $failure = $Throwable->getMessage();
            }

            yield assert(
               assertion: $failure === '',
               description: "[{$name}] a connection built without its constructor (test doubles do) destructs cleanly — observed: {$failure}"
            );
         }
         finally {
            foreach ($Connecteds as $Connection) {
               try {
                  $Connection->close();
               }
               catch (Throwable) {
                  // ...
               }
            }
            foreach ($Sockets as $Socket) {
               if (is_resource($Socket)) {
                  @fclose($Socket);
               }
            }
            Throwables::$reporters = $Reporters;
            Timer::del();
            pcntl_signal(SIGALRM, $OldHandler);
            TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
            if ($oldContext !== null) {
               TCP_Server_CLI::$context = $oldContext;
            }
            if ($OldEvent !== null) {
               TCP_Server_CLI::$Event = $OldEvent;
            }
            // ! The next loop starts with no connection or socket of this one
            $Connecteds = [];
            $Sockets = [];
         }
      }
   })
);
