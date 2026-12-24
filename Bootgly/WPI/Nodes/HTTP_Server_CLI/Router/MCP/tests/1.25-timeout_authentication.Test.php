<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;

use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Bearer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred\Sealer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * `timeout` behind the deferring `Authentication`: with `timeout: 3` the
 * transport hands off to a nested deferral bounded by it — a tool parked 2 s
 * completes past the 1 s server default, one parked 5 s is answered `-32001`
 * after 3 s, and the tool sees the guard's identity on a second snapshot.
 * With `timeout: 0` the transport keeps the inline run (the tool's Request is
 * the guard's snapshot itself) under the server default. The guard's
 * `Set-Cookie` and a `Sealing` middleware's header reach the handed-off
 * answer, its overrun and a memory-budget `503`; a header a non-`Sealing`
 * middleware sets after `$next` reaches only the inline answer.
 */
$Seen = new class {
   public int $id = 0;
};
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [
      ['name' => 'who', 'inputSchema' => ['type' => 'object']],
      ['name' => 'park', 'inputSchema' => ['type' => 'object']]
   ],
   Caller: static function (string $name, array $arguments, mixed $context) use ($Seen): array {
      $WPI = WPI;
      // @ A tool that awaits I/O for the given seconds
      $until = microtime(true) + (float) ($arguments['seconds'] ?? 0);
      while (microtime(true) < $until) {
         $WPI->Response->wait();
      }

      return [
         'content' => [['type' => 'text', 'text' => (string) json_encode([
            'identity' => $context instanceof Request ? $context->identity : null,
            'guarded' => is_object($context) && spl_object_id($context) === $Seen->id
         ])]],
         'isError' => false
      ];
   }
);
$Handoff = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.25-handoff:']), timeout: 3);
$Inline = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.25-inline:']));
$Bearer = new Bearer(
   Resolver: static function (string $token, Request $Request) use ($Seen): mixed {
      // @ The lookup suspends, as a database query does, and the guard emits a cookie
      $WPI = WPI;
      $WPI->Response->wait();
      $WPI->Response->Header->queue('Set-Cookie', 'guard=1; Path=/');
      $Seen->id = spl_object_id($Request);

      return ['tok-alice' => 'alice'][$token] ?? null;
   }
);
$Authentication = new Authentication(new Authenticating($Bearer), deferred: true);
// ! The server default, for this route only — restored after it
$Harness = new class implements Middleware {
   public function process (object $Request, object $Response, Closure $Next): object
   {
      $saved = Response::$deferredTimeout;
      Response::$deferredTimeout = 1;
      try {
         return $Next($Request, $Response);
      }
      finally {
         Response::$deferredTimeout = $saved;
      }
   }
};
// ! A decoration after `$next` from a middleware that is not `Sealing`
$Decorator = new class implements Middleware {
   public function process (object $Request, object $Response, Closure $Next): object
   {
      $Result = $Next($Request, $Response);
      if ($Result instanceof Response) {
         $Result->Header->set('X-Decorated', 'yes');
      }

      return $Result;
   }
};
// ! A worker memory budget no second snapshot fits in, inside the guard's deferral
$Budget = new class implements Middleware {
   public function process (object $Request, object $Response, Closure $Next): object
   {
      if ($Request instanceof Request === false || $Request->Header->get('X-Budget') !== 'none') {
         return $Next($Request, $Response);
      }
      $saved = Bodies::$maxWorkerBodySize;
      Bodies::$maxWorkerBodySize = 0;
      try {
         return $Next($Request, $Response);
      }
      finally {
         Bodies::$maxWorkerBodySize = $saved;
      }
   }
};
$Stamp = new Sealer('mcp');
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $initialize = (string) json_encode([
         'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
         'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
      ]);
      $Post = static function (string $route, string $body, array $headers = []) use ($hostPort, $testIndex): array {
         $start = hrtime(true);
         $Answer = Client::exchange(
            $hostPort,
            $testIndex,
            'POST',
            $headers + [
               'Content-Type' => 'application/json',
               'Accept' => 'application/json',
               'Authorization' => 'Bearer tok-alice',
               'X-Route' => $route
            ],
            $body,
            timeout: 6.0
         );
         $Answer['elapsed'] = round((hrtime(true) - $start) / 1e9, 2);
         $Answer['json'] = json_decode($Answer['body'], true);

         return $Answer;
      };
      // @ One call: [status, outcome (-32001 / decoded result), elapsed, cookie, sealed, decorated]
      $Call = static function (string $route, string $session, string $tool, float $seconds) use ($Post): array {
         $Answer = $Post($route, (string) json_encode([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => ['seconds' => $seconds]]
         ]), ['Mcp-Session-Id' => $session]);
         $JSON = $Answer['json'];
         $text = is_array($JSON) ? ($JSON['result']['content'][0]['text'] ?? null) : null;
         $outcome = is_array($JSON) && isSet($JSON['error']) ? $JSON['error']['code'] : json_decode(is_string($text) ? $text : '', true);
         $headers = $Answer['headers'];

         return [
            $Answer['code'],
            $outcome,
            $Answer['elapsed'],
            str_contains((string) ($headers['set-cookie'] ?? ''), 'guard=1'),
            $headers['x-sealed-mcp'] ?? null,
            $headers['x-decorated'] ?? null
         ];
      };
      try {
         $A = [];
         foreach (['handoff', 'inline'] as $route) {
            $Init = $Post($route, $initialize);
            $session = $Init['headers']['mcp-session-id'] ?? '';
            $A["{$route}-init"] = [$Init['code'], $session !== ''];
            $A["{$route}-who"] = $Call($route, $session, 'who', 0.0);
            $A["{$route}-within"] = $Call($route, $session, 'park', 2.0);
            if ($route === 'handoff') {
               $A["{$route}-past"] = $Call($route, $session, 'park', 5.0);
            }
         }
         $Refused = $Post('handoff', $initialize, ['X-Budget' => 'none']);
         $A['budget'] = [
            $Refused['code'],
            str_contains((string) ($Refused['headers']['set-cookie'] ?? ''), 'guard=1'),
            isSet($Refused['headers']['mcp-session-id'])
         ];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Handoff, $Inline, $Harness, $Authentication, $Stamp, $Decorator, $Budget): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Handoff, $Inline): Response {
         $Transport = $Request->Header->get('X-Route') === 'inline' ? $Inline : $Handoff;

         return $Transport($Request, $Response);
      }, [GET, POST, DELETE], middlewares: [$Harness, $Authentication, $Stamp, $Decorator, $Budget]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);
      $Pick = static fn (string $key, int $index): mixed => ($A[$key] ?? [])[$index] ?? null;

      yield new Assertion(
         description: 'both routes open a session behind the guard',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['handoff-init'] ?? null, $A['inline-init'] ?? null])
         ->to->be([[200, true], [200, true]])
         ->assert();

      yield new Assertion(
         description: 'handed off: the tool sees the guard\'s identity on a second snapshot',
         fallback: "Failed — {$evidence}"
      )
         ->expect($Pick('handoff-who', 1))
         ->to->be(['identity' => 'alice', 'guarded' => false])
         ->assert();

      yield new Assertion(
         description: 'handed off: 2 s completes past the 1 s server default; 5 s is -32001 after 3 s',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $Pick('handoff-within', 0),
            $Pick('handoff-within', 1),
            $Pick('handoff-past', 0),
            $Pick('handoff-past', 1),
            ($Pick('handoff-past', 2) ?? 0) >= 3.0 && ($Pick('handoff-past', 2) ?? 9) < 4.5
         ])
         ->to->be([200, ['identity' => 'alice', 'guarded' => false], 200, -32001, true])
         ->assert();

      yield new Assertion(
         description: 'timeout: 0 keeps the inline run on the guard\'s snapshot, bounded by the server default',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $Pick('inline-who', 1),
            $Pick('inline-within', 1),
            ($Pick('inline-within', 2) ?? 0) >= 1.0 && ($Pick('inline-within', 2) ?? 9) < 1.9
         ])
         ->to->be([['identity' => 'alice', 'guarded' => true], -32001, true])
         ->assert();

      yield new Assertion(
         description: 'the guard\'s Set-Cookie and the Sealing header reach the handed-off 200 and its overrun',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $Pick('handoff-within', 3),
            $Pick('handoff-within', 4),
            $Pick('handoff-past', 3),
            $Pick('handoff-past', 4)
         ])
         ->to->be([true, '200', true, '200'])
         ->assert();

      yield new Assertion(
         description: 'a non-Sealing header set after $next reaches only the inline answer',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$Pick('handoff-within', 5), $Pick('inline-who', 5)])
         ->to->be([null, 'yes'])
         ->assert();

      yield new Assertion(
         description: 'a second snapshot the memory budget refuses is answered 503 with the guard\'s cookie, no session',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['budget'] ?? null)
         ->to->be([503, true, false])
         ->assert();
   })
);
