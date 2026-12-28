<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\TemporalPrecision;


use function assert;
use function extension_loaded;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;


return new Test(
   description: 'Database: SQL schema compiles temporal fractional seconds ->size(0..6) on Time/Timestamp/Timestamptz across MySQL, PostgreSQL and SQLite',
   test: function () {
      $MySQLOff = (new SQL(['driver' => 'mysql']))->structure();
      $MySQLOn = (new SQL(['driver' => 'mysql', 'datetime' => true]))->structure();
      $PostgreSQL = (new SQL(['driver' => 'pgsql']))->structure();
      $SQLite = (new SQL(['driver' => 'sqlite', 'database' => ':memory:']))->structure();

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

      // # 1. Column::$sized and Change::$sized track explicit ->size() calls (including ->size(0))
      $Blueprint = new Blueprint('events');
      $BareCol = $Blueprint->add('bare', Types::Timestamp);
      $ZeroCol = $Blueprint->add('zero', Types::Timestamp)->size(0);
      $SixCol = $Blueprint->add('six', Types::Timestamp)->size(6);
      $BareChange = $Blueprint->change('bare', Types::Timestamp);
      $ZeroChange = $Blueprint->change('zero', Types::Timestamp)->size(0);

      yield assert(
         assertion: $BareCol->sized === false
            && $BareCol->precision === 0
            && $ZeroCol->sized === true
            && $ZeroCol->precision === 0
            && $SixCol->sized === true
            && $SixCol->precision === 6
            && $BareChange->sized === false
            && $ZeroChange->sized === true
            && $ZeroChange->precision === 0,
         description: 'Blueprint Column and Change distinguish bare temporal columns from explicit ->size(0) and ->size(6)'
      );

      // # 2. CREATE TABLE across all three dialects (bare + 0..6)
      $createShape = static function (Blueprint $Table): void {
         $Table->add('t_bare', Types::Time);
         $Table->add('t_0', Types::Time)->size(0);
         $Table->add('t_3', Types::Time)->size(3);
         $Table->add('t_6', Types::Time)->size(6);
         $Table->add('ts_bare', Types::Timestamp);
         $Table->add('ts_0', Types::Timestamp)->size(0);
         $Table->add('ts_6', Types::Timestamp)->size(6);
         $Table->add('tz_bare', Types::Timestamptz);
         $Table->add('tz_0', Types::Timestamptz)->size(0);
         $Table->add('tz_6', Types::Timestamptz)->size(6);
      };

      $mysqlOffSQL = $MySQLOff->create('events', $createShape)->SQL;
      $mysqlOnSQL = $MySQLOn->create('events', $createShape)->SQL;
      $pgSQL = $PostgreSQL->create('events', $createShape)->SQL;
      $sqliteSQL = $SQLite->create('events', $createShape)->SQL;

      yield assert(
         assertion: $mysqlOffSQL === 'CREATE TABLE `events` (`t_bare` TIME NOT NULL, `t_0` TIME(0) NOT NULL, `t_3` TIME(3) NOT NULL, `t_6` TIME(6) NOT NULL, `ts_bare` TIMESTAMP NOT NULL, `ts_0` TIMESTAMP(0) NOT NULL, `ts_6` TIMESTAMP(6) NOT NULL, `tz_bare` TIMESTAMP NOT NULL, `tz_0` TIMESTAMP(0) NOT NULL, `tz_6` TIMESTAMP(6) NOT NULL)',
         description: "MySQL (datetime: false) compiles bare and sized Time/Timestamp/Timestamptz cleanly: {$mysqlOffSQL}"
      );

      yield assert(
         assertion: $mysqlOnSQL === 'CREATE TABLE `events` (`t_bare` TIME NOT NULL, `t_0` TIME(0) NOT NULL, `t_3` TIME(3) NOT NULL, `t_6` TIME(6) NOT NULL, `ts_bare` DATETIME NOT NULL, `ts_0` DATETIME(0) NOT NULL, `ts_6` DATETIME(6) NOT NULL, `tz_bare` TIMESTAMP NOT NULL, `tz_0` TIMESTAMP(0) NOT NULL, `tz_6` TIMESTAMP(6) NOT NULL)',
         description: "MySQL (datetime: true) compiles Types::Timestamp as DATETIME(n) while Timestamptz stays TIMESTAMP(n): {$mysqlOnSQL}"
      );

      yield assert(
         assertion: $pgSQL === 'CREATE TABLE "events" ("t_bare" TIME NOT NULL, "t_0" TIME(0) NOT NULL, "t_3" TIME(3) NOT NULL, "t_6" TIME(6) NOT NULL, "ts_bare" TIMESTAMP NOT NULL, "ts_0" TIMESTAMP(0) NOT NULL, "ts_6" TIMESTAMP(6) NOT NULL, "tz_bare" TIMESTAMPTZ NOT NULL, "tz_0" TIMESTAMPTZ(0) NOT NULL, "tz_6" TIMESTAMPTZ(6) NOT NULL)',
         description: "PostgreSQL compiles bare and sized Time/Timestamp/Timestamptz cleanly: {$pgSQL}"
      );

      yield assert(
         assertion: $sqliteSQL === 'CREATE TABLE "events" ("t_bare" TEXT NOT NULL, "t_0" TEXT NOT NULL, "t_3" TEXT NOT NULL, "t_6" TEXT NOT NULL, "ts_bare" TEXT NOT NULL, "ts_0" TEXT NOT NULL, "ts_6" TEXT NOT NULL, "tz_bare" TEXT NOT NULL, "tz_0" TEXT NOT NULL, "tz_6" TEXT NOT NULL)',
         description: "SQLite compiles valid bare and sized Time/Timestamp/Timestamptz to TEXT: {$sqliteSQL}"
      );

      // # 3. ALTER TABLE (ADD COLUMN + MODIFY/ALTER COLUMN TYPE + nullability-only)
      $mysqlAlter = $MySQLOn->alter('events', static function (Blueprint $Table): void {
         $Table->add('recorded_at', Types::Timestamp)->size(6);
         $Change = $Table->change('ts_bare', Types::Timestamp)->size(3);
         $Change->nullable = false;
         $Tz = $Table->change('tz_bare', Types::Timestamptz)->size(0);
         $Tz->nullable = true;
         $Tm = $Table->change('t_bare', Types::Time)->size(6);
         $Tm->nullable = false;
      })->SQL;

      yield assert(
         assertion: $mysqlAlter === 'ALTER TABLE `events` ADD COLUMN `recorded_at` DATETIME(6) NOT NULL, MODIFY COLUMN `ts_bare` DATETIME(3) NOT NULL, MODIFY COLUMN `tz_bare` TIMESTAMP(0), MODIFY COLUMN `t_bare` TIME(6) NOT NULL',
         description: "MySQL ALTER TABLE emits fractional seconds on ADD and MODIFY COLUMN: {$mysqlAlter}"
      );

      $pgAlter = $PostgreSQL->alter('events', static function (Blueprint $Table): void {
         $Table->add('recorded_at', Types::Timestamptz)->size(6);
         $Table->change('ts_bare', Types::Timestamp)->size(0);
         $Change = $Table->change('tz_bare', Types::Timestamptz);
         $Change->nullable = true;
         $Change->size(3);
         $Table->change('t_bare', Types::Time)->size(6);
      })->SQL;

      $pgNullOnly = $PostgreSQL->alter('events', static function (Blueprint $Table): void {
         $Table->change('ts_bare', Types::Timestamp)->nullable = true;
      })->SQL;

      yield assert(
         assertion: $pgAlter === 'ALTER TABLE "events" ADD COLUMN "recorded_at" TIMESTAMPTZ(6) NOT NULL, ALTER COLUMN "ts_bare" TYPE TIMESTAMP(0), ALTER COLUMN "tz_bare" TYPE TIMESTAMPTZ(3), ALTER COLUMN "tz_bare" DROP NOT NULL, ALTER COLUMN "t_bare" TYPE TIME(6)'
            && $pgNullOnly === 'ALTER TABLE "events" ALTER COLUMN "ts_bare" DROP NOT NULL',
         description: "PostgreSQL ALTER TABLE compiles fractional seconds on ADD/TYPE and preserves nullability-only changes: {$pgAlter}"
      );

      $sqliteAlter = $SQLite->alter('events', static function (Blueprint $Table): void {
         $Table->add('recorded_at', Types::Timestamp)->size(6);
      })->SQL;

      yield assert(
         assertion: $sqliteAlter === 'ALTER TABLE "events" ADD COLUMN "recorded_at" TEXT NOT NULL',
         description: "SQLite ALTER TABLE ADD COLUMN validates and emits TEXT: {$sqliteAlter}"
      );

      // # 4. Uniform validation across MySQL, PostgreSQL, SQLite for Time/Timestamp/Timestamptz
      $dialects = [
         'mysql' => $MySQLOff,
         'pgsql' => $PostgreSQL,
         'sqlite' => $SQLite,
      ];
      $temporalTypes = [Types::Time, Types::Timestamp, Types::Timestamptz];

      foreach ($dialects as $label => $Schema) {
         foreach ($temporalTypes as $Type) {
            $neg = $refuse(static function () use ($Schema, $Type): void {
               $Schema->create('bad', static function (Blueprint $Table) use ($Type): void {
                  $Table->add('q', $Type)->size(-1);
               });
            });
            $high = $refuse(static function () use ($Schema, $Type): void {
               $Schema->create('bad', static function (Blueprint $Table) use ($Type): void {
                  $Table->add('q', $Type)->size(7);
               });
            });
            $scalePos = $refuse(static function () use ($Schema, $Type): void {
               $Schema->create('bad', static function (Blueprint $Table) use ($Type): void {
                  $Table->add('q', $Type)->size(6, 1);
               });
            });
            $scaleNeg = $refuse(static function () use ($Schema, $Type): void {
               $Schema->create('bad', static function (Blueprint $Table) use ($Type): void {
                  $Table->add('q', $Type)->size(0, -1);
               });
            });

            yield assert(
               assertion: $neg === "Types::{$Type->name} column \"q\" precision (-1) must be between 0 and 6."
                  && $high === "Types::{$Type->name} column \"q\" precision (7) must be between 0 and 6."
                  && $scalePos === "Types::{$Type->name} column \"q\" scale (1) must be 0."
                  && $scaleNeg === "Types::{$Type->name} column \"q\" scale (-1) must be 0.",
               description: "{$label} rejects out-of-range precision and non-zero scale on Types::{$Type->name}"
            );
         }

         $alterBad = $refuse(static function () use ($Schema): void {
            $Schema->alter('bad', static function (Blueprint $Table): void {
               $Table->add('q', Types::Timestamp)->size(8);
            });
         });

         yield assert(
            assertion: $alterBad === 'Types::Timestamp column "q" precision (8) must be between 0 and 6.',
            description: "{$label} ALTER TABLE ADD COLUMN rejects invalid temporal precision"
         );
      }

      foreach (['mysql' => $MySQLOff, 'pgsql' => $PostgreSQL] as $label => $Schema) {
         $changeBad = $refuse(static function () use ($Schema): void {
            $Schema->alter('bad', static function (Blueprint $Table): void {
               $Change = $Table->change('q', Types::Timestamp)->size(7);
               $Change->nullable = false;
            });
         });
         $changeScale = $refuse(static function () use ($Schema): void {
            $Schema->alter('bad', static function (Blueprint $Table): void {
               $Change = $Table->change('q', Types::Timestamptz)->size(3, 2);
               $Change->nullable = false;
            });
         });

         yield assert(
            assertion: $changeBad === 'Types::Timestamp column "q" precision (7) must be between 0 and 6.'
               && $changeScale === 'Types::Timestamptz column "q" scale (2) must be 0.',
            description: "{$label} ALTER TABLE change() rejects invalid temporal precision and scale"
         );
      }

      // # 5. Live SQLite round-trip preserving ISO-8601 fractional microseconds
      if (extension_loaded('sqlite3')) {
         $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
         $Schema = $Database->structure();
         $Database->await($Database->query($Schema->create('traces', static function (Blueprint $Table): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary)->generate();
            $Table->add('at', Types::Timestamp)->size(6);
            $Table->add('elapsed', Types::Time)->size(3);
         })));
         $Database->await($Database->query($Schema->alter('traces', static function (Blueprint $Table): void {
            $Table->add('seen_at', Types::Timestamptz)->size(6)->nullable = true;
         })));

         $Database->await($Database->query(
            $Database->table(new Identifier('traces'))
               ->insert()
               ->set(new Identifier('at'), '2026-12-28 12:34:56.123456')
               ->set(new Identifier('elapsed'), '00:01:02.345')
               ->set(new Identifier('seen_at'), '2026-12-28 12:34:56.654321+00:00')
         ));

         $Operation = $Database->await($Database->query(
            $Database->table(new Identifier('traces'))->select()
         ));
         $row = $Operation->Result?->row ?? [];

         yield assert(
            assertion: ($row['at'] ?? null) === '2026-12-28 12:34:56.123456'
               && ($row['elapsed'] ?? null) === '00:01:02.345'
               && ($row['seen_at'] ?? null) === '2026-12-28 12:34:56.654321+00:00',
            description: 'Live SQLite round-trips fractional second strings across CREATE and ALTER TABLE'
         );
      }
   }
);
