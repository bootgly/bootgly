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


use function array_column;
use function array_filter;
use function array_keys;
use function array_values;
use function assert;
use function base64_encode;
use function count;
use function json_encode;
use function str_contains;
use function str_starts_with;
use Closure;
use InvalidArgumentException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * The `x-mcp-header` annotations (HTTP, stateless): a valid annotation —
 * a token naming a `string`, `integer` or `boolean` property reached through
 * `properties` — mirrors its argument as `Mcp-Param-{Name}` (Base64 when not
 * plain; omitted when absent or null); a tool with an invalid annotation is
 * left out of the listing and reported; the key as data (a property or a
 * `$defs` entry so named, inside `default`, `enum`, `const`, `examples`)
 * is no annotation. Off the stateless HTTP era the
 * annotations are ignored. An argument that cannot be a header is refused.
 */
return new Test(
   description: 'MCP_Client: x-mcp-header annotations and Mcp-Param headers',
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
      $string = static fn (string $header): array => ['type' => 'string', 'x-mcp-header' => $header];
      $Tools = [
         ['name' => 'good', 'inputSchema' => ['type' => 'object', 'properties' => [
            'region' => $string('Region'),
            'count' => ['type' => 'integer', 'x-mcp-header' => 'Count'],
            'flag' => ['type' => 'boolean', 'x-mcp-header' => 'Flag'],
            'outer' => ['type' => 'object', 'properties' => ['inner' => $string('Inner')]],
            'opt' => $string('Opt'),
            'plain' => ['type' => 'string']
         ]]],
         // ! The key as data, never an annotation: a name in a map of schemas, a value
         ['name' => 'named', 'inputSchema' => ['type' => 'object', 'properties' => ['x-mcp-header' => ['type' => 'string']], '$defs' => ['x-mcp-header' => ['type' => 'string']]]],
         ['name' => 'valued', 'inputSchema' => ['type' => 'object', 'properties' => ['h' => [
            'type' => 'object',
            'default' => ['x-mcp-header' => 'v'],
            'enum' => [['x-mcp-header' => 'w']],
            'const' => ['x-mcp-header' => 'x'],
            'examples' => [['x-mcp-header' => 'y']]
         ]]]],
         ['name' => 'requiring', 'inputSchema' => ['type' => 'object', 'properties' => ['x-mcp-header' => ['type' => 'string']],
            'required' => ['x-mcp-header'], 'dependentRequired' => ['x-mcp-header' => ['a']]]],
         // ! An annotation under a draft-07 `dependencies` map, behind a property named like a value keyword: left out
         ['name' => 'dependent', 'inputSchema' => ['type' => 'object', 'properties' => ['default' => ['type' => 'string']],
            'dependencies' => ['default' => ['properties' => ['q' => $string('Q')]]]]],
         ['name' => 'items', 'inputSchema' => ['type' => 'object', 'properties' => ['list' => ['type' => 'array', 'items' => $string('Item')]]]],
         ['name' => 'oneOf', 'inputSchema' => ['type' => 'object', 'properties' => ['v' => ['oneOf' => [$string('V')]]]]],
         ['name' => 'ref', 'inputSchema' => ['type' => 'object', 'properties' => ['v' => ['$ref' => '#/$defs/x']], '$defs' => ['x' => $string('V')]]],
         ['name' => 'number', 'inputSchema' => ['type' => 'object', 'properties' => ['v' => ['type' => 'number', 'x-mcp-header' => 'V']]]],
         ['name' => 'case', 'inputSchema' => ['type' => 'object', 'properties' => ['a' => $string('Region'), 'b' => $string('region')]]],
         ['name' => 'token', 'inputSchema' => ['type' => 'object', 'properties' => ['a' => $string('bad name')]]],
         ['name' => 'root', 'inputSchema' => ['type' => 'object', 'x-mcp-header' => 'Root', 'properties' => []]],
         ['name' => 'none']
      ];
      $Server = static function (bool $stateless) use ($Tools): Loopback {
         return new Loopback(null, '', true, static function (Exchange $Exchange, array $message) use ($Tools, $stateless): null|Reply {
            return match ($message['method'] ?? '') {
               'server/discover' => $stateless
                  ? Loopback::answer($message, ['supportedVersions' => ['2026-07-28'], 'capabilities' => ['tools' => []]], 200)
                  : Loopback::refuse($message, -32601, 'Method not found', status: 404),
               'initialize' => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]], 200, 's'),
               'tools/list' => Loopback::answer($message, ['tools' => $Tools], 200),
               'tools/call' => Loopback::answer($message, ['content' => []], 200),
               default => null
            };
         });
      };
      $Params = static function (Exchange $Exchange): array {
         $headers = [];
         foreach ($Exchange->headers as $name => $value) {
            if (str_starts_with($name, 'Mcp-Param-')) {
               $headers[$name] = $value;
            }
         }

         return $headers;
      };

      // @ The listing: invalid annotations left out, reported
      $Reports = [];
      $Loopback = $Server(true);
      $Client = new MCP_Client($Loopback, 'App', '1', static function (Failure $Failure) use (&$Reports): void {
         $Reports[] = $Failure;
      });
      $listed = array_column($Client->list()['tools'], 'name');
      yield assert(
         assertion: $listed === ['good', 'named', 'valued', 'requiring', 'none'],
         description: 'only the tools with valid annotations (or none) are listed (got ' . json_encode($listed) . ')'
      );
      $reported = array_values(array_filter(['dependent', 'items', 'oneOf', 'ref', 'number', 'case', 'token', 'root'], static function (string $name) use ($Reports): bool {
         foreach ($Reports as $Failure) {
            if ($Failure->kind === Kinds::Protocol && str_contains($Failure->getMessage(), "'{$name}'")) {
               return true;
            }
         }

         return false;
      }));
      yield assert(
         assertion: count($Reports) === 8 && count($reported) === 8,
         description: 'each tool left out is reported once, by name (got ' . json_encode($reported) . ')'
      );

      // @ The headers mirrored
      $Client->call('good', ['region' => 'eu', 'count' => 5, 'flag' => true, 'outer' => ['inner' => 'x'], 'opt' => null, 'plain' => 'p']);
      $mirrored = $Params($Loopback->Exchanges[count($Loopback->Exchanges) - 1]);
      yield assert(
         assertion: $mirrored === ['Mcp-Param-Region' => 'eu', 'Mcp-Param-Count' => '5', 'Mcp-Param-Flag' => 'true', 'Mcp-Param-Inner' => 'x'],
         description: 'string, integer, boolean and nested arguments are mirrored; a null one is omitted (got ' . json_encode($mirrored) . ')'
      );
      $Client->call('good', ['flag' => false]);
      $mirrored = $Params($Loopback->Exchanges[count($Loopback->Exchanges) - 1]);
      yield assert(
         assertion: $mirrored === ['Mcp-Param-Flag' => 'false'],
         description: 'absent arguments are omitted; false is "false"'
      );

      // @@ String values
      $Values = [
         'é' => '=?base64?' . base64_encode('é') . '?=',
         "a\nb" => '=?base64?' . base64_encode("a\nb") . '?=',
         "a\tb" => '=?base64?' . base64_encode("a\tb") . '?=',
         ' pad ' => '=?base64?' . base64_encode(' pad ') . '?=',
         '=?base64?eA==?=' => '=?base64?' . base64_encode('=?base64?eA==?=') . '?=',
         "a\0b" => '=?base64?' . base64_encode("a\0b") . '?=',
         'us-east 1' => 'us-east 1',
         '' => ''
      ];
      foreach ($Values as $value => $header) {
         $Client->call('good', ['region' => (string) $value]);
         $sent = $Params($Loopback->Exchanges[count($Loopback->Exchanges) - 1])['Mcp-Param-Region'] ?? null;
         yield assert(
            assertion: $sent === $header,
            description: 'Mcp-Param-Region for ' . json_encode((string) $value) . " is {$header} (got " . json_encode($sent) . ')'
         );
      }
      // @ Integers at the safe bound
      $Client->call('good', ['count' => -9_007_199_254_740_991]);
      $sent = $Params($Loopback->Exchanges[count($Loopback->Exchanges) - 1])['Mcp-Param-Count'] ?? null;
      yield assert(
         assertion: $sent === '-9007199254740991',
         description: 'an integer at the safe bound is mirrored'
      );

      // @@ Values that cannot be a header
      foreach (['an integer past the safe bound' => ['count' => 9_007_199_254_740_992], 'a float' => ['count' => 1.5], 'an array' => ['region' => ['x']]] as $case => $arguments) {
         $before = count($Loopback->Exchanges);
         $Thrown = $Catch(static fn () => $Client->call('good', $arguments));
         yield assert(
            assertion: $Thrown instanceof InvalidArgumentException && count($Loopback->Exchanges) === $before,
            description: "{$case}: refused before sending"
         );
      }

      // @ A first page starts the annotations over
      $Client->list();
      $Client->call('good', ['region' => 'eu']);
      yield assert(
         assertion: $Params($Loopback->Exchanges[count($Loopback->Exchanges) - 1]) === ['Mcp-Param-Region' => 'eu'],
         description: 'listing again keeps the annotations of the tools listed'
      );

      // @ Legacy: annotations ignored
      $Reports = [];
      $Loopback = $Server(false);
      $Client = new MCP_Client($Loopback, 'App', '1', static function (Failure $Failure) use (&$Reports): void {
         $Reports[] = $Failure;
      });
      $listed = array_column($Client->list()['tools'], 'name');
      $Client->call('good', ['region' => 'eu']);
      yield assert(
         assertion: count($listed) === count($Tools) && $Reports === []
            && array_keys($Params($Loopback->Exchanges[count($Loopback->Exchanges) - 1])) === [],
         description: 'in the legacy era every tool is listed and no Mcp-Param header is sent'
      );
   }
);
