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


use Bootgly\ABI\Data\Protobuf\Message\Unknown;


/**
 * Base class for concrete proto3 message models.
 *
 * Subclasses declare public typed properties annotated with `#[Field]`,
 * `#[Map]` and `#[OneOf]` and are serialized/deserialized through
 * `Protobuf::encode()` and `Protobuf::decode()`.
 *
 * Explicit `optional` fields, `#[OneOf]` members and singular submessages use
 * nullable properties defaulting to `null`: `null` marks an unset field, while
 * any non-null value (including `0`, `0.0`, `''`, `false` or an empty
 * submessage) is actively serialized on the wire.
 */
abstract class Message
{
   // * Data
   /**
    * Unknown wire fields captured in wire order during decode and re-emitted
    * verbatim at the end of `Protobuf::encode()`.
    *
    * @var array<int,Unknown>
    */
   public array $Unknowns = [];
}
