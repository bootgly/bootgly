<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Repository\Tests\OrderedLiveMySQL;


use function getenv;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Repository\Tests\OrderedLive\OrderedScenario;


$optin = getenv('BOOTGLY_MYSQL_E2E') === '1';
$host = getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1';
$port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 3306;

require_once __DIR__ . '/0.ordered.php';


return new Test(
   description: 'MySQL(live): ORM ordered relations across eager, explicit and lazy loads (requires BOOTGLY_MYSQL_E2E=1)',
   // ? Only the opt-in skips: a server that was promised and does not answer fails.
   skip: $optin === false,
   test: function () use ($host, $port) {
      $config = [
         'driver' => 'mysql',
         'host' => $host,
         'port' => $port,
         'database' => getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'bootgly',
         'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'root',
         'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
         'timeout' => 35.0,
         'secure' => [
            'mode' => getenv('DB_SSLMODE') !== false ? (string) getenv('DB_SSLMODE') : 'disable',
            'key' => getenv('DB_SERVER_PUBLIC_KEY') !== false ? (string) getenv('DB_SERVER_PUBLIC_KEY') : '',
            'verify' => false,
            'peer' => false,
         ],
         'pool' => ['min' => 0, 'max' => 1],
      ];

      yield from OrderedScenario::run(
         new SQL($config),
         'mysql'
      );
   }
);
