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
use function count;
use function fdiv;
use function hex2bin;
use function is_nan;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Map;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\OneOf;
use Bootgly\ACI\Tests\Suite\Test;


enum GoldenStatus_1_4: int
{
   case Unknown = 0;
   case Active = 1;
   case Archived = 2;
}

final class GoldenSub_1_4 extends Message
{
   #[Field(1, Types::Int32)]
   public int $id = 0;

   #[Field(2, Types::String)]
   public string $label = '';

   /** @var array<int,string> */
   #[Field(3, Types::String, repeated: true)]
   public array $tags = [];
}

final class GoldenCanonical_1_4 extends Message
{
   #[Field(1, Types::Double)]
   public float $fDouble = 0.0;

   #[Field(2, Types::Float)]
   public float $fFloat = 0.0;

   #[Field(3, Types::Int32)]
   public int $fInt32 = 0;

   #[Field(4, Types::Int64)]
   public int $fInt64 = 0;

   #[Field(5, Types::Uint32)]
   public int $fUint32 = 0;

   #[Field(6, Types::Uint64)]
   public int|string $fUint64 = 0;

   #[Field(7, Types::Sint32)]
   public int $fSint32 = 0;

   #[Field(8, Types::Sint64)]
   public int $fSint64 = 0;

   #[Field(9, Types::Fixed32)]
   public int $fFixed32 = 0;

   #[Field(10, Types::Fixed64)]
   public int|string $fFixed64 = 0;

   #[Field(11, Types::Sfixed32)]
   public int $fSfixed32 = 0;

   #[Field(12, Types::Sfixed64)]
   public int $fSfixed64 = 0;

   #[Field(13, Types::Bool)]
   public bool $fBool = false;

   #[Field(14, Types::String)]
   public string $fString = '';

   #[Field(15, Types::Bytes)]
   public string $fBytes = '';

   #[Field(16, Types::Enum, class: GoldenStatus_1_4::class)]
   public int|GoldenStatus_1_4 $Status = GoldenStatus_1_4::Unknown;

   #[Field(17, Types::Message, class: GoldenSub_1_4::class)]
   public null|GoldenSub_1_4 $Child = null;

   #[Field(18, Types::Int32, optional: true)]
   public null|int $optInt32 = null;

   #[Field(19, Types::Bool, optional: true)]
   public null|bool $optBool = null;

   #[Field(20, Types::String, optional: true)]
   public null|string $optString = null;

   /** @var array<int,int> */
   #[Field(21, Types::Int32, repeated: true)]
   public array $repInt32 = [];

   /** @var array<int,int> */
   #[Field(22, Types::Sint64, repeated: true, packed: false)]
   public array $repUnpacked = [];

   /** @var array<int,string> */
   #[Field(23, Types::String, repeated: true)]
   public array $repString = [];

   /** @var array<int,string> */
   #[Field(24, Types::Bytes, repeated: true)]
   public array $repBytes = [];

   /** @var array<int,GoldenSub_1_4> */
   #[Field(25, Types::Message, repeated: true, class: GoldenSub_1_4::class)]
   public array $RepSub = [];

   /** @var array<int|string,int> */
   #[Map(26, Types::String, Types::Int64)]
   public array $mapStrI64 = [];

   /** @var array<int,GoldenSub_1_4> */
   #[Map(27, Types::Int32, Types::Message, class: GoldenSub_1_4::class)]
   public array $MapI32Sub = [];

   /** @var array<int|string,string> */
   #[Map(28, Types::Uint64, Types::String)]
   public array $mapU64Str = [];

   /** @var array<int,string> */
   #[Map(29, Types::Bool, Types::Bytes)]
   public array $mapBoolBytes = [];

   #[Field(30, Types::String)]
   #[OneOf('choice')]
   public null|string $choiceText = null;

   #[Field(31, Types::Int32)]
   #[OneOf('choice')]
   public null|int $choiceCode = null;

   #[Field(32, Types::Message, class: GoldenSub_1_4::class)]
   #[OneOf('choice')]
   public null|GoldenSub_1_4 $ChoiceSub = null;
}


return new Test(
   description: 'Byte-for-byte parity against canonical golden vectors captured from official Go google.golang.org/protobuf@v1.36.12',
   test: function () {
      // Exact hex golden vectors produced by Go google.golang.org/protobuf@v1.36.12
      // using proto.MarshalOptions{Deterministic: true}
      $golden = [
         'all_scalars_and_boundaries' => '09182d4454fb210940150000c0bf18ffffffffffffffffff01208080808080808080800128ffffffff0f30ffffffffffffffffff0138ffffffff0f40ffffffffffffffffff014defbeadde5100000000000000805dd6ffffff61ffffffffffffff7f6801721b4f6cc3a120426f6f74676c7920f09f9a8020e697a5e69cace8aa9e7a0600017f80ff00800163',
         'optional_and_oneof_zeros' => '900100980100a20100f20100',
         'oneof_zero_int_and_empty_child' => '8a0100f80100',
         'oneof_empty_sub' => '820200',
         'repeated_all' => 'aa011b0001ffffffffffffffffff01ffffffff0780808080f8ffffffff01b00100b00101b00102b001ffffffffffffffffff01b001feffffffffffffffff01ba0100ba0105616c706861ba0105ceb2657461c20100c2010200ffca0100ca0110080712066e65737465641a01611a0162',
         'maps_all' => 'd201040a001000d2010f0a023432109dffffffffffffffff01d201100a047a65746110ffffffffffffffff7fda011408f6ffffffffffffffff011207080112036e6567da010408001200da010e080a120a08021203706f731a0178e20108080012047a65726fe2011308ffffffffffffffff7f12076d61785f693634e201130880808080808080808001120632706f773633e2011408ffffffffffffffffff0112076d61785f753634ea010408001200ea010908011205dead00beef',
         'special_floats_negzero_neginf' => '09000000000000008015000080ff',
         'special_floats_posinf_negzero' => '09000000000000f07f1500000080',
         'unknown_fields_roundtrip' => '187b800101a01fffffffffffffffffff01a91f0807060504030201b21f0500756e6bffbd1f44332211',
      ];

      // # Every deterministic Go golden vector decodes and re-encodes byte-for-byte identically
      $parityOk = true;
      foreach ($golden as $hex) {
         $Decoded = Protobuf::decode((string) hex2bin($hex), GoldenCanonical_1_4::class);
         if (bin2hex(Protobuf::encode($Decoded)) !== $hex) {
            $parityOk = false;
            break;
         }
      }
      yield assert(
         assertion: $parityOk === true,
         description: 'All 9 deterministic Go google.golang.org/protobuf golden vectors round-trip byte-for-byte'
      );

      // # Encode-from-scratch matches Go all_scalars_and_boundaries, maps_all (unsorted input!) & repeated_all byte-for-byte
      $Built = new GoldenCanonical_1_4();
      $Built->fDouble = 3.141592653589793;
      $Built->fFloat = -1.5;
      $Built->fInt32 = -1;
      $Built->fInt64 = PHP_INT_MIN;
      $Built->fUint32 = 4_294_967_295;
      $Built->fUint64 = '18446744073709551615';
      $Built->fSint32 = -2_147_483_648;
      $Built->fSint64 = PHP_INT_MIN;
      $Built->fFixed32 = 0xDEADBEEF;
      $Built->fFixed64 = '9223372036854775808';
      $Built->fSfixed32 = -42;
      $Built->fSfixed64 = PHP_INT_MAX;
      $Built->fBool = true;
      $Built->fString = "Olá Bootgly 🚀 日本語";
      $Built->fBytes = "\x00\x01\x7F\x80\xFF\x00";
      $Built->Status = 99;

      // Construct maps_all from scratch in deliberately unsorted key insertion order (R1-T8)
      $BuiltMaps = new GoldenCanonical_1_4();
      $BuiltMaps->mapStrI64 = ['zeta' => PHP_INT_MAX, '' => 0, '42' => -99];
      $SubNeg = new GoldenSub_1_4();
      $SubNeg->id = 1;
      $SubNeg->label = 'neg';
      $SubPos = new GoldenSub_1_4();
      $SubPos->id = 2;
      $SubPos->label = 'pos';
      $SubPos->tags = ['x'];
      $BuiltMaps->MapI32Sub = [10 => $SubPos, -10 => $SubNeg, 0 => new GoldenSub_1_4()];
      $BuiltMaps->mapU64Str = [
         '18446744073709551615' => 'max_u64',
         0 => 'zero',
         '9223372036854775808' => '2pow63',
         PHP_INT_MAX => 'max_i64',
      ];
      $BuiltMaps->mapBoolBytes = [1 => "\xDE\xAD\x00\xBE\xEF", 0 => ''];

      // Construct repeated_all from scratch (R1-T8)
      $BuiltRep = new GoldenCanonical_1_4();
      $BuiltRep->repInt32 = [0, 1, -1, 2_147_483_647, -2_147_483_648];
      $BuiltRep->repUnpacked = [0, -1, 1, PHP_INT_MIN, PHP_INT_MAX];
      $BuiltRep->repString = ['', 'alpha', 'βeta'];
      $BuiltRep->repBytes = ['', "\x00\xFF"];
      $BuiltRepSub = new GoldenSub_1_4();
      $BuiltRepSub->id = 7;
      $BuiltRepSub->label = 'nested';
      $BuiltRepSub->tags = ['a', 'b'];
      $BuiltRep->RepSub = [new GoldenSub_1_4(), $BuiltRepSub];

      yield assert(
         assertion: bin2hex(Protobuf::encode($Built)) === $golden['all_scalars_and_boundaries']
            && bin2hex(Protobuf::encode($BuiltMaps)) === $golden['maps_all']
            && bin2hex(Protobuf::encode($BuiltRep)) === $golden['repeated_all'],
         description: 'PHP-constructed all_scalars_and_boundaries, unsorted maps_all and repeated_all match Go deterministic bytes bit-for-bit'
      );

      // # Semantic property assertions (including Unknowns === []) across ALL 9 Go golden vectors + NaN (R1-T8)
      $Scalars = Protobuf::decode((string) hex2bin($golden['all_scalars_and_boundaries']), GoldenCanonical_1_4::class);
      $OptZeros = Protobuf::decode((string) hex2bin($golden['optional_and_oneof_zeros']), GoldenCanonical_1_4::class);
      $OneofZeroChild = Protobuf::decode((string) hex2bin($golden['oneof_zero_int_and_empty_child']), GoldenCanonical_1_4::class);
      $OneofEmptySub = Protobuf::decode((string) hex2bin($golden['oneof_empty_sub']), GoldenCanonical_1_4::class);
      $Rep = Protobuf::decode((string) hex2bin($golden['repeated_all']), GoldenCanonical_1_4::class);
      $Maps = Protobuf::decode((string) hex2bin($golden['maps_all']), GoldenCanonical_1_4::class);
      $NegZero = Protobuf::decode((string) hex2bin($golden['special_floats_negzero_neginf']), GoldenCanonical_1_4::class);
      $PosInf = Protobuf::decode((string) hex2bin($golden['special_floats_posinf_negzero']), GoldenCanonical_1_4::class);
      $Unk = Protobuf::decode((string) hex2bin($golden['unknown_fields_roundtrip']), GoldenCanonical_1_4::class);
      $Nan = Protobuf::decode((string) hex2bin('09010000000000f87f150000c07f'), GoldenCanonical_1_4::class);

      yield assert(
         assertion: $Scalars->fDouble === 3.141592653589793
            && $Scalars->fFloat === -1.5
            && $Scalars->fInt32 === -1
            && $Scalars->fInt64 === PHP_INT_MIN
            && $Scalars->fUint32 === 4_294_967_295
            && $Scalars->fUint64 === '18446744073709551615'
            && $Scalars->fSint32 === -2_147_483_648
            && $Scalars->fSint64 === PHP_INT_MIN
            && $Scalars->fFixed32 === 0xDEADBEEF
            && $Scalars->fFixed64 === '9223372036854775808'
            && $Scalars->fSfixed32 === -42
            && $Scalars->fSfixed64 === PHP_INT_MAX
            && $Scalars->fBool === true
            && $Scalars->fString === "Olá Bootgly 🚀 日本語"
            && $Scalars->fBytes === "\x00\x01\x7F\x80\xFF\x00"
            && $Scalars->Status === 99
            && $Scalars->Unknowns === []
            && $OptZeros->optInt32 === 0 && $OptZeros->optBool === false && $OptZeros->optString === ''
            && $OptZeros->choiceText === '' && $OptZeros->choiceCode === null && $OptZeros->ChoiceSub === null
            && $OptZeros->Unknowns === []
            && $OneofZeroChild->Child !== null && $OneofZeroChild->Child->id === 0 && $OneofZeroChild->Child->label === ''
            && $OneofZeroChild->choiceCode === 0 && $OneofZeroChild->choiceText === null && $OneofZeroChild->ChoiceSub === null
            && $OneofZeroChild->Unknowns === []
            && $OneofEmptySub->ChoiceSub !== null && $OneofEmptySub->ChoiceSub->id === 0 && $OneofEmptySub->ChoiceSub->label === ''
            && $OneofEmptySub->choiceText === null && $OneofEmptySub->choiceCode === null
            && $OneofEmptySub->Unknowns === []
            && $Rep->repInt32 === [0, 1, -1, 2_147_483_647, -2_147_483_648]
            && $Rep->repUnpacked === [0, -1, 1, PHP_INT_MIN, PHP_INT_MAX]
            && $Rep->repString === ['', 'alpha', 'βeta']
            && $Rep->repBytes === ['', "\x00\xFF"]
            && count($Rep->RepSub) === 2
            && $Rep->RepSub[0]->id === 0 && $Rep->RepSub[0]->label === '' && $Rep->RepSub[0]->tags === []
            && $Rep->RepSub[1]->id === 7 && $Rep->RepSub[1]->label === 'nested' && $Rep->RepSub[1]->tags === ['a', 'b']
            && $Rep->Unknowns === []
            && $Maps->mapStrI64 === ['' => 0, 42 => -99, 'zeta' => PHP_INT_MAX]
            && array_keys($Maps->MapI32Sub) === [-10, 0, 10]
            && $Maps->MapI32Sub[-10]->id === 1 && $Maps->MapI32Sub[-10]->label === 'neg'
            && $Maps->MapI32Sub[0]->id === 0 && $Maps->MapI32Sub[0]->label === ''
            && $Maps->MapI32Sub[10]->id === 2 && $Maps->MapI32Sub[10]->label === 'pos' && $Maps->MapI32Sub[10]->tags === ['x']
            && $Maps->mapU64Str === [
               0 => 'zero',
               PHP_INT_MAX => 'max_i64',
               '9223372036854775808' => '2pow63',
               '18446744073709551615' => 'max_u64',
            ]
            && $Maps->mapBoolBytes === [0 => '', 1 => "\xDE\xAD\x00\xBE\xEF"]
            && $Maps->Unknowns === []
            && $NegZero->fDouble === 0.0 && fdiv(1.0, $NegZero->fDouble) === -INF
            && $NegZero->fFloat === -INF
            && $NegZero->Unknowns === []
            && $PosInf->fDouble === INF
            && $PosInf->fFloat === 0.0 && fdiv(1.0, $PosInf->fFloat) === -INF
            && $PosInf->Unknowns === []
            && $Unk->fInt32 === 123
            && $Unk->Status === GoldenStatus_1_4::Active
            && count($Unk->Unknowns) === 4
            && $Unk->Unknowns[0]->number === 500 && $Unk->Unknowns[0]->wire === 0 && $Unk->Unknowns[0]->value === -1
            && $Unk->Unknowns[1]->number === 501 && $Unk->Unknowns[1]->wire === 1 && $Unk->Unknowns[1]->value === "\x08\x07\x06\x05\x04\x03\x02\x01"
            && $Unk->Unknowns[2]->number === 502 && $Unk->Unknowns[2]->wire === 2 && $Unk->Unknowns[2]->value === "\x00unk\xFF"
            && $Unk->Unknowns[3]->number === 503 && $Unk->Unknowns[3]->wire === 5 && $Unk->Unknowns[3]->value === "\x44\x33\x22\x11"
            && is_nan($Nan->fDouble)
            && is_nan($Nan->fFloat)
            && $Nan->Unknowns === [],
         description: 'All 9 Go golden vectors + NaN decode to exact PHP properties with clean Unknowns'
      );

      // # Raw Go protowire conformance vectors (submessage merge, oneof last-wins, mixed packed/unpacked)
      $Merged = Protobuf::decode(
         (string) hex2bin('8a0106084d1a0274318a010c12066d65726765641a027432'),
         GoldenCanonical_1_4::class
      );
      $Oneof = Protobuf::decode(
         (string) hex2bin('f201056669727374f8010082020a0805120677696e6e6572'),
         GoldenCanonical_1_4::class
      );
      $Mixed = Protobuf::decode(
         (string) hex2bin('a8010aaa010b14e2ffffffffffffffff01a80128'),
         GoldenCanonical_1_4::class
      );

      yield assert(
         assertion: $Merged->Child !== null
            && $Merged->Child->id === 77
            && $Merged->Child->label === 'merged'
            && $Merged->Child->tags === ['t1', 't2']
            && $Oneof->choiceText === null
            && $Oneof->choiceCode === null
            && $Oneof->ChoiceSub !== null
            && $Oneof->ChoiceSub->id === 5
            && $Oneof->ChoiceSub->label === 'winner'
            && $Mixed->repInt32 === [10, 20, -30, 40],
         description: 'Raw Go protowire conformance vectors (submessage merge, oneof last-wins, mixed packed) decode identically'
      );
   }
);
