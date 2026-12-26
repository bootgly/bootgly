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


use function array_slice;
use function assert;
use function count;
use function implode;
use function ini_get;
use function ini_set;
use function json_encode;
use function print_r;
use function str_contains;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use stdClass;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * Regression pins for core MCP_Client guarantees (API `I-30` and `I-33`):
 * - `forget()` clears the cached stateless era so a new client on the same peer
 *   probes again instead of reusing the stale stateless verdict (`m11`).
 * - The per-worker era cache (`ERAS = 256`) evicts the oldest peer past its cap
 *   while retaining newer entries (`m1`).
 * - A throwing `Reporter` is swallowed so `list()` still completes (`m19`).
 * - `MCP_Client::abandon()` marks `$session` as `#[SensitiveParameter]` and keeps
 *   it out of every stack trace channel under `zend.exception_ignore_args=0` (`I-33`).
 */
return new Test(
   description: 'MCP_Client: era cache eviction, forget(), Reporter guard, and abandon() trace redaction',
   test: function () {
      // @ m11: forget() clears the cached stateless era for that peer
      $peer = 'https://forget.example.test/mcp';
      $downgraded = false;
      $Script = static function (Exchange $Exchange, array $message) use (&$downgraded): null|Reply {
         $method = $message['method'] ?? '';
         if ($downgraded === false) {
            return match ($method) {
               'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
               default => Loopback::answer($message, ['resultType' => 'complete', 'content' => []], 200)
            };
         }

         return match ($method) {
            'server/discover' => Loopback::refuse($message, -32601, 'Method not found', status: 404),
            'initialize' => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => new stdClass]], 200, 's-legacy'),
            'notifications/initialized' => new Reply(status: 202),
            'tools/call' => $Exchange->session === null
               ? Loopback::refuse($message, -32600, 'Invalid Request', status: 400)
               : Loopback::answer($message, ['content' => []], 200),
            default => null
         };
      };
      (new MCP_Client(new Loopback(null, $peer, true, $Script), 'App', '1'))->call('x');
      $downgraded = true;
      // First client hits 400 on stateless call, forgets cached era, fails on probe/recovers via legacy
      $First = new Loopback(null, $peer, true, static function (Exchange $Exchange, array $message) use ($Script): null|Reply {
         if (($message['method'] ?? '') === 'server/discover') {
            return new Reply(status: 503);
         }

         return $Script($Exchange, $message);
      });
      try {
         (new MCP_Client($First, 'App', '1'))->call('x');
      }
      catch (Failure) {
         // (expected: 503 on re-probe leaves no era cached if forget() cleared it)
      }
      // Second client on the SAME peer MUST probe server/discover again (not skip probe using stale stateless cache)
      $Second = new Loopback(null, $peer, true, $Script);
      $Client2 = new MCP_Client($Second, 'App', '1');
      $Client2->call('x');
      yield assert(
         assertion: $Second->trace() === ['server/discover', 'initialize', 'notifications/initialized', 'tools/call']
            && $Client2->stateless === false,
         description: 'forget() evicts the cached stateless era so the next client probes again (' . json_encode($Second->trace()) . ')'
      );

      // @ m1: ERAS bound (256) evicts the oldest peer while keeping the newest
      $Stateless = static fn (Exchange $Exchange, array $message): null|Reply => match ($message['method'] ?? '') {
         'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
         default => Loopback::answer($message, ['resultType' => 'complete', 'content' => []], 200)
      };
      $prefix = 'https://eras-bound.example.test/p-';
      for ($index = 0; $index <= 256; $index++) {
         (new MCP_Client(new Loopback(null, "{$prefix}{$index}", true, $Stateless), 'App', '1'))->call('x');
      }
      $Oldest = new Loopback(null, "{$prefix}0", true, $Stateless);
      (new MCP_Client($Oldest, 'App', '1'))->call('x');
      $Newest = new Loopback(null, "{$prefix}256", true, $Stateless);
      (new MCP_Client($Newest, 'App', '1'))->call('x');
      yield assert(
         assertion: $Oldest->trace() === ['server/discover', 'tools/call']
            && $Newest->trace() === ['tools/call'],
         description: 'ERAS bound (256) evicts the oldest peer and retains the newest ('
            . json_encode(['oldest' => $Oldest->trace(), 'newest' => $Newest->trace()]) . ')'
      );

      // @ m19: a throwing Reporter is swallowed during list()
      $reported = 0;
      $BadTools = new Loopback(null, '', true, static fn (Exchange $Exchange, array $message): null|Reply => match ($message['method'] ?? '') {
         'server/discover' => Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => new stdClass]], 200),
         'tools/list' => Loopback::answer($message, ['resultType' => 'complete', 'tools' => [
            ['name' => 'bad', 'inputSchema' => ['type' => 'object', 'properties' => ['x' => ['type' => 'object', 'x-mcp-header' => 'X']]]],
            ['name' => 'good', 'inputSchema' => ['type' => 'object']]
         ]], 200),
         default => null
      });
      $Listed = null;
      $Thrown = null;
      try {
         $Listed = (new MCP_Client($BadTools, 'App', '1', Reporter: static function () use (&$reported): void {
            $reported++;
            throw new RuntimeException('reporter-boom');
         }))->list();
      }
      catch (Throwable $Throwable) {
         $Thrown = $Throwable;
      }
      yield assert(
         assertion: $Thrown === null
            && $reported === 1
            && count($Listed['tools'] ?? []) === 1
            && ($Listed['tools'][0]['name'] ?? null) === 'good',
         description: 'a throwing Reporter is swallowed and valid tools are still returned ('
            . json_encode([$Thrown?->getMessage(), $reported, $Listed]) . ')'
      );

      // @ I-33: #[SensitiveParameter] on MCP_Client::abandon($session) — reflection + real trace check
      $Param = new ReflectionParameter([MCP_Client::class, 'abandon'], 'session');
      yield assert(
         assertion: $Param->getAttributes(SensitiveParameter::class) !== [],
         description: 'MCP_Client::abandon($session) carries #[SensitiveParameter]'
      );

      $secret = 'SYNTH-MCP-ABANDON-SESSION-I33';
      $Dumper = new Dumper('plain');
      $Dumper->strings = 1_000_000;
      $Dumper->items = 10_000;
      $Frames = static function (Throwable $Throwable): array {
         $Trace = $Throwable->getTrace();
         $last = 0;
         foreach ($Trace as $index => $Frame) {
            if (($Frame['file'] ?? '') === __FILE__) {
               $last = $index;
            }
         }

         return array_slice($Trace, 0, $last + 1);
      };
      $Channels = [
         'print_r' => static fn (Throwable $Throwable): string => print_r($Frames($Throwable), true),
         'getTraceAsString' => static fn (Throwable $Throwable): string => $Throwable->getTraceAsString(),
         'Dumper' => static fn (Throwable $Throwable): string => $Dumper->dump($Frames($Throwable))
      ];
      $Find = static function (null|Throwable $Throwable) use ($Channels, $secret): array {
         $found = [];
         foreach ($Channels as $channel => $Channel) {
            if ($Throwable !== null && str_contains($Channel($Throwable), $secret)) {
               $found[] = $channel;
            }
         }

         return $found;
      };

      $ignore = ini_get('zend.exception_ignore_args');
      $length = ini_get('zend.exception_string_param_max_len');
      $ignoring = ini_set('zend.exception_ignore_args', '0');
      $lengthening = ini_set('zend.exception_string_param_max_len', '1000000');
      try {
         yield assert(
            assertion: $ignoring !== false && $lengthening !== false,
            description: 'trace arguments are enabled at full length'
         );

         // @ Positive control: an unmarked frame leaks the secret in every channel
         $Unmarked = static function (string $value): never {
            throw new RuntimeException('unmarked');
         };
         $Control = null;
         try {
            $Unmarked($secret);
         }
         catch (RuntimeException $Exception) {
            $Control = $Exception;
         }
         $shown = $Find($Control);
         yield assert(
            assertion: count($shown) === count($Channels),
            description: 'positive control: an unmarked frame leaks the secret in every channel (' . implode(', ', $shown) . ')'
         );

         // @ Capture throwable thrown inside end() while MCP_Client::abandon($session, ...) is on the stack
         $ProbeTransport = new class ($secret) extends Transport {
            public null|Throwable $Captured = null;
            private string $secret;

            public function __construct (string $secret)
            {
               $this->secret = $secret;
               $this->HTTP = true;
            }

            public function send (Exchange $Exchange): Reply
            {
               $message = (array) self::decode($Exchange->message);
               if (($message['method'] ?? '') === 'server/discover') {
                  return Loopback::refuse($message, -32601, 'Method not found', status: 404);
               }

               return Loopback::answer(
                  $message,
                  ['protocolVersion' => '1999-01-01', 'capabilities' => ['tools' => new stdClass]],
                  200,
                  $this->secret
               );
            }

            public function end (#[SensitiveParameter] string $session, string $revision): void
            {
               $this->Captured = new RuntimeException('end-probe');
               throw $this->Captured;
            }

            public function close (): void
            {
            }
         };
         try {
            (new MCP_Client($ProbeTransport, 'App', '1'))->call('x');
         }
         catch (Failure) {
            // (expected Version failure after abandon())
         }
         $Captured = $ProbeTransport->Captured;
         $AbandonArg = null;
         foreach ($Captured?->getTrace() ?? [] as $Frame) {
            if (($Frame['class'] ?? '') === MCP_Client::class && $Frame['function'] === 'abandon') {
               $AbandonArg = $Frame['args'][0] ?? null;
               break;
            }
         }
         $leaked = $Find($Captured);
         yield assert(
            assertion: $Captured !== null
               && $AbandonArg instanceof SensitiveParameterValue
               && $AbandonArg->getValue() === $secret
               && $leaked === [],
            description: 'MCP_Client::abandon($session) masks the session in getTrace() args and leaks in no channel (leaked: ['
               . implode(', ', $leaked) . '])'
         );
      }
      finally {
         ini_set('zend.exception_ignore_args', (string) $ignore);
         ini_set('zend.exception_string_param_max_len', (string) $length);
      }
   }
);
