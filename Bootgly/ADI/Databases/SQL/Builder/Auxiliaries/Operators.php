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
 * SQL filter operators.
 */
enum Operators: string
{
   case Any = 'ANY';
   case Between = 'BETWEEN';
   case Distinct = 'IS DISTINCT FROM';
   case Equal = '=';
   case Greater = '>';
   case GreaterOrEqual = '>=';
   case In = 'IN';
   case IsFalse = 'IS FALSE';
   case IsNotNull = 'IS NOT NULL';
   case IsNull = 'IS NULL';
   case IsTrue = 'IS TRUE';
   case Less = '<';
   case LessOrEqual = '<=';
   case NotAny = 'NOT ANY';
   case NotBetween = 'NOT BETWEEN';
   case NotDistinct = 'IS NOT DISTINCT FROM';
   case NotIn = 'NOT IN';
   case Unequal = '<>';
}
