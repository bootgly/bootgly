<?php

use Bootgly\ACI\Events\Guard;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Fibers;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;
use Time\Duration;


/**
 * Single-level asynchronous-signal critical section guarantees on `Poll\Kernel`
 * under `pcntl_async_signals(true)`:
 * - Kernel mutations (`add`/`check`, `del`/`drop`, `flush`, `await`) preserve
 *   and restore `pcntl_async_signals(true)` across both normal return and
 *   exceptions.
 * - A signal arriving before a blocking `await()` that mutates interests or
 *   arms a near timer wakes the loop instead of hanging on a stale `wait(null)`.
 *
 * Note: Re-entering or mutating a `Poll` instance from an asynchronous signal
 * handler (`pcntl_async_signals(true)`) is outside the synchronous `Signalling`
 * contract (`.docs/PHP/BUGS.md` `PHP-3`).
 */
return new Test(
   description: 'Poll: Kernel critical section masks pcntl_async_signals(true) during mutations, restores on throw, and wakes untimed wait(null)',
   skip: (class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1')
      || function_exists('pcntl_async_signals') === false
      || function_exists('pcntl_fork') === false,
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('Could not create socket pair.');
      }

      $scheme = 'bootglyasyncwrap' . getmypid();
      $WrapClass = new class {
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
      stream_wrapper_register($scheme, $WrapClass::class);

      // ! A child that signals this process until it is killed
      $besiege = static function (int $pause): int {
         $parentPid = (int) getmypid();
         $childPid = pcntl_fork();
         if ($childPid === 0) {
            // ? Not by what `posix_kill()` answers: a parent that died takes signals until it is reaped
            while (posix_getppid() === $parentPid) {
               posix_kill($parentPid, SIGUSR1);
               usleep($pause);
            }
            posix_kill(posix_getpid(), SIGKILL);
         }

         return $childPid;
      };
      // ! Whether that child still signals, asked before every round of a leg: each 64th round waits for
      //   its next signal, up to 30 s. The scheduler starts and stops the child at any time, and a round
      //   that no signal could reach must not use up the leg's rounds
      $attend = static function (int $round): bool {
         // ? Darwin has no such wait: a leg only counts its rounds there
         if ($round % 64 !== 0 || function_exists('pcntl_sigtimedwait') === false) {
            return true;
         }

         pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1]);
         $signal = pcntl_sigtimedwait([SIGUSR1], $info, 30);
         pcntl_sigprocmask(SIG_UNBLOCK, [SIGUSR1]);

         return $signal === SIGUSR1;
      };

      $prevAsync = pcntl_async_signals(false);
      $prevHandler = pcntl_signal_get_handler(SIGUSR1);
      $prevUsr2 = pcntl_signal_get_handler(SIGUSR2);
      $Loop = new Poll($Connections);
      $WrapStream = null;
      $ThrowStream = null;
      try {
         pcntl_async_signals(true);

         // # 1. Guard::mask() actually masks async signals INSIDE stream_cast() (check) and stream_close() (flush),
         //      and restores pcntl_async_signals(true) even when stream_cast() throws
         $WrapClass::$Inner = $Pair[0];
         $WrapStream = fopen("{$scheme}://mask-check", 'r+');
         if ($WrapStream === false) {
            throw new RuntimeException('Could not open async wrapper stream.');
         }
         $asyncDuringCast = null;
         $WrapClass::$OnCast = static function () use (&$asyncDuringCast): void {
            $asyncDuringCast = pcntl_async_signals();
         };
         $added = $Loop->add($WrapStream, Poll::EVENT_READ, null);
         $asyncAfterAdd = pcntl_async_signals();

         $deleted = $Loop->del($WrapStream, Poll::EVENT_READ);
         $asyncAfterDel = pcntl_async_signals();

         // Trigger stream_close() inside Kernel::flush() during loop() where Watcher drops last ref
         $asyncDuringFlushClose = null;
         $WrapStream2 = fopen("{$scheme}://mask-flush", 'r+');
         if ($WrapStream2 === false) {
            throw new RuntimeException('Could not open async flush stream.');
         }
         $Loop->add($WrapStream2, Poll::EVENT_READ, null);
         $FlushTarget = $WrapStream2;
         unset($WrapStream2);
         $WrapClass::$OnClose = static function () use (&$asyncDuringFlushClose): void {
            $asyncDuringFlushClose = pcntl_async_signals();
         };
         $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$FlushTarget): void {
            $Loop->del($FlushTarget, Poll::EVENT_READ);
            $FlushTarget = null;
         });
         $Loop->defer(microtime(true) + 0.03, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $asyncAfterFlush = pcntl_async_signals();

         // Throwing inside stream_cast() must still restore pcntl_async_signals(true)
         $ThrowStream = fopen("{$scheme}://mask-throw", 'r+');
         if ($ThrowStream === false) {
            throw new RuntimeException('Could not open async throw stream.');
         }
         $asyncDuringThrowCast = null;
         $WrapClass::$OnCast = static function () use (&$asyncDuringThrowCast): void {
            $asyncDuringThrowCast = pcntl_async_signals();
            throw new RuntimeException('CAST_MASK_BOOM');
         };
         $admittedThrow = $Loop->add($ThrowStream, Poll::EVENT_READ, null);
         $asyncAfterThrow = pcntl_async_signals();

         yield assert(
            assertion: $added === true
               && $deleted === true
               && $asyncDuringCast === false
               && $asyncDuringFlushClose === false
               && $asyncDuringThrowCast === false
               && $admittedThrow === false
               && $asyncAfterAdd === true
               && $asyncAfterDel === true
               && $asyncAfterFlush === true
               && $asyncAfterThrow === true,
            description: 'Kernel critical sections disable pcntl_async_signals inside stream_cast()/stream_close() and restore true across normal and throwing exits — observed: '
               . json_encode([
                  $added, $deleted, $asyncDuringCast, $asyncDuringFlushClose, $asyncDuringThrowCast,
                  $admittedThrow, $asyncAfterAdd, $asyncAfterDel, $asyncAfterFlush, $asyncAfterThrow,
               ])
         );

         // # 2. Untimed wait(null) (ZERO defer() timers in parent!) woken by signal under pcntl_async_signals(true)
         $Reader = new class {
            public function reading (mixed $Socket): void { @fread($Socket, 64); }
         };
         $Loop->add($Pair[0], Poll::EVENT_READ, $Reader);
         $sigFired = 0;
         $watchdogFired = false;
         $Loop->trap(SIGUSR1, static function () use ($Loop, &$sigFired): void {
            $sigFired++;
            $Loop->loop = false;
         });
         $Loop->trap(SIGUSR2, static function () use ($Loop, &$watchdogFired): void {
            $watchdogFired = true;
            $Loop->loop = false;
         });
         // ! Set $Loop->loop = true BEFORE pcntl_fork() so early SIGUSR1 delivery cannot be overwritten
         $Loop->loop = true;
         $loopPid = (int) getmypid();
         $pid = pcntl_fork();
         if ($pid === 0) {
            // ! Each signal goes to a loop asleep in its wait (or that did not sleep for 30 s). SIGUSR2 is
            //   the watchdog: still asleep 400 ms after SIGUSR1 is a wait that signal did not end. The
            //   bound counts from the signal, so a child that starts late does not use it up, nor does a
            //   woken loop that has no CPU yet
            foreach ([SIGUSR1 => 25_000, SIGUSR2 => 400_000] as $signal => $pause) {
               usleep($pause);
               $turns = 0;
               while (
                  preg_match('/^\d+ \(.*\) [^S]/s', (string) @file_get_contents("/proc/{$loopPid}/stat")) === 1
                  && ++$turns < 30_000
               ) {
                  usleep(1_000);
               }
               posix_kill($loopPid, $signal);
            }
            posix_kill(posix_getpid(), SIGKILL);
         }
         $elapsedMs = 0.0;
         try {
            $started = microtime(true);
            // ! NO defer() timer here: $wait is strictly null -> tests untimed wait(null) wakeup
            $Loop->loop();
            $elapsedMs = (microtime(true) - $started) * 1000;
         }
         finally {
            if ($pid > 0) {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $st);
            }
         }
         $asyncAfterSignal = pcntl_async_signals();

         yield assert(
            assertion: $sigFired === 1 && $watchdogFired === false && $asyncAfterSignal === true,
            description: "Signal under pcntl_async_signals(true) wakes untimed await(null) promptly and keeps async mode intact — observed: sig={$sigFired}, watchdog="
               . var_export($watchdogFired, true) . ", elapsed={$elapsedMs}ms, async=" . var_export($asyncAfterSignal, true)
         );

         // # 3. Pre-wait $Changed short-circuit inside Kernel::await(null): a queued SIGUSR1 mutating state
         //      at await()'s pre-wait dispatch aborts untimed Context::wait(null) before blocking (R22-H11)
         $Loop->untrap(SIGUSR1);
         $Loop->untrap(SIGUSR2);
         $Loop2 = new Poll($Connections);
         $preElapsedMs = 0.0;
         $mutatedBefore = true;
         $mutated = false;
         $wdHit = false;
         $awaitRes = false;
         try {
            $Loop2->add($Pair[0], Poll::EVENT_READ, $Reader);
            $Loop2->trap(SIGUSR1, static function () use (&$mutated): void {
               $mutated = true;
            });
            $Loop2->trap(SIGUSR2, static function () use (&$wdHit): void {
               $wdHit = true;
            });

            $Kernel2 = (fn () => $this->Kernel)->call($Loop2);
            $reads2 = (fn () => $this->reads)->call($Loop2);
            $writes2 = (fn () => $this->writes)->call($Loop2);
            $Changed = static function () use (&$mutated): bool {
               return $mutated;
            };

            // Queue SIGUSR1 while temporarily masked, then re-enable async signals without dispatching yet
            pcntl_async_signals(false);
            posix_kill(posix_getpid(), SIGUSR1);
            pcntl_async_signals(true);
            $mutatedBefore = $mutated;

            // Watchdog child in dedicated try/finally in case await(null) erroneously entered blocking wait
            $wd = pcntl_fork();
            if ($wd === 0) {
               usleep(500_000);
               posix_kill(posix_getppid(), SIGUSR2);
               posix_kill(posix_getpid(), SIGKILL);
               exit(0);
            }
            try {
               $t0 = microtime(true);
               $awaitRes = $Kernel2->await(null, false, $reads2, $writes2, true, $Changed);
               $preElapsedMs = (microtime(true) - $t0) * 1000;
            }
            finally {
               if ($wd > 0) {
                  posix_kill($wd, SIGKILL);
                  pcntl_waitpid($wd, $st2);
               }
            }
         }
         finally {
            $Loop2->destroy();
         }

         yield assert(
            assertion: $mutatedBefore === false
               && $mutated === true
               && $awaitRes === []
               && $wdHit === false
               && $preElapsedMs < 250,
            description: 'Kernel::await(null) pre-wait dispatch invokes $Changed and returns [] without entering blocking wait — observed: '
               . json_encode([$mutatedBefore, $mutated, $awaitRes, $wdHit, round($preElapsedMs, 1)])
         );

         // # 6. R27-H2 (R29-M4): async signal forking + disabling pcntl_async_signals(false)
         // during ready-watcher collection (Poll::loop under gc_disable()) must still trigger
         // the post-collection $collectAsync guard so the child abandons the parent epoll fd
         // BEFORE dispatching $PkgH2->reading()
         $LoopH2 = new Poll($Connections);
         $PairsH2 = [];
         $hitInCollectH2 = false;
         $childRcH2 = -1;
         $childH2 = -1;
         $parentPidH2 = (int) getmypid();
         try {
            $PkgH2 = new class($LoopH2, $parentPidH2) {
               private Poll $Loop;
               private int $parentPid;
               public function __construct (Poll $Loop, int $parentPid) { $this->Loop = $Loop; $this->parentPid = $parentPid; }
               public function reading (mixed $Socket): void
               {
                  if (getmypid() !== $this->parentPid) {
                     $KCh = (fn () => $this->Kernel)->call($this->Loop);
                     $bad = $KCh->open && $KCh->pid === $this->parentPid;
                     exit($bad ? 2 : 0);
                  }
               }
            };
            for ($i = 0; $i < 120; $i++) {
               $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($P === false) {
                  throw new RuntimeException('Could not create socket pair.');
               }
               stream_set_blocking($P[0], false);
               stream_set_blocking($P[1], false);
               $LoopH2->add($P[0], Poll::EVENT_READ, $PkgH2);
               fwrite($P[1], 'x');
               $PairsH2[] = $P;
            }
            pcntl_signal(SIGUSR1, static function () use ($LoopH2, $parentPidH2, &$hitInCollectH2, &$childRcH2): void {
               if ($hitInCollectH2 || gc_enabled() || getmypid() !== $parentPidH2) {
                  return;
               }
               $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
               $inLoop = (($trace[1]['class'] ?? '') === Poll::class && ($trace[1]['function'] ?? '') === 'loop')
                  || (($trace[2]['class'] ?? '') === Poll::class && ($trace[2]['function'] ?? '') === 'loop');
               if ($inLoop === false) {
                  return;
               }
               $hitInCollectH2 = true;
               $p = pcntl_fork();
               if ($p === 0) {
                  // Child disables async signals WITHOUT stopping loop -> only $collectAsync guard saves it
                  pcntl_async_signals(false);

                  return;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRcH2 = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
               pcntl_async_signals(false);
               $LoopH2->loop = false;
            }, false);
            pcntl_async_signals(true);
            $childH2 = $besiege(100);
            // ! The handler above ends the loop at its first hit; this ends a loop never hit
            $LoopH2->defer(microtime(true) + 30.0, static function () use ($LoopH2): void {
               $LoopH2->loop = false;
            });
            $LoopH2->loop();
            if (getmypid() !== $parentPidH2) {
               exit(3);
            }
         }
         finally {
            if ($childH2 > 0) {
               @posix_kill($childH2, SIGKILL);
               pcntl_waitpid($childH2, $stH2);
            }
            pcntl_async_signals(false);
            $LoopH2->destroy();
            foreach ($PairsH2 as $P) {
               fclose($P[0]);
               fclose($P[1]);
            }
         }

         yield assert(
            assertion: $hitInCollectH2 === true && $childRcH2 === 0,
            description: 'Poll::loop() $collectAsync guard abandons parent Context when async signal forks and disables pcntl_async_signals(false) mid-collection — observed: '
               . json_encode([$hitInCollectH2, $childRcH2])
         );

         // # 7. R29-H1 / R30-H2 / R30-M3 / R30-M6 / R31-M3 / R31-M4: bounded-FD single-signal throw torture
         // across Poll::schedule()/del(), direct unmasked Fibers::schedule()/retract(), Poll::DETACH, and Timers::cancel()/fire()
         // must never leak gc_enabled() === false, desync $Fibers->awaited, or orphan active watchers;
         // Timers runs no handler at all while the collector is off
         $LoopH1 = new Poll($Connections);
         $PBaseH1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($PBaseH1 === false) {
            throw new RuntimeException('Could not create socket pair.');
         }
         $gcMaskedThrowsH1 = 0;
         $throwsCaughtH1 = 0;
         $cancelThrowsH1 = 0;
         $armedRunsH1 = 0;
         $gcLeakH1 = false;
         $desyncH1 = false;
         $orphanWatchH1 = false;
         $childH1 = -1;
         $parentPidH1 = (int) getmypid();
         try {
            $LoopH1->add($PBaseH1[0], Poll::EVENT_READ, null);
            $armModeH1 = 0; // 0=off, 1=throw once if gc disabled, 2=throw once unconditionally
            pcntl_signal(SIGUSR1, static function () use (&$armModeH1, &$armedRunsH1): void {
               if ($armModeH1 === 1) {
                  $armedRunsH1++;
               }
               if ($armModeH1 === 2 || ($armModeH1 === 1 && gc_enabled() === false)) {
                  $armModeH1 = 0;
                  throw new RuntimeException('ASYNC_GC_ABORT');
               }
            }, false);
            pcntl_async_signals(true);
            $childH1 = $besiege(20);
            $FibersH1 = (fn () => $this->Fibers)->call($LoopH1);
            $KernelH1 = (fn () => $this->Kernel)->call($LoopH1);
            $TimersH1 = (fn () => $this->Timers)->call($LoopH1);
            // (a) Narrow Guard::mask() inside Fibers::queue()/retract()/evict()/withdraw() (bound & unbound) and Poll::del() prevents throws while gc_enabled() === false (R32-M5)
            for ($iter = 0; $iter < 200 && $attend($iter); $iter++) {
               $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($P === false) {
                  throw new RuntimeException('Could not create socket pair.');
               }
               $idP = (int) $P[0];
               try {
                  $F = new Fiber(static function () use ($P): void { Fiber::suspend($P[0]); });
                  $F->start();
                  $LoopH1->bind($F, static function (): void {}, static function (): void {});
                  $FU = new Fiber(static function () use ($P): void { Fiber::suspend($P[0]); });
                  $FU->start();
                  try {
                     $armModeH1 = 1;
                     $LoopH1->schedule($F, $P[0], Poll::SCHEDULE_READ);
                     $seat = (int) array_key_first($FibersH1->awaitingReads[$idP] ?? []);
                     if ($seat > 0) {
                        (function () use ($F, $idP, $seat): void {
                           $reads = &$this->reads;
                           $writes = &$this->writes;
                           $c = $this->connecting;
                           $r = $this->reading;
                           $w = $this->writing;
                           (function () use ($F, $idP, $seat, &$reads, &$writes, $c, $r, $w): void {
                              $this->retract($F, $idP, Poll::SCHEDULE_READ, $seat, $reads, $writes, $c, $r, $w);
                           })->call($this->Fibers);
                        })->call($LoopH1);
                     }
                     $LoopH1->schedule($F, $P[0], Poll::SCHEDULE_READ);
                     $LoopH1->schedule($F, Poll::DETACH);
                     // Unbound DETACH exercises standalone Fibers::withdraw() ($masked === false) Guard::mask()
                     $LoopH1->schedule($FU, $P[0], Poll::SCHEDULE_READ);
                     $LoopH1->schedule($FU, Poll::DETACH);
                     // Live Poll::add() + Poll::del() exercises slow-path Poll::del() Guard::mask() on a populated slot
                     $LoopH1->add($P[0], Poll::EVENT_READ, new stdClass);
                     $LoopH1->del($P[0], Poll::EVENT_READ);
                     $armModeH1 = 0;
                  }
                  catch (RuntimeException $E) {
                     $armModeH1 = 0;
                     if ($E->getMessage() === 'ASYNC_GC_ABORT') {
                        $gcMaskedThrowsH1++;
                     }
                     else {
                        throw $E;
                     }
                  }
                  if (gc_enabled() === false) {
                     $gcLeakH1 = true;
                     gc_enable();
                  }
                  $LoopH1->schedule($F, Poll::DETACH);
                  $LoopH1->schedule($FU, Poll::DETACH);
                  $LoopH1->del($P[0], Poll::EVENT_READ);
                  unset($F, $FU);
               }
               finally {
                  fclose($P[0]);
                  fclose($P[1]);
               }
            }
            // (b) Direct unmasked Fibers::schedule()/queue() + retract() under single unconditional throwing SIGUSR1 (bounded to 4 open FDs)
            for ($iter = 0; $iter < 1500 && $throwsCaughtH1 < 20 && $attend($iter); $iter++) {
               $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($P === false) {
                  throw new RuntimeException('Could not create socket pair.');
               }
               $idP = (int) $P[0];
               try {
                  $F = new Fiber(static function () use ($P): void { Fiber::suspend($P[0]); });
                  $F->start();
                  try {
                     $armModeH1 = 2;
                     (function () use ($F, $P): void {
                        $this->Fibers->schedule(
                           $F,
                           $P[0],
                           Poll::SCHEDULE_READ,
                           $this->reads,
                           $this->writes,
                           $this->connecting,
                           $this->reading,
                           $this->writing,
                        );
                     })->call($LoopH1);
                     $seat = (int) array_key_first($FibersH1->awaitingReads[$idP] ?? []);
                     if ($seat > 0) {
                        (function () use ($F, $idP, $seat): void {
                           $reads = &$this->reads;
                           $writes = &$this->writes;
                           $c = $this->connecting;
                           $r = $this->reading;
                           $w = $this->writing;
                           (function () use ($F, $idP, $seat, &$reads, &$writes, $c, $r, $w): void {
                              $this->retract($F, $idP, Poll::SCHEDULE_READ, $seat, $reads, $writes, $c, $r, $w);
                           })->call($this->Fibers);
                        })->call($LoopH1);
                     }
                     $armModeH1 = 0;
                  }
                  catch (RuntimeException $E) {
                     $armModeH1 = 0;
                     if ($E->getMessage() === 'ASYNC_GC_ABORT') {
                        $throwsCaughtH1++;
                     }
                     else {
                        throw $E;
                     }
                  }
                  if (gc_enabled() === false) {
                     $gcLeakH1 = true;
                     gc_enable();
                  }
                  if ($FibersH1->awaited !== count($FibersH1->awaitingReads) + count($FibersH1->awaitingWrites)) {
                     $desyncH1 = true;
                  }
                  $hasReadP = (fn () => isSet($this->reads[$idP]))->call($LoopH1);
                  $hasWatchP = (fn () => isSet($this->Watchers[$idP]))->call($KernelH1);
                  if ($hasReadP === false && $hasWatchP === true) {
                     $orphanWatchH1 = true;
                  }
                  $LoopH1->del($P[0], Poll::EVENT_READ);
                  unset($F);
               }
               finally {
                  fclose($P[0]);
                  fclose($P[1]);
               }
            }
            // (c) R30-M3 / R31-M4 / R32-L5: Timers::cancel() (wall, monotonic, repeater) & fire() (multi-entry scan + unlink)
            // defer asynchronous signals across every heap change, so a handler never runs while the collector is off
            // (counted: signals dispatched inside the armed calls prove the window was hit)
            $armedRunsH1 = 0;
            for ($iter = 0; $iter < 60000 && $cancelThrowsH1 < 80 && $armedRunsH1 < 400 && $attend($iter); $iter++) {
               $modeC = $iter & 3;
               $tid = 0;
               $extraTids = [];
               if ($modeC === 0) {
                  $tid = $LoopH1->defer(microtime(true) + 60.0, static function (): void {});
               }
               else if ($modeC === 1) {
                  $tid = $LoopH1->defer((int) hrtime(true) + 60_000_000_000, static function (): void {});
               }
               else if ($modeC === 2) {
                  $tid = $LoopH1->repeat(60.0, static function (int $due): void {});
               }
               else {
                  $futureDeadline = microtime(true) + 60.0;
                  for ($b = 0; $b < 31; $b++) {
                     $extraTids[] = $LoopH1->defer($futureDeadline, static function (): void {});
                  }
                  $tid = $LoopH1->defer(microtime(true) - 1.0, static function (): void {});
               }
               try {
                  $armModeH1 = 1;
                  if ($modeC === 3) {
                     $TimersH1->tick();
                  }
                  else {
                     $LoopH1->cancel($tid);
                  }
                  $armModeH1 = 0;
               }
               catch (RuntimeException $E) {
                  $armModeH1 = 0;
                  if ($E->getMessage() === 'ASYNC_GC_ABORT') {
                     $cancelThrowsH1++;
                  }
                  else {
                     throw $E;
                  }
               }
               if (gc_enabled() === false) {
                  $gcLeakH1 = true;
                  gc_enable();
               }
               $LoopH1->cancel($tid);
               foreach ($extraTids as $extraTid) {
                  $LoopH1->cancel($extraTid);
               }
            }
            $armModeH1 = 0;
         }
         finally {
            $armModeH1 = 0;
            pcntl_async_signals(false);
            if ($childH1 > 0 && getmypid() === $parentPidH1) {
               @posix_kill($childH1, SIGKILL);
               while (pcntl_waitpid($childH1, $stH1) === -1 && pcntl_get_last_error() === PCNTL_EINTR) {}
            }
            $LoopH1->destroy();
            fclose($PBaseH1[0]);
            fclose($PBaseH1[1]);
         }

         yield assert(
            assertion: $gcMaskedThrowsH1 === 0
               && $throwsCaughtH1 >= 10
               && $cancelThrowsH1 === 0
               && $armedRunsH1 >= 100
               && $gcLeakH1 === false
               && $desyncH1 === false
               && $orphanWatchH1 === false
               && gc_enabled() === true,
            description: 'Fibers::queue()/retract()/evict()/withdraw() and Poll::del() stay GC-safe, synced, and orphan-free under throwing SIGUSR1 with bounded FDs, and no SIGUSR1 handler runs with the collector off inside Timers::cancel()/fire() — observed: '
               . json_encode([$gcMaskedThrowsH1, $throwsCaughtH1, $cancelThrowsH1, $armedRunsH1, $gcLeakH1, $desyncH1, $orphanWatchH1, gc_enabled()])
         );

         // # 8. R28-M1 (R30-M4): async SIGUSR1 firing on Poll::loop()'s post-flush getmypid()
         // (after Kernel::flush() returns with $Kernel->open === true and $Kernel->dirty === [])
         // forks a child that disables pcntl_async_signals(false) and drains the kick socket;
         // with $flushedPid === 0 in the async else-branch, the child routes to Kernel::await()
         // and renews immediately ($WrapM1::stream_cast() exits 0) instead of stalling on parent epoll fd
         $LoopM1 = new Poll($Connections);
         $KickM1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $DM1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $InnerM1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($KickM1 === false || $DM1 === false || $InnerM1 === false) {
            throw new RuntimeException('Could not create socket pair.');
         }
         $schemeM1 = 'bootglym1wrap' . getmypid();
         $WrapM1 = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static int $parentPid = 0;
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs)
            {
               if (self::$parentPid !== 0 && getmypid() !== self::$parentPid) {
                  exit(0);
               }

               return self::$Inner ?? false;
            }
         };
         stream_wrapper_register($schemeM1, $WrapM1::class);
         $WM1 = null;
         $hitM1 = false;
         $childRcM1 = -1;
         $childM1 = -1;
         $parentPidM1 = (int) getmypid();
         try {
            stream_set_blocking($KickM1[0], false);
            stream_set_blocking($KickM1[1], false);
            $WrapM1::$Inner = $InnerM1[0];
            $WrapM1::$parentPid = $parentPidM1;
            $WM1 = fopen($schemeM1 . '://x', 'r+');
            if ($WM1 === false) {
               throw new RuntimeException('Could not open wrapper stream.');
            }
            $KernelM1 = (fn () => $this->Kernel)->call($LoopM1);
            $PkgKickM1 = new class($KernelM1, $DM1) {
               private object $Kernel;
               /** @var array{0:resource,1:resource} */
               private array $DM1;
               /** @param array{0:resource,1:resource} $DM1 */
               public function __construct (object $Kernel, array $DM1) { $this->Kernel = $Kernel; $this->DM1 = $DM1; }
               public function reading (mixed $Socket): void
               {
                  // Keep Poll::loop() re-entering flush() -> post-flush getmypid() on every parent turn
                  $this->Kernel->mark((int) $this->DM1[0]);
               }
            };
            $LoopM1->add($KickM1[0], Poll::EVENT_READ, $PkgKickM1);
            $LoopM1->add($DM1[0], Poll::EVENT_READ, null);
            $LoopM1->add($WM1, Poll::EVENT_READ, null);
            fwrite($KickM1[1], 'k');
            $pollFileM1 = (new ReflectionClass(Poll::class))->getFileName();
            $pollLinesM1 = is_string($pollFileM1) ? (file($pollFileM1) ?: []) : [];
            pcntl_signal(SIGUSR1, static function () use ($LoopM1, $KernelM1, $KickM1, $parentPidM1, $pollLinesM1, &$hitM1, &$childRcM1): void {
               if ($hitM1 || getmypid() !== $parentPidM1 || gc_enabled() === false || $KernelM1->open === false || $KernelM1->dirty !== []) {
                  return;
               }
               $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
               if (
                  ($trace[1]['function'] ?? '') !== 'getmypid'
                  || ($trace[2]['class'] ?? '') !== Poll::class
                  || ($trace[2]['function'] ?? '') !== 'loop'
               ) {
                  return;
               }
               $ln = $trace[1]['line'] ?? 0;
               $ctx = implode('', array_slice($pollLinesM1, max(0, $ln - 12), 12));
               if (str_contains($ctx, '->flush(') === false) {
                  return;
               }
               $hitM1 = true;
               $p = pcntl_fork();
               if ($p === 0) {
                  // Disable async signals and drain $KickM1 so a stale $flushedPid stalls on parent epoll fd until defer exits 3
                  pcntl_async_signals(false);
                  @fread($KickM1[0], 16);

                  return;
               }
               if ($p > 0) {
                  pcntl_waitpid($p, $st);
                  $childRcM1 = pcntl_wifexited($st) ? pcntl_wexitstatus($st) : -1;
               }
               pcntl_async_signals(false);
               $LoopM1->loop = false;
            }, false);
            pcntl_async_signals(true);
            $childM1 = $besiege(15);
            // ! The handler above ends the loop at its first hit; this ends a loop never hit, and the
            //   forked child's when it stalls
            $LoopM1->defer(microtime(true) + 30.0, static function () use ($LoopM1): void {
               $LoopM1->loop = false;
            });
            $LoopM1->loop();
            if (getmypid() !== $parentPidM1) {
               exit(3);
            }
         }
         finally {
            pcntl_async_signals(false);
            if ($childM1 > 0 && getmypid() === $parentPidM1) {
               @posix_kill($childM1, SIGKILL);
               while (pcntl_waitpid($childM1, $stM1) === -1 && pcntl_get_last_error() === PCNTL_EINTR) {}
            }
            $WrapM1::$parentPid = 0;
            $WrapM1::$Inner = null;
            $LoopM1->destroy();
            if (is_resource($WM1)) {
               fclose($WM1);
            }
            @stream_wrapper_unregister($schemeM1);
            fclose($KickM1[0]);
            fclose($KickM1[1]);
            fclose($DM1[0]);
            fclose($DM1[1]);
            fclose($InnerM1[0]);
            fclose($InnerM1[1]);
         }

         yield assert(
            assertion: $hitM1 === true && $childRcM1 === 0,
            description: 'Poll::loop() post-flush async fork + disable never reuses stale $flushedPid on parent epoll fd — observed: '
               . json_encode([$hitM1, $childRcM1])
         );

         // # 9. R30-M1: Poll::schedule() does not hold Guard::mask() across synchronous userland
         // Fiber/binding/observer execution (reject() and conclude()) and preserves explicit pcntl_async_signals(false)
         $LoopM1s = new Poll($Connections);
         $MemM1s = fopen('php://memory', 'r+');
         if ($MemM1s === false) {
            throw new RuntimeException('Could not open php://memory.');
         }
         $seenEnterM1s = null;
         $seenFiberM1s = null;
         $seenLeaveM1s = null;
         $afterRejectM1s = null;
         $seenObsM1s = null;
         $afterConcludeM1s = null;
         try {
            $FRejM1s = new Fiber(static function () use ($MemM1s, &$seenFiberM1s): void {
               try {
                  Fiber::suspend($MemM1s);
               }
               catch (Throwable) {
                  $seenFiberM1s = pcntl_async_signals();
                  pcntl_async_signals(false);
               }
            });
            $FRejM1s->start();
            $LoopM1s->bind(
               $FRejM1s,
               static function () use (&$seenEnterM1s): void { $seenEnterM1s = pcntl_async_signals(); },
               static function () use (&$seenLeaveM1s): void { $seenLeaveM1s = pcntl_async_signals(); },
            );
            pcntl_async_signals(true);
            $LoopM1s->schedule($FRejM1s, $MemM1s, Poll::SCHEDULE_READ);
            $afterRejectM1s = pcntl_async_signals();

            $FTermM1s = new Fiber(static function (): void {});
            $FTermM1s->start();
            $TokM1s = Cancellation::open($FTermM1s);
            $TokM1s->observe(static function () use (&$seenObsM1s): void {
               $seenObsM1s = pcntl_async_signals();
               pcntl_async_signals(false);
            });
            $LoopM1s->bind($FTermM1s, static function (): void {}, static function (): void {});
            pcntl_async_signals(true);
            $LoopM1s->schedule($FTermM1s, null);
            $afterConcludeM1s = pcntl_async_signals();
         }
         finally {
            pcntl_async_signals(false);
            $LoopM1s->destroy();
            fclose($MemM1s);
         }

         yield assert(
            assertion: $seenEnterM1s === true
               && $seenFiberM1s === true
               && $seenLeaveM1s === false
               && $afterRejectM1s === false
               && $seenObsM1s === true
               && $afterConcludeM1s === false,
            description: 'Poll::schedule() keeps userland reject()/conclude() callbacks unmasked and preserves explicit pcntl_async_signals(false) — observed: '
               . json_encode([$seenEnterM1s, $seenFiberM1s, $seenLeaveM1s, $afterRejectM1s, $seenObsM1s, $afterConcludeM1s])
         );

         // # 10. R31-H1..H4, R31-M1..M2 & R32-H1..H6: deterministic single-signal async throw & GC proofs for
         // Fibers::park() (+ GC safety), Fibers::evict() (withdraw + $Drops + EINTR-safe PHP-1 guarded $Enter/$Leave),
         // Fibers::queue() fail-closed $reject, Poll::add() sync/async/slow/else + Kernel::check() Context Watcher orphan & GC,
         // Timers::compact() (+ repeater mask & $Dtor discard), Fibers::withdraw() $Drops drain, and Poll::del() $Queued safety
         $Loop10 = new Poll($Connections);
         $PBase10 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Inner10 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($PBase10 === false || $Inner10 === false) {
            throw new RuntimeException('Could not create socket pair.');
         }
         $scheme10 = 'bootglyr31wrap' . getmypid();
         $Wrap10 = new class {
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
         stream_wrapper_register($scheme10, $Wrap10::class);
         $throwsPark10 = 0;
         $parkTears10 = 0;
         $parkGcBad10 = 0;
         $throwsEvict10 = 0;
         $evictForks10 = 0;
         $evictTears10 = 0;
         $evictPhp1Bad10 = 0;
         $evictSkippedClose10 = 0;
         $throwsQueue10 = 0;
         $queueOrphans10 = 0;
         $throwsAddSync10 = 0;
         $throwsAddAsync10 = 0;
         $throwsAddSlow10 = 0;
         $throwsAddElse10 = 0;
         $addOrphans10 = 0;
         $addCtxOrphans10 = 0;
         $addReAddFails10 = 0;
         $addGcLeaks10 = 0;
         $throwsCompact10 = 0;
         $compactTears10 = 0;
         $compactDtorHijack10 = 0;
         $throwsWithdraw10 = 0;
         $withdrawSkippedClose10 = 0;
         $throwsDel10 = 0;
         $delFiberLost10 = 0;
         $child10 = -1;
         $parentPid10 = (int) getmypid();
         try {
            $Loop10->add($PBase10[0], Poll::EVENT_READ, null);
            $Fibers10 = (fn () => $this->Fibers)->call($Loop10);
            $Kernel10 = (fn () => $this->Kernel)->call($Loop10);
            $Timers10 = (fn () => $this->Timers)->call($Loop10);
            $arm10 = false;
            $filter10 = '';
            $sigFired10 = false;
            $syncThrew10 = false;
            $queueWatchId10 = 0;
            pcntl_signal(SIGUSR1, static function () use (
               &$arm10,
               &$filter10,
               &$sigFired10,
               &$syncThrew10,
               &$queueWatchId10,
               &$queueOrphans10,
               &$compactTears10,
               $Kernel10,
            ): void {
               if ($arm10 === false) {
                  return;
               }
               if ($filter10 === 'park') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                  $inPark = false;
                  foreach ($bt as $fr) {
                     if (($fr['class'] ?? '') === Fibers::class && ($fr['function'] ?? '') === 'park') {
                        $inPark = true;
                        break;
                     }
                  }
                  if ($inPark === false) {
                     return;
                  }
               }
               else if ($filter10 === 'evict') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                  if (
                     ($bt[2]['class'] ?? '') !== Guard::class
                     || ($bt[2]['function'] ?? '') !== 'sync'
                     || ($bt[3]['class'] ?? '') !== Fibers::class
                     || ($bt[3]['function'] ?? '') !== 'evict'
                  ) {
                     return;
                  }
               }
               else if ($filter10 === 'queue') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                  if (
                     ($bt[2]['class'] ?? '') !== Guard::class
                     || ($bt[2]['function'] ?? '') !== 'sync'
                     || ($bt[3]['class'] ?? '') !== Fibers::class
                     || ($bt[3]['function'] ?? '') !== 'queue'
                  ) {
                     return;
                  }
                  $watchAlive = (fn () => isSet($this->Watchers[$queueWatchId10]))->call($Kernel10);
                  if ($watchAlive) {
                     $queueOrphans10++;
                  }
               }
               else if ($filter10 === 'check_gc') {
                  if (gc_enabled()) {
                     return;
                  }
               }
               else if ($filter10 === 'slow_check') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6);
                  if (($bt[2]['class'] ?? '') === Guard::class) {
                     return;
                  }
               }
               else if ($filter10 === 'add_frame') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5);
                  if (($bt[1]['class'] ?? '') !== Poll::class && ($bt[2]['class'] ?? '') !== Poll::class) {
                     return;
                  }
               }
               else if ($filter10 === 'getmypid_del') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
                  if (($bt[1]['function'] ?? '') !== 'getmypid' || ($bt[2]['class'] ?? '') !== Poll::class || ($bt[2]['function'] ?? '') !== 'del') {
                     return;
                  }
               }
               else if ($filter10 === 'getmypid_evict') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
                  if (($bt[1]['function'] ?? '') !== 'getmypid' || ($bt[2]['class'] ?? '') !== Fibers::class || ($bt[2]['function'] ?? '') !== 'evict') {
                     return;
                  }
               }
               else if ($filter10 === 'getmypid_withdraw') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
                  if (($bt[1]['function'] ?? '') !== 'getmypid' || ($bt[2]['class'] ?? '') !== Fibers::class || ($bt[2]['function'] ?? '') !== 'withdraw') {
                     return;
                  }
               }
               else if ($filter10 === 'compact') {
                  if (gc_enabled() === false) {
                     $compactTears10++;
                  }
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5);
                  $arm10 = false;
                  $sigFired10 = ($bt[2]['class'] ?? '') === Guard::class && ($bt[2]['function'] ?? '') === 'sync';
                  throw new RuntimeException('R31_SIG');
               }
               else if ($filter10 === 'sync') {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                  if (($bt[1]['function'] ?? '') !== 'pcntl_signal_dispatch') {
                     return;
                  }
               }
               $btTop = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5);
               $syncThrew10 = ($btTop[2]['class'] ?? '') === Guard::class && ($btTop[2]['function'] ?? '') === 'sync';
               $arm10 = false;
               $sigFired10 = true;
               throw new RuntimeException('R31_SIG');
            }, false);
            pcntl_async_signals(true);
            $child10 = $besiege(15);

            // (a) R31-H2 & R32-H5: Fibers::park() masks async signals (filtered to park frames) and never triggers masked GC
            $filter10 = 'park';
            for ($iter = 0; $iter < 6000 && $throwsPark10 < 15 && $attend($iter); $iter++) {
               $F = new Fiber(static function (): void { Fiber::suspend(); });
               $F->start();
               try {
                  $arm10 = true;
                  $Loop10->schedule($F, null);
                  $arm10 = false;
               }
               catch (RuntimeException $E) {
                  $arm10 = false;
                  if ($E->getMessage() === 'R31_SIG') {
                     $throwsPark10++;
                  }
                  else {
                     throw $E;
                  }
               }
               $Loop10->schedule($F, Poll::DETACH);
               $stillFibers = (fn () => $this->Fibers !== [])->call($Fibers10);
               $stillTicks = (fn () => $this->Ticks !== null && isSet($this->Ticks[$F]))->call($Fibers10);
               if ($stillFibers || $Fibers10->queued || $stillTicks) {
                  $parkTears10++;
               }
               unset($F);
            }
            $filter10 = '';
            // R32-H5 & R33-H5 / R33-M3: deterministic GC-at-threshold sweep (direct park() + schedule() slacks 1..5)
            // checks BOTH no masked GC AND no mid-unset $graves/$Graveyard tear inside __destruct()
            foreach ([false, true] as $amPark) {
               foreach ([0, 1, 2, 3, 4, 5] as $slackPg) {
                  $LoopPg = new Poll($Connections);
                  $FibPg = (fn () => $this->Fibers)->call($LoopPg);
                  try {
                     $FPg = new Fiber(static function (): void { Fiber::suspend(); });
                     $FPg->start();
                     $LoopPg->bind($FPg, static function (): void {}, static function (): void {});
                     $LoopPg->schedule($FPg, Poll::DETACH); // bury $FPg in $Graveyard
                     $badInDtorPg = false;
                     gc_collect_cycles();
                     $APg = new class($FibPg, $amPark, $badInDtorPg) {
                        public mixed $other = null;
                        private object $Fib;
                        private bool $am;
                        private bool $bad;
                        public function __construct (object $Fib, bool $am, bool &$bad) { $this->Fib = $Fib; $this->am = $am; $this->bad = &$bad; }
                        public function __destruct ()
                        {
                           if ($this->am && pcntl_async_signals() === false) {
                              $this->bad = true;
                           }
                           $gr = (fn () => $this->graves)->call($this->Fib);
                           $cnt = (fn () => count($this->Graveyard))->call($this->Fib);
                           if ($gr !== ($cnt !== 0)) {
                              $this->bad = true;
                           }
                        }
                     };
                     $BPg = new stdClass; $APg->other = $BPg; $BPg->other = $APg; unset($APg, $BPg);
                     $tPg = gc_status()['threshold'];
                     $targetSlack = $slackPg === 0 ? 1 : $slackPg;
                     while (gc_status()['roots'] < $tPg - $targetSlack) { $O = new stdClass; $O->self = $O; $O = null; }
                     pcntl_async_signals($amPark);
                     if ($slackPg === 0) {
                        (fn () => $this->park($FPg))->call($FibPg);
                     }
                     else {
                        $LoopPg->schedule($FPg, null);
                     }
                     $asyncAfterPg = pcntl_async_signals();
                     pcntl_async_signals(false);
                     $gravesPg = (fn () => $this->graves)->call($FibPg);
                     $gCntPg = (fn () => count($this->Graveyard))->call($FibPg);
                     if ($badInDtorPg || $gravesPg || $gCntPg !== 0 || ($amPark && $asyncAfterPg === false)) {
                        $parkGcBad10++;
                     }
                     unset($FPg);
                  }
                  finally {
                     pcntl_async_signals(false);
                     $LoopPg->destroy();
                  }
               }
            }
            pcntl_async_signals(true);

            // (b) R31-H1, R32-H2 & R32-H6: Fibers::evict() completes withdraw(), drains unpinned $Drops,
            // and runs EINTR-safe PHP-1 guarded $Enter/$Leave teardown even when Guard::sync() throws
            $Wrap10::$Inner = $Inner10[0];
            $filter10 = 'evict';
            for ($iter = 0; $iter < 6000 && $throwsEvict10 < 15 && $attend($iter); $iter++) {
               $W = fopen("{$scheme10}://ev{$iter}", 'r+');
               if ($W === false) {
                  throw new RuntimeException('Could not open wrapper stream.');
               }
               $wId = (int) $W;
               $F = null;
               try {
                  $F = new Fiber(static function (): void { Fiber::suspend(); });
                  $F->start();
                  $childRcEv = -1;
                  $sigFired10 = false;
                  $ForkerEv = new class($parentPid10, $sigFired10, $childRcEv, $evictForks10) {
                     private int $parentPid;
                     private bool $sigFired;
                     private int $childRc;
                     private int $forks;
                     public function __construct (int $parentPid, bool &$sigFired, int &$childRc, int &$forks)
                     {
                        $this->parentPid = $parentPid;
                        $this->sigFired = &$sigFired;
                        $this->childRc = &$childRc;
                        $this->forks = &$forks;
                     }
                     public function __destruct ()
                     {
                        if ($this->sigFired === false || getmypid() !== $this->parentPid) { return; }
                        $this->forks++;
                        $p = pcntl_fork();
                        if ($p === 0) { return; }
                        if ($p > 0) {
                           while (($w = pcntl_waitpid($p, $st)) === -1 && pcntl_get_last_error() === PCNTL_EINTR) {}
                           $this->childRc = ($w === $p && pcntl_wifexited($st)) ? pcntl_wexitstatus($st) : -1;
                        }
                     }
                  };
                  $CheckerEv = new class($Kernel10, $parentPid10) {
                     private object $Kernel;
                     private int $parentPid;
                     public function __construct (object $Kernel, int $parentPid) { $this->Kernel = $Kernel; $this->parentPid = $parentPid; }
                     public function __destruct ()
                     {
                        if (getmypid() !== $this->parentPid) {
                           exit(($this->Kernel->open && $this->Kernel->pid === $this->parentPid) ? 77 : 0);
                        }
                     }
                  };
                  $Loop10->bind(
                     $F,
                     static function () use ($ForkerEv): void { $_ = $ForkerEv; },
                     static function () use ($CheckerEv): void { $_ = $CheckerEv; },
                  );
                  unset($ForkerEv, $CheckerEv);
                  $Loop10->schedule($F, $W, Poll::SCHEDULE_READ);
                  $W = null;
                  $evictCloseRan10 = false;
                  $Wrap10::$OnClose = static function () use (&$evictCloseRan10): void { $evictCloseRan10 = true; };
                  $caughtEv10 = false;
                  try {
                     $arm10 = true;
                     $Loop10->schedule($F, Poll::DETACH);
                     $arm10 = false;
                  }
                  catch (RuntimeException $E) {
                     $arm10 = false;
                     if ($E->getMessage() === 'R31_SIG') {
                        $caughtEv10 = true;
                        $throwsEvict10++;
                     }
                     else {
                        throw $E;
                     }
                  }
                  if (getmypid() !== $parentPid10) {
                     exit(0);
                  }
                  $hasBinding = (fn () => $this->Bindings !== null && isSet($this->Bindings[$F]))->call($Fibers10);
                  $inAwait = isSet($Fibers10->awaitingReads[$wId]);
                  $hasRead = (fn () => isSet($this->reads[$wId]))->call($Loop10);
                  $hasWatch = (fn () => isSet($this->Watchers[$wId]))->call($Kernel10);
                  if ($hasBinding === false && ($inAwait || $hasRead || $hasWatch)) {
                     $evictTears10++;
                  }
                  if ($caughtEv10 && $hasBinding === false && $evictCloseRan10 === false) {
                     $evictSkippedClose10++;
                  }
                  if ($childRcEv !== 0 && $childRcEv !== -1) {
                     $evictPhp1Bad10++;
                  }
                  $sigFired10 = false;
                  $Wrap10::$OnClose = null;
                  $Loop10->schedule($F, Poll::DETACH);
                  if ($hasRead || $hasWatch) {
                     $Loop10->del($wId, Poll::EVENT_READ); // @phpstan-ignore argument.type
                  }
               }
               finally {
                  $Wrap10::$OnClose = null;
                  unset($F);
                  if (is_resource($W)) {
                     fclose($W);
                  }
               }
            }
            // Complementary R32-H2 pre-drain getmypid() probe inside Fibers::evict() (R33-M5)
            $filter10 = 'getmypid_evict';
            for ($iter = 0; $iter < 400 && $attend($iter); $iter++) {
               $W = fopen("{$scheme10}://evg{$iter}", 'r+');
               if ($W === false) {
                  throw new RuntimeException('Could not open wrapper stream.');
               }
               $wId = (int) $W;
               $F = new Fiber(static function (): void { Fiber::suspend(); });
               $F->start();
               $Loop10->bind($F, static function (): void {}, static function (): void {});
               $Loop10->schedule($F, $W, Poll::SCHEDULE_READ);
               $W = null;
               $evCloseG = false;
               $Wrap10::$OnClose = static function () use (&$evCloseG): void { $evCloseG = true; };
               $caughtG = false;
               try {
                  $arm10 = true;
                  $Loop10->schedule($F, Poll::DETACH);
                  $arm10 = false;
               }
               catch (RuntimeException $E) {
                  $arm10 = false;
                  if ($E->getMessage() === 'R31_SIG') {
                     $caughtG = true;
                  }
                  else {
                     throw $E;
                  }
               }
               $hasBindG = (fn () => $this->Bindings !== null && isSet($this->Bindings[$F]))->call($Fibers10);
               if ($caughtG && $hasBindG === false && $evCloseG === false) {
                  $evictSkippedClose10++;
               }
               $Wrap10::$OnClose = null;
               $Loop10->schedule($F, Poll::DETACH);
               if ((fn () => isSet($this->reads[$wId]))->call($Loop10) || (fn () => isSet($this->Watchers[$wId]))->call($Kernel10)) {
                  $Loop10->del($wId, Poll::EVENT_READ); // @phpstan-ignore argument.type
               }
               unset($F);
            }
            $filter10 = '';

            // (c) R31-H3, R32-M3 & R33-L3: Fibers::queue() binds $Token, cancels in stream_cast(), and drops $needCleanup
            // BEFORE Guard::sync($asyncPost) unmasks signals on fail-closed $reject
            $filter10 = 'queue';
            for ($iter = 0; $iter < 10000 && $throwsQueue10 < 40 && $attend($iter); $iter++) {
               $W = fopen("{$scheme10}://q{$iter}", 'r+');
               if ($W === false) {
                  throw new RuntimeException('Could not open wrapper stream.');
               }
               $wId = (int) $W;
               $queueWatchId10 = $wId;
               $F = null;
               try {
                  $F = new Fiber(static function () use ($W): void { Fiber::suspend($W); });
                  $F->start();
                  $Tok = Cancellation::open($F);
                  $Loop10->bind($F, static function (): void {}, static function (): void {});
                  $Wrap10::$OnCast = static function () use ($Tok, &$arm10): void {
                     $Tok->cancel();
                     $arm10 = true;
                  };
                  try {
                     $Loop10->schedule($F, $W, Poll::SCHEDULE_READ);
                     $arm10 = false;
                  }
                  catch (RuntimeException $E) {
                     $arm10 = false;
                     if ($E->getMessage() === 'R31_SIG') {
                        $throwsQueue10++;
                     }
                     else {
                        throw $E;
                     }
                  }
                  $hasRead = (fn () => isSet($this->reads[$wId]))->call($Loop10);
                  $hasWatch = (fn () => isSet($this->Watchers[$wId]))->call($Kernel10);
                  if ($hasRead === false && $hasWatch === true) {
                     $queueOrphans10++;
                  }
                  $Loop10->schedule($F, Poll::DETACH);
                  $Loop10->del($W, Poll::EVENT_READ);
               }
               finally {
                  $Wrap10::$OnCast = null;
                  unset($F);
                  fclose($W);
               }
            }
            $filter10 = '';

            // (d) R31-H4, R32-H1, R32-H3, R33-H2, R33-H3 & R33-M4: Poll::add() sync, async, slow-check, and sync-else paths
            // never orphan tracked OR untracked C Context Watchers (Context::wait(0) + re-add), keep post-sync async restored,
            // discard secondary $Old destructors, and never leak gc_enabled()
            fwrite($Inner10[1], 'r'); // keep readable so Context->wait(0) immediately detects any untracked Watcher
            foreach (['sync_fast', 'async_fast', 'sync_slow', 'sync_else'] as $addMode10) {
               $asyncMode10 = $addMode10 === 'async_fast';
               $targetHits10 = ($addMode10 === 'sync_fast' || $addMode10 === 'async_fast') ? 25 : 15;
               $filter10 = $addMode10 === 'sync_slow' ? 'slow_check' : '';
               pcntl_async_signals($asyncMode10);
               $hitsMode10 = 0;
               for ($iter = 0; $iter < 4000 && $hitsMode10 < $targetHits10 && $attend($iter); $iter++) {
                  $W = fopen("{$scheme10}://a{$iter}", 'r+');
                  if ($W === false) {
                     throw new RuntimeException('Could not open wrapper stream.');
                  }
                  $wId = (int) $W;
                  try {
                     $sigFired10 = false;
                     $syncThrew10 = false;
                     if ($addMode10 === 'sync_slow') {
                        $Kernel10->abandon();
                     }
                     else if ($addMode10 === 'sync_else') {
                        $OldElse = new class($syncThrew10) {
                           private bool $syncThrew;
                           public function __construct (bool &$syncThrew) { $this->syncThrew = &$syncThrew; }
                           public function __destruct ()
                           {
                              if ($this->syncThrew) {
                                 throw new RuntimeException('OLD_ELSE_BOOM');
                              }
                           }
                        };
                        $Loop10->add($W, Poll::EVENT_CONNECT, 'c');
                        $Loop10->add($W, Poll::EVENT_READ, $OldElse);
                        unset($OldElse);
                        $Loop10->del($W, Poll::EVENT_CONNECT); // unsets reads[$wId] & Watcher while keeping reading[$wId]
                     }
                     $Wrap10::$OnCast = static function () use (&$arm10): void {
                        pcntl_async_signals(true);
                        $arm10 = true;
                     };
                     $caughtAdd10 = false;
                     $added10 = false;
                     try {
                        $added10 = $Loop10->add($W, Poll::EVENT_READ, $addMode10 === 'sync_else' ? 'r2' : null);
                        $arm10 = false;
                     }
                     catch (RuntimeException $E) {
                        $arm10 = false;
                        if ($E->getMessage() === 'R31_SIG') {
                           $caughtAdd10 = true;
                           $hitsMode10++;
                        }
                        else {
                           throw $E;
                        }
                     }
                     $sigFired10 = false;
                     if ($caughtAdd10 === false && $added10 === true && pcntl_async_signals() === false) {
                        $addOrphans10++;
                     }
                     pcntl_async_signals(false);
                     if (gc_enabled() === false) {
                        $addGcLeaks10++;
                        gc_enable();
                     }
                     $hasRead = (fn () => isSet($this->reads[$wId]))->call($Loop10);
                     $hasWatch = (fn () => isSet($this->Watchers[$wId]))->call($Kernel10);
                     if ($hasRead === false) {
                        if ($hasWatch) {
                           $addOrphans10++;
                        }
                        $Ctx10 = (fn () => $this->Context)->call($Kernel10);
                        if ($Ctx10 !== null && count($Ctx10->wait(Duration::fromNanoseconds(0))) > 0) {
                           $addCtxOrphans10++;
                        }
                        if ($caughtAdd10 && $Loop10->add($W, Poll::EVENT_READ, null) === false) {
                           $addReAddFails10++;
                        }
                     }
                     $Loop10->del($W, Poll::EVENT_READ);
                     if ($addMode10 === 'sync_slow') {
                        $Loop10->add($PBase10[0], Poll::EVENT_READ, null);
                     }
                     pcntl_async_signals($asyncMode10);
                  }
                  finally {
                     $Wrap10::$OnCast = null;
                     fclose($W);
                  }
               }
               if ($addMode10 === 'sync_fast') {
                  $throwsAddSync10 = $hitsMode10;
               }
               else if ($addMode10 === 'async_fast') {
                  $throwsAddAsync10 = $hitsMode10;
               }
               else if ($addMode10 === 'sync_slow') {
                  $throwsAddSlow10 = $hitsMode10;
               }
               else {
                  $throwsAddElse10 = $hitsMode10;
               }
            }
            // Targeted GC-disabled sub-pass inside Kernel::check() in BOTH fast AND slow modes (R33-M4)
            $filter10 = 'check_gc';
            foreach ([false, true] as $slowGcMode) {
               pcntl_async_signals(false);
               for ($iter = 0; $iter < 1500 && $attend($iter); $iter++) {
                  $W = fopen("{$scheme10}://gc{$iter}", 'r+');
                  if ($W === false) {
                     throw new RuntimeException('Could not open wrapper stream.');
                  }
                  try {
                     if ($slowGcMode) {
                        $Kernel10->abandon();
                     }
                     $Wrap10::$OnCast = static function () use (&$arm10): void {
                        pcntl_async_signals(true);
                        $arm10 = true;
                     };
                     try {
                        $Loop10->add($W, Poll::EVENT_READ, null);
                        $arm10 = false;
                     }
                     catch (RuntimeException $E) {
                        $arm10 = false;
                        if ($E->getMessage() !== 'R31_SIG') {
                           throw $E;
                        }
                     }
                     pcntl_async_signals(false);
                     if (gc_enabled() === false) {
                        $addGcLeaks10++;
                        gc_enable();
                        break;
                     }
                     $Loop10->del($W, Poll::EVENT_READ);
                     if ($slowGcMode) {
                        $Loop10->add($PBase10[0], Poll::EVENT_READ, null);
                     }
                  }
                  finally {
                     $Wrap10::$OnCast = null;
                     fclose($W);
                  }
               }
            }
            // Targeted Poll::add-frame sub-pass on sync_fast (kills omitting admit() re-mask deterministically, R33-M4)
            $filter10 = 'add_frame';
            pcntl_async_signals(false);
            for ($iter = 0; $iter < 1500 && $attend($iter); $iter++) {
               $W = fopen("{$scheme10}://af{$iter}", 'r+');
               if ($W === false) {
                  throw new RuntimeException('Could not open wrapper stream.');
               }
               $wId = (int) $W;
               try {
                  $Wrap10::$OnCast = static function () use (&$arm10): void {
                     pcntl_async_signals(true);
                     $arm10 = true;
                  };
                  try {
                     $Loop10->add($W, Poll::EVENT_READ, null);
                     $arm10 = false;
                  }
                  catch (RuntimeException $E) {
                     $arm10 = false;
                     if ($E->getMessage() !== 'R31_SIG') {
                        throw $E;
                     }
                  }
                  pcntl_async_signals(false);
                  if ((fn () => isSet($this->reads[$wId]))->call($Loop10) === false && (fn () => isSet($this->Watchers[$wId]))->call($Kernel10)) {
                     $addOrphans10++;
                  }
                  $Loop10->del($W, Poll::EVENT_READ);
               }
               finally {
                  $Wrap10::$OnCast = null;
                  fclose($W);
               }
            }
            $filter10 = '';
            @fread($Inner10[0], 16);
            pcntl_async_signals(true);

            // (e) R31-M2 & R32-M6: Timers::cancel() triggering compact() masks signals (gc_enabled() === true in handler),
            // never truncates $Schedule, and discards secondary $Entry destructor throws when Guard::sync() throws
            $filter10 = 'compact';
            for ($round = 0; $round < 400 && $throwsCompact10 < 10 && $attend($round); $round++) {
               $ids = [];
               $sigFired10 = false;
               for ($i = 0; $i < 120; $i++) {
                  if ($i === 64) {
                     $BoomC = new class($sigFired10) {
                        private bool $sigFired;
                        public function __construct (bool &$sigFired) { $this->sigFired = &$sigFired; }
                        public function __destruct ()
                        {
                           if ($this->sigFired) {
                              throw new RuntimeException('COMPACT_DTOR_BOOM');
                           }
                        }
                     };
                     $ids[] = $Timers10->repeat(60.0 + $i * 0.001, static function (int $due) use ($BoomC): void { $_ = $BoomC; });
                     unset($BoomC);
                  }
                  else {
                     $ids[] = $Timers10->repeat(60.0 + $i * 0.001, static function (int $due): void {});
                  }
               }
               for ($i = 0; $i < 64; $i++) {
                  $Timers10->cancel($ids[$i]);
               }
               try {
                  $arm10 = true;
                  $Timers10->cancel($ids[64]);
                  $arm10 = false;
               }
               catch (RuntimeException $E) {
                  $arm10 = false;
                  if ($E->getMessage() === 'R31_SIG') {
                     $throwsCompact10++;
                  }
                  else if ($E->getMessage() === 'COMPACT_DTOR_BOOM') {
                     $compactDtorHijack10++;
                  }
                  else {
                     throw $E;
                  }
               }
               $sigFired10 = false;
               $repCnt = (fn () => count($this->Repeaters))->call($Timers10);
               $schedCnt = (fn () => $this->Schedule->count())->call($Timers10);
               if ($schedCnt < $repCnt || gc_enabled() === false) {
                  $compactTears10++;
                  if (gc_enabled() === false) {
                     gc_enable();
                  }
               }
               $Timers10->clear();
            }
            $filter10 = '';

            // (f) R31-M1 & R32-H2: Fibers::withdraw() drains $Drops in outer finally so stream_close() runs even when Guard::sync() throws
            $filter10 = 'sync';
            for ($iter = 0; $iter < 3000 && $throwsWithdraw10 < 15 && $attend($iter); $iter++) {
               $W = fopen("{$scheme10}://w{$iter}", 'r+');
               if ($W === false) {
                  throw new RuntimeException('Could not open wrapper stream.');
               }
               $wId = (int) $W;
               $F = new Fiber(static function (): void { Fiber::suspend(); });
               $F->start();
               $Loop10->schedule($F, $W, Poll::SCHEDULE_READ);
               $W = null;
               $closeRan10 = false;
               $Wrap10::$OnClose = static function () use (&$closeRan10): void { $closeRan10 = true; };
               $caughtW10 = false;
               try {
                  $arm10 = true;
                  $Loop10->schedule($F, Poll::DETACH);
                  $arm10 = false;
               }
               catch (RuntimeException $E) {
                  $arm10 = false;
                  if ($E->getMessage() === 'R31_SIG') {
                     $caughtW10 = true;
                  }
                  else {
                     throw $E;
                  }
               }
               $hasRead = (fn () => isSet($this->reads[$wId]))->call($Loop10);
               $hasWatch = (fn () => isSet($this->Watchers[$wId]))->call($Kernel10);
               if ($caughtW10 && $hasRead === false && $hasWatch === false) {
                  $throwsWithdraw10++;
                  if ($closeRan10 === false) {
                     $withdrawSkippedClose10++;
                  }
               }
               $Wrap10::$OnClose = null;
               $Loop10->schedule($F, Poll::DETACH);
               if ($hasRead || $hasWatch) {
                  $Loop10->del($wId, Poll::EVENT_READ); // @phpstan-ignore argument.type
               }
               unset($F);
            }
            // Complementary R32-H2 pre-drain getmypid() probe inside standalone Fibers::withdraw() (R33-M5)
            $filter10 = 'getmypid_withdraw';
            for ($iter = 0; $iter < 400 && $attend($iter); $iter++) {
               $W = fopen("{$scheme10}://wg{$iter}", 'r+');
               if ($W === false) {
                  throw new RuntimeException('Could not open wrapper stream.');
               }
               $wId = (int) $W;
               $F = new Fiber(static function (): void { Fiber::suspend(); });
               $F->start();
               $Loop10->schedule($F, $W, Poll::SCHEDULE_READ);
               $W = null;
               $wCloseG = false;
               $Wrap10::$OnClose = static function () use (&$wCloseG): void { $wCloseG = true; };
               $caughtWG = false;
               try {
                  $arm10 = true;
                  $Loop10->schedule($F, Poll::DETACH);
                  $arm10 = false;
               }
               catch (RuntimeException $E) {
                  $arm10 = false;
                  if ($E->getMessage() === 'R31_SIG') {
                     $caughtWG = true;
                  }
                  else {
                     throw $E;
                  }
               }
               $hasReadG = (fn () => isSet($this->reads[$wId]))->call($Loop10);
               $hasWatchG = (fn () => isSet($this->Watchers[$wId]))->call($Kernel10);
               if ($caughtWG && $hasReadG === false && $hasWatchG === false && $wCloseG === false) {
                  $withdrawSkippedClose10++;
               }
               $Wrap10::$OnClose = null;
               $Loop10->schedule($F, Poll::DETACH);
               if ($hasReadG || $hasWatchG) {
                  $Loop10->del($wId, Poll::EVENT_READ); // @phpstan-ignore argument.type
               }
               unset($F);
            }
            $filter10 = '';

            // (g) R32-H4 & R33-M5: Poll::del() never skips $Queued Fiber release under throwing SIGUSR1
            //     (covers BOTH Guard::sync() throws AND direct getmypid() inside Poll::del())
            foreach (['sync', 'getmypid_del'] as $delFilter10) {
               $filter10 = $delFilter10;
               $delHits10 = 0;
               for ($iter = 0; $iter < 3000 && $delHits10 < 10 && $attend($iter); $iter++) {
                  $P = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  if ($P === false) {
                     throw new RuntimeException('Could not create socket pair.');
                  }
                  $idP = (int) $P[0];
                  $F = null;
                  try {
                     $F = new Fiber(static function () use ($P): void { Fiber::suspend($P[0]); });
                     $F->start();
                     $Loop10->schedule($F, $P[0], Poll::SCHEDULE_READ);
                     try {
                        $arm10 = true;
                        $Loop10->del($P[0], Poll::EVENT_READ);
                        $arm10 = false;
                     }
                     catch (RuntimeException $E) {
                        $arm10 = false;
                        if ($E->getMessage() === 'R31_SIG') {
                           $delHits10++;
                           $throwsDel10++;
                        }
                        else {
                           throw $E;
                        }
                     }
                     $inAwait = isSet($Fibers10->awaitingReads[$idP]);
                     $inTick = (fn () => $this->Ticks !== null && isSet($this->Ticks[$F]))->call($Fibers10);
                     $inGrave = (fn () => isSet($this->Graveyard[spl_object_id($F)]))->call($Fibers10);
                     if ($inAwait === false && $inTick === false && $inGrave === false && $F->isSuspended()) {
                        $delFiberLost10++;
                     }
                     $Loop10->schedule($F, Poll::DETACH);
                     $Loop10->del($P[0], Poll::EVENT_READ);
                  }
                  finally {
                     unset($F);
                     fclose($P[0]);
                     fclose($P[1]);
                  }
               }
            }
            $filter10 = '';
            $arm10 = false;
         }
         finally {
            $arm10 = false;
            pcntl_async_signals(false);
            if ($child10 > 0 && getmypid() === $parentPid10) {
               @posix_kill($child10, SIGKILL);
               while (pcntl_waitpid($child10, $st10) === -1 && pcntl_get_last_error() === PCNTL_EINTR) {}
            }
            $Wrap10::$OnCast = null;
            $Wrap10::$OnClose = null;
            $Wrap10::$Inner = null;
            $Loop10->destroy();
            @stream_wrapper_unregister($scheme10);
            fclose($PBase10[0]);
            fclose($PBase10[1]);
            fclose($Inner10[0]);
            fclose($Inner10[1]);
         }

         yield assert(
            assertion: $throwsPark10 >= 5 && $parkTears10 === 0 && $parkGcBad10 === 0
               && $throwsEvict10 >= 5 && $evictForks10 >= 1 && $evictTears10 === 0 && $evictPhp1Bad10 === 0 && $evictSkippedClose10 === 0
               && $throwsQueue10 >= 5 && $queueOrphans10 === 0
               && $throwsAddSync10 >= 5 && $throwsAddAsync10 >= 5 && $throwsAddSlow10 >= 5 && $throwsAddElse10 >= 5
               && $addOrphans10 === 0 && $addCtxOrphans10 === 0 && $addReAddFails10 === 0 && $addGcLeaks10 === 0
               && $throwsCompact10 >= 3 && $compactTears10 === 0 && $compactDtorHijack10 === 0
               && $throwsWithdraw10 >= 5 && $withdrawSkippedClose10 === 0
               && $throwsDel10 >= 5 && $delFiberLost10 === 0,
            description: 'Round 31/32 async-signal & GC fixes (park, evict, queue reject, add/check, Timers::compact, withdraw Drops, del Queued) hold under throwing SIGUSR1 — observed: '
               . json_encode([$throwsPark10, $parkTears10, $parkGcBad10, $throwsEvict10, $evictForks10, $evictTears10, $evictPhp1Bad10, $evictSkippedClose10, $throwsQueue10, $queueOrphans10, $throwsAddSync10, $throwsAddAsync10, $throwsAddSlow10, $throwsAddElse10, $addOrphans10, $addCtxOrphans10, $addReAddFails10, $addGcLeaks10, $throwsCompact10, $compactTears10, $compactDtorHijack10, $throwsWithdraw10, $withdrawSkippedClose10, $throwsDel10, $delFiberLost10])
         );
      }
      finally {
         $WrapClass::$Inner = null;
         $WrapClass::$OnCast = null;
         $WrapClass::$OnClose = null;
         @stream_wrapper_unregister($scheme);
         pcntl_async_signals(false);
         $Loop->destroy();
         if (is_resource($WrapStream)) {
            fclose($WrapStream);
         }
         if (is_resource($ThrowStream)) {
            fclose($ThrowStream);
         }
         pcntl_signal(SIGUSR1, $prevHandler, false);
         pcntl_signal(SIGUSR2, $prevUsr2, false);
         pcntl_signal_dispatch();
         pcntl_async_signals($prevAsync);
         fclose($Pair[0]);
         fclose($Pair[1]);
      }
   }
);
