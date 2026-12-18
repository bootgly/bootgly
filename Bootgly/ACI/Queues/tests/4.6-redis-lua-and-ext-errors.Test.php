<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use function escapeshellarg;
use function extension_loaded;
use function fclose;
use function fgets;
use function function_exists;
use function is_array;
use function is_executable;
use function json_decode;
use function proc_close;
use function proc_open;
use function redis_lua_raw;
use function redis_lua_run_suite;
use function shell_exec;
use function str_starts_with;
use function substr;
use function trim;
use Generator;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


require_once __DIR__ . '/redis-lua.php';


return new Test(
   description: 'Queues(Redis): real-Lua EVAL execution across ext-redis and native RESP (claim tokens, FIFO, stale theft, legacy upgrade, quarantine safety, pconnect DB isolation, errors)',
   skip: DIRECTORY_SEPARATOR === '\\'
      || function_exists('proc_open') === false
      || is_executable('/usr/bin/lua') === false,
   test: new Assertions(Case: function (): Generator {
      $helper = __DIR__ . '/redis-lua.php';

      // ! Spawn the stateful RESP stub backed by a real `/usr/bin/lua` coprocess (no posix_kill or pcntl_fork)
      $descriptors = [
         0 => ['pipe', 'r'],
         1 => ['pipe', 'w'],
         2 => ['pipe', 'w'],
      ];
      $ServerProc = proc_open(
         [PHP_BINARY, '-r', 'require $_SERVER["argv"][1];', $helper, '--server'],
         $descriptors,
         $serverPipes
      );
      $portLine = $ServerProc !== false ? fgets($serverPipes[1]) : false;
      $port = ($portLine !== false && str_starts_with($portLine, 'PORT='))
         ? (int) trim(substr($portLine, 5))
         : 0;

      yield new Assertion(description: 'Lua-backed Redis stub server starts cleanly without posix_kill')
         ->expect($ServerProc !== false && $port > 0, Op::Identical, true)
         ->assert();

      if ($ServerProc === false || $port <= 0) {
         if ($ServerProc !== false) {
            @fclose($serverPipes[0]);
            @fclose($serverPipes[1]);
            @fclose($serverPipes[2]);
            proc_close($ServerProc);
         }

         return;
      }

      try {
         // # Build the list of transport lanes to run against the live Lua-executing stub
         $lanes = [];
         $inProcessLabel = extension_loaded('redis') === true ? 'ext_redis' : 'native_resp';
         $lanes[] = redis_lua_run_suite($port, $inProcessLabel);

         // ! When ext-redis is loaded in-process, ALSO drive the native RESP lane via PHP_INI_SCAN_DIR=
         if (extension_loaded('redis') === true && function_exists('shell_exec') === true) {
            $probe = @shell_exec(
               'PHP_INI_SCAN_DIR= ' . escapeshellarg(PHP_BINARY)
                  . ' -r ' . escapeshellarg('echo extension_loaded("redis") ? "1" : "0";') . ' 2>/dev/null'
            );
            if (trim((string) $probe) === '0') {
               $output = @shell_exec(
                  'unset BOOTGLY_STORAGE_DIR; PHP_INI_SCAN_DIR= ' . escapeshellarg(PHP_BINARY)
                     . ' -r ' . escapeshellarg('require $_SERVER["argv"][1];')
                     . ' ' . escapeshellarg($helper)
                     . ' --client ' . escapeshellarg((string) $port) . ' native_resp 2>/dev/null'
               );
               $nativeObserved = json_decode(trim((string) $output), true);

               yield new Assertion(description: 'Native RESP child lane runs without ext-redis and emits a valid report')
                  ->expect(
                     is_array($nativeObserved) === true && ($nativeObserved['extRedis'] ?? true) === false,
                     Op::Identical,
                     true
                  )
                  ->assert();

               if (is_array($nativeObserved) === true) {
                  $lanes[] = $nativeObserved;
               }
            }
         }

         // @@ Assert every scenario on every executed lane (both ext-redis and native RESP when available)
         foreach ($lanes as $report) {
            $lane = (string) ($report['lane'] ?? 'unknown');

            yield new Assertion(description: "[{$lane}] Project namespace isolation and <seq>:<id> claim-token keying in reserved+payloads")
               ->expect($report['isolation'] ?? null, Op::Identical, [
                  'bCountBefore' => 0,
                  'bReserveBefore' => null,
                  'claimedA' => true,
                  'claimedB' => true,
                  'reservedKeyedByToken' => true,
                  'payloadKeyedBySameToken' => true,
               ])
               ->assert();

            yield new Assertion(description: "[{$lane}] Atomic complete/release/bury/recover return accurate bools without mutating missed releases or duplicating failed")
               ->expect($report['lifecycle'] ?? null, Op::Identical, [
                  'completeOnce' => true,
                  'completeTwice' => false,
                  'releaseUnclaimed' => false,
                  'buryUnclaimed' => false,
                  'failedLenA' => 0,
                  'releaseOnce' => true,
                  'attemptsAfterRelease' => 1,
                  'releaseTwice' => false,
                  'attemptsAfterMissed' => 1,
                  'earlyReserve' => null,
                  'reclaimedB' => true,
                  'recoveredCount' => 1,
                  'afterRecover' => true,
                  'buriedOnce' => true,
                  'buriedTwice' => false,
                  'failedLenB' => 1,
                  'payloadLenAfterBury' => 0,
               ])
               ->assert();

            yield new Assertion(description: "[{$lane}] Stale worker cannot complete, release, or bury a job reclaimed by another worker")
               ->expect($report['staleTheft'] ?? null, Op::Identical, [
                  'recovered' => 3,
                  'staleComplete' => false,
                  'staleRelease' => false,
                  'staleBury' => false,
                  'staleReleaseAfterComplete' => false,
                  'staleBuryAfterComplete' => false,
                  'staleAttemptsUnchanged' => 0,
                  'failedEmpty' => 0,
                  'allThreeStillReserved' => 3,
                  'liveAllCompleted' => true,
                  'payloadsCleaned' => 0,
               ])
               ->assert();

            yield new Assertion(description: "[{$lane}] 1,000 same-second jobs dequeue in strict FIFO order through real Lua scripts")
               ->expect($report['fifo'] ?? null, Op::Identical, [
                  'count' => 1000,
                  'order' => true,
                  'remaining' => 0,
                  'payloadsLeft' => 0,
               ])
               ->assert();

            yield new Assertion(description: "[{$lane}] Legacy raw serialized jobs in ready and reserved upgrade atomically without quarantine")
               ->expect($report['legacy'] ?? null, Op::Identical, [
                  'readyClaimed' => true,
                  'readyMigratedToToken' => true,
                  'readyCompleted' => true,
                  'reservedRecovered' => 1,
                  'reservedClaimed' => true,
                  'reservedCompleted' => true,
                  'failedEmpty' => 0,
               ])
               ->assert();

            yield new Assertion(description: "[{$lane}] Corrupt payloads quarantine atomically without cycling or leaking raw secrets in exception messages")
               ->expect($report['quarantine'] ?? null, Op::Identical, [
                  'prefixedErrShown' => true,
                  'unprefixedUsesSha256' => true,
                  'unprefixedNoSecretLeak' => true,
                  'cycled' => 0,
                  'failedLen' => 3,
                  'claimedGood' => true,
               ])
               ->assert();

            $expectedDispatched = ($report['extRedis'] ?? false) === true ? 3 : 2;
            yield new Assertion(description: "[{$lane}] Server errors, connect/auth/select failures, and transport drops throw RuntimeException without emitting Dispatch")
               ->expect($report['errors'] ?? null, Op::Identical, [
                  'serverErrors' => [
                     'err-generic' => true,
                     'err-oom' => true,
                     'err-readonly' => true,
                     'err-noperm' => true,
                  ],
                  'healthyAfterErrors' => true,
                  'dropThrew' => true,
                  'healthyAfterDrop' => true,
                  'nilThrew' => true,
                  'healthyAfterNil' => true,
                  'dispatchedCount' => $expectedDispatched,
                  'expectedDispatched' => $expectedDispatched,
                  'connectThrew' => true,
                  'authThrew' => true,
                  'selectThrew' => true,
               ])
               ->assert();

            yield new Assertion(description: "[{$lane}] Persistent connection DB 1 followed by DB 0 isolates both databases without cross-DB bleeding")
               ->expect($report['persistentDb'] ?? null, Op::Identical, [
                  'db0Count' => 1,
                  'db1Count' => 1,
                  'resDb0Matches' => true,
                  'resDb1Matches' => true,
                  'db0Drained' => true,
                  'db1Drained' => true,
               ])
               ->assert();
         }
      }
      finally {
         // ! Clean shutdown via QUIT (and stdin EOF fallback) — zero posix_kill
         redis_lua_raw($port, ['QUIT']);
         @fclose($serverPipes[0]);
         @fclose($serverPipes[1]);
         @fclose($serverPipes[2]);
         proc_close($ServerProc);
      }
   }),
);
