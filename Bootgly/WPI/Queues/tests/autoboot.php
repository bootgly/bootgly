<?php

namespace Bootgly\WPI\Queues;

use Bootgly\ACI\Tests\Suite;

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
      // # Messenger adapter
      '1.1-messenger',
      // # HTTP loop: dispatch (request) → worker processes
      '1.2-dispatch-worker',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '1.3-boot_trace_redaction',
      // # 1.5.0: dispatch() throws RuntimeException on enqueue failure while push() returns false
      '1.4-dispatch-failure',
   ]
);
