<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use Bootgly\ABI\Events\Emitter\Observing;


/**
 * Queue domain events, dispatched through `Emitter::$Instance`.
 *
 * Observational (`Observing`): a throwing listener is reported via
 * `Throwables::notify()` and never interrupts job delivery or re-triggers a
 * completed job.
 *
 * Each case is an event-identity singleton (keyed by `spl_object_id`):
 * - `Dispatch`  — a job was enqueued. Payload: `$queue` (string), `Job`.
 * - `Processed` — a job ran successfully. Payload: `Job`, `$durationMs` (float).
 * - `Failed`    — a job threw. Payload: `Job`, `Throwable`, `$willRetry` (bool).
 */
enum Events implements Observing
{
   case Dispatch;
   case Processed;
   case Failed;
}
