<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Observability;
use Bootgly\ACI\Observability\Metrics\Counter;
use Bootgly\ACI\Observability\Metrics\Gauge;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * `Metrics::remove()` takes one instrument (by identity) out of the registry,
 * keeping the order of the others; an instrument not registered is reported,
 * never an error.
 */
return new Test(
   description: 'Registry removes one instrument by identity, keeping the others in order',
   test: function () {
      $O = new Observability(collectors: false);
      $A = new Counter(name: 'a_total');
      $B = new Gauge(name: 'b');
      $C = new Counter(name: 'a_total', labels: ['k' => 'v']);
      $O->Metrics->push($A)->push($B)->push($C);

      yield assert(
         assertion: $O->Metrics->remove($B) === true && $O->Metrics->Metrics === [$A, $C],
         description: 'removed: the others stay, in order, as a list'
      );
      yield assert(
         assertion: $O->Metrics->remove($B) === false && $O->Metrics->remove(new Counter(name: 'a_total')) === false,
         description: 'an instrument not registered (gone, or an equal one) is not removed'
      );
      yield assert(
         assertion: $O->Metrics->remove($A) === true && array_keys($O->gather()->metrics) === ['a_total']
            && count($O->gather()->metrics['a_total']['series']) === 1,
         description: 'one series of a name leaves; the name stays while another series has it'
      );
   }
);
