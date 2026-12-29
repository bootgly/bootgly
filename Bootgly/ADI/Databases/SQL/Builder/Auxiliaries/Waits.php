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
 * SQL row locking behaviors on a row another transaction holds.
 */
enum Waits: string
{
   /** Fail the statement at once. */
   case Never = 'NOWAIT';
   /** Leave the locked rows out of the result. */
   case Skip = 'SKIP LOCKED';
}
