<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events\Cancellation;


use Bootgly\WPI\Endpoints\Servers\Disconnecting;


/**
 * A final exchange/owner that carries its active cancellation lease directly
 * on itself instead of through `Cancellation::$Owners`.
 *
 * `Cancellation::fetch()` reads `$Lease` and treats it as active only while
 * the token is unsettled, so `Cancellation::settle()` invalidates every direct
 * carrier in one boolean write without weak-reference bookkeeping or teardown
 * churn on short-lived objects.
 *
 * @internal
 */
interface Lease
{
   public null|Disconnecting $Lease { get; }

   public function claim (Disconnecting $Token): null|Disconnecting;
}
