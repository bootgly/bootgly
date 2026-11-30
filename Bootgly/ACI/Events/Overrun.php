<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


namespace Bootgly\ACI\Events;


use Throwable;


/**
 * A Throwable delivered to work that outran its time budget while parked on
 * the event loop — the deadline elapsed before the work answered.
 *
 * It lets a lower layer tell a budget overrun from any other failure without
 * knowing the platform that delivered it: a JSON-RPC dispatcher, for one,
 * answers it as a timeout instead of an internal error.
 */
interface Overrun extends Throwable
{
   /** The budget that elapsed, in seconds. */
   public int|float $timeout { get; }
}
