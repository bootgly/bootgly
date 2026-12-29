<?php

use Bootgly\ACI\Schedule\Cron;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cron: advance() finds the next matching timestamp strictly after $from',
   test: function () {
      $Cron = new Cron('*/15 * * * *');

      // @ 10:07:30 → next quarter-hour is 10:15:00
      $from = mktime(10, 7, 30, 6, 11, 2026);
      $next = $Cron->advance($from);

      yield assert(
         assertion: (int) date('i', $next) === 15 && (int) date('G', $next) === 10,
         description: 'advance() lands on 10:15'
      );

      // @ Exactly on a match (10:15:00) → returns the *next* one (10:30:00)
      $onMatch = mktime(10, 15, 0, 6, 11, 2026);
      $after = $Cron->advance($onMatch);

      yield assert(
         assertion: (int) date('i', $after) === 30 && (int) date('G', $after) === 10
            && $Cron->subminute === false,
         description: 'advance() is strictly after $from when $from already matches (5-field subminute=false)'
      );

      // @ 5-field ignores seconds in check()
      yield assert(
         assertion: $Cron->check(mktime(10, 15, 42, 6, 11, 2026)) === true,
         description: '5-field check() ignores seconds'
      );

      // @ 6-field sub-minute expression (step)
      $Sub = new Cron('*/10 * * * * *');
      $mid = mktime(10, 7, 30, 6, 11, 2026);
      $endOfMinute = mktime(10, 7, 50, 6, 11, 2026);

      yield assert(
         assertion: $Sub->subminute === true
            && $Sub->check(mktime(10, 7, 30, 6, 11, 2026)) === true
            && $Sub->check(mktime(10, 7, 31, 6, 11, 2026)) === false
            && $Sub->advance($mid) === mktime(10, 7, 40, 6, 11, 2026)
            && $Sub->advance($endOfMinute) === mktime(10, 8, 0, 6, 11, 2026),
         description: '6-field cron sets subminute=true, checks seconds, and advances within and across minutes'
      );

      // @ 6-field unsorted list still picks the earliest allowed second strictly after $from
      $Unsorted = new Cron('45,10,30 * * * * *');
      yield assert(
         assertion: $Unsorted->advance(mktime(10, 7, 5, 6, 11, 2026)) === mktime(10, 7, 10, 6, 11, 2026)
            && $Unsorted->advance(mktime(10, 7, 10, 6, 11, 2026)) === mktime(10, 7, 30, 6, 11, 2026)
            && $Unsorted->advance(mktime(10, 7, 45, 6, 11, 2026)) === mktime(10, 8, 10, 6, 11, 2026),
         description: '6-field unsorted second list advances in ascending order'
      );

      // @ 6-field leap-year horizon lands on the exact next leap day
      $Leap = new Cron('15 0 0 29 2 *');
      $nextLeap = $Leap->advance(mktime(0, 0, 15, 2, 29, 2024));

      yield assert(
         assertion: $nextLeap === mktime(0, 0, 15, 2, 29, 2028),
         description: '6-field leap-year advance() lands on 2028-02-29 00:00:15'
      );

      // @ Calendar-impossible 5-field and 6-field expressions exit at or beyond the 4-year horizon
      $horizon = 4 * 366 * 86400;
      $impossibleStart = mktime(0, 0, 0, 1, 1, 2026);
      $impossibleExpressions = [
         '0 0 0 31 2 *',
         '0 0 31 2 *',
         '0 0 30 2 *',
         '0 0 31 4 *',
         '0 0 31 6 *',
         '0 0 31 9 *',
         '0 0 31 11 *',
      ];
      $allAtHorizon = true;
      foreach ($impossibleExpressions as $expr) {
         if ((new Cron($expr))->advance($impossibleStart) < $impossibleStart + $horizon) {
            $allAtHorizon = false;
            break;
         }
      }

      yield assert(
         assertion: $allAtHorizon === true,
         description: 'calendar-impossible 5-field and 6-field expressions terminate at or beyond the 4-year horizon'
      );

      // @ Vixie cron OR semantics: when both dom and dow are restricted, either matching advances
      $FebMonday = new Cron('0 0 31 2 1');
      $nextFebMonday = $FebMonday->advance(mktime(0, 0, 0, 2, 1, 2026));
      $JuneMonday = new Cron('0 0 31 * 1');
      $nextJuneMonday = $JuneMonday->advance(mktime(0, 0, 0, 6, 11, 2026));

      yield assert(
         assertion: $nextFebMonday === mktime(0, 0, 0, 2, 2, 2026)
            && $nextJuneMonday === mktime(0, 0, 0, 6, 15, 2026),
         description: 'Vixie OR semantics advance to the next matching weekday when dom cannot match in the month'
      );

      // @ Invalid field counts (4 or 7) are rejected
      $invalid = 0;
      foreach (['* * * *', '* * * * * * *'] as $expr) {
         try {
            new Cron($expr);
         }
         catch (InvalidArgumentException) {
            $invalid++;
         }
      }

      yield assert(
         assertion: $invalid === 2,
         description: 'cron expressions with 4 or 7 fields throw InvalidArgumentException'
      );

      // @ Pacific/Chatham 2026-09-27 DST spring-forward (02:45 +12:45 -> 03:45 +13:45)
      //   must not leap past 03:45..03:59 onto the next day
      $timezone = date_default_timezone_get();
      date_default_timezone_set('Pacific/Chatham');
      try {
         $beforeSpring = mktime(1, 0, 0, 9, 27, 2026);
         $at345 = (new Cron('45 3 * * *'))->advance($beforeSpring);
         $at350 = (new Cron('50 3 * * *'))->advance($beforeSpring);

         yield assert(
            assertion: date('Y-m-d H:i', $at345) === '2026-09-27 03:45'
               && date('Y-m-d H:i', $at350) === '2026-09-27 03:50',
            description: 'Pacific/Chatham DST spring-forward hits 2026-09-27 03:45 and 03:50 instead of skipping to 2026-09-28'
         );
      }
      finally {
         date_default_timezone_set($timezone);
      }
   }
);
