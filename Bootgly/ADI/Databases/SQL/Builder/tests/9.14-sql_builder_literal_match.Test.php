<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\LiteralMatch;


use function array_map;
use function assert;
use function extension_loaded;
use function json_encode;
use function sort;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;


enum Tables: string
{
   case Items = 'items';
}

enum Columns: string
{
   case Id = 'id';
   case Name = 'name';
}


return new Test(
   description: 'Database: SQL builder compiles and executes literal LIKE matching across PostgreSQL, MySQL and SQLite',
   test: function () {
      $value = '50%_!a\\b';
      $escaped = '50!%!_!!a\\b';

      // # PostgreSQL — all 6 literal modes (ESCAPE '!') + unchanged raw modes
      $pgCases = [
         [Matches::Contains, '"name" LIKE $1 ESCAPE \'!\'', "%{$escaped}%"],
         [Matches::ContainsInsensitive, '"name" ILIKE $1 ESCAPE \'!\'', "%{$escaped}%"],
         [Matches::StartsWith, '"name" LIKE $1 ESCAPE \'!\'', "{$escaped}%"],
         [Matches::StartsWithInsensitive, '"name" ILIKE $1 ESCAPE \'!\'', "{$escaped}%"],
         [Matches::EndsWith, '"name" LIKE $1 ESCAPE \'!\'', "%{$escaped}"],
         [Matches::EndsWithInsensitive, '"name" ILIKE $1 ESCAPE \'!\'', "%{$escaped}"],
         [Matches::Like, '"name" LIKE $1', $value],
         [Matches::Insensitive, '"name" ILIKE $1', $value],
         [Matches::Text, 'to_tsvector(\'simple\', "name") @@ plainto_tsquery(\'simple\', $1)', $value],
      ];

      foreach ($pgCases as [$Match, $predicate, $expectedParam]) {
         $Query = (new Builder(new PostgreSQL))
            ->table(Tables::Items)
            ->select(Columns::Name)
            ->match(Columns::Name, $value, $Match)
            ->compile();

         yield assert(
            assertion: $Query->SQL === "SELECT \"name\" FROM \"items\" WHERE {$predicate}"
               && $Query->parameters === [$expectedParam],
            description: "PostgreSQL compiles Matches::{$Match->name} with exact ESCAPE '!' SQL and bound parameter"
         );
      }

      // # MySQL — all 6 literal modes (ESCAPE '!' + LOWER() for insensitive) + unchanged raw modes
      $mysqlCases = [
         [Matches::Contains, '`name` LIKE ? ESCAPE \'!\'', "%{$escaped}%"],
         [Matches::ContainsInsensitive, 'LOWER(`name`) LIKE LOWER(?) ESCAPE \'!\'', "%{$escaped}%"],
         [Matches::StartsWith, '`name` LIKE ? ESCAPE \'!\'', "{$escaped}%"],
         [Matches::StartsWithInsensitive, 'LOWER(`name`) LIKE LOWER(?) ESCAPE \'!\'', "{$escaped}%"],
         [Matches::EndsWith, '`name` LIKE ? ESCAPE \'!\'', "%{$escaped}"],
         [Matches::EndsWithInsensitive, 'LOWER(`name`) LIKE LOWER(?) ESCAPE \'!\'', "%{$escaped}"],
         [Matches::Like, '`name` LIKE ?', $value],
         [Matches::Insensitive, 'LOWER(`name`) LIKE LOWER(?)', $value],
         [Matches::Text, 'MATCH (`name`) AGAINST (? IN NATURAL LANGUAGE MODE)', $value],
      ];

      foreach ($mysqlCases as [$Match, $predicate, $expectedParam]) {
         $Query = (new Builder(new MySQL))
            ->table(Tables::Items)
            ->select(Columns::Name)
            ->match(Columns::Name, $value, $Match)
            ->compile();

         yield assert(
            assertion: $Query->SQL === "SELECT `name` FROM `items` WHERE {$predicate}"
               && $Query->parameters === [$expectedParam],
            description: "MySQL compiles Matches::{$Match->name} with exact ESCAPE '!' SQL and bound parameter"
         );
      }

      // # SQLite — all 6 literal modes (ESCAPE '!' + LOWER() for insensitive) + unchanged raw modes
      $sqliteCases = [
         [Matches::Contains, '"name" LIKE ?1 ESCAPE \'!\'', "%{$escaped}%"],
         [Matches::ContainsInsensitive, 'LOWER("name") LIKE LOWER(?1) ESCAPE \'!\'', "%{$escaped}%"],
         [Matches::StartsWith, '"name" LIKE ?1 ESCAPE \'!\'', "{$escaped}%"],
         [Matches::StartsWithInsensitive, 'LOWER("name") LIKE LOWER(?1) ESCAPE \'!\'', "{$escaped}%"],
         [Matches::EndsWith, '"name" LIKE ?1 ESCAPE \'!\'', "%{$escaped}"],
         [Matches::EndsWithInsensitive, 'LOWER("name") LIKE LOWER(?1) ESCAPE \'!\'', "%{$escaped}"],
         [Matches::Like, '"name" LIKE ?1', $value],
         [Matches::Insensitive, '"name" LIKE ?1 COLLATE NOCASE', $value],
         [Matches::Text, '"name" MATCH ?1', $value],
      ];

      foreach ($sqliteCases as [$Match, $predicate, $expectedParam]) {
         $Query = (new Builder(new SQLite))
            ->table(Tables::Items)
            ->select(Columns::Name)
            ->match(Columns::Name, $value, $Match)
            ->compile();

         yield assert(
            assertion: $Query->SQL === "SELECT \"name\" FROM \"items\" WHERE {$predicate}"
               && $Query->parameters === [$expectedParam],
            description: "SQLite compiles Matches::{$Match->name} with exact ESCAPE '!' SQL and bound parameter"
         );
      }

      // # Compile-time dialect replay never double-escapes bound values
      $Shared = (new Builder)
         ->table(Tables::Items)
         ->select(Columns::Name)
         ->match(Columns::Name, '50%!', Matches::Contains)
         ->or
         ->nest(static function (Builder $Group): void {
            $Group
               ->match(Columns::Name, 'a\\b', Matches::StartsWithInsensitive)
               ->and
               ->match(Columns::Name, 'x_y!', Matches::EndsWith);
         });

      $PG = $Shared->compile();
      $MY = $Shared->compile(new MySQL);
      $SL = $Shared->compile(new SQLite);

      yield assert(
         assertion: $PG->SQL === 'SELECT "name" FROM "items" WHERE "name" LIKE $1 ESCAPE \'!\' OR ("name" ILIKE $2 ESCAPE \'!\' AND "name" LIKE $3 ESCAPE \'!\')'
            && $PG->parameters === ['%50!%!!%', 'a\\b%', '%x!_y!!']
            && $MY->SQL === 'SELECT `name` FROM `items` WHERE `name` LIKE ? ESCAPE \'!\' OR (LOWER(`name`) LIKE LOWER(?) ESCAPE \'!\' AND `name` LIKE ? ESCAPE \'!\')'
            && $MY->parameters === ['%50!%!!%', 'a\\b%', '%x!_y!!']
            && $SL->SQL === 'SELECT "name" FROM "items" WHERE "name" LIKE ?1 ESCAPE \'!\' OR (LOWER("name") LIKE LOWER(?2) ESCAPE \'!\' AND "name" LIKE ?3 ESCAPE \'!\')'
            && $SL->parameters === ['%50!%!!%', 'a\\b%', '%x!_y!!'],
         description: 'Dialect replay with Conjunction and nest() preserves single-pass escaping across all dialects'
      );

      // # Empty strings, injection characters, mutations and non-string refusal
      $Empty = (new Builder)
         ->table(Tables::Items)
         ->select(Columns::Name)
         ->match(Columns::Name, '', Matches::Contains)
         ->and
         ->match(Columns::Name, '', Matches::StartsWith)
         ->and
         ->match(Columns::Name, '', Matches::EndsWith)
         ->compile();

      yield assert(
         assertion: $Empty->parameters === ['%%', '%', '%'],
         description: 'Empty literal match values wrap cleanly into wildcard-only bound parameters'
      );

      $Hostile = (new Builder)
         ->table(Tables::Items)
         ->delete()
         ->match(Columns::Name, "'; DROP TABLE items; -- 100%!", Matches::Contains)
         ->compile();

      yield assert(
         assertion: $Hostile->SQL === 'DELETE FROM "items" WHERE "name" LIKE $1 ESCAPE \'!\''
            && $Hostile->parameters === ["%'; DROP TABLE items; -- 100!%!!%"],
         description: 'Literal match binds hostile input as a parameter and works in DELETE statements'
      );

      $refused = false;

      try {
         (new Builder)
            ->table(Tables::Items)
            ->match(Columns::Name, 50, Matches::Contains);
      }
      catch (InvalidArgumentException) {
         $refused = true;
      }

      yield assert(
         assertion: $refused,
         description: 'Literal match refuses non-string values with InvalidArgumentException'
      );

      // # Live SQLite execution proving %, _, \, ! and case-sensitive/insensitive literal matching
      //   under both default mode and PRAGMA case_sensitive_like = ON
      if (extension_loaded('sqlite3')) {
         $Database = new SQL(['driver' => 'sqlite', 'database' => ':memory:', 'pool' => ['min' => 0, 'max' => 1]]);
         $Database->await($Database->query('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'));

         $seed = [
            '50% off',
            '50 dollars',
            'a 50\\% sign',
            '50!% bang',
            'prefix 50% off',
            'save 50%',
            'first_last',
            'firstXlast',
            'a\\b',
            'ab',
            'path\\to\\file\\',
            'bang!',
            'bang',
            'Hello World',
            'hello world',
            'ABC%off',
            'abcXoff',
         ];

         $Insert = $Database->table(new Identifier('items'))
            ->insert()
            ->set(new Identifier('name'), ...$seed);
         $Database->await($Database->query($Insert));

         /**
          * Run one match() query against live SQLite and return sorted names.
          *
          * @return array<int,string>
          */
         $find = static function (string $needle, Matches $Match) use ($Database): array {
            $Query = $Database->table(new Identifier('items'))
               ->select(new Identifier('name'))
               ->match(new Identifier('name'), $needle, $Match);
            $Operation = $Database->query($Query);
            $Database->await($Operation);

            $rows = array_map(static fn (array $row): string => (string) $row['name'], $Operation->rows);
            sort($rows);

            return $rows;
         };

         // ## Default SQLite mode (case_sensitive_like = OFF)
         $percent = $find('50%', Matches::Contains);
         $percentJson = json_encode($percent);

         yield assert(
            assertion: $percent === ['50% off', 'prefix 50% off', 'save 50%'],
            description: "SQLite live Contains('50%') matches only literal 50%, got: {$percentJson}"
         );

         $slashPercent = $find('50\\%', Matches::Contains);
         $slashPercentJson = json_encode($slashPercent);

         yield assert(
            assertion: $slashPercent === ['a 50\\% sign'],
            description: "SQLite live Contains('50\\%') matches only literal backslash+percent, got: {$slashPercentJson}"
         );

         $bangPercent = $find('50!%', Matches::Contains);
         $bangPercentJson = json_encode($bangPercent);

         yield assert(
            assertion: $bangPercent === ['50!% bang'],
            description: "SQLite live Contains('50!%') matches only literal bang+percent, got: {$bangPercentJson}"
         );

         $underscore = $find('first_last', Matches::Contains);
         $underscoreJson = json_encode($underscore);

         yield assert(
            assertion: $underscore === ['first_last'],
            description: "SQLite live Contains('first_last') matches only literal underscore, got: {$underscoreJson}"
         );

         $backslash = $find('a\\b', Matches::Contains);
         $backslashJson = json_encode($backslash);

         yield assert(
            assertion: $backslash === ['a\\b'],
            description: "SQLite live Contains('a\\b') matches only literal backslash, got: {$backslashJson}"
         );

         $trailingSlash = $find('file\\', Matches::EndsWith);
         $trailingSlashJson = json_encode($trailingSlash);

         yield assert(
            assertion: $trailingSlash === ['path\\to\\file\\'],
            description: "SQLite live EndsWith('file\\') matches trailing backslash literally, got: {$trailingSlashJson}"
         );

         $trailingBang = $find('bang!', Matches::EndsWith);
         $trailingBangJson = json_encode($trailingBang);

         yield assert(
            assertion: $trailingBang === ['bang!'],
            description: "SQLite live EndsWith('bang!') matches trailing exclamation mark without escaping wildcard, got: {$trailingBangJson}"
         );

         $starts = $find('50%', Matches::StartsWith);
         $ends = $find('50%', Matches::EndsWith);

         yield assert(
            assertion: $starts === ['50% off'] && $ends === ['save 50%'],
            description: 'SQLite live StartsWith and EndsWith anchor literal % correctly'
         );

         $containsCI = $find('hello', Matches::ContainsInsensitive);
         $startsCI = $find('hello', Matches::StartsWithInsensitive);
         $endsCI = $find('world', Matches::EndsWithInsensitive);

         yield assert(
            assertion: $containsCI === ['Hello World', 'hello world']
               && $startsCI === ['Hello World', 'hello world']
               && $endsCI === ['Hello World', 'hello world'],
            description: 'SQLite live case-insensitive literal modes match mixed-case rows'
         );

         // ? Backward compatibility: Matches::Like keeps % as a wildcard
         $wildcard = $find('50%', Matches::Like);

         yield assert(
            assertion: $wildcard === ['50 dollars', '50!% bang', '50% off'],
            description: 'SQLite live Matches::Like retains wildcard % semantics'
         );

         // ## SQLite with PRAGMA case_sensitive_like = ON
         $Database->await($Database->query('PRAGMA case_sensitive_like = ON'));

         $sensitiveHello = $find('hello', Matches::Contains);
         $insensitiveHello = $find('hello', Matches::ContainsInsensitive);
         $insensitiveStarts = $find('HELLO', Matches::StartsWithInsensitive);
         $insensitiveEnds = $find('WORLD', Matches::EndsWithInsensitive);
         $insensitivePercent = $find('abc%off', Matches::ContainsInsensitive);
         $csPercent = $find('50%', Matches::Contains);
         $csUnderscore = $find('first_last', Matches::Contains);
         $csBackslash = $find('a\\b', Matches::Contains);
         $csBang = $find('bang!', Matches::Contains);

         yield assert(
            assertion: $sensitiveHello === ['hello world'],
            description: 'SQLite PRAGMA case_sensitive_like = ON: Matches::Contains("hello") matches lowercase only and excludes "Hello World"'
         );

         yield assert(
            assertion: $insensitiveHello === ['Hello World', 'hello world']
               && $insensitiveStarts === ['Hello World', 'hello world']
               && $insensitiveEnds === ['Hello World', 'hello world'],
            description: 'SQLite PRAGMA case_sensitive_like = ON: literal *Insensitive modes match both "Hello World" and "hello world"'
         );

         yield assert(
            assertion: $insensitivePercent === ['ABC%off'],
            description: 'SQLite PRAGMA case_sensitive_like = ON: Matches::ContainsInsensitive("abc%off") matches "ABC%off" and excludes "abcXoff"'
         );

         yield assert(
            assertion: $csPercent === ['50% off', 'prefix 50% off', 'save 50%']
               && $csUnderscore === ['first_last']
               && $csBackslash === ['a\\b']
               && $csBang === ['bang!'],
            description: 'SQLite PRAGMA case_sensitive_like = ON: literal %, _, \\ and ! match only rows containing those literal characters'
         );
      }
   }
);
