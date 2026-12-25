<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Repository\Tests\OrderedRelations;


use function assert;
use function count;
use function extension_loaded;
use Closure;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Model\Auxiliaries\Relations;
use Bootgly\ADI\Databases\SQL\Model\Column;
use Bootgly\ADI\Databases\SQL\Model\Key;
use Bootgly\ADI\Databases\SQL\Model\Relation;
use Bootgly\ADI\Databases\SQL\Model\Table;
use Bootgly\ADI\Databases\SQL\Normalized;
use Bootgly\ADI\Databases\SQL\Operation;
use Bootgly\ADI\Databases\SQL\Repository\Tests\OrderedLive\OrderedScenario;


#[Table('ord_users')]
class User
{
   #[Key]
   public null|int $id = null;
   #[Column]
   public string $name = '';
   /** @var array<int,Post> */
   #[Relation(Relations::HasMany, Post::class, 'id', 'user_id')]
   public array $PlainPosts = [];
   /** @var array<int,Post> */
   #[Relation(
      Relations::HasMany,
      Post::class,
      'id',
      'user_id',
      order: [
         'publishedAt' => [Orders::Desc, Nulls::Last],
         'id' => Orders::Asc,
      ]
   )]
   public array $OrderedPosts = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id'
   )]
   public array $PlainGroups = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: [
         'ord_memberships.position' => Orders::Asc,
         'sortRank' => [Orders::Desc, Nulls::First],
         'ord_groups.label' => Orders::Asc,
      ]
   )]
   public array $OrderedGroups = [];
   /** @var array<int,Post> */
   #[Relation(
      Relations::HasMany,
      Post::class,
      'id',
      'user_id',
      order: [
         'ord_posts.publishedAt' => Orders::Desc,
         'id' => Orders::Asc,
      ]
   )]
   public array $QualifiedPosts = [];
   /** @var array<int,Post> */
   #[Relation(
      Relations::HasMany,
      Post::class,
      'id',
      'user_id',
      order: [
         'published_at' => Orders::Desc,
         'ord_posts.published_at' => Orders::Asc,
      ]
   )]
   public array $ColumnOrderedPosts = [];
   /** @var array<int,Post> */
   #[Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['nope' => Orders::Asc])]
   public array $BadDirectOrder = [];
   /** @var array<int,Post> */
   #[Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['ord_posts.nope' => Orders::Asc])]
   public array $BadDirectQualifiedOrder = [];
   /** @var array<int,Post> */
   #[Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['other.id' => Orders::Asc])]
   public array $BadDirectForeignOrder = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: ['nope' => Orders::Asc]
   )]
   public array $BadPivotTargetOrder = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: ['other.position' => Orders::Asc]
   )]
   public array $BadPivotForeignOrder = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: ['ord_memberships.' => Orders::Asc]
   )]
   public array $BadPivotBlankOrder = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: ['ord_memberships.*' => Orders::Asc]
   )]
   public array $BadPivotStarOrder = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: ['ord_memberships. ' => Orders::Asc]
   )]
   public array $BadPivotSpaceOrder = [];
   /** @var array<int,Group> */
   #[Relation(
      Relations::BelongsToMany,
      Group::class,
      'id',
      'id',
      table: 'ord_memberships',
      pivotLocal: 'user_id',
      pivotForeign: 'group_id',
      order: ['ord_memberships.a.b' => Orders::Asc]
   )]
   public array $BadPivotNestedOrder = [];
}

#[Table('ord_posts')]
class Post
{
   #[Key]
   public null|int $id = null;
   #[Column('user_id')]
   public int $user = 0;
   #[Column('published_at')]
   public null|string $publishedAt = null;
}

#[Table('ord_groups')]
class Group
{
   #[Key]
   public null|int $id = null;
   #[Column('sort_rank')]
   public null|int $sortRank = null;
   #[Column('title')]
   public string $label = '';
}

#[Table('r3ov')]
class OverlapTarget
{
   #[Key]
   public null|int $id = null;
   #[Column]
   public string $name = '';
}

#[Table('r3ov_owner')]
class OverlapOwner
{
   #[Key]
   public null|int $id = null;
   /** @var array<int,OverlapTarget> */
   #[Relation(
      Relations::BelongsToMany,
      OverlapTarget::class,
      'id',
      'id',
      table: 'r3ov.links',
      pivotLocal: 'owner_id',
      pivotForeign: 'target_id',
      order: [
         'r3ov.links.pos' => Orders::Asc,
         'r3ov.name' => Orders::Desc,
      ]
   )]
   public array $Targets = [];
}

class RecordingSQL extends SQL
{
   /** @var array<int,string> */
   public array $queries = [];


   public function __construct (string $driver)
   {
      parent::__construct(['driver' => $driver, 'pool' => ['min' => 0, 'max' => 0]]);
   }

   /**
    * @param string|Builder|Query $query
    * @param array<int|string,mixed> $parameters
    */
   public function query (string|Builder|Query $query, array $parameters = [], null|object $Scope = null): Operation
   {
      $Normalized = new Normalized($query, $parameters);
      $this->queries[] = $Normalized->SQL;

      return new Operation(null, $Normalized->SQL, $Normalized->parameters);
   }
}


return new Test(
   description: 'Database: SQL ORM ordered relations validation, SQL compilation and SQLite end-to-end',
   test: function () {
      $refuse = static function (Closure $Call): null|string {
         try {
            $Call();
         }
         catch (InvalidArgumentException $Error) {
            return $Error->getMessage();
         }

         return null;
      };

      // # 1. Relation::__construct() order normalization and validation
      $Default = new Relation(Relations::HasMany, Post::class, 'id', 'user_id');
      $Normalized = new Relation(
         Relations::HasMany,
         Post::class,
         'id',
         'user_id',
         order: [
            'publishedAt' => [Orders::Desc, Nulls::Last],
            'score' => [Orders::Asc],
            'id' => Orders::Asc,
         ]
      );

      yield assert(
         assertion: $Default->order === []
            && $Normalized->order === [
               'publishedAt' => ['order' => Orders::Desc, 'nulls' => Nulls::Last],
               'score' => ['order' => Orders::Asc, 'nulls' => null],
               'id' => ['order' => Orders::Asc, 'nulls' => null],
            ],
         description: 'Relation normalizes Orders, [Orders] and [Orders, Nulls] specs and keeps empty default'
      );

      yield assert(
         assertion: $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['' => Orders::Asc]))
               === 'ORM relation order column must be a non-empty string.'
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['   ' => Orders::Asc]))
               === 'ORM relation order column must be a non-empty string.'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: [0 => Orders::Asc]))
               === 'ORM relation order column must be a non-empty string.'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['id' => 'ASC']))
               === 'ORM relation order must map column names to Orders or [Orders, Nulls].'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['id' => []]))
               === 'ORM relation order must map column names to Orders or [Orders, Nulls].'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['id' => [Orders::Asc, 'LAST']]))
               === 'ORM relation order must map column names to Orders or [Orders, Nulls].'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['id' => ['ASC', Nulls::Last]]))
               === 'ORM relation order must map column names to Orders or [Orders, Nulls].'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['id' => [Orders::Asc, Nulls::Last, 'extra']]))
               === 'ORM relation order must map column names to Orders or [Orders, Nulls].'
            // @phpstan-ignore-next-line
            && $refuse(static fn () => new Relation(Relations::HasMany, Post::class, 'id', 'user_id', order: ['id' => ['order' => Orders::Asc]]))
               === 'ORM relation order must map column names to Orders or [Orders, Nulls].',
         description: 'Relation rejects blank keys, non-string keys and malformed order specs'
      );

      // # 2. Compiled SQL across PostgreSQL, MySQL and SQLite
      $User = new User;
      $User->id = 7;

      // @ PostgreSQL
      $Pg = new RecordingSQL('pgsql');
      $PgRepo = $Pg->map(User::class);
      $PgRepo->load([$User], ['PlainPosts', 'OrderedPosts', 'PlainGroups', 'OrderedGroups', 'QualifiedPosts', 'ColumnOrderedPosts']);

      yield assert(
         assertion: count($Pg->queries) === 6
            && $Pg->queries[0]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN ($1)'
            && $Pg->queries[1]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN ($1) ORDER BY "published_at" DESC NULLS LAST, "id" ASC'
            && $Pg->queries[2]
               === 'SELECT "ord_groups"."id", "ord_groups"."sort_rank", "ord_groups"."title", "ord_memberships"."user_id" AS "__orm_local" FROM "ord_groups" JOIN "ord_memberships" ON "ord_groups"."id" = "ord_memberships"."group_id" WHERE "ord_memberships"."user_id" IN ($1)'
            && $Pg->queries[3]
               === 'SELECT "ord_groups"."id", "ord_groups"."sort_rank", "ord_groups"."title", "ord_memberships"."user_id" AS "__orm_local" FROM "ord_groups" JOIN "ord_memberships" ON "ord_groups"."id" = "ord_memberships"."group_id" WHERE "ord_memberships"."user_id" IN ($1) ORDER BY "ord_memberships"."position" ASC, "ord_groups"."sort_rank" DESC NULLS FIRST, "ord_groups"."title" ASC'
            && $Pg->queries[4]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN ($1) ORDER BY "ord_posts"."published_at" DESC, "id" ASC'
            && $Pg->queries[5]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN ($1) ORDER BY "published_at" DESC, "ord_posts"."published_at" ASC',
         description: 'PostgreSQL compiles exact parent SQL for unordered relations and resolves properties, mapped columns, qualified direct names, pivot columns and Nulls'
      );

      // @ MySQL
      $My = new RecordingSQL('mysql');
      $MyRepo = $My->map(User::class);
      $MyRepo->load([$User], ['PlainPosts', 'OrderedPosts', 'PlainGroups', 'OrderedGroups', 'QualifiedPosts']);

      yield assert(
         assertion: count($My->queries) === 5
            && $My->queries[0]
               === 'SELECT `id`, `user_id`, `published_at` FROM `ord_posts` WHERE `user_id` IN (?)'
            && $My->queries[1]
               === 'SELECT `id`, `user_id`, `published_at` FROM `ord_posts` WHERE `user_id` IN (?) ORDER BY `published_at` IS NULL ASC, `published_at` DESC, `id` ASC'
            && $My->queries[2]
               === 'SELECT `ord_groups`.`id`, `ord_groups`.`sort_rank`, `ord_groups`.`title`, `ord_memberships`.`user_id` AS `__orm_local` FROM `ord_groups` JOIN `ord_memberships` ON `ord_groups`.`id` = `ord_memberships`.`group_id` WHERE `ord_memberships`.`user_id` IN (?)'
            && $My->queries[3]
               === 'SELECT `ord_groups`.`id`, `ord_groups`.`sort_rank`, `ord_groups`.`title`, `ord_memberships`.`user_id` AS `__orm_local` FROM `ord_groups` JOIN `ord_memberships` ON `ord_groups`.`id` = `ord_memberships`.`group_id` WHERE `ord_memberships`.`user_id` IN (?) ORDER BY `ord_memberships`.`position` ASC, `ord_groups`.`sort_rank` IS NOT NULL ASC, `ord_groups`.`sort_rank` DESC, `ord_groups`.`title` ASC'
            && $My->queries[4]
               === 'SELECT `id`, `user_id`, `published_at` FROM `ord_posts` WHERE `user_id` IN (?) ORDER BY `ord_posts`.`published_at` DESC, `id` ASC',
         description: 'MySQL compiles exact parent SQL for unordered relations and NULLS emulation for ordered relations'
      );

      // @ SQLite
      $Sq = new RecordingSQL('sqlite');
      $SqRepo = $Sq->map(User::class);
      $SqRepo->load([$User], ['PlainPosts', 'OrderedPosts', 'PlainGroups', 'OrderedGroups', 'QualifiedPosts']);

      yield assert(
         assertion: count($Sq->queries) === 5
            && $Sq->queries[0]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN (?1)'
            && $Sq->queries[1]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN (?1) ORDER BY "published_at" DESC NULLS LAST, "id" ASC'
            && $Sq->queries[2]
               === 'SELECT "ord_groups"."id", "ord_groups"."sort_rank", "ord_groups"."title", "ord_memberships"."user_id" AS "__orm_local" FROM "ord_groups" JOIN "ord_memberships" ON "ord_groups"."id" = "ord_memberships"."group_id" WHERE "ord_memberships"."user_id" IN (?1)'
            && $Sq->queries[3]
               === 'SELECT "ord_groups"."id", "ord_groups"."sort_rank", "ord_groups"."title", "ord_memberships"."user_id" AS "__orm_local" FROM "ord_groups" JOIN "ord_memberships" ON "ord_groups"."id" = "ord_memberships"."group_id" WHERE "ord_memberships"."user_id" IN (?1) ORDER BY "ord_memberships"."position" ASC, "ord_groups"."sort_rank" DESC NULLS FIRST, "ord_groups"."title" ASC'
            && $Sq->queries[4]
               === 'SELECT "id", "user_id", "published_at" FROM "ord_posts" WHERE "user_id" IN (?1) ORDER BY "ord_posts"."published_at" DESC, "id" ASC',
         description: 'SQLite compiles exact parent SQL for unordered relations and ordered direct/pivot queries'
      );

      // @ Unmapped order columns are refused on every dialect (never read as SQLite string literals or pivot wildcards)
      foreach ([$PgRepo, $MyRepo, $SqRepo] as $Repo) {
         yield assert(
            assertion: $refuse(static fn () => $Repo->load([$User], ['BadDirectOrder']))
                  === 'ORM property is not mapped: nope'
               && $refuse(static fn () => $Repo->load([$User], ['BadDirectQualifiedOrder']))
                  === 'ORM property is not mapped: ord_posts.nope'
               && $refuse(static fn () => $Repo->load([$User], ['BadDirectForeignOrder']))
                  === 'ORM property is not mapped: other.id'
               && $refuse(static fn () => $Repo->load([$User], ['BadPivotTargetOrder']))
                  === 'ORM property is not mapped: nope'
               && $refuse(static fn () => $Repo->load([$User], ['BadPivotForeignOrder']))
                  === 'ORM property is not mapped: other.position'
               && $refuse(static fn () => $Repo->load([$User], ['BadPivotBlankOrder']))
                  === 'ORM property is not mapped: ord_memberships.'
               && $refuse(static fn () => $Repo->load([$User], ['BadPivotStarOrder']))
                  === 'ORM property is not mapped: ord_memberships.*'
               && $refuse(static fn () => $Repo->load([$User], ['BadPivotSpaceOrder']))
                  === 'ORM property is not mapped: ord_memberships. '
               && $refuse(static fn () => $Repo->load([$User], ['BadPivotNestedOrder']))
                  === 'ORM property is not mapped: ord_memberships.a.b',
            description: 'Unmapped direct, target-qualified and invalid pivot order columns (blank, wildcard, whitespace, multi-segment) are refused on every dialect'
         );
      }

      // @ REPO-21: pivot schema matching target table name resolves pivot column instead of failing on target prefix
      $Owner = new OverlapOwner;
      $Owner->id = 1;
      $PgOverlap = new RecordingSQL('pgsql');
      $PgOverlap->map(OverlapOwner::class)->load([$Owner], ['Targets']);
      $MyOverlap = new RecordingSQL('mysql');
      $MyOverlap->map(OverlapOwner::class)->load([$Owner], ['Targets']);
      $SqOverlap = new RecordingSQL('sqlite');
      $SqOverlap->map(OverlapOwner::class)->load([$Owner], ['Targets']);

      yield assert(
         assertion: ($PgOverlap->queries[0] ?? null)
               === 'SELECT "r3ov"."id", "r3ov"."name", "r3ov"."links"."owner_id" AS "__orm_local" FROM "r3ov" JOIN "r3ov"."links" ON "r3ov"."id" = "r3ov"."links"."target_id" WHERE "r3ov"."links"."owner_id" IN ($1) ORDER BY "r3ov"."links"."pos" ASC, "r3ov"."name" DESC'
            && ($MyOverlap->queries[0] ?? null)
               === 'SELECT `r3ov`.`id`, `r3ov`.`name`, `r3ov`.`links`.`owner_id` AS `__orm_local` FROM `r3ov` JOIN `r3ov`.`links` ON `r3ov`.`id` = `r3ov`.`links`.`target_id` WHERE `r3ov`.`links`.`owner_id` IN (?) ORDER BY `r3ov`.`links`.`pos` ASC, `r3ov`.`name` DESC'
            && ($SqOverlap->queries[0] ?? null)
               === 'SELECT "r3ov"."id", "r3ov"."name", "r3ov"."links"."owner_id" AS "__orm_local" FROM "r3ov" JOIN "r3ov"."links" ON "r3ov"."id" = "r3ov"."links"."target_id" WHERE "r3ov"."links"."owner_id" IN (?1) ORDER BY "r3ov"."links"."pos" ASC, "r3ov"."name" DESC',
         description: 'REPO-21: BelongsToMany pivot column whose schema matches the target table name compiles ORDER BY on every dialect'
      );

      // # 3. End-to-end live SQLite
      if (extension_loaded('sqlite3')) {
         // @ REPO-21 live SQLite with attached schema `r3ov` matching target table `main.r3ov`
         $OverlapDB = new SQL(['driver' => 'sqlite', 'database' => ':memory:']);
         $OverlapDB->await($OverlapDB->query("ATTACH DATABASE ':memory:' AS r3ov"));
         $OverlapDB->await($OverlapDB->query('CREATE TABLE r3ov_owner (id INTEGER PRIMARY KEY)'));
         $OverlapDB->await($OverlapDB->query('CREATE TABLE r3ov (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'));
         $OverlapDB->await($OverlapDB->query('CREATE TABLE r3ov.links (owner_id INTEGER, target_id INTEGER, pos INTEGER)'));
         $OverlapDB->await($OverlapDB->query('INSERT INTO r3ov_owner (id) VALUES (1)'));
         $OverlapDB->await($OverlapDB->query("INSERT INTO r3ov (id, name) VALUES (10, 'Alpha'), (20, 'Beta'), (30, 'Gamma')"));
         $OverlapDB->await($OverlapDB->query('INSERT INTO r3ov.links (owner_id, target_id, pos) VALUES (1, 10, 2), (1, 20, 1), (1, 30, 2)'));
         $LiveOwner = new OverlapOwner;
         $LiveOwner->id = 1;
         $OverlapRepo = $OverlapDB->map(OverlapOwner::class);
         $Ops = $OverlapRepo->load([$LiveOwner], ['Targets']);
         $Op = $OverlapDB->await($Ops['Targets']);
         $OverlapRepo->attach([$LiveOwner], 'Targets', $Op);

         yield assert(
            assertion: count($LiveOwner->Targets) === 3
               && $LiveOwner->Targets[0]->id === 20
               && $LiveOwner->Targets[1]->id === 30
               && $LiveOwner->Targets[2]->id === 10,
            description: 'REPO-21 live SQLite: BelongsToMany with pivot schema matching target table name orders by pivot then target column'
         );

         require_once __DIR__ . '/0.ordered.php';
         yield from OrderedScenario::run(
            new SQL(['driver' => 'sqlite', 'database' => ':memory:']),
            'sqlite'
         );
      }
   }
);
