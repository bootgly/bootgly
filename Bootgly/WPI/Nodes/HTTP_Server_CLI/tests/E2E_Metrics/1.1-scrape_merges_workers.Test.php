<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;


/**
 * An allowed scrape answers 200 with the Prometheus text of BOTH workers:
 * each process series carries exactly the two worker PIDs, the request
 * telemetry and the transport collectors are there, never cached.
 */
return new Test(
   description: 'Metrics: an allowed scrape merges both workers in Prometheus text',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split, $PIDs] = [$E2E['Send'], $E2E['Split'], $E2E['PIDs']];
      $token = $E2E['token'];

      [$status, $head, $body] = $Split($Send("GET /metrics HTTP/1.1\r\nAuthorization: Bearer {$token}\r\n"));

      yield assert(
         assertion: $status === 200
            && str_contains($head, "Content-Type: text/plain; version=0.0.4")
            && str_contains($head, 'Cache-Control: no-store'),
         description: "200, Prometheus text, no-store — got {$status}"
      );
      $found = array_keys($PIDs($body, 'process_uptime_seconds'));
      $workers = $E2E['Server']->Process->Children->PIDs;
      sort($found);
      $expected = array_values($workers);
      sort($expected);
      yield assert(
         assertion: $found === $expected && count($found) === 2,
         description: 'exactly the two worker PIDs label the process series — got ' . json_encode($found)
      );
      yield assert(
         assertion: str_contains($body, '# TYPE http_requests_total counter')
            && str_contains($body, 'server_connections_accepted_total')
            && str_contains($body, 'event_loop_lag_seconds_bucket'),
         description: 'request telemetry, transport and loop-lag collectors are exported'
      );
   }
);
