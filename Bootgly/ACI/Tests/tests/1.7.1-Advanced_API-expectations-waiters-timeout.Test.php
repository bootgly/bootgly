<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'It should test using waiters',
   test: new Assertions(Case: function (): Generator
   {
      // Normal use
      yield new Assertion(
         description: 'Validating wait time (normal use)',
      )
         ->expect(function () {
            usleep(10000);
         })
         ->to->call()
         // ! Microseconds, over the fork + reap around the callable too. Ten
         //   seconds: no scheduling delay reaches it. What a wait over its
         //   budget does is `1.7.3`.
         ->to->wait(10_000_000)
         ->assert();

      // Closure with Subassertion
      $callable = function () {
         usleep(1000); // Simulates a blocking task
      };
      yield new Assertion(
         description: 'Validating wait time (Closure with Subassertion)',
      )
         ->expect($callable)
         ->to->call()
         ->to->wait(function (float $duration): Assertion {
            $this::$description .= " [{$duration} µs]";

            // implicit ->expect($duration)
            // ! The waiter reports the wall clock around fork + reap, not the
            //   callable alone: a machine that schedules the child late makes it
            //   as long as it likes with nothing wrong here, so only the floor
            //   (the callable ran) says something. What a wait over its budget
            //   does is `1.7.3`.
            return $this
               ->to->delimit(1000, INF);
            // implicit ->assert()
         })
         ->assert();
   })
);
