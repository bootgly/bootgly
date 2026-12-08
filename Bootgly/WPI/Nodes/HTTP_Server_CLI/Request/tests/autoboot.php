<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;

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
      '1.1-events',
      '1.2-attributes_bag',
      '1.3-assume_scrub_parity',
      '1.4-reset_scrub_parity',
      '1.5-end_cycle_scrub',
      '1.6-exchange_lifecycle',
      '1.7-copy_cookies_own_head',
      '1.8-shed_head',
      '1.9-capture_charges_head',
      '1.10-clean_frees_snapshot_token',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '1.11-request_dump_redaction',
      '1.12-basic_trace_redaction',
      // # 1.4.0: Exchange::finish() keeps the 1.3 Response forms beside the status code
      '1.13-exchange_finish_forms',
      // # 1.4.11: Request->raw carries the body before input is read; a
      //   never-decoded Request reads an empty head instead of throwing
      '1.14-raw_carries_body',
      '1.15-fresh_head_defaults',
      // # 1.4.13: an HTTP/2 head keeps its field lines through clone, build
      //   and append; append() refuses a field no decoder would accept
      '1.16-h2_head_edits',
   ]
);
