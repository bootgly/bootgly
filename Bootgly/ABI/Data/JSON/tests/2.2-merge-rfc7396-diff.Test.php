<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\JSON\Tests;


use const JSON_THROW_ON_ERROR;
use function assert;
use function is_array;
use function json_decode;
use stdClass;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ABI\Data\JSON\Merge;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'JSON\Merge::diff() computes minimal RFC 7396 patches with round-trip fidelity and documented null edge cases',
   test: function () {
      // # Non-object target or result returns result whole
      yield assert(
         assertion: Merge::diff('a', 'b') === 'b'
            && Merge::diff(1, ['a' => 2]) === ['a' => 2]
            && Merge::diff(['a' => 1], [1, 2]) === [1, 2]
            && Merge::diff(['a' => 1], null) === null
            && Merge::diff([1, 2], [1, 2]) === [1, 2],
         description: 'Non-object target or result returns result whole'
      );

      // # Minimal diff & round-trip in array mode (including reordered keys and unchanged subtrees)
      $target = [
         'same' => ['x' => 1, 'y' => 2],
         'changed' => ['keep' => 'ok', 'update' => 1, 'drop' => true],
         'listSame' => [1, ['b' => 2, 'a' => 1]],
         'listChanged' => [1, 2],
         'removed' => 'bye',
      ];
      $result = [
         'same' => ['y' => 2, 'x' => 1],
         'changed' => ['keep' => 'ok', 'update' => 2, 'added' => 'hi'],
         'listSame' => [1, ['a' => 1, 'b' => 2]],
         'listChanged' => [1, 3],
         'newKey' => ['nested' => 42],
      ];

      $patch = Merge::diff($target, $result);

      yield assert(
         assertion: $patch === [
               'removed' => null,
               'changed' => ['drop' => null, 'update' => 2, 'added' => 'hi'],
               'listChanged' => [1, 3],
               'newKey' => ['nested' => 42],
            ]
            && Canonical::encode(Merge::apply($target, $patch)) === Canonical::encode($result),
         description: 'Array-mode diff omits unchanged subtrees/lists (even with reordered keys) and round-trips'
      );

      // # Minimal diff & round-trip in stdClass mode (distinct instances, lists of stdClass, {} vs [],
      //   pure-numeric stdClass, emptying nested stdClass, and null inside list elements)
      $TargetStd = json_decode(
         '{"same":{"x":1,"y":2},"items":[{"id":1,"meta":{"a":1}}],"toEmptyArr":{"k":1},"toEmptyObj":[],"emptyStay":{},"arrStay":[],"drop":1}',
         false,
         512,
         JSON_THROW_ON_ERROR
      );
      $ResultStd = json_decode(
         '{"same":{"y":2,"x":1},"items":[{"id":1,"meta":{"a":1}}],"toEmptyArr":[],"toEmptyObj":{},"emptyStay":{},"arrStay":[],"add":"ok"}',
         false,
         512,
         JSON_THROW_ON_ERROR
      );

      $PatchStd = Merge::diff($TargetStd, $ResultStd);

      $NumericDiff = Merge::diff(
         json_decode('{"0":"a","1":"b"}', false, 512, JSON_THROW_ON_ERROR),
         json_decode('{"0":"a","1":"c"}', false, 512, JSON_THROW_ON_ERROR)
      );
      $EmptiedTarget = json_decode('{"sub":{"a":1}}', false, 512, JSON_THROW_ON_ERROR);
      $EmptiedResult = json_decode('{"sub":{}}', false, 512, JSON_THROW_ON_ERROR);
      $EmptiedPatch = Merge::diff($EmptiedTarget, $EmptiedResult);

      $ListNullTarget = json_decode('{"list":[{"a":1}]}', false, 512, JSON_THROW_ON_ERROR);
      $ListNullResult = json_decode('{"list":[{"a":1,"b":null}]}', false, 512, JSON_THROW_ON_ERROR);
      $ListNullPatch = Merge::diff($ListNullTarget, $ListNullResult);

      yield assert(
         assertion: $PatchStd instanceof stdClass
            && Canonical::encode($PatchStd) === '{"add":"ok","drop":null,"toEmptyArr":[],"toEmptyObj":{}}'
            && Canonical::encode(Merge::apply($TargetStd, $PatchStd)) === Canonical::encode($ResultStd)
            && Canonical::encode($NumericDiff) === '{"1":"c"}'
            && Canonical::encode($EmptiedPatch) === '{"sub":{"a":null}}'
            && Canonical::encode(Merge::apply($EmptiedTarget, $EmptiedPatch)) === '{"sub":{}}'
            && Canonical::encode($ListNullPatch) === '{"list":[{"a":1,"b":null}]}'
            && Canonical::encode(Merge::apply($ListNullTarget, $ListNullPatch)) === '{"list":[{"a":1,"b":null}]}',
         description: 'stdClass diff handles equal subtrees, {} vs [], numeric objects, emptying nested objects and list nulls'
      );

      // # Nested $strict promotion in array-mode outer containers containing stdClass paired with []
      $StrictArrToEmpty = Merge::diff(['sub' => (object) ['x' => 1]], ['sub' => []]);
      $StrictEmptyToStd = Merge::diff(['sub' => []], ['sub' => (object) ['x' => 1]]);
      yield assert(
         assertion: $StrictArrToEmpty === ['sub' => []]
            && Merge::apply(['sub' => (object) ['x' => 1]], $StrictArrToEmpty) === ['sub' => []]
            && $StrictEmptyToStd['sub'] instanceof stdClass
            && Canonical::encode(Merge::apply(['sub' => []], $StrictEmptyToStd)) === '{"sub":{"x":1}}',
         description: 'Nested $strict promotion differentiates stdClass vs [] inside array-mode outer containers'
      );

      // # Structural inequality inside lists (differing lengths, list-vs-map, assoc maps, stdClass, mixed stdClass/assoc)
      $mixedEqual = Merge::diff(
         ['items' => [(object) ['a' => 1, 'b' => 2]]],
         ['items' => [['b' => 2, 'a' => 1]]]
      );
      $mixedEmptyVsStd = Merge::diff(
         ['items' => [[]]],
         ['items' => [new stdClass]]
      );
      yield assert(
         assertion: Merge::diff(['x' => [1, 2]], ['x' => [1, 2, 3]]) === ['x' => [1, 2, 3]]
            && Merge::diff(['x' => [[1]]], ['x' => [['a' => 1]]]) === ['x' => [['a' => 1]]]
            && Merge::diff(['x' => [['a' => 1]]], ['x' => [['b' => 1]]]) === ['x' => [['b' => 1]]]
            && Merge::diff(['x' => [['a' => 1]]], ['x' => [['a' => 2]]]) === ['x' => [['a' => 2]]]
            && Merge::diff(['x' => [['a' => 1]]], ['x' => [['a' => 1, 'b' => 2]]]) === ['x' => [['a' => 1, 'b' => 2]]]
            && Canonical::encode(Merge::diff(['x' => [(object) ['a' => 1]]], ['x' => [(object) ['a' => 1, 'b' => 2]]]))
               === '{"x":[{"a":1,"b":2}]}'
            && Canonical::encode(Merge::diff(['x' => [(object) ['a' => 1]]], ['x' => [(object) ['b' => 1]]]))
               === '{"x":[{"b":1}]}'
            && Canonical::encode(Merge::diff(['x' => [(object) ['a' => 1]]], ['x' => [(object) ['a' => 2]]]))
               === '{"x":[{"a":2}]}'
            && $mixedEqual === []
            && Canonical::encode(Merge::diff(['x' => [['a' => 1]]], ['x' => [(object) ['a' => 2]]])) === '{"x":[{"a":2}]}'
            && Canonical::encode($mixedEmptyVsStd) === '{"items":[{}]}',
         description: 'List structural comparison detects length, shape, key-count, key-name, value mismatches and handles mixed stdClass/assoc maps while keeping [] != {}'
      );

      // # Strict type differences in lists and scalars (1 vs 1.0 vs "1" vs true)
      $strictDiff = Merge::diff(
         ['a' => 1, 'b' => [1, 2], 'c' => [1, '2']],
         ['a' => 1.0, 'b' => [1, '2'], 'c' => [1, '2']]
      );
      yield assert(
         assertion: $strictDiff === ['a' => 1.0, 'b' => [1, '2']],
         description: 'Strict scalar comparison distinguishes int, float, string and bool inside objects and lists'
      );

      // # Empty diff preserves shape
      yield assert(
         assertion: Merge::diff(['a' => 1], ['a' => 1]) === []
            && Merge::diff((object) ['a' => 1], (object) ['a' => 1]) instanceof stdClass
            && Canonical::encode(Merge::diff((object) ['a' => 1], (object) ['a' => 1])) === '{}',
         description: 'Identical objects yield an empty patch preserving array vs stdClass shape'
      );

      // # Explicit null member edge cases (RFC 7396 limitation)
      //   1. Unchanged null stays omitted so apply() preserves it
      $unchangedNullPatch = Merge::diff(['keep' => null, 'a' => 1], ['keep' => null, 'a' => 2]);
      $unchangedNullApplied = Merge::apply(['keep' => null, 'a' => 1], $unchangedNullPatch);
      //   2. Existing non-null changed to null emits null -> apply() deletes key (RFC 7396 cannot set null)
      $changedToNullPatch = Merge::diff(['k' => 'old'], ['k' => null]);
      $changedToNullApplied = Merge::apply(['k' => 'old'], $changedToNullPatch);
      //   3. Absent key added as null emits null -> apply() leaves key absent (RFC 7396 limitation)
      $addedNullPatch = Merge::diff(['a' => 1], ['a' => 1, 'k' => null]);
      $addedNullApplied = Merge::apply(['a' => 1], $addedNullPatch);
      //   4. Existing null changed to non-null emits new value -> apply() updates cleanly
      $nullToValuePatch = Merge::diff(['k' => null], ['k' => 'now']);
      $nullToValueApplied = Merge::apply(['k' => null], $nullToValuePatch);

      yield assert(
         assertion: $unchangedNullPatch === ['a' => 2]
            && $unchangedNullApplied === ['keep' => null, 'a' => 2]
            && $changedToNullPatch === ['k' => null]
            && $changedToNullApplied === []
            && $addedNullPatch === ['k' => null]
            && $addedNullApplied === ['a' => 1]
            && $nullToValuePatch === ['k' => 'now']
            && $nullToValueApplied === ['k' => 'now'],
         description: 'Explicit null edge cases preserve unchanged nulls and follow RFC 7396 null-means-delete semantics'
      );

      // # COR-M1: Array-mode objects with sequential integer-like keys ("0", "1", ...) wrap as stdClass so apply()/json_encode() never wipe siblings
      $intKeyDeletePatch = Merge::diff(['0' => 1, 'a' => 2], ['a' => 2]);
      $intKeyDeleteApplied = Merge::apply(['0' => 1, 'a' => 2], $intKeyDeletePatch);

      $intKeySeqPatch = Merge::diff(['0' => 1, '1' => 2, 'a' => 3], ['a' => 3]);
      $intKeySeqApplied = Merge::apply(['0' => 1, '1' => 2, 'a' => 3], $intKeySeqPatch);

      $nestedIntKeyPatch = Merge::diff(
         ['items' => ['0' => 1, 'a' => 2]],
         ['items' => ['0' => 9, 'a' => 2]]
      );
      $nestedIntKeyApplied = Merge::apply(['items' => ['0' => 1, 'a' => 2]], $nestedIntKeyPatch);

      yield assert(
         assertion: $intKeyDeletePatch instanceof stdClass
            && Canonical::encode($intKeyDeletePatch) === '{"0":null}'
            && $intKeyDeleteApplied === ['a' => 2]
            && $intKeySeqPatch instanceof stdClass
            && Canonical::encode($intKeySeqPatch) === '{"0":null,"1":null}'
            && $intKeySeqApplied === ['a' => 3]
            && is_array($nestedIntKeyPatch)
            && ($nestedIntKeyPatch['items'] ?? null) instanceof stdClass
            && Canonical::encode($nestedIntKeyPatch) === '{"items":{"0":9}}'
            && $nestedIntKeyApplied === ['items' => ['0' => 9, 'a' => 2]],
         description: 'COR-M1: Array-mode diff on sequential integer-like object keys emits stdClass patches that preserve sibling keys on apply() and JSON encoding'
      );
   }
);
