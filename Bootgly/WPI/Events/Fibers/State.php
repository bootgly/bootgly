<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events\Fibers;


/**
 * Shared scalar loop state read directly by `Fibers` and `Poll\Kernel` without
 * per-check Closure frames on hot admission, dispatch, and wakeup paths.
 */
final class State
{
   // * Data
   public bool $direct = false;
   public bool $entered = false;
   public int $generation = 0;
   public int $mutations = 0;
   public bool $open = false;
   public int $pid = 0;
   public bool $running = true;
}
