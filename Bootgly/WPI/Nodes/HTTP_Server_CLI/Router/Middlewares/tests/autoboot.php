<?php

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Tests;

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   suiteName: __NAMESPACE__,
   // * Data
   tests: [
      '1.1-cors',
      '1.2-cors_vary_and_restrictive_default',
      '1.3-cors_expose_headers',
      '2.1-rate_limit',
      '2.2-rate_limit_immutable_peer',
      '2.3-rate_limit_aggregation_global_sliding',
      '2.4-rate_limit_policy_scope',
      '3.1-body_parser',
      '4.1-compression',
      '4.2-compression_status_gate',
      '5.1-etag',
      '5.2-etag_status_gate_and_rfc_match',
      '6.1-secure_headers',
      '7.1-request_id',
      '8.1-trusted_proxy',
      '8.2-trusted_proxy_cidr',
      '9.1-csrf',
      '9.2-csrf_token_masking',
      '10.1-validator',
      '11.1-authentication',
      '11.2-authentication_remember',
      '11.3-authentication_fallback_redirect',
      '11.4-authentication_bearer_challenge',
      '12.1-authorization',
      '12.2-authorization_scope_challenge',
      '13.1-access_log',
      '13.2-access_log_sanitization',
      // # 1.1.0: the `clock` argument takes a Clock (a closure is deprecated)
      '2.5-rate_limit_clock',
      // # 1.1.1: no Bearer error code without a token; the Basic realm is a quoted-string
      '11.5-authentication_challenge_errors',
      // # 1.2.0: TrustedProxy strategies (Rightmost/Leftmost/Header) + relay
      '8.3-trusted_proxy_strategies',
      // # 1.4.0: secrets stay out of debug dumps and exception traces
      '9.3-csrf_trace_redaction',
      // # 1.4.0: the deferring mode of Authentication (synchronous half)
      '11.6-authentication_deferred_mode',
      // # 1.4.0: a window below 1 second is refused at construction
      '2.6-rate_limit_window_floor',
      // # 1.4.0: a window above half of Cache::HORIZON is refused at construction
      '2.7-rate_limit_window_horizon',
      // # 1.5.0: bounded request Content-Encoding decompression
      '14.1-decompression',
      '14.2-decompression_security_and_limits',
      // # 1.5.0: RFC 9457 problem+json refusals and Fallback on CORS and RateLimit
      '1.4-cors_problem_refusal',
      '2.8-rate_limit_problem_refusal',
      // # 1.5.0: RateLimit isolates per-project segments/prefixes and fails fast on SysV errors
      '2.9-rate_limit_project_isolation_and_preflight',
      // # 1.6.0: an IPv4 client of a dual-stack listener has a counter of its own
      '2.10-rate_limit_mapped_ipv4',
      // # 1.6.0: SecureHeaders HSTS includeSubDomains opt-out
      '6.2-secure_headers_hsts_subdomains',
      // # 1.6.0: SecureHeaders preserves handler-set Content-Security-Policy
      '6.3-secure_headers_preserve_csp',
   ]
);
