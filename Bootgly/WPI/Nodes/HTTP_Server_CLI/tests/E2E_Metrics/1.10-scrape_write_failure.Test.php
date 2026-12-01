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
use Bootgly\WPI\Nodes\HTTP_Server_CLI;


/**
 * A worker that cannot write its own snapshot answers the scrape `503`, with
 * an empty body and `Cache-Control: no-store` — never a frozen `200`: with
 * the instance directory gone, every scrape on either worker is a `503`; once
 * it is back, the next scrape is a `200` with the live totals again.
 */
return new Test(
   description: 'Metrics: a scrape whose own snapshot write fails answers 503, empty, no-store',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split, $Sum] = [$E2E['Send'], $E2E['Split'], $E2E['Sum']];
      $bearer = "Authorization: Bearer {$E2E['token']}\r\n";
      $directory = HTTP_Server_CLI::$Census?->directory ?? '';
      $away = "{$directory}.away";

      // ! The instance directory moved aside: no write can land
      $moved = $directory !== '' && @rename($directory, $away);
      $Answers = [];
      try {
         // @@ Scrapes on either worker
         for ($scrape = 0; $scrape < 8; $scrape++) {
            [$status, $head, $body] = $Split($Send("GET /metrics HTTP/1.1\r\n{$bearer}"));
            $Answers[] = json_encode([$status, preg_match('/^Cache-Control:[ \t]*no-store\r?$/mi', $head) === 1, $body]);
         }
      }
      finally {
         if ($moved) {
            @rename($away, $directory);
         }
      }
      // @ The directory back
      [$status, , $body] = $Split($Send("GET /metrics HTTP/1.1\r\n{$bearer}"));

      yield assert(
         assertion: $moved,
         description: "the instance directory is moved aside — {$directory}"
      );
      $Distinct = array_values(array_unique($Answers));
      yield assert(
         assertion: $Distinct === [json_encode([503, true, ''])],
         description: 'with the directory gone, every scrape answers 503, no-store, an empty body — got ' . json_encode($Distinct)
      );
      yield assert(
         assertion: $status === 200 && $Sum($body, 'http_requests_total') > 0,
         description: "with the directory back, the next scrape answers 200 with the live totals — got {$status}"
      );
   }
);
