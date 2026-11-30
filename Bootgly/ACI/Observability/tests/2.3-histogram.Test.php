<?php

use Bootgly\ACI\Observability\Metrics\Histogram;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Histogram buckets observations cumulatively with sum and count',
   test: function () {
      $Histogram = new Histogram(name: 'req_duration_seconds', buckets: [0.1, 0.5, 1.0]);
      $Histogram->observe(0.05);
      $Histogram->observe(0.3);
      $Histogram->observe(0.7);
      $Histogram->observe(5.0);

      $sample = $Histogram->read();

      yield assert(
         assertion: $sample['buckets']['0.1'] === 1,
         description: 'le=0.1 counts only the 0.05 observation'
      );
      yield assert(
         assertion: $sample['buckets']['0.5'] === 2,
         description: 'le=0.5 is cumulative (0.05 + 0.3)'
      );
      yield assert(
         assertion: $sample['buckets']['1'] === 3,
         description: 'le=1 is cumulative (0.05 + 0.3 + 0.7)'
      );
      yield assert(
         assertion: $sample['buckets']['+Inf'] === 4,
         description: '+Inf equals the total observation count'
      );
      yield assert(
         assertion: $sample['count'] === 4 && abs($sample['sum'] - 6.05) < 1e-9,
         description: 'count and sum aggregate every observation'
      );
      yield assert(
         assertion: $Histogram->counts === [1, 2, 3],
         description: 'the public counts read cumulative, aligned to the bounds'
      );

      // # Edges: a bound is inclusive (`le`), a value below the first bound
      //   lands in it, one past the last bound (or NAN) in +Inf alone
      $Edges = new Histogram(name: 'edges_seconds', buckets: [0.1, 0.5, 1.0]);
      $Edges->observe(0.5);
      $Edges->observe(-1.0);
      $Edges->observe(1.0);
      $Edges->observe(7.0);
      $Edges->observe(NAN);
      $edges = $Edges->read();

      yield assert(
         assertion: $edges['buckets'] === ['0.1' => 1, '0.5' => 2, '1' => 3, '+Inf' => 5]
            && $Edges->counts === [1, 2, 3]
            && $edges['count'] === 5,
         description: 'a value equal to a bound counts in it; below the first and past the last land at the ends'
      );
   }
);
