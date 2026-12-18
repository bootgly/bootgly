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
 * SQL text matching modes.
 */
enum Matches
{
   /** Literal substring match (`%escaped%`), case-sensitive. */
   case Contains;
   /** Literal substring match (`%escaped%`), case-insensitive. */
   case ContainsInsensitive;
   /** Literal suffix match (`%escaped`), case-sensitive. */
   case EndsWith;
   /** Literal suffix match (`%escaped`), case-insensitive. */
   case EndsWithInsensitive;
   /** Explicit `LIKE` pattern match, case-insensitive. */
   case Insensitive;
   /** Explicit `LIKE` pattern match, case-sensitive. */
   case Like;
   /** Literal prefix match (`escaped%`), case-sensitive. */
   case StartsWith;
   /** Literal prefix match (`escaped%`), case-insensitive. */
   case StartsWithInsensitive;
   /** Full-text search match. */
   case Text;
}
