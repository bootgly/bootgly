<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Failure;


/**
 * Machine-readable failure classifications for Protobuf schema compilation,
 * wire encoding and wire decoding errors.
 */
enum Kinds: string
{
   /** Input ended before a varint, fixed-width scalar or length-delimited payload completed. */
   case Truncated = 'truncated';
   /** Varint exceeded 10 bytes or overflowed 64 unsigned bits (10th byte > 0x01). */
   case OverlongVarint = 'overlong_varint';
   /** Field tag encoded field number 0 or exceeded the 29-bit maximum (536870911). */
   case InvalidFieldNumber = 'invalid_field_number';
   /** Wire type is unsupported in proto3 (groups 3/4 or invalid types 6/7). */
   case UnsupportedWireType = 'unsupported_wire_type';
   /** Wire value shape does not match its declared wire type. */
   case WireTypeMismatch = 'wire_type_mismatch';
   /** A proto3 `string` field contained ill-formed UTF-8 bytes on encode or decode. */
   case InvalidUTF8 = 'invalid_utf8';
   /** An integer value exceeded the bit-width or signedness bounds of its proto3 type. */
   case IntegerOverflow = 'integer_overflow';
   /** A PHP value or message state violated its proto3 field contract. */
   case InvalidValue = 'invalid_value';
   /** Encoded or decoded wire payload exceeded the configured byte limit. */
   case SizeExceeded = 'size_exceeded';
   /** Submessage nesting exceeded the configured recursion depth limit. */
   case DepthExceeded = 'depth_exceeded';
   /** Total decoded fields, repeated items, map entries and unknown fields exceeded the budget. */
   case ElementsExceeded = 'elements_exceeded';
   /** Message class metadata (`#[Field]`, `#[Map]`, `#[OneOf]`, property types) is invalid. */
   case InvalidSchema = 'invalid_schema';
   /** A length-delimited prefix was negative or exceeded the signed 32-bit maximum. */
   case InvalidLength = 'invalid_length';
   /** A packed repeated payload had an invalid byte size or malformed element boundary. */
   case InvalidPacked = 'invalid_packed';
}
