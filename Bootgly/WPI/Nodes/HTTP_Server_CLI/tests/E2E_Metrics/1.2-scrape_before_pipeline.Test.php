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
 * The endpoint is answered before the middleware pipeline: a middleware that
 * refuses everything and an application route on the same path never see a
 * request to it — with its query, with trailing slashes, or with another
 * method (404). A neighbouring path still goes through the pipeline.
 */
return new Test(
   description: 'Metrics: the endpoint path never reaches middlewares or routes',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split] = [$E2E['Send'], $E2E['Split']];
      $bearer = "Authorization: Bearer {$E2E['token']}\r\n";

      foreach (['/metrics', '/metrics?x=1', '/metrics/', '/metrics//?a=b'] as $path) {
         [$status, , $body] = $Split($Send("GET {$path} HTTP/1.1\r\n{$bearer}"));
         yield assert(
            assertion: $status === 200 && str_contains($body, 'http_requests_total')
               && str_contains($body, 'blocked by middleware') === false && $body !== 'app',
            description: "GET {$path} is the endpoint, before the middleware — got {$status}"
         );
      }

      [$status, , $body] = $Split($Send("POST /metrics HTTP/1.1\r\n{$bearer}Content-Length: 0\r\n"));
      yield assert(
         assertion: $status === 404 && $body === '',
         description: "POST /metrics is 404, empty, before the middleware — got {$status}"
      );

      [$status, , $body] = $Split($Send("GET /metricsx HTTP/1.1\r\n{$bearer}"));
      yield assert(
         assertion: $status === 401 && $body === 'blocked by middleware',
         description: "GET /metricsx goes through the pipeline — got {$status}"
      );
   }
);
