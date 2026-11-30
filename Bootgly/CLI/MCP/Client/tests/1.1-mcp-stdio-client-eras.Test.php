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
use function dirname;
use function function_exists;
use function is_dir;
use function json_decode;
use function json_encode;
use function posix_kill;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\CLI\MCP\Client;


/**
 * Both eras end to end over stdio, against Bootgly's own stdio server: with
 * the stateless switch off the probe is refused (an error: legacy) and a
 * session opens; on, the probe is answered and each request goes alone. The
 * variables given reach the child; `close()` stops it (no process left), and
 * the next request starts a new one.
 */
return new Test(
   description: 'CLI\MCP\Client: both eras end to end against the stdio server',
   test: function () {
      // !
      $server = dirname(__DIR__, 2) . '/tests/stdio.php';
      $alive = static fn (int $pid): bool => $pid > 0 && (function_exists('posix_kill') ? posix_kill($pid, 0) : is_dir("/proc/{$pid}"));

      // @@
      foreach ([[false, MCP::VERSIONS[0]], [true, MCP::STATELESS[0]]] as [$stateless, $revision]) {
         $Transport = new Client([PHP_BINARY, $server], environment: ['MCP_STDIO_STATELESS' => $stateless ? '1' : '0', 'MCP_STDIO_USER' => 'ana'], timeout: 10);
         $Client = new MCP_Client($Transport, 'App', '1.0');
         $tools = $Client->walk();
         $result = $Client->call('echo', ['a' => 1]);
         $echoed = json_decode($result['content'][0]['text'] ?? 'null', true);
         $era = $stateless ? 'stateless' : 'legacy';

         yield assert(
            assertion: $Client->revision === $revision && $Client->stateless === $stateless,
            description: "{$era}: the revision {$revision} is agreed (got {$Client->revision})"
         );
         yield assert(
            assertion: ($tools[0]['name'] ?? null) === 'echo' && $echoed === ['arguments' => ['a' => 1], 'context' => 'ana'],
            description: "{$era}: tools listed and called; the given variable reached the child (got " . json_encode($echoed) . ')'
         );

         // @ close: the child is gone
         $pid = $Transport->pid;
         $generation = $Transport->generation;
         $Client->close();
         yield assert(
            assertion: $pid > 0 && $Transport->pid === 0 && $alive($pid) === false && $Transport->generation === $generation + 1,
            description: "{$era}: close() stops the child (pid {$pid}) and ends its generation"
         );

         // @ The next request: a new child
         $result = $Client->call('echo');
         yield assert(
            assertion: $Transport->pid > 0 && $Transport->pid !== $pid && isset($result['content']),
            description: "{$era}: the next request starts a new child"
         );
         $Client->close();
      }
   }
);
