<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\ACME_Client;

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
      '1.1-autotls_validation',
      '1.2-autotls_context',
      '1.3-lifecycle',
      '2.1-account_key',
      '2.2-account_thumbprint',
      '3.1-jws_structure',
      '3.2-nonces',
      '4.1-csr',
      '4.2-certificates',
      '5.1-challenges',
      '5.2-directory',
      '5.3-swaps',
      '5.4-client',
      '5.5-transport_deadline',
      '5.6-protocol_faults',
      '5.7-destination_policy',
      // # Namespace-lease remediation gaps (audit 2026-08-02 L2 review)
      // A retired owner must republish, and collection must survive both an
      // interrupted legacy removal and a glob-unsafe storage path.
      '5.8-swaps_lifecycle',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '6.1-csr_dump_redaction',
      '6.2-key_trace_redaction',
      // # 1.4.0: name resolution through the shared ABI ladder keeps every answer
      '5.9-name_resolution',
      // # 1.5.0: AutoTLS defaults to storage/projects/<scope>/security/tls/ when mounted
      '1.4-autotls_project_isolation',
      // # 1.6.0: lifetime-proportional renewal schedule, existing-key CSR, and pending-order resume resilience
      '1.5-autotls_renewal_schedule',
      '4.3-csr_existing_key',
      '5.10-resume_resilience',
   ]
);
