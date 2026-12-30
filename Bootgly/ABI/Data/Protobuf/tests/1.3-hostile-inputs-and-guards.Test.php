<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Tests;


use function assert;
use function chr;
use function count;
use function hex2bin;
use function hrtime;
use function str_contains;
use function str_repeat;
use function strlen;
use stdClass;
use Throwable;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Failure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds;
use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Map;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Message\Unknown;
use Bootgly\ABI\Data\Protobuf\OneOf;
use Bootgly\ABI\Data\Protobuf\Schema;
use Bootgly\ACI\Tests\Suite\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;


enum StringEnum_1_3: string
{
   case A = 'a';
}

enum PureEnum_1_3
{
   case A;
}

enum GoodEnum_1_3: int
{
   case Zero = 0;
   case Active = 1;
}

enum HugeEnum_1_3: int
{
   case Zero = 0;
   case TooLarge = 2_147_483_648;
}

final class HostileTarget_1_3 extends Message
{
   #[Field(1, Types::Int64)]
   public int $i64 = 0;

   #[Field(2, Types::String)]
   public string $text = '';

   #[Field(3, Types::Fixed32)]
   public int $f32 = 0;

   #[Field(4, Types::Fixed64)]
   public int|string $f64 = 0;

   /** @var array<int,bool> */
   #[Field(5, Types::Bool, repeated: true)]
   public array $bools = [];

   /** @var array<int,int> */
   #[Field(6, Types::Fixed32, repeated: true)]
   public array $f32s = [];

   /** @var array<int,int|string> */
   #[Field(7, Types::Fixed64, repeated: true)]
   public array $f64s = [];

   #[Field(8, Types::Message, class: self::class)]
   public null|self $Next = null;

   /** @var array<int|string,int> */
   #[Map(9, Types::String, Types::Int32)]
   public array $entries = [];

   /** @var array<int,string> */
   #[Field(10, Types::String, repeated: true)]
   public array $strings = [];

   /** @var array<int,self> */
   #[Field(11, Types::Message, repeated: true, class: self::class)]
   public array $Children = [];

   /** @var array<int,self> */
   #[Map(12, Types::Int32, Types::Message, class: self::class)]
   public array $SubMap = [];

   #[Field(13, Types::String, optional: true)]
   public null|string $optText = null;
}

final class DagNode_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public int $v = 0;

   #[Field(2, Types::Message, class: self::class)]
   public null|self $Left = null;

   #[Field(3, Types::Message, class: self::class)]
   public null|self $Right = null;
}

final class UntypedEnum_1_3 extends Message
{
   #[Field(1, Types::Enum)]
   public mixed $raw = 0;
}

abstract class AbstractBad_1_3 extends Message {}

final class BadCtor_1_3 extends Message
{
   public function __construct (int $required) {}
}

final class BadPrivateCtor_1_3 extends Message
{
   private function __construct () {}
}

final class BadNestedCtorField_1_3 extends Message
{
   #[Field(1, Types::Message, class: BadCtor_1_3::class)]
   public null|BadCtor_1_3 $Sub = null;
}

final class BadNestedCtorMap_1_3 extends Message
{
   /** @var array<int|string,BadCtor_1_3> */
   #[Map(1, Types::String, Types::Message, class: BadCtor_1_3::class)]
   public array $Map = [];
}

final class BadNestedPrivateCtor_1_3 extends Message
{
   #[Field(1, Types::Message, class: BadPrivateCtor_1_3::class)]
   public null|BadPrivateCtor_1_3 $Sub = null;
}

final class BadInnerSchema_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public int $nonZero = 7;
}

final class MapToBadInner_1_3 extends Message
{
   /** @var array<int,BadInnerSchema_1_3> */
   #[Map(1, Types::Int32, Types::Message, class: BadInnerSchema_1_3::class)]
   public array $Map = [];
}

final class MapToBadInnerHigh_1_3 extends Message
{
   /** @var array<int,BadInnerSchema_1_3> */
   #[Map(16, Types::Int32, Types::Message, class: BadInnerSchema_1_3::class)]
   public array $Map = [];
}

final class MapPrecedence_1_3 extends Message
{
   /** @var array<int|string,int> */
   #[Map(1, Types::String, Types::Int64)]
   public array $mI64 = [];

   /** @var array<int|string,string> */
   #[Map(2, Types::String, Types::String)]
   public array $mStr = [];

   /** @var array<int|string,DualSub_1_3> */
   #[Map(3, Types::String, Types::Message, class: DualSub_1_3::class)]
   public array $MSub = [];

   /** @var array<int|string,int> */
   #[Map(16, Types::String, Types::Int64)]
   public array $mI64High = [];

   /** @var array<int|string,string> */
   #[Map(17, Types::String, Types::String)]
   public array $mStrHigh = [];

   /** @var array<int|string,DualSub_1_3> */
   #[Map(18, Types::String, Types::Message, class: DualSub_1_3::class)]
   public array $MSubHigh = [];
}

final class SimpleTight_1_3 extends Message
{
   #[Field(1, Types::String)]
   public string $text = '';

   #[Field(2, Types::Int32)]
   public int $a = 0;

   #[Field(3, Types::Int32)]
   public int $b = 0;

   #[Field(4, Types::Bytes)]
   public string $blob = '';

   #[Field(5, Types::Int32)]
   public int $c = 0;

   #[Field(6, Types::Int32)]
   public int $d = 0;
}

final class SimpleUntyped_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public mixed $n = 0;

   #[Field(2, Types::String)]
   public mixed $s = '';
}

final class BadDuplicate_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public int $a = 0;

   #[Field(1, Types::String)]
   public string $b = '';
}

final class BadReserved_1_3 extends Message
{
   #[Field(19_000, Types::Int32)]
   public int $a = 0;
}

final class BadZeroField_1_3 extends Message
{
   #[Field(0, Types::Int32)]
   public int $a = 0;
}

final class BadMaxField_1_3 extends Message
{
   #[Field(536_870_912, Types::Int32)]
   public int $a = 0;
}

final class BadBothFieldMap_1_3 extends Message
{
   /** @var array<int|string,int> */
   #[Field(1, Types::Int32)]
   #[Map(2, Types::String, Types::Int32)]
   public array $both = [];
}

final class BadOneOfAlone_1_3 extends Message
{
   #[OneOf('g')]
   public null|int $a = null;
}

final class BadOneOfNonNull_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   #[OneOf('g')]
   public int $a = 0;
}

final class BadOptionalNonNull_1_3 extends Message
{
   #[Field(1, Types::Int32, optional: true)]
   public int $a = 0;
}

final class BadNoDefault_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public int $a;
}

final class BadPrivate_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   private int $a = 0;
}

final class BadReadonly_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public readonly int $a;
}

final class BadMapKey_1_3 extends Message
{
   /** @var array<int|string,int> */
   #[Map(1, Types::Float, Types::Int32)]
   public array $m = [];
}

final class BadStringEnum_1_3 extends Message
{
   #[Field(1, Types::Enum, class: StringEnum_1_3::class)]
   public int $e = 0;
}

final class BadPureEnum_1_3 extends Message
{
   #[Field(1, Types::Enum, class: PureEnum_1_3::class)]
   public int $e = 0;
}

final class BadHugeEnum_1_3 extends Message
{
   #[Field(1, Types::Enum, class: HugeEnum_1_3::class)]
   public int|HugeEnum_1_3 $E = HugeEnum_1_3::Zero;
}

final class BadMessageClass_1_3 extends Message
{
   #[Field(1, Types::Message, class: stdClass::class)]
   public null|object $Sub = null;
}

final class BadUint64Type_1_3 extends Message
{
   #[Field(1, Types::Uint64)]
   public int $u = 0;
}

final class BadFixed64Type_1_3 extends Message
{
   #[Field(1, Types::Fixed64)]
   public int $f = 0;
}

final class BadOptUint64Type_1_3 extends Message
{
   #[Field(1, Types::Uint64, optional: true)]
   public null|int $u = null;
}

final class BadBoundEnumType_1_3 extends Message
{
   #[Field(1, Types::Enum, class: GoodEnum_1_3::class)]
   public int $e = 0;
}

final class BadInt32Type_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public string $s = '';
}

final class BadDoubleType_1_3 extends Message
{
   #[Field(1, Types::Double)]
   public int $d = 0;
}

final class BadBoolType_1_3 extends Message
{
   #[Field(1, Types::Bool)]
   public int $b = 0;
}

final class BadStringType_1_3 extends Message
{
   #[Field(1, Types::String)]
   public int $s = 0;
}

final class BadUnboundEnumType_1_3 extends Message
{
   #[Field(1, Types::Enum)]
   public string $e = '';
}

final class BadDefaultInt_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public int $n = 5;
}

final class BadDefaultNegZero_1_3 extends Message
{
   #[Field(1, Types::Double)]
   public float $d = -0.0;
}

final class BadDefaultNull_1_3 extends Message
{
   #[Field(1, Types::Int32)]
   public null|int $n = null;
}

final class BadDefaultString_1_3 extends Message
{
   #[Field(1, Types::String)]
   public string $s = 'non-empty';
}

final class BadDefaultBool_1_3 extends Message
{
   #[Field(1, Types::Bool)]
   public bool $b = true;
}

final class BadDefaultEnum_1_3 extends Message
{
   #[Field(1, Types::Enum, class: GoodEnum_1_3::class)]
   public GoodEnum_1_3 $E = GoodEnum_1_3::Active;
}

final class BadDefaultUint64_1_3 extends Message
{
   #[Field(1, Types::Uint64)]
   public int|string $u = '1';
}

final class BadScalarClass_1_3 extends Message
{
   #[Field(1, Types::Int32, class: HostileTarget_1_3::class)]
   public int $n = 0;
}

final class BadRepeatedNonArray_1_3 extends Message
{
   #[Field(1, Types::Int32, repeated: true)]
   public int $r = 0;
}

final class BadMapNonEmptyDefault_1_3 extends Message
{
   /** @var array<int|string,int> */
   #[Map(1, Types::String, Types::Int32)]
   public array $m = ['a' => 1];
}

final class BadUint64StringOnly_1_3 extends Message
{
   #[Field(1, Types::Uint64)]
   public string $u = '0';
}

final class BadMessagePropType_1_3 extends Message
{
   #[Field(1, Types::Message, class: HostileTarget_1_3::class)]
   public null|string $Sub = null;
}

final class BadOptNonNullDefault_1_3 extends Message
{
   #[Field(1, Types::Int32, optional: true)]
   public null|int $a = 0;
}

interface IfaceA_1_3 {}
interface IfaceB_1_3 {}
interface IfaceC_1_3 {}

final class DualSub_1_3 extends Message implements IfaceA_1_3, IfaceB_1_3
{
   #[Field(1, Types::Int32)]
   public int $id = 0;
}

final class ValidDnfAndObjectEnum_1_3 extends Message
{
   #[Field(1, Types::Message, class: DualSub_1_3::class)]
   public (IfaceA_1_3&IfaceB_1_3)|null $Sub = null;

   #[Field(2, Types::Enum, class: GoodEnum_1_3::class)]
   public object $E = GoodEnum_1_3::Zero;
}

final class BadDnf_1_3 extends Message
{
   #[Field(1, Types::Message, class: DualSub_1_3::class)]
   public (IfaceA_1_3&IfaceC_1_3)|null $Sub = null;
}


return new Test(
   description: 'Protobuf hostile wire inputs, resource guards (size/depth/elements/cycles), schema validation and fuzz resilience',
   test: function () {
      // # Wire corruption cases -> exact Failure::Kind
      $wireCases = [
         // Truncated varint
         ['0880', Kinds::Truncated],
         ['08808080', Kinds::Truncated],
         // Truncated 32-bit fixed32 (field #3, wire 5)
         ['1d010203', Kinds::Truncated],
         // Truncated 64-bit fixed64 (field #4, wire 1)
         ['2101020304050607', Kinds::Truncated],
         // Truncated length-delimited string (claims 10 bytes, only 2 follow)
         ['120a6162', Kinds::Truncated],
         // 10th-byte varint overflow (0x02) & 11-byte varint
         ['0880808080808080808002', Kinds::OverlongVarint],
         ['088080808080808080808001', Kinds::OverlongVarint],
         // Field number 0 & tag > 32-bit (field 536870912)
         ['0001', Kinds::InvalidFieldNumber],
         ['808080801001', Kinds::InvalidFieldNumber],
         // Unsupported wire types: group start 3, group end 4, invalid 6, invalid 7
         ['0b0c', Kinds::UnsupportedWireType],
         ['0c', Kinds::UnsupportedWireType],
         ['0e', Kinds::UnsupportedWireType],
         ['0f', Kinds::UnsupportedWireType],
         // Giant length prefixes (2^31 = invalid signed 32-bit length; 2^64-1 = negative int64 length)
         ['128080808008', Kinds::InvalidLength],
         ['12ffffffffffffffffff01', Kinds::InvalidLength],
         // Packed fixed32 non-multiple of 4 (5 bytes), packed fixed64 non-multiple of 8 (9 bytes), truncated packed varint
         ['32050102030405', Kinds::InvalidPacked],
         ['3a09010203040506070809', Kinds::InvalidPacked],
         ['2a020180', Kinds::InvalidPacked],
         // Packed OverlongVarint must preserve OverlongVarint (not wrap into InvalidPacked) (R1-T7)
         ['2a0a80808080808080808002', Kinds::OverlongVarint],
         // Malformed map-entry tags & truncated skips inside field #9 (tag 0x4a) (R1-T7)
         ['4a020001', Kinds::InvalidFieldNumber],
         ['4a06808080801001', Kinds::InvalidFieldNumber],
         ['4a010b', Kinds::UnsupportedWireType],
         ['4a020880', Kinds::Truncated],
         ['4a0419010203', Kinds::Truncated],
         ['4a031d0102', Kinds::Truncated],
         // Invalid UTF-8 in proto3 string (bare continuation, overlong NUL, lone surrogate U+D800, > U+10FFFF)
         ['120180', Kinds::InvalidUTF8],
         ['1202c080', Kinds::InvalidUTF8],
         ['1203eda080', Kinds::InvalidUTF8],
         ['1204f4908080', Kinds::InvalidUTF8],
      ];
      $wireOk = true;
      foreach ($wireCases as [$hex, $expectedKind]) {
         try {
            Protobuf::decode((string) hex2bin($hex), HostileTarget_1_3::class);
            $wireOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== $expectedKind) {
               $wireOk = false;
               break;
            }
         }
      }

      // 10-byte non-minimal zero (10th byte = 0x00) and 2^63 (10th byte = 0x01) ARE valid
      $TenByteZero = Protobuf::decode((string) hex2bin('0880808080808080808000'), HostileTarget_1_3::class);

      // Invalid UTF-8 also rejected on ENCODE
      $BadUtf8 = new HostileTarget_1_3();
      $BadUtf8->text = "ok\xED\xA0\x80";
      $encodeUtf8Rejected = false;
      try {
         Protobuf::encode($BadUtf8);
      }
      catch (Failure $Error) {
         $encodeUtf8Rejected = $Error->Kind === Kinds::InvalidUTF8;
      }

      yield assert(
         assertion: $wireOk === true
            && $TenByteZero->i64 === 0
            && $encodeUtf8Rejected === true,
         description: 'All hostile wire corruptions, overlong varints, giant lengths, bad packed payloads and invalid UTF-8 fail closed'
      );

      // # Negative limit guards + exact maxSize boundaries (decode, encode, maxSize:0, nested, map, packed, unknown) (R1-T4)
      $negLimitsOk = true;
      $Empty = new HostileTarget_1_3();
      $negChecks = [
         static fn () => Protobuf::encode($Empty, maxSize: -1),
         static fn () => Protobuf::encode($Empty, maxDepth: -1),
         static fn () => Protobuf::decode('', HostileTarget_1_3::class, maxSize: -1),
         static fn () => Protobuf::decode('', HostileTarget_1_3::class, maxDepth: -1),
         static fn () => Protobuf::decode('', HostileTarget_1_3::class, maxElements: -1),
      ];
      foreach ($negChecks as $check) {
         try {
            $check();
            $negLimitsOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::InvalidValue) {
               $negLimitsOk = false;
               break;
            }
         }
      }

      // maxSize: 0 allows empty message (including implicit '' string) and rejects non-empty or explicit optional ''
      $zeroPasses = Protobuf::encode($Empty, maxSize: 0) === ''
         && Protobuf::decode('', HostileTarget_1_3::class, maxSize: 0)->text === '';
      $OptEmpty = new HostileTarget_1_3();
      $OptEmpty->optText = '';
      $zeroOptRejected = false;
      try {
         Protobuf::encode($OptEmpty, maxSize: 0);
      }
      catch (Failure $Error) {
         $zeroOptRejected = $Error->Kind === Kinds::SizeExceeded;
      }

      // Exact maxSize boundary on encode & decode (strlen passes; strlen - 1 fails)
      $Big = new HostileTarget_1_3();
      $Big->text = str_repeat('a', 128);
      $bigWire = Protobuf::encode($Big);
      $exactLen = strlen($bigWire);
      $exactPasses = strlen(Protobuf::encode($Big, maxSize: $exactLen)) === $exactLen
         && Protobuf::decode($bigWire, HostileTarget_1_3::class, maxSize: $exactLen)->text === $Big->text;

      $decodeSizeRejected = false;
      $encodeSizeRejected = false;
      try {
         Protobuf::decode($bigWire, HostileTarget_1_3::class, maxSize: $exactLen - 1);
      }
      catch (Failure $Error) {
         $decodeSizeRejected = $Error->Kind === Kinds::SizeExceeded;
      }
      try {
         Protobuf::encode($Big, maxSize: $exactLen - 1);
      }
      catch (Failure $Error) {
         $encodeSizeRejected = $Error->Kind === Kinds::SizeExceeded;
      }

      // Nested submessage, map, packed repeated & unknown SizeExceeded on encode
      $NestedSize = new HostileTarget_1_3();
      $NestedSize->Next = new HostileTarget_1_3();
      $NestedSize->Next->text = str_repeat('n', 40);
      $MapSize = new HostileTarget_1_3();
      $MapSize->entries = ['alpha' => 1, 'beta' => 2, 'gamma' => 3];
      $PackedSize = new HostileTarget_1_3();
      $PackedSize->f32s = [1, 2, 3, 4, 5, 6, 7, 8];
      $BigUnk = new HostileTarget_1_3();
      $BigUnk->Unknowns = [new Unknown(99, 2, str_repeat('z', 100))];

      $compoundSizesOk = true;
      foreach ([$NestedSize, $MapSize, $PackedSize, $BigUnk] as $CaseMsg) {
         $full = Protobuf::encode($CaseMsg);
         $len = strlen($full);
         if (Protobuf::encode($CaseMsg, maxSize: $len) !== $full) {
            $compoundSizesOk = false;
            break;
         }
         try {
            Protobuf::encode($CaseMsg, maxSize: $len - 1);
            $compoundSizesOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::SizeExceeded) {
               $compoundSizesOk = false;
               break;
            }
         }
      }

      yield assert(
         assertion: $negLimitsOk === true
            && $zeroPasses === true
            && $zeroOptRejected === true
            && $exactPasses === true
            && $decodeSizeRejected === true
            && $encodeSizeRejected === true
            && $compoundSizesOk === true,
         description: 'Negative limit guards and exact maxSize boundaries (incl. 0, nested, map, packed and unknown) enforce cleanly'
      );

      // # DepthExceeded guard: decode/encode exact boundaries, Map (depth 1 / depth 2 for submessage), repeated Message, cycles & DAGs (R1-T4, R1-06)
      $deepWire = '';
      for ($i = 0; $i < 65; $i++) {
         $len = strlen($deepWire);
         $deepWire = "\x42" . ($len < 128 ? chr($len) : chr(($len & 0x7F) | 0x80) . chr($len >> 7)) . $deepWire;
      }
      $decodeDepthRejected = false;
      try {
         Protobuf::decode($deepWire, HostileTarget_1_3::class, maxDepth: 64);
      }
      catch (Failure $Error) {
         $decodeDepthRejected = $Error->Kind === Kinds::DepthExceeded;
      }

      // 64-deep passes at maxDepth: 64 on BOTH decode and encode; fails at maxDepth: 63 on encode!
      $okWire = '';
      for ($i = 0; $i < 64; $i++) {
         $len = strlen($okWire);
         $okWire = "\x42" . ($len < 128 ? chr($len) : chr(($len & 0x7F) | 0x80) . chr($len >> 7)) . $okWire;
      }
      $OkDeep = Protobuf::decode($okWire, HostileTarget_1_3::class, maxDepth: 64);
      $encodeExactDepthOk = Protobuf::encode($OkDeep, maxDepth: 64) === $okWire;
      $encodeDepthRejected = false;
      try {
         Protobuf::encode($OkDeep, maxDepth: 63);
      }
      catch (Failure $Error) {
         $encodeDepthRejected = $Error->Kind === Kinds::DepthExceeded;
      }

      // Map<string, int32> depth = 1; Map<int32, SubMessage> depth = 2 (R1-06); repeated Message depth = 1
      $ScalarMapMsg = new HostileTarget_1_3();
      $ScalarMapMsg->entries = ['a' => 1];
      $scalarMapWire = Protobuf::encode($ScalarMapMsg, maxDepth: 1);
      $scalarMapOk = Protobuf::decode($scalarMapWire, HostileTarget_1_3::class, maxDepth: 1)->entries === ['a' => 1];
      foreach ([
         static fn () => Protobuf::encode($ScalarMapMsg, maxDepth: 0),
         static fn () => Protobuf::decode($scalarMapWire, HostileTarget_1_3::class, maxDepth: 0),
      ] as $fn) {
         try {
            $fn();
            $scalarMapOk = false;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::DepthExceeded) {
               $scalarMapOk = false;
            }
         }
      }

      $SubMapMsg = new HostileTarget_1_3();
      $SubMapMsg->SubMap = [1 => new HostileTarget_1_3()];
      $subMapWire = Protobuf::encode($SubMapMsg, maxDepth: 2);
      // Omitted value=2 wire for field #12 (tag 0x62): key=1 -> also produces SubMessage at depth 2!
      $subMapOmittedWire = (string) hex2bin('62020801');
      $subMapDepthOk = isset(Protobuf::decode($subMapWire, HostileTarget_1_3::class, maxDepth: 2)->SubMap[1])
         && isset(Protobuf::decode($subMapOmittedWire, HostileTarget_1_3::class, maxDepth: 2)->SubMap[1]);
      foreach ([
         static fn () => Protobuf::encode($SubMapMsg, maxDepth: 1),
         static fn () => Protobuf::decode($subMapWire, HostileTarget_1_3::class, maxDepth: 1),
         static fn () => Protobuf::decode($subMapOmittedWire, HostileTarget_1_3::class, maxDepth: 1),
      ] as $fn) {
         try {
            $fn();
            $subMapDepthOk = false;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::DepthExceeded) {
               $subMapDepthOk = false;
            }
         }
      }

      $RepSubMsg = new HostileTarget_1_3();
      $RepSubMsg->Children = [new HostileTarget_1_3()];
      $repSubWire = Protobuf::encode($RepSubMsg, maxDepth: 1);
      $repSubDepthOk = count(Protobuf::decode($repSubWire, HostileTarget_1_3::class, maxDepth: 1)->Children) === 1;
      foreach ([
         static fn () => Protobuf::encode($RepSubMsg, maxDepth: 0),
         static fn () => Protobuf::decode($repSubWire, HostileTarget_1_3::class, maxDepth: 0),
      ] as $fn) {
         try {
            $fn();
            $repSubDepthOk = false;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::DepthExceeded) {
               $repSubDepthOk = false;
            }
         }
      }

      // Cyclic object graph caught by maxDepth on encode
      $Cycle = new HostileTarget_1_3();
      $Cycle->Next = $Cycle;
      $cycleRejected = false;
      try {
         Protobuf::encode($Cycle, maxDepth: 16);
      }
      catch (Failure $Error) {
         $cycleRejected = $Error->Kind === Kinds::DepthExceeded;
      }

      // Valid shared-ref DAG (depth 2) encodes cleanly; exponential 30-level diamond DAG hits fast SizeExceeded!
      $Leaf = new DagNode_1_3();
      $Leaf->v = 7;
      $Mid = new DagNode_1_3();
      $Mid->Left = $Leaf;
      $Mid->Right = $Leaf;
      $DagRoot = new DagNode_1_3();
      $DagRoot->Left = $Mid;
      $DagRoot->Right = $Mid;
      $DagDecoded = Protobuf::decode(Protobuf::encode($DagRoot, maxDepth: 4), DagNode_1_3::class, maxDepth: 4);
      $sharedDagOk = $DagDecoded->Left !== null && $DagDecoded->Right !== null
         && $DagDecoded->Left->Left !== null && $DagDecoded->Left->Left->v === 7
         && $DagDecoded->Right->Right !== null && $DagDecoded->Right->Right->v === 7;

      $Diamond = new DagNode_1_3();
      $Diamond->v = 1;
      for ($i = 0; $i < 30; $i++) {
         $Parent = new DagNode_1_3();
         $Parent->Left = $Diamond;
         $Parent->Right = $Diamond;
         $Diamond = $Parent;
      }
      $tDiamond = hrtime(true);
      $diamondRejected = false;
      try {
         Protobuf::encode($Diamond, maxSize: 4096, maxDepth: 64);
      }
      catch (Failure $Error) {
         $diamondRejected = $Error->Kind === Kinds::SizeExceeded;
      }
      $diamondMs = (hrtime(true) - $tDiamond) / 1e6;

      yield assert(
         assertion: $decodeDepthRejected === true
            && $OkDeep->Next !== null
            && $encodeExactDepthOk === true
            && $encodeDepthRejected === true
            && $scalarMapOk === true
            && $subMapDepthOk === true
            && $repSubDepthOk === true
            && $cycleRejected === true
            && $sharedDagOk === true
            && $diamondRejected === true
            && $diamondMs < 200.0,
         description: 'maxDepth enforces exact encode/decode/map(depth 1 & 2)/repeated bounds, stops cycles and terminates diamond DAGs fast'
      );

      // # ElementsExceeded guard: packed bool/fixed32/fixed64 bombs + cumulative budget across parse/map/unpack (R1-T1)
      $pack100 = "\x2a" . chr(100) . str_repeat("\x01", 100);
      $pack101 = "\x2a" . chr(101) . str_repeat("\x01", 101);
      $Ok100 = Protobuf::decode($pack100, HostileTarget_1_3::class, maxElements: 100);

      $pack101Rejected = false;
      try {
         Protobuf::decode($pack101, HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $pack101Rejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // 101 empty packed tags cannot bypass element budget
      $emptyFloodRejected = false;
      try {
         Protobuf::decode(str_repeat("\x2a\x00", 101), HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $emptyFloodRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // Default 100,000 element budget stops 100,001-bool packed bomb (under 4 MiB MAX_SIZE!)
      $bombLen = 100_001;
      $bombLenVarint = chr(($bombLen & 0x7F) | 0x80)
         . chr((($bombLen >> 7) & 0x7F) | 0x80)
         . chr($bombLen >> 14);
      $boolBomb = "\x2a" . $bombLenVarint . str_repeat("\x01", $bombLen);
      $defaultBombRejected = false;
      try {
         Protobuf::decode($boolBomb, HostileTarget_1_3::class);
      }
      catch (Failure $Error) {
         $defaultBombRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // Packed fixed32 upfront check (101 * 4 = 404 bytes) and packed fixed64 upfront check (101 * 8 = 808 bytes)
      $f32Bomb = "\x32" . chr((404 & 0x7F) | 0x80) . chr(404 >> 7) . str_repeat("\x01\x00\x00\x00", 101);
      $f32BombRejected = false;
      try {
         Protobuf::decode($f32Bomb, HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $f32BombRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      $f64Ok = "\x3a" . chr((800 & 0x7F) | 0x80) . chr(800 >> 7) . str_repeat("\x01\x00\x00\x00\x00\x00\x00\x00", 100);
      $f64Bomb = "\x3a" . chr((808 & 0x7F) | 0x80) . chr(808 >> 7) . str_repeat("\x01\x00\x00\x00\x00\x00\x00\x00", 101);
      $f64CountOk = count(Protobuf::decode($f64Ok, HostileTarget_1_3::class, maxElements: 100)->f64s) === 100;
      $f64BombRejected = false;
      try {
         Protobuf::decode($f64Bomb, HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $f64BombRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // Cumulative &$elements across multiple packed tags (60 + 60 = 120 > 100; 50 + 50 = 100 passes)
      $twoPackOk = count(Protobuf::decode(str_repeat("\x2a" . chr(50) . str_repeat("\x01", 50), 2), HostileTarget_1_3::class, maxElements: 100)->bools) === 100;
      $twoPackRejected = false;
      try {
         Protobuf::decode(str_repeat("\x2a" . chr(60) . str_repeat("\x01", 60), 2), HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $twoPackRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // Cumulative &$elements across root + nested submessage (60 root + 1 sub tag + 41 nested = 102 > 100)
      $nestedBody = str_repeat("\x08\x01", 41);
      $nestedCumWire = str_repeat("\x08\x01", 60) . "\x42" . chr(strlen($nestedBody)) . $nestedBody;
      $nestedCumRejected = false;
      try {
         Protobuf::decode($nestedCumWire, HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $nestedCumRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // Cumulative &$elements across map #9 entries (33 * 3 = 99 passes; 34 * 3 = 102 > 100 fails)
      $mapEntry = "\x4a\x05\x0a\x01a\x10\x01";
      $mapCumOk = Protobuf::decode(str_repeat($mapEntry, 33), HostileTarget_1_3::class, maxElements: 100)->entries === ['a' => 1];
      $mapCumRejected = false;
      try {
         Protobuf::decode(str_repeat($mapEntry, 34), HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $mapCumRejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      // T3: exact 100/101 maxElements boundaries for repeated string (#10, tag 0x52) and repeated message (#11, tag 0x5a)
      $repStr100Ok = count(Protobuf::decode(str_repeat("\x52\x01a", 100), HostileTarget_1_3::class, maxElements: 100)->strings) === 100;
      $repStr101Rejected = false;
      try {
         Protobuf::decode(str_repeat("\x52\x01a", 101), HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $repStr101Rejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      $repMsg100Ok = count(Protobuf::decode(str_repeat("\x5a\x00", 100), HostileTarget_1_3::class, maxElements: 100)->Children) === 100;
      $repMsg101Rejected = false;
      try {
         Protobuf::decode(str_repeat("\x5a\x00", 101), HostileTarget_1_3::class, maxElements: 100);
      }
      catch (Failure $Error) {
         $repMsg101Rejected = $Error->Kind === Kinds::ElementsExceeded;
      }

      yield assert(
         assertion: count($Ok100->bools) === 100
            && $pack101Rejected === true
            && $emptyFloodRejected === true
            && $defaultBombRejected === true
            && $f32BombRejected === true
            && $f64CountOk === true
            && $f64BombRejected === true
            && $twoPackOk === true
            && $twoPackRejected === true
            && $nestedCumRejected === true
            && $mapCumOk === true
            && $mapCumRejected === true
            && $repStr100Ok === true
            && $repStr101Rejected === true
            && $repMsg100Ok === true
            && $repMsg101Rejected === true,
         description: 'maxElements enforces exact cumulative budget across packed bool/fixed32/fixed64, multi-pack, nested, map, repeated string and repeated message entries (T3)'
      );

      // # Linear O(N) decode & O(1) encode DoS regression pins + UTF-8 batching error precedence (R1-01, R1-05, R2-L1-02..04)
      $unpacked20kWire = str_repeat("\x52\x01a", 20_000);
      $t0 = hrtime(true);
      $Unpacked20k = Protobuf::decode($unpacked20kWire, HostileTarget_1_3::class, maxElements: 30_000);
      $unpacked20kMs = (hrtime(true) - $t0) / 1e6;

      $Map10kSrc = new HostileTarget_1_3();
      for ($i = 0; $i < 10_000; $i++) {
         $Map10kSrc->entries["k{$i}"] = $i;
      }
      $map10kWire = Protobuf::encode($Map10kSrc);
      $t0 = hrtime(true);
      $Map10kDec = Protobuf::decode($map10kWire, HostileTarget_1_3::class, maxElements: 40_000);
      $map10kMs = (hrtime(true) - $t0) / 1e6;

      // Linear decode pins for 10k repeated empty Children and 10k separate 1-element packed tags (bools/f32s/f64s)
      $t0 = hrtime(true);
      $RepChild10k = Protobuf::decode(str_repeat("\x5a\x00", 10_000), HostileTarget_1_3::class, maxElements: 15_000);
      $PackBool10k = Protobuf::decode(str_repeat("\x2a\x01\x01", 10_000), HostileTarget_1_3::class, maxElements: 15_000);
      $PackF3210k = Protobuf::decode(str_repeat("\x32\x04\x01\x00\x00\x00", 10_000), HostileTarget_1_3::class, maxElements: 15_000);
      $PackF6410k = Protobuf::decode(str_repeat("\x3a\x08\x01\x00\x00\x00\x00\x00\x00\x00", 10_000), HostileTarget_1_3::class, maxElements: 15_000);
      $multiTagMs = (hrtime(true) - $t0) / 1e6;

      // Oversized 1 MiB invalid-UTF8 string fails fast with SizeExceeded (NOT InvalidUTF8) before scanning
      $BigStr = new HostileTarget_1_3();
      $BigStr->text = str_repeat("\xFF", 1_048_576);
      $t0 = hrtime(true);
      $bigStrFast = false;
      try {
         Protobuf::encode($BigStr, maxSize: 1024);
      }
      catch (Failure $Error) {
         $bigStrFast = $Error->Kind === Kinds::SizeExceeded;
      }
      $bigStrMs = (hrtime(true) - $t0) / 1e6;

      // 50,000-entry map fails fast with SizeExceeded BEFORE sorting
      $HugeMap = new HostileTarget_1_3();
      for ($i = 0; $i < 50_000; $i++) {
         $HugeMap->entries["e{$i}"] = $i;
      }
      $t0 = hrtime(true);
      $hugeMapFast = false;
      try {
         Protobuf::encode($HugeMap, maxSize: 1024);
      }
      catch (Failure $Error) {
         $hugeMapFast = $Error->Kind === Kinds::SizeExceeded;
      }
      $hugeMapMs = (hrtime(true) - $t0) / 1e6;

      // Batched UTF-8 preserves earlier InvalidUTF8 over later Truncated/SizeExceeded/ElementsExceeded
      $utf8BatchDecodePrec = false;
      try {
         // Item 1: invalid UTF-8 "\xFF"; Item 2: truncated string claiming 5 bytes
         Protobuf::decode("\x52\x01\xFF\x52\x05ab", HostileTarget_1_3::class);
      }
      catch (Failure $Error) {
         $utf8BatchDecodePrec = $Error->Kind === Kinds::InvalidUTF8;
      }

      $utf8BatchEncodePrec = false;
      $BadBatchStr = new HostileTarget_1_3();
      $BadBatchStr->strings = ["\xFF", str_repeat('a', 64)];
      try {
         Protobuf::encode($BadBatchStr, maxSize: 32);
      }
      catch (Failure $Error) {
         $utf8BatchEncodePrec = $Error->Kind === Kinds::InvalidUTF8;
      }

      $utf8MapBatchPrec = false;
      try {
         // Entry 1: invalid UTF-8 key "\xFF" => 1 (3 elements); Entry 2 pushes elements > 3
         Protobuf::decode("\x4a\x05\x0a\x01\xFF\x10\x01\x4a\x05\x0a\x01a\x10\x02", HostileTarget_1_3::class, maxElements: 3);
      }
      catch (Failure $Error) {
         $utf8MapBatchPrec = $Error->Kind === Kinds::InvalidUTF8;
      }

      // Non-canonical map entry with extra unknown field does not double-count $elements on fallback
      // Entry: outer tag (1) + key(1)="a" (2) + val(2)=1 (3) + unknown(99)=1 (4) -> exact 4 elements!
      $mapFallbackExact = Protobuf::decode(
         (string) hex2bin('4a080a01611001980601'),
         HostileTarget_1_3::class,
         maxElements: 4
      )->entries === ['a' => 1];

      yield assert(
         assertion: count($Unpacked20k->strings) === 20_000
            && count($Map10kDec->entries) === 10_000
            && ($unpacked20kMs + $map10kMs) < 1500.0
            && count($RepChild10k->Children) === 10_000
            && count($PackBool10k->bools) === 10_000
            && count($PackF3210k->f32s) === 10_000
            && count($PackF6410k->f64s) === 10_000
            && $multiTagMs < 1500.0
            && $bigStrFast === true && $bigStrMs < 20.0
            && $hugeMapFast === true && $hugeMapMs < 20.0
            && $utf8BatchDecodePrec === true
            && $utf8BatchEncodePrec === true
            && $utf8MapBatchPrec === true
            && $mapFallbackExact === true,
         description: 'Unpacked/map/multi-pack decode scales O(N), oversized string/map encode fail O(1), and UTF-8 batching preserves exact error precedence'
      );

      // # Schema & attribute validation rejects all malformed definitions with InvalidSchema (R1-T6, R1-02, R1-03, R1-04)
      $badAttrsOk = true;
      $attrChecks = [
         static fn () => new Field(1, Types::Int32, repeated: true, optional: true),
         static fn () => new Field(19_999, Types::Int32),
         static fn () => new Map(19_999, Types::String, Types::Int32),
         static fn () => new Map(0, Types::String, Types::Int32),
         static fn () => new Map(536_870_912, Types::String, Types::Int32),
         static fn () => new OneOf(''),
      ];
      foreach ($attrChecks as $check) {
         try {
            $check();
            $badAttrsOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::InvalidSchema) {
               $badAttrsOk = false;
               break;
            }
         }
      }

      $badSchemas = [
         'Bootgly\\ABI\\Data\\Protobuf\\Tests\\NoSuchClass_1_3',
         stdClass::class,
         AbstractBad_1_3::class,
         BadCtor_1_3::class,
         BadPrivateCtor_1_3::class,
         BadNestedCtorField_1_3::class,
         BadNestedCtorMap_1_3::class,
         BadNestedPrivateCtor_1_3::class,
         BadDuplicate_1_3::class,
         BadReserved_1_3::class,
         BadZeroField_1_3::class,
         BadMaxField_1_3::class,
         BadBothFieldMap_1_3::class,
         BadOneOfAlone_1_3::class,
         BadOneOfNonNull_1_3::class,
         BadOptionalNonNull_1_3::class,
         BadNoDefault_1_3::class,
         BadPrivate_1_3::class,
         BadReadonly_1_3::class,
         BadMapKey_1_3::class,
         BadStringEnum_1_3::class,
         BadPureEnum_1_3::class,
         BadHugeEnum_1_3::class,
         BadMessageClass_1_3::class,
         BadUint64Type_1_3::class,
         BadFixed64Type_1_3::class,
         BadOptUint64Type_1_3::class,
         BadBoundEnumType_1_3::class,
         BadInt32Type_1_3::class,
         BadDoubleType_1_3::class,
         BadBoolType_1_3::class,
         BadStringType_1_3::class,
         BadUnboundEnumType_1_3::class,
         BadDefaultInt_1_3::class,
         BadDefaultNegZero_1_3::class,
         BadDefaultNull_1_3::class,
         BadDefaultString_1_3::class,
         BadDefaultBool_1_3::class,
         BadDefaultEnum_1_3::class,
         BadDefaultUint64_1_3::class,
         BadScalarClass_1_3::class,
         BadRepeatedNonArray_1_3::class,
         BadMapNonEmptyDefault_1_3::class,
         BadUint64StringOnly_1_3::class,
         BadMessagePropType_1_3::class,
         BadOptNonNullDefault_1_3::class,
         BadDnf_1_3::class,
      ];
      $schemaOk = true;
      foreach ($badSchemas as $badClass) {
         try {
            Schema::compile($badClass);
            $schemaOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::InvalidSchema) {
               $schemaOk = false;
               break;
            }
         }
      }

      // Valid DNF intersection (IfaceA&IfaceB)|null and public object bound enum compile & round-trip (R2-L1-01)
      $DnfSrc = new ValidDnfAndObjectEnum_1_3();
      $DualSub = new DualSub_1_3();
      $DualSub->id = 42;
      $DnfSrc->Sub = $DualSub;
      $DnfSrc->E = GoodEnum_1_3::Active;
      $DnfOut = Protobuf::decode(Protobuf::encode($DnfSrc), ValidDnfAndObjectEnum_1_3::class);
      $dnfOk = $DnfOut->Sub instanceof DualSub_1_3
         && $DnfOut->Sub->id === 42
         && $DnfOut->E === GoodEnum_1_3::Active;

      // Wire::map() & Wire::populate() compile omitted submessage schema before instantiation (R1-04, R3-T2)
      $omittedMapSchemaRejected = false;
      try {
         Protobuf::decode((string) hex2bin('0a020801'), MapToBadInner_1_3::class);
      }
      catch (Failure $Error) {
         $omittedMapSchemaRejected = $Error->Kind === Kinds::InvalidSchema;
      }

      $omittedMapHighRejected = false;
      try {
         Protobuf::decode((string) hex2bin('8201020801'), MapToBadInnerHigh_1_3::class);
      }
      catch (Failure $Error) {
         $omittedMapHighRejected = $Error->Kind === Kinds::InvalidSchema;
      }

      // R3-01: map<string, int64|string|Sub> (#1..#15 populate() & #16+ map()) prioritize key=1 InvalidUTF8 over value=2 errors
      $r301Cases = [
         ['0a050a01ff1080', 100],
         ['8201050a01ff1080', 100],
         ['0a0e0a01ff1080808080808080808002', 100],
         ['82010e0a01ff1080808080808080808002', 100],
         ['0a050a01ff1001', 2],
         ['8201050a01ff1001', 2],
         ['12060a01ff120561', 100],
         ['8a01060a01ff120561', 100],
         ['1a070a01ff12050801', 100],
         ['9201070a01ff12050801', 100],
      ];
      $r301Ok = true;
      foreach ($r301Cases as [$hex, $limit]) {
         try {
            Protobuf::decode((string) hex2bin($hex), MapPrecedence_1_3::class, maxElements: $limit);
            $r301Ok = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::InvalidUTF8) {
               $r301Ok = false;
               break;
            }
         }
      }

      // R3-02: flatten() tight maxSize after String/Bytes throws SizeExceeded BEFORE later field overflow
      $TightStr = new SimpleTight_1_3();
      $TightStr->text = str_repeat('a', 68);
      $r302ExactStrOk = strlen(Protobuf::encode($TightStr, maxSize: 70)) === 70;
      try {
         Protobuf::encode($TightStr, maxSize: 69);
         $r302ExactStrOk = false;
      }
      catch (Failure $Error) {
         if ($Error->Kind !== Kinds::SizeExceeded) {
            $r302ExactStrOk = false;
         }
      }
      $TightStr->a = 1;
      $TightStr->b = 2_147_483_648;
      $r302StrOk = $r302ExactStrOk;
      try {
         Protobuf::encode($TightStr, maxSize: 70);
         $r302StrOk = false;
      }
      catch (Failure $Error) {
         if ($Error->Kind !== Kinds::SizeExceeded) {
            $r302StrOk = false;
         }
      }

      $TightBytes = new SimpleTight_1_3();
      $TightBytes->blob = str_repeat("\x00", 68);
      $TightBytes->c = 1;
      $r302BytesOk = strlen(Protobuf::encode($TightBytes, maxSize: 72)) === 72;
      $TightBytes->d = 2_147_483_648;
      try {
         Protobuf::encode($TightBytes, maxSize: 70);
         $r302BytesOk = false;
      }
      catch (Failure $Error) {
         if ($Error->Kind !== Kinds::SizeExceeded) {
            $r302BytesOk = false;
         }
      }

      // R3-03: map<string, SubMessage> (#3 populate() & #18 parse()) both reject malformed entries at maxDepth: 1 with DepthExceeded
      $r303Ok = true;
      foreach (['1a020001', '9201020001'] as $hex) {
         try {
            Protobuf::decode((string) hex2bin($hex), MapPrecedence_1_3::class, maxDepth: 1);
            $r303Ok = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::DepthExceeded) {
               $r303Ok = false;
               break;
            }
         }
      }

      // R3-T1: simple schema flatten() & skim() hostile + 2B varint + mid-message fallback coverage
      $SimpleHostile = new SimpleTight_1_3();
      $SimpleHostile->text = "ok\xFF";
      $flatUtf8Ok = false;
      try {
         Protobuf::encode($SimpleHostile);
      }
      catch (Failure $Error) {
         $flatUtf8Ok = $Error->Kind === Kinds::InvalidUTF8;
      }

      $FlatBadInt = new SimpleUntyped_1_3();
      $FlatBadInt->n = 'bad';
      $FlatBadStr = new SimpleUntyped_1_3();
      $FlatBadStr->s = 123;
      $flatBadTypeOk = true;
      foreach ([$FlatBadInt, $FlatBadStr] as $BadMsg) {
         try {
            Protobuf::encode($BadMsg);
            $flatBadTypeOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::InvalidValue) {
               $flatBadTypeOk = false;
               break;
            }
         }
      }

      $skimCases = [
         ['1080', Kinds::Truncated, 100],
         ['0a056162', Kinds::Truncated, 100],
         ['22056162', Kinds::Truncated, 100],
         ['1080808080808080808002', Kinds::OverlongVarint, 100],
         ['0a01ff', Kinds::InvalidUTF8, 100],
         ['10011802', Kinds::ElementsExceeded, 1],
      ];
      $skimHostileOk = true;
      foreach ($skimCases as [$hex, $expectedKind, $limit]) {
         try {
            Protobuf::decode((string) hex2bin($hex), SimpleTight_1_3::class, maxElements: $limit);
            $skimHostileOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== $expectedKind) {
               $skimHostileOk = false;
               break;
            }
         }
      }

      // skim() 2-byte varint boundaries (128, 16383, non-minimal 2-byte zero \x80\x00)
      $Skim2B = Protobuf::decode((string) hex2bin('10800118ff7f288000'), SimpleTight_1_3::class);
      // skim() -> parse() mid-message fallback with exact maxElements accounting (field #2 + unknown #99 + field #3 = 3)
      $fallbackWire = (string) hex2bin('10019806011805');
      $SkimFallback = Protobuf::decode($fallbackWire, SimpleTight_1_3::class, maxElements: 3);
      $skimFallbackLimitOk = false;
      try {
         Protobuf::decode($fallbackWire, SimpleTight_1_3::class, maxElements: 2);
      }
      catch (Failure $Error) {
         $skimFallbackLimitOk = $Error->Kind === Kinds::ElementsExceeded;
      }

      // Unbound enum error message has no double space (INFO polish)
      $BadRawEnum = new UntypedEnum_1_3();
      $BadRawEnum->raw = 'nope';
      $enumMsgClean = false;
      try {
         Protobuf::encode($BadRawEnum);
      }
      catch (Failure $Error) {
         $enumMsgClean = $Error->Kind === Kinds::InvalidValue
            && str_contains($Error->getMessage(), 'expects int for enum.')
            && str_contains($Error->getMessage(), '  ') === false;
      }

      yield assert(
         assertion: $badAttrsOk === true
            && $schemaOk === true
            && $dnfOk === true
            && $omittedMapSchemaRejected === true
            && $omittedMapHighRejected === true
            && $r301Ok === true
            && $r302StrOk === true
            && $r302BytesOk === true
            && $r303Ok === true
            && $flatUtf8Ok === true
            && $flatBadTypeOk === true
            && $skimHostileOk === true
            && $Skim2B->a === 128 && $Skim2B->b === 16_383 && $Skim2B->c === 0
            && $SkimFallback->a === 1 && $SkimFallback->b === 5 && count($SkimFallback->Unknowns) === 1
            && $skimFallbackLimitOk === true
            && $enumMsgClean === true,
         description: 'All schema guards, R3-01..03 precedence/depth parity, flatten()/skim() hostile+fallback paths and omitted map submessage compilation pass'
      );

      // # Deterministic fuzz loop using Random\Randomizer (1,000 random wire payloads -> zero warnings or non-Failure errors) (R1-T8)
      $Randomizer = new Randomizer(new Mt19937(170_005));
      $fuzzOk = true;
      for ($i = 0; $i < 1_000; $i++) {
         $len = $Randomizer->getInt(0, 64);
         $payload = $len === 0 ? '' : $Randomizer->getBytes($len);
         try {
            $Decoded = Protobuf::decode($payload, HostileTarget_1_3::class, maxSize: 1024, maxDepth: 16, maxElements: 256);
            // Any decoded payload MUST also re-encode cleanly without throwing
            Protobuf::encode($Decoded, maxSize: 4096, maxDepth: 16);
         }
         catch (Failure) {
            // Expected on malformed random wire bytes
         }
         catch (Throwable) {
            $fuzzOk = false;
            break;
         }
      }
      yield assert(
         assertion: $fuzzOk === true,
         description: '1,000 deterministic Randomizer fuzz payloads produce zero warnings or non-Failure throwables'
      );
   }
);
