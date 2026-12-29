<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\JSON\Tests;


use const JSON_THROW_ON_ERROR;
use function assert;
use function json_decode;
use ValueError;

use Bootgly\ABI\Data\JSON;
use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ABI\Data\JSON\Merge;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'JSON facade delegates encode(), apply() and diff() consistently to JSON\Canonical and JSON\Merge',
   test: function () {
      $Original = json_decode(
         '{"z":1.0,"a":{"keep":true,"drop":"x"},"\uFB33":"high","\uD83D\uDE00":"emoji"}',
         false,
         512,
         JSON_THROW_ON_ERROR
      );
      $Desired = json_decode(
         '{"z":1e21,"a":{"keep":true,"added":[1,2]},"b":{},"c":[],"\uFB33":"high","\uD83D\uDE00":"emoji"}',
         false,
         512,
         JSON_THROW_ON_ERROR
      );

      $Patch = JSON::diff($Original, $Desired);
      $Rebuilt = JSON::apply($Original, $Patch);

      yield assert(
         assertion: JSON::encode($Rebuilt) === JSON::encode($Desired)
            && JSON::encode($Rebuilt) === Canonical::encode($Desired)
            && JSON::encode($Patch) === Canonical::encode(Merge::diff($Original, $Desired))
            && JSON::encode($Rebuilt) === '{"a":{"added":[1,2],"keep":true},"b":{},"c":[],"z":1e+21,'
               . "\"\u{1f600}\":\"emoji\",\"\u{fb33}\":\"high\"}",
         description: 'JSON::diff(), JSON::apply() and JSON::encode() compose cleanly end-to-end'
      );

      // # Depth argument forwarding
      $encodeExceeded = false;
      try {
         JSON::encode([[1]], 1);
      }
      catch (ValueError) {
         $encodeExceeded = true;
      }
      $applyExceeded = false;
      try {
         JSON::apply(['a' => ['b' => 1]], ['a' => ['b' => 2]], 1);
      }
      catch (ValueError) {
         $applyExceeded = true;
      }
      $diffExceeded = false;
      try {
         JSON::diff(['a' => ['b' => 1]], ['a' => ['b' => 2]], 1);
      }
      catch (ValueError) {
         $diffExceeded = true;
      }

      yield assert(
         assertion: $encodeExceeded === true
            && $applyExceeded === true
            && $diffExceeded === true,
         description: 'JSON facade forwards $depth to Canonical::encode(), Merge::apply() and Merge::diff()'
      );
   }
);
