<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


use const PHP_BINARY;
use const POSIX_RLIMIT_INFINITY;
use const POSIX_RLIMIT_NOFILE;
use function assert;
use function count;
use function dirname;
use function fclose;
use function fopen;
use function function_exists;
use function is_array;
use function is_dir;
use function is_int;
use function json_decode;
use function json_encode;
use function max;
use function posix_getrlimit;
use function posix_setrlimit;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function scandir;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function trim;
use function usleep;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\CLI\MCP\Client;


/**
 * Regression pins for stdio MCP client guarantees (API `I-30` stdio set):
 * - `s1`: server requests in the stateless era are skipped, reported, and never answered.
 * - `s8`/`s8b`: throwing `Sink` and `Reporter` callbacks are swallowed cleanly.
 * - `s22`: `send()` detects an already-exited child before reading buffered stdout.
 * - `s29`: a non-EINTR `stream_select()` failure discards the child immediately (`pid === 0`).
 * - `s11`: `$peer` digest uses a per-process random key (differs across processes).
 * - `s24`: `BOOTGLY_L_*` variables are stripped from the launcher's environment.
 */
return new Test(
   description: 'CLI\MCP\Client: stateless server requests, callback guards, exit check, discard on wait failure, random peer key, and launcher env strip',
   test: function () {
      $root = dirname(__DIR__, 5);

      // @ s1: server request in stateless era is skipped, reported, and NOT answered
      $statelessPing = <<<'PHP'
         $answered = [];
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDOUT, '{"jsonrpc":"2.0","id":"srv-stateless","method":"ping"}' . "\n");
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'ok']]]]) . "\n");
         fflush(STDOUT);
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (is_array($m) && isset($m['method']) === false && isset($m['id'])) {
               $answered[] = $m['id'];
            }
            else if (is_array($m) && isset($m['id'])) {
               fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['resultType' => 'complete', 'answered' => $answered]]) . "\n");
               fflush(STDOUT);
            }
         }
         PHP;
      $reports = [];
      $Stateless = new Client([PHP_BINARY, '-r', $statelessPing], timeout: 5, Reporter: static function (Failure $Failure) use (&$reports): void {
         $reports[] = $Failure->getMessage();
      });
      $first = json_decode((string) $Stateless->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"tools/call"}', id: 1, revision: '2026-07-28'))->message, associative: true);
      $second = json_decode((string) $Stateless->send(new Exchange('{"jsonrpc":"2.0","id":2,"method":"tools/call"}', id: 2, revision: '2026-07-28'))->message, associative: true);
      $Stateless->close();
      yield assert(
         assertion: ($first['result']['content'][0]['text'] ?? null) === 'ok'
            && ($second['result']['answered'] ?? null) === []
            && count($reports) === 1
            && str_contains($reports[0], 'stateless era'),
         description: 's1: server request in stateless era is skipped, reported, and never answered ('
            . json_encode([$first, $second, $reports]) . ')'
      );

      // @ s8 & s8b: throwing Sink and throwing Reporter are both swallowed
      $noisy = <<<'PHP'
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDERR, "stderr-boom\n");
         fflush(STDERR);
         fwrite(STDOUT, "not-json\n");
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ok' => true]]) . "\n");
         fflush(STDOUT);
         PHP;
      $sinkCalls = 0;
      $reportCalls = 0;
      $Throwing = new Client(
         [PHP_BINARY, '-r', $noisy],
         timeout: 5,
         Sink: static function () use (&$sinkCalls): void {
            $sinkCalls++;
            throw new RuntimeException('sink-boom');
         },
         Reporter: static function () use (&$reportCalls): void {
            $reportCalls++;
            throw new RuntimeException('reporter-boom');
         }
      );
      $reply = null;
      $thrown = null;
      try {
         $reply = json_decode((string) $Throwing->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'))->message, associative: true);
      }
      catch (Throwable $Throwable) {
         $thrown = $Throwable;
      }
      $Throwing->close();
      yield assert(
         assertion: $thrown === null
            && ($reply['result']['ok'] ?? null) === true
            && $sinkCalls >= 1
            && $reportCalls === 1,
         description: 's8/s8b: throwing Sink and Reporter are swallowed and the call still answers ('
            . json_encode([$thrown?->getMessage(), $reply, $sinkCalls, $reportCalls]) . ')'
      );

      // @ s22: send() rejects an already-exited child even when a response for the next id sits buffered in stdout
      $eager = <<<'PHP'
         fgets(STDIN);
         fwrite(STDOUT, '{"jsonrpc":"2.0","id":1,"result":{"n":1}}' . "\n" . '{"jsonrpc":"2.0","id":2,"result":{"n":2}}' . "\n");
         fflush(STDOUT);
         exit(0);
         PHP;
      $Exited = new Client([PHP_BINARY, '-r', $eager], timeout: 5);
      $r1 = json_decode((string) $Exited->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"one"}', id: 1, revision: '2025-11-25'))->message, associative: true);
      $process = (new ReflectionProperty(Client::class, 'process'))->getValue($Exited);
      for ($waits = 0; $process !== null && proc_get_status($process)['running'] && $waits < 5_000; $waits++) {
         usleep(1_000);
      }
      $r2 = null;
      $exitErr = null;
      try {
         $r2 = $Exited->send(new Exchange('{"jsonrpc":"2.0","id":2,"method":"two"}', id: 2, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $exitErr = $Throwable;
      }
      $exitedPid = $Exited->pid;
      $Exited->close();
      yield assert(
         assertion: ($r1['result']['n'] ?? null) === 1
            && $r2 === null
            && $exitErr instanceof Failure
            && $exitErr->kind === Kinds::Transport
            && str_contains($exitErr->getMessage(), 'exited')
            && $exitedPid === 0,
         description: 's22: send() detects an already-exited child before reading buffered stdout ('
            . json_encode([$r1, $r2?->message, $exitErr?->getMessage(), $exitedPid]) . ')'
      );

      // @ s29: non-EINTR stream_select() failure discards the child immediately (before close())
      $limits = function_exists('posix_setrlimit') ? posix_getrlimit() : false;
      $hard = is_array($limits) ? ($limits['hard openfiles'] ?? null) : null;
      $fdCount = is_dir('/proc/self/fd') ? count((array) scandir('/proc/self/fd')) : 0;
      $crowd = max(1200, $fdCount + 1100);
      if (is_dir('/proc/self/fd') && is_array($limits) && is_int($limits['soft openfiles'] ?? null) && ($hard === 'unlimited' || (is_int($hard) && $hard >= $crowd))) {
         $hard = is_int($hard) ? $hard : POSIX_RLIMIT_INFINITY;
         $pidAfterFail = -1;
         $genAfterFail = 0;
         $selectErr = null;
         $Files = [];
         if (posix_setrlimit(POSIX_RLIMIT_NOFILE, $crowd, $hard)) {
            try {
               for ($index = 0; $index < 1060; $index++) {
                  $Files[] = fopen(__FILE__, 'r');
               }
               $Crowded = new Client([PHP_BINARY, '-r', 'while (fgets(STDIN) !== false) {}'], timeout: 5);
               try {
                  $Crowded->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
               }
               catch (Throwable $Throwable) {
                  $selectErr = $Throwable;
               }
               $pidAfterFail = $Crowded->pid;
               $genAfterFail = $Crowded->generation;
               $Crowded->close();
            }
            finally {
               foreach ($Files as $File) {
                  if ($File !== false) {
                     fclose($File);
                  }
               }
               posix_setrlimit(POSIX_RLIMIT_NOFILE, $limits['soft openfiles'], $hard);
            }
         }
         yield assert(
            assertion: $selectErr instanceof Failure
               && $selectErr->kind === Kinds::Transport
               && str_contains($selectErr->getMessage(), 'could not wait')
               && $pidAfterFail === 0
               && $genAfterFail >= 1,
            description: 's29: non-EINTR stream_select() failure discards the child immediately ('
               . json_encode([$pidAfterFail, $genAfterFail, $selectErr?->getMessage()]) . ')'
         );
      }
      else {
         yield (new Assertion(
            description: 's29: non-EINTR stream_select() discard check skipped (requires /proc/self/fd and openfiles >= 1200)'
         ))->skip();
      }

      // @ s11: peer digest is keyed per process with a random key
      $SameA = new Client([PHP_BINARY, '-v']);
      $SameB = new Client([PHP_BINARY, '-v']);
      $probePeer = <<<'PHP'
         [, $root] = $_SERVER['argv'];
         spl_autoload_register(static function (string $class) use ($root): void {
            $file = $root . '/' . str_replace('\\', '/', $class) . '.php';
            if (is_file($file)) {
               require $file;
            }
         });
         echo (new Bootgly\CLI\MCP\Client([PHP_BINARY, '-v']))->peer;
         PHP;
      $spawnPeer = static function () use ($probePeer, $root): string {
         $Pipes = [];
         $proc = proc_open([PHP_BINARY, '-r', $probePeer, $root], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $Pipes);
         if ($proc === false) {
            return '';
         }
         $out = trim((string) stream_get_contents($Pipes[1]));
         fclose($Pipes[0]);
         fclose($Pipes[1]);
         fclose($Pipes[2]);
         proc_close($proc);

         return $out;
      };
      $peer1 = $spawnPeer();
      $peer2 = $spawnPeer();
      yield assert(
         assertion: $SameA->peer === $SameB->peer
            && str_starts_with($SameA->peer, 'stdio:')
            && str_starts_with($peer1, 'stdio:')
            && str_starts_with($peer2, 'stdio:')
            && $peer1 !== $peer2
            && $peer1 !== $SameA->peer,
         description: 's11: peer digest matches within a process and differs across processes ('
            . json_encode([$SameA->peer === $SameB->peer, $peer1 !== $peer2, $peer1 !== $SameA->peer]) . ')'
      );

      // @ s24: BOOTGLY_L_* variables are stripped from the launcher's environment
      $child = __DIR__ . '/child.php';
      $launcherCheck = <<<'PHP'
         [, $root, $child] = $_SERVER['argv'];
         spl_autoload_register(static function (string $class) use ($root): void {
            $file = $root . '/' . str_replace('\\', '/', $class) . '.php';
            if (is_file($file)) {
               require $file;
            }
         });
         $Transport = new Bootgly\CLI\MCP\Client(
            [PHP_BINARY, $child, 'legacy'],
            environment: ['BOOTGLY_L_INJECT' => 'leaked', 'APP_KEEP' => 'ok'],
            timeout: 10
         );
         $Client = new Bootgly\API\RPC\MCP_Client($Transport, 'App', '1');
         $stripped = $Client->call('env', ['name' => 'BOOTGLY_L_INJECT'])['content'][0]['text'] ?? null;
         $kept = $Client->call('env', ['name' => 'APP_KEEP'])['content'][0]['text'] ?? null;
         $Client->close();
         echo json_encode(['stripped' => $stripped, 'kept' => $kept]);
         PHP;
      $Pipes = [];
      $proc = proc_open(
         [PHP_BINARY, '-d', "open_basedir={$root}", '-r', $launcherCheck, $root, $child],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $Pipes
      );
      $launcherOut = '';
      if ($proc !== false) {
         $launcherOut = trim((string) stream_get_contents($Pipes[1]));
         fclose($Pipes[0]);
         fclose($Pipes[1]);
         fclose($Pipes[2]);
         proc_close($proc);
      }
      $launcherEnv = json_decode($launcherOut, associative: true);
      yield assert(
         assertion: ($launcherEnv['stripped'] ?? null) === '(unset)'
            && ($launcherEnv['kept'] ?? null) === 'ok',
         description: 's24: launcher strips BOOTGLY_L_* variables while keeping application environment ('
            . json_encode([$launcherEnv, $launcherOut]) . ')'
      );
   }
);
