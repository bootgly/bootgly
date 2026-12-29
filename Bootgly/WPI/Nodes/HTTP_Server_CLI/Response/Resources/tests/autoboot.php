<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests;


use Bootgly\ACI\Tests\Suite;


return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // ! The tracing JIT crashes this suite's runner (SIGSEGV in a Fiber, an
   //   engine defect): its cases run with the JIT off until that is fixed
   JIT: false,
   // * Data
   suiteName: __NAMESPACE__,
   tests: [
      '1.1-database_resource',
      '1.2-kv_resource',
      '1.3-database_resource_provide',
      '1.4-kv_resource_provide',
      '1.5-xml_resource',
      '1.6-negotiation_resource',
      '1.7-database_resource_paginate',
      '1.8-database_resource_transact',
      '1.9-database_resource_transact_nested',
      '1.10-resource_registry_lifecycle',
      '1.11-database_resource_transact_routing',
      '1.12-http_resource',
      '1.13-http_resource_dial',
      // # 1.0.x (M2): the embedded client's response cap
      '1.14-http_resource_response_cap',
      // # 1.0.x (RH-H3-residual): a wait that never comes back withdraws its operations
      '1.15-database_resource_withdraw',
      // # 1.0.x (RH-H3-residual): a KV wait that never comes back withdraws its commands
      '1.16-kv_resource_withdraw',
      // # 1.0.x (M3): redirects stay on the upstream origin by default
      '1.17-http_resource_redirect_pin',
      // # 1.1.x (PERF-DEFER): fetch() after release() cleans exactly the built-ins that let their response go
      '1.18-releasable_builtins',
      // # 1.3.x (recurring reactor timers): the SSE Tick interval on a loop with recurring timers and on one without
      '1.19-sse_tick_interval',
      // # 1.4.x: S3 from a request handler
      '1.20-s3_resource',
      '1.21-s3_resource_overlap',
      '1.22-s3_resource_cancel',
      '1.23-s3_resource_secrets',
      '1.24-s3_resource_signature',
      '1.25-s3_resource_recovery',
      // # 1.6.0: a wait outside defer() sleeps instead of spinning
      '1.26-resource_wait_outside_defer',
      // # 1.6.0: worker reload/stop drains evicted finally awaits without FiberError
      '1.27-eviction_drain_and_stop',
      // # 1.6.0: HTTP resource streaming $Sink/$Source on deferred Fiber, trailers & cancel()
      '1.28-http_resource_streaming',
      // # 1.6.0: Streaming deferral (SSE->stream, Response->Stream, limits/H-HSC-8, RSRC-21, H-HSC-34)
      '1.29-streaming_deferral',
      // # 1.6.0: HTTP response resource outbound SSRF Guard & per-hop redirect veto
      '1.30-http_resource_guard',
      // # 1.7.0 (APP-2): worker-persistent View::share()/$shared, precedence & View::send(layout:)
      '1.31-view_share_and_layout',
      // # 1.7.0 (RSRC-27): Resources::fork() lazy View defaults inheritance without eager allocation or closure nesting
      '1.32-resources_fork_view_defaults',
   ]
);
