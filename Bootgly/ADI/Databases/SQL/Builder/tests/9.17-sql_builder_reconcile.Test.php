<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\Reconcile;


use function assert;
use function str_contains;
use function str_ends_with;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;


return new Test(
   description: 'Database: SQL builder limits an upsert to chosen columns, expressions or nothing',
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

      $Id = new Identifier('id');
      $Name = new Identifier('name');
      $insert = static fn (object $Dialect): Builder => new Builder($Dialect)
         ->table(new Identifier('t'))
         ->insert()
         ->set($Id, 1)
         ->set($Name, 'Ada')
         ->set(new Identifier('hits'), 5);
      $Hits = new Expression('t.hits + ?', [2]);

      foreach ([[new PostgreSQL, '$'], [new SQLite, '?']] as [$Dialect, $mark]) {
         $Query = $insert($Dialect)
            ->reconcile([$Name, 'hits' => $Hits], [$Id], new Expression('live = true'))
            ->compile();

         yield assert(
            assertion: $Query->SQL === "INSERT INTO \"t\" (\"id\", \"name\", \"hits\") VALUES ({$mark}1, {$mark}2, {$mark}3)"
               . " ON CONFLICT (\"id\") WHERE live = true DO UPDATE SET \"name\" = EXCLUDED.\"name\", \"hits\" = t.hits + {$mark}4"
               && $Query->parameters === [1, 'Ada', 5, 2],
            description: 'Chosen columns, a bound expression and a partial index compile in text order'
         );

         yield assert(
            assertion: $refuse(static fn () => $insert($Dialect)->reconcile([$Name], [$Id], new Expression('live = ?', [true])))
               === 'SQL conflict predicate cannot have bound values: write them in its text.',
            description: 'A conflict predicate with values, which finds no partial index, is refused'
         );

         yield assert(
            assertion: str_ends_with($insert($Dialect)->reconcile([], [$Id])->compile()->SQL, ' ON CONFLICT ("id") DO NOTHING')
               && str_ends_with($insert($Dialect)->reconcile([])->compile()->SQL, ' ON CONFLICT DO NOTHING'),
            description: 'An empty list does nothing, with a target or on any unique key'
         );
      }

      $Query = $insert(new MySQL)->reconcile([$Name, 'hits' => $Hits])->compile();

      yield assert(
         assertion: str_ends_with($Query->SQL, ' ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `hits` = t.hits + ?')
            && $Query->parameters === [1, 'Ada', 5, 2]
            && str_ends_with($insert(new MySQL)->reconcile([])->compile()->SQL, ' ON DUPLICATE KEY UPDATE `id` = `id`')
            && str_ends_with($insert(new SQLite)->reconcile([$Name])->compile()->SQL, ' ON CONFLICT DO UPDATE SET "name" = EXCLUDED."name"'),
         description: 'MySQL answers any unique key, and SQLite may'
      );

      yield assert(
         assertion: str_ends_with(
            $insert(new PostgreSQL)->reconcile(['hits' => new Expression("(t.doc ? 'a')::int")], [$Id])->compile()->SQL,
            " DO UPDATE SET \"hits\" = (t.doc ? 'a')::int"
         ),
         description: 'An update with no values keeps its exact text'
      );

      yield assert(
         assertion: new Builder()->table(new Identifier('t'))->set($Id, 1)->reconcile([])->compile()->SQL
            === 'INSERT INTO "t" ("id") VALUES ($1) ON CONFLICT DO NOTHING',
         description: 'reconcile() makes the statement an insert'
      );

      $parameters = [];

      yield assert(
         assertion: str_contains($refuse(static fn () => $insert(new MySQL)->reconcile([$Name], [$Id])), 'any unique key')
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile([$Name], [$Id])->compile(new MySQL)) !== ''
            && $refuse(static function () use (&$parameters): void {
               new MySQL()->reconcile([], ['`id`'], [], null, $parameters);
            }) !== ''
            && $refuse(static function () use (&$parameters): void {
               new MySQL()->reconcile(['`id`' => [1]], [], [], 'live', $parameters);
            }) !== '',
         description: 'MySQL refuses a conflict target by name, at the call and in a replay'
      );

      yield assert(
         assertion: $refuse(static fn () => $insert(new PostgreSQL)->reconcile([$Name])) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile([$Name], [])) !== ''
            && $refuse(static fn () => $insert(new SQLite)->reconcile([], null, new Expression('live'))) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile([$Hits], [$Id])) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile([new Expression('hits')], [$Id])) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile(['hits' => $Name], [$Id])) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile([$Name, 'name' => $Hits], [$Id])) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->upsert($Id)->reconcile([], [$Id])) !== ''
            && $refuse(static fn () => $insert(new PostgreSQL)->reconcile([], [$Id])->upsert($Id)) !== '',
         description: 'An update with no target on PostgreSQL and every malformed list are refused at the call'
      );
   }
);
