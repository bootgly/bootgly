<?php

namespace Bootgly\WPI\Events;

use Bootgly\ACI\Tests\Suite;

// The `Poll` event loop (PHP 8.6's `Io\Poll`) against the contract `Select` keeps.
// Every case but 1.1 is skipped where PHP has no `Io\Poll` (PHP < 8.6);
// `BOOTGLY_REQUIRE_IO_POLL=1` runs them anyway, so a missing `Io\Poll` fails.
return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-poll_construction',
      '1.2-poll_capacity',
      '1.3-poll_admission',
      '1.4-poll_regular_files',
      '1.5-poll_timers',
      '1.6-poll_signals',
      '1.7-poll_fibers',
      '1.8-poll_closed_descriptors',
      '1.9-poll_fork',
      '1.10-poll_deadlines',
      '1.11-poll_destroy',
      '1.12-poll_tls',
      '1.13-poll_connect',
      '1.14-poll_wiring',
      '1.15-poll_high_fd_clients',
      '1.16-poll_fiber_lifecycle',
      '1.17-poll_teardown_and_wrappers',
      '1.18-poll_async_signals',
      '1.19-poll_wave_fairness',
      // # 1.5.0: Delay sleeper seat (Response::sleep())
      '1.20-poll_delay_seat',
   ]
);
