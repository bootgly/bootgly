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
 * Concurrent mints of one principal (`sessions: 2`). The race, made
 * deterministic: the store lands a competing mint (its record and its index
 * write) between the index read and the index write of a mint — the mint's
 * compare-and-swap fails, it reads again and both ids end up listed; landed
 * the same way inside a `DELETE`, the competing id stays listed; a `DELETE`
 * landing between a mint's eviction and its write leaves only the new id. An index
 * write the store refuses ends the new session (`503`, no `Mcp-Session-Id`,
 * its record deleted again). A burst of `initialize`s across both workers
 * leaves at most two of them live (`503`s allowed).
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
$racer = hash('sha256', 'value:racer');
$competitor = str_repeat('c', 32);
// ! A store whose first read of the racer's index — once per store, not per
//   worker — lands a competing mint before it returns
$Racing = new class(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.29-race:']) extends Cache {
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
// ! A store that refuses every index write and logs the session records it
//   creates and deletes
$Refusing = new class(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.29-refuse:']) extends Cache {
   private function log (string $entry): void
   {
      $log = parent::fetch('log');
      parent::store('log', [...(is_array($log) ? $log : []), $entry], 300);
   }
   public function create (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      if (str_starts_with($key, 'principal:')) {
         throw new RuntimeException('Shared-memory capacity exhausted (spec).', 1);
      }
      $created = parent::create($key, $value, $TTL, $tags);
      if ($created && str_starts_with($key, 'session:')) {
         $this->log("create:{$key}");
      }

      return $created;
   }
   public function swap (string $key, mixed $expected, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      if (str_starts_with($key, 'principal:')) {
         throw new RuntimeException('Shared-memory capacity exhausted (spec).', 1);
      }

      return parent::swap($key, $expected, $value, $TTL, $tags);
   }
   public function delete (string $key): bool
   {
      if (str_starts_with($key, 'session:')) {
         $this->log("delete:{$key}");
      }

      return parent::delete($key);
   }
};
// ! A store whose read of an index, once armed by the test process, lands a
//   competing mint before it returns — armed around a DELETE
$Dropping = new class(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.29-drop:']) extends Cache {
   public string $competitor = '';
   public function fetch (string $key): mixed
   {
      $stale = parent::fetch($key);
      if (str_starts_with($key, 'principal:') && parent::evict('race:armed', true)) {
         $principal = explode(':', $key)[1];
         parent::create("session:{$this->competitor}", ['principal' => $principal, 'revision' => '2025-06-18'], 60);
         parent::swap($key, $stale, [...(is_array($stale) ? $stale : []), $this->competitor], 60);
      }

      return $stale;
   }
};
$Dropping->competitor = $competitor;
// ! A store whose index swap, once armed, first lands a DELETE of the
//   newest listed session (record and id) — the swap then fails
$Shrinking = new class(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.29-shrink:']) extends Cache {
   public function swap (string $key, mixed $expected, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      if (str_starts_with($key, 'principal:') && parent::evict('race:armed', true)) {
         $current = parent::fetch($key);
         if (is_array($current) && count($current) > 1) {
            $newest = array_pop($current);
            parent::delete("session:{$newest}");
            parent::swap($key, [...$current, $newest], $current, 60);
         }
      }

      return parent::swap($key, $expected, $value, $TTL, $tags);
   }
};
// ! A store whose every read of an index fails (a store outage mid-mint)
$Failing = new class(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.29-fail:']) extends Cache {
   public function fetch (string $key): mixed
   {
      if (str_starts_with($key, 'principal:')) {
         throw new RuntimeException('Store unavailable (spec).');
      }

      return parent::fetch($key);
   }
};
$Race = new MCP($Server, Cache: $Racing, sessions: 2);
$Fail = new MCP($Server, Cache: $Failing, sessions: 2);
$Drop = new MCP($Server, Cache: $Dropping, sessions: 3);
$Shrink = new MCP($Server, Cache: $Shrinking, sessions: 2);
$Refuse = new MCP($Server, Cache: $Refusing, sessions: 2);
$Burst = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.29-burst:']), sessions: 2);
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $racer, $competitor): string {
      $initialize = [
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ];
      $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
      $Use = static function (string $route, string $user, string $session) use ($hostPort, $testIndex, $list): int {
         return Client::call($hostPort, $testIndex, $list, ['X-Route' => $route, 'X-User' => $user, 'Mcp-Session-Id' => $session])['code'];
      };
      $Store = static fn (string $prefix): Cache => new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => $prefix]);
      try {
         $A = [];

         // @ The race: a competing mint lands between the read and the write
         $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'race', 'X-User' => 'racer']);
         $minted = $Init['headers']['mcp-session-id'] ?? '';
         $Race = $Store('mcp-spec-1.29-race:');
         $A['race'] = [
            $Init['code'],
            $Race->fetch("principal:{$racer}:3600") === [$competitor, $minted],
            $Use('race', 'racer', $minted),
            $Race->check("session:{$competitor}")
         ];

         // @ A mint landing while a DELETE drops its id: the DELETE's write
         //   loses its compare-and-swap, the minted id stays listed
         $Minted = [
            Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'drop', 'X-User' => 'dropper']),
            Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'drop', 'X-User' => 'dropper'])
         ];
         $first = $Minted[0]['headers']['mcp-session-id'] ?? '';
         $second = $Minted[1]['headers']['mcp-session-id'] ?? '';
         $A['drop-minted'] = [$Minted[0]['code'], $Minted[1]['code'], $first, $second];
         $Drop = $Store('mcp-spec-1.29-drop:');
         $Drop->store('race:armed', true, 60);
         $deleted = Client::exchange($hostPort, $testIndex, 'DELETE', ['X-Route' => 'drop', 'X-User' => 'dropper', 'Mcp-Session-Id' => $second])['code'];
         $A['drop'] = [
            $deleted,
            $Drop->fetch('race:armed'),
            in_array($competitor, (array) $Drop->fetch('principal:' . hash('sha256', 'value:dropper') . ':3600'), true),
            $Use('drop', 'dropper', $first),
            $Use('drop', 'dropper', $second),
            $Drop->check("session:{$competitor}")
         ];

         // @ A DELETE landing between a mint's eviction and its write: the
         //   retry never lists the session the mint already ended
         $older = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'shrink', 'X-User' => 'shrinker'])['headers']['mcp-session-id'] ?? '';
         $newer = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'shrink', 'X-User' => 'shrinker'])['headers']['mcp-session-id'] ?? '';
         $Shrink = $Store('mcp-spec-1.29-shrink:');
         $Shrink->store('race:armed', true, 60);
         $Third = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'shrink', 'X-User' => 'shrinker']);
         $third = $Third['headers']['mcp-session-id'] ?? '';
         $A['shrink'] = [
            $Third['code'],
            $Shrink->fetch('race:armed'),
            $Shrink->fetch('principal:' . hash('sha256', 'value:shrinker') . ':3600') === [$third],
            $Use('shrink', 'shrinker', $older),
            $Use('shrink', 'shrinker', $newer),
            $Use('shrink', 'shrinker', $third)
         ];

         // @ A store that fails the index read refuses the mint as full
         $Failed = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'fail', 'X-User' => 'alice']);
         $A['fail'] = [$Failed['code'], isSet($Failed['headers']['mcp-session-id'])];

         // @ A refused index write ends the new session
         $Refused = Client::call($hostPort, $testIndex, $initialize, ['X-Route' => 'refuse', 'X-User' => 'alice']);
         $log = $Store('mcp-spec-1.29-refuse:')->fetch('log');
         $created = is_array($log) ? ($log[0] ?? '') : '';
         $key = substr((string) $created, 7);
         $A['refuse'] = [
            $Refused['code'],
            isSet($Refused['headers']['mcp-session-id']),
            is_array($log) && count($log) === 2 && $log[1] === "delete:{$key}",
            $key !== '' && $Store('mcp-spec-1.29-refuse:')->check($key)
         ];

         // @@ A burst of initializes across both workers
         $body = (string) json_encode($initialize);
         $Sockets = [];
         for ($count = 0; $count < 8; $count++) {
            $Socket = stream_socket_client("tcp://{$hostPort}", $code, $message, 5);
            if ($Socket === false) {
               throw new RuntimeException("connect failed: {$code} {$message}");
            }
            $Sockets[] = $Socket;
         }
         foreach ($Sockets as $Socket) {
            fwrite($Socket, "POST /mcp HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nX-Route: burst\r\nX-User: burst\r\nContent-Type: application/json\r\nAccept: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}");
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

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Race, $Drop, $Shrink, $Fail, $Refuse, $Burst): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Race, $Drop, $Shrink, $Fail, $Refuse, $Burst): Response {
         $Request->identity = $Request->Header->get('X-User');
         $Transport = match ($Request->Header->get('X-Route')) {
            'race' => $Race,
            'drop' => $Drop,
            'shrink' => $Shrink,
            'fail' => $Fail,
            'refuse' => $Refuse,
            default => $Burst
         };

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'a competing mint between the read and the write: both ids listed, in landing order, both live',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['race'] ?? null)
         ->to->be([200, true, 200, true])
         ->assert();

      yield new Assertion(
         description: 'a mint landing during a DELETE stays listed: the DELETE loses its compare-and-swap',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['drop'] ?? null)
         ->to->be([204, null, true, 200, 404, true])
         ->assert();

      yield new Assertion(
         description: 'a session the mint ended is not listed again when a DELETE makes its write retry',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['shrink'] ?? null)
         ->to->be([200, null, true, 404, 404, 200])
         ->assert();

      yield new Assertion(
         description: 'a store that fails the index read answers 503 with no session id',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['fail'] ?? null)
         ->to->be([503, false])
         ->assert();

      yield new Assertion(
         description: 'a refused index write answers 503 with no session id and deletes the new record',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['refuse'] ?? null)
         ->to->be([503, false, true, false])
         ->assert();

      yield new Assertion(
         description: 'a burst of initializes across both workers leaves at most two live sessions — two once two were served',
         fallback: "Failed — {$evidence}"
      )
         ->expect([($A['burst'] ?? [false])[0], ($A['burst'] ?? [false, ['none']])[1]])
         ->to->be([true, []])
         ->assert();
   })
);
