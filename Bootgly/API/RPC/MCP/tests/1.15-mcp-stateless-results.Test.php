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
use function count;
use function json_decode;
use ArrayObject;
use JsonSerializable;
use stdClass;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON\Fault;
use Bootgly\API\RPC\MCP;


/**
 * A stateless result is normalized: an object is taken as JSON encodes it
 * (a `JsonSerializable` serialized — one returning itself by its public
 * properties —, an `ArrayObject` by its storage, any other object by its
 * public properties, its `_meta` too; one JSON cannot encode, as a cycle,
 * is an internal error); an empty one (`[]`, `null`, an empty
 * `stdClass`) becomes `{"resultType":"complete", …}`; a carried `resultType`
 * (`complete`, `input_required`) is kept, an unknown one, a list or a scalar
 * is an internal error, reported; the server joins `_meta` only when the
 * application did not set it, and the application's other `_meta` keys stay;
 * the six cacheable results carry `ttlMs`/`cacheScope`, the others do not.
 * An unknown resource is `-32602` on a stateless request and `-32002` on a
 * session one. Session requests get their results exactly as before.
 */
return new Test(
   description: 'RPC\MCP: stateless results — resultType, _meta, cache hints, unknown resources',
   test: function () {
      // ! A plain result object, as an application's DTO
      $DTO = new class {
         // * Data
         /** @var array<int,array<string,string>> */
         public array $content = [['type' => 'text', 'text' => 'dto']];
         public bool $isError = false;
         private string $secret = 'hidden';


         public function reveal (): string
         {
            return $this->secret;
         }
      };
      // A JsonSerializable that serializes to the object it wraps
      $Wrap = static fn (object $Inner): JsonSerializable => new class ($Inner) implements JsonSerializable {
         // * Data
         public object $Inner;


         public function __construct (object $Inner)
         {
            $this->Inner = $Inner;
         }

         public function jsonSerialize (): mixed
         {
            return $this->Inner;
         }
      };
      // A JsonSerializable that serializes to itself
      $Self = new class implements JsonSerializable {
         // * Data
         /** @var array<int,array<string,string>> */
         public array $content = [['type' => 'text', 'text' => 'self']];


         public function jsonSerialize (): mixed
         {
            return $this;
         }
      };
      // Two JsonSerializables serializing to each other
      $Ping = $Wrap(new stdClass);
      $Pong = $Wrap($Ping);
      $Ping->Inner = $Pong;
      $results = [
         'empty' => [],
         'null' => null,
         'object' => new stdClass,
         'filled object' => (object) ['content' => [], 'isError' => false],
         'serializable' => new class implements JsonSerializable {
            public function jsonSerialize (): mixed
            {
               return ['content' => [['type' => 'text', 'text' => 'hi']]];
            }
         },
         'dto' => $DTO,
         'serialized dto' => $Wrap($DTO),
         'twice serialized dto' => $Wrap($Wrap($DTO)),
         'self serializer' => $Self,
         'array object' => new ArrayObject(['content' => [['type' => 'text', 'text' => 'stored']]]),
         'signed zero' => new ArrayObject(['content' => [], 'zero' => -0.0, 'one' => 1.0]),
         'cycle' => $Ping,
         'serializable meta' => ['content' => [], '_meta' => new class implements JsonSerializable {
            public function jsonSerialize (): mixed
            {
               return ['vendor.example/trace' => 'y'];
            }
         }],
         'input required' => ['resultType' => 'input_required', 'requestState' => 'abc'],
         'complete carried' => ['resultType' => 'complete', 'content' => []],
         'application meta' => ['content' => [], '_meta' => ['vendor.example/trace' => 'x']],
         'application server' => ['content' => [], '_meta' => (object) ['io.modelcontextprotocol/serverInfo' => ['name' => 'App', 'version' => '9']]],
         'unknown type' => ['resultType' => 'task', 'content' => []],
         'list' => [1, 2],
         'scalar' => 'done',
         'list meta' => ['content' => [], '_meta' => ['a']]
      ];
      $reported = [];
      $MCP = new MCP(
         name: 'Tester',
         version: '1',
         Lister: static fn (mixed $context): array => [],
         Caller: static fn (string $name, array $arguments, mixed $context): mixed => $results[$name],
         Resources: static fn (mixed $context): array => [['uri' => 'x:/a', 'name' => 'a']],
         Templates: static fn (mixed $context): array => [],
         Reader: static function (string $URI, mixed $context): array {
            if ($URI !== 'x:/a') {
               throw new Fault(MCP::RESOURCE_NOT_FOUND, 'Resource not found', ['uri' => $URI]);
            }

            return [['uri' => $URI, 'text' => 'A']];
         },
         Prompts: static fn (mixed $context): array => [],
         Prompter: static fn (string $name, array $arguments, mixed $context): array => ['messages' => []],
         Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reported): void {
            $reported[] = $request['params']['name'] ?? $request['method'] ?? '?';
         },
         stateless: true
      );
      $meta = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}';
      $server = ['io.modelcontextprotocol/serverInfo' => ['name' => 'Tester', 'version' => '1']];
      $Call = static function (string $name) use ($MCP, $meta): string {
         return (string) $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"{$name}\",{$meta}}}");
      };

      // @ Empty results
      foreach (['empty', 'null', 'object'] as $case) {
         $answer = $Call($case);
         yield assert(
            assertion: $answer === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
            description: "an {$case} result gets resultType complete and the server (got {$answer})"
         );
      }
      // @ Objects and serializables
      $answer = $Call('filled object');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","content":[],"isError":false,"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: "a stdClass result keeps its members (got {$answer})"
      );
      $decoded = json_decode($Call('serializable'), true);
      yield assert(
         assertion: $decoded['result'] === ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'hi']], '_meta' => $server],
         description: 'a JsonSerializable result is serialized first'
      );
      foreach (['dto', 'serialized dto', 'twice serialized dto'] as $case) {
         $answer = $Call($case);
         yield assert(
            assertion: $answer === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","content":[{"type":"text","text":"dto"}],"isError":false,"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
            description: "a {$case} result is taken by its public properties, as in a session (got {$answer})"
         );
      }
      $decoded = json_decode($Call('self serializer'), true);
      yield assert(
         assertion: $decoded['result'] === ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'self']], '_meta' => $server],
         description: 'a JsonSerializable returning itself is taken by its public properties, as json_encode() takes it'
      );
      $decoded = json_decode($Call('array object'), true);
      yield assert(
         assertion: $decoded['result'] === ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => 'stored']], '_meta' => $server],
         description: 'an ArrayObject result is taken by its storage, as json_encode() takes it'
      );
      $answer = $Call('signed zero');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","content":[],"zero":-0,"one":1,"_meta":{"io.modelcontextprotocol/serverInfo":{"name":"Tester","version":"1"}}}}',
         description: "an object's floats come out as a session writes them, -0.0 included (got {$answer})"
      );
      $decoded = json_decode($Call('serializable meta'), true);
      yield assert(
         assertion: $decoded['result']['_meta'] === ['vendor.example/trace' => 'y'] + $server,
         description: 'a JsonSerializable _meta is serialized, then merged'
      );
      $answer = $MCP->handle('{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"dto"}}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":8,"result":{"content":[{"type":"text","text":"dto"}],"isError":false}}',
         description: "the same DTO on a session request (got {$answer})"
      );
      // @ A carried resultType is kept
      $decoded = json_decode($Call('input required'), true);
      yield assert(
         assertion: $decoded['result'] === ['resultType' => 'input_required', 'requestState' => 'abc', '_meta' => $server],
         description: 'a carried input_required is kept'
      );
      $decoded = json_decode($Call('complete carried'), true);
      yield assert(
         assertion: $decoded['result'] === ['resultType' => 'complete', 'content' => [], '_meta' => $server],
         description: 'a carried complete is kept once'
      );
      // @ The application's _meta is merged, never replaced
      $decoded = json_decode($Call('application meta'), true);
      yield assert(
         assertion: $decoded['result']['_meta'] === ['vendor.example/trace' => 'x'] + $server,
         description: "the application's _meta keys stay, the server joins them"
      );
      $decoded = json_decode($Call('application server'), true);
      yield assert(
         assertion: $decoded['result']['_meta'] === ['io.modelcontextprotocol/serverInfo' => ['name' => 'App', 'version' => '9']],
         description: "the application's own serverInfo wins"
      );

      // @@ Refused results: internal error, reported
      foreach (['unknown type', 'list', 'scalar', 'list meta', 'cycle'] as $case) {
         $answer = $Call($case);
         yield assert(
            assertion: $answer === '{"jsonrpc":"2.0","id":1,"error":{"code":-32603,"message":"Internal error"}}',
            description: "a result with {$case}: Internal error (got {$answer})"
         );
      }
      yield assert(
         assertion: $reported === ['unknown type', 'list', 'scalar', 'list meta', 'cycle'],
         description: 'each refused result was reported'
      );

      // @ Session requests: exactly as before
      $answer = $MCP->handle('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list"}}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":2,"result":[1,2]}',
         description: "a session request's result is sent as it is (got {$answer})"
      );
      $answer = $MCP->handle('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"empty"}}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":3,"result":{}}',
         description: "a session request's empty result is {} (got {$answer})"
      );

      // @@ The cache hints: on the six cacheable results only
      $cacheable = [
         'server/discover' => true,
         'tools/list' => true,
         'resources/list' => true,
         'resources/templates/list' => true,
         'resources/read' => true,
         'prompts/list' => true,
         'prompts/get' => false,
         'tools/call' => false
      ];
      foreach ($cacheable as $method => $hinted) {
         $answer = (string) $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":4,\"method\":\"{$method}\",\"params\":{\"name\":\"empty\",\"uri\":\"x:/a\",{$meta}}}");
         $result = json_decode($answer, true)['result'] ?? [];
         $hints = isset($result['ttlMs'], $result['cacheScope']) && $result['ttlMs'] === 0 && $result['cacheScope'] === 'private';

         yield assert(
            assertion: $hinted ? $hints : (isset($result['resultType']) && isset($result['ttlMs']) === false && isset($result['cacheScope']) === false),
            description: $hinted ? "{$method} carries ttlMs and cacheScope (got {$answer})" : "{$method} carries no cache hint (got {$answer})"
         );
      }
      $answer = $MCP->handle('{"jsonrpc":"2.0","id":5,"method":"resources/list"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":5,"result":{"resources":[{"uri":"x:/a","name":"a"}]}}',
         description: "a session list carries no cache hint (got {$answer})"
      );

      // @ An unknown resource, per era
      $answer = $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":6,\"method\":\"resources/read\",\"params\":{\"uri\":\"x:/b\",{$meta}}}");
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":6,"error":{"code":-32602,"message":"Resource not found","data":{"uri":"x:/b"}}}',
         description: "stateless: an unknown resource is -32602, message and data kept (got {$answer})"
      );
      $answer = $MCP->handle('{"jsonrpc":"2.0","id":7,"method":"resources/read","params":{"uri":"x:/b"}}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":7,"error":{"code":-32002,"message":"Resource not found","data":{"uri":"x:/b"}}}',
         description: "session: an unknown resource is still -32002 (got {$answer})"
      );
      yield assert(
         assertion: count($reported) === 5,
         description: 'an unknown resource is no internal failure'
      );
   }
);
