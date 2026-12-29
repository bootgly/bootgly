<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Syntax;


use Attribute;


/**
 * Marks a constructor or method parameter whose non-default value relaxes a
 * security default.
 *
 * When `Rules::Relaxations` is enabled in `bootgly.Lint.php`, every static
 * call site (`new X(...)` or `X::method(...)`) that passes a non-default or
 * dynamic value for a `#[Relaxation]` parameter fails `bootgly lint check`
 * unless the call's file records an `Exemption` with a reason.
 *
 * Passing the exact secure default explicitly (for example `anonymous: false`
 * or `origins: []`) is not reported.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Relaxation
{
   // * Config
   /** What security guarantee a non-default value relaxes, shown in lint reports */
   public readonly string $description;


   /**
    * @param string $description What security guarantee this parameter relaxes
    */
   public function __construct (string $description = '')
   {
      // * Config
      $this->description = $description;
   }
}
