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
 * Observability routes — the `/health` convention, beside the built-in metrics endpoint.
 *
 *   - GET /health → JSON liveness (status, pid, uptime, memory) for this worker.
 *
 * Metrics are not a route: the project turns on the server's built-in endpoint
 * (`Configs(metrics: '/metrics')` in HTTP_Server_CLI.Project.php), answered before the
 * middleware pipeline, in Prometheus text, with every worker merged. This route set
 * adds this worker's socket stats to the same registry, so the endpoint exports them.
 *
 * Enable it in router/router.index.php: add 'Observability' to the manifest.
 */

use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Telemetry;


return static function (Request $Request, Response $Response, Router $Router)
{
   // ! Lazy registry builder — one instance per worker, built on the first /health.
   //   Default Process + Runtime collectors are auto-registered; HTTP socket stats are
   //   bridged as observable counters reading this worker's Connections statics (WPI → ACI).
   //   A registry the server built first (`collectors: true`, or the metrics endpoint) or the
   //   app set before `start()` is reused: the bridge joins it once, and the HTTP telemetry
   //   only when neither the server nor the app booted it.
   $ensure = static function (): Observability {
      $O = Observability::$Instance;
      // ! The metric names this worker's registry already holds
      $held = [];
      foreach ($O?->Metrics->Metrics ?? [] as $Metric) {
         $held[$Metric->name] = true;
      }
      // ? Already bridged on this worker's registry
      if ($O !== null && isSet($held['http_socket_reads_total'])) {
         return $O;
      }

      // @ Turn on the server's socket-stats counters (lazy, like the `stats` command)
      Connections::$stats = true;

      // ! These are per-process (post-fork) cumulative counters — label each series by PID so the
      //   cluster aggregate UNIONS per-worker series instead of summing into one value that would
      //   drop on a stale-skip or worker restart (monotonic-counter contract). Backends sum + handle
      //   resets per series.
      $pid = (string) (getmypid() ?: 0);

      $O ??= new Observability();
      $O->Metrics
         ->push(new Counter(
            name: 'http_socket_reads_total', help: 'Total socket read operations.',
            labels: ['pid' => $pid], observe: static fn () => Connections::$reads
         ))
         ->push(new Counter(
            name: 'http_socket_writes_total', help: 'Total socket write operations.',
            labels: ['pid' => $pid], observe: static fn () => Connections::$writes
         ))
         ->push(new Counter(
            name: 'http_bytes_read_total', help: 'Total bytes read from sockets.',
            labels: ['pid' => $pid], observe: static fn () => Connections::$read
         ))
         ->push(new Counter(
            name: 'http_bytes_written_total', help: 'Total bytes written to sockets.',
            labels: ['pid' => $pid], observe: static fn () => Connections::$written
         ))
         ->push(new Counter(
            name: 'http_errors_total', help: 'Total socket errors by type.',
            labels: ['type' => 'connection', 'pid' => $pid], observe: static fn () => Connections::$errors['connection'] ?? 0
         ))
         ->push(new Counter(
            name: 'http_errors_total', help: 'Total socket errors by type.',
            labels: ['type' => 'read', 'pid' => $pid], observe: static fn () => Connections::$errors['read'] ?? 0
         ))
         ->push(new Counter(
            name: 'http_errors_total', help: 'Total socket errors by type.',
            labels: ['type' => 'write', 'pid' => $pid], observe: static fn () => Connections::$errors['write'] ?? 0
         ));

      // @ HTTP request metrics (count, status class, duration, in-flight) via the request-lifecycle
      //   events — hot path stays zero-cost until these listeners are registered here. An app
      //   that booted its own Telemetry on this registry keeps it as the only one.
      if (isSet($held['http_requests_total']) === false) {
         new Telemetry($O)->boot();
      }

      Observability::$Instance = $O;

      return $O;
   };

   // @ GET /health — liveness of this worker
   yield $Router->route('/health', static function (Request $Request, Response $Response) use ($ensure) {
      $O = $ensure();
      $Snapshot = $O->gather();

      $pid = getmypid() ?: 0;
      $uptime = $Snapshot->metrics['process_uptime_seconds']['series'][0]['value'] ?? 0;
      $memory = $Snapshot->metrics['process_memory_bytes']['series'][0]['value'] ?? 0;

      return $Response->JSON->send([
         'status'         => 'ok',
         'pid'            => $pid,
         'uptime_seconds' => $uptime,
         'memory_bytes'   => $memory,
         'timestamp'      => microtime(true),
      ]);
   }, GET);
};
