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
use function function_exists;
use function hrtime;
use function intdiv;
use function is_string;
use function json_encode;
use function posix_kill;
use function str_contains;
use function str_repeat;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON;
use Bootgly\API\RPC\MCP_Client;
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
 * the server, that leg is skipped, loudly). A stray error with another code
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
   }
);
