<?php


use Bootgly\ACI\Tests\Suite;


return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: 'HTTP_Client_CLI Atomic',
   tests: [
      'Request/' => [
         '1.1-construct-defaults',
         '1.2-invoke-get_request',
         '1.3-invoke-post_json_body',
         '1.4-invoke-post_string_body',
         '1.5-encode-raw_http_string',
         '1.6-reset-state',
         '1.7-configure-ssl_options',
         '1.8-invoke-invalidates_encoded',
      ],
      'Request/Raw/' => [
         '2.1-header-set_get',
         '2.2-header-append',
         '2.3-header-remove',
         '2.4-header-build',
         '2.5-body-encode_raw',
         '2.6-body-encode_json',
         '2.7-body-encode_form',
      ],
      'Response/' => [
         '3.1-construct-defaults',
         '3.2-header-define_and_get',
         '3.3-header-multi_value',
         '3.4-reset-state',
      ],
      'Response/Raw/' => [
         '4.1-body-decode_json',
         '4.2-body-decode_default',
      ],
      '5.1-pretest-fail_closed',
      'Response/Decoders/' => [
         '6.1-decoder-content_length_consumed',
         '6.2-decoder_chunked-ownership',
         '6.3-decoder_chunked-overflow',
         '6.4-decoder_chunked-size_line',
         // # 1.0.x (M2): strict response framing, head and chunk-line caps
         '6.5-decoder-response_framing',
         '6.6-decoder_chunked-line_limits',
         // # 1.0.x (H-HCLI-4): a waiting body is collected, never re-parsed
         '6.7-decoder_waiting-collect',
         // # 1.4.0 (HCLI-32): an incomplete chunked body drains decoded bytes
         '6.8-decoder_chunked-drain',
      ],
      // ! Client-level cases the E2E harness cannot host: event-driven mode is
      //   process-wide and its request() returns the client, not a Response.
      //   Each of these forks its own origin and drives its own reactor.
      '7.1-event_driven-repeated_pair',
      '7.2-event_driven-post_bodies',
      '7.3-event_driven-two_origins',
      '7.4-follow-redirect_failed_veto',
      '7.5-event_driven-reconfigure_origin',
      '7.6-construct-unconfigured_origin',
      '8.1-embedded-reactor_gates',
      '8.2-embedded-scrap_reuse',
      '8.3-embedded-retry_scrap',
      '8.4-embedded-starvation',
      '8.5-embedded-starvation_race',
      // # Security audit H3 — request-line injection must stop before wire.
      '9.1-request_line_injection',
      '9.2-event_driven_memo_integrity',
      // # 1.0.x: the lock-step client harness accounts for every case
      '9.3-harness_lock_step',
      // # 1.0.x (M2): a refused response still reaches the event-driven callback
      '9.4-event_driven-failure_callback',
      // # 1.0.x (M3): redirect destination policy — each case forks its own
      //   origins from `fixtures/origin.php`
      '10.1-redirect-destination_policy',
      '10.2-redirect-cross_origin_headers',
      '10.3-redirect-location_targets',
      '10.4-redirect-same_origin_legs',
      '10.5-redirect-hop_cap',
      '10.6-redirect-tls_across_origins',
      '10.7-redirect-event_driven_and_batch',
      // # 1.0.x (M3): payload-only clear, anchored default headers
      //   (appended last to keep every case index above stable)
      'Request/1.9-clear-payload_only',
      'Request/1.10-encode-anchored_defaults',
      '10.8-redirect-pin',
      '10.9-redirect-event_driven_hop_count',
      '10.10-redirect-target_limit',
      // # 1.0.x: a peer-forced HTTP/2 control flood closes the connection;
      //   a write-stalled h2 connection is closed on timeout, never pooled
      '11.1-h2-control_flood',
      '11.2-h2-timeout_stalled_close',
      // # 1.4.x: the credential headers, the encodings, the wire buffers and the
      //   TLS passphrase never reach a debug dump nor a stack trace
      '12.1-redaction_dumps',
      '12.2-redaction_traces',
      // # 1.4.x: a throw into a parked drain() (a deferral `Timeout`) ends the
      //   batch — the next request() is sent, never returned empty
      '8.6-embedded-drain_throw',
      // # 1.4.x: a response timeout beyond the nanosecond range is never an overflowed deadline
      '13.1-response_timeout_range',
      // # 1.5.0: the E2E harness listens before it forks its mock server
      '9.5-harness-listen_refusal',
      // # 1.5.7: a request that changes connection keeps the loop until it is placed or
      //   fails, and over HTTP/2 a POST the origin may have processed is never sent again
      '11.3-h2-replay_held',
      // # 1.5.7: a request lost with its reused HTTP/1.1 connection goes out again only when
      //   its method is idempotent, or when none of it was sent
      '14.1-reuse-lost_connection',
      // # 1.5.7: a request that waits for an HTTP/2 stream always ends, and one made for an
      //   origin is never sent to the next one the client is configured for
      '11.4-h2-queued_wait',
      '7.7-configure-pending_requests',
      // # 1.5.7: a queued request leaves by any connection of the pool that can take it, and the
      //   requests of an embedded client wait and end by the same rules
      '11.5-h2-queued_pool',
      '8.7-embedded-waiting_requests',
      // # 1.5.9: a request never goes to an origin it was not made for, whatever the client was
      //   doing when another one was configured
      '7.8-configure-in_use',
      // # 1.5.9: an event-driven request is sent once, whatever its callback does, and each
      //   connection keeps its own answer; `abort()` reaches a request whose dial still waits
      '7.9-event_driven-asked_requests',
      '8.8-embedded-abort_dial',
      // # 1.5.9: `configure()` and `abort()` reach a queued request held while another one is dialed
      '11.6-h2-held_request',
      // # 1.5.9: the same between any two steps of a call, where only a signal handler can come
      '7.10-configure-by_signal',
      // # 1.6.0 (Phase 3): case-insensitive headers, chunk extensions/trailers, per-call cancel,
      //   HTTP/1.1 + HTTP/2 streaming, idleTimeout, re-entrancy, HCLI-49 TLS truncation, HCLI-12
      'Request/Raw/2.8-header-case_insensitive',
      'Response/Decoders/6.9-decoder_chunked-extensions_trailers',
      '15.1-streaming-cancel',
      '15.2-streaming-h1_sink_source_backpressure',
      '15.3-streaming-h2_flow_pingpong_trailers',
      '15.4-streaming-errors_idle_reentrancy_replay',
      '15.5-tls-unclean_eof_and_hcli12',
      // # 1.6.0 (E5): $Resolution port + opt-in $resolveLiterals enforced across redirect hops
      '10.11-redirect-resolution_literals_and_port',
      // # 1.6.0 (HCLI-35, HCLI-56): early final responses, Expect without 100, and parked H2 TLS close_notify
      '15.6-early_response_expect_and_h2_parked_close',
      // # 1.6.0: Outbound SSRF Guard, per-hop redirect veto, typed refusal & peer address
      '16.1-guard-unit_and_pre_dns',
      '16.2-guard-ssrf_redirects_pinning',
   ]
);
