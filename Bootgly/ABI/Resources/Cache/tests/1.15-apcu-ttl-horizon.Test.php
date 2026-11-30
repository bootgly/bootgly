<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(APCu): the driver stores a TTL past 2^31 - 1 as 2^31 - 1 and a negative one as gone at once, never a wrapped one (requires ext-apcu with apc.enable_cli)',
   skip: extension_loaded('apcu') === false || apcu_enabled() === false,
   test: function () {
      // ! Driven on the driver itself: the facade already saturates at Cache::HORIZON
      $prefix = 'apcu-horizon:' . uniqid('', true) . ':';
      $Cache = new Cache([
         'driver' => 'apcu',
         'prefix' => $prefix,
      ]);
      $Driver = $Cache->Driver;
      $floor = Cache::HORIZON - 60;

      try {
         // @@ 2^31 wrapped negative (gone at once), 2^32 + 5 to 5 s, PHP_INT_MAX negative
         foreach ([2_147_483_648, 4_294_967_301, PHP_INT_MAX] as $TTL) {
            $Driver->store("{$prefix}s{$TTL}", 'v', $TTL);
            $remain = $Driver->remain("{$prefix}s{$TTL}");
            yield assert(
               assertion: $Driver->fetch("{$prefix}s{$TTL}") === 'v' && $remain >= $floor,
               description: "store() with TTL {$TTL} keeps the value about HORIZON seconds (remain {$remain})"
            );

            $Driver->create("{$prefix}c{$TTL}", 'v', $TTL);
            $remain = $Driver->remain("{$prefix}c{$TTL}");
            yield assert(
               assertion: $Driver->fetch("{$prefix}c{$TTL}") === 'v' && $remain >= $floor,
               description: "create() with TTL {$TTL} keeps the value about HORIZON seconds (remain {$remain})"
            );

            $first = $Driver->increment("{$prefix}i{$TTL}", 1, $TTL);
            $second = $Driver->increment("{$prefix}i{$TTL}", 1, $TTL);
            $remain = $Driver->remain("{$prefix}i{$TTL}");
            yield assert(
               assertion: $first === 1 && $second === 2 && $remain >= $floor,
               description: "increment() with TTL {$TTL} counts and keeps the counter about HORIZON seconds ({$first}, {$second}, remain {$remain})"
            );

            $Driver->store("{$prefix}t{$TTL}", 'v', $TTL, ["tag{$TTL}"]);
            $remain = $Driver->remain("{$prefix}@tag:tag{$TTL}");
            yield assert(
               assertion: $remain >= $floor,
               description: "a tag's index written with TTL {$TTL} lives about HORIZON seconds (remain {$remain})"
            );
         }

         // @@ -2^32 wrapped to 0 (forever), -2^32 + 5 to 5 s, PHP_INT_MIN to 0: every
         //   negative TTL is gone at once, as APCu keeps a small one
         foreach ([-4_294_967_296, -4_294_967_291, PHP_INT_MIN] as $TTL) {
            $Driver->store("{$prefix}n{$TTL}", 'v', $TTL);
            $Driver->create("{$prefix}m{$TTL}", 'v', $TTL);
            $counted = $Driver->increment("{$prefix}j{$TTL}", 1, $TTL);
            $found = [
               $Driver->fetch("{$prefix}n{$TTL}"),
               $Driver->fetch("{$prefix}m{$TTL}"),
               $Driver->remain("{$prefix}j{$TTL}"),
            ];
            $evidence = json_encode(['counted' => $counted, 'found' => $found]);
            yield assert(
               assertion: $found === [null, null, -2],
               description: "store(), create() and increment() with TTL {$TTL} keep nothing — {$evidence}"
            );
         }

         // @ Below HORIZON a TTL is kept as given
         $Driver->store("{$prefix}short", 'v', 30);
         $remain = $Driver->remain("{$prefix}short");
         yield assert(
            assertion: $remain >= 29 && $remain <= 30,
            description: "a TTL below HORIZON is kept as given (remain {$remain})"
         );
      }
      finally {
         // ! Release
         $Cache->clear();
      }
   }
);
