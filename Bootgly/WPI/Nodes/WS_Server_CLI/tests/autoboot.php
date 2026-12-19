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
      '1.2-handshake-fallback',
      '2.1-frame',
      // # Cross-worker relay mailbox (WS-1)
      '3.1-relay',
      // # Relay fork topology (bus inheritance + both constructor roles)
      '3.2-relay_fork',
      // # Security H4 — compressed output must be bounded during inflation
      '4.1-decompression_limit',
      // # WS-6 — hot reloads never accumulate the bus sockets
      '3.3-relay_bus_reload',
      // # M4 — unfinished messages are time-bounded and charged to the worker ledger
      '5.1-message_deadline',
      '5.2-carry_budget',
      '5.3-reassembly_budget',
      '5.4-message_deadline_live',
      '5.5-inbound_share_eviction',
      // # H-WS-1 — compressed sessions hold no zlib context of their own
      '4.2-compression_contexts',
      // # 1.3.x: the heartbeat supervisor rides the worker loop's recurring timers — one timer owner
      '5.6-session_timer_owner',
      // # A message handler failure the server survives is reported (the `exceptions` channel)
      '6.1-message_failure_report',
      // # 1.4.x: the upgrade credentials never reach a debug dump nor a stack trace
      '7.1-redaction_dumps',
      '7.2-redaction_traces',
      // # 1.4.x: a route's WebSocket endpoint (one port) — per-endpoint policy, negotiation, session
      '8.1-session_policy',
      '8.2-upgrade_negotiate',
      '8.3-upgrade_session',
      '8.4-session_close_retire',
      '8.5-session_close_live',
      // # 1.4.x: the cross-worker bus — close-on-exec datagram pairs, a full peer never blocks (WS-17), one wiring per process
      '8.6-relay_bus',
      // # 1.4.x: a route's WebSocket endpoint on a live HTTP node (one port)
      '8.8-upgrade_live_handshake',
      '8.9-upgrade_live_stack',
      '8.10-upgrade_live_unswitched',
      '8.11-upgrade_live_deferred',
      '8.12-upgrade_live_drain',
      '8.13-upgrade_live_workers',
      '8.14-upgrade_live_peers',
      '8.15-upgrade_live_capacity',
      // # The framer under the tracing JIT, on both nodes
      '8.16-upgrade_live_jit',
      // # The upgrade predicate survives configure(), whatever the order
      '8.18-handshake_predicate_order',
      // # The retire pass and the HTTP node's upgrade teardown
      '8.19-retire_pass_teardown',
      // # 1.4.16: H-WS-7 — control/fragment offset loop, RFC 6455 §5.5.3 PONG coalescing, PING flood 1008
      '8.20-ping_flood_and_coalescing',
      // # 1.4.16: H-WS-8 — 0-byte fragment deadline/cap, unsolicited PONG cap, zero-copy offset pipeline
      '8.21-zero_byte_and_pong_hardening',
      // # 1.5.0: H-WS-6 — Allowed origins on the dedicated WebSocket server (canonical Origin, Configs::$origins, ordering, startup warning, live E2E)
      '8.22-allowed_origins',
      '8.23-allowed_origins_live',
      // # 1.5.2 (Phase 2A): lazy Session::$Buffers (0 allocations on idle/unfragmented traffic, 640 B bin & PATCH BC)
      '5.7-session_lazy_buffers',
      // # Keep last: the suite leaves no upgrade registry, relay or drain state behind
      '8.17-upgrade_state_clean'
   ]
);
