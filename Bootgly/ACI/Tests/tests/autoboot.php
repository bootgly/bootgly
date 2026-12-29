<?php

namespace Bootgly\ACI\Tests;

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
      // Basic API
      '0.1.1-Basic_API-return_true',
      #'0.1.2-Basic_API-return_boolean.retestable',
      #'0.1.3-Basic_API-return_fallback_as_string',
      '0.3.1-Basic_API-yield.boolean',

      // Advanced API
      '1.0.0-Advanced_API-asserted',
      '1.0.1-Advanced_API-assert',
      '1.0.2-Advanced_API-fallback_verbosity',
      // Advanced API - Expectations
      '1.1.1-Advanced_API-expectations-equal',
      '1.1.2-Advanced_API-expectations-greater_than',
      '1.1.3-Advanced_API-expectations-greater_than_or_equal',
      '1.1.4-Advanced_API-expectations-identical',
      '1.1.5-Advanced_API-expectations-less_than',
      '1.1.6-Advanced_API-expectations-less_than_or_equal',
      '1.1.7-Advanced_API-expectations-not_equal',
      '1.1.8-Advanced_API-expectations-not_identical',
      // Advanced API - Expectations/Behaviors
      '1.2.1-Advanced_API-expectations-behaviors-types',
      #'1.2.2-Advanced_API-expectations-behaviors-values',
      // Advanced API - Expectations/Delimiters
      '1.3.1-Advanced_API-expectations-delimiters-closed_interval',
      // Advanced API - Expectations/Finders
      '1.4.1-Advanced_API-expectations-finders-contains',
      '1.4.2-Advanced_API-expectations-finders-ends_with',
      '1.4.3-Advanced_API-expectations-finders-starts_with',
      // Advanced API - Expectations/Matchers
      '1.5.1-Advanced_API-expectations-matchers-regex_match',
      '1.5.2-Advanced_API-expectations-matchers-variadic_dir_path',
      // Advanced API - Expectations/Throwers
      '1.6.1-Advanced_API-expectations-throwers-exception',
      // Advanced API - Expectations/Waiters
      '1.7.1-Advanced_API-expectations-waiters-timeout',
      // Advanced API - Snapshots
      '2.0.1-Advanced_API-snapshots',

      // Fixture
      '3.1.1-Fixture-prepare_dispose_lifecycle',
      '3.1.2-Fixture-state_bag_reset',
      '3.1.3-Fixture-failed_setup_keeps_pristine',
      '3.1.4-Fixture-unexpected_throw_disposes',
      '3.1.5-Fixture-injection_and_suite_propagation',
      '3.1.6-Fixture-priority_and_signature_injection',

      // Mock
      '4.1.1-Mock-stub_and_verify',
      '4.1.2-Mock-stub_throw',
      '4.2.1-Mock-proxy_by_reference_argument',
      '4.2.2-Spy-proxy_default_self_constant',
      '4.2.3-Mock-proxy_static_return',
      '4.2.4-Mock-proxy_reference_return_guard',

      // Spy
      '5.1.1-Spy-wrap_and_record',

      // Doubles
      '5.2.1-Doubles-registry_reset_clear',

      // Fake
      '5.3.1-Fake-Memory-key_value_state',
      '5.3.2-Fake-Clock-deterministic_time',

      // Faker
      '6.1.1-Faker-deterministic_seed',
      '6.1.2-Fakers-trait_dispatch',

      // Coverage
      '7.1.1-Coverage-nothing_driver_smoke',
      '7.1.2-Coverage-detect_xdebug_mode_guard',
      '7.1.3-Coverage-canonical_path_merge',
      '7.1.4-Coverage-sut_target_filter',
      '7.1.5-Coverage-text_report_diff_flag',
      '7.1.6-Coverage-text_report_diff_semantics',
      '7.1.7-Coverage-text_report_diff_sut_scope',
      '7.1.8-Coverage-text_report_diff_missing_file',
      '7.1.9-Coverage-scope_filter_keeps_framework_sources',
      '7.1.10-Coverage-report_hardening',
      '7.2.1-Coverage-Native_analyzer',
      '7.2.2-Coverage-Native_compiler',
      '7.2.3-Coverage-Native_universe',
      '7.2.4-Coverage-Native_lifecycle',
      '7.2.5-Coverage-Native_parity_projection',
      '7.2.6-Coverage-Native_route',
      '7.2.7-Coverage-Native_autoboot',
      '7.2.8-Coverage-Native_bootgly_path_suite',
      '7.2.9-Coverage-Native_bootgly_pipe_suite',
      '7.2.10-Coverage-Native_bootgly_late_suites',
      '7.2.11-Coverage-Native_invalid_suite_index',

      // Temporaries
      '8.1.1-Temporaries-reserve_and_sweep',

      // Records
      '9.1.1-Records-ordered_capture_and_quiet',

      // ! Appended last on purpose — the coverage probes above hardcode case
      //   indices, so a new case only ever goes at the end.
      '1.7.2-Advanced_API-expectations-waiters-runaway',
      '9.2.1-Suite-case_attribution',
      '9.3.1-Suite-diagnostic_environment',
      '1.0.3-Advanced_API-modifier_not_scope',
      '1.1.9-Advanced_API-expectations-null_expected',
      '1.7.3-Advanced_API-expectations-waiters-budget',
      '1.4.4-Advanced_API-expectations-finders-in',
      '7.2.12-Coverage-Native_label_state',
      '7.2.13-Coverage-Native_arrow_pending',
      '9.4.1-Suite-unreached_and_abort',
      '5.3.3-Fake-Clock-system_clock_double',
      '7.3.1-Coverage-Gate_floor',
      '7.3.2-Coverage-Gate_classes',
      '7.3.3-Coverage-Changes_parse',
      '7.3.4-Coverage-Changes_fetch',
      '7.3.5-Coverage-paths_and_changes',
      '7.3.6-Coverage-runner_honesty_and_gate',
      '2.0.2-Advanced_API-snapshots-file_storage',
      // # 1.4.0: a Suite lists its failed cases for runners that drive it
      '9.5.1-Suite-failures',
      // # 1.4.0: a Suite driven by its own autoBoot fails the outer run, counting each failed case once
      '9.5.2-Suite-nested_failure',
      // # 1.4.0: the agent document lists the assertions each case skipped
      '9.6.1-Results-skips',
      // # the list output level decides how deep a case prints (--output)
      '9.7.1-Suite-output_levels',
      // # 1.5.0: coverage snapshot export/merge, LPT scheduling/sharding, and parallel pool parity
      '7.4.1-Coverage-Snapshot_and_merge',
      '9.8.1-Suites-Durations_and_Scheduler',
      '9.8.2-Suites-Parallel_and_CLI_parity',
      // # 1.6.0: a failed suite, or a failed case that asks for it, runs again
      '9.8.3-Suites-Retries',
      '9.5.3-Suite-retries',
      // # 1.6.0: a port for the servers that cases launch
      '8.2.1-Ports-reserve',
   ]
);
