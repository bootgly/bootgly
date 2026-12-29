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
use function json_decode;
use stdClass;
use ValueError;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ABI\Data\JSON\Merge;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'JSON\Merge::apply() implements RFC 7396 Appendix A in stdClass and array modes without mutating inputs',
   test: function () {
      // # All 15 RFC 7396 Appendix A test vectors in stdClass mode (unambiguous {} vs [])
      $appendixA = [
         ['{"a":"b"}', '{"a":"c"}', '{"a":"c"}'],
         ['{"a":"b"}', '{"b":"c"}', '{"a":"b","b":"c"}'],
         ['{"a":"b"}', '{"a":null}', '{}'],
         ['{"a":"b","b":"c"}', '{"a":null}', '{"b":"c"}'],
         ['{"a":["b"]}', '{"a":"c"}', '{"a":"c"}'],
         ['{"a":"c"}', '{"a":["b"]}', '{"a":["b"]}'],
         ['{"a":{"b":"c"}}', '{"a":{"b":"d","c":null}}', '{"a":{"b":"d"}}'],
         ['{"a":[{"b":"c"}]}', '{"a":[1]}', '{"a":[1]}'],
         ['["a","b"]', '["c","d"]', '["c","d"]'],
         ['{"a":"b"}', '["c"]', '["c"]'],
         ['{"a":"foo"}', 'null', 'null'],
         ['{"a":"foo"}', '"bar"', '"bar"'],
         ['{"e":null}', '{"a":1}', '{"a":1,"e":null}'],
         ['[1,2]', '{"a":"b","c":null}', '{"a":"b"}'],
         ['{}', '{"a":{"bb":{"ccc":null}}}', '{"a":{"bb":{}}}'],
      ];

      $stdClassOk = true;
      foreach ($appendixA as [$targetJSON, $patchJSON, $expectedJSON]) {
         $target = json_decode($targetJSON, false, 512, JSON_THROW_ON_ERROR);
         $patch = json_decode($patchJSON, false, 512, JSON_THROW_ON_ERROR);
         $merged = Merge::apply($target, $patch);
         if (Canonical::encode($merged) !== $expectedJSON) {
            $stdClassOk = false;

            break;
         }
      }
      yield assert(
         assertion: $stdClassOk === true,
         description: 'All 15 RFC 7396 Appendix A vectors pass in stdClass mode'
      );

      // # Unambiguous {} vs [] handling, pure-numeric stdClass, emptying nested stdClass,
      //   and RFC 7396 null preservation inside replacement list elements
      $NestedListNull = Merge::apply(
         json_decode('{}', false, 512, JSON_THROW_ON_ERROR),
         json_decode('{"obj":{"a":1,"b":null},"list":[{"a":1,"b":null}]}', false, 512, JSON_THROW_ON_ERROR)
      );
      yield assert(
         assertion: Canonical::encode(Merge::apply(json_decode('{"a":{"x":1}}'), json_decode('{"a":[]}'))) === '{"a":[]}'
            && Canonical::encode(Merge::apply(json_decode('{"a":{"x":1}}'), json_decode('{"a":{}}'))) === '{"a":{"x":1}}'
            && Canonical::encode(Merge::apply(json_decode('{"a":[1,2]}'), json_decode('{"a":{}}'))) === '{"a":{}}'
            && Canonical::encode(Merge::apply(json_decode('{"a":[1,2]}'), json_decode('{"a":[]}'))) === '{"a":[]}'
            && Canonical::encode(Merge::apply(json_decode('{"a":1}'), json_decode('[]'))) === '[]'
            && Canonical::encode(Merge::apply(json_decode('[]'), json_decode('{"a":1}'))) === '{"a":1}'
            && Canonical::encode(Merge::apply(json_decode('{"0":"a","1":"b"}'), json_decode('{"1":"c","2":"d"}'))) === '{"0":"a","1":"c","2":"d"}'
            && Canonical::encode(Merge::apply(json_decode('{"sub":{"a":1}}'), json_decode('{"sub":{"a":null}}'))) === '{"sub":{}}'
            && Canonical::encode($NestedListNull) === '{"list":[{"a":1,"b":null}],"obj":{"a":1}}',
         description: 'stdClass mode distinguishes {} vs [], handles numeric/emptied objects and preserves nulls inside replacement lists'
      );

      // # Array mode: RFC 7396 vectors, documented empty [] = {} rule, and nested $strict promotion
      $NestedStrict = Merge::apply(['sub' => (object) ['x' => 1]], ['sub' => []]);
      $NestedStrictPatch = Merge::apply(['sub' => []], ['sub' => new stdClass]);
      yield assert(
         assertion: Merge::apply(['a' => 'b'], ['a' => 'c']) === ['a' => 'c']
            && Merge::apply(['a' => 'b'], ['b' => 'c']) === ['a' => 'b', 'b' => 'c']
            && Merge::apply(['a' => 'b'], ['a' => null]) === []
            && Merge::apply(['a' => 'b', 'b' => 'c'], ['a' => null]) === ['b' => 'c']
            && Merge::apply(['a' => ['b' => 'c']], ['a' => ['b' => 'd', 'c' => null]]) === ['a' => ['b' => 'd']]
            && Merge::apply(['e' => null], ['a' => 1]) === ['e' => null, 'a' => 1]
            && Merge::apply([1, 2], ['a' => 'b', 'c' => null]) === ['a' => 'b']
            && Merge::apply([], ['a' => ['bb' => ['ccc' => null]]]) === ['a' => ['bb' => []]]
            && Merge::apply(['a' => 1], []) === ['a' => 1]
            && Merge::apply(['a' => ['x' => 1]], ['a' => []]) === ['a' => ['x' => 1]]
            && $NestedStrict === ['sub' => []]
            && $NestedStrictPatch['sub'] instanceof stdClass
            && Canonical::encode($NestedStrictPatch) === '{"sub":{}}',
         description: 'Array mode applies RFC 7396 merges, treats [] as {} in array mode, and promotes strict mode on nested stdClass target or patch'
      );

      // # Mixed shapes: non-object target adopts patch shape; object target keeps its shape
      $FromScalarStd = Merge::apply('scalar', (object) ['k' => 1, 'drop' => null]);
      $FromScalarArr = Merge::apply('scalar', ['k' => 1, 'drop' => null]);
      $MixedStdTarget = Merge::apply((object) ['a' => 1], ['b' => 2]);
      $MixedArrTarget = Merge::apply(['a' => 1], (object) ['b' => 2]);

      yield assert(
         assertion: $FromScalarStd instanceof stdClass
            && Canonical::encode($FromScalarStd) === '{"k":1}'
            && $FromScalarArr === ['k' => 1]
            && $MixedStdTarget instanceof stdClass
            && Canonical::encode($MixedStdTarget) === '{"a":1,"b":2}'
            && $MixedArrTarget === ['a' => 1, 'b' => 2],
         description: 'Non-object targets adopt patch shape while object targets preserve their shape'
      );

      // # Leading-NUL property names refused on stdClass while pure array mode and embedded NUL remain valid
      $throwsValueError = static function (callable $Call): bool {
         try {
            $Call();

            return false;
         }
         catch (ValueError) {
            return true;
         }
      };
      $EmbeddedNul = Merge::apply((object) ['a' => 1], ["a\0b" => 2]);
      yield assert(
         assertion: $throwsValueError(static fn () => Merge::apply((object) ['a' => 1], ["\0x" => 2]))
            && $throwsValueError(static fn () => Merge::apply((object) ["\0*\0role" => 'admin'], (object) ['a' => 1]))
            && $throwsValueError(static fn () => Merge::apply(['a' => 1], (object) ["\0x" => 2]))
            && $EmbeddedNul instanceof stdClass
            && Canonical::encode($EmbeddedNul) === '{"a":1,"a\u0000b":2}'
            && Merge::apply(['a' => 1], ["\0x" => 2]) === ['a' => 1, "\0x" => 2],
         description: 'Leading-NUL keys throw ValueError on stdClass while embedded NUL and pure array mode continue working'
      );

      // # Non-mutation of caller stdClass target and patch (including nested objects and numeric/empty keys)
      $NestedTarget = (object) ['keep' => 1, 'change' => 'old', 'remove' => true];
      $Target = (object) ['nested' => $NestedTarget, '0' => 'zero', '' => 'empty', 'top' => 'stay'];
      $PatchNested = (object) ['change' => 'new', 'remove' => null, 'added' => (object) ['x' => 1, 'y' => null]];
      $Patch = (object) ['nested' => $PatchNested, '0' => null, '' => 'updated'];

      $Updated = Merge::apply($Target, $Patch);

      yield assert(
         assertion: $Updated instanceof stdClass
            && $Updated !== $Target
            && $Updated->nested !== $NestedTarget
            && $Updated->nested->added !== $PatchNested->added
            && Canonical::encode($Target) === '{"":"empty","0":"zero","nested":{"change":"old","keep":1,"remove":true},"top":"stay"}'
            && Canonical::encode($Patch) === '{"":"updated","0":null,"nested":{"added":{"x":1,"y":null},"change":"new","remove":null}}'
            && Canonical::encode($Updated) === '{"":"updated","nested":{"added":{"x":1},"change":"new","keep":1},"top":"stay"}',
         description: 'Caller stdClass target and patch are never mutated in-place'
      );
   }
);
