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


use function array_fill;
use function assert;
use function implode;
use function is_array;
use function json_encode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function print_r;
use function str_contains;
use function str_repeat;
use Closure;
use JsonException;
use LogicException;
use stdClass;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The client's guards: a message with more arrays and objects than
 * `Transport::CONTAINERS` (counted outside its strings) is refused before it
 * is decoded; a transport serves one client; a peer cached as legacy that
 * now refuses `initialize` is probed again; a `5xx` is `Transport`, its
 * JSON-RPC error kept as the previous.
 */
return new Test(
   description: 'MCP_Client: the decode bound, one client per transport, a stale legacy verdict, a 5xx',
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
      // (the message's own object and list are two of its containers)
      $Containers = static fn (int $count): string => '{"tools":[' . implode(',', array_fill(0, $count, '[1]')) . ']}';

      // @ The decode bound: a message past it is refused, before any decoding
      memory_reset_peak_usage();
      $base = memory_get_usage();
      $Failure = $Catch(static fn () => Transport::decode($Containers(Transport::CONTAINERS - 1)));
      $peak = memory_get_peak_usage() - $base;
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $peak < 16_777_216,
         description: 'a message past the container bound is refused before it is decoded (peak +' . (int) ($peak / 1_048_576) . ' MiB)'
      );
      $within = Transport::decode($Containers(Transport::CONTAINERS - 2));
      $text = Transport::decode('{"text":"' . str_repeat('[{', Transport::CONTAINERS) . '"}');
      // ! A JSON document as a tool's text: long, escaped, its brackets all inside one string
      $document = (string) json_encode(array_fill(0, Transport::CONTAINERS, ['k' => 'v"\\[{']));
      $escaped = Transport::decode((string) json_encode(['content' => [['type' => 'text', 'text' => $document]]]));
      yield assert(
         assertion: is_array($within) && is_array($text) && is_array($escaped)
            && ($escaped['content'][0]['text'] ?? null) === $document,
         description: 'a message at the bound decodes, and brackets inside strings — escaped ones too — are never counted'
      );
      $Invalid = $Catch(static fn () => Transport::decode('{"a":'));
      yield assert(
         assertion: $Invalid instanceof JsonException,
         description: 'a message that is not JSON raises JsonException'
      );

      // @ One client per transport
      $Loopback = new Loopback;
      new MCP_Client($Loopback, 'App', '1');
      $Shared = $Catch(static fn () => new MCP_Client($Loopback, 'Other', '1'));
      yield assert(
         assertion: $Shared instanceof LogicException,
         description: 'a second client on the same transport is refused (LogicException)'
      );

      // @ A stale legacy verdict: probed again once, then stateless
      $upgraded = false;
      $Script = static function (Exchange $Exchange, array $message) use (&$upgraded): null|Reply {
         $method = $message['method'] ?? '';
         if ($upgraded === false) {
            return match ($method) {
               'server/discover' => Loopback::refuse($message, -32601, 'Method not found', status: 404),
               'initialize' => Loopback::answer($message, ['protocolVersion' => $message['params']['protocolVersion'], 'capabilities' => ['tools' => new stdClass]], 200, 's1'),
               'notifications/initialized' => new Reply(status: 202),
               default => Loopback::answer($message, ['content' => []], 200)
            };
         }

         return match ($method) {
            'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
            'initialize' => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported protocol version', ['supported' => ['2026-07-28']], 400),
            default => Loopback::answer($message, ['content' => []], 200)
         };
      };
      $peer = 'https://engine.example.test/stale';
      (new MCP_Client(new Loopback(null, $peer, true, $Script), 'App', '1'))->call('x');
      $upgraded = true;
      $Upgraded = new Loopback(null, $peer, true, $Script);
      $Client = new MCP_Client($Upgraded, 'App', '1');
      $Failure = $Catch(static fn () => $Client->call('x'));
      $Again = new Loopback(null, $peer, true, $Script);
      (new MCP_Client($Again, 'App', '1'))->call('x');
      yield assert(
         assertion: $Failure === null && $Client->stateless
            && $Upgraded->trace() === ['initialize', 'server/discover', 'tools/call']
            && $Again->trace() === ['tools/call'],
         description: 'a cached legacy verdict refused by initialize is probed again once, and the new verdict cached ('
            . json_encode([$Upgraded->trace(), $Again->trace()]) . ')'
      );

      // @ The other stale answers: a revision this client does not speak, a
      //   bare 4xx — forgotten and probed; a 408 or a 429 is no verdict — kept, thrown
      $Stale = static function (string $peer, Closure $Initialize) use ($Catch, $Script, &$upgraded): array {
         $upgraded = false;
         (new MCP_Client(new Loopback(null, $peer, true, $Script), 'App', '1'))->call('x');
         $upgraded = true;
         $Upgraded = new Loopback(null, $peer, true, static fn (Exchange $Exchange, array $message): null|Reply => ($message['method'] ?? '') === 'initialize'
            ? $Initialize($message)
            : $Script($Exchange, $message));
         $Failure = $Catch(static fn () => (new MCP_Client($Upgraded, 'App', '1'))->call('x'));

         return [$Failure, $Upgraded->trace()];
      };
      [$Version, $VersionTrace] = $Stale('https://engine.example.test/version', static fn (array $message): Reply
         => Loopback::answer($message, ['protocolVersion' => '1999-01-01', 'capabilities' => ['tools' => new stdClass]], 200));
      [$Bare, $BareTrace] = $Stale('https://engine.example.test/bare', static fn (array $message): Reply => new Reply(status: 404));
      [$Limited, $LimitedTrace] = $Stale('https://engine.example.test/limited', static fn (array $message): Reply => new Reply(status: 429));
      [$Slow, $SlowTrace] = $Stale('https://engine.example.test/slow', static fn (array $message): Reply => new Reply(status: 408));
      [$Wrapped, $WrappedTrace] = $Stale('https://engine.example.test/wrapped', static fn (array $message): Reply => Loopback::refuse($message, -32000, 'Rate limited', status: 429));
      yield assert(
         assertion: $Version === null && $VersionTrace === ['initialize', 'server/discover', 'tools/call']
            && $Bare === null && $BareTrace === ['initialize', 'server/discover', 'tools/call']
            && $Limited instanceof Failure && $Limited->status === 429 && $LimitedTrace === ['initialize']
            && $Limited->kind === Kinds::Transport
            && $Slow instanceof Failure && $Slow->status === 408 && $Slow->kind === Kinds::Transport && $SlowTrace === ['initialize']
            && $Wrapped instanceof Failure && $Wrapped->status === 429 && $Wrapped->kind === Kinds::Transport && $WrappedTrace === ['initialize'],
         description: 'an unknown revision or a bare 4xx forgets a cached legacy verdict; a 408 or a 429 (bare or with a JSON-RPC error) keeps it ('
            . json_encode([$VersionTrace, $BareTrace, $LimitedTrace, $SlowTrace, $WrappedTrace]) . ')'
      );

      // @ A session opened by an initialize the client refuses is ended
      $Ends = [];
      foreach ([
         'revision' => ['protocolVersion' => '1999-01-01', 'capabilities' => ['tools' => new stdClass]],
         'tools' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass]
      ] as $case => $result) {
         foreach (['s-open', 'bad session', null] as $session) {
            $Refusing = new Loopback(null, '', true, static fn (Exchange $Exchange, array $message): null|Reply => match ($message['method'] ?? '') {
               'server/discover' => Loopback::refuse($message, -32601, 'Method not found', status: 404),
               'initialize' => Loopback::answer($message, $result, 200, $session),
               default => Loopback::answer($message, [], 200)
            });
            $Catch(static fn () => (new MCP_Client($Refusing, 'App', '1'))->call('x'));
            $Ends["{$case}:" . ($session ?? 'none')] = $Refusing->ends;
         }
      }
      yield assert(
         assertion: $Ends === [
            'revision:s-open' => [['s-open', '2025-11-25']],
            'revision:bad session' => [],
            'revision:none' => [],
            'tools:s-open' => [['s-open', '2025-06-18']],
            'tools:bad session' => [],
            'tools:none' => []
         ],
         description: 'a valid session opened by a refused initialize is ended (an unknown revision: under the one asked; no tools: under the one agreed); an invalid one is never sent ('
            . json_encode($Ends) . ')'
      );

      // @ A client is never copied
      $Cloned = $Catch(static fn () => clone new MCP_Client(new Loopback, 'App', '1'));
      yield assert(
         assertion: $Cloned instanceof LogicException,
         description: 'cloning a client is refused (LogicException)'
      );

      // @ A transport is never copied either
      $Copied = $Catch(static fn () => clone new Loopback);
      yield assert(
         assertion: $Copied instanceof LogicException,
         description: 'cloning a transport is refused (LogicException)'
      );

      // @ The session id stays out of dumps
      $Reply = new Reply(status: 200, session: 'secret-session-id');
      $Exchange = new Exchange('{}', 1, session: 'secret-session-id');
      yield assert(
         assertion: str_contains(print_r($Reply, true), 'secret-session-id') === false
            && str_contains(print_r($Exchange, true), 'secret-session-id') === false,
         description: 'the Mcp-Session-Id is redacted from dumps of Reply and Exchange'
      );

      // @ A 5xx with a JSON-RPC error: Transport, the error kept as the previous
      $Failing = new Loopback(null, '', true, static fn (Exchange $Exchange, array $message): null|Reply => match ($message['method'] ?? '') {
         'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
         default => Loopback::refuse($message, -32603, 'Internal error', status: 503)
      });
      $Failure = $Catch(static fn () => (new MCP_Client($Failing, 'App', '1'))->call('x'));
      $Previous = $Failure?->getPrevious();
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Transport && $Failure->status === 503
            && $Previous instanceof Rejection && $Previous->getCode() === -32603
            && ($Failing->trace()[1] ?? null) === 'tools/call',
         description: 'a call answered 503 with a JSON-RPC error fails as Transport, the error kept as the previous'
      );
   }
);
