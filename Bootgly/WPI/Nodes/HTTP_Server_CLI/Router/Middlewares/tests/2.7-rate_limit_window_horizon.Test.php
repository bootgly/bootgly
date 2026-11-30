<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;


return new Test(
   description: 'RateLimit: a window above half of Cache::HORIZON is refused when the policy is built, so two windows of counters always fit the Cache',
   test: function () {
      $ceiling = intdiv(Cache::HORIZON, 2);
      $outcomes = [];
      foreach ([Algorithms::Sliding, Algorithms::Fixed] as $Algorithm) {
         foreach (['ceiling' => $ceiling, 'past' => $ceiling + 1, 'horizon' => Cache::HORIZON, 'max' => PHP_INT_MAX] as $label => $window) {
            try {
               $RateLimit = new RateLimit(
                  window: $window,
                  algorithm: $Algorithm,
                  Cache: new Cache(['driver' => 'memory']),
                  scope: 'window-horizon'
               );
               $outcomes["{$Algorithm->name}:{$label}"] = $RateLimit->window;
            }
            catch (InvalidArgumentException) {
               $outcomes["{$Algorithm->name}:{$label}"] = 'refused';
            }
         }
      }
      $evidence = json_encode($outcomes);

      yield assert(
         assertion: $outcomes['Sliding:past'] === 'refused' && $outcomes['Sliding:horizon'] === 'refused' && $outcomes['Sliding:max'] === 'refused'
            && $outcomes['Fixed:past'] === 'refused' && $outcomes['Fixed:horizon'] === 'refused' && $outcomes['Fixed:max'] === 'refused',
         description: "A window above half of Cache::HORIZON throws InvalidArgumentException at construction — {$evidence}"
      );
      yield assert(
         assertion: $outcomes['Sliding:ceiling'] === $ceiling && $outcomes['Fixed:ceiling'] === $ceiling,
         description: "A window of exactly half of Cache::HORIZON is accepted — {$evidence}"
      );
   }
);
