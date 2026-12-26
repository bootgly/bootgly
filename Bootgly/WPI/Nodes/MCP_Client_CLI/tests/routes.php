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


use const DELETE;
use const GET;
use const POST;
use function array_filter;
use function array_values;
use function json_encode;
use function str_starts_with;
use Closure;
use Generator;
use LogicException;
use Throwable;

use Bootgly\ABI\IO\Resolver;
use Bootgly\ABI\IO\Resolver\Scopes;
use Bootgly\ABI\Resources\Cache;
use Bootgly\API\RPC;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication\Bearer;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


/**
 * The routes of the MCP HTTP client suite — the same in every case, so the
 * production transport (which never sends `X-Bootgly-Test`) reaches them
 * whichever case's handler answers:
 * - `/off`, `/on`: Bootgly's MCP transport, stateless switch off and on;
 * - `/auth`: the same (switch off) behind the deferring `Authentication`
 *   (`Bearer tok-good`);
 * - `GET /proxy?to=on|off`: a request handler calling `/on` or `/off` through
 *   the client, inside `defer()`, with the deferral's `Response`;
 * - `GET /own`: a client built inside `defer()` without the `Response`;
 * - `GET /park?port=N&path=P`: one client kept across requests, calling the fake
 *   server on port `N`, path `P` (a held answer): a second request while the first is
 *   parked uses it from another deferred context.
 *
 * @return array{0:\Closure,1:int} The response closure and the port.
 */

// !
$port = 8116;
$Build = static fn (bool $stateless): RPC\MCP => new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static fn (string $name, array $arguments, mixed $context): array => [
      'content' => [['type' => 'text', 'text' => (string) json_encode([$name, $arguments])]],
      'isError' => false
   ],
   stateless: $stateless
);
$Off = new MCP($Build(false), Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(Segments::CLIENT), 'size' => 1_048_576, 'prefix' => 'mcp-client-off:']));
$On = new MCP($Build(true), Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(Segments::CLIENT), 'size' => 1_048_576, 'prefix' => 'mcp-client-on:']));
$Auth = new MCP($Build(false), Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(Segments::CLIENT), 'size' => 1_048_576, 'prefix' => 'mcp-client-auth:']));
$Authentication = new Authentication(new Authenticating(new Bearer(
   Resolver: static fn (string $token, Request $Request): mixed => $token === 'tok-good' ? 'alice' : null,
   metadata: 'https://rs.example/.well-known/oauth-protected-resource'
)), deferred: true);
$Shared = new class {
   public null|MCP_Client $Client = null;
};

// :
return [
   static function (Request $Request, Response $Response, Router $Router) use ($port, $Off, $On, $Auth, $Authentication, $Shared): Generator {
      yield $Router->route('/off', static fn (Request $Request, Response $Response): Response => $Off($Request, $Response), [GET, POST, DELETE]);
      yield $Router->route('/on', static fn (Request $Request, Response $Response): Response => $On($Request, $Response), [GET, POST, DELETE]);
      yield $Router->route('/auth', static fn (Request $Request, Response $Response): Response => $Auth($Request, $Response), [GET, POST, DELETE], middlewares: [$Authentication]);

      yield $Router->route('/proxy', static function (Request $Request, Response $Response) use ($port): Response {
         $to = $Request->queries['to'] ?? 'on';

         return $Response->defer(static function (Response $Response) use ($port, $to): void {
            try {
               $Client = new MCP_Client(new MCP_Client_CLI("http://127.0.0.1:{$port}/{$to}", timeout: 5, Response: $Response), 'Proxy', '1');
               $result = $Client->call('echo', ['via' => 'proxy']);
               $Client->close();
               $Response->JSON->send(['revision' => $Client->revision, 'text' => $result['content'][0]['text'] ?? null]);
            }
            catch (Throwable $Throwable) {
               $Response->JSON->send(['error' => $Throwable::class . ": {$Throwable->getMessage()}"]);
            }
         });
      }, [GET]);

      yield $Router->route('/own', static function (Request $Request, Response $Response) use ($port): Response {
         return $Response->defer(static function (Response $Response) use ($port): void {
            try {
               new MCP_Client_CLI("http://127.0.0.1:{$port}/on");
               $Response->JSON->send(['refused' => false]);
            }
            catch (LogicException) {
               $Response->JSON->send(['refused' => true]);
            }
         });
      }, [GET]);

      yield $Router->route('/park', static function (Request $Request, Response $Response) use ($Shared): Response {
         $fake = (int) ($Request->queries['port'] ?? 0);
         $path = (string) ($Request->queries['path'] ?? '/mcp');

         return $Response->defer(static function (Response $Response) use ($Shared, $fake, $path): void {
            try {
               $Shared->Client ??= new MCP_Client(new MCP_Client_CLI("http://127.0.0.1:{$fake}{$path}", timeout: 5, Response: $Response), 'Park', '1');
               $result = $Shared->Client->call('slow');
               $Response->JSON->send(['text' => $result['content'][0]['text'] ?? null]);
            }
            catch (Throwable $Throwable) {
               $Response->JSON->send(['error' => $Throwable::class]);
            }
         });
      }, [GET]);

      yield $Router->route('/ping', static fn (Request $Request, Response $Response): Response => $Response->JSON->send(['pong' => true]), [GET]);

      yield $Router->route('/stream-proxy', static function (Request $Request, Response $Response): Response {
         $fake = (int) ($Request->queries['port'] ?? 0);
         $rawPath = (string) ($Request->queries['path'] ?? '/mcp');
         $path = str_starts_with($rawPath, '/') ? $rawPath : '/mcp';

         return $Response->defer(static function (Response $Response) use ($fake, $path): void {
            try {
               $Client = new MCP_Client(new MCP_Client_CLI("http://127.0.0.1:{$fake}{$path}", timeout: 5, Response: $Response), 'StreamProxy', '1');
               $result = $Client->call('streamed');
               $Client->close();
               $Response->JSON->send(['text' => $result['content'][0]['text'] ?? null]);
            }
            catch (Throwable $Throwable) {
               $Response->JSON->send(['error' => $Throwable::class . ": {$Throwable->getMessage()}"]);
            }
         });
      }, [GET]);

      yield $Router->route('/stream-proxy-pre', static function (Request $Request, Response $Response): Response {
         $fake = (int) ($Request->queries['port'] ?? 0);
         $rawPath = (string) ($Request->queries['path'] ?? '/mcp');
         $path = str_starts_with($rawPath, '/') ? $rawPath : '/mcp';
         // ! Construct MCP_Client_CLI BEFORE defer() to verify WPI->Response->sleep() targets live forked Response
         $Client = new MCP_Client(new MCP_Client_CLI("http://127.0.0.1:{$fake}{$path}", timeout: 5, Response: $Response), 'StreamPre', '1');

         return $Response->defer(static function (Response $Response) use ($Client): void {
            try {
               $result = $Client->call('streamed_pre');
               $Client->close();
               $Response->JSON->send(['text' => $result['content'][0]['text'] ?? null]);
            }
            catch (Throwable $Throwable) {
               $Response->JSON->send(['error' => $Throwable::class . ": {$Throwable->getMessage()}"]);
            }
         });
      }, [GET]);

      yield $Router->route('/proxy-vet', static function (Request $Request, Response $Response): Response {
         $fake = (int) ($Request->queries['port'] ?? 0);
         $rawPath = (string) ($Request->queries['path'] ?? '/mcp');
         $path = str_starts_with($rawPath, '/') ? $rawPath : '/mcp';

         return $Response->defer(static function (Response $Response) use ($fake, $path): void {
            $DNS = new DNS_Client_CLI();
            $seen = [];
            try {
               $Transport = new MCP_Client_CLI(
                  "http://127.0.0.1:{$fake}{$path}",
                  timeout: 3,
                  connectTimeout: 1,
                  Resolution: static function (
                     string $host,
                     null|Closure $Wait,
                     null|int $deadline,
                     object $Reactor,
                     int $targetPort
                  ) use ($DNS, &$seen): array {
                     $seen[] = [$host, $targetPort];

                     return array_values(array_filter(
                        $DNS->resolve($host, $Wait, $deadline, $Reactor, $targetPort),
                        static fn (string $address): bool => Resolver::classify($address) === Scopes::Public
                     ));
                  },
                  Response: $Response,
                  resolveLiterals: true
               );
               $Client = new MCP_Client($Transport, 'ProxyVet', '1');
               $Client->list();
               $Response->JSON->send(['refused' => false, 'seen' => $seen]);
            }
            catch (MCP_Client\Failure $Failure) {
               $Response->JSON->send(['refused' => true, 'kind' => $Failure->kind->name, 'seen' => $seen]);
            }
            catch (Throwable $Throwable) {
               $Response->JSON->send(['error' => $Throwable::class . ": {$Throwable->getMessage()}", 'seen' => $seen]);
            }
         });
      }, [GET]);
   },
   $port
];
