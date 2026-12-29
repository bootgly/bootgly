<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * `sessions` bounds the live sessions of one principal: with `sessions: 2`
 * a third `initialize` ends the principal's oldest session (its next request
 * gets `404`) while the two newest are served — every time. Principals do
 * not share a bound, and the anonymous principal is never bounded. The
 * principal's index lists its live ids, oldest first. With `sessions: 0`,
 * and on the sessionless path, no index key is ever read or written.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static fn (string $name, array $arguments, mixed $context): array => [
      'content' => [['type' => 'text', 'text' => 'ok']],
      'isError' => false
   ],
   stateless: true
);
// ! A store that counts every access to an index key
$Counting = static fn (string $prefix): Cache => new class(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => $prefix]) extends Cache {
   private function count (string $key): void
   {
      if (str_starts_with($key, 'principal:')) {
         parent::increment('touched', 1, 300);
      }
   }
   public function fetch (string $key): mixed
   {
      $this->count($key);

      return parent::fetch($key);
   }
   public function create (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      $this->count($key);

      return parent::create($key, $value, $TTL, $tags);
   }
   public function swap (string $key, mixed $expected, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      $this->count($key);

      return parent::swap($key, $expected, $value, $TTL, $tags);
   }
   public function renew (string $key, int $TTL = 0): bool
   {
      $this->count($key);

      return parent::renew($key, $TTL);
   }
   public function delete (string $key): bool
   {
      $this->count($key);

      return parent::delete($key);
   }
   public function check (string $key): bool
   {
      $this->count($key);

      return parent::check($key);
   }
};
$Bounded = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.26-bounded:']), sessions: 2);
$Unbounded = new MCP($Server, Cache: $Counting('mcp-spec-1.26-unbounded:'));
$Sessionless = new MCP($Server, Cache: $Counting('mcp-spec-1.26-sessionless:'), sessions: 2);
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $initialize = [
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ];
      $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
      $Who = static fn (string $route, null|string $user): array => ['X-Route' => $route] + ($user === null ? [] : ['X-User' => $user]);
      $Open = static function (string $route, null|string $user) use ($hostPort, $testIndex, $initialize, $Who): string {
         return Client::call($hostPort, $testIndex, $initialize, $Who($route, $user))['headers']['mcp-session-id'] ?? '';
      };
      $Use = static function (string $route, null|string $user, string $session) use ($hostPort, $testIndex, $list, $Who): int {
         return Client::call($hostPort, $testIndex, $list, $Who($route, $user) + ['Mcp-Session-Id' => $session])['code'];
      };
      $Store = static fn (string $prefix): Cache => new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => $prefix]);
      try {
         $A = [];

         // @@ Three sessions of one principal, twenty times: the oldest ends
         $runs = [];
         $last = [];
         for ($run = 0; $run < 20; $run++) {
            $first = $Open('bounded', 'alice');
            $second = $Open('bounded', 'alice');
            $third = $Open('bounded', 'alice');
            $runs[] = [
               $Use('bounded', 'alice', $first),
               $Use('bounded', 'alice', $second),
               $Use('bounded', 'alice', $third)
            ];
            $last = [$second, $third];
         }
         $A['runs'] = array_values(array_unique(array_map('json_encode', $runs)));
         $index = $Store('mcp-spec-1.26-bounded:')->fetch('principal:' . hash('sha256', 'value:alice') . ':3600');
         $A['index'] = [is_array($index) && array_is_list($index), $index === $last];

         // @ Two principals: bob's sessions survive alice's third
         $a1 = $Open('bounded', 'carol');
         $b1 = $Open('bounded', 'bob');
         $a2 = $Open('bounded', 'carol');
         $b2 = $Open('bounded', 'bob');
         $a3 = $Open('bounded', 'carol');
         $A['principals'] = [
            $Use('bounded', 'carol', $a1),
            $Use('bounded', 'bob', $b1),
            $Use('bounded', 'carol', $a2),
            $Use('bounded', 'bob', $b2),
            $Use('bounded', 'carol', $a3)
         ];

         // @ The anonymous principal is never bounded
         $Anonymous = [];
         for ($count = 0; $count < 4; $count++) {
            $Anonymous[] = $Open('bounded', null);
         }
         $A['anonymous'] = array_map(static fn (string $session): int => $Use('bounded', null, $session), $Anonymous);

         // @ sessions: 0 — initialize, a request, a stream, DELETE: no index access
         $session = $Open('unbounded', 'alice');
         $A['unbounded'] = [
            $Use('unbounded', 'alice', $session),
            Client::exchange($hostPort, $testIndex, 'GET', $Who('unbounded', 'alice') + ['Accept' => 'text/event-stream', 'Mcp-Session-Id' => $session], timeout: 1.0)['code'],
            Client::exchange($hostPort, $testIndex, 'DELETE', $Who('unbounded', 'alice') + ['Mcp-Session-Id' => $session])['code'],
            $Store('mcp-spec-1.26-unbounded:')->fetch('touched')
         ];

         // @ The sessionless path never touches the index, bound or not
         $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
         $Call = Client::call(
            $hostPort,
            $testIndex,
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => new stdClass, '_meta' => $meta]],
            $Who('sessionless', 'alice') + ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'echo']
         );
         $A['sessionless'] = [$Call['code'], $Store('mcp-spec-1.26-sessionless:')->fetch('touched')];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Bounded, $Unbounded, $Sessionless): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Bounded, $Unbounded, $Sessionless): Response {
         $Request->identity = $Request->Header->get('X-User');
         $Transport = match ($Request->Header->get('X-Route')) {
            'unbounded' => $Unbounded,
            'sessionless' => $Sessionless,
            default => $Bounded
         };

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'a third session ends the principal\'s oldest, the two newest are served — in all 20 runs',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['runs'] ?? null)
         ->to->be(['[404,200,200]'])
         ->assert();

      yield new Assertion(
         description: 'the index lists the principal\'s two live ids, oldest first',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['index'] ?? null)
         ->to->be([true, true])
         ->assert();

      yield new Assertion(
         description: 'principals do not share a bound',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['principals'] ?? null)
         ->to->be([404, 200, 200, 200, 200])
         ->assert();

      yield new Assertion(
         description: 'the anonymous principal is never bounded',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['anonymous'] ?? null)
         ->to->be([200, 200, 200, 200])
         ->assert();

      yield new Assertion(
         description: 'with sessions: 0 no index key is read or written',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['unbounded'] ?? null)
         ->to->be([200, 200, 204, null])
         ->assert();

      yield new Assertion(
         description: 'the sessionless path never touches the index',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['sessionless'] ?? null)
         ->to->be([200, null])
         ->assert();
   })
);
