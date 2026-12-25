<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;


use Closure;

use Bootgly\ACI\Events\Readiness;


/**
 * Contract for response resources that need the response scheduler.
 */
interface Scheduling
{
   /**
    * Inject the response wait bridge.
    *
    * The bridge parks the Fiber of the work `defer()` started and returns the
    * response once it resumes. Called anywhere else — a route that awaits
    * directly, a job that already handed off — it suspends nothing and returns
    * at once, with `Response::$parked` false: a resource that loops on it must
    * then wait by itself, never call it again right away. It throws whatever
    * ends the wait: a `Timeout`, or an `Eviction` when eviction is enabled and
    * the client left.
    *
    * @param Closure(Readiness|resource|null):object $Wait
    */
   public function schedule (Closure $Wait): static;
}
