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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * The `sessions` bound on a Redis store — the store the manual recommends for
 * a fleet. The Redis driver compares serialized bytes where `shared` compares
 * decoded values, so the shapes `1.26` and `1.29` pin on `shared` run here
 * again: a third session of one principal ends its oldest, the index lists
 * the two live ids oldest first, principals do not share a bound, a competing
 * mint landing between a mint's index read and its write stays listed, and a
 * burst across both workers leaves at most two live sessions.
 *
 * Runs when `REDIS_HOST` is set (`REDIS_PORT`, default 6379) and fails when
 * nothing answers there; skipped, visibly, when `REDIS_HOST` is not set.
 */
$host = getenv('REDIS_HOST');
// ? An empty REDIS_HOST (a CI cell without Redis) is unset
$host = $host === '' ? false : $host;
$port = getenv('REDIS_PORT') !== false ? (int) getenv('REDIS_PORT') : 6379;
$Probe = $host !== false ? @fsockopen($host, $port, $errno, $error, 0.5) : false;
$reachable = is_resource($Probe);
if ($reachable === true) {
   fclose($Probe);
}
// ! A prefix of this run's own: Redis keys outlive the run
$run = bin2hex(random_bytes(6));
$config = [
   'driver' => 'redis',
   'host' => $host !== false ? $host : '127.0.0.1',
   'port' => $port,
];
$Store = static fn (string $name): Cache => new Cache([...$config, 'prefix' => "mcp-spec-1.30-{$run}-{$name}:"]);

$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
$racer = hash('sha256', 'value:racer');
$competitor = str_repeat('c', 32);
// ! A store whose first read of the racer's index lands a competing mint
//   before it returns (once per run, across both workers)
$Racing = new class([...$config, 'prefix' => "mcp-spec-1.30-{$run}-race:"]) extends Cache {
   public string $principal = '';
   public string $competitor = '';
   public function fetch (string $key): mixed
   {
      $stale = parent::fetch($key);
      if ($key === "principal:{$this->principal}:3600" && parent::create('race:fired', true, 300)) {
         parent::create("session:{$this->competitor}", ['principal' => $this->principal, 'revision' => '2025-06-18'], 60);
         $stale === null
            ? parent::create($key, [$this->competitor], 60)
            : parent::swap($key, $stale, [...$stale, $this->competitor], 60);
      }

      return $stale;
   }
};
$Racing->principal = $racer;
$Racing->competitor = $competitor;
$Bounded = new MCP($Server, Cache: $Store('bounded'), sessions: 2);
$Race = new MCP($Server, Cache: $Racing, sessions: 2);
$Burst = new MCP($Server, Cache: $Store('burst'), sessions: 2);
$Answers = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),
   skip: $host === false,

   request: static function (string $hostPort, int $testIndex) use ($Answers, $Store, $reachable, $host, $port, $racer, $competitor): string {
      // ? REDIS_HOST names a server that does not answer: fail, never skip
      if ($reachable === false) {
         $Answers->error = "REDIS_HOST is set ({$host}:{$port}) but no Redis answers";

         return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
      }

      $initialize = [
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ];
      $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
      $Open = static function (string $route, string $user) use ($hostPort, $testIndex, $initialize): string {
         return Client::call($hostPort, $testIndex, $initialize, ['X-Route' => $route, 'X-User' => $user])['headers']['mcp-session-id'] ?? '';
      };
      $Use = static function (string $route, string $user, string $session) use ($hostPort, $testIndex, $list): int {
         return Client::call($hostPort, $testIndex, $list, ['X-Route' => $route, 'X-User' => $user, 'Mcp-Session-Id' => $session])['code'];
      };
      try {
         $A = [];

         // @@ Three sessions of one principal, five times: the oldest ends
         $runs = [];
         $last = [];
         for ($count = 0; $count < 5; $count++) {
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
         $index = $Store('bounded')->fetch('principal:' . hash('sha256', 'value:alice') . ':3600');
         $A['index'] = [is_array($index) && array_is_list($index), $index === $last];

         // @ Two principals: bob's sessions survive carol's third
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

         // @ The race: a competing mint lands between the read and the write
         $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'race', 'X-User' => 'racer']);
         $minted = $Init['headers']['mcp-session-id'] ?? '';
         $Raced = $Store('race');
         $A['race'] = [
            $Init['code'],
            $Raced->fetch("principal:{$racer}:3600") === [$competitor, $minted],
            $Use('race', 'racer', $minted),
            $Raced->check("session:{$competitor}")
         ];

         // @@ A burst of initializes across both workers
         $body = (string) json_encode($initialize);
         $length = strlen($body);
         $Sockets = [];
         for ($count = 0; $count < 8; $count++) {
            $Socket = stream_socket_client("tcp://{$hostPort}", $code, $message, 5);
            if ($Socket === false) {
               throw new RuntimeException("connect failed: {$code} {$message}");
            }
            $Sockets[] = $Socket;
         }
         foreach ($Sockets as $Socket) {
            fwrite($Socket, "POST /mcp HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nX-Route: burst\r\nX-User: burst\r\nContent-Type: application/json\r\nAccept: application/json\r\nConnection: close\r\nContent-Length: {$length}\r\n\r\n{$body}");
         }
         $Sessions = [];
         $codes = [];
         foreach ($Sockets as $Socket) {
            stream_set_timeout($Socket, 5);
            $wire = (string) stream_get_contents($Socket);
            fclose($Socket);
            $codes[] = (int) substr($wire, 9, 3);
            if (preg_match('/^Mcp-Session-Id: ([0-9a-f]{32})\r$/mi', $wire, $match) === 1) {
               $Sessions[] = $match[1];
            }
         }
         $live = 0;
         foreach ($Sessions as $session) {
            $live += $Use('burst', 'burst', $session) === 200 ? 1 : 0;
         }
         $served = count(array_keys($codes, 200, true));
         $A['burst'] = [
            $served >= 1 && $live === min(2, $served),
            array_values(array_diff(array_unique($codes), [200, 503])),
            $live,
            $served
         ];

         $Answers->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Answers->error = "{$Throwable->getMessage()}";
      }
      finally {
         // ! Release this run's keys
         foreach (['bounded', 'race', 'burst'] as $name) {
            try {
               $Store($name)->clear();
            }
            catch (Throwable) {
               // ? The assertions already carry what went wrong
            }
         }
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Bounded, $Race, $Burst): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Bounded, $Race, $Burst): Response {
         $Request->identity = $Request->Header->get('X-User');
         $Transport = match ($Request->Header->get('X-Route')) {
            'race' => $Race,
            'burst' => $Burst,
            default => $Bounded
         };

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Answers): Generator {
      $A = $Answers->answers;
      $evidence = json_encode(['error' => $Answers->error, 'answers' => $A]);

      yield new Assertion(
         description: 'Redis: a third session ends the principal\'s oldest, the two newest are served — in all 5 runs',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['runs'] ?? null)
         ->to->be(['[404,200,200]'])
         ->assert();

      yield new Assertion(
         description: 'Redis: the index lists the principal\'s two live ids, oldest first',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['index'] ?? null)
         ->to->be([true, true])
         ->assert();

      yield new Assertion(
         description: 'Redis: principals do not share a bound',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['principals'] ?? null)
         ->to->be([404, 200, 200, 200, 200])
         ->assert();

      yield new Assertion(
         description: 'Redis: a competing mint landing between the index read and write stays listed beside the new one',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['race'] ?? null)
         ->to->be([200, true, 200, true])
         ->assert();

      yield new Assertion(
         description: 'Redis: a burst of initializes across both workers leaves at most two live sessions — two once two were served',
         fallback: "Failed — {$evidence}"
      )
         ->expect([($A['burst'] ?? [false])[0], ($A['burst'] ?? [false, ['none']])[1]])
         ->to->be([true, []])
         ->assert();
   })
);
