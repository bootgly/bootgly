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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a write another writer makes while responses are held
 * leaves behind them.
 *
 * An encoder that writes through the transport while it builds the second
 * response — an interim `103` ahead of it — finds the first response
 * held:
 *
 * - the held response leaves first, in the same write call as the interim
 *   bytes;
 * - the wire keeps the order the responses were produced in: `R1`, the
 *   interim, `R2`, `R3`.
 */
return new Test(
   description: 'TCP_Server_CLI: a write made while responses are held leaves behind them',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      try {
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         // ! The second response writes an interim one ahead of itself
         Responder::$Hooks[2] = static function (Packages $Package, string $body): string {
            $Socket = $Package->Connection->Socket;
            $Package->writing($Socket, 3, '103');

            return $body;
         };

         // @
         $Connection->reading($Socket);

         yield assert(
            assertion: Wire::$written === 'R1103R2R3',
            description: "the wire keeps the order the bytes were produced in (got: {$show(Wire::$written)})"
         );
         yield assert(
            assertion: Wire::$calls === ['R1103', 'R2R3'],
            description: "the held response leaves in the same write call as the interim bytes (got: {$show(Wire::$calls)})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
