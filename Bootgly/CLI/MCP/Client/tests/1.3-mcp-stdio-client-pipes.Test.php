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
use function str_contains;
use function str_repeat;
use function strlen;
use function usleep;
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
         usleep(300_000);
         $Closing->prepare();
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
   }
);
