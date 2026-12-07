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
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a read unwound by a Throwable leaves its held responses
 * to the next read, which writes them before anything else.
 *
 * The third encode of a pipelined read throws while the first two responses
 * are held, and the caller of `reading()` catches it:
 *
 * - nothing reaches the wire while the read unwinds;
 * - the next read (the peer's end of stream) writes both held responses
 *   first, in one write.
 */
return new Test(
   description: 'TCP_Server_CLI: the responses a read unwound with still held leave first at the next read',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      try {
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         Responder::$Hooks[3] = static function (): string {
            throw new RuntimeException('The third encode failed.');
         };

         // @
         $thrown = false;
         try {
            $Connection->reading($Socket);
         }
         catch (RuntimeException) {
            $thrown = true;
         }
         $unwound = Wire::$calls;

         yield assert(
            assertion: $thrown && $unwound === [],
            description: "nothing reaches the wire while the read unwinds (got: {$show($unwound)})"
         );

         // @ The next readiness: the peer's end of stream
         $Connection->reading($Socket);

         yield assert(
            assertion: Wire::$calls === ['R1R2'],
            description: "the next read writes both held responses first, in one write (got: {$show(Wire::$calls)})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
