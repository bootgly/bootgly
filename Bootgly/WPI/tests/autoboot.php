<?php

namespace Bootgly\WPI;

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
      '1.1-sapi',
      // # 1.6.0: on TLS, asking a peer for its end never hides a record from the loop
      '1.2-tls_end_probe',
      // # 1.6.0: Foreground launch warns on refused storage and confirm() keeps loose chains
      '1.3-demotable-foreground-refusal',
   ]
);
