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


use const PHP_BINARY;
use function fclose;
use function feof;
use function fread;
use function hrtime;
use function intdiv;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function stream_select;
use function stream_set_blocking;
use function trim;
use function usleep;
use Generator;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\Security\OAuth;
use Bootgly\API\Security\OAuth\Remote;
use Bootgly\API\Security\OAuth\Remote\Request;
use Bootgly\API\Security\OAuth\Stores\Memory;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


/**
 * Live end-to-end integration of `Bootgly\API\Security\OAuth` plugged directly
 * into `MCP_Client_CLI`'s `Token:` hook (`$OAuth->bind(...)`):
 * - initial `MCP_Client->call()` fails `Authentication` (`401`) carrying the
 *   RFC 9728 `WWW-Authenticate` challenge;
 * - `$OAuth->discover()` → `register()` → `authorize()` → `exchange()` obtains
 *   a PKCE `S256` resource-bound Bearer grant;
 * - subsequent `MCP_Client->call()` authenticates automatically via `bind()`;
 * - advancing the clock past the refresh leeway transparently refreshes the
 *   token on the next `MCP_Client->call()`;
 * - an `MCP_Client_CLI` targeting another resource NEVER receives Resource A's token.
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
      $Process = false;
      $pipes = [];
      try {
         $serverScript = __DIR__ . '/../../../../API/Security/OAuth/tests/server.php';
         $Process = proc_open([PHP_BINARY, $serverScript], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
         ], $pipes);
         if (is_resource($Process) === false) {
            throw new RuntimeException('Failed to spawn OAuth E2E server.');
         }
         stream_set_blocking($pipes[1], false);
         $line = '';
         $readDeadline = hrtime(true) + 5_000_000_000;
         while (hrtime(true) < $readDeadline && str_contains($line, "\n") === false) {
            $remaining = $readDeadline - hrtime(true);
            if ($remaining <= 0) {
               break;
            }
            $Read = [$pipes[1]];
            $Write = null;
            $Except = null;
            $ready = @stream_select($Read, $Write, $Except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1_000));
            if ($ready === false || $ready === 0) {
               break;
            }
            $chunk = @fread($pipes[1], 1024);
            if (is_string($chunk) && $chunk !== '') {
               $line .= $chunk;
            }
            else if (feof($pipes[1])) {
               break;
            }
         }
         $port = (int) trim($line);
         if ($port < 1) {
            throw new RuntimeException("OAuth E2E server did not report a valid port (script: {$serverScript}).");
         }
         $origin = "http://127.0.0.1:{$port}";
         $resourceA = "{$origin}/mcp-a";
         $resourceB = "{$origin}/mcp-b";
         $redirect = 'http://127.0.0.1:9998/callback';

         $Clock = new Clock(1_700_000_000);
         $Store = new Memory(insecure: true);
         $Remote = new Remote(insecure: true, private: true);
         $OAuth = new OAuth(Store: $Store, Remote: $Remote, Clock: $Clock, leeway: 15);

         // @ 1. First MCP call fails 401 Authentication and surfaces WWW-Authenticate
         $InitialClient = new MCP_Client(
            new MCP_Client_CLI($resourceA, Token: $OAuth->bind($resourceA), timeout: 3),
            'BootglyApp',
            '1.0.0'
         );
         $InitialFailure = null;
         try {
            $InitialClient->call('ping');
         }
         catch (Failure $Caught) {
            $InitialFailure = $Caught;
         }
         $A['401'] = [
            $InitialFailure?->kind === Kinds::Authentication,
            $InitialFailure?->status,
            $InitialFailure?->challenge !== null,
         ];

         // @ 2. Discover -> Register -> Authorize -> Exchange from the 401 challenge
         $Metadata = $OAuth->discover($resourceA, $InitialFailure?->challenge);
         $Registered = $OAuth->register($Metadata, redirects: [$redirect], name: 'BootglyApp');
         $Authorization = $OAuth->authorize($Metadata, $Registered, $redirect, $resourceA, scopes: ['tools:read']);
         $AuthorizeResponse = $Remote->send(new Request('GET', $Authorization->URI, follow: false));
         $Grant = $OAuth->exchange($Metadata, $Registered, $Authorization, (string) $AuthorizeResponse->read('Location'));

         // @ 3. Authenticated MCP call via `$OAuth->bind(...)` succeeds with Grant's token
         $Authenticated = new MCP_Client(
            new MCP_Client_CLI($resourceA, Token: $OAuth->bind($resourceA, $Metadata, $Registered), timeout: 3),
            'BootglyApp',
            '1.0.0'
         );
         $call1 = $Authenticated->call('ping');
         $token1 = $call1['structuredContent']['token'] ?? null;

         // @ 4. Advance clock into refresh leeway -> next MCP call refreshes transparently!
         $Clock->advance(50);
         $call2 = $Authenticated->call('ping');
         $token2 = $call2['structuredContent']['token'] ?? null;
         $A['authenticated'] = [
            $token1 === $Grant->access,
            $token2 !== null && $token2 !== $token1,
            ($call2['structuredContent']['resource'] ?? null) === $resourceA,
         ];

         // @ 5. Cross-resource MCP client for Resource B NEVER sends Resource A's token
         $OtherClient = new MCP_Client(
            new MCP_Client_CLI($resourceB, Token: $OAuth->bind($resourceB, $Metadata, $Registered), timeout: 3),
            'BootglyApp',
            '1.0.0'
         );
         $otherStatus = 0;
         try {
            $OtherClient->call('ping');
         }
         catch (Failure $Caught) {
            $otherStatus = $Caught->status;
         }
         $CheckB = $Remote->send(new Request('GET', $resourceB));
         $payloadB = json_decode($CheckB->body, true);
         $A['isolation'] = [
            $otherStatus === 401,
            ($payloadB['leaks'] ?? -1) === 0,
         ];
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         foreach ($pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         if (is_resource($Process)) {
            $deadline = hrtime(true) + 1_000_000_000;
            while (hrtime(true) < $deadline) {
               if (proc_get_status($Process)['running'] === false) {
                  break;
               }
               usleep(10_000);
            }
            if (proc_get_status($Process)['running']) {
               @proc_terminate($Process, 9);
            }
            @proc_close($Process);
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
         'first MCP call without token fails Authentication (401) and surfaces WWW-Authenticate challenge' => [
            $A['401'] ?? null,
            [true, 401, true],
         ],
         'MCP_Client_CLI authenticates via OAuth->bind() and refreshes proactively when leeway expires' => [
            $A['authenticated'] ?? null,
            [true, true, true],
         ],
         'MCP_Client_CLI targeting Resource B never receives Resource A token' => [
            $A['isolation'] ?? null,
            [true, true],
         ],
      ];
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
