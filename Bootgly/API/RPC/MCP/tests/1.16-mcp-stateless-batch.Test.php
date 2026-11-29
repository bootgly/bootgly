<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


use function assert;
use function chr;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;


/**
 * The stateless revision has no batches: with the switch on, a batch that
 * carries any stateless request is refused whole, decided on the decoded
 * requests — the revision key spelled plainly, with an escaped slash (`\/`)
 * or through a `\u` escape is the same key. Session batches keep today's
 * policy, and with the switch off a batch carrying the modern `_meta` is
 * answered entry by entry, as before.
 */
return new Test(
   description: 'RPC\MCP: a batch carrying a stateless request is refused whole',
   test: function () {
      // !
      $called = 0;
      $Build = static function (bool $stateless) use (&$called): MCP {
         return new MCP(
            name: 'Tester',
            version: '1',
            Lister: static function (mixed $context) use (&$called): array {
               $called++;

               return [];
            },
            Caller: static fn (string $name, array $arguments, mixed $context): array => ['content' => []],
            stateless: $stateless
         );
      };
      $On = $Build(true);
      $Off = $Build(false);
      $refused = '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Invalid Request"}}';
      $slash = chr(92);
      $capabilities = '"io.modelcontextprotocol/clientCapabilities":{}';
      $spellings = [
         'plain' => "\"io.modelcontextprotocol/protocolVersion\":\"2026-07-28\",{$capabilities}",
         'escaped slash' => "\"io.modelcontextprotocol{$slash}/protocolVersion\":\"2026-07-28\",{$capabilities}",
         'unicode escape' => "\"io.modelcontextprotocol/{$slash}u0070rotocolVersion\":\"2026-07-28\",{$capabilities}",
         'unicode escaped slash' => "\"io.modelcontextprotocol{$slash}u002fprotocolVersion\":\"2026-07-28\",{$capabilities}"
      ];

      // @@ Switch on: refused whole, whatever the spelling, wherever in the batch
      foreach ($spellings as $case => $meta) {
         $answer = $On->handle("[{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\"},{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"tools/list\",\"params\":{\"_meta\":{{$meta}}}}]");

         yield assert(
            assertion: $answer === $refused,
            description: "on, the key spelled {$case}: the whole batch is refused (got {$answer})"
         );
      }
      $answer = $On->handle("[{\"jsonrpc\":\"2.0\",\"method\":\"notifications/cancelled\",\"params\":{\"_meta\":{{$spellings['plain']}}}}]");
      yield assert(
         assertion: $answer === $refused,
         description: "on: a batch of one stateless notification is refused too (got {$answer})"
      );
      yield assert(
         assertion: $called === 0,
         description: 'no entry of a refused batch ran'
      );

      // @ Switch on: session batches as before
      $answer = $On->handle('[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{"note":"protocolVersion \\/ later"}}]');
      yield assert(
         assertion: $answer === '[{"jsonrpc":"2.0","id":1,"result":{}},{"jsonrpc":"2.0","id":2,"result":{"tools":[]}}]',
         description: "on: a session batch — even mentioning the key's words in a value — is answered (got {$answer})"
      );
      $answer = $On->handle('[{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"progressToken":"protocolVersion"}}}]');
      yield assert(
         assertion: $answer === '[{"jsonrpc":"2.0","id":1,"result":{"tools":[]}}]',
         description: "on: a _meta without the key is a session request in a batch (got {$answer})"
      );
      $answer = $On->handle('[{"jsonrpc":"2.0","id":1,"method":"initialize"}]');
      yield assert(
         assertion: $answer === $refused,
         description: "on: initialize in a batch is still refused (got {$answer})"
      );

      // @ Switch off: today's policy
      $answer = $Off->handle("[{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\",\"params\":{\"_meta\":{{$spellings['plain']}}}}]");
      yield assert(
         assertion: $answer === '[{"jsonrpc":"2.0","id":1,"result":{"tools":[]}}]',
         description: "off: a batch carrying the modern _meta is answered entry by entry (got {$answer})"
      );
   }
);
