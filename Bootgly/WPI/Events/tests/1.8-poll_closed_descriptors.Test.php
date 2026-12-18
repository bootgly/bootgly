<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Closing a watched stream removes it from the kernel without a word. A Fiber
 * awaiting it is released on the next pass (not at its deadline); a
 * persistent owner closed without `del()` leaves the sets within one sweep
 * (1 024 passes).
 */
return new Test(
   description: 'Poll: a closed awaited socket releases its Fiber at once; a closed persistent owner is swept',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Reader = new class {
         public function reading ($Socket): void { @fread($Socket, 64); }
      };
      $Pairs = [];
      $pair = static function () use (&$Pairs): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         $Pairs[] = $Pair;

         return $Pair;
      };

      try {
         // @ Awaited socket closed by another callback
         $Loop = new Poll($Connections);
         [$a] = $pair();
         $resumed = null;
         $Fiber = new Fiber(function () use ($a, &$resumed): void {
            Fiber::suspend(Readiness::read($a, microtime(true) + 2));
            $resumed = microtime(true);
         });
         $Loop->schedule($Fiber, $Fiber->start());
         $closed = 0.0;
         $Loop->defer(microtime(true) + 0.02, function () use ($a, &$closed): void {
            fclose($a);
            $closed = microtime(true);
         });
         $Loop->repeat(0.005, function () use (&$resumed, $Loop): void {
            if ($resumed !== null) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 3, fn () => $Loop->destroy());
         $Loop->loop();
         $latency = $resumed === null ? null : ($resumed - $closed) * 1000;

         yield assert(
            assertion: $latency !== null && $latency < 50,
            description: 'The Fiber is released within a pass of the close, not at its 2 s deadline — observed: '
               . ($latency === null ? 'never' : sprintf('%.1f ms', $latency))
         );

         // @ Persistent owner closed without del(): swept within 1 024 passes.
         //   A tick Fiber keeps the waits non-blocking and counts the passes
         $Loop = new Poll($Connections);
         [$c] = $pair();
         [$k] = $pair();
         $Loop->add($c, Poll::EVENT_READ, $Reader);
         // ! A live descriptor keeps the loop waiting on the kernel
         $Loop->add($k, Poll::EVENT_READ, $Reader);
         fclose($c);
         $Seen = [];
         $Counter = new Fiber(function () use (&$Seen, $Loop): void {
            for ($pass = 1; $pass <= 1100; $pass++) {
               if ($pass === 2 || $pass === 1100) {
                  $Seen[$pass] = count((fn () => $this->reads)->call($Loop));
               }
               Fiber::suspend();
            }
            $Loop->loop = false;
         });
         $Loop->schedule($Counter, $Counter->start());
         $Loop->defer(microtime(true) + 5, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: ($Seen[2] ?? null) === 2 && ($Seen[1100] ?? null) === 1,
            description: 'The closed owner stays until the sweep, then leaves the sets — observed: ' . json_encode($Seen)
         );

         // @ Write-side awaited socket closed: inspect() releases its Fiber promptly
         $Loop = new Poll($Connections);
         [$wSock, $wPeer] = $pair();
         stream_set_blocking($wSock, false);
         stream_set_blocking($wPeer, false);
         // ! Fill send buffer so $wSock is NOT immediately writable before close
         $chunk = str_repeat('x', 8192);
         while (@fwrite($wSock, $chunk) > 0) {
         }
         $writeResumed = null;
         $WriteFiber = new Fiber(function () use ($wSock, &$writeResumed): void {
            Fiber::suspend(Readiness::write($wSock, microtime(true) + 2));
            $writeResumed = microtime(true);
         });
         $Loop->schedule($WriteFiber, $WriteFiber->start());
         $writeClosed = 0.0;
         $Loop->defer(microtime(true) + 0.02, function () use ($wSock, &$writeClosed): void {
            fclose($wSock);
            $writeClosed = microtime(true);
         });
         $Loop->repeat(0.005, function () use (&$writeResumed, $Loop): void {
            if ($writeResumed !== null) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 3, fn () => $Loop->destroy());
         $Loop->loop();
         $writeLatency = $writeResumed === null ? null : ($writeResumed - $writeClosed) * 1000;

         yield assert(
            assertion: $writeLatency !== null && $writeLatency < 50,
            description: 'A closed write-awaited socket releases its Fiber within a pass, not at its 2 s deadline — observed: '
               . ($writeLatency === null ? 'never' : sprintf('%.1f ms', $writeLatency))
         );

         // @ Write-side persistent owner closed without del(): swept within SWEEP passes
         $Writer = new class {
            public function writing ($Socket): void {}
         };
         $Loop = new Poll($Connections);
         [$wc, $wcPeer] = $pair();
         [$wk, $wkPeer] = $pair();
         stream_set_blocking($wc, false);
         stream_set_blocking($wk, false);
         while (@fwrite($wk, $chunk) > 0) {
         }
         $Loop->add($wc, Poll::EVENT_WRITE, $Writer);
         $Loop->add($wk, Poll::EVENT_WRITE, $Writer);
         fclose($wc);
         $SeenWrite = [];
         $WriteCounter = new Fiber(function () use (&$SeenWrite, $Loop): void {
            for ($pass = 1; $pass <= 1100; $pass++) {
               if ($pass === 2 || $pass === 1100) {
                  $SeenWrite[$pass] = count((fn () => $this->writes)->call($Loop));
               }
               Fiber::suspend();
            }
            $Loop->loop = false;
         });
         $Loop->schedule($WriteCounter, $WriteCounter->start());
         $Loop->defer(microtime(true) + 5, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: ($SeenWrite[2] ?? null) === 2 && ($SeenWrite[1100] ?? null) === 1,
            description: 'A closed persistent write owner is swept within SWEEP passes — observed: ' . json_encode($SeenWrite)
         );

         // @ Closed POSIX pipe (EOF -> Event::HangUp without Event::Read on Linux epoll):
         //   Poll::loop() still dispatches the reader so it observes EOF instead of spinning
         $Proc = proc_open(
            [PHP_BINARY, '-r', 'exit(0);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes
         );
         if (is_resource($Proc)) {
            fclose($Pipes[0]);
            fclose($Pipes[2]);
            stream_set_blocking($Pipes[1], false);
            $Loop = new Poll($Connections);
            $eofSeen = false;
            $PipeReader = new class ($Loop, $eofSeen) {
               // * Data
               private Poll $Loop;
               private bool $eofSeen;

               public function __construct (Poll $Loop, bool &$eofSeen)
               {
                  $this->Loop = $Loop;
                  $this->eofSeen = &$eofSeen;
               }
               public function reading ($Socket): void
               {
                  @fread($Socket, 64);
                  if (feof($Socket)) {
                     $this->eofSeen = true;
                     $this->Loop->del($Socket, Poll::EVENT_READ);
                     $this->Loop->loop = false;
                  }
               }
            };
            $Loop->add($Pipes[1], Poll::EVENT_READ, $PipeReader);
            $Loop->defer(microtime(true) + 2, fn () => $Loop->destroy());
            $Loop->loop();
            $Loop->destroy();
            fclose($Pipes[1]);
            proc_close($Proc);

            yield assert(
               assertion: $eofSeen === true,
               description: 'A closed POSIX pipe triggering Event::HangUp dispatches the read handler so EOF is observed'
            );
         }

         // @ >64 (INSPECT_DIRECT) awaited sockets: closing one during the inspect()
         //   cooldown still wakes its Fiber right after the cooldown instead of hanging
         $Loop = new Poll($Connections);
         $crowdPairs = [];
         $victimResumed = null;
         for ($i = 0; $i < 70; $i++) {
            $cp = $pair();
            $crowdPairs[] = $cp;
            $idx = $i;
            $F = new Fiber(function () use ($cp, $idx, &$victimResumed, $Loop): void {
               // Untimed wait: without cooldown wait-bounding this would block forever
               Fiber::suspend(Readiness::read($cp[0]));
               if ($idx === 1) {
                  $victimResumed = microtime(true);
                  $Loop->loop = false;
               }
            });
            $Loop->schedule($F, $F->start());
         }
         $triggerClosed = 0.0;
         // Trigger socket 0 immediately after pass 1 stamps $this->inspected, then close socket 1
         $Loop->defer(microtime(true) + 0.002, function () use ($crowdPairs, &$triggerClosed): void {
            fclose($crowdPairs[1][0]);
            $triggerClosed = microtime(true);
         });
         $Loop->defer(microtime(true) + 1.0, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();
         $crowdLatency = $victimResumed === null ? null : ($victimResumed - $triggerClosed) * 1000;

         yield assert(
            assertion: $crowdLatency !== null && $crowdLatency < 250,
            description: 'With >64 untimed awaited sockets, closing one mid-cooldown still releases its Fiber promptly — observed: '
               . ($crowdLatency === null ? 'never' : sprintf('%.1f ms', $crowdLatency))
         );
      }
      finally {
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $Stream) {
               if (is_resource($Stream)) {
                  fclose($Stream);
               }
            }
         }
      }
   }
);
