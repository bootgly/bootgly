<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\MCP_Client_CLI\tests;


use function array_column;
use function json_encode;
use function str_contains;
use Generator;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * Both eras end to end over HTTP, against Bootgly's own MCP transport: with
 * the switch off the probe is refused and a session opens (and is deleted on
 * close); on, the requests go alone. Behind the deferring `Authentication`
 * the token hook's token opens the session; a wrong or missing one fails
 * with the challenge. From a request handler, inside `defer()` with its
 * `Response`, the client calls both eras on the worker reactor; built there
 * without the `Response` it is refused.
 */
[$Routes] = require __DIR__ . '/routes.php';
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $A = [];
         Fake::prime($hostPort, $testIndex);

         // @@ The eras, from a command
         foreach (['off' => 'legacy', 'on' => 'stateless'] as $path => $era) {
            $Client = new MCP_Client(new MCP_Client_CLI("http://{$hostPort}/{$path}", timeout: 5), 'App', '1');
            $tools = array_column($Client->walk(), 'name');
            $result = $Client->call('echo', ['a' => 1]);
            $A[$era] = [$Client->revision, $Client->stateless, $tools, $result['content'][0]['text'] ?? null];
            $Client->close();
         }

         // @@ Behind the deferring Authentication
         foreach (['good' => 'tok-good', 'wrong' => 'tok-bad', 'missing' => null] as $case => $token) {
            try {
               $Client = new MCP_Client(new MCP_Client_CLI("http://{$hostPort}/auth", Token: static fn (): null|string => $token, timeout: 5), 'App', '1');
               $result = $Client->call('echo', ['b' => 2]);
               $A["auth-{$case}"] = [$Client->revision, $result['content'][0]['text'] ?? null];
               $Client->close();
            }
            catch (Failure $Failure) {
               $A["auth-{$case}"] = [$Failure->kind->name, $Failure->status, str_contains((string) $Failure->challenge, 'resource_metadata="https://rs.example/.well-known/oauth-protected-resource"')];
            }
         }

         // @@ From a request handler
         foreach (['off', 'on'] as $to) {
            $Answer = Fake::receive(Fake::send($hostPort, "/proxy?to={$to}"));
            $A["proxy-{$to}"] = [$Answer['code'], $Answer['json']];
         }
         $Answer = Fake::receive(Fake::send($hostPort, '/own'));
         $A['own'] = [$Answer['code'], $Answer['json']];

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: $Routes,

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'legacy: initialize, the tools listed and called',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['legacy'] ?? null)
         ->to->be(['2025-11-25', false, ['echo'], '["echo",{"a":1}]'])
         ->assert();

      yield new Assertion(
         description: 'stateless: discovered, the tools listed and called without a session',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['stateless'] ?? null)
         ->to->be(['2026-07-28', true, ['echo'], '["echo",{"a":1}]'])
         ->assert();

      yield new Assertion(
         description: 'behind the deferring Authentication, the hook\'s token opens the session',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['auth-good'] ?? null)
         ->to->be(['2025-11-25', '["echo",{"b":2}]'])
         ->assert();

      yield new Assertion(
         description: 'a wrong token: Authentication failure, 401, the challenge with its resource_metadata',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['auth-wrong'] ?? null)
         ->to->be(['Authentication', 401, true])
         ->assert();

      yield new Assertion(
         description: 'no token: Authentication failure, 401, the challenge',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['auth-missing'] ?? null)
         ->to->be(['Authentication', 401, true])
         ->assert();

      yield new Assertion(
         description: 'a request handler calls the legacy era inside defer()',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['proxy-off'] ?? null)
         ->to->be([200, ['revision' => '2025-11-25', 'text' => '["echo",{"via":"proxy"}]']])
         ->assert();

      yield new Assertion(
         description: 'a request handler calls the stateless era inside defer()',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['proxy-on'] ?? null)
         ->to->be([200, ['revision' => '2026-07-28', 'text' => '["echo",{"via":"proxy"}]']])
         ->assert();

      yield new Assertion(
         description: 'a client built inside defer() without the Response is refused',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['own'] ?? null)
         ->to->be([200, ['refused' => true]])
         ->assert();
   })
);
