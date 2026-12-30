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


use Attribute;

use Bootgly\ABI\Data\Protobuf\Failure\Kinds;


/**
 * Groups mutually exclusive `#[Field]` properties into a proto3 `oneof`.
 *
 * Every member property must be nullable and default to `null`. A non-null
 * value activates that member (even when equal to its type default such as `0`,
 * `''`, `false` or an empty submessage); decoding a later member in the same
 * group resets the previously active member back to `null`.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class OneOf
{
   // * Config
   /** Non-empty oneof group identifier within the owning message. */
   public private(set) string $group;


   /**
    * @param string $group Non-empty oneof group name.
    *
    * @throws Failure When `$group` is empty.
    */
   public function __construct (string $group)
   {
      // ? Guard empty group name
      if ($group === '') {
         throw new Failure(
            Kinds::InvalidSchema,
            'Protobuf #[OneOf] group name must not be empty.'
         );
      }

      // * Config
      $this->group = $group;
   }
}
