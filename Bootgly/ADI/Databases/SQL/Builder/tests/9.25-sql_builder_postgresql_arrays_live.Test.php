<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder\Tests\LivePostgreSQLArrays;


use const LC_NUMERIC;
use function array_map;
use function array_values;
use function assert;
use function getenv;
use function hash;
use function json_encode;
use function setlocale;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Operators;
use Bootgly\ADI\Databases\SQL\Builder\Auxiliaries\Orders;
use Bootgly\ADI\Databases\SQL\Builder\Expression;
use Bootgly\ADI\Databases\SQL\Builder\Identifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;


$optin = getenv('BOOTGLY_PGSQL_E2E') === '1';
$host = getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1';
$port = getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 5432;


return new Test(
   description: 'PostgreSQL(live): 1D array parameters (= ANY), DISTINCT ON expressions, ON CONSTRAINT and subqueries (requires BOOTGLY_PGSQL_E2E=1)',
   skip: $optin === false,
   test: function () use ($host, $port) {
      $Database = new SQL([
         'driver' => 'pgsql',
         'host' => $host,
         'port' => $port,
         'database' => getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'postgres',
         'username' => getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'postgres',
         'password' => getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : '',
         'timeout' => 5.0,
         'secure' => [
            'mode' => getenv('DB_SSLMODE') !== false ? (string) getenv('DB_SSLMODE') : 'disable',
            'key' => getenv('DB_SERVER_PUBLIC_KEY') !== false ? (string) getenv('DB_SERVER_PUBLIC_KEY') : '',
            'verify' => false,
            'peer' => false,
         ],
         'pool' => ['min' => 0, 'max' => 1],
      ]);
      $run = static function (string|Builder|Query $query, array $parameters = []) use ($Database): array {
         $Operation = $Database->await($Database->query($query, $parameters));

         return array_map(array_values(...), $Operation->Result->rows ?? []);
      };

      $table = 'v160_pg_p43_artifacts';
      $T = new Identifier($table);
      $from = static fn (): Builder => $Database->table($T);
      $Id = new Identifier('id');
      $RenderHash = new Identifier('render_hash');
      $Tag = new Identifier('tag');
      $Uid = new Identifier('uid');
      $Slug = new Identifier('slug');
      $Lang = new Identifier('language');
      $Version = new Identifier('version');

      $run("CREATE TEMPORARY TABLE {$table} (
         id BIGINT PRIMARY KEY,
         render_hash CHAR(64) NOT NULL,
         tag TEXT,
         uid UUID NOT NULL,
         slug VARCHAR(80) NOT NULL,
         language VARCHAR(20),
         inputs JSONB NOT NULL,
         version INTEGER NOT NULL DEFAULT 1,
         CONSTRAINT uq_v160_pg_p43_slug UNIQUE (slug)
      )");

      $id1 = 9_000_000_000_001;
      $id2 = 9_000_000_000_002;
      $id3 = 9_000_000_000_003;
      $id4 = 9_000_000_000_004;
      $hash1 = hash('sha256', 'artifact-1');
      $hash2 = hash('sha256', 'artifact-2');
      $hash3 = hash('sha256', 'artifact-3');
      $hash4 = hash('sha256', 'artifact-4');
      $uuid1 = '550e8400-e29b-41d4-a716-446655440001';
      $uuid2 = '550e8400-e29b-41d4-a716-446655440002';
      $uuid3 = '550e8400-e29b-41d4-a716-446655440003';
      $uuid4 = '550e8400-e29b-41d4-a716-446655440004';
      $trickyTag = "a,b\"c\\d\\\"e{f} g\th\ni éçã🚀";

      $run($from()->insert()
         ->set($Id, $id1, $id2, $id3, $id4)
         ->set($RenderHash, $hash1, $hash2, $hash3, $hash4)
         ->set($Tag, $trickyTag, 'NULL', '', null)
         ->set($Uid, $uuid1, $uuid2, $uuid3, $uuid4)
         ->set($Slug, 'alpha', 'beta,gamma', 'delta"eps', 'zeta')
         ->set($Lang, 'pt_BR', 'PT-br', 'en_US', null)
         ->set(new Identifier('inputs'), '{"codegen":"php"}', '{"codegen":"rust"}', '{"codegen":"go"}', '{"codegen":"php"}')
         ->set($Version, 1, 2, 1, 3));

      // # 1. bigint[] (64-bit IDs) + prepared statement reuse across list sizes
      $rows1 = $run($from()->select($Id)->filter($Id, Operators::Any, [$id1, $id3])->order(Orders::Asc, $Id));
      $rows0 = $run($from()->select($Id)->filter($Id, Operators::Any, [])->order(Orders::Asc, $Id));
      $rows3 = $run($from()->select($Id)->filter($Id, Operators::Any, [$id2, $id4, $id1])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows1 === [[$id1], [$id3]]
            && $rows0 === []
            && $rows3 === [[$id1], [$id2], [$id4]],
         description: 'bigint[] matches 64-bit IDs and empty arrays over a single cached statement: ' . json_encode([$rows1, $rows0, $rows3])
      );

      // # 2. char(64)[] (SHA-256 hashes)
      $rows = $run($from()->select($Id)->filter($RenderHash, Operators::Any, [$hash2, $hash4])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[$id2], [$id4]],
         description: 'char(64)[] matches SHA-256 hashes cleanly: ' . json_encode($rows)
      );

      // # 3. text[] (special chars, literal "NULL", empty string "", Unicode, NULL column)
      $rows = $run($from()->select($Id)->filter($Tag, Operators::Any, [$trickyTag, 'NULL', ''])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[$id1], [$id2], [$id3]],
         description: 'text[] round-trips commas, quotes, backslashes, braces, tabs, newlines, Unicode, literal NULL and empty string: ' . json_encode($rows)
      );

      // @ NotAny with empty array keeps NULL-tag row; NotAny with non-empty excludes NULL-tag row
      $notAnyEmpty = $run($from()->select($Id)->filter($Tag, Operators::NotAny, [])->order(Orders::Asc, $Id));
      $notAnySome = $run($from()->select($Id)->filter($Tag, Operators::NotAny, ['NULL', ''])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $notAnyEmpty === [[$id1], [$id2], [$id3], [$id4]]
            && $notAnySome === [[$id1]],
         description: 'NotAny matches SQL three-valued logic on PostgreSQL for empty and non-empty arrays: ' . json_encode([$notAnyEmpty, $notAnySome])
      );

      // # 4. uuid[]
      $rows = $run($from()->select($Id)->filter($Uid, Operators::Any, [$uuid1, $uuid4])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[$id1], [$id4]],
         description: 'uuid[] matches UUID values without explicit cast: ' . json_encode($rows)
      );

      // # 5. varchar[]
      $rows = $run($from()->select($Id)->filter($Slug, Operators::Any, ['beta,gamma', 'delta"eps'])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $rows === [[$id2], [$id3]],
         description: 'varchar[] matches strings with commas and quotes: ' . json_encode($rows)
      );

      // # 6. Expression = ANY($n) (JSONB extraction, trim(char(64)), bound Expression LHS)
      $byJson = $run($from()->select($Id)->filter(new Expression("inputs->>'codegen'"), Operators::Any, ['php', 'go'])->order(Orders::Asc, $Id));
      $byTrim = $run($from()->select($Id)->filter(new Expression('trim(render_hash)'), Operators::Any, [$hash3])->order(Orders::Asc, $Id));
      $byBoundExpr = $run($from()->select($Id)->filter(new Expression('inputs->>?', ['codegen']), Operators::Any, ['rust'])->order(Orders::Asc, $Id));

      yield assert(
         assertion: $byJson === [[$id1], [$id3], [$id4]]
            && $byTrim === [[$id3]]
            && $byBoundExpr === [[$id2]],
         description: 'Expression = ANY($n) works for JSONB, trim(char(64)) and bound Expression LHS: ' . json_encode([$byJson, $byTrim, $byBoundExpr])
      );

      // # 7. DISTINCT ON with unbound & bound Expression matching ORDER BY
      $NormLang = new Expression("lower(replace(coalesce(language, ''), '_', '-'))");
      $rows = $run($from()
         ->distinct($NormLang)
         ->select($Id, $NormLang)
         ->order(Orders::Asc, $NormLang)
         ->order(Orders::Desc, $Version));

      yield assert(
         assertion: $rows === [[$id4, ''], [$id3, 'en-us'], [$id2, 'pt-br']],
         description: 'DISTINCT ON with real normalized-language Expression picks latest version per locale: ' . json_encode($rows)
      );

      $FallbackLang = new Expression("lower(replace(coalesce(language, ?), '_', '-'))", ['en_US']);
      $rows = $run($from()
         ->distinct($FallbackLang)
         ->select($Id, $FallbackLang)
         ->order(Orders::Asc, $FallbackLang)
         ->order(Orders::Desc, $Version));

      yield assert(
         assertion: $rows === [[$id4, 'en-us'], [$id2, 'pt-br']],
         description: 'DISTINCT ON with bound Expression shares placeholder with ORDER BY on PostgreSQL: ' . json_encode($rows)
      );

      // # 8. reconcile(Constraint:, Condition:) — DO UPDATE SET ... WHERE ... with named constraint
      $Constraint = new Identifier('uq_v160_pg_p43_slug');
      // @ Condition false (existing version 1 is not < 1): skipped
      $run($from()->insert()
         ->set($Id, 9_000_000_000_099)
         ->set($RenderHash, $hash1)
         ->set($Tag, 'stale')
         ->set($Uid, $uuid1)
         ->set($Slug, 'alpha')
         ->set($Lang, 'en_US')
         ->set(new Identifier('inputs'), '{}')
         ->set($Version, 1)
         ->reconcile([$Version, $Tag], Constraint: $Constraint, Condition: new Expression("{$table}.version < EXCLUDED.version AND EXCLUDED.version >= ?", [2])));
      $skipped = $run($from()->select($Version, $Tag)->filter($Slug, Operators::Equal, 'alpha'));

      // @ Condition true (existing version 1 < 5 and 5 >= 2): updated
      $run($from()->insert()
         ->set($Id, 9_000_000_000_099)
         ->set($RenderHash, $hash1)
         ->set($Tag, 'fresh')
         ->set($Uid, $uuid1)
         ->set($Slug, 'alpha')
         ->set($Lang, 'en_US')
         ->set(new Identifier('inputs'), '{}')
         ->set($Version, 5)
         ->reconcile([$Version, $Tag], Constraint: $Constraint, Condition: new Expression("{$table}.version < EXCLUDED.version AND EXCLUDED.version >= ?", [2])));
      $updated = $run($from()->select($Version, $Tag)->filter($Slug, Operators::Equal, 'alpha'));

      yield assert(
         assertion: $skipped === [[1, $trickyTag]] && $updated === [[5, 'fresh']],
         description: 'reconcile(Constraint:, Condition:) enforces bound WHERE guard on named constraint: ' . json_encode([$skipped, $updated])
      );

      // # 9. Direct explicit array casts, typmod/ARRAY null casts, cache consistency, comment cast (`M5a`) and float locale (`R1-01`)
      $casted = $run('SELECT unnest($1::bigint[]) AS n', [[$id1, $id2]]);

      yield assert(
         assertion: $casted === [[$id1], [$id2]],
         description: 'Direct driver query with explicit $1::bigint[] array cast executes cleanly: ' . json_encode($casted)
      );

      // @ Null parameter on typmod and SQL-standard ARRAY casts, then reuse same statement with non-null array (`R1-03`)
      $nullChar = $run('SELECT $1::char(64)[] AS v', [null]);
      $arrChar = $run('SELECT $1::char(64)[] AS v', [[$hash1]]);
      $nullVarchar = $run('SELECT $1::varchar(80)[] AS v', [null]);
      $arrVarchar = $run('SELECT $1::varchar(80)[] AS v', [['alpha']]);
      $nullIntArray = $run('SELECT $1::integer ARRAY AS v', [null]);
      $arrIntArray = $run('SELECT $1::integer ARRAY AS v', [[1, 2]]);
      $nullDoubleArray = $run('SELECT $1::double precision ARRAY AS v', [null]);
      $arrDoubleArray = $run('SELECT $1::double precision ARRAY AS v', [[1.5, 2.25]]);

      yield assert(
         assertion: $nullChar === [[null]]
            && $arrChar === [["{{$hash1}}"]]
            && $nullVarchar === [[null]]
            && $arrVarchar === [['{alpha}']]
            && $nullIntArray === [[null]]
            && $arrIntArray === [['{1,2}']]
            && $nullDoubleArray === [[null]]
            && $arrDoubleArray === [['{1.5,2.25}']],
         description: 'Typmod and SQL-standard ARRAY casts execute cleanly for null and array values over the same cached statement: '
            . json_encode([$nullChar, $arrChar, $nullVarchar, $arrVarchar, $nullIntArray, $arrIntArray, $nullDoubleArray, $arrDoubleArray])
      );

      // @ Commented scalar cast after = ANY($1) must not pin OID 25 (`M5a`)
      $commentCast = $run("SELECT id FROM {$table} WHERE id = ANY(\$1) ORDER BY id ASC -- \$1::text", [[$id1, $id2]]);

      yield assert(
         assertion: $commentCast === [[$id1], [$id2]],
         description: 'Array parameter executes cleanly even when a trailing SQL comment mentions $1::text: ' . json_encode($commentCast)
      );

      // @ Float array round-trips under comma-decimal LC_NUMERIC when installed (`R1-01`)
      $previous = setlocale(LC_NUMERIC, '0');
      foreach (['pt_BR.UTF-8', 'pt_BR.utf8', 'de_DE.UTF-8', 'de_DE.utf8', 'fr_FR.UTF-8', 'fr_FR.utf8', 'es_ES.UTF-8', 'es_ES.utf8'] as $locale) {
         if (setlocale(LC_NUMERIC, $locale) !== false) {
            break;
         }
      }

      try {
         $floats = $run('SELECT unnest($1::double precision[]) AS n', [[1.5, 2.25]]);

         yield assert(
            assertion: $floats === [[1.5], [2.25]],
            description: 'Float array round-trips through live PostgreSQL regardless of LC_NUMERIC: ' . json_encode($floats)
         );
      }
      finally {
         if ($previous !== false) {
            setlocale(LC_NUMERIC, $previous);
         }
      }
   }
);
