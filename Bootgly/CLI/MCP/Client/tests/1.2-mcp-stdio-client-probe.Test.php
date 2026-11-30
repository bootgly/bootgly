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
use function hrtime;
use function json_encode;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\CLI\MCP\Client;


/**
 * The stdio probe: a child that answers `server/discover` with an error,
 * never answers it, or exits when it arrives is a legacy server — the client
 * opens a session (a new child after an exit) and the call completes. A child
 * that answers it speaks the stateless era.
 */
return new Test(
   description: 'CLI\MCP\Client: the probe answered by an error, silence, an exit or a discovery',
   test: function () {
      // !
      $child = __DIR__ . '/child.php';

      // @@
      foreach (['an error' => 'legacy', 'silence' => 'silent-probe', 'an exit' => 'exit-probe', 'a discovery' => 'stateless'] as $case => $mode) {
         $Transport = new Client([PHP_BINARY, $child, $mode], timeout: 2);
         $Client = new MCP_Client($Transport, 'App', '1');
         $started = hrtime(true);
         $result = $Client->call('echo', ['case' => $case]);
         $elapsed = (hrtime(true) - $started) / 1e9;
         $revision = $mode === 'stateless' ? MCP::STATELESS[0] : MCP::VERSIONS[0];

         yield assert(
            assertion: $Client->revision === $revision && ($result['content'][0]['text'] ?? null) === json_encode(['case' => $case]),
            description: "a probe answered by {$case}: {$revision}, the call completes (got {$Client->revision}, {$elapsed}s)"
         );
         $Client->close();
      }
   }
);
