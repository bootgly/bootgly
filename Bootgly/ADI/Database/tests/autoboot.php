<?php

namespace Bootgly\ADI\Database;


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
      '1.1-construct-default_config',
      '2.1-query-operation',
      '2.2-operation-timeout',
      '2.3-result_views',
      '3.1-sql_drivers-postgresql_repository',
      '3.2-postgresql_encoder',
      '3.3-postgresql_decoder',
      '3.4-postgresql_operation_stream',
      '3.5-connection-non_blocking_connect',
      '4.1-pool-reuses_connection',
      '4.2-pool-max_colocation',
      '4.3-pool-created_bookkeeping',
      '4.4-pool-pending_forget',
      '5.1-postgresql_authentication_md5',
      '5.2-postgresql_authentication_scram',
      '5.3-postgresql_scram_state_machine',
      '6.1-postgresql_tls_prefer',
      '6.2-postgresql_tls_require',
      '6.3-postgresql_tls_accept',
      '7.1-postgresql_extended_encoder',
      '7.2-postgresql_extended_operation',
      '7.3-postgresql_prepared_cache',
      '7.4-postgresql_prepared_cache_lru',
      '7.5-postgresql_error_cleanup',
      '7.6-postgresql_result_types',
      '7.7-postgresql_parameter_oids',
      '7.8-postgresql_error_paths',
      '7.9-postgresql_cancel_request',
      '7.10-postgresql_result_advanced_types',
      '7.11-postgresql_statement_describe',
      '7.12-postgresql_pipeline',
      '7.13-postgresql_pipeline_release',
      '7.14-sql_transactions',
      '7.15-postgresql_transport_failures',
      '8.1-databases-registry',
      '8.2-paradigm-abstract',
      '8.3-kv_driver_fake',
      '8.5-kv_redis_async',
      '9.1-sqlite_driver_registry',
      '9.2-sqlite_connection_attach',
      '9.3-sqlite_query_simple',
      '9.4-sqlite_parameters_types',
      '9.5-sqlite_result_hydration',
      '9.6-sqlite_statement_cache',
      '9.7-sqlite_transactions',
      '9.8-sqlite_pool_file_concurrency',
      '9.9-sqlite_error_paths',
      '10.1-mysql_encoder',
      '10.2-mysql_decoder',
      '10.3-mysql_authentication',
      '10.4-mysql_handshake_native',
      '10.5-mysql_handshake_caching_sha2',
      '10.6-mysql_auth_switch',
      '10.7-mysql_tls_request',
      '10.8-mysql_query_text',
      '10.9-mysql_prepared_binary',
      '10.10-mysql_statement_cache',
      '10.11-mysql_ok_err_semantics',
      '10.12-mysql_serialization',
      '10.13-mysql_cancel_kill',
      '10.14-mysql_transactions',
      '10.15-mysql_e2e_live',
      '10.16-mysql_transport_failures',
      '10.17-mysql_event_head_flush',
      // ! Appended last so earlier case indexes stay stable.
      '8.6-sql_fallback_retry_state',
      '10.18-mysql_prepare_flag',
      '4.5-pool-finished_assign',
      '7.16-postgresql_float_text',
      '7.17-postgresql_encoder_value_formats',
      '7.18-postgresql_parameter_inference',
      '7.19-postgresql_statement_identity',
      '7.20-postgresql_error_lifecycle',
      '7.21-postgresql_transient_statements',
      '7.22-postgresql_close_holders',
      '10.19-mysql_abandoned_head',
      '4.6-pool-expiry_release',
      '10.20-mysql_abandon_contract',
      '7.23-postgresql_abandoned_pipeline',
      '4.7-pool-cancel_reconcile',
      '4.8-pool-release_unlock_precedence',
      '4.9-pool-pinned_dead_assign',
      '7.24-sql_transaction_serial_guard',
      '10.21-mysql_transaction_teardown',
      '7.25-postgresql_transaction_teardown',
      '9.10-sqlite_failed_statement_reuse',
      '9.11-sqlite_bind_mismatch',
      '10.22-mysql_prepare_window',
      '7.26-postgresql_prepare_window',
      '10.23-mysql_statement_pins',
      '10.24-mysql_insert_id_width',
      '4.10-pool-pending_wait',
      '8.7-kv_redis_transport_failures',
      '8.8-kv_redis_abandon_contract',
      '4.11-pool-finished_pipeline_gate',
      '7.27-sql_savepoint_stack',
      '7.28-postgresql_commit_tag',
      '7.29-postgresql_parse_order',
      '8.9-kv_redis_teardown_isolation',
      '4.12-pool-settled_claim',
      '4.13-pool-bookkeeping_invariant',
      '4.14-pool-cancel_preconditions',
      '7.30-sql_transaction_failed_begin',
      '9.12-sqlite_pool_confinement',
      '7.31-postgresql_stale_write_holder',
      '7.32-postgresql_stale_holder_live',
      '7.33-postgresql_teardown_holder',
      '7.34-postgresql_parse_marker_ownership',
      '7.35-postgresql_parse_close_order',
      '7.36-postgresql_parse_close_live',
      '4.15-pool_reused_transaction',
      '4.16-pool_retired_driver',
      '4.17-pool_reused_transaction_live',
      '8.10-kv_redis_push_frames',
      '7.37-postgresql_tls_pending_write',
      '7.38-postgresql_tls_pending_write_live',
      // ! H2 security regression appended last so every prior case index stays stable.
      '8.11-kv_redis_tls_transport',
      '8.12-kv_redis_tls_prefer',
      '8.13-kv_redis_tls_generation',
      '8.14-kv_redis_tls_readiness',
      '8.15-kv_redis_tls_partial_generation',
      '8.16-kv_redis_tls_read_generation',
      // ! Row layout cache appended last so every prior case index stays stable.
      '7.39-postgresql_layout_cache',
      '7.40-postgresql_layout_eviction',
      // # The shipped defaults must ATTEMPT TLS before `prefer` may downgrade,
      //   and a silent plaintext peer must not cost the whole timeout.
      '8.17-kv_redis_tls_prefer_attempt',
      // # A pending TLS handshake parks on READ: WRITE spun the sync wait.
      '6.4-sql_tls_handshake_readiness',
      // # `prefer`/`require` encrypt WITHOUT verification (MY-11): the shipped
      //   default must reach a self-signed server, as libpq's and MySQL's do.
      '1.2-config_secure_verification',
      '6.5-sql_tls_unverified_modes',
      // # A failed dial names its endpoint and cause; one still in flight is
      //   waited on, never reported as refused.
      '3.6-connection-establish',
      '3.7-connection-dial_failures',
      // # 1.0.x (RH-H3-residual): a withdrawn operation fails locally and gives its slot back
      '4.18-pool-withdraw',
      // # 1.0.x (ADI-SQL-4): a `prefer` downgrade to plaintext never hands out a
      //   cleartext or MD5 password to a non-loopback host
      '6.6-postgresql_prefer_cleartext_refusal',
      // # 1.0.x (POOL-35 review): an exclusive operation is never handed an idle
      //   connection an unflushed co-located operation still claims
      '4.19-pool-colocated_claims',
      // # 1.0.x (SEC-R3-2): a kept session is reset behind everything it owes
      //   before anyone else runs there
      '4.20-pool-session_reset',
      // # 1.1.0 (POOL-46/MY-14): a cancel is sent only for the statement the
      //   session runs; work the server was never handed is withdrawn locally
      '4.21-pool-cancel_owed',
      '10.25-mysql_cancel_refused',
      // # 1.1.0 (MY-12/MY-17): a parameter count the statement does not take
      //   is refused before a byte is written, and never wedges the FIFO
      '10.26-mysql_parameter_count',
      // # 1.1.0 (LITE-12/POOL-16): a refused SQLite statement or teardown never
      //   leaves its connection inside a transaction
      '9.13-sqlite_refused_transaction',
      // # 1.1.0 (Phase 4): `parameters` — startup session parameters admitted
      //   at config time, sent by PostgreSQL, refused by MySQL and SQLite
      '1.3-config_session_parameters',
      '7.41-postgresql_session_parameters_live',
      '10.27-mysql_session_parameters',
      '9.14-sqlite_session_parameters',
      // # 1.1.0 (Phase 4): a NUL byte in `username` or `database` is refused
      //   at config time, primary and replicas
      '1.4-config_nul_strings',
      // # 1.1.0 (Phase 4): bytea decodes from hex and escape output alike, so
      //   the driver pins only what a stock connection pooler tracks
      '7.42-postgresql_bytea_formats',
      // # 1.2.0: TLS `verify`/`name` flags read the strict boolean caster
      '1.5-config_secure_flag_forms',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '11.1-redaction_dumps',
      '11.2-redaction_config_traces',
      '11.3-redaction_wire_traces',
      // # 1.5.0: binary temporal values build without a string round-trip
      '10.28-mysql_binary_temporal',
      // # 1.5.7: a session the server ended while it idled is replaced before it is lent
      '4.22-pool-idle_probe',
      // # 1.5.7: a listener that queries the pool never moves an answer to another caller
      '4.23-pool-listener_queries',
      // # 1.5.7: awaiters and listeners run when the pool call that finished their operation ends
      '4.24-announcements',
      // # 1.5.8: a session goes with the error the server ends it with
      '4.25-pool-ending_errors',
      // # 1.5.8: … and so does a Redis session
      '8.18-kv_redis_ending_errors',
      // # 1.6.0: whoever waits behind a half-written command nobody advances finishes it
      '10.29-mysql_half_written_head',
      // # 1.6.0: … and so does whoever waits behind a half-written Redis frame
      '8.19-kv_redis_half_written_frame',
      // # 1.6.0: MySQL binary protocol decodes FLOAT, TIME(fsp) and zero DATE/DATETIME(fsp) using column decimals
      '10.30-mysql_binary_decimals_parity',
   ]
);
