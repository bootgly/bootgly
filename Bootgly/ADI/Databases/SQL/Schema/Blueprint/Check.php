<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Blueprint;


use function trim;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Builder\Expression;


/**
 * Table-level CHECK constraint definition.
 */
class Check
{
   // * Config
   public private(set) string|Expression $expression;
   public private(set) null|string $name;

   // * Data
   // ...

   // * Metadata
   // ...


   public function __construct (string|Expression $expression, null|string $name = null)
   {
      // ? An expression with bound values refuses to render as text: DDL binds none.
      if (trim((string) $expression) === '') {
         throw new InvalidArgumentException('Schema check expression cannot be empty.');
      }

      if ($name !== null && trim($name) === '') {
         throw new InvalidArgumentException('Constraint name cannot be empty.');
      }

      // * Config
      $this->expression = $expression;
      $this->name = $name;
   }
}
