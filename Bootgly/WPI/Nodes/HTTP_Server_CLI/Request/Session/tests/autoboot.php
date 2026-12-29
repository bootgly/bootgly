<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;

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
      '1.1-cache-handler-roundtrip',
      '1.2-cache-handler-expiry',

      '2.1-cache-handler-shared',
      '2.2-cache-handler-shared_ipc_forgery',
      '2.3-cache-handler-key_race',
      '2.4-cache-handler-key_path',

      '3.1-events',
      '3.2-regenerators',

      '4.1-cookie_security_defaults_not_downgraded',
      '4.2-config_statics_win_over_ini',

      '5.1-file-handler-filesystem_security',
      '5.2-file-handler-atomic_commit_destroy',
      // # 1.1.0-dev (SESS-3): the key path is classified with one look
      '2.5-cache-handler-key_single_look',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '6.1-session_dump_redaction',
      '6.2-session_trace_redaction',
      // # 1.4.0: the Cache handler refuses a lifetime below 1 second
      '7.1-cache-handler-lifetime_floor',
      // # 1.5.0: File and Cache session handlers isolate per mounted project
      '8.1-project_isolation',
      // # 1.5.8: a session refused for the mode of a folder says which chmod to run
      '8.2-refusal_remedy',
      // # 1.6.0: database-backed session handler (F2), H-SESS-4 and SESS-2
      '9.1-database-handler',
      '9.2-decode-hardening-and-numeric-keys',
      '9.3-database-handler-live',
   ]
);
