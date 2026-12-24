<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\LivePostgreSQL;


use function getenv;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;


$optin = getenv('BOOTGLY_PGSQL_E2E') === '1';
$host = getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1';
$port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 5432;

$scenario = require __DIR__ . '/0.live.php';


return new Test(
   description: 'PostgreSQL(live): Schema Blueprint forms migrate up and down end-to-end (requires BOOTGLY_PGSQL_E2E=1)',
   // ? Only the opt-in skips: a server that was promised and does not answer fails.
   skip: $optin === false,
   test: function () use ($host, $port, $scenario) {
      $config = [
         'driver' => 'pgsql',
         'host' => $host,
         'port' => $port,
         'database' => getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'postgres',
         'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'postgres',
         'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
         'timeout' => 5.0,
         'secure' => [
            'mode' => getenv('DB_SSLMODE') !== false ? (string) getenv('DB_SSLMODE') : 'disable',
            'key' => getenv('DB_SERVER_PUBLIC_KEY') !== false ? (string) getenv('DB_SERVER_PUBLIC_KEY') : '',
            'verify' => false,
            'peer' => false,
         ],
         'pool' => ['min' => 0, 'max' => 1],
      ];

      yield from $scenario(
         new SQL($config),
         'pgsql',
         []
      );
   }
);
