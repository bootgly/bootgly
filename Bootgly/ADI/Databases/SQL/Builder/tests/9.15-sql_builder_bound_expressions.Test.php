<?php

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\BoundExpressions;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function assert;
use function count;
use function escapeshellarg;
use function exec;
use function hrtime;
use function implode;
use function ini_set;
use function json_encode;
use function str_repeat;
use function str_replace;
use DateTimeImmutable;
use InvalidArgumentException;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Aggregates;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Matches;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Nulls;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Dialect;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\PostgreSQL;
use Bootgly\ADI\Databases\SQL\Builder\Dialects\SQLite;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;


return new Test(
   description: 'Database: SQL builder binds the values of an expression where its text is written',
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

      $from = static fn (object $Dialect): Builder => new Builder($Dialect)->table(new Identifier('t'));
      $Id = new Identifier('id');

      // # Marks
      $Query = $from(new PostgreSQL)
         ->select($Id)
         ->filter($Id, Operators::Greater, 5)
         ->filter(new Identifier('at'), Operators::Greater, new Expression('now() - make_interval(days => ?)', [30]))
         ->filter(new Expression('doc ?? ? AND doc ??| ARRAY[?]', ['a', 'b']))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT "id" FROM "t" WHERE "id" > $1 AND "at" > now() - make_interval(days => $2)'
            . ' AND (doc ? $3 AND doc ?| ARRAY[$4])'
            && $Query->parameters === [5, 30, 'a', 'b'],
         description: 'Marks join the numbering of the statement and ?? writes the JSONB operators'
      );

      $raw = "doc ? 'a' AND note = '??'";

      yield assert(
         assertion: $from(new PostgreSQL)->filter(new Expression($raw))->compile()->SQL === "SELECT * FROM \"t\" WHERE ({$raw})",
         description: 'An expression with no values keeps its exact text'
      );

      // # Text that only looks like a mark
      $texts = [
         [new PostgreSQL, "'it''s ?' || E'\\'?' || \"a?\" || \$x\$ ? \$\$ ? \$x\$ /* ? /* ? */ ? */ || ? -- ?", '$1'],
         [new MySQL, "'a\\'?' \"b?\" `c?` /* ? */ # ?\n ? -- ?", '?'],
         [new SQLite, "'a\\' \"b?\" `c?` [d?] /* ? */ ? -- ?", '?1'],
      ];

      foreach ($texts as [$Dialect, $text, $placeholder]) {
         $parameters = [];
         $expressed = $Dialect->express($text, [1], $parameters);

         yield assert(
            assertion: str_replace($placeholder === '?' ? "\n ? " : " ? -- ", $placeholder === '?' ? "\n ? " : " {$placeholder} -- ", $text) === $expressed
               && $parameters === [1],
            description: 'Only the mark outside strings, names and comments is bound: ' . json_encode($expressed)
         );
      }

      // @@ One text for each kind of opaque text, with a mark that tells its place.
      $PostgreSQL = new class extends PostgreSQL {
         public function mark (int $position): string
         {
            return ":{$position}";
         }
      };
      $MySQL = new class extends MySQL {
         public function mark (int $position): string
         {
            return ":{$position}";
         }
      };
      $SQLite = new class extends SQLite {
         public function mark (int $position): string
         {
            return ":{$position}";
         }
      };
      $Standard = new class extends Dialect {
         public function quote (string $name): string
         {
            return $name;
         }

         public function mark (int $position): string
         {
            return ":{$position}";
         }

         public function rebase (string $SQL, int $offset): string
         {
            return $SQL;
         }

         public function order (string $column, Orders $Order, null|Nulls $Nulls = null): string
         {
            return $column;
         }

         public function slice (null|int $limited, int $offset): string
         {
            return '';
         }

         public function upsert (array $assignments, array $conflicts): string
         {
            return '';
         }

         public function match (string $column, string $placeholder, Matches $Match): string
         {
            return $column;
         }

         public function output (string $SQL, array $columns): string
         {
            return $SQL;
         }
      };
      $common = [
         "'a?' ?" => "'a?' :1",
         "'a''?' ?" => "'a''?' :1",
         "? 'a?" => ":1 'a?",
         '"a?" ?' => '"a?" :1',
         '"a""?" ?' => '"a""?" :1',
         '? "a?' => ':1 "a?',
         "-- a?\n?" => "-- a?\n:1",
         '/* ? * ? **/ ?' => '/* ? * ? **/ :1',
         '? /* ?' => ':1 /* ?',
         'a OR?' => 'a OR :1',
         '(?)::int' => '(:1)::int',
      ];
      $cases = [
         [$Standard, $common],
         [$PostgreSQL, $common + [
            "'a\\' ?" => "'a\\' :1",
            "E'a\\'?' ?" => "E'a\\'?' :1",
            "e'a\\'?' ?" => "e'a\\'?' :1",
            "E'a''?' ?" => "E'a''?' :1",
            "E'a''\\'?' ?" => "E'a''\\'?' :1",
            "E'a' \n '\\'?' ?" => "E'a' \n '\\'?' :1",
            "E'a' ?" => "E'a' :1",
            "E'a\\\n?' ?" => "E'a\\\n?' :1",
            "-- a?\r?" => "-- a?\r:1",
            '/* /* ? */ ? */ ?' => '/* /* ? */ ? */ :1',
            '$x$ ? $$ $y$ ? $x$ ?' => '$x$ ? $$ $y$ ? $x$ :1',
            '$$ ? $x$ $$ ?' => '$$ ? $x$ $$ :1',
            '$1$ ? $1$' => '$1$ :1 $1$',
            'a$b$ ? c$b$' => 'a$b$ :1 c$b$',
         ]],
         [$MySQL, $common + [
            "'a\\'?' ?" => "'a\\'?' :1",
            '"a\\"?" ?' => '"a\\"?" :1',
            "'a\\\n?' ?" => "'a\\\n?' :1",
            '`a?` ?' => '`a?` :1',
            '`a``?` ?' => '`a``?` :1',
            '--? - 1' => '--:1 - 1',
            "--\x7F?\n?" => "--\x7F?\n:1",
            "-- a?\r?\n?" => "-- a?\r?\n:1",
            "# ?\n?" => "# ?\n:1",
            '/*! ? */' => '/*! :1 */',
            '/*M! ? */' => '/*M! :1 */',
         ]],
         [$SQLite, $common + [
            "'a\\' ?" => "'a\\' :1",
            '`a``?` ?' => '`a``?` :1',
            '[a?] ?' => '[a?] :1',
            "-- a?\r?\n?" => "-- a?\r?\n:1",
         ]],
      ];

      foreach ($cases as [$Dialect, $texts]) {
         foreach ($texts as $text => $expected) {
            $parameters = [];

            yield assert(
               assertion: $Dialect->express($text, [1], $parameters) === $expected,
               description: 'The live mark of ' . json_encode($text)
            );
         }
      }

      // @ As much text as a statement may hold, whatever it opens.
      foreach (["\$x\$" . str_repeat('a$ ', 400_000) . "\$x\$", '/*' . str_repeat('a* ', 400_000) . '*/'] as $text) {
         $parameters = [];

         yield assert(
            assertion: $PostgreSQL->express("{$text} ?", [1], $parameters) === "{$text} :1",
            description: 'A dollar quote and a comment of more than a megabyte are skipped whole'
         );
      }

      $parameters = [];
      $large = str_repeat("x''", 500_000);

      yield assert(
         assertion: new PostgreSQL()->express("'{$large}' || ?", [1], $parameters) === "'{$large}' || \$1",
         description: 'A literal of more than a megabyte is skipped whole'
      );

      // # Two floats whose texts are equal at a low precision
      $precision = ini_set('serialize_precision', '14');
      $Query = $from(new PostgreSQL)->select(
         new Expression('CAST(? AS numeric) AS a', [1234567890123456.0]),
         new Expression('CAST(? AS numeric) AS a', [1234567890123457.0]),
         new Expression('CAST(? AS numeric) AS a', [1234567890123456.0])
      )->compile();
      ini_set('serialize_precision', (string) $precision);

      yield assert(
         assertion: $Query->parameters === [1234567890123456.0, 1234567890123457.0],
         description: 'Two values are the same by their bytes, whatever precision writes them: ' . json_encode($Query->parameters)
      );

      // @ In a process of its own: an expression compiled earlier in this one
      //   keeps its JIT, which counts fewer steps. Fedora and RHEL have it off.
      $code = <<<'PHP'
      require $argv[1];
      $results = [];
      foreach ([
         ['PostgreSQL', '$x$', 'a$ ', '$x$'],
         ['PostgreSQL', '/*', '/ ', '*/'],
         ['PostgreSQL', "E'", 'x\\\'', "'"],
         ['MySQL', "'", 'x\\\'', "'"],
         ['MySQL', "'", "x''", "'"],
         ['SQLite', '/*', 'a*', '*/'],
      ] as [$dialect, $open, $unit, $close]) {
         $Dialect = new ("Bootgly\\ADI\\Databases\\SQL\\Builder\\Dialects\\{$dialect}");
         $text = $open . str_repeat($unit, 1_000_000) . $close;
         $parameters = [];
         $results[] = $Dialect->express("? {$text} ?", [1, 2], $parameters)
               === $Dialect->mark(1) . " {$text} " . $Dialect->mark(2)
            && $parameters === [1, 2];
      }
      $results[] = ini_get('pcre.backtrack_limit') === '1000000';
      echo json_encode($results);
      PHP;

      foreach (['0', '1'] as $jit) {
         $output = [];
         exec(implode(' ', [
            escapeshellarg(PHP_BINARY), "-d pcre.jit={$jit} -d pcre.backtrack_limit=1000000 -d memory_limit=512M -r",
            escapeshellarg($code), escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php')
         ]), $output);

         yield assert(
            assertion: $output === ['[true,true,true,true,true,true,true]'],
            description: "Text of megabytes is skipped whole, its marks bound once and the limit put back, with pcre.jit={$jit}: " . json_encode($output)
         );
      }

      $code = <<<'PHP'
      require $argv[1];
      $text = "'" . str_repeat("\\'", 1000) . "' = ?";
      $parameters = [];
      try {
         echo (new Bootgly\ADI\Databases\SQL\Builder\Dialects\MySQL)->express($text, [1], $parameters);
      }
      catch (InvalidArgumentException $Exception) {
         echo $Exception->getMessage();
      }
      PHP;
      $output = [];
      exec(implode(' ', [
         escapeshellarg(PHP_BINARY), '-d pcre.jit=0 -d pcre.backtrack_limit=500 -r',
         escapeshellarg($code), escapeshellarg(BOOTGLY_ROOT_DIR . 'autoboot.php')
      ]), $output);

      yield assert(
         assertion: $output === ['SQL placeholders could not be rewritten.'],
         description: 'A text beyond the limits of the engine of expressions throws: ' . json_encode($output)
      );

      yield assert(
         assertion: $refuse(static fn () => $from(new PostgreSQL)->filter(new Expression('a = ?', [1, 2]))->compile()) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->filter(new Expression('a = ? AND b = ?', [1]))->compile()) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->filter(new Expression('a = ?1', [1]))->compile()) !== ''
            && $refuse(static fn () => $from(new MySQL)->filter(new Expression('a ?? ?', [1]))->compile()) !== ''
            && $refuse(static fn () => $from(new SQLite)->filter(new Expression('a ?? ?', [1]))->compile()) !== ''
            && $refuse(static fn () => new Expression('')) !== ''
            && $refuse(static fn () => new Expression('?', [new stdClass])) !== ''
            && $refuse(static fn () => new Expression('?', [new Query('SELECT 1')])) !== ''
            && $refuse(static fn () => new Expression('?', [[1]])) !== ''
            && $refuse(static fn () => (string) new Expression('?', [1])) !== '',
         description: 'A wrong count, a numbered mark, a ?? no dialect can write, a value no driver binds and a cast to text are refused'
      );

      // # Identity and text order
      $Day = new Expression('date_trunc(?, at)', ['day']);
      $build = static fn (object $Dialect): Query => $from($Dialect)
         ->select($Day)
         ->aggregate(Aggregates::Sum, new Expression('price * ?', [2]), new Identifier('total'))
         ->filter($Id, Operators::Greater, 5)
         ->group(new Expression('date_trunc(?, at)', ['day']))
         ->order(Orders::Asc, $Day, Nulls::Last)
         ->compile();
      $PostgreSQL = $build(new PostgreSQL);
      $MySQL = $build(new MySQL);

      yield assert(
         assertion: $PostgreSQL->SQL === 'SELECT date_trunc($1, at), SUM(price * $2) AS "total" FROM "t" WHERE "id" > $3'
            . ' GROUP BY date_trunc($1, at) ORDER BY date_trunc($1, at) ASC NULLS LAST'
            && $PostgreSQL->parameters === ['day', 2, 5],
         description: 'The same text with the same values reuses its numbers, so GROUP BY matches the select list'
      );

      $Name = new Identifier('name');
      $Same = new Expression('?', ['5']);
      $Query = $from(new PostgreSQL)->insert()->set($Name, $Same)->set(new Identifier('n'), $Same)->compile();
      $Filtered = $from(new PostgreSQL)
         ->select($Same)
         ->filter($Same)
         ->filter($Name, Operators::Equal, $Same)
         ->having($Same, Operators::Greater, 1)
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'INSERT INTO "t" ("name", "n") VALUES ($1, $2)'
            && $Query->parameters === ['5', '5']
            && $Filtered->SQL === 'SELECT $1 FROM "t" WHERE ($2) AND "name" = $3 HAVING $1 > $4'
            && $Filtered->parameters === ['5', '5', '5', 1],
         description: 'Equal expressions take numbers of their own where each may need another type'
      );

      $Date = new DateTimeImmutable('2026-01-02');
      $Query = $from(new PostgreSQL)
         ->select(
            new Expression('f(?)', [1]),
            new Expression('f(?)', ['1']),
            new Expression('f(?)', [true]),
            new Expression('f(?)', [null]),
            new Expression('f(?, ?)', ['b' => $Date, 'a' => 1.0])
         )
         ->group(new Expression('f(?)', ['1']), new Expression('f(?, ?)', [$Date, 1.0]))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT f($1), f($2), f($3), f($4), f($5, $6) FROM "t" GROUP BY f($2), f($5, $6)'
            && $Query->parameters === [1, '1', true, null, $Date, 1.0],
         description: 'Identity tells the types of the values, a date is one, and keys say nothing'
      );

      $Other = new DateTimeImmutable('2026-01-03');
      $Query = $from(new PostgreSQL)->select(new Expression('f(?)', [$Date]))->order(Orders::Asc, new Expression('f(?)', [$Other]))->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT f($1) FROM "t" ORDER BY f($2) ASC' && $Query->parameters === [$Date, $Other],
         description: 'Two dates are two values'
      );

      // # As a table
      $Query = $from(new PostgreSQL)
         ->table(new Expression('generate_series(?, ?)', [1, 3]))
         ->alias(new Expression('generate_series(?, ?)', [1, 3]), new Identifier('n'))
         ->select(new Expression('n + ?', [9]))
         ->join(new Expression('unnest(?::int[])', ['{1}']), $Id, Operators::Equal, new Expression('abs(?)', [-1]))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT n + $1 FROM generate_series($2, $3) JOIN unnest($4::int[]) ON "id" = abs($5)'
            && $Query->parameters === [9, 1, 3, '{1}', -1],
         description: 'An expression as a table and as a joined one binds its values in place'
      );

      foreach (['insert', 'update', 'delete'] as $verb) {
         yield assert(
            assertion: $refuse(static fn () => new Builder()
               ->table(new Expression('f(?)', [1]))
               ->set($Id, 1)
               ->filter($Id, Operators::Equal, 1)
               ->$verb()
               ->compile()) === 'SQL insert/update/delete table cannot be an expression with bound values.',
            description: "{$verb}() refuses a table that is an expression with values"
         );
      }

      // # The time of many
      $rows = [];

      for ($row = 0; $row < 20_000; $row++) {
         $rows[] = new Expression('point(?, ?)', [$row, 1]);
      }

      $started = hrtime(true);
      $Query = $from(new PostgreSQL)->insert()->set($Id, ...$rows)->compile();

      yield assert(
         assertion: count($Query->parameters) === 40_000 && hrtime(true) - $started < 2_000_000_000,
         description: 'An insert of 20,000 bound expressions compiles in a time that follows their number'
      );

      yield assert(
         assertion: $MySQL->SQL === 'SELECT date_trunc(?, at), SUM(price * ?) AS `total` FROM `t` WHERE `id` > ?'
            . ' GROUP BY date_trunc(?, at) ORDER BY date_trunc(?, at) IS NULL ASC, date_trunc(?, at) ASC'
            && $MySQL->parameters === ['day', 2, 5, 'day', 'day', 'day'],
         description: 'Anonymous placeholders take the values at every place the text is written'
      );

      $Again = $from(new PostgreSQL)->select($Day)->group($Day);
      $Again->compile();
      $Query = $Again->define(new Identifier('c'), new Query('SELECT $1', [7]))->compile();

      yield assert(
         assertion: $Query->SQL === 'WITH "c" AS (SELECT $1) SELECT date_trunc($2, at) FROM "t" GROUP BY date_trunc($2, at)'
            && $Query->parameters === [7, 'day'],
         description: 'One compilation leaves no numbers to the next'
      );

      $One = new Expression('COALESCE(name, ?)', ['one']);
      $Two = new Expression('COALESCE(name, ?)', ['two']);
      $Query = $from(new MySQL)
         ->select($One, $Two)
         ->alias($Two, new Identifier('b'))
         ->group($One, $Two)
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT COALESCE(name, ?), COALESCE(name, ?) AS `b` FROM `t` GROUP BY COALESCE(name, ?), `b`'
            && $Query->parameters === ['one', 'two', 'one'],
         description: 'Identity is the text and the values, and an alias that replaces the text binds nothing'
      );

      $Query = $from(new MySQL)
         ->table($from(new MySQL)->select($Id)->filter($Id, Operators::Less, 9), new Identifier('s'))
         ->select(new Expression('id + ?', [1]))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT id + ? FROM (SELECT `id` FROM `t` WHERE `id` < ?) AS `s`'
            && $Query->parameters === [1, 9],
         description: 'A select list binds before the derived table it reads'
      );

      // # Mutations
      $Query = $from(new PostgreSQL)
         ->update()
         ->set(new Identifier('n'), new Expression('n + ?', [2]))
         ->filter(new Expression('n < ?', [10]))
         ->output(new Expression('n * ?', [3]))
         ->compile();

      yield assert(
         assertion: $Query->SQL === 'UPDATE "t" SET "n" = n + $1 WHERE (n < $2) RETURNING n * $3'
            && $Query->parameters === [2, 10, 3],
         description: 'SET, WHERE and RETURNING bind in the order they are written'
      );

      // # Where only a name fits
      $Bound = new Expression('?', [1]);

      yield assert(
         assertion: $refuse(static fn () => $from(new PostgreSQL)->set($Bound, 1)) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->alias($Id, $Bound)) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->select(new Identifier("a\0b"))) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->select(new Expression("a\0b"))) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->upsert($Bound)) !== ''
            && $refuse(static fn () => $from(new PostgreSQL)->define($Bound, new Query('SELECT 1'))) !== '',
         description: 'A name cannot carry bound values'
      );

      // # Names
      foreach ([
         'a' => '"a"',
         'a"b' => '"a""b"',
         'a.b' => '"a"."b"',
         'a".b"' => '"a"""."b"""',
         't.*' => '"t".*',
         '*' => '*',
         'a.b.c' => '"a"."b"."c"',
      ] as $name => $quoted) {
         yield assert(assertion: new PostgreSQL()->quote($name) === $quoted, description: "The name {$name} is quoted by segment");
      }

      foreach (['.a', 'a.', '.', 'a..b', ''] as $name) {
         yield assert(
            assertion: $refuse(static fn () => new PostgreSQL()->quote($name)) !== '',
            description: "An empty segment is refused: {$name}"
         );
      }

      // # Embedded text is renumbered outside opaque text only
      $Raw = new Query("SELECT id FROM t WHERE label = 'costs \$1' AND \"c\$1\" = \$1 AND a\$1 = 0", [7]);
      $Query = $from(new PostgreSQL)->filter($Id, Operators::Greater, 0)->filter($Id, Operators::In, $Raw)->compile();

      yield assert(
         assertion: $Query->SQL === "SELECT * FROM \"t\" WHERE \"id\" > \$1 AND \"id\" IN (SELECT id FROM t WHERE label = 'costs \$1' AND \"c\$1\" = \$2 AND a\$1 = 0)"
            && $Query->parameters === [0, 7],
         description: 'PostgreSQL literals, names and identifiers that hold $1 are left as written'
      );

      // # PostgreSQL E'...' string continuations separated by line/block comments + newline stay opaque (D33 STOR-M3)
      $ExpressPg = $from(new PostgreSQL)
         ->select($Id)
         ->filter(new Expression("col = E'a' -- comment\n 'b\\' ? ' AND id = ? AND x = 'y'", ['BOUND_VALUE']))
         ->compile();
      $SubPg = new Query("SELECT E'a' /* c */\n 'b\\' \$1 ' AS label, \$1 AS real_param, 'tail'", ['INNER']);
      $RebasePg = $from(new PostgreSQL)
         ->filter($Id, Operators::Greater, 0)
         ->filter($Id, Operators::In, $SubPg)
         ->compile();

      yield assert(
         assertion: $ExpressPg->SQL === "SELECT \"id\" FROM \"t\" WHERE (col = E'a' -- comment\n 'b\\' ? ' AND id = \$1 AND x = 'y')"
            && $ExpressPg->parameters === ['BOUND_VALUE']
            && $RebasePg->SQL === "SELECT * FROM \"t\" WHERE \"id\" > \$1 AND \"id\" IN (SELECT E'a' /* c */\n 'b\\' \$1 ' AS label, \$2 AS real_param, 'tail')"
            && $RebasePg->parameters === [0, 'INNER'],
         description: 'PostgreSQL E-string comment-continuations keep inner escaped quotes and placeholders opaque in express() and rebase()'
      );

      $Raw = new Query("SELECT id FROM t WHERE label = 'costs ?1' AND [c?1] = ?1", [7]);
      $Query = $from(new SQLite)->filter($Id, Operators::Greater, 0)->filter($Id, Operators::In, $Raw)->compile();

      yield assert(
         assertion: $Query->SQL === "SELECT * FROM \"t\" WHERE \"id\" > ?1 AND \"id\" IN (SELECT id FROM t WHERE label = 'costs ?1' AND [c?1] = ?2)",
         description: 'SQLite literals and bracketed names that hold ?1 are left as written'
      );

      $Named = new class extends PostgreSQL {
         public function mark (int $position): string
         {
            return ":p{$position}";
         }
      };
      $Query = $from($Named)->filter($Id, Operators::In, new Query('SELECT id FROM t WHERE x = $1', [7]))->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT * FROM "t" WHERE "id" IN (SELECT id FROM t WHERE x = :p1)',
         description: 'A dialect with its own mark rewrites a statement embedded before any parameter'
      );

      $Named = new class extends SQLite {
         public function mark (int $position): string
         {
            return ":p{$position}";
         }
      };
      $Query = $from($Named)->filter($Id, Operators::In, new Query('SELECT id FROM t WHERE x = ?1', [7]))->compile();

      yield assert(
         assertion: $Query->SQL === 'SELECT * FROM "t" WHERE "id" IN (SELECT id FROM t WHERE x = :p1)',
         description: 'The same on SQLite'
      );
   }
);
