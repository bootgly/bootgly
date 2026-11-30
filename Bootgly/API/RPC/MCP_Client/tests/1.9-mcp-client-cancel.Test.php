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
use function count;
use function json_decode;
use function json_encode;
use Closure;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * A request past its deadline is cancelled where the era wants it — a
 * `notifications/cancelled` naming its id, on stdio (both eras) and in the
 * legacy HTTP era, sent within `MCP_Client::CANCEL` seconds — never in the
 * stateless HTTP era (the closed answer is the cancellation) and never for
 * `initialize`. The timeout is what the caller sees, whatever the
 * cancellation does; any other failure sends nothing.
 */
return new Test(
   description: 'MCP_Client: cancellation on timeout, per era and transport',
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
      $Server = static function (bool $HTTP, bool $stateless, Closure $Call, null|Closure $Initialize = null): Loopback {
         return new Loopback(null, '', $HTTP, static function (Exchange $Exchange, array $message) use ($HTTP, $stateless, $Call, $Initialize): null|Reply {
            return match ($message['method'] ?? '') {
               'server/discover' => $stateless
                  ? Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => []]], $HTTP ? 200 : null)
                  : Loopback::refuse($message, -32601, 'Method not found', status: $HTTP ? 404 : null),
               'initialize' => $Initialize !== null
                  ? $Initialize($message)
                  : Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]], $HTTP ? 200 : null, $HTTP ? 's' : null),
               'tools/call' => $Call($message),
               'notifications/cancelled' => new Reply(status: $HTTP ? 202 : null),
               default => null
            };
         });
      };
      $Timeout = static fn (array $message): Reply => throw new Failure(Kinds::Timeout, 'timeout');

      // @@ Where a cancellation is sent
      foreach ([
         'stdio, legacy' => [false, false, true],
         'stdio, stateless' => [false, true, true],
         'HTTP, legacy' => [true, false, true],
         'HTTP, stateless' => [true, true, false]
      ] as $case => [$HTTP, $stateless, $sent]) {
         $Loopback = $Server($HTTP, $stateless, $Timeout);
         $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
         $trace = $Loopback->trace();
         $last = $Loopback->Exchanges[count($Loopback->Exchanges) - 1];
         $Call = $Loopback->Exchanges[count($Loopback->Exchanges) - ($sent ? 2 : 1)];
         $params = json_decode($last->message, true)['params'] ?? [];
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Timeout,
            description: "{$case}: the timeout is raised"
         );
         yield assert(
            assertion: $sent
               ? $trace[count($trace) - 1] === 'notifications/cancelled' && ($params['requestId'] ?? null) === $Call->id
                  && ($params['reason'] ?? null) === 'timeout' && $last->id === null && $last->deadline !== null
               : $trace[count($trace) - 1] === 'tools/call',
            description: "{$case}: " . ($sent ? 'notifications/cancelled names the request, with a deadline' : 'no cancellation sent')
               . ' (got ' . json_encode($trace) . ')'
         );
         if ($sent && $HTTP) {
            yield assert(
               assertion: $last->session === 's' && ($last->headers['MCP-Protocol-Version'] ?? null) === '2025-11-25',
               description: "{$case}: the cancellation goes in the session"
            );
         }
      }

      // @ initialize past its deadline: never cancelled
      $Loopback = $Server(true, false, $Timeout, $Timeout);
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Timeout && $Loopback->trace() === ['server/discover', 'initialize'],
         description: 'initialize past its deadline is not cancelled (got ' . json_encode($Loopback->trace()) . ')'
      );
      // @ A failing cancellation: the timeout still wins
      $Loopback = new Loopback(null, '', false, static function (Exchange $Exchange, array $message): null|Reply {
         return match ($message['method'] ?? '') {
            'server/discover' => Loopback::refuse($message, -32601, 'Method not found'),
            'initialize' => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]]),
            'tools/call' => throw new Failure(Kinds::Timeout, 'timeout'),
            'notifications/cancelled' => throw new Failure(Kinds::Transport, 'gone'),
            default => null
         };
      });
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Timeout,
         description: 'a cancellation that fails leaves the timeout as the failure'
      );
      // @ Another failure: nothing cancelled
      $Loopback = $Server(false, false, static fn (array $message): Reply => throw new Failure(Kinds::Transport, 'exit'));
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      $trace = $Loopback->trace();
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Transport && $trace[count($trace) - 1] === 'tools/call',
         description: 'a transport failure sends no cancellation'
      );
   }
);
