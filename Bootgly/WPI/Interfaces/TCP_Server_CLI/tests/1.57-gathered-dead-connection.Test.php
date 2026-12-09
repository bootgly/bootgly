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
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — nothing is held for a connection that is no longer
 * established.
 *
 * - The decoder closes the connection on the first request of a pipelined
 *   read and still answers it complete: its response is not held for the
 *   closed connection — nothing is held once the read returns, nothing is
 *   written, and no pipelined request is decoded.
 * - The encoder of the second response closes the connection while the
 *   first is held, then returns a response anyway: the held response leaves
 *   through the close, the late one is not held, and the third request is
 *   never decoded.
 */
return new Test(
   description: 'TCP_Server_CLI: nothing is held for a connection that is no longer established',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);
      $Gathered = new ReflectionProperty(Packages::class, 'gathered');
      $Gathering = new ReflectionProperty(Packages::class, 'gathering');

      try {
         // # Closed by the decoder of the first request
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         $Bench->Framer->Hooks[1] = static function (Packages $Package): null {
            $Package->Connection->close();

            return null;
         };

         // @
         $Connection->reading($Socket);

         $held = [$Gathered->getValue($Connection), $Gathering->getValue($Connection)];
         yield assert(
            assertion: $held === ['', false] && $Connection->status === Connections::STATUS_CLOSED,
            description: "decoder close: nothing is held for the closed connection (got: {$show($held)})"
         );
         yield assert(
            assertion: Wire::$written === '' && $Bench->Framer->decoded === ['REQ1REQ2REQ3'],
            description: "decoder close: nothing is written, and no pipelined request is decoded (got: {$show(Wire::$written)})"
         );

         // # Closed by the encoder of the second response
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         Responder::$Hooks[2] = static function (Packages $Package): string {
            $Package->Connection->close();

            return 'X';
         };

         // @
         $Connection->reading($Socket);

         yield assert(
            assertion: Wire::$written === 'R1' && $Connection->status === Connections::STATUS_CLOSED,
            description: "encoder close: the held response leaves through the close, and nothing after it (got: {$show(Wire::$written)})"
         );
         yield assert(
            assertion: $Gathered->getValue($Connection) === ''
               && $Bench->Framer->decoded === ['REQ1REQ2REQ3', 'REQ2REQ3'],
            description: "encoder close: the late response is not held, and the third request is never decoded (got: {$show($Bench->Framer->decoded)})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
