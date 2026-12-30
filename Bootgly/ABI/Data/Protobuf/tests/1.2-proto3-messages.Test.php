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


use const INF;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function array_keys;
use function assert;
use function bin2hex;
use function chr;
use function count;
use function fdiv;
use function hex2bin;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;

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


enum Status_1_2: int
{
   case Unknown = 0;
   case Active = 1;
   case Archived = 2;
}

final class Sub_1_2 extends Message
{
   #[Field(1, Types::Int32)]
   public int $id = 0;

   #[Field(2, Types::String)]
   public string $label = '';

   /** @var array<int,string> */
   #[Field(3, Types::String, repeated: true)]
   public array $tags = [];
}

final class TreeNode_1_2 extends Message
{
   #[Field(1, Types::String)]
   public string $name = '';

   #[Field(2, Types::Message, class: self::class)]
   public null|self $Next = null;
}

final class StrictEnum_1_2 extends Message
{
   #[Field(1, Types::Enum, class: Status_1_2::class)]
   public Status_1_2 $Status = Status_1_2::Unknown;
}

final class PackedFixed_1_2 extends Message
{
   /** @var array<int,int> */
   #[Field(1, Types::Fixed32, repeated: true)]
   public array $f32s = [];

   /** @var array<int,float> */
   #[Field(2, Types::Float, repeated: true)]
   public array $floats = [];

   /** @var array<int,int|string> */
   #[Field(3, Types::Fixed64, repeated: true)]
   public array $f64s = [];

   /** @var array<int,float> */
   #[Field(4, Types::Double, repeated: true)]
   public array $doubles = [];
}

final class OutOfOrder_1_2 extends Message
{
   #[Field(10, Types::Int32)]
   public int $tenth = 0;

   #[Field(2, Types::Int32)]
   public int $second = 0;

   /** @var array<int|string,string> */
   #[Map(5, Types::Fixed64, Types::String)]
   public array $f64Map = [];

   /** @var array<int,string> */
   #[Map(6, Types::Int64, Types::String)]
   public array $i64Map = [];
}

final class MaxField_1_2 extends Message
{
   #[Field(536_870_911, Types::Int32)]
   public int $maxField = 0;
}

abstract class BaseSub_1_2 extends Message {}

final class ConcreteSub_1_2 extends BaseSub_1_2
{
   #[Field(1, Types::String)]
   public string $val = '';
}

final class SupertypeHolder_1_2 extends Message
{
   #[Field(1, Types::Message, class: ConcreteSub_1_2::class)]
   public null|BaseSub_1_2 $Sub = null;
}

final class FastRun_1_2 extends Message
{
   /** @var array<int|string,string> */
   #[Map(1, Types::String, Types::String)]
   public array $strMap = [];

   /** @var array<int|string,Sub_1_2> */
   #[Map(2, Types::String, Types::Message, class: Sub_1_2::class)]
   public array $SubMap = [];

   /** @var array<int,string> */
   #[Field(3, Types::Bytes, repeated: true)]
   public array $blobs = [];
}

final class PackedAll_1_2 extends Message
{
   /** @var array<int,int> */
   #[Field(1, Types::Int32, repeated: true)]
   public array $i32 = [];

   /** @var array<int,int> */
   #[Field(2, Types::Int64, repeated: true)]
   public array $i64 = [];

   /** @var array<int,int> */
   #[Field(3, Types::Uint32, repeated: true)]
   public array $u32 = [];

   /** @var array<int,int|string> */
   #[Field(4, Types::Uint64, repeated: true)]
   public array $u64 = [];

   /** @var array<int,int> */
   #[Field(5, Types::Sint32, repeated: true)]
   public array $s32 = [];

   /** @var array<int,int> */
   #[Field(6, Types::Sint64, repeated: true)]
   public array $s64 = [];

   /** @var array<int,bool> */
   #[Field(7, Types::Bool, repeated: true)]
   public array $bools = [];

   /** @var array<int,int|Status_1_2> */
   #[Field(8, Types::Enum, repeated: true, class: Status_1_2::class)]
   public array $enums = [];

   /** @var array<int,int> */
   #[Field(9, Types::Fixed32, repeated: true)]
   public array $f32 = [];

   /** @var array<int,int> */
   #[Field(10, Types::Sfixed32, repeated: true)]
   public array $sf32 = [];

   /** @var array<int|string,float> */
   #[Field(11, Types::Float, repeated: true)]
   public array $floats = [];

   /** @var array<int,int|string> */
   #[Field(12, Types::Fixed64, repeated: true)]
   public array $f64 = [];

   /** @var array<int,int> */
   #[Field(13, Types::Sfixed64, repeated: true)]
   public array $sf64 = [];

   /** @var array<int|string,float> */
   #[Field(14, Types::Double, repeated: true)]
   public array $doubles = [];
}

final class FullMessage_1_2 extends Message
{
   #[Field(1, Types::Int32)]
   public int $implicitInt = 0;

   #[Field(2, Types::Int32, optional: true)]
   public null|int $optInt = null;

   #[Field(3, Types::Bool, optional: true)]
   public null|bool $optBool = null;

   #[Field(4, Types::String, optional: true)]
   public null|string $optString = null;

   #[Field(5, Types::Enum, class: Status_1_2::class)]
   public int|Status_1_2 $Status = Status_1_2::Unknown;

   #[Field(6, Types::Enum)]
   public int $rawEnum = 0;

   /** @var array<int,int> */
   #[Field(7, Types::Int32, repeated: true)]
   public array $packedInts = [];

   /** @var array<int,int> */
   #[Field(8, Types::Sint32, repeated: true, packed: false)]
   public array $unpackedSints = [];

   /** @var array<int,int|Status_1_2> */
   #[Field(9, Types::Enum, repeated: true, class: Status_1_2::class)]
   public array $statuses = [];

   /** @var array<int,Sub_1_2> */
   #[Field(10, Types::Message, repeated: true, class: Sub_1_2::class)]
   public array $Subs = [];

   /** @var array<int|string,int> */
   #[Map(11, Types::String, Types::Int64)]
   public array $strMap = [];

   /** @var array<int,Sub_1_2> */
   #[Map(12, Types::Int32, Types::Message, class: Sub_1_2::class)]
   public array $SubMap = [];

   /** @var array<int|string,string> */
   #[Map(13, Types::Uint64, Types::String)]
   public array $u64Map = [];

   /** @var array<int,string> */
   #[Map(14, Types::Bool, Types::Bytes)]
   public array $boolMap = [];

   #[Field(15, Types::Message, class: Sub_1_2::class)]
   public null|Sub_1_2 $Child = null;

   #[Field(16, Types::String)]
   #[OneOf('choice')]
   public null|string $choiceText = null;

   #[Field(17, Types::Int32)]
   #[OneOf('choice')]
   public null|int $choiceCode = null;

   #[Field(18, Types::Message, class: Sub_1_2::class)]
   #[OneOf('choice')]
   public null|Sub_1_2 $ChoiceSub = null;

   #[Field(19, Types::String)]
   #[OneOf('alt')]
   public null|string $altText = null;

   #[Field(20, Types::Int32)]
   #[OneOf('alt')]
   public null|int $altNum = null;
}


return new Test(
   description: 'Proto3 messages: defaults omission, optional, packed/unpacked repeated, maps, oneof, submessage merging, open enums and unknown fields',
   test: function () {
      // # Default omission vs explicit optional zero values
      $Empty = new FullMessage_1_2();
      yield assert(
         assertion: Protobuf::encode($Empty) === '',
         description: 'All-default message serializes to empty 0-byte payload'
      );

      $Opt = new FullMessage_1_2();
      $Opt->optInt = 0;
      $Opt->optBool = false;
      $Opt->optString = '';
      $OptOut = Protobuf::decode(Protobuf::encode($Opt), FullMessage_1_2::class);
      yield assert(
         assertion: $OptOut->optInt === 0
            && $OptOut->optBool === false
            && $OptOut->optString === ''
            && $OptOut->implicitInt === 0,
         description: 'Explicit optional fields serialize and decode zero defaults distinctly from null'
      );

      // # Repeated: packed encode, unpacked encode, mixed packed + unpacked + empty-packed decode, empty submessages
      $Rep = new FullMessage_1_2();
      $Rep->packedInts = [0, 1, -1, 42];
      $Rep->unpackedSints = [0, -1, 1];
      $Rep->statuses = [Status_1_2::Unknown, Status_1_2::Active, 77];
      $FirstSub = new Sub_1_2();
      $SecondSub = new Sub_1_2();
      $SecondSub->id = 9;
      $SecondSub->label = 'ok';
      $Rep->Subs = [$FirstSub, $SecondSub];
      $repBytes = Protobuf::encode($Rep);
      $RepOut = Protobuf::decode($repBytes, FullMessage_1_2::class);

      // Mixed wire: unpacked(10) + empty packed() + packed(20, -30) + unpacked(40) for field #7
      $mixedWire = (string) hex2bin('380a3a003a0b14e2ffffffffffffffff013828');
      $MixedOut = Protobuf::decode($mixedWire, FullMessage_1_2::class);

      // Packed fixed32/float/fixed64/double happy path + mixed packed/unpacked decode (R1-T2)
      $PackedFixed = new PackedFixed_1_2();
      $PackedFixed->f32s = [0, 1, 0xDEADBEEF];
      $PackedFixed->floats = [0.0, -0.0, 1.5];
      $PackedFixed->f64s = [0, PHP_INT_MAX, '9223372036854775808', '18446744073709551615'];
      $PackedFixed->doubles = [0.0, -0.0, 3.141592653589793];
      $pfBytes = Protobuf::encode($PackedFixed);
      $PfOut = Protobuf::decode($pfBytes, PackedFixed_1_2::class);

      // Mixed unpacked+packed fixed32 (#1: wire 5 tag 0x0d + packed wire 2 tag 0x0a)
      // and fixed64 (#3: wire 1 tag 0x19 + packed wire 2 tag 0x1a)
      $mixedFixedWire = (string) hex2bin(
         '0d01000000'
         . '0a0802000000efbeadde'
         . '0d03000000'
         . '190000000000000080'
         . '1a100100000000000000ffffffffffffffff'
         . '190200000000000000'
      );
      $MixedFixedOut = Protobuf::decode($mixedFixedWire, PackedFixed_1_2::class);

      yield assert(
         assertion: $RepOut->packedInts === [0, 1, -1, 42]
            && $RepOut->unpackedSints === [0, -1, 1]
            && $RepOut->statuses === [Status_1_2::Unknown, Status_1_2::Active, 77]
            && count($RepOut->Subs) === 2
            && $RepOut->Subs[0]->id === 0
            && $RepOut->Subs[0]->label === ''
            && $RepOut->Subs[1]->id === 9
            && $RepOut->Subs[1]->label === 'ok'
            && $MixedOut->packedInts === [10, 20, -30, 40]
            && $PfOut->f32s === [0, 1, 0xDEADBEEF]
            && $PfOut->floats[0] === 0.0 && fdiv(1.0, $PfOut->floats[0]) === INF
            && $PfOut->floats[1] === 0.0 && fdiv(1.0, $PfOut->floats[1]) === -INF
            && $PfOut->floats[2] === 1.5
            && $PfOut->f64s === [0, PHP_INT_MAX, '9223372036854775808', '18446744073709551615']
            && $PfOut->doubles[0] === 0.0 && fdiv(1.0, $PfOut->doubles[0]) === INF
            && $PfOut->doubles[1] === 0.0 && fdiv(1.0, $PfOut->doubles[1]) === -INF
            && $PfOut->doubles[2] === 3.141592653589793
            && Protobuf::encode($PfOut) === $pfBytes
            && $MixedFixedOut->f32s === [1, 2, 0xDEADBEEF, 3]
            && $MixedFixedOut->f64s === ['9223372036854775808', 1, '18446744073709551615', 2],
         description: 'Repeated fields support packed/unpacked/mixed decoding across varint, fixed32/float, fixed64/double, enums and submessages'
      );

      // # Maps: string/int32/uint64/fixed64/bool keys, numeric string key order, deterministic ordering, missing/dup/merge/skip
      $Maps = new FullMessage_1_2();
      $Maps->strMap = ['zeta' => PHP_INT_MAX, '2' => 2, '' => 0, '42' => -9, '10' => 10];
      $SubA = new Sub_1_2();
      $SubA->id = 1;
      $SubA->label = 'a';
      $Maps->SubMap = [10 => new Sub_1_2(), -10 => new Sub_1_2(), 2 => $SubA, -2 => new Sub_1_2(), 0 => new Sub_1_2()];
      $Maps->u64Map = [
         '18446744073709551615' => 'max',
         '18446744073709551614' => 'max_minus_1',
         '9223372036854775808' => 'mid',
         PHP_INT_MAX => 'signed',
         PHP_INT_MAX - 1 => 'signed_minus_1',
         0 => 'zero',
      ];
      $Maps->boolMap = [1 => "\x00\xFF", 0 => ''];

      $mapBytes = Protobuf::encode($Maps);
      $MapsOut = Protobuf::decode($mapBytes, FullMessage_1_2::class);

      // Out-of-order declaration (#10 before #2) emits #2 before #10, and Fixed64/Int64 maps sort exact 64-bit keys (R1-T3, R2-L1-05)
      $Order = new OutOfOrder_1_2();
      $Order->tenth = 10;
      $Order->second = 2;
      $Order->f64Map = [
         '18446744073709551615' => 'max',
         '18446744073709551614' => 'prev',
         PHP_INT_MAX => 'i64max',
         PHP_INT_MAX - 1 => 'i64prev',
         '9223372036854775808' => 'pow63',
         0 => 'zero',
      ];
      $Order->i64Map = [
         PHP_INT_MAX => 'max',
         PHP_INT_MAX - 1 => 'max_1',
         PHP_INT_MIN + 1 => 'min_1',
         PHP_INT_MIN => 'min',
         0 => 'zero',
      ];
      $orderBytes = Protobuf::encode($Order);
      $OrderOut = Protobuf::decode($orderBytes, OutOfOrder_1_2::class);

      // Raw map edge cases on field #11 (tag 0x5a) and #12 (tag 0x62) (R1-T7):
      // - empty entry for #11 -> ['' => 0]
      // - reversed value(2)=7 then key(1)="k" + skipped unknowns of wire types 0, 1, 2, 5 -> ['k' => 7]
      // - duplicate key "k" with value 9 -> ['k' => 9] (last wins)
      // - #12 entry with key(1)=3 and missing value(2) -> empty Sub_1_2
      // - #12 duplicate key(1)=5: first {id:1, label:"first"}, second {label:"second"} -> replaces (id===0, label==="second")
      // - #12 single entry key(1)=6 with TWO value(2) fields ({id:7} + {label:"merged"}) -> merges inside entry!
      $rawMapWire = (string) hex2bin(
         '5a00'
         . '5a1d10070a016b' . '980601' . 'a1060102030405060708' . 'aa06026162' . 'b50601020304'
         . '5a050a016b1009'
         . '62020803'
         . '620d08051209080112056669727374'
         . '620c0805120812067365636f6e64'
         . '6210080612020807120812066d6572676564'
      );
      $RawMapOut = Protobuf::decode($rawMapWire, FullMessage_1_2::class);

      // Invalid bool map key (2) and non-int key on int32 map throw InvalidValue
      $BadBoolMap = new FullMessage_1_2();
      $BadBoolMap->boolMap = [2 => 'x'];
      $badBoolRejected = false;
      try {
         Protobuf::encode($BadBoolMap);
      }
      catch (Failure $Error) {
         $badBoolRejected = $Error->Kind === Kinds::InvalidValue;
      }

      $BadIntMap = new FullMessage_1_2();
      /** @phpstan-ignore assign.propertyType */
      $BadIntMap->SubMap = ['abc' => new Sub_1_2()];
      $badIntKeyRejected = false;
      try {
         Protobuf::encode($BadIntMap);
      }
      catch (Failure $Error) {
         $badIntKeyRejected = $Error->Kind === Kinds::InvalidValue;
      }

      yield assert(
         assertion: array_keys($MapsOut->strMap) === ['', 10, 2, 42, 'zeta']
            && $MapsOut->strMap === ['' => 0, 10 => 10, 2 => 2, 42 => -9, 'zeta' => PHP_INT_MAX]
            && array_keys($MapsOut->SubMap) === [-10, -2, 0, 2, 10]
            && $MapsOut->SubMap[2]->label === 'a'
            && $MapsOut->SubMap[0]->id === 0
            && array_keys($MapsOut->u64Map) === [0, PHP_INT_MAX - 1, PHP_INT_MAX, '9223372036854775808', '18446744073709551614', '18446744073709551615']
            && $MapsOut->boolMap === [0 => '', 1 => "\x00\xFF"]
            && Protobuf::encode($MapsOut) === $mapBytes
            && str_starts_with(bin2hex($orderBytes), '1002')
            && str_ends_with(bin2hex($orderBytes), '500a')
            && array_keys($OrderOut->f64Map) === [0, PHP_INT_MAX - 1, PHP_INT_MAX, '9223372036854775808', '18446744073709551614', '18446744073709551615']
            && array_keys($OrderOut->i64Map) === [PHP_INT_MIN, PHP_INT_MIN + 1, 0, PHP_INT_MAX - 1, PHP_INT_MAX]
            && $RawMapOut->strMap === ['' => 0, 'k' => 9]
            && isset($RawMapOut->SubMap[3]) && $RawMapOut->SubMap[3]->id === 0
            && isset($RawMapOut->SubMap[5]) && $RawMapOut->SubMap[5]->id === 0 && $RawMapOut->SubMap[5]->label === 'second'
            && isset($RawMapOut->SubMap[6]) && $RawMapOut->SubMap[6]->id === 7 && $RawMapOut->SubMap[6]->label === 'merged'
            && $badBoolRejected === true
            && $badIntKeyRejected === true,
         description: 'Maps sort deterministically across string/int32/uint64/fixed64/bool, skip wire 0/1/2/5, replace duplicates and merge intra-entry submessages'
      );

      // # OneOf: active zero values, conflict rejection, wire last-wins, same-member merge & independent simultaneous groups
      $OneofZero = new FullMessage_1_2();
      $OneofZero->choiceText = '';
      $OneofZero->altNum = 0;
      $OneofZeroOut = Protobuf::decode(Protobuf::encode($OneofZero), FullMessage_1_2::class);

      // Switching group 'alt' does not affect group 'choice'
      $altSwitchWire = Protobuf::encode($OneofZero) . (string) hex2bin('9a0103616c74');
      $AltSwitched = Protobuf::decode($altSwitchWire, FullMessage_1_2::class);

      $OneofSub = new FullMessage_1_2();
      $OneofSub->ChoiceSub = new Sub_1_2();
      $OneofSubOut = Protobuf::decode(Protobuf::encode($OneofSub), FullMessage_1_2::class);

      $OneofConflict = new FullMessage_1_2();
      $OneofConflict->choiceText = 'a';
      $OneofConflict->choiceCode = 0;
      $conflictRejected = false;
      try {
         Protobuf::encode($OneofConflict);
      }
      catch (Failure $Error) {
         $conflictRejected = $Error->Kind === Kinds::InvalidValue;
      }

      // Wire: choiceText("x") -> ChoiceSub({id:5}) -> ChoiceSub({label:"merged"}) -> merges into ChoiceSub;
      // then choiceCode(0) clears ChoiceSub back to null!
      $oneofMergeWire = (string) hex2bin('82010178920102080592010812066d6572676564');
      $OneofMerged = Protobuf::decode($oneofMergeWire, FullMessage_1_2::class);
      $OneofCleared = Protobuf::decode($oneofMergeWire . (string) hex2bin('880100'), FullMessage_1_2::class);

      yield assert(
         assertion: $OneofZeroOut->choiceText === ''
            && $OneofZeroOut->choiceCode === null
            && $OneofZeroOut->ChoiceSub === null
            && $OneofZeroOut->altNum === 0
            && $OneofZeroOut->altText === null
            && $AltSwitched->choiceText === ''
            && $AltSwitched->altText === 'alt'
            && $AltSwitched->altNum === null
            && $OneofSubOut->ChoiceSub !== null
            && $OneofSubOut->ChoiceSub->id === 0
            && $conflictRejected === true
            && $OneofMerged->choiceText === null
            && $OneofMerged->ChoiceSub !== null
            && $OneofMerged->ChoiceSub->id === 5
            && $OneofMerged->ChoiceSub->label === 'merged'
            && $OneofCleared->ChoiceSub === null
            && $OneofCleared->choiceCode === 0,
         description: 'OneOf handles simultaneous independent groups, zero values, conflicts, same-submessage merges and member switching'
      );

      // # Submessage merging & self-referential recursive message tree
      $PartA = new Sub_1_2();
      $PartA->id = 42;
      $PartA->tags = ['one'];
      $PartB = new Sub_1_2();
      $PartB->label = 'two';
      $PartB->tags = ['two'];
      $bA = Protobuf::encode($PartA);
      $bB = Protobuf::encode($PartB);
      // Field #15 (tag 0x7a) repeated twice -> must merge!
      $mergedChildWire = "\x7a" . chr(strlen($bA)) . $bA . "\x7a" . chr(strlen($bB)) . $bB;
      $MergedChild = Protobuf::decode($mergedChildWire, FullMessage_1_2::class);

      $Root = new TreeNode_1_2();
      $Root->name = 'root';
      $Root->Next = new TreeNode_1_2();
      $Root->Next->name = 'leaf';
      $TreeOut = Protobuf::decode(Protobuf::encode($Root), TreeNode_1_2::class);

      yield assert(
         assertion: $MergedChild->Child !== null
            && $MergedChild->Child->id === 42
            && $MergedChild->Child->label === 'two'
            && $MergedChild->Child->tags === ['one', 'two']
            && $TreeOut->name === 'root'
            && $TreeOut->Next !== null
            && $TreeOut->Next->name === 'leaf'
            && $TreeOut->Next->Next === null,
         description: 'Singular submessages merge across wire occurrences and self-referential messages compile and round-trip'
      );

      // # Open vs strict enums (including negative enum varint)
      $EnumMsg = new FullMessage_1_2();
      $EnumMsg->Status = -5;
      $EnumMsg->rawEnum = -1;
      $EnumOut = Protobuf::decode(Protobuf::encode($EnumMsg), FullMessage_1_2::class);

      $strictRejected = false;
      try {
         Protobuf::decode((string) hex2bin('0863'), StrictEnum_1_2::class);
      }
      catch (Failure $Error) {
         $strictRejected = $Error->Kind === Kinds::InvalidValue;
      }

      yield assert(
         assertion: $EnumOut->Status === -5
            && $EnumOut->rawEnum === -1
            && $strictRejected === true,
         description: 'Open enums preserve unknown/negative int32 values; strict enum properties reject unknown values cleanly'
      );

      // # Unknown fields round-trip (wire types 0, 1, 2, 5 + reserved wire number 19000 + mismatched wire types on scalar/map/repeated)
      $WithUnknown = new FullMessage_1_2();
      $WithUnknown->implicitInt = 7;
      $WithUnknown->Unknowns = [
         new Unknown(500, 0, PHP_INT_MIN),
         new Unknown(501, 1, "\x01\x02\x03\x04\x05\x06\x07\x08"),
         new Unknown(502, 2, "\x00raw\xFF"),
         new Unknown(503, 5, "\xAA\xBB\xCC\xDD"),
         new Unknown(19_000, 0, 42),
         // Known field #1 (int32, wire 0) sent with wire type 2 -> preserved as unknown
         new Unknown(1, 2, 'evolved'),
         // Known repeated field #7 (int32, wire 0) sent with wire type 5 -> preserved as unknown (R1-T7)
         new Unknown(7, 5, "\x01\x02\x03\x04"),
         // Known map field #11 (wire 2) sent with wire type 0 -> preserved as unknown (R1-T7)
         new Unknown(11, 0, 99),
      ];
      $unkBytes = Protobuf::encode($WithUnknown);
      $UnkOut = Protobuf::decode($unkBytes, FullMessage_1_2::class);

      // All 6 Unknown constructor guards + non-Unknown entry in $Unknowns (R1-T6)
      $badUnknowns = [
         [0, 0, 1, Kinds::InvalidFieldNumber],
         [536_870_912, 0, 1, Kinds::InvalidFieldNumber],
         [10, 3, 1, Kinds::UnsupportedWireType],
         [10, 0, 'not-int', Kinds::WireTypeMismatch],
         [10, 1, 'short', Kinds::WireTypeMismatch],
         [10, 2, 123, Kinds::WireTypeMismatch],
         [10, 5, '123', Kinds::WireTypeMismatch],
      ];
      $unkGuardsOk = true;
      foreach ($badUnknowns as [$num, $wire, $val, $expectedKind]) {
         try {
            new Unknown($num, $wire, $val);
            $unkGuardsOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== $expectedKind) {
               $unkGuardsOk = false;
               break;
            }
         }
      }

      $BadUnkList = new FullMessage_1_2();
      /** @phpstan-ignore assign.propertyType */
      $BadUnkList->Unknowns = ['not-an-unknown'];
      $badUnkListRejected = false;
      try {
         Protobuf::encode($BadUnkList);
      }
      catch (Failure $Error) {
         $badUnkListRejected = $Error->Kind === Kinds::InvalidValue;
      }

      // Max valid field number #536_870_911 round-trip + intermediate Message supertype (R1-08) + normalized Schema cache key
      $MaxNum = new MaxField_1_2();
      $MaxNum->maxField = 123;
      $MaxNumOut = Protobuf::decode(Protobuf::encode($MaxNum), MaxField_1_2::class);

      $SuperHolder = new SupertypeHolder_1_2();
      $Concrete = new ConcreteSub_1_2();
      $Concrete->val = 'supertype-ok';
      $SuperHolder->Sub = $Concrete;
      $SuperOut = Protobuf::decode(Protobuf::encode($SuperHolder), SupertypeHolder_1_2::class);

      $cacheNormalizedOk = Schema::compile('\\' . Sub_1_2::class) === Schema::compile(Sub_1_2::class)
         && Schema::compile(strtolower(Sub_1_2::class)) === Schema::compile(Sub_1_2::class);

      yield assert(
         assertion: $UnkOut->implicitInt === 7
            && count($UnkOut->Unknowns) === 8
            && $UnkOut->Unknowns[0]->value === PHP_INT_MIN
            && $UnkOut->Unknowns[5]->number === 1 && $UnkOut->Unknowns[5]->wire === 2 && $UnkOut->Unknowns[5]->value === 'evolved'
            && $UnkOut->Unknowns[6]->number === 7 && $UnkOut->Unknowns[6]->wire === 5
            && $UnkOut->Unknowns[7]->number === 11 && $UnkOut->Unknowns[7]->wire === 0 && $UnkOut->Unknowns[7]->value === 99
            && Protobuf::encode($UnkOut) === $unkBytes
            && $unkGuardsOk === true
            && $badUnkListRejected === true
            && $MaxNumOut->maxField === 123
            && $SuperOut->Sub instanceof ConcreteSub_1_2 && $SuperOut->Sub->val === 'supertype-ok'
            && $cacheNormalizedOk === true,
         description: 'Unknown/mismatched fields, Unknown guards, max field #536870911, Message supertypes and normalized Schema cache all pass'
      );

      // # Fast-path #1..#15 RunTags (map<string,string>, map<string,Sub>, repeated Bytes) & all 14 packed scalar types (R3-T1)
      $Run = new FastRun_1_2();
      $Run->strMap = ['z' => 'last', '' => '', 'a' => 'first'];
      $RunSubA = new Sub_1_2();
      $RunSubA->id = 1;
      $RunSubA->label = 'alpha';
      $RunSubB = new Sub_1_2();
      $RunSubB->id = 2;
      $RunSubB->label = 'beta';
      $Run->SubMap = ['b' => $RunSubB, '' => new Sub_1_2(), 'a' => $RunSubA];
      $Run->blobs = ['', "\x00\xFF\x80", 'raw'];
      $runBytes = Protobuf::encode($Run);
      $RunOut = Protobuf::decode($runBytes, FastRun_1_2::class);

      $AllPacked = new PackedAll_1_2();
      $AllPacked->i32 = [0, 1, 127, 128, 16_383, 16_384, -1, -2_147_483_648, 2_147_483_647];
      $AllPacked->i64 = [0, 128, 16_383, PHP_INT_MIN, PHP_INT_MAX];
      $AllPacked->u32 = [0, 128, 16_383, 4_294_967_295];
      $AllPacked->u64 = [0, 128, 16_383, PHP_INT_MAX, '9223372036854775808', '18446744073709551615'];
      $AllPacked->s32 = [0, -1, 1, -2_147_483_648, 2_147_483_647];
      $AllPacked->s64 = [0, -1, 1, PHP_INT_MIN, PHP_INT_MAX];
      $AllPacked->bools = [false, true, false, true];
      $AllPacked->enums = [Status_1_2::Unknown, Status_1_2::Active, -1, 99];
      $AllPacked->f32 = [0, 1, 0xDEADBEEF];
      $AllPacked->sf32 = [2 => -1, 0 => 2, 5 => -2_147_483_648];
      $AllPacked->floats = ['a' => 1.5, 'b' => -2.25];
      $AllPacked->f64 = [0, PHP_INT_MAX, '9223372036854775808', '18446744073709551615'];
      $AllPacked->sf64 = [0, -1, PHP_INT_MIN, PHP_INT_MAX];
      $AllPacked->doubles = ['x' => -0.0, 'y' => 3.141592653589793];
      $packedAllBytes = Protobuf::encode($AllPacked);
      $PackedAllOut = Protobuf::decode($packedAllBytes, PackedAll_1_2::class);

      // Truncated 2-byte varint inside packed #1 -> InvalidPacked; overlong varint -> OverlongVarint
      $packedTrunc2Ok = false;
      try {
         Protobuf::decode((string) hex2bin('0a028080'), PackedAll_1_2::class);
      }
      catch (Failure $Error) {
         $packedTrunc2Ok = $Error->Kind === Kinds::InvalidPacked;
      }

      $packedOverlongOk = false;
      try {
         Protobuf::decode((string) hex2bin('0a0a80808080808080808002'), PackedAll_1_2::class);
      }
      catch (Failure $Error) {
         $packedOverlongOk = $Error->Kind === Kinds::OverlongVarint;
      }

      yield assert(
         assertion: array_keys($RunOut->strMap) === ['', 'a', 'z']
            && $RunOut->strMap === ['' => '', 'a' => 'first', 'z' => 'last']
            && array_keys($RunOut->SubMap) === ['', 'a', 'b']
            && $RunOut->SubMap['']->id === 0
            && $RunOut->SubMap['a']->label === 'alpha'
            && $RunOut->SubMap['b']->id === 2
            && $RunOut->blobs === ['', "\x00\xFF\x80", 'raw']
            && Protobuf::encode($RunOut) === $runBytes
            && $PackedAllOut->i32 === $AllPacked->i32
            && $PackedAllOut->i64 === $AllPacked->i64
            && $PackedAllOut->u32 === $AllPacked->u32
            && $PackedAllOut->u64 === $AllPacked->u64
            && $PackedAllOut->s32 === $AllPacked->s32
            && $PackedAllOut->s64 === $AllPacked->s64
            && $PackedAllOut->bools === $AllPacked->bools
            && $PackedAllOut->enums === $AllPacked->enums
            && $PackedAllOut->f32 === $AllPacked->f32
            && $PackedAllOut->sf32 === [-1, 2, -2_147_483_648]
            && $PackedAllOut->floats === [1.5, -2.25]
            && $PackedAllOut->f64 === $AllPacked->f64
            && $PackedAllOut->sf64 === $AllPacked->sf64
            && $PackedAllOut->doubles[0] === 0.0 && fdiv(1.0, $PackedAllOut->doubles[0]) === -INF
            && $PackedAllOut->doubles[1] === 3.141592653589793
            && Protobuf::encode($PackedAllOut) === $packedAllBytes
            && $packedTrunc2Ok === true
            && $packedOverlongOk === true,
         description: 'Fast #1..#15 map/bytes runs and all 14 packed scalar types (incl. non-list arrays & packed error kinds) round-trip cleanly'
      );
   }
);
