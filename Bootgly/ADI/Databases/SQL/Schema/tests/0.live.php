<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Tests\Live;


use const BOOTGLY_STORAGE_DIR;
use function assert;
use function bin2hex;
use function count;
use function file_exists;
use function file_put_contents;
use function glob;
use function in_array;
use function is_dir;
use function mkdir;
use function random_bytes;
use function rmdir;
use function unlink;
use Closure;
use Generator;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\References;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Runner;


/**
 * Shared live scenario proving every 8a Blueprint form migrates up and down on
 * PostgreSQL, MySQL and SQLite — or is refused by capability.
 *
 * @param SQL $Database
 * @param string $driver 'pgsql'|'mysql'|'sqlite'
 * @param array<int,Capabilities> $Lacks
 */
return static function (SQL $Database, string $driver, array $Lacks): Generator {
   $can = static fn (Capabilities $Capability): bool => in_array($Capability, $Lacks, true) === false;
   $Schema = $Database->structure();
   $suffix = bin2hex(random_bytes(4));
   $dir = BOOTGLY_STORAGE_DIR . "tests/schema-v160-8a-{$driver}-{$suffix}/";
   $migrations = "{$dir}migrations/";
   $lock = "{$dir}migrations.lock";
   $history = "_bootgly_mig_8a_{$suffix}";

   $tenants = "v160_8a_tenants_{$suffix}";
   $members = "v160_8a_members_{$suffix}";
   $orders = "v160_8a_orders_{$suffix}";
   $parents = "v160_8a_parents_{$suffix}";
   $children = "v160_8a_children_{$suffix}";
   $tickets = "v160_8a_tickets_{$suffix}";
   $always = "v160_8a_always_{$suffix}";
   $idempotent = "v160_8a_idem_{$suffix}";
   $refusedTable = "v160_8a_refused_{$suffix}";
   $v15Drop = "v160_8a_v15d_{$suffix}";
   $v15Replace = "v160_8a_v15r_{$suffix}";
   $singleGen = "v160_8a_sgen_{$suffix}";
   $myPrimary = "v160_8a_mypk_{$suffix}";
   $mySharedFk = "v160_8a_myfk_{$suffix}";

   $run = static function (string|Query $query) use ($Database): array {
      $Operation = $Database->await($Database->query($query));

      return $Operation->Result->rows ?? [];
   };
   $fails = static function (string $SQL) use ($Database): bool {
      try {
         $Operation = $Database->await($Database->query($SQL));

         return $Operation->error !== null;
      }
      catch (RuntimeException) {
         return true;
      }
   };
   $refuses = static function (Closure $Call): bool {
      try {
         $Call();
      }
      catch (InvalidArgumentException) {
         return true;
      }

      return false;
   };
   $indexExists = static function (string $table, string $index) use ($driver, $run): bool {
      if ($driver === 'pgsql') {
         $rows = $run("SELECT indexname FROM pg_indexes WHERE tablename = '{$table}' AND indexname = '{$index}'");

         return count($rows) === 1;
      }

      if ($driver === 'mysql') {
         $rows = $run("SELECT INDEX_NAME FROM information_schema.statistics WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND INDEX_NAME = '{$index}'");

         return count($rows) >= 1;
      }

      $rows = $run("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = '{$table}' AND name = '{$index}'");

      return count($rows) === 1;
   };

   mkdir($migrations, 0775, true);

   try {
      if ($driver === 'sqlite') {
         $run('PRAGMA foreign_keys = ON');
      }

      // # Migration 1: composite PK, composite UNIQUE, composite FK, named CHECK,
      //   inline indexes (partial where supported), Types::SmallInteger & Types::Char,
      //   SCH-24 (inline + table-level under custom name, plus standalone named inline FK)
      $partialLine = $can(Capabilities::PartialIndex)
         ? "\$Table->index(['tenant_id', 'slug'], unique: true, where: 'deleted_at IS NULL');"
         : "\$Table->index(['tenant_id', 'slug'], unique: true);";

      file_put_contents("{$migrations}20261224000001_create_core.php", <<<PHP
<?php

use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\References;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;

return new Migration(
   Up: fn (Migrating \$Schema) => [
      \$Schema->create('{$tenants}', function (Blueprint \$Table): void {
         \$Table->add('tenant_id', Types::BigInteger);
         \$Table->add('id', Types::BigInteger);
         \$Table->add('country', Types::Char)->limit(2);
         \$Table->add('tier', Types::SmallInteger)->default = 1;
         \$Table->constrain(Keys::Primary, ['tenant_id', 'id']);
      }),
      \$Schema->create('{$members}', function (Blueprint \$Table): void {
         \$Table->add('tenant_id', Types::BigInteger);
         \$Table->add('id', Types::BigInteger);
         \$Table->add('email', Types::String)->limit(190);
         \$Table->add('slug', Types::String)->limit(80);
         \$Table->add('deleted_at', Types::Timestamp)->nullable = true;
         \$Table->constrain(Keys::Primary, ['tenant_id', 'id']);
         \$Table->constrain(Keys::Unique, ['tenant_id', 'email'], name: '{$members}_email_uq');
         {$partialLine}
      }),
      \$Schema->create('{$orders}', function (Blueprint \$Table): void {
         \$Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
         \$Table->add('tenant_id', Types::BigInteger);
         \$Table->add('member_id', Types::BigInteger);
         \$Table->add('amount', Types::Integer);
         \$Table->check('amount > 0', name: '{$orders}_amount_ck');
         \$Table->reference(['tenant_id', 'member_id'], '{$members}', ['tenant_id', 'id'])
            ->delete(References::Cascade);
         \$Table->index(['tenant_id', 'member_id']);
      }),
      \$Schema->create('{$parents}', function (Blueprint \$Table): void {
         \$Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
      }),
      \$Schema->create('{$children}', function (Blueprint \$Table): void {
         \$Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
         \$Table->add('parent_id', Types::BigInteger)->reference('{$parents}');
         \$Table->reference('parent_id', '{$parents}', name: '{$children}_custom_fk')->delete(References::Cascade);
         \$Table->add('inline_parent_id', Types::BigInteger)
            ->reference('{$parents}', 'id', '{$children}_inline_fk')
            ->nullable = true;
      }),
   ],
   Down: fn (Migrating \$Schema) => [
      \$Schema->drop('{$children}'),
      \$Schema->drop('{$parents}'),
      \$Schema->drop('{$orders}'),
      \$Schema->drop('{$members}'),
      \$Schema->drop('{$tenants}'),
   ]
);
PHP);

      $Runner = new Runner($Database, $migrations, $lock, table: $history);
      $applied = $Runner->up();

      yield assert(
         assertion: $applied === ['20261224000001_create_core'],
         description: "{$driver}: Migration 1 applies composite keys, composite FK, named CHECK, inline indexes, SmallInteger and Char"
      );

      // @ Verify SmallInteger and Char round-trip
      $run("INSERT INTO {$tenants} (tenant_id, id, country, tier) VALUES (1, 10, 'BR', 3)");
      $rows = $run("SELECT country, tier FROM {$tenants} WHERE tenant_id = 1 AND id = 10");

      yield assert(
         assertion: count($rows) === 1
            && ($rows[0]['country'] ?? null) === 'BR'
            && (int) ($rows[0]['tier'] ?? 0) === 3,
         description: "{$driver}: Types::Char and Types::SmallInteger store and read back values cleanly"
      );

      // @ Verify composite PK and composite UNIQUE enforce uniqueness
      $run("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (1, 1, 'ada@example.test', 'ada', NULL)");
      $run("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (2, 1, 'ada@example.test', 'ada', NULL)");
      $dupPK = $fails("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (1, 1, 'other@example.test', 'other', NULL)");
      $dupUnique = $fails("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (1, 2, 'ada@example.test', 'ada2', NULL)");

      yield assert(
         assertion: $dupPK && $dupUnique,
         description: "{$driver}: composite PRIMARY KEY and composite UNIQUE allow cross-tenant reuse and reject duplicates within a tenant"
      );

      // @ Verify partial unique index (PG/SQLite) or unique index (MySQL) created inline in create()
      $dupActiveSlug = $fails("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (1, 3, 'third@example.test', 'ada', NULL)");

      if ($can(Capabilities::PartialIndex)) {
         $run("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (1, 4, 'del1@example.test', 'ada', '2026-01-01 00:00:00')");
         $run("INSERT INTO {$members} (tenant_id, id, email, slug, deleted_at) VALUES (1, 5, 'del2@example.test', 'ada', '2026-01-02 00:00:00')");
         $deletedRows = $run("SELECT id FROM {$members} WHERE tenant_id = 1 AND slug = 'ada' AND deleted_at IS NOT NULL");

         yield assert(
            assertion: $dupActiveSlug && count($deletedRows) === 2,
            description: "{$driver}: inline partial unique index enforces active uniqueness while allowing soft-deleted duplicates"
         );
      }
      else {
         yield assert(
            assertion: $dupActiveSlug
               && $refuses(static fn () => $Schema->index($members, 'slug', unique: true, where: 'deleted_at IS NULL')),
            description: "{$driver}: inline unique index enforces uniqueness and partial index where: is refused by capability"
         );
      }

      // @ Verify composite foreign key & named CHECK constraint
      $orphan = $fails("INSERT INTO {$orders} (id, tenant_id, member_id, amount) VALUES (1, 1, 999, 50)");
      $badCheck = $fails("INSERT INTO {$orders} (id, tenant_id, member_id, amount) VALUES (1, 1, 1, 0)");
      $run("INSERT INTO {$orders} (id, tenant_id, member_id, amount) VALUES (1, 1, 1, 50)");

      yield assert(
         assertion: $orphan && $badCheck,
         description: "{$driver}: composite foreign key rejects orphans and named CHECK rejects amount <= 0"
      );

      // @ Verify SCH-24 live: unnamed inline + custom-named table-level reference compiles ONE key whose
      //   ON DELETE CASCADE rules, and standalone named inline FK enforces before drop
      $run("INSERT INTO {$parents} (id) VALUES (1)");
      $inlineOrphan = $fails("INSERT INTO {$children} (id, parent_id, inline_parent_id) VALUES (11, 1, 999)");
      $run("INSERT INTO {$children} (id, parent_id, inline_parent_id) VALUES (10, 1, NULL)");
      $run("DELETE FROM {$parents} WHERE id = 1");
      $leftChildren = $run("SELECT id FROM {$children}");

      yield assert(
         assertion: $inlineOrphan && $leftChildren === [],
         description: "{$driver}: SCH-24 unnamed inline + custom-named table reference cascades DELETE and named inline FK enforces"
      );

      // # Migration 2: replace named CHECK in ONE alter() statement ($Table->unconstrain + $Table->check),
      //   add an index in alter(), and drop the named inline FK via Schema::unconstrain()
      if ($can(Capabilities::DropConstraint) && $can(Capabilities::AddConstraint)) {
         file_put_contents("{$migrations}20261224000002_widen_check.php", <<<PHP
<?php

use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;

return new Migration(
   Up: fn (Migrating \$Schema) => [
      \$Schema->alter('{$orders}', function (Blueprint \$Table): void {
         \$Table->unconstrain('{$orders}_amount_ck');
         \$Table->check('amount >= 0', name: '{$orders}_amount_ck');
         \$Table->index('amount', name: '{$orders}_amount_idx');
      }),
      \$Schema->unconstrain('{$children}', '{$children}_inline_fk'),
   ],
   Down: fn (Migrating \$Schema) => [
      \$Schema->unindex('{$orders}', '{$orders}_amount_idx'),
      \$Schema->alter('{$orders}', function (Blueprint \$Table): void {
         \$Table->unconstrain('{$orders}_amount_ck');
         \$Table->check('amount > 0', name: '{$orders}_amount_ck');
      }),
      \$Schema->alter('{$children}', function (Blueprint \$Table): void {
         \$Table->reference('inline_parent_id', '{$parents}', 'id', '{$children}_inline_fk');
      }),
   ]
);
PHP);

         $applied2 = $Runner->up();
         $run("INSERT INTO {$orders} (id, tenant_id, member_id, amount) VALUES (2, 1, 1, 0)");
         $negativeRejected = $fails("INSERT INTO {$orders} (id, tenant_id, member_id, amount) VALUES (3, 1, 1, -1)");
         $run("INSERT INTO {$parents} (id) VALUES (2)");
         $run("INSERT INTO {$children} (id, parent_id, inline_parent_id) VALUES (20, 2, 999)");
         $alterIdxPresent = $indexExists($orders, "{$orders}_amount_idx");

         yield assert(
            assertion: $applied2 === ['20261224000002_widen_check']
               && $negativeRejected
               && $alterIdxPresent,
            description: "{$driver}: second migration drops and widens named CHECK in one alter(), creates alter index in catalog, and drops named inline FK"
         );

         // ! Clean up rows violating tighter check/FK, then verify down(1) really restores them
         $run("DELETE FROM {$orders} WHERE id = 2");
         $run("DELETE FROM {$children} WHERE id = 20");
         $reverted2 = $Runner->down(1);
         $zeroRejectedAgain = $fails("INSERT INTO {$orders} (id, tenant_id, member_id, amount) VALUES (4, 1, 1, 0)");
         $inlineOrphanAgain = $fails("INSERT INTO {$children} (id, parent_id, inline_parent_id) VALUES (21, 2, 999)");
         $alterIdxGone = $indexExists($orders, "{$orders}_amount_idx") === false;

         yield assert(
            assertion: $reverted2 === ['20261224000002_widen_check']
               && $zeroRejectedAgain
               && $inlineOrphanAgain
               && $alterIdxGone,
            description: "{$driver}: down(1) restores tighter CHECK in one alter(), drops alter index and restores inline FK"
         );

         // ! Re-apply Migration 2 so final down(2) proves full stack rollback too
         $Runner->up();
      }
      else {
         file_put_contents("{$migrations}20261224000002_alter_index.php", <<<PHP
<?php

use Bootgly\ADI\Databases\SQL\Schema\Blueprint;
use Bootgly\ADI\Databases\SQL\Schema\Migrating;
use Bootgly\ADI\Databases\SQL\Schema\Migration;

return new Migration(
   Up: fn (Migrating \$Schema) => \$Schema->alter('{$orders}', function (Blueprint \$Table): void {
      \$Table->index('amount', name: '{$orders}_amount_idx', where: 'amount > 0');
   }),
   Down: fn (Migrating \$Schema) => \$Schema->unindex('{$orders}', '{$orders}_amount_idx')
);
PHP);

         $applied2 = $Runner->up();
         $alterIdxPresent = $indexExists($orders, "{$orders}_amount_idx");
         $reverted2 = $Runner->down(1);
         $alterIdxGone = $indexExists($orders, "{$orders}_amount_idx") === false;
         $Runner->up();

         yield assert(
            assertion: $applied2 === ['20261224000002_alter_index']
               && $alterIdxPresent
               && $reverted2 === ['20261224000002_alter_index']
               && $alterIdxGone
               && $refuses(static fn () => $Schema->unconstrain($orders, "{$orders}_amount_ck"))
               && $refuses(static fn () => $Schema->alter($orders, static fn (Blueprint $Table) => $Table->unconstrain("{$orders}_amount_ck")))
               && $refuses(static fn () => $Schema->alter($orders, static fn (Blueprint $Table) => $Table->check('amount >= 0', name: "{$orders}_amount_ck"))),
            description: "{$driver}: alter() index-only creates and drops index in catalog while DropConstraint and AddConstraint are refused"
         );
      }

      // # Verify composite FK cascade on member delete
      $run("DELETE FROM {$members} WHERE tenant_id = 1 AND id = 1");
      $remainingOrders = $run("SELECT id FROM {$orders} WHERE tenant_id = 1 AND member_id = 1");

      yield assert(
         assertion: $remainingOrders === [],
         description: "{$driver}: deleting composite parent cascades to child rows"
      );

      // # PostgreSQL v1.5 migration history replay: unnamed inline FK keeps <table>_<col>_fkey name
      if ($driver === 'pgsql') {
         $run($Schema->create($v15Drop, static function (Blueprint $Table) use ($parents): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('parent_id', Types::BigInteger)->reference($parents);
         }));
         $run($Schema->unconstrain($v15Drop, "{$v15Drop}_parent_id_fkey"));
         // ! Orphan insert now succeeds because _fkey was really dropped
         $run("INSERT INTO {$v15Drop} (id, parent_id) VALUES (1, 99999)");

         $run($Schema->create($v15Replace, static function (Blueprint $Table) use ($parents): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('parent_id', Types::BigInteger)->reference($parents);
         }));
         $run($Schema->unconstrain($v15Replace, "{$v15Replace}_parent_id_fkey"));
         $run($Schema->alter($v15Replace, static function (Blueprint $Table) use ($parents): void {
            $Table->reference('parent_id', $parents)->delete(References::Cascade);
         }));
         $run("INSERT INTO {$parents} (id) VALUES (77)");
         $run("INSERT INTO {$v15Replace} (id, parent_id) VALUES (1, 77)");
         $run("DELETE FROM {$parents} WHERE id = 77");
         $v15Left = $run("SELECT id FROM {$v15Replace}");

         yield assert(
            assertion: $v15Left === [],
            description: 'pgsql: v1.5 inline FK histories dropping _fkey and replacing with table-level CASCADE replay cleanly'
         );

         $run($Schema->drop($v15Drop));
         $run($Schema->drop($v15Replace));
      }

      // # MySQL live: $Table->unconstrain('PRIMARY') + Schema::unconstrain() when FK shares name with UNIQUE index
      if ($driver === 'mysql') {
         $run($Schema->create($myPrimary, static function (Blueprint $Table): void {
            $Table->add('a', Types::Integer);
            $Table->add('b', Types::Integer);
            $Table->constrain(Keys::Primary, ['a', 'b']);
         }));
         $run($Schema->alter($myPrimary, static fn (Blueprint $Table) => $Table->unconstrain('PRIMARY')));
         $run("INSERT INTO {$myPrimary} (a, b) VALUES (1, 1), (1, 1)");
         $dupAfterDropPk = $run("SELECT a FROM {$myPrimary}");

         $run($Schema->create($mySharedFk, static function (Blueprint $Table) use ($parents): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('parent_id', Types::BigInteger)->constrain(Keys::Unique);
            $Table->reference('parent_id', $parents, name: 'parent_id');
         }));
         $run($Schema->unconstrain($mySharedFk, 'parent_id'));
         $run("INSERT INTO {$mySharedFk} (id, parent_id) VALUES (1, 88888)");

         // @ C1 v1.5 compatibility live: nullable AUTO_INCREMENT with default = null (UNIQUE & FK) and case-differing generated column FK
         $myV15Null = "v160_8a_my_null_{$suffix}";
         $myV15Case = "v160_8a_my_case_{$suffix}";
         $run("INSERT INTO {$parents} (id) VALUES (1), (2) ON DUPLICATE KEY UPDATE id = id");
         try {
            $run($Schema->create($myV15Null, static function (Blueprint $Table): void {
               $Column = $Table->add('id', Types::Integer)->generate()->constrain(Keys::Unique);
               $Column->nullable = true;
               $Column->default = null;
               $Table->add('label', Types::Integer);
            }));
            $run("INSERT INTO {$myV15Null} (label) VALUES (7), (8)");
            $myNullRows = $run("SELECT id, label FROM {$myV15Null} ORDER BY id ASC");

            $run($Schema->create($myV15Case, static function (Blueprint $Table) use ($parents): void {
               $Table->add('ID', Types::BigInteger)->generate();
               $Table->add('label', Types::Integer);
               $Table->reference('id', $parents);
            }));
            $run("INSERT INTO {$myV15Case} (label) VALUES (7), (8)");
            $myCaseRows = $run("SELECT ID, label FROM {$myV15Case} ORDER BY ID ASC");

            yield assert(
               assertion: count($dupAfterDropPk) === 2
                  && count($myNullRows) === 2
                  && (int) ($myNullRows[0]['id'] ?? 0) === 1
                  && (int) ($myNullRows[1]['id'] ?? 0) === 2
                  && count($myCaseRows) === 2
                  && (int) ($myCaseRows[0]['ID'] ?? 0) === 1
                  && (int) ($myCaseRows[1]['ID'] ?? 0) === 2,
               description: 'mysql: $Table->unconstrain(\'PRIMARY\'), Schema::unconstrain() without 3939, and v1.5 generated default=null/case-FK forms all work live'
            );
         }
         finally {
            foreach ([$myV15Null, $myV15Case] as $t) {
               try {
                  $run($Schema->drop($t));
               }
               catch (RuntimeException) {
                  // @ Ignore cleanup errors.
               }
            }
         }

         $run($Schema->drop($mySharedFk));
         $run($Schema->drop($myPrimary));
      }

      // # SQLite live: single-column table-level PRIMARY KEY over generated column auto-numbers (case-insensitive)
      //   and schema-normalized cover() folds main.parents into one CASCADE key
      if ($driver === 'sqlite') {
         $run($Schema->create($singleGen, static function (Blueprint $Table): void {
            $Table->add('ID', Types::BigInteger)->generate();
            $Table->add('label', Types::String)->limit(40);
            $Table->constrain(Keys::Primary, 'id');
         }));
         $run("INSERT INTO {$singleGen} (label) VALUES ('a'), ('b')");
         $genRows = $run("SELECT ID FROM {$singleGen} ORDER BY ID ASC");

         $sqNormCover = "v160_8a_sqcov_{$suffix}";
         try {
            $run($Schema->create($sqNormCover, static function (Blueprint $Table) use ($parents, $sqNormCover): void {
               $Table->add('id', Types::Integer)->constrain(Keys::Primary);
               $Table->add('parent_id', Types::BigInteger)->reference("main.{$parents}");
               $Table->reference('parent_id', $parents, name: "{$sqNormCover}_fk")->delete(References::Cascade);
            }));
            $fkList = $run("PRAGMA foreign_key_list('{$sqNormCover}')");
         }
         finally {
            $run($Schema->drop($sqNormCover));
         }

         yield assert(
            assertion: count($genRows) === 2
               && (int) ($genRows[0]['ID'] ?? 0) === 1
               && (int) ($genRows[1]['ID'] ?? 0) === 2
               && count($fkList) === 1
               && ($fkList[0]['on_delete'] ?? null) === 'CASCADE',
            description: 'sqlite: case-insensitive table PK over generated column auto-numbers rows and schema-normalized cover() emits one CASCADE foreign key'
         );
      }

      // # SCH-5 live: non-primary generated column (PG/MySQL generate values; SQLite refuses)
      $seqShape = static function (Blueprint $Table): void {
         $Table->add('uid', Types::String)->limit(36)->constrain(Keys::Primary);
         $Table->add('seq', Types::BigInteger)->generate()->constrain(Keys::Unique);
      };

      if ($can(Capabilities::GeneratedColumn)) {
         foreach ($Schema->create($tickets, $seqShape)->split() as $Statement) {
            $run($Statement);
         }

         $run("INSERT INTO {$tickets} (uid) VALUES ('u-1')");
         $run("INSERT INTO {$tickets} (uid) VALUES ('u-2')");
         $ticketRows = $run("SELECT uid, seq FROM {$tickets} ORDER BY seq ASC");

         yield assert(
            assertion: count($ticketRows) === 2
               && (int) ($ticketRows[0]['seq'] ?? 0) === 1
               && (int) ($ticketRows[1]['seq'] ?? 0) === 2,
            description: "{$driver}: SCH-5 non-primary generated column auto-generates sequence values"
         );
      }
      else {
         yield assert(
            assertion: $refuses(static fn () => $Schema->create($tickets, $seqShape)),
            description: "{$driver}: SCH-5 non-primary generated column is refused by GeneratedColumn"
         );
      }

      // # GENERATED ALWAYS live (PG enforces, MySQL/SQLite refuse)
      $alwaysShape = static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->generate(always: true)->constrain(Keys::Primary);
         $Table->add('label', Types::String)->limit(40);
      };

      if ($can(Capabilities::GeneratedAlways)) {
         foreach ($Schema->create($always, $alwaysShape)->split() as $Statement) {
            $run($Statement);
         }

         $run("INSERT INTO {$always} (label) VALUES ('auto')");
         $explicitRejected = $fails("INSERT INTO {$always} (id, label) VALUES (99, 'explicit')");
         $alwaysRows = $run("SELECT id, label FROM {$always}");

         yield assert(
            assertion: $explicitRejected
               && count($alwaysRows) === 1
               && (int) ($alwaysRows[0]['id'] ?? 0) === 1,
            description: "{$driver}: GENERATED ALWAYS generates ids automatically and rejects explicit key inserts"
         );
      }
      else {
         yield assert(
            assertion: $refuses(static fn () => $Schema->create($always, $alwaysShape)),
            description: "{$driver}: GENERATED ALWAYS is refused by GeneratedAlways"
         );
      }

      // # Idempotent create(..., exists: true) with inline unique index runs twice cleanly and enforces
      $idemQuery = $Schema->create($idempotent, static function (Blueprint $Table): void {
         $Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
         $Table->add('code', Types::String)->limit(40);
         $Table->index('code', unique: true);
      }, exists: true);

      foreach ($idemQuery->split() as $Statement) {
         $run($Statement);
      }
      foreach ($idemQuery->split() as $Statement) {
         $run($Statement);
      }
      $run("INSERT INTO {$idempotent} (id, code) VALUES (1, 'ok')");
      $dupIdemCode = $fails("INSERT INTO {$idempotent} (id, code) VALUES (2, 'ok')");

      yield assert(
         assertion: $dupIdemCode && $indexExists($idempotent, "{$idempotent}_code_unique"),
         description: "{$driver}: create(..., exists: true) with inline unique index is idempotent and enforces uniqueness"
      );

      // # Multi-statement Query is refused by query() without creating the table
      if ($driver !== 'mysql') {
         $Multi = $Schema->create($refusedTable, static function (Blueprint $Table): void {
            $Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
            $Table->add('code', Types::String)->limit(40);
            $Table->index('code');
         });
         $queryRefused = $refuses(static fn () => $Database->query($Multi));
         $tableAbsent = $fails("SELECT id FROM {$refusedTable}");

         yield assert(
            assertion: $queryRefused && $tableAbsent
               && $refuses(static fn () => $Schema->create($refusedTable, static function (Blueprint $Table): void {
                  $Table->add('a', Types::Integer);
                  $Table->add('b', Types::Integer);
                  $Table->index('a', unique: true, where: 'b = 1');
                  $Table->index('a', unique: true, where: 'b = 2');
               }, exists: true)),
            description: "{$driver}: Database::query() refuses a create() with followers and create(exists: true) refuses duplicate index names"
         );
      }

      // # SCH-36 live (PostgreSQL): redundant inline UNIQUE and table UNIQUE before named PRIMARY KEY match PG 16
      if ($driver === 'pgsql') {
         $pgRedundant = "v160_8a_red_{$suffix}";
         $pgPkWins = "v160_8a_pkw_{$suffix}";
         try {
            $RedQuery = $Schema->create($pgRedundant, static function (Blueprint $Table) use ($pgRedundant): void {
               $Table->add('id', Types::Integer)->constrain(Keys::Primary)->constrain(Keys::Unique);
               $Table->add('code', Types::String)->limit(40);
               $Table->index('code', unique: true, name: "{$pgRedundant}_id_key");
            }, exists: true);
            foreach ($RedQuery->split() as $Statement) {
               $run($Statement);
            }
            $run("INSERT INTO {$pgRedundant} (id, code) VALUES (1, 'ok')");
            $redDup = $fails("INSERT INTO {$pgRedundant} (id, code) VALUES (2, 'ok')");

            // @ Table UNIQUE before named PRIMARY KEY: PG 16 gives PRIMARY KEY precedence,
            //   so colliding with the PK name is refused while the dropped UNIQUE name is free
            $pkNameRefused = $refuses(static fn () => $Schema->create($pgPkWins, static function (Blueprint $Table) use ($pgPkWins): void {
               $Table->add('id', Types::Integer);
               $Table->add('code', Types::String)->limit(40);
               $Table->constrain(Keys::Unique, ['id']);
               $Table->constrain(Keys::Primary, ['id'], name: "{$pgPkWins}_pk");
               $Table->index('code', unique: true, name: "{$pgPkWins}_pk");
            }, exists: true));

            $PkWinsQuery = $Schema->create($pgPkWins, static function (Blueprint $Table) use ($pgPkWins): void {
               $Table->add('id', Types::Integer);
               $Table->add('code', Types::String)->limit(40);
               $Table->constrain(Keys::Unique, ['id']);
               $Table->constrain(Keys::Primary, ['id'], name: "{$pgPkWins}_pk");
               $Table->index('code', unique: true, name: "{$pgPkWins}_id_unique");
            }, exists: true);
            foreach ($PkWinsQuery->split() as $Statement) {
               $run($Statement);
            }
            $run("INSERT INTO {$pgPkWins} (id, code) VALUES (1, 'ok')");
            $pkWinsDup = $fails("INSERT INTO {$pgPkWins} (id, code) VALUES (2, 'ok')");

            yield assert(
               assertion: $redDup
                  && $indexExists($pgRedundant, "{$pgRedundant}_id_key")
                  && $pkNameRefused
                  && $pkWinsDup
                  && $indexExists($pgPkWins, "{$pgPkWins}_pk")
                  && $indexExists($pgPkWins, "{$pgPkWins}_id_unique"),
               description: 'pgsql: SCH-36 redundant inline UNIQUE and table UNIQUE before named PRIMARY KEY match PG 16 naming and enforce live'
            );
         }
         finally {
            foreach ([$pgPkWins, $pgRedundant] as $table) {
               try {
                  $run($Schema->drop($table));
               }
               catch (RuntimeException) {
                  // @ Ignore cleanup errors.
               }
            }
         }
      }

      // # SCH-21 & SCH-33 live: qualified table index + unindex verified behaviorally (dup rejected before, accepted after)
      if ($driver === 'pgsql') {
         $pgSchema = "v160_8a_ns_{$suffix}";
         $run("CREATE SCHEMA {$pgSchema}");
         try {
            $Qualified = $Schema->create("{$pgSchema}.items", static function (Blueprint $Table): void {
               $Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
               $Table->add('email', Types::String)->limit(120);
               $Table->index('email', unique: true);
            });
            foreach ($Qualified->split() as $Statement) {
               $run($Statement);
            }
            $run("INSERT INTO {$pgSchema}.items (id, email) VALUES (1, 'a@b.test')");
            $dupBefore = $fails("INSERT INTO {$pgSchema}.items (id, email) VALUES (2, 'a@b.test')");
            $run($Schema->unindex("{$pgSchema}.items", "{$pgSchema}_items_email_unique"));
            $run("INSERT INTO {$pgSchema}.items (id, email) VALUES (2, 'a@b.test')");
            $afterCount = count($run("SELECT id FROM {$pgSchema}.items"));

            yield assert(
               assertion: $dupBefore && $afterCount === 2,
               description: 'pgsql: SCH-21 index and unindex on a schema-qualified table enforce then release uniqueness'
            );
         }
         finally {
            $run("DROP SCHEMA IF EXISTS {$pgSchema} CASCADE");
         }
      }
      else if ($driver === 'sqlite') {
         $aux = "aux_{$suffix}";
         $run("ATTACH DATABASE ':memory:' AS {$aux}");
         $Qualified = $Schema->create("{$aux}.items", static function (Blueprint $Table): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('email', Types::String)->limit(120);
            $Table->index('email', unique: true);
         });
         foreach ($Qualified->split() as $Statement) {
            $run($Statement);
         }
         $run("INSERT INTO {$aux}.items (id, email) VALUES (1, 'a@b.test')");
         $dupBefore = $fails("INSERT INTO {$aux}.items (id, email) VALUES (2, 'a@b.test')");
         $run($Schema->unindex("{$aux}.items", "{$aux}_items_email_unique"));
         $run("INSERT INTO {$aux}.items (id, email) VALUES (2, 'a@b.test')");
         $afterCount = count($run("SELECT id FROM {$aux}.items"));

         // @ SCH-33 live: inline and table-level same-schema foreign keys inside attached database compile and enforce
         $run($Schema->create("{$aux}.notes", static function (Blueprint $Table) use ($aux): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('item_id', Types::Integer)->reference("{$aux}.items");
         }));
         $auxOrphan = $fails("INSERT INTO {$aux}.notes (id, item_id) VALUES (1, 999)");
         $run("INSERT INTO {$aux}.notes (id, item_id) VALUES (1, 1)");

         $run($Schema->create("{$aux}.logs", static function (Blueprint $Table) use ($aux): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('item_id', Types::Integer);
            $Table->reference('item_id', "{$aux}.items");
         }));
         $auxTableOrphan = $fails("INSERT INTO {$aux}.logs (id, item_id) VALUES (1, 999)");
         $run("INSERT INTO {$aux}.logs (id, item_id) VALUES (1, 1)");

         // @ SCH-37 live: attached-schema table refuses explicit index name targeting another schema
         $crossIdxRefused = $refuses(static fn () => $Schema->create("{$aux}.cross_items", static function (Blueprint $Table): void {
            $Table->add('a', Types::Integer);
            $Table->add('b', Types::Integer);
            $Table->index('b', unique: true, name: 'main.u_cross');
         }));

         yield assert(
            assertion: $dupBefore && $afterCount === 2 && $auxOrphan && $auxTableOrphan && $crossIdxRefused,
            description: 'sqlite: SCH-21 qualified index/unindex enforces then releases uniqueness, SCH-33 attached FKs enforce, and SCH-37 cross-schema index name is refused'
         );
      }
      else {
         $dbName = $Database->SQLConfig->database;
         $qTable = "{$dbName}.v160_8a_q_{$suffix}";
         $Qualified = $Schema->create($qTable, static function (Blueprint $Table): void {
            $Table->add('id', Types::BigInteger)->constrain(Keys::Primary);
            $Table->add('email', Types::String)->limit(120);
            $Table->index('email', unique: true);
         });
         try {
            $run($Qualified);
            $run("INSERT INTO {$qTable} (id, email) VALUES (1, 'a@b.test')");
            $dupBefore = $fails("INSERT INTO {$qTable} (id, email) VALUES (2, 'a@b.test')");
            $run($Schema->unindex($qTable, "{$dbName}_v160_8a_q_{$suffix}_email_unique"));
            $run("INSERT INTO {$qTable} (id, email) VALUES (2, 'a@b.test')");
            $afterCount = count($run("SELECT id FROM {$qTable}"));

            yield assert(
               assertion: $dupBefore && $afterCount === 2,
               description: 'mysql: SCH-21 index and unindex on a database-qualified table enforce then release uniqueness'
            );
         }
         finally {
            $run($Schema->drop($qTable));
         }
      }

      // # Down: revert both migrations cleanly
      $reverted = $Runner->down(2);

      yield assert(
         assertion: count($reverted) === 2 && $fails("SELECT id FROM {$tenants}"),
         description: "{$driver}: Runner::down() reverts all Phase 8a migrations cleanly"
      );
   }
   finally {
      foreach ([$v15Drop, $v15Replace, $mySharedFk, $myPrimary, $singleGen, $children, $parents, $orders, $members, $tenants, $tickets, $always, $idempotent, $refusedTable, $history] as $table) {
         try {
            $run($Schema->drop($table));
         }
         catch (RuntimeException) {
            // @ Ignore cleanup errors on already-dropped tables.
         }
      }

      foreach (glob("{$migrations}*") ?: [] as $file) {
         if (file_exists($file)) {
            unlink($file);
         }
      }
      if (is_dir($migrations)) {
         rmdir($migrations);
      }
      foreach (glob("{$dir}*") ?: [] as $file) {
         if (file_exists($file)) {
            unlink($file);
         }
      }
      if (is_dir($dir)) {
         rmdir($dir);
      }
   }
};
