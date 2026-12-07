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
 * A protocol unit attached to `Packages::$decoded` that holds its connection
 * open on its own — a WebSocket Session — and must be told to leave when the
 * worker stops serving.
 *
 * A request/response connection ends by itself once its exchange is answered;
 * a resident one never does. The transport calls `retire()` on every resident
 * unit when a worker drains (a recycle, a reload) or stops, so the unit ends
 * its protocol politely — a WebSocket Session sends `1001 Going Away` — instead
 * of being cut when the drain gives up.
 */
interface Resident
{
   /**
    * End the protocol on this connection because the worker is leaving. It
    * must be idempotent and must not block: a unit already ending does
    * nothing.
    */
   public function retire (): void;
}
