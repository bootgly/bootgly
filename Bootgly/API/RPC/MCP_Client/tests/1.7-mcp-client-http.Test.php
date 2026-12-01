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


use function array_map;
use function array_slice;
use function assert;
use function base64_encode;
use function count;
use function json_encode;
use Closure;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The HTTP rules of the client core, per era: the headers it composes (none
 * on `initialize`; `MCP-Protocol-Version` on every later message; the
 * session id in the legacy era; `Mcp-Method` and `Mcp-Name` in the stateless
 * one, Base64 when the value is not plain visible ASCII or looks like the
 * sentinel), and the recoveries — `404` → one new `initialize`, a stateless
 * `400` or `-32022` → one new probe, `-32020` → one refresh and one retry —
 * while `401`/`403`, a `5xx` or a success outside `200` fail, never resent.
 */
return new Test(
   description: 'MCP_Client: HTTP headers and recoveries per era',
   test: function () {
      // !
      $Catch = static function (Closure $Do): null|Throwable {
         try {
            $Do();
         }
         catch (Throwable $Throwable) {
            return $Throwable;
         }

         return null;
      };
      // ! A legacy HTTP server: tools/call answers through `$Call`
      $Legacy = static function (Closure $Call): Loopback {
         $sessions = 0;

         return new Loopback(null, '', true, static function (Exchange $Exchange, array $message) use ($Call, &$sessions): null|Reply {
            return match ($message['method'] ?? '') {
               'server/discover' => Loopback::refuse($message, -32601, 'Method not found', status: 404),
               'initialize' => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]], 200, 'sess-' . ++$sessions),
               'tools/call' => $Call($message, $Exchange),
               default => null
            };
         });
      };
      // ! A stateless HTTP server: tools/call answers through `$Call`
      $Stateless = static function (Closure $Call, null|Closure $Discover = null): Loopback {
         return new Loopback(null, '', true, static function (Exchange $Exchange, array $message) use ($Call, $Discover): null|Reply {
            return match ($message['method'] ?? '') {
               'server/discover' => $Discover !== null ? $Discover($message) : Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => []]], 200),
               'tools/list' => Loopback::answer($message, ['resultType' => 'complete', 'tools' => [['name' => 'echo']]], 200),
               'tools/call' => $Call($message, $Exchange),
               default => null
            };
         });
      };
      $Ok = static fn (array $message): Reply => Loopback::answer($message, ['content' => []], 200);

      // @ Legacy headers
      $Loopback = $Legacy($Ok);
      (new MCP_Client($Loopback, 'App', '1'))->call('echo');
      [, $Initialize, $Initialized, $Call] = $Loopback->Exchanges;
      yield assert(
         assertion: $Initialize->headers === [] && $Initialize->session === null,
         description: 'initialize carries no MCP header and no session'
      );
      yield assert(
         assertion: $Initialized->headers === ['MCP-Protocol-Version' => '2025-11-25'] && $Initialized->session === 'sess-1'
            && $Call->headers === ['MCP-Protocol-Version' => '2025-11-25'] && $Call->session === 'sess-1',
         description: 'after initialize: the agreed revision and the session id on every message (got ' . json_encode($Call->headers) . ')'
      );

      // @ Legacy 404: one new session, one resend
      $calls = 0;
      $Loopback = $Legacy(static function (array $message) use (&$calls, $Ok): Reply {
         return ++$calls === 1 ? new Reply(status: 404) : $Ok($message);
      });
      (new MCP_Client($Loopback, 'App', '1'))->call('echo');
      yield assert(
         assertion: array_slice($Loopback->trace(), 3) === ['tools/call', 'initialize', 'notifications/initialized', 'tools/call']
            && $Loopback->Exchanges[6]->session === 'sess-2',
         description: 'a 404 opens one new session and resends once (got ' . json_encode($Loopback->trace()) . ')'
      );
      $Loopback = $Legacy(static fn (array $message): Reply => new Reply(status: 404));
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('echo'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->status === 404 && count($Loopback->trace()) === 7,
         description: 'a second 404 fails: one re-initialize only'
      );

      // @@ Failures never resent
      $Cases = [
         '401' => [static fn (array $message): Reply => new Reply(status: 401, challenge: 'Bearer realm="x"'), Kinds::Authentication],
         '403' => [static fn (array $message): Reply => new Reply(status: 403, challenge: 'Bearer error="insufficient_scope"'), Kinds::Authentication],
         '503' => [static fn (array $message): Reply => new Reply(status: 503), Kinds::Transport],
         '502 + a result' => [static fn (array $message): Reply => Loopback::answer($message, ['content' => []], 502), Kinds::Transport],
         '408' => [static fn (array $message): Reply => new Reply(status: 408), Kinds::Transport],
         '429' => [static fn (array $message): Reply => new Reply(status: 429), Kinds::Transport],
         '408 + a JSON-RPC error' => [static fn (array $message): Reply => Loopback::refuse($message, -32000, 'Request timeout', status: 408), Kinds::Transport],
         '429 + a JSON-RPC error' => [static fn (array $message): Reply => Loopback::refuse($message, -32000, 'Rate limited', status: 429), Kinds::Transport],
         '409' => [static fn (array $message): Reply => new Reply(status: 409), Kinds::Protocol],
         '201 + a result' => [static fn (array $message): Reply => Loopback::answer($message, ['content' => []], 201), Kinds::Protocol]
      ];
      foreach ($Cases as $case => [$Answer, $Kind]) {
         $Loopback = $Legacy($Answer);
         $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('echo'));
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === $Kind && count($Loopback->trace()) === 4,
            description: "{$case} on a call: a {$Kind->name} failure, the call not resent"
         );
         if ($Kind === Kinds::Authentication && $Failure instanceof Failure) {
            yield assert(
               assertion: $Failure->challenge !== null && $Failure->status === (int) $case,
               description: "{$case} on a call: the challenge is surfaced"
            );
         }
      }

      // @ The kinds are backed by their lowercase names
      yield assert(
         assertion: array_map(static fn (Kinds $Kind): string => $Kind->value, Kinds::cases()) === ['transport', 'timeout', 'protocol', 'authentication', 'version']
            && Kinds::from('transport') === Kinds::Transport
            && Kinds::tryFrom('Transport') === null,
         description: 'each kind is backed by its lowercase name, read back with from()'
      );

      // @ Stateless headers
      $Loopback = $Stateless($Ok);
      $Client = new MCP_Client($Loopback, 'App', '1');
      $Client->call('echo');
      $Client->list();
      yield assert(
         assertion: $Loopback->Exchanges[0]->headers === ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'server/discover']
            && $Loopback->Exchanges[1]->headers === ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'echo']
            && $Loopback->Exchanges[2]->headers === ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']
            && $Loopback->Exchanges[1]->session === null,
         description: 'stateless: the revision, Mcp-Method and (on a call) Mcp-Name; no session (got ' . json_encode($Loopback->Exchanges[1]->headers) . ')'
      );
      // @@ Mcp-Name values
      $Names = [
         'café' => '=?base64?' . base64_encode('café') . '?=',
         '=?base64?SGk=?=' => '=?base64?' . base64_encode('=?base64?SGk=?=') . '?=',
         '=?BASE64?x?=' => '=?base64?' . base64_encode('=?BASE64?x?=') . '?=',
         ' lead' => '=?base64?' . base64_encode(' lead') . '?=',
         'trail ' => '=?base64?' . base64_encode('trail ') . '?=',
         "tab\tname" => '=?base64?' . base64_encode("tab\tname") . '?=',
         'plain name' => 'plain name',
         'get_weather.v2' => 'get_weather.v2'
      ];
      foreach ($Names as $name => $header) {
         $Loopback = $Stateless($Ok);
         (new MCP_Client($Loopback, 'App', '1'))->call($name);
         $sent = $Loopback->Exchanges[1]->headers['Mcp-Name'] ?? null;
         yield assert(
            assertion: $sent === $header,
            description: 'Mcp-Name for ' . json_encode($name) . " is {$header} (got {$sent})"
         );
      }

      // @ -32020: one refresh, one retry
      $calls = 0;
      $Loopback = $Stateless(static function (array $message) use (&$calls, $Ok): Reply {
         return ++$calls === 1 ? Loopback::refuse($message, MCP::HEADER_MISMATCH, 'Header mismatch', status: 400) : $Ok($message);
      });
      (new MCP_Client($Loopback, 'App', '1'))->call('echo');
      yield assert(
         assertion: $Loopback->trace() === ['server/discover', 'tools/call', 'tools/list', 'tools/call'],
         description: '-32020: the tools are listed again, the call retried once (got ' . json_encode($Loopback->trace()) . ')'
      );
      $Loopback = $Stateless(static fn (array $message): Reply => Loopback::refuse($message, MCP::HEADER_MISMATCH, 'Header mismatch', status: 400));
      $Rejection = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('echo'));
      yield assert(
         assertion: $Rejection instanceof Rejection && $Rejection->getCode() === MCP::HEADER_MISMATCH
            && $Loopback->trace() === ['server/discover', 'tools/call', 'tools/list', 'tools/call'],
         description: '-32020 again after the retry: raised, never retried twice'
      );
      $Loopback = $Legacy(static fn (array $message): Reply => Loopback::refuse($message, MCP::HEADER_MISMATCH, 'Header mismatch', status: 400));
      $Rejection = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('echo'));
      yield assert(
         assertion: $Rejection instanceof Rejection && count($Loopback->trace()) === 4,
         description: '-32020 in the legacy era: raised, no refresh'
      );

      // @@ The stateless era lost: one new probe
      $Lost = [
         'a 400 that is no modern refusal' => static fn (array $message): Reply => Loopback::refuse($message, -32600, 'Invalid Request', status: 400),
         '-32022' => static fn (array $message): Reply => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported', ['supported' => ['2026-07-28']], 400)
      ];
      foreach ($Lost as $case => $Answer) {
         $calls = 0;
         $Loopback = $Stateless(static function (array $message) use (&$calls, $Answer, $Ok): Reply {
            return ++$calls === 1 ? $Answer($message) : $Ok($message);
         });
         (new MCP_Client($Loopback, 'App', '1'))->call('echo');
         yield assert(
            assertion: $Loopback->trace() === ['server/discover', 'tools/call', 'server/discover', 'tools/call'],
            description: "{$case} in the stateless era: one new probe, one resend (got " . json_encode($Loopback->trace()) . ')'
         );
      }
   }
);
