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
      '1.1-connect_bounded',
      '1.2-shutdown_hook_fork_isolation',
      '1.3-embedded_mode_isolation',
      '1.4-instance_state_isolation',
      '1.5-reactor_adoption',
      '2.1-pool_lifecycle',
      '2.2-pool_capacity',
      '2.3-pool_health',
      '3.1-writing_accounting',
      // # 1.4.x: the TLS passphrase never reaches a debug dump nor a stack trace
      '4.1-redaction_dumps',
      '4.2-redaction_traces',
      // # 1.4.x: the wire buffers of a connection never reach a debug dump
      '4.3-redaction_buffers',
      // # 1.4.x: a name is resolved before the dial, its addresses dialed in turn
      '5.1-dial_literals',
      '5.2-dial_names',
      '5.3-dial_fallback',
      '5.4-dial_budget',
      '5.5-suspects',
      '5.6-dial_tls',
      '5.7-dial_parked',
      '5.8-dial_edges',
      // # 1.4.x: a connect hook that closes its connection ends the dial, blaming no address
      '5.9-dial_hook',
      // # 1.4.x: a failed TLS write fails the connection at once instead of spinning
      '3.2-dead_tls_write',
      // # 1.5.0: timed reading() exits on peer EOF, honors float timeouts, rejects non-finite timeouts
      '3.3-reading_timeout_and_eof',
      // # 1.5.9: a TLS session that waits for the opposite of what the socket is ready for spins no loop
      '3.4-tls_crossed_waits',
      '3.5-tls_small_send_buffer',
      // # 1.5.9: a dial belongs to the origin it started for: another one configured meanwhile ends it
      '5.10-dial_configured',
      // # 1.6.0 (E5): $Resolution receives the target port and vets IP literals when $resolveLiterals is true
      '5.11-dial_literals_and_port',
      // # 1.6.0 (HCLI-35): Pool::check() drains parked TLS close_notify on multiplexed connections
      '2.4-pool_check_tls_close_notify',
   ]
);
