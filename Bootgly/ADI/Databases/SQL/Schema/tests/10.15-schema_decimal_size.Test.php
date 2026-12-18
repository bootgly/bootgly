<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\DecimalSize;


use function array_map;
use function assert;
use function extension_loaded;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;


return new Test(
   description: 'Database: SQL schema requires explicit ->size(precision, scale) on Types::Decimal across MySQL, PostgreSQL and SQLite',
   test: function () {
      $MySQL = (new SQL(['driver' => 'mysql']))->structure();
      $PostgreSQL = (new SQL(['driver' => 'pgsql']))->structure();
      $SQLite = (new SQL(['driver' => 'sqlite']))->structure();

      /**
       * Capture an expected InvalidArgumentException message or return null.
       */
      $refuse = static function (callable $action): null|string {
         try {
            $action();

            return null;
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }
      };

      // # MySQL — CREATE / ALTER ADD / ALTER MODIFY without valid ->size()
      $mysqlCreate = $refuse(static function () use ($MySQL): void {
         $MySQL->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal);
         });
      });

      yield assert(
         assertion: $mysqlCreate === 'Types::Decimal column "amount" requires ->size(precision, scale).',
         description: "MySQL CREATE TABLE refuses bare Types::Decimal, got: {$mysqlCreate}"
      );

      $mysqlAlterAdd = $refuse(static function () use ($MySQL): void {
         $MySQL->alter('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal);
         });
      });

      yield assert(
         assertion: $mysqlAlterAdd === 'Types::Decimal column "amount" requires ->size(precision, scale).',
         description: "MySQL ALTER TABLE ADD COLUMN refuses bare Types::Decimal, got: {$mysqlAlterAdd}"
      );

      $mysqlAlterLimit = $refuse(static function () use ($MySQL): void {
         $MySQL->alter('ledger', static function (Blueprint $Table): void {
            $Change = $Table->change('amount', Types::Decimal)->limit(10);
            $Change->nullable = false;
         });
      });
      $mysqlAlterZero = $refuse(static function () use ($MySQL): void {
         $MySQL->alter('ledger', static function (Blueprint $Table): void {
            $Change = $Table->change('amount', Types::Decimal)->size(0, 2);
            $Change->nullable = false;
         });
      });
      $mysqlAlterNegative = $refuse(static function () use ($MySQL): void {
         $MySQL->alter('ledger', static function (Blueprint $Table): void {
            $Change = $Table->change('amount', Types::Decimal)->size(-5, 2);
            $Change->nullable = false;
         });
      });
      $mysqlAlterBare = $refuse(static function () use ($MySQL): void {
         $MySQL->alter('ledger', static function (Blueprint $Table): void {
            $Table->change('amount', Types::Decimal);
         });
      });

      yield assert(
         assertion: $mysqlAlterLimit === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $mysqlAlterZero === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $mysqlAlterNegative === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $mysqlAlterBare !== null,
         description: 'MySQL ALTER TABLE MODIFY COLUMN refuses Types::Decimal without positive precision'
      );

      $mysqlScaleLow = $refuse(static function () use ($MySQL): void {
         $MySQL->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(10, -1);
         });
      });
      $mysqlScaleHigh = $refuse(static function () use ($MySQL): void {
         $MySQL->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(10, 11);
         });
      });

      yield assert(
         assertion: $mysqlScaleLow === 'Types::Decimal column "amount" scale (-1) must be between 0 and precision (10).'
            && $mysqlScaleHigh === 'Types::Decimal column "amount" scale (11) must be between 0 and precision (10).',
         description: 'MySQL refuses Types::Decimal scale outside 0..precision'
      );

      // # PostgreSQL — CREATE / ALTER ADD / ALTER COLUMN TYPE without valid ->size()
      $pgCreate = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal);
         });
      });

      yield assert(
         assertion: $pgCreate === 'Types::Decimal column "amount" requires ->size(precision, scale).',
         description: "PostgreSQL CREATE TABLE refuses bare Types::Decimal, got: {$pgCreate}"
      );

      $pgAlterAdd = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->alter('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal);
         });
      });

      yield assert(
         assertion: $pgAlterAdd === 'Types::Decimal column "amount" requires ->size(precision, scale).',
         description: "PostgreSQL ALTER TABLE ADD COLUMN refuses bare Types::Decimal, got: {$pgAlterAdd}"
      );

      $pgAlterBare = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->alter('ledger', static function (Blueprint $Table): void {
            $Table->change('amount', Types::Decimal);
         });
      });
      $pgAlterZero = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->alter('ledger', static function (Blueprint $Table): void {
            $Table->change('amount', Types::Decimal)->size(0, 2);
         });
      });
      $pgAlterNegative = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->alter('ledger', static function (Blueprint $Table): void {
            $Table->change('amount', Types::Decimal)->size(-5, 2);
         });
      });

      yield assert(
         assertion: $pgAlterBare === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $pgAlterZero === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $pgAlterNegative === 'Types::Decimal column "amount" requires ->size(precision, scale).',
         description: 'PostgreSQL ALTER COLUMN TYPE refuses Types::Decimal without positive precision'
      );

      $pgScaleLow = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(10, -1);
         });
      });
      $pgScaleHigh = $refuse(static function () use ($PostgreSQL): void {
         $PostgreSQL->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(10, 11);
         });
      });

      yield assert(
         assertion: $pgScaleLow === 'Types::Decimal column "amount" scale (-1) must be between 0 and precision (10).'
            && $pgScaleHigh === 'Types::Decimal column "amount" scale (11) must be between 0 and precision (10).',
         description: 'PostgreSQL refuses Types::Decimal scale outside 0..precision'
      );

      // ? Nullability-only change on PostgreSQL does not retype the column
      $pgNullOnly = $PostgreSQL->alter('ledger', static function (Blueprint $Table): void {
         $Table->change('amount', Types::Decimal)->nullable = true;
      });

      yield assert(
         assertion: $pgNullOnly->SQL === 'ALTER TABLE "ledger" ALTER COLUMN "amount" DROP NOT NULL',
         description: 'PostgreSQL nullability-only change on a Decimal column keeps working without retyping'
      );

      // # Explicit ->size(precision, scale) compiles cleanly on MySQL and PostgreSQL
      $mysqlSizedCreate = $MySQL->create('ledger', static function (Blueprint $Table): void {
         $Table->add('amount', Types::Decimal)->size(15, 2);
         $Table->add('whole', Types::Decimal)->size(10, 0);
         $Table->add('ratio', Types::Decimal)->size(6, 6);
      });
      $mysqlSizedAlter = $MySQL->alter('ledger', static function (Blueprint $Table): void {
         $Change = $Table->change('amount', Types::Decimal)->size(15, 2);
         $Change->nullable = false;
      });

      yield assert(
         assertion: $mysqlSizedCreate->SQL === 'CREATE TABLE `ledger` (`amount` DECIMAL(15, 2) NOT NULL, `whole` DECIMAL(10, 0) NOT NULL, `ratio` DECIMAL(6, 6) NOT NULL)'
            && $mysqlSizedAlter->SQL === 'ALTER TABLE `ledger` MODIFY COLUMN `amount` DECIMAL(15, 2) NOT NULL',
         description: 'MySQL compiles Types::Decimal with ->size(p, s) to DECIMAL(p, s) on create and alter'
      );

      $pgSizedCreate = $PostgreSQL->create('ledger', static function (Blueprint $Table): void {
         $Table->add('amount', Types::Decimal)->size(15, 2);
         $Table->add('whole', Types::Decimal)->size(10, 0);
         $Table->add('ratio', Types::Decimal)->size(6, 6);
      });
      $pgSizedAlter = $PostgreSQL->alter('ledger', static function (Blueprint $Table): void {
         $Table->change('amount', Types::Decimal)->size(15, 2);
      });

      yield assert(
         assertion: $pgSizedCreate->SQL === 'CREATE TABLE "ledger" ("amount" NUMERIC(15, 2) NOT NULL, "whole" NUMERIC(10, 0) NOT NULL, "ratio" NUMERIC(6, 6) NOT NULL)'
            && $pgSizedAlter->SQL === 'ALTER TABLE "ledger" ALTER COLUMN "amount" TYPE NUMERIC(15, 2)',
         description: 'PostgreSQL compiles Types::Decimal with ->size(p, s) to NUMERIC(p, s) on create and alter'
      );

      // # SQLite — CREATE / ALTER ADD without valid ->size()
      $sqliteBare = $refuse(static function () use ($SQLite): void {
         $SQLite->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal);
         });
      });
      $sqliteAlterAdd = $refuse(static function () use ($SQLite): void {
         $SQLite->alter('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal);
         });
      });
      $sqliteZero = $refuse(static function () use ($SQLite): void {
         $SQLite->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(0, 2);
         });
      });
      $sqliteNegative = $refuse(static function () use ($SQLite): void {
         $SQLite->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(-5, 2);
         });
      });

      yield assert(
         assertion: $sqliteBare === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $sqliteAlterAdd === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $sqliteZero === 'Types::Decimal column "amount" requires ->size(precision, scale).'
            && $sqliteNegative === 'Types::Decimal column "amount" requires ->size(precision, scale).',
         description: 'SQLite refuses Types::Decimal without positive precision on CREATE TABLE and ALTER TABLE ADD COLUMN'
      );

      $sqliteScaleLow = $refuse(static function () use ($SQLite): void {
         $SQLite->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(10, -1);
         });
      });
      $sqliteScaleHigh = $refuse(static function () use ($SQLite): void {
         $SQLite->create('ledger', static function (Blueprint $Table): void {
            $Table->add('amount', Types::Decimal)->size(10, 11);
         });
      });

      yield assert(
         assertion: $sqliteScaleLow === 'Types::Decimal column "amount" scale (-1) must be between 0 and precision (10).'
            && $sqliteScaleHigh === 'Types::Decimal column "amount" scale (11) must be between 0 and precision (10).',
         description: 'SQLite refuses Types::Decimal scale outside 0..precision'
      );

      // # SQLite — TEXT storage preserves exact decimal strings across round-trips
      $sqliteSizedCreate = $SQLite->create('ledger', static function (Blueprint $Table): void {
         $Table->add('amount', Types::Decimal)->size(15, 2);
         $Table->add('whole', Types::Decimal)->size(10, 0);
         $Table->add('ratio', Types::Decimal)->size(6, 6);
      });
      $sqliteSizedAlter = $SQLite->alter('ledger', static function (Blueprint $Table): void {
         $Table->add('tax', Types::Decimal)->size(15, 2);
      });

      yield assert(
         assertion: $sqliteSizedCreate->SQL === 'CREATE TABLE "ledger" ("amount" TEXT NOT NULL, "whole" TEXT NOT NULL, "ratio" TEXT NOT NULL)'
            && $sqliteSizedAlter->SQL === 'ALTER TABLE "ledger" ADD COLUMN "tax" TEXT NOT NULL',
         description: 'SQLite compiles Types::Decimal with ->size(p, s) to TEXT on create and add column'
      );

      if (extension_loaded('sqlite3')) {
         $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
         $Schema = $Database->structure();
         $Create = $Schema->create('ledger', static function (Blueprint $Table): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary)->generate();
            $Table->add('amount', Types::Decimal)->size(19, 2);
         });
         $Database->await($Database->query($Create));

         $expected = ['19.90', '0.10', '12345678901234567.89'];
         $Insert = $Database->table(new Identifier('ledger'))
            ->insert()
            ->set(new Identifier('amount'), ...$expected);
         $Database->await($Database->query($Insert));

         $Select = $Database->table(new Identifier('ledger'))
            ->select(new Identifier('amount'), new Expression('typeof("amount") AS "storage"'))
            ->order(Orders::Asc, new Identifier('id'));
         $Operation = $Database->query($Select);
         $Database->await($Operation);

         $amounts = array_map(static fn (array $row): mixed => $row['amount'], $Operation->rows);
         $storages = array_map(static fn (array $row): mixed => $row['storage'], $Operation->rows);

         yield assert(
            assertion: $amounts === $expected
               && $storages === ['text', 'text', 'text'],
            description: 'SQLite live Types::Decimal round-trips exact decimal strings as TEXT without float rounding'
         );
      }
   }
);
