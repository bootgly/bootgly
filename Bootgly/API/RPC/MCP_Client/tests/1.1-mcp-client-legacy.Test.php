<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client;


use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function json_encode;
use function sort;
use function str_contains;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The legacy era end to end, against a Bootgly server with the stateless
 * switch off: the probe is refused, `initialize` opens the session,
 * `notifications/initialized` follows, then the tool requests. Ids grow and
 * are never reused; a closed client opens a new session without probing; a
 * restarted peer gets a new session too.
 */
return new Test(
   description: 'MCP_Client: the legacy era end to end (switch off)',
   test: function () {
      // !
      $Server = new MCP(
         name: 'Remote',
         version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
         Caller: static fn (string $name, array $arguments, mixed $context): array => [
            'content' => [['type' => 'text', 'text' => json_encode($arguments)]]
         ]
      );
      $Loopback = new Loopback($Server);
      $Client = new MCP_Client($Loopback, 'App', '1.0');

      // @ The first request opens the era
      $result = $Client->list();
      yield assert(
         assertion: $Loopback->trace() === ['server/discover', 'initialize', 'notifications/initialized', 'tools/list'],
         description: 'the probe is refused, then initialize, notifications/initialized and tools/list (got ' . json_encode($Loopback->trace()) . ')'
      );
      yield assert(
         assertion: $Client->revision === MCP::VERSIONS[0] && $Client->stateless === false,
         description: "the newest legacy revision is agreed (got {$Client->revision})"
      );
      yield assert(
         assertion: $result === ['tools' => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]]],
         description: 'tools/list returns the result as sent'
      );
      $initialize = $Loopback->Exchanges[1]->message;
      yield assert(
         assertion: str_contains($initialize, '"capabilities":{}')
            && str_contains($initialize, '"clientInfo":{"name":"App","version":"1.0"}')
            && str_contains($initialize, '"protocolVersion":"' . MCP::VERSIONS[0] . '"'),
         description: "initialize sends empty capabilities as an object and the client info (got {$initialize})"
      );
      yield assert(
         assertion: $Loopback->Exchanges[2]->id === null
            && $Loopback->Exchanges[2]->message === '{"jsonrpc":"2.0","method":"notifications/initialized","params":{}}',
         description: "notifications/initialized is a notification (got {$Loopback->Exchanges[2]->message})"
      );

      // @ Calls
      $result = $Client->call('echo');
      $last = $Loopback->Exchanges[count($Loopback->Exchanges) - 1]->message;
      yield assert(
         assertion: str_contains($last, '"params":{"name":"echo","arguments":{}}') && $result['content'][0]['text'] === '[]',
         description: "no arguments are sent as an empty object (got {$last})"
      );
      $result = $Client->call('echo', ['a' => 1, 'b' => ['c' => true]]);
      yield assert(
         assertion: $result === ['content' => [['type' => 'text', 'text' => '{"a":1,"b":{"c":true}}']]],
         description: 'call returns the result untouched (got ' . json_encode($result) . ')'
      );
      $tools = $Client->walk();
      yield assert(
         assertion: $tools === [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
         description: 'walk collects the tools'
      );

      // @ close: a new session, no new probe
      $Client->close();
      $before = count($Loopback->Exchanges);
      $Client->call('echo');
      $trace = $Loopback->trace();
      yield assert(
         assertion: $Loopback->closes === 1 && ($trace[$before] ?? null) === 'initialize'
            && ($trace[$before + 1] ?? null) === 'notifications/initialized' && ($trace[$before + 2] ?? null) === 'tools/call'
            && count($trace) === $before + 3,
         description: 'after close, the next call opens a new session without probing (got ' . json_encode($trace) . ')'
      );

      // @ A restarted peer: a new session
      $Loopback->restart();
      $before = count($Loopback->Exchanges);
      $Client->call('echo');
      $trace = $Loopback->trace();
      yield assert(
         assertion: ($trace[$before] ?? null) === 'initialize' && count($trace) === $before + 3,
         description: 'a restarted peer gets a new session before the call'
      );

      // @ Ids: growing, never reused
      $ids = array_values(array_filter(array_map(static fn (Exchange $Exchange): null|int => $Exchange->id, $Loopback->Exchanges)));
      $sorted = $ids;
      sort($sorted);
      yield assert(
         assertion: count(array_unique($ids)) === count($ids) && $ids === $sorted && $ids[0] === 1,
         description: 'request ids grow from 1 and are never reused (got ' . json_encode($ids) . ')'
      );
      yield assert(
         assertion: $Loopback->Exchanges[1]->session === null && $Loopback->Exchanges[1]->headers === [],
         description: 'no session id and no HTTP headers off HTTP'
      );
   }
);
