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


use function assert;
use function bin2hex;
use function json_encode;
use function random_bytes;
use function str_contains;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The stateless era end to end, against a Bootgly server with the switch on:
 * `server/discover`, then each request alone, carrying the revision, the
 * capabilities (an empty object) and the client info in `_meta`. The era is
 * cached per peer: a second client on the same peer does not probe, an
 * unnamed peer is never cached; a legacy verdict is cached too (the session
 * is not).
 */
return new Test(
   description: 'MCP_Client: the stateless era end to end (switch on) and the era cache',
   test: function () {
      // !
      $Build = static fn (bool $stateless): MCP => new MCP(
         name: 'Remote',
         version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'echo']],
         Caller: static fn (string $name, array $arguments, mixed $context): array => [
            'content' => [['type' => 'text', 'text' => json_encode($arguments)]]
         ],
         stateless: $stateless
      );
      $peer = 'loop:' . bin2hex(random_bytes(6));
      $Loopback = new Loopback($Build(true), $peer);
      $Client = new MCP_Client($Loopback, 'App', '1.0');

      // @
      $result = $Client->call('echo');
      yield assert(
         assertion: $Loopback->trace() === ['server/discover', 'tools/call'],
         description: 'the probe is answered, then the call goes alone (got ' . json_encode($Loopback->trace()) . ')'
      );
      yield assert(
         assertion: $Client->revision === MCP::STATELESS[0] && $Client->stateless,
         description: "the stateless revision is agreed (got {$Client->revision})"
      );
      $call = $Loopback->Exchanges[1]->message;
      yield assert(
         assertion: str_contains($call, '"arguments":{}')
            && str_contains($call, '"io.modelcontextprotocol/protocolVersion":"2026-07-28"')
            && str_contains($call, '"io.modelcontextprotocol/clientCapabilities":{}')
            && str_contains($call, '"io.modelcontextprotocol/clientInfo":{"name":"App","version":"1.0"}'),
         description: "the call carries the revision, empty capabilities as an object and the client info (got {$call})"
      );
      yield assert(
         assertion: ($result['resultType'] ?? null) === 'complete' && $result['content'][0]['text'] === '[]',
         description: 'the result is returned (got ' . json_encode($result) . ')'
      );
      yield assert(
         assertion: $Loopback->Exchanges[1]->session === null && $Loopback->Exchanges[1]->revision === '2026-07-28',
         description: 'no session in the stateless era'
      );

      // @ The era cache: the same peer does not probe again
      $Second = new Loopback($Build(true), $peer);
      (new MCP_Client($Second, 'App', '1.0'))->call('echo');
      yield assert(
         assertion: $Second->trace() === ['tools/call'],
         description: 'a client on a cached peer does not probe (got ' . json_encode($Second->trace()) . ')'
      );
      // @ Another peer probes
      $Other = new Loopback($Build(true), "{$peer}-other");
      (new MCP_Client($Other, 'App', '1.0'))->call('echo');
      yield assert(
         assertion: $Other->trace() === ['server/discover', 'tools/call'],
         description: 'the cache is keyed by peer'
      );
      // @ An unnamed peer is never cached
      foreach ([1, 2] as $round) {
         $Unnamed = new Loopback($Build(true));
         (new MCP_Client($Unnamed, 'App', '1.0'))->call('echo');
         yield assert(
            assertion: $Unnamed->trace() === ['server/discover', 'tools/call'],
            description: "an unnamed peer probes every time (round {$round})"
         );
      }

      // @ A legacy verdict is cached; the session is per client
      $legacy = 'loop:' . bin2hex(random_bytes(6));
      $First = new Loopback($Build(false), $legacy);
      (new MCP_Client($First, 'App', '1.0'))->call('echo');
      $Next = new Loopback($Build(false), $legacy);
      (new MCP_Client($Next, 'App', '1.0'))->call('echo');
      yield assert(
         assertion: $First->trace() === ['server/discover', 'initialize', 'notifications/initialized', 'tools/call']
            && $Next->trace() === ['initialize', 'notifications/initialized', 'tools/call'],
         description: 'a cached legacy peer is not probed, but each client opens its own session (got ' . json_encode($Next->trace()) . ')'
      );

      // @ A list of tools in the stateless era
      $tools = $Client->walk();
      yield assert(
         assertion: $tools === [['name' => 'echo']],
         description: 'walk lists the tools in the stateless era'
      );
   }
);
