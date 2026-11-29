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
use function func_get_args;
use function func_num_args;
use function implode;
use function json_decode;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;


/**
 * A stateless request's `_meta` reaches an application closure only when it
 * declares exactly one parameter after its signature, untyped or typed to
 * take an array: then it gets the `_meta` there. A closure that does not
 * declare it keeps its arity; a typed optional of another type keeps its
 * default; a variadic closure and a first-class callable of an internal
 * function never get it; a session request never passes it.
 */
return new Test(
   description: 'RPC\MCP: the request metadata argument — only to closures that declare it',
   test: function () {
      // !
      $seen = [];
      $MCP = new MCP(
         name: 'Tester',
         version: '1',
         // Declares it (untyped)
         Lister: static function (mixed $context, $meta = null) use (&$seen): array {
            $seen['Lister'] = [func_num_args(), $meta];

            return [];
         },
         // Declares it, optional with a default
         Caller: static function (string $name, array $arguments, mixed $context, null|array $meta = ['default']) use (&$seen): array {
            $seen['Caller'] = [func_num_args(), $meta];

            return ['content' => []];
         },
         // Does not declare it: today's arity
         Resources: static function (mixed $context) use (&$seen): array {
            $seen['Resources'] = [func_num_args()];

            return [];
         },
         // Typed optional of another type: keeps its default
         Templates: static function (mixed $context, int $limit = 7) use (&$seen): array {
            $seen['Templates'] = [func_num_args(), $limit];

            return [];
         },
         // Variadic, one parameter past its signature: never
         Reader: static function (string $URI, mixed $context, mixed ...$rest) use (&$seen): array {
            $seen['Reader'] = [func_num_args(), $rest];

            return [];
         },
         // A first-class callable of an internal function, one optional
         // array parameter past its signature: never
         Prompts: implode(...),
         // Declares it, typed mixed
         Prompter: static function (string $name, array $arguments, mixed $context, mixed $meta = 'absent') use (&$seen): array {
            $seen['Prompter'] = [func_num_args(), $meta, func_get_args()[2]];

            return ['messages' => []];
         },
         stateless: true
      );
      $meta = [
         'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
         'io.modelcontextprotocol/clientCapabilities' => ['elicitation' => []],
         'io.modelcontextprotocol/clientInfo' => ['name' => 'client', 'version' => '2']
      ];
      $fields = '"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{"elicitation":{}},"io.modelcontextprotocol/clientInfo":{"name":"client","version":"2"}}';
      $Send = static function (string $method, string $params) use ($MCP): mixed {
         return json_decode((string) $MCP->handle("{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"{$method}\",\"params\":{{$params}}}", ['user' => 'u']), true);
      };

      // @ Stateless requests
      $Send('tools/list', $fields);
      $Send('tools/call', "\"name\":\"echo\",{$fields}");
      $Send('resources/list', $fields);
      $Send('resources/templates/list', $fields);
      $Send('resources/read', "\"uri\":\"x:/a\",{$fields}");
      $prompts = $Send('prompts/list', $fields);
      $Send('prompts/get', "\"name\":\"p\",{$fields}");

      yield assert(
         assertion: $seen['Lister'] === [2, $meta],
         description: 'an untyped extra parameter receives the request _meta'
      );
      yield assert(
         assertion: $seen['Caller'] === [4, $meta],
         description: 'a null|array extra parameter receives the request _meta'
      );
      yield assert(
         assertion: $seen['Prompter'] === [4, $meta, ['user' => 'u']],
         description: 'a mixed extra parameter receives the request _meta, after the context'
      );
      yield assert(
         assertion: $seen['Resources'] === [1],
         description: 'a closure that does not declare it keeps its arity'
      );
      yield assert(
         assertion: $seen['Templates'] === [1, 7],
         description: 'a typed optional of another type is not given it and keeps its default'
      );
      yield assert(
         assertion: $seen['Reader'] === [2, []],
         description: 'a variadic closure never gets it'
      );
      yield assert(
         assertion: ($prompts['result']['prompts'] ?? null) === 'u',
         description: 'a first-class callable of an internal function works and never gets it'
      );

      // @ Session requests never pass it
      $seen = [];
      $Send('tools/list', '');
      $Send('tools/call', '"name":"echo"');
      $Send('prompts/get', '"name":"p"');
      yield assert(
         assertion: $seen['Lister'] === [1, null] && $seen['Caller'] === [3, ['default']] && $seen['Prompter'] === [3, 'absent', ['user' => 'u']],
         description: 'on a session request, every closure gets exactly today\'s arguments; declared defaults stay'
      );
   }
);
