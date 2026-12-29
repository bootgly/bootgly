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


use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function assert;
use function chr;
use function hex2bin;
use function unpack;
use JsonSerializable;
use stdClass;

use Bootgly\ABI\Data\JSON\Canonical;
use Bootgly\ACI\Tests\Suite\Test;


enum CanonicalStringEnum_1_1: string
{
   case Ready = 'ready/ok';
}

enum CanonicalIntEnum_1_1: int
{
   case Code = 42;
}

enum CanonicalSerializableEnum_1_1: string implements JsonSerializable
{
   case Custom = 'raw';

   public function jsonSerialize (): mixed
   {
      return ['enum' => $this->value];
   }
}


return new Test(
   description: 'JSON\Canonical::encode() serializes RFC 8785 literals, ES6 floats, strings, structures, JsonSerializable and BackedEnum',
   test: function () {
      // # Primitives and integers
      yield assert(
         assertion: Canonical::encode(null) === 'null'
            && Canonical::encode(true) === 'true'
            && Canonical::encode(false) === 'false'
            && Canonical::encode(0) === '0'
            && Canonical::encode(-0) === '0'
            && Canonical::encode(42) === '42'
            && Canonical::encode(-9007199254740991) === '-9007199254740991'
            && Canonical::encode(9007199254740991) === '9007199254740991'
            && Canonical::encode(PHP_INT_MAX) === (string) PHP_INT_MAX
            && Canonical::encode(PHP_INT_MIN) === (string) PHP_INT_MIN,
         description: 'Null, booleans and integers encode verbatim'
      );

      // # RFC 8785 §3.2.2.3 & Appendix B IEEE-754 float vectors (ECMAScript Number::toString)
      $floatVectors = [
         [0.0, '0'],
         [-0.0, '0'],
         [1.0, '1'],
         [-1.0, '-1'],
         [4.50, '4.5'],
         [2e-3, '0.002'],
         [1e-5, '0.00001'],
         [1e-6, '0.000001'],
         [1e-7, '1e-7'],
         [1e-27, '1e-27'],
         [5e-324, '5e-324'],
         [2.2250738585072014e-308, '2.2250738585072014e-308'],
         [333333333.33333329, '333333333.3333333'],
         [1e14, '100000000000000'],
         [1e15, '1000000000000000'],
         [1e20, '100000000000000000000'],
         [999999999999999900000.0, '999999999999999900000'],
         [1e21, '1e+21'],
         [1e23, '1e+23'],
         [1e30, '1e+30'],
         [1.7976931348623157e+308, '1.7976931348623157e+308'],
         [-1.7976931348623157e+308, '-1.7976931348623157e+308'],
      ];
      $floatsOk = true;
      foreach ($floatVectors as [$input, $expected]) {
         if (Canonical::encode($input) !== $expected) {
            $floatsOk = false;

            break;
         }
      }
      yield assert(
         assertion: $floatsOk === true,
         description: 'All RFC 8785 literal float vectors match ECMAScript Number::toString'
      );

      // # Exact IEEE-754 bit patterns around Appendix B boundaries
      $bitVectors = [
         '0000000000000000' => '0',
         '8000000000000000' => '0',
         '0000000000000001' => '5e-324',
         '000fffffffffffff' => '2.225073858507201e-308',
         '0010000000000000' => '2.2250738585072014e-308',
         '3eb0c6f7a0b5ed8c' => '9.999999999999997e-7',
         '3eb0c6f7a0b5ed8d' => '0.000001',
         '3eb0c6f7a0b5ed8e' => '0.0000010000000000000002',
         '41b3de4355555553' => '333333333.3333332',
         '41b3de4355555554' => '333333333.33333325',
         '41b3de4355555555' => '333333333.3333333',
         '4340000000000000' => '9007199254740992',
         '4340000000000001' => '9007199254740994',
         '444b1ae4d6e2ef4f' => '999999999999999900000',
         '444b1ae4d6e2ef50' => '1e+21',
         '444b1ae4d6e2ef51' => '1.0000000000000001e+21',
         '7fefffffffffffff' => '1.7976931348623157e+308',
      ];
      $bitsOk = true;
      foreach ($bitVectors as $hex => $expected) {
         $bytes = hex2bin($hex);
         $unpacked = $bytes !== false ? unpack('E', $bytes) : false;
         $float = $unpacked !== false ? (float) $unpacked[1] : 0.0;
         if (Canonical::encode($float) !== $expected) {
            $bitsOk = false;

            break;
         }
      }
      yield assert(
         assertion: $bitsOk === true,
         description: 'Exact IEEE-754 Appendix B bit patterns encode identically to ES6'
      );

      // # RFC 8785 §3.2.2.2 strings: C0 controls, quotes, backslash, slashes, U+2028/U+2029, UTF-8
      $controls = '';
      for ($code = 0x00; $code <= 0x1F; $code++) {
         $controls .= chr($code);
      }
      $expectedControls = '"\u0000\u0001\u0002\u0003\u0004\u0005\u0006\u0007\b\t\n\u000b\f\r'
         . '\u000e\u000f\u0010\u0011\u0012\u0013\u0014\u0015\u0016\u0017\u0018\u0019\u001a\u001b\u001c\u001d\u001e\u001f"';

      yield assert(
         assertion: Canonical::encode($controls) === $expectedControls,
         description: 'All C0 control characters 0x00..0x1F use RFC 8785 short or lowercase \\u00xx escapes'
      );
      yield assert(
         assertion: Canonical::encode("\u{20ac}\$\x0f\nA'\"\\/") === "\"\u{20ac}\$\\u000f\\nA'\\\"\\\\/\""
            && Canonical::encode("a/b\x7f\u{2028}\u{2029}😀") === "\"a/b\x7f\u{2028}\u{2029}😀\"",
         description: 'Slashes, DEL, U+2028, U+2029 and valid non-ASCII UTF-8 stay unescaped'
      );

      // # Arrays vs stdClass
      $EmptyObject = new stdClass;
      $NumericObject = (object) [0 => 'a', 1 => 'b'];
      yield assert(
         assertion: Canonical::encode([]) === '[]'
            && Canonical::encode($EmptyObject) === '{}'
            && Canonical::encode([3, 1, 2]) === '[3,1,2]'
            && Canonical::encode($NumericObject) === '{"0":"a","1":"b"}'
            && Canonical::encode(['b' => 2, 'a' => 1]) === '{"a":1,"b":2}',
         description: 'Lists keep order, [] encodes as [], stdClass always encodes as {...}'
      );

      // # JsonSerializable and BackedEnum
      $Serializable = new class implements JsonSerializable
      {
         public function jsonSerialize (): mixed
         {
            return ['z' => 1.0, 'a' => new stdClass];
         }
      };
      yield assert(
         assertion: Canonical::encode($Serializable) === '{"a":{},"z":1}'
            && Canonical::encode(CanonicalStringEnum_1_1::Ready) === '"ready/ok"'
            && Canonical::encode(CanonicalIntEnum_1_1::Code) === '42'
            && Canonical::encode(CanonicalSerializableEnum_1_1::Custom) === '{"enum":"raw"}',
         description: 'JsonSerializable unwraps recursively and BackedEnum encodes its backing value (with JsonSerializable taking precedence)'
      );
   }
);
