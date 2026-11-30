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
use function json_decode;
use function json_encode;
use Closure;
use stdClass;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The version choice, off HTTP (stdio rules): a discovery or a `-32022`
 * refusal lists the server's revisions — a shared stateless one wins, else a
 * shared legacy one through `initialize`, else a `Version` failure. Any other
 * answer to the probe, silence or the child exiting mean legacy. The legacy
 * answer is checked: a revision outside `MCP::VERSIONS`, no `tools`
 * capability or an invalid session id close the session and fail — and no
 * tool request is ever sent.
 */
return new Test(
   description: 'MCP_Client: the version choice and the legacy answer checks',
   test: function () {
      // !
      $Scripted = static function (array $handlers, bool $HTTP = false): Loopback {
         return new Loopback(null, '', $HTTP, static function (Exchange $Exchange, array $message) use ($handlers): null|Reply {
            $Handler = $handlers[$message['method'] ?? ''] ?? null;

            return $Handler instanceof Closure ? $Handler($message) : null;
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
      $Initialize = static fn (array $message): Reply => Loopback::answer($message, [
         'protocolVersion' => $message['params']['protocolVersion'],
         'capabilities' => ['tools' => new stdClass],
         'serverInfo' => ['name' => 'Remote', 'version' => '1']
      ]);
      $Call = static fn (array $message): Reply => Loopback::answer($message, ['content' => []]);
      $Discover = static fn (array $supported, mixed $capabilities = ['tools' => []]): Closure => static fn (array $message): Reply => Loopback::answer($message, [
         'supportedVersions' => $supported,
         'capabilities' => $capabilities
      ]);

      // @ A shared stateless revision
      $Loopback = $Scripted(['server/discover' => $Discover(['2026-07-28', '2025-11-25']), 'tools/call' => $Call]);
      $Client = new MCP_Client($Loopback, 'App', '1');
      $Client->call('x');
      yield assert(
         assertion: $Client->revision === '2026-07-28' && $Loopback->trace() === ['server/discover', 'tools/call'],
         description: 'a shared stateless revision is spoken without initialize'
      );

      // @ Only a legacy revision shared: initialize with it
      $Loopback = $Scripted(['server/discover' => $Discover(['2025-06-18', '1999-01-01']), 'initialize' => $Initialize, 'tools/call' => $Call]);
      $Client = new MCP_Client($Loopback, 'App', '1');
      $Client->call('x');
      $sent = json_decode($Loopback->Exchanges[1]->message, true)['params']['protocolVersion'] ?? null;
      yield assert(
         assertion: $Client->revision === '2025-06-18' && $sent === '2025-06-18'
            && $Loopback->trace() === ['server/discover', 'initialize', 'notifications/initialized', 'tools/call'],
         description: "only a legacy revision shared: initialize asks for it (got {$sent})"
      );

      // @ Nothing shared
      $Loopback = $Scripted(['server/discover' => $Discover(['1999-01-01'])]);
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Version && $Loopback->trace() === ['server/discover'],
         description: 'no revision in common: a Version failure, nothing else sent'
      );

      // @ -32022 listing a stateless revision: stateless, never initialize
      $Loopback = $Scripted([
         'server/discover' => static fn (array $message): Reply => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported protocol version', ['supported' => ['2026-07-28'], 'requested' => 'x']),
         'initialize' => $Initialize,
         'tools/call' => $Call
      ]);
      $Client = new MCP_Client($Loopback, 'App', '1');
      $Client->call('x');
      yield assert(
         assertion: $Client->revision === '2026-07-28' && $Loopback->trace() === ['server/discover', 'tools/call'],
         description: '-32022 sharing a stateless revision: stateless (got ' . json_encode($Loopback->trace()) . ')'
      );
      // @ -32022 listing only a legacy revision: initialize with it
      $Loopback = $Scripted([
         'server/discover' => static fn (array $message): Reply => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported', ['supported' => ['2025-03-26']]),
         'initialize' => $Initialize,
         'tools/call' => $Call
      ]);
      $Client = new MCP_Client($Loopback, 'App', '1');
      $Client->call('x');
      yield assert(
         assertion: $Client->revision === '2025-03-26',
         description: '-32022 sharing only a legacy revision: initialize with it'
      );

      // @@ Any other answer, silence or an exit: legacy
      $Answers = [
         'a -32601 error' => static fn (array $message): Reply => Loopback::refuse($message, -32601, 'Method not found'),
         'a -32602 error' => static fn (array $message): Reply => Loopback::refuse($message, -32602, 'Invalid params'),
         'a result that is no discovery' => static fn (array $message): Reply => Loopback::answer($message, ['hello' => 1]),
         'silence (timeout)' => static fn (array $message): Reply => throw new Failure(Kinds::Timeout, 'silence'),
         'the child exiting' => static fn (array $message): Reply => throw new Failure(Kinds::Transport, 'exit')
      ];
      foreach ($Answers as $case => $Answer) {
         $Loopback = $Scripted(['server/discover' => $Answer, 'initialize' => $Initialize, 'tools/call' => $Call]);
         $Client = new MCP_Client($Loopback, 'App', '1');
         $Client->call('x');
         yield assert(
            assertion: $Client->revision === MCP::VERSIONS[0]
               && $Loopback->trace() === ['server/discover', 'initialize', 'notifications/initialized', 'tools/call'],
            description: "stdio probe answered by {$case}: legacy"
         );
      }

      // @ A legacy answer outside MCP::VERSIONS
      $Loopback = $Scripted([
         'initialize' => static fn (array $message): Reply => Loopback::answer($message, ['protocolVersion' => '2099-01-01', 'capabilities' => ['tools' => []]]),
         'tools/call' => $Call
      ]);
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Version && $Loopback->closes === 1
            && $Loopback->trace() === ['server/discover', 'initialize'],
         description: 'an agreed revision outside MCP::VERSIONS: refused, the session closed, no request sent'
      );
      // @ No tools capability
      $Loopback = $Scripted([
         'initialize' => static fn (array $message): Reply => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['resources' => []]]),
         'tools/call' => $Call
      ]);
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $Loopback->trace() === ['server/discover', 'initialize'],
         description: 'no tools capability: a Protocol failure and no tool request sent'
      );
      // @ A discovery without tools
      $Loopback = $Scripted(['server/discover' => $Discover(['2026-07-28'], ['resources' => []]), 'tools/call' => $Call]);
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $Loopback->trace() === ['server/discover'],
         description: 'a discovery without the tools capability: a Protocol failure'
      );
      // @ An invalid session id (HTTP)
      $Loopback = $Scripted([
         'server/discover' => static fn (array $message): Reply => Loopback::refuse($message, -32601, 'Method not found', status: 404),
         'initialize' => static fn (array $message): Reply => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]], 200, "bad id\x01"),
         'tools/call' => $Call
      ], true);
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $Loopback->closes === 1,
         description: 'an invalid Mcp-Session-Id: refused and closed'
      );
   }
);
