<?php

namespace Bootgly\ADI\Databases\SQL\Builder;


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
      '9.1-sql_builder_select',
      '9.2-sql_builder_mutations',
      '9.3-sql_builder_operation',
      '9.4-sql_builder_transaction',
      '9.5-sql_builder_combinations',
      '9.6-sql_builder_essentials',
      '9.7-sql_builder_dialects',
      '9.8-sql_builder_subqueries',
      '9.9-sql_builder_cte',
      '9.10-sql_builder_upsert_ordering',
      '9.11-sql_builder_slice',
      '9.12-sql_builder_aggregates',
      '9.13-sql_builder_assignments',
      '9.14-sql_builder_literal_match',
      '9.15-sql_builder_bound_expressions',
      '9.16-sql_builder_conditions',
      '9.17-sql_builder_reconcile',
      '9.18-sql_builder_joins_locks',
      '9.19-sql_builder_routing',
      '9.20-sql_builder_sqlite',
      '9.21-sql_builder_postgresql_live',
      '9.22-sql_builder_mysql_live',
      '9.23-sql_builder_expressions_subqueries',
      '9.24-sql_builder_array_any',
      '9.25-sql_builder_postgresql_arrays_live',
   ]
);
