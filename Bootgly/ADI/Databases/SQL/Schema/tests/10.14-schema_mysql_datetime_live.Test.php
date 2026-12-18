<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\MySQLDateTimeLive;


use const BOOTGLY_STORAGE_DIR;
use function assert;
use function bin2hex;
use function count;
use function fclose;
use function file_put_contents;
use function fsockopen;
use function getenv;
use function is_dir;
use function is_file;
use function is_resource;
use function mkdir;
use function random_bytes;
use function rmdir;
use function unlink;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Runner;


abstract class Schedule
{
   public null|int $id = null;
   public null|DateTimeImmutable $At = null;
   public null|DateTimeImmutable $ExpiresAt = null;
}


// ! Opt-in live E2E — BOOTGLY_MYSQL_E2E=1 + DB_* environment
$optin = getenv('BOOTGLY_MYSQL_E2E') === '1';
$host = getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1';
$port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 3306;
$reachable = false;

if ($optin) {
   $Probe = @fsockopen($host, $port, $errno, $error, 0.5);
   $reachable = is_resource($Probe);
   if ($reachable) {
      fclose($Probe);
   }
}


return new Test(
   description: 'MySQL(live): `datetime` compiles Types::Timestamp as DATETIME for dates outside the 32-bit range while default OFF and Types::Timestamptz keep TIMESTAMP (requires BOOTGLY_MYSQL_E2E=1)',
   skip: $optin === false || $reachable === false,
   test: function () use ($host, $port) {
      $database = getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'bootgly';
      $base = [
         'driver' => 'mysql',
         'host' => $host,
         'port' => $port,
         'database' => $database,
         'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'root',
         'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
         'timeout' => 5.0,
         'secure' => [
            'mode' => getenv('DB_SSLMODE') !== false ? (string) getenv('DB_SSLMODE') : 'disable',
            'key' => getenv('DB_SERVER_PUBLIC_KEY') !== false ? (string) getenv('DB_SERVER_PUBLIC_KEY') : '',
         ],
         'pool' => ['min' => 0, 'max' => 1],
      ];

      $suffix = bin2hex(random_bytes(4));
      $tableOn = "bootgly_dt_on_{$suffix}";
      $tableOff = "bootgly_dt_off_{$suffix}";
      $tableORM = "bootgly_dt_orm_{$suffix}";
      $historyOn = "_bootgly_mig_dt_{$suffix}";
      $storage = BOOTGLY_STORAGE_DIR;
      $dir = "{$storage}tests/schema-mysql-dt-{$suffix}/";
      $migrationsDir = "{$dir}migrations/";
      $lock = "{$dir}migrations.lock";
      $createFile = "{$migrationsDir}20261217000001_create_events.php";
      $alterFile = "{$migrationsDir}20261217000002_alter_events.php";
      $entityFile = "{$dir}Schedule_{$suffix}.php";
      $entityShort = "Schedule_{$suffix}";
      $Off = null;

      try {
         if (is_dir($migrationsDir) === false) {
            mkdir($migrationsDir, 0775, true);
         }

         $On = new SQL($base + ['datetime' => true, 'migrations' => $historyOn]);
         $Off = new SQL($base);

         file_put_contents($entityFile, <<<PHP
<?php

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\MySQLDateTimeLive;


use DateTimeImmutable;

use Bootgly\ADI\Databases\SQL\Model\Column;
use Bootgly\ADI\Databases\SQL\Model\Key;
use Bootgly\ADI\Databases\SQL\Model\Table;


#[Table('{$tableORM}')]
final class {$entityShort} extends Schedule
{
   #[Key]
   public null|int \$id = null;
   #[Column('at')]
   public null|DateTimeImmutable \$At = null;
   #[Column('expires_at', nullable: true)]
   public null|DateTimeImmutable \$ExpiresAt = null;
}
PHP);

         require $entityFile;
         /** @var class-string<Schedule> $entityClass */
         $entityClass = __NAMESPACE__ . "\\{$entityShort}";

         file_put_contents($createFile, <<<PHP
<?php

use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;


return new Migration(
   Up: fn (Migrating \$Schema) => \$Schema->create('{$tableOn}', function (Blueprint \$Table): void {
      \$Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
      \$Table->add('at', Types::Timestamp);
      \$Table->add('born_at', Types::Timestamp)->default = '1960-05-10 08:30:00';
      \$Table->add('created_at', Types::Timestamp)->default = new Expression('CURRENT_TIMESTAMP');
      \$Table->add('seen_at', Types::Timestamptz)->nullable = true;
   }),
   Down: fn (Migrating \$Schema) => \$Schema->drop('{$tableOn}')
);
PHP);

         file_put_contents($alterFile, <<<PHP
<?php

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;


return new Migration(
   Up: fn (Migrating \$Schema) => \$Schema->alter('{$tableOn}', function (Blueprint \$Table): void {
      \$Table->add('expires_at', Types::Timestamp)->nullable = true;
      \$Retype = \$Table->change('at', Types::Timestamp)->limit(1);
      \$Retype->nullable = false;
      \$Retype->default = '2050-01-15 14:45:00';
   }),
   Down: fn (Migrating \$Schema) => \$Schema->alter('{$tableOn}', function (Blueprint \$Table): void {
      \$Table->remove('expires_at');
   })
);
PHP);

         $Runner = new Runner($On, $migrationsDir, $lock);

         // # With `datetime: true`: migrations create DATETIME for Types::Timestamp and TIMESTAMP for Types::Timestamptz
         $applied = $Runner->up();

         yield assert(
            assertion: $applied === ['20261217000001_create_events', '20261217000002_alter_events'],
            description: 'Migrations apply cleanly on live MySQL with `datetime: true`'
         );

         $Columns = $On->await($On->query(
            'SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, $tableOn]
         ));
         $types = [];
         foreach ($Columns->Result?->rows ?? [] as $row) {
            $types[(string) $row['COLUMN_NAME']] = (string) $row['DATA_TYPE'];
         }

         $HistoryType = $On->await($On->query(
            'SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$database, $historyOn, 'created_at']
         ));

         yield assert(
            assertion: $types === [
               'id' => 'bigint',
               'at' => 'datetime',
               'born_at' => 'datetime',
               'created_at' => 'datetime',
               'seen_at' => 'timestamp',
               'expires_at' => 'datetime',
            ] && $HistoryType->Result?->cell === 'datetime',
            description: 'Live MySQL creates DATETIME for Types::Timestamp (including alter & history) and TIMESTAMP for Types::Timestamptz'
         );

         // @ Store and read back dates on BOTH sides outside the 32-bit TIMESTAMP range (text + binary + DateTimeImmutable)
         $On->await($On->query(
            "INSERT INTO `{$tableOn}` (`at`, `expires_at`, `seen_at`) VALUES ('1960-05-10 08:30:00', '2050-01-15 14:45:00', '2038-01-18 12:00:00')"
         ));
         $On->await($On->query(
            "INSERT INTO `{$tableOn}` (`at`, `born_at`, `expires_at`) VALUES (?, ?, ?)",
            [new DateTimeImmutable('1899-12-31 23:59:59'), '1950-06-01 00:00:00', new DateTimeImmutable('2105-06-15 12:00:00')]
         ));

         $TextRows = $On->await($On->query(
            "SELECT `at`, `born_at`, `expires_at`, `seen_at` FROM `{$tableOn}` ORDER BY `id`"
         ))->Result?->rows ?? [];
         $BinaryRows = $On->await($On->query(
            "SELECT `at`, `born_at`, `expires_at`, `seen_at` FROM `{$tableOn}` WHERE `id` >= ? ORDER BY `id`",
            [1]
         ))->Result?->rows ?? [];

         $format = static fn (mixed $Value): null|string => $Value instanceof DateTimeImmutable
            ? $Value->format('Y-m-d H:i:s')
            : null;

         yield assert(
            assertion: count($TextRows) === 2
               && $TextRows[0]['at'] instanceof DateTimeImmutable
               && $format($TextRows[0]['at']) === '1960-05-10 08:30:00'
               && $format($TextRows[0]['born_at']) === '1960-05-10 08:30:00'
               && $format($TextRows[0]['expires_at']) === '2050-01-15 14:45:00'
               && $format($TextRows[0]['seen_at']) === '2038-01-18 12:00:00'
               && $format($TextRows[1]['at']) === '1899-12-31 23:59:59'
               && $format($TextRows[1]['born_at']) === '1950-06-01 00:00:00'
               && $format($TextRows[1]['expires_at']) === '2105-06-15 12:00:00'
               && $TextRows[1]['seen_at'] === null,
            description: 'Text protocol stores and reads back pre-1970 and post-2038 dates as DateTimeImmutable'
         );

         yield assert(
            assertion: count($BinaryRows) === 2
               && $BinaryRows[0]['at'] instanceof DateTimeImmutable
               && $format($BinaryRows[0]['at']) === '1960-05-10 08:30:00'
               && $format($BinaryRows[0]['born_at']) === '1960-05-10 08:30:00'
               && $format($BinaryRows[0]['expires_at']) === '2050-01-15 14:45:00'
               && $format($BinaryRows[0]['seen_at']) === '2038-01-18 12:00:00'
               && $format($BinaryRows[1]['at']) === '1899-12-31 23:59:59'
               && $format($BinaryRows[1]['born_at']) === '1950-06-01 00:00:00'
               && $format($BinaryRows[1]['expires_at']) === '2105-06-15 12:00:00'
               && $BinaryRows[1]['seen_at'] === null,
            description: 'Prepared binary protocol stores and reads back pre-1970 and post-2038 dates as DateTimeImmutable'
         );

         // @ Types::Timestamptz stays TIMESTAMP and still rejects post-2038 values
         $tzCode = null;
         $TzOp = $On->query(
            "INSERT INTO `{$tableOn}` (`at`, `seen_at`) VALUES (?, ?)",
            ['2050-01-15 14:45:00', '2050-01-15 14:45:00']
         );
         try {
            $On->await($TzOp);
         }
         catch (RuntimeException) {
            $tzCode = $TzOp->code;
         }

         yield assert(
            assertion: $tzCode === '1292',
            description: "Types::Timestamptz stays TIMESTAMP and refuses post-2038 values with 1292 (got: {$tzCode})"
         );

         $reverted = $Runner->down(2);

         yield assert(
            assertion: $reverted === ['20261217000002_alter_events', '20261217000001_create_events'],
            description: 'Migrations revert cleanly on live MySQL'
         );

         // # ORM round-trip: save and hydrate pre-1970 and post-2038 DateTimeImmutable through DATETIME columns
         $On->await($On->query("DROP TABLE IF EXISTS `{$tableORM}`"));
         $On->await($On->query($On->structure()->create($tableORM, static function (Blueprint $Table): void {
            $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
            $Table->add('at', Types::Timestamp);
            $Table->add('expires_at', Types::Timestamp)->nullable = true;
         })));

         $Schedules = $On->map($entityClass);
         $Item = new $entityClass;
         $Item->At = new DateTimeImmutable('1960-05-10 08:30:00');
         $Item->ExpiresAt = new DateTimeImmutable('2050-01-15 14:45:00');

         $Saved = $Schedules->hydrate($On->await($Schedules->save($Item)))->entity;
         $Loaded = $Saved instanceof Schedule && $Saved->id !== null
            ? $Schedules->hydrate($On->await($Schedules->find($Saved->id)))->entity
            : null;

         yield assert(
            assertion: $Loaded instanceof Schedule
               && $Loaded->At instanceof DateTimeImmutable
               && $Loaded->At->format('Y-m-d H:i:s') === '1960-05-10 08:30:00'
               && $Loaded->ExpiresAt instanceof DateTimeImmutable
               && $Loaded->ExpiresAt->format('Y-m-d H:i:s') === '2050-01-15 14:45:00',
            description: 'ORM save() and find()/hydrate() round-trip pre-1970 and post-2038 DateTimeImmutable on MySQL DATETIME'
         );

         // # With `datetime: false` (default OFF): both columns remain TIMESTAMP
         $Off->await($Off->query($Off->structure()->create($tableOff, static function (Blueprint $Table): void {
            $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
            $Table->add('at', Types::Timestamp)->nullable = true;
            $Table->add('seen_at', Types::Timestamptz)->nullable = true;
         })));

         $OffCols = $Off->await($Off->query(
            'SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, $tableOff]
         ));
         $offTypes = [];
         foreach ($OffCols->Result?->rows ?? [] as $row) {
            $offTypes[(string) $row['COLUMN_NAME']] = (string) $row['DATA_TYPE'];
         }

         $offPreCode = null;
         $OffPre = $Off->query("INSERT INTO `{$tableOff}` (`at`) VALUES (?)", ['1960-05-10 08:30:00']);
         try {
            $Off->await($OffPre);
         }
         catch (RuntimeException) {
            $offPreCode = $OffPre->code;
         }

         $offPostCode = null;
         $OffPost = $Off->query("INSERT INTO `{$tableOff}` (`at`) VALUES (?)", ['2050-01-15 14:45:00']);
         try {
            $Off->await($OffPost);
         }
         catch (RuntimeException) {
            $offPostCode = $OffPost->code;
         }

         yield assert(
            assertion: $offTypes === ['id' => 'bigint', 'at' => 'timestamp', 'seen_at' => 'timestamp']
               && $offPreCode === '1292'
               && $offPostCode === '1292',
            description: 'Default OFF builds TIMESTAMP columns as before and preserves 32-bit range enforcement'
         );
      }
      finally {
         if ($Off instanceof SQL) {
            foreach ([$tableOn, $tableOff, $tableORM, $historyOn] as $table) {
               try {
                  $Off->await($Off->query("DROP TABLE IF EXISTS `{$table}`"));
               }
               catch (Throwable) {
                  // Best-effort cleanup per table.
               }
            }
         }

         foreach ([$createFile, $alterFile, $entityFile, $lock, "{$lock}.guard"] as $file) {
            if (is_file($file)) {
               @unlink($file);
            }
         }
         if (is_dir($migrationsDir)) {
            @rmdir($migrationsDir);
         }
         if (is_dir($dir)) {
            @rmdir($dir);
         }
      }
   }
);
