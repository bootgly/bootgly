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
use const SIGCONT;
use const SIGSTOP;
use function assert;
use function defined;
use function dirname;
use function file_exists;
use function function_exists;
use function glob;
use function hrtime;
use function in_array;
use function intdiv;
use function is_string;
use function json_decode;
use function json_encode;
use function posix_kill;
use function rmdir;
use function str_contains;
use function str_repeat;
use function unlink;
use function usleep;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\JSON;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\Rejection;
use Bootgly\CLI\MCP\Client;


/**
 * A refusal that names no request (`id: null` with Parse error or Invalid
 * Request: what a server answers for a line it could not read — Bootgly's
 * stdio server for one past its bound) fails the awaited request at once as a
 * `Rejection`, in both eras, instead of running into its timeout; the next
 * request is answered. A late one — the refusal of a request given up on
 * while the server was stopped — is dropped: the next request gets its own
 * answer (without `posix_kill` and the `SIGSTOP`/`SIGCONT` signals to stop
 * the server, that leg is skipped, loudly). One already written when a request
 * is sent refuses something before it: that request is sent all the same and
 * gets its own answer. A stray error with another code
 * (a server answering each notification, naming no id) is never taken for
 * the awaited answer.
 */
return new Test(
   description: 'CLI\MCP\Client: a refusal that names no request',
   test: function () {
      // !
      $server = dirname(__DIR__, 2) . '/tests/stdio.php';
      $text = static fn (array $result): null|string => $result['content'][0]['text'] ?? null;
      $name = static fn (null|Throwable $Thrown): string => $Thrown === null
         ? 'no failure'
         : $Thrown::class . " {$Thrown->getCode()}: {$Thrown->getMessage()}";

      // @@ Past the server's line bound: refused at once; the next request answered
      foreach (['legacy' => '0', 'stateless' => '1'] as $era => $stateless) {
         $Client = new MCP_Client(new Client(
            [PHP_BINARY, $server],
            environment: ['MCP_STDIO_LINE' => '1024', 'MCP_STDIO_STATELESS' => $stateless],
            timeout: 5
         ), 'App', '1');
         $Thrown = null;
         $started = hrtime(true);
         try {
            $Client->call('echo', ['data' => str_repeat('x', 2000)]);
         }
         catch (Throwable $Throwable) {
            $Thrown = $Throwable;
         }
         $elapsed = intdiv(hrtime(true) - $started, 1_000_000);
         $next = $text($Client->call('echo', ['n' => 1]));
         $Client->close();
         yield assert(
            assertion: $Thrown instanceof Rejection
               && $Thrown->getCode() === JSON::INVALID_REQUEST
               && is_string($next) && str_contains($next, '"n":1'),
            description: "{$era}: a request past the server's line bound is refused at once ({$name($Thrown)} in {$elapsed} ms); the next one is answered"
         );
      }

      // @ Refused late: given up on while the server was stopped, refused
      //   once it runs again — the refusal is dropped, the next request gets
      //   its own answer (the server is stopped with `posix_kill`, by the
      //   signals ext-pcntl defines)
      if (function_exists('posix_kill') && defined('SIGSTOP') && defined('SIGCONT')) {
         $Transport = new Client([PHP_BINARY, $server], environment: ['MCP_STDIO_LINE' => '1024'], timeout: 2);
         $Client = new MCP_Client($Transport, 'App', '1');
         $Client->call('echo', ['n' => 1]);
         $pid = $Transport->pid;
         $Failure = null;
         posix_kill($pid, SIGSTOP);
         try {
            $Client->call('echo', ['data' => str_repeat('x', 2000)]);
         }
         catch (Throwable $Throwable) {
            $Failure = $Throwable;
         }
         finally {
            posix_kill($pid, SIGCONT);
         }
         try {
            $answer = $text($Client->call('echo', ['n' => 2]));
         }
         catch (Throwable $Throwable) {
            $answer = $name($Throwable);
         }
         $Client->close();
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Timeout
               && is_string($answer) && str_contains($answer, '"n":2'),
            description: 'a refusal of a request given up on, arriving late, is dropped: the next request gets its own answer (got '
               . json_encode([$name($Failure), $answer]) . ')'
         );
      }
      else {
         yield (new Assertion(description: 'CLI\MCP\Client refusals: posix_kill or the SIGSTOP/SIGCONT signals (ext-pcntl) are missing here — a late refusal is NOT checked'))->skip();
      }

      // @@ Already in the pipe when the request is sent (a notification was refused): not the refusal of a
      //    request the server was given nothing of — a short one, or a long one written in two parts
      $directory = Temporaries::reserve('mcp-client-refusal');
      $strict = <<<'PHP'
         $calls = [];
         while (($line = fgets(STDIN)) !== false) {
            $message = json_decode($line, true);
            $id = $message['id'] ?? null;
            $calls[] = $message['method'];
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id] + ($id === null
               ? ['error' => ['code' => -32600, 'message' => 'Invalid Request']]
               : ['result' => ['calls' => $calls]])) . "\n");
            if ($id === null) {
               touch("{$argv[1]}/{$message['method']}");
            }
         }
         PHP;
      $Transport = new Client([PHP_BINARY, '-r', $strict, '--', $directory], timeout: 5);
      foreach (['short' => 0, 'long' => 5_000] as $size => $bytes) {
         $Transport->send(new Exchange(message: json_encode(['jsonrpc' => '2.0', 'method' => "before-{$size}"]), id: null, revision: '2025-11-25'));
         for ($waits = 0; file_exists("{$directory}/before-{$size}") === false && $waits < 10_000; $waits++) {
            usleep(1_000);
         }
         unlink("{$directory}/before-{$size}");
         $answer = null;
         try {
            $answer = $Transport->send(new Exchange(
               message: json_encode(['jsonrpc' => '2.0', 'id' => $bytes + 1, 'method' => $size, 'params' => ['pad' => str_repeat('p', $bytes)]]),
               id: $bytes + 1,
               revision: '2025-11-25'
            ))->message;
         }
         catch (Throwable $Throwable) {
            $answer = $name($Throwable);
         }
         $decoded = json_decode((string) $answer, associative: true);
         yield assert(
            assertion: ($decoded['id'] ?? null) === $bytes + 1 && in_array($size, $decoded['result']['calls'] ?? [], true),
            description: "a refusal already written when a {$size} request is sent is not its own: it gets its answer (got {$answer})"
         );
      }
      $Transport->close();
      rmdir($directory);

      // @ A server answering each notification Method not found, naming no
      //   id: never taken for the awaited answer; its Invalid Request is
      $sloppy = <<<'PHP'
         while (($line = fgets(STDIN)) !== false) {
            $message = json_decode($line, true);
            if (is_array($message) === false) {
               continue;
            }
            $id = $message['id'] ?? null;
            $method = $message['method'] ?? '';
            $tool = $message['params']['name'] ?? '';
            $answer = match (true) {
               $id === null => ['id' => null, 'error' => ['code' => -32601, 'message' => 'Method not found']],
               $method === 'initialize' => ['id' => $id, 'result' => [
                  'protocolVersion' => $message['params']['protocolVersion'] ?? '',
                  'capabilities' => ['tools' => new stdClass],
                  'serverInfo' => ['name' => 'Sloppy', 'version' => '1']
               ]],
               $method === 'tools/call' && $tool === 'refused' => ['id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid Request']],
               $method === 'tools/call' => ['id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => "answered {$tool}"]]]],
               default => ['id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found']]
            };
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0'] + $answer) . "\n");
         }
         PHP;
      $Client = new MCP_Client(new Client([PHP_BINARY, '-r', $sloppy], timeout: 5), 'App', '1');
      try {
         $answer = $text($Client->call('echo'));
      }
      catch (Throwable $Throwable) {
         $answer = $name($Throwable);
      }
      $Thrown = null;
      try {
         $Client->call('refused');
      }
      catch (Throwable $Throwable) {
         $Thrown = $Throwable;
      }
      $Client->close();
      yield assert(
         assertion: $answer === 'answered echo',
         description: 'a stray Method not found naming no id (the answer to a notification) is not the awaited answer (got ' . json_encode($answer) . ')'
      );
      yield assert(
         assertion: $Thrown instanceof Rejection && $Thrown->getCode() === JSON::INVALID_REQUEST,
         description: "an Invalid Request naming no id is the awaited request's refusal (got {$name($Thrown)})"
      );

      // @ A refusal (id: null) arriving while only part of a large request was written
      //   discards the child so the next message never completes and runs the refused request (MCP-22)
      $partial = <<<'PHP'
         $runs = [];
         $first = fgets(STDIN);
         $decoded = json_decode((string) $first, true);
         if (is_array($decoded) && isset($decoded['id']) === false) {
            // Wait deterministically until the large second request starts filling stdin
            $R = [STDIN];
            $W = null;
            $E = null;
            @stream_select($R, $W, $E, 5);
            usleep(20_000);
            fwrite(STDOUT, '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid Request"}}' . "\n");
            fflush(STDOUT);
            usleep(200_000);
         }
         else if (is_array($decoded) && isset($decoded['id'])) {
            $runs[] = $decoded['params']['name'] ?? '?';
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $decoded['id'], 'result' => ['ran' => $runs]]) . "\n");
            fflush(STDOUT);
         }
         while (($line = fgets(STDIN)) !== false) {
            $m = json_decode($line, true);
            if (! is_array($m) || ! isset($m['id'])) {
               continue;
            }
            $runs[] = $m['params']['name'] ?? '?';
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ran' => $runs]]) . "\n");
            fflush(STDOUT);
         }
         PHP;
      $Partial = new Client([PHP_BINARY, '-r', $partial], timeout: 5);
      $Partial->send(new Exchange(message: '{"jsonrpc":"2.0","method":"notifications/initialized"}', id: null, revision: '2025-11-25'));
      $firstPid = $Partial->pid;
      $second = $Partial->send(new Exchange(
         message: '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"second","p":"' . str_repeat('a', 300_000) . '"}}',
         id: 2,
         revision: '2025-11-25'
      ))->message;
      $pidAfterRefusal = $Partial->pid;
      $third = json_decode((string) $Partial->send(new Exchange(
         message: '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"third","p":""}}',
         id: 3,
         revision: '2025-11-25'
      ))->message, associative: true);
      $thirdPid = $Partial->pid;
      $Partial->close();
      yield assert(
         assertion: str_contains((string) $second, '"id":null')
            && str_contains((string) $second, '-32600')
            && $pidAfterRefusal === 0
            && $thirdPid > 0 && $thirdPid !== $firstPid
            && ($third['result']['ran'] ?? null) === ['third'],
         description: 'an id:null refusal while a request is partly written discards the child so it never runs ('
            . json_encode([$pidAfterRefusal, $thirdPid !== $firstPid, $third['result']['ran'] ?? null]) . ')'
      );

      // @ A server that closes stdin and then writes an id:null refusal before any byte of the request
      //   is written: the EPIPE recovery path must not take that refusal as the request's answer (MCP-25 m5)
      $directory = Temporaries::reserve('mcp-client-epipe-refusal');
      $epipeRefusal = <<<'PHP'
         $line = fgets(STDIN);
         $m = json_decode((string) $line, true);
         fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $m['id'], 'result' => ['ok' => true]]) . "\n");
         fflush(STDOUT);
         fgets(STDIN);
         fclose(STDIN);
         touch("{$argv[1]}/closed");
         usleep(15_000);
         fwrite(STDOUT, '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid Request"}}' . "\n");
         fflush(STDOUT);
         usleep(250_000);
         PHP;
      $Epipe = new Client([PHP_BINARY, '-r', $epipeRefusal, '--', $directory], timeout: 5);
      $Epipe->send(new Exchange(message: '{"jsonrpc":"2.0","id":1,"method":"ping"}', id: 1, revision: '2025-11-25'));
      $Epipe->send(new Exchange(message: '{"jsonrpc":"2.0","method":"notifications/close-stdin"}', id: null, revision: '2025-11-25'));
      for ($waits = 0; file_exists("{$directory}/closed") === false && $waits < 5_000; $waits++) {
         usleep(1_000);
      }
      $epipeThrown = null;
      $epipeReply = null;
      try {
         $epipeReply = $Epipe->send(new Exchange(message: '{"jsonrpc":"2.0","id":2,"method":"after-close"}', id: 2, revision: '2025-11-25'));
      }
      catch (Throwable $Throwable) {
         $epipeThrown = $Throwable;
      }
      finally {
         $Epipe->close();
         foreach (glob("{$directory}/*") ?: [] as $file) {
            unlink($file);
         }
         rmdir($directory);
      }
      yield assert(
         assertion: $epipeReply === null
            && $epipeThrown instanceof Failure
            && $epipeThrown->kind === Kinds::Transport
            && str_contains($epipeThrown->getMessage(), 'closed its input'),
         description: 'an id:null refusal collected after stdin EPIPE before any byte of the request was written fails Transport (closed its input), not taken as its refusal ('
            . json_encode([$epipeReply?->message, $epipeThrown !== null ? $epipeThrown::class . ': ' . $epipeThrown->getMessage() : null]) . ')'
      );
   }
);
