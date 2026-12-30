<?php

namespace Bootgly\ABI\Resources\Cache;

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
      '1.1-store-fetch',
      '1.2-check-delete',
      '1.3-ttl-expiry',
      '1.4-increment-decrement',
      '1.5-tags-invalidate',
      '1.6-clear-purge',
      '1.7-resolve',
      '1.8-conditional-create-replace',

      '2.1-apcu-driver',

      '3.1-memory-driver',

      '4.1-redis-driver',

      '5.1-shared-driver',
      '5.2-shared-cross-worker',
      '5.3-shared-permissions',
      '5.4-shared-collisions',

      '6.1-events',

      // @ Appended to preserve every existing selected-case index.
      '5.5-shared-expired-capacity',
      '5.6-redis-desync',
      '5.7-redis-persistent-identity',
      '7.1-security-file-deserialization',
      '7.2-security-classes-optin',
      '7.3-security-redis-deserialization',
      '7.4-security-extension-drivers',
      '5.8-redis-tls-connect',
      '1.9-config-keys',
      // # 1.0.x (H6C-6): a counter with a TTL is created with its expiry in one step
      '5.9-redis-counter-expiry',
      // # 1.1.x (SRV-4): a process caches in a directory of its own
      '1.10-config-locate',
      // # 1.1.0: the `clock` option takes a Clock (a closure is deprecated)
      '1.11-config-clock',
      // # 1.1.0: APCu measures remain() on the clock it expires on (real time)
      '1.12-apcu-remain-clock',
      // # 1.1.0: File records are written through File->replace() (not synced)
      '1.13-file-write-replace',
      // # 1.4.0: the Redis password stays out of debug dumps and stack traces
      '7.5-security-dump-redaction',
      '7.6-security-config-trace',
      '7.7-security-redis-auth-trace',
      // # 1.4.0: a negative TTL and a renew() to no expiry are refused; a huge TTL saturates
      '1.14-ttl-contract',
      // # 1.4.0: the APCu driver stores a TTL past 2^31 - 1 as 2^31 - 1, never wrapped
      '1.15-apcu-ttl-horizon',
      // # 1.4.0: an APCu tag index keeps the longest lifetime written to it
      '1.16-apcu-tag-index-lifetime',
      // # 1.5.0: per-project File/Redis/Shared isolation, /tmp fallback warning & eager probe()
      '1.17-project-isolation',
      '5.10-shared-project-isolation',
      '1.18-config-root-and-warn',
      // # 1.6.0: Shared keeps raw bytes (ext-shmop), decoded under the allow-list
      '5.11-shared-segment-format',
      '5.12-shared-killed-writer',
      '5.13-shared-format-switch',
      '5.14-shared-prefix-scope',
      '7.8-security-enum-autoload',
      '7.9-security-shared-corrupt-bytes',
      '5.15-shared-lock-lifecycle',
      '5.16-shared-decode-unlocked',
      '5.17-shared-known-records',
      // # 1.6.0: a class that was not declared is a miss inside private state too
      '7.10-security-refused-nested',
      // # 1.6.0: native Redis lane drops stale idle sockets before writing the next command
      '5.18-redis-stale-socket-reconnect',
      // # 1.6.0: Cache::__construct() accepts an injected Driver without registry lookup
      '5.19-custom-driver-injection',
      // # 1.7.0: Database cache driver (Atomic, 3-dialect SQLite/MySQL/PostgreSQL, H-CACHE-3, fork-safe factory)
      '8.1-database-driver',
   ]
);
