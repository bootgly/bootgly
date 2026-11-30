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
use function json_decode;
use function json_encode;
use function str_repeat;
use function strlen;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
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
 * bound fails its request; the next one is read cleanly.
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
      yield assert(
         assertion: ($answer['result']['content'][0]['text'] ?? null) === '102400' && $drained === 1_048_576,
         description: "a 100 KiB request reaches a child flooding stderr; the Sink gets all of it (drained {$drained})"
      );
      $Transport->close();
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
   }
);
