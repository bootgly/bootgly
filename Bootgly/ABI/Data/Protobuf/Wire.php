<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf;


use const PHP_INT_MAX;
use const PHP_INT_MIN;
use const SORT_REGULAR;
use const SORT_STRING;
use function array_is_list;
use function array_keys;
use function array_values;
use function asort;
use function chr;
use function count;
use function implode;
use function intdiv;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function ord;
use function pack;
use function preg_match;
use function sort;
use function strlen;
use function substr;
use function unpack;
use BackedEnum;
use SensitiveParameter;

use Bootgly\ABI\Data\Protobuf\Failure\Kinds;
use Bootgly\ABI\Data\Protobuf\Message\Unknown;
use Bootgly\ABI\Data\Protobuf\Schema\Entry;


/**
 * Pure-PHP proto3 binary wire-format encoder and decoder.
 *
 * Implements the full proto3 binary specification without external PHP
 * extensions (`ext-bcmath`, `ext-gmp`, `ext-mbstring` not required):
 * - Deterministic encoding: fields emitted in ascending field-number order and
 *   map entries sorted canonically by key (matching Go
 *   `google.golang.org/protobuf` `MarshalOptions{Deterministic: true}`).
 * - Hardened decoding: strict UTF-8 on `string`, 10-byte / 64-bit varint
 *   bounds, pre-allocation length validation, configurable `$maxSize`,
 *   `$maxDepth` and `$maxElements` budgets, and lossless unknown-field
 *   round-trip preservation.
 *
 * @internal
 */
final class Wire
{
   /** Default maximum wire payload size in bytes (4 MiB). */
   public const int MAX_SIZE = 4_194_304;
   /** Default maximum submessage recursion depth. */
   public const int MAX_DEPTH = 64;
   /** Default maximum total decoded fields, items, map entries and unknowns. */
   public const int MAX_ELEMENTS = 100_000;

   /** Minimum signed 32-bit integer (`-2^31`). */
   private const int INT32_MIN = -2_147_483_648;
   /** Maximum signed 32-bit integer (`2^31 - 1`). */
   private const int INT32_MAX = 2_147_483_647;
   /** Maximum unsigned 32-bit integer (`2^32 - 1`). */
   private const int UINT32_MAX = 4_294_967_295;
   /** Packed IEEE-754 +0.0 double bit pattern (8 NUL bytes). */
   private const string ZERO_DOUBLE = "\x00\x00\x00\x00\x00\x00\x00\x00";
   /** Packed IEEE-754 +0.0 float bit pattern (4 NUL bytes). */
   private const string ZERO_FLOAT = "\x00\x00\x00\x00";

   // * Metadata
   /**
    * Local class-to-schema hot cache avoiding static method dispatch on every
    * encode/decode call.
    *
    * @var array<string,Schema>
    */
   private static array $Schemas = [];


   /**
    * Encode a `Message` instance to proto3 wire-format bytes.
    *
    * @param Message $Message Concrete message instance to serialize.
    * @param int $maxSize Maximum output size in bytes (`>= 0`).
    * @param int $maxDepth Maximum nested submessage depth (`>= 0`).
    *
    * @return string Proto3 wire bytes.
    *
    * @throws Failure On invalid limits, schema/value violations, depth overflow or size overflow.
    */
   public static function encode (
      #[SensitiveParameter] Message $Message,
      int $maxSize = self::MAX_SIZE,
      int $maxDepth = self::MAX_DEPTH,
   ): string
   {
      // ? Single-branch sign-bit guard for non-negative limits
      if (($maxSize | $maxDepth) < 0) {
         if ($maxSize < 0) {
            throw new Failure(Kinds::InvalidValue, "Protobuf maxSize must be >= 0, got {$maxSize}.");
         }

         throw new Failure(Kinds::InvalidValue, "Protobuf maxDepth must be >= 0, got {$maxDepth}.");
      }

      $class = $Message::class;
      $Schema = self::$Schemas[$class] ?? (self::$Schemas[$class] = Schema::compile($class));

      // ?: Tight fast path for flat scalar messages with sufficient scalar budget
      if ($Schema->simple && $Message->Unknowns === [] && $Schema->scalarUpperBound <= $maxSize) {
         return self::flatten($Message, $Schema, $maxSize);
      }

      // :
      return self::serialize($Message, $Schema, 0, $maxDepth, $maxSize);
   }

   /**
    * Decode proto3 wire-format bytes into a concrete `Message` subclass.
    *
    * @template T of Message
    *
    * @param string $bytes Raw proto3 wire bytes.
    * @param class-string<T> $class Concrete `Message` subclass to decode into.
    * @param int $maxSize Maximum accepted input byte length (`>= 0`).
    * @param int $maxDepth Maximum nested submessage depth (`>= 0`).
    * @param int $maxElements Maximum total decoded fields, items, map entries and unknowns (`>= 0`).
    *
    * @return T
    *
    * @throws Failure On malformed wire input, schema errors or exceeded limits.
    */
   public static function decode (
      #[SensitiveParameter] string $bytes,
      string $class,
      int $maxSize = self::MAX_SIZE,
      int $maxDepth = self::MAX_DEPTH,
      int $maxElements = self::MAX_ELEMENTS,
   ): Message
   {
      // ? Single-branch sign-bit guard for non-negative limits
      if (($maxSize | $maxDepth | $maxElements) < 0) {
         if ($maxSize < 0) {
            throw new Failure(Kinds::InvalidValue, "Protobuf maxSize must be >= 0, got {$maxSize}.");
         }
         if ($maxDepth < 0) {
            throw new Failure(Kinds::InvalidValue, "Protobuf maxDepth must be >= 0, got {$maxDepth}.");
         }

         throw new Failure(Kinds::InvalidValue, "Protobuf maxElements must be >= 0, got {$maxElements}.");
      }

      $length = strlen($bytes);
      if ($length > $maxSize) {
         throw new Failure(
            Kinds::SizeExceeded,
            "Protobuf wire input ({$length} bytes) exceeds maxSize ({$maxSize} bytes)."
         );
      }

      $Schema = self::$Schemas[$class] ?? (self::$Schemas[$class] = Schema::compile($class));
      /** @var T $Message */
      $Message = new $class();
      if ($length === 0) {
         return $Message;
      }

      $elements = 0;

      // ?: Tight fast path for flat scalar messages (falls back to parse() on unknown/multi-byte tags)
      if ($Schema->simple) {
         self::skim($bytes, 0, $length, $Message, $Schema, $elements, $maxElements);

         return $Message;
      }

      // @ Parse top-level message slice [0, $length)
      self::parse($bytes, 0, $length, $Message, $Schema, 0, $maxDepth, $elements, $maxElements);

      // :
      return $Message;
   }

   /**
    * Compact, JIT-friendly encoder for flat implicit-presence scalar/enum
    * messages with no maps, repeated fields, oneofs, submessages or unknowns
    * and `$Schema->scalarUpperBound <= $limit`.
    *
    * @param Message $Message Concrete flat message instance.
    * @param Schema $Schema Compiled simple schema.
    * @param int $limit Maximum output byte budget.
    *
    * @return string
    */
   private static function flatten (
      #[SensitiveParameter] Message $Message,
      Schema $Schema,
      int $limit,
   ): string
   {
      $buffer = '';
      $tight = false;

      // @@
      foreach ($Schema->Entries as $Entry) {
         $value = $Message->{$Entry->property};

         switch ($Entry->kind) {
            case Entry::KIND_INT32:
               if ($value === 0) {
                  continue 2;
               }
               if (is_int($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects int for int32.");
               }
               if ($value > 0 && $value < 0x80) {
                  $buffer .= $Entry->tag . chr($value);
               }
               else if ($value >= 0x80 && $value < 0x4000) {
                  $buffer .= $Entry->tag . chr(($value & 0x7F) | 0x80) . chr($value >> 7);
               }
               else {
                  if ($value < self::INT32_MIN || $value > self::INT32_MAX) {
                     throw new Failure(Kinds::IntegerOverflow, "Field {$Schema->class}::\${$Entry->property} int32 value {$value} out of range.");
                  }
                  $buffer .= $Entry->tag . self::emit($value);
               }
               break;

            case Entry::KIND_INT64:
               if ($value === 0) {
                  continue 2;
               }
               if (is_int($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects int for int64.");
               }
               if ($value > 0 && $value < 0x80) {
                  $buffer .= $Entry->tag . chr($value);
               }
               else if ($value >= 0x80 && $value < 0x4000) {
                  $buffer .= $Entry->tag . chr(($value & 0x7F) | 0x80) . chr($value >> 7);
               }
               else {
                  $buffer .= $Entry->tag . self::emit($value);
               }
               break;

            case Entry::KIND_UINT64:
               if ($value === 0 || $value === '0') {
                  continue 2;
               }
               if (is_int($value)) {
                  if ($value < 0) {
                     throw new Failure(Kinds::IntegerOverflow, "Unsigned 64-bit integer cannot be negative: {$value}.");
                  }
                  $buffer .= $Entry->tag . ($value < 0x80 ? chr($value) : self::emit($value));
               }
               else {
                  if (is_string($value) === false) {
                     throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects int|string for uint64.");
                  }
                  $buffer .= $Entry->tag . self::emit(Unsigned::encode($value));
               }
               break;

            case Entry::KIND_STRING:
               if ($value === '') {
                  continue 2;
               }
               if (is_string($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects string.");
               }
               $len = strlen($value);
               $rem = $limit - strlen($buffer) - $Entry->tagLength;
               if ($len >= $rem) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
               $prefix = $len < 0x80 ? chr($len) : self::emit($len);
               if ($len + strlen($prefix) > $rem) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
               if (preg_match('//u', $value) !== 1) {
                  throw new Failure(Kinds::InvalidUTF8, "Field {$Schema->class}::\${$Entry->property} contains invalid UTF-8.");
               }
               $buffer .= $Entry->tag . $prefix . $value;
               if ($tight === false && strlen($buffer) + $Schema->scalarUpperBound > $limit) {
                  $tight = true;
               }
               break;

            case Entry::KIND_BYTES:
               if ($value === '') {
                  continue 2;
               }
               if (is_string($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects string for bytes.");
               }
               $len = strlen($value);
               $rem = $limit - strlen($buffer) - $Entry->tagLength;
               if ($len >= $rem) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
               $prefix = $len < 0x80 ? chr($len) : self::emit($len);
               if ($len + strlen($prefix) > $rem) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
               $buffer .= $Entry->tag . $prefix . $value;
               if ($tight === false && strlen($buffer) + $Schema->scalarUpperBound > $limit) {
                  $tight = true;
               }
               break;

            case Entry::KIND_BOOL:
               if ($value === false) {
                  continue 2;
               }
               if ($value !== true) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects bool.");
               }
               $buffer .= $Entry->tag . "\x01";
               break;

            case Entry::KIND_SINT32:
               if ($value === 0) {
                  continue 2;
               }
               if (is_int($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects int for sint32.");
               }
               if ($value < self::INT32_MIN || $value > self::INT32_MAX) {
                  throw new Failure(Kinds::IntegerOverflow, "Field {$Schema->class}::\${$Entry->property} sint32 value {$value} out of range.");
               }
               $zz = (($value << 1) ^ ($value >> 31)) & self::UINT32_MAX;
               $buffer .= $Entry->tag . ($zz < 0x80 ? chr($zz) : self::emit($zz));
               break;

            case Entry::KIND_DOUBLE:
               if (is_float($value) === false && is_int($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects float for double.");
               }
               $packed = pack('e', (float) $value);
               if ($packed === self::ZERO_DOUBLE) {
                  continue 2;
               }
               $buffer .= $Entry->tag . $packed;
               break;

            case Entry::KIND_FLOAT:
               if (is_float($value) === false && is_int($value) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects float for float.");
               }
               $packed = pack('g', (float) $value);
               if ($packed === self::ZERO_FLOAT) {
                  continue 2;
               }
               $buffer .= $Entry->tag . $packed;
               break;

            default:
               $rem = $limit - strlen($buffer) - $Entry->tagLength;
               $encoded = self::write($Entry->kind, $value, $Entry->class, $Entry->enum, $Schema->class, $Entry->property, $rem);
               if (self::omit($Entry->kind, $encoded)) {
                  continue 2;
               }
               $buffer .= $Entry->tag . $encoded;
               break;
         }

         if ($tight && strlen($buffer) > $limit) {
            throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
         }
      }

      if (strlen($buffer) > $limit) {
         throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
      }

      // :
      return $buffer;
   }

   /**
    * Compact, JIT-friendly decoder for flat scalar/enum messages; falls back
    * seamlessly to `self::parse()` on any unknown, mismatched or multi-byte tag.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Slice start byte offset (inclusive).
    * @param int $end Slice end byte offset (exclusive).
    * @param Message $Message Target message instance.
    * @param Schema $Schema Compiled simple schema.
    * @param int $elements Running decoded-element counter.
    * @param int $maxElements Maximum allowed decoded elements.
    *
    * @return void
    */
   private static function skim (
      #[SensitiveParameter] string $bytes,
      int $offset,
      int $end,
      #[SensitiveParameter] Message $Message,
      Schema $Schema,
      int &$elements,
      int $maxElements,
   ): void
   {
      $FastTags = $Schema->FastTags;

      // @@
      while ($offset < $end) {
         $first = ord($bytes[$offset]);
         $Entry = $FastTags[$first] ?? null;
         if ($Entry === null) {
            self::parse($bytes, $offset, $end, $Message, $Schema, 0, 0, $elements, $maxElements);

            return;
         }

         if (++$elements > $maxElements) {
            throw new Failure(
               Kinds::ElementsExceeded,
               "Protobuf decoded element count exceeded maxElements ({$maxElements})."
            );
         }
         $offset++;

         switch ($Entry->kind) {
            case Entry::KIND_INT32:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf varint.');
               }
               $b1 = ord($bytes[$offset]);
               if ($b1 < 0x80) {
                  $offset++;
                  $Message->{$Entry->property} = $b1;
               }
               else if ($offset + 1 < $end && ($b2 = ord($bytes[$offset + 1])) < 0x80) {
                  $offset += 2;
                  $Message->{$Entry->property} = ($b1 & 0x7F) | ($b2 << 7);
               }
               else {
                  $val = self::scan($bytes, $offset, $end) & self::UINT32_MAX;
                  $Message->{$Entry->property} = $val >= 0x80000000 ? $val - 0x100000000 : $val;
               }
               break;

            case Entry::KIND_INT64:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf varint.');
               }
               $b1 = ord($bytes[$offset]);
               if ($b1 < 0x80) {
                  $offset++;
                  $Message->{$Entry->property} = $b1;
               }
               else if ($offset + 1 < $end && ($b2 = ord($bytes[$offset + 1])) < 0x80) {
                  $offset += 2;
                  $Message->{$Entry->property} = ($b1 & 0x7F) | ($b2 << 7);
               }
               else {
                  $Message->{$Entry->property} = self::scan($bytes, $offset, $end);
               }
               break;

            case Entry::KIND_UINT64:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf varint.');
               }
               $b1 = ord($bytes[$offset]);
               if ($b1 < 0x80) {
                  $offset++;
                  $Message->{$Entry->property} = $b1;
               }
               else {
                  $bits = self::scan($bytes, $offset, $end);
                  $Message->{$Entry->property} = $bits >= 0 ? $bits : Unsigned::decode($bits);
               }
               break;

            case Entry::KIND_SINT32:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf varint.');
               }
               $b1 = ord($bytes[$offset]);
               if ($b1 < 0x80) {
                  $offset++;
                  $Message->{$Entry->property} = ($b1 >> 1) ^ -($b1 & 1);
               }
               else {
                  $raw = self::scan($bytes, $offset, $end) & self::UINT32_MAX;
                  $Message->{$Entry->property} = (($raw >> 1) & 0x7FFFFFFF) ^ -($raw & 1);
               }
               break;

            case Entry::KIND_BOOL:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf varint.');
               }
               $b1 = ord($bytes[$offset]);
               if ($b1 < 0x80) {
                  $offset++;
                  $Message->{$Entry->property} = $b1 !== 0;
               }
               else {
                  $Message->{$Entry->property} = self::scan($bytes, $offset, $end) !== 0;
               }
               break;

            case Entry::KIND_STRING:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf string.');
               }
               $len = ord($bytes[$offset]);
               if ($len < 0x80) {
                  $offset++;
                  if ($len > $end - $offset) {
                     throw new Failure(
                        Kinds::Truncated,
                        "Protobuf length-delimited payload ({$len} bytes) exceeds remaining buffer."
                     );
                  }
               }
               else {
                  $len = self::measure($bytes, $offset, $end);
               }
               if ($len === 0) {
                  $Message->{$Entry->property} = '';
               }
               else {
                  $str = substr($bytes, $offset, $len);
                  $offset += $len;
                  if (preg_match('//u', $str) !== 1) {
                     throw new Failure(Kinds::InvalidUTF8, 'Protobuf string field contains invalid UTF-8.');
                  }
                  $Message->{$Entry->property} = $str;
               }
               break;

            case Entry::KIND_BYTES:
               if ($offset >= $end) {
                  throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf bytes.');
               }
               $len = ord($bytes[$offset]);
               if ($len < 0x80) {
                  $offset++;
                  if ($len > $end - $offset) {
                     throw new Failure(
                        Kinds::Truncated,
                        "Protobuf length-delimited payload ({$len} bytes) exceeds remaining buffer."
                     );
                  }
               }
               else {
                  $len = self::measure($bytes, $offset, $end);
               }
               if ($len === 0) {
                  $Message->{$Entry->property} = '';
               }
               else {
                  $Message->{$Entry->property} = substr($bytes, $offset, $len);
                  $offset += $len;
               }
               break;

            case Entry::KIND_DOUBLE:
               if ($end - $offset < 8) {
                  throw new Failure(Kinds::Truncated, 'Truncated 64-bit double field.');
               }
               $unpacked = unpack('e', $bytes, $offset);
               if ($unpacked === false) {
                  throw new Failure(Kinds::Truncated, 'Failed to unpack 64-bit double.');
               }
               $offset += 8;
               $Message->{$Entry->property} = $unpacked[1];
               break;

            case Entry::KIND_FLOAT:
               if ($end - $offset < 4) {
                  throw new Failure(Kinds::Truncated, 'Truncated 32-bit float field.');
               }
               $unpacked = unpack('g', $bytes, $offset);
               if ($unpacked === false) {
                  throw new Failure(Kinds::Truncated, 'Failed to unpack 32-bit float.');
               }
               $offset += 4;
               $Message->{$Entry->property} = $unpacked[1];
               break;

            default:
               $Message->{$Entry->property} = self::read($bytes, $offset, $end, $Entry->kind, $Entry->class, $Entry->enum, $Entry->open);
               break;
         }
      }
   }

   /**
    * Serialize a message body against its compiled `Schema`.
    *
    * @param Message $Message Message instance.
    * @param Schema $Schema Compiled schema for `$Message`.
    * @param int $depth Current nesting depth (`0` for root).
    * @param int $maxDepth Maximum allowed nesting depth.
    * @param int $limit Maximum bytes allowed for this message body.
    *
    * @return string
    */
   private static function serialize (
      #[SensitiveParameter] Message $Message,
      Schema $Schema,
      int $depth,
      int $maxDepth,
      int $limit,
   ): string
   {
      if ($Schema->simple && $Message->Unknowns === [] && $Schema->scalarUpperBound <= $limit) {
         return self::flatten($Message, $Schema, $limit);
      }

      // ! Output buffer and lazy oneof group tracker
      $buffer = '';
      /** @var null|array<string,true> $groups */
      $groups = null;

      // @@ Emit declared fields in ascending field-number order
      foreach ($Schema->Entries as $Entry) {
         $value = $Message->{$Entry->property};

         // # Fast implicit-presence scalar/enum (short-circuit zero defaults before encoding)
         if ($Entry->fast) {
            $kind = $Entry->kind;
            if ($value === 0
               && ($kind === Entry::KIND_INT32 || $kind === Entry::KIND_INT64
                  || $kind === Entry::KIND_UINT32 || $kind === Entry::KIND_UINT64
                  || $kind === Entry::KIND_SINT32 || $kind === Entry::KIND_SINT64
                  || $kind === Entry::KIND_FIXED32 || $kind === Entry::KIND_FIXED64
                  || $kind === Entry::KIND_SFIXED32 || $kind === Entry::KIND_SFIXED64
                  || $kind === Entry::KIND_ENUM)
            ) {
               continue;
            }
            if ($value === '' && ($kind === Entry::KIND_STRING || $kind === Entry::KIND_BYTES)) {
               continue;
            }
            if ($value === false && $kind === Entry::KIND_BOOL) {
               continue;
            }
            if ($value === '0' && ($kind === Entry::KIND_UINT64 || $kind === Entry::KIND_FIXED64)) {
               continue;
            }

            $remaining = $limit - strlen($buffer) - $Entry->tagLength;
            $encoded = self::write($kind, $value, $Entry->class, $Entry->enum, $Schema->class, $Entry->property, $remaining);
            if (self::omit($kind, $encoded)) {
               continue;
            }

            $buffer .= $Entry->tag . $encoded;
            if (strlen($buffer) > $limit) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }

            continue;
         }

         // # Map field
         if ($Entry->map) {
            if (is_array($value) === false) {
               throw new Failure(
                  Kinds::InvalidValue,
                  "Map property {$Schema->class}::\${$Entry->property} must be an array."
               );
            }
            if ($value === []) {
               continue;
            }
            if ($depth + 1 > $maxDepth || ($Entry->kind === Entry::KIND_MESSAGE && $depth + 2 > $maxDepth)) {
               throw new Failure(
                  Kinds::DepthExceeded,
                  "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at map {$Schema->class}::\${$Entry->property}."
               );
            }

            $tag = $Entry->tag;
            $tagLen = $Entry->tagLength;
            if (count($value) * ($tagLen + 5) > $limit - strlen($buffer)) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }

            $keyKind = $Entry->keyKind;
            $valKind = $Entry->kind;
            $keys = self::sort($value, $keyKind, $Schema->class, $Entry->property);
            $keyTag = $Entry->keyTag;
            $valTag = $Entry->valTag;

            /** @var null|Schema $SubSchema */
            $SubSchema = null;
            /** @var null|class-string<Message> $subClass */
            $subClass = null;
            if ($valKind === Entry::KIND_MESSAGE) {
               /** @var class-string<Message> $subClass */
               $subClass = $Entry->class;
               $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
            }

            // ?: Hoisted fast path for string-keyed maps with common value kinds
            if ($keyKind === Entry::KIND_STRING
               && ($valKind === Entry::KIND_INT64 || $valKind === Entry::KIND_INT32
                  || $valKind === Entry::KIND_STRING || $valKind === Entry::KIND_MESSAGE)
            ) {
               /** @var list<string> $utf8Batch */
               $utf8Batch = [];
               try {
                  foreach ($keys as $rawKey) {
                     $remaining = $limit - strlen($buffer) - $tagLen - 1;
                     if ($remaining < 0) {
                        throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                     }

                     $kStr = (string) $rawKey;
                     $kLen = strlen($kStr);
                     if ($kLen === 0) {
                        $entryBytes = $keyTag . "\x00";
                     }
                     else {
                        $kBudget = $remaining - 3;
                        if ($kLen >= $kBudget) {
                           throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                        }
                        $kPre = $kLen < 0x80 ? chr($kLen) : self::emit($kLen);
                        if ($kLen + strlen($kPre) > $kBudget) {
                           throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                        }
                        $utf8Batch[] = $kStr;
                        $entryBytes = $keyTag . $kPre . $kStr;
                     }

                     $mapVal = $value[$rawKey];
                     if ($valKind === Entry::KIND_INT64) {
                        if (is_int($mapVal) === false) {
                           throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects int for int64.");
                        }
                        $entryBytes .= $valTag . ($mapVal >= 0 && $mapVal < 0x80
                           ? chr($mapVal)
                           : ($mapVal >= 0x80 && $mapVal < 0x4000
                              ? chr(($mapVal & 0x7F) | 0x80) . chr($mapVal >> 7)
                              : self::emit($mapVal)));
                     }
                     else if ($valKind === Entry::KIND_INT32) {
                        if (is_int($mapVal) === false) {
                           throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects int for int32.");
                        }
                        if ($mapVal >= 0 && $mapVal < 0x80) {
                           $entryBytes .= $valTag . chr($mapVal);
                        }
                        else if ($mapVal >= 0x80 && $mapVal < 0x4000) {
                           $entryBytes .= $valTag . chr(($mapVal & 0x7F) | 0x80) . chr($mapVal >> 7);
                        }
                        else {
                           if ($mapVal < self::INT32_MIN || $mapVal > self::INT32_MAX) {
                              throw new Failure(Kinds::IntegerOverflow, "Field {$Schema->class}::\${$Entry->property} int32 value {$mapVal} out of range.");
                           }
                           $entryBytes .= $valTag . self::emit($mapVal);
                        }
                     }
                     else if ($valKind === Entry::KIND_STRING) {
                        if (is_string($mapVal) === false) {
                           throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects string.");
                        }
                        $vLen = strlen($mapVal);
                        if ($vLen === 0) {
                           $entryBytes .= $valTag . "\x00";
                        }
                        else {
                           $vBudget = $remaining - strlen($entryBytes) - 1;
                           if ($vLen >= $vBudget) {
                              throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                           }
                           $vPre = $vLen < 0x80 ? chr($vLen) : self::emit($vLen);
                           if ($vLen + strlen($vPre) > $vBudget) {
                              throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                           }
                           $utf8Batch[] = $mapVal;
                           $entryBytes .= $valTag . $vPre . $mapVal;
                        }
                     }
                     else {
                        /** @var class-string<Message> $subClass */
                        /** @var Schema $SubSchema */
                        if ($mapVal instanceof $subClass === false) {
                           throw new Failure(
                              Kinds::InvalidValue,
                              "Map value in {$Schema->class}::\${$Entry->property} must be an instance of {$subClass}."
                           );
                        }
                        $subBudget = $remaining - strlen($entryBytes) - 2;
                        if ($subBudget < 0) {
                           throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                        }
                        $subBytes = ($SubSchema->simple && $mapVal->Unknowns === [] && $SubSchema->scalarUpperBound <= $subBudget)
                           ? self::flatten($mapVal, $SubSchema, $subBudget)
                           : self::serialize($mapVal, $SubSchema, $depth + 2, $maxDepth, $subBudget);
                        $sLen = strlen($subBytes);
                        $entryBytes .= $valTag . ($sLen < 0x80 ? chr($sLen) : self::emit($sLen)) . $subBytes;
                     }

                     $eLen = strlen($entryBytes);
                     $buffer .= $tag . ($eLen < 0x80 ? chr($eLen) : self::emit($eLen)) . $entryBytes;
                     if (strlen($buffer) > $limit) {
                        throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                     }
                  }
               }
               catch (Failure $Error) {
                  if ($utf8Batch !== [] && preg_match('//u', implode("\x00", $utf8Batch)) !== 1) {
                     throw new Failure(Kinds::InvalidUTF8, "Field {$Schema->class}::\${$Entry->property} contains invalid UTF-8.");
                  }

                  throw $Error;
               }
               if ($utf8Batch !== [] && preg_match('//u', implode("\x00", $utf8Batch)) !== 1) {
                  throw new Failure(Kinds::InvalidUTF8, "Field {$Schema->class}::\${$Entry->property} contains invalid UTF-8.");
               }

               continue;
            }

            foreach ($keys as $rawKey) {
               $remaining = $limit - strlen($buffer) - $tagLen - 1;
               if ($remaining < 0) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }

               $mapKey = $keyKind === Entry::KIND_STRING
                  ? (string) $rawKey
                  : ($keyKind === Entry::KIND_BOOL ? ($rawKey === 1) : $rawKey);

               $keyBudget = $remaining - 3;
               $entryBytes = $keyTag . self::write($keyKind, $mapKey, null, false, $Schema->class, $Entry->property, $keyBudget);

               $mapVal = $value[$rawKey];
               if ($valKind === Entry::KIND_MESSAGE) {
                  /** @var class-string<Message> $subClass */
                  /** @var Schema $SubSchema */
                  if ($mapVal instanceof $subClass === false) {
                     throw new Failure(
                        Kinds::InvalidValue,
                        "Map value in {$Schema->class}::\${$Entry->property} must be an instance of {$subClass}."
                     );
                  }
                  $subBudget = $remaining - strlen($entryBytes) - 2;
                  if ($subBudget < 0) {
                     throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                  }
                  $subBytes = ($SubSchema->simple && $mapVal->Unknowns === [] && $SubSchema->scalarUpperBound <= $subBudget)
                     ? self::flatten($mapVal, $SubSchema, $subBudget)
                     : self::serialize($mapVal, $SubSchema, $depth + 2, $maxDepth, $subBudget);
                  $sLen = strlen($subBytes);
                  $entryBytes .= $valTag . ($sLen < 0x80 ? chr($sLen) : self::emit($sLen)) . $subBytes;
               }
               else {
                  $valBudget = $remaining - strlen($entryBytes) - 1;
                  $entryBytes .= $valTag . self::write($valKind, $mapVal, $Entry->class, $Entry->enum, $Schema->class, $Entry->property, $valBudget);
               }

               $eLen = strlen($entryBytes);
               $buffer .= $tag . ($eLen < 0x80 ? chr($eLen) : self::emit($eLen)) . $entryBytes;
               if (strlen($buffer) > $limit) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }

            continue;
         }

         // # Repeated field
         if ($Entry->repeated) {
            if (is_array($value) === false) {
               throw new Failure(
                  Kinds::InvalidValue,
                  "Repeated property {$Schema->class}::\${$Entry->property} must be an array."
               );
            }
            if ($value === []) {
               continue;
            }

            if ($Entry->packed) {
               $buffer .= self::bundle($value, $Entry, $Schema->class, $limit - strlen($buffer));
               if (strlen($buffer) > $limit) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }

               continue;
            }

            if ($Entry->kind === Entry::KIND_MESSAGE) {
               if ($depth + 1 > $maxDepth) {
                  throw new Failure(
                     Kinds::DepthExceeded,
                     "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at {$Schema->class}::\${$Entry->property}."
                  );
               }
               /** @var class-string<Message> $subClass */
               $subClass = $Entry->class;
               $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
               $subSimple = $SubSchema->simple;
               $subBound = $SubSchema->scalarUpperBound;
               $tag = $Entry->tag;
               $tagLen = $Entry->tagLength;

               foreach ($value as $Item) {
                  if ($Item instanceof $subClass === false) {
                     throw new Failure(
                        Kinds::InvalidValue,
                        "Repeated element in {$Schema->class}::\${$Entry->property} must be an instance of {$subClass}."
                     );
                  }
                  $remaining = $limit - strlen($buffer) - $tagLen - 1;
                  if ($remaining < 0) {
                     throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                  }
                  $subBytes = ($subSimple && $Item->Unknowns === [] && $subBound <= $remaining)
                     ? self::flatten($Item, $SubSchema, $remaining)
                     : self::serialize($Item, $SubSchema, $depth + 1, $maxDepth, $remaining);
                  $sLen = strlen($subBytes);
                  $buffer .= $tag . ($sLen < 0x80 ? chr($sLen) : self::emit($sLen)) . $subBytes;
                  if (strlen($buffer) > $limit) {
                     throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                  }
               }

               continue;
            }

            if ($Entry->kind === Entry::KIND_STRING) {
               $tag = $Entry->tag;
               $tagLen = $Entry->tagLength;
               $bufLen = strlen($buffer);
               /** @var list<string> $utf8Batch */
               $utf8Batch = [];

               try {
                  foreach ($value as $item) {
                     if (is_string($item) === false) {
                        throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects string.");
                     }
                     $len = strlen($item);
                     $prefix = $len < 0x80 ? chr($len) : self::emit($len);
                     $add = $tagLen + strlen($prefix) + $len;
                     if ($bufLen + $add > $limit) {
                        throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                     }
                     if ($len > 0) {
                        $utf8Batch[] = $item;
                     }
                     $buffer .= $tag . $prefix . $item;
                     $bufLen += $add;
                  }
               }
               catch (Failure $Error) {
                  if ($utf8Batch !== [] && preg_match('//u', implode("\x00", $utf8Batch)) !== 1) {
                     throw new Failure(Kinds::InvalidUTF8, "Field {$Schema->class}::\${$Entry->property} contains invalid UTF-8.");
                  }

                  throw $Error;
               }
               if ($utf8Batch !== [] && preg_match('//u', implode("\x00", $utf8Batch)) !== 1) {
                  throw new Failure(Kinds::InvalidUTF8, "Field {$Schema->class}::\${$Entry->property} contains invalid UTF-8.");
               }

               continue;
            }

            if ($Entry->kind === Entry::KIND_BYTES) {
               $tag = $Entry->tag;
               $tagLen = $Entry->tagLength;
               $bufLen = strlen($buffer);
               foreach ($value as $item) {
                  if (is_string($item) === false) {
                     throw new Failure(Kinds::InvalidValue, "Field {$Schema->class}::\${$Entry->property} expects string for bytes.");
                  }
                  $len = strlen($item);
                  $prefix = $len < 0x80 ? chr($len) : self::emit($len);
                  $add = $tagLen + strlen($prefix) + $len;
                  if ($bufLen + $add > $limit) {
                     throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
                  }
                  $buffer .= $tag . $prefix . $item;
                  $bufLen += $add;
               }

               continue;
            }

            $tag = $Entry->tag;
            $tagLen = $Entry->tagLength;
            foreach ($value as $item) {
               $remaining = $limit - strlen($buffer) - $tagLen;
               $buffer .= $tag . self::write($Entry->kind, $item, $Entry->class, $Entry->enum, $Schema->class, $Entry->property, $remaining);
               if (strlen($buffer) > $limit) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }

            continue;
         }

         // # Explicit presence (optional or oneof)
         if ($Entry->explicit) {
            if ($value === null) {
               continue;
            }
            if ($Entry->group !== null) {
               if ($groups === null) {
                  $groups = [$Entry->group => true];
               }
               else if (isset($groups[$Entry->group])) {
                  throw new Failure(
                     Kinds::InvalidValue,
                     "Multiple active fields set in oneof group '{$Entry->group}' of {$Schema->class}."
                  );
               }
               else {
                  $groups[$Entry->group] = true;
               }
            }
         }

         // # Singular submessage
         if ($Entry->kind === Entry::KIND_MESSAGE) {
            if ($value === null) {
               continue;
            }
            /** @var class-string<Message> $subClass */
            $subClass = $Entry->class;
            if ($value instanceof $subClass === false) {
               throw new Failure(
                  Kinds::InvalidValue,
                  "Message property {$Schema->class}::\${$Entry->property} must be an instance of {$subClass} or null."
               );
            }
            if ($depth + 1 > $maxDepth) {
               throw new Failure(
                  Kinds::DepthExceeded,
                  "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at {$Schema->class}::\${$Entry->property}."
               );
            }
            $remaining = $limit - strlen($buffer) - $Entry->tagLength - 1;
            if ($remaining < 0) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
            $subBytes = ($SubSchema->simple && $value->Unknowns === [] && $SubSchema->scalarUpperBound <= $remaining)
               ? self::flatten($value, $SubSchema, $remaining)
               : self::serialize($value, $SubSchema, $depth + 1, $maxDepth, $remaining);
            $sLen = strlen($subBytes);
            $buffer .= $Entry->tag . ($sLen < 0x80 ? chr($sLen) : self::emit($sLen)) . $subBytes;
            if (strlen($buffer) > $limit) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }

            continue;
         }

         // # Explicit-presence singular scalar or enum (always emitted when non-null)
         $remaining = $limit - strlen($buffer) - $Entry->tagLength;
         $encoded = self::write($Entry->kind, $value, $Entry->class, $Entry->enum, $Schema->class, $Entry->property, $remaining);
         $buffer .= $Entry->tag . $encoded;
         if (strlen($buffer) > $limit) {
            throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
         }
      }

      // @@ Re-emit captured unknown fields verbatim in wire order
      if ($Message->Unknowns !== []) {
         /** @var array<int|string,mixed> $unknowns */
         $unknowns = $Message->Unknowns;
         foreach ($unknowns as $Unknown) {
            if ($Unknown instanceof Unknown === false) {
               throw new Failure(
                  Kinds::InvalidValue,
                  "{$Schema->class}::\$Unknowns must contain only " . Unknown::class . ' instances.'
               );
            }

            $rawTag = self::emit(($Unknown->number << 3) | $Unknown->wire);
            if ($Unknown->wire === 2) {
               $payload = (string) $Unknown->value;
               $lenBytes = self::emit(strlen($payload));
               if (strlen($buffer) + strlen($rawTag) + strlen($lenBytes) + strlen($payload) > $limit) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
               $buffer .= $rawTag . $lenBytes . $payload;

               continue;
            }

            $rawVal = $Unknown->wire === 0
               ? self::emit((int) $Unknown->value)
               : (string) $Unknown->value;

            $buffer .= $rawTag . $rawVal;
            if (strlen($buffer) > $limit) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
         }
      }

      // :
      return $buffer;
   }

   /**
    * Encode a non-empty packed repeated scalar/enum field (`tag + length + payload`)
    * with hoisted kind dispatch, bulk fixed-width `pack()` and inlined varints.
    *
    * @param array<int|string,mixed> $value Non-empty list of elements.
    * @param Entry $Entry Packed repeated entry descriptor.
    * @param string $owner Owning message class name.
    * @param int $remaining Remaining output bytes available for `tag + len + payload`.
    *
    * @return string
    */
   private static function bundle (
      #[SensitiveParameter]
      array $value,
      Entry $Entry,
      string $owner,
      int $remaining,
   ): string
   {
      $budget = $remaining - $Entry->packTagLength - 1;
      if ($budget < 0) {
         throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
      }

      $count = count($value);
      $packed = '';

      switch ($Entry->kind) {
         case Entry::KIND_DOUBLE:
            if ($count * 8 > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            foreach ($value as $item) {
               if (is_float($item) === false && is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects float for double.");
               }
            }
            $packed = pack('e*', ...(array_is_list($value) ? $value : array_values($value)));
            break;

         case Entry::KIND_FLOAT:
            if ($count * 4 > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            foreach ($value as $item) {
               if (is_float($item) === false && is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects float for float.");
               }
            }
            $packed = pack('g*', ...(array_is_list($value) ? $value : array_values($value)));
            break;

         case Entry::KIND_FIXED32:
            if ($count * 4 > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for fixed32.");
               }
               if ($item < 0 || $item > self::UINT32_MAX) {
                  throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$Entry->property} fixed32 value {$item} out of range.");
               }
            }
            $packed = pack('V*', ...(array_is_list($value) ? $value : array_values($value)));
            break;

         case Entry::KIND_SFIXED32:
            if ($count * 4 > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for sfixed32.");
               }
               if ($item < self::INT32_MIN || $item > self::INT32_MAX) {
                  throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$Entry->property} sfixed32 value {$item} out of range.");
               }
            }
            $packed = pack('V*', ...(array_is_list($value) ? $value : array_values($value)));
            break;

         case Entry::KIND_FIXED64:
            if ($count * 8 > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            /** @var list<int> $bits */
            $bits = [];
            foreach ($value as $item) {
               if (is_int($item) === false && is_string($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int|string for fixed64.");
               }
               $bits[] = Unsigned::encode($item);
            }
            $packed = pack('P*', ...$bits);
            break;

         case Entry::KIND_SFIXED64:
            if ($count * 8 > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for sfixed64.");
               }
            }
            $packed = pack('P*', ...(array_is_list($value) ? $value : array_values($value)));
            break;

         case Entry::KIND_BOOL:
            if ($count > $budget) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            foreach ($value as $item) {
               if (is_bool($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects bool.");
               }
               $packed .= $item ? "\x01" : "\x00";
            }
            break;

         case Entry::KIND_INT32:
            $checkEach = $count * 10 > $budget;
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for int32.");
               }
               if ($item >= 0 && $item < 0x80) {
                  $packed .= chr($item);
               }
               else if ($item >= 0x80 && $item < 0x4000) {
                  $packed .= chr(($item & 0x7F) | 0x80) . chr($item >> 7);
               }
               else {
                  if ($item < self::INT32_MIN || $item > self::INT32_MAX) {
                     throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$Entry->property} int32 value {$item} out of range.");
                  }
                  $packed .= self::emit($item);
               }
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;

         case Entry::KIND_INT64:
            $checkEach = $count * 10 > $budget;
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for int64.");
               }
               if ($item >= 0 && $item < 0x80) {
                  $packed .= chr($item);
               }
               else if ($item >= 0x80 && $item < 0x4000) {
                  $packed .= chr(($item & 0x7F) | 0x80) . chr($item >> 7);
               }
               else {
                  $packed .= self::emit($item);
               }
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;

         case Entry::KIND_UINT32:
            $checkEach = $count * 5 > $budget;
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for uint32.");
               }
               if ($item >= 0 && $item < 0x80) {
                  $packed .= chr($item);
               }
               else if ($item >= 0x80 && $item < 0x4000) {
                  $packed .= chr(($item & 0x7F) | 0x80) . chr($item >> 7);
               }
               else {
                  if ($item < 0 || $item > self::UINT32_MAX) {
                     throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$Entry->property} uint32 value {$item} out of range.");
                  }
                  $packed .= self::emit($item);
               }
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;

         case Entry::KIND_UINT64:
            $checkEach = $count * 10 > $budget;
            foreach ($value as $item) {
               if (is_int($item)) {
                  if ($item >= 0 && $item < 0x80) {
                     $packed .= chr($item);
                  }
                  else if ($item >= 0x80 && $item < 0x4000) {
                     $packed .= chr(($item & 0x7F) | 0x80) . chr($item >> 7);
                  }
                  else {
                     if ($item < 0) {
                        throw new Failure(Kinds::IntegerOverflow, "Unsigned 64-bit integer cannot be negative: {$item}.");
                     }
                     $packed .= self::emit($item);
                  }
               }
               else if (is_string($item)) {
                  $packed .= self::emit(Unsigned::encode($item));
               }
               else {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int|string for uint64.");
               }
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;

         case Entry::KIND_SINT32:
            $checkEach = $count * 5 > $budget;
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for sint32.");
               }
               if ($item < self::INT32_MIN || $item > self::INT32_MAX) {
                  throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$Entry->property} sint32 value {$item} out of range.");
               }
               $zz = (($item << 1) ^ ($item >> 31)) & self::UINT32_MAX;
               $packed .= $zz < 0x80 ? chr($zz) : ($zz < 0x4000 ? chr(($zz & 0x7F) | 0x80) . chr($zz >> 7) : self::emit($zz));
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;

         case Entry::KIND_SINT64:
            $checkEach = $count * 10 > $budget;
            foreach ($value as $item) {
               if (is_int($item) === false) {
                  throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$Entry->property} expects int for sint64.");
               }
               $zz = ($item << 1) ^ ($item >> 63);
               $packed .= ($zz >= 0 && $zz < 0x80) ? chr($zz) : self::emit($zz);
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;

         default:
            $checkEach = $count * 10 > $budget;
            foreach ($value as $item) {
               $packed .= self::write($Entry->kind, $item, $Entry->class, $Entry->enum, $owner, $Entry->property, $budget - strlen($packed));
               if ($checkEach && strlen($packed) > $budget) {
                  throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
               }
            }
            break;
      }

      $pLen = strlen($packed);

      // :
      return $Entry->packTag . ($pLen < 0x80 ? chr($pLen) : self::emit($pLen)) . $packed;
   }

   /**
    * Parse wire bytes in slice `[$offset, $end)` into `$Message`.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Slice start byte offset (inclusive).
    * @param int $end Slice end byte offset (exclusive).
    * @param Message $Message Target message instance (merges into existing state).
    * @param Schema $Schema Compiled schema for `$Message`.
    * @param int $depth Current nesting depth (`0` for root).
    * @param int $maxDepth Maximum allowed nesting depth.
    * @param int $elements Running decoded-element counter across the whole decode.
    * @param int $maxElements Maximum allowed total decoded elements.
    *
    * @return void
    */
   private static function parse (
      #[SensitiveParameter] string $bytes,
      int $offset,
      int $end,
      #[SensitiveParameter] Message $Message,
      Schema $Schema,
      int $depth,
      int $maxDepth,
      int &$elements,
      int $maxElements,
   ): void
   {
      $FastTags = $Schema->FastTags;
      $PackTags = $Schema->PackTags;
      $RunTags = $Schema->RunTags;
      $Entries = $Schema->Entries;

      // @@
      while ($offset < $end) {
         if (++$elements > $maxElements) {
            throw new Failure(
               Kinds::ElementsExceeded,
               "Protobuf decoded element count exceeded maxElements ({$maxElements})."
            );
         }

         $first = ord($bytes[$offset]);
         if ($first < 0x80) {
            $offset++;

            // ?: Direct 1-byte tag dispatch for fields #1..#15
            $FastEntry = $FastTags[$first] ?? null;
            if ($FastEntry !== null) {
               $Message->{$FastEntry->property} = self::read($bytes, $offset, $end, $FastEntry->kind, $FastEntry->class, $FastEntry->enum, $FastEntry->open);

               continue;
            }

            $PackEntry = $PackTags[$first] ?? null;
            if ($PackEntry !== null) {
               $packLength = self::measure($bytes, $offset, $end);
               $packEnd = $offset + $packLength;
               self::unpack($bytes, $offset, $packEnd, $Message, $PackEntry, $elements, $maxElements);
               $offset = $packEnd;

               continue;
            }

            $RunEntry = $RunTags[$first] ?? null;
            if ($RunEntry !== null) {
               if ($RunEntry->map) {
                  self::populate($bytes, $offset, $end, $first, $Message, $RunEntry, $Schema->class, $depth, $maxDepth, $elements, $maxElements);

                  continue;
               }
               if ($RunEntry->kind === Entry::KIND_STRING || $RunEntry->kind === Entry::KIND_BYTES) {
                  self::gather($bytes, $offset, $end, $first, $Message, $RunEntry, $elements, $maxElements);

                  continue;
               }
               if ($RunEntry->kind === Entry::KIND_MESSAGE) {
                  self::assemble($bytes, $offset, $end, $first, $Message, $RunEntry, $Schema->class, $depth, $maxDepth, $elements, $maxElements);

                  continue;
               }
            }

            $tag = $first;
         }
         else {
            $tag = self::scan($bytes, $offset, $end);
            if ($tag < 0 || $tag > self::UINT32_MAX) {
               throw new Failure(
                  Kinds::InvalidFieldNumber,
                  'Protobuf field tag exceeds unsigned 32-bit range.'
               );
            }
         }

         $fieldNumber = $tag >> 3;
         $wireType = $tag & 0x07;

         if ($fieldNumber === 0) {
            throw new Failure(Kinds::InvalidFieldNumber, 'Protobuf field number 0 is invalid.');
         }
         if ($wireType !== 0 && $wireType !== 1 && $wireType !== 2 && $wireType !== 5) {
            throw new Failure(
               Kinds::UnsupportedWireType,
               "Unsupported protobuf wire type {$wireType} on field #{$fieldNumber}."
            );
         }

         // # Unknown field number
         $Entry = $Entries[$fieldNumber] ?? null;
         if ($Entry === null) {
            $Message->Unknowns[] = self::capture($bytes, $offset, $end, $fieldNumber, $wireType);

            continue;
         }

         // # Map field (length-delimited entry message)
         if ($Entry->map) {
            if ($wireType !== 2) {
               $Message->Unknowns[] = self::capture($bytes, $offset, $end, $fieldNumber, $wireType);

               continue;
            }
            if ($depth + 1 > $maxDepth || ($Entry->kind === Entry::KIND_MESSAGE && $depth + 2 > $maxDepth)) {
               throw new Failure(
                  Kinds::DepthExceeded,
                  "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at map {$Schema->class}::\${$Entry->property}."
               );
            }

            $entryLength = self::measure($bytes, $offset, $end);
            $entryEnd = $offset + $entryLength;
            self::map($bytes, $offset, $entryEnd, $Message, $Entry, $depth + 1, $maxDepth, $elements, $maxElements);
            $offset = $entryEnd;

            continue;
         }

         // # Repeated field (accepts BOTH packed wire 2 AND unpacked native wire)
         if ($Entry->repeated) {
            if ($Entry->pack && $wireType === 2) {
               $packLength = self::measure($bytes, $offset, $end);
               $packEnd = $offset + $packLength;
               self::unpack($bytes, $offset, $packEnd, $Message, $Entry, $elements, $maxElements);
               $offset = $packEnd;

               continue;
            }

            if ($wireType !== $Entry->wire) {
               $Message->Unknowns[] = self::capture($bytes, $offset, $end, $fieldNumber, $wireType);

               continue;
            }

            if ($Entry->kind === Entry::KIND_MESSAGE) {
               if ($depth + 1 > $maxDepth) {
                  throw new Failure(
                     Kinds::DepthExceeded,
                     "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at {$Schema->class}::\${$Entry->property}."
                  );
               }
               $subLength = self::measure($bytes, $offset, $end);
               $subEnd = $offset + $subLength;
               /** @var class-string<Message> $subClass */
               $subClass = $Entry->class;
               $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
               $SubMessage = new $subClass();
               if ($subLength > 0) {
                  if ($SubSchema->simple) {
                     self::skim($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $elements, $maxElements);
                  }
                  else {
                     self::parse($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $depth + 1, $maxDepth, $elements, $maxElements);
                  }
               }
               $offset = $subEnd;

               /** @var array<int,mixed> $list */
               $list = $Message->{$Entry->property};
               $Message->{$Entry->property} = [];
               $list[] = $SubMessage;
               $Message->{$Entry->property} = $list;
               unset($list);

               continue;
            }

            $item = self::read($bytes, $offset, $end, $Entry->kind, $Entry->class, $Entry->enum, $Entry->open);
            /** @var array<int,mixed> $list */
            $list = $Message->{$Entry->property};
            $Message->{$Entry->property} = [];
            $list[] = $item;
            $Message->{$Entry->property} = $list;
            unset($list);

            continue;
         }

         // # Singular field with mismatched wire type -> preserve as unknown (proto3 conformance)
         if ($wireType !== $Entry->wire) {
            $Message->Unknowns[] = self::capture($bytes, $offset, $end, $fieldNumber, $wireType);

            continue;
         }

         // # Clear other members of the same oneof group before setting this field
         if ($Entry->group !== null) {
            foreach ($Schema->Groups[$Entry->group] as $Other) {
               if ($Other->number !== $Entry->number) {
                  $Message->{$Other->property} = null;
               }
            }
         }

         // # Singular submessage (merge into existing instance if already present!)
         if ($Entry->kind === Entry::KIND_MESSAGE) {
            if ($depth + 1 > $maxDepth) {
               throw new Failure(
                  Kinds::DepthExceeded,
                  "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at {$Schema->class}::\${$Entry->property}."
               );
            }
            $subLength = self::measure($bytes, $offset, $end);
            $subEnd = $offset + $subLength;
            /** @var class-string<Message> $subClass */
            $subClass = $Entry->class;
            $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
            $Existing = $Message->{$Entry->property};
            $SubMessage = $Existing instanceof $subClass ? $Existing : new $subClass();
            if ($subLength > 0) {
               if ($SubSchema->simple) {
                  self::skim($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $elements, $maxElements);
               }
               else {
                  self::parse($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $depth + 1, $maxDepth, $elements, $maxElements);
               }
            }
            $offset = $subEnd;
            $Message->{$Entry->property} = $SubMessage;

            continue;
         }

         // # Singular scalar or enum (last occurrence wins)
         $Message->{$Entry->property} = self::read($bytes, $offset, $end, $Entry->kind, $Entry->class, $Entry->enum, $Entry->open);
      }
   }

   /**
    * Decode a contiguous run of 1-byte tagged repeated `String` or `Bytes`
    * elements, detaching `$list` once and batching UTF-8 checks (preserving
    * `InvalidUTF8` error precedence over later errors).
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Byte offset immediately after the first tag byte.
    * @param int $end Slice end byte offset.
    * @param int $tagByte Single-byte tag identifying this repeated field.
    * @param Message $Message Target message instance.
    * @param Entry $Entry Repeated string or bytes descriptor.
    * @param int $elements Running decoded-element counter.
    * @param int $maxElements Maximum allowed decoded elements.
    *
    * @return void
    */
   private static function gather (
      #[SensitiveParameter] string $bytes,
      int &$offset,
      int $end,
      int $tagByte,
      #[SensitiveParameter] Message $Message,
      Entry $Entry,
      int &$elements,
      int $maxElements,
   ): void
   {
      $checkUtf8 = $Entry->kind === Entry::KIND_STRING;
      /** @var array<int,mixed> $list */
      $list = $Message->{$Entry->property};
      $Message->{$Entry->property} = [];
      /** @var list<string> $utf8Run */
      $utf8Run = [];

      try {
         // @@
         while (true) {
            if ($offset >= $end) {
               throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf string/bytes.');
            }

            $len = ord($bytes[$offset]);
            if ($len < 0x80) {
               $offset++;
               if ($len > $end - $offset) {
                  throw new Failure(
                     Kinds::Truncated,
                     "Protobuf length-delimited payload ({$len} bytes) exceeds remaining buffer."
                  );
               }
            }
            else {
               $len = self::measure($bytes, $offset, $end);
            }

            if ($len === 0) {
               $list[] = '';
            }
            else {
               $str = substr($bytes, $offset, $len);
               $offset += $len;
               $list[] = $str;
               if ($checkUtf8) {
                  $utf8Run[] = $str;
               }
            }

            if ($offset >= $end || ord($bytes[$offset]) !== $tagByte) {
               break;
            }
            if (++$elements > $maxElements) {
               throw new Failure(
                  Kinds::ElementsExceeded,
                  "Protobuf decoded element count exceeded maxElements ({$maxElements})."
               );
            }
            $offset++;
         }
      }
      catch (Failure $Error) {
         if ($utf8Run !== [] && preg_match('//u', implode("\x00", $utf8Run)) !== 1) {
            throw new Failure(Kinds::InvalidUTF8, 'Protobuf string field contains invalid UTF-8.');
         }

         throw $Error;
      }

      if ($utf8Run !== [] && preg_match('//u', implode("\x00", $utf8Run)) !== 1) {
         throw new Failure(Kinds::InvalidUTF8, 'Protobuf string field contains invalid UTF-8.');
      }

      $Message->{$Entry->property} = $list;
      unset($list);
   }

   /**
    * Decode a contiguous run of 1-byte tagged repeated `Message` elements,
    * hoisting `Schema::compile()` and detaching `$list` once per run.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Byte offset immediately after the first tag byte.
    * @param int $end Slice end byte offset.
    * @param int $tagByte Single-byte tag identifying this repeated field.
    * @param Message $Message Target message instance.
    * @param Entry $Entry Repeated message descriptor.
    * @param string $owner Owning message class name.
    * @param int $depth Current nesting depth.
    * @param int $maxDepth Maximum allowed nesting depth.
    * @param int $elements Running decoded-element counter.
    * @param int $maxElements Maximum allowed decoded elements.
    *
    * @return void
    */
   private static function assemble (
      #[SensitiveParameter] string $bytes,
      int &$offset,
      int $end,
      int $tagByte,
      #[SensitiveParameter] Message $Message,
      Entry $Entry,
      string $owner,
      int $depth,
      int $maxDepth,
      int &$elements,
      int $maxElements,
   ): void
   {
      if ($depth + 1 > $maxDepth) {
         throw new Failure(
            Kinds::DepthExceeded,
            "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at {$owner}::\${$Entry->property}."
         );
      }

      /** @var class-string<Message> $subClass */
      $subClass = $Entry->class;
      $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
      $subSimple = $SubSchema->simple;

      /** @var array<int,mixed> $list */
      $list = $Message->{$Entry->property};
      $Message->{$Entry->property} = [];

      // @@
      while (true) {
         if ($offset >= $end) {
            throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf submessage.');
         }

         $subLength = ord($bytes[$offset]);
         if ($subLength < 0x80) {
            $offset++;
            if ($subLength > $end - $offset) {
               throw new Failure(
                  Kinds::Truncated,
                  "Protobuf length-delimited payload ({$subLength} bytes) exceeds remaining buffer."
               );
            }
         }
         else {
            $subLength = self::measure($bytes, $offset, $end);
         }

         $subEnd = $offset + $subLength;
         $SubMessage = new $subClass();
         if ($subLength > 0) {
            if ($subSimple) {
               self::skim($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $elements, $maxElements);
            }
            else {
               self::parse($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $depth + 1, $maxDepth, $elements, $maxElements);
            }
         }
         $offset = $subEnd;
         $list[] = $SubMessage;

         if ($offset >= $end || ord($bytes[$offset]) !== $tagByte) {
            break;
         }
         if (++$elements > $maxElements) {
            throw new Failure(
               Kinds::ElementsExceeded,
               "Protobuf decoded element count exceeded maxElements ({$maxElements})."
            );
         }
         $offset++;
      }

      $Message->{$Entry->property} = $list;
      unset($list);
   }

   /**
    * Decode a contiguous run of 1-byte tagged map entries, detaching `$map`
    * once per run, fast-pathing canonical `key = 1` + `value = 2` string-keyed
    * entries and falling back to `self::map()` for non-canonical entries.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Byte offset immediately after the first map tag byte.
    * @param int $end Slice end byte offset.
    * @param int $tagByte Single-byte map tag.
    * @param Message $Message Owning message instance.
    * @param Entry $Entry Compiled map entry descriptor.
    * @param string $owner Owning message class name.
    * @param int $depth Parent message nesting depth.
    * @param int $maxDepth Maximum allowed nesting depth.
    * @param int $elements Running decoded-element counter.
    * @param int $maxElements Maximum allowed decoded elements.
    *
    * @return void
    */
   private static function populate (
      #[SensitiveParameter] string $bytes,
      int &$offset,
      int $end,
      int $tagByte,
      #[SensitiveParameter] Message $Message,
      Entry $Entry,
      string $owner,
      int $depth,
      int $maxDepth,
      int &$elements,
      int $maxElements,
   ): void
   {
      if ($depth + 1 > $maxDepth) {
         throw new Failure(
            Kinds::DepthExceeded,
            "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at map {$owner}::\${$Entry->property}."
         );
      }

      $keyTagByte = $Entry->keyTagByte;
      $valTagByte = $Entry->valTagByte;
      $keyKind = $Entry->keyKind;
      $valKind = $Entry->kind;

      /** @var null|class-string<Message> $subClass */
      $subClass = null;
      /** @var null|Schema $SubSchema */
      $SubSchema = null;
      $subSimple = false;
      if ($valKind === Entry::KIND_MESSAGE) {
         if ($depth + 2 > $maxDepth) {
            throw new Failure(
               Kinds::DepthExceeded,
               "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at map value \${$Entry->property}."
            );
         }
         /** @var class-string<Message> $subClass */
         $subClass = $Entry->class;
         $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
         $subSimple = $SubSchema->simple;
      }

      /** @var array<int|string,mixed> $map */
      $map = $Message->{$Entry->property};
      $Message->{$Entry->property} = [];
      /** @var list<string> $utf8Run */
      $utf8Run = [];

      try {
         // @@
         while (true) {
            if ($offset >= $end) {
               throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf map entry.');
            }

            $eLen = ord($bytes[$offset]);
            if ($eLen < 0x80) {
               $offset++;
               if ($eLen > $end - $offset) {
                  throw new Failure(
                     Kinds::Truncated,
                     "Protobuf length-delimited payload ({$eLen} bytes) exceeds remaining buffer."
                  );
               }
            }
            else {
               $eLen = self::measure($bytes, $offset, $end);
            }
            $eEnd = $offset + $eLen;

            $handled = false;
            $savedElements = $elements;

            if ($keyKind === Entry::KIND_STRING
               && ($valKind === Entry::KIND_INT64 || $valKind === Entry::KIND_INT32
                  || $valKind === Entry::KIND_STRING || $valKind === Entry::KIND_MESSAGE)
               && $offset < $eEnd
               && ord($bytes[$offset]) === $keyTagByte
            ) {
               if (++$elements > $maxElements) {
                  throw new Failure(
                     Kinds::ElementsExceeded,
                     "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                  );
               }

               $kPos = $offset + 1;
               if ($kPos < $eEnd) {
                  $kb = ord($bytes[$kPos]);
                  if ($kb < 0x80) {
                     $kPos++;
                     $kLen = $kb;
                     if ($kLen > $eEnd - $kPos) {
                        throw new Failure(
                           Kinds::Truncated,
                           "Protobuf length-delimited payload ({$kLen} bytes) exceeds remaining buffer."
                        );
                     }
                  }
                  else {
                     $kLen = self::measure($bytes, $kPos, $eEnd);
                  }

                  $kVal = $kLen === 0 ? '' : substr($bytes, $kPos, $kLen);
                  $kPos += $kLen;
                  if ($kLen > 0) {
                     $utf8Run[] = $kVal;
                  }

                  if ($kPos < $eEnd && ord($bytes[$kPos]) === $valTagByte) {
                     if (++$elements > $maxElements) {
                        throw new Failure(
                           Kinds::ElementsExceeded,
                           "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                        );
                     }

                     $vPos = $kPos + 1;
                     if ($valKind === Entry::KIND_INT64 && $vPos < $eEnd) {
                        $vb = ord($bytes[$vPos]);
                        if ($vb < 0x80) {
                           $vPos++;
                           $vVal = $vb;
                        }
                        else if ($vPos + 1 < $eEnd && ($vb2 = ord($bytes[$vPos + 1])) < 0x80) {
                           $vPos += 2;
                           $vVal = ($vb & 0x7F) | ($vb2 << 7);
                        }
                        else {
                           $vVal = self::scan($bytes, $vPos, $eEnd);
                        }

                        if ($vPos === $eEnd) {
                           $map[$kVal] = $vVal;
                           $offset = $eEnd;
                           $handled = true;
                        }
                     }
                     else if ($valKind === Entry::KIND_INT32 && $vPos < $eEnd) {
                        $vb = ord($bytes[$vPos]);
                        if ($vb < 0x80) {
                           $vPos++;
                           $vVal = $vb;
                        }
                        else if ($vPos + 1 < $eEnd && ($vb2 = ord($bytes[$vPos + 1])) < 0x80) {
                           $vPos += 2;
                           $vVal = ($vb & 0x7F) | ($vb2 << 7);
                        }
                        else {
                           $raw = self::scan($bytes, $vPos, $eEnd) & self::UINT32_MAX;
                           $vVal = $raw >= 0x80000000 ? $raw - 0x100000000 : $raw;
                        }

                        if ($vPos === $eEnd) {
                           $map[$kVal] = $vVal;
                           $offset = $eEnd;
                           $handled = true;
                        }
                     }
                     else if ($valKind === Entry::KIND_STRING && $vPos < $eEnd) {
                        $vb = ord($bytes[$vPos]);
                        if ($vb < 0x80) {
                           $vPos++;
                           $vLen = $vb;
                           if ($vLen > $eEnd - $vPos) {
                              throw new Failure(
                                 Kinds::Truncated,
                                 "Protobuf length-delimited payload ({$vLen} bytes) exceeds remaining buffer."
                              );
                           }
                        }
                        else {
                           $vLen = self::measure($bytes, $vPos, $eEnd);
                        }

                        if ($vPos + $vLen === $eEnd) {
                           $vVal = $vLen === 0 ? '' : substr($bytes, $vPos, $vLen);
                           if ($vLen > 0) {
                              $utf8Run[] = $vVal;
                           }
                           $map[$kVal] = $vVal;
                           $offset = $eEnd;
                           $handled = true;
                        }
                     }
                     else if ($valKind === Entry::KIND_MESSAGE && $vPos < $eEnd) {
                        $sb = ord($bytes[$vPos]);
                        if ($sb < 0x80) {
                           $vPos++;
                           $sLen = $sb;
                           if ($sLen > $eEnd - $vPos) {
                              throw new Failure(
                                 Kinds::Truncated,
                                 "Protobuf length-delimited payload ({$sLen} bytes) exceeds remaining buffer."
                              );
                           }
                        }
                        else {
                           $sLen = self::measure($bytes, $vPos, $eEnd);
                        }

                        if ($vPos + $sLen === $eEnd) {
                           /** @var class-string<Message> $subClass */
                           /** @var Schema $SubSchema */
                           $SubMessage = new $subClass();
                           if ($sLen > 0) {
                              if ($subSimple) {
                                 self::skim($bytes, $vPos, $eEnd, $SubMessage, $SubSchema, $elements, $maxElements);
                              }
                              else {
                                 self::parse($bytes, $vPos, $eEnd, $SubMessage, $SubSchema, $depth + 2, $maxDepth, $elements, $maxElements);
                              }
                           }
                           $map[$kVal] = $SubMessage;
                           $offset = $eEnd;
                           $handled = true;
                        }
                     }
                  }
               }
            }

            if ($handled === false) {
               $elements = $savedElements;
               $Message->{$Entry->property} = $map;
               unset($map);
               self::map($bytes, $offset, $eEnd, $Message, $Entry, $depth + 1, $maxDepth, $elements, $maxElements);
               /** @var array<int|string,mixed> $map */
               $map = $Message->{$Entry->property};
               $Message->{$Entry->property} = [];
               $offset = $eEnd;
            }

            if ($offset >= $end || ord($bytes[$offset]) !== $tagByte) {
               break;
            }
            if (++$elements > $maxElements) {
               throw new Failure(
                  Kinds::ElementsExceeded,
                  "Protobuf decoded element count exceeded maxElements ({$maxElements})."
               );
            }
            $offset++;
         }
      }
      catch (Failure $Error) {
         if ($utf8Run !== [] && preg_match('//u', implode("\x00", $utf8Run)) !== 1) {
            throw new Failure(Kinds::InvalidUTF8, 'Protobuf string field contains invalid UTF-8.');
         }

         throw $Error;
      }

      if ($utf8Run !== [] && preg_match('//u', implode("\x00", $utf8Run)) !== 1) {
         throw new Failure(Kinds::InvalidUTF8, 'Protobuf string field contains invalid UTF-8.');
      }

      $Message->{$Entry->property} = $map;
      unset($map);
   }

   /**
    * Decode a single length-delimited map entry (`key = 1`, `value = 2`).
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Entry start byte offset.
    * @param int $end Entry end byte offset.
    * @param Message $Message Owning message instance.
    * @param Entry $Entry Compiled map entry descriptor.
    * @param int $depth Map-entry nesting depth (`parent depth + 1`).
    * @param int $maxDepth Maximum allowed depth.
    * @param int $elements Running decoded-element counter.
    * @param int $maxElements Maximum allowed decoded elements.
    *
    * @return void
    */
   private static function map (
      #[SensitiveParameter] string $bytes,
      int $offset,
      int $end,
      #[SensitiveParameter] Message $Message,
      Entry $Entry,
      int $depth,
      int $maxDepth,
      int &$elements,
      int $maxElements,
   ): void
   {
      $keyKind = $Entry->keyKind;
      $keyWire = $Entry->keyWire;
      $valWire = $Entry->valWire;

      $key = self::resolve($keyKind, null, false, false);
      $value = $Entry->kind === Entry::KIND_MESSAGE
         ? null
         : self::resolve($Entry->kind, $Entry->class, $Entry->enum, $Entry->open);

      // @@
      while ($offset < $end) {
         if (++$elements > $maxElements) {
            throw new Failure(
               Kinds::ElementsExceeded,
               "Protobuf decoded element count exceeded maxElements ({$maxElements})."
            );
         }

         $tag = self::scan($bytes, $offset, $end);
         if ($tag < 0 || $tag > self::UINT32_MAX) {
            throw new Failure(
               Kinds::InvalidFieldNumber,
               'Protobuf map entry tag exceeds unsigned 32-bit range.'
            );
         }

         $fieldNumber = $tag >> 3;
         $wireType = $tag & 0x07;

         if ($fieldNumber === 0) {
            throw new Failure(Kinds::InvalidFieldNumber, 'Protobuf map entry field number 0 is invalid.');
         }
         if ($wireType !== 0 && $wireType !== 1 && $wireType !== 2 && $wireType !== 5) {
            throw new Failure(
               Kinds::UnsupportedWireType,
               "Unsupported protobuf wire type {$wireType} inside map entry."
            );
         }

         if ($fieldNumber === 1 && $wireType === $keyWire) {
            $key = self::read($bytes, $offset, $end, $keyKind, null, false, false);

            continue;
         }

         if ($fieldNumber === 2 && $wireType === $valWire) {
            if ($Entry->kind === Entry::KIND_MESSAGE) {
               if ($depth + 1 > $maxDepth) {
                  throw new Failure(
                     Kinds::DepthExceeded,
                     "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at map value \${$Entry->property}."
                  );
               }
               $subLength = self::measure($bytes, $offset, $end);
               $subEnd = $offset + $subLength;
               /** @var class-string<Message> $subClass */
               $subClass = $Entry->class;
               $SubSchema = self::$Schemas[$subClass] ?? (self::$Schemas[$subClass] = Schema::compile($subClass));
               $SubMessage = $value instanceof $subClass ? $value : new $subClass();
               if ($subLength > 0) {
                  if ($SubSchema->simple) {
                     self::skim($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $elements, $maxElements);
                  }
                  else {
                     self::parse($bytes, $offset, $subEnd, $SubMessage, $SubSchema, $depth + 1, $maxDepth, $elements, $maxElements);
                  }
               }
               $offset = $subEnd;
               $value = $SubMessage;

               continue;
            }

            $value = self::read($bytes, $offset, $end, $Entry->kind, $Entry->class, $Entry->enum, $Entry->open);

            continue;
         }

         // @ Unknown field or mismatched wire type inside map entry is skipped (per proto3 spec)
         self::skip($bytes, $offset, $end, $wireType);
      }

      if ($Entry->kind === Entry::KIND_MESSAGE && $value === null) {
         if ($depth + 1 > $maxDepth) {
            throw new Failure(
               Kinds::DepthExceeded,
               "Protobuf nesting depth exceeded maxDepth ({$maxDepth}) at map value \${$Entry->property}."
            );
         }
         /** @var class-string<Message> $subClass */
         $subClass = $Entry->class;
         self::$Schemas[$subClass] ??= Schema::compile($subClass);
         $SubMessage = new $subClass();
         $value = $SubMessage;
      }

      $phpKey = match (true) {
         $keyKind === Entry::KIND_BOOL => $key ? 1 : 0,
         is_int($key) || is_string($key) => $key,
         default => 0,
      };

      /** @var array<int|string,mixed> $map */
      $map = $Message->{$Entry->property};
      $Message->{$Entry->property} = [];
      $map[$phpKey] = $value;
      $Message->{$Entry->property} = $map;
      unset($map);
   }

   /**
    * Decode a packed repeated scalar payload in slice `[$offset, $end)`.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Packed slice start.
    * @param int $end Packed slice end.
    * @param Message $Message Target message instance.
    * @param Entry $Entry Repeated entry descriptor.
    * @param int $elements Running decoded-element counter.
    * @param int $maxElements Maximum allowed decoded elements.
    *
    * @return void
    */
   private static function unpack (
      #[SensitiveParameter] string $bytes,
      int $offset,
      int $end,
      #[SensitiveParameter] Message $Message,
      Entry $Entry,
      int &$elements,
      int $maxElements,
   ): void
   {
      $length = $end - $offset;
      if ($length === 0) {
         return;
      }

      // ? Fixed-width 32-bit packed fields: bulk unpack() + linear in-place append
      if ($Entry->wire === 5) {
         if (($length % 4) !== 0) {
            throw new Failure(
               Kinds::InvalidPacked,
               "Packed 32-bit field #{$Entry->number} byte length ({$length}) is not a multiple of 4."
            );
         }
         $count = intdiv($length, 4);
         if ($elements + ($count - 1) > $maxElements) {
            throw new Failure(
               Kinds::ElementsExceeded,
               "Protobuf decoded element count exceeded maxElements ({$maxElements})."
            );
         }
         $elements += ($count - 1);

         $format = $Entry->kind === Entry::KIND_FLOAT ? "g{$count}" : "V{$count}";
         $unpacked = unpack($format, $bytes, $offset);
         if ($unpacked === false) {
            throw new Failure(Kinds::Truncated, 'Failed to unpack 32-bit packed field.');
         }

         if ($Entry->kind === Entry::KIND_SFIXED32) {
            foreach ($unpacked as $idx => $val) {
               /** @var int $val */
               if ($val >= 0x80000000) {
                  $unpacked[$idx] = $val - 0x100000000;
               }
            }
         }

         /** @var array<int,mixed> $list */
         $list = $Message->{$Entry->property};
         if ($list === []) {
            $Message->{$Entry->property} = array_values($unpacked);
         }
         else {
            $Message->{$Entry->property} = [];
            foreach ($unpacked as $item) {
               $list[] = $item;
            }
            $Message->{$Entry->property} = $list;
            unset($list);
         }

         return;
      }

      // ? Fixed-width 64-bit packed fields: bulk unpack() + linear in-place append
      if ($Entry->wire === 1) {
         if (($length % 8) !== 0) {
            throw new Failure(
               Kinds::InvalidPacked,
               "Packed 64-bit field #{$Entry->number} byte length ({$length}) is not a multiple of 8."
            );
         }
         $count = intdiv($length, 8);
         if ($elements + ($count - 1) > $maxElements) {
            throw new Failure(
               Kinds::ElementsExceeded,
               "Protobuf decoded element count exceeded maxElements ({$maxElements})."
            );
         }
         $elements += ($count - 1);

         $format = $Entry->kind === Entry::KIND_DOUBLE ? "e{$count}" : "P{$count}";
         $unpacked = unpack($format, $bytes, $offset);
         if ($unpacked === false) {
            throw new Failure(Kinds::Truncated, 'Failed to unpack 64-bit packed field.');
         }

         if ($Entry->kind === Entry::KIND_FIXED64) {
            foreach ($unpacked as $idx => $bits) {
               /** @var int $bits */
               if ($bits < 0) {
                  $unpacked[$idx] = Unsigned::decode($bits);
               }
            }
         }

         /** @var array<int,mixed> $list */
         $list = $Message->{$Entry->property};
         if ($list === []) {
            $Message->{$Entry->property} = array_values($unpacked);
         }
         else {
            $Message->{$Entry->property} = [];
            foreach ($unpacked as $item) {
               $list[] = $item;
            }
            $Message->{$Entry->property} = $list;
            unset($list);
         }

         return;
      }

      // @ Packed varint elements ($length > 0 guarantees >= 1 item; pre-decrement offsets enclosing tag)
      /** @var array<int,mixed> $list */
      $list = $Message->{$Entry->property};
      $Message->{$Entry->property} = [];
      $elements--;

      try {
         switch ($Entry->kind) {
            case Entry::KIND_INT32:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = $b1;
                     continue;
                  }
                  if ($offset + 1 < $end && ($b2 = ord($bytes[$offset + 1])) < 0x80) {
                     $offset += 2;
                     $list[] = ($b1 & 0x7F) | ($b2 << 7);
                     continue;
                  }
                  $val = self::scan($bytes, $offset, $end) & self::UINT32_MAX;
                  $list[] = $val >= 0x80000000 ? $val - 0x100000000 : $val;
               }
               break;

            case Entry::KIND_INT64:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = $b1;
                     continue;
                  }
                  if ($offset + 1 < $end && ($b2 = ord($bytes[$offset + 1])) < 0x80) {
                     $offset += 2;
                     $list[] = ($b1 & 0x7F) | ($b2 << 7);
                     continue;
                  }
                  $list[] = self::scan($bytes, $offset, $end);
               }
               break;

            case Entry::KIND_UINT32:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = $b1;
                     continue;
                  }
                  if ($offset + 1 < $end && ($b2 = ord($bytes[$offset + 1])) < 0x80) {
                     $offset += 2;
                     $list[] = ($b1 & 0x7F) | ($b2 << 7);
                     continue;
                  }
                  $list[] = self::scan($bytes, $offset, $end) & self::UINT32_MAX;
               }
               break;

            case Entry::KIND_UINT64:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = $b1;
                     continue;
                  }
                  $bits = self::scan($bytes, $offset, $end);
                  $list[] = $bits >= 0 ? $bits : Unsigned::decode($bits);
               }
               break;

            case Entry::KIND_SINT32:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = ($b1 >> 1) ^ -($b1 & 1);
                     continue;
                  }
                  $raw = self::scan($bytes, $offset, $end) & self::UINT32_MAX;
                  $list[] = (($raw >> 1) & 0x7FFFFFFF) ^ -($raw & 1);
               }
               break;

            case Entry::KIND_SINT64:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = ($b1 >> 1) ^ -($b1 & 1);
                     continue;
                  }
                  $raw = self::scan($bytes, $offset, $end);
                  $list[] = (($raw >> 1) & PHP_INT_MAX) ^ -($raw & 1);
               }
               break;

            case Entry::KIND_BOOL:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $b1 = ord($bytes[$offset]);
                  if ($b1 < 0x80) {
                     $offset++;
                     $list[] = $b1 !== 0;
                     continue;
                  }
                  $list[] = self::scan($bytes, $offset, $end) !== 0;
               }
               break;

            default:
               while ($offset < $end) {
                  if (++$elements > $maxElements) {
                     throw new Failure(
                        Kinds::ElementsExceeded,
                        "Protobuf decoded element count exceeded maxElements ({$maxElements})."
                     );
                  }
                  $list[] = self::read($bytes, $offset, $end, $Entry->kind, $Entry->class, $Entry->enum, $Entry->open);
               }
               break;
         }
      }
      catch (Failure $Error) {
         if ($Error->Kind === Kinds::Truncated) {
            throw new Failure(
               Kinds::InvalidPacked,
               "Truncated varint inside packed repeated field #{$Entry->number}.",
               0,
               $Error
            );
         }

         throw $Error;
      }

      $Message->{$Entry->property} = $list;
      unset($list);
   }

   /**
    * Encode a single scalar or enum value (without its field tag).
    *
    * @param int $kind Compact `Entry::KIND_*` scalar or enum ID.
    * @param mixed $value PHP value to encode.
    * @param null|string $class Optional int-backed `BackedEnum` class.
    * @param bool $enum Whether `$class` is a `BackedEnum`.
    * @param string $owner Owning message class name.
    * @param string $property Owning property name.
    * @param int $maxBytes Remaining byte budget for this encoded value.
    *
    * @return string Encoded wire value bytes.
    */
   private static function write (
      int $kind,
      #[SensitiveParameter]
      mixed $value,
      null|string $class,
      bool $enum,
      string $owner,
      string $property,
      int $maxBytes,
   ): string
   {
      switch ($kind) {
         case Entry::KIND_DOUBLE:
            if (is_float($value) === false && is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects float for double.");
            }

            return pack('e', (float) $value);

         case Entry::KIND_FLOAT:
            if (is_float($value) === false && is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects float for float.");
            }

            return pack('g', (float) $value);

         case Entry::KIND_INT32:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for int32.");
            }
            if ($value < self::INT32_MIN || $value > self::INT32_MAX) {
               throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$property} int32 value {$value} out of range.");
            }

            return self::emit($value);

         case Entry::KIND_INT64:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for int64.");
            }

            return self::emit($value);

         case Entry::KIND_UINT32:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for uint32.");
            }
            if ($value < 0 || $value > self::UINT32_MAX) {
               throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$property} uint32 value {$value} out of range.");
            }

            return self::emit($value);

         case Entry::KIND_UINT64:
            if (is_int($value) === false && is_string($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int|string for uint64.");
            }

            return self::emit(Unsigned::encode($value));

         case Entry::KIND_SINT32:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for sint32.");
            }
            if ($value < self::INT32_MIN || $value > self::INT32_MAX) {
               throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$property} sint32 value {$value} out of range.");
            }

            return self::emit((($value << 1) ^ ($value >> 31)) & self::UINT32_MAX);

         case Entry::KIND_SINT64:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for sint64.");
            }

            return self::emit(($value << 1) ^ ($value >> 63));

         case Entry::KIND_FIXED32:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for fixed32.");
            }
            if ($value < 0 || $value > self::UINT32_MAX) {
               throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$property} fixed32 value {$value} out of range.");
            }

            return pack('V', $value);

         case Entry::KIND_FIXED64:
            if (is_int($value) === false && is_string($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int|string for fixed64.");
            }

            return pack('P', Unsigned::encode($value));

         case Entry::KIND_SFIXED32:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for sfixed32.");
            }
            if ($value < self::INT32_MIN || $value > self::INT32_MAX) {
               throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$property} sfixed32 value {$value} out of range.");
            }

            return pack('V', $value & self::UINT32_MAX);

         case Entry::KIND_SFIXED64:
            if (is_int($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects int for sfixed64.");
            }

            return pack('P', $value);

         case Entry::KIND_BOOL:
            if (is_bool($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects bool.");
            }

            return $value ? "\x01" : "\x00";

         case Entry::KIND_STRING:
            if (is_string($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects string.");
            }
            $length = strlen($value);
            if ($length === 0) {
               return "\x00";
            }
            if ($length >= $maxBytes) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            $prefix = $length < 0x80 ? chr($length) : self::emit($length);
            if ($length + strlen($prefix) > $maxBytes) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            if (preg_match('//u', $value) !== 1) {
               throw new Failure(Kinds::InvalidUTF8, "Field {$owner}::\${$property} contains invalid UTF-8.");
            }

            return $prefix . $value;

         case Entry::KIND_BYTES:
            if (is_string($value) === false) {
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects string for bytes.");
            }
            $length = strlen($value);
            if ($length === 0) {
               return "\x00";
            }
            if ($length >= $maxBytes) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }
            $prefix = $length < 0x80 ? chr($length) : self::emit($length);
            if ($length + strlen($prefix) > $maxBytes) {
               throw new Failure(Kinds::SizeExceeded, 'Protobuf encoded output exceeds maxSize.');
            }

            return $prefix . $value;

         case Entry::KIND_ENUM:
            if ($enum && $class !== null && $value instanceof $class) {
               /** @var BackedEnum $value */
               $intValue = (int) $value->value;
            }
            else if (is_int($value)) {
               $intValue = $value;
            }
            else {
               $expected = $class !== null ? "int or {$class}" : 'int';
               throw new Failure(Kinds::InvalidValue, "Field {$owner}::\${$property} expects {$expected} for enum.");
            }

            if ($intValue < self::INT32_MIN || $intValue > self::INT32_MAX) {
               throw new Failure(Kinds::IntegerOverflow, "Field {$owner}::\${$property} enum value {$intValue} out of int32 range.");
            }

            return self::emit($intValue);

         default:
            throw new Failure(Kinds::InvalidSchema, "Message type cannot be written as scalar on {$owner}::\${$property}.");
      }
   }

   /**
    * Report whether an already-encoded scalar value represents the proto3
    * implicit default (and should therefore be omitted on the wire).
    *
    * Note: IEEE-754 `-0.0` does NOT match all-zero bits and IS serialized,
    * matching Go `google.golang.org/protobuf` proto3 semantics.
    *
    * @param int $kind Compact `Entry::KIND_*` scalar or enum ID.
    * @param string $encoded Encoded wire value bytes from `write()`.
    *
    * @return bool
    */
   private static function omit (
      int $kind,
      #[SensitiveParameter]
      string $encoded
   ): bool
   {
      // :
      return match ($kind) {
         Entry::KIND_FIXED32,
         Entry::KIND_SFIXED32,
         Entry::KIND_FLOAT => $encoded === self::ZERO_FLOAT,

         Entry::KIND_FIXED64,
         Entry::KIND_SFIXED64,
         Entry::KIND_DOUBLE => $encoded === self::ZERO_DOUBLE,

         Entry::KIND_MESSAGE => false,

         default => $encoded === "\x00",
      };
   }

   /**
    * Decode a single scalar or enum value starting at `$offset`.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Current byte offset (advanced past the decoded value).
    * @param int $end Exclusive end bound.
    * @param int $kind Compact `Entry::KIND_*` scalar or enum ID.
    * @param null|string $class Optional int-backed `BackedEnum` class.
    * @param bool $enum Whether `$class` is a `BackedEnum`.
    * @param bool $open Whether unknown enum integers stay raw `int`.
    *
    * @return mixed
    */
   private static function read (
      #[SensitiveParameter] string $bytes,
      int &$offset,
      int $end,
      int $kind,
      null|string $class,
      bool $enum,
      bool $open,
   ): mixed
   {
      switch ($kind) {
         case Entry::KIND_DOUBLE:
            if ($end - $offset < 8) {
               throw new Failure(Kinds::Truncated, 'Truncated 64-bit double field.');
            }
            $unpacked = unpack('e', $bytes, $offset);
            if ($unpacked === false) {
               throw new Failure(Kinds::Truncated, 'Failed to unpack 64-bit double.');
            }
            $offset += 8;

            return $unpacked[1];

         case Entry::KIND_FLOAT:
            if ($end - $offset < 4) {
               throw new Failure(Kinds::Truncated, 'Truncated 32-bit float field.');
            }
            $unpacked = unpack('g', $bytes, $offset);
            if ($unpacked === false) {
               throw new Failure(Kinds::Truncated, 'Failed to unpack 32-bit float.');
            }
            $offset += 4;

            return $unpacked[1];

         case Entry::KIND_INT32:
            $value = self::scan($bytes, $offset, $end) & self::UINT32_MAX;

            return $value >= 0x80000000 ? $value - 0x100000000 : $value;

         case Entry::KIND_INT64:
            return self::scan($bytes, $offset, $end);

         case Entry::KIND_UINT32:
            return self::scan($bytes, $offset, $end) & self::UINT32_MAX;

         case Entry::KIND_UINT64:
            $bits = self::scan($bytes, $offset, $end);

            return $bits >= 0 ? $bits : Unsigned::decode($bits);

         case Entry::KIND_SINT32:
            $raw = self::scan($bytes, $offset, $end) & self::UINT32_MAX;

            return (($raw >> 1) & 0x7FFFFFFF) ^ -($raw & 1);

         case Entry::KIND_SINT64:
            $raw = self::scan($bytes, $offset, $end);

            return (($raw >> 1) & PHP_INT_MAX) ^ -($raw & 1);

         case Entry::KIND_FIXED32:
            if ($end - $offset < 4) {
               throw new Failure(Kinds::Truncated, 'Truncated 32-bit fixed32 field.');
            }
            $unpacked = unpack('V', $bytes, $offset);
            if ($unpacked === false) {
               throw new Failure(Kinds::Truncated, 'Failed to unpack fixed32.');
            }
            $offset += 4;

            return $unpacked[1];

         case Entry::KIND_FIXED64:
            if ($end - $offset < 8) {
               throw new Failure(Kinds::Truncated, 'Truncated 64-bit fixed64 field.');
            }
            $unpacked = unpack('P', $bytes, $offset);
            if ($unpacked === false) {
               throw new Failure(Kinds::Truncated, 'Failed to unpack fixed64.');
            }
            $offset += 8;
            /** @var int $bits */
            $bits = $unpacked[1];

            return $bits >= 0 ? $bits : Unsigned::decode($bits);

         case Entry::KIND_SFIXED32:
            if ($end - $offset < 4) {
               throw new Failure(Kinds::Truncated, 'Truncated 32-bit sfixed32 field.');
            }
            $unpacked = unpack('V', $bytes, $offset);
            if ($unpacked === false) {
               throw new Failure(Kinds::Truncated, 'Failed to unpack sfixed32.');
            }
            $offset += 4;
            /** @var int $value */
            $value = $unpacked[1];

            return $value >= 0x80000000 ? $value - 0x100000000 : $value;

         case Entry::KIND_SFIXED64:
            if ($end - $offset < 8) {
               throw new Failure(Kinds::Truncated, 'Truncated 64-bit sfixed64 field.');
            }
            $unpacked = unpack('P', $bytes, $offset);
            if ($unpacked === false) {
               throw new Failure(Kinds::Truncated, 'Failed to unpack sfixed64.');
            }
            $offset += 8;

            return $unpacked[1];

         case Entry::KIND_BOOL:
            return self::scan($bytes, $offset, $end) !== 0;

         case Entry::KIND_STRING:
            $length = self::measure($bytes, $offset, $end);
            if ($length === 0) {
               return '';
            }
            $value = substr($bytes, $offset, $length);
            $offset += $length;
            if (preg_match('//u', $value) !== 1) {
               throw new Failure(Kinds::InvalidUTF8, 'Protobuf string field contains invalid UTF-8.');
            }

            return $value;

         case Entry::KIND_BYTES:
            $length = self::measure($bytes, $offset, $end);
            if ($length === 0) {
               return '';
            }
            $value = substr($bytes, $offset, $length);
            $offset += $length;

            return $value;

         case Entry::KIND_ENUM:
            $value = self::scan($bytes, $offset, $end) & self::UINT32_MAX;
            $intValue = $value >= 0x80000000 ? $value - 0x100000000 : $value;

            return self::cast($intValue, $class, $enum, $open);

         default:
            throw new Failure(Kinds::InvalidSchema, 'Message type cannot be read as scalar.');
      }
   }

   /**
    * Convert a decoded 32-bit enum integer into its `BackedEnum` case (or open
    * raw `int` when permitted by the property type).
    *
    * @param int $value Signed 32-bit wire enum value.
    * @param null|string $class Optional int-backed `BackedEnum` class.
    * @param bool $enum Whether `$class` is a `BackedEnum`.
    * @param bool $open Whether unknown integers may stay raw `int`.
    *
    * @return int|BackedEnum
    */
   private static function cast (int $value, null|string $class, bool $enum, bool $open): int|BackedEnum
   {
      if ($enum === false || $class === null) {
         return $value;
      }

      /** @var class-string<BackedEnum> $class */
      $Case = $class::tryFrom($value);
      if ($Case !== null) {
         return $Case;
      }
      if ($open) {
         return $value;
      }

      throw new Failure(
         Kinds::InvalidValue,
         "Unknown enum value {$value} cannot be assigned to strict {$class} property (type property as int|{$class} for open proto3 enums)."
      );
   }

   /**
    * Return the proto3 zero/default value for a scalar or enum kind (used when
    * a map entry omits its `key = 1` or `value = 2` field).
    *
    * @param int $kind Compact `Entry::KIND_*` scalar or enum ID.
    * @param null|string $class Optional int-backed `BackedEnum` class.
    * @param bool $enum Whether `$class` is a `BackedEnum`.
    * @param bool $open Whether unknown integers may stay raw `int`.
    *
    * @return mixed
    */
   private static function resolve (int $kind, null|string $class, bool $enum, bool $open): mixed
   {
      // :
      return match ($kind) {
         Entry::KIND_DOUBLE, Entry::KIND_FLOAT => 0.0,
         Entry::KIND_BOOL => false,
         Entry::KIND_STRING, Entry::KIND_BYTES => '',
         Entry::KIND_ENUM => self::cast(0, $class, $enum, $open),
         default => 0,
      };
   }

   /**
    * Capture an unknown (or mismatched-wire) field into an immutable `Unknown`
    * value object for lossless round-trip preservation.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Current byte offset (advanced past payload).
    * @param int $end Exclusive end bound.
    * @param int $fieldNumber Validated field number.
    * @param int $wireType Validated wire type (`0`, `1`, `2`, or `5`).
    *
    * @return Unknown
    */
   private static function capture (
      #[SensitiveParameter] string $bytes,
      int &$offset,
      int $end,
      int $fieldNumber,
      int $wireType,
   ): Unknown
   {
      if ($wireType === 0) {
         return new Unknown($fieldNumber, 0, self::scan($bytes, $offset, $end));
      }
      if ($wireType === 1) {
         if ($end - $offset < 8) {
            throw new Failure(Kinds::Truncated, "Truncated 64-bit unknown field #{$fieldNumber}.");
         }
         $raw = substr($bytes, $offset, 8);
         $offset += 8;

         return new Unknown($fieldNumber, 1, $raw);
      }
      if ($wireType === 2) {
         $length = self::measure($bytes, $offset, $end);
         $raw = $length === 0 ? '' : substr($bytes, $offset, $length);
         $offset += $length;

         return new Unknown($fieldNumber, 2, $raw);
      }

      if ($end - $offset < 4) {
         throw new Failure(Kinds::Truncated, "Truncated 32-bit unknown field #{$fieldNumber}.");
      }
      $raw = substr($bytes, $offset, 4);
      $offset += 4;

      // :
      return new Unknown($fieldNumber, 5, $raw);
   }

   /**
    * Skip an unknown or mismatched wire field without allocating its payload.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Current byte offset (advanced past payload).
    * @param int $end Exclusive end bound.
    * @param int $wireType Validated wire type (`0`, `1`, `2`, or `5`).
    *
    * @return void
    */
   private static function skip (#[SensitiveParameter] string $bytes, int &$offset, int $end, int $wireType): void
   {
      if ($wireType === 0) {
         self::scan($bytes, $offset, $end);

         return;
      }
      if ($wireType === 1) {
         if ($end - $offset < 8) {
            throw new Failure(Kinds::Truncated, 'Truncated 64-bit field inside map entry.');
         }
         $offset += 8;

         return;
      }
      if ($wireType === 2) {
         $length = self::measure($bytes, $offset, $end);
         $offset += $length;

         return;
      }

      if ($end - $offset < 4) {
         throw new Failure(Kinds::Truncated, 'Truncated 32-bit field inside map entry.');
      }
      $offset += 4;
   }

   /**
    * Validate and sort map array keys in canonical deterministic order matching
    * Go `google.golang.org/protobuf` (`MarshalOptions{Deterministic: true}`).
    *
    * @param array<int|string,mixed> $map PHP associative array holding map entries.
    * @param int $keyKind Declared proto3 map key kind (`Entry::KIND_*`).
    * @param string $owner Owning message class name.
    * @param string $property Owning property name.
    *
    * @return list<int|string>
    */
   private static function sort (
      #[SensitiveParameter]
      array $map,
      int $keyKind,
      string $owner,
      string $property,
   ): array
   {
      $keys = array_keys($map);

      // # String keys sort by exact binary byte order (matches strcmp on mixed int|string PHP keys)
      if ($keyKind === Entry::KIND_STRING) {
         if (count($keys) > 1) {
            sort($keys, SORT_STRING);
         }

         return $keys;
      }

      // # 64-bit unsigned keys map bijectively onto signed PHP ints via XOR PHP_INT_MIN
      if ($keyKind === Entry::KIND_UINT64 || $keyKind === Entry::KIND_FIXED64) {
         if (count($keys) <= 1) {
            return $keys;
         }

         /** @var array<int,int> $order */
         $order = [];
         foreach ($keys as $index => $key) {
            $order[$index] = Unsigned::encode($key) ^ PHP_INT_MIN;
         }
         asort($order, SORT_REGULAR);

         /** @var list<int|string> $sorted */
         $sorted = [];
         foreach ($order as $index => $_) {
            $sorted[] = $keys[$index];
         }

         return $sorted;
      }

      // ? Validate key types upfront (catches bad keys even for 1-element maps)
      if ($keyKind === Entry::KIND_BOOL) {
         foreach ($keys as $key) {
            if (is_int($key) === false || ($key !== 0 && $key !== 1)) {
               throw new Failure(
                  Kinds::InvalidValue,
                  "Bool map {$owner}::\${$property} keys must be 0 (false) or 1 (true)."
               );
            }
         }
      }
      else {
         foreach ($keys as $key) {
            if (is_int($key) === false) {
               throw new Failure(
                  Kinds::InvalidValue,
                  "Integer map {$owner}::\${$property} expects int keys."
               );
            }
         }
      }

      // @ All keys are validated ints -> SORT_REGULAR performs exact 64-bit integer comparison in C
      if (count($keys) > 1) {
         sort($keys, SORT_REGULAR);
      }

      // :
      return $keys;
   }

   /**
    * Read and validate a length-delimited byte length prefix BEFORE any slice
    * or allocation occurs.
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Current byte offset (advanced past the length varint).
    * @param int $end Exclusive end bound.
    *
    * @return int Validated non-negative byte length `<= ($end - $offset)`.
    */
   private static function measure (#[SensitiveParameter] string $bytes, int &$offset, int $end): int
   {
      $length = self::scan($bytes, $offset, $end);
      if ($length < 0 || $length > self::INT32_MAX) {
         throw new Failure(
            Kinds::InvalidLength,
            "Protobuf length prefix ({$length}) is outside the valid signed 32-bit range 0..2147483647."
         );
      }
      if ($length > ($end - $offset)) {
         throw new Failure(
            Kinds::Truncated,
            "Protobuf length-delimited payload ({$length} bytes) exceeds remaining buffer."
         );
      }

      // :
      return $length;
   }

   /**
    * Encode a 64-bit two's-complement bit pattern as an unsigned base-128
    * varint (1..10 bytes).
    *
    * Uses explicit logical right-shift masking (`>> 7 & 0x01FFFFFFFFFFFFFF`) so
    * negative 64-bit integers (`int32`/`int64` negatives and `uint64 >= 2^63`)
    * emit exact 10-byte proto3 varints.
    *
    * @param int $value Raw 64-bit bit pattern.
    *
    * @return string
    */
   private static function emit (int $value): string
   {
      // ?: 1-byte (0..127) and 2-byte (128..16383) fast paths
      if ($value >= 0) {
         if ($value < 0x80) {
            return chr($value);
         }
         if ($value < 0x4000) {
            return chr(($value & 0x7F) | 0x80) . chr($value >> 7);
         }
      }

      $out = '';
      // @@
      while (true) {
         $next = ($value >> 7) & 0x01FFFFFFFFFFFFFF;
         if ($next === 0) {
            return $out . chr($value & 0x7F);
         }
         $out .= chr(($value & 0x7F) | 0x80);
         $value = $next;
      }
   }

   /**
    * Decode a 64-bit unsigned base-128 varint (1..10 bytes), refusing truncated
    * sequences, >10-byte varints and 10th-byte overflow (`> 0x01`).
    *
    * @param string $bytes Full wire buffer.
    * @param int $offset Current byte offset (advanced past varint).
    * @param int $end Exclusive end bound.
    *
    * @return int Raw 64-bit two's-complement bit pattern.
    */
   private static function scan (#[SensitiveParameter] string $bytes, int &$offset, int $end): int
   {
      if ($offset >= $end) {
         throw new Failure(Kinds::Truncated, 'Unexpected end of buffer while reading protobuf varint.');
      }

      // ?: 1-byte (0..127) and 2-byte (128..16383) fast paths
      $first = ord($bytes[$offset]);
      if ($first < 0x80) {
         $offset++;

         return $first;
      }

      $position = $offset + 1;
      if ($position >= $end) {
         throw new Failure(Kinds::Truncated, 'Truncated protobuf varint at end of buffer.');
      }

      $second = ord($bytes[$position]);
      $position++;
      if ($second < 0x80) {
         $offset = $position;

         return ($first & 0x7F) | ($second << 7);
      }

      $result = ($first & 0x7F) | (($second & 0x7F) << 7);
      $shift = 14;

      // @@
      while ($position < $end) {
         $byte = ord($bytes[$position]);
         $position++;

         if ($shift === 63) {
            if ($byte > 0x01) {
               throw new Failure(
                  Kinds::OverlongVarint,
                  'Protobuf varint exceeds 64-bit unsigned range (10th byte > 0x01).'
               );
            }

            $offset = $position;

            return $result | ($byte << 63);
         }

         $result |= (($byte & 0x7F) << $shift);
         if ($byte < 0x80) {
            $offset = $position;

            return $result;
         }

         $shift += 7;
      }

      throw new Failure(Kinds::Truncated, 'Truncated protobuf varint at end of buffer.');
   }
}
