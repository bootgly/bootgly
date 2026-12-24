<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Project and effective-UID isolation for `Router\MCP`: default session and
 * sweep-stamp stores derive distinct SysV segment keys from
 * `Context::identify()` and `posix_geteuid()`, qualify prefixes via
 * `Context::qualify('mcp:')`, and reject session IDs minted by another project.
 */
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'echo', 'inputSchema' => ['type' => 'object']]],
   Caller: static fn (string $name, array $arguments, mixed $context): array => [
      'content' => [['type' => 'text', 'text' => 'ok']],
      'isError' => false
   ]
);
$initialize = [
   'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
   'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'spec', 'version' => '1']]
];
$list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];

$suffix = bin2hex(random_bytes(8));
$projectA = "Alpha~MCP_{$suffix}";
$projectB = "Beta~MCP_{$suffix}";
$EUID = function_exists('posix_geteuid') === true ? (string) posix_geteuid() : '';

$CacheProperty = new ReflectionProperty(MCP::class, 'Cache');
$StampsProperty = new ReflectionProperty(MCP::class, 'Stamps');

Context::bind($projectA);
$scopeA = Context::identify();
$TransportA = new MCP($Server);
/** @var Cache $CacheA */
$CacheA = $CacheProperty->getValue($TransportA);
/** @var Cache $StampsA */
$StampsA = $StampsProperty->getValue($TransportA);

Context::bind($projectB);
$scopeB = Context::identify();
$TransportB = new MCP($Server);
/** @var Cache $CacheB */
$CacheB = $CacheProperty->getValue($TransportB);
/** @var Cache $StampsB */
$StampsB = $StampsProperty->getValue($TransportB);

$rootOne = "/bootgly-mcp-root-a-{$suffix}";
$rootTwo = "/bootgly-mcp-root-b-{$suffix}";
try {
   Context::bind($projectA, $rootOne);
   $scopeRootOne = Context::identify();
   $TransportRootOne = new MCP($Server);
   /** @var Cache $CacheRootOne */
   $CacheRootOne = $CacheProperty->getValue($TransportRootOne);
   /** @var Cache $StampsRootOne */
   $StampsRootOne = $StampsProperty->getValue($TransportRootOne);

   Context::bind($projectA, $rootTwo);
   $scopeRootTwo = Context::identify();
   $TransportRootTwo = new MCP($Server);
   /** @var Cache $CacheRootTwo */
   $CacheRootTwo = $CacheProperty->getValue($TransportRootTwo);
   /** @var Cache $StampsRootTwo */
   $StampsRootTwo = $StampsProperty->getValue($TransportRootTwo);
}
finally {
   Context::reset();
}

$expectedSessionsA = crc32("bootgly.mcp.sessions\0{$scopeA}\0{$EUID}") & 0x7fffffff;
$expectedSessionsA = $expectedSessionsA > 0 ? $expectedSessionsA : 1;
$expectedSessionsB = crc32("bootgly.mcp.sessions\0{$scopeB}\0{$EUID}") & 0x7fffffff;
$expectedSessionsB = $expectedSessionsB > 0 ? $expectedSessionsB : 1;
$expectedStampsA = crc32("bootgly.mcp.sweeps\0{$scopeA}\0{$EUID}\0shared\0{$expectedSessionsA}\0{$projectA}:mcp:") & 0x7fffffff;
$expectedStampsA = $expectedStampsA > 0 ? $expectedStampsA : 1;
$expectedStampsB = crc32("bootgly.mcp.sweeps\0{$scopeB}\0{$EUID}\0shared\0{$expectedSessionsB}\0{$projectB}:mcp:") & 0x7fffffff;
$expectedStampsB = $expectedStampsB > 0 ? $expectedStampsB : 1;

$expectedRootOneSessions = crc32("bootgly.mcp.sessions\0{$scopeRootOne}\0{$EUID}") & 0x7fffffff;
$expectedRootOneSessions = $expectedRootOneSessions > 0 ? $expectedRootOneSessions : 1;
$expectedRootTwoSessions = crc32("bootgly.mcp.sessions\0{$scopeRootTwo}\0{$EUID}") & 0x7fffffff;
$expectedRootTwoSessions = $expectedRootTwoSessions > 0 ? $expectedRootTwoSessions : 1;
$expectedRootOneStamps = crc32("bootgly.mcp.sweeps\0{$scopeRootOne}\0{$EUID}\0shared\0{$expectedRootOneSessions}\0{$projectA}:mcp:") & 0x7fffffff;
$expectedRootOneStamps = $expectedRootOneStamps > 0 ? $expectedRootOneStamps : 1;
$expectedRootTwoStamps = crc32("bootgly.mcp.sweeps\0{$scopeRootTwo}\0{$EUID}\0shared\0{$expectedRootTwoSessions}\0{$projectA}:mcp:") & 0x7fffffff;
$expectedRootTwoStamps = $expectedRootTwoStamps > 0 ? $expectedRootTwoStamps : 1;

$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

$Probe->answers['segments'] = [
   'cacheA' => $CacheA->Driver->Config->segment,
   'cacheB' => $CacheB->Driver->Config->segment,
   'stampsA' => $StampsA->Driver->Config->segment,
   'stampsB' => $StampsB->Driver->Config->segment,
   'expectedCacheA' => $expectedSessionsA,
   'expectedCacheB' => $expectedSessionsB,
   'expectedStampsA' => $expectedStampsA,
   'expectedStampsB' => $expectedStampsB,
   'prefixA' => $CacheA->Driver->Config->prefix,
   'prefixB' => $CacheB->Driver->Config->prefix,
   'stampsPrefixA' => $StampsA->Driver->Config->prefix,
   'stampsPrefixB' => $StampsB->Driver->Config->prefix,
   'rootOneScope' => $scopeRootOne,
   'rootTwoScope' => $scopeRootTwo,
   'rootOneCache' => $CacheRootOne->Driver->Config->segment,
   'rootTwoCache' => $CacheRootTwo->Driver->Config->segment,
   'rootOneStamps' => $StampsRootOne->Driver->Config->segment,
   'rootTwoStamps' => $StampsRootTwo->Driver->Config->segment,
   'expectedRootOneCache' => $expectedRootOneSessions,
   'expectedRootTwoCache' => $expectedRootTwoSessions,
   'expectedRootOneStamps' => $expectedRootOneStamps,
   'expectedRootTwoStamps' => $expectedRootTwoStamps,
   'rootOnePrefix' => $CacheRootOne->Driver->Config->prefix,
   'rootTwoPrefix' => $CacheRootTwo->Driver->Config->prefix,
];

// ! Verify distinct EUIDs produce distinct session and stamp segments (skip visibly when user namespaces are unavailable or already UID 0)
$Probe->answers['euidChecked'] = false;
$Probe->answers['euidDistinct'] = false;
$Probe->answers['euidSkipReason'] = '';
if (function_exists('shell_exec') === false) {
   $Probe->answers['euidSkipReason'] = 'shell_exec unavailable';
}
else if (function_exists('posix_geteuid') === false) {
   $Probe->answers['euidSkipReason'] = 'posix_geteuid unavailable';
}
else if (posix_geteuid() === 0) {
   $Probe->answers['euidSkipReason'] = 'already running as EUID 0';
}
else if (trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) !== 'yes') {
   $Probe->answers['euidSkipReason'] = 'unshare --user --map-root-user unavailable';
}
else {
   $Probe->answers['euidChecked'] = true;
   // ! The storage of this process, which is a part of what is compared: one of the
   //   environment is refused there below `/tmp`, whose owner that namespace does not map
   $script = <<<'PHP'
   define("BOOTGLY_STORAGE_BASE", $argv[3]);
   require rtrim($argv[1], "/") . "/autoboot.php";
   use Bootgly\ABI\Context;
   use Bootgly\API\RPC;
   use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;

   Context::bind($argv[2]);
   $Server = new RPC\MCP(
      name: "Spec",
      version: "1.0.0",
      Lister: static fn (mixed $context): array => [],
      Caller: static fn (string $name, array $arguments, mixed $context): array => ["content" => []]
   );
   $Transport = new MCP($Server);
   $Cache = (new ReflectionProperty(MCP::class, "Cache"))->getValue($Transport);
   $Stamps = (new ReflectionProperty(MCP::class, "Stamps"))->getValue($Transport);
   echo json_encode([
      "euid" => posix_geteuid(),
      "cache" => $Cache->Driver->Config->segment,
      "stamps" => $Stamps->Driver->Config->segment,
   ]);
   PHP;
   $out = trim((string) shell_exec(
      'unshare --user --map-root-user ' . escapeshellarg(PHP_BINARY) . ' -d opcache.jit=0 -r ' . escapeshellarg($script)
      . ' ' . escapeshellarg(BOOTGLY_ROOT_BASE)
      . ' ' . escapeshellarg($projectA)
      . ' ' . escapeshellarg(BOOTGLY_STORAGE_BASE)
      . ' 2>&1'
   ));
   $decoded = json_decode($out, true);
   $Probe->answers['euidRaw'] = $out;
   if (is_array($decoded) && ($decoded['euid'] ?? -1) === 0) {
      $Probe->answers['euidChild'] = $decoded;
      $Probe->answers['euidDistinct'] = ($decoded['cache'] ?? 0) !== $CacheA->Driver->Config->segment
         && ($decoded['stamps'] ?? 0) !== $StampsA->Driver->Config->segment;
   }
}

$Cleanup = static function () use ($CacheA, $CacheB, $StampsA, $StampsB, $CacheRootOne, $StampsRootOne, $CacheRootTwo, $StampsRootTwo): void {
   foreach ([$CacheA, $CacheB, $StampsA, $StampsB, $CacheRootOne, $StampsRootOne, $CacheRootTwo, $StampsRootTwo] as $Store) {
      $Store->check('teardown');
      $Driver = $Store->Driver;
      if ($Driver instanceof Shared) {
         $Driver->destroy();
      }
   }
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $initialize, $list, $Cleanup): string {
      try {
         // @ Initialize a session on Project A
         $Init = Client::call($hostPort, $testIndex, $initialize, ['X-Project' => 'A']);
         $sessionId = $Init['headers']['mcp-session-id'] ?? '';
         $Probe->answers['initA'] = [$Init['code'], $sessionId !== ''];

         // @ Attempt to resume Project A's session on Project B — must be rejected with 404
         $Cross = Client::call($hostPort, $testIndex, $list, ['X-Project' => 'B', 'Mcp-Session-Id' => $sessionId]);
         $Probe->answers['crossB'] = [$Cross['code'], $Cross['json']['error']['message'] ?? null];

         // @ Project A still accepts its own session
         $SameA = Client::call($hostPort, $testIndex, $list, ['X-Project' => 'A', 'Mcp-Session-Id' => $sessionId]);
         $Probe->answers['sameA'] = [$SameA['code'], isSet($SameA['json']['result']['tools'])];
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable->getMessage();
      }
      finally {
         $Cleanup();
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($TransportA, $TransportB): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($TransportA, $TransportB): Response {
         return $Request->Header->get('X-Project') === 'B'
            ? $TransportB($Request, $Response)
            : $TransportA($Request, $Response);
      }, [POST]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe, $projectA, $projectB): Generator {
      $A = $Probe->answers;
      $S = $A['segments'];
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'two distinct projects derive distinct session and sweep-stamp SysV segments from Context::identify() and EUID',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $S['cacheA'] === $S['expectedCacheA'],
            $S['cacheB'] === $S['expectedCacheB'],
            $S['stampsA'] === $S['expectedStampsA'],
            $S['stampsB'] === $S['expectedStampsB'],
            $S['cacheA'] !== $S['cacheB'],
            $S['stampsA'] !== $S['stampsB'],
         ])
         ->to->be([true, true, true, true, true, true])
         ->assert();

      yield new Assertion(
         description: 'default session and sweep-stamp prefixes are qualified via Context::qualify("mcp:")',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$S['prefixA'], $S['prefixB'], $S['stampsPrefixA'], $S['stampsPrefixB']])
         ->to->be(["{$projectA}:mcp:", "{$projectB}:mcp:", "{$projectA}:mcp:", "{$projectB}:mcp:"])
         ->assert();

      yield new Assertion(
         description: 'same project slug under two distinct Context::$root paths isolates SysV segments via Context::identify()',
         fallback: "Failed — {$evidence}"
      )
         ->expect([
            $S['rootOneScope'] !== $S['rootTwoScope'],
            $S['rootOneCache'] === $S['expectedRootOneCache'],
            $S['rootTwoCache'] === $S['expectedRootTwoCache'],
            $S['rootOneStamps'] === $S['expectedRootOneStamps'],
            $S['rootTwoStamps'] === $S['expectedRootTwoStamps'],
            $S['rootOneCache'] !== $S['rootTwoCache'],
            $S['rootOneStamps'] !== $S['rootTwoStamps'],
            $S['rootOnePrefix'] === "{$projectA}:mcp:",
            $S['rootTwoPrefix'] === "{$projectA}:mcp:",
         ])
         ->to->be([true, true, true, true, true, true, true, true, true])
         ->assert();

      if ($A['euidChecked'] === false) {
         yield (new Assertion(
            description: "distinct EUIDs derive distinct session and sweep-stamp segments (skipped — {$A['euidSkipReason']})"
         ))->skip();
      }
      else {
         yield new Assertion(
            description: 'distinct EUIDs derive distinct session and sweep-stamp segments',
            fallback: "Failed — {$evidence}"
         )
            ->expect($A['euidDistinct'])
            ->to->be(true)
            ->assert();
      }

      yield new Assertion(
         description: 'a session opened on Project A is rejected (404) on Project B and remains valid on Project A',
         fallback: "Failed — {$evidence}"
      )
         ->expect([$A['initA'] ?? null, $A['crossB'] ?? null, $A['sameA'] ?? null])
         ->to->be([[200, true], [404, 'Not Found: session not found'], [200, true]])
         ->assert();
   })
);
