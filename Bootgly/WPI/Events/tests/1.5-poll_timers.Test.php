<?php

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * The timer contract `Select` keeps: `defer()` takes a wall-clock float or a
 * monotonic integer deadline, `repeat()` runs on a grid and receives each due
 * instant, `cancel()` stops either kind — from inside a callback too — and
 * reports an unknown id; an invalid interval or slack is refused.
 */
return new Test(
   description: 'Poll: defer (wall and monotonic), repeat on a grid, cancel and the refused intervals',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };

      // @ Both clock domains fire in deadline order; a cancelled timer never does
      $Loop = new Poll($Connections);
      $fired = [];
      $Loop->defer((int) hrtime(true) + 30_000_000, function () use (&$fired): void { $fired[] = 'monotonic'; });
      $Loop->defer(microtime(true) + 0.01, function () use (&$fired): void { $fired[] = 'wall'; });
      $cancelled = $Loop->defer(microtime(true) + 0.02, function () use (&$fired): void { $fired[] = 'cancelled'; });
      $Loop->defer(microtime(true) + 0.06, fn () => $Loop->destroy());
      $known = $Loop->cancel($cancelled);
      $unknown = $Loop->cancel($cancelled);
      $Loop->loop();

      yield assert(
         assertion: $fired === ['wall', 'monotonic'] && $known === true && $unknown === false,
         description: 'Deadlines fire in order across clocks; cancel() reports a known id once — observed: '
            . json_encode([$fired, $known, $unknown])
      );

      // @ repeat(): each run gets its grid instant; it cancels itself from inside
      $Loop = new Poll($Connections);
      $Instants = [];
      $ID = 0;
      $ID = $Loop->repeat(0.005, function (int $due) use (&$Instants, &$ID, $Loop): void {
         $Instants[] = $due;
         if (count($Instants) === 4) {
            $Loop->cancel($ID);
         }
      });
      $Loop->defer(microtime(true) + 0.1, fn () => $Loop->destroy());
      $Loop->loop();
      $steps = [];
      for ($i = 1; $i < count($Instants); $i++) {
         $steps[] = $Instants[$i] - $Instants[$i - 1];
      }
      $grid = $steps !== [] && array_filter($steps, fn (int $step): bool => $step % 5_000_000 !== 0) === [];

      yield assert(
         assertion: count($Instants) === 4 && $grid,
         description: 'A recurring timer runs on its 5 ms grid and stops when it cancels itself — observed runs '
            . count($Instants) . ', steps ' . json_encode($steps)
      );

      // @ Refused intervals and slack
      $refused = 0;
      foreach ([0.0, -1.0, NAN, INF, Poll::HORIZON * 2] as $interval) {
         try {
            $Loop->repeat($interval, fn () => null);
         }
         catch (InvalidArgumentException) {
            $refused++;
         }
      }
      foreach ([-0.5, NAN, INF] as $slack) {
         try {
            $Loop->repeat(1.0, fn () => null, $slack);
         }
         catch (InvalidArgumentException) {
            $refused++;
         }
      }

      yield assert(
         assertion: $refused === 8,
         description: "repeat() refuses every non-positive, non-finite or past-the-horizon interval and every invalid slack — observed {$refused} of 8"
      );
      $Loop->destroy();
   }
);
