<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP\Client;


use const PHP_INT_MAX;
use function assert;
use function gmdate;
use function gmmktime;
use function str_repeat;

use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'WPI/Modules/HTTP/Client/RetryAfter: parses raw delay-seconds and RFC 9110 HTTP-dates without clamping',
   test: function () {
      $now = 1_770_000_000;

      // @ Delay-seconds form (raw, unclamped, overflow-safe)
      yield assert(
         assertion: RetryAfter::parse('0', $now) === 0
            && RetryAfter::parse('00', $now) === 0
            && RetryAfter::parse('60', $now) === 60
            && RetryAfter::parse('600', $now) === 600
            && RetryAfter::parse('86400', $now) === 86400
            && RetryAfter::parse(" \t 600 \t ", $now) === 600
            && RetryAfter::parse(str_repeat('9', 100), $now) === PHP_INT_MAX,
         description: 'delay-seconds returns raw non-negative seconds (including >300s) and caps overflow at PHP_INT_MAX'
      );

      // @ IMF-fixdate form (future > 300s, past -> 0)
      $futureImf = gmdate('D, d M Y H:i:s', $now + 600) . ' GMT';
      $pastImf = gmdate('D, d M Y H:i:s', $now - 120) . ' GMT';
      yield assert(
         assertion: RetryAfter::parse($futureImf, $now) === 600
            && RetryAfter::parse($pastImf, $now) === 0,
         description: 'IMF-fixdate returns raw future delta (600) and 0 for past dates'
      );

      // @ Obsolete RFC 850 (both century-pivot directions) and ANSI C asctime forms
      $rfc850 = gmdate('l, d-M-y H:i:s', $now + 450) . ' GMT';
      $rfc850FarFutureAsPast = 'Sunday, 06-Nov-94 08:49:37 GMT'; // >50y ahead of 2026 -> 1994 (past -> 0)
      $now2095 = gmmktime(0, 0, 0, 1, 1, 2095);
      $rfc850NextCentury = 'Friday, 01-Jan-05 00:00:00 GMT'; // 2095 -> 05 means 2105 (+10 years), not 2005
      $expected2105 = gmmktime(0, 0, 0, 1, 1, 2105) - $now2095;
      $asctimeOne = 'Sun Nov  6 08:49:37 2033';
      $asctimeTwo = 'Wed Nov 16 08:49:37 2033';
      $refNov = 2_014_879_777 - 700; // 700 seconds before Sun Nov 6 2033 08:49:37 UTC
      yield assert(
         assertion: RetryAfter::parse($rfc850, $now) === 450
            && RetryAfter::parse($rfc850FarFutureAsPast, $now) === 0
            && RetryAfter::parse($rfc850NextCentury, $now2095) === $expected2105
            && RetryAfter::parse($asctimeOne, $refNov) === 700
            && RetryAfter::parse($asctimeTwo, $refNov) === 700 + 10 * 86_400,
         description: 'RFC 850 (both 50-year century pivots) and asctime (single- and two-digit day) HTTP-dates parse into exact raw deltas'
      );

      // @ Absent, blank, negative, CR/LF-tainted, relative, duplicate or invalid values return null
      yield assert(
         assertion: RetryAfter::parse(null, $now) === null
            && RetryAfter::parse('', $now) === null
            && RetryAfter::parse(" \t ", $now) === null
            && RetryAfter::parse("60\r\n", $now) === null
            && RetryAfter::parse("\n60", $now) === null
            && RetryAfter::parse('-5', $now) === null
            && RetryAfter::parse('1.5', $now) === null
            && RetryAfter::parse('tomorrow', $now) === null
            && RetryAfter::parse('+5 minutes', $now) === null
            && RetryAfter::parse('60, 120', $now) === null
            && RetryAfter::parse('invalid-date', $now) === null
            && RetryAfter::parse('Sun, 31 Feb 2026 08:49:37 GMT', $now) === null,
         description: 'absent, malformed, CR/LF-tainted, negative, relative, duplicate, and impossible calendar dates return null'
      );
   }
);
