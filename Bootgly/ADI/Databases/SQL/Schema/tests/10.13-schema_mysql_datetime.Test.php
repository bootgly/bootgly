<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\MySQLDateTime;


use const BOOTGLY_STORAGE_DIR;
use function assert;
use function var_export;
use Error;
use InvalidArgumentException;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL as QueryMySQL;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Schema;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Dialects;
use Bootgly\ADI\Databases\SQL\Schema\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Schema\Runner;


return new Test(
   description: 'Database: MySQL `datetime` setting compiles Types::Timestamp as DATETIME while Types::Timestamptz stays TIMESTAMP',
   test: function () {
      // # Config default, accepted boolean forms, strict rejection and immutability
      $Default = new Config(['driver' => 'mysql']);

      yield assert(
         assertion: Config::DEFAULT_DATETIME === false && $Default->datetime === false,
         description: 'Config defaults `datetime` to false (1.x preserves TIMESTAMP)'
      );

      $accepted = [
         [true, true],
         [false, false],
         [1, true],
         [0, false],
         ['1', true],
         ['0', false],
         ['true', true],
         ['FALSE', false],
         ['yes', true],
         ['no', false],
         ['on', true],
         [' Off ', false],
         [null, false],
      ];

      foreach ($accepted as [$input, $expected]) {
         $Config = new Config(['driver' => 'mysql', 'datetime' => $input]);
         $shown = var_export($input, true);
         $expectedShown = var_export($expected, true);

         yield assert(
            assertion: $Config->datetime === $expected,
            description: "Config `datetime` {$shown} resolves to {$expectedShown}"
         );
      }

      foreach ([1.0, 0.0, 2, -1, '', ' ', 'DATETIME', 'maybe', [], new stdClass] as $invalid) {
         $refusal = '';
         $shown = var_export($invalid, true);

         try {
            new Config(['driver' => 'mysql', 'datetime' => $invalid]);
         }
         catch (InvalidArgumentException $Exception) {
            $refusal = $Exception->getMessage();
         }

         yield assert(
            assertion: $refusal === 'Database `datetime` must be a boolean.',
            description: "Config `datetime` {$shown} is refused at construction"
         );
      }

      $Enabled = new Config(['driver' => 'mysql', 'datetime' => true]);
      $mutated = false;

      try {
         // @phpstan-ignore-next-line
         $Enabled->datetime = false;
      }
      catch (Error) {
         $mutated = true;
      }

      yield assert(
         assertion: $mutated && $Enabled->datetime === true,
         description: 'Config::$datetime is read-only after construction'
      );

      // # Default OFF vs opt-in ON on CREATE TABLE
      $Off = new SQL(['driver' => 'mysql']);
      $ExplicitOff = new SQL(['driver' => 'mysql', 'datetime' => false]);
      $On = new SQL(['driver' => 'mysql', 'datetime' => true]);

      $shape = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
         $Table->add('at', Types::Timestamp);
         $Table->add('born_at', Types::Timestamp)->default = '1960-05-10 08:30:00';
         $Table->add('expires_at', Types::Timestamp)->nullable = true;
         $Table->add('created_at', Types::Timestamp)->default = new Expression('CURRENT_TIMESTAMP');
         $Table->add('seen_at', Types::Timestamptz);
      };

      $offSQL = $Off->structure()->create('schedules', $shape)->SQL;
      $explicitOffSQL = $ExplicitOff->structure()->create('schedules', $shape)->SQL;
      $onSQL = $On->structure()->create('schedules', $shape)->SQL;

      yield assert(
         assertion: $offSQL === 'CREATE TABLE `schedules` (`id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, `at` TIMESTAMP NOT NULL, `born_at` TIMESTAMP NOT NULL DEFAULT \'1960-05-10 08:30:00\', `expires_at` TIMESTAMP, `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, `seen_at` TIMESTAMP NOT NULL)'
            && $explicitOffSQL === $offSQL,
         description: 'Default OFF compiles both Types::Timestamp and Types::Timestamptz as TIMESTAMP'
      );

      yield assert(
         assertion: $onSQL === 'CREATE TABLE `schedules` (`id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, `at` DATETIME NOT NULL, `born_at` DATETIME NOT NULL DEFAULT \'1960-05-10 08:30:00\', `expires_at` DATETIME, `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, `seen_at` TIMESTAMP NOT NULL)',
         description: 'Opt-in ON compiles Types::Timestamp as DATETIME while Types::Timestamptz stays TIMESTAMP'
      );

      // # ALTER TABLE — ADD COLUMN and MODIFY COLUMN
      $alter = static function (Blueprint $Table): void {
         $Table->add('scheduled_at', Types::Timestamp)->nullable = true;
         $Table->add('audited_at', Types::Timestamptz)->default = new Expression('CURRENT_TIMESTAMP');

         $Retype = $Table->change('at', Types::Timestamp)->limit(1);
         $Retype->nullable = false;
         $Retype->default = '2050-01-15 14:45:00';

         $Zone = $Table->change('seen_at', Types::Timestamptz)->limit(1);
         $Zone->nullable = true;
      };

      yield assert(
         assertion: $On->structure()->alter('schedules', $alter)->SQL
            === 'ALTER TABLE `schedules` ADD COLUMN `scheduled_at` DATETIME, ADD COLUMN `audited_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, MODIFY COLUMN `at` DATETIME NOT NULL DEFAULT \'2050-01-15 14:45:00\', MODIFY COLUMN `seen_at` TIMESTAMP',
         description: 'Opt-in ON compiles Types::Timestamp to DATETIME in ADD COLUMN and MODIFY COLUMN while Timestamptz stays TIMESTAMP'
      );

      yield assert(
         assertion: $Off->structure()->alter('schedules', $alter)->SQL
            === 'ALTER TABLE `schedules` ADD COLUMN `scheduled_at` TIMESTAMP, ADD COLUMN `audited_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, MODIFY COLUMN `at` TIMESTAMP NOT NULL DEFAULT \'2050-01-15 14:45:00\', MODIFY COLUMN `seen_at` TIMESTAMP',
         description: 'Default OFF keeps TIMESTAMP in ALTER TABLE ADD COLUMN and MODIFY COLUMN'
      );

      // # Direct dialect, registry, Schema and Runner entry points
      $QueryDialect = new QueryMySQL;
      $DirectOff = new MySQL($QueryDialect);
      $DirectOn = new MySQL($QueryDialect, datetime: true);

      $dialectReadOnly = false;
      try {
         // @phpstan-ignore-next-line
         $DirectOn->datetime = false;
      }
      catch (Error) {
         $dialectReadOnly = true;
      }

      yield assert(
         assertion: $DirectOff->datetime === false
            && $DirectOn->datetime === true
            && $dialectReadOnly
            && (new Schema($DirectOn))->create('t', static fn (Blueprint $Table) => $Table->add('at', Types::Timestamp))->SQL
               === 'CREATE TABLE `t` (`at` DATETIME NOT NULL)',
         description: 'Direct Schema\\Dialects\\MySQL honors datetime: true and exposes it read-only'
      );

      $FetchedDefault = (new Dialects)->fetch($QueryDialect);
      $FromSchemaDefault = new Schema($QueryDialect);

      yield assert(
         assertion: $FetchedDefault instanceof MySQL
            && $FetchedDefault->datetime === false
            && $FromSchemaDefault->Dialect instanceof MySQL
            && $FromSchemaDefault->Dialect->datetime === false
            && $FromSchemaDefault->create('t', static fn (Blueprint $Table) => $Table->add('at', Types::Timestamp))->SQL
               === 'CREATE TABLE `t` (`at` TIMESTAMP NOT NULL)',
         description: 'Schema\\Dialects::fetch() and new Schema($QueryDialect) default to datetime: false when Config is omitted'
      );

      $Fetched = (new Dialects)->fetch($QueryDialect, $Enabled);
      $FromSchema = new Schema($QueryDialect, $Enabled);

      yield assert(
         assertion: $Fetched instanceof MySQL
            && $Fetched->datetime === true
            && $FromSchema->Dialect instanceof MySQL
            && $FromSchema->Dialect->datetime === true
            && $FromSchema->create('t', static fn (Blueprint $Table) => $Table->add('at', Types::Timestamp))->SQL
               === 'CREATE TABLE `t` (`at` DATETIME NOT NULL)',
         description: 'Schema\\Dialects::fetch() and new Schema($QueryDialect, $Config) propagate Config::$datetime'
      );

      // @ Passing a prebuilt SchemaDialect uses it as given even when Config differs
      $Explicit = new Schema($DirectOff, $Enabled);

      yield assert(
         assertion: $Explicit->Dialect === $DirectOff
            && $Explicit->create('t', static fn (Blueprint $Table) => $Table->add('at', Types::Timestamp))->SQL
               === 'CREATE TABLE `t` (`at` TIMESTAMP NOT NULL)',
         description: 'new Schema($SchemaDialect, $Config) keeps the explicit SchemaDialect as given'
      );

      // # Runner and Repository propagation + isolation with replicas
      $WithReplicas = new SQL([
         'driver' => 'mysql',
         'datetime' => true,
         'replicas' => [
            ['host' => 'replica.local'],
         ],
      ]);
      $storage = BOOTGLY_STORAGE_DIR;
      $unusedDir = "{$storage}tests/unused-migrations";
      $unusedLock = "{$storage}tests/unused.lock";
      $RunnerOn = new Runner($WithReplicas, $unusedDir, $unusedLock);
      $RunnerOff = new Runner($Off, $unusedDir, $unusedLock);

      yield assert(
         assertion: $RunnerOn->Dialect instanceof MySQL
            && $RunnerOn->Dialect->datetime === true
            && $RunnerOn->Repository->create()->SQL
               === 'CREATE TABLE IF NOT EXISTS `_bootgly_migrations` (`migration` VARCHAR(191) NOT NULL PRIMARY KEY, `batch` INT NOT NULL, `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)'
            && $RunnerOff->Repository->create()->SQL
               === 'CREATE TABLE IF NOT EXISTS `_bootgly_migrations` (`migration` VARCHAR(191) NOT NULL PRIMARY KEY, `batch` INT NOT NULL, `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)',
         description: 'Migration Runner and Repository propagate MySQL `datetime` end-to-end'
      );

      // # Other dialects are unaffected when `datetime` is true
      $PostgreSQL = (new SQL(['driver' => 'pgsql', 'datetime' => true]))->structure();
      $SQLite = (new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'datetime' => true]))->structure();

      $both = static function (Blueprint $Table): void {
         $Table->add('at', Types::Timestamp);
         $Table->add('seen_at', Types::Timestamptz);
      };

      yield assert(
         assertion: $PostgreSQL->create('events', $both)->SQL
               === 'CREATE TABLE "events" ("at" TIMESTAMP NOT NULL, "seen_at" TIMESTAMPTZ NOT NULL)'
            && $SQLite->create('events', $both)->SQL
               === 'CREATE TABLE "events" ("at" TEXT NOT NULL, "seen_at" TEXT NOT NULL)',
         description: 'PostgreSQL and SQLite compilation stays unchanged when `datetime` is enabled'
      );
   }
);
