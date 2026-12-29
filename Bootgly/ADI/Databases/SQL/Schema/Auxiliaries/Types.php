<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Schema\Auxiliaries;


/**
 * Portable column type intents for schema compilation.
 */
enum Types
{
   case BigInteger;
   case Boolean;
   case Char;
   case Date;
   case Decimal;
   case Float;
   case Integer;
   case Json;
   case JsonB;
   case SmallInteger;
   case String;
   case Text;
   case Time;
   /** Zoneless timestamp (PostgreSQL `TIMESTAMP`; MySQL `TIMESTAMP` by default, or `DATETIME` when `datetime` is enabled; SQLite `TEXT`). */
   case Timestamp;
   /** Timestamp with time zone (PostgreSQL `TIMESTAMPTZ`; MySQL `TIMESTAMP`, stored as UTC; SQLite `TEXT`). */
   case Timestamptz;
   case Uuid;
}
