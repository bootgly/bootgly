<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


use const INF;
use const NAN;
use const PHP_BINARY;
use const PHP_INT_MAX;
use function assert;
use function json_encode;
use InvalidArgumentException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\CLI\MCP\Client;


/**
 * A timeout past the range of the monotonic clock in nanoseconds — `INF`,
 * `PHP_INT_MAX`, `1e10` seconds — waits without a deadline, as the HTTP
 * transport does with the same values: the call completes (never a failed
 * cast, never a deadline already past). `NAN`, no positive number, is
 * refused at construction.
 */
return new Test(
   description: 'CLI\MCP\Client: a timeout past the clock range waits without a deadline',
   test: function () {
      // !
      $child = __DIR__ . '/child.php';

      // @@
      foreach (['INF' => INF, 'PHP_INT_MAX' => PHP_INT_MAX, '1e10' => 1e10] as $case => $timeout) {
         try {
            $Client = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy'], timeout: $timeout), 'App', '1');
            $answer = $Client->call('echo', ['case' => $case])['content'][0]['text'] ?? null;
            $Client->close();
         }
         catch (Throwable $Throwable) {
            $class = $Throwable::class;
            $answer = "{$class}: {$Throwable->getMessage()}";
         }
         yield assert(
            assertion: $answer === json_encode(['case' => $case]),
            description: "a timeout of {$case} seconds waits without a deadline: the call completes (got " . json_encode($answer) . ')'
         );
      }

      // @ NAN is no positive number
      $Thrown = null;
      try {
         new Client([PHP_BINARY, $child], timeout: NAN);
      }
      catch (Throwable $Throwable) {
         $Thrown = $Throwable;
      }
      yield assert(
         assertion: $Thrown instanceof InvalidArgumentException,
         description: 'a NAN timeout is refused at construction'
      );
   }
);
