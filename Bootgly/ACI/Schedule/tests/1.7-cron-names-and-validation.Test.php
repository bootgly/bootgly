<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Schedule\Tests\CronNames;


use function assert;
use function implode;
use function mktime;
use InvalidArgumentException;

use Bootgly\ACI\Schedule\Cron;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cron: month (JAN-DEC) and weekday (SUN-SAT) names in lists, ranges and steps, and refusal of invalid tokens',
   test: function () {
      $refuse = static function (string $expression): bool {
         try {
            new Cron($expression);

            return false;
         }
         catch (InvalidArgumentException) {
            return true;
         }
      };

      // # 1. Weekday names: single, case-insensitive, ranges, lists, steps (2026-06-07 is Sunday .. 2026-06-13 is Saturday)
      $Mon = new Cron('0 0 * * MON');
      $MonLower = new Cron('0 0 * * mon');
      $Weekdays = new Cron('0 9 * * MON-FRI');
      $MixedWeekdays = new Cron('0 9 * * Mon-Fri/2');
      $ListWeekdays = new Cron('0 9 * * SUN,WED,SAT');

      $sun = mktime(0, 0, 0, 6, 7, 2026);
      $mon = mktime(0, 0, 0, 6, 8, 2026);
      $tue = mktime(9, 0, 0, 6, 9, 2026);
      $wed = mktime(9, 0, 0, 6, 10, 2026);
      $thu = mktime(9, 0, 0, 6, 11, 2026);
      $fri = mktime(9, 0, 0, 6, 12, 2026);
      $sat = mktime(9, 0, 0, 6, 13, 2026);

      yield assert(
         assertion: $Mon->check($mon) === true
            && $Mon->check($sun) === false
            && $MonLower->check($mon) === true
            && $MonLower->check($sun) === false
            && $Weekdays->check(mktime(9, 0, 0, 6, 7, 2026)) === false
            && $Weekdays->check(mktime(9, 0, 0, 6, 8, 2026)) === true
            && $Weekdays->check($tue) === true
            && $Weekdays->check($wed) === true
            && $Weekdays->check($thu) === true
            && $Weekdays->check($fri) === true
            && $Weekdays->check($sat) === false
            && $MixedWeekdays->check(mktime(9, 0, 0, 6, 8, 2026)) === true
            && $MixedWeekdays->check($tue) === false
            && $MixedWeekdays->check($wed) === true
            && $MixedWeekdays->check($thu) === false
            && $MixedWeekdays->check($fri) === true
            && $ListWeekdays->check(mktime(9, 0, 0, 6, 7, 2026)) === true
            && $ListWeekdays->check($wed) === true
            && $ListWeekdays->check($sat) === true
            && $ListWeekdays->check($tue) === false,
         description: 'Weekday names (SUN-SAT, case-insensitive) work as single tokens, ranges, stepped ranges and lists, and MON never matches Sunday'
      );

      // # 2. All 12 month names (JAN-DEC) and all 7 weekday names (SUN-SAT)
      $months = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
      $monthsOk = true;
      foreach ($months as $index => $name) {
         $month = $index + 1;
         $Cron = new Cron("0 0 1 {$name} *");
         $other = $month === 12 ? 1 : $month + 1;
         if (
            $Cron->check(mktime(0, 0, 0, $month, 1, 2026)) === false
            || $Cron->check(mktime(0, 0, 0, $other, 1, 2026)) === true
         ) {
            $monthsOk = false;
            break;
         }
      }

      $days = ['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'];
      $daysOk = true;
      foreach ($days as $offset => $name) {
         $Cron = new Cron("0 0 * * {$name}");
         $hit = mktime(0, 0, 0, 6, 7 + $offset, 2026);
         $miss = mktime(0, 0, 0, 6, 7 + (($offset + 1) % 7), 2026);
         if ($Cron->check($hit) === false || $Cron->check($miss) === true) {
            $daysOk = false;
            break;
         }
      }

      $Quarters = new Cron('0 0 1 JAN-DEC/3 *');
      $Summer = new Cron('0 0 15 jun-aug *');
      $SubminuteNames = new Cron('30 0 9 * jan,dec mon-fri');

      yield assert(
         assertion: $monthsOk
            && $daysOk
            && $Quarters->check(mktime(0, 0, 0, 1, 1, 2026)) === true
            && $Quarters->check(mktime(0, 0, 0, 4, 1, 2026)) === true
            && $Quarters->check(mktime(0, 0, 0, 7, 1, 2026)) === true
            && $Quarters->check(mktime(0, 0, 0, 10, 1, 2026)) === true
            && $Quarters->check(mktime(0, 0, 0, 2, 1, 2026)) === false
            && $Summer->check(mktime(0, 0, 0, 6, 15, 2026)) === true
            && $Summer->check(mktime(0, 0, 0, 7, 15, 2026)) === true
            && $Summer->check(mktime(0, 0, 0, 8, 15, 2026)) === true
            && $Summer->check(mktime(0, 0, 0, 9, 15, 2026)) === false
            && $SubminuteNames->subminute === true
            && $SubminuteNames->check(mktime(9, 0, 30, 1, 5, 2026)) === true
            && $SubminuteNames->check(mktime(9, 0, 30, 1, 4, 2026)) === false,
         description: 'Every month name (JAN-DEC) and weekday name (SUN-SAT) resolves accurately, including stepped ranges, lowercase and 6-field cron'
      );

      // # 3. Valid boundary cases: 6-7 (Sat-Sun), SAT,SUN, ? in dom/dow (incl. restricted dom + ? dow), calendar-impossible 0 0 31 2 *
      $SatSunNum = new Cron('0 0 * * 6-7');
      $SatSunNamed = new Cron('0 0 * * SAT,SUN');
      $QuestionDow = new Cron('0 0 * * ?');
      $QuestionDowRestrictedDom = new Cron('0 0 15 * ?');
      $QuestionDom = new Cron('0 0 ? * MON');
      $Feb31 = new Cron('0 0 31 2 *');
      $febStart = mktime(0, 0, 0, 1, 1, 2026);

      yield assert(
         assertion: $SatSunNum->check(mktime(0, 0, 0, 6, 13, 2026)) === true
            && $SatSunNum->check(mktime(0, 0, 0, 6, 7, 2026)) === true
            && $SatSunNum->check(mktime(0, 0, 0, 6, 8, 2026)) === false
            && $SatSunNamed->check(mktime(0, 0, 0, 6, 13, 2026)) === true
            && $SatSunNamed->check(mktime(0, 0, 0, 6, 7, 2026)) === true
            && $SatSunNamed->check(mktime(0, 0, 0, 6, 8, 2026)) === false
            && $QuestionDow->check(mktime(0, 0, 0, 6, 8, 2026)) === true
            && $QuestionDowRestrictedDom->check(mktime(0, 0, 0, 6, 15, 2026)) === true
            && $QuestionDowRestrictedDom->check(mktime(0, 0, 0, 6, 8, 2026)) === false
            && $QuestionDom->check(mktime(0, 0, 0, 6, 8, 2026)) === true
            && $QuestionDom->check(mktime(0, 0, 0, 6, 9, 2026)) === false
            && $Feb31->advance($febStart) >= $febStart + (4 * 366 * 86400),
         description: '6-7, SAT,SUN, ? in dom/dow and valid-bound calendar-impossible 0 0 31 2 * remain accepted'
      );

      // # 4. Invalid tokens, inverted ranges, out-of-range values, single-value steps, wrong-field ? and malformed fields throw InvalidArgumentException
      $invalid = [
         // Unknown / wrong-field tokens
         '0 0 * * lorem',
         '0 0 * * MONDAY',
         '0 0 * * MON-FOO',
         '0 0 * * FOO-FRI',
         '0 0 1 JANUARY *',
         '0 0 1 MON *',
         '0 0 * * JAN',
         'MON * * * *',
         '* JAN * * *',
         '* * MON * *',
         '0 0 * * MON#1',
         '0 0 L * *',
         // Field counts & macros
         '0 0 * * * * *',
         '0 0 * *',
         '',
         '@daily',
         // Inverted ranges
         '0 0 * * SAT-SUN',
         '0 0 * * FRI-MON',
         '0 0 * NOV-FEB *',
         '0 22-4 * * *',
         '5-2 * * * *',
         // Out-of-range numeric values and ranges
         '60 * * * *',
         '60 * * * * *',
         '0 24 * * *',
         '0 0 0 * *',
         '0 0 32 * *',
         '0 0 * 0 *',
         '0 0 * 13 *',
         '0 0 * * 8',
         '0 0 32 * 1',
         '50-65 * * * *',
         '0 0 0-5 * *',
         '0 0 * 0-5 *',
         // Steps on single values & invalid steps
         '5/15 * * * *',
         '0 0 * * MON/2',
         '0 0 1 JAN/2 *',
         '*/0 * * * *',
         '*/-2 * * * *',
         '*/abc * * * *',
         '*/2/3 * * * *',
         '/5 * * * *',
         '*/ * * * *',
         // ? outside day-of-month / day-of-week
         '? * * * *',
         '0 ? * * *',
         '0 0 * ? *',
         '? 0 0 * * *',
         // Malformed lists & ranges
         '1-2-3 * * * *',
         '1- * * * *',
         '-5 * * * *',
         '1,,2 * * * *',
         ',1 * * * *',
         '1, * * * *',
         '1x * * * *',
         '1-* * * * *',
         '*-5 * * * *',
      ];
      $allRefused = true;
      $accepted = [];
      foreach ($invalid as $expr) {
         if ($refuse($expr) === false) {
            $allRefused = false;
            $accepted[] = $expr;
         }
      }

      yield assert(
         assertion: $allRefused,
         description: 'Invalid tokens, inverted ranges, out-of-range values, single-value steps, wrong-field ? and malformed fields throw InvalidArgumentException (unexpectedly accepted: ' . implode(', ', $accepted) . ')'
      );
   }
);
