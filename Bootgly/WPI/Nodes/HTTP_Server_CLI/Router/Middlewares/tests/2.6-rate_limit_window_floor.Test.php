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
   description: 'RateLimit: a window below 1 second is refused when the policy is built, never counted forever',
   test: function () {
      $outcomes = [];
      foreach ([Algorithms::Sliding, Algorithms::Fixed] as $Algorithm) {
         foreach ([-60, 0, 1] as $window) {
            try {
               $RateLimit = new RateLimit(
                  window: $window,
                  algorithm: $Algorithm,
                  Cache: new Cache(['driver' => 'memory']),
                  scope: 'window-floor'
               );
               $outcomes["{$Algorithm->name}:{$window}"] = $RateLimit->window;
            }
            catch (InvalidArgumentException) {
               $outcomes["{$Algorithm->name}:{$window}"] = 'refused';
            }
         }
      }

      yield assert(
         assertion: $outcomes['Sliding:-60'] === 'refused' && $outcomes['Sliding:0'] === 'refused'
            && $outcomes['Fixed:-60'] === 'refused' && $outcomes['Fixed:0'] === 'refused',
         description: 'A window of 0 or less throws InvalidArgumentException at construction — ' . json_encode($outcomes)
      );
      yield assert(
         assertion: $outcomes['Sliding:1'] === 1 && $outcomes['Fixed:1'] === 1,
         description: 'A window of 1 second is accepted — ' . json_encode($outcomes)
      );
   }
);
