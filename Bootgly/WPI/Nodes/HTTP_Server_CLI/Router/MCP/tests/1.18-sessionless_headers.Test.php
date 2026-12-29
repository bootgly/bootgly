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
 * Sessionless headers, checked against the body before dispatch — each
 * refusal `400` with the request's id: `-32020` for `MCP-Protocol-Version`,
 * `Mcp-Method` or `Mcp-Name` missing, repeated, mismatched (case-sensitive)
 * or malformed (bad Base64, characters a header value may not carry);
 * `-32022` for a revision the server does not speak — a header alone naming
 * one without a session included; `-32602` for a `_meta` without the revision
 * or the client capabilities; `-32700`/`-32600` for a body that is not one
 * request; an echoed id keeps its JSON type. `Mcp-Name` in the exact-case
 * `=?base64?…?=` form is decoded; on a method that mirrors no name it is not
 * compared. A body that names the revision through a `\u` escape is still
 * read as sessionless. A message without an id must be a `notifications/*`
 * one (`-32600` otherwise, the method never run): it needs no header, but one
 * it sends must agree with its body, and its `_meta` must name a stateless
 * revision — answered `202` once accepted.
 */
$Runs = new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.18-runs:']);
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context) use ($Runs): array {
      $Runs->increment((string) ($arguments['tag'] ?? ''), 1, 60);

      return ['content' => [['type' => 'text', 'text' => $name]], 'isError' => false];
   },
   Resources: static fn (mixed $context): array => [['uri' => 'file:///a', 'name' => 'a']],
   Reader: static fn (string $URI, mixed $context): array => [['uri' => $URI, 'text' => 'A']],
   stateless: true
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.18:']));
$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   /** @var array<string,mixed> */
   public array $data = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $meta, $Runs): string {
      try {
         $A = [];
         $call = static fn (string $name = 'echo', array $override = []): array => [
            'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => [], '_meta' => $override + $meta]
         ];
         $list = ['jsonrpc' => '2.0', 'id' => 'L', 'method' => 'tools/list', 'params' => ['_meta' => $meta]];
         $headers = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'echo'];
         $Send = static function (array $message, array $headers) use ($hostPort, $testIndex): array {
            $Answer = Client::call($hostPort, $testIndex, $message, $headers);

            return [$Answer['code'], $Answer['json']['error']['code'] ?? null, $Answer['json']['id'] ?? null];
         };
         $Raw = static function (string $body, array $headers) use ($hostPort, $testIndex): array {
            $Answer = Client::exchange($hostPort, $testIndex, 'POST', ['Content-Type' => 'application/json', 'Accept' => 'application/json'] + $headers, $body);
            $JSON = json_decode($Answer['body'], true);

            return [$Answer['code'], $JSON['error']['code'] ?? null, $JSON['id'] ?? null];
         };
         $base64 = static function (string $value): string {
            $encoded = base64_encode($value);

            return "=?base64?{$encoded}?=";
         };
         $run = bin2hex(random_bytes(4));

         // # Accepted
         $A['plain'] = $Send($call(), $headers);
         $A['base64'] = $Send($call(), ['Mcp-Name' => $base64('echo')] + $headers);
         $A['non-ascii-base64'] = $Send($call('café'), ['Mcp-Name' => $base64('café')] + $headers);
         $A['read'] = $Send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/read', 'params' => ['uri' => 'file:///a', '_meta' => $meta]], [
            'Mcp-Method' => 'resources/read', 'Mcp-Name' => 'file:///a'
         ] + $headers);
         $A['name-not-mirrored'] = $Send($list, ['Mcp-Method' => 'tools/list', 'Mcp-Name' => 'whatever'] + $headers);

         // # MCP-Protocol-Version
         $A['version-missing'] = $Send($call(), ['Mcp-Method' => 'tools/call', 'Mcp-Name' => 'echo']);
         $A['version-mismatch'] = $Send($call(override: ['io.modelcontextprotocol/protocolVersion' => '2099-01-01']), $headers);
         $A['version-repeated'] = $Send($call(), ['MCP-Protocol-Version' => "2026-07-28\r\nMCP-Protocol-Version: 2026-07-28"] + $headers);
         $Unknown = Client::call($hostPort, $testIndex, ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/list'], ['MCP-Protocol-Version' => '2099-01-01', 'Mcp-Method' => 'tools/list']);
         $A['version-unknown-header'] = [$Unknown['code'], $Unknown['json']['error']['code'] ?? null, $Unknown['json']['id'] ?? null];
         $Probe->data = (array) ($Unknown['json']['error']['data'] ?? []);
         // (no `_meta`: the header alone chooses the path, so only its characters can refuse it)
         $A['version-non-ascii'] = $Send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list'], ['MCP-Protocol-Version' => '2026-07-28é', 'Mcp-Method' => 'tools/list']);
         $A['version-legacy-in-meta'] = $Send($call(override: ['io.modelcontextprotocol/protocolVersion' => '2025-11-25']), ['MCP-Protocol-Version' => '2025-11-25'] + $headers);

         // # _meta
         $A['meta-missing'] = $Send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list'], ['Mcp-Method' => 'tools/list'] + $headers);
         $A['capabilities-missing'] = $Send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28'
         ]]], ['Mcp-Method' => 'tools/list'] + $headers);
         $A['capabilities-list'] = $Send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/list', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => [1]
         ]]], ['Mcp-Method' => 'tools/list'] + $headers);

         // # Mcp-Method
         $A['method-missing'] = $Send($call(), ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Name' => 'echo']);
         $A['method-mismatch'] = $Send($call(), ['Mcp-Method' => 'tools/list'] + $headers);
         $A['method-case'] = $Send($call(), ['Mcp-Method' => 'Tools/call'] + $headers);
         $A['method-repeated'] = $Send($call(), ['Mcp-Method' => "tools/call\r\nMcp-Method: tools/call"] + $headers);
         $A['method-repeated-empty'] = $Send($call(), ['Mcp-Method' => "tools/call\r\nMcp-Method: "] + $headers);

         // # Mcp-Name
         $A['name-missing'] = $Send($call(), ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call']);
         $A['name-mismatch'] = $Send($call(), ['Mcp-Name' => 'other'] + $headers);
         $A['name-case'] = $Send($call(), ['Mcp-Name' => 'Echo'] + $headers);
         $A['name-repeated'] = $Send($call(), ['Mcp-Name' => "echo\r\nMcp-Name: echo"] + $headers);
         $A['name-bad-base64'] = $Send($call(), ['Mcp-Name' => '=?base64?!!!?='] + $headers);
         $A['name-sentinel-case'] = $Send($call(), ['Mcp-Name' => str_replace('=?base64?', '=?BASE64?', $base64('echo'))] + $headers);
         $A['name-raw-non-ascii'] = $Send($call('café'), ['Mcp-Name' => 'café'] + $headers);
         $A['read-mismatch'] = $Send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'resources/read', 'params' => ['uri' => 'file:///a', '_meta' => $meta]], [
            'Mcp-Method' => 'resources/read', 'Mcp-Name' => 'file:///b'
         ] + $headers);

         // # Not one request
         $A['not-json'] = $Raw('{nope', $headers);
         // (it names the revision, so the screen decodes it — and must still refuse it)
         $A['screened-not-json'] = $Raw('{"protocolVersion":', $headers);
         $A['batch'] = $Raw((string) json_encode([$call()]), $headers);

         // # The id and the body's era
         $A['id-float'] = $Send(['id' => 1.5] + $call(), ['Mcp-Name' => 'other'] + $headers);
         // (headerless: only a body read as sessionless is refused -32020)
         $escaped = str_replace('protocolVersion"', 'protocolVersio\\u006e"', (string) json_encode($call(), JSON_UNESCAPED_SLASHES));
         $A['escaped-key'] = $Raw($escaped, []);

         // # Without an id
         $tagged = static fn (string $method, string $tag, array $meta): array => [
            'jsonrpc' => '2.0', 'method' => $method,
            'params' => ['name' => 'echo', 'arguments' => ['tag' => "{$run}-{$tag}"]] + ($meta === [] ? [] : ['_meta' => $meta])
         ];
         $A['idless-call'] = $Send($tagged('tools/call', 'call', $meta), ['Mcp-Method' => 'notifications/initialized'] + $headers);
         $A['idless-session-era'] = $Send($tagged('tools/call', 'era', []), ['MCP-Protocol-Version' => '2026-07-28']);
         $A['idless-runs'] = [$Runs->fetch("{$run}-call"), $Runs->fetch("{$run}-era")];
         $notice = ['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => ['_meta' => $meta]];
         $A['notice'] = $Send($notice, []);
         $A['notice-headers'] = $Send($notice, ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'notifications/initialized']);
         $A['notice-method-mismatch'] = $Send($notice, ['Mcp-Method' => 'tools/call']);
         $A['notice-method-repeated'] = $Send($notice, ['Mcp-Method' => "notifications/initialized\r\nMcp-Method: notifications/initialized"]);
         $A['notice-version-mismatch'] = $Send($notice, ['MCP-Protocol-Version' => '2099-01-01']);
         $A['notice-meta-missing'] = $Send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['MCP-Protocol-Version' => '2026-07-28']);
         $A['notice-unsupported'] = $Send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => [
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2099-01-01'] + $meta
         ]], []);

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport): Response {
         return $Transport($Request, $Response);
      }, [GET, POST, DELETE]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A, 'data' => $Probe->data]);

      yield new Assertion(
         description: 'matching headers are served: plain, Base64 (non-ASCII included), a resource URI, a name on a method that mirrors none',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['plain'] ?? null, $A['base64'] ?? null, $A['non-ascii-base64'] ?? null, $A['read'] ?? null, $A['name-not-mirrored'] ?? null])
         ->to->be([[200, null, 7], [200, null, 7], [200, null, 7], [200, null, 7], [200, null, 'L']])
         ->assert();

      yield new Assertion(
         description: 'MCP-Protocol-Version missing, different from the body, repeated or not visible ASCII: 400 -32020',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['version-missing'] ?? null, $A['version-mismatch'] ?? null, $A['version-repeated'] ?? null, $A['version-non-ascii'] ?? null])
         ->to->be(array_fill(0, 4, [400, -32020, 7]))
         ->assert();

      yield new Assertion(
         description: 'an unknown revision in the header alone, without a session: 400 -32022 listing what is supported',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['version-unknown-header'] ?? null, $Probe->data])
         ->to->be([[400, -32022, 9], ['supported' => ['2026-07-28'], 'requested' => '2099-01-01']])
         ->assert();

      yield new Assertion(
         description: 'a session revision named in _meta: 400 -32022',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['version-legacy-in-meta'] ?? null)
         ->to->be([400, -32022, 7])
         ->assert();

      yield new Assertion(
         description: 'a stateless header with no revision, no capabilities or capabilities as a list in _meta: 400 -32602',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['meta-missing'] ?? null, $A['capabilities-missing'] ?? null, $A['capabilities-list'] ?? null])
         ->to->be(array_fill(0, 3, [400, -32602, 7]))
         ->assert();

      yield new Assertion(
         description: 'Mcp-Method missing, different, of another case or repeated (an empty repeat included): 400 -32020',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $A['method-missing'] ?? null, $A['method-mismatch'] ?? null, $A['method-case'] ?? null,
            $A['method-repeated'] ?? null, $A['method-repeated-empty'] ?? null
         ])
         ->to->be(array_fill(0, 5, [400, -32020, 7]))
         ->assert();

      yield new Assertion(
         description: 'Mcp-Name missing, different, of another case, repeated, bad Base64, wrong-case sentinel, raw non-ASCII: 400 -32020',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $A['name-missing'] ?? null, $A['name-mismatch'] ?? null, $A['name-case'] ?? null, $A['name-repeated'] ?? null,
            $A['name-bad-base64'] ?? null, $A['name-sentinel-case'] ?? null, $A['name-raw-non-ascii'] ?? null, $A['read-mismatch'] ?? null
         ])
         ->to->be(array_fill(0, 8, [400, -32020, 7]))
         ->assert();

      yield new Assertion(
         description: 'a body that is not JSON (screened or not) or not one request: 400 -32700 / -32600 without id',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['not-json'] ?? null, $A['screened-not-json'] ?? null, $A['batch'] ?? null])
         ->to->be([[400, -32700, null], [400, -32700, null], [400, -32600, null]])
         ->assert();

      yield new Assertion(
         description: 'a fractional id is echoed as sent; a revision key behind a \\u escape still reads the body as sessionless',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['id-float'] ?? null, $A['escaped-key'] ?? null])
         ->to->be([[400, -32020, 1.5], [400, -32020, 7]])
         ->assert();

      yield new Assertion(
         description: 'a call without an id — stateless or session-era — is refused 400 -32600 and never run',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['idless-call'] ?? null, $A['idless-session-era'] ?? null, $A['idless-runs'] ?? null])
         ->to->be([[400, -32600, null], [400, -32600, null], [null, null]])
         ->assert();

      yield new Assertion(
         description: 'a notification is accepted (202) without headers or with agreeing ones',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['notice'] ?? null, $A['notice-headers'] ?? null])
         ->to->be([[202, null, null], [202, null, null]])
         ->assert();

      yield new Assertion(
         description: 'a notification whose headers disagree or repeat: 400 -32020; without a stateless revision in _meta: -32602 / -32022',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $A['notice-method-mismatch'] ?? null, $A['notice-method-repeated'] ?? null, $A['notice-version-mismatch'] ?? null,
            $A['notice-meta-missing'] ?? null, $A['notice-unsupported'] ?? null
         ])
         ->to->be([[400, -32020, null], [400, -32020, null], [400, -32020, null], [400, -32602, null], [400, -32022, null]])
         ->assert();
   })
);
