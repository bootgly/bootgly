<?php

use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * The scheduler contract `Select` keeps: a Fiber awaiting readiness resumes
 * when its socket is ready, or at its deadline when it never is; a tick Fiber
 * resumes on every pass; `interrupt()` delivers a Throwable into a parked
 * Fiber and refuses one that holds no seat.
 */
return new Test(
   description: 'Poll: Fibers resume on readiness, at their deadline and on the tick; interrupt() delivers into a parked one',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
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
         $Loop = new Poll($Connections);

         // # Readiness
         [$a, $b] = $pair();
         $got = null;
         $Ready = new Fiber(function () use ($a, &$got): void {
            Fiber::suspend(Readiness::read($a, microtime(true) + 2));
            $got = fread($a, 16);
         });
         $Loop->schedule($Ready, $Ready->start());
         $Loop->defer(microtime(true) + 0.02, fn () => fwrite($b, 'hello'));

         // # Deadline — no data ever comes
         [$c] = $pair();
         $expired = null;
         $Expiring = new Fiber(function () use ($c, &$expired): void {
            $since = microtime(true);
            Fiber::suspend(Readiness::read($c, microtime(true) + 0.05));
            $expired = microtime(true) - $since;
         });
         $Loop->schedule($Expiring, $Expiring->start());

         // # Tick
         $ticks = 0;
         $Ticking = new Fiber(function () use (&$ticks): void {
            while ($ticks < 5) {
               $ticks++;
               Fiber::suspend();
            }
         });
         $Loop->schedule($Ticking, $Ticking->start());

         // # Interrupt
         [$d] = $pair();
         $caught = null;
         $Interrupted = new Fiber(function () use ($d, &$caught): void {
            try {
               Fiber::suspend(Readiness::read($d, microtime(true) + 2));
            }
            catch (RuntimeException $Exception) {
               $caught = $Exception->getMessage();
            }
         });
         $Loop->schedule($Interrupted, $Interrupted->start());
         $delivered = null;
         $Loop->defer(microtime(true) + 0.03, function () use ($Loop, $Interrupted, &$delivered): void {
            $delivered = $Loop->interrupt($Interrupted, new RuntimeException('stop'));
         });

         $Loop->repeat(0.002, function () use (&$got, &$expired, &$ticks, &$caught, $Loop): void {
            if ($got !== null && $expired !== null && $ticks === 5 && $caught !== null) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1.5, fn () => $Loop->destroy());
         $Loop->loop();
         $again = $Loop->interrupt($Interrupted, new RuntimeException('late'));

         yield assert(
            assertion: $got === 'hello',
            description: 'A Fiber awaiting readiness resumes with the data — observed: ' . var_export($got, true)
         );
         yield assert(
            assertion: $expired !== null && $expired >= 0.045 && $expired < 0.5,
            description: 'A Fiber whose socket never becomes ready resumes at its 50 ms deadline — observed: '
               . var_export($expired, true)
         );
         yield assert(
            assertion: $ticks === 5 && $Ticking->isTerminated(),
            description: "A tick Fiber resumes on every pass until it returns — observed ticks {$ticks}"
         );
         yield assert(
            assertion: $delivered === true && $caught === 'stop' && $again === false,
            description: 'interrupt() delivers into a parked Fiber, then refuses the terminated one — observed: '
               . json_encode([$delivered, $caught, $again])
         );

         // @ Write-side Readiness::write() deadline expiry on a buffer-filled socket
         $Loop = new Poll($Connections);
         [$wSock, $wPeer] = $pair();
         stream_set_blocking($wSock, false);
         stream_set_blocking($wPeer, false);
         $chunk = str_repeat('w', 8192);
         while (@fwrite($wSock, $chunk) > 0) {
         }
         $writeExpired = null;
         $WriteWait = new Fiber(function () use ($wSock, &$writeExpired, $Loop): void {
            $t0 = microtime(true);
            Fiber::suspend(Readiness::write($wSock, $t0 + 0.04));
            $writeExpired = microtime(true) - $t0;
            $Loop->loop = false;
         });
         $Loop->schedule($WriteWait, $WriteWait->start());
         $Loop->defer(microtime(true) + 1.0, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $writeExpired !== null && $writeExpired >= 0.035 && $writeExpired < 0.5,
            description: 'Readiness::write() deadline expires on a non-writable socket — observed: ' . var_export($writeExpired, true)
         );

         // @ Deadline tightening + >SLACK compaction in track()
         $Loop = new Poll($Connections);
         [$tSock] = $pair();
         $tightResumed = null;
         $Base = new Fiber(function () use ($tSock, &$tightResumed, $Loop): void {
            $t0 = microtime(true);
            Fiber::suspend(Readiness::read($tSock, $t0 + 3.0));
            $tightResumed = microtime(true) - $t0;
            $Loop->loop = false;
         });
         $Loop->schedule($Base, $Base->start());
         $baseDeadline = microtime(true) + 2.5;
         // 100 strictly decreasing deadlines, each interrupted while $Base stays parked
         for ($i = 1; $i <= 100; $i++) {
            $Temp = new Fiber(function () use ($tSock, $baseDeadline, $i): void {
               try {
                  Fiber::suspend(Readiness::read($tSock, $baseDeadline - $i * 0.001));
               }
               catch (Throwable) {
               }
            });
            $Loop->schedule($Temp, $Temp->start());
            $Loop->interrupt($Temp, new RuntimeException('churn'));
         }
         $heapAfterChurn = (fn () => $this->Deadlines->count())->call((fn () => $this->Fibers)->call($Loop));
         $staleAfterChurn = (fn () => $this->staleDeadlines)->call((fn () => $this->Fibers)->call($Loop));

         // Tighten once more to 30 ms so $Base wakes early instead of 3 s
         $Tight = new Fiber(function () use ($tSock): void {
            Fiber::suspend(Readiness::read($tSock, microtime(true) + 0.03));
         });
         $Loop->schedule($Tight, $Tight->start());
         $Loop->defer(microtime(true) + 1.0, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $heapAfterChurn <= 66
               && $staleAfterChurn <= 65
               && $tightResumed !== null
               && $tightResumed < 0.5,
            description: "track() compacts stale deadlines above SLACK and honors tightened deadlines — heap={$heapAfterChurn}, stale={$staleAfterChurn}, resumed=" . var_export($tightResumed, true)
         );

         // @ Co-expiring Fibers: F1 calling destroy() unwinds F2's finally and never resumes F2
         $Loop = new Poll($Connections);
         [$e1] = $pair();
         [$e2] = $pair();
         [$e3] = $pair();
         $f2Resumed = false;
         $f2Finally = false;
         $past = microtime(true) - 0.01;
         $F1 = new Fiber(function () use ($e1, $past, $Loop): void {
            Fiber::suspend(Readiness::read($e1, $past));
            $Loop->destroy();
         });
         $F2 = new Fiber(function () use ($e2, $e3, $past, &$f2Resumed, &$f2Finally): void {
            try {
               Fiber::suspend(Readiness::read($e2, $past));
               $f2Resumed = true;
               Fiber::suspend(Readiness::read($e3, microtime(true) + 5));
            }
            finally {
               $f2Finally = true;
            }
         });
         $Loop->schedule($F1, $F1->start());
         $Loop->schedule($F2, $F2->start());
         // ! Drop caller refs so destroy()'s reap() is the sole owner that unwinds F2's finally
         unset($F1, $F2);
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $postDestroyReads = count((fn () => $this->reads)->call($Loop));
         $Loop->destroy();

         yield assert(
            assertion: $f2Resumed === false && $f2Finally === true && $postDestroyReads === 0,
            description: 'Co-expiring Fiber calling destroy() unwinds sibling finally without resuming it or leaking sets — observed: '
               . json_encode([$f2Resumed, $f2Finally, $postDestroyReads])
         );

         // @ Co-expiring Fibers: F1 calling interrupt(F2) delivers exception instead of resuming normally
         //   (with a 3rd future-timed Fiber keeping $this->Deadlines === $Heap)
         $Loop = new Poll($Connections);
         [$i1] = $pair();
         [$i2] = $pair();
         [$i3] = $pair();
         $intRet = null;
         $i2Outcome = null;
         $past = microtime(true) - 0.01;
         $I2 = new Fiber(function () use ($i2, $past, &$i2Outcome): void {
            try {
               Fiber::suspend(Readiness::read($i2, $past));
               $i2Outcome = 'RESUMED';
            }
            catch (RuntimeException $Exception) {
               $i2Outcome = $Exception->getMessage();
            }
         });
         $I3 = new Fiber(function () use ($i3): void {
            Fiber::suspend(Readiness::read($i3, microtime(true) + 30.0));
         });
         $I1 = new Fiber(function () use ($i1, $past, $Loop, $I2, &$intRet): void {
            Fiber::suspend(Readiness::read($i1, $past));
            $intRet = $Loop->interrupt($I2, new RuntimeException('CO_ABORT'));
            $Loop->loop = false;
         });
         $Loop->schedule($I1, $I1->start());
         $Loop->schedule($I2, $I2->start());
         $Loop->schedule($I3, $I3->start());
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $coHeapInvariant = (fn (): bool => $this->Deadlines->count() === count($this->awaitingReadDeadlines) + count($this->awaitingWriteDeadlines) + $this->staleDeadlines)->call((fn () => $this->Fibers)->call($Loop));
         $Loop->destroy();

         yield assert(
            assertion: $intRet === true && $i2Outcome === 'CO_ABORT' && $coHeapInvariant,
            description: 'Co-expiring Fiber can interrupt() its co-expiring sibling while keeping heap invariant — observed: '
               . json_encode([$intRet, $i2Outcome, $coHeapInvariant])
         );

         // @ Co-expiring Fibers: del()/interrupt()/destroy() followed by re-scheduling the SAME
         //   deadline must NOT alias the stale in-flight $due entry in the same pass
         $sameCases = [];
         foreach (['del', 'interrupt', 'destroy'] as $mode) {
            $Loop = new Poll($Connections);
            [$s1] = $pair();
            [$s2] = $pair();
            [$s3] = $pair();
            $shared = microtime(true) - 0.01;
            $f2Events = [];
            $fNewRuns = 0;
            $F2 = new Fiber(function () use ($s2, $shared, &$f2Events): void {
               try {
                  Fiber::suspend(Readiness::read($s2, $shared));
                  $f2Events[] = 'resumed';
               }
               catch (RuntimeException $Exception) {
                  $f2Events[] = 'caught:' . $Exception->getMessage();
                  Fiber::suspend(Readiness::read($s2, $shared));
                  $f2Events[] = 'resumed-after-catch';
               }
            });
            $F3 = new Fiber(function () use ($s3): void {
               Fiber::suspend(Readiness::read($s3, microtime(true) + 30.0));
            });
            $F1 = new Fiber(function () use ($s1, $s2, $shared, $mode, $Loop, $F2, &$fNewRuns): void {
               Fiber::suspend(Readiness::read($s1, $shared));
               if ($mode === 'del') {
                  $Loop->del($s2, Poll::EVENT_READ);
                  $FNew = new Fiber(function () use ($s2, $shared, &$fNewRuns): void {
                     Fiber::suspend(Readiness::read($s2, $shared));
                     $fNewRuns++;
                  });
                  $Loop->schedule($FNew, $FNew->start());
               }
               else if ($mode === 'interrupt') {
                  $Loop->interrupt($F2, new RuntimeException('TIMEOUT'));
               }
               else {
                  $Loop->destroy();
                  $FNew = new Fiber(function () use ($s2, $shared, &$fNewRuns): void {
                     Fiber::suspend(Readiness::read($s2, $shared));
                     $fNewRuns++;
                  });
                  $Loop->schedule($FNew, $FNew->start());
               }
               $Loop->loop = false;
            });
            $Loop->schedule($F1, $F1->start());
            $Loop->schedule($F2, $F2->start());
            $Loop->schedule($F3, $F3->start());
            $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
            $Loop->loop();
            $inv = (fn (): bool => $this->Deadlines->count() === count($this->awaitingReadDeadlines) + count($this->awaitingWriteDeadlines) + $this->staleDeadlines)->call((fn () => $this->Fibers)->call($Loop));
            $sameCases[$mode] = ['f2' => $f2Events, 'fNew' => $fNewRuns, 'inv' => $inv];
            $Loop->destroy();
         }

         yield assert(
            assertion: $sameCases['del'] === ['f2' => [], 'fNew' => 0, 'inv' => true]
               && $sameCases['interrupt'] === ['f2' => ['caught:TIMEOUT'], 'fNew' => 0, 'inv' => true]
               && $sameCases['destroy'] === ['f2' => [], 'fNew' => 0, 'inv' => true],
            description: 'expire() does not alias newly scheduled/re-suspended read waits sharing the same deadline — observed: ' . json_encode($sameCases)
         );

         // @ Write-side co-expiring Fibers: del()/interrupt()/destroy() + same-deadline reschedule
         $sameWriteCases = [];
         $fillWrite = static function ($sock): void {
            stream_set_blocking($sock, false);
            $buf = str_repeat('z', 8192);
            while (@fwrite($sock, $buf) > 0) {
            }
         };
         foreach (['del', 'interrupt', 'destroy'] as $mode) {
            $Loop = new Poll($Connections);
            [$ws1] = $pair();
            [$ws2] = $pair();
            [$ws3] = $pair();
            $fillWrite($ws1);
            $fillWrite($ws2);
            $fillWrite($ws3);
            $shared = microtime(true) - 0.01;
            $f2Events = [];
            $fNewRuns = 0;
            $F2 = new Fiber(function () use ($ws2, $shared, &$f2Events): void {
               try {
                  Fiber::suspend(Readiness::write($ws2, $shared));
                  $f2Events[] = 'resumed';
               }
               catch (RuntimeException $Exception) {
                  $f2Events[] = 'caught:' . $Exception->getMessage();
                  Fiber::suspend(Readiness::write($ws2, $shared));
                  $f2Events[] = 'resumed-after-catch';
               }
            });
            $F3 = new Fiber(function () use ($ws3): void {
               Fiber::suspend(Readiness::write($ws3, microtime(true) + 30.0));
            });
            $F1 = new Fiber(function () use ($ws1, $ws2, $shared, $mode, $Loop, $F2, &$fNewRuns): void {
               Fiber::suspend(Readiness::write($ws1, $shared));
               if ($mode === 'del') {
                  $Loop->del($ws2, Poll::EVENT_WRITE);
                  $FNew = new Fiber(function () use ($ws2, $shared, &$fNewRuns): void {
                     Fiber::suspend(Readiness::write($ws2, $shared));
                     $fNewRuns++;
                  });
                  $Loop->schedule($FNew, $FNew->start());
               }
               else if ($mode === 'interrupt') {
                  $Loop->interrupt($F2, new RuntimeException('WTIMEOUT'));
               }
               else {
                  $Loop->destroy();
                  $FNew = new Fiber(function () use ($ws2, $shared, &$fNewRuns): void {
                     Fiber::suspend(Readiness::write($ws2, $shared));
                     $fNewRuns++;
                  });
                  $Loop->schedule($FNew, $FNew->start());
               }
               $Loop->loop = false;
            });
            $Loop->schedule($F1, $F1->start());
            $Loop->schedule($F2, $F2->start());
            $Loop->schedule($F3, $F3->start());
            $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
            $Loop->loop();
            $inv = (fn (): bool => $this->Deadlines->count() === count($this->awaitingReadDeadlines) + count($this->awaitingWriteDeadlines) + $this->staleDeadlines)->call((fn () => $this->Fibers)->call($Loop));
            $sameWriteCases[$mode] = ['f2' => $f2Events, 'fNew' => $fNewRuns, 'inv' => $inv];
            $Loop->destroy();
         }

         yield assert(
            assertion: $sameWriteCases['del'] === ['f2' => [], 'fNew' => 0, 'inv' => true]
               && $sameWriteCases['interrupt'] === ['f2' => ['caught:WTIMEOUT'], 'fNew' => 0, 'inv' => true]
               && $sameWriteCases['destroy'] === ['f2' => [], 'fNew' => 0, 'inv' => true],
            description: 'expire() does not alias newly scheduled/re-suspended write waits sharing the same deadline — observed: ' . json_encode($sameWriteCases)
         );

         // @ Expired Fiber re-suspending with an already-past deadline advances across passes
         //   (never spinning inline inside one expire() call) and terminates cleanly
         $Loop = new Poll($Connections);
         [$pSock] = $pair();
         $reRuns = 0;
         $seenPasses = [];
         $tickTurns = 0;
         $Ticker = new Fiber(function () use (&$tickTurns): void {
            while (true) {
               Fiber::suspend();
               $tickTurns++;
            }
         });
         $RePast = new Fiber(function () use ($pSock, &$reRuns, &$seenPasses, $Loop): void {
            for ($k = 0; $k < 4; $k++) {
               Fiber::suspend(Readiness::read($pSock, microtime(true) - 1.0));
               $reRuns++;
               $seenPasses[] = (fn () => $this->passes)->call($Loop);
            }
            $Loop->loop = false;
         });
         $Loop->schedule($Ticker, $Ticker->start());
         $Loop->schedule($RePast, $RePast->start());
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $reTerminated = $RePast->isTerminated();
         $Loop->destroy();

         yield assert(
            assertion: $reRuns === 4 && $reTerminated === true && $tickTurns >= 1 && max($seenPasses) >= 1,
            description: "Fiber re-suspending with a past deadline advances across passes without spinning — runs={$reRuns}, terminated=" . var_export($reTerminated, true) . ", tickTurns={$tickTurns}, passes=" . json_encode($seenPasses)
         );

         // @ Same-wave sibling wake (`Fibers::bypass()` / `schedule()` fast path):
         //   (a) normal sibling resumes exactly once in the same wave;
         //   (b) cancelled sibling returns `false` and never resumes;
         //   (c) `$Loop->loop = false` mid-wave retains sibling for the next `loop()`.
         // (a) Normal sibling
         $Loop = new Poll($Connections);
         [$wRead, $wWrite] = $pair();
         $sibScheduled = null;
         $sibRuns = 0;
         $F2 = new Fiber(function () use ($wRead, $Loop, &$sibRuns): void {
            Fiber::suspend(Readiness::read($wRead));
            $sibRuns++;
            $Loop->loop = false;
         });
         $F1 = new Fiber(function () use ($wRead, $Loop, $F2, &$sibScheduled): void {
            Fiber::suspend(Readiness::read($wRead));
            $sibScheduled = $Loop->schedule($F2, null);
         });
         $Loop->schedule($F1, $F1->start());
         $Loop->schedule($F2, $F2->start());
         fwrite($wWrite, 'x');
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $sibScheduled === true && $sibRuns === 1,
            description: "Same-wave schedule() via bypass() resumes sibling exactly once — scheduled=" . var_export($sibScheduled, true) . ", runs={$sibRuns}"
         );

         // (b) Cancelled sibling: observer running before evict() sees cancelled Token -> returns false;
         //     and evict() + Gen-2 rebind mid-wave must NOT lose the Gen-2 wakeup to the Gen-1 wave entry
         $Loop = new Poll($Connections);
         [$cRead, $cWrite] = $pair();
         $canScheduled = null;
         $canRuns = 0;
         $FC2 = new Fiber(function () use ($cRead, &$canRuns): void {
            Fiber::suspend(Readiness::read($cRead));
            $canRuns++;
         });
         $FC2->start();
         $TokC2 = Cancellation::open($FC2);
         // ! Registered BEFORE bind() so it runs while `$Bindings[$FC2]` is still live and `$TokC2->check() === true`
         $TokC2->observe(static function () use ($Loop, $FC2, &$canScheduled): void {
            $canScheduled = $Loop->schedule($FC2, null);
         });
         $Loop->bind($FC2, static function (): void {}, static function (): void {});
         $FC1 = new Fiber(function () use ($cRead, $Loop, $TokC2): void {
            Fiber::suspend(Readiness::read($cRead));
            $TokC2->cancel();
            $Loop->loop = false;
         });
         $Loop->schedule($FC1, $FC1->start());
         $Loop->schedule($FC2, Readiness::read($cRead));
         fwrite($cWrite, 'y');
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $canScheduled === false && $canRuns === 0,
            description: "Same-wave schedule() via bypass() refuses cancelled sibling — scheduled=" . var_export($canScheduled, true) . ", runs={$canRuns}"
         );

         // (b2) Gen-1 evicted and rebound to Gen-2 mid-wave: bypass() must reject the stale Gen-1
         //      dispatched entry so Gen-2 parks on ticks and resumes cleanly (never silently lost)
         $Loop = new Poll($Connections);
         [$gRead, $gWrite] = $pair();
         $gen2Scheduled = null;
         $gen2Runs = 0;
         $TokG2 = null;
         $FG2 = new Fiber(function () use ($gRead, $Loop, &$gen2Runs): void {
            Fiber::suspend(Readiness::read($gRead));
            $gen2Runs++;
            $Loop->loop = false;
         });
         $FG2->start();
         $TokG1 = Cancellation::open($FG2);
         $Loop->bind($FG2, static function (): void {}, static function (): void {});
         $FG1 = new Fiber(function () use ($gRead, $Loop, $FG2, $TokG1, &$TokG2, &$gen2Scheduled): void {
            Fiber::suspend(Readiness::read($gRead));
            $TokG1->cancel();
            $TokG2 = Cancellation::open($FG2);
            $Loop->bind($FG2, static function (): void {}, static function (): void {});
            $gen2Scheduled = $Loop->schedule($FG2, null);
         });
         $Loop->schedule($FG1, $FG1->start());
         $Loop->schedule($FG2, Readiness::read($gRead));
         fwrite($gWrite, 'g');
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $gen2Scheduled === true && $gen2Runs === 1,
            description: "Same-wave Gen-1 eviction + Gen-2 rebind does not lose Gen-2 wakeup — scheduled=" . var_export($gen2Scheduled, true) . ", runs={$gen2Runs}"
         );

         // (c) Mid-wave stop retains sibling for the next loop()
         $Loop = new Poll($Connections);
         [$sRead, $sWrite] = $pair();
         $stopScheduled = null;
         $stopRuns = 0;
         $FS2 = new Fiber(function () use ($sRead, $Loop, &$stopRuns): void {
            Fiber::suspend(Readiness::read($sRead));
            $stopRuns++;
            $Loop->loop = false;
         });
         $FS1 = new Fiber(function () use ($sRead, $Loop, $FS2, &$stopScheduled): void {
            Fiber::suspend(Readiness::read($sRead));
            $stopScheduled = $Loop->schedule($FS2, null);
            $Loop->loop = false;
         });
         $Loop->schedule($FS1, $FS1->start());
         $Loop->schedule($FS2, $FS2->start());
         fwrite($sWrite, 'z');
         $Loop->defer(microtime(true) + 0.5, fn () => $Loop->destroy());
         $Loop->loop();
         $runsAfterFirst = $stopRuns;
         $Loop->loop = true;
         $Loop->loop();
         $runsAfterSecond = $stopRuns;
         $Loop->destroy();

         yield assert(
            assertion: $stopScheduled === true && $runsAfterFirst === 0 && $runsAfterSecond === 1,
            description: "Same-wave schedule() followed by loop=false parks sibling for next loop() — scheduled=" . var_export($stopScheduled, true) . ", first={$runsAfterFirst}, second={$runsAfterSecond}"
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
