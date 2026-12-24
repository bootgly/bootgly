<?php

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Fibers\State;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;
use Io\Poll\Watcher;
use Time\Duration;


/**
 * A forked child inherits the parent's kernel context — the same kernel
 * instance. Its first admission renews the context by pid, inside a running
 * loop too (a child forked by a callback still runs there), and so does its
 * `loop()` entry: the child serves its own descriptors and releases inherited
 * ones without touching the parent's watch. A child that ends without either
 * — an `exit()` inside a callback — drops the inherited context at shutdown,
 * before PHP closes the streams, and a `del()` it makes outside a loop never
 * reaches the parent's instance. The parent keeps its events in every case.
 *
 * Each scenario after the first runs in a sub-parent of its own, in a process
 * group of its own and without core files: a loop that crashes shows as how
 * that process ended, never as the runner's end, and whatever it forked ends
 * with its group.
 */
return new Test(
   description: 'Poll: a forked child renews or drops the inherited kernel context; the parent keeps its events',
   skip: class_exists(Context::class) === false
      && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1'
      || function_exists('pcntl_fork') === false,
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Reader = new class {
         public int $bytes = 0;
         public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
      };

      // ! One scenario in a sub-parent: what it reported, and how it ended
      $isolate = static function (Closure $Scenario, float $timeout = 10.0): array {
         $Channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Channel === false) {
            throw new RuntimeException('Could not create a report channel.');
         }
         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            // @ Sub-parent: a process group of its own, and no core file
            posix_setpgid(0, 0);
            posix_setrlimit(POSIX_RLIMIT_CORE, 0, 0);
            fclose($Channel[0]);
            try {
               $report = $Scenario();
            }
            catch (Throwable $Throwable) {
               $origin = $Throwable::class;
               $report = ['thrown' => "{$origin}: {$Throwable->getMessage()}"];
            }
            fwrite($Channel[1], (string) json_encode($report));
            // ! Ended unseen by the runner's shutdown callbacks and buffers
            posix_kill(posix_getpid(), SIGKILL);
            exit(1);
         }
         fclose($Channel[1]);

         // @@ Until the sub-parent ends, or its deadline
         $deadline = microtime(true) + $timeout;
         $waited = 0;
         $status = 0;
         while ($waited === 0 && microtime(true) < $deadline) {
            $waited = pcntl_waitpid($pid, $status, WNOHANG);
            if ($waited === 0) {
               usleep(5_000);
            }
         }
         if ($waited === 0) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
         }
         // ! Whatever it forked and left behind ends with its group
         @posix_kill(-$pid, SIGKILL);

         $report = json_decode((string) stream_get_contents($Channel[0]), true);
         fclose($Channel[0]);
         $signal = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : 0;
         $code = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;

         // :
         return [
            'end' => match (true) {
               $waited === 0 => 'timed out',
               $waited === -1 => 'reaped elsewhere',
               // ! Its own SIGKILL, after the report
               $signal === SIGKILL => 'done',
               $signal !== 0 => "signal {$signal}",
               default => "exit {$code}",
            },
            'report' => is_array($report) ? $report : null,
         ];
      };

      // @ Scenario 1 (isolated so exit() never executes runner shutdown hooks)
      $Basic = $isolate(static function () use ($Connections, $Reader): array {
         $Parent = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Parent === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         $ParentReader = clone $Reader;
         $Loop = new Poll($Connections);
         $Loop->add($Parent[0], Poll::EVENT_READ, $ParentReader);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            // @ Child: admits its own descriptor before entering the loop
            $Child = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $Mine = clone $Reader;
            $Mine->bytes = 0;
            $Loop->add($Child[0], Poll::EVENT_READ, $Mine);
            // ! Releasing the inherited descriptor touches the child's context
            //   only — on the parent's kernel instance it would end the
            //   parent's watch too
            $Loop->del($Parent[0], Poll::EVENT_READ);
            fwrite($Child[1], 'kid');
            $Loop->repeat(0.002, function () use ($Mine, $Loop): void {
               if ($Mine->bytes === 3) {
                  $Loop->destroy();
               }
            });
            $Loop->defer(microtime(true) + 1, fn () => $Loop->destroy());
            $Loop->loop();

            // ! The parent's reader saw nothing in the child
            exit($Mine->bytes === 3 && $ParentReader->bytes === 0 ? 0 : 1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;

         // @ Parent: its context still serves its descriptor
         fwrite($Parent[1], 'mom');
         $Loop->repeat(0.002, function () use ($ParentReader, $Loop): void {
            if ($ParentReader->bytes === 3) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1, fn () => $Loop->destroy());
         $Loop->loop();
         fclose($Parent[0]);
         fclose($Parent[1]);

         return ['child' => $child, 'bytes' => $ParentReader->bytes];
      });
      $observed = json_encode($Basic);

      yield assert(
         assertion: $Basic['end'] === 'done' && $Basic['report'] === ['child' => 0, 'bytes' => 3],
         description: "The child serves its own descriptor and the parent keeps its events — observed: {$observed}"
      );
      // ! The sub-parent's loop, watching one socket pair: it counts what the peer sends
      $watch = static function () use ($Connections): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         $Counter = new class {
            public int $bytes = 0;
            public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
         };
         $Loop = new Poll($Connections);
         $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);

         return [$Loop, $Pair, $Counter];
      };
      // ! One pass: the parent's watcher is live in the kernel before a fork
      //   made outside the loop
      $pass = static function (Poll $Loop): void {
         $Loop->defer(microtime(true) + 0.01, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->loop = true;
      };
      // ! Serve until the peer's bytes arrive, or a second passes. The loop's
      //   own timers hold it, as a server's static `$Event` does: at a child's
      //   shutdown, PHP closes the streams before it frees such a loop
      $serve = static function (Poll $Loop, object $Counter, int $bytes): void {
         $Loop->repeat(0.002, function () use ($Counter, $Loop, $bytes): void {
            if ($Counter->bytes >= $bytes) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 1, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
      };

      // @ A child forked inside a callback of the running loop exits there:
      //   no admission and no loop() of its own renewed the inherited context
      $Exited = $isolate(static function () use ($watch, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $child = null;
         $Loop->defer(microtime(true) + 0.02, function () use ($Pair, &$child): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
               return;
            }
            if ($pid === 0) {
               exit(0);
            }

            pcntl_waitpid($pid, $status);
            $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            // ! Sent once the child is gone
            fwrite($Pair[1], 'mom');
         });
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($Exited);

      yield assert(
         assertion: $Exited['end'] === 'done' && $Exited['report'] === ['child' => 0, 'bytes' => 3],
         description: "A child that exits inside a loop callback, unrenewed, leaves the parent's events — observed: {$observed}"
      );

      // @ The same child first admits a socket pair of its own — inside the
      //   running loop — and moves a byte through it before it exits
      $Admitted = $isolate(static function () use ($watch, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $child = null;
         $Loop->defer(microtime(true) + 0.02, function () use ($Loop, $Pair, &$child): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
               return;
            }
            if ($pid === 0) {
               $Own = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $Idle = new class {
                  public function reading ($Socket): void {}
               };
               $used = $Own !== false
                  && $Loop->add($Own[0], Poll::EVENT_READ, $Idle)
                  && fwrite($Own[1], 'kid') === 3
                  && fread($Own[0], 3) === 'kid';

               exit($used ? 0 : 1);
            }

            pcntl_waitpid($pid, $status);
            $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            fwrite($Pair[1], 'mom');
         });
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($Admitted);

      yield assert(
         assertion: $Admitted['end'] === 'done' && $Admitted['report'] === ['child' => 0, 'bytes' => 3],
         description: "A child that admits and uses its own socket inside a loop callback, then exits, leaves the parent's events — observed: {$observed}"
      );

      // @ A child releases the inherited descriptor outside any loop, then
      //   dies unseen — no shutdown callback, no close hook: only the del()
      //   itself could reach the parent's instance
      $Withdrawn = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $Loop->del($Pair[0], Poll::EVENT_READ);
            posix_kill(posix_getpid(), SIGKILL);

            exit(1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifsignaled($status) ? pcntl_wtermsig($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($Withdrawn);

      yield assert(
         assertion: $Withdrawn['end'] === 'done' && $Withdrawn['report'] === ['child' => SIGKILL, 'bytes' => 3],
         description: "A del() of an inherited descriptor outside the loop leaves the parent's registration — observed: {$observed}"
      );

      // @ A child forked outside the loop releases the inherited descriptor
      //   and runs the loop with nothing admitted: its loop() entry renews
      //   the context, so the release never reaches the parent's instance
      $Released = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $Loop->del($Pair[0], Poll::EVENT_READ);
            $Loop->defer(microtime(true) + 0.05, function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();

            exit(0);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($Released);

      yield assert(
         assertion: $Released['end'] === 'done' && $Released['report'] === ['child' => 0, 'bytes' => 3],
         description: "A child that releases the inherited descriptor and loops with nothing admitted leaves the parent's events — observed: {$observed}"
      );

      // @ A child admits a socket of its own that stays readable and lives
      //   on without looping while the parent serves — forked outside the
      //   loop, then inside one of its callbacks. Admitted into the parent's
      //   instance, it would reach the parent's wait as a watcher of another
      //   process
      $crowd = static fn (bool $inside): Closure => static function () use ($inside, $watch, $pass): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $Sync = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Sync === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }

         $pid = -1;
         $admitted = '';
         $fork = function () use ($Loop, $Pair, $Sync, &$pid, &$admitted): void {
            $pid = pcntl_fork();
            if ($pid === 0) {
               $Own = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $Idle = new class {
                  public function reading ($Socket): void {}
               };
               $ready = $Own !== false
                  && $Loop->add($Own[0], Poll::EVENT_READ, $Idle)
                  && fwrite($Own[1], 'kid') === 3;
               fwrite($Sync[1], $ready ? '1' : '0');
               // ! Alive and not looping: its socket stays ready, never read
               usleep(500_000);

               exit(0);
            }
            if ($pid === -1) {
               return;
            }

            // ! The parent is served once the child's socket is admitted, and ready
            stream_set_timeout($Sync[0], 2);
            $admitted = (string) fread($Sync[0], 1);
            fwrite($Pair[1], 'mom');
         };

         $child = null;
         $Loop->repeat(0.005, function () use ($Loop, $Counter, &$pid, &$child): void {
            if ($child === null && $pid > 0 && pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
               $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            }
            if ($child !== null && $Counter->bytes >= 6) {
               $Loop->loop = false;
            }
         });
         // ! Mid-life of the child: the parent still serves
         $Loop->defer(microtime(true) + 0.25, function () use ($Pair): void {
            fwrite($Pair[1], 'mom');
         });
         $Loop->defer(microtime(true) + 2, function () use ($Loop): void {
            $Loop->loop = false;
         });
         if ($inside) {
            $Loop->defer(microtime(true) + 0.01, $fork);
         }
         else {
            $fork();
         }

         $Before = getrusage();
         $Loop->loop();
         $After = getrusage();
         if ($child === null && $pid > 0) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
         }
         $spent = ($After['ru_utime.tv_sec'] - $Before['ru_utime.tv_sec'])
            + ($After['ru_utime.tv_usec'] - $Before['ru_utime.tv_usec']) / 1e6
            + ($After['ru_stime.tv_sec'] - $Before['ru_stime.tv_sec'])
            + ($After['ru_stime.tv_usec'] - $Before['ru_stime.tv_usec']) / 1e6;

         return ['admitted' => $admitted, 'child' => $child, 'bytes' => $Counter->bytes, 'spent' => round($spent, 3)];
      };
      foreach (['outside the loop' => false, 'inside a loop callback' => true] as $where => $inside) {
         $Crowded = $isolate($crowd($inside));
         $Report = $Crowded['report'] ?? [];
         $observed = json_encode($Crowded);

         yield assert(
            assertion: $Crowded['end'] === 'done'
               && ($Report['admitted'] ?? null) === '1'
               && ($Report['child'] ?? null) === 0
               && ($Report['bytes'] ?? null) === 6
               && ($Report['spent'] ?? 1.0) < 0.25,
            description: "A child forked {$where} that admits a socket of its own and lives on leaves the parent serving, without a crash or a spin — observed: {$observed}"
         );
      }

      // @ A child forked outside the loop calls del() then fclose() (the
      //   Connection::close() order) and exits: drop() clears the inherited
      //   context before fclose() reaches PHP's close hook
      $DelClosed = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $Loop->del($Pair[0], Poll::EVENT_READ);
            fclose($Pair[0]);

            exit(0);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($DelClosed);

      yield assert(
         assertion: $DelClosed['end'] === 'done' && $DelClosed['report'] === ['child' => 0, 'bytes' => 3],
         description: "A del() followed by fclose() in a child outside the loop drops the inherited context and leaves the parent's events — observed: {$observed}"
      );

      // @ An earlier-registered shutdown function that returns normally still
      //   lets the loop's own shutdown guard drop the inherited context
      $ShutdownChain = $isolate(static function () use ($Connections, $serve): array {
         $ran = false;
         register_shutdown_function(static function () use (&$ran): void {
            $ran = true;
         });
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         $Counter = new class {
            public int $bytes = 0;
            public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
         };
         $Loop = new Poll($Connections);
         $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);

         $child = null;
         $Loop->defer(microtime(true) + 0.02, function () use ($Pair, &$child): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
               return;
            }
            if ($pid === 0) {
               exit(0);
            }

            pcntl_waitpid($pid, $status);
            $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            fwrite($Pair[1], 'mom');
         });
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes, 'parent_ran' => $ran];
      });
      $observed = json_encode($ShutdownChain);

      yield assert(
         assertion: $ShutdownChain['end'] === 'done'
            && $ShutdownChain['report'] === ['child' => 0, 'bytes' => 3, 'parent_ran' => false],
         description: "An earlier shutdown function that returns normally lets Poll's guard drop the inherited context — observed: {$observed}"
      );

      // @ A child forked by a callback returns into the running loop and
      //   mutates an inherited watcher (del() or add(EVENT_WRITE)) before
      //   exiting: flush() sees the foreign pid and renews instead of touching
      //   the parent's kernel instance (limit 5)
      $ReturnedDel = $isolate(static function () use ($watch, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $child = null;
         $Loop->defer(microtime(true) + 0.02, function () use ($Loop, $Pair, &$child): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
               return;
            }
            if ($pid === 0) {
               $Loop->defer(microtime(true) + 0.01, function () use ($Loop, $Pair): void {
                  $Loop->del($Pair[0], Poll::EVENT_READ);
               });
               $Loop->defer(microtime(true) + 0.05, function (): void {
                  exit(0);
               });

               return;
            }
            $child = $pid;
         });
         $Loop->repeat(0.005, function () use (&$child, $Pair): void {
            static $sent = false;
            if ($child !== null && $sent === false && pcntl_waitpid($child, $status, WNOHANG) === $child) {
               fwrite($Pair[1], 'mom');
               $sent = true;
            }
         });
         $serve($Loop, $Counter, 3);

         return ['bytes' => $Counter->bytes];
      });
      $observed = json_encode($ReturnedDel);

      yield assert(
         assertion: $ReturnedDel['end'] === 'done' && $ReturnedDel['report'] === ['bytes' => 3],
         description: "A child that returns into the loop and calls del() renews in flush() instead of deleting the parent's watcher — observed: {$observed}"
      );

      $ReturnedWiden = $isolate(static function () use ($Connections): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         $Counter = new class {
            public int $bytes = 0;
            public int $writes = 0;
            public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
            public function writing ($Socket): void { $this->writes++; }
         };
         $Loop = new Poll($Connections);
         $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);

         $child = null;
         $reaped = null;
         $Loop->defer(microtime(true) + 0.02, function () use ($Loop, $Pair, $Counter, &$child): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
               return;
            }
            if ($pid === 0) {
               $Loop->defer(microtime(true) + 0.01, function () use ($Loop, $Pair, $Counter): void {
                  $Loop->add($Pair[0], Poll::EVENT_WRITE, $Counter);
               });
               $Loop->defer(microtime(true) + 0.05, function (): void {
                  exit(0);
               });

               return;
            }
            $child = $pid;
         });
         $Loop->repeat(0.005, function () use (&$child, &$reaped, $Loop): void {
            if ($child !== null && $reaped === null && pcntl_waitpid($child, $status, WNOHANG) === $child) {
               $reaped = getrusage();
               $Loop->defer(microtime(true) + 0.25, function () use ($Loop): void {
                  $Loop->loop = false;
               });
            }
         });
         $Loop->defer(microtime(true) + 2, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $After = getrusage();
         $spent = $reaped === null ? null : round(
            ($After['ru_utime.tv_sec'] - $reaped['ru_utime.tv_sec']) + ($After['ru_utime.tv_usec'] - $reaped['ru_utime.tv_usec']) / 1e6
            + ($After['ru_stime.tv_sec'] - $reaped['ru_stime.tv_sec']) + ($After['ru_stime.tv_usec'] - $reaped['ru_stime.tv_usec']) / 1e6,
            3
         );

         return ['writes' => $Counter->writes, 'spent' => $spent];
      });
      $observed = json_encode($ReturnedWiden);

      yield assert(
         assertion: $ReturnedWiden['end'] === 'done'
            && ($ReturnedWiden['report']['writes'] ?? null) === 0
            && ($ReturnedWiden['report']['spent'] ?? 1.0) < 0.2,
         description: "A child that returns into the loop and widens interest renews in flush() instead of spinning the parent — observed: {$observed}"
      );

      // @ Child's first admission is on an ALREADY-WATCHED inherited socket
      //   (`add($Pair[0], EVENT_WRITE)`), followed by `fclose($Pair[0])`:
      //   check() must renew BEFORE consulting `$this->Watchers[$id]` so the
      //   parent's watch survives `fclose()`
      $FirstAddSame = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $added = $Loop->add($Pair[0], Poll::EVENT_WRITE, $Counter);
            fclose($Pair[0]);

            exit($added ? 0 : 1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($FirstAddSame);

      yield assert(
         assertion: $FirstAddSame['end'] === 'done' && $FirstAddSame['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child first admission on an inherited watched socket + fclose() renews before lookup and spares parent — observed: {$observed}"
      );

      // @ Child drops inherited context via `del($b)` then calls `add($a, EVENT_WRITE)`
      //   on remaining inherited socket `$a`: check() must renew without throwing
      //   HandleAlreadyWatchedException
      $DropThenWiden = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $PairA, $Counter] = $watch();
         $PairB = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Loop->add($PairB[0], Poll::EVENT_READ, $Counter);
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $d = $Loop->del($PairB[0], Poll::EVENT_READ);
            $a = $Loop->add($PairA[0], Poll::EVENT_WRITE, $Counter);
            fclose($PairA[0]);

            exit($d && $a ? 0 : 1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($PairA[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($DropThenWiden);

      yield assert(
         assertion: $DropThenWiden['end'] === 'done' && $DropThenWiden['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child del(b) followed by add(a, EVENT_WRITE) succeeds without HandleAlreadyWatchedException and spares parent — observed: {$observed}"
      );

      // @ Child forked INSIDE a running loop() callback executes `del() + fclose()`:
      //   del() must abandon the inherited parent context even when `$entered === true`
      $InsideDelClose = $isolate(static function () use ($watch, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $child = null;
         $Loop->defer(microtime(true) + 0.02, function () use ($Loop, $Pair, &$child): void {
            $pid = pcntl_fork();
            if ($pid === -1) {
               return;
            }
            if ($pid === 0) {
               $Loop->del($Pair[0], Poll::EVENT_READ);
               fclose($Pair[0]);

               exit(0);
            }

            pcntl_waitpid($pid, $status);
            $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
            fwrite($Pair[1], 'mom');
         });
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($InsideDelClose);

      yield assert(
         assertion: $InsideDelClose['end'] === 'done' && $InsideDelClose['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child forked inside loop() calling del() + fclose() abandons parent context and leaves parent events intact — observed: {$observed}"
      );

      // @ Child calling add() with the SAME already-registered flag (EVENT_READ)
      //   on an inherited watched socket + fclose() must still renew before returning
      $SameFlagAdd = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $Other = new class {
               public function reading ($Socket): void {}
            };
            $added = $Loop->add($Pair[0], Poll::EVENT_READ, $Other);
            fclose($Pair[0]);

            exit($added ? 0 : 1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($SameFlagAdd);

      yield assert(
         assertion: $SameFlagAdd['end'] === 'done' && $SameFlagAdd['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child add() with same already-registered flag + fclose() renews context and spares parent — observed: {$observed}"
      );

      // @ Child calling schedule() on an inherited watched socket + fclose()
      $ScheduleSame = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $F = new Fiber(static function () use ($Pair): void {
               Fiber::suspend(Readiness::read($Pair[0], microtime(true) + 5));
            });
            $ok = $Loop->schedule($F, $F->start());
            fclose($Pair[0]);

            exit($ok ? 0 : 1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($ScheduleSame);

      yield assert(
         assertion: $ScheduleSame['end'] === 'done' && $ScheduleSame['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child schedule() on inherited watched socket + fclose() renews context and spares parent — observed: {$observed}"
      );

      // @ Child interrupting a tick-based Fiber whose catch closes the parent's watched socket
      //   (withdraw() must abandon inherited context BEFORE returning on `$locations === null`)
      $InterruptTick = $isolate(static function () use ($watch, $pass, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);

         // ! Schedule AFTER $pass($Loop) so $Tick is genuinely suspended at fork()
         $Tick = new Fiber(static function () use ($Pair): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable) {
               fclose($Pair[0]);
            }
         });
         $Loop->schedule($Tick, $Tick->start());

         $pid = pcntl_fork();
         if ($pid === -1) {
            throw new RuntimeException('Could not fork.');
         }
         if ($pid === 0) {
            $ok = $Loop->interrupt($Tick, new RuntimeException('child-cancel'));

            exit($ok && is_resource($Pair[0]) === false ? 0 : 1);
         }

         pcntl_waitpid($pid, $status);
         $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($InterruptTick);

      yield assert(
         assertion: $InterruptTick['end'] === 'done' && $InterruptTick['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child interrupt() on tick-based Fiber whose catch closes inherited socket abandons parent context first — observed: {$observed}"
      );

      // @ Child with an evicted Fiber in $Graveyard whose finally closes the parent's socket
      //   (reap() must abandon inherited context BEFORE unwinding any grave)
      $ReapGrave = $isolate(static function () use ($watch, $serve): array {
         [$Loop, $Pair, $Counter] = $watch();
         $parentPid = posix_getpid();
         $finallyRan = false;
         // ! Start without schedule() so $this->Graveyard is the SOLE strong reference to $Victim
         $Victim = new Fiber(static function () use ($Pair, $parentPid, &$finallyRan): void {
            try {
               Fiber::suspend();
            }
            finally {
               if (posix_getpid() !== $parentPid) {
                  $finallyRan = true;
                  if (is_resource($Pair[0])) {
                     fclose($Pair[0]);
                  }
               }
            }
         });
         $Victim->start();
         $child = null;
         $isChild = false;
         $Loop->defer(microtime(true) + 0.01, function () use ($Loop, $Pair, &$Victim, &$child, &$isChild): void {
            // Seat $Victim as sole ref in $Graveyard as eviction does inside a batch, then fork before reap()
            $FibersObj = Closure::bind(fn () => $this->Fibers, $Loop, Poll::class)();
            Closure::bind(function () use ($Victim): void {
               $this->Graveyard[spl_object_id($Victim)] = $Victim;
               $this->graves = true;
            }, $FibersObj, Fibers::class)();
            $Victim = null;

            $pid = pcntl_fork();
            if ($pid === 0) {
               $isChild = true;
               $Loop->loop = false;

               return;
            }
            if ($pid > 0) {
               pcntl_waitpid($pid, $status);
               $child = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
               // Clear graveyard in parent without closing $Pair[0]
               Closure::bind(function (): void {
                  $this->Graveyard = [];
                  $this->graves = false;
               }, $FibersObj, Fibers::class)();
               fwrite($Pair[1], 'mom');
            }
         });
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            // ! Assert finally+fclose actually ran inside reap() BEFORE shutdown guard runs on exit()
            exit($finallyRan && is_resource($Pair[0]) === false ? 0 : 1);
         }

         return ['child' => $child, 'bytes' => $Counter->bytes];
      });
      $observed = json_encode($ReapGrave);

      yield assert(
         assertion: $ReapGrave['end'] === 'done' && $ReapGrave['report'] === ['child' => 0, 'bytes' => 3],
         description: "Child reap() unwinding a Graveyard Fiber that closes inherited socket abandons parent context first — observed: {$observed}"
      );

      // @ Additional post-fork abandonment paths (schedule reject/tick, multi-grave reap,
      //   co-due timers, clean loop() exit with empty graveyard/dirty, del() payload destructor)
      $ExtraFork = $isolate(static function () use ($Connections, $watch, $pass, $serve): array {
         $results = [];

         // 1) Child schedule() reject -> deliver() catch closes $Pair[0]
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $closed = fopen('php://temp', 'r+');
         fclose($closed);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $F = new Fiber(static function () use ($Pair, $closed): void {
               try {
                  Fiber::suspend($closed);
               }
               catch (Throwable) {
                  fclose($Pair[0]);
               }
            });
            $Loop->schedule($F, $F->start());
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st);
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['schedule_reject'] = [pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 2) Child schedule() tick Fiber + fclose($Pair[0])
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $F = new Fiber(static function (): void { Fiber::suspend(); });
            $Loop->schedule($F, $F->start());
            fclose($Pair[0]);
            exit(0);
         }
         pcntl_waitpid($pid, $st);
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['schedule_tick'] = [pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 3) Multi-grave reap(): Grave 1 finally forks, child unwinds Grave 2 closing $Pair[0]
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $g2Closed = false;
         $childRc = -1;
         $isChild = false;
         $G1 = new Fiber(static function () use (&$childRc, &$isChild): void {
            try {
               Fiber::suspend();
            }
            finally {
               $p = pcntl_fork();
               if ($p === 0) {
                  $isChild = true;
               }
               else if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            }
         });
         $G2 = new Fiber(static function () use ($Pair, $parentPid, &$g2Closed): void {
            try {
               Fiber::suspend();
            }
            finally {
               if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
                  fclose($Pair[0]);
                  $g2Closed = true;
               }
            }
         });
         $G1->start();
         $G2->start();
         $FibersObj = Closure::bind(fn () => $this->Fibers, $Loop, Poll::class)();
         Closure::bind(function () use ($G1, $G2): void {
            $this->Graveyard[spl_object_id($G1)] = $G1;
            $this->Graveyard[spl_object_id($G2)] = $G2;
            $this->graves = true;
         }, $FibersObj, Fibers::class)();
         $G1 = null;
         $G2 = null;
         $Loop->defer(microtime(true) + 0.03, static function () use ($Pair, $parentPid): void {
            if (posix_getpid() === $parentPid) {
               fwrite($Pair[1], 'mom');
            }
         });
         $Loop->repeat(0.005, static function () use ($Loop, &$isChild): void {
            if ($isChild) {
               $Loop->loop = false;
            }
         });
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit($g2Closed ? 0 : 1);
         }
         $results['reap_multi'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 4) Co-due timers: Timer 1 forks, Timer 2 closes $Pair[0] and sets loop=false in child
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $t2Closed = false;
         $due = microtime(true) + 0.01;
         $Loop->defer($due, static function () use ($Pair, &$isChild, &$childRc): void {
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $Loop->defer($due, static function () use ($Loop, $Pair, $parentPid, &$t2Closed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $t2Closed = true;
               $Loop->loop = false;
            }
         });
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit($t2Closed ? 0 : 1);
         }
         $results['codue_timers'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 5) Clean loop() exit with empty Graveyard & dirty after fork()+loop=false -> child fclose
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $isChild = false;
         $childRc = -1;
         $Loop->defer(microtime(true) + 0.01, static function () use ($Loop, $Pair, &$isChild, &$childRc): void {
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            fclose($Pair[0]);
            exit(0);
         }
         $results['clean_loop_exit'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 6) del() payload __destruct() closes $Pair[0] in child
         [$Loop, $Pair, $Counter] = $watch();
         $Other = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Other === false) {
            throw new RuntimeException('Could not create socket pair.');
         }
         stream_set_blocking($Other[0], false);
         $parentPid = posix_getpid();
         $Loop->add($Other[0], Poll::EVENT_READ, new class ($Pair[0], $parentPid) {
            /** @var resource */
            private $target;
            private int $parentPid;
            /** @param resource $target */
            public function __construct ($target, int $parentPid)
            {
               $this->target = $target;
               $this->parentPid = $parentPid;
            }
            public function reading (mixed $Socket): void {}
            public function __destruct ()
            {
               if (posix_getpid() !== $this->parentPid && is_resource($this->target)) {
                  fclose($this->target);
               }
            }
         });
         $pass($Loop);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $Loop->del($Other[0], Poll::EVENT_READ);
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st);
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['del_destruct'] = [pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
         fclose($Other[0]);
         fclose($Other[1]);

         // 7) EINTR signal handler forks + loop=false: stopped child MUST NOT renew()/steal parent socket I/O
         //    (no 2 ms repeater while waiting so await() stays blocked until SIGUSR1 delivers guaranteed EINTR)
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $isChild = false;
         $childRc = -1;
         $Loop->trap(SIGUSR1, static function () use ($Loop, $Pair, $Counter, &$isChild, &$childRc): void {
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;
               fwrite($Pair[1], 'SECRET');

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               // Arm completion watcher ONLY in parent after EINTR already happened
               $Loop->repeat(0.002, static function () use ($Loop, $Counter): void {
                  if ($Counter->bytes >= 6) {
                     $Loop->loop = false;
                  }
               });
            }
         });
         $parentPid = posix_getpid();
         $sigChild = pcntl_fork();
         if ($sigChild === 0) {
            usleep(15_000);
            posix_kill($parentPid, SIGUSR1);
            posix_kill(posix_getpid(), SIGKILL);
            exit(0);
         }
         $Loop->loop = true;
         $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         if ($isChild) {
            // Child must NOT have consumed any bytes OR renewed a kernel context
            exit($Counter->bytes === 0 && $Loop->Backend === null ? 0 : 1);
         }
         if ($sigChild > 0) {
            pcntl_waitpid($sigChild, $sigSt);
         }
         $results['eintr_no_steal'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 8) Top-of-pass pre-tick() break + relay() individual detach() guards (entry, catch, finally)
         // 8a) Trapped SIGUSR1 forks + stops -> due timer MUST NOT run in child, external SIGUSR2 closes $Pair[0]
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $s2Closed = false;
         $timerRanInChild = false;
         $Loop->defer(microtime(true) - 1.0, static function () use ($parentPid, &$timerRanInChild): void {
            if (posix_getpid() !== $parentPid) {
               $timerRanInChild = true;
            }
         });
         $Loop->trap(SIGUSR1, static function () use ($Loop, $Pair, &$isChild, &$childRc): void {
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $priorUsr2 = pcntl_signal_get_handler(SIGUSR2);
         pcntl_signal(SIGUSR2, static function () use ($Pair, $parentPid, &$s2Closed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $s2Closed = true;
            }
         }, false);
         posix_kill($parentPid, SIGUSR1);
         posix_kill($parentPid, SIGUSR2);
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit($s2Closed && $timerRanInChild === false ? 0 : 1);
         }
         pcntl_signal(SIGUSR2, $priorUsr2);
         $rc8a = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 8b) External SIGUSR1 forks + trapped SIGUSR2 closes $Pair[0] (kills relay() entry detach)
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $s2Closed = false;
         $priorUsr1 = pcntl_signal_get_handler(SIGUSR1);
         pcntl_signal(SIGUSR1, static function () use ($Loop, $Pair, &$isChild, &$childRc): void {
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         }, false);
         $Loop->trap(SIGUSR2, static function () use ($Pair, $parentPid, &$s2Closed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $s2Closed = true;
            }
         });
         posix_kill($parentPid, SIGUSR1);
         posix_kill($parentPid, SIGUSR2);
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit($s2Closed ? 0 : 1);
         }
         pcntl_signal(SIGUSR1, $priorUsr1);
         $rc8b = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 8c) Trapped SIGUSR1 forks + throws -> Throwables reporter closes $Pair[0] (kills relay() catch detach)
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $repClosed = false;
         $PriorReps = Throwables::$reporters;
         Throwables::$reporters[] = static function (Throwable $T) use ($Pair, $parentPid, &$repClosed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $repClosed = true;
            }
         };
         $Loop->trap(SIGUSR1, static function () use ($Loop, $Pair, &$isChild, &$childRc): void {
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;
               throw new RuntimeException('sig-throw-child');
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         posix_kill($parentPid, SIGUSR1);
         $serve($Loop, $Counter, 3);
         Throwables::$reporters = $PriorReps;
         if ($isChild) {
            exit($repClosed ? 0 : 1);
         }
         $rc8c = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
         $results['two_trapped_sigs'] = [$rc8a, $rc8b, $rc8c];

         // 9) loop() uncaught exception after fork: outer catch closes $Pair[0] in child
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $isChild = false;
         $childRc = -1;
         $Boom = new Fiber(static function () use ($Pair, &$isChild, &$childRc): void {
            Fiber::suspend();
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               throw new RuntimeException('child-escape');
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $Loop->schedule($Boom, $Boom->start());
         try {
            $serve($Loop, $Counter, 3);
         }
         catch (RuntimeException) {
            if ($isChild) {
               fclose($Pair[0]);
               exit(0);
            }
            throw new RuntimeException('Unexpected parent exception.');
         }
         $results['loop_uncaught_exc'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 10) advance() Leave after bound Fiber forks: Leave closes $Pair[0] in child
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $leaveClosed = false;
         $Bound = new Fiber(static function () use ($Loop, $Pair, &$isChild, &$childRc): void {
            Fiber::suspend();
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $Loop->bind(
            $Bound,
            static function (): void {},
            static function () use ($Pair, $parentPid, &$leaveClosed): void {
               if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
                  fclose($Pair[0]);
                  $leaveClosed = true;
               }
            }
         );
         $Loop->schedule($Bound, $Bound->start());
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit($leaveClosed ? 0 : 1);
         }
         $results['advance_leave'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 11) Unbound Fiber forks inside interrupt() catch and returns; child closes $Pair[0] afterwards
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $isChild = false;
         $childRc = -1;
         $Unbound = new Fiber(static function () use (&$isChild, &$childRc): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable) {
               $p = pcntl_fork();
               if ($p === 0) {
                  $isChild = true;
               }
               else if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            }
         });
         $Loop->schedule($Unbound, $Unbound->start());
         $Loop->interrupt($Unbound, new RuntimeException('boom'));
         if ($isChild) {
            fclose($Pair[0]);
            exit(0);
         }
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['deliver_unbound'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 12) Readiness-resumed Fiber forks and suspends a closed resource -> resume() -> reject() -> deliver()
         [$Loop, $Pair, $Counter] = $watch();
         $Wake = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Wake === false) {
            throw new RuntimeException('Could not create socket pair.');
         }
         stream_set_blocking($Wake[0], false);
         $closedRes = fopen('php://temp', 'r+');
         fclose($closedRes);
         $isChild = false;
         $childRc = -1;
         $ResReject = new Fiber(static function () use ($Loop, $Pair, $Wake, $closedRes, &$isChild, &$childRc): void {
            Fiber::suspend(Readiness::read($Wake[0], microtime(true) + 5));
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               try {
                  Fiber::suspend($closedRes);
               }
               catch (Throwable) {
                  fclose($Pair[0]);
                  $Loop->loop = false;
               }

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $Loop->schedule($ResReject, $ResReject->start());
         $pass($Loop);
         fwrite($Wake[1], 'w');
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         $results['resume_reject_deliver'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
         fclose($Wake[0]);
         fclose($Wake[1]);

         // 13) cancel() and untrap() releasing closures whose destructors close $Pair[0] in child
         [$Loop, $Pair, $Counter] = $watch();
         $parentPid = posix_getpid();
         $makeGuard = static function ($sock, int $ppid): object {
            return new class ($sock, $ppid) {
               /** @var resource */
               private $target;
               private int $parentPid;
               /** @param resource $target */
               public function __construct ($target, int $parentPid)
               {
                  $this->target = $target;
                  $this->parentPid = $parentPid;
               }
               public function __destruct ()
               {
                  if (posix_getpid() !== $this->parentPid && is_resource($this->target)) {
                     fclose($this->target);
                  }
               }
            };
         };
         $Guard1 = $makeGuard($Pair[0], $parentPid);
         $tid = $Loop->defer(microtime(true) + 60, static function () use ($Guard1): void {
            unset($Guard1);
         });
         $Guard1 = null;
         $pass($Loop);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $Loop->cancel($tid);
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st1);
         $Guard2 = $makeGuard($Pair[0], $parentPid);
         $Loop->trap(SIGUSR2, static function () use ($Guard2): void {
            unset($Guard2);
         });
         $Guard2 = null;
         $pid = pcntl_fork();
         if ($pid === 0) {
            $Loop->untrap(SIGUSR2);
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st2);
         $Loop->untrap(SIGUSR2);

         // 13b) trap() replacing handler (trampoline intact + after external SIG_IGN) and bind() replacing binding
         $Guard3 = $makeGuard($Pair[0], $parentPid);
         $Loop->trap(SIGUSR2, static function () use ($Guard3): void {
            unset($Guard3);
         });
         $Guard3 = null;
         $pid = pcntl_fork();
         if ($pid === 0) {
            $Loop->trap(SIGUSR2, static function (): void {});
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st3);
         $pid = pcntl_fork();
         if ($pid === 0) {
            pcntl_signal(SIGUSR2, SIG_IGN);
            $Loop->trap(SIGUSR2, static function (): void {});
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st4);
         $Loop->untrap(SIGUSR2);

         $BindTarget = new Fiber(static function (): void { Fiber::suspend(); });
         $Guard4 = $makeGuard($Pair[0], $parentPid);
         $Loop->bind($BindTarget, static function () use ($Guard4): void {
            unset($Guard4);
         }, static function (): void {});
         $Guard4 = null;
         $pid = pcntl_fork();
         if ($pid === 0) {
            $Loop->bind($BindTarget, static function (): void {}, static function (): void {});
            exit(is_resource($Pair[0]) === false ? 0 : 1);
         }
         pcntl_waitpid($pid, $st5);

         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['cancel_untrap_destruct'] = [
            pcntl_wifexited($st1) ? pcntl_wexitstatus($st1) : -1,
            pcntl_wifexited($st2) ? pcntl_wexitstatus($st2) : -1,
            pcntl_wifexited($st3) ? pcntl_wexitstatus($st3) : -1,
            pcntl_wifexited($st4) ? pcntl_wexitstatus($st4) : -1,
            pcntl_wifexited($st5) ? pcntl_wexitstatus($st5) : -1,
            $Counter->bytes,
         ];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 14) pulse() throwing repeater + advance() post-Leave Cancellation observer after fork
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $repClosed = false;
         $PriorReps = Throwables::$reporters;
         Throwables::$reporters[] = static function (Throwable $T) use ($Pair, $parentPid, &$repClosed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $repClosed = true;
            }
         };
         $firedRep = false;
         $Loop->repeat(0.005, static function () use ($Loop, $Pair, &$firedRep, &$isChild, &$childRc): void {
            if ($firedRep) {
               return;
            }
            $firedRep = true;
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               $Loop->loop = false;
               throw new RuntimeException('rep-throw-child');
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         });
         $serve($Loop, $Counter, 3);
         Throwables::$reporters = $PriorReps;
         if ($isChild) {
            exit($repClosed ? 0 : 1);
         }
         $rc14a = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 14a2) Co-due non-throwing repeaters (same slack grid): rep1 forks without throwing,
         //       rep2 closes $Pair[0] in child (kills pulse() finally detach at Poll.php)
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $r2Closed = false;
         $r1Ran = false;
         $Loop->repeat(0.01, static function () use ($Pair, &$r1Ran, &$isChild, &$childRc): void {
            if ($r1Ran) {
               return;
            }
            $r1Ran = true;
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               fwrite($Pair[1], 'mom');
            }
         }, 0.01);
         $Loop->repeat(0.01, static function () use ($Loop, $Pair, $parentPid, &$r2Closed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $r2Closed = true;
               $Loop->loop = false;
            }
         }, 0.01);
         $serve($Loop, $Counter, 3);
         if ($isChild) {
            exit($r2Closed ? 0 : 1);
         }
         $rc14a2 = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $obsClosed = false;
         $LeaveObsFiber = new Fiber(static function (): void { Fiber::suspend(); });
         $Token = Cancellation::open($LeaveObsFiber);
         $Token->observe(static function () use ($Pair, $parentPid, &$obsClosed): void {
            if (posix_getpid() !== $parentPid && is_resource($Pair[0])) {
               fclose($Pair[0]);
               $obsClosed = true;
            }
         });
         $Loop->bind(
            $LeaveObsFiber,
            static function (): void {},
            static function () use ($Loop, $Pair, &$isChild, &$childRc): void {
               $p = pcntl_fork();
               if ($p === 0) {
                  $isChild = true;
                  $Loop->loop = false;
                  throw new RuntimeException('leave-boom-child');
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  fwrite($Pair[1], 'mom');
               }
            }
         );
         $Loop->schedule($LeaveObsFiber, $LeaveObsFiber->start());
         try {
            $serve($Loop, $Counter, 3);
         }
         catch (RuntimeException) {
            if ($isChild) {
               exit($obsClosed ? 0 : 1);
            }
            throw new RuntimeException('Unexpected parent leave exception.');
         }
         $rc14b = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
         $results['pulse_and_leave_obs'] = [$rc14a, $rc14a2, $rc14b];

         // 15) Stopped child after tick Fiber / sibling ready socket MUST NOT hang, renew() or steal parent I/O
         // 15a) Tick Fiber forks + loop=false with sibling tick Fiber & due timer (neither may run; no renew/steal)
         [$Loop, $Pair, $Counter] = $watch();
         $pass($Loop);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $tick2Ran = false;
         $dueTimerRan = false;
         $TickStop = new Fiber(static function () use ($Loop, $parentPid, &$isChild, &$childRc, &$dueTimerRan): void {
            Fiber::suspend();
            $p = pcntl_fork();
            if ($p === 0) {
               $isChild = true;
               // ! Arm an already-due timer inside child after top-of-pass tick() so
               //   pinning post-Fibers tick() guard never depends on fork() exceeding 1 ms
               $Loop->defer(0.0, static function () use ($parentPid, &$dueTimerRan): void {
                  if (posix_getpid() !== $parentPid) {
                     $dueTimerRan = true;
                  }
               });
               $Loop->loop = false;

               return;
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               $Loop->loop = false;
            }
         });
         $Tick2 = new Fiber(static function () use ($parentPid, &$tick2Ran): void {
            Fiber::suspend();
            if (posix_getpid() !== $parentPid) {
               $tick2Ran = true;
            }
         });
         $Loop->schedule($TickStop, $TickStop->start());
         $Loop->schedule($Tick2, $Tick2->start());
         fwrite($Pair[1], 'SECRET');
         $Loop->loop = true;
         $Loop->loop();
         if ($isChild) {
            exit($Counter->bytes === 0 && $Loop->Backend === null && $tick2Ran === false && $dueTimerRan === false ? 0 : 1);
         }
         $Loop->loop = true;
         $serve($Loop, $Counter, 6);
         $rc15a = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);

         // 15b) Sibling ready sockets + write gate: add $Trig[0] BEFORE $Pair[0] (lower FD/slot across Epoll & Poll)
         //      and keep $Pair[0] non-blocking; Socket A forks + loop=false -> child MUST NOT steal Socket B or run writer
         $Trig = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Trig === false || $Pair === false) {
            throw new RuntimeException('Could not create socket pairs.');
         }
         stream_set_blocking($Trig[0], false);
         stream_set_blocking($Pair[0], false);
         $Loop = new Poll($Connections);
         $Counter = new class {
            public int $bytes = 0;
            public function reading (mixed $Socket): void
            {
               $this->bytes += strlen((string) @fread($Socket, 64));
            }
         };
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $writerRan = false;
         $Loop->add($Trig[0], Poll::EVENT_READ, new class ($Loop, $isChild, $childRc) {
            private Poll $Loop;
            private bool $isChild;
            private int $childRc;
            public function __construct (Poll $Loop, bool &$isChild, int &$childRc)
            {
               $this->Loop = $Loop;
               $this->isChild = &$isChild;
               $this->childRc = &$childRc;
            }
            public function reading (mixed $Socket): void
            {
               @fread($Socket, 64);
               $p = pcntl_fork();
               if ($p === 0) {
                  $this->isChild = true;
                  $this->Loop->loop = false;

                  return;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            }
         });
         $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
         $pass($Loop);
         $Loop->add($Trig[0], Poll::EVENT_WRITE, new class ($parentPid, $writerRan) {
            private int $parentPid;
            private bool $writerRan;
            public function __construct (int $parentPid, bool &$writerRan)
            {
               $this->parentPid = $parentPid;
               $this->writerRan = &$writerRan;
            }
            public function writing (mixed $Socket): void
            {
               if (posix_getpid() !== $this->parentPid) {
                  $this->writerRan = true;
               }
            }
         });
         fwrite($Trig[1], 'go');
         fwrite($Pair[1], 'SECRET');
         $serve($Loop, $Counter, 6);
         if ($isChild) {
            exit($Counter->bytes === 0 && $writerRan === false ? 0 : 1);
         }
         $rc15b = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
         fclose($Trig[0]);
         fclose($Trig[1]);
         $results['stopped_child_no_steal'] = [$rc15a, $rc15b];

         // 16) Same-frame loop() finally: $Package->reading() dels itself, forks, throws uncaught ->
         //     finally { detach() } runs BEFORE PHP destroys frame-local $Package::__destruct()
         [$Loop, $Pair, $Counter] = $watch();
         $Trig = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Trig === false) {
            throw new RuntimeException('Could not create trigger socket pair.');
         }
         stream_set_blocking($Trig[0], false);
         $parentPid = posix_getpid();
         $isChild = false;
         $childRc = -1;
         $destructClosed = false;
         $Loop->add($Trig[0], Poll::EVENT_READ, new class ($Loop, $Trig[0], $Pair[0], $parentPid, $isChild, $childRc, $destructClosed) {
            private Poll $Loop;
            /** @var resource */
            private $trig;
            /** @var resource */
            private $pair;
            private int $parentPid;
            private bool $isChild;
            private int $childRc;
            private bool $destructClosed;
            /**
             * @param resource $trig
             * @param resource $pair
             */
            public function __construct (Poll $Loop, $trig, $pair, int $parentPid, bool &$isChild, int &$childRc, bool &$destructClosed)
            {
               $this->Loop = $Loop;
               $this->trig = $trig;
               $this->pair = $pair;
               $this->parentPid = $parentPid;
               $this->isChild = &$isChild;
               $this->childRc = &$childRc;
               $this->destructClosed = &$destructClosed;
            }
            public function reading (mixed $Socket): void
            {
               @fread($Socket, 64);
               $this->Loop->del($this->trig, Poll::EVENT_READ);
               $p = pcntl_fork();
               if ($p === 0) {
                  $this->isChild = true;
                  throw new RuntimeException('pkg-throw-child');
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            }
            public function __destruct ()
            {
               if (posix_getpid() !== $this->parentPid && is_resource($this->pair)) {
                  fclose($this->pair);
                  $this->destructClosed = true;
               }
            }
         });
         $pass($Loop);
         fwrite($Trig[1], 'x');
         $Loop->loop = true;
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         try {
            $Loop->loop();
         }
         catch (RuntimeException) {
            if ($isChild) {
               exit($destructClosed ? 0 : 1);
            }
            throw new RuntimeException('Unexpected parent pkg exception.');
         }
         fwrite($Pair[1], 'mom');
         $Loop->loop = true;
         $serve($Loop, $Counter, 3);
         $results['same_frame_pkg_destruct'] = [$childRc, $Counter->bytes];
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
         fclose($Trig[0]);
         fclose($Trig[1]);

         return $results;
      });
      $observed = json_encode($ExtraFork);

      yield assert(
         assertion: $ExtraFork['end'] === 'done'
            && $ExtraFork['report'] === [
               'schedule_reject' => [0, 3],
               'schedule_tick' => [0, 3],
               'reap_multi' => [0, 3],
               'codue_timers' => [0, 3],
               'clean_loop_exit' => [0, 3],
               'del_destruct' => [0, 3],
               'eintr_no_steal' => [0, 6],
               'two_trapped_sigs' => [[0, 3], [0, 3], [0, 3]],
               'loop_uncaught_exc' => [0, 3],
               'advance_leave' => [0, 3],
               'deliver_unbound' => [0, 3],
               'resume_reject_deliver' => [0, 3],
               'cancel_untrap_destruct' => [0, 0, 0, 0, 0, 3],
               'pulse_and_leave_obs' => [[0, 3], [0, 3], [0, 3]],
               'stopped_child_no_steal' => [[0, 6], [0, 6]],
               'same_frame_pkg_destruct' => [0, 3],
            ],
         description: "All 16 post-fork abandonment, EINTR, and stopped-child paths preserve parent watches and I/O — observed: {$observed}"
      );

      // @ Round 21 fork-safety regressions (H1, H3, H4, H5, H6, H12):
      //   flush sibling fork, warm stream_cast fork, del fast-exit & Packages dtor fork,
      //   advance() $Enter() & connect() fork, evict()/bind() dtor-between fork, stopped-child schedule()
      $R21Fork = $isolate(static function () use ($Connections): array {
         $results = [];
         $pair = static function (): array {
            $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($P === false) {
               throw new RuntimeException('Could not create socket pair.');
            }

            return $P;
         };
         $counter = static function (): object {
            return new class {
               public int $bytes = 0;
               public function reading (mixed $Socket): void
               {
                  $this->bytes += strlen((string) @fread($Socket, 64));
               }
            };
         };
         $serve = static function (Poll $Loop, object $Counter, int $want): void {
            $Loop->loop = true;
            $Loop->repeat(0.005, static function () use ($Loop, $Counter, $want): void {
               if ($Counter->bytes >= $want) {
                  $Loop->loop = false;
               }
            });
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
         };

         $scheme = 'r21forkwrap' . getmypid();
         $Wrap = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnCast = null;
            public static null|Closure $OnClose = null;
            /** @var null|resource */
            public mixed $context = null;

            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed
            {
               if (self::$OnCast !== null) {
                  $Fn = self::$OnCast;
                  self::$OnCast = null;
                  $Fn();
               }

               return self::$Inner ?? false;
            }
            public function stream_close (): void
            {
               if (self::$OnClose !== null) {
                  $Fn = self::$OnClose;
                  self::$OnClose = null;
                  $Fn();
               }
            }
         };
         stream_wrapper_register($scheme, $Wrap::class);

         try {
            // 1) H1 (R22-H8): fork inside Kernel::flush() stream_close() with a sibling dirty watcher
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Sib = $pair();
            $Aux = $pair();
            $Counter = $counter();
            $SibCounter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $Wrap::$Inner = $Aux[0];
            $WStream = fopen("{$scheme}://h1", 'r+');
            if ($WStream === false) {
               throw new RuntimeException('Could not open h1 stream.');
            }
            $Loop->add($WStream, Poll::EVENT_READ, null);
            $Loop->add($Sib[0], Poll::EVENT_READ, $SibCounter);
            $childRc = -1;
            $parentPid = getmypid();
            $Wrap::$OnClose = static function () use (&$childRc, $Loop, $Sib, $SibCounter): void {
               $p = pcntl_fork();
               if ($p === 0) {
                  // Child stops loop and returns directly into flush(); without H1 it removes Sib[0] from parent epoll
                  $Loop->loop = false;

                  return;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  // Parent re-adds Sib[0] so its watcher MUST still be alive in parent's epoll fd
                  $Loop->add($Sib[0], Poll::EVENT_READ, $SibCounter);
               }
            };
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$WStream, $Sib): void {
               $Loop->del($WStream, Poll::EVENT_READ);
               $WStream = null;
               $Loop->del($Sib[0], Poll::EVENT_READ);
            });
            $Loop->defer(microtime(true) + 0.03, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            fwrite($Pair[1], 'mom');
            fwrite($Sib[1], 'sib');
            $Loop->loop = true;
            $Loop->repeat(0.005, static function () use ($Loop, $Counter, $SibCounter): void {
               if ($Counter->bytes >= 3 && $SibCounter->bytes >= 3) {
                  $Loop->loop = false;
               }
            });
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $results['h1_flush_sibling'] = [$childRc, $Counter->bytes, $SibCounter->bytes];
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Sib[0]); fclose($Sib[1]); fclose($Aux[0]); fclose($Aux[1]);

            // 2) H3: fork inside stream_cast() on warm Kernel::check() fast path
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Aux = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $Wrap::$Inner = $Aux[0];
            $WStream = fopen("{$scheme}://h3", 'r+');
            if ($WStream === false) {
               throw new RuntimeException('Could not open h3 stream.');
            }
            $childRc = -1;
            $parentPid = getmypid();
            $Wrap::$OnCast = static function () use (&$childRc): void {
               $p = pcntl_fork();
               if ($p === 0) {
                  return;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            };
            $admitted = $Loop->add($WStream, Poll::EVENT_READ, null);
            if (getmypid() !== $parentPid) {
               // Child must have abandoned parent Context on check() return -> closing Pair[0] must not strip parent
               fclose($Pair[0]);
               exit($admitted === false ? 0 : 1);
            }
            fclose($WStream);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $results['h3_cast_warm'] = [$childRc, $Counter->bytes];
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Aux[0]); fclose($Aux[1]);

            // 3) H4: del() fast-exit AND Connections\Packages payload destructor fork
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Dummy = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $childRcA = -1;
            $childRcB = -1;
            $parentPid = getmypid();
            $Pkg = new class($parentPid, $childRcB) implements Connections\Packages {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc)
               {
                  $this->parentPid = $parentPid;
                  $this->childRc = &$childRc;
               }
               public function reading (&$Socket, null|int $length = null, null|int $timeout = null): bool { return true; }
               public function writing (&$Socket, null|int $length = null): bool { return true; }
               public function read (&$Socket): void {}
               public function write (&$Socket, null|int $length = null): bool { return true; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     return;
                  }
                  $p = pcntl_fork();
                  if ($p === 0) {
                     return;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  }
               }
            };
            $Loop->add($Dummy[0], Poll::EVENT_READ, $Pkg);
            unset($Pkg);
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, $Dummy, $Pair, $parentPid, &$childRcA): void {
               // 3a: fork then del() fast-exit (EVENT_WRITE not set)
               $p = pcntl_fork();
               if ($p === 0) {
                  $Loop->del($Dummy[0], Poll::EVENT_WRITE);
                  fclose($Pair[0]);
                  exit(0);
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRcA = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
               // 3b: del() dropping Packages whose __destruct() forks
               $Loop->del($Dummy[0], Poll::EVENT_READ);
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
               $Loop->loop = false;
            });
            $Loop->loop();
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $results['h4_del_and_pkg'] = [$childRcA, $childRcB, $Counter->bytes];
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Dummy[0]); fclose($Dummy[1]);

            // 4) H5: fork inside advance() $Enter() before Fiber->resume() closes Pair[0]
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $childRc = -1;
            $parentPid = getmypid();
            $F = new Fiber(static function () use ($Pair, $parentPid): void {
               Fiber::suspend();
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
            });
            $F->start();
            $Loop->bind($F, static function () use (&$childRc): void {
               $p = pcntl_fork();
               if ($p === 0) {
                  return;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            }, static function (): void {});
            $Loop->schedule($F, null);
            $Loop->defer(microtime(true) + 0.03, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $results['h5_enter_fork'] = [$childRc, $Counter->bytes];
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // 5) H6: fork inside evict() $Enter destructor (with $withdrawn === false) before $Leave destructor closes Pair[0]
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $childRc = -1;
            $parentPid = getmypid();
            $F = new Fiber(static function (): void { Fiber::suspend(); });
            $F->start();
            $Tok = Cancellation::open($F);
            $EnterGuard = new class($parentPid, $childRc) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc)
               {
                  $this->parentPid = $parentPid;
                  $this->childRc = &$childRc;
               }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     return;
                  }
                  $p = pcntl_fork();
                  if ($p === 0) {
                     return;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  }
               }
            };
            $LeaveCloser = new class($Pair[0], $parentPid) {
               /** @var resource */
               private mixed $sock;
               private int $parentPid;
               /** @param resource $sock */
               public function __construct (mixed $sock, int $parentPid)
               {
                  $this->sock = $sock;
                  $this->parentPid = $parentPid;
               }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid && is_resource($this->sock)) {
                     fclose($this->sock);
                     exit(0);
                  }
               }
            };
            // Bind WITHOUT scheduling ($withdrawn === false in evict()!)
            $Loop->bind(
               $F,
               static function () use ($EnterGuard): void { $_ = $EnterGuard; },
               static function () use ($LeaveCloser): void { $_ = $LeaveCloser; }
            );
            unset($EnterGuard, $LeaveCloser);
            $Tok->cancel();
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $results['h6_evict_dtor_fork'] = [$childRc, $Counter->bytes];
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // 6) H12: schedule() in a forked child on a paused/stopped loop returns true and runs the Fiber
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Loop->add($Pair[0], Poll::EVENT_READ, $counter());
            $Loop->defer(microtime(true) + 0.005, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $childRc = -1;
            $p = pcntl_fork();
            if ($p === 0) {
               $ran = false;
               $CF = new Fiber(static function () use (&$ran, $Loop): void {
                  Fiber::suspend();
                  $ran = true;
                  $Loop->loop = false;
               });
               $CF->start();
               $ok = $Loop->schedule($CF, null);
               $Loop->loop = true;
               $Loop->defer(microtime(true) + 0.1, static function () use ($Loop): void {
                  $Loop->loop = false;
               });
               $Loop->loop();
               $Loop->destroy();
               exit($ok === true && $ran === true ? 0 : 1);
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
            }
            $results['h12_stopped_child_schedule'] = $childRc;
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // 7) R22-M6 + R22-H2: connect() fork + reading() fork with $Loop->loop === true (same-wakeup sibling + self-del dtor)
            $childRcConn = -1;
            $parentPid = getmypid();
            $Pair = $pair();
            $Listen = $pair();
            $Counter = $counter();
            $ForkConn = new class($Pair[0], $parentPid, $childRcConn) implements Connections {
               /** @var resource */
               private mixed $pair;
               private int $parentPid;
               private int $childRc;
               /** @param resource $pair */
               public function __construct (mixed $pair, int $parentPid, int &$childRc)
               {
                  $this->pair = $pair;
                  $this->parentPid = $parentPid;
                  $this->childRc = &$childRc;
               }
               public function connect (): bool
               {
                  if (getmypid() !== $this->parentPid) {
                     return true;
                  }
                  $p = pcntl_fork();
                  if ($p === 0) {
                     return true;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  }

                  return true;
               }
            };
            $LoopC = new Poll($ForkConn);
            $LoopC->add($Listen[0], Poll::EVENT_CONNECT, true);
            $LoopC->add($Pair[0], Poll::EVENT_READ, new class($Counter, $parentPid, $LoopC) {
               private object $Counter;
               private int $parentPid;
               private Poll $Loop;
               public function __construct (object $Counter, int $parentPid, Poll $Loop)
               {
                  $this->Counter = $Counter;
                  $this->parentPid = $parentPid;
                  $this->Loop = $Loop;
               }
               public function reading (mixed $Socket): void
               {
                  if (getmypid() !== $this->parentPid) {
                     fclose($Socket);
                     exit(0);
                  }
                  $this->Counter->reading($Socket);
                  $this->Loop->loop = false;
               }
            });
            fwrite($Listen[1], 'c');
            usleep(1_000);
            fwrite($Pair[1], 'x');
            $stopConn = $LoopC->defer(microtime(true) + 0.05, static function () use ($LoopC): void { $LoopC->loop = false; });
            $LoopC->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            $LoopC->cancel($stopConn);
            $LoopC->del($Listen[0], Poll::EVENT_CONNECT);
            fwrite($Pair[1], 'mom');
            $serve($LoopC, $Counter, 4);
            $LoopC->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Listen[0]); fclose($Listen[1]);

            // 7b) R22-H2: reading() self-del() + fork returning with $Loop->loop === true (dtor closes Pair[0] in child)
            $LoopR = new Poll($Connections);
            $Pair = $pair();
            $Trig = $pair();
            $CounterR = $counter();
            $childRcRead = -1;
            $parentPid = getmypid();
            $LoopR->add($Pair[0], Poll::EVENT_READ, $CounterR);
            $LoopR->add($Trig[0], Poll::EVENT_READ, new class($LoopR, $Pair[0], $parentPid, $childRcRead) {
               private Poll $Loop;
               /** @var resource */
               private mixed $pair;
               private int $parentPid;
               private int $childRc;
               /** @param resource $pair */
               public function __construct (Poll $Loop, mixed $pair, int $parentPid, int &$childRc)
               {
                  $this->Loop = $Loop;
                  $this->pair = $pair;
                  $this->parentPid = $parentPid;
                  $this->childRc = &$childRc;
               }
               public function reading (mixed $Socket): void
               {
                  @fread($Socket, 64);
                  $this->Loop->del($Socket, Poll::EVENT_READ);
                  $p = pcntl_fork();
                  if ($p === 0) {
                     // Return with $Loop->loop === true -> Poll::loop() must guard before $Package = null dtor!
                     return;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                     $this->Loop->loop = false;
                  }
               }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid && is_resource($this->pair)) {
                     fclose($this->pair);
                     exit(0);
                  }
               }
            });
            fwrite($Trig[1], 'x');
            $stopRead = $LoopR->defer(microtime(true) + 0.1, static function () use ($LoopR): void { $LoopR->loop = false; });
            $LoopR->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            $LoopR->cancel($stopRead);
            fwrite($Pair[1], 'mom');
            $serve($LoopR, $CounterR, 3);
            $LoopR->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Trig[0]); fclose($Trig[1]);
            $results['r22_connect_and_reading'] = [$childRcConn, $Counter->bytes, $childRcRead, $CounterR->bytes];

            // 8) R22-M6 + R22-H1 + R22-H4 + R22-H5: bind() dtor-between fork, Readiness subclass dtor fork,
            //    advance() stale $dropLeave fork, and reap() GC cycle collection fork on pooled Fiber
            // 8a) bind() $OldEnter dtor forks before $OldLeave dtor closes Pair[0]
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $childRcBind = -1;
            $parentPid = getmypid();
            $FB = new Fiber(static function (): void { Fiber::suspend(); });
            $FB->start();
            $OldEG = new class($parentPid, $childRcBind) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $OldLC = new class($Pair[0], $parentPid) {
               /** @var resource */
               private mixed $sock;
               private int $parentPid;
               /** @param resource $sock */
               public function __construct (mixed $sock, int $parentPid) { $this->sock = $sock; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid && is_resource($this->sock)) { fclose($this->sock); exit(0); }
               }
            };
            $Loop->bind($FB, static function () use ($OldEG): void { $_ = $OldEG; }, static function () use ($OldLC): void { $_ = $OldLC; });
            unset($OldEG, $OldLC);
            $Loop->bind($FB, static function (): void {}, static function (): void {});
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $bytesBind = $Counter->bytes;
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // 8b) R22-H1 / R23-H12: pre-allocated Readiness triggers GC AFTER Fiber::resume() (at queue()/drive() finally), not inside resume()
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $WaitP = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $Loop->add($WaitP[0], Poll::EVENT_READ, null);
            $childRcSub = -1;
            $subFiredBeforeSuspend = false;
            $parentPid = getmypid();
            $KeepR = Readiness::read($WaitP[0], 0.0);
            $FSub = new Fiber(static function () use ($KeepR, $parentPid, &$childRcSub, &$subFiredBeforeSuspend): void {
               Fiber::suspend();
               gc_collect_cycles();
               $CycleSubA = new class($parentPid, $childRcSub) {
                  public mixed $other = null;
                  private int $parentPid;
                  private int $childRc;
                  public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                  public function __destruct ()
                  {
                     if (getmypid() !== $this->parentPid) { return; }
                     $p = pcntl_fork();
                     if ($p === 0) { return; }
                     if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                  }
               };
               $CycleSubB = new stdClass;
               $CycleSubA->other = $CycleSubB;
               $CycleSubB->other = $CycleSubA;
               unset($CycleSubA, $CycleSubB);
               $threshSub = gc_status()['threshold'];
               while (gc_status()['roots'] < $threshSub - 11) {
                  $O = new stdClass;
                  $O->self = $O;
                  $O = null;
               }
               $subFiredBeforeSuspend = $childRcSub !== -1;
               Fiber::suspend($KeepR);
            });
            $Loop->schedule($FSub, $FSub->start());
            $FSib = new Fiber(static function () use ($Pair, $parentPid): void {
               Fiber::suspend();
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
            });
            $Loop->schedule($FSib, $FSib->start());
            $stopSub = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            $Loop->cancel($stopSub);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $bytesSub = $subFiredBeforeSuspend ? -1 : $Counter->bytes;
            $Loop->destroy();
            unset($FSub, $FSib, $KeepR);
            fclose($Pair[0]); fclose($Pair[1]); fclose($WaitP[0]); fclose($WaitP[1]);

            // 8b2) R24-H15 / R24-H11 / R25-M2: non-I/O $KeepObj hits drive() $value=null (d=4) & step() drive() return (d=5,6),
            // plus direct interrupt() sub-case killing removing drive()'s post-$value=null guard independently of step()
            $subObjOk = true;
            foreach ([4, 5, 6] as $deltaObj) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Counter = $counter();
               $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
               $childRcObj = -1;
               $objPremature = false;
               $parentPid = getmypid();
               $KeepObj = new stdClass;
               $FObj = new Fiber(static function () use ($KeepObj, $parentPid, &$childRcObj, &$objPremature, $deltaObj): void {
                  Fiber::suspend();
                  gc_collect_cycles();
                  $CycleA = new class($parentPid, $childRcObj) {
                     public mixed $other = null;
                     private int $parentPid;
                     private int $childRc;
                     public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                     public function __destruct ()
                     {
                        if (getmypid() !== $this->parentPid) { return; }
                        $p = pcntl_fork();
                        if ($p === 0) { return; }
                        if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                     }
                  };
                  $CycleB = new stdClass;
                  $CycleA->other = $CycleB;
                  $CycleB->other = $CycleA;
                  unset($CycleA, $CycleB);
                  $threshObj = gc_status()['threshold'];
                  while (gc_status()['roots'] < $threshObj - $deltaObj) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
                  $objPremature = $childRcObj !== -1;
                  Fiber::suspend($KeepObj);
               });
               $Loop->schedule($FObj, $FObj->start());
               $FSibObj = new Fiber(static function () use ($Pair, $parentPid): void {
                  Fiber::suspend();
                  if (getmypid() !== $parentPid) {
                     fclose($Pair[0]);
                     exit(0);
                  }
               });
               $Loop->schedule($FSibObj, $FSibObj->start());
               $stopObj = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
               $Loop->cancel($stopObj);
               fwrite($Pair[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($objPremature || $childRcObj !== 0 || $Counter->bytes !== 3) {
                  $subObjOk = false;
               }
               $Loop->destroy();
               unset($FObj, $FSibObj, $KeepObj);
               fclose($Pair[0]); fclose($Pair[1]);
            }
            // Direct Fibers::drive() probe (R28-M7: detects removing drive()'s post-$value=null guard independently of interrupt()'s finally)
            $intObjFired = 0;
            foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $deltaIntObj) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Loop->add($Pair[0], Poll::EVENT_READ, null);
               $childRcInt = -1;
               $parentPid = getmypid();
               $inDrive8b2 = false;
               $KeepInt = new stdClass;
               $FInt = new Fiber(static function () use ($KeepInt, $parentPid, &$childRcInt, &$inDrive8b2, $deltaIntObj): void {
                  try {
                     Fiber::suspend();
                  }
                  catch (Throwable) {
                     gc_collect_cycles();
                     $CycleA = new class($parentPid, $childRcInt, $inDrive8b2) {
                        public mixed $other = null;
                        private int $parentPid;
                        private int $childRc;
                        private bool $active;
                        public function __construct (int $parentPid, int &$childRc, bool &$active) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->active = &$active; }
                        public function __destruct ()
                        {
                           if ($this->active === false || getmypid() !== $this->parentPid) { return; }
                           $insideDrive = false;
                           foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                              if (($frame['class'] ?? '') === Fibers::class && ($frame['function'] ?? '') === 'drive') {
                                 $insideDrive = true;
                                 break;
                              }
                           }
                           if ($insideDrive === false) { return; }
                           $p = pcntl_fork();
                           if ($p === 0) { return; }
                           if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                        }
                     };
                     $CycleB = new stdClass;
                     $CycleA->other = $CycleB;
                     $CycleB->other = $CycleA;
                     unset($CycleA, $CycleB);
                     $tInt = gc_status()['threshold'];
                     while (gc_status()['roots'] < $tInt - $deltaIntObj) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                     Fiber::suspend($KeepInt);
                  }
               });
               $FInt->start();
               $inDrive8b2 = true;
               (function () use ($FInt, $parentPid): void {
                  $delivered = false;
                  $Fibs = $this->Fibers;
                  $gen = $this->generation;
                  $reads = &$this->reads;
                  $writes = &$this->writes;
                  $connecting = $this->connecting;
                  $reading = $this->reading;
                  $writing = $this->writing;
                  (function () use ($FInt, $gen, $parentPid, &$reads, &$writes, $connecting, $reading, $writing, &$delivered): void {
                     $this->drive($FInt, $gen, 0, null, 0, $parentPid, $reads, $writes, $connecting, $reading, $writing, new RuntimeException('boom'), false, $delivered);
                  })->call($Fibs);
               })->call($Loop);
               $inDrive8b2 = false;
               if (getmypid() !== $parentPid) {
                  $KCh = (fn () => $this->Kernel)->call($Loop);
                  exit($KCh->open === false ? 0 : 1);
               }
               gc_collect_cycles();
               if ($childRcInt !== -1) {
                  $intObjFired++;
                  if ($childRcInt !== 0) {
                     $subObjOk = false;
                  }
               }
               $Loop->destroy();
               unset($FInt, $KeepInt);
               fclose($Pair[0]); fclose($Pair[1]);
            }
            if ($intObjFired === 0) {
               $subObjOk = false;
            }

            // 8b3) R24-H15 / R23-M2 / R25-H9: Readiness subclass $deadline hook resumes $Self (dropping Fiber stack ref so drive() $value holds refcount 1)
            // and arms GC fork bomb so drive()'s $value = null invokes Readiness::__destruct(), killing restoring $seatedReadiness
            $rSubOk = true;
            foreach ([7, 8, 9] as $deltaRSub) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $WaitP = $pair();
               $Counter = $counter();
               $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
               $Loop->add($WaitP[0], Poll::EVENT_READ, null);
               $childRcRSub = -1;
               $parentPid = getmypid();
               $FRSub = new Fiber(static function () use ($WaitP, $Pair, $parentPid, &$childRcRSub, $deltaRSub): void {
                  Fiber::suspend();
                  $Self = Fiber::getCurrent();
                  Fiber::suspend(new class($WaitP[0], $Pair[0], $parentPid, $childRcRSub, $Self, $deltaRSub) extends Readiness {
                     /** @var resource */
                     private mixed $pair;
                     private int $parentPid;
                     private int $childRc;
                     private null|Fiber $Self;
                     private int $delta;
                     private bool $armed = false;
                     public float $deadline {
                        get {
                           if ($this->armed === false) {
                              $this->armed = true;
                              if ($this->Self !== null && $this->Self->isSuspended()) {
                                 $F = $this->Self;
                                 $this->Self = null;
                                 $F->resume();
                              }
                              gc_collect_cycles();
                              $CycleA = new class($this->parentPid, $this->childRc) {
                                 public mixed $other = null;
                                 private int $parentPid;
                                 private int $childRc;
                                 public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                                 public function __destruct ()
                                 {
                                    if (getmypid() !== $this->parentPid) { return; }
                                    $p = pcntl_fork();
                                    if ($p === 0) { return; }
                                    if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                                 }
                              };
                              $CycleB = new stdClass;
                              $CycleA->other = $CycleB;
                              $CycleB->other = $CycleA;
                              unset($CycleA, $CycleB);
                              $tR = gc_status()['threshold'];
                              while (gc_status()['roots'] < $tR - $this->delta) {
                                 $O = new stdClass;
                                 $O->self = $O;
                                 $O = null;
                              }
                           }

                           return 0.0;
                        }
                     }
                     /**
                      * @param resource $socket
                      * @param resource $pair
                      */
                     public function __construct (mixed $socket, mixed $pair, int $parentPid, int &$childRc, null|Fiber $Self, int $delta)
                     {
                        parent::__construct($socket, Poll::SCHEDULE_READ, 0.0);
                        $this->pair = $pair;
                        $this->parentPid = $parentPid;
                        $this->childRc = &$childRc;
                        $this->Self = $Self;
                        $this->delta = $delta;
                     }
                     public function __destruct ()
                     {
                        if (getmypid() !== $this->parentPid && is_resource($this->pair)) {
                           fclose($this->pair);
                           exit(0);
                        }
                     }
                  });
                  Fiber::suspend();
               });
               $Loop->schedule($FRSub, $FRSub->start());
               $stopRSub = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
               $Loop->cancel($stopRSub);
               fwrite($Pair[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($childRcRSub !== 0 || $Counter->bytes !== 3) {
                  $rSubOk = false;
               }
               $Loop->destroy();
               unset($FRSub);
               fclose($Pair[0]); fclose($Pair[1]); fclose($WaitP[0]); fclose($WaitP[1]);
            }

            // 8c) R22-H4: advance() rebind reusing shared $Leave where $Enter1 dtor evicts $Leave and $Leave dtor forks
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $childRcAdv = -1;
            $parentPid = getmypid();
            $SharedLeaveObj = new class($parentPid, $childRcAdv) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $SharedLeave = static function () use ($SharedLeaveObj): void { $_ = $SharedLeaveObj; };
            unset($SharedLeaveObj);
            $Tok2Ref = null;
            $FAdvH4 = new Fiber(static function () use ($Loop, &$SharedLeave, &$Tok2Ref): void {
               Fiber::suspend();
               $Self = Fiber::getCurrent();
               $Tok2Ref = Cancellation::open($Self);
               $Loop->bind($Self, static function (): void {}, $SharedLeave);
               $SharedLeave = null;
            });
            $FAdvH4->start();
            $EvictorObj = new class($Tok2Ref) {
               private null|Cancellation $Tok;
               public function __construct (null|Cancellation &$Tok) { $this->Tok = &$Tok; }
               public function __destruct () { $this->Tok?->cancel(); }
            };
            $Loop->bind($FAdvH4, static function () use ($EvictorObj): void { $_ = $EvictorObj; }, $SharedLeave);
            unset($EvictorObj);
            $Loop->schedule($FAdvH4, null);
            $FSibAdv = new Fiber(static function () use ($Pair, $parentPid): void {
               Fiber::suspend();
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
            });
            $Loop->schedule($FSibAdv, $FSibAdv->start());
            $stopAdv = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            $Loop->cancel($stopAdv);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $bytesAdv = $Counter->bytes;
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // 8d) R22-H5 / R23-H10 / R23-H13: hoist $FibersReap above gc_collect_cycles() so GC fires INSIDE reap() (Grave 1 drop), never before reap()
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $childRcReap = -1;
            $parentPid = getmypid();
            $PooledG1 = new Fiber(static function (): void { Fiber::suspend(); });
            $PooledG1->start();
            $UnrefG2 = new Fiber(static function () use ($Pair, $parentPid): void {
               try {
                  Fiber::suspend();
               }
               finally {
                  if (getmypid() !== $parentPid && is_resource($Pair[0])) {
                     fclose($Pair[0]);
                     exit(0);
                  }
               }
            });
            $UnrefG2->start();
            $Loop->schedule($PooledG1, Poll::DETACH);
            $Loop->schedule($UnrefG2, Poll::DETACH);
            unset($UnrefG2);
            $FibersReap = (fn () => $this->Fibers)->call($Loop);
            // Collect existing roots so $PooledG1 is NOT already in the root buffer, then fill to threshold - 3
            gc_collect_cycles();
            $CycleA = new class($parentPid, $childRcReap) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $CycleB = new stdClass;
            $CycleA->other = $CycleB;
            $CycleB->other = $CycleA;
            unset($CycleA, $CycleB);
            $thresh = gc_status()['threshold'];
            while (gc_status()['roots'] < $thresh - 3) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $reapPremature = $childRcReap !== -1;
            $FibersReap->reap();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            $bytesReap = $reapPremature ? -1 : $Counter->bytes;
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // 8d2) R24-H17 (R23-H10 throwing GC bomb at Graveyard swap/unset) + R24-H5 (2nd GC at $Live = null in reap())
            $reapH10Ok = true;
            foreach ([1, 2] as $deltaReap) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Counter = $counter();
               $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
               $childRcH10 = -1;
               $unwoundH10 = false;
               $parentPid = getmypid();
               $PooledA = new Fiber(static function (): void { Fiber::suspend(); });
               $PooledA->start();
               $PooledB = new Fiber(static function (): void { Fiber::suspend(); });
               $PooledB->start();
               $UnrefH10 = new Fiber(static function () use ($Pair, $parentPid, &$unwoundH10): void {
                  try {
                     Fiber::suspend();
                  }
                  finally {
                     $unwoundH10 = true;
                     if (getmypid() !== $parentPid && is_resource($Pair[0])) {
                        fclose($Pair[0]);
                        exit(0);
                     }
                  }
               });
               $UnrefH10->start();
               $Loop->schedule($PooledA, Poll::DETACH);
               $Loop->schedule($PooledB, Poll::DETACH);
               $Loop->schedule($UnrefH10, Poll::DETACH);
               unset($UnrefH10);
               $FibersH10 = (fn () => $this->Fibers)->call($Loop);
               gc_collect_cycles();
               $CycleA = new class($parentPid, $childRcH10) {
                  public mixed $other = null;
                  private int $parentPid;
                  private int $childRc;
                  public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                  public function __destruct ()
                  {
                     if (getmypid() !== $this->parentPid) { return; }
                     $p = pcntl_fork();
                     if ($p === 0) {
                        throw new RuntimeException('R23-H10 GC fork throw in child');
                     }
                     if ($p > 0) {
                        pcntl_waitpid($p, $st);
                        $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;

                        throw new RuntimeException('R23-H10 GC fork throw in parent');
                     }
                  }
               };
               $CycleB = new stdClass;
               $CycleA->other = $CycleB;
               $CycleB->other = $CycleA;
               unset($CycleA, $CycleB);
               $threshH10 = gc_status()['threshold'];
               while (gc_status()['roots'] < $threshH10 - $deltaReap) {
                  $O = new stdClass;
                  $O->self = $O;
                  $O = null;
               }
               $h10Premature = $childRcH10 !== -1;
               $threwOut = false;
               try {
                  $FibersH10->reap();
               }
               catch (Throwable) {
                  $threwOut = true;
               }
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit($threwOut ? 2 : 0);
               }
               fwrite($Pair[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($h10Premature || $threwOut || $childRcH10 !== 0 || $unwoundH10 === false || $Counter->bytes !== 3) {
                  $reapH10Ok = false;
               }
               $Loop->destroy();
               unset($PooledA, $PooledB, $FibersH10);
               fclose($Pair[0]); fclose($Pair[1]);
            }

            // 8d3) R24-H5: F1 rescues self in finally, forks, and arms GC bomb -> $Live=null in reap() must NOT fire GC with parent epoll open
            $reapH5Ok = true;
            foreach ([6, 7] as $deltaH5Reap) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Counter = $counter();
               $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
               $childRcH5Reap = -1;
               $parentPid = getmypid();
               $RescuedH5 = null;
               $Keep2Reap = [];
               $F1Reap = new Fiber(static function () use ($Loop, $Pair, $parentPid, &$childRcH5Reap, &$RescuedH5, &$Keep2Reap, $deltaH5Reap): void {
                  try {
                     Fiber::suspend();
                  }
                  finally {
                     $RescuedH5 = Fiber::getCurrent();
                     $p = pcntl_fork();
                     if ($p === 0) {
                        gc_collect_cycles();
                        $G1 = new class($Loop, $Pair[0]) {
                           public mixed $other = null;
                           private Poll $Loop;
                           /** @var resource */
                           private mixed $pair;
                           /** @param resource $pair */
                           public function __construct (Poll $Loop, mixed $pair) { $this->Loop = $Loop; $this->pair = $pair; }
                           public function __destruct ()
                           {
                              $_ = $this->Loop;
                              if (is_resource($this->pair)) {
                                 fclose($this->pair);
                              }
                           }
                        };
                        $G2 = new stdClass;
                        $G1->other = $G2;
                        $G2->other = $G1;
                        unset($G1, $G2);
                        $t2 = gc_status()['threshold'];
                        while (gc_status()['roots'] < $t2 - $deltaH5Reap) {
                           $O = new stdClass;
                           $Keep2Reap[] = $O;
                           $O = null;
                        }
                     }
                     else if ($p > 0) {
                        pcntl_waitpid($p, $st);
                        $childRcH5Reap = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                     }
                  }
               });
               $F1Reap->start();
               $Loop->schedule($F1Reap, Poll::DETACH);
               unset($F1Reap);
               $FibersH5Reap = (fn () => $this->Fibers)->call($Loop);
               $FibersH5Reap->reap();
               if (getmypid() !== $parentPid) {
                  exit(0);
               }
               fwrite($Pair[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($childRcH5Reap !== 0 || $Counter->bytes !== 3) {
                  $reapH5Ok = false;
               }
               $RescuedH5 = null;
               $Keep2Reap = [];
               $Loop->destroy();
               unset($FibersH5Reap);
               fclose($Pair[0]); fclose($Pair[1]);
            }

            $results['r22_bind_readiness_adv_reap'] = [
               $childRcBind, $bytesBind,
               $childRcSub, $bytesSub,
               $subObjOk, $rSubOk,
               $childRcAdv, $bytesAdv,
               $childRcReap, $bytesReap,
               $reapH10Ok, $reapH5Ok,
            ];
         }
         finally {
            $Wrap::$Inner = null;
            $Wrap::$OnCast = null;
            $Wrap::$OnClose = null;
            @stream_wrapper_unregister($scheme);
         }

         return $results;
      });
      $r21Observed = json_encode($R21Fork);

      yield assert(
         assertion: $R21Fork['end'] === 'done'
            && $R21Fork['report'] === [
               'h1_flush_sibling' => [0, 3, 3],
               'h3_cast_warm' => [0, 3],
               'h4_del_and_pkg' => [0, 0, 3],
               'h5_enter_fork' => [0, 3],
               'h6_evict_dtor_fork' => [0, 3],
               'h12_stopped_child_schedule' => 0,
               'r22_connect_and_reading' => [0, 4, 0, 3],
               'r22_bind_readiness_adv_reap' => [0, 3, 0, 3, true, true, 0, 3, 0, 3, true, true],
            ],
         description: "Round 21/22 fork-safety regressions (H1-H6, H12, R22-H1/H2/H4/H5) hold — observed: {$r21Observed}"
      );

      // @ Round 23 fork-safety regressions (R23-H1, H2, H5, H7, H8, H9, H11):
      $R23Fork = $isolate(static function () use ($Connections): array {
         $results = [];
         $pair = static function (): array {
            $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($P === false) {
               throw new RuntimeException('Could not create socket pair.');
            }

            return $P;
         };
         $counter = static function (): object {
            return new class {
               public int $bytes = 0;
               public function reading (mixed $Socket): void
               {
                  $this->bytes += strlen((string) @fread($Socket, 64));
               }
            };
         };
         $serve = static function (Poll $Loop, object $Counter, int $want): void {
            $Loop->loop = true;
            $Loop->repeat(0.005, static function () use ($Loop, $Counter, $want): void {
               if ($Counter->bytes >= $want) {
                  $Loop->loop = false;
               }
            });
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
         };
         $armGcFork = static function (int $parentPid, int &$childRc, int $delta, null|Poll $Stopped = null): void {
            gc_collect_cycles();
            $A = new class($parentPid, $childRc, $Stopped) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               // ! The loop of the parent, when it ends with the child
               private null|Poll $Stopped;
               public function __construct (int $parentPid, int &$childRc, null|Poll $Stopped) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->Stopped = $Stopped; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                  if ($this->Stopped !== null) { $this->Stopped->loop = false; }
               }
            };
            $B = new stdClass;
            $A->other = $B;
            $B->other = $A;
            unset($A, $B);
            $thresh = gc_status()['threshold'];
            while (gc_status()['roots'] < $thresh - $delta) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
         };

         // 9a1) R23-H1 part A (READ & WRITE): 3-socket batch [S1(Pkg1), S2(Fiber dels S1), S3(Pkg3)] — Pkg1 MUST be destroyed inside del(S1), NOT deferred to S3
         $h1aReadWriteOk = true;
         foreach ([Poll::EVENT_READ, Poll::EVENT_WRITE] as $flag1a) {
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $S1 = $pair();
            $S2 = $pair();
            $S3 = $pair();
            stream_set_blocking($S1[0], false);
            stream_set_blocking($S2[0], false);
            stream_set_blocking($S3[0], false);
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRc1a = -1;
            $pkg3RanInChild = false;
            $Loop->add($S1[0], $flag1a, new class($Loop, $parentPid, $childRc1a) {
               private Poll $Loop;
               private int $parentPid;
               private int $childRc;
               public function __construct (Poll $Loop, int $parentPid, int &$childRc) { $this->Loop = $Loop; $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function reading (mixed $Socket): void { @fread($Socket, 16); }
               public function writing (mixed $Socket): void { @fwrite($Socket, 'w'); }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) {
                     $this->Loop->loop = false;

                     return;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  }
               }
            });
            $FDel = new Fiber(static function () use ($Loop, $S1, $S2, $flag1a): void {
               Fiber::suspend($flag1a === Poll::EVENT_WRITE ? Readiness::write($S2[0]) : $S2[0]);
               if ($flag1a === Poll::EVENT_READ) {
                  @fread($S2[0], 16);
               }
               $Loop->del($S1[0], $flag1a);
            });
            $Loop->schedule($FDel, $FDel->start());
            $Loop->add($S3[0], $flag1a, new class($Loop, $Pair[0], $parentPid, $pkg3RanInChild) {
               private Poll $Loop;
               /** @var resource */
               private mixed $pair;
               private int $parentPid;
               private bool $ranInChild;
               /** @param resource $pair */
               public function __construct (Poll $Loop, mixed $pair, int $parentPid, bool &$ranInChild) { $this->Loop = $Loop; $this->pair = $pair; $this->parentPid = $parentPid; $this->ranInChild = &$ranInChild; }
               public function reading (mixed $Socket): void
               {
                  @fread($Socket, 16);
                  if (getmypid() !== $this->parentPid) {
                     $this->ranInChild = true;
                     fclose($this->pair);
                     exit(2);
                  }
                  $this->Loop->loop = false;
               }
               public function writing (mixed $Socket): void
               {
                  @fwrite($Socket, 'w');
                  if (getmypid() !== $this->parentPid) {
                     $this->ranInChild = true;
                     fclose($this->pair);
                     exit(2);
                  }
                  $this->Loop->loop = false;
               }
            });
            fwrite($S1[1], '1');
            fwrite($S2[1], '2');
            fwrite($S3[1], '3');
            $stop1a = $Loop->defer(microtime(true) + 0.1, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit($pkg3RanInChild ? 2 : 0);
            }
            $Loop->cancel($stop1a);
            $Loop->del($S3[0], $flag1a);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($childRc1a !== 0 || $Counter->bytes !== 3) {
               $h1aReadWriteOk = false;
            }
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]); fclose($S3[0]); fclose($S3[1]);
         }

         // 9a2) R23-H1 part B / R24-H16 (READ & WRITE): static reading()/writing() avoids GC_PURPLE on $this so GC fires directly at $Package = null
         $h1bReadWriteOk = true;
         foreach ([Poll::EVENT_READ, Poll::EVENT_WRITE] as $flag1b) {
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Trig = $pair();
            stream_set_blocking($Trig[0], false);
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRc1b = -1;
            $CyclicPkg = new class {
               public static null|Poll $Loop = null;
               /** @var null|resource */
               public static mixed $pair = null;
               public static int $childRc = -1;
               public mixed $self = null;
               public function __construct () { $this->self = $this; }
               public static function reading (mixed $Socket): void
               {
                  @fread($Socket, 16);
                  self::arm();
               }
               public static function writing (mixed $Socket): void
               {
                  @fwrite($Socket, 'w');
                  self::arm();
               }
               private static function arm (): void
               {
                  $p = pcntl_fork();
                  if ($p === 0) {
                     gc_collect_cycles();
                     $C1 = new class(self::$pair) {
                        public mixed $other = null;
                        /** @var null|resource */
                        private mixed $pair;
                        /** @param null|resource $pair */
                        public function __construct (mixed $pair) { $this->pair = $pair; }
                        public function __destruct () { if (is_resource($this->pair)) { fclose($this->pair); } }
                     };
                     $C2 = new stdClass;
                     $C1->other = $C2;
                     $C2->other = $C1;
                     unset($C1, $C2);
                     $t = gc_status()['threshold'];
                     while (gc_status()['roots'] < $t - 1) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                     if (self::$Loop !== null) {
                        self::$Loop->loop = false;
                     }

                     return;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     self::$childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                     if (self::$Loop !== null) {
                        self::$Loop->loop = false;
                     }
                  }
               }
            };
            $CyclicPkg::$Loop = $Loop;
            $CyclicPkg::$pair = $Pair[0];
            $CyclicPkg::$childRc = -1;
            $cyclicPkgClass = $CyclicPkg::class;
            $Loop->add($Trig[0], $flag1b, $CyclicPkg);
            unset($CyclicPkg);
            fwrite($Trig[1], 'x');
            $stop1b = $Loop->defer(microtime(true) + 0.1, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               exit(0);
            }
            $Loop->cancel($stop1b);
            $Loop->del($Trig[0], $flag1b);
            $childRc1b = $cyclicPkgClass::$childRc;
            $cyclicPkgClass::$Loop = null;
            $cyclicPkgClass::$pair = null;
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($childRc1b !== 0 || $Counter->bytes !== 3) {
               $h1bReadWriteOk = false;
            }
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Trig[0]); fclose($Trig[1]);
         }
         $results['r23_h1_pkg_loop'] = [$h1aReadWriteOk, $h1bReadWriteOk];

         // 9b) R23-H2 / R24-H13 / R24-H3: Kernel::flush() GC fork, $flushed bypass mutant-killer, and intra-flush stream_close() guard
         // ! Each fork that went wrong, by name: its exit code and what the parent read after it
         $h2Fails = [];
         foreach ([7, 8, 9, 10] as $delta) {
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Dirty = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $Loop->add($Dirty[0], Poll::EVENT_READ, null);
            $parentPid = getmypid();
            $childRcH2 = -1;
            $Loop->add($Dirty[0], Poll::EVENT_WRITE, new class($Loop, $Pair[0], $parentPid) {
               private Poll $Loop;
               /** @var resource */
               private mixed $pair;
               private int $parentPid;
               /** @param resource $pair */
               public function __construct (Poll $Loop, mixed $pair, int $parentPid) { $this->Loop = $Loop; $this->pair = $pair; $this->parentPid = $parentPid; }
               public function writing (mixed $Socket): void
               {
                  if (getmypid() !== $this->parentPid) {
                     fclose($this->pair);
                     exit(0);
                  }
                  $this->Loop->loop = false;
               }
            });
            $Loop->defer(microtime(true) - 1.0, static function () use ($armGcFork, $parentPid, &$childRcH2, $delta): void {
               $armGcFork($parentPid, $childRcH2, $delta);
            });
            $stopH2 = $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            $Loop->cancel($stopH2);
            $Loop->del($Dirty[0], Poll::EVENT_WRITE);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($childRcH2 !== 0 || $Counter->bytes !== 3) {
               $h2Fails[] = "flush {$delta}: exit {$childRcH2}, {$Counter->bytes} bytes";
            }
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Dirty[0]); fclose($Dirty[1]);
         }
         // 9b2) R24-H13: kill $flushed bypass on Poll.php:915 — child MUST enter await()->renew() at once, NOT block in the parent's epoll wait() until its timer
         $schemeH2b = 'r24h2bwrap' . getmypid();
         $WrapH2b = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnCast = null;
            public static null|Closure $OnClose = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed
            {
               if (self::$OnCast !== null) {
                  return (self::$OnCast)();
               }

               return self::$Inner ?? false;
            }
            public function stream_close (): void
            {
               if (self::$OnClose !== null) {
                  (self::$OnClose)();
               }
            }
         };
         stream_wrapper_register($schemeH2b, $WrapH2b::class);
         try {
            foreach ([8, 9, 10] as $deltaB) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Dirty = $pair();
               $WrapH2b::$Inner = $Pair[0];
               $WrapH2b::$OnCast = null;
               $WrapH2b::$OnClose = null;
               $WCast = fopen("{$schemeH2b}://bypass{$deltaB}", 'r+');
               if ($WCast === false) {
                  throw new RuntimeException('Could not open bypass wrapper.');
               }
               $Loop->add($WCast, Poll::EVENT_READ, null);
               $Loop->add($Dirty[0], Poll::EVENT_READ, null);
               $Loop->add($Dirty[0], Poll::EVENT_WRITE, null);
               $parentPid = getmypid();
               $childRcB = -1;
               // ! What came first in the child, not how long it took: a machine
               //   that runs the child late is no defect of `Poll`, and a child
               //   blocked in the parent's epoll leaves it by the timer, which is
               //   there for that alone: the parent stops when its child has left
               $first = 'nothing';
               $WrapH2b::$OnCast = static function () use ($Loop, $Pair, $parentPid, &$first): mixed {
                  if (getmypid() !== $parentPid) {
                     $first = $first === 'nothing' ? 'renewal' : $first;
                     $Loop->loop = false;
                  }

                  return $Pair[0];
               };
               $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, $Dirty, $armGcFork, $parentPid, &$childRcB, $deltaB): void {
                  $Loop->del($Dirty[0], Poll::EVENT_WRITE);
                  $armGcFork($parentPid, $childRcB, $deltaB, $Loop);
               });
               $Loop->defer(microtime(true) + 5.0, static function () use ($Loop, &$first): void {
                  $first = $first === 'nothing' ? 'timer' : $first;
                  $Loop->loop = false;
               });
               $Loop->loop();
               if (getmypid() !== $parentPid) {
                  exit(match ($first) { 'renewal' => 0, 'timer' => 2, default => 3 });
               }
               if ($childRcB !== 0) {
                  $h2Fails[] = "bypass {$deltaB}: exit {$childRcB} (2: its timer came before the renewal, 3: it left with neither)";
               }
               $Loop->destroy();
               fclose($WCast);
               fclose($Pair[0]); fclose($Pair[1]); fclose($Dirty[0]); fclose($Dirty[1]);
               // ? One hung child is enough: each one costs its whole timer
               if ($childRcB !== 0) {
                  break;
               }
            }

            // 9b3) R24-H3 / R24-H13 / R25-H8: 2-dirty-watcher flush() deleting $Dirty2[0] (modifyEvents) BEFORE $WDel (mask===0)
            // at delta=[7,8,9] kills reverting R24-H3 / Kernel::flush() gc_disable()
            foreach ([7, 8, 9] as $deltaF) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $WInner = $pair();
               $Dirty2 = $pair();
               $Counter = $counter();
               $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
               $Loop->add($Dirty2[0], Poll::EVENT_READ, null);
               $Loop->add($Dirty2[0], Poll::EVENT_WRITE, null);
               $WrapH2b::$Inner = $WInner[0];
               $WrapH2b::$OnCast = null;
               $parentPid = getmypid();
               $childRcF = -1;
               $WrapH2b::$OnClose = static function () use ($Pair, $parentPid): void {
                  if (getmypid() !== $parentPid && is_resource($Pair[0])) {
                     fclose($Pair[0]);
                     exit(0);
                  }
               };
               $WDel = fopen("{$schemeH2b}://flush{$deltaF}", 'r+');
               if ($WDel === false) {
                  throw new RuntimeException('Could not open flush wrapper.');
               }
               $Loop->add($WDel, Poll::EVENT_READ, null);
               $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$WDel, $Dirty2, $armGcFork, $parentPid, &$childRcF, $deltaF): void {
                  $Loop->del($Dirty2[0], Poll::EVENT_WRITE);
                  if ($WDel !== null) {
                     $Loop->del($WDel, Poll::EVENT_READ);
                     $WDel = null;
                  }
                  $armGcFork($parentPid, $childRcF, $deltaF);
               });
               $stopH3 = $Loop->defer(microtime(true) + 0.03, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
               $Loop->cancel($stopH3);
               fwrite($Pair[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($childRcF !== 0 || $Counter->bytes !== 3) {
                  $h2Fails[] = "close {$deltaF}: exit {$childRcF}, {$Counter->bytes} bytes";
               }
               $Loop->destroy();
               fclose($Pair[0]); fclose($Pair[1]); fclose($WInner[0]); fclose($WInner[1]); fclose($Dirty2[0]); fclose($Dirty2[1]);
            }
         }
         finally {
            $WrapH2b::$Inner = null;
            $WrapH2b::$OnCast = null;
            $WrapH2b::$OnClose = null;
            @stream_wrapper_unregister($schemeH2b);
         }
         $results['r23_h2_flush_gc'] = $h2Fails === [] ? true : $h2Fails;

         // 9c) R23-H5 / R24-H14: rebind inside $FH5 (not $Leave) + sweep delta [3, 4] so GC fires at $Enter = null, killing R23-H5 revert
         $h5Ok = true;
         foreach ([3, 4] as $deltaH5) {
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcH5 = -1;
            $h5Premature = false;
            $SharedEnter = static function (): void {};
            $LeaveCloser = new class($Pair[0], $parentPid) {
               /** @var resource */
               private mixed $pair;
               private int $parentPid;
               /** @param resource $pair */
               public function __construct (mixed $pair, int $parentPid) { $this->pair = $pair; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid && is_resource($this->pair)) {
                     fclose($this->pair);
                     exit(0);
                  }
               }
            };
            $FH5 = new Fiber(static function () use ($Loop, $SharedEnter): void {
               Fiber::suspend();
               $Loop->bind(Fiber::getCurrent(), $SharedEnter, static function (): void {});
            });
            $FH5->start();
            $Loop->bind(
               $FH5,
               $SharedEnter,
               static function () use ($LeaveCloser, $armGcFork, $parentPid, &$childRcH5, &$h5Premature, $deltaH5): void {
                  $_ = $LeaveCloser;
                  $armGcFork($parentPid, $childRcH5, $deltaH5);
                  $h5Premature = $childRcH5 !== -1;
               }
            );
            unset($LeaveCloser, $SharedEnter);
            $Loop->schedule($FH5, null);
            $stopH5 = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
            $Loop->cancel($stopH5);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($h5Premature || $childRcH5 !== 0 || $Counter->bytes !== 3) {
               $h5Ok = false;
            }
            $Loop->destroy();
            unset($FH5);
            fclose($Pair[0]); fclose($Pair[1]);
         }
         $results['r23_h5_advance_gc'] = $h5Ok;

         // 9d) R23-H7 / R23-H9 / R24-M6 / R24-H1: Fibers::evict() GC fork/throw (active & inactive) + post-Guard rebound generation survival
         $h7h9Ok = true;
         foreach ([6, 7, 8] as $delta) {
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Counter = $counter();
            $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcH7 = -1;
            $TokH7 = null;
            $FH7 = new Fiber(static function () use (&$TokH7, $Pair, &$childRcH7, $delta): void {
               Fiber::suspend();
               $p = pcntl_fork();
               if ($p === 0) {
                  gc_collect_cycles();
                  $C1 = new class($Pair[0]) {
                     public mixed $other = null;
                     /** @var resource */
                     private mixed $pair;
                     /** @param resource $pair */
                     public function __construct (mixed $pair) { $this->pair = $pair; }
                     public function __destruct () { if (is_resource($this->pair)) { fclose($this->pair); } }
                  };
                  $C2 = new stdClass;
                  $C1->other = $C2;
                  $C2->other = $C1;
                  unset($C1, $C2);
                  $t = gc_status()['threshold'];
                  while (gc_status()['roots'] < $t - $delta) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
                  $TokH7?->cancel();
                  exit(0);
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRcH7 = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            });
            $FH7->start();
            $TokH7 = Cancellation::open($FH7);
            $Loop->bind($FH7, static function (): void {}, static function (): void {});
            $Loop->schedule($FH7, null);
            $stopH7 = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               exit(0);
            }
            $Loop->cancel($stopH7);
            fwrite($Pair[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($childRcH7 !== 0 || $Counter->bytes !== 3) {
               $h7h9Ok = false;
            }
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);
         }
         // 9d2) R24-M6: non-pre-forked GC fork+throw bomb at evict() unset($Binding, $this->Bindings[$Fiber]) (active & inactive)
         foreach ([true, false] as $evictActive) {
            foreach ([5, 6] as $deltaEv) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Counter = $counter();
               $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
               $parentPid = getmypid();
               $childRcEv = -1;
               $TokEv = null;
               $stillBoundImmediately = false;
               $EnterCap = new stdClass;
               $LeaveCap = new stdClass;
               $FEv = new Fiber(static function () use ($Loop, $evictActive, &$TokEv, $parentPid, &$childRcEv, &$stillBoundImmediately, $deltaEv): void {
                  Fiber::suspend();
                  if ($evictActive) {
                     gc_collect_cycles();
                     $C1 = new class($parentPid, $childRcEv) {
                        public mixed $other = null;
                        private int $parentPid;
                        private int $childRc;
                        public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                        public function __destruct ()
                        {
                           if (getmypid() !== $this->parentPid) { return; }
                           $p = pcntl_fork();
                           if ($p === 0) {
                              throw new RuntimeException('evict GC child throw');
                           }
                           if ($p > 0) {
                              pcntl_waitpid($p, $st);
                              $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;

                              throw new RuntimeException('evict GC parent throw');
                           }
                        }
                     };
                     $C2 = new stdClass;
                     $C1->other = $C2;
                     $C2->other = $C1;
                     unset($C1, $C2);
                     $t = gc_status()['threshold'];
                     while (gc_status()['roots'] < $t - $deltaEv) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                     try {
                        $TokEv?->cancel();
                     }
                     catch (Throwable) {
                     }
                     // Capture immediately BEFORE $FEv returns and drive()->dispose() cleans up $Bindings
                     $FibersIn = (fn () => $this->Fibers)->call($Loop);
                     $stillBoundImmediately = isset(((fn () => $this->Bindings)->call($FibersIn))[Fiber::getCurrent()]);
                  }
               });
               $FEv->start();
               $TokEv = Cancellation::open($FEv);
               $Loop->bind(
                  $FEv,
                  static function () use ($EnterCap): void { $_ = $EnterCap; },
                  static function () use ($LeaveCap): void { $_ = $LeaveCap; }
               );
               unset($EnterCap, $LeaveCap);
               if ($evictActive) {
                  $Loop->schedule($FEv, null);
                  $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
                  $Loop->loop();
               }
               else {
                  $Loop->schedule($FEv, null);
                  gc_collect_cycles();
                  $C1 = new class($parentPid, $childRcEv) {
                     public mixed $other = null;
                     private int $parentPid;
                     private int $childRc;
                     public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                     public function __destruct ()
                     {
                        if (getmypid() !== $this->parentPid) { return; }
                        $p = pcntl_fork();
                        if ($p === 0) {
                           throw new RuntimeException('evict inactive GC child throw');
                        }
                        if ($p > 0) {
                           pcntl_waitpid($p, $st);
                           $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;

                           throw new RuntimeException('evict inactive GC parent throw');
                        }
                     }
                  };
                  $C2 = new stdClass;
                  $C1->other = $C2;
                  $C2->other = $C1;
                  unset($C1, $C2);
                  $t = gc_status()['threshold'];
                  while (gc_status()['roots'] < $t - $deltaEv) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
                  try {
                     $TokEv?->cancel();
                  }
                  catch (Throwable) {
                  }
               }
               if (getmypid() !== $parentPid) {
                  fclose($Pair[0]);
                  exit(0);
               }
               $FibersEv = (fn () => $this->Fibers)->call($Loop);
               $stillBound = isset(((fn () => $this->Bindings)->call($FibersEv))[$FEv]);
               $queuedAfter = count((fn () => $this->Fibers)->call($FibersEv));
               $gravesAfter = count((fn () => $this->Graveyard)->call($FibersEv));
               fwrite($Pair[1], 'mom');
               $serve($Loop, $Counter, 3);
               $expectedGraves = $evictActive ? 0 : 1;
               if ($childRcEv !== 0 || $stillBound || $stillBoundImmediately || $queuedAfter !== 0 || ($evictActive === false && $gravesAfter !== $expectedGraves) || $Counter->bytes !== 3) {
                  $h7h9Ok = false;
               }
               $Loop->destroy();
               unset($FEv, $TokEv, $FibersEv);
               fclose($Pair[0]); fclose($Pair[1]);
            }
         }
         // 9d3) R24-H1: evict() ($this->Guard)()->abandon()->stream_close() rebinds pooled Fiber to Gen-2; Gen-2 binding & queue MUST survive
         $schemeH1 = 'r24h1evict' . getmypid();
         $WrapH1 = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnClose = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed { return self::$Inner ?? false; }
            public function stream_close (): void
            {
               if (self::$OnClose !== null) {
                  $Fn = self::$OnClose;
                  self::$OnClose = null;
                  $Fn();
               }
            }
         };
         stream_wrapper_register($schemeH1, $WrapH1::class);
         try {
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $WInner = $pair();
            $WrapH1::$Inner = $WInner[0];
            $WPin = fopen("{$schemeH1}://pin", 'r+');
            if ($WPin === false) {
               throw new RuntimeException('Could not open R24-H1 wrapper.');
            }
            $Loop->add($Pair[0], Poll::EVENT_READ, null);
            $Loop->add($WPin, Poll::EVENT_READ, null);
            $FPooled = new Fiber(static function (): void {
               Fiber::suspend();
               Fiber::suspend();
            });
            $FPooled->start();
            $Tok1 = Cancellation::open($FPooled);
            $Loop->bind($FPooled, static function (): void {}, static function (): void {});
            $dtor2Ran = false;
            $dtor2GcOff = false;
            $Tok2 = null;
            $rcH1Evict = -1;
            $WrapH1::$OnClose = static function () use ($Loop, $FPooled, &$Tok2, &$dtor2Ran, &$dtor2GcOff): void {
               $Sentinel = new class($dtor2Ran, $dtor2GcOff) {
                  private bool $ran;
                  private bool $gcOff;
                  public function __construct (bool &$ran, bool &$gcOff) { $this->ran = &$ran; $this->gcOff = &$gcOff; }
                  public function __destruct ()
                  {
                     $this->ran = true;
                     $this->gcOff = gc_enabled() === false;
                  }
               };
               $Tok2 = Cancellation::open($FPooled);
               $Loop->bind($FPooled, static function () use ($Sentinel): void { $_ = $Sentinel; }, static function (): void {});
               $Loop->schedule($FPooled, null);
            };
            // Delete inside loop() and fork immediately so Kernel::$Watchers holds the last reference to $WPin in the child
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$WPin, $Tok1, $FPooled, &$Tok2, &$dtor2Ran, &$dtor2GcOff, &$rcH1Evict, $WrapH1): void {
               if ($WPin !== null) {
                  $Loop->del($WPin, Poll::EVENT_READ);
                  $WPin = null;
               }
               $p = pcntl_fork();
               if ($p === 0) {
                  $Tok1->cancel();
                  $FibersCh = (fn () => $this->Fibers)->call($Loop);
                  $BindingsCh = (fn () => $this->Bindings)->call($FibersCh);
                  $hasGen2 = isset($BindingsCh[$FPooled]) && $BindingsCh[$FPooled]['Token'] === $Tok2;
                  $queuedCh = count((fn () => $this->Fibers)->call($FibersCh));
                  $gravesCh = count((fn () => $this->Graveyard)->call($FibersCh));
                  $ok = $dtor2Ran === false && $dtor2GcOff === false && $hasGen2 && $queuedCh === 1 && $gravesCh === 0;
                  exit($ok ? 0 : 1);
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $rcH1Evict = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  $WrapH1::$OnClose = null;
                  $Loop->loop = false;
               }
            });
            $Loop->loop();
            if ($rcH1Evict !== 0) {
               $h7h9Ok = false;
            }
            $WrapH1::$OnClose = null;
            $Loop->destroy();
            unset($FPooled, $Tok1, $Tok2);
            fclose($Pair[0]); fclose($Pair[1]); fclose($WInner[0]); fclose($WInner[1]);
         }
         finally {
            $WrapH1::$Inner = null;
            $WrapH1::$OnClose = null;
            @stream_wrapper_unregister($schemeH1);
         }
         $results['r23_h7_h9_evict_abandon_gc'] = $h7h9Ok;

         // 9e) R23-H11: raw-resource Fiber::suspend($WaitP[0]) GC fork on queue() return must still guard before sibling Fiber
         $Loop = new Poll($Connections);
         $Pair = $pair();
         $WaitP = $pair();
         $Counter = $counter();
         $Loop->add($Pair[0], Poll::EVENT_READ, $Counter);
         $Loop->add($WaitP[0], Poll::EVENT_READ, null);
         $parentPid = getmypid();
         $childRcH11 = -1;
         $FRaw = new Fiber(static function () use ($WaitP, $armGcFork, $parentPid, &$childRcH11): void {
            Fiber::suspend();
            $armGcFork($parentPid, $childRcH11, 9);
            Fiber::suspend($WaitP[0]);
         });
         $Loop->schedule($FRaw, $FRaw->start());
         $FSibRaw = new Fiber(static function () use ($Pair, $parentPid): void {
            Fiber::suspend();
            if (getmypid() !== $parentPid) {
               fclose($Pair[0]);
               exit(0);
            }
         });
         $Loop->schedule($FSibRaw, $FSibRaw->start());
         $stopH11 = $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         if (getmypid() !== $parentPid) {
            fclose($Pair[0]);
            exit(0);
         }
         $Loop->cancel($stopH11);
         fwrite($Pair[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['r23_h11_raw_resource_gc'] = [$childRcH11, $Counter->bytes];
         $Loop->destroy();
         unset($FRaw, $FSibRaw);
         fclose($Pair[0]); fclose($Pair[1]); fclose($WaitP[0]); fclose($WaitP[1]);

         // 9f) R23-H8: Fibers::schedule() stack-local $entryPid (Readiness+stream_stat fork, bare-res stream_cast+renew fork, pre-schedule invalid-flag fork)
         $schemeH8 = 'r23h8wrap' . getmypid();
         $WrapH8 = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnCast = null;
            public static null|Closure $OnStat = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed
            {
               if (self::$OnCast !== null) {
                  $Fn = self::$OnCast;
                  self::$OnCast = null;

                  return $Fn();
               }

               return self::$Inner ?? false;
            }
            /** @return array<int|string,int>|false */
            public function stream_stat (): array|false
            {
               if (self::$OnStat !== null) {
                  $Fn = self::$OnStat;
                  self::$OnStat = null;

                  return $Fn();
               }

               return false;
            }
         };
         stream_wrapper_register($schemeH8, $WrapH8::class);
         $RegFile = tmpfile();
         if ($RegFile === false) {
            throw new RuntimeException('Could not create tmpfile.');
         }
         try {
            // (i) Readiness + Probe::classify() stream_stat() fork -> stopped child MUST NOT reject()
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Loop->add($Pair[0], Poll::EVENT_READ, null);
            $WrapH8::$Inner = $RegFile;
            $WStat = fopen("{$schemeH8}://stat", 'r+');
            if ($WStat === false) {
               throw new RuntimeException('Could not open stat stream.');
            }
            $rcH8a = -1;
            $parentPid = getmypid();
            $WrapH8::$OnStat = static function () use ($Loop, &$rcH8a): array|false {
               $p = pcntl_fork();
               if ($p === 0) {
                  $Loop->loop = false;

                  return false;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $rcH8a = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }

               return false;
            };
            $rejectedA = false;
            $FA = new Fiber(static function () use ($WStat, &$rejectedA): void {
               try {
                  Fiber::suspend(Readiness::read($WStat));
               }
               catch (Throwable) {
                  $rejectedA = true;
               }
            });
            $Loop->loop = true;
            $retA = $Loop->schedule($FA, $FA->start());
            if (getmypid() !== $parentPid) {
               exit($retA === false && $rejectedA === false && $FA->isSuspended() === true ? 0 : 1);
            }
            fclose($WStat);
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // (ii) Bare resource stream_cast() fork + add()/renew() -> stopped child MUST NOT reject()
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Other = $pair();
            $Loop->add($Pair[0], Poll::EVENT_READ, null);
            $WrapH8::$Inner = $Other[0];
            $WCast = fopen("{$schemeH8}://cast", 'r+');
            if ($WCast === false) {
               throw new RuntimeException('Could not open cast stream.');
            }
            $rcH8b = -1;
            $parentPid = getmypid();
            $WrapH8::$OnCast = static function () use ($Loop, $Other, &$rcH8b): mixed {
               $p = pcntl_fork();
               if ($p === 0) {
                  $Loop->loop = false;
                  $Loop->add($Other[0], Poll::EVENT_READ, null);

                  return false;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $rcH8b = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }

               return false;
            };
            $rejectedB = false;
            $FB = new Fiber(static function () use ($WCast, &$rejectedB): void {
               try {
                  Fiber::suspend($WCast);
               }
               catch (Throwable) {
                  $rejectedB = true;
               }
            });
            $Loop->loop = true;
            $retB = $Loop->schedule($FB, $FB->start());
            if (getmypid() !== $parentPid) {
               exit($retB === false && $rejectedB === false && $FB->isSuspended() === true ? 0 : 1);
            }
            fclose($WCast);
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]); fclose($Other[0]); fclose($Other[1]);

            // (iii) Pre-schedule fork in stopped child with invalid $flag = 999 -> MUST reject()
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $Loop->add($Pair[0], Poll::EVENT_READ, null);
            $Loop->loop = false;
            $rcH8c = -1;
            $p = pcntl_fork();
            if ($p === 0) {
               $rejectedC = false;
               $FC = new Fiber(static function () use ($Pair, &$rejectedC): void {
                  try {
                     Fiber::suspend($Pair[0]);
                  }
                  catch (Throwable) {
                     $rejectedC = true;
                  }
               });
               $retC = $Loop->schedule($FC, $FC->start(), 999);
               exit($retC === false && $rejectedC === true && $FC->isSuspended() === false ? 0 : 1);
            }
            if ($p > 0) {
               pcntl_waitpid($p, $st);
               $rcH8c = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
            }
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);

            // (iv) R24-M7: non-final Readiness subclass $deadline get-hook forks + closes socket -> stopped child MUST NOT reject()
            $Loop = new Poll($Connections);
            $Pair = $pair();
            $SubP = $pair();
            $Loop->add($Pair[0], Poll::EVENT_READ, null);
            $rcH8d = -1;
            $parentPid = getmypid();
            $rejectedD = false;
            $FD = new Fiber(static function () use ($Loop, $SubP, &$rcH8d, &$rejectedD): void {
               try {
                  Fiber::suspend(new class($SubP[0], $Loop, $rcH8d) extends Readiness {
                     private Poll $Loop;
                     private int $rc;
                     private bool $forked = false;
                     public float $deadline {
                        get {
                           if ($this->forked === false) {
                              $this->forked = true;
                              $p = pcntl_fork();
                              if ($p === 0) {
                                 $this->Loop->loop = false;
                                 if (is_resource($this->socket)) {
                                    fclose($this->socket);
                                 }

                                 return 0.0;
                              }
                              if ($p > 0) {
                                 pcntl_waitpid($p, $st);
                                 $this->rc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                              }
                           }

                           return 0.0;
                        }
                     }
                     /** @param resource $socket */
                     public function __construct (mixed $socket, Poll $Loop, int &$rc)
                     {
                        parent::__construct($socket, Poll::SCHEDULE_READ, 0.0);
                        $this->Loop = $Loop;
                        $this->rc = &$rc;
                     }
                  });
               }
               catch (Throwable) {
                  $rejectedD = true;
               }
            });
            $Loop->loop = true;
            $retD = $Loop->schedule($FD, $FD->start());
            if (getmypid() !== $parentPid) {
               exit($retD === false && $rejectedD === false && $FD->isSuspended() === true ? 0 : 1);
            }
            $Loop->destroy();
            fclose($Pair[0]); fclose($Pair[1]);
            if (is_resource($SubP[0])) { fclose($SubP[0]); }
            fclose($SubP[1]);

            // (v) R24-H6 / R25-M4: non-final Readiness subclass wrapping php://memory whose $deadline hook forks ->
            // Kernel::check() MUST preserve caller $entryPid on BOTH slow path ($renewInChild=false) AND sync fast path ($renewInChild=true)
            $rcH8e = 0;
            foreach ([false, true] as $renewInChild) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $Aux = $pair();
               $MemStream = fopen('php://memory', 'r+');
               if ($MemStream === false) {
                  throw new RuntimeException('Could not open php://memory.');
               }
               $Loop->add($Pair[0], Poll::EVENT_READ, null);
               $rcOne = -1;
               $parentPid = getmypid();
               $rejectedE = false;
               $FE = new Fiber(static function () use ($Loop, $MemStream, $Aux, $renewInChild, &$rcOne, &$rejectedE): void {
                  try {
                     Fiber::suspend(new class($MemStream, $Loop, $Aux[0], $renewInChild, $rcOne) extends Readiness {
                        private Poll $Loop;
                        /** @var resource */
                        private mixed $aux;
                        private bool $renewInChild;
                        private int $rc;
                        private bool $forked = false;
                        public float $deadline {
                           get {
                              if ($this->forked === false) {
                                 $this->forked = true;
                                 $p = pcntl_fork();
                                 if ($p === 0) {
                                    if ($this->renewInChild) {
                                       $this->Loop->add($this->aux, Poll::EVENT_READ, null);
                                    }
                                    $this->Loop->loop = false;

                                    return 0.0;
                                 }
                                 if ($p > 0) {
                                    pcntl_waitpid($p, $st);
                                    $this->rc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                                 }
                              }

                              return 0.0;
                           }
                        }
                        /**
                         * @param resource $socket
                         * @param resource $aux
                         */
                        public function __construct (mixed $socket, Poll $Loop, mixed $aux, bool $renewInChild, int &$rc)
                        {
                           parent::__construct($socket, Poll::SCHEDULE_READ, 0.0);
                           $this->Loop = $Loop;
                           $this->aux = $aux;
                           $this->renewInChild = $renewInChild;
                           $this->rc = &$rc;
                        }
                     });
                  }
                  catch (Throwable) {
                     $rejectedE = true;
                  }
               });
               $Loop->loop = true;
               $retE = $Loop->schedule($FE, $FE->start());
               if (getmypid() !== $parentPid) {
                  exit($retE === false && $rejectedE === false && $FE->isSuspended() === true ? 0 : 1);
               }
               if ($rcOne !== 0) {
                  $rcH8e = $rcOne;
               }
               $Loop->destroy();
               fclose($MemStream);
               fclose($Pair[0]); fclose($Pair[1]); fclose($Aux[0]); fclose($Aux[1]);
            }

            $results['r23_h8_schedule_entrypid'] = [$rcH8a, $rcH8b, $rcH8c, $rcH8d, $rcH8e];
         }
         finally {
            $WrapH8::$Inner = null;
            $WrapH8::$OnCast = null;
            $WrapH8::$OnStat = null;
            fclose($RegFile);
            @stream_wrapper_unregister($schemeH8);
         }

         return $results;
      });
      $r23Observed = json_encode($R23Fork);

      yield assert(
         assertion: $R23Fork['end'] === 'done'
            && $R23Fork['report'] === [
               'r23_h1_pkg_loop' => [true, true],
               'r23_h2_flush_gc' => true,
               'r23_h5_advance_gc' => true,
               'r23_h7_h9_evict_abandon_gc' => true,
               'r23_h11_raw_resource_gc' => [0, 3],
               'r23_h8_schedule_entrypid' => [0, 0, 0, 0, 0],
            ],
         description: "Round 23 fork-safety regressions (R23-H1, H2, H5, H7, H8, H9, H11) hold — observed: {$r23Observed}"
      );

      // @ Round 24 fork-safety & lifecycle regressions (R24-H4, H7, H8, H9, M2):
      $R24Fork = $isolate(static function () use ($Connections): array {
         $results = [];
         $pair = static function (): array {
            $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($P === false) {
               throw new RuntimeException('Could not create socket pair.');
            }

            return $P;
         };
         $counter = static function (): object {
            return new class {
               public int $bytes = 0;
               public function reading (mixed $Socket): void
               {
                  $this->bytes += strlen((string) @fread($Socket, 64));
               }
            };
         };
         $serve = static function (Poll $Loop, object $Counter, int $want): void {
            $Loop->loop = true;
            $Loop->repeat(0.005, static function () use ($Loop, $Counter, $want): void {
               if ($Counter->bytes >= $want) {
                  $Loop->loop = false;
               }
            });
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
         };
         $armGcFork = static function (int $parentPid, int &$childRc, int $delta): void {
            gc_collect_cycles();
            $A = new class($parentPid, $childRc) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $B = new stdClass;
            $A->other = $B;
            $B->other = $A;
            unset($A, $B);
            $thresh = gc_status()['threshold'];
            while (gc_status()['roots'] < $thresh - $delta) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
         };

         // 10a) R24-H4: post-wait $Ready = [] GC fork must NOT dispatch Fibers or Package::reading() in child with parent epoll open
         $h4Ok = true;
         foreach ([true, false] as $withFiber) {
            foreach ([7, 8, 9, 10] as $delta4) {
               $Loop = new Poll($Connections);
               $P1 = $pair();
               $P2 = $pair();
               stream_set_blocking($P1[0], false);
               $Counter = $counter();
               $Loop->add($P2[0], Poll::EVENT_READ, $Counter);
               $parentPid = getmypid();
               $childRc4 = -1;
               if ($withFiber) {
                  $FReady = new Fiber(static function () use ($Loop, $P1, $P2, $parentPid): void {
                     Fiber::suspend($P1[0]);
                     @fread($P1[0], 16);
                     if (getmypid() !== $parentPid) {
                        $KCh = (fn () => $this->Kernel)->call($Loop);
                        $bad = $KCh->open && $KCh->pid === $parentPid;
                        fclose($P2[0]);
                        exit($bad ? 2 : 0);
                     }
                     $Loop->loop = false;
                  });
                  $Loop->schedule($FReady, $FReady->start());
               }
               else {
                  $Loop->add($P1[0], Poll::EVENT_READ, new class($Loop, $P2[0], $parentPid) {
                     private Poll $Loop;
                     /** @var resource */
                     private mixed $pair;
                     private int $parentPid;
                     /** @param resource $pair */
                     public function __construct (Poll $Loop, mixed $pair, int $parentPid) { $this->Loop = $Loop; $this->pair = $pair; $this->parentPid = $parentPid; }
                     public function reading (mixed $Socket): void
                     {
                        @fread($Socket, 16);
                        if (getmypid() !== $this->parentPid) {
                           $KCh = (fn () => $this->Kernel)->call($this->Loop);
                           $bad = $KCh->open && $KCh->pid === $this->parentPid;
                           fclose($this->pair);
                           exit($bad ? 2 : 0);
                        }
                        $this->Loop->loop = false;
                     }
                  });
               }
               $Loop->defer(microtime(true) - 1.0, static function () use ($P1, $armGcFork, $parentPid, &$childRc4, $delta4): void {
                  fwrite($P1[1], 'r');
                  $armGcFork($parentPid, $childRc4, $delta4);
               });
               $stopH4 = $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               if (getmypid() !== $parentPid) {
                  fclose($P2[0]);
                  exit(0);
               }
               $Loop->cancel($stopH4);
               fwrite($P2[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($Counter->bytes !== 3 || $childRc4 !== 0) {
                  $h4Ok = false;
               }
               $Loop->destroy();
               fclose($P1[0]); fclose($P1[1]); fclose($P2[0]); fclose($P2[1]);
            }
         }
         $results['r24_h4_post_wait_ready_gc'] = $h4Ok;

         // 10b) R24-H7: Kernel::check() fast path inactive Watcher unset() triggers GC calling $Loop->destroy() -> returns false (no TypeError)
         $Loop = new Poll($Connections);
         $P7 = $pair();
         $Loop->add($P7[0], Poll::EVENT_READ, null);
         fclose($P7[0]);
         gc_collect_cycles();
         $C1 = new class($Loop) {
            public mixed $other = null;
            private Poll $Loop;
            public function __construct (Poll $Loop) { $this->Loop = $Loop; }
            public function __destruct () { $this->Loop->destroy(); }
         };
         $C2 = new stdClass;
         $C1->other = $C2;
         $C2->other = $C1;
         unset($C1, $C2);
         $t7 = gc_status()['threshold'];
         while (gc_status()['roots'] < $t7 - 1) {
            $O = new stdClass;
            $O->self = $O;
            $O = null;
         }
         $h7Threw = false;
         $h7Added = true;
         try {
            $h7Added = $Loop->add($P7[0], Poll::EVENT_WRITE, null);
         }
         catch (Throwable) {
            $h7Threw = true;
         }
         $Loop->destroy();
         fclose($P7[1]);
         $results['r24_h7_check_inactive_destroy'] = $h7Threw === false && $h7Added === false;

         // 10c) R24-H8 / R25-H7 / R25-H3: deterministic Guard::sync() SIGUSR1 fork with non-empty $Ready
         // (both when $Kernel stays abandoned AND when child renews $Kernel before Poll.php:1039)
         $h8Ok = true;
         if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal') && function_exists('posix_kill')) {
            $prevAsync = pcntl_async_signals();
            $prevSig = pcntl_signal_get_handler(SIGUSR1);
            try {
               foreach ([false, true] as $childRenews) {
                  $Loop = new Poll($Connections);
                  $P8 = $pair();
                  $Aux8 = $pair();
                  stream_set_blocking($P8[0], false);
                  $parentPid = getmypid();
                  $childRan = 0;
                  $childBad = 0;
                  $parentReads = 0;
                  $Loop->add($P8[0], Poll::EVENT_READ, new class($Loop, $parentPid, $parentReads) {
                     private Poll $Loop;
                     private int $parentPid;
                     private int $reads;
                     public function __construct (Poll $Loop, int $parentPid, int &$reads) { $this->Loop = $Loop; $this->parentPid = $parentPid; $this->reads = &$reads; }
                     public function reading (mixed $Socket): void
                     {
                        if (getmypid() !== $this->parentPid) {
                           exit(42);
                        }
                        @fread($Socket, 16);
                        $this->reads++;
                        $this->Loop->loop = false;
                     }
                  });
                  // 2-suspend tick Fiber keeps $Fibers->queued === true ($immediate = true skips pre-wait signal dispatch so Context::wait(0) returns non-empty $Ready and Guard::sync() dispatches SIGUSR1)
                  $FTick8 = new Fiber(static function (): void {
                     Fiber::suspend();
                     Fiber::suspend();
                  });
                  $Loop->schedule($FTick8, $FTick8->start());
                  pcntl_async_signals(true);
                  pcntl_signal(SIGUSR1, static function () use ($Loop, $Aux8, $parentPid, $childRenews, &$childRan, &$childBad): void {
                     if (getmypid() !== $parentPid) {
                        return;
                     }
                     $p = pcntl_fork();
                     if ($p === 0) {
                        if ($childRenews) {
                           $Loop->add($Aux8[0], Poll::EVENT_READ, null);
                           // Stop at top of Iteration 2 so only stale Iteration 1 $Ready dispatch could reach reading()
                           $Loop->defer(microtime(true) - 1.0, static function () use ($Loop): void { $Loop->loop = false; });
                        }
                        else {
                           $Loop->defer(microtime(true) - 1.0, static function () use ($Loop): void { $Loop->loop = false; });
                        }

                        return;
                     }
                     if ($p > 0) {
                        $childRan++;
                        pcntl_waitpid($p, $st);
                        if (pcntl_wifexited($st) === false || pcntl_wexitstatus($st) !== 0) {
                           $childBad++;
                        }
                     }
                  }, false);
                  $Loop->defer(microtime(true) - 1.0, static function () use ($P8, $parentPid): void {
                     pcntl_async_signals(false);
                     posix_kill($parentPid, SIGUSR1);
                     pcntl_async_signals(true);
                     fwrite($P8[1], 'x');
                  });
                  $Loop->defer(microtime(true) + 0.15, static function () use ($Loop): void { $Loop->loop = false; });
                  $Loop->loop();
                  if (getmypid() !== $parentPid) {
                     exit(0);
                  }
                  if ($childRan < 1 || $childBad !== 0 || $parentReads !== 1) {
                     $h8Ok = false;
                  }
                  $Loop->destroy();
                  fclose($P8[0]); fclose($P8[1]); fclose($Aux8[0]); fclose($Aux8[1]);
               }
            }
            finally {
               pcntl_signal(SIGUSR1, is_int($prevSig) || is_callable($prevSig) ? $prevSig : SIG_DFL);
               pcntl_async_signals($prevAsync);
            }
         }
         $results['r24_h8_await_sync_abandoned_ready'] = $h8Ok;

         // 10d) R24-H9 + 10e) R24-M2: drive() unseated raw resource stream_close() fork + abandon() Guard::drain($Watchers, $First, $this->OnGuard)
         $scheme24 = 'r24wrap' . getmypid();
         $Wrap24 = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnClose = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed { return self::$Inner ?? false; }
            public function stream_close (): void
            {
               if (self::$OnClose !== null) {
                  (self::$OnClose)();
               }
            }
         };
         stream_wrapper_register($scheme24, $Wrap24::class);
         try {
            // 10d) R24-H9 / R25-H5: GC on queue() return withdraws $F9 via schedule($F, null) + resumes Fiber AND forks ->
            // drive() MUST guard before dropping unseated $value so W9::stream_close() runs in child with Kernel->open === false
            // (asserted directly inside stream_close(), before Fibers::interrupt()'s finally guard runs)
            $h9Ok = false;
            foreach ([11, 12, 13, 14] as $delta9) {
               $Loop = new Poll($Connections);
               $Pair = $pair();
               $WInner = $pair();
               $Loop->add($Pair[0], Poll::EVENT_READ, null);
               $Wrap24::$Inner = $WInner[0];
               $parentPid = getmypid();
               $childRc9 = -1;
               $closedInDrive = false;
               $inInterrupt10d = false;
               $Wrap24::$OnClose = static function () use ($Loop, $Pair, $parentPid, &$closedInDrive): void {
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($Pair[0]);
                     exit($bad ? 2 : 0);
                  }
                  $closedInDrive = true;
               };
               $W9 = fopen("{$scheme24}://h9_{$delta9}", 'r+');
               if ($W9 === false) {
                  throw new RuntimeException('Could not open R24-H9 wrapper.');
               }
               $F9 = new Fiber(static function () use ($Loop, &$W9, $parentPid, &$childRc9, &$inInterrupt10d, $delta9): void {
                  try {
                     Fiber::suspend();
                  }
                  catch (Throwable) {
                     $LocalW = $W9;
                     $W9 = null;
                     $Self = Fiber::getCurrent();
                     gc_collect_cycles();
                     $C1 = new class($Loop, $Self, $parentPid, $childRc9, $inInterrupt10d) {
                        public mixed $other = null;
                        private Poll $Loop;
                        private null|Fiber $Fiber;
                        private int $parentPid;
                        private int $childRc;
                        private bool $active;
                        public function __construct (Poll $Loop, null|Fiber $Fiber, int $parentPid, int &$childRc, bool &$active) { $this->Loop = $Loop; $this->Fiber = $Fiber; $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->active = &$active; }
                        public function __destruct ()
                        {
                           if ($this->active === false) {
                              return;
                           }
                           if ($this->Fiber !== null && $this->Fiber->isSuspended()) {
                              $F = $this->Fiber;
                              $this->Fiber = null;
                              $this->Loop->schedule($F, null);
                              $F->resume();
                              if (getmypid() === $this->parentPid) {
                                 $p = pcntl_fork();
                                 if ($p === 0) {
                                    return;
                                 }
                                 if ($p > 0) {
                                    pcntl_waitpid($p, $st);
                                    $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                                 }
                              }
                           }
                        }
                     };
                     $C2 = new stdClass;
                     $C1->other = $C2;
                     $C2->other = $C1;
                     unset($C1, $C2);
                     $t9 = gc_status()['threshold'];
                     while (gc_status()['roots'] < $t9 - $delta9) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                     Fiber::suspend($LocalW);
                     $LocalW = null;
                     Fiber::suspend();
                  }
               });
               $Loop->schedule($F9, $F9->start());
               $inInterrupt10d = true;
               $Loop->interrupt($F9, new RuntimeException('drive raw stream'));
               $inInterrupt10d = false;
               if (getmypid() !== $parentPid) {
                  exit(0);
               }
               gc_collect_cycles();
               if ($closedInDrive) {
                  if ($childRc9 !== 0) {
                     $h9Ok = false;
                     $Wrap24::$OnClose = null;
                     $Loop->destroy();
                     unset($F9);
                     if (is_resource($W9)) { fclose($W9); }
                     fclose($Pair[0]); fclose($Pair[1]); fclose($WInner[0]); fclose($WInner[1]);
                     break;
                  }
                  $h9Ok = true;
               }
               $Wrap24::$OnClose = null;
               $Loop->destroy();
               unset($F9);
               if (is_resource($W9)) { fclose($W9); }
               fclose($Pair[0]); fclose($Pair[1]); fclose($WInner[0]); fclose($WInner[1]);
            }
            $results['r24_h9_drive_unseated_raw'] = $h9Ok;

            // 10e) R24-M2 / R25-H6: Kernel::abandon() draining 2 wrappers — W2::stream_close() re-opens $New[0] & forks -> W1::stream_close() MUST see Kernel->open === false
            $Loop = new Poll($Connections);
            $New = $pair();
            $In1 = $pair();
            $In2 = $pair();
            $Counter = $counter();
            $Wrap24::$OnClose = null;
            $Wrap24::$Inner = $In1[0];
            $W1 = fopen("{$scheme24}://m2_1", 'r+');
            if ($W1 === false) {
               throw new RuntimeException('Could not open R24-M2 wrapper 1.');
            }
            $Loop->add($W1, Poll::EVENT_READ, null);
            $Wrap24::$Inner = $In2[0];
            $W2 = fopen("{$scheme24}://m2_2", 'r+');
            if ($W2 === false) {
               throw new RuntimeException('Could not open R24-M2 wrapper 2.');
            }
            $Loop->add($W2, Poll::EVENT_READ, null);
            $closeStep = 0;
            $child1Pid = 0;
            $grandChildRc = -1;
            $rcM2 = -1;
            $Wrap24::$OnClose = static function () use ($Loop, $New, $Counter, &$closeStep, &$child1Pid, &$grandChildRc): void {
               if ($child1Pid === 0) {
                  return;
               }
               $closeStep++;
               if ($closeStep === 1) {
                  $Loop->add($New[0], Poll::EVENT_READ, $Counter);
                  $p2 = pcntl_fork();
                  if ($p2 > 0) {
                     pcntl_waitpid($p2, $st2);
                     $grandChildRc = pcntl_wifexited($st2) ? pcntl_wexitstatus($st2) : -1;
                  }
               }
               else if (getmypid() !== $child1Pid) {
                  $KernelGc = (fn () => $this->Kernel)->call($Loop);
                  $wasClosed = $KernelGc->open === false;
                  fclose($New[0]);
                  exit($wasClosed ? 0 : 1);
               }
            };
            // Delete inside loop() and fork immediately so Kernel::$Watchers holds the last reference to BOTH $W1 and $W2 in Child 1
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$W1, &$W2, $New, $Counter, $serve, &$closeStep, &$child1Pid, &$grandChildRc, &$rcM2): void {
               if ($W1 !== null) { $Loop->del($W1, Poll::EVENT_READ); $W1 = null; }
               if ($W2 !== null) { $Loop->del($W2, Poll::EVENT_READ); $W2 = null; }
               $p1 = pcntl_fork();
               if ($p1 === 0) {
                  $child1Pid = getmypid();
                  $KernelCh = (fn () => $this->Kernel)->call($Loop);
                  $KernelCh->guard();
                  if (getmypid() !== $child1Pid) {
                     exit(2);
                  }
                  $Loop->loop = false;

                  return;
               }
               if ($p1 > 0) {
                  pcntl_waitpid($p1, $st1);
                  $rcM2 = pcntl_wifexited($st1) ? pcntl_wexitstatus($st1) : -1;
                  $Loop->loop = false;
               }
            });
            $Loop->loop();
            if ($child1Pid !== 0 && getmypid() === $child1Pid) {
               fwrite($New[1], 'mom');
               $serve($Loop, $Counter, 3);
               exit($closeStep === 2 && $grandChildRc === 0 && $Counter->bytes === 3 ? 0 : 1);
            }
            $Wrap24::$OnClose = null;
            $Loop->destroy();
            fclose($New[0]); fclose($New[1]); fclose($In1[0]); fclose($In1[1]); fclose($In2[0]); fclose($In2[1]);
            $results['r24_m2_abandon_drain_guard'] = $rcM2 === 0;
         }
         finally {
            $Wrap24::$Inner = null;
            $Wrap24::$OnClose = null;
            @stream_wrapper_unregister($scheme24);
         }

         return $results;
      });
      $r24Observed = json_encode($R24Fork);

      yield assert(
         assertion: $R24Fork['end'] === 'done'
            && $R24Fork['report'] === [
               'r24_h4_post_wait_ready_gc' => true,
               'r24_h7_check_inactive_destroy' => true,
               'r24_h8_await_sync_abandoned_ready' => true,
               'r24_h9_drive_unseated_raw' => true,
               'r24_m2_abandon_drain_guard' => true,
            ],
         description: "Round 24 fork-safety & lifecycle regressions (R24-H4, H7, H8, H9, M2) hold — observed: {$r24Observed}"
      );

      // @ Round 25 fork-safety & GC-lease regressions (R25-H1, H4, H10, H11, H12, H13, H14, M8):
      $R25Fork = $isolate(static function () use ($Connections): array {
         $results = [];
         $pair = static function (): array {
            $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($P === false) {
               throw new RuntimeException('Could not create socket pair.');
            }

            return $P;
         };
         $counter = static function (): object {
            return new class {
               public int $bytes = 0;
               public function reading (mixed $Socket): void
               {
                  $this->bytes += strlen((string) @fread($Socket, 64));
               }
            };
         };
         $serve = static function (Poll $Loop, object $Counter, int $want): void {
            $Loop->loop = true;
            $Loop->repeat(0.005, static function () use ($Loop, $Counter, $want): void {
               if ($Counter->bytes >= $want) {
                  $Loop->loop = false;
               }
            });
            $Loop->defer(microtime(true) + 1.0, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
         };
         $armGcFork = static function (int $parentPid, int &$childRc, int $delta): void {
            gc_collect_cycles();
            $A = new class($parentPid, $childRc) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $B = new stdClass;
            $A->other = $B;
            $B->other = $A;
            unset($A, $B);
            $thresh = gc_status()['threshold'];
            while (gc_status()['roots'] < $thresh - $delta) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
         };

         // 11a) R25-H1 / R26-H4: Kernel::flush() GC lease (sync + async) & Poll::loop() post-flush() guard
         $scheme25 = 'r25wrap' . getmypid();
         $Wrap25 = new class {
            /** @var array<string,resource> */
            public static array $Inners = [];
            /** @var array<string,Closure> */
            public static array $OnCloses = [];
            /** @var null|resource */
            public mixed $context = null;
            private string $key = '';
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { $this->key = $p; return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed { return self::$Inners[$this->key] ?? false; }
            public function stream_close (): void
            {
               if (isset(self::$OnCloses[$this->key])) {
                  (self::$OnCloses[$this->key])();
               }
            }
         };
         stream_wrapper_register($scheme25, $Wrap25::class);
         try {
            $h1LeaseOk = true;
            // (i) gc_disable() on entry -> W1::stream_close() enables GC, modifies D1[0], opens/adds/deletes W2 (absent from flush()'s entry $reads),
            // and arms GC fork across [6, 7, 8, 9] (both sync and async paths): covers R25-H1 GC re-sampling (W2::stream_close) AND R26-H4 Poll::loop() post-flush() guard
            $prevAsync11a = pcntl_async_signals();
            try {
               foreach ([false, true] as $useAsync) {
                  pcntl_async_signals($useAsync);
                  $fired11a = 0;
                  foreach ([6, 7, 8, 9] as $deltaL) {
                     $Loop = new Poll($Connections);
                     $S1 = $pair();
                     $D1 = $pair();
                     $WIn1 = $pair();
                     $WIn2 = $pair();
                     $Counter = $counter();
                     $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
                     $Loop->add($D1[0], Poll::EVENT_READ, null);
                     $k1 = "{$scheme25}://lease1_" . ($useAsync ? 'a' : 's') . "_{$deltaL}";
                     $k2 = "{$scheme25}://lease2_" . ($useAsync ? 'a' : 's') . "_{$deltaL}";
                     $Wrap25::$Inners[$k1] = $WIn1[0];
                     $Wrap25::$Inners[$k2] = $WIn2[0];
                     $W1 = fopen($k1, 'r+');
                     if ($W1 === false) {
                        throw new RuntimeException('Could not open R25-H1 wrapper.');
                     }
                     $Loop->add($W1, Poll::EVENT_READ, null);
                     $parentPid = getmypid();
                     $childRcL = -1;
                     $Wrap25::$OnCloses[$k2] = static function () use ($Loop, $S1, $parentPid): void {
                        if (getmypid() !== $parentPid) {
                           $KCh = (fn () => $this->Kernel)->call($Loop);
                           $bad = $KCh->open && $KCh->pid === $parentPid;
                           fclose($S1[0]);
                           exit($bad ? 3 : 0);
                        }
                     };
                     $Wrap25::$OnCloses[$k1] = static function () use ($Loop, $D1, $S1, $k2, $armGcFork, $parentPid, &$childRcL, $deltaL): void {
                        if (getmypid() !== $parentPid) { return; }
                        gc_enable();
                        $Loop->add($D1[0], Poll::EVENT_WRITE, null);
                        $W2 = fopen($k2, 'r+');
                        if ($W2 !== false) {
                           $Loop->add($W2, Poll::EVENT_READ, null);
                           $Loop->del($W2, Poll::EVENT_READ);
                           $W2 = null;
                        }
                        $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, $S1, $parentPid): void {
                           if (getmypid() !== $parentPid) {
                              $KCh = (fn () => $this->Kernel)->call($Loop);
                              $bad = $KCh->open && $KCh->pid === $parentPid;
                              fclose($S1[0]);
                              exit($bad ? 2 : 0);
                           }
                           $Loop->loop = false;
                        });
                        $armGcFork($parentPid, $childRcL, $deltaL);
                     };
                     $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$W1): void {
                        gc_disable();
                        if ($W1 !== null) {
                           $Loop->del($W1, Poll::EVENT_READ);
                           $W1 = null;
                        }
                     });
                     $stopH1Lease = $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
                     try {
                        $Loop->loop();
                     }
                     finally {
                        gc_enable();
                     }
                     if (getmypid() !== $parentPid) {
                        $KCh = (fn () => $this->Kernel)->call($Loop);
                        $bad = $KCh->open && $KCh->pid === $parentPid;
                        fclose($S1[0]);
                        exit($bad ? 4 : 0);
                     }
                     $Loop->cancel($stopH1Lease);
                     if ($childRcL !== -1) {
                        $fired11a++;
                     }
                     $rcBeforeDisarm = $childRcL;
                     unset($Wrap25::$OnCloses[$k1], $Wrap25::$OnCloses[$k2], $Wrap25::$Inners[$k1], $Wrap25::$Inners[$k2]);
                     gc_collect_cycles();
                     if (getmypid() !== $parentPid) {
                        exit(0);
                     }
                     fwrite($S1[1], 'mom');
                     $serve($Loop, $Counter, 3);
                     if ($Counter->bytes !== 3 || ($rcBeforeDisarm !== 0 && $rcBeforeDisarm !== -1)) {
                        $h1LeaseOk = false;
                     }
                     $Loop->destroy();
                     fclose($S1[0]); fclose($S1[1]); fclose($D1[0]); fclose($D1[1]);
                     fclose($WIn1[0]); fclose($WIn1[1]); fclose($WIn2[0]); fclose($WIn2[1]);
                  }
                  if ($fired11a === 0) {
                     $h1LeaseOk = false;
                  }
               }
            }
            finally {
               pcntl_async_signals($prevAsync11a);
            }
            // (ii) gc_enable() on entry -> stream_close() intentionally calls gc_disable() -> must stay disabled after flush()
            $Loop = new Poll($Connections);
            $WIn = $pair();
            $kPres = "{$scheme25}://gcpreserve";
            $Wrap25::$Inners[$kPres] = $WIn[0];
            $W2 = fopen($kPres, 'r+');
            if ($W2 === false) {
               throw new RuntimeException('Could not open R25-H1 preserve wrapper.');
            }
            $Loop->add($W2, Poll::EVENT_READ, null);
            $closeRan = false;
            $Wrap25::$OnCloses[$kPres] = static function () use (&$closeRan): void {
               $closeRan = true;
               gc_disable();
            };
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$W2): void {
               if ($W2 !== null) {
                  $Loop->del($W2, Poll::EVENT_READ);
                  $W2 = null;
               }
            });
            $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void { $Loop->loop = false; });
            try {
               $Loop->loop();
               $preservedOff = $closeRan && gc_enabled() === false;
            }
            finally {
               gc_enable();
            }
            if ($preservedOff === false) {
               $h1LeaseOk = false;
            }
            unset($Wrap25::$OnCloses[$kPres], $Wrap25::$Inners[$kPres]);
            $Loop->destroy();
            fclose($WIn[0]); fclose($WIn[1]);
            $results['r25_h1_flush_gc_lease'] = $h1LeaseOk;
         }
         finally {
            $Wrap25::$Inners = [];
            $Wrap25::$OnCloses = [];
            @stream_wrapper_unregister($scheme25);
         }

         // 11b) R25-H4: Kernel::check() inactive watcher unset() throwing GC fork must abandon parent epoll fd in child
         $Loop = new Poll($Connections);
         $P1 = $pair();
         $S1 = $pair();
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $Loop->add($P1[0], Poll::EVENT_READ, null);
         fclose($P1[0]);
         $parentPid = getmypid();
         $childRcH4 = -1;
         gc_collect_cycles();
         $C1 = new class($parentPid, $childRcH4) {
            public mixed $other = null;
            private int $parentPid;
            private int $childRc;
            public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
            public function __destruct ()
            {
               if (getmypid() !== $this->parentPid) { return; }
               $p = pcntl_fork();
               if ($p === 0) {
                  throw new RuntimeException('check-inactive-child-throw');
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
            }
         };
         $C2 = new stdClass;
         $C1->other = $C2;
         $C2->other = $C1;
         unset($C1, $C2);
         $t4 = gc_status()['threshold'];
         while (gc_status()['roots'] < $t4 - 1) {
            $O = new stdClass;
            $O->self = $O;
            $O = null;
         }
         $caughtChild = false;
         try {
            $Loop->add($P1[0], Poll::EVENT_WRITE, null);
         }
         catch (Throwable) {
            $caughtChild = true;
         }
         if (getmypid() !== $parentPid) {
            $KCh = (fn () => $this->Kernel)->call($Loop);
            $ok = $caughtChild && $KCh->open === false;
            fclose($S1[0]);
            exit($ok ? 0 : 1);
         }
         fwrite($S1[1], 'mom');
         $serve($Loop, $Counter, 3);
         $results['r25_h4_check_throw_guard'] = $childRcH4 === 0 && $Counter->bytes === 3;
         $Loop->destroy();
         fclose($P1[1]); fclose($S1[0]); fclose($S1[1]);

         // 11c) R25-H10 & R25-H13: (a) direct Fibers::dispatch() terminating Fiber probe (drops refcount 1->0 at dispatch()'s $Fiber=null,
         // detecting reverting R25-H10 independently of Poll::loop()) + GC sweep, and (b) in-loop probe with sibling ready socket across [2..8]
         $h10Ok = true;
         $Loop = new Poll($Connections);
         $W1 = $pair();
         $S1 = $pair();
         stream_set_blocking($W1[0], false);
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $childRcTerm = -1;
         $FDTerm = new Fiber(static function () use ($W1, $parentPid, &$childRcTerm): object {
            Fiber::suspend($W1[0]);

            return new class($parentPid, $childRcTerm) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $Loop->schedule($FDTerm, $FDTerm->start());
         $FDTerm = null;
         $wid = (int) $W1[0];
         (function () use ($wid): void {
            $this->Fibers->dispatch(
               $wid,
               Poll::SCHEDULE_READ,
               $this->reads,
               $this->writes,
               $this->connecting,
               $this->reading,
               $this->writing,
               0,
               true,
            );
         })->call($Loop);
         if (getmypid() !== $parentPid) {
            $KCh = (fn () => $this->Kernel)->call($Loop);
            $bad = $KCh->open && $KCh->pid === $parentPid;
            fclose($S1[0]);
            exit($bad ? 2 : 0);
         }
         fwrite($S1[1], 'mom');
         $serve($Loop, $Counter, 3);
         if ($Counter->bytes !== 3 || $childRcTerm !== 0) {
            $h10Ok = false;
         }
         $Loop->destroy();
         fclose($W1[0]); fclose($W1[1]); fclose($S1[0]); fclose($S1[1]);

         $fired11cb = 0;
         foreach ([2, 3, 4, 5, 6, 7, 8] as $deltaD) {
            $Loop = new Poll($Connections);
            $W1 = $pair();
            $Sib = $pair();
            $S1 = $pair();
            stream_set_blocking($W1[0], false);
            stream_set_blocking($Sib[0], false);
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcD = -1;
            $SibPkg = new class($Loop, $S1, $parentPid) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
               public function reading (mixed $Socket): void
               {
                  @fread($Socket, 16);
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     fclose($this->S1[0]);
                     exit($bad ? 3 : 0);
                  }
               }
            };
            $Loop->add($Sib[0], Poll::EVENT_READ, $SibPkg);
            $FD1 = new Fiber(static function () use ($Loop, $W1, $S1, $armGcFork, $parentPid, &$childRcD, $deltaD): void {
               Fiber::suspend($W1[0]);
               @fread($W1[0], 16);
               $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, $S1, $parentPid): void {
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($S1[0]);
                     exit($bad ? 2 : 0);
                  }
                  $Loop->loop = false;
               });
               $armGcFork($parentPid, $childRcD, $deltaD);
               Fiber::suspend();
            });
            $Loop->schedule($FD1, $FD1->start());
            fwrite($W1[1], 'w');
            fwrite($Sib[1], 's');
            $stopD11 = $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($S1[0]);
               exit(0);
            }
            $Loop->cancel($stopD11);
            if ($childRcD !== -1) {
               $fired11cb++;
            }
            $rcBeforeDisarm = $childRcD;
            gc_collect_cycles();
            if (getmypid() !== $parentPid) {
               exit(0);
            }
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcBeforeDisarm !== 0 && $rcBeforeDisarm !== -1)) {
               $h10Ok = false;
            }
            $Loop->destroy();
            unset($FD1, $SibPkg);
            fclose($W1[0]); fclose($W1[1]); fclose($Sib[0]); fclose($Sib[1]); fclose($S1[0]); fclose($S1[1]);
         }
         $results['r25_h10_h13_dispatch_read_gc'] = $h10Ok && $fired11cb > 0;

         // 11d) R25-H11 & R28-L1: direct Kernel::drop() gc_disable() + stream_close() finally guard + Poll::del() probe
         $dropOk = true;
         $dropFiredDir = 0;
         $dropFiredDel = 0;
         foreach ([1, 2, 3] as $deltaDrop) {
            // Direct Kernel::drop() GC-suppression probe (asserts GC does NOT fire inside Kernel::drop() before finally)
            $Loop = new Poll($Connections);
            $P1 = $pair();
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($P1[0], Poll::EVENT_READ, null);
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcDropDir = -1;
            $inDropDir = false;
            gc_collect_cycles();
            $ADir = new class($parentPid, $childRcDropDir, $inDropDir) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inDrop;
               public function __construct (int $parentPid, int &$childRc, bool &$inDrop) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inDrop = &$inDrop; }
               public function __destruct ()
               {
                  if ($this->inDrop === false || getmypid() !== $this->parentPid) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     if (str_starts_with($frame['class'] ?? '', 'Bootgly\\WPI\\Events\\Poll\\')) {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BDir = new stdClass;
            $ADir->other = $BDir;
            $BDir->other = $ADir;
            unset($ADir, $BDir);
            $tDrop = gc_status()['threshold'];
            while (gc_status()['roots'] < $tDrop - $deltaDrop) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $pidDrop = (int) $P1[0];
            $inDropDir = true;
            (function () use ($pidDrop): void {
               unset($this->reads[$pidDrop]);
               $this->Kernel->drop($pidDrop, $this->reads, $this->writes);
            })->call($Loop);
            $inDropDir = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $ok = $KCh->open === false;
               fclose($S1[0]);
               exit($ok ? 0 : 1);
            }
            if ($childRcDropDir !== -1) {
               $dropFiredDir++;
            }
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3) {
               $dropOk = false;
            }
            $Loop->destroy();
            fclose($P1[0]); fclose($P1[1]); fclose($S1[0]); fclose($S1[1]);

            // Poll::del() probe (outside loop: GC fires on Kernel::drop() / $Old teardown inside Poll::del() try/finally)
            $Loop = new Poll($Connections);
            $P1 = $pair();
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($P1[0], Poll::EVENT_READ, new stdClass);
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcDrop = -1;
            gc_collect_cycles();
            $ADrop = new class($parentPid, $childRcDrop) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     $cls = $frame['class'] ?? '';
                     if ($cls === Poll::class || str_starts_with($cls, 'Bootgly\\WPI\\Events\\Poll\\')) {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) {
                     return;
                  }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BDrop = new stdClass;
            $ADrop->other = $BDrop;
            $BDrop->other = $ADrop;
            unset($ADrop, $BDrop);
            $tDrop = gc_status()['threshold'];
            while (gc_status()['roots'] < $tDrop - $deltaDrop) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $Loop->del($P1[0], Poll::EVENT_READ);
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $ok = $KCh->open === false;
               fclose($S1[0]);
               exit($ok ? 0 : 1);
            }
            if ($childRcDrop !== -1) {
               $dropFiredDel++;
            }
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3) {
               $dropOk = false;
            }
            $Loop->destroy();
            fclose($P1[0]); fclose($P1[1]); fclose($S1[0]); fclose($S1[1]);
         }
         // Direct Kernel::drop() finally post-$Watcher=null guard probe via stream_close() fork (independent of gc_disable())
         $Loop = new Poll($Connections);
         $Inner11d = $pair();
         $S1 = $pair();
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $scheme11d = 'r28drop' . $parentPid;
         $Wrap11d = new class {
            public mixed $context = null;
            public static mixed $Inner = null;
            public static int $parentPid = 0;
            public static int $childRc = -1;
            public static bool $armed = false;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            public function stream_cast (int $castAs): mixed { return self::$Inner; }
            public function stream_close (): void
            {
               if (self::$armed === false || getmypid() !== self::$parentPid) { return; }
               $p = pcntl_fork();
               if ($p === 0) { return; }
               if ($p > 0) { pcntl_waitpid($p, $st); self::$childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
            }
         };
         $Wrap11d::$Inner = $Inner11d[0];
         $Wrap11d::$parentPid = $parentPid;
         $Wrap11d::$childRc = -1;
         $Wrap11d::$armed = false;
         stream_wrapper_register($scheme11d, $Wrap11d::class);
         try {
            $W11d = fopen($scheme11d . '://w', 'r+');
            $w11dId = (int) $W11d;
            $Loop->add($W11d, Poll::EVENT_READ, null);
            unset($W11d);
            $Wrap11d::$armed = true;
            (function () use ($w11dId): void {
               unset($this->reads[$w11dId]);
               $this->Kernel->drop($w11dId, $this->reads, $this->writes);
            })->call($Loop);
            $Wrap11d::$armed = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $ok = $KCh->open === false;
               fclose($S1[0]);
               exit($ok ? 0 : 1);
            }
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Wrap11d::$childRc !== 0 || $Counter->bytes !== 3) {
               $dropOk = false;
            }
         }
         finally {
            $Wrap11d::$armed = false;
            $Wrap11d::$Inner = null;
            $Loop->destroy();
            @stream_wrapper_unregister($scheme11d);
            fclose($Inner11d[0]); fclose($Inner11d[1]); fclose($S1[0]); fclose($S1[1]);
         }
         $results['r25_h11_drop_gc_guard'] = $dropOk && $dropFiredDir === 0 && $dropFiredDel === 0;

         // 11e) R25-H12: direct Fibers::reap() call must not leave an unguarded GC fork on return (kills restoring $OnGuard in reap())
         $reapR12Ok = true;
         foreach ([1, 2, 3] as $deltaR12) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcR12 = -1;
            $FR12 = new Fiber(static function () use ($parentPid, &$childRcR12, $deltaR12): void {
               try {
                  Fiber::suspend();
               }
               finally {
                  gc_collect_cycles();
                  $A = new class($parentPid, $childRcR12) {
                     public mixed $other = null;
                     private int $parentPid;
                     private int $childRc;
                     public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
                     public function __destruct ()
                     {
                        if (getmypid() !== $this->parentPid) { return; }
                        $p = pcntl_fork();
                        if ($p === 0) { return; }
                        if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                     }
                  };
                  $B = new stdClass;
                  $A->other = $B;
                  $B->other = $A;
                  unset($A, $B);
                  $t = gc_status()['threshold'];
                  while (gc_status()['roots'] < $t - $deltaR12) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
               }
            });
            $FR12->start();
            $Loop->schedule($FR12, Poll::DETACH);
            unset($FR12);
            (fn () => $this->Fibers)->call($Loop)->reap();
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = $KCh->open && $KCh->pid === $parentPid;
               fclose($S1[0]);
               exit($bad ? 2 : 0);
            }
            // Disarm any uncollected GC bomb in parent before next iteration
            gc_collect_cycles();
            if (getmypid() !== $parentPid) {
               exit(0);
            }
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($childRcR12 !== 0 && $childRcR12 !== -1)) {
               $reapR12Ok = false;
            }
            $Loop->destroy();
            fclose($S1[0]); fclose($S1[1]);
         }
         $results['r25_h12_reap_return_gc'] = $reapR12Ok;

         // 11f) R25-H14: Fibers::reject() new RuntimeException() GC fork must guard before $Fiber->throw()
         $h14Ok = true;
         foreach ([5, 6, 7] as $deltaRej) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $Closed = $pair();
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcRej = -1;
            $BadRead = Readiness::read($Closed[0]);
            fclose($Closed[0]);
            $FRej = new Fiber(static function () use ($Loop, $S1, $BadRead, $armGcFork, $parentPid, &$childRcRej, $deltaRej): void {
               Fiber::suspend();
               try {
                  $armGcFork($parentPid, $childRcRej, $deltaRej);
                  Fiber::suspend($BadRead);
               }
               catch (Throwable) {
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($S1[0]);
                     exit($bad ? 2 : 0);
                  }
               }
            });
            $Loop->schedule($FRej, $FRej->start());
            $stopRej = $Loop->defer(microtime(true) + 0.03, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               fclose($S1[0]);
               exit(0);
            }
            $Loop->cancel($stopRej);
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || $childRcRej !== 0) {
               $h14Ok = false;
            }
            $Loop->destroy();
            unset($FRej, $BadRead);
            fclose($S1[0]); fclose($S1[1]); fclose($Closed[1]);
         }
         $results['r25_h14_reject_gc_guard'] = $h14Ok;

         // 11g) R25-M8: pass-2 $Timeout must not drop prior Duration after getmypid() check (swept across [4, 5, 6])
         $m8Ok = true;
         $firedM8 = 0;
         foreach ([4, 5, 6] as $deltaM8) {
            $Loop = new Poll($Connections);
            $P1 = $pair();
            $Loop->add($P1[0], Poll::EVENT_READ, null);
            $parentPid = getmypid();
            $childRcM8 = -1;
            $tM8 = 0.0;
            $inM8Loop = false;
            $Loop->defer(microtime(true) + 0.01, static function () use ($Loop, $parentPid, &$childRcM8, &$tM8, &$inM8Loop, $deltaM8): void {
               gc_collect_cycles();
               $A = new class($Loop, $parentPid, $childRcM8, $tM8, $inM8Loop) {
                  public mixed $other = null;
                  private Poll $Loop;
                  private int $parentPid;
                  private int $childRc;
                  private float $tFork;
                  private bool $inLoop;
                  public function __construct (Poll $Loop, int $parentPid, int &$childRc, float &$tFork, bool &$inLoop) { $this->Loop = $Loop; $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->tFork = &$tFork; $this->inLoop = &$inLoop; }
                  public function __destruct ()
                  {
                     if ($this->inLoop === false || getmypid() !== $this->parentPid) { return; }
                     $p = pcntl_fork();
                     if ($p === 0) { $this->tFork = microtime(true); $this->Loop->loop = false; return; }
                     if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                  }
               };
               $B = new stdClass;
               $A->other = $B;
               $B->other = $A;
               unset($A, $B);
               $t = gc_status()['threshold'];
               while (gc_status()['roots'] < $t - $deltaM8) {
                  $O = new stdClass;
                  $O->self = $O;
                  $O = null;
               }
            });
            $Loop->defer(microtime(true) + 0.35, static function () use ($Loop): void { $Loop->loop = false; });
            $inM8Loop = true;
            $Loop->loop();
            $inM8Loop = false;
            if (getmypid() !== $parentPid) {
               $elapsedMs = (microtime(true) - $tM8) * 1000.0;
               exit($elapsedMs < 150.0 ? 0 : 1);
            }
            if ($childRcM8 !== -1) {
               $firedM8++;
            }
            if ($childRcM8 !== 0 && $childRcM8 !== -1) {
               $m8Ok = false;
            }
            gc_collect_cycles();
            $Loop->destroy();
            fclose($P1[0]); fclose($P1[1]);
         }
         $results['r25_m8_timeout_drop'] = $m8Ok && $firedM8 > 0;

         // 12a) R26-H2, R26-H3 & R27-H3: direct Kernel::check() active-watcher isActive() GC fork (independent of Poll::admit()),
         // Poll::add() GC fork (d=1..3), non-fork GC del() on both add() & else-branch mark(), and admit() 8-pass fail-closed
         $r26CheckOk = true;
         $firedChk = 0;
         // Direct Kernel::check() probe (detects removing Kernel::check() isActive() gc_disable())
         $Loop = new Poll($Connections);
         $Q1 = $pair();
         $Q2 = $pair();
         $Counter = $counter();
         $Loop->add($Q1[0], Poll::EVENT_READ, null);
         $Loop->add($Q2[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $childRcKChk = -1;
         $inKChk = false;
         gc_collect_cycles();
         $AK = new class($parentPid, $childRcKChk, $inKChk) {
            public mixed $other = null;
            private int $parentPid;
            private int $childRc;
            private bool $inChk;
            public function __construct (int $parentPid, int &$childRc, bool &$inChk) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inChk = &$inChk; }
            public function __destruct ()
            {
               if ($this->inChk === false || getmypid() !== $this->parentPid) { return; }
               $inside = false;
               foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                  if (str_starts_with($frame['class'] ?? '', 'Bootgly\\WPI\\Events\\Poll\\')) {
                     $inside = true;
                     break;
                  }
               }
               if ($inside === false) { return; }
               $p = pcntl_fork();
               if ($p === 0) { return; }
               if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
            }
         };
         $BK = new stdClass;
         $AK->other = $BK;
         $BK->other = $AK;
         unset($AK, $BK);
         $t = gc_status()['threshold'];
         while (gc_status()['roots'] < $t - 1) {
            $O = new stdClass;
            $O->self = $O;
            $O = null;
         }
         $inKChk = true;
         $kOk = (function () use ($Q1): bool {
            return $this->Kernel->check($Q1[0], Poll::EVENT_WRITE, $this->reads, $this->writes, $this->generation);
         })->call($Loop);
         $inKChk = false;
         if (getmypid() !== $parentPid) {
            $KCh = (fn () => $this->Kernel)->call($Loop);
            $bad = ($KCh->open && $KCh->pid === $parentPid) || $kOk;
            fclose($Q2[0]);
            exit($bad ? 42 : 0);
         }
         if ($childRcKChk !== -1 && $childRcKChk !== 0) {
            $r26CheckOk = false;
         }
         gc_collect_cycles();
         fwrite($Q2[1], 'mom');
         $serve($Loop, $Counter, 3);
         if ($Counter->bytes !== 3) {
            $r26CheckOk = false;
         }
         $Loop->destroy();
         fclose($Q1[0]); fclose($Q1[1]); fclose($Q2[0]); fclose($Q2[1]);

         foreach ([1, 2, 3] as $deltaChk) {
            $Loop = new Poll($Connections);
            $Q1 = $pair();
            $Q2 = $pair();
            $Counter = $counter();
            $Loop->add($Q1[0], Poll::EVENT_READ, null);
            $Loop->add($Q2[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcChk = -1;
            $inAddChk = false;
            gc_collect_cycles();
            $A = new class($parentPid, $childRcChk, $inAddChk) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inAdd;
               public function __construct (int $parentPid, int &$childRc, bool &$inAdd) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inAdd = &$inAdd; }
               public function __destruct ()
               {
                  if ($this->inAdd === false || getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $B = new stdClass;
            $A->other = $B;
            $B->other = $A;
            unset($A, $B);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaChk) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inAddChk = true;
            $added = $Loop->add($Q1[0], Poll::EVENT_WRITE, null);
            $inAddChk = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = ($KCh->open && $KCh->pid === $parentPid) || $added;
               fclose($Q2[0]);
               exit($bad ? 42 : 0);
            }
            if ($childRcChk !== -1) {
               $firedChk++;
            }
            $rcChk = $childRcChk;
            gc_collect_cycles();
            fwrite($Q2[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcChk !== 0 && $rcChk !== -1)) {
               $r26CheckOk = false;
            }
            $Loop->destroy();
            fclose($Q1[0]); fclose($Q1[1]); fclose($Q2[0]); fclose($Q2[1]);
         }
         if ($firedChk === 0) {
            $r26CheckOk = false;
         }
         // Non-fork silent dropped watch: GC destructor calling del(EVENT_READ) during add(EVENT_WRITE) AND during add(EVENT_READ) else-branch mark() (R27-H3)
         $Loop = new Poll($Connections);
         $Q1 = $pair();
         $Loop->add($Q1[0], Poll::EVENT_READ, null);
         $wrote = false;
         $WritePkg = new class($Loop, $wrote) {
            private Poll $Loop;
            private bool $wrote;
            public function __construct (Poll $Loop, bool &$wrote) { $this->Loop = $Loop; $this->wrote = &$wrote; }
            public function writing (mixed $Socket): void { $this->wrote = true; $this->Loop->loop = false; }
         };
         gc_collect_cycles();
         $A = new class($Loop, $Q1) {
            public mixed $other = null;
            private Poll $Loop;
            /** @var array{0:resource,1:resource} */
            private array $Q1;
            /** @param array{0:resource,1:resource} $Q1 */
            public function __construct (Poll $Loop, array $Q1) { $this->Loop = $Loop; $this->Q1 = $Q1; }
            public function __destruct () { $this->Loop->del($this->Q1[0], Poll::EVENT_READ); }
         };
         $B = new stdClass;
         $A->other = $B;
         $B->other = $A;
         unset($A, $B);
         $t = gc_status()['threshold'];
         while (gc_status()['roots'] < $t - 1) {
            $O = new stdClass;
            $O->self = $O;
            $O = null;
         }
         $okW = $Loop->add($Q1[0], Poll::EVENT_WRITE, $WritePkg);
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         if ($okW !== true || $wrote !== true) {
            $r26CheckOk = false;
         }
         $Loop->destroy();
         fclose($Q1[0]); fclose($Q1[1]);

         // R27-H3 & R28-M5: Poll::add() else-branch suppresses GC across mark() + map update so del() cannot fire mid-add
         $Loop = new Poll($Connections);
         $Q1 = $pair();
         $Loop->add($Q1[0], Poll::EVENT_READ, null);
         $readMarkBytes = 0;
         $MarkPkg = new class($Loop, $readMarkBytes) {
            private Poll $Loop;
            private int $bytes;
            public function __construct (Poll $Loop, int &$bytes) { $this->Loop = $Loop; $this->bytes = &$bytes; }
            public function reading (mixed $Socket): void { $this->bytes += strlen((string) @fread($Socket, 16)); $this->Loop->loop = false; }
         };
         $inAddMark = false;
         $firedInAddMark = false;
         gc_collect_cycles();
         $AM = new class($Loop, $Q1, $inAddMark, $firedInAddMark) {
            public mixed $other = null;
            private Poll $Loop;
            /** @var array{0:resource,1:resource} */
            private array $Q1;
            private bool $inAdd;
            private bool $fired;
            /** @param array{0:resource,1:resource} $Q1 */
            public function __construct (Poll $Loop, array $Q1, bool &$inAdd, bool &$fired) { $this->Loop = $Loop; $this->Q1 = $Q1; $this->inAdd = &$inAdd; $this->fired = &$fired; }
            public function __destruct ()
            {
               if ($this->inAdd === false) { return; }
               $inside = false;
               foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                  $cls = $frame['class'] ?? '';
                  if ($cls === Poll::class || str_starts_with($cls, 'Bootgly\\WPI\\Events\\Poll\\')) {
                     $inside = true;
                     break;
                  }
               }
               if ($inside === false) { return; }
               $this->fired = true;
               $this->Loop->del($this->Q1[0], Poll::EVENT_READ);
            }
         };
         $BM = new stdClass;
         $AM->other = $BM;
         $BM->other = $AM;
         unset($AM, $BM);
         $t = gc_status()['threshold'];
         while (gc_status()['roots'] < $t - 1) {
            $O = new stdClass;
            $O->self = $O;
            $O = null;
         }
         $inAddMark = true;
         $okM = $Loop->add($Q1[0], Poll::EVENT_READ, $MarkPkg);
         $inAddMark = false;
         gc_collect_cycles();
         fwrite($Q1[1], 'hello');
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         if ($okM !== true || $firedInAddMark !== false || $readMarkBytes !== 5) {
            $r26CheckOk = false;
         }
         $Loop->destroy();
         fclose($Q1[0]); fclose($Q1[1]);

         // R27-H3, R28-M10 & R28-H1: Poll::admit() 8-pass exhaustion fails closed AND cleans orphan watcher
         // (both outside loop() via Kernel::drop() and inside loop() via Kernel::mark() + flush(), without deleting $W8 on cast 8)
         $Loop = new Poll($Connections);
         $Inner8 = $pair();
         $Dummy8 = $pair();
         $Loop->add($Dummy8[0], Poll::EVENT_READ, null);
         $scheme8 = 'r27admit' . getmypid();
         $Wrap8 = new class {
            public mixed $context = null;
            public static mixed $Inner = null;
            public static mixed $Wrap = null;
            public static mixed $Dummy = null;
            public static null|Poll $Loop = null;
            public static int $casts = 0;
            public static int $mutAfterCast8 = 0;
            public static bool $inInner = false;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            public function stream_cast (int $castAs): mixed
            {
               if (self::$inInner === false && self::$Loop !== null) {
                  self::$casts++;
                  $Loop = self::$Loop;
                  $Wrap = self::$Wrap;
                  $Dummy = self::$Dummy;
                  $cls = self::class;
                  $castNo = self::$casts;
                  gc_collect_cycles();
                  $A8 = new class($Loop, $Wrap, $Dummy, $cls, $castNo) {
                     public mixed $other = null;
                     private Poll $Loop;
                     private mixed $Wrap;
                     private mixed $Dummy;
                     private string $cls;
                     private int $castNo;
                     public function __construct (Poll $Loop, mixed $Wrap, mixed $Dummy, string $cls, int $castNo) { $this->Loop = $Loop; $this->Wrap = $Wrap; $this->Dummy = $Dummy; $this->cls = $cls; $this->castNo = $castNo; }
                     public function __destruct ()
                     {
                        ($this->cls)::$inInner = true;
                        if ($this->castNo < 8) {
                           $this->Loop->add($this->Wrap, Poll::EVENT_READ, null);
                           $this->Loop->del($this->Wrap, Poll::EVENT_READ);
                           $wId = (int) $this->Wrap;
                           (function () use ($wId): void {
                              if ($this->entered) {
                                 $this->Kernel->drop($wId, $this->reads, $this->writes);
                              }
                           })->call($this->Loop);
                        }
                        else {
                           // Cast 8: bump mutations on unrelated $Dummy so $W8's watcher stays active until Poll::admit() cleans it
                           $this->Loop->del($this->Dummy, Poll::EVENT_READ);
                           $this->Loop->add($this->Dummy, Poll::EVENT_READ, null);
                           ($this->cls)::$mutAfterCast8 = (fn () => $this->State->mutations)->call($this->Loop);
                        }
                        ($this->cls)::$inInner = false;
                     }
                  };
                  $B8 = new stdClass;
                  $A8->other = $B8;
                  $B8->other = $A8;
                  unset($A8, $B8);
                  $t8 = gc_status()['threshold'];
                  while (gc_status()['roots'] < $t8 - 3) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
               }

               return self::$Inner;
            }
         };
         stream_wrapper_register($scheme8, $Wrap8::class);
         $W8 = null;
         $W8In = null;
         $Inner8In = $pair();
         $Dummy8In = $pair();
         $LoopIn = new Poll($Connections);
         try {
            // (a) Outside loop(): Poll::admit() drops orphan watcher directly via Kernel::drop()
            $Wrap8::$Inner = $Inner8[0];
            $Wrap8::$Dummy = $Dummy8[0];
            $Wrap8::$Loop = $Loop;
            $Wrap8::$casts = 0;
            $Wrap8::$inInner = false;
            $W8 = fopen($scheme8 . '://w', 'r+');
            $Wrap8::$Wrap = $W8;
            $ok8 = $Loop->add($W8, Poll::EVENT_WRITE, null);
            $Wrap8::$Loop = null;
            $Wrap8::$Wrap = null;
            $Wrap8::$Dummy = null;
            $Wrap8::$Inner = null;
            gc_collect_cycles();
            $w8Id = (int) $W8;
            $orphanWatch8 = (fn () => isSet($this->Watchers[$w8Id]))->call((fn () => $this->Kernel)->call($Loop));
            if ($ok8 !== false || $Wrap8::$casts !== 8 || $orphanWatch8 !== false) {
               $r26CheckOk = false;
            }

            // (b) R28-H1 inside loop() ($entered === true): Poll::admit() marks orphan watcher dirty so flush() removes it (no CPU spin)
            $LoopIn->add($Dummy8In[0], Poll::EVENT_READ, null);
            $Wrap8::$Inner = $Inner8In[0];
            $Wrap8::$Dummy = $Dummy8In[0];
            $Wrap8::$Loop = $LoopIn;
            $Wrap8::$casts = 0;
            $Wrap8::$inInner = false;
            $W8In = fopen($scheme8 . '://win', 'r+');
            $Wrap8::$Wrap = $W8In;
            $w8InId = (int) $W8In;
            $ok8In = true;
            $dirty8In = false;
            $casts8In = 0;
            $mutBumped8In = false;
            $LoopIn->defer(microtime(true) - 0.1, static function () use ($LoopIn, $Wrap8, $W8In, $w8InId, &$ok8In, &$dirty8In, &$casts8In, &$mutBumped8In): void {
               $Wrap8::$mutAfterCast8 = 0;
               $ok8In = $LoopIn->add($W8In, Poll::EVENT_WRITE, null);
               $casts8In = $Wrap8::$casts;
               $mutAfter8In = (fn () => $this->State->mutations)->call($LoopIn);
               $mutBumped8In = $Wrap8::$mutAfterCast8 > 0 && $mutAfter8In > $Wrap8::$mutAfterCast8;
               $Wrap8::$Loop = null;
               $dirty8In = isSet((fn () => $this->Kernel)->call($LoopIn)->dirty[$w8InId]);
            });
            $LoopIn->defer(microtime(true) + 0.02, static function () use ($LoopIn): void {
               $LoopIn->loop = false;
            });
            $LoopIn->loop();
            $Wrap8::$Loop = null;
            $Wrap8::$Wrap = null;
            $Wrap8::$Dummy = null;
            $Wrap8::$Inner = null;
            gc_collect_cycles();
            $orphanAfterLoop = (fn () => isSet($this->Watchers[$w8InId]))->call((fn () => $this->Kernel)->call($LoopIn));
            if ($ok8In !== false || $casts8In !== 8 || $dirty8In !== true || $mutBumped8In !== true || $orphanAfterLoop !== false) {
               $r26CheckOk = false;
            }
         }
         finally {
            $Wrap8::$Loop = null;
            $Wrap8::$Wrap = null;
            $Wrap8::$Dummy = null;
            $Wrap8::$Inner = null;
            $Loop->destroy();
            $LoopIn->destroy();
            if (is_resource($W8)) {
               fclose($W8);
            }
            if (is_resource($W8In)) {
               fclose($W8In);
            }
            @stream_wrapper_unregister($scheme8);
            fclose($Inner8[0]); fclose($Inner8[1]); fclose($Dummy8[0]); fclose($Dummy8[1]);
            fclose($Inner8In[0]); fclose($Inner8In[1]); fclose($Dummy8In[0]); fclose($Dummy8In[1]);
         }
         $results['r26_h2_h3_check_isactive'] = $r26CheckOk;

         // 12b) R26-H5: Poll::loop() $read=[] AND $write=[] teardown after in-contract fork+renew ($Kernel->pid !== $wakeupPid) must drain via Guard::drain()
         $scheme26 = 'r26wrap' . getmypid();
         $Wrap26 = new class {
            /** @var array<string,resource> */
            public static array $Inners = [];
            /** @var array<string,Closure> */
            public static array $OnCloses = [];
            /** @var null|resource */
            public mixed $context = null;
            private string $key = '';
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { $this->key = $p; return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed { return self::$Inners[$this->key] ?? false; }
            public function stream_close (): void
            {
               if (isset(self::$OnCloses[$this->key])) {
                  (self::$OnCloses[$this->key])();
               }
            }
         };
         stream_wrapper_register($scheme26, $Wrap26::class);
         $r26ReadDrainOk = true;
         try {
            foreach ([false, true] as $writeLeg) {
               $Loop = new Poll($Connections);
               $In1 = $pair();
               $In2 = $pair();
               $S3 = $pair();
               $k1 = "{$scheme26}://s1_" . ($writeLeg ? 'w' : 'r');
               $k2 = "{$scheme26}://s2_" . ($writeLeg ? 'w' : 'r');
               $Wrap26::$Inners[$k1] = $In1[0];
               $Wrap26::$Inners[$k2] = $In2[0];
               $W1 = fopen($k1, 'r+');
               $W2 = fopen($k2, 'r+');
               if ($W1 === false || $W2 === false) {
                  throw new RuntimeException('Could not open R26-H5 wrappers.');
               }
               $parentPid = getmypid();
               $childPid = 0;
               $childExit = -1;
               $grandchildRc = -1;
               $Wrap26::$OnCloses[$k1] = static function () use (&$childPid, &$grandchildRc): void {
                  if ($childPid === 0 || getmypid() !== $childPid) {
                     return;
                  }
                  $g = pcntl_fork();
                  if ($g === 0) {
                     return;
                  }
                  if ($g > 0) {
                     pcntl_waitpid($g, $st);
                     $grandchildRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  }
               };
               $Wrap26::$OnCloses[$k2] = static function () use ($Loop, $S3, &$childPid): void {
                  if ($childPid !== 0 && getmypid() !== $childPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $childPid;
                     fclose($S3[0]);
                     exit($bad ? 44 : 0);
                  }
               };
               $evFlag = $writeLeg ? Poll::EVENT_WRITE : Poll::EVENT_READ;
               $Pkg1 = new class($Loop, $evFlag) {
                  private Poll $Loop;
                  private int $evFlag;
                  public function __construct (Poll $Loop, int $evFlag) { $this->Loop = $Loop; $this->evFlag = $evFlag; }
                  public function reading (mixed $Socket): void { $this->Loop->del($Socket, $this->evFlag); }
                  public function writing (mixed $Socket): void { $this->Loop->del($Socket, $this->evFlag); }
               };
               $Pkg2 = new class($Loop, $S3, $evFlag, $parentPid, $childPid, $childExit) {
                  private Poll $Loop;
                  /** @var array{0:resource,1:resource} */
                  private array $S3;
                  private int $evFlag;
                  private int $parentPid;
                  private int $childPid;
                  private int $childExit;
                  /** @param array{0:resource,1:resource} $S3 */
                  public function __construct (Poll $Loop, array $S3, int $evFlag, int $parentPid, int &$childPid, int &$childExit) { $this->Loop = $Loop; $this->S3 = $S3; $this->evFlag = $evFlag; $this->parentPid = $parentPid; $this->childPid = &$childPid; $this->childExit = &$childExit; }
                  public function reading (mixed $Socket): void { $this->handle($Socket); }
                  public function writing (mixed $Socket): void { $this->handle($Socket); }
                  private function handle (mixed $Socket): void
                  {
                     $this->Loop->del($Socket, $this->evFlag);
                     if (getmypid() !== $this->parentPid) { return; }
                     $p = pcntl_fork();
                     if ($p === 0) {
                        $this->childPid = (int) getmypid();
                        $this->Loop->add($this->S3[0], Poll::EVENT_READ, null);
                        $this->Loop->defer(microtime(true) - 1.0, function (): void { $this->Loop->loop = false; });

                        return;
                     }
                     if ($p > 0) {
                        pcntl_waitpid($p, $st);
                        $this->childExit = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                        $this->Loop->loop = false;
                     }
                  }
               };
               $Loop->add($W1, $evFlag, $Pkg1);
               $Loop->add($W2, $evFlag, $Pkg2);
               $W1 = null;
               $W2 = null;
               if ($writeLeg === false) {
                  fwrite($In1[1], 'a');
                  fwrite($In2[1], 'b');
               }
               $Loop->defer(microtime(true) + 0.1, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               if ($childPid !== 0 && getmypid() === $childPid) {
                  fwrite($S3[1], 'z');
                  $KCh = (fn () => $this->Kernel)->call($Loop);
                  $s3Ready = count($KCh->poll(Duration::fromMilliseconds(20)));
                  exit($grandchildRc === 0 && $s3Ready === 1 ? 0 : 99);
               }
               if (getmypid() !== $parentPid) {
                  exit(0);
               }
               if ($childExit !== 0) {
                  $r26ReadDrainOk = false;
               }
               $Loop->destroy();
               fclose($In1[0]); fclose($In1[1]); fclose($In2[0]); fclose($In2[1]); fclose($S3[0]); fclose($S3[1]);
            }
         }
         finally {
            $Wrap26::$Inners = [];
            $Wrap26::$OnCloses = [];
            @stream_wrapper_unregister($scheme26);
         }
         $results['r26_h5_bulk_read_drain_after_fork_renew'] = $r26ReadDrainOk;

         // 12c) R26-H6 & R27-H4: Fibers::step(), dispatch() (3 waiters + throwing retain() finally), and expire() finally multi-drop
         $r26MultiDropOk = true;
         // (i) step() finally
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $childRcS = -1;
         $F2 = new Fiber(static function () use ($parentPid, &$childRcS): object {
            try { Fiber::suspend(); } catch (RuntimeException) {}

            return new class($parentPid, $childRcS) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $F3 = new Fiber(static function () use ($Loop, $S1, $parentPid): object {
            try { Fiber::suspend(); } catch (RuntimeException) {}

            return new class($Loop, $S1, $parentPid) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     fclose($this->S1[0]);
                     exit($bad ? 46 : 0);
                  }
               }
            };
         });
         $F2->start();
         $F3->start();
         $F1 = new Fiber(static function () use ($Loop, &$F2, &$F3): void {
            Fiber::suspend();
            $Loop->interrupt($F2, new RuntimeException('go'));
            $Loop->interrupt($F3, new RuntimeException('go'));
            $F2 = null;
            $F3 = null;
            $Loop->loop = false;
         });
         $F1->start();
         $Loop->schedule($F1, null);
         $Loop->schedule($F2, null);
         $Loop->schedule($F3, null);
         $Loop->loop();
         if (getmypid() !== $parentPid) {
            exit(0);
         }
         fwrite($S1[1], 'mom');
         $serve($Loop, $Counter, 3);
         if ($childRcS !== 0 || $Counter->bytes !== 3) {
            $r26MultiDropOk = false;
         }
         $Loop->destroy();
         unset($F1, $F2, $F3);
         fclose($S1[0]); fclose($S1[1]);
         // (ii) multi-waiter dispatch() finally (R28-M8: $FM1 tests dispatch() $Generation unpack; $FM2 tests retain() post-$Fiber=null guard before $Token=null)
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $W1 = $pair();
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $childRcM1 = -1;
         $childRcM = -1;
         $makeTokChecker = static function (Poll $Loop, array $S1, int $parentPid, int $code, bool &$parentDropped): object {
            return new class($Loop, $S1, $parentPid, $code, $parentDropped) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               private int $code;
               private bool $parentDropped;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid, int $code, bool &$parentDropped) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; $this->code = $code; $this->parentDropped = &$parentDropped; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     if (is_resource($this->S1[0])) {
                        fclose($this->S1[0]);
                     }
                     exit($bad ? $this->code : 0);
                  }
                  $this->parentDropped = true;
               }
            };
         };
         $FM3 = new Fiber(static function () use ($Loop, $W1, $S1, $parentPid): object {
            try { Fiber::suspend($W1[0]); } catch (RuntimeException) {}

            return new class($Loop, $S1, $parentPid) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     if (is_resource($this->S1[0])) {
                        fclose($this->S1[0]);
                     }
                     exit($bad ? 47 : 0);
                  }
               }
            };
         });
         $FM2 = new Fiber(static function () use ($W1, $parentPid, &$childRcM): object {
            try { Fiber::suspend($W1[0]); } catch (RuntimeException) {}

            return new class($parentPid, $childRcM) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $FM1 = new Fiber(static function () use ($Loop, $W1, $parentPid, &$childRcM1, &$FM2, &$FM3): object {
            Fiber::suspend($W1[0]);
            $FM2?->resume();
            $FM3?->resume();
            $FM2 = null;
            $FM3 = null;
            $Loop->loop = false;

            return new class($parentPid, $childRcM1) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $chkM1Dropped = false;
         $chkM2Dropped = false;
         $TokM1 = Cancellation::open($FM1);
         $ChkM1 = $makeTokChecker($Loop, $S1, $parentPid, 46, $chkM1Dropped);
         $TokM1->observe(static function () use ($ChkM1): void { $_ = $ChkM1; });
         $Loop->bind($FM1, static function (): void {}, static function (): void {});
         $TokM2 = Cancellation::open($FM2);
         $ChkM2 = $makeTokChecker($Loop, $S1, $parentPid, 47, $chkM2Dropped);
         $TokM2->observe(static function () use ($ChkM2): void { $_ = $ChkM2; });
         $Loop->bind($FM2, static function (): void {}, static function (): void {});
         unset($TokM1, $ChkM1, $TokM2, $ChkM2);
         $Loop->schedule($FM1, $FM1->start());
         $Loop->schedule($FM2, $FM2->start());
         $Loop->schedule($FM3, $FM3->start());
         $FM1 = null;
         fwrite($W1[1], 'x');
         $Loop->loop();
         if (getmypid() !== $parentPid) {
            exit(0);
         }
         fwrite($S1[1], 'mom');
         $serve($Loop, $Counter, 3);
         // R30-L3: verify unsettled bound Cancellation tokens destructed synchronously on parent (without gc_collect_cycles())
         if ($childRcM1 !== 0 || $childRcM !== 0 || $Counter->bytes !== 3 || $chkM1Dropped !== true || $chkM2Dropped !== true) {
            $r26MultiDropOk = false;
         }
         $Loop->destroy();
         unset($FM1, $FM2, $FM3);
         fclose($S1[0]); fclose($S1[1]); fclose($W1[0]); fclose($W1[1]);
         // (iii) R27-H4: retain() outer finally throwing destructor must NOT abort rescue/draining remaining $Generations
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $W1 = $pair();
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $childRcR4 = -1;
         $F5R = new Fiber(static function () use ($Loop, $W1, $S1, $parentPid): object {
            try { Fiber::suspend($W1[0]); } catch (RuntimeException) {}

            return new class($Loop, $S1, $parentPid) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     fclose($this->S1[0]);
                     exit($bad ? 52 : 0);
                  }
               }
            };
         });
         $F4R = new Fiber(static function () use ($W1, $parentPid, &$childRcR4): object {
            try { Fiber::suspend($W1[0]); } catch (RuntimeException) {}

            return new class($parentPid, $childRcR4) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $F3R = new Fiber(static function () use ($W1): object {
            try { Fiber::suspend($W1[0]); } catch (RuntimeException) {}

            return new class { public function __destruct () { throw new RuntimeException('F3_RETAIN_FINALLY'); } };
         });
         $F2R = new Fiber(static function () use ($W1): object {
            try { Fiber::suspend($W1[0]); } catch (RuntimeException) {}

            return new class { public function __destruct () { throw new RuntimeException('F2_RETAIN_TRY'); } };
         });
         $F1R = new Fiber(static function () use ($Loop, $W1, &$F2R, &$F3R, &$F4R, &$F5R): void {
            Fiber::suspend($W1[0]);
            $F2R?->resume();
            $F3R?->resume();
            $F4R?->resume();
            $F5R?->resume();
            $F2R = null;
            $F3R = null;
            $F4R = null;
            $F5R = null;
            $Loop->loop = false;
         });
         $Loop->schedule($F1R, $F1R->start());
         $Loop->schedule($F2R, $F2R->start());
         $Loop->schedule($F3R, $F3R->start());
         $Loop->schedule($F4R, $F4R->start());
         $Loop->schedule($F5R, $F5R->start());
         $F1R = null;
         fwrite($W1[1], 'x');
         $caughtR4 = '';
         $prevIgnoreR4 = ini_get('zend.exception_ignore_args');
         ini_set('zend.exception_ignore_args', '0');
         try {
            $Loop->loop();
         }
         catch (Throwable $Throwable) {
            $caughtR4 = $Throwable->getMessage();
         }
         finally {
            ini_set('zend.exception_ignore_args', $prevIgnoreR4 === false ? '1' : $prevIgnoreR4);
         }
         if (getmypid() !== $parentPid) {
            exit(0);
         }
         fwrite($S1[1], 'mom');
         $s1IdR4 = (int) $S1[0];
         $s1ReadyR4 = false;
         foreach ((fn () => $this->Kernel)->call($Loop)->poll(Duration::fromMilliseconds(20)) as $ReadyR4) {
            if ($ReadyR4->getData() === $s1IdR4) {
               $s1ReadyR4 = true;
            }
         }
         if ($caughtR4 !== 'F2_RETAIN_TRY' || $childRcR4 !== 0 || $s1ReadyR4 !== true) {
            $r26MultiDropOk = false;
         }
         $Loop->destroy();
         fclose($S1[0]); fclose($S1[1]); fclose($W1[0]); fclose($W1[1]);
         // (iv) multi-waiter expire() finally (R28-M8: $FE1 tests expire() $Generation unpack; $FE2 tests retain() post-$Fiber=null guard before $Token=null)
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $W1 = $pair();
         $Counter = $counter();
         $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
         $parentPid = getmypid();
         $childRcE1 = -1;
         $childRcE = -1;
         $FE3 = new Fiber(static function () use ($Loop, $W1, $S1, $parentPid): object {
            try { Fiber::suspend(Readiness::read($W1[0], microtime(true) - 1.0)); } catch (RuntimeException) {}

            return new class($Loop, $S1, $parentPid) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     if (is_resource($this->S1[0])) {
                        fclose($this->S1[0]);
                     }
                     exit($bad ? 48 : 0);
                  }
               }
            };
         });
         $FE2 = new Fiber(static function () use ($W1, $parentPid, &$childRcE): object {
            try { Fiber::suspend(Readiness::read($W1[0], microtime(true) - 1.0)); } catch (RuntimeException) {}

            return new class($parentPid, $childRcE) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $FE1 = new Fiber(static function () use ($Loop, $W1, $parentPid, &$childRcE1, &$FE2, &$FE3): object {
            Fiber::suspend(Readiness::read($W1[0], microtime(true) - 1.0));
            $FE2?->resume();
            $FE3?->resume();
            $FE2 = null;
            $FE3 = null;
            $Loop->loop = false;

            return new class($parentPid, $childRcE1) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
         });
         $chkE1Dropped = false;
         $chkE2Dropped = false;
         $TokE1 = Cancellation::open($FE1);
         $ChkE1 = $makeTokChecker($Loop, $S1, $parentPid, 48, $chkE1Dropped);
         $TokE1->observe(static function () use ($ChkE1): void { $_ = $ChkE1; });
         $Loop->bind($FE1, static function (): void {}, static function (): void {});
         $TokE2 = Cancellation::open($FE2);
         $ChkE2 = $makeTokChecker($Loop, $S1, $parentPid, 48, $chkE2Dropped);
         $TokE2->observe(static function () use ($ChkE2): void { $_ = $ChkE2; });
         $Loop->bind($FE2, static function (): void {}, static function (): void {});
         unset($TokE1, $ChkE1, $TokE2, $ChkE2);
         $Loop->schedule($FE1, $FE1->start());
         $Loop->schedule($FE2, $FE2->start());
         $Loop->schedule($FE3, $FE3->start());
         $FE1 = null;
         $Loop->loop();
         if (getmypid() !== $parentPid) {
            exit(0);
         }
         fwrite($S1[1], 'mom');
         $serve($Loop, $Counter, 3);
         // R30-L3: verify unsettled bound Cancellation tokens destructed synchronously on parent (without gc_collect_cycles())
         if ($childRcE1 !== 0 || $childRcE !== 0 || $Counter->bytes !== 3 || $chkE1Dropped !== true || $chkE2Dropped !== true) {
            $r26MultiDropOk = false;
         }
         $Loop->destroy();
         fclose($S1[0]); fclose($S1[1]); fclose($W1[0]); fclose($W1[1]);
         // (v) unwind() throwing $Generation + bound $Token + sibling $Generations AND release() throwing sibling under zend.exception_ignore_args=0
         $prevIgnoreU = ini_get('zend.exception_ignore_args');
         ini_set('zend.exception_ignore_args', '0');
         try {
            $Loop = new Poll($Connections);
            $W1 = $pair();
            $fu2Dropped = false;
            $tokU1Dropped = false;
            $FU2 = new Fiber(static function () use ($W1, &$fu2Dropped): object {
               Fiber::suspend($W1[0]);

               return new class($fu2Dropped) {
                  private bool $flag;
                  public function __construct (bool &$flag) { $this->flag = &$flag; }
                  public function __destruct () { $this->flag = true; }
               };
            });
            $FU1 = new Fiber(static function () use ($Loop, $W1, &$FU2): object {
               Fiber::suspend($W1[0]);
               $FU2?->resume();
               $FU2 = null;
               $Loop->loop = false;

               return new class {
                  public function __destruct () { throw new DomainException('F1_UNWIND_THROW'); }
               };
            });
            $TokU1 = Cancellation::open($FU1);
            $TokProbe = new class($tokU1Dropped) {
               private bool $flag;
               public function __construct (bool &$flag) { $this->flag = &$flag; }
               public function __destruct () { $this->flag = true; }
            };
            $TokU1->observe(static function () use ($TokProbe): void { $_ = $TokProbe; });
            $Loop->bind($FU1, static function (): void {}, static function (): void {});
            unset($TokU1, $TokProbe);
            $Loop->schedule($FU1, $FU1->start());
            $Loop->schedule($FU2, $FU2->start());
            $FU1 = null;
            fwrite($W1[1], 'x');
            $caughtU = '';
            $uSyncOk = false;
            try {
               $Loop->loop();
            }
            catch (Throwable $Throwable) {
               $caughtU = $Throwable->getMessage();
               // ! Must be true WHILE $Throwable is still live (proves unwind() parameter clear & inline $GenToken drop)
               $uSyncOk = $fu2Dropped === true && $tokU1Dropped === true;
            }
            if ($caughtU !== 'F1_UNWIND_THROW' || $uSyncOk !== true) {
               $r26MultiDropOk = false;
            }
            $Loop->destroy();
            fclose($W1[0]); fclose($W1[1]);

            // release() (Poll::del()) throwing Fiber must not pin remaining sibling Fibers in $Generations
            $Loop = new Poll($Connections);
            $W1 = $pair();
            $fr2Unwound = false;
            $FR1 = new Fiber(static function () use ($W1): object {
               Fiber::suspend($W1[0]);

               return new class { public function __destruct () { throw new RuntimeException('F1_RELEASE_THROW'); } };
            });
            $FR2 = new Fiber(static function () use ($W1, &$fr2Unwound): void {
               try { Fiber::suspend($W1[0]); } finally { $fr2Unwound = true; }
            });
            $Loop->schedule($FR1, $FR1->start());
            $Loop->schedule($FR2, $FR2->start());
            $FR1->resume();
            $FR1 = null;
            $FR2 = null;
            $caughtRel = '';
            $relSyncOk = false;
            try {
               $Loop->del($W1[0], Poll::EVENT_READ);
            }
            catch (Throwable $Throwable) {
               $caughtRel = $Throwable->getMessage();
               $Loop->destroy();
               // ! Must be true WHILE $Throwable is still live (proves release() parameter clear)
               $relSyncOk = $fr2Unwound === true;
            }
            if ($caughtRel !== 'F1_RELEASE_THROW' || $relSyncOk !== true) {
               $r26MultiDropOk = false;
            }
            $Loop->destroy();
            fclose($W1[0]); fclose($W1[1]);

            // R15-1 + R15-4: dual-throwing Fiber + Cancellation observer on both main stack (free()) and nested Fiber (fan(&$Waiters) -> unlink())
            foreach ([false, true] as $nestedDual) {
               $Loop = new Poll($Connections);
               $W1 = $pair();
               $fu2DualDropped = false;
               $tokDualRan = false;
               $FU2D = new Fiber(static function () use ($W1, &$fu2DualDropped): object {
                  Fiber::suspend($W1[0]);

                  return new class($fu2DualDropped) {
                     private bool $flag;
                     public function __construct (bool &$flag) { $this->flag = &$flag; }
                     public function __destruct () { $this->flag = true; }
                  };
               });
               $FU1D = new Fiber(static function () use ($Loop, $W1, &$FU2D): object {
                  Fiber::suspend($W1[0]);
                  $FU2D?->resume();
                  $FU2D = null;
                  $Loop->loop = false;

                  return new class {
                     public function __destruct () { throw new DomainException('FIBER_PRIMARY_DUAL'); }
                  };
               });
               $TokDual = Cancellation::open($FU1D);
               $TokDualProbe = new class($tokDualRan) {
                  private bool $flag;
                  public function __construct (bool &$flag) { $this->flag = &$flag; }
                  public function __destruct ()
                  {
                     $this->flag = true;

                     throw new LogicException('TOKEN_SECONDARY_DUAL');
                  }
               };
               $TokDual->observe(static function () use ($TokDualProbe): void { $_ = $TokDualProbe; });
               $Loop->bind($FU1D, static function (): void {}, static function (): void {});
               unset($TokDual, $TokDualProbe);
               $Loop->schedule($FU1D, $FU1D->start());
               $Loop->schedule($FU2D, $FU2D->start());
               $FU1D = null;
               fwrite($W1[1], 'x');
               $caughtDual = '';
               $dualSyncOk = false;
               $runDual = static function () use ($Loop): void { $Loop->loop(); };
               try {
                  if ($nestedDual) {
                     (new Fiber($runDual))->start();
                  }
                  else {
                     $runDual();
                  }
               }
               catch (Throwable $Throwable) {
                  $caughtDual = $Throwable->getMessage();
                  // ! Must be true WHILE $Throwable is still live (proves fan(&$Waiters) + free()/unlink() primary preservation)
                  $dualSyncOk = $fu2DualDropped === true && $tokDualRan === true;
               }
               if ($caughtDual !== 'FIBER_PRIMARY_DUAL' || $dualSyncOk !== true) {
                  $r26MultiDropOk = false;
               }
               $Loop->destroy();
               fclose($W1[0]); fclose($W1[1]);
            }

            // R15-2: drain() (DETACH) throwing $Enter must not pin $Leave in thrown trace under zend.exception_ignore_args=0
            $Loop = new Poll($Connections);
            $leaveDropped = false;
            $FD = new Fiber(static function (): void { Fiber::suspend(); });
            $FD->start();
            $EnterBoom = new class {
               public function __destruct () { throw new RuntimeException('ENTER_DRAIN_BOOM'); }
            };
            $LeaveProbe = new class($leaveDropped) {
               private bool $flag;
               public function __construct (bool &$flag) { $this->flag = &$flag; }
               public function __destruct () { $this->flag = true; }
            };
            $Loop->bind(
               $FD,
               static function () use ($EnterBoom): void { $_ = $EnterBoom; },
               static function () use ($LeaveProbe): void { $_ = $LeaveProbe; },
            );
            unset($EnterBoom, $LeaveProbe);
            $caughtDrain = '';
            $drainSyncOk = false;
            try {
               $Loop->schedule($FD, Poll::DETACH);
            }
            catch (Throwable $Throwable) {
               $caughtDrain = $Throwable->getMessage();
               // ! Must be true WHILE $Throwable is still live (proves drain() parameter clear)
               $drainSyncOk = $leaveDropped === true;
            }
            if ($caughtDrain !== 'ENTER_DRAIN_BOOM' || $drainSyncOk !== true) {
               $r26MultiDropOk = false;
            }
            $FD = null;
            $Loop->destroy();

            // R17-H1..H4 regression pins:
            // (a) R17-H1: unwind() GC throw across d=1..10 must NOT kill live sibling waiters (gc_disable() guards refcount 2->1 clear)
            for ($deltaGc = 1; $deltaGc <= 10; $deltaGc++) {
               $Loop = new Poll($Connections);
               $W1 = $pair();
               $f2KilledGc = false;
               $f3KilledGc = false;
               $FGc2 = new Fiber(static function () use ($W1, &$f2KilledGc): void {
                  try { Fiber::suspend($W1[0]); } finally { $f2KilledGc = true; }
               });
               $FGc3 = new Fiber(static function () use ($W1, &$f3KilledGc): void {
                  try { Fiber::suspend($W1[0]); } finally { $f3KilledGc = true; }
               });
               $inUnwindGc = false;
               $FGc1 = new Fiber(static function () use ($Loop, $W1, $deltaGc, &$inUnwindGc): void {
                  Fiber::suspend($W1[0]);
                  gc_collect_cycles();
                  $A = new class($inUnwindGc) {
                     public mixed $other = null;
                     private bool $armed;
                     public function __construct (bool &$armed) { $this->armed = &$armed; }
                     public function __destruct () { if ($this->armed) { $this->armed = false; throw new RuntimeException('GC_UNWIND_PIN'); } }
                  };
                  $B = new stdClass;
                  $A->other = $B;
                  $B->other = $A;
                  unset($A, $B);
                  $fill = 10000 - $deltaGc;
                  for ($k = 0; $k < $fill; $k++) {
                     $C = new stdClass;
                     $C->self = $C;
                     unset($C);
                  }
                  $inUnwindGc = true;
                  $Loop->loop = false;
               });
               $Loop->schedule($FGc1, $FGc1->start());
               $Loop->schedule($FGc2, $FGc2->start());
               $Loop->schedule($FGc3, $FGc3->start());
               $FGc1 = null;
               $FGc2 = null;
               $FGc3 = null;
               fwrite($W1[1], 'x');
               try {
                  $Loop->loop();
               }
               catch (Throwable) {
               }
               $inUnwindGc = false;
               if ($f2KilledGc || $f3KilledGc) {
                  $r26MultiDropOk = false;
               }
               $Loop->destroy();
               fclose($W1[0]); fclose($W1[1]);
            }

            // (b) R17-H2/H3/H4: throwing $Guard inside drain(), abandon(), and free() must still drain $Drops, retain waiter, and preserve primary exception
            $StateG = new State;
            $StateG->open = true;
            $StateG->pid = getmypid() + 1;
            $guardThrowOnce = true;
            $FibG = new Fibers(
               State: $StateG,
               Admit: static function (mixed $S, int $f, bool &$u, int &$p): bool { return true; },
               Dirty: static function (int $id): void {},
               Drop: static function (int $id): void {},
               Guard: static function () use ($StateG, &$guardThrowOnce): void {
                  $StateG->pid = (int) getmypid();
                  if ($guardThrowOnce) {
                     $guardThrowOnce = false;

                     throw new RuntimeException('GUARD_PRIMARY_R17');
                  }
               },
               Running: static function (): bool { return true; },
               Evict: static function (): void {},
            );
            // (b1) R17-H2: drain() throwing $Guard still drains $Drops before unwind
            $StateG->pid = getmypid() + 1;
            $guardThrowOnce = true;
            $dropDrainedR17 = false;
            $DropObj = new class($dropDrainedR17) {
               private bool $flag;
               public function __construct (bool &$flag) { $this->flag = &$flag; }
               public function __destruct ()
               {
                  $this->flag = true;

                  throw new LogicException('DROP_SECONDARY_R17');
               }
            };
            $FDr = new Fiber(static function (): void { Fiber::suspend(); });
            $FDr->start();
            $dropsR17 = [$DropObj];
            unset($DropObj);
            $enterR17 = static function (): void {};
            $leaveR17 = null;
            $ctxDrainedR17 = false;
            $ContextR17 = new class($ctxDrainedR17) {
               private bool $flag;
               public function __construct (bool &$flag) { $this->flag = &$flag; }
               public function __destruct () { $this->flag = true; }
            };
            $dropFirstR17 = null;
            $caughtDrG = '';
            $DrainMethodR17 = new ReflectionMethod($FibG, 'drain');
            try {
               $DrainMethodR17->invokeArgs($FibG, [$FDr, 0, false, false, &$dropsR17, &$enterR17, &$leaveR17, &$ContextR17, &$dropFirstR17]);
            }
            catch (Throwable $Throwable) {
               $caughtDrG = $Throwable->getMessage();
            }
            if ($caughtDrG !== 'GUARD_PRIMARY_R17' || $dropDrainedR17 !== true || $dropsR17 !== [] || $ctxDrainedR17 !== true || $ContextR17 !== null) {
               $r26MultiDropOk = false;
            }
            // (b2) R17-H3: abandon() throwing $Guard with $retain=true still retains live suspended waiter
            $StateG->pid = getmypid() + 1;
            $guardThrowOnce = true;
            $abKilled = false;
            $FAb = new Fiber(static function () use (&$abKilled): void {
               try { Fiber::suspend(); } finally { $abKilled = true; }
            });
            $FAb->start();
            $tokAb = null;
            $rAb = [];
            $wAb = [];
            $eAb = [];
            $caughtAbG = '';
            $AbandonMethodR17 = new ReflectionMethod($FibG, 'abandon');
            try {
               $AbandonMethodR17->invokeArgs($FibG, [&$FAb, &$tokAb, $StateG->generation, 0, 0, true, &$rAb, &$wAb, $eAb, $eAb, $eAb]);
            }
            catch (Throwable $Throwable) {
               $caughtAbG = $Throwable->getMessage();
            }
            if ($caughtAbG !== 'GUARD_PRIMARY_R17' || $abKilled !== false || $FAb !== null) {
               $r26MultiDropOk = false;
            }
            // (b3) R17-H4: free() throwing $Guard preserves primary exception over throwing $Fiber destructor
            $StateG->pid = getmypid() + 1;
            $guardThrowOnce = true;
            $FFr = new Fiber(static function (): object {
               Fiber::suspend();

               return new class { public function __destruct () { throw new LogicException('FREE_SECONDARY_R17'); } };
            });
            $FFr->start();
            $FFr->resume();
            $tokFr = null;
            $caughtFrG = '';
            $FreeMethodR17 = new ReflectionMethod($FibG, 'free');
            try {
               $FreeMethodR17->invokeArgs($FibG, [&$FFr, &$tokFr]);
            }
            catch (Throwable $Throwable) {
               $caughtFrG = $Throwable->getMessage();
            }
            if ($caughtFrG !== 'GUARD_PRIMARY_R17' || $FFr !== null) {
               $r26MultiDropOk = false;
            }
            $FibG->reap();
         }
         finally {
            ini_set('zend.exception_ignore_args', $prevIgnoreU === false ? '1' : $prevIgnoreU);
         }
         $results['r26_h6_fibers_finally_multi_drop'] = $r26MultiDropOk;

         // 12d) R26-H7: direct Fibers::interrupt() + Poll::interrupt() early return & parameter teardown GC fork (d=1..4)
         $r26IntOk = true;
         $firedInt = 0;
         foreach ([1, 2, 3, 4] as $deltaI) {
            // Direct Fibers::interrupt() probe (detects reverting Fibers::interrupt() try/finally independently of Poll::interrupt())
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $F = new Fiber(static function (): void { Fiber::suspend(); });
            $F->start();
            $Loop->bind($F, static function (): void {}, static function (): void {});
            $parentPid = getmypid();
            $childRcIDir = -1;
            $inFInt = false;
            gc_collect_cycles();
            $ADir = new class($parentPid, $childRcIDir, $inFInt) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inInt;
               public function __construct (int $parentPid, int &$childRc, bool &$inInt) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inInt = &$inInt; }
               public function __destruct ()
               {
                  if ($this->inInt === false || getmypid() !== $this->parentPid) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     if (($frame['class'] ?? '') === Fibers::class) {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BDir = new stdClass;
            $ADir->other = $BDir;
            $BDir->other = $ADir;
            unset($ADir, $BDir);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaI) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inFInt = true;
            (function () use ($F): void {
               $this->Fibers->interrupt(
                  $F,
                  new RuntimeException('unscheduled-direct'),
                  $this->reads,
                  $this->writes,
                  $this->connecting,
                  $this->reading,
                  $this->writing,
               );
            })->call($Loop);
            $inFInt = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = $KCh->open && $KCh->pid === $parentPid;
               fclose($S1[0]);
               exit($bad ? 49 : 0);
            }
            if ($childRcIDir !== -1) {
               $firedInt++;
            }
            $rcIDir = $childRcIDir;
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcIDir !== 0 && $rcIDir !== -1)) {
               $r26IntOk = false;
            }
            $Loop->destroy();
            unset($F);
            fclose($S1[0]); fclose($S1[1]);

            // Poll::interrupt() probe
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $F = new Fiber(static function (): void { Fiber::suspend(); });
            $F->start();
            $Loop->bind($F, static function (): void {}, static function (): void {});
            $parentPid = getmypid();
            $childRcI = -1;
            $inPInt = false;
            gc_collect_cycles();
            $A = new class($parentPid, $childRcI, $inPInt) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inInt;
               public function __construct (int $parentPid, int &$childRc, bool &$inInt) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inInt = &$inInt; }
               public function __destruct ()
               {
                  if ($this->inInt === false || getmypid() !== $this->parentPid) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     $cls = $frame['class'] ?? '';
                     if ($cls === Poll::class || $cls === Fibers::class) {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $B = new stdClass;
            $A->other = $B;
            $B->other = $A;
            unset($A, $B);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaI) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inPInt = true;
            $Loop->interrupt($F, new RuntimeException('unscheduled'));
            $inPInt = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = $KCh->open && $KCh->pid === $parentPid;
               fclose($S1[0]);
               exit($bad ? 49 : 0);
            }
            if ($childRcI !== -1) {
               $firedInt++;
            }
            $rcI = $childRcI;
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcI !== 0 && $rcI !== -1)) {
               $r26IntOk = false;
            }
            $Loop->destroy();
            unset($F);
            fclose($S1[0]); fclose($S1[1]);
         }
         $results['r26_h7_interrupt_early_return_gc'] = $r26IntOk && $firedInt > 0;

         // 13a) R27-H5, R28-M9, R28-H2 & R28-H6: decoupled Poll::schedule() / Admit / Poll::del() / Drop GC probes
         $r27ScheduleDelOk = true;
         $firedSched = 0;
         foreach ([1, 2, 3, 4, 5, 6] as $deltaS) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $S2 = $pair();
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $FS = new Fiber(static function () use ($S2): void { Fiber::suspend($S2[0]); });
            $valS = $FS->start();
            $parentPid = getmypid();
            $childRcS27 = -1;
            $inSched = false;
            gc_collect_cycles();
            $AS = new class($parentPid, $childRcS27, $inSched) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inSched;
               public function __construct (int $parentPid, int &$childRc, bool &$inSched) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inSched = &$inSched; }
               public function __destruct ()
               {
                  if ($this->inSched === false || getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BS = new stdClass;
            $AS->other = $BS;
            $BS->other = $AS;
            unset($AS, $BS);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaS) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inSched = true;
            $Loop->schedule($FS, $valS, Poll::SCHEDULE_READ);
            $inSched = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = $KCh->open && $KCh->pid === $parentPid;
               fclose($S1[0]);
               exit($bad ? 55 : 0);
            }
            if ($childRcS27 !== -1) {
               $firedSched++;
            }
            $rcS27 = $childRcS27;
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcS27 !== 0 && $rcS27 !== -1)) {
               $r27ScheduleDelOk = false;
            }
            $Loop->destroy();
            unset($FS);
            fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
         }
         // (a) R28-H2 & R28-M9: non-fork GC del() during Poll::schedule($FS, $S2[0], SCHEDULE_READ) across d=1..10 (hits Admit closure return frame at d=7)
         $delInSchedFired = 0;
         foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10] as $deltaDelS) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $S2 = $pair();
            $Loop->add($S1[0], Poll::EVENT_READ, null);
            $wokeDelS = false;
            $FS = new Fiber(static function () use ($Loop, $S2, &$wokeDelS): void {
               Fiber::suspend($S2[0]);
               $wokeDelS = true;
               $Loop->loop = false;
            });
            $valS = $FS->start();
            $inDelS = false;
            $hitDelS = false;
            gc_collect_cycles();
            $ADelS = new class($Loop, $S2, $inDelS, $hitDelS) {
               public mixed $other = null;
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S2;
               private bool $inDel;
               private bool $hit;
               /** @param array{0:resource,1:resource} $S2 */
               public function __construct (Poll $Loop, array $S2, bool &$inDel, bool &$hit) { $this->Loop = $Loop; $this->S2 = $S2; $this->inDel = &$inDel; $this->hit = &$hit; }
               public function __destruct ()
               {
                  if ($this->inDel === false) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     $cls = $frame['class'] ?? '';
                     if ($cls === Poll::class || $cls === Fibers::class || str_starts_with($cls, 'Bootgly\\WPI\\Events\\Poll\\')) {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) { return; }
                  $this->hit = true;
                  $this->Loop->del($this->S2[0], Poll::EVENT_READ);
               }
            };
            $BDelS = new stdClass;
            $ADelS->other = $BDelS;
            $BDelS->other = $ADelS;
            unset($ADelS, $BDelS);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaDelS) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inDelS = true;
            $okDelS = $Loop->schedule($FS, $valS, Poll::SCHEDULE_READ);
            $inDelS = false;
            gc_collect_cycles();
            if ($hitDelS) {
               $delInSchedFired++;
            }
            $idS2 = (int) $S2[0];
            $hasReadS2 = (fn () => isSet($this->reads[$idS2]))->call($Loop);
            $hasWatchS2 = (fn () => isSet($this->Watchers[$idS2]))->call((fn () => $this->Kernel)->call($Loop));
            fwrite($S2[1], 'hi');
            $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
            $Loop->loop();
            if (
               $okDelS !== true
               || ($hasReadS2 && $hasWatchS2 === false)
               || ($deltaDelS === 7 && ($hasReadS2 === false || $hasWatchS2 === false))
               || $wokeDelS !== true
            ) {
               $r27ScheduleDelOk = false;
            }
            $Loop->destroy();
            unset($FS);
            fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
         }
         // (b) R28-M9: Poll::schedule($FS, null) tick-only GC fork on Fibers::schedule() return frame (Admit NOT on stack; kills removing Poll::schedule() try/finally)
         $firedTickSched = 0;
         foreach ([1, 2, 3, 4, 5, 6] as $deltaTS) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $FT = new Fiber(static function (): void { Fiber::suspend(); });
            $FT->start();
            $parentPid = getmypid();
            $childRcTS = -1;
            $inTS = false;
            gc_collect_cycles();
            $ATS = new class($parentPid, $childRcTS, $inTS) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inTS;
               public function __construct (int $parentPid, int &$childRc, bool &$inTS) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inTS = &$inTS; }
               public function __destruct ()
               {
                  if ($this->inTS === false || getmypid() !== $this->parentPid) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     if (($frame['class'] ?? '') === Poll::class && ($frame['function'] ?? '') === 'schedule') {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BTS = new stdClass;
            $ATS->other = $BTS;
            $BTS->other = $ATS;
            unset($ATS, $BTS);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaTS) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inTS = true;
            $Loop->schedule($FT, null);
            $inTS = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = $KCh->open && $KCh->pid === $parentPid;
               fclose($S1[0]);
               exit($bad ? 56 : 0);
            }
            if ($childRcTS !== -1) {
               $firedTickSched++;
            }
            $rcTS = $childRcTS;
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcTS !== 0 && $rcTS !== -1)) {
               $r27ScheduleDelOk = false;
            }
            $Loop->destroy();
            unset($FT);
            fclose($S1[0]); fclose($S1[1]);
         }
         // (c) R28-H6 & R28-M5: in-loop Poll::del() fast path suppresses GC across unset($this->reading[$id]) & mark(), guarding $Old fork
         $firedDelFast = 0;
         foreach ([1, 2, 3] as $deltaDF) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $S2 = $pair();
            $Counter = $counter();
            $parentPid = getmypid();
            $childRcDF = -1;
            $OldDF = new class($parentPid, $childRcDF) {
               private int $parentPid;
               private int $childRc;
               public function __construct (int $parentPid, int &$childRc) { $this->parentPid = $parentPid; $this->childRc = &$childRc; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $Loop->add($S2[0], Poll::EVENT_READ, $OldDF);
            $OldDF = null;
            $gcThrewInDel = false;
            $mutDiffDF = 0;
            $s2RemovedDF = false;
            $Loop->defer(microtime(true) - 0.1, static function () use ($Loop, $S1, $S2, $deltaDF, $parentPid, &$gcThrewInDel, &$mutDiffDF, &$s2RemovedDF): void {
               $Loop->loop = false;
               $inDF = false;
               gc_collect_cycles();
               $ADF = new class($inDF, $parentPid) {
                  public mixed $other = null;
                  private bool $inDF;
                  private int $parentPid;
                  public function __construct (bool &$inDF, int $parentPid) { $this->inDF = &$inDF; $this->parentPid = $parentPid; }
                  public function __destruct ()
                  {
                     if ($this->inDF && getmypid() === $this->parentPid) {
                        throw new RuntimeException('GC_THROW_IN_DEL');
                     }
                  }
               };
               $BDF = new stdClass;
               $ADF->other = $BDF;
               $BDF->other = $ADF;
               unset($ADF, $BDF);
               $t = gc_status()['threshold'];
               while (gc_status()['roots'] < $t - $deltaDF) {
                  $O = new stdClass;
                  $O->self = $O;
                  $O = null;
               }
               $mutBefore = (fn () => $this->State->mutations)->call($Loop);
               $inDF = true;
               try {
                  $Loop->del($S2[0], Poll::EVENT_READ);
               }
               catch (RuntimeException) {
                  $gcThrewInDel = true;
               }
               $inDF = false;
               if (getmypid() !== $parentPid) {
                  $KCh = (fn () => $this->Kernel)->call($Loop);
                  $bad = $KCh->open && $KCh->pid === $parentPid;
                  fclose($S1[0]);
                  exit($bad ? 57 : 0);
               }
               $mutDiffDF = (fn () => $this->State->mutations)->call($Loop) - $mutBefore;
               $s2IdDF = (int) $S2[0];
               $s2RemovedDF = (fn () => isSet($this->reads[$s2IdDF]))->call($Loop) === false;
               gc_collect_cycles();
            });
            $Loop->loop();
            if (getmypid() !== $parentPid) {
               exit(0);
            }
            if ($childRcDF !== -1) {
               $firedDelFast++;
            }
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($gcThrewInDel !== false || $mutDiffDF < 1 || $s2RemovedDF !== true || $childRcDF !== 0 || $Counter->bytes !== 3) {
               $r27ScheduleDelOk = false;
            }
            $Loop->destroy();
            fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
         }
         // (d) R28-M9: Poll::__construct() Drop closure try/finally fork-guard probe (d=1..4)
         $firedDropCl = 0;
         foreach ([1, 2, 3, 4] as $deltaDC) {
            $Loop = new Poll($Connections);
            $P1 = $pair();
            $S1 = $pair();
            $Counter = $counter();
            $Loop->add($P1[0], Poll::EVENT_READ, null);
            $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
            $parentPid = getmypid();
            $childRcDC = -1;
            $inDC = false;
            $p1IdDC = (int) $P1[0];
            $DropCl = (fn () => $this->Drop)->call((fn () => $this->Fibers)->call($Loop));
            (function () use ($p1IdDC): void { unset($this->reads[$p1IdDC]); })->call($Loop);
            gc_collect_cycles();
            $ADC = new class($parentPid, $childRcDC, $inDC) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inDC;
               public function __construct (int $parentPid, int &$childRc, bool &$inDC) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inDC = &$inDC; }
               public function __destruct ()
               {
                  if ($this->inDC === false || getmypid() !== $this->parentPid) { return; }
                  $inside = false;
                  foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $frame) {
                     if (($frame['class'] ?? '') === Poll::class) {
                        $inside = true;
                        break;
                     }
                  }
                  if ($inside === false) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BDC = new stdClass;
            $ADC->other = $BDC;
            $BDC->other = $ADC;
            unset($ADC, $BDC);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaDC) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inDC = true;
            $DropCl($p1IdDC);
            $inDC = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               $bad = $KCh->open && $KCh->pid === $parentPid;
               fclose($S1[0]);
               exit($bad ? 58 : 0);
            }
            if ($childRcDC !== -1) {
               $firedDropCl++;
            }
            $rcDC = $childRcDC;
            gc_collect_cycles();
            fwrite($S1[1], 'mom');
            $serve($Loop, $Counter, 3);
            if ($Counter->bytes !== 3 || ($rcDC !== 0 && $rcDC !== -1)) {
               $r27ScheduleDelOk = false;
            }
            $Loop->destroy();
            fclose($P1[0]); fclose($P1[1]); fclose($S1[0]); fclose($S1[1]);
         }
         if ($firedSched === 0 || $delInSchedFired === 0 || $firedTickSched === 0 || $firedDelFast === 0 || $firedDropCl === 0) {
            $r27ScheduleDelOk = false;
         }
         $results['r27_h5_schedule_admit_gc'] = $r27ScheduleDelOk;

         // 13b) R27-H6: Poll::tick() 1st Timers::tick() return-teardown GC fork must abandon parent epoll fd before next pass pcntl_signal_dispatch()
         $r27TickOk = true;
         $firedTick = 0;
         $prevUsr2 = pcntl_signal_get_handler(SIGUSR2);
         try {
            foreach ([3, 4, 5] as $deltaT) {
               $Loop = new Poll($Connections);
               $S1 = $pair();
               $Counter = $counter();
               $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
               $parentPid = getmypid();
               $childRcT = -1;
               $inTickLoop = false;
               pcntl_signal(SIGUSR2, static function () use ($Loop, $S1, $parentPid): void {
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($S1[0]);
                     exit($bad ? 64 : 0);
                  }
               }, false);
               $Loop->defer(microtime(true) + 0.005, static function () use ($Loop, $parentPid, &$childRcT, &$inTickLoop, $deltaT): void {
                  gc_collect_cycles();
                  $AT = new class($parentPid, $childRcT, $inTickLoop) {
                     public mixed $other = null;
                     private int $parentPid;
                     private int $childRc;
                     private bool $inLoop;
                     public function __construct (int $parentPid, int &$childRc, bool &$inLoop) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inLoop = &$inLoop; }
                     public function __destruct ()
                     {
                        if ($this->inLoop === false || getmypid() !== $this->parentPid) { return; }
                        $p = pcntl_fork();
                        if ($p === 0) {
                           posix_kill((int) getmypid(), SIGUSR2);

                           return;
                        }
                        if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                     }
                  };
                  $BT = new stdClass;
                  $AT->other = $BT;
                  $BT->other = $AT;
                  unset($AT, $BT);
                  $t = gc_status()['threshold'];
                  while (gc_status()['roots'] < $t - $deltaT) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
               });
               $stopTick = $Loop->defer(microtime(true) + 0.04, static function () use ($Loop): void { $Loop->loop = false; });
               $inTickLoop = true;
               $Loop->loop();
               $inTickLoop = false;
               if (getmypid() !== $parentPid) {
                  exit(0);
               }
               $Loop->cancel($stopTick);
               if ($childRcT !== -1) {
                  $firedTick++;
               }
               $rcT = $childRcT;
               gc_collect_cycles();
               fwrite($S1[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($Counter->bytes !== 3 || ($rcT !== 0 && $rcT !== -1)) {
                  $r27TickOk = false;
               }
               $Loop->destroy();
               fclose($S1[0]); fclose($S1[1]);
            }
         }
         finally {
            pcntl_signal(SIGUSR2, is_int($prevUsr2) || is_callable($prevUsr2) ? $prevUsr2 : SIG_DFL, false);
         }
         $results['r27_h6_tick_first_timers_gc'] = $r27TickOk && $firedTick > 0;

         // 13c) R27-M3: Fibers::step() finally must preserve primary exception over secondary teardown destructors (both clean=true & clean=false)
         $r27StepExOk = true;
         $prevIgnoreR27 = ini_get('zend.exception_ignore_args');
         ini_set('zend.exception_ignore_args', '0');
         try {
            $Loop = new Poll($Connections);
            $f2eDestroyed = false;
            $F2E = new Fiber(static function () use (&$f2eDestroyed): object {
               try { Fiber::suspend(); } catch (RuntimeException) {}

               return new class($f2eDestroyed) {
                  private bool $flag;
                  public function __construct (bool &$flag) { $this->flag = &$flag; }
                  public function __destruct () { $this->flag = true; throw new LogicException('SECOND_FROM_GENERATIONS'); }
               };
            });
            $F2E->start();
            $F1E = new Fiber(static function () use ($Loop, &$F2E): object {
               Fiber::suspend();
               $Loop->interrupt($F2E, new RuntimeException('go'));
               $F2E = null;
               $Loop->loop = false;

               return new class { public function __destruct () { throw new DomainException('FIRST_FROM_GENERATION'); } };
            });
            $F1E->start();
            $Loop->schedule($F1E, null);
            $Loop->schedule($F2E, null);
            $F1E = null;
            $topEx = '';
            $f2eSync = false;
            try {
               $Loop->loop();
            }
            catch (Throwable $Throwable) {
               $topEx = $Throwable->getMessage();
               // ! Must be true WHILE $Throwable is still live (proves clean() parameter clear)
               $f2eSync = $f2eDestroyed === true;
            }
            if ($topEx !== 'FIRST_FROM_GENERATION' || $f2eSync !== true) {
               $r27StepExOk = false;
            }
            $Loop->destroy();

            // R28-L2: $clean === false sub-case — primary exception from step() body must NOT be overwritten by secondary finally destructor
            $Loop = new Poll($Connections);
            $f2cDestroyed = false;
            $F2C = new Fiber(static function () use (&$f2cDestroyed): object {
               try { Fiber::suspend(); } catch (RuntimeException) {}

               return new class($f2cDestroyed) {
                  private bool $flag;
                  public function __construct (bool &$flag) { $this->flag = &$flag; }
                  public function __destruct () { $this->flag = true; throw new LogicException('SECONDARY_IN_FINALLY'); }
               };
            });
            $F2C->start();
            $F1C = new Fiber(static function () use ($Loop, &$F2C): void {
               Fiber::suspend();
               $Loop->interrupt($F2C, new RuntimeException('go'));
               $F2C = null;
               throw new RuntimeException('PRIMARY_IN_STEP');
            });
            $F1C->start();
            $Loop->schedule($F1C, null);
            $Loop->schedule($F2C, null);
            $F1C = null;
            $topExCleanFalse = '';
            $f2cSync = false;
            try {
               $Loop->loop();
            }
            catch (Throwable $Throwable) {
               $topExCleanFalse = $Throwable->getMessage();
               $f2cSync = $f2cDestroyed === true;
            }
            if ($topExCleanFalse !== 'PRIMARY_IN_STEP' || $f2cSync !== true) {
               $r27StepExOk = false;
            }
            $Loop->destroy();
         }
         finally {
            ini_set('zend.exception_ignore_args', $prevIgnoreR27 === false ? '1' : $prevIgnoreR27);
         }
         $results['r27_m3_step_finally_exception'] = $r27StepExOk;

         // 13d) Round 28 regressions: R28-H3 (admit+renew & solo renew mutations++), R28-H4 (tick bound() GC forks),
         //      R28-H5 (add() sync & async slow-path while guard), R28-M3 (Fibers::retract() gc_disable with seat >= 2),
         //      R27-H1 (mixed KA + Fiber dispatch pre-check READ & WRITE) — R28-M1 is covered in 1.18 #8
         $r28Ok = true;
         // (i) R28-H3: Poll::admit() return-frame GC fork + refused add(php://memory) triggers Kernel::renew() -> child retries & delivers events
         $firedH3 = 0;
         foreach ([3, 4, 5] as $deltaH3) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $S2 = $pair();
            $Counter2 = $counter();
            $Loop->add($S1[0], Poll::EVENT_READ, null);
            $parentPid = getmypid();
            $childRcH3 = -1;
            $inH3 = false;
            gc_collect_cycles();
            $AH3 = new class($Loop, $parentPid, $childRcH3, $inH3) {
               public mixed $other = null;
               private Poll $Loop;
               private int $parentPid;
               private int $childRc;
               private bool $inH3;
               public function __construct (Poll $Loop, int $parentPid, int &$childRc, bool &$inH3) { $this->Loop = $Loop; $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inH3 = &$inH3; }
               public function __destruct ()
               {
                  if ($this->inH3 === false || getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) {
                     $m = fopen('php://memory', 'r+');
                     $this->Loop->add($m, Poll::EVENT_READ, null);
                     fclose($m);

                     return;
                  }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BH3 = new stdClass;
            $AH3->other = $BH3;
            $BH3->other = $AH3;
            unset($AH3, $BH3);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaH3) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inH3 = true;
            $okH3 = $Loop->add($S2[0], Poll::EVENT_READ, $Counter2);
            $inH3 = false;
            if (getmypid() !== $parentPid) {
               $id2H3 = (int) $S2[0];
               $hasWatch2 = (fn () => isSet($this->Watchers[$id2H3]))->call((fn () => $this->Kernel)->call($Loop));
               fwrite($S2[1], 'HELLO');
               $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               exit(($okH3 === true && $hasWatch2 === true && $Counter2->bytes === 5) ? 0 : 61);
            }
            if ($childRcH3 !== -1) {
               $firedH3++;
            }
            if ($childRcH3 !== 0 && $childRcH3 !== -1) {
               $r28Ok = false;
            }
            gc_collect_cycles();
            $Loop->destroy();
            fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
         }
         if ($firedH3 === 0) {
            $r28Ok = false;
         }
         // R29-L5: Kernel::renew() independently increments State::$mutations when $Context === null (already abandoned)
         $LoopRenew = new Poll($Connections);
         $SRenew = $pair();
         $KRenew = (fn () => $this->Kernel)->call($LoopRenew);
         $StRenew = (fn () => $this->State)->call($LoopRenew);
         $mutBeforeRenew = $StRenew->mutations;
         $KRenew->abandon(); // no-op on fresh closed Context
         $mutAfterNoopAbandon = $StRenew->mutations;
         $LoopRenew->add($SRenew[0], Poll::EVENT_READ, null); // opens Context via renew() (+1) and add() (+1)
         $mutAfterOpen = $StRenew->mutations;
         // Now abandon (drops Context -> $Context === null), then directly call renew() via check() on php://memory (refused) -> only renew() bumps mutations!
         $KRenew->abandon();
         $mutAfterAbandon = $StRenew->mutations;
         $MemRenew = fopen('php://memory', 'r+');
         $LoopRenew->add($MemRenew, Poll::EVENT_READ, null);
         $mutAfterSoloRenew = $StRenew->mutations;
         fclose($MemRenew);
         $LoopRenew->destroy();
         fclose($SRenew[0]); fclose($SRenew[1]);
         if (
            $mutAfterNoopAbandon !== $mutBeforeRenew
            || $mutAfterOpen <= $mutBeforeRenew
            || $mutAfterAbandon <= $mutAfterOpen
            || $mutAfterSoloRenew <= $mutAfterAbandon
         ) {
            $r28Ok = false;
         }

         // (ii) R28-H4: Poll::tick() Timers::bound() (line 1913) & Fibers::bound() (line 1922) GC forks must abandon parent epoll fd before SIGUSR2
         $firedH4a = 0;
         $firedH4b = 0;
         $prevUsr2H4 = pcntl_signal_get_handler(SIGUSR2);
         try {
            // Timers::bound() path (expiring Fiber + future timer)
            foreach ([7, 8, 9] as $deltaH4a) {
               $Loop = new Poll($Connections);
               $S1 = $pair();
               $W1 = $pair();
               $Counter = $counter();
               $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
               $parentPid = getmypid();
               $childRcH4a = -1;
               $inH4a = false;
               pcntl_signal(SIGUSR2, static function () use ($Loop, $S1, $parentPid): void {
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($S1[0]);
                     exit($bad ? 64 : 0);
                  }
               }, false);
               $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
               $FH4a = new Fiber(static function () use ($W1, $parentPid, &$childRcH4a, &$inH4a, $deltaH4a): void {
                  try { Fiber::suspend(Readiness::read($W1[0], microtime(true) + 0.005)); } catch (RuntimeException) {}
                  gc_collect_cycles();
                  $A = new class($parentPid, $childRcH4a, $inH4a) {
                     public mixed $other = null;
                     private int $parentPid;
                     private int $childRc;
                     private bool $inLoop;
                     public function __construct (int $parentPid, int &$childRc, bool &$inLoop) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inLoop = &$inLoop; }
                     public function __destruct ()
                     {
                        if ($this->inLoop === false || getmypid() !== $this->parentPid) { return; }
                        $p = pcntl_fork();
                        if ($p === 0) { posix_kill((int) getmypid(), SIGUSR2); return; }
                        if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                     }
                  };
                  $B = new stdClass;
                  $A->other = $B;
                  $B->other = $A;
                  unset($A, $B);
                  $t = gc_status()['threshold'];
                  while (gc_status()['roots'] < $t - $deltaH4a) {
                     $O = new stdClass;
                     $O->self = $O;
                     $O = null;
                  }
               });
               $Loop->schedule($FH4a, $FH4a->start());
               $inH4a = true;
               $Loop->loop();
               $inH4a = false;
               if (getmypid() !== $parentPid) {
                  exit(0);
               }
               if ($childRcH4a !== -1) {
                  $firedH4a++;
               }
               gc_collect_cycles();
               fwrite($S1[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($Counter->bytes !== 3 || ($childRcH4a !== 0 && $childRcH4a !== -1)) {
                  $r28Ok = false;
               }
               $Loop->destroy();
               unset($FH4a);
               fclose($S1[0]); fclose($S1[1]); fclose($W1[0]); fclose($W1[1]);
            }

            // Fibers::bound() path (expiring Fiber + due timer firing inside tick())
            foreach ([4, 5, 6, 7] as $deltaH4b) {
               $Loop = new Poll($Connections);
               $S1 = $pair();
               $W1 = $pair();
               $Counter = $counter();
               $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
               $parentPid = getmypid();
               $childRcH4b = -1;
               $inH4b = false;
               pcntl_signal(SIGUSR2, static function () use ($Loop, $S1, $parentPid): void {
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($S1[0]);
                     exit($bad ? 65 : 0);
                  }
               }, false);
               $FH4b = new Fiber(static function () use ($Loop, $W1, $parentPid, &$childRcH4b, &$inH4b, $deltaH4b): void {
                  try { Fiber::suspend(Readiness::read($W1[0], microtime(true) + 0.005)); } catch (RuntimeException) {}
                  // Arm a due timer so Poll::tick() enters $Timers->tick() then $Fibers->bound()
                  $Loop->defer(microtime(true) - 0.01, static function () use ($parentPid, &$childRcH4b, &$inH4b, $deltaH4b): void {
                     gc_collect_cycles();
                     $A = new class($parentPid, $childRcH4b, $inH4b) {
                        public mixed $other = null;
                        private int $parentPid;
                        private int $childRc;
                        private bool $inLoop;
                        public function __construct (int $parentPid, int &$childRc, bool &$inLoop) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inLoop = &$inLoop; }
                        public function __destruct ()
                        {
                           if ($this->inLoop === false || getmypid() !== $this->parentPid) { return; }
                           $p = pcntl_fork();
                           if ($p === 0) { posix_kill((int) getmypid(), SIGUSR2); return; }
                           if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                        }
                     };
                     $B = new stdClass;
                     $A->other = $B;
                     $B->other = $A;
                     unset($A, $B);
                     $t = gc_status()['threshold'];
                     while (gc_status()['roots'] < $t - $deltaH4b) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                  });
               });
               $stopH4b = $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->schedule($FH4b, $FH4b->start());
               $inH4b = true;
               $Loop->loop();
               $inH4b = false;
               if (getmypid() !== $parentPid) {
                  exit(0);
               }
               $Loop->cancel($stopH4b);
               if ($childRcH4b !== -1) {
                  $firedH4b++;
               }
               gc_collect_cycles();
               fwrite($S1[1], 'mom');
               $serve($Loop, $Counter, 3);
               if ($Counter->bytes !== 3 || ($childRcH4b !== 0 && $childRcH4b !== -1)) {
                  $r28Ok = false;
               }
               $Loop->destroy();
               unset($FH4b);
               fclose($S1[0]); fclose($S1[1]); fclose($W1[0]); fclose($W1[1]);
            }
         }
         finally {
            pcntl_signal(SIGUSR2, is_int($prevUsr2H4) || is_callable($prevUsr2H4) ? $prevUsr2H4 : SIG_DFL, false);
         }
         if ($firedH4a === 0 || $firedH4b === 0) {
            $r28Ok = false;
         }

         // (iii) R28-H5 (R29-L5): Poll::add() sync fast-path AND async slow-path replacing $OldObj whose destructor arms GC fork on guard() return frame
         $prevAsyncH5 = pcntl_async_signals();
         foreach ([false, true] as $asyncH5) {
            $firedH5 = 0;
            pcntl_async_signals($asyncH5);
            try {
               foreach ([1, 2, 3, 4] as $deltaH5) {
                  $Loop = new Poll($Connections);
                  $S1 = $pair();
                  $S2 = $pair();
                  $Counter = $counter();
                  $Loop->add($S1[0], Poll::EVENT_READ, $Counter);
                  $parentPid = getmypid();
                  $childRcH5 = -1;
                  $inH5 = false;
                  $OldH5 = new class($parentPid, $childRcH5, $deltaH5, $inH5) {
                     private int $parentPid;
                     private int $childRc;
                     private int $delta;
                     private bool $inH5;
                     public function __construct (int $parentPid, int &$childRc, int $delta, bool &$inH5) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->delta = $delta; $this->inH5 = &$inH5; }
                     public function __destruct ()
                     {
                        if ($this->inH5 === false || getmypid() !== $this->parentPid) { return; }
                        gc_collect_cycles();
                        $A = new class($this->parentPid, $this->childRc, $this->inH5) {
                           public mixed $other = null;
                           private int $parentPid;
                           private int $childRc;
                           private bool $inH5;
                           public function __construct (int $parentPid, int &$childRc, bool &$inH5) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inH5 = &$inH5; }
                           public function __destruct ()
                           {
                              if ($this->inH5 === false || getmypid() !== $this->parentPid) { return; }
                              $p = pcntl_fork();
                              if ($p === 0) { return; }
                              if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                           }
                        };
                        $B = new stdClass;
                        $A->other = $B;
                        $B->other = $A;
                        unset($A, $B);
                        $t = gc_status()['threshold'];
                        while (gc_status()['roots'] < $t - $this->delta) {
                           $O = new stdClass;
                           $O->self = $O;
                           $O = null;
                        }
                     }
                  };
                  $Loop->add($S2[0], Poll::EVENT_READ, $OldH5);
                  $OldH5 = null;
                  $inH5 = true;
                  $Loop->add($S2[0], Poll::EVENT_READ, null);
                  $inH5 = false;
                  if (getmypid() !== $parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($Loop);
                     $bad = $KCh->open && $KCh->pid === $parentPid;
                     fclose($S1[0]);
                     exit($bad ? 89 : 0);
                  }
                  if ($childRcH5 !== -1) {
                     $firedH5++;
                  }
                  gc_collect_cycles();
                  fwrite($S1[1], 'mom');
                  $serve($Loop, $Counter, 3);
                  if ($Counter->bytes !== 3 || ($childRcH5 !== 0 && $childRcH5 !== -1)) {
                     $r28Ok = false;
                  }
                  $Loop->destroy();
                  fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
               }
            }
            finally {
               pcntl_async_signals($prevAsyncH5);
            }
            if ($firedH5 === 0) {
               $r28Ok = false;
            }
         }

         // (iv) R28-M3 (R29-L1): Fibers::retract() suppresses GC across unset()/unmark()/recount() with seat >= 2 and correct ($flag, $seatIndex) order
         foreach ([1, 2, 3] as $deltaM3) {
            $Loop = new Poll($Connections);
            $P1 = $pair();
            $Loop->add($P1[0], Poll::EVENT_READ, null);
            $FDummyM3 = new Fiber(static function () use ($P1): void { Fiber::suspend($P1[0]); });
            $Loop->schedule($FDummyM3, $FDummyM3->start(), Poll::SCHEDULE_READ);
            $P2 = $pair();
            $FRet = new Fiber(static function () use ($P2): void { Fiber::suspend($P2[0]); });
            $Loop->schedule($FRet, $FRet->start(), Poll::SCHEDULE_READ);
            $p2Id = (int) $P2[0];
            $seatM3 = (int) array_key_first((fn () => $this->Fibers->awaitingReads[$p2Id] ?? [])->call($Loop));
            if ($seatM3 < 2) {
               $r28Ok = false;
            }
            $PkgM3 = new class { public function reading (mixed $Socket): void {} };
            $inM3 = false;
            gc_collect_cycles();
            $AM3 = new class($Loop, $P2, $PkgM3, $inM3) {
               public mixed $other = null;
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $P2;
               private object $Pkg;
               private bool $inM3;
               /** @param array{0:resource,1:resource} $P2 */
               public function __construct (Poll $Loop, array $P2, object $Pkg, bool &$inM3) { $this->Loop = $Loop; $this->P2 = $P2; $this->Pkg = $Pkg; $this->inM3 = &$inM3; }
               public function __destruct ()
               {
                  if ($this->inM3 === false) { return; }
                  $this->Loop->add($this->P2[0], Poll::EVENT_READ, $this->Pkg);
               }
            };
            $BM3 = new stdClass;
            $AM3->other = $BM3;
            $BM3->other = $AM3;
            unset($AM3, $BM3);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaM3) {
               $O = new stdClass;
               $O->self = $O;
               $O = null;
            }
            $inM3 = true;
            (function () use ($FRet, $p2Id, $seatM3): void {
               $Fibs = $this->Fibers;
               $reads = &$this->reads;
               $writes = &$this->writes;
               $connecting = $this->connecting;
               $reading = $this->reading;
               $writing = $this->writing;
               (function () use ($FRet, $p2Id, $seatM3, &$reads, &$writes, $connecting, $reading, $writing): void {
                  $this->retract($FRet, $p2Id, Poll::SCHEDULE_READ, $seatM3, $reads, $writes, $connecting, $reading, $writing);
               })->call($Fibs);
            })->call($Loop);
            $inM3 = false;
            $readsSetM3 = (fn () => isSet($this->reads[$p2Id]))->call($Loop);
            $readingSetM3 = (fn () => isSet($this->reading[$p2Id]))->call($Loop);
            $watchSetM3 = (fn () => isSet($this->Watchers[$p2Id]))->call((fn () => $this->Kernel)->call($Loop));
            $awaitLeftM3 = (fn () => isSet($this->Fibers->awaitingReads[$p2Id]))->call($Loop);
            gc_collect_cycles();
            // Retract must have removed $FRet ($awaitLeftM3 === false) and either cleared reads+reading or matched reads+watch when add() ran
            if ($awaitLeftM3 !== false || ($readingSetM3 && ($readsSetM3 === false || $watchSetM3 === false))) {
               $r28Ok = false;
            }
            $Loop->destroy();
            unset($FDummyM3, $FRet);
            fclose($P1[0]); fclose($P1[1]); fclose($P2[0]); fclose($P2[1]);
         }

         // (v) R27-H1 (R29-M6): mixed sockets ($S0, $S1) + awaited Fiber on unrelated $W1 (BOTH READ & WRITE)
         // must skip Fibers::dispatch() for $S1 (no by-value parameter teardown GC before $Pkg1H1 runs)
         foreach ([Poll::EVENT_READ, Poll::EVENT_WRITE] as $evH1) {
            $isWriteH1 = $evH1 === Poll::EVENT_WRITE;
            $schedH1 = $isWriteH1 ? Poll::SCHEDULE_WRITE : Poll::SCHEDULE_READ;
            $d1FiredH1 = false;
            foreach ([1, 2, 3, 4] as $deltaH1) {
               $Loop = new Poll($Connections);
               $S0 = $pair();
               $S1 = $pair();
               $W1 = $pair();
               if ($isWriteH1) {
                  // Make $W1[0] non-writable? Not needed: we only verify $S1 skips dispatch() even while $W1 is awaited.
                  // Keep $W1[0] unread for READ; for WRITE, $W1 is scheduled after $S0/$S1 or just awaited on $W1[0]
                  stream_set_blocking($W1[0], false);
                  while (@fwrite($W1[0], str_repeat('z', 65536)) > 0) {}
               }
               $s1StartedH1 = false;
               $gcBeforeS1H1 = false;
               $gcFiredH1 = false;
               $s1RanH1 = 0;
               $Pkg0H1 = new class($deltaH1, $s1StartedH1, $gcBeforeS1H1, $gcFiredH1) {
                  private int $delta;
                  private bool $s1Started;
                  private bool $gcBeforeS1;
                  private bool $gcFired;
                  public function __construct (int $delta, bool &$s1Started, bool &$gcBeforeS1, bool &$gcFired)
                  {
                     $this->delta = $delta;
                     $this->s1Started = &$s1Started;
                     $this->gcBeforeS1 = &$gcBeforeS1;
                     $this->gcFired = &$gcFired;
                  }
                  private function arm (): void
                  {
                     gc_collect_cycles();
                     $A = new class($this->s1Started, $this->gcBeforeS1, $this->gcFired) {
                        public mixed $other = null;
                        private bool $s1Started;
                        private bool $gcBeforeS1;
                        private bool $gcFired;
                        public function __construct (bool &$s1Started, bool &$gcBeforeS1, bool &$gcFired)
                        {
                           $this->s1Started = &$s1Started;
                           $this->gcBeforeS1 = &$gcBeforeS1;
                           $this->gcFired = &$gcFired;
                        }
                        public function __destruct ()
                        {
                           $this->gcFired = true;
                           if ($this->s1Started === false) {
                              $this->gcBeforeS1 = true;
                           }
                        }
                     };
                     $B = new stdClass;
                     $A->other = $B;
                     $B->other = $A;
                     unset($A, $B);
                     $t = gc_status()['threshold'];
                     while (gc_status()['roots'] < $t - $this->delta) {
                        $O = new stdClass;
                        $O->self = $O;
                        $O = null;
                     }
                  }
                  public function reading (mixed $Socket): void { @fread($Socket, 16); $this->arm(); }
                  public function writing (mixed $Socket): void { $this->arm(); }
               };
               $Pkg1H1 = new class($Loop, $s1StartedH1, $s1RanH1) {
                  private Poll $Loop;
                  private bool $s1Started;
                  private int $ran;
                  public function __construct (Poll $Loop, bool &$s1Started, int &$ran) { $this->Loop = $Loop; $this->s1Started = &$s1Started; $this->ran = &$ran; }
                  public function reading (mixed $Socket): void { $this->s1Started = true; $this->ran += strlen((string) @fread($Socket, 16)); $this->Loop->loop = false; }
                  public function writing (mixed $Socket): void { $this->s1Started = true; $this->ran++; $this->Loop->loop = false; }
               };
               $Loop->add($S0[0], $evH1, $Pkg0H1);
               $Loop->add($S1[0], $evH1, $Pkg1H1);
               $FH1 = new Fiber(static function () use ($W1): void { Fiber::suspend($W1[0]); });
               $Loop->schedule($FH1, $FH1->start(), $schedH1);
               if ($isWriteH1 === false) {
                  fwrite($S0[1], 'a');
                  fwrite($S1[1], 'abc');
               }
               $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void { $Loop->loop = false; });
               $Loop->loop();
               if ($deltaH1 === 1 && $gcFiredH1) {
                  $d1FiredH1 = true;
               }
               // On delta=2..4, Fibers::dispatch() must NOT be called for $S1 so cyclic GC never fires between $Pkg0H1 and $Pkg1H1
               if ($deltaH1 >= 2 && $gcBeforeS1H1 === true) {
                  $r28Ok = false;
               }
               if (($isWriteH1 ? $s1RanH1 < 1 : $s1RanH1 !== 3)) {
                  $r28Ok = false;
               }
               gc_collect_cycles();
               $Loop->destroy();
               unset($FH1);
               fclose($S0[0]); fclose($S0[1]); fclose($S1[0]); fclose($S1[1]); fclose($W1[0]); fclose($W1[1]);
            }
            if ($d1FiredH1 === false) {
               $r28Ok = false;
            }
         }
         $results['r28_regressions'] = $r28Ok;

         // 13e) Round 29 regressions: R29-H2 (queue() $Confirm fast-path GC), R29-H3 (queue() post-Admit rescan GC),
         //      R29-H4 (add() if-branch gc_disable + pre-$Old guard), R29-M1 (del() fast-path post-fork fallthrough),
         //      R29-M8 & R29-L2 (Kernel::confirm() contract + Fibers::queue() fail-closed/open=false/Admit-guard),
         //      R29-L5 (del() slow-path pre-$Old fork guard)
         $r29Fails = [];

         // (i) R29-H2: Fibers::queue() with >= 2 existing waiters on $S1[0] protects staleness checks + $bucket scan + $Confirm + seat() under gc_disable()
         // (a) GC triggers DETACH -> if DETACH ran, $F3 must never resume
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $F1 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $F2 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $f3ResumedH2 = false;
         $F3 = new Fiber(static function () use ($S1, &$f3ResumedH2): void { Fiber::suspend($S1[0]); $f3ResumedH2 = true; });
         $Loop->schedule($F1, $F1->start(), Poll::SCHEDULE_READ);
         $Loop->schedule($F2, $F2->start(), Poll::SCHEDULE_READ);
         $F3->start();
         $inH2a = false;
         $detachedH2a = false;
         gc_collect_cycles();
         $AH2a = new class($Loop, $F3, $inH2a, $detachedH2a) {
            public mixed $other = null;
            private Poll $Loop;
            /** @var Fiber<mixed,mixed,mixed,mixed> */
            private Fiber $F3;
            private bool $inH2a;
            private bool $detached;
            /** @param Fiber<mixed,mixed,mixed,mixed> $F3 */
            public function __construct (Poll $Loop, Fiber $F3, bool &$inH2a, bool &$detached) { $this->Loop = $Loop; $this->F3 = $F3; $this->inH2a = &$inH2a; $this->detached = &$detached; }
            public function __destruct () { if ($this->inH2a) { $this->detached = true; $this->Loop->schedule($this->F3, Poll::DETACH); } }
         };
         $BH2a = new stdClass; $AH2a->other = $BH2a; $BH2a->other = $AH2a; unset($AH2a, $BH2a);
         $t = gc_status()['threshold'];
         while (gc_status()['roots'] < $t - 1) { $O = new stdClass; $O->self = $O; $O = null; }
         $inH2a = true;
         $Loop->schedule($F3, $S1[0], Poll::SCHEDULE_READ);
         $inH2a = false;
         fwrite($S1[1], 'x');
         $Loop->defer(microtime(true) + 0.03, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         gc_collect_cycles();
         if ($detachedH2a && $f3ResumedH2) {
            $r29Fails[] = 'h2a';
         }
         $Loop->destroy();
         unset($F1, $F2, $F3);
         fclose($S1[0]); fclose($S1[1]);

         // (i-b) R29-H2: GC calling $Token3->cancel(); $F3->resume() on $bucket scan must never leak terminated $F3 into awaitingReads
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $F1 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $F2 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $F3 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $Loop->schedule($F1, $F1->start(), Poll::SCHEDULE_READ);
         $Loop->schedule($F2, $F2->start(), Poll::SCHEDULE_READ);
         $F3->start();
         $Tok3 = Cancellation::open($F3);
         $Loop->bind($F3, static function (): void {}, static function (): void {});
         $inH2b = false;
         gc_collect_cycles();
         $AH2b = new class($Tok3, $F3, $inH2b) {
            public mixed $other = null;
            private Cancellation $Tok;
            /** @var Fiber<mixed,mixed,mixed,mixed> */
            private Fiber $F3;
            private bool $inH2b;
            /** @param Fiber<mixed,mixed,mixed,mixed> $F3 */
            public function __construct (Cancellation $Tok, Fiber $F3, bool &$inH2b) { $this->Tok = $Tok; $this->F3 = $F3; $this->inH2b = &$inH2b; }
            public function __destruct () { if ($this->inH2b && $this->F3->isSuspended()) { $this->Tok->cancel(); $this->F3->resume(); } }
         };
         $BH2b = new stdClass; $AH2b->other = $BH2b; $BH2b->other = $AH2b; unset($AH2b, $BH2b);
         $t = gc_status()['threshold'];
         while (gc_status()['roots'] < $t - 1) { $O = new stdClass; $O->self = $O; $O = null; }
         $inH2b = true;
         $Loop->schedule($F3, $S1[0], Poll::SCHEDULE_READ);
         $inH2b = false;
         $s1IdH2b = (int) $S1[0];
         $seatedH2b = in_array($F3, (fn () => $this->Fibers->awaitingReads[$s1IdH2b] ?? [])->call($Loop), true);
         gc_collect_cycles();
         if ($F3->isTerminated() && $seatedH2b) {
            $r29Fails[] = 'h2b';
         }
         $Loop->destroy();
         unset($F1, $F2, $F3, $Tok3);
         fclose($S1[0]); fclose($S1[1]);

         // (i-c) R29-H2: $F3 already seated at index >= 2; GC calling schedule($F3, null) must NEVER double-seat $F3
         $Loop = new Poll($Connections);
         $S1 = $pair();
         $F1 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $F2 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $F3 = new Fiber(static function () use ($S1): void { Fiber::suspend($S1[0]); });
         $Loop->schedule($F1, $F1->start(), Poll::SCHEDULE_READ);
         $Loop->schedule($F2, $F2->start(), Poll::SCHEDULE_READ);
         $Loop->schedule($F3, $F3->start(), Poll::SCHEDULE_READ);
         $inH2c = false;
         gc_collect_cycles();
         $AH2c = new class($Loop, $F3, $inH2c) {
            public mixed $other = null;
            private Poll $Loop;
            /** @var Fiber<mixed,mixed,mixed,mixed> */
            private Fiber $F3;
            private bool $inH2c;
            /** @param Fiber<mixed,mixed,mixed,mixed> $F3 */
            public function __construct (Poll $Loop, Fiber $F3, bool &$inH2c) { $this->Loop = $Loop; $this->F3 = $F3; $this->inH2c = &$inH2c; }
            public function __destruct () { if ($this->inH2c) { $this->Loop->schedule($this->F3, null); } }
         };
         $BH2c = new stdClass; $AH2c->other = $BH2c; $BH2c->other = $AH2c; unset($AH2c, $BH2c);
         $t = gc_status()['threshold'];
         while (gc_status()['roots'] < $t - 1) { $O = new stdClass; $O->self = $O; $O = null; }
         $inH2c = true;
         $Loop->schedule($F3, $S1[0], Poll::SCHEDULE_READ);
         $inH2c = false;
         $s1IdH2c = (int) $S1[0];
         $inTickH2c = in_array($F3, (fn () => $this->Fibers)->call((fn () => $this->Fibers)->call($Loop)), true);
         $inAwaitH2c = in_array($F3, (fn () => $this->Fibers->awaitingReads[$s1IdH2c] ?? [])->call($Loop), true);
         gc_collect_cycles();
         if ($inTickH2c && $inAwaitH2c) {
            $r29Fails[] = 'h2c';
         }
         $Loop->destroy();
         unset($F1, $F2, $F3);
         fclose($S1[0]); fclose($S1[1]);

         // (ii) R29-H3 (R30-M5): post-fork Fibers::queue() on wrapped socket with existing waiter ($F0);
         //      stream_cast() resets the GC root buffer inside Admit and refills to threshold - delta (8..12)
         //      so post-Admit unset($bucket, $Queued) deterministically triggers GC if post-Admit gc_disable() is removed
         $schemeH3q = 'r30h3q' . getmypid();
         $WrapH3q = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnCast = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs)
            {
               if (self::$OnCast !== null) {
                  $Cb = self::$OnCast;
                  self::$OnCast = null;
                  $Cb();
               }

               return self::$Inner ?? false;
            }
         };
         stream_wrapper_register($schemeH3q, $WrapH3q::class);
         try {
            foreach ([8, 9, 10, 11, 12] as $deltaH3q) {
               $Loop = new Poll($Connections);
               $S2 = $pair();
               $WH3q = null;
               $F0 = null;
               try {
                  $WrapH3q::$Inner = $S2[0];
                  $WrapH3q::$OnCast = null;
                  $WH3q = fopen($schemeH3q . '://w', 'r+');
                  $F0 = new Fiber(static function () use ($WH3q): void { Fiber::suspend($WH3q); });
                  $Loop->schedule($F0, $F0->start(), Poll::SCHEDULE_READ);
                  $p = pcntl_fork();
                  if ($p === 0) {
                     $wokeH3q = false;
                     $F1 = new Fiber(static function () use ($WH3q, &$wokeH3q): void { Fiber::suspend($WH3q); $wokeH3q = true; });
                     $F1->start();
                     $inH3q = false;
                     $WrapH3q::$OnCast = static function () use ($Loop, $WH3q, $deltaH3q, &$inH3q): void {
                        // Clear GC root buffer inside Admit so post-Admit unset($bucket, $Queued) buffers freshly BEFORE seat()
                        gc_collect_cycles();
                        $AH3q = new class($Loop, $WH3q, $inH3q) {
                           public mixed $other = null;
                           private Poll $Loop;
                           /** @var resource */
                           private mixed $W;
                           private bool $inH3q;
                           /** @param resource $W */
                           public function __construct (Poll $Loop, mixed $W, bool &$inH3q) { $this->Loop = $Loop; $this->W = $W; $this->inH3q = &$inH3q; }
                           public function __destruct () { if ($this->inH3q) { $this->Loop->del($this->W, Poll::EVENT_READ); } }
                        };
                        $BH3q = new stdClass; $AH3q->other = $BH3q; $BH3q->other = $AH3q; unset($AH3q, $BH3q);
                        $t = gc_status()['threshold'];
                        while (gc_status()['roots'] < $t - $deltaH3q) { $O = new stdClass; $O->self = $O; $O = null; }
                     };
                     $inH3q = true;
                     $okH3q = $Loop->schedule($F1, $WH3q, Poll::SCHEDULE_READ);
                     $inH3q = false;
                     $wIdH3q = (int) $WH3q;
                     $hasReadH3q = (fn () => isSet($this->reads[$wIdH3q]))->call($Loop);
                     $hasWatchH3q = (fn () => isSet($this->Watchers[$wIdH3q]))->call((fn () => $this->Kernel)->call($Loop));
                     if ($hasReadH3q && $hasWatchH3q === false) {
                        exit(71);
                     }
                     if ($hasReadH3q) {
                        fwrite($S2[1], 'W');
                        $Loop->defer(microtime(true) + 0.04, static function () use ($Loop): void { $Loop->loop = false; });
                        $Loop->loop();
                        if ($okH3q === false || $wokeH3q === false) {
                           exit(72);
                        }
                     }
                     exit(0);
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     if ((pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1) !== 0) {
                        $r29Fails[] = "h3q:$deltaH3q";
                     }
                  }
               }
               finally {
                  $Loop->destroy();
                  unset($F0);
                  if (is_resource($WH3q)) { fclose($WH3q); }
                  fclose($S2[0]); fclose($S2[1]);
               }
            }
         }
         finally {
            $WrapH3q::$OnCast = null;
            $WrapH3q::$Inner = null;
            @stream_wrapper_unregister($schemeH3q);
         }

         // (iii) R29-H4: Poll::add() if-branch gc_disable() + pre-$Old fork guard
         // (a) Single-process add(READ,$OldPkg) + add(CONNECT,null) + del(CONNECT) -> add(READ,$NewPkg) enters if-branch with $OldPkg still in $reading[$id]
         foreach ([4, 5, 6, 7, 8] as $deltaH4a) {
            $Loop = new Poll($Connections);
            $S1 = $pair();
            $S2 = $pair();
            $Loop->add($S1[0], Poll::EVENT_READ, null);
            $parentPid = getmypid();
            $childRcH4a = -1;
            $OldPkgH4 = new class($Loop, $S1, $parentPid) {
               private Poll $Loop;
               /** @var array{0:resource,1:resource} */
               private array $S1;
               private int $parentPid;
               /** @param array{0:resource,1:resource} $S1 */
               public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
               public function __destruct ()
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     if (is_resource($this->S1[0])) { fclose($this->S1[0]); }
                     exit($bad ? 77 : 0);
                  }
               }
            };
            $Loop->add($S2[0], Poll::EVENT_READ, $OldPkgH4);
            $Loop->add($S2[0], Poll::EVENT_CONNECT, null);
            $Loop->del($S2[0], Poll::EVENT_CONNECT); // unsets reads[$id] while leaving reading[$id] === $OldPkgH4
            $OldPkgH4 = null;
            $inH4a = false;
            gc_collect_cycles();
            $AH4a = new class($parentPid, $childRcH4a, $inH4a) {
               public mixed $other = null;
               private int $parentPid;
               private int $childRc;
               private bool $inH4a;
               public function __construct (int $parentPid, int &$childRc, bool &$inH4a) { $this->parentPid = $parentPid; $this->childRc = &$childRc; $this->inH4a = &$inH4a; }
               public function __destruct ()
               {
                  if ($this->inH4a === false || getmypid() !== $this->parentPid) { return; }
                  $p = pcntl_fork();
                  if ($p === 0) { return; }
                  if ($p > 0) { pcntl_waitpid($p, $st); $this->childRc = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
               }
            };
            $BH4a = new stdClass; $AH4a->other = $BH4a; $BH4a->other = $AH4a; unset($AH4a, $BH4a);
            $t = gc_status()['threshold'];
            while (gc_status()['roots'] < $t - $deltaH4a) { $O = new stdClass; $O->self = $O; $O = null; }
            $inH4a = true;
            $Loop->add($S2[0], Poll::EVENT_READ, new stdClass);
            $inH4a = false;
            if (getmypid() !== $parentPid) {
               $KCh = (fn () => $this->Kernel)->call($Loop);
               exit(($KCh->open && $KCh->pid === $parentPid) ? 77 : 0);
            }
            if ($childRcH4a !== 0 && $childRcH4a !== -1) {
               $r29Fails[] = "h4a:$deltaH4a:$childRcH4a";
            }
            gc_collect_cycles();
            $Loop->destroy();
            fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
         }
         // (b) Post-fork $Old === $payload in Poll::add() sync AND async if-branches + GC fork/re-entry into grandchild (R29-H4, R30-L5, R31-M5)
         $prevAsyncH4b = pcntl_async_signals();
         foreach ([false, true] as $asyncH4b) {
            pcntl_async_signals($asyncH4b);
            try {
               foreach ([false, true] as $throwH4b) {
                  foreach ([8, 9, 10, 11, 12, 13] as $deltaH4b) {
                     $Loop = new Poll($Connections);
                     $S1 = $pair();
                     $S2 = $pair();
                     $PkgH4b = new stdClass;
                     $Loop->add($S1[0], Poll::EVENT_READ, $PkgH4b);
                     $Loop->add($S2[0], Poll::EVENT_READ, $PkgH4b);
                     $p1 = pcntl_fork();
                     if ($p1 === 0) {
                        $c1Pid = getmypid();
                        $grandRc = -1;
                        $inH4b = false;
                        $directInAdd = false;
                        gc_collect_cycles();
                        $AH4b = new class($Loop, $S2, $c1Pid, $grandRc, $inH4b, $throwH4b, $asyncH4b, $directInAdd) {
                           public mixed $other = null;
                           private Poll $Loop;
                           /** @var array{0:resource,1:resource} */
                           private array $S2;
                           private int $c1Pid;
                           private int $grandRc;
                           private bool $inH4b;
                           private bool $doThrow;
                           private bool $asyncMode;
                           private bool $directInAdd;
                           /** @param array{0:resource,1:resource} $S2 */
                           public function __construct (Poll $Loop, array $S2, int $c1Pid, int &$grandRc, bool &$inH4b, bool $doThrow, bool $asyncMode, bool &$directInAdd)
                           {
                              $this->Loop = $Loop;
                              $this->S2 = $S2;
                              $this->c1Pid = $c1Pid;
                              $this->grandRc = &$grandRc;
                              $this->inH4b = &$inH4b;
                              $this->doThrow = $doThrow;
                              $this->asyncMode = $asyncMode;
                              $this->directInAdd = &$directInAdd;
                           }
                           public function __destruct ()
                           {
                              if ($this->inH4b === false || getmypid() !== $this->c1Pid) { return; }
                              // Only act while Poll::add() (or its callees) is still on the stack, not after add() already returned to the caller
                              $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                              $inPoll = false;
                              foreach ($trace as $frame) {
                                 if (($frame['class'] ?? '') === Poll::class) {
                                    $inPoll = true;
                                    break;
                                 }
                              }
                              if ($inPoll === false) { return; }
                              // R31-M5: on async mode with $Old === null ($doThrow === false), GC firing directly inside Poll::add()
                              // proves gc_disable() was bypassed BEFORE Guard::sync() masks a fork
                              if (
                                 $this->asyncMode
                                 && $this->doThrow === false
                                 && ($trace[1]['class'] ?? '') === Poll::class
                                 && ($trace[1]['function'] ?? '') === 'add'
                              ) {
                                 $this->directInAdd = true;
                                 $this->Loop->del($this->S2[0], Poll::EVENT_READ);

                                 return;
                              }
                              $p2 = pcntl_fork();
                              if ($p2 === 0) {
                                 if ($this->doThrow) { throw new RuntimeException('R29_H4_GC_THROW'); }

                                 return;
                              }
                              if ($p2 > 0) { pcntl_waitpid($p2, $st2); $this->grandRc = pcntl_wifexited($st2) ? pcntl_wexitstatus($st2) : -1; }
                           }
                        };
                        $BH4b = new stdClass; $AH4b->other = $BH4b; $BH4b->other = $AH4b; unset($AH4b, $BH4b);
                        $t = gc_status()['threshold'];
                        while (gc_status()['roots'] < $t - $deltaH4b) { $O = new stdClass; $O->self = $O; $O = null; }
                        $inH4b = true;
                        $okH4b = false;
                        try {
                           $okH4b = $Loop->add($S2[0], Poll::EVENT_READ, $throwH4b ? new stdClass : $PkgH4b);
                        }
                        catch (RuntimeException) {
                        }
                        $inH4b = false;
                        if (getmypid() !== $c1Pid) {
                           $KCh = (fn () => $this->Kernel)->call($Loop);
                           exit(($KCh->open && $KCh->pid === $c1Pid) ? 99 : 0);
                        }
                        if ($asyncH4b && $throwH4b === false) {
                           $id2H4b = (int) $S2[0];
                           $hasRead2 = (fn () => isSet($this->reads[$id2H4b]))->call($Loop);
                           $hasReading2 = (fn () => isSet($this->reading[$id2H4b]))->call($Loop);
                           if ($directInAdd || ($okH4b && ($hasRead2 === false || $hasReading2 === false))) {
                              exit(97);
                           }
                        }
                        exit(($grandRc === 0 || $grandRc === -1) ? 0 : 98);
                     }
                     if ($p1 > 0) {
                        pcntl_waitpid($p1, $st1);
                        if ((pcntl_wifexited($st1) ? pcntl_wexitstatus($st1) : -1) !== 0) {
                           $r29Fails[] = 'h4b:' . ($asyncH4b ? 'a' : 's') . ':' . ($throwH4b ? 't' : 'n') . ":$deltaH4b";
                        }
                     }
                     $Loop->destroy();
                     fclose($S1[0]); fclose($S1[1]); fclose($S2[0]); fclose($S2[1]);
                  }
               }
            }
            finally {
               pcntl_async_signals($prevAsyncH4b);
            }
         }

         // (iv) R29-M1: Poll::del() post-fork inside loop() must fall through to slow path so stream_close() scheduling a Fiber on $S2 is NOT stranded
         $schemeM1d = 'r29m1del' . getmypid();
         $WrapM1d = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnClose = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs) { return self::$Inner ?? false; }
            public function stream_close (): void
            {
               if (self::$OnClose !== null) {
                  $Cb = self::$OnClose;
                  self::$OnClose = null;
                  $Cb();
               }
            }
         };
         stream_wrapper_register($schemeM1d, $WrapM1d::class);
         $Loop = new Poll($Connections);
         $InnerM1d = $pair();
         $S2M1d = $pair();
         $WM1d = null;
         $childRcM1d = -1;
         $parentPidM1d = getmypid();
         try {
            $WrapM1d::$Inner = $InnerM1d[0];
            $WM1d = fopen($schemeM1d . '://w', 'r+');
            $Loop->add($S2M1d[0], Poll::EVENT_READ, null);
            $Loop->add($WM1d, Poll::EVENT_READ, null);
            $Loop->defer(microtime(true) - 0.1, static function () use ($Loop, $WrapM1d, &$WM1d, $S2M1d, $parentPidM1d, &$childRcM1d): void {
               // Inside loop() ($entered === true, awaited === 0): delete $WM1d so only Kernel::$Watchers pins it, then fork
               $Loop->del($WM1d, Poll::EVENT_READ);
               $WM1d = null;
               $p = pcntl_fork();
               if ($p === 0) {
                  $WrapM1d::$OnClose = static function () use ($Loop, $S2M1d): void {
                     $F = new Fiber(static function () use ($S2M1d): void { Fiber::suspend($S2M1d[0]); });
                     $Loop->schedule($F, $F->start(), Poll::SCHEDULE_READ);
                  };
                  $Loop->del($S2M1d[0], Poll::EVENT_READ);
                  $s2Id = (int) $S2M1d[0];
                  $hasRead = (fn () => isSet($this->reads[$s2Id]))->call($Loop);
                  $hasAwait = (fn () => isSet($this->Fibers->awaitingReads[$s2Id]))->call($Loop);
                  $awaited = (fn () => $this->Fibers->awaited)->call($Loop);
                  exit(($hasRead === false && $hasAwait === false && $awaited === 0) ? 0 : 55);
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRcM1d = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
               $Loop->loop = false;
            });
            $Loop->loop();
         }
         finally {
            $WrapM1d::$OnClose = null;
            $WrapM1d::$Inner = null;
            $Loop->destroy();
            if (is_resource($WM1d)) { fclose($WM1d); }
            @stream_wrapper_unregister($schemeM1d);
            fclose($InnerM1d[0]); fclose($InnerM1d[1]); fclose($S2M1d[0]); fclose($S2M1d[1]);
         }
         if ($childRcM1d !== 0) {
            $r29Fails[] = "m1d:$childRcM1d";
         }

         // (iv-b) R30-H1, R30-M2 & R30-L2: Poll::del() unpinned-stream pinning ($Pinned) + fast-path fallthrough
         // (1) Slow-path ($F awaited on $W, not capturing $W) with stream_close() forking (pre-$Old guard) & throwing (extracts $F, no GC leak)
         // (2) Fast-path unpinned fallthrough (unrelated $F0 awaited on $S0, no Fiber on $W) with stream_close() throwing & re-opening+forking (no PHP-1)
         $schemeL5 = 'r30delunp' . getmypid();
         $WrapL5 = new class {
            /** @var null|false|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnClose = null;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs) { return self::$Inner === null ? false : self::$Inner; }
            public function stream_close (): void
            {
               if (self::$OnClose !== null) {
                  $Cb = self::$OnClose;
                  self::$OnClose = null;
                  $Cb();
               }
            }
         };
         stream_wrapper_register($schemeL5, $WrapL5::class);
         try {
            // (1a) Slow-path $Pinned fork: inside loop() ($entered === true, pcntl_async_signals(false)), $W pinned solely by $reads[$wId] -> stream_close() forks -> $Old->__destruct() sees child-safe Kernel
            $Loop = new Poll($Connections);
            $S1L5 = $pair();
            $InnerL5 = $pair();
            $WL5 = null;
            $childRcL5Fork = -1;
            $parentPidL5 = getmypid();
            try {
               $WrapL5::$Inner = $InnerL5[0];
               $WrapL5::$OnClose = null;
               $WL5 = fopen($schemeL5 . '://slowfork', 'r+');
               $wIdL5 = (int) $WL5;
               $Loop->add($S1L5[0], Poll::EVENT_READ, null);
               $OldL5 = new class($Loop, $S1L5, $parentPidL5) {
                  private Poll $Loop;
                  /** @var array{0:resource,1:resource} */
                  private array $S1;
                  private int $parentPid;
                  /** @param array{0:resource,1:resource} $S1 */
                  public function __construct (Poll $Loop, array $S1, int $parentPid) { $this->Loop = $Loop; $this->S1 = $S1; $this->parentPid = $parentPid; }
                  public function __destruct ()
                  {
                     if (getmypid() !== $this->parentPid) {
                        $KCh = (fn () => $this->Kernel)->call($this->Loop);
                        $bad = $KCh->open && $KCh->pid === $this->parentPid;
                        if (is_resource($this->S1[0])) { fclose($this->S1[0]); }
                        exit($bad ? 64 : 0);
                     }
                  }
               };
               $Loop->add($WL5, Poll::EVENT_READ, $OldL5);
               $OldL5 = null;
               $FL5 = new Fiber(static function (): void { Fiber::suspend(); });
               $FL5->start();
               $Loop->schedule($FL5, $WL5, Poll::SCHEDULE_READ);
               $WL5 = null;
               // Drop Watchers[$wIdL5] via abandon() with $Inner=false so renew() watches $S1L5 while $W is pinned solely by $reads[$wIdL5]
               $WrapL5::$Inner = false;
               (fn () => $this->Kernel)->call($Loop)->abandon();
               $Loop->defer(microtime(true) - 0.1, static function () use ($Loop, $WrapL5, $wIdL5, $parentPidL5, &$childRcL5Fork): void {
                  $WrapL5::$OnClose = static function () use ($parentPidL5, &$childRcL5Fork): void {
                     if (getmypid() !== $parentPidL5) { return; }
                     $p = pcntl_fork();
                     if ($p === 0) { return; }
                     if ($p > 0) { pcntl_waitpid($p, $st); $childRcL5Fork = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1; }
                  };
                  $Loop->del($wIdL5, Poll::EVENT_READ); // @phpstan-ignore argument.type
                  $Loop->loop = false;
               });
               $Loop->loop();
               if (getmypid() !== $parentPidL5) {
                  exit(0);
               }
            }
            finally {
               $WrapL5::$OnClose = null;
               $WrapL5::$Inner = null;
               $Loop->destroy();
               if (is_resource($WL5)) { fclose($WL5); }
               fclose($S1L5[0]); fclose($S1L5[1]); fclose($InnerL5[0]); fclose($InnerL5[1]);
            }
            if ($childRcL5Fork !== 0) {
               $r29Fails[] = "l5_fork:$childRcL5Fork";
            }

            // (1b) Slow-path $Pinned throw (R30-M2): stream_close() throws -> awaiting Fiber MUST be extracted & released, gc_enabled() stays true
            $Loop = new Poll($Connections);
            $S1L5b = $pair();
            $InnerL5b = $pair();
            $WL5b = null;
            $caughtM2 = false;
            $gcOkM2 = false;
            $awaitOkM2 = false;
            try {
               $WrapL5::$Inner = $InnerL5b[0];
               $WrapL5::$OnClose = null;
               $WL5b = fopen($schemeL5 . '://slowthrow', 'r+');
               $wIdL5b = (int) $WL5b;
               $Loop->add($S1L5b[0], Poll::EVENT_READ, null);
               $Loop->add($WL5b, Poll::EVENT_READ, new stdClass);
               $FL5b = new Fiber(static function (): void { Fiber::suspend(); });
               $FL5b->start();
               $Loop->schedule($FL5b, $WL5b, Poll::SCHEDULE_READ);
               $WL5b = null;
               $WrapL5::$Inner = false;
               (fn () => $this->Kernel)->call($Loop)->abandon();
               $Loop->defer(microtime(true) - 0.1, static function () use ($Loop, $WrapL5, $wIdL5b, &$caughtM2, &$gcOkM2, &$awaitOkM2): void {
                  $WrapL5::$OnClose = static function (): void { throw new RuntimeException('SLOW_CLOSE_BOOM'); };
                  try {
                     $Loop->del($wIdL5b, Poll::EVENT_READ); // @phpstan-ignore argument.type
                  }
                  catch (RuntimeException $E) {
                     $caughtM2 = $E->getMessage() === 'SLOW_CLOSE_BOOM';
                  }
                  $gcOkM2 = gc_enabled();
                  $hasAwait = (fn () => isSet($this->Fibers->awaitingReads[$wIdL5b]))->call($Loop);
                  $awaited = (fn () => $this->Fibers->awaited)->call($Loop);
                  $awaitOkM2 = $hasAwait === false && $awaited === 0;
                  $Loop->loop = false;
               });
               $Loop->loop();
            }
            finally {
               $WrapL5::$OnClose = null;
               $WrapL5::$Inner = null;
               $Loop->destroy();
               if (is_resource($WL5b)) { fclose($WL5b); }
               fclose($S1L5b[0]); fclose($S1L5b[1]); fclose($InnerL5b[0]); fclose($InnerL5b[1]);
            }
            if ($caughtM2 !== true || $gcOkM2 !== true || $awaitOkM2 !== true) {
               $r29Fails[] = 'm2_throw:' . json_encode([$caughtM2, $gcOkM2, $awaitOkM2]);
            }

            // (2) Fast-path unpinned fallthrough (R30-H1, R31-L3, R31-I1): unrelated Fiber $F0 awaited on $S0, no Fiber on $W ->
            //     unpinned del($wId) on BOTH EVENT_READ and EVENT_WRITE must fall through to slow path (no GC leak on throw, no PHP-1 on re-open + fork)
            foreach ([Poll::EVENT_READ, Poll::EVENT_WRITE] as $evFlagH1) {
               foreach ([false, true] as $forkModeH1) {
                  $Loop = new Poll($Connections);
                  $S0H1u = $pair();
                  $S1H1u = $pair();
                  $S2H1u = $pair();
                  $InnerH1u = $pair();
                  $WH1u = null;
                  $childRcH1u = -1;
                  try {
                     $WrapL5::$Inner = $InnerH1u[0];
                     $WrapL5::$OnClose = null;
                     $WH1u = fopen($schemeL5 . '://fastunp', 'r+');
                     $wIdH1u = (int) $WH1u;
                     $F0H1u = new Fiber(static function () use ($S0H1u): void { Fiber::suspend($S0H1u[0]); });
                     $Loop->schedule($F0H1u, $F0H1u->start(), Poll::SCHEDULE_READ);
                     $Loop->add($S1H1u[0], Poll::EVENT_READ, null);
                     $childOwnerRef = 0;
                     $OldH1u = new class($Loop, $S2H1u, $childOwnerRef) {
                        private Poll $Loop;
                        /** @var array{0:resource,1:resource} */
                        private array $S2;
                        private int $ownerPid;
                        /** @param array{0:resource,1:resource} $S2 */
                        public function __construct (Poll $Loop, array $S2, int &$ownerPid) { $this->Loop = $Loop; $this->S2 = $S2; $this->ownerPid = &$ownerPid; }
                        public function __destruct ()
                        {
                           if ($this->ownerPid !== 0 && getmypid() !== $this->ownerPid) {
                              $KCh = (fn () => $this->Kernel)->call($this->Loop);
                              $bad = $KCh->open && $KCh->pid === $this->ownerPid;
                              if (is_resource($this->S2[0])) { fclose($this->S2[0]); }
                              exit($bad ? 99 : 0);
                           }
                        }
                     };
                     $Loop->add($WH1u, $evFlagH1, $OldH1u);
                     $OldH1u = null;
                     $WH1u = null;
                     $Loop->defer(microtime(true) - 0.1, static function () use ($Loop, $WrapL5, $S1H1u, $S2H1u, $wIdH1u, $evFlagH1, $forkModeH1, &$childOwnerRef, &$childRcH1u): void {
                        $p = pcntl_fork();
                        if ($p === 0) {
                           $c1Pid = (int) getmypid();
                           $childOwnerRef = $c1Pid;
                           $Loop->del($S1H1u[0], Poll::EVENT_READ); // abandons Kernel -> reads/writes[$wIdH1u] is sole ref to $W
                           if ($forkModeH1 === false) {
                              $WrapL5::$OnClose = static function (): void { throw new RuntimeException('FAST_CLOSE_BOOM'); };
                              $caught = false;
                              try {
                                 $Loop->del($wIdH1u, $evFlagH1); // @phpstan-ignore argument.type
                              }
                              catch (RuntimeException $E) {
                                 $caught = $E->getMessage() === 'FAST_CLOSE_BOOM';
                              }
                              exit(($caught && gc_enabled()) ? 0 : 88);
                           }
                           $grandRc = -1;
                           $WrapL5::$OnClose = static function () use ($Loop, $S2H1u, $c1Pid, &$grandRc): void {
                              if (getmypid() !== $c1Pid) { return; }
                              $Loop->add($S2H1u[0], Poll::EVENT_READ, null);
                              $p2 = pcntl_fork();
                              if ($p2 === 0) { return; }
                              if ($p2 > 0) { pcntl_waitpid($p2, $st2); $grandRc = pcntl_wifexited($st2) ? pcntl_wexitstatus($st2) : -1; }
                           };
                           $Loop->del($wIdH1u, $evFlagH1); // @phpstan-ignore argument.type
                           if (getmypid() !== $c1Pid) {
                              $KCh = (fn () => $this->Kernel)->call($Loop);
                              exit(($KCh->open && $KCh->pid === $c1Pid) ? 97 : 0);
                           }
                           exit($grandRc === 0 ? 0 : 98);
                        }
                        if ($p > 0) {
                           pcntl_waitpid($p, $st);
                           $childRcH1u = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                        }
                        $Loop->loop = false;
                     });
                     $Loop->loop();
                  }
                  finally {
                     $WrapL5::$OnClose = null;
                     $WrapL5::$Inner = null;
                     $Loop->destroy();
                     if (is_resource($WH1u)) { fclose($WH1u); }
                     fclose($S0H1u[0]); fclose($S0H1u[1]); fclose($S1H1u[0]); fclose($S1H1u[1]);
                     fclose($S2H1u[0]); fclose($S2H1u[1]); fclose($InnerH1u[0]); fclose($InnerH1u[1]);
                  }
                  if ($childRcH1u !== 0) {
                     $r29Fails[] = 'r30_h1:' . ($evFlagH1 === Poll::EVENT_WRITE ? 'w' : 'r') . ':' . ($forkModeH1 ? 'fork' : 'throw') . ":$childRcH1u";
                  }
               }
            }
         }
         finally {
            $WrapL5::$OnClose = null;
            $WrapL5::$Inner = null;
            @stream_wrapper_unregister($schemeL5);
         }

         // (v) R29-M8 & R29-L2: Kernel::confirm() contract + Fibers::queue() fail-closed / open=false / Admit-return fork guard
         $LoopC = new Poll($Connections);
         $SC = $pair();
         $SClosedC = $pair();
         $KC = (fn () => $this->Kernel)->call($LoopC);
         $LoopC->add($SC[0], Poll::EVENT_READ, null);
         $scId = (int) $SC[0];
         // Flush initial add() dirty bit so confirm() widening READ -> WRITE transitions dirty[$scId] from false -> true
         $LoopC->defer(microtime(true) + 0.001, static function () use ($LoopC): void { $LoopC->loop = false; });
         $LoopC->loop();
         $LoopC->loop = true;
         $pidOut = 0;
         // 1. Invalid flag rejected (R29-L2)
         $confBadFlag = $KC->confirm($scId, 999, $pidOut);
         // 2. READ-watched descriptor confirmed for EVENT_WRITE -> true, sets dirty[$id], populates $entryPid, wakes write Fiber (R29-M8)
         $dirtyBeforeW = isSet($KC->dirty[$scId]);
         $confWiden = $KC->confirm($scId, Poll::EVENT_WRITE, $pidOut);
         $dirtyAfterW = isSet($KC->dirty[$scId]);
         $wWokeC = false;
         $FWriteC = new Fiber(static function () use ($SC, &$wWokeC): void { Fiber::suspend($SC[0]); $wWokeC = true; });
         $okWSchedule = $LoopC->schedule($FWriteC, $FWriteC->start(), Poll::SCHEDULE_WRITE);
         $LoopC->defer(microtime(true) + 0.04, static function () use ($LoopC): void { $LoopC->loop = false; });
         $LoopC->loop();
         // 3. Inactive watcher after fclose() -> confirm() returns false (R29-M8)
         $LoopC->add($SClosedC[0], Poll::EVENT_READ, null);
         $closedId = (int) $SClosedC[0];
         fclose($SClosedC[0]);
         $confInactive = $KC->confirm($closedId, Poll::EVENT_READ, $pidOut);
         // 4. PID mismatch after fork -> confirm() returns false (R29-M8)
         $pConf = pcntl_fork();
         if ($pConf === 0) {
            $pidChild = 0;
            $res = $KC->confirm($scId, Poll::EVENT_READ, $pidChild);
            exit(($res === false && $pidChild === 0) ? 0 : 75);
         }
         $confForkRc = -1;
         if ($pConf > 0) {
            pcntl_waitpid($pConf, $stC);
            $confForkRc = pcntl_wifexited($stC) ? pcntl_wexitstatus($stC) : -1;
         }
         $LoopC->destroy();
         unset($FWriteC);
         fclose($SC[0]); fclose($SC[1]); fclose($SClosedC[1]);
         if (
            $confBadFlag !== false
            || $dirtyBeforeW !== false
            || $confWiden !== true
            || $dirtyAfterW !== true
            || $pidOut !== getmypid()
            || $okWSchedule !== true
            || $wWokeC !== true
            || $confInactive !== false
            || $confForkRc !== 0
         ) {
            $r29Fails[] = 'confirm:' . json_encode([$confBadFlag, $dirtyBeforeW, $confWiden, $dirtyAfterW, $pidOut === getmypid(), $okWSchedule, $wWokeC, $confInactive, $confForkRc]);
         }

         // 5. Fibers::queue() 8-pass exhaustion fail-closed, $Confirm !== null && $State->open === false, and Admit-return fork guard (R29-M8)
         $SQ = $pair();
         $sqId = (int) $SQ[0];
         $qReads = [];
         $qWrites = [];
         $qConn = [];
         $qReadP = [];
         $qWriteP = [];
         // (a) 8-pass exhaustion -> Dirty + Drop + returns false, zero seating
         $StQ1 = new State;
         $StQ1->open = true;
         $StQ1->pid = (int) getmypid();
         $qDirty1 = 0;
         $qDrop1 = 0;
         $qPasses1 = 0;
         $FibQ1 = new Fibers(
            State: $StQ1,
            Admit: static function (mixed $S, int $f, bool &$u, int &$p) use ($StQ1, &$qPasses1): bool {
               $qPasses1++;
               $StQ1->mutations++;

               return true;
            },
            Dirty: static function (int $id) use (&$qDirty1): void { $qDirty1++; },
            Drop: static function (int $id) use (&$qDrop1): void { $qDrop1++; },
            Guard: static function (): void {},
            Running: static function (): bool { return true; },
            Evict: static function (): void {},
            Confirm: static function (int $id, int $f, int &$p): bool { return false; },
         );
         $FQ1 = new Fiber(static function () use ($SQ): void { Fiber::suspend($SQ[0]); });
         $FQ1->start();
         $okQ1 = $FibQ1->schedule($FQ1, $SQ[0], Poll::SCHEDULE_READ, $qReads, $qWrites, $qConn, $qReadP, $qWriteP);
         // (b) $Confirm !== null && $State->open === false after Admit -> returns false without seating or Drop
         $StQ2 = new State;
         $StQ2->open = true;
         $StQ2->pid = (int) getmypid();
         $qDrop2 = 0;
         $FibQ2 = new Fibers(
            State: $StQ2,
            Admit: static function (mixed $S, int $f, bool &$u, int &$p) use ($StQ2): bool {
               $StQ2->open = false;

               return true;
            },
            Dirty: static function (int $id): void {},
            Drop: static function (int $id) use (&$qDrop2): void { $qDrop2++; },
            Guard: static function (): void {},
            Running: static function (): bool { return true; },
            Evict: static function (): void {},
            Confirm: static function (int $id, int $f, int &$p): bool { return false; },
         );
         $FQ2 = new Fiber(static function () use ($SQ): void { Fiber::suspend($SQ[0]); });
         $FQ2->start();
         $okQ2 = $FibQ2->schedule($FQ2, $SQ[0], Poll::SCHEDULE_READ, $qReads, $qWrites, $qConn, $qReadP, $qWriteP);
         // (c) Direct Fibers::queue() Admit-return try/finally fork guard -> child invokes Guard() immediately after Admit forks
         $StQ3 = new State;
         $StQ3->open = true;
         $StQ3->pid = (int) getmypid();
         $parentPidQ3 = (int) getmypid();
         $childRcQ3 = -1;
         $qGuarded3 = false;
         $FibQ3 = new Fibers(
            State: $StQ3,
            Admit: static function (mixed $S, int $f, bool &$u, int &$p) use ($parentPidQ3, &$childRcQ3): bool {
               if (getmypid() === $parentPidQ3) {
                  $pid = pcntl_fork();
                  if ($pid === 0) {
                     return true;
                  }
                  if ($pid > 0) {
                     pcntl_waitpid($pid, $st);
                     $childRcQ3 = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
                  }
               }

               return true;
            },
            Dirty: static function (int $id): void {},
            Drop: static function (int $id): void {},
            Guard: static function () use ($StQ3, &$qGuarded3): void {
               $qGuarded3 = true;
               $StQ3->open = false;
               $StQ3->pid = 0;
            },
            Running: static function (): bool { return true; },
            Evict: static function (): void {},
            Confirm: static function (int $id, int $f, int &$p): bool { return false; },
         );
         $FQ3 = new Fiber(static function () use ($SQ): void { Fiber::suspend($SQ[0]); });
         $FQ3->start();
         $okQ3 = $FibQ3->schedule($FQ3, $SQ[0], Poll::SCHEDULE_READ, $qReads, $qWrites, $qConn, $qReadP, $qWriteP);
         if (getmypid() !== $parentPidQ3) {
            exit(($qGuarded3 === true && $StQ3->open === false && $okQ3 === false) ? 0 : 76);
         }
         unset($FQ1, $FQ2, $FQ3);
         fclose($SQ[0]); fclose($SQ[1]);
         if (
            $okQ1 !== false || $qPasses1 !== 8 || $qDirty1 !== 1 || $qDrop1 !== 1 || isSet($FibQ1->awaitingReads[$sqId])
            || $okQ2 !== false || $qDrop2 !== 0 || isSet($FibQ2->awaitingReads[$sqId])
            || $childRcQ3 !== 0
         ) {
            $r29Fails[] = 'queue:' . json_encode([$okQ1, $qPasses1, $qDirty1, $qDrop1, isSet($FibQ1->awaitingReads[$sqId]), $okQ2, $qDrop2, isSet($FibQ2->awaitingReads[$sqId]), $childRcQ3]);
         }

         $results['r29_regressions'] = $r29Fails === [] ? true : $r29Fails;

         return $results;
      }, 30.0);
      $r25Observed = json_encode($R25Fork);

      yield assert(
         assertion: $R25Fork['end'] === 'done'
            && $R25Fork['report'] === [
               'r25_h1_flush_gc_lease' => true,
               'r25_h4_check_throw_guard' => true,
               'r25_h10_h13_dispatch_read_gc' => true,
               'r25_h11_drop_gc_guard' => true,
               'r25_h12_reap_return_gc' => true,
               'r25_h14_reject_gc_guard' => true,
               'r25_m8_timeout_drop' => true,
               'r26_h2_h3_check_isactive' => true,
               'r26_h5_bulk_read_drain_after_fork_renew' => true,
               'r26_h6_fibers_finally_multi_drop' => true,
               'r26_h7_interrupt_early_return_gc' => true,
               'r27_h5_schedule_admit_gc' => true,
               'r27_h6_tick_first_timers_gc' => true,
               'r27_m3_step_finally_exception' => true,
               'r28_regressions' => true,
               'r29_regressions' => true,
            ],
         description: "Round 25–29 fork-safety, GC-lease & teardown regressions hold — observed: {$r25Observed}"
      );

   }
);
