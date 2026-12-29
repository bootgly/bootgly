<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Seed\Tests\EmptyLockRecovery;


use function assert;
use function clearstatcache;
use function file_put_contents;
use function is_file;
use function mkdir;
use function touch;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Seed\Runner;


return new Test(
   description: 'Seed Runner: reclaims a pre-existing 0-byte lock file and completes seeding cleanly',
   test: function () {
      $base = Temporaries::reserve('seed-empty-lock-recovery');
      $seedersDir = "{$base}/seeders";
      $lockFile = "{$base}/locks/App.lock";
      $marker = "{$base}/ran.marker";

      try {
         mkdir($seedersDir, 0700, true);
         mkdir("{$base}/locks", 0700, true);

         file_put_contents("{$seedersDir}/01_empty_lock.php", <<<PHP
<?php
use Bootgly\\ADI\\Databases\\SQL\\Seed\\Seeder;
return new Seeder(static function () {
   file_put_contents('{$marker}', 'seeded');
   return null;
});
PHP);

         // ! Plant a 0-byte lock file simulating an aborted write after disk-full recovery
         touch("{$lockFile}.guard");
         touch($lockFile);

         $SQL = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
         $Runner = new Runner($SQL, $seedersDir, $lockFile);
         $ran = $Runner->run();
         clearstatcache(true, $lockFile);

         yield assert(
            assertion: $ran === ['01_empty_lock']
               && is_file($marker) === true
               && is_file($lockFile) === false,
            description: 'Seed Runner reclaims abandoned 0-byte App.lock, runs the seeder, and removes the lock afterward'
         );
      }
      finally {
         remove_recursively($base);
      }
   }
);
