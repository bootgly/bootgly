<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events;


/**
 * Optional capability of an event loop: how many descriptors it can watch at
 * once.
 *
 * A loop that implements it is detected with `instanceof`, as with the ACI
 * capabilities (`Repeating`, `Signalling`): `Events` itself gains no member,
 * so a loop written before this capability existed stays valid, and the
 * server's admission reserves from `Select::CAPACITY` for it.
 */
interface Capacity
{
   /**
    * Descriptors this loop can watch at once — the ceiling the server's
    * admission (`TCP_Server_CLI::$headroom`) reserves from: `Select::CAPACITY`
    * entries per table for `Select`, and the process's remaining open-file
    * budget (`soft RLIMIT_NOFILE - open`, or `PHP_INT_MAX` when unlimited)
    * for `Poll`.
    */
   public int $capacity { get; }
}
