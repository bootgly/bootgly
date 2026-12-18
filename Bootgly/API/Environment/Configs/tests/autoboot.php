<?php

namespace Bootgly\API\Environment\Configs;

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
      '1.x-config_construct',
      '1.x-config_bind',
      '1.x-config_types',
      '1.x-config_required',

      '2.x-scopes_registry',

      '3.x-configs_default_value',
      '3.x-configs_env_resolution',
      '3.x-configs_env_isolation',
      '3.x-configs_env_policy',
      '3.x-configs_traversal_guard',
      '3.x-configs_lazy_loading',
      '3.x-configs_navigation',

      '4.x-project_configs_overlay',

      '5.x-database_config_adapter',
      '5.x-kv_config_adapter',

      '6.x-database_config_missing_driver_scope',
      '6.x-configs_scope_identity',

      // # The Demo scaffold must not re-impose verification on `prefer` (MY-11).
      '7.x-database_config_scaffold_verify',

      // # 1.1.0 (Phase 4): `Parameters` nodes map into the session parameters.
      '5.x-database_config_parameters',

      // # 1.2.0: Types delegate to the ADI Casters strict mode (edge forms pinned).
      '1.x-config_types_parity',

      // # 1.2.0: declared config schemas (one aggregated report per scope).
      '8.x-config_schema_declaration',
      '8.x-config_schema_build',
      '8.x-config_schema_failures',
      '8.x-configs_schema_load',
      // # 1.2.0: cast failures keep values and defaults out of exception traces.
      '1.x-config_trace_redaction',
      // # 1.4.0: a loader keeps its .env map out of debug dumps.
      '3.x-configs_dump_redaction',
      // # 1.5.0: MySQL `DateTime` node maps into ADI SQL Config::$datetime.
      '5.x-database_config_datetime',
   ]
);
