<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use function assert;
use function json_encode;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — responses held when the connection closes still leave,
 * in one best-effort write.
 *
 * The decoder closes the connection on the third request of a pipelined
 * read while the first two responses are held:
 *
 * - a socket with room: both responses reach the wire, and the wire is
 *   whole;
 * - a socket that takes 3 bytes: what it took reaches the wire, and the
 *   wire is marked truncated — it ends mid-response;
 * - either way the connection is closed when the read returns, and the
 *   server's write counters count that write and the bytes it took.
 */
return new Test(
   description: 'TCP_Server_CLI: responses held when the connection closes still leave, in one best-effort write',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      /**
       * Read three pipelined requests over a socket that accepts the writes
       * as `$script` says, the decoder closing the connection on the third.
       *
       * @param array<int,null|int> $script
       *
       * @return array<string,mixed>
       */
      $close = static function (array $script) use ($Bench): array {
         $Connection = $Bench->connect('REQ1REQ2REQ3', $script);
         $Socket = $Connection->Socket;
         $Bench->Framer->Hooks[3] = static function (Packages $Package): States {
            $Package->Connection->close();

            return States::Rejected;
         };
         Connections::$stats = true;
         $writes = Connections::$writes;
         $written = Connections::$written;

         // @
         $Connection->reading($Socket);

         // :
         return [
            'calls' => Wire::$calls,
            'truncated' => $Connection->truncated,
            'closed' => $Connection->status === Connections::STATUS_CLOSED,
            'counted' => [Connections::$writes - $writes, Connections::$written - $written],
         ];
      };

      try {
         // # A socket with room
         $whole = $Bench->settle(static fn (): array => $close([]));

         yield assert(
            assertion: $whole['calls'] === ['R1R2'] && $whole['truncated'] === false,
            description: "a socket with room: both held responses leave in one write, and the wire is whole (got: {$show($whole)})"
         );
         yield assert(
            assertion: $whole['closed'],
            description: 'a socket with room: the connection is closed when the read returns'
         );
         yield assert(
            assertion: $whole['counted'] === [1, 4],
            description: "a socket with room: the write counters count one write of 4 bytes (got: {$show($whole['counted'])})"
         );

         // # A socket that takes 3 bytes
         $short = $Bench->settle(static fn (): array => $close([3, 0]));

         yield assert(
            assertion: $short['calls'] === ['R1R', ''] && $short['truncated'] === true,
            description: "a short socket: what it took leaves, and the wire is marked truncated (got: {$show($short)})"
         );
         yield assert(
            assertion: $short['closed'],
            description: 'a short socket: the connection is closed when the read returns'
         );
         yield assert(
            assertion: $short['counted'] === [1, 3],
            description: "a short socket: the write counters count one write of the 3 bytes it took (got: {$show($short['counted'])})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
