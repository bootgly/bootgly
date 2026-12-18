<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\DatabaseResourceProvide;


use function assert;
use function getenv;
use function putenv;
use function str_contains;
use function str_starts_with;
use Closure;
use RuntimeException;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Schema\Dialects\MySQL as MySQLSchemaDialect;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Database;


return new Test(
   description: 'Response Database resource: provide() builds a lazy factory from a database scope',
   test: function () {
      $configs = __DIR__ . '/fixtures/disabled/';

      // @ provide() returns a lazy factory closure
      $Factory = Database::provide($configs);
      yield assert(
         assertion: $Factory instanceof Closure,
         description: 'provide() returns a Closure factory'
      );

      // @ Non-Response context is rejected before any config is read
      $caught = null;
      try {
         $Factory(new stdClass);
      }
      catch (RuntimeException $Throwable) {
         $caught = $Throwable;
      }
      yield assert(
         assertion: $caught !== null && str_contains($caught->getMessage(), 'expects a Response context'),
         description: 'Factory rejects a non-Response context'
      );

      // @ A disabled database scope fails loudly (before opening a connection)
      $disabled = null;
      try {
         $Factory(new Response);
      }
      catch (RuntimeException $Throwable) {
         $disabled = $Throwable;
      }
      yield assert(
         assertion: $disabled !== null && str_contains($disabled->getMessage(), 'DB_ENABLED'),
         description: 'Factory throws when the database scope is disabled'
      );

      // @ DB_DATETIME in .env survives the Configs allowlist and reaches the MySQL schema dialect
      $saved = [];
      foreach (getenv() as $key => $value) {
         if (str_starts_with($key, 'DB_')) {
            $saved[$key] = $value;
            putenv($key);
         }
      }

      try {
         $MySQLFactory = Database::provide(__DIR__ . '/fixtures/mysql_datetime/');
         $Resource = $MySQLFactory(new Response);
         $SQL = $Resource->Database;
         $Dialect = $SQL->structure()->Dialect;
      }
      finally {
         foreach ($saved as $key => $value) {
            putenv("{$key}={$value}");
         }
      }

      yield assert(
         assertion: $SQL->SQLConfig->driver === 'mysql'
            && $SQL->SQLConfig->datetime === true
            && $Dialect instanceof MySQLSchemaDialect
            && $Dialect->datetime === true,
         description: 'Factory allowlist preserves DB_DATETIME from .env into SQLConfig and MySQL schema dialect'
      );
   }
);
