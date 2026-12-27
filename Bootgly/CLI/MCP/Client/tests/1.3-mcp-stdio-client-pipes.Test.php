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
use function assert;
use function count;
use function ctype_digit;
use function explode;
use function file_exists;
use function file_get_contents;
use function glob;
use function hrtime;
use function intdiv;
use function json_decode;
use function json_encode;
use function max;
use function rmdir;
use function sort;
use function str_contains;
use function str_repeat;
use function strlen;
use function touch;
use function trim;
use function unlink;
use function usleep;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\CLI\MCP\Client;


/**
 * The pipes never stall: a child that writes 1 MiB to stderr before it reads
 * stdin gets a request over 64 KiB all the same (stdin is written without
 * blocking, stderr drained apart, to the `Sink`). Lines that are not the
 * answer are handled: a progress notification skipped, a server `ping`
 * answered `{}`, any other server request Method not found. A line past the
 * bound fails its request; the next one is read cleanly. A request failed that
 * way before all of it was written never runs — the line read already, still
 * in the pipe, or come while the request was being written —, yet a server that
 * never stops writing does not hold one back.
 */
return new Test(
   description: 'CLI\MCP\Client: stderr drained apart, stdin unblocked, server requests answered, line bound',
   test: function () {
      // !
      $child = __DIR__ . '/child.php';

      // @ The flood: 1 MiB of stderr before stdin is read, a 100 KiB request
      $drained = 0;
      $Transport = new Client([PHP_BINARY, $child, 'flood'], timeout: 20, Sink: static function (string $chunk) use (&$drained): void {
         $drained += strlen($chunk);
      });
      $data = str_repeat('d', 102_400);
      $Reply = $Transport->send(new Exchange(
         message: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'size', 'arguments' => ['data' => $data]]]),
         id: 1,
         revision: '2025-11-25'
      ));
      $answer = json_decode((string) $Reply->message, true);
      // ! The answer may overtake the end of stderr: `close()` drains the rest
      $Transport->close();
      yield assert(
         assertion: ($answer['result']['content'][0]['text'] ?? null) === '102400' && $drained === 1_048_576,
         description: "a 100 KiB request reaches a child flooding stderr; the Sink gets all of it (drained {$drained})"
      );
      // @ The flood without a Sink: dropped, never stalling
      $Transport = new Client([PHP_BINARY, $child, 'flood'], timeout: 20);
      $Reply = $Transport->send(new Exchange(
         message: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'size', 'arguments' => ['data' => $data]]]),
         id: 1,
         revision: '2025-11-25'
      ));
      yield assert(
         assertion: (json_decode((string) $Reply->message, true)['result']['content'][0]['text'] ?? null) === '102400',
         description: 'without a Sink, stderr is read and dropped'
      );
      $Transport->close();

      // @ Last words: what a child writes to stderr as it exits reaches the Sink (20 times over)
      $heard = 0;
      for ($round = 0; $round < 20; $round++) {
         $words = '';
         $Transport = new Client([PHP_BINARY, $child, 'legacy,farewell'], timeout: 20, Sink: static function (string $chunk) use (&$words): void {
            $words .= $chunk;
         });
         $Transport->send(new Exchange(
            message: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']),
            id: null,
            revision: '2025-11-25'
         ));
         $Transport->close();
         $heard += str_contains($words, 'farewell') ? 1 : 0;
      }
      yield assert(
         assertion: $heard === 20,
         description: "what a child writes to stderr as it exits reaches the Sink ({$heard}/20)"
      );

      // @ A Sink that stops the transport on the last words: the release ends there, quietly
      $words = '';
      $Thrown = null;
      $Closing = null;
      $Closing = new Client(['/bin/sh', '-c', 'read line; echo lastwords >&2'], timeout: 20, Sink: static function (string $chunk) use (&$words, &$Closing): void {
         $words .= $chunk;
         $Closing?->close();
      });
      try {
         $Closing->send(new Exchange(
            message: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']),
            id: null,
            revision: '2025-11-25'
         ));
         // @@ The release comes with the exit: `prepare()` leaves a child that still runs alone
         for ($waits = 0; $Closing->pid !== 0 && $waits < 10_000; $waits++) {
            $Closing->prepare();
            usleep(1_000);
         }
      }
      catch (Throwable $Throwable) {
         $Thrown = $Throwable;
      }
      yield assert(
         assertion: $Thrown === null && str_contains($words, 'lastwords') && $Closing->pid === 0,
         description: 'a Sink that closes the transport on the last words ends the release quietly ('
            . ($Thrown === null ? 'no throwable' : $Thrown::class . ': ' . $Thrown->getMessage()) . ')'
      );

      // @ Server requests in the session era
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10);
      $Client = new MCP_Client($Transport, 'App', '1');
      $result = $Client->call('ping-first');
      $answers = json_decode($result['content'][0]['text'] ?? '[]', true);
      yield assert(
         assertion: $answers === [
            ['jsonrpc' => '2.0', 'id' => 'srv-1', 'result' => []],
            ['jsonrpc' => '2.0', 'id' => 'srv-2', 'error' => ['code' => -32601, 'message' => 'Method not found']]
         ],
         description: 'a server ping is answered {} and another server request Method not found (got ' . json_encode($answers) . ')'
      );
      $result = $Client->call('echo', ['b' => 2]);
      yield assert(
         assertion: ($result['content'][0]['text'] ?? null) === '{"b":2}',
         description: 'the progress notification before each answer is skipped'
      );
      $Client->close();

      // @ A line past the bound
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 4096);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Failure = null;
      try {
         $Client->call('echo', ['big' => str_repeat('x', 10_000)]);
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      $result = $Client->call('echo', ['small' => 1]);
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol
            && ($result['content'][0]['text'] ?? null) === '{"small":1}',
         description: 'an answer line past the bound fails its request; the next is read cleanly'
      );
      $Client->close();

      // @ A whole line past the bound in one read: the answer (~3 KB) leaves the child in one write
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 1024);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Failure = null;
      try {
         $Client->call('echo', ['big' => str_repeat('x', 3_000)]);
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      $result = $Client->call('echo', ['small' => 1]);
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol
            && ($result['content'][0]['text'] ?? null) === '{"small":1}',
         description: 'a whole answer line past the bound, read at once, fails its request; the next is read cleanly'
      );
      $Client->close();

      // @ A line past the bound that never ends: the request fails at once, never at the deadline
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 1024);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Failure = null;
      $started = hrtime(true);
      try {
         $Client->call('endless', []);
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      $elapsed = (hrtime(true) - $started) / 1e9;
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $elapsed < 5,
         description: 'a partial answer line past the bound fails its request before the deadline'
      );
      $Client->close();

      // @ Lines at the bound, ended by `\n` or `\r\n`, are read; past it, the rest of the line is skipped unreported
      $reports = [];
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 1024, Reporter: static function (Failure $Failure) use (&$reports): void {
         $reports[] = $Failure->getMessage();
      });
      $Client = new MCP_Client($Transport, 'App', '1');
      $LF = $Client->call('exact', ['bytes' => 1024]);
      $CRLF = $Client->call('exact', ['bytes' => 1024, 'crlf' => true]);
      $Failure = null;
      try {
         // (past one read of 64 KiB: the bound trips on the partial line, the rest is skipped)
         $Client->call('exact', ['bytes' => 70_000]);
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      $result = $Client->call('echo', ['small' => 1]);
      yield assert(
         assertion: strlen($LF['content'][0]['text'] ?? '') > 900 && strlen($CRLF['content'][0]['text'] ?? '') > 900
            && $Failure instanceof Failure && $Failure->kind === Kinds::Protocol
            && ($result['content'][0]['text'] ?? null) === '{"small":1}' && $reports === [],
         description: 'a line of exactly the bound is read, with `\n` or `\r\n`; the rest of a line past it is skipped unreported (reports: ' . json_encode($reports) . ')'
      );
      $Client->close();

      // @ A refused line still buffered fails the next request before it is written: the server never runs it
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 1024);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Failures = [];
      foreach (['twice', 'echo'] as $name) {
         try {
            $Client->call($name, ['bytes' => 1500]);
         }
         catch (Failure $Failure) {
            $Failures[] = $Failure->kind;
         }
      }
      $result = $Client->call('calls');
      yield assert(
         assertion: $Failures === [Kinds::Protocol, Kinds::Protocol]
            && ($result['content'][0]['text'] ?? null) === '["twice","calls"]',
         description: 'a request failed before it was written never reaches the server (it got ' . ($result['content'][0]['text'] ?? '?') . ')'
      );
      $Client->close();

      // @ The same with a server ping first: its answer, queued before the cut request, still goes out
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 1024);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Failures = [];
      foreach (['twice', 'echo'] as $name) {
         try {
            $Client->call($name, ['bytes' => 1500, 'ping' => true]);
         }
         catch (Failure $Failure) {
            $Failures[] = $Failure->kind;
         }
      }
      $calls = $Client->call('calls');
      $answered = $Client->call('answered');
      yield assert(
         assertion: $Failures === [Kinds::Protocol, Kinds::Protocol]
            && ($calls['content'][0]['text'] ?? null) === '["twice","calls"]'
            && ($answered['content'][0]['text'] ?? null) === '["srv-9"]',
         description: 'the cut request is the only one withheld: the ping answer queued before it reaches the server (calls '
            . ($calls['content'][0]['text'] ?? '?') . ', answered ' . ($answered['content'][0]['text'] ?? '?') . ')'
      );
      $Client->close();

      // ! The files a server leaves in its directory, waited for until there are `$count`; then removed with it
      $wait = static function (string $pattern, int $count = 1): array {
         $deadline = hrtime(true) + 10_000_000_000;
         // @@
         while (count($files = glob($pattern) ?: []) < $count && hrtime(true) < $deadline) {
            usleep(1_000);
         }

         return $files;
      };
      $clear = static function (string $directory): void {
         foreach (glob("{$directory}/*") ?: [] as $file) {
            unlink($file);
         }
         rmdir($directory);
      };

      // @ The same with the refused line still in the pipe, not read yet: a short request behind it is one
      //   write away from the server, and is withheld all the same
      $directory = Temporaries::reserve('mcp-client-waiting');
      $Transport = new Client([PHP_BINARY, $child, 'legacy', $directory], timeout: 10, line: 1024);
      $Client = new MCP_Client($Transport, 'App', '1');
      $Client->call('echo');
      $pid = $Transport->pid;
      $Transport->send(new Exchange(
         message: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/blurt', 'params' => ['bytes' => 5_000]]),
         id: null,
         revision: '2025-11-25'
      ));
      $written = count($wait("{$directory}/written"));
      $Failure = null;
      try {
         $Client->call('size', ['data' => 'short']);
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      $calls = $Client->call('calls')['content'][0]['text'] ?? null;
      yield assert(
         assertion: $written === 1 && $Failure instanceof Failure && $Failure->kind === Kinds::Protocol
            && $calls === '["echo","calls"]' && $Transport->pid === $pid,
         description: 'a short request behind a refused line that waits in the pipe never reaches the server ('
            . json_encode(['written' => $written, 'calls' => $calls, 'failure' => $Failure?->getMessage()]) . ')'
      );
      $Client->close();
      $clear($directory);

      // @ That wait is bounded: a server that never stops writing does not hold a request back (the Reporter
      //   takes its time on every line, so the server has filled the pipe again whenever the client looks)
      $Transport = new Client(
         [PHP_BINARY, $child, 'legacy'],
         timeout: 10,
         line: 1024,
         Reporter: static function (): void {
            usleep(1_000);
         }
      );
      $Client = new MCP_Client($Transport, 'App', '1');
      $Client->call('echo');
      $Transport->send(new Exchange(
         message: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/chatter', 'params' => ['bytes' => 1_000]]),
         id: null,
         revision: '2025-11-25'
      ));
      $Failure = null;
      $result = null;
      try {
         $result = $Client->call('echo', ['heard' => true]);
      }
      catch (Throwable $Throwable) {
         $Failure = $Throwable;
      }
      yield assert(
         assertion: ($result['content'][0]['text'] ?? null) === '{"heard":true}',
         description: 'a request reaches a server that writes without a pause ('
            . ($Failure === null ? 'answered' : $Failure->getMessage()) . ')'
      );
      $Client->close();

      // @@ A request partly written when a line past the bound arrives: the process is replaced, so it never
      //    runs — nor in a server that outlives that process (a wrapper's child, as `npx` starts one) and reads
      //    what it got up to the end of its stdin. The Sink holds the client between two writes until the line
      //    is out: with 300 KB the pipe is full by then, with 10 KB only the end of the message is left to write
      foreach ([300_000, 10_000] as $bytes) {
         $directory = Temporaries::reserve('mcp-client-cut');
         $Transport = new Client(
            ['/bin/sh', '-c', '"$@"; :', 'sh', PHP_BINARY, $child, 'legacy,ledger', $directory],
            timeout: 10,
            line: 1024,
            Sink: static function () use ($wait, $directory): void {
               $wait("{$directory}/written");
            }
         );
         $Client = new MCP_Client($Transport, 'App', '1');
         $Client->call('echo');
         $pid = $Transport->pid;
         $Transport->send(new Exchange(
            message: json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/stall', 'params' => ['bytes' => 5_000]]),
            id: null,
            revision: '2025-11-25'
         ));
         $wait("{$directory}/stalled");
         $Failure = null;
         try {
            $Client->call('size', ['data' => str_repeat('d', $bytes)]);
         }
         catch (Throwable $Throwable) {
            $Failure = $Throwable;
         }
         $calls = $Client->call('calls')['content'][0]['text'] ?? null;
         $replaced = $Transport->pid !== $pid;
         $Client->close();
         // ! What each server ran, told as it ends: as many as were started
         $ran = [];
         foreach ($wait("{$directory}/*.calls", $Transport->generation) as $file) {
            $ran[] = file_get_contents($file);
         }
         sort($ran);
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol
               && $replaced && $calls === '["calls"]' && $ran === ['["calls"]', '["echo"]'],
            description: "a request of {$bytes} bytes partly written is never run: a new process answers next ("
               . json_encode(['replaced' => $replaced, 'calls' => $calls, 'ran' => $ran, 'failure' => $Failure?->getMessage()]) . ')'
         );
         $clear($directory);
      }

      // @ A last `\r` waits for its `\n`: a line of the bound split there is read whole
      $Transport = new Client([PHP_BINARY, $child, 'legacy'], timeout: 10, line: 1024);
      $Client = new MCP_Client($Transport, 'App', '1');
      $result = $Client->call('exact', ['bytes' => 1024, 'crlf' => true, 'split' => true]);
      yield assert(
         assertion: strlen($result['content'][0]['text'] ?? '') > 900,
         description: 'a line of the bound whose `\r\n` arrives split is read'
      );
      $Client->close();

      // @ Re-entrant send() from inside Sink: inner writes advance outer notification's byte target (MCP-23)
      $directory = Temporaries::reserve('mcp-client-reentrant');
      $reentrant = <<<'PHP'
         fgets(STDIN);
         fwrite(STDOUT, '{"jsonrpc":"2.0","method":"notifications/message"}' . "\n");
         fflush(STDOUT);
         fwrite(STDERR, "up\n");
         fflush(STDERR);
         touch("{$argv[1]}/ready");
         $runs = [];
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (! is_array($m)) {
               continue;
            }
            $runs[] = ($m['method'] ?? '') . ($m['id'] ?? '');
            if (isset($m['id'])) {
               fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ran' => $runs]]) . "\n");
               fflush(STDOUT);
            }
         }
         PHP;
      $once = false;
      $Reentrant = null;
      $Reentrant = new Client([PHP_BINARY, '-r', $reentrant, '--', $directory], timeout: 3, Sink: static function () use (&$Reentrant, &$once): void {
         if ($once) {
            return;
         }
         $once = true;
         $Reentrant?->send(new Exchange('{"jsonrpc":"2.0","method":"nested"}', id: null, revision: '2025-11-25'));
      });
      $outerError = null;
      $outerMs = 0;
      $fifth = null;
      try {
         $Reentrant->send(new Exchange('{"jsonrpc":"2.0","method":"first"}', id: null, revision: '2025-11-25'));
         $wait("{$directory}/ready");
         $started = (int) hrtime(true);
         try {
            $Reentrant->send(new Exchange('{"jsonrpc":"2.0","method":"outer"}', id: null, revision: '2025-11-25'));
         }
         catch (Throwable $Throwable) {
            $outerError = $Throwable;
         }
         $outerMs = intdiv((int) hrtime(true) - $started, 1_000_000);
         $fifth = json_decode((string) $Reentrant->send(new Exchange('{"jsonrpc":"2.0","id":5,"method":"call"}', id: 5, revision: '2025-11-25'))->message, associative: true);
      }
      finally {
         $Reentrant->close();
         $clear($directory);
      }
      yield assert(
         assertion: $outerError === null && $outerMs < 1500
            && ($fifth['result']['ran'] ?? null) === ['outer', 'nested', 'call5'],
         description: 'a re-entrant send() from Sink advances the outer notification without timing out ('
            . json_encode([$outerError?->getMessage(), $outerMs, $fifth['result']['ran'] ?? null]) . ')'
      );

      // @ Bounded queue of server-request answers: a ping flood without reading stdin fails Protocol and discards child (MCP-24)
      $pinger = '$b = str_repeat(\'{"jsonrpc":"2.0","id":"\' . str_repeat("i", 40) . \'","method":"ping"}\' . "\n", 200); while (@fwrite(STDOUT, $b)) {}';
      $Flooded = new Client([PHP_BINARY, '-r', $pinger], timeout: 10, line: 4096);
      $floodError = null;
      $started = (int) hrtime(true);
      try {
         $Flooded->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"tools/list"}', id: 1, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $floodError = $Throwable;
      }
      $floodMs = intdiv((int) hrtime(true) - $started, 1_000_000);
      $floodPid = $Flooded->pid;
      $Flooded->close();
      yield assert(
         assertion: $floodError instanceof Failure
            && $floodError->kind === Kinds::Protocol
            && str_contains($floodError->getMessage(), 'queued answers')
            && $floodPid === 0
            && $floodMs < 5000,
         description: 'a server flooding requests without reading stdin fails Protocol and discards the child ('
            . json_encode([$floodError?->getMessage(), $floodPid, $floodMs]) . ')'
      );

      // @ Healthy drained server pings past line bound keep working (MCP-24: $answers decrements on write)
      $healthyPings = <<<'PHP'
         $answered = 0;
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (! is_array($m) || ! isset($m['id'])) {
               continue;
            }
            for ($i = 0; $i < 30; $i++) {
               fwrite(STDOUT, '{"jsonrpc":"2.0","id":"p-' . $i . '","method":"ping"}' . "\n");
               fflush(STDOUT);
               $ack = fgets(STDIN);
               if ($ack !== false) {
                  $answered++;
               }
            }
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['answered' => $answered]]) . "\n");
            fflush(STDOUT);
         }
         PHP;
      $Drained = new Client([PHP_BINARY, '-r', $healthyPings], timeout: 10, line: 1024);
      $drainedReply = json_decode((string) $Drained->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"work"}', id: 1, revision: '2025-11-25'))->message, associative: true);
      $Drained->close();
      yield assert(
         assertion: ($drainedReply['result']['answered'] ?? null) === 30,
         description: 'healthy drained server pings exceeding line bytes in aggregate never trip the queued-answers cap ('
            . json_encode($drainedReply) . ')'
      );

      // @ Bounded pre-write stdout drain under default 4 MiB line bound and slow Reporter (MCP-26)
      $chatty = <<<'PHP'
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ready' => true]]) . "\n");
         fflush(STDOUT);
         fgets(STDIN);
         $noise = str_repeat('c', 100) . "\n";
         $deadline = hrtime(true) + 15_000_000_000;
         do {
            @fwrite(STDOUT, $noise);
            $Read = [STDIN];
            $Write = null;
            $Except = null;
         } while (stream_select($Read, $Write, $Except, 0) === 0 && hrtime(true) < $deadline);
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ok' => true]]) . "\n");
         fflush(STDOUT);
         PHP;
      $Chatty = new Client(
         [PHP_BINARY, '-r', $chatty],
         timeout: 10,
         Reporter: static function (): void {
            usleep(1_000);
         }
      );
      $Chatty->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
      $Chatty->send(new Exchange('{"jsonrpc":"2.0","method":"notifications/flood"}', id: null, revision: '2025-11-25'));
      usleep(20_000);
      $chatError = null;
      $chatReply = null;
      $started = (int) hrtime(true);
      try {
         $chatReply = json_decode((string) $Chatty->send(new Exchange('{"jsonrpc":"2.0","id":2,"method":"echo"}', id: 2, revision: '2025-11-25'))->message, associative: true);
      }
      catch (Throwable $Throwable) {
         $chatError = $Throwable;
      }
      $chatMs = intdiv((int) hrtime(true) - $started, 1_000_000);
      $Chatty->close();
      yield assert(
         assertion: $chatError === null && ($chatReply['result']['ok'] ?? null) === true && $chatMs < 5000,
         description: 'a chatty server flooding 100-byte non-JSON lines under default 4 MiB bound and slow Reporter does not starve the request ('
            . json_encode([$chatError?->getMessage(), $chatReply, $chatMs]) . ')'
      );

      // @ Refused line over 128 KiB with line bound 160 KiB still withholds the next request (MCP-25 m9: exercises strlen($buffer) > 65_536)
      // ! Lock-step 8 KiB chunks via ack/ready files so STDOUT never exceeds
      //   8 KiB (zero pipe-full deadlock on any OS) yet always holds 8 KiB
      //   before every stream_select() turn (zero scheduler race on 1 CPU).
      $directory = Temporaries::reserve('mcp-client-over64k');
      $over64k = <<<'PHP'
         $calls = [];
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (! is_array($m)) {
               continue;
            }
            $method = $m['method'] ?? '';
            if ($method === 'notifications/blurt') {
               for ($i = 0; $i < 20; $i++) {
                  fwrite(STDOUT, str_repeat('b', 8_192));
                  fflush(STDOUT);
                  fwrite(STDERR, "{$i}\n");
                  fflush(STDERR);
                  touch("{$argv[1]}/c{$i}");
                  $dl = hrtime(true) + 5_000_000_000;
                  while (is_file("{$argv[1]}/ack{$i}") === false && hrtime(true) < $dl) {
                     usleep(500);
                  }
               }
               fwrite(STDOUT, "\n");
               fflush(STDOUT);
               touch("{$argv[1]}/c20");
               continue;
            }
            $calls[] = $method;
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['calls' => $calls]]) . "\n");
            fflush(STDOUT);
         }
         PHP;
      $Over = new Client(
         [PHP_BINARY, '-r', $over64k, '--', $directory],
         timeout: 10,
         line: 160_000,
         Sink: static function (string $chunk) use ($wait, $directory): void {
            $last = -1;
            foreach (explode("\n", trim($chunk)) as $step) {
               if ($step !== '' && ctype_digit($step)) {
                  $last = max($last, (int) $step);
               }
            }
            if ($last >= 0 && $last < 20) {
               touch("{$directory}/ack{$last}");
               $next = $last + 1;
               $wait("{$directory}/c{$next}");
            }
         }
      );
      $overFailure = null;
      $afterOver = null;
      $sameOverPid = false;
      try {
         $Over->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"first"}', id: 1, revision: '2025-11-25'));
         $overPid = $Over->pid;
         $Over->send(new Exchange('{"jsonrpc":"2.0","method":"notifications/blurt"}', id: null, revision: '2025-11-25'));
         $wait("{$directory}/c0");
         try {
            $Over->send(new Exchange('{"jsonrpc":"2.0","id":2,"method":"withheld"}', id: 2, revision: '2025-11-25'));
         }
         catch (Throwable $Throwable) {
            $overFailure = $Throwable;
         }
         $afterOver = json_decode((string) $Over->send(new Exchange('{"jsonrpc":"2.0","id":3,"method":"after"}', id: 3, revision: '2025-11-25'))->message, associative: true);
         $sameOverPid = $Over->pid === $overPid;
      }
      finally {
         $Over->close();
         $clear($directory);
      }
      yield assert(
         assertion: $overFailure instanceof Failure
            && $overFailure->kind === Kinds::Protocol
            && $sameOverPid
            && ($afterOver['result']['calls'] ?? null) === ['first', 'after'],
         description: 'a refused line over 128 KiB (with bound 160 KiB) still withholds the next request ('
            . json_encode([$overFailure?->getMessage(), $sameOverPid, $afterOver['result']['calls'] ?? null]) . ')'
      );

      // @ A queued ping answer behind a message stays out of the message's final write (MCP-25 m7)
      $directory = Temporaries::reserve('mcp-client-tailwrite');
      $tailWrite = <<<'PHP'
         $seen = ['methods' => [], 'answered' => []];
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ok' => true]]) . "\n");
         fwrite(STDOUT, '{"jsonrpc":"2.0","id":"p1","method":"ping"}' . "\n");
         fflush(STDOUT);
         touch("{$argv[1]}/pinged");
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (! is_array($m)) {
               continue;
            }
            if (isset($m['method'])) {
               $seen['methods'][] = $m['method'];
            }
            else if (isset($m['id'])) {
               $seen['answered'][] = $m['id'];
            }
         }
         file_put_contents("{$argv[1]}/seen.new", json_encode($seen));
         rename("{$argv[1]}/seen.new", "{$argv[1]}/seen.json");
         PHP;
      $Tail = new Client([PHP_BINARY, '-r', $tailWrite, '--', $directory], timeout: 10);
      $seenData = null;
      try {
         $Tail->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"init"}', id: 1, revision: '2025-11-25'));
         $wait("{$directory}/pinged");
         $Tail->send(new Exchange('{"jsonrpc":"2.0","method":"notifications/tail"}', id: null, revision: '2025-11-25'));
         $Tail->close();
         $wait("{$directory}/seen.json");
         $seenData = file_exists("{$directory}/seen.json")
            ? json_decode((string) file_get_contents("{$directory}/seen.json"), associative: true)
            : null;
      }
      finally {
         $Tail->close();
         $clear($directory);
      }
      yield assert(
         assertion: ($seenData['methods'] ?? null) === ['notifications/tail']
            && ($seenData['answered'] ?? null) === [],
         description: 'a queued ping answer behind a message does not piggyback on the message\'s own final write ('
            . json_encode($seenData) . ')'
      );

      // @ Pre-emptive matching response already waiting before write cuts the unwritten request from queue
      $directory = Temporaries::reserve('mcp-client-preempt');
      $preempt = <<<'PHP'
         $seen = [];
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ok' => true]]) . "\n");
         fwrite(STDOUT, '{"jsonrpc":"2.0","id":2,"result":{"preempt":true}}' . "\n");
         fflush(STDOUT);
         touch("{$argv[1]}/ready");
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (! is_array($m)) {
               continue;
            }
            $seen[] = $m['method'] ?? '';
            if (isset($m['id'])) {
               fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['seen' => $seen]]) . "\n");
               fflush(STDOUT);
            }
         }
         PHP;
      $Preempt = new Client([PHP_BINARY, '-r', $preempt, '--', $directory], timeout: 10);
      $preReply = null;
      $afterPre = null;
      try {
         $Preempt->send(new Exchange('{"jsonrpc":"2.0","id":1,"method":"init"}', id: 1, revision: '2025-11-25'));
         $wait("{$directory}/ready");
         $preReply = json_decode((string) $Preempt->send(new Exchange('{"jsonrpc":"2.0","id":2,"method":"never_written"}', id: 2, revision: '2025-11-25'))->message, associative: true);
         $afterPre = json_decode((string) $Preempt->send(new Exchange('{"jsonrpc":"2.0","id":3,"method":"third"}', id: 3, revision: '2025-11-25'))->message, associative: true);
      }
      finally {
         $Preempt->close();
         $clear($directory);
      }
      yield assert(
         assertion: ($preReply['result']['preempt'] ?? null) === true
            && ($afterPre['result']['seen'] ?? null) === ['third'],
         description: 'a pre-emptive response arriving before any byte is written cuts the unwritten request from the queue ('
            . json_encode([$preReply, $afterPre]) . ')'
      );
   }
);
