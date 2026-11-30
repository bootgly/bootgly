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


use function array_map;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function str_contains;
use function var_dump;
use Generator;
use InvalidArgumentException;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * The token hook is asked once per HTTP request — the probe, `initialize`,
 * each notification and call, the `DELETE` — and its token sent as
 * `Authorization: Bearer`, never reused; a null token sends none. The token
 * and the URL's userinfo stay out of `var_dump`, `print_r` and `Dumper` of
 * the transport (its hook capturing the secret) and of a `Failure`; the
 * userinfo is never sent. A `401` surfaces its `WWW-Authenticate`. An
 * application `Resolution` closure picks the address dialed. The endpoint
 * and the timeouts are checked at construction.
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
      $A = [];
      $Fakes = [];
      try {
         Fake::prime($hostPort, $testIndex);
         $legacy = [
            Fake::refuse(404, -32601, 'Method not found'),
            Fake::answer('{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => 's']),
            ['status' => 202, 'headers' => [], 'body' => ''],
            Fake::answer('{"content":[]}'),
            Fake::answer('{"content":[]}'),
            ['status' => 200, 'headers' => [], 'body' => '']
         ];
         $Authorizations = static fn (array $Requests): array => array_map(static fn (array $Request): null|string => $Request['headers']['authorization'] ?? null, $Requests);

         // @ Once per request, never reused
         $asked = 0;
         $Fake = $Fakes[] = Fake::start($legacy);
         $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, Token: static function () use (&$asked): string {
            return 'tok-' . ++$asked;
         }, timeout: 3), 'App', '1');
         $Client->call('echo');
         $Client->call('echo');
         $Client->close();
         $Requests = $Fake->stop();
         $A['once per request'] = [$asked, Fake::trace($Requests), $Authorizations($Requests)];

         // @ A null token: none sent
         $Fake = $Fakes[] = Fake::start($legacy);
         $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, Token: static fn (): null|string => null, timeout: 3), 'App', '1');
         $Client->call('echo');
         $A['null token'] = $Authorizations($Fake->stop());

         // @ The secrets out of the dumps; the userinfo never sent
         $secret = 'sk-bootgly-live-7f3a';
         $Fake = $Fakes[] = Fake::start([['status' => 401, 'headers' => ['WWW-Authenticate' => 'Bearer error="invalid_token", resource_metadata="https://rs.example/m"'], 'body' => '']]);
         $Transport = new MCP_Client_CLI(
            "http://ann:pw-bootgly-9c1e@127.0.0.1:{$Fake->port}{$Fake->path}",
            Token: static fn (): string => $secret,
            timeout: 3
         );
         $TLS = new MCP_Client_CLI('https://127.0.0.1:1/mcp', secure: ['passphrase' => 'pp-bootgly-41d0']);
         // ! A legacy session id held by the transport and by its client
         (fn () => $this->session = 'sid-bootgly-7a2f')->call($TLS);
         $Holder = new MCP_Client($TLS, 'App', '1');
         (fn () => $this->session = 'sid-bootgly-c3e9')->call($Holder);
         $Failure = null;
         try {
            (new MCP_Client($Transport, 'App', '1'))->call('echo');
         }
         catch (Failure $Caught) {
            $Failure = $Caught;
         }
         $Requests = $Fake->stop();
         $Dumper = new Dumper('plain');
         ob_start();
         var_dump($Transport);
         print_r($Transport);
         var_dump($Failure);
         print_r($Failure);
         var_dump($TLS);
         print_r($TLS);
         var_dump($Holder);
         print_r($Holder);
         echo $Failure?->getTraceAsString();
         $dump = ob_get_clean() . $Dumper->dump($Transport) . $Dumper->dump($Failure) . $Dumper->dump($TLS) . $Dumper->dump($Holder);
         $A['dumps'] = [
            str_contains($dump, $secret),
            str_contains($dump, 'pw-bootgly-9c1e'),
            str_contains($dump, 'pp-bootgly-41d0'),
            str_contains($dump, 'sid-bootgly-7a2f') || str_contains($dump, 'sid-bootgly-c3e9'),
            $Transport->URL === "http://127.0.0.1:{$Fake->port}{$Fake->path}"
         ];
         $A['401'] = [$Failure?->kind->name, $Failure?->status, $Failure?->challenge, $Authorizations($Requests)];

         // @ The application's Resolution
         $Resolved = [];
         $Fake = $Fakes[] = Fake::start($legacy);
         $Client = new MCP_Client(new MCP_Client_CLI(
            "http://mcp.example.test:{$Fake->port}{$Fake->path}",
            timeout: 3,
            Resolution: static function (string $host, mixed ...$rest) use (&$Resolved): array {
               $Resolved[] = $host;

               return ['127.0.0.1'];
            }
         ), 'App', '1');
         $Client->call('echo');
         $Requests = $Fake->stop();
         $A['Resolution'] = [$Resolved !== [] && $Resolved[0] === 'mcp.example.test', Fake::trace($Requests)];

         // @@ The construction
         foreach ([
            'a relative URL' => static fn () => new MCP_Client_CLI('/mcp'),
            'an ftp URL' => static fn () => new MCP_Client_CLI('ftp://example.com/mcp'),
            'no URL' => static fn () => new MCP_Client_CLI(''),
            'a zero timeout' => static fn () => new MCP_Client_CLI('http://example.com/mcp', timeout: 0),
            'a negative connect timeout' => static fn () => new MCP_Client_CLI('http://example.com/mcp', connectTimeout: -1)
         ] as $case => $Build) {
            try {
               $Build();
               $A["construction: {$case}"] = 'accepted';
            }
            catch (InvalidArgumentException) {
               $A["construction: {$case}"] = 'refused';
            }
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         foreach ($Fakes as $Fake) {
            $Fake->stop();
         }
      }
      $Probe->answers = $A;

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: $Routes,

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      $Expected = [
         'the hook is asked once per request (probe, initialize, notification, calls, DELETE), each token sent once' => [
            $A['once per request'] ?? null,
            [6, ['server/discover', 'initialize', 'notifications/initialized', 'tools/call', 'tools/call', 'DELETE'],
               ['Bearer tok-1', 'Bearer tok-2', 'Bearer tok-3', 'Bearer tok-4', 'Bearer tok-5', 'Bearer tok-6']]
         ],
         'a null token sends no Authorization' => [$A['null token'] ?? null, [null, null, null, null]],
         'the token, the userinfo password, the TLS passphrase and the session id stay out of every dump and trace; the URL shown without the userinfo' => [$A['dumps'] ?? null, [false, false, false, false, true]],
         'a 401 surfaces the challenge; the userinfo is never sent' => [
            $A['401'] ?? null,
            ['Authentication', 401, 'Bearer error="invalid_token", resource_metadata="https://rs.example/m"', ['Bearer sk-bootgly-live-7f3a']]
         ],
         'the Resolution closure picks the address dialed' => [
            $A['Resolution'] ?? null,
            [true, ['server/discover', 'initialize', 'notifications/initialized', 'tools/call']]
         ]
      ];
      foreach (['a relative URL', 'an ftp URL', 'no URL', 'a zero timeout', 'a negative connect timeout'] as $case) {
         $Expected["construction: {$case} is refused"] = [$A["construction: {$case}"] ?? null, 'refused'];
      }
      foreach ($Expected as $description => [$actual, $value]) {
         yield new Assertion(
            description: $description,
            fallback: "Failed — {$evidence}"
         )
            ->expect($actual)
            ->to->be($value)
            ->assert();
      }
   })
);
