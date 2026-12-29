<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Builder\Auxiliaries;


/**
 * SQL dialect feature capabilities.
 */
enum Capabilities
{
   /**
    * A `HAVING` that names a selected column by its alias. One that does not
    * repeats the column or the expression.
    */
   case Alias;
   /** `ON CONFLICT ... DO UPDATE SET ... WHERE <condition>`. */
   case ConflictCondition;
   /** `ON CONFLICT ON CONSTRAINT <name>`. */
   case ConflictConstraint;
   /** `SELECT DISTINCT ON (...)`. */
   case DistinctOn;
   /** `FULL JOIN`. */
   case FullJoin;
   /** The `FOR NO KEY UPDATE` and `FOR KEY SHARE` lock strengths. */
   case KeyLock;
   /** Row locks (`FOR UPDATE`, `FOR SHARE`) and their modifiers. */
   case Lock;
   /** `RETURNING` output columns. */
   case Output;
   /** An upsert that names the unique key it answers. */
   case Target;
   /** An upsert that updates on a conflict with any unique key. */
   case Untargeted;
   /** Upsert handling. */
   case Upsert;
}
