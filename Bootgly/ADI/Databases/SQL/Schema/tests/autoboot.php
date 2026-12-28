<?php

namespace Bootgly\ADI\Databases\SQL\Schema;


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
      '10.1-schema_builder_ddl',
      '10.2-schema_migrations',
      '10.3-schema_repository_lock',
      '10.4-schema_sync',
      '10.5-migration-events',
      '10.6-schema_sqlite_transactions',
      '10.7-schema_mysql_lock',
      '10.8-schema_mysql_column_change',
      '10.9-schema_non_finite_defaults',
      '10.10-schema_timestamptz',
      '10.11-schema_identity_resync',
      '10.12-schema_mysql_inline_reference',
      '10.13-schema_mysql_datetime',
      '10.14-schema_mysql_datetime_live',
      '10.15-schema_decimal_size',
      '10.16-schema_blueprint_constraints',
      '10.17-schema_blueprint_sqlite',
      '10.18-schema_blueprint_postgresql_live',
      '10.19-schema_blueprint_mysql_live',
      '10.20-schema_migration_generator',
      // # 1.6.0: distinguish permission/filesystem failures from active SQL lock contention
      '10.21-schema_lock_permissions',
      // # 1.6.0: temporal fractional seconds precision ->size(0..6) on Time/Timestamp/Timestamptz
      '10.22-schema_temporal_precision',
      // # 1.6.0: full-disk lock write cleanup and 0-byte abandoned lock reclaim
      '10.23-schema_lock_empty_and_write_failure',
   ]
);
