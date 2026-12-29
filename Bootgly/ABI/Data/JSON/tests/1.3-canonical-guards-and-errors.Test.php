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


use const INF;
use const NAN;
use function assert;
use function fclose;
use function fopen;
use function ini_get;
use function ini_set;
use JsonSerializable;
use RuntimeException;
use stdClass;
use ValueError;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ACI\Tests\Suite\Test;


enum CanonicalUnitEnum_1_3
{
   case Plain;
}

enum CanonicalBadUtf8Enum_1_3: string
{
   case Broken = "\xED\xA0\x80";
}

class CanonicalStdSubclass_1_3 extends stdClass
{
   public int $a = 1;
}

/**
 * Alternating container + JsonSerializable wrapper bomb: nests `$containers`
 * levels, each preceded by `$wraps` consecutive JsonSerializable unwraps.
 */
class CanonicalUnwrapBomb_1_3 implements JsonSerializable
{
   public int $containers;
   public int $wraps;
   public int $perLevel;
   public string $mode;

   public function __construct (int $containers, int $wraps, int $perLevel, string $mode = 'list')
   {
      $this->containers = $containers;
      $this->wraps = $wraps;
      $this->perLevel = $perLevel;
      $this->mode = $mode;
   }

   public function jsonSerialize (): mixed
   {
      if ($this->wraps > 1) {
         return new self($this->containers, $this->wraps - 1, $this->perLevel, $this->mode);
      }
      if ($this->containers > 1) {
         $Next = new self($this->containers - 1, $this->perLevel, $this->perLevel, $this->mode);

         return match ($this->mode) {
            'assoc' => ['n' => $Next],
            'std' => (object) ['n' => $Next],
            default => [$Next],
         };
      }

      return 1;
   }
}


return new Test(
   description: 'JSON\Canonical::encode() enforces depth, O(depth) unwrap, cycle, UTF-8, NUL-stdClass, float, type guards and restores serialize_precision',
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

      // # Depth validation and exact boundaries
      yield assert(
         assertion: $throwsValueError(static fn () => Canonical::encode(1, 0))
            && $throwsValueError(static fn () => Canonical::encode(1, -5))
            && Canonical::encode(1, 1) === '1'
            && Canonical::encode([1, 2], 1) === '[1,2]'
            && Canonical::encode(['a' => 1], 1) === '{"a":1}'
            && Canonical::encode((object) ['a' => 1], 1) === '{"a":1}'
            && $throwsValueError(static fn () => Canonical::encode([[1]], 1))
            && $throwsValueError(static fn () => Canonical::encode(['a' => ['b' => 1]], 1))
            && $throwsValueError(static fn () => Canonical::encode((object) ['a' => new stdClass], 1))
            && Canonical::encode([[1]], 2) === '[[1]]'
            && $throwsValueError(static fn () => Canonical::encode([[[1]]], 2)),
         description: 'Invalid depth (< 1) and exceeded nesting depths throw ValueError at exact bounds'
      );

      // # O(depth) JsonSerializable unwrap bound (alternating container + unwrap bomb)
      $BombSmallList = new CanonicalUnwrapBomb_1_3(20, 20, 20, 'list');
      $BombSmallObj = new CanonicalUnwrapBomb_1_3(20, 20, 20, 'assoc');
      $BombSmallStd = new CanonicalUnwrapBomb_1_3(20, 20, 20, 'std');
      $BombMax = new CanonicalUnwrapBomb_1_3(511, 511, 511, 'list');

      // ! Many sibling JsonSerializable elements in one flat list MUST still succeed
      $Sibling = new class implements JsonSerializable
      {
         public function jsonSerialize (): mixed
         {
            return 1;
         }
      };
      $siblings = [];
      for ($index = 0; $index < 600; $index++) {
         $siblings[] = $Sibling;
      }

      yield assert(
         assertion: $throwsValueError(static fn () => Canonical::encode($BombSmallList, 25))
            && $throwsValueError(static fn () => Canonical::encode($BombSmallObj, 25))
            && $throwsValueError(static fn () => Canonical::encode($BombSmallStd, 25))
            && $throwsValueError(static fn () => Canonical::encode($BombMax))
            && Canonical::encode($siblings, 4)[0] === '[',
         description: 'Alternating container (list/assoc/stdClass) + JsonSerializable unwrap bombs fail closed in O($depth) while 600 siblings still encode'
      );

      // # Circular references (stdClass, JsonSerializable, cross-type, array reference)
      $CyclicStd = new stdClass;
      $CyclicStd->self = $CyclicStd;

      $CyclicSerializable = new class implements JsonSerializable
      {
         public function jsonSerialize (): mixed
         {
            return $this;
         }
      };

      $CrossStd = new stdClass;
      $CrossSerializable = new class ($CrossStd) implements JsonSerializable
      {
         public stdClass $Node;

         public function __construct (stdClass $Node)
         {
            $this->Node = $Node;
         }

         public function jsonSerialize (): mixed
         {
            return $this->Node;
         }
      };
      $CrossStd->back = $CrossSerializable;

      $InfiniteChain = new class implements JsonSerializable
      {
         public function jsonSerialize (): mixed
         {
            return new self;
         }
      };

      $cyclicArray = [];
      $cyclicArray['self'] = &$cyclicArray;

      yield assert(
         assertion: $throwsValueError(static fn () => Canonical::encode($CyclicStd))
            && $throwsValueError(static fn () => Canonical::encode($CyclicSerializable))
            && $throwsValueError(static fn () => Canonical::encode($CrossSerializable))
            && $throwsValueError(static fn () => Canonical::encode($InfiniteChain, 4))
            && $throwsValueError(static fn () => Canonical::encode($cyclicArray, 8)),
         description: 'Direct, cross-type, infinite JsonSerializable chain and array cycles throw ValueError'
      );

      // # Shared non-cyclic DAG references MUST succeed
      $Shared = (object) ['x' => 1];
      $SharedSerializable = new class implements JsonSerializable
      {
         public function jsonSerialize (): mixed
         {
            return ['v' => 2];
         }
      };
      yield assert(
         assertion: Canonical::encode([$Shared, $Shared, $SharedSerializable, $SharedSerializable])
            === '[{"x":1},{"x":1},{"v":2},{"v":2}]',
         description: 'Shared non-cyclic objects (DAGs) encode cleanly without false cycle errors'
      );

      // # Leading-NUL property names on stdClass throw ValueError (prevents json_encode() differential),
      //   while embedded NUL on stdClass and leading NUL in associative PHP arrays stay valid per RFC 8785
      $MangledStd = (object) ["\0*\0role" => 'admin', 'ok' => 1];
      $LeadingNulStd = (object) ["\0" => 1];
      $EmbeddedNulStd = (object) ["a\0b" => 1];
      yield assert(
         assertion: $throwsValueError(static fn () => Canonical::encode($MangledStd))
            && $throwsValueError(static fn () => Canonical::encode($LeadingNulStd))
            && Canonical::encode($EmbeddedNulStd) === '{"a\u0000b":1}'
            && Canonical::encode(["\0" => 1, "\0*\0role" => 'admin']) === '{"\u0000":1,"\u0000*\u0000role":"admin"}',
         description: 'Leading-NUL stdClass property names throw ValueError while embedded NUL and array keys stay valid'
      );

      // # Non-finite floats
      yield assert(
         assertion: $throwsValueError(static fn () => Canonical::encode(NAN))
            && $throwsValueError(static fn () => Canonical::encode(INF))
            && $throwsValueError(static fn () => Canonical::encode(-INF))
            && $throwsValueError(static fn () => Canonical::encode(['x' => INF])),
         description: 'NAN, INF and -INF throw ValueError'
      );

      // # Invalid UTF-8 sequences and lone surrogates (values, keys, BackedEnum)
      $invalidUtf8 = [
         "\x80",
         "\xC0\x80",
         "\xE0\x80\x80",
         "\xED\xA0\x80",
         "\xED\xBF\xBF",
         "\xED\xA0\xBD\xED\xB8\x80",
         "\xF0\x80\x80\x80",
         "\xF4\x90\x80\x80",
         "\xFE",
         "\xFF",
         "\xE2\x82",
      ];
      $utf8Rejected = true;
      foreach ($invalidUtf8 as $bad) {
         if (
            $throwsValueError(static fn () => Canonical::encode($bad)) === false
            || $throwsValueError(static fn () => Canonical::encode([$bad => 1])) === false
         ) {
            $utf8Rejected = false;

            break;
         }
      }
      yield assert(
         assertion: $utf8Rejected === true
            && $throwsValueError(static fn () => Canonical::encode(CanonicalBadUtf8Enum_1_3::Broken)),
         description: 'Invalid UTF-8 and lone surrogates in values, object keys and BackedEnum throw ValueError'
      );

      // # Unsupported PHP types
      $PlainObject = new class
      {
         public int $x = 1;
      };
      $StdSubclass = new CanonicalStdSubclass_1_3;
      $Closure = static fn (): int => 1;
      $stream = fopen('php://memory', 'rb');
      try {
         $unsupportedOk = $throwsValueError(static fn () => Canonical::encode($PlainObject))
            && $throwsValueError(static fn () => Canonical::encode($StdSubclass))
            && $throwsValueError(static fn () => Canonical::encode(CanonicalUnitEnum_1_3::Plain))
            && $throwsValueError(static fn () => Canonical::encode($Closure))
            && $throwsValueError(static fn () => Canonical::encode($stream));
      }
      finally {
         if ($stream !== false) {
            fclose($stream);
         }
      }
      yield assert(
         assertion: $unsupportedOk === true,
         description: 'Arbitrary objects, stdClass subclasses, UnitEnum, closures and resources throw ValueError'
      );

      // # serialize_precision restoration across non-default start, errors, re-entry and mutating JsonSerializable
      $originalPrecision = (string) ini_get('serialize_precision');
      ini_set('serialize_precision', '6');
      try {
         $encoded = Canonical::encode(0.12345678901234568);
         $restoredAfterSuccess = ini_get('serialize_precision') === '6';

         $threwOnError = $throwsValueError(static fn () => Canonical::encode(INF));
         $restoredAfterError = ini_get('serialize_precision') === '6';

         $Mutator = new class implements JsonSerializable
         {
            public function jsonSerialize (): mixed
            {
               ini_set('serialize_precision', '2');

               return [
                  'reentrant' => Canonical::encode(1e-6),
                  'value' => 0.12345678901234568,
               ];
            }
         };
         $mutatorEncoded = Canonical::encode($Mutator);
         $restoredAfterMutator = ini_get('serialize_precision') === '6';

         $Throwing = new class implements JsonSerializable
         {
            public function jsonSerialize (): mixed
            {
               throw new RuntimeException('boom');
            }
         };
         $caughtRuntime = false;
         try {
            Canonical::encode($Throwing);
         }
         catch (RuntimeException) {
            $caughtRuntime = true;
         }
         $restoredAfterThrow = ini_get('serialize_precision') === '6';

         // # Starting at `-1` when a JsonSerializable mutates it to `'6'` (both returning a string and throwing)
         ini_set('serialize_precision', '-1');
         $StringMutator = new class implements JsonSerializable
         {
            public function jsonSerialize (): mixed
            {
               ini_set('serialize_precision', '6');

               return 'no-floats';
            }
         };
         $stringMutatorEncoded = Canonical::encode($StringMutator);
         $restoredToMinusOneOnString = ini_get('serialize_precision') === '-1';

         $ThrowingMutator = new class implements JsonSerializable
         {
            public function jsonSerialize (): mixed
            {
               ini_set('serialize_precision', '6');

               throw new RuntimeException('mutated-and-threw');
            }
         };
         $caughtThrowingMutator = false;
         try {
            Canonical::encode($ThrowingMutator);
         }
         catch (RuntimeException) {
            $caughtThrowingMutator = true;
         }
         $restoredToMinusOneOnThrow = ini_get('serialize_precision') === '-1';
      }
      finally {
         ini_set('serialize_precision', $originalPrecision);
      }

      yield assert(
         assertion: $encoded === '0.12345678901234568'
            && $restoredAfterSuccess === true
            && $threwOnError === true
            && $restoredAfterError === true
            && $mutatorEncoded === '{"reentrant":"0.000001","value":0.12345678901234568}'
            && $restoredAfterMutator === true
            && $caughtRuntime === true
            && $restoredAfterThrow === true
            && $stringMutatorEncoded === '"no-floats"'
            && $restoredToMinusOneOnString === true
            && $caughtThrowingMutator === true
            && $restoredToMinusOneOnThrow === true,
         description: 'serialize_precision is always restored (both from non-default and from -1 on string return or throw)'
      );
   }
);
