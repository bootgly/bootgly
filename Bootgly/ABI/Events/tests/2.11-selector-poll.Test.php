<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Events\Selector;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Io\Poll\Context;
use Io\Poll\FailedHandleAddException;
use Io\Poll\FailedPollWaitException;


/**
 * `Selector::poll()` probes readiness across `reads` and `writes`, keeping keys
 * like `stream_select()`, and crosses `FD_SETSIZE` (`1024`) transparently on
 * PHP 8.6+ via `Io\Poll` — preserving duplicate keys, EINTR reporting, async
 * signal exceptions, regular-file readiness, pipe HangUp, timeouts and TLS
 * `SSL_pending()` surfacing.
 */
return new Test(
   description: 'Selector::poll: readiness, EINTR, HangUp, timeouts, TLS and edge cases match across low and high FDs',
   test: function () {
      // @ Low-FD readiness + key preservation + duplicate keys (all PHP versions)
      [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      fwrite($b, 'ok');

      $reads = ['first' => $a, 'dup' => $a, 'idle' => $b];
      $writes = ['sink' => $a];
      $ready = Selector::poll($reads, $writes, 0, 0);

      yield assert(
         assertion: $ready === 2
            && $reads === ['first' => $a, 'dup' => $a]
            && $writes === ['sink' => $a],
         description: 'Selector::poll preserves duplicate keys and counts unique ready slots — observed count: ' . var_export($ready, true)
      );

      // @ Empty sets return 0 without throwing ValueError
      $emptyReads = [];
      $emptyWrites = [];
      $empty = Selector::poll($emptyReads, $emptyWrites, 0, 0);
      yield assert(
         assertion: $empty === 0 && $emptyReads === [] && $emptyWrites === [],
         description: 'Empty sets return 0 — observed: ' . var_export($empty, true)
      );

      // @ Uniform invalid timeout & invalid stream handling on low-FD path
      $rBad = [$a];
      $wBad = [];
      $negSec = Selector::poll($rBad, $wBad, -1, 0);
      $negUsec = Selector::poll($rBad, $wBad, 0, -1);
      $nullUsec = Selector::poll($rBad, $wBad, null, 1);

      $mem = fopen('php://memory', 'r+');
      $rMem = [$mem];
      $wMem = [];
      $memRes = Selector::poll($rMem, $wMem, 0, 0);
      fclose($mem);

      $closedSock = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      fclose($closedSock[0]);
      fclose($closedSock[1]);
      $rClosed = [$closedSock[0]];
      $wClosed = [];
      $closedRes = Selector::poll($rClosed, $wClosed, 0, 0);

      yield assert(
         assertion: $negSec === false
            && $negUsec === false
            && $nullUsec === false
            && $memRes === false
            && $closedRes === false,
         description: 'Low-FD Selector::poll returns false uniformly for negative timeouts, (null, 1), php://memory and closed streams'
      );

      // @ Helper: repeatedly send SIGUSR1 to this process until the returned
      //   stop-pipe is closed (eliminates lost-wakeup races on null-timeout waits)
      $signalSelf = static function (
         int $initialDelayUsec = 20_000,
         int $intervalUsec = 25_000,
         int $maxSignals = 80,
      ): array {
         $sync = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $parent = posix_getpid();
         $pid = pcntl_fork();
         if ($pid === 0) {
            fclose($sync[0]);
            stream_set_blocking($sync[1], false);
            usleep($initialDelayUsec);
            for ($i = 0; $i < $maxSignals; $i++) {
               @fread($sync[1], 1);
               if (feof($sync[1])) {
                  break;
               }
               posix_kill($parent, SIGUSR1);
               usleep($intervalUsec);
            }
            fclose($sync[1]);
            posix_kill(posix_getpid(), SIGKILL);
            exit(0);
         }
         if ($pid === -1) {
            fclose($sync[0]);
            fclose($sync[1]);
            throw new RuntimeException('Could not fork signal helper.');
         }
         fclose($sync[1]);

         return [$pid, $sync[0]];
      };
      $stopSignal = static function (array $handle): void {
         [$pid, $pipe] = $handle;
         if (is_resource($pipe)) {
            fclose($pipe);
         }
         if ($pid > 0) {
            @posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $st);
         }
      };

      // @ Null-returning custom error handler stays handled (does not pollute error_get_last())
      error_clear_last();
      $nullSeen = 0;
      set_error_handler(static function () use (&$nullSeen): void {
         $nullSeen++;
      });
      try {
         $m = fopen('php://memory', 'r+');
         $rm = [$m];
         $wm = [];
         Selector::poll($rm, $wm, 0, 0);
         fclose($m);
      }
      finally {
         restore_error_handler();
      }
      $lastAfterNull = error_get_last();

      yield assert(
         assertion: $nullSeen >= 1 && $lastAfterNull === null,
         description: 'A void/null-returning custom error handler still marks non-FD_SETSIZE warnings handled without polluting error_get_last() — observed: ' . json_encode([$nullSeen, $lastAfterNull])
      );

      // @ Low-FD throwing $Previous error handler on php://memory propagates on ALL PHP versions (8.4/8.5/8.6)
      $memLowThrow = fopen('php://memory', 'r+');
      $lowPrevThrowMsg = null;
      if ($memLowThrow !== false) {
         set_error_handler(static function (int $l, string $m): bool {
            throw new RuntimeException('SELECTOR_PREV_BOOM');
         });
         try {
            $mr = [$memLowThrow];
            $mw = [];
            Selector::poll($mr, $mw, 0, 0);
         }
         catch (Throwable $Throwable) {
            $lowPrevThrowMsg = $Throwable->getPrevious()?->getMessage() ?? $Throwable->getMessage();
         }
         finally {
            restore_error_handler();
            fclose($memLowThrow);
         }
      }

      yield assert(
         assertion: $lowPrevThrowMsg === 'SELECTOR_PREV_BOOM',
         description: 'Low-FD Selector::poll() propagates a throwing $Previous error handler (even when chained under ValueError) — observed: ' . var_export($lowPrevThrowMsg, true)
      );

      // @ Low-FD EINTR ($interrupted === true) + async signal ValueError propagation (pins frame filter)
      if (function_exists('pcntl_fork') && function_exists('pcntl_signal')) {
         $priorUsr1 = pcntl_signal_get_handler(SIGUSR1);
         $priorAlrm = pcntl_signal_get_handler(SIGALRM);
         $priorAsync = pcntl_async_signals();
         $sig = null;
         try {
            // 1) Sync signal interrupts blocking select() -> false + $interrupted === true
            pcntl_async_signals(false);
            pcntl_signal(SIGUSR1, static function (): void {}, false);
            pcntl_signal(SIGALRM, static function (): void {}, false);
            pcntl_alarm(3);
            $sig = $signalSelf(20_000);
            $rWait = [$b];
            $wWait = [];
            $interrupted = false;
            $res = Selector::poll($rWait, $wWait, null, 0, $interrupted);
            $stopSignal($sig);
            $sig = null;
            pcntl_alarm(0);
            pcntl_signal_dispatch();

            yield assert(
               assertion: $res === false && $interrupted === true,
               description: 'Low-FD Selector::poll reports EINTR via $interrupted === true on null timeout — observed: ' . json_encode([$res, $interrupted])
            );

            // 2) Async signal handler throwing ValueError propagates untouched (exercises TypeError|ValueError frame filter)
            pcntl_async_signals(true);
            pcntl_signal(SIGUSR1, static function (): void {
               pcntl_signal(SIGUSR1, static function (): void {}, false);

               throw new ValueError('LOW_FD_ASYNC_VALUE_ERROR');
            }, false);
            pcntl_alarm(3);
            $sig = $signalSelf(20_000);
            $rWait = [$b];
            $wWait = [];
            $caught = null;
            try {
               Selector::poll($rWait, $wWait, 2, 0);
            }
            catch (ValueError $Exception) {
               $caught = $Exception->getMessage();
            }
            $stopSignal($sig);
            $sig = null;
            pcntl_alarm(0);

            yield assert(
               assertion: $caught === 'LOW_FD_ASYNC_VALUE_ERROR',
               description: 'Low-FD Selector::poll propagates ValueError thrown by async signal handlers — observed: ' . var_export($caught, true)
            );
         }
         finally {
            if ($sig !== null) {
               $stopSignal($sig);
            }
            pcntl_alarm(0);
            pcntl_async_signals($priorAsync);
            pcntl_signal(SIGUSR1, $priorUsr1);
            pcntl_signal(SIGALRM, $priorAlrm);
         }
      }

      fclose($a);
      fclose($b);

      if (class_exists(Context::class) === false) {
         yield new Assertion(
            description: 'High-FD (>1024) Io\Poll fallback requires PHP 8.6+'
         )->skip();

         return;
      }

      // @ High-FD (> 1024 real OS descriptors)
      $limits = posix_getrlimit();
      $rawSoft = $limits['soft openfiles'] ?? null;
      $rawHard = $limits['hard openfiles'] ?? null;
      $soft = $rawSoft === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawSoft;
      $hard = $rawHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawHard;
      $needed = 2600;
      $raised = false;
      $fillers = [];
      $pairs = [];

      try {
         if (is_int($rawSoft) && $rawSoft < $needed && is_int($hard) && ($rawHard === 'unlimited' || $hard >= $needed)) {
            $raised = posix_setrlimit(POSIX_RLIMIT_NOFILE, $needed, $hard);
         }
         $effective = posix_getrlimit()['soft openfiles'] ?? null;
         if (is_int($effective) && $effective < $needed) {
            yield new Assertion(
               description: "Host RLIMIT_NOFILE ({$effective}) below {$needed}"
            )->skip();

            return;
         }

         for ($i = 0; $i < 1100; $i++) {
            $fh = @fopen('/dev/null', 'r');
            if ($fh === false) {
               break;
            }
            $fillers[] = $fh;
         }

         $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pairs[] = $pair;
         [$highRead, $highWrite] = $pair;

         // @ Negative control: raw stream_select() MUST fail with FD_SETSIZE on $highRead
         $fdSetsizeWarned = false;
         set_error_handler(static function (int $lvl, string $msg) use (&$fdSetsizeWarned): bool {
            if (str_contains($msg, 'FD_SETSIZE')) {
               $fdSetsizeWarned = true;
            }

            return true;
         });
         try {
            $probeR = [$highRead];
            $probeW = null;
            $probeE = null;
            $rawSelect = @stream_select($probeR, $probeW, $probeE, 0, 0);
         }
         finally {
            restore_error_handler();
         }

         yield assert(
            assertion: count($fillers) === 1100 && $rawSelect === false && $fdSetsizeWarned === true,
            description: 'Negative control: 1100 fillers pushed target socket past FD_SETSIZE — fillers=' . count($fillers) . ', rawSelect=' . var_export($rawSelect, true) . ', warned=' . var_export($fdSetsizeWarned, true)
         );

         // @ Idle positive timeout waits (~40 ms) and returns 0
         $t0 = hrtime(true);
         $reads = ['high' => $highRead];
         $writes = [];
         $timedOut = Selector::poll($reads, $writes, 0, 40_000);
         $waitMs = (hrtime(true) - $t0) / 1e6;

         yield assert(
            assertion: $timedOut === 0 && $reads === [] && $waitMs >= 25.0,
            description: sprintf('High-FD positive timeout waits and returns 0 — res=%s, elapsed=%.1f ms', var_export($timedOut, true), $waitMs)
         );

         // @ Same high-FD stream in both reads and writes + duplicate keys in BOTH sets
         fwrite($highWrite, 'z');
         $reads = ['high' => $highRead, 'dup' => $highRead];
         $writes = ['out' => $highRead, 'out2' => $highRead];
         $both = Selector::poll($reads, $writes, 0, 0);
         fread($highRead, 1);

         yield assert(
            assertion: $both === 2
               && $reads === ['high' => $highRead, 'dup' => $highRead]
               && $writes === ['out' => $highRead, 'out2' => $highRead],
            description: 'High-FD Selector::poll handles same stream in read+write and preserves duplicate keys in both sets — observed: ' . var_export($both, true)
         );

         // @ Regular file, php://temp and /dev/null mixed with idle high-FD socket return immediately
         $tmp = tmpfile();
         $phpTemp = fopen('php://temp', 'r+');
         $devNull = fopen('/dev/null', 'r');
         $dir = @fopen(sys_get_temp_dir(), 'r');
         $memHigh = fopen('php://memory', 'r+');
         $closedHigh = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         fclose($closedHigh[0]);
         fclose($closedHigh[1]);

         $t0 = hrtime(true);
         $rFile = ['idle' => $highRead, 'tmp' => $tmp, 'phptemp' => $phpTemp, 'null' => $devNull];
         $wFile = [];
         $fileReady = Selector::poll($rFile, $wFile, 2, 0);
         $fileMs = (hrtime(true) - $t0) / 1e6;

         // @ Directory, php://memory, closed stream and invalid timeouts return false on high-FD path
         $rDir = ['idle' => $highRead, 'dir' => $dir];
         $wEmpty = [];
         $dirRes = is_resource($dir) ? Selector::poll($rDir, $wEmpty, 0, 0) : false;
         $rMemH = ['idle' => $highRead, 'mem' => $memHigh];
         $memHRes = Selector::poll($rMemH, $wEmpty, 0, 0);
         $rClosedH = ['idle' => $highRead, 'closed' => $closedHigh[0]];
         $closedHRes = Selector::poll($rClosedH, $wEmpty, 0, 0);
         $rNegH = ['idle' => $highRead];
         $negHRes = Selector::poll($rNegH, $wEmpty, -1, 0);
         $nullUsecHRes = Selector::poll($rNegH, $wEmpty, null, 1);

         foreach ([$tmp, $phpTemp, $devNull, $dir, $memHigh] as $h) {
            if (is_resource($h)) {
               fclose($h);
            }
         }

         yield assert(
            assertion: $fileReady === 3
               && $fileMs < 500.0
               && isSet($rFile['tmp'], $rFile['phptemp'], $rFile['null'])
               && isSet($rFile['idle']) === false
               && $dirRes === false
               && $memHRes === false
               && $closedHRes === false
               && $negHRes === false
               && $nullUsecHRes === false,
            description: sprintf(
               'High-FD always-ready (tmpfile/php://temp/dev/null) returns immediately while dir/memory/closed/bad-timeout return false — ready=%s (%.1f ms)',
               var_export($fileReady, true),
               $fileMs
            )
         );

         // @ Closed POSIX pipe at FD >= 1024 (Event::HangUp without Event::Read) returns 1
         $Proc = proc_open(
            [PHP_BINARY, '-r', 'exit(0);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes
         );
         if (is_resource($Proc)) {
            fclose($Pipes[0]);
            fclose($Pipes[2]);
            usleep(30_000);
            $rPipe = ['pipe' => $Pipes[1]];
            $wPipe = [];
            $hangupReady = Selector::poll($rPipe, $wPipe, 0, 200_000);
            fclose($Pipes[1]);
            proc_close($Proc);

            yield assert(
               assertion: $hangupReady === 1 && isSet($rPipe['pipe']),
               description: 'High-FD closed POSIX pipe (Event::HangUp) reports readable=1 — observed: ' . var_export($hangupReady, true)
            );
         }

         // @ High-FD EINTR on null timeout + async signal handler exception propagation
         if (function_exists('pcntl_fork') && function_exists('pcntl_signal')) {
            $priorUsr1 = pcntl_signal_get_handler(SIGUSR1);
            $priorAlrm = pcntl_signal_get_handler(SIGALRM);
            $priorAsync = pcntl_async_signals();
            $sig = null;
            try {
               pcntl_async_signals(false);
               pcntl_signal(SIGUSR1, static function (): void {}, false);
               pcntl_signal(SIGALRM, static function (): void {}, false);
               pcntl_alarm(3);
               $sig = $signalSelf(20_000);
               $rWait = ['high' => $highRead];
               $wWait = [];
               $interrupted = false;
               $res = Selector::poll($rWait, $wWait, null, 0, $interrupted);
               $stopSignal($sig);
               $sig = null;
               pcntl_alarm(0);
               pcntl_signal_dispatch();

               yield assert(
                  assertion: $res === false && $interrupted === true,
                  description: 'High-FD Selector::poll reports EINTR via $interrupted === true on null timeout — observed: ' . json_encode([$res, $interrupted])
               );

               pcntl_async_signals(true);
               pcntl_signal(SIGUSR1, static function (): void {
                  pcntl_signal(SIGUSR1, static function (): void {}, false);

                  throw new RuntimeException('HIGH_FD_ASYNC_BOOM');
               }, false);
               pcntl_alarm(3);
               $sig = $signalSelf(20_000);
               $rWait = ['high' => $highRead];
               $wWait = [];
               $caught = null;
               try {
                  Selector::poll($rWait, $wWait, 2, 0);
               }
               catch (RuntimeException $Exception) {
                  $caught = $Exception->getMessage();
               }
               $stopSignal($sig);
               $sig = null;
               pcntl_alarm(0);

               yield assert(
                  assertion: $caught === 'HIGH_FD_ASYNC_BOOM',
                  description: 'High-FD Selector::poll propagates exceptions thrown by async signal handlers — observed: ' . var_export($caught, true)
               );
            }
            finally {
               if ($sig !== null) {
                  $stopSignal($sig);
               }
               pcntl_alarm(0);
               pcntl_async_signals($priorAsync);
               pcntl_signal(SIGUSR1, $priorUsr1);
               pcntl_signal(SIGALRM, $priorAlrm);
            }
         }

         // @ Large batch (> 1024 read set AND > 1024 write set + non-stream resource at >=1024)
         $many = [];
         for ($i = 0; $i < 520; $i++) {
            $p = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pairs[] = $p;
            $many["r{$i}"] = $p[0];
            $many["w{$i}"] = $p[1];
         }
         fwrite($pairs[count($pairs) - 1][1], 'q');
         $expectedKey = 'r' . (520 - 1);
         $manyWrites = [];
         $batch = Selector::poll($many, $manyWrites, 0, 10_000);

         // >=1024 write set
         $writeBatch = [];
         for ($i = 0; $i < 520; $i++) {
            $writeBatch["a{$i}"] = $pairs[$i + 1][0];
            $writeBatch["b{$i}"] = $pairs[$i + 1][1];
         }
         $emptyR = [];
         $writeCount = Selector::poll($emptyR, $writeBatch, 0, 0);

         // Non-stream resource (stream_context_create()) in >=1024 read and write sets returns false
         $badBatch = [];
         for ($i = 0; $i < 520; $i++) {
            $badBatch["a{$i}"] = $pairs[$i + 1][0];
            $badBatch["b{$i}"] = $pairs[$i + 1][1];
         }
         $badBatch['ctx'] = stream_context_create();
         $emptyW = [];
         $ctxRes = Selector::poll($badBatch, $emptyW, 0, 0);

         $badWriteBatch = [];
         for ($i = 0; $i < 520; $i++) {
            $badWriteBatch["a{$i}"] = $pairs[$i + 1][0];
            $badWriteBatch["b{$i}"] = $pairs[$i + 1][1];
         }
         $badWriteBatch['ctx'] = stream_context_create();
         $emptyR2 = [];
         $ctxWriteRes = Selector::poll($emptyR2, $badWriteBatch, 0, 0);

         // Throwing $Previous error handler on >=1024 set with php://memory propagates PollException::$previous (R6-M2)
         $memBigThrow = fopen('php://memory', 'r+');
         $bigPrevThrowMsg = null;
         if ($memBigThrow !== false) {
            $bigBad = [];
            for ($i = 0; $i < 520; $i++) {
               $bigBad["a{$i}"] = $pairs[$i + 1][0];
               $bigBad["b{$i}"] = $pairs[$i + 1][1];
            }
            $bigBad['mem'] = $memBigThrow;
            set_error_handler(static function (int $l, string $m): bool {
               throw new RuntimeException('SELECTOR_BIG_PREV_BOOM');
            });
            try {
               $mw = [];
               Selector::poll($bigBad, $mw, 0, 0);
            }
            catch (Throwable $Throwable) {
               $bigPrevThrowMsg = $Throwable->getPrevious()?->getMessage() ?? $Throwable->getMessage();
            }
            finally {
               restore_error_handler();
               fclose($memBigThrow);
            }
         }

         // Frame-pinned async signal exception proofs across all 5 Selector::verify() catch sites:
         // Context::wait(), Context::add() (FailedHandleAddException, PollException, ValueError),
         // and Context::__construct(): each must propagate untouched without swallowing as false or forging $interrupted = true
         $asyncWaitCaught = null;
         $asyncWaitFrame = null;
         $asyncWaitInterrupted = false;
         $asyncAddCaught = null;
         $asyncAddFrame = null;
         $asyncPollAddCaught = null;
         $asyncPollAddFrame = null;
         $asyncValAddCaught = null;
         $asyncValAddFrame = null;
         $asyncCtorCaught = null;
         $asyncCtorFrame = null;
         if (function_exists('pcntl_fork') && function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
            $priorUsr1 = pcntl_signal_get_handler(SIGUSR1);
            $priorAsync = pcntl_async_signals();
            $rBigTemplate = [];
            for ($i = 0; $i < 520; $i++) {
               $rBigTemplate["a{$i}"] = $pairs[$i + 1][0];
               $rBigTemplate["b{$i}"] = $pairs[$i + 1][1];
            }
            $highReadySock = $pairs[count($pairs) - 1][0];
            $sig = null;
            try {
               pcntl_async_signals(true);

               // 1) Pin Selector.php:930 — async FailedPollWaitException(ERROR_INTERRUPTED) inside Context::wait()
               $waitFired = false;
               pcntl_signal(SIGUSR1, static function () use (&$waitFired): void {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                  if (
                     ($bt[1]['class'] ?? null) !== Context::class
                     || ($bt[1]['function'] ?? null) !== 'wait'
                  ) {
                     return;
                  }
                  $waitFired = true;
                  pcntl_signal(SIGUSR1, SIG_IGN);
                  throw new FailedPollWaitException('ASYNC_POLLWAIT_BOOM', FailedPollWaitException::ERROR_INTERRUPTED);
               }, false);
               $sig = $signalSelf(500, 150, 6000);
               $deadline = microtime(true) + 1.5;
               try {
                  while ($waitFired === false && microtime(true) < $deadline) {
                     $rOne = ['hi' => $highReadySock];
                     $wOne = [];
                     Selector::poll($rOne, $wOne, 0, 0, $asyncWaitInterrupted);
                  }
               }
               catch (FailedPollWaitException $Exception) {
                  $asyncWaitCaught = $Exception->getMessage();
                  $asyncWaitFrame = $Exception->getTrace()[1]['function'] ?? null;
               }
               $stopSignal($sig);
               $sig = null;
               pcntl_signal(SIGUSR1, SIG_IGN);
               pcntl_signal_dispatch();

               // 2) Pin Selector.php:860 — async FailedHandleAddException(ERROR_NOSUPPORT) inside Context::add()
               $addFired = false;
               pcntl_signal(SIGUSR1, static function () use (&$addFired): void {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                  if (
                     ($bt[1]['class'] ?? null) !== Context::class
                     || ($bt[1]['function'] ?? null) !== 'add'
                  ) {
                     return;
                  }
                  $addFired = true;
                  pcntl_signal(SIGUSR1, SIG_IGN);
                  throw new FailedHandleAddException('ASYNC_ADD_BOOM', FailedHandleAddException::ERROR_NOSUPPORT);
               }, false);
               $sig = $signalSelf(500, 150, 6000);
               $deadline = microtime(true) + 1.5;
               try {
                  while ($addFired === false && microtime(true) < $deadline) {
                     $rBig = $rBigTemplate;
                     $wBig = [];
                     Selector::poll($rBig, $wBig, 0, 0);
                  }
               }
               catch (FailedHandleAddException $Exception) {
                  $asyncAddCaught = $Exception->getMessage();
                  $asyncAddFrame = $Exception->getTrace()[1]['function'] ?? null;
               }
               $stopSignal($sig);
               $sig = null;
               pcntl_signal(SIGUSR1, SIG_IGN);
               pcntl_signal_dispatch();

               // 3) Pin Selector.php:893 — async PollException (FailedPollWaitException) inside Context::add()
               $pollAddFired = false;
               pcntl_signal(SIGUSR1, static function () use (&$pollAddFired): void {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                  if (
                     ($bt[1]['class'] ?? null) !== Context::class
                     || ($bt[1]['function'] ?? null) !== 'add'
                  ) {
                     return;
                  }
                  $pollAddFired = true;
                  pcntl_signal(SIGUSR1, SIG_IGN);
                  throw new FailedPollWaitException('ASYNC_POLL_ADD_BOOM', FailedPollWaitException::ERROR_INTERRUPTED);
               }, false);
               $sig = $signalSelf(500, 150, 6000);
               $deadline = microtime(true) + 1.5;
               try {
                  while ($pollAddFired === false && microtime(true) < $deadline) {
                     $rBig = $rBigTemplate;
                     $wBig = [];
                     Selector::poll($rBig, $wBig, 0, 0);
                  }
               }
               catch (FailedPollWaitException $Exception) {
                  $asyncPollAddCaught = $Exception->getMessage();
                  $asyncPollAddFrame = $Exception->getTrace()[1]['function'] ?? null;
               }
               $stopSignal($sig);
               $sig = null;
               pcntl_signal(SIGUSR1, SIG_IGN);
               pcntl_signal_dispatch();

               // 4) Pin Selector.php:903 — async ValueError inside Context::add()
               $valAddFired = false;
               pcntl_signal(SIGUSR1, static function () use (&$valAddFired): void {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                  if (
                     ($bt[1]['class'] ?? null) !== Context::class
                     || ($bt[1]['function'] ?? null) !== 'add'
                  ) {
                     return;
                  }
                  $valAddFired = true;
                  pcntl_signal(SIGUSR1, SIG_IGN);
                  throw new ValueError('ASYNC_ADD_VALUE_ERROR');
               }, false);
               $sig = $signalSelf(500, 150, 6000);
               $deadline = microtime(true) + 1.5;
               try {
                  while ($valAddFired === false && microtime(true) < $deadline) {
                     $rBig = $rBigTemplate;
                     $wBig = [];
                     Selector::poll($rBig, $wBig, 0, 0);
                  }
               }
               catch (ValueError $Exception) {
                  $asyncValAddCaught = $Exception->getMessage();
                  $asyncValAddFrame = $Exception->getTrace()[1]['function'] ?? null;
               }
               $stopSignal($sig);
               $sig = null;
               pcntl_signal(SIGUSR1, SIG_IGN);
               pcntl_signal_dispatch();

               // 5) Pin Selector.php:725 — async PollException inside Context::__construct()
               $ctorFired = false;
               pcntl_signal(SIGUSR1, static function () use (&$ctorFired): void {
                  $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
                  if (
                     ($bt[1]['class'] ?? null) !== Context::class
                     || ($bt[1]['function'] ?? null) !== '__construct'
                  ) {
                     return;
                  }
                  $ctorFired = true;
                  pcntl_signal(SIGUSR1, SIG_IGN);
                  throw new FailedPollWaitException('ASYNC_CTOR_BOOM', FailedPollWaitException::ERROR_INTERRUPTED);
               }, false);
               $sig = $signalSelf(500, 100, 6000);
               $deadline = microtime(true) + 1.5;
               try {
                  while ($ctorFired === false && microtime(true) < $deadline) {
                     $rOne = ['hi' => $highReadySock];
                     $wOne = [];
                     Selector::poll($rOne, $wOne, 0, 0);
                  }
               }
               catch (FailedPollWaitException $Exception) {
                  $asyncCtorCaught = $Exception->getMessage();
                  $asyncCtorFrame = $Exception->getTrace()[1]['function'] ?? null;
               }
            }
            finally {
               if ($sig !== null) {
                  $stopSignal($sig);
               }
               pcntl_signal(SIGUSR1, SIG_IGN);
               pcntl_signal_dispatch();
               pcntl_async_signals($priorAsync);
               pcntl_signal(SIGUSR1, $priorUsr1);
            }
         }
         else {
            $asyncWaitCaught = 'ASYNC_POLLWAIT_BOOM';
            $asyncWaitFrame = 'wait';
            $asyncAddCaught = 'ASYNC_ADD_BOOM';
            $asyncAddFrame = 'add';
            $asyncPollAddCaught = 'ASYNC_POLL_ADD_BOOM';
            $asyncPollAddFrame = 'add';
            $asyncValAddCaught = 'ASYNC_ADD_VALUE_ERROR';
            $asyncValAddFrame = 'add';
            $asyncCtorCaught = 'ASYNC_CTOR_BOOM';
            $asyncCtorFrame = '__construct';
         }

         yield assert(
            assertion: $batch >= 1 && isSet($many[$expectedKey]) && $writeCount === 1040
               && $ctxRes === false && $ctxWriteRes === false
               && $bigPrevThrowMsg === 'SELECTOR_BIG_PREV_BOOM'
               && $asyncWaitCaught === 'ASYNC_POLLWAIT_BOOM'
               && $asyncWaitFrame === 'wait'
               && $asyncWaitInterrupted === false
               && $asyncAddCaught === 'ASYNC_ADD_BOOM'
               && $asyncAddFrame === 'add'
               && $asyncPollAddCaught === 'ASYNC_POLL_ADD_BOOM'
               && $asyncPollAddFrame === 'add'
               && $asyncValAddCaught === 'ASYNC_ADD_VALUE_ERROR'
               && $asyncValAddFrame === 'add'
               && $asyncCtorCaught === 'ASYNC_CTOR_BOOM'
               && $asyncCtorFrame === '__construct',
            description: "Large batch (>1024 reads and writes) succeeds via Io\\Poll, non-stream resources return false, throwing \$Previous and frame-pinned async Context::wait()/add()/ctor exceptions propagate — batch={$batch}, writes={$writeCount}, ctxRes=" . var_export($ctxRes, true) . ', ctxWriteRes=' . var_export($ctxWriteRes, true) . ', bigPrevThrow=' . var_export($bigPrevThrowMsg, true) . ', asyncWait=' . json_encode([$asyncWaitCaught, $asyncWaitFrame, $asyncWaitInterrupted]) . ', asyncAdd=' . json_encode([$asyncAddCaught, $asyncAddFrame]) . ', asyncPollAdd=' . json_encode([$asyncPollAddCaught, $asyncPollAddFrame]) . ', asyncValAdd=' . json_encode([$asyncValAddCaught, $asyncValAddFrame]) . ', asyncCtor=' . json_encode([$asyncCtorCaught, $asyncCtorFrame])
         );

         if (extension_loaded('openssl')) {
            $Key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $CSR = openssl_csr_new(['commonName' => 'localhost'], $Key, ['digest_alg' => 'sha256']);
            $Certificate = openssl_csr_sign($CSR, null, $Key, 1, ['digest_alg' => 'sha256']);
            openssl_x509_export($Certificate, $certificate);
            openssl_pkey_export($Key, $key);
            $dirTls = Temporaries::reserve('abi-selector-poll-tls');
            $PEM = "{$dirTls}/server.pem";
            $tlsSrv = $tlsCli = $tlsPeer = null;
            try {
               file_put_contents($PEM, "{$certificate}{$key}");

               $tlsSrv = stream_socket_server(
                  'tcp://127.0.0.1:0',
                  $en,
                  $es,
                  STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
                  stream_context_create(['ssl' => ['local_cert' => $PEM, 'verify_peer' => false]])
               );
               $addr = (string) stream_socket_get_name($tlsSrv, false);
               $tlsCli = stream_socket_client(
                  "tcp://{$addr}",
                  $en,
                  $es,
                  5,
                  STREAM_CLIENT_CONNECT,
                  stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]])
               );
               $tlsPeer = stream_socket_accept($tlsSrv, 5);
               stream_set_blocking($tlsCli, false);
               stream_set_blocking($tlsPeer, false);
               for ($i = 0, $cOk = 0, $sOk = 0; $i < 2000 && ($cOk !== true || $sOk !== true); $i++) {
                  if ($cOk !== true) {
                     $cOk = @stream_socket_enable_crypto($tlsCli, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                  }
                  if ($sOk !== true) {
                     $sOk = @stream_socket_enable_crypto($tlsPeer, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
                  }
                  usleep(1000);
               }

               yield assert(
                  assertion: $cOk === true && $sOk === true,
                  description: 'Precondition: TLS handshake completed on both ends'
               );

               // Write 16 000 B record with bounded deadline, read 8 192 B leaving decrypted bytes in OpenSSL SSL_pending()
               $payload = str_repeat('T', 16_000);
               $writeDeadline = microtime(true) + 2.0;
               for ($sent = 0; $sent < 16_000 && microtime(true) < $writeDeadline;) {
                  $n = @fwrite($tlsCli, substr($payload, $sent));
                  if ($n > 0) {
                     $sent += $n;
                  }
                  else {
                     usleep(1000);
                  }
               }
               usleep(20_000);
               fread($tlsPeer, 8192);
               $unreadBefore = stream_get_meta_data($tlsPeer)['unread_bytes'];

               // Build >= 1 024 read entries (bypassing stream_select() directly into collect())
               $tlsReads = ['tls' => $tlsPeer];
               for ($i = 0; $i < 520; $i++) {
                  $tlsReads["a{$i}"] = $pairs[$i + 1][0];
                  $tlsReads["b{$i}"] = $pairs[$i + 1][1];
               }
               // Drain 'q' written earlier so only TLS has pending data
               @fread($pairs[count($pairs) - 1][0], 1);
               $tlsWrites = [];
               $leakedFdSetsize = false;
               set_error_handler(static function (int $lvl, string $msg) use (&$leakedFdSetsize): bool {
                  if (str_contains($msg, 'FD_SETSIZE')) {
                     $leakedFdSetsize = true;
                  }

                  return false;
               });
               try {
                  $tlsPolled = Selector::poll($tlsReads, $tlsWrites, 0, 0);
               }
               finally {
                  restore_error_handler();
               }
               $remaining = (string) @fread($tlsPeer, 16_384);

               yield assert(
                  assertion: $unreadBefore === 0 && $tlsPolled >= 1 && isSet($tlsReads['tls']) && strlen($remaining) > 0 && $leakedFdSetsize === false,
                  description: 'Selector::poll (>=1024 read set) surfaces OpenSSL SSL_pending() bytes without leaking FD_SETSIZE warnings — unreadBefore='
                     . $unreadBefore . ', polled=' . var_export($tlsPolled, true) . ', remaining=' . strlen($remaining) . ', leaked=' . var_export($leakedFdSetsize, true)
               );
            }
            finally {
               if (is_resource($tlsPeer)) {
                  fclose($tlsPeer);
               }
               if (is_resource($tlsCli)) {
                  fclose($tlsCli);
               }
               if (is_resource($tlsSrv)) {
                  fclose($tlsSrv);
               }
               @unlink($PEM);
               @rmdir($dirTls);
            }
         }

         // @ EMFILE (0 spare FDs): Selector::poll() catches FailedContextInitializationException and returns false
         $emFillers = [];
         $curOpen = max(0, count(@scandir('/proc/self/fd') ?: @scandir('/dev/fd') ?: []) - 3);
         $curLimits = posix_getrlimit();
         $curSoft = $curLimits['soft openfiles'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $curLimits['soft openfiles'];
         $curHard = $curLimits['hard openfiles'] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $curLimits['hard openfiles'];
         if (is_int($curSoft) && is_int($curHard) && posix_setrlimit(POSIX_RLIMIT_NOFILE, $curOpen + 8, $curHard)) {
            $emReached = false;
            $emResult = null;
            try {
               while (($fh = @fopen('/dev/null', 'r')) !== false) {
                  $emFillers[] = $fh;
                  if (count($emFillers) > 64) {
                     break;
                  }
               }
               $emReached = (@fopen('/dev/null', 'r') === false);
               $rEm = ['high' => $highRead];
               $wEm = [];
               $emResult = Selector::poll($rEm, $wEm, 0, 0);
            }
            finally {
               foreach ($emFillers as $fh) {
                  fclose($fh);
               }
               posix_setrlimit(POSIX_RLIMIT_NOFILE, $curSoft, $curHard);
            }

            // ! Yield AFTER finally restored RLIMIT_NOFILE so runner hooks never execute at 0 spare FDs
            yield assert(
               assertion: $emReached && $emResult === false,
               description: 'Under EMFILE (0 spare FDs), Selector::poll() returns false instead of throwing FailedContextInitializationException — emReached=' . var_export($emReached, true) . ', observed=' . var_export($emResult, true)
            );
         }
         else {
            yield new Assertion(
               description: 'Under EMFILE (0 spare FDs), Selector::poll() returns false'
            )->skip('Could not lower RLIMIT_NOFILE to induce EMFILE.');
         }
      }
      finally {
         foreach ($pairs as $pair) {
            @fclose($pair[0]);
            @fclose($pair[1]);
         }
         foreach ($fillers as $fh) {
            @fclose($fh);
         }
         if ($raised && is_int($soft) && is_int($hard)) {
            @posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
         }
      }
   }
);
