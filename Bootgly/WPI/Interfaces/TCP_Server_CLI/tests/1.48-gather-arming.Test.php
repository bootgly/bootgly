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
 * Gathered write — only a read that carries more than one request gathers.
 * A read of one request writes its response at once, as it always did, and
 * pays nothing for the gather.
 *
 * - one request: the response is encoded with the gather unarmed, leaves
 *   in one write, and the connection counts that one write;
 * - two requests: both responses are encoded with the gather armed, and
 *   leave in one write.
 */
return new Test(
   description: 'TCP_Server_CLI: only a read of several pipelined requests gathers its responses',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);
      $Gathering = new ReflectionProperty(Packages::class, 'gathering');

      /**
       * Read `$input` and record, for each response, whether the gather was
       * armed while it was encoded.
       *
       * @return array{armed:array<int,bool>,calls:array<int,string>,writes:int}
       */
      $read = static function (string $input, int $responses) use ($Bench, $Gathering): array {
         $Connection = $Bench->connect($input);
         $Socket = $Connection->Socket;

         $armed = [];
         // @@
         for ($response = 1; $response <= $responses; $response++) {
            Responder::$Hooks[$response] = static function (Packages $Package, string $body) use ($Gathering, &$armed): string {
               $armed[] = $Gathering->getValue($Package);

               return $body;
            };
         }

         // @
         $Connection->reading($Socket);

         // :
         return [
            'armed' => $armed,
            'calls' => Wire::$calls,
            'writes' => $Connection->writes,
         ];
      };

      try {
         // # One request
         $single = $read('REQ1', 1);

         yield assert(
            assertion: $single['armed'] === [false],
            description: "one request: its response is encoded with the gather unarmed (got: {$show($single['armed'])})"
         );
         yield assert(
            assertion: $single['calls'] === ['R1'] && $single['writes'] === 1,
            description: "one request: the response leaves in one write, the only one the connection counts (got: {$show($single['calls'])}, {$single['writes']} writes)"
         );

         // # Two requests
         $pipelined = $read('REQ1REQ2', 2);

         yield assert(
            assertion: $pipelined['armed'] === [true, true],
            description: "two requests: both responses are encoded with the gather armed (got: {$show($pipelined['armed'])})"
         );
         yield assert(
            assertion: $pipelined['calls'] === ['R1R2'],
            description: "two requests: both responses leave in one write (got: {$show($pipelined['calls'])})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
