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
 * SQL row locking modes.
 */
enum Locks: string
{
   case KeyShare = 'FOR KEY SHARE';
   case NoKeyUpdate = 'FOR NO KEY UPDATE';
   case Share = 'FOR SHARE';
   case Update = 'FOR UPDATE';
}
