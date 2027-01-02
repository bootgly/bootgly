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
      '1.1-sse_open_dead_connection',
      '1.2-timer_fork_hygiene',
      '1.3-response_code_contract',
      '1.4-connection_close_timer_release',
      '1.5-header_queued_clean_isolation',
      '1.6-stash_cookie_and_acme_guards',
      '1.7-router_dynamic_classification',
      '1.8-header_preset_transitions',
      '1.9-route_cache_key_vary_policy',
      '1.10-deferred_write_pipeline_retention',
      '1.11-pipeline_zero_consumed_guard',
      '1.12-decoder_waiting_request_binding',
      '1.13-decoder_owned_request_isolation',
      '1.14-decoder_cache_pipelined_batch_guard',
      '1.15-fragmented_head_reassembly',
      '1.16-decoder_cache_streaming_store_guard',
      '1.17-owned_request_reset_matrix',
      '1.18-connection_decoder_dispatch_invariant',
      '1.19-decoder_connection_template_lifecycle',
      // # Production header-block memo (audit N3) — the live suites all
      // run in the Test environment, which bypasses the memo entirely.
      '1.20-header_scan_memo_production_replay',
      '1.21-select_descriptor_admission',
      '1.22-pretest_fail_closed',
      '1.23-header_read_visibility',
      '1.24-vary_source_consolidation',
      '1.25-router_static_serve',
      '1.26-request_fields_method_agnostic',
      '1.27-request_input_keeps_streaming_fields',
      '1.28-decoder_empty_file_input',
      // # Ordered writer ownership of reject() bytes (TCP-3)
      '1.29-reject_ordered_writer_drain',
      '1.30-connection_teardown_owners',
      '1.31-http2_stream_teardown_owners',
      '1.32-select_context_cancellation',
      '1.33-cancellation_generation',
      // # Pay-for-use teardown tombstones (L4 review finding 2)
      '1.34-ownership_lean_tombstone',
      // # Eviction through recorded locations (L4 review finding 3)
      '1.35-select_eviction_locations',
      '1.36-select_parked_watermark',
      // # Terminal stream teardown (L4 review finding 7)
      '1.37-http2_stream_close_terminality',
      // # BG-20: the idle reaper vs retained deferred work
      '1.38-ownership_check',
      '1.39-connection_expire_ownership',
      // # BG-20: a Throwable delivered at a parked Fiber's wait point
      '1.40-select_interrupt',
      // # BG-20: the documented server-wide deferral budget knob
      '1.41-configure_deferred_timeout',
      // # BG-20: prompt release of evicted generations (finally, never catch)
      '1.42-select_graveyard_reap',
      // # BG-15: the request a Response answers is readable, never writable, never shadowed
      '1.43-response_request_exposure',
      // # BG-14: the middleware chain a deferred Route carries, only while its dispatch runs
      '1.44-route_middlewares_snapshot',
      // # Warmup hang root cause: readiness parks woken by sibling-context completions
      '1.45-database_completion_wake',
      // # BG-23: the upload counter follows the server that boots (init() rebinds per path)
      '1.46-downloads_controller_rebinds_per_path',
      // # IMP-8: Daemon installs a default log sink when none is configured
      '1.47-daemon_default_sink',
      // # rc.1: one Configs per concern, named-only construction
      '1.48-configure_configs_contract',
      // # rc.1: every Request\Configs field owns one inbound limit
      '1.49-request_configs_limits',
      '1.50-autotls_port_contradiction',
      // # 1.0.x: the live E2E harness runs and records every case
      '1.51-harness_every_case',
      // # 1.0.x: the default exceptions reporter logs client bytes inert (M9)
      '1.52-exceptions_reporter_inert',
      // # 1.0.x (RH-H3-residual): deferred dependency waits withdraw their operations; selector headroom
      '1.53-deferred_dependency_withdrawal',
      '1.54-accept_selector_headroom',
      // # 1.0.x (RH-H3-residual): a deferred job releases its own resources when it ends
      '1.55-deferred_resource_release',
      // # 1.0.x (DEC-2/3/4): multipart part headers parsed by their grammar
      '1.56-decoder_part_headers',
      // # 1.0.x (H-HSC-3): the HTTP Configs set the worker memory budget
      '1.57-worker_memory_configs',
      // # 1.0.x (H-HSC-5): HTTP/1 heads bounded in field lines; memoized heads in 32
      '1.58-header_fields_cap',
      '1.59-memoized_head_lines',
      '1.60-encoder_exits_shed_head',
      '1.61-json_decode_bound',
      // # 1.0.x (H-HSC-5): mounting SSE pins the live Request, never a HEAD
      '1.62-sse_pin_skips_head',
      // # 1.0.x (H-HSC-6): one parked deferral per HTTP/1 connection, its pipeline held in order
      '1.63-decoder_holding_cap',
      '1.64-zero_read_carry_resume',
      '1.65-deferred_hold_release',
      '1.66-defer_backstop',
      // # 1.0.x (ENC-8): a worker budget refusal answers 503 and reports nothing
      '1.67-refusal_unavailable',
      // # 1.0.x (ENC-12): a throwing Received listener refuses the request, never kills the worker
      '1.68-received_listener_refuses',
      // # 1.1.x (PERF-DEFER): a completed deferred generation is freed by refcounting
      '1.69-deferred_generation_refcount',
      '1.70-deferred_retained_leftovers',
      '1.71-deferred_standin_inert',
      '1.72-header_lazy_cookies',
      // # 1.1.x (SESS-4): only storage/sessions is handed to the workers, and the session records live there
      '1.73-root_launch_session_storage',
      // # 1.1.x (v1.1.0 worker recycling): a refused or reset HTTP/2 stream id is used, never idle; no GOAWAY names more than the graceful one
      '1.74-http2_refused_stream_ids',
      // # 1.3.x (recurring reactor timers): the whole-second SSE Tick contract, pinned before fractions
      '1.75-sse_tick_whole_seconds',
      // # 1.3.x (recurring reactor timers): Repeating on the Select reactor
      '1.76-select_repeat',
      // # 1.3.x (recurring reactor timers): a TCP connection's idle expiration has one timer owner
      '1.77-connection_idle_loop_timer',
      // # 1.3.x (route list): each row of Router::$Routes against what resolve() dispatches
      '1.78-router_routes_equivalence',
      // # 1.3.x (route list): a registration log, complete once the Router is warm
      '1.79-router_routes_log',
      // # 1.3.x (loop signal sources): Signalling on the Select reactor
      '1.80-select_trap',
      // # 1.3.x (route list): a route set that runs before the Router warms registers once
      '1.81-router_rewind',
      // # 1.3.x (reactor): an exceptional-condition registration is refused, not waited on
      '1.82-select_except_refusal',
      // # 1.3.x (reactor): the SSE timers of a worker come due on shared instants
      '1.83-sse_timer_phases',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '1.84-response_dump_redaction',
      '1.85-catcher_page_masks_credentials',
      '1.86-cookie_trace_redaction',
      // # 1.4.0: the HTTP/2 decoder's carried request bytes, header block
      //   fragments and HPACK table never reach a debug dump
      '1.87-http2_decoder_dump_redaction',
      // # 1.4.0: an entry a handler writes into the route params lives for
      //   its request only
      '1.88-router_handler_params_scrub',
      // # 1.4.0: a cold Router merges what it keeps in a pass, and never
      //   reads a large file to compare a closure
      '1.89-router_cold_merge_cost',
      // # 1.4.0: the Demo observability routes join a registry built before
      //   them once, keeping the app's own telemetry
      '1.90-demo_observability_registry',
      // # 1.4.0: the built-in metrics endpoint — its access policy, its
      //   per-worker census and its configuration
      '1.91-metrics_access',
      '1.92-metrics_census',
      '1.93-metrics_configs',
      // # 1.4.0: the core admission has its own gate; passive listeners never
      //   light the encoders' public gates
      '1.94-core_admission_gate',
      // # 1.4.0: defer() on a Response bound to no request throws
      '1.95-defer_needs_a_transport',
      // # 1.4.0: the re-arming deferral deadline leaves no cycle behind
      '1.96-deadline_frees_by_refcount',
      // # 1.4.0: a budgeted deferral leaves no expiry and no cycle, answered or errored
      '1.97-budgeted_deferral_leaves_nothing',
      // # 1.4.0: removing or appending a header field keeps the parsed cookies in step
      '1.98-header_field_edits_keep_cookies',
      // # 1.4.0: a failed metrics snapshot write logs once per streak; its scrape answers 503
      '1.99-metrics_write_failure',
      // # 1.4.2: a root launch hands the upload directory to the runtime
      //   identity, or refuses to start
      '1.100-root_launch_upload_storage',
      // # 1.4.2: a closing upload() ends the connection at encode time —
      //   nothing pipelined behind it is handled
      '1.101-closing_upload_ends_pipeline',
      // # 1.4.2: a recycling worker leaves a lingering connection to its deadline
      '1.102-shed_keeps_lingering',
      // # 1.4.2: a stream whose head write ends in a lingering close never
      //   starts; a deferred-hold release on a lingering connection replays
      //   nothing
      '1.103-sse_open_on_lingering',
      '1.104-hold_release_on_lingering',
      // # 1.4.3: a deferred closing upload() ends the connection too —
      //   nothing pipelined behind it is handled, answered or errored
      '1.105-deferred_closing_upload_ends_pipeline',
      // # 1.4.4: a chunked body completed in the read that carried its head
      //   is decoded inline and never charged; one that outlives it is
      '1.106-chunked_body_charged_across_reads',
      // # 1.4.9: a route switches its connection to another protocol —
      //   upgrade() decides, the emission (transfer()) switches or answers
      //   503 and closes
      '1.107-response_upgrade_contract',
      // # 1.4.9: both encoders and the deferred job loop emit the switch —
      //   the protocol's head alone, never a 101 without it
      '1.108-upgrade_emission',
      // # 1.5.0: an HTTP/2 Stream starts in one exact state and its id is
      //   written once; a request head reserves its exact price on the
      //   stream's token; every request-head check keeps its exact outcome
      //   and order
      '1.109-http2_stream_initial_state',
      '1.110-http2_head_price',
      '1.111-http2_field_validation_outcomes',
      // # 1.5.0: the worker byte ledger returns to its base after every
      //   HTTP/2 response — one frame, several, parked, reset or torn down
      '1.112-http2_response_ledger_restored',
      // # 1.4.10: a short write whose unsent suffix is refused records the
      //   truncation, so no teardown write (HTTP/2 GOAWAY) follows the cut
      '1.113-refused_suffix_records_truncation',
      // # 1.4.10: the 100 Continue interim response queues behind a
      //   response still draining, never ahead of it
      '1.114-expect_continue_ordered_writer',
      // # 1.5.0: a connection answered in a pipelined read stays HTTP/1.1 —
      //   its held response counts, and the HTTP/2 preface behind it is
      //   refused as an HTTP/1.1 request line
      '1.115-pipelined_prior_knowledge_after_response',
      // # 1.5.0: a stream that ends with its HEADERS never moves the
      //   request-deadline timer an incomplete stream armed
      '1.116-http2_bodyless_streams_keep_deadline_timer',
      // # 1.5.0: a body within both send windows and DATA_BATCH leaves as 1..N
      //   unparked DATA frames debiting both windows; one octet past either
      //   window parks it (the batch bound: HTTP2 7.4); sustained and refused
      //   streams keep their state
      '1.117-http2_one_frame_lane',
      // # 1.4.13: a fresh Request, Header and Body hold their exact start
      //   values with no constructor write; a Header no decoder defined
      //   reads raw "" and length 0
      '1.118-request_fresh_state',
      // # 1.4.13: an HTTP/2 stream holds one ledger token — its head price
      //   plus its outbound tail — through resolve, park, drain and close
      '1.119-http2_stream_one_ledger_token',
      // # 1.4.13: an HTTP/2 stream nobody attached to closes without an
      //   Ownership tombstone; a late owner is still notified exactly once
      '1.120-http2_stream_lifetime_tombstone',
      // # 1.4.12: every spelling of the root (a query string, an empty
      //   query, extra slashes) reaches the root route, path '/'
      '1.125-router_root_spellings',
      // # 1.4.14: C-REQ-1 — HTTP/1.0 requests with Expect: 100-continue
      //   never emit a 100 Continue interim response, even on memo hit
      '1.126-http10_expect_no_100_continue',
      // # 1.4.14: C-REQ-4 — malformed HTTP-version tokens, spaces in target,
      //   and bare CR answer 400; valid unsupported versions stay 505
      '1.127-request_line_version_and_bare_cr',
      // # 1.4.14: C-REQ-7 — Transfer-Encoding list parsing, empty elements,
      //   400 vs 501 status selection, and obs-fold / TE+CL precedence
      '1.128-transfer_encoding_list_and_precedence',
      // # 1.4.14: C-REQ-2 & C-REQ-6 — 16 KiB head cap chooses 414/431/501/400
      //   regardless of packetization; unknown valid methods answer 501
      '1.129-head_size_cap_statuses_and_unknown_method',
      // # 1.4.14: C-DEC-1 & MAL-CHUNK-SIZE-OVERFLOW — Decoder_Chunked rejects
      //   bare LF immediately with 400 and answers 400 on 64-bit size overflow
      '1.130-chunked_bare_lf_and_overflow',
      // # 1.4.14: REQ-1 — request-target octet/form validation and server-wide
      //   OPTIONS * responder
      '1.131-request_target_validation_and_options_star',
      // # 1.4.14: C-REQ-3 — absolute-form request-target normalization,
      //   transport scheme parity, memo isolation, and allowlist enforcement
      '1.132-absolute_form_request_target',
      // # 1.4.16: H-HSC-14 — Decoder_Chunked O(n) cursor, tiny-chunk / chunk-count
      //   caps, cumulative extension-byte cap, and incremental trailer-count cap
      '1.133-chunked_flood_caps_and_linear_decode',
      // # 1.4.16: H-HSC-15 — HTTP/1.1 pipelining depth and write-backpressure cap
      '1.134-http1_pipeline_flood_cap',
      // # 1.4.16: TCP-92 & H-HSC-16 — 1x idle sweep, 5s header-read timeout,
      //   adaptive Connection: close under pressure, and safe slot reclamation
      '1.135-connection_pressure_and_reclaim',
      // # 1.4.16: H-HSC-17 — Cookies::build() 256-pair cap (linear scan) and
      //   Request::negotiate() 64-entry cap across all Accept* headers
      '1.136-cookies_and_negotiate_caps',
      // # 1.4.16: H-HSC-18 — Decoder_HTTP2 handshake/zero-stream idle deadlines,
      //   Tier 2(d) reclaimability, and idle control/CONTINUATION flood caps
      '1.137-http2_handshake_and_idle_hardening',
      // # 1.4.17 / 1.4.18: H-HSC-32 & H-HSC-33 — Slow-read FIN_WAIT_1/LAST_ACK
      //   orphan mitigation: pressured buffered adaptive close (SO_MEMINFO fallback),
      //   burst/half-close lingering, and SO_LINGER RST on plain TCP and active TLS
      '1.138-slow_read_orphan_mitigation',
      // # 1.4.18: Hot-path optimization invariants across TCP pipeline relay,
      //   HTTP/2 inline decode/encode/$Finish, WS single-frame FIN fast path,
      //   and HTTP/1.1 memo short-circuiting
      '1.139-hot_path_invariants',
      // # 1.5.0: HTTP_Server_CLI\Configs(protocols:) + HTTP/2-only mode + DEC-4
      '1.133-http_server_protocols_mode',
      // # 1.5.0: Static-file HTTP hot-path caches (Header C-scan/multi-slot, Router literal prefix, Encoder_HTTP2 blocks)
      '1.140-static_hot_path_caches',
      // # 1.5.0: Multi-listener HTTP adopt(), AutoTLS, booting(), L1 plain/TLS isolation, h2c isolation and Cache scheme key
      '1.141-multi_listener_http_isolation',
      // # 1.5.0: H-HSC-35/36/37/38 — Resilience hardening: linear multipart cursor, JSON verdict cache/fast-skip,
      //   HTTP/2 empty-DATA flood cap, stress pressure hysteresis, and kernel SO_SNDBUF / deferred-writer reaping
      '1.142-resilience_multipart_json_h2_empty_data',
      '1.143-resilience_slow_read_and_pressure',
      // # 1.5.0: Self-contained Modes::Test suites preserve Encoder_ and skip eager E2E boot in loading()
      '1.144-loading_self_contained_test_mode',
      // # 1.5.0: Delay sleeper seat on the Select reactor (Response::sleep())
      '1.145-select_delay_seat',
      // # 1.5.0 (OL-POLL-1): Edge-triggered HTTP/1.1 >64 KiB pipeline burst & MAX_PIPELINE parity
      '1.146-edge_pipeline_burst',
      // # 1.5.0 (OL-DEFER-1): a finished deferral leaves no snapshot head to the cycle collector
      '1.147-deferred_snapshot_head_refcount',
      // # 1.5.0 (OL-DEFER-2): the deferral Fiber pool follows the wave, bounded and trimmed
      '1.148-deferred_fiber_pool_wave',
      // # 1.5.0: Auto-TLS ready() and supervise() route state republishes through guarded publish()
      '1.149-autotls-state-refusal',
      // # 1.5.0 (TCP-91 & H-HSC-19): 4 KiB inbound upload idle renewal and sweep-polled 408 body deadlines
      '1.150-upload_idle_and_body_deadlines',
      // # 1.5.0: per-project upload sweep/measure isolation and Demotable scoping
      '1.151-multi_project_uploads_and_demotable',
      // # 1.5.2 (Phase 2A): 1-slot worker-pooled HTTP/1.1 Request isolation, exclusions, h2c recycle & PATCH BC
      '1.152-pooled_http1_request',
      // # 1.5.3 (Phase 4A): HTTP/2 hot-path optimizations (HPACK expand/classify, deadline watch/expire/Timer, Encoder_HTTP2 prefix cache, Ownership fast path, Request/Header adopt, PATCH BC)
      '1.153-http2_hot_path_and_deadlines',
      // # 1.5.3 (Phase 4B): R4-SEC-1 101 taint, packed Decoder_HTTP2 (75 slots / 1,280 B), O(1) weighCache & counters, FLAG_WATCH_DIRTY coalescing, stage() hold() skip, private const folding, Encoder_ bound statics, inline Request::$queries & PATCH BC
      '1.154-http2_hot_path_phase4b',
      // # 1.5.4 (Phase 4C): Zero-Stream Sync GET HTTP/2 fast path, transparent lazy materialization, fast-lane fallbacks, fail-closed budgets, sibling coexistence, lifecycle/security/subclass parity & 76-slot PATCH BC
      '1.155-http2_sync_get_fast_path',
      // # 1.5.4 (Phase 4D): Per-connection 1-slot HPACK header-block memo, 2nd-sighting URI/query pre-fill, interleaved watch() coalescing, Phase 4C carry-overs & slot/GC bounds
      '1.156-http2_hpack_memo_and_interleaved_watch',
      // # 1.5.x (REQ-21 / REQ-22 / ENC-20): Pooled Request WeakMap isolation (Exchange/Cancellation/Ownership) and destructor-safe error boundaries
      '1.157-pool_weakmap_and_error_boundary',
      // # 1.6.0: a failure in the forked Auto-TLS helper, certifier or startup sweep is reported and never runs the application around start()
      '1.158-autotls_children_containment',
      // # 1.5.6: what a reload hands back, pass by pass
      '1.159-shed_reload',
      // # 1.5.6: the hooks that the encoder reads do not kill the worker under the tracing JIT of PHP 8.5
      '1.160-encoder_hooks_jit_live',
      // # 1.5.7: what an open multipart/form-data stream costs over HTTP/2
      '1.161-http2_form_streams',
      // # 1.6.0: Eviction lifecycle guards — WeakMap context identity, grace bounds, Buffers accounting, trace trimming, running-cancel Readiness, and Abandonment unwind
      '1.162-eviction_lifecycle_guards',
      // # 1.6.0 (Phase 5): HTTP/2 server streaming (5a early answers & DEC-5 trailers, 5b opt-in streamed requests & flow control, 5c full-duplex Writer, backpressure, trailers & eviction)
      '1.163-http2_server_streaming',
      // # 1.6.0 (TLS-3, TLS-13, TLS-15, TLS-16, TLS-20): Auto-TLS full-disk & unwritable-store resilience
      '1.164-autotls_full_disk_resilience',
      // # 1.6.0 (rc.1): UTF-8 upload filenames, configurable maxBodyTime, multipart boundary, unmatched 404 + intercept(), scoped health, Request::$listener/$serverPort
      '1.165-rc1_http_server_defects',
      // # 1.6.0 (TLS-14, TLS-17, TLS-4, Items 6/11/14/16/35/37): Auto-TLS resilience, mTLS probe, pending order resume, backoff visibility & publicPort
      '1.166-autotls_rc1_resilience_and_mtls',
      // # 1.6.0 (beta.3 Cluster A): Router HEAD-to-GET fallback (RFC 9110 §9.3.2), mediated/touched 404 detection & Downloads O_CLOEXEC
      '1.167-router_head_fallback_404_and_downloads_cloexec',
      // # 1.6.0 (Item 84): speculative Router warm-up preserves pre-yield View->layout & Header->preset on self::$Response and rolls back on abort
      '1.168-warmup_response_persistence',
      // # 1.7.0 (RSRC-27, APP-2, RSRC-28): View::share() across live warm-up & HTTP/1.1+HTTP/2 defer() and in-place Resources rollback on warm-up abort
      '1.169-view_share_defer_and_resources_rollback',
      // # 1.7.0 (Phase 6b): DEC-16 sibling upload survival, DEC-18 late trailers, per-stream gRPC tune(), buffered HTTP/2 trailers (D6), and Stream::end() Trailers-Only
      '1.170-http2_phase6b_prerequisites',
      // # 1.7.0 (Phase 10): D33 H1 encode-exception containment (live worker survival) & L2 trailer-aware 404/capture/replay
      '1.171-phase10_security_remediation',
      // # 1.7.0: Outbound HPACK dynamic table wire contract (same-second promote-on-4th, SETTINGS transitions across all emitters, CRIME/BREACH Never-Indexed, redaction, mixed-route memo, packed counters & teardown)
      '1.172-http2_outbound_hpack_dynamic',
      // # 1.7.0: Deferred HTTP floor optimization invariants (C1-C7) and security/lifecycle guards
      '1.173-deferred_floor_invariants',
      // # 1.7.0: Post-handler out-of-band/deferred suppression across Session::save() and Handled boundaries
      '1.174-encoder_session_oob_and_handled_suppression',
   ]
);
