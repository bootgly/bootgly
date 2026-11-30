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
use function count;
use function json_encode;
use function str_contains;
use function str_repeat;
use Closure;
use InvalidArgumentException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\API\RPC\MCP_Client\tests\Loopback;


require_once __DIR__ . '/Loopback.php';


/**
 * Paging and arguments: a cursor (the empty string included) is sent back as
 * it came, `walk()` follows the pages and stops past `MCP_Client::TOOLS`
 * tools, `MCP_Client::BYTES` bytes or as many pages as tools; a listing
 * without a tools list is refused. `call()` refuses an empty name or a list
 * of arguments before sending anything.
 */
return new Test(
   description: 'MCP_Client: paging, its bounds and the call arguments',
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
      $Remote = static function (Closure $List): Loopback {
         return new Loopback(null, '', false, static function (Exchange $Exchange, array $message) use ($List): null|Reply {
            return match ($message['method'] ?? '') {
               'initialize' => Loopback::answer($message, ['protocolVersion' => '2025-11-25', 'capabilities' => ['tools' => []]]),
               'tools/list' => $List($message),
               default => null
            };
         });
      };

      // @ The pages, cursors sent back as they came — the empty one too
      $Cursors = [];
      $Loopback = $Remote(static function (array $message) use (&$Cursors): Reply {
         $cursor = $message['params']['cursor'] ?? null;
         $Cursors[] = $cursor;

         return match ($cursor) {
            null => Loopback::answer($message, ['tools' => [['name' => 'a']], 'nextCursor' => '']),
            '' => Loopback::answer($message, ['tools' => [['name' => 'b']], 'nextCursor' => 'c2']),
            default => Loopback::answer($message, ['tools' => [['name' => 'c']]])
         };
      });
      $Client = new MCP_Client($Loopback, 'App', '1');
      $tools = $Client->walk();
      yield assert(
         assertion: $tools === [['name' => 'a'], ['name' => 'b'], ['name' => 'c']] && $Cursors === [null, '', 'c2'],
         description: 'walk follows every page; an empty cursor is a cursor (got ' . json_encode($Cursors) . ')'
      );
      $first = $Loopback->Exchanges[3]->message;
      $second = $Loopback->Exchanges[4]->message;
      yield assert(
         assertion: str_contains($first, '"method":"tools/list","params":{}') && str_contains($second, '"params":{"cursor":""}'),
         description: "the first page sends no cursor, the next ones send theirs (got {$second})"
      );
      $page = $Client->list('c2');
      yield assert(
         assertion: $page === ['tools' => [['name' => 'c']]],
         description: 'list returns one page'
      );

      // @ The tools bound
      $Loopback = $Remote(static fn (array $message): Reply => Loopback::answer($message, ['tools' => array_fill(0, MCP_Client::TOOLS + 1, ['name' => 't'])]));
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->walk());
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol,
         description: 'more than MCP_Client::TOOLS tools: a Protocol failure'
      );
      // @ The pages bound
      $pages = 0;
      $Loopback = $Remote(static function (array $message) use (&$pages): Reply {
         $pages++;

         // ? A runaway walk ends here, so a missing bound fails the assertion, not the run
         return $pages > MCP_Client::TOOLS + 1
            ? Loopback::answer($message, ['tools' => []])
            : Loopback::answer($message, ['tools' => [], 'nextCursor' => 'more']);
      });
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->walk());
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $pages === MCP_Client::TOOLS + 1,
         description: "more pages than MCP_Client::TOOLS: a Protocol failure (read {$pages})"
      );
      // @ The bytes bound: two pages padded past it together
      $pages = 0;
      $padding = str_repeat(' ', (int) (MCP_Client::BYTES / 2) + 1024);
      $Loopback = $Remote(static function (array $message) use (&$pages, $padding): Reply {
         $pages++;

         return new Reply(message: "{\"jsonrpc\":\"2.0\",\"id\":{$message['id']},\"result\":{\"tools\":[],\"nextCursor\":\"n\"}}{$padding}");
      });
      $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->walk());
      unset($padding);
      yield assert(
         assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol && $pages === 2,
         description: "more than MCP_Client::BYTES bytes of pages: a Protocol failure (read {$pages} pages)"
      );

      // @@ Listings without a tools list
      foreach (['no tools' => ['x' => 1], 'tools as an object' => ['tools' => ['a' => ['name' => 'a']]], 'tools as a string' => ['tools' => 'a']] as $case => $result) {
         $Loopback = $Remote(static fn (array $message): Reply => Loopback::answer($message, $result));
         $Failure = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->list());
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Protocol,
            description: "a listing with {$case}: a Protocol failure"
         );
      }

      // @@ Arguments refused before sending
      foreach (['an empty name' => ['', []], 'a list of arguments' => ['x', [1, 2]]] as $case => [$name, $arguments]) {
         $Loopback = $Remote(static fn (array $message): Reply => Loopback::answer($message, ['tools' => []]));
         $Thrown = $Catch(static fn () => (new MCP_Client($Loopback, 'App', '1'))->call($name, $arguments));
         yield assert(
            assertion: $Thrown instanceof InvalidArgumentException && count($Loopback->Exchanges) === 0,
            description: "{$case}: refused before anything is sent"
         );
      }
   }
);
