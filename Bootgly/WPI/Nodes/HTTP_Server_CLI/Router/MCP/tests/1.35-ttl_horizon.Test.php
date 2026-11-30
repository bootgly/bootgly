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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Construction of the session TTL's ceiling: a `TTL` above `Cache::HORIZON`
 * minus the session index's margin (5 s) is an `InvalidArgumentException` at
 * boot — the index's TTL (`TTL` plus that margin) must fit `Cache::HORIZON`,
 * or it would be cut there, or overflow to a float every Cache write
 * rejects. The ceiling itself is kept as given.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
};
$Refuse = static function (Closure $Build): string {
   try {
      $Build();
   }
   catch (InvalidArgumentException) {
      return 'refused';
   }

   return 'built';
};
$Cache = new Cache(['driver' => 'memory']);
$Probe->answers['past'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, TTL: Cache::HORIZON - 4, sessions: 2));
$Probe->answers['horizon'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, TTL: Cache::HORIZON, sessions: 2));
$Probe->answers['max'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, TTL: PHP_INT_MAX, sessions: 2));
$Horizon = new MCP($Server, Cache: $Cache, TTL: Cache::HORIZON - 5, sessions: 2);
$Probe->answers['ceiling'] = $Horizon->TTL;


return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex): string {
      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Horizon): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Horizon): Response {
         return $Horizon($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode($A);

      yield new Assertion(
         description: 'a TTL above Cache::HORIZON minus the index margin is refused',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['past'], $A['horizon'], $A['max']])
         ->to->be(['refused', 'refused', 'refused'])
         ->assert();

      yield new Assertion(
         description: 'a TTL of exactly Cache::HORIZON minus the index margin is kept as given',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['ceiling'])
         ->to->be(Cache::HORIZON - 5)
         ->assert();
   })
);
