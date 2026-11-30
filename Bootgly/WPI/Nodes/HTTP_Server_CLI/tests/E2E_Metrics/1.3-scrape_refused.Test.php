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
 * A scrape the policy refuses is answered 404 with an empty body: without the
 * token, with a wrong token, and through a proxy (a forwarding header)
 * without the token. Through a proxy WITH the token it is allowed.
 */
return new Test(
   description: 'Metrics: a refused scrape is 404, empty; a proxied one needs the token',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      [$Send, $Split] = [$E2E['Send'], $E2E['Split']];
      $token = $E2E['token'];
      $wrong = str_repeat('w', strlen($token));

      $Cases = [
         'no token' => ['', 404],
         'wrong token' => ["Authorization: Bearer {$wrong}\r\n", 404],
         'token of another scheme' => ["Authorization: Basic {$token}\r\n", 404],
         'X-Forwarded-For, no token' => ["X-Forwarded-For: 203.0.113.9\r\n", 404],
         'Forwarded, wrong token' => ["Forwarded: for=203.0.113.9\r\nAuthorization: Bearer {$wrong}\r\n", 404],
         'X-Forwarded-For + token' => ["X-Forwarded-For: 203.0.113.9\r\nAuthorization: Bearer {$token}\r\n", 200],
         'lowercase scheme + token' => ["Authorization: bearer {$token}\r\n", 200],
      ];
      foreach ($Cases as $case => [$fields, $expected]) {
         [$status, $head, $body] = $Split($Send("GET /metrics HTTP/1.1\r\n{$fields}"));
         $empty = $expected !== 404 || ($body === '' && str_contains($head, 'Content-Length: 0'));
         yield assert(
            assertion: $status === $expected && $empty,
            description: "{$case}: {$expected} — got {$status}"
         );
      }
   }
);
