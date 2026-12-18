<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Repository\Tests\LiteralMatch;


use function array_map;
use function assert;
use function extension_loaded;
use function sort;
use function str_contains;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Model;
use Bootgly\ADI\Databases\SQL\Model\Column;
use Bootgly\ADI\Databases\SQL\Model\Key;
use Bootgly\ADI\Databases\SQL\Model\Table;
use Bootgly\ADI\Databases\SQL\Repository\Selection;


#[Table('catalog_items')]
class CatalogItem
{
   // * Config
   // ...

   // * Data
   #[Key]
   public null|int $id = null;
   #[Column]
   public string $title = '';

   // * Metadata
   // ...
}


return new Test(
   description: 'Database: SQL ORM Selection::match() forwards all literal Matches modes across dialects and executes on SQLite',
   test: function () {
      $Model = Model::reflect(CatalogItem::class);

      // # Selection::match() compilation and count() across all 3 dialects
      $dialects = [
         'pgsql' => [
            new PostgreSQL,
            '"title" LIKE $1 ESCAPE \'!\'',
            '"title" ILIKE $1 ESCAPE \'!\'',
         ],
         'mysql' => [
            new MySQL,
            '`title` LIKE ? ESCAPE \'!\'',
            'LOWER(`title`) LIKE LOWER(?) ESCAPE \'!\'',
         ],
         'sqlite' => [
            new SQLite,
            '"title" LIKE ?1 ESCAPE \'!\'',
            'LOWER("title") LIKE LOWER(?1) ESCAPE \'!\'',
         ],
      ];

      $modes = [
         [Matches::Contains, false, '%50!%!_!!a\\b%'],
         [Matches::ContainsInsensitive, true, '%50!%!_!!a\\b%'],
         [Matches::StartsWith, false, '50!%!_!!a\\b%'],
         [Matches::StartsWithInsensitive, true, '50!%!_!!a\\b%'],
         [Matches::EndsWith, false, '%50!%!_!!a\\b'],
         [Matches::EndsWithInsensitive, true, '%50!%!_!!a\\b'],
      ];

      foreach ($dialects as $label => [$Dialect, $sensitive, $insensitive]) {
         foreach ($modes as [$Match, $ci, $expectedParam]) {
            $Selection = (new Selection($Model, $Dialect))
               ->match(new Identifier('title'), '50%_!a\\b', $Match);
            $Query = $Selection->compile();
            $Count = $Selection->count();
            $predicate = $ci ? $insensitive : $sensitive;

            yield assert(
               assertion: $Query->parameters === [$expectedParam]
                  && $Count->parameters === [$expectedParam]
                  && str_contains($Query->SQL, "WHERE {$predicate}")
                  && str_contains($Count->SQL, "WHERE {$predicate}"),
               description: "Selection::match() forwards Matches::{$Match->name} for {$label} compile() and count()"
            );
         }
      }

      // # Live SQLite execution via Repository (default + PRAGMA case_sensitive_like = ON)
      if (extension_loaded('sqlite3')) {
         $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
         $Database->await($Database->query('CREATE TABLE catalog_items (id INTEGER PRIMARY KEY, title TEXT NOT NULL)'));

         $Insert = $Database->table(new Identifier('catalog_items'))
            ->insert()
            ->set(
               new Identifier('title'),
               '50% discount',
               '50 dollars',
               'unit_test',
               'unitXtest',
               'dir\\file',
               'DirFile',
               'alert!now',
               'alertXnow',
               'Hello World',
               'hello world',
               'ABC%off',
               'abcXoff'
            );
         $Database->await($Database->query($Insert));

         $Repository = $Database->map(CatalogItem::class);

         $fetch = static function (string $needle, Matches $Match) use ($Database, $Repository): array {
            $Selection = $Repository->select()->match(new Identifier('title'), $needle, $Match);
            $Operation = $Repository->fetch($Selection);
            $Database->await($Operation);

            $titles = array_map(static fn (array $row): string => (string) $row['title'], $Operation->rows);
            sort($titles);

            return $titles;
         };

         yield assert(
            assertion: $fetch('50%', Matches::StartsWith) === ['50% discount']
               && $fetch('unit_test', Matches::Contains) === ['unit_test']
               && $fetch('dir\\file', Matches::EndsWith) === ['dir\\file']
               && $fetch('alert!now', Matches::Contains) === ['alert!now']
               && $fetch('50% DISCOUNT', Matches::ContainsInsensitive) === ['50% discount'],
            description: 'ORM Repository executes literal Selection::match() queries accurately on live SQLite'
         );

         $Database->await($Database->query('PRAGMA case_sensitive_like = ON'));

         yield assert(
            assertion: $fetch('hello', Matches::Contains) === ['hello world']
               && $fetch('hello', Matches::ContainsInsensitive) === ['Hello World', 'hello world']
               && $fetch('abc%off', Matches::ContainsInsensitive) === ['ABC%off']
               && $fetch('50%', Matches::StartsWith) === ['50% discount']
               && $fetch('unit_test', Matches::Contains) === ['unit_test']
               && $fetch('dir\\file', Matches::EndsWith) === ['dir\\file']
               && $fetch('alert!now', Matches::Contains) === ['alert!now'],
            description: 'ORM Repository literal Selection::match() stays accurate under SQLite PRAGMA case_sensitive_like = ON'
         );
      }
   }
);
