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


use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function json_encode;
use function str_contains;
use Closure;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON\Fault;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The results: an absent `resultType` is complete, an unknown one a failure;
 * `input_required` is resent with its `requestState` exactly as it arrived,
 * under a new id, at most `MCP_Client::RESENDS` times, and refused when it
 * asks for input (`inputRequests`). A server error raises a `Rejection`
 * (never a `JSON\Fault`): a Bootgly server whose tool lets one escape answers
 * its own client `-32603`, without the remote code or data. An answer that is
 * not this request's is a `Protocol` failure.
 */
return new Test(
   description: 'MCP_Client: results, input_required and remote errors',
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
      // ! A legacy server whose tools/call answers through `$Call`
      $Remote = static function (Closure $Call): Loopback {
         return new Loopback(null, '', false, static function (Exchange $Exchange, array $message) use ($Call): null|Reply {
            return match ($message['method'] ?? '') {
               'initialize' => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]]),
               'tools/call' => $Call($message, $Exchange),
               default => null
            };
         });
      };
      $Raw = static fn (array $message, string $result): Reply => new Reply(message: "{\"jsonrpc\":\"2.0\",\"id\":{$message['id']},\"result\":{$result}}");

      // @ resultType absent: complete
      $Client = new MCP_Client($Remote(static fn (array $message): Reply => $Raw($message, '{"content":[{"type":"text","text":"ok"}]}')), 'App', '1');
      $result = $Client->call('x');
      yield assert(
         assertion: $result === ['content' => [['type' => 'text', 'text' => 'ok']]],
         description: 'an absent resultType is a complete result'
      );
      // @ resultType unknown
      $Client = new MCP_Client($Remote(static fn (array $message): Reply => $Raw($message, '{"resultType":"partial","content":[]}')), 'App', '1');
      $Failure = $Catch(static fn () => $Client->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol,
         description: 'an unknown resultType is a Protocol failure'
      );

      // @ input_required: the state echoed byte for byte, under a new id
      $state = '"sé\/x \"q\""';
      $Calls = [];
      $Loopback = $Remote(static function (array $message, Exchange $Exchange) use (&$Calls, $Raw, $state): Reply {
         $Calls[] = $Exchange;

         return count($Calls) === 1
            ? $Raw($message, "{ \"resultType\" : \"input_required\", \"requestState\" :  {$state} , \"x\":[1,{\"y\":\"}\"}] }")
            : $Raw($message, '{"resultType":"complete","content":[]}');
      });
      $result = (new MCP_Client($Loopback, 'App', '1'))->call('x', ['a' => 1]);
      $resent = $Calls[1]->message ?? '';
      yield assert(
         assertion: count($Calls) === 2 && str_contains($resent, "\"requestState\":{$state}")
            && $Calls[1]->id !== $Calls[0]->id && str_contains($resent, '"arguments":{"a":1}')
            && ($result['resultType'] ?? null) === 'complete',
         description: "input_required: resent once with the raw requestState and a new id (got {$resent})"
      );
      // @ input_required forever: bounded
      $Calls = [];
      $Loopback = $Remote(static function (array $message, Exchange $Exchange) use (&$Calls, $Raw): Reply {
         $Calls[] = $Exchange;

         return $Raw($message, '{"resultType":"input_required","requestState":"again"}');
      });
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && count($Calls) === MCP_Client::RESENDS + 1,
         description: 'input_required is resent at most MCP_Client::RESENDS times (sent ' . count($Calls) . ')'
      );
      // @ inputRequests: refused at once
      $Calls = [];
      $Loopback = $Remote(static function (array $message, Exchange $Exchange) use (&$Calls, $Raw): Reply {
         $Calls[] = $Exchange;

         return $Raw($message, '{"resultType":"input_required","requestState":"s","inputRequests":{"a":{"method":"elicitation/create"}}}');
      });
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && count($Calls) === 1,
         description: 'input_required with inputRequests is refused, never resent'
      );
      // @ input_required without a state
      $Loopback = $Remote(static fn (array $message): Reply => $Raw($message, '{"resultType":"input_required"}'));
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol,
         description: 'input_required without a requestState is a Protocol failure'
      );

      // @ A remote error: a Rejection with its code, message and data
      $Loopback = $Remote(static fn (array $message): Reply => Loopback::refuse($message, 4242, 'Nope', ['why' => 'quota']));
      $Rejection = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call('x'));
      yield assert(
         assertion: $Rejection instanceof Rejection && $Rejection->getCode() === 4242 && $Rejection->getMessage() === 'Nope'
            && $Rejection->data === ['why' => 'quota'] && ($Rejection instanceof Fault) === false,
         description: 'a server error raises a Rejection with its code, message and data — never a Fault'
      );
      // @ A Bootgly server whose tool lets the Rejection escape: -32603, nothing of the remote
      $Inner = $Remote(static fn (array $message): Reply => Loopback::refuse($message, MCP::UNSUPPORTED_VERSION, 'Unsupported protocol version', ['supported' => ['secret-revision']]));
      $Server = new MCP(
         name: 'Front',
         version: '1',
         Lister: static fn (mixed $context): array => [['name' => 'proxy']],
         Caller: static fn (string $name, array $arguments, mixed $context): array => (new MCP_Client($Inner, 'Front', '1'))->call('x')
      );
      $Server->handle('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}');
      $answer = (string) $Server->handle('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"proxy","arguments":{}}}');
      yield assert(
         assertion: str_contains($answer, '"code":-32603') && str_contains($answer, '32022') === false
            && str_contains($answer, 'secret-revision') === false,
         description: "an escaping Rejection is answered -32603 without the remote code or data (got {$answer})"
      );

      // @@ Answers that are not this request's
      $Wrong = [
         'another id' => static fn (array $message): Reply => new Reply(message: '{"jsonrpc":"2.0","id":999,"result":{}}'),
         'no JSON-RPC' => static fn (array $message): Reply => new Reply(message: '{"result":{}}'),
         'a list result' => static fn (array $message): Reply => $Raw($message, '[1]'),
         'an error without a message' => static fn (array $message): Reply => new Reply(message: "{\"jsonrpc\":\"2.0\",\"id\":{$message['id']},\"error\":{\"code\":1}}"),
         'an error for another id' => static fn (array $message): Reply => new Reply(message: '{"jsonrpc":"2.0","id":999,"error":{"code":1,"message":"x"}}'),
         'nothing' => static fn (array $message): Reply => new Reply()
      ];
      foreach ($Wrong as $case => $Answer) {
         $Failure = $Catch(static fn () => (new MCP_Client($Remote($Answer), 'App', '1'))->call('x'));
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol,
            description: "{$case}: a Protocol failure"
         );
      }

      // @ Ids never reused, failures included
      $Loopback = $Remote(static fn (array $message): Reply => $Raw($message, '{"resultType":"input_required","requestState":"s"}'));
      $Client = new MCP_Client($Loopback, 'App', '1');
      $Catch(static fn () => $Client->call('x'));
      $Catch(static fn () => $Client->call('x'));
      $ids = array_values(array_filter(array_map(static fn (Exchange $Exchange): null|int => $Exchange->id, $Loopback->Exchanges)));
      yield assert(
         assertion: count(array_unique($ids)) === count($ids) && count($ids) === 2 + 2 * (MCP_Client::RESENDS + 1),
         description: 'ids are never reused across resends and failed calls (got ' . json_encode($ids) . ')'
      );
   }
);
