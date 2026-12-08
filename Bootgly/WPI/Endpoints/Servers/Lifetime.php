<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Endpoints\Servers;


/**
 * A teardown scope that records its own closure.
 *
 * `Ownership` keeps a terminal tombstone for every closed scope so a late
 * `attach()` is notified at once instead of being stored against a dead
 * scope. A scope that states its closure itself needs no tombstone while no
 * owner ever attached to it: `Ownership::close()` writes none, and a late
 * `attach()` reads `$closed` and writes it then. An HTTP/2 stream is one —
 * most close with no owner, once per response.
 *
 * `$closed` must turn true before the scope calls `Ownership::close()`, and
 * never back: the registry reads it as the scope's terminal state. Back it
 * with a property only the scope writes (`public private(set)`), never a
 * computed hook — a flag that reads true on a live scope, or false again
 * after the close, would notify an owner early or never.
 */
interface Lifetime
{
   /**
    * Whether the scope has closed. It turns true once, before the scope
    * closes its `Ownership` registry entry, and stays true.
    */
   public bool $closed { get; }
}
