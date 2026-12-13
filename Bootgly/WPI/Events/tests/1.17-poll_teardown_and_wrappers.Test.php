<?php

use Bootgly\ACI\Events\Guard;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Teardown isolation and userland stream-wrapper reentrancy under `Poll`:
 * `Guard::discard()` iterative nested exception destructors, `destroy()`
 * clearing Fiber queues before `drain()`, `del()` payload `$Old::__destruct()`
 * calling `destroy()` or throwing without stranding extracted Fibers,
 * `cancel()`/`untrap()` throwing closure destructors, and re-entrant
 * `stream_cast()`/`stream_stat()`/`stream_close()` wrappers.
 */
return new Test(
   description: 'Poll: destroy(), Guard::drain()/discard(), throwing destructors, and re-entrant stream wrappers stay isolated',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $pair = static function (): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Could not create socket pair.');
         }

         return $Pair;
      };

      // # 1. Guard::discard() depth-4 nested throwing exception destructors stay contained
      $depths = [];
      $makeNested = null;
      $makeNested = static function (int $depth) use (&$makeNested, &$depths): Throwable {
         return new class($depth, $makeNested, $depths) extends RuntimeException {
            // * Metadata
            private int $depth;
            /** @var Closure(int):Throwable */
            private Closure $Make;
            /** @var array<int,int> */
            private array $depths;

            /**
             * @param Closure(int):Throwable $Make
             * @param array<int,int> $depths
             */
            public function __construct (int $depth, Closure $Make, array &$depths)
            {
               parent::__construct("nested-{$depth}");
               $this->depth = $depth;
               $this->Make = $Make;
               $this->depths = &$depths;
            }
            public function __destruct ()
            {
               $this->depths[] = $this->depth;
               if ($this->depth > 1) {
                  throw ($this->Make)($this->depth - 1);
               }
            }
         };
      };
      $Nested = $makeNested(4);
      $discardEscaped = false;
      $guardCalls = 0;
      try {
         Guard::discard($Nested, static function () use (&$guardCalls): void {
            $guardCalls++;
         });
      }
      catch (Throwable) {
         $discardEscaped = true;
      }

      yield assert(
         assertion: $discardEscaped === false && $Nested === null && $depths === [4, 3, 2, 1] && $guardCalls >= 5,
         description: 'Guard::discard() iteratively contains depth-4 nested throwing exception destructors and invokes OnGuard — observed: '
            . json_encode([$discardEscaped, $depths, $guardCalls])
      );

      // # 2. del() $Old::__destruct() throwing still drains extracted awaiting Fibers cleanly
      $Loop = new Poll($Connections);
      $P = $pair();
      $delLog = [];
      try {
         $Payload = new class($delLog) {
            // * Metadata
            /** @var array<int,string> */
            private array $log;

            /** @param array<int,string> $log */
            public function __construct (array &$log)
            {
               $this->log = &$log;
            }
            public function __destruct ()
            {
               $this->log[] = 'old-dtor-throw';
               throw new RuntimeException('OLD_DTOR_BOOM');
            }
         };
         $Loop->add($P[0], Poll::EVENT_READ, $Payload);
         unset($Payload);

         $Waiter = new Fiber(static function () use ($P, &$delLog): void {
            Fiber::suspend(Readiness::read($P[0]));
            $delLog[] = 'waiter-resumed';
         });
         $Loop->schedule($Waiter, $Waiter->start());

         $caught = null;
         try {
            $Loop->del($P[0], Poll::EVENT_READ);
         }
         catch (RuntimeException $E) {
            $caught = $E->getMessage();
         }

         // Released waiter must be parked on ticks and resume on the next loop pass
         $Loop->defer(microtime(true) + 0.05, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
      }
      finally {
         $Loop->destroy();
         fclose($P[0]);
         fclose($P[1]);
      }

      yield assert(
         assertion: $caught === 'OLD_DTOR_BOOM' && $delLog === ['old-dtor-throw', 'waiter-resumed'],
         description: 'del() throwing $Old::__destruct() still releases awaiting Fibers back to ticks — observed: '
            . json_encode([$caught, $delLog])
      );

      // # 3. del() $Old::__destruct() calling destroy() buries and reaps awaiting Fiber without resurrecting it
      $Loop = new Poll($Connections);
      $P = $pair();
      $destroyLog = [];
      try {
         $Killer = new class($Loop, $destroyLog) {
            // * Metadata
            private Poll $Loop;
            /** @var array<int,string> */
            private array $log;

            /** @param array<int,string> $log */
            public function __construct (Poll $Loop, array &$log)
            {
               $this->Loop = $Loop;
               $this->log = &$log;
            }
            public function __destruct ()
            {
               $this->log[] = 'old-destroys';
               $this->Loop->destroy();
            }
         };
         $Loop->add($P[0], Poll::EVENT_READ, $Killer);
         unset($Killer);

         $Doomed = new Fiber(static function () use ($P, &$destroyLog): void {
            try {
               Fiber::suspend(Readiness::read($P[0]));
               $destroyLog[] = 'doomed-resumed';
            }
            finally {
               $destroyLog[] = 'doomed-finally';
            }
         });
         $Tok = Cancellation::open($Doomed);
         $Loop->bind($Doomed, static function (): void {}, static function (): void {});
         $Loop->schedule($Doomed, $Doomed->start());
         unset($Doomed);

         $Loop->del($P[0], Poll::EVENT_READ);
      }
      finally {
         $Loop->destroy();
         fclose($P[0]);
         fclose($P[1]);
      }

      yield assert(
         assertion: $destroyLog === ['old-destroys', 'doomed-finally'] && $Tok->cancelled === true,
         description: 'del() $Old::__destruct() calling destroy() buries and reaps awaiting Fiber cleanly without resurrection — observed: '
            . json_encode([$destroyLog, $Tok->cancelled])
      );

      // # 4. destroy() clears Fiber queues BEFORE drain(), and repeater destructor calling repeat() keeps heap consistent
      $Loop = new Poll($Connections);
      $P = $pair();
      $reenterRan = false;
      $repeaterFired = false;
      try {
         $Rescheduler = new class($Loop, $reenterRan) {
            // * Metadata
            private Poll $Loop;
            private bool $ran;

            public function __construct (Poll $Loop, bool &$ran)
            {
               $this->Loop = $Loop;
               $this->ran = &$ran;
            }
            public function __destruct ()
            {
               $F = new Fiber(function (): void {
                  Fiber::suspend();
                  $this->ran = true;
               });
               $this->Loop->schedule($F, $F->start());
            }
         };
         $Loop->add($P[0], Poll::EVENT_READ, $Rescheduler);
         unset($Rescheduler);

         $Rearm = new class($Loop, $repeaterFired) {
            // * Metadata
            private Poll $Loop;
            private bool $fired;

            public function __construct (Poll $Loop, bool &$fired)
            {
               $this->Loop = $Loop;
               $this->fired = &$fired;
            }
            public function __destruct ()
            {
               $this->Loop->repeat(0.005, function (): void {
                  $this->fired = true;
                  $this->Loop->loop = false;
               });
            }
         };
         $Loop->repeat(60.0, static function () use ($Rearm): void {
            $_ = $Rearm;
         });
         unset($Rearm);

         $Loop->destroy();

         // Restarting loop must run both the newly scheduled Fiber and newly registered repeater
         $Loop->loop = true;
         $Loop->defer(microtime(true) + 0.1, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
      }
      finally {
         $Loop->destroy();
         fclose($P[0]);
         fclose($P[1]);
      }

      yield assert(
         assertion: $reenterRan === true && $repeaterFired === true,
         description: 'destroy() preserves Fibers and repeaters registered by teardown destructors and rebuilds Schedule heap — observed: '
            . json_encode([$reenterRan, $repeaterFired])
      );

      // # 5. cancel() throwing repeater destructor still clears Schedule and stale count
      $Loop = new Poll($Connections);
      try {
         $Bomb = new class {
            public function __destruct ()
            {
               throw new RuntimeException('CANCEL_DTOR_BOOM');
            }
         };
         $id = $Loop->repeat(60.0, static function () use ($Bomb): void {
            $_ = $Bomb;
         });
         unset($Bomb);
         $cancelCaught = null;
         try {
            $Loop->cancel($id);
         }
         catch (RuntimeException $E) {
            $cancelCaught = $E->getMessage();
         }
         $TimersObj = (fn () => $this->Timers)->call($Loop);
         $pendingAfter = $TimersObj->pending;
         $heapAfter = (fn () => $this->Schedule->count())->call($TimersObj);
         $staleAfter = (fn () => $this->stale)->call($TimersObj);
      }
      finally {
         $Loop->destroy();
      }

      yield assert(
         assertion: $cancelCaught === 'CANCEL_DTOR_BOOM'
            && $pendingAfter === 0
            && $heapAfter === 0
            && $staleAfter === 0,
         description: 'cancel() throwing repeater destructor still clears pending count, Schedule heap and stale counter — observed: '
            . json_encode([$cancelCaught, $pendingAfter, $heapAfter, $staleAfter])
      );

      // # 6. Re-entrant userland stream wrapper (stream_cast calling destroy() on BOTH cold and warm Context)
      $scheme = 'bootglypollwrap' . getmypid();
      $WrapperClass = new class {
         /** @var null|resource */
         public static mixed $Inner = null;
         public static null|Closure $OnCast = null;
         public static null|Closure $OnClose = null;
         public static null|Closure $OnEof = null;
         public static null|Closure $OnStat = null;
         /** @var null|resource */
         public mixed $context = null;

         public function stream_open (string $path, string $mode, int $options, null|string &$opened): bool
         {
            return true;
         }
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
         public function stream_eof (): bool
         {
            if (self::$OnEof !== null) {
               $Fn = self::$OnEof;
               self::$OnEof = null;
               $Fn();
            }

            return false;
         }
         /** @return array<string,int> */
         public function stream_stat (): array
         {
            if (self::$OnStat !== null) {
               $Fn = self::$OnStat;
               self::$OnStat = null;
               $Fn();
            }

            return ['mode' => 0100644];
         }
      };
      stream_wrapper_register($scheme, $WrapperClass::class);
      try {
         $P = $pair();
         $P2 = $pair();
         $Loop = new Poll($Connections);
         $Stream = null;
         $StreamWarm = null;
         try {
            // Cold path (Context === null)
            $WrapperClass::$Inner = $P[0];
            $Stream = fopen("{$scheme}://cold", 'r+');
            if ($Stream === false) {
               throw new RuntimeException('Could not open wrapper stream.');
            }
            $WrapperClass::$OnCast = static function () use ($Loop): void {
               $Loop->destroy();
            };
            $admittedCold = $Loop->add($Stream, Poll::EVENT_READ, null);
            $KernelObj = (fn () => $this->Kernel)->call($Loop);
            $watchersCold = count((fn () => $this->Watchers)->call($KernelObj));

            // Warm fast path (Context !== null)
            $Loop->add($P2[0], Poll::EVENT_READ, null);
            $StreamWarm = fopen("{$scheme}://warm", 'r+');
            if ($StreamWarm === false) {
               throw new RuntimeException('Could not open warm wrapper stream.');
            }
            $WrapperClass::$OnCast = static function () use ($Loop): void {
               $Loop->destroy();
            };
            $admittedWarm = $Loop->add($StreamWarm, Poll::EVENT_READ, null);
            $watchersWarm = count((fn () => $this->Watchers)->call($KernelObj));
         }
         finally {
            if (is_resource($Stream)) {
               fclose($Stream);
            }
            if (is_resource($StreamWarm)) {
               fclose($StreamWarm);
            }
            $WrapperClass::$Inner = null;
            $WrapperClass::$OnCast = null;
            $WrapperClass::$OnClose = null;
            $WrapperClass::$OnEof = null;
            $WrapperClass::$OnStat = null;
            $Loop->destroy();
            fclose($P[0]);
            fclose($P[1]);
            fclose($P2[0]);
            fclose($P2[1]);
         }

         yield assert(
            assertion: $admittedCold === false && $watchersCold === 0
               && $admittedWarm === false && $watchersWarm === 0,
            description: 'Re-entrant stream_cast() calling destroy() refuses admission on cold and warm paths with zero orphaned watchers — observed: '
               . json_encode([$admittedCold, $watchersCold, $admittedWarm, $watchersWarm])
         );

         // # 7. Re-entrant stream_cast() and stream_eof() during Fibers::queue() (bind Gen-2 / DETACH+reap / throw rollback)
         $P = $pair();
         $P2 = $pair();
         $Loop = new Poll($Connections);
         $Stream1 = null;
         $Stream2 = null;
         $Stream3 = null;
         $rebindLog = [];
         $castAwaitedAfter = -1;
         $eofCaught = null;
         $eofAwaitedAfter = -1;
         $eofDetachedRan = false;
         try {
            $WrapperClass::$Inner = $P[0];
            $Loop->add($P2[0], Poll::EVENT_READ, null);
            $FibersObj = (fn () => $this->Fibers)->call($Loop);

            // 7a (R22-H10): stream_cast() calls bind() Gen-2 on Readiness::write() (cannot be masked by H11 read-only rollback)
            $Stream1 = fopen("{$scheme}://cast-rebind", 'r+');
            if ($Stream1 === false) {
               throw new RuntimeException('Could not open cast-rebind stream.');
            }
            $F1 = new Fiber(static function () use ($Stream1, &$rebindLog): void {
               Fiber::suspend(Readiness::write($Stream1));
               $rebindLog[] = 'F1-resumed';
            });
            $v1 = $F1->start();
            $Loop->bind($F1, static function () use (&$rebindLog): void { $rebindLog[] = 'gen1'; }, static function (): void {});
            $WrapperClass::$OnCast = static function () use ($Loop, $F1, &$rebindLog): void {
               $Loop->bind($F1, static function () use (&$rebindLog): void { $rebindLog[] = 'gen2'; }, static function (): void {});
            };
            $castRebindRes = $Loop->schedule($F1, $v1);
            $castAwaitedAfter = $FibersObj->awaited;
            $Loop->defer(microtime(true) + 0.01, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
            $Loop->loop = true;

            // 7b: stream_eof() inside stream_get_meta_data() throws -> must retract seat & watcher cleanly
            $Stream2 = fopen("{$scheme}://eof-throw", 'r+');
            if ($Stream2 === false) {
               throw new RuntimeException('Could not open eof-throw stream.');
            }
            $F2 = new Fiber(static function () use ($Stream2): void {
               Fiber::suspend(Readiness::read($Stream2));
            });
            $v2 = $F2->start();
            $WrapperClass::$OnEof = static function (): void {
               throw new RuntimeException('EOF_BOOM');
            };
            try {
               $Loop->schedule($F2, $v2);
            }
            catch (RuntimeException $E) {
               $eofCaught = $E->getMessage();
            }
            $eofAwaitedAfter = $FibersObj->awaited;

            // 7c: stream_eof() calls DETACH -> must retract seat and return false
            $Stream3 = fopen("{$scheme}://eof-detach", 'r+');
            if ($Stream3 === false) {
               throw new RuntimeException('Could not open eof-detach stream.');
            }
            $F3 = new Fiber(static function () use ($Stream3, &$eofDetachedRan): void {
               Fiber::suspend(Readiness::read($Stream3));
               $eofDetachedRan = true;
            });
            $v3 = $F3->start();
            $WrapperClass::$OnEof = static function () use ($Loop, $F3): void {
               $Loop->schedule($F3, Poll::DETACH);
            };
            $eofDetachRes = $Loop->schedule($F3, $v3);
            $eofDetachAwaited = $FibersObj->awaited;
         }
         finally {
            $WrapperClass::$OnCast = null;
            $WrapperClass::$OnEof = null;
            $WrapperClass::$Inner = null;
            $Loop->destroy();
            if (is_resource($Stream1)) {
               fclose($Stream1);
            }
            if (is_resource($Stream2)) {
               fclose($Stream2);
            }
            if (is_resource($Stream3)) {
               fclose($Stream3);
            }
            fclose($P[0]);
            fclose($P[1]);
            fclose($P2[0]);
            fclose($P2[1]);
         }

         yield assert(
            assertion: $castRebindRes === false
               && $castAwaitedAfter === 0
               && $rebindLog === []
               && $eofCaught === 'EOF_BOOM'
               && $eofAwaitedAfter === 0
               && $eofDetachRes === false
               && $eofDetachAwaited === 0
               && $eofDetachedRan === false,
            description: 'Re-entrant stream_cast() Gen-2 rebind and stream_eof() throw/DETACH during queue() roll back cleanly — observed: '
               . json_encode([$castRebindRes, $castAwaitedAfter, $rebindLog, $eofCaught, $eofAwaitedAfter, $eofDetachRes, $eofDetachAwaited, $eofDetachedRan])
         );

         // # 8. Kernel::flush() pass-0 stream_close() re-adding a sibling dirty descriptor keeps the sibling watched (H2)
         $P = $pair();
         $PSib = $pair();
         $Loop = new Poll($Connections);
         $CloseStream = null;
         $sibBytes = 0;
         try {
            $WrapperClass::$Inner = $P[0];
            $CloseStream = fopen("{$scheme}://flush-readd", 'r+');
            if ($CloseStream === false) {
               throw new RuntimeException('Could not open flush-readd stream.');
            }
            $SibReader = new class($Loop, $sibBytes) {
               // * Metadata
               private Poll $Loop;
               private int $bytes;
               public function __construct (Poll $Loop, int &$bytes)
               {
                  $this->Loop = $Loop;
                  $this->bytes = &$bytes;
               }
               public function reading (mixed $Socket): void
               {
                  $this->bytes += strlen((string) @fread($Socket, 64));
                  $this->Loop->loop = false;
               }
            };
            $Loop->add($CloseStream, Poll::EVENT_READ, null);
            $Loop->add($PSib[0], Poll::EVENT_READ, $SibReader);

            // Trigger pass-0 deletion of both watchers inside loop(); CloseStream's stream_close() re-adds PSib[0]
            $WrapperClass::$OnClose = static function () use ($Loop, $PSib, $SibReader): void {
               $Loop->add($PSib[0], Poll::EVENT_READ, $SibReader);
            };
            $Loop->defer(microtime(true) - 1.0, static function () use ($Loop, &$CloseStream, $PSib): void {
               $Loop->del($CloseStream, Poll::EVENT_READ);
               $CloseStream = null;
               $Loop->del($PSib[0], Poll::EVENT_READ);
               fwrite($PSib[1], 'ALIVE');
            });
            $Loop->defer(microtime(true) + 0.25, static function () use ($Loop): void {
               $Loop->loop = false;
            });
            $Loop->loop();
         }
         finally {
            $WrapperClass::$OnClose = null;
            $WrapperClass::$Inner = null;
            $Loop->destroy();
            if (is_resource($CloseStream)) {
               fclose($CloseStream);
            }
            fclose($P[0]);
            fclose($P[1]);
            fclose($PSib[0]);
            fclose($PSib[1]);
         }

         yield assert(
            assertion: $sibBytes === 5,
            description: 'stream_close() inside Kernel::flush() pass-0 re-adding a sibling dirty descriptor keeps the sibling watched — observed: '
               . json_encode($sibBytes)
         );

         // # 9. Poll::sweep() throwing payload destructor still marks Kernel dirty and releases awaiting Fibers (M1)
         $P = $pair();
         $Loop = new Poll($Connections);
         $sweepCaught = null;
         $dirtyMarked = false;
         try {
            $SweepBomb = new class {
               public function __destruct ()
               {
                  throw new RuntimeException('SWEEP_PAYLOAD_BOOM');
               }
            };
            $pId = (int) $P[0];
            $Loop->add($P[0], Poll::EVENT_READ, $SweepBomb);
            unset($SweepBomb);
            $SweepWaiter = new Fiber(static function () use ($P, $Loop): void {
               Fiber::suspend(Readiness::read($P[0]));
               $Loop->loop = false;
            });
            $Loop->schedule($SweepWaiter, $SweepWaiter->start());
            fclose($P[0]);

            try {
               $Loop->loop();
            }
            catch (RuntimeException $E) {
               $sweepCaught = $E->getMessage();
            }

            // Confirm the waiter was extracted to ticks and Kernel marked $pId dirty before the destructor threw
            $FibersObj = (fn () => $this->Fibers)->call($Loop);
            $KernelObj = (fn () => $this->Kernel)->call($Loop);
            $waiterQueued = $FibersObj->queued;
            $awaitedLeft = $FibersObj->awaited;
            $dirtyMarked = isset($KernelObj->dirty[$pId]);
         }
         finally {
            $Loop->destroy();
            if (is_resource($P[0])) {
               fclose($P[0]);
            }
            fclose($P[1]);
         }

         yield assert(
            assertion: $sweepCaught === 'SWEEP_PAYLOAD_BOOM'
               && $waiterQueued === true
               && $awaitedLeft === 0
               && $dirtyMarked === true,
            description: 'Poll::sweep() throwing payload destructor still marks Kernel dirty and parks awaiting Fibers on ticks — observed: '
               . json_encode([$sweepCaught, $waiterQueued, $awaitedLeft, $dirtyMarked])
         );

         // # 10. Timers throwing destructors, defer(NAN)/defer(INF), and stream_stat() destroy() during classify()
         $Loop = new Poll($Connections);
         $nanThrown = false;
         $infOk = false;
         $loopEnteredAfter = true;
         $postDtorRan = false;
         $statAdmitted = true;
         $statQueuedAfter = true;
         $RegularFile = null;
         $StatStream = null;
         try {
            try {
               $Loop->defer(NAN, static function (): void {});
            }
            catch (InvalidArgumentException) {
               $nanThrown = true;
            }

            // INF deadline as SOLE timer on a watched socket actually reaches Duration clamping in Poll::loop() without warnings (R23-L3)
            $infWarn = null;
            $InfPair = $pair();
            $LoopInf = new Poll($Connections);
            set_error_handler(static function (int $no, string $str) use (&$infWarn): bool {
               $infWarn = $str;

               return true;
            });
            try {
               $infId = $LoopInf->defer(INF, static function (): void {});
               $LoopInf->add($InfPair[0], Poll::EVENT_READ, new class($LoopInf) {
                  private Poll $Loop;
                  public function __construct (Poll $Loop) { $this->Loop = $Loop; }
                  public function reading (mixed $Socket): void
                  {
                     @fread($Socket, 16);
                     $this->Loop->loop = false;
                  }
               });
               fwrite($InfPair[1], 'w');
               $LoopInf->loop();
               $LoopInf->cancel($infId);
               // Direct Kernel::await(-INF) clamp check (R22-I1, R24-L2: SIGALRM bounded so -INF->HORIZON fails in ~1s, never hangs)
               $KernelInf = (fn () => $this->Kernel)->call($LoopInf);
               $prevAlrmInf = pcntl_signal_get_handler(SIGALRM);
               pcntl_signal(SIGALRM, static function (): void {}, false);
               pcntl_alarm(1);
               try {
                  $tNeg0 = microtime(true);
                  $negInfRes = $KernelInf->await(-INF, false, [], [], true);
                  $negInfMs = (microtime(true) - $tNeg0) * 1000;
               }
               finally {
                  pcntl_alarm(0);
                  pcntl_signal(SIGALRM, $prevAlrmInf, false);
               }
               $infOk = $infWarn === null && is_array($negInfRes) && $negInfMs < 250;
            }
            finally {
               restore_error_handler();
               $LoopInf->destroy();
               fclose($InfPair[0]);
               fclose($InfPair[1]);
            }

            $BombDtor = new class {
               public function __destruct ()
               {
                  throw new RuntimeException('LOOP_TIMER_DTOR_BOOM');
               }
            };
            $Loop->defer(microtime(true) - 1.0, static function () use ($BombDtor): void {
               $_ = $BombDtor;
            });
            unset($BombDtor);
            $Loop->defer(microtime(true) + 0.01, static function () use ($Loop, &$postDtorRan): void {
               $postDtorRan = true;
               $Loop->loop = false;
            });
            $Loop->loop();
            $loopEnteredAfter = (fn () => $this->entered)->call($Loop);

            // # 10b. stream_stat() inside Probe::classify() on ERROR_NOSUPPORT wrapper calling destroy() refuses admission
            $RegularFile = tmpfile();
            if ($RegularFile === false) {
               throw new RuntimeException('Could not open tmpfile.');
            }
            $WrapperClass::$Inner = $RegularFile;
            $StatStream = fopen("{$scheme}://stat-destroy", 'r+');
            if ($StatStream === false) {
               throw new RuntimeException('Could not open stat-destroy stream.');
            }
            $StatF = new Fiber(static function () use ($StatStream): void {
               Fiber::suspend(Readiness::read($StatStream));
            });
            $statVal = $StatF->start();
            $WrapperClass::$OnStat = static function () use ($Loop): void {
               $Loop->destroy();
            };
            $statAdmitted = $Loop->schedule($StatF, $statVal);
            $FibersObj = (fn () => $this->Fibers)->call($Loop);
            $statQueuedAfter = $FibersObj->queued;
         }
         finally {
            $WrapperClass::$Inner = null;
            $WrapperClass::$OnStat = null;
            if (is_resource($StatStream)) {
               fclose($StatStream);
            }
            if (is_resource($RegularFile)) {
               fclose($RegularFile);
            }
            $Loop->destroy();
         }

         yield assert(
            assertion: $nanThrown === true
               && $infOk === true
               && $postDtorRan === true
               && $loopEnteredAfter === false
               && $statAdmitted === false
               && $statQueuedAfter === false,
            description: 'Poll rejects defer(NAN), clamps defer(INF), contains timer destructors, and refuses stream_stat() destroy() — observed: '
               . json_encode([$nanThrown, $infOk, $postDtorRan, $loopEnteredAfter, $statAdmitted, $statQueuedAfter])
         );
      }
      finally {
         $WrapperClass::$Inner = null;
         $WrapperClass::$OnCast = null;
         $WrapperClass::$OnClose = null;
         $WrapperClass::$OnEof = null;
         $WrapperClass::$OnStat = null;
         @stream_wrapper_unregister($scheme);
      }

      // # 11. Incremental sweep(false) avoids tail-chasing starvation (R22-M1), keeps $reads/$writes non-IS_REFERENCE (R22-L10),
      //       resets cycle counters on full/empty sweep (R23-L1), suppresses GC during move on reads & writes (R23-H3, R24-L3),
      //       does not pin $Socket across prune() on reads & writes (R23-H4, R24-L3), stays within ulimit -n 1024 (R24-L4),
      //       and Kernel::abandon() resets pid=0 (M3)
      $Loop = new Poll($Connections);
      $allPairs = [];
      $victimDropped = false;
      $exact256Dropped = false;
      $readsIsRef = true;
      $writesIsRef = true;
      $pidAfterAbandon = -1;
      $countersReset = false;
      $gcMoveSafe = false;
      $noSocketPinEscape = false;
      try {
         // 300 persistent descriptors via 150 pairs (both ends watched -> 1 FD per entry, staying well below ulimit -n 1024!)
         for ($i = 0; $i < 150; $i++) {
            $Sp = $pair();
            $allPairs[] = $Sp;
            $Loop->add($Sp[0], Poll::EVENT_READ, null);
            $Loop->add($Sp[1], Poll::EVENT_READ, null);
         }
         $victimId = (int) $allPairs[0][0];
         $runSweep = (fn (): bool => $this->sweep(false))->bindTo($Loop, Poll::class);
         $runSweep();
         fclose($allPairs[0][0]);

         $prevBatch = [];
         for ($round = 0; $round < 3; $round++) {
            $currBatch = [];
            for ($j = 0; $j < 128; $j++) {
               $Sp = $pair();
               $allPairs[] = $Sp;
               $currBatch[] = $Sp;
               $Loop->add($Sp[0], Poll::EVENT_READ, null);
               $Loop->add($Sp[1], Poll::EVENT_READ, null);
            }
            $runSweep();
            foreach ($prevBatch as $Old) {
               $Loop->del($Old[0], Poll::EVENT_READ);
               $Loop->del($Old[1], Poll::EVENT_READ);
               fclose($Old[0]);
               fclose($Old[1]);
            }
            $prevBatch = $currBatch;
         }
         foreach ($prevBatch as $Old) {
            $Loop->del($Old[0], Poll::EVENT_READ);
            $Loop->del($Old[1], Poll::EVENT_READ);
            fclose($Old[0]);
            fclose($Old[1]);
         }
         $readsNow = (fn () => $this->reads)->call($Loop);
         $victimDropped = isset($readsNow[$victimId]) === false;
      }
      finally {
         $Loop->destroy();
         foreach ($allPairs as $Sp) {
            if (is_resource($Sp[0])) {
               fclose($Sp[0]);
            }
            if (is_resource($Sp[1])) {
               fclose($Sp[1]);
            }
         }
         $allPairs = [];
      }

      // Exact-256 table (128 pairs -> 256 FDs, opened AFTER $Loop/$allPairs closed so peak FDs <= 812 under ulimit -n 1024)
      $Loop256 = new Poll($Connections);
      $p256 = [];
      try {
         for ($i = 0; $i < 128; $i++) {
            $Sp = $pair();
            $p256[] = $Sp;
            $Loop256->add($Sp[0], Poll::EVENT_READ, null);
            $Loop256->add($Sp[1], Poll::EVENT_READ, null);
         }
         $Loop256->add($p256[0][0], Poll::EVENT_WRITE, null);
         $runSweep256 = (fn (): bool => $this->sweep(false))->bindTo($Loop256, Poll::class);
         $runSweep256();
         fclose($p256[0][0]);
         $exact256Dropped = $runSweep256() === true;

         // Check $Loop256::$reads and $writes are NOT converted to IS_REFERENCE (debug_zval_dump formats IS_REFERENCE as "  reference")
         ob_start();
         debug_zval_dump($Loop256);
         $dump = (string) ob_get_clean();
         $readsIsRef = str_contains($dump, '["reads":protected]=>'."\n".'  reference');
         $writesIsRef = str_contains($dump, '["writes":protected]=>'."\n".'  reference');

         // R23-L1: full sweep(true) and empty sweep(false) reset $readSweep/$writeSweep to 0
         (fn () => $this->readSweep = 44)->call($Loop256);
         (fn () => $this->writeSweep = 12)->call($Loop256);
         (fn () => $this->sweep(true))->call($Loop256);
         $afterFull = [(fn () => $this->readSweep)->call($Loop256), (fn () => $this->writeSweep)->call($Loop256)];
         $LoopEmpty = new Poll($Connections);
         (fn () => $this->readSweep = 17)->call($LoopEmpty);
         (fn () => $this->writeSweep = 9)->call($LoopEmpty);
         (fn () => $this->sweep(false))->call($LoopEmpty);
         $afterEmpty = [(fn () => $this->readSweep)->call($LoopEmpty), (fn () => $this->writeSweep)->call($LoopEmpty)];
         $LoopEmpty->destroy();
         $countersReset = $afterFull === [0, 0] && $afterEmpty === [0, 0];

         // R23-H3 & R24-L3: sweep(false) suppresses cyclic GC during BOTH $this->reads = [] AND $this->writes = []
         $gcMoveOk = true;
         foreach ([Poll::EVENT_READ, Poll::EVENT_WRITE] as $evFlag) {
            $LoopGc = new Poll($Connections);
            $PGc = $pair();
            try {
               $LoopGc->add($PGc[0], $evFlag, null);
               $sweepGc = (fn (): bool => $this->sweep(false))->bindTo($LoopGc, Poll::class);
               $seenAtGc = -1;
               gc_collect_cycles();
               $GcA = new class($LoopGc, $evFlag, $seenAtGc) {
                  public mixed $other = null;
                  private Poll $Loop;
                  private int $flag;
                  private int $seen;
                  public function __construct (Poll $Loop, int $flag, int &$seen) { $this->Loop = $Loop; $this->flag = $flag; $this->seen = &$seen; }
                  public function __destruct ()
                  {
                     $this->seen = count(
                        $this->flag === Poll::EVENT_WRITE
                           ? (fn () => $this->writes)->call($this->Loop)
                           : (fn () => $this->reads)->call($this->Loop)
                     );
                     throw new RuntimeException('SWEEP_GC_BOOM');
                  }
               };
               $GcB = new stdClass;
               $GcA->other = $GcB;
               $GcB->other = $GcA;
               unset($GcA, $GcB);
               $thresh = gc_status()['threshold'];
               while (gc_status()['roots'] < $thresh - 1) {
                  $O = new stdClass;
                  $O->self = $O;
                  $O = null;
               }
               try {
                  $sweepGc();
                  gc_collect_cycles();
               }
               catch (RuntimeException) {
               }
               $countAfter = count(
                  $evFlag === Poll::EVENT_WRITE
                     ? (fn () => $this->writes)->call($LoopGc)
                     : (fn () => $this->reads)->call($LoopGc)
               );
               if ($seenAtGc !== 1 || $countAfter !== 1) {
                  $gcMoveOk = false;
               }
            }
            finally {
               $LoopGc->destroy();
               fclose($PGc[0]);
               fclose($PGc[1]);
            }
         }
         $gcMoveSafe = $gcMoveOk;

         // R23-H4 & R24-L3: sweep(false) does not pin user-space $Socket across prune() on BOTH reads and writes
         $schemePin = 'r23sweeppin' . getmypid();
         $PinWrap = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            /** @var array<int,string> */
            public static array $Log = [];
            /** @var null|resource */
            public mixed $context = null;
            public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
            /** @return false|resource */
            public function stream_cast (int $castAs): mixed { return self::$Inner ?? false; }
            public function stream_close (): void
            {
               self::$Log[] = 'stream_close';
               throw new RuntimeException('PIN_CLOSE_BOOM');
            }
         };
         stream_wrapper_register($schemePin, $PinWrap::class);
         $pinOk = true;
         try {
            foreach ([Poll::EVENT_READ, Poll::EVENT_WRITE] as $evFlag) {
               $LoopPin = new Poll($Connections);
               $PClose = $pair();
               $PAux = $pair();
               try {
                  $PinWrap::$Inner = $PAux[0];
                  $PinWrap::$Log = [];
                  $WPin = fopen("{$schemePin}://pin{$evFlag}", 'r+');
                  if ($WPin === false) {
                     throw new RuntimeException('Could not open pin stream.');
                  }
                  $LoopPin->add($PClose[0], $evFlag, new class($LoopPin, $PinWrap) {
                     private Poll $Loop;
                     private object $Wrap;
                     public function __construct (Poll $Loop, object $Wrap) { $this->Loop = $Loop; $this->Wrap = $Wrap; }
                     public function __destruct ()
                     {
                        $this->Wrap::$Log[] = 'dtor_start';
                        try {
                           $this->Loop->destroy();
                        }
                        catch (Throwable) {
                        }
                        $this->Wrap::$Log[] = 'dtor_end';
                     }
                  });
                  $LoopPin->add($WPin, $evFlag, null);
                  $WPin = null;
                  fclose($PClose[0]);
                  $pinEscaped = false;
                  try {
                     (fn () => $this->sweep(false))->call($LoopPin);
                  }
                  catch (Throwable) {
                     $pinEscaped = true;
                  }
                  if ($pinEscaped !== false || $PinWrap::$Log !== ['dtor_start', 'stream_close', 'dtor_end']) {
                     $pinOk = false;
                  }
               }
               finally {
                  $PinWrap::$Inner = null;
                  $LoopPin->destroy();
                  if (is_resource($PClose[0])) {
                     fclose($PClose[0]);
                  }
                  fclose($PClose[1]);
                  fclose($PAux[0]);
                  fclose($PAux[1]);
               }
            }
         }
         finally {
            @stream_wrapper_unregister($schemePin);
         }
         $noSocketPinEscape = $pinOk;

         // M3: Kernel::abandon() resets $pid to 0
         $Kernel256 = (fn () => $this->Kernel)->call($Loop256);
         $Kernel256->abandon();
         $pidAfterAbandon = $Kernel256->pid;
      }
      finally {
         $Loop256->destroy();
         foreach ($p256 as $Sp) {
            if (is_resource($Sp[0])) {
               fclose($Sp[0]);
            }
            if (is_resource($Sp[1])) {
               fclose($Sp[1]);
            }
         }
      }

      yield assert(
         assertion: $victimDropped === true
            && $exact256Dropped === true
            && $readsIsRef === false
            && $writesIsRef === false
            && $countersReset === true
            && $gcMoveSafe === true
            && $noSocketPinEscape === true
            && $pidAfterAbandon === 0,
         description: 'Incremental sweep(false) defeats tail-chasing, exact-256 skip, IS_REFERENCE, stale counters, GC move hazard, and $Socket pin escape, and abandon() zeroes pid — observed: '
            . json_encode([$victimDropped, $exact256Dropped, $readsIsRef, $writesIsRef, $countersReset, $gcMoveSafe, $noSocketPinEscape, $pidAfterAbandon])
      );
   }
);
