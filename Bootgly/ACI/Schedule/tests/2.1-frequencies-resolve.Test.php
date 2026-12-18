<?php

use Bootgly\ACI\Schedule\Cron;
use Bootgly\ACI\Schedule\Frequencies;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Frequencies::resolve() maps named cadences to cron expressions',
   test: function () {
      yield assert(
         assertion: Frequencies::Minutely->resolve() === '* * * * *',
         description: 'Minutely ignores time-of-day'
      );
      yield assert(
         assertion: Frequencies::Hourly->resolve('00:15') === '15 * * * *',
         description: 'Hourly uses only the minute component'
      );
      yield assert(
         assertion: Frequencies::Daily->resolve() === '0 0 * * *',
         description: 'Daily defaults to midnight'
      );
      yield assert(
         assertion: Frequencies::Daily->resolve('03:00') === '0 3 * * *',
         description: 'Daily honours the "HH:MM" time-of-day'
      );
      yield assert(
         assertion: Frequencies::Weekly->resolve('06:30') === '30 6 * * 0',
         description: 'Weekly runs on Sunday at the given time'
      );
      yield assert(
         assertion: Frequencies::Monthly->resolve('00:00') === '0 0 1 * *',
         description: 'Monthly runs on the 1st at the given time'
      );

      // @ Sub-minute cadence and optional HH:MM:SS
      yield assert(
         assertion: Frequencies::Secondly->resolve() === '* * * * * *'
            && Frequencies::Secondly->resolve('01:02:03') === '* * * * * *'
            && Frequencies::Minutely->resolve('00:00:30') === '30 * * * * *'
            && Frequencies::Hourly->resolve('00:15:45') === '45 15 * * * *'
            && Frequencies::Daily->resolve('03:00:15') === '15 0 3 * * *'
            && Frequencies::Daily->resolve('03:00:00') === '0 0 3 * * *'
            && Frequencies::Daily->resolve('03:00:') === '0 3 * * *'
            && Frequencies::Weekly->resolve('06:30:10') === '10 30 6 * * 0'
            && Frequencies::Monthly->resolve('00:00:05') === '5 0 0 1 * *',
         description: 'Secondly resolves to 6-field wildcard and explicit :SS produces 6-field expressions while HH:MM stays 5-field'
      );

      // @ Round-trip: a resolved expression parses and matches as expected
      $Cron = new Cron(Frequencies::Daily->resolve('03:00'));
      $Sub = new Cron(Frequencies::Daily->resolve('03:00:15'));
      yield assert(
         assertion: $Cron->check(mktime(3, 0, 0, 6, 11, 2026)) === true
            && $Cron->subminute === false
            && $Sub->subminute === true
            && $Sub->check(mktime(3, 0, 15, 6, 11, 2026)) === true
            && $Sub->check(mktime(3, 0, 16, 6, 11, 2026)) === false,
         description: 'Resolved 5-field and 6-field cadences parse into matching Crons'
      );

      // @ Malformed :SS segments and extra colon-separated parts are rejected
      $rejected = 0;
      foreach (['10:20:abc', '10:20:30:99'] as $malformed) {
         try {
            Frequencies::Daily->resolve($malformed);
         }
         catch (InvalidArgumentException) {
            $rejected++;
         }
      }
      yield assert(
         assertion: $rejected === 2,
         description: 'Malformed $at values with non-digit seconds or extra parts throw InvalidArgumentException'
      );
   }
);
