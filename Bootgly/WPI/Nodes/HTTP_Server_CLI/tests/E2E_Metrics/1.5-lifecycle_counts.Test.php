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
 * The exported metrics follow real lifecycle events across both workers:
 * once every worker has rewritten its snapshot, ten application requests
 * (refused by the middleware, 401) and the scrape before them show up as
 * exactly eleven more requests, ten more 4xx responses and eleven more
 * accepted connections.
 */
return new Test(
   description: 'Metrics: counters follow real requests and connections across workers',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split, $Sum] = [$E2E['Send'], $E2E['Split'], $E2E['Sum']];
      $bearer = "Authorization: Bearer {$E2E['token']}\r\n";
      $Scrape = static function () use ($Send, $Split, $Sum, $bearer): array {
         [$status, , $body] = $Split($Send("GET /metrics HTTP/1.1\r\n{$bearer}"));

         return [
            $status,
            $Sum($body, 'http_requests_total'),
            $Sum($body, 'http_responses_total', 'class="4xx"'),
            $Sum($body, 'server_connections_accepted_total'),
         ];
      };

      // ! Every earlier request is in both workers' snapshots
      sleep($E2E['settle']);
      [$before, $requests, $refused, $accepted] = $Scrape();

      $answered = 0;
      for ($request = 0; $request < 10; $request++) {
         [$status] = $Split($Send("GET /app HTTP/1.1\r\n"));
         $answered += $status === 401 ? 1 : 0;
      }
      // ! The other worker rewrites its snapshot
      sleep($E2E['settle']);
      [$after, $requests2, $refused2, $accepted2] = $Scrape();

      yield assert(
         assertion: $before === 200 && $after === 200 && $answered === 10,
         description: "both scrapes 200, ten application requests refused by the middleware — got {$before}/{$after}/{$answered}"
      );
      $delta = $requests2 - $requests;
      yield assert(
         assertion: $delta === 11.0,
         description: "http_requests_total grew by 11 (10 + the first scrape) — got {$delta}"
      );
      $delta = $refused2 - $refused;
      yield assert(
         assertion: $delta === 10.0,
         description: "http_responses_total{class=\"4xx\"} grew by 10 — got {$delta}"
      );
      $delta = $accepted2 - $accepted;
      yield assert(
         assertion: $delta === 11.0,
         description: "server_connections_accepted_total grew by 11 (10 + the second scrape's) — got {$delta}"
      );
   }
);
