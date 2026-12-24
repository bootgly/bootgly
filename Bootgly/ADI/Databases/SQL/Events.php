<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL;


use Bootgly\ABI\Events\Emitter\Observing;


/**
 * SQL database events, dispatched through `Emitter::$Instance`.
 *
 * - `Connected` — a SQL connection finished authenticating (driver-level,
 *   SQL only): told at once, before its first statement. Payload: the
 *   `Connection`.
 * - `Executed`  — a SQL operation resolved successfully (one async query
 *   completed). Payload: the `Operation` (carries `->SQL` and `->Result`).
 * - `Slow`      — a resolved query exceeded `Operation::$slow` seconds.
 *   Off by default (`$slow = 0.0` → zero overhead). Payload: the `Operation`,
 *   the elapsed seconds (float).
 * - `Failed`    — a SQL operation failed: a driver error, a framework
 *   refusal, or an issuer-reported write that did not land. Payload: the
 *   `Operation` (carries `->SQL`, `->error` and `->code`), or a copy of the
 *   failed attempt when another pool may run it again.
 *
 * Observing: all but `Connected` are emitted at the end of the pool call that
 * ended the operation (see `Announcements`), and that call may be another
 * caller's, so their listeners are isolated — a listener Throwable is reported,
 * never propagated into the engine.
 */
enum Events implements Observing
{
   case Connected;
   case Executed;
   case Slow;
   case Failed;
}
