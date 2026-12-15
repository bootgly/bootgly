<?php

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Io\Poll\Context;


/**
 * Past `Select::CAPACITY` (the FD_SETSIZE ceiling `stream_select()` lives
 * under), the Poll loop keeps admitting and dispatching: 1 500 socket pairs
 * are watched, and readiness on an early and on the last one reaches its
 * payload.
 */
return new Test(
   description: 'Poll: admits and dispatches 1 500 descriptors, past Select::CAPACITY',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $count = 1500;

      // ! 2 descriptors per pair, plus the runner's own
      $limits = posix_getrlimit();
      $rawSoft = $limits['soft openfiles'] ?? null;
      $rawHard = $limits['hard openfiles'] ?? null;
      $soft = $rawSoft === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawSoft;
      $hard = $rawHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawHard;
      $needed = $count * 2 + 512;
      $raised = false;
      if (is_int($rawSoft) && $rawSoft < $needed && is_int($hard) && ($rawHard === 'unlimited' || $hard >= $needed)) {
         $raised = posix_setrlimit(POSIX_RLIMIT_NOFILE, $needed, $hard);
      }

      $Readers = [];
      $Pairs = [];
      try {
         $available = posix_getrlimit()['soft openfiles'] ?? null;
         if (is_int($available) && $available < $needed) {
            yield new Assertion(
               description: "Host RLIMIT_NOFILE ({$available}) below {$needed}"
            )->skip();

            return;
         }

         $Loop = new Poll($Connections);
         $admitted = 0;
         for ($i = 0; $i < $count; $i++) {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               break;
            }
            $Pairs[$i] = $Pair;
            $Readers[$i] = new class {
               public int $bytes = 0;
               public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
            };
            $admitted += $Loop->add($Pair[0], Poll::EVENT_READ, $Readers[$i]) ? 1 : 0;
         }
         $watched = count((fn () => $this->Watchers)->call((fn () => $this->Kernel)->call($Loop)));

         yield assert(
            assertion: $admitted === $count && $watched === $count && $count > Select::CAPACITY,
            description: "Every descriptor is admitted into the kernel context — observed admitted {$admitted}, watched {$watched}"
         );

         $last = $count - 1;
         fwrite($Pairs[3][1], 'z');
         fwrite($Pairs[$last][1], 'z');
         $Loop->repeat(0.002, function () use ($Readers, $last, $Loop): void {
            if ($Readers[3]->bytes === 1 && $Readers[$last]->bytes === 1) {
               $Loop->destroy();
            }
         });
         $Loop->defer(microtime(true) + 1, fn () => $Loop->destroy());
         $Loop->loop();

         $quiet = 0;
         foreach ($Readers as $i => $Reader) {
            if ($i !== 3 && $i !== $last && $Reader->bytes === 0) {
               $quiet++;
            }
         }

         yield assert(
            assertion: $Readers[3]->bytes === 1 && $Readers[$last]->bytes === 1 && $quiet === $count - 2,
            description: "Only the descriptors with data are dispatched, the last one included — observed early {$Readers[3]->bytes}, last {$Readers[$last]->bytes}, quiet {$quiet}"
         );

         // @ `Poll::verify()` admission paths: inside a Fiber, with async signals,
         //   mutation-retry during `stream_cast()`, and throw rollback (`revert`).
         // 1) Inside a Fiber
         $LoopFiber = new Poll($Connections);
         $FPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Pairs[] = $FPair ?: [];
         $FReader = new class {
            public int $bytes = 0;
            public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
         };
         $addedInFiber = false;
         (new Fiber(static function () use ($LoopFiber, $FPair, $FReader, &$addedInFiber): void {
            $addedInFiber = $FPair !== false && $LoopFiber->add($FPair[0], Poll::EVENT_READ, $FReader);
         }))->start();
         if ($FPair !== false) {
            fwrite($FPair[1], 'ok');
         }
         $LoopFiber->repeat(0.002, static function () use ($FReader, $LoopFiber): void {
            if ($FReader->bytes === 2) {
               $LoopFiber->destroy();
            }
         });
         $LoopFiber->defer(microtime(true) + 0.5, static fn () => $LoopFiber->destroy());
         $LoopFiber->loop();

         yield assert(
            assertion: $addedInFiber === true && $FReader->bytes === 2,
            description: "Poll::add() inside a Fiber admits via verify() and dispatches — added=" . var_export($addedInFiber, true) . ", bytes={$FReader->bytes}"
         );

         // 2) With pcntl_async_signals(true)
         $prevAsync = pcntl_async_signals();
         $APair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Pairs[] = $APair ?: [];
         $AReader = new class {
            public int $bytes = 0;
            public function reading ($Socket): void { $this->bytes += strlen((string) @fread($Socket, 64)); }
         };
         $addedAsync = false;
         try {
            pcntl_async_signals(true);
            $LoopAsync = new Poll($Connections);
            $addedAsync = $APair !== false && $LoopAsync->add($APair[0], Poll::EVENT_READ, $AReader);
            if ($APair !== false) {
               fwrite($APair[1], 'as');
            }
            $LoopAsync->repeat(0.002, static function () use ($AReader, $LoopAsync): void {
               if ($AReader->bytes === 2) {
                  $LoopAsync->destroy();
               }
            });
            $LoopAsync->defer(microtime(true) + 0.5, static fn () => $LoopAsync->destroy());
            $LoopAsync->loop();
         }
         finally {
            pcntl_async_signals($prevAsync);
         }

         yield assert(
            assertion: $addedAsync === true && $AReader->bytes === 2,
            description: "Poll::add() with async signals admits via verify() and dispatches — added=" . var_export($addedAsync, true) . ", bytes={$AReader->bytes}"
         );

         // 3) Inside a Fiber: mutation-retry and throw rollback in verify()
         $scheme = 'pollverify' . getmypid();
         $Wrapper = new class {
            /** @var null|resource */
            public static mixed $Inner = null;
            public static null|Closure $OnCast = null;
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
         };
         stream_wrapper_register($scheme, $Wrapper::class);
         $retryAdded = false;
         $throwCaught = false;
         $orphanedAfterThrow = -1;
         $WrappedRetry = null;
         $WrappedThrow = null;
         try {
            // 3a) Mutation + async-signal enable during stream_cast() inside a Fiber:
            //     forces verify() retry pass AND exercises lines 2968-2974 re-masking
            $LoopRetry = new Poll($Connections);
            $InnerRetry = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $SidePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $Pairs[] = $InnerRetry ?: [];
            $Pairs[] = $SidePair ?: [];
            $Wrapper::$Inner = $InnerRetry !== false ? $InnerRetry[0] : null;
            $casts = 0;
            $prevRetryAsync = pcntl_async_signals();
            $asyncRestoredAfterRetry = false;
            $Wrapper::$OnCast = static function () use (&$casts, $LoopRetry, $SidePair, $Wrapper) {
               $casts++;
               if ($casts === 1 && $SidePair !== false) {
                  $LoopRetry->add($SidePair[0], Poll::EVENT_READ, null);
                  pcntl_async_signals(true);
               }

               return $Wrapper::$Inner ?? false;
            };
            $WrappedRetry = fopen("{$scheme}://retry", 'r+');
            try {
               pcntl_async_signals(false);
               (new Fiber(static function () use ($LoopRetry, $WrappedRetry, &$retryAdded, &$asyncRestoredAfterRetry): void {
                  $retryAdded = is_resource($WrappedRetry) && $LoopRetry->add($WrappedRetry, Poll::EVENT_READ, null);
                  $asyncRestoredAfterRetry = pcntl_async_signals() === true;
               }))->start();
            }
            finally {
               pcntl_async_signals($prevRetryAsync);
            }
            $LoopRetry->destroy();

            // 3b) Throwing inside `stream_cast()` from a Fiber via `verify()` returns
            //     false cleanly with zero orphaned watchers.
            $LoopThrow = new Poll($Connections);
            $InnerThrow = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $Pairs[] = $InnerThrow ?: [];
            $Wrapper::$Inner = $InnerThrow !== false ? $InnerThrow[0] : null;
            $Wrapper::$OnCast = static function (): never {
               throw new RuntimeException('verify cast boom');
            };
            $WrappedThrow = fopen("{$scheme}://throw", 'r+');
            $castFailedCleanly = false;
            (new Fiber(static function () use ($LoopThrow, $WrappedThrow, &$castFailedCleanly): void {
               $castFailedCleanly = is_resource($WrappedThrow) && $LoopThrow->add($WrappedThrow, Poll::EVENT_READ, null) === false;
            }))->start();
            $orphanedAfterCast = count((fn () => $this->Watchers)->call((fn () => $this->Kernel)->call($LoopThrow)));
            $LoopThrow->destroy();

            // 3c) Fork inside `stream_cast()` from a Fiber hits `Poll::verify()`'s
            //     fork-guard `finally`, abandoning the parent epoll context cleanly
            //     with zero orphaned watchers and returning false in the child.
            $LoopFork = new Poll($Connections);
            $InnerPin = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $InnerFork = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $Pairs[] = $InnerPin ?: [];
            $Pairs[] = $InnerFork ?: [];
            $schemePin = 'pollvpin' . getmypid();
            $PinWrap = new class {
               /** @var null|resource */
               public static mixed $Inner = null;
               public static bool $closedInChild = false;
               /** @var null|resource */
               public mixed $context = null;
               public function stream_open (string $p, string $m, int $o, null|string &$op): bool { return true; }
               /** @return false|resource */
               public function stream_cast (int $castAs): mixed { return self::$Inner ?? false; }
               public function stream_close (): void { self::$closedInChild = true; }
            };
            stream_wrapper_register($schemePin, $PinWrap::class);
            $WPin = null;
            $WFork = null;
            $childRc = -1;
            try {
               $PinWrap::$Inner = $InnerPin !== false ? $InnerPin[0] : null;
               $WPin = fopen("{$schemePin}://pin", 'r+');
               $Wrapper::$Inner = $InnerFork !== false ? $InnerFork[0] : null;
               $WFork = fopen("{$scheme}://fork", 'r+');
               $parentPid = getmypid();
               $Wrapper::$OnCast = static function () use ($Wrapper, $PinWrap) {
                  $p = pcntl_fork();
                  if ($p === 0) {
                     $PinWrap::$closedInChild = false;

                     return $Wrapper::$Inner ?? false;
                  }
                  if ($p > 0) {
                     pcntl_waitpid($p, $st);
                     $Wrapper::$OnCast = null;
                     $Wrapper::$Inner = $st;
                  }

                  return false;
               };
               if (is_resource($WPin)) {
                  $LoopFork->add($WPin, Poll::EVENT_READ, null);
                  // Defer del() + Fiber add() inside loop() so Kernel::$Watchers holds the last reference to $WPin
                  $LoopFork->defer(microtime(true) - 1.0, static function () use ($LoopFork, &$WPin, $WFork, $PinWrap, $parentPid): void {
                     if (is_resource($WPin)) {
                        $LoopFork->del($WPin, Poll::EVENT_READ);
                        $WPin = null;
                     }
                     (new Fiber(static function () use ($LoopFork, $WFork, $PinWrap, $parentPid): void {
                        $res = is_resource($WFork) ? $LoopFork->add($WFork, Poll::EVENT_READ, null) : true;
                        if (getmypid() !== $parentPid) {
                           $orphaned = count((fn () => $this->Watchers)->call((fn () => $this->Kernel)->call($LoopFork)));
                           exit(($res === false && $orphaned === 0 && $PinWrap::$closedInChild === true) ? 0 : 1);
                        }
                     }))->start();
                     $LoopFork->loop = false;
                  });
                  $LoopFork->loop();
               }
               $status = is_int($Wrapper::$Inner) ? $Wrapper::$Inner : -1;
               $childRc = ($status >= 0 && pcntl_wifexited($status)) ? pcntl_wexitstatus($status) : -1;
               $throwCaught = $childRc === 0;
            }
            finally {
               $PinWrap::$closedInChild = false;
               $PinWrap::$Inner = null;
               if (is_resource($WPin)) {
                  fclose($WPin);
               }
               if (is_resource($WFork)) {
                  fclose($WFork);
               }
               $LoopFork->destroy();
               @stream_wrapper_unregister($schemePin);
            }
            $orphanedAfterThrow = $orphanedAfterCast;
         }
         finally {
            $Wrapper::$OnCast = null;
            $Wrapper::$Inner = null;
            if (is_resource($WrappedRetry)) {
               fclose($WrappedRetry);
            }
            if (is_resource($WrappedThrow)) {
               fclose($WrappedThrow);
            }
            @stream_wrapper_unregister($scheme);
         }

         yield assert(
            assertion: $retryAdded === true
               && $casts === 1
               && $asyncRestoredAfterRetry === true
               && $castFailedCleanly === true
               && $throwCaught === true
               && $orphanedAfterThrow === 0,
            description: "Poll::verify() handles mutation retry, async re-mask, cast failure, and fork guard cleanly — retry=" . var_export($retryAdded, true) . ", casts={$casts}, asyncRestored=" . var_export($asyncRestoredAfterRetry, true) . ", castFail=" . var_export($castFailedCleanly, true) . ", forkGuard=" . var_export($throwCaught, true) . ", orphaned={$orphanedAfterThrow}"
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
         if ($raised && is_int($soft) && is_int($hard)) {
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
         }
      }
   }
);
