<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder;


use function array_values;
use function is_scalar;
use DateTimeInterface;
use InvalidArgumentException;
use Stringable;


/**
 * Trusted raw SQL expression escape hatch.
 *
 * With values, each `?` in the text marks one of them, in order, and the
 * builder binds it as a parameter of the statement; `??` writes a literal `?`
 * (a PostgreSQL JSONB operator). Marks inside string literals, quoted
 * identifiers and comments are text. With no values the text is used exactly
 * as written, `?` included.
 */
class Expression implements Stringable
{
   // * Config
   public private(set) string $SQL;
   /** @var array<int,mixed> */
   public private(set) array $values;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * Create one trusted SQL expression, with the values its `?` marks bind.
    *
    * @param array<array-key,mixed> $values
    */
   public function __construct (string $sql, array $values = [])
   {
      if ($sql === '') {
         throw new InvalidArgumentException('SQL expression cannot be empty.');
      }

      // ? What no driver can bind — a subquery, another expression, an array —
      //   is refused here, where the mistake is.
      foreach ($values as $value) {
         if ($value !== null && is_scalar($value) === false && $value instanceof DateTimeInterface === false) {
            throw new InvalidArgumentException('SQL expression values must be scalar, null or DateTimeInterface.');
         }
      }

      // * Config
      $this->SQL = $sql;
      $this->values = array_values($values);
   }

   /**
    * Render the trusted SQL expression.
    *
    * Text alone cannot carry bound values: an expression that has them is
    * refused instead of being printed with its marks.
    */
   public function __toString (): string
   {
      // ?
      if ($this->values !== []) {
         throw new InvalidArgumentException('SQL expression with bound values cannot be rendered as text.');
      }

      // :
      return $this->SQL;
   }
}
