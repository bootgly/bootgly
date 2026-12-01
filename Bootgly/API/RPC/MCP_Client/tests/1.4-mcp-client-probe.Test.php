<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP_Client;


use function assert;
use function bin2hex;
use function json_encode;
use function random_bytes;
use Closure;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The HTTP probe table, case by case: the status first, then the body. A
 * discovery or a modern refusal (`-32020`/`-32021` → stateless, `-32022` →
 * choose) settle the era; `401`/`403` fail with the challenge and never fall
 * back; a redirect, a `5xx`, a `408`/`429` (with or without a JSON-RPC
 * error), `406`/`413`/`415` or no answer fail and cache
 * nothing; any other answer — `200` with `-32601`, `400` with `-32602`, any
 * other `4xx`, an answer the transport could not read — means legacy.
 */
return new Test(
   description: 'MCP_Client: the HTTP probe table',
   test: function () {
      // !
      $Scripted = static function (Closure $Discover, string $peer = ''): Loopback {
         return new Loopback(null, $peer, true, static function (Exchange $Exchange, array $message) use ($Discover): null|Reply {
            return match ($message['method'] ?? '') {
               'server/discover' => $Discover($message),
               'initialize' => Loopback::answer($message, [
                  'protocolVersion' => $message['params']['protocolVersion'],
                  'capabilities' => ['tools' => []]
               ], 200, 'session-1'),
               'tools/call' => Loopback::answer($message, ['content' => []], 200),
               default => null
            };
         });
      };
      $Catch = static function (Closure $Do): null|Throwable {
         try {
            $Do();
         }
         catch (Throwable $Throwable) {
            return $Throwable;
         }

         return null;
      };
      $legacy = ['server/discover', 'initialize', 'notifications/initialized', 'tools/call'];
      $stateless = ['server/discover', 'tools/call'];

      // @@ The eras
      $Cases = [
         '200 + -32601' => [static fn (array $message): Reply => Loopback::refuse($message, -32601, 'Method not found', status: 200), $legacy],
         '400 + -32602' => [static fn (array $message): Reply => Loopback::refuse($message, -32602, 'Invalid params', status: 400), $legacy],
         '404 + -32601' => [static fn (array $message): Reply => Loopback::refuse($message, -32601, 'Method not found', status: 404), $legacy],
         '400 + -32000 (no session)' => [static fn (array $message): Reply => Loopback::refuse($message, -32000, 'Bad Request', status: 400), $legacy],
         '405 without a body' => [static fn (array $message): Reply => new Reply(status: 405), $legacy],
         '200 + a result that is no discovery' => [static fn (array $message): Reply => Loopback::answer($message, ['x' => 1], 200), $legacy],
         'an answer the transport could not read' => [static fn (array $message): Reply => throw new Failure(Kinds::Protocol, 'text/html'), $legacy],
         '200 + a discovery' => [static fn (array $message): Reply => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => []]], 200), $stateless],
         '400 + -32020' => [static fn (array $message): Reply => Loopback::refuse($message, MCP::HEADER_MISMATCH, 'Header mismatch', status: 400), $stateless],
         '400 + -32021' => [static fn (array $message): Reply => Loopback::refuse($message, MCP::MISSING_CAPABILITY, 'Missing capability', status: 400), $stateless],
         '400 + -32022 sharing the stateless revision' => [static fn (array $message): Reply => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported', ['supported' => ['2026-07-28']], 400), $stateless],
         '400 + -32022 sharing a legacy revision' => [static fn (array $message): Reply => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported', ['supported' => ['2025-06-18']], 400), $legacy]
      ];
      foreach ($Cases as $case => [$Discover, $trace]) {
         $Loopback = $Scripted($Discover);
         $Client = new MCP_Client($Loopback, 'App', '1');
         $Failure = $Catch(static fn () => $Client->call('x'));
         yield assert(
            assertion: $Failure === null && $Loopback->trace() === $trace,
            description: "{$case}: " . ($trace === $legacy ? 'legacy' : 'stateless') . ' (got ' . json_encode($Loopback->trace()) . ($Failure === null ? '' : ", {$Failure->getMessage()}") . ')'
         );
      }

      // @@ The failures: no fallback, nothing cached
      $Failures = [
         '401' => [static fn (array $message): Reply => new Reply(status: 401, challenge: 'Bearer resource_metadata="https://a.example/.well-known/oauth-protected-resource"'), Kinds::Authentication],
         '403' => [static fn (array $message): Reply => new Reply(status: 403, challenge: 'Bearer error="insufficient_scope"'), Kinds::Authentication],
         '503' => [static fn (array $message): Reply => new Reply(status: 503), Kinds::Transport],
         '500 + -32603' => [static fn (array $message): Reply => Loopback::refuse($message, -32603, 'Internal error', status: 500), Kinds::Transport],
         '307' => [static fn (array $message): Reply => new Reply(status: 307), Kinds::Protocol],
         '406' => [static fn (array $message): Reply => new Reply(status: 406), Kinds::Protocol],
         '413' => [static fn (array $message): Reply => new Reply(status: 413), Kinds::Protocol],
         '415' => [static fn (array $message): Reply => new Reply(status: 415), Kinds::Protocol],
         '408' => [static fn (array $message): Reply => new Reply(status: 408), Kinds::Transport],
         '429' => [static fn (array $message): Reply => new Reply(status: 429), Kinds::Transport],
         '429 + -32000' => [static fn (array $message): Reply => Loopback::refuse($message, -32000, 'Rate limited', status: 429), Kinds::Transport],
         'a timeout' => [static fn (array $message): Reply => throw new Failure(Kinds::Timeout, 'timeout'), Kinds::Timeout],
         'no answer' => [static fn (array $message): Reply => throw new Failure(Kinds::Transport, 'refused'), Kinds::Transport]
      ];
      foreach ($Failures as $case => [$Discover, $Kind]) {
         $peer = 'loop:' . bin2hex(random_bytes(6));
         $Loopback = $Scripted($Discover, $peer);
         $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
         // ! The same peer, answering now
         $Next = $Scripted(static fn (array $message): Reply => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => []]], 200), $peer);
         (new MCP_Client($Next, 'App', '1'))->call('x');
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === $Kind && $Loopback->trace() === ['server/discover']
               && $Next->trace() === $stateless,
            description: "{$case}: a {$Kind->name} failure, no fallback, no era cached (got "
               . ($Failure instanceof Failure ? $Failure->kind->name : 'nothing') . ', ' . json_encode($Loopback->trace()) . ')'
         );
         if ($Kind === Kinds::Authentication && $Failure instanceof Failure) {
            yield assert(
               assertion: $Failure->status === (int) $case && $Failure->challenge !== null,
               description: "{$case}: the status and the WWW-Authenticate challenge are surfaced"
            );
         }
      }
   }
);
