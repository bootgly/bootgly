<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\LiveSQLite;


use function extension_loaded;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;


$scenario = require __DIR__ . '/0.live.php';


return new Test(
   description: 'SQLite: SQL builder chains answer the rows every engine answers',
   skip: extension_loaded('sqlite3') === false,
   test: function () use ($scenario) {
      yield from $scenario(
         new SQL(['driver' => 'sqlite', 'database' => ':memory:']),
         [
            Capabilities::Alias,
            Capabilities::ConflictConstraint,
            Capabilities::DistinctOn,
            Capabilities::KeyLock,
            Capabilities::Lock,
            Capabilities::Output,
         ]
      );
   }
);
