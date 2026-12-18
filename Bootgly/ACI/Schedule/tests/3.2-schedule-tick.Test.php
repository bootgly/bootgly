<?php

use Bootgly\ACI\Schedule;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Schedule::tick() runs only jobs whose cadence is due; jobs without a cadence are skipped',
   test: function () {
      $Schedule = new Schedule();

      $ran = [];

      $Schedule->add('due', function () use (&$ran) { $ran[] = 'due'; })
         ->repeat('* * * * *');                       // always due

      $Schedule->add('idle', function () use (&$ran) { $ran[] = 'idle'; })
         ->repeat('0 0 1 1 *');                        // only Jan 1 00:00

      $Schedule->add('nocron', function () use (&$ran) { $ran[] = 'nocron'; });

      // @ A timestamp that is not Jan 1 00:00
      $Schedule->tick(mktime(10, 30, 0, 6, 11, 2026));

      yield assert(
         assertion: $Schedule->subminute === false && $ran === ['due'],
         description: 'Only the due job ran on a 5-field schedule (subminute=false)'
      );

      // @ Pure 5-field schedule keeps firing even on non-:00 timestamps
      $ran = [];
      $Schedule->tick(mktime(10, 30, 17, 6, 11, 2026));
      yield assert(
         assertion: $ran === ['due'],
         description: 'Pure 5-field schedule preserves minute-level dispatch on any second'
      );

      // @ Mixed schedule: adding a 6-field job restricts 5-field jobs to :00
      $mixed = [];
      $Mixed = new Schedule();
      $Mixed->add('every-minute', function () use (&$mixed) { $mixed[] = 'minute'; })
         ->repeat('* * * * *');
      $Mixed->add('every-5s', function () use (&$mixed) { $mixed[] = 'sub'; })
         ->repeat('*/5 * * * * *');

      $Mixed->tick(mktime(10, 30, 0, 6, 11, 2026));
      $atZero = $mixed;

      $mixed = [];
      $Mixed->tick(mktime(10, 30, 5, 6, 11, 2026));
      $atFive = $mixed;

      $mixed = [];
      $Mixed->tick(mktime(10, 30, 7, 6, 11, 2026));
      $atSeven = $mixed;

      yield assert(
         assertion: $Mixed->subminute === true
            && $atZero === ['minute', 'sub']
            && $atFive === ['sub']
            && $atSeven === [],
         description: 'Mixed schedule fires 5-field jobs only at :00 while 6-field jobs follow their seconds field'
      );

      // @ Mixed schedule late wakeup: waking at 03:00:01 fires both 0 3 * * * jobs once,
      //   suppresses 03:00:02..03:00:59, and fires both again at the next matching minute
      $late = [];
      $Late = new Schedule();
      $Late->add('daily-3am', function () use (&$late) { $late[] = 'daily'; })
         ->repeat('0 3 * * *');
      $Late->add('daily-3am-second', function () use (&$late) { $late[] = 'daily-2'; })
         ->repeat('0 3 * * *');
      $Late->add('every-second', function () use (&$late) { $late[] = 'sub'; })
         ->repeat('* * * * * *');

      $Late->tick(mktime(3, 0, 1, 6, 11, 2026));
      $atLateStart = $late;

      $suppressed = true;
      for ($s = 2; $s <= 59; $s++) {
         $late = [];
         $Late->tick(mktime(3, 0, $s, 6, 11, 2026));
         if ($late !== ['sub']) {
            $suppressed = false;
            break;
         }
      }

      $late = [];
      $Late->tick(mktime(3, 0, 0, 6, 12, 2026));
      $atNextDay = $late;

      yield assert(
         assertion: $atLateStart === ['daily', 'daily-2', 'sub']
            && $suppressed === true
            && $atNextDay === ['daily', 'daily-2', 'sub'],
         description: 'Mixed schedule late wakeup at 03:00:01 fires both 0 3 * * * jobs once, suppresses 03:00:02..03:00:59, and fires both again on the next matching minute'
      );
   }
);
