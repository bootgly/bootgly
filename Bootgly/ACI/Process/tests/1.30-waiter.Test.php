<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process;


use const INF;
use const NAN;
use const SIGINT;
use const SIGQUIT;
use const SIGTERM;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function assert;
use function count;
use function fclose;
use function function_exists;
use function hrtime;
use function implode;
use function is_array;
use function is_dir;
use function is_resource;
use function mkdir;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_getppid;
use function posix_kill;
use function rmdir;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function unlink;
use function usleep;
use InvalidArgumentException;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Waiter: validates targets strictly, redacts secrets, handles TCP/IPv6/Unix delayed readiness, deadlines, Closure probes, and signal cancellation',
   test: function () {
      $reservePort = static function (string $host = '127.0.0.1'): int {
         $bindHost = str_contains($host, ':') ? "[{$host}]" : $host;
         $Probe = @stream_socket_server("tcp://{$bindHost}:0", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         if (is_resource($Probe) === false) {
            return 0;
         }
         $name = (string) stream_socket_get_name($Probe, false);
         $pos = strrpos($name, ':');
         $port = $pos !== false ? (int) substr($name, $pos + 1) : 0;
         fclose($Probe);

         return $port;
      };

      // # 1. Empty waiter succeeds immediately, and timeout: 0.0 runs one full pass over all targets
      $Empty = new Waiter();
      $zeroPassCalls = 0;
      $ZeroPass = new Waiter([
         static function () use (&$zeroPassCalls): bool {
            $zeroPassCalls++;
            return true;
         },
         static function () use (&$zeroPassCalls): bool {
            $zeroPassCalls++;
            return true;
         },
      ]);
      $zeroPassOk = $ZeroPass->wait(timeout: 0.0);
      yield assert(
         assertion: $Empty->wait(timeout: 0.0) === true
            && $Empty->cancelled === false
            && $Empty->failures === []
            && $zeroPassOk === true
            && $zeroPassCalls === 2,
         description: 'empty Waiter returns true immediately and wait(timeout: 0.0) executes one full pass over all targets'
      );

      // # 2. Malformed targets are refused strictly without leaking credentials, queries, or fragments
      $malformed = [
         '',
         '   ',
         'localhost',
         ':5432',
         '127.0.0.1:0',
         '127.0.0.1:65536',
         '127.0.0.1:abc',
         '999.999.999.999:5432',
         '127.1:5432',
         'bad host:5432',
         'bad..host:5432',
         '[not-ipv6]:5432',
         '[::1]:0',
         '[::1]:70000',
         '[::1]',
         'http://user:topsecret@example.com:80',
         'redis://admin:topsecret@127.0.0.1:6379',
         'redis://u:topsecret://x@127.0.0.1:6379',
         'redis://default:topsecret:6379',
         'http://user%3Asecret%40example.com:80',
         'user%3Asecret%40127.0.0.1:5432',
         '127.0.0.1:6379%3fpassword=secret',
         '127.0.0.1:6379%3Fpassword=secret',
         '127.0.0.1:6379%23secret',
         '127.0.0.1:6379?password=topsecret',
         'user:topsecret@127.0.0.1:5432',
         'unix://',
         'unix://relative.sock',
         'unix:///tmp/a?x=topsecret',
         'unix:///path#topsecret',
         "127.0.0.1:54\n32",
         '127.0.0.1:5432\\x',
      ];
      $refused = 0;
      $leaked = false;
      $redactedTargets = true;
      foreach ($malformed as $target) {
         try {
            new Waiter([$target]);
         }
         catch (InvalidArgumentException $Invalid) {
            $refused++;
            $message = $Invalid->getMessage();
            if (
               str_contains($message, 'topsecret') === true
               || str_contains($message, 'secret') === true
            ) {
               $leaked = true;
            }
            if (
               (
                  $target === 'redis://default:topsecret:6379'
                  || $target === 'http://user%3Asecret%40example.com:80'
                  || $target === 'user%3Asecret%40127.0.0.1:5432'
                  || $target === '127.0.0.1:6379%3fpassword=secret'
                  || $target === '127.0.0.1:6379%3Fpassword=secret'
                  || $target === '127.0.0.1:6379%23secret'
               )
               && str_contains($message, '[redacted target]') === false
            ) {
               $redactedTargets = false;
            }
         }
      }
      yield assert(
         assertion: $refused === count($malformed) && $leaked === false && $redactedTargets === true,
         description: "all malformed targets are refused with zero secret/query/fragment leakage and redacted schemes/percent-encoding (refused={$refused}/" . count($malformed) . ', leaked=' . ($leaked ? 'yes' : 'no') . ', redactedTargets=' . ($redactedTargets ? 'yes' : 'no') . ')'
      );

      // # 3. Target deduplication
      $Dup = new Waiter(['127.0.0.1:5432', '127.0.0.1:5432', '[::1]:6379', '[::1]:6379']);
      $TargetsProp = new ReflectionProperty(Waiter::class, 'targets');
      $dupTargets = $TargetsProp->getValue($Dup);
      yield assert(
         assertion: is_array($dupTargets) && count($dupTargets) === 2,
         description: 'duplicate TCP targets are deduplicated'
      );

      // # 4. Invalid wait() parameters (including NAN/INF/-INF) are rejected, while cap < interval clamps cleanly
      $badParams = 0;
      $cases = [
         [-1.0, 0.1, 1.0],
         [1.0, 0.0, 1.0],
         [1.0, 0.1, 0.0],
         [NAN, 0.1, 1.0],
         [INF, 0.1, 1.0],
         [-INF, 0.1, 1.0],
         [1.0, NAN, 1.0],
         [1.0, INF, 1.0],
         [1.0, 0.1, NAN],
         [1.0, 0.1, INF],
      ];
      foreach ($cases as [$timeout, $interval, $cap]) {
         try {
            (new Waiter())->wait($timeout, $interval, $cap);
         }
         catch (InvalidArgumentException) {
            $badParams++;
         }
      }
      $capAttempts = 0;
      $ClampWaiter = new Waiter();
      $ClampWaiter->add(static function () use (&$capAttempts): bool {
         $capAttempts++;
         return $capAttempts >= 2;
      }, 'clamp');
      $clampOk = $ClampWaiter->wait(timeout: 1.0, interval: 0.05, cap: 0.01);

      yield assert(
         assertion: $badParams === count($cases) && $clampOk === true && $capAttempts === 2,
         description: 'negative/zero/NAN/INF wait parameters throw InvalidArgumentException and cap < interval clamps cleanly'
      );

      // # 5. Closure probe retry, sanitize() redaction (URL, embedded ://, scp-style), and repeated wait() reset
      $attempts = 0;
      $ProbeWaiter = new Waiter();
      $ProbeWaiter->add(static function () use (&$attempts): bool {
         $attempts++;
         return $attempts >= 3;
      }, 'custom-ready');
      $probeOk = $ProbeWaiter->wait(timeout: 2.0, interval: 0.02, cap: 0.05);

      $FailProbe = new Waiter();
      $FailProbe->add(static function (): bool {
         throw new RuntimeException('dial postgres://user:secretpass@127.0.0.1:5432 redis://u:topsecret://x@127.0.0.1:6379 failed');
      }, 'label user:labelsecret@127.0.0.1:5432');
      $failOk = $FailProbe->wait(timeout: 0.0, interval: 0.02, cap: 0.05);

      $ScpProbe = new Waiter();
      $ScpProbe->add(static function (): bool {
         throw new RuntimeException(
            "scp user:scppass@127.0.0.1:22 user:pa/ss@host:22 api_key:abc/def+ghi@127.0.0.1:6379 user:pa'ss@host:22 user:pa\"ss@host:22 user:pa`ss@host:22 'user:quotedsecret@host:6379' failed"
         );
      }, 'scp-probe');
      $scpOk = $ScpProbe->wait(timeout: 0.0, interval: 0.02, cap: 0.05);

      $extraCases = [
         'token123@api.internal:6379' => '[redacted]@api.internal:6379',
         'Connect failed to s3cr3t@redis.internal:6379' => 'Connect failed to [redacted]@redis.internal:6379',
         '"s3cr3t@host:6379"' => '"[redacted]@host:6379"',
         'user:secret://token@git.internal:repo' => '[redacted]@git.internal:repo',
         'user:p@ss://word@host:22' => '[redacted]@host:22',
         'key=s3cr3t://foo@host' => '[redacted]@host',
         "'user:my pass@host:path'" => "'[redacted]@host:path'",
         "'redis://user:my pass/x@db.internal:6379'" => "'redis://db.internal:6379'",
         "key='user:my pass@host:6379'" => "[redacted]@host:6379'",
         'key="s3cr3t pass@host:6379"' => '[redacted]@host:6379"',
         "('user:my pass@host:6379')" => "[redacted]@host:6379')",
         "key='redis://u:s3cr3t://foo bar@host:6379'" => "[redacted]@host:6379'",
         "'user:s3cr3t pass'@host:6379" => '[redacted]@host:6379',
         '"s3cr3t pass"@host:6379' => '[redacted]@host:6379',
         '`user:s3cr3t pass`@host:6379' => '[redacted]@host:6379',
         "'user:s3cr3t pass'://foo@host:22" => '[redacted]@host:22',
         '<"user:S3CR3T word@db:5432">' => '[redacted]@db:5432">',
         '<"postgres://user:a://S3CR3T word@db:5432">' => '[redacted]@db:5432">',
         'user:pass@host' => '[redacted]@host',
         'user:pass@host:6379' => '[redacted]@host:6379',
         'user@example.com' => 'user@example.com',
         'Contact user@example.com: see docs' => 'Contact user@example.com: see docs',
         '"auth failed for user@example.com: invalid token"' => '"auth failed for user@example.com: invalid token"',
         "'foo@bar.com and baz:qux'" => "'foo@bar.com and baz:qux'",
      ];
      $extraMatched = true;
      $extraMismatch = '';
      foreach ($extraCases as $raw => $expected) {
         $CaseWaiter = new Waiter();
         $CaseWaiter->add(static function () use ($raw): bool {
            throw new RuntimeException($raw);
         }, 'case');
         $CaseWaiter->wait(timeout: 0.0, interval: 0.02, cap: 0.05);
         $actual = $CaseWaiter->failures['case'] ?? null;
         if ($actual !== $expected) {
            $extraMatched = false;
            $extraMismatch = "raw={$raw} actual=" . ($actual ?? 'null') . " expected={$expected}";
            break;
         }
      }

      $RedosProbe = new Waiter();
      $redosInput = str_repeat('a://', 10000) . ' @';
      $RedosProbe->add(static function () use ($redosInput): bool {
         throw new RuntimeException($redosInput);
      }, 'redos-probe');
      $startedRedos = hrtime(true);
      $redosOk = $RedosProbe->wait(timeout: 0.0, interval: 0.02, cap: 0.05);
      $redosElapsedMs = (hrtime(true) - $startedRedos) / 1_000_000;

      $startedSingle = hrtime(true);
      $SingleQuoteProbe = new Waiter([
         static function (): bool {
            throw new RuntimeException("'unclosed " . str_repeat('x ', 10000) . 'user:S3CR3T@host:22');
         },
      ]);
      $unclosedSingleOk = $SingleQuoteProbe->wait(timeout: 0.0) === false;
      $singleElapsedMs = (hrtime(true) - $startedSingle) / 1_000_000;
      $singleFailure = implode("\n", $SingleQuoteProbe->failures);

      $startedDouble = hrtime(true);
      $DoubleQuoteProbe = new Waiter([
         static function (): bool {
            throw new RuntimeException('"unclosed ' . str_repeat('x ', 10000) . 'user:S3CR3T@host:22');
         },
      ]);
      $unclosedDoubleOk = $DoubleQuoteProbe->wait(timeout: 0.0) === false;
      $doubleElapsedMs = (hrtime(true) - $startedDouble) / 1_000_000;
      $doubleFailure = implode("\n", $DoubleQuoteProbe->failures);

      $shouldPass = false;
      $ResetWaiter = new Waiter();
      $ResetWaiter->add(static function () use (&$shouldPass): bool {
         return $shouldPass;
      }, 'reset-probe');
      $firstWait = $ResetWaiter->wait(timeout: 0.0, interval: 0.02, cap: 0.05);
      $hadFailure = $ResetWaiter->failures !== [] && $ResetWaiter->reason !== '';
      $shouldPass = true;
      $secondWait = $ResetWaiter->wait(timeout: 1.0, interval: 0.02, cap: 0.05);

      yield assert(
         assertion: $probeOk === true
            && $attempts === 3
            && $failOk === false
            && $FailProbe->reason !== ''
            && str_contains($FailProbe->reason, 'label [redacted]@127.0.0.1:5432') === true
            && str_contains($FailProbe->reason, 'secretpass') === false
            && str_contains($FailProbe->reason, 'topsecret') === false
            && str_contains($FailProbe->reason, 'labelsecret') === false
            && $scpOk === false
            && str_contains($ScpProbe->reason, 'scp-probe (') === true
            && str_contains($ScpProbe->reason, 'scppass') === false
            && str_contains($ScpProbe->reason, 'pa/ss') === false
            && str_contains($ScpProbe->reason, 'abc/def+ghi') === false
            && str_contains($ScpProbe->reason, "pa'ss") === false
            && str_contains($ScpProbe->reason, 'pa"ss') === false
            && str_contains($ScpProbe->reason, 'pa`ss') === false
            && str_contains($ScpProbe->reason, 'quotedsecret') === false
            && str_contains($ScpProbe->reason, "'[redacted]@host:6379'") === true
            && $extraMatched === true
            && $redosOk === false
            && $redosElapsedMs < 500.0
            && $unclosedSingleOk === true
            && $singleElapsedMs < 500.0
            && str_starts_with($singleFailure, "'unclosed ") === true
            && str_contains($singleFailure, '[redacted]@host:22') === true
            && str_contains($singleFailure, 'S3CR3T') === false
            && $unclosedDoubleOk === true
            && $doubleElapsedMs < 500.0
            && str_starts_with($doubleFailure, '"unclosed ') === true
            && str_contains($doubleFailure, '[redacted]@host:22') === true
            && str_contains($doubleFailure, 'S3CR3T') === false
            && $firstWait === false
            && $hadFailure === true
            && $secondWait === true
            && $ResetWaiter->failures === []
            && $ResetWaiter->cancelled === false
            && $ResetWaiter->reason === '',
         description: "Closure probes retry, sanitize URL/embedded-scheme/scp/colon-less/quoted credentials in linear time (scheme={$redosElapsedMs}ms single={$singleElapsedMs}ms double={$doubleElapsedMs}ms), preserve redacted label prefix, and reset state on repeated wait()" . ($extraMismatch !== '' ? " ({$extraMismatch})" : '')
      );

      // # 6. Multi-target deadline overrun stops probing once deadline expires and still reports remaining targets
      $probedCount = 0;
      $MultiDeadline = new Waiter();
      for ($i = 1; $i <= 5; $i++) {
         $MultiDeadline->add(static function () use (&$probedCount): bool {
            $probedCount++;
            usleep(60_000);
            return false;
         }, "slow-{$i}");
      }
      $startedMulti = hrtime(true);
      $multiOk = $MultiDeadline->wait(timeout: 0.05, interval: 0.01, cap: 0.01);
      $multiElapsedMs = (hrtime(true) - $startedMulti) / 1_000_000;

      yield assert(
         assertion: $multiOk === false
            && $probedCount === 1
            && $multiElapsedMs < 250.0
            && count($MultiDeadline->failures) === 5
            && isset($MultiDeadline->failures['slow-5']),
         description: "multi-target wait stops probing once deadline expires (probed={$probedCount}, elapsed={$multiElapsedMs}ms, failures=" . count($MultiDeadline->failures) . ')'
      );

      // # 7. Timeout on a fresh closed ephemeral TCP port
      $closedPort = $reservePort();
      if ($closedPort > 0) {
         $ClosedWaiter = new Waiter(["127.0.0.1:{$closedPort}"]);
         $closedOk = $ClosedWaiter->wait(timeout: 0.12, interval: 0.02, cap: 0.05);

         yield assert(
            assertion: $closedOk === false
               && $ClosedWaiter->cancelled === false
               && str_contains($ClosedWaiter->reason, "127.0.0.1:{$closedPort}")
               && isset($ClosedWaiter->failures["127.0.0.1:{$closedPort}"]),
            description: 'timeout against a closed TCP port returns false with failure details'
         );
      }
      else {
         yield (new Assertion(description: 'could not allocate ephemeral IPv4 port for closed-port timeout probe'))->skip();
      }

      // # 8. Delayed IPv4 TCP and Unix domain socket readiness (fresh port)
      $livePort = $reservePort();
      $dir = Temporaries::reserve('waiter');
      $sockPath = "{$dir}/ready.sock";
      if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && $livePort > 0) {
         if (is_dir($dir) === false) {
            mkdir($dir, 0700, true);
         }
         $pid = pcntl_fork();
         if ($pid === 0) {
            usleep(120_000);
            $TCP = @stream_socket_server("tcp://127.0.0.1:{$livePort}", $e1, $s1, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
            $unix = @stream_socket_server("unix://{$sockPath}", $e2, $s2, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
            usleep(400_000);
            if (is_resource($TCP)) {
               fclose($TCP);
            }
            if (is_resource($unix)) {
               fclose($unix);
            }
            exit(0);
         }

         try {
            $LiveWaiter = new Waiter(["127.0.0.1:{$livePort}", "unix://{$sockPath}"]);
            $liveOk = $LiveWaiter->wait(timeout: 3.0, interval: 0.02, cap: 0.1);

            yield assert(
               assertion: $liveOk === true && $LiveWaiter->failures === [],
               description: 'Waiter succeeds once delayed TCP and Unix domain socket listeners start'
            );
         }
         finally {
            if ($pid > 0) {
               pcntl_waitpid($pid, $status);
            }
            @unlink($sockPath);
            @rmdir($dir);
         }
      }
      else {
         yield (new Assertion(description: 'pcntl_fork/pcntl_waitpid or ephemeral IPv4 port unavailable for delayed TCP/Unix probe'))->skip();
      }

      // # 9. Delayed IPv6 loopback readiness (fresh port)
      $ipv6Port = $reservePort('::1');
      if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid') && $ipv6Port > 0) {
         $pid = pcntl_fork();
         if ($pid === 0) {
            usleep(100_000);
            $IPv6 = @stream_socket_server("tcp://[::1]:{$ipv6Port}", $e, $s, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
            usleep(350_000);
            if (is_resource($IPv6)) {
               fclose($IPv6);
            }
            exit(0);
         }

         try {
            $IPv6Waiter = new Waiter(["[::1]:{$ipv6Port}"]);
            $ipv6Ok = $IPv6Waiter->wait(timeout: 3.0, interval: 0.02, cap: 0.1);

            yield assert(
               assertion: $ipv6Ok === true && $IPv6Waiter->failures === [],
               description: 'Waiter succeeds once delayed IPv6 [::1] listener starts'
            );
         }
         finally {
            if ($pid > 0) {
               pcntl_waitpid($pid, $status);
            }
         }
      }
      else {
         yield (new Assertion(description: 'IPv6 loopback [::1] or pcntl_fork unavailable for IPv6 readiness probe'))->skip();
      }

      // # 10. Signal cancellation (100ms chunking, SIGINT/SIGQUIT, final-probe SIGTERM, handler-replacement preservation)
      if (
         function_exists('pcntl_signal')
         && function_exists('pcntl_signal_get_handler')
         && function_exists('pcntl_fork')
         && function_exists('pcntl_waitpid')
         && function_exists('posix_kill')
         && function_exists('posix_getpid')
      ) {
         // @ 10a. SIGTERM fired from a child spawned inside the probe (after Waiter installs its handler) pins 100ms chunking at interval=2.0, cap=2.0
         $prevTerm = pcntl_signal_get_handler(SIGTERM);
         $marker = static function (): void {};
         pcntl_signal(SIGTERM, $marker, false);
         $signallerPid = -1;
         $ChunkWaiter = new Waiter();
         $ChunkWaiter->add(static function () use (&$signallerPid): bool {
            if ($signallerPid === -1) {
               $signallerPid = pcntl_fork();
               if ($signallerPid === 0) {
                  usleep(80_000);
                  @posix_kill(posix_getppid(), SIGTERM);
                  exit(0);
               }
            }
            return false;
         }, 'chunk-probe');
         $startedChunk = hrtime(true);
         $chunkOk = false;
         try {
            $chunkOk = $ChunkWaiter->wait(timeout: 5.0, interval: 2.0, cap: 2.0);
         }
         finally {
            if ($signallerPid > 0) {
               pcntl_waitpid($signallerPid, $chunkStatus);
            }
            $termRestored = pcntl_signal_get_handler(SIGTERM) === $marker;
            pcntl_signal(SIGTERM, $prevTerm, false);
         }
         $chunkElapsedMs = (hrtime(true) - $startedChunk) / 1_000_000;

         yield assert(
            assertion: $chunkOk === false
               && $ChunkWaiter->cancelled === true
               && $termRestored === true
               && $chunkElapsedMs < 500.0,
            description: "SIGTERM cancels wait() via 100ms chunking ({$chunkElapsedMs}ms < 500ms at interval=2.0, cap=2.0) and restores previous handler"
         );

         // @ 10b. SIGINT and SIGQUIT cancel wait() cleanly
         $cancelResults = [];
         foreach ([SIGINT => 'SIGINT', SIGQUIT => 'SIGQUIT'] as $sig => $name) {
            $prev = pcntl_signal_get_handler($sig);
            $SigWaiter = new Waiter();
            $SigWaiter->add(static function () use ($sig): bool {
               @posix_kill(posix_getpid(), $sig);
               return false;
            }, "sig-{$name}");
            try {
               $ok = $SigWaiter->wait(timeout: 5.0, interval: 1.0, cap: 1.0);
               $cancelResults[$name] = $ok === false && $SigWaiter->cancelled === true;
            }
            finally {
               pcntl_signal($sig, $prev, false);
            }
         }

         yield assert(
            assertion: ($cancelResults['SIGINT'] ?? false) === true && ($cancelResults['SIGQUIT'] ?? false) === true,
            description: 'SIGINT and SIGQUIT cancel Waiter::wait() cleanly'
         );

         // @ 10c. Final-probe SIGTERM queued during the last succeeding probe still cancels wait()
         $prevFinal = pcntl_signal_get_handler(SIGTERM);
         $FinalWaiter = new Waiter();
         $FinalWaiter->add(static function (): bool {
            @posix_kill(posix_getpid(), SIGTERM);
            return true;
         }, 'final-probe');
         try {
            $finalOk = $FinalWaiter->wait(timeout: 5.0, interval: 0.05, cap: 0.05);
            $finalCancelled = $FinalWaiter->cancelled;
         }
         finally {
            pcntl_signal(SIGTERM, $prevFinal, false);
         }

         yield assert(
            assertion: $finalOk === false && $finalCancelled === true,
            description: 'SIGTERM queued during the final succeeding probe cancels wait() instead of returning true'
         );

         // @ 10d. Waiter preserves a signal handler replaced by a probe during wait()
         $prevReplace = pcntl_signal_get_handler(SIGTERM);
         $replacement = static function (): void {};
         $ReplaceWaiter = new Waiter();
         $ReplaceWaiter->add(static function () use ($replacement): bool {
            pcntl_signal(SIGTERM, $replacement, false);
            return true;
         }, 'replace-handler');
         try {
            $replaceOk = $ReplaceWaiter->wait(timeout: 1.0, interval: 0.05, cap: 0.05);
            $keptReplacement = pcntl_signal_get_handler(SIGTERM) === $replacement;
         }
         finally {
            pcntl_signal(SIGTERM, $prevReplace, false);
         }

         yield assert(
            assertion: $replaceOk === true && $keptReplacement === true,
            description: 'Waiter preserves a signal handler replaced during wait() instead of clobbering it on restore'
         );
      }
      else {
         yield (new Assertion(description: 'pcntl/posix signal functions unavailable for cancellation probes'))->skip();
      }
   }
);
