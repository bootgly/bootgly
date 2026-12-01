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
   description: 'Cache(APCu): a tag index keeps the longest lifetime written to it, so invalidate() still finds its longest-lived member (requires ext-apcu with apc.enable_cli)',
   skip: extension_loaded('apcu') === false || apcu_enabled() === false,
   test: function () {
      $prefix = 'apcu-tag-life:' . uniqid('', true) . ':';
      $Cache = new Cache([
         'driver' => 'apcu',
         'prefix' => $prefix,
      ]);
      $Driver = $Cache->Driver;

      try {
         // @ A long member, then a short one: the index keeps the long lifetime
         $Driver->store("{$prefix}long", 'v', 600, ['shrink']);
         $Driver->store("{$prefix}short", 'v', 1, ['shrink']);
         $remain = $Driver->remain("{$prefix}@tag:shrink");
         yield assert(
            assertion: $remain >= 590,
            description: "a shorter member does not shorten the index (remain {$remain})"
         );

         // @ A short member, then a long one: the index grows
         $Driver->store("{$prefix}short2", 'v', 1, ['grow']);
         $Driver->store("{$prefix}long2", 'v', 600, ['grow']);
         $remain = $Driver->remain("{$prefix}@tag:grow");
         yield assert(
            assertion: $remain >= 590,
            description: "a longer member extends the index (remain {$remain})"
         );

         // @ A member written again with a longer TTL extends the index too
         $Driver->store("{$prefix}again", 'v', 1, ['again']);
         $Driver->store("{$prefix}again", 'v', 600, ['again']);
         $remain = $Driver->remain("{$prefix}@tag:again");
         yield assert(
            assertion: $remain >= 590,
            description: "an existing member written again extends the index (remain {$remain})"
         );

         // @ A member with no expiry keeps the index forever
         $Driver->store("{$prefix}forever", 'v', 0, ['forever']);
         $Driver->store("{$prefix}brief", 'v', 1, ['forever']);
         $remain = $Driver->remain("{$prefix}@tag:forever");
         yield assert(
            assertion: $remain === -1,
            description: "a member with no expiry keeps the index without expiry (remain {$remain})"
         );

         // @ A finite index, then a member with no expiry: the index loses its expiry
         $Driver->store("{$prefix}finite", 'v', 600, ['unbound']);
         $Driver->store("{$prefix}endless", 'v', 0, ['unbound']);
         $remain = $Driver->remain("{$prefix}@tag:unbound");
         yield assert(
            assertion: $remain === -1,
            description: "a member with no expiry lifts a finite index's expiry (remain {$remain})"
         );

         // ! Start of a second: the 1 s members below expire on whole-second boundaries
         $now = microtime(true);
         usleep((int) ((ceil($now) - $now) * 1_000_000) + 50_000);
         $Driver->store("{$prefix}edge", 'v', 1, ['edge']);
         $Driver->store("{$prefix}floor", 'v', 1, ['floor']);
         $Driver->store("{$prefix}late", 'v', 600, ['late']);
         $Driver->store("{$prefix}brief2", 'v', 1, ['late']);

         // @ A finite index in its last second stays finite when a member joins it
         usleep(1_000_000);
         $Driver->store("{$prefix}edge2", 'v', 5, ['edge']);
         $remain = $Driver->remain("{$prefix}@tag:edge");
         yield assert(
            assertion: $remain >= 1 && $remain <= 5,
            description: "an index in its last second keeps a finite lifetime (remain {$remain})"
         );
         // @ ... even when the member that joins it is already gone (TTL -1)
         $Driver->store("{$prefix}dead", 'v', -1, ['floor']);
         $remain = $Driver->remain("{$prefix}@tag:floor");
         yield assert(
            assertion: $remain >= 1 && $remain <= 2,
            description: "an index in its last second joined by an expired member stays finite (remain {$remain})"
         );

         // @ invalidate() reaches the long-lived member after the short one expired
         usleep(1_100_000);
         $brief = $Driver->fetch("{$prefix}brief2");
         $Driver->invalidate('late');
         $value = $Driver->fetch("{$prefix}late");
         yield assert(
            assertion: $brief === null && $value === null,
            description: 'invalidate() removes the long-lived member once the short one expired: ' . json_encode([$brief, $value])
         );
      }
      finally {
         // ! Release
         $Cache->clear();
      }
   }
);
