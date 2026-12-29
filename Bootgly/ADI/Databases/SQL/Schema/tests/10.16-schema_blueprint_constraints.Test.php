<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\BlueprintConstraints;


use const BOOTGLY_STORAGE_DIR;
use function assert;
use function count;
use function file_put_contents;
use function glob;
use function is_dir;
use function mkdir;
use function rmdir;
use function rtrim;
use function serialize;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function strlen;
use function uniqid;
use function unlink;
use function unserialize;
use BackedEnum;
use Closure;
use InvalidArgumentException;
use ReflectionProperty;
use Stringable;
use TypeError;
use UnexpectedValueException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL as QueryPostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite as QuerySQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Normalized;
use Bootgly\ADI\Databases\SQL\Schema;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\References;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Check;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Index;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Key;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint\Reference;
use Bootgly\ADI\Databases\SQL\Schema\Dialect;
use Bootgly\ADI\Databases\SQL\Schema\Dialects\PostgreSQL as SchemaPostgreSQL;
use Bootgly\ADI\Databases\SQL\Schema\Dialects\SQLite as SchemaSQLite;
use Bootgly\ADI\Databases\SQL\Schema\Guard;
use Bootgly\ADI\Databases\SQL\Seed\Runner as SeedRunner;


enum Tables: string
{
   case Members = 'members';
   case Tenants = 'tenants';
}

enum Columns: string
{
   case Email = 'email';
   case Id = 'id';
   case Tenant = 'tenant_id';
}


return new Test(
   description: 'Database: SQL schema Blueprint compiles composite keys, composite foreign keys, named checks, partial indexes, followers, GENERATED ALWAYS, SmallInteger and Char',
   test: function () {
      $PostgreSQL = (new SQL(['driver' => 'pgsql']))->structure();
      $MySQL = (new SQL(['driver' => 'mysql']))->structure();
      $SQLite = (new SQL(['driver' => 'sqlite', 'database' => ':memory:']))->structure();

      /**
       * Capture one expected InvalidArgumentException message or return null.
       */
      $refuse = static function (Closure $Call): null|string {
         try {
            $Call();

            return null;
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }
      };

      // # 1. Exhaustive dialect capabilities
      yield assert(
         assertion: $PostgreSQL->Dialect->check(Capabilities::GeneratedAlways)
            && $PostgreSQL->Dialect->check(Capabilities::GeneratedColumn)
            && $PostgreSQL->Dialect->check(Capabilities::PartialIndex)
            && $MySQL->Dialect->check(Capabilities::GeneratedAlways) === false
            && $MySQL->Dialect->check(Capabilities::GeneratedColumn)
            && $MySQL->Dialect->check(Capabilities::PartialIndex) === false
            && $SQLite->Dialect->check(Capabilities::GeneratedAlways) === false
            && $SQLite->Dialect->check(Capabilities::GeneratedColumn) === false
            && $SQLite->Dialect->check(Capabilities::PartialIndex),
         description: 'Schema dialects report GeneratedAlways, GeneratedColumn and PartialIndex capabilities accurately'
      );

      // # 2. Composite PRIMARY KEY and UNIQUE constraints (create & alter)
      $shape = static function (Blueprint $Table): void {
         $Table->add(Columns::Tenant, Types::BigInteger);
         $Table->add(Columns::Id, Types::BigInteger);
         $Table->add(Columns::Email, Types::String)->limit(190);
         $Table->constrain(Keys::Primary, [Columns::Tenant, Columns::Id]);
         $Table->constrain(Keys::Unique, [Columns::Tenant, Columns::Email], name: 'members_email');
      };

      yield assert(
         assertion: $PostgreSQL->create(Tables::Members, $shape)->SQL
               === 'CREATE TABLE "members" ("tenant_id" BIGINT NOT NULL, "id" BIGINT NOT NULL, "email" VARCHAR(190) NOT NULL, PRIMARY KEY ("tenant_id", "id"), CONSTRAINT "members_email" UNIQUE ("tenant_id", "email"))'
            && $MySQL->create(Tables::Members, $shape)->SQL
               === 'CREATE TABLE `members` (`tenant_id` BIGINT NOT NULL, `id` BIGINT NOT NULL, `email` VARCHAR(190) NOT NULL, PRIMARY KEY (`tenant_id`, `id`), CONSTRAINT `members_email` UNIQUE (`tenant_id`, `email`))'
            && $SQLite->create(Tables::Members, $shape)->SQL
               === 'CREATE TABLE "members" ("tenant_id" INTEGER NOT NULL, "id" INTEGER NOT NULL, "email" TEXT NOT NULL, PRIMARY KEY ("tenant_id", "id"), CONSTRAINT "members_email" UNIQUE ("tenant_id", "email"))',
         description: 'constrain(Keys, array) compiles composite PRIMARY KEY and named UNIQUE across all three dialects'
      );

      // @ Unnamed composite UNIQUE generates deterministic name with dot replacement & truncation
      $UnnamedUnique = $PostgreSQL->create('audit.members', static function (Blueprint $Table): void {
         $Table->add('tenant_id', Types::BigInteger);
         $Table->add('email', Types::String)->limit(190);
         $Table->constrain(Keys::Unique, ['tenant_id', 'email']);
      });

      yield assert(
         assertion: $UnnamedUnique->SQL
            === 'CREATE TABLE "audit"."members" ("tenant_id" BIGINT NOT NULL, "email" VARCHAR(190) NOT NULL, CONSTRAINT "audit_members_tenant_id_email_unique" UNIQUE ("tenant_id", "email"))',
         description: 'Unnamed table-level UNIQUE generates a dot-safe deterministic constraint name'
      );

      $LongKey = new Key(
         'very_long_reporting_memberships_table_name_for_identifier_limit',
         Keys::Unique,
         ['extremely_long_tenant_column', 'extremely_long_email_column']
      );

      yield assert(
         assertion: $LongKey->name !== null && strlen($LongKey->name) <= 63,
         description: 'Long generated UNIQUE constraint names are truncated to 63 bytes'
      );

      // @ Named primary key and alter() table keys (MySQL refuses named Keys::Primary)
      $namedPK = static function (Blueprint $Table): void {
         $Table->constrain(Keys::Primary, ['tenant_id', 'id'], name: 'members_pk');
         $Table->constrain(Keys::Unique, ['tenant_id', 'email'], name: 'members_email');
      };
      $unnamedPK = static function (Blueprint $Table): void {
         $Table->constrain(Keys::Primary, ['tenant_id', 'id']);
         $Table->constrain(Keys::Unique, ['tenant_id', 'email'], name: 'members_email');
      };
      $namedPKCreate = static function (Blueprint $Table): void {
         $Table->add('tenant_id', Types::BigInteger);
         $Table->add('id', Types::BigInteger);
         $Table->constrain(Keys::Primary, ['tenant_id', 'id'], name: 'members_pk');
      };
      $scalarKey = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger);
         $Table->add('email', Types::String)->limit(190);
         $Table->constrain(Keys::Primary, 'id');
         $Table->constrain(Keys::Unique, 'email');
      };

      yield assert(
         assertion: $PostgreSQL->alter('members', $namedPK)->SQL
               === 'ALTER TABLE "members" ADD CONSTRAINT "members_pk" PRIMARY KEY ("tenant_id", "id"), ADD CONSTRAINT "members_email" UNIQUE ("tenant_id", "email")'
            && $MySQL->alter('members', $unnamedPK)->SQL
               === 'ALTER TABLE `members` ADD PRIMARY KEY (`tenant_id`, `id`), ADD CONSTRAINT `members_email` UNIQUE (`tenant_id`, `email`)'
            && str_contains((string) $refuse(static fn () => $MySQL->create('members', $namedPKCreate)), "\$Table->unconstrain('PRIMARY')")
            && str_contains((string) $refuse(static fn () => $MySQL->alter('members', $namedPK)), "\$Table->unconstrain('PRIMARY')")
            && $refuse(static fn () => $SQLite->alter('members', $namedPK))
               === 'SQLite schema dialect lacks capability: AddConstraint.'
            && $PostgreSQL->create('members', $scalarKey)->SQL
               === 'CREATE TABLE "members" ("id" BIGINT NOT NULL, "email" VARCHAR(190) NOT NULL, PRIMARY KEY ("id"), CONSTRAINT "members_email_unique" UNIQUE ("email"))',
         description: 'alter() compiles table-level keys, MySQL refuses named PRIMARY KEY with working hint, SQLite refuses AddConstraint, and scalar constrain() works'
      );

      // @ Primary key conflicts, nullable PK columns, empty/columnless create(), and invalid key inputs
      $bothPK = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
         $Table->add('tenant_id', Types::BigInteger);
         $Table->constrain(Keys::Primary, ['tenant_id', 'id']);
      };
      $twoInlinePK = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer)->constrain(Keys::Primary);
         $Table->add('b', Types::Integer)->constrain(Keys::Primary);
      };
      $twoTablePK = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->constrain(Keys::Primary, ['a']);
         $Table->constrain(Keys::Primary, ['b']);
      };
      $twoAlterPK = static function (Blueprint $Table): void {
         $Table->constrain(Keys::Primary, ['a']);
         $Table->constrain(Keys::Primary, ['b']);
      };
      $nullableInlinePK = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Primary)->nullable = true;
      };
      $nullableGeneratedInlinePK = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->generate()->constrain(Keys::Primary)->nullable = true;
      };
      $nullableTablePK = static function (Blueprint $Table): void {
         $Table->add('tenant_id', Types::Integer)->nullable = true;
         $Table->add('id', Types::Integer);
         $Table->constrain(Keys::Primary, ['tenant_id', 'id']);
      };
      $nullableSecondColPK = static function (Blueprint $Table): void {
         $Table->add('tenant_id', Types::Integer);
         $Table->add('id', Types::Integer)->nullable = true;
         $Table->constrain(Keys::Primary, ['tenant_id', 'id']);
      };
      $nullableCasePK = static function (Blueprint $Table): void {
         $Table->add('Tenant', Types::Integer)->nullable = true;
         $Table->add('id', Types::Integer);
         $Table->constrain(Keys::Primary, ['tenant', 'id']);
      };
      $nullableCaseReversePK = static function (Blueprint $Table): void {
         $Table->add('tenant', Types::Integer)->nullable = true;
         $Table->add('id', Types::Integer);
         $Table->constrain(Keys::Primary, ['TENANT', 'id']);
      };
      $pgCaseSensitivePK = static function (Blueprint $Table): void {
         $Table->add('tenant', Types::Integer);
         $Table->add('Tenant', Types::Integer)->nullable = true;
         $Table->constrain(Keys::Primary, ['tenant']);
      };
      $nullableSingleTablePK = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->nullable = true;
         $Table->constrain(Keys::Primary, 'id');
      };
      $keysOnlyCreate = static function (Blueprint $Table): void {
         $Table->constrain(Keys::Primary, ['a']);
      };
      $checksOnlyCreate = static function (Blueprint $Table): void {
         $Table->check('1 = 1');
      };
      $refsOnlyCreate = static function (Blueprint $Table): void {
         $Table->reference('a', 'parents');
      };
      $indexesOnlyCreate = static function (Blueprint $Table): void {
         $Table->index('a');
      };

      foreach ([$PostgreSQL, $MySQL, $SQLite] as $Engine) {
         yield assert(
            assertion: $refuse(static fn () => $Engine->create('t', $bothPK))
                  === 'Table cannot declare both a column primary key and a table primary key.'
               && $refuse(static fn () => $Engine->create('t', $twoInlinePK))
                  === 'Table cannot declare more than one primary key.'
               && $refuse(static fn () => $Engine->create('t', $twoTablePK))
                  === 'Table cannot declare more than one primary key.'
               && $refuse(static fn () => $Engine->alter('t', $twoAlterPK))
                  === 'Table cannot declare more than one primary key.'
               && $refuse(static fn () => $Engine->create('t', $nullableTablePK))
                  === 'Primary key column "tenant_id" cannot be nullable.'
               && $refuse(static fn () => $Engine->create('t', $nullableSecondColPK))
                  === 'Primary key column "id" cannot be nullable.'
               && $refuse(static fn () => $Engine->alter('t', $nullableTablePK))
                  === 'Primary key column "tenant_id" cannot be nullable.'
               && $refuse(static fn () => $Engine->create('t', $nullableSingleTablePK))
                  === 'Primary key column "id" cannot be nullable.'
               && $refuse(static fn () => $Engine->create('t', static function (Blueprint $Table): void {}))
                  === 'CREATE TABLE requires at least one column.'
               && $refuse(static fn () => $Engine->create('t', $keysOnlyCreate))
                  === 'CREATE TABLE requires at least one column.'
               && $refuse(static fn () => $Engine->create('t', $checksOnlyCreate))
                  === 'CREATE TABLE requires at least one column.'
               && $refuse(static fn () => $Engine->create('t', $refsOnlyCreate))
                  === 'CREATE TABLE requires at least one column.'
               && $refuse(static fn () => $Engine->create('t', $indexesOnlyCreate))
                  === 'CREATE TABLE requires at least one column.',
            description: 'Duplicate PKs (create & alter), nullable table-level PK columns (any position, create & alter), and column-less create() are refused on every dialect'
         );
      }

      // @ S3 / C6 / SCH-39: SQLite & MySQL match table-level PK nullability case-insensitively on both sides (create & alter); PostgreSQL stays case-sensitive
      yield assert(
         assertion: $refuse(static fn () => $SQLite->create('t', $nullableCasePK))
               === 'Primary key column "tenant" cannot be nullable.'
            && $refuse(static fn () => $MySQL->create('t', $nullableCasePK))
               === 'Primary key column "tenant" cannot be nullable.'
            && $refuse(static fn () => $SQLite->create('t', $nullableCaseReversePK))
               === 'Primary key column "TENANT" cannot be nullable.'
            && $refuse(static fn () => $SQLite->alter('t', $nullableCaseReversePK))
               === 'Primary key column "TENANT" cannot be nullable.'
            && $refuse(static fn () => $MySQL->create('t', $nullableCaseReversePK))
               === 'Primary key column "TENANT" cannot be nullable.'
            && $refuse(static fn () => $MySQL->alter('t', $nullableCaseReversePK))
               === 'Primary key column "TENANT" cannot be nullable.'
            && $PostgreSQL->create('t', $pgCaseSensitivePK)->SQL
               === 'CREATE TABLE "t" ("tenant" INTEGER NOT NULL, "Tenant" INTEGER, PRIMARY KEY ("tenant"))',
         description: 'S3/C6/SCH-39: SQLite and MySQL match table-level primary key nullability case-insensitively on both sides (create & alter), while PostgreSQL stays case-sensitive'
      );

      // @ v1.5 compatibility: inline nullable PKs (with or without generate()) keep exact parent SQL
      yield assert(
         assertion: $PostgreSQL->create('t', $nullableInlinePK)->SQL
               === 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY)'
            && $PostgreSQL->alter('t', $nullableInlinePK)->SQL
               === 'ALTER TABLE "t" ADD COLUMN "id" INTEGER PRIMARY KEY'
            && $PostgreSQL->create('t', $nullableGeneratedInlinePK)->SQL
               === 'CREATE TABLE "t" ("id" INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY)'
            && $PostgreSQL->alter('t', $nullableGeneratedInlinePK)->SQL
               === 'ALTER TABLE "t" ADD COLUMN "id" INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY'
            && $MySQL->create('t', $nullableInlinePK)->SQL
               === 'CREATE TABLE `t` (`id` INT PRIMARY KEY)'
            && $MySQL->alter('t', $nullableInlinePK)->SQL
               === 'ALTER TABLE `t` ADD COLUMN `id` INT PRIMARY KEY'
            && $MySQL->create('t', $nullableGeneratedInlinePK)->SQL
               === 'CREATE TABLE `t` (`id` INT AUTO_INCREMENT PRIMARY KEY)'
            && $MySQL->alter('t', $nullableGeneratedInlinePK)->SQL
               === 'ALTER TABLE `t` ADD COLUMN `id` INT AUTO_INCREMENT PRIMARY KEY'
            && $SQLite->create('t', $nullableInlinePK)->SQL
               === 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY)'
            && $SQLite->alter('t', $nullableInlinePK)->SQL
               === 'ALTER TABLE "t" ADD COLUMN "id" INTEGER PRIMARY KEY'
            && $SQLite->create('t', $nullableGeneratedInlinePK)->SQL
               === 'CREATE TABLE "t" ("id" INTEGER PRIMARY KEY AUTOINCREMENT)',
         description: 'v1.5 compatibility: inline nullable primary keys (with or without generate()) keep exact parent SQL on all three dialects'
      );

      // @ S1 / C2 / C3: Engine-exact duplicate-index detection under create(..., exists: true)
      $twoPartialsSameCol = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, where: 'b = 1');
         $Table->index('a', unique: true, where: 'b = 2');
      };
      $ambiguousCols = static function (Blueprint $Table): void {
         $Table->add('a_b', Types::Integer);
         $Table->add('c', Types::Integer);
         $Table->add('a', Types::Integer);
         $Table->add('b_c', Types::Integer);
         $Table->index(['a_b', 'c']);
         $Table->index(['a', 'b_c']);
      };
      $longPrefixClash = static function (Blueprint $Table): void {
         $prefix = str_repeat('x', 63);
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', name: "{$prefix}1");
         $Table->index('b', name: "{$prefix}2");
      };
      $utf8LeadClash = static function (Blueprint $Table): void {
         $prefix = str_repeat('a', 62);
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, name: "{$prefix}é");
         $Table->index('b', unique: true, name: "{$prefix}ł");
      };
      $utf8KeyIndexClash = static function (Blueprint $Table): void {
         $prefix = str_repeat('a', 62);
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->constrain(Keys::Unique, ['a'], name: "{$prefix}é");
         $Table->index('b', unique: true, name: "{$prefix}ł");
      };
      $namedPkIndexClash = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->constrain(Keys::Primary, ['a'], name: 'items_pk');
         $Table->index('b', unique: true, name: 'items_pk');
      };
      $keyIndexClash = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->constrain(Keys::Unique, ['a', 'b']);
         $Table->index(['a', 'b'], unique: true);
      };
      $pgTableNameClash = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->index('a', unique: true, name: 'items');
      };
      $pgInlinePkClash = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Primary);
         $Table->add('b', Types::Integer);
         $Table->index('b', unique: true, name: 'items_pkey');
      };
      $pgUnnamedTablePkClash = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->constrain(Keys::Primary, ['id']);
         $Table->index('b', unique: true, name: 'items_pkey');
      };
      $pgInlineUniqueClash = static function (Blueprint $Table): void {
         $Table->add('email', Types::String)->constrain(Keys::Unique);
         $Table->add('b', Types::Integer);
         $Table->index('b', unique: true, name: 'items_email_key');
      };
      $pgSeqClash = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
         $Table->add('b', Types::Integer);
         $Table->index('b', unique: true, name: 'items_id_seq');
      };
      $pgLongTable = str_repeat('t', 40);
      $pgLongCol = str_repeat('c', 40);
      $pgLongSeqClash = static function (Blueprint $Table) use ($pgLongCol): void {
         $Table->add($pgLongCol, Types::BigInteger)->generate()->constrain(Keys::Primary);
         $Table->add('b', Types::Integer);
         $Table->index('b', unique: true, name: str_repeat('t', 29) . '_' . str_repeat('c', 29) . '_seq');
      };
      $pgLong60Table = str_repeat('p', 60);
      $pgLong60PkeyClash = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Primary);
         $Table->add('b', Types::Integer);
         $Table->index('b', unique: true, name: str_repeat('p', 58) . '_pkey');
      };
      // @ SCH-39: 3-byte UTF-8 clash, distinct 63-byte UTF-8, >63-byte table name, no-PK _pkey, counter loop (_key1), multibyte label() truncation
      $pgUtf8ThreeByteClash = static function (Blueprint $Table): void {
         $prefix = str_repeat('a', 61);
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, name: "{$prefix}€");
         $Table->index('b', unique: true, name: "{$prefix}中");
      };
      $pgUtf8Distinct63 = static function (Blueprint $Table): void {
         $prefix = str_repeat('a', 61);
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, name: "{$prefix}éé");
         $Table->index('b', unique: true, name: "{$prefix}łł");
      };
      $pgOver63TableClash = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->index('a', unique: true, name: str_repeat('z', 63));
      };
      $pgNoPkPkeyIndex = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->index('a', unique: true, name: 'nopk_pkey');
      };
      $pgTwoCollidingUnique = static function (Blueprint $Table): void {
         $Table->add(str_repeat('c', 35) . '1', Types::Integer)->constrain(Keys::Unique);
         $Table->add(str_repeat('c', 35) . '2', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->index('v', unique: true, name: str_repeat('t', 29) . '_' . str_repeat('c', 28) . '_key1');
      };
      $pgUtf8LabelFirst = static function (Blueprint $Table): void {
         $Table->add(str_repeat('b', 35), Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->index('v', unique: true, name: str_repeat('a', 28) . '_' . str_repeat('b', 29) . '_key');
      };
      $pgUtf8LabelSecond = static function (Blueprint $Table): void {
         $Table->add(str_repeat('b', 28) . 'ézzzz', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->index('v', unique: true, name: str_repeat('a', 29) . '_' . str_repeat('b', 28) . '_key');
      };
      // @ SCH-36: redundant inline UNIQUE (covered by inline PK, single-col table PK/UNIQUE) does not reserve _key
      $pgRedundantInlinePkUnique = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Primary)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->index('v', unique: true, name: 'rt_id_key');
      };
      $pgRedundantInlineUniqueTablePk = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Primary, ['id']);
         $Table->index('v', unique: true, name: 'rt_id_key');
      };
      $pgRedundantInlineUniqueNamedTablePk = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Primary, ['id'], name: 'my_pk');
         $Table->index('v', unique: true, name: 'rt_id_key');
      };
      $pgRedundantInlineUniqueTableUnique = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['a']);
         $Table->index('v', unique: true, name: 'rt_a_key');
      };
      $pgRedundantPkUniqueWithSecondUnique = static function (Blueprint $Table): void {
         $Table->add(str_repeat('c', 35) . '1', Types::Integer)->constrain(Keys::Primary)->constrain(Keys::Unique);
         $Table->add(str_repeat('c', 35) . '2', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->index('v', unique: true, name: str_repeat('t', 29) . '_' . str_repeat('c', 28) . '_key1');
      };
      $pgInlinePkNamedTableUnique = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Primary);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['id']);
         $Table->index('v', unique: true, name: 'rt_pkey');
      };
      $pgInlineUniqueCompositePkClash = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Unique);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Primary, ['id', 'v']);
         $Table->index('v', unique: true, name: 'rt_id_key');
      };
      $pgTableUniqueBeforeNamedPk = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['id']);
         $Table->constrain(Keys::Primary, ['id'], name: 'sch36_pk_wins');
         $Table->index('v', unique: true, name: 'sch36_pk_wins');
      };
      $pgTableUniqueBeforeNamedPkFreeUnique = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['id']);
         $Table->constrain(Keys::Primary, ['id'], name: 'sch36_pk_wins');
         $Table->index('v', unique: true, name: 'rt_id_unique');
      };
      $pgNamedUniqueBeforeUnnamedPk = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['id'], name: 'u_wins');
         $Table->constrain(Keys::Primary, ['id']);
         $Table->index('v', unique: true, name: 'u_wins');
      };
      $pgTwoNamedUniquesClashFirst = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['id'], name: 'u_first');
         $Table->constrain(Keys::Unique, ['id'], name: 'u_second');
         $Table->index('v', unique: true, name: 'u_first');
      };
      $pgTwoNamedUniquesAllowSecond = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer);
         $Table->add('v', Types::Integer);
         $Table->constrain(Keys::Unique, ['id'], name: 'u_first');
         $Table->constrain(Keys::Unique, ['id'], name: 'u_second');
         $Table->index('v', unique: true, name: 'u_second');
      };

      // @ PostgreSQL create(exists: true) refuses every collision that IF NOT EXISTS would skip silently
      yield assert(
         assertion: str_contains((string) $refuse(static fn () => $PostgreSQL->create('accounts', $twoPartialsSameCol, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $ambiguousCols, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $longPrefixClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $utf8LeadClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $utf8KeyIndexClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $namedPkIndexClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $keyIndexClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('items', $pgTableNameClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('ns.items', $pgInlinePkClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('items', $pgUnnamedTablePkClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('items', $pgInlineUniqueClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('items', $pgSeqClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create($pgLongTable, $pgLongSeqClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create($pgLong60Table, $pgLong60PkeyClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('t', $pgUtf8ThreeByteClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create(str_repeat('z', 64), $pgOver63TableClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create(str_repeat('t', 30), $pgTwoCollidingUnique, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create(str_repeat('a', 28) . 'ézzzz', $pgUtf8LabelFirst, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create(str_repeat('a', 35), $pgUtf8LabelSecond, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('rt', $pgInlineUniqueCompositePkClash, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('rt', $pgTableUniqueBeforeNamedPk, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('rt', $pgNamedUniqueBeforeUnnamedPk, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $PostgreSQL->create('rt', $pgTwoNamedUniquesClashFirst, exists: true)), 'pass a distinct name:')
            && count($PostgreSQL->create('rt', $pgTableUniqueBeforeNamedPkFreeUnique, exists: true)->Followers) === 1
            && count($PostgreSQL->create('rt', $pgTwoNamedUniquesAllowSecond, exists: true)->Followers) === 1
            && count($PostgreSQL->create('t', $pgUtf8Distinct63, exists: true)->Followers) === 2
            && count($PostgreSQL->create('nopk', $pgNoPkPkeyIndex, exists: true)->Followers) === 1
            && count($PostgreSQL->create('rt', $pgRedundantInlinePkUnique, exists: true)->Followers) === 1
            && count($PostgreSQL->create('rt', $pgRedundantInlineUniqueTablePk, exists: true)->Followers) === 1
            && count($PostgreSQL->create('rt', $pgRedundantInlineUniqueNamedTablePk, exists: true)->Followers) === 1
            && count($PostgreSQL->create('rt', $pgRedundantInlineUniqueTableUnique, exists: true)->Followers) === 1
            && count($PostgreSQL->create(str_repeat('t', 30), $pgRedundantPkUniqueWithSecondUnique, exists: true)->Followers) === 1
            && count($PostgreSQL->create('rt', $pgInlinePkNamedTableUnique, exists: true)->Followers) === 1
            && count($PostgreSQL->create('accounts', $twoPartialsSameCol, exists: false)->Followers) === 2,
         description: 'S1/C3/SCH-36/SCH-39: PostgreSQL deduplicate() matches PG 16 naming, UTF-8 truncation, counter loop, redundant inline UNIQUE omission, and skips exists: false'
      );

      // @ SQLite create(exists: true) refuses ASCII case-insensitive & schema-resolved index collisions
      $sqliteCaseGen = static function (Blueprint $Table): void {
         $Table->add('a_b', Types::Integer);
         $Table->add('c', Types::Integer);
         $Table->add('A', Types::Integer);
         $Table->add('b_c', Types::Integer);
         $Table->index(['a_b', 'c'], unique: true);
         $Table->index(['A', 'b_c'], unique: true);
      };
      $sqliteCaseExp = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, name: 'u_idx');
         $Table->index('b', unique: true, name: 'U_IDX');
      };
      $sqliteMainQual = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, name: 'u_main');
         $Table->index('b', unique: true, name: 'MAIN.U_MAIN');
      };
      $sqliteAuxQual = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a', unique: true, name: 'u_aux');
         $Table->index('b', unique: true, name: 'aux.u_aux');
      };

      yield assert(
         assertion: str_contains((string) $refuse(static fn () => $SQLite->create('accounts', $twoPartialsSameCol, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $SQLite->create('t', $ambiguousCols, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $SQLite->create('t', $sqliteCaseGen, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $SQLite->create('t', $sqliteCaseExp, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $SQLite->create('t', $sqliteMainQual, exists: true)), 'pass a distinct name:')
            && str_contains((string) $refuse(static fn () => $SQLite->create('aux.items', $sqliteAuxQual, exists: true)), 'pass a distinct name:')
            && count($SQLite->create('accounts', $twoPartialsSameCol, exists: false)->Followers) === 2,
         description: 'S1/C3/SCH-39: SQLite create(exists: true) refuses duplicate, ASCII case-insensitive, and schema-resolved index name collisions, and skips exists: false'
      );

      // @ C2: MySQL and SQLite accept valid 64-byte explicit index names sharing first 63 bytes (no false PG cut)
      $My64 = $MySQL->create('t', $longPrefixClash, exists: true);
      $Sq64 = $SQLite->create('t', $longPrefixClash, exists: true);

      yield assert(
         assertion: str_contains($My64->SQL, str_repeat('x', 63) . '1')
            && str_contains($My64->SQL, str_repeat('x', 63) . '2')
            && count($Sq64->Followers) === 2
            && str_contains($Sq64->Followers[0]->SQL, str_repeat('x', 63) . '1')
            && str_contains($Sq64->Followers[1]->SQL, str_repeat('x', 63) . '2'),
         description: 'C2: MySQL and SQLite accept distinct 64-byte index names sharing the first 63 bytes'
      );

      $KeyedCols = new Key('t', Keys::Unique, [2 => 'a.b', 5 => 'c']);

      yield assert(
         assertion: $refuse(static fn () => new Key('t', Keys::Primary, [])) === 'Table key constraint requires at least one column.'
            && $refuse(static fn () => new Key('t', Keys::Primary, [''])) === 'Table key column name cannot be empty.'
            && $refuse(static fn () => new Key('t', Keys::Unique, ['a'], ' ')) === 'Constraint name cannot be empty.'
            && $KeyedCols->columns === ['a.b', 'c']
            && $KeyedCols->name === 't_a_b_c_unique',
         description: 'Key validates inputs, reindexes keyed column arrays and replaces dots in column names'
      );

      // # 3. Composite foreign keys and SCH-24 (unified inline named reference + cover())
      $compositeFK = static function (Blueprint $Table): void {
         $Table->add(Columns::Tenant, Types::BigInteger);
         $Table->add('parent_id', Types::BigInteger);
         $Table->reference(
            [Columns::Tenant, 'parent_id'],
            Tables::Tenants,
            [Columns::Tenant, Columns::Id]
         )->delete(References::Cascade)->update(References::Restrict);
      };

      yield assert(
         assertion: $PostgreSQL->create('orders', $compositeFK)->SQL
               === 'CREATE TABLE "orders" ("tenant_id" BIGINT NOT NULL, "parent_id" BIGINT NOT NULL, CONSTRAINT "orders_tenant_id_parent_id_tenants_fk" FOREIGN KEY ("tenant_id", "parent_id") REFERENCES "tenants" ("tenant_id", "id") ON DELETE CASCADE ON UPDATE RESTRICT)'
            && $MySQL->create('orders', $compositeFK)->SQL
               === 'CREATE TABLE `orders` (`tenant_id` BIGINT NOT NULL, `parent_id` BIGINT NOT NULL, CONSTRAINT `orders_tenant_id_parent_id_tenants_fk` FOREIGN KEY (`tenant_id`, `parent_id`) REFERENCES `tenants` (`tenant_id`, `id`) ON DELETE CASCADE ON UPDATE RESTRICT)'
            && $SQLite->create('orders', $compositeFK)->SQL
               === 'CREATE TABLE "orders" ("tenant_id" INTEGER NOT NULL, "parent_id" INTEGER NOT NULL, CONSTRAINT "orders_tenant_id_parent_id_tenants_fk" FOREIGN KEY ("tenant_id", "parent_id") REFERENCES "tenants" ("tenant_id", "id") ON DELETE CASCADE ON UPDATE RESTRICT)',
         description: 'Composite reference(array, table, array) compiles across PostgreSQL, MySQL and SQLite'
      );

      $KeyedRef = new Reference('orders', [2 => 'a.b', 5 => 'c'], 'parents', [3 => 'x', 7 => 'y']);
      $ExplicitRef = new Reference('orders', 'pid', 'parents', 'id', 'custom_fk');

      yield assert(
         assertion: $refuse(static fn () => new Reference('orders', ['a', 'b'], 'parents', 'id'))
               === 'Foreign key source and reference column counts must match.'
            && $refuse(static fn () => new Reference('orders', [], 'parents', []))
               === 'Foreign key requires at least one column.'
            && $refuse(static fn () => new Reference('orders', [' '], 'parents', ['id']))
               === 'Foreign key column name cannot be empty.'
            && $refuse(static fn () => new Reference('orders', ['a'], 'parents', [' ']))
               === 'Foreign key column name cannot be empty.'
            && $refuse(static fn () => new Reference('orders', ['a'], '', ['id']))
               === 'Foreign key target table cannot be empty.'
            && $refuse(static fn () => new Reference('orders', ['a'], 'parents', ['id'], ' '))
               === 'Constraint name cannot be empty.'
            && $KeyedRef->source === 'a.b'
            && $KeyedRef->column === 'x'
            && $KeyedRef->sources === ['a.b', 'c']
            && $KeyedRef->columns === ['x', 'y']
            && $KeyedRef->name === 'orders_a_b_c_parents_fk'
            && $KeyedRef->named === false
            && $ExplicitRef->named === true,
         description: 'Reference validates inputs, reindexes keyed arrays, replaces dots in columns and exposes source/column/named'
      );

      // @ SCH-35 / R3-13: unserializing v1.5 Reference payloads backfills $sources/$columns and compiles valid SQL on all 3 dialects
      $refClass = Reference::class;
      $v15InlinePayload = sprintf(
         'O:%d:"%s":7:{s:6:"origin";s:5:"posts";s:6:"source";s:9:"author_id";s:5:"table";s:5:"users";s:6:"column";s:2:"id";s:4:"name";s:24:"posts_author_id_users_fk";s:6:"Delete";N;s:6:"Update";N;}',
         strlen($refClass),
         $refClass
      );
      $v15TablePayload = sprintf(
         'O:%d:"%s":7:{s:6:"origin";s:5:"posts";s:6:"source";s:6:"org_id";s:5:"table";s:4:"orgs";s:6:"column";s:2:"id";s:4:"name";s:20:"posts_org_id_orgs_fk";s:6:"Delete";%s;s:6:"Update";%s;}',
         strlen($refClass),
         $refClass,
         rtrim(serialize(References::Cascade), ';'),
         rtrim(serialize(References::SetNull), ';')
      );
      $v15PartialPayload = sprintf(
         'O:%d:"%s":1:{s:6:"source";s:3:"pid";}',
         strlen($refClass),
         $refClass
      );
      $keyedSourcesPayload = sprintf(
         'O:%d:"%s":2:{s:7:"sources";a:2:{i:2;s:1:"a";i:5;s:1:"b";}s:7:"columns";a:2:{i:3;s:1:"x";i:7;s:1:"y";}}',
         strlen($refClass),
         $refClass
      );
      $badSourcesPayload = sprintf(
         'O:%d:"%s":2:{s:7:"sources";a:1:{i:0;i:123;}s:7:"columns";a:1:{i:0;s:2:"id";}}',
         strlen($refClass),
         $refClass
      );
      $blankSourcesPayload = sprintf(
         'O:%d:"%s":2:{s:7:"sources";a:1:{i:0;s:1:" ";}s:7:"columns";a:1:{i:0;s:2:"id";}}',
         strlen($refClass),
         $refClass
      );
      $badColumnsPayload = sprintf(
         'O:%d:"%s":2:{s:7:"sources";a:1:{i:0;s:3:"pid";}s:7:"columns";a:1:{i:0;s:1:" ";}}',
         strlen($refClass),
         $refClass
      );
      $nonStringColumnsPayload = sprintf(
         'O:%d:"%s":2:{s:7:"sources";a:1:{i:0;s:3:"pid";}s:7:"columns";a:1:{i:0;i:123;}}',
         strlen($refClass),
         $refClass
      );
      /** @var Reference $V15InlineRef */
      $V15InlineRef = unserialize($v15InlinePayload);
      /** @var Reference $V15TableRef */
      $V15TableRef = unserialize($v15TablePayload);
      /** @var Reference $V15PartialRef */
      $V15PartialRef = unserialize($v15PartialPayload);
      /** @var Reference $KeyedUnserializedRef */
      $KeyedUnserializedRef = unserialize($keyedSourcesPayload);
      /** @var Reference $V16RoundTrip */
      $V16RoundTrip = unserialize(serialize($KeyedRef));
      /** @var Reference $V16ExplicitRoundTrip */
      $V16ExplicitRoundTrip = unserialize(serialize($ExplicitRef));
      $badSourcesRefused = true;
      foreach ([$badSourcesPayload, $blankSourcesPayload] as $badRefPayload) {
         $threw = false;
         try {
            unserialize($badRefPayload);
         }
         catch (UnexpectedValueException) {
            $threw = true;
         }
         if ($threw === false) {
            $badSourcesRefused = false;
         }
      }
      $badColumnsRefused = true;
      foreach ([$badColumnsPayload, $nonStringColumnsPayload] as $badRefPayload) {
         $threw = false;
         try {
            unserialize($badRefPayload);
         }
         catch (UnexpectedValueException) {
            $threw = true;
         }
         if ($threw === false) {
            $badColumnsRefused = false;
         }
      }
      $V15Blueprint = new Blueprint('posts');
      $V15Blueprint->add('id', Types::Integer)->constrain(Keys::Primary);
      $V15Author = $V15Blueprint->add('author_id', Types::Integer);
      $V15Blueprint->add('org_id', Types::Integer);
      // @ Attach the unserialized v1.5 references directly to compile through all 3 dialects
      $ColRefProp = new ReflectionProperty($V15Author, 'Reference');
      $ColRefProp->setValue($V15Author, $V15InlineRef);
      $BpRefsProp = new ReflectionProperty($V15Blueprint, 'references');
      $BpRefsProp->setValue($V15Blueprint, [$V15TableRef]);

      yield assert(
         assertion: $V15InlineRef->origin === 'posts'
            && $V15InlineRef->source === 'author_id'
            && $V15InlineRef->sources === ['author_id']
            && $V15InlineRef->column === 'id'
            && $V15InlineRef->columns === ['id']
            && $V15InlineRef->named === false
            && $V15TableRef->sources === ['org_id']
            && $V15TableRef->columns === ['id']
            && $V15TableRef->Delete === References::Cascade
            && $V15TableRef->Update === References::SetNull
            && $V15PartialRef->source === 'pid'
            && $V15PartialRef->sources === ['pid']
            && $V15PartialRef->columns === []
            && $KeyedUnserializedRef->sources === ['a', 'b']
            && $KeyedUnserializedRef->columns === ['x', 'y']
            && $badSourcesRefused
            && $badColumnsRefused
            && $V16RoundTrip->sources === ['a.b', 'c']
            && $V16RoundTrip->columns === ['x', 'y']
            && $V16ExplicitRoundTrip->named === true
            && $PostgreSQL->Dialect->create($V15Blueprint)->SQL
               === 'CREATE TABLE "posts" ("id" INTEGER NOT NULL PRIMARY KEY, "author_id" INTEGER NOT NULL REFERENCES "users" ("id"), "org_id" INTEGER NOT NULL, CONSTRAINT "posts_org_id_orgs_fk" FOREIGN KEY ("org_id") REFERENCES "orgs" ("id") ON DELETE CASCADE ON UPDATE SET NULL)'
            && $MySQL->Dialect->create($V15Blueprint)->SQL
               === 'CREATE TABLE `posts` (`id` INT NOT NULL PRIMARY KEY, `author_id` INT NOT NULL, `org_id` INT NOT NULL, CONSTRAINT `posts_author_id_users_fk` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`), CONSTRAINT `posts_org_id_orgs_fk` FOREIGN KEY (`org_id`) REFERENCES `orgs` (`id`) ON DELETE CASCADE ON UPDATE SET NULL)'
            && $SQLite->Dialect->create($V15Blueprint)->SQL
               === 'CREATE TABLE "posts" ("id" INTEGER NOT NULL PRIMARY KEY, "author_id" INTEGER NOT NULL REFERENCES "users" ("id"), "org_id" INTEGER NOT NULL, CONSTRAINT "posts_org_id_orgs_fk" FOREIGN KEY ("org_id") REFERENCES "orgs" ("id") ON DELETE CASCADE ON UPDATE SET NULL)',
         description: 'SCH-35: v1.5 serialized Reference payloads (full and partial) backfill $sources/$columns, validate element types, preserve origin/Update/named and compile valid foreign keys on all three dialects'
      );

      // @ SQLite alter() refuses table-level reference() alone and beside add()
      yield assert(
         assertion: $refuse(static fn () => $SQLite->alter('orders', static fn (Blueprint $Table) => $Table->reference('parent_id', 'parents')))
               === 'SQLite schema dialect lacks capability: AddConstraint.'
            && $refuse(static fn () => $SQLite->alter('orders', static function (Blueprint $Table): void {
               $Table->add('parent_id', Types::Integer)->nullable = true;
               $Table->reference('parent_id', 'parents');
            })) === 'SQLite schema dialect lacks capability: AddConstraint.',
         description: 'SQLite alter() refuses table-level reference() alone and beside add() with AddConstraint'
      );

      // @ SCH-24: unnamed inline reference lets engine name it (v1.5 _fkey BC); explicit name writes CONSTRAINT;
      //   unnamed inline folds into table-level reference even under a custom table-level name
      $dualRef = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::BigInteger)->reference('parents');
         $Table->reference('parent_id', 'parents')->delete(References::Cascade);
      };
      $dualCustomNameRef = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::BigInteger)->reference('parents');
         $Table->reference('parent_id', 'parents', name: 'children_custom_fk')->delete(References::Cascade);
      };
      $unnamedInlineRef = static function (Blueprint $Table): void {
         $Table->add('team_id', Types::BigInteger)->reference('teams');
      };
      $namedInlineRef = static function (Blueprint $Table): void {
         $Table->add('team_id', Types::BigInteger)->reference('teams', 'id', 'members_team_fk');
      };
      $explicitSameNameRef = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::BigInteger)->reference('parents', 'id', 'shared_fk');
         $Table->reference('parent_id', 'parents', name: 'shared_fk')->delete(References::Cascade);
      };
      $unnamedInlineDeleteClash = static function (Blueprint $Table): void {
         $Column = $Table->add('parent_id', Types::BigInteger)->reference('parents');
         $Column->Reference?->delete(References::Restrict);
         $Table->reference('parent_id', 'parents')->delete(References::Cascade);
      };
      $sqliteSchemaNormalizedCover = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::Integer)->reference('main.parents');
         $Table->reference('parent_id', 'parents', name: 'children_norm_fk')->delete(References::Cascade);
      };
      $sqliteSchemaNormalizedCoverReverse = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::Integer)->reference('parents');
         $Table->reference('parent_id', 'main.parents', name: 'children_norm_rev_fk')->delete(References::Cascade);
      };

      yield assert(
         assertion: $PostgreSQL->create('children', $dualRef)->SQL
               === 'CREATE TABLE "children" ("parent_id" BIGINT NOT NULL, CONSTRAINT "children_parent_id_parents_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $SQLite->create('children', $dualRef)->SQL
               === 'CREATE TABLE "children" ("parent_id" INTEGER NOT NULL, CONSTRAINT "children_parent_id_parents_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $MySQL->create('children', $dualRef)->SQL
               === 'CREATE TABLE `children` (`parent_id` BIGINT NOT NULL, CONSTRAINT `children_parent_id_parents_fk` FOREIGN KEY (`parent_id`) REFERENCES `parents` (`id`) ON DELETE CASCADE)'
            && $PostgreSQL->create('children', $dualCustomNameRef)->SQL
               === 'CREATE TABLE "children" ("parent_id" BIGINT NOT NULL, CONSTRAINT "children_custom_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $SQLite->create('children', $dualCustomNameRef)->SQL
               === 'CREATE TABLE "children" ("parent_id" INTEGER NOT NULL, CONSTRAINT "children_custom_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $MySQL->create('children', $dualCustomNameRef)->SQL
               === 'CREATE TABLE `children` (`parent_id` BIGINT NOT NULL, CONSTRAINT `children_custom_fk` FOREIGN KEY (`parent_id`) REFERENCES `parents` (`id`) ON DELETE CASCADE)'
            && $PostgreSQL->create('children', $explicitSameNameRef)->SQL
               === 'CREATE TABLE "children" ("parent_id" BIGINT NOT NULL, CONSTRAINT "shared_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $PostgreSQL->create('children', $unnamedInlineDeleteClash)->SQL
               === 'CREATE TABLE "children" ("parent_id" BIGINT NOT NULL REFERENCES "parents" ("id") ON DELETE RESTRICT, CONSTRAINT "children_parent_id_parents_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $SQLite->create('children', $sqliteSchemaNormalizedCover)->SQL
               === 'CREATE TABLE "children" ("parent_id" INTEGER NOT NULL, CONSTRAINT "children_norm_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $SQLite->create('children', $sqliteSchemaNormalizedCoverReverse)->SQL
               === 'CREATE TABLE "children" ("parent_id" INTEGER NOT NULL, CONSTRAINT "children_norm_rev_fk" FOREIGN KEY ("parent_id") REFERENCES "parents" ("id") ON DELETE CASCADE)'
            && $PostgreSQL->create('members', $unnamedInlineRef)->SQL
               === 'CREATE TABLE "members" ("team_id" BIGINT NOT NULL REFERENCES "teams" ("id"))'
            && $SQLite->create('members', $unnamedInlineRef)->SQL
               === 'CREATE TABLE "members" ("team_id" INTEGER NOT NULL REFERENCES "teams" ("id"))'
            && $PostgreSQL->create('members', $namedInlineRef)->SQL
               === 'CREATE TABLE "members" ("team_id" BIGINT NOT NULL CONSTRAINT "members_team_fk" REFERENCES "teams" ("id"))'
            && $SQLite->create('members', $namedInlineRef)->SQL
               === 'CREATE TABLE "members" ("team_id" INTEGER NOT NULL CONSTRAINT "members_team_fk" REFERENCES "teams" ("id"))',
         description: 'SCH-24 & S4: unnamed inline references keep engine naming, explicit names fold only when equal, rule clashes stay separate, and SQLite normalizes schema in cover()'
      );

      // @ SCH-33 & C6: SQLite foreign key to schema-qualified table strips matching schema (case-insensitive) and refuses cross-schema
      $sqliteSameSchema = static function (Blueprint $Table): void {
         $Table->add('id', Types::Integer)->constrain(Keys::Primary);
         $Table->add('parent_id', Types::Integer)->reference('aux.parents');
         $Table->add('other_id', Types::Integer);
         $Table->reference('other_id', 'AUX.parents', name: 'aux_other_fk');
      };
      $sqliteSameSchemaReverse = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::Integer)->reference('aux.parents');
      };
      $sqliteMainSchema = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::Integer)->reference('MAIN.parents');
      };
      $sqliteCrossSchema = static function (Blueprint $Table): void {
         $Table->add('parent_id', Types::Integer)->reference('other.parents');
      };

      yield assert(
         assertion: $SQLite->create('aux.children', $sqliteSameSchema)->SQL
               === 'CREATE TABLE "aux"."children" ("id" INTEGER NOT NULL PRIMARY KEY, "parent_id" INTEGER NOT NULL REFERENCES "parents" ("id"), "other_id" INTEGER NOT NULL, CONSTRAINT "aux_other_fk" FOREIGN KEY ("other_id") REFERENCES "parents" ("id"))'
            && $SQLite->create('AUX.children', $sqliteSameSchemaReverse)->SQL
               === 'CREATE TABLE "AUX"."children" ("parent_id" INTEGER NOT NULL REFERENCES "parents" ("id"))'
            && $SQLite->create('children', $sqliteMainSchema)->SQL
               === 'CREATE TABLE "children" ("parent_id" INTEGER NOT NULL REFERENCES "parents" ("id"))'
            && $refuse(static fn () => $SQLite->create('aux.children', $sqliteCrossSchema))
               === 'SQLite foreign keys cannot reference a table in another schema ("aux.children" -> "other.parents").'
            && $refuse(static fn () => $SQLite->create('children', $sqliteCrossSchema))
               === 'SQLite foreign keys cannot reference a table in another schema ("children" -> "other.parents").',
         description: 'SCH-33, C6 & SCH-39: SQLite strips matching schema (case-insensitive on both origin and target) on REFERENCES and refuses cross-schema foreign keys by name'
      );

      // # 4. Named and unnamed table-level CHECK constraints & MySQL unconstrain()
      $checked = static function (Blueprint $Table): void {
         $Table->add('amount', Types::Integer);
         $Table->add('discount', Types::Integer);
         $Table->check('amount > 0', name: 'orders_amount_positive');
         $Table->check(new Expression('discount <= amount'));
      };

      yield assert(
         assertion: $PostgreSQL->create('orders', $checked)->SQL
               === 'CREATE TABLE "orders" ("amount" INTEGER NOT NULL, "discount" INTEGER NOT NULL, CONSTRAINT "orders_amount_positive" CHECK (amount > 0), CHECK (discount <= amount))'
            && $MySQL->create('orders', $checked)->SQL
               === 'CREATE TABLE `orders` (`amount` INT NOT NULL, `discount` INT NOT NULL, CONSTRAINT `orders_amount_positive` CHECK (amount > 0), CHECK (discount <= amount))'
            && $SQLite->create('orders', $checked)->SQL
               === 'CREATE TABLE "orders" ("amount" INTEGER NOT NULL, "discount" INTEGER NOT NULL, CONSTRAINT "orders_amount_positive" CHECK (amount > 0), CHECK (discount <= amount))',
         description: 'Table-level named and unnamed CHECK constraints compile across PostgreSQL, MySQL and SQLite'
      );

      $replaceCheck = static function (Blueprint $Table): void {
         $Table->check('amount >= 0', name: 'orders_amount_positive');
         $Table->unconstrain('orders_amount_positive');
      };
      $dropConstraintAndCol = static function (Blueprint $Table): void {
         $Table->remove('legacy');
         $Table->unconstrain(Columns::Tenant);
      };

      yield assert(
         assertion: $PostgreSQL->alter('orders', $replaceCheck)->SQL
               === 'ALTER TABLE "orders" DROP CONSTRAINT "orders_amount_positive", ADD CONSTRAINT "orders_amount_positive" CHECK (amount >= 0)'
            && $MySQL->alter('orders', $replaceCheck)->SQL
               === 'ALTER TABLE `orders` DROP CONSTRAINT `orders_amount_positive`, ADD CONSTRAINT `orders_amount_positive` CHECK (amount >= 0)'
            && $PostgreSQL->alter('orders', $dropConstraintAndCol)->SQL
               === 'ALTER TABLE "orders" DROP CONSTRAINT "tenant_id", DROP COLUMN "legacy"'
            && $MySQL->alter('orders', $dropConstraintAndCol)->SQL
               === 'ALTER TABLE `orders` DROP CONSTRAINT `tenant_id`, DROP COLUMN `legacy`'
            && $MySQL->unconstrain('orders', 'orders_user_fk')->SQL
               === 'ALTER TABLE `orders` DROP FOREIGN KEY `orders_user_fk`'
            && $refuse(static fn () => $SQLite->alter('orders', static fn (Blueprint $Table) => $Table->check('amount >= 0', name: 'orders_amount_positive')))
               === 'SQLite schema dialect lacks capability: AddConstraint.'
            && $refuse(static fn () => $SQLite->alter('orders', static fn (Blueprint $Table) => $Table->unconstrain('orders_amount_positive')))
               === 'SQLite schema dialect lacks capability: DropConstraint.'
            && $refuse(static fn () => $PostgreSQL->alter('orders', static fn (Blueprint $Table) => $Table->unconstrain(' ')))
               === 'Constraint name cannot be empty.',
         description: 'Blueprint::unconstrain() accepts enums, compiles DROP CONSTRAINT before DROP COLUMN and ADD, Schema::unconstrain() keeps DROP FOREIGN KEY on MySQL 5.7+, and SQLite refuses DropConstraint'
      );

      yield assert(
         assertion: $refuse(static fn () => new Check(' ')) === 'Schema check expression cannot be empty.'
            && $refuse(static fn () => new Check('amount > 0', ' ')) === 'Constraint name cannot be empty.'
            && $refuse(static fn () => new Check(new Expression('amount > ?', [0]), 'ck'))
               === 'SQL expression with bound values cannot be rendered as text.',
         description: 'Check rejects empty expressions, blank names and bound expressions'
      );

      // # 5. SCH-3 & Partial indexes (create, alter, followers, query() refusal, Guard expansion)
      $withIndexes = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
         $Table->add('email', Types::String)->limit(190);
         $Table->add('deleted_at', Types::Timestamp)->nullable = true;
         $Table->index('email', unique: true, where: 'deleted_at IS NULL');
         $Table->index(['deleted_at', 'id']);
      };

      $PgCreate = $PostgreSQL->create('users', $withIndexes);
      $PgCreateExists = $PostgreSQL->create('users', $withIndexes, exists: true);
      $SqliteCreate = $SQLite->create('users', $withIndexes);
      $SqliteCreateExists = $SQLite->create('users', $withIndexes, exists: true);

      yield assert(
         assertion: $PgCreate->SQL === 'CREATE TABLE "users" ("id" BIGINT GENERATED BY DEFAULT AS IDENTITY NOT NULL PRIMARY KEY, "email" VARCHAR(190) NOT NULL, "deleted_at" TIMESTAMP)'
            && count($PgCreate->Followers) === 2
            && $PgCreate->Followers[0]->SQL === 'CREATE UNIQUE INDEX "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL'
            && $PgCreate->Followers[1]->SQL === 'CREATE INDEX "users_deleted_at_id_index" ON "users" ("deleted_at", "id")'
            && $PgCreateExists->Followers[0]->SQL === 'CREATE UNIQUE INDEX IF NOT EXISTS "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL'
            && count($SqliteCreate->Followers) === 2
            && $SqliteCreate->Followers[0]->SQL === 'CREATE UNIQUE INDEX "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL'
            && $SqliteCreateExists->Followers[0]->SQL === 'CREATE UNIQUE INDEX IF NOT EXISTS "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL',
         description: 'SCH-3: PostgreSQL and SQLite emit create() indexes as Query::$Followers with partial WHERE and IF NOT EXISTS when exists: true'
      );

      // @ MySQL emits non-partial indexes inline in CREATE TABLE and ALTER TABLE, and refuses partial indexes
      $mysqlIndexed = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate()->constrain(Keys::Primary);
         $Table->add('email', Types::String)->limit(190);
         $Table->index('email', unique: true);
         $Table->index(['id', 'email']);
      };
      $MyCreate = $MySQL->create('users', $mysqlIndexed);

      yield assert(
         assertion: $MyCreate->Followers === []
            && $MyCreate->SQL === 'CREATE TABLE `users` (`id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, `email` VARCHAR(190) NOT NULL, UNIQUE INDEX `users_email_unique` (`email`), INDEX `users_id_email_index` (`id`, `email`))'
            && $MySQL->alter('users', static fn (Blueprint $Table) => $Table->index('email', unique: true))->SQL
               === 'ALTER TABLE `users` ADD UNIQUE INDEX `users_email_unique` (`email`)'
            && $refuse(static fn () => $MySQL->create('users', $withIndexes))
               === 'MySQL schema dialect lacks capability: PartialIndex.'
            && $refuse(static fn () => $MySQL->alter('users', static fn (Blueprint $Table) => $Table->index('email', where: 'deleted_at IS NULL')))
               === 'MySQL schema dialect lacks capability: PartialIndex.'
            && $refuse(static fn () => $MySQL->index('users', 'email', unique: true, where: 'deleted_at IS NULL'))
               === 'MySQL schema dialect lacks capability: PartialIndex.',
         description: 'MySQL compiles inline indexes in CREATE/ALTER TABLE with no followers and refuses partial indexes everywhere'
      );

      // @ Index-only alter() and mixed alter() on PostgreSQL and SQLite
      $PgAlterIndexOnly = $PostgreSQL->alter('users', static function (Blueprint $Table): void {
         $Table->index('email', unique: true, where: new Expression('deleted_at IS NULL'));
         $Table->index('created_at');
      });
      $PgAlterRenameAndIndex = $PostgreSQL->alter('users', static function (Blueprint $Table): void {
         $Table->rename('mail', 'email');
         $Table->index('email');
      });
      $SqliteAlterAddAndIndex = $SQLite->alter('users', static function (Blueprint $Table): void {
         $Table->add('slug', Types::String)->default = '';
         $Table->index('slug', unique: true, where: "slug <> ''");
      });
      $SqliteAlterIndexOnly = $SQLite->alter('users', static function (Blueprint $Table): void {
         $Table->index('email');
      });
      $SqliteAlterTwoIndexes = $SQLite->alter('users', static function (Blueprint $Table): void {
         $Table->index('email', unique: true);
         $Table->index('created_at');
      });
      $SqliteMultiAction = static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer)->default = 0;
         $Table->remove('old');
      };

      yield assert(
         assertion: $PgAlterIndexOnly->SQL === 'CREATE UNIQUE INDEX "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL'
            && count($PgAlterIndexOnly->Followers) === 1
            && $PgAlterIndexOnly->Followers[0]->SQL === 'CREATE INDEX "users_created_at_index" ON "users" ("created_at")'
            && $PgAlterRenameAndIndex->SQL === 'ALTER TABLE "users" RENAME COLUMN "mail" TO "email"'
            && count($PgAlterRenameAndIndex->Followers) === 1
            && $PgAlterRenameAndIndex->Followers[0]->SQL === 'CREATE INDEX "users_email_index" ON "users" ("email")'
            && $SqliteAlterAddAndIndex->SQL === 'ALTER TABLE "users" ADD COLUMN "slug" TEXT NOT NULL DEFAULT \'\''
            && count($SqliteAlterAddAndIndex->Followers) === 1
            && $SqliteAlterAddAndIndex->Followers[0]->SQL === 'CREATE UNIQUE INDEX "users_slug_unique" ON "users" ("slug") WHERE slug <> \'\''
            && $SqliteAlterIndexOnly->SQL === 'CREATE INDEX "users_email_index" ON "users" ("email")'
            && $SqliteAlterIndexOnly->Followers === []
            && $SqliteAlterTwoIndexes->SQL === 'CREATE UNIQUE INDEX "users_email_unique" ON "users" ("email")'
            && count($SqliteAlterTwoIndexes->Followers) === 1
            && $SqliteAlterTwoIndexes->Followers[0]->SQL === 'CREATE INDEX "users_created_at_index" ON "users" ("created_at")'
            && $refuse(static fn () => $SQLite->alter('users', $SqliteMultiAction))
               === 'SQLite schema dialect lacks capability: MultiActionAlter.',
         description: 'alter() handles single and multi index-only blueprints on PostgreSQL/SQLite and SQLite refuses MultiActionAlter'
      );

      // @ Schema::index(..., where:) standalone, keyed/blank/dotted Index columns
      $KeyedIdx = new Index('users', [2 => 'a.b', 5 => 'c']);

      yield assert(
         assertion: $PostgreSQL->index('users', 'email', unique: true, where: 'deleted_at IS NULL')->SQL
               === 'CREATE UNIQUE INDEX "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL'
            && $SQLite->index('users', 'email', unique: true, where: new Expression('deleted_at IS NULL'))->SQL
               === 'CREATE UNIQUE INDEX "users_email_unique" ON "users" ("email") WHERE deleted_at IS NULL'
            && $refuse(static fn () => new Index('users', [])) === 'Index requires at least one column.'
            && $refuse(static fn () => new Index('users', [' '])) === 'Index column name cannot be empty.'
            && $refuse(static fn () => new Index('users', ['email'], ' ')) === 'Index name cannot be empty.'
            && $refuse(static fn () => new Index('users', ['email'], where: ' ')) === 'Index predicate cannot be empty.'
            && $refuse(static fn () => new Index('users', ['email'], where: new Expression('active = ?', [1])))
               === 'SQL expression with bound values cannot be rendered as text.'
            && $KeyedIdx->columns === ['a.b', 'c']
            && $KeyedIdx->name === 'users_a_b_c_index',
         description: 'Standalone Schema::index() supports where: and Index validates columns, name, predicate and reindexes keyed arrays'
      );

      // @ Multi-statement Query: split(), nested flattening, query()/Normalized/Builder refusal, Guard & Seed preview expansion
      $Nested = new Query('SELECT 1', reading: true, Followers: [
         new Query('SELECT 2', reading: true, Followers: [new Query('CREATE TABLE "x" ("id" INTEGER)')]),
      ]);
      $split = $Nested->split();

      yield assert(
         assertion: count($Nested->Followers) === 2
            && $Nested->reading === false
            && count($split) === 3
            && $split[0]->SQL === 'SELECT 1' && $split[0]->Followers === []
            && $split[1]->SQL === 'SELECT 2' && $split[1]->Followers === []
            && $split[2]->SQL === 'CREATE TABLE "x" ("id" INTEGER)' && $split[2]->Followers === [],
         description: 'Query flattens nested followers, updates reading when any follower writes, and split() returns single-statement queries'
      );

      $badFollower = false;
      try {
         // @phpstan-ignore-next-line
         new Query('SELECT 1', Followers: ['not-a-query']);
      }
      catch (TypeError) {
         $badFollower = true;
      }

      $OneFollower = new Query('CREATE TABLE "t" ("a" INTEGER)', Followers: [new Query('CREATE INDEX "t_a_index" ON "t" ("a")')]);

      yield assert(
         assertion: $badFollower
            && $refuse(static fn () => $PgCreate->slice(1)) === 'SQL query with followers cannot be sliced.'
            && $refuse(static fn () => (string) $PgCreate)
               === 'SQL query with followers cannot be cast to string: iterate $Query->split() in order.'
            && $refuse(static fn () => (string) $OneFollower)
               === 'SQL query with followers cannot be cast to string: iterate $Query->split() in order.'
            && (string) $PgCreate->split()[0] === $PgCreate->SQL,
         description: 'Query rejects non-Query followers, refuses slice() and __toString() for 1 or more followers, and casts single statements'
      );

      $SQLiteDB = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);

      yield assert(
         assertion: str_contains((string) $refuse(static fn () => new Normalized($PgCreate)), 'SQL query() runs one statement at a time')
            && str_contains((string) $refuse(static fn () => $SQLiteDB->query($SqliteCreate)), 'SQL query() runs one statement at a time')
            && $refuse(static fn () => $SQLiteDB->table(new Identifier('users'))->filter(new Identifier('id'), Operators::In, $SqliteCreate)->compile())
               === 'SQL subquery cannot carry follow-up statements.',
         description: 'Normalized, SQL::query() and Builder subqueries refuse multi-statement queries by name'
      );

      $Transaction = $SQLiteDB->begin();
      $SQLiteDB->await($Transaction->Operation);
      $txRefused = $refuse(static fn () => $Transaction->query($SqliteCreate));
      $SQLiteDB->await($Transaction->rollback());

      yield assert(
         assertion: $txRefused !== null && str_contains($txRefused, 'SQL query() runs one statement at a time'),
         description: 'Transaction::query() refuses multi-statement queries by name'
      );

      $Guard = new Guard($SQLiteDB, $SQLiteDB->Pool, $SQLite->Dialect, '/tmp', '/tmp/unused.lock', 'Migration');
      $expanded = $Guard->normalize($SqliteCreate);

      yield assert(
         assertion: count($expanded) === 3
            && $expanded[0]->SQL === $SqliteCreate->SQL
            && $expanded[1]->SQL === $SqliteCreate->Followers[0]->SQL
            && $expanded[2]->SQL === $SqliteCreate->Followers[1]->SQL,
         description: 'Guard::normalize() expands Query::$Followers in order for migration and seed runners'
      );

      // @ Seed::preview() and Seed::run() expand followers in order
      $SQLiteDB->await($SQLiteDB->query('CREATE TABLE seed_items (id INTEGER PRIMARY KEY, label TEXT)'));
      $seedPath = BOOTGLY_STORAGE_DIR . 'tests/schema-followers-seed-' . uniqid('', true);
      mkdir($seedPath, 0775, true);
      file_put_contents("{$seedPath}/01_multi.php", <<<'PHP'
<?php
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Seed;
use Bootgly\ADI\Databases\SQL\Seed\Seeder;

return new Seeder(
   Run: fn (SQL $Database, Seed $Seed) => new Query(
      "INSERT INTO seed_items (id, label) VALUES (1, 'first')",
      Followers: [new Query("INSERT INTO seed_items (id, label) VALUES (2, 'second')")]
   )
);
PHP);

      try {
         $SeedRunner = new SeedRunner($SQLiteDB, $seedPath, "{$seedPath}/seed.lock");
         $preview = $SeedRunner->preview();
         $ran = $SeedRunner->run();
         $seeded = $SQLiteDB->await($SQLiteDB->query('SELECT id, label FROM seed_items ORDER BY id ASC'))->Result?->rows ?? [];

         yield assert(
            assertion: ($preview['01_multi'][0]['sql'] ?? null) === "INSERT INTO seed_items (id, label) VALUES (1, 'first')"
               && ($preview['01_multi'][1]['sql'] ?? null) === "INSERT INTO seed_items (id, label) VALUES (2, 'second')"
               && $ran === ['01_multi']
               && count($seeded) === 2
               && ($seeded[0]['label'] ?? null) === 'first'
               && ($seeded[1]['label'] ?? null) === 'second',
            description: 'Seed Runner::preview() and run() expand and execute multi-statement Query followers in order'
         );
      }
      finally {
         foreach (glob("{$seedPath}/*") ?: [] as $file) {
            unlink($file);
         }
         if (is_dir($seedPath)) {
            rmdir($seedPath);
         }
      }

      // # 6. SCH-31: create() refuses alter-only verbs (remove, change, rename, unconstrain)
      foreach ([$PostgreSQL, $MySQL, $SQLite] as $Engine) {
         yield assert(
            assertion: $refuse(static fn () => $Engine->create('t', static function (Blueprint $Table): void {
               $Table->add('id', Types::Integer);
               $Table->change('id', Types::BigInteger);
            })) === 'CREATE TABLE does not support change().'
               && $refuse(static fn () => $Engine->create('t', static function (Blueprint $Table): void {
                  $Table->add('id', Types::Integer);
                  $Table->remove('old');
               })) === 'CREATE TABLE does not support remove().'
               && $refuse(static fn () => $Engine->create('t', static function (Blueprint $Table): void {
                  $Table->add('id', Types::Integer);
                  $Table->rename('a', 'b');
               })) === 'CREATE TABLE does not support rename().'
               && $refuse(static fn () => $Engine->create('t', static function (Blueprint $Table): void {
                  $Table->add('id', Types::Integer);
                  $Table->unconstrain('ck_old');
               })) === 'CREATE TABLE does not support unconstrain().',
            description: 'SCH-31: create() refuses change(), remove(), rename() and unconstrain() on every dialect'
         );
      }

      // # 7. SCH-5, SQLite single-column table PK promotion, v1.5 MySQL generated compatibility & GENERATED ALWAYS
      $nonPrimaryGenerated = static function (Blueprint $Table): void {
         $Table->add('uid', Types::String)->limit(36)->constrain(Keys::Primary);
         $Table->add('seq', Types::BigInteger)->generate()->constrain(Keys::Unique);
      };
      $compositeWithGenerated = static function (Blueprint $Table): void {
         $Table->add('tenant_id', Types::BigInteger);
         $Table->add('id', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, ['tenant_id', 'id']);
      };
      $compositeWithGeneratedFirst = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate();
         $Table->add('tenant_id', Types::BigInteger);
         $Table->constrain(Keys::Primary, ['id', 'tenant_id']);
      };
      $tableUniqueGenerated = static function (Blueprint $Table): void {
         $Table->add('uid', Types::String)->limit(36)->constrain(Keys::Primary);
         $Table->add('seq', Types::BigInteger)->generate();
         $Table->constrain(Keys::Unique, 'seq');
      };
      $singleTablePKPlain = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger);
         $Table->constrain(Keys::Primary, 'id');
      };
      $promotedPlusSecondGen = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate();
         $Table->add('seq', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, 'id');
      };
      $compositeWithGeneratedIndexed = static function (Blueprint $Table): void {
         $Table->add('tenant_id', Types::BigInteger);
         $Table->add('id', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, ['tenant_id', 'id']);
         $Table->index('id');
      };
      $singleTablePKGenerated = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, 'id');
      };
      $singleTablePKGeneratedCase = static function (Blueprint $Table): void {
         $Table->add('ID', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, 'id');
      };
      $singleTablePKGeneratedCaseReverse = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, 'ID');
      };
      $singleNamedTablePKGenerated = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate();
         $Table->constrain(Keys::Primary, 'id', name: 'items_pk');
      };
      $alwaysGenerated = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate(always: true)->constrain(Keys::Primary);
      };

      yield assert(
         assertion: $PostgreSQL->create('tickets', $nonPrimaryGenerated)->SQL
               === 'CREATE TABLE "tickets" ("uid" VARCHAR(36) NOT NULL PRIMARY KEY, "seq" BIGINT GENERATED BY DEFAULT AS IDENTITY NOT NULL UNIQUE)'
            && $MySQL->create('tickets', $nonPrimaryGenerated)->SQL
               === 'CREATE TABLE `tickets` (`uid` VARCHAR(36) NOT NULL PRIMARY KEY, `seq` BIGINT NOT NULL AUTO_INCREMENT UNIQUE)'
            && $refuse(static fn () => $SQLite->create('tickets', $nonPrimaryGenerated))
               === 'SQLite schema dialect lacks capability: GeneratedColumn.'
            && $refuse(static fn () => $SQLite->create('items', $compositeWithGenerated))
               === 'SQLite schema dialect lacks capability: GeneratedColumn.'
            && $refuse(static fn () => $SQLite->create('items', $compositeWithGeneratedFirst))
               === 'SQLite schema dialect lacks capability: GeneratedColumn.'
            && $refuse(static fn () => $SQLite->create('tickets', $tableUniqueGenerated))
               === 'SQLite schema dialect lacks capability: GeneratedColumn.'
            && $refuse(static fn () => $SQLite->create('items', $promotedPlusSecondGen))
               === 'SQLite schema dialect lacks capability: GeneratedColumn.'
            && $refuse(static fn () => $SQLite->alter('tickets', static fn (Blueprint $Table) => $Table->add('seq', Types::BigInteger)->generate()))
               === 'SQLite schema dialect lacks capability: GeneratedColumn.'
            && $SQLite->create('items', $singleTablePKPlain)->SQL
               === 'CREATE TABLE "items" ("id" INTEGER NOT NULL, PRIMARY KEY ("id"))'
            && $SQLite->create('items', $singleTablePKGenerated)->SQL
               === 'CREATE TABLE "items" ("id" INTEGER PRIMARY KEY AUTOINCREMENT)'
            && $SQLite->create('items', $singleTablePKGeneratedCase)->SQL
               === 'CREATE TABLE "items" ("ID" INTEGER PRIMARY KEY AUTOINCREMENT)'
            && $SQLite->create('items', $singleTablePKGeneratedCaseReverse)->SQL
               === 'CREATE TABLE "items" ("id" INTEGER PRIMARY KEY AUTOINCREMENT)'
            && $SQLite->create('items', $singleNamedTablePKGenerated)->SQL
               === 'CREATE TABLE "items" ("id" INTEGER CONSTRAINT "items_pk" PRIMARY KEY AUTOINCREMENT)',
         description: 'SCH-5, T1 & C6: SQLite refuses non-primary/composite/table-unique/second generated columns, keeps non-generated table PK, and promotes single-column generated table PK (case-insensitive)'
      );

      // @ C1 & v1.5 compatibility: MySQL compiles generated columns without inspect(), keeping exact parent SQL
      yield assert(
         assertion: $MySQL->create('items', $compositeWithGeneratedIndexed)->SQL
               === 'CREATE TABLE `items` (`tenant_id` BIGINT NOT NULL, `id` BIGINT NOT NULL AUTO_INCREMENT, PRIMARY KEY (`tenant_id`, `id`), INDEX `items_id_index` (`id`))'
            && $MySQL->create('t', static fn (Blueprint $Table) => $Table->add('id', Types::Float)->generate()->constrain(Keys::Primary))->SQL
               === 'CREATE TABLE `t` (`id` DOUBLE NOT NULL AUTO_INCREMENT PRIMARY KEY)'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Table->add('id', Types::Integer)->generate()->constrain(Keys::Unique)->nullable = true;
            })->SQL === 'CREATE TABLE `t` (`id` INT AUTO_INCREMENT UNIQUE)'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Column = $Table->add('id', Types::Integer)->generate()->constrain(Keys::Unique);
               $Column->nullable = true;
               $Column->default = null;
            })->SQL === 'CREATE TABLE `t` (`id` INT AUTO_INCREMENT DEFAULT NULL UNIQUE)'
            && $MySQL->alter('t', static function (Blueprint $Table): void {
               $Column = $Table->add('id', Types::Integer)->generate()->constrain(Keys::Unique);
               $Column->nullable = true;
               $Column->default = null;
            })->SQL === 'ALTER TABLE `t` ADD COLUMN `id` INT AUTO_INCREMENT DEFAULT NULL UNIQUE'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Column = $Table->add('id', Types::BigInteger)->generate()->reference('parents');
               $Column->nullable = true;
               $Column->default = null;
            })->SQL === 'CREATE TABLE `t` (`id` BIGINT AUTO_INCREMENT DEFAULT NULL, CONSTRAINT `t_id_parents_fk` FOREIGN KEY (`id`) REFERENCES `parents` (`id`))'
            && $MySQL->alter('t', static function (Blueprint $Table): void {
               $Column = $Table->add('id', Types::BigInteger)->generate()->reference('parents');
               $Column->nullable = true;
               $Column->default = null;
            })->SQL === 'ALTER TABLE `t` ADD COLUMN `id` BIGINT AUTO_INCREMENT DEFAULT NULL, ADD CONSTRAINT `t_id_parents_fk` FOREIGN KEY (`id`) REFERENCES `parents` (`id`)'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Table->add('ID', Types::BigInteger)->generate();
               $Table->reference('id', 'parents');
            })->SQL === 'CREATE TABLE `t` (`ID` BIGINT NOT NULL AUTO_INCREMENT, CONSTRAINT `t_id_parents_fk` FOREIGN KEY (`id`) REFERENCES `parents` (`id`))'
            && $MySQL->alter('t', static function (Blueprint $Table): void {
               $Table->add('ID', Types::BigInteger)->generate();
               $Table->reference('id', 'parents');
            })->SQL === 'ALTER TABLE `t` ADD COLUMN `ID` BIGINT NOT NULL AUTO_INCREMENT, ADD CONSTRAINT `t_id_parents_fk` FOREIGN KEY (`id`) REFERENCES `parents` (`id`)'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Table->add('ID', Types::BigInteger)->generate();
               $Table->constrain(Keys::Primary, ['id']);
            })->SQL === 'CREATE TABLE `t` (`ID` BIGINT NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`))'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Table->add('ID', Types::BigInteger)->generate();
               $Table->index('id');
            })->SQL === 'CREATE TABLE `t` (`ID` BIGINT NOT NULL AUTO_INCREMENT, INDEX `t_id_index` (`id`))'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Table->add('id', Types::BigInteger)->generate();
               $Table->add('x', Types::BigInteger);
               $Table->reference(['id', 'x'], 'parents', ['a', 'b']);
            })->SQL === 'CREATE TABLE `t` (`id` BIGINT NOT NULL AUTO_INCREMENT, `x` BIGINT NOT NULL, CONSTRAINT `t_id_x_parents_fk` FOREIGN KEY (`id`, `x`) REFERENCES `parents` (`a`, `b`))'
            && $MySQL->create('t', static function (Blueprint $Table): void {
               $Table->add('id', Types::Integer)->generate()->constrain(Keys::Primary)->default = new Expression('(1)');
            })->SQL === 'CREATE TABLE `t` (`id` INT NOT NULL AUTO_INCREMENT DEFAULT (1) PRIMARY KEY)',
         description: 'C1 & v1.5 compatibility: MySQL compiles Float, nullable Unique, default=null nullable Unique/FK, case-differing key/index/FK, and Expression default with exact parent SQL'
      );

      yield assert(
         assertion: $PostgreSQL->create('items', $alwaysGenerated)->SQL
               === 'CREATE TABLE "items" ("id" BIGINT GENERATED ALWAYS AS IDENTITY NOT NULL PRIMARY KEY)'
            && $PostgreSQL->alter('items', static fn (Blueprint $Table) => $Table->add('seq', Types::BigInteger)->generate(always: true))->SQL
               === 'ALTER TABLE "items" ADD COLUMN "seq" BIGINT GENERATED ALWAYS AS IDENTITY NOT NULL'
            && str_contains((string) $refuse(static fn () => $PostgreSQL->alter('items', static fn (Blueprint $Table) => $Table->change('id', Types::BigInteger)->generate(always: true))), 'GENERATED ALWAYS')
            && $refuse(static fn () => $MySQL->create('items', $alwaysGenerated))
               === 'MySQL schema dialect lacks capability: GeneratedAlways.'
            && $refuse(static fn () => $MySQL->alter('items', static function (Blueprint $Table): void {
               $Change = $Table->change('id', Types::BigInteger)->generate(always: true);
               $Change->nullable = false;
            })) === 'MySQL schema dialect lacks capability: GeneratedAlways.'
            && $refuse(static fn () => $SQLite->create('items', $alwaysGenerated))
               === 'SQLite schema dialect lacks capability: GeneratedAlways.',
         description: 'GENERATED ALWAYS compiles on PostgreSQL create/add, refuses PostgreSQL change, and is refused by GeneratedAlways on MySQL and SQLite'
      );

      // # 8. SCH-21: qualified table index naming on PostgreSQL, MySQL and SQLite (including already-dotted & 3-segment table)
      yield assert(
         assertion: $PostgreSQL->index('audit.users', 'email', unique: true)->SQL
               === 'CREATE UNIQUE INDEX "audit_users_email_unique" ON "audit"."users" ("email")'
            && $MySQL->index('audit.users', 'email', unique: true)->SQL
               === 'CREATE UNIQUE INDEX `audit_users_email_unique` ON `audit`.`users` (`email`)'
            && $SQLite->index('audit.users', 'email', unique: true)->SQL
               === 'CREATE UNIQUE INDEX "audit"."audit_users_email_unique" ON "users" ("email")'
            && $SQLite->unindex('audit.users', 'audit_users_email_unique')->SQL
               === 'DROP INDEX IF EXISTS "audit"."audit_users_email_unique"'
            && $PostgreSQL->unindex('audit.users', 'other.custom_idx')->SQL
               === 'DROP INDEX IF EXISTS "other"."custom_idx"'
            && $PostgreSQL->unindex('cat.audit.users', 'custom_idx')->SQL
               === 'DROP INDEX IF EXISTS "cat"."audit"."custom_idx"',
         description: 'SCH-21: generated index names replace table dots, SQLite qualifies schema on index name, and qualify() preserves dotted names and multi-segment schemas'
      );

      // @ SCH-37: SQLite refuses cross-schema explicit index names on qualified tables and blueprints,
      //   accepts matching schema (case-insensitive), and preserves v1.5 standalone index('items', ..., name: 'aux.u')
      yield assert(
         assertion: $refuse(static fn () => $SQLite->create('aux.items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'main.u');
            })) === 'SQLite index cannot target a schema different from its table ("aux.items" -> "main.u").'
            && $refuse(static fn () => $SQLite->alter('aux.items', static fn (Blueprint $Table) => $Table->index('b', name: 'main.u')))
               === 'SQLite index cannot target a schema different from its table ("aux.items" -> "main.u").'
            && $refuse(static fn () => $SQLite->index('aux.items', 'b', unique: true, name: 'main.u'))
               === 'SQLite index cannot target a schema different from its table ("aux.items" -> "main.u").'
            && $refuse(static fn () => $SQLite->create('items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'aux.u');
            })) === 'SQLite index cannot target a schema different from its table ("items" -> "aux.u").'
            && $refuse(static fn () => $SQLite->alter('items', static fn (Blueprint $Table) => $Table->index('b', name: 'aux.u')))
               === 'SQLite index cannot target a schema different from its table ("items" -> "aux.u").'
            && $SQLite->create('aux.items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'AUX.u');
            })->Followers[0]->SQL === 'CREATE UNIQUE INDEX "AUX"."u" ON "items" ("b")'
            && $SQLite->create('AUX.items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'aux.u');
            })->Followers[0]->SQL === 'CREATE UNIQUE INDEX "aux"."u" ON "items" ("b")'
            && $SQLite->create('a.b.items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'a.b.u');
            })->Followers[0]->SQL === 'CREATE UNIQUE INDEX "a"."b"."u" ON "items" ("b")'
            && $refuse(static fn () => $SQLite->create('a.b.items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'a.c.u');
            })) === 'SQLite index cannot target a schema different from its table ("a.b.items" -> "a.c.u").'
            && $SQLite->create('items', static function (Blueprint $Table): void {
               $Table->add('b', Types::Integer);
               $Table->index('b', unique: true, name: 'MAIN.u');
            })->Followers[0]->SQL === 'CREATE UNIQUE INDEX "MAIN"."u" ON "items" ("b")'
            && $SQLite->index('aux.items', 'b', unique: true, name: 'AUX.u')->SQL
               === 'CREATE UNIQUE INDEX "AUX"."u" ON "items" ("b")'
            && $SQLite->index('items', 'b', unique: true, name: 'aux.u')->SQL
               === 'CREATE UNIQUE INDEX "aux"."u" ON "items" ("b")',
         description: 'SCH-37: SQLite refuses cross-schema index names in blueprints and qualified index(), accepts matching schema case-insensitively, and preserves v1.5 standalone index()'
      );

      // # 9. Types::SmallInteger and Types::Char (create & change)
      $newTypes = static function (Blueprint $Table): void {
         $Table->add('rank', Types::SmallInteger);
         $Table->add('country', Types::Char)->limit(2);
      };

      yield assert(
         assertion: $PostgreSQL->create('codes', $newTypes)->SQL
               === 'CREATE TABLE "codes" ("rank" SMALLINT NOT NULL, "country" CHAR(2) NOT NULL)'
            && $MySQL->create('codes', $newTypes)->SQL
               === 'CREATE TABLE `codes` (`rank` SMALLINT NOT NULL, `country` CHAR(2) NOT NULL)'
            && $SQLite->create('codes', $newTypes)->SQL
               === 'CREATE TABLE "codes" ("rank" INTEGER NOT NULL, "country" TEXT NOT NULL)',
         description: 'Types::SmallInteger and Types::Char compile across PostgreSQL, MySQL and SQLite'
      );

      // @ Types::Char & Types::SmallInteger in alter()->change()
      $smallAuto = $MySQL->alter('codes', static function (Blueprint $Table): void {
         $Change = $Table->change('rank', Types::SmallInteger)->generate();
         $Change->nullable = false;
      });
      $pgCharChange = $PostgreSQL->alter('codes', static function (Blueprint $Table): void {
         $Change = $Table->change('country', Types::Char)->limit(3);
         $Change->nullable = false;
      });
      $myCharChange = $MySQL->alter('codes', static function (Blueprint $Table): void {
         $Change = $Table->change('country', Types::Char)->limit(3);
         $Change->nullable = false;
      });
      $pgSmallChange = $PostgreSQL->alter('codes', static function (Blueprint $Table): void {
         $Table->change('rank', Types::SmallInteger);
      });

      yield assert(
         assertion: $smallAuto->SQL === 'ALTER TABLE `codes` MODIFY COLUMN `rank` SMALLINT NOT NULL AUTO_INCREMENT'
            && $pgCharChange->SQL === 'ALTER TABLE "codes" ALTER COLUMN "country" TYPE CHAR(3), ALTER COLUMN "country" SET NOT NULL'
            && $myCharChange->SQL === 'ALTER TABLE `codes` MODIFY COLUMN `country` CHAR(3) NOT NULL'
            && $pgSmallChange->SQL === 'ALTER TABLE "codes" ALTER COLUMN "rank" TYPE SMALLINT'
            && $refuse(static fn () => $PostgreSQL->alter('codes', static fn (Blueprint $Table) => $Table->change('country', Types::Char)))
               === 'Types::Char column "country" requires ->limit(length).'
            && $refuse(static fn () => $MySQL->alter('codes', static function (Blueprint $Table): void {
               $Change = $Table->change('country', Types::Char)->size(2);
               $Change->nullable = false;
            })) === 'Types::Char column "country" requires ->limit(length).',
         description: 'alter()->change() compiles Types::Char (requiring limit()) and Types::SmallInteger on PostgreSQL and MySQL'
      );

      // @ Types::Char requires explicit positive ->limit(length) uniformly across dialects
      foreach ([$PostgreSQL, $MySQL, $SQLite] as $Engine) {
         yield assert(
            assertion: $refuse(static fn () => $Engine->create('codes', static fn (Blueprint $Table) => $Table->add('country', Types::Char)))
                  === 'Types::Char column "country" requires ->limit(length).'
               && $refuse(static fn () => $Engine->create('codes', static fn (Blueprint $Table) => $Table->add('country', Types::Char)->limit(0)))
                  === 'Types::Char column "country" length (0) must be positive.'
               && $refuse(static fn () => $Engine->create('codes', static fn (Blueprint $Table) => $Table->add('country', Types::Char)->limit(-2)))
                  === 'Types::Char column "country" length (-2) must be positive.',
            description: 'Types::Char requires explicit positive ->limit(length) on every dialect'
         );
      }

      // @ Nullability-only change on Types::Char does not require limit() on PostgreSQL
      yield assert(
         assertion: $PostgreSQL->alter('codes', static function (Blueprint $Table): void {
            $Table->change('country', Types::Char)->nullable = true;
         })->SQL === 'ALTER TABLE "codes" ALTER COLUMN "country" DROP NOT NULL',
         description: 'PostgreSQL nullability-only change on Types::Char works without ->limit()'
      );

      // # 10. Subclass compatibility: custom Dialect with private helpers & index() override honored
      $CustomBase = new class (new QueryPostgreSQL) extends Dialect {
         public function create (Blueprint $Blueprint, bool $exists = false): Query
         {
            return new Query($this->reference());
         }
         public function alter (Blueprint $Blueprint): Query { return new Query(''); }
         public function drop (BackedEnum|Stringable|string $Table, bool $exists = true): Query { return new Query(''); }
         public function rename (BackedEnum|Stringable|string $From, BackedEnum|Stringable|string $To): Query { return new Query(''); }
         public function index (Index $Index): Query { return new Query(''); }
         public function unindex (BackedEnum|Stringable|string $Table, BackedEnum|Stringable|string $Name, bool $exists = true): Query { return new Query(''); }
         public function unconstrain (BackedEnum|Stringable|string $Table, BackedEnum|Stringable|string $Name, bool $exists = true): Query { return new Query(''); }
         private function verify (): void {}
         private function cover (): bool { return false; }
         private function reference (): string { return 'SELECT 1'; }
         private function qualify (): string { return ''; }
      };
      $CustomPG = new Schema(new class (new QueryPostgreSQL) extends SchemaPostgreSQL {
         public function index (Index $Index): Query
         {
            $Query = parent::index($Index);

            return new Query(
               str_replace('CREATE INDEX ', 'CREATE INDEX CONCURRENTLY ', $Query->SQL),
               ['p1'],
               Followers: [new Query("COMMENT ON INDEX \"{$Index->name}\" IS 'custom'")]
            );
         }
      });
      $CustomPGAlreadyIne = new Schema(new class (new QueryPostgreSQL) extends SchemaPostgreSQL {
         public function index (Index $Index): Query
         {
            $Query = parent::index($Index);
            $SQL = $Index->unique
               ? str_replace('CREATE UNIQUE INDEX ', 'CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS ', $Query->SQL)
               : str_replace('CREATE INDEX ', 'CREATE INDEX CONCURRENTLY IF NOT EXISTS ', $Query->SQL);

            return new Query($SQL, $Query->parameters);
         }
      });
      $CustomPGSpacing = new Schema(new class (new QueryPostgreSQL) extends SchemaPostgreSQL {
         public function index (Index $Index): Query
         {
            $Query = parent::index($Index);
            $SQL = match ($Index->name) {
               'items_a_index' => '  create  index "items_a_index" ON "items" ("a")',
               'items_b_index' => "CREATE\nINDEX \"items_b_index\" ON \"items\" (\"b\")",
               'items_c_unique' => "CREATE UNIQUE  INDEX  CONCURRENTLY  IF  NOT  EXISTS \"items_c_unique\" ON \"items\" (\"c\") WHERE note = 'CREATE INDEX foo'",
               'items_d_unique' => 'CREATE UNIQUE  INDEX  CONCURRENTLY  "items_d_unique" ON "items" ("d")',
               'items_e_index' => '/* hint */ CREATE INDEX "items_e_index" ON "items" ("e")',
               'items_f_index' => "-- note\nCREATE INDEX \"items_f_index\" ON \"items\" (\"f\")",
               'items_g_index' => 'CREATE INDEX /* c */ IF NOT EXISTS "items_g_index" ON "items" ("g")',
               'items_h_index' => 'CREATE INDEX /* outer /* inner */ */ IF NOT EXISTS "items_h_index" ON "items" ("h")',
               'items_i_index' => "CREATE INDEX\n-- c\nIF NOT EXISTS \"items_i_index\" ON \"items\" (\"i\")",
               'items_j_index' => 'CREATE INDEX/* c */"items_j_index" ON "items" ("j")',
               'items_k_index' => 'CREATE INDEX /* a/b * c */ "items_k_index" ON "items" ("k")',
               default => "-- crlf\r\nCREATE INDEX \"items_l_index\" ON \"items\" (\"l\")",
            };

            return new Query($SQL, $Query->parameters);
         }
      });
      $CustomSQLite = new Schema(new class (new QuerySQLite) extends SchemaSQLite {
         public function index (Index $Index): Query
         {
            $Query = parent::index($Index);

            return new Query(
               "{$Query->SQL} /* custom */",
               ['sq1'],
               Followers: [new Query('SELECT 1')]
            );
         }
      });
      $CustomPGReading = new Schema(new class (new QueryPostgreSQL) extends SchemaPostgreSQL {
         public function index (Index $Index): Query
         {
            $Query = parent::index($Index);

            return match ($Index->name) {
               'items_a_index' => new Query($Query->SQL, [], reading: true, raws: ['"col" = 1']),
               'items_b_index' => new Query($Query->SQL, [], reading: true, raws: ["nextval('seq')"]),
               default => new Query($Query->SQL, [], reading: true),
            };
         }
      });
      $CustomSQLiteReading = new Schema(new class (new QuerySQLite) extends SchemaSQLite {
         public function index (Index $Index): Query
         {
            $Query = parent::index($Index);

            return $Index->name === 'items_a_index'
               ? new Query($Query->SQL, [], reading: false)
               : new Query($Query->SQL, [], reading: true);
         }
      });
      $CustomPGCreate = $CustomPG->create('items', static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->index('a');
      }, exists: true);
      $CustomPGAlter = $CustomPG->alter('items', static function (Blueprint $Table): void {
         $Table->index('a');
         $Table->index('b');
      });
      $CustomPGIneCreate = $CustomPGAlreadyIne->create('items', static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a');
         $Table->index('b', unique: true);
      }, exists: true);
      $CustomPGSpacingCreate = $CustomPGSpacing->create('items', static function (Blueprint $Table): void {
         foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l'] as $col) {
            $Table->add($col, Types::Integer);
         }
         $Table->index('a');
         $Table->index('b');
         $Table->index('c', unique: true);
         $Table->index('d', unique: true);
         $Table->index('e');
         $Table->index('f');
         $Table->index('g');
         $Table->index('h');
         $Table->index('i');
         $Table->index('j');
         $Table->index('k');
         $Table->index('l');
      }, exists: true);
      $CustomPGReadingCreate = $CustomPGReading->create('items', static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->add('b', Types::Integer);
         $Table->index('a');
         $Table->index('b');
      }, exists: true);
      $CustomPGReadingAlter = $CustomPGReading->alter('items', static function (Blueprint $Table): void {
         $Table->index('b');
         $Table->index('c');
      });
      $CustomSQLiteReadingAlter = $CustomSQLiteReading->alter('items', static function (Blueprint $Table): void {
         $Table->index('a');
         $Table->index('b');
      });
      $CustomSQLiteCreate = $CustomSQLite->create('items', static function (Blueprint $Table): void {
         $Table->add('a', Types::Integer);
         $Table->index('a');
      }, exists: true);
      $CustomSQLiteAlter = $CustomSQLite->alter('items', static function (Blueprint $Table): void {
         $Table->index('a');
         $Table->index('b');
      });

      yield assert(
         assertion: $CustomBase->create(new Blueprint('t'))->SQL === 'SELECT 1'
            && $CustomPGCreate->Followers[0]->SQL === 'CREATE INDEX CONCURRENTLY IF NOT EXISTS "items_a_index" ON "items" ("a")'
            && $CustomPGCreate->Followers[0]->parameters === ['p1']
            && $CustomPGCreate->Followers[0]->reading === false
            && count($CustomPGCreate->Followers) === 2
            && $CustomPGCreate->Followers[1]->SQL === "COMMENT ON INDEX \"items_a_index\" IS 'custom'"
            && count($CustomPGAlter->split()) === 4
            && $CustomPGAlter->SQL === 'CREATE INDEX CONCURRENTLY "items_a_index" ON "items" ("a")'
            && $CustomPGAlter->parameters === ['p1']
            && $CustomPGAlter->reading === false
            && $CustomPGAlter->Followers[0]->SQL === "COMMENT ON INDEX \"items_a_index\" IS 'custom'"
            && $CustomPGAlter->Followers[1]->SQL === 'CREATE INDEX CONCURRENTLY "items_b_index" ON "items" ("b")'
            && $CustomPGIneCreate->Followers[0]->SQL === 'CREATE INDEX CONCURRENTLY IF NOT EXISTS "items_a_index" ON "items" ("a")'
            && $CustomPGIneCreate->Followers[1]->SQL === 'CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS "items_b_unique" ON "items" ("b")'
            && $CustomPGSpacingCreate->Followers[0]->SQL === '  create  index IF NOT EXISTS "items_a_index" ON "items" ("a")'
            && $CustomPGSpacingCreate->Followers[1]->SQL === "CREATE\nINDEX IF NOT EXISTS \"items_b_index\" ON \"items\" (\"b\")"
            && $CustomPGSpacingCreate->Followers[2]->SQL === "CREATE UNIQUE  INDEX  CONCURRENTLY  IF  NOT  EXISTS \"items_c_unique\" ON \"items\" (\"c\") WHERE note = 'CREATE INDEX foo'"
            && $CustomPGSpacingCreate->Followers[3]->SQL === 'CREATE UNIQUE  INDEX  CONCURRENTLY  IF NOT EXISTS "items_d_unique" ON "items" ("d")'
            && $CustomPGSpacingCreate->Followers[4]->SQL === '/* hint */ CREATE INDEX IF NOT EXISTS "items_e_index" ON "items" ("e")'
            && $CustomPGSpacingCreate->Followers[5]->SQL === "-- note\nCREATE INDEX IF NOT EXISTS \"items_f_index\" ON \"items\" (\"f\")"
            && $CustomPGSpacingCreate->Followers[6]->SQL === 'CREATE INDEX /* c */ IF NOT EXISTS "items_g_index" ON "items" ("g")'
            && $CustomPGSpacingCreate->Followers[7]->SQL === 'CREATE INDEX /* outer /* inner */ */ IF NOT EXISTS "items_h_index" ON "items" ("h")'
            && $CustomPGSpacingCreate->Followers[8]->SQL === "CREATE INDEX\n-- c\nIF NOT EXISTS \"items_i_index\" ON \"items\" (\"i\")"
            && $CustomPGSpacingCreate->Followers[9]->SQL === 'CREATE INDEX/* c */IF NOT EXISTS "items_j_index" ON "items" ("j")'
            && $CustomPGSpacingCreate->Followers[10]->SQL === 'CREATE INDEX /* a/b * c */ IF NOT EXISTS "items_k_index" ON "items" ("k")'
            && $CustomPGSpacingCreate->Followers[11]->SQL === "-- crlf\r\nCREATE INDEX IF NOT EXISTS \"items_l_index\" ON \"items\" (\"l\")"
            && $CustomPGReadingCreate->Followers[0]->reading === true
            && $CustomPGReadingCreate->Followers[1]->reading === false
            && $CustomPGReadingAlter->reading === false
            && $CustomSQLiteReadingAlter->reading === false
            && $CustomSQLiteCreate->Followers[0]->SQL === 'CREATE INDEX IF NOT EXISTS "items_a_index" ON "items" ("a") /* custom */'
            && count($CustomSQLiteCreate->Followers) === 2
            && $CustomSQLiteCreate->Followers[1]->SQL === 'SELECT 1'
            && count($CustomSQLiteAlter->split()) === 4
            && $CustomSQLiteAlter->SQL === 'CREATE INDEX "items_a_index" ON "items" ("a") /* custom */'
            && $CustomSQLiteAlter->parameters === ['sq1']
            && $CustomSQLiteAlter->reading === false
            && $CustomSQLiteAlter->Followers[0]->SQL === 'SELECT 1'
            && $CustomSQLiteAlter->Followers[1]->SQL === 'CREATE INDEX "items_b_index" ON "items" ("b") /* custom */',
         description: 'S2/C7/T6/SCH-38/SCH-39/I-44: Custom Dialect subclasses load cleanly; index() overrides handle comments, whitespace, WHERE literals, CONCURRENTLY IF NOT EXISTS, followers, parameters and reading'
      );
   }
);
