<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Schema;


use function chr;
use function strlen;
use BackedEnum;

use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Message;


/**
 * Compiled immutable descriptor for a single proto3 `#[Field]` or `#[Map]`
 * property on a `Message` subclass.
 *
 * Precomputes integer kind tags (for O(1) `ZEND_SWITCH_LONG` dispatch), wire
 * types, packing flags, map-entry tags and encoded varint field tags once
 * during `Schema::compile()` so hot-path encoding/decoding performs zero
 * reflection or tag-encoding arithmetic.
 *
 * @internal
 */
final class Entry
{
   /** Compact integer kind IDs matching `Field\Types` for O(1) switch dispatch. */
   public const int KIND_DOUBLE = 0;
   public const int KIND_FLOAT = 1;
   public const int KIND_INT32 = 2;
   public const int KIND_INT64 = 3;
   public const int KIND_UINT32 = 4;
   public const int KIND_UINT64 = 5;
   public const int KIND_SINT32 = 6;
   public const int KIND_SINT64 = 7;
   public const int KIND_FIXED32 = 8;
   public const int KIND_FIXED64 = 9;
   public const int KIND_SFIXED32 = 10;
   public const int KIND_SFIXED64 = 11;
   public const int KIND_BOOL = 12;
   public const int KIND_STRING = 13;
   public const int KIND_BYTES = 14;
   public const int KIND_ENUM = 15;
   public const int KIND_MESSAGE = 16;

   // * Config
   /** Proto3 field number (`1..536870911`). */
   public private(set) int $number;
   /** Public PHP property name on the owning `Message` subclass. */
   public private(set) string $property;
   /** Field type (or map value type when `$map` is `true`). */
   public private(set) Types $Type;
   /** Primary wire type (`0`, `1`, `2`, or `5`; always `2` for maps). */
   public private(set) int $wire;
   /** Whether the field is a repeated list. */
   public private(set) bool $repeated;
   /** Whether explicit proto3 `optional` presence applies. */
   public private(set) bool $optional;
   /** Whether repeated encoding emits packed wire format. */
   public private(set) bool $packed;
   /** Whether repeated decoding accepts packed wire format. */
   public private(set) bool $pack;
   /** Whether the field is a proto3 `map<K, V>`. */
   public private(set) bool $map;
   /** Map key type when `$map` is `true`, otherwise `null`. */
   public private(set) null|Types $Key;
   /**
    * Concrete `Message` subclass or int-backed `BackedEnum` class name.
    *
    * @var null|class-string<Message>|class-string<BackedEnum>
    */
   public private(set) null|string $class;
   /** Whether `$Type === Types::Enum` with a bound `BackedEnum` class. */
   public private(set) bool $enum;
   /** Whether unknown wire enum values may be preserved as raw `int`. */
   public private(set) bool $open;
   /** Owning `#[OneOf]` group name, or `null` when not in a oneof. */
   public private(set) null|string $group;

   // * Metadata
   /** Compact integer kind (`self::KIND_*`) for `$Type`. */
   public private(set) int $kind;
   /** Whether explicit presence (`$optional || $group !== null`) applies. */
   public private(set) bool $explicit;
   /** Whether this entry is a singular implicit-presence non-message scalar/enum. */
   public private(set) bool $fast;
   /** Pre-encoded varint tag bytes for `($number << 3) | $wire`. */
   public private(set) string $tag;
   /** Byte length of `$tag`. */
   public private(set) int $tagLength;
   /** Pre-encoded varint tag bytes for packed repeated `($number << 3) | 2`. */
   public private(set) string $packTag;
   /** Byte length of `$packTag` (`0` when not packed). */
   public private(set) int $packTagLength;
   /** Compact integer kind for map `$Key`, or `-1` when not a map. */
   public private(set) int $keyKind;
   /** Wire type (`0`, `1`, `2`, or `5`) for map `$Key`, or `0` when not a map. */
   public private(set) int $keyWire;
   /** Single-byte wire tag `(1 << 3) | $keyWire` for map entry key field `#1`. */
   public private(set) int $keyTagByte;
   /** Single-byte string for map entry key field `#1` tag. */
   public private(set) string $keyTag;
   /** Wire type (`0`, `1`, `2`, or `5`) for `$Type` (map value field `#2`). */
   public private(set) int $valWire;
   /** Single-byte wire tag `(2 << 3) | $valWire` for map entry value field `#2`. */
   public private(set) int $valTagByte;
   /** Single-byte string for map entry value field `#2` tag. */
   public private(set) string $valTag;


   /**
    * @param int $number Field number.
    * @param string $property Public property name.
    * @param Types $Type Field or map-value type.
    * @param bool $repeated Whether the field is repeated.
    * @param bool $optional Whether explicit proto3 `optional` applies.
    * @param bool $packed Whether repeated encoding emits packed format.
    * @param bool $map Whether the field is a map.
    * @param null|Types $Key Map key type when `$map` is `true`.
    * @param null|class-string<Message>|class-string<BackedEnum> $class Target message or enum class.
    * @param bool $enum Whether `$class` is a `BackedEnum`.
    * @param bool $open Whether raw `int` unknown enum values are allowed.
    * @param null|string $group Oneof group name.
    */
   public function __construct (
      int $number,
      string $property,
      Types $Type,
      bool $repeated,
      bool $optional,
      bool $packed,
      bool $map,
      null|Types $Key,
      null|string $class,
      bool $enum,
      bool $open,
      null|string $group,
   )
   {
      $valWire = $Type->identify();
      $wire = $map ? 2 : $valWire;
      $pack = $Type->pack();
      $kind = self::classify($Type);
      $explicit = $optional || $group !== null;
      $keyKind = $Key !== null ? self::classify($Key) : -1;
      $keyWire = $Key !== null ? $Key->identify() : 0;
      $keyTagByte = (1 << 3) | $keyWire;
      $valTagByte = (2 << 3) | $valWire;

      // * Config
      $this->number = $number;
      $this->property = $property;
      $this->Type = $Type;
      $this->wire = $wire;
      $this->repeated = $repeated;
      $this->optional = $optional;
      $this->packed = $repeated && $packed && $pack;
      $this->pack = $pack;
      $this->map = $map;
      $this->Key = $Key;
      $this->class = $class;
      $this->enum = $enum;
      $this->open = $open;
      $this->group = $group;

      // * Metadata
      $this->kind = $kind;
      $this->explicit = $explicit;
      $this->fast = $map === false && $repeated === false && $explicit === false && $kind !== self::KIND_MESSAGE;
      $this->tag = self::encode(($number << 3) | $wire);
      $this->tagLength = strlen($this->tag);
      $this->packTag = $this->packed ? self::encode(($number << 3) | 2) : '';
      $this->packTagLength = strlen($this->packTag);
      $this->keyKind = $keyKind;
      $this->keyWire = $keyWire;
      $this->keyTagByte = $keyTagByte;
      $this->keyTag = chr($keyTagByte);
      $this->valWire = $valWire;
      $this->valTagByte = $valTagByte;
      $this->valTag = chr($valTagByte);
   }

   /**
    * Map a `Field\Types` enum case to its compact `self::KIND_*` integer ID.
    *
    * @param Types $Type Proto3 field type.
    *
    * @return int
    */
   private static function classify (Types $Type): int
   {
      // :
      return match ($Type) {
         Types::Double => self::KIND_DOUBLE,
         Types::Float => self::KIND_FLOAT,
         Types::Int32 => self::KIND_INT32,
         Types::Int64 => self::KIND_INT64,
         Types::Uint32 => self::KIND_UINT32,
         Types::Uint64 => self::KIND_UINT64,
         Types::Sint32 => self::KIND_SINT32,
         Types::Sint64 => self::KIND_SINT64,
         Types::Fixed32 => self::KIND_FIXED32,
         Types::Fixed64 => self::KIND_FIXED64,
         Types::Sfixed32 => self::KIND_SFIXED32,
         Types::Sfixed64 => self::KIND_SFIXED64,
         Types::Bool => self::KIND_BOOL,
         Types::String => self::KIND_STRING,
         Types::Bytes => self::KIND_BYTES,
         Types::Enum => self::KIND_ENUM,
         Types::Message => self::KIND_MESSAGE,
      };
   }

   /**
    * Encode a non-negative 32-bit unsigned wire tag as a varint byte string.
    *
    * @param int $tag Non-negative 32-bit tag (`(number << 3) | wire`).
    *
    * @return string
    */
   private static function encode (int $tag): string
   {
      // ?: 1-byte fast path (field numbers 1..15)
      if ($tag >= 0 && $tag < 0x80) {
         return chr($tag);
      }

      // @ Multi-byte unsigned varint
      $out = '';
      while ($tag >= 0x80) {
         $out .= chr(($tag & 0x7F) | 0x80);
         $tag >>= 7;
      }

      // :
      return "{$out}" . chr($tag & 0x7F);
   }
}
