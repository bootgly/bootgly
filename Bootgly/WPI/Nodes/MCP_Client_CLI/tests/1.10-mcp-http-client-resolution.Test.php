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


use function array_filter;
use function array_values;
use function json_encode;
use function urlencode;
use Closure;
use Generator;
use Throwable;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * `MCP_Client_CLI` forwards `$resolveLiterals` alongside `$Resolution` on both
 * standalone and deferred (`Response:`) transports, passes the target `$port`
 * as the 5th argument to `$Resolution`, and leaves default literal behavior
 * unchanged when `resolveLiterals` is `false`.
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
         $DNS = new DNS_Client_CLI();

         $stateless = [
            Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}'),
            Fake::answer('{"resultType":"complete","tools":[{"name":"echo","inputSchema":{"type":"object"}}]}'),
         ];

         // @ 1. Default resolveLiterals is false: IP literal skips $Resolution; hostname passes $port as 5th arg
         $Fake = $Fakes[] = Fake::start($stateless);
         $defaultSeen = [];
         $DefaultTransport = new MCP_Client_CLI(
            $Fake->URL,
            timeout: 3,
            Resolution: static function (string $host, mixed ...$rest) use (&$defaultSeen): array {
               $defaultSeen[] = [$host, $rest[3] ?? null];

               return [];
            }
         );
         $DefaultClient = new MCP_Client($DefaultTransport, 'App', '1');
         $tools = $DefaultClient->list();
         $DefaultClient->close();
         $A['default_literal'] = [
            $DefaultTransport->resolveLiterals,
            $defaultSeen,
            $tools['tools'][0]['name'] ?? null,
            Fake::trace($Fake->stop())
         ];

         $Fake = $Fakes[] = Fake::start($stateless);
         $nameSeen = [];
         $NameClient = new MCP_Client(new MCP_Client_CLI(
            "http://mcp-port.example.test:{$Fake->port}{$Fake->path}",
            timeout: 3,
            Resolution: static function (
               string $host,
               null|Closure $Wait,
               null|int $deadline,
               object $Reactor,
               int $port
            ) use (&$nameSeen): array {
               $nameSeen[] = [$host, $port];

               return ['127.0.0.1'];
            }
         ), 'App', '1');
         $NameClient->list();
         $NameClient->close();
         $A['name_port'] = [
            $nameSeen,
            [['mcp-port.example.test', $Fake->port], ['mcp-port.example.test', $Fake->port]],
            Fake::trace($Fake->stop())
         ];

         // @ 2. Standalone resolveLiterals: true blocks IPv4 & bracketed IPv4-mapped IPv6 literals with 0 hits
         $Fake = $Fakes[] = Fake::start($stateless);
         $litSeen = [];
         $RefusedKind = null;
         $LitTransport = new MCP_Client_CLI(
            "http://127.0.0.1:{$Fake->port}{$Fake->path}",
            timeout: 2,
            connectTimeout: 1,
            Resolution: static function (
               string $host,
               null|Closure $Wait,
               null|int $deadline,
               object $Reactor,
               int $port
            ) use ($DNS, &$litSeen): array {
               $litSeen[] = [$host, $port];

               return array_values(array_filter(
                  $DNS->resolve($host, $Wait, $deadline, $Reactor, $port),
                  static fn (string $address): bool => Resolver::classify($address) === Scopes::Public
               ));
            },
            resolveLiterals: true
         );
         $LitClient = new MCP_Client($LitTransport, 'App', '1');
         try {
            $LitClient->list();
         }
         catch (Failure $Failure) {
            $RefusedKind = $Failure->kind;
         }
         $A['standalone_v4_refused'] = [
            $LitTransport->resolveLiterals,
            $RefusedKind === Kinds::Transport,
            $litSeen === [['127.0.0.1', $Fake->port]],
            Fake::trace($Fake->stop())
         ];

         $Fake = $Fakes[] = Fake::start($stateless);
         $mappedSeen = [];
         $MappedKind = null;
         $MappedClient = new MCP_Client(new MCP_Client_CLI(
            "http://[::ffff:127.0.0.1]:{$Fake->port}{$Fake->path}",
            timeout: 2,
            connectTimeout: 1,
            Resolution: static function (
               string $host,
               null|Closure $Wait,
               null|int $deadline,
               object $Reactor,
               int $port
            ) use ($DNS, &$mappedSeen): array {
               $mappedSeen[] = [$host, $port];

               return array_values(array_filter(
                  $DNS->resolve($host, $Wait, $deadline, $Reactor, $port),
                  static fn (string $address): bool => Resolver::classify($address) === Scopes::Public
               ));
            },
            resolveLiterals: true
         ), 'App', '1');
         try {
            $MappedClient->list();
         }
         catch (Failure $Failure) {
            $MappedKind = $Failure->kind;
         }
         $A['standalone_mapped_refused'] = [
            $MappedKind === Kinds::Transport,
            $mappedSeen === [['[::ffff:127.0.0.1]', $Fake->port]],
            Fake::trace($Fake->stop())
         ];

         // @ 3. Port policy refusal on a hostname blocks with 0 hits
         $Fake = $Fakes[] = Fake::start($stateless);
         $portRefusedSeen = [];
         $PortRefusedKind = null;
         $PortClient = new MCP_Client(new MCP_Client_CLI(
            "http://mcp-port.example.test:{$Fake->port}{$Fake->path}",
            timeout: 2,
            connectTimeout: 1,
            Resolution: static function (
               string $host,
               null|Closure $Wait,
               null|int $deadline,
               object $Reactor,
               int $port
            ) use (&$portRefusedSeen): array {
               $portRefusedSeen[] = [$host, $port];

               return $port === 443 ? ['127.0.0.1'] : [];
            },
            resolveLiterals: true
         ), 'App', '1');
         try {
            $PortClient->list();
         }
         catch (Failure $Failure) {
            $PortRefusedKind = $Failure->kind;
         }
         $A['port_refused'] = [
            $PortRefusedKind === Kinds::Transport,
            $portRefusedSeen === [['mcp-port.example.test', $Fake->port]],
            Fake::trace($Fake->stop())
         ];

         // @ 4. Explicitly allowed IP literal + port succeeds under resolveLiterals: true
         $Fake = $Fakes[] = Fake::start($stateless);
         $allowSeen = [];
         $AllowClient = new MCP_Client(new MCP_Client_CLI(
            "http://127.0.0.1:{$Fake->port}{$Fake->path}",
            timeout: 3,
            Resolution: static function (
               string $host,
               null|Closure $Wait,
               null|int $deadline,
               object $Reactor,
               int $port
            ) use ($DNS, $Fake, &$allowSeen): array {
               $allowSeen[] = [$host, $port];

               return $port === $Fake->port ? $DNS->resolve($host, $Wait, $deadline, $Reactor, $port) : [];
            },
            resolveLiterals: true
         ), 'App', '1');
         $allowedTools = $AllowClient->list();
         $AllowClient->close();
         $A['standalone_allowed'] = [
            $allowSeen === [['127.0.0.1', $Fake->port], ['127.0.0.1', $Fake->port]],
            $allowedTools['tools'][0]['name'] ?? null,
            Fake::trace($Fake->stop())
         ];

         // @ 5. Inside defer() with Response: resolveLiterals: true is forwarded to the embedded HTTP resource too
         $Fake = $Fakes[] = Fake::start($stateless);
         $Conn = Fake::send($hostPort, "/proxy-vet?port={$Fake->port}&path=" . urlencode($Fake->path));
         $Answer = Fake::receive($Conn);
         $A['deferred_refused'] = [
            $Answer['code'],
            $Answer['json'],
            $Fake->port,
            Fake::trace($Fake->stop())
         ];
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

      $deferred = $A['deferred_refused'] ?? [null, null, null, null];
      $Expected = [
         'default resolveLiterals=false skips $Resolution for IP literals' => [
            $A['default_literal'] ?? null,
            [false, [], 'echo', ['server/discover', 'tools/list']]
         ],
         'hostname resolution passes target port as 5th argument' => [
            [$A['name_port'][0] ?? null, $A['name_port'][2] ?? null],
            [$A['name_port'][1] ?? null, ['server/discover', 'tools/list']]
         ],
         'standalone resolveLiterals=true vets IPv4 literal and blocks with 0 server hits' => [
            $A['standalone_v4_refused'] ?? null,
            [true, true, true, []]
         ],
         'standalone resolveLiterals=true vets bracketed mapped IPv6 literal and blocks with 0 server hits' => [
            $A['standalone_mapped_refused'] ?? null,
            [true, true, []]
         ],
         'port policy refusal via 5th $port argument blocks with 0 server hits' => [
            $A['port_refused'] ?? null,
            [true, true, []]
         ],
         'explicitly vetted IP literal and port succeeds under resolveLiterals=true' => [
            $A['standalone_allowed'] ?? null,
            [true, 'echo', ['server/discover', 'tools/list']]
         ],
         'deferred MCP_Client_CLI forwards resolveLiterals=true and blocks loopback with 0 server hits' => [
            [$deferred[0], $deferred[1], $deferred[3]],
            [200, ['refused' => true, 'kind' => 'Transport', 'seen' => [['127.0.0.1', $deferred[2]]]], []]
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
