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


use const PHP_BINARY;
use function assert;
use function json_decode;
use function json_encode;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\CLI\MCP\Client;


/**
 * A request past its deadline fails with `Timeout`, and the server is told:
 * `notifications/cancelled` naming the request, in both eras. Its late
 * answer is dropped — the next request gets its own answer, never the
 * late one.
 */
return new Test(
   description: 'CLI\MCP\Client: timeout, cancellation and the late answer',
   test: function () {
      // !
      $child = __DIR__ . '/child.php';

      // @@
      foreach (['legacy', 'stateless'] as $era) {
         // ! An argv of its own: no era cached by another case, so the ids are known
         $Transport = new Client([PHP_BINARY, $child, $era, 'timeout'], timeout: 1);
         $Client = new MCP_Client($Transport, 'App', '1');
         $Client->call('echo');

         // @ Past the deadline
         $Failure = null;
         try {
            $Client->call('slow', ['ms' => 1300]);
         }
         catch (Throwable $Throwable) {
            $Failure = $Throwable;
         }
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Timeout,
            description: "{$era}: a request past its deadline is a Timeout failure"
         );

         // @ The next request: its own answer; the server got the cancellation
         $result = $Client->call('cancels');
         $cancels = json_decode($result['content'][0]['text'] ?? 'null', true);
         yield assert(
            assertion: $cancels === [$era === 'legacy' ? 4 : 3],
            description: "{$era}: notifications/cancelled named the request, the late answer was dropped (got " . json_encode($result) . ')'
         );
         $Client->close();
      }
   }
);
