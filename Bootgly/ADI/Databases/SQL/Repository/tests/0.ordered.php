<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Repository\Tests\OrderedLive;


use function array_map;
use function assert;
use function count;
use Generator;
use RuntimeException;

use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;
use Bootgly\ADI\Databases\SQL\Model\Auxiliaries\Relations;
use Bootgly\ADI\Databases\SQL\Model\Column;
use Bootgly\ADI\Databases\SQL\Model\Key;
use Bootgly\ADI\Databases\SQL\Model\Relation;
use Bootgly\ADI\Databases\SQL\Model\Table;
use Bootgly\ADI\Databases\SQL\Repository\LazyCollection;
use Bootgly\ADI\Databases\SQL\Repository\LazyReference;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Keys;
use Bootgly\ADI\Databases\SQL\Schema\Auxiliaries\Types;
use Bootgly\ADI\Databases\SQL\Schema\Blueprint;


#[Table('v160_8b_users')]
class Author
{
   #[Key]
   public null|int $id = null;
   #[Column]
   public string $name = '';
   /** @var array<int,Article> */
   #[Relation(
      Relations::HasMany,
      Article::class,
      'id',
      'author_id',
      order: [
         'pinnedRank' => [Orders::Asc, Nulls::Last],
         'id' => Orders::Desc,
      ]
   )]
   public array $Articles = [];
   #[Relation(
      Relations::HasOne,
      Article::class,
      'id',
      'author_id',
      order: [
         'pinnedRank' => [Orders::Asc, Nulls::Last],
         'id' => Orders::Desc,
      ]
   )]
   public null|Article $Featured = null;
   /** @var array<int,Topic> */
   #[Relation(
      Relations::BelongsToMany,
      Topic::class,
      'id',
      'id',
      table: 'v160_8b_author_topics',
      pivotLocal: 'author_id',
      pivotForeign: 'topic_id',
      order: [
         'v160_8b_author_topics.position' => Orders::Asc,
         'sortOrder' => Orders::Desc,
      ]
   )]
   public array $Topics = [];
}

#[Table('v160_8b_users')]
class LazyAuthor
{
   #[Key]
   public null|int $id = null;
   #[Column]
   public string $name = '';
   #[Relation(
      Relations::HasMany,
      Article::class,
      'id',
      'author_id',
      lazy: true,
      order: [
         'pinnedRank' => [Orders::Asc, Nulls::Last],
         'id' => Orders::Desc,
      ]
   )]
   public LazyCollection $Articles;
   #[Relation(
      Relations::HasOne,
      Article::class,
      'id',
      'author_id',
      lazy: true,
      order: [
         'pinnedRank' => [Orders::Asc, Nulls::Last],
         'id' => Orders::Desc,
      ]
   )]
   public LazyReference $Featured;
   #[Relation(
      Relations::BelongsToMany,
      Topic::class,
      'id',
      'id',
      table: 'v160_8b_author_topics',
      pivotLocal: 'author_id',
      pivotForeign: 'topic_id',
      lazy: true,
      order: [
         'v160_8b_author_topics.position' => Orders::Asc,
         'sortOrder' => Orders::Desc,
      ]
   )]
   public LazyCollection $Topics;
}

#[Table('v160_8b_articles')]
class Article
{
   #[Key]
   public null|int $id = null;
   #[Column('author_id')]
   public int $author = 0;
   #[Column('pinned_rank')]
   public null|int $pinnedRank = null;
   #[Column]
   public string $title = '';
}

#[Table('v160_8b_topics')]
class Topic
{
   #[Key]
   public null|int $id = null;
   #[Column('sort_order')]
   public int $sortOrder = 0;
   #[Column]
   public string $label = '';
}


/**
 * Shared live scenario proving ordered relations across eager, explicit and
 * lazy loads on PostgreSQL, MySQL and SQLite.
 */
class OrderedScenario
{
   public static function run (SQL $Database, string $driver): Generator
   {
      $Schema = $Database->structure();
      $tables = ['v160_8b_author_topics', 'v160_8b_articles', 'v160_8b_topics', 'v160_8b_users'];

      $run = static function (string|Query $query) use ($Database): void {
         $Database->await($Database->query($query));
      };

      // @ Serialize concurrent runs sharing fixed attribute table names on one server (REPO-20).
      $locked = false;

      if ($driver === 'pgsql') {
         $run('SELECT pg_advisory_lock(712023)');
         $locked = true;
      }
      else if ($driver === 'mysql') {
         $Operation = $Database->await($Database->query("SELECT GET_LOCK('bootgly_test_v160_8b', 30) AS locked"));
         $rows = $Operation->Result?->rows ?? [];

         if ((int) ($rows[0]['locked'] ?? 0) !== 1) {
            throw new RuntimeException('Could not acquire MySQL advisory lock bootgly_test_v160_8b.');
         }

         $locked = true;
      }

      try {
         foreach ($tables as $table) {
            $run($Schema->drop($table));
         }

         $run($Schema->create('v160_8b_users', static function (Blueprint $Table): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('name', Types::String)->limit(80);
         }));
         $run($Schema->create('v160_8b_articles', static function (Blueprint $Table): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('author_id', Types::Integer);
            $Table->add('pinned_rank', Types::Integer)->nullable = true;
            $Table->add('title', Types::String)->limit(120);
         }));
         $run($Schema->create('v160_8b_topics', static function (Blueprint $Table): void {
            $Table->add('id', Types::Integer)->constrain(Keys::Primary);
            $Table->add('sort_order', Types::Integer);
            $Table->add('label', Types::String)->limit(80);
         }));
         $run($Schema->create('v160_8b_author_topics', static function (Blueprint $Table): void {
            $Table->add('author_id', Types::Integer);
            $Table->add('topic_id', Types::Integer);
            $Table->add('position', Types::Integer);
            $Table->constrain(Keys::Primary, ['author_id', 'topic_id']);
         }));

         // ! Insert rows deliberately out of target order, including NULLs and ties
         $run("INSERT INTO v160_8b_users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
         $run(
            'INSERT INTO v160_8b_articles (id, author_id, pinned_rank, title) VALUES '
            . "(10, 1, NULL, 'unpinned-low'), "
            . "(20, 1, 2, 'rank-2'), "
            . "(30, 1, NULL, 'unpinned-high'), "
            . "(40, 1, 1, 'rank-1-low'), "
            . "(50, 1, 1, 'rank-1-high'), "
            . "(60, 2, NULL, 'grace-unpinned'), "
            . "(70, 2, 3, 'grace-rank-3')"
         );
         $run(
            'INSERT INTO v160_8b_topics (id, sort_order, label) VALUES '
            . "(100, 10, 'sql'), "
            . "(200, 50, 'http'), "
            . "(300, 30, 'cli'), "
            . "(400, 90, 'tcp')"
         );
         $run(
            'INSERT INTO v160_8b_author_topics (author_id, topic_id, position) VALUES '
            . '(1, 100, 2), '
            . '(1, 300, 1), '
            . '(1, 200, 1), '
            . '(1, 400, 3), '
            . '(2, 100, 5), '
            . '(2, 400, 1)'
         );

         $expectedAdaArticles = [50, 40, 20, 30, 10];
         $expectedGraceArticles = [70, 60];
         // ! Ada pivot order: pos 1 -> sort_order DESC => 200 (50), 300 (30); pos 2 => 100; pos 3 => 400
         $expectedAdaTopics = [200, 300, 100, 400];
         $expectedGraceTopics = [400, 100];

         // # 1. Eager loading via Selection::load() with Awaiting bridge
         $Repository = $Database->map(Author::class, Awaiting: $Database);
         $Selection = $Repository->select()
            ->order(Orders::Asc, new Identifier('id'))
            ->load('Articles', 'Featured', 'Topics');
         /** @var array<int,Author> $Authors */
         $Authors = $Repository->hydrate($Database->await($Repository->fetch($Selection)))->entities;

         $adaIds = array_map(static fn (Article $Item): null|int => $Item->id, $Authors[0]->Articles);
         $graceIds = array_map(static fn (Article $Item): null|int => $Item->id, $Authors[1]->Articles);
         $adaTopics = array_map(static fn (Topic $Item): null|int => $Item->id, $Authors[0]->Topics);
         $graceTopics = array_map(static fn (Topic $Item): null|int => $Item->id, $Authors[1]->Topics);

         yield assert(
            assertion: count($Authors) === 2
               && $adaIds === $expectedAdaArticles
               && $graceIds === $expectedGraceArticles
               && $Authors[0]->Featured?->id === 50
               && $Authors[1]->Featured?->id === 70
               && $adaTopics === $expectedAdaTopics
               && $graceTopics === $expectedGraceTopics,
            description: "{$driver}: eager Selection::load() returns ordered HasMany (with Nulls::Last), deterministic HasOne and pivot+target ordered BelongsToMany"
         );

         // # 2. Deferred Selection::load() without Awaiting bridge + Explicit Repository::load()
         $DeferredRepo = $Database->map(Author::class);
         $DeferredSelection = $DeferredRepo->select()
            ->order(Orders::Asc, new Identifier('id'))
            ->load('Articles', 'Featured', 'Topics');
         $DeferredMapped = $DeferredRepo->hydrate($Database->await($DeferredRepo->fetch($DeferredSelection)));
         /** @var array<int,Author> $DeferredAuthors */
         $DeferredAuthors = $DeferredMapped->entities;
         foreach ($DeferredMapped->loads as $relation => $Operation) {
            $DeferredRepo->attach($DeferredAuthors, $relation, $Database->await($Operation));
         }

         yield assert(
            assertion: array_map(static fn (Article $Item): null|int => $Item->id, $DeferredAuthors[0]->Articles) === $expectedAdaArticles
               && array_map(static fn (Article $Item): null|int => $Item->id, $DeferredAuthors[1]->Articles) === $expectedGraceArticles
               && $DeferredAuthors[0]->Featured?->id === 50
               && $DeferredAuthors[1]->Featured?->id === 70
               && array_map(static fn (Topic $Item): null|int => $Item->id, $DeferredAuthors[0]->Topics) === $expectedAdaTopics
               && array_map(static fn (Topic $Item): null|int => $Item->id, $DeferredAuthors[1]->Topics) === $expectedGraceTopics,
            description: "{$driver}: deferred Selection::load() returns the same ordered relations"
         );

         $ExplicitRepo = $Database->map(Author::class);
         $PlainSelection = $ExplicitRepo->select()->order(Orders::Asc, new Identifier('id'));
         /** @var array<int,Author> $PlainAuthors */
         $PlainAuthors = $ExplicitRepo->hydrate($Database->await($ExplicitRepo->fetch($PlainSelection)))->entities;
         $Operations = $ExplicitRepo->load($PlainAuthors, ['Articles', 'Featured', 'Topics']);
         foreach ($Operations as $relation => $Operation) {
            $ExplicitRepo->attach($PlainAuthors, $relation, $Database->await($Operation));
         }

         yield assert(
            assertion: array_map(static fn (Article $Item): null|int => $Item->id, $PlainAuthors[0]->Articles) === $expectedAdaArticles
               && array_map(static fn (Article $Item): null|int => $Item->id, $PlainAuthors[1]->Articles) === $expectedGraceArticles
               && $PlainAuthors[0]->Featured?->id === 50
               && $PlainAuthors[1]->Featured?->id === 70
               && array_map(static fn (Topic $Item): null|int => $Item->id, $PlainAuthors[0]->Topics) === $expectedAdaTopics
               && array_map(static fn (Topic $Item): null|int => $Item->id, $PlainAuthors[1]->Topics) === $expectedGraceTopics,
            description: "{$driver}: explicit Repository::load() + attach() returns the same ordered relations"
         );

         // # 3. Lazy loading via LazyCollection & LazyReference
         $LazyRepo = $Database->map(LazyAuthor::class, Awaiting: $Database);
         $LazySelection = $LazyRepo->select()->order(Orders::Asc, new Identifier('id'));
         /** @var array<int,LazyAuthor> $LazyAuthors */
         $LazyAuthors = $LazyRepo->hydrate($Database->await($LazyRepo->fetch($LazySelection)))->entities;

         /** @var array<int,Article> $LazyAdaList */
         $LazyAdaList = $LazyAuthors[0]->Articles->load();
         /** @var array<int,Article> $LazyGraceList */
         $LazyGraceList = $LazyAuthors[1]->Articles->load();
         $lazyAdaArticles = array_map(static fn (Article $Item): null|int => $Item->id, $LazyAdaList);
         $lazyGraceArticles = array_map(static fn (Article $Item): null|int => $Item->id, $LazyGraceList);
         /** @var null|Article $LazyAdaFeatured */
         $LazyAdaFeatured = $LazyAuthors[0]->Featured->fetch();
         /** @var null|Article $LazyGraceFeatured */
         $LazyGraceFeatured = $LazyAuthors[1]->Featured->fetch();
         /** @var array<int,Topic> $LazyAdaTopicList */
         $LazyAdaTopicList = $LazyAuthors[0]->Topics->load();
         /** @var array<int,Topic> $LazyGraceTopicList */
         $LazyGraceTopicList = $LazyAuthors[1]->Topics->load();
         $lazyAdaTopics = array_map(static fn (Topic $Item): null|int => $Item->id, $LazyAdaTopicList);
         $lazyGraceTopics = array_map(static fn (Topic $Item): null|int => $Item->id, $LazyGraceTopicList);

         yield assert(
            assertion: $lazyAdaArticles === $expectedAdaArticles
               && $lazyGraceArticles === $expectedGraceArticles
               && $LazyAdaFeatured?->id === 50
               && $LazyGraceFeatured?->id === 70
               && $lazyAdaTopics === $expectedAdaTopics
               && $lazyGraceTopics === $expectedGraceTopics,
            description: "{$driver}: lazy LazyCollection and LazyReference load the exact same ordered relations"
         );
      }
      finally {
         foreach ($tables as $table) {
            try {
               $run($Schema->drop($table));
            }
            catch (RuntimeException) {
               // @ Ignore cleanup errors on already-dropped tables.
            }
         }

         if ($locked) {
            try {
               if ($driver === 'pgsql') {
                  $run('SELECT pg_advisory_unlock(712023)');
               }
               else if ($driver === 'mysql') {
                  $run("SELECT RELEASE_LOCK('bootgly_test_v160_8b')");
               }
            }
            catch (RuntimeException) {
               // @ Ignore unlock errors on closed connection.
            }
         }
      }
   }
}
