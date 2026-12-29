<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Tests\PostgreSQLEncoderArrays;


use const INF;
use const LC_NUMERIC;
use const NAN;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function assert;
use function count;
use function fclose;
use function fopen;
use function pack;
use function setlocale;
use function str_repeat;
use function strlen;
use function substr;
use InvalidArgumentException;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Encoder;


return new Test(
   description: 'Database: PostgreSQL encoder formats 1D array parameters and leaves array OIDs backend-inferred',
   test: function () {
      $Encoder = new Encoder;
      $expected = static function (array $formats, array $values): string {
         $formatBytes = '';
         $binary = false;

         foreach ($formats as $format) {
            $formatBytes .= pack('n', $format);
            $binary = $binary || $format !== 0;
         }

         $formatCount = $formatBytes === '' || $binary === false
            ? pack('n', 0)
            : pack('n', count($formats)) . $formatBytes;
         $parameterCount = pack('n', count($values));
         $parameterBytes = '';

         foreach ($values as $value) {
            $parameterBytes .= pack('N', strlen($value)) . $value;
         }

         $resultFormatCount = pack('n', 0);
         $body = "\0s1\0{$formatCount}{$parameterCount}{$parameterBytes}{$resultFormatCount}";

         return 'B' . pack('N', strlen($body) + 4) . $body;
      };
      $bind = static fn (array $parameters, array $types = []): string => $Encoder->encode(Encoder::BIND, [
         'portal' => '',
         'statement' => 's1',
         'parameters' => $parameters,
         'types' => $types,
      ]);
      $refuse = static function (callable $Call): string {
         try {
            $Call();
         }
         catch (InvalidArgumentException $Exception) {
            return $Exception->getMessage();
         }

         return '';
      };

      // # Empty array & scalar element types
      yield assert(
         assertion: $bind([[]]) === $expected([0], ['{}'])
            && $bind([[null]]) === $expected([0], ['{NULL}'])
            && $bind([[true, false]]) === $expected([0], ['{t,f}'])
            && $bind([[0, -1, 42, PHP_INT_MAX, PHP_INT_MIN]])
               === $expected([0], ['{0,-1,42,' . PHP_INT_MAX . ',' . PHP_INT_MIN . '}'])
            && $bind([[1.5, NAN, INF, -INF]])
               === $expected([0], ['{1.5,NaN,Infinity,-Infinity}']),
         description: 'Empty, null, bool, 64-bit int and float/non-finite 1D arrays encode to canonical PostgreSQL array literals'
      );

      // # String escaping: empty, NULL literals, delimiters, quotes, backslashes, braces, whitespace, Unicode, UUID, SHA-256
      $hash = str_repeat('a', 64);
      $UUID = '550e8400-e29b-41d4-a716-446655440000';
      $strings = ['', 'NULL', 'null', 'a,b', 'a"b', 'a\\b', 'a\\"b', '{x}', ' sp ', "a\tb\nc", 'éçã🚀', $UUID, $hash];
      $literal = '{"","NULL","null","a,b","a\\"b","a\\\\b","a\\\\\\"b","{x}"," sp ","a' . "\tb\nc" . '","éçã🚀","' . $UUID . '","' . $hash . '"}';

      yield assert(
         assertion: $bind([$strings]) === $expected([0], [$literal]),
         description: 'String elements are double-quoted and backslash-escaped across every special character'
      );

      // # Sparse keys (e.g. from array_filter()) and mixed scalar/null values
      yield assert(
         assertion: $bind([[3 => 'x', 9 => 'y']]) === $expected([0], ['{"x","y"}'])
            && $bind([[1, 'two', true, null, 3.5]]) === $expected([0], ['{1,"two",t,NULL,3.5}']),
         description: 'Sparse integer keys iterate in order and mixed scalar/null elements encode cleanly'
      );

      // # Format selection always stays text (0) for arrays even with array or scalar OIDs
      yield assert(
         assertion: $bind([[1, 2]], [1016]) === $expected([0], ['{1,2}'])
            && $bind([['a']], [1009]) === $expected([0], ['{"a"}'])
            && $bind([[1, 2]], [23]) === $expected([0], ['{1,2}'])
            && $bind([42, [1, 2]], [23, 1016]) === $expected([1, 0], [pack('N', 42), '{1,2}']),
         description: 'Array parameters always use text format code 0 and coexist with binary sibling parameters'
      );

      // # Reject nested arrays, objects, open/closed resources, and NUL bytes in string elements
      $open = fopen('php://memory', 'r+');
      $closed = fopen('php://memory', 'r+');
      if ($closed !== false) {
         fclose($closed);
      }

      try {
         yield assert(
            assertion: $refuse(static fn () => $bind([[[1, 2]]])) !== ''
               && $refuse(static fn () => $bind([[new stdClass]])) !== ''
               && $refuse(static fn () => $bind([[$open]])) !== ''
               && $refuse(static fn () => $bind([[$closed]])) !== ''
               && $refuse(static fn () => $bind([["bad\0byte"]])) !== ''
               && $refuse(static fn () => $bind([new stdClass])) !== '',
            description: 'Nested arrays, objects, resources and NUL bytes inside array strings are refused fail-closed'
         );
      }
      finally {
         if ($open !== false) {
            fclose($open);
         }
      }

      // # Locale-independent float encoding (must always use `.` decimal separator, never `,`)
      $previous = setlocale(LC_NUMERIC, '0');
      $locales = [
         'pt_BR.UTF-8', 'pt_BR.utf8',
         'de_DE.UTF-8', 'de_DE.utf8',
         'fr_FR.UTF-8', 'fr_FR.utf8',
         'es_ES.UTF-8', 'es_ES.utf8',
         'it_IT.UTF-8', 'it_IT.utf8',
      ];
      foreach ($locales as $locale) {
         if (setlocale(LC_NUMERIC, $locale) !== false) {
            break;
         }
      }

      try {
         yield assert(
            assertion: $bind([1.5]) === $expected([0], ['1.5'])
               && $bind([[1.5, 2.25]]) === $expected([0], ['{1.5,2.25}']),
            description: 'Float scalar and array elements encode with a dot decimal point regardless of LC_NUMERIC'
         );
      }
      finally {
         if ($previous !== false) {
            setlocale(LC_NUMERIC, $previous);
         }
      }

      // # Driver OID inference leaves arrays and array casts backend-inferred (OID 0)
      $Database = new SQL;
      $parse = static fn (string $statement, string $SQL, array $types): string => $Encoder->encode(Encoder::PARSE, [
         'statement' => $statement,
         'sql' => $SQL,
         'types' => $types,
      ]);

      $SQL = 'SELECT id FROM items WHERE id = ANY($1)';
      $Operation = $Database->query($SQL, [[1, 2]]);
      $expectedParse = $parse($Operation->statement, $SQL, [0]);

      yield assert(
         assertion: substr($Operation->write, 0, strlen($expectedParse)) === $expectedParse,
         description: 'Array parameter in = ANY($1) declares OID 0 for backend inference'
      );

      // @ Non-empty array parameter ignores scalar/array casts and comments (`M5a`)
      $arrayCases = [
         ['SELECT id FROM items WHERE id = ANY($1::bigint[])', [[1, 2]]],
         ['SELECT $1::int ARRAY AS arr', [[1, 2]]],
         ['SELECT $1::char(64)[] AS arr', [['abc']]],
         ['SELECT id FROM items WHERE id = ANY($1) -- $1::text', [[1, 2]]],
         ["SELECT '\$1::int', id FROM items WHERE id = ANY(\$1)", [[1, 2]]],
      ];

      foreach ($arrayCases as [$caseSQL, $caseParams]) {
         $Op = new SQL()->query($caseSQL, $caseParams);
         $expectedParse = $parse($Op->statement, $caseSQL, [0]);

         yield assert(
            assertion: substr($Op->write, 0, strlen($expectedParse)) === $expectedParse,
            description: "Array parameter declares OID 0 for `{$caseSQL}`"
         );
      }

      // @ Null parameter with typmod or SQL-standard ARRAY casts declares OID 0 (`R1-03`)
      $nullArrayCasts = [
         'SELECT $1::double precision[] AS arr',
         'SELECT $1::double precision ARRAY AS arr',
         'SELECT $1::char(64)[] AS arr',
         'SELECT $1::char(64) ARRAY AS arr',
         'SELECT $1::varchar(80)[] AS arr',
         'SELECT $1::bpchar(64)[] AS arr',
         'SELECT $1::character varying(80)[] AS arr',
         'SELECT $1::integer ARRAY AS arr',
         'SELECT $1::bigint ARRAY AS arr',
         'SELECT $1::boolean ARRAY AS arr',
      ];

      foreach ($nullArrayCasts as $castSQL) {
         $Op = new SQL()->query($castSQL, [null]);
         $expectedParse = $parse($Op->statement, $castSQL, [0]);

         yield assert(
            assertion: substr($Op->write, 0, strlen($expectedParse)) === $expectedParse,
            description: "Null parameter declares OID 0 for array cast `{$castSQL}`"
         );
      }

      // @ Null parameter with scalar casts (including typmod and nearby ARRAY literals) keeps scalar OIDs
      $nullScalarCasts = [
         ['SELECT $1::char(64) AS v', 25],
         ['SELECT $1::varchar(80) AS v', 25],
         ['SELECT $1::double precision AS v', 701],
         ['SELECT $1::int AS array_col', 23],
         ['SELECT $1::int WHERE ARRAY[1] = ARRAY[1]', 23],
      ];

      foreach ($nullScalarCasts as [$scalarSQL, $expectedOID]) {
         $Op = new SQL()->query($scalarSQL, [null]);
         $expectedParse = $parse($Op->statement, $scalarSQL, [$expectedOID]);

         yield assert(
            assertion: substr($Op->write, 0, strlen($expectedParse)) === $expectedParse,
            description: "Null parameter preserves scalar OID {$expectedOID} for `{$scalarSQL}`"
         );
      }

      // @ Same SQL with null vs array shares identical prepared statement identity on typmod/ARRAY casts
      foreach (['SELECT $1::varchar(80)[] AS arr', 'SELECT $1::char(64)[] AS arr', 'SELECT $1::integer ARRAY AS arr'] as $sharedSQL) {
         $OpNull = new SQL()->query($sharedSQL, [null]);
         $OpArr = new SQL()->query($sharedSQL, [['abc']]);

         yield assert(
            assertion: $OpNull->statement !== ''
               && $OpNull->statement === $OpArr->statement,
            description: "Null and array values share one statement name for `{$sharedSQL}`"
         );
      }

      // # Same SQL with different array sizes produces the exact same prepared statement identity
      $SQL = 'SELECT id FROM items WHERE id = ANY($1)';
      $OpSmall = new SQL()->query($SQL, [[1]]);
      $OpEmpty = new SQL()->query($SQL, [[]]);
      $OpMany = new SQL()->query($SQL, [[1, 2, 3, 4, 5]]);

      yield assert(
         assertion: $OpSmall->statement !== ''
            && $OpSmall->statement === $OpEmpty->statement
            && $OpEmpty->statement === $OpMany->statement,
         description: 'All array lengths share a single prepared statement name'
      );
   }
);
