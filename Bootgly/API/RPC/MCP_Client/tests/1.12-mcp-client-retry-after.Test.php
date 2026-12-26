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
use Closure;
use stdClass;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * `Reply::$retryAfter` and `Failure::$retryAfter`: optional trailing constructor
 * arguments preserving full backward compatibility, surfacing raw seconds
 * (including values > 300 s) on `429`/`503` failures across probe, initialize
 * and tool calls without automatic retrying.
 */
return new Test(
   description: 'MCP_Client: surfaces raw Retry-After on Reply and Failure without auto-retrying',
   test: function () {
      $Catch = static function (Closure $Do): null|Throwable {
         try {
            $Do();
         }
         catch (Throwable $Throwable) {
            return $Throwable;
         }

         return null;
      };

      // @ Value object defaults and raw assignment (BC preserved)
      $DefaultReply = new Reply(200);
      $HintReply = new Reply(429, null, null, null, 600);
      $DefaultFailure = new Failure(Kinds::Transport, 'down', 503);
      $HintFailure = new Failure(Kinds::Transport, 'limited', 429, null, null, 600);
      yield assert(
         assertion: $DefaultReply->retryAfter === null
            && $HintReply->retryAfter === 600
            && $DefaultFailure->retryAfter === null
            && $HintFailure->retryAfter === 600,
         description: 'Reply and Failure default $retryAfter to null and preserve raw seconds (>300) when provided'
      );

      // @ 429 on tools/call surfaces raw 600 without auto-retrying
      $Loopback429 = new Loopback(null, '', true, static fn (Exchange $Exchange, array $message): null|Reply => match ($message['method'] ?? '') {
         'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
         'tools/call' => new Reply(status: 429, retryAfter: 600),
         default => null
      });
      $Failure429 = $Catch(static fn () => (new MCP_Client($Loopback429, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure429 instanceof Failure
            && $Failure429->kind === Kinds::Transport
            && $Failure429->status === 429
            && $Failure429->retryAfter === 600
            && count($Loopback429->trace()) === 2,
         description: '429 on call surfaces raw retryAfter=600 and does not retry'
      );

      // @ 503 with JSON-RPC error keeps Rejection as Previous AND surfaces retryAfter
      $Loopback503 = new Loopback(null, '', true, static fn (Exchange $Exchange, array $message): null|Reply => match ($message['method'] ?? '') {
         'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
         'tools/call' => new Reply(
            status: 503,
            message: '{"jsonrpc":"2.0","id":' . ($message['id'] ?? 'null') . ',"error":{"code":-32000,"message":"Overloaded"}}',
            retryAfter: 900
         ),
         default => null
      });
      $Failure503 = $Catch(static fn () => (new MCP_Client($Loopback503, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure503 instanceof Failure
            && $Failure503->kind === Kinds::Transport
            && $Failure503->status === 503
            && $Failure503->retryAfter === 900
            && $Failure503->getPrevious() instanceof Rejection
            && count($Loopback503->trace()) === 2,
         description: '503 with JSON-RPC error surfaces raw retryAfter=900 alongside Previous Rejection without retrying'
      );

      // @ 429 on probe() and 503 on initialize() surface retryAfter too
      $Probe429 = new Loopback(null, '', true, static fn (): Reply => new Reply(status: 429, retryAfter: 450));
      $FailureProbe = $Catch(static fn () => (new MCP_Client($Probe429, 'App', '1'))->call('x'));
      $Init503 = new Loopback(null, '', true, static fn (Exchange $Exchange, array $message): Reply => match ($message['method'] ?? '') {
         'server/discover' => Loopback::refuse($message, -32601, 'Method not found', status: 404),
         default => new Reply(status: 503, retryAfter: 0)
      });
      $FailureInit = $Catch(static fn () => (new MCP_Client($Init503, 'App', '1'))->call('x'));
      yield assert(
         assertion: $FailureProbe instanceof Failure && $FailureProbe->status === 429 && $FailureProbe->retryAfter === 450
            && $FailureInit instanceof Failure && $FailureInit->status === 503 && $FailureInit->retryAfter === 0,
         description: '429 on probe() and 503 on initialize() surface raw retryAfter (450 and 0)'
      );

      // @ 401 Authentication via refuse() surfaces both challenge and retryAfter
      $Auth401 = new Loopback(null, '', true, static fn (): Reply => new Reply(status: 401, challenge: 'Bearer realm="mcp"', retryAfter: 120));
      $FailureAuth = $Catch(static fn () => (new MCP_Client($Auth401, 'App', '1'))->call('x'));
      yield assert(
         assertion: $FailureAuth instanceof Failure
            && $FailureAuth->kind === Kinds::Authentication
            && $FailureAuth->status === 401
            && $FailureAuth->challenge === 'Bearer realm="mcp"'
            && $FailureAuth->retryAfter === 120,
         description: '401 via refuse() surfaces both challenge and retryAfter=120'
      );
   }
);
