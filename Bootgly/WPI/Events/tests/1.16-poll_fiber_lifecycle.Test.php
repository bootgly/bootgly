<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Lifecycle invariants for `Bootgly\WPI\Events\Fibers` running under `Poll`:
 * generation bindings (`WeakMap`), `Cancellation` & `claim`-rebind safety,
 * monotonic `DETACH` epochs, `$Graveyard` containment across `destroy()` +
 * restart, `interrupt()` delivery reporting, bounded depth-1 rejection, and
 * pooled Fiber reuse without cross-generation hijacking.
 */
return new Test(
   description: 'Poll: Fiber generations, Cancellation rebind, DETACH epochs, Graveyard containment, interrupt() and bounded reject() hold',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Noop = static function (): void {};
      $pair = static function (): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create socket pair.');
         }

         return $Pair;
      };

      // # 1. Destroyed-generation siblings (destroy() + loop=true) never execute post-wait
      $Loop = new Poll($Connections);
      $ran = [];
      $P1 = $pair();
      try {
         $F1 = new Fiber(static function () use ($Loop, &$ran): void {
            Fiber::suspend();
            $ran[] = 'F1';
            $Loop->destroy();
            $Loop->loop = true;
            $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
               $Loop->loop = false;
            });
         });
         $F2 = new Fiber(static function () use (&$ran): void {
            try {
               Fiber::suspend();
               $ran[] = 'F2-resumed';
            }
            finally {
               $ran[] = 'F2-finally';
            }
         });
         $Loop->schedule($F1, $F1->start());
         $Loop->schedule($F2, $F2->start());
         $WeakF2 = WeakReference::create($F2);
         unset($F2);

         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();

         // Same check on read readiness batch
         $Loop2 = new Poll($Connections);
         $ranRead = [];
         $R1 = new Fiber(static function () use ($P1, $Loop2, &$ranRead): void {
            Fiber::suspend(Readiness::read($P1[0]));
            $ranRead[] = 'R1';
            $Loop2->destroy();
            $Loop2->loop = true;
            $Loop2->defer(microtime(true) + 0.05, static function () use ($Loop2): void {
               $Loop2->loop = false;
            });
         });
         $R2 = new Fiber(static function () use ($P1, &$ranRead): void {
            try {
               Fiber::suspend(Readiness::read($P1[0]));
               $ranRead[] = 'R2-resumed';
            }
            finally {
               $ranRead[] = 'R2-finally';
            }
         });
         $Loop2->schedule($R1, $R1->start());
         $Loop2->schedule($R2, $R2->start());
         unset($R2);
         fwrite($P1[1], 'x');
         $Loop2->defer(microtime(true) + 0.05, static function () use ($Loop2): void {
            $Loop2->loop = false;
         });
         $Loop2->loop();
         $Loop2->destroy();
      }
      finally {
         $Loop->destroy();
         fclose($P1[0]);
         fclose($P1[1]);
      }

      yield assert(
         assertion: $ran === ['F1', 'F2-finally']
            && $WeakF2->get() === null
            && $ranRead === ['R1', 'R2-finally'],
         description: 'Destroyed-generation siblings never resume after destroy()+loop=true and unwind cleanly via Graveyard — observed: '
            . json_encode(['tick' => $ran, 'read' => $ranRead])
      );

      // # 2. Pooled Fiber claim-rebind (Gen-1 tokened vs Gen-2 tokened and token-less) never disturbs Gen-2
      $Loop = new Poll($Connections);
      $P = $pair();
      $P2 = $pair();
      $genLog = [];
      $tokenlessLog = [];
      $tok1Cancelled = false;
      $tokACancelled = false;
      try {
         $PoolFiber = new Fiber(static function () use ($P, &$genLog): void {
            Fiber::suspend(Readiness::read($P[0]));
            $genLog[] = 'resumed-gen2';
         });
         $v1 = $PoolFiber->start();
         $Tok1 = Cancellation::open($PoolFiber);
         $Loop->bind($PoolFiber, static function () use (&$genLog): void {
            $genLog[] = 'enter-gen1';
         }, $Noop);
         $Loop->schedule($PoolFiber, $v1);

         // Claim-rebind to Gen-2 WITHOUT settling Tok1, seat Gen-2 BEFORE cancelling Tok1
         $Tok2 = new Cancellation;
         Cancellation::claim($PoolFiber, $Tok2);
         $Loop->bind($PoolFiber, static function () use (&$genLog): void {
            $genLog[] = 'enter-gen2';
         }, $Noop);
         $Loop->schedule($PoolFiber, Readiness::read($P[0]));
         $tok1Cancelled = $Tok1->cancel();

         // Token-less Gen-2 rebind while TokA is still active
         $PoolFiber2 = new Fiber(static function () use ($P2, &$tokenlessLog): void {
            Fiber::suspend(Readiness::read($P2[0]));
            $tokenlessLog[] = 'resumed-tokenless';
         });
         $v2 = $PoolFiber2->start();
         $TokA = Cancellation::open($PoolFiber2);
         $Loop->bind($PoolFiber2, static function () use (&$tokenlessLog): void {
            $tokenlessLog[] = 'enter-toka';
         }, $Noop);
         $Loop->schedule($PoolFiber2, $v2);
         $TempTok = new Cancellation;
         Cancellation::claim($PoolFiber2, $TempTok);
         $TempTok->finish();
         $Loop->bind($PoolFiber2, static function () use (&$tokenlessLog): void {
            $tokenlessLog[] = 'enter-tokenless';
         }, $Noop);
         $Loop->schedule($PoolFiber2, Readiness::read($P2[0]));
         $tokACancelled = $TokA->cancel();

         fwrite($P[1], 'go');
         fwrite($P2[1], 'go');
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Tok2->finish();
      }
      finally {
         $Loop->destroy();
         fclose($P[0]);
         fclose($P[1]);
         fclose($P2[0]);
         fclose($P2[1]);
      }

      yield assert(
         assertion: $tok1Cancelled === true
            && $genLog === ['enter-gen2', 'resumed-gen2']
            && $tokACancelled === true
            && $tokenlessLog === ['enter-tokenless', 'resumed-tokenless'],
         description: 'Cancelling an active evicted Gen-1 token never disturbs a seated tokened or token-less Gen-2 pooled Fiber — observed: '
            . json_encode([$tok1Cancelled, $genLog, $tokACancelled, $tokenlessLog])
      );

      // # 3. Unbound DETACH epoch + legitimate re-schedule clears Graveyard cleanly
      $Loop = new Poll($Connections);
      $log = [];
      try {
         $F = new Fiber(static function () use (&$log): void {
            Fiber::suspend();
            $log[] = 'ran-after-reschedule';
         });
         $F->start();
         $Loop->schedule($F, null);
         // Explicit DETACH pins suspended unbound Fiber in Graveyard and withdraws its seat
         $detached = $Loop->schedule($F, Poll::DETACH);
         $FibersObj = (fn () => $this->Fibers)->call($Loop);
         $inGraveAfterDetach = (fn () => isset($this->Graveyard[spl_object_id($F)]))->call($FibersObj);
         $queuedAfterDetach = (fn () => $this->Fibers)->call($FibersObj);

         // Legitimately re-scheduling the same unbound Fiber clears its Graveyard entry and runs it
         $rescheduled = $Loop->schedule($F, null);
         $inGraveAfterReschedule = (fn () => isset($this->Graveyard[spl_object_id($F)]))->call($FibersObj);
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
      }
      finally {
         $Loop->destroy();
      }

      yield assert(
         assertion: $detached === false
            && $inGraveAfterDetach === true
            && $queuedAfterDetach === []
            && $rescheduled === true
            && $inGraveAfterReschedule === false
            && $log === ['ran-after-reschedule'],
         description: 'DETACH withdraws and buries an unbound Fiber; legitimate re-schedule clears Graveyard and resumes it — observed: '
            . json_encode([$detached, $inGraveAfterDetach, count($queuedAfterDetach), $rescheduled, $inGraveAfterReschedule, $log])
      );

      // # 4. interrupt() returns false if $Enter() cancels token or throws before $Fiber->throw(), true when delivered
      $Loop = new Poll($Connections);
      $intLog = [];
      try {
         $F1 = new Fiber(static function () use (&$intLog): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable $T) {
               $intLog[] = 'F1-caught:' . $T->getMessage();
            }
         });
         $F1->start();
         $TokA = Cancellation::open($F1);
         $Loop->bind($F1, static function () use ($TokA, &$intLog): void {
            $intLog[] = 'F1-enter-cancels';
            $TokA->cancel();
         }, static function () use (&$intLog): void {
            $intLog[] = 'F1-leave';
         });
         $Loop->schedule($F1, null);
         $ret1 = $Loop->interrupt($F1, new RuntimeException('never'));

         $F2 = new Fiber(static function () use (&$intLog): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable $T) {
               $intLog[] = 'F2-caught:' . $T->getMessage();
            }
         });
         $F2->start();
         $Loop->schedule($F2, null);
         $ret2 = $Loop->interrupt($F2, new RuntimeException('boom'));
         $ret3 = $Loop->interrupt($F2, new RuntimeException('after-terminated'));

         // Throwing $Enter() in interrupt(): Leave() runs, token cancels via abort(), Fiber never receives throw(), interrupt() returns false
         $F3 = new Fiber(static function () use (&$intLog): void {
            try {
               Fiber::suspend();
            }
            catch (Throwable $T) {
               $intLog[] = 'F3-caught:' . $T->getMessage();
            }
         });
         $F3->start();
         $Tok3 = Cancellation::open($F3);
         $Loop->bind($F3, static function () use (&$intLog): void {
            $intLog[] = 'F3-enter-throws';
            throw new RuntimeException('enter-boom');
         }, static function () use (&$intLog): void {
            $intLog[] = 'F3-leave';
         });
         $Loop->schedule($F3, null);
         $ret4 = $Loop->interrupt($F3, new RuntimeException('never-delivered'));
      }
      finally {
         $Loop->destroy();
      }

      yield assert(
         assertion: $ret1 === false
            && $ret2 === true
            && $ret3 === false
            && $ret4 === false
            && $Tok3->cancelled === true
            && $intLog === ['F1-enter-cancels', 'F1-leave', 'F2-caught:boom', 'F3-enter-throws', 'F3-leave'],
         description: 'interrupt() handles Enter cancel, delivery, terminated Fiber, and throwing Enter cleanly — observed: '
            . json_encode([$ret1, $ret2, $ret3, $ret4, $Tok3->cancelled, $intLog])
      );

      // # 5. Bounded depth-1 reject(): a Fiber that catches rejection and suspends a 2nd rejected resource is dropped cleanly
      $Loop = new Poll($Connections);
      $mem = fopen('php://memory', 'r+');
      if ($mem === false) {
         throw new RuntimeException('Could not open php://memory.');
      }
      $rejLog = [];
      $previousIgnoreArgs = ini_get('zend.exception_ignore_args');
      ini_set('zend.exception_ignore_args', '0');
      try {
         $Double = new Fiber(static function () use ($mem, &$rejLog): void {
            try {
               Fiber::suspend(Readiness::read($mem));
            }
            catch (RuntimeException $E) {
               $rejLog[] = 'caught-1:' . (str_contains($E->getMessage(), 'selector admission') ? 'ok' : 'wrong');
               try {
                  Fiber::suspend(Readiness::read($mem));
                  $rejLog[] = 'resumed-2';
               }
               finally {
                  $rejLog[] = 'finally-2';
               }
            }
         });
         $Token = Cancellation::open($Double);
         $Loop->bind($Double, $Noop, $Noop);
         $first = $Double->start();
         $scheduled = $Loop->schedule($Double, $first);
         unset($Double);
         $Loop->defer(microtime(true) + 0.02, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
      }
      finally {
         ini_set('zend.exception_ignore_args', $previousIgnoreArgs === false ? '1' : $previousIgnoreArgs);
         $Loop->destroy();
         fclose($mem);
      }

      yield assert(
         assertion: $scheduled === false
            && $Token->cancelled === true
            && $rejLog === ['caught-1:ok', 'finally-2'],
         description: 'Double rejected I/O resource cancels token and unwinds cleanly without unbounded recursion — observed: '
            . json_encode([$scheduled, $Token->cancelled, $rejLog])
      );

      // # 6. WeakMap $Bindings GC non-hijack on recycled spl_object_id
      $Loop = new Poll($Connections);
      $oid1 = 0;
      $oid2 = 0;
      $bindingsAfterGC = -1;
      $weakTempDead = false;
      try {
         $Temp = new Fiber(static function (): void { Fiber::suspend(); });
         $Temp->start();
         $oid1 = spl_object_id($Temp);
         $WeakTemp = WeakReference::create($Temp);
         $Loop->bind($Temp, static function (): void {
            throw new RuntimeException('stale-binding-ran');
         }, $Noop);
         unset($Temp);

         $weakTempDead = $WeakTemp->get() === null;
         $FibersObj = (fn () => $this->Fibers)->call($Loop);
         $bindingsAfterGC = count((fn () => $this->Bindings)->call($FibersObj));

         $ranNew = false;
         $Fresh = new Fiber(static function () use (&$ranNew): void {
            Fiber::suspend();
            $ranNew = true;
         });
         $oid2 = spl_object_id($Fresh);
         $Loop->schedule($Fresh, $Fresh->start());
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
      }
      finally {
         $Loop->destroy();
      }

      yield assert(
         assertion: $oid1 > 0
            && $weakTempDead === true
            && $bindingsAfterGC === 0
            && $oid2 === $oid1
            && $ranNew === true,
         description: 'WeakMap $Bindings releases GC-ed Fiber bindings so recycled object IDs never run stale Enter/Leave callbacks — observed: '
            . json_encode([$oid1, $oid2, $weakTempDead, $bindingsAfterGC, $ranNew])
      );

      // # 7. Fibers::$Waits prunes on dispatch(), expire(), extract(), and retract() (no O(K^2) accumulation)
      $Loop = new Poll($Connections);
      $pruneSockets = [];
      $waitsPeakDispatch = 0;
      $waitsAfterExpire = -1;
      $waitsAfterExtract = -1;
      $waitsAfterRetract = -1;
      $retractScheme = 'waitsretract' . getmypid();
      $RetractWrap = new class {
         /** @var null|resource */
         public static mixed $Inner = null;
         /** @var null|resource */
         public mixed $context = null;
         public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
         /** @return false|resource */
         public function stream_cast (int $castAs): mixed { return self::$Inner ?? false; }
         public function stream_eof (): bool { throw new RuntimeException('RETRACT_EOF_BOOM'); }
      };
      stream_wrapper_register($retractScheme, $RetractWrap::class);
      $RetractStream = null;
      try {
         $FibersObj = (fn () => $this->Fibers)->call($Loop);
         $waitsCount = static fn (Fiber $Target): int => (function () use ($Target): int {
            return $this->Waits !== null && isset($this->Waits[$Target]) ? count($this->Waits[$Target]) : 0;
         })->call($FibersObj);

         // 7a: dispatch() + 7b: expire() + 7c: extract()
         $SPExtract = $pair();
         $pruneSockets[] = $SPExtract;
         $LongFiber = new Fiber(static function () use (
            $pair,
            &$pruneSockets,
            $waitsCount,
            &$waitsPeakDispatch,
            &$waitsAfterExpire,
            &$waitsAfterExtract,
            $Loop,
            $SPExtract,
         ): void {
            /** @var Fiber<mixed,mixed,mixed,mixed> $Self */
            $Self = Fiber::getCurrent();
            // 7a: dispatch()
            for ($i = 0; $i < 30; $i++) {
               $SP = $pair();
               $pruneSockets[] = $SP;
               fwrite($SP[1], 'a');
               Fiber::suspend(Readiness::read($SP[0]));
               fread($SP[0], 1);
               fclose($SP[0]);
               fclose($SP[1]);
               $count = $waitsCount($Self);
               if ($count > $waitsPeakDispatch) {
                  $waitsPeakDispatch = $count;
               }
            }
            // 7b: expire() (quiet socket with past deadline)
            $SPExp = $pair();
            $pruneSockets[] = $SPExp;
            Fiber::suspend(Readiness::read($SPExp[0], microtime(true) - 0.01));
            $waitsAfterExpire = $waitsCount($Self);
            // 7c: extract() via del() while awaiting read
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, $SPExtract): void {
               $Loop->del($SPExtract[0], Poll::EVENT_READ);
            });
            Fiber::suspend(Readiness::read($SPExtract[0]));
            $waitsAfterExtract = $waitsCount($Self);
            $Loop->loop = false;
         });
         $Loop->schedule($LongFiber, $LongFiber->start());
         $safety7 = $Loop->defer(microtime(true) + 0.5, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->cancel($safety7);

         // 7d: retract() via throwing stream_eof() inside Fibers::queue()
         $SPRetract = $pair();
         $pruneSockets[] = $SPRetract;
         $RetractWrap::$Inner = $SPRetract[0];
         $RetractStream = fopen("{$retractScheme}://x", 'r+');
         if ($RetractStream === false) {
            throw new RuntimeException('Could not open retract stream.');
         }
         $RF = new Fiber(static function () use ($RetractStream): void {
            Fiber::suspend(Readiness::read($RetractStream));
         });
         $rv = $RF->start();
         try {
            $Loop->schedule($RF, $rv);
         }
         catch (RuntimeException) {
            // Expected RETRACT_EOF_BOOM
         }
         $waitsAfterRetract = $waitsCount($RF);
      }
      finally {
         $RetractWrap::$Inner = null;
         @stream_wrapper_unregister($retractScheme);
         $Loop->destroy();
         if (is_resource($RetractStream)) {
            fclose($RetractStream);
         }
         foreach ($pruneSockets as $SP) {
            if (is_resource($SP[0])) {
               fclose($SP[0]);
            }
            if (is_resource($SP[1])) {
               fclose($SP[1]);
            }
         }
      }

      yield assert(
         assertion: $waitsPeakDispatch === 0
            && $waitsAfterExpire === 0
            && $waitsAfterExtract === 0
            && $waitsAfterRetract === 0,
         description: 'Fibers::$Waits prunes descriptors across dispatch(), expire(), extract(), and retract() — observed: '
            . json_encode([$waitsPeakDispatch, $waitsAfterExpire, $waitsAfterExtract, $waitsAfterRetract])
      );

      // # 8. Multi-waiter pause/restart (READ, WRITE, and timed expire()) preserves sibling waiters via Fibers::retain()
      $Loop = new Poll($Connections);
      $PR = $pair();
      $PW = $pair();
      $PT = $pair();
      $retainLog = [];
      try {
         // READ multi-waiter pause
         $R1 = new Fiber(static function () use ($PR, $Loop, &$retainLog): void {
            Fiber::suspend(Readiness::read($PR[0]));
            $retainLog[] = 'R1';
            $Loop->loop = false;
         });
         $R2 = new Fiber(static function () use ($PR, $Loop, &$retainLog): void {
            Fiber::suspend(Readiness::read($PR[0]));
            $retainLog[] = 'R2';
            $Loop->loop = false;
         });
         $Loop->schedule($R1, $R1->start());
         $Loop->schedule($R2, $R2->start());
         fwrite($PR[1], 'r');
         $Loop->loop();
         $afterR1 = $retainLog;
         $Loop->loop = true;
         $tidR = $Loop->defer(microtime(true) + 0.2, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         $Loop->cancel($tidR);

         // WRITE multi-waiter pause
         $W1 = new Fiber(static function () use ($PW, $Loop, &$retainLog): void {
            Fiber::suspend(Readiness::write($PW[0]));
            $retainLog[] = 'W1';
            $Loop->loop = false;
         });
         $W2 = new Fiber(static function () use ($PW, $Loop, &$retainLog): void {
            Fiber::suspend(Readiness::write($PW[0]));
            $retainLog[] = 'W2';
            $Loop->loop = false;
         });
         $Loop->schedule($W1, $W1->start());
         $Loop->schedule($W2, $W2->start());
         $Loop->loop = true;
         $Loop->loop();
         $afterW1 = $retainLog;
         $Loop->loop = true;
         $tidW = $Loop->defer(microtime(true) + 0.2, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         $Loop->cancel($tidW);

         // Timed expire() multi-waiter pause
         $deadline = microtime(true) + 0.01;
         $E1 = new Fiber(static function () use ($PT, $deadline, $Loop, &$retainLog): void {
            Fiber::suspend(Readiness::read($PT[0], $deadline));
            $retainLog[] = 'E1';
            $Loop->loop = false;
         });
         $E2 = new Fiber(static function () use ($PT, $deadline, $Loop, &$retainLog): void {
            Fiber::suspend(Readiness::read($PT[0], $deadline));
            $retainLog[] = 'E2';
            $Loop->loop = false;
         });
         $Loop->schedule($E1, $E1->start());
         $Loop->schedule($E2, $E2->start());
         $Loop->loop = true;
         $Loop->loop();
         $afterE1 = $retainLog;
         $Loop->loop = true;
         $tidE = $Loop->defer(microtime(true) + 0.2, static function () use ($Loop): void { $Loop->loop = false; });
         $Loop->loop();
         $Loop->cancel($tidE);
      }
      finally {
         $Loop->destroy();
         fclose($PR[0]);
         fclose($PR[1]);
         fclose($PW[0]);
         fclose($PW[1]);
         fclose($PT[0]);
         fclose($PT[1]);
      }

      yield assert(
         assertion: $afterR1 === ['R1']
            && $afterW1 === ['R1', 'R2', 'W1']
            && $afterE1 === ['R1', 'R2', 'W1', 'W2', 'E1']
            && $retainLog === ['R1', 'R2', 'W1', 'W2', 'E1', 'E2'],
         description: 'Multi-waiter READ, WRITE, and expire() pauses retain unvisited siblings for the restarted loop — observed: '
            . json_encode([$afterR1, $afterW1, $afterE1, $retainLog])
      );

      // # 9. Uncaught I/O multi-waiter F1 exception is never shadowed by dropped-ref sibling F2 finally throwing during loop() unwind (R22-M5)
      $Loop = new Poll($Connections);
      $PShadow = $pair();
      $shadowCaught = null;
      $f2FinallyBeforeDestroy = true;
      $f2FinallyRan = false;
      try {
         $F1 = new Fiber(static function () use ($PShadow): void {
            Fiber::suspend(Readiness::read($PShadow[0]));
            throw new RuntimeException('PRIMARY_F1_ERR');
         });
         $F2 = new Fiber(static function () use ($PShadow, &$f2FinallyRan): void {
            try {
               Fiber::suspend(Readiness::read($PShadow[0]));
            }
            finally {
               $f2FinallyRan = true;
               throw new RuntimeException('SHADOW_F2_FINALLY');
            }
         });
         $Loop->schedule($F1, $F1->start());
         $Loop->schedule($F2, $F2->start());
         unset($F2);
         fwrite($PShadow[1], 'x');
         try {
            $Loop->loop();
         }
         catch (RuntimeException $E) {
            $shadowCaught = $E->getMessage();
         }
         $f2FinallyBeforeDestroy = $f2FinallyRan;
         $Loop->destroy();
      }
      finally {
         $Loop->destroy();
         fclose($PShadow[0]);
         fclose($PShadow[1]);
      }

      yield assert(
         assertion: $shadowCaught === 'PRIMARY_F1_ERR'
            && $f2FinallyBeforeDestroy === false
            && $f2FinallyRan === true,
         description: 'Uncaught I/O multi-waiter F1 exception propagates unshadowed while retain() preserves dropped-ref F2 until destroy() — observed: '
            . json_encode([$shadowCaught, $f2FinallyBeforeDestroy, $f2FinallyRan])
      );

      // # 10. Expired timed I/O Fiber in top-of-loop Poll::tick() arming due/near timers AND due timer scheduling new timed Fiber (R22-H9, R22-H6)
      $Loop = new Poll($Connections);
      $PExp = $pair();
      $PExp2 = $pair();
      $armedFired = 0;
      $dueArmedFired = 0;
      $expElapsedMs = 0.0;
      $f2Expired = false;
      $f2ElapsedMs = 0.0;
      try {
         // 10a: already-due deadline (-0.01) expires inside top-of-loop Poll::tick() before blocking poll()
         $ExpFiber = new Fiber(static function () use ($PExp, $Loop, &$armedFired, &$dueArmedFired): void {
            Fiber::suspend(Readiness::read($PExp[0], microtime(true) - 0.01));
            $Loop->defer(microtime(true) - 1.0, static function () use (&$dueArmedFired): void {
               $dueArmedFired++;
            });
            $Loop->defer(microtime(true) + 0.015, static function () use ($Loop, &$armedFired): void {
               $armedFired++;
               $Loop->loop = false;
            });
         });
         $Loop->schedule($ExpFiber, $ExpFiber->start());
         $Loop->add($PExp[1], Poll::EVENT_READ, new class {
            public function reading (mixed $Socket): void {}
         });
         // External SIGALRM safety net so an H13 regression fails deterministically in ~1s instead of hanging
         $prevAlrm10a = pcntl_signal_get_handler(SIGALRM);
         $Loop->trap(SIGALRM, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         pcntl_alarm(1);
         try {
            $t0 = microtime(true);
            $Loop->loop();
            $expElapsedMs = (microtime(true) - $t0) * 1000;
         }
         finally {
            pcntl_alarm(0);
            $Loop->untrap(SIGALRM);
            pcntl_signal(SIGALRM, $prevAlrm10a, false);
         }

         // 10b (R22-H6): expired Fiber + due timer firing inside Poll::tick() schedules new timed Fiber F2 (+20ms) with 0 timers left
         $Loop2 = new Poll($Connections);
         try {
            $F2Sub = new Fiber(static function () use ($PExp2, $Loop2, &$f2Expired): void {
               Fiber::suspend(Readiness::read($PExp2[0], microtime(true) + 0.02));
               $f2Expired = true;
               $Loop2->loop = false;
            });
            $F1Sub = new Fiber(static function () use ($PExp2, $Loop2, $F2Sub): void {
               Fiber::suspend(Readiness::read($PExp2[0], microtime(true) - 0.01));
               $Loop2->defer(microtime(true) - 1.0, static function () use ($Loop2, $F2Sub): void {
                  $Loop2->schedule($F2Sub, $F2Sub->start());
               });
            });
            $Loop2->schedule($F1Sub, $F1Sub->start());
            $Loop2->add($PExp2[1], Poll::EVENT_READ, new class {
               public function reading (mixed $Socket): void {}
            });
            // External SIGALRM safety net only (no timer inside Loop2 so $Timers->pending === 0!)
            $prevAlrm = pcntl_signal_get_handler(SIGALRM);
            $Loop2->trap(SIGALRM, static function () use ($Loop2): void {
               $Loop2->loop = false;
            });
            pcntl_alarm(1);
            try {
               $t1 = microtime(true);
               $Loop2->loop();
               $f2ElapsedMs = (microtime(true) - $t1) * 1000;
            }
            finally {
               pcntl_alarm(0);
               $Loop2->untrap(SIGALRM);
               pcntl_signal(SIGALRM, $prevAlrm, false);
            }
         }
         finally {
            $Loop2->destroy();
         }
      }
      finally {
         $Loop->destroy();
         fclose($PExp[0]);
         fclose($PExp[1]);
         fclose($PExp2[0]);
         fclose($PExp2[1]);
      }

      yield assert(
         assertion: $dueArmedFired === 1
            && $armedFired === 1
            && $expElapsedMs < 250
            && $f2Expired === true
            && $f2ElapsedMs < 250,
         description: 'Poll::tick() bounds timers armed by expired Fibers and re-bounds timed Fibers scheduled by inner due timers — observed: '
            . json_encode([$dueArmedFired, $armedFired, round($expElapsedMs, 1), $f2Expired, round($f2ElapsedMs, 1)])
      );

      // # 11. Fibers::advance() throwing $Enter dtor still runs $Leave() + $Leave dtor + abort() (M4), and reap() returns false on pooled vs true on unwound (M9)
      $Loop = new Poll($Connections);
      $advLog = [];
      $advCaught = null;
      $tokCancelled = false;
      $reapPooled = true;
      $reapUnwound = false;
      try {
         $EnterBomb = new class($advLog) {
            // * Metadata
            /** @var array<int,string> */
            private array $log;
            /** @param array<int,string> $log */
            public function __construct (array &$log) { $this->log = &$log; }
            public function __destruct ()
            {
               $this->log[] = 'enter-dtor-throw';
               throw new RuntimeException('ADV_ENTER_DTOR');
            }
         };
         $LeaveObs = new class($advLog) {
            // * Metadata
            /** @var array<int,string> */
            private array $log;
            /** @param array<int,string> $log */
            public function __construct (array &$log) { $this->log = &$log; }
            public function __destruct ()
            {
               $this->log[] = 'leave-dtor-ran';
            }
         };
         $FAdv = new Fiber(static function () use ($Loop, &$advLog): void {
            Fiber::suspend();
            $advLog[] = 'fiber-ran';
            // Detach Binding ($currentId === 0) without cancelling $TokAdv so M4's $failed=true + abort() MUST cancel $TokAdv
            $Loop->schedule(Fiber::getCurrent(), Poll::DETACH);
            Fiber::suspend();
         });
         $FAdv->start();
         $TokAdv = Cancellation::open($FAdv);
         $Loop->bind(
            $FAdv,
            static function () use ($EnterBomb, &$advLog): void { $_ = $EnterBomb; $advLog[] = 'enter-ran'; },
            static function () use ($LeaveObs, &$advLog): void { $_ = $LeaveObs; $advLog[] = 'leave-ran'; }
         );
         unset($EnterBomb, $LeaveObs);
         $Loop->schedule($FAdv, null);
         try {
            $Loop->loop();
         }
         catch (RuntimeException $E) {
            $advCaught = $E->getMessage();
         }
         $tokCancelled = $TokAdv->check();

         // M9: reap() returns false when Fiber is still referenced externally (pooled), true when unwound
         $LoopR = new Poll($Connections);
         try {
            $FibersR = (fn () => $this->Fibers)->call($LoopR);
            $PooledF = new Fiber(static function (): void { Fiber::suspend(); });
            $PooledF->start();
            $LoopR->schedule($PooledF, Poll::DETACH);
            $reapPooled = $FibersR->reap();

            $UnrefF = new Fiber(static function (): void { Fiber::suspend(); });
            $UnrefF->start();
            $LoopR->schedule($UnrefF, Poll::DETACH);
            unset($UnrefF);
            $reapUnwound = $FibersR->reap();
         }
         finally {
            $LoopR->destroy();
         }
      }
      finally {
         $Loop->destroy();
      }

      yield assert(
         assertion: $advCaught === 'ADV_ENTER_DTOR'
            && $advLog === ['enter-ran', 'fiber-ran', 'leave-ran', 'enter-dtor-throw', 'leave-dtor-ran']
            && $tokCancelled === true
            && $reapPooled === false
            && $reapUnwound === true,
         description: 'advance() runs $Leave(), drops $Leave dtor, and aborts $TokAdv after throwing $Enter dtor, and reap() distinguishes pooled vs unwound — observed: '
            . json_encode([$advCaught, $advLog, $tokCancelled, $reapPooled, $reapUnwound])
      );
   }
);
