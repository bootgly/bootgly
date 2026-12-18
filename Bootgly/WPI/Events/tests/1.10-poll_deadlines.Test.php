<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * The kernel wait takes a `Time\Duration`, which refuses what does not fit:
 * the loop bounds every wait by `HORIZON`, so a timer or an awaited read due
 * in centuries — or at `PHP_INT_MAX` nanoseconds — never makes the wait
 * throw, and `repeat()` accepts the horizon itself. Alone, a far deadline is
 * the wait itself: it must block, neither throw nor return at once.
 */
return new Test(
   description: 'Poll: far deadlines (wall, monotonic, awaited reads, the horizon) never make the kernel wait throw or spin',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('Could not create a socket pair.');
      }
      $Reader = new class {
         public function reading ($Socket): void { @fread($Socket, 64); }
      };

      $Loop = new Poll($Connections);
      $fired = 0;
      $Thrown = null;
      try {
         // ! A registered socket: the loop waits in the kernel
         $Loop->add($Pair[0], Poll::EVENT_READ, $Reader);
         $Loop->defer(microtime(true) + 1e12, function () use (&$fired): void { $fired++; });
         $Loop->defer(PHP_INT_MAX, function () use (&$fired): void { $fired++; });
         $Loop->repeat(Poll::HORIZON, function () use (&$fired): void { $fired++; });
         $Waiting = new Fiber(function () use ($Pair): void {
            Fiber::suspend(Readiness::read($Pair[1], 1e300));
         });
         $Loop->schedule($Waiting, $Waiting->start());
         // ! The only near deadline stops the loop
         $Loop->defer(microtime(true) + 0.05, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $started = microtime(true);
         $Loop->loop();
         $elapsed = (microtime(true) - $started) * 1000;
      }
      catch (Throwable $Throwable) {
         $Thrown = $Throwable;
         $elapsed = -1;
      }
      finally {
         $Loop->destroy();
         fclose($Pair[0]);
         fclose($Pair[1]);
      }

      yield assert(
         assertion: $Thrown === null && $fired === 0 && $elapsed >= 45 && $elapsed < 500,
         description: sprintf(
            'The loop waits on its nearest deadline and nothing far fires or throws — observed %s, fired %d, %.1f ms',
            $Thrown === null ? 'no throwable' : $Thrown::class . ': ' . $Thrown->getMessage(),
            $fired,
            $elapsed
         )
      );

      // ---
      // @ One far deadline and nothing nearer: it alone bounds the kernel
      //   wait. A trapped SIGALRM ends each leg after a second
      if (function_exists('pcntl_alarm') === false) {
         yield new Assertion(description: 'pcntl_alarm() is unavailable: a lone far deadline is not measured')->skip();

         return;
      }
      $alone = static function (Closure $Arm) use ($Connections): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }

         $Loop = new Poll($Connections);
         $fired = 0;
         $alarms = 0;
         $thrown = null;
         $Before = getrusage();
         try {
            $Arm($Loop, $Pair, $fired);
            $Loop->trap(SIGALRM, function () use ($Loop, &$alarms): void {
               $alarms++;
               $Loop->loop = false;
            });
            pcntl_alarm(1);
            $Loop->loop();
         }
         catch (Throwable $Throwable) {
            $origin = $Throwable::class;
            $thrown = "{$origin}: {$Throwable->getMessage()}";
         }
         finally {
            // ! Before the trap goes: a pending alarm would end the runner
            pcntl_alarm(0);
            $Loop->destroy();
            fclose($Pair[0]);
            fclose($Pair[1]);
         }
         $After = getrusage();
         $spent = ($After['ru_utime.tv_sec'] - $Before['ru_utime.tv_sec'])
            + ($After['ru_utime.tv_usec'] - $Before['ru_utime.tv_usec']) / 1e6
            + ($After['ru_stime.tv_sec'] - $Before['ru_stime.tv_sec'])
            + ($After['ru_stime.tv_usec'] - $Before['ru_stime.tv_usec']) / 1e6;

         // :
         return ['thrown' => $thrown, 'fired' => $fired, 'alarms' => $alarms, 'spent' => round($spent, 3)];
      };

      // ! A watched socket and one wall-clock timer, 1e10 s away
      $Timer = $alone(static function (Poll $Loop, array $Pair, int &$fired) use ($Reader): void {
         $Loop->add($Pair[0], Poll::EVENT_READ, $Reader);
         $Loop->defer(microtime(true) + 1e10, function () use (&$fired): void { $fired++; });
      });
      // ! A Fiber awaiting a read until 1e300: its socket is the only one watched
      $Await = $alone(static function (Poll $Loop, array $Pair, int &$fired): void {
         $Waiting = new Fiber(function () use ($Pair, &$fired): void {
            Fiber::suspend(Readiness::read($Pair[1], 1e300));
            $fired++;
         });
         $Loop->schedule($Waiting, $Waiting->start());
      });

      foreach (['a wall-clock timer 1e10 s away' => $Timer, 'a read awaited until 1e300' => $Await] as $deadline => $Outcome) {
         $observed = json_encode($Outcome);

         yield assert(
            assertion: $Outcome['thrown'] === null
               && $Outcome['fired'] === 0
               && $Outcome['alarms'] === 1
               && $Outcome['spent'] < 0.1,
            description: "Alone, {$deadline} bounds the kernel wait: no throw, no early run and no spin until the alarm — observed: {$observed}"
         );
      }

      // ---
      // @ expire() mid-batch stop ($Loop->loop = false) restores unvisited live due
      //   deadlines back to the min-heap so restarting loop() wakes them cleanly
      $P1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $P2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($P1 === false || $P2 === false) {
         throw new RuntimeException('Could not create socket pairs.');
      }
      $Loop = new Poll($Connections);
      $order = [];
      try {
         $dueAt = microtime(true) + 0.01;
         $F1 = new Fiber(static function () use ($P1, $dueAt, $Loop, &$order): void {
            Fiber::suspend(Readiness::read($P1[0], $dueAt));
            $order[] = 'F1';
            $Loop->loop = false;
         });
         $F2 = new Fiber(static function () use ($P2, $dueAt, $Loop, &$order): void {
            Fiber::suspend(Readiness::read($P2[0], $dueAt));
            $order[] = 'F2';
            $Loop->loop = false;
         });
         $Loop->schedule($F1, $F1->start());
         $Loop->schedule($F2, $F2->start());

         $Loop->defer(microtime(true) + 0.5, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $afterFirst = $order;

         // @ Restart: the unvisited co-due deadline must still be in the heap and fire immediately
         $Loop->loop = true;
         $Loop->defer(microtime(true) + 0.5, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $afterSecond = $order;
      }
      finally {
         $Loop->destroy();
         fclose($P1[0]);
         fclose($P1[1]);
         fclose($P2[0]);
         fclose($P2[1]);
      }

      yield assert(
         assertion: count($afterFirst) === 1 && count($afterSecond) === 2 && array_diff(['F1', 'F2'], $afterSecond) === [],
         description: 'expire() mid-batch loop=false restores unvisited live due deadlines to the min-heap for restart — observed: '
            . json_encode(['first' => $afterFirst, 'second' => $afterSecond])
      );
   }
);
