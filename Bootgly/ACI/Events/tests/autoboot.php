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

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // ! PHP 8.5's tracing JIT crashes this suite with SIGSEGV (PHP-7 / EVENTS-8
   //   engine defect): run this suite isolated with the JIT off until fixed
   JIT: false,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-timer-rearm-collision',
      '1.2-timer-status',
      // # 1.0.x (BG-H7-4, BG-H7-9, EVENTS-3): tick() cancels, contains and reports
      '1.3-timer-dispatch',
      // # 1.5.0: portable worker loop over ABI Selector
      '2.1-watcher-readiness',
      '2.2-watcher-timers',
      '2.3-watcher-signals',
      '2.4-watcher-fibers',
      '2.5-watcher-delay',
      // # 1.5.0: backend-agnostic Guard and Timers primitives
      '3.1-guard-and-timers',
      // # 1.5.0: min-heap one-shots and the Delay scheduler token
      '3.2-timers-heap',
      // # 1.5.0: O(1) FIFO fast-lane for monotonic sleep() merged 2-way with MonotonicSchedule
      '3.3-timers-sleep_queue',
   ]
);
