<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Connections;


/**
 * Multi-listener accept contract for a `WPI\Connections` registry.
 *
 * Implemented alongside `WPI\Connections` when one event loop watches several
 * listening sockets on the same connection registry: the loop passes the exact
 * ready listening socket, total ready listeners (`$share`), remaining ready
 * listeners in this pass (`$remaining`), and optionally the pass's active ready
 * listener list (`$batch` at pass start) to `receive($Socket, $share, $remaining, $batch)`,
 * keeping `WPI\Connections::connect()` zero-arg and 1.x subclass-compatible.
 */
interface Acceptor
{
   /**
    * Accept pending connections on `$Socket`.
    *
    * @param mixed $Socket            Ready listening stream resource.
    * @param int   $share             Total simultaneously ready listeners sharing
    *                                 this pass's accept burst budget (`>= 1`).
    * @param int   $remaining         Ready listeners still to be served in this
    *                                 pass, including this one (`1..$share`).
    * @param array<int,mixed> $batch  Active ready listener resources in this pass
    *                                 (passed at pass start for exact per-protocol
    *                                 budgeting; empty on single-listener or
    *                                 subsequent calls in the pass).
    *
    * @return bool Whether at least one connection was admitted.
    */
   public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool;
}
