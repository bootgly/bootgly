<?php

namespace Bootgly\ACI\Queues;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // ! PHP 8.5's tracing JIT hits a NULL-dereference SIGSEGV in 3.5-worker-loop
   //   (an engine defect): run this suite with the JIT off until that is fixed
   JIT: false,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      // # Contract + File driver
      '1.1-enqueue-reserve-complete',
      '1.2-fifo-order',
      '1.3-serialization',
      '1.4-delayed-availability',
      '1.5-release-retry',
      '1.6-bury-deadletter',
      '1.7-recover-reaper',
      '1.8-concurrency-claim',
      '1.9-dispatch-event',
      // # Backoff
      '2.1-backoff-delay',
      // # Worker
      '3.1-worker-processes',
      '3.2-worker-retry',
      '3.3-worker-bury',
      '3.4-worker-idle',
      // # Redis driver
      '4.1-redis-driver',
      // # Security
      '6.1-security-deserialization',

      // @ Appended to preserve every existing selected-case index.
      '4.2-redis-desync',
      '1.10-recover-claim-window',
      '4.3-redis-persistent-identity',
      '4.4-redis-tls-connect',
      // # 1.1.0: the `clock` option takes a Clock (a closure is deprecated)
      '1.11-config-clock',
      // # 1.1.0: job files are written through File->replace()
      '1.12-file-write-replace',
      // # 1.4.0: the Redis password stays out of debug dumps and stack traces
      '1.13-config-dump',
      '1.14-config-trace',
      '4.5-redis-auth-trace',
      // # 1.5.0: Sync test driver, promoted Worker loop and supervised multi-worker consumption
      '5.1-sync-driver',
      '3.5-worker-loop',
      '3.6-worker-supervised',
      // # 1.5.0: Phase 3 — FIFO tie-breaking, file hardening, project isolation, fail-loud worker, atomic Redis Lua
      '1.15-same-second-fifo',
      '1.16-file-hardening-and-durability',
      '1.17-project-isolation',
      '3.7-worker-fail-loud',
      '4.6-redis-lua-and-ext-errors',
      // # 1.5.6: one process enqueues without end under the tracing JIT of PHP 8.5
      '1.18-file-enqueue-jit',
      // # 1.6.0: Phase 9 — H-QUEUE-1 allow-list decode, Database driver, cooperative renew & Worker::drain()
      '6.2-security-enum-deserialization',
      '7.1-database-driver',
      '3.8-worker-drain-and-renew',
   ]
);
