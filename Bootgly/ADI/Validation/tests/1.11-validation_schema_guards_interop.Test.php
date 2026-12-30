<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Validation\Condition;
use Bootgly\ADI\Validation\Renderer;
use Bootgly\ADI\Validation\Schema;
use Bootgly\ADI\Validation\Schema\Specification;
use Bootgly\ADI\Validators\Boolean;
use Bootgly\ADI\Validators\Date;
use Bootgly\ADI\Validators\Email;
use Bootgly\ADI\Validators\In;
use Bootgly\ADI\Validators\Integer;
use Bootgly\ADI\Validators\Keys;
use Bootgly\ADI\Validators\Length;
use Bootgly\ADI\Validators\Maximum;
use Bootgly\ADI\Validators\Minimum;
use Bootgly\ADI\Validators\Regex;
use Bootgly\ADI\Validators\Required;
use Bootgly\ADI\Validators\Text;
use Bootgly\ADI\Validators\URL;
use Bootgly\ADI\Validators\UUID;


return new Test(
   description: 'It should fail closed on unsupported keywords, cyclic/deep refs, DAG/hostile bounds and interoperate with Renderer',
   test: new Assertions(Case: function (): Generator {
      $throws = static function (Closure $Action): bool {
         try {
            $Action();

            return false;
         }
         catch (InvalidArgumentException) {
            return true;
         }
      };

      // @ Fail-closed unsupported keywords, embedded $id and $vocabulary (L2-11)
      yield new Assertion(description: 'Unsupported keywords, embedded $id and $vocabulary throw InvalidArgumentException upfront even in unvisited branches')
         ->expect([
            $throws(static fn () => Schema::check(['maxLenght' => 5], 'hi')),
            $throws(static fn () => Schema::check(['patternProperties' => ['^a' => ['type' => 'string']]], ['a' => 'x'])),
            $throws(static fn () => Schema::check(['unevaluatedProperties' => false], [])),
            $throws(static fn () => Schema::check(['$vocabulary' => ['https://example.com/v' => true]], 'x')),
            $throws(static fn () => Schema::check(['$id' => 123], 'x')),
            $throws(static fn () => Schema::check(['properties' => ['a' => ['$id' => 'https://example.com/sub']]], [])),
            $throws(static fn () => Schema::check(['$defs' => ['sub' => ['$id' => 'https://example.com/sub']]], [])),
            $throws(static fn () => Schema::check(['if' => true, 'then' => true, 'else' => ['unknownKeyword' => 1]], 'x')),
            $throws(static fn () => Schema::check(['$defs' => ['unused' => ['badKey' => true]], 'type' => 'string'], 'ok')),
            $throws(static fn () => Schema::check(
               ['type' => 'object'],
               ['kind' => 'a'],
               ['kind' => ['a' => true, 'b' => ['typoKeyword' => 1]]]
            )),
         ])
         ->to->be(array_fill(0, 10, true))
         ->assert();

      // @ Invalid schema structures, keyword argument types, stdClass-mode arrays & duplicates (L2-10)
      yield new Assertion(description: 'Invalid schema shapes, keyword types, duplicates, stdClass-mode arrays and options throw InvalidArgumentException')
         ->expect([
            $throws(static fn () => Schema::check(['string'], 'x')), // @phpstan-ignore argument.type
            $throws(static fn () => Schema::check([1 => 'x'], 'x')), // @phpstan-ignore argument.type
            $throws(static fn () => Schema::check(['$defs' => 'bad'], 1)),
            $throws(static fn () => Schema::check(['$ref' => 123], 1)),
            $throws(static fn () => Schema::check(['type' => 'int'], 1)),
            $throws(static fn () => Schema::check(['type' => []], 1)),
            $throws(static fn () => Schema::check(['type' => [123]], 1)),
            $throws(static fn () => Schema::check(['type' => ['string', 'string']], 'a')),
            $throws(static fn () => Schema::check(['enum' => 'not-a-list'], 1)),
            $throws(static fn () => Schema::check(['pattern' => 123], 'a')),
            $throws(static fn () => Schema::check(['minimum' => '1'], 1)),
            $throws(static fn () => Schema::check(['maximum' => INF], 1)),
            $throws(static fn () => Schema::check(['multipleOf' => 0], 1)),
            $throws(static fn () => Schema::check(['multipleOf' => -2], 4)),
            $throws(static fn () => Schema::check(['multipleOf' => NAN], 1)),
            $throws(static fn () => Schema::check(['multipleOf' => INF], 1)),
            $throws(static fn () => Schema::check(['minLength' => -1], 'a')),
            $throws(static fn () => Schema::check(['minLength' => 1.5], 'a')),
            $throws(static fn () => Schema::check(['uniqueItems' => 'yes'], [])),
            $throws(static fn () => Schema::check(['items' => 123], [])),
            $throws(static fn () => Schema::check(['properties' => 'bad'], [])),
            $throws(static fn () => Schema::check(['required' => 'a'], [])),
            $throws(static fn () => Schema::check(['required' => [1]], [])),
            $throws(static fn () => Schema::check(['required' => ['a', 'a']], [])),
            $throws(static fn () => Schema::check(['dependentRequired' => 'bad'], [])),
            $throws(static fn () => Schema::check(['dependentRequired' => ['a' => 'b']], [])),
            $throws(static fn () => Schema::check(['dependentRequired' => ['a' => [1]]], [])),
            $throws(static fn () => Schema::check(['dependentRequired' => ['a' => ['b', 'b']]], [])),
            $throws(static fn () => Schema::check(['format' => 'hostname'], 'example.com')),
            $throws(static fn () => Schema::check(['allOf' => []], 1)),
            $throws(static fn () => Schema::check(['prefixItems' => []], [])),
            $throws(static fn () => Schema::check(['const' => NAN], 1)),
            $throws(static fn () => Schema::check(['enum' => [INF]], 1)),
            $throws(static fn () => Schema::check(json_decode('{"properties":[]}'), [])),
            $throws(static fn () => Schema::check(json_decode('{"$defs":[]}'), [])),
            $throws(static fn () => Schema::check(json_decode('{"definitions":[]}'), [])),
            $throws(static fn () => Schema::check(json_decode('{"dependentRequired":[]}'), [])),
            $throws(static fn () => Schema::check(json_decode('{"items":[]}'), [])),
            $throws(static fn () => Schema::check(json_decode('{"allOf":[[]]}'), [])),
            $throws(static fn () => Schema::check(true, 1, depth: 0)),
            $throws(static fn () => Schema::check(true, 1, limit: 0)),
            $throws(static fn () => Schema::extract(true, 1, '')),
            $throws(static fn () => Schema::extract(true, 1, 'x-ref', depth: 0)),
            $throws(static fn () => Schema::extract(true, 1, 'x-ref', limit: 0)),
            $throws(static fn () => Specification::prepare([], depth: 0)),
            $throws(static fn () => Specification::prepare([], limit: 0)),
            $throws(static fn () => Specification::encode(1, depth: 0)),
         ])
         ->to->be(array_fill(0, 47, true))
         ->assert();

      // @ Remote, malformed, missing and non-schema $ref targets
      $baseWithProps = [
         '$defs' => ['ok' => ['type' => 'string']],
         'title' => 'Doc',
         'properties' => ['a' => ['type' => 'string']],
         'examples' => [['a' => 'x']],
      ];

      yield new Assertion(description: 'Remote, relative, anchor, bad-escape, missing and non-schema $ref targets throw InvalidArgumentException')
         ->expect([
            $throws(static fn () => Schema::check(['$ref' => 'https://example.com/s.json'], 1)),
            $throws(static fn () => Schema::check(['$ref' => './local.json'], 1)),
            $throws(static fn () => Schema::check(['$ref' => '#anchor'], 1)),
            $throws(static fn () => Schema::check(['$ref' => '#/$defs/bad%ZZ'], 1)),
            $throws(static fn () => Schema::check(['$ref' => '#/$defs/bad~2'], 1)),
            $throws(static fn () => Schema::check($baseWithProps + ['$ref' => '#/$defs/missing'], 1)),
            $throws(static fn () => Schema::check($baseWithProps + ['$ref' => '#/properties'], 1)),
            $throws(static fn () => Schema::check($baseWithProps + ['$ref' => '#/$defs'], 1)),
            $throws(static fn () => Schema::check($baseWithProps + ['$ref' => '#/title'], 1)),
            $throws(static fn () => Schema::check($baseWithProps + ['$ref' => '#/examples/0'], 1)),
         ])
         ->to->be(array_fill(0, 10, true))
         ->assert();

      // @ Direct, mutual, combinator-mediated, percent-decoy cycles & 4,000-entry $ref chains (R1-02, R1-04) vs allowed diamond DAG
      $longChainDefs = ['n0' => ['type' => 'integer']];
      for ($i = 1; $i <= 4000; $i++) {
         $prev = $i - 1;
         $longChainDefs["n{$i}"] = ['$ref' => "#/\$defs/n{$prev}"];
      }
      $longChainSchema = ['$defs' => $longChainDefs, '$ref' => '#/$defs/n4000'];

      $topDownDefs = [];
      for ($i = 0; $i < 4000; $i++) {
         $next = $i + 1;
         $topDownDefs["m{$i}"] = ['$ref' => "#/\$defs/m{$next}"];
      }
      $topDownDefs['m4000'] = ['type' => 'integer'];
      $topDownSchema = ['$defs' => $topDownDefs, '$ref' => '#/$defs/m0'];

      yield new Assertion(description: 'Unguarded $ref cycles (incl. percent-decoy) and 4000-deep $ref chains fail closed while diamond DAG passes')
         ->expect([
            $throws(static fn () => Schema::check(['$ref' => '#'], 1)),
            $throws(static fn () => Schema::check([
               '$defs' => [
                  'a' => ['$ref' => '#/$defs/b'],
                  'b' => ['$ref' => '#/$defs/a'],
               ],
               'type' => 'string',
            ], 'ok')),
            $throws(static fn () => Schema::check([
               '$defs' => [
                  'a b' => ['type' => 'string'],
                  'a%20b' => ['$ref' => '#/$defs/a%2520b'],
               ],
               'type' => 'string',
            ], 'ok')),
            $throws(static fn () => Schema::check([
               '$defs' => [
                  'a' => ['allOf' => [['$ref' => '#/$defs/a']]],
               ],
               '$ref' => '#/$defs/a',
            ], 1)),
            $throws(static fn () => Schema::check([
               '$defs' => [
                  'a' => ['if' => ['$ref' => '#/$defs/b'], 'then' => true],
                  'b' => ['not' => ['$ref' => '#/$defs/a']],
               ],
               'type' => 'string',
            ], 'ok')),
            $throws(static fn () => Schema::check($longChainSchema, 1)),
            $throws(static fn () => Schema::check($topDownSchema, 1)),
            Schema::check([
               '$defs' => ['id' => ['type' => 'integer', 'minimum' => 1]],
               'allOf' => [
                  ['$ref' => '#/$defs/id'],
                  ['$ref' => '#/$defs/id'],
               ],
            ], 42),
         ])
         ->to->be([true, true, true, true, true, true, true, []])
         ->assert();

      // @ R1-07 + R3-02 + R4-01: deep non-cyclic schema, 16-level DAG, x-* stdClass DAG & deferred-unwrap O($depth*$limit) cyclic/deep schemas
      $deepSchema = ['type' => 'integer'];
      for ($i = 0; $i < 5; $i++) {
         $deepSchema = ['properties' => ['a' => $deepSchema]];
      }
      $Dag = (object) ['type' => 'integer'];
      for ($i = 0; $i < 16; $i++) {
         $Dag = (object) ['anyOf' => [$Dag, $Dag]];
      }
      $MetaLeafMap = ['type' => 'integer'];
      for ($i = 0; $i < 2000; $i++) {
         $MetaLeafMap["x-k{$i}"] = 1;
      }
      $MetaDag = (object) $MetaLeafMap;
      for ($i = 0; $i < 11; $i++) {
         $MetaDag = (object) ['allOf' => [$MetaDag, $MetaDag]];
      }

      // # R4-01 + R5-01: cyclic array & deep stdClass with props/child FIRST must hit `node limit` upfront (never `maximum depth`)
      $cyclicProps = ['child' => null];
      $cyclicWide = ['properties' => null];
      for ($i = 0; $i < 4500; $i++) {
         $cyclicProps["p{$i}"] = true;
         $cyclicWide["x-{$i}"] = 1;
      }
      $cyclicWide['properties'] = $cyclicProps;
      $cyclicWide['properties']['child'] = &$cyclicWide;

      $cyclicMsg = '';
      try {
         Schema::check($cyclicWide, [], limit: 10_000);
      }
      catch (InvalidArgumentException $Exception) {
         $cyclicMsg = $Exception->getMessage();
      }

      $WideDeepStd = (object) ['type' => 'integer'];
      for ($level = 0; $level < 10; $level++) {
         $props = ['child' => $WideDeepStd];
         for ($i = 0; $i < 1500; $i++) {
            $props["p{$i}"] = true;
         }
         $node = ['properties' => (object) $props];
         for ($i = 0; $i < 1500; $i++) {
            $node["x-{$i}"] = 1;
         }
         $WideDeepStd = (object) $node;
      }
      $wideDeepMsg = '';
      try {
         Schema::check($WideDeepStd, [], depth: 8, limit: 10_000);
      }
      catch (InvalidArgumentException $Exception) {
         $wideDeepMsg = $Exception->getMessage();
      }

      yield new Assertion(description: 'Deep non-cyclic schemas, DAGs and wide cyclic/deep schemas enforce upfront $nodes reservation against $limit')
         ->expect([
            $throws(static fn () => Schema::check($deepSchema, [], depth: 2)),
            $throws(static fn () => Schema::check($Dag, 1, limit: 1000)),
            $throws(static fn () => Schema::check($MetaDag, 1, limit: 10_000)),
            str_contains($cyclicMsg, 'node limit 10000 exceeded'),
            str_contains($wideDeepMsg, 'node limit 10000 exceeded'),
         ])
         ->to->be([true, true, true, true, true])
         ->assert();

      // @ R1-06 + R2-L3-02: bounded UTF-8-safe error-string truncation on oversized const/enum & extract() tag budget
      $hugeConst = str_repeat('x', 2000);
      $constIssue = Schema::check(['const' => $hugeConst], 'other');
      $hugeUtf8Const = str_repeat('é', 200);
      $utf8ConstIssue = Schema::check(['const' => $hugeUtf8Const], 'other');
      $hugeEmojiConst = str_repeat('🚀', 100);
      $emojiConstIssue = Schema::check(['const' => $hugeEmojiConst], 'other');
      $hugeEnum = [];
      for ($i = 0; $i < 200; $i++) {
         $hugeEnum[] = "entry_{$i}_" . str_repeat('é', 10);
      }
      $enumIssue = Schema::check(['enum' => $hugeEnum], 'none');

      yield new Assertion(description: 'const/enum failure previews stay bounded, preserve valid UTF-8 boundaries and charge extract() tag encoding')
         ->expect([
            strlen($constIssue[0] ?? '') < 300 && str_ends_with($constIssue[0] ?? '', '...'),
            preg_match('//u', $utf8ConstIssue[0] ?? '') === 1 && str_ends_with($utf8ConstIssue[0] ?? '', '...'),
            preg_match('//u', $emojiConstIssue[0] ?? '') === 1 && str_ends_with($emojiConstIssue[0] ?? '', '...'),
            strlen($enumIssue[0] ?? '') < 310 && preg_match('//u', $enumIssue[0] ?? '') === 1 && str_ends_with($enumIssue[0] ?? '', '...]'),
            $throws(static fn () => Schema::extract(['x-big' => range(1, 50)], 'v', 'x-big', limit: 10)),
         ])
         ->to->be([true, true, true, true, true])
         ->assert();

      // @ R2-01 + R3-03 + R3-04 + R3-09: bounded object scans (additionalProperties: false, required, standalone dependentRequired, properties-only miss loops) & bounded empty-[] diamond
      $largeObject = [];
      for ($i = 0; $i < 500; $i++) {
         $largeObject["k{$i}"] = $i;
      }
      $addFalseDirect = Schema::check(['type' => 'object', 'additionalProperties' => false], $largeObject, limit: 10);
      $addFalseNot = Schema::check(['not' => ['type' => 'object', 'additionalProperties' => false]], $largeObject, limit: 10);

      $depKeys = [];
      for ($i = 0; $i < 20; $i++) {
         $depKeys[] = "req{$i}";
      }
      $depDiamondDefs = [
         'leaf' => [
            'type' => 'object',
            'required' => $depKeys,
            'dependentRequired' => ['trigger' => $depKeys],
         ],
      ];
      for ($i = 1; $i <= 7; $i++) {
         $prev = $i === 1 ? 'leaf' : 'd' . ($i - 1);
         $depDiamondDefs["d{$i}"] = ['allOf' => [['$ref' => "#/\$defs/{$prev}"], ['$ref' => "#/\$defs/{$prev}"]]];
      }
      $depDiamondSchema = ['$defs' => $depDiamondDefs, '$ref' => '#/$defs/d7'];
      $depDiamondIssues = Schema::check($depDiamondSchema, ['trigger' => 1], limit: 120);

      // # R3-09: standalone dependentRequired-only runtime limit (no `required` in leaf)
      $depOnlyDiamondDefs = [
         'leaf' => [
            'type' => 'object',
            'dependentRequired' => ['trigger' => $depKeys],
         ],
      ];
      for ($i = 1; $i <= 7; $i++) {
         $prev = $i === 1 ? 'leaf' : 'd' . ($i - 1);
         $depOnlyDiamondDefs["d{$i}"] = ['allOf' => [['$ref' => "#/\$defs/{$prev}"], ['$ref' => "#/\$defs/{$prev}"]]];
      }
      $depOnlySchema = ['$defs' => $depOnlyDiamondDefs, '$ref' => '#/$defs/d7'];
      $depOnlyDirect = Schema::check($depOnlySchema, ['trigger' => 1], limit: 120);
      $depOnlyNot = Schema::check(['$defs' => $depOnlyDiamondDefs, 'not' => ['$ref' => '#/$defs/d7']], ['trigger' => 1], limit: 120);

      // # R3-04: properties-only miss loops charge `$visits` in both branches (|props| < |entries| & |entries| <= |props|) for check() and extract()
      $missProps = [];
      for ($i = 0; $i < 25; $i++) {
         $missProps["p{$i}"] = true;
      }
      $missDiamondDefs = ['leaf' => ['type' => 'object', 'properties' => $missProps]];
      for ($i = 1; $i <= 4; $i++) {
         $prev = $i === 1 ? 'leaf' : 'd' . ($i - 1);
         $missDiamondDefs["d{$i}"] = ['allOf' => [['$ref' => "#/\$defs/{$prev}"], ['$ref' => "#/\$defs/{$prev}"]]];
      }
      $missDiamondSchema = ['$defs' => $missDiamondDefs, '$ref' => '#/$defs/d4'];
      $missDiamondNot = ['$defs' => $missDiamondDefs, 'not' => ['$ref' => '#/$defs/d4']];
      $missEntriesSmall = [];
      for ($i = 0; $i < 20; $i++) {
         $missEntriesSmall["other{$i}"] = $i;
      }
      $missEntriesLarge = [];
      for ($i = 0; $i < 40; $i++) {
         $missEntriesLarge["other{$i}"] = $i;
      }
      $missSmallDirect = Schema::check($missDiamondSchema, $missEntriesSmall, limit: 120);
      $missSmallNot = Schema::check($missDiamondNot, $missEntriesSmall, limit: 120);
      $missLargeDirect = Schema::check($missDiamondSchema, $missEntriesLarge, limit: 120);
      $missLargeNot = Schema::check($missDiamondNot, $missEntriesLarge, limit: 120);

      // # R3-03: empty `[]` against large `allOf`/`anyOf` diamond stays bounded by `$limit` (no O(limit^2) pin scan)
      $emptyDiamondDefs = ['leaf' => ['anyOf' => [['type' => 'string'], ['type' => 'integer']]]];
      for ($i = 1; $i <= 9; $i++) {
         $prev = $i === 1 ? 'leaf' : 'd' . ($i - 1);
         $emptyDiamondDefs["d{$i}"] = ['allOf' => [['$ref' => "#/\$defs/{$prev}"], ['$ref' => "#/\$defs/{$prev}"]]];
      }
      $emptyDiamondSchema = ['$defs' => $emptyDiamondDefs, '$ref' => '#/$defs/d9'];
      $emptyDiamondIssues = Schema::check($emptyDiamondSchema, [], limit: 150);

      $objDiamondDefs = ['leaf' => ['type' => 'object']];
      for ($i = 1; $i <= 10; $i++) {
         $prev = $i === 1 ? 'leaf' : 'd' . ($i - 1);
         $objDiamondDefs["d{$i}"] = ['allOf' => [['$ref' => "#/\$defs/{$prev}"], ['$ref' => "#/\$defs/{$prev}"]]];
      }
      $objDiamondSchema = ['$defs' => $objDiamondDefs, '$ref' => '#/$defs/d10'];
      $bigObjArray = [];
      for ($i = 0; $i < 5000; $i++) {
         $bigObjArray["f{$i}"] = $i;
      }
      $BigStdObj = (object) $bigObjArray;

      yield new Assertion(description: 'additionalProperties:false, required, dependentRequired, properties-only misses and empty-[] diamonds enforce $limit')
         ->expect([
            count($addFalseDirect) === 10 && str_contains($addFalseDirect[9], 'validation limit 10 exceeded'),
            count($addFalseNot) === 9 && str_contains($addFalseNot[8], 'validation limit 10 exceeded'),
            str_contains($depDiamondIssues[count($depDiamondIssues) - 1] ?? '', 'validation limit 120 exceeded'),
            str_contains($depOnlyDirect[count($depOnlyDirect) - 1] ?? '', 'validation limit 120 exceeded'),
            str_contains($depOnlyNot[count($depOnlyNot) - 1] ?? '', 'validation limit 120 exceeded'),
            $missSmallDirect,
            $missSmallNot,
            $missLargeDirect,
            $missLargeNot,
            $throws(static fn () => Schema::extract($missDiamondSchema, $missEntriesSmall, 'x-ref', limit: 120)),
            $throws(static fn () => Schema::extract($missDiamondSchema, $missEntriesLarge, 'x-ref', limit: 120)),
            str_contains($emptyDiamondIssues[count($emptyDiamondIssues) - 1] ?? '', 'validation limit 150 exceeded'),
            $throws(static fn () => Schema::check($depDiamondSchema, ['trigger' => 1], limit: 50)),
            $throws(static fn () => Schema::check(['required' => $depKeys], [], limit: 10)),
            Schema::check($objDiamondSchema, $bigObjArray, limit: 10_000),
            Schema::check($objDiamondSchema, $BigStdObj, limit: 10_000),
            Schema::extract($objDiamondSchema, $BigStdObj, 'x-ref', limit: 10_000),
         ])
         ->to->be([
            true,
            true,
            true,
            true,
            true,
            ['$: validation limit 120 exceeded'],
            ['$: validation limit 120 exceeded'],
            ['$: validation limit 120 exceeded'],
            ['$: validation limit 120 exceeded'],
            true,
            true,
            true,
            true,
            true,
            [],
            [],
            [],
         ])
         ->assert();

      // @ R2-05: call-stack amplification ($frames cap) vs positive 64-hop $ref chain & 64-deep data boundary
      $ampDefs = ['a0' => ['type' => 'integer']];
      for ($i = 1; $i <= 63; $i++) {
         $prev = $i - 1;
         $nestedAll = ['$ref' => "#/\$defs/a{$prev}"];
         for ($j = 0; $j < 62; $j++) {
            $nestedAll = ['allOf' => [$nestedAll]];
         }
         $ampDefs["a{$i}"] = $nestedAll;
      }
      $ampSchema = ['$defs' => $ampDefs, '$ref' => '#/$defs/a63'];

      $recursiveAllOf = ['properties' => ['child' => ['$ref' => '#/$defs/node']]];
      for ($j = 0; $j < 6; $j++) {
         $recursiveAllOf = ['allOf' => [$recursiveAllOf]];
      }
      $recursiveAmpSchema = ['$defs' => ['node' => $recursiveAllOf], '$ref' => '#/$defs/node'];
      $deep6 = [];
      for ($i = 0; $i < 6; $i++) {
         $deep6 = ['child' => $deep6];
      }

      $chain64Defs = ['c0' => ['type' => 'integer']];
      for ($i = 1; $i <= 63; $i++) {
         $prev = $i - 1;
         $chain64Defs["c{$i}"] = ['$ref' => "#/\$defs/c{$prev}"];
      }
      $chain64Schema = ['$defs' => $chain64Defs, '$ref' => '#/$defs/c63'];
      $chain65Defs = $chain64Defs + ['c64' => ['$ref' => '#/$defs/c63']];
      $chain65Schema = ['$defs' => $chain65Defs, '$ref' => '#/$defs/c64'];

      $data64 = [];
      for ($i = 0; $i < 64; $i++) {
         $data64 = ['child' => $data64];
      }
      $tree64Schema = [
         '$defs' => [
            'node' => [
               'type' => 'object',
               'properties' => ['child' => ['$ref' => '#/$defs/node']],
            ],
         ],
         '$ref' => '#/$defs/node',
      ];

      // # R3-07: top-down vs bottom-up 46-hop × 3-nested-allOf `$defs` parity (same `$frames` counting)
      $bottomUp46Defs = ['b0' => ['type' => 'integer']];
      for ($i = 1; $i <= 46; $i++) {
         $prev = $i - 1;
         $bottomUp46Defs["b{$i}"] = ['allOf' => [['allOf' => [['allOf' => [['$ref' => "#/\$defs/b{$prev}"]]]]]]];
      }
      $bottomUp46Schema = ['$defs' => $bottomUp46Defs, '$ref' => '#/$defs/b46'];

      $topDown46Defs = [];
      for ($i = 0; $i < 46; $i++) {
         $next = $i + 1;
         $topDown46Defs["t{$i}"] = ['allOf' => [['allOf' => [['allOf' => [['$ref' => "#/\$defs/t{$next}"]]]]]]];
      }
      $topDown46Defs['t46'] = ['type' => 'integer'];
      $topDown46Schema = ['$defs' => $topDown46Defs, '$ref' => '#/$defs/t0'];

      yield new Assertion(description: 'Call-stack amplification aborts cleanly while 64-hop $ref chains, 46-hop top-down/bottom-up parity (incl. depth:50) and 64-deep data pass')
         ->expect([
            $throws(static fn () => Schema::check($ampSchema, 1, depth: 64, limit: 100_000)),
            Schema::check($recursiveAmpSchema, $deep6, depth: 8),
            $throws(static fn () => Schema::extract($recursiveAmpSchema, $deep6, 'x-ref', depth: 8)),
            Schema::check($chain64Schema, 42, depth: 64),
            $throws(static fn () => Schema::check($chain65Schema, 42, depth: 64)),
            Schema::check($bottomUp46Schema, 42, depth: 64),
            Schema::check($topDown46Schema, 42, depth: 64),
            Schema::check($bottomUp46Schema, 42, depth: 50),
            Schema::check($topDown46Schema, 42, depth: 50),
            $throws(static fn () => Schema::check($bottomUp46Schema, 42, depth: 45)),
            $throws(static fn () => Schema::check($topDown46Schema, 42, depth: 45)),
            Schema::check($tree64Schema, $data64, depth: 64),
         ])
         ->to->be([
            true,
            ['$.child.child.child.child: maximum depth 8 exceeded'],
            true,
            [],
            true,
            [],
            [],
            [],
            [],
            true,
            true,
            [],
         ])
         ->assert();

      // @ R2-07 + R2-L3-02 + R3-09: Stage-2 guard branches and shared Stage-1 + Stage-2 `$nodes` budget
      $stageNodes = ['properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'integer'], 'c' => ['type' => 'integer'], 'd' => ['type' => 'integer']]];
      $manyStages = ['k' => []];
      for ($i = 0; $i < 15; $i++) {
         $manyStages['k']["s{$i}"] = $stageNodes;
      }
      $stage1Props = [];
      for ($i = 0; $i < 12; $i++) {
         $stage1Props["f{$i}"] = ['type' => 'integer'];
      }
      $stage1Forty = ['type' => 'object', 'properties' => $stage1Props];
      $stage2Fifteen = [
         'k' => [
            'a' => [
               'type' => 'object',
               'properties' => [
                  'x0' => ['type' => 'integer'],
                  'x1' => ['type' => 'integer'],
                  'x2' => ['type' => 'integer'],
                  'x3' => ['type' => 'integer'],
               ],
            ],
         ],
      ];

      yield new Assertion(description: 'Stage-2 validation guards reject malformed stage configs and share one $limit node budget with Stage 1')
         ->expect([
            $throws(static fn () => Schema::check(['type' => 'object'], [], ['' => ['a' => true]])),
            $throws(static fn () => Schema::check(['type' => 'object'], [], [0 => ['a' => true]])), // @phpstan-ignore argument.type
            $throws(static fn () => Schema::check(['type' => 'object'], [], ['k' => 'bad'])), // @phpstan-ignore argument.type
            $throws(static fn () => Schema::check(['type' => 'object'], [], ['k' => ['a' => 123]])), // @phpstan-ignore argument.type
            $throws(static fn () => Schema::check(['type' => 'object'], ['k' => 's0'], $manyStages, limit: 50)),
            Schema::check($stage1Forty, ['k' => 'a'], limit: 50),
            Schema::check($stage2Fifteen['k']['a'], ['k' => 'a'], limit: 50),
            $throws(static fn () => Schema::check($stage1Forty, ['k' => 'a'], $stage2Fifteen, limit: 50)),
         ])
         ->to->be([true, true, true, true, true, [], [], true])
         ->assert();

      // @ Hostile depth & visit limits — never inverted inside not/if/anyOf/oneOf/contains/allOf/stages
      $deep = 'leaf';
      for ($i = 0; $i < 10; $i++) {
         $deep = ['child' => $deep];
      }
      $deepTreeSchema = [
         '$defs' => [
            'node' => [
               'type' => 'object',
               'properties' => ['child' => ['$ref' => '#/$defs/node']],
            ],
         ],
         '$ref' => '#/$defs/node',
      ];
      $cyclicValue = [];
      $cyclicValue['child'] = &$cyclicValue;

      $CyclicSchema = new stdClass;
      $CyclicSchema->items = $CyclicSchema;

      $limitArraySchema = ['type' => 'array', 'items' => ['type' => 'integer']];
      $bigList = range(1, 50);

      $stageLimitStages = [
         'a' => ['x' => ['properties' => ['items' => $limitArraySchema]]],
         'b' => ['y' => ['required' => ['neverReached']]],
      ];

      yield new Assertion(description: 'Hostile deep/cyclic payloads and visit caps never invert across all combinators, stages and extract()')
         ->expect([
            Schema::check($deepTreeSchema, $deep, depth: 3),
            Schema::check(['$defs' => $deepTreeSchema['$defs'], 'not' => ['$ref' => '#/$defs/node']], $deep, depth: 3),
            Schema::check(['$defs' => $deepTreeSchema['$defs'], 'if' => ['$ref' => '#/$defs/node'], 'then' => false, 'else' => true], $deep, depth: 3),
            Schema::check($deepTreeSchema, $cyclicValue, depth: 4),
            Schema::check($limitArraySchema, $bigList, limit: 10),
            Schema::check(['not' => $limitArraySchema], $bigList, limit: 10),
            Schema::check(['anyOf' => [$limitArraySchema, ['type' => 'array']]], $bigList, limit: 10),
            Schema::check(['oneOf' => [$limitArraySchema, ['type' => 'array']]], $bigList, limit: 10),
            Schema::check(['allOf' => [$limitArraySchema, ['minItems' => 100]]], $bigList, limit: 10),
            Schema::check(['type' => 'array', 'contains' => $limitArraySchema, 'minContains' => 0], [$bigList], limit: 10),
            Schema::check(['not' => ['uniqueItems' => true]], [range(1, 30), range(1, 30)], limit: 10),
            Schema::check(['not' => ['const' => []]], $deep, depth: 3),
            Schema::check(['not' => ['enum' => [[]]]], $deep, depth: 3),
            Schema::check(['type' => 'object'], ['a' => 'x', 'b' => 'y', 'items' => $bigList], $stageLimitStages, limit: 20),
            $throws(static fn () => Schema::check($CyclicSchema, [])),
            $throws(static fn () => Schema::extract($deepTreeSchema, $deep, 'x-ref', depth: 3)),
            $throws(static fn () => Schema::extract(['type' => 'array', 'items' => ['x-ref' => 'item']], $bigList, 'x-ref', limit: 10)),
            $throws(static fn () => Schema::extract(['anyOf' => [$limitArraySchema]], $bigList, 'x-ref', limit: 10)),
            $throws(static fn () => Schema::extract(['oneOf' => [$limitArraySchema]], $bigList, 'x-ref', limit: 10)),
            $throws(static fn () => Schema::extract(['type' => 'array', 'contains' => $limitArraySchema], [$bigList], 'x-ref', limit: 10)),
         ])
         ->to->be([
            ['$.child.child.child.child: maximum depth 3 exceeded'],
            ['$.child.child.child.child: maximum depth 3 exceeded'],
            ['$.child.child.child.child: maximum depth 3 exceeded'],
            ['$.child.child.child.child.child: maximum depth 4 exceeded'],
            ['$[9]: validation limit 10 exceeded'],
            ['$[8]: validation limit 10 exceeded'],
            ['$[8]: validation limit 10 exceeded'],
            ['$[8]: validation limit 10 exceeded'],
            ['$[8]: validation limit 10 exceeded'],
            ['$[0][8]: validation limit 10 exceeded'],
            ['$[0]: validation limit 10 exceeded'],
            ['$: maximum depth 3 exceeded'],
            ['$: maximum depth 3 exceeded'],
            ['$.items[17]: validation limit 20 exceeded'],
            true,
            true,
            true,
            true,
            true,
            true,
         ])
         ->assert();

      // @ R1-03: Leading-NUL stdClass (root & nested), cyclic stdClass & non-JSON objects (`JsonSerializable`)
      $badSchema = (object) ["\0hidden" => 1];
      $badValue = (object) ["\0secret" => 'x'];
      $nestedBad = ['nested' => $badValue];
      $CyclicObj = new stdClass;
      $CyclicObj->self = $CyclicObj;

      $Serializable = new class implements JsonSerializable {
         public bool $called = false;

         public function jsonSerialize (): mixed
         {
            $this->called = true;

            return 'spoofed';
         }
      };

      $constResult = Schema::check(['const' => 'spoofed'], $Serializable);

      yield new Assertion(description: 'Leading-NUL, cyclic stdClass, invalid UTF-8 and non-JSON uniqueItems never invert and JsonSerializable is never unwrapped')
         ->expect([
            $throws(static fn () => Schema::check($badSchema, [])),
            Schema::check(['type' => 'object'], $badValue),
            Schema::check(['not' => ['const' => ['a' => 1]]], $badValue),
            Schema::check(['not' => ['properties' => ['nested' => ['type' => 'object']]]], $nestedBad),
            Schema::check(['not' => ['const' => ['nested' => []]]], $nestedBad),
            Schema::check(['not' => ['enum' => [['nested' => []]]]], $nestedBad),
            Schema::check(['not' => ['uniqueItems' => true]], [$nestedBad, ['ok' => 1]]),
            Schema::check(['not' => ['const' => 1]], $CyclicObj),
            Schema::check(['if' => ['const' => 1], 'then' => false, 'else' => true], $CyclicObj),
            // # R2-03: invalid UTF-8 strings/keys & non-JSON uniqueItems abort fail-closed without inverting
            Schema::check(['not' => ['const' => 'ok']], "\xFF\xFE"),
            Schema::check(['not' => ['enum' => ['ok']]], "\xFF\xFE"),
            Schema::check(['not' => ['const' => ['a' => 1]]], ["\xFF\xFE" => 1]),
            Schema::check(['not' => ['const' => ['a' => 1]]], (object) ["\xFF\xFE" => 1]),
            Schema::check(['not' => ['uniqueItems' => true]], [1, "\xFF\xFE"]),
            Schema::check(['not' => ['uniqueItems' => true]], [1, new DateTimeImmutable]),
            Schema::check(['not' => ['uniqueItems' => true]], [1, NAN]),
            $throws(static fn () => Schema::extract(['if' => ['const' => 'ok'], 'then' => ['x-ref' => 'a'], 'else' => ['x-ref' => 'b']], "\xFF\xFE", 'x-ref')),
            $throws(static fn () => Schema::extract(['type' => 'object'], $badValue, 'x-ref')),
            $throws(static fn () => Schema::extract(['if' => ['const' => 1], 'then' => true], $CyclicObj, 'x-ref')),
            $constResult,
            $Serializable->called,
         ])
         ->to->be([
            true,
            ['$: invalid property name'],
            ['$: invalid property name'],
            ['$.nested: invalid property name'],
            ['$: invalid property name'],
            ['$: invalid property name'],
            ['$[0]: invalid property name'],
            ['$: circular reference detected'],
            ['$: circular reference detected'],
            ['$: invalid UTF-8 string'],
            ['$: invalid UTF-8 string'],
            ['$: invalid UTF-8 string'],
            ['$: invalid UTF-8 string'],
            ['$[1]: invalid UTF-8 string'],
            ['$[1]: invalid JSON value'],
            ['$[1]: invalid JSON value'],
            true,
            true,
            true,
            ['$: must equal "spoofed"'],
            false,
         ])
         ->assert();

      // @ Full round-trip interoperability with `Validation\Renderer` (array mode, JSON stdClass round-trip & untyped Required)
      $Custom = new class extends Condition {
         public function validate (string $field, mixed $value, array $data): bool
         {
            return true;
         }
      };
      $Renderer = new Renderer([
         'id' => [new Required, new UUID],
         'email' => [new Required, new Email],
         'website' => [new URL],
         'birthday' => [new Date('Y-m-d')],
         'createdAt' => [new Date('Y-m-d\TH:i:sP')],
         'active' => [new Boolean],
         'name' => [new Required, new Length(2, 20)],
         'score' => [new Integer, new Minimum(1), new Minimum(5), new Maximum(100)],
         'plan' => [new In(['free', 'pro'])],
         'settings' => [new Keys(['theme', 'lang'])],
         'settings.*' => [new Text],
         'items.*.code' => [new Required, new Regex('/\A[a-z0-9-]+\z/')],
         'unmapped' => [$Custom],
      ]);

      $validPayload = [
         'id' => '550e8400-e29b-41d4-a716-446655440000',
         'email' => 'ada@bootgly.com',
         'website' => 'https://bootgly.com/docs',
         'birthday' => '2024-02-29',
         'createdAt' => '2026-12-29T18:00:00-03:00',
         'active' => true,
         'name' => 'Ada',
         'score' => 50,
         'plan' => 'pro',
         'settings' => ['theme' => 'dark', 'lang' => 'en'],
         'items' => [['code' => 'item-1']],
         'unmapped' => ['anything' => true],
      ];

      $invalidPayload = [
         'id' => 'bad-uuid',
         'email' => 'not-email',
         'website' => 'relative/path',
         'birthday' => '2023-02-29',
         'createdAt' => '2026-12-29 18:00:00',
         'active' => 'yes',
         'name' => 'A',
         'score' => 3,
         'plan' => 'enterprise',
         'settings' => ['theme' => 'dark', 'evil' => 'x'],
         'items' => [['code' => 'BAD!']],
      ];

      $stdClassDocument = json_decode((string) json_encode($Renderer->document));
      $untypedRequired = new Renderer(['city' => [new Required]])->document;

      yield new Assertion(description: 'Renderer::document round-trips through Schema::check in array & stdClass JSON modes including untyped Required')
         ->expect([
            Schema::check($Renderer->document, $validPayload),
            Schema::check($stdClassDocument, json_decode((string) json_encode($validPayload))),
            Schema::check($Renderer->document, $invalidPayload),
            Schema::check($untypedRequired, ['city' => 'SP']),
            Schema::check($untypedRequired, ['city' => [1]]),
            Schema::check($untypedRequired, ['city' => ['a' => 1]]),
            Schema::check($untypedRequired, ['city' => null]) !== [],
            Schema::check($untypedRequired, ['city' => '']) !== [],
            Schema::check($untypedRequired, ['city' => []]) !== [],
            Schema::check($untypedRequired, ['city' => new stdClass]) !== [],
         ])
         ->to->be([
            [],
            [],
            [
               '$.id: expected format uuid',
               '$.email: expected format email',
               '$.website: expected format uri',
               '$.birthday: expected format date',
               '$.createdAt: expected format date-time',
               '$.active: expected boolean',
               '$.name: at least 2 characters',
               '$.score: minimum 5',
               '$.plan: must be one of ["free","pro"]',
               '$.settings.evil: must be one of ["theme","lang"]',
               '$.items[0].code: does not match ^[a-z0-9-]+$',
            ],
            [],
            [],
            [],
            true,
            true,
            true,
            true,
         ])
         ->assert();

      // @ PERF-M1 + COR-L2 + COR-L3 + COR-L5:
      //   1. Schema::compile() reusable compiled Specification across check() & extract() + fail-closed $stages guard
      //   2. Schema::extract() collects annotations inside a passing `if` subschema (COR-L2)
      //   3. Count keywords accept finite whole-number floats (`1.0`, `2.0`, `0.0`) and reject fractional/negative/non-finite/out-of-range (COR-L3)
      //   4. Nested empty containers in array-mode values match `{}` in `const`/`enum` while strict stdClass remains distinct (COR-L5)
      $stageEnvelope = [
         'type' => 'object',
         'required' => ['kind'],
         'properties' => ['kind' => ['type' => 'string']],
      ];
      $stageMap = [
         'kind' => [
            'a' => ['properties' => ['v' => ['type' => 'integer', 'minimum' => 1, 'x-ref' => 'stage-a']]],
            'b' => ['properties' => ['v' => ['type' => 'string', 'minLength' => 2.0, 'x-ref' => 'stage-b']]],
         ],
      ];
      $Compiled = Schema::compile($stageEnvelope, $stageMap, depth: 32, limit: 5_000);

      $ifExtractSchema = [
         'if' => ['properties' => ['k' => ['const' => 1, 'x-ref' => 'R']]],
         'then' => ['properties' => ['k' => ['x-ref' => 'T']]],
         'else' => ['properties' => ['k' => ['x-ref' => 'E']]],
      ];

      $nestedObjConstSchema = json_decode('{"const":{"a":{}}}');
      $nestedObjEnumSchema = json_decode('{"enum":[{"a":{}},{"b":1}]}');

      yield new Assertion(description: 'PERF-M1 + COR-L2/L3/L5: Schema::compile() reuses Specification, extract() collects passing if annotations, count keywords accept whole floats, and nested array-mode [] matches {} in const/enum without weakening stdClass')
         ->expect([
            $Compiled instanceof Specification,
            $Compiled->depth,
            $Compiled->limit,
            Schema::check($Compiled, ['kind' => 'a', 'v' => 5]),
            Schema::check($Compiled, ['kind' => 'b', 'v' => 'x']),
            Schema::extract($Compiled, ['kind' => 'b', 'v' => 'ok'], 'x-ref'),
            $throws(static fn () => Schema::check($Compiled, ['kind' => 'a'], $stageMap)),
            $throws(static fn () => Schema::extract($Compiled, ['kind' => 'a'], 'x-ref', $stageMap)),
            Schema::extract($ifExtractSchema, ['k' => 1], 'x-ref'),
            Schema::extract($ifExtractSchema, ['k' => 2], 'x-ref'),
            Schema::check(['minLength' => 1.0, 'maxLength' => 3.0], 'ab'),
            Schema::check(['minItems' => 1.0, 'maxItems' => 2.0], [1]),
            Schema::check(['minProperties' => 1.0, 'maxProperties' => 2.0], ['a' => 1]),
            Schema::check(['contains' => ['type' => 'integer'], 'minContains' => 1.0, 'maxContains' => 2.0], [1, 'x']),
            $throws(static fn () => Schema::check(['minLength' => 1.5], 'a')),
            $throws(static fn () => Schema::check(['minLength' => -1.0], 'a')),
            $throws(static fn () => Schema::check(['minLength' => INF], 'a')),
            $throws(static fn () => Schema::check(['minLength' => 1e30], 'a')),
            Schema::check($nestedObjConstSchema, ['a' => []]),
            Schema::check($nestedObjEnumSchema, ['a' => []]),
            Schema::check($nestedObjConstSchema, json_decode('{"a":[]}')),
            Schema::check(json_decode('{"const":{"a":{"b":{}}}}'), ['a' => (object) ['b' => []]]),
         ])
         ->to->be([
            true,
            32,
            5_000,
            [],
            ['$.v: at least 2 characters'],
            [['path' => '$.v', 'annotation' => 'stage-b', 'value' => 'ok']],
            true,
            true,
            [
               ['path' => '$.k', 'annotation' => 'R', 'value' => 1],
               ['path' => '$.k', 'annotation' => 'T', 'value' => 1],
            ],
            [['path' => '$.k', 'annotation' => 'E', 'value' => 2]],
            [],
            [],
            [],
            [],
            true,
            true,
            true,
            true,
            [],
            [],
            ['$: must equal {"a":{}}'],
            ['$: must equal {"a":{"b":{}}}'],
         ])
         ->assert();

      // @ R2-S4/R3-S5/L2-L5 + L2-L2 + L3-M2 + L3-L5 + L3-T1:
      //   1. Compiled Specification deep-copies const/enum stdClass values (top-level, enum, nested, array-wrapped & PHP & refs)
      //   2. Enum without `{}` candidates skips reconcile() completely (zero $visits burn on 300-entry enum)
      //   3. reconcile() rejects missing keys, mismatched object/list counts, mismatched numbers, and enforces $visits
      //   4. Compiled Specification enforces its compiled $depth and $limit at runtime in check() & extract()
      $MutableConst = (object) ['a' => new stdClass];
      $FrozenSpec = Schema::compile(['const' => $MutableConst]);
      $MutableConst->a = 'mutated';

      $MutableEnum = (object) ['a' => new stdClass];
      $FrozenEnumSpec = Schema::compile(['enum' => [$MutableEnum]]);
      $MutableEnum->a = 'mutated';

      $MutableNested = (object) ['inner' => (object) ['x' => new stdClass]];
      $FrozenNestedSpec = Schema::compile(['const' => $MutableNested]);
      $MutableNested->inner->x = 'mutated';

      $MutableInArray = (object) ['a' => new stdClass];
      $FrozenArraySpec = Schema::compile(['const' => ['wrap' => $MutableInArray]]);
      $MutableInArray->a = 'mutated';

      $refVal = 1;
      $FrozenRefSpec = Schema::compile(['const' => ['e' => new stdClass, 'w' => ['a' => &$refVal]]]);
      $refVal = 2;

      $enum300 = [];
      for ($i = 0; $i < 300; $i++) {
         $enum300[] = ['id' => $i, 'label' => "item-{$i}"];
      }
      $enum300Schema = [
         'type' => 'array',
         'items' => [
            'anyOf' => [
               ['enum' => $enum300],
               ['type' => 'object', 'required' => ['custom']],
            ],
         ],
      ];
      $enum300Items = [];
      for ($i = 0; $i < 40; $i++) {
         $enum300Items[] = ['custom' => $i, 'tags' => []];
      }

      $TightDepthSpec = Schema::compile(
         ['$defs' => ['n' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/n']]], '$ref' => '#/$defs/n'],
         depth: 2,
         limit: 100
      );
      $TightLimitSpec = Schema::compile(['type' => 'array', 'items' => ['type' => 'integer', 'x-t' => 1]], depth: 64, limit: 8);

      yield new Assertion(description: 'R2-S4/R3-S5/L2-L5/L2-L2/L3-M2/L3-L5/L3-T1: Specification deep-copies const/enum (incl. nested, array-wrapped & & refs), enum skips non-{} reconcile(), reconcile() rejects every mismatch & honors $visits, and compiled $depth/$limit apply at runtime')
         ->expect([
            Schema::check($FrozenSpec, ['a' => []]),
            Schema::check($FrozenEnumSpec, ['a' => []]),
            Schema::check($FrozenNestedSpec, ['inner' => ['x' => []]]),
            Schema::check($FrozenArraySpec, ['wrap' => ['a' => []]]),
            Schema::check($FrozenRefSpec, ['e' => [], 'w' => ['a' => 1]]),
            Schema::check($FrozenRefSpec, ['e' => [], 'w' => ['a' => 2]]) !== [],
            Schema::check($enum300Schema, $enum300Items),
            Schema::check(json_decode('{"const":{"a":{},"b":1}}'), ['a' => [], 'c' => 1]) !== [],
            Schema::check(json_decode('{"const":{"a":{},"role":"admin"}}'), ['a' => []]) !== [],
            Schema::check(json_decode('{"const":[{},1]}'), [[]]) !== [],
            Schema::check(json_decode('{"const":{"a":{},"n":1}}'), ['a' => [], 'n' => 2]) !== [],
            Schema::check(json_decode('{"enum":[{"a":{},"n":1}]}'), ['a' => [], 'n' => 2]) !== [],
            str_contains(Schema::check(json_decode('{"const":{"a":{},"b":{"c":{},"d":{}}}}'), ['a' => [], 'b' => ['c' => [], 'd' => []]], limit: 8)[0] ?? '', 'validation limit'),
            str_contains(Schema::check($TightDepthSpec, [[[[1]]]])[0] ?? '', 'maximum depth'),
            $throws(static fn () => Schema::extract($TightDepthSpec, [[[[1]]]], 'x-t')),
            str_contains(Schema::check($TightLimitSpec, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10])[0] ?? '', 'validation limit'),
            $throws(static fn () => Schema::extract($TightLimitSpec, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 'x-t')),
         ])
         ->to->be([
            [],
            [],
            [],
            [],
            [],
            true,
            [],
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
         ])
         ->assert();
   })
);
