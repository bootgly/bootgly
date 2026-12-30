<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Field;


/**
 * All 17 proto3 field types, with their canonical wire type, repeated packing
 * eligibility and map-key eligibility.
 */
enum Types: string
{
   case Double = 'double';
   case Float = 'float';
   case Int64 = 'int64';
   case Uint64 = 'uint64';
   case Int32 = 'int32';
   case Fixed64 = 'fixed64';
   case Fixed32 = 'fixed32';
   case Bool = 'bool';
   case String = 'string';
   case Bytes = 'bytes';
   case Uint32 = 'uint32';
   case Enum = 'enum';
   case Sfixed32 = 'sfixed32';
   case Sfixed64 = 'sfixed64';
   case Sint32 = 'sint32';
   case Sint64 = 'sint64';
   case Message = 'message';


   /**
    * Return the proto3 wire type identifier (`0`, `1`, `2`, or `5`) for this
    * field type.
    *
    * @return 0|1|2|5 Wire type (`0` varint, `1` 64-bit, `2` length-delimited, `5` 32-bit).
    */
   public function wire (): int
   {
      // :
      return match ($this) {
         self::Int32,
         self::Int64,
         self::Uint32,
         self::Uint64,
         self::Sint32,
         self::Sint64,
         self::Bool,
         self::Enum => 0,

         self::Fixed64,
         self::Sfixed64,
         self::Double => 1,

         self::String,
         self::Bytes,
         self::Message => 2,

         self::Fixed32,
         self::Sfixed32,
         self::Float => 5,
      };
   }

   /**
    * Report whether repeated fields of this type support packed encoding.
    *
    * All numeric scalars, `Bool` and `Enum` are packable; `String`, `Bytes`
    * and `Message` are never packed.
    *
    * @return bool
    */
   public function pack (): bool
   {
      // :
      return match ($this) {
         self::String,
         self::Bytes,
         self::Message => false,
         default => true,
      };
   }

   /**
    * Report whether this type is a valid proto3 `map` key type.
    *
    * Integral types, `Bool` and `String` are valid map keys; `Float`,
    * `Double`, `Bytes`, `Enum` and `Message` are forbidden by proto3.
    *
    * @return bool
    */
   public function key (): bool
   {
      // :
      return match ($this) {
         self::Int32,
         self::Int64,
         self::Uint32,
         self::Uint64,
         self::Sint32,
         self::Sint64,
         self::Fixed32,
         self::Fixed64,
         self::Sfixed32,
         self::Sfixed64,
         self::Bool,
         self::String => true,
         default => false,
      };
   }
}
