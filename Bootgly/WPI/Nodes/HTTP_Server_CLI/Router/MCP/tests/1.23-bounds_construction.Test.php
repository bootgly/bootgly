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
 * Construction of the bounds: `timeout` must be a finite number of seconds,
 * `0` or more, and `sessions` not negative — each refusal is an
 * `InvalidArgumentException` at boot. Both are off (`0`) by default and kept
 * as given, publicly readable.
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
$Probe->answers['negative'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, timeout: -1));
$Probe->answers['NAN'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, timeout: NAN));
$Probe->answers['INF'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, timeout: INF));
$Probe->answers['sessions'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, sessions: -1));
$Probe->answers['zero'] = $Refuse(static fn () => new MCP($Server, Cache: $Cache, timeout: 0, sessions: 0));
$Default = new MCP($Server, Cache: $Cache);
$Bounded = new MCP($Server, Cache: $Cache, timeout: 2.5, sessions: 3);
$Probe->answers['defaults'] = [$Default->timeout, $Default->sessions];
$Probe->answers['values'] = [$Bounded->timeout, $Bounded->sessions];

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex): string {
      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Bounded): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Bounded): Response {
         return $Bounded($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode($A);

      yield new Assertion(
         description: 'a negative, NAN or infinite timeout and negative sessions are refused',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['negative'], $A['NAN'], $A['INF'], $A['sessions']])
         ->to->be(['refused', 'refused', 'refused', 'refused'])
         ->assert();

      yield new Assertion(
         description: 'both bounds are off by default and readable as given',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['zero'], $A['defaults'], $A['values']])
         ->to->be(['built', [0, 0], [2.5, 3]])
         ->assert();
   })
);
