<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\LiveSQLite;


use function extension_loaded;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Capabilities;


$scenario = require __DIR__ . '/0.live.php';


return new Test(
   description: 'SQLite(live): Schema Blueprint forms migrate up and down end-to-end',
   skip: extension_loaded('sqlite3') === false,
   test: function () use ($scenario) {
      yield from $scenario(
         new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]),
         'sqlite',
         [
            Capabilities::AddConstraint,
            Capabilities::AlterColumnDefault,
            Capabilities::AlterColumnNullability,
            Capabilities::AlterColumnType,
            Capabilities::AlterColumnUsing,
            Capabilities::DropConstraint,
            Capabilities::GeneratedAlways,
            Capabilities::GeneratedColumn,
            Capabilities::MultiActionAlter,
         ]
      );
   }
);
