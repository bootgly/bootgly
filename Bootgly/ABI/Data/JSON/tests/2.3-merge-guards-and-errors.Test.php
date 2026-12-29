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


use function assert;
use stdClass;
use ValueError;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ABI\Data\JSON\Merge;
use Bootgly\ACI\Tests\Suite\Test;


class MergeStdSubclass_2_3 extends stdClass
{
   public int $a = 1;
}


return new Test(
   description: 'JSON\Merge::apply() and diff() enforce depth bounds, cycle guards, NUL-stdClass guards, DAG support and exact stdClass matching',
   test: function () {
      $throwsValueError = static function (callable $Call): bool {
         try {
            $Call();

            return false;
         }
         catch (ValueError) {
            return true;
         }
      };

      // # Depth validation (< 1) and exact boundaries on apply() and diff() (including added/replaced subtrees)
      yield assert(
         assertion: $throwsValueError(static fn () => Merge::apply(1, 2, 0))
            && $throwsValueError(static fn () => Merge::apply(1, 2, -1))
            && $throwsValueError(static fn () => Merge::diff(1, 2, 0))
            && $throwsValueError(static fn () => Merge::diff(1, 2, -1))
            && Merge::apply(['a' => 1], ['b' => 2], 1) === ['a' => 1, 'b' => 2]
            && $throwsValueError(static fn () => Merge::apply(['a' => ['x' => 1]], ['a' => ['y' => 2]], 1))
            && $throwsValueError(static fn () => Merge::apply(['a' => 1], ['a' => [[[[[1]]]]]], 2))
            && $throwsValueError(static fn () => Merge::apply((object) ['a' => []], (object) ['a' => []], 1))
            && Merge::apply(['a' => ['x' => 1]], ['a' => ['y' => 2]], 2) === ['a' => ['x' => 1, 'y' => 2]]
            && Merge::diff(['a' => 1], ['a' => 2], 1) === ['a' => 2]
            && $throwsValueError(static fn () => Merge::diff(['a' => ['x' => 1]], ['a' => ['x' => 2]], 1))
            && Merge::diff(['a' => ['x' => 1]], ['a' => ['x' => 2]], 2) === ['a' => ['x' => 2]]
            && Merge::diff(['a' => [1, 2]], ['a' => [1, 2]], 2) === []
            && $throwsValueError(static fn () => Merge::diff(['a' => [[1]]], ['a' => [[1]]], 2))
            && $throwsValueError(static fn () => Merge::diff(['a' => [['x' => 1]]], ['a' => [['x' => 1]]], 2))
            && $throwsValueError(static fn () => Merge::diff(['a' => [(object) ['x' => 1]]], ['a' => [(object) ['x' => 1]]], 2))
            && $throwsValueError(static fn () => Merge::diff(['a' => 1], ['a' => 1, 'new' => ['b' => ['c' => 1]]], 2))
            && $throwsValueError(static fn () => Merge::diff(['a' => 1], ['a' => ['b' => ['c' => 1]]], 2))
            && $throwsValueError(static fn () => Merge::diff(1, ['a' => ['b' => 1]], 1))
            && $throwsValueError(static fn () => Merge::diff(1, (object) ['a' => (object) ['b' => 1]], 1)),
         description: 'Invalid depth (< 1) and exceeded nesting depths (including list patches, object maps in lists, and added/replaced subtrees) throw ValueError'
      );

      // # Circular stdClass and array references in patch, target, diff inputs, added/replaced subtrees and nested lists
      $CyclicPatch = new stdClass;
      $CyclicPatch->self = $CyclicPatch;

      $CyclicPatchViaList = new stdClass;
      $CyclicPatchViaList->items = [$CyclicPatchViaList];

      $CyclicTarget = new stdClass;
      $CyclicTarget->self = $CyclicTarget;
      $DeepPatch = (object) ['self' => (object) ['self' => (object) ['x' => 1]]];

      $CyclicListA = new stdClass;
      $CyclicListA->self = $CyclicListA;
      $CyclicListB = new stdClass;
      $CyclicListB->self = $CyclicListB;

      $cyclicArray = [];
      $cyclicArray['self'] = &$cyclicArray;

      $cyclicList = [];
      $cyclicList[] = &$cyclicList;

      yield assert(
         assertion: $throwsValueError(static fn () => Merge::apply(new stdClass, $CyclicPatch))
            && $throwsValueError(static fn () => Merge::apply(new stdClass, $CyclicPatchViaList))
            && $throwsValueError(static fn () => Merge::apply($CyclicTarget, $DeepPatch))
            && $throwsValueError(static fn () => Merge::apply([], $cyclicArray, 8))
            && $throwsValueError(static fn () => Merge::apply(['a' => 1], ['a' => $cyclicList], 8))
            && $throwsValueError(static fn () => Merge::apply((object) ['items' => []], (object) ['items' => [(object) ["\0*\0role" => 'admin', 'ok' => 1]]]))
            && $throwsValueError(static fn () => Merge::apply([], [(object) ["\0*\0role" => 'admin']]))
            && $throwsValueError(static fn () => Merge::diff($CyclicTarget, $CyclicTarget))
            && $throwsValueError(static fn () => Merge::diff($CyclicTarget, (object) ['self' => (object) ['x' => 1]]))
            && $throwsValueError(static fn () => Merge::diff(['a' => 1], ['a' => 1, 'new' => $CyclicListA]))
            && $throwsValueError(static fn () => Merge::diff(['a' => 1], ['a' => $CyclicListA]))
            && $throwsValueError(static fn () => Merge::diff(['a' => [1, $CyclicListA]], ['a' => [2, $CyclicListA]]))
            && $throwsValueError(static fn () => Merge::diff(1, $CyclicListA))
            && $throwsValueError(static fn () => Merge::diff(['items' => [$CyclicListA]], ['items' => [$CyclicListB]]))
            && $throwsValueError(static fn () => Merge::diff(['items' => [$CyclicListA]], ['items' => [$CyclicListA]]))
            && $throwsValueError(static fn () => Merge::diff(['items' => $cyclicList], ['items' => $cyclicList], 8)),
         description: 'Circular stdClass and array references in apply() and diff() (including added/replaced subtrees and lists) throw ValueError'
      );

      // # Leading-NUL stdClass keys refused in diff() while pure array mode stays valid
      yield assert(
         assertion: $throwsValueError(static fn () => Merge::diff((object) ['a' => 1], (object) ['a' => 1, "\0x" => 2]))
            && $throwsValueError(static fn () => Merge::diff(['a' => 1], (object) ["\0x" => 2]))
            && $throwsValueError(static fn () => Merge::diff(['a' => 1], ['a' => 1, 'new' => (object) ["\0x" => 1]]))
            && $throwsValueError(static fn () => Merge::diff(['a' => [(object) ["\0x" => 1]]], ['a' => [(object) ["\0x" => 1]]]))
            && Merge::diff(['a' => 1], ['a' => 1, "\0x" => 2]) === ["\0x" => 2],
         description: 'Leading-NUL stdClass keys throw ValueError in diff() while pure array mode preserves them'
      );

      // # Shared non-cyclic DAG references MUST succeed without cross-branch aliasing (including inside added subtrees)
      $Shared = (object) ['v' => 1];
      $DagTarget = (object) ['a' => $Shared, 'b' => $Shared];
      $DagPatch = (object) ['a' => (object) ['v' => 2], 'b' => (object) ['w' => 3]];
      $DagMerged = Merge::apply($DagTarget, $DagPatch);
      $DagDiff = Merge::diff($DagTarget, $DagMerged);
      $DagAdded = Merge::diff(['a' => 1], ['a' => 1, 'dag' => [$Shared, $Shared]]);

      yield assert(
         assertion: $Shared->v === 1
            && Canonical::encode($DagMerged) === '{"a":{"v":2},"b":{"v":1,"w":3}}'
            && Canonical::encode($DagDiff) === '{"a":{"v":2},"b":{"w":3}}'
            && Canonical::encode($DagAdded) === '{"dag":[{"v":1},{"v":1}]}',
         description: 'Shared non-cyclic stdClass DAGs merge and diff cleanly without mutating shared nodes'
      );

      // # Exact stdClass matching: subclasses of stdClass are treated as opaque non-object values
      $Sub = new MergeStdSubclass_2_3;
      $Replaced = Merge::apply(['a' => 1], $Sub);

      yield assert(
         assertion: $Replaced === $Sub
            && Merge::diff($Sub, ['a' => 2]) === ['a' => 2],
         description: 'Subclasses of stdClass are treated as non-object JSON values rather than merged'
      );
   }
);
