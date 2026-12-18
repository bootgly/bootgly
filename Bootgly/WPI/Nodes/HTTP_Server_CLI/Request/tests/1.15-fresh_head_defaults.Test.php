<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Header;


/**
 * A Request that never decoded a head reads an empty one instead of throwing.
 *
 * `Header->raw` and `Header->length` were typed slots with no default that
 * only `define()` wrote, so `Header->raw`, `Header->length` and
 * `Request->raw` threw an `Error` on a Request built by hand — or on the
 * worker's `Server::$Request` before its first dispatch. A fresh Header now
 * holds what `Header::clear()` writes: `''` and `0`.
 */
return new Test(
   description: 'A never-decoded Request reads an empty head instead of throwing',
   test: function () {
      // !
      $Request = new Request;
      $read = static function (Closure $Read): mixed {
         try {
            return $Read();
         }
         catch (Error $Error) {
            return "Error: {$Error->getMessage()}";
         }
      };

      // @
      $fresh = [
         'Header->raw' => $read(static fn (): mixed => $Request->Header->raw),
         'Header->length' => $read(static fn (): mixed => $Request->Header->length),
         'Request->raw' => $read(static fn (): mixed => $Request->raw),
      ];
      $freshJSON = json_encode($fresh);

      yield assert(
         assertion: $fresh === [
            'Header->raw' => '',
            'Header->length' => 0,
            'Request->raw' => "  \r\n\r\n",
         ],
         description: "A fresh Request reads an empty head: {$freshJSON}",
      );

      // ! A Header that held a head and was cleared
      $Cleared = new Header;
      $Cleared->define("host: a\r\n");
      $definedWeight = $Cleared->weigh();
      $expectedWeight = Frame::weigh($Cleared->raw, $Cleared->fields);
      $Cleared->clear();
      $Header = new Header;

      yield assert(
         assertion: [$Header->raw, $Header->length] === [$Cleared->raw, $Cleared->length]
            && isSet($Header->raw, $Header->length)
            && $Header->weigh() === 0
            && $Cleared->weigh() === 0
            && $definedWeight === $expectedWeight
            && $definedWeight > 0,
         description: 'A fresh Header equals a cleared one, both slots are set, and weigh() matches Frame::weigh()',
      );
   }
);
