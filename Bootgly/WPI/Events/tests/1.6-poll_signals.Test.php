<?php

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * A signal that arrives while the loop blocks in the kernel wait (`Io\Poll`
 * throws there, it never returns early) runs its trapped handler once and the
 * loop goes on. `untrap()` and `destroy()` put back what the signal did
 * before; a signal held by one loop is refused to another, and the signals a
 * process cannot catch are refused.
 */
return new Test(
   description: 'Poll: a signal mid-wait reaches its handler and the loop survives; untrap/destroy restore the disposition',
   skip: class_exists(Context::class) === false
      && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1'
      || function_exists('pcntl_alarm') === false,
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

      // @ SIGALRM during a blocking kernel wait
      $prior = pcntl_signal_get_handler(SIGALRM);
      $Loop = new Poll($Connections);
      try {
         $Loop->add($Pair[0], Poll::EVENT_READ, $Reader);
         $Signals = [];
         $Loop->trap(SIGALRM, function (int $signal) use (&$Signals): void { $Signals[] = $signal; });
         pcntl_alarm(1);
         $Loop->defer(microtime(true) + 1.3, fn () => $Loop->destroy());
         $started = microtime(true);
         $Loop->loop();
         $elapsed = microtime(true) - $started;
      }
      finally {
         pcntl_alarm(0);
         $Loop->destroy();
      }
      $restored = pcntl_signal_get_handler(SIGALRM) === $prior;

      yield assert(
         assertion: $Signals === [SIGALRM] && $elapsed > 1.2 && $restored,
         description: sprintf(
            'The handler runs once, the loop reaches its own stop, destroy() restores SIGALRM — observed %s, %.2f s, restored %s',
            json_encode($Signals),
            $elapsed,
            var_export($restored, true)
         )
      );

      // @ untrap(): the handler from before comes back; another loop is refused meanwhile
      $priorUsr2 = pcntl_signal_get_handler(SIGUSR2);
      $Previous = function (int $signal): void {};
      pcntl_signal(SIGUSR2, $Previous);
      $Holder = new Poll($Connections);
      $Other = new Poll($Connections);
      try {
         $Holder->trap(SIGUSR2, fn (int $signal) => null);
         $installed = pcntl_signal_get_handler(SIGUSR2) !== $Previous;
         $refused = false;
         try {
            $Other->trap(SIGUSR2, fn (int $signal) => null);
         }
         catch (LogicException) {
            $refused = true;
         }
         $released = $Holder->untrap(SIGUSR2);
         $again = $Holder->untrap(SIGUSR2);
         $back = pcntl_signal_get_handler(SIGUSR2) === $Previous;
      }
      finally {
         $Holder->destroy();
         $Other->destroy();
         pcntl_signal(SIGUSR2, $priorUsr2);
      }

      yield assert(
         assertion: $installed && $refused && $released && $again === false && $back,
         description: 'trap() installs, a second loop is refused, untrap() restores once — observed: '
            . json_encode([$installed, $refused, $released, $again, $back])
      );

      // @ Signals a process cannot catch
      $uncatchable = 0;
      foreach ([SIGKILL, SIGSTOP, 0] as $signal) {
         try {
            $Other->trap($signal, fn (int $signal) => null);
         }
         catch (InvalidArgumentException) {
            $uncatchable++;
         }
      }

      yield assert(
         assertion: $uncatchable === 3,
         description: "SIGKILL, SIGSTOP and 0 are refused — observed {$uncatchable} of 3"
      );

      fclose($Pair[0]);
      fclose($Pair[1]);
   }
);
