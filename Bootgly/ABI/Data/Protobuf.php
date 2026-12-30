<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data;


use SensitiveParameter;

use Bootgly\ABI\Data\Protobuf\Failure;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Wire;


/**
 * Pure-PHP Protocol Buffers (proto3) wire-format codec facade.
 *
 * Encodes and decodes attribute-annotated `Message` models without third-party
 * dependencies or optional PHP extensions (`ext-bcmath`, `ext-gmp`,
 * `ext-mbstring` not required), with configurable byte-size, recursion-depth
 * and element-count resource limits.
 */
final class Protobuf
{
   /** Default maximum wire payload size in bytes (4 MiB). */
   public const int MAX_SIZE = Wire::MAX_SIZE;
   /** Default maximum submessage recursion depth. */
   public const int MAX_DEPTH = Wire::MAX_DEPTH;
   /** Default maximum total decoded fields, items, map entries and unknowns. */
   public const int MAX_ELEMENTS = Wire::MAX_ELEMENTS;


   /**
    * Encode a concrete `Message` instance into proto3 wire-format bytes.
    *
    * Fields are emitted deterministically in ascending field-number order and
    * map entries are sorted canonically by key.
    *
    * @param Message $Message Concrete message instance to serialize.
    * @param int $maxSize Maximum encoded byte length (`>= 0`).
    * @param int $maxDepth Maximum nested submessage depth (`>= 0`).
    *
    * @return string Proto3 binary wire payload.
    *
    * @throws Failure On invalid schema/value, UTF-8 error, overflow or exceeded limits.
    */
   public static function encode (
      #[SensitiveParameter] Message $Message,
      int $maxSize = self::MAX_SIZE,
      int $maxDepth = self::MAX_DEPTH,
   ): string
   {
      // :
      return Wire::encode($Message, $maxSize, $maxDepth);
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
    * @throws Failure On malformed wire bytes, invalid UTF-8, invalid schema or exceeded limits.
    */
   public static function decode (
      #[SensitiveParameter] string $bytes,
      string $class,
      int $maxSize = self::MAX_SIZE,
      int $maxDepth = self::MAX_DEPTH,
      int $maxElements = self::MAX_ELEMENTS,
   ): Message
   {
      // :
      return Wire::decode($bytes, $class, $maxSize, $maxDepth, $maxElements);
   }
}
