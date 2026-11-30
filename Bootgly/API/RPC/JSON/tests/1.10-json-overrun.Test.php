<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\JSON;


use const INF;
use function assert;
use function json_encode;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Events\Overrun;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON;


/**
 * A method that outruns its time budget — it throws an `Overrun` — is answered
 * `-32001 Request timed out` with the budget as `data.timeout`, not as an
 * internal error, and the Overrun still reaches the Reporter. A notification
 * gets no answer; any other Throwable is still `-32603 Internal error`. An
 * application's Overrun whose budget cannot be read (unset, a throwing hook, not
 * finite) is still `-32001`, without `data`, and never escapes the dispatcher —
 * the other answers of a batch survive it. A `Fault` that is also an Overrun keeps
 * its own code.
 */
return new Test(
   description: 'JSON: an Overrun is answered -32001 Request timed out with data.timeout, and reported',
   test: function () {
      // ! An overrun of 2.5 s, as an event loop delivers it
      $Overrun = new class (2.5) extends RuntimeException implements Overrun {
         public int|float $timeout;

         public function __construct (int|float $timeout)
         {
            $this->timeout = $timeout;

            parent::__construct("budget {$timeout}s elapsed");
         }
      };
      // ! Overruns an application may build badly
      $Unset = new class ('unset') extends RuntimeException implements Overrun {
         public int|float $timeout;
      };
      $Hooked = new class ('hooked') extends RuntimeException implements Overrun {
         public int|float $timeout {
            get => throw new RuntimeException('hook');
         }
      };
      $Infinite = new class (INF) extends RuntimeException implements Overrun {
         public int|float $timeout;

         public function __construct (int|float $timeout)
         {
            $this->timeout = $timeout;

            parent::__construct('infinite');
         }
      };
      $Faulted = new class (-32050, 'Busy') extends Fault implements Overrun {
         public int|float $timeout = 3;
      };
      $reported = [];
      $JSON = new JSON(
         [
            'park' => static function (array $params) use ($Overrun): never {
               throw $Overrun;
            },
            'unset' => static function (array $params) use ($Unset): never {
               throw $Unset;
            },
            'hooked' => static function (array $params) use ($Hooked): never {
               throw $Hooked;
            },
            'infinite' => static function (array $params) use ($Infinite): never {
               throw $Infinite;
            },
            'faulted' => static function (array $params) use ($Faulted): never {
               throw $Faulted;
            },
            'ok' => static fn (array $params): string => 'ok',
            'crash' => static function (array $params): never {
               throw new RuntimeException('crash');
            }
         ],
         Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reported): void {
            $reported[] = $Throwable instanceof Overrun ? 'overrun' : 'other';
         }
      );

      // @
      $answer = $JSON->handle('{"jsonrpc":"2.0","id":7,"method":"park"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":7,"error":{"code":-32001,"message":"Request timed out","data":{"timeout":2.5}}}'
            && JSON::REQUEST_TIMEOUT === -32001,
         description: "an Overrun is -32001 Request timed out with data.timeout: {$answer}"
      );

      $answer = $JSON->handle('{"jsonrpc":"2.0","method":"park"}');
      yield assert(
         assertion: $answer === null,
         description: 'a notification that overruns gets no answer'
      );

      $answer = $JSON->handle('{"jsonrpc":"2.0","id":8,"method":"crash"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":8,"error":{"code":-32603,"message":"Internal error"}}',
         description: "any other Throwable is still -32603 Internal error: {$answer}"
      );

      // @ A budget that cannot be read: still -32001, without data, nothing escapes
      $answers = [];
      foreach (['unset', 'hooked', 'infinite'] as $index => $method) {
         try {
            $answers[$method] = $JSON->handle("{\"jsonrpc\":\"2.0\",\"id\":{$index},\"method\":\"{$method}\"}");
         }
         catch (Throwable $Throwable) {
            $answers[$method] = 'ESCAPED: ' . $Throwable->getMessage();
         }
      }
      yield assert(
         assertion: $answers === [
            'unset' => '{"jsonrpc":"2.0","id":0,"error":{"code":-32001,"message":"Request timed out"}}',
            'hooked' => '{"jsonrpc":"2.0","id":1,"error":{"code":-32001,"message":"Request timed out"}}',
            'infinite' => '{"jsonrpc":"2.0","id":2,"error":{"code":-32001,"message":"Request timed out"}}',
         ],
         description: 'an Overrun whose budget is unset, thrown from a hook or not finite is -32001 without data — ' . json_encode($answers)
      );

      try {
         $answer = $JSON->handle('[{"jsonrpc":"2.0","id":1,"method":"ok"},{"jsonrpc":"2.0","id":2,"method":"hooked"},{"jsonrpc":"2.0","id":3,"method":"ok"}]');
      }
      catch (Throwable $Throwable) {
         $answer = 'ESCAPED: ' . $Throwable->getMessage();
      }
      yield assert(
         assertion: $answer === '[{"jsonrpc":"2.0","id":1,"result":"ok"},{"jsonrpc":"2.0","id":2,"error":{"code":-32001,"message":"Request timed out"}},{"jsonrpc":"2.0","id":3,"result":"ok"}]',
         description: "an overrun inside a batch leaves the other answers in place: {$answer}"
      );

      $answer = $JSON->handle('{"jsonrpc":"2.0","id":9,"method":"faulted"}');
      yield assert(
         assertion: $answer === '{"jsonrpc":"2.0","id":9,"error":{"code":-32050,"message":"Busy"}}',
         description: "a Fault that is also an Overrun keeps its own code: {$answer}"
      );

      yield assert(
         assertion: $reported === ['overrun', 'overrun', 'other', 'overrun', 'overrun', 'overrun', 'overrun'],
         description: 'every failure reaches the Reporter, the overruns included — ' . json_encode($reported)
      );
   }
);
