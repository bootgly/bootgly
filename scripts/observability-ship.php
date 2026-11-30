#!/usr/bin/env php
<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/**
 * Observability OTLP ship script.
 *
 * Reads the per-worker snapshot files the HTTP server writes when its metrics endpoint is on
 * (`Configs(metrics: '/metrics')`), merges them as the endpoint does, encodes the cluster
 * snapshot as OTLP/HTTP JSON, and POSTs it to an OpenTelemetry collector. Run it from the
 * Bootgly root, as the server's runtime user (the snapshot directory is owner-only),
 * periodically (cron / systemd-timer), e.g. every 15s:
 *
 *   * * * * * cd /path/to/bootgly && OTEL_EXPORTER_OTLP_ENDPOINT=http://collector:4318 \
 *             php scripts/observability-ship.php
 *
 * Environment:
 *   OTEL_EXPORTER_OTLP_ENDPOINT   collector base URL          (default http://127.0.0.1:4318)
 *   OTEL_SERVICE_NAME             service.name resource attr  (default bootgly)
 *   BOOTGLY_OBSERVABILITY_DIR     the server's snapshot dir   (default: the one directory under
 *                                                              <storage>/observability/)
 */

// ! Bootstrap the framework (registered as a built-in script in scripts/autoboot.php)
// ? Already booted when loaded through the CLI — the constants are then defined
if (defined('BOOTGLY_WORKING_BASE') === false) {
   define('BOOTGLY_WORKING_BASE', dirname(__DIR__));
   define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);
}
(include dirname(__DIR__) . '/autoboot.php') || exit(1);


// ! Config (from environment)
$endpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT') ?: 'http://127.0.0.1:4318';
$service  = getenv('OTEL_SERVICE_NAME') ?: 'bootgly';
$dir      = getenv('BOOTGLY_OBSERVABILITY_DIR') ?: '';

// ? No directory given: the one server instance under the storage root
if ($dir === '') {
   $root = BOOTGLY_STORAGE_DIR . 'observability';
   if (is_dir($root) && is_readable($root) === false) {
      fwrite(STDERR, "observability-ship: cannot read {$root} — run as the server's runtime user.\n");
      exit(1);
   }
   $instances = glob("{$root}/*", GLOB_ONLYDIR) ?: [];
   if (count($instances) !== 1) {
      $found = $instances === [] ? 'none' : implode(', ', $instances);
      fwrite(STDERR, "observability-ship: expected one server instance under {$root} (found: {$found}) — set BOOTGLY_OBSERVABILITY_DIR.\n");
      exit(1);
   }
   $dir = $instances[0];
}
if (is_readable($dir) === false) {
   fwrite(STDERR, "observability-ship: cannot read {$dir} — run as the server's runtime user.\n");
   exit(1);
}

// ! Merge the workers' snapshots and the retired totals, as the endpoint does
$Snapshot = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Census($dir)
   ->merge(new Bootgly\ACI\Observability\Data\Snapshot);
if ($Snapshot->metrics === []) {
   fwrite(STDERR, "observability-ship: no metrics in {$dir} (is the server running with its metrics endpoint on?).\n");
   exit(1);
}

// ! Encode OTLP/HTTP JSON
$body = new Bootgly\ACI\Observability\Exporters\OTLP(service: $service)->export($Snapshot);

// ! Resolve the collector endpoint (…/v1/metrics)
$url    = rtrim($endpoint, '/') . '/v1/metrics';
$parts  = parse_url($url) ?: [];
$scheme = $parts['scheme'] ?? 'http';
$host   = $parts['host'] ?? '127.0.0.1';
$port   = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 4318));
$path   = $parts['path'] ?? '/v1/metrics';

// ! POST via the canonical HTTP client (sync mode — runs its own event loop, then returns)
$Client = new Bootgly\WPI\Nodes\HTTP_Client_CLI;
$Client->configure(new Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs(
   host: $host,
   port: $port,
   secure: $scheme === 'https' ? [] : null,
));
$Response = $Client->request(
   method: 'POST',
   URI: $path,
   headers: ['Content-Type' => 'application/json'],
   body: $body,
);

// ? Sync mode returns the Response; the client itself comes back only when event-driven
$code = $Response instanceof Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response
   ? $Response->code
   : 0;
fwrite(STDOUT, "observability-ship: POST $scheme://$host:$port$path → HTTP $code\n");

// : Exit non-zero on a non-2xx response (lets cron/monitoring detect failures)
exit($code >= 200 && $code < 300 ? 0 : 1);
