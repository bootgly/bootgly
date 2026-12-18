<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;


/**
 * Without `Io\Poll` (PHP < 8.6) the loop refuses to exist, with a message that
 * names the requirement; with it, the kernel context is created on the first
 * admission, `EVENT_EXCEPT` is refused (Select reports out-of-band data, Io\Poll
 * has no such event) and `del()` takes a descriptor out of the kernel set:
 * outside a loop at once — a parked watcher would keep the caller's stream
 * open — and inside one before the next wait, narrowing a watcher to the
 * interest left, so readiness on what was deleted never spins the loop.
 */
return new Test(
   description: 'Poll: refused without Io\Poll; with it, the kernel context is created on the first admission and add/del keep the sets',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };

      // ? PHP < 8.6: the constructor names the requirement
      if (class_exists(Context::class) === false) {
         $message = null;
         try {
            new Poll($Connections);
         }
         catch (LogicException $Exception) {
            $message = $Exception->getMessage();
         }

         yield assert(
            assertion: getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
            description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
         );
         yield assert(
            assertion: $message === 'The Poll event loop requires PHP 8.6 or later (Io\Poll).',
            description: 'Without Io\Poll the constructor throws a LogicException naming PHP 8.6 — observed: ' . var_export($message, true)
         );

         return;
      }

      $Reader = new class {
         public int $bytes = 0;
         public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 65536)); }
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
      $sets = static fn (Poll $Loop): array => [
         count((fn () => $this->reads)->call($Loop)),
         count((fn () => $this->Watchers)->call((fn () => $this->Kernel)->call($Loop))),
      ];

      try {
         $Loop = new Poll($Connections);
         $before = $Loop->Backend;
         [$a, $b] = $pair();

         $except = $Loop->add($a, Poll::EVENT_EXCEPT, $Reader);
         $read = $Loop->add($a, Poll::EVENT_READ, $Reader);
         $after = $Loop->Backend;

         yield assert(
            assertion: $before === null && $after instanceof Backend && $after !== Backend::Auto,
            description: 'The kernel context is created on the first admission, on a concrete backend — observed: '
               . var_export($after?->name, true)
         );
         yield assert(
            assertion: $except === false && $read === true,
            description: 'EVENT_EXCEPT is refused, EVENT_READ admitted'
         );

         // @ The admission is served: data on the peer reaches the payload
         fwrite($b, 'ping');
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->repeat(0.002, function () use ($Reader, $Loop): void {
            if ($Reader->bytes === 4) {
               $Loop->destroy();
            }
         });
         $Loop->loop();

         yield assert(
            assertion: $Reader->bytes === 4,
            description: "An admitted descriptor's readiness reaches its payload — observed bytes: {$Reader->bytes}"
         );

         // @ del() takes it out of both sets — and a second admission works
         $Loop = new Poll($Connections);
         [$c] = $pair();
         $Loop->add($c, Poll::EVENT_READ, $Reader);
         $admitted = $sets($Loop);
         $deleted = $Loop->del($c, Poll::EVENT_READ);
         // ! The kernel set is reconciled before the next wait; the pass is
         //   stopped without `destroy()`, which would empty the sets itself
         $Loop->defer(microtime(true) + 0.01, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $removed = $sets($Loop);
         $readmitted = $Loop->add($c, Poll::EVENT_READ, $Reader);

         yield assert(
            assertion: $admitted === [1, 1] && $deleted === true && $removed === [0, 0] && $readmitted === true,
            description: 'del() leaves the PHP and the kernel sets, and the descriptor can be admitted again — observed: '
               . json_encode([$admitted, $deleted, $removed, $readmitted])
         );
         $Loop->destroy();

         // @ After loop() returned, del() takes the watcher out of the kernel
         //   at once: the caller's last reference closes the stream, as with
         //   Select — a parked watcher would keep it open
         $Loop = new Poll($Connections);
         $Loop->defer(microtime(true) + 0.01, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         // ! Untracked: no reference but the caller's may hold the stream
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         [$Dropped, $Peer] = $Pair;
         unset($Pair);
         $Pairs[] = [$Peer];
         $Loop->add($Dropped, Poll::EVENT_READ, $Reader);
         $Loop->del($Dropped, Poll::EVENT_READ);
         unset($Dropped);
         $read = [$Peer];
         $write = null;
         $except = null;
         $ready = @stream_select($read, $write, $except, 1);
         $eof = $ready === 1 && fread($Peer, 1) === '' && feof($Peer);

         // ! A listener: closed, it refuses the next connection
         $Listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
         if ($Listener === false) {
            throw new RuntimeException("Could not listen: {$error}");
         }
         $address = (string) stream_socket_get_name($Listener, false);
         $Loop->add($Listener, Poll::EVENT_CONNECT, null);
         $Loop->del($Listener, Poll::EVENT_CONNECT);
         unset($Listener);
         $Client = @stream_socket_client("tcp://{$address}", $errno, $error, 1);
         $refused = $Client === false;
         if ($Client !== false) {
            fclose($Client);
         }
         $observed = json_encode(['ready' => $ready, 'eof' => $eof, 'refused' => $refused]);
         $Loop->destroy();

         yield assert(
            assertion: $eof && $refused,
            description: "After loop() returned, del() releases the stream: the peer reads EOF, a deleted listener refuses connections — observed: {$observed}"
         );

         // @ del() inside a running loop — a pass after the admission — is
         //   reconciled before the next wait: the watcher leaves the kernel,
         //   or narrows to the interest left, and readiness on what was
         //   deleted neither stays watched nor spins the loop
         $Live = new class {
            public function reading ($Socket): void { @fread($Socket, 64); }
            public function writing ($Socket): void {}
         };
         $withdraw = static function (Closure $Admit, int $flag) use ($Connections, $Live, $pair): array {
            $Loop = new Poll($Connections);
            // ! Another descriptor keeps the loop in the kernel wait
            [$Other] = $pair();
            $Loop->add($Other, Poll::EVENT_READ, $Live);
            [$Subject, $Trigger] = $Admit($Loop);

            // @ One pass with the subject admitted
            $Loop->defer(microtime(true) + 0.01, function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $Loop->loop = true;

            // @ Deleted by a callback, then made ready: the loop runs on for 200 ms
            $Loop->defer(microtime(true), function () use ($Loop, $Subject, $flag, $Trigger): void {
               $Loop->del($Subject, $flag);
               $Trigger();
            });
            $Loop->defer(microtime(true) + 0.2, function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Before = getrusage();
            $Loop->loop();
            $After = getrusage();

            $Watchers = (fn () => $this->Watchers)->call((fn () => $this->Kernel)->call($Loop));
            $Watcher = $Watchers[(int) $Subject] ?? null;
            $watched = $Watcher === null
               ? []
               : array_map(static fn (Event $Event): string => $Event->name, $Watcher->getWatchedEvents());
            $count = count($Watchers);
            unset($Watchers, $Watcher);
            $Loop->destroy();
            $spent = ($After['ru_utime.tv_sec'] - $Before['ru_utime.tv_sec'])
               + ($After['ru_utime.tv_usec'] - $Before['ru_utime.tv_usec']) / 1e6
               + ($After['ru_stime.tv_sec'] - $Before['ru_stime.tv_sec'])
               + ($After['ru_stime.tv_usec'] - $Before['ru_stime.tv_usec']) / 1e6;

            // :
            return ['Watchers' => $count, 'watched' => $watched, 'spent' => round($spent, 3)];
         };

         // # EVENT_READ: a byte for it arrives after the del()
         $Read = $withdraw(static function (Poll $Loop) use ($Live, $pair): array {
            [$Socket, $Peer] = $pair();
            $Loop->add($Socket, Poll::EVENT_READ, $Live);

            return [$Socket, static function () use ($Peer): void { fwrite($Peer, 'x'); }];
         }, Poll::EVENT_READ);
         // # EVENT_WRITE: the socket stays writable
         $Write = $withdraw(static function (Poll $Loop) use ($Live, $pair): array {
            [$Socket] = $pair();
            $Loop->add($Socket, Poll::EVENT_WRITE, $Live);

            return [$Socket, static function (): void {}];
         }, Poll::EVENT_WRITE);
         // # EVENT_CONNECT: a client connects after the del()
         $Connect = $withdraw(static function (Poll $Loop) use (&$Pairs): array {
            $Listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            if ($Listener === false) {
               throw new RuntimeException("Could not listen: {$error}");
            }
            $Pairs[] = [$Listener];
            $address = (string) stream_socket_get_name($Listener, false);
            $Loop->add($Listener, Poll::EVENT_CONNECT, null);

            return [$Listener, static function () use ($address, &$Pairs): void {
               $Client = @stream_socket_client("tcp://{$address}", $errno, $error, 1);
               if ($Client !== false) {
                  $Pairs[] = [$Client];
               }
            }];
         }, Poll::EVENT_CONNECT);

         foreach (['EVENT_READ' => $Read, 'EVENT_WRITE' => $Write, 'EVENT_CONNECT' => $Connect] as $flag => $Outcome) {
            $observed = json_encode($Outcome);

            yield assert(
               assertion: $Outcome['Watchers'] === 1 && $Outcome['watched'] === [] && $Outcome['spent'] < 0.04,
               description: "{$flag} deleted inside a running loop leaves the kernel before the next wait — no watcher left, no spin on its readiness — observed: {$observed}"
            );
         }

         // # Narrowed: EVENT_WRITE — admitted first — deleted from a socket
         //   still read
         $Narrowed = $withdraw(static function (Poll $Loop) use ($Live, $pair): array {
            [$Socket] = $pair();
            $Loop->add($Socket, Poll::EVENT_WRITE, $Live);
            $Loop->add($Socket, Poll::EVENT_READ, $Live);

            return [$Socket, static function (): void {}];
         }, Poll::EVENT_WRITE);
         $observed = json_encode($Narrowed);
         $expectedRead = $after === Backend::Epoll
            ? ['Read', 'ReadHangUp', 'EdgeTriggered']
            : ['Read'];

         yield assert(
            assertion: $Narrowed['Watchers'] === 2 && $Narrowed['watched'] === $expectedRead && $Narrowed['spent'] < 0.04,
            description: "EVENT_WRITE deleted from a socket still read narrows its watcher to the backend Read interest list: the writable socket does not spin the loop — observed: {$observed}"
         );

         // @ Interests pin per backend: Epoll arms Read masks (1, 3) with EdgeTriggered +
         //   ReadHangUp while Write-only (2) stays level; non-Epoll backends keep level lists
         $InterestsLoop = new Poll($Connections);
         [$InterestSock] = $pair();
         $InterestsLoop->add($InterestSock, Poll::EVENT_READ, $Live);
         $InterestKernel = (fn () => $this->Kernel)->call($InterestsLoop);
         $epInterests = (fn () => $this->Interests)->call($InterestKernel);
         $names = static fn (array $Events): array => array_map(
            static fn (Event $Event): string => $Event->name,
            $Events
         );
         $epNames = [
            1 => $names($epInterests[1] ?? []),
            2 => $names($epInterests[2] ?? []),
            3 => $names($epInterests[3] ?? []),
         ];
         $expectedInterests = $InterestsLoop->Backend === Backend::Epoll
            ? [
               1 => ['Read', 'ReadHangUp', 'EdgeTriggered'],
               2 => ['Write'],
               3 => ['Read', 'Write', 'ReadHangUp', 'EdgeTriggered'],
            ]
            : [
               1 => ['Read'],
               2 => ['Write'],
               3 => ['Read', 'Write'],
            ];
         // ! Verify non-Epoll backend selection through Kernel::configure(Backend::Poll)
         (fn () => $this->configure(Backend::Poll))->call($InterestKernel);
         $nonEtInterests = (fn () => $this->Interests)->call($InterestKernel);
         $nonEtNames = [
            1 => $names($nonEtInterests[1] ?? []),
            2 => $names($nonEtInterests[2] ?? []),
            3 => $names($nonEtInterests[3] ?? []),
         ];
         $nonEtEdge = $InterestKernel->edge;
         $InterestsLoop->destroy();

         yield assert(
            assertion: $epNames === $expectedInterests
               && $nonEtEdge === false
               && $nonEtNames === [1 => ['Read'], 2 => ['Write'], 3 => ['Read', 'Write']],
            description: 'Kernel selects ET+ReadHangUp Interests on Epoll (masks 1, 3), level Write (mask 2), and level lists on non-Epoll backends — observed: '
               . json_encode(['active' => $epNames, 'nonEt' => $nonEtNames, 'nonEtEdge' => $nonEtEdge])
         );

         // @ Empty-set flush inside a running loop: deleting the ONLY watched
         //   socket frees its watcher on the next empty-set pass (before loop()
         //   returns), so the peer observes EOF while the loop is still running
         $Loop = new Poll($Connections);
         $Single = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Single === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         [$Only, $OnlyPeer] = $Single;
         unset($Single);
         $Pairs[] = [$OnlyPeer];
         $Loop->add($Only, Poll::EVENT_READ, $Live);
         $eofDuringLoop = false;
         $Loop->defer(microtime(true) + 0.005, function () use ($Loop, &$Only): void {
            $Loop->del($Only, Poll::EVENT_READ);
            $Only = null;
         });
         $Loop->defer(microtime(true) + 0.03, function () use ($OnlyPeer, &$eofDuringLoop, $Loop): void {
            $r = [$OnlyPeer];
            $w = null;
            $e = null;
            $eofDuringLoop = @stream_select($r, $w, $e, 0, 0) === 1
               && fread($OnlyPeer, 1) === ''
               && feof($OnlyPeer);
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $eofDuringLoop,
            description: 'Deleting the last watched socket inside loop() flushes the empty set before waiting, releasing the peer EOF mid-loop'
         );

         // @ Loop exit flush: del() followed immediately by loop=false still
         //   flushes the dirty watcher before loop() returns
         $Loop = new Poll($Connections);
         $ExitPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($ExitPair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         [$ExitSock, $ExitPeer] = $ExitPair;
         unset($ExitPair);
         $Pairs[] = [$ExitPeer];
         $Loop->add($ExitSock, Poll::EVENT_READ, $Live);
         $Loop->defer(microtime(true) + 0.005, function () use ($Loop, &$ExitSock): void {
            $Loop->del($ExitSock, Poll::EVENT_READ);
            $ExitSock = null;
            $Loop->loop = false;
         });
         $Loop->loop();
         $r = [$ExitPeer];
         $w = null;
         $e = null;
         $eofOnExit = @stream_select($r, $w, $e, 0, 50_000) === 1
            && fread($ExitPeer, 1) === ''
            && feof($ExitPeer);
         $Loop->destroy();

         yield assert(
            assertion: $eofOnExit,
            description: 'del() + loop=false inside loop() flushes dirty watchers on loop() exit, releasing the socket'
         );

         // @ withdraw() outside loop(): interrupting a scheduled Fiber drops
         //   its parked watcher at once so the socket is not pinned open
         $Loop = new Poll($Connections);
         $WithdrawPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($WithdrawPair === false) {
            throw new RuntimeException('Could not create a socket pair.');
         }
         [$WithdrawSock, $WithdrawPeer] = $WithdrawPair;
         unset($WithdrawPair);
         $Pairs[] = [$WithdrawPeer];
         $Waiting = new Fiber(static function () use ($WithdrawSock): void {
            try {
               Fiber::suspend(Readiness::read($WithdrawSock, microtime(true) + 5));
            }
            catch (Throwable) {
            }
         });
         $Loop->schedule($Waiting, $Waiting->start());
         unset($WithdrawSock);
         $Loop->interrupt($Waiting, new RuntimeException('withdrawn'));
         unset($Waiting);
         $r = [$WithdrawPeer];
         $w = null;
         $e = null;
         $eofOnWithdraw = @stream_select($r, $w, $e, 0, 50_000) === 1
            && fread($WithdrawPeer, 1) === ''
            && feof($WithdrawPeer);
         $Loop->destroy();

         yield assert(
            assertion: $eofOnWithdraw,
            description: 'Interrupting/withdrawing an I/O-awaiting Fiber outside loop() drops its watcher immediately'
         );

         // @ Non-reentrancy guard: nested loop() throws LogicException
         $Loop = new Poll($Connections);
         $reentry = null;
         $Loop->defer(microtime(true) + 0.005, function () use ($Loop, &$reentry): void {
            try {
               $Loop->loop();
            }
            catch (LogicException $Exception) {
               $reentry = $Exception->getMessage();
            }
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $reentry === 'The event loop is not reentrant.',
            description: 'Nested Poll::loop() throws LogicException — observed: ' . var_export($reentry, true)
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
