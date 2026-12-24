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


use function str_contains;
use BackedEnum;
use InvalidArgumentException;
use Stringable;


/**
 * SQL builder identifier aliasing helpers.
 */
trait Aliasable
{
   /**
    * Render one aliased identifier reference when present.
    */
   abstract private function target (string $identifier, bool $exact = true): string;

   /**
    * Number one expression with bound values.
    */
   abstract private function register (Expression $Expression): int;

   /**
    * Quote one enum or object identifier.
    *
    * An expression with bound values answers a token, which the builder
    * replaces where the text is written. `$naming` is for the places that
    * only take a name.
    */
   private function identify (BackedEnum|Stringable $Identifier, bool $naming = false): string
   {
      if ($Identifier instanceof Expression) {
         if ($Identifier->values !== []) {
            if ($naming) {
               throw new InvalidArgumentException('SQL name cannot be an expression with bound values.');
            }

            return "\0{$this->register($Identifier)}\0";
         }

         $identifier = $Identifier->SQL;
         $this->raws[] = $identifier;
      }
      // ? Its SQL text would be quoted as one name and its parameters lost.
      else if ($Identifier instanceof Query) {
         throw new InvalidArgumentException('SQL identifier cannot be a compiled query.');
      }
      else {
         $identifier = Identifier::quote($Identifier, $this->Dialect);
      }

      // ? No engine takes a NUL, and it delimits the tokens above.
      if (str_contains($identifier, "\0")) {
         throw new InvalidArgumentException('SQL identifier cannot hold a NUL byte.');
      }

      // :
      return $identifier;
   }

   /**
    * Quote a list of enum or object identifiers.
    *
    * @param array<array-key,BackedEnum|Stringable> $Identifiers
    *
    * @return array<int,string>
    */
   private function quote (array $Identifiers): array
   {
      $quoted = [];

      foreach ($Identifiers as $Identifier) {
         $quoted[] = $this->identify($Identifier);
      }

      return $quoted;
   }

   /**
    * Render aliased identifiers when present.
    */
   private function render (string $identifier, bool $table = false): string
   {
      $alias = $table
         ? $this->tableAliases[$identifier] ?? null
         : $this->columnAliases[$identifier] ?? $this->expressionAliases[$identifier] ?? null;
      // @ Asked for each name of a statement: most have no alias to look for.
      $target = $this->tableAliases === [] ? $identifier : $this->target($identifier, exact: false);

      if ($alias === null) {
         return $target;
      }

      return "{$target} AS {$alias}";
   }

   /**
    * Render a list of aliased identifiers when present.
    *
    * @param array<int,string> $identifiers
    *
    * @return array<int,string>
    */
   private function map (array $identifiers): array
   {
      $rendered = [];

      foreach ($identifiers as $identifier) {
         $rendered[] = $this->render($identifier);
      }

      return $rendered;
   }

   /**
    * Render a list of aliased identifier references when present.
    *
    * @param array<int,string> $identifiers
    *
    * @return array<int,string>
    */
   private function refer (array $identifiers): array
   {
      $rendered = [];

      foreach ($identifiers as $identifier) {
         $rendered[] = $this->target($identifier);
      }

      return $rendered;
   }

   /**
    * Promote a pending column alias into a table alias.
    */
   private function promote (string $table): void
   {
      if (isset($this->columnAliases[$table]) === false) {
         return;
      }

      $this->tableAliases[$table] = $this->columnAliases[$table];
      unset($this->columnAliases[$table]);
   }
}
