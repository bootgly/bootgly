<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL;


use function strlen;
use function strspn;
use InvalidArgumentException;

use Bootgly\ADI\Databases\SQL\Builder;
use Bootgly\ADI\Databases\SQL\Builder\Classifier;
use Bootgly\ADI\Databases\SQL\Builder\Query;


/**
 * Normalized SQL text and parameters.
 */
class Normalized
{
   // * Config
   public private(set) string $SQL;
   /** @var array<int|string,mixed> */
   public private(set) array $parameters;

   // * Data
   private null|Query $Query = null;

   // * Metadata
   /**
    * Whether a replica may answer it. The text is classified when somebody
    * asks, which only a database with replicas does.
    */
   public bool $reading {
      get => $this->read ??= $this->Query === null
         ? Classifier::check($this->SQL)
         : $this->Query->reading;
   }
   private null|bool $read = null;


   /**
    * Normalize raw SQL, a builder, or a compiled query.
    *
    * @param string|Builder|Query $query
    * @param array<int|string,mixed> $parameters
    */
   public function __construct (string|Builder|Query $query, array $parameters = [])
   {
      if ($query instanceof Builder) {
         $query = $query->compile();
      }

      if ($query instanceof Query) {
         // ? One operation executes one statement: never drop follow-up statements.
         if ($query->Followers !== []) {
            throw new InvalidArgumentException(
               'SQL query() runs one statement at a time: iterate $Query->split() in order, or return the Query from a migration or seeder.'
            );
         }

         // * Data
         $this->Query = $query;

         $parameters = $query->parameters;
         $query = $query->SQL;
      }

      // ? The characters `trim()` takes, with no copy of the text
      if (strspn($query, " \n\r\t\v\0") === strlen($query)) {
         throw new InvalidArgumentException('SQL cannot be empty.');
      }

      // * Config
      $this->SQL = $query;
      $this->parameters = $parameters;
   }
}
