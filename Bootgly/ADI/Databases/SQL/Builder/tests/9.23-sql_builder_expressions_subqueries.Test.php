<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\ExpressionsSubqueries;


use function assert;
use function str_contains;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Aggregates;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Capabilities;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Joins;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;


enum Tables: string
{
   case Pages = 'pages';
   case Posts = 'posts';
   case Users = 'users';
}

enum Columns: string
{
   case Active = 'active';
   case Dept = 'dept';
   case Id = 'id';
   case Language = 'language';
   case Name = 'name';
   case Owner = 'owner';
   case Status = 'status';
   case UsersId = 'users.id';
}

enum Constraints: string
{
   case UsersEmail = 'uq_users_email';
}


return new Test(
   description: 'Database: SQL builder compiles exist(), Distinct/NotDistinct, DISTINCT ON, reconcile(Constraint/Condition) and project()',
   test: function () {
      $refuse = static function (callable $Call): string {
         try {
            $Call();
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }

         return '';
      };

      $from = static fn (object $Dialect = new PostgreSQL): Builder => new Builder($Dialect)->table(Tables::Users);
      $Id = Columns::Id;
      $Dept = Columns::Dept;
      $Name = Columns::Name;
      $WithFollowers = new Query('SELECT 1', [], true, Followers: [new Query('SELECT 2')]);

      // # 1. Builder::exist() — top-level, NOT EXISTS, fluent OR, nest(), join ON, replay, cache, routing
      $Sub = new Builder()
         ->table(Tables::Posts)
         ->select(new Expression('1'))
         ->filter(Columns::Owner, Operators::Equal, new Expression('"users"."id"'))
         ->filter(Columns::Status, Operators::Equal, 'live');
      $SubNot = new Builder()
         ->table(Tables::Posts)
         ->select(new Expression('1'))
         ->filter(Columns::Status, Operators::Equal, 'banned');
      $RawSub = new Query('SELECT 1 FROM flags WHERE user_id = users.id AND kind = $1', ['vip']);

      $Builder = $from()
         ->select($Id)
         ->filter(Columns::Active, Operators::Equal, true)
         ->exist($Sub)
         ->nest(static function (Builder $Group) use ($SubNot, $RawSub): void {
            $Group
               ->exist($SubNot, not: true)
               ->or
               ->exist($RawSub);
         })
         ->or
         ->exist(new Query('SELECT 1 FROM admins WHERE id = $1', [9]));

      $Pg = $Builder->compile();
      $My = $Builder->compile(new MySQL);
      $Sq = $Builder->compile(new SQLite);

      yield assert(
         assertion: $Pg->SQL === 'SELECT "id" FROM "users" WHERE "active" = $1'
               . ' AND EXISTS (SELECT 1 FROM "posts" WHERE "owner" = "users"."id" AND "status" = $2)'
               . ' AND (NOT EXISTS (SELECT 1 FROM "posts" WHERE "status" = $3)'
               . ' OR EXISTS (SELECT 1 FROM flags WHERE user_id = users.id AND kind = $4))'
               . ' OR EXISTS (SELECT 1 FROM admins WHERE id = $5)'
            && $Pg->parameters === [true, 'live', 'banned', 'vip', 9],
         description: 'exist() compiles EXISTS / NOT EXISTS top-level and inside nest() with rebased PostgreSQL placeholders'
      );

      yield assert(
         assertion: $My->SQL === 'SELECT `id` FROM `users` WHERE `active` = ?'
               . ' AND EXISTS (SELECT 1 FROM `posts` WHERE `owner` = "users"."id" AND `status` = ?)'
               . ' AND (NOT EXISTS (SELECT 1 FROM `posts` WHERE `status` = ?)'
               . ' OR EXISTS (SELECT 1 FROM flags WHERE user_id = users.id AND kind = $1))'
               . ' OR EXISTS (SELECT 1 FROM admins WHERE id = $1)'
            && $My->parameters === [true, 'live', 'banned', 'vip', 9]
            && str_contains($Sq->SQL, 'EXISTS (SELECT 1 FROM "posts" WHERE "owner" = "users"."id" AND "status" = ?2)')
            && str_contains($Sq->SQL, 'NOT EXISTS (SELECT 1 FROM "posts" WHERE "status" = ?3)')
            && $Sq->parameters === [true, 'live', 'banned', 'vip', 9],
         description: 'exist() replays across MySQL and SQLite dialects'
      );

      // @ First predicate normalization with ->or->exist() and inside DELETE/UPDATE
      yield assert(
         assertion: $from()->select($Id)->or->exist($Sub)->compile()->SQL
               === 'SELECT "id" FROM "users" WHERE EXISTS (SELECT 1 FROM "posts" WHERE "owner" = "users"."id" AND "status" = $1)'
            && $from()->delete()->exist($Sub)->compile()->SQL
               === 'DELETE FROM "users" WHERE EXISTS (SELECT 1 FROM "posts" WHERE "owner" = "users"."id" AND "status" = $1)',
         description: 'exist() normalizes first predicate junction and satisfies DELETE/UPDATE filter requirement'
      );

      // @ Nested compile cache invalidation when embedded Builder mutates after first compile
      foreach ([null, new MySQL] as $Dialect) {
         $Mutable = new Builder()->table(Tables::Posts)->select(new Expression('1'))->filter(Columns::Id, Operators::Equal, 1);
         $OuterTop = $from()->select($Id)->exist($Mutable);
         $OuterNest = $from()->select($Id)->nest(static fn (Builder $G) => $G->exist($Mutable));
         $OuterTop->compile($Dialect);
         $OuterNest->compile($Dialect);
         $Mutable->filter(Columns::Status, Operators::Equal, 'live');

         yield assert(
            assertion: $OuterTop->compile($Dialect)->parameters === [1, 'live']
               && $OuterNest->compile($Dialect)->parameters === [1, 'live'],
            description: 'exist() marks builder nested so mutated subqueries invalidate compile caches'
         );
      }

      // @ Followers rejection and Classifier read/write routing
      $LockingSub = new Builder()->table(Tables::Posts)->select($Id)->lock(Locks::Update);
      $EffectSub = new Builder()->table(Tables::Posts)->select(new Expression("nextval('s')"));
      $RawLocking = new Query('SELECT 1 FROM posts FOR UPDATE');

      yield assert(
         assertion: $refuse(static fn () => $from()->exist($WithFollowers)->compile()) !== ''
            && $from()->select($Id)->exist($Sub)->compile()->reading === true
            && $from()->select($Id)->exist($LockingSub)->compile()->reading === false
            && $from()->select($Id)->exist($EffectSub)->compile()->reading === false
            && $from()->select($Id)->exist($RawLocking)->compile()->reading === false
            && $from()->select($Id)->nest(static fn (Builder $G) => $G->exist($LockingSub))->compile()->reading === false,
         description: 'exist() rejects Followers and preserves Classifier primary routing for locking/effect subqueries'
      );

      // @ exist() inside join() ON closures (`$joining === true`): compilation, replay, cache invalidation & routing (`M13`)
      $JoinExist = $from()
         ->select(Columns::UsersId)
         ->join(Tables::Posts, static function (Builder $On) use ($Sub, $SubNot): void {
            $On
               ->filter(new Identifier('posts.owner'), Operators::Equal, Columns::UsersId)
               ->exist($Sub)
               ->or
               ->exist($SubNot, not: true);
         }, Join: Joins::Left)
         ->filter(Columns::Active, Operators::Equal, true);

      $PgJoin = $JoinExist->compile();
      $MyJoin = $JoinExist->compile(new MySQL);
      $SqJoin = $JoinExist->compile(new SQLite);

      $MutJoin = new Builder()->table(Tables::Posts)->select(new Expression('1'))->filter(Columns::Id, Operators::Equal, 1);
      $OuterJoin = $from()->select(Columns::UsersId)->join(Tables::Posts, static function (Builder $On) use ($MutJoin): void {
         $On
            ->filter(new Identifier('posts.owner'), Operators::Equal, Columns::UsersId)
            ->exist($MutJoin);
      });
      $OuterJoin->compile();
      $MutJoin->filter(Columns::Status, Operators::Equal, 'live');

      $LockJoin = $from()->select(Columns::UsersId)->join(Tables::Posts, static function (Builder $On) use ($LockingSub): void {
         $On
            ->filter(new Identifier('posts.owner'), Operators::Equal, Columns::UsersId)
            ->exist($LockingSub);
      });

      yield assert(
         assertion: $PgJoin->SQL === 'SELECT "users"."id" FROM "users"'
               . ' LEFT JOIN "posts" ON "posts"."owner" = "users"."id"'
               . ' AND EXISTS (SELECT 1 FROM "posts" WHERE "owner" = "users"."id" AND "status" = $1)'
               . ' OR NOT EXISTS (SELECT 1 FROM "posts" WHERE "status" = $2)'
               . ' WHERE "active" = $3'
            && $PgJoin->parameters === ['live', 'banned', true]
            && $MyJoin->SQL === 'SELECT `users`.`id` FROM `users`'
               . ' LEFT JOIN `posts` ON `posts`.`owner` = `users`.`id`'
               . ' AND EXISTS (SELECT 1 FROM `posts` WHERE `owner` = "users"."id" AND `status` = ?)'
               . ' OR NOT EXISTS (SELECT 1 FROM `posts` WHERE `status` = ?)'
               . ' WHERE `active` = ?'
            && $MyJoin->parameters === ['live', 'banned', true]
            && $SqJoin->SQL === 'SELECT "users"."id" FROM "users"'
               . ' LEFT JOIN "posts" ON "posts"."owner" = "users"."id"'
               . ' AND EXISTS (SELECT 1 FROM "posts" WHERE "owner" = "users"."id" AND "status" = ?1)'
               . ' OR NOT EXISTS (SELECT 1 FROM "posts" WHERE "status" = ?2)'
               . ' WHERE "active" = ?3'
            && $SqJoin->parameters === ['live', 'banned', true]
            && $OuterJoin->compile()->parameters === [1, 'live']
            && $LockJoin->compile()->reading === false,
         description: 'exist() works inside join() ON closures with placeholder rebasing, replay, cache invalidation and routing'
      );

      // # 2. Operators::Distinct & Operators::NotDistinct
      $ScalarSub = new Builder()->table(Tables::Posts)->select(new Expression('MAX(id)'))->filter(Columns::Status, Operators::Equal, 'live');
      $BoundExpr = new Expression('COALESCE(dept, ?)', ['none']);

      $DistinctChain = $from()
         ->alias(Tables::Users, new Identifier('u'))
         ->alias(Tables::Posts, new Identifier('p'))
         ->select(Columns::UsersId)
         ->join(Tables::Posts, static function (Builder $On): void {
            $On->filter(new Identifier('posts.owner'), Operators::NotDistinct, Columns::UsersId);
         }, Join: Joins::Left)
         ->filter($Dept, Operators::Distinct, null)
         ->filter($Name, Operators::NotDistinct, 'Ada')
         ->filter($Dept, Operators::Distinct, $BoundExpr)
         ->filter(Columns::UsersId, Operators::Distinct, $ScalarSub)
         ->nest(static fn (Builder $G) => $G->filter($Dept, Operators::NotDistinct, new Query('SELECT $1', ['ops'])))
         ->group(Columns::UsersId, $Dept)
         ->having($Dept, Operators::Distinct, 'dev');

      $Pg = $DistinctChain->compile();
      $Sq = $DistinctChain->compile(new SQLite);
      $My = $DistinctChain->compile(new MySQL);

      yield assert(
         assertion: $Pg->SQL === 'SELECT "u"."id" FROM "users" AS "u"'
               . ' LEFT JOIN "posts" AS "p" ON "p"."owner" IS NOT DISTINCT FROM "u"."id"'
               . ' WHERE "dept" IS DISTINCT FROM $1'
               . ' AND "name" IS NOT DISTINCT FROM $2'
               . ' AND "dept" IS DISTINCT FROM COALESCE(dept, $3)'
               . ' AND "u"."id" IS DISTINCT FROM (SELECT MAX(id) FROM "posts" WHERE "status" = $4)'
               . ' AND ("dept" IS NOT DISTINCT FROM (SELECT $5))'
               . ' GROUP BY "u"."id", "dept" HAVING "dept" IS DISTINCT FROM $6'
            && $Pg->parameters === [null, 'Ada', 'none', 'live', 'ops', 'dev'],
         description: 'Distinct and NotDistinct compile across JOIN ON, null, scalar, bound Expression, subqueries and HAVING on PostgreSQL'
      );

      yield assert(
         assertion: $Sq->SQL === 'SELECT "u"."id" FROM "users" AS "u"'
               . ' LEFT JOIN "posts" AS "p" ON "p"."owner" IS NOT DISTINCT FROM "u"."id"'
               . ' WHERE "dept" IS DISTINCT FROM ?1'
               . ' AND "name" IS NOT DISTINCT FROM ?2'
               . ' AND "dept" IS DISTINCT FROM COALESCE(dept, ?3)'
               . ' AND "u"."id" IS DISTINCT FROM (SELECT MAX(id) FROM "posts" WHERE "status" = ?4)'
               . ' AND ("dept" IS NOT DISTINCT FROM (SELECT $1))'
               . ' GROUP BY "u"."id", "dept" HAVING "dept" IS DISTINCT FROM ?6'
            && $Sq->parameters === [null, 'Ada', 'none', 'live', 'ops', 'dev'],
         description: 'Distinct and NotDistinct compile with IS [NOT] DISTINCT FROM on SQLite'
      );

      yield assert(
         assertion: $My->SQL === 'SELECT `u`.`id` FROM `users` AS `u`'
               . ' LEFT JOIN `posts` AS `p` ON `p`.`owner` <=> `u`.`id`'
               . ' WHERE NOT (`dept` <=> ?)'
               . ' AND `name` <=> ?'
               . ' AND NOT (`dept` <=> COALESCE(dept, ?))'
               . ' AND NOT (`u`.`id` <=> (SELECT MAX(id) FROM `posts` WHERE `status` = ?))'
               . ' AND (`dept` <=> (SELECT $1))'
               . ' GROUP BY `u`.`id`, `dept` HAVING NOT (`dept` <=> ?)'
            && $My->parameters === [null, 'Ada', 'none', 'live', 'ops', 'dev'],
         description: 'Distinct and NotDistinct compile with NOT (<=>) and <=> on MySQL'
      );

      // @ Two-column join() shorthand with Distinct / NotDistinct
      yield assert(
         assertion: $from()->join(Tables::Posts, new Identifier('posts.owner'), Operators::Distinct, Columns::UsersId)->compile()->SQL
               === 'SELECT * FROM "users" JOIN "posts" ON "posts"."owner" IS DISTINCT FROM "users"."id"'
            && $from()->join(Tables::Posts, new Identifier('posts.owner'), Operators::Distinct, Columns::UsersId)->compile(new MySQL)->SQL
               === 'SELECT * FROM `users` JOIN `posts` ON NOT (`posts`.`owner` <=> `users`.`id`)'
            && $from()->join(Tables::Posts, new Identifier('posts.owner'), Operators::NotDistinct, Columns::UsersId)->compile(new MySQL)->SQL
               === 'SELECT * FROM `users` JOIN `posts` ON `posts`.`owner` <=> `users`.`id`',
         description: 'Two-column join() shorthand compiles Distinct and NotDistinct through Dialect::differ()'
      );

      // @ Distinct subquery cache invalidation, Followers refusal, and Classifier routing
      $MutScalar = new Builder()->table(Tables::Posts)->select($Id)->filter($Id, Operators::Equal, 1);
      $OuterDistinct = $from()->select($Id)->filter($Id, Operators::Distinct, $MutScalar);
      $OuterDistinct->compile();
      $MutScalar->filter(Columns::Status, Operators::Equal, 'live');

      yield assert(
         assertion: $OuterDistinct->compile()->parameters === [1, 'live']
            && $refuse(static fn () => $from()->filter($Id, Operators::Distinct, $WithFollowers)->compile()) !== ''
            && $from()->select($Id)->filter($Id, Operators::Distinct, $LockingSub)->compile()->reading === false
            && $from()->select($Id)->filter($Id, Operators::NotDistinct, $RawLocking)->compile()->reading === false,
         description: 'Distinct/NotDistinct subquery invalidates compile cache, rejects Followers and routes locks to primary'
      );

      // # 3. Builder::distinct(...$Columns) — DISTINCT & PostgreSQL DISTINCT ON
      yield assert(
         assertion: $from()->distinct()->select($Name)->compile()->SQL === 'SELECT DISTINCT "name" FROM "users"'
            && $from()->distinct()->distinct()->select($Name)->compile(new MySQL)->SQL === 'SELECT DISTINCT `name` FROM `users`'
            && $from()->distinct()->select($Name)->compile(new SQLite)->SQL === 'SELECT DISTINCT "name" FROM "users"',
         description: 'Zero-argument distinct() remains backward-compatible and idempotent across all dialects'
      );

      $LangExpr = new Expression("lower(replace(coalesce(p.language, ''), '_', '-'))");
      $BoundDistinct = new Expression('COALESCE(p.language, ?)', ['en']);
      $DistinctOnQuery = new Builder()
         ->table(Tables::Pages, new Identifier('p'))
         ->distinct(new Identifier('pages.id'), $LangExpr, $BoundDistinct)
         ->select(new Identifier('pages.id'), $BoundDistinct)
         ->filter(Columns::Active, Operators::Equal, true)
         ->order(Orders::Asc, new Identifier('pages.id'))
         ->order(Orders::Asc, $BoundDistinct)
         ->compile();

      yield assert(
         assertion: $DistinctOnQuery->SQL === 'SELECT DISTINCT ON ("p"."id", lower(replace(coalesce(p.language, \'\'), \'_\', \'-\')), COALESCE(p.language, $1))'
               . ' "p"."id", COALESCE(p.language, $1) FROM "pages" AS "p" WHERE "active" = $2'
               . ' ORDER BY "p"."id" ASC, COALESCE(p.language, $1) ASC'
            && $DistinctOnQuery->parameters === ['en', true],
         description: 'distinct(...$Columns) emits DISTINCT ON with table aliases, raw Expression and shared bound Expression before SELECT/WHERE'
      );

      // @ Repeated distinct($Col) calls accumulate; bound DISTINCT ON binds before SELECT/project/WHERE
      $DistinctParamOrder = new Builder()
         ->table(Tables::Pages)
         ->distinct(new Expression('COALESCE(language, ?)', ['pt']))
         ->distinct($Id)
         ->select(new Expression('id + ?', [10]))
         ->filter($Id, Operators::Greater, 5)
         ->compile();

      yield assert(
         assertion: $DistinctParamOrder->SQL === 'SELECT DISTINCT ON (COALESCE(language, $1), "id") id + $2 FROM "pages" WHERE "id" > $3'
            && $DistinctParamOrder->parameters === ['pt', 10, 5],
         description: 'Repeated distinct($Col) accumulates and binds parameters strictly before SELECT and WHERE'
      );

      // @ Refusals: MySQL/SQLite (call & replay), contradictory DISTINCT + DISTINCT ON, Query identifier, Classifier effect
      $Contradictory = $from()->distinct();

      yield assert(
         assertion: $refuse(static fn () => $from(new MySQL)->distinct($Dept)) === 'SQL dialect does not support DISTINCT ON.'
            && $refuse(static fn () => $from(new SQLite)->distinct($Dept)) === 'SQL dialect does not support DISTINCT ON.'
            && $refuse(static fn () => $from()->distinct($Dept)->compile(new MySQL)) !== ''
            && $refuse(static fn () => $from()->distinct($Dept)->compile(new SQLite)) !== ''
            && $refuse(static fn () => $Contradictory->distinct($Dept)) !== ''
            && $Contradictory->compile()->SQL === 'SELECT DISTINCT * FROM "users"'
            && $refuse(static fn () => $from()->distinct($Dept)->distinct()) !== ''
            && $refuse(static fn () => $from()->distinct(new Query('SELECT 1'))) !== ''
            && $from()->distinct(new Expression("nextval('s')"))->select($Id)->compile()->reading === false,
         description: 'DISTINCT ON refuses unsupported dialects, contradictory DISTINCT combinations, Query args and routes effects to primary'
      );

      // # 4. Extended Builder::reconcile(Constraint:, Condition:)
      $insert = static fn (object $Dialect = new PostgreSQL): Builder => new Builder($Dialect)
         ->table(Tables::Users)
         ->insert()
         ->set($Id, 1)
         ->set($Name, 'Ada')
         ->set($Dept, 'ops');

      $ByConstraintNothing = $insert()->reconcile([], Constraint: Constraints::UsersEmail)->compile();
      $ByConstraintUpdate = $insert()
         ->reconcile(
            [$Name, 'dept' => new Expression('COALESCE(?, EXCLUDED.dept)', ['eng'])],
            Constraint: Constraints::UsersEmail,
            Condition: new Expression('users.dept IS DISTINCT FROM ? AND users.id > ?', ['locked', 0])
         )
         ->output(new Expression('id + ?', [100]))
         ->compile();

      yield assert(
         assertion: $ByConstraintNothing->SQL === 'INSERT INTO "users" ("id", "name", "dept") VALUES ($1, $2, $3)'
               . ' ON CONFLICT ON CONSTRAINT "uq_users_email" DO NOTHING'
            && $ByConstraintNothing->parameters === [1, 'Ada', 'ops']
            && $ByConstraintUpdate->SQL === 'INSERT INTO "users" ("id", "name", "dept") VALUES ($1, $2, $3)'
               . ' ON CONFLICT ON CONSTRAINT "uq_users_email"'
               . ' DO UPDATE SET "name" = EXCLUDED."name", "dept" = COALESCE($4, EXCLUDED.dept)'
               . ' WHERE users.dept IS DISTINCT FROM $5 AND users.id > $6 RETURNING id + $7'
            && $ByConstraintUpdate->parameters === [1, 'Ada', 'ops', 'eng', 'locked', 0, 100],
         description: 'reconcile(Constraint:, Condition:) compiles DO NOTHING and DO UPDATE ... WHERE with bound parameters in SQL order'
      );

      $SqliteCond = $insert(new SQLite)
         ->reconcile([$Name], [$Id], Condition: new Expression('users.dept <> ?', ['frozen']))
         ->compile();
      $ReplayedCond = $insert()
         ->reconcile([$Name], [$Id], Condition: new Expression('users.dept <> ?', ['frozen']))
         ->compile(new SQLite);

      yield assert(
         assertion: $SqliteCond->SQL === 'INSERT INTO "users" ("id", "name", "dept") VALUES (?1, ?2, ?3)'
               . ' ON CONFLICT ("id") DO UPDATE SET "name" = EXCLUDED."name" WHERE users.dept <> ?4'
            && $SqliteCond->parameters === [1, 'Ada', 'ops', 'frozen']
            && $ReplayedCond->SQL === $SqliteCond->SQL
            && $ReplayedCond->parameters === $SqliteCond->parameters,
         description: 'reconcile(Condition:) compiles and replays cleanly on SQLite'
      );

      $parameters = [];
      $NoConditionDialect = new class extends PostgreSQL
      {
         public function check (Capabilities $Capability): bool
         {
            return $Capability !== Capabilities::ConflictCondition && parent::check($Capability);
         }
      };

      yield assert(
         assertion: $refuse(static fn () => $insert(new MySQL)->reconcile([], Constraint: Constraints::UsersEmail))
               === 'SQL dialect does not support ON CONFLICT ON CONSTRAINT.'
            && $refuse(static fn () => $insert(new SQLite)->reconcile([], Constraint: Constraints::UsersEmail))
               === 'SQL dialect does not support ON CONFLICT ON CONSTRAINT.'
            && $refuse(static fn () => $insert()->reconcile([], Constraint: Constraints::UsersEmail)->compile(new MySQL))
               === 'SQL dialect does not support ON CONFLICT ON CONSTRAINT.'
            && $refuse(static fn () => $insert()->reconcile([], Constraint: Constraints::UsersEmail)->compile(new SQLite))
               === 'SQL dialect does not support ON CONFLICT ON CONSTRAINT.'
            && $refuse(static fn () => $insert()->reconcile([$Name], [$Id], Constraint: Constraints::UsersEmail))
               === 'SQL conflict constraint cannot be combined with conflict targets or a target predicate.'
            && $refuse(static fn () => $insert()->reconcile([$Name], null, new Expression('active'), Constraints::UsersEmail))
               === 'SQL conflict constraint cannot be combined with conflict targets or a target predicate.'
            && $refuse(static fn () => $insert()->reconcile([], Constraint: new Expression('?', ['uq']))) !== ''
            && $refuse(static fn () => $insert()->reconcile([], Constraint: new Query('SELECT 1'))) !== ''
            && $refuse(static fn () => $insert(new MySQL)->reconcile([$Name], Condition: new Expression('id > ?', [0])))
               === 'SQL dialect does not support DO UPDATE WHERE conditions.'
            && $refuse(static fn () => $insert()->reconcile([$Name], [$Id], Condition: new Expression('id > ?', [0]))->compile(new MySQL))
               === 'SQL dialect has no conflict target: pass null to answer any unique key.'
            && $refuse(static fn () => $insert()->reconcile([$Name], [$Id], Condition: new Expression('id > ?', [0]))->compile($NoConditionDialect))
               === 'SQL dialect does not support DO UPDATE WHERE conditions.'
            && $refuse(static fn () => $insert()->reconcile([], [$Id], Condition: new Expression('id > 0')))
               === 'SQL conflict update condition requires at least one column update.'
            && $refuse(static fn () => $insert()->reconcile([], Constraint: Constraints::UsersEmail, Condition: new Expression('id > 0')))
               === 'SQL conflict update condition requires at least one column update.'
            && $refuse(static function () use (&$parameters): void {
               new PostgreSQL()->reconcile(['"id"' => [1]], ['"id"'], ['"name"' => null], null, $parameters, '"uq"');
            }) === 'SQL conflict constraint cannot be combined with conflict targets or a target predicate.'
            && $refuse(static function () use (&$parameters): void {
               new PostgreSQL()->reconcile(['"id"' => [1]], [], ['"name"' => null], 'active', $parameters, '"uq"');
            }) === 'SQL conflict constraint cannot be combined with conflict targets or a target predicate.'
            && $refuse(static function () use (&$parameters): void {
               new SQLite()->reconcile(['"id"' => [1]], [], [], null, $parameters, '"uq"');
            }) === 'SQL dialect does not support ON CONFLICT ON CONSTRAINT.'
            && $refuse(static function () use (&$parameters, $NoConditionDialect): void {
               $NoConditionDialect->reconcile(['"id"' => [1]], ['"id"'], ['"name"' => null], null, $parameters, null, ['SQL' => 'id > 0', 'values' => []]);
            }) === 'SQL dialect does not support DO UPDATE WHERE conditions.'
            && $refuse(static function () use (&$parameters): void {
               new PostgreSQL()->reconcile(['"id"' => [1]], ['"id"'], [], null, $parameters, null, ['SQL' => 'id > 0', 'values' => []]);
            }) === 'SQL conflict update condition requires at least one column update.'
            && $refuse(static function () use (&$parameters): void {
               new MySQL()->reconcile(['`id`' => [1]], [], ['`id`' => null], null, $parameters, null, ['SQL' => '1=1', 'values' => []]);
            }) === 'MySQL does not support DO UPDATE WHERE conditions.',
         description: 'reconcile() refuses invalid Constraint/Condition combinations and unsupported dialects at call, replay and dialect level'
      );

      // # 5. Builder::project($Query, $Alias) — scalar subquery in SELECT projection
      $PostCount = new Builder()
         ->table(Tables::Posts)
         ->count()
         ->filter(Columns::Owner, Operators::Equal, new Expression('"u"."id"'))
         ->filter(Columns::Status, Operators::Equal, 'live');
      $LatestFlag = new Query('SELECT kind FROM flags WHERE user_id = u.id AND level >= $1 LIMIT 1', [3]);
      $Derived = new Builder()->table(Tables::Users)->select($Id)->filter(Columns::Active, Operators::Equal, true);

      $Projected = new Builder()
         ->table($Derived, new Identifier('u'))
         ->select(new Identifier('u.id'))
         ->project($PostCount, new Identifier('live_count'))
         ->aggregate(Aggregates::Maximum, new Identifier('u.id'), new Identifier('max_id'))
         ->project($LatestFlag, new Identifier('top_flag'))
         ->filter(new Identifier('u.id'), Operators::Greater, 10);

      $Pg = $Projected->compile();
      $My = $Projected->compile(new MySQL);
      $Sq = $Projected->compile(new SQLite);

      yield assert(
         assertion: $Pg->SQL === 'SELECT "u"."id",'
               . ' (SELECT COUNT(*) FROM "posts" WHERE "owner" = "u"."id" AND "status" = $1) AS "live_count",'
               . ' MAX("u"."id") AS "max_id",'
               . ' (SELECT kind FROM flags WHERE user_id = u.id AND level >= $2 LIMIT 1) AS "top_flag"'
               . ' FROM (SELECT "id" FROM "users" WHERE "active" = $3) AS "u"'
               . ' WHERE "u"."id" > $4'
            && $Pg->parameters === ['live', 3, true, 10],
         description: 'project() embeds scalar subqueries at exact SELECT position and rebases parameters before FROM and WHERE'
      );

      yield assert(
         assertion: $My->SQL === 'SELECT `u`.`id`,'
               . ' (SELECT COUNT(*) FROM `posts` WHERE `owner` = "u"."id" AND `status` = ?) AS `live_count`,'
               . ' MAX(`u`.`id`) AS `max_id`,'
               . ' (SELECT kind FROM flags WHERE user_id = u.id AND level >= $1 LIMIT 1) AS `top_flag`'
               . ' FROM (SELECT `id` FROM `users` WHERE `active` = ?) AS `u`'
               . ' WHERE `u`.`id` > ?'
            && $My->parameters === ['live', 3, true, 10]
            && str_contains($Sq->SQL, '(SELECT COUNT(*) FROM "posts" WHERE "owner" = "u"."id" AND "status" = ?1) AS "live_count"')
            && $Sq->parameters === ['live', 3, true, 10],
         description: 'project() replays across MySQL and SQLite dialects'
      );

      // @ project() cache invalidation, Classifier routing, alias validation, Followers refusal, select($Query) still throws
      $MutProj = new Builder()->table(Tables::Posts)->count()->filter(Columns::Id, Operators::Equal, 1);
      $OuterProj = $from()->project($MutProj, new Identifier('c'));
      $OuterProj->compile();
      $MutProj->filter(Columns::Status, Operators::Equal, 'live');
      $CompiledSub = $PostCount->compile();

      yield assert(
         assertion: $OuterProj->compile()->parameters === [1, 'live']
            && $from()->project($PostCount, new Identifier('c'))->compile()->reading === true
            && $from()->project($LockingSub, new Identifier('c'))->compile()->reading === false
            && $from()->project($EffectSub, new Identifier('c'))->compile()->reading === false
            && $from()->project($RawLocking, new Identifier('c'))->compile()->reading === false
            && $refuse(static fn () => $from()->project($PostCount, new Expression('?', ['c']))) !== ''
            && $refuse(static fn () => $from()->project($PostCount, $CompiledSub)) !== ''
            && $refuse(static fn () => $from()->project($WithFollowers, new Identifier('c'))->compile()) !== ''
            && $refuse(static fn () => $from()->select($CompiledSub)) !== '',
         description: 'project() invalidates compile cache, routes locks/effects to primary, validates alias and keeps select($Query) throwing'
      );
   }
);
