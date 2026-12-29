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
 * An int identity and the string of its digits are two principals: a session
 * opened by the user whose id is the int `7` is not resumed by the request
 * whose identity is the string `"7"` (another guard, another user table), and
 * the other way round; each still resumes its own.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [],
   Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => [], 'isError' => false]
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.31:']));
$Probe = new class {
   /** @var array<string,int> */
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
      try {
         $Int = Client::call($hostPort, $testIndex, $initialize, ['X-Type' => 'int'])['headers']['mcp-session-id'] ?? '';
         $String = Client::call($hostPort, $testIndex, $initialize, ['X-Type' => 'string'])['headers']['mcp-session-id'] ?? '';
         foreach (['int' => $Int, 'string' => $String] as $opener => $session) {
            foreach (['int', 'string'] as $user) {
               $Probe->answers["{$opener}→{$user}"] = Client::call($hostPort, $testIndex, $list, ['X-Type' => $user, 'Mcp-Session-Id' => $session])['code'];
            }
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport): Response {
         $Request->identity = $Request->Header->get('X-Type') === 'int' ? 7 : '7';

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $Probe->answers]);

      yield new Assertion(
         description: 'The int 7 and the string "7" are two principals: neither resumes the other\'s session',
         fallback: "A session crossed identity types: {$evidence}"
      )
         ->expect([$Probe->answers['int→string'] ?? null, $Probe->answers['string→int'] ?? null])
         ->to->be([404, 404])
         ->assert();

      yield new Assertion(
         description: 'Each identity type still resumes its own session',
         fallback: "A session was refused to its own principal: {$evidence}"
      )
         ->expect([$Probe->answers['int→int'] ?? null, $Probe->answers['string→string'] ?? null])
         ->to->be([200, 200])
         ->assert();
   })
);
