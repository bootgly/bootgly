<?php

use Io\Poll\Context;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Loops;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ACI\Events\Signalling;
use Bootgly\ACI\Process\Signals;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Poll\Kernel;
use Bootgly\WPI\Events\Select;


/**
 * `Signalling::trap()` / `untrap()` on the Select and Poll reactors: signal
 * handlers owned by the loop, dispatched between callbacks at the top of a
 * pass and after an interrupted wait.
 *
 * Only SIGUSR1 and SIGUSR2 are raised, each always caught: the runner process
 * is the one signalled. Their dispositions, the asynchronous-signal switch and
 * the throwable reporters are captured first and restored in `finally`, once
 * per loop.
 */
return new Test(
   description: 'Select::trap() and Poll::trap() should run a signal handler on the loop between callbacks, keep out-of-band handlers dispatched, survive a throwing handler and restore what it found on untrap() and destroy()',
   test: new Assertions(Case: function (): Generator {
      // ! The loops this spec runs on: `Select` always, `Poll` where PHP ships `Io\Poll` (8.6+);
      //   `BOOTGLY_REQUIRE_IO_POLL=1` turns a missing `Io\Poll` into a failure
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      yield assert(
         assertion: class_exists(Context::class) || getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
         description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
      );

      // @@ The legs below, once per loop
      foreach ($Loops as $Loop) {
         $name = $Loop === Poll::class ? 'Poll' : 'Select';
         $Reflection = new ReflectionClass($Loop);
         $Handlers = $Reflection->getProperty('Handlers');
         $Connections = new class implements Connections {
            public function connect (): bool
            {
               return true;
            }
         };
         $reactor = static function () use (&$Connections, $Loop): Select|Poll {
            return new $Loop($Connections);
         };
         $MS = 1_000_000;
         // ! Every loop run is bounded: a handler that never comes cannot hang
         //   the runner — the run reports `expired` instead
         $run = static function (Select|Poll $Select, float $limit = 2.0) use ($MS): array {
            $expired = false;
            $Select->loop = true;
            $ID = $Select->repeat($limit, static function () use (&$expired, $Select): void {
               $expired = true;
               $Select->loop = false;
            });
            $started = (int) hrtime(true);
            $Select->loop();
            $elapsed = ((int) hrtime(true) - $started) / $MS;
            $Select->cancel($ID);

            return ['elapsed' => $elapsed, 'expired' => $expired];
         };
         // ! A descriptor that never becomes readable: the selector blocks on it
         $block = static function (Select|Poll $Select) use (&$Sockets): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
               throw new RuntimeException('Could not create the socket pair.');
            }
            $Sockets[] = $pair;
            $Select->add($pair[0], $Select::EVENT_READ, null);
         };
         // ! Tokens of one method's body — a call is pinned by token, not by text
         $count = static function (string $method, string $function) use ($Loop, $Reflection): int {
            $Target = $Loop === Poll::class && $method === 'check'
               ? new ReflectionClass(Kernel::class)
               : $Reflection;
            $Method = $Target->getMethod($method);
            $lines = array_slice(
               file((string) $Method->getFileName()),
               $Method->getStartLine() - 1,
               $Method->getEndLine() - $Method->getStartLine() + 1
            );
            $calls = 0;
            foreach (token_get_all('<?php ' . implode('', $lines)) as $token) {
               if (is_array($token) && $token[0] === T_STRING && $token[1] === $function) {
                  $calls++;
               }
            }

            return $calls;
         };
         $self = posix_getpid();
         // ! For a child: returns once this process sleeps in its wait, up to ~30 s
         $settle = static function () use ($self): void {
            $turns = 0;
            while (
               preg_match('/^\d+ \(.*\) [^S]/s', (string) @file_get_contents("/proc/{$self}/stat")) === 1
               && ++$turns < 30_000
            ) {
               usleep(1_000);
            }
         };
         $Sockets = [];
         $Reactors = [];
         $Reporters = Throwables::$reporters;
         $async = pcntl_async_signals(false);
         $Found = [
            SIGUSR1 => pcntl_signal_get_handler(SIGUSR1),
            SIGUSR2 => pcntl_signal_get_handler(SIGUSR2),
         ];
         // ! What the signals do before any loop traps them: two known closures,
         //   so "put back what it found" is an identity, and no raise ever meets
         //   a default action
         $Seen = [];
         $Base1 = static function (int $signal) use (&$Seen): void {
            $Seen[] = "base:{$signal}";
         };
         $Base2 = static function (int $signal) use (&$Seen): void {
            $Seen[] = "base:{$signal}";
         };

         try {
            pcntl_signal(SIGUSR1, $Base1, false);
            pcntl_signal(SIGUSR2, $Base2, false);

            // @@ A) The capability is optional: Loops gained nothing
            $names = static fn (string $interface): array => array_map(
               static fn (ReflectionMethod $Method): string => $Method->getName(),
               new ReflectionClass($interface)->getMethods()
            );
            $Legacy = new class implements Loops {
               public function add ($Socket, int $flag, $payload): bool { return true; }
               public function del ($Socket, int $flag): bool { return true; }
               public function loop (): void {}
               public function destroy (): void {}
            };

            yield assert(
               assertion: $names(Loops::class) === ['add', 'del', 'loop', 'destroy']
                  && $names(Scheduler::class) === ['schedule', 'defer', 'cancel', 'interrupt']
                  && array_values(array_diff($names(Signalling::class), $names(Loops::class))) === ['trap', 'untrap']
                  && $Legacy instanceof Signalling === false
                  && $reactor() instanceof Signalling
                  && is_subclass_of(Signalling::class, Loops::class),
               description: "[{$name}] Loops and Scheduler keep their methods, a loop written against Loops stays valid and is not Signalling, {$name} is — observed: "
                  . json_encode([$names(Loops::class), $names(Scheduler::class), $names(Signalling::class), $Legacy instanceof Signalling])
            );

            // @@ B) Signals a process cannot catch are refused before PHP is asked
            $Select = $reactor();
            $refused = [];
            foreach ([SIGKILL, SIGSTOP, 0, -1, 32, 33, 65, PHP_INT_MAX] as $signal) {
               try {
                  $Select->trap($signal, static function (): void {});
                  $refused[$signal] = false;
               }
               catch (InvalidArgumentException) {
                  $refused[$signal] = true;
               }
            }

            yield assert(
               assertion: in_array(false, $refused, true) === false
                  && $Handlers->getValue($Select) === []
                  && pcntl_signal_get_handler(SIGUSR1) === $Base1,
               description: "[{$name}] SIGKILL, SIGSTOP and numbers that are not catchable signals are refused with InvalidArgumentException and nothing is installed — observed: "
                  . json_encode($refused)
            );

            // @@ C) A loop that never trapped a signal installs, changes and
            //    restores nothing — destroy() included
            $Catchable = array_values(array_diff(range(1, 31), [SIGKILL, SIGSTOP]));
            $dispositions = static fn (): array => array_map(
               static fn (int $signal): mixed => pcntl_signal_get_handler($signal),
               $Catchable
            );
            $Before = $dispositions();
            $Select = $reactor();
            $block($Select);
            $released = $Select->untrap(SIGUSR1);
            $Select->destroy();
            $After = $dispositions();

            yield assert(
               assertion: $released === false && $Before === $After,
               description: "[{$name}] a loop without traps leaves every disposition identical through untrap() and destroy()"
            );

            // @@ D) A signal raised outside the wait runs at the top of the next
            //    pass, with its number; a handler that stops the loop is obeyed
            //    in that same pass
            $Select = $reactor();
            $Reactors[] = $Select;
            $block($Select);
            $Seen = [];
            $Select->trap(SIGUSR1, static function (int $signal) use (&$Seen, $Select): void {
               $Seen[] = $signal;
               $Select->loop = false;
            });
            $installed = pcntl_signal_get_handler(SIGUSR1);
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);

            yield assert(
               assertion: $Seen === [SIGUSR1] && $Run['expired'] === false && $Run['elapsed'] < 500.0
                  && $installed instanceof Closure && $installed !== $Base1,
               description: "[{$name}] a pending signal reaches the trapped handler on the first pass and the loop stops there, without waiting — observed: "
                  . json_encode([$Seen, $Run])
            );

            // @@ E) A signal raised during the wait wakes the selector. Its sender times the wake: a loop
            //    still asleep 1.35 s after the signal overslept. The bound counts from the signal, so a
            //    child that starts late does not use it up, nor does a woken loop that has no CPU yet
            $Seen = [];
            $Report = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Report === false) {
               throw new RuntimeException('Could not create the socket pair.');
            }
            $Sockets[] = $Report;
            $PID = pcntl_fork();
            if ($PID === 0) {
               $settle();
               usleep(150_000);
               posix_kill($self, SIGUSR1);
               usleep(1_350_000);
               $settle();
               fwrite($Report[1], 'overslept');
               // ! Hard exit — no shutdown handlers, no inherited output flush
               posix_kill(posix_getpid(), SIGKILL);
            }
            // ! 30 s: only the end of a wait for a signal that never comes
            $Run = $run($Select, 30.0);
            if ($PID > 0) {
               posix_kill($PID, SIGKILL);
               pcntl_waitpid($PID, $status);
            }
            stream_set_blocking($Report[0], false);
            $overslept = fread($Report[0], 16) === 'overslept';

            yield assert(
               assertion: $Seen === [SIGUSR1] && $Run['expired'] === false
                  && $Run['elapsed'] >= 100.0 && $overslept === false,
               description: "[{$name}] a signal sent 150 ms into a blocked wait interrupts it and runs the handler then — observed: "
                  . json_encode([$Seen, $Run, ['overslept' => $overslept]])
            );

            // @@ F) Out-of-band handlers keep running on the loop — beside a
            //    trapped one, and on a loop that trapped nothing
            $Seen = [];
            posix_kill($self, SIGUSR2);
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $Select->destroy();
            $beside = $Seen;

            $Bare = $reactor();
            $block($Bare);
            $Seen = [];
            pcntl_signal(SIGUSR2, static function (int $signal) use (&$Seen, $Bare): void {
               $Seen[] = "outside:{$signal}";
               $Bare->loop = false;
            }, false);
            posix_kill($self, SIGUSR2);
            $BareRun = $run($Bare);
            $Bare->destroy();
            pcntl_signal(SIGUSR2, $Base2, false);

            yield assert(
               assertion: $beside === ['base:' . SIGUSR2, SIGUSR1] && $Run['expired'] === false
                  && $Seen === ['outside:' . SIGUSR2] && $BareRun['expired'] === false && $BareRun['elapsed'] < 500.0,
               description: "[{$name}] a handler installed with pcntl_signal() is dispatched by the same pass as a trapped one, and by a loop with no trap at all — observed: "
                  . json_encode([$beside, $Seen, $Run, $BareRun])
            );

            // @@ G) One handler per signal: trapping again replaces it; untrap()
            //    puts back what the first trap found
            $Select = $reactor();
            $Reactors[] = $Select;
            $block($Select);
            $Seen = [];
            $Select->trap(SIGUSR1, static function () use (&$Seen): void {
               $Seen[] = 'first';
            });
            $Select->trap(SIGUSR1, static function () use (&$Seen, $Select): void {
               $Seen[] = 'second';
               $Select->loop = false;
            });
            $held = count($Handlers->getValue($Select));
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $first = $Select->untrap(SIGUSR1);
            $restored = pcntl_signal_get_handler(SIGUSR1);
            $second = $Select->untrap(SIGUSR1);

            yield assert(
               assertion: $Seen === ['second'] && $held === 1 && $Run['expired'] === false
                  && $first === true && $second === false && $restored === $Base1
                  && $Handlers->getValue($Select) === [],
               description: "[{$name}] the second trap of a signal replaces the first handler; untrap() answers true once and restores the handler found — observed: "
                  . json_encode([$Seen, $held, $first, $second, $restored === $Base1])
            );

            // @@ H) A handler that throws is reported once and the dispatch goes
            //    on: the other pending signal still runs in the same pass
            $Reported = [];
            Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reported): void {
               $Reported[] = [$Throwable->getMessage(), $context];
            }];
            $Seen = [];
            $Select->trap(SIGUSR1, static function () use (&$Seen): void {
               $Seen[] = 'throws';

               throw new RuntimeException('signal handler failure');
            });
            $Select->trap(SIGUSR2, static function (int $signal) use (&$Seen, $Select): void {
               $Seen[] = $signal;
               $Select->loop = false;
            });
            posix_kill($self, SIGUSR1);
            posix_kill($self, SIGUSR2);
            $thrown = null;
            try {
               $Run = $run($Select);
            }
            catch (Throwable $Throwable) {
               $thrown = $Throwable::class;
            }
            Throwables::$reporters = $Reporters;

            yield assert(
               assertion: $thrown === null && $Seen === ['throws', SIGUSR2]
                  && $Run['expired'] === false && $Run['elapsed'] < 500.0
                  && $Reported === [['signal handler failure', ['origin' => 'loop.signal', 'signal' => SIGUSR1]]],
               description: "[{$name}] the throwable goes to Throwables::notify() with its origin and signal, the loop keeps running and the second signal is handled in the same pass — observed: "
                  . json_encode([$thrown, $Seen, $Reported, $Run])
            );

            // @@ I) Re-entrancy: a handler releases itself, traps another signal
            //    and arms a timer — the timer runs in the same pass
            $Select->destroy();
            $Select = $reactor();
            $Reactors[] = $Select;
            $block($Select);
            $Seen = [];
            $Select->trap(SIGUSR1, static function () use (&$Seen, $Select): void {
               $Seen[] = 'one';
               $Select->untrap(SIGUSR1);
               $Select->trap(SIGUSR2, static function () use (&$Seen, $Select): void {
                  $Seen[] = 'two';
                  $Select->loop = false;
               });
               $Select->defer((int) hrtime(true), static function () use (&$Seen, $Select): void {
                  $Seen[] = 'timer';
                  $Select->loop = false;
               });
            });
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $swapped = pcntl_signal_get_handler(SIGUSR1) === $Base1
               && array_keys($Handlers->getValue($Select)) === [SIGUSR2];
            posix_kill($self, SIGUSR2);
            $Next = $run($Select);

            yield assert(
               assertion: $Seen === ['one', 'timer', 'two'] && $swapped
                  && $Run['expired'] === false && $Run['elapsed'] < 500.0 && $Next['expired'] === false,
               description: "[{$name}] a handler may release its own signal and trap another; the timer it arms fires before the loop waits — observed: "
                  . json_encode([$Seen, $swapped, $Run, $Next])
            );

            // @@ J) destroy() releases every trap and a re-armed loop traps again;
            //    a disposition replaced after the trap is left alone
            $Select->trap(SIGUSR1, static function (): void {});
            $Select->destroy();
            $cleared = pcntl_signal_get_handler(SIGUSR1) === $Base1
               && pcntl_signal_get_handler(SIGUSR2) === $Base2
               && $Handlers->getValue($Select) === []
               && $Select->untrap(SIGUSR2) === false;
            $block($Select);
            $Seen = [];
            $Select->trap(SIGUSR1, static function (int $signal) use (&$Seen, $Select): void {
               $Seen[] = $signal;
               $Select->loop = false;
            });
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $Foreign = static function (): void {};
            pcntl_signal(SIGUSR1, $Foreign, false);
            $released = $Select->untrap(SIGUSR1);
            $kept = pcntl_signal_get_handler(SIGUSR1) === $Foreign;
            pcntl_signal(SIGUSR1, $Base1, false);

            yield assert(
               assertion: $cleared && $Seen === [SIGUSR1] && $Run['expired'] === false
                  && $released === true && $kept,
               description: "[{$name}] destroy() puts both signals back and forgets the handlers, the loop traps again after it, and untrap() never undoes a handler installed after its own — observed: "
                  . json_encode([$cleared, $Seen, $released, $kept])
            );

            // @@ K) Two loops of one process: the signal belongs to the one that
            //    holds it, a second trap is refused until it is released
            $Holder = $reactor();
            $Other = $reactor();
            $Reactors[] = $Holder;
            $Reactors[] = $Other;
            $Holder->trap(SIGUSR1, static function (): void {});
            $refusal = null;
            try {
               $Other->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException $Exception) {
               $refusal = $Exception->getMessage();
            }
            $untouched = $Handlers->getValue($Other) === []
               && array_keys($Handlers->getValue($Holder)) === [SIGUSR1];
            $Other->trap(SIGUSR2, static function (): void {});
            $Holder->untrap(SIGUSR1);
            $Other->trap(SIGUSR1, static function (): void {});
            $taken = array_keys($Handlers->getValue($Other)) === [SIGUSR2, SIGUSR1];
            $Other->destroy();
            $Holder->destroy();

            yield assert(
               assertion: $refusal !== null && $untouched && $taken
                  && pcntl_signal_get_handler(SIGUSR1) === $Base1
                  && pcntl_signal_get_handler(SIGUSR2) === $Base2,
               description: "[{$name}] a signal held by one loop is refused to another with LogicException and granted once released — observed: "
                  . json_encode([$refusal, $untouched, $taken])
            );

            // @@ L) The admission probe dispatches nothing: a refused add() runs
            //    no handler, and the signals stay queued for the pass
            $Select = $reactor();
            $Reactors[] = $Select;
            $Seen = [];
            $Select->trap(SIGUSR1, static function (int $signal) use (&$Seen): void {
               $Seen[] = $signal;
            });
            $Closed = stream_socket_server('tcp://127.0.0.1:0');
            if ($Closed === false) {
               throw new RuntimeException('Could not create the probe socket.');
            }
            fclose($Closed);
            posix_kill($self, SIGUSR1);
            posix_kill($self, SIGUSR2);
            $added = $Select->add($Closed, $Select::EVENT_READ, null);
            $inside = $Seen;
            pcntl_signal_dispatch();
            $Select->destroy();

            yield assert(
               assertion: $added === false && $inside === []
                  && $Seen === [SIGUSR1, 'base:' . SIGUSR2]
                  && $count('check', 'pcntl_signal_dispatch') === 0
                  && $count('loop', 'pcntl_signal_dispatch') === 2,
               description: "[{$name}] add() of a dead descriptor is refused without running a trapped or an out-of-band handler; check() holds no dispatch and loop() holds its two — observed: "
                  . json_encode([$added, $inside, $Seen, $count('check', 'pcntl_signal_dispatch'), $count('loop', 'pcntl_signal_dispatch')])
            );

            // @@ M) A trap made before a fork survives into the child
            $Select = $reactor();
            $Reactors[] = $Select;
            $pipe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pipe === false) {
               throw new RuntimeException('Could not create the report channel.');
            }
            $Sockets[] = $pipe;
            $block($Select);
            $Select->trap(SIGUSR1, static function (int $signal) use ($Select, $pipe): void {
               fwrite($pipe[1], "handled:{$signal}");
               $Select->loop = false;
            });
            $PID = pcntl_fork();
            if ($PID === 0) {
               posix_kill(posix_getpid(), SIGUSR1);
               $Run = $run($Select);
               fwrite($pipe[1], $Run['expired'] ? '|expired' : '|stopped');
               fclose($pipe[1]);
               // ! Hard exit — no shutdown handlers, no inherited output flush
               posix_kill(posix_getpid(), SIGKILL);
            }
            pcntl_waitpid((int) $PID, $status);
            stream_set_blocking($pipe[0], false);
            $report = (string) fread($pipe[0], 64);
            $Select->destroy();

            yield assert(
               assertion: $report === 'handled:' . SIGUSR1 . '|stopped',
               description: "[{$name}] a forked child's copy of the loop handles the signal with the handler trapped before the fork — observed: "
                  . json_encode($report)
            );

            // @@ N) A signal still pending when it is released reaches the
            //    handler that takes the signal back, once
            $Select = $reactor();
            $Reactors[] = $Select;
            $Seen = [];
            $Select->trap(SIGUSR1, static function () use (&$Seen): void {
               $Seen[] = 'loop';
            });
            posix_kill($self, SIGUSR1);
            $Select->untrap(SIGUSR1);
            pcntl_signal_dispatch();
            pcntl_signal_dispatch();

            yield assert(
               assertion: $Seen === ['base:' . SIGUSR1],
               description: "[{$name}] a pending signal released before its dispatch runs the restored handler once and never the released one — observed: "
                  . json_encode($Seen)
            );

            // @@ O) Process\Signals records what install() routed, once each —
            //    the list a worker takes over on its loop
            $Signals = new ReflectionClass(Signals::class)->newInstanceWithoutConstructor();
            $Seen = [];
            $Signals->handler = static function (int $signal) use (&$Seen): void {
               $Seen[] = $signal;
            };
            $empty = $Signals->installed;
            $Signals->install([SIGUSR1]);
            $Signals->install([SIGUSR1, SIGUSR2]);
            posix_kill($self, SIGUSR2);
            pcntl_signal_dispatch();
            $writable = true;
            try {
               $Signals->installed = []; // @phpstan-ignore-line
            }
            catch (Error) {
               $writable = false;
            }

            yield assert(
               assertion: $empty === [] && $Signals->installed === [SIGUSR1, SIGUSR2]
                  && $Seen === [SIGUSR2] && $writable === false,
               description: "[{$name}] Signals::\$installed lists each installed signal once, in order, and is read-only — observed: "
                  . json_encode([$empty, $Signals->installed, $Seen, $writable])
            );

            // @@ P) What a worker does, and an application on top of it: the
            //    loop takes over the installed signals; the application's own
            //    trap replaces the server's handler for that signal, and its
            //    release hands the signal back to the server; a real-time signal
            //    is trappable
            $Select = $reactor();
            $Reactors[] = $Select;
            $block($Select);
            foreach ($Signals->installed as $signal) {
               $Select->trap($signal, $Signals->handler);
            }
            $Seen = [];
            $Own = [];
            $Select->trap(SIGUSR1, static function (int $signal) use (&$Own, $Select): void {
               $Own[] = $signal;
               $Select->loop = false;
            });
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $replaced = [$Seen, $Own];
            $released = $Select->untrap(SIGUSR1);
            posix_kill($self, SIGUSR1);
            pcntl_signal_dispatch();
            $returned = $Seen;
            // ? Real-time signals exist on Linux only
            $realtime = defined('SIGRTMIN') ? (int) constant('SIGRTMIN') : 0;
            $Seen = [];
            $Realtime = ['expired' => false];
            if ($realtime > 0) {
               $Select->trap($realtime, static function (int $signal) use (&$Seen, $Select): void {
                  $Seen[] = $signal;
                  $Select->loop = false;
               });
               posix_kill($self, $realtime);
               $Realtime = $run($Select);
               $Select->untrap($realtime);
            }

            yield assert(
               assertion: $replaced === [[], [SIGUSR1]] && $Run['expired'] === false
                  && $released === true && $returned === [SIGUSR1]
                  && $Seen === ($realtime > 0 ? [$realtime] : []) && $Realtime['expired'] === false,
               description: "[{$name}] an application's trap replaces the server's handler for the signal, untrap() hands the signal back to the server, and a real-time signal is trapped like any other — observed: "
                  . json_encode([$replaced, $Run, $released, $returned, $Seen, $Realtime])
            );

            // @@ Q) Trapping again after other code replaced the trampoline takes
            //    the signal back, and what is put back then is that newer
            //    handler — never the one found the first time
            $Select->destroy();
            pcntl_signal(SIGUSR1, $Base1, false);
            pcntl_signal(SIGUSR2, $Base2, false);
            $Select = $reactor();
            $Reactors[] = $Select;
            $block($Select);
            $Select->trap(SIGUSR1, static function (): void {});
            $Foreign = static function (): void {};
            pcntl_signal(SIGUSR1, $Foreign, false);
            $Seen = [];
            $Select->trap(SIGUSR1, static function (int $signal) use (&$Seen, $Select): void {
               $Seen[] = $signal;
               $Select->loop = false;
            });
            $retaken = pcntl_signal_get_handler(SIGUSR1) !== $Foreign;
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $Select->untrap(SIGUSR1);
            $returned = pcntl_signal_get_handler(SIGUSR1) === $Foreign;
            pcntl_signal(SIGUSR1, $Base1, false);

            yield assert(
               assertion: $retaken && $Seen === [SIGUSR1] && $Run['expired'] === false && $returned,
               description: "[{$name}] a second trap reinstalls the trampoline over a handler installed meanwhile, and untrap() puts that handler back — observed: "
                  . json_encode([$retaken, $Seen, $Run, $returned])
            );

            // @@ R) Other code saves the trampoline, the loop releases the
            //    signal, the other code restores what it saved: the dead
            //    trampoline runs nothing and hands the signal to its default
            //    action; a loop that traps over it again can still release it
            $Select->trap(SIGUSR1, static function (): void {});
            $Saved = pcntl_signal_get_handler(SIGUSR1);
            pcntl_signal(SIGUSR1, $Foreign, false);
            $Select->untrap(SIGUSR1);
            pcntl_signal(SIGUSR1, $Saved, false);
            $Seen = [];
            posix_kill($self, SIGUSR1);
            pcntl_signal_dispatch();
            $healed = pcntl_signal_get_handler(SIGUSR1) === SIG_DFL;
            pcntl_signal(SIGUSR1, $Saved, false);
            $Select->trap(SIGUSR1, static function (int $signal) use (&$Seen, $Select): void {
               $Seen[] = $signal;
               $Select->loop = false;
            });
            posix_kill($self, SIGUSR1);
            $Run = $run($Select);
            $thrown = null;
            try {
               $released = $Select->untrap(SIGUSR1);
               $Select->destroy();
            }
            catch (Throwable $Throwable) {
               $thrown = $Throwable::class;
            }
            $defaulted = pcntl_signal_get_handler(SIGUSR1) === SIG_DFL;
            pcntl_signal(SIGUSR1, $Base1, false);

            yield assert(
               assertion: $healed && $Seen === [SIGUSR1] && $Run['expired'] === false
                  && $thrown === null && $released === true && $defaulted,
               description: "[{$name}] a trampoline put back after its release drops the signal to the default action; trapped again, it is released without a failure — observed: "
                  . json_encode([$healed, $Seen, $Run, $thrown, $defaulted])
            );

            // @@ S) An Error is a failure like any other: reported, and the
            //    loop goes on
            $Select = $reactor();
            $Reactors[] = $Select;
            $block($Select);
            $Reported = [];
            Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reported): void {
               $Reported[] = [$Throwable::class, $context];
            }];
            $Seen = [];
            $Select->trap(SIGUSR1, static function (): void {
               throw new TypeError('signal handler error');
            });
            $Select->trap(SIGUSR2, static function (int $signal) use (&$Seen, $Select): void {
               $Seen[] = $signal;
               $Select->loop = false;
            });
            posix_kill($self, SIGUSR1);
            posix_kill($self, SIGUSR2);
            $thrown = null;
            try {
               $Run = $run($Select);
            }
            catch (Throwable $Throwable) {
               $thrown = $Throwable::class;
            }
            Throwables::$reporters = $Reporters;
            $Select->destroy();

            yield assert(
               assertion: $thrown === null && $Seen === [SIGUSR2] && $Run['expired'] === false
                  && $Reported === [[TypeError::class, ['origin' => 'loop.signal', 'signal' => SIGUSR1]]],
               description: "[{$name}] an Error thrown by a handler is reported and the other signal still runs — observed: "
                  . json_encode([$thrown, $Seen, $Reported])
            );

            // @@ T) Only a loop's trampoline makes it the holder: a handler that
            //    is merely a method of another loop is an ordinary handler
            $Other = $reactor();
            $Select = $reactor();
            $Reactors[] = $Other;
            $Reactors[] = $Select;
            $Method = $Other->untrap(...);
            pcntl_signal(SIGUSR1, $Method, false);
            $refusal = null;
            try {
               $Select->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException $Exception) {
               $refusal = $Exception->getMessage();
            }
            $Select->untrap(SIGUSR1);
            $returned = pcntl_signal_get_handler(SIGUSR1) === $Method;
            pcntl_signal(SIGUSR1, $Base1, false);

            yield assert(
               assertion: $refusal === null && $returned,
               description: "[{$name}] a handler bound to another loop that is not its trampoline does not make that loop the holder — observed: "
                  . json_encode([$refusal, $returned])
            );

            // @@ U) A loop that released the signal is not its holder, even
            //    while other code keeps that loop's trampoline installed
            $Dead = $reactor();
            $Select = $reactor();
            $Reactors[] = $Dead;
            $Reactors[] = $Select;
            $Dead->trap(SIGUSR1, static function (): void {});
            $Saved = pcntl_signal_get_handler(SIGUSR1);
            $Dead->untrap(SIGUSR1);
            pcntl_signal(SIGUSR1, $Saved, false);
            $refusal = null;
            $Seen = [];
            try {
               $Select->trap(SIGUSR1, static function (int $signal) use (&$Seen): void {
                  $Seen[] = $signal;
               });
            }
            catch (LogicException $Exception) {
               $refusal = $Exception->getMessage();
            }
            posix_kill($self, SIGUSR1);
            pcntl_signal_dispatch();
            $released = $Select->untrap(SIGUSR1);
            $after = pcntl_signal_get_handler(SIGUSR1);
            pcntl_signal(SIGUSR1, $Base1, false);

            yield assert(
               assertion: $refusal === null && $Seen === [SIGUSR1]
                  && $released && $after === SIG_DFL,
               description: "[{$name}] a signal whose installed handler is the trampoline of a loop that released it is granted, and released to the default action — observed: "
                  . json_encode([$refusal, $Seen, $released, $after === SIG_DFL])
            );

            // @@ V) A handler this loop could not put back — a callable only
            //    its own class may call — is refused before anything changes,
            //    so no release ever fails on it
            $Owner = new class {
               // Only the class itself may install its private method
               public function install (int $signal): void
               {
                  pcntl_signal($signal, [$this, 'handle'], false);
               }
               private function handle (int $signal): void {}
            };
            $Owner->install(SIGUSR1);
            $Private = pcntl_signal_get_handler(SIGUSR1);
            $Select = $reactor();
            $Reactors[] = $Select;
            $refusal = null;
            try {
               $Select->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException $Exception) {
               $refusal = $Exception->getMessage();
            }
            $kept = pcntl_signal_get_handler(SIGUSR1) === $Private
               && $Handlers->getValue($Select) === [];
            $failure = null;
            try {
               $Select->destroy();
            }
            catch (Throwable $Throwable) {
               $failure = $Throwable->getMessage();
            }
            pcntl_signal(SIGUSR1, $Base1, false);

            yield assert(
               assertion: $refusal !== null && $kept && $failure === null,
               description: "[{$name}] a handler that only its own class may call is refused with LogicException, left installed, and destroy() does not fail — observed: "
                  . json_encode([$refusal, $kept, $failure])
            );

            // @@ W) Order inside trap() and untrap(), pinned by token: the
            //    handler is stored before the trampoline is installed, and the
            //    disposition goes back before the handler is dropped
            $order = static function (string $method) use ($Reflection): array {
               $Method = $Reflection->getMethod($method);
               $lines = array_slice(
                  file((string) $Method->getFileName()),
                  $Method->getStartLine() - 1,
                  $Method->getEndLine() - $Method->getStartLine() + 1
               );
               $marks = [];
               $tokens = token_get_all('<?php ' . implode('', $lines));
               foreach ($tokens as $index => $token) {
                  if (is_array($token) === false) {
                     continue;
                  }
                  if ($token[0] === T_STRING && $token[1] === 'pcntl_signal') {
                     $marks[] = 'install';
                  }
                  else if ($token[0] === T_UNSET) {
                     $marks[] = 'drop';
                  }
                  else if (
                     $token[0] === T_STRING && $token[1] === 'Handlers'
                     && ($tokens[$index + 4] ?? null) !== null
                  ) {
                     // ? `Handlers[$signal] =` — a store, not a read
                     $next = [];
                     for ($ahead = $index + 1; $ahead < $index + 8 && isset($tokens[$ahead]); $ahead++) {
                        $piece = $tokens[$ahead];
                        if (is_array($piece) && $piece[0] === T_WHITESPACE) {
                           continue;
                        }
                        $next[] = is_array($piece) ? $piece[1] : $piece;
                     }
                     if (array_slice($next, 0, 4) === ['[', '$signal', ']', '=']) {
                        $marks[] = 'store';
                     }
                  }
               }

               return $marks;
            };
            $trapped = $order('trap');
            $untrapped = $order('untrap');

            yield assert(
               assertion: $trapped === ['store', 'install', 'store']
                  && ($untrapped === ['install', 'drop'] || $untrapped === ['install', 'drop', 'drop']),
               description: "[{$name}] trap() stores the handler before it installs the trampoline and untrap() restores before it drops — observed: "
                  . json_encode([$trapped, $untrapped])
            );
         }
         finally {
            Throwables::$reporters = $Reporters;
            foreach ($Reactors as $Reactor) {
               $Reactor->destroy();
            }
            // ! Nothing pending may meet a restored default action
            pcntl_signal(SIGUSR1, $Base1, false);
            pcntl_signal(SIGUSR2, $Base2, false);
            pcntl_signal_dispatch();
            foreach ($Found as $signal => $disposition) {
               pcntl_signal($signal, $disposition, false);
            }
            pcntl_async_signals($async);
            foreach ($Sockets as $pair) {
               foreach ($pair as $Socket) {
                  if (is_resource($Socket)) {
                     fclose($Socket);
                  }
               }
            }
         }
      }

      // @@ X) Cross-loop ownership (Select <-> Poll): a signal trapped by one
      //    reactor kind cannot be hijacked by the other, and a stale released
      //    trampoline from the other reactor kind resolves to SIG_DFL
      if (class_exists(Context::class)) {
         $CrossConnections = new class implements Connections {
            public function connect (): bool { return true; }
         };
         $prevUsr1 = pcntl_signal_get_handler(SIGUSR1);
         $prevAsync = pcntl_async_signals(false);
         $SelectLoop = new Select($CrossConnections);
         $PollLoop = new Poll($CrossConnections);
         try {
            // Select holds SIGUSR1 -> Poll must refuse with LogicException
            $selectSeen = 0;
            $SelectLoop->trap(SIGUSR1, static function () use (&$selectSeen): void {
               $selectSeen++;
            });
            $pollRefused = false;
            try {
               $PollLoop->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException) {
               $pollRefused = true;
            }
            posix_kill(getmypid(), SIGUSR1);
            pcntl_signal_dispatch();

            // Select releases SIGUSR1, stale trampoline restored -> Poll takes over cleanly and restores SIG_DFL
            $staleSelect = pcntl_signal_get_handler(SIGUSR1);
            $SelectLoop->untrap(SIGUSR1);
            pcntl_signal(SIGUSR1, $staleSelect, false);
            $pollSeen = 0;
            $PollLoop->trap(SIGUSR1, static function () use (&$pollSeen): void {
               $pollSeen++;
            });
            // Now Poll holds SIGUSR1 -> Select must refuse with LogicException
            $selectRefused = false;
            try {
               $SelectLoop->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException) {
               $selectRefused = true;
            }
            posix_kill(getmypid(), SIGUSR1);
            pcntl_signal_dispatch();
            $stalePoll = pcntl_signal_get_handler(SIGUSR1);
            $PollLoop->untrap(SIGUSR1);
            $afterPollUntrap = pcntl_signal_get_handler(SIGUSR1);

            // Stale Poll trampoline restored -> Select takes over cleanly and restores SIG_DFL
            pcntl_signal(SIGUSR1, $stalePoll, false);
            $SelectLoop->trap(SIGUSR1, static function (): void {});
            $SelectLoop->untrap(SIGUSR1);
            $afterSelectUntrap = pcntl_signal_get_handler(SIGUSR1);
         }
         finally {
            $SelectLoop->destroy();
            $PollLoop->destroy();
            pcntl_signal(SIGUSR1, $prevUsr1, false);
            pcntl_signal_dispatch();
            pcntl_async_signals($prevAsync);
         }

         yield assert(
            assertion: $pollRefused === true
               && $selectSeen === 1
               && $selectRefused === true
               && $pollSeen === 1
               && $afterPollUntrap === SIG_DFL
               && $afterSelectUntrap === SIG_DFL,
            description: 'Cross-loop Select <-> Poll trap() refuses active foreign ownership and discards stale released foreign trampolines — observed: '
               . json_encode([$pollRefused, $selectSeen, $selectRefused, $pollSeen, $afterPollUntrap === SIG_DFL, $afterSelectUntrap === SIG_DFL])
         );

         // @@ Y) Re-entrant handler destructors & GC 2->1 callbacks during untrap() / trap() cannot desync Trampolines or $dispositions (R22-H3, R23-H6, R23-M6)
         $PollA = new Poll($CrossConnections);
         $SelectB = new Select($CrossConnections);
         $prevUsr1 = pcntl_signal_get_handler(SIGUSR1);
         $prevAsync = pcntl_async_signals(false);
         $hijackBlockedPoll = false;
         $secondUntrapOk = false;
         $hijackBlockedSelect = false;
         $noPhantomPollB1 = false;
         $noPhantomSelectB1 = false;
         $noPhantomPollB2 = false;
         $noPhantomSelectB2 = false;
         $gcTrapUntrapSafe = false;
         try {
            // Y1: Poll::untrap() handler dtor re-traps SIGUSR1 -> SelectB still blocked, second untrap succeeds
            $RetrapOnDtor = new class($PollA) {
               // * Metadata
               private Poll $Loop;
               public function __construct (Poll $Loop) { $this->Loop = $Loop; }
               public function __destruct ()
               {
                  $this->Loop->trap(SIGUSR1, static function (): void {});
               }
            };
            $PollA->trap(SIGUSR1, static function () use ($RetrapOnDtor): void { $_ = $RetrapOnDtor; });
            unset($RetrapOnDtor);
            $PollA->untrap(SIGUSR1);
            try {
               $SelectB->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException) {
               $hijackBlockedPoll = true;
            }
            $secondUntrapOk = $PollA->untrap(SIGUSR1) === true;

            // Y2: Select::untrap() handler dtor re-traps SIGUSR1 -> PollA still blocked
            $RetrapSelect = new class($SelectB) {
               // * Metadata
               private Select $Loop;
               public function __construct (Select $Loop) { $this->Loop = $Loop; }
               public function __destruct ()
               {
                  $this->Loop->trap(SIGUSR1, static function (): void {});
               }
            };
            $SelectB->trap(SIGUSR1, static function () use ($RetrapSelect): void { $_ = $RetrapSelect; });
            unset($RetrapSelect);
            $SelectB->untrap(SIGUSR1);
            try {
               $PollA->trap(SIGUSR1, static function (): void {});
            }
            catch (LogicException) {
               $hijackBlockedSelect = true;
            }
            $SelectB->untrap(SIGUSR1);

            // Y3: Poll::trap() branch 1 ($current !== $Trampoline) overwriting handler whose dtor untraps SIGUSR1 -> no phantom lockout
            $UntrapPoll1 = new class($PollA) {
               // * Metadata
               private Poll $Loop;
               public function __construct (Poll $Loop) { $this->Loop = $Loop; }
               public function __destruct () { $this->Loop->untrap(SIGUSR1); }
            };
            $PollA->trap(SIGUSR1, static function () use ($UntrapPoll1): void { $_ = $UntrapPoll1; });
            unset($UntrapPoll1);
            pcntl_signal(SIGUSR1, SIG_DFL, false);
            $PollA->trap(SIGUSR1, static function (): void {});
            $SelectB->trap(SIGUSR1, static function (): void {});
            $noPhantomPollB1 = $SelectB->untrap(SIGUSR1) === true;

            // Y4: Select::trap() branch 1 ($current !== $Trampoline) overwriting handler whose dtor untraps SIGUSR1 -> no phantom lockout
            $UntrapSelect1 = new class($SelectB) {
               // * Metadata
               private Select $Loop;
               public function __construct (Select $Loop) { $this->Loop = $Loop; }
               public function __destruct () { $this->Loop->untrap(SIGUSR1); }
            };
            $SelectB->trap(SIGUSR1, static function () use ($UntrapSelect1): void { $_ = $UntrapSelect1; });
            unset($UntrapSelect1);
            pcntl_signal(SIGUSR1, SIG_DFL, false);
            $SelectB->trap(SIGUSR1, static function (): void {});
            $PollA->trap(SIGUSR1, static function (): void {});
            $noPhantomSelectB1 = $PollA->untrap(SIGUSR1) === true;

            // Y5: Poll::trap() branch 2 ($current === $Trampoline) dtor untraps -> restore saved trampoline to prove no phantom Trampolines claim (R24-M4)
            $UntrapPoll2 = new class($PollA) {
               // * Metadata
               private Poll $Loop;
               public function __construct (Poll $Loop) { $this->Loop = $Loop; }
               public function __destruct () { $this->Loop->untrap(SIGUSR1); }
            };
            $PollA->trap(SIGUSR1, static function () use ($UntrapPoll2): void { $_ = $UntrapPoll2; });
            unset($UntrapPoll2);
            $savedTrampPoll = pcntl_signal_get_handler(SIGUSR1);
            $PollA->trap(SIGUSR1, static function (): void {});
            pcntl_signal(SIGUSR1, $savedTrampPoll, false);
            $SelectB->trap(SIGUSR1, static function (): void {});
            $noPhantomPollB2 = $SelectB->untrap(SIGUSR1) === true;

            // Y6: Select::trap() branch 2 ($current === $Trampoline) dtor untraps -> restore saved trampoline to prove no phantom Trampolines claim (R24-M4)
            $UntrapSelect2 = new class($SelectB) {
               // * Metadata
               private Select $Loop;
               public function __construct (Select $Loop) { $this->Loop = $Loop; }
               public function __destruct () { $this->Loop->untrap(SIGUSR1); }
            };
            $SelectB->trap(SIGUSR1, static function () use ($UntrapSelect2): void { $_ = $UntrapSelect2; });
            unset($UntrapSelect2);
            $savedTrampSel = pcntl_signal_get_handler(SIGUSR1);
            $SelectB->trap(SIGUSR1, static function (): void {});
            pcntl_signal(SIGUSR1, $savedTrampSel, false);
            $PollA->trap(SIGUSR1, static function (): void {});
            $noPhantomSelectB2 = $PollA->untrap(SIGUSR1) === true;

            // Y7 (R23-H6, R24-H2, R24-H12): GC 2->1 root-buffer overflow during untrap(), trap() branch 1/2, and Closure::fromCallable() TOCTOU
            $gcOk = true;
            $gcWarn = null;
            set_error_handler(static function (int $no, string $str) use (&$gcWarn): bool {
               if ($no === E_DEPRECATED && (error_reporting() & E_DEPRECATED) === 0) {
                  return true;
               }
               $gcWarn = $str;

               return true;
            });
            try {
               foreach ([$PollA, $SelectB] as $Target) {
                  $Other = $Target === $PollA ? $SelectB : $PollA;

                  // Y7a: untrap() GC cycle across deltas [1, 2] must not fire while untrap() is on the stack (detects removing untrap() gc_disable() / $legacy)
                  foreach ([1, 2] as $untrapDelta) {
                     $CapA = new stdClass;
                     $Target->trap(SIGUSR1, static function () use ($CapA): void { $_ = $CapA; });
                     unset($CapA);
                     $innerUntrapped = false;
                     $gcFiredInUntrapA = false;
                     $inUntrapA = false;
                     gc_collect_cycles();
                     $BombA = new class($Target, $innerUntrapped, $gcFiredInUntrapA, $inUntrapA) {
                        public mixed $other = null;
                        private Poll|Select $Loop;
                        private bool $inner;
                        private bool $fired;
                        private bool $inUntrap;
                        public function __construct (Poll|Select $Loop, bool &$inner, bool &$fired, bool &$inUntrap)
                        {
                           $this->Loop = $Loop;
                           $this->inner = &$inner;
                           $this->fired = &$fired;
                           $this->inUntrap = &$inUntrap;
                        }
                        public function __destruct ()
                        {
                           if ($this->inUntrap === false) {
                              return;
                           }
                           $this->fired = true;
                           if ($this->Loop->untrap(SIGUSR1)) {
                              $this->inner = true;
                           }
                        }
                     };
                     $BombB = new stdClass;
                     $BombA->other = $BombB;
                     $BombB->other = $BombA;
                     unset($BombA, $BombB);
                     $thresh = gc_status()['threshold'];
                     while (gc_status()['roots'] < $thresh - $untrapDelta) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                     $inUntrapA = true;
                     $Target->untrap(SIGUSR1);
                     $inUntrapA = false;
                     if ($gcFiredInUntrapA !== false || $innerUntrapped !== false || $gcWarn !== null) {
                        $gcOk = false;
                     }
                     gc_collect_cycles();
                     $Other->trap(SIGUSR1, static function (): void {});
                     if ($Other->untrap(SIGUSR1) !== true) {
                        $gcOk = false;
                     }
                  }

                  // Y7b: trap() branch 1 & branch 2 with object-capturing old handler and GC bomb calling untrap() -> kills reverting gc_disable() on Poll/Select trap()
                  foreach ([true, false] as $resetOs) {
                     foreach ([1, 2] as $trapDelta) {
                        $CapB = new stdClass;
                        $Target->trap(SIGUSR1, static function () use ($CapB): void { $_ = $CapB; });
                        unset($CapB);
                        $savedT = pcntl_signal_get_handler(SIGUSR1);
                        if ($resetOs) {
                           pcntl_signal(SIGUSR1, SIG_DFL, false);
                        }
                        $NewH = static function (): void {};
                        $untrappedInTrap = false;
                        gc_collect_cycles();
                        $BombT1 = new class($Target, $untrappedInTrap) {
                           public mixed $other = null;
                           private Poll|Select $Loop;
                           private bool $done;
                           public function __construct (Poll|Select $Loop, bool &$done) { $this->Loop = $Loop; $this->done = &$done; }
                           public function __destruct ()
                           {
                              if ($this->Loop->untrap(SIGUSR1)) {
                                 $this->done = true;
                              }
                           }
                        };
                        $BombT2 = new stdClass;
                        $BombT1->other = $BombT2;
                        $BombT2->other = $BombT1;
                        unset($BombT1, $BombT2);
                        $thresh = gc_status()['threshold'];
                        while (gc_status()['roots'] < $thresh - $trapDelta) {
                           $O = new stdClass;
                           $O->self = $O;
                           $O = null;
                        }
                        $Target->trap(SIGUSR1, $NewH);
                        gc_collect_cycles();
                        if ($untrappedInTrap === false) {
                           $Target->untrap(SIGUSR1);
                        }
                        // Restore saved trampoline to prove no ghost Trampolines claim remains on $Target
                        pcntl_signal(SIGUSR1, $savedT, false);
                        $Other->trap(SIGUSR1, static function (): void {});
                        if ($Other->untrap(SIGUSR1) !== true) {
                           $gcOk = false;
                        }
                     }
                  }

                  // Y7c (R24-H2): Closure::fromCallable([$Obj, 'handle']) GC TOCTOU cannot allow dual trap() ownership
                  foreach ([1, 2] as $toctouDelta) {
                     $CallableObj = new class {
                        public function handle (int $sig): void {}
                     };
                     pcntl_signal(SIGUSR1, [$CallableObj, 'handle'], false);
                     $NewH2 = static function (): void {};
                     $otherTrapped = false;
                     $targetTrapped = false;
                     gc_collect_cycles();
                     $BombC1 = new class($Other, $otherTrapped) {
                        public mixed $other = null;
                        private Poll|Select $Other;
                        private bool $trapped;
                        public function __construct (Poll|Select $Other, bool &$trapped) { $this->Other = $Other; $this->trapped = &$trapped; }
                        public function __destruct ()
                        {
                           try {
                              $this->Other->trap(SIGUSR1, static function (): void {});
                              $this->trapped = true;
                           }
                           catch (LogicException) {
                           }
                        }
                     };
                     $BombC2 = new stdClass;
                     $BombC1->other = $BombC2;
                     $BombC2->other = $BombC1;
                     unset($BombC1, $BombC2);
                     $thresh = gc_status()['threshold'];
                     while (gc_status()['roots'] < $thresh - $toctouDelta) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                     try {
                        $Target->trap(SIGUSR1, $NewH2);
                        $targetTrapped = true;
                     }
                     catch (LogicException) {
                     }
                     // Exactly one of $Target / $Other may own SIGUSR1 — never both
                     if ($targetTrapped === $otherTrapped) {
                        $gcOk = false;
                     }
                     $Target->untrap(SIGUSR1);
                     gc_collect_cycles();
                     $Other->untrap(SIGUSR1);
                  }

                  // Y7d (R25-H2 / R25-M7): deprecated callable [Sub::class, 'parent::handle'] must run E_DEPRECATED
                  // handler OUTSIDE gc_disable(), reject cross-loop hijack in trap(), and never leak ownership in untrap()
                  $depBaseClass = 'BootglyTrapDepBase' . getmypid();
                  $depSubClass = 'BootglyTrapDepSub' . getmypid();
                  if (class_exists($depSubClass, false) === false) {
                     eval("class {$depBaseClass} { public static function handle (int \$sig): void {} } class {$depSubClass} extends {$depBaseClass} {}");
                  }
                  /** @var callable(int):void $depCallable */
                  $depCallable = [$depSubClass, 'parent::handle'];
                  @pcntl_signal(SIGUSR1, $depCallable, false);
                  $depGcEnabledInTrap = null;
                  $depOtherHijacked = false;
                  $depTargetBlocked = false;
                  set_error_handler(static function (int $severity) use ($Other, &$depGcEnabledInTrap, &$depOtherHijacked): bool {
                     if ($severity === E_DEPRECATED) {
                        if ($depGcEnabledInTrap === null) {
                           $depGcEnabledInTrap = gc_enabled();
                           @$Other->trap(SIGUSR1, static function (): void {});
                           $depOtherHijacked = true;
                        }

                        return true;
                     }

                     return false;
                  });
                  try {
                     try {
                        $Target->trap(SIGUSR1, static function (): void {});
                     }
                     catch (LogicException) {
                        $depTargetBlocked = true;
                     }
                  }
                  finally {
                     restore_error_handler();
                  }
                  @$Other->untrap(SIGUSR1);
                  if ($depGcEnabledInTrap !== true || $depOtherHijacked !== true || $depTargetBlocked !== true) {
                     $gcOk = false;
                  }

                  // R25-M7 / R26-H1: untrap() restoring deprecated callable runs E_DEPRECATED handler outside gc_disable(),
                  // blocks re-entrant untrap()/Other->trap()/Target->trap() via in-flight $untrapping guard, and never leaks ownership on throw
                  @pcntl_signal(SIGUSR1, $depCallable, false);
                  @$Target->trap(SIGUSR1, static function (): void {});
                  $depGcEnabledInUntrap = null;
                  $depUntrapWarn = null;
                  $depReUntrap = null;
                  $depReOtherBlocked = false;
                  $depReSelfBlocked = false;
                  set_error_handler(static function (int $severity, string $msg) use (
                     $Target,
                     $Other,
                     &$depGcEnabledInUntrap,
                     &$depUntrapWarn,
                     &$depReUntrap,
                     &$depReOtherBlocked,
                     &$depReSelfBlocked,
                  ): bool {
                     if ($severity === E_DEPRECATED) {
                        if ($depGcEnabledInUntrap === null) {
                           $depGcEnabledInUntrap = gc_enabled();
                           $depReUntrap = $Target->untrap(SIGUSR1);
                           try {
                              $Other->trap(SIGUSR1, static function (): void {});
                           }
                           catch (LogicException) {
                              $depReOtherBlocked = true;
                           }
                           try {
                              $Target->trap(SIGUSR1, static function (): void {});
                           }
                           catch (LogicException) {
                              $depReSelfBlocked = true;
                           }
                        }

                        return true;
                     }
                     $depUntrapWarn = "{$severity}: {$msg}";

                     return false;
                  });
                  try {
                     $Target->untrap(SIGUSR1);
                  }
                  finally {
                     restore_error_handler();
                  }
                  // R26-H1: standard non-deprecated 'Class::method' string keeps GC disabled across pcntl_signal()
                  $staticStringCallable = "{$depBaseClass}::handle";
                  /** @var callable(int):void $staticStringCallable */
                  pcntl_signal(SIGUSR1, $staticStringCallable, false);
                  $Target->trap(SIGUSR1, static function (): void {});
                  $staticOtherTrapped = false;
                  $staticGcFiredInUntrap = false;
                  $inStaticUntrap = false;
                  gc_collect_cycles();
                  $BombS1 = new class($Target, $Other, $staticOtherTrapped, $staticGcFiredInUntrap, $inStaticUntrap) {
                     public mixed $other = null;
                     private Poll|Select $Target;
                     private Poll|Select $Other;
                     private bool $trapped;
                     private bool $gcFired;
                     private bool $inUntrap;
                     public function __construct (Poll|Select $Target, Poll|Select $Other, bool &$trapped, bool &$gcFired, bool &$inUntrap)
                     {
                        $this->Target = $Target;
                        $this->Other = $Other;
                        $this->trapped = &$trapped;
                        $this->gcFired = &$gcFired;
                        $this->inUntrap = &$inUntrap;
                     }
                     public function __destruct ()
                     {
                        if ($this->inUntrap === false) {
                           return;
                        }
                        $this->gcFired = true;
                        $this->Target->untrap(SIGUSR1);
                        try {
                           $this->Other->trap(SIGUSR1, static function (): void {});
                           $this->trapped = true;
                        }
                        catch (LogicException) {
                        }
                     }
                  };
                  $BombS2 = new stdClass;
                  $BombS1->other = $BombS2;
                  $BombS2->other = $BombS1;
                  unset($BombS1, $BombS2);
                  $thresh = gc_status()['threshold'];
                  while (gc_status()['roots'] < $thresh - 1) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
                  $inStaticUntrap = true;
                  $Target->untrap(SIGUSR1);
                  $inStaticUntrap = false;
                  $staticRestoredOk = pcntl_signal_get_handler(SIGUSR1) === $staticStringCallable;
                  $Other->untrap(SIGUSR1);
                  gc_collect_cycles();

                  // Strict throwing E_DEPRECATED handler must still detach Handlers & Trampolines
                  @pcntl_signal(SIGUSR1, $depCallable, false);
                  @$Target->trap(SIGUSR1, static function (): void {});
                  $savedDepTramp = pcntl_signal_get_handler(SIGUSR1);
                  $depStrictCaught = false;
                  $depStrictGc = null;
                  set_error_handler(static function (int $severity, string $msg) use (&$depStrictGc): bool {
                     if ($severity === E_DEPRECATED) {
                        $depStrictGc = gc_enabled();

                        throw new RuntimeException("strict: {$msg}");
                     }

                     return false;
                  });
                  try {
                     try {
                        $Target->untrap(SIGUSR1);
                     }
                     catch (RuntimeException) {
                        $depStrictCaught = true;
                     }
                  }
                  finally {
                     restore_error_handler();
                  }
                  // Re-install $Target's saved trampoline before $Other->trap() so a leaked Trampolines::release() throws LogicException
                  pcntl_signal(SIGUSR1, $savedDepTramp, false);
                  $targetStillHeld = $Target->untrap(SIGUSR1);
                  $Other->trap(SIGUSR1, static function (): void {});
                  $otherCanReclaim = $Other->untrap(SIGUSR1);
                  if (
                     $depGcEnabledInUntrap !== true
                     || $depUntrapWarn !== null
                     || $depReUntrap !== false
                     || $depReOtherBlocked !== true
                     || $depReSelfBlocked !== true
                     || $staticOtherTrapped !== false
                     || $staticGcFiredInUntrap !== false
                     || $staticRestoredOk !== true
                     || $depStrictCaught !== true
                     || $depStrictGc !== true
                     || $targetStillHeld !== false
                     || $otherCanReclaim !== true
                  ) {
                     $gcOk = false;
                  }
               }
            }
            finally {
               restore_error_handler();
            }
            $gcTrapUntrapSafe = $gcOk && $gcWarn === null;
         }
         finally {
            gc_collect_cycles();
            $PollA->destroy();
            $SelectB->destroy();
            pcntl_signal(SIGUSR1, $prevUsr1, false);
            pcntl_signal_dispatch();
            pcntl_async_signals($prevAsync);
         }

         yield assert(
            assertion: $hijackBlockedPoll === true
               && $secondUntrapOk === true
               && $hijackBlockedSelect === true
               && $noPhantomPollB1 === true
               && $noPhantomSelectB1 === true
               && $noPhantomPollB2 === true
               && $noPhantomSelectB2 === true
               && $gcTrapUntrapSafe === true,
            description: 'Re-entrant handler destructors & GC 2->1 during Poll/Select untrap() and trap() never desync Trampolines or $dispositions — observed: '
               . json_encode([$hijackBlockedPoll, $secondUntrapOk, $hijackBlockedSelect, $noPhantomPollB1, $noPhantomSelectB1, $noPhantomPollB2, $noPhantomSelectB2, $gcTrapUntrapSafe])
         );
      }
   })
);
