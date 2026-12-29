<?php


use Bootgly\ACI\Tests\Suite;


return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   suiteName: __NAMESPACE__,
   // * Data
   tests: [
      '1.1-handshake',
      '2.1-frame',
      '2.2-utf8',
      '3.1-request',
      '4.1-multiclient',
      '5.1-handshake_timeout',
      '5.2-reconnect_budget',
      '5.3-backpressured_send',
      '5.4-monotonic_timer',
      '5.5-close_drain_timeout',
      // # Security H4 — compressed output must be bounded during inflation
      '6.1-decompression_limit',
      // # Security H8 — malformed DEFLATE warnings stay inside the protocol
      '6.2-decompression_warning',
      // # Security H8 — async signals must not cross warning isolation
      '6.3-inflater_signal_guard',
      // # H-WS-1 — the shared RFC 7692 Deflater honors context takeover
      '6.4-deflater',
      // # Server PINGs never grow a backpressured queue; the pre-101 head is capped
      '5.6-pong_coalescing',
      '5.7-handshake_head_cap',
      // # 1.3.x: the supervisor and the one-shot deadlines ride the client loop — one timer owner
      '5.8-session_timer_owner',
      // # 1.4.x: the upgrade credentials never reach a debug dump nor a stack trace
      '7.1-redaction_dumps',
      '7.2-redaction_traces',
      // # 1.5.9: the same origin configured again does not end a dial that waits
      '8.1-configure_origin',
      // # 1.5.9: the headers of one origin never reconnect to another
      '8.2-reconnect_origin',
      // # 1.5.9: a dial that fails in the TLS handshake schedules one reconnection
      '8.3-reconnect_once',
      // # 1.6.0 (E5): $Resolution port + opt-in $resolveLiterals on WS_Client_CLI
      '8.4-resolution_literals_and_port'
   ]
);
