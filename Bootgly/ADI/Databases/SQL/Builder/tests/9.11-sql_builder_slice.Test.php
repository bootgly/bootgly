<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\Slice;


use const PHP_INT_MAX;
use function array_slice;
use function assert;
use function str_ends_with;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Locks;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;


class Sliced extends PostgreSQL
{
   public function slice (null|int $limited, int $offset): string
   {
      return ' never';
   }
}


return new Test(
   description: 'Database: SQL builder binds row slicing through the dialect',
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

      $compile = static fn (object $Dialect, callable $slice): Query => $slice(
         new Builder($Dialect)->table(new Identifier('t'))->select(new Identifier('id'))
      )->compile();

      // # Offset without limit — the shape two of three dialects reject
      //   Only PostgreSQL's grammar takes OFFSET on its own. The others need a
      //   row count standing in for "everything after n".
      $skip = static fn (Builder $Builder): Builder => $Builder->skip(2);
      $PostgreSQL = $compile(new PostgreSQL, $skip);
      $MySQL = $compile(new MySQL, $skip);
      $SQLite = $compile(new SQLite, $skip);

      yield assert(
         assertion: $PostgreSQL->SQL === 'SELECT "id" FROM "t" OFFSET $1' && $PostgreSQL->parameters === [2],
         description: 'PostgreSQL keeps the standalone OFFSET its grammar accepts'
      );

      yield assert(
         assertion: $MySQL->SQL === 'SELECT `id` FROM `t` LIMIT ? OFFSET ?' && $MySQL->parameters === [PHP_INT_MAX, 2],
         description: 'MySQL gets the largest PHP integer as its row count'
      );

      yield assert(
         assertion: $SQLite->SQL === 'SELECT "id" FROM "t" LIMIT -1 OFFSET ?1' && $SQLite->parameters === [2],
         description: 'SQLite gets the negative row count it reads as unlimited'
      );

      foreach ([$PostgreSQL, $MySQL, $SQLite] as $Skipped) {
         $Next = $Skipped->slice(offset: 4);

         yield assert(
            assertion: $Next->SQL === $Skipped->SQL
               && array_slice($Next->parameters, -1) === [4]
               && array_slice($Next->parameters, 0, -1) === array_slice($Skipped->parameters, 0, -1)
               && $refuse(static fn () => $Skipped->slice(5)) !== '',
            description: 'A query compiled with skip() alone takes another offset and no row count, in every dialect'
         );
      }

      // # One text for every page
      foreach ([new PostgreSQL, new MySQL, new SQLite] as $Dialect) {
         // ! Only MySQL binds the row count.
         $count = static fn (int $count): array => $Dialect instanceof MySQL ? [$count] : [];
         $First = $compile($Dialect, static fn (Builder $Builder): Builder => $Builder->limit(5, 0));
         $Fourth = $compile($Dialect, static fn (Builder $Builder): Builder => $Builder->limit(20, 60));
         $Copy = $First->slice(20, 60);

         yield assert(
            assertion: ($First->SQL === $Fourth->SQL) === ($Dialect instanceof MySQL)
               && $Copy->SQL === $Fourth->SQL
               && $Copy->parameters === $Fourth->parameters
               && $Copy->reading === $First->reading
               && $First->slice(offset: 60)->SQL === $First->SQL,
            description: 'slice() answers a copy equal to the query compiled for that page, and a page moves its offset in one SQL text'
         );

         yield assert(
            assertion: $First->slice(offset: 10)->parameters === [...$count(5), 10]
               && $First->slice(7)->parameters === [...$count(7), 0]
               && $First->parameters === [...$count(5), 0],
            description: 'A value left out of slice() keeps the compiled one, and the original is untouched'
         );

         $Whole = $compile($Dialect, static fn (Builder $Builder): Builder => $Builder);

         yield assert(
            assertion: $Whole->parameters === [] && $compile($Dialect, static fn (Builder $Builder): Builder => $Builder->limit(5))->parameters === $count(5),
            description: 'A query that slices nothing binds nothing, and a limit alone binds no offset'
         );
      }

      // # The row count of PostgreSQL stays in the text
      //   Unknown, it makes the generic plan of a page walk the ORDER BY index.
      $Page = $compile(new PostgreSQL, static fn (Builder $Builder): Builder => $Builder
         ->define(new Identifier('c'), new Query('SELECT 1 LIMIT 5'))
         ->filter(new Identifier('id'), Operators::Greater, 9)
         ->limit(5, 0)
         ->lock(Locks::Update));

      yield assert(
         assertion: $Page->SQL === 'WITH "c" AS (SELECT 1 LIMIT 5) SELECT "id" FROM "t" WHERE "id" > $1 LIMIT 5 OFFSET $2 FOR UPDATE'
            && $Page->parameters === [9, 0]
            && $Page->slice(1000, 3)->SQL === 'WITH "c" AS (SELECT 1 LIMIT 5) SELECT "id" FROM "t" WHERE "id" > $1 LIMIT 1000 OFFSET $2 FOR UPDATE'
            && $Page->slice(1000, 3)->parameters === [9, 3]
            && $Page->slice(1000)->slice(7)->SQL === $Page->slice(7)->SQL
            && $Page->slice(offset: 3)->SQL === $Page->SQL,
         description: 'slice() writes another row count in its place, and only there'
      );

      // # Zero is an offset like any other
      yield assert(
         assertion: $compile(new PostgreSQL, static fn (Builder $Builder): Builder => $Builder->skip(0))->SQL === 'SELECT "id" FROM "t" OFFSET $1'
            && $compile(new MySQL, static fn (Builder $Builder): Builder => $Builder->skip(0))->parameters === [PHP_INT_MAX, 0]
            && $compile(new SQLite, static fn (Builder $Builder): Builder => $Builder->skip(0))->parameters === [0],
         description: 'skip(0) is written and bound, for the first page to share the text of the others'
      );

      // # The text of slice(), which a dialect may call
      foreach ([
         [new PostgreSQL, [' OFFSET 2', ' LIMIT 5 OFFSET 2', ' LIMIT 5', '']],
         [new MySQL, [' LIMIT 18446744073709551615 OFFSET 2', ' LIMIT 5 OFFSET 2', ' LIMIT 5', '']],
         [new SQLite, [' LIMIT -1 OFFSET 2', ' LIMIT 5 OFFSET 2', ' LIMIT 5', '']],
      ] as [$Dialect, $texts]) {
         yield assert(
            assertion: [
               $Dialect->slice(null, 2), $Dialect->slice(5, 2), $Dialect->slice(5, 0), $Dialect->slice(null, 0)
            ] === $texts,
            description: 'slice() writes its values, with the row count the grammar of the dialect needs'
         );
      }

      // @ The positions follow the values bound before them.
      $Query = $compile(new SQLite, static fn (Builder $Builder): Builder => $Builder
         ->filter(new Identifier('id'), Operators::Greater, 9)
         ->skip(3)
         ->limit(4));

      yield assert(
         assertion: $Query->SQL === 'SELECT "id" FROM "t" WHERE "id" > ?1 LIMIT 4 OFFSET ?2'
            && $Query->parameters === [9, 3]
            && $Query->slice(11, 2)->SQL === 'SELECT "id" FROM "t" WHERE "id" > ?1 LIMIT 11 OFFSET ?2'
            && $Query->slice(11, 2)->parameters === [9, 2],
         description: 'skip() before limit() keeps the offset, and slice() finds both after the filters'
      );

      // # Refusals of slice()
      $Limited = $compile(new PostgreSQL, static fn (Builder $Builder): Builder => $Builder->limit(5));
      $Skipped = $compile(new PostgreSQL, $skip);

      yield assert(
         assertion: $refuse(static fn () => $Limited->slice(5, 5)) !== ''
            && $refuse(static fn () => $Skipped->slice(5)) !== ''
            && $refuse(static fn () => new Query('SELECT 1')->slice(1)) !== ''
            && $refuse(static fn () => $Limited->slice(-1)) !== ''
            && $refuse(static fn () => $Skipped->slice(offset: -1)) !== ''
            && $refuse(static fn () => new Builder()->limit(-1)) !== ''
            && $refuse(static fn () => new Builder()->skip(-1)) !== ''
            && $refuse(static fn () => new Builder()->limit(1, -1)) !== '',
         description: 'A clause the query was compiled without and a negative value are refused'
      );

      foreach ([[new MySQL, 'LIMIT ?', [6]], [new SQLite, 'LIMIT 6', []]] as [$Dialect, $text, $parameters]) {
         $Limited = $compile($Dialect, static fn (Builder $Builder): Builder => $Builder->limit(5));

         yield assert(
            assertion: $refuse(static fn () => $Limited->slice(offset: 5)) !== ''
               && str_ends_with($Limited->slice(6)->SQL, $text)
               && $Limited->slice(6)->parameters === $parameters,
            description: 'A row count, bound or written, is not taken for an offset'
         );
      }

      // # A dialect whose text is not the row count alone
      foreach ([' LIMIT 50 PERCENT', ' FETCH FIRST 5 ROWS ONLY', ' FIRST 5 ROWS', ' LIMIT 5,0'] as $text) {
         $Written = new class extends PostgreSQL {
            public string $text = '';

            public function paginate (null|int $limited, null|int $offset, array &$parameters): string
            {
               return $this->text;
            }
         };
         $Written->text = $text;
         $Limited = $compile($Written, static fn (Builder $Builder): Builder => $Builder->limit(5));

         yield assert(
            assertion: str_ends_with($Limited->SQL, $text) && $refuse(static fn () => $Limited->slice(6)) !== '',
            description: "slice() writes no row count in a text it does not know:{$text}"
         );
      }

      // # A dialect that overrides only slice() keeps its text
      $Custom = new class extends PostgreSQL {
         public function slice (null|int $limited, int $offset): string
         {
            return " FETCH FIRST {$limited} ROWS ONLY /* {$offset} */";
         }
      };
      $Both = new class extends PostgreSQL {
         public function slice (null|int $limited, int $offset): string
         {
            return ' never';
         }

         public function paginate (null|int $limited, null|int $offset, array &$parameters): string
         {
            return " TAKE {$this->bind($limited, $parameters)}";
         }
      };
      $Bound = new class extends Sliced {
         public function paginate (null|int $limited, null|int $offset, array &$parameters): string
         {
            return " TAKE {$this->bind($limited, $parameters)}";
         }
      };
      $Child = new class extends SQLite {};
      $limit = static fn (Builder $Builder): Builder => $Builder->limit(5);

      yield assert(
         assertion: $compile($Custom, $limit)->SQL === 'SELECT "id" FROM "t" FETCH FIRST 5 ROWS ONLY /* 0 */'
            && $compile($Custom, $limit)->parameters === []
            && $compile($Custom, static fn (Builder $Builder): Builder => $Builder)->SQL === 'SELECT "id" FROM "t" FETCH FIRST  ROWS ONLY /* 0 */'
            && $compile($Both, $limit)->SQL === 'SELECT "id" FROM "t" TAKE $1'
            && $compile($Bound, $limit)->SQL === 'SELECT "id" FROM "t" TAKE $1'
            && $compile($Child, $limit)->SQL === 'SELECT "id" FROM "t" LIMIT 5',
         description: 'An override of slice() wins over the inherited binder, and one of paginate() wins over it'
      );

      // # One builder, one dialect after another
      $Builder = new Builder(new MySQL)->table(new Identifier('t'))->select(new Identifier('id'))->limit(5, 2);
      $Bound = $Builder->compile();
      $Written = $Builder->compile(new PostgreSQL);
      $Fixed = $Builder->compile($Custom);

      yield assert(
         assertion: $Bound->slice(6, 3)->parameters === [6, 3]
            && $Written->slice(6, 3)->SQL === 'SELECT "id" FROM "t" LIMIT 6 OFFSET $1'
            && $Written->slice(6, 3)->parameters === [3]
            && $refuse(static fn () => $Fixed->slice(6)) !== ''
            && $refuse(static fn () => $Fixed->slice(offset: 3)) !== '',
         description: 'What one dialect binds says nothing of the text of the next'
      );
   }
);
