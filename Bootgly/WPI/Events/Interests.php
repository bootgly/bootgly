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
 * Optional capability of an event loop: tell what it watches a socket for.
 *
 * A connection that has to watch its socket for something else for a while (a
 * TLS session that waits for its peer before it writes on) puts back what was
 * watched before, and only the loop knows that: the protocols above register
 * their sockets in it directly.
 *
 * A loop that implements it is detected with `instanceof`, as `Capacity` is, so
 * a loop written before this capability existed stays valid.
 *
 * @internal Between the loops and the connections of the framework: not an API
 *    for applications yet.
 */
interface Interests
{
   /**
    * Tell whether a socket is registered for a flag.
    *
    * @param resource $Socket
    * @param int $flag `EVENT_CONNECT`, `EVENT_READ` or `EVENT_WRITE`.
    *
    * @return bool Whether `add()` registered it and no `del()` removed it since.
    *    False for any other flag. A Fiber that awaits the socket does not count.
    */
   public function find ($Socket, int $flag): bool;
}
