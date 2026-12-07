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
use Bootgly\WPI\Endpoints\Servers\Resuming;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — an empty encode still resumes the protocol unit.
 *
 * An encoder with nothing to write yet (a response produced later, a
 * protocol whose output waits on the writer) returns an empty buffer; the
 * ordered writer then drains what it owes and resumes the connection's
 * `Resuming` unit. The first response of the pipelined read is held when
 * the second encodes empty:
 *
 * - the unit is resumed once, as when nothing is held;
 * - the held response leaves before it, and the third one after.
 */
return new Test(
   description: 'TCP_Server_CLI: an empty encode drains what is held and still resumes the protocol unit',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      try {
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         $Unit = new class implements Resuming {
            public int $resumes = 0;

            public function resume (): void
            {
               $this->resumes++;
            }
         };
         $Connection->decoded = $Unit;
         // ! The second response has nothing to write yet
         Responder::$Hooks[2] = static fn (): string => '';

         // @
         $Connection->reading($Socket);

         yield assert(
            assertion: $Unit->resumes === 1,
            description: "the protocol unit is resumed once (got: {$Unit->resumes})"
         );
         yield assert(
            assertion: Wire::$calls === ['R1', 'R3'],
            description: "the held response leaves before the empty encode, the third one after (got: {$show(Wire::$calls)})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
