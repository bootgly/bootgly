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
use Bootgly\ADI\Validation\Schema;


return new Test(
   description: 'It should validate Draft 2020-12 core keywords, PHP array/stdClass rules and numeric precision',
   test: new Assertions(Case: function (): Generator {
      // @ Boolean & empty schemas
      yield new Assertion(description: 'Boolean true, empty array and empty stdClass accept any value')
         ->expect([
            Schema::check(true, 'anything'),
            Schema::check([], 42),
            Schema::check(new stdClass, null),
         ])
         ->to->be([[], [], []])
         ->assert();

      yield new Assertion(description: 'Boolean false rejects any value')
         ->expect(Schema::check(false, 'anything'))
         ->to->be(['$: schema does not allow any value'])
         ->assert();

      // @ Primitive types & union types (Draft 2020-12 §4.2.1: integral floats satisfy integer)
      yield new Assertion(description: 'All seven JSON Schema primitive types match exact PHP values including integral floats for integer')
         ->expect([
            Schema::check(['type' => 'null'], null),
            Schema::check(['type' => 'boolean'], false),
            Schema::check(['type' => 'integer'], 0),
            Schema::check(['type' => 'integer'], 1.0),
            Schema::check(['type' => 'integer'], -0.0),
            Schema::check(['type' => 'integer'], 1e20),
            Schema::check(['type' => 'number'], 1.5),
            Schema::check(['type' => 'number'], 7),
            Schema::check(['type' => 'string'], 'ok'),
            Schema::check(['type' => 'array'], [1, 2]),
            Schema::check(['type' => 'object'], ['a' => 1]),
            Schema::check(['type' => 'object'], new stdClass),
            Schema::check(['type' => ['string', 'null']], null),
            Schema::check(['type' => ['string', 'null']], 'hi'),
         ])
         ->to->be(array_fill(0, 14, []))
         ->assert();

      yield new Assertion(description: 'Type mismatches reject booleans as numbers, fractional floats as integers, NAN/INF and non-stdClass objects')
         ->expect([
            Schema::check(['type' => 'integer'], true),
            Schema::check(['type' => 'number'], false),
            Schema::check(['type' => 'integer'], 1.5),
            Schema::check(['type' => 'integer'], NAN),
            Schema::check(['type' => 'integer'], INF),
            Schema::check(['type' => 'number'], NAN),
            Schema::check(['type' => 'number'], INF),
            Schema::check(['type' => 'number'], -INF),
            Schema::check(['type' => 'object'], new DateTimeImmutable),
            Schema::check(['type' => 'object'], new class extends stdClass {}),
            Schema::check(['type' => 'array'], new stdClass),
            Schema::check(['type' => 'array'], ['a' => 1]),
            Schema::check(['type' => 'object'], [1, 2]),
            Schema::check(['type' => ['string', 'null']], 123),
         ])
         ->to->be([
            ['$: expected integer'],
            ['$: expected number'],
            ['$: expected integer'],
            ['$: expected integer'],
            ['$: expected integer'],
            ['$: expected number'],
            ['$: expected number'],
            ['$: expected number'],
            ['$: expected object'],
            ['$: expected object'],
            ['$: expected array'],
            ['$: expected array'],
            ['$: expected object'],
            ['$: expected string|null'],
         ])
         ->assert();

      // @ PHP `{}` vs `[]` rule (including narrowed kind preservation across combinators and $ref)
      yield new Assertion(description: 'Empty PHP array matches object/array and preserves narrowed kind across combinators and $ref')
         ->expect([
            Schema::check(['type' => 'object'], []),
            Schema::check(['type' => 'array'], []),
            Schema::check(['type' => 'object', 'required' => ['id']], []),
            Schema::check(['type' => 'array', 'minItems' => 1], []),
            Schema::check(['type' => 'array', 'required' => ['id']], []),
            Schema::check(['type' => 'object', 'minItems' => 1], []),
            Schema::check(['type' => ['object', 'array'], 'required' => ['id']], []),
            Schema::check(['type' => ['object', 'array'], 'minItems' => 1], []),
            Schema::check(['type' => ['object', 'array'], 'required' => ['id']], new stdClass),
            Schema::check(['type' => ['object', 'array'], 'required' => ['id'], 'minItems' => 1], []),
            Schema::check(['minItems' => 1], new stdClass),
            Schema::check(['required' => ['id']], [1, 2]),
            // # R1-08: narrowed kind stays pinned through if/not/allOf/oneOf/$ref (parity with new stdClass)
            Schema::check(['type' => 'object', 'if' => ['minItems' => 1], 'then' => ['required' => ['id']]], []),
            Schema::check(['type' => 'object', 'not' => ['minItems' => 1]], []),
            Schema::check(['type' => 'array', 'if' => ['minProperties' => 1], 'then' => ['minItems' => 1]], []),
            Schema::check(['type' => 'object', 'allOf' => [['minItems' => 1]]], []),
            Schema::check(['type' => 'array', 'allOf' => [['required' => ['id']]]], []),
            Schema::check(['type' => 'object', 'not' => ['type' => 'array']], []),
            Schema::check(['type' => 'object', 'oneOf' => [['type' => 'object'], ['type' => 'array']]], []),
            Schema::check(['allOf' => [['type' => 'object'], ['minItems' => 1]]], []),
            Schema::check(['$defs' => ['m' => ['minItems' => 1]], 'type' => 'object', '$ref' => '#/$defs/m'], []),
            // # R2-04 + R3-05: sound concrete two-interpretation empty-`[]` semantics across combinators, if/then/else and const
            Schema::check(['type' => ['object', 'array'], 'required' => ['id'], 'allOf' => [['type' => 'object']]], []),
            Schema::check(['type' => ['object', 'array'], 'required' => ['id'], 'if' => true, 'then' => ['type' => 'object']], []),
            Schema::check(['type' => ['object', 'array'], 'minItems' => 1, 'if' => true, 'then' => ['type' => 'array']], []),
            Schema::check(['if' => ['type' => 'object'], 'then' => ['required' => ['id']]], []),
            Schema::check(['if' => ['type' => 'object'], 'then' => ['required' => ['id']]], new stdClass),
            Schema::check(['type' => 'object', 'if' => ['type' => 'object'], 'then' => ['required' => ['id']]], []),
            Schema::check(['if' => ['type' => 'object'], 'then' => ['required' => ['id']], 'else' => ['minItems' => 1]], []),
            Schema::check(['if' => ['type' => 'object'], 'then' => ['minItems' => 1]], []),
            Schema::check(['if' => ['type' => 'object', 'required' => ['id']], 'then' => true, 'else' => ['type' => 'array']], []),
            Schema::check(['allOf' => [['minItems' => 1], ['type' => 'object']]], []),
            Schema::check(['allOf' => [['type' => 'object'], ['type' => 'array']]], []),
            Schema::check(['allOf' => [['required' => ['id']], ['minItems' => 1]]], []),
            Schema::check(['allOf' => [['anyOf' => [['type' => 'object']]], ['minItems' => 1]]], []),
            Schema::check(['allOf' => [['minItems' => 1], ['anyOf' => [['type' => 'object']]]]], []),
            Schema::check(['allOf' => [['if' => ['type' => 'object']], ['anyOf' => [['type' => 'array']]]]], []),
            Schema::check(['allOf' => [['if' => ['type' => 'object'], 'then' => true], ['not' => ['type' => 'object']]]], []),
            Schema::check(['oneOf' => [['type' => 'object'], ['type' => 'array']]], []),
            Schema::check(['const' => [], 'required' => ['id']], []),
            Schema::check(['const' => new stdClass, 'minItems' => 1], []),
            Schema::check(['allOf' => [['oneOf' => [['type' => 'object'], ['type' => 'string']]], ['minItems' => 1]]], []),
            // # R4-03: no duplicate issues on empty-`[]` dual failures & composed allOf `type: object` parity
            Schema::check(['const' => 1], []),
            Schema::check(['enum' => ['a', 'b']], []),
            Schema::check(['oneOf' => [['type' => 'string'], ['type' => 'integer']]], []),
            Schema::check(['anyOf' => [['type' => 'string'], ['type' => 'integer']]], []),
            Schema::check(['not' => true], []),
            Schema::check(['not' => ['type' => ['object', 'array']]], []),
            Schema::check(['allOf' => [['type' => 'object'], ['type' => 'object', 'required' => ['id']]]], []),
         ])
         ->to->be([
            [],
            [],
            ['$.id: required'],
            ['$: at least 1 items'],
            [],
            [],
            [],
            [],
            ['$.id: required'],
            ['$.id: required', '$: at least 1 items'],
            [],
            [],
            ['$.id: required'],
            ['$: must not match forbidden schema'],
            ['$: at least 1 items'],
            [],
            [],
            [],
            [],
            [],
            [],
            ['$.id: required'],
            ['$.id: required'],
            ['$: at least 1 items'],
            [],
            ['$.id: required'],
            ['$.id: required'],
            ['$.id: required', '$: at least 1 items'],
            [],
            [],
            [],
            ['$: expected array'],
            ['$.id: required', '$: at least 1 items'],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ['$: must equal 1'],
            ['$: must be one of ["a","b"]'],
            ['$: must match exactly one schema (matched 0)'],
            ['$: does not match any allowed schema'],
            ['$: must not match forbidden schema'],
            ['$: must not match forbidden schema'],
            ['$.id: required'],
         ])
         ->assert();

      // @ Exact JSON equality on `const` and `enum` via Canonical JSON (incl. R3-08 mixed int/float >2^53)
      $twoPow60 = 1 << 60;
      $twoPow63 = 9223372036854775808.0;
      $FloatHolder = (object) ['n' => (float) $twoPow60, 'min' => -$twoPow63];

      yield new Assertion(description: 'const and enum honor exact JSON equality (1 == 1.0, -0.0 == 0, >2^53 int/float, order-independent objects, depth boundary)')
         ->expect([
            Schema::check(['const' => null], null),
            Schema::check(['const' => false], false),
            Schema::check(['const' => 1], 1.0),
            Schema::check(['const' => 0], -0.0),
            Schema::check(['const' => $twoPow60], (float) $twoPow60),
            Schema::check(['const' => (float) $twoPow60], $twoPow60),
            Schema::check(['const' => PHP_INT_MIN], -$twoPow63),
            Schema::check(['const' => -$twoPow63], PHP_INT_MIN),
            Schema::check(['const' => ['n' => $twoPow60, 'min' => PHP_INT_MIN]], $FloatHolder),
            is_float($FloatHolder->n) && is_float($FloatHolder->min),
            Schema::check(['const' => ['a' => 1, 'b' => 2]], ['b' => 2, 'a' => 1]),
            Schema::check(['const' => ['a' => 1, 'b' => 2]], (object) ['b' => 2, 'a' => 1]),
            Schema::check(['const' => new stdClass], new stdClass),
            Schema::check(['const' => new stdClass], []),
            Schema::check(['const' => []], []),
            Schema::check(['properties' => ['a' => ['const' => []]]], ['a' => []], depth: 1),
            Schema::check(['enum' => [1, 'two', ['x' => 1, 'y' => 2], null, $twoPow60, PHP_INT_MIN]], ['y' => 2, 'x' => 1]),
            Schema::check(['enum' => [1, 'two']], 1.0),
            Schema::check(['enum' => [$twoPow60, PHP_INT_MIN]], (float) $twoPow60),
            Schema::check(['enum' => [$twoPow60, PHP_INT_MIN]], -$twoPow63),
         ])
         ->to->be([
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            true,
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
         ])
         ->assert();

      yield new Assertion(description: 'const and enum distinguish types and {} vs [] when kind is fixed')
         ->expect([
            Schema::check(['const' => 1], '1'),
            Schema::check(['const' => 1], true),
            Schema::check(['type' => 'array', 'const' => new stdClass], []),
            Schema::check(['const' => []], new stdClass),
            Schema::check(['enum' => ['a', 'b']], 'c'),
         ])
         ->to->be([
            ['$: must equal 1'],
            ['$: must equal 1'],
            ['$: must equal {}'],
            ['$: must equal []'],
            ['$: must be one of ["a","b"]'],
         ])
         ->assert();

      // @ Strings: UTF-8 codepoint lengths (including multiline) and invalid UTF-8 rejection
      yield new Assertion(description: 'minLength and maxLength count Unicode code points and reject invalid UTF-8')
         ->expect([
            Schema::check(['type' => 'string', 'minLength' => 4, 'maxLength' => 4], 'café'),
            Schema::check(['type' => 'string', 'minLength' => 5, 'maxLength' => 5], "café\n"),
            Schema::check(['type' => 'string', 'minLength' => 2, 'maxLength' => 2], '🚀🎉'),
            Schema::check(['type' => 'string', 'maxLength' => 4], "café\n"),
            Schema::check(['type' => 'string', 'minLength' => 5], 'café'),
            Schema::check(['type' => 'string', 'maxLength' => 1], '🚀🎉'),
            Schema::check(['type' => 'string', 'minLength' => 1], "\xFF\xFE"),
         ])
         ->to->be([
            [],
            [],
            [],
            ['$: at most 4 characters'],
            ['$: at least 5 characters'],
            ['$: at most 1 characters'],
            ['$: invalid UTF-8 string'],
         ])
         ->assert();

      // @ Numbers: exact mixed int/float bounds above 2^53 and exact multipleOf (incl. R3-06 binary/power-of-2 divisibility)
      $twoPow53 = 1 << 53;

      yield new Assertion(description: 'Numeric bounds (including >2^53 mixed int/float) and exact multipleOf pass valid numbers')
         ->expect([
            Schema::check(['minimum' => 0, 'maximum' => 10], 0),
            Schema::check(['minimum' => 0, 'maximum' => 10], 10),
            Schema::check(['exclusiveMinimum' => 0, 'exclusiveMaximum' => 10], 0.0001),
            Schema::check(['maximum' => $twoPow63, 'exclusiveMaximum' => $twoPow63], PHP_INT_MAX),
            Schema::check(['exclusiveMinimum' => (float) $twoPow53], $twoPow53 + 1),
            Schema::check(['minimum' => -$twoPow63], PHP_INT_MIN),
            Schema::check(['minimum' => -9223372036854777856.0], PHP_INT_MIN),
            Schema::check(['minimum' => -5.5], -5),
            Schema::check(['maximum' => 5.5], 5),
            Schema::check(['multipleOf' => 0.1], 0.3),
            Schema::check(['multipleOf' => 0.2], 1.0),
            Schema::check(['multipleOf' => 0.4], 2.0),
            Schema::check(['multipleOf' => 0.05], 1.15),
            Schema::check(['multipleOf' => 0.25], 1.0),
            Schema::check(['multipleOf' => 0.5], 10),
            Schema::check(['multipleOf' => 10], 20.0),
            Schema::check(['multipleOf' => 0.125], 1e308),
            Schema::check(['multipleOf' => 0.1], 0),
            Schema::check(['multipleOf' => 0.1], -0.3),
            Schema::check(['multipleOf' => 2], PHP_INT_MIN),
            Schema::check(['multipleOf' => 2.0], PHP_INT_MIN),
            Schema::check(['multipleOf' => 0.5], PHP_INT_MIN),
            Schema::check(['multipleOf' => 0.2], PHP_INT_MIN),
            Schema::check(['multipleOf' => $twoPow63], PHP_INT_MIN),
            Schema::check(['multipleOf' => $twoPow63], $twoPow63),
            Schema::check(['multipleOf' => 256], $twoPow63),
            Schema::check(['multipleOf' => 0.5], $twoPow63),
            Schema::check(['multipleOf' => $twoPow63], 2.0 ** 64),
            Schema::check(['multipleOf' => (float) $twoPow60], $twoPow60),
            Schema::check(['multipleOf' => 2.0 ** 60], 2.0 ** 64),
            Schema::check(['multipleOf' => 2.0 ** 64], 2.0 ** 65),
            Schema::check(['multipleOf' => 1.0], PHP_INT_MIN),
            Schema::check(['multipleOf' => 3.0], 9.0),
            // # R3-06 + R4-02: int vs float power-of-2 parity, negative/subnormal powers of 2 and exact binary divisibility for ALL divisors when |value| > 2^63
            Schema::check(['multipleOf' => 512], 2.0 ** 64),
            Schema::check(['multipleOf' => 512], -(2.0 ** 64)),
            Schema::check(['multipleOf' => $twoPow60], 2.0 ** 64),
            Schema::check(['multipleOf' => 16], 2.0 ** 65),
            Schema::check(['multipleOf' => 3], 3.0 * $twoPow63),
            Schema::check(['multipleOf' => 3.0], 3.0 * $twoPow63),
            Schema::check(['multipleOf' => 3], -3.0 * $twoPow63),
            Schema::check(['multipleOf' => 2.5], 5.0 * (2.0 ** 64)),
            Schema::check(['multipleOf' => 2.5], -(5.0 * (2.0 ** 64))),
            Schema::check(['multipleOf' => 1.5], 3.0 * $twoPow63),
            Schema::check(['multipleOf' => 3.0 * $twoPow63], 6.0 * $twoPow63),
            Schema::check(['multipleOf' => 3.0 * $twoPow63], -(6.0 * $twoPow63)),
            Schema::check(['multipleOf' => 2.0 ** -54], 2.0 ** -53),
            Schema::check(['multipleOf' => 2.0 ** -53], PHP_INT_MIN),
            Schema::check(['multipleOf' => 2.0 ** -1074], 2.0 ** -1070),
         ])
         ->to->be(array_fill(0, 48, []))
         ->assert();

      yield new Assertion(description: 'Numeric bounds and multipleOf reject violations including >2^53 precision, +2^63 symmetry, large binary modulo and NAN')
         ->expect([
            Schema::check(['minimum' => 1], 0),
            Schema::check(['maximum' => 5], 6),
            Schema::check(['exclusiveMinimum' => 0], 0),
            Schema::check(['exclusiveMaximum' => 10], 10),
            Schema::check(['minimum' => $twoPow63], PHP_INT_MAX),
            Schema::check(['maximum' => (float) $twoPow53], $twoPow53 + 1),
            Schema::check(['exclusiveMinimum' => -$twoPow63], PHP_INT_MIN),
            Schema::check(['minimum' => -5.5], -6),
            Schema::check(['multipleOf' => 0.1], 0.30000000000000004),
            Schema::check(['multipleOf' => 0.25], 0.3),
            Schema::check(['multipleOf' => 0.3], 1e308),
            Schema::check(['multipleOf' => 3], PHP_INT_MIN),
            Schema::check(['multipleOf' => 3.0], PHP_INT_MIN),
            Schema::check(['multipleOf' => 10.0], PHP_INT_MIN),
            Schema::check(['multipleOf' => 0.3], PHP_INT_MIN),
            Schema::check(['multipleOf' => 5], $twoPow63),
            Schema::check(['multipleOf' => 0.3], $twoPow63),
            Schema::check(['multipleOf' => $twoPow63], PHP_INT_MAX),
            Schema::check(['multipleOf' => 2.0 ** 64], PHP_INT_MIN),
            Schema::check(['multipleOf' => 2.0 ** 64], $twoPow63),
            Schema::check(['multipleOf' => (float) $twoPow60], $twoPow60 + 1),
            Schema::check(['multipleOf' => 2.0 ** 100], 1e-300),
            Schema::check(['multipleOf' => 1.0], 1.5),
            Schema::check(['multipleOf' => 3.0], 10.0),
            // # R3-06 + R4-02: non-power-of-2 divisors (int, fractional & >=2^63 float) against |value| > 2^63 and subnormal underflow
            Schema::check(['multipleOf' => 5], 2.0 ** 64),
            Schema::check(['multipleOf' => 5.0], 2.0 ** 64),
            Schema::check(['multipleOf' => 5], -(2.0 ** 64)),
            Schema::check(['multipleOf' => 1000], 2.0 ** 64),
            Schema::check(['multipleOf' => 1000.0], 2.0 ** 64),
            Schema::check(['multipleOf' => 3], 2.0 ** 70),
            Schema::check(['multipleOf' => 3.0], 2.0 ** 70),
            Schema::check(['multipleOf' => 2.5], 2.0 ** 64),
            Schema::check(['multipleOf' => 12.5], 2.0 ** 64),
            Schema::check(['multipleOf' => 0.3], 2.0 ** 66),
            Schema::check(['multipleOf' => 0.3], 2.0 ** 70),
            Schema::check(['multipleOf' => 10], 1e308),
            Schema::check(['multipleOf' => 1e100], 1e308),
            Schema::check(['multipleOf' => 3.0 * $twoPow63], 2.0 ** 64),
            Schema::check(['multipleOf' => 2.0 ** -53], 2.0 ** -54),
            Schema::check(['multipleOf' => 2.0 ** -1070], 2.0 ** -1074),
            Schema::check(['minimum' => 0], NAN),
            Schema::check(['maximum' => 10], INF),
         ])
         ->to->be([
            ['$: minimum 1'],
            ['$: maximum 5'],
            ['$: must be greater than 0'],
            ['$: must be less than 10'],
            ["$: minimum {$twoPow63}"],
            ['$: maximum ' . (float) $twoPow53],
            ["$: must be greater than -{$twoPow63}"],
            ['$: minimum -5.5'],
            ['$: must be a multiple of 0.1'],
            ['$: must be a multiple of 0.25'],
            ['$: must be a multiple of 0.3'],
            ['$: must be a multiple of 3'],
            ['$: must be a multiple of 3'],
            ['$: must be a multiple of 10'],
            ['$: must be a multiple of 0.3'],
            ['$: must be a multiple of 5'],
            ['$: must be a multiple of 0.3'],
            ["$: must be a multiple of {$twoPow63}"],
            ['$: must be a multiple of ' . (2.0 ** 64)],
            ['$: must be a multiple of ' . (2.0 ** 64)],
            ['$: must be a multiple of ' . (float) $twoPow60],
            ['$: must be a multiple of ' . (2.0 ** 100)],
            ['$: must be a multiple of 1'],
            ['$: must be a multiple of 3'],
            ['$: must be a multiple of 5'],
            ['$: must be a multiple of 5'],
            ['$: must be a multiple of 5'],
            ['$: must be a multiple of 1000'],
            ['$: must be a multiple of 1000'],
            ['$: must be a multiple of 3'],
            ['$: must be a multiple of 3'],
            ['$: must be a multiple of 2.5'],
            ['$: must be a multiple of 12.5'],
            ['$: must be a multiple of 0.3'],
            ['$: must be a multiple of 0.3'],
            ['$: must be a multiple of 10'],
            ['$: must be a multiple of ' . 1e100],
            ['$: must be a multiple of ' . (3.0 * $twoPow63)],
            ['$: must be a multiple of ' . (2.0 ** -53)],
            ['$: must be a multiple of ' . (2.0 ** -1070)],
            ['$: expected finite number'],
            ['$: expected finite number'],
         ])
         ->assert();

      // @ Arrays: items, prefixItems, contains/minContains/maxContains, minItems/maxItems, uniqueItems
      $tupleSchema = [
         'type' => 'array',
         'prefixItems' => [
            ['type' => 'string'],
            ['type' => 'integer'],
         ],
         'items' => ['type' => 'boolean'],
      ];
      $closedTuple = [
         'type' => 'array',
         'prefixItems' => [['type' => 'string'], ['type' => 'integer']],
         'items' => false,
      ];

      yield new Assertion(description: 'prefixItems + items follow Draft 2020-12 tuple semantics')
         ->expect([
            Schema::check($tupleSchema, ['a', 1, true, false]),
            Schema::check($tupleSchema, ['a']),
            Schema::check($tupleSchema, ['a', 'bad', 99]),
            Schema::check($closedTuple, ['a', 1]),
            Schema::check($closedTuple, ['a', 1, 'extra']),
         ])
         ->to->be([
            [],
            [],
            ['$[1]: expected integer', '$[2]: expected boolean'],
            [],
            ['$[2]: schema does not allow any value'],
         ])
         ->assert();

      yield new Assertion(description: 'contains, minContains (including 0 and >=2) and maxContains enforce matching counts')
         ->expect([
            Schema::check(['type' => 'array', 'contains' => ['type' => 'integer']], ['a', 2, 'b']),
            Schema::check(['type' => 'array', 'contains' => ['type' => 'integer']], ['a', 'b']),
            Schema::check(['type' => 'array', 'contains' => ['type' => 'integer'], 'minContains' => 2, 'maxContains' => 3], [1, 2]),
            Schema::check(['type' => 'array', 'contains' => ['type' => 'integer'], 'minContains' => 2, 'maxContains' => 3], [1, 'a', 'b']),
            Schema::check(['type' => 'array', 'contains' => ['type' => 'integer'], 'minContains' => 2, 'maxContains' => 3], [1, 2, 3, 4]),
            Schema::check(['type' => 'array', 'contains' => ['type' => 'integer'], 'minContains' => 0, 'maxContains' => 1], ['a', 'b']),
            Schema::check(['type' => 'array', 'minContains' => 5], []),
         ])
         ->to->be([
            [],
            ['$: at least 1 matching items required'],
            [],
            ['$: at least 2 matching items required'],
            ['$: at most 3 matching items allowed'],
            [],
            [],
         ])
         ->assert();

      yield new Assertion(description: 'uniqueItems uses canonical JSON equality (O(N), incl. >2^53 int/float) and distinguishes {} from []')
         ->expect([
            Schema::check(['type' => 'array', 'uniqueItems' => true], [1, '1', true, [], new stdClass]),
            Schema::check(['type' => 'array', 'uniqueItems' => true], [1, 1.0]),
            Schema::check(['type' => 'array', 'uniqueItems' => true], [$twoPow60, (float) $twoPow60]),
            Schema::check(['type' => 'array', 'uniqueItems' => true], [PHP_INT_MIN, -$twoPow63]),
            Schema::check(['type' => 'array', 'uniqueItems' => true], [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]]),
            Schema::check(['type' => 'array', 'uniqueItems' => true], [['a' => 1], (object) ['a' => 1]]),
            Schema::check(['type' => 'array', 'minItems' => 2, 'maxItems' => 3], [1]),
            Schema::check(['type' => 'array', 'minItems' => 2, 'maxItems' => 3], [1, 2, 3, 4]),
         ])
         ->to->be([
            [],
            ['$: items must be unique'],
            ['$: items must be unique'],
            ['$: items must be unique'],
            ['$: items must be unique'],
            ['$: items must be unique'],
            ['$: at least 2 items'],
            ['$: at most 3 items'],
         ])
         ->assert();

      // @ Objects: properties, required (incl. null), additionalProperties (true/false/schema), min/maxProperties, propertyNames, dependentRequired, custom $path
      $objectSchema = [
         '$schema' => 'https://json-schema.org/draft/2020-12/schema',
         '$id' => 'https://bootgly.com/schemas/user',
         '$comment' => 'Metadata keywords and x-* annotations are allowed',
         'title' => 'User',
         'description' => 'A user payload',
         'default' => [],
         'examples' => [['name' => 'Ada']],
         'readOnly' => false,
         'writeOnly' => false,
         'deprecated' => false,
         'x-owner' => 'core',
         'type' => 'object',
         'minProperties' => 1,
         'maxProperties' => 4,
         'required' => ['name'],
         'properties' => [
            'name' => ['type' => ['string', 'null']],
            'note' => ['type' => ['string', 'null']],
            '200' => ['type' => 'string'],
         ],
         'additionalProperties' => ['type' => 'integer'],
         'propertyNames' => ['pattern' => '^[a-z0-9_]+$'],
         'dependentRequired' => [
            'card' => ['billing'],
         ],
      ];

      yield new Assertion(description: 'Object keywords validate array/stdClass payloads including numeric keys, present null and additionalProperties: true')
         ->expect([
            Schema::check($objectSchema, ['name' => null, 'note' => null, '200' => 'ok', 'score' => 9]),
            Schema::check(
               ['type' => 'object', 'dependentRequired' => ['card' => ['billing']]],
               ['card' => null, 'billing' => null]
            ),
            Schema::check(
               ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => true],
               ['a' => 1, 'extra' => 'allowed']
            ),
            Schema::check(
               json_decode((string) json_encode($objectSchema)),
               json_decode('{"name":"Ada","card":1,"billing":2}')
            ),
         ])
         ->to->be([[], [], [], []])
         ->assert();

      yield new Assertion(description: 'Object keywords report missing required, dependentRequired, additionalProperties, propertyNames, bounds and custom root path')
         ->expect([
            Schema::check($objectSchema, ['name' => 'Ada', 'card' => 1, 'Bad-Key' => 'nope']),
            Schema::check(['type' => 'object', 'additionalProperties' => false, 'properties' => ['a' => ['type' => 'integer']]], ['a' => 1, 'b' => 2], path: '$body'),
            Schema::check(['type' => 'object', 'minProperties' => 2], ['a' => 1]),
            Schema::check(['type' => 'object', 'maxProperties' => 1], ['a' => 1, 'b' => 2]),
         ])
         ->to->be([
            [
               '$.billing: required when card is present',
               '$.Bad-Key: does not match ^[a-z0-9_]+$',
               '$.Bad-Key: expected integer',
            ],
            ['$body.b: unknown property'],
            ['$: at least 2 properties'],
            ['$: at most 1 properties'],
         ])
         ->assert();
   })
);
