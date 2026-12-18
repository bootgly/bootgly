<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * `destroy()` empties the reactor: descriptors, the kernel context, timers,
 * recurring timers, parked Fibers (never resumed by it) and trapped signals
 * (put back). A reactor reused after it admits into a fresh kernel context.
 */
return new Test(
   description: 'Poll: destroy() empties every set, drops the kernel context and restores trapped signals; reuse starts fresh',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Reader = new class {
         public int $bytes = 0;
         public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
      };
      $a = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $b = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($a === false || $b === false) {
         throw new RuntimeException('Could not create a socket pair.');
      }
      $state = static fn (Poll $Loop): array => (function (): array {
         $Kernel = (fn (): array => [
            'Watchers' => count($this->Watchers),
         ])->call($this->Kernel);
         $Timers = (fn (): array => [
            'Timers' => count($this->Timers) + count($this->MonotonicTimers),
            'Repeaters' => count($this->Repeaters),
         ])->call($this->Timers);
         $Fibers = (fn (): array => [
            'awaiting' => count($this->awaitingReads) + count($this->awaitingWrites),
            'Deadlines' => $this->Deadlines->count(),
            'staleDeadlines' => $this->staleDeadlines,
            'Fibers' => count($this->Fibers),
         ])->call($this->Fibers);

         return [
            'reads' => count($this->reads),
            'writes' => count($this->writes),
            'Watchers' => $Kernel['Watchers'],
            'Timers' => $Timers['Timers'],
            'Repeaters' => $Timers['Repeaters'],
            'awaiting' => $Fibers['awaiting'],
            'Deadlines' => $Fibers['Deadlines'],
            'staleDeadlines' => $Fibers['staleDeadlines'],
            'inspected' => $this->inspected,
            'Fibers' => $Fibers['Fibers'],
            'Handlers' => count($this->Handlers),
         ];
      })->call($Loop);

      $prior = pcntl_signal_get_handler(SIGUSR2);
      $Loop = new Poll($Connections);
      try {
         // @ Fill every part of the reactor
         $Loop->add($a[0], Poll::EVENT_READ, $Reader);
         $Loop->add($a[0], Poll::EVENT_WRITE, $Reader);
         $Loop->defer(microtime(true) + 60, fn () => null);
         $Loop->defer((int) hrtime(true) + 60_000_000_000, fn () => null);
         $Loop->repeat(60.0, fn () => null);
         $Loop->trap(SIGUSR2, fn (int $signal) => null);
         $after = false;
         $Parked = new Fiber(function () use ($b, &$after): void {
            Fiber::suspend(Readiness::read($b[0], microtime(true) + 60));
            $after = true;
         });
         $Loop->schedule($Parked, $Parked->start());
         // ! Tighten $b[0]'s deadline so $staleDeadlines >= 1 and $Deadlines->count() >= 2
         $Tighter = new Fiber(function () use ($b, &$after): void {
            Fiber::suspend(Readiness::read($b[0], microtime(true) + 30));
            $after = true;
         });
         $Loop->schedule($Tighter, $Tighter->start());
         // ! Schedule a tick-based Fiber so $filled['Fibers'] === 1 before destroy()
         $TickFiber = new Fiber(function () use (&$after): void {
            Fiber::suspend();
            $after = true;
         });
         $Loop->schedule($TickFiber, $TickFiber->start());
         // ! Run sweep() while $b[0] is awaited so $this->inspected > 0 before destroy()
         (function (): void {
            $this->sweep();
         })->call($Loop);
         $filled = $state($Loop);

         $Loop->destroy();
         $emptied = $state($Loop);
         $restored = pcntl_signal_get_handler(SIGUSR2) === $prior;

         yield assert(
            // ! The awaited socket is watched too: two descriptors, one of them both ways
            assertion: $filled['reads'] === 2 && $filled['writes'] === 1 && $filled['Watchers'] === 2
               && $filled['Timers'] === 2 && $filled['Repeaters'] === 1
               && $filled['awaiting'] === 1 && $filled['Handlers'] === 1 && $filled['Fibers'] === 1
               && $filled['Deadlines'] >= 2 && $filled['staleDeadlines'] >= 1 && $filled['inspected'] > 0,
            description: 'Precondition: every part of the reactor holds something — observed: ' . json_encode($filled)
         );
         yield assert(
            assertion: array_filter($emptied, static fn (int $v): bool => $v !== 0) === []
               && $Loop->Backend === null && $Loop->loop === false
               && $Loop->parked === 0 && $restored && $after === false,
            description: 'destroy() empties every set, drops the context, restores the signal and resumes no parked Fiber — observed: '
               . json_encode($emptied + ['restored' => $restored, 'resumed' => $after])
         );

         // @ Reused: a fresh kernel context serves the next admission
         $Loop->loop = true;
         $readmitted = $Loop->add($a[0], Poll::EVENT_READ, $Reader);
         $backend = $Loop->Backend;
         fwrite($a[1], 'again');
         $Loop->repeat(0.002, function () use ($Reader, $Loop): void {
            if ($Reader->bytes === 5) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1, fn () => $Loop->destroy());
         $Loop->loop();

         yield assert(
            assertion: $readmitted === true && $backend !== null && $Reader->bytes === 5,
            description: "A destroyed reactor admits again and serves — observed admitted "
               . var_export($readmitted, true) . ", bytes {$Reader->bytes}"
         );
      }
      finally {
         $Loop->destroy();
         pcntl_signal(SIGUSR2, $prior);
         foreach ([$a, $b] as $Pair) {
            fclose($Pair[0]);
            fclose($Pair[1]);
         }
      }
   }
);
