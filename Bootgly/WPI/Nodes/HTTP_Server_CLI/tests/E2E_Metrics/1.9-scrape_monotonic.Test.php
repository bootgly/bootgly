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
 * Scrapes answered by different workers never see a counter go back: with
 * no wait for the periodic snapshots, application requests and scrapes
 * interleave across both workers, and `http_requests_total` grows (or stays)
 * from each scrape to the next.
 */
return new Test(
   description: 'Metrics: back-to-back scrapes on either worker never go back',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split, $Sum] = [$E2E['Send'], $E2E['Split'], $E2E['Sum']];
      $bearer = "Authorization: Bearer {$E2E['token']}\r\n";

      $Totals = [];
      $Statuses = [];
      // @@ Three application requests, then a scrape, with no settle wait
      for ($round = 0; $round < 30; $round++) {
         for ($request = 0; $request < 3; $request++) {
            $Send("GET /app HTTP/1.1\r\n");
         }
         [$status, , $body] = $Split($Send("GET /metrics HTTP/1.1\r\n{$bearer}"));
         $Statuses[$status] = true;
         $Totals[] = $Sum($body, 'http_requests_total');
      }

      $decreases = 0;
      for ($index = 1; $index < count($Totals); $index++) {
         $decreases += $Totals[$index] < $Totals[$index - 1] ? 1 : 0;
      }
      yield assert(
         assertion: array_keys($Statuses) === [200],
         description: 'every scrape answered 200 — got ' . json_encode(array_keys($Statuses))
      );
      yield assert(
         assertion: $decreases === 0,
         description: "http_requests_total never decreased between scrapes — {$decreases} drops in " . json_encode($Totals)
      );
   }
);
