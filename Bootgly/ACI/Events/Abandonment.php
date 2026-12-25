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
 * A Throwable delivered to work whose caller left and will receive no answer —
 * a client disconnect or request cancellation.
 *
 * It lets a lower layer stop dispatching further work on the same call without
 * knowing the platform that delivered it: a JSON-RPC dispatcher, for one,
 * lets it unwind out of a batch instead of reporting an internal error and
 * starting the remaining calls.
 */
interface Abandonment extends Throwable
{
}
