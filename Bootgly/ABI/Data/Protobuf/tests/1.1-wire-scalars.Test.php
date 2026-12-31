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
use const NAN;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function assert;
use function bin2hex;
use function fdiv;
use function hex2bin;
use function is_nan;
use function str_contains;
use function str_repeat;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Failure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds;
use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Unsigned;
use Bootgly\ACI\Tests\Suite\Test;


final class ScalarMessage_1_1 extends Message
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

   #[Field(16, Types::Enum)]
   public int $fEnum = 0;
}


return new Test(
   description: 'Protobuf scalar wire codec, Field\Types metadata, ZigZag, 64-bit Unsigned decimal boundaries and special floats',
   test: function () {
      // # Field\Types metadata (identify, pack, index across all 17 cases)
      $expectedWire = [
         [Types::Double, 1, true, false],
         [Types::Float, 5, true, false],
         [Types::Int64, 0, true, true],
         [Types::Uint64, 0, true, true],
         [Types::Int32, 0, true, true],
         [Types::Fixed64, 1, true, true],
         [Types::Fixed32, 5, true, true],
         [Types::Bool, 0, true, true],
         [Types::String, 2, false, true],
         [Types::Bytes, 2, false, false],
         [Types::Uint32, 0, true, true],
         [Types::Enum, 0, true, false],
         [Types::Sfixed32, 5, true, true],
         [Types::Sfixed64, 1, true, true],
         [Types::Sint32, 0, true, true],
         [Types::Sint64, 0, true, true],
         [Types::Message, 2, false, false],
      ];
      $typesOk = true;
      foreach ($expectedWire as [$Type, $wire, $pack, $key]) {
         if ($Type->identify() !== $wire || $Type->pack() !== $pack || $Type->index() !== $key) {
            $typesOk = false;

            break;
         }
      }
      yield assert(
         assertion: $typesOk === true,
         description: 'All 17 Field\Types report exact proto3 identify(), pack() and index() metadata'
      );

      // # Unsigned 64-bit pure-PHP arithmetic boundaries (zero bcmath/gmp)
      $unsignedPairs = [
         [0, 0],
         [1, 1],
         [PHP_INT_MAX, PHP_INT_MAX],
         [PHP_INT_MIN, '9223372036854775808'],
         [PHP_INT_MIN + 1, '9223372036854775809'],
         [PHP_INT_MIN + 2, '9223372036854775810'],
         [-2, '18446744073709551614'],
         [-1, '18446744073709551615'],
      ];
      $unsignedOk = true;
      foreach ($unsignedPairs as [$bits, $canonical]) {
         if (Unsigned::decode($bits) !== $canonical || Unsigned::encode($canonical) !== $bits) {
            $unsignedOk = false;

            break;
         }
      }
      yield assert(
         assertion: $unsignedOk === true
            && Unsigned::encode('0') === 0
            && Unsigned::encode('42') === 42
            && Unsigned::encode('9223372036854775807') === PHP_INT_MAX
            && Unsigned::compare(0, PHP_INT_MAX) === -1
            && Unsigned::compare(PHP_INT_MAX, '9223372036854775808') === -1
            && Unsigned::compare('9223372036854775808', '18446744073709551615') === -1
            && Unsigned::compare('18446744073709551615', '18446744073709551615') === 0,
         description: 'Unsigned::encode/decode/compare handle full 0..2^64-1 range in pure 64-bit PHP'
      );

      // # Unsigned error classifications & bounded preview truncation (R1-07)
      $badUnsigned = [
         [-1, Kinds::IntegerOverflow],
         [PHP_INT_MIN, Kinds::IntegerOverflow],
         ['18446744073709551616', Kinds::IntegerOverflow],
         ['999999999999999999999', Kinds::IntegerOverflow],
         ['', Kinds::InvalidValue],
         ['00', Kinds::InvalidValue],
         ['01', Kinds::InvalidValue],
         ['+1', Kinds::InvalidValue],
         ['-1', Kinds::InvalidValue],
         [' 42', Kinds::InvalidValue],
         ["42\n", Kinds::InvalidValue],
         ['abc', Kinds::InvalidValue],
      ];
      $unsignedRejectOk = true;
      foreach ($badUnsigned as [$input, $expectedKind]) {
         try {
            Unsigned::encode($input);
            $unsignedRejectOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== $expectedKind) {
               $unsignedRejectOk = false;
               break;
            }
         }
      }

      // Oversized inputs truncate error preview to 32 chars + '...' and preserve classification
      $truncOverflowOk = false;
      try {
         Unsigned::encode(str_repeat('9', 64));
      }
      catch (Failure $Error) {
         $msg = $Error->getMessage();
         $truncOverflowOk = $Error->Kind === Kinds::IntegerOverflow
            && str_contains($msg, str_repeat('9', 32) . '...')
            && str_contains($msg, str_repeat('9', 33)) === false;
      }

      $truncInvalidOk = false;
      try {
         Unsigned::encode(str_repeat('x', 64));
      }
      catch (Failure $Error) {
         $msg = $Error->getMessage();
         $truncInvalidOk = $Error->Kind === Kinds::InvalidValue
            && str_contains($msg, str_repeat('x', 32) . '...')
            && str_contains($msg, str_repeat('x', 33)) === false;
      }

      $truncLeadingZeroOk = false;
      try {
         Unsigned::encode('0' . str_repeat('9', 40));
      }
      catch (Failure $Error) {
         $msg = $Error->getMessage();
         $truncLeadingZeroOk = $Error->Kind === Kinds::InvalidValue
            && str_contains($msg, '0' . str_repeat('9', 31) . '...');
      }

      yield assert(
         assertion: $unsignedRejectOk === true
            && $truncOverflowOk === true
            && $truncInvalidOk === true
            && $truncLeadingZeroOk === true,
         description: 'Unsigned::encode() rejects negative, overflowing and non-canonical decimal inputs with truncated error previews'
      );

      // # All 15 scalar types full round-trip at extreme boundaries
      $Source = new ScalarMessage_1_1();
      $Source->fDouble = 3.141592653589793;
      $Source->fFloat = -1.5;
      $Source->fInt32 = -1;
      $Source->fInt64 = PHP_INT_MIN;
      $Source->fUint32 = 4_294_967_295;
      $Source->fUint64 = '18446744073709551615';
      $Source->fSint32 = -2_147_483_648;
      $Source->fSint64 = PHP_INT_MIN;
      $Source->fFixed32 = 0xDEADBEEF;
      $Source->fFixed64 = '9223372036854775808';
      $Source->fSfixed32 = -2_147_483_648;
      $Source->fSfixed64 = PHP_INT_MIN;
      $Source->fBool = true;
      $Source->fString = "Olá Bootgly 🚀 日本語";
      $Source->fBytes = "\x00\x01\x7F\x80\xFF\x00";

      $wire = Protobuf::encode($Source);
      $Decoded = Protobuf::decode($wire, ScalarMessage_1_1::class);

      yield assert(
         assertion: $Decoded->fDouble === $Source->fDouble
            && $Decoded->fFloat === $Source->fFloat
            && $Decoded->fInt32 === -1
            && $Decoded->fInt64 === PHP_INT_MIN
            && $Decoded->fUint32 === 4_294_967_295
            && $Decoded->fUint64 === '18446744073709551615'
            && $Decoded->fSint32 === -2_147_483_648
            && $Decoded->fSint64 === PHP_INT_MIN
            && $Decoded->fFixed32 === 0xDEADBEEF
            && $Decoded->fFixed64 === '9223372036854775808'
            && $Decoded->fSfixed32 === -2_147_483_648
            && $Decoded->fSfixed64 === PHP_INT_MIN
            && $Decoded->fBool === true
            && $Decoded->fString === $Source->fString
            && $Decoded->fBytes === $Source->fBytes
            && Protobuf::encode($Decoded) === $wire,
         description: 'All 15 scalar types round-trip cleanly with exact 32-bit/64-bit boundaries'
      );

      // # Negative int32/enum 10-byte varints, 5-byte sign-extension, uint32/sint32 truncation, 64-bit bool coercion & last-wins
      $NegInt32 = new ScalarMessage_1_1();
      $NegInt32->fInt32 = -1;
      $negHex = bin2hex(Protobuf::encode($NegInt32));
      // 5-byte varint 0xffffffff0f (unsigned 2^32 - 1) decodes as int32 -1 and enum -1
      $TruncInt32 = Protobuf::decode((string) hex2bin('18ffffffff0f'), ScalarMessage_1_1::class);
      $TruncEnum = Protobuf::decode((string) hex2bin('8001ffffffff0f'), ScalarMessage_1_1::class);
      // uint32 with high bits set (2^32 + 5 = 0x100000005 -> low32 = 5)
      $HighUint32 = Protobuf::decode((string) hex2bin('288580808010'), ScalarMessage_1_1::class);
      // sint32 with high bits set (0x100000001 -> low32 = 1 -> -1)
      $HighSint32 = Protobuf::decode((string) hex2bin('388180808010'), ScalarMessage_1_1::class);
      // bool accepts any non-zero 64-bit varint (2 -> true, 2^64-1 -> true, 2^63 -> true)
      $NonCanonicalBool = Protobuf::decode((string) hex2bin('6802'), ScalarMessage_1_1::class);
      $BoolMax64 = Protobuf::decode((string) hex2bin('68ffffffffffffffffff01'), ScalarMessage_1_1::class);
      $BoolSign64 = Protobuf::decode((string) hex2bin('6880808080808080808001'), ScalarMessage_1_1::class);
      // Singular scalar last-wins (int32: 1 -> 5, string: "a" -> "b")
      $LastWins = Protobuf::decode((string) hex2bin('18011805720161720162'), ScalarMessage_1_1::class);

      yield assert(
         assertion: $negHex === '18ffffffffffffffffff01'
            && $TruncInt32->fInt32 === -1
            && $TruncEnum->fEnum === -1
            && $HighUint32->fUint32 === 5
            && $HighSint32->fSint32 === -1
            && $NonCanonicalBool->fBool === true
            && $BoolMax64->fBool === true
            && $BoolSign64->fBool === true
            && $LastWins->fInt32 === 5
            && $LastWins->fString === 'b',
         description: 'int32/enum sign-extend 5-byte varints; uint32/sint32 mask low 32 bits; 64-bit bool coerces; singular last-wins'
      );

      // # ZigZag encoding exact values for sint32 and sint64
      $zigzagCases = [
         [0, ''],
         [-1, '3801'],
         [1, '3802'],
         [-2, '3803'],
         [2147483647, '38feffffff0f'],
         [-2147483648, '38ffffffff0f'],
      ];
      $zzOk = true;
      foreach ($zigzagCases as [$val, $expectedHex]) {
         $Msg = new ScalarMessage_1_1();
         $Msg->fSint32 = $val;
         $enc = Protobuf::encode($Msg);
         $dec = Protobuf::decode($enc, ScalarMessage_1_1::class);
         if (bin2hex($enc) !== $expectedHex || $dec->fSint32 !== $val) {
            $zzOk = false;
            break;
         }
      }

      $zigzag64Cases = [
         [0, ''],
         [-1, '4001'],
         [1, '4002'],
         [-2, '4003'],
         [PHP_INT_MAX, '40feffffffffffffffff01'],
         [PHP_INT_MIN, '40ffffffffffffffffff01'],
      ];
      foreach ($zigzag64Cases as [$val, $expectedHex]) {
         $Msg = new ScalarMessage_1_1();
         $Msg->fSint64 = $val;
         $enc = Protobuf::encode($Msg);
         $dec = Protobuf::decode($enc, ScalarMessage_1_1::class);
         if (bin2hex($enc) !== $expectedHex || $dec->fSint64 !== $val) {
            $zzOk = false;
            break;
         }
      }
      yield assert(
         assertion: $zzOk === true,
         description: 'ZigZag sint32 and sint64 encode and decode canonical wire values across full signed ranges'
      );

      // # Special IEEE-754 floats: +0.0 omitted, -0.0 serialized, INF, -INF, NAN
      $PosZero = new ScalarMessage_1_1();
      $PosZero->fDouble = 0.0;
      $PosZero->fFloat = 0.0;
      $PosZero->fUint64 = '0';
      $PosZero->fFixed64 = '0';

      $NegZero = new ScalarMessage_1_1();
      $NegZero->fDouble = -0.0;
      $NegZero->fFloat = -0.0;
      $negZeroBytes = Protobuf::encode($NegZero);
      $NegZeroOut = Protobuf::decode($negZeroBytes, ScalarMessage_1_1::class);

      $InfMsg = new ScalarMessage_1_1();
      $InfMsg->fDouble = INF;
      $InfMsg->fFloat = -INF;
      $InfOut = Protobuf::decode(Protobuf::encode($InfMsg), ScalarMessage_1_1::class);

      $NanMsg = new ScalarMessage_1_1();
      $NanMsg->fDouble = NAN;
      $NanMsg->fFloat = NAN;
      $NanOut = Protobuf::decode(Protobuf::encode($NanMsg), ScalarMessage_1_1::class);

      yield assert(
         assertion: Protobuf::encode($PosZero) === ''
            && bin2hex($negZeroBytes) === '0900000000000000801500000080'
            && $NegZeroOut->fDouble === 0.0 && fdiv(1.0, $NegZeroOut->fDouble) === -INF
            && $NegZeroOut->fFloat === 0.0 && fdiv(1.0, $NegZeroOut->fFloat) === -INF
            && $InfOut->fDouble === INF
            && $InfOut->fFloat === -INF
            && is_nan($NanOut->fDouble)
            && is_nan($NanOut->fFloat),
         description: 'Special floats: +0.0 and string "0" omit on implicit presence; -0.0, INF, -INF, NAN preserve'
      );

      // # 32-bit integer & enum encode overflow checks
      $overflowCases = [
         ['fInt32', 2_147_483_648],
         ['fInt32', -2_147_483_649],
         ['fUint32', -1],
         ['fUint32', 4_294_967_296],
         ['fSint32', 2_147_483_648],
         ['fSint32', -2_147_483_649],
         ['fFixed32', -1],
         ['fFixed32', 4_294_967_296],
         ['fSfixed32', 2_147_483_648],
         ['fSfixed32', -2_147_483_649],
         ['fEnum', 2_147_483_648],
         ['fEnum', -2_147_483_649],
      ];
      $overflowOk = true;
      foreach ($overflowCases as [$prop, $bad]) {
         $Msg = new ScalarMessage_1_1();
         $Msg->{$prop} = $bad;
         try {
            Protobuf::encode($Msg);
            $overflowOk = false;
            break;
         }
         catch (Failure $Error) {
            if ($Error->Kind !== Kinds::IntegerOverflow) {
               $overflowOk = false;
               break;
            }
         }
      }
      yield assert(
         assertion: $overflowOk === true,
         description: '32-bit scalar and enum encoders reject out-of-range integers with Failure(IntegerOverflow)'
      );
   }
);
