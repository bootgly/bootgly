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
 * HEAD answers the head of a scrape without its body; an explicit
 * `Accept: application/json` gets the JSON exporter's document.
 */
return new Test(
   description: 'Metrics: HEAD has no body; Accept: application/json gets JSON',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split] = [$E2E['Send'], $E2E['Split']];
      $bearer = "Authorization: Bearer {$E2E['token']}\r\n";

      [$status, $head, $body] = $Split($Send("HEAD /metrics HTTP/1.1\r\n{$bearer}"));
      yield assert(
         assertion: $status === 200 && $body === ''
            && str_contains($head, 'Content-Type: text/plain; version=0.0.4'),
         description: "HEAD /metrics: 200, the head only — got {$status}, " . strlen($body) . ' body bytes'
      );

      [$status, $head, $body] = $Split($Send("GET /metrics HTTP/1.1\r\n{$bearer}Accept: application/json\r\n"));
      $JSON = json_decode($body, true);
      yield assert(
         assertion: $status === 200 && str_contains($head, 'Content-Type: application/json')
            && is_array($JSON) && isset($JSON['metrics']['http_requests_total']),
         description: "Accept: application/json: the JSON document — got {$status}"
      );
   }
);
