<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(File): store/fetch round-trips for scalars, arrays and objects',
   test: function () {
      $dir = sys_get_temp_dir() . '/bootgly-cache-test-' . uniqid('', true);
      // ! Objects are opt-in: the driver reconstructs only the classes the
      //   application declared, so a tampered store cannot revive a gadget
      $Cache = new Cache([
         'driver' => 'file',
         'path' => $dir,
         'prefix' => 't:',
         'classes' => [stdClass::class],
      ]);

      $Cache->store('s', 'string');
      $Cache->store('i', 42);
      $Cache->store('arr', ['a' => 1, 'b' => [2, 3]]);

      $Object = new stdClass();
      $Object->name = 'bootgly';
      $Cache->store('o', $Object);

      yield assert(
         assertion: $Cache->fetch('s') === 'string',
         description: 'String value round-trips'
      );
      yield assert(
         assertion: $Cache->fetch('i') === 42,
         description: 'Integer value round-trips'
      );
      yield assert(
         assertion: $Cache->fetch('arr') === ['a' => 1, 'b' => [2, 3]],
         description: 'Nested array round-trips'
      );

      $Fetched = $Cache->fetch('o');
      yield assert(
         assertion: $Fetched instanceof stdClass && $Fetched->name === 'bootgly',
         description: 'Declared object value round-trips'
      );
      yield assert(
         assertion: $Cache->fetch('missing') === null,
         description: 'Missing key returns null'
      );

      $Cache->clear();
   }
);
