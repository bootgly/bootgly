<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\Tests\AuthorizationRBACLifetimeFloor;


use function assert;
use function json_encode;
use InvalidArgumentException;

use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\API\Security\Authorization\RBAC;


return new Test(
   description: 'RBAC: a negative cache lifetime is refused when the resolver is built, not on every check',
   test: function () {
      // ! A connection that is never opened: construction does not touch the database
      $connect = static fn (): SQL => new SQL([
         'driver' => 'pgsql',
         'host' => 'db.internal',
         'port' => 5432,
         'database' => 'app',
         'username' => 'app',
         'pool' => ['min' => 0, 'max' => 0],
      ]);

      $outcomes = [];
      foreach ([-1, -300, 0, 300] as $lifetime) {
         try {
            $RBAC = new RBAC($connect(), Cache: new Cache(['driver' => 'memory']), lifetime: $lifetime);
            $outcomes[$lifetime] = $RBAC->lifetime;
         }
         catch (InvalidArgumentException $Exception) {
            $outcomes[$lifetime] = 'refused';
         }
      }

      yield assert(
         assertion: $outcomes[-1] === 'refused' && $outcomes[-300] === 'refused',
         description: 'A negative lifetime throws InvalidArgumentException at construction — ' . json_encode($outcomes)
      );
      yield assert(
         assertion: $outcomes[0] === 0 && $outcomes[300] === 300,
         description: 'A lifetime of 0 (the Cache TTL) and a positive one are accepted as given — ' . json_encode($outcomes)
      );
   }
);
